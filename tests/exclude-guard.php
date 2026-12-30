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

// 更新外掛的那幾秒，OPcache 裡可能還是舊版的 YSCacheEarlyRequest（沒有 regexSource()）：以 older 這個參數另外執行一次，原有的規則照樣比對。
if ( ( $argv[1] ?? '' ) === 'older' ) {
    eval( 'namespace YangSheep\\Cache; final class YSCacheEarlyRequest {}' );
    require dirname( __DIR__ ) . '/src/YSCache.php';
    $match = new ReflectionMethod( YSCache::class, 'match' );
    echo json_encode( [ $match->invoke( null, "/a/*\n/b/", '/b/', 'path', true ), $match->invoke( null, 'session_', 'session_1', 'prefix', true ), $match->invoke( null, 'Bot', 'x bot', 'contains', true ),
        $match->invoke( null, '/a/*', '/c/', 'path', true ), YSCache::wholeSiteRule( '/a/*' ), YSCache::wholeSiteRule( '/*' )['line'] ?? 0, YSCache::regexProblem( "/a/\n/b/*", true ) ] );
    exit;
}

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

// 同樣的幾秒，設定頁可能已是新版、YSCache 還是看不懂正規式的舊版（older-core）：沒有 regex: 的設定照常往下走，有的請使用者稍後再存。
if ( ( $argv[1] ?? '' ) === 'older-core' ) {
    eval( 'namespace YangSheep\\Cache; final class YSCache { public static function oversizedRules( array $input ): bool { return false; }
        public static function wholeSiteRule( $value, bool $preload = false ): ?array { return [ "line" => 1, "rule" => "older class" ]; } }' );
    require dirname( __DIR__ ) . '/src/Admin/YSCacheAdmin.php';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    foreach ( [ '/a/', "/a/\nregex:/b/.+" ] as $rules ) {
        $_POST['settings'] = addslashes( (string) json_encode( [ 'exclude_paths' => $rules ] ) );
        try {
            YSCacheAdmin::save();
        } catch ( GuardJsonResponse $sent ) {
            echo $sent->status, ' ', $sent->data['message'], "\n";
        }
    }
    exit;
}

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

// 沒有在等別的頁面快取離開（那種網站見 tests/takeover.php、tests/activation.php）。
eval( 'namespace YangSheep\Cache\Admin; final class YSCacheTakeover { public static function waiting( array $settings ): bool { return false; } }' );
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

// 四、regex: 開頭的規則：設定存下整條正規式（< 是語法，不當成 HTML 標籤），其他行照舊去掉標籤。
$regexRules = "/shop/*\nregex:/(?<year>\\d{4})/(?!archive).+\n/<b>cart</b>/\nregex:/(news|event)/.*";
expect_same( true, YSCache::save( [ 'exclude_paths' => $regexRules, 'exclude_cookies' => "tier_\n REGEX: _tier_[0-9]+$ ", 'exclude_agents' => 'regex:Mobile.*Safari',
    'preload_exclude' => "regex:/(tag|author)/.+#?\n/blog/(.*)" ] ), 'Regular expression rules are saved' );
$stored = YSCache::settings( true );
expect_same( [ "/shop/*\nregex:/(?<year>\\d{4})/(?!archive).+\n/cart/\nregex:/(news|event)/.*", "tier_\nregex:_tier_[0-9]+$", 'regex:Mobile.*Safari', "regex:/(tag|author)/.+#?\n/blog/*/" ],
    [ $stored['exclude_paths'], $stored['exclude_cookies'], $stored['exclude_agents'], $stored['preload_exclude'] ], 'Keep every regular expression as written' );
expect_same( true, YSCache::save( [ 'exclude_paths' => $stored['exclude_paths'], 'preload_exclude' => $stored['preload_exclude'] ] ), 'Saving what was stored' );
expect_same( [ $stored['exclude_paths'], $stored['preload_exclude'] ], [ YSCache::settings( true )['exclude_paths'], YSCache::settings()['preload_exclude'] ], 'changes nothing' );
// 沒有收尾的 < 只影響它自己那一段，不會吃掉後面的正規式。
YSCache::save( [ 'exclude_paths' => "/a/\n/b<x\nregex:/c/.+\n/d/" ] );
expect_same( "/a/\n/b\nregex:/c/.+\n/d/", YSCache::settings( true )['exclude_paths'], 'An unclosed tag does not take the next expression with it' );

