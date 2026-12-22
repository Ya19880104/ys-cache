<?php
// YSCachePreloadToken：預載請求的簽章、驗證與預載項目的寫法（YSCachePreload 用它）。另一份外掛的 drop-in 已經載入過這個類別時，
// YSCachePreload.php 沿用它、不再宣告一次（這個檔案以 --other-copy 執行）。

use YangSheep\Cache\YSCacheEarlyRequest as Request;
use YangSheep\Cache\YSCachePreloadToken as Token;

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

function expect_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
    }
}

define( 'ABSPATH', sys_get_temp_dir() . '/ys-cache-preload-token-test/' );
require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
require dirname( __DIR__ ) . '/src/YSCacheEarlyRequest.php';

// 子程序：drop-in 已經從另一份外掛（同主機的網站複本、搬家後留下的舊資料夾）載入 YSCachePreloadToken，WordPress 再載入這份外掛的
// YSCachePreload.php。回報用的是哪一個檔案的類別。
if ( ( $argv[1] ?? '' ) === '--other-copy' ) {
    require $argv[2];
    require dirname( __DIR__ ) . '/src/YSCachePreload.php';
    echo ( new ReflectionClass( Token::class ) )->getFileName();
    exit;
}

require dirname( __DIR__ ) . '/src/YSCachePreloadToken.php';

/** 以另一個 PHP 程序執行這個檔案：[ 結束碼, 輸出 ]。 */
function run_self( array $arguments ): array {
    $process = proc_open( array_merge( [ PHP_BINARY, __FILE__ ], $arguments ), [ 1 => [ 'pipe', 'w' ], 2 => [ 'redirect', 1 ] ], $pipes );
    if ( ! is_resource( $process ) ) {
        throw new RuntimeException( 'Could not start a PHP process.' );
    }
    $output = (string) stream_get_contents( $pipes[1] );
    fclose( $pipes[1] );
    return [ proc_close( $process ), $output ];
}

$now = 1764000000;
$key = 'preload-token-test-key';

// 簽章：<unix>.<HMAC-SHA256("ys-cache-preload|<unix>|<標準路徑>")>。
$token = Token::sign( '/product/soap/', $now, $key );
expect_same( 1, preg_match( '~\A1764000000\.[a-f0-9]{64}\z~', $token ), 'Token format' );
expect_same( hash_hmac( 'sha256', 'ys-cache-preload|1764000000|/product/soap/', $key ), substr( $token, 11 ), 'Token message layout' );
expect_same( Token::sign( '/product-category/%e6%89%8b/', $now, $key ), Token::sign( '/product-category/%E6%89%8B/', $now, $key ), 'Sign the canonical path' );

