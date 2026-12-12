<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 最外層的輸出緩衝：讀取器把頁面請求交給 WordPress 時開啟（早於所有外掛），提前快取的寫入端在這裡拿到送給訪客的最後版本。
 *
 * 其他外掛也用輸出緩衝改寫整頁：Weglot 與 TranslatePress 的翻譯、Complianz 這類同意聲明外掛封鎖追蹤碼、修正 http 網址、隱藏路徑、合併資源。
 * 它們在載入外掛、init 或 template_redirect 就開啟，比寫入端在 template_include 開的緩衝更外層；只存裡面那一層的內容，命中快取的訪客
 * 拿到的就是沒有翻譯、沒有封鎖追蹤碼的頁面。WP Rocket 同樣在 advanced-cache.php 開啟最外層的緩衝。
 *
 * 由 drop-in 在 WordPress 載入前使用，不依賴 WordPress。沒有寫入端接手時（capture()）內容原樣通過。
 */
final class YSCacheEarlyOutput {
    private static bool $open = false;
    /** 最外層緩衝底下的緩衝層數（php.ini 的 output_buffering、zlib.output_compression）；null 表示沒有開啟過，或前段已經送出。 */
    private static ?int $level = null;
    private static ?\Closure $writer = null;

    /** 頁面超過可存大小時不再累積、直接往外送：外掛以 PHP 逐段送出的大檔案不會整個留在記憶體裡。 */
    public static function open(): void {
        self::$level = ob_get_level();
        self::$open = ob_start( [ self::class, 'finish' ], YSCacheEarlyStore::MAX_HTML + 1 );
    }

    /**
     * 寫入端接手：頁面送出前，$writer 收到送給訪客的完整內容；不是一次送出的完整頁面時（超過可存大小、中途送出或被丟掉）收到 null。
     * 別的外掛關掉了所有緩衝、也沒有開新的（例如清掉多餘的空白）：在這裡重新開啟，一樣是最外層。
     *
     * @return bool false 表示看不到最後的版本（別的外掛關掉最外層的緩衝後又開了自己的、前段已經送出，或讀取器沒有執行）：不會呼叫 $writer。
     */
    public static function capture( \Closure $writer ): bool {
        if ( ! self::$open && self::$level !== null && ob_get_level() <= self::$level ) {
            self::open();
        }
        self::$writer = self::$open ? $writer : null;
        return self::$open;
    }

    /** ob_start() 的回呼，內容一律原樣送出。 */
    public static function finish( string $html, int $phase ): string {
        $final = ( $phase & PHP_OUTPUT_HANDLER_FINAL ) !== 0;
        $clean = ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) !== 0;
        if ( ! $final && ( $clean || $html === '' ) ) {
            // ob_clean()：丟掉目前的內容，緩衝還在，之後的輸出照常收下。
            return $html;
        }
        self::$open = false;
        if ( ! $final ) {
            self::$level = null;
        }
        $writer = self::$writer;
        self::$writer = null;
        if ( $writer !== null ) {
            $writer( $final && ! $clean ? $html : null );
        }
        return $html;
    }
}
