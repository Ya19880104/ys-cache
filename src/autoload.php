<?php

defined( 'ABSPATH' ) || exit;

// 載入 YangSheep\Cache\ 的類別。ys-cache.php 使用；Redis 拒絕寫入、請求在 WordPress 載入外掛之前就要結束時，templates/early-cache.php
// 也用它載入清理用的類別。
spl_autoload_register( static function ( string $class ): void {
    $prefix = 'YangSheep\\Cache\\';
    if ( strpos( $class, $prefix ) !== 0 ) {
        return;
    }
    $file = __DIR__ . '/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
    if ( is_file( $file ) ) {
        require_once $file;
    }
} );
