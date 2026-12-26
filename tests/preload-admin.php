<?php
/**
 * 手動預載（立即預載按鈕與 admin-post.php 處理器）、預載狀態自動更新（wp_ajax_ys_cache_preload_status 與前端 15 秒可見頁輪詢）、
 * 以及預載新欄位（pace 平均回應時間、seen 從訪客學到的網址數）顯示驗證。
 */

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

use YangSheep\Cache\Admin\YSCacheAdmin;
use YangSheep\Cache\YSCacheEarly;
use YangSheep\Cache\YSCachePreload;

// ===== 主測試程序 =====
$root = sys_get_temp_dir() . '/ys-preload-admin-' . bin2hex( random_bytes( 6 ) );
mkdir( $root . '/public/wp-content', 0700, true );
mkdir( $root . '/storage', 0700, true );

function delete_tree( string $dir ): void {
    if ( ! is_dir( $dir ) ) { return; }
    foreach ( scandir( $dir ) ?: [] as $item ) {
        if ( $item === '.' || $item === '..' ) { continue; }
        $path = $dir . '/' . $item;
        is_dir( $path ) ? delete_tree( $path ) : @unlink( $path );
    }
    @rmdir( $dir );
}
register_shutdown_function( static fn () => delete_tree( $root ) );

define( 'ABSPATH', $root . '/public/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'YS_CACHE_DIR', dirname( __DIR__ ) . '/' );
define( 'YS_CACHE_FILE', YS_CACHE_DIR . 'ys-cache.php' );
define( 'YS_CACHE_VERSION', 'test' );
define( 'YS_CACHE_STORAGE_ROOT', $root . '/storage' );
define( 'WP_CACHE', true );
$_SERVER['DOCUMENT_ROOT'] = ABSPATH;
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_HOST'] = 'store.example.test';

set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
    if ( ! ( error_reporting() & $severity ) ) { return false; }
    throw new ErrorException( $message, 0, $severity, $file, $line );
} );

final class PreloadAdminJson extends RuntimeException {
    public function __construct( public bool $ok, public array $data, public int $status ) {}
}
final class PreloadAdminDie extends RuntimeException {
    public function __construct( string $message, public int $status ) { parent::__construct( $message ); }
}
final class PreloadAdminRedirect extends RuntimeException {
    public function __construct( public string $location ) { parent::__construct( $location ); }
}

$GLOBALS['fixture_actions'] = [];
$GLOBALS['fixture_filters'] = [];
$GLOBALS['fixture_can_manage'] = true;
$GLOBALS['fixture_ajax_nonce_ok'] = true;
$GLOBALS['fixture_settings'] = [ 'enabled' => true, 'early' => true, 'preload' => true, 'ttl_seconds' => 3600 ];
$GLOBALS['fixture_lateness'] = [ 'late' => false, 'hooks' => [], 'cron_disabled' => false, 'last' => 0 ];

