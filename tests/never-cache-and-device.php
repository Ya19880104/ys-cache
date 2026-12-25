<?php
/**
 * F6 寫入端四條快取路徑（提前快取、內嵌本機快取、Nginx FastCGI／LiteSpeed、邊緣 HTML 快取）驗證 _ys_cache_never_cache，
 * F8 內嵌本機快取電腦與手機分鍵與共用一份（share_devices）的驗證，以及 F9 留言者 cookie 縮短為 3 分鐘驗證。
 */

if ( PHP_SAPI === 'cli-server' && getenv( 'YS_CACHE_F689_ROOT' ) ) {
    $root = (string) getenv( 'YS_CACHE_F689_ROOT' );
    define( 'ABSPATH', $root . '/public/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    define( 'YS_CACHE_DIR', dirname( __DIR__ ) . '/' );
    define( 'YS_CACHE_VERSION', 'test' );
    define( 'YS_CACHE_STORAGE_ROOT', $root . '/storage' );
    define( 'WP_CACHE', true );
    define( 'MINUTE_IN_SECONDS', 60 );
    define( 'HOUR_IN_SECONDS', 3600 );
    define( 'DAY_IN_SECONDS', 86400 );
    $_SERVER['DOCUMENT_ROOT'] = ABSPATH;

    $path = (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
    $mode = (string) ( $_SERVER['HTTP_X_FIXTURE_MODE'] ?? 'local' );
    // unreadable：讀不到設定（資料庫忙、資料表壞了），網站其實用著 LiteSpeed 和 CDN。
    if ( in_array( $mode, [ 'litespeed', 'unreadable' ], true ) ) {
        define( 'LSCWP_V', '7.9.2' );
    }
    // 掛鉤的函式在 advanced-cache.php 之前就有（wp-includes/plugin.php）。
    function did_action( string $hook ): int { return 0; }
    function add_action( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['fixture_actions'][ $hook ][ $prio ][] = $cb; }
    function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['fixture_filters'][ $hook ][ $prio ][] = $cb; }
    function remove_filter( $hook, $cb, $prio = 10 ) {
        $GLOBALS['fixture_filters'][ $hook ][ $prio ] = array_values( array_filter( $GLOBALS['fixture_filters'][ $hook ][ $prio ] ?? [], static fn ( $added ): bool => $added !== $cb ) );
        return true;
    }
    if ( $mode === 'early' ) {
        $_SERVER['HTTPS'] = 'on';
        if ( is_file( WP_CONTENT_DIR . '/advanced-cache.php' ) ) {
            include WP_CONTENT_DIR . '/advanced-cache.php';
        }
    }

    final class WP_Post {
        public function __construct( public int $ID, public string $post_type = 'post', public string $post_content = '' ) {}
    }

    function is_admin() { return $GLOBALS['fixture_admin'] ?? false; }
    function wp_doing_cron() { return false; }
    function is_multisite() { return false; }
    function is_ssl() { return ( $_SERVER['HTTPS'] ?? '' ) === 'on'; }
    function is_user_logged_in() { return false; }
    function is_404() { return isset( $_SERVER['HTTP_X_FIXTURE_MISSING'] ); }
    function is_search() { return false; }
    function is_feed() { return false; }
    function is_preview() { return false; }
    function is_trackback() { return false; }
    function is_embed() { return false; }
    function is_customize_preview() { return false; }
    function post_password_required() { return false; }
    // 與 WordPress 相同：結果可以由 wp_is_mobile 篩選器改變。
    function wp_is_mobile() { return (bool) apply_filters( 'wp_is_mobile', isset( $_SERVER['HTTP_X_FIXTURE_PHONE'] ) ); }
    // WordPress 的 _doing_it_wrong()：主查詢建立之前呼叫條件標籤時，除錯模式把提示印在頁面上。
    function before_query( string $name ): void {
        if ( isset( $_SERVER['HTTP_X_FIXTURE_DEBUG'] ) && ! isset( $GLOBALS['wp_query'] ) ) {
            echo '<b>Notice</b>: Function ' . $name . ' was called <strong>incorrectly</strong>.';
        }
    }
    function is_singular() { before_query( __FUNCTION__ ); return ( $_SERVER['HTTP_X_FIXTURE_SINGULAR'] ?? '1' ) === '1'; }
    // 「文章頁面」（查詢對象是那個頁面）與 WooCommerce 商店頁（商品彙整，商店頁是 42）。
    function is_home() { before_query( __FUNCTION__ ); return ( $_SERVER['HTTP_X_FIXTURE_POSTS_PAGE'] ?? '0' ) === '1'; }
    function is_shop() { before_query( __FUNCTION__ ); return ( $_SERVER['HTTP_X_FIXTURE_SHOP'] ?? '0' ) === '1'; }
    function wc_get_page_id( $page ) { return $page === 'shop' && is_shop() ? 42 : -1; }
    // WooCommerce 的購物車與結帳頁。
    if ( isset( $_SERVER['HTTP_X_FIXTURE_CART'] ) ) {
        function WC() {}
        function is_cart() { return $_SERVER['HTTP_X_FIXTURE_CART'] === 'cart'; }
        function is_checkout() { return $_SERVER['HTTP_X_FIXTURE_CART'] === 'checkout'; }
        function is_account_page() { return $_SERVER['HTTP_X_FIXTURE_CART'] === 'account'; }
        function is_wc_endpoint_url() { return $_SERVER['HTTP_X_FIXTURE_CART'] === 'endpoint'; }
    }
    // YS CART 的頁面：設定裡某一種頁面是 42。
    if ( isset( $_SERVER['HTTP_X_FIXTURE_YS_CART'] ) ) {
        define( 'YS_ECOMMERCE_VERSION', '3.0.7' );
        function get_query_var( $name, $default = '' ) { return $default; }
    }
    function has_shortcode( $content, $tag ) { return str_contains( $content, '[' . $tag . ']' ); }
    function has_block( $block, $content ) { return str_contains( $content, '<!-- wp:' . $block ); }
    function get_queried_object_id() { return (int) ( $_SERVER['HTTP_X_FIXTURE_POST_ID'] ?? 0 ); }
    function get_queried_object() {
        $id = get_queried_object_id();
        return $id > 0 ? new WP_Post( $id ) : null;
    }
    function get_post_meta( $id, $key, $single = false ) {
        $marked = ( $_SERVER['HTTP_X_FIXTURE_NEVER_CACHE'] ?? '0' ) === '1' && $key === '_ys_cache_never_cache' && (int) $id === 42;
        return $single ? ( $marked ? '1' : '' ) : ( $marked ? [ '1' ] : [] );
    }
    function remove_action( ...$args ) { return true; }
    function has_filter( ...$args ) { return false; }
    function has_action( $hook, $cb = false ) { return $hook === 'litespeed_control_set_nocache'; }
    function did_filter( $hook ) { return 0; }
    function apply_filters( $hook, $value, ...$args ) {
        if ( $hook === 'nonce_life' ) {
            return YangSheep\Cache\YSCacheIntegrations::sawNonce( DAY_IN_SECONDS, $args[0] ?? -1 );
        }
        if ( $hook === 'wp_is_mobile' ) {
            foreach ( $GLOBALS['fixture_filters'][ $hook ] ?? [] as $callbacks ) {
                foreach ( $callbacks as $callback ) {
                    $value = $callback( $value );
                }
            }
            return $value;
        }
        if ( $hook === 'ys_cache_comment_cookie_lifetime' && isset( $_SERVER['HTTP_X_FIXTURE_COMMENT_TTL'] ) ) {
            return (int) $_SERVER['HTTP_X_FIXTURE_COMMENT_TTL'];
        }
        return $value;
    }
    function do_action( $hook, ...$args ) {
        if ( $hook === 'litespeed_control_set_nocache' ) {
            header( 'X-Fixture-LS-NoCache: yes' );
        }
    }
    function get_option( $name, $default = false ) {
        if ( $name === 'active_plugins' ) {
            return isset( $_SERVER['HTTP_X_FIXTURE_BLOCKING'] ) ? [ 'wp-rocket/wp-rocket.php' ] : [];
        }
        if ( $name === 'home' ) {
            return home_url();
        }
        if ( $name === 'ys_ec_page_' . ( $_SERVER['HTTP_X_FIXTURE_YS_CART'] ?? '' ) . '_id' ) {
            return 42;
        }
        return $default;
    }
    function get_site_option( $name, $default = false ) { return $default; }
    function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
    function wp_normalize_path( $path ) { return str_replace( '\\', '/', $path ); }
    function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
    function wp_salt( $scope = 'auth' ) { return 'f689-local-salt'; }
    function get_current_blog_id() { return 1; }
    function determine_locale() { return 'en_US'; }
    function wp_nonce_tick( $action = -1 ) { return 1234; }
    function home_url( $sub = '' ) {
        $scheme = is_ssl() ? 'https' : 'http';
        return $scheme . '://store.example.test' . $sub;
    }
    function wp_get_upload_dir() { return [ 'baseurl' => home_url( '/wp-content/uploads' ) ]; }
    function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
    function wp_json_encode( $value ) { return json_encode( $value ); }
    function wp_check_invalid_utf8( $value ) { return (string) $value; }
    function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
    function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
    function __( $text, $domain = '' ) { return $text; }

    final class FixtureLiteSpeed {
        public static function cls( string $name ): self { return new self(); }
        public function get_ttl(): int { return 300; }
        public static function set_custom_ttl( int $ttl, string $reason ): void {}
    }
    class_alias( FixtureLiteSpeed::class, 'LiteSpeed\Root' );
    class_alias( FixtureLiteSpeed::class, 'LiteSpeed\Control' );

    final class FixtureNginx {
        public static function configured(): bool { return true; }
    }
    class_alias( FixtureNginx::class, 'YangSheep\Cache\YSCacheNginx' );

    final class FixturePreload {
        public const HOOK = 'ys_cache_preload';
        public const TARGETS = [ 'home', 'pages', 'posts' ];
        public static function register(): void {}
        public static function speed( array $settings ): array { return [ 45, 0.5 ]; }
        public static function skipped( array $settings ): array { return []; }
        public static function isPreloadRequest(): bool { return false; }
        // 寫入端在副本寫入成功後把網址記給預載（tests/early-writer.php 驗證這個呼叫）。
        public static function seen( string $path, string $query = '' ): void {}
    }
    class_alias( FixturePreload::class, 'YangSheep\Cache\YSCachePreload' );

    $settingsPayload = [
        'enabled' => $mode !== 'disabled',
        'ttl_seconds' => 3600,
        'auto_purge' => true,
        'early' => $mode === 'early',
        'share_devices' => isset( $_SERVER['HTTP_X_FIXTURE_SHARE'] ),
        'exclude_paths' => '/excluded/*',
        'ignore_params' => 'my_ref',
        'public_cf7_paths' => "/public-form/\n/public-form-proxy/",
        'providers' => [
            'nginx' => [ 'enabled' => $mode === 'nginx', 'rules_verified' => true ],
            'litespeed' => [ 'enabled' => $mode === 'litespeed', 'rules_verified' => true ],
            'enhance' => [ 'enabled' => $mode === 'enhance', 'delegate_html' => $mode === 'enhance', 'rules_verified' => true ],
            'cdn' => $mode === 'edge' ? [ [ 'provider' => 'cloudflare', 'enabled' => true, 'scope' => 'html', 'html_cache_verified' => true, 'hostname' => '' ] ] : [],
        ],
    ];

    $wpdb = new class( $settingsPayload, $mode !== 'unreadable' ) {
        public string $prefix = 'wp_';
        public function __construct( private array $settings, private bool $works ) {}
        public function get_var( $query ) {
            if ( ! $this->works ) { return null; }
            if ( str_contains( (string) $query, "setting_name = 'generation'" ) ) { return 'g1'; }
            if ( str_contains( (string) $query, "setting_name = 'settings'" ) ) { return json_encode( $this->settings ); }
            return null;
        }
        public function prepare( $query, ...$args ) { return $query; }
        public function get_results( $query ) { return [ (object) [ 'setting_name' => 'generation', 'setting_value' => 'g1' ] ]; }
        public function replace( $table, $row ) { return 1; }
        public function query( $query ) { return $this->works ? 0 : false; }
    };

    spl_autoload_register( static function ( string $class ): void {
        $prefix = 'YangSheep\\Cache\\';
        $file = YS_CACHE_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
        if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) {
            require_once $file;
        }
    } );

    if ( $path === '/__sync-early/' ) {
        $ok = YangSheep\Cache\YSCacheEarly::sync( YangSheep\Cache\YSCache::settings() );
        echo json_encode( [ 'synced' => $ok, 'dir' => YangSheep\Cache\YSCacheEarly::directory() ] );
        return;
    }

    if ( $path === '/__comment-cookie/' ) {
        $cache = YangSheep\Cache\YSCache::instance();
        $cb = $GLOBALS['fixture_filters']['comment_cookie_lifetime'][10][0] ?? null;
        $lifetime = is_callable( $cb ) ? $cb( 30000000 ) : -1;
        echo json_encode( [ 'lifetime' => $lifetime ] );
        return;
    }

    if ( $path === '/__blocksy/' ) {
        YangSheep\Cache\YSCache::instance();
        $cb = $GLOBALS['fixture_filters']['blocksy:cache-manager:page-is-cached'][10][0] ?? null;
        echo json_encode( [ 'cached' => is_callable( $cb ) ? [ $cb( false ), $cb( true ) ] : null ] );
        return;
    }

    register_shutdown_function( static function (): void {
        for ( $levels = ob_get_level(); $levels > 0; $levels-- ) {
            ob_end_flush();
        }
    } );
    // 伺服器規則或外掛放進 $_GET、網址上沒有的參數。
    if ( isset( $_SERVER['HTTP_X_FIXTURE_EXTRA_GET'] ) ) {
        $_GET['lang'] = 'en';
    }
    // 佈景的 functions.php、init、主查詢（pre_get_posts）與 wp 階段的程式問到的裝置。
    $seen = [ wp_is_mobile() ? 'P' : 'D' ];
    // 別的外掛載入時就決定這次請求不要快取。
    if ( isset( $_SERVER['HTTP_X_FIXTURE_FIRST_NOCACHE'] ) ) {
        define( 'DONOTCACHEPAGE', true );
    }
    $cache = YangSheep\Cache\YSCache::instance();
    $seen[] = wp_is_mobile() ? 'P' : 'D';
    // 外掛都載入之後，WordPress 才建立主查詢。
    $GLOBALS['wp_query'] = new stdClass();
    if ( isset( $_SERVER['HTTP_X_FIXTURE_LOGIN'] ) ) {
        // WPS Hide Login 這類外掛把登入頁放在別的網址：wp_loaded 時載入 wp-login.php。
        foreach ( $GLOBALS['fixture_actions']['login_init'][0] ?? [] as $cb ) {
            $cb();
        }
        echo 'LOGIN ' . ( wp_is_mobile() ? 'PHONE' : 'DESKTOP' );
        return;
    }
    if ( $mode === 'litespeed' ) {
        header( 'X-LiteSpeed-Cache-Control: public,max-age=300' );
        ob_start( static fn ( string $html ): string => $cache->protectLiteSpeedBody( $html ) );
    }
    header( 'Content-Type: text/html; charset=UTF-8' );
    $cache->holdExternalHtml();
    if ( str_starts_with( $path, '/wp-json/' ) ) {
        // REST API 在 parse_request 優先序 10 回應，不會到 wp 階段。
        $GLOBALS['wp'] = (object) [ 'query_vars' => [ 'rest_route' => substr( $path, 8 ) ] ];
        $cache->captureGeneration();
        echo 'REST ' . ( wp_is_mobile() ? 'PHONE' : 'DESKTOP' );
        return;
    }
    $cache->captureGeneration();
    $seen[] = wp_is_mobile() ? 'P' : 'D';
    $cache->reviewSharedRender();
    // 後台的文章列表也會觸發 wp。只有這一段算後台：這支測試沒有準備後台畫面要用的函式。
    $GLOBALS['fixture_admin'] = isset( $_SERVER['HTTP_X_FIXTURE_ADMIN'] );
    $cache->protectCartHeaders();
    $GLOBALS['fixture_admin'] = false;
    $seen[] = wp_is_mobile() ? 'P' : 'D';
    // 別的外掛在 template_redirect 才決定這一頁不要快取。
    if ( isset( $_SERVER['HTTP_X_FIXTURE_LATE_NOCACHE'] ) ) {
        add_action( 'template_redirect', static function (): void {
            define( 'DONOTCACHEPAGE', true );
        } );
    }
    // 模擬 WordPress 依序觸發 template_redirect（含優先序 0 的 applyNeverCachePost 與 PHP_INT_MAX 的 protectPrivateResponse）。
    $redirects = $GLOBALS['fixture_actions']['template_redirect'] ?? [];
    ksort( $redirects );
    foreach ( $redirects as $group ) {
        foreach ( $group as $cb ) {
            $cb();
        }
    }
    header( 'X-Fixture-Donotcache: ' . ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ? '1' : '0' ) );
    $template = $cache->serveOrCapture( 'fixture-template' );
    if ( $template !== 'fixture-template' ) {
        include $template;
        return;
    }
    $device = implode( '', $seen ) . ' ' . ( wp_is_mobile() ? 'PHONE-VIEW' : 'DESKTOP-VIEW' );
    echo '<!doctype html><html><head><title>F689</title></head><body><main>' . $device . ':' . $path . '</main></body></html>';
    return;
}

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

