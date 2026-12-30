<?php

use YangSheep\Cache\YSCacheEarlyRequest as Request;
use YangSheep\Cache\YSCacheEarlyStore as Store;

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

function expect_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
    }
}

define( 'ABSPATH', sys_get_temp_dir() . '/ys-cache-request-test/' );
require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
require dirname( __DIR__ ) . '/src/YSCacheEarlyRequest.php';

$host = 'store.example.test';
$config = [ 'host' => $host ];
$desktop = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/148.0.0.0 Safari/537.36';
$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';
$request = [
    'REQUEST_METHOD' => 'GET',
    'HTTPS' => 'on',
    'HTTP_HOST' => $host,
    'REQUEST_URI' => '/product-category/soap/',
    'HTTP_USER_AGENT' => $desktop,
    'HTTP_ACCEPT' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    'HTTP_ACCEPT_LANGUAGE' => 'zh-TW,zh;q=0.9,en-US;q=0.8',
];
$hit = static fn ( array $server, array $cookies = [], ?array $settings = null ) => Request::evaluate( $server, $cookies, $settings ?? $config );

// 一般訪客、重新整理與條件請求都可命中。
expect_same( [ 'path' => '/product-category/soap/', 'variant' => 'd' ], $hit( $request ), 'Serve a clean category request' );
expect_same( 'd', $hit( array_replace( $request, [ 'REQUEST_METHOD' => 'HEAD' ] ) )['variant'] ?? null, 'Serve HEAD' );
foreach ( [
    [ 'HTTP_CACHE_CONTROL' => 'max-age=0' ],
    [ 'HTTP_PRAGMA' => 'no-cache', 'HTTP_CACHE_CONTROL' => 'no-cache' ],
    [ 'HTTP_IF_NONE_MATCH' => '"abc"' ],
    [ 'HTTP_IF_MODIFIED_SINCE' => 'Tue, 24 Nov 2026 10:00:00 GMT' ],
    [ 'HTTP_REFERER' => 'https://www.google.com/' ],
    [ 'HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_SEC_FETCH_USER' => '?1' ],
    [ 'HTTP_SEC_PURPOSE' => 'prefetch' ],
    [ 'HTTP_X_REQUESTED_WITH' => 'jp.naver.line.android' ],
    [ 'HTTP_X_REQUESTED_WITH' => 'com.facebook.katana' ],
    [ 'HTTP_ACCEPT' => '' ],
    [ 'REQUEST_URI' => '/product-category/soap/?' ],
] as $override ) {
    expect_same( true, is_array( $hit( array_replace( $request, $override ) ) ), 'Serve reloads, referrals, prefetch and in-app browsers: ' . json_encode( $override ) );
}

// 追蹤參數不影響快取鍵：命中時送出乾淨網址的副本；未命中時讀取器依 strip 拿掉這些原始段落再交給 WordPress，
// 存進去的是乾淨網址的渲染。其他參數一律交給 WordPress。
foreach ( [
    '?utm_source=fb&utm_medium=cpc' => [ 'utm_source=fb', 'utm_medium=cpc' ],
    '?fbclid=IwAR0abc' => [ 'fbclid=IwAR0abc' ],
    '?gclid=Cj0K&gbraid=1' => [ 'gclid=Cj0K', 'gbraid=1' ],
    '?srsltid=AfmBOo' => [ 'srsltid=AfmBOo' ],
    '?mibextid=Zxz2cZ' => [ 'mibextid=Zxz2cZ' ],
    '?UTM_Campaign=x' => [ 'UTM_Campaign=x' ],
    '?ttclid=1&_gl=1*abc' => [ 'ttclid=1', '_gl=1*abc' ],
    '?&utm_source=a+b&' => [ 'utm_source=a+b' ],
    '?utm%5Fsource=x' => [ 'utm%5Fsource=x' ],
    // LINE 的 App 自己讀的參數：用外部瀏覽器打開連結。Yahoo! JAPAN 搜尋廣告自動加在網址後面的點擊編號。
    '?openExternalBrowser=1' => [ 'openExternalBrowser=1' ],
    '?openInAppBrowser=0&utm_source=line' => [ 'openInAppBrowser=0', 'utm_source=line' ],
    '?_ly_c=TPi1&_ly_r=a&_ly_rt=b&_ly_src=c' => [ '_ly_c=TPi1', '_ly_r=a', '_ly_rt=b', '_ly_src=c' ],
] as $query => $strip ) {
    $tracked = $hit( array_replace( $request, [ 'REQUEST_URI' => '/product/starset/' . $query ] ) );
    // 前後的空段落一起標記，讀取器交回 WordPress 前連同追蹤參數一起拿掉。
    $tidy = str_contains( $query, '?&' ) || str_ends_with( $query, '&' ) ? [ 'tidy' => true ] : [];
    expect_same( [ 'path' => '/product/starset/', 'variant' => 'd', 'strip' => $strip ] + $tidy, $tracked, 'Map tracking parameters onto the clean page: ' . $query );
}
foreach ( [ '?add-to-cart=12', '?orderby=price', '?s=soap', '?utm_source=fb&page=2', '?preview=true', '?p=12', '?wc-ajax=get_refreshed_fragments', '?ys_cache_pixel=script',
    '?product=abc', '?utm.source=x', '?utm source=x' ] as $query ) {
    expect_same( 'query', $hit( array_replace( $request, [ 'REQUEST_URI' => '/product/starset/' . $query ] ) ), 'Bypass functional query strings: ' . $query );
}
expect_same( [ 'campaign_ref=x' ], $hit( array_replace( $request, [ 'REQUEST_URI' => '/?campaign_ref=x' ] ), [], $config + [ 'ignore_params' => [ 'campaign_ref' ] ] )['strip'] ?? null, 'Honor configured extra ignored parameters' );

// 另外快取的參數（YS CART 的 product、ys_ec_cat、ys_ec_page 與設定的參數）：依參數值各存一份。
// 鍵與 PHP 填入 $_GET 的解碼方式相同（+ 是空白、%XX 不分大小寫），依名稱排序、值重新編碼成小寫十六進位。
$queryConfig = $config + [ 'cache_query' => [ 'product', 'ys_ec_cat', 'ys_ec_page', 'color' ] ];
$variantOf = static fn ( string $uri, ?array $settings = null ) => $hit( array_replace( $request, [ 'REQUEST_URI' => $uri ] ), [], $settings ?? $queryConfig );
expect_same( [ 'path' => '/shop/', 'variant' => 'd', 'query' => 'product=abc-soap' ], $variantOf( '/shop/?product=abc-soap' ), 'Cache a YS CART product link per value' );
foreach ( [ '/shop/?product=%E6%89%8B%E5%B7%A5%E7%9A%82', '/shop/?product=%e6%89%8b%e5%b7%a5%e7%9a%82', "/shop/?product=\u{624B}\u{5DE5}\u{7682}" ] as $uri ) {
    expect_same( 'product=%e6%89%8b%e5%b7%a5%e7%9a%82', $variantOf( $uri )['query'] ?? null, 'Every spelling PHP decodes to the same value shares one key: ' . $uri );
}
expect_same( 'product=a%20b', $variantOf( '/shop/?product=a+b' )['query'] ?? null, 'A plus sign is a space, as in $_GET' );
expect_same( 'product=a%20b', $variantOf( '/shop/?product=a%20b' )['query'] ?? null, 'An encoded space shares the key' );
expect_same( 'ys_ec_cat=soap&ys_ec_page=2', $variantOf( '/shop/?ys_ec_page=2&ys_ec_cat=soap' )['query'] ?? null, 'Sort parameters by name' );
expect_same( 'ys_ec_cat=soap&ys_ec_page=2', $variantOf( '/shop/?&ys_ec_cat=soap&&ys_ec_page=2&' )['query'] ?? null, 'Ignore empty segments' );
expect_same( 'product=', $variantOf( '/shop/?product' )['query'] ?? null, 'A bare name is an empty value' );
// 名稱或值把英數字與 - . _ ~ 編碼的寫法是別名：已有的副本照常送出，未命中時原樣交給 WordPress、不寫入
// （WordPress 會把渲染時的網址印進頁面，例如 hreflang）。
foreach ( [ '/shop/?%70roduct=abc' => 'product=abc', '/shop/?product=abc%2Dsoap' => 'product=abc-soap', '/shop/?product=%61bc' => 'product=abc',
    '/shop/?color=%72ed' => 'color=red', '/shop/?product=abc%2esoap' => 'product=abc.soap', '/shop/?product=a%5Fb' => 'product=a_b',
    '/shop/?product=a%7eb' => 'product=a~b', '/shop/?product=a%30' => 'product=a0', '/shop/?ys_ec_cat=soap&ys_ec_page=%32' => 'ys_ec_cat=soap&ys_ec_page=2' ] as $uri => $key ) {
    expect_same( [ 'path' => '/shop/', 'variant' => 'd', 'query' => $key, 'alias' => true ], $variantOf( $uri ), 'Serve an encoded alias from the canonical key: ' . $uri );
}
expect_same( false, isset( $variantOf( '/shop/?product=abc&utm_source=x' )['alias'] ), 'A plain spelling is not an alias' );
// 瀏覽器與表單產生的寫法照常快取：十六進位大小寫、以 + 表示空白、未編碼的保留字元。
expect_same( 'color=a%2fb%3ac', $variantOf( '/shop/?color=a/b:c' )['query'] ?? null, 'Accept reserved characters left unencoded' );
expect_same( 'color=a%2fb', $variantOf( '/shop/?color=a%2Fb' )['query'] ?? null, 'Accept encoded reserved characters' );
// 空段落（? 後面是空的也算）不影響內容：標記起來，讀取器交回 WordPress 前一起拿掉。
expect_same( true, $variantOf( '/shop/?&ys_ec_cat=soap&&ys_ec_page=2&' )['tidy'] ?? null, 'Mark empty segments for the reader to tidy' );
expect_same( [ 'path' => '/shop/', 'variant' => 'd', 'tidy' => true ], $variantOf( '/shop/?' ), 'A bare question mark is tidied away' );
expect_same( [ 'path' => '/shop/', 'variant' => 'd', 'strip' => [ 'fbclid=x' ], 'tidy' => true ], $variantOf( '/shop/?&fbclid=x' ), 'An ad click appended after an empty question mark' );
expect_same( false, isset( $variantOf( '/shop/?product=abc' )['tidy'] ), 'A tidy query needs no tidying' );
expect_same( [ 'path' => '/shop/', 'variant' => 'd', 'query' => 'product=abc', 'strip' => [ 'utm_source=fb', 'fbclid=x' ] ], $variantOf( '/shop/?utm_source=fb&product=abc&fbclid=x' ), 'Strip tracking parameters around a cached parameter' );
expect_same( 'product=abc', $variantOf( '/shop/?product=abc', $queryConfig + [ 'ignore_params' => [ 'product' ] ] )['query'] ?? null, 'A cached parameter wins over the same ignored name' );
foreach ( [
    '/shop/?product=a&product=b' => 'A repeated parameter (PHP keeps the last one)',
    '/shop/?product=a&orderby=price' => 'Any other parameter',
    '/shop/?Product=a' => 'Names are case-sensitive in $_GET',
    '/shop/?product[]=a' => 'Array syntax',
    '/shop/?product%5B%5D=a' => 'Encoded array syntax',
    '/shop/?product=%ff' => 'Invalid UTF-8',
    '/shop/?product=a%0Ab' => 'Control characters',
    '/shop/?product=' . str_repeat( 'a', 513 ) => 'Values over 512 bytes',
    '/shop/?product=' . str_repeat( '%e6%89%8b', 120 ) => 'Canonical queries over the store limit',
] as $uri => $reason ) {
    expect_same( 'query', $variantOf( $uri ), 'Bypass: ' . $reason );
}
expect_same( 'query', $variantOf( '/shop/?x=' . str_repeat( 'a', 4100 ) ), 'Bypass oversized query strings' );
// 數百個追蹤參數只會讓寫入端的檢查變慢：超過上限就整個交給 WordPress。
expect_same( Request::MAX_STRIPPED, count( $variantOf( '/shop/?' . implode( '&', array_fill( 0, Request::MAX_STRIPPED, '_ga=1' ) ) )['strip'] ?? [] ), 'Strip up to the limit of tracking segments' );
expect_same( 'query', $variantOf( '/shop/?' . implode( '&', array_fill( 0, Request::MAX_STRIPPED + 1, '_ga=1' ) ) ), 'Bypass requests with more tracking segments than the limit' );