function __( $t, $d = '' ) { return $t; }
function _x( $t, $c, $d = '' ) { return $t; }
function _n( $s, $p, $n, $d = '' ) { return (int) $n === 1 ? $s : $p; }
function esc_html__( $t, $d = '' ) { return $t; }
function esc_html_e( $t, $d = '' ) { echo htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }
function number_format_i18n( $num, $dec = 0 ) { return number_format( (float) $num, (int) $dec ); }
function wp_date( $fmt, $ts = null ) { return gmdate( $fmt, (int) ( $ts ?? time() ) ); }
function size_format( $bytes, $dec = 0 ) { return round( (float) $bytes / 1024, (int) $dec ) . ' KB'; }
function human_time_diff( $from, $to = 0 ) { return max( 1, (int) round( ( ( $to ?: time() ) - $from ) / 60 ) ) . ' mins'; }
function site_url( $path = '' ) { return 'https://store.example.test/' . ltrim( $path, '/' ); }
function home_url( $path = '/' ) { return 'https://store.example.test' . $path; }
function admin_url( $path = '' ) { return 'https://store.example.test/wp-admin/' . ltrim( $path, '/' ); }
function plugin_basename( $file ) { return 'ys-cache/ys-cache.php'; }
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['fixture_actions'][ $hook ][] = [ $cb, $prio ]; }
function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['fixture_filters'][ $hook ][] = [ $cb, $prio ]; }
function apply_filters( $hook, $val, ...$args ) { return $val; }
function do_action( $hook, ...$args ) {}
function current_user_can( $cap ) { return $cap === 'manage_options' && ! empty( $GLOBALS['fixture_can_manage'] ); }
function check_ajax_referer( $action, $field, $stop = true ) { return $action === 'ys_cache_admin' && ! empty( $GLOBALS['fixture_ajax_nonce_ok'] ); }
function check_admin_referer( $action ) {
    if ( ( $_REQUEST['_wpnonce'] ?? '' ) !== 'nonce:' . $action ) {
        throw new PreloadAdminDie( 'bad nonce', 403 );
    }
    return 1;
}
function add_query_arg( $k, $v, $url ) { return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v ); }
function wp_safe_redirect( $location ) { throw new PreloadAdminRedirect( $location ); }
function wp_die( $msg, $title = '', $args = [] ) { throw new PreloadAdminDie( (string) $msg, (int) ( $args['response'] ?? 500 ) ); }
function wp_send_json_success( $data ) { throw new PreloadAdminJson( true, (array) $data, 200 ); }
function wp_send_json_error( $data, $status = 400 ) { throw new PreloadAdminJson( false, (array) $data, (int) $status ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_normalize_path( $p ) { return str_replace( '\\', '/', $p ); }
function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
function wp_strip_all_tags( $v ) { return strip_tags( (string) $v ); }
function wp_check_invalid_utf8( $v ) { return (string) $v; }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
function wp_salt( $s = 'auth' ) { return 'preload-admin-salt'; }
function wp_get_list_item_separator() { return ', '; }
function is_multisite() { return false; }
function is_ssl() { return true; }
function get_current_blog_id() { return 1; }
function get_option( $name, $default = false ) {
    if ( $name === 'home' ) { return 'https://store.example.test'; }
    if ( $name === 'active_plugins' ) { return []; }
    return $default;
}
function get_site_option( $name, $default = false ) { return $default; }
function update_option( $name, $val, $auto = null ) { return true; }
function delete_option( $name ) { return true; }
function wp_load_alloptions() { return [ 'active_plugins' => serialize( [] ) ]; }
function wp_cache_get( ...$args ) { return false; }
function wp_cache_delete( ...$args ) { return true; }
function maybe_unserialize( $v ) { return is_string( $v ) ? @unserialize( $v ) : $v; }
function wp_next_scheduled( $hook ) { return false; }
function _get_cron_array() { return []; }

$wpdb = new class {
    public string $prefix = 'wp_';
    public string $options = 'wp_options';
    public function suppress_errors( $quiet = true ) { return false; }
    public function prepare( $query, ...$values ) { return $query; }
    public function query( $query ) { return 0; }
    public function get_var( $query ) {
        if ( str_contains( (string) $query, "setting_name = 'settings'" ) ) {
            return json_encode( $GLOBALS['fixture_settings'] );
        }
        return null;
    }
    public function replace( $table, $row ) { return 1; }
};

spl_autoload_register( static function ( string $class ): void {
    $prefix = 'YangSheep\\Cache\\';
    $file = YS_CACHE_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
    if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) {
        require_once $file;
    }
} );

function expect_same( $expected, $actual, string $label ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $label . "\nexpected: " . var_export( $expected, true ) . "\nactual:   " . var_export( $actual, true ) );
    }
}

// 一、掛鉤註冊：只給登入者（無 wp_ajax_nopriv_）、註冊 admin-post 與 removable_query_args。
YSCacheAdmin::register();
expect_same( true, isset( $GLOBALS['fixture_actions']['wp_ajax_ys_cache_preload_status'] ), 'Register logged-in AJAX preload status hook' );
expect_same( false, isset( $GLOBALS['fixture_actions']['wp_ajax_nopriv_ys_cache_preload_status'] ), 'Never register unauthenticated nopriv hook' );
expect_same( true, isset( $GLOBALS['fixture_actions']['admin_post_ys_cache_preload_now'] ), 'Register admin-post handler for Preload now' );
$removable = [];
foreach ( $GLOBALS['fixture_filters']['removable_query_args'] ?? [] as [ $cb ] ) {
    $removable = $cb( $removable );
}
expect_same( true, in_array( YSCacheAdmin::PRELOAD_RESULT, $removable, true ), 'Preload notice query arg is removable' );

// 二、共用狀態區塊 HTML：pace、seen、「立即預載」按鈕顯示條件與 data-preload-active。
$baseStatus = [
    'pending' => 0, 'last_run' => 1766200000, 'last_rendered' => 4, 'last_error' => '', 'last_failure' => null,
    'full' => false, 'last_full' => null, 'total' => 10, 'skipped' => 0, 'notes' => [], 'coverage' => null,
    'query' => null, 'sitemap' => null, 'pace' => null, 'seen' => 0, 'unstored' => 0,
];
$baseSettings = [ 'preload' => true ];
$earlyStats = [ 'entries' => 12, 'bytes' => 20480 ];

expect_same( '', YSCacheAdmin::preloadStatusHtml( [ 'preload' => false ], null, null, null, false ), 'Empty HTML when neither preload status nor early stats exist' );

