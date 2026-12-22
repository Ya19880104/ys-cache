<?php

namespace YangSheep\Cache\Admin;

use YangSheep\Cache\YSCacheEarly;

defined( 'ABSPATH' ) || exit;

/**
 * 後台提示：提前快取的讀取器載入失敗，每一頁都由 WordPress 產生。沒有這個提示，網站只會變慢，看不出快取沒有在送。
 *
 * drop-in 在網頁請求載入讀取器失敗時（檔案版本不一致、舊版 PHP 載入新語法）照常交給 WordPress，並在快取儲存區留下
 * early-reader-error.json（見 YSCacheEarly::dropinCode()）。只在後台讀這個檔案。
 */
final class YSCacheReaderNotice {
    private const FILE = 'early-reader-error.json';
    /** 多久以前的失敗算過去了（秒）。 */
    private const MAX_AGE = 86400;

    public static function register(): void {
        add_action( 'admin_notices', [ self::class, 'show' ] );
    }

    /** 只給管理員；設定頁以外附上設定頁的連結。 */
    public static function show(): void {
        try {
            $error = current_user_can( 'manage_options' ) ? self::error() : null;
            if ( $error === null ) {
                return;
            }
            $sentences = [ esc_html__( 'The early cache reader failed to load, so WordPress is generating every page.', 'ys-cache' ) ];
            if ( $error['class'] !== '' ) {
                $sentences[] = esc_html( sprintf(
                    /* translators: 1: PHP error class and message, 2: file name, 3: line number, 4: PHP version. */
                    __( 'Error: %1$s (%2$s line %3$d, PHP %4$s).', 'ys-cache' ),
                    $error['message'] !== '' ? $error['class'] . ': ' . $error['message'] : $error['class'],
                    $error['file'],
                    $error['line'],
                    $error['php']
                ) );
            }
            $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
            if ( ( $screen->id ?? '' ) !== 'toplevel_page_ys-cache' ) {
                $sentences[] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( admin_url( 'admin.php?page=ys-cache' ) ), esc_html__( 'Open YS CACHE settings', 'ys-cache' ) );
            }
            printf( '<div class="notice notice-error"><p>%s</p></div>', YSCacheAdmin::sentences( $sentences ) );
        } catch ( \Throwable $failure ) {
            // 提示本身的任何錯誤都不影響後台頁面。
            unset( $failure );
        }
    }

    /**
     * 目前這份 drop-in 在 24 小時內留下的失敗。drop-in 不是 YS CACHE 的時候讀取器根本不會載入，最先看這一點：那些網站的後台不計算快取
     * 儲存區（不建立儲存區、不寫選項）；是的話 maybeUpgrade() 已經在 init 算好了。
     *
     * 標記記下 drop-in 的編號（YSCacheEarly::dropinId()）時，編號要是目前這份的、時間不早於 drop-in 的修改時間：舊的 drop-in 失敗、同一個
     * 請求就改寫了 drop-in 時兩者常落在同一秒，只比整秒的時間分不出先後。沒有編號（內容讀不懂）時只比時間，與 drop-in 的修改時間同一秒算
     * 過去了（目前這份仍失敗時 60 秒內會再寫一次）。標記記下的 PHP 版本與這個請求的不同時也算過去了：主機升級 PHP 修好了失敗時 drop-in
     * 不會改寫；仍失敗的話，下一個網頁請求在標記滿 60 秒後以新的版本重寫。後台與前台用不同 PHP 版本的網站因此看不到提示。
     * 內容讀不懂時仍算失敗，只是沒有細節（class 是空字串）。
     *
     * @return array{class:string,message:string,file:string,line:int,php:string}|null
     */
    private static function error(): ?array {
        $early = YSCacheEarly::owned() ? YSCacheEarly::directory() : '';
        if ( $early === '' ) {
            return null;
        }
        $file = dirname( $early ) . '/' . self::FILE;
        clearstatcache( true, $file );
        if ( is_link( $file ) || ! is_file( $file ) ) {
            return null;
        }
        $record = json_decode( (string) @file_get_contents( $file, false, null, 0, 4096 ), true );
        $record = is_array( $record ) ? $record : [];
        $time = is_int( $record['t'] ?? null ) ? $record['t'] : (int) @filemtime( $file );
        $error = [ 'line' => is_int( $record['line'] ?? null ) ? $record['line'] : 0 ];
        foreach ( [ 'class', 'message', 'file', 'php', 'dropin' ] as $name ) {
            $value = $record[ $name ] ?? '';
            $error[ $name ] = is_string( $value ) && strlen( $value ) <= 1200 ? $value : '';
        }
        if ( $time <= time() - self::MAX_AGE || ( $error['php'] !== '' && $error['php'] !== PHP_VERSION ) ) {
            return null;
        }
        $dropin = WP_CONTENT_DIR . '/advanced-cache.php';
        $changed = (int) @filemtime( $dropin );
        if ( $error['dropin'] === '' ) {
            return $time > $changed ? $error : null;
        }
        $code = (string) @file_get_contents( $dropin, false, null, 0, 1048576 );
        return $time >= $changed && $error['dropin'] === YSCacheEarly::dropinId( $code ) ? $error : null;
    }
}