// 搜尋結果（cache_search）：有搜尋字詞的網址依字詞各存一份，WooCommerce 與 Blocksy 的搜尋表單另外帶內容類型。沒有開啟時照舊交給 WordPress。
$searchConfig = $queryConfig + [ 'cache_search' => true ];
foreach ( [ '/?s=soap' => 's=soap', '/?s=' => 's=', '/page/2/?s=soap' => 's=soap', '/?s=%E6%89%8B%E5%B7%A5+%E7%A6%AE%E7%9B%92' => 's=%e6%89%8b%e5%b7%a5%20%e7%a6%ae%e7%9b%92',
    '/?s=soap&post_type=product' => 'post_type=product&s=soap', '/?s=soap&ct_post_type=post%3Aproduct' => 'ct_post_type=post%3aproduct&s=soap',
    '/?s=soap&color=red' => 'color=red&s=soap' ] as $uri => $key ) {
    expect_same( $key, $variantOf( $uri, $searchConfig )['query'] ?? null, 'Cache each search on its own: ' . $uri );
    expect_same( 'query', $variantOf( $uri ), 'Leave searches to WordPress while the option is off: ' . $uri );
}
expect_same( [ 'utm_source=fb' ], $variantOf( '/?s=soap&utm_source=fb', $searchConfig )['strip'] ?? null, 'Strip tracking parameters from a search' );
// 網站自己列入「另外快取的查詢參數」的內容類型，沒有搜尋字詞也照舊快取。
expect_same( 'post_type=product', $variantOf( '/?post_type=product', [ 'cache_query' => [ 'post_type' ] ] + $searchConfig )['query'] ?? null, 'A content type that the site lists itself is still cached on its own' );
expect_same( true, $variantOf( '/?s=s%6Fap', $searchConfig )['alias'] ?? null, 'An encoded alias of a search is not stored' );
foreach ( [
    '/?post_type=product' => 'A content type without a search',
    '/?ct_post_type=post%3Aproduct' => 'A Blocksy content type without a search',
    '/?s=soap&s=oil' => 'A repeated search',
    '/?s[]=soap' => 'A search in array syntax',
    '/?S=soap' => 'Another name',
    '/?s=soap&orderby=price' => 'A search with any other parameter',
    '/?s=' . str_repeat( 'a', 513 ) => 'A search over 512 bytes',
] as $uri => $reason ) {
    expect_same( 'query', $variantOf( $uri, $searchConfig ), 'Bypass: ' . $reason );
}

// 只拿掉追蹤參數的原始段落，其他段落保留原本的順序與位元組。
expect_same( 'product=abc', Request::withoutSegments( 'utm_source=fb&product=abc&utm_medium=x', [ 'utm_source=fb', 'utm_medium=x' ] ), 'Remove tracking segments' );
expect_same( 'b=2&a=%41', Request::withoutSegments( 'b=2&utm_source=fb&a=%41', [ 'utm_source=fb' ] ), 'Keep the other segments untouched' );
expect_same( '', Request::withoutSegments( 'utm_source=fb&&utm_source=fb', [ 'utm_source=fb', 'utm_source=fb' ] ), 'Remove repeated segments one by one' );
expect_same( 'utm_source=fb', Request::withoutSegments( 'utm_source=fb&utm_source=fb', [ 'utm_source=fb' ] ), 'Remove only as many copies as listed' );

// 讀取器交回 WordPress 前拿掉追蹤參數：網址、伺服器回報的查詢字串、$_GET 與 $_REQUEST 一起改。
$server = [ 'REQUEST_URI' => '/shop/?utm_source=fb&product=abc&utm.medium=x', 'QUERY_STRING' => 'utm_source=fb&product=abc&utm.medium=x',
    'REDIRECT_QUERY_STRING' => 'utm_source=fb&product=abc&utm.medium=x', 'argv' => [ 'utm_source=fb&product=abc&utm.medium=x' ], 'argc' => 1 ];
$get = [ 'utm_source' => 'fb', 'product' => 'abc', 'utm_medium' => 'x' ];
$requestVars = $get + [ 'consent' => 'yes' ];
expect_same( 'utm_source=fb&utm.medium=x', Request::stripQuery( $server, $get, $requestVars, [ 'utm_source=fb', 'utm.medium=x' ] ), 'Report the stripped segments' );
expect_same( [ 'REQUEST_URI' => '/shop/?product=abc', 'QUERY_STRING' => 'product=abc', 'REDIRECT_QUERY_STRING' => 'product=abc', 'argv' => [ 'product=abc' ], 'argc' => 1 ], $server, 'Rewrite the request address' );
expect_same( [ [ 'product' => 'abc' ], [ 'consent' => 'yes', 'product' => 'abc' ] ], [ $get, $requestVars ], 'Remove the parameters, including PHP-mangled names, from $_GET and $_REQUEST' );
// PHP 遇到 max_input_vars（或巢狀層數上限）時，$_GET 會漏掉後面的參數：以拿掉追蹤參數後的查詢字串重建，保留的參數一定在。
$flood = implode( '&', array_fill( 0, 1000, '_kx' ) );
$server = [ 'REQUEST_URI' => '/shop/?' . $flood . '&product=abc', 'QUERY_STRING' => $flood . '&product=abc' ];
$get = [ '_kx' => '' ];
$requestVars = [ '_kx' => '', 'consent' => 'yes' ];
Request::stripQuery( $server, $get, $requestVars, array_fill( 0, 1000, '_kx' ) );
expect_same( [ '/shop/?product=abc', [ 'product' => 'abc' ], [ 'consent' => 'yes', 'product' => 'abc' ] ], [ $server['REQUEST_URI'], $get, $requestVars ],
    'Rebuild $_GET from the cleaned query when PHP dropped parameters past max_input_vars' );
// 讀取器只在這次渲染可能寫入時才拿掉追蹤參數：排除路徑、公開表單路徑、帶寫入端不接受的 cookie 或代理標頭不一致時原樣交給 WordPress。
$stripConfig = $config + [ 'never_store_paths' => [ '/landing/*', '/contact/', '/%E6%B4%BB%E5%8B%95/' ] ];
$tracked = array_replace( $request, [ 'REQUEST_URI' => '/sale/?utm_source=fb' ] );
expect_same( true, Request::strippable( $tracked, [], $stripConfig, '/sale/' ), 'Strip for a cookieless visitor on a storable path' );
expect_same( true, Request::strippable( $tracked, [ '_ga' => 'GA1.1.1.1', '_fbp' => 'fb.1', Request::EMPTY_CART_COOKIE => str_repeat( 'a', 32 ) ], $stripConfig, '/sale/' ), 'Strip with analytics cookies only' );
// PHP session cookie 的訪客也可能寫入（寫入端在輸出時確認渲染沒有開啟這個 session）。
expect_same( true, Request::strippable( $tracked, [ (string) ini_get( 'session.name' ) => 'abc', '_ga' => 'GA1.1.1.1' ], $stripConfig, '/sale/' ), 'Strip for a PHP session visitor' );
$sessionName = (string) ini_set( 'session.name', 'MYSESSID' );
expect_same( [ true, false ], [ Request::strippable( $tracked, [ 'MYSESSID' => 'abc' ], $stripConfig, '/sale/' ), Request::strippable( $tracked, [ $sessionName => 'abc' ], $stripConfig, '/sale/' ) ],
    'The session cookie has the name that PHP uses on this server' );
ini_set( 'session.name', $sessionName );
expect_same( true, Request::strippable( $tracked, [ 'woocommerce_geo_hash' => '84de8e2b14bb' ], $stripConfig, '/sale/' ), 'Strip for a visitor with the WooCommerce geolocation cookie' );
// 來源歸因與廣告標籤自己設的 cookie：YS CART 的 ys_ec_src_attr 與瀏覽器自己記的 ys_ec_src_attr_js（從外站或帶活動參數進站的每位訪客都有，
// 只在結帳時讀取）、TikTok 像素、LINE Tag。
$attribution = [ 'ys_ec_src_attr', 'ys_ec_src_attr_js', '_ttp', '_tt_enable_cookie', 'ttcsid', 'ttcsid_C4ABCDEFGH', 'ttclid', '__lt__cid', '__lt__sid.0a1b2c' ];
foreach ( $attribution as $name ) {
    expect_same( true, Request::strippable( $tracked, [ $name => 'x' ], $stripConfig, '/sale/' ), 'Strip for a visitor with the attribution cookie ' . $name );
}
foreach ( [
    'a consent cookie' => [ [ 'cookielawinfo-checkbox-analytics' => 'yes' ], '/sale/' ],
    'a PHP session cookie with another name' => [ [ 'MYSESSID' => 'abc' ], '/sale/' ],
    'a YS CART session' => [ [ 'ys_ec_session' => 'abc', Request::EMPTY_CART_COOKIE => str_repeat( 'a', 32 ) ], '/sale/' ],
    // YS CART 給 JavaScript 看的「購物車有商品」標記：帶著它的訪客可能有購物車，渲染的頁面不能給別人。
    'a YS CART cart mark' => [ [ 'ys_ec_cart_mark' => '1' ], '/sale/' ],
    'a YS CART cart mark of a subsite' => [ [ 'ys_ec_cart_mark_2' => '1' ], '/sale/' ],
    'an excluded path' => [ [], '/landing/' ],
    'an excluded child path' => [ [], '/landing/spring/' ],
    'a public form path' => [ [], '/contact/' ],
    'an excluded path written in Chinese' => [ [], '/%e6%b4%bb%e5%8b%95/' ],
    // 檔案的網址不寫入：PHP 送檔的程式照樣看到參數，也不必開補轉址參數的那一層（一次寫入的檔案會整份留在那一層）。
    'a download' => [ [], '/files/demo.zip' ],
    'a download with a trailing slash' => [ [], '/files/demo.mp4/' ],
    'a document' => [ [ '_ga' => 'GA1.1.1.1' ], '/files/catalog.pdf' ],
] as $label => [ $cookies, $path ] ) {
    expect_same( false, Request::strippable( $tracked, $cookies, $stripConfig, $path ), 'Leave the query alone with ' . $label );
}
expect_same( true, Request::strippable( $tracked, [], $stripConfig, '/landing-page/' ), 'Exclusions match whole path segments' );
expect_same( [ true, true ], [ Request::strippable( $tracked, [], $stripConfig, '/sale.html' ), Request::strippable( $tracked, [], $stripConfig, '/v2.0/' ) ],
    'Pages whose address has a dot are still cleaned' );
expect_same( false, Request::strippable( $tracked, [], $config, '/sale/' ), 'An older drop-in without never-store paths leaves the query alone' );
expect_same( false, Request::strippable( array_replace( $tracked, [ 'HTTP_X_FORWARDED_HOST' => 'evil.example' ] ), [], $stripConfig, '/sale/' ), 'Leave the query alone when proxy headers disagree' );
expect_same( true, Request::pathListed( [ '/活動/' ], '/%e6%b4%bb%e5%8b%95/' ), 'Match decoded paths like the writer' );
// 最外層的輸出緩衝只替寫入端可能存下的頁面開啟（讀取器實際開啟與否在 early-reader-http.php）。升級途中的舊版 drop-in 沒有排除清單：照常開啟。
$page = [ 'REQUEST_METHOD' => 'GET' ];
foreach ( [ '/sale/' => true, '/sale.html' => true, '/v2.0/' => true, '/landing/' => false, '/landing/a/' => false, '/%e6%b4%bb%e5%8b%95/' => false,
    '/files/demo.zip' => false, '/files/demo.zip/' => false, '/intro.mp4' => false ] as $path => $opens ) {
    expect_same( $opens, Request::storablePage( $page, $stripConfig, $path ), 'Buffer the output of ' . $path );
}
expect_same( true, Request::storablePage( $page, $config, '/landing/' ), 'An older drop-in without never-store paths opens the buffer' );
expect_same( false, Request::storablePage( [ 'REQUEST_METHOD' => 'HEAD' ], $stripConfig, '/sale/' ), 'A HEAD request is never stored' );
expect_same( false, Request::pathListed( [ '', '  ' ], '/sale/' ), 'Blank rules match nothing' );

// 寫入端：PHP 實際給的參數必須與快取鍵相同。
expect_same( true, Request::queryMatches( 'product=%e6%89%8b&ys_ec_page=2', [ 'product' => "\u{624B}", 'ys_ec_page' => '2', 'extra' => 'x' ] ), 'Accept $_GET that carries every cached parameter' );
expect_same( true, Request::queryMatches( '', [] ), 'Nothing to compare without a query' );
foreach ( [ 'missing' => [ 'ys_ec_page' => '2' ], 'different value' => [ 'product' => 'other', 'ys_ec_page' => '2' ], 'array value' => [ 'product' => [ "\u{624B}" ], 'ys_ec_page' => '2' ] ] as $label => $actual ) {
    expect_same( false, Request::queryMatches( 'product=%e6%89%8b&ys_ec_page=2', $actual ), 'Refuse $_GET with a ' . $label . ' cached parameter' );
}
$server = [ 'REQUEST_URI' => '/landing/?gclid=Cj0K', 'QUERY_STRING' => 'q=/landing/&gclid=Cj0K' ];
$get = [ 'q' => '/landing/', 'gclid' => 'Cj0K' ];
$requestVars = [ 'gclid' => 'from-a-cookie' ];
Request::stripQuery( $server, $get, $requestVars, [ 'gclid=Cj0K' ] );
expect_same( [ '/landing/', 'q=/landing/&gclid=Cj0K', [ 'q' => '/landing/' ], [ 'gclid' => 'from-a-cookie' ] ], [ $server['REQUEST_URI'], $server['QUERY_STRING'], $get, $requestVars ],
    'Leave a server query that differs from the URL (the writer then refuses) and $_REQUEST values that came from elsewhere' );
