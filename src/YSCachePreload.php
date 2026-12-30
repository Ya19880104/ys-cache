<?php

namespace YangSheep\Cache;

use YangSheep\Cache\Database\YSCacheSettingsRepo;

defined( 'ABSPATH' ) || exit;

// 簽章與驗證在不依賴 WordPress 的 YSCachePreloadToken。不經過外掛的自動載入、直接載入這個檔案時也要找得到它。
// 類別已經存在時不再載入：drop-in 可能已經從另一份外掛（同一台主機上的網站複本、搬家留下的舊資料夾）載入同名的類別，再宣告一次是
// 致命錯誤。
if ( ! class_exists( YSCachePreloadToken::class, false ) ) {
    require_once __DIR__ . '/YSCachePreloadToken.php';
}

/**
 * 早期快取預載：每分鐘的 WP-Cron 依序以桌機與手機身分渲染公開網址，訪客第一次造訪就能早期命中。
 *
 * - 佇列存在早期儲存區目錄（網站目錄外）的 preload.json（0600），讀改寫以 preload.lock 保護；
 *   執行期間另以 preload-run.lock（非阻塞）防止兩個 cron 同時預載。
 * - 預載請求不帶 cookie，以 HMAC 簽章的 X-YS-Cache-Preload 標頭證明身分（YSCachePreloadToken）；早期讀取器一律把這類請求交給 WordPress。
 * - 全站清除後排入全部網址，單頁清除後只排入該路徑（優先處理）；每小時補上快過期的頁面並清理過期項目。
 */
final class YSCachePreload {
    public const HOOK = 'ys_cache_preload';
    public const SCHEDULE = 'ys_cache_minute';
    public const HEADER = 'X-YS-Cache-Preload';
    /** 與 wp_is_mobile() 判斷一致：桌機 UA 不含行動裝置關鍵字，手機 UA 含 Mobile。 */
    public const DESKTOP_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36 YSCachePreload/1';
    public const PHONE_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Mobile/15E148 Safari/604.1 YSCachePreload/1';
    public const MAX_PENDING = 4000;
    public const MAX_PATHS = 2000;
    /** 下一次排程超過這麼久還沒執行，表示 WP-Cron 沒有被觸發。 */
    public const OVERDUE_SECONDS = 600;
    private const DEVICES = [ 'd', 'm' ];
    /** 列舉內容時每批查詢的篇數（全部文章都會列入，分批避免一次載入太多）。 */
    private const QUERY_BATCH = 200;
    /** 轉址與不存在的頁面：沒有內容可以快取，重試也不會改變，記錄原因而不算錯誤。 */
    private const SKIP_STATUSES = [ 301, 302, 303, 307, 308, 404, 410 ];
    private const MAX_NOTES = 200;
    private const MAX_LOCATION_LENGTH = 200;
    private const BUDGET_SECONDS = 40.0;
    private const TIMEOUT = 20;
    /**
     * 預載只看狀態碼與 Location，回應內容最多收 8 MB：sitemap 列出影片、壓縮檔等大檔案時，整個檔案收進記憶體會讓 WP-Cron
     * 記憶體用盡、每分鐘重來一次。超過的部分 Requests 照樣讀完再丟掉，伺服器端的寫入端照常產生完整的頁面。
     */
    private const MAX_RESPONSE_BYTES = 8388608;
    private const SLOW_SECONDS = 10.0;
    /**
     * 補件間隔與新鮮度門檻依快取壽命計算（timing()）：壽命 10 小時時為每小時補件、剩不到 90 分鐘就重新產生；
     * 壽命較短時一併縮短，項目到期前一定會被換新，也不會每分鐘重做全部頁面。
     */
    private const FRESH_SECONDS = 5400;
    private const REFRESH_SECONDS = 3600;
    private const MIN_REFRESH_SECONDS = 300;
    /** 兩個裝置都無法寫入（排除、不可快取、轉址）的路徑，這段時間內不再由整批預載排入（清除全站後除外，見 withFull()）。 */
    private const COOLDOWN_SECONDS = 21600;
    private const MAX_ATTEMPTS = 2;
    private const MAX_STATE_BYTES = 4194304;
    private const MAX_ERROR_LENGTH = 300;
    /** 上次預載錯誤的欄位：PixelYourSite 讓預載暫停（其他錯誤見 failure()）。 */
    private const PAUSED_PIXELYOURSITE = [ 'reason' => 'pixelyoursite' ];
    private const STATE = '/preload.json';
    private const LOCK = '/preload.lock';
    private const RUN_LOCK = '/preload-run.lock';
    /** 開始預載的迴路請求等待時持有的鎖（loopbackTurn()）：同一時間只讓一個請求等待，最多等 4 次。 */
    private const START_LOCK = '/preload-start.lock';
    private const MAX_START_WAITS = 4;
    /**
     * 學到的網址（seen()）：訪客的渲染寫入快取時附加一行到紀錄檔，預載執行時整理進佇列檔（absorbSeen()）。紀錄檔超過 256 KB 就
     * 不再附加；佇列檔裡最多留 1,000 個、30 天沒有再寫入就淘汰（WP Rocket 刪掉一個月沒人看的網址）。
     */
    private const SEEN_LOG = '/preload-seen.log';
    private const MAX_SEEN_LOG_BYTES = 262144;
    public const MAX_SEEN = 1000;
    private const SEEN_SECONDS = 2592000;
    /**
     * 依回應時間調速（WP Rocket 的負載保護）：平均回應時間（pace()）超過 5 分鐘沒有更新就重新量，與 WP Rocket 把平均存在 5 分鐘的
     * 暫存裡相同。記憶體用到 memory_limit 的 90% 就結束這一輪（同 Action Scheduler）。
     */
    private const PACE_SECONDS = 300;
    private const MAX_PACE = 120.0;
    private const MEMORY_SHARE = 0.9;
    /**
     * 接力（shouldRelay()）：WP-Cron 連續開始三次預載、每次相隔 150 秒以內，最近一次也在 150 秒內，就算 WP-Cron 跟得上，不接力；
     * 連續接力最多 120 輪（每輪至少隔一分鐘，約 2 小時），之後交回 WP-Cron。
     */
    private const CRON_HEALTHY_SECONDS = 150;
    private const CRON_HEALTHY_STARTS = 3;
    public const MAX_RELAYS = 120;
    /** 迴路請求開始的一輪與上一輪開始至少相隔幾秒（loopbackWait()）：同 WP-Cron 的排程，設定的「每分鐘頁數」才成立。 */
    public const RUN_SPACING = 60;
    /** 文章編輯畫面「不要快取這個頁面」存的 post meta（值是 '1'）；整批預載一次最多查 500 篇。 */
    public const NEVER_CACHE_META = '_ys_cache_never_cache';
    private const MAX_NEVER = 500;
    /**
     * 預載速度的預設值與可設定的範圍：每輪（每分鐘）最多替幾個網址送出請求、每個請求之間至少間隔幾秒。
     * 預設與 WP Rocket 相同（rocket_preload_cache_pending_jobs_cron_rows_count 45、rocket_preload_delay_between_requests 0.5 秒）。
     */
    public const DEFAULT_RUN_PAGES = 45;
    public const MAX_RUN_PAGES = 500;
    public const DEFAULT_DELAY = 0.5;
    public const MAX_DELAY = 10.0;
    /**
     * 預載對象的分組（設定存的是不預載的分組 preload_skip，新增的分組預設照常預載）。sitemap 是 sitemap 裡其他分組沒有涵蓋的網址
     * （YSCacheSitemaps）。
     */
    public const TARGETS = [ 'home', 'shop', 'blog', 'pages', 'posts', 'products', 'product_categories', 'ys_products', 'ys_categories',
        'categories', 'tags', 'other', 'sitemap' ];

    private static ?bool $preloadRequest = null;
    private static bool $sessionSkipped = false;
    /** 最近一次 paths() 遇到、但因為帶查詢字串而略過的本站網址。 */
    private static array $queryUrls = [];
    /** 這次請求排入、shutdown 才寫入的路徑（checkpoint() 先寫入的也留到 shutdown）。 */
    private static array $queued = [];
    private static bool $queuedAll = false;
    private static bool $persistScheduled = false;
    /** checkpoint() 上次寫入時已排入的 [路徑數, 是否整批預載]：之後沒有再排入時不必再寫一次。 */
    private static array $checkpointed = [ 0, false ];
    /** 勾了「不要快取這個頁面」的網址（neverCached()），每次執行只查一次；null 表示還沒查。 */
    private static ?array $neverCache = null;
    /** 這次執行由迴路請求開始（排入即開始、接力或補作業，見 YSCacheCatchUp），不是 WP-Cron 自己排到的。 */
    private static bool $loopback = false;
    /** mutate() 正持有 preload.lock：致命錯誤跳過它的 finally 時一直是 true（見 mutate()）。 */
    private static bool $locking = false;

    public static function register(): void {
        add_filter( 'cron_schedules', [ self::class, 'cronSchedules' ] );
        add_action( self::HOOK, [ self::class, 'run' ], 10, 0 );
        add_action( 'init', [ self::class, 'maintainSchedule' ], 20, 0 );
        add_action( 'ys_cache_purged_all', [ self::class, 'enqueueAll' ], 10, 0 );
        add_action( 'ys_cache_purged_page', [ self::class, 'purgedPage' ], 10, 1 );
        // 預載請求不能建立 PixelYourSite session（命中時也不會執行 PHP）；可插拔函式尚未載入時延到 plugins_loaded。
        add_action( 'plugins_loaded', [ self::class, 'skipTrackingSession' ], 0, 0 );
        self::skipTrackingSession();
    }

    public static function skipTrackingSession(): void {
        if ( ! self::$sessionSkipped && self::isPreloadRequest() ) {
            self::$sessionSkipped = true;
            add_filter( 'pys_skip_session', '__return_true', PHP_INT_MAX );
            // 預載從伺服器自己的 IP 連續渲染 YS CART 的 ?ys_ec_cat= 分類頁，會撞上 YS CART 每個 IP 每分鐘 30 次的篩選限流，
            // 只拿到「操作太頻繁」訊息。只對簽章驗證過的預載請求，以 YS CART 公開的篩選器略過限流。
            add_filter( 'ys_ec_rate_limit_enabled', '__return_false', PHP_INT_MAX );
        }
    }

    public static function cronSchedules( $schedules ): array {
        $schedules = is_array( $schedules ) ? $schedules : [];
        $schedules[ self::SCHEDULE ] ??= [ 'interval' => 60, 'display' => 'YS CACHE' ];
        return $schedules;
    }

    /** 依設定排程或取消（只在狀態需要改變時才檢查 drop-in）。 */
    public static function maintainSchedule(): void {
        $settings = YSCache::settings();
        // 讀不到設定時手上是預設值（快取關著），照它做就取消了：這次不動。is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的
        // YSCacheSettingsRepo。
        if ( is_callable( [ YSCacheSettingsRepo::class, 'readable' ] ) && ! YSCacheSettingsRepo::readable() ) {
            return;
        }
        $wanted = ! empty( $settings['preload'] ) && YSCacheEarly::wanted( $settings );
        // 平常已經是對的，到這裡就結束。要改清單之前先重新讀取、再看一次：手上的是請求開始時的，別的請求可能已經排好，也可能剛排了別的工作。
        if ( $wanted === (bool) wp_next_scheduled( self::HOOK ) || ( $wanted && ! YSCacheEarly::active( $settings ) )
            || YSCacheCatchUp::reloadSchedule() === false || $wanted === (bool) wp_next_scheduled( self::HOOK ) ) {
            return;
        }
        if ( $wanted ) {
            wp_schedule_event( time(), self::SCHEDULE, self::HOOK );
        } else {
            wp_clear_scheduled_hook( self::HOOK );
        }
    }

    public static function cancel(): void {
        self::$queued = [];
        self::$queuedAll = false;
        self::$checkpointed = [ 0, false ];
        // 讀不到清單就留著（見 YSCacheCatchUp::reloadSchedule()）：預載關著時，run() 自己會取消。
        if ( YSCacheCatchUp::reloadSchedule() !== false ) {
            wp_clear_scheduled_hook( self::HOOK );
        }
        YSCacheSitemaps::forget();
    }

    /** 排入全部公開網址（下一次 cron 才展開清單，只有過期的變體會真的渲染）。 */
    public static function enqueueAll(): void {
        self::$queuedAll = true;
        self::schedulePersist();
    }

    /** 排入指定的網站路徑（例如 /product/soap/），優先於整批預載處理。 */
    public static function enqueuePaths( array $paths ): void {
        foreach ( $paths as $path ) {
            $path = is_string( $path ) ? YSCacheEarlyStore::canonicalPath( $path ) : '';
            if ( $path !== '' && self::validPath( $path ) ) {
                self::$queued[ $path ] = true;
            }
        }
        if ( self::$queued ) {
            self::schedulePersist();
        }
    }

    public static function purgedPage( $path ): void {
        if ( is_string( $path ) ) {
            self::enqueuePaths( [ $path ] );
        }
    }

    /**
     * 失效通常在 YSCacheInvalidation 的 shutdown（PHP_INT_MAX）才送出，之後才加的同優先序 shutdown 不會執行，
     * 所以改用 PHP 的 shutdown 函式，在 WordPress 的 shutdown 全部跑完後才寫入一次（逐頁清除另以 checkpoint() 先寫入）。
     */
    private static function schedulePersist(): void {
        if ( ! self::$persistScheduled ) {
            self::$persistScheduled = true;
            register_shutdown_function( [ self::class, 'persist' ] );
        }
    }

    /**
     * 現在就把這次請求排入的路徑寫入佇列，但留著它們：之後再寫入時（下一次 checkpoint() 或 shutdown 的 persist()）連同它們依排入
     * 順序一起寫，因為 withQueued() 把每次寫入的路徑放在佇列最前面，分開寫會讓後來排入的排到前面。YSCache::invalidateStockOnChange()
     * 清除後呼叫：YSCacheInvalidation 接著在同一個 shutdown 查上一篇／下一篇，遇到攔不到的致命錯誤（記憶體用盡、執行時間上限）時，
     * 之後的 shutdown 函式都不會執行，已清除的頁面仍已排入預載。
     */
    public static function checkpoint(): void {
        $queued = [ count( self::$queued ), self::$queuedAll ];
        if ( $queued === [ 0, false ] || $queued === self::$checkpointed ) {
            return;
        }
        if ( self::write( array_map( 'strval', array_keys( self::$queued ) ), self::$queuedAll ) ) {
            self::$checkpointed = $queued;
        }
    }

    /** 把這次請求排入的路徑寫入佇列（shutdown 呼叫；測試可直接呼叫）。checkpoint() 寫入後沒有再排入時不再寫一次。 */
    public static function persist(): void {
        $paths = array_map( 'strval', array_keys( self::$queued ) );
        $full = self::$queuedAll;
        $written = [ count( $paths ), $full ] === self::$checkpointed;
        self::$queued = [];
        self::$queuedAll = false;
        self::$checkpointed = [ 0, false ];
        // 之後的 shutdown 函式若又排入路徑，會再登記一次。
        self::$persistScheduled = false;
        if ( $paths === [] && ! $full ) {
            return;
        }
        // 已登入的使用者清除了頁面：立刻開始一輪預載，不必等下一次 WP-Cron（YSCacheCatchUp::kick() 自己判斷要不要送）。
        if ( ( $written || self::write( $paths, $full ) ) && class_exists( YSCacheCatchUp::class ) ) {
            YSCacheCatchUp::kick();
        }
    }

    /** 寫入佇列，回傳是否寫入了。 */
    private static function write( array $paths, bool $full ): bool {
        // 先看設定：沒有預載、或這個網站用不了提前快取（設定關閉、多站台、WP_CACHE 關閉，或網站位址是 http 而且 drop-in 不是我們的）時
        // 不碰儲存區（命令列不會因此記下存取不到儲存區的提示）。網站位址是 http、網頁由代理提供 https 時，drop-in 是我們的就算
        // possible()（純 http 的請求也是），清掉的頁面照樣排入。語言網域存成 http:// 的請求（前台工具列「清除此頁」、語言網域
        // 觸發的 WP-Cron）裡 possible() 是 false，網站本身的提前快取卻照常運作，清掉的網站本身頁面照樣排入預載。
        $settings = YSCache::settings();
        if ( empty( $settings['preload'] ) || ( ! YSCacheEarly::possible( $settings ) && ! YSCacheEarly::activeOnSite( $settings ) ) ) {
            return false;
        }
        $directory = YSCacheEarly::directory();
        return self::directoryReady( $directory ) && self::writeQueue( $directory, $paths, $full );
    }

