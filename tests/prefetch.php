<?php

// 滑鼠停留時預先抓取連結：推測載入的排除路徑、頁尾備援腳本的條件與設定，以及腳本本身（有 Node.js 時以模擬的瀏覽器執行）。

namespace YangSheep\Cache {
    final class YSCache {
        public static function settings(): array {
            return $GLOBALS['settings'];
        }

        public static function usesLocalHtml( array $settings ): bool {
            return ! empty( $settings['enabled'] ) && empty( $settings['delegated'] );
        }

        public static function prefetchWanted( array $settings ): bool {
            return ! empty( $settings['prefetch'] ) && ! empty( $GLOBALS['early_active'] );
        }
    }

    final class YSCacheEarly {
        public static function ysCartActive(): bool {
            return ! empty( $GLOBALS['ys_cart_active'] );
        }
    }

    final class YSCacheIntegrations {
        public const YS_CART_PAGES = [ 'cart', 'checkout', 'thankyou', 'dashboard', 'login', 'register', 'order_lookup', 'coupon_center' ];
    }
}

namespace {
    use YangSheep\Cache\YSCachePrefetch;

    define( 'ABSPATH', __DIR__ );

    function home_url( $path = '' ) { return 'https://example.test/site' . $path; }
    function site_url( $path = '' ) { return 'https://example.test/site/wp' . $path; }
    function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
    function get_option( $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
    function get_permalink( $id ) { return $GLOBALS['permalinks'][ $id ] ?? false; }
    function wc_get_page_id( $page ) { return $GLOBALS['wc_pages'][ $page ] ?? -1; }
    function wp_login_url() { return $GLOBALS['login_url'] ?? 'https://example.test/site/wp/wp-login.php'; }
    function wp_get_upload_dir() { return [ 'baseurl' => 'https://example.test/site/wp-content/uploads' ]; }
    function content_url() { return 'https://example.test/site/wp-content'; }
    function plugins_url() { return 'https://example.test/site/wp-content/plugins'; }
    function get_template_directory_uri() { return 'https://example.test/site/wp-content/themes/parent'; }
    function get_stylesheet_directory_uri() { return 'https://example.test/site/wp-content/themes/child'; }
    function apply_filters( $hook, $value, ...$args ) {
        foreach ( $GLOBALS['filters'][ $hook ] ?? [] as $callback ) {
            $value = $callback( $value, ...$args );
        }
        return $value;
    }
    function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
    function wp_print_inline_script_tag( $script, $attributes ) { $GLOBALS['printed'][] = [ $script, $attributes ]; }
    function is_admin() { return ! empty( $GLOBALS['admin'] ); }
    function is_user_logged_in() { return ! empty( $GLOBALS['logged_in'] ); }
    function is_feed() { return ! empty( $GLOBALS['feed'] ); }
    function is_embed() { return ! empty( $GLOBALS['embed'] ); }
    function wp_get_speculation_rules_configuration() { return array_key_exists( 'speculation', $GLOBALS ) ? $GLOBALS['speculation'] : [ 'mode' => 'prefetch', 'eagerness' => 'moderate' ]; }

    function expect_same( $expected, $actual, string $label ): void {
        if ( $expected !== $actual ) {
            fwrite( STDERR, $label . "\nExpected: " . var_export( $expected, true ) . "\nActual:   " . var_export( $actual, true ) . "\n" );
            throw new RuntimeException( $label );
        }
    }

    require dirname( __DIR__ ) . '/src/YSCachePrefetch.php';

    // 永不快取的路徑轉成推測規則的路徑樣式：/path/* 也包括 /path，結尾斜線可有可無；樣式語法的特殊字元加上反斜線。
    // 推測規則分大小寫：另加全部小寫、非 ASCII 以小寫百分比編碼的寫法（WordPress 的 slug 與固定網址），以及大寫跳脫字元的寫法
    // （瀏覽器把原文與大寫編碼的連結一律編成大寫跳脫字元）。
    expect_same( [ '/members/*', '/members' ], YSCachePrefetch::rulePatterns( '/members/*' ), 'A directory rule also covers the directory itself' );
    expect_same( [ '/account/', '/account' ], YSCachePrefetch::rulePatterns( ' /account/ ' ), 'A trailing slash is optional' );
    expect_same( [ '/login', '/login/' ], YSCachePrefetch::rulePatterns( '/login' ), 'A path without a trailing slash also covers the slash form' );
    expect_same( [ '/shop*' ], YSCachePrefetch::rulePatterns( '/shop*' ), 'A trailing wildcard stays as written' );
    expect_same( [ '/' ], YSCachePrefetch::rulePatterns( '/' ), 'The home page rule is not doubled' );
    expect_same( [], YSCachePrefetch::rulePatterns( '   ' ), 'An empty rule adds nothing' );
    expect_same( [ '/Members/*', '/members/*', '/Members', '/members' ], YSCachePrefetch::rulePatterns( '/Members/*' ), 'Uppercase rules also match lowercase slugs' );
    expect_same( [ '/商品/*', '/%e5%95%86%e5%93%81/*', '/%E5%95%86%E5%93%81/*', '/商品', '/%e5%95%86%e5%93%81', '/%E5%95%86%E5%93%81' ], YSCachePrefetch::rulePatterns( '/商品/*' ),
        'A non-ASCII rule adds the lowercase percent-encoded form of WordPress permalinks and the uppercase form browsers send' );
    expect_same( [ '/%E5%95%86/', '/%e5%95%86/', '/%E5%95%86', '/%e5%95%86' ], YSCachePrefetch::rulePatterns( '/%E5%95%86/' ), 'Uppercase escapes add the lowercase form' );
    expect_same( [ '/%e5%95%86/', '/%E5%95%86/', '/%e5%95%86', '/%E5%95%86' ], YSCachePrefetch::rulePatterns( '/%e5%95%86/' ), 'Lowercase escapes add the uppercase form' );
    // 大寫 ASCII 加上小寫跳脫字元：瀏覽器把原文連結編成大寫跳脫字元，ASCII 照原樣（/Shop/禮/）或是小寫 slug（/shop/禮/）都要排除。
    expect_same( [ '/Shop/%e7%a6%ae/', '/shop/%e7%a6%ae/', '/Shop/%E7%A6%AE/', '/shop/%E7%A6%AE/', '/Shop/%e7%a6%ae', '/shop/%e7%a6%ae', '/Shop/%E7%A6%AE', '/shop/%E7%A6%AE' ],
        YSCachePrefetch::rulePatterns( '/Shop/%e7%a6%ae/' ), 'Mixed-case rules add every escape and letter case form' );
    expect_same( [ '/a\\(b\\)c{\\:}d\\+\\{e\\}', '/a\\(b\\)c{\\:}d\\+\\{e\\}/' ], YSCachePrefetch::rulePatterns( '/a(b)c:d+{e}' ),
        'Pattern syntax is escaped; a colon is wrapped in a group so it does not end the protocol' );
    // 群組後面的 * 是修飾字：{\:}* 是「零個以上的冒號」，所以冒號後的萬用字元另外包成 {*}。
    expect_same( [ '/wiki/special{\\:}{*}' ], YSCachePrefetch::rulePatterns( '/wiki/special:*' ), 'A wildcard after a colon stays a wildcard' );
    expect_same( [ '/*{\\:}{*}' ], YSCachePrefetch::rulePatterns( '/*:*' ), 'A rule for paths with a colon does not cover every path' );
    // 含 ? 或 # 的規則比對不到任何頁面（YS CACHE 只以路徑比對），不加樣式。
    expect_same( [ [], [], [] ], [ YSCachePrefetch::rulePatterns( '/search?q=*' ), YSCachePrefetch::rulePatterns( '/page#top' ), YSCachePrefetch::rulePatterns( '/a(b)?c' ) ],
        'Rules with a query string or a fragment add no pattern' );

    // 路徑樣式轉成比對整個路徑的 JavaScript 正規式；遇到其他樣式語法時改成比對前綴（寧可多排除）。
    expect_same( '^\\/site\\/wp-.*\\.php$', YSCachePrefetch::regex( '/site/wp-*.php' ), 'A wildcard matches any characters' );
    expect_same( '^\\/site\\/a:b$', YSCachePrefetch::regex( '/site/a\\:b' ), 'An escaped character matches literally' );
    expect_same( '^\\/site\\/a:b\\/.*$', YSCachePrefetch::regex( '/site/a{\\:}b/*' ), 'A wrapped colon matches literally instead of falling back to a prefix' );
    expect_same( '^\\/site\\/wiki\\/special:.*$', YSCachePrefetch::regex( '/site/wiki/special{\\:}{*}' ), 'A wrapped wildcard after a colon is a wildcard' );
    expect_same( '^\\/site\\/product\\/', YSCachePrefetch::regex( '/site/product/:slug' ), 'A named group falls back to a prefix' );
    expect_same( '^\\/site\\/.*\\?', YSCachePrefetch::regex( '/site/*\\?(.+)' ), 'A query pattern falls back to a prefix (the script checks queries itself)' );
    expect_same( '^\\/site\\/a\\.b\\|c\\[d\\]$', YSCachePrefetch::regex( '/site/a.b|c[d]' ), 'Regular expression characters are literal' );

    // 推測載入的排除路徑（wp_speculation_rules_href_exclude_paths）：只在本機提供 HTML 時加上。
    $GLOBALS['settings'] = [ 'enabled' => true, 'prefetch' => true, 'exclude_paths' => "/members/*\n\n /secret \n" ];
    $GLOBALS['options'] = [ 'permalink_structure' => '/%postname%/', 'ys_ec_page_cart_id' => 31, 'ys_ec_page_dashboard_id' => 32,
        'ys_ec_page_thankyou_id' => 33, 'ys_ec_page_login_id' => 34, 'ys_ec_page_register_id' => 35 ];
    $GLOBALS['wc_pages'] = [ 'cart' => 21, 'checkout' => 22, 'myaccount' => 23 ];
    $GLOBALS['permalinks'] = [
        21 => 'https://example.test/site/cart/',
        22 => 'https://example.test/site/%e7%b5%90%e5%b8%b3/',
        23 => 'https://example.test/site/my-account/',
        31 => 'https://example.test/site/ys-cart/',
        32 => 'https://example.test/site/',                    // 首頁：不排除整個網站
        33 => 'https://example.test/site/?page_id=33',         // 沒有固定網址
        34 => 'https://example.test/elsewhere/login/',         // 不在網站位址底下
        35 => 'https://example.test/site/member/register/',
    ];
    $GLOBALS['ys_cart_active'] = true;
    $feeds = [ '/feed/*', '/feed', '/*/feed/*', '/*/feed' ];
    $local = [ '/core/*', '/*\\?(.+)', '/refer/*', '/go/*', '/recommend/*', '/recommends/*', ...$feeds,
        '/members/*', '/members', '/secret', '/secret/',
        '/cart', '/cart/*', '/%e7%b5%90%e5%b8%b3', '/%e7%b5%90%e5%b8%b3/*', '/%E7%B5%90%E5%B8%B3', '/%E7%B5%90%E5%B8%B3/*', '/my-account', '/my-account/*',
        '/ys-cart', '/ys-cart/*', '/member/register', '/member/register/*', '/wp/wp-login.php', '/wp/wp-login.php/*' ];
    expect_same( $local, YSCachePrefetch::excludeUncached( [ '/core/*' ] ),
        'Query strings, affiliate redirects, feeds, never-cached paths, shop private pages and the login page are excluded' );
    $GLOBALS['ys_cart_active'] = false;
    $GLOBALS['login_url'] = 'https://example.test/site/login/?redirect_to=x';
    expect_same( array_values( array_diff( $local, [ '/ys-cart', '/ys-cart/*', '/member/register', '/member/register/*', '/wp/wp-login.php', '/wp/wp-login.php/*' ] ) ),
        YSCachePrefetch::excludeUncached( [ '/core/*' ] ), 'YS CART pages only while YS CART is active, and no login page with a query' );
    $GLOBALS['login_url'] = 'https://example.test/site/secure-login/';
    $GLOBALS['wc_pages'] = [];
    $custom = [ '/*\\?(.+)', '/refer/*', '/go/*', '/recommend/*', '/recommends/*', ...$feeds, '/members/*', '/members', '/secret', '/secret/', '/secure-login', '/secure-login/*' ];
    // 前面的篩選器回傳單一字串：與 WordPress 核心的 (array) 轉型相同，當成一條路徑保留；其他型別的值換成空清單。
    expect_same( [ '/legacy/*', ...$custom ], YSCachePrefetch::excludeUncached( '/legacy/*' ), 'A custom login page is excluded and a single path from a filter is kept' );
    expect_same( $custom, YSCachePrefetch::excludeUncached( 42 ), 'A bad filter value is replaced' );
    // 網站自訂的 feed 前綴（$wp_rewrite->feed_base）。
    $GLOBALS['wp_rewrite'] = (object) [ 'feed_base' => 'rss' ];
    expect_same( [ '/rss/*', '/rss', '/*/rss/*', '/*/rss' ], array_values( array_intersect( YSCachePrefetch::excludeUncached( [] ), [ '/rss/*', '/rss', '/*/rss/*', '/*/rss', '/feed/*' ] ) ),
        'Feeds follow the feed base of the site' );
    unset( $GLOBALS['wp_rewrite'] );
    $GLOBALS['settings']['exclude_paths'] = implode( "\n", array_map( static fn ( int $n ): string => '/r' . $n . '/*', range( 1, 31 ) ) );
    $many = YSCachePrefetch::excludeUncached( [] );
    expect_same( [ true, false ], [ in_array( '/r30', $many, true ), in_array( '/r31', $many, true ) ], 'Only the first 30 never-cached rules travel with every page' );
    // 含 ? 或 # 的規則比對不到頁面，不占 30 條的名額。
    // regex: 開頭的規則寫不成這裡的樣式，同樣不占名額。
    $GLOBALS['settings']['exclude_paths'] = "/search?q=*\n/page#top\nregex:/(news|event)/[0-9]+\n" . $GLOBALS['settings']['exclude_paths'];
    $many = YSCachePrefetch::excludeUncached( [] );
    expect_same( [ true, false ], [ in_array( '/r30', $many, true ), in_array( '/r31', $many, true ) ], 'Rules with ? or # do not take any of the 30 places' );
    $GLOBALS['settings'] = [ 'enabled' => true, 'delegated' => true, 'prefetch' => true, 'exclude_paths' => '/members/*' ];
    expect_same( [ '/core/*' ], YSCachePrefetch::excludeUncached( [ '/core/*' ] ), 'Nothing is added when YS CACHE does not serve the HTML' );
    $GLOBALS['settings'] = [ 'enabled' => false, 'prefetch' => true ];
    expect_same( [], YSCachePrefetch::excludeUncached( [] ), 'Nothing is added while the cache is off' );
    unset( $GLOBALS['login_url'] );

    // 備援腳本的設定：網站位址的路徑、與 WordPress 相同的內建排除（以 WordPress 安裝目錄與網站位址為準）、篩選器的路徑接上網站位址。
    $GLOBALS['settings'] = [ 'enabled' => true, 'prefetch' => true, 'exclude_paths' => '/members/*' ];
    $GLOBALS['wc_pages'] = [ 'cart' => 21 ];
    $GLOBALS['ys_cart_active'] = false;
    $GLOBALS['filters']['wp_speculation_rules_href_exclude_paths'] = [
        static fn ( array $paths ): array => array_merge( $paths, [ '/site/already-prefixed/*', 'no-slash', 7, '' ] ),
        [ YSCachePrefetch::class, 'excludeUncached' ],
    ];
    $config = YSCachePrefetch::config();
    expect_same( [ 'home' => '/site/', 'delay' => 100, 'rate' => 3 ], [ 'home' => $config['home'], 'delay' => $config['delay'], 'rate' => $config['rate'] ], 'The script settings' );
    expect_same( [
        '^\\/site\\/wp\\/wp-.*\\.php$', '^\\/site\\/wp\\/wp-admin\\/.*$', '^\\/site\\/wp-content\\/uploads\\/.*$', '^\\/site\\/wp-content\\/.*$',
        '^\\/site\\/wp-content\\/plugins\\/.*$', '^\\/site\\/wp-content\\/themes\\/parent\\/.*$', '^\\/site\\/wp-content\\/themes\\/child\\/.*$',
        '^\\/site\\/already-prefixed\\/.*$', '^\\/site\\/no-slash$', '^\\/site\\/.*\\?', '^\\/site\\/refer\\/.*$', '^\\/site\\/go\\/.*$', '^\\/site\\/recommend\\/.*$',
        '^\\/site\\/recommends\\/.*$', '^\\/site\\/feed\\/.*$', '^\\/site\\/feed$', '^\\/site\\/.*\\/feed\\/.*$', '^\\/site\\/.*\\/feed$',
        '^\\/site\\/members\\/.*$', '^\\/site\\/members$', '^\\/site\\/cart$', '^\\/site\\/cart\\/.*$',
        '^\\/site\\/wp\\/wp-login\\.php$', '^\\/site\\/wp\\/wp-login\\.php\\/.*$',
    ], $config['exclude'], 'The script excludes what WordPress speculative loading excludes' );

    // 頁尾的備援腳本：設定開啟、提前快取運作、訪客未登入、網站使用固定網址，而且推測載入沒有被關閉時才印出。
    $GLOBALS['early_active'] = true;
    $print = static function (): array {
        $GLOBALS['printed'] = [];
        YSCachePrefetch::printFallback();
        return $GLOBALS['printed'];
    };
    $printed = $print();
    expect_same( 1, count( $printed ), 'The fallback script is printed for visitors' );
    expect_same( [ 'id' => 'ys-cache-prefetch' ], $printed[0][1], 'The fallback script has its own id' );
    expect_same( true, str_starts_with( $printed[0][0], '(function (c) {' ) && str_ends_with( $printed[0][0], '});' ), 'The script calls itself with its settings' );
    $GLOBALS['filters']['wp_speculation_rules_href_exclude_paths'][] = static fn ( array $paths ): array => array_merge( $paths, [ '/</script><b>&x' ] );
    $printed = $print();
    expect_same( [ false, false, true, true ], [ str_contains( $printed[0][0], '</script>' ), str_contains( $printed[0][0], '&x' ),
        str_contains( $printed[0][0], '\\u003C' ), str_contains( $printed[0][0], '\\u0026' ) ], 'Settings cannot close the script element' );
    array_pop( $GLOBALS['filters']['wp_speculation_rules_href_exclude_paths'] );
    foreach ( [ 'admin' => 'the dashboard', 'logged_in' => 'logged-in users', 'feed' => 'feeds', 'embed' => 'embeds' ] as $flag => $label ) {
        $GLOBALS[ $flag ] = true;
        expect_same( [], $print(), 'No fallback script for ' . $label );
        unset( $GLOBALS[ $flag ] );
    }
    $GLOBALS['options']['permalink_structure'] = '';
    expect_same( [], $print(), 'No fallback script without pretty permalinks (WordPress does not speculate either)' );
    $GLOBALS['options']['permalink_structure'] = '/%postname%/';
    $GLOBALS['early_active'] = false;
    expect_same( [], $print(), 'No fallback script while the early cache is not running' );
    $GLOBALS['early_active'] = true;
    $GLOBALS['settings']['prefetch'] = false;
    expect_same( [], $print(), 'No fallback script while the setting is off' );
    $GLOBALS['settings']['prefetch'] = true;
    $GLOBALS['speculation'] = null;
    expect_same( [], $print(), 'No fallback script when speculative loading is turned off' );
    unset( $GLOBALS['speculation'] );
    expect_same( 1, count( $print() ), 'The fallback script returns once the conditions hold' );
    expect_same( '', YSCachePrefetch::script( [ 'bad' => "\xff" ] ), 'Settings that cannot become JSON print nothing' );

    // 腳本本身：有 Node.js 時以模擬的瀏覽器執行（停留延遲、每秒上限、排除條件、原生推測規則存在時不動作）。
    $node = getenv( 'NODE_BINARY' ) ?: '';
    if ( $node === '' ) {
        foreach ( explode( PATH_SEPARATOR, (string) getenv( 'PATH' ) ) as $directory ) {
            foreach ( [ 'node', 'node.exe' ] as $name ) {
                if ( $node === '' && $directory !== '' && is_file( $directory . DIRECTORY_SEPARATOR . $name ) ) {
                    $node = $directory . DIRECTORY_SEPARATOR . $name;
                }
            }
        }
    }
    if ( $node === '' && is_file( 'C:\\Program Files\\nodejs\\node.exe' ) ) {
        $node = 'C:\\Program Files\\nodejs\\node.exe';
    }
    if ( $node === '' ) {
        echo "Prefetch checks passed (script behavior skipped: Node.js unavailable).\n";
        exit( 0 );
    }
    $workspace = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-prefetch-' . getmypid();
    @mkdir( $workspace );
    $config = [ 'home' => '/site/', 'exclude' => [ '^\\/site\\/cart\\/.*$', '^\\/site\\/cart$', '^\\/site\\/商品\\/.*$', '^\\/site\\/wp-content\\/.*$', '(' ], 'delay' => 100, 'rate' => 3 ];
    file_put_contents( $workspace . '/script.js', YSCachePrefetch::script( $config ) );
    file_put_contents( $workspace . '/harness.js', <<<'JS'
'use strict';
const vm = require('vm');
const fs = require('fs');
const source = fs.readFileSync(process.argv[2], 'utf8');
let failures = 0;
function check(condition, label) {
	if (!condition) {
		failures++;
		console.error('FAIL ' + label);
	}
}
function browser(options) {
	options = Object.assign({ prefetch: true, native: false, rules: false, connection: null }, options);
	let clock = 1000000, timers = [], nextId = 1;
	const handlers = {}, appended = [];
	const location = { href: 'https://example.test/site/current/', origin: 'https://example.test', pathname: '/site/current/' };
	const document = {
		createElement(tag) {
			return { tagName: tag, rel: '', href: '', relList: { supports: (type) => options.prefetch && type === 'prefetch' } };
		},
		addEventListener(type, handler) { handlers[type] = handler; },
		querySelector(selector) { return selector === 'script[type="speculationrules"]' && options.rules ? {} : null; },
		head: { appendChild(element) { appended.push(element.rel + ' ' + element.href); } },
	};
	const sandbox = {
		document, location, URL,
		navigator: { connection: options.connection },
		setTimeout(fn, ms) { const id = nextId++; timers.push({ id, fn, at: clock + ms }); return id; },
		clearTimeout(id) { timers = timers.filter((t) => t.id !== id); },
		Date: { now: () => clock },
	};
	sandbox.window = { URL, HTMLScriptElement: { supports: (type) => options.native && type === 'speculationrules' } };
	vm.runInNewContext(source, sandbox);
	function link(href, extra) {
		extra = extra || {};
		const a = {
			href: new URL(href, location.href).href,
			getAttribute: (name) => (name === 'rel' ? extra.rel || null : null),
			hasAttribute: (name) => name === 'download' && !!extra.download,
			closest: (selector) => (selector === 'a[href]' ? a : selector === '.no-prefetch' && extra.noPrefetch ? a : null),
			contains: (element) => element === a || (element && element.parent === a),
		};
		a.child = { parent: a, closest: (selector) => (selector === 'a[href]' ? a : null) };
		return a;
	}
	return {
		handlers, appended, link,
		fire(type, target, related) { if (handlers[type]) handlers[type]({ target, relatedTarget: related || null }); },
		advance(ms) {
			clock += ms;
			const due = timers.filter((t) => t.at <= clock);
			timers = timers.filter((t) => t.at > clock);
			due.forEach((t) => t.fn());
		},
	};
}
const plain = { closest: () => null };

let b = browser({ prefetch: false });
check(Object.keys(b.handlers).length === 0, 'A browser without <link rel="prefetch"> gets no listeners');
b = browser({ connection: { saveData: true } });
check(Object.keys(b.handlers).length === 0, 'Data saver turns the script off');
b = browser({ connection: { effectiveType: 'slow-2g' } });
check(Object.keys(b.handlers).length === 0, 'A 2G connection turns the script off');

b = browser({ native: true, rules: true });
let a = b.link('/site/shop/');
b.fire('mouseover', a); b.advance(200); b.fire('mousedown', a);
check(b.appended.length === 0, 'Browsers with speculation rules on the page leave prefetching to WordPress');
b = browser({ native: true, rules: false });
a = b.link('/site/shop/');
b.fire('mouseover', a); b.advance(100);
check(b.appended.length === 1, 'Without speculation rules on the page the script prefetches even in Chrome');

b = browser();
a = b.link('/site/shop/');
b.fire('mouseover', a); b.advance(99);
check(b.appended.length === 0, 'Nothing before the hover delay');
b.fire('mouseover', a.child); b.advance(1);
check(b.appended.join() === 'prefetch https://example.test/site/shop/', 'Hovering a link prefetches it after 100 ms, also while moving inside it');
b.fire('mouseover', a); b.advance(200); b.fire('mousedown', a);
check(b.appended.length === 1, 'A link is prefetched once');

b = browser();
a = b.link('/site/about/#team');
b.fire('mouseover', a); b.advance(50); b.fire('mouseout', a, a.child); b.advance(50);
check(b.appended.join() === 'prefetch https://example.test/site/about/', 'Moving inside the link keeps the timer; the fragment is dropped');
b = browser();
a = b.link('/site/about/');
b.fire('mouseover', a); b.advance(50); b.fire('mouseout', a, plain); b.advance(100);
check(b.appended.length === 0, 'Leaving the link before the delay cancels the prefetch');
b.fire('mouseover', plain); b.fire('mouseover', a); b.advance(100);
check(b.appended.length === 1, 'Hovering again prefetches it');

b = browser();
for (const path of ['/site/p1/', '/site/p2/', '/site/p3/', '/site/p4/']) {
	const link = b.link(path);
	b.fire('mouseover', link); b.advance(100); b.fire('mouseout', link, plain);
}
check(b.appended.length === 3, 'Hover prefetches are limited to 3 per second');
b.advance(1000);
a = b.link('/site/p5/');
b.fire('mouseover', a); b.advance(100);
check(b.appended.length === 4, 'The limit resets after a second');
a = b.link('/site/p6/');
b.fire('mousedown', a);
b.fire('touchstart', b.link('/site/p7/'));
check(b.appended.length === 6, 'Pressing or touching a link prefetches it at once, outside the hover limit');

const skipped = {
	'/site/shop/?orderby=price': {}, 'https://other.test/site/x/': {}, '/site/current/': {}, '/other/': {}, '/site/file.pdf': {},
	'/site/shop/feed.xml': {}, '/site/nofollow/': { rel: 'external nofollow' }, '/site/download/': { download: true },
	'/site/opt-out/': { noPrefetch: true }, '/site/cart/': {}, '/site/cart': {}, '/site/CART/item/': {}, '/site/%E5%95%86%E5%93%81/x/': {},
	'/site/%e5%95%86%e5%93%81/y/': {}, '/site/wp-content/uploads/a/': {}, 'mailto:a@example.test': {},
};
b = browser();
for (const href of Object.keys(skipped)) {
	const link = b.link(href, skipped[href]);
	b.fire('mouseover', link); b.advance(100); b.fire('mouseout', link, plain); b.fire('mousedown', link);
	b.advance(1000);
}
check(b.appended.length === 0, 'Excluded links are never prefetched: ' + b.appended.join(', '));
for (const href of ['/site/page.html', '/site', '/site/cartoon/', '/site/%E5%95%86/x/']) {
	b.fire('mousedown', b.link(href));
}
check(b.appended.join() === ['/site/page.html', '/site', '/site/cartoon/', '/site/%E5%95%86/x/'].map((p) => 'prefetch https://example.test' + p).join(),
	'HTML files, the home page and paths that only start like an exclusion are prefetched: ' + b.appended.join(', '));

if (failures) process.exit(1);
console.log('Prefetch script checks passed.');
JS );
    $output = [];
    exec( escapeshellarg( $node ) . ' ' . escapeshellarg( $workspace . '/harness.js' ) . ' ' . escapeshellarg( $workspace . '/script.js' ) . ' 2>&1', $output, $code );

    // 推測規則的路徑樣式由瀏覽器以 URLPattern 解析：一條無效，Chrome 就丟掉 WordPress 的整條推測規則。Node.js 有 URLPattern 時
    // （24 起），照 WordPress 的寫法（WP_URL_Pattern_Prefixer）接上網站位址後逐條解析，並確認原文、大寫與小寫編碼的連結都被排除。
    $GLOBALS['settings'] = [ 'enabled' => true, 'prefetch' => true, 'exclude_paths' => "/wiki/Special:Random\n/%e5%95%86/*\n/商品/*\n/a(b)c+d{e}/\n/Gift/%e7%a6%ae/*\n"
        . "/talk/*:*\n/w/Special:*\n/search?q=*\n/page#top" ];
    $GLOBALS['wc_pages'] = [ 'cart' => 21, 'checkout' => 22 ];
    file_put_contents( $workspace . '/patterns.json', (string) json_encode( [
        'patterns' => YSCachePrefetch::excludeUncached( [] ),
        'excluded' => [ '/site/wiki/Special:Random', '/site/wiki/Special:Random/', '/site/%e5%95%86/x/', '/site/%E5%95%86/x/', '/site/商/x/', '/site/商品/',
            '/site/%e5%95%86%e5%93%81/y/', '/site/結帳/', '/site/%e7%b5%90%e5%b8%b3/', '/site/%E7%B5%90%E5%B8%B3/step/', '/site/cart/', '/site/feed/', '/site/feed/atom/',
            '/site/category/news/feed/', '/site/comments/feed/', '/site/refer/x/', '/site/shop/?orderby=price', '/site/wp/wp-login.php',
            '/site/Gift/禮/x/', '/site/gift/禮/', '/site/gift/%e7%a6%ae/x/', '/site/talk/a:b', '/site/w/Special:Search' ],
        'allowed' => [ '/site/', '/site/shop/', '/site/wiki/', '/site/feed-guide/', '/site/商店/', '/site/cartoon/', '/site/gift/', '/site/talk/shop/', '/site/w/Special',
            '/site/search', '/site/page' ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
    file_put_contents( $workspace . '/urlpattern.js', <<<'JS'
'use strict';
const data = JSON.parse(require('fs').readFileSync(process.argv[2], 'utf8'));
if (typeof URLPattern !== 'function') {
	console.log('URLPattern unavailable');
	process.exit(0);
}
let failures = 0;
const patterns = [];
for (const pattern of data.patterns) {
	try {
		patterns.push(new URLPattern('/site/' + pattern.replace(/^\/+/, ''), 'https://example.test/'));
	} catch (e) {
		failures++;
		console.error('FAIL invalid pattern ' + pattern);
	}
}
const excluded = (path) => patterns.some((pattern) => pattern.test('https://example.test' + path));
for (const path of data.excluded) if (!excluded(path)) { failures++; console.error('FAIL not excluded ' + path); }
for (const path of data.allowed) if (excluded(path)) { failures++; console.error('FAIL excluded ' + path); }
if (failures) process.exit(1);
console.log('URLPattern checks passed.');
JS );
    $patternOutput = [];
    exec( escapeshellarg( $node ) . ' ' . escapeshellarg( $workspace . '/urlpattern.js' ) . ' ' . escapeshellarg( $workspace . '/patterns.json' ) . ' 2>&1', $patternOutput, $patternCode );
    foreach ( [ 'script.js', 'harness.js', 'patterns.json', 'urlpattern.js' ] as $file ) {
        @unlink( $workspace . '/' . $file );
    }
    @rmdir( $workspace );
    if ( $code !== 0 ) {
        fwrite( STDERR, implode( "\n", $output ) . "\n" );
        throw new RuntimeException( 'The prefetch script failed in Node.js.' );
    }
    if ( $patternCode !== 0 ) {
        fwrite( STDERR, implode( "\n", $patternOutput ) . "\n" );
        throw new RuntimeException( 'The speculation rule patterns failed in URLPattern.' );
    }
    echo 'Prefetch checks passed' . ( str_contains( implode( "\n", $patternOutput ), 'unavailable' ) ? ' (URLPattern skipped: needs Node.js 24)' : '' ) . ".\n";
}