$untouched = [ 'REQUEST_URI' => '/plain/' ];
$noGet = [];
expect_same( '', Request::stripQuery( $untouched, $noGet, $noGet, [ 'utm_source=x' ] ), 'Nothing to strip without a query' );
// 空段落與追蹤參數一起拿掉；只有空段落時也整理網址，但沒有拿掉追蹤參數（回傳空字串，不補回轉址）。
foreach ( [
    'a bare question mark' => [ '/landing/?', '', [], '/landing/', '' ],
    'empty segments only' => [ '/landing/?&&', '&&', [], '/landing/', '' ],
    'empty segments around a cached parameter' => [ '/shop/?&product=abc&&', '&product=abc&&', [], '/shop/?product=abc', 'product=abc' ],
    'empty segments beside tracking' => [ '/shop/?product=abc&&fbclid=x&', 'product=abc&&fbclid=x&', [ 'fbclid=x' ], '/shop/?product=abc', 'product=abc' ],
] as $label => [ $uri, $query, $segments, $cleanUri, $cleanQuery ] ) {
    $server = [ 'REQUEST_URI' => $uri, 'QUERY_STRING' => $query ];
    parse_str( $query, $get );
    $requestVars = $get;
    $stripped = Request::stripQuery( $server, $get, $requestVars, $segments );
    parse_str( $cleanQuery, $cleanGet );
    expect_same( [ implode( '&', $segments ), $cleanUri, $cleanQuery, $cleanGet ], [ $stripped, $server['REQUEST_URI'], $server['QUERY_STRING'], $get ], 'Tidy ' . $label );
}
$server = [ 'REQUEST_URI' => '/shop/?product=abc', 'QUERY_STRING' => 'product=abc' ];
$get = [ 'product' => 'abc' ];
expect_same( [ '', '/shop/?product=abc' ], [ Request::stripQuery( $server, $get, $get, [] ), $server['REQUEST_URI'] ], 'Leave a tidy query untouched' );

// WordPress 轉址時補回拿掉的追蹤參數，只限本站網址。
foreach ( [
    [ 'https://store.example.test/shop/', 'https://store.example.test/shop/?utm_source=fb&fbclid=x' ],
    [ '/shop/', '/shop/?utm_source=fb&fbclid=x' ],
    [ 'https://STORE.example.test/shop/?product=abc#reviews', 'https://STORE.example.test/shop/?product=abc&utm_source=fb&fbclid=x#reviews' ],
    [ '/shop/?', '/shop/?utm_source=fb&fbclid=x' ],
    [ '/shop/?utm_source=fb', '/shop/?utm_source=fb&fbclid=x' ],
    [ 'https://elsewhere.example/', 'https://elsewhere.example/' ],
    [ '//elsewhere.example/', '//elsewhere.example/' ],
    [ 'javascript:alert(1)', 'javascript:alert(1)' ],
    [ '/shop/?fbclid=x&utm_source=fb', '/shop/?fbclid=x&utm_source=fb' ],
    // 目標網址自己帶著同名的參數（站方設定的轉址，或 wp_sanitize_redirect() 拿掉了值裡的字元）：以它為準，不重複加上。
    [ '/shop/?utm_source=promo', '/shop/?utm_source=promo&fbclid=x' ],
] as [ $location, $expected ] ) {
    expect_same( $expected, Request::restoreQuery( $location, 'utm_source=fb&fbclid=x', 'store.example.test' ), 'Restore tracking on redirects: ' . $location );
}
expect_same( '/shop/', Request::restoreQuery( '/shop/', '', 'store.example.test' ), 'Nothing to restore without stripped segments' );
expect_same( '/shop/?utm_term=a&utm_term=b', Request::restoreQuery( '/shop/', 'utm_term=a&utm_term=b', 'store.example.test' ), 'Restore a parameter that the visitor sent twice' );

// cookie 採排除清單：分析、session 與瀏覽紀錄 cookie 不影響送出。
$analytics = [ '_ga' => 'GA1.1.1.1', '_ga_ABC' => 'x', '_fbp' => 'fb.1', '_fbc' => 'fb.1.x', 'PHPSESSID' => 'abc', 'pbid' => 'x', 'pys_first_visit' => '1',
    'pysTrafficSource' => 'google.com', 'pys_landing_page' => 'x', 'sbjs_current' => 'x', '_gcl_au' => 'x', 'woocommerce_recently_viewed' => '12|13',
    'ys_ec_src_attr' => 'x', 'wp-settings-1' => 'x', 'cookielawinfo-checkbox' => 'yes' ];
expect_same( 'd', $hit( $request, $analytics )['variant'] ?? null, 'Ignore analytics, session and history cookies when serving' );
// WooCommerce session 保留約兩天，重開瀏覽器後兩個購物車 cookie 消失、購物車卻可能仍有商品：
// 關閉「對購物車內有商品的顧客也送出快取頁面」時交給 WordPress；開啟時照常送出（與 WP Rocket 相同）。
expect_same( 'cookie', $hit( $request, $analytics + [ 'wp_woocommerce_session_abc' => 't_1%7C%7C1800000000' ] ), 'Hand a WooCommerce session to WordPress when cart visitors are not served' );
expect_same( 'd', $hit( $request, $analytics + [ 'wp_woocommerce_session_abc' => 't_1%7C%7C1800000000' ], $config + [ 'deny_cookies' => Request::DENY_COOKIES ] )['variant'] ?? null,
    'Serve a WooCommerce session when cart visitors are served' );
expect_same( null, Request::writerPath( $request, [ 'wp_woocommerce_session_abc' => 't_1%7C%7C1800000000' ], $config ), 'Do not store a render for a WooCommerce session' );
expect_same( null, Request::writerPath( $request, [ 'wp_woocommerce_session_abc' => 't_1%7C%7C1800000000' ], $config + [ 'deny_cookies' => Request::DENY_COOKIES ] ),
    'Do not store a render for a WooCommerce session when cart visitors are served' );
// 後來才排除的 cookie 不在 drop-in 的清單裡（多一個名稱，更新時就會清除全站）：讀取器與寫入端自己看，網站用篩選器加了也一樣。
expect_same( [ 'cookie', null, true ], [ $hit( $request, [ 'yith_wcmcs_currency' => 'USD' ], $config + [ 'deny_cookies' => Request::DENY_COOKIES ] ),
    Request::writerPath( $request, [ 'yith_wcmcs_currency' => 'USD' ], $config + [ 'writer_cookies' => [ 'yith_' ] ] ),
    is_array( Request::writerPath( $request, [ 'yith_other' => '1' ], $config + [ 'writer_cookies' => [ 'yith_' ] ] ) ) ], 'Leave a chosen currency to WordPress although the drop-in does not list its cookie' );
// 外掛在這次請求才寫進 $_COOKIE 的名稱不是訪客帶來的，去掉；代表個人化的留著，包含後來才排除的。
expect_same( [ 'woocs_current_currency' => 'USD', 'yith_wcmcs_currency' => 'USD', 'woocommerce_cart_hash' => 'a', '_ga' => '1' ], Request::sentCookies(
    [ 'woocs_current_currency' => 'USD', 'yith_wcmcs_currency' => 'USD', 'woocommerce_cart_hash' => 'a', 'swpm_session' => 'b', '_ga' => '1' ], '_ga=1', [ 'deny_cookies' => Request::DENY_COOKIES ]
), 'Cookies made during the request that say who the visitor is' );
foreach ( [ 'wordpress_logged_in_abc123', 'wordpress_sec_abc', 'wp-postpass_abc', 'comment_author_abc', 'comment_author_email_abc',
    'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'ys_ec_session',
    'blc_products_wish_list', 'blc_products_compare_list', 'yith_wcwl_session_abc', 'woocs_current_currency', 'wmc_current_currency', 'yith_wcmcs_currency', 'trp_language', 'woo-share',
    // Weglot 的未公開語言：開過私人連結的訪客看得到它，頁面與一般訪客不同。
    'weglot_allow_private',
    // Jetpack 電子報的付費訂閱者：看得到付費牆後面的內容（Jetpack 也替 WP Super Cache 登記這個 cookie）。
    'wp-jp-premium-content-session' ] as $name ) {
    expect_same( 'cookie', $hit( $request, $analytics + [ $name => '1' ] ), 'Bypass state cookie ' . $name );
}
// WooCommerce「地理位置（支援頁面快取）」：瀏覽器已記下訪客的所在地（woocommerce_geo_hash）、網址的 ?v= 卻是別處的（例如別國朋友
// 分享的連結）時交給 WordPress，由 WooCommerce 轉到訪客自己的所在地：geolocation.js 問到的所在地與 cookie 相同時不轉址。
$geo = static fn ( string $query, array $cookies ) => $hit( array_replace( $request, [ 'REQUEST_URI' => '/shop/?' . $query ] ), $cookies, $config + [ 'cache_query' => [ 'v', 'color', 'rev', 'view' ] ] );
foreach ( [ 'v=84de8e2b14bb', 'color=red&v=84de8e2b14bb', 'v=84de8e2b14bb&view=grid', 'rev=2&v=84de8e2b14bb', 'v=84de8e2b14bb&utm_source=x' ] as $query ) {
    expect_same( 'cookie', $geo( $query, [ 'woocommerce_geo_hash' => '0b3b97fa6688' ] ), 'Leave the copy of another location to WooCommerce: ' . $query );
    expect_same( 'd', $geo( $query, [ 'woocommerce_geo_hash' => '84de8e2b14bb' ] )['variant'] ?? null, 'Serve the copy of the remembered location: ' . $query );
    expect_same( 'd', $geo( $query, [ '_ga' => '1' ] )['variant'] ?? null, 'Serve a visitor without a remembered location: ' . $query );
}
expect_same( [ 'd', 'd', 'd', 'd' ], [ $geo( 'color=red', [ 'woocommerce_geo_hash' => '0b3b97fa6688' ] )['variant'] ?? null, $geo( 'rev=2', [ 'woocommerce_geo_hash' => '0b3b97fa6688' ] )['variant'] ?? null,
    $geo( 'v=84de8e2b14bb', [ 'woocommerce_geo_hash' => '' ] )['variant'] ?? null, $geo( 'v=84de8e2b14bb', [ 'woocommerce_geo_hash' => [ 'x' ] ] )['variant'] ?? null ],
    'Compare only a remembered location with an address that names one' );
// 商店可以用 woocommerce_geolocation_ajax_get_location_hash 篩選器改成看得懂的值（例如「國家:州」）：查詢字串已正規化成 %3a，
// cookie 是解碼後的原值，比對時用同一種寫法。
foreach ( [ 'v=DE:', 'v=DE%3A', 'v=DE%3a' ] as $query ) {
    expect_same( [ 'd', 'cookie' ], [ $geo( $query, [ 'woocommerce_geo_hash' => 'DE:' ] )['variant'] ?? null, $geo( $query, [ 'woocommerce_geo_hash' => 'US:CA' ] ) ],
        'Compare a readable location value in the same notation: ' . $query );
}
expect_same( [ 'cookie', 'cookie' ], [ $geo( 'rev=0b3b97fa6688&v=84de8e2b14bb', [ 'woocommerce_geo_hash' => '0b3b97fa6688' ] ), $geo( 'v=84de8e2b14bb', [ 'woocommerce_geo_hash' => '84de8e2b' ] ) ],
    'Compare the whole value of v' );
