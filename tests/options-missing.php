<?php

declare( strict_types=1 );

/**
 * 更新外掛的那幾秒，新舊檔案可能混著用：新的檔案找不到 YSCacheOptions（0.2.0-beta.21 新增）時不能出現致命錯誤；讀不到排程清單就不寫。
 * 反過來，舊版的 YSCacheCatchUp::reloadSchedule() 不回傳值，新的檔案照常排入工作。
 */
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
    if ( $old ) {
        exit( 0 );
    }
    passthru( escapeshellarg( PHP_BINARY ) . ' -d display_errors=stdout -d log_errors=0 ' . escapeshellarg( __FILE__ ) . ' old', $code );
    if ( $code !== 0 ) {
        throw new RuntimeException( 'The files of this version together with the schedule reader of the previous version' );
    }
    echo "Mixed files without the option reader checks passed.\n";
}
