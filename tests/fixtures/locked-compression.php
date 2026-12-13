<?php

namespace YangSheep\Cache;

/** 供 tests/early-reader-http.php 使用（auto_prepend_file）：主機以 php_admin_value 設定 zlib.output_compression 時，ini_set() 改不了，傳回 false。 */
function ini_set( string $name, $value ): string|false {
    return $name === 'zlib.output_compression' ? false : \ini_set( $name, $value );
}