// WooCommerce 迷你購物車片段（cart-fragments.js 在每個分頁的第一頁 POST 到首頁的 ?wc-ajax=get_refreshed_fragments）：
// 購物車是空的訪客由讀取器送出；購物車有商品時不論「對購物車內有商品的顧客也送出快取頁面」設定都交給 WordPress。
$fragmentsConfig = $config + [ 'woo_fragments' => true, 'home_path' => '/', 'fragments_homes' => [ '/', '/en/' ] ];
$fragmentsServer = array_replace( $request, [ 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/?wc-ajax=get_refreshed_fragments', 'QUERY_STRING' => 'wc-ajax=get_refreshed_fragments',
    'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => '*/*', 'HTTP_ORIGIN' => 'https://' . $host, 'CONTENT_LENGTH' => '18' ] );
$fragmentsKey = [ 'path' => '/', 'variant' => 'd', 'query' => Store::FRAGMENTS_QUERY ];
expect_same( $fragmentsKey, Request::fragmentsRequest( $fragmentsServer, [], $fragmentsConfig ), 'Serve the empty-cart fragments of a same-site AJAX POST' );
expect_same( $fragmentsKey, Request::fragmentsRequest( $fragmentsServer, $analytics, $fragmentsConfig ), 'Serve them with analytics cookies' );
// 只剩 WooCommerce session 的顧客購物車可能仍有商品（重開瀏覽器後），片段一律由 WooCommerce 即時產生，並補回購物車 cookie。
expect_same( 'cookie', Request::fragmentsRequest( $fragmentsServer, $analytics + [ 'wp_woocommerce_session_abc' => 'x' ], $fragmentsConfig ), 'Hand the fragments of a WooCommerce session to WooCommerce' );
expect_same( [ 'path' => '/en/', 'variant' => 'm', 'query' => Store::FRAGMENTS_QUERY ], Request::fragmentsRequest( array_replace( $fragmentsServer,
    [ 'REQUEST_URI' => '/en/?wc-ajax=get_refreshed_fragments', 'HTTP_USER_AGENT' => $iphone ] ), [], $fragmentsConfig ), 'Serve the fragments of a language home and a phone separately' );
expect_same( $fragmentsKey, Request::fragmentsRequest( array_replace( $fragmentsServer, [ 'REQUEST_METHOD' => 'GET', 'CONTENT_LENGTH' => '' ] ), [], $fragmentsConfig ), 'Serve a GET for the same endpoint' );
foreach ( [
    'the cart has items' => [ [], [ 'woocommerce_items_in_cart' => '1' ] ],
    'a cart hash' => [ [], [ 'woocommerce_cart_hash' => 'x' ] ],
    'a WooCommerce session' => [ [], [ 'wp_woocommerce_session_abc' => 'x' ] ],
    'a logged-in user' => [ [], [ 'wordpress_logged_in_abc' => '1' ] ],
    'a currency choice' => [ [], [ 'wmc_current_currency' => 'USD' ] ],
] as $label => [ $override, $cookies ] ) {
    expect_same( 'cookie', Request::fragmentsRequest( array_replace( $fragmentsServer, $override ), $cookies, $fragmentsConfig + [ 'deny_cookies' => Request::DENY_COOKIES ] ), 'Hand the fragments to WooCommerce when ' . $label );
}
foreach ( [
    'another origin' => [ 'HTTP_ORIGIN' => 'https://evil.example' ],
    'an authorization header' => [ 'HTTP_AUTHORIZATION' => 'Bearer x' ],
    'a large body' => [ 'CONTENT_LENGTH' => '5000' ],
] as $label => $override ) {
    expect_same( 'header', Request::fragmentsRequest( array_replace( $fragmentsServer, $override ), [], $fragmentsConfig ), 'Hand the fragments to WooCommerce with ' . $label );
}
expect_same( 'host', Request::fragmentsRequest( array_replace( $fragmentsServer, [ 'HTTPS' => '' ] ), [], $fragmentsConfig ), 'Only over HTTPS' );
expect_same( 'agent', Request::fragmentsRequest( array_replace( $fragmentsServer, [ 'HTTP_USER_AGENT' => 'ExampleBot/1.0' ] ), [], $fragmentsConfig + [ 'deny_agents' => [ 'ExampleBot' ] ] ), 'Honor excluded agents for the fragments' );
foreach ( [
    'without WooCommerce' => [ $fragmentsServer, $config + [ 'home_path' => '/' ] ],
    'another endpoint' => [ array_replace( $fragmentsServer, [ 'REQUEST_URI' => '/?wc-ajax=add_to_cart', 'QUERY_STRING' => 'wc-ajax=add_to_cart' ] ), $fragmentsConfig ],
    'extra parameters' => [ array_replace( $fragmentsServer, [ 'REQUEST_URI' => '/?wc-ajax=get_refreshed_fragments&x=1' ] ), $fragmentsConfig ],
    'a path that is no home page' => [ array_replace( $fragmentsServer, [ 'REQUEST_URI' => '/shop/?wc-ajax=get_refreshed_fragments' ] ), $fragmentsConfig ],
    'another method' => [ array_replace( $fragmentsServer, [ 'REQUEST_METHOD' => 'PUT' ] ), $fragmentsConfig ],
] as $label => [ $server, $settings ] ) {
    expect_same( null, Request::fragmentsRequest( $server, [], $settings ), 'Leave the request to the page rules ' . $label );
}
expect_same( $fragmentsKey, Request::fragmentsWriterPath( $fragmentsServer, [ '_ga' => '1', 'PHPSESSID' => 'abc' ], $fragmentsConfig ), 'Write the fragments with analytics and a PHP session cookie' );
expect_same( null, Request::fragmentsWriterPath( $fragmentsServer, [ 'wp_woocommerce_session_abc' => 'x' ], $fragmentsConfig ), 'Never write the fragments for a WooCommerce session' );
expect_same( null, Request::fragmentsWriterPath( array_replace( $fragmentsServer, [ 'HTTP_X_FORWARDED_HOST' => 'evil.example' ] ), [], $fragmentsConfig ), 'Never write the fragments behind a mismatched proxy host' );

$cartAllowed = $config + [ 'deny_cookies' => Request::DENY_COOKIES ];
expect_same( 'd', $hit( $request, [ 'woocommerce_items_in_cart' => '1', 'woocommerce_cart_hash' => 'x', 'wp_woocommerce_session_abc' => 'x' ], $cartAllowed )['variant'] ?? null, 'Serve cart visitors when the site enables fragments refresh' );
expect_same( 'cookie', $hit( $request, [ 'wordpress_logged_in_x' => '1' ], $cartAllowed ), 'Logged-in users always bypass' );
expect_same( 'cookie', $hit( array_replace( $request, [ 'HTTP_COOKIE' => 'malformed' ] ), [] ), 'Bypass unparsed cookie headers' );
expect_same( 'cookie', $hit( $request, [ 'custom_private' => '1' ], $config + [ 'deny_cookies' => [ 'custom_private' ] ] ), 'Honor configured cookie exclusions' );

// YS CART 只有工作階段 cookie，沒有「購物車有商品」的 cookie：YS CACHE 在 PHP 回應裡確認購物車是空的，
// 才發出綁定這個工作階段的標記，讀取器看到相符的標記就照常送出快取。
$cartConfig = $config + [ 'empty_cart_sessions' => [ 'ys_ec_session' ] ];
$cartSession = '0123456789abcdef0123456789abcdef';
$cartMarker = Request::emptyCartMarker( $cartSession );
expect_same( 1, preg_match( '~\A[a-f0-9]{32}\z~', $cartMarker ), 'The empty-cart marker is a fixed-length digest' );
expect_same( false, str_contains( $cartMarker, $cartSession ), 'The marker never carries the session value' );
expect_same( 'd', $hit( $request, $analytics + [ 'ys_ec_session' => $cartSession, Request::EMPTY_CART_COOKIE => $cartMarker ], $cartConfig )['variant'] ?? null, 'Serve a YS CART session verified empty' );
expect_same( 'cookie', $hit( $request, [ 'ys_ec_session' => $cartSession ], $cartConfig ), 'A YS CART session that was never verified still bypasses' );
expect_same( 'cookie', $hit( $request, [ 'ys_ec_session' => $cartSession, Request::EMPTY_CART_COOKIE => Request::emptyCartMarker( 'another-session-value' ) ], $cartConfig ), 'A marker for another session does not count' );
// 下單之後，YS CART 給瀏覽器一把訂單的鑰匙（ys_ec_tks_<訂單編號>，瀏覽器關閉就消失），只有感謝頁、結帳頁、帳戶頁與對應的 REST 會讀，那些頁面都不存。
// 其他頁面不看它：剛下單的訪客照常看快取頁，為他渲染的頁面照舊不寫入，購物車又有商品時照舊交給 WordPress。
$order = [ 'ys_ec_tks_1024' => str_repeat( 'a1b2', 8 ) ];
expect_same( [ 'd', 'd' ], [ $hit( $request, $analytics + $order, $cartConfig )['variant'] ?? null, $hit( $request, $order + [ 'ys_ec_session' => $cartSession, Request::EMPTY_CART_COOKIE => $cartMarker ], $cartConfig )['variant'] ?? null ],
    'Serve a visitor who has just placed an order' );
expect_same( 'cookie', $hit( $request, $order + [ 'ys_ec_session' => $cartSession ], $cartConfig ), 'A cart that may hold products again goes to WordPress' );
expect_same( [ null, null ], [ Request::writerPath( $request, $order, $cartConfig ), Request::writerPath( $request, $order + [ 'ys_ec_session' => $cartSession, Request::EMPTY_CART_COOKIE => $cartMarker ], $cartConfig ) ],
    'Do not store a page that was made for the visitor with the key of an order' );
expect_same( 'cookie', $hit( $request, [ 'ys_ec_session' => $cartSession, Request::EMPTY_CART_COOKIE => strtoupper( $cartMarker ) ], $cartConfig ), 'A malformed marker does not count' );
expect_same( 'cookie', $hit( $request, [ 'ys_ec_session' => $cartSession, Request::EMPTY_CART_COOKIE => $cartMarker ], $config ), 'Without the YS CART integration the session still bypasses' );
expect_same( 'cookie', $hit( $request, [ 'ys_ec_session' => $cartSession, Request::EMPTY_CART_COOKIE => $cartMarker, 'ys_ec_session_landing_42' => 'x' ], $cartConfig ), 'Other YS CART cart scopes still bypass' );
expect_same( 'cookie', $hit( $request, [ 'ys_ec_session' => $cartSession, Request::EMPTY_CART_COOKIE => $cartMarker, 'wordpress_logged_in_x' => '1' ], $cartConfig ), 'A login still bypasses' );
expect_same( 'cookie', $hit( $request, [ 'ys_ec_session' => $cartSession, Request::EMPTY_CART_COOKIE => $cartMarker, 'woocommerce_items_in_cart' => '1' ], $cartConfig ), 'Other cart cookies still bypass' );
expect_same( 'cookie', $hit( $request, [ 'ys_ec_session' => [ $cartSession ], Request::EMPTY_CART_COOKIE => $cartMarker ], $cartConfig ), 'An array session cookie never verifies' );
expect_same( null, Request::writerPath( $request, [ 'ys_ec_session' => $cartSession, Request::EMPTY_CART_COOKIE => $cartMarker ], $cartConfig ), 'A verified session still never writes (YS CART prints the session into its scripts)' );
expect_same( 'd', Request::writerPath( $request, [ Request::EMPTY_CART_COOKIE => $cartMarker ], $cartConfig )['variant'] ?? null, 'A leftover marker without a session does not block writing' );

// YS CART 3.0.7 起，購物車有商品的訪客也能看快取頁：件數由頁首的腳本依 ys_ec_cart_mark 印上去。讀取器只看記號的寫法，另外要求那份副本是
// YS CART 說可以給他們看的（carts）。店家打開設定才有（marked_cart_sessions），預設關閉。
$markConfig = $cartConfig + [ 'marked_cart_sessions' => [ 'ys_ec_session' ] ];
$shopper = [ 'ys_ec_session' => $cartSession, 'ys_ec_cart_mark' => 'a1b2c3d4e5f60718.1798076626123.3' ];
expect_same( [ 'd', true ], [ $hit( $request, $analytics + $shopper, $markConfig )['variant'] ?? null, $hit( $request, $analytics + $shopper, $markConfig )['carts'] ?? null ],
    'A shopper with a mark may get a copy that is meant for shoppers' );
expect_same( 'cookie', $hit( $request, $shopper, $cartConfig ), 'Off by default: a shopper goes to WordPress' );
foreach ( [ 'no mark' => null, 'two parts' => 'a1b2c3d4e5f60718.1798076626123', 'capitals' => 'A1B2C3D4E5F60718.1798076626123.3', 'a short owner' => 'a1b2c3d4e5f6071.1798076626123.3',
    'a short time' => 'a1b2c3d4e5f60718.179807662612.3', 'no count' => 'a1b2c3d4e5f60718.1798076626123.', 'a long count' => 'a1b2c3d4e5f60718.1798076626123.1234567',
    'a line break' => "a1b2c3d4e5f60718.1798076626123.3\n", 'more parts' => 'a1b2c3d4e5f60718.1798076626123.3.3', 'a list' => [ 'a1b2c3d4e5f60718.1798076626123.3' ] ] as $case => $mark ) {
    expect_same( 'cookie', $hit( $request, array_filter( [ 'ys_ec_session' => $cartSession, 'ys_ec_cart_mark' => $mark ], static fn ( $value ): bool => $value !== null ), $markConfig ),
        'WordPress answers a shopper whose mark cannot be used: ' . $case );
}
expect_same( [ 'cookie', 'cookie' ], [ $hit( $request, [ 'ys_ec_session' => [ $cartSession ] ] + $shopper, $markConfig ), $hit( $request, [ 'ys_ec_session' => '' ] + $shopper, $markConfig ) ],
    'WordPress answers a session cookie that is not a plain value' );
foreach ( [ 'ys_ec_session_landing_42' => 'x', 'wordpress_logged_in_x' => '1', 'woocommerce_items_in_cart' => '1' ] as $name => $value ) {
    expect_same( 'cookie', $hit( $request, $shopper + [ $name => $value ], $markConfig ), 'The mark allows only its own cart: ' . $name );
}
expect_same( null, $hit( $request, $shopper + [ Request::EMPTY_CART_COOKIE => $cartMarker ], $markConfig )['carts'] ?? null, 'A cart that was verified empty needs no copy for shoppers' );
expect_same( [ 'd', null ], [ $hit( $request, [ 'ys_ec_cart_mark' => $shopper['ys_ec_cart_mark'] ], $markConfig )['variant'] ?? null, $hit( $request, [ 'ys_ec_cart_mark' => 'x' ], $markConfig )['carts'] ?? null ],
    'A mark without a session changes nothing' );
expect_same( [ null, null ], [ Request::writerPath( $request, $shopper, $markConfig ), Request::writerPath( $request, [ 'ys_ec_cart_mark' => $shopper['ys_ec_cart_mark'] ], $markConfig ) ],
    'A page that was made for a shopper is never stored' );
// 讀取的兩個例外（帶有效記號的、確認過是空的工作階段）只能讀。網站用 ys_cache_writer_cookie_prefixes 加了 ys_ec_ 也一樣：YS CART 把工作階段與
// 件數印在頁面裡，存下來就送給每一位訪客。
foreach ( [ 'a shopper' => $shopper, 'a cart that was verified empty' => [ 'ys_ec_session' => $cartSession, Request::EMPTY_CART_COOKIE => $cartMarker ] ] as $case => $cookies ) {
    expect_same( [ true, null ], [ is_array( $hit( $request, $cookies, $markConfig ) ), Request::writerPath( $request, $cookies, $markConfig + [ 'writer_cookies' => [ 'ys_ec_' ] ] ) ],
        'A site cannot allow pages that show the cart of one visitor: ' . $case );
}
expect_same( false, Request::strippable( $request, $shopper, $markConfig, '/' ), 'A shopper never holds the turn to renew a page' );
expect_same( 'cookie', Request::fragmentsRequest( $fragmentsServer, $shopper, $fragmentsConfig + $markConfig ), 'The WooCommerce mini cart is not for shoppers of YS CART' );

// 方法、主機、路徑與標頭。
foreach ( [
    'method' => [ 'REQUEST_METHOD' => 'POST' ],
    'host' => [ 'HTTP_HOST' => 'alias.example.test' ],
    'host ' => [ 'HTTPS' => 'off' ],
    'path' => [ 'REQUEST_URI' => '/wp-admin/' ],
    'path ' => [ 'REQUEST_URI' => '/wp-json/wp/v2/posts' ],
    'path  ' => [ 'REQUEST_URI' => '/wp-login.php' ],
    'path   ' => [ 'REQUEST_URI' => '/foo/%2e%2e/bar/' ],
    'path    ' => [ 'REQUEST_URI' => '/feed/' ],
    'header' => [ 'HTTP_AUTHORIZATION' => 'Basic x' ],
    'header ' => [ 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest' ],
    'header  ' => [ 'HTTP_X_WP_NONCE' => 'x' ],
    'header   ' => [ 'HTTP_RANGE' => 'bytes=0-10' ],
    'header    ' => [ 'HTTP_ACCEPT' => 'application/json' ],
    'header     ' => [ 'CONTENT_LENGTH' => '16' ],
    'header      ' => [ 'HTTP_X_WC_STORE_API_NONCE' => 'x' ],
    'header       ' => [ 'HTTP_X_ORIGINAL_URL' => '/other/' ],
    'header        ' => [ 'HTTP_ORIGIN' => 'https://evil.example' ],
    'header         ' => [ 'HTTP_WEGLOT_PRIVATE' => '1' ],
    'header          ' => [ 'HTTP_WG_EDITOR_SESSION' => 'abc' ],
] as $reason => $override ) {
    expect_same( trim( $reason ), $hit( array_replace( $request, $override ) ), 'Bypass with reason ' . trim( $reason ) . ': ' . json_encode( $override ) );
}
expect_same( 'agent', $hit( array_replace( $request, [ 'HTTP_USER_AGENT' => 'ExampleBot/1.0' ] ), [], $config + [ 'deny_agents' => [ 'ExampleBot' ] ] ), 'Honor excluded agents' );

// 轉送標頭：主題或外掛可能信任 X-Forwarded-Host／Proto／Port 組出網址。與這次請求的主機與 HTTPS 一致時照常寫入；
// 不一致時仍可讀取既有的公開副本，但這次渲染不寫入，避免有人以偽造的標頭汙染共用快取。
foreach ( [
    [ 'HTTP_X_FORWARDED_HOST' => $host ],
    [ 'HTTP_X_FORWARDED_HOST' => strtoupper( $host ) . ':443' ],
    [ 'HTTP_X_FORWARDED_HOST' => '' ],
    [ 'HTTP_X_FORWARDED_PROTO' => 'https' ],
    [ 'HTTP_X_FORWARDED_PROTO' => ' HTTPS ' ],
    [ 'HTTP_X_FORWARDED_PORT' => '443' ],
    [ 'HTTP_X_FORWARDED_SSL' => 'on' ],
    [ 'HTTP_FRONT_END_HTTPS' => 'On' ],
    [ 'HTTP_FORWARDED' => 'for=203.0.113.9;proto=https;host=' . $host ],
    [ 'HTTP_FORWARDED' => 'for="[2001:db8:cafe::17]:4711"' ],
    [ 'HTTP_X_FORWARDED_SERVER' => 'proxy.internal' ],
    [ 'HTTP_X_FORWARDED_FOR' => '203.0.113.9, 10.0.0.2' ],
] as $override ) {
    expect_same( true, is_array( $hit( array_replace( $request, $override ) ) ), 'Serve proxies that forward this host over HTTPS: ' . json_encode( $override ) );
    expect_same( true, is_array( Request::writerPath( array_replace( $request, $override ), [], $config ) ), 'Write behind proxies that forward this host over HTTPS: ' . json_encode( $override ) );
}
foreach ( [
    [ 'HTTP_X_FORWARDED_HOST' => 'evil.example' ],
    [ 'HTTP_X_FORWARDED_HOST' => $host . ', evil.example' ],
    [ 'HTTP_X_FORWARDED_HOST' => $host . ':8443' ],
    [ 'HTTP_X_FORWARDED_HOST' => $host . '.' ],
    [ 'HTTP_X_HOST' => 'evil.example' ],
    [ 'HTTP_X_ORIGINAL_HOST' => 'evil.example' ],
    [ 'HTTP_X_HTTP_HOST_OVERRIDE' => 'evil.example' ],
    [ 'HTTP_X_FORWARDED_PROTO' => 'http' ],
    [ 'HTTP_X_FORWARDED_PROTO' => 'https, http' ],
    [ 'HTTP_X_FORWARDED_SCHEME' => 'http' ],
    [ 'HTTP_X_SCHEME' => 'http' ],
    [ 'HTTP_X_URL_SCHEME' => 'http' ],
    [ 'HTTP_X_FORWARDED_SSL' => 'off' ],
    [ 'HTTP_FRONT_END_HTTPS' => 'off' ],
    [ 'HTTP_X_FORWARDED_PORT' => '8443' ],
    [ 'HTTP_X_FORWARDED_PORT' => '80' ],
    [ 'HTTP_FORWARDED' => 'host=evil.example;proto=https' ],
    [ 'HTTP_FORWARDED' => 'for=203.0.113.9;proto=http' ],
    [ 'HTTP_FORWARDED' => 'for=1.1.1.1;host="' . $host . '", for=2.2.2.2;host=evil.example' ],
    [ 'HTTP_FORWARDED' => 'for=1.1.1.1; Host = evil.example' ],
] as $override ) {
    expect_same( true, is_array( $hit( array_replace( $request, $override ) ) ), 'Serve the shared copy even with mismatched forwarded headers: ' . json_encode( $override ) );
    expect_same( null, Request::writerPath( array_replace( $request, $override ), [], $config ), 'Never write a render built from other forwarded headers: ' . json_encode( $override ) );
}
// 代理以網站主機轉送語言網域（TranslatePress Multiple Domains）的請求、原網域放在轉送標頭：WordPress 會以該語言渲染，不送出網站本身的副本。
$languageConfig = $config + [ 'language_hosts' => [ 'de.example.test' ] ];
foreach ( [ [ 'HTTP_X_FORWARDED_HOST' => 'de.example.test' ], [ 'HTTP_X_FORWARDED_HOST' => 'DE.Example.Test:443' ], [ 'HTTP_X_HOST' => 'de.example.test' ],
    [ 'HTTP_FORWARDED' => 'for=1.1.1.1;host="de.example.test";proto=https' ] ] as $override ) {
    expect_same( 'host', $hit( array_replace( $request, $override ), [], $languageConfig ), 'Hand a forwarded language domain to WordPress: ' . json_encode( $override ) );
}
expect_same( true, is_array( $hit( array_replace( $request, [ 'HTTP_X_FORWARDED_HOST' => 'internal.example' ] ), [], $languageConfig ) ),
    'Other forwarded hosts still get the shared copy' );
// 網站設定非標準連接埠時，轉送的主機與連接埠都要帶這個連接埠。
$portConfig = [ 'host' => $host . ':8443' ];
$portRequest = array_replace( $request, [ 'HTTP_HOST' => $host . ':8443' ] );
expect_same( true, is_array( Request::writerPath( array_replace( $portRequest, [ 'HTTP_X_FORWARDED_PORT' => '8443', 'HTTP_X_FORWARDED_HOST' => $host . ':8443' ] ), [], $portConfig ) ), 'Accept the configured non-standard port' );
expect_same( null, Request::writerPath( array_replace( $portRequest, [ 'HTTP_X_FORWARDED_PORT' => '443' ] ), [], $portConfig ), 'Reject a forwarded port other than the configured one' );
expect_same( null, Request::writerPath( array_replace( $portRequest, [ 'HTTP_X_FORWARDED_HOST' => $host ] ), [], $portConfig ), 'Reject a forwarded host without the configured port' );

// 變體：與 wp_is_mobile() 一致，只有桌機與手機兩種。
$variant = static fn ( array $server ): ?string => Request::variant( $server, [] );
expect_same( 'd', $variant( [ 'HTTP_USER_AGENT' => $desktop ] ), 'Desktop Chrome' );
expect_same( 'd', $variant( [ 'HTTP_USER_AGENT' => str_replace( '148', '149', $desktop ) ] ), 'A new browser release keeps the same variant' );
expect_same( 'm', $variant( [ 'HTTP_USER_AGENT' => $iphone ] ), 'iPhone Safari' );
expect_same( 'm', $variant( [ 'HTTP_USER_AGENT' => $iphone . ' [FBAN/FBIOS;FBDV/iPhone15,2;FBMD/iPhone;FBSN/iOS;FBSV/18.5;FBSS/3;FBID/phone;FBLC/zh_TW;FBOP/5]' ] ), 'Facebook in-app on iOS' );
expect_same( 'm', $variant( [ 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36 Line/14.0.0' ] ), 'LINE in-app on Android' );
expect_same( 'm', $variant( [ 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 13) Tablet' ] ), 'Android tablets follow wp_is_mobile()' );
expect_same( 'd', $variant( [ 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Safari/605.1.15' ] ), 'iPad desktop-class Safari' );
expect_same( 'm', $variant( [ 'HTTP_USER_AGENT' => $desktop, 'HTTP_SEC_CH_UA_MOBILE' => '?1' ] ), 'Client hint wins, as in wp_is_mobile()' );
expect_same( 'd', $variant( [ 'HTTP_USER_AGENT' => $iphone, 'HTTP_SEC_CH_UA_MOBILE' => '?0' ] ), 'Client hint ?0 means desktop' );
expect_same( 'd', $variant( [] ), 'Missing UA is desktop' );
expect_same( null, $variant( [ 'HTTP_USER_AGENT' => str_repeat( 'A', 2049 ) ] ), 'Reject oversized UA' );
expect_same( 'd', $variant( [ 'HTTP_USER_AGENT' => $desktop, 'HTTP_ACCEPT_LANGUAGE' => 'en-US' ] ), 'Language does not split variants by default' );
$languages = [ 'languages' => [ 'en_US', 'zh_TW' ] ];
expect_same( 'd-zh_tw', Request::variant( [ 'HTTP_USER_AGENT' => $desktop, 'HTTP_ACCEPT_LANGUAGE' => 'zh-TW,zh;q=0.9' ], $languages ), 'Add the language suggestion when configured' );
expect_same( 'd-en_us', Request::variant( [ 'HTTP_USER_AGENT' => $desktop, 'HTTP_ACCEPT_LANGUAGE' => 'en-GB,en;q=0.9' ], $languages ), 'Match the primary language' );
expect_same( 'd', Request::variant( [ 'HTTP_USER_AGENT' => $desktop, 'HTTP_ACCEPT_LANGUAGE' => 'ja-JP' ], $languages ), 'No suggestion for unpublished languages' );
expect_same( null, Request::variant( [ 'HTTP_USER_AGENT' => $desktop, 'HTTP_ACCEPT_LANGUAGE' => "zh\xff" ], $languages ), 'Reject malformed language headers' );
// 語言建議與頁面語言相同時不顯示建議，和沒有建議的訪客共用同一份。
$tp = [ 'languages' => [ 'en_US', 'zh_TW' ], 'language_slugs' => [ 'zh-tw' => 'zh_TW' ], 'default_language' => 'en_US' ];
$page = static fn ( string $agent, string $language, string $uri ): ?string => Request::variant( [ 'HTTP_USER_AGENT' => $agent, 'HTTP_ACCEPT_LANGUAGE' => $language, 'REQUEST_URI' => $uri ], $tp );
expect_same( 'd', $page( $desktop, 'en-US,en;q=0.9', '/shop/' ), 'No suggestion when the browser matches the default-language page' );
expect_same( 'd-zh_tw', $page( $desktop, 'zh-TW,zh;q=0.9', '/shop/' ), 'Suggest Chinese on an English page' );
expect_same( 'd', $page( $desktop, 'zh-TW,zh;q=0.9', '/zh-tw/shop/' ), 'No suggestion on the Chinese page for a Chinese browser' );
expect_same( 'm-en_us', $page( $iphone, 'en-US,en;q=0.9', '/zh-tw/' ), 'Suggest English on the Chinese page' );
expect_same( 'd', $page( $desktop, 'ja-JP', '/zh-tw/' ), 'No suggestion for unpublished languages on translated pages' );
expect_same( 'zh_TW', Request::pageLanguage( '/ZH-TW/product/x/?utm_source=a', $tp ), 'Language prefixes are case-insensitive and ignore the query' );
expect_same( 'en_US', Request::pageLanguage( '/zh-twx/', $tp ), 'Only exact prefixes select a language' );
expect_same( '', Request::pageLanguage( '/zh-tw/', [] ), 'Sites without TranslatePress have no page language' );

// 翻譯服務替某個語言抓原文頁來翻譯（Linguise 的 Linguise-Original-Language、GTranslate 的 X-GT-Lang）：外掛依這個標頭改變頁面
// （文字方向、AJAX 網址）。網站啟用的語言各存一份；其他值（任何人都能送這個標頭）交給 WordPress，不讀也不寫。
$proxyConfig = $config + [ 'translation_headers' => [ 'HTTP_LINGUISE_ORIGINAL_LANGUAGE' => [ 'fr', 'ar' ], 'HTTP_X_GT_LANG' => [ 'zh-CN' ] ] ];
foreach ( [
    'd--fr' => [ 'HTTP_LINGUISE_ORIGINAL_LANGUAGE' => 'fr' ],
    'm--ar' => [ 'HTTP_LINGUISE_ORIGINAL_LANGUAGE' => 'ar', 'HTTP_USER_AGENT' => $iphone ],
    'd--zh-cn' => [ 'HTTP_X_GT_LANG' => 'zh-CN' ],
] as $expected => $override ) {
    expect_same( [ 'path' => '/product-category/soap/', 'variant' => $expected ], $hit( array_replace( $request, $override ), [], $proxyConfig ), 'Serve a translation proxy its own copy: ' . $expected );
    expect_same( $expected, Request::writerPath( array_replace( $request, $override ), [], $proxyConfig )['variant'] ?? null, 'Store the render for a translation proxy apart: ' . $expected );
    expect_same( 'header', $hit( array_replace( $request, $override ) ), 'Without that plugin the request goes to WordPress: ' . $expected );
}
foreach ( [ [ 'HTTP_LINGUISE_ORIGINAL_LANGUAGE' => 'de' ], [ 'HTTP_LINGUISE_ORIGINAL_LANGUAGE' => 'FR' ], [ 'HTTP_LINGUISE_ORIGINAL_LANGUAGE' => 'zh-CN' ], [ 'HTTP_X_GT_LANG' => 'fr' ],
    // 空的標頭也算：GTranslate 以 isset() 判斷，由右至左的網站會變成由左至右。
    [ 'HTTP_X_GT_LANG' => '' ] ] as $override ) {
    expect_same( 'header', $hit( array_replace( $request, $override ), [], $proxyConfig ), 'Leave any other language to WordPress: ' . json_encode( $override ) );
    expect_same( null, Request::writerPath( array_replace( $request, $override ), [], $proxyConfig ), 'Never store it: ' . json_encode( $override ) );
}
expect_same( 'd-zh_tw--fr', Request::variant( [ 'HTTP_USER_AGENT' => $desktop, 'HTTP_ACCEPT_LANGUAGE' => 'zh-TW', 'HTTP_LINGUISE_ORIGINAL_LANGUAGE' => 'fr' ], $languages + $proxyConfig ),
    'The proxy language comes after the language suggestion' );
// 清除前要確認某一頁有沒有副本的程式（YSCacheEarly::invalidateYsCartUrls()）逐一檢查這個網站可能存下的變體：variant() 算得出的都要列到。
expect_same( [ 'd', 'm' ], Request::variants( $config ), 'Desktop and phone copies on a plain site' );
expect_same( [ 'd', 'm', 'd-en_us', 'm-en_us', 'd-zh_tw', 'm-zh_tw' ], Request::variants( $languages ), 'A copy for each language suggestion' );
expect_same( [ 'd', 'm', 'd--fr', 'm--fr', 'd--ar', 'm--ar' ], Request::variants( [ 'translation_headers' => [ 'HTTP_LINGUISE_ORIGINAL_LANGUAGE' => [ 'fr', 'ar' ] ] ] ),
    'A copy for each language a translation service fetches' );
$listed = Request::variants( $languages + $proxyConfig );
foreach ( [ $desktop, $iphone ] as $agent ) {
    foreach ( [ '', 'zh-TW', 'en-US', 'ja-JP' ] as $accepted ) {
        foreach ( [ [], [ 'HTTP_LINGUISE_ORIGINAL_LANGUAGE' => 'ar' ], [ 'HTTP_X_GT_LANG' => 'zh-CN' ], [ 'HTTP_LINGUISE_ORIGINAL_LANGUAGE' => 'fr', 'HTTP_X_GT_LANG' => 'zh-CN' ] ] as $proxy ) {
            $stored = Request::variant( [ 'HTTP_USER_AGENT' => $agent, 'HTTP_ACCEPT_LANGUAGE' => $accepted ] + $proxy, $languages + $proxyConfig );
            expect_same( true, in_array( $stored, $listed, true ), 'List every variant a visitor can get: ' . $stored );
        }
    }
}
expect_same( $listed, array_values( array_unique( $listed ) ), 'List each variant once' );
// 桌機與手機共用一份（設定「電腦與手機共用同一份頁面」）：不分裝置，其他條件照舊。
$sharing = [ 'share_devices' => true ];
expect_same( [ 'd', 'd', 'd' ], [ Request::variant( [ 'HTTP_USER_AGENT' => $desktop ], $sharing ), Request::variant( [ 'HTTP_USER_AGENT' => $iphone ], $sharing ),
    Request::variant( [ 'HTTP_USER_AGENT' => $desktop, 'HTTP_SEC_CH_UA_MOBILE' => '?1' ], $sharing ) ], 'One copy for computers and phones' );
expect_same( 'd-zh_tw--fr', Request::variant( [ 'HTTP_USER_AGENT' => $iphone, 'HTTP_ACCEPT_LANGUAGE' => 'zh-TW', 'HTTP_LINGUISE_ORIGINAL_LANGUAGE' => 'fr' ], $languages + $proxyConfig + $sharing ),
    'Languages still have their own copies' );
expect_same( [ 'd', 'd-en_us', 'd-zh_tw' ], Request::variants( $languages + $sharing ), 'No phone copies to look for' );
expect_same( 'm', Request::variant( [ 'HTTP_USER_AGENT' => $iphone ], [ 'share_devices' => false ] ), 'Separate copies when the option is off' );
expect_same( [ 'd--zh-cn', 'header' ], [ Request::fragmentsRequest( $fragmentsServer + [ 'HTTP_X_GT_LANG' => 'zh-CN' ], [], $fragmentsConfig + $proxyConfig )['variant'] ?? null,
    Request::fragmentsRequest( $fragmentsServer + [ 'HTTP_X_GT_LANG' => 'fr' ], [], $fragmentsConfig + $proxyConfig ) ], 'The mini-cart fragments follow the same rule' );

// WordPress 當成 JSON 或 XML 的請求（wp_is_json_request()、wp_is_xml_request() 看 Accept 與 Content-Type）：瀏覽器開頁面不會這樣送，但 Accept
// 同時列出 text/html 就能通過讀取器。外掛在載入時就依它決定怎麼處理這一頁（例如 Weglot 不翻譯、不印語言切換），渲染結果不能給其他訪客；
// 已經存好的頁面照常送出。
foreach ( [
    [ 'HTTP_ACCEPT' => 'text/html, application/json' ],
    [ 'HTTP_ACCEPT' => 'application/json, text/plain, */*' ],
    [ 'HTTP_ACCEPT' => 'text/html,application/LD+JSON;q=0.9' ],
    [ 'HTTP_ACCEPT' => 'application/activity+json, */*' ],
    [ 'HTTP_ACCEPT' => 'text/html, text/xml' ],
    [ 'HTTP_ACCEPT' => 'application/rss+xml, text/html;q=0.7, */*' ],
    [ 'HTTP_ACCEPT' => 'text/html, application/atom+xml' ],
    [ 'HTTP_ACCEPT' => 'text/html, application/rdf+xml' ],
    [ 'HTTP_ACCEPT' => 'text/html, application/xml+oembed' ],
    [ 'CONTENT_TYPE' => 'application/json' ],
    [ 'CONTENT_TYPE' => 'application/JSON; charset=UTF-8' ],
    [ 'CONTENT_TYPE' => 'text/xml' ],
] as $override ) {
    expect_same( 'd', $hit( array_replace( $request, $override ) )['variant'] ?? null, 'Serve the stored page to a JSON or XML request that accepts HTML: ' . json_encode( $override ) );
    expect_same( null, Request::writerPath( array_replace( $request, $override ), [], $config ), 'Never store what WordPress renders for a JSON or XML request: ' . json_encode( $override ) );
}
foreach ( [
    'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
    'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    'text/vnd.turbo-stream.html, text/html, application/xhtml+xml',
    'text/markdown, text/html, */*',
    'image/avif,image/webp,image/svg+xml,*/*;q=0.8',
    '*/*',
    '',
] as $accept ) {
    expect_same( 'd', Request::writerPath( array_replace( $request, [ 'HTTP_ACCEPT' => $accept, 'CONTENT_TYPE' => '' ] ), [], $config )['variant'] ?? null, 'Store the page for browsers, crawlers and page-loading scripts: ' . $accept );
}
// 迷你購物車片段本來就是 JSON：佈景主題自己的腳本（jQuery 的 dataType: 'json'）也會在 Accept 列出 JSON，照常寫入。
foreach ( [ '*/*', 'application/json, text/javascript, */*; q=0.01' ] as $accept ) {
    expect_same( $fragmentsKey, Request::fragmentsWriterPath( array_replace( $fragmentsServer, [ 'HTTP_ACCEPT' => $accept ] ) + [ 'CONTENT_TYPE' => 'application/x-www-form-urlencoded; charset=UTF-8' ], [], $fragmentsConfig ),
        'Store the fragments for the script of WooCommerce and of themes: ' . $accept );
}