$root = sys_get_temp_dir() . '/ys-cache-f689-' . bin2hex( random_bytes( 6 ) );
mkdir( $root . '/public/wp-content', 0700, true );
mkdir( $root . '/storage', 0700, true );

function delete_tree( string $dir ): void {
    if ( ! is_dir( $dir ) ) { return; }
    $items = scandir( $dir ) ?: [];
    foreach ( $items as $item ) {
        if ( $item === '.' || $item === '..' ) { continue; }
        $path = $dir . '/' . $item;
        is_dir( $path ) ? delete_tree( $path ) : @unlink( $path );
    }
    @rmdir( $dir );
}

$socket = @stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );
if ( ! $socket ) {
    throw new RuntimeException( "Could not reserve port: $errstr" );
}
$address = stream_socket_get_name( $socket, false );
fclose( $socket );

$env = array_merge( $_ENV, getenv(), [ 'YS_CACHE_F689_ROOT' => $root ] );
// 伺服器的紀錄寫到檔案：寫到沒有人讀的管線，請求多了會塞滿，伺服器就停在寫紀錄。
$process = proc_open(
    [ PHP_BINARY, '-S', $address, __FILE__ ],
    [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $root . '/server.log', 'a' ], 2 => [ 'file', $root . '/server.log', 'a' ] ],
    $pipes,
    dirname( __DIR__ ),
    $env
);
register_shutdown_function( static function () use ( $process, $pipes, $root ): void {
    foreach ( $pipes as $pipe ) { @fclose( $pipe ); }
    if ( is_resource( $process ) ) { @proc_terminate( $process ); @proc_close( $process ); }
    delete_tree( $root );
} );

