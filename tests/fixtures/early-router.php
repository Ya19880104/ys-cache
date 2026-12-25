<?php
// 供 tests/early-reader-http.php 使用：以 PHP 內建伺服器模擬 advanced-cache.php 呼叫早期讀取器。
define( 'ABSPATH', (string) getenv( 'YS_TEST_ABSPATH' ) );
$_SERVER['HTTPS'] = 'on';
// wp-config.php 或 auto_prepend_file 的防火牆在 drop-in 之前以 header_register_callback() 加上標頭（例如安全標頭）。
if ( isset( $_SERVER['HTTP_X_TEST_HEADER_CALLBACK'] ) ) {
    header_register_callback( static function (): void {
        header( 'X-Test-Firewall: kept' );
    } );
}
// 讀取器執行之前已經有的狀態（X-Test-State），來自 wp-config.php 或 auto_prepend_file 的程式。
switch ( $_SERVER['HTTP_X_TEST_STATE'] ?? '' ) {
    case 'session data':
        $_SESSION = [ 'visitor' => 1 ];
        break;
    case 'open session':
        ini_set( 'session.save_path', sys_get_temp_dir() );
        ini_set( 'session.use_cookies', '0' );
        session_cache_limiter( '' );
        session_start();
        break;
    case 'status':
        http_response_code( 403 );
        break;
    case 'header':
        header( 'X-Test-Firewall: 1' );
        break;
}
// 外部物件快取出錯（X-Test-Object-Cache 是錯誤訊息）：請求在 WordPress 載入外掛之前就結束。這時 WordPress 只載入了最前面的檔案，
// 例如還沒有 plugins_url()。
if ( isset( $_SERVER['HTTP_X_TEST_OBJECT_CACHE'] ) ) {
    $hooks = [];
    function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
        $GLOBALS['hooks'][ $hook ][] = $callback;
        return true;
    }
    function doing_action( string $hook ): bool {
        return false;
    }
    if ( isset( $_SERVER['HTTP_X_TEST_PLUGIN_LOADED'] ) ) {
        require dirname( __DIR__, 2 ) . '/src/YSCacheUpkeep.php';
    }
}
$levels = ob_get_level();
// YS_TEST_READER：換成另一個資料夾裡的讀取器（新的讀取器配舊的類別）。
$read = require ( getenv( 'YS_TEST_READER' ) ?: dirname( __DIR__, 2 ) ) . '/templates/early-cache.php';
$read( ( isset( $_SERVER['HTTP_X_TEST_SERVE_CARTS'] ) ? [ 'deny_cookies' => YangSheep\Cache\YSCacheEarlyRequest::DENY_COOKIES ] : [] ) + [
    'directory'     => (string) getenv( 'YS_TEST_DIRECTORY' ),
    'host'          => (string) getenv( 'YS_TEST_HOST' ),
    'policy_file'   => (string) getenv( 'YS_TEST_POLICY' ),
    'cache_query'   => array_values( array_filter( explode( ',', (string) getenv( 'YS_TEST_CACHE_QUERY' ) ) ) ),
    'never_store_paths' => array_values( array_filter( explode( ',', (string) getenv( 'YS_TEST_NEVER_STORE' ) ) ) ),
    'woo_fragments' => true,
    'marked_cart_sessions' => isset( $_SERVER['HTTP_X_TEST_CART_MARKS'] ) ? [ 'ys_ec_session' ] : [],
] );
if ( isset( $_SERVER['HTTP_X_TEST_OBJECT_CACHE'] ) ) {
    foreach ( $hooks['redis_object_cache_error'] ?? [] as $callback ) {
        $callback( new Exception( $_SERVER['HTTP_X_TEST_OBJECT_CACHE'] ), $_SERVER['HTTP_X_TEST_OBJECT_CACHE'] );
    }
    $upkeep = 'YangSheep\Cache\YSCacheUpkeep';
    $loaded = class_exists( $upkeep, false );
    header( 'Content-Type: application/json' );
    echo json_encode( [
        'loaded'   => $loaded,
        'refused'  => $loaded && ( new ReflectionProperty( $upkeep, 'refused' ) )->getValue(),
        // 清理時用到的類別都載入得到。
        'classes'  => $loaded ? array_map( static fn ( string $class ): bool => class_exists( 'YangSheep\\Cache\\' . $class ), [ 'YSCacheCatchUp', 'YSCachePreload', 'Database\\YSCacheSettingsRepo' ] ) : [],
        'shutdown' => array_map( static fn ( $callback ) => is_array( $callback ) ? $callback[1] : '?', $hooks['shutdown'] ?? [] ),
    ] );
    exit;
}
// WordPress 渲染一頁：等測試放好 finish 才做完（最多 X-Test-Render 毫秒），以 X-Test-Status 的狀態碼回應，200 才存下來；fatal 是送出一部分之後
// 才發生致命錯誤，狀態碼仍是 200（tests/rebuild.php）。
if ( isset( $_SERVER['HTTP_X_TEST_RENDER'] ) ) {
    $path = explode( '?', (string) $_SERVER['REQUEST_URI'] )[0];
    $store = 'YangSheep\Cache\YSCacheEarlyStore';
    $snapshot = (array) $store::snapshot( (string) getenv( 'YS_TEST_DIRECTORY' ), $path );
    $root = dirname( (string) getenv( 'YS_TEST_DIRECTORY' ) );
    touch( $root . '/rendering' );
    for ( $end = microtime( true ) + (int) $_SERVER['HTTP_X_TEST_RENDER'] / 1000; microtime( true ) < $end && ! file_exists( $root . '/finish' ); ) {
        usleep( 5000 );
    }
    header( 'Content-Type: text/html; charset=UTF-8' );
    if ( ( $_SERVER['HTTP_X_TEST_STATUS'] ?? '' ) === 'fatal' ) {
        while ( ob_get_level() > 0 ) {
            ob_end_flush();
        }
        echo 'Partial';
        flush();
        ys_test_missing_function();
    }
    http_response_code( (int) ( $_SERVER['HTTP_X_TEST_STATUS'] ?? 200 ) );
    $page = '<!doctype html><html><body><h1>Rendered</h1></body></html>';
    if ( http_response_code() === 200 ) {
        $store::write( (string) getenv( 'YS_TEST_DIRECTORY' ), (string) getenv( 'YS_TEST_HOST' ), $path, $snapshot, [ 'Content-Type: text/html; charset=UTF-8' ], $page, 600, 'd',
            hash_file( 'sha256', (string) getenv( 'YS_TEST_POLICY' ) ), (float) $_SERVER['REQUEST_TIME_FLOAT'] );
    }
    echo $page;
    exit;
}
// 外掛不用 wp_redirect()，直接送出 Location 就結束（Weglot 與 GTranslate 依瀏覽器語言轉址）。
$moved = [
    '/moved/'        => [ 'https://' . getenv( 'YS_TEST_HOST' ) . '/fr/', 302 ],
    '/moved-slug/'   => [ '/fr/page/?lang=fr', 301 ],
    '/moved-abroad/' => [ 'https://elsewhere.example/fr/', 302 ],
    '/moved-shown/'  => [ '/fr/', 200 ],
][ explode( '?', (string) ( $_SERVER['REQUEST_URI'] ?? '' ) )[0] ] ?? null;
if ( $moved !== null ) {
    header( 'Location: ' . $moved[0], true, $moved[1] );
    exit;
}
// 送出 Location 之後又輸出超過最外層緩衝大小的內容：標頭在中途送出。
if ( explode( '?', (string) ( $_SERVER['REQUEST_URI'] ?? '' ) )[0] === '/moved-big/' ) {
    header( 'Location: /fr/', true, 302 );
    echo str_repeat( "<p>0123456789abcdef</p>\n", 120000 );
    exit;
}
// 下載外掛以 readfile() 一次送出整個檔案（例如保護下載的外掛、會員檔案）：送出前記下讀取器替它開了幾層緩衝。
if ( explode( '?', (string) ( $_SERVER['REQUEST_URI'] ?? '' ) )[0] === '/files/big.zip' ) {
    $file = (string) getenv( 'YS_TEST_BIG_FILE' );
    header( 'X-Test-Buffers: ' . ( ob_get_level() - $levels ) );
    header( 'Content-Type: application/zip' );
    header( 'Content-Length: ' . filesize( $file ) );
    readfile( $file );
    exit;
}
// 讀取器交回 WordPress 時，WordPress 會看到的請求。
header( 'X-Test-Uri: ' . rawurlencode( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ) );
header( 'X-Test-Query: ' . rawurlencode( (string) ( $_SERVER['QUERY_STRING'] ?? '' ) ) );
header( 'X-Test-Get: ' . rawurlencode( (string) json_encode( $_GET ) ) );
header( 'X-Test-Request: ' . rawurlencode( (string) json_encode( $_REQUEST ) ) );
header( 'X-Test-Stripped: ' . rawurlencode( defined( 'YS_CACHE_STRIPPED_QUERY' ) ? YS_CACHE_STRIPPED_QUERY : '-' ) );
header( 'X-Test-Visitor-Uri: ' . rawurlencode( defined( 'YS_CACHE_REQUEST_URI' ) ? YS_CACHE_REQUEST_URI : '-' ) );
// 讀取器替 WordPress 開啟的輸出緩衝層數，以及每一層的回呼與往外送的大小（由外而內）。
header( 'X-Test-Buffers: ' . ( ob_get_level() - $levels ) );
header( 'X-Test-Handlers: ' . implode( ',', array_map( static fn ( array $layer ): string => $layer['name'] . ':' . $layer['chunk_size'], array_slice( ob_get_status( true ), $levels ) ) ) );
header( 'Content-Type: text/plain' );
echo 'WORDPRESS';