// Polylang 依訪客的偏好決定語言的頁面（網址與內容都沒有語言）：副本只有預設語言，讀取器只送給 Polylang 也會給預設語言的訪客。規則與
// Polylang 相同：先看語言 cookie，再依序比對瀏覽器的每個語言；比對不出來或寫法不尋常時交給 WordPress，由 Polylang 自己決定。
$preference = [ 'cookie' => 'pll_language', 'default' => 'zh', 'browser' => [ 'zh' => 'zh-TW', 'en' => 'en-US', 'de' => 'de-DE' ] ];
$prefers = static fn ( ?string $accept, array $cookies = [], array $changes = [] ): bool =>
    Request::prefersLanguage( $accept === null ? [] : [ 'HTTP_ACCEPT_LANGUAGE' => $accept ], $cookies, $changes + $preference );
foreach ( [ null, '', 'zh-TW', 'zh-TW,zh;q=0.9,en-US;q=0.8,en;q=0.7', 'ZH-tw', 'zh', 'zh-HK,en;q=0.5', 'zh-Hant-TW,en;q=0.5', 'zh-TW,en-US', 'zh-TW ; q=1.0 , en ; q=0.5',
    // 網站沒有的語言不算：接著看下一個，都沒有就是預設語言。
    'ja', 'ja,ko;q=0.8', 'ja,zh;q=0.9,en;q=0.8', 'es-419,es;q=0.9', '*', 'zh;q=0.8,*;q=0.1', 'en;q=0', 'zh,en;q=0.0',
    // 先依偏好程度排序；程度相同時依標頭裡的順序。
    'en;q=0.5,zh;q=0.9', 'en;q=0,zh;q=0.9', 'zh;q=0.9,en;q=0.9' ] as $accept ) {
    expect_same( true, $prefers( $accept ), 'Serve the default language for Accept-Language: ' . var_export( $accept, true ) );
}
foreach ( [ 'en', 'en-US,en;q=0.9', 'EN-gb,zh;q=0.9', 'ja,en-US;q=0.9,zh;q=0.8', 'de-AT,zh;q=0.9', 'en-US,zh-TW',
    'zh;q=0.5,en;q=0.9', 'en;q=0.9,zh;q=0.9',
    // 不是常見的寫法。
    'zh_TW', 'zh-TW;level=1', 'zh-min-nan', 'x-klingon', 'zh-TW;q=0.9;q=0.1', 'zh-TW en', '*-TW' ] as $accept ) {
    expect_same( false, $prefers( $accept ), 'Leave the language to WordPress for Accept-Language: ' . $accept );
}
// 同一個瀏覽器語言可能符合網站的好幾個語言：完全相同的優先，再依 Polylang 的語言順序。
$regions = static fn ( string $accept, string $default, array $languages ): bool => $prefers( $accept, [], [ 'default' => $default, 'browser' => $languages ] );
expect_same( [ false, false, true, false ], [ $regions( 'zh-TW', 'cn', [ 'cn' => 'zh-CN', 'tw' => 'zh-TW' ] ), $regions( 'zh', 'cn', [ 'tw' => 'zh-TW', 'cn' => 'zh-CN' ] ),
    $regions( 'zh', 'cn', [ 'cn' => 'zh-CN', 'tw' => 'zh-TW' ] ), $regions( 'zh-Hant-TW', 'cn', [ 'tw' => 'zh-TW', 'cn' => 'zh-CN' ] ) ], 'Choose between regions like Polylang' );