// 等待伺服器就緒。
$ready = false;
for ( $i = 0; $i < 50; $i++ ) {
    $probe = @fsockopen( '127.0.0.1', (int) explode( ':', $address )[1], $e, $s, 0.1 );
    if ( $probe ) { fclose( $probe ); $ready = true; break; }
    usleep( 50000 );
}
if ( ! $ready ) {
    throw new RuntimeException( 'Fixture PHP server did not start.' );
}

function http_get( string $address, string $path, array $headers = [] ): array {
    $headerText = implode( "\r\n", array_merge( [ 'Host: store.example.test', 'Connection: close' ], $headers ) ) . "\r\n";
    $ctx = stream_context_create( [ 'http' => [ 'method' => 'GET', 'header' => $headerText, 'ignore_errors' => true, 'timeout' => 5 ] ] );
    $body = (string) file_get_contents( 'http://' . $address . $path, false, $ctx );
    // 中斷的頁面沒有標頭，看起來和「照規則沒有送」一樣。
    if ( str_contains( $body, 'Fatal error' ) ) {
        throw new RuntimeException( $path . ' (' . implode( ', ', $headers ) . "):\n" . strip_tags( $body ) );
    }
    $parsed = [];
    foreach ( $http_response_header ?? [] as $line ) {
        if ( str_contains( $line, ':' ) ) {
            [ $name, $value ] = explode( ':', $line, 2 );
            $parsed[ strtolower( trim( $name ) ) ] = trim( $value );
        }
    }
    return [ $body, $parsed ];
}

