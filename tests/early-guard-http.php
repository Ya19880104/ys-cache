<?php
// 讀取器與 DoS 防護（觀察模式）在真的 HTTP 請求裡的行為（設計 3.2、7.2 節）。這裡確認：
// - 防護「關閉」與「觀察」的回應逐位元組相同：狀態、標頭、本文，以及 WordPress 看到的請求與輸出緩衝。請求取自繞過途徑的研究
//   （research-bypass-map.md）：命中、未命中、查詢、路徑、標頭、cookie、方法、主機、表單、入口檔案、預載、迷你購物車片段……
// - 讀取器的每個出口都呼叫防護，而且紀錄的出口與讀取器送出的原因相同；命中快取、沒有開啟、YS_CACHE_GUARD 為 false 時不載入防護檔。
// - 同時處理的請求各拿一格槽位；槽位被鎖住時，其他程序照樣讀得到持有者摘要（Windows 的檔案鎖是強制的），快照列得出正在跑的請求。
// 直接以 socket 送出請求：要比對原始的回應，也要送得出 curl 會改寫的網址。

use YangSheep\Cache\YSCacheEarlyGuard as Guard;
use YangSheep\Cache\YSCacheEarlyRequest;
use YangSheep\Cache\YSCacheEarlyStore;
use YangSheep\Cache\YSCachePreloadToken;

if ( PHP_SAPI !== 'cli' ) {
    exit;
}
if ( ! function_exists( 'proc_open' ) ) {
    echo "Early guard HTTP checks skipped (proc_open unavailable).\n";
    exit( 0 );
}

function expect_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
    }
}

