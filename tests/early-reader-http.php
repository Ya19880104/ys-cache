<?php

use YangSheep\Cache\YSCacheEarlyStore;

if ( PHP_SAPI !== 'cli' ) {
    exit;
}
if ( ! function_exists( 'curl_init' ) || ! function_exists( 'proc_open' ) ) {
    echo "Early reader HTTP checks skipped (curl or proc_open unavailable).\n";
    exit( 0 );
}

function expect_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
    }
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-reader-http-' . bin2hex( random_bytes( 6 ) );
define( 'ABSPATH', $root . '/public/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
$_SERVER['DOCUMENT_ROOT'] = ABSPATH;
mkdir( WP_CONTENT_DIR, 0700, true );
require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';

$port = 0;
$probe = stream_socket_server( 'tcp://127.0.0.1:0' );
$port = (int) substr( strrchr( stream_socket_get_name( $probe, false ), ':' ), 1 );
fclose( $probe );
$host = '127.0.0.1:' . $port;
$directory = $root . '/storage';
$policy = $root . '/policy.php';
file_put_contents( $policy, "<?php // security policy fixture\n" );
$html = '<!doctype html><html><head><title>t</title></head><body>' . str_repeat( '<p>Cached product list</p>', 200 ) . '</body></html>';
$headers = [ 'Content-Type: text/html; charset=UTF-8', 'Strict-Transport-Security: max-age=63072000', 'X-Frame-Options: SAMEORIGIN' ];

$servers = [];
try {
    expect_same( true, YSCacheEarlyStore::initialize( $directory ), 'Initialize the store' );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/hello/', YSCacheEarlyStore::snapshot( $directory, '/hello/' ), $headers, $html, 600, 'd', hash_file( 'sha256', $policy ) ), 'Seed the desktop entry under the current security policy' );
    $productHtml = str_replace( 'Cached product list', 'Cached product detail', $html );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/shop/', YSCacheEarlyStore::snapshot( $directory, '/shop/' ), $headers, $productHtml, 600, 'd', hash_file( 'sha256', $policy ), null, 'product=abc-soap' ), 'Seed a YS CART product variant' );

    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/offer/', YSCacheEarlyStore::snapshot( $directory, '/offer/' ), $headers, $html, 600, 'd', hash_file( 'sha256', $policy ), null, '',
        [ 'cookie' => 'pll_language', 'default' => 'zh', 'browser' => [ 'zh' => 'zh-TW', 'en' => 'en-US' ] ] ), 'Seed a copy for visitors who prefer the default language' );

    // YS CART 說購物車有商品的訪客也可以看的副本，另外還有一份還沒說可以的（/hello/）。
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/for-shoppers/', YSCacheEarlyStore::snapshot( $directory, '/for-shoppers/' ), $headers, $html, 600, 'd', hash_file( 'sha256', $policy ), null, '', [], true ),
        'Seed a copy that shoppers may get' );

    // 依請求的類型協商的頁面：ActivityPub 對 JSON 請求回 JSON，回 HTML 時宣告 Vary: Accept。
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/actor/', YSCacheEarlyStore::snapshot( $directory, '/actor/' ), [ ...$headers, 'Vary: Accept' ], $html, 600, 'd', hash_file( 'sha256', $policy ) ),
        'Seed a page that negotiates by the Accept header' );

    // 結尾斜線不同的網址，WordPress 會轉到這一頁（存好之後問過 WordPress，redirectsHere()）。
    foreach ( [ '/product/soap/' => [], '/product/%e8%82%a5%e7%9a%82/' => [], '/no-slash-site' => [], '/preferred/' => [ 'cookie' => 'pll_language', 'default' => 'zh', 'browser' => [ 'zh' => 'zh-TW', 'en' => 'en-US' ] ] ] as $path => $language ) {
        $snapshot = YSCacheEarlyStore::snapshot( $directory, $path );
        expect_same( [ true, true ], [ YSCacheEarlyStore::write( $directory, $host, $path, $snapshot, $headers, $html, 600, 'd', hash_file( 'sha256', $policy ), null, '', $language ),
            YSCacheEarlyStore::redirectsHere( $directory, $host, $path, 'd', $snapshot ) ], 'Seed a page that WordPress redirects the other slash to: ' . $path );
    }

    $fragments = (string) json_encode( [ 'fragments' => [ 'div.widget_shopping_cart_content' => '<div class="widget_shopping_cart_content">' . str_repeat( 'No products in the cart. ', 40 ) . '</div>' ], 'cart_hash' => '' ] );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/', YSCacheEarlyStore::snapshot( $directory, '/' ), [ 'Content-Type: application/json; charset=UTF-8' ], $fragments, 600, 'd', hash_file( 'sha256', $policy ), null,
        YSCacheEarlyStore::FRAGMENTS_QUERY ), 'Seed the mini-cart fragments of an empty cart' );

    $env = array_merge( getenv(), [
        'YS_TEST_ABSPATH' => ABSPATH, 'YS_TEST_DIRECTORY' => $directory, 'YS_TEST_HOST' => $host,
        'YS_TEST_POLICY' => $policy, 'YS_TEST_DIGEST' => hash_file( 'sha256', $policy ),
        'YS_TEST_CACHE_QUERY' => 'product,ys_ec_cat,ys_ec_page',
        'YS_TEST_NEVER_STORE' => '/members/*,/contact/',
        'YS_TEST_BIG_FILE' => $root . '/big.zip',
    ] );
    // 各種 php.ini 設定各開一個伺服器；請求的 Host 一律是設定的主機。
    $serve = static function ( string $address, array $ini = [] ) use ( &$servers, $root, &$env ): void {
        $options = [];
        foreach ( $ini as $setting ) {
            array_push( $options, '-d', $setting );
        }
        $servers[] = proc_open( [ PHP_BINARY, ...$options, '-S', $address, __DIR__ . '/fixtures/early-router.php' ],
            [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $root . '/server.log', 'a' ], 2 => [ 'file', $root . '/server.log', 'a' ] ], $pipes, __DIR__, $env );
        $ready = false;
        for ( $i = 0; $i < 50 && ! $ready; $i++ ) {
            usleep( 100000 );
            $socket = @stream_socket_client( 'tcp://' . $address, $errno, $error, 0.2 );
            if ( $socket ) {
                fclose( $socket );
                $ready = true;
            }
        }
        expect_same( true, $ready, 'Start the PHP built-in server ' . implode( ' ', $ini ) );
    };
    $serve( $host );

    $fetch = static function ( string $path, array $extra = [], bool $head = false, ?string $address = null ) use ( $host ): array {
        $curl = curl_init( 'http://' . ( $address ?? $host ) . $path );
        curl_setopt_array( $curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_NOBODY => $head,
            CURLOPT_HTTPHEADER => array_merge( [ 'Host: ' . $host, 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/148.0', 'Accept: text/html' ], $extra ),
            CURLOPT_ENCODING => null,
        ] );
        $response = (string) curl_exec( $curl );
        $status = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
        $size = (int) curl_getinfo( $curl, CURLINFO_HEADER_SIZE );
        $headers = [];
        foreach ( explode( "\r\n", substr( $response, 0, $size ) ) as $line ) {
            if ( str_contains( $line, ':' ) ) {
                [ $name, $value ] = explode( ':', $line, 2 );
                $headers[ strtolower( trim( $name ) ) ][] = trim( $value );
            }
        }
        return [ 'status' => $status, 'headers' => $headers, 'body' => substr( $response, $size ) ];
    };
    $header = static fn ( array $response, string $name ): ?string => $response['headers'][ $name ][0] ?? null;

    $gzip = $fetch( '/hello/', [ 'Accept-Encoding: gzip, deflate, br' ] );
    expect_same( 200, $gzip['status'], 'Serve the cached page' );
    expect_same( 'HIT', $header( $gzip, 'x-ys-cache' ), 'Mark the early HIT' );
    expect_same( 'early', $header( $gzip, 'x-ys-cache-engine' ), 'Name the early engine' );
    expect_same( 'gzip', $header( $gzip, 'content-encoding' ), 'Send stored gzip to gzip clients' );
    expect_same( $html, gzdecode( $gzip['body'] ), 'The gzip body decodes to the exact HTML' );
    expect_same( 'private, no-cache', $header( $gzip, 'cache-control' ), 'Allow bfcache: no no-store on public HTML' );
    expect_same( 'max-age=63072000', $header( $gzip, 'strict-transport-security' ), 'Replay security headers' );
    expect_same( 'SAMEORIGIN', $header( $gzip, 'x-frame-options' ), 'Replay frame policy' );
    expect_same( 'Accept-Encoding', $header( $gzip, 'vary' ), 'Vary on Accept-Encoding' );
    expect_same( true, $header( $gzip, 'etag' ) !== null && $header( $gzip, 'last-modified' ) !== null, 'Send validators' );

    $plain = $fetch( '/hello/' );
    expect_same( null, $header( $plain, 'content-encoding' ), 'Decompress for clients without gzip' );
    expect_same( $html, $plain['body'], 'Plain body is the exact HTML' );

    // 購物車有商品的 YS CART 訪客（帶著有效的記號、店家打開了設定）：只拿得到 YS CART 說可以給他們看的副本，其他的照舊交給 WordPress。
    $shopper = [ 'Cookie: ys_ec_session=0123456789abcdef0123456789abcdef; ys_ec_cart_mark=a1b2c3d4e5f60718.1798076626123.3' ];
    $marks = 'X-Test-Cart-Marks: 1';
    $answer = static fn ( array $response ): array => [ $response['status'], $header( $response, 'x-ys-cache' ), $header( $response, 'x-ys-cache-early' ), $response['body'] === $html ? 'page' : $response['body'] ];
    expect_same( [ 200, 'HIT', null, 'page' ], $answer( $fetch( '/for-shoppers/', [ ...$shopper, $marks ] ) ), 'A shopper gets a copy that is meant for shoppers' );
    expect_same( [ 200, 'HIT', null, 'page' ], $answer( $fetch( '/for-shoppers/' ) ), 'Everyone else gets the same copy' );
    expect_same( [ 200, null, 'cart', 'WORDPRESS' ], $answer( $fetch( '/hello/', [ ...$shopper, $marks ] ) ), 'WordPress answers a shopper when the copy is not meant for shoppers' );
    expect_same( [ 200, null, 'cookie', 'WORDPRESS' ], $answer( $fetch( '/for-shoppers/', $shopper ) ), 'WordPress answers a shopper while the setting is off' );
    expect_same( [ 200, null, 'cookie', 'WORDPRESS' ], $answer( $fetch( '/for-shoppers/', [ 'Cookie: ys_ec_session=0123456789abcdef0123456789abcdef', $marks ] ) ), 'WordPress answers a shopper without a mark' );
    expect_same( [ 200, null, 'miss', 'WORDPRESS' ], $answer( $fetch( '/not-stored-yet/', [ ...$shopper, $marks ] ) ), 'WordPress answers when there is no copy' );
    // 其他情況也一樣。為他們產生的頁面不會存，所以網址原樣交給 WordPress、不開輸出緩衝（X-Test-Buffers），頁面照平常一段一段送出。
    $digest = (string) hash_file( 'sha256', $policy );
    $preference = [ 'cookie' => 'pll_language', 'default' => 'zh', 'browser' => [ 'zh' => 'zh-TW', 'en' => 'en-US' ] ];
    foreach ( [ '/older-policy' => [ [], hash( 'sha256', 'older' ), [] ], '/in-chinese' => [ [], $digest, $preference ], '/in-two-formats' => [ [ 'Vary: Accept' ], $digest, [] ] ] as $path => [ $more, $rules, $language ] ) {
        foreach ( [ '-yes/' => true, '-no/' => false ] as $end => $carts ) {
            expect_same( true, YSCacheEarlyStore::write( $directory, $host, $path . $end, YSCacheEarlyStore::snapshot( $directory, $path . $end ), [ ...$headers, ...$more ], $html, 600, 'd', $rules, null, '', $language, $carts ),
                'Seed a copy for the shoppers: ' . $path . $end );
        }
    }
    $own = 'If-None-Match: ' . $header( $fetch( '/for-shoppers/' ), 'etag' );
    $later = 'If-Modified-Since: ' . gmdate( 'D, d M Y H:i:s', time() + 60 ) . ' GMT';
    $json = 'Accept: application/activity+json, text/html;q=0.1';
    foreach ( [
        'no copy'                                         => [ '/not-stored-yet/?utm_source=fb', [], [ 200, null, 'miss', '0' ] ],
        'a copy under an older security policy'           => [ '/older-policy-yes/?utm_source=fb', [], [ 200, null, 'policy', '0' ] ],
        'the same, not for shoppers'                      => [ '/older-policy-no/?utm_source=fb', [], [ 200, null, 'cart', '0' ] ],
        'a copy in another language'                      => [ '/in-chinese-yes/?utm_source=fb', [ 'Accept-Language: en-US,en;q=0.9' ], [ 200, null, 'language', '0' ] ],
        'a copy in the language of the shopper'           => [ '/in-chinese-yes/?utm_source=fb', [ 'Accept-Language: zh-TW,zh;q=0.9' ], [ 200, 'HIT', null, null ] ],
        'JSON for a page that negotiates'                 => [ '/in-two-formats-yes/?utm_source=fb', [ $json ], [ 200, null, 'header', '0' ] ],
        'HTML for a page that negotiates'                 => [ '/in-two-formats-yes/?utm_source=fb', [], [ 200, 'HIT', null, null ] ],
        'an ETag of a copy for shoppers'                  => [ '/for-shoppers/', [ $own ], [ 304, 'HIT', null, null ] ],
        'an ETag of a copy that is not'                   => [ '/hello/', [ $own ], [ 200, null, 'cart', '0' ] ],
        'any ETag'                                        => [ '/hello/', [ 'If-None-Match: *' ], [ 200, null, 'cart', '0' ] ],
        'a date'                                          => [ '/hello/', [ $later ], [ 200, null, 'cart', '0' ] ],
        'the other slash, whatever the copy is'           => [ '/no-slash-site/', [], [ 301, 'HIT', null, null ] ],
    ] as $case => [ $uri, $sent, $expected ] ) {
        foreach ( [ 'GET' => false, 'HEAD' => true ] as $method => $onlyHead ) {
            $response = $fetch( $uri, [ ...$shopper, $marks, ...$sent ], $onlyHead );
            $wordpress = $expected[3] === null ? null : $uri;
            expect_same( [ ...$expected, $wordpress, $wordpress ], [ $response['status'], $header( $response, 'x-ys-cache' ), $header( $response, 'x-ys-cache-early' ), $header( $response, 'x-test-buffers' ),
                ...array_map( static fn ( string $name ): ?string => isset( $response['headers'][ $name ] ) ? rawurldecode( (string) $header( $response, $name ) ) : null, [ 'x-test-uri', 'x-test-visitor-uri' ] ) ],
                'A shopper and ' . $case . ': ' . $method );
        }
    }
    // 剛清掉、別人正在重做的頁面：可以給他們看的副本照樣先送舊頁。他們自己不佔用重做的資格（.rebuild）。
    foreach ( [ '/renewed-yes/' => [ true, [ 200, 'STALE', null, 'page' ] ], '/renewed-no/' => [ false, [ 200, null, 'cart', 'WORDPRESS' ] ] ] as $path => [ $carts, $expected ] ) {
        expect_same( true, YSCacheEarlyStore::write( $directory, $host, $path, YSCacheEarlyStore::snapshot( $directory, $path ), $headers, $html, 600, 'd', $digest, null, '', [], $carts ), 'Seed ' . $path );
        expect_same( true, YSCacheEarlyStore::invalidatePath( $directory, $path ), 'Purge ' . $path );
        $key = hash( 'sha256', $host . "\n" . $path . "\nd" );
        $turn = $directory . '/' . substr( $key, 0, 2 ) . '/' . $key . '.rebuild';
        expect_same( [ [ 200, null, 'miss', 'WORDPRESS' ], false ], [ $answer( $fetch( $path, [ ...$shopper, $marks ] ) ), is_file( $turn ) ], 'A shopper does not take the turn to renew ' . $path );
        $mask = umask( 0077 );
        $renewing = fopen( $turn, 'c+b' );
        umask( $mask );
        expect_same( true, flock( $renewing, LOCK_EX | LOCK_NB ), 'Another visitor renews ' . $path );
        expect_same( [ $expected, [ 200, 'STALE', null, 'page' ] ], [ $answer( $fetch( $path, [ ...$shopper, $marks ] ) ), $answer( $fetch( $path ) ) ], 'A shopper while another visitor renews ' . $path );
        fclose( $renewing );
    }

    // 讀取器執行之前，防火牆或 wp-config.php 的程式已經改過狀態碼、加上自己的標頭或開始了工作階段：交給 WordPress，不以快取的 200 蓋掉。
    foreach ( [ 'session data' => 200, 'open session' => 200, 'status' => 403, 'header' => 200 ] as $state => $status ) {
        foreach ( [ '/hello/', '/?wc-ajax=get_refreshed_fragments' ] as $uri ) {
            $early = $fetch( $uri, [ 'X-Test-State: ' . $state ] );
            expect_same( [ $status, null, 'WORDPRESS' ], [ $early['status'], $header( $early, 'x-ys-cache' ), $early['body'] ], 'Leave ' . $uri . ' to WordPress when it starts with: ' . $state );
        }
    }

    // Redis 滿了、拒絕寫入，WordPress 的選項又不在 Redis 裡：每個請求都在載入外掛之前就結束，網站不會自己好。讀取器先掛上通知，
    // 這時載入清理用的類別，請求結束時清理（tests/upkeep.php）。其他錯誤，或外掛已經載入（它自己也掛了）時不必。
    $error = static fn ( string $uri, string ...$extra ): ?array => json_decode( $fetch( $uri, $extra )['body'], true );
    $full = "X-Test-Object-Cache: OOM command not allowed when used memory > 'maxmemory'.";
    $rescue = [ 'loaded' => true, 'refused' => true, 'classes' => [ true, true, true ], 'shutdown' => [ 'maybeRun' ] ];
    $nothing = [ 'loaded' => false, 'refused' => false, 'classes' => [], 'shutdown' => [] ];
    expect_same( $rescue, $error( '/not-cached/', $full ), 'Redis is full before the plugins are loaded: it is cleaned at the end of the request' );
    expect_same( $rescue, $error( '/not-cached/?s=x', $full ), 'Also for a page that is never cached' );
    expect_same( $nothing, $error( '/not-cached/', 'X-Test-Object-Cache: Connection refused' ), 'Other errors do not load it' );
    expect_same( [ true, false, [] ], array_values( array_intersect_key( $error( '/not-cached/', $full, 'X-Test-Plugin-Loaded: 1' ), [ 'loaded' => 1, 'refused' => 1, 'shutdown' => 1 ] ) ),
        'The plugin itself takes care once it is loaded' );

    $etag = (string) $header( $gzip, 'etag' );
    $revalidated = $fetch( '/hello/', [ 'If-None-Match: ' . $etag, 'Cache-Control: max-age=0' ] );
    expect_same( 304, $revalidated['status'], 'Answer a reload with a matching ETag with 304' );
    expect_same( '', $revalidated['body'], '304 has no body' );
    expect_same( 200, $fetch( '/hello/', [ 'If-None-Match: "other"' ] )['status'], 'A different ETag gets the full page' );

    $head = $fetch( '/hello/', [], true );
    expect_same( 200, $head['status'], 'Serve HEAD from cache' );
    expect_same( (string) strlen( $html ), $header( $head, 'content-length' ), 'HEAD reports the body length' );

    $tracked = $fetch( '/hello/?utm_source=fb&fbclid=abc', [ 'Cookie: _ga=GA1.1.1.1; PHPSESSID=abc; pys_first_visit=1' ] );
    expect_same( 'HIT', $header( $tracked, 'x-ys-cache' ), 'Serve ad landings with analytics cookies' );

    // 網址只差結尾斜線、存好的那一頁就在快取裡：讀取器自己回 301，和 WordPress 會做的一樣，但不必載入 WordPress（每次一秒以上）。
    // 查詢字串原樣帶過去；路徑保留訪客打的寫法。
    foreach ( [
        '/product/soap'                                      => '/product/soap/',
        '/product/soap?utm_source=fb&gclid=a%20b'            => '/product/soap/?utm_source=fb&gclid=a%20b',
        '/product/soap?&fbclid=abc&'                         => '/product/soap/?&fbclid=abc&',
        '/product/%E8%82%A5%E7%9A%82'                        => '/product/%E8%82%A5%E7%9A%82/',
        '/no-slash-site/?utm_medium=email'                   => '/no-slash-site?utm_medium=email',
    ] as $uri => $target ) {
        foreach ( [ 'GET' => false, 'HEAD' => true ] as $method => $onlyHead ) {
            $moved = $fetch( $uri, [ 'Cookie: _ga=GA1.1.1.1; cookieyes-consent=consent:yes' ], $onlyHead );
            expect_same( [ 301, 'https://' . $host . $target, 'HIT', 'early', 'private, no-cache', '0', '' ],
                [ $moved['status'], $header( $moved, 'location' ), $header( $moved, 'x-ys-cache' ), $header( $moved, 'x-ys-cache-engine' ), $header( $moved, 'cache-control' ), $header( $moved, 'x-accel-expires' ), $moved['body'] ],
                'Redirect to the stored page without WordPress: ' . $method . ' ' . $uri );
        }
    }
    expect_same( 'HIT', $header( $fetch( '/product/soap/' ), 'x-ys-cache' ), 'The page itself is served as before' );
    // 「對購物車內有商品的顧客也送出快取頁面」開著時，他們也直接轉；關著時照舊進 WordPress。
    $cart = 'Cookie: woocommerce_items_in_cart=1; woocommerce_cart_hash=abc; wp_woocommerce_session_abc=x';
    expect_same( [ 301, 'HIT' ], [ $fetch( '/product/soap', [ $cart, 'X-Test-Serve-Carts: 1' ] )['status'], $header( $fetch( '/product/soap', [ $cart, 'X-Test-Serve-Carts: 1' ] ), 'x-ys-cache' ) ],
        'Customers with a cart are redirected while they are served cached pages' );
    expect_same( [ 200, 'WORDPRESS', 'cookie' ], [ $fetch( '/product/soap', [ $cart ] )['status'], $fetch( '/product/soap', [ $cart ] )['body'], $header( $fetch( '/product/soap', [ $cart ] ), 'x-ys-cache-early' ) ],
        'Customers with a cart go to WordPress while they are not' );
    // 其他情況照舊交給 WordPress：寫入時 WordPress 沒有說會轉、只有另外快取的參數那一份、不是頁面的參數、登入的人、要 JSON 的請求、
    // 語言依訪客的偏好決定的頁面、沒有存那一頁。
    foreach ( [
        '/hello'                       => [ [], 'miss' ],
        '/shop?product=abc-soap'       => [ [], 'miss' ],
        '/product/soap?product=x'      => [ [], 'miss' ],
        '/product/soap?add-to-cart=12' => [ [], 'query' ],
        '/product/soap?a'              => [ [], 'query' ],
        '/product/soap'                => [ [ 'Cookie: wordpress_logged_in_abc=1' ], 'cookie' ],
        '/product/soap?utm_source=x'   => [ [ 'Accept: application/json, text/plain, */*' ], 'miss' ],
        '/preferred'                   => [ [], 'miss' ],
        '/product/unknown'             => [ [], 'miss' ],
    ] as $uri => [ $sent, $reason ] ) {
        $left = $fetch( $uri, $sent );
        expect_same( [ 200, 'WORDPRESS', $reason ], [ $left['status'], $left['body'], $header( $left, 'x-ys-cache-early' ) ], 'Leave the other slash to WordPress: ' . $uri . ' ' . implode( $sent ) );
    }
    // 更新外掛的那幾秒，OPcache 裡可能還是舊版的儲存區類別，它不認得這種轉址：照舊交給 WordPress，沒有 PHP 錯誤。
    foreach ( [ 'templates', 'src' ] as $folder ) {
        mkdir( $root . '/mixed/' . $folder, 0700, true );
    }
    foreach ( [ 'templates/early-cache.php', 'src/YSCacheEarlyRequest.php', 'src/YSCacheEarlyOutput.php' ] as $file ) {
        copy( dirname( __DIR__ ) . '/' . $file, $root . '/mixed/' . $file );
    }
    $current = (string) file_get_contents( dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php' );
    file_put_contents( $root . '/mixed/src/YSCacheEarlyStore.php', str_replace( 'function otherSlash(', 'function renamed(', $current, $renamed ) );
    $probe = stream_socket_server( 'tcp://127.0.0.1:0' );
    $older = stream_socket_get_name( $probe, false );
    fclose( $probe );
    $env['YS_TEST_READER'] = $root . '/mixed';
    $serve( $older, [ 'log_errors=1', 'display_errors=0', 'error_log=' . $root . '/mixed.log' ] );
    unset( $env['YS_TEST_READER'] );
    expect_same( [ 1, 200, 'WORDPRESS', 'miss', 'HIT', '' ], [ $renamed, $fetch( '/product/soap', [], false, $older )['status'], $fetch( '/product/soap', [], false, $older )['body'],
        $header( $fetch( '/product/soap', [], false, $older ), 'x-ys-cache-early' ), $header( $fetch( '/product/soap/', [], false, $older ), 'x-ys-cache' ), trim( (string) @file_get_contents( $root . '/mixed.log' ) ) ],
        'The new reader together with the store class of the previous version' );
    expect_same( true, YSCacheEarlyStore::invalidatePath( $directory, '/product/soap/' ), 'Purge the page' );
    expect_same( [ 200, 'WORDPRESS', 'miss' ], [ $fetch( '/product/soap' )['status'], $fetch( '/product/soap' )['body'], $header( $fetch( '/product/soap' ), 'x-ys-cache-early' ) ], 'A purged page may have moved: ask WordPress' );

    // 依請求的類型協商的頁面：瀏覽器照常命中。JSON、XML 請求（Mastodon 以網址查詢時把 text/html 列在低 q 值）原樣交給 WordPress，
    // 由外掛回它自己的格式。沒有協商的頁面照常送給這種請求：WordPress 對它們也回同一份 HTML。
    $mastodon = 'Accept: application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams", text/html;q=0.1';
    expect_same( [ 'HIT', $html ], [ $header( $fetch( '/actor/' ), 'x-ys-cache' ), $fetch( '/actor/', [ 'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8' ] )['body'] ],
        'Serve a page that negotiates to browsers' );
    foreach ( [ $mastodon, 'Accept: application/json, text/plain, */*', 'Accept: text/html, text/xml' ] as $accept ) {
        foreach ( [ 'GET' => false, 'HEAD' => true ] as $method => $onlyHead ) {
            $data = $fetch( '/actor/?utm_source=fb', [ $accept ], $onlyHead );
            expect_same( [ null, 'header', '0', '/actor/?utm_source=fb' ],
                [ $header( $data, 'x-ys-cache' ), $header( $data, 'x-ys-cache-early' ), $header( $data, 'x-test-buffers' ), rawurldecode( (string) $header( $data, 'x-test-uri' ) ) ],
                'Leave a JSON or XML request for a page that negotiates to WordPress: ' . $method . ' ' . $accept );
        }
    }
    expect_same( [ 'HIT', $html ], [ $header( $fetch( '/hello/', [ $mastodon ] ), 'x-ys-cache' ), $fetch( '/hello/', [ $mastodon ] )['body'] ], 'A page that does not negotiate is served to the same request' );

    // Polylang 依訪客偏好決定語言的頁面：副本是預設語言，偏好其他語言的訪客交給 WordPress。那次渲染也可能寫入，照樣整理網址、開啟緩衝。
    foreach ( [ [], [ 'Accept-Language: zh-TW,zh;q=0.9,en;q=0.8' ], [ 'Accept-Language: en', 'Cookie: pll_language=zh' ] ] as $sent ) {
        expect_same( 'HIT', $header( $fetch( '/offer/?utm_source=fb', $sent ), 'x-ys-cache' ), 'Serve the default language: ' . implode( '; ', $sent ) );
    }
    foreach ( [ [ 'Accept-Language: en-US,en;q=0.9' ], [ 'Accept-Language: zh-TW', 'Cookie: pll_language=en' ] ] as $sent ) {
        $foreign = $fetch( '/offer/?utm_source=fb', $sent );
        // 兩層：最外層的緩衝，以及拿掉追蹤參數後補回轉址參數的那一層。
        expect_same( [ 'WORDPRESS', 'language', '2', '%2Foffer%2F' ], [ $foreign['body'], $header( $foreign, 'x-ys-cache-early' ), $header( $foreign, 'x-test-buffers' ), $header( $foreign, 'x-test-uri' ) ],
            'Leave another language to WordPress: ' . implode( '; ', $sent ) );
    }

    // 未命中的廣告著陸頁：讀取器拿掉追蹤參數再交給 WordPress，WordPress 看到的是乾淨網址，渲染後存成乾淨網址的副本。
    $seen = static fn ( array $response, string $name ): ?string => isset( $response['headers'][ $name ][0] ) ? rawurldecode( $response['headers'][ $name ][0] ) : null;
    $landing = $fetch( '/landing/?utm_source=fb&utm_campaign=spring+sale&fbclid=IwAR0abc' );
    expect_same( 'WORDPRESS', $landing['body'], 'Render a missing ad landing in WordPress' );
    expect_same( 'miss', $header( $landing, 'x-ys-cache-early' ), 'Report the miss' );
    expect_same( [ '/landing/', '', '[]' ], [ $seen( $landing, 'x-test-uri' ), $seen( $landing, 'x-test-query' ), $seen( $landing, 'x-test-get' ) ], 'WordPress renders the clean URL' );
    expect_same( false, str_contains( (string) $seen( $landing, 'x-test-request' ), 'utm_' ), 'Tracking parameters leave $_REQUEST too' );
    expect_same( 'utm_source=fb&utm_campaign=spring+sale&fbclid=IwAR0abc', $seen( $landing, 'x-test-stripped' ), 'Record the stripped segments for redirects and the print check' );
    // 交給 WordPress 的訪客網址（拿掉追蹤參數之後）：外掛之後改寫 REQUEST_URI 時，寫入端仍以它為鍵。
    expect_same( '/landing/', $seen( $landing, 'x-test-visitor-uri' ), 'Remember the visitor address handed to WordPress' );
    expect_same( '/Ad-Landing/?utm_source=fb', $seen( $fetch( '/Ad-Landing/?utm_source=fb' ), 'x-test-visitor-uri' ), 'Remember the address of a request the reader leaves alone' );

    // 直接送出的 Location（不經過 wp_redirect 篩選器）：轉到本站時同樣補回拿掉的追蹤參數，狀態碼不變；外站網址不變。
    foreach ( [
        '/moved/'        => [ 302, 'https://' . $host . '/fr/', 'https://' . $host . '/fr/?gclid=Cj0abc&utm_source=google' ],
        '/moved-slug/'   => [ 301, '/fr/page/?lang=fr', '/fr/page/?lang=fr&gclid=Cj0abc&utm_source=google' ],
        '/moved-abroad/' => [ 302, 'https://elsewhere.example/fr/', 'https://elsewhere.example/fr/' ],
        // 外掛自己決定的狀態碼，PHP 不會改成 302。
        '/moved-shown/'  => [ 200, '/fr/', '/fr/?gclid=Cj0abc&utm_source=google' ],
    ] as $path => [ $status, $plainTarget, $trackedTarget ] ) {
        foreach ( [ 'GET' => false, 'HEAD' => true ] as $method => $onlyHead ) {
            $direct = $fetch( $path, [], $onlyHead );
            $ad = $fetch( $path . '?gclid=Cj0abc&utm_source=google', [], $onlyHead );
            expect_same( [ $status, $plainTarget, $status, $trackedTarget ], [ $direct['status'], $header( $direct, 'location' ), $ad['status'], $header( $ad, 'location' ) ],
                'Keep tracking parameters on a redirect that a plugin sends itself: ' . $method . ' ' . $path );
        }
    }

    // 網站在 drop-in 之前（wp-config.php、防火牆）登記的 header_register_callback() 照常執行：補回追蹤參數不能取代它（PHP 只保留最後一個）。
    foreach ( [ '/landing/?utm_source=fb' => [ 200, null ], '/moved/?gclid=Cj0abc' => [ 302, 'https://' . $host . '/fr/?gclid=Cj0abc' ],
        '/moved-slug/?fbclid=IwAR0abc' => [ 301, '/fr/page/?lang=fr&fbclid=IwAR0abc' ] ] as $uri => [ $status, $target ] ) {
        foreach ( [ 'GET' => false, 'HEAD' => true ] as $method => $onlyHead ) {
            $guarded = $fetch( $uri, [ 'X-Test-Header-Callback: 1' ], $onlyHead );
            expect_same( [ $status, $target, 'kept' ], [ $guarded['status'], $header( $guarded, 'location' ), $header( $guarded, 'x-test-firewall' ) ],
                'Keep the site\'s own header callback while restoring tracking parameters: ' . $method . ' ' . $uri );
        }
    }
    // 外掛送出 Location 之後又輸出超過最外層緩衝大小的內容：標頭在中途送出，之後補參數的那一層不再改標頭，不會留下 PHP 警告。
    $probe = stream_socket_server( 'tcp://127.0.0.1:0' );
    $logged = stream_socket_get_name( $probe, false );
    fclose( $probe );
    $serve( $logged, [ 'log_errors=1', 'display_errors=0', 'error_log=' . $root . '/errors.log' ] );
    $big = $fetch( '/moved-big/?gclid=Cj0abc', [], false, $logged );
    expect_same( [ 302, '/fr/?gclid=Cj0abc', 2880000 ], [ $big['status'], $header( $big, 'location' ), strlen( $big['body'] ) ], 'Restore the parameters of a redirect with a large body' );
    expect_same( false, str_contains( (string) @file_get_contents( $root . '/errors.log' ), 'Cannot modify header information' ), 'Leave the headers alone once they are sent' );
    // 下載外掛以 readfile() 一次送出的檔案：從電子報或 Facebook 點進來（帶追蹤參數）也完整送出。PHP 一次寫入的內容不會照緩衝大小
    // 分段，經過任何一層輸出緩衝時整個檔案都要先收進那一層、再複製一份給回呼，記憶體不夠時訪客收到 0 位元組。
    $big = $root . '/big.zip';
    $chunk = str_repeat( 'PK0123456789abcdef', 4096 );
    $handle = fopen( $big, 'wb' );
    for ( $written = 0; $written < 16 * 1048576; $written += strlen( $chunk ) ) {
        fwrite( $handle, $chunk );
    }
    fclose( $handle );
    $probe = stream_socket_server( 'tcp://127.0.0.1:0' );
    $tight = stream_socket_get_name( $probe, false );
    fclose( $probe );
    $serve( $tight, [ 'memory_limit=24M', 'log_errors=1', 'display_errors=0', 'error_log=' . $root . '/download.log' ] );
    foreach ( [ '/files/big.zip', '/files/big.zip?utm_source=newsletter&utm_medium=email', '/files/big.zip?fbclid=IwAR0abc' ] as $uri ) {
        $download = $fetch( $uri, [ 'Cookie: _ga=GA1.1.1.1' ], false, $tight );
        expect_same( [ 200, '0', filesize( $big ), true ],
            [ $download['status'], $header( $download, 'x-test-buffers' ), strlen( $download['body'] ), hash( 'sha256', $download['body'] ) === hash_file( 'sha256', $big ) ],
            'Send a download written in one call whole: ' . $uri );
    }
    expect_same( '', trim( (string) @file_get_contents( $root . '/download.log' ) ), 'A download leaves no PHP errors' );
    // 補回參數的那一層開在最外層的緩衝裡面（最外層要看得到 php.ini 開的緩衝），不寫入的 HEAD 請求只有這一層。逐段輸出的內容每 4 KB
    // 往外送一次；一次寫入的檔案會整份收進這一層，所以檔案的網址不拿掉參數、不開這一層（見上面的下載）。
    $restoring = 'YangSheep\Cache\YSCacheEarlyRequest::restoreLocation:4096';
    $outermost = 'YangSheep\Cache\YSCacheEarlyOutput::finish:2097153';
    expect_same( [ $outermost . ',' . $restoring, $restoring, $outermost ],
        [ $header( $fetch( '/landing/?utm_source=fb' ), 'x-test-handlers' ), $header( $fetch( '/landing/?utm_source=fb', [], true ), 'x-test-handlers' ), $header( $fetch( '/landing/' ), 'x-test-handlers' ) ],
        'The restoring layer sits inside the outermost buffer and only when parameters were stripped' );

    // YS CART 的商品網址依參數值各存一份；追蹤參數照樣不影響命中，其他值各自未命中。
    $product = $fetch( '/shop/?product=abc-soap' );
    expect_same( [ 'HIT', $productHtml ], [ $header( $product, 'x-ys-cache' ), $product['body'] ], 'Serve the product variant' );
    expect_same( 'HIT', $header( $fetch( '/shop/?utm_source=line&product=abc-soap' ), 'x-ys-cache' ), 'Serve the product variant to ad traffic' );
    $otherProduct = $fetch( '/shop/?product=lavender&gclid=Cj0K' );
    expect_same( 'miss', $header( $otherProduct, 'x-ys-cache-early' ), 'Another product is its own entry' );
    expect_same( [ '/shop/?product=lavender', 'product=lavender', '{"product":"lavender"}', 'gclid=Cj0K' ],
        [ $seen( $otherProduct, 'x-test-uri' ), $seen( $otherProduct, 'x-test-query' ), $seen( $otherProduct, 'x-test-get' ), $seen( $otherProduct, 'x-test-stripped' ) ], 'Keep the product parameter and strip only tracking' );
    expect_same( 'miss', $header( $fetch( '/shop/' ), 'x-ys-cache-early' ), 'The plain shop page is its own entry' );

    // curl 會去掉結尾單獨的 ?：這種請求（例如沒有欄位的 GET 表單）直接以 socket 送出原始的請求行。
    $raw = static function ( string $target, array $extra = [] ) use ( $host ): array {
        $socket = fsockopen( '127.0.0.1', (int) substr( $host, strrpos( $host, ':' ) + 1 ), $errno, $error, 10 );
        fwrite( $socket, "GET {$target} HTTP/1.1\r\nHost: {$host}\r\nUser-Agent: Mozilla/5.0 Chrome/148.0\r\nAccept: text/html\r\n"
            . implode( '', array_map( static fn ( string $line ): string => $line . "\r\n", $extra ) ) . "Connection: close\r\n\r\n" );
        $response = (string) stream_get_contents( $socket );
        fclose( $socket );
        $headers = [];
        foreach ( explode( "\r\n", (string) strstr( $response, "\r\n\r\n", true ) ) as $line ) {
            if ( str_contains( $line, ':' ) ) {
                [ $name, $value ] = explode( ':', $line, 2 );
                $headers[ strtolower( trim( $name ) ) ][] = trim( $value );
            }
        }
        return [ 'headers' => $headers ];
    };
    $bare = $raw( '/landing/?' );
    expect_same( [ 'miss', '/landing/', '', '-' ], [ $header( $bare, 'x-ys-cache-early' ), $seen( $bare, 'x-test-uri' ), $seen( $bare, 'x-test-query' ), $seen( $bare, 'x-test-stripped' ) ],
        'Drop a bare question mark before WordPress renders' );
    expect_same( 'https://' . $host . '/no-slash-site', $header( $raw( '/no-slash-site/?' ), 'location' ), 'Drop a bare question mark from the redirect too' );
    $bareConsent = $raw( '/landing/?', [ 'Cookie: cookieyes-consent=consent:yes' ] );
    expect_same( '/landing/?', $seen( $bareConsent, 'x-test-uri' ), 'Keep a bare question mark when the render is never stored' );
    // PHP session cookie 的訪客也可能寫入（寫入端在輸出時確認渲染沒有開啟這個 session），所以一樣整理。
    $bareSession = $raw( '/landing/?', [ 'Cookie: PHPSESSID=abc' ] );
    expect_same( '/landing/', $seen( $bareSession, 'x-test-uri' ), 'Drop a bare question mark for a PHP session visitor' );

    // 空段落與追蹤參數一起拿掉：WordPress 看到、印進頁面的是整理後的網址。
    foreach ( [
        '/landing/?&&' => [ '/landing/', '', '[]', '-' ],
        '/landing/?&fbclid=IwAR0abc&' => [ '/landing/', '', '[]', 'fbclid=IwAR0abc' ],
        '/shop/?&product=lavender&&' => [ '/shop/?product=lavender', 'product=lavender', '{"product":"lavender"}', '-' ],
    ] as $uri => $clean ) {
        $tidied = $fetch( $uri );
        expect_same( [ 'miss', ...$clean ], [ $header( $tidied, 'x-ys-cache-early' ), $seen( $tidied, 'x-test-uri' ), $seen( $tidied, 'x-test-query' ),
            $seen( $tidied, 'x-test-get' ), $seen( $tidied, 'x-test-stripped' ) ], 'Tidy the query before WordPress renders: ' . $uri );
    }
    expect_same( 'HIT', $header( $fetch( '/shop/?&product=abc-soap&' ), 'x-ys-cache' ), 'Serve the product variant despite empty segments' );
    $untidy = $fetch( '/landing/?&&', [ 'Cookie: cookieyes-consent=consent:yes' ] );
    expect_same( [ 'miss', '/landing/?&&' ], [ $header( $untidy, 'x-ys-cache-early' ), $seen( $untidy, 'x-test-uri' ) ], 'Leave the query alone when the render is never stored' );
    // 名稱或值是編碼過的別名寫法：已有的副本照常送出；未命中時原樣交給 WordPress（不拿掉追蹤參數，寫入端也不寫入）。
    expect_same( [ 'HIT', $productHtml ], [ $header( $fetch( '/shop/?product=abc%2Dsoap' ), 'x-ys-cache' ), $fetch( '/shop/?%70roduct=abc-soap' )['body'] ], 'Serve an encoded alias from the canonical copy' );
    $encoded = $fetch( '/shop/?product=lav%65nder&utm_source=fb' );
    expect_same( [ 'miss', '/shop/?product=lav%65nder&utm_source=fb', '-' ], [ $header( $encoded, 'x-ys-cache-early' ), $seen( $encoded, 'x-test-uri' ), $seen( $encoded, 'x-test-stripped' ) ],
        'Hand a missing encoded alias to WordPress untouched' );

    // 不送快取的請求原樣交給 WordPress（登入者、功能參數），追蹤參數照常保留。
    $bypassed = $fetch( '/landing/?utm_source=fb', [ 'Cookie: wordpress_logged_in_abc=1' ] );
    expect_same( [ 'cookie', '/landing/?utm_source=fb', '-' ], [ $header( $bypassed, 'x-ys-cache-early' ), $seen( $bypassed, 'x-test-uri' ), $seen( $bypassed, 'x-test-stripped' ) ], 'Leave bypassed requests untouched' );
    // 不會寫入的請求也原樣交給 WordPress：排除路徑與公開表單路徑、帶寫入端不接受的 cookie。
    $excluded = $fetch( '/members/vip/?utm_source=fb' );
    expect_same( [ 'miss', '/members/vip/?utm_source=fb', '-' ], [ $header( $excluded, 'x-ys-cache-early' ), $seen( $excluded, 'x-test-uri' ), $seen( $excluded, 'x-test-stripped' ) ], 'Leave excluded paths untouched' );
    $form = $fetch( '/contact/?utm_source=fb' );
    expect_same( [ '/contact/?utm_source=fb', '{"utm_source":"fb"}' ], [ $seen( $form, 'x-test-uri' ), $seen( $form, 'x-test-get' ) ], 'Leave public form paths untouched' );
    $consent = $fetch( '/landing/?utm_source=fb', [ 'Cookie: cookieyes-consent=consent:yes' ] );
    expect_same( [ 'miss', '/landing/?utm_source=fb', '-' ], [ $header( $consent, 'x-ys-cache-early' ), $seen( $consent, 'x-test-uri' ), $seen( $consent, 'x-test-stripped' ) ], 'Leave visitors the writer refuses untouched' );
    $session = $fetch( '/landing/?utm_source=fb', [ 'Cookie: PHPSESSID=abc' ] );
    expect_same( [ '/landing/', 'utm_source=fb' ], [ $seen( $session, 'x-test-uri' ), $seen( $session, 'x-test-stripped' ) ], 'Strip for a PHP session visitor (the writer checks the render)' );
    $analytics = $fetch( '/landing/?utm_source=fb', [ 'Cookie: _ga=GA1.1.1.1' ] );
    expect_same( [ '/landing/', 'utm_source=fb' ], [ $seen( $analytics, 'x-test-uri' ), $seen( $analytics, 'x-test-stripped' ) ], 'Strip for visitors with analytics cookies only' );
    $functional = $fetch( '/landing/?add-to-cart=12&utm_source=fb' );
    expect_same( [ 'query', '/landing/?add-to-cart=12&utm_source=fb' ], [ $header( $functional, 'x-ys-cache-early' ), $seen( $functional, 'x-test-uri' ) ], 'Leave functional queries untouched' );

    // 只有可能寫入的頁面才開最外層的輸出緩衝。PHP 一次寫入整個檔案（readfile()）時會先把它全部收進緩衝，大檔案會用完記憶體：
    // 排除路徑、公開表單路徑、檔案的網址與 HEAD 請求（寫入端只存 GET）都不開，站方能以「排除」讓 PHP 送出的下載照常運作。
    foreach ( [
        '/landing/' => [ '1', 'a page' ], '/landing/hello-world.html' => [ '1', 'a page whose address ends in .html' ], '/v2.0/' => [ '1', 'a page with a dot in its address' ],
        '/members/vip/' => [ '0', 'an excluded path' ], '/contact/' => [ '0', 'a public form path' ],
        '/files/demo.zip' => [ '0', 'a download' ], '/files/demo.mp4/' => [ '0', 'a download with a trailing slash' ],
    ] as $uri => [ $levels, $label ] ) {
        $miss = $fetch( $uri );
        expect_same( [ 'miss', $levels ], [ $header( $miss, 'x-ys-cache-early' ), $header( $miss, 'x-test-buffers' ) ], 'Output buffers opened for ' . $label );
    }
    // 檔案的網址帶著追蹤參數也一樣：原樣交給 WordPress（與排除路徑相同），不拿掉參數，也不開補轉址參數的那一層。
    foreach ( [ '/files/demo.zip?utm_source=fb', '/files/demo.pdf?fbclid=IwAR0abc', '/files/demo.mp4/?utm_medium=email&gclid=Cj0abc' ] as $uri ) {
        foreach ( [ 'GET' => false, 'HEAD' => true ] as $method => $onlyHead ) {
            $download = $fetch( $uri, [ 'Cookie: _ga=GA1.1.1.1' ], $onlyHead );
            expect_same( [ 'miss', '0', $uri, '-' ], [ $header( $download, 'x-ys-cache-early' ), $header( $download, 'x-test-buffers' ), $seen( $download, 'x-test-uri' ), $seen( $download, 'x-test-stripped' ) ],
                'Leave a download with tracking parameters untouched: ' . $method . ' ' . $uri );
        }
    }
    expect_same( '0', $header( $fetch( '/landing/', [], true ), 'x-test-buffers' ), 'A HEAD request is never stored and gets no buffer' );
    // 帶同意聲明 cookie 的訪客：寫入端接受哪些 cookie 由篩選器決定，讀取器不知道，照常開啟。
    expect_same( '1', $header( $fetch( '/landing/', [ 'Cookie: cookieyes-consent=consent:yes' ] ), 'x-test-buffers' ), 'The writer decides about consent cookies, so the buffer is open' );
    expect_same( '1', $header( $fetch( '/landing/', [ 'X-YS-Cache-Preload: fixture' ] ), 'x-test-buffers' ), 'A preload request gets the buffer' );

    $loggedIn = $fetch( '/hello/', [ 'Cookie: wordpress_logged_in_abc=1' ] );
    expect_same( 'WORDPRESS', $loggedIn['body'], 'Logged-in users go to WordPress' );
    expect_same( 'cookie', $header( $loggedIn, 'x-ys-cache-early' ), 'Explain the bypass' );
    expect_same( 'miss', $header( $fetch( '/missing/' ), 'x-ys-cache-early' ), 'Report a miss for unknown pages' );
    expect_same( 'miss', $header( $fetch( '/hello/', [ 'User-Agent: Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) Mobile/15E148' ] ), 'x-ys-cache-early' ), 'Phones need their own entry' );
    expect_same( 'query', $header( $fetch( '/hello/?add-to-cart=12' ), 'x-ys-cache-early' ), 'Functional queries go to WordPress' );

    // 主機讓 PHP 自己壓縮頁面時，命中一樣送出存好的 gzip 內容：讀取器送出 Content-Length 之後，PHP 不會再壓縮一次。
    foreach ( [ [ 'zlib.output_compression=On' ], [ 'output_handler=ob_gzhandler' ], [ 'output_buffering=4096' ] ] as $ini ) {
        $probe = stream_socket_server( 'tcp://127.0.0.1:0' );
        $address = stream_socket_get_name( $probe, false );
        fclose( $probe );
        $serve( $address, $ini );
        $label = ' with ' . implode( ' ', $ini );
        $native = $fetch( '/hello/', [ 'Accept-Encoding: gzip, deflate, br' ], false, $address );
        expect_same( [ [ 'HIT' ], [ 'gzip' ], [ (string) strlen( $native['body'] ) ], [ 'Accept-Encoding' ] ],
            [ $native['headers']['x-ys-cache'] ?? null, $native['headers']['content-encoding'] ?? null, $native['headers']['content-length'] ?? null, $native['headers']['vary'] ?? null ],
            'Send the stored gzip once' . $label );
        expect_same( $html, gzdecode( $native['body'] ), 'The gzip body decodes to the exact HTML' . $label );
        $plain = $fetch( '/hello/', [], false, $address );
        expect_same( [ null, $html ], [ $header( $plain, 'content-encoding' ), $plain['body'] ], 'Clients without gzip get plain HTML' . $label );
        expect_same( 304, $fetch( '/hello/', [ 'Accept-Encoding: gzip', 'If-None-Match: ' . $etag ], false, $address )['status'], 'Answer a reload with 304' . $label );
        $cart = $fetch( '/?wc-ajax=get_refreshed_fragments', [ 'Accept-Encoding: gzip, deflate, br' ], false, $address );
        expect_same( [ 'HIT', null, (string) strlen( $fragments ), $fragments ], [ $header( $cart, 'x-ys-cache' ), $header( $cart, 'content-encoding' ), $header( $cart, 'content-length' ), $cart['body'] ], 'Mini-cart fragments' . $label );
    }
    // 主機以 php_admin_value 鎖住 zlib.output_compression：PHP 一定會壓縮，所以送出沒有壓縮的內容、不宣告長度（否則瀏覽器收到壓縮兩次的
    // 內容，或長度與實際不符的回應）。以 output_handler 壓縮的主機也一樣：PHP 用同一個設定關掉它。
    foreach ( [ 'output_handler=ob_gzhandler', 'zlib.output_compression=On' ] as $ini ) {
        $probe = stream_socket_server( 'tcp://127.0.0.1:0' );
        $address = stream_socket_get_name( $probe, false );
        fclose( $probe );
        $serve( $address, [ $ini, 'auto_prepend_file=' . __DIR__ . '/fixtures/locked-compression.php' ] );
        foreach ( [ 'page' => [ '/hello/', $html ], 'fragments' => [ '/?wc-ajax=get_refreshed_fragments', $fragments ] ] as $label => [ $uri, $content ] ) {
            $locked = $fetch( $uri, [ 'Accept-Encoding: gzip, deflate, br' ], false, $address );
            expect_same( [ [ 'HIT' ], [ 'gzip' ], null, $content ],
                [ $locked['headers']['x-ys-cache'] ?? null, $locked['headers']['content-encoding'] ?? null, $header( $locked, 'content-length' ), gzdecode( $locked['body'] ) ],
                'A host that does not let the script turn off PHP compression compresses it once: ' . $label . ' with ' . $ini );
        }
    }
    $plain = $fetch( '/hello/', [], false, $address );
    expect_same( [ null, (string) strlen( $html ), $html ], [ $header( $plain, 'content-encoding' ), $header( $plain, 'content-length' ), $plain['body'] ], 'Without gzip there is nothing to turn off' );

    file_put_contents( $policy, "<?php // changed security policy\n" );
    $changed = $fetch( '/hello/?utm_medium=cpc' );
    expect_same( [ 'policy', '2' ], [ $header( $changed, 'x-ys-cache-early' ), $header( $changed, 'x-test-buffers' ) ], 'Stop replaying headers after the security policy changes' );
    expect_same( 'WORDPRESS', $changed['body'], 'Fall back to WordPress on policy change' );
    expect_same( [ '/hello/', 'utm_medium=cpc' ], [ rawurldecode( (string) $header( $changed, 'x-test-uri' ) ), rawurldecode( (string) $header( $changed, 'x-test-stripped' ) ) ], 'Strip tracking before re-rendering under the new policy' );

    echo "Early reader HTTP checks passed.\n";
} finally {
    foreach ( array_filter( $servers, 'is_resource' ) as $server ) {
        $status = proc_get_status( $server );
        if ( ! empty( $status['pid'] ) ) {
            DIRECTORY_SEPARATOR === '\\' ? exec( 'taskkill /F /T /PID ' . (int) $status['pid'] . ' 2>NUL' ) : posix_kill( (int) $status['pid'], 15 );
        }
        proc_terminate( $server );
        proc_close( $server );
    }
    $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
    foreach ( $files as $entry ) {
        $entry->isDir() && ! $entry->isLink() ? @rmdir( $entry->getPathname() ) : @unlink( $entry->getPathname() );
    }
    @rmdir( $root );
}
