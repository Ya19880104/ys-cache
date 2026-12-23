<?php
// 提前快取的容量（YSCacheEarlyStore）。檔案是真的。這裡確認：
// - 每個桶的份數與合計大小都有上限（預設的儲存區在暫存目錄，多半是記憶體）。放不下時從最舊的開始刪，刪到放得下為止；改寫已有的那一份
//   不擠掉別的。
// - 網站自己指定了儲存根目錄（YS_CACHE_STORAGE_ROOT，磁碟上的資料夾）時放寬：常數定義後收不回來，由另一個程序再跑一次。
// - 搜尋結果另外放：字詞再多也擠不掉一般頁面。清除首頁時留著，清除全站時一起失效，也能只刪一份。
// - 清理的時間不夠看完時，每次從不同的桶開始，後面的桶也輪得到。

namespace YangSheep\Cache {
    function random_int( int $min, int $max ): int {
        $GLOBALS['range'] = [ $min, $max ];
        return $GLOBALS['start'] ?? \random_int( $min, $max );
    }

    /** 測試清理的時間預算時，每看一次時間就過了半秒。 */
    function microtime( bool $float = false ) {
        return isset( $GLOBALS['clock'] ) ? $GLOBALS['clock'] += 0.5 : \microtime( $float );
    }
}

