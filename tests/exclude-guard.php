<?php
/** F11 排除規則防呆：存檔時拒絕會符合整個網站的 exclude_paths 與 preload_exclude 規則並回報行號。 */

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

use YangSheep\Cache\Admin\YSCacheAdmin;
use YangSheep\Cache\Database\YSCacheSettingsRepo;
use YangSheep\Cache\YSCache;

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'YS_CACHE_VERSION', 'test' );

set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
    if ( ! ( error_reporting() & $severity ) ) {
        return false;
    }
    throw new ErrorException( $message, 0, $severity, $file, $line );
} );

final class GuardJsonResponse extends RuntimeException {
    public function __construct( public bool $ok, public array $data, public int $status ) {}
}

function __( $text, $domain = '' ) { return $text; }
function _x( $text, $context, $domain = '' ) { return $text; }
function wp_get_list_item_separator() { return ', '; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_check_invalid_utf8( $value ) { return preg_match( '//u', (string) $value ) === 1 ? (string) $value : ''; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
function is_multisite() { return false; }
function current_user_can( $cap ) { return true; }
function check_ajax_referer( $action, $field, $stop = true ) { return true; }
function user_trailingslashit( $url ) { return ( $GLOBALS['trailing_slashes'] ?? true ) ? rtrim( (string) $url, '/\\' ) . '/' : rtrim( (string) $url, '/\\' ); }
function home_url( $path = '/' ) { return 'https://store.example.test' . $path; }
function get_option( $name, $default = false ) { return $name === 'active_plugins' ? [] : ( $name === 'home' ? 'https://store.example.test' : $default ); }
function get_site_option( $name, $default = false ) { return $default; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function do_action( $hook, ...$args ) {}
function wp_send_json_success( $data ) { throw new GuardJsonResponse( true, (array) $data, 200 ); }
function wp_send_json_error( $data, $status = 400 ) { throw new GuardJsonResponse( false, (array) $data, (int) $status ); }

$wpdb = new class {
    public string $prefix = 'wp_';
    public array $store = [];
    public function get_var( $query ) {
        return str_contains( (string) $query, "setting_name = 'settings'" ) ? ( $this->store['settings'] ?? null ) : null;
    }
    /** 找到幾列：還沒有存過設定時才會問，所以是 0（真的 wpdb 失敗時是 false）。 */
    public function query( $query ) {
        return 0;
    }
    public function replace( $table, $row ) {
        $this->store[ $row['setting_name'] ] = $row['setting_value'];
        return 1;
    }
};

foreach ( [
    'Database/YSCacheSettingsRepo', 'YSCacheAssetOptimization', 'YSCacheEarly', 'YSCacheEarlyRequest', 'YSCacheEarlyStore',
    'YSCacheEnhancePurge', 'YSCachePreload', 'YSCachePreloadRules', 'YSCacheProviders', 'YSCacheSitemaps',
    'YSCacheWpConfig', 'YSCacheUpkeep', 'YSCache', 'Admin/YSCacheAdmin',
] as $file ) {
    require dirname( __DIR__ ) . '/src/' . $file . '.php';
}

function expect_same( $expected, $actual, string $label ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $label . "\nexpected: " . var_export( $expected, true ) . "\nactual:   " . var_export( $actual, true ) );
    }
}

// 一、exclude_paths：符合 /、/ys-cache-probe/、/a/b/c/ 三個探測路徑的規則一律被攔截。
foreach ( [ '*', '/*', '/**', '*/', '*/*' ] as $dangerous ) {
    expect_same( [ 'line' => 1, 'rule' => $dangerous ], YSCache::wholeSiteRule( $dangerous, false ), 'exclude_paths rejects whole-site rule: ' . $dangerous );
}
expect_same( [ 'line' => 4, 'rule' => '/*' ], YSCache::wholeSiteRule( "/shop/*\n\n/cart/\n/*\n/members/*", false ), 'Reports exact 1-based line number including blank lines' );

// 正常局部規則與僅排除首頁照常允許。
foreach ( [ '/shop/*', '/cart/', '/', "/shop/*\n/cart/\n/members/*" ] as $safe ) {
    expect_same( null, YSCache::wholeSiteRule( $safe, false ), 'exclude_paths allows normal rule: ' . str_replace( "\n", ', ', $safe ) );
}

// 二、preload_exclude：先經過 YSCachePreloadRules 轉換後再以三個探測路徑判斷，並回報原始行號。
foreach ( [ '*', '/*', '/**', '*/', '/?(.*)', '(.*)' ] as $dangerous ) {
    expect_same( [ 'line' => 1, 'rule' => $dangerous ], YSCache::wholeSiteRule( $dangerous, true ), 'preload_exclude rejects whole-site rule: ' . $dangerous );
}
expect_same( [ 'line' => 3, 'rule' => '/?(.*)' ], YSCache::wholeSiteRule( "/author/*\n\n/?(.*)\n/cart/", true ), 'preload_exclude reports exact 1-based line number' );
foreach ( [ '/shop/*', '/cart/', '/', '/author/(.*)', '/shop/?(.+)' ] as $safe ) {
    expect_same( null, YSCache::wholeSiteRule( $safe, true ), 'preload_exclude allows normal rule: ' . $safe );
}

// 無結尾斜線站台上，WP Rocket 的 /(.*) 會轉成 /*，也應被擋下。
$GLOBALS['trailing_slashes'] = false;
expect_same( [ 'line' => 1, 'rule' => '/(.*)' ], YSCache::wholeSiteRule( '/(.*)', true ), 'Without trailing slashes, /(.*) converts to /* and is rejected' );
$GLOBALS['trailing_slashes'] = true;

// 三、YSCache::save() 與 YSCacheAdmin::save() 實際擋下存檔並回報哪一行。
expect_same( false, YSCache::save( [ 'exclude_paths' => "/shop/*\n/*" ] ), 'YSCache::save refuses whole-site exclude_paths' );
expect_same( false, YSCache::save( [ 'preload_exclude' => "/author/*\n/**" ] ), 'YSCache::save refuses whole-site preload_exclude' );
expect_same( true, YSCache::save( [ 'exclude_paths' => "/shop/*\n/cart/", 'preload_exclude' => '/author/*' ] ), 'YSCache::save allows narrow rules' );

function save_via_admin( array $overrides ): GuardJsonResponse {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST['settings'] = addslashes( (string) json_encode( array_replace( YSCacheSettingsRepo::defaults(), $overrides ) ) );
    try {
        YSCacheAdmin::save();
    } catch ( GuardJsonResponse $response ) {
        return $response;
    }
    throw new RuntimeException( 'Expected JSON response from YSCacheAdmin::save()' );
}

$badExclude = save_via_admin( [ 'exclude_paths' => "/shop/*\n/cart/\n/**" ] );
expect_same( [ false, 400 ], [ $badExclude->ok, $badExclude->status ], 'Admin save rejects whole-site exclude_paths with 400' );
expect_same( true, str_contains( $badExclude->data['message'] ?? '', 'Line 3' ) && str_contains( $badExclude->data['message'] ?? '', '/**' ), 'Error reports line 3 and offending rule' );

$badPreload = save_via_admin( [ 'preload_exclude' => "/author/*\n*" ] );
expect_same( [ false, 400 ], [ $badPreload->ok, $badPreload->status ], 'Admin save rejects whole-site preload_exclude with 400' );
expect_same( true, str_contains( $badPreload->data['message'] ?? '', 'Line 2' ) && str_contains( $badPreload->data['message'] ?? '', '*' ), 'Error reports line 2 for preload_exclude' );

$good = save_via_admin( [ 'exclude_paths' => "/shop/*\n/cart/", 'preload_exclude' => "/author/*\n/tag/*" ] );
expect_same( [ true, 200 ], [ $good->ok, $good->status ], 'Admin save accepts /shop/* and /cart/' );
expect_same( "/shop/*\n/cart/", YSCache::settings( true )['exclude_paths'], 'Saved exclude_paths persisted' );

echo "Exclusion rule guard checks passed.\n";