function expect_same( $expected, $actual, string $label ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $label . "\nexpected: " . var_export( $expected, true ) . "\nactual:   " . var_export( $actual, true ) );
    }
}

function count_files( string $dir, string $ext ): int {
    if ( ! is_dir( $dir ) ) { return 0; }
    $count = 0;
    $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
    foreach ( $it as $file ) {
        if ( $file->isFile() && str_ends_with( $file->getFilename(), $ext ) ) {
            $count++;
        }
    }
    return $count;
}

// ===== F6 路徑 1：提前快取寫入（finishEarly / storeEarly）=====
[ $syncBody ] = http_get( $address, '/__sync-early/', [ 'X-Fixture-Mode: early' ] );
$sync = json_decode( $syncBody, true );
expect_same( true, ! empty( $sync['synced'] ), 'Early drop-in synced for test' );
$earlyDir = (string) $sync['dir'];
// 讓 .epoch 的修改時間早於後續測試請求，避免同秒內被 changedSince() 判定為剛清除而略過寫入。
@touch( $earlyDir . '/.epoch', time() - 2 );

// 單篇標記 _ys_cache_never_cache = '1'：不寫入提前快取，連送兩次皆 BYPASS。
foreach ( [ 1, 2 ] as $attempt ) {
    [ , $h ] = http_get( $address, '/early-never/', [ 'X-Fixture-Mode: early', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 42', 'X-Fixture-Never-Cache: 1' ] );
    expect_same( '1', $h['x-fixture-donotcache'] ?? '', 'Early never-cache post defines DONOTCACHEPAGE (attempt ' . $attempt . ')' );
    expect_same( 'BYPASS', $h['x-ys-cache'] ?? '', 'Early never-cache post returns BYPASS (attempt ' . $attempt . ')' );
    expect_same( true, str_contains( $h['cache-control'] ?? '', 'no-store' ), 'Early never-cache post sends no-store (attempt ' . $attempt . ')' );
}
expect_same( 0, count_files( $earlyDir, '.page' ), 'Early store has zero cached files for never-cache post' );

// 一般文章與彙整頁照常寫入並命中提前快取。
[ , $h ] = http_get( $address, '/early-normal/', [ 'X-Fixture-Mode: early', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 99', 'X-Fixture-Never-Cache: 0' ] );
expect_same( 'MISS', $h['x-ys-cache'] ?? '', 'Normal post is early MISS first' );
[ , $h ] = http_get( $address, '/early-normal/', [ 'X-Fixture-Mode: early', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 99', 'X-Fixture-Never-Cache: 0' ] );
expect_same( [ 'HIT', 'early' ], [ $h['x-ys-cache'] ?? '', $h['x-ys-cache-engine'] ?? '' ], 'Normal post hits early cache' );

// 非單篇（is_singular = false）即使主查詢 ID 為 42 也不受影響。
[ , $h ] = http_get( $address, '/early-archive/', [ 'X-Fixture-Mode: early', 'X-Fixture-Singular: 0', 'X-Fixture-Post-Id: 42', 'X-Fixture-Never-Cache: 1' ] );
expect_same( 'MISS', $h['x-ys-cache'] ?? '', 'Archive page ignores singular never-cache meta' );
[ , $h ] = http_get( $address, '/early-archive/', [ 'X-Fixture-Mode: early', 'X-Fixture-Singular: 0', 'X-Fixture-Post-Id: 42', 'X-Fixture-Never-Cache: 1' ] );
expect_same( 'HIT', $h['x-ys-cache'] ?? '', 'Archive page hits early cache' );
// 「文章頁面」與 WooCommerce 商店頁是彙整，編輯畫面一樣有這個勾選：勾了就不寫入。
foreach ( [ 'blog' => [ 'X-Fixture-Posts-Page: 1', 'X-Fixture-Post-Id: 42' ], 'shop' => [ 'X-Fixture-Shop: 1', 'X-Fixture-Post-Id: 0' ] ] as $page => $headers ) {
    foreach ( [ 1, 2 ] as $attempt ) {
        [ , $h ] = http_get( $address, '/early-' . $page . '/', [ 'X-Fixture-Mode: early', 'X-Fixture-Singular: 0', 'X-Fixture-Never-Cache: 1', ...$headers ] );
        expect_same( [ '1', 'BYPASS' ], [ $h['x-fixture-donotcache'] ?? '', $h['x-ys-cache'] ?? '' ], 'Never-cache ' . $page . ' page is not stored (attempt ' . $attempt . ')' );
    }
}

// ===== F6 路徑 2：內嵌本機快取（YSCacheStorage）=====
$inlineBefore = count_files( $root . '/storage', '.html' );
[ , $h ] = http_get( $address, '/local-never/', [ 'X-Fixture-Mode: local', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 42', 'X-Fixture-Never-Cache: 1' ] );
expect_same( '1', $h['x-fixture-donotcache'] ?? '', 'Inline never-cache post defines DONOTCACHEPAGE' );
expect_same( 'BYPASS', $h['x-ys-cache'] ?? '', 'Inline never-cache post returns BYPASS' );
expect_same( $inlineBefore, count_files( $root . '/storage', '.html' ), 'Inline storage writes no file for never-cache post' );

// ===== F6 路徑 3：Nginx FastCGI 與 LiteSpeed 回應標頭 =====
[ , $h ] = http_get( $address, '/nginx-never/', [ 'X-Fixture-Mode: nginx', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 42', 'X-Fixture-Never-Cache: 1' ] );
expect_same( '0', $h['x-accel-expires'] ?? '', 'Nginx FastCGI keeps X-Accel-Expires: 0 on never-cache post' );
expect_same( 'BYPASS', $h['x-ys-cache'] ?? '', 'Nginx FastCGI returns BYPASS (not DELEGATED) on never-cache post' );
expect_same( true, str_contains( $h['cache-control'] ?? '', 'no-store' ), 'Nginx FastCGI keeps no-store on never-cache post' );

[ , $h ] = http_get( $address, '/nginx-normal/', [ 'X-Fixture-Mode: nginx', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 99', 'X-Fixture-Never-Cache: 0' ] );
expect_same( 'DELEGATED', $h['x-ys-cache'] ?? '', 'Nginx FastCGI still delegates normal post' );
expect_same( true, str_starts_with( $h['x-accel-expires'] ?? '', '@' ), 'Nginx FastCGI sets expiry on normal post' );

[ , $h ] = http_get( $address, '/ls-never/', [ 'X-Fixture-Mode: litespeed', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 42', 'X-Fixture-Never-Cache: 1' ] );
expect_same( 'no-cache', $h['x-litespeed-cache-control'] ?? '', 'LiteSpeed sends X-LiteSpeed-Cache-Control: no-cache on never-cache post' );
expect_same( 'yes', $h['x-fixture-ls-nocache'] ?? '', 'LiteSpeed triggers litespeed_control_set_nocache on never-cache post' );
expect_same( true, str_contains( $h['cache-control'] ?? '', 'no-store' ), 'LiteSpeed keeps no-store on never-cache post' );

[ , $h ] = http_get( $address, '/ls-normal/', [ 'X-Fixture-Mode: litespeed', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 99', 'X-Fixture-Never-Cache: 0' ] );
expect_same( 'public,max-age=300', $h['x-litespeed-cache-control'] ?? '', 'LiteSpeed still allows normal post' );

// ===== F6 路徑 4：邊緣 HTML 快取（Edge CDN HTML）=====
$edgeFilesBefore = count_files( $root . '/storage', '.html' );
[ , $h ] = http_get( $address, '/edge-never/', [ 'X-Fixture-Mode: edge', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 42', 'X-Fixture-Never-Cache: 1' ] );
expect_same( 'BYPASS', $h['x-ys-cache'] ?? '', 'Edge HTML returns BYPASS on never-cache post' );
expect_same( true, str_contains( $h['cache-control'] ?? '', 'no-store' ) && ! str_contains( $h['cache-control'] ?? '', 's-maxage' ),
    'Edge HTML never emits public/s-maxage on never-cache post' );
expect_same( $edgeFilesBefore, count_files( $root . '/storage', '.html' ), 'Edge HTML writes no local copy on never-cache post' );

[ , $h ] = http_get( $address, '/edge-normal/', [ 'X-Fixture-Mode: edge', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 99', 'X-Fixture-Never-Cache: 0' ] );
expect_same( true, str_contains( $h['cache-control'] ?? '', 'public, max-age=0, s-maxage=' ), 'Edge HTML still releases s-maxage on normal post' );

// ===== 讀不到設定：不知道外面有沒有 CDN、伺服器快取 =====
// 購物車、結帳、帳戶頁、YS CART 的這類頁面與勾選「不要快取這個頁面」的頁面照樣不讓任何一層存；其他頁面和 YS CACHE 關著時一樣，不送標頭（送了的話，資料庫一直壞著的網站整站沒有快取）。
$private = static function ( string $path, array $headers ) use ( $address ): array {
    [ , $h ] = http_get( $address, $path, [ 'X-Fixture-Singular: 1', ...$headers ] );
    return [ $h['cache-control'] ?? '', $h['x-accel-expires'] ?? '', $h['x-fixture-ls-nocache'] ?? '' ];
};
$nowhere = [ 'private, no-cache, no-store, must-revalidate', '0', 'yes' ];
foreach ( [
    'the cart' => [ $nowhere, [ 'X-Fixture-Cart: cart' ] ],
    'the checkout' => [ $nowhere, [ 'X-Fixture-Cart: checkout' ] ],
    'the account page' => [ $nowhere, [ 'X-Fixture-Cart: account' ] ],
    'an order in the account' => [ $nowhere, [ 'X-Fixture-Cart: endpoint' ] ],
    ...array_map( static fn ( string $page ): array => [ $nowhere, [ 'X-Fixture-Ys-Cart: ' . $page, 'X-Fixture-Post-Id: 42' ] ],
        [ 'cart' => 'cart', 'thankyou' => 'thankyou', 'dashboard' => 'dashboard', 'login' => 'login', 'register' => 'register', 'order_lookup' => 'order_lookup', 'coupon_center' => 'coupon_center' ] ),
    'another page of YS CART' => [ [ '', '', '' ], [ 'X-Fixture-Ys-Cart: shop', 'X-Fixture-Post-Id: 99' ] ],
    'a page of the shop' => [ [ '', '', '' ], [ 'X-Fixture-Cart: no' ] ],
    'the cart in the admin' => [ [ '', '', '' ], [ 'X-Fixture-Cart: cart', 'X-Fixture-Admin: 1' ] ],
    'a page' => [ [ '', '', '' ], [] ],
    'a page marked never cache' => [ $nowhere, [ 'X-Fixture-Post-Id: 42', 'X-Fixture-Never-Cache: 1' ] ],
] as $what => [ $expected, $headers ] ) {
    expect_same( $expected, $private( '/unreadable/', [ 'X-Fixture-Mode: unreadable', ...$headers ] ), 'The settings cannot be read: ' . $what );
}
// 讀得到、快取關著、也沒有別的層：和以前一樣，什麼都不送。
foreach ( [ 'the cart' => [ 'X-Fixture-Cart: cart' ], 'the account page' => [ 'X-Fixture-Cart: account' ], 'a page marked never cache' => [ 'X-Fixture-Post-Id: 42', 'X-Fixture-Never-Cache: 1' ] ] as $what => $headers ) {
    expect_same( [ '', '', '' ], $private( '/disabled/', [ 'X-Fixture-Mode: disabled', ...$headers ] ), 'YS CACHE is off: ' . $what );
}
expect_same( [ $nowhere[0], '0', '' ], $private( '/cart/', [ 'X-Fixture-Mode: edge', 'X-Fixture-Cart: cart' ] ), 'A CDN keeps the pages: the cart' );

// ===== F8：內嵌本機快取分電腦與手機 =====
[ $d1, $hd1 ] = http_get( $address, '/local-device/', [ 'X-Fixture-Mode: local', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 99' ] );
expect_same( [ 'MISS', true ], [ $hd1['x-ys-cache'] ?? '', str_contains( $d1, 'DDDD DESKTOP-VIEW:/local-device/' ) ], 'Desktop inline first load is MISS with desktop markup' );

[ $d2, $hd2 ] = http_get( $address, '/local-device/', [ 'X-Fixture-Mode: local', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 99' ] );
expect_same( [ 'HIT', true ], [ $hd2['x-ys-cache'] ?? '', str_contains( $d2, 'DDDD DESKTOP-VIEW:/local-device/' ) ], 'Desktop inline second load is HIT with desktop markup' );

[ $m1, $hm1 ] = http_get( $address, '/local-device/', [ 'X-Fixture-Mode: local', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 99', 'X-Fixture-Phone: 1' ] );
expect_same( [ 'MISS', true ], [ $hm1['x-ys-cache'] ?? '', str_contains( $m1, 'PPPP PHONE-VIEW:/local-device/' ) ], 'Phone inline first load misses desktop key and renders phone markup' );

[ $m2, $hm2 ] = http_get( $address, '/local-device/', [ 'X-Fixture-Mode: local', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 99', 'X-Fixture-Phone: 1' ] );
expect_same( [ 'HIT', true ], [ $hm2['x-ys-cache'] ?? '', str_contains( $m2, 'PPPP PHONE-VIEW:/local-device/' ) ], 'Phone inline second load hits phone cache' );

[ $d3, $hd3 ] = http_get( $address, '/local-device/', [ 'X-Fixture-Mode: local', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 99' ] );
expect_same( [ 'HIT', true ], [ $hd3['x-ys-cache'] ?? '', str_contains( $d3, 'DDDD DESKTOP-VIEW:/local-device/' ) ], 'Desktop cache remains separate from phone cache' );

// ===== 追蹤參數：WordPress 內的快取 =====
// 只帶追蹤參數的訪客收到乾淨網址的副本。他先來時不寫入：那一頁是帶著他的參數產生的。
$visit = static function ( string $path, array $headers = [], int $post = 99 ) use ( $address ): string {
    [ $body, $h ] = http_get( $address, $path, [ 'X-Fixture-Mode: local', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: ' . $post, ...$headers ] );
    expect_same( true, str_contains( $body, '</main>' ), $path . ' is a whole page' );
    return $h['x-ys-cache'] ?? '';
};
expect_same( [ 'BYPASS', 'BYPASS', 'MISS', 'HIT' ], [ $visit( '/tracked/?utm_source=line' ), $visit( '/tracked/?utm_source=line' ), $visit( '/tracked/' ), $visit( '/tracked/' ) ], 'A tracked visit is not stored' );
foreach ( [ '?utm_source=line&utm_campaign=x', '?fbclid=IwAR0abc', '?openExternalBrowser=1', '?', '?&gclid=1', '?my_ref=7' ] as $query ) {
    expect_same( 'HIT', $visit( '/tracked/' . $query ), 'A tracked visit gets the stored page: ' . $query );
}
// 其他參數、別人的標頭與 cookie、手機、排除的路徑照舊。
foreach ( [ 'another parameter' => [ '/tracked/?color=red', [] ], 'a tracked address with another parameter' => [ '/tracked/?utm_source=line&page=2', [] ], 'a cart' => [ '/tracked/?fbclid=1', [ 'Cookie: woocommerce_items_in_cart=1' ] ],
    'a phone without a copy' => [ '/tracked/?fbclid=1', [ 'X-Fixture-Phone: 1' ] ], 'an excluded path' => [ '/excluded/page/?fbclid=1', [] ], 'a page that is never cached' => [ '/tracked/?fbclid=1', [ 'X-Fixture-Never-Cache: 1' ], 42 ],
    'a parameter that only PHP sees' => [ '/tracked/?fbclid=1', [ 'X-Fixture-Extra-Get: 1' ] ], 'the same at the clean address' => [ '/tracked/', [ 'X-Fixture-Extra-Get: 1' ] ] ] as $what => $request ) {
    expect_same( false, $visit( ...$request ) === 'HIT', 'Not for ' . $what );
}
expect_same( 'HIT', $visit( '/tracked/' ), 'The stored page is still there' );
$visit( '/public-form/' );
expect_same( [ 'HIT', 'BYPASS' ], [ $visit( '/public-form/' ), $visit( '/public-form/?utm_source=line' ) ], 'A form may read the parameters' );
// CDN 與伺服器快取以整個網址分頁，清除時清不到帶參數的網址：不把這種回應交給它們。
[ , $h ] = http_get( $address, '/tracked-edge/', [ 'X-Fixture-Mode: edge', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 99' ] );
expect_same( true, str_contains( $h['cache-control'] ?? '', 's-maxage=' ), 'The clean address goes to the CDN' );
[ , $h ] = http_get( $address, '/tracked-edge/?fbclid=1', [ 'X-Fixture-Mode: edge', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 99' ] );
expect_same( [ 'HIT', false ], [ $h['x-ys-cache'] ?? '', str_contains( $h['cache-control'] ?? '', 's-maxage=' ) ], 'The tracked address does not' );

// ===== 電腦與手機共用一份（share_devices）=====
// 共用的那一份是電腦版：手機訪客先來時，佈景與外掛問 wp_is_mobile() 也得到「不是手機」，存下的內容才不會隨第一個訪客而變。
$phoneAgent = 'User-Agent: Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';
$desktopAgent = 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/148.0.0.0 Safari/537.36';
$phone = [ $phoneAgent, 'X-Fixture-Phone: 1', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 99' ];
$desktop = [ $desktopAgent, 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 99' ];
$see = static function ( string $path, array $headers ) use ( $address ): array {
    [ $body, $h ] = http_get( $address, $path, $headers );
    // 佈景的 functions.php 與 init 之後、主查詢、wp 階段問到的裝置（D 電腦、P 手機），以及頁面本身的。
    return [ $h['x-ys-cache'] ?? '', preg_match( '~([DP]{4}) (PHONE|DESKTOP)-VIEW~', $body, $match ) === 1 ? $match[1] . ' ' . $match[2] : '' ];
};
$local = [ 'X-Fixture-Mode: local', 'X-Fixture-Share: 1' ];
// WordPress 內的快取沒有讀取器：從 YS CACHE 載入起（第一個字母之後）就當成電腦。
expect_same( [ 'MISS', 'PDDD DESKTOP' ], $see( '/shared-local/', [ ...$local, ...$phone ] ), 'A phone that comes first renders the version for computers' );
expect_same( [ 'HIT', 'PDDD DESKTOP' ], $see( '/shared-local/', [ ...$local, ...$desktop ] ), 'Computers get the same copy' );
expect_same( [ 'HIT', 'PDDD DESKTOP' ], $see( '/shared-local/', [ ...$local, ...$phone ] ), 'Phones too' );
$never = [ $phoneAgent, 'X-Fixture-Phone: 1', 'X-Fixture-Singular: 1', 'X-Fixture-Post-Id: 42', 'X-Fixture-Never-Cache: 1' ];
expect_same( [ 'BYPASS', 'PDDP PHONE' ], $see( '/shared-local-never/', [ ...$local, ...$never ] ), 'A page that is not cached knows the phone as soon as WordPress has found it' );
expect_same( [ 'BYPASS', 'PDDD PHONE' ], $see( '/shared-local-late/', [ ...$local, ...$phone, 'X-Fixture-Late-Nocache: 1' ] ), 'also when another plugin decides that late' );
// 看請求本身就知道不會寫入的，從頭到尾都是手機：有查詢字串、登入或購物車的 cookie、排除的路徑。
foreach ( [ 'a query string' => [ '/shared-local/?color=red', [] ], 'a login cookie' => [ '/shared-local/', [ 'Cookie: wordpress_logged_in_abc=1' ] ],
    'a cart cookie' => [ '/shared-local/', [ 'Cookie: woocommerce_items_in_cart=1' ] ], 'an excluded path' => [ '/excluded/page/', [] ] ] as $what => [ $path, $headers ] ) {
    expect_same( 'PPPP PHONE', $see( $path, [ ...$local, ...$phone, ...$headers ] )[1], 'a phone stays a phone with ' . $what );
}
expect_same( 'PPPP PHONE', $see( '/shared-local-first/', [ ...$local, ...$phone, 'X-Fixture-First-Nocache: 1' ] )[1], 'a phone stays a phone when another plugin has already refused caching' );
// 檔案與 PHP 程式的網址不是頁面：要等 WordPress 走到 wp 階段、確定是頁面才當成電腦。
foreach ( [ '/wp-signup.php', '/feed.xml' ] as $path ) {
    expect_same( 'PPPD DESKTOP', $see( $path, [ ...$local, ...$phone ] )[1], 'A phone stays a phone until WordPress shows a page at ' . $path );
}
// 不是頁面的請求：外掛換過網址的登入頁，REST。
$body = static fn ( string $path, array $headers ): string => trim( http_get( $address, $path, $headers )[0] );
foreach ( [ 'local', 'early' ] as $mode ) {
    http_get( $address, '/__sync-early/', [ 'X-Fixture-Mode: ' . $mode, 'X-Fixture-Share: 1' ] );
    expect_same( 'LOGIN PHONE', $body( '/my-login/', [ 'X-Fixture-Mode: ' . $mode, 'X-Fixture-Share: 1', ...$phone, 'X-Fixture-Login: 1' ] ), 'A login page at another address knows the phone: ' . $mode );
    expect_same( 'REST PHONE', $body( '/wp-json/popup/v1/list', [ 'X-Fixture-Mode: ' . $mode, 'X-Fixture-Share: 1', ...$phone ] ), 'So does the REST API: ' . $mode );
    // 除錯模式的提示會跟著頁面存進快取，每位訪客都看得到。
    expect_same( '<!doctype html>', substr( $body( '/shared-debug/', [ 'X-Fixture-Mode: ' . $mode, 'X-Fixture-Share: 1', 'X-Fixture-Debug: 1', ...$phone ] ), 0, 15 ),
        'Nothing asks which page this is before WordPress knows: ' . $mode );
}
expect_same( [ 'MISS', 'PPPP PHONE' ], $see( '/separate-local/', [ 'X-Fixture-Mode: local', ...$phone ] ), 'Without the option nothing changes' );
expect_same( 'PPPP PHONE', $see( '/shared-disabled/', [ 'X-Fixture-Mode: disabled', 'X-Fixture-Share: 1', ...$phone ] )[1], 'Neither does the option while the cache is off' );
// WordPress 找到內容之後才知道不寫入的：從 wp 階段起恢復成手機，佈景選樣板時（template_redirect 之前）已經知道。
expect_same( 'PDDP PHONE', $see( '/shared-missing/', [ ...$local, ...$phone, 'X-Fixture-Missing: 1' ] )[1], 'A missing page knows the phone as soon as WordPress finds nothing' );

$early = [ 'X-Fixture-Mode: early', 'X-Fixture-Share: 1' ];
[ $syncBody ] = http_get( $address, '/__sync-early/', $early );
expect_same( true, json_decode( $syncBody, true )['synced'] ?? null, 'The early reader learns the option' );
@touch( $earlyDir . '/.epoch', time() - 2 );
// 提前快取的讀取器比所有外掛都早：從頭到尾都是電腦。
expect_same( [ 'MISS', 'DDDD DESKTOP' ], $see( '/shared-early/', [ ...$early, ...$phone ] ), 'Early cache: a phone that comes first renders the version for computers' );
$copies = count_files( $earlyDir, '.page' );
expect_same( [ 'HIT', 'DDDD DESKTOP' ], $see( '/shared-early/', [ ...$early, ...$desktop ] ), 'Early cache: computers get the same copy' );
expect_same( [ 'HIT', 'DDDD DESKTOP' ], $see( '/shared-early/', [ ...$early, ...$phone ] ), 'Early cache: phones too' );
expect_same( $copies, count_files( $earlyDir, '.page' ), 'Early cache: one copy' );
expect_same( [ 'BYPASS', 'PHONE' ], [ $see( '/shared-early-never/', [ ...$early, ...$never ] )[0], explode( ' ', $see( '/shared-early-never/', [ ...$early, ...$never ] )[1] )[1] ],
    'Early cache: a page that is not cached still knows that the visitor uses a phone' );
expect_same( [ 'BYPASS', 'DDDD PHONE' ], $see( '/shared-early-late/', [ ...$early, ...$phone, 'X-Fixture-Late-Nocache: 1' ] ), 'Early cache: also when another plugin decides that late' );
expect_same( 'PPPP PHONE', $see( '/shared-early/', [ ...$early, ...$phone, 'Cookie: wordpress_logged_in_abc=1' ] )[1], 'Early cache: a member who uses a phone' );
expect_same( 'PPPP PHONE', $see( '/wp-signup.php', [ ...$early, ...$phone ] )[1], 'Early cache: a PHP file' );
// 公開表單頁由 WordPress 內的快取寫入，不經過讀取器；提前快取不寫入的請求（要 JSON 的）在 WordPress 解析網址時就恢復成手機。
expect_same( 'PDDD DESKTOP', $see( '/public-form/', [ ...$early, ...$phone ] )[1], 'Early cache: a form page has one copy too' );
expect_same( 'PDDD DESKTOP', $see( '/public-form-proxy/', [ ...$early, ...$phone, 'X-Forwarded-Port: 8443' ] )[1], 'Early cache: also when only the cache inside WordPress can store it' );
expect_same( 'PDPP PHONE', $see( '/shared-json/', [ ...$early, ...$phone, 'Accept: application/json' ] )[1], 'Early cache: a request that is never stored knows the phone again' );
// 關掉之後恢復各存一份。
http_get( $address, '/__sync-early/', [ 'X-Fixture-Mode: early' ] );
@touch( $earlyDir . '/.epoch', time() - 2 );
expect_same( [ [ 'MISS', 'PPPP PHONE' ], [ 'MISS', 'DDDD DESKTOP' ], [ 'HIT', 'PPPP PHONE' ] ], [ $see( '/split-early/', [ 'X-Fixture-Mode: early', ...$phone ] ),
    $see( '/split-early/', [ 'X-Fixture-Mode: early', ...$desktop ] ), $see( '/split-early/', [ 'X-Fixture-Mode: early', ...$phone ] ) ], 'Early cache: separate copies when the option is off' );

// ===== F9：留言者 cookie 縮短為 3 分鐘 =====
$cookie = static function ( array $headers ) use ( $address ): int {
    [ $body ] = http_get( $address, '/__comment-cookie/', $headers );
    return (int) ( json_decode( $body, true )['lifetime'] ?? -1 );
};
expect_same( 180, $cookie( [ 'X-Fixture-Mode: local' ] ), 'Local cache shortens comment cookie lifetime to 180 seconds' );
expect_same( 180, $cookie( [ 'X-Fixture-Mode: early' ] ), 'Early cache shortens comment cookie lifetime to 180 seconds' );
expect_same( 300, $cookie( [ 'X-Fixture-Mode: local', 'X-Fixture-Comment-Ttl: 300' ] ), 'ys_cache_comment_cookie_lifetime filter overrides 180 seconds' );
expect_same( 30000000, $cookie( [ 'X-Fixture-Mode: disabled' ] ), 'Disabled cache leaves comment cookie lifetime unchanged' );
expect_same( 30000000, $cookie( [ 'X-Fixture-Mode: nginx' ] ), 'Delegated Nginx mode leaves comment cookie lifetime unchanged' );
expect_same( 30000000, $cookie( [ 'X-Fixture-Mode: litespeed' ] ), 'LiteSpeed mode leaves comment cookie lifetime unchanged' );
expect_same( 30000000, $cookie( [ 'X-Fixture-Mode: enhance' ] ), 'Delegated YS CLOUD mode leaves comment cookie lifetime unchanged' );
expect_same( 30000000, $cookie( [ 'X-Fixture-Mode: local', 'X-Fixture-Blocking: 1' ] ), 'Yielding to another cache plugin leaves comment cookie lifetime unchanged' );

// ===== Blocksy 問網站有沒有頁面快取：有的話才在瀏覽器裡更新依訪客而不同的部分 =====
foreach ( [ 'local' => true, 'early' => true, 'nginx' => true, 'enhance' => true, 'litespeed' => true, 'disabled' => false ] as $mode => $cached ) {
    [ $body ] = http_get( $address, '/__blocksy/', [ 'X-Fixture-Mode: ' . $mode ] );
    expect_same( [ $cached, true ], json_decode( $body, true )['cached'] ?? null, 'Tell Blocksy about page caching: ' . $mode );
}

echo "Never-cache, device copies, and comment cookie checks passed.\n";