// pace = null、seen = 0：不印這兩行；預載開且提前快取運作中顯示「立即預載」按鈕；佇列空且無 full 時 active=0。
$htmlIdle = YSCacheAdmin::preloadStatusHtml( $baseSettings, $baseStatus, $earlyStats, null, true );
expect_same( false, str_contains( $htmlIdle, 'data-preload-pace' ), 'Omit pace line when pace is null' );
expect_same( false, str_contains( $htmlIdle, 'data-preload-seen' ), 'Omit seen line when seen is 0' );
expect_same( true, str_contains( $htmlIdle, 'data-preload-active="0"' ), 'Idle queue marks data-preload-active=0' );
expect_same( true, str_contains( $htmlIdle, 'data-preload-now' ) && str_contains( $htmlIdle, 'form="ys-cache-preload-now"' ), 'Show Preload now button when preload and early cache are active' );

// 預載關閉或提前快取未作用時，不顯示「立即預載」按鈕。
$htmlPreloadOff = YSCacheAdmin::preloadStatusHtml( [ 'preload' => false ], null, $earlyStats, null, true );
expect_same( false, str_contains( $htmlPreloadOff, 'data-preload-now' ), 'Hide Preload now button when preload is disabled' );
$htmlEarlyOff = YSCacheAdmin::preloadStatusHtml( $baseSettings, $baseStatus, null, null, false );
expect_same( false, str_contains( $htmlEarlyOff, 'data-preload-now' ), 'Hide Preload now button when early cache is inactive' );
// PixelYourSite 讓預載暫停：排進去的整批預載也不會開始，不顯示按鈕。
$htmlPaused = YSCacheAdmin::preloadStatusHtml( $baseSettings, array_replace( $baseStatus, [ 'last_failure' => [ 'reason' => 'pixelyoursite' ] ] ), $earlyStats, null, true );
expect_same( false, str_contains( $htmlPaused, 'data-preload-now' ), 'Hide Preload now button while preload is paused for PixelYourSite' );

// pace <= 2：只印平均回應時間（一位小數），不印變慢提示。
$htmlFast = YSCacheAdmin::preloadStatusHtml( $baseSettings, array_replace( $baseStatus, [ 'pace' => 1.24 ] ), $earlyStats, null, true );
expect_same( true, str_contains( $htmlFast, 'Average preload response time: 1.2 seconds.' ), 'Format pace to one decimal place' );
expect_same( false, str_contains( $htmlFast, 'Preload is running slower because pages respond slowly.' ), 'Do not show slow warning at 1.2s' );

$htmlBoundary = YSCacheAdmin::preloadStatusHtml( $baseSettings, array_replace( $baseStatus, [ 'pace' => 2.0 ] ), $earlyStats, null, true );
expect_same( true, str_contains( $htmlBoundary, 'Average preload response time: 2.0 seconds.' ), 'Format boundary pace 2.0s' );
expect_same( false, str_contains( $htmlBoundary, 'Preload is running slower because pages respond slowly.' ), 'Do not show slow warning at exactly 2.0s' );

// pace > 2：加上放慢提示。
$htmlSlow = YSCacheAdmin::preloadStatusHtml( $baseSettings, array_replace( $baseStatus, [ 'pace' => 3.46 ] ), $earlyStats, null, true );
expect_same( true, str_contains( $htmlSlow, 'Average preload response time: 3.5 seconds. Preload is running slower because pages respond slowly.' ), 'Show slow warning when pace > 2s' );

// seen = 1（單數）與 seen = 1234（複數含千分位）。
$htmlSeenOne = YSCacheAdmin::preloadStatusHtml( $baseSettings, array_replace( $baseStatus, [ 'seen' => 1 ] ), $earlyStats, null, true );
expect_same( true, str_contains( $htmlSeenOne, '1 address learned from visitors is preloaded after the listed pages.' ), 'Use singular wording when seen is 1' );
$htmlSeenMany = YSCacheAdmin::preloadStatusHtml( $baseSettings, array_replace( $baseStatus, [ 'seen' => 1234 ] ), $earlyStats, null, true );
expect_same( true, str_contains( $htmlSeenMany, '1,234 addresses learned from visitors are preloaded after the listed pages.' ), 'Use plural wording and formatted number when seen > 1' );

// active 旗標：pending > 0 或 full = true（未暫停）為 true；PixelYourSite 暫停時為 false。
expect_same( true, YSCacheAdmin::preloadStatusActive( array_replace( $baseStatus, [ 'pending' => 3 ] ) ), 'Pending items keep polling active' );
expect_same( true, YSCacheAdmin::preloadStatusActive( array_replace( $baseStatus, [ 'pending' => 0, 'full' => true ] ) ), 'Pending full preload keeps polling active' );
expect_same( false, YSCacheAdmin::preloadStatusActive( $baseStatus ), 'Empty queue with no full preload stops polling' );
expect_same( false, YSCacheAdmin::preloadStatusActive( array_replace( $baseStatus, [ 'full' => true, 'last_failure' => [ 'reason' => 'pixelyoursite' ] ] ) ), 'PixelYourSite pause stops polling' );
expect_same( false, YSCacheAdmin::preloadStatusActive( null ), 'Null status stops polling' );
expect_same( false, YSCacheAdmin::preloadStatusActive( array_replace( $baseStatus, [ 'pending' => 3 ] ), false ), 'No polling while the early cache is not running' );
expect_same( true, str_contains( YSCacheAdmin::preloadStatusHtml( $baseSettings, array_replace( $baseStatus, [ 'pending' => 3 ] ), null, null, false ), 'data-preload-active="0"' ),
    'The status box marks polling off while the early cache is not running' );

