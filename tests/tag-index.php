<?php
// 快取標籤的索引與排程（YSCacheTagIndex）。時鐘、儲存區、頁面世代與清除佇列都是替身，檔案是真的。這裡確認：
// - 寫入端：一行的格式，哪些頁面不記，壞行、鎖、大小上限，儲存區不能用或出錯時不影響頁面。記下的網址，Nginx 與 LiteSpeed 都收。
// - 變更端：只附加一行並排程一次，拿不到鎖時照樣記下。
// - 排程：只清除「在變更之前開始渲染、最後一次渲染仍有這個標籤、而且還在快取裡」的頁面；順序、每次的上限、第二次查看、版面共用的清單、
//   佇列的空位、分頁與參數、清除失敗、同時執行、掃描期間的新變更；提前快取與其他快取認出「已經清掉」的方法不同。先開始卻後存好的渲染；
//   變更沒有排程時的復原。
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
            if ( isset( $GLOBALS['after_clear'] ) ) {
                $callback = $GLOBALS['after_clear'];
                unset( $GLOBALS['after_clear'] );
                $callback();
            }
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

    /** $GLOBALS['disk_full'] 為真時寫不進去。 */
    function fwrite( $handle, string $data ): int|false {
        return empty( $GLOBALS['disk_full'] ) ? \fwrite( $handle, $data ) : false;
    }

    final class YSCache {
        /** $GLOBALS['unreadable']：這次讀不到設定，settings() 給的是預設值。 */
        public static function settings(): array {
            return self::knownSettings() ?? [ 'auto_purge' => true ];
        }

        public static function knownSettings(): ?array {
            return empty( $GLOBALS['unreadable'] ) ? $GLOBALS['settings'] : null;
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

        public static function searches( string $query ): bool {
            return str_starts_with( $query, 's=' ) || str_contains( $query, '&s=' );
        }

        /** 只刪一份搜尋結果。 */
        public static function remove( string $directory, string $host, string $path, string $variant, string $query = '' ): bool {
            if ( $directory !== $GLOBALS['storage'] . '/early' || $host !== 'example.test:8443' ) {
                throw new \RuntimeException( 'Unexpected store' );
            }
            $GLOBALS['removed'][] = $variant . ' ' . $path . '?' . $query;
            $GLOBALS['cached'] = array_diff( $GLOBALS['cached'], [ end( $GLOBALS['removed'] ) ] );
            return true;
        }

        /** 與 src/YSCacheEarlyStore.php 相同的規則。 */
        public static function groupPath( string $path ): string {
            $path = strtolower( rtrim( rawurldecode( $path ), '/' ) );
            $path = (string) preg_replace( '~(?:/page/[0-9]+|/comment-page-[0-9]+|/[0-9]+)\z~', '', $path );
            return $path === '' ? '/' : $path;
        }
    }

    /** 重新讀取排程清單（tests/cron-list.php 驗證）。 */
    final class YSCacheCatchUp {
        public static function reloadSchedule(): void {}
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

namespace LiteSpeed {
    final class Tag {
        public static function get_uri_tag( string $path ): string {
            return 'URL.' . $path;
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

    function wp_parse_url( string $url ) {
        return parse_url( $url );
    }

    /** 這次請求的使用者能不能編輯內容：$GLOBALS['editor']。 */
    function current_user_can( string $capability ): bool {
        expect_same( 'edit_posts', $capability, 'the capability that marks an editor' );
        return ! empty( $GLOBALS['editor'] );
    }

    function wp_doing_cron(): bool {
        return ! empty( $GLOBALS['doing_cron'] );
    }

    /** $GLOBALS['filters'] 裡有的篩選器回傳那個值。 */
    function apply_filters( string $hook, $value ) {
        return array_key_exists( $hook, $GLOBALS['filters'] ) ? $GLOBALS['filters'][ $hook ] : $value;
    }

    require dirname( __DIR__ ) . '/src/YSCacheTagIndex.php';
    require dirname( __DIR__ ) . '/src/YSCacheNginx.php';
    require dirname( __DIR__ ) . '/src/YSCacheLiteSpeed.php';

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
        foreach ( [ 'cached', 'asked', 'invalidated', 'queued', 'purged_at', 'removed' ] as $name ) {
            $GLOBALS[ $name ] = [];
        }
        $GLOBALS['database_down'] = false;
        $GLOBALS['generation_reads'] = 0;
        $GLOBALS['editor'] = false;
        $GLOBALS['doing_cron'] = false;
        $GLOBALS['filters'] = [];
        unset( $GLOBALS['during_scan'], $GLOBALS['after_clear'], $GLOBALS['disk_full'] );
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

    /**
     * 很多份頁面，一次寫好（格式與 store_page() 寫出來的相同，見「寫入端」）。
     *
     * @param array<array{0:string,1:string,2?:float,3?:string}> $pages 頁面、標籤、幾秒前開始渲染、變體。
     */
    function store_pages( array $pages ): void {
        $lines = '';
        foreach ( $pages as $page ) {
            [ $path, $tags, $ago, $variant ] = $page + [ 2 => 1000, 3 => 'd' ];
            $lines .= sprintf( "%.3F\t%d\t%s\t%s\t%s\n", $GLOBALS['now'] - $ago, (int) $GLOBALS['now'] + 28800, $variant, $path, $tags );
            $GLOBALS['cached'][] = $variant . ' ' . $path;
        }
        file_put_contents( $GLOBALS['storage'] . '/tags.tsv', $lines, FILE_APPEND );
    }

    /** 內容改變，過了 $later 秒之後執行排程；回傳這一次清掉的路徑。 */
    function run_job( float $later = 31 ): array {
        $GLOBALS['now'] += $later;
        $GLOBALS['scheduled'] = [];
        $GLOBALS['invalidated'] = [];
        $GLOBALS['removed'] = [];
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

    // 網址：只記 WordPress 固定網址會有的字元。這裡的網址是訪客要求過的，Nginx 或 LiteSpeed 不接受的就清不掉。每一個字元都試，原樣與編碼過
    // 的：記下的，兩邊都要接受。
    unlink( $folder . '/tags.tsv' );
    define( 'LSWCP_TAG_PREFIX', 'abc' );
    $nginx = new ReflectionMethod( YangSheep\Cache\YSCacheNginx::class, 'pagePath' );
    $liteSpeed = new ReflectionMethod( YangSheep\Cache\YSCacheLiteSpeed::class, 'requestedTags' );
    $recorded = static function ( string $page ) use ( $folder ): bool {
        Index::remember( $page, 'd', (int) NOW + 600, '12' );
        $found = file_text( 'tags.tsv' ) !== null;
        $found && unlink( $folder . '/tags.tsv' );
        return $found;
    };
    $plain = '';
    $encoded = [];
    foreach ( range( 0, 255 ) as $byte ) {
        foreach ( [ chr( $byte ), sprintf( '%%%02X', $byte ), sprintf( '%%%02x', $byte ) ] as $i => $character ) {
            if ( ( $i === 0 && $character === '?' ) || ! $recorded( '/a' . $character . 'b/' ) ) {
                continue;
            }
            $plain .= $i === 0 ? $character : '';
            $encoded[ $i ][] = $byte;
            $url = 'https://example.test/a' . $character . 'b/';
            expect_same( '/a' . $character . 'b/', $nginx->invoke( null, $url, [ 'scheme' => 'https', 'host' => 'example.test', 'port' => 443, 'path' => '' ] ), 'Nginx takes ' . $url );
            expect_same( [ $url => 'abc_URL./a' . $character . 'b/' ], $liteSpeed->invoke( null, [ $url ], [ 'scheme' => 'https', 'host' => 'example.test', 'path' => '/' ] ), 'LiteSpeed takes ' . $url );
        }
    }
    expect_same( '-./0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ_abcdefghijklmnopqrstuvwxyz~', $plain, 'the characters that are recorded' );
    expect_same( [ range( 128, 255 ), range( 128, 255 ) ], [ $encoded[1], $encoded[2] ], 'the bytes that are recorded when they are encoded' );
    $longest = '/' . str_repeat( 'a', 1699 );
    foreach ( [ '/%e5%95%86%E5%93%81/', '/index.php/a/', '/', '/a/?product=%2C*;', '/a/page/2/', '/a/.../', '/a/.b/..c/d..', $longest, $longest . '?product=1' ] as $page ) {
        expect_same( true, $recorded( $page ), 'recorded: ' . $page );
        $path = explode( '?', $page )[0];
        expect_same( $path, $nginx->invoke( null, 'https://example.test' . $path, [ 'scheme' => 'https', 'host' => 'example.test', 'port' => 443, 'path' => '' ] ), 'Nginx takes ' . $path );
        expect_same( [ 'https://example.test' . $path => 'abc_URL.' . $path ], $liteSpeed->invoke( null, [ 'https://example.test' . $path ], [ 'scheme' => 'https', 'host' => 'example.test', 'path' => '/' ] ), 'LiteSpeed takes ' . $path );
    }
    foreach ( [ 'a/', '', '/a/%', '/a/%4', '/a/%zz/', '/a/?b c', '/a#b', '//a/', '/a//b/', '/a//', '/./a/', '/a/../b/', '/a/..', '/a/.', '/a/..?b=1', $longest . 'a', $longest . 'a?b=1' ] as $page ) {
        expect_same( false, $recorded( $page ), 'not recorded: ' . $page );
    }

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

    // 測試用的 store_pages() 寫出來的與實際的相同。
    reset_site();
    store_page( '/a/', '12 ~abcdef', 1.5 );
    store_page( '/b/?c=1', '+post', 1000, 'm' );
    $written = [ file_text( 'tags.tsv' ), $GLOBALS['cached'] ];
    reset_site();
    store_pages( [ [ '/a/', '12 ~abcdef', 1.5 ], [ '/b/?c=1', '+post', 1000, 'm' ] ] );
    expect_same( $written, [ file_text( 'tags.tsv' ), $GLOBALS['cached'] ], 'the helper of this test writes the same lines' );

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
    file_put_contents( $folder . '/tags.events', str_repeat( 'x', 4194304 ) );
    Index::changed( [ '14' ] );
    expect_same( 4194304 + strlen( "\n1800000005.000\t14\n" ), strlen( file_text( 'tags.events' ) ), 'room for the changes of a large import' );
    Index::changed( [ '15' ] );
    expect_same( 4194304 + strlen( "\n1800000005.000\t14\n" ), strlen( file_text( 'tags.events' ) ), 'events that nobody processes stop growing' );

    // 當場清除：能編輯內容的使用者（後台、區塊編輯器與 MCP 走的 REST）、WP-Cron 與 WP-CLI 造成的變更沒有顧客在等。停用 WP-Cron、
    // 主機排程 15 分鐘才跑一次的網站，排程裡的查找也要等 15 分鐘；這些變更當場清掉索引裡已經有的頁面，變更照樣留給排程，
    // 由它再查一次變更當下還在渲染的頁面。
    reset_site();
    store_page( '/list/', '+post 12', 1000 );
    store_page( '/other/', '13', 900 );
    store_page( '/after/', '12', -0.5 );
    $GLOBALS['editor'] = true;
    Index::changed( [ '12', '+post' ] );
    expect_same( [ '/list/' ], $GLOBALS['invalidated'], 'an editor\'s change clears the pages that show it at once' );
    expect_same( [ "1800000000.000\t12 +post\n", [ HOOK => (int) NOW + 31 ] ], [ file_text( 'tags.events' ), $GLOBALS['scheduled'] ], 'and leaves the change for the job' );
    store_page( '/still-rendering/', '12', 0.2 );
    expect_same( [ '/still-rendering/' ], run_job(), 'the job clears a page that was rendering during the change, not the one already cleared' );
    expect_same( [ 'd /list/', 'd /still-rendering/' ], $GLOBALS['asked'], 'the job does not ask about the page that was cleared at once' );
    expect_same( [], run_job( 60 ), 'nothing is left' );
    // 顧客的請求（下單改庫存、留言）照舊只附加一行，等排程。
    reset_site();
    store_page( '/list/', '+post 12', 1000 );
    Index::changed( [ '12' ] );
    expect_same( [], $GLOBALS['invalidated'], 'a customer\'s change waits for the job' );
    expect_same( [ '/list/' ], run_job(), 'which clears the page' );
    // WP-Cron（例如排程發佈的文章）。
    reset_site();
    store_page( '/list/', '+post 12', 1000 );
    $GLOBALS['doing_cron'] = true;
    Index::changed( [ '12' ] );
    expect_same( [ '/list/' ], $GLOBALS['invalidated'], 'a change in WP-Cron, such as a scheduled post, clears at once' );
    // 篩選器可以關閉；排程正在跑時不等它，留給排程。
    reset_site();
    store_page( '/list/', '+post 12', 1000 );
    $GLOBALS['editor'] = true;
    $GLOBALS['filters']['ys_cache_tagged_pages_now'] = false;
    Index::changed( [ '12' ] );
    expect_same( [], $GLOBALS['invalidated'], 'the filter turns it off' );
    unset( $GLOBALS['filters']['ys_cache_tagged_pages_now'] );
    $GLOBALS['now'] += 1;
    expect_same( 0.0, while_locked( 'tags-run.lock', static function (): float {
        $before = $GLOBALS['now'];
        Index::changed( [ '12' ] );
        return $GLOBALS['now'] - $before;
    } ), 'an editor does not wait for a running job' );
    expect_same( [], $GLOBALS['invalidated'], 'and nothing is cleared meanwhile' );
    expect_same( [ '/list/' ], run_job(), 'the next job clears it' );

    // 大量匯入：每存一筆就掃一次很大的索引會拖慢網站。一分鐘內當場掃描的總量有上限，超過時只記下變更，由排程一次掃完；過了一分鐘又能當場清。
    // 索引小的網站連續存很多筆，照樣每一筆都當場清。
    $import = static function ( int $size, int $changes, int $length = 0 ) use ( $folder ): int {
        reset_site();
        $GLOBALS['editor'] = true;
        file_put_contents( $folder . '/tags.tsv', str_repeat( "1.000\t1\td\t/old/\t" . str_repeat( '9', 9982 ) . "\n", intdiv( $size, 10000 ) ) );
        for ( $i = 1; $i <= $changes; $i++ ) {
            store_page( '/item-' . $i . '/', (string) $i );
        }
        for ( $i = 1; $i <= $changes; $i++ ) {
            $GLOBALS['now'] += 0.1;
            Index::changed( [ (string) $i, ...( $length === 0 ? [] : [ '~' . str_repeat( 'x', $length ) ] ) ] );
        }
        return count( $GLOBALS['invalidated'] );
    };
    expect_same( 60, $import( 100000, 60 ), 'a small index is searched at every change' );
    // 分類與標籤是中文的商品，一次變更的標籤超過 1 KB：每一次都要算到。
    expect_same( 8, $import( 4000000, 12, 1100 ), 'a large index is searched only a few times a minute when every change is long' );
    expect_same( 41, $import( 800000, 60, 1100 ), 'dozens of long changes are all counted' );
    expect_same( 8, $import( 4000000, 12 ), 'a large index is searched only a few times a minute' );
    expect_same( [ '/item-9/', '/item-10/', '/item-11/', '/item-12/' ], run_job(), 'the job finds the pages of all the other changes in one go' );
    $GLOBALS['now'] += 60;
    store_page( '/later/', '12' );
    $GLOBALS['invalidated'] = [];
    Index::changed( [ '12' ] );
    expect_same( [ '/later/' ], $GLOBALS['invalidated'], 'a minute later a change clears at once again' );
    // 排程停了很久的網站：累積很多舊的變更時，照樣當場清除，不把舊的算進這一分鐘。
    reset_site();
    $GLOBALS['editor'] = true;
    store_page( '/list/', '12' );
    file_put_contents( $folder . '/tags.tsv', str_repeat( "1.000\t1\td\t/old/\t" . str_repeat( '9', 9982 ) . "\n", 400 ), FILE_APPEND );
    file_put_contents( $folder . '/tags.events', str_repeat( sprintf( "%.3F\t99\n", NOW - 61 ), 20000 ) );
    Index::changed( [ '12' ] );
    expect_same( [ '/list/' ], $GLOBALS['invalidated'], 'old changes that no job has processed do not count' );
    // 排程把一次變更剩下的標籤一行一個寫回去：時間相同，仍是一次變更。
    reset_site();
    $GLOBALS['editor'] = true;
    store_page( '/list/', '12' );
    file_put_contents( $folder . '/tags.tsv', str_repeat( "1.000\t1\td\t/old/\t" . str_repeat( '9', 9982 ) . "\n", 400 ), FILE_APPEND );
    file_put_contents( $folder . '/tags.events', implode( '', array_map( static fn ( int $n ): string => sprintf( "%.3F\t%d\n", NOW - 40, $n ), range( 1000, 1050 ) ) ) );
    Index::changed( [ '12' ] );
    expect_same( [ '/list/' ], $GLOBALS['invalidated'], 'the tags that are left of one change count as one change' );
    // 變更記不下來（變更檔滿了、磁碟滿了）：排程不會知道，所以不管索引多大都當場清，變更才不會遺失。
    foreach ( [ 'the file with the changes is full', 'the disk is full' ] as $why ) {
        reset_site();
        $GLOBALS['editor'] = true;
        store_page( '/list/', '12' );
        file_put_contents( $folder . '/tags.tsv', str_repeat( "1.000\t1\td\t/old/\t" . str_repeat( '9', 9982 ) . "\n", 400 ), FILE_APPEND );
        $lines = implode( '', array_map( static fn ( int $n ): string => sprintf( "%.3F\t99\n", NOW - $n / 1000 ), range( 1, 500 ) ) );
        file_put_contents( $folder . '/tags.events', $lines );
        Index::changed( [ '12' ] );
        expect_same( [ [], $lines . "1800000000.000\t12\n" ], [ $GLOBALS['invalidated'], file_text( 'tags.events' ) ], 'during an import the change is left to the job' );
        $full = $why === 'the disk is full' ? $lines : str_repeat( '9', 4194305 - strlen( $lines ) - 1 ) . "\n" . $lines;
        file_put_contents( $folder . '/tags.events', $full );
        $GLOBALS['disk_full'] = $why === 'the disk is full';
        Index::changed( [ '12' ] );
        $GLOBALS['disk_full'] = false;
        expect_same( [ [ '/list/' ], true ], [ $GLOBALS['invalidated'], file_text( 'tags.events' ) === $full ], 'a change that cannot be recorded clears at once: ' . $why );
    }

    // 沒有自己頁面的內容（第二個參數是它們的標籤）印在大多數頁面上：一次 20 頁要很多輪，期間有的頁面是新的、有的是舊的。這時回傳 true，
    // 由呼叫端清全站。超過一輪，而且超過 100 個頁面或記下的頁面一半以上才算；裝置、參數與分頁算同一個頁面，其中一份顯示了它就算。
    foreach ( [
        'on every page of a small site, where one run is enough' => [ 20, 0, false ],
        'on every page' => [ 21, 0, true ],
        'on half of the pages' => [ 30, 30, false ],
        'on more than half of the pages' => [ 31, 30, true ],
        'on a hundred pages of a large site' => [ 100, 150, false ],
        'on more than a hundred pages of a large site' => [ 101, 150, true ],
    ] as $what => [ $showing, $others, $everywhere ] ) {
        foreach ( [ '=faq', '31cp' ] as $tag ) {
            reset_site();
            $pages = [];
            foreach ( range( 1, $showing ) as $n ) {
                array_push( $pages, [ '/p-' . $n . '/', $tag . ' 5', 2000 - $n ], [ '/p-' . $n . '/page/2/', $tag, 500, 'm' ], [ '/p-' . $n . '/page/3/', '5', 500 ] );
            }
            foreach ( $others === 0 ? [] : range( 1, $others ) as $n ) {
                array_push( $pages, [ '/o-' . $n . '/', '5', 400 ], [ '/o-' . $n . '/?color=red', '5', 400 ] );
            }
            store_pages( $pages );
            $GLOBALS['editor'] = true;
            expect_same( [ $everywhere, $everywhere ? 0 : 20 ], [ Index::changed( [ '=faq', '31cp' ], [ '=faq', '31cp' ] ), count( $GLOBALS['invalidated'] ) ], 'content (' . $tag . ') ' . $what );
            expect_same( "1800000000.000\t=faq 31cp\n", file_text( 'tags.events' ), 'the change is there until the site is really cleared' );
        }
    }
    // 副本已經不在的頁面不算在總數裡。
    reset_site();
    foreach ( range( 1, 60 ) as $n ) {
        store_page( '/p-' . $n . '/', $n > 25 ? '5' : '=faq', 1000 );
        file_put_contents( $folder . '/tags.tsv', $n > 25 ? sprintf( "%.3F\t%d\td\t/p-%d/\t\n", NOW - 1000, (int) NOW + 28800, $n ) : '', FILE_APPEND );
    }
    $GLOBALS['editor'] = true;
    expect_same( true, Index::changed( [ '=faq' ], [ '=faq' ] ), 'on every page that is still cached' );
    // 大量匯入時、索引很大也一樣：只有當場查才知道要不要清全站，排程一次只清一部分。
    reset_site();
    foreach ( range( 1, 60 ) as $n ) {
        store_page( '/p-' . $n . '/', '=faq', 1000 );
    }
    file_put_contents( $folder . '/tags.tsv', str_repeat( "1.000\t1\td\t/old/\t" . str_repeat( '9', 9982 ) . "\n", 400 ), FILE_APPEND );
    file_put_contents( $folder . '/tags.events', implode( '', array_map( static fn ( int $n ): string => sprintf( "%.3F\t99\n", NOW - $n / 1000 ), range( 1, 500 ) ) ) );
    $GLOBALS['editor'] = true;
    expect_same( [ true, [] ], [ Index::changed( [ '=faq' ], [ '=faq' ] ), $GLOBALS['invalidated'] ], 'on every page during an import' );
    expect_same( [ false, [] ], [ Index::changed( [ '=faq' ] ), $GLOBALS['invalidated'] ], 'and other content waits for the job' );
    // 其他情形：一般文章即使印在每一頁也不清全站；顧客的請求與關閉當場清除時只記下；排程正在跑時照樣清全站。
    reset_site();
    foreach ( range( 1, 40 ) as $n ) {
        store_page( '/p-' . $n . '/', $n === 1 ? '12 =faq =news' : '12 =news', 1000 );
    }
    expect_same( [ false, [] ], [ Index::changed( [ '=news' ], [ '=news' ] ), $GLOBALS['invalidated'] ], 'a visitor\'s request only records the change' );
    $GLOBALS['editor'] = true;
    expect_same( true, while_locked( 'tags-run.lock', static fn (): bool => Index::changed( [ '=news' ], [ '=news' ] ) ), 'on every page while a job is running' );
    expect_same( [ false, 20 ], [ Index::changed( [ '12', '=faq' ], [ '=faq' ] ), count( $GLOBALS['invalidated'] ) ], 'an article on every page, changed together with an item on one page' );
    expect_same( [ false, 40 ], [ Index::changed( [ '12' ] ), count( $GLOBALS['invalidated'] ) ], 'an article on every page' );
    $GLOBALS['filters']['ys_cache_tagged_pages_now'] = false;
    expect_same( false, Index::changed( [ '=news' ], [ '=news' ] ), 'the filter leaves everything to the job' );
    expect_same( [ false, false ], [ Index::changed( [], [] ), Index::changed( [] ) ], 'nothing changed' );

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

    // 只有最後一次渲染算數。先開始卻後存好的會蓋掉較新的副本：兩次的標籤都算，從較早的開始時間算起。
    reset_site();
    store_page( '/dropped/', '12', 500 );
    store_page( '/dropped/', '13', 400 );
    store_page( '/added/', '13', 350 );
    store_page( '/added/', '12', 300 );
    store_page( '/dropped/', '12', 200, 'm' );
    Index::changed( [ '12' ] );
    expect_same( [ '/added/', '/dropped/' ], run_job(), 'the latest render of each copy' );
    expect_same( [ 'd /added/', 'm /dropped/' ], $GLOBALS['asked'], 'not the copy that no longer shows it' );
    foreach ( [ 'the same page' => [ '12', '12' ], 'it showed the item, the newer one did not' => [ '12', '13' ], 'only the newer one shows it' => [ '13', '12' ] ] as $what => [ $slow, $quick ] ) {
        reset_site();
        Index::changed( [ '12' ] );
        $GLOBALS['now'] += 20;
        store_page( '/both/', $quick, 10 );
        store_page( '/both/', $slow, 25 );
        expect_same( $slow === '12' ? [ '/both/' ] : [], run_job(), 'a render that began before the change and ended after a newer one: ' . $what );
        expect_same( [], run_job( 60 ), 'gone after that' );
        store_page( '/both/', '12', 1 );
        expect_same( [], run_job( 60 ), 'the next copy is current' );
    }
    // 註記只對它那一次渲染有效：清掉之後、註記寫入之前就重新產生的副本還在。
    reset_site();
    store_page( '/twice/', '12 13', 100 );
    store_page( '/twice/', '13 12 14', 110 );
    Index::changed( [ '12', '13', '14' ] );
    $GLOBALS['after_clear'] = static fn () => store_page( '/twice/', '12', 0 );
    expect_same( [ '/twice/' ], run_job( 40 ), 'cleared once' );
    Index::changed( [ '12' ] );
    expect_same( [ '/twice/' ], run_job( 60 ), 'the copy made before the mark is found by the next change' );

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
        expect_same( $count === 100 ? 25 : 1, count( run_job() ), $count . ' pages with the same list' );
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

    // 等著的頁面很多時（大量匯入：很多商品，每個只在幾頁上）一次清四分之一，最多 300 頁：每分鐘 20 頁的話，兩千頁要兩個小時。
    foreach ( [ [ '', 80, [ 20 ] ], [ '', 81, [ 21, 20 ] ], [ '+t', 81, [ 21, 20 ] ], [ '', 402, [ 101, 76, 57, 42 ] ], [ '', 1300, [ 300, 250 ] ] ] as [ $kind, $count, $expected ] ) {
        reset_site();
        store_pages( array_merge( ...array_map( static fn ( int $n ): array => [ [ '/p-' . $n . '/', $kind . $n, 9000 - $n ],
            ...( $count < 100 ? [ [ '/p-' . $n . '/page/2/', $kind . $n, 9000 - $n, 'm' ] ] : [] ) ], range( 1, $count ) ) ) );
        Index::changed( array_map( static fn ( int $n ): string => $kind . $n, range( 1, $count ) ) );
        $runs = [];
        foreach ( $expected as $run => $pages ) {
            $runs[] = count( run_job( $run === 0 ? 31 : 60 ) );
        }
        expect_same( $expected, $runs, 'the pages cleared a minute when ' . $count . ' are waiting' );
    }
    reset_site();
    store_pages( array_map( static fn ( int $n ): array => [ '/p-' . $n . '/', (string) $n, 9000 - $n ], range( 1, 200 ) ) );
    $GLOBALS['editor'] = true;
    Index::changed( array_map( 'strval', range( 1, 200 ) ) );
    expect_same( 20, count( $GLOBALS['invalidated'] ), 'the request of an editor clears at most 20 pages itself' );
    // 只因為選單、側欄這類版面共用的連結或商品而符合的頁面（每個標籤都符合超過 100 個頁面）不算等著的頁數，也排在最後：改一篇選單裡的文章，
    // 不必趕著重做整個網站，也不該擋住其他頁面。
    reset_site();
    store_pages( array_map( static fn ( int $n ): array => [ '/p-' . $n . '/', '12 ~menu12 +post', 9000 - $n ], range( 1, 500 ) ) );
    foreach ( range( 1, 5 ) as $n ) {
        store_pages( [ [ '/listed-' . $n . '/', '12 $product', 1000 - $n ], [ '/shown-' . $n . '/', '12 13', 900 - $n ] ] );
    }
    Index::changed( [ '12', '~menu12', '13', '$product' ] );
    $names = static fn ( string $name, int $from, int $to ): array => array_map( static fn ( int $n ): string => '/' . $name . '-' . $n . '/', range( $from, $to ) );
    expect_same( [ ...$names( 'shown', 1, 5 ), ...$names( 'listed', 1, 5 ), ...$names( 'p', 1, 10 ) ], run_job(), 'pages that share a link in the layout come last' );
    expect_same( $names( 'p', 11, 30 ), run_job( 60 ), 'and are cleared 20 a minute' );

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

    // 搜尋結果（網址有 s=）：只刪那一份，不清它的路徑（首頁）、不佔名額，也不送到 CDN。
    reset_site( [ 'auto_purge' => true, 'local' => true, 'early' => true, 'edge' => true ] );
    store_page( '/', '99' );
    store_page( '/?s=oil', '13' );
    foreach ( [ '/?s=soap', '/?ct_post_type=post%3aproduct&s=soap', '/page/2/?s=soap' ] as $search ) {
        store_page( $search, '12' );
        store_page( $search, '12', 1000, 'm' );
    }
    for ( $i = 0; $i < 25; $i++ ) {
        store_page( '/product-' . $i . '/', '12', 500 );
    }
    Index::changed( [ '12' ] );
    $searches = [ 'd /?s=soap', 'm /?s=soap', 'd /?ct_post_type=post%3aproduct&s=soap', 'm /?ct_post_type=post%3aproduct&s=soap', 'd /page/2/?s=soap', 'm /page/2/?s=soap' ];
    expect_same( [ 20, $searches, 20, [] ], [ count( run_job() ), $GLOBALS['removed'], count( $GLOBALS['queued'] ), preg_grep( '~s=|/$~', array_filter( $GLOBALS['queued'], static fn ( string $url ): bool => ! str_contains( $url, 'product-' ) ) ) ],
        'every search that shows the product is removed without taking a turn' );
    expect_same( [ 'd /', 'd /?s=oil' ], array_values( preg_grep( '~ /(?!product-)~', $GLOBALS['cached'] ) ), 'the home page and other searches stay' );
    // 變更當下還在渲染的搜尋，存好之後下一次才看得到。
    store_page( '/?s=late', '12', 61 + 5 );
    expect_same( [ 5, [ 'd /?s=late' ] ], [ count( run_job( 60 ) ), $GLOBALS['removed'] ], 'a search that was rendering during the change is removed a minute later' );
    expect_same( [ [], [] ], [ run_job( 60 ), $GLOBALS['removed'] ], 'and nothing is left' );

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
    // 提前快取的網站裡，有些副本在 WordPress 內的本機快取（純 http 的請求、語言網域）：看頁面世代，不問提前快取。
    reset_site();
    store_page( '/http/', '12', 500, 'hab12cd34' );
    store_page( '/language/', '12', 400, 'sab12cd34' );
    store_page( '/cleared/', '12', 300, 'sab12cd34' );
    $GLOBALS['purged_at'] = [ '/cleared' => (int) NOW ];
    Index::changed( [ '12' ] );
    expect_same( [ [ '/http/', '/language/' ], [] ], [ run_job(), $GLOBALS['asked'] ], 'copies outside the early store' );

    // Nginx、LiteSpeed 與 CDN 逐一清除網址：主頁清過之後，它的分頁在那裡還有副本，只有註記才表示清過。主頁已經清過就不再送；兩種裝置的副本
    // 是同一個網址。本機快取以群組清除，清過主頁就夠。
    $site = 'https://example.test:8443';
    foreach ( [ [ 'nginx' => true ], [ 'litespeed' => true ], [ 'edge' => true, 'local' => true ], [ 'local' => true ] ] as $layers ) {
        reset_site( [ 'auto_purge' => true ] + $layers );
        store_page( '/shop/', '12', 900, 's1' );
        store_page( '/shop/page/2/', '12', 800, 's1' );
        store_page( '/shop/page/2/', '12', 790, 's2' );
        store_page( '/shop/page/3/', '13', 780, 's1' );
        store_page( '/shop/page/4/', '12', 770, 's1' );
        store_page( '/post/2/', '12', 700, 's1' );
        store_page( '/post/comment-page-3/', '12', 600, 's1' );
        store_page( '/2026/12/', '12', 500, 's1' );
        store_page( '/page/2', '12', 400, 's1' );
        // 內容變更本身已經清過商店頁、文章與首頁。
        $GLOBALS['purged_at'] = [ '/shop' => (int) NOW, '/post' => (int) NOW, '/' => (int) NOW ];
        Index::changed( [ '12' ] );
        $single = ! isset( $layers['local'] ) || isset( $layers['edge'] );
        expect_same( [ '/2026/12/' ], run_job(), 'the groups to clear on this server with ' . json_encode( $layers ) );
        expect_same( array_map( static fn ( string $path ): string => $site . $path, $single
            ? [ '/shop/page/2/', '/shop/page/4/', '/post/2/', '/post/comment-page-3/', '/2026/12/', '/2026/', '/page/2' ] : [ '/2026/12/' ] ),
            $GLOBALS['queued'], 'the addresses for the other layers with ' . json_encode( $layers ) );
        $GLOBALS['queued'] = [];
        expect_same( [ [], [] ], [ run_job( 60 ), $GLOBALS['queued'] ], 'every address was sent once' );
    }
    // 只有分頁顯示它：這裡換掉群組的世代一次，也送出主頁的網址，之後主頁的世代才表示它自己清過；重新產生的主頁照樣找得到。
    reset_site( [ 'auto_purge' => true, 'nginx' => true ] );
    store_page( '/shop/', '13', 900, 's1' );
    store_page( '/shop/page/2/', '12', 800, 's1' );
    store_page( '/shop/page/3/', '12', 790, 's1' );
    Index::changed( [ '12' ] );
    expect_same( [ [ '/shop/' ], [ $site . '/shop/page/2/', $site . '/shop/', $site . '/shop/page/3/' ] ], [ run_job(), $GLOBALS['queued'] ], 'two pages of a list' );
    foreach ( [ 'the copy that was sent' => [], 'the next copy' => [ '/shop/' ] ] as $what => $expected ) {
        $expected === [] || store_page( '/shop/', '13', 0, 's1' );
        $GLOBALS['queued'] = [];
        Index::changed( [ '13' ] );
        expect_same( [ $expected, $expected === [] ? [] : [ $site . '/shop/' ] ], [ run_job( 60 ), $GLOBALS['queued'] ], 'a change on the main page later, ' . $what );
    }
    // 數字結尾的網址屬於上一層的群組：月份彙整的第 2 頁、數字代稱的頁面、首頁的留言分頁。
    foreach ( [ '/2026/12/page/2/' => [ '/2026/12/', '/2026/' ], '/24680/' => [ '/24680/', '/' ], '/24680' => [ '/24680', '/' ], '/comment-page-2/' => [ '/', '/' ], '/about/' => [ '/about/', '/about/' ] ] as $page => [ $cleared, $group ] ) {
        reset_site( [ 'auto_purge' => true, 'nginx' => true ] );
        store_page( $page, '12', 900, 's1' );
        Index::changed( [ '12' ] );
        expect_same( [ [ $cleared ], array_values( array_unique( [ $site . $page, $site . $group ] ) ) ], [ run_job(), $GLOBALS['queued'] ], 'the group of ' . $page );
    }
    // 佇列的空位算網址，不算頁數。
    reset_site( [ 'auto_purge' => true, 'nginx' => true ] );
    foreach ( range( 2, 6 ) as $n ) {
        store_page( '/a/page/' . $n . '/', '12', 900 - $n, 's1' );
        store_page( '/b-' . $n . '/page/2/', '12', 800 - $n, 's1' );
    }
    Index::changed( [ '12' ] );
    $GLOBALS['room'] = 10;
    run_job();
    expect_same( array_map( static fn ( string $path ): string => $site . $path, [ '/a/page/2/', '/a/', '/a/page/3/', '/a/page/4/', '/a/page/5/', '/a/page/6/', '/b-2/page/2/', '/b-2/', '/b-3/page/2/', '/b-3/' ] ),
        $GLOBALS['queued'], 'as many addresses as fit' );
    $GLOBALS['queued'] = [];
    run_job( 60 );
    expect_same( 6, count( $GLOBALS['queued'] ), 'the rest a minute later' );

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
    // 讀不到設定：不知道用不用標籤。沒有別人會再排程，自己晚一點再來。
    $GLOBALS['unreadable'] = true;
    expect_same( [ [], [ HOOK => (int) $GLOBALS['now'] + 91 ] ], [ run_job(), $GLOBALS['scheduled'] ], 'settings that cannot be read: it comes back' );
    unset( $GLOBALS['unreadable'] );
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
    // 大量不同的搜尋（例如機器人）比頁面新：頁面的行全部留著，內容變更時才找得到它們。剩下的空間留給最新的搜尋。
    reset_site();
    $GLOBALS['now'] = NOW - 10;
    $handle = fopen( $folder . '/tags.tsv', 'wb' );
    foreach ( range( 1, 650 ) as $n ) {
        fwrite( $handle, sprintf( "%.3F\t%d\td\t%s\t5%s\n", NOW - 5000 + $n, NOW + 9999, $n <= 20 ? "/n-$n/" : "/?s=word-$n", $wide ) );
    }
    fclose( $handle );
    store_page( '/last/', '5', 0 );
    run_job( 0 );
    clearstatcache();
    $kept = array_map( static fn ( string $line ): string => explode( "\t", $line )[3], explode( "\n", rtrim( file_text( 'tags.tsv' ), "\n" ) ) );
    expect_same( [ 20, true, true, false ], [ count( preg_grep( '~^/n-~', $kept ) ), in_array( '/last/', $kept, true ), in_array( '/?s=word-650', $kept, true ), in_array( '/?s=word-21', $kept, true ) ],
        'many searches do not push the pages out of the index' );
    expect_same( [ true, true ], [ filesize( $folder . '/tags.tsv' ) <= 8388608, filesize( $folder . '/tags.tsv' ) > 8388608 - 2 * 28100 ], 'searches fill the rest of the 8 MB' );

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

    // 有變更、卻沒有排程（儲存的請求開始時工作還排著、存完時已經做完；或另一個程序把較舊的排程清單整份寫回）：清除佇列的復原工作補排。
    reset_site();
    Index::recover();
    Index::changed( [ '12' ] );
    $GLOBALS['scheduled'] = [];
    Index::recover();
    expect_same( [ HOOK => (int) NOW ], $GLOBALS['scheduled'], 'a change that nobody would look up' );
    $GLOBALS['scheduled'] = [ HOOK => 7 ];
    Index::recover();
    expect_same( [ HOOK => 7 ], $GLOBALS['scheduled'], 'an existing event stays' );
    $GLOBALS['scheduled'] = [];
    $GLOBALS['settings']['auto_purge'] = false;
    Index::recover();
    $GLOBALS['settings']['auto_purge'] = true;
    $GLOBALS['storage'] = '';
    Index::recover();
    $GLOBALS['storage'] = $folder;
    file_put_contents( $folder . '/tags.events', '' );
    clearstatcache();
    Index::recover();
    expect_same( [], $GLOBALS['scheduled'], 'nothing to recover' );

    // WP-CLI（例如 wp post update）也當場清除。
    reset_site();
    store_page( '/list/', '+post 12', 1000 );
    define( 'WP_CLI', true );
    Index::changed( [ '12' ] );
    expect_same( [ '/list/' ], $GLOBALS['invalidated'], 'a change from WP-CLI clears at once' );

    // 掛鉤與停用外掛。
    $GLOBALS['actions'] = [];
    Index::register();
    expect_same( [ [ HOOK, [ Index::class, 'run' ], 10, 0 ], [ 'ys_cache_retry_enhance_purge', [ Index::class, 'recover' ], 10, 0 ], [ 'ys_cache_prune', [ Index::class, 'recover' ], 10, 0 ] ], $GLOBALS['actions'], 'the scheduled hooks' );
    $GLOBALS['scheduled'] = [ HOOK => 5 ];
    Index::cancel();
    expect_same( [], $GLOBALS['scheduled'], 'deactivation removes the event' );

    // 在 wp-config.php 關掉。
    define( 'YS_CACHE_TAGS', false );
    expect_same( false, Index::wanted( [ 'auto_purge' => true, 'local' => true ] ), 'switched off' );

    $finished = true;
    echo "Cache tag index checks passed.\n";
}
