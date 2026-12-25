<?php

use YangSheep\Cache\YSCacheEarlyRequest;
use YangSheep\Cache\YSCacheEarlyStore;

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

function expect_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
    }
}

function stored_html( ?array $entry ): ?string {
    return $entry === null ? null : gzdecode( $entry['body'] );
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-early-test-' . bin2hex( random_bytes( 8 ) );
define( 'ABSPATH', $root . '/public/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
$_SERVER['DOCUMENT_ROOT'] = ABSPATH;
if ( ! mkdir( WP_CONTENT_DIR, 0700, true ) ) {
    throw new RuntimeException( 'Could not create the fixture document root.' );
}

try {
    require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
    require dirname( __DIR__ ) . '/src/YSCacheEarlyRequest.php';
    $directory = $root . '/storage';
    $host = 'store.example.test';
    $path = '/guest-page/';

    expect_same( false, YSCacheEarlyStore::initialize( ABSPATH . 'cache' ), 'Reject storage within the document root' );
    expect_same( false, YSCacheEarlyStore::initialize( $root . '/missing-parent/cache' ), 'Reject an unverified nonexistent parent' );
    expect_same( true, YSCacheEarlyStore::initialize( $directory ), 'Create an isolated directory and initial generation' );

    $html = '<!doctype html><html><body><h1>Static fixture</h1><script>var awdr_params={"nonce":"f00ba4"};</script>'
        . '<button data-nonce="abc123" data-wishlist-nonce="def456">Like</button></body></html>';
    $headers = [
        'Content-Type: text/html; charset=UTF-8',
        'Content-Security-Policy: upgrade-insecure-requests;',
        'Permissions-Policy: camera=(), geolocation=(self)',
        'Strict-Transport-Security: max-age=63072000',
        'Permissions-Policy: microphone=(), payment=(self)',
        "Content-Security-Policy: base-uri 'self';",
        'X-Frame-Options: SAMEORIGIN',
    ];
    $snapshot = YSCacheEarlyStore::snapshot( $directory, $path );
    expect_same( true, is_array( $snapshot ), 'Capture a new page generation before rendering' );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, $path, $snapshot, [ ...$headers, 'X-Unrelated-Application: fixture', 'X-YS-Cache-Early: miss' ], $html, 600, 'd' ), 'Write a safe finished response with guest nonces' );
    $entry = YSCacheEarlyStore::read( $directory, $host, $path, 'd' );
    expect_same( $headers, $entry['headers'] ?? null, 'Replay only allowlisted security headers' );
    expect_same( $html, stored_html( $entry ), 'Store the exact HTML gzip-compressed' );
    expect_same( 'gzip', $entry['encoding'], 'Mark the encoding' );
    expect_same( substr( hash( 'sha256', $html ), 0, 32 ), $entry['etag'], 'Derive a stable ETag from the HTML' );
    expect_same( true, $entry['expires'] - time() > 590 && $entry['expires'] - time() <= 600, 'Keep the requested lifetime' );
    expect_same( true, abs( $entry['created'] - time() ) <= 10, 'Report when the copy was made' );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, trim( $path, '/' ), 'd' ), 'Deny a noncanonical alternate path' );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, rtrim( $path, '/' ), 'd' ), 'Never reuse the body for the trailing slash alias' );
    expect_same( null, YSCacheEarlyStore::read( $directory, 'other.example.test', $path, 'd' ), 'Never reuse the body for a second host' );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, $path, 'm' ), 'Never reuse the desktop body for phones' );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, $path, $snapshot, $headers, $html, 600, 'm' ), 'Write the phone variant' );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, $path, $snapshot, $headers, $html, 999999, 'd' ), 'Accept an over-long lifetime' );
    expect_same( true, YSCacheEarlyStore::read( $directory, $host, $path, 'd' )['expires'] - time() <= YSCacheEarlyStore::MAX_TTL, 'Clamp lifetimes to the 12-hour nonce window' );

    // Polylang 依訪客偏好決定語言的頁面：標記隨副本保存。沒有標記的副本（含舊版寫入的）是空陣列，與舊版的格式相同。
    $preference = [ 'cookie' => 'pll_language', 'default' => 'zh', 'browser' => [ 'zh' => 'zh-TW', 'en' => 'en-US' ] ];
    $marked = '/marked-page/';
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, $marked, YSCacheEarlyStore::snapshot( $directory, $marked ), $headers, $html, 600, 'd', '', null, '', $preference ), 'Write a copy for visitors of one language' );
    expect_same( [ $preference, [] ], [ YSCacheEarlyStore::read( $directory, $host, $marked, 'd' )['language'], YSCacheEarlyStore::read( $directory, $host, $path, 'd' )['language'] ], 'Keep the language mark with the copy' );
    $markedKey = hash( 'sha256', $host . "\n" . $marked . "\nd" );
    $markedFile = $directory . '/' . substr( $markedKey, 0, 2 ) . '/' . $markedKey . '.page';
    $markedRecord = (string) file_get_contents( $markedFile );
    $plainKey = hash( 'sha256', $host . "\n" . $path . "\nd" );
    expect_same( [ true, false ], [ str_contains( $markedRecord, '"language":' ), str_contains( (string) file_get_contents( $directory . '/' . substr( $plainKey, 0, 2 ) . '/' . $plainKey . '.page' ), '"language":' ) ],
        'A copy without a mark keeps the format of earlier versions' );
    file_put_contents( $markedFile, (string) preg_replace( '~"language":\{.*?\}\}~', '"language":"zh"', $markedRecord, 1 ) );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, $marked, 'd' ), 'Refuse a copy whose language mark is damaged' );

    // 標準路徑：百分比編碼的十六進位一律小寫；只差在大小寫的寫法共用同一份，其他字元不變。
    expect_same( '/%e6%89%8b%e5%b7%a5%e7%9a%82/', YSCacheEarlyStore::canonicalPath( '/%E6%89%8B%E5%B7%A5%E7%9A%82/' ), 'Lowercase percent-encoded octets' );
    expect_same( '/a%2db/x%3a/', YSCacheEarlyStore::canonicalPath( '/a%2Db/x%3A/' ), 'Never decode an octet, only lowercase it' );
    expect_same( '/Soap/', YSCacheEarlyStore::canonicalPath( '/Soap/' ), 'Keep letters outside percent-encoding' );
    $upper = '/%E6%89%8B%E5%B7%A5%E7%9A%82/';
    $lower = '/%e6%89%8b%e5%b7%a5%e7%9a%82/';
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, $upper, YSCacheEarlyStore::snapshot( $directory, $upper ), $headers, $html, 600, 'd' ), 'Write from an uppercase-encoded request' );
    expect_same( $html, stored_html( YSCacheEarlyStore::read( $directory, $host, $lower, 'd' ) ), 'Visitors following the lowercase WordPress link hit the same entry' );
    expect_same( true, YSCacheEarlyStore::read( $directory, $host, $lower, 'd' ) !== null, 'Preload finds the entry under the permalink path' );
    expect_same( $html, stored_html( YSCacheEarlyStore::read( $directory, $host, '/%E6%89%8b%E5%B7%A5%E7%9A%82/', 'd' ) ), 'Mixed-case encoding reads the same entry' );
    expect_same( true, YSCacheEarlyStore::initialize( $directory ), 'Repeated initialization keeps existing generations' );
    expect_same( $snapshot, YSCacheEarlyStore::snapshot( $directory, $path ), 'Do not rotate the generation on initialization' );

    foreach ( [
        'Set-Cookie: synthetic-session=1',
        'Pragma: no-cache',
        'Vary: Cookie',
        'Vary: Accept, Cookie',
        'Vary: accept, content-type, user-agent',
        'Vary: Accept-Language',
        'Vary: *',
        'X-Frame-Options: DENY',
        "Content-Security-Policy-Report-Only: script-src 'nonce-synthetic'",
        'Location: /elsewhere/',
        "X-Frame-Options: SAMEORIGIN\r\nSet-Cookie: synthetic=1",
    ] as $header ) {
        expect_same( false, YSCacheEarlyStore::write( $directory, $host, $path, $snapshot, [ ...$headers, $header ], $html, 60, 'd' ), 'Reject unsafe response headers: ' . $header );
    }
    // 已連線的 Jetpack 在每個前台頁面送出 Vary: accept, content-type（Request::is_frontend()，已有的 Vary 併在後面）。寫入端只存一般瀏覽器
    // 請求的 HTML（JSON、XML 請求不寫入），所以同一份副本不會因這兩個請求標頭而不同。副本不存這個 Vary，讀取器命中時送出自己的。
    foreach ( [ [ 'Vary: accept, content-type' ], [ 'Vary: Content-Type,Accept' ], [ 'Vary: Accept-Encoding', 'Vary: accept, content-type, accept-encoding' ] ] as $vary ) {
        $label = implode( ' | ', $vary );
        expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/jetpack/', YSCacheEarlyStore::snapshot( $directory, '/jetpack/' ), [ ...$headers, ...$vary ], $html, 60, 'd' ),
            'Store a page that varies only by the type a request accepts: ' . $label );
        expect_same( [ ...$headers, ...( $vary[0] === 'Vary: Accept-Encoding' ? [ 'Vary: Accept-Encoding' ] : [] ) ], YSCacheEarlyStore::read( $directory, $host, '/jetpack/', 'd' )['headers'] ?? null,
            'The copy does not keep that Vary: ' . $label );
        // 但記下這一頁依請求的類型協商（ActivityPub 對 JSON 請求回 JSON）：讀取器把 JSON、XML 請求交給 WordPress。
        expect_same( true, YSCacheEarlyStore::read( $directory, $host, '/jetpack/', 'd' )['negotiated'] ?? null, 'Remember that the page negotiates: ' . $label );
    }
    foreach ( [ [ 'Vary: Accept' ], [ 'Vary: Accept-Encoding', 'Vary: Accept' ], [ 'Vary: Content-Type' ] ] as $vary ) {
        expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/actor/', YSCacheEarlyStore::snapshot( $directory, '/actor/' ), [ ...$headers, ...$vary ], $html, 60, 'd' )
            && ( YSCacheEarlyStore::read( $directory, $host, '/actor/', 'd' )['negotiated'] ?? null ) === true, 'Remember a page that negotiates by ' . implode( ' | ', $vary ) );
    }
    // 只因壓縮而變（或沒有 Vary）的頁面不必記，項目格式與舊版相同。
    foreach ( [ [], [ 'Vary: Accept-Encoding' ], [ 'Vary: accept-encoding' ] ] as $vary ) {
        expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/plain/', YSCacheEarlyStore::snapshot( $directory, '/plain/' ), [ ...$headers, ...$vary ], $html, 60, 'd' ), 'Store a plain page' );
        expect_same( false, YSCacheEarlyStore::read( $directory, $host, '/plain/', 'd' )['negotiated'] ?? null, 'A page that only varies by encoding does not negotiate: ' . implode( ' | ', $vary ) );
        $files = glob( $directory . '/*/*.page' ) ?: [];
        $lines = array_map( static fn ( string $file ): string => (string) strstr( (string) file_get_contents( $file ), "\n", true ), $files );
        expect_same( [], array_values( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, '"/plain/"' ) && str_contains( $line, 'negotiated' ) ) ),
            'The entry of a plain page keeps the older format' );
    }
    // 外掛以 header( …, false ) 再送一次同一行標頭：副本只存一行。同一個標頭有兩個不同的值時不知道瀏覽器用哪一個（上面的 X-Frame-Options: DENY），不寫入。
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/repeated/', YSCacheEarlyStore::snapshot( $directory, '/repeated/' ),
        [ ...$headers, 'X-Frame-Options: SAMEORIGIN', 'Strict-Transport-Security: max-age=63072000' ], $html, 60, 'd' ), 'Store a page whose security headers repeat' );
    expect_same( $headers, YSCacheEarlyStore::read( $directory, $host, '/repeated/', 'd' )['headers'] ?? null, 'Keep one line of a repeated header' );
    // Facebook 粉絲專頁的嵌入碼這類外部腳本帶著固定的 nonce 屬性，網站沒有用 nonce 型 CSP：這個屬性沒有作用，照常寫入。
    $facebook = '<script async defer crossorigin="anonymous" src="https://connect.facebook.net/zh_TW/sdk.js#xfbml=1&version=v18.0" nonce="AbCdEf12"></script>';
    foreach ( [
        'an external script' => '<!doctype html><html><body><div id="fb-root"></div>' . $facebook . '</body></html>',
        'a preloaded file' => '<!doctype html><html><head><link rel="preload" as="script" href="/app.js" nonce="x"></head><body></body></html>',
        'an external module next to inline code' => '<!doctype html><html><body><script>var a = "<b>";</script><script type="module" src="/app.js" nonce="x"></script></body></html>',
        'a policy without nonces' => '<!doctype html><html><head><meta http-equiv="Content-Security-Policy" content="upgrade-insecure-requests"></head><body>' . $facebook . '</body></html>',
        'a nonce only mentioned in an attribute value' => '<!doctype html><html><body><script data-help="send the nonce=value pair">run()</script></body></html>',
    ] as $label => $page ) {
        expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/fixed-nonce/', YSCacheEarlyStore::snapshot( $directory, '/fixed-nonce/' ), $headers, $page, 60, 'd' ), 'Store a fixed nonce on ' . $label );
    }
    // 內嵌的 <script>、<style> 帶 nonce，或頁面以 <meta> 宣告帶 nonce 的 CSP：nonce 屬於這一次回應（網頁伺服器送出的 CSP 標頭 WordPress 看不到）。
    foreach ( [
        '<html><script nonce="synthetic"></script></html>',
        '<!doctype html><html><body><style nonce="x"></style></body></html>',
        '<!doctype html><html><body><script type="module" nonce="x">import "/app.js";</script></body></html>',
        '<!doctype html><html><body><SCRIPT NONCE=x>run()</SCRIPT></body></html>',
        '<!doctype html><html><body><script data-note="a>b" nonce="x">run()</script></body></html>',
        '<!doctype html><html><body><script data-src="/app.js" nonce="x">run()</script></body></html>',
        '<!doctype html><html><body><script data-note="x src=y" nonce="x">run()</script></body></html>',
        '<!doctype html><html><body><script data-note=it\'s nonce="x">run()</script></body></html>',
        '<!doctype html><html><head><meta http-equiv="Content-Security-Policy" content="script-src \'nonce-AbCdEf12\'"></head><body>' . $facebook . '</body></html>',
        '<!doctype html><html><head><meta content="script-src \'nonce-x\'" http-equiv=content-security-policy></head><body></body></html>',
        '<!doctype html><html><body><div data-ys-ec-partition-key="abc"></div></body></html>',
        '<!doctype html><html><body><div data-ys-ec-partition-key="frozen" data-ys-ec-partition-generation="0"></div></body></html>',
        '<!doctype html><html><body><div data-ys-ec-partition-key="default" data-ys-ec-partition-generation="1"></div></body></html>',
        '<!doctype html><html><body><div data-ys-ec-partition-key="default" data-ys-ec-partition-generation="01"></div></body></html>',
        '<!doctype html><html><body><div data-ys-ec-partition-key=default data-ys-ec-partition-generation=3></div></body></html>',
        '<!doctype html><html><body><div data-ys-ec-partition-key="default" data-ys-ec-partition-generation="0"></div><div data-ys-ec-partition-key="default" data-ys-ec-partition-generation="7"></div></body></html>',
        '<!doctype html><html><body><div data-ys-ec-partition-key="default"data-ys-ec-partition-generation="7"></div></body></html>',
        "<!doctype html><html><body><div id='m'data-ys-ec-partition-key=\"frozen\"></div></body></html>",
        '<!doctype html><html><body>truncated',
    ] as $unsafe ) {
        expect_same( false, YSCacheEarlyStore::write( $directory, $host, '/unsafe/', YSCacheEarlyStore::snapshot( $directory, '/unsafe/' ), $headers, $unsafe, 60, 'd' ), 'Reject response-specific or incomplete HTML: ' . $unsafe );
    }
    // YS CART 開多溫層的網站，每一頁的迷你購物車都印分區屬性。還沒有購物車的訪客一律是 default 與 0（購物車一建立，世代就從 1 開始），
    // 人人相同，不能因此讓整個網站都沒有快取（ys-cart#32）；上面其他的值屬於單一訪客。
    $emptyCart = '<!doctype html><html><body><div class="ys-ec-mini-cart" id="ys-ec-mini-cart" data-nonce="a1b2c3d4e5"
     data-ys-ec-partition-key="default" data-ys-ec-partition-generation="0"><span>0</span></div></body></html>';
    expect_same( [ true, $emptyCart ], [ YSCacheEarlyStore::write( $directory, $host, '/no-cart-yet/', YSCacheEarlyStore::snapshot( $directory, '/no-cart-yet/' ), $headers, $emptyCart, 60, 'd' ),
        (string) gzdecode( (string) ( YSCacheEarlyStore::read( $directory, $host, '/no-cart-yet/', 'd' )['body'] ?? '' ) ) ], 'Store the page of a visitor who has no cart yet on a shop with temperature zones' );
    // 內嵌的樣式與程式提到這兩個屬性（人人相同），不是某位訪客的值。
    $mentions = str_replace( '</body>', '<style>[data-ys-ec-partition-key="frozen"]{color:blue}</style><script>document.querySelector("[data-ys-ec-partition-generation]")</script></body>', $emptyCart );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/no-cart-yet/', YSCacheEarlyStore::snapshot( $directory, '/no-cart-yet/' ), $headers, $mentions, 60, 'd' ), 'Styles and scripts that mention the attributes are the same for everybody' );
    // storable()：寫入失敗時分辨原因。內容、標頭或大小讓這份回應永遠不能存時是 false（寫入端標成 BYPASS）；渲染期間被清除、鎖被占住是暫時的，
    // 仍是 true（維持 MISS，下一次請求再寫入）。
    expect_same( true, YSCacheEarlyStore::storable( $host, $path, $snapshot, $headers, $html, 60, 'd' ), 'A page that can be stored' );
    $noise = '<!doctype html><html><body><p>' . base64_encode( random_bytes( 1200000 ) ) . '</p></body></html>';
    foreach ( [
        'an inline nonce' => [ $headers, str_replace( '</body>', '<script nonce="x">run()</script></body>', $html ) ],
        'two different values of one header' => [ [ ...$headers, 'X-Frame-Options: DENY' ], $html ],
        'a request to clear site data' => [ [ ...$headers, 'Clear-Site-Data: "cache"' ], $html ],
        'a page that does not shrink under the stored limit' => [ $headers, $noise ],
        'an incomplete page' => [ $headers, '<!doctype html><html><body>truncated' ],
    ] as $label => [ $refusedHeaders, $refusedHtml ] ) {
        expect_same( false, YSCacheEarlyStore::storable( $host, $path, $snapshot, $refusedHeaders, $refusedHtml, 60, 'd' ), 'Never storable: ' . $label );
        expect_same( false, YSCacheEarlyStore::write( $directory, $host, $path, YSCacheEarlyStore::snapshot( $directory, $path ), $refusedHeaders, $refusedHtml, 60, 'd' ), 'Never written: ' . $label );
    }
    $lock = fopen( $directory . '/.lock', 'r+b' );
    expect_same( true, flock( $lock, LOCK_EX ), 'Hold the store lock as another request would' );
    expect_same( [ false, true ], [ YSCacheEarlyStore::write( $directory, $host, '/busy/', YSCacheEarlyStore::snapshot( $directory, '/busy/' ), $headers, $html, 60, 'd' ),
        YSCacheEarlyStore::storable( $host, '/busy/', YSCacheEarlyStore::snapshot( $directory, '/busy/' ), $headers, $html, 60, 'd' ) ], 'A busy lock is only a passing refusal' );
    flock( $lock, LOCK_UN );
    fclose( $lock );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/busy/', YSCacheEarlyStore::snapshot( $directory, '/busy/' ), $headers, $html, 60, 'd' ), 'The next request writes once the lock is free' );
    expect_same( false, YSCacheEarlyStore::write( $directory, $host, $path, $snapshot, [ 'Content-Type: application/json' ], $html, 60, 'd' ), 'Reject non-HTML response' );
    expect_same( false, YSCacheEarlyStore::write( $directory, $host, $path, $snapshot, $headers, $html, 60, 'D/../x' ), 'Reject malformed variants' );

    // WooCommerce 迷你購物車片段（購物車是空的）：只能以 FRAGMENTS_QUERY 存成 JSON，頁面的鍵不收 JSON，片段的鍵也不收 HTML。
    $fq = YSCacheEarlyStore::FRAGMENTS_QUERY;
    $homeSnapshot = YSCacheEarlyStore::snapshot( $directory, '/' );
    $json = '{"fragments":{"div.widget_shopping_cart_content":"<div class=\"widget_shopping_cart_content\"><p>No products in the cart.<\/p><\/div>","span.count":"<span class=\"count\">0<\/span>"},"cart_hash":""}';
    $jsonHeaders = [ 'Content-Type: application/json; charset=UTF-8' ];
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/', $homeSnapshot, $jsonHeaders, $json, 600, 'd', '', null, $fq ), 'Write the empty-cart fragments as JSON' );
    $fragmentsEntry = YSCacheEarlyStore::read( $directory, $host, '/', 'd', $fq );
    expect_same( [ $json, $jsonHeaders ], [ gzdecode( $fragmentsEntry['body'] ), $fragmentsEntry['headers'] ], 'Read the fragments back with their JSON content type' );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, '/', 'd' ), 'The page key of the home path never returns the fragments' );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, '/', 'm', $fq ), 'Fragments are stored per device like pages' );
    foreach ( [
        'an HTML body' => [ $jsonHeaders, $html ],
        'an HTML content type' => [ $headers, $json ],
        'a cart with items' => [ $jsonHeaders, str_replace( '"cart_hash":""', '"cart_hash":"a1b2c3"', $json ) ],
        'an error reply' => [ $jsonHeaders, '{"error":true,"fragments":{}}' ],
        'no fragments' => [ $jsonHeaders, '{"cart_hash":""}' ],
        'a per-response script nonce' => [ $jsonHeaders, str_replace( '<p>', '<script nonce=\"abc\"><\/script><p>', $json ) ],
        'invalid JSON' => [ $jsonHeaders, '{"fragments":' ],
        'the item of another zone' => [ $jsonHeaders, str_replace( '<p>', '<p data-ys-ec-partition-key=\\"frozen\\">', $json ) ],
        'the item of another zone right after a quote' => [ $jsonHeaders, str_replace( '<p>', '<p class=\\"item\\"data-ys-ec-partition-key=\\"frozen\\">', $json ) ],
        'the item of another zone on a line of its own' => [ $jsonHeaders, str_replace( '<p>', '<p\\ndata-ys-ec-partition-generation=\\"3\\">', $json ) ],
        'TranslatePress markers' => [ $jsonHeaders, str_replace( 'No products in the cart.', '#!trpst#trp-gettext data-trpgettextoriginal=0#!trpen#No products#!trpst#\/trp-gettext#!trpen#', $json ) ],
    ] as $label => [ $fragmentHeaders, $fragmentBody ] ) {
        expect_same( false, YSCacheEarlyStore::write( $directory, $host, '/', $homeSnapshot, $fragmentHeaders, $fragmentBody, 600, 'm', '', null, $fq ), 'Reject fragments with ' . $label );
    }
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/', $homeSnapshot, $jsonHeaders, str_replace( '<p>', '<script src=\"\/cart.js\" nonce=\"abc\"><\/script><p>', $json ), 600, 'm', '', null, $fq ),
        'Write fragments with a fixed nonce on an external script' );
    expect_same( false, YSCacheEarlyStore::write( $directory, $host, '/', $homeSnapshot, $jsonHeaders, $json, 600, 'd' ), 'Never store JSON under the page key' );
    expect_same( true, YSCacheEarlyStore::invalidatePath( $directory, '/' ) && YSCacheEarlyStore::read( $directory, $host, '/', 'd', $fq ) === null, 'Purging the home page clears the fragments too' );
    expect_same( false, YSCacheEarlyStore::write( $directory, $host, '/wp-admin/', YSCacheEarlyStore::snapshot( $directory, '/wp-admin/' ) ?? [], $headers, $html, 60, 'd' ), 'Reject private paths' );

    // 群組世代：清除分類時連同分頁與兩種裝置一起失效，其他路徑不受影響。
    $category = '/product-category/soap/';
    $page2 = '/product-category/soap/page/2/';
    foreach ( [ $category, $page2 ] as $route ) {
        foreach ( [ 'd', 'm' ] as $device ) {
            expect_same( true, YSCacheEarlyStore::write( $directory, $host, $route, YSCacheEarlyStore::snapshot( $directory, $route ), $headers, $html, 600, $device ), 'Seed ' . $route . ' ' . $device );
        }
    }
    $other = '/another-page/';
    $otherSnapshot = YSCacheEarlyStore::snapshot( $directory, $other );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, $other, $otherSnapshot, $headers, $html, 600, 'd' ), 'Write an unrelated path' );
    expect_same( '/product-category/soap', YSCacheEarlyStore::groupPath( $page2 ), 'Pagination shares the archive group' );
    expect_same( '/', YSCacheEarlyStore::groupPath( '/page/3/' ), 'Home pagination shares the home group' );
    $before = YSCacheEarlyStore::snapshot( $directory, $category );
    expect_same( true, YSCacheEarlyStore::invalidatePath( $directory, '/product-category/soap' ), 'Purge a normalized archive path' );
    foreach ( [ $category, $page2 ] as $route ) {
        foreach ( [ 'd', 'm' ] as $device ) {
            expect_same( null, YSCacheEarlyStore::read( $directory, $host, $route, $device ), 'Purge archive pages and both devices: ' . $route . ' ' . $device );
        }
    }
    expect_same( false, YSCacheEarlyStore::write( $directory, $host, $category, $before, $headers, $html, 600, 'd' ), 'Do not publish an in-flight response from before the purge' );
    // 覆蓋率統計只讀中繼資料：清除後的世代、別的變體與別的主機都不算已快取。
    expect_same( [ false, true, false, false ], [ YSCacheEarlyStore::cached( $directory, $host, $category, 'd' ), YSCacheEarlyStore::cached( $directory, $host, $other, 'd' ),
        YSCacheEarlyStore::cached( $directory, $host, $other, 'm' ), YSCacheEarlyStore::cached( $directory, 'other.example.test', $other, 'd' ) ], 'Count only current entries for coverage' );
    // 安全政策改變後讀取器拒送舊副本：預載要重新產生，覆蓋率也不算它們。
    $otherPolicy = str_repeat( 'a', 64 );
    expect_same( [ true, false, '' ], [ YSCacheEarlyStore::cached( $directory, $host, $other, 'd', '' ), YSCacheEarlyStore::cached( $directory, $host, $other, 'd', $otherPolicy ),
        YSCacheEarlyStore::read( $directory, $host, $other, 'd' )['policy'] ], 'Treat copies written under another security policy as missing' );
    expect_same( $html, stored_html( YSCacheEarlyStore::read( $directory, $host, $other, 'd' ) ), 'Preserve unrelated paths on a scoped purge' );
    // 只差結尾斜線的那一頁：WordPress 說會轉過去（寫入之後才補記）、還有效，才回傳它的路徑（讀取器據此直接轉址）。兩種固定網址（有或
    // 沒有結尾斜線）都一樣。
    $moves = static fn ( string $from, string $device = 'd', ?string $of = null ): ?string => YSCacheEarlyStore::otherSlash( $directory, $of ?? $host, $from, $device );
    foreach ( [ '/slash/soap/' => '/slash/soap', '/slash/oil' => '/slash/oil/', '/slash/%e7%9a%82/' => '/slash/%E7%9A%82' ] as $route => $typed ) {
        $asked = YSCacheEarlyStore::snapshot( $directory, $route );
        expect_same( [ true, null, true, $route ], [ YSCacheEarlyStore::write( $directory, $host, $route, $asked, $headers, $html, 600, 'd' ), $moves( $typed ),
            YSCacheEarlyStore::redirectsHere( $directory, strtoupper( $host ), str_replace( '%e7%9a%82', '%E7%9A%82', $route ), 'd', $asked ), YSCacheEarlyStore::canonicalPath( (string) $moves( $typed ) ) ], 'Find the page whose address differs by the final slash: ' . $typed );
    }
    expect_same( [ null, null, null, null, null ], [ $moves( '/slash/soap', 'm' ), $moves( '/slash/soap', 'd', 'other.example.test' ), $moves( '/slash/none' ), $moves( rtrim( $other, '/' ) ), $moves( '/' ) ],
        'Only the same device and host, a stored page that WordPress redirects to, and never the home page' );
    $slashKey = hash( 'sha256', $host . "\n/slash/soap/\nd" );
    $slashFile = $directory . '/' . substr( $slashKey, 0, 2 ) . '/' . $slashKey . '.page';
    $slashRecord = (string) file_get_contents( $slashFile );
    // 只改那一個位元組：內容、大小都不變，檔案照樣讀得出來。
    expect_same( [ 1, 0, $html ], [ substr_count( $slashRecord, '"slash":1,' ), substr_count( $slashRecord, '"slash":0,' ), stored_html( YSCacheEarlyStore::read( $directory, $host, '/slash/soap/', 'd' ) ) ], 'The answer is noted in the stored copy' );
    foreach ( [ 'expired' => [ '~"expires":\d+~', '"expires":' . ( time() - 1 ) ], 'no answer' => [ '~"slash":1~', '"slash":0' ], 'an answer of another version' => [ '~"slash":1~', '"slash":true' ],
        'a language of its own' => [ '~"slash":1~', '"slash":1,"language":' . json_encode( $preference ) ] ] as $label => [ $from, $to ] ) {
        file_put_contents( $slashFile, (string) preg_replace( $from, $to, $slashRecord, 1 ) );
        expect_same( null, $moves( '/slash/soap' ), 'Do not redirect to a page with ' . $label );
    }
    file_put_contents( $slashFile, $slashRecord );
    // 答案屬於問的時候那一份：在它之後換上的副本、已經清除的頁面、別的變體與不存在的頁面都不補記，也不會動到檔案。
    $before = YSCacheEarlyStore::snapshot( $directory, '/slash/soap/' );
    expect_same( [ '/slash/soap/', true, null ], [ $moves( '/slash/soap' ), YSCacheEarlyStore::invalidatePath( $directory, '/slash/soap/' ), $moves( '/slash/soap' ) ], 'A purged page may have moved' );
    // 修改時間也不能動：它是這份副本最後還有效的時間。
    $after = YSCacheEarlyStore::snapshot( $directory, '/slash/soap/' );
    $unanswered = str_replace( '"slash":1,', '"slash":0,', $slashRecord );
    $lastValid = time() - 10;
    foreach ( [ 'rendered before the purge' => $before, 'rendered after it but never stored' => $after ] as $label => $asked ) {
        file_put_contents( $slashFile, $unanswered );
        touch( $slashFile, $lastValid );
        $noted = YSCacheEarlyStore::redirectsHere( $directory, $host, '/slash/soap/', 'd', $asked );
        clearstatcache();
        expect_same( [ false, $unanswered, $lastValid ], [ $noted, (string) file_get_contents( $slashFile ), filemtime( $slashFile ) ], 'No answer is noted on a purged copy, for a page ' . $label );
    }
    expect_same( [ true, false, false, false, false, null ], [ YSCacheEarlyStore::write( $directory, $host, '/slash/soap/', $after, $headers, $html, 600, 'd' ), YSCacheEarlyStore::redirectsHere( $directory, $host, '/slash/soap/', 'd', $before ),
        YSCacheEarlyStore::redirectsHere( $directory, $host, '/slash/soap/', 'm', $after ), YSCacheEarlyStore::redirectsHere( $directory, 'other.example.test', '/slash/soap/', 'd', $after ),
        YSCacheEarlyStore::redirectsHere( $directory, $host, '/slash/nothing/', 'd', YSCacheEarlyStore::snapshot( $directory, '/slash/nothing/' ) ), $moves( '/slash/soap' ) ], 'An answer about an earlier copy does not count for the new one' );
    // 標頭的值裡就算有同樣的字，改的也是欄位本身。
    $quoted = [ ...$headers, 'Referrer-Policy: "slash":0,' ];
    expect_same( [ true, true, '/slash/soap/', $quoted ], [ YSCacheEarlyStore::write( $directory, $host, '/slash/soap/', $after, $quoted, $html, 600, 'd' ), YSCacheEarlyStore::redirectsHere( $directory, $host, '/slash/soap/', 'd', $after ),
        $moves( '/slash/soap' ), YSCacheEarlyStore::read( $directory, $host, '/slash/soap/', 'd' )['headers'] ?? null ], 'Only the field itself changes' );
    expect_same( $html, stored_html( YSCacheEarlyStore::read( $directory, $host, $path, 'm' ) ), 'Preserve other cached pages on a scoped purge' );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, $category, YSCacheEarlyStore::snapshot( $directory, $category ), $headers, $html, 600, 'd' ), 'Refill after a scoped purge' );

    expect_same( true, YSCacheEarlyStore::invalidateAll( $directory ), 'Rotate the site generation atomically' );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, $other, 'd' ), 'Global purge invalidates all paths' );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, $category, 'd' ), 'Global purge invalidates refilled paths' );
    expect_same( false, YSCacheEarlyStore::write( $directory, $host, $other, $otherSnapshot, $headers, $html, 600, 'd' ), 'Do not publish stale content after a global purge' );

    // 容量：每桶 32 份、256 桶，足以容納整個商店目錄的桌機與手機版。
    $written = 0;
    for ( $i = 0; $i < 600; $i++ ) {
        $route = '/product/item-' . $i . '/';
        $written += YSCacheEarlyStore::write( $directory, $host, $route, YSCacheEarlyStore::snapshot( $directory, $route ), $headers, $html, 600, $i % 2 ? 'm' : 'd' ) ? 1 : 0;
    }
    expect_same( 600, $written, 'Hold a full catalog without eviction failures' );
    expect_same( 600, YSCacheEarlyStore::stats( $directory )['entries'] - 0 >= 600 ? 600 : -1, 'Count stored entries' );
    $readable = 0;
    for ( $i = 0; $i < 600; $i++ ) {
        $readable += YSCacheEarlyStore::read( $directory, $host, '/product/item-' . $i . '/', $i % 2 ? 'm' : 'd' ) !== null ? 1 : 0;
    }
    expect_same( 600, $readable, 'All catalog entries stay readable (no 256-entry cap)' );

    // 完整性：磁碟內容遭竄改或過期時不送出。
    $fresh = YSCacheEarlyStore::snapshot( $directory, $path );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, $path, $fresh, $headers, $html, 600, 'd' ), 'Fill a page under fresh generations' );
    $key = hash( 'sha256', $host . "\n" . $path . "\nd" );
    $file = $directory . '/' . substr( $key, 0, 2 ) . '/' . $key . '.page';
    $record = file_get_contents( $file );
    [ $metadata, $body ] = explode( "\n", $record, 2 );
    $decoded = json_decode( $metadata, true, 8 );
    $decoded['expires'] = time() - 1;
    file_put_contents( $file, json_encode( $decoded, JSON_UNESCAPED_SLASHES ) . "\n" . $body );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, $path, 'd' ), 'Do not serve an expired record' );
    expect_same( false, YSCacheEarlyStore::cached( $directory, $host, $path, 'd' ), 'Do not count an expired record as cached' );
    $decoded = json_decode( $metadata, true, 8 );
    $decoded['path'] = '/wrong-path/';
    file_put_contents( $file, json_encode( $decoded, JSON_UNESCAPED_SLASHES ) . "\n" . $body );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, $path, 'd' ), 'Verify the embedded path even when the filename matches' );
    $decoded['path'] = $path;
    $decoded['headers'][] = 'Set-Cookie: synthetic=1';
    file_put_contents( $file, json_encode( $decoded, JSON_UNESCAPED_SLASHES ) . "\n" . $body );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, $path, 'd' ), 'Revalidate security headers on disk before replay' );
    // 協商旗標只能是布林值：其他值表示項目遭竄改，不送出。
    foreach ( [ 'yes', 1, [ true ] ] as $flag ) {
        $decoded = json_decode( $metadata, true, 8 );
        $decoded['negotiated'] = $flag;
        file_put_contents( $file, json_encode( $decoded, JSON_UNESCAPED_SLASHES ) . "\n" . $body );
        expect_same( null, YSCacheEarlyStore::read( $directory, $host, $path, 'd' ), 'Do not serve a record whose negotiation flag is not a boolean: ' . json_encode( $flag ) );
    }
    $decoded['negotiated'] = true;
    file_put_contents( $file, json_encode( $decoded, JSON_UNESCAPED_SLASHES ) . "\n" . $body );
    expect_same( true, YSCacheEarlyStore::read( $directory, $host, $path, 'd' )['negotiated'] ?? null, 'Read the negotiation flag from the record' );
    // YS CART 說可以給購物車有商品的訪客看的副本（carts）：寫入時記下，沒有說的不記。旗標一樣只能是布林值。
    expect_same( [ false, false ], [ YSCacheEarlyStore::read( $directory, $host, $path, 'd' )['carts'] ?? null, str_contains( $metadata, 'carts' ) ], 'A copy is not for shoppers unless the writer says so' );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/for-shoppers/', YSCacheEarlyStore::snapshot( $directory, '/for-shoppers/' ), $headers, $html, 60, 'd', '', null, '', [], true ), 'Store a copy for shoppers' );
    expect_same( true, YSCacheEarlyStore::read( $directory, $host, '/for-shoppers/', 'd' )['carts'] ?? null, 'Remember that shoppers may get the copy' );
    // 標頭長到剛好放得下的副本，多記這一項就放不下了：write() 拒絕，storable() 也要說永遠不行（回應才會標成 BYPASS）。
    $forShoppers = YSCacheEarlyStore::snapshot( $directory, '/for-shoppers/' );
    $long = static fn ( int $length ): array => [ ...$headers, 'Content-Security-Policy: ' . str_repeat( 'a', 8100 ), 'Permissions-Policy: ' . str_repeat( 'a', $length ) ];
    [ $fits, $refused ] = [ 1, 8190 ];
    while ( $refused - $fits > 1 ) {
        $middle = intdiv( $fits + $refused, 2 );
        YSCacheEarlyStore::storable( $host, '/for-shoppers/', $forShoppers, $long( $middle ), $html, 60, 'd' ) ? $fits = $middle : $refused = $middle;
    }
    expect_same( [ true, false, false ], [ YSCacheEarlyStore::write( $directory, $host, '/for-shoppers/', $forShoppers, $long( $fits ), $html, 60, 'd' ),
        YSCacheEarlyStore::write( $directory, $host, '/for-shoppers/', $forShoppers, $long( $fits ), $html, 60, 'd', '', null, '', [], true ),
        YSCacheEarlyStore::storable( $host, '/for-shoppers/', $forShoppers, $long( $fits ), $html, 60, 'd', '', '', [], true ) ], 'Both agree on a copy for shoppers with very long headers' );
    foreach ( [ 'yes', 1, [ true ] ] as $flag ) {
        $decoded = json_decode( $metadata, true, 8 );
        $decoded['carts'] = $flag;
        file_put_contents( $file, json_encode( $decoded, JSON_UNESCAPED_SLASHES ) . "\n" . $body );
        expect_same( null, YSCacheEarlyStore::read( $directory, $host, $path, 'd' ), 'Do not serve a record whose flag for shoppers is not a boolean: ' . json_encode( $flag ) );
    }
    file_put_contents( $file, $metadata . "\n" . gzencode( str_replace( 'fixture', 'corruption', $html ) ) );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, $path, 'd' ), 'Do not serve corrupted HTML' );
    file_put_contents( $file, $record );
    expect_same( $html, stored_html( YSCacheEarlyStore::read( $directory, $host, $path, 'd' ) ), 'The restored record is served again' );

    // 清理：過期與世代失效的項目會被刪除，有效項目保留。
    $decoded = json_decode( $metadata, true, 8 );
    $expiredKey = hash( 'sha256', $host . "\n/product/item-1/\nm" );
    $expiredFile = $directory . '/' . substr( $expiredKey, 0, 2 ) . '/' . $expiredKey . '.page';
    expect_same( true, is_file( $expiredFile ), 'Locate a catalog entry file' );
    [ $expiredMeta, $expiredBody ] = explode( "\n", file_get_contents( $expiredFile ), 2 );
    $expiredData = json_decode( $expiredMeta, true, 8 );
    $expiredData['expires'] = time() - 5;
    file_put_contents( $expiredFile, json_encode( $expiredData, JSON_UNESCAPED_SLASHES ) . "\n" . $expiredBody );
    touch( $expiredFile, time() - 60 );
    $removed = YSCacheEarlyStore::prune( $directory, 10.0 );
    expect_same( true, $removed >= 1, 'Prune removes expired and stale entries' );
    expect_same( false, is_file( $expiredFile ), 'The expired entry file is gone' );
    expect_same( $html, stored_html( YSCacheEarlyStore::read( $directory, $host, $path, 'd' ) ), 'Prune keeps valid entries' );

    // 舊版（格式 2）檔案會被清掉。
    mkdir( $directory . '/a', 0700 );
    file_put_contents( $directory . '/a/legacy.page', 'old' );
    file_put_contents( $directory . '/.pixel-warm.json', '{}' );
    @chmod( $directory . '/a/legacy.page', 0600 );
    @chmod( $directory . '/.pixel-warm.json', 0600 );
    YSCacheEarlyStore::purgeLegacy( $directory );
    expect_same( false, is_dir( $directory . '/a' ), 'Remove legacy single-character buckets' );
    expect_same( false, is_file( $directory . '/.pixel-warm.json' ), 'Remove legacy pixel warm state' );
    expect_same( $html, stored_html( YSCacheEarlyStore::read( $directory, $host, $path, 'd' ) ), 'Legacy cleanup keeps current entries' );

    // 審查修正：大小寫變體、留言分頁與文章分頁和主頁同一群組，清除正式網址時一併失效。
    expect_same( '/product/lavender-soap', YSCacheEarlyStore::groupPath( '/product/LAVENDER-SOAP/' ), 'Fold ASCII letter case in groups' );
    expect_same( '/blog-post', YSCacheEarlyStore::groupPath( '/blog-post/comment-page-2/' ), 'Comment pages share the post group' );
    expect_same( '/blog-post', YSCacheEarlyStore::groupPath( '/blog-post/3/' ), 'Post pagination shares the post group' );
    expect_same( "/\u{88FD}\u{7682}", YSCacheEarlyStore::groupPath( '/%E8%A3%BD%E7%9A%82/' ), 'Non-ASCII slugs are only decoded' );
    // 大小寫不同與把英數字編碼的寫法是同一頁的別名，不寫入、不讀取（外人無法用它們製造新的鍵）。
    foreach ( [ '/product/LAVENDER-SOAP/', '/product/Lavender-Soap/', '/product/%6cavender-soap/', '/product/lavender%2Dsoap/' ] as $route ) {
        expect_same( false, YSCacheEarlyStore::write( $directory, $host, $route, YSCacheEarlyStore::snapshot( $directory, $route ) ?? [], $headers, $html, 600, 'd' ), 'Refuse the alias ' . $route );
        expect_same( null, YSCacheEarlyStore::read( $directory, $host, $route, 'd' ), 'Never read the alias ' . $route );
    }
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/product/lavender-soap/', YSCacheEarlyStore::snapshot( $directory, '/product/lavender-soap/' ), $headers, $html, 600, 'd' ), 'Store the permalink' );
    expect_same( true, YSCacheEarlyStore::invalidatePath( $directory, '/product/LAVENDER-SOAP/' ), 'A purge written with capitals still clears the permalink group' );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, '/product/lavender-soap/', 'd' ), 'The capitalized purge cleared the permalink' );

    // 數字結尾的路徑（數字 slug、/2026/09/ 日期彙整）：群組規則連最後一段都去掉，它的第 2 頁與留言分頁在以它為名的群組，一併清除。
    expect_same( [ [ '/notices/2026/9', '/notices/2026/9/24680' ], [ '/2026', '/2026/09' ], [ '/hello' ] ],
        [ YSCacheEarlyStore::purgeGroups( '/notices/2026/9/24680/' ), YSCacheEarlyStore::purgeGroups( '/2026/09/' ), YSCacheEarlyStore::purgeGroups( '/hello/' ) ],
        'Also purge the own group of a path that ends with a number' );
    foreach ( [ '/notices/2026/9/24680/2/', '/notices/2026/9/24680/comment-page-1/', '/2026/09/page/2/' ] as $route ) {
        expect_same( true, YSCacheEarlyStore::write( $directory, $host, $route, YSCacheEarlyStore::snapshot( $directory, $route ), $headers, $html, 600, 'd' ), 'Store ' . $route );
    }
    expect_same( true, YSCacheEarlyStore::invalidatePath( $directory, '/notices/2026/9/24680/' ) && YSCacheEarlyStore::invalidatePath( $directory, '/2026/09/' ), 'Purge the numeric paths' );
    expect_same( [ null, null, null ], array_map( static fn ( string $route ) => YSCacheEarlyStore::read( $directory, $host, $route, 'd' ),
        [ '/notices/2026/9/24680/2/', '/notices/2026/9/24680/comment-page-1/', '/2026/09/page/2/' ] ), 'Purging a numeric path clears its pages and comment pages' );

    // 群組標記上限（每桶 64 個）：超過最長效期再加一小時沒有更新的標記先回收，不必全站換代；仍然是滿的才換代。
    $sameBucket = static function ( string $bucket, int $count, string $prefix ): array {
        $paths = [];
        for ( $i = 0; count( $paths ) < $count; $i++ ) {
            $candidate = '/' . $prefix . '-' . $i . '/';
            if ( substr( hash( 'sha256', YSCacheEarlyStore::groupPath( $candidate ) ), 0, 2 ) === $bucket ) {
                $paths[] = $candidate;
            }
        }
        return $paths;
    };
    $keeper = '/keeper-page/';
    $markerBucket = substr( hash( 'sha256', YSCacheEarlyStore::groupPath( $keeper ) ), 0, 2 ) === '7f' ? '7e' : '7f';
    $fill = $sameBucket( $markerBucket, 65, 'marker' );
    foreach ( array_slice( $fill, 0, 64 ) as $route ) {
        YSCacheEarlyStore::invalidatePath( $directory, $route );
    }
    expect_same( 64, count( glob( $directory . '/' . $markerBucket . '/*.generation' ) ?: [] ), 'Fill one bucket with group markers' );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, $keeper, YSCacheEarlyStore::snapshot( $directory, $keeper ), $headers, $html, 600, 'd' ), 'Store an unrelated page' );
    foreach ( glob( $directory . '/' . $markerBucket . '/*.generation' ) ?: [] as $old ) {
        touch( $old, time() - YSCacheEarlyStore::MAX_TTL - 7200 );
    }
    // 全站更久以前清過：這裡只看標記自己的時間。
    touch( $directory . '/.epoch', time() - YSCacheEarlyStore::MAX_TTL - 10800 );
    clearstatcache();
    expect_same( true, YSCacheEarlyStore::invalidatePath( $directory, $fill[64] ), 'Purge another group in the full bucket' );
    expect_same( '', YSCacheEarlyStore::tookAll(), 'Only that page was purged' );
    expect_same( [ 1, $html ], [ count( glob( $directory . '/' . $markerBucket . '/*.generation' ) ?: [] ), stored_html( YSCacheEarlyStore::read( $directory, $host, $keeper, 'd' ) ) ],
        'Reclaim markers older than the longest lifetime instead of clearing the site' );
    $more = $sameBucket( $markerBucket, 64, 'fresh' );
    foreach ( $more as $route ) {
        YSCacheEarlyStore::invalidatePath( $directory, $route );
    }
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, $keeper, 'd' ), 'A bucket full of recent markers still clears the site' );
    expect_same( 'pages', YSCacheEarlyStore::tookAll(), 'The store says that it cleared more than the page' );
    YSCacheEarlyStore::invalidatePath( $directory, '/' );
    expect_same( '', YSCacheEarlyStore::tookAll(), 'And forgets it with the next page' );

    // 全站剛清過時，更早的標記都用不到了：其他桶接著滿的時候先回收，不必再清一次全站（一次更新上萬個商品的商店，每個桶都會滿）。
    $marks = static fn (): array => glob( $directory . '/' . $markerBucket . '/*.generation' ) ?: [];
    $token = static fn (): string => (string) file_get_contents( $directory . '/.epoch' );
    $purged = $sameBucket( $markerBucket, 1, 'purged' )[0];
    $purgedKey = hash( 'sha256', $host . "\n" . $purged . "\nd" );
    $purgedFile = $directory . '/' . substr( $purgedKey, 0, 2 ) . '/' . $purgedKey . '.page';
    foreach ( [
        // 標記的時間、全站清除的時間（都是幾秒前） => 是否再清一次全站
        'long before the site was cleared' => [ 300, 100, false ],
        'one second more than a minute before it' => [ 161, 100, false ],
        'exactly a minute before it' => [ 160, 100, true ],
        'after it' => [ 40, 100, true ],
        'before a clearing that seems to be in the future' => [ 300, -100, true ],
    ] as $label => [ $marked, $cleared, $again ] ) {
        array_map( 'unlink', $marks() );
        YSCacheEarlyStore::invalidateAll( $directory );
        // 一頁在全站清除前就存著、被清掉（舊世代），清除全站之後又存了一份。
        expect_same( true, YSCacheEarlyStore::write( $directory, $host, $purged, YSCacheEarlyStore::snapshot( $directory, $purged ), $headers, $html, 600, 'd' ), 'Store a page' );
        $old = (string) file_get_contents( $purgedFile );
        YSCacheEarlyStore::invalidatePath( $directory, $purged );
        foreach ( array_slice( $fill, 0, 63 ) as $route ) {
            YSCacheEarlyStore::invalidatePath( $directory, $route );
        }
        YSCacheEarlyStore::invalidateAll( $directory );
        foreach ( [ $purged, $keeper ] as $route ) {
            expect_same( true, YSCacheEarlyStore::write( $directory, $host, $route, YSCacheEarlyStore::snapshot( $directory, $route ), $headers, $html, 600, 'd' ), 'Store the pages after the site was cleared' );
        }
        $now = time();
        foreach ( $marks() as $mark ) {
            touch( $mark, $now - $marked );
        }
        touch( $directory . '/.epoch', $now - $cleared );
        clearstatcache();
        $epoch = $token();
        expect_same( [ 64, true ], [ count( $marks() ), YSCacheEarlyStore::invalidatePath( $directory, $fill[64] ) ], 'Purge another page while the bucket is full of marks from ' . $label );
        expect_same( [ $again, $again ? 'pages' : '', $again ? 0 : 1 ], [ $epoch !== $token(), YSCacheEarlyStore::tookAll(), count( $marks() ) ], 'Is the whole site cleared again with marks from ' . $label );
        expect_same( $again ? null : $html, stored_html( YSCacheEarlyStore::read( $directory, $host, $keeper, 'd' ) ), 'The other pages with marks from ' . $label );
        // 標記回收後，清除全站之前的那一份不會復活；之後存的那一份多一次 MISS，重新存好後照常可以清掉。
        expect_same( null, YSCacheEarlyStore::read( $directory, $host, $purged, 'd' ), 'The page has no usable copy with marks from ' . $label );
        file_put_contents( $purgedFile, $old );
        expect_same( null, YSCacheEarlyStore::read( $directory, $host, $purged, 'd' ), 'A copy from before the clearing never comes back with marks from ' . $label );
        expect_same( true, YSCacheEarlyStore::write( $directory, $host, $purged, YSCacheEarlyStore::snapshot( $directory, $purged ), $headers, $html, 600, 'd' ), 'Store it again' );
        expect_same( $html, stored_html( YSCacheEarlyStore::read( $directory, $host, $purged, 'd' ) ), 'It can be used' );
        YSCacheEarlyStore::invalidatePath( $directory, $purged );
        expect_same( null, YSCacheEarlyStore::read( $directory, $host, $purged, 'd' ), 'And purged' );
    }
    array_map( 'unlink', $marks() );
    // 桶或標記寫不進去（例如另一個使用者建立的資料夾）：清不了單一頁面，只能清全站，原因不同。
    $blocked = $directory . '/' . $markerBucket . '/' . hash( 'sha256', YSCacheEarlyStore::groupPath( $fill[0] ) ) . '.generation';
    mkdir( $blocked );
    $epoch = $token();
    expect_same( [ true, true, 'folder' ], [ YSCacheEarlyStore::invalidatePath( $directory, $fill[0] ), $epoch !== $token(), YSCacheEarlyStore::tookAll() ], 'A mark that cannot be written clears the site' );
    rmdir( $blocked );
    for ( $n = 0; file_exists( $blocked = $directory . '/' . substr( hash( 'sha256', YSCacheEarlyStore::groupPath( $route = '/no-bucket-' . $n . '/' ) ), 0, 2 ) ); $n++ );
    touch( $blocked );
    $epoch = $token();
    expect_same( [ true, true, 'folder' ], [ YSCacheEarlyStore::invalidatePath( $directory, $route ), $epoch !== $token(), YSCacheEarlyStore::tookAll() ], 'A bucket that cannot be made clears the site' );
    unlink( $blocked );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, $path, YSCacheEarlyStore::snapshot( $directory, $path ), $headers, $html, 600, 'd' ), 'Store the guest page again after the site-wide change' );

    // 審查修正：請求開始之後才發生的清除，代表 WordPress 可能讀到清除前的設定，不能寫入。
    $race = '/race-page/';
    YSCacheEarlyStore::invalidatePath( $directory, $race );
    $raceSnapshot = YSCacheEarlyStore::snapshot( $directory, $race );
    expect_same( false, YSCacheEarlyStore::write( $directory, $host, $race, $raceSnapshot, $headers, $html, 600, 'd', '', microtime( true ) - 10 ), 'Refuse a render that started before the purge' );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, $race, $raceSnapshot, $headers, $html, 600, 'd', '', microtime( true ) + 2 ), 'Accept a render that started after the purge' );
    // 系統時鐘走快時清除過、之後才調回來：標記的時間在未來，分不出是這次請求之前還是之後清除的。只有這一次不寫入，不必等到時鐘走到那個時間。
    $raceKey = hash( 'sha256', YSCacheEarlyStore::groupPath( $race ) );
    foreach ( [ 'the site' => '.epoch', 'the page' => substr( $raceKey, 0, 2 ) . '/' . $raceKey . '.generation' ] as $label => $mark ) {
        $mark = $directory . '/' . $mark;
        touch( $mark, time() + 3600 );
        $write = static fn ( float $startedAt ): bool => YSCacheEarlyStore::write( $directory, $host, $race, $raceSnapshot, $headers, $html, 600, 'd', '', $startedAt );
        expect_same( [ false, true ], [ $write( microtime( true ) + 2 ), $write( microtime( true ) + 3 ) ], 'A purge of ' . $label . ' that seems to be in the future holds back one render only' );
        clearstatcache();
        expect_same( [ true, false ], [ filemtime( $mark ) <= time(), $write( microtime( true ) - 10 ) ], 'and counts as a purge of ' . $label . ' at this moment' );
        touch( $mark, time() - 60 );
    }

    // 審查修正：每份項目記錄寫入時的安全政策雜湊，讀取器據此判斷標頭是否仍適用。
    $policy = str_repeat( 'b', 64 );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/policy-page/', YSCacheEarlyStore::snapshot( $directory, '/policy-page/' ), $headers, $html, 600, 'd', $policy ), 'Store the policy digest' );
    expect_same( $policy, YSCacheEarlyStore::read( $directory, $host, '/policy-page/', 'd' )['policy'] ?? null, 'Return the stored policy digest' );
    expect_same( '', YSCacheEarlyStore::read( $directory, $host, '/race-page/', 'd' )['policy'] ?? null, 'Entries without a policy file store an empty digest' );
    expect_same( false, YSCacheEarlyStore::write( $directory, $host, '/policy-page/', YSCacheEarlyStore::snapshot( $directory, '/policy-page/' ), $headers, $html, 600, 'd', 'not-a-digest' ), 'Reject malformed policy digests' );

    // 另外快取的參數（YS CART 的 ?product= 等）：同一路徑的每組參數值各存一份；世代仍以路徑分組，清除路徑時一起失效。
    foreach ( [ '', 'product=abc-soap', 'ys_ec_cat=soap&ys_ec_page=2', 'product=%e6%89%8b%e5%b7%a5%e7%9a%82', 'product=', 'a-b_c=1&b=%20' ] as $valid ) {
        expect_same( true, YSCacheEarlyStore::validCacheQuery( $valid ), 'Accept the canonical query ' . $valid );
    }
    foreach ( [ 'ys_ec_page=2&ys_ec_cat=soap', 'product=a&product=b', 'Product=a', 'product=%E6', 'product=%zz', 'product=%e', 'product=a b', 'product',
        'product=a&', '&product=a', 'product=a=b', 'product=' . str_repeat( 'a', 1100 ), str_repeat( 'n', 65 ) . '=1', "product=a\n" ] as $invalid ) {
        expect_same( false, YSCacheEarlyStore::validCacheQuery( $invalid ), 'Reject a noncanonical query ' . json_encode( $invalid ) );
    }
    $shop = '/shop/';
    $shopSnapshot = YSCacheEarlyStore::snapshot( $directory, $shop );
    $productHtml = str_replace( 'Static fixture', 'Product fixture', $html );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, $shop, $shopSnapshot, $headers, $html, 600, 'd' ), 'Write the plain shop page' );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, $shop, $shopSnapshot, $headers, $productHtml, 600, 'd', '', null, 'product=abc-soap' ), 'Write a product variant of the shop page' );
    expect_same( false, YSCacheEarlyStore::write( $directory, $host, $shop, $shopSnapshot, $headers, $productHtml, 600, 'd', '', null, 'product=b&a=1' ), 'Refuse a noncanonical query' );
    expect_same( $html, stored_html( YSCacheEarlyStore::read( $directory, $host, $shop, 'd' ) ), 'The plain page keeps its own entry' );
    expect_same( $productHtml, stored_html( YSCacheEarlyStore::read( $directory, $host, $shop, 'd', 'product=abc-soap' ) ), 'Read the product variant by its query' );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, $shop, 'd', 'product=other' ), 'Another value has no entry' );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, $shop, 'm', 'product=abc-soap' ), 'Devices stay separate for query variants' );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, $shop, 'd', 'Product=abc-soap' ), 'Reading a noncanonical query never matches' );
    expect_same( [ true, false ], [ YSCacheEarlyStore::cached( $directory, $host, $shop, 'd', null, 'product=abc-soap' ), YSCacheEarlyStore::cached( $directory, $host, $shop, 'd', null, 'product=other' ) ],
        'Coverage sees query variants' );
    // 沒有參數的項目沿用原本的鍵與中繼資料（不寫 query 欄位），舊版寫入的項目照常讀得到。
    $plainKey = hash( 'sha256', $host . "\n" . $shop . "\nd" );
    [ $plainMeta ] = explode( "\n", (string) file_get_contents( $directory . '/' . substr( $plainKey, 0, 2 ) . '/' . $plainKey . '.page' ), 2 );
    expect_same( false, array_key_exists( 'query', json_decode( $plainMeta, true, 8 ) ), 'Plain entries keep the original metadata' );
    $queryKey = hash( 'sha256', $host . "\n" . $shop . "\nd\n?product=abc-soap" );
    $queryFile = $directory . '/' . substr( $queryKey, 0, 2 ) . '/' . $queryKey . '.page';
    [ $queryMeta, $queryBody ] = explode( "\n", (string) file_get_contents( $queryFile ), 2 );
    $queryData = json_decode( $queryMeta, true, 8 );
    expect_same( 'product=abc-soap', $queryData['query'] ?? null, 'Query entries record their query' );
    $queryData['query'] = 'product=other';
    file_put_contents( $queryFile, json_encode( $queryData, JSON_UNESCAPED_SLASHES ) . "\n" . $queryBody );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, $shop, 'd', 'product=abc-soap' ), 'Verify the embedded query even when the filename matches' );
    expect_same( false, YSCacheEarlyStore::cached( $directory, $host, $shop, 'd', null, 'product=abc-soap' ), 'Coverage verifies the embedded query' );
    unset( $queryData['query'] );
    file_put_contents( $queryFile, json_encode( $queryData, JSON_UNESCAPED_SLASHES ) . "\n" . $queryBody );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, $shop, 'd', 'product=abc-soap' ), 'A query entry without its query is not served' );
    $queryData['query'] = 'Product=x';
    file_put_contents( $queryFile, json_encode( $queryData, JSON_UNESCAPED_SLASHES ) . "\n" . $queryBody );
    touch( $queryFile, time() - 60 );
    YSCacheEarlyStore::prune( $directory, 10.0 );
    expect_same( false, is_file( $queryFile ), 'Prune removes entries with a malformed query' );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, $shop, YSCacheEarlyStore::snapshot( $directory, $shop ), $headers, $productHtml, 600, 'd', '', null, 'product=abc-soap' ), 'Rewrite the product variant' );
    YSCacheEarlyStore::prune( $directory, 10.0 );
    expect_same( $productHtml, stored_html( YSCacheEarlyStore::read( $directory, $host, $shop, 'd', 'product=abc-soap' ) ), 'Prune keeps valid query entries' );
    expect_same( true, YSCacheEarlyStore::invalidatePath( $directory, $shop ), 'Purge the shop path' );
    expect_same( [ null, null ], [ YSCacheEarlyStore::read( $directory, $host, $shop, 'd' ), YSCacheEarlyStore::read( $directory, $host, $shop, 'd', 'product=abc-soap' ) ], 'Purging the path clears every query variant' );

    // 在 CLI 執行讀取器會直接返回，不送出也不刪除項目。
    $_SERVER = array_replace( $_SERVER, [ 'REQUEST_METHOD' => 'GET', 'HTTPS' => 'on', 'HTTP_HOST' => $host, 'REQUEST_URI' => $path ] );
    $gate = require dirname( __DIR__ ) . '/templates/early-cache.php';
    $gate( [ 'directory' => $directory, 'host' => $host ] );
    expect_same( $html, stored_html( YSCacheEarlyStore::read( $directory, $host, $path, 'd' ) ), 'Running the reader in CLI returns without serving or removing the entry' );

    echo "Early HTML store checks passed.\n";
} finally {
    $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
    foreach ( $files as $entry ) {
        if ( $entry->isDir() && ! $entry->isLink() ) {
            rmdir( $entry->getPathname() );
        } else {
            unlink( $entry->getPathname() );
        }
    }
    rmdir( $root );
}
