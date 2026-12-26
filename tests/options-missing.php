<?php

declare( strict_types=1 );

/**
 * 更新外掛的那幾秒，新舊檔案可能混著用：新的檔案找不到 YSCacheOptions（0.2.0-beta.21 新增）時不能出現致命錯誤；讀不到排程清單就不寫。
 * 反過來，舊版的 YSCacheCatchUp::reloadSchedule() 不回傳值，新的檔案照常排入工作。舊版的 YSCache 沒有 purgesWholeSite()（0.2.0-beta.19 新增）時，
 * 勾選「不要快取這個頁面」照樣清那一頁。
 */
namespace YangSheep\Cache {
    /** 舊版：沒有 knownSettings()、purgesWholeSite()。 */
    final class YSCache {
        public const NEVER_CACHE_META = '_ys_cache_never_cache';
        public static array $purged = [];
        public static function settings(): array { return [ 'auto_purge' => false ]; }
        public static function purgePage( string $url, bool $outer = true ): array {
            self::$purged[] = $url;
            return [ [ 'layer' => 'YS CACHE', 'status' => 'ok', 'message' => '', 'http' => 0 ] ];
        }
    }
}

namespace {
    define( 'ABSPATH', __DIR__ );
    $GLOBALS['options'] = [];
    $GLOBALS['scheduled'] = [];
    function get_option( string $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
    function update_option( string $name, $value, $autoload = null ): bool { $GLOBALS['options'][ $name ] = $value; return true; }
    function wp_cache_get( string $key, string $group = '', bool $force = false ) { return false; }
    function wp_cache_delete( string $key, string $group = '' ): bool { return true; }
    function wp_load_alloptions(): array { return [ 'blogname' => 'Fixture' ]; }
    function get_current_blog_id(): int { return 1; }
    final class WP_Post { public int $ID = 7; }
    function get_post( int $id ): WP_Post { return new WP_Post(); }
    function is_post_publicly_viewable( WP_Post $post ): bool { return true; }
    function get_permalink( WP_Post $post ): string { return 'https://store.example.test/page/'; }
    function wp_parse_url( string $url, int $part = -1 ) { return parse_url( $url, $part ); }
    function wp_next_scheduled( string $hook, array $args = [] ) { return false; }
    function wp_schedule_single_event( int $time, string $hook, array $args = [] ): bool { $GLOBALS['scheduled'][] = $hook; return true; }

    $source = dirname( __DIR__ ) . '/src/';
    $old = ( $argv[1] ?? '' ) === 'old';
    if ( $old ) {
        // 舊版：不回傳值，也沒有 YSCacheOptions。
        eval( 'namespace YangSheep\Cache; final class YSCacheCatchUp { public static function reloadSchedule(): void {} }' );
    } else {
        require $source . 'YSCacheCatchUp.php';
    }
    require $source . 'YSCacheStorage.php';
    require $source . 'YSCacheEarly.php';
    require $source . 'YSCacheEnhancePurge.php';
    require $source . 'YSCacheTagIndex.php';

    $call = static function ( string $class, string $method, ...$args ) {
        $reflection = new ReflectionMethod( 'YangSheep\Cache\\' . $class, $method );
        if ( PHP_VERSION_ID < 80100 ) {
            $reflection->setAccessible( true );
        }
        return $reflection->invoke( null, ...$args );
    };
    $call( 'YSCacheStorage', 'forgetCachedRecord' );
    $call( 'YSCacheEarly', 'recordReattach', 1234 );
    \YangSheep\Cache\YSCacheEnhancePurge::owe();
    $call( 'YSCacheTagIndex', 'schedule', 60 );
    $result = [ $GLOBALS['options'], count( $GLOBALS['scheduled'] ) ];
    $expected = [ [ \YangSheep\Cache\YSCacheEarly::REATTACH_OPTION => 1234 ], $old ? 2 : 0 ];
    if ( $result !== $expected || ( ! $old && \YangSheep\Cache\YSCacheCatchUp::reloadSchedule() !== false ) ) {
        throw new RuntimeException( ( $old ? 'Old schedule reader' : 'No YSCacheOptions' ) . ': ' . var_export( $result, true ) );
    }
    require $source . 'Admin/YSCachePostAdmin.php';
    \YangSheep\Cache\Admin\YSCachePostAdmin::marked( 1, 7, '_ys_cache_never_cache', '1' );
    if ( \YangSheep\Cache\YSCache::$purged !== [ 'https://store.example.test/page/' ] ) {
        throw new RuntimeException( 'A page is marked never to be cached while the old YSCache is still in use' );
    }
    if ( $old ) {
        exit( 0 );
    }
    passthru( escapeshellarg( PHP_BINARY ) . ' -d display_errors=stdout -d log_errors=0 ' . escapeshellarg( __FILE__ ) . ' old', $code );
    if ( $code !== 0 ) {
        throw new RuntimeException( 'The files of this version together with the schedule reader of the previous version' );
    }
    echo "Mixed files without the option reader checks passed.\n";
}