// 標籤裡的文字（Hant）也要相同才算整個相符；* 不指明語言，不會變成清單裡的第一個。
expect_same( [ true, true ], [ $regions( 'zh-Hant-TW', 'cn', [ 'cn' => 'zh-CN', 'tw' => 'zh-TW' ] ), $regions( '*', 'cn', [ 'tw' => 'zh-TW', 'cn' => 'zh-CN' ] ) ],
    'A script is part of the tag, and * names no language' );
expect_same( [ true, false ], [ $regions( 'de-IT', 'de', [ 'de' => 'de-DE', 'it' => 'it-IT' ] ), $regions( 'de-IT', 'de', [ 'it' => 'it-IT', 'de' => 'de-DE' ] ) ],
    'The region alone matches a language too, in the order of the site languages' );
// 語言 cookie（Polylang 在每一頁以 JavaScript 記下目前的語言）先於瀏覽器；名稱由網站設定，PLL_COOKIE 是 false 時沒有 cookie。
expect_same( [ true, false, false, false ], [ $prefers( 'en', [ 'pll_language' => 'zh' ] ), $prefers( 'zh-TW', [ 'pll_language' => 'en' ] ), $prefers( 'zh-TW', [ 'pll_language' => '' ] ),
    $prefers( 'zh-TW', [ 'pll_language' => [ 'zh' ] ] ) ], 'The language cookie comes before the browser' );
