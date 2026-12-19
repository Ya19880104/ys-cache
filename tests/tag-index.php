<?php
// 快取標籤的索引與排程（YSCacheTagIndex）。時鐘、儲存區、頁面世代與清除佇列都是替身，檔案是真的。這裡確認：
// - 寫入端：一行的格式，哪些頁面不記，壞行、鎖、大小上限，儲存區不能用或出錯時不影響頁面。
// - 變更端：只附加一行並排程一次，拿不到鎖時照樣記下。
// - 排程：只清除「在變更之前開始渲染、最後一次渲染仍有這個標籤、而且還在快取裡」的頁面；順序、每次的上限、第二次查看、版面共用的清單、
//   佇列的空位、分頁與參數、清除失敗、同時執行、掃描期間的新變更；提前快取與其他快取認出「已經清掉」的方法不同。
// - 壓縮只留有用的行，改寫失敗時舊的內容完整留著；清除全站時清空。
// 標籤本身見 tests/tags.php；每一種變更對應的標籤見 tests/invalidation.php。

namespace YangSheep\Cache\Database {
    /** 頁面世代：$GLOBALS['purged_at'] 是群組最後一次清除的時間；$GLOBALS['database_down'] 為真時清不掉。 */
    final class YSCacheSettingsRepo {
        public static function invalidatePage( string $path, bool $preload = true ): bool {
            $GLOBALS['invalidated'][] = $path . ( $preload ? '' : ' (no preload)' );
            if ( ! empty( $GLOBALS['database_down'] ) ) {
                return false;
            }
            $group = \YangSheep\Cache\YSCacheEarlyStore::groupPath( $path );
            $GLOBALS['purged_at'][ $group ] = (int) $GLOBALS['now'];
            $GLOBALS['cached'] = array_filter( $GLOBALS['cached'], static fn ( string $copy ): bool => \YangSheep\Cache\YSCacheEarlyStore::groupPath( explode( '?', explode( ' ', $copy, 2 )[1], 2 )[0] ) !== $group );
            return true;
        }

        public static function pageGenerations( string $path ): array {
            $GLOBALS['generation_reads'] = ( $GLOBALS['generation_reads'] ?? 0 ) + 1;
            $time = $GLOBALS['purged_at'][ \YangSheep\Cache\YSCacheEarlyStore::groupPath( $path ) ] ?? null;
            return [ 'site', $time === null ? '0' : sprintf( '%010d:%s', $time, 'e1f0' ) ];
        }
    }
}

namespace YangSheep\Cache {
    function time(): int {
        return (int) $GLOBALS['now'];
    }

    function microtime( bool $float = false ): float {
        return $GLOBALS['now'];
    }

    /** 等待讓時鐘前進，不必真的等。 */
    function usleep( int $microseconds ): void {
        $GLOBALS['now'] += $microseconds / 1000000;
    }

    final class YSCache {
        public static function settings(): array {
            return $GLOBALS['settings'];
        }

        public static function delegatesToCloud( array $settings ): bool {
            return ! empty( $settings['cloud'] );
        }

        public static function usesLocalHtml( array $settings ): bool {
            return ! empty( $settings['local'] );
        }

        public static function usesNginx( array $settings ): bool {
            return ! empty( $settings['nginx'] );
        }

        public static function usesLiteSpeed( array $settings ): bool {
            return ! empty( $settings['litespeed'] );
        }

        public static function hasEdgeHtml( array $settings ): bool {
            return ! empty( $settings['edge'] );
        }
    }

    final class YSCacheStorage {
        public static function directory(): string {
            return $GLOBALS['storage'];
        }

        public static function location(): string {
            return $GLOBALS['storage'];
        }
    }

    final class YSCacheTags {
        public static function recording(): bool {
            return $GLOBALS['recording'];
        }

        public static function tags( string $html ): string {
            return $html === 'throw' ? throw new \RuntimeException( 'fixture' ) : $html;
        }
    }

    final class YSCacheEarly {
        public static function activeOnSite( array $settings ): bool {
            return ! empty( $settings['early'] ) && empty( $settings['plain_cron'] );
        }

        public static function possible( array $settings ): bool {
            return ! empty( $settings['early'] );
        }

        public static function directory(): string {
            return $GLOBALS['storage'] . '/early';
        }

        public static function storeHost(): string {
            return 'example.test:8443';
        }
    }

    /** 提前快取的儲存區：$GLOBALS['cached'] 是還在的副本（「變體 路徑?參數」）。 */
    final class YSCacheEarlyStore {
        public static function cached( string $directory, string $host, string $path, string $variant, ?string $policy = null, string $query = '' ): bool {
            if ( $directory !== $GLOBALS['storage'] . '/early' || $host !== 'example.test:8443' || $policy !== null || str_contains( $path, '?' ) ) {
                throw new \RuntimeException( 'Unexpected store' );
            }
            $GLOBALS['asked'][] = $variant . ' ' . $path . ( $query === '' ? '' : '?' . $query );
            if ( isset( $GLOBALS['during_scan'] ) ) {
                $callback = $GLOBALS['during_scan'];
                unset( $GLOBALS['during_scan'] );
                $callback();
            }
            return in_array( end( $GLOBALS['asked'] ), $GLOBALS['cached'], true );
        }

