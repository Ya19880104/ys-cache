<?php
// 供 tests/early-guard-http.php 使用：以 PHP 內建伺服器模擬 advanced-cache.php 呼叫讀取器，再印出 WordPress 會看到的請求。
// - 入口檔案（wp-cron.php、admin-ajax.php……）在載入 WordPress 之前定義的常數，依網址的檔名定義。
// - X-Test-State 模擬讀取器執行之前已經有的狀態；X-Test-Sleep、X-Test-Fatal 模擬 WordPress 渲染的時間與失敗。
// - YS_TEST_LOADED 每個請求記一行：有沒有載入防護檔。命中快取時讀取器直接結束，所以在 shutdown 記。

define( 'ABSPATH', (string) getenv( 'YS_TEST_ABSPATH' ) );
define( 'AUTH_KEY', (string) getenv( 'YS_TEST_KEY' ) );
define( 'AUTH_SALT', (string) getenv( 'YS_TEST_SALT' ) );
$_SERVER['HTTPS'] = isset( $_SERVER['HTTP_X_TEST_PLAIN'] ) ? '' : 'on';
$entry = explode( '?', (string) ( $_SERVER['REQUEST_URI'] ?? '' ), 2 )[0];
foreach ( [
    'DOING_CRON'     => $entry === '/wp-cron.php',
    'XMLRPC_REQUEST' => $entry === '/xmlrpc.php',
    'WP_ADMIN'       => str_starts_with( $entry, '/wp-admin/' ),
    'DOING_AJAX'     => $entry === '/wp-admin/admin-ajax.php',
] as $constant => $defined ) {
    if ( $defined ) {
        define( $constant, true );
    }
}
switch ( $_SERVER['HTTP_X_TEST_STATE'] ?? '' ) {
    case 'session':
        $_SESSION = [ 'visitor' => 1 ];
        break;
    case 'status':
        http_response_code( 404 );
        break;
    case 'header':
        header( 'X-Test-Firewall: 1' );
        break;
    case 'sent':
        // wp-cron.php 先回應再載入 WordPress：標頭已經送出。
        echo ' ';
        flush();
        break;
    case 'guard off':
        define( 'YS_CACHE_GUARD', false );
        break;
}
$levels = ob_get_level();
register_shutdown_function( static function (): void {
    file_put_contents( (string) getenv( 'YS_TEST_LOADED' ), ( class_exists( 'YangSheep\\Cache\\YSCacheEarlyGuard', false ) ? '1' : '0' ) . "\n", FILE_APPEND | LOCK_EX );
} );
$read = require dirname( __DIR__, 2 ) . '/templates/early-cache.php';
// 有這個檔案時，以它的內容當作 PHP-FPM 的狀態（內建伺服器沒有 fpm_get_status()）。
$status = (string) getenv( 'YS_TEST_FPM' );
if ( is_file( $status ) ) {
    require_once dirname( __DIR__, 2 ) . '/src/YSCacheEarlyGuard.php';
    ( new ReflectionProperty( 'YangSheep\\Cache\\YSCacheEarlyGuard', 'fpm' ) )->setValue( null, static fn () => json_decode( (string) file_get_contents( $status ), true ) );
}
$read( [
    'directory'         => (string) getenv( 'YS_TEST_DIRECTORY' ),
    'host'              => (string) getenv( 'YS_TEST_HOST' ),
    'policy_file'       => (string) getenv( 'YS_TEST_POLICY' ),
    'deny_cookies'      => YangSheep\Cache\YSCacheEarlyRequest::DENY_COOKIES,
    'deny_agents'       => [ 'BadBot' ],
    'ignore_params'     => [],
    'cache_query'       => [ 'product' ],
    'never_store_paths' => [ '/cart/*', '/checkout/*', '/my-account/*' ],
    'home_path'         => '/',
    'woo_fragments'     => true,
    'fragments_homes'   => [ '/' ],
] );
usleep( 1000 * (int) ( $_SERVER['HTTP_X_TEST_SLEEP'] ?? 0 ) );
if ( isset( $_SERVER['HTTP_X_TEST_FATAL'] ) ) {
    wordpress_is_broken();
}
// 讀取器交回 WordPress 時，WordPress 會看到的請求，以及讀取器替它開的輸出緩衝。
foreach ( [
    'Uri'      => $_SERVER['REQUEST_URI'] ?? '',
    'Query'    => $_SERVER['QUERY_STRING'] ?? '',
    'Server'   => md5( serialize( array_diff_key( $_SERVER, array_flip( [ 'REQUEST_TIME', 'REQUEST_TIME_FLOAT', 'REMOTE_PORT' ] ) ) ) ),
    'Globals'  => json_encode( [ $_GET, $_POST, $_REQUEST, $_COOKIE, array_keys( $_FILES ) ], JSON_INVALID_UTF8_SUBSTITUTE ),
    'Stripped' => defined( 'YS_CACHE_STRIPPED_QUERY' ) ? YS_CACHE_STRIPPED_QUERY : '-',
    'Visitor'  => defined( 'YS_CACHE_REQUEST_URI' ) ? YS_CACHE_REQUEST_URI : '-',
    'Limiter'  => session_cache_limiter(),
    'Buffers'  => implode( ',', array_map( static fn ( array $layer ): string => $layer['name'] . ':' . $layer['chunk_size'], array_slice( ob_get_status( true ), $levels ) ) ),
] as $name => $value ) {
    if ( ! headers_sent() ) {
        header( 'X-Test-' . $name . ': ' . rawurlencode( (string) $value ) );
    }
}
echo 'WORDPRESS';