expect_same( [ false, true, true ], [ $prefers( 'zh', [ 'site_language' => 'en' ], [ 'cookie' => 'site_language' ] ), $prefers( 'zh', [ 'pll_language' => 'en' ], [ 'cookie' => 'site_language' ] ),
    $prefers( 'zh', [ 'pll_language' => 'en' ], [ 'cookie' => '' ] ) ], 'Only the cookie of the site counts' );
// 沒有開「偵測瀏覽器語言」時只看 cookie。
expect_same( [ true, true, false ], [ $prefers( 'en', [], [ 'browser' => [] ] ), $prefers( 'zh_TW', [], [ 'browser' => [] ] ), $prefers( 'zh', [ 'pll_language' => 'en' ], [ 'browser' => [] ] ) ],
    'The browser does not matter while detection is off' );

// 寫入端只接受乾淨請求。
expect_same( [ 'path' => '/product-category/soap/', 'variant' => 'd' ], Request::writerPath( $request, [], $config ), 'Write from a cookieless request' );
expect_same( 'm', Request::writerPath( array_replace( $request, [ 'HTTP_USER_AGENT' => $iphone ] ), [ '_ga' => '1', '_fbp' => '1', 'pys_landing_page' => 'x' ], $config )['variant'] ?? null, 'Write with analytics cookies only' );
// 從搜尋引擎、廣告或社群進站的訪客也補上快取：YS CART 在同一次渲染就把 ys_ec_src_attr 寫進 $_COOKIE，所以第一頁也算。
foreach ( $attribution as $name ) {
    expect_same( 'd', Request::writerPath( $request, [ $name => 'x', '_ga' => '1' ], $config )['variant'] ?? null, 'Write for a visitor with the attribution cookie ' . $name );
    expect_same( $fragmentsKey, Request::fragmentsWriterPath( $fragmentsServer, [ $name => 'x' ], $fragmentsConfig ), 'Write the fragments for a visitor with the attribution cookie ' . $name );
}
// 翻譯外掛記下訪客語言的 cookie：回訪的訪客都有。PHP 只用它決定要不要轉址；Polylang 用它決定語言的頁面另外標記（prefersLanguage()）。
foreach ( [ 'pll_language', 'linguise_lang', 'WG_CHOOSE_ORIGINAL', 'gt_auto_switch', 'conveythis-autoredirected' ] as $name ) {
    expect_same( [ true, 'd', $fragmentsKey ], [ Request::strippable( $tracked, [ $name => 'zh' ], $stripConfig, '/sale/' ), Request::writerPath( $request, [ $name => 'zh' ], $config )['variant'] ?? null,
        Request::fragmentsWriterPath( $fragmentsServer, [ $name => 'zh' ], $fragmentsConfig ) ], 'Write for a returning visitor with the language cookie ' . $name );
}
// 第三方腳本在瀏覽器裡設的識別碼（BROWSER_COOKIES）：WiserReview 評論工具、Brevo 的追蹤腳本、WPForms、Advanced WC Analytics。
// 回訪的訪客都帶著它們；頁面與一般訪客相同，照常補上快取。
// 最近看過的商品（VIEWED_COOKIES）：看過一件商品之後就有。PHP 會讀，寫入端說它會先拿掉（YSCache::startSharedRender()）時才照樣補上快取。
$viewed = [ 'woocommerce_recently_viewed', 'se-recently-viewed-products' ];
$browser = [ 'WR_UNQ_VID', 'WR_ACT_ARR', 'sib_cuid', '_wpfuuid', 'awca_ga4_session_id', ...$viewed ];
$stores = static fn ( array $cookies, array $hidden = [ 'woocommerce_recently_viewed', 'se-recently-viewed-products' ] ): array => [ Request::strippable( $tracked, $cookies, $stripConfig, '/sale/' ),
    Request::writerPath( $request, $cookies, $config, $hidden )['variant'] ?? null, Request::fragmentsWriterPath( $fragmentsServer, $cookies, $fragmentsConfig, $hidden ) ];
expect_same( $viewed, Request::VIEWED_COOKIES, 'The names a shared render hides' );
foreach ( $browser as $name ) {
    // 更新外掛後的兩秒內，OPcache 可能還留著舊版的 YSCache：它不會先拿掉清單，也沒有說它會。
    expect_same( in_array( $name, $viewed, true ) ? [ true, null, null ] : [ true, 'd', $fragmentsKey ], $stores( [ $name => 'x' ], [] ), 'Without hiding anything: ' . $name );
}
expect_same( [ true, 'd', $fragmentsKey ], $stores( array_fill_keys( $browser, 'x' ) + [ 'sbjs_session' => 'x', '_ga' => '1' ] ), 'Write for a returning visitor with all of them' );
foreach ( $browser as $name ) {
    expect_same( [ true, 'd', $fragmentsKey ], $stores( [ $name => 'x' ] ), 'Write for a returning visitor with ' . $name );
    // 名稱要完全相同：前後多字、大小寫不同，都是別的 cookie。
    foreach ( [ $name . '2', $name . '_email', 'x' . $name, strtr( $name, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ', 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz' ), substr( $name, 0, -1 ) ] as $other ) {
        expect_same( [ false, null, null ], $stores( [ $other => 'x' ] ), 'Only the exact name counts: ' . $other );
    }
    // 站方在「Cookie 排除」列出它時，以站方的設定為準。
    $denied = [ 'deny_cookies' => [ ...Request::DENY_COOKIES, $name ] ];
    expect_same( [ 'cookie', null ], [ $hit( $request, [ $name => 'x' ], $denied + $config ), Request::writerPath( $request, [ $name => 'x' ], $denied + $config, $viewed ) ], 'The exclusions of the site come first: ' . $name );
}
// 同時帶著別的 cookie 時照舊不寫入：Brevo 外掛的 PHP 會讀 email_id、session_id 與 tracking_email；不認得的名稱、登入、購物車、YS CART 工作階段。
foreach ( [ 'email_id', 'session_id', 'tracking_email', 'some_unknown_cookie', 'wordpress_logged_in_abc', 'wp-postpass_abc', 'woocommerce_items_in_cart', 'woocommerce_cart_hash',
    'wp_woocommerce_session_abc', 'ys_ec_session' ] as $name ) {
    expect_same( [ [ false, null, null ], [ false, null, null ] ], [ $stores( [ $name => 'x' ] ), $stores( array_fill_keys( $browser, 'x' ) + [ $name => 'x' ] ) ], 'Never write with ' . $name );
}
// PHP session cookie 是寫入候選（與 WP Rocket 相同）；渲染時有程式開啟這個 session 時，寫入端在輸出時放棄。
expect_same( 'd', Request::writerPath( $request, [ 'PHPSESSID' => 'abc', '_ga' => '1' ], $config )['variant'] ?? null, 'A PHP session cookie is a writer candidate' );
// WooCommerce「地理位置（支援頁面快取）」：所在地雜湊 cookie 只給 geolocation.js 讀，帶著它的訪客照常寫入 ?v= 的副本。
$geoRequest = array_replace( $request, [ 'REQUEST_URI' => '/shop/?v=84de8e2b14bb', 'QUERY_STRING' => 'v=84de8e2b14bb' ] );
expect_same( [ 'path' => '/shop/', 'variant' => 'd', 'query' => 'v=84de8e2b14bb' ], Request::writerPath( $geoRequest, [ 'woocommerce_geo_hash' => '84de8e2b14bb', '_ga' => '1' ], $config + [ 'cache_query' => [ 'v' ] ] ),
    'Write the location copy for a visitor with the WooCommerce geolocation cookie' );