        /** 與 src/YSCacheEarlyStore.php 相同的規則。 */
        public static function groupPath( string $path ): string {
            $path = strtolower( rtrim( rawurldecode( $path ), '/' ) );
            $path = (string) preg_replace( '~(?:/page/[0-9]+|/comment-page-[0-9]+|/[0-9]+)\z~', '', $path );
            return $path === '' ? '/' : $path;
        }
    }

    final class YSCacheEnhancePurge {
        public static function room( array $settings ): int {
            return $GLOBALS['room'];
        }

        public static function onTaggedPages( array $settings, array $urls ): void {
            $GLOBALS['queued'] = [ ...$GLOBALS['queued'], ...$urls ];
        }
    }
}

namespace {
    use YangSheep\Cache\YSCacheTagIndex as Index;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    define( 'ABSPATH', __DIR__ );
    set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
        if ( ! ( error_reporting() & $severity ) ) {
            return false;
        }
        throw new ErrorException( $message, 0, $severity, $file, $line );
    } );
    $finished = false;
    $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-tag-index-' . bin2hex( random_bytes( 6 ) );
    register_shutdown_function( static function () use ( &$finished, $folder ): void {
        foreach ( glob( $folder . '/*' ) ?: [] as $file ) {
            is_dir( $file ) ? @rmdir( $file ) : @unlink( $file );
        }
        @rmdir( $folder );
        if ( ! $finished ) {
            fwrite( STDERR, "tests/tag-index.php stopped before the end.\n" );
            exit( 1 );
        }
    } );

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
        }
    }

    function add_action( string $hook, $callback, int $priority = 10, int $arguments = 1 ): void {
        $GLOBALS['actions'][] = [ $hook, $callback, $priority, $arguments ];
    }

    function wp_next_scheduled( string $hook ) {
        return $GLOBALS['scheduled'][ $hook ] ?? false;
    }

    function wp_schedule_single_event( int $time, string $hook ): void {
        expect_same( false, isset( $GLOBALS['scheduled'][ $hook ] ), 'never scheduled twice' );
        $GLOBALS['scheduled'][ $hook ] = $time;
    }

    function wp_clear_scheduled_hook( string $hook ): void {
        unset( $GLOBALS['scheduled'][ $hook ] );
    }

    require dirname( __DIR__ ) . '/src/YSCacheTagIndex.php';

    const NOW = 1800000000.0;
    const HOOK = 'ys_cache_tagged_pages';

    /** 重新開始：空的儲存區、提前快取、沒有排程。 */
    function reset_site( array $settings = [ 'auto_purge' => true, 'local' => true, 'early' => true ] ): void {
        foreach ( glob( $GLOBALS['storage'] . '/*' ) ?: [] as $file ) {
            is_dir( $file ) ? rmdir( $file ) : unlink( $file );
        }
        $GLOBALS['now'] = NOW;
        $GLOBALS['settings'] = $settings;
        $GLOBALS['recording'] = true;
        $GLOBALS['room'] = PHP_INT_MAX;
        $GLOBALS['scheduled'] = [];
        foreach ( [ 'cached', 'asked', 'invalidated', 'queued', 'purged_at' ] as $name ) {
            $GLOBALS[ $name ] = [];
        }
        $GLOBALS['database_down'] = false;
        $GLOBALS['generation_reads'] = 0;
        unset( $GLOBALS['during_scan'] );
    }

    function file_text( string $name ): ?string {
        $file = $GLOBALS['storage'] . '/' . $name;
        return is_file( $file ) ? (string) file_get_contents( $file ) : null;
    }

    /** 一份存進快取的頁面：在 $ago 秒前開始渲染。 */
    function store_page( string $page, string $tags, float $ago = 1000, string $variant = 'd', int $ttl = 28800 ): void {
        $_SERVER['REQUEST_TIME_FLOAT'] = $GLOBALS['now'] - $ago;
        Index::remember( $page, $variant, (int) $GLOBALS['now'] + $ttl, $tags );
        $GLOBALS['cached'][] = $variant . ' ' . $page;
    }

    /** 內容改變，過了 $later 秒之後執行排程；回傳這一次清掉的路徑。 */
    function run_job( float $later = 31 ): array {
        $GLOBALS['now'] += $later;
        $GLOBALS['scheduled'] = [];
        $GLOBALS['invalidated'] = [];
        Index::run();
        return $GLOBALS['invalidated'];
    }

    /** 另一個程序握著鎖時執行。 */
    function while_locked( string $name, callable $callback ) {
        $lock = fopen( $GLOBALS['storage'] . '/' . $name, 'cb' );
        expect_same( true, flock( $lock, LOCK_EX | LOCK_NB ), 'the test holds ' . $name );
        try {
            return $callback();
        } finally {
            fclose( $lock );
        }
    }

    mkdir( $folder, 0700 );
    $GLOBALS['storage'] = $folder;

    // 哪些網站用標籤。
    reset_site();
    foreach ( [
        [ true, [ 'auto_purge' => true, 'local' => true ] ], [ true, [ 'auto_purge' => true, 'nginx' => true ] ], [ true, [ 'auto_purge' => true, 'litespeed' => true ] ],
        [ true, [ 'auto_purge' => true, 'edge' => true ] ], [ false, [ 'auto_purge' => true ] ], [ false, [ 'auto_purge' => false, 'local' => true ] ], [ false, [ 'local' => true ] ],
        [ false, [ 'auto_purge' => true, 'local' => true, 'cloud' => true ] ],
    ] as [ $expected, $settings ] ) {
        expect_same( $expected, Index::wanted( $settings ), 'wanted for ' . json_encode( $settings ) );
    }

    // 寫入端。
    $_SERVER['REQUEST_TIME_FLOAT'] = NOW - 1.23456;
    Index::remember( '/sale/?product=soap', 'd', (int) NOW + 600, '12 ~abcdef +product' );
    $line = "1799999998.765\t1800000600\td\t/sale/?product=soap\t12 ~abcdef +product\n";
    expect_same( $line, file_text( 'tags.tsv' ), 'one line per stored page' );
    expect_same( [], $GLOBALS['scheduled'], 'a stored page does not schedule anything' );
    foreach ( [
        'a short lifetime' => [ '/a/', 'd', (int) NOW + 300, '12' ], 'no tags' => [ '/a/', 'd', (int) NOW + 600, '' ], 'a space in the path' => [ "/a b/", 'd', (int) NOW + 600, '12' ],
        'a tab in the path' => [ "/a\tb/", 'd', (int) NOW + 600, '12' ], 'a raw byte in the path' => [ "/\xE5/", 'd', (int) NOW + 600, '12' ], 'a line break in the variant' => [ '/a/', "d\n", (int) NOW + 600, '12' ],
        'a failing recorder' => [ '/a/', 'd', (int) NOW + 600, 'throw' ], 'too many tags' => [ '/a/', 'd', (int) NOW + 600, str_repeat( 'x', 32768 - strlen( "1799999998.765\t1800000600\td\t/a/\t\n" ) + 1 ) ],
    ] as $what => $arguments ) {
        Index::remember( ...$arguments );
        expect_same( $line, file_text( 'tags.tsv' ), 'not recorded: ' . $what );
    }
    $GLOBALS['recording'] = false;
    Index::remember( '/a/', 'd', (int) NOW + 600, '12' );
    $GLOBALS['recording'] = true;
    $GLOBALS['storage'] = '';
    Index::remember( '/a/', 'd', (int) NOW + 600, '12' );
    $GLOBALS['storage'] = $folder;
    expect_same( $line, file_text( 'tags.tsv' ), 'not recorded without a recorder or a store' );
    expect_same( 0.1, while_locked( 'tags.lock', static function (): float {
        Index::remember( '/a/', 'd', (int) NOW + 600, '12' );
        return round( $GLOBALS['now'] - NOW, 2 );
    } ), 'a visitor waits at most 0.1 s for the lock' );
    expect_same( $line . "1799999998.765\t1800000600\td\t/a/\t12\n", file_text( 'tags.tsv' ), 'and the line is written without it' );
    file_put_contents( $folder . '/tags.tsv', $line );
    Index::remember( '/a/', 'd', (int) NOW + 600, $long = str_repeat( 'x', 32768 - strlen( "1799999998.765\t1800000600\td\t/a/\t\n" ) ) );
    expect_same( strlen( $line ) + 32768, strlen( file_text( 'tags.tsv' ) ), 'the longest line' );
    file_put_contents( $folder . '/tags.tsv', $line . "1799999998.765\t18000" );
    Index::remember( '/b/', 'm', (int) NOW + 900, '5' );
    expect_same( $line . "1799999998.765\t18000\n1799999998.765\t1800000900\tm\t/b/\t5\n", file_text( 'tags.tsv' ), 'a line after an interrupted one' );
    unset( $_SERVER['REQUEST_TIME_FLOAT'] );
    unlink( $folder . '/tags.tsv' );
    Index::remember( '/b/', 'm', (int) NOW + 900, '5' );
    expect_same( "0.000\t1800000900\tm\t/b/\t5\n", file_text( 'tags.tsv' ), 'without a start time every change counts' );

    // 索引太大：超過 16 MB 時排程一次讓它壓縮，超過 32 MB（排程沒有在跑）不再附加。
    $grow = static function ( int $bytes ) use ( $folder ): void {
        $handle = fopen( $folder . '/tags.tsv', 'wb' );
        ftruncate( $handle, $bytes );
        fclose( $handle );
    };
    $grow( 16777216 - 100 );
    store_page( '/c/', '5' );
    expect_same( [], $GLOBALS['scheduled'], 'still small enough' );
    store_page( '/c/', str_repeat( 'x', 100 ) );
    expect_same( [ HOOK => (int) NOW ], $GLOBALS['scheduled'], 'a large index is compacted soon' );
    store_page( '/c/', '5' );
    $grow( 33554433 );
    store_page( '/c/', '5' );
    clearstatcache();
    expect_same( 33554433, filesize( $folder . '/tags.tsv' ), 'an index that nobody processes stops growing' );

    // 變更端。
    reset_site();
    Index::changed( [] );
    $GLOBALS['settings']['auto_purge'] = false;
    Index::changed( [ '12' ] );
    $GLOBALS['settings']['auto_purge'] = true;
    $GLOBALS['storage'] = '';
    Index::changed( [ '12' ] );
    $GLOBALS['storage'] = $folder;
    expect_same( [ null, [] ], [ file_text( 'tags.events' ), $GLOBALS['scheduled'] ], 'nothing to look for' );
    Index::changed( [ '12', '12c', '+post' ] );
    expect_same( "1800000000.000\t12 12c +post\n", file_text( 'tags.events' ), 'one line per request' );
    expect_same( [ HOOK => (int) NOW + 31 ], $GLOBALS['scheduled'], 'looked up once the running renders are stored' );
    $GLOBALS['now'] += 5;
    while_locked( 'tags.lock', static fn () => Index::changed( [ '13' ] ) );
    expect_same( 2, substr_count( file_text( 'tags.events' ), "\n" ), 'a change is kept even without the lock' );
    expect_same( [ HOOK => (int) NOW + 31 ], $GLOBALS['scheduled'], 'scheduled once' );
    file_put_contents( $folder . '/tags.events', str_repeat( 'x', 1048577 ) );
    Index::changed( [ '14' ] );
    expect_same( 1048577, strlen( file_text( 'tags.events' ) ), 'events that nobody processes stop growing' );

    // 基本的一輪：顯示了它、在變更之前開始渲染的頁面。
    reset_site();
    store_page( '/shows/', '12 13', 1000 );
    store_page( '/shows-content/', '12c', 900 );
    store_page( '/other/', '13 120 ~12', 800 );
    store_page( '/same-moment/', '12', 0 );
    store_page( '/later/', '12', -0.5 );
    store_page( '/short/', '12', 1000, 'd', 320 );
    Index::changed( [ '12', '12c' ] );
    expect_same( [], run_job( 20 ), 'the change is too recent' );
    expect_same( [ HOOK => (int) NOW + 80 ], $GLOBALS['scheduled'], 'and comes back later' );
    expect_same( "1800000000.000\t12 12c\n", file_text( 'tags.events' ), 'a recent change stays as it is' );
    expect_same( [ '/shows/', '/shows-content/', '/same-moment/' ], run_job( 301 ), 'pages that show it, oldest first; not the expired one' );
    expect_same( [ HOOK => (int) NOW + 381 ], $GLOBALS['scheduled'], 'a second look follows' );
    expect_same( [ 'https://example.test:8443/shows/', 'https://example.test:8443/shows-content/', 'https://example.test:8443/same-moment/' ], $GLOBALS['queued'], 'the same pages go to the other layers' );
    $GLOBALS['asked'] = [];
    expect_same( [], run_job( 60 ), 'nothing is left' );
    expect_same( [], $GLOBALS['asked'], 'pages that are gone are not looked up again' );
    expect_same( [ [], '' ], [ $GLOBALS['scheduled'], file_text( 'tags.events' ) ], 'and the job stops' );

    // 只有最後一次渲染算數，與檔案裡的順序無關。
    reset_site();
    store_page( '/dropped/', '12', 500 );
    store_page( '/dropped/', '13', 400 );
    store_page( '/added/', '12', 300 );
    store_page( '/added/', '13', 350 );
    store_page( '/dropped/', '12', 200, 'm' );
    Index::changed( [ '12' ] );
    expect_same( [ '/added/', '/dropped/' ], run_job(), 'the latest render of each copy' );

    // 已經不在快取裡的副本：不清、不佔名額、留下註記；同一個群組清過一次就夠。
    reset_site();
    foreach ( range( 1, 25 ) as $n ) {
        store_page( '/gone-' . $n . '/', '12', 1000 - $n );
    }
    $GLOBALS['cached'] = [];
    store_page( '/kept/', '12', 100 );
    store_page( '/kept/', '12', 99, 'm' );
    store_page( '/kept/page/2/', '12', 98 );
    store_page( '/kept/?product=soap?x', '12', 97 );
    Index::changed( [ '12' ] );
    expect_same( [ '/kept/' ], run_job(), 'only the copies that are still there' );
    expect_same( [ 'd /kept/', 'm /kept/', 'd /kept/page/2/', 'd /kept/?product=soap?x' ], array_slice( $GLOBALS['asked'], 25 ), 'every copy was looked up once' );
    $GLOBALS['asked'] = [];
    store_page( '/kept/', '12', -1 );
    run_job( 60 );
    expect_same( [], $GLOBALS['asked'], 'a new copy is not outdated, the old ones are gone' );
    reset_site();
    store_page( '/gone/', '12' );
    store_page( '/gone-too/', '13' );
    $GLOBALS['cached'] = [];
    Index::changed( [ '12', '13' ] );
    expect_same( [ [], '', [] ], [ run_job(), file_text( 'tags.events' ), $GLOBALS['scheduled'] ], 'nothing to look up again when every copy was gone' );

    // 分頁：清的是主頁的群組，預載補上的也是主頁。送到其他快取的是實際的網址。
    foreach ( [ '/shop/page/2/' => '/shop/', '/shop/page/2' => '/shop', '/page/3/' => '/', '/page/3' => '/', '/post/comment-page-2/' => '/post/', '/post/2/' => '/post/2/', '/2026/12/' => '/2026/12/', '/page/' => '/page/', '/homepage/2/' => '/homepage/2/' ] as $path => $main ) {
        reset_site();
        store_page( $path, '12' );
        Index::changed( [ '12' ] );
        expect_same( [ [ $main ], [ 'https://example.test:8443' . $path ] ], [ run_job(), $GLOBALS['queued'] ], 'the page cleared for ' . $path );
    }

    // 每次最多 20 頁：有編號或連結的在前，只有清單的在後，同一類先清最早的；其餘一分鐘後。
    reset_site();
    foreach ( range( 15, 1 ) as $n ) {
        store_page( '/list-' . $n . '/', '+post $product', 5000 - $n );
        store_page( '/link-' . $n . '/', '~abcdef +post', 1000 - $n );
    }
    Index::changed( [ '~abcdef', '+post', '$product' ] );
    $first = run_job();
    expect_same( [ ...array_map( static fn ( int $n ): string => '/link-' . $n . '/', range( 1, 15 ) ), ...array_map( static fn ( int $n ): string => '/list-' . $n . '/', range( 1, 5 ) ) ], $first, 'the first 20 pages' );
    expect_same( array_map( static fn ( int $n ): string => '/list-' . $n . '/', range( 6, 15 ) ), run_job( 60 ), 'the others a minute later' );
    expect_same( [], run_job( 60 ), 'done' );
    expect_same( [], $GLOBALS['scheduled'], 'no more runs' );
    // 還沒輪到的與剛清掉的頁面的標籤都留到下一次。
    reset_site();
    foreach ( range( 1, 15 ) as $n ) {
        store_page( '/old-' . $n . '/', '12', 5000 - $n );
        store_page( '/new-' . $n . '/', '13', 1000 - $n );
    }
    Index::changed( [ '12', '13', '14' ] );
    run_job();
    expect_same( "1800000000.000\t12\n1800000000.000\t13\n", file_text( 'tags.events' ), 'every tag that needs another look' );

    // 變更當下開始、很久才存好的頁面：第二次查看時找到。
    reset_site();
    store_page( '/first/', '12' );
    Index::changed( [ '12' ] );
    expect_same( [ '/first/' ], run_job(), 'the first look' );
    store_page( '/slow/', '12', 32 );
    expect_same( [ '/slow/' ], run_job( 60 ), 'a render that took longer than 30 seconds' );
    expect_same( [], run_job( 60 ), 'the third look finds nothing' );

    // 版面共用的清單：超過 100 個頁面群組時不為了新內容更新；分頁、裝置與參數算同一個。
    foreach ( [ 100, 101 ] as $count ) {
        reset_site();
        foreach ( range( 1, $count ) as $n ) {
            store_page( '/p-' . $n . '/', '+post', 2000 - $n );
            store_page( '/p-' . $n . '/page/2/', '+post', 500, 'm' );
        }
        store_page( '/direct/', '12 +post', 10 );
        $GLOBALS['cached'] = array_values( array_diff( $GLOBALS['cached'], $count === 100 ? [ 'd /direct/' ] : [] ) );
        if ( $count === 100 ) {
            // 100 個群組：把直接顯示的那一頁拿掉，剛好 100 個。
            file_put_contents( $folder . '/tags.tsv', preg_replace( '~^.*\t/direct/\t.*\n~m', '', file_text( 'tags.tsv' ) ) );
        }
        Index::changed( [ '12', '+post' ] );
        expect_same( $count === 100 ? 20 : 1, count( run_job() ), $count . ' pages with the same list' );
        expect_same( $count === 100, str_contains( file_text( 'tags.events' ), '+post' ), 'the list is ' . ( $count === 100 ? 'kept' : 'dropped' ) );
    }

    reset_site();
    foreach ( range( 1, 40 ) as $n ) {
        foreach ( [ '', '?color=red', '?color=blue' ] as $query ) {
            store_page( '/p-' . $n . '/' . $query, '+post' );
        }
    }
    Index::changed( [ '+post' ] );
    expect_same( 20, count( run_job() ), '40 pages in three versions are still 40 pages' );

    // 清除佇列的空位（CDN 或主機快取）：不超過它；沒有空位時整批留著。
    reset_site();
    foreach ( range( 1, 6 ) as $n ) {
        store_page( '/q-' . $n . '/', '12', 1000 - $n );
    }
    Index::changed( [ '12' ] );
    $GLOBALS['room'] = 0;
    expect_same( [], run_job(), 'the queue is full' );
    expect_same( "1800000000.000\t12\n", file_text( 'tags.events' ), 'the change waits' );
    $GLOBALS['room'] = 4;
    expect_same( [ '/q-1/', '/q-2/', '/q-3/', '/q-4/' ], run_job( 60 ), 'as many as fit' );
    expect_same( [ '/q-5/', '/q-6/' ], run_job( 60 ), 'the rest' );

    // 提前快取以外的快取：看頁面世代的時間；同一秒清掉的不確定，再清一次；協定取自變體。
    foreach ( [ [ 'auto_purge' => true, 'local' => true ], [ 'auto_purge' => true, 'nginx' => true ] ] as $settings ) {
        reset_site( $settings );
        store_page( '/plain/', '12', 500, 'h1234' );
        store_page( '/secure/', '12', 400, 's1234' );
        store_page( '/secure/', '12', 399, 's5678' );
        store_page( '/cleared/', '12', 300, 's1234' );
        store_page( '/again/', '12', 200.5, 's1234' );
        store_page( '/same/', '12', 150, 's1234' );
        $GLOBALS['purged_at'] = [ '/cleared' => (int) NOW - 299, '/again' => (int) NOW - 201, '/same' => (int) NOW - 150, '/plain' => (int) NOW - 600 ];
        Index::changed( [ '12' ] );
        expect_same( [ '/plain/', '/secure/', '/again/', '/same/' ], run_job(), 'copies made after the last purge of their page' );
        expect_same( [ 'http://example.test:8443/plain/', 'https://example.test:8443/secure/', 'https://example.test:8443/again/', 'https://example.test:8443/same/' ], $GLOBALS['queued'], 'with the scheme of the visitor' );
        expect_same( [], $GLOBALS['asked'], 'the early store is not involved' );
        $GLOBALS['generation_reads'] = 0;
        expect_same( [], run_job( 60 ), 'nothing is left' );
        expect_same( 0, $GLOBALS['generation_reads'], 'and nothing is asked again' );
    }
    // WP-Cron 的請求看不出 HTTPS、命令列：提前快取仍然是它的。
    reset_site( [ 'auto_purge' => true, 'local' => true, 'early' => true, 'plain_cron' => true ] );
    store_page( '/early/', '12' );
    Index::changed( [ '12' ] );
    expect_same( [ [ '/early/' ], [ 'd /early/' ] ], [ run_job(), $GLOBALS['asked'] ], 'the early store is asked from a plain cron request' );

    // 清不掉：留到下一次，不送到其他快取。
    reset_site();
    store_page( '/stuck/', '12' );
    Index::changed( [ '12' ] );
    $GLOBALS['database_down'] = true;
    expect_same( [ [ '/stuck/' ], [] ], [ run_job(), $GLOBALS['queued'] ], 'a purge that fails' );
    $GLOBALS['database_down'] = false;
    expect_same( [ [ '/stuck/' ], [ 'https://example.test:8443/stuck/' ] ], [ run_job( 60 ), $GLOBALS['queued'] ], 'is tried again' );

    // 掃描期間又有變更：留著。草稿之後再發佈：兩次變更各自算，標籤的時間取最晚的。
    reset_site();
    store_page( '/one/', '12', 100 );
    store_page( '/two/', '13', -40 );
    Index::changed( [ '12' ] );
    $GLOBALS['during_scan'] = static fn () => Index::changed( [ '13' ] );
    expect_same( [ '/one/' ], run_job( 50 ), 'the settled change' );
    expect_same( "1800000050.000\t13\n1800000000.000\t12\n", file_text( 'tags.events' ), 'a change during the scan is kept' );
    expect_same( [ '/two/' ], run_job( 60 ), 'and found later' );
    reset_site();
    Index::changed( [ '12' ] );
    store_page( '/between/', '12', -10 );
    $GLOBALS['now'] += 20;
    Index::changed( [ '12' ] );
    expect_same( [ '/between/' ], run_job(), 'the later of two changes counts' );
    // 等鎖時，較早的變更可能寫在較晚的後面：還不能查的全部留著，其他的照常處理。
    reset_site();
    store_page( '/one/', '12' );
    $waiting = sprintf( "%.3F\t13\n%.3F\t14 15\n", NOW + 25, NOW + 30 );
    file_put_contents( $folder . '/tags.events', $waiting . sprintf( "%.3F\t12\n", NOW ) );
    expect_same( [ '/one/' ], run_job( 40 ), 'an older change written after newer ones' );
    expect_same( $waiting . "1800000000.000\t12\n", file_text( 'tags.events' ), 'every recent change is kept' );

    // 同時只有一個排程在跑；沒有儲存區或不用標籤時什麼都不做。
    reset_site();
    store_page( '/a/', '12' );
    Index::changed( [ '12' ] );
    $events = file_text( 'tags.events' );
    expect_same( [], while_locked( 'tags-run.lock', static fn (): array => run_job() ), 'another run is active' );
    expect_same( [ HOOK => (int) NOW + 91 ], $GLOBALS['scheduled'], 'so it comes back' );
    $GLOBALS['settings']['auto_purge'] = false;
    expect_same( [ [], [] ], [ run_job(), $GLOBALS['scheduled'] ], 'tags are off' );
    $GLOBALS['settings']['auto_purge'] = true;
    $GLOBALS['storage'] = '';
    expect_same( [ [], [] ], [ run_job(), $GLOBALS['scheduled'] ], 'a command line without the store' );
    $GLOBALS['storage'] = $folder;
    expect_same( $events, file_text( 'tags.events' ), 'the change is still there' );

    // 變更檔改寫不了（鎖被占住、暫存檔建不了）：變更留著，頁面不會再清一次。
    expect_same( [ '/a/' ], while_locked( 'tags.lock', static fn (): array => run_job() ), 'the index can be read without the lock' );
    expect_same( [ $events, true ], [ file_text( 'tags.events' ), isset( $GLOBALS['scheduled'][ HOOK ] ) ], 'the change stays and is looked up again' );
    mkdir( $folder . '/tags.events.new' );
    expect_same( [], run_job( 60 ), 'already cleared' );
    expect_same( [ $events, true ], [ file_text( 'tags.events' ), isset( $GLOBALS['scheduled'][ HOOK ] ) ], 'the change stays when it cannot be rewritten' );
    rmdir( $folder . '/tags.events.new' );
    run_job( 60 );
    expect_same( [ '', [] ], [ file_text( 'tags.events' ), $GLOBALS['scheduled'] ], 'and goes away afterwards' );

    // 壞掉的行：略過，不影響其他行。
    reset_site();
    file_put_contents( $folder . '/tags.tsv', "\n\t\t\t\t\n1\t2\t3\n1799999000.000\t1800009999\td\t/x/\t12\t12\n1799999000.000\tsoon\td\t/y/\t12\n" );
    store_page( '/good/', '12' );
    // 變更檔最後一行寫到一半：標籤可能被截短成另一個。
    store_page( '/one/', '1' );
    file_put_contents( $folder . '/tags.tsv', "1799999000.000\t1800009999\td\t/cut/\t12", FILE_APPEND );
    $GLOBALS['cached'][] = 'd /cut/';
    file_put_contents( $folder . '/tags.events', "\n1800000000.000\nx\t12\n1800000000.000\t12\n1800000000.000\t1" );
    expect_same( [ '/good/' ], run_job(), 'broken lines' );

    // 壓縮：超過 1 MB、一半以上沒用時，每個副本只留最後一行；去掉到期與不在快取裡的。
    reset_site();
    $padding = str_repeat( ' 7', 5000 );
    foreach ( range( 1, 60 ) as $round ) {
        store_page( '/busy/', '12' . $padding, 1000 - $round );
        store_page( '/busy/', '13' . $padding, 1000 - $round, 'm' );
    }
    store_page( '/expired/', '9', 2000, 'd', 310 );
    store_page( '/quiet/', '9', 3000 );
    store_page( '/cleared/', '9', 2500 );
    file_put_contents( $folder . '/tags.tsv', "1799997500.000\t1800028800\td\t/cleared/\t\n", FILE_APPEND );
    Index::changed( [ '99' ] );
    expect_same( [], run_job( 320 ), 'no page shows it' );
    $kept = explode( "\n", rtrim( file_text( 'tags.tsv' ), "\n" ) );
    expect_same( [ "1799999060.000\t1800028800\td\t/busy/\t12" . $padding, "1799999060.000\t1800028800\tm\t/busy/\t13" . $padding, "1799997000.000\t1800028800\td\t/quiet/\t9" ], $kept, 'the compacted index' );
    store_page( '/more/', '8' );
    expect_same( 4, substr_count( file_text( 'tags.tsv' ), "\n" ), 'and new lines follow' );
    // 還不到 1 MB，或大部分有用時不動。
    reset_site();
    foreach ( range( 1, 10 ) as $round ) {
        store_page( '/busy/', '12' . $padding, 1000 - $round );
    }
    $before = file_text( 'tags.tsv' );
    Index::changed( [ '99' ] );
    run_job();
    expect_same( $before, file_text( 'tags.tsv' ), 'a small index is left alone' );
    foreach ( [ 59 => true, 61 => false ] as $superseded => $alone ) {
        reset_site();
        // 最後一輪是有用的那一行。
        foreach ( range( 0, $superseded ) as $round ) {
            store_page( '/busy/', '12' . $padding, 2000 - $round );
        }
        foreach ( range( 1, 59 ) as $n ) {
            store_page( '/useful-' . $n . '/', '12' . $padding );
        }
        $before = file_text( 'tags.tsv' );
        expect_same( true, strlen( $before ) > 1048576, 'a larger index' );
        Index::changed( [ '99' ] );
        run_job();
        expect_same( $alone, $before === file_text( 'tags.tsv' ), 'an index with ' . $superseded . ' old lines and 60 useful ones' );
    }
    // 暫存檔建不了：舊的索引完整留著。
    foreach ( range( 1, 120 ) as $round ) {
        store_page( '/busy/', '12' . $padding, 1000 - $round );
    }
    $before = file_text( 'tags.tsv' );
    mkdir( $folder . '/tags.tsv.new' );
    Index::changed( [ '99' ] );
    run_job();
    expect_same( true, $before === file_text( 'tags.tsv' ), 'an index that cannot be rewritten stays complete' );
    rmdir( $folder . '/tags.tsv.new' );
    // 超過 16 MB：沒有變更也壓縮，只留最近產生的 8 MB。
    reset_site();
    $GLOBALS['now'] = NOW - 10;
    $handle = fopen( $folder . '/tags.tsv', 'wb' );
    $wide = str_repeat( ' 7', 14000 );
    foreach ( range( 1, 650 ) as $n ) {
        fwrite( $handle, sprintf( "%.3F\t%d\td\t/n-%d/\t5%s\n", NOW - 5000 + $n, NOW + 9999, $n, $wide ) );
    }
    fclose( $handle );
    store_page( '/last/', '5', 0 );
    expect_same( [ HOOK => (int) NOW - 10 ], $GLOBALS['scheduled'], 'a very large index is compacted even without changes' );
    expect_same( [], run_job( 0 ), 'nothing to clear' );
    clearstatcache();
    $lines = explode( "\n", rtrim( file_text( 'tags.tsv' ), "\n" ) );
    expect_same( [ true, true ], [ filesize( $folder . '/tags.tsv' ) <= 8388608, filesize( $folder . '/tags.tsv' ) > 8388608 - 2 * 28100 ], 'at most 8 MB' );
    expect_same( [ '/last/', '/n-650/' ], [ explode( "\t", end( $lines ) )[3], explode( "\t", $lines[ count( $lines ) - 2 ] )[3] ], 'the newest pages are kept' );
    expect_same( [], $GLOBALS['scheduled'], 'no further run without changes' );

    // 清除全站：索引與變更都清掉；沒有索引、沒有儲存區或拿不到鎖時不做事。
    reset_site();
    Index::changed( [ '12' ] );
    Index::clear();
    expect_same( true, file_text( 'tags.events' ) !== null, 'nothing to clear without an index' );
    store_page( '/a/', '12' );
    while_locked( 'tags.lock', static fn () => Index::clear() );
    $GLOBALS['storage'] = '';
    Index::clear();
    $GLOBALS['storage'] = $folder;
    expect_same( [ true, true ], [ file_text( 'tags.tsv' ) !== null, file_text( 'tags.events' ) !== null ], 'kept while the lock is taken' );
    Index::clear();
    expect_same( [ null, null ], [ file_text( 'tags.tsv' ), file_text( 'tags.events' ) ], 'a site purge forgets everything' );

    // 掛鉤與停用外掛。
    $GLOBALS['actions'] = [];
    Index::register();
    expect_same( [ [ HOOK, [ Index::class, 'run' ], 10, 0 ] ], $GLOBALS['actions'], 'the scheduled hook' );
    $GLOBALS['scheduled'] = [ HOOK => 5 ];
    Index::cancel();
    expect_same( [], $GLOBALS['scheduled'], 'deactivation removes the event' );

    // 在 wp-config.php 關掉。
    define( 'YS_CACHE_TAGS', false );
    expect_same( false, Index::wanted( [ 'auto_purge' => true, 'local' => true ] ), 'switched off' );

    $finished = true;
    echo "Cache tag index checks passed.\n";
}