namespace {
    use YangSheep\Cache\YSCacheEarlyStore;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
        }
    }

    $own = ( $argv[1] ?? '' ) === 'own';
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-limits-' . bin2hex( random_bytes( 8 ) );
    define( 'ABSPATH', $root . '/public/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    $own && define( 'YS_CACHE_STORAGE_ROOT', $root );
    $_SERVER['DOCUMENT_ROOT'] = ABSPATH;
    mkdir( WP_CONTENT_DIR, 0700, true );
    [ $maxPages, $maxBytes, $maxMarkers ] = $own ? [ 256, 32 * 1048576, 256 ] : [ 32, 4 * 1048576, 64 ];
    $host = 'store.example.test';
    $directory = $root . '/storage';

    /** 副本落在指定桶的路徑。 */
    $in = static function ( string $bucket, int $count, string $prefix ) use ( $host ): array {
        $paths = [];
        for ( $i = 0; count( $paths ) < $count; $i++ ) {
            $path = '/' . $prefix . '-' . $i . '/';
            if ( str_starts_with( hash( 'sha256', $host . "\n" . $path . "\nd" ), $bucket ) ) {
                $paths[] = $path;
            }
        }
        return $paths;
    };
    $write = static function ( string $path, string $text = '' ) use ( $directory, $host ): bool {
        return YSCacheEarlyStore::write( $directory, $host, $path, YSCacheEarlyStore::snapshot( $directory, $path ), [ 'Content-Type: text/html; charset=UTF-8' ],
            '<!doctype html><html><body>' . $text . '</body></html>', 600, 'd' );
    };
    $read = static fn ( string $path ): bool => YSCacheEarlyStore::read( $directory, $host, $path, 'd' ) !== null;
    /** 在桶裡放 $count 個佔位的副本，第 0 個最舊；檔案只有大小沒有內容。 */
    $fill = static function ( string $bucket, int $count, int $size ) use ( $directory ): void {
        is_dir( $directory . '/' . $bucket ) || mkdir( $directory . '/' . $bucket, 0700 );
        for ( $i = 0; $i < $count; $i++ ) {
            $file = sprintf( '%s/%s/filler-%03d.page', $directory, $bucket, $i );
            $handle = fopen( $file, 'wb' );
            ftruncate( $handle, $size );
            fclose( $handle );
            chmod( $file, 0600 );
            touch( $file, time() - 10000 + $i );
        }
    };
    /** 桶裡還在的佔位副本的編號。 */
    $left = static fn ( string $bucket ): array => array_map( static fn ( string $file ): int => (int) substr( $file, -8, 3 ), glob( $directory . '/' . $bucket . '/filler-*.page' ) ?: [] );

    try {
        require dirname( __DIR__ ) . '/src/YSCacheEarlyRequest.php';
        require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
        expect_same( true, YSCacheEarlyStore::initialize( $directory ), 'a new store' );

        // 份數。
        $fill( 'a0', $maxPages - 1, 100 );
        [ $first, $second ] = $in( 'a0', 2, 'count' );
        expect_same( [ true, range( 0, $maxPages - 2 ) ], [ $write( $first ), $left( 'a0' ) ], 'the last free place' );
        expect_same( [ true, range( 0, $maxPages - 2 ) ], [ $write( $first ), $left( 'a0' ) ], 'writing a stored page again replaces only its own copy' );
        expect_same( [ true, range( 1, $maxPages - 2 ), true, true ], [ $write( $second ), $left( 'a0' ), $read( $first ), $read( $second ) ], 'a full bucket drops its oldest copy' );

        // 合計大小：份數還很少，仍然要先騰出空間。
        $fill( 'a1', intdiv( $maxBytes, 1048576 ), 1048576 );
        [ $first, $second ] = $in( 'a1', 2, 'size' );
        expect_same( [ true, range( 1, intdiv( $maxBytes, 1048576 ) - 1 ), true ], [ $write( $first ), $left( 'a1' ), $read( $first ) ], 'a bucket that holds enough bytes drops its oldest copy' );
        expect_same( [ true, range( 1, intdiv( $maxBytes, 1048576 ) - 1 ) ], [ $write( $second ), $left( 'a1' ) ], 'the freed space is used first' );

        // 一份大的要擠掉幾份小的：只刪到放得下為止。
        $fill( 'a2', 20, intdiv( $maxBytes, 20 ) - 1000 );
        [ $large, $again ] = $in( 'a2', 2, 'large' );
        $noise = base64_encode( random_bytes( 330000 ) );
        $needed = (int) ceil( ( 330000 - 20000 ) / ( intdiv( $maxBytes, 20 ) - 1000 ) );
        expect_same( [ true, range( $needed, 19 ), true ], [ $write( $large, $noise ), $left( 'a2' ), $read( $large ) ], 'a large page takes the place of the oldest small ones' );
        expect_same( [ true, range( $needed, 19 ) ], [ $write( $large, strrev( $noise ) ), $left( 'a2' ) ], 'its next version does not count twice' );

        // 不是自己的檔案不刪，也就不寫入。
        mkdir( $directory . '/a3', 0700 );
        $fill( 'a3', $maxPages - 1, 100 );
        mkdir( $directory . '/a3/other.page' );
        touch( $directory . '/a3/other.page', time() - 90000 );
        [ $blocked ] = $in( 'a3', 1, 'blocked' );
        expect_same( [ false, $maxPages - 1, true ], [ $write( $blocked ), count( $left( 'a3' ) ), is_dir( $directory . '/a3/other.page' ) ], 'anything else in the bucket stays' );
        rmdir( $directory . '/a3/other.page' );

        // 清除的標記：滿了才全站換代。
        $marker = static function ( string $bucket, int $count ): array {
            $paths = [];
            for ( $i = 0; count( $paths ) < $count; $i++ ) {
                if ( str_starts_with( hash( 'sha256', '/mark-' . $i ), $bucket ) ) {
                    $paths[] = '/mark-' . $i . '/';
                }
            }
            return $paths;
        };
        $marked = $marker( 'a4', $maxMarkers + 1 );
        $epoch = file_get_contents( $directory . '/.epoch' );
        foreach ( array_slice( $marked, 0, $maxMarkers ) as $path ) {
            YSCacheEarlyStore::invalidatePath( $directory, $path );
        }
        expect_same( [ $maxMarkers, $epoch ], [ count( glob( $directory . '/a4/*.generation' ) ), file_get_contents( $directory . '/.epoch' ) ], 'one mark for each cleared page' );
        YSCacheEarlyStore::invalidatePath( $directory, $marked[ $maxMarkers ] );
        expect_same( false, $epoch === file_get_contents( $directory . '/.epoch' ), 'more than that clears the site' );

        if ( ! $own ) {
            // 清理的時間不夠：從隨機的桶開始，繞一圈。
            foreach ( [ 'a0', 'a1', 'a2', 'a3', 'a4' ] as $bucket ) {
                array_map( 'unlink', glob( $directory . '/' . $bucket . '/*' ) );
                @unlink( $directory . '/' . $bucket . '/.pending' );
                rmdir( $directory . '/' . $bucket );
            }
            foreach ( $in( '00', 9, 'valid' ) as $path ) {
                $write( $path );
            }
            $prune = static function ( int $start, float $budget ) use ( $directory, $fill, $left ): array {
                $fill( '00', 1, 10 );
                $fill( '7f', 1, 10 );
                $fill( 'f0', 1, 10 );
                [ $GLOBALS['start'], $GLOBALS['clock'] ] = [ $start, 1000.0 ];
                $removed = YSCacheEarlyStore::prune( $directory, $budget );
                unset( $GLOBALS['start'], $GLOBALS['clock'] );
                return [ $removed, count( $left( '00' ) ), count( $left( '7f' ) ), count( $left( 'f0' ) ) ];
            };
            expect_same( [ 0, 1, 1, 1 ], $prune( 0, 2.0 ), 'the copies in the first bucket take all the time' );
            expect_same( [ 0, 2 ], $GLOBALS['range'], 'any of the buckets can be the first' );
            expect_same( [ 2, 1, 0, 0 ], $prune( 1, 2.0 ), 'another pass starts elsewhere' );
            expect_same( [ 1, 1, 1, 0 ], $prune( 2, 2.0 ), 'and another' );
            expect_same( [ 3, 0, 0, 0 ], $prune( 2, 60.0 ), 'with enough time every bucket is cleaned' );
            expect_same( 9, count( glob( $directory . '/00/*.page' ) ), 'the valid copies stay' );
        }

        // 搜尋結果（網址有 s=）：放在自己的桶裡，份數與大小的上限相同。
        $query = static fn ( string $word ): string => 'ct_post_type=post%3aproduct&s=' . $word;
        $bucketOf = static fn ( string $word ): string => 's' . hash( 'sha256', $host . "\n/\nd\n?" . $query( $word ) )[0];
        $search = static function ( string $word, ?array $snapshot = null ) use ( $directory, $host, $query ): bool {
            return YSCacheEarlyStore::write( $directory, $host, '/', $snapshot ?? YSCacheEarlyStore::snapshot( $directory, '/', $query( $word ) ), [ 'Content-Type: text/html; charset=UTF-8' ],
                '<!doctype html><html><body>' . $word . '</body></html>', 600, 'd', '', null, $query( $word ) );
        };
        $found = static fn ( string $word ): array => [ YSCacheEarlyStore::read( $directory, $host, '/', 'd', $query( $word ) ) !== null,
            YSCacheEarlyStore::cached( $directory, $host, '/', 'd', null, $query( $word ) ) ];
        expect_same( [ true, true ], [ $write( '/' ), $read( '/' ) ], 'the home page' );
        $fill( $bucketOf( 'soap' ), $maxPages, 100 );
        $before = glob( $directory . '/[0-9a-f][0-9a-f]/*.page' );
        expect_same( [ true, range( 1, $maxPages - 1 ), [ true, true ] ], [ $search( 'soap' ), $left( $bucketOf( 'soap' ) ), $found( 'soap' ) ], 'a search only takes the place of an older search' );
        for ( $i = 0; $i < 40; $i++ ) {
            $search( 'word-' . $i );
        }
        expect_same( $before, glob( $directory . '/[0-9a-f][0-9a-f]/*.page' ), 'however many words are searched, the other pages stay' );
        expect_same( [ [ true, true ], [ true, true ] ], [ $found( 'word-0' ), $found( 'word-39' ) ], 'each search has its own copy' );
        expect_same( [ true, true, false, false ], array_map( [ YSCacheEarlyStore::class, 'searches' ], [ 's=soap', 'ct_post_type=x&s=', 'colors=red', '' ] ), 'only the parameter s makes a search' );
        expect_same( count( $before ) + count( glob( $directory . '/s[0-9a-f]/*.page' ) ), YSCacheEarlyStore::stats( $directory )['entries'], 'the settings page counts searches too' );
        // 首頁幾乎每次改內容都會清除：搜尋結果不跟著清，也不影響還在渲染的搜尋。
        $snapshot = YSCacheEarlyStore::snapshot( $directory, '/', $query( 'slow' ) );
        expect_same( [ true, false, [ true, true ] ], [ YSCacheEarlyStore::invalidatePath( $directory, '/' ), $read( '/' ), $found( 'soap' ) ], 'clearing the home page keeps the searches' );
        expect_same( [ true, [ true, true ] ], [ $search( 'slow', $snapshot ), $found( 'slow' ) ], 'a search that was rendering meanwhile is stored' );
        expect_same( [ true, [ false, false ], [ true, true ] ], [ YSCacheEarlyStore::remove( $directory, $host, '/', 'd', $query( 'word-0' ) ), $found( 'word-0' ), $found( 'word-1' ) ], 'one search can be removed on its own' );
        expect_same( true, YSCacheEarlyStore::remove( $directory, $host, '/', 'd', $query( 'word-0' ) ), 'removing it again changes nothing' );
        $snapshot = YSCacheEarlyStore::snapshot( $directory, '/', $query( 'late' ) );
        expect_same( [ true, [ false, false ], false ], [ YSCacheEarlyStore::invalidateAll( $directory ), $found( 'soap' ), $search( 'late', $snapshot ) ], 'clearing the site clears the searches' );
        expect_same( true, $search( 'soap' ), 'stored again' );
        array_map( 'unlink', glob( $directory . '/' . $bucketOf( 'soap' ) . '/filler-*.page' ) ?: [] );
        array_map( static fn ( string $file ): bool => touch( $file, time() - 60 ), glob( $directory . '/s[0-9a-f]/*.page' ) );
        YSCacheEarlyStore::prune( $directory, 30.0 );
        expect_same( [ 1, [ true, true ] ], [ count( glob( $directory . '/s[0-9a-f]/*.page' ) ), $found( 'soap' ) ], 'the hourly cleanup removes searches that nobody can get any more' );
        // 一般頁面不能用這個方法刪：它們的世代標記還在，正在渲染的舊內容才擋得住。
        expect_same( [ true, false, true ], [ $write( '/kept/' ), YSCacheEarlyStore::remove( $directory, $host, '/kept/', 'd' ), $read( '/kept/' ) ], 'pages are cleared, not removed' );

        if ( ! $own ) {
            exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' own 2>&1', $output, $code );
            expect_same( [ 0, 'Early cache limit tests passed.' ], [ $code, end( $output ) ], 'with an own storage root: ' . implode( "\n", $output ) );
        }
        echo "Early cache limit tests passed.\n";
    } finally {
        $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $files as $entry ) {
            $entry->isDir() && ! $entry->isLink() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
        }
        rmdir( $root );
    }
}
