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
    /**
     * 開啟最外層緩衝時就在底下的緩衝，由外而內（php.ini 的 output_buffering、output_handler、zlib.output_compression，或 wp-config.php
     * 先開的）；null 表示沒有開啟過，或前段已經送出。
     */
    private static ?array $below = null;
    private static ?\Closure $writer = null;

    /**
     * 頁面超過可存大小時不再累積、直接往外送：外掛以 PHP 逐段送出的大檔案不會整個留在記憶體裡。一次寫入的內容（readfile() 整個檔案）
     * 仍會先完整收進緩衝，所以讀取器只為可能寫入的頁面開啟（YSCacheEarlyRequest::storablePage()）。
     */
    public static function open(): void {
        $layers = self::layers();
        if ( end( $layers ) === [ 'default output handler', 0 ] && ob_get_length() === 0 ) {
            // php.ini 的 output_buffering=On 與外掛自己的 ob_start() 看起來一模一樣。還沒有內容時換成一樣不限大小、但有名字的一層：
            // 外掛只關掉我們這一層時，認得出底下的還在（nothingElseOpen()），否則這種主機上的每一頁都不會快取。
            ob_end_clean();
            ob_start( [ self::class, 'pass' ] );
        }
        self::$below = self::layers();
        self::$open = ob_start( [ self::class, 'finish' ], YSCacheEarlyStore::MAX_HTML + 1 );
    }

    /**
     * 寫入端接手：頁面送出前，$writer 收到送給訪客的完整內容；不是一次送出的完整頁面時（超過可存大小、中途送出或被丟掉）收到 null。
     * 別的外掛關掉了所有緩衝、也沒有開新的（例如清掉多餘的空白）：在這裡重新開啟，一樣是最外層。
     *
     * @return bool false 表示看不到最後的版本（別的外掛關掉最外層的緩衝後又開了自己的、前段已經送出，或讀取器沒有執行）：不會呼叫 $writer。
     */
    public static function capture( \Closure $writer ): bool {
        if ( ! self::$open && self::nothingElseOpen() ) {
            self::open();
        }
        self::$writer = self::$open ? $writer : null;
        return self::$open;
    }

    /**
     * 現在開著的緩衝都是當初就在底下的那幾層（別的外掛可能連它們也關掉了）。看起來與外掛自己開的沒有分別的緩衝不算：沒有回呼也沒有大小
     * （output_buffering=On 就是這樣），或 PHP 8.4 以前的匿名函式（每個都叫 Closure::__invoke）。它可能是外掛關掉底下的緩衝後開的，
     * 最後的版本只有它看得到。
     */
    private static function nothingElseOpen(): bool {
        $layers = self::layers();
        return self::$below !== null && $layers === array_slice( self::$below, 0, count( $layers ) )
            && ! in_array( [ 'default output handler', 0 ], $layers, true ) && ! in_array( 'Closure::__invoke', array_column( $layers, 0 ), true );
    }

    /** 取代 output_buffering=On 那一層的緩衝的回呼（open()）：內容原樣通過。 */
    public static function pass( string $html ): string {
        return $html;
    }

    /**
     * PHP 正在壓縮這次的回應（zlib.output_compression 或 ob_gzhandler），而且關不掉：主機以 php_admin_value 鎖住了設定。平常送出
     * Content-Length 時 PHP 會自己關掉壓縮；鎖住時照樣壓縮，讀取器不能送出已經壓縮好的內容，也不能宣告長度。
     */
    public static function compressionLocked(): bool {
        return array_intersect( [ 'zlib output compression', 'ob_gzhandler' ], ob_list_handlers() ) !== [] && @ini_set( 'zlib.output_compression', '0' ) === false;
    }

    /** 開著的輸出緩衝，由外而內：每一層的回呼名稱與大小。 */
    private static function layers(): array {
        return array_map( static fn ( array $layer ): array => [ $layer['name'], $layer['chunk_size'] ], ob_get_status( true ) );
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
            self::$below = null;
        }
        $writer = self::$writer;
        self::$writer = null;
        if ( $writer !== null ) {
            $writer( $final && ! $clean ? $html : null );
        }
        return $html;
    }
}
