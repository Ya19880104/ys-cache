<?php
// 儲存區的時間（YSCacheEarlyStore，以及 WordPress 內的本機快取 YSCacheStorage）：
// - 標記與副本的時間一律是網站自己的時鐘。快取資料夾放在檔案伺服器上、兩邊的時鐘不同時，清除之後一樣馬上存得進去，也擋得住清除之前就
//   開始渲染的請求；本機快取的頁面一樣用得滿設定的時間。
// - 系統時鐘走快、之後才調回來：清除過的頁面不會因為標記被回收而復活；時間在未來、已經失效的副本會被清掉。
// 時鐘以 $GLOBALS['now'] 模擬；檔案系統用的是真的時鐘，兩者的差就是檔案伺服器走快或走慢的秒數。

namespace YangSheep\Cache {
    function time(): int {
        return (int) $GLOBALS['now'];
    }
    /** $GLOBALS['touchable'] 是 false 時，檔案伺服器不讓網站改檔案的時間。 */
    function touch( string $file, ?int $time = null ): bool {
        return ( $GLOBALS['touchable'] ?? true ) && \touch( $file, $time );
    }
}

namespace {
    use YangSheep\Cache\YSCacheEarlyStore as Store;
    use YangSheep\Cache\YSCacheStorage as Storage;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    $GLOBALS['now'] = time();
    set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
        if ( ( error_reporting() & $severity ) === 0 ) {
            return false;
        }
        throw new ErrorException( $message, 0, $severity, $file, $line );
    } );
    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
        }
    }
    function modified( string $file ): int {
        clearstatcache();
        return (int) @filemtime( $file );
    }

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-clock-test-' . bin2hex( random_bytes( 8 ) );
    define( 'ABSPATH', $root . '/public/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    $_SERVER['DOCUMENT_ROOT'] = ABSPATH;
    mkdir( WP_CONTENT_DIR, 0700, true );
    require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
    require dirname( __DIR__ ) . '/src/YSCacheStorage.php';

    const HOST = 'store.example.test';
    $directory = '';
    $fresh = static function () use ( $root, &$directory ): void {
        $directory = $root . '/s' . bin2hex( random_bytes( 4 ) );
        expect_same( true, Store::initialize( $directory ), 'Create a store' );
    };
    // 一次渲染：$age 秒前開始，現在寫入。
    $write = static function ( string $path, string $text = 'page', int $age = 0, int $ttl = 43200 ) use ( &$directory ): bool {
        $html = '<!doctype html><html><head><title>t</title></head><body>' . $text . '</body></html>';
        return Store::write( $directory, HOST, $path, Store::snapshot( $directory, $path ), [ 'Content-Type: text/html; charset=UTF-8' ], $html, $ttl, 'd', '', (float) ( $GLOBALS['now'] - $age ) );
    };
    // 訪客看到的內容：有效的副本、剛失效的舊副本（old: …），或沒有。
    $read = static function ( string $path ) use ( &$directory ): string {
        $entry = Store::read( $directory, HOST, $path, 'd', '', true );
        return $entry === null ? 'nothing' : ( $entry['old'] ? 'old: ' : '' ) . trim( strip_tags( (string) preg_replace( '~<title>.*?</title>~', '', (string) gzdecode( $entry['body'] ) ) ) );
    };
    $mark = static function ( string $path ) use ( &$directory ): string {
        $key = hash( 'sha256', Store::groupPath( $path ) );
        return $directory . '/' . substr( $key, 0, 2 ) . '/' . $key . '.generation';
    };
    $file = static function ( string $path ) use ( &$directory ): string {
        $key = hash( 'sha256', HOST . "\n" . $path . "\nd" );
        return $directory . '/' . substr( $key, 0, 2 ) . '/' . $key . '.page';
    };
    // 和 $path 的標記放在同一個桶的其他網址。
    $neighbours = static function ( string $path, int $count, string $prefix ): array {
        $bucket = substr( hash( 'sha256', Store::groupPath( $path ) ), 0, 2 );
        $found = [];
        for ( $n = 0; count( $found ) < $count; $n++ ) {
            $candidate = '/' . $prefix . '-p' . $n . '/';
            if ( str_starts_with( hash( 'sha256', Store::groupPath( $candidate ) ), $bucket ) ) {
                $found[] = $candidate;
            }
        }
        return $found;
    };

    try {
        // 檔案伺服器的時鐘比網站快或慢：時間都以網站為準。
        foreach ( [ 'ahead of' => -90, 'behind' => 90, 'the same as' => 0 ] as $label => $offset ) {
            $GLOBALS['now'] = \time() + $offset;
            $fresh();
            $GLOBALS['now'] += 60;
            foreach ( [ 'site' => [ '.epoch', static fn () => Store::invalidateAll( $directory ) ], 'page' => [ null, static fn () => Store::invalidatePath( $directory, '/soap/' ) ] ] as $what => [ $name, $purge ] ) {
                $about = "the $what, with a file server whose clock is $label ours";
                expect_same( true, $write( '/soap/', 'price 100' ), 'Store the page before a purge of ' . $about );
                // 頁面送出後補記的那個位元組（redirectsHere()）是直接寫進檔案的。
                expect_same( true, Store::redirectsHere( $directory, HOST, '/soap/', 'd', Store::snapshot( $directory, '/soap/' ) ), 'Note on the copy that the other slash redirects here, before a purge of ' . $about );
                $GLOBALS['now'] += 5;
                expect_same( [ 'price 100', $GLOBALS['now'] - 5 ], [ $read( '/soap/' ), modified( $file( '/soap/' ) ) ], 'The copy carries our time before a purge of ' . $about );
                $GLOBALS['now'] += 10;
                expect_same( true, $purge(), 'Purge ' . $about );
                expect_same( $GLOBALS['now'], modified( $name === null ? $mark( '/soap/' ) : $directory . '/' . $name ), 'The mark carries our time: a purge of ' . $about );
                expect_same( 'old: price 100', $read( '/soap/' ), 'Its old copy can still be shown for a moment after a purge of ' . $about );
                $GLOBALS['now'] += 2;
                expect_same( false, $write( '/soap/', 'price 100', 3 ), 'A render that began before the purge is not stored: ' . $about );
                expect_same( true, $write( '/soap/', 'price 90', 1 ), 'The first render after it is stored: ' . $about );
                expect_same( 'price 90', $read( '/soap/' ), 'and shown: ' . $about );
                $GLOBALS['now'] += 60;
            }
        }

        // WordPress 內的本機快取：壽命從寫入時網站自己的時間算起。檔案伺服器快一分鐘以上時，以它的時間會被當成寫入後調過時鐘而不用。
        foreach ( [ 'ahead of' => -75, 'far ahead of' => -7200, 'behind' => 90, 'the same as' => 0 ] as $label => $offset ) {
            $GLOBALS['now'] = \time() + $offset;
            $fresh();
            $folder = str_replace( '/', DIRECTORY_SEPARATOR, $directory );
            foreach ( [ 0 => 600, 100 => 500 ] as $shorten => $left ) {
                $key = md5( $label . $shorten );
                Storage::write( $folder, $key, 'page', $shorten );
                $GLOBALS['now'] += 10;
                $remaining = null;
                expect_same( [ 'page', $left - 10 ], [ Storage::read( $folder, $key, 600, $remaining ), $remaining ], "The page is used for $left seconds with a file server whose clock is $label ours" );
                $GLOBALS['now'] += $left - 10;
                expect_same( null, Storage::read( $folder, $key, 600 ), "and no longer ($left, $label)" );
            }
        }

        // 檔案的時間改不了：頁面照樣存；只有要提早失效的頁面不存（它會用得太久）。
        $GLOBALS['now'] = \time();
        $fresh();
        $GLOBALS['now'] += 2;
        $folder = str_replace( '/', DIRECTORY_SEPARATOR, $directory );
        $GLOBALS['touchable'] = false;
        foreach ( [ 0 => 'page', 100 => null ] as $shorten => $expected ) {
            Storage::write( $folder, md5( (string) $shorten ), 'page', $shorten );
            expect_same( $expected, Storage::read( $folder, md5( (string) $shorten ), 600 ), "A page that expires $shorten seconds early, on a file server that keeps its own times" );
        }
        expect_same( [ true, 'page' ], [ $write( '/soap/' ), $read( '/soap/' ) ], 'The early store does not need it either' );
        unset( $GLOBALS['touchable'] );

        // 標記的時間在未來一分鐘以上：系統時鐘調回來過。只有一次不寫入，檔案伺服器的時鐘走快時也一樣。
        foreach ( [ -90, 0 ] as $offset ) {
            $GLOBALS['now'] = \time() + $offset;
            $fresh();
            Store::invalidatePath( $directory, '/soap/' );
            foreach ( [ '.epoch' => $directory . '/.epoch', 'the mark of the page' => $mark( '/soap/' ) ] as $label => $target ) {
                touch( $target, $GLOBALS['now'] + 600 );
                expect_same( [ false, $GLOBALS['now'] ], [ $write( '/soap/' ), modified( $target ) ], "$label from the future holds back one render and becomes a purge of this moment ($offset)" );
                $GLOBALS['now'] += 2;
                expect_same( true, $write( '/soap/' ), "The next render is stored after $label from the future ($offset)" );
                $GLOBALS['now'] += 60;
            }
        }
        // 只在未來一分鐘以內：共用資料夾的另一台主機，時鐘快了一點。標記保持那台主機寫的時間，等我們的時鐘走過它；改掉的話，那台主機上清除
        // 之前就開始的渲染看起來就在清除之後。
        foreach ( [ 2, 60 ] as $ahead ) {
            $GLOBALS['now'] = \time();
            $fresh();
            Store::invalidatePath( $directory, '/soap/' );
            foreach ( [ '.epoch' => $directory . '/.epoch', 'the mark of the page' => $mark( '/soap/' ) ] as $label => $target ) {
                $written = $GLOBALS['now'] + $ahead;
                touch( $target, $written );
                expect_same( [ false, true, $written ], [ $write( '/soap/' ), Store::invalidatePath( $directory, '/another/' ), modified( $target ) ], "$label from a server $ahead seconds ahead keeps its time" );
                $GLOBALS['now'] += $ahead;
                expect_same( false, $write( '/soap/' ), "Nothing is stored until our clock has passed $label ($ahead)" );
                $GLOBALS['now'] += 1;
                expect_same( true, $write( '/soap/' ), "and then it is ($label, $ahead)" );
                $GLOBALS['now'] += 60;
            }
        }

        // 清除全站時系統時鐘快了 $ahead 秒，之後調回來：調回來之後清除的頁面，標記比那次全站清除「早」，但不能因此被回收，否則舊的價格會
        // 復活。不論中間有沒有人渲染別的頁面，也不論回收的時候時鐘走到那個時間了沒有。清除頁面時離那次全站清除 15 秒：76 與 75 剛好是相差
        // 一分鐘以上與以內。
        foreach ( [ 600, 76, 75, 30, -600 ] as $ahead ) {
            foreach ( [ 'a render soon after' => [ 120, 60 ], 'no render until much later' => [ 0, 1300 ] ] as $label => [ $quiet, $later ] ) {
                $GLOBALS['now'] = \time();
                $fresh();
                $GLOBALS['now'] += 7200 + $ahead;
                Store::invalidateAll( $directory );
                $GLOBALS['now'] += 5;
                expect_same( true, $write( '/soap/', 'price 100' ), "Store a page while the clock is $ahead seconds ahead" );
                $GLOBALS['now'] += 10 - $ahead;
                expect_same( true, Store::invalidatePath( $directory, '/soap/' ), 'Purge it after the clock was set right' );
                expect_same( $ahead - 15 > 60 ? 0 : max( 0, $ahead - 15 ), max( 0, modified( $directory . '/.epoch' ) - modified( $mark( '/soap/' ) ) ),
                    "The time of the site's purge is set to now when it is more than a minute ahead ($ahead seconds, $label)" );
                if ( $quiet > 0 ) {
                    $GLOBALS['now'] += $quiet;
                    $write( '/other/' );
                }
                $GLOBALS['now'] += $later;
                foreach ( $neighbours( '/soap/', 64, 'import' ) as $path ) {
                    Store::invalidatePath( $directory, $path );
                }
                $GLOBALS['now'] += 700;
                expect_same( 'nothing', $read( '/soap/' ), "The purged page never comes back ($ahead seconds, $label)" );
            }
        }

        // 時鐘快了很久（一小時、兩天）時存的副本，調回來之後已經被清除，或時間超過最長效期而不會送出：清理時刪掉，不留到時鐘走到那個時間。
        foreach ( [ 'purged' => [ 3600, true ], 'much too new' => [ 2 * 86400, false ] ] as $label => [ $ahead, $purged ] ) {
            $GLOBALS['now'] = \time();
            $fresh();
            $GLOBALS['now'] += 60 + $ahead;
            expect_same( true, $write( '/soap/' ), 'Store a page while the clock is far ahead' );
            $GLOBALS['now'] += 60 - $ahead;
            expect_same( true, $write( '/other/' ), 'And one after it was set right' );
            if ( $purged ) {
                Store::invalidatePath( $directory, '/soap/' );
            }
            expect_same( 'nothing', $read( '/soap/' ), "A copy that is $label is not shown" );
            expect_same( [ 1, false, true ], [ Store::prune( $directory, 10.0 ), is_file( $file( '/soap/' ) ), is_file( $file( '/other/' ) ) ], "Cleaning up removes a copy that is $label" );
        }

        echo "Store clock checks passed.\n";
    } finally {
        foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
            $entry->isDir() && ! $entry->isLink() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
        }
        rmdir( $root );
    }
}
