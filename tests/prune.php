<?php
// 內嵌本機快取的清理（YSCacheStorage::prune()）。檔案是真的。這裡確認：
// - 判斷與讀取時完全相同：read() 會當成沒有的頁面檔（過期、空檔、超過大小上限）被刪，read() 讀得到的都留著。
// - 只碰儲存區單一字元桶底下的頁面檔與一小時以上的暫存檔；別的檔案、.lock、提前快取的資料夾、符號連結都不動。
// - 有時間預算，用完就停，下一次接著做；拿不到桶鎖（正在寫入）的桶略過。
// 排程與兩個儲存區的呼叫見 tests/prune-schedule.php。

namespace YangSheep\Cache {
    /** 每次詢問時間都前進半秒：時間預算不必真的等。 */
    function microtime( bool $float = false ): float {
        return $GLOBALS['clock'] += 0.5;
    }
}

namespace {
    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    define( 'ABSPATH', sys_get_temp_dir() . '/' );

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
        }
    }

    function remove_tree( string $path ): void {
        if ( is_link( $path ) || is_file( $path ) ) {
            @unlink( $path );
            return;
        }
        foreach ( is_dir( $path ) ? scandir( $path ) : [] as $name ) {
            if ( $name !== '.' && $name !== '..' ) {
                remove_tree( $path . '/' . $name );
            }
        }
        @rmdir( $path );
    }

    require dirname( __DIR__ ) . '/src/YSCacheStorage.php';
    use YangSheep\Cache\YSCacheStorage as Storage;

    $GLOBALS['clock'] = 1000.0;
    $directory = sys_get_temp_dir() . '/ys-cache-prune-test-' . bin2hex( random_bytes( 4 ) );
    mkdir( $directory, 0700 );
    // write() 檢查暫存檔就在桶裡：路徑的分隔符號要一致（Windows 的 realpath 全是反斜線）。
    $directory = realpath( $directory );
    $ttl = 600;
    $key = static fn ( string $first, int $n ): string => $first . substr( hash( 'sha256', $first . $n ), 1 );
    $page = static fn ( string $key ): string => $GLOBALS['directory'] . '/' . $key[0] . '/' . $key . '.html';
    $GLOBALS['directory'] = $directory;

    // 用真的 write() 寫入，再調整修改時間。
    $keys = [];
    foreach ( [ 'fresh', 'almost', 'exact', 'old', 'ahead', 'future' ] as $n => $name ) {
        $keys[ $name ] = $key( 'a', $n );
        Storage::write( $directory, $keys[ $name ], '<html>' . $name . '</html>' );
    }
    touch( $page( $keys['almost'] ), time() - $ttl + 30 );
    touch( $page( $keys['exact'] ), time() - $ttl );
    touch( $page( $keys['old'] ), time() - 86400 );
    // 系統時鐘走快時寫入、之後才調回來：說不出是多久以前寫的，超過一分鐘就當成沒有，不然會比設定的壽命多留那麼久。
    touch( $page( $keys['ahead'] ), time() + 50 );
    touch( $page( $keys['future'] ), time() + 3600 );
    // 另一頁寫入時比設定的壽命短（頁面裡的 nonce 較早失效）：修改時間已往前調，讀取時提早過期，清理也一樣。
    $keys['bucket-b'] = $key( 'b', 1 );
    Storage::write( $directory, $keys['bucket-b'], '<html>b</html>', $ttl );
    $keys['empty'] = $key( 'c', 1 );
    mkdir( $directory . '/c', 0700 );
    file_put_contents( $page( $keys['empty'] ), '' );
    $keys['huge'] = $key( 'c', 2 );
    file_put_contents( $page( $keys['huge'] ), str_repeat( 'x', 1048577 ) );
    $keys['limit'] = $key( 'c', 3 );
    file_put_contents( $page( $keys['limit'] ), str_repeat( 'x', 1048576 ) );

    // 不是頁面檔的東西。
    file_put_contents( $directory . '/a/notes.txt', 'keep' );
    touch( $directory . '/a/notes.txt', time() - 86400 );
    file_put_contents( $directory . '/a/abc.html', 'short name' );
    touch( $directory . '/a/abc.html', time() - 86400 );
    file_put_contents( $directory . '/a/.ys-old', 'leftover' );
    touch( $directory . '/a/.ys-old', time() - 7200 );
    file_put_contents( $directory . '/a/.ys-new', 'being written' );
    mkdir( $directory . '/early/00', 0700, true );
    file_put_contents( $directory . '/early/00/' . str_repeat( 'a', 64 ) . '.page', 'early cache' );
    touch( $directory . '/early/00/' . str_repeat( 'a', 64 ) . '.page', time() - 86400 );
    file_put_contents( $directory . '/tag-index.txt', 'index' );
    touch( $directory . '/tag-index.txt', time() - 86400 );
    mkdir( $directory . '/ab', 0700 );
    file_put_contents( $directory . '/ab/' . str_repeat( 'a', 64 ) . '.html', 'two character bucket' );
    touch( $directory . '/ab/' . str_repeat( 'a', 64 ) . '.html', time() - 86400 );
    $linked = false;
    $target = $directory . '/outside-target.txt';
    file_put_contents( $target, 'outside' );
    touch( $target, time() - 86400 );
    $linkName = $directory . '/a/' . $key( 'a', 77 ) . '.html';
    if ( @symlink( $target, $linkName ) ) {
        $linked = true;
    }

    // 清理前先問讀取器：哪些頁面它會當成沒有。
    $stale = [];
    $kept = [];
    foreach ( $keys as $name => $pageKey ) {
        if ( Storage::read( $directory, $pageKey, $ttl ) === null ) {
            $stale[] = $name;
        } else {
            $kept[] = $name;
        }
    }
    sort( $stale );
    sort( $kept );
    expect_same( [ 'bucket-b', 'empty', 'exact', 'future', 'huge', 'old' ], $stale, 'The reader treats these as missing (expired, shortened, empty, over the size limit, from the future)' );
    expect_same( [ 'ahead', 'almost', 'fresh', 'limit' ], $kept, 'And serves these' );

    $removed = Storage::prune( $directory, $ttl, 1000.0 );
    $left = [];
    foreach ( $keys as $name => $pageKey ) {
        if ( is_file( $page( $pageKey ) ) ) {
            $left[] = $name;
        }
    }
    sort( $left );
    expect_same( $kept, $left, 'Prune removes exactly the pages the reader no longer serves' );
    expect_same( 7, $removed, 'Six pages plus the old leftover temporary file' );
    foreach ( [ 'a/notes.txt', 'a/abc.html', 'a/.ys-new', 'early/00/' . str_repeat( 'a', 64 ) . '.page', 'tag-index.txt', 'ab/' . str_repeat( 'a', 64 ) . '.html', 'outside-target.txt' ] as $other ) {
        expect_same( true, is_file( $directory . '/' . $other ), 'Prune leaves ' . $other . ' alone' );
    }
    expect_same( false, is_file( $directory . '/a/.ys-old' ), 'A temporary file left for over an hour is removed' );
    if ( $linked ) {
        expect_same( true, is_link( $linkName ) && is_file( $target ), 'A symbolic link is never followed or removed' );
    }
    expect_same( 0, Storage::prune( $directory, $ttl ), 'A second pass finds nothing' );
    expect_same( 0, Storage::prune( $directory . '/missing', $ttl ), 'A missing folder is not an error' );
    expect_same( 0, Storage::prune( '', $ttl ), 'An empty path means no storage' );

    // 前面的桶都清空，預算只花在這一段。
    foreach ( [ 'a', 'b', 'c', 'ab', 'early' ] as $folder ) {
        remove_tree( $directory . '/' . $folder );
    }
    // 時間預算：每次檢查前進半秒，預算 2 秒時一次只做幾個，下一次接著做。
    for ( $n = 0; $n < 10; $n++ ) {
        $name = $key( 'd', $n );
        is_dir( $directory . '/d' ) || mkdir( $directory . '/d', 0700 );
        file_put_contents( $page( $name ), 'old' );
        touch( $page( $name ), time() - 86400 );
    }
    $first = Storage::prune( $directory, $ttl, 2.0 );
    expect_same( true, $first > 0 && $first < 10, 'The time budget stops the pass early: ' . $first );
    $total = $first;
    for ( $round = 0; $round < 10 && $total < 10; $round++ ) {
        $total += Storage::prune( $directory, $ttl, 2.0 );
    }
    expect_same( 10, $total, 'The next passes finish the work' );

    // 正在寫入的桶（拿著桶鎖）略過，不刪。
    @mkdir( $directory . '/e', 0700 );
    file_put_contents( $page( $key( 'e', 1 ) ), 'old' );
    touch( $page( $key( 'e', 1 ) ), time() - 86400 );
    $lock = fopen( $directory . '/e/.lock', 'c' );
    flock( $lock, LOCK_EX );
    expect_same( 0, Storage::prune( $directory, $ttl ), 'A bucket that is being written is skipped' );
    expect_same( true, is_file( $page( $key( 'e', 1 ) ) ), 'Its page is still there' );
    flock( $lock, LOCK_UN );
    fclose( $lock );
    expect_same( 1, Storage::prune( $directory, $ttl ), 'Once the writer is done the page goes' );

    remove_tree( $directory );
    echo "Prune tests passed.\n";
}
