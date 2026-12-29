<?php

namespace YangSheep\Cache;

use YangSheep\Cache\Database\YSCacheSettingsRepo;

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
    /** 拿掉的 DoS 觀察模式每小時的事件，見 removeObservation()。 */
    private const OBSERVATION_HOOK = 'ys_cache_guard_hourly';

    public static function register(): void {
        add_action( self::HOOK, [ self::class, 'run' ], 10, 0 );
        add_action( 'init', [ self::class, 'maintainSchedule' ], 20, 0 );
        // 事件比設定晚走時由它自己清掉：wp-cron.php 手上是這一輪開始時的清單，中途被刪掉的事件輪到時，WordPress 會再排一次。
        add_action( self::OBSERVATION_HOOK, static function (): void {
            wp_clear_scheduled_hook( self::OBSERVATION_HOOK );
        }, 10, 0 );
    }

    /** 依設定排程或取消；只讀排程清單與自動載入的選項，不碰儲存區。 */
    public static function maintainSchedule(): void {
        self::removeObservation();
        $settings = YSCache::settings();
        // 讀不到設定時手上是預設值（快取關著），照它做就取消了：這次不動。is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的
        // YSCacheSettingsRepo。
        if ( is_callable( [ YSCacheSettingsRepo::class, 'readable' ] ) && ! YSCacheSettingsRepo::readable() ) {
            return;
        }
        $wanted = YSCache::usesLocalHtml( $settings );
        // 平常已經是對的，到這裡就結束。要改清單之前先重新讀取、再看一次：手上的是請求開始時的，別的請求可能已經排好，也可能剛排了別的工作。
        if ( $wanted === (bool) wp_next_scheduled( self::HOOK ) || YSCacheCatchUp::reloadSchedule() === false || $wanted === (bool) wp_next_scheduled( self::HOOK ) ) {
            return;
        }
        if ( $wanted ) {
            wp_schedule_event( time() + 300, 'hourly', self::HOOK );
        } else {
            wp_clear_scheduled_hook( self::HOOK );
        }
    }

    /** 停用外掛：取消排程。觀察模式的紀錄這時也要刪，之後沒有人會清。 */
    public static function cancel(): void {
        self::removeObservation( true );
        // 讀不到清單就留著（見 YSCacheCatchUp::reloadSchedule()）：外掛停用之後，時間到了什麼都不會做。
        if ( YSCacheCatchUp::reloadSchedule() !== false ) {
            wp_clear_scheduled_hook( self::OBSERVATION_HOOK );
            wp_clear_scheduled_hook( self::HOOK );
        }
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
     * 以設定（ys_cache_guard，自動載入，所以沒開過的網站不多一次查詢）判斷開過沒有，最後才刪它：中途停下來時由下一次接著做。
     * 命令列可能看到另一個暫存目錄，留給網頁請求；停用外掛時（$leaving）沒有下一次，看得到多少就刪多少。只刪屬於這個程序的使用者的
     * 資料夾：共用的 /tmp 可能有別人建立的同名資料夾。
     */
    private static function removeObservation( bool $leaving = false ): void {
        if ( ! isset( wp_load_alloptions()['ys_cache_guard'] ) || ( ! $leaving && YSCacheStorage::commandLine() ) ) {
            return;
        }
        $store = YSCacheStorage::location();
        $folder = $store . '-guard';
        if ( $store !== '' && is_dir( $folder ) && ( ! function_exists( 'posix_geteuid' ) || fileowner( $folder ) === posix_geteuid() ) ) {
            self::removeTree( $folder );
        }
        // 讀不到排程清單：選項也留著，下一個請求再清一次。停用外掛時沒有下一次，排程由 cancel() 處理。
        if ( ! $leaving ) {
            if ( YSCacheCatchUp::reloadSchedule() === false ) {
                return;
            }
            wp_clear_scheduled_hook( self::OBSERVATION_HOOK );
        }
        foreach ( [ '_rev', '_state', '_secret', '_runtime', '_learned', '_stats', '' ] as $suffix ) {
            delete_option( 'ys_cache_guard' . $suffix );
        }
        // 選項已經不在資料表時 delete_option() 不碰物件快取：丟掉那裡的舊副本（同時有別的請求把整批選項寫回去時會留下），否則每個請求都會再清一次。
        // 沒有外部物件快取時沒有這一份，手上的不丟（YSCacheOptions）。
        if ( wp_using_ext_object_cache() ) {
            wp_cache_delete( 'alloptions', 'options' );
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
