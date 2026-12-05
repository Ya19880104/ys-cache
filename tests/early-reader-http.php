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

$server = null;
try {
    expect_same( true, YSCacheEarlyStore::initialize( $directory ), 'Initialize the store' );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/hello/', YSCacheEarlyStore::snapshot( $directory, '/hello/' ), $headers, $html, 600, 'd', hash_file( 'sha256', $policy ) ), 'Seed the desktop entry under the current security policy' );
    $productHtml = str_replace( 'Cached product list', 'Cached product detail', $html );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/shop/', YSCacheEarlyStore::snapshot( $directory, '/shop/' ), $headers, $productHtml, 600, 'd', hash_file( 'sha256', $policy ), null, 'product=abc-soap' ), 'Seed a YS CART product variant' );

    $env = array_merge( getenv(), [
        'YS_TEST_ABSPATH' => ABSPATH, 'YS_TEST_DIRECTORY' => $directory, 'YS_TEST_HOST' => $host,
        'YS_TEST_POLICY' => $policy, 'YS_TEST_DIGEST' => hash_file( 'sha256', $policy ),
        'YS_TEST_CACHE_QUERY' => 'product,ys_ec_cat,ys_ec_page',
        'YS_TEST_NEVER_STORE' => '/members/*,/contact/',
    ] );
    $command = [ PHP_BINARY, '-S', $host, __DIR__ . '/fixtures/early-router.php' ];
    $server = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $root . '/server.log', 'a' ], 2 => [ 'file', $root . '/server.log', 'a' ] ], $pipes, __DIR__, $env );
    $ready = false;
    for ( $i = 0; $i < 50 && ! $ready; $i++ ) {
        usleep( 100000 );
        $socket = @fsockopen( '127.0.0.1', $port, $errno, $error, 0.2 );
        if ( $socket ) {
            fclose( $socket );
            $ready = true;
        }
    }
    expect_same( true, $ready, 'Start the PHP built-in server' );

    $fetch = static function ( string $path, array $extra = [], bool $head = false ) use ( $host ): array {
        $curl = curl_init( 'http://' . $host . $path );
        curl_setopt_array( $curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_NOBODY => $head,
            CURLOPT_HTTPHEADER => array_merge( [ 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/148.0', 'Accept: text/html' ], $extra ),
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

    $loggedIn = $fetch( '/hello/', [ 'Cookie: wordpress_logged_in_abc=1' ] );
    expect_same( 'WORDPRESS', $loggedIn['body'], 'Logged-in users go to WordPress' );
    expect_same( 'cookie', $header( $loggedIn, 'x-ys-cache-early' ), 'Explain the bypass' );
    expect_same( 'miss', $header( $fetch( '/missing/' ), 'x-ys-cache-early' ), 'Report a miss for unknown pages' );
    expect_same( 'miss', $header( $fetch( '/hello/', [ 'User-Agent: Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) Mobile/15E148' ] ), 'x-ys-cache-early' ), 'Phones need their own entry' );
    expect_same( 'query', $header( $fetch( '/hello/?add-to-cart=12' ), 'x-ys-cache-early' ), 'Functional queries go to WordPress' );

    file_put_contents( $policy, "<?php // changed security policy\n" );
    $changed = $fetch( '/hello/?utm_medium=cpc' );
    expect_same( 'policy', $header( $changed, 'x-ys-cache-early' ), 'Stop replaying headers after the security policy changes' );
    expect_same( 'WORDPRESS', $changed['body'], 'Fall back to WordPress on policy change' );
    expect_same( [ '/hello/', 'utm_medium=cpc' ], [ rawurldecode( (string) $header( $changed, 'x-test-uri' ) ), rawurldecode( (string) $header( $changed, 'x-test-stripped' ) ) ], 'Strip tracking before re-rendering under the new policy' );

    echo "Early reader HTTP checks passed.\n";
} finally {
    if ( is_resource( $server ) ) {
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