// 整批預載打開了公開頁面，卻一頁也沒存進去（例如每一頁都印著只屬於單一訪客的內容）：整個網站等於沒有快取，另外顯示提醒。
// 要有頁面打開了（HTTP 200）卻存不進去才算（unstored）：每個網址都轉址（WooCommerce 依訪客所在地加上 ?v=）、伺服器打不開自己的網頁
// （401、403、連不上）時，訪客的頁面照樣存得進去。
$coverage = static fn ( int $paths, int $desktop, int $phone, int $unstored = 12 ): array => array_replace( $baseStatus, [ 'unstored' => $unstored,
    'coverage' => [ 'at' => 1_800_000_000, 'paths' => $paths, 'desktop' => $desktop, 'phone' => $phone, 'skipped' => $paths - $desktop ] ] );
foreach ( [ 'nothing' => [ 12, 0, 0, 12, true ], 'one page opened, the others redirect' => [ 12, 0, 0, 1, true ], 'no page opened' => [ 12, 0, 0, 0, false ],
    'desktop only' => [ 12, 1, 0, 11, false ], 'phone only' => [ 12, 0, 1, 12, false ], 'all' => [ 12, 12, 12, 0, false ], 'no address' => [ 0, 0, 0, 3, false ] ] as $case => [ $paths, $desktop, $phone, $unstored, $expected ] ) {
    $status = $coverage( $paths, $desktop, $phone, $unstored );
    expect_same( [ $expected, $expected ], [ YSCachePreload::nothingStored( $status ),
        str_contains( YSCacheAdmin::preloadStatusHtml( $baseSettings, $status, $earlyStats, null, true ), 'data-preload-nothing-stored' ) ], 'Warn when no page could be stored: ' . $case );
}
expect_same( [ false, false ], [ YSCachePreload::nothingStored( $baseStatus ), YSCachePreload::nothingStored( [] ) ], 'No full preload has finished yet' );
expect_same( false, str_contains( YSCacheAdmin::preloadStatusHtml( $baseSettings, array_replace( $coverage( 12, 0, 0 ), [ 'last_failure' => [ 'reason' => 'pixelyoursite' ] ] ), $earlyStats, null, true ), 'data-preload-nothing-stored' ),
    'A paused preload keeps an old result: only the pause is explained' );

// 三、wp_ajax_ys_cache_preload_status：權限、nonce、且回傳與 preloadStatusHtml() 完全相同的 HTML。
$callAjaxStatus = static function (): PreloadAdminJson {
    try {
        YSCacheAdmin::preloadStatus();
    } catch ( PreloadAdminJson $response ) {
        return $response;
    }
    throw new RuntimeException( 'Expected JSON response from preloadStatus()' );
};

$_SERVER['REQUEST_METHOD'] = 'GET';
expect_same( [ false, 403 ], [ $callAjaxStatus()->ok, $callAjaxStatus()->status ], 'Reject GET on preload status AJAX endpoint' );
$_SERVER['REQUEST_METHOD'] = 'POST';
$GLOBALS['fixture_can_manage'] = false;
expect_same( [ false, 403 ], [ $callAjaxStatus()->ok, $callAjaxStatus()->status ], 'Reject non-manager on preload status AJAX endpoint' );
$GLOBALS['fixture_can_manage'] = true;
$GLOBALS['fixture_ajax_nonce_ok'] = false;
expect_same( [ false, 403 ], [ $callAjaxStatus()->ok, $callAjaxStatus()->status ], 'Reject bad nonce on preload status AJAX endpoint' );
$GLOBALS['fixture_ajax_nonce_ok'] = true;

// 建立真實的提前快取與 preload.json 狀態，驗證 AJAX 回傳的 HTML 與直接呼叫共用函式逐字元一致。
expect_same( true, YSCacheEarly::sync( \YangSheep\Cache\YSCache::settings( true ) ), 'Sync early drop-in for AJAX test' );
$earlyDir = YSCacheEarly::directory();
YSCachePreload::writeQueue( $earlyDir, [ '/news/', '/shop/' ], false );
$ajaxResp = $callAjaxStatus();
$expectedHtml = YSCacheAdmin::preloadStatusHtml(
    \YangSheep\Cache\YSCache::settings(),
    YSCachePreload::status(),
    \YangSheep\Cache\YSCacheEarlyStore::stats( $earlyDir ),
    \YangSheep\Cache\YSCacheCatchUp::lateness(),
    YSCacheEarly::active( \YangSheep\Cache\YSCache::settings() )
);
expect_same( [ true, 200, true, $expectedHtml ], [ $ajaxResp->ok, $ajaxResp->status, $ajaxResp->data['active'] ?? null, $ajaxResp->data['html'] ?? null ],
    'AJAX preload status returns identical markup and active=true when queue has items' );

