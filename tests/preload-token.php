<?php
// YSCachePreloadToken：預載請求的簽章與驗證（WordPress 端的 YSCachePreload 與 drop-in 共用），以及 drop-in 的預載判定
// verdict()（設計 3.3 節「預載簽章」）。新金鑰 key() 由 wp-config 的 AUTH_KEY、AUTH_SALT 算出，常數的有效條件與 wp_salt() 相同：
// 有定義、不是空值、不是預設字串，也不和另一個鹽值常數相同。常數定義之後無法取消，每一種常數組合都在另一個 PHP 程序檢查
// （這個檔案以 --probe 執行）。drop-in 已經從另一份外掛載入這個類別時，YSCachePreload.php 沿用它、不再宣告一次（以 --other-copy 執行）。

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

// 子程序：定義指定的鹽值常數，回報常數能不能用、兩把金鑰，以及每個請求的判定。
if ( ( $argv[1] ?? '' ) === '--probe' ) {
    $input = json_decode( (string) base64_decode( (string) ( $argv[2] ?? '' ) ), true );
    foreach ( $input['constants'] as $name => $value ) {
        define( $name, $value );
    }
    echo json_encode( [
        'usable'   => Token::constantsUsable(),
        'key'      => Token::key(),
        'legacy'   => Token::legacyKey(),
        'verdicts' => array_map( static fn ( array $server ): string => Token::verdict( $server, $input['now'] ), $input['requests'] ),
    ] );
    exit;
}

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