// 寫錯的正規式與排除每位訪客的規則不存，並說出是哪一行。
foreach ( [
    [ 'exclude_paths', "/shop/*\n\nregex:/(news", 'Line 3 of “Paths” (regex:/(news) is not a valid regular expression' ],
    [ 'exclude_paths', 'regex:', 'Line 1 of “Paths” (regex:) is not a valid regular expression' ],
    // 單獨看是錯的，包進整段比對的括號之後才湊成對；反過來也一樣。
    [ 'exclude_paths', 'regex:/a)|(/b', 'Line 1 of “Paths” (regex:/a)|(/b) is not a valid regular expression' ],
    [ 'exclude_paths', 'regex:(?x)/a # note', 'Line 1 of “Paths” (regex:(?x)/a # note) is not a valid regular expression' ],
    [ 'exclude_paths', "/shop/*\nregex:.*", 'Line 2 of “Paths” (regex:.*) matches the entire site' ],
    [ 'exclude_paths', 'regex:/|/.+', 'Line 1 of “Paths” (regex:/|/.+) matches the entire site' ],
    [ 'preload_exclude', "/tag/*\nregex:/tag/[", 'Line 2 of “Do not preload these pages” (regex:/tag/[) is not a valid regular expression' ],
    [ 'preload_exclude', 'regex:/.*', 'Line 1 of “Do not preload these pages” (regex:/.*) matches the entire site' ],
    [ 'exclude_cookies', "member_\nregex:tier_(", 'Line 2 of “Cookie” (regex:tier_() is not a valid regular expression' ],
    [ 'exclude_cookies', 'regex:.*', 'Line 1 of “Cookie” (regex:.*) matches every visitor' ],
    [ 'exclude_agents', 'regex:.', 'Line 1 of “User-Agent” (regex:.) matches every visitor' ],
    [ 'exclude_agents', 'regex:Mobile|', 'Line 1 of “User-Agent” (regex:Mobile|) matches every visitor' ],
    [ 'exclude_paths', "/shop/*\nregex:/news/.*|", 'Line 2 of “Paths” (regex:/news/.*|) would also exclude the front page' ],
    [ 'preload_exclude', 'regex:(/news/.*)?', 'Line 1 of “Do not preload these pages” (regex:(/news/.*)?) would also exclude the front page' ],
    [ 'exclude_paths', 'regex:/([a-z0-9-]+/?)+\.php', 'Line 1 of “Paths” (regex:/([a-z0-9-]+/?)+\.php) takes too long to compare' ],
    [ 'exclude_agents', 'regex:^(\w+[ /.;()]*)+!Quick', 'Line 1 of “User-Agent” (regex:^(\w+[ /.;()]*)+!Quick) takes too long to compare' ],
] as [ $field, $rules, $message ] ) {
    $refused = save_via_admin( [ $field => $rules ] );
    expect_same( [ false, 400, true ], [ $refused->ok, $refused->status, str_contains( $refused->data['message'] ?? '', $message ) ], 'Refuse ' . $field . ': ' . $rules . ' — ' . ( $refused->data['message'] ?? '' ) );
    expect_same( false, YSCache::save( [ $field => $rules ] ), 'YSCache::save() refuses it too: ' . $rules );
}
expect_same( null, YSCache::wholeSiteRule( "regex:/(news|event)/.*\nregex:/[^/]+/page/[0-9]+", false ), 'A narrow expression is allowed' );

// 排除規則的上限是 48,000 位元組（從別的快取外掛接手的清單可能很長），其他清單照舊 12,000。
$long = implode( "\n", array_map( static fn ( int $n ): string => sprintf( '/members/private-area-%04d/', $n ), range( 1, 1700 ) ) );
expect_same( [ 47599, false, true, true ], [ strlen( $long ), YSCache::oversizedRules( [ 'exclude_paths' => $long, 'exclude_cookies' => $long, 'exclude_agents' => $long, 'preload_exclude' => $long ] ),
    YSCache::oversizedRules( [ 'exclude_paths' => $long . "\n" . str_repeat( 'a', 500 ) ] ), YSCache::oversizedRules( [ 'ttl_paths' => $long ] ) ], 'Exclusion lists may be longer than the other lists' );