// 四、admin-post.php「立即預載」權限、nonce、停用時不排入，以及子程序實測 shutdown 寫入 preload.json full=true。
$callPreloadNow = static function () {
    try {
        YSCacheAdmin::handlePreloadNow();
    } catch ( PreloadAdminDie|PreloadAdminRedirect $signal ) {
        return $signal;
    }
    throw new RuntimeException( 'Expected redirect or die from handlePreloadNow()' );
};

$_SERVER['REQUEST_METHOD'] = 'GET';
$_REQUEST['_wpnonce'] = 'nonce:ys_cache_preload_now';
$sig = $callPreloadNow();
expect_same( [ true, 403 ], [ $sig instanceof PreloadAdminDie, $sig instanceof PreloadAdminDie ? $sig->status : 0 ], 'Reject GET on handlePreloadNow' );

$_SERVER['REQUEST_METHOD'] = 'POST';
$GLOBALS['fixture_can_manage'] = false;
$sig = $callPreloadNow();
expect_same( [ true, 403 ], [ $sig instanceof PreloadAdminDie, $sig instanceof PreloadAdminDie ? $sig->status : 0 ], 'Reject non-manager on handlePreloadNow' );

$GLOBALS['fixture_can_manage'] = true;
$_REQUEST['_wpnonce'] = 'forged';
$sig = $callPreloadNow();
expect_same( [ true, 403 ], [ $sig instanceof PreloadAdminDie, $sig instanceof PreloadAdminDie ? $sig->status : 0 ], 'Reject forged nonce on handlePreloadNow' );

// 預載關閉時不排入，導回設定頁顯示 unavailable。
$_REQUEST['_wpnonce'] = 'nonce:ys_cache_preload_now';
$GLOBALS['fixture_settings'] = [ 'enabled' => true, 'early' => true, 'preload' => false, 'ttl_seconds' => 3600 ];
\YangSheep\Cache\YSCache::settings( true );
$sig = $callPreloadNow();
expect_same( true, $sig instanceof PreloadAdminRedirect && str_contains( $sig->location, 'ys-cache-preload=unavailable' ), 'Redirect with unavailable when preload is off' );
expect_same( false, YSCachePreload::readState( $earlyDir )['full'], 'Queue file is not marked full when preload is off' );

// 通知訊息渲染測試。
ob_start();
$_GET = [ YSCacheAdmin::PRELOAD_RESULT => 'queued' ];
YSCacheAdmin::preloadNotice();
$queuedNotice = (string) ob_get_clean();
expect_same( true, str_contains( $queuedNotice, 'notice-success' ) && str_contains( $queuedNotice, 'queued' ), 'Queued notice renders success banner' );

ob_start();
$_GET = [ YSCacheAdmin::PRELOAD_RESULT => 'unavailable' ];
YSCacheAdmin::preloadNotice();
$unavailNotice = (string) ob_get_clean();
expect_same( true, str_contains( $unavailNotice, 'notice-warning' ), 'Unavailable notice renders warning banner' );