expect_same( null, Request::writerPath( $geoRequest, [ 'woocommerce_geo_hash' => '84de8e2b14bb' ], $config ), 'Never write v where it is not cached' );
expect_same( null, Request::writerPath( $request, [ 'PHPSESSID' => 'abc' ], $config + [ 'session_name' => 'MYSESSID' ] ), 'Only the PHP session cookie name counts' );
expect_same( null, Request::writerPath( $request, [ 'woocommerce_items_in_cart' => '1' ], $cartAllowed ), 'Never write with a cart even when serving cart visitors' );
expect_same( null, Request::writerPath( array_replace( $request, [ 'REQUEST_URI' => '/product/starset/?utm_source=fb' ] ), [], $config ), 'Never write while tracking parameters are still in the request (the reader strips them first)' );
expect_same( null, Request::writerPath( array_replace( $request, [ 'QUERY_STRING' => 'x=1' ] ), [], $config ), 'Never write when the server reports a query' );
$productRequest = array_replace( $request, [ 'REQUEST_URI' => '/shop/?product=%E6%89%8B', 'QUERY_STRING' => 'product=%E6%89%8B' ] );
expect_same( [ 'path' => '/shop/', 'variant' => 'd', 'query' => 'product=%e6%89%8b' ], Request::writerPath( $productRequest, [], $queryConfig ), 'Write a cached parameter under its canonical query' );
expect_same( null, Request::writerPath( $productRequest, [], $config ), 'Never write a parameter that is not cached' );
expect_same( null, Request::writerPath( array_replace( $productRequest, [ 'QUERY_STRING' => 'product=other' ] ), [], $queryConfig ), 'Never write when the server query differs from the URL' );
expect_same( null, Request::writerPath( array_replace( $productRequest, [ 'REQUEST_URI' => '/shop/?product=abc&utm_source=fb', 'QUERY_STRING' => 'product=abc&utm_source=fb' ] ), [], $queryConfig ), 'Never write with tracking parameters left beside a cached one' );
expect_same( null, Request::writerPath( array_replace( $productRequest, [ 'REQUEST_URI' => '/shop/?product=abc&&', 'QUERY_STRING' => 'product=abc&&' ] ), [], $queryConfig ), 'Never write while empty segments are still in the request (the reader tidies them first)' );
expect_same( null, Request::writerPath( array_replace( $request, [ 'REQUEST_URI' => '/product/starset/?', 'QUERY_STRING' => '' ] ), [], $config ), 'Never write a bare question mark the reader left in place' );
expect_same( null, Request::writerPath( array_replace( $productRequest, [ 'REQUEST_URI' => '/shop/?product=%E6%89%8B%2D', 'QUERY_STRING' => 'product=%E6%89%8B%2D' ] ), [], $queryConfig ), 'Never write an encoded alias of a cached parameter' );
expect_same( 'd', Request::writerPath( $request, [ 'mysess' => '1' ], $config + [ 'session_name' => 'mysess' ] )['variant'] ?? null, 'The configured session cookie name is a writer candidate (the writer checks the render)' );

// 百分比編碼的大小寫不影響網址（RFC 3986）：WordPress 的連結是小寫，WordPress 的 HTTP 函式庫、Google 與通訊軟體常送大寫。
// 讀取與寫入都使用小寫的標準路徑，同一頁只存一份。
$upperEncoded = '/product-category/%E6%89%8B%E5%B7%A5%E7%9A%82/';
$lowerEncoded = '/product-category/%e6%89%8b%e5%b7%a5%e7%9a%82/';
expect_same( [ 'path' => $lowerEncoded, 'variant' => 'd' ], $hit( array_replace( $request, [ 'REQUEST_URI' => $upperEncoded ] ) ), 'Serve uppercase percent-encoding from the canonical path' );
expect_same( [ 'path' => $lowerEncoded, 'variant' => 'd', 'strip' => [ 'fbclid=abc' ] ], $hit( array_replace( $request, [ 'REQUEST_URI' => $lowerEncoded . '?fbclid=abc' ] ) ), 'The WordPress link keeps its path' );
expect_same( $lowerEncoded, Request::writerPath( array_replace( $request, [ 'REQUEST_URI' => $upperEncoded ] ), [], $config )['path'] ?? null, 'Write uppercase percent-encoding under the canonical path' );
// 別名不快取：英文大寫字母、把英數字或 - . _ ~ 編碼的寫法（/%73hop/ 與 /shop/ 是同一頁）。外人無法用它們製造新的鍵，讀取器也不拿掉它們的追蹤參數。
foreach ( [ '/Soap/', '/a%2Db/', '/%73hop/', '/s%68op/?product=abc', '/shop%2e/', '/a%7Eb/', '/%5Fx/', '/Ad-Landing/?utm_source=fb' ] as $alias ) {
    expect_same( 'path', Request::evaluate( array_replace( $request, [ 'REQUEST_URI' => $alias ] ), [], $config + [ 'cache_query' => [ 'product' ] ] ), 'Leave the alias to WordPress: ' . $alias );
}
expect_same( '/a%3ab/', Request::evaluate( array_replace( $request, [ 'REQUEST_URI' => '/a%3Ab/' ] ), [], $config )['path'] ?? null, 'Reserved characters stay encoded and only the hex is lowercased' );
// WordPress 把 slug 正規化（~ 拿掉、連續與前後的 - 去掉），這些寫法都是同一頁的別名，交給 WordPress。
foreach ( [ '/sh~op/', '/shop~/', '/shop--/', '/sample--page/', '/-shop/', '/shop-/', '/shop/abc-soap~/', '/~shop/?ys_ec_cat=soap' ] as $alias ) {
    expect_same( 'path', Request::evaluate( array_replace( $request, [ 'REQUEST_URI' => $alias ] ), [], $config + [ 'cache_query' => [ 'ys_ec_cat' ] ] ), 'Leave the slug alias to WordPress: ' . $alias );
}
// . 不在讀取器判斷：外掛產生的 .html 正式網址照常讀寫，/sample.page/ 這類寫法由寫入端以 WordPress 解析的 slug 擋下。
foreach ( [ '/sample-page.html', '/product/abc-soap.html', '/sample.page/' ] as $dotted ) {
    expect_same( true, is_array( Request::evaluate( array_replace( $request, [ 'REQUEST_URI' => $dotted ] ), [], $config ) ), 'Let the writer judge a dotted address: ' . $dotted );
}
// 前置 0 的頁碼是別名，WordPress 從來不會這樣寫。
foreach ( [ '/page/01/', '/category/news/page/001/', '/hello-world/comment-page-02/' ] as $alias ) {
    expect_same( 'path', Request::evaluate( array_replace( $request, [ 'REQUEST_URI' => $alias ] ), [], $config ), 'Leave the normalized alias to WordPress: ' . $alias );
}
// 零寬字元、軟連字號、彎引號、BOM、破折號、nbsp、項目符號等編碼字元可能是舊版 WordPress 存下的 slug：讀取器照常處理，
// 由寫入端以 WordPress 解析的結果判斷是不是別名（YSCacheAliases）。
foreach ( [ '/category/uncategorized%E2%80%8B/', '/shop/abc%e2%80%93soap/', '/shop/abc-soap%c2%ad/', '/shop/abc-soap%e2%80%99/', '/shop/abc-soap%ef%bb%bf/',
    '/bo%c3%97/', '/sample%c2%a0page/', '/%e6%89%8b%e5%b7%a5%e7%9a%82%e2%80%a2%e8%96%b0%e8%a1%a3%e8%8d%89/', '/gift%ef%bb%bf-box/', '/category/uncategorized%21/' ] as $legacy ) {
    expect_same( true, is_array( Request::evaluate( array_replace( $request, [ 'REQUEST_URI' => $legacy ] ), [], $config ) ), 'Let the writer judge an encoded slug: ' . $legacy );
}
foreach ( [ '/2026/01/05/hello/', '/007/', '/page/2/', '/hello-world/comment-page-2/', '/%e6%89%8b%e5%b7%a5%e7%9a%82/', '/%e2%84%96/' ] as $plain ) {
    expect_same( true, is_array( Request::evaluate( array_replace( $request, [ 'REQUEST_URI' => $plain ] ), [], $config ) ), 'Serve the address WordPress generates: ' . $plain );
}
foreach ( [ '/sale-2026/', '/a-b-c/', '/%e6%89%8b-%e5%b7%a5/' ] as $plain ) {
    expect_same( true, is_array( Request::evaluate( array_replace( $request, [ 'REQUEST_URI' => $plain ] ), [], $config ) ), 'Serve a WordPress-shaped slug: ' . $plain );
}
expect_same( '/~user/shop/', Request::evaluate( array_replace( $request, [ 'REQUEST_URI' => '/~user/shop/' ] ), [], $config + [ 'home_path' => '/~user/' ] )['path'] ?? null, 'The site address itself may contain ~' );
expect_same( 'path', Request::evaluate( array_replace( $request, [ 'REQUEST_URI' => '/~user/sh~op/' ] ), [], $config + [ 'home_path' => '/~user/' ] ), 'Aliases below the site address are still refused' );
expect_same( '/2026/11/hello.html', Request::evaluate( array_replace( $request, [ 'REQUEST_URI' => '/2026/11/hello.html' ] ), [], $config )['path'] ?? null, 'Allow dots in a permalink' );

// gzip 協商。
expect_same( true, Request::acceptsGzip( 'gzip, deflate, br, zstd' ), 'Chrome accepts gzip' );
expect_same( true, Request::acceptsGzip( 'br;q=1.0, gzip;q=0.8, *;q=0.1' ), 'Weighted gzip' );
expect_same( false, Request::acceptsGzip( 'gzip;q=0, br' ), 'gzip refused by q=0' );
expect_same( false, Request::acceptsGzip( '' ), 'No header means identity' );
expect_same( true, Request::acceptsGzip( '*' ), 'Wildcard accepts gzip' );
expect_same( false, Request::acceptsGzip( 'identity' ), 'Identity only' );

// regex: 開頭的排除規則（從 WP Rocket、FlyingPress 接手的正規式）：路徑要整段符合，cookie 名稱與 User-Agent 比對任何位置，都不分大小寫。
expect_same( [ '/(a|b)/.+', '^x$', null, null ], [ Request::regexSource( 'regex:/(a|b)/.+' ), Request::regexSource( '  REGEX: ^x$ ' ), Request::regexSource( '/regex:/x' ), Request::regexSource( '/news/*' ) ],
    'Read the pattern behind regex:' );
foreach ( [
    [ '/(news|event)/.+', '/news/fair/', true ], [ '/(news|event)/.+', '/NEWS/fair', true ], [ '/(news|event)/.+', '/newsroom/', false ], [ '/(news|event)/.+', '/en/news/fair/', false ],
    // 結尾的斜線可有可無，與其他路徑規則相同；選項兩側都受整段比對限制。
    [ '/shop', '/shop/', true ], [ '/a|/b', '/b/', true ], [ '/a|/b', '/b/c/', false ], [ '/tag/[0-9]+', '/tag/2026/', true ], [ '/tag/[0-9]+', '/tag/spring/', false ],
    // 中文以解碼後的路徑比對，字元集合照文字而不是位元組。
    [ '/[手工]+皂/.*', '/%e6%89%8b%e5%b7%a5%e7%9a%82/a/', true ], [ '/%e6%89%8b.*', '/%e6%89%8b%e5%b7%a5%e7%9a%82/', true ], [ '/(?<year>\d{4})/.*', '/2026/hello/', true ],
    // 寫錯的正規式（只有程式直接存設定才會有）：寧可不快取。
    [ '/(news', '/other/', true ], [ '', '/other/', true ],
] as [ $source, $path, $expected ] ) {
    expect_same( $expected, Request::pathListed( [ '/members/*', 'regex:' . $source ], $path ), 'Match a regex: path rule: ' . $source . ' on ' . $path );
}
$cookied = array_replace( $request, [ 'HTTP_COOKIE' => 'member_tier_7=gold' ] );
foreach ( [ [ 'tier_[0-9]+$', 'cookie' ], [ '^MEMBER_', 'cookie' ], [ '^tier_', null ], [ 'tier_[a-z]+$', null ] ] as [ $source, $reason ] ) {
    $answer = $hit( $cookied, [ 'member_tier_7' => 'gold' ], $config + [ 'deny_cookie_patterns' => [ $source ] ] );
    expect_same( $reason, is_array( $answer ) ? null : $answer, 'Compare cookie names with a pattern: ' . $source );
}
expect_same( true, is_array( $hit( $cookied, [ 'member_tier_7' => 'gold' ], $config ) ), 'The same cookie is served without the pattern' );
// 外掛在這次請求才寫進 $_COOKIE 的名稱：符合排除規則的一律保留（照舊不寫入）。
expect_same( [ 'member_tier_7' ], array_keys( Request::sentCookies( [ 'member_tier_7' => 'gold', 'swpm_session' => 'x' ], '', [ 'deny_cookies' => [ 'wordpress_logged_in_' ], 'deny_cookie_patterns' => [ '_tier_' ] ] ) ),
    'Keep a cookie that a pattern excludes' );
foreach ( [ [ 'regex:Chrome.*Safari', 'agent' ], [ 'regex:chrome/\d+', 'agent' ], [ 'regex:^Chrome', null ], [ 'Chrome.*Safari', null ], [ 'windows nt', 'agent' ] ] as [ $rule, $reason ] ) {
    $answer = $hit( $request, [], $config + [ 'deny_agents' => [ $rule ] ] );
    expect_same( $reason, is_array( $answer ) ? null : $answer, 'Compare the User-Agent with a pattern: ' . $rule );
    $answer = Request::fragmentsRequest( array_replace( $request, [ 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/?wc-ajax=get_refreshed_fragments' ] ), [],
        $config + [ 'deny_agents' => [ $rule ], 'woo_fragments' => true, 'fragments_homes' => [ '/' ] ] );
    expect_same( $reason, is_array( $answer ) ? null : $answer, 'And for the mini-cart request: ' . $rule );
}

echo "Early request checks passed.\n";