$saved = save_via_admin( [ 'exclude_paths' => $long, 'preload_exclude' => $long ] );
expect_same( [ true, $long, $long ], [ $saved->ok, YSCache::settings( true )['exclude_paths'], YSCache::settings()['preload_exclude'] ], 'A long exclusion list is kept whole' );
YSCache::save( [ 'exclude_paths' => '', 'preload_exclude' => '' ] );

// 五、從別的快取外掛接手的規則：轉出來的每一條都通過設定頁的檢查，存進去不會再變，比對的頁面與原本相同。
function _n( $single, $plural, $count, $domain = '' ) { return $count === 1 ? $single : $plural; }
function wp_get_schedules() { return []; }
function sanitize_email( $email ) { return (string) $email; }
require dirname( __DIR__ ) . '/src/Migration/YSCacheImportSettings.php';
$rocket = [ 'cache_reject_uri' => [ '/members/(.*)', '/(news|event)/[0-9]{4}/(.*)', '/products?/(.*)', '^/tag/[^/]+/$', '(.*)/wishlist/(.*)', '/broken(', '/(.*)' ],
    'cache_reject_cookies' => [ 'private_session_' ], 'cache_reject_ua' => [ '(.*)Mobile(.*)Safari(.*)', '(.*)' ], 'preload_excluded_uri' => [ '/author/(.*)', '/tag/(one|two)/', '(.*)' ] ];
$flying = [ 'cache_bypass_urls' => [ '/members/', 'test/shop/', '/shop/(.*)/sale/', '?ref=', '/' ], 'cache_bypass_cookies' => [ '^vip', '_tier_[0-9]+$', 'Member', '.*' ] ];
foreach ( [ 'WP Rocket' => YangSheep\Cache\Migration\YSCacheImportSettings::convert( $rocket, [] ),
    'FlyingPress' => YangSheep\Cache\Migration\YSCacheImportSettings::convertFlyingPress( $flying, [], [ 'siteurl' => 'https://store.example.test' ] ) ] as $label => $converted ) {
    $lists = array_intersect_key( $converted['settings'], array_flip( [ 'exclude_paths', 'exclude_cookies', 'exclude_agents', 'preload_exclude' ] ) );
    expect_same( [ true, [] ], [ YSCache::save( $lists ), array_diff_assoc( $lists, YSCache::settings( true ) ) ], $label . ' rules are stored as converted' );
    expect_same( 2, count( array_filter( $converted['warnings'], static fn ( string $text ): bool => str_starts_with( $text, 'These exclusion rules were not imported' ) ) ) + (int) ( $label === 'FlyingPress' ), $label . ' names what it skipped' );
    foreach ( $label === 'WP Rocket' ? [ '/members/a/' => true, '/news/2026/fair/' => true, '/event/26/fair/' => false, '/product/soap/' => true, '/products/soap/' => true, '/tag/soap/' => true, '/tag/soap/page/2/' => false,
        '/a/wishlist/b/' => true, '/' => false, '/shop/' => false ] : [ '/x/members/' => true, '/shop/soap/' => true, '/shop/soap/sale/' => true, '/news/' => false, '/' => false ] as $path => $listed ) {
        expect_same( $listed, YangSheep\Cache\YSCacheEarlyRequest::pathListed( explode( "\n", $lists['exclude_paths'] ), $path ), $label . ' excludes ' . $path );
    }
}

expect_same( '[true,true,true,false,null,1,null]', shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' older' ), 'Rules without regex: do not need the new class right after an update' );

expect_same( "400 Line 1 of “Paths” (older class) matches the entire site, so the settings were not saved. Remove or narrow that rule and save again.\n409 YS CACHE was just updated. Wait a few seconds, then save again.\n",
    shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' older-core' ), 'Saving right after an update, while the older class is still in memory' );

echo "Exclusion rule guard checks passed.\n";