/** 在另一個 PHP 程序定義 $constants，回傳 constantsUsable()、key()、legacyKey() 與每個請求的 verdict()。 */
function probe( array $constants, array $requests, int $now ): array {
    $input = base64_encode( (string) json_encode( [ 'constants' => $constants, 'requests' => $requests, 'now' => $now ] ) );
    [ , $output ] = run_self( [ '--probe', $input ] );
    $result = json_decode( $output, true );
    if ( ! is_array( $result ) ) {
        throw new RuntimeException( 'The probe failed: ' . $output );
    }
    return $result;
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

// 這個程序沒有定義鹽值常數：金鑰是空字串，判定是 unknown（交給寫入端用 wp_salt( 'auth' ) 驗證）。
expect_same( [ false, '', '', 'unknown' ], [ Token::constantsUsable(), Token::key(), Token::legacyKey(), Token::verdict( $signed, $now ) ], 'No salt constants' );

// 預載判定：常數組合各在一個程序檢查。
$salts = [
    'AUTH_KEY'         => 'g8#Kc2!pQ auth key',
    'SECURE_AUTH_KEY'  => 'v4@Lm9?wR secure auth key',
    'LOGGED_IN_KEY'    => 't1%Zx6&yN logged in key',
    'NONCE_KEY'        => 'h5^Pq3*sD nonce key',
    'AUTH_SALT'        => 'b7(Wn2)eF auth salt',
    'SECURE_AUTH_SALT' => 'k2[Yr8]uJ secure auth salt',
    'LOGGED_IN_SALT'   => 'm6{Tc4}iO logged in salt',
    'NONCE_SALT'       => 'p9<Va1>gH nonce salt',
];
$newKey = hash_hmac( 'sha256', 'ys-cache-preload-v2', $salts['AUTH_KEY'] . $salts['AUTH_SALT'] );
$legacyKey = $salts['AUTH_KEY'] . $salts['AUTH_SALT'];
$preload = static function ( string $signWith, int $time, array $override = [] ): array {
    return array_replace( [ 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/product/soap/', Request::PRELOAD_HEADER => Token::sign( '/product/soap/', $time, $signWith ) ], $override );
};
$requests = [
    'new key'             => $preload( $newKey, $now ),
    'legacy key'          => $preload( $legacyKey, $now ),
    'new key at the edge' => $preload( $newKey, $now - 300 ),
    'legacy key, HEAD'    => $preload( $legacyKey, $now, [ 'REQUEST_METHOD' => 'HEAD' ] ),
    'another key'         => $preload( 'another-site-key', $now ),
    'wp_salt with filter' => $preload( $legacyKey . 'filtered', $now ),
    'new key, expired'    => $preload( $newKey, $now - 301 ),
    'legacy key, future'  => $preload( $legacyKey, $now + 301 ),
    'new key, POST'       => $preload( $newKey, $now, [ 'REQUEST_METHOD' => 'POST' ] ),
    'new key, other path' => $preload( $newKey, $now, [ 'REQUEST_URI' => '/product/other/' ] ),
    'malformed'           => $preload( $newKey, $now, [ Request::PRELOAD_HEADER => 'forged' ] ),
    'no header'           => array_diff_key( $preload( $newKey, $now ), [ Request::PRELOAD_HEADER => true ] ),
];
$verdicts = [
    'new key' => 'valid', 'legacy key' => 'valid', 'new key at the edge' => 'valid', 'legacy key, HEAD' => 'valid',
    'another key' => 'forged', 'wp_salt with filter' => 'forged', 'new key, expired' => 'forged', 'legacy key, future' => 'forged',
    'new key, POST' => 'forged', 'new key, other path' => 'forged', 'malformed' => 'forged', 'no header' => 'forged',
];

// 常數可以用：金鑰由 AUTH_KEY . AUTH_SALT 算出；新金鑰與舊金鑰（過渡期）簽的都是 valid，其他是 forged。
foreach ( [
    'the eight salts of wp-config.php'      => $salts,
    'only AUTH_KEY and AUTH_SALT'           => array_intersect_key( $salts, [ 'AUTH_KEY' => true, 'AUTH_SALT' => true ] ),
    'SECRET_KEY and SECRET_SALT as well'    => $salts + [ 'SECRET_KEY' => 'secret key', 'SECRET_SALT' => 'secret salt' ],
    'two other salts are the same'          => array_replace( $salts, [ 'NONCE_KEY' => $salts['SECURE_AUTH_KEY'] ] ),
    'another salt is the default phrase'    => array_replace( $salts, [ 'NONCE_SALT' => 'put your unique phrase here' ] ),
    'another salt constant is not a string' => array_replace( $salts, [ 'NONCE_SALT' => [ 'not', 'a', 'string' ], 'LOGGED_IN_KEY' => 42 ] ),
] as $label => $constants ) {
    $result = probe( $constants, $requests, $now );
    expect_same( true, $result['usable'], 'The constants are usable: ' . $label );
    expect_same( $newKey, $result['key'], 'Derive the key from AUTH_KEY and AUTH_SALT: ' . $label );
    expect_same( $legacyKey, $result['legacy'], 'The legacy key is AUTH_KEY . AUTH_SALT: ' . $label );
    expect_same( $verdicts, $result['verdicts'], 'Verdicts: ' . $label );
}
// wp_salt() 以陣列鍵找重複：只是比較起來相等的數字字串（'1e3' 與 '1000'）不算重複。
$result = probe( array_replace( $salts, [ 'AUTH_KEY' => '1e3', 'SECURE_AUTH_KEY' => '1000' ] ), [], $now );
expect_same( [ true, hash_hmac( 'sha256', 'ys-cache-preload-v2', '1e3' . $salts['AUTH_SALT'] ) ], [ $result['usable'], $result['key'] ],
    'Numeric strings that only compare equal are not duplicates' );

// 常數不能用（WordPress 改用資料庫裡的鹽，drop-in 算不出來）：兩把金鑰都是空字串，一律 unknown。
$unusable = [
    'no salt constants'                         => [],
    'AUTH_KEY missing'                          => array_diff_key( $salts, [ 'AUTH_KEY' => true ] ),
    'AUTH_SALT missing'                         => array_diff_key( $salts, [ 'AUTH_SALT' => true ] ),
    'AUTH_KEY empty'                            => array_replace( $salts, [ 'AUTH_KEY' => '' ] ),
    'AUTH_SALT is 0'                            => array_replace( $salts, [ 'AUTH_SALT' => '0' ] ),
    'AUTH_KEY is the default phrase'            => array_replace( $salts, [ 'AUTH_KEY' => 'put your unique phrase here' ] ),
    'AUTH_SALT is the default phrase'           => array_replace( $salts, [ 'AUTH_SALT' => 'put your unique phrase here' ] ),
    'wp-config-sample.php left as it is'        => array_fill_keys( array_keys( $salts ), 'put your unique phrase here' ),
    'AUTH_KEY equals AUTH_SALT'                 => array_replace( $salts, [ 'AUTH_SALT' => $salts['AUTH_KEY'] ] ),
    'AUTH_KEY duplicated by a number'           => array_replace( $salts, [ 'AUTH_KEY' => '20261215', 'LOGGED_IN_KEY' => 20261215 ] ),
    'AUTH_KEY is not a string'                  => array_replace( $salts, [ 'AUTH_KEY' => 20261215 ] ),
];
// wp_salt() 比對的其他八個鹽值常數，每一個和 AUTH_KEY 或 AUTH_SALT 相同都算重複（SECRET_KEY、SECRET_SALT 是另外加上的常數）。
foreach ( [ 'SECURE_AUTH_KEY', 'SECURE_AUTH_SALT', 'LOGGED_IN_KEY', 'LOGGED_IN_SALT', 'NONCE_KEY', 'NONCE_SALT', 'SECRET_KEY', 'SECRET_SALT' ] as $other ) {
    foreach ( [ 'AUTH_KEY', 'AUTH_SALT' ] as $duplicated ) {
        $unusable[ $duplicated . ' duplicated by ' . $other ] = array_replace( $salts, [ $other => $salts[ $duplicated ] ] );
    }
}
foreach ( $unusable as $label => $constants ) {
    $result = probe( $constants, $requests, $now );
    expect_same( [ false, '', '' ], [ $result['usable'], $result['key'], $result['legacy'] ], 'The constants are not usable: ' . $label );
    expect_same( array_fill_keys( array_keys( $requests ), 'unknown' ), $result['verdicts'], 'Unknown when the constants are not usable: ' . $label );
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
