<?php
/** 排除規則從存檔、讀取器、寫入端到推測載入的比對：用真正的類別走一遍，各處對同一條規則的答案相同。 */

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

use YangSheep\Cache\Migration\YSCacheImportSettings;
use YangSheep\Cache\YSCache;
use YangSheep\Cache\YSCacheEarly;
use YangSheep\Cache\YSCacheEarlyRequest;
use YangSheep\Cache\YSCachePrefetch;
use YangSheep\Cache\YSCachePreload;

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'YS_CACHE_VERSION', 'test' );

set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
    if ( ! ( error_reporting() & $severity ) ) {
        return false;
    }
    throw new ErrorException( $message, 0, $severity, $file, $line );
} );

$GLOBALS['home'] = 'https://store.example.test';
$GLOBALS['cart_items'] = 0;
function __( $text, $domain = '' ) { return $text; }
function _n( $single, $plural, $count, $domain = '' ) { return $count === 1 ? $single : $plural; }
function wp_get_schedules() { return []; }
function sanitize_email( $email ) { return (string) $email; }
function wp_get_list_item_separator() { return ', '; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_check_invalid_utf8( $value ) { return preg_match( '//u', (string) $value ) === 1 ? (string) $value : ''; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
function is_multisite() { return false; }
function user_trailingslashit( $url ) { return rtrim( (string) $url, '/\\' ) . '/'; }
// 多語外掛會改 home_url()：規則的檢查要看存下的 home，不受這次請求的語言影響。
function home_url( $path = '/' ) { return $GLOBALS['home'] . '/en' . $path; }
function site_url( $path = '/' ) { return $GLOBALS['home'] . $path; }
function get_option( $name, $default = false ) { return $name === 'active_plugins' ? [] : ( $name === 'home' || $name === 'siteurl' ? $GLOBALS['home'] : $default ); }
function get_site_option( $name, $default = false ) { return $default; }
function apply_filters( $hook, $value, ...$args ) { return isset( $GLOBALS['filters'][ $hook ] ) ? $GLOBALS['filters'][ $hook ]( $value ) : $value; }
function do_action( $hook, ...$args ) {}

$wpdb = new class {
    public string $prefix = 'wp_';
    public array $store = [];
    public function get_var( $query = null ) { return str_contains( (string) $query, "setting_name = 'settings'" ) ? ( $this->store['settings'] ?? null ) : null; }
    public function query( $query ) { return 0; }
    public function replace( $table, $row ) { $this->store[ $row['setting_name'] ] = $row['setting_value']; return 1; }
};

eval( 'namespace YangSheep\Cache; final class YSCacheStorage { public static function __callStatic( $name, $arguments ) { return $name === "directory" ? "" : false; } }' );
eval( 'namespace YangSheep\Ecommerce\Handlers; final class YSCartHandler { public static function get_instance(): self { return new self(); } public function peek_cart_count(): int { return $GLOBALS["cart_items"]; } }' );
// 沒有在等別的頁面快取離開（那種網站見 tests/takeover.php、tests/activation.php）。
eval( 'namespace YangSheep\Cache\Admin; final class YSCacheTakeover { public static function waiting( array $settings ): bool { return false; } }' );
foreach ( [ 'Database/YSCacheSettingsRepo', 'YSCacheAssetOptimization', 'YSCacheEarly', 'YSCacheEarlyRequest', 'YSCacheEarlyStore', 'YSCacheEmptyCart', 'YSCacheIntegrations', 'YSCacheEnhancePurge', 'YSCachePreload',
    'YSCachePreloadToken', 'YSCachePreloadRules', 'YSCachePrefetch', 'YSCacheProviders', 'YSCacheSitemaps', 'YSCacheWpConfig', 'YSCacheUpkeep', 'YSCache', 'Migration/YSCacheImportSettings' ] as $file ) {
    require_once dirname( __DIR__ ) . '/src/' . $file . '.php';
}

function expect_same( mixed $expected, mixed $actual, string $label ): void {
    if ( $expected !== $actual ) {
        fwrite( STDERR, $label . "\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) . "\n" );
        exit( 1 );
    }
}

/** 存下規則，回傳存好的設定；存不下去時是 null。 */
function saved( array $rules ): ?array {
    ( new ReflectionProperty( YSCacheEarly::class, 'config' ) )->setValue( null, null );
    $empty = [ 'exclude_paths' => '', 'exclude_cookies' => '', 'exclude_agents' => '', 'preload_exclude' => '' ];
    return YSCache::save( $rules + $empty ) ? YSCache::settings( true ) : null;
}

/** 這條路徑規則在寫入端、讀取器與預載各自排除這個路徑嗎。 */
function excludes( string $rule, string $path ): array {
    $settings = saved( [ 'exclude_paths' => $rule ] );
    return [ ( new ReflectionMethod( YSCache::class, 'excludedPath' ) )->invoke( null, $settings, $path ), YSCacheEarlyRequest::pathListed( explode( "\n", $settings['exclude_paths'] ), $path ),
        YSCachePreload::excluded( $settings['exclude_paths'], $path ) ];
}

/** 渲染期間送出這個 cookie 的頁面，在這些 cookie 排除規則之下還能不能共用。 */
function stores( string $rule, string $cookie, int $items = 0 ): bool {
    $GLOBALS['cart_items'] = $items;
    $settings = saved( [ 'exclude_cookies' => $rule ] );
    $before = [ 'Content-Type: text/html; charset=UTF-8' ];
    $answer = ( new ReflectionMethod( YSCache::class, 'earlyHeaders' ) )->invoke( ( new ReflectionClass( YSCache::class ) )->newInstanceWithoutConstructor(), $before,
        [ ...$before, 'Set-Cookie: ' . $cookie . '=0123456789abcdef0123; path=/; HttpOnly' ], '<html></html>', $settings );
    $GLOBALS['cart_items'] = 0;
    return $answer !== null;
}

/** 帶著這個 cookie 的訪客由讀取器送出快取嗎。$name 是瀏覽器送來的名稱。 */
function served( string $rule, string $name ): bool {
    parse_str( rawurlencode( $name ) . '=1', $cookies );
    return is_array( YSCacheEarlyRequest::evaluate( [ 'REQUEST_METHOD' => 'GET', 'HTTPS' => 'on', 'HTTP_HOST' => 'store.example.test', 'REQUEST_URI' => '/', 'HTTP_USER_AGENT' => 'Mozilla/5.0', 'HTTP_ACCEPT' => 'text/html',
        'HTTP_COOKIE' => $name . '=1' ], $cookies, [ 'host' => 'store.example.test' ] + YSCacheEarly::config( saved( [ 'exclude_cookies' => $rule ] ) ) ) );
}

// 一、結尾的斜線可有可無，寫了 $ 也一樣；首頁的 / 不會因此變成空字串。
foreach ( [ [ 'regex:^/private$', '/private/', true ], [ 'regex:^/private$', '/private', true ], [ 'regex:^/members/[^/]+$', '/members/john/', true ], [ 'regex:/(news|event)$', '/news/', true ],
    [ 'regex:/members/[^/]+\z', '/members/john/', true ], [ 'regex:^/tag/[0-9]+$', '/tag/12/x/', false ], [ 'regex:^/private/$', '/private/', true ], [ 'regex:^/private/$', '/private', false ],
    [ 'regex:^/a$', '/', false ], [ 'regex:^/$', '/', true ], [ 'regex:^/$', '/a/', false ] ] as [ $rule, $path, $expected ] ) {
    expect_same( [ $expected, $expected, $expected ], excludes( $rule, $path ), $rule . ' on ' . $path );
}
// 「某頁以外」的寫法：那一頁照常快取，不因為結尾的斜線可有可無而被排除；要排除的仍然排除。
foreach ( [ [ '/shop/(?!sale/).+', '/shop/sale/', '/shop/hats/' ], [ '/blog/(?!page/)(.*)', '/blog/page/', '/blog/post/' ], [ '/members/(?!join/|faq/).*', '/members/faq/', '/members/john/' ],
    [ '/shop/(?!sale/$).+', '/shop/sale/', '/shop/sale/hats/' ], [ '/en/(?!about/$).+$', '/en/about/', '/en/team/' ], [ '^/(?!news/)[^/]+/?$', '/news/', '/other/' ],
    [ '/shop/(?!sale/)[^/]+$', '/shop/sale/', '/shop/x/' ], [ '^/members/(?!join/)[^/]+$', '/members/join/', '/members/john/' ], [ '^/members/(?!join/)[^/]+\z', '/members/join/', '/members/john/' ],
    [ '^/a[$]b$', '/a/', '/a$b/' ], [ '^/a\$', '/a/', '/a$/' ], [ '^/a[]$]$', '/a/', '/a]/' ], [ '/shop/(?!sale/?$).+', '/shop/sale/', '/shop/sale/hats/' ],
    // $ 在註解、\Q…\E、\c$、(*MARK) 與 (?C) 裡不是結尾：改了它，整個網站都會被當成符合。
    [ '/private/(?#ends with $).*$', '/about/', '/private/x/' ], [ '^/private(?#costs $5)/.+', '/about/', '/private/x/' ], [ '^\Q/a$b\E$', '/a/', '/a$b/' ], [ '/a\c$.*', '/about/', '/ad/x/' ],
    [ '/private(*MARK:$)/.*', '/about/', '/private/x/' ], [ '/private/(?C$a$).*', '/about/', '/private/x/' ],
    // 後面真正的結尾照樣算。
    [ '^/private/[' . str_repeat( 'ab', 4500 ) . ']+$', '/about/', '/private/ab/' ], [ '^/private(?#costs $5)$', '/about/', '/private/' ], [ '^/a\c$b$', '/a/', '/adb/' ], [ '^/private(*MARK:$)$', '/about/', '/private/' ] ] as [ $source, $kept, $listed ] ) {
    expect_same( [ [ false, false, false ], [ true, true, true ] ], [ excludes( 'regex:' . $source, $kept ), excludes( 'regex:' . $source, $listed ) ], $source . ' on ' . $kept . ' and ' . $listed );
}
// 例外寫成 (?!sale$)、網址以斜線結尾時，那一頁仍然排除，和 WP Rocket 相同：說明書寫明例外的斜線要寫成可有可無。
expect_same( [ [ false, false, false ], [ true, true, true ] ], [ excludes( 'regex:/shop/(?!sale$).+', '/shop/sale' ), excludes( 'regex:/shop/(?!sale$).+', '/shop/sale/' ) ], 'An exception without its final slash' );
expect_same( [ false, false ], [ YSCacheEarlyRequest::pathListed( [ 'regex:^$' ], '/' ), YSCachePreload::excluded( 'regex:^$', '/' ) ], 'The front page is never compared as an empty text' );
// 沒有 * 的規則是文字：不分大小寫，結尾斜線可有可無，中文與編碼過的寫法相同；正規式的符號沒有特別的意思。
foreach ( [ [ '/about', '/ABOUT/', true ], [ '/about', '/about', true ], [ '/about/', '/ABOUT/', true ], [ '/about/', '/about', false ], [ '/about', '/about/team/', false ], [ '/about', '/', false ], [ '/', '/', true ], [ '/a.b', '/axb/', false ],
    [ '/手工皂/', '/%e6%89%8b%e5%b7%a5%e7%9a%82/', true ], [ '/shop/*', '/shop', true ], [ '/shop/*', '/shop/a/b/', true ], [ '*/feed/', '/a/feed/', true ] ] as [ $rule, $path, $expected ] ) {
    expect_same( [ $expected, $expected, $expected ], excludes( $rule, $path ), $rule . ' on ' . $path );
}
// 清單很長時不超過 PHP 留住的正規式數量（4,096 條，超過就每條都重新編譯）：4,200 條文字規則比對 300 個網址仍然很快。
// 看的是這支程式用掉的處理器時間：電腦正忙別的事時，經過的時間會變長。
$long = implode( "\n", array_map( static fn ( int $n ): string => '/product/item-' . $n . '/', range( 1, 4200 ) ) );
$used = static fn (): float => ( $usage = getrusage() )['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1_000_000;
$started = $used();
for ( $n = 0; $n < 300; $n++ ) {
    YSCachePreload::excluded( $long, '/news/' . $n . '/' );
}
expect_same( true, $used() - $started < 1.5, 'A long list is compared quickly' );

// 二、會比對到空字串的正規式：結尾的斜線可有可無，首頁就跟著被排除，所以不收。真的要排除首頁的寫法照收。
foreach ( [ '/news/.*|', '(/news/.*)?', '|/news/.*', '(/en)?' ] as $source ) {
    expect_same( [ 'empty', null ], [ YSCache::regexProblem( 'regex:' . $source, true )['problem'] ?? null, saved( [ 'exclude_paths' => 'regex:' . $source ] ) ], 'Refuse a rule that also takes the front page: ' . $source );
}
foreach ( [ '/?', '^/$', '/(news/.*|)', '(/en)?/', '/news/.*' ] as $source ) {
    expect_same( null, YSCache::regexProblem( 'regex:' . $source, true ), 'Accept ' . $source );
}
expect_same( null, YSCache::regexProblem( 'regex:member', false ), 'Cookie names are searched, so this does not apply to them' );

// 三、一般長度的網址就讓 PCRE 比對到上限的寫法：比對不完算符合，那些頁面會一直不快取，所以不收。
foreach ( [ [ '/([a-z0-9-]+/?)+\.php', true ], [ '(/?[\w-]+)*/feed', true ], [ '^([a-z0-9_]+)+x$', false ],
    // 前面有固定的資料夾或開頭：從那裡接著比對。
    [ '/shop/([a-z0-9-]+/?)+\.php', true ], [ '^/shop([a-z0-9/-]+/?)+\.php$', true ], [ '/shop(/?[a-z0-9-]+)+x', true ], [ '/手工皂/([a-z0-9-]+/?)+\.php', true ], [ '/product/([^/]+-?)+/print', true ], [ '/blog/([^/]+-?)+/amp', true ],
    [ '/(en|zh)/([a-z0-9-]+/?)+\.php', true ], [ '/(?:en|zh-tw)/a\.b/([a-z0-9-]+/?)+\.php', true ], [ '^wordpress_([a-z0-9]+_?)+x$', false ], [ 'My Reader/([a-z0-9_]+;?)+x$', false ],
    // 整條包在括號裡，或開頭是 \A、(?i)。
    [ '^(/shop/([a-z0-9-]+/?)+\.php)$', true ], [ '(/shop|/store)/([a-z0-9-]+/?)+\.php', true ], [ '(?i)/shop/([a-z0-9-]+/?)+\.php', true ], [ '\A/shop/([a-z0-9-]+/?)+\.php\z', true ],
    [ '(?:(?:/shop)/([a-z0-9-]+/?)+\.php)', true ], [ '(my|our)_([a-z0-9]+_?)+x$', false ] ] as [ $source, $path ] ) {
    expect_same( 'slow', YSCache::regexProblem( 'regex:' . $source, $path )['problem'] ?? null, 'Refuse a rule that takes too long: ' . $source );
}
foreach ( [ '(.*)/(.*)/(.*)/feed/(.*)', '/(.+/)*private/.*', '/([a-z]+/)*feed', '/[a-z0-9-]+/(a|b)/.+', '/shop/(.+/)*private/.*', '/shop/([a-z-]+/)*feed', '/(news|event)/.+', '/shop/(?!sale/).+', '/shops?/.*', '/手工皂/.+/x', '/手工皂?/.+/x',
    '(/news|/event)/.+', '^(/shop/(?!sale/).+)$', '(/shop/(.+/)*private/.*)', '(/en)?/shop/.+', '(?i)^/shop/(.*)$', '(en|zh)/.+' ] as $source ) {
    expect_same( null, YSCache::regexProblem( 'regex:' . $source, true ), 'Accept ' . $source );
}

// 比對不完的一律當成符合，不改用位元組再比一次：K 的異體字 U+212A 在文字比對裡等於 k，照位元組比對時不等於，答案會變成「不符合」。
// 樣本的結尾要有規則需要的 x：沒有的話 PCRE 不比對就說不符合。
$k = "\u{212A}";
$slow = str_repeat( 'k', 60 ) . '-x';
foreach ( [ [ "^/($k+)+x$", "/$slow/", true ], [ "^/($k+)+x$", "/$slow", true ], [ "(?=/k+-x$)/($k+)+x", "/$slow/", true ], [ "^($k+)+x$", $slow, false ] ] as [ $source, $subject, $path ] ) {
    expect_same( true, YSCacheEarlyRequest::regexMatches( $source, $subject, $path ), 'Not finished counts as a match: ' . $source . ' on ' . $subject );
}
expect_same( [ false, false ], [ YSCacheEarlyRequest::regexMatches( "^/($k+)+x$", '/about/', true ), YSCacheEarlyRequest::regexMatches( "^($k+)+x$", 'member' ) ], 'The same rules do not match other pages' );
expect_same( 'slow', YSCache::regexProblem( "regex:/the-quic$k([a-z0-9-]+/?)+\\.php", true )['problem'] ?? null, 'The settings page finds one, too' );
// 只有無效的 UTF-8 照位元組比對：網址、User-Agent 與規則本身都可能有。
foreach ( [ [ '^/news/.*', "/news/\xff\xfe/", true, true ], [ '^/news/.*', "/about/\xff/", true, false ], [ '^/news$', "/news/", true, true ], [ 'Reader', "Old\xe9 Reader", false, true ], [ 'Reader', "Old\xe9 Browser", false, false ],
    [ "^/caf\xe9/.*", "/caf\xe9/a/", true, true ], [ "^/caf\xe9/.*", '/about/', true, false ], [ "^/a\xe6", "\x89\x8b/", true, false ], [ '^/手工.$', '/手工皂/', true, true ], [ '^/手工.$', '/手工皂皂/', true, false ] ] as [ $source, $subject, $path, $expected ] ) {
    expect_same( $expected, YSCacheEarlyRequest::regexMatches( $source, $subject, $path ), 'Text that is not UTF-8: ' . bin2hex( $source ) . ' on ' . bin2hex( $subject ) );
}
// 文字比對用不了的寫法（往回看的 \C）：設定頁說寫錯了，不會存進去之後整個網站都不快取。
expect_same( 'error', YSCache::regexProblem( 'regex:/a(?<=\C)b', true )['problem'] ?? null, 'A rule that cannot be compared as text' );
// * 規則也一樣：很多個 * 的規則遇到很長的網址，比對不完就當成符合。一般的網址照常比對。
$many = '/' . str_repeat( '*a', 12 ) . '*b/';
expect_same( [ [ true, true, true ], [ false, false, false ], [ true, true, true ] ], [ excludes( $many, '/' . str_repeat( 'a', 900 ) . 'b-/' ), excludes( $many, '/news/' ), excludes( $many, '/' . str_repeat( 'a', 12 ) . 'b/' ) ], 'A wildcard rule that cannot be finished' );

expect_same( [ true, false ], [ YSCachePreload::excluded( $many, '/' . str_repeat( 'a', 900 ) . 'b-' ), YSCachePreload::excluded( $many, '/news' ) ], 'The same without the slash at the end' );
// 只有排除才這樣：縮短快取時間的路徑規則比對不完，不當成符合。
expect_same( [ 3600, 60 ], [ YSCache::pathLifetime( 3600, $many . ' 60', '/' . str_repeat( 'a', 900 ) . 'b-/' ), YSCache::pathLifetime( 3600, $many . ' 60', '/' . str_repeat( 'a', 12 ) . 'b/' ) ], 'Rules that do not exclude' );
// 結尾的 $ 要先改寫才認得結尾斜線：改寫不完時也當成符合。
$long = '^/(?:private|\\Q' . str_repeat( 'x', 4000 ) . '\\E)$';
expect_same( [ true, false ], [ YSCacheEarlyRequest::regexMatches( $long, '/private/', true ), YSCacheEarlyRequest::regexMatches( $long, '/about/', true ) ], 'A long rule' );
$limit = ini_set( 'pcre.backtrack_limit', '1000' );
expect_same( true, YSCacheEarlyRequest::regexMatches( $long, '/private/', true ), 'The end of the rule could not be rewritten' );
ini_set( 'pcre.backtrack_limit', $limit );

// 四、整個網站的檢查也看存下的網站路徑（裝在子資料夾時）。
expect_same( [ null, null ], [ YSCache::wholeSiteRule( '/shop/*' ), YSCache::wholeSiteRule( 'regex:/shop/.*' ) ], 'A folder of a site at the root' );
$GLOBALS['home'] = 'https://store.example.test/shop';
expect_same( [ 1, 2, 1, 1 ], [ YSCache::wholeSiteRule( '/shop/*' )['line'] ?? 0, YSCache::wholeSiteRule( "/shop/a/\nregex:/shop/.*" )['line'] ?? 0, YSCache::wholeSiteRule( '/*' )['line'] ?? 0,
    YSCache::wholeSiteRule( '/shop/*', true )['line'] ?? 0 ], 'The folder the site lives in is the whole site' );
expect_same( [ null, null, null ], [ YSCache::wholeSiteRule( '/shop/' ), YSCache::wholeSiteRule( '/shop/members/*' ), YSCache::wholeSiteRule( 'regex:/shop/(news|event)/.*' ) ], 'Narrower rules in that folder are fine' );
$GLOBALS['home'] = 'https://store.example.test';

// 五、購物車是空的工作階段不算個人化，不論排除規則怎麼寫；車裡有商品時照舊不存。
foreach ( [ '', 'ys_ec_session', 'ys_ec_', 'ys_ec_*', 'regex:^ys_ec_session', 'regex:_session', 'regex:^ys_ec_' ] as $rule ) {
    expect_same( [ true, false ], [ stores( $rule, 'ys_ec_session' ), stores( $rule, 'ys_ec_session', 2 ) ], 'A page that opens a YS CART session, with the rule: ' . $rule );
}
foreach ( [ '', 'wp_woocommerce_session', 'regex:^wp_woocommerce_session_', 'regex:(wp|wc)_', 'wp_*' ] as $rule ) {
    expect_same( true, stores( $rule, 'wp_woocommerce_session_0123' ), 'A page that opens a WooCommerce session, with the rule: ' . $rule );
}
expect_same( [ false, false, false, false ], [ stores( 'regex:^ys_ec_', 'ys_ec_session_landing_42' ), stores( 'regex:^ys_ec_', 'ys_ec_other' ), stores( 'ys_ec_*', 'ys_ec_other' ), stores( 'regex:tier', 'member_tier_7' ) ],
    'Every other cookie of the rule still marks a personal page' );
// 用 ys_cache_personal_response_cookies 加入的名稱是明說「送出它的頁面是個人的」：只寫前面一段也算，購物車是空的也不存。
foreach ( [ [ 'ys_ec_session', 'ys_ec_session' ], [ 'ys_ec_', 'ys_ec_session' ], [ 'wp_woocommerce_session_', 'wp_woocommerce_session_0123' ], [ 'wp_woocommerce_session', 'wp_woocommerce_session_0123' ],
    [ 'wp_woocommerce_', 'wp_woocommerce_session_0123' ], [ 'wp_woocommerce_session_0123', 'wp_woocommerce_session_0123' ] ] as [ $added, $cookie ] ) {
    $GLOBALS['filters']['ys_cache_personal_response_cookies'] = static fn ( array $names ): array => [ ...$names, $added, '', 5 ];
    expect_same( [ false, false ], [ stores( '', $cookie ), stores( 'ys_ec_*', $cookie ) ], 'A session name added with the filter: ' . $added );
}
$GLOBALS['filters']['ys_cache_personal_response_cookies'] = static fn ( array $names ): array => [ ...$names, 'member_', 'session' ];
expect_same( [ true, true, false ], [ stores( 'ys_ec_*', 'ys_ec_session' ), stores( 'wp_*', 'wp_woocommerce_session_0123' ), stores( '', 'member_level' ) ], 'Other names added with the filter say nothing about the sessions' );
unset( $GLOBALS['filters'] );
expect_same( [ false, false ], [ served( 'regex:^ys_ec_session', 'ys_ec_session' ), served( 'regex:session', 'wp_woocommerce_session_0123' ) ], 'A visitor who already has the session still goes to WordPress' );
// FlyingPress 的 cookie 規則沒有 ^ 時比對任何位置，接手後是正規式。
$rule = YSCacheImportSettings::convertFlyingPress( [ 'cache_bypass_cookies' => [ 'ys_ec_session' ] ], [], [ 'siteurl' => 'https://store.example.test' ] )['settings']['exclude_cookies'];
expect_same( [ 'regex:ys_ec_session', true, false ], [ $rule, stores( $rule, 'ys_ec_session' ), stores( $rule, 'ys_ec_session', 1 ) ], 'The same after taking the rule over from FlyingPress' );

// 六、名稱帶點的 cookie：PHP 把點換成底線，瀏覽器與排除規則寫的是點。兩種寫法在讀取器與寫入端都算。
foreach ( [ 'regex:^my\.member$', 'regex:^my_member$', 'my.member', 'my_member' ] as $rule ) {
    expect_same( [ false, false, true ], [ served( $rule, 'my.member' ), stores( $rule, 'my.member' ), served( $rule, 'other' ) ], 'A cookie name with a dot, with the rule: ' . $rule );
}
expect_same( [ true, true ], [ served( '', 'my.member' ), stores( '', 'my.member' ) ], 'Without a rule that cookie changes nothing' );
// member[level] 在 $_COOKIE 裡是 member 底下的一格：以那個名稱寫的規則，渲染時送出它的頁面也不存。
foreach ( [ 'regex:^member$', 'regex:member$', 'regex:^member', 'member' ] as $rule ) {
    expect_same( [ false, false, true ], [ served( $rule, 'member[level]' ), stores( $rule, 'member[level]' ), stores( $rule, 'other[level]' ) ], 'A cookie sent as name[key], with the rule: ' . $rule );
}

// 七、推測載入：看得懂的正規式換成 * 寫法，其餘不列（說明書寫明）。
$prefetch = static function ( string $rules ) use ( $wpdb ): array {
    saved( [ 'exclude_paths' => $rules ] );
    // 這裡沒有 WordPress 可以真的開啟快取：直接把開關寫進存好的設定。
    $wpdb->store['settings'] = json_encode( [ 'enabled' => true ] + json_decode( $wpdb->store['settings'], true ) );
    YSCache::settings( true );
    return array_values( array_diff( YSCachePrefetch::excludeUncached( [] ), $GLOBALS['prefetch_base'] ?? [] ) );
};
$GLOBALS['prefetch_base'] = $prefetch( '' );
expect_same( [ '/wishlist/add/*', '/wishlist/add', '/basket/add/*', '/basket/add' ], $prefetch( 'regex:/(wishlist|basket)/add/(.+)' ), 'A choice of folders becomes one address each' );
expect_same( [ '/*/promo/*', '/*/promo' ], $prefetch( 'regex:^/[^/]+/promo/.*$' ), 'A folder of any name' );
expect_same( [ '/go/a.html', '/go/a.html/' ], $prefetch( 'regex:/go/a\.html' ), 'An escaped character' );
foreach ( [ 'regex:/tag/[0-9]+', 'regex:/products?/.*', 'regex:/(?!about/).+', 'regex:/a\d', 'regex:/a|/b', 'regex:/(a|(b|c))/', 'regex:/.+', 'regex:/a{2}/', 'regex:/a#b', 'regex:/a\?b', 'regex:/(a|b)?/x' ] as $rule ) {
    expect_same( [], $prefetch( $rule ), 'Not written as an address pattern: ' . $rule );
}
$many = $prefetch( "regex:/(" . implode( '|', array_map( static fn ( int $n ): string => 'c' . $n, range( 1, 29 ) ) ) . ")/.*\n/last/\n/toomany/" );
expect_same( [ true, true, false ], [ in_array( '/c29', $many, true ), in_array( '/last', $many, true ), in_array( '/toomany', $many, true ) ], 'Every choice counts towards the limit of 30' );

saved( [] );

// 八、從 WP Rocket 接手：編碼過的 + ( ) 是網址的一部分；可有可無的開頭、多出來的 | 也照原本的意思接手。
$rocket = static fn ( string $line ): array => ( static fn ( array $result ): array => [ $result['settings']['exclude_paths'], count( $result['warnings'] ) ] )( YSCacheImportSettings::convert( [ 'cache_reject_uri' => [ $line ] ], [] ) );
foreach ( [ [ '/c%2B%2B/', '/c%2b%2b/', '/c%2b%2b/a/' ], [ '/foo%28bar%29/', '/foo%28bar%29/', '/foobar/' ], [ '(/en)?/', '/en/', '/en/a/' ], [ '/foo/(.*)|', '/foo/a/', '/' ], [ '(/news/(.*))?', '/news/a/', '/' ], [ '|/foo/', '/foo/', '/' ], [ '|/cart/|/checkout/', '/checkout/', '/' ], [ '||/foo/(.*)', '/foo/a/', '/' ],
    [ '/c%2B%2B/(.*)', '/c%2b%2b/a/', '/c/' ], [ '/members/||/account/', '/members/', '/' ], [ '/members/||/account/', '/account/', '/' ], [ '|/members/||/account/', '/account/', '/' ],
    [ '/members/(.*)||/account/', '/members/a/', '/' ], [ '^|/members/', '/members/', '/' ] ] as [ $line, $listed, $other ] ) {
    [ $rule, $warnings ] = $rocket( $line );
    expect_same( [ 0, [ true, true, true ], [ false, false, false ] ], [ $warnings, excludes( $rule, $listed ), excludes( $rule, $other ) ], 'Take over ' . $line . ' as ' . $rule );
}
expect_same( [ true, true, true ], excludes( $rocket( '(/en)?/' )[0], '/' ), 'An optional folder: WP Rocket keeps the front page out of the cache, too' );
expect_same( [ [ '/|/foo', 0 ], [ true, true, true ] ], [ [ substr( $rocket( '/|/foo/' )[0], 6 ), $rocket( '/|/foo/' )[1] ], excludes( $rocket( '/|/foo/' )[0], '/' ) ], 'WP Rocket keeps the front page out of the cache with this one, too' );
foreach ( [ '|', '||', '//cdn.example/c%2B%2B/', '/c%2B%2B/?a=1', '/c%2B%2B/#team', '/a%23b', '/a%3Fb', '/a%20b/' ] as $line ) {
    expect_same( [ '', 1 ], $rocket( $line ), 'Still matches no page: ' . $line );
}
expect_same( [ '', [ 'These exclusion rules were not imported because comparing them with ordinary addresses takes too long: /([a-z0-9-]+/?)+\.php.' ] ],
    ( static fn ( array $result ): array => [ $result['settings']['exclude_paths'], $result['warnings'] ] )( YSCacheImportSettings::convert( [ 'cache_reject_uri' => [ '/([a-z0-9-]+/?)+\.php' ] ], [] ) ), 'A rule that takes too long has its own reason' );

$slow = YSCacheImportSettings::convert( [ 'preload_excluded_uri' => [ '/shop/([a-z0-9-]+/?)+\.php', '/tag/?q=(.*)', '/author/(.*)' ] ], [] );
expect_same( [ '/author/*/', [ 'These exclusion rules were not imported because comparing them with ordinary addresses takes too long: /shop/([a-z0-9-]+/?)+\.php.',
    '1 preload exclusion was skipped because it matches no page or the whole site: /tag/?q=(.*). “Do not preload these pages” compares paths, without query strings or anchors. If you still need it, add a path rule there.' ] ],
    [ $slow['settings']['preload_exclude'], $slow['warnings'] ], 'The same reason for a preload exclusion' );

echo "Exclusion rule checks passed.\n";
