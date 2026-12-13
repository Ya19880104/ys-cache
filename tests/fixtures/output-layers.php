<?php

namespace YangSheep\Cache;

/**
 * ob_get_status( true )：fixture_old_layer_names 開啟時，匿名函式的緩衝使用 PHP 8.4 以前的名稱（一律是 Closure::__invoke；
 * 8.5 起是 {closure:檔案:行號}）。必須在 YSCacheEarlyOutput 第一次呼叫之前定義。
 */
function ob_get_status( bool $full = false ): array {
    $layers = \ob_get_status( $full );
    if ( $full && ! empty( $GLOBALS['fixture_old_layer_names'] ) ) {
        foreach ( $layers as &$layer ) {
            $layer['name'] = str_starts_with( $layer['name'], '{closure:' ) ? 'Closure::__invoke' : $layer['name'];
        }
    }
    return $layers;
}