    /**
     * 佇列概況。pending 為待處理路徑數；full 表示已要求整批預載、下一次執行才展開；
     * skipped 為冷卻中（轉址、不存在或無法快取；清除全站後等著重新檢查的也算）的路徑數，notes 是其中最近的幾筆原因；
     * coverage 是上次整批預載的正常頁都處理完後實際檢查的覆蓋率（pending 為 0 不代表每個網址都已快取）；
     * query 是整批預載時因為帶查詢字串而略過的本站網址數量與例子；sitemap 是清單滿 2,000 個、sitemap 裡的其他頁面沒有全部排入時，
     * 實際排入（included）與可排入（available）的頁數（sitemapShare()）。last_error 是上次預載錯誤的英文說明，
     * last_failure 是同一個錯誤的欄位（failure()），設定頁以它組出翻譯後的說明（YSCacheAdmin::preloadError()）。
     * pace 是預載請求的平均回應時間（秒，pace()；還沒量過或已重新量時是 null）；seen 是學到的網址數（seen()）；
     * unstored 是冷卻中的路徑裡打開了（HTTP 200）卻存不進快取的頁數，只算留著原因的（trimmedNotes()）。
     *
     * @return array{pending:int,last_run:?int,last_rendered:int,last_error:string,last_failure:?array,full:bool,last_full:?int,total:int,skipped:int,notes:array,coverage:?array,query:?array,sitemap:?array,pace:?float,seen:int,unstored:int}
     */
    public static function status(): array {
        $state = self::readState( YSCacheEarly::directory() );
        foreach ( array_keys( self::$queued ) as $path ) {
            $state['pending'][ (string) $path ] ??= 0;
        }
        $state['full'] = $state['full'] || self::$queuedAll;
        return self::summary( $state );
    }

    public static function summary( array $state ): array {
        $notes = $state['notes'];
        uasort( $notes, static fn ( array $a, array $b ): int => $b['time'] <=> $a['time'] );
        return [
            'pending'       => count( $state['pending'] ),
            'last_run'      => $state['last_run'] > 0 ? $state['last_run'] : null,
            'last_rendered' => $state['last_rendered'],
            'last_error'    => $state['last_error'],
            'last_failure'  => $state['last_failure'] ?? null,
            'full'          => $state['full'],
            'last_full'     => $state['last_full'] > 0 ? $state['last_full'] : null,
            'total'         => $state['total'],
            'skipped'       => count( $state['cooldown'] ),
            'notes'         => array_slice( $notes, 0, 5, true ),
            'coverage'      => $state['coverage'],
            'query'         => $state['query'],
            'sitemap'       => $state['sitemap'],
            // 超過 5 分鐘沒有更新的平均，下一輪不會再用（process()），設定頁也不顯示「正在放慢」。
            'pace'          => $state['last_run'] > 0 && time() - $state['last_run'] <= self::PACE_SECONDS ? $state['pace'] : null,
            'seen'          => count( $state['seen'] ),
            'unstored'      => count( array_filter( $notes, static fn ( array $note ): bool => $note['status'] === 200 ) ),
        ];
    }

    /**
     * 預載排程是否有被觸發。快取命中不會執行 PHP，WP-Cron 也就不會啟動；網站停用 WP-Cron（DISABLE_WP_CRON）時
     * 必須由主機排程每分鐘呼叫 wp-cron.php。下一次執行時間已過去超過 10 分鐘就回報逾時秒數。
     *
     * @return array{next:?int,overdue:int,cron_disabled:bool}
     */
    public static function schedule( ?int $now = null ): array {
        $now ??= time();
        $next = wp_next_scheduled( self::HOOK );
        $next = is_int( $next ) && $next > 0 ? $next : null;
        return [
            'next'          => $next,
            'overdue'       => $next !== null && $now - $next > self::OVERDUE_SECONDS ? $now - $next : 0,
            'cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
        ];
    }

    /** 這次請求是否為帶有效簽章的預載（每個請求只判斷一次）。 */
    public static function isPreloadRequest(): bool {
        if ( self::$preloadRequest !== null ) {
            return self::$preloadRequest;
        }
        if ( ! isset( $_SERVER[ YSCacheEarlyRequest::PRELOAD_HEADER ] ) ) {
            return self::$preloadRequest = false;
        }
        if ( ! function_exists( 'wp_salt' ) ) {
            return false;
        }
        // 以訪客網址驗證（外掛可能已改寫 REQUEST_URI，簽章對應的是預載請求的網址）。
        return self::$preloadRequest = self::verify( YSCacheEarlyRequest::visitorServer( $_SERVER ), wp_salt( 'auth' ), time() );
    }

    /** 簽章：<unix>.<HMAC-SHA256("ys-cache-preload|<unix>|<標準路徑>")>（見 YSCachePreloadToken::sign()）。 */
    public static function sign( string $path, int $time, string $key ): string {
        return YSCachePreloadToken::sign( $path, $time, $key );
    }

    /** 驗證預載標頭：300 秒內、GET 或 HEAD、路徑是合格的預載項目，且簽章對應這次的請求網址（見 YSCachePreloadToken::verify()）。 */
    public static function verify( array $server, string $key, int $now ): bool {
        return YSCachePreloadToken::verify( $server, $key, $now );
    }

    /** 預載請求參數（不帶 cookie、不跟隨轉址、回應內容最多收 8 MB）。 */
    public static function requestArgs( string $device, string $token, string $locale ): array {
        $server = self::server( $device, $locale );
        return [
            'timeout'     => self::TIMEOUT,
            'redirection' => 0,
            'limit_response_size' => self::MAX_RESPONSE_BYTES,
            'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ),
            'cookies'     => [],
            'user-agent'  => $server['HTTP_USER_AGENT'],
            'headers'     => [
                'Accept'          => 'text/html,application/xhtml+xml',
                'Accept-Language' => $server['HTTP_ACCEPT_LANGUAGE'],
                'Sec-CH-UA-Mobile' => $server['HTTP_SEC_CH_UA_MOBILE'],
                self::HEADER      => $token,
            ],
        ];
    }

    /** 預載請求在伺服器端看到的標頭，用來計算與讀取器、寫入端相同的變體。 */
    public static function server( string $device, string $locale ): array {
        $phone = $device === 'm';
        return [
            'HTTP_USER_AGENT'       => $phone ? self::PHONE_AGENT : self::DESKTOP_AGENT,
            'HTTP_SEC_CH_UA_MOBILE' => $phone ? '?1' : '?0',
            'HTTP_ACCEPT_LANGUAGE'  => self::acceptLanguage( $locale ),
        ];
    }

    /**
     * 預載以頁面本身的語言送出 Accept-Language：多語網站（YS TranslatePress Addons 語言建議）會產生
     * 「不顯示語言建議」的基本版本，也就是瀏覽器語言與頁面相同的訪客會命中的那一份。
     */
    public static function pathLocale( string $path, array $config, string $fallback ): string {
        if ( empty( $config['languages'] ) ) {
            return $fallback;
        }
        $language = YSCacheEarlyRequest::pageLanguage( $path, $config );
        return $language !== '' ? $language : $fallback;
    }

    /** 由網站語系產生 Accept-Language，例如 zh_TW → zh-TW,zh;q=0.9。 */
    public static function acceptLanguage( string $locale ): string {
        if ( ! preg_match( '~\A([a-zA-Z]{2,3})(?:[_-]([a-zA-Z0-9]{2,8}))?(?:[_-]|\z)~', $locale, $parts ) ) {
            return 'en-US,en;q=0.9';
        }
        $primary = strtolower( $parts[1] );
        return isset( $parts[2] ) ? $primary . '-' . $parts[2] . ',' . $primary . ';q=0.9' : $primary;
    }

    /**
     * 命令列不能預載時，把下一次執行改成立即到期：wp-cron.php 在呼叫回呼之前已把這個週期事件排到一分鐘後，每分鐘的系統排程
     * 會一直先拿走到期的事件。立即到期之後，下一個網頁請求觸發的 WP-Cron 就能接手預載。
     */
    private static function dueNow(): void {
        $next = wp_next_scheduled( self::HOOK );
        if ( is_int( $next ) && $next > time() ) {
            wp_unschedule_event( $next, self::HOOK );
            wp_schedule_event( time(), self::SCHEDULE, self::HOOK );
        }
    }

    /** 下一次 run() 是迴路請求開始的（YSCacheCatchUp 的端點呼叫）：不算進 WP-Cron 的間隔（shouldRelay()）。 */
    public static function startedByLoopback(): void {
        self::$loopback = true;
    }