$root = str_replace( '\\', '/', sys_get_temp_dir() ) . '/ys-cache-guard-http-' . bin2hex( random_bytes( 6 ) );
define( 'ABSPATH', $root . '/public/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
$_SERVER['DOCUMENT_ROOT'] = ABSPATH;
mkdir( WP_CONTENT_DIR, 0700, true );
require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
require dirname( __DIR__ ) . '/src/YSCacheEarlyRequest.php';
require dirname( __DIR__ ) . '/src/YSCacheEarlyGuard.php';
require dirname( __DIR__ ) . '/src/YSCachePreloadToken.php';

$host = 'store.example.test';
$store = $root . '/ys-cache-0';
$directory = $store . '/early';
$guard = $store . '-guard';
$loaded = $root . '/loaded.txt';
$policy = $root . '/policy.php';
file_put_contents( $policy, "<?php // security policy fixture\n" );
$html = '<!doctype html><html><head><title>t</title></head><body>' . str_repeat( '<p>Cached product list</p>', 100 ) . '</body></html>';
$headers = [ 'Content-Type: text/html; charset=UTF-8', 'X-Frame-Options: SAMEORIGIN' ];
$servers = [];

/** 送出一個請求，讀到對方關閉連線為止；Date 每秒不同，不比對。 */
$open = static function ( string $address, string $line, array $headers, string $body ) use ( $host ) {
    $socket = stream_socket_client( 'tcp://' . $address, $errno, $error, 5 );
    if ( $socket === false ) {
        throw new RuntimeException( 'Could not connect: ' . $error );
    }
    stream_set_timeout( $socket, 30 );
    $lines = [ $line . ' HTTP/1.1' ];
    foreach ( $headers + [ 'Host' => $host, 'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/148.0', 'Accept' => 'text/html,*/*;q=0.8', 'Connection' => 'close' ] as $name => $value ) {
        if ( $value !== null ) {
            $lines[] = $name . ': ' . $value;
        }
    }
    if ( $body !== '' ) {
        $lines[] = 'Content-Length: ' . strlen( $body );
    }
    fwrite( $socket, implode( "\r\n", $lines ) . "\r\n\r\n" . $body );
    return $socket;
};
$read = static function ( $socket ): string {
    $response = (string) stream_get_contents( $socket );
    fclose( $socket );
    return (string) preg_replace( '~\r\nDate: [^\r\n]*~', '', $response, 1 );
};
$header = static fn ( string $response, string $name ): ?string => preg_match( '~\r\n' . preg_quote( $name, '~' ) . ': ([^\r\n]*)~i', explode( "\r\n\r\n", $response, 2 )[0], $match ) === 1 ? $match[1] : null;
$rows = static function () use ( $guard ): array {
    $lines = is_file( $guard . '/log-0.tsv' ) ? file( $guard . '/log-0.tsv', FILE_IGNORE_NEW_LINES ) : [];
    return array_map( static fn ( string $line ): array => array_combine( Guard::LOG_COLUMNS, explode( "\t", $line ) ), $lines );
};
$configure = static function ( array $changes = [] ) use ( $guard ): void {
    $payload = array_merge( [ 'v' => 1, 'mode' => 'observe', 'workers' => 4, 'workers_src' => 'manual', 'slots' => 8, 'secret' => str_repeat( '0f', 32 ),
        'paths' => [ [ 'checkout', 'checkout/', 0 ], [ 'product', 'product/', 0 ], [ 'cart', 'cart/', 0 ], [ 'shop', 'shop/', 1 ] ] ], $changes );
    $body = (string) json_encode( $payload, JSON_UNESCAPED_SLASHES );
    file_put_contents( $guard . '/config.json', substr( $body, 0, -1 ) . ',"hash":"' . hash( 'sha256', $body ) . '"}' );
    chmod( $guard . '/config.json', 0600 );
};

try {
    mkdir( $store, 0700 );
    expect_same( true, YSCacheEarlyStore::initialize( $directory ), 'Initialize the store' );
    $digest = hash_file( 'sha256', $policy );
    $write = static function ( string $path, array $options = [] ) use ( $directory, $host, $headers, $html, $digest ): void {
        expect_same( true, YSCacheEarlyStore::write( $directory, $host, $path, YSCacheEarlyStore::snapshot( $directory, $path ), $options['headers'] ?? $headers, $options['body'] ?? $html, 600, 'd', $options['policy'] ?? $digest, null,
            $options['query'] ?? '', $options['language'] ?? [] ), 'Seed ' . $path );
    };
    foreach ( [ '/', '/shop/', '/product/soap/', '/hello/' ] as $path ) {
        $write( $path );
    }
    $write( '/shop/', [ 'query' => 'product=abc-soap' ] );
    $write( '/old-policy/', [ 'policy' => str_repeat( 'a', 64 ) ] );
    $write( '/offer/', [ 'language' => [ 'cookie' => 'pll_language', 'default' => 'zh', 'browser' => [ 'zh' => 'zh-TW', 'en' => 'en-US' ] ] ] );
    $write( '/actor/', [ 'headers' => [ ...$headers, 'Vary: Accept' ] ] );
    $write( '/', [ 'headers' => [ 'Content-Type: application/json; charset=UTF-8' ], 'body' => '{"fragments":{"div.widget_shopping_cart_content":"' . str_repeat( 'No products in the cart. ', 20 ) . '"},"cart_hash":""}',
        'query' => YSCacheEarlyStore::FRAGMENTS_QUERY ] );

    $env = array_merge( getenv(), [ 'YS_TEST_ABSPATH' => ABSPATH, 'YS_TEST_DIRECTORY' => $directory, 'YS_TEST_HOST' => $host, 'YS_TEST_POLICY' => $policy, 'YS_TEST_LOADED' => $loaded,
        'YS_TEST_FPM' => $root . '/fpm.json', 'YS_TEST_KEY' => 'http test key', 'YS_TEST_SALT' => 'http test salt' ] );
    // display_errors 開啟：防護的任何警告都會印在頁面上，比對就不會相同。
    $serve = static function ( string $errors ) use ( &$servers, $root, $env ): string {
        $probe = stream_socket_server( 'tcp://127.0.0.1:0' );
        $address = (string) stream_socket_get_name( $probe, false );
        fclose( $probe );
        $servers[] = proc_open( [ PHP_BINARY, '-d', 'display_errors=' . $errors, '-d', 'html_errors=0', '-d', 'error_reporting=-1', '-S', $address, '-t', ABSPATH, __DIR__ . '/fixtures/guard-router.php' ],
            [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $root . '/server.log', 'a' ], 2 => [ 'file', $root . '/server.log', 'a' ] ], $pipes, __DIR__, $env );
        for ( $try = 0; $try < 100; $try++ ) {
            $socket = @stream_socket_client( 'tcp://' . $address, $errno, $error, 0.2 );
            if ( $socket !== false ) {
                fclose( $socket );
                return $address;
            }
            usleep( 50000 );
        }
        throw new RuntimeException( 'Could not start the PHP built-in server.' );
    };
    $address = $serve( '1' );

    $form = [ 'Content-Type' => 'application/x-www-form-urlencoded' ];
    $json = [ 'Content-Type' => 'application/json' ];
    $cookie = static fn ( string $value ): array => [ 'Cookie' => $value ];
    $cart = $cookie( 'woocommerce_items_in_cart=1; woocommerce_cart_hash=abc; wp_woocommerce_session_x=1' );
    $fragments = '/?' . YSCacheEarlyStore::FRAGMENTS_QUERY;
    $token = [ 'X-YS-Cache-Preload' => YSCachePreloadToken::sign( '/about/', time(), 'http test keyhttp test salt' ) ];
    // 每一列：請求、標頭、本文、出口。出口是 hit 時由快取送出、沒有紀錄；null 表示與讀取器送出的 X-YS-Cache-Early 相同。
    $requests = [
        // 命中
        [ 'GET /', [], '', 'hit' ], [ 'HEAD /', [], '', 'hit' ], [ 'GET /', [ 'Accept-Encoding' => 'gzip, br' ], '', 'hit' ], [ 'GET /?utm_source=fb&utm_medium=paid&fbclid=IwAR0abc', [], '', 'hit' ],
        [ 'GET /product/soap/', $cookie( 'PHPSESSID=abc; _ga=GA1.1.1.1' ), '', 'hit' ], [ 'GET /shop/', $cookie( 'a=b' ), '', 'hit' ], [ 'GET /shop/?product=abc-soap', [], '', 'hit' ], [ 'GET /', $cart, '', 'hit' ],
        [ 'GET /', $cookie( 'wordpress_test_cookie=WP+Cookie+check' ), '', 'hit' ], [ 'GET /', [ 'If-None-Match' => '*' ], '', 'hit' ], [ 'GET /', [ 'If-Modified-Since' => 'Fri, 31 Dec 2100 00:00:00 GMT' ], '', 'hit' ],
        [ 'GET /', [ 'Accept' => null ], '', 'hit' ], [ 'GET /', [ 'Accept' => '*/*' ], '', 'hit' ], [ 'GET /', [ 'Cache-Control' => 'no-cache', 'Pragma' => 'no-cache' ], '', 'hit' ],
        [ 'GET /', [ 'User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ], '', 'hit' ], [ 'GET /', [ 'User-Agent' => 'facebookexternalhit/1.1' ], '', 'hit' ],
        [ 'GET /', [ 'X-Requested-With' => 'jp.naver.line.android' ], '', 'hit' ], [ 'GET /', [ 'X-Forwarded-Host' => 'inner.example' ], '', 'hit' ], [ 'GET ' . $fragments, [], '', 'hit' ], [ 'POST ' . $fragments, $form, 'time=1766102400', 'hit' ],
        [ 'GET /offer/', [ 'Accept-Language' => 'zh-TW,zh;q=0.9' ], '', 'hit' ], [ 'GET /actor/', [], '', 'hit' ],
        // 未命中
        [ 'GET /about/', [], '', 'miss' ], [ 'HEAD /about/', [], '', 'miss' ], [ 'GET /about/?utm_source=line&gclid=x', [], '', 'miss' ], [ 'GET /about', [], '', 'miss' ], [ 'GET /x9f3c1/', [], '', null ], [ 'GET /product/none/', [], '', null ],
        [ 'GET /page/999/', [], '', null ], [ 'GET /x9f3.jpg', [], '', null ], [ 'GET /cart/', [], '', null ], [ 'GET /cart/', $cart, '', null ], [ 'GET /checkout/', $cart, '', null ], [ 'GET /my-account/', [], '', null ],
        [ 'GET /robots.txt', [], '', null ], [ 'GET /favicon.ico', [], '', null ], [ 'GET /sitemap_index.xml', [], '', null ], [ 'GET /wc-api/x/', [], '', null ], [ 'GET /product/soap/embed/', [], '', null ],
        [ 'GET /product/%E9%A6%99%E7%9A%82/', [], '', null ], [ 'GET /checkout/thankyou/', [], '', null ], [ 'GET /.well-known/assetlinks.json', [], '', null ], [ 'GET /shop/page/2/', [], '', null ], [ 'GET /shop/?product=none', [], '', null ],
        // 查詢參數
        [ 'GET /?x=8151', [], '', 'query' ], [ 'HEAD /?x=8151', [], '', 'query' ], [ 'GET /?s=%E9%A6%99&post_type=product', [], '', 'query' ], [ 'GET /shop/?orderby=price', [], '', 'query' ], [ 'GET /shop/?filter_color=red&min_price=1', [], '', 'query' ],
        [ 'GET /?p=5', [], '', 'query' ], [ 'GET /?author=1', [], '', 'query' ], [ 'GET /?wc-api=x', [], '', 'query' ], [ 'GET /?wc-api=wc_gateway_linepay_handler&orderId=1', [], '', 'query' ], [ 'GET /?doing_wp_cron=1', [], '', 'query' ],
        [ 'GET /?add-to-cart=58', [], '', 'query' ], [ 'GET /?' . implode( '&', array_map( static fn ( int $i ): string => 'utm_' . $i . '=1', range( 1, 33 ) ) ), [], '', 'query' ], [ 'GET /?rest_route=/wc/store/v1/products', [], '', 'query' ],
        [ 'GET /product/soap/?attribute_pa_x=1', [], '', 'query' ], [ 'GET /product/soap/?openExternalBrowser=1', [], '', 'query' ], [ 'GET /?ref=a&coupon=b', [], '', 'query' ], [ 'GET /?_=1734250000', [], '', 'query' ],
        [ 'GET ' . $fragments . '&x=1', [], '', 'query' ], [ 'GET /shop/?wc-ajax=get_refreshed_fragments', [], '', 'query' ], [ 'GET /checkout/order-received/123/?key=wc_order_a', [], '', 'query' ], [ 'GET /?' . str_repeat( 'a', 4200 ), [], '', 'query' ],
        [ 'GET /?ys_ec_session_check=1', [], '', 'query' ], [ 'GET /?download_file=1&order=a&email=b%40example.com&key=c', [], '', 'query' ],
        // 路徑
        [ 'GET /feed/', [], '', 'path' ], [ 'GET /comments/feed/', [], '', 'path' ], [ 'GET /wp-json/', [], '', 'path' ], [ 'GET /wp-json/wp/v2/posts', [], '', 'path' ], [ 'GET /en/wp-json/wp/v2/users', [], '', 'path' ],
        [ 'GET /%70roduct/soap/', [], '', 'path' ], [ 'GET /Product/Soap/', [], '', 'path' ], [ 'GET /a//b/', [], '', 'path' ], [ 'GET /a%2fb/', [], '', 'path' ], [ 'GET /a%5cb/', [], '', 'path' ], [ 'GET /a%25b/', [], '', 'path' ],
        [ 'GET /wp-login.php', [], '', 'path' ], [ 'GET /wp-content/uploads/2026/01/x.jpg', [], '', 'path' ], [ 'GET /product/soap--/', [], '', null ], [ 'GET /' . str_repeat( 'a', 2100 ) . '/', [], '', 'path' ], [ 'GET /%FF%FE/', [], '', null ],
        [ 'GET /vendor/phpunit/eval-stdin.php', [], '', 'path' ], [ 'GET /.env', [], '', null ], [ "GET /a'b/", [], '', null ],
        // 標頭
        [ 'GET /', [ 'Range' => 'bytes=0-524288' ], '', 'header' ], [ 'GET /', [ 'If-Range' => '"a"' ], '', 'header' ], [ 'GET /', [ 'Origin' => 'https://evil.example' ], '', 'header' ], [ 'GET /', [ 'Accept' => 'application/json' ], '', 'header' ],
        [ 'GET /', [ 'X-Requested-With' => 'XMLHttpRequest' ], '', 'header' ], [ 'GET /', [ 'Authorization' => 'Bearer x' ], '', 'header' ], [ 'GET /', [ 'X-WP-Nonce' => 'abc' ], '', 'header' ], [ 'GET /', [ 'User-Agent' => str_repeat( 'a', 2100 ) ], '', 'header' ],
        [ 'GET /', [ 'Sec-CH-UA-Mobile' => '?10000000' ], '', 'header' ], [ 'GET /', [ 'X-HTTP-Method-Override' => 'POST' ], '', 'header' ], [ 'GET /', [ 'X-Original-URL' => '/admin' ], '', 'header' ], [ 'GET /', [ 'Cart-Token' => 'x' ], '', 'header' ],
        [ 'GET /', $json, '{}', 'header' ], [ 'GET /actor/', [ 'Accept' => 'application/activity+json, text/html;q=0.1' ], '', 'negotiated' ],
        // User-Agent、cookie
        [ 'GET /', [ 'User-Agent' => 'BadBot/1.0' ], '', 'agent' ], [ 'GET /', $cookie( 'wordpress_logged_in_x=1' ), '', 'cookie' ], [ 'GET /', $cookie( 'comment_author_x=1' ), '', 'cookie' ], [ 'GET /', $cookie( 'ys_ec_session=abc' ), '', 'cookie' ],
        [ 'GET /', $cookie( 'trp_language=en_US' ), '', 'cookie' ], [ 'GET /', $cookie( ';;;' ), '', 'cookie' ],
        // 方法、主機
        [ 'POST /', $json, '{"a":1}', 'method' ], [ 'POST /wp-json/pys-facebook/v1/event', $json, '{"event":"PageView"}', 'method' ], [ 'OPTIONS /', [], '', 'method' ], [ 'PUT /wp-json/x/v1/y', $json, '{}', 'method' ], [ 'DELETE /wp-json/x/v1/y', [], '', 'method' ],
        [ 'GET /', [ 'X-Test-Plain' => '1' ], '', 'host' ], [ 'GET /', [ 'Host' => $host . ':443' ], '', 'host' ], [ 'GET /', [ 'Host' => $host . '.' ], '', 'host' ], [ 'GET /', [ 'Host' => 'other.example' ], '', 'host' ],
        // 表單
        [ 'POST /', $form, 'a=1', 'post' ], [ 'POST /?wc-ajax=add_to_cart', $form, 'product_id=58', 'post' ], [ 'POST /?wc-ajax=update_order_review', $form + $cart, 'security=x', 'post' ], [ 'POST /wp-login.php', $form, 'log=a&pwd=secret-password', 'post' ],
        [ 'POST /wp-comments-post.php', $form, 'comment=x', 'post' ], [ 'POST /wp-json/pys-facebook/v1/event', $form, 'event=Purchase&woo_order=12', 'post' ], [ 'POST /wp-json/ys-paynow/v1/webhook', $form, 'OrderNo=1', 'post' ],
        // 入口檔案、排程、讀取器之前的狀態
        [ 'GET /wp-admin/', [], '', 'entry:admin' ], [ 'GET /wp-admin/admin-ajax.php?action=heartbeat', [], '', 'entry:ajax' ], [ 'POST /wp-admin/admin-ajax.php', $form, 'action=pys_api_event&event=PageView', 'entry:ajax' ],
        [ 'POST /wp-admin/admin-post.php', $form, 'action=x', 'entry:admin' ], [ 'POST /xmlrpc.php', [ 'Content-Type' => 'text/xml' ], '<methodCall/>', 'entry:xmlrpc' ],
        [ 'GET /wp-cron.php', [], '', 'cron' ], [ 'POST /wp-cron.php?doing_wp_cron=1766102400.1', [ 'X-Test-State' => 'sent' ], '', 'cron' ],
        [ 'GET /', [ 'X-Test-State' => 'sent' ], '', 'sent' ], [ 'GET /', [ 'X-Test-State' => 'session' ], '', 'env' ], [ 'GET /', [ 'X-Test-State' => 'status' ], '', 'env' ], [ 'GET /', [ 'X-Test-State' => 'header' ], '', 'env' ],
        // 預載、片段、安全政策、語言
        [ 'GET /', [ 'X-YS-Cache-Preload' => 'forged' ], '', 'preload' ], [ 'GET /about/', $token, '', 'preload' ], [ 'POST /wp-admin/admin-ajax.php', $form + [ 'X-YS-Cache-Preload' => '1' ], 'action=x', 'preload' ],
        [ 'GET ' . $fragments, $cart, '', 'fragments:cookie' ], [ 'POST ' . $fragments, $form + [ 'Origin' => 'https://evil.example' ], 'time=1', 'fragments:header' ], [ 'POST ' . $fragments, $form + [ 'User-Agent' => 'BadBot' ], 'time=1', 'fragments:agent' ],
        [ 'GET /old-policy/', [], '', 'policy' ], [ 'GET /old-policy/?utm_source=x', [], '', 'policy' ], [ 'GET /offer/', [ 'Accept-Language' => 'en-US' ], '', 'language' ],
    ];
    expect_same( true, count( $requests ) >= 120, 'Cover at least 120 kinds of requests' );

    // 先在沒有防護資料夾時跑一輪，再開啟觀察跑一輪。
    $run = static function () use ( $requests, $address, $open, $read ): array {
        return array_map( static fn ( array $request ): string => $read( $open( $address, $request[0], $request[1], $request[2] ) ), $requests );
    };
    $off = $run();
    expect_same( [ false, str_repeat( "0\n", count( $requests ) ) ], [ file_exists( $guard ), file_get_contents( $loaded ) ], 'A site without the guard never loads it or creates its folder' );
    foreach ( $requests as $index => $request ) {
        $hit = $header( $off[ $index ], 'X-YS-Cache' ) === 'HIT';
        expect_same( $request[3] === 'hit', $hit, 'Serve from the cache or not: ' . $request[0] . ' ' . json_encode( $request[1] ) );
        expect_same( false, ! $hit && ! str_starts_with( $request[0], 'HEAD ' ) && ! str_ends_with( $off[ $index ], 'WORDPRESS' ), 'WordPress answers without any warning: ' . $request[0] );
    }
    unlink( $loaded );
    mkdir( $guard, 0700 );
    $configure();
    $on = $run();
    $marks = file( $loaded, FILE_IGNORE_NEW_LINES );
    $logged = $rows();
    $position = 0;
    $exits = [];
    foreach ( $requests as $index => $request ) {
        $name = $request[0] . ' ' . json_encode( $request[1] );
        expect_same( $off[ $index ], $on[ $index ], 'Observing does not change a single byte: ' . $name );
        expect_same( $request[3] === 'hit' ? '0' : '1', $marks[ $index ], 'A cached page never loads the guard, every other exit does: ' . $name );
        if ( $request[3] === 'hit' ) {
            continue;
        }
        $row = $logged[ $position++ ];
        $early = $header( $on[ $index ], 'X-YS-Cache-Early' );
        $exit = $request[3] ?? $early;
        expect_same( $exit, $row['r'], 'Record the exit of the reader: ' . $name );
        $exits[ explode( ':', $exit )[0] ] = true;
        // 讀取器送出原因時，紀錄的出口與它相同（片段加上 fragments:；協商的頁面對外是 header）。
        if ( $early !== null ) {
            expect_same( $early, $exit === 'negotiated' ? 'header' : (string) preg_replace( '~\Afragments:~', '', $exit ), 'The exit matches the reason the reader sends: ' . $name );
        }
        expect_same( [ explode( ' ', $request[0] )[0], preg_match( '~\AHTTP/1\.1 (\d+)~', $on[ $index ], $match ) === 1 ? $match[1] : '', '0', 'lo' ], [ $row['m'], $row['s'], $row['g'], $row['st'] ], 'Record the method, the status, the slot and the source: ' . $name );
    }
    expect_same( $position, count( $logged ), 'Every request that reaches WordPress is logged once' );
    $seen = array_keys( $exits );
    sort( $seen );
    expect_same( [ 'agent', 'cookie', 'cron', 'entry', 'env', 'fragments', 'header', 'host', 'language', 'method', 'miss', 'negotiated', 'path', 'policy', 'post', 'preload', 'query', 'sent' ], $seen, 'The requests cover every exit of the reader' );
    // 幾個請求的標籤（完整的標籤表在 tests/early-guard.php）。
    $label = static function ( string $line, string $exit ) use ( $requests, $logged ): array {
        $position = 0;
        foreach ( $requests as $request ) {
            if ( $request[3] === 'hit' ) {
                continue;
            }
            if ( $request[0] === $line && $logged[ $position ]['r'] === $exit ) {
                return array_intersect_key( $logged[ $position ], [ 'c' => 1, 'fl' => 1, 'pk' => 1 ] );
            }
            $position++;
        }
        return [];
    };
    expect_same( [ 'c' => 'preload:valid', 'fl' => '-', 'pk' => 'other' ], $label( 'GET /about/', 'preload' ), 'Verify the preload signature in the drop-in' );
    expect_same( [ 'c' => 'preload:forged', 'fl' => '-', 'pk' => 'home' ], $label( 'GET /', 'preload' ), 'Recognize a forged preload header' );
    expect_same( [ 'c' => 'tele:buy', 'fl' => '-', 'pk' => 'rest:pys-facebook/v1/event' ], $label( 'POST /wp-json/pys-facebook/v1/event', 'post' ), 'Recognize a purchase event' );
    expect_same( [ 'c' => 'tele', 'fl' => '-', 'pk' => 'ajax:pys_api_event' ], $label( 'POST /wp-admin/admin-ajax.php', 'entry:ajax' ), 'Recognize an event sent to admin-ajax' );
    expect_same( [ 'c' => 'cb:x', 'fl' => '-', 'pk' => 'rest:ys-paynow/v1/webhook' ], $label( 'POST /wp-json/ys-paynow/v1/webhook', 'post' ), 'Recognize a payment callback' );
    expect_same( [ 'c' => 'cust', 'fl' => 'S', 'pk' => 'cart' ], array_intersect_key( array_values( array_filter( $logged, static fn ( array $row ): bool => $row['pk'] === 'cart' && $row['fl'] !== '-' ) )[0], [ 'c' => 1, 'fl' => 1, 'pk' => 1 ] ), 'Recognize a customer' );
    expect_same( false, str_contains( (string) file_get_contents( $guard . '/log-0.tsv' ), 'secret-password' ), 'Never record form values' );
    expect_same( false, is_file( $guard . '/guard-error.json' ), 'No failure in the guard' );

    // 停用的方法：guard.off、關閉模式、常數。回應照樣相同，什麼都不寫。
    $count = count( $rows() );
    $miss = static fn ( array $headers = [] ): string => $read( $open( $address, 'GET /about/', $headers, '' ) );
    $expected = $off[ array_search( [ 'GET /about/', [], '', 'miss' ], $requests, true ) ];
    touch( $guard . '/guard.off' );
    expect_same( [ $expected, $count ], [ $miss(), count( $rows() ) ], 'guard.off stops the guard at once' );
    unlink( $guard . '/guard.off' );
    $configure( [ 'mode' => 'off' ] );
    expect_same( [ $expected, $count ], [ $miss(), count( $rows() ) ], 'The mode off stops the guard at once' );
    file_put_contents( $guard . '/config.json', 'broken' );
    expect_same( [ $expected, $count ], [ $miss(), count( $rows() ) ], 'A broken config.json lets every request through' );
    $configure();
    unlink( $loaded );
    $miss( [ 'X-Test-State' => 'guard off' ] );
    expect_same( [ "0\n", $count ], [ file_get_contents( $loaded ), count( $rows() ) ], 'YS_CACHE_GUARD false never loads the guard' );
    $miss();
    expect_same( [ "0\n1\n", $count + 1 ], [ file_get_contents( $loaded ), count( $rows() ) ], 'The guard is back without the constant' );

    // 同時處理的請求：各拿一格槽位。W 是 4，第 3 個（索引 2）開始問 PHP-FPM：有人在排隊，拍快照；快照讀得到別的程序持有的摘要。
    file_put_contents( $root . '/fpm.json', (string) json_encode( [ 'pool' => 'www', 'process-manager' => 'ondemand', 'start-time' => 1, 'listen-queue' => 2, 'listen-queue-len' => 511, 'active-processes' => 4, 'total-processes' => 4,
        'max-active-processes' => 4, 'max-children-reached' => 1, 'procs' => [] ] ) );
    $addresses = [ $address, $serve( '0' ), $serve( '0' ) ];
    unlink( $guard . '/log-0.tsv' );
    $sockets = [];
    foreach ( $addresses as $index => $one ) {
        $sockets[] = $open( $one, 'GET /slow-' . $index . '/?x=1', [ 'X-Test-Sleep' => '1500' ], '' );
        // 等這個請求拿到槽位，再送下一個。
        for ( $try = 0; $try < 200 && ! ( is_file( $guard . '/.info/g' . $index ) && str_contains( (string) file_get_contents( $guard . '/.info/g' . $index ), '/slow-' . $index . '/' ) ); $try++ ) {
            usleep( 10000 );
        }
    }
    $answers = array_map( $read, $sockets );
    expect_same( [ true, true, true ], array_map( static fn ( string $answer ): bool => str_ends_with( $answer, 'WORDPRESS' ), $answers ), 'Every request is answered' );
    $logged = $rows();
    expect_same( [ [ '/slow-0/', '0', '-', '-' ], [ '/slow-1/', '1', '-', '-' ], [ '/slow-2/', '2', '2', '4' ] ], array_map( static fn ( array $row ): array => [ $row['lp'], $row['g'], $row['fq'], $row['fa'] ], $logged ), 'Requests at the same time use one slot each' );
    expect_same( [ true, true ], [ min( array_column( $logged, 'd' ) ) >= 1500, array_unique( array_column( $logged, 'k' ) ) === [ 'admit' ] ], 'Measure the whole request and admit all of them' );
    $snapshot = json_decode( (string) file_get_contents( $guard . '/incidents/incident-1.json' ), true );
    expect_same( [ [ 'queue', 'full' ], 4, 2, [ '/slow-0/', '/slow-1/', '/slow-2/' ] ], [ $snapshot['why'], $snapshot['w_now'], $snapshot['g'], array_column( $snapshot['running'], 'lp' ) ], 'The snapshot lists the requests that hold a slot' );
    expect_same( 3, count( array_unique( array_column( $snapshot['running'], 'pid' ) ) ), 'The running requests belong to three processes' );
    expect_same( true, Guard::pressedSeconds( $guard, time() ) >= 1, 'Remember the evidence' );
    unlink( $root . '/fpm.json' );

    // WordPress 出現致命錯誤：照樣有紀錄，狀態是 500（PHP 這時固定送 HTTP/1.0）。
    $broken = $read( $open( $addresses[1], 'GET /broken/', [ 'X-Test-Fatal' => '1' ], '' ) );
    $logged = $rows();
    expect_same( [ 1, '500', '/broken/', '0' ], [ preg_match( '~\AHTTP/1\.[01] 500 ~', $broken ), end( $logged )['s'], end( $logged )['lp'], end( $logged )['g'] ], 'Log a request that ends in a fatal error' );
    expect_same( false, is_file( $guard . '/guard-error.json' ), 'No failure in the guard at the end' );
} finally {
    foreach ( $servers as $server ) {
        proc_terminate( $server );
        proc_close( $server );
    }
    foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
        $entry->isDir() ? @rmdir( $entry->getPathname() ) : @unlink( $entry->getPathname() );
    }
    @rmdir( $root );
}
expect_same( false, is_dir( $root ), 'Clean up' );
echo 'Early guard HTTP checks passed (', count( $requests ), " requests, with the guard off and observing).\n";