// 子程序實測：handlePreloadNow() 呼叫 YSCachePreload::enqueueAll() 並在 PHP shutdown 時真的把 full=true 寫入 preload.json，且不呼叫 run() 或送出 HTTP 請求。
$childRoot = $root . '/child';
mkdir( $childRoot . '/public/wp-content', 0700, true );
mkdir( $childRoot . '/storage', 0700, true );
$childScript = <<<'PHP'
<?php
$root = $argv[1];
$pluginDir = $argv[2];
define( 'ABSPATH', $root . '/public/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'YS_CACHE_DIR', $pluginDir );
define( 'YS_CACHE_FILE', YS_CACHE_DIR . 'ys-cache.php' );
define( 'YS_CACHE_VERSION', 'test' );
define( 'YS_CACHE_STORAGE_ROOT', $root . '/storage' );
define( 'WP_CACHE', true );
$_SERVER['DOCUMENT_ROOT'] = ABSPATH;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_HOST'] = 'store.example.test';
$_REQUEST['_wpnonce'] = 'nonce:ys_cache_preload_now';
$_POST['_wpnonce'] = 'nonce:ys_cache_preload_now';

function __( $t, $d = '' ) { return $t; }
function esc_html__( $t, $d = '' ) { return $t; }
function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function current_user_can( $cap ) { return $cap === 'manage_options'; }
function check_admin_referer( $action ) {
    if ( ( $_REQUEST['_wpnonce'] ?? '' ) !== 'nonce:' . $action ) {
        fwrite( STDERR, "BAD_NONCE\n" );
        exit( 2 );
    }
    return 1;
}
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_normalize_path( $p ) { return str_replace( '\\', '/', $p ); }
function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
function wp_strip_all_tags( $v ) { return strip_tags( (string) $v ); }
function wp_check_invalid_utf8( $v ) { return (string) $v; }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
function wp_salt( $s = 'auth' ) { return 'preload-admin-child-salt'; }
function is_multisite() { return false; }
function is_ssl() { return true; }
function get_current_blog_id() { return 1; }
function home_url( $path = '/' ) { return 'https://store.example.test' . $path; }
function admin_url( $path = '' ) { return 'https://store.example.test/wp-admin/' . ltrim( $path, '/' ); }
function add_query_arg( $k, $v, $url ) { return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v ); }
function get_option( $name, $default = false ) {
    if ( $name === 'home' ) { return 'https://store.example.test'; }
    if ( $name === 'active_plugins' ) { return []; }
    return $default;
}
function get_site_option( $name, $default = false ) { return $default; }
function update_option( $name, $val, $auto = null ) { return true; }
function delete_option( $name ) { return true; }
function wp_load_alloptions() { return [ 'active_plugins' => serialize( [] ) ]; }
function wp_cache_get( ...$args ) { return false; }
function wp_cache_delete( ...$args ) { return true; }
function maybe_unserialize( $v ) { return is_string( $v ) ? @unserialize( $v ) : $v; }
function apply_filters( $h, $v, ...$a ) { return $v; }
function do_action( $h, ...$a ) {}
function wp_remote_get( ...$args ) {
    file_put_contents( $GLOBALS['argv'][1] . '/http-called.txt', '1' );
    return [];
}
function wp_remote_post( ...$args ) {
    file_put_contents( $GLOBALS['argv'][1] . '/http-called.txt', '1' );
    return [];
}
function wp_safe_redirect( $location ) {
    file_put_contents( $GLOBALS['argv'][1] . '/redirect.txt', $location );
    return true;
}
function wp_die( $msg, $title = '', $args = [] ) {
    file_put_contents( $GLOBALS['argv'][1] . '/die.txt', (int) ( $args['response'] ?? 500 ) . ':' . $msg );
    exit( 3 );
}

$wpdb = new class {
    public string $prefix = 'wp_';
    public string $options = 'wp_options';
    public function suppress_errors( $quiet = true ) { return false; }
    public function prepare( $query, ...$values ) { return $query; }
    public function query( $query ) { return 0; }
    public function get_var( $query ) {
        if ( str_contains( (string) $query, "setting_name = 'settings'" ) ) {
            return json_encode( [ 'enabled' => true, 'early' => true, 'preload' => true, 'ttl_seconds' => 3600 ] );
        }
        return null;
    }
    public function replace( $table, $row ) { return 1; }
};

spl_autoload_register( static function ( string $class ): void {
    $prefix = 'YangSheep\\Cache\\';
    $file = YS_CACHE_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
    if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) {
        require_once $file;
    }
} );

