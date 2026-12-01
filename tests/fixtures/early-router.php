<?php
// 供 tests/early-reader-http.php 使用：以 PHP 內建伺服器模擬 advanced-cache.php 呼叫早期讀取器。
define( 'ABSPATH', (string) getenv( 'YS_TEST_ABSPATH' ) );
$_SERVER['HTTPS'] = 'on';
$read = require dirname( __DIR__, 2 ) . '/templates/early-cache.php';
$read( [
    'directory'     => (string) getenv( 'YS_TEST_DIRECTORY' ),
    'host'          => (string) getenv( 'YS_TEST_HOST' ),
    'policy_file'   => (string) getenv( 'YS_TEST_POLICY' ),
    'cache_query'   => array_values( array_filter( explode( ',', (string) getenv( 'YS_TEST_CACHE_QUERY' ) ) ) ),
    'never_store_paths' => array_values( array_filter( explode( ',', (string) getenv( 'YS_TEST_NEVER_STORE' ) ) ) ),
] );
// 讀取器交回 WordPress 時，WordPress 會看到的請求。
header( 'X-Test-Uri: ' . rawurlencode( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ) );
header( 'X-Test-Query: ' . rawurlencode( (string) ( $_SERVER['QUERY_STRING'] ?? '' ) ) );
header( 'X-Test-Get: ' . rawurlencode( (string) json_encode( $_GET ) ) );
header( 'X-Test-Request: ' . rawurlencode( (string) json_encode( $_REQUEST ) ) );
header( 'X-Test-Stripped: ' . rawurlencode( defined( 'YS_CACHE_STRIPPED_QUERY' ) ? YS_CACHE_STRIPPED_QUERY : '-' ) );
header( 'X-Test-Visitor-Uri: ' . rawurlencode( defined( 'YS_CACHE_REQUEST_URI' ) ? YS_CACHE_REQUEST_URI : '-' ) );
header( 'Content-Type: text/plain' );
echo 'WORDPRESS';