// 驗證：簽章對、300 秒內（前後都算）、GET 或 HEAD、路徑是這次請求的網址而且是合格的預載項目。
$signed = [ 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/product/soap/', Request::PRELOAD_HEADER => $token ];
expect_same( true, Token::verify( $signed, $key, $now ), 'Accept a valid token' );
foreach ( [ -300, 300 ] as $offset ) {
    expect_same( true, Token::verify( $signed, $key, $now + $offset ), 'Accept a token at the edge of the window: ' . $offset );
}
foreach ( [ -301, 301, -86400 ] as $offset ) {
    expect_same( false, Token::verify( $signed, $key, $now + $offset ), 'Reject a token outside the window: ' . $offset );
}
foreach ( [ 'GET' => true, 'HEAD' => true, 'POST' => false, 'PUT' => false, 'OPTIONS' => false, 'get' => false, '' => false ] as $method => $accepted ) {
    expect_same( $accepted, Token::verify( array_replace( $signed, [ 'REQUEST_METHOD' => $method ] ), $key, $now ), 'Method ' . var_export( $method, true ) );
}
expect_same( false, Token::verify( array_diff_key( $signed, [ 'REQUEST_METHOD' => true ] ), $key, $now ), 'Reject a request without a method' );
expect_same( false, Token::verify( array_replace( $signed, [ 'REQUEST_URI' => '/product/other/' ] ), $key, $now ), 'Reject a token for another path' );
expect_same( false, Token::verify( array_replace( $signed, [ 'REQUEST_URI' => '/Product/soap/' ] ), $key, $now ), 'Letter case outside percent-encoding is another path' );
expect_same( false, Token::verify( array_replace( $signed, [ 'REQUEST_URI' => '/product/soap/?add-to-cart=12' ] ), $key, $now ), 'Reject a query string' );
expect_same( false, Token::verify( array_diff_key( $signed, [ 'REQUEST_URI' => true ] ), $key, $now ), 'Reject a request without a URI' );
// 路徑本身不是合格的預載項目（查詢字串不是正規化的寫法、不能早期送出的路徑、太長）時，即使簽章對得上也不接受。
foreach ( [ '/product/soap/?add-to-cart', '/product/soap/?Page=2', '/store/?ys_ec_page=2&ys_ec_cat=soap', '/wp-admin/', '/' . str_repeat( 'a', 512 ) ] as $path ) {
    $request = [ 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path, Request::PRELOAD_HEADER => Token::sign( $path, $now, $key ) ];
    expect_same( false, Token::verify( $request, $key, $now ), 'Reject a signed path that is not a preload item: ' . substr( $path, 0, 40 ) );
}
// WordPress 的 HTTP 函式庫送出前把百分比編碼改成大寫：以小寫固定網址簽章的預載仍要通過。
$upper = [ 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/store/?product=%E4%B8%8A%E5%B8%9D-2', Request::PRELOAD_HEADER => Token::sign( '/store/?product=%e4%b8%8a%e5%b8%9d-2', $now, $key ) ];
expect_same( true, Token::verify( $upper, $key, $now ), 'Accept a signed item whose encoding the HTTP library uppercased' );
foreach ( [
    'tampered'           => substr( $token, 0, -1 ) . ( substr( $token, -1 ) === '0' ? '1' : '0' ),
    'moved timestamp'    => ( $now + 1 ) . substr( $token, 10 ),
    'uppercase hex'      => strtoupper( $token ),
    'no separator'       => str_replace( '.', '', $token ),
    'short signature'    => substr( $token, 0, -2 ),
    'leading space'      => ' ' . $token,
    'trailing newline'   => $token . "\n",
    'empty'              => '',
    'text'               => 'forged',
] as $label => $value ) {
    expect_same( false, Token::verify( array_replace( $signed, [ Request::PRELOAD_HEADER => $value ] ), $key, $now ), 'Reject a malformed token: ' . $label );
}
expect_same( false, Token::verify( array_replace( $signed, [ Request::PRELOAD_HEADER => [ $token ] ] ), $key, $now ), 'Reject a non-string header' );
expect_same( false, Token::verify( array_diff_key( $signed, [ Request::PRELOAD_HEADER => true ] ), $key, $now ), 'Reject a request without the header' );
expect_same( false, Token::verify( $signed, 'another-site-key', $now ), 'Reject a token signed with another key' );
expect_same( false, Token::verify( $signed, '', $now ), 'Reject when no key is available' );
// 沒有金鑰時（鹽值常數不能用）任何簽章都不接受，包括以空字串當金鑰簽的。
expect_same( false, Token::verify( array_replace( $signed, [ Request::PRELOAD_HEADER => Token::sign( '/product/soap/', $now, '' ) ] ), '', $now ),
    'Reject a token signed with the empty key' );

// 預載項目：路徑，或「路徑?另外快取的參數」（正規化寫法）；路徑最長 512 字元。
expect_same( [ '/store/', 'product=12' ], Token::split( '/store/?product=12' ), 'Split a query item' );
expect_same( [ '/store/', '' ], Token::split( '/store/' ), 'Split a plain path' );
expect_same( [ '/store/', 'a=1?b=2' ], Token::split( '/store/?a=1?b=2' ), 'Split at the first question mark' );
foreach ( [
    '/'                                    => true,
    '/product/soap/'                       => true,
    '/store/?product=%e4%b8%8a'            => true,
    '/' . str_repeat( 'a', 510 ) . '/'     => true,
    '/' . str_repeat( 'a', 511 ) . '/'     => false,
    '/store/?'                             => false,
    '/store/?product=%E4%B8%8A'            => false,
    '/store/?ys_ec_page=2&ys_ec_cat=soap'  => false,
    'store/'                               => false,
    '/wp-admin/'                           => false,
    '/feed/'                               => false,
] as $path => $valid ) {
    expect_same( $valid, Token::validPath( (string) $path ), 'Preload item: ' . substr( (string) $path, 0, 40 ) );
}

// drop-in 已經從另一份外掛載入 YSCachePreloadToken（drop-in 載入的外掛資料夾不一定是 WordPress 啟用的這一份）：WordPress 再載入
// YSCachePreload.php 時沿用已經載入的類別，不能再宣告一次（致命錯誤，每個請求都會失敗）。
$copy = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-preload-token-copy-' . bin2hex( random_bytes( 6 ) );
if ( ! mkdir( $copy, 0700 ) ) {
    throw new RuntimeException( 'Could not create the directory for the other copy.' );
}
try {
    $copied = $copy . DIRECTORY_SEPARATOR . 'YSCachePreloadToken.php';
    copy( dirname( __DIR__ ) . '/src/YSCachePreloadToken.php', $copied );
    [ $exitCode, $output ] = run_self( [ '--other-copy', $copied ] );
    expect_same( 0, $exitCode, "Load YSCachePreload.php after another copy of YSCachePreloadToken:\n" . $output );
    expect_same( realpath( $copied ), realpath( $output ), 'Keep the class the drop-in loaded' );
} finally {
    if ( is_file( $copy . DIRECTORY_SEPARATOR . 'YSCachePreloadToken.php' ) ) {
        unlink( $copy . DIRECTORY_SEPARATOR . 'YSCachePreloadToken.php' );
    }
    rmdir( $copy );
}

echo "Preload token checks passed.\n";