if ( ! \YangSheep\Cache\YSCacheEarly::sync( \YangSheep\Cache\YSCache::settings() ) ) {
    fwrite( STDERR, "SYNC_FAILED\n" );
    exit( 4 );
}
file_put_contents( $root . '/early-dir.txt', \YangSheep\Cache\YSCacheEarly::directory() );
// handlePreloadNow() 會呼叫 enqueueAll() 然後 wp_safe_redirect() + exit，exit 仍會執行 shutdown 的 YSCachePreload::persist()。
\YangSheep\Cache\Admin\YSCacheAdmin::handlePreloadNow();
PHP;
$childFile = $childRoot . '/run-child.php';
file_put_contents( $childFile, $childScript );
$proc = proc_open( [ PHP_BINARY, $childFile, $childRoot, YS_CACHE_DIR ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, dirname( __DIR__ ) );
$stdout = stream_get_contents( $pipes[1] );
$stderr = stream_get_contents( $pipes[2] );
foreach ( $pipes as $pipe ) { fclose( $pipe ); }
$code = proc_close( $proc );
expect_same( 0, $code, 'Child handlePreloadNow exited cleanly: ' . $stderr . $stdout );
$redirectTo = is_file( $childRoot . '/redirect.txt' ) ? trim( (string) file_get_contents( $childRoot . '/redirect.txt' ) ) : '';
expect_same( 'https://store.example.test/wp-admin/admin.php?page=ys-cache&ys-cache-preload=queued', $redirectTo, 'handlePreloadNow redirects back to settings page with queued flag' );
expect_same( false, file_exists( $childRoot . '/http-called.txt' ), 'handlePreloadNow never triggers HTTP requests or run() directly' );
$childEarlyDir = trim( (string) file_get_contents( $childRoot . '/early-dir.txt' ) );
$queueFile = $childEarlyDir . '/preload.json';
expect_same( true, is_file( $queueFile ), 'Shutdown persist wrote preload.json to disk' );
$persisted = json_decode( (string) file_get_contents( $queueFile ), true );
expect_same( true, is_array( $persisted ) && ! empty( $persisted['full'] ), 'preload.json on disk is marked full=true after shutdown' );
expect_same( 0, (int) ( $persisted['last_run'] ?? 0 ), 'Preload run() was not executed during handlePreloadNow' );

// 五、前端 JS 輪詢行為驗證（Node.js 執行真實的 assets/js/ys-cache-admin.js）：間隔 >= 15 秒、不可見時不送出、清空後停止、帶 nonce 走 admin-ajax。
$node = getenv( 'NODE_BINARY' ) ?: 'node';
$jsHarness = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const assert = require('assert');

const code = fs.readFileSync(process.argv[2], 'utf8');

function runScenario({ initialActive, responses, visibilityPlan }) {
    let now = 1000000;
    let nextTimerId = 1;
    const timers = new Map();
    const fetches = [];
    const docListeners = new Map();
    let visibility = visibilityPlan[0] || 'visible';

    const makeEl = (tag, attrs = {}) => ({
        tagName: tag.toUpperCase(),
        dataset: { ...attrs },
        style: {},
        hidden: false,
        disabled: false,
        value: '',
        checked: false,
        type: 'text',
        options: [],
        selectedOptions: [],
        validity: { valid: true },
        classList: { toggle() {}, add() {}, remove() {} },
        attributes: {},
        replacedWith: null,
        removed: false,
        setAttribute(k, v) { this.attributes[k] = String(v); },
        hasAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attributes, k); },
        setCustomValidity() {},
        reportValidity() { return true; },
        getClientRects() { return [1]; },
        addEventListener() {},
        querySelector() { return null; },
        querySelectorAll() { return []; },
        closest() { return null; },
        replaceChildren() {},
        append() {},
        remove() { this.removed = true; statusBox = null; },
        replaceWith(next) { statusBox = next; },
    });

    const lifetime = makeEl('input', { maxSeconds: '43200', invalid: 'bad' });
    lifetime.value = '3600';
    lifetime.valueAsNumber = 3600;
    const lifetimeUnit = makeEl('select');
    lifetimeUnit.options = [{ value: 's', dataset: { seconds: '1' } }];
    lifetimeUnit.value = 's';
    const makeCheckbox = () => { const el = makeEl('input'); el.type = 'checkbox'; return el; };
    const formElements = {
        ttl_value: lifetime, ttl_unit: lifetimeUnit,
        enhance_enabled: makeCheckbox(), enhance_delegate_html: makeCheckbox(), enhance_rules_verified: makeCheckbox(),
        enhance_url: makeEl('input'), enhance_domain_id: makeEl('input'), enhance_org_id: makeEl('input'),
        enhance_token: makeEl('input'), enhance_clear_token: makeCheckbox(),
        nginx_enabled: makeCheckbox(), nginx_rules_verified: makeCheckbox(),
        litespeed_enabled: makeCheckbox(), litespeed_rules_verified: makeCheckbox(),
        namedItem(name) { return this[name] || makeEl('input'); },
    };
    const form = makeEl('form');
    form.elements = formElements;
    form.querySelector = () => makeEl('div');

    const admin = makeEl('div', {
        nonce: 'test-nonce-123', error: 'err', hasEnhance: '0', enhanceEnabled: '0',
        nginxSupportsAll: '0', nginxEnabled: '0', litespeedAvailable: '0', litespeedEnabled: '0',
        localEnabled: '1', cdnPurgeReady: '0', maxLayers: '5',
    });
    admin.querySelector = () => makeEl('div');
    const list = makeEl('div');
    let statusBox = initialActive === null ? null : makeEl('div', { preloadActive: initialActive ? '1' : '0' });

    let respIndex = 0;
    const sandbox = {
        Date: { now: () => now },
        TextEncoder,
        URLSearchParams,
        ajaxurl: '/wp-admin/admin-ajax.php',
        window: { location: { hash: '' }, history: { state: null, replaceState() {} }, confirm: () => true },
        setTimeout(fn, delay) {
            const id = nextTimerId++;
            timers.set(id, { fn, runAt: now + Math.max(0, Number(delay) || 0), delay: Number(delay) || 0 });
            return id;
        },
        clearTimeout(id) { timers.delete(id); },
        async fetch(url, opts) {
            const params = Object.fromEntries(opts.body.entries());
            fetches.push({ at: now, url, method: opts.method, params });
            const next = responses[Math.min(respIndex++, responses.length - 1)];
            return { ok: true, async json() { return { success: true, data: next }; } };
        },
        document: {
            get visibilityState() { return visibility; },
            getElementById(id) {
                if (id === 'ys-cache-admin') return admin;
                if (id === 'ys-cache-settings') return form;
                if (id === 'ys-cache-cdn-list') return list;
                if (id === 'ys-cache-cdn-template') return makeEl('template');
                if (id === 'ys-cache-preload-status') return statusBox;
                return null;
            },
            createElement(tag) {
                if (tag === 'template') {
                    return {
                        _html: '',
                        set innerHTML(v) { this._html = v; },
                        get content() {
                            const m = this._html.match(/data-preload-active="([01])"/);
                            return { firstElementChild: makeEl('div', { preloadActive: m ? m[1] : '0', html: this._html }) };
                        },
                    };
                }
                return makeEl(tag);
            },
            addEventListener(name, fn) {
                if (!docListeners.has(name)) docListeners.set(name, []);
                docListeners.get(name).push(fn);
            },
        },
    };
    vm.runInNewContext(code, sandbox);

    const tick = async (ms) => {
        now += ms;
        const due = Array.from(timers.entries()).filter(([, t]) => t.runAt <= now).sort((a, b) => a[1].runAt - b[1].runAt);
        for (const [id, t] of due) {
            timers.delete(id);
            await t.fn();
            await new Promise((r) => setImmediate(r));
        }
    };
    const setVisible = async (state) => {
        visibility = state;
        for (const fn of docListeners.get('visibilitychange') || []) {
            await fn();
            await new Promise((r) => setImmediate(r));
        }
    };
    return { tick, setVisible, fetches, timers, getStatusBox: () => statusBox };
}