    /**
     * WP-Cron 回呼：處理佇列，最多約 40 秒。這一輪有開始處理佇列時回傳 true（佇列是空的也算）；沒有開始時回傳 false：不在 WP-Cron
     * 或命令列、預載或提前快取沒有運作、另一輪正在跑、迴路請求開始得太早、因 PixelYourSite 暫停。WP-Cron 不看回傳值，命令列據此回報。
     */
    public static function run(): bool {
        if ( ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
            return false;
        }
        $settings = YSCache::settings();
        // 讀不到設定：與 maintainSchedule() 相同，排程留著，下一分鐘再來。
        if ( is_callable( [ YSCacheSettingsRepo::class, 'readable' ] ) && ! YSCacheSettingsRepo::readable() ) {
            return false;
        }
        // 語言網域（TranslatePress Multiple Domains 存成 http://）觸發的 WP-Cron：home_url() 是語言網域、host() 是空字串，
        // 網站本身的提前快取卻照常運作。與 https 的語言網域相同，只處理佇列（請求一律送到網站本身的網域，drop-in 是我們的，
        // 網站本身以 HTTPS 服務），整批預載與覆蓋率留給網站本身網域的執行。
        $languageDomain = false;
        if ( empty( $settings['preload'] ) || ! YSCacheEarly::active( $settings ) ) {
            // 命令列不能預載：存取不到網頁的儲存區（以其他使用者執行，或看到不同的暫存目錄），或網站位址是 http、命令列沒有 HTTPS
            // （網頁由代理或篩選器提供 https）。drop-in 還在，留給網頁請求觸發的 WP-Cron；設定頁會提示原因
            // （YSCacheStorage::COMMAND_LINE_MISMATCH_OPTION）。
            if ( ! empty( $settings['preload'] ) && YSCacheStorage::commandLine() && YSCacheEarly::wanted( $settings ) && YSCacheEarly::owned() ) {
                if ( YSCacheEarly::host() === '' && YSCacheEarly::directory() !== '' ) {
                    YSCacheStorage::noteCommandLine( false, 'https' );
                }
                self::dueNow();
                return false;
            }
            $languageDomain = ! empty( $settings['preload'] ) && YSCacheEarly::activeOnSite( $settings );
            if ( ! $languageDomain ) {
                // 網站位址是 http、網頁由代理提供 https，主機排程卻以 http:// 呼叫 wp-cron.php（DISABLE_WP_CRON，或直接請求
                // wp-cron.php 而不帶 doing_wp_cron，與 WordPress 核心 _wp_cron() 與 wp-cron.php 的判斷相同）：這次請求看不出 HTTPS，
                // drop-in 卻是我們的（possible()），提前快取正為 https 的訪客運作。比照命令列，不在這裡預載（這次請求算不出 https 的
                // 預載清單，整批預載會記成 0 頁完成），也不取消排程，改成立即到期留給 https 的執行，並記下「沒有 HTTPS」的提示。
                // 純 http 的訪客請求觸發的 WP-Cron（spawn_cron() 帶 doing_wp_cron 的回呼，或 ALTERNATE_WP_CRON 在訪客請求裡直接
                // 執行，請求的不是 wp-cron.php）不記提示，照下面清掉排程：立即到期會讓之後每個純 http 請求都再觸發一次 WP-Cron
                // （wp-cron.php 跑完就刪掉鎖；ALTERNATE_WP_CRON 還會把每位訪客轉址）。下一個 https 請求由 maintainSchedule() 重新排入。
                $hostCron = str_contains( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), '/wp-cron.php' )
                    && ( ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) || empty( $_GET['doing_wp_cron'] ) );
                if ( $hostCron && ! empty( $settings['preload'] ) && YSCacheEarly::host() === '' && YSCacheEarly::possible( $settings ) ) {
                    YSCacheStorage::noteHttpCron();
                    self::dueNow();
                    return false;
                }
                // 停止每分鐘喚醒；早期快取恢復作用後由 maintainSchedule() 重新排程。
                wp_clear_scheduled_hook( self::HOOK );
                return false;
            }
        }
        // 命令列能以 HTTPS 預載了：刪掉先前「沒有 HTTPS」的提示。網頁觸發的 WP-Cron 能預載時，也刪掉 10 分鐘以上沒有再記下的
        // 提示：照提示改以 HTTPS 呼叫 wp-cron.php 之後就不會再記下；仍在失敗的命令列或以 http:// 呼叫 wp-cron.php 的主機排程，
        // 每 5 分鐘更新一次時間，提示就一直保留。
        if ( class_exists( YSCacheStorage::class ) && ! $languageDomain ) {
            YSCacheStorage::forgetCommandLine( 'https', YSCacheStorage::commandLine() ? 0 : 600 );
        }
        $directory = YSCacheEarly::directory();
        $host = $languageDomain ? YSCacheEarly::storeHost() : YSCacheEarly::host();
        // 手動在命令列執行的一輪（wp ys-cache preload、wp eval）。主機排程以 wp cron event run 執行時 WP-CLI 也定義 DOING_CRON，
        // 那是 WP-Cron：我們的主機排程多半每 15 分鐘這樣跑一次，正是需要接力的情況。
        $manual = defined( 'WP_CLI' ) && WP_CLI && ! wp_doing_cron();
        // WP-Cron 自己排到的執行記下時間（另一輪正在跑、拿不到鎖時也記）：接力據此判斷 WP-Cron 跟不跟得上。
        $loopback = self::$loopback;
        $byCron = ! $loopback && ! $manual;
        self::$loopback = false;
        if ( $byCron && self::directoryReady( $directory ) ) {
            self::noteCron( $directory, time() );
        }
        $runLock = self::directoryReady( $directory ) ? self::openLock( $directory . self::RUN_LOCK ) : null;
        if ( $runLock === null ) {
            return false;
        }
        $relay = false;
        // ALTERNATE_WP_CRON 讓 WP-Cron 在訪客的請求裡執行：在 /de/ 這類請求裡 TranslatePress 替 home_url() 加上語言前綴，WordPress
        // 就認不出 sitemap 與佇列裡的網址是哪一頁，購物車等私有頁與取消的預載對象會混進清單。執行期間請它不要加（它自己提供的篩選器），
        // 清單才與 wp-cron.php 裡算出的相同；換算各語言網址時 YSCacheIntegrations::urlForLanguage() 另外跳過整個檢查，不受影響。
        $plainHome = static fn (): bool => true;
        add_filter( 'trp_skip_add_language_to_home_url', $plainHome, 99 );
        try {
            if ( ! flock( $runLock, LOCK_EX | LOCK_NB ) ) {
                return false;
            }
            // 迴路請求開始的一輪（開始預載的端點、補作業）：上一輪開始還不到間隔就不跑。等待結束到拿到鎖之間別人先開始了一輪，
            // 或補作業在接力等待的期間執行時，維持設定的每分鐘頁數。
            if ( $loopback && self::loopbackWait( time() ) > 0 ) {
                return false;
            }
            $started = microtime( true );
            $limit = (int) ini_get( 'max_execution_time' );
            if ( $limit > 0 && $limit < 120 && function_exists( 'set_time_limit' ) ) {
                @set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            }
            if ( self::trackingRendersServerEvents() ) {
                // 寫入端不會共用這類頁面，每次渲染卻會替 PixelYourSite 送出一筆伺服器端瀏覽事件。
                // last_error 是英文說明，設定頁依 last_failure 改顯示翻譯後的說明（YSCacheAdmin::preloadError()）。
                $paused = 'Paused: PixelYourSite sends server events while rendering, so preloading would record fake visits. Pages are still cached from visitor renders.';
                $previous = self::readState( $directory );
                if ( $previous['last_error'] !== $paused || $previous['last_failure'] !== self::PAUSED_PIXELYOURSITE ) {
                    self::mutate( $directory, static function ( array $state ) use ( $paused ): array {
                        $state['last_error'] = $paused;
                        $state['last_failure'] = self::PAUSED_PIXELYOURSITE;
                        return $state;
                    } );
                }
                return false;
            }
            // 「不要快取這個頁面」的網址每次執行重新查一次（neverCached()）；訪客的渲染記下的網址併入佇列檔（seen()）。
            self::$neverCache = null;
            self::absorbSeen( $directory, time() );
            $rules = self::excludeRules( $settings );
            $snapshot = YSCacheEarlyStore::snapshot( $directory, '/' );
            $epoch = is_array( $snapshot ) ? (string) $snapshot['epoch'] : '';
            [ $refresh, $freshness ] = self::timing( YSCacheEarly::ttl( $settings, '/' ) );
            // WP-Cron 在語言網域執行時（TranslatePress Multiple Domains 改寫 site_url()，語言網域的請求觸發的 WP-Cron 就打到
            // 語言網域），home_url()、get_permalink() 都換成語言網域，算不出網站本身的預載清單：只處理佇列裡已有的路徑
            // （請求一律送到網站本身的網域），整批預載與覆蓋率留給網站本身網域的執行（後台請求、命令列）。
            $siteContext = self::siteContext( $host );
            if ( $siteContext && self::fullDue( self::readState( $directory ), time(), $epoch, $refresh ) ) {
                // 有取消的預載對象時，另外算出不取消任何對象的清單：多出來的就是取消的對象的網址（不預載）。
                $skipping = self::skipped( $settings ) !== [];
                $everything = $skipping ? self::paths( [] ) : [];
                $paths = self::paths();
                $query = self::$queryUrls;
                $excluded = $skipping ? array_values( array_diff( $everything, $paths ) ) : [];
                $sitemap = self::sitemapShare( $paths, $settings );
                // 學到的網址（訪客看過、清單裡沒有的分頁與頁面）接在清單後面；它們不記進 listed，取消的預載對象由 process() 依內容類型判斷。
                $full = array_merge( $paths, self::visited( self::readState( $directory )['seen'], $paths, $excluded, $host, $rules, time() ) );
                self::mutate( $directory, static function ( array $state ) use ( $paths, $full, $query, $epoch, $skipping, $excluded, $sitemap ): array {
                    $state = self::withFull( $state, $full, time(), $epoch, ! YSCache::geolocationRedirects() );
                    $state['query'] = [ 'count' => count( $query ), 'examples' => array_slice( $query, 0, 5 ) ];
                    $state['sitemap'] = $sitemap;
                    // 帶另外快取參數的項目（例如 YS CART 的 ?product=）：清除它們所在的路徑群組時一起重新排入。
                    $state['query_items'] = self::queryItems( $full );
                    // 有取消的預載對象時記下兩份清單：要預載的（listed）與取消的對象的（excluded）。單頁清除排入的網址與改設定前
                    // 留下的項目在 excluded 裡就不預載；兩份都沒有的（之後才發布的內容）依內容類型判斷（itemGroup()）。
                    $state['listed'] = $skipping ? self::listedItems( $paths ) : [];
                    $state['excluded'] = $skipping ? self::listedItems( $excluded ) : [];
                    return $state;
                } );
                YSCacheEarlyStore::prune( $directory, 2.0 );
            }
            $config = YSCacheEarly::config( $settings );
            // Polylang 開啟「偵測瀏覽器語言」時，首頁的語言依 Accept-Language 決定：以 Polylang 的預設語言送出，才會產生讀取器能送出的
            // 預設語言副本。WP-Cron 裡沒有目前語言，get_locale() 是網站語言（WPLANG），可能是另一種語言；在某個語言的前台請求裡執行時
            // （ALTERNATE_WP_CRON）則是那個語言。
            $default = function_exists( 'pll_default_language' ) ? pll_default_language( 'locale' ) : false;
            $locale = is_string( $default ) && $default !== '' ? $default : (string) get_locale();
            // 讀取器拒送安全政策不同的副本：政策改變後，這些副本要當成過期重新產生，覆蓋率也不算它們。
            $policy = YSCacheEarly::policyDigest();
            $variant = static fn ( string $path, string $device ): ?string => YSCacheEarlyRequest::variant(
                self::server( $device, self::pathLocale( $path, $config, $locale ) ) + [ 'REQUEST_URI' => $path ], $config );
            $fresh = static function ( string $item, string $device ) use ( $directory, $host, $variant, $policy ): bool {
                [ $path, $query ] = self::split( $item );
                $key = $variant( $path, $device );
                return $key !== null && self::fresh( YSCacheEarlyStore::read( $directory, $host, $path, $key, $query ), $policy, time() );
            };
            $fetch = static function ( string $path, string $device ) use ( $host, $config, $locale ): array {
                $started = microtime( true );
                $response = wp_remote_get( 'https://' . $host . $path, self::requestArgs( $device, self::sign( $path, time(), wp_salt( 'auth' ) ), self::pathLocale( $path, $config, $locale ) ) );
                $seconds = microtime( true ) - $started;
                if ( is_wp_error( $response ) ) {
                    return [ 'status' => 0, 'error' => $response->get_error_message(), 'seconds' => $seconds ];
                }
                $location = wp_remote_retrieve_header( $response, 'location' );
                return [ 'status' => (int) wp_remote_retrieve_response_code( $response ), 'error' => '', 'seconds' => $seconds,
                    'location' => is_string( $location ) ? $location : '' ];
            };
            [ $maxPages, $delay ] = self::speed( $settings );
            $skipped = array_flip( self::skipped( $settings ) );
            // 單頁清除排入的網址也要套用排除路徑、「不預載這些頁面」與文章的「不要快取這個頁面」：符合的直接移出佇列，不送請求
            // （永不快取的頁面送了也不會寫入，只會記成失敗）。上次整批預載清單（listed）裡的項目已套用規則與對象，只看之後才勾選
            // 「不要快取這個頁面」的文章（整批預載之後勾選、清除排入的）。勾選的文章每次執行查一次。
            $never = null;
            $exclude = static function ( string $item, bool $listed = false ) use ( $rules, $skipped, $host, &$never ): bool {
                if ( ! $listed && ( ( $rules !== '' && self::excluded( $rules, self::split( $item )[0] ) ) || ( $skipped !== [] && isset( $skipped[ self::itemGroup( $item, $host ) ] ) ) ) ) {
                    return true;
                }
                $never ??= array_flip( self::neverCached( $host ) );
                return isset( $never[ $item ] );
            };
            // 這一輪開始渲染的時間：迴路請求開始的下一輪至少隔 60 秒（loopbackWait()）。記不下來（磁碟滿了）就不接力，
            // 否則間隔與接力次數都失效，一輪接一輪不停。
            $recorded = self::mutate( $directory, static function ( array $state ): array {
                $state['run_at'] = time();
                return $state;
            } );
            $budget = self::BUDGET_SECONDS - ( microtime( true ) - $started );
            $summary = self::process( $directory, $fetch, $fresh, $budget, $maxPages, $delay, null, $exclude );
            // 整批預載跑完後檢查一次實際覆蓋率：每個候選路徑的桌機與手機版是否都有可送出的副本。等著重新檢查的路徑（withFull()）不必
            // 等：一直轉址的網址很多、又常清除全站時，佇列可能永遠清不空。全部查完後，略過的路徑比上次檢查時少（有頁面恢復了）再檢查一次。
            $state = self::readState( $directory );
            if ( $siteContext && $state['last_full'] > 0 && array_diff_key( $state['pending'], $state['cooldown'] ) === []
                && ( ( $state['coverage']['at'] ?? 0 ) < $state['last_full'] || ( $state['pending'] === [] && count( $state['cooldown'] ) < $state['coverage']['skipped'] ) ) ) {
                $listedNow = self::paths();
                $candidates = array_merge( $listedNow, self::visited( $state['seen'], $listedNow, $state['excluded'], $host, $rules, time() ) );
                $coverage = self::coverage( $candidates, static function ( string $item, string $device ) use ( $directory, $host, $variant, $policy ): bool {
                    [ $path, $query ] = self::split( $item );
                    $key = $variant( $path, $device );
                    return $key !== null && YSCacheEarlyStore::cached( $directory, $host, $path, $key, $policy, $query );
                }, $state['cooldown'], time() );
                self::mutate( $directory, static function ( array $state ) use ( $coverage ): array {
                    $state['coverage'] = $coverage;
                    return $state;
                } );
            }
            // 接力：還有工作而 WP-Cron 跟不上時，釋放鎖之後直接派送下一輪（先釋放，下一輪才拿得到鎖）。手動在命令列執行的一輪不接力；
            // wp cron event run 的一輪照常接力（送出的是網站自己的請求，與網頁裡的 WP-Cron 相同）。
            $state = self::readState( $directory );
            $relay = $recorded && ! $manual && class_exists( YSCacheCatchUp::class ) && self::shouldRelay( $state, $summary, time() );
            if ( $relay || ( $state['pending'] === [] && $state['relays'] > 0 ) ) {
                $counted = self::mutate( $directory, static function ( array $state ) use ( $relay ): array {
                    $state['relays'] = $relay ? min( self::MAX_RELAYS, $state['relays'] + 1 ) : 0;
                    return $state;
                } );
                $relay = $relay && $counted;
            }
        } finally {
            remove_filter( 'trp_skip_add_language_to_home_url', $plainHome, 99 );
            flock( $runLock, LOCK_UN );
            fclose( $runLock );
        }
        if ( $relay ) {
            YSCacheCatchUp::relay();
        }
        return true;
    }

    /**
     * 這一輪結束後要不要直接派送下一輪（接力，YSCacheCatchUp::relay()）。全部符合才接力：
     * - WP-Cron 跟不上：還沒有連續三次在 150 秒內開始預載，或最近一次已超過 150 秒（主機排程每 15 分鐘、停用 WP-Cron 又沒有主機
     *   排程、快取命中太多而沒有請求觸發 WP-Cron）。WP-Cron 每分鐘都有跑時照每分鐘一輪，不額外加重負載。只看兩次會誤判：手動執行
     *   wp cron event run 或訪客觸發的 WP-Cron 剛好落在主機排程旁邊時，佇列會停到下一次主機排程。
     * - 佇列裡還有工作，而且這一輪是正常用完時間或頁數（不是錯誤、兩個回應超過 10 秒或記憶體不足，那些情況交給下一次 WP-Cron）。
     * - 平均回應時間 10 秒以內：更慢的伺服器不再加上每分鐘一輪。
     * - 連續接力不到 120 輪（約 2 小時）；WP-Cron 開始的一輪或佇列清空時重新計算。
     * 頁面慢（平均超過 2 秒）也接力，每一輪的時間也不減：不接力的話，主機排程每 15 分鐘才做一輪，幾百頁的網站要一整天才補得完，
     * 期間訪客一直遇到沒有快取的頁面。
     *
     * @param array{stopped:string} $summary process() 的結果
     */
    public static function shouldRelay( array $state, array $summary, int $now ): bool {
        $cronKeepsUp = $state['cron_at'] > 0 && $now - $state['cron_at'] <= self::CRON_HEALTHY_SECONDS
            && $state['cron_starts'] >= self::CRON_HEALTHY_STARTS;
        return ! $cronKeepsUp && $state['pending'] !== [] && in_array( $summary['stopped'] ?? '', [ 'budget', 'limit' ], true )
            && ( $state['pace'] === null || $state['pace'] <= self::SLOW_SECONDS ) && $state['relays'] < self::MAX_RELAYS;
    }

    /** 上一輪留下的平均回應時間；超過 5 分鐘沒有更新就當成沒有，重新量。 */
    private static function recentPace( array $state ): ?float {
        return $state['last_run'] > 0 && time() - $state['last_run'] <= self::PACE_SECONDS ? $state['pace'] : null;
    }

    /**
     * 迴路請求（排入即開始、接力、補作業）開始一輪前要等幾秒：上一輪開始不到 loopbackSpacing() 秒時等到滿。設定的「每分鐘頁數」
     * 是每一輪的上限，原本靠 WP-Cron 每分鐘一輪維持；這一輪若很快就用完頁數，立刻開始下一輪會超過設定。等待發生在開始預載的端點
     * 自己的請求裡，不在 wp-cron.php（那裡多等會讓 WP-Cron 的 60 秒鎖過期）。
     */
    public static function loopbackWait( int $now ): int {
        $directory = YSCacheEarly::directory();
        if ( ! self::directoryReady( $directory ) ) {
            return 0;
        }
        $runAt = self::readState( $directory )['run_at'];
        return $runAt > 0 && $runAt <= $now ? max( 0, $runAt + self::loopbackSpacing() - $now ) : 0;
    }

    /** 迴路請求開始的一輪與上一輪開始至少相隔幾秒：預設 60 秒，篩選器 ys_cache_preload_start_wait 可以縮短成 0 到 60 秒（例如主機夠強）。 */
    public static function loopbackSpacing(): int {
        return max( 0, min( self::RUN_SPACING, (int) apply_filters( 'ys_cache_preload_start_wait', self::RUN_SPACING ) ) );
    }

    /**
     * 開始預載的端點（YSCacheCatchUp::handleStart()）能不能開始這一輪。同一時間只讓一個迴路請求等待，其他的立即結束（等待的那個
     * 會開始下一輪）；預載正在跑時不等，那一輪結束時自己決定要不要接力。上一輪開始不到 loopbackSpacing() 秒時等到滿（$sleep 真的等），
     * 醒來後重新判斷：期間別的一輪（WP-Cron、補作業、命令列）開始而且已經結束時，它派送的下一輪因為這裡在等而立即結束，所以由這裡
     * 從它開始的時間起再等，預載不會就此停下；它還在跑就交給它。最多等 MAX_START_WAITS 次，不讓一個 PHP 程序一直空等；每次醒來
     * （包括最後一次）都重新判斷，最後一次等完已經可以開始時照常開始。
     * 儲存區或鎖檔用不了時 run() 也跑不了，直接回傳 false。
     *
     * @param callable(int):void $sleep 等待幾秒。
     */
    public static function loopbackTurn( callable $sleep ): bool {
        $directory = YSCacheEarly::directory();
        $start = self::directoryReady( $directory ) ? self::openLock( $directory . self::START_LOCK ) : null;
        if ( $start === null ) {
            return false;
        }
        try {
            if ( ! flock( $start, LOCK_EX | LOCK_NB ) ) {
                return false;
            }
            for ( $waits = 0; ; $waits++ ) {
                if ( self::running( $directory ) ) {
                    return false;
                }
                $seconds = self::loopbackWait( time() );
                if ( $seconds <= 0 ) {
                    return true;
                }
                if ( $waits >= self::MAX_START_WAITS ) {
                    return false;
                }
                $sleep( $seconds );
            }
        } finally {
            flock( $start, LOCK_UN );
            fclose( $start );
        }
    }

    /** 有一輪預載正在跑（preload-run.lock 有人持有）。 */
    private static function running( string $directory ): bool {
        $lock = self::openLock( $directory . self::RUN_LOCK );
        if ( $lock === null ) {
            return false;
        }
        $free = flock( $lock, LOCK_EX | LOCK_NB );
        if ( $free ) {
            flock( $lock, LOCK_UN );
        }
        fclose( $lock );
        return ! $free;
    }

    /** 記下 WP-Cron 開始的這一輪：連續第幾次在 150 秒內開始（30 秒內重複的不算），並重新計算連續接力的輪數。 */
    private static function noteCron( string $directory, int $now ): void {
        $state = self::readState( $directory );
        if ( $state['cron_at'] > 0 && $now - $state['cron_at'] < 30 ) {
            return;
        }
        self::mutate( $directory, static function ( array $state ) use ( $now ): array {
            $inTime = $now - $state['cron_at'] <= self::CRON_HEALTHY_SECONDS;
            $state['cron_starts'] = $inTime ? min( self::CRON_HEALTHY_STARTS, $state['cron_starts'] + 1 ) : 1;
            $state['cron_at'] = $now;
            $state['relays'] = 0;
            return $state;
        } );
    }

    /** 這個程序的 home_url() 就是網站本身的網域（drop-in 服務的主機），不是多語外掛換成的語言網域。 */
    private static function siteContext( string $host ): bool {
        $parts = parse_url( home_url( '/' ) );
        $current = is_array( $parts ) && isset( $parts['host'] ) ? strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) : '';
        return $current === strtolower( $host );
    }

    /**
     * PixelYourSite 在渲染當下送出伺服器事件時，預載每次渲染都會變成一筆假的瀏覽，所以暫停預載（快取仍由一般訪客的渲染寫入，不受影響）。
     * 渲染時送出要同時符合兩個條件：兩個 Ajax 伺服器事件選項沒有同時開啟（同時開啟時改由瀏覽器另外送出），而且至少有一個已註冊、
     * 啟用中的像素開了伺服器 API（例如填了存取權杖的 Meta 轉換 API）。只用瀏覽器端像素的網站不送任何伺服器事件，照常預載。
     * Pro 版 GA 的伺服器 API（GA4 Measurement Protocol）只送訂單事件（購買、POAS、訂閱），不在渲染時送出，不算在內。
     * 像素在 init（優先序 9）註冊，WP-Cron 與命令列都在 init 之後執行。「Pixel IDs」總開關（enable_all_tracking_ids）關閉時，
     * PixelYourSite 在前台只註冊 GTM，後台（is_admin()）則註冊所有像素；ALTERNATE_WP_CRON 會在後台頁面的 GET 裡執行 WP-Cron，
     * 所以這裡自己套用總開關，與前台渲染看到的相同。選項不存在（getOption() 傳回 null）時不套用：沒有總開關的版本前台註冊所有像素。
     * 免費版只定義 PYS_FREE_VERSION、不定義 PYS_VERSION，與 Pro 版共用 PixelYourSite\PYS()，所以只看這個函式是否存在。
     * 讀不到像素清單時（沒有 getRegisteredPixels()，或傳回的不是清單）保守暫停。
     */
    public static function trackingRendersServerEvents(): bool {
        if ( ! function_exists( 'PixelYourSite\\PYS' ) ) {
            return false;
        }
        $plugin = \PixelYourSite\PYS();
        if ( ! is_object( $plugin ) || ! is_callable( [ $plugin, 'getOption' ] )
            || ( $plugin->getOption( 'server_event_use_ajax' ) && $plugin->getOption( 'server_static_event_use_ajax' ) ) ) {
            return false;
        }
        $pixels = is_callable( [ $plugin, 'getRegisteredPixels' ] ) ? $plugin->getRegisteredPixels() : null;
        if ( ! is_iterable( $pixels ) ) {
            return true;
        }
        $allIds = $plugin->getOption( 'enable_all_tracking_ids' );
        $gtmOnly = $allIds !== null && ! $allIds;
        foreach ( $pixels as $slug => $pixel ) {
            if ( $slug === 'ga' || ( $gtmOnly && $slug !== 'gtm' ) || ! is_object( $pixel ) ) {
                continue;
            }
            if ( ( ! is_callable( [ $pixel, 'enabled' ] ) || $pixel->enabled() )
                && is_callable( [ $pixel, 'isServerApiEnabled' ] ) && $pixel->isServerApiEnabled() ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 覆蓋率：候選路徑中桌機與手機版已有可送出副本的數量，以及冷卻中（轉址、不存在或無法快取）的路徑數。
     *
     * @param callable(string,string):bool $cached
     * @return array{at:int,paths:int,desktop:int,phone:int,skipped:int}
     */
    public static function coverage( array $paths, callable $cached, array $cooldown, int $now ): array {
        $counts = [ 0, 0 ];
        $skipped = 0;
        foreach ( $paths as $path ) {
            $path = (string) $path;
            foreach ( self::DEVICES as $index => $device ) {
                $counts[ $index ] += $cached( $path, $device ) ? 1 : 0;
            }
            $skipped += isset( $cooldown[ $path ] ) ? 1 : 0;
        }
        return [ 'at' => $now, 'paths' => count( $paths ), 'desktop' => $counts[0], 'phone' => $counts[1], 'skipped' => $skipped ];
    }

    /**
     * 最近一次整批預載打開了公開頁面，卻一頁也沒存進快取（例如別的外掛在每一頁印出只屬於單一訪客的內容）：整個網站等於沒有
     * 快取，設定頁與網站健康都要提醒。沒有任何頁面打得開時（每個網址都轉址，例如 WooCommerce 依訪客所在地加上 ?v=；或伺服器
     * 打不開自己的網頁：401、403、連不上）不算，訪客的頁面照樣存得進去。PixelYourSite 讓預載暫停時，覆蓋率是暫停前的舊結果，也不算。
     *
     * @param array $status status() 的結果
     */
    public static function nothingStored( array $status ): bool {
        $coverage = $status['coverage'] ?? null;
        return is_array( $coverage ) && $coverage['paths'] > 0 && $coverage['desktop'] === 0 && $coverage['phone'] === 0 && ( $status['unstored'] ?? 0 ) > 0
            && ( $status['last_failure'] ?? null ) !== self::PAUSED_PIXELYOURSITE;
    }

    /**
     * 這個項目（YSCacheEarlyStore::read()）還夠新，這一輪不必重新產生。門檻（timing()）依副本實際的壽命計算：ttl_paths 可以替路徑設
     * 較短的壽命，頁面裡的 nonce 也可能讓這一頁存得更短（YSCacheEarly::ttl()），用網站的壽命算的話這些頁面每一輪都會重做。
     * 安全政策（$policy）改變後讀取器拒送舊副本，所以也不算新鮮。
     */
    public static function fresh( ?array $entry, string $policy, int $now ): bool {
        return $entry !== null && $entry['policy'] === $policy && $entry['expires'] - $now >= self::timing( $entry['expires'] - $entry['created'] )[1];
    }

    /** 已要求整批預載、距離上次整批超過一小時，或儲存區整體換代（全站清除）時，重新排入全部網址。 */
    public static function fullDue( array $state, int $now, string $epoch, int $refresh = self::REFRESH_SECONDS ): bool {
        return $state['full'] || $now - $state['last_full'] >= $refresh || ( $epoch !== '' && $epoch !== $state['epoch'] );
    }

    /**
     * 依快取壽命計算 [補件間隔, 新鮮度門檻]（秒）。補件間隔為壽命的一半（5 分鐘到 1 小時），
     * 門檻為壽命的 3/4（至少比補件間隔多 1 分鐘、最多 90 分鐘），兩次補件之間項目不會過期。
     */
    public static function timing( int $ttl ): array {
        $ttl = max( 0, $ttl );
        $refresh = max( self::MIN_REFRESH_SECONDS, min( self::REFRESH_SECONDS, intdiv( $ttl, 2 ) ) );
        $fresh = min( self::FRESH_SECONDS, max( $refresh + 60, intdiv( $ttl * 3, 4 ) ) );
        // 門檻不能超過壽命本身，否則剛寫入的項目也不會被視為新鮮（壽命極短時每次補件都重新產生）。
        return [ $refresh, $ttl > 0 ? min( $fresh, max( 1, $ttl - 30 ) ) : $fresh ];
    }

    /**
     * 依序處理佇列（$fetch、$fresh 與 $sleep 可由測試替換）。
     *
     * 每個路徑處理桌機與手機：已有剩餘 30 分鐘以上的新鮮項目就跳過，否則送一次預載請求。
     * 兩個裝置都新鮮或都已嘗試兩次就移出佇列；有兩個回應超過 10 秒、連線失敗或伺服器忙碌時提早結束。
     * 轉址與不存在的頁面不算錯誤：直接放棄並記下原因（轉址記錄目標網址），管理頁據此列出。
     * 速度限制（設定「預載速度」）：這一輪最多替 $maxPages 個路徑送出請求（新鮮而不必請求的路徑不算），每個請求之間至少間隔
     * $delay 秒，與 WP Rocket 每分鐘 45 個網址、每個請求間隔 0.5 秒的預設相同；之後的路徑留到下一輪。
     *
     * @param callable(string,string):array{status:int,error:string,seconds:float,location?:string} $fetch
     * @param callable(string,string):bool                                                          $fresh
     * 預載對象（設定「預載這些頁面」）與排除規則：$exclude 不是 null 表示有取消的對象或排除規則（排除路徑、「不預載這些頁面」）。
     * 上次整批預載記下的 excluded 清單裡的項目直接移出，其他的交給 $exclude：listed 清單裡的（第二個參數是 true）整批清單已套用
     * 規則與對象，只看之後才勾選「不要快取這個頁面」的文章；兩份都沒有的（單頁清除排入的網址、之後才發布或改了網址的內容）依規則、
     * 內容類型與「不要快取這個頁面」判斷。
     *
     * 依回應時間調速（WP Rocket 的負載保護）：上一輪留下的平均回應時間（pace()，5 分鐘內的才算）換算成這一輪最多做幾頁
     * （pagesFor()），伺服器越慢越少；這一輪每個請求的時間再併入平均。時間不跟著減：WP Rocket 的請求同時送出好幾個，這裡一次只送
     * 一個，最多佔用一個 PHP 程序渲染，頁面越慢，同樣的時間本來就做得越少。記憶體用到 memory_limit 的 90% 時，送出下一個請求前
     * 結束這一輪（stopped 是 memory），佇列留到下一輪。
     *
     * @param callable(int):void|null                                                               $sleep   等待微秒數，預設 usleep()。
     * @param callable(string,bool):bool|null                                                       $exclude 項目是否要移出佇列（第二個參數：在 listed 清單裡）。
     * @param callable():bool|null                                                                  $memoryFull 記憶體是否快用完，預設 memoryFull()。
     * @return array{checked:int,requests:int,rendered:int,skipped:int,error:string,stopped:string}
     */
    public static function process( string $directory, callable $fetch, callable $fresh, float $budget, int $maxPages = PHP_INT_MAX, float $delay = 0.0,
        ?callable $sleep = null, ?callable $exclude = null, ?callable $memoryFull = null ): array {
        $started = microtime( true );
        $state = self::readState( $directory );
        $pace = self::recentPace( $state );
        $maxPages = self::pagesFor( $maxPages, $pace );
        $memoryFull ??= static fn (): bool => self::memoryFull();
        $summary = [ 'checked' => 0, 'requests' => 0, 'rendered' => 0, 'skipped' => 0, 'error' => '', 'stopped' => '' ];
        $failure = null;
        $results = [];
        $slow = 0;
        $pages = 0;
        $pause = max( 0, (int) round( $delay * 1000000 ) );
        $sleep ??= static function ( int $microseconds ): void {
            usleep( $microseconds );
        };
        $excluded = $exclude !== null ? array_flip( $state['excluded'] ) : [];
        $listed = $exclude !== null ? array_flip( $state['listed'] ) : [];
        foreach ( $state['pending'] as $path => $seq ) {
            if ( microtime( true ) - $started >= $budget ) {
                $summary['stopped'] = 'budget';
                break;
            }
            $path = (string) $path;
            $summary['checked']++;
            // 設定取消了這個網址所屬的預載對象：移出佇列，不送請求、也不算失敗。
            if ( $exclude !== null && ( isset( $excluded[ $path ] ) || $exclude( $path, isset( $listed[ $path ] ) ) ) ) {
                $results[] = [ $path, (int) $seq, [ 0, 0 ], true, false, false, null ];
                continue;
            }
            $attempts = $state['attempts'][ $path ] ?? [ 0, 0 ];
            $done = [ false, false ];
            $failed = false;
            $note = null;
            $stop = '';
            $requested = false;
            foreach ( self::DEVICES as $index => $device ) {
                if ( $fresh( $path, $device ) ) {
                    $done[ $index ] = true;
                    continue;
                }
                if ( $attempts[ $index ] >= self::MAX_ATTEMPTS ) {
                    continue;
                }
                if ( ! $requested && $pages >= $maxPages ) {
                    $stop = 'limit';
                    break;
                }
                if ( $pause > 0 && $summary['requests'] > 0 ) {
                    $sleep( $pause );
                }
                if ( microtime( true ) - $started >= $budget ) {
                    $stop = 'budget';
                    break;
                }
                if ( $memoryFull() ) {
                    $stop = 'memory';
                    break;
                }
                if ( $results ) {
                    // 送出請求前先存下進度，程序被中止時不會重做已完成的路徑。
                    self::applyResults( $directory, $results );
                    $results = [];
                }
                if ( ! $requested ) {
                    $requested = true;
                    $pages++;
                }
                $attempts[ $index ]++;
                $response = $fetch( $path, $device );
                $summary['requests']++;
                $pace = self::pace( $pace, (float) ( $response['seconds'] ?? 0 ) );
                $status = (int) ( $response['status'] ?? 0 );
                if ( (float) ( $response['seconds'] ?? 0 ) > self::SLOW_SECONDS && ++$slow >= 2 ) {
                    $stop = 'slow';
                }
                if ( $status === 200 && $fresh( $path, $device ) ) {
                    $done[ $index ] = true;
                    $summary['rendered']++;
                } elseif ( in_array( $status, self::SKIP_STATUSES, true ) ) {
                    // 轉址與不存在的頁面沒有內容可以快取，重試也不會改變：不算錯誤，記下原因。
                    $attempts[ $index ] = self::MAX_ATTEMPTS;
                    $summary['skipped']++;
                    $note = self::note( $status, (string) ( $response['location'] ?? '' ) );
                } else {
                    $failed = true;
                    $summary['error'] = self::describe( $path, $device, $status, (string) ( $response['error'] ?? '' ) );
                    $failure = self::failure( $path, $device, $status, (string) ( $response['error'] ?? '' ) );
                    $note = self::note( $status, '' );
                    if ( $status === 0 || in_array( $status, [ 401, 403, 429, 502, 503, 504 ], true ) ) {
                        $stop = $stop !== '' ? $stop : 'error';
                    }
                }
                if ( $stop !== '' ) {
                    break;
                }
            }
            $finished = ( $done[0] || $attempts[0] >= self::MAX_ATTEMPTS ) && ( $done[1] || $attempts[1] >= self::MAX_ATTEMPTS );
            $results[] = [ $path, (int) $seq, $attempts, $finished, $finished && ! $done[0] && ! $done[1], $failed, $note ];
            if ( $stop !== '' ) {
                $summary['stopped'] = $stop;
                break;
            }
        }
        self::applyResults( $directory, $results, $summary['checked'] > 0 ? $summary : null, $failure, $pace );
        return $summary;
    }

    /**
     * $failure 是這一輪最後一個錯誤的欄位（failure()），與 $summary['error'] 一起記下；$pace 是這一輪結束時的平均回應時間
     * （過期而這一輪沒有請求時是 null，清掉舊的平均，last_run 更新後它才不會又算成 5 分鐘內的）。兩者只在有 $summary 時使用。
     */
    private static function applyResults( string $directory, array $results, ?array $summary = null, ?array $failure = null, ?float $pace = null ): void {
        if ( $results === [] && $summary === null ) {
            return;
        }
        self::mutate( $directory, static function ( array $state ) use ( $results, $summary, $failure, $pace ): array {
            $now = time();
            foreach ( $results as [ $path, $seq, $attempts, $finished, $gaveUp, $failed, $note ] ) {
                $state = self::withResult( $state, $path, $seq, $attempts, $finished, $gaveUp, $failed, $now, $note );
            }
            if ( $summary !== null ) {
                $state['pace'] = $pace;
                $state['last_run'] = $now;
                $state['last_rendered'] = $summary['rendered'];
                $state['last_error'] = self::message( $summary['error'] );
                $state['last_failure'] = $state['last_error'] !== '' ? $failure : null;
            }
            return $state;
        } );
    }

    /** 上次預載錯誤的英文說明（記在 last_error；設定頁改以 failure() 的欄位顯示翻譯後的說明）。 */
    private static function describe( string $path, string $device, int $status, string $error ): string {
        $reason = $status === 0 ? ( $error !== '' ? $error : 'request failed' ) : 'HTTP ' . $status . ( $status === 200 ? ', not cached' : '' );
        return self::message( $path . ' (' . ( $device === 'm' ? 'phone' : 'desktop' ) . '): ' . $reason );
    }

    /**
     * 上次預載錯誤的欄位，設定頁據此組出翻譯後的說明（YSCacheAdmin::preloadError()）：網址路徑（顯示時解碼）、裝置（d 是桌機、
     * m 是手機）與 HTTP 狀態；連線失敗（狀態 0）時另記 WordPress 回報的原因。
     *
     * @return array{reason:string,path:string,device:string,status:int,error:string}
     */
    private static function failure( string $path, string $device, int $status, string $error ): array {
        return [
            'reason' => 'request',
            'path'   => self::cut( $path, YSCachePreloadToken::MAX_PATH_LENGTH ),
            'device' => $device === 'm' ? 'm' : 'd',
            'status' => max( 0, min( 999, $status ) ),
            'error'  => $status === 0 ? self::message( $error ) : '',
        ];
    }

    /** 佇列檔裡的上次預載錯誤欄位：只接受 failure() 的格式或 PixelYourSite 暫停，其他（損壞、舊版）當成沒有，設定頁改顯示 last_error。 */
    private static function failureValue( $value ): ?array {
        if ( $value === self::PAUSED_PIXELYOURSITE ) {
            return $value;
        }
        if ( ! is_array( $value ) || ( $value['reason'] ?? null ) !== 'request' || ! is_string( $value['path'] ?? null ) || ! str_starts_with( $value['path'], '/' )
            || ! in_array( $value['device'] ?? null, self::DEVICES, true ) || ! is_int( $value['status'] ?? null ) || ! is_string( $value['error'] ?? null ) ) {
            return null;
        }
        return self::failure( $value['path'], $value['device'], $value['status'], $value['error'] );
    }

    /**
     * 冷卻原因：HTTP 狀態（0 表示連線失敗），轉址另記目標網址。管理頁以這些欄位組出翻譯後的說明。
     *
     * @return array{status:int,location:string,time:int}
     */
    private static function note( int $status, string $location ): array {
        $location = $status >= 300 && $status < 400 ? self::message( $location ) : '';
        return [
            'status'   => max( 0, min( 999, $status ) ),
            'location' => self::cut( $location, self::MAX_LOCATION_LENGTH ),
            'time'     => 0,
        ];
    }

    private static function message( string $message ): string {
        return self::cut( trim( (string) preg_replace( '~[\x00-\x1f\x7f]+~', ' ', $message ) ), self::MAX_ERROR_LENGTH );
    }

    /**
     * 截到最多 $limit 位元組，不切在 UTF-8 字元中間：錯誤原因可能是翻譯過的中文，殘缺的位元組會讓 preload.json 整份寫不回去
     * （writeState() 另以 JSON_INVALID_UTF8_SUBSTITUTE 保險）。
     */
    private static function cut( string $text, int $limit ): string {
        if ( strlen( $text ) <= $limit ) {
            return $text;
        }
        $text = substr( $text, 0, $limit );
        for ( $drop = 0; $drop < 3 && preg_match( '//u', $text ) !== 1; $drop++ ) {
            $text = substr( $text, 0, -1 );
        }
        return $text;
    }

    /** 預載速度：[每輪最多替幾個網址送出請求, 每個請求之間間隔幾秒]（設定「預載速度」，超出範圍時取最接近的值）。 */
    public static function speed( array $settings ): array {
        $pages = is_numeric( $settings['preload_pages'] ?? null ) ? (int) $settings['preload_pages'] : self::DEFAULT_RUN_PAGES;
        $delay = is_numeric( $settings['preload_delay'] ?? null ) ? (float) $settings['preload_delay'] : self::DEFAULT_DELAY;
        return [ max( 1, min( self::MAX_RUN_PAGES, $pages ) ), round( max( 0.0, min( self::MAX_DELAY, $delay ) ), 1 ) ];
    }

    /**
     * 依平均回應時間換算的比例：WP Rocket 每批的網址數 round(-5 × 平均秒數 + 55)，限制在 5 到 45，除以預設的 45。
     * 平均 2 秒以下是 1（照設定），5 秒約 2/3，10 秒以上 1/9。
     */
    private static function paceShare( float $pace ): float {
        return max( 5, min( 45, (int) round( -5 * $pace + 55 ) ) ) / 45;
    }

    /** 這一輪最多替幾個網址送出請求：設定的頁數乘上 paceShare()，最少 5 頁（設定少於 5 頁時照設定）。沒有平均或沒有限制時不變。 */
    public static function pagesFor( int $maxPages, ?float $pace ): int {
        if ( $pace === null || $maxPages === PHP_INT_MAX ) {
            return $maxPages;
        }
        return min( $maxPages, max( 5, (int) round( $maxPages * self::paceShare( $pace ) ) ) );
    }

    /** 併入一個請求的秒數後的平均回應時間：指數移動平均 0.7 × 舊平均 + 0.3 × 這次（同 WP Rocket），沒有舊平均時就是這次。 */
    public static function pace( ?float $average, float $seconds ): float {
        $seconds = max( 0.001, min( self::MAX_PACE, $seconds ) );
        return round( $average === null ? $seconds : 0.7 * $average + 0.3 * $seconds, 3 );
    }

    /** memory_limit 換成位元組（256M、1G、512K 或純數字）；-1、空字串與看不懂的值傳回 -1（不限制）。 */
    public static function memoryBytes( string $limit ): int {
        if ( ! preg_match( '~\A\s*([0-9]{1,12})\s*([kmg]?)\s*\z~i', $limit, $match ) ) {
            return -1;
        }
        $bytes = (int) $match[1] * [ '' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824 ][ strtolower( $match[2] ) ];
        return $bytes > 0 ? $bytes : -1;
    }

    /** 這個程序的記憶體已用到 memory_limit 的 90%（同 Action Scheduler 的檢查）。 */
    private static function memoryFull(): bool {
        $limit = self::memoryBytes( (string) ini_get( 'memory_limit' ) );
        return $limit > 0 && memory_get_usage( true ) >= $limit * self::MEMORY_SHARE;
    }

    /**
     * 訪客的渲染寫入早期快取之後記下網址（YSCache::storeEarly()）。與 WP Rocket 把訪客產生快取的網址加進預載清單相同，清單裡沒有的
     * 分頁、篩選結果與外掛的頁面也會在整批預載時補上。快取命中不執行 PHP，所以只在寫入時記，命中沒有成本。
     * 只附加一行（時間、Tab、路徑）到早期儲存區目錄的紀錄檔，不讀佇列檔；預載每次執行都會清空它（absorbSeen()），超過 256 KB
     * （預載停擺時）就不再附加。預載自己的請求、預載關閉時不記。$query 是另外快取的參數（YS CART 的 product= 等）。
     */
    public static function seen( string $path, string $query = '' ): void {
        $item = $path . ( $query === '' ? '' : '?' . $query );
        if ( ! self::validPath( $item ) || empty( YSCache::settings()['preload'] ) || self::isPreloadRequest() ) {
            return;
        }
        $directory = YSCacheEarly::directory();
        if ( ! self::directoryReady( $directory ) ) {
            return;
        }
        $file = $directory . self::SEEN_LOG;
        clearstatcache( true, $file );
        if ( is_link( $file ) || ( is_file( $file ) && (int) filesize( $file ) >= self::MAX_SEEN_LOG_BYTES ) ) {
            return;
        }
        $created = ! file_exists( $file );
        $handle = @fopen( $file, 'ab' );
        if ( $handle === false ) {
            return;
        }
        if ( $created ) {
            @chmod( $file, 0600 );
        }
        if ( flock( $handle, LOCK_EX ) ) {
            @fwrite( $handle, time() . "\t" . $item . "\n" );
            @fflush( $handle );
            flock( $handle, LOCK_UN );
        }
        fclose( $handle );
    }

    /**
     * 把紀錄檔裡的網址併入佇列檔的 seen（同一網址取最近一次），最新的排前面；30 天沒有再寫入的、格式不對的、時間在未來的丟掉，
     * 最多留 1,000 個。之後清空紀錄檔而不刪除，擁有者不變：命令列以其他使用者執行時，網頁照樣能附加。
     */
    public static function absorbSeen( string $directory, int $now ): void {
        if ( ! self::directoryReady( $directory ) ) {
            return;
        }
        $file = $directory . self::SEEN_LOG;
        clearstatcache( true, $file );
        if ( is_link( $file ) || ! is_file( $file ) || (int) filesize( $file ) === 0 ) {
            return;
        }
        $handle = @fopen( $file, 'r+b' );
        if ( $handle === false ) {
            return;
        }
        $lines = '';
        try {
            if ( ! flock( $handle, LOCK_EX ) ) {
                return;
            }
            $lines = (string) stream_get_contents( $handle, self::MAX_SEEN_LOG_BYTES + 65536 );
            ftruncate( $handle, 0 );
            flock( $handle, LOCK_UN );
        } finally {
            fclose( $handle );
        }
        $found = [];
        foreach ( explode( "\n", $lines ) as $line ) {
            $parts = explode( "\t", $line, 2 );
            if ( count( $parts ) !== 2 || ! ctype_digit( $parts[0] ) || strlen( $parts[0] ) > 11 ) {
                continue;
            }
            $time = (int) $parts[0];
            if ( $time > $now - self::SEEN_SECONDS && $time <= $now + 60 && self::validPath( $parts[1] ) ) {
                $found[ $parts[1] ] = max( $time, $found[ $parts[1] ] ?? 0 );
            }
        }
        self::mutate( $directory, static function ( array $state ) use ( $found, $now ): array {
            foreach ( $found as $item => $time ) {
                $state['seen'][ (string) $item ] = max( $time, $state['seen'][ (string) $item ] ?? 0 );
            }
            $state['seen'] = array_filter( $state['seen'], static fn ( int $time ): bool => $time > $now - self::SEEN_SECONDS );
            arsort( $state['seen'] );
            $state['seen'] = array_slice( $state['seen'], 0, self::MAX_SEEN, true );
            return $state;
        } );
    }

    /**
     * 整批預載接在清單後面的學到的網址：最近寫入的優先；已在清單裡的、取消的預載對象的（$excluded）、符合排除規則的、
     * 勾了「不要快取這個頁面」的、30 天沒有再寫入的不列入。
     *
     * @param array<string,int> $seen
     * @return string[]
     */
    private static function visited( array $seen, array $paths, array $excluded, string $host, string $rules, int $now ): array {
        $items = array_keys( array_filter( $seen, static fn ( int $time ): bool => $time > $now - self::SEEN_SECONDS ) );
        if ( $items === [] ) {
            return [];
        }
        $known = array_flip( array_merge( $paths, $excluded, self::neverCached( $host ) ) );
        return array_values( array_filter( self::sitePaths( array_map( 'strval', $items ), $host, $rules, self::MAX_SEEN ),
            static fn ( string $item ): bool => ! isset( $known[ $item ] ) ) );
    }

    /**
     * 勾了「不要快取這個頁面」（post meta NEVER_CACHE_META 是 '1'）的已發布內容的網址，換成預載路徑。寫入端不會存這些頁面，
     * 預載了也只會記成失敗。一次查詢最多 500 篇，所有語言（Polylang 的 lang）；同一次執行只查一次（run() 開始時重設）。
     *
     * @return string[]
     */
    private static function neverCached( string $host ): array {
        if ( self::$neverCache !== null ) {
            return self::$neverCache;
        }
        if ( ! function_exists( 'get_posts' ) ) {
            return self::$neverCache = [];
        }
        // 與文章編輯畫面的方塊相同的內容類型（YSCachePostAdmin）：'any' 會漏掉 exclude_from_search 的公開類型。
        $types = array_values( array_filter( (array) get_post_types( [ 'public' => true ], 'names' ), static fn ( $type ): bool => is_string( $type )
            && $type !== 'attachment' && ( ! function_exists( 'is_post_type_viewable' ) || is_post_type_viewable( $type ) ) ) );
        if ( $types === [] ) {
            return self::$neverCache = [];
        }
        $posts = get_posts( [
            'post_type'              => $types,
            'post_status'            => 'publish',
            'meta_key'               => self::NEVER_CACHE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value'             => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'fields'                 => 'ids',
            'numberposts'            => self::MAX_NEVER,
            'orderby'                => 'ID',
            'order'                  => 'ASC',
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            'lang'                   => '',
        ] );
        $urls = [];
        foreach ( is_array( $posts ) ? $posts : [] as $post ) {
            $link = get_permalink( is_object( $post ) ? (int) ( $post->ID ?? 0 ) : (int) $post );
            if ( is_string( $link ) ) {
                $urls[] = $link;
            }
        }
        $paths = self::sitePaths( $urls, $host, '', self::MAX_NEVER );
        // TranslatePress 的各語言網址是同一篇文章，寫入端一樣不存：一起排除（清單由 withTranslations() 加入翻譯，「預設語言也使用
        // 子目錄」時只剩翻譯網址）。Polylang 的翻譯是另一篇文章，有自己的勾選，translatedUrls() 不處理。
        return self::$neverCache = $paths === [] ? [] : array_values( array_unique( array_merge( $paths, self::withTranslations( $paths, $host, '' ) ) ) );
    }

    /**
     * 不在上次整批預載清單裡的項目（之後才發布或改了網址的內容、清單滿了沒列入的網址）屬於哪個預載對象。內容以 url_to_postid()
     * 判斷；分類彙整依分類法的改寫前綴（/tag/、/product-category/）判斷；YS CART 的友善網址依商店頁底下的路徑判斷。
     * 判斷不出來（外掛的網址）時回傳空字串，照常預載。
     */
    public static function itemGroup( string $item, string $host ): string {
        [ $path, $query ] = self::split( $item );
        if ( $query !== '' ) {
            return str_starts_with( $query, 'product=' ) ? 'ys_products' : ( str_starts_with( $query, 'ys_ec_cat=' ) ? 'ys_categories' : '' );
        }
        $group = self::pathGroup( $path, $host );
        // 多語外掛的翻譯網址（TranslatePress 的 /de/…、Polylang 其他語言的分類彙整）：換回預設語言的網址再判斷一次。
        // TranslatePress「預設語言也使用子目錄」時，預設語言的網址也帶前綴（/en/…），WP-Cron 裡沒有人處理它，先去掉。
        if ( $group === '' && $host !== '' && class_exists( YSCacheIntegrations::class ) ) {
            $original = YSCacheIntegrations::defaultLanguageUrl( 'https://' . $host . $path );
            $originalPath = is_string( $original ) ? (string) parse_url( $original, PHP_URL_PATH ) : '';
            $originalPath = YSCacheIntegrations::withoutDefaultLanguagePrefix( $originalPath !== '' ? $originalPath : $path );
            if ( $originalPath !== '' && $originalPath !== $path ) {
                $group = self::pathGroup( YSCacheEarlyStore::canonicalPath( $originalPath ), $host );
            }
        }
        return $group;
    }

    /** 沒有查詢字串的網址屬於哪個預載對象（itemGroup()）。 */
    private static function pathGroup( string $path, string $host ): string {
        if ( $path === (string) ( parse_url( home_url( '/' ), PHP_URL_PATH ) ?: '/' ) ) {
            return 'home';
        }
        // YS CART 的友善網址：改寫規則寫死 pagename=shop，商店頁的 slug 不是 shop 時 url_to_postid() 認不出來，依規則的形狀判斷。
        $ysCart = self::ysCartGroup( $path );
        if ( $ysCart !== '' ) {
            return $ysCart;
        }
        // url_to_postid() 在網址主機與 home_url() 不同時直接回傳 0：語言網域觸發的 WP-Cron 裡 home_url() 是語言網域，
        // 這時只傳路徑（佇列裡都是網站本身網域的路徑，規則相同）。
        $homeHost = strtolower( (string) parse_url( home_url(), PHP_URL_HOST ) );
        $sameHost = $homeHost === '' || $homeHost === strtolower( (string) preg_replace( '~:[0-9]+\z~', '', $host ) );
        $id = $host !== '' && function_exists( 'url_to_postid' ) ? (int) url_to_postid( $sameHost ? 'https://' . $host . $path : $path ) : 0;
        $post = $id > 0 && function_exists( 'get_post' ) ? get_post( $id ) : null;
        // YS CART 的友善網址（/<商品網址前綴>/<slug>/ 是商品、/<前綴>/category/<slug>/ 是分類，前綴預設 shop，可在 YS CART 改成
        // 例如 product）改寫到商店頁：依前綴底下的路徑判斷。商店頁設成首頁時 url_to_postid() 也回傳商店頁，所以先於首頁判斷。
        $ysShop = (int) get_option( 'ys_ec_page_shop_id', 0 );
        if ( is_object( $post ) && $ysShop > 0 && $id === $ysShop ) {
            $home = rtrim( (string) parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
            $route = '\YangSheep\Ecommerce\Bootstrap\YSShopRoutingBootstrap';
            $base = is_callable( [ $route, 'route_base' ] ) ? trim( (string) $route::route_base(), '/' ) : '';
            $prefixes = array_unique( array_filter( [
                $base !== '' ? $home . '/' . $base : '',
                rtrim( (string) parse_url( (string) get_permalink( $ysShop ), PHP_URL_PATH ), '/' ),
            ] ) );
            foreach ( $prefixes as $prefix ) {
                $rest = str_starts_with( $path, $prefix . '/' ) ? trim( substr( $path, strlen( $prefix ) ), '/' ) : '';
                if ( $rest !== '' ) {
                    return str_starts_with( $rest, 'category/' ) ? 'ys_categories' : 'ys_products';
                }
            }
        }
        $special = self::specialPageGroup( $path, $id );
        if ( $special !== '' ) {
            return $special;
        }
        if ( ! is_object( $post ) || ! is_string( $post->post_type ?? null ) ) {
            return self::termGroup( $path );
        }
        return match ( $post->post_type ) {
            'page' => 'pages',
            'post' => 'posts',
            'product' => 'products',
            default => 'other',
        };
    }

    /**
     * YS CART 的友善網址（YSShopRoutingBootstrap 的規則：/<前綴>/category/<slug>/ 是分類、/<前綴>/<slug>/ 是商品）。規則寫死
     * pagename=shop，商店頁的 slug 不是 shop 時 url_to_postid() 回傳 0，所以直接比對路徑。沒有 YS CART 時回傳空字串。
     */
    private static function ysCartGroup( string $path ): string {
        $route = '\YangSheep\Ecommerce\Bootstrap\YSShopRoutingBootstrap';
        if ( (int) get_option( 'ys_ec_page_shop_id', 0 ) <= 0 || ! is_callable( [ $route, 'route_base' ] ) ) {
            return '';
        }
        $base = trim( (string) $route::route_base(), '/' );
        if ( $base === '' ) {
            return '';
        }
        // 佇列裡的路徑是百分比編碼，前綴可能是中文：兩邊都解碼後比對。
        $prefix = preg_quote( strtolower( rawurldecode( rtrim( (string) parse_url( home_url( '/' ), PHP_URL_PATH ), '/' ) . '/' . $base ) ), '~' );
        $decoded = strtolower( rawurldecode( $path ) );
        if ( preg_match( '~\A' . $prefix . '/category/[^/]+/?\z~', $decoded ) === 1 ) {
            return 'ys_categories';
        }
        return preg_match( '~\A' . $prefix . '/[^/]+/?\z~', $decoded ) === 1 ? 'ys_products' : '';
    }

    /**
     * 首頁、商店頁（WooCommerce 或 YS CART）與文章列表頁，包括它們的 Polylang 翻譯：商店頁與文章列表頁的網址顯示的是彙整，
     * url_to_postid() 回傳 0，所以也比對它們的固定網址。不是這些頁面時回傳空字串。
     */
    private static function specialPageGroup( string $path, int $id ): string {
        $pages = [];
        $pageFront = get_option( 'show_on_front' ) === 'page';
        if ( $pageFront ) {
            $pages[] = [ 'home', (int) get_option( 'page_on_front' ) ];
        }
        if ( function_exists( 'wc_get_page_id' ) ) {
            $pages[] = [ 'shop', (int) wc_get_page_id( 'shop' ) ];
        }
        $pages[] = [ 'shop', (int) get_option( 'ys_ec_page_shop_id', 0 ) ];
        if ( $pageFront ) {
            $pages[] = [ 'blog', (int) get_option( 'page_for_posts' ) ];
        }
        foreach ( $pages as [ $group, $page ] ) {
            if ( $page <= 0 ) {
                continue;
            }
            $ids = [ $page ];
            if ( function_exists( 'pll_get_post_translations' ) ) {
                array_push( $ids, ...array_map( 'intval', array_values( (array) pll_get_post_translations( $page ) ) ) );
            }
            if ( $id > 0 && in_array( $id, $ids, true ) ) {
                return $group;
            }
            if ( $group === 'home' || ! function_exists( 'get_permalink' ) ) {
                continue;
            }
            foreach ( array_unique( $ids ) as $candidate ) {
                // 還沒發布的翻譯（草稿、待審、排程、私人）連結是「語言首頁?page_id=N」，路徑就是語言首頁：不能拿來比對。
                $permalink = $candidate > 0 && ( ! function_exists( 'get_post_status' ) || get_post_status( $candidate ) === 'publish' )
                    ? (string) get_permalink( $candidate ) : '';
                $link = $permalink !== '' && parse_url( $permalink, PHP_URL_QUERY ) === null ? (string) parse_url( $permalink, PHP_URL_PATH ) : '';
                if ( $link !== '' && YSCacheEarlyStore::canonicalPath( $link ) === $path ) {
                    return $group;
                }
            }
        }
        return '';
    }

    /**
     * 分類彙整屬於哪個預載對象：網址以公開分類法的改寫前綴開頭（/category/、/tag/、/product-category/，含分頁）。
     * 分組與 paths() 相同：商品的階層式分類法是 product_categories，其他階層式是 categories，非階層式是 tags。
     * 沒有前綴的分類法（外掛拿掉了分類前綴）無從判斷，回傳空字串。
     */
    private static function termGroup( string $path ): string {
        global $wp_rewrite;
        if ( ! is_object( $wp_rewrite ) || ! is_callable( [ $wp_rewrite, 'get_extra_permastruct' ] ) ) {
            return '';
        }
        [ $hierarchical, $flat ] = self::publicTaxonomies();
        $productTaxonomies = post_type_exists( 'product' ) ? (array) get_object_taxonomies( 'product' ) : [];
        $home = rtrim( (string) parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
        // 佇列裡的路徑是百分比編碼（小寫），改寫前綴可能是中文（WooCommerce 的「商品分類」前綴）：兩邊都解碼後比對。
        $decoded = strtolower( rawurldecode( $path ) );
        foreach ( [ ...$hierarchical, ...$flat ] as $taxonomy ) {
            $struct = (string) $wp_rewrite->get_extra_permastruct( $taxonomy );
            $mark = strpos( $struct, '%' );
            $prefix = trim( $mark === false ? '' : substr( $struct, 0, $mark ), '/' );
            if ( $prefix !== '' && str_starts_with( $decoded, strtolower( rawurldecode( $home . '/' . $prefix ) ) . '/' ) ) {
                if ( in_array( $taxonomy, $flat, true ) ) {
                    return 'tags';
                }
                return in_array( $taxonomy, $productTaxonomies, true ) ? 'product_categories' : 'categories';
            }
        }
        return '';
    }

    /** 不預載的分組（設定存的 preload_skip，只保留已知的鍵）。 */
    public static function skipped( array $settings ): array {
        $skip = $settings['preload_skip'] ?? [];
        return is_array( $skip ) ? array_values( array_intersect( self::TARGETS, $skip ) ) : [];
    }

    /**
     * 這個網站適用的預載對象與名稱，設定頁只列出這些；不適用的分組（例如沒有 WooCommerce 時的商品）保留原本的選擇。
     *
     * @return array<string,string>
     */
    public static function targets(): array {
        $woo = function_exists( 'wc_get_page_id' ) && post_type_exists( 'product' );
        $ysCart = YSCacheEarly::ysCartActive();
        $targets = [ 'home' => __( 'Front page', 'ys-cache' ) ];
        if ( $woo || $ysCart ) {
            $targets['shop'] = __( 'Shop page', 'ys-cache' );
        }
        if ( (int) get_option( 'page_for_posts' ) > 0 && get_option( 'show_on_front' ) === 'page' ) {
            $targets['blog'] = __( 'Posts page', 'ys-cache' );
        }
        $targets['pages'] = __( 'Pages', 'ys-cache' );
        $targets['posts'] = __( 'Posts', 'ys-cache' );
        if ( $woo ) {
            $targets['products'] = __( 'WooCommerce products', 'ys-cache' );
            // 這一組包含所有階層式的商品分類法，例如 WooCommerce 9.6 起內建的品牌（product_brand）。
            $targets['product_categories'] = taxonomy_exists( 'product_brand' ) ? __( 'WooCommerce product categories and brands', 'ys-cache' )
                : __( 'WooCommerce product categories', 'ys-cache' );
        }
        if ( $ysCart ) {
            $targets['ys_products'] = __( 'YS CART products', 'ys-cache' );
            $targets['ys_categories'] = __( 'YS CART categories', 'ys-cache' );
        }
        $targets['categories'] = __( 'Post categories and other categories', 'ys-cache' );
        $targets['tags'] = __( 'Tags', 'ys-cache' );
        $others = [];
        foreach ( self::contentTypes() as $type ) {
            $object = $type === 'post' ? null : get_post_type_object( $type );
            if ( is_object( $object ) ) {
                $others[] = is_string( $object->labels->name ?? null ) && $object->labels->name !== '' ? $object->labels->name : $type;
            }
        }
        if ( $others ) {
            /* translators: %s: names of custom post types, separated by commas. */
            $targets['other'] = sprintf( __( 'Other content: %s', 'ys-cache' ), implode( wp_get_list_item_separator(), $others ) );
        }
        $targets['sitemap'] = __( 'Other pages listed in sitemaps', 'ys-cache' );
        return $targets;
    }

    /**
     * 其他預載對象列舉的內容類型與分類法：YSCacheSitemaps 依檔名略過這些子 sitemap。附件、版面範本與文章格式不預載，也一併列入。
     *
     * @return array{0:string[],1:string[]}
     */
    public static function listedKinds(): array {
        [ $categories, $tags ] = self::publicTaxonomies();
        return [ array_values( array_unique( [ 'page', 'product', 'attachment', ...YSCacheInvalidation::GLOBAL_POST_TYPES, ...self::contentTypes() ] ) ),
            [ ...$categories, ...$tags, 'post_format' ] ];
    }

    /**
     * 預載略過的路徑規則：排除路徑（永不快取）加上「不預載這些頁面」（preload_exclude），每行一條，* 為萬用字元，比對路徑
     * （與 excluded() 相同）。preload_exclude 的頁面照常快取，只是預載不產生它們。
     */
    public static function excludeRules( array $settings ): string {
        return trim( (string) ( $settings['exclude_paths'] ?? '' ) . "\n" . (string) ( $settings['preload_exclude'] ?? '' ) );
    }

    /**
     * 要預載的網站路徑，依重要性排列（超過 2,000 個時保留前面的）：
     * 首頁（Polylang 的每種語言）、商店頁（WooCommerce 與 YS CART）、文章列表頁 → 頁面（排除購物車、結帳、帳戶與 YS CART 私有頁）
     * → 分類（商品分類、文章分類、YS CART 分類等階層分類）→ 商品（WooCommerce 與 YS CART）
     * → 全部文章與其他可公開瀏覽的內容類型 → 標籤等非階層分類 → sitemap 裡其他分組沒有涵蓋的網址（YSCacheSitemaps）。
     * 設定「預載對象」取消的分組不列入（首頁、文章列表頁與商店頁本身也是頁面，取消它們時也從頁面裡拿掉）。
     * 去除排除路徑與「不預載這些頁面」後最多 2,000 個，可用 ys_cache_preload_paths 調整。YS CART 以 ?product=、?ys_ec_cat= 連結的
     * 商品與分類以「路徑?參數」排入（另外快取的參數）；其他帶查詢字串的網址略過並記下。
     * $skip 指定要取消的分組時以它代替設定（例如傳入 [] 算出不取消任何分組的清單）。
     */
    public static function paths( ?array $skip = null ): array {
        $settings = YSCache::settings();
        $skip = array_flip( $skip ?? self::skipped( $settings ) );
        $host = YSCacheEarly::host();
        $exclude = self::excludeRules( $settings );
        $urls = [];
        $skipPages = self::privatePages();
        $shopPage = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0;
        // 商店頁設定指向已刪除或沒有發布的頁面時，wc_get_page_permalink() 一樣退回首頁網址。
        $shopPublished = $shopPage > 0 && ( ! function_exists( 'get_post_status' ) || get_post_status( $shopPage ) === 'publish' );
        $special = [];
        $kept = [];
        if ( ! isset( $skip['home'] ) ) {
            array_push( $urls, ...self::homeUrls() );
        } elseif ( get_option( 'show_on_front' ) === 'page' ) {
            $special[] = (int) get_option( 'page_on_front' );
        }
        if ( ! isset( $skip['shop'] ) ) {
            // 沒有設定商店頁時 wc_get_page_permalink() 退回首頁網址：不能因此把取消的首頁加回來。
            if ( function_exists( 'wc_get_page_permalink' ) && $shopPublished ) {
                $urls[] = wc_get_page_permalink( 'shop' );
            }
            array_push( $urls, ...self::ysCart( 'shop', 1 ) );
            array_push( $kept, $shopPublished ? $shopPage : 0, (int) get_option( 'ys_ec_page_shop_id', 0 ) );
        } else {
            $special[] = $shopPage;
            $special[] = (int) get_option( 'ys_ec_page_shop_id', 0 );
        }
        $postsPage = (int) get_option( 'page_for_posts' );
        if ( $postsPage > 0 && get_option( 'show_on_front' ) === 'page' ) {
            if ( isset( $skip['blog'] ) ) {
                $special[] = $postsPage;
            } else {
                $urls[] = get_permalink( $postsPage );
                $kept[] = $postsPage;
            }
        }
        // 取消的首頁、商店頁與文章列表頁，連同多語外掛的各語言版本（Polylang）一起從「頁面」裡拿掉。
        foreach ( array_filter( $special, static fn ( int $id ): bool => $id > 0 ) as $id ) {
            $skipPages[] = $id;
            if ( function_exists( 'pll_get_post_translations' ) ) {
                foreach ( (array) pll_get_post_translations( $id ) as $translation ) {
                    $skipPages[] = (int) $translation;
                }
            }
        }
        // 反過來：取消「頁面」而保留商店頁或文章列表頁時，它們已發布、沒有密碼的各語言版本（Polylang）也照常預載
        // （首頁的各語言版本已由 homeUrls() 列入）。
        if ( isset( $skip['pages'] ) && function_exists( 'pll_get_post_translations' ) ) {
            foreach ( array_filter( $kept, static fn ( int $id ): bool => $id > 0 ) as $id ) {
                foreach ( (array) pll_get_post_translations( $id ) as $translation ) {
                    $translation = (int) $translation;
                    if ( $translation !== $id && self::published( $translation ) && is_string( $link = get_permalink( $translation ) ) ) {
                        $urls[] = $link;
                    }
                }
            }
        }
        $skipPages = array_values( array_unique( array_filter( $skipPages, static fn ( int $id ): bool => $id > 0 ) ) );
        [ $categories, $tags ] = self::publicTaxonomies();
        $productTaxonomies = post_type_exists( 'product' ) ? (array) get_object_taxonomies( 'product' ) : [];
        $categories = array_values( array_filter( $categories, static fn ( string $taxonomy ): bool =>
            ! isset( $skip[ in_array( $taxonomy, $productTaxonomies, true ) ? 'product_categories' : 'categories' ] ) ) );
        $sources = [];
        if ( ! isset( $skip['pages'] ) ) {
            $sources[] = static fn ( int $room ): array => self::permalinks( 'page', $skipPages, 'menu_order', 'ASC', $room, true );
        }
        $sources[] = static fn ( int $room ): array => self::termLinks( $categories, $room );
        if ( ! isset( $skip['ys_categories'] ) ) {
            $sources[] = static fn ( int $room ): array => self::ysCart( 'categories', $room );
        }
        if ( ! isset( $skip['products'] ) ) {
            $sources[] = static fn ( int $room ): array => self::permalinks( 'product', [], 'date', 'DESC', $room );
        }
        if ( ! isset( $skip['ys_products'] ) ) {
            $sources[] = static fn ( int $room ): array => self::ysCart( 'products', $room );
        }
        foreach ( self::contentTypes() as $type ) {
            if ( ! isset( $skip[ $type === 'post' ? 'posts' : 'other' ] ) ) {
                $sources[] = static fn ( int $room ): array => self::permalinks( $type, [], 'date', 'DESC', $room );
            }
        }
        if ( ! isset( $skip['tags'] ) ) {
            $sources[] = static fn ( int $room ): array => self::termLinks( $tags, $room );
        }
        // sitemap 裡其他分組沒有涵蓋的網址（作者頁、外掛自訂的頁面等）排在最後；清單裡已有的項目不必再分類。
        if ( ! isset( $skip['sitemap'] ) ) {
            $sources[] = static fn ( int $room, array $listed ): array => YSCacheSitemaps::pages( $host, $room, $listed, $exclude );
        }
        // 清單滿了就不再查詢後面的來源：大型網站不必載入註定會被截掉的文章與標籤，也不必讀 sitemap。
        foreach ( $sources as $source ) {
            $listed = self::sitePaths( $urls, $host, $exclude, self::MAX_PATHS );
            $room = self::MAX_PATHS - count( $listed );
            if ( $room <= 0 ) {
                break;
            }
            array_push( $urls, ...$source( $room, array_flip( $listed ) ) );
        }
        self::$queryUrls = self::queryUrls( $urls, $host );
        $list = self::withTranslations( self::sitePaths( $urls, $host, $exclude, self::MAX_PATHS ), $host, $exclude );
        $paths = apply_filters( 'ys_cache_preload_paths', $list );
        $paths = self::sitePaths( is_array( $paths ) ? $paths : [], $host, $exclude, self::MAX_PATHS );
        // 勾了「不要快取這個頁面」的內容（篩選器加回來的也算）：寫入端不會存，不排入預載。
        $never = self::neverCached( $host );
        return $never === [] ? $paths : array_values( array_diff( $paths, $never ) );
    }

    /**
     * 首頁的網址。Polylang 每種語言有自己的首頁，網址由它提供：/en/，或首頁翻譯自己的網址（/en/home-en/）；預設語言也帶前綴時
     * / 只會轉址，不列入。其他網域的首頁由 sitePaths() 略過。首頁是靜態頁面時，翻譯還沒發布或有密碼的語言不列入
     * （pll_home_url() 仍傳回網址，但打開不是能共用的頁面）；完全沒有翻譯的語言照常列入，首頁顯示它的文章。
     *
     * @return string[]
     */
    private static function homeUrls(): array {
        $urls = [];
        if ( function_exists( 'pll_languages_list' ) && function_exists( 'pll_home_url' ) ) {
            $front = get_option( 'show_on_front' ) === 'page' ? (int) get_option( 'page_on_front' ) : 0;
            $pages = $front > 0 && function_exists( 'pll_get_post_translations' ) ? (array) pll_get_post_translations( $front ) : [];
            foreach ( (array) pll_languages_list( [ 'fields' => 'slug' ] ) as $slug ) {
                if ( ! isset( $pages[ $slug ] ) || self::published( (int) $pages[ $slug ] ) ) {
                    $urls[] = pll_home_url( $slug );
                }
            }
        }
        return $urls !== [] ? $urls : [ home_url( '/' ) ];
    }

    /** 已發布、沒有密碼的內容。草稿、私人與密碼保護的頁面不能共用快取。 */
    private static function published( int $id ): bool {
        $post = function_exists( 'get_post' ) ? get_post( $id ) : null;
        return is_object( $post ) && ( $post->post_status ?? '' ) === 'publish' && (string) ( $post->post_password ?? '' ) === '';
    }

    /**
     * 帶查詢字串、但不是只有另外快取參數的本站網址（例如 ?p=12，或 YS CART 商品網址多帶了其他參數）。提前快取不能送出這種網址，
     * 預載也略過；整批預載時記下數量與幾個例子，設定頁據此說明，而不是默默少掉這些頁面。
     *
     * @return string[] 路徑加查詢字串，不重複。
     */
    public static function queryUrls( array $items, string $host, ?array $config = null ): array {
        $config ??= YSCacheEarly::config( YSCache::settings() );
        $found = [];
        foreach ( $items as $item ) {
            if ( ! is_string( $item ) || ! str_contains( $item, '?' ) || self::sitePaths( [ $item ], $host, '', 1, $config ) !== [] ) {
                continue;
            }
            $parts = parse_url( $item );
            if ( ! is_array( $parts ) || ! isset( $parts['query'] ) || strtolower( (string) ( $parts['scheme'] ?? '' ) ) !== 'https' ) {
                continue;
            }
            $authority = strtolower( (string) ( $parts['host'] ?? '' ) ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
            if ( $host !== '' && $authority === strtolower( $host ) ) {
                $found[ self::message( ( $parts['path'] ?? '/' ) . '?' . $parts['query'] ) ] = true;
            }
        }
        return array_map( 'strval', array_keys( $found ) );
    }

    /**
     * TranslatePress 的翻譯網址緊跟在原網址後面：重要頁面的各語言版本先排入，一起受 2,000 個上限限制。
     * 預載以頁面自己的語言送出 Accept-Language（pathLocale()），寫入的是各語言的基本版本。
     * 轉換器替每個發布語言都換出與原網址不同的網址時，原網址不是任何語言的正式網址，只會轉址到它們，所以只排入轉換結果：
     * 「預設語言也使用子目錄」時 WP-Cron 與 WP-CLI 列出的沒有前綴的網址，以及 ALTERNATE_WP_CRON 讓預載在 /de/ 這類前台請求裡執行時，
     * 帶語言前綴、slug 卻是原文的網址（SEO Pack 轉址到翻譯後的 slug）。否則它們會占掉名額、每次冷卻到期都再送一次，設定頁也列成轉址頁。
     * 「不翻譯某些路徑」設定例外（YSCacheIntegrations::plainAddress()）：不翻譯的頁面只排入沒有前綴的網址；只翻譯某些路徑時，有翻譯的
     * 頁面也排入沒有前綴的網址（預設語言的子目錄仍一起排入：目前的版本轉址到沒有前綴的網址，轉址方向改變時才不會漏掉）。
     */
    private static function withTranslations( array $paths, string $host, string $exclude ): array {
        // 逐一轉換，清單滿了就停，不替注定被截掉的網址查翻譯（沒有 TranslatePress 時每次呼叫都立即回傳空陣列）。
        // 原網址與它的翻譯一起過濾後才計算名額：在別的網域、被排除、過長或重複的翻譯不占名額，放得下的原網址照常列入。
        $accepted = [];
        $languages = null;
        foreach ( $paths as $path ) {
            if ( count( $accepted ) >= self::MAX_PATHS ) {
                break;
            }
            $plain = YSCacheIntegrations::plainAddress( 'https://' . $host . $path );
            $path = $plain['path'] ?? $path;
            $url = 'https://' . $host . $path;
            $translations = $plain['translated'] ?? true ? ( YSCacheIntegrations::translatedUrls( [ $url ] )[ $url ] ?? [] ) : [];
            $group = [ $path, ...$translations ];
            if ( $plain === null && $translations !== [] ) {
                $languages ??= count( YSCacheIntegrations::publishedLanguages() );
                if ( count( array_unique( $translations ) ) >= $languages ) {
                    $group = $translations;
                }
            }
            foreach ( self::sitePaths( $group, $host, $exclude, PHP_INT_MAX ) as $item ) {
                $accepted[ $item ] = true;
            }
        }
        return array_slice( array_map( 'strval', array_keys( $accepted ) ), 0, self::MAX_PATHS );
    }

    /**
     * sitemap 裡的其他頁面排在清單最後：其他分組與翻譯網址已經占滿 2,000 個時，只排得進一部分、甚至一個也排不進。這時記下實際
     * 排入與規則沒有排除的頁數，設定頁才不會說它們全都會預載。清單沒滿、取消了這個分組或全部排入時回傳 null。
     *
     * @return array{included:int,available:int}|null
     */
    private static function sitemapShare( array $paths, array $settings ): ?array {
        $status = YSCacheSitemaps::status();
        if ( $status === null || count( $paths ) < self::MAX_PATHS || in_array( 'sitemap', self::skipped( $settings ), true ) ) {
            return null;
        }
        $included = count( array_intersect( $paths, $status['pages'] ) );
        $available = YSCacheSitemaps::listedCount( $status['pages'], $settings );
        return $included < $available ? [ 'included' => $included, 'available' => $available ] : null;
    }

    /**
     * 某種內容已發布、未設密碼的網址，依指定順序每批查詢 200 篇，最多 $limit 篇（同時間或同排序值時再依 ID，分批的邊界才固定）。
     * 頁面另外排除寫入端不會共用的私有頁（YS CART 頁面、WooCommerce 購物車與結帳區塊），避免每次預載都被拒絕。
     * lang 是空字串：Polylang 不依目前的語言篩選（ALTERNATE_WP_CRON 讓預載在某個語言的前台請求，或開了「依語言篩選內容」的後台
     * 請求裡執行時，清單會只剩那個語言）。沒有 Polylang 時 WordPress 不認得這個參數，不影響查詢。
     */
    private static function permalinks( string $type, array $exclude, string $orderby, string $order, int $limit, bool $skipPrivate = false ): array {
        if ( $limit <= 0 || ! post_type_exists( $type ) ) {
            return [];
        }
        $urls = [];
        for ( $page = 1; count( $urls ) < $limit; $page++ ) {
            $posts = get_posts( [
                'post_type'              => $type,
                'post_status'            => 'publish',
                'numberposts'            => self::QUERY_BATCH,
                'paged'                  => $page,
                'has_password'           => false,
                'exclude'                => $exclude,
                'orderby'                => [ $orderby => $order, 'ID' => $order ],
                'update_post_meta_cache' => false,
                'lang'                   => '',
            ] );
            $posts = is_array( $posts ) ? $posts : [];
            foreach ( $posts as $post ) {
                if ( is_object( $post ) && ( ! $skipPrivate || ! YSCacheIntegrations::privatePost( $post ) ) ) {
                    $urls[] = get_permalink( $post );
                }
            }
            if ( count( $posts ) < self::QUERY_BATCH ) {
                break;
            }
        }
        return array_slice( $urls, 0, $limit );
    }

    /**
     * 可公開瀏覽的分類法，分成階層（分類）與非階層（標籤）兩組。文章格式（post_format）的彙整頁不列入。
     *
     * @return array{0:string[],1:string[]}
     */
    private static function publicTaxonomies(): array {
        $groups = [ [], [] ];
        foreach ( (array) get_taxonomies( [ 'public' => true, 'publicly_queryable' => true ], 'objects' ) as $taxonomy ) {
            $name = is_object( $taxonomy ) ? ( $taxonomy->name ?? null ) : null;
            if ( is_string( $name ) && $name !== '' && $name !== 'post_format' ) {
                $groups[ empty( $taxonomy->hierarchical ) ? 1 : 0 ][] = $name;
            }
        }
        return $groups;
    }

    /** 這些分類法中有內容的分類，依文章數由多到少，最多 $limit 個。lang 是空字串：Polylang 列出所有語言（見 permalinks()）。 */
    private static function termLinks( array $taxonomies, int $limit ): array {
        $urls = [];
        foreach ( $taxonomies as $taxonomy ) {
            if ( count( $urls ) >= $limit ) {
                break;
            }
            $terms = get_terms( [
                'taxonomy'               => $taxonomy,
                'hide_empty'             => true,
                'number'                 => $limit - count( $urls ),
                'orderby'                => 'count',
                'order'                  => 'DESC',
                'update_term_meta_cache' => false,
                'lang'                   => '',
            ] );
            foreach ( is_array( $terms ) ? $terms : [] as $term ) {
                if ( $term instanceof \WP_Term ) {
                    $urls[] = get_term_link( $term );
                }
            }
        }
        return array_slice( $urls, 0, max( 0, $limit ) );
    }

    /**
     * 文章，以及其他可公開瀏覽的內容類型（頁面與商品另外列舉，附件不預載）。佈景與頁面產生器的版面區塊、範本常登記成公開的類型
     *（Blocksy 的 ct_content_block、Bricks 的 bricks_template），訪客打開卻是 404 或轉址，不列入。
     */
    private static function contentTypes(): array {
        $types = [ 'post' ];
        $skip = [ 'post', 'page', 'product', 'attachment', ...YSCacheInvalidation::GLOBAL_POST_TYPES ];
        foreach ( (array) get_post_types( [ 'public' => true ], 'names' ) as $type ) {
            if ( is_string( $type ) && ! in_array( $type, $skip, true ) && is_post_type_viewable( $type ) ) {
                $types[] = $type;
            }
        }
        return $types;
    }

    /**
     * YS CART 的商店頁、可列出的分類與上架中的商品。商品與分類存在 YS CART 自己的資料表，不是 WordPress 文章；
     * 商品網址取自 YS CART 的商品 sitemap，與搜尋引擎看到的標準網址相同。YS CART 不在或介面不同時略過。
     */
    private static function ysCart( string $what, int $limit ): array {
        $resolver = 'YangSheep\Ecommerce\Services\Setup\YSPageResolver';
        if ( $limit <= 0 ) {
            return [];
        }
        try {
            if ( $what === 'shop' ) {
                return method_exists( $resolver, 'shop_url' ) ? [ (string) $resolver::shop_url() ] : [];
            }
            if ( $what === 'categories' ) {
                $model = 'YangSheep\Ecommerce\Models\YSCategory';
                $urls = [];
                if ( method_exists( $model, 'get_all' ) && method_exists( $resolver, 'category_url' ) ) {
                    foreach ( (array) $model::get_all( true, false ) as $category ) {
                        $slug = is_object( $category ) ? ( $category->slug ?? null ) : null;
                        if ( is_string( $slug ) && $slug !== '' && count( $urls ) < $limit ) {
                            $urls[] = (string) $resolver::category_url( $slug );
                        }
                    }
                }
                return $urls;
            }
            $service = 'YangSheep\Ecommerce\Services\YSProductSitemapService';
            if ( ! method_exists( $service, 'build_sitemap' ) ) {
                return [];
            }
            $cap = static fn (): int => min( $limit, self::MAX_PATHS );
            add_filter( 'ys_ec_product_sitemap_limit', $cap, PHP_INT_MAX );
            try {
                $xml = (string) ( new $service() )->build_sitemap();
            } finally {
                remove_filter( 'ys_ec_product_sitemap_limit', $cap, PHP_INT_MAX );
            }
            preg_match_all( '~<loc>\s*([^<\s]+)\s*</loc>~', $xml, $matches );
            return array_map( static fn ( string $loc ): string => html_entity_decode( $loc, ENT_QUOTES | ENT_XML1, 'UTF-8' ), array_slice( $matches[1], 0, $limit ) );
        } catch ( \Throwable $failure ) {
            return [];
        }
    }

    /** WooCommerce 購物車、結帳、帳戶頁與 YS CART 的私有頁。YS CART 的商店頁是公開頁面，照常預載。 */
    private static function privatePages(): array {
        $ids = [];
        if ( function_exists( 'wc_get_page_id' ) ) {
            foreach ( [ 'cart', 'checkout', 'myaccount' ] as $page ) {
                $ids[] = (int) wc_get_page_id( $page );
            }
        }
        foreach ( YSCacheIntegrations::YS_CART_PAGES as $page ) {
            $ids[] = (int) get_option( 'ys_ec_page_' . $page . '_id', 0 );
        }
        return array_values( array_unique( array_filter( $ids, static fn ( int $id ): bool => $id > 0 ) ) );
    }

    /**
     * 把網址或路徑轉成本站可早期送出的預載項目：只接受 https、同主機，並排除設定的路徑。查詢字串比照讀取器：
     * 追蹤參數拿掉，另外快取的參數正規化後保留（路徑?參數），其他參數整個略過。
     */
    public static function sitePaths( array $items, string $host, string $excludePaths, int $limit, ?array $config = null ): array {
        $config ??= YSCacheEarly::config( YSCache::settings() );
        $paths = [];
        foreach ( $items as $item ) {
            if ( count( $paths ) >= $limit ) {
                break;
            }
            if ( ! is_string( $item ) || $item === '' ) {
                continue;
            }
            // 直接帶 UTF-8 中文的網址：轉成瀏覽器實際送出的百分比編碼。
            $item = (string) preg_replace_callback( '~[\x80-\xff]~', static fn ( array $byte ): string => sprintf( '%%%02x', ord( $byte[0] ) ), $item );
            $mark = strpos( $item, '?' );
            $base = $mark === false ? $item : substr( $item, 0, $mark );
            $path = $base !== '' && $base[0] === '/' ? $base : self::sitePath( $base, $host );
            $path = $path === null || str_contains( $item, '#' ) ? null : self::canonicalItem( $path . ( $mark === false ? '' : substr( $item, $mark ) ), $config );
            if ( $path === null ) {
                continue;
            }
            if ( ! isset( $paths[ $path ] ) && ! self::excluded( $excludePaths, self::split( $path )[0] ) ) {
                $paths[ $path ] = true;
            }
        }
        return array_map( 'strval', array_keys( $paths ) );
    }

    public static function sitePath( string $url, string $host ): ?string {
        $parts = parse_url( $url );
        if ( ! is_array( $parts ) || strtolower( (string) ( $parts['scheme'] ?? '' ) ) !== 'https' || $host === '' ||
            array_intersect( [ 'user', 'pass', 'query', 'fragment' ], array_keys( $parts ) ) ) {
            return null;
        }
        $authority = strtolower( (string) ( $parts['host'] ?? '' ) ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
        $path = (string) ( $parts['path'] ?? '/' );
        return $authority === strtolower( $host ) && self::validPath( $path ) ? $path : null;
    }

    /**
     * 與 YSCache 的 exclude_paths 比對相同：* 為萬用字元，/path/* 也排除 /path 本身，原始與解碼後的路徑都比對。以 / 結尾、含 * 的
     * 規則（WP Rocket 的 (.*) 規則轉成的 /events/*\/、*.html/，見 YSCachePreloadRules）在網址沒有結尾斜線時，像 WP Rocket 比對前
     * 對網址做 user_trailingslashit() 一樣補上斜線再比一次：.html 這類沒有結尾斜線的網址照樣排除。regex: 開頭的規則是正規式。
     */
    public static function excluded( string $rules, string $path ): bool {
        $decoded = rawurldecode( $path );
        foreach ( preg_split( '/\r\n?|\n/', $rules, -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $item ) {
            $item = trim( $item );
            if ( $item === '' ) {
                continue;
            }
            $regex = stripos( $item, 'regex:' ) === 0 ? YSCacheEarlyRequest::regexSource( $item ) : null;
            if ( $regex !== null ) {
                if ( YSCacheEarlyRequest::regexMatches( $regex, $path, true ) || YSCacheEarlyRequest::regexMatches( $regex, $decoded, true ) ) {
                    return true;
                }
                continue;
            }
            if ( ! str_contains( $item, '*' ) ) {
                // 直接比對文字，理由與 YSCacheEarlyRequest::pathListed() 相同：預載一次要比對兩千個網址。
                foreach ( [ $path, $decoded ] as $subject ) {
                    if ( strcasecmp( $item, $subject ) === 0 || strcasecmp( $item . '/', $subject ) === 0 ) {
                        return true;
                    }
                }
                continue;
            }
            $pattern = '~\A' . str_replace( '\*', '.*', preg_quote( $item, '~' ) ) . '/?\z~iD';
            $slashed = str_ends_with( $item, '/' );
            foreach ( [ $path, $decoded ] as $subject ) {
                if ( ( str_ends_with( $item, '/*' ) && strcasecmp( substr( $item, 0, -2 ), rtrim( $subject, '/' ) ) === 0 ) ||
                    preg_match( $pattern, $subject ) !== 0 || ( $slashed && ! str_ends_with( $subject, '/' ) && preg_match( $pattern, $subject . '/' ) !== 0 ) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** 預載項目：可早期送出的路徑，或「路徑?另外快取的參數」（見 YSCachePreloadToken::validPath()）。 */
    private static function validPath( string $path ): bool {
        return YSCachePreloadToken::validPath( $path );
    }

    /**
     * 預載項目拆成路徑與另外快取的參數（沒有時為空字串；見 YSCachePreloadToken::split()）。
     *
     * @return array{0:string,1:string}
     */
    public static function split( string $item ): array {
        return YSCachePreloadToken::split( $item );
    }

    /** 路徑（可帶查詢字串）轉成標準預載項目：百分比編碼小寫、追蹤參數拿掉、另外快取的參數正規化；其他參數回傳 null。 */
    private static function canonicalItem( string $item, array $config ): ?string {
        [ $base, $query ] = self::split( $item );
        if ( YSCacheEarlyRequest::slugAlias( $base, $config ) ) {
            return null;
        }
        if ( str_contains( $item, '?' ) ) {
            $parts = YSCacheEarlyRequest::queryParts( $query, $config );
            if ( $parts === null ) {
                return null;
            }
            $query = $parts['query'];
            // YS CART 列在外掛清單、這次卻沒有載入時，寫入端不會存 YS CART 參數的網址，不排入預載、改列在略過的網址裡。
            // YS CART 沒有列在清單時，這些名稱只有管理員自行加入才會通過上面的檢查，與其他設定的參數相同。
            if ( $query !== '' && ! defined( 'YS_ECOMMERCE_VERSION' ) && YSCacheEarly::ysCartActive() &&
                preg_match( '~(?:\A|&)(?:' . implode( '|', YSCacheEarlyRequest::YS_CART_QUERY_KEYS ) . ')=~', $query ) ) {
                return null;
            }
        }
        $item = YSCacheEarlyStore::canonicalPath( $base ) . ( $query === '' ? '' : '?' . $query );
        return self::validPath( $item ) ? $item : null;
    }

    /** 把路徑寫入佇列：指定路徑放在最前面並重設嘗試次數；$full 要求下一次執行展開全部網址。 */
    public static function writeQueue( string $directory, array $paths, bool $full ): bool {
        return self::directoryReady( $directory )
            && self::mutate( $directory, static fn ( array $state ): array => self::withQueued( $state, $paths, $full ) );
    }

    public static function withQueued( array $state, array $paths, bool $full ): array {
        $front = [];
        foreach ( $paths as $path ) {
            if ( is_string( $path ) && self::validPath( $path ) ) {
                $front[ $path ] = true;
            }
        }
        // 清除一個路徑會讓它所有參數值的副本一起失效（世代以路徑群組計算）：上次整批清單裡同群組的參數項目一併排入。
        if ( $front && ! empty( $state['query_items'] ) ) {
            $groups = [];
            foreach ( array_keys( $front ) as $path ) {
                $groups[ YSCacheEarlyStore::groupPath( self::split( (string) $path )[0] ) ] = true;
            }
            foreach ( $state['query_items'] as $item ) {
                if ( isset( $groups[ YSCacheEarlyStore::groupPath( self::split( $item )[0] ) ] ) ) {
                    $front[ $item ] = true;
                }
            }
        }
        if ( $front ) {
            $seq = ++$state['seq'];
            foreach ( array_keys( $front ) as $path ) {
                unset( $state['pending'][ $path ], $state['attempts'][ $path ], $state['cooldown'][ $path ], $state['notes'][ $path ] );
            }
            $state['pending'] = array_fill_keys( array_map( 'strval', array_keys( $front ) ), $seq ) + $state['pending'];
            $state = self::capped( $state );
        }
        if ( $full ) {
            $state['full'] = true;
        }
        return $state;
    }

    /**
     * 整批預載：把尚未排入、且不在冷卻期的路徑接在佇列後面。
     *
     * 上次整批之後清除過全站（儲存區換代）時，每一頁都要重新產生，所以上次還沒輪到的頁面不再排在前面，照清單的順序從首頁重新開始；
     * 上次整批之後才單獨排入的（單頁清除）仍然最先。冷卻中的路徑也接在最後重新檢查：整站的轉址剛結束（例如 WooCommerce 不再用
     * 「地理位置（支援頁面快取）」、停用了要求登入的外掛），或站方修好頁面後清除全站，都不必再等 6 小時。
     *
     * 等著重新檢查的路徑留著冷卻紀錄與原因，有了結果才改（withResult()）：設定頁照常列出它們；下次整批時也認得出來，不論有沒有
     * 清除全站都再排到最後，仍然轉址或無法快取的頁面才不會擋在其他頁面前面。上次沒查到的先查，常清除全站時每一個仍輪得到。
     * $recheck 是 false 時（WooCommerce 仍把每個網址轉到 ?v=，見 YSCache::geolocationRedirects()）照常冷卻：再請求一次只會得到
     * 同一個轉址。
     */
    public static function withFull( array $state, array $paths, int $now, string $epoch, bool $recheck = true ): array {
        $seq = ++$state['seq'];
        $purged = $epoch !== '' && $state['epoch'] !== '' && $epoch !== $state['epoch'];
        $listed = array_fill_keys( array_filter( $paths, static fn ( $path ): bool => is_string( $path ) && self::validPath( $path ) ), $seq );
        $cooled = array_filter( $state['cooldown'], static fn ( int $until ): bool => $until > $now );
        $left = array_diff_key( $state['pending'], $cooled );
        $first = $purged ? array_filter( $left, static fn ( int $queued ): bool => $queued > $state['full_seq'] ) : $left;
        $last = $recheck ? array_intersect_key( $state['pending'], $cooled, $listed ) + ( $purged ? array_intersect_key( $listed, $cooled ) : [] ) : [];
        // 依序是最先處理的、清單裡不在冷卻期的、上次沒輪到而清單裡已經沒有的、等著重新檢查的；重複的保留前面的位置。
        $state['pending'] = $first + array_diff_key( $listed, $cooled ) + array_fill_keys( array_keys( $left + $last ), $seq );
        $state = self::capped( $state );
        $state['full_seq'] = $seq;
        $state['full'] = false;
        $state['last_full'] = $now;
        $state['total'] = count( $paths );
        $state['epoch'] = $epoch;
        return $state;
    }

    /**
     * 記錄一個路徑的處理結果。路徑在處理期間被重新排入（序號不同）時保留新的排程。
     * 完成就移出（兩個裝置都失敗時進入冷卻，並記下原因；重新檢查後恢復的離開冷卻）；有失敗但未完成就移到最後，但仍在等著重新檢查的
     * 路徑（withFull()）前面；只是時間用完則留在原位。
     */
    public static function withResult( array $state, string $path, int $seq, array $attempts, bool $finished, bool $gaveUp, bool $failed, int $now, ?array $note = null ): array {
        if ( ( $state['pending'][ $path ] ?? null ) !== $seq ) {
            return $state;
        }
        $attempts = [ self::attempts( $attempts[0] ?? 0 ), self::attempts( $attempts[1] ?? 0 ) ];
        if ( $finished ) {
            unset( $state['pending'][ $path ], $state['attempts'][ $path ], $state['cooldown'][ $path ], $state['notes'][ $path ] );
            if ( $gaveUp ) {
                $state['cooldown'][ $path ] = $now + self::COOLDOWN_SECONDS;
                if ( $note !== null ) {
                    $state['notes'][ $path ] = [ 'time' => $now ] + $note;
                    $state = self::trimmedNotes( $state );
                    // 學到的網址現在轉址或不存在（WP Rocket 遇到 404 就刪掉那一列）：不再排入整批預載，有訪客再寫入快取時才重新學到。
                    if ( in_array( $note['status'], self::SKIP_STATUSES, true ) ) {
                        unset( $state['seen'][ $path ] );
                    }
                }
            }
            return $state;
        }
        if ( $failed ) {
            $waiting = isset( $state['cooldown'][ $path ] ) ? [] : array_intersect_key( $state['pending'], $state['cooldown'] );
            $state['pending'] = array_diff_key( $state['pending'], [ $path => true ], $waiting ) + [ $path => $seq ] + $waiting;
        }
        if ( $attempts === [ 0, 0 ] ) {
            unset( $state['attempts'][ $path ] );
        } else {
            $state['attempts'][ $path ] = $attempts;
        }
        return $state;
    }

    /** 冷卻原因最多保留 200 筆（最新的優先）。 */
    private static function trimmedNotes( array $state ): array {
        if ( count( $state['notes'] ) > self::MAX_NOTES ) {
            uasort( $state['notes'], static fn ( array $a, array $b ): int => $b['time'] <=> $a['time'] );
            $state['notes'] = array_slice( $state['notes'], 0, self::MAX_NOTES, true );
        }
        return $state;
    }

    private static function capped( array $state ): array {
        if ( count( $state['pending'] ) > self::MAX_PENDING ) {
            $state['pending'] = array_slice( $state['pending'], 0, self::MAX_PENDING, true );
        }
        $state['attempts'] = array_intersect_key( $state['attempts'], $state['pending'] );
        return $state;
    }

    /** 讀取佇列（寫入一律以 rename 原子替換，不需要加鎖）。 */
    public static function readState( string $directory ): array {
        if ( ! self::directoryReady( $directory ) ) {
            return self::normalize( null, time() );
        }
        $file = $directory . self::STATE;
        clearstatcache( true, $file );
        $json = ! is_link( $file ) && is_file( $file ) ? @file_get_contents( $file, false, null, 0, self::MAX_STATE_BYTES + 1 ) : false;
        $data = is_string( $json ) && strlen( $json ) <= self::MAX_STATE_BYTES ? json_decode( $json, true, 8 ) : null;
        return self::normalize( $data, time() );
    }

    /**
     * 整理佇列檔。失敗次數與冷卻只屬於寫下它們的外掛版本：新版本可能已修正讓頁面無法快取的原因，
     * 所以升級後清掉，這些頁面在下一次預載就重新嘗試；佇列本身保留。
     */
    public static function normalize( $data, int $now, ?string $version = null ): array {
        $data = is_array( $data ) ? $data : [];
        $version ??= defined( 'YS_CACHE_VERSION' ) ? (string) YS_CACHE_VERSION : '';
        $verdicts = ( $data['version'] ?? '' ) === $version;
        $lastError = is_string( $data['last_error'] ?? null ) ? self::message( $data['last_error'] ) : '';
        $state = [
            'pending'       => [],
            'attempts'      => [],
            'cooldown'      => [],
            'seq'           => self::number( $data['seq'] ?? 0 ),
            'full'          => ( $data['full'] ?? false ) === true,
            // 上次整批預載的序號：比它新的是之後才單獨排入的（單頁清除）。0.2.0-beta.5 的佇列檔沒有這一欄：剩下的項目都當成上次整批
            // 之前排入的，升級時那次清除全站才會從首頁開始。
            'full_seq'      => self::number( $data['full_seq'] ?? $data['seq'] ?? 0 ),
            'last_full'     => self::number( $data['last_full'] ?? 0 ),
            'last_run'      => self::number( $data['last_run'] ?? 0 ),
            'last_rendered' => self::number( $data['last_rendered'] ?? 0 ),
            'last_error'    => $lastError,
            // 錯誤的欄位跟著 last_error：沒有錯誤時不留；舊版的佇列檔沒有這一欄。
            'last_failure'  => $lastError !== '' ? self::failureValue( $data['last_failure'] ?? null ) : null,
            'total'         => self::number( $data['total'] ?? 0 ),
            'epoch'         => is_string( $data['epoch'] ?? null ) && preg_match( '~\A[a-f0-9]{32}\z~', $data['epoch'] ) ? $data['epoch'] : '',
            'version'       => $version,
            'notes'         => [],
            'coverage'      => self::countsValue( $data['coverage'] ?? null, [ 'at', 'paths', 'desktop', 'phone', 'skipped' ] ),
            'query'         => self::queryValue( $data['query'] ?? null ),
            'sitemap'       => self::countsValue( $data['sitemap'] ?? null, [ 'included', 'available' ] ),
            'query_items'   => self::queryItems( is_array( $data['query_items'] ?? null ) ? $data['query_items'] : [] ),
            'listed'        => self::listedItems( is_array( $data['listed'] ?? null ) ? $data['listed'] : [] ),
            'excluded'      => self::listedItems( is_array( $data['excluded'] ?? null ) ? $data['excluded'] : [] ),
            // 學到的網址與平均回應時間不屬於某個外掛版本，升級後保留；淘汰舊網址由 absorbSeen() 與 visited() 負責。
            'seen'          => self::seenItems( $data['seen'] ?? null, $now ),
            'pace'          => self::paceValue( $data['pace'] ?? null ),
            // WP-Cron 開始的上一輪、連續幾次在 150 秒內開始，與連續接力的輪數（shouldRelay()）。
            'cron_at'       => self::number( $data['cron_at'] ?? 0 ),
            'cron_starts'   => min( self::CRON_HEALTHY_STARTS, self::number( $data['cron_starts'] ?? 0 ) ),
            'relays'        => min( self::MAX_RELAYS, self::number( $data['relays'] ?? 0 ) ),
            // 上一輪開始渲染的時間（loopbackWait()）。
            'run_at'        => self::number( $data['run_at'] ?? 0 ),
        ];
        foreach ( is_array( $data['pending'] ?? null ) ? $data['pending'] : [] as $path => $seq ) {
            if ( count( $state['pending'] ) >= self::MAX_PENDING ) {
                break;
            }
            if ( is_string( $path ) && is_int( $seq ) && $seq >= 0 && self::validPath( $path ) ) {
                $state['pending'][ $path ] = $seq;
            }
        }
        if ( ! $verdicts ) {
            return $state;
        }
        foreach ( is_array( $data['attempts'] ?? null ) ? $data['attempts'] : [] as $path => $counts ) {
            if ( is_string( $path ) && isset( $state['pending'][ $path ] ) && is_array( $counts ) ) {
                $pair = [ self::attempts( $counts[0] ?? 0 ), self::attempts( $counts[1] ?? 0 ) ];
                if ( $pair !== [ 0, 0 ] ) {
                    $state['attempts'][ $path ] = $pair;
                }
            }
        }
        foreach ( is_array( $data['cooldown'] ?? null ) ? $data['cooldown'] : [] as $path => $until ) {
            if ( count( $state['cooldown'] ) >= self::MAX_PENDING ) {
                break;
            }
            if ( is_string( $path ) && is_int( $until ) && $until > $now && self::validPath( $path ) ) {
                $state['cooldown'][ $path ] = $until;
            }
        }
        foreach ( is_array( $data['notes'] ?? null ) ? $data['notes'] : [] as $path => $note ) {
            if ( is_string( $path ) && isset( $state['cooldown'][ $path ] ) && is_array( $note ) && is_int( $note['status'] ?? null )
                && is_int( $note['time'] ?? null ) && $note['time'] > 0 && is_string( $note['location'] ?? null ) ) {
                $state['notes'][ $path ] = [ 'time' => $note['time'] ] + self::note( $note['status'], $note['location'] );
            }
        }
        return self::trimmedNotes( $state );
    }

    /** 學到的網址：路徑 => 最後寫入時間；路徑要是有效的預載項目，時間不能在未來（容許 1 分鐘），最多 1,000 個。 */
    private static function seenItems( $value, int $now ): array {
        $seen = [];
        foreach ( is_array( $value ) ? $value : [] as $item => $time ) {
            if ( count( $seen ) >= self::MAX_SEEN ) {
                break;
            }
            // 30 天以上沒有訪客的網址不再預載（visited()），也不算進設定頁的數量。
            if ( is_string( $item ) && is_int( $time ) && $time > $now - self::SEEN_SECONDS && $time <= $now + 60 && self::validPath( $item ) ) {
                $seen[ $item ] = $time;
            }
        }
        return $seen;
    }

    /** 平均回應時間：0 到 120 秒之間（不含 0）的數字，其他的當成沒有量過。 */
    private static function paceValue( $value ): ?float {
        return ( is_int( $value ) || is_float( $value ) ) && $value > 0 && $value <= self::MAX_PACE ? (float) $value : null;
    }

    /** 上次整批預載的清單（只在有取消的預載對象時記下；每份最多 2,000 個、合計 1 MB）。 */
    private static function listedItems( array $items ): array {
        $kept = [];
        $bytes = 0;
        foreach ( $items as $item ) {
            if ( ! is_string( $item ) || ! self::validPath( $item ) ) {
                continue;
            }
            $bytes += strlen( $item );
            if ( count( $kept ) >= self::MAX_PATHS || $bytes > 1048576 ) {
                break;
            }
            $kept[] = $item;
        }
        return $kept;
    }

    /** 預載清單中帶另外快取參數的項目（最多 2,000 個、合計 256 KB，佇列檔才不會過大）。 */
    private static function queryItems( array $items ): array {
        $kept = [];
        $bytes = 0;
        foreach ( $items as $item ) {
            if ( ! is_string( $item ) || ! str_contains( $item, '?' ) || ! self::validPath( $item ) ) {
                continue;
            }
            $bytes += strlen( $item );
            if ( count( $kept ) >= self::MAX_PATHS || $bytes > 262144 ) {
                break;
            }
            $kept[] = $item;
        }
        return $kept;
    }

    /** 帶查詢字串而略過的網址紀錄：數量與最多 5 個例子。 */
    private static function queryValue( $value ): ?array {
        if ( ! is_array( $value ) || ! is_int( $value['count'] ?? null ) || $value['count'] < 0 || ! is_array( $value['examples'] ?? null ) ) {
            return null;
        }
        $examples = [];
        foreach ( $value['examples'] as $example ) {
            if ( is_string( $example ) && $example !== '' && count( $examples ) < 5 ) {
                $examples[] = self::message( $example );
            }
        }
        return [ 'count' => $value['count'], 'examples' => $examples ];
    }

    /** 覆蓋率與 sitemap 頁數的紀錄：列出的欄位都是非負整數才採用。 */
    private static function countsValue( $value, array $keys ): ?array {
        if ( ! is_array( $value ) ) {
            return null;
        }
        $counts = [];
        foreach ( $keys as $key ) {
            if ( ! is_int( $value[ $key ] ?? null ) || $value[ $key ] < 0 ) {
                return null;
            }
            $counts[ $key ] = $value[ $key ];
        }
        return $counts;
    }

    private static function number( $value ): int {
        return is_int( $value ) && $value > 0 ? $value : 0;
    }

    private static function attempts( $value ): int {
        return is_int( $value ) ? max( 0, min( self::MAX_ATTEMPTS, $value ) ) : 0;
    }

    /**
     * 在 preload.lock 排他鎖內讀取、修改並寫回佇列。
     *
     * 鎖內遇到攔不到的致命錯誤（WP-Cron 的預載讀寫大佇列時記憶體用盡、執行時間上限）時，finally 不會執行。鎖何時釋放依 PHP 版本而定：
     * 實測 8.5.13 在 shutdown 函式之前就釋放，8.5.4 要到請求結束。
     * flock() 的鎖屬於各自開啟的檔案，同一個程序以新的檔案代號再加鎖也要等：同一個請求之後的 shutdown 函式（清除後的 checkpoint()
     * 與 persist()）會永遠等下去（等待不花 CPU 時間，Linux 上的執行時間上限不會中止它），還擋住其他要寫佇列的請求，PHP-FPM 的
     * worker 很快就會用完。所以這時放棄寫入，這個請求排入的路徑不會預載。
     */
    private static function mutate( string $directory, callable $change ): bool {
        if ( self::$locking ) {
            return false;
        }
        $lock = self::openLock( $directory . self::LOCK );
        if ( $lock === null ) {
            return false;
        }
        self::$locking = true;
        try {
            return flock( $lock, LOCK_EX ) && self::writeState( $directory, $change( self::readState( $directory ) ) );
        } finally {
            self::$locking = false;
            fclose( $lock );
        }
    }

    private static function writeState( string $directory, array $state ): bool {
        // 外掛或 WordPress 的錯誤訊息可能含無效的 UTF-8：換成替代字元，整份狀態照樣寫回。
        $json = json_encode( $state, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
        if ( ! is_string( $json ) || strlen( $json ) > self::MAX_STATE_BYTES ) {
            return false;
        }
        try {
            $stage = $directory . '/.preload-' . bin2hex( random_bytes( 8 ) ) . '.tmp';
        } catch ( \Exception $failure ) {
            return false;
        }
        $handle = @fopen( $stage, 'xb' );
        if ( $handle === false ) {
            return false;
        }
        @chmod( $stage, 0600 );
        $written = @fwrite( $handle, $json ) === strlen( $json ) && @fflush( $handle );
        fclose( $handle );
        if ( $written && @rename( $stage, $directory . self::STATE ) ) {
            return true;
        }
        @unlink( $stage );
        return false;
    }

    /** @return resource|null */
    private static function openLock( string $file ) {
        clearstatcache( true, $file );
        if ( is_link( $file ) ) {
            return null;
        }
        $created = ! file_exists( $file );
        $handle = @fopen( $file, 'c+b' );
        if ( $handle === false ) {
            return null;
        }
        if ( $created ) {
            @chmod( $file, 0600 );
        }
        return $handle;
    }

    private static function directoryReady( string $directory ): bool {
        if ( $directory === '' ) {
            return false;
        }
        clearstatcache( true, $directory );
        return is_dir( $directory ) && ! is_link( $directory );
    }
}
