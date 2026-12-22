<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 過期快取的定期清理（每小時），不靠預載。
 *
 * 提前快取的清理（YSCacheEarlyStore::prune()）原本只在整批預載裡跑，預載關閉的網站永遠不清；內嵌本機快取（YSCacheStorage）
 * 沒有主動清理，過期的檔案只會在同一個桶滿了才被擠掉。這個事件在本機 HTML 快取開著時排程，兩邊各用 2 秒的時間預算。
 * 整批預載裡原本的清理照舊保留。
 */
final class YSCachePrune {
    public const HOOK = 'ys_cache_prune';
    /** 每個儲存區的時間預算（秒）。 */
    private const BUDGET = 2.0;

    public static function register(): void {
        add_action( self::HOOK, [ self::class, 'run' ], 10, 0 );
        add_action( 'init', [ self::class, 'maintainSchedule' ], 20, 0 );
    }

    /** 依設定排程或取消；只讀排程清單（自動載入的選項），不碰儲存區。 */
    public static function maintainSchedule(): void {
        $next = wp_next_scheduled( self::HOOK );
        if ( YSCache::usesLocalHtml( YSCache::settings() ) ) {
            if ( ! $next ) {
                wp_schedule_event( time() + 300, 'hourly', self::HOOK );
            }
        } elseif ( $next ) {
            wp_clear_scheduled_hook( self::HOOK );
        }
    }

    /** 停用外掛：取消排程。 */
    public static function cancel(): void {
        wp_clear_scheduled_hook( self::HOOK );
    }

    /**
     * 排程的工作。儲存區用不了時（命令列是別的使用者或看到不同的暫存目錄；YSCacheStorage::directory() 回傳空字串）什麼都不做，
     * 留給網頁使用者的下一次執行，不會在這裡建立儲存區或寫出別人擁有的檔案。
     *
     * @return array{early:int,inline:int} 各刪除幾個檔案（測試與命令列用）。
     */
    public static function run(): array {
        $removed = [ 'early' => 0, 'inline' => 0 ];
        $settings = YSCache::settings();
        if ( ! YSCache::usesLocalHtml( $settings ) ) {
            return $removed;
        }
        $base = YSCacheStorage::directory();
        if ( $base === '' ) {
            return $removed;
        }
        self::removeObservation( $base . '-guard', $base );
        if ( YSCacheEarly::wanted( $settings ) ) {
            $early = YSCacheEarly::directory();
            if ( $early !== '' ) {
                $removed['early'] = YSCacheEarlyStore::prune( $early, self::BUDGET );
            }
        }
        $removed['inline'] = YSCacheStorage::prune( $base, max( 1, (int) ( $settings['ttl_seconds'] ?? 0 ) ), self::BUDGET );
        return $removed;
    }

    /**
     * 0.2.0-beta.8～beta.12 的 DoS 觀察模式已經拿掉：開過它的網站留下的紀錄資料夾（儲存區旁）、每小時的事件與選項，在這裡刪除一次。
     * 以設定（ys_cache_guard）判斷開過沒有，最後才刪它：中途停下來時由下一次接著做。資料夾要是真的、與儲存區屬於同一個使用者
     * （共用的 /tmp 可能有別人建立的同名資料夾）。
     */
    private static function removeObservation( string $folder, string $base ): void {
        if ( get_option( 'ys_cache_guard' ) === false ) {
            return;
        }
        if ( ! is_link( $folder ) && is_dir( $folder ) && fileowner( $folder ) === fileowner( $base ) ) {
            self::removeTree( $folder );
        }
        wp_clear_scheduled_hook( 'ys_cache_guard_hourly' );
        foreach ( [ '_rev', '_state', '_secret', '_runtime', '_learned', '_stats', '' ] as $suffix ) {
            delete_option( 'ys_cache_guard' . $suffix );
        }
    }

    /** 刪除資料夾與裡面的檔案；連結只刪連結本身。 */
    private static function removeTree( string $path ): void {
        if ( is_link( $path ) || ! is_dir( $path ) ) {
            @unlink( $path );
            return;
        }
        foreach ( array_diff( @scandir( $path ) ?: [], [ '.', '..' ] ) as $name ) {
            self::removeTree( $path . '/' . $name );
        }
        @rmdir( $path );
    }
}