(async () => {
    // 1. 佇列空（data-preload-active=0）時完全不啟動輪詢。
    const idle = runScenario({ initialActive: false, responses: [], visibilityPlan: ['visible'] });
    await idle.tick(60000);
    assert.strictEqual(idle.fetches.length, 0, 'Do not poll when initial queue is idle');

    // 2. 進行中（data-preload-active=1）：14.9 秒內不送出，15 秒送出且帶 nonce；不可見時暫停；回傳 active=false 後停止。
    const live = runScenario({
        initialActive: true,
        responses: [
            { active: true, html: '<div id="ys-cache-preload-status" data-preload-status data-preload-active="1"><p>2 pending</p></div>' },
            { active: false, html: '<div id="ys-cache-preload-status" data-preload-status data-preload-active="0"><p>0 pending</p></div>' },
        ],
        visibilityPlan: ['visible'],
    });
    await live.tick(14900);
    assert.strictEqual(live.fetches.length, 0, 'Never poll more frequently than 15 seconds');
    await live.tick(100);
    assert.strictEqual(live.fetches.length, 1, 'First poll fires at 15 seconds');
    assert.strictEqual(live.fetches[0].url, '/wp-admin/admin-ajax.php');
    assert.strictEqual(live.fetches[0].method, 'POST');
    assert.strictEqual(live.fetches[0].params.action, 'ys_cache_preload_status');
    assert.strictEqual(live.fetches[0].params.nonce, 'test-nonce-123');
    assert.ok(live.getStatusBox().dataset.html.includes('2 pending'), 'Status box replaced with server HTML');

    // 切換到背景分頁：即使過了 30 秒也不送請求。
    await live.setVisible('hidden');
    await live.tick(30000);
    assert.strictEqual(live.fetches.length, 1, 'Never poll while document.visibilityState is hidden');

    // 切回可見：已超過 15 秒立即補更新一次，收到 active=false 後徹底停止。
    await live.setVisible('visible');
    assert.strictEqual(live.fetches.length, 2, 'Resume polling when tab becomes visible after >=15s');
    assert.ok(live.getStatusBox().dataset.html.includes('0 pending'), 'Updated to final idle HTML');
    await live.tick(60000);
    assert.strictEqual(live.fetches.length, 2, 'Stop polling once active is false');
    assert.strictEqual(live.timers.size, 0, 'No pending poll timers left after stopping');
    console.log('JS_OK');
})().catch((e) => { console.error(e); process.exit(1); });
JS;

$harnessFile = $root . '/poll-check.js';
file_put_contents( $harnessFile, $jsHarness );
$proc = proc_open( [ $node, $harnessFile, YS_CACHE_DIR . 'assets/js/ys-cache-admin.js' ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
$nodeOut = trim( (string) stream_get_contents( $pipes[1] ) );
$nodeErr = trim( (string) stream_get_contents( $pipes[2] ) );
foreach ( $pipes as $pipe ) { fclose( $pipe ); }
$nodeExit = proc_close( $proc );
expect_same( [ 0, 'JS_OK' ], [ $nodeExit, $nodeOut ], 'JS preload polling harness passed: ' . $nodeErr );

echo "Preload admin manual trigger, live polling, and status display checks passed.\n";
