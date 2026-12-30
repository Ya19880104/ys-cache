<?php
/**
 * 載入 YSCacheDropin，原廠檔案的清單加上測試用的內容（外掛名稱 => 檔案內容，WP Rocket、FlyingPress、Cache Enabler 是填進路徑與設定之前的樣子）：
 * 付費外掛的檔案不放進原始碼庫，其他的也不必整份放。
 */
return static function ( array $templates ): void {
    $source = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/YSCacheDropin.php' ) );
    foreach ( $templates as $plugin => $template ) {
        $hash = "'" . substr( hash( 'sha256', $template ), 0, 16 ) . "'";
        // 只在 ORIGINALS 裡找：KNOWN 也有同名的一行。
        $source = preg_replace( "~(const ORIGINALS = \\[(?:(?!\n    \\];).)*?\n        '" . preg_quote( $plugin, '~' ) . "' +=> \\[ )~s", '$1' . $hash . ', ', $source, 1, $added );
        if ( $added === 0 ) {
            $source = str_replace( "const ORIGINALS = [\n", "const ORIGINALS = [\n        '" . $plugin . "' => [ " . $hash . " ],\n", $source, $added );
        }
        if ( $added !== 1 ) {
            throw new RuntimeException( 'YSCacheDropin::ORIGINALS was not found.' );
        }
    }
    eval( '?>' . $source );
};
