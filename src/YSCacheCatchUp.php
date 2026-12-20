<?php

namespace YangSheep\Cache;

use YangSheep\Cache\Migration\YSCacheImport;

defined( 'ABSPATH' ) || exit;

/**
 * 排程遲到時補作業（照 WP Rocket 內建 Action Scheduler 的非同步執行器：maybe_dispatch_async_request）。
 *
 * YS CACHE 的背景工作全靠 WP-Cron，而快取命中不會執行 PHP，WP-Cron 也就不會被訪客喚醒；網站停用 WP-Cron（DISABLE_WP_CRON）時
 * 又只剩主機排程。主機排程每 15 分鐘才跑、或壞掉時，編輯內容後其他頁面的清除、預載、Enhance 重試都停擺。
 *
 * 做法：已登入的使用者在後台（含 admin-ajax，例如 Heartbeat）的請求結束時，只看 YS CACHE 自己的事件有沒有到期超過 60 秒；有的話，
 * 搶到 60 秒的鎖就送一個不等待的請求給 admin-ajax.php?action=ys_cache_catchup，由那個請求照 wp-cron.php 的做法執行到期的事件。
 * 不由訪客觸發（停用 WP-Cron 的網站本來就不想在訪客請求裡跑背景工作），不連鎖：每次後台請求最多觸發一次，鎖讓每分鐘最多派送一次。
 * 各工作有自己的鎖，主機排程同時跑也不會重複。
 *
 * 執行時照 wp-cron.php 取得 WP-Cron 的鎖（doing_cron 暫存，60 秒）：WP-Cron 正在跑時不補，補的期間 WP-Cron 也不會同時開始，
 * 兩邊不會同時改排程清單（週期事件被重新排程兩次、別人剛刪掉的事件又被寫回去）。
 *
 * 預載另外有兩個入口（FlyingPress 排入即派送、自我接力的做法，見 kick() 與 relay()）：已登入的使用者清除頁面後立刻開始預載，
 * WP-Cron 跟不上時一輪結束直接派送下一輪。兩者都送到 admin-ajax.php?action=ys_cache_preload_start，以 WP-Cron 的身分跑一輪預載。
 *
 * 關閉：常數 YS_CACHE_CATCHUP 設為 false，或篩選器 ys_cache_catchup_enabled（補作業、排入即開始與接力一起關閉）。
 */
final class YSCacheCatchUp {
    public const ACTION = 'ys_cache_catchup';
    public const LOCK_OPTION = 'ys_cache_catchup_lock';
    public const LAST_OPTION = 'ys_cache_catchup_last';
    /** 事件到期超過這麼多秒才補（避免和正常的 WP-Cron 搶同一次）。 */
    public const LATE_SECONDS = 60;
    /** 派送鎖的秒數：每分鐘最多派送一次。 */
    public const LOCK_SECONDS = 60;
    /** 端點接受的時間誤差（秒）。 */
    public const TOKEN_WINDOW = 120;
    /** 設定頁與網站健康檢查開始警告的逾時秒數；停用 WP-Cron 時主機排程本來就比較慢，放寬到 1 小時（同 WP Rocket HealthCheck）。 */
    public const WARN_SECONDS = 600;
    public const WARN_SECONDS_NO_CRON = 3600;
    /** 端點執行的時間預算：超過就不再開始新的事件，剩下的留給下一次。 */
    private const RUN_BUDGET = 50.0;
    private const TOKEN_PREFIX = 'ys-cache-catchup|';
    /** 開始一輪預載的端點（排入即開始與接力共用）。 */
    public const START_ACTION = 'ys_cache_preload_start';
    /** 排入即開始的派送鎖：30 秒內最多派送一次。接力不經過這把鎖（只有持有 preload-run.lock 的那一輪會接力）。 */
    public const KICK_LOCK_OPTION = 'ys_cache_preload_kick_lock';
    public const KICK_LOCK_SECONDS = 30;
    private const START_PREFIX = 'ys-cache-preload-start|';
    /** WP-Cron 的鎖（wp-cron.php 的 doing_cron 暫存）多久算過期：沒有定義 WP_CRON_LOCK_TIMEOUT 時同核心的預設值。 */
    private const CRON_LOCK_SECONDS = 60;

    /** 停用外掛時刪掉補作業與開始預載留下的鎖和紀錄（設定在 YSCache 那邊，這裡沒有設定）。 */
    public static function deactivate(): void {
        foreach ( [ self::LOCK_OPTION, self::KICK_LOCK_OPTION, self::LAST_OPTION ] as $option ) {
            delete_option( $option );
        }
    }

    public static function register(): void {
        add_action( 'wp_ajax_' . self::ACTION, [ self::class, 'handle' ], 10, 0 );
        // 補作業請求不帶 cookie。
        add_action( 'wp_ajax_nopriv_' . self::ACTION, [ self::class, 'handle' ], 10, 0 );
        add_action( 'wp_ajax_' . self::START_ACTION, [ self::class, 'handleStart' ], 10, 0 );
        add_action( 'wp_ajax_nopriv_' . self::START_ACTION, [ self::class, 'handleStart' ], 10, 0 );
        // 只有後台請求才掛 shutdown：前台命中與訪客請求完全不增加成本。補作業請求本身、WP-Cron、WP-CLI 都不觸發。
        if ( is_admin() && ! self::ownRequest() && ! ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
            add_action( 'shutdown', [ self::class, 'maybeDispatch' ], 100, 0 );
        }
    }

    /** 這次請求是補作業或開始預載的端點本身。 */
    private static function ownRequest(): bool {
        return isset( $_REQUEST['action'] ) && in_array( $_REQUEST['action'], [ self::ACTION, self::START_ACTION ], true );
    }

    /** 常數與篩選器都沒有關閉。 */
    public static function enabled(): bool {
        if ( defined( 'YS_CACHE_CATCHUP' ) && ! YS_CACHE_CATCHUP ) {
            return false;
        }
        return (bool) apply_filters( 'ys_cache_catchup_enabled', true );
    }

    /**
     * 補作業負責的事件名稱。只有 YS CACHE 自己的事件：別的外掛的排程不是我們該在後台請求裡代跑的。
     *
     * @return string[]
     */
    public static function hooks(): array {
        return [
            YSCachePreload::HOOK,
            YSCacheTagIndex::HOOK,
            'ys_cache_retry_enhance_purge',
            YSCacheGuard::HOURLY_HOOK,
            YSCacheImport::RECOVERY_EVENT,
            YSCachePrune::HOOK,
        ];
    }

    /**
     * 自己的事件各自最早一筆已經逾時幾秒（只列有逾時的）。
     *
     * @param array|false|null $cron _get_cron_array() 的內容
     * @return array<string,int> 事件名稱 => 逾時秒數
     */
    public static function overdue( $cron, int $now ): array {
        $late = [];
        if ( ! is_array( $cron ) ) {
            return $late;
        }
        $ours = array_flip( self::hooks() );
        foreach ( $cron as $timestamp => $events ) {
            // 排程清單裡除了時間戳記還有 version 這個鍵。
            if ( ! is_int( $timestamp ) || $timestamp >= $now || ! is_array( $events ) ) {
                continue;
            }
            foreach ( array_intersect_key( $events, $ours ) as $hook => $keys ) {
                if ( is_array( $keys ) && $keys !== [] ) {
                    $late[ $hook ] = max( $late[ $hook ] ?? 0, $now - $timestamp );
                }
            }
        }
        return $late;
    }

    /**
     * 每項工作逾時多久，供設定頁與網站健康檢查使用。
     *
     * @return array{hooks:array<string,int>,worst:int,threshold:int,late:bool,cron_disabled:bool,last:?int}
     */
    public static function lateness( ?int $now = null ): array {
        $now ??= time();
        $disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
        $threshold = $disabled ? self::WARN_SECONDS_NO_CRON : self::WARN_SECONDS;
        $hooks = self::overdue( _get_cron_array(), $now );
        arsort( $hooks );
        $worst = $hooks === [] ? 0 : max( $hooks );
        $last = get_option( self::LAST_OPTION, 0 );
        return [
            'hooks'         => $hooks,
            'worst'         => $worst,
            'threshold'     => $threshold,
            'late'          => $worst > $threshold,
            'cron_disabled' => $disabled,
            'last'          => is_numeric( $last ) && (int) $last > 0 ? (int) $last : null,
            // 常數或篩選器關掉補作業時，設定頁與網站健康狀態不說「會自己補跑」。
            'catchup'       => self::enabled(),
        ];
    }

    /** 事件名稱的說明文字（設定頁與網站健康檢查用）。 */
    public static function label( string $hook ): string {
        switch ( $hook ) {
            case YSCachePreload::HOOK:
                return __( 'Preload', 'ys-cache' );
            case YSCacheTagIndex::HOOK:
                return __( 'Clearing other pages that show edited content', 'ys-cache' );
            case 'ys_cache_retry_enhance_purge':
                return __( 'Enhance purge retry', 'ys-cache' );
            case YSCacheGuard::HOURLY_HOOK:
                return __( 'DoS protection hourly summary', 'ys-cache' );
            case YSCacheImport::RECOVERY_EVENT:
                return __( 'Settings import recovery', 'ys-cache' );
            case YSCachePrune::HOOK:
                return __( 'Expired cache cleanup', 'ys-cache' );
        }
        return $hook;
    }

    /** shutdown：到期的事件有逾時、搶到鎖就派送。任何失敗都不影響後台頁面。 */
    public static function maybeDispatch(): void {
        try {
            if ( ! self::enabled() || ! is_user_logged_in() ) {
                return;
            }
            $now = time();
            if ( self::overdue( _get_cron_array(), $now - self::LATE_SECONDS ) === [] || ! self::acquire( $now ) ) {
                return;
            }
            self::dispatch( $now );
        } catch ( \Throwable $failure ) {
            return;
        }
    }

    /**
     * 派送鎖：先以 INSERT IGNORE 建立（兩個請求同時建立，只有一個影響到列），已存在而且已經到期時，以「值相同才更新」的比對交換接手。
     * 不用 add_option()：它先查選項才寫入，同時兩個請求都可能看到「沒有」，而 ON DUPLICATE KEY UPDATE 會讓兩個都成功。
     */
    public static function acquire( int $now, string $option = self::LOCK_OPTION, int $seconds = self::LOCK_SECONDS ): bool {
        global $wpdb;
        $until = (string) ( $now + $seconds );
        $created = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $option,
            $until
        ) );
        if ( $created === 1 ) {
            return true;
        }
        // 直接讀資料庫：物件快取可能是舊的。
        $current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
        if ( ! is_string( $current ) || ! ctype_digit( $current ) || (int) $current > $now ) {
            return false;
        }
        $taken = $wpdb->update( $wpdb->options, [ 'option_value' => $until ], [ 'option_name' => $option, 'option_value' => $current ] ) === 1;
        if ( $taken && function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( $option, 'options' );
        }
        return $taken;
    }

    /** 送出補作業的請求。 */
    private static function dispatch( int $now ): void {
        self::send( self::ACTION, self::TOKEN_PREFIX, $now );
    }

    /** 送出不等待的請求（同 WordPress 核心 spawn_cron() 的做法）。 */
    private static function send( string $action, string $prefix, int $now ): void {
        wp_remote_post( admin_url( 'admin-ajax.php' ), [
            'timeout'   => 0.01,
            'blocking'  => false,
            'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
            'body'      => [ 'action' => $action, 'time' => $now, 'token' => self::sign( $prefix, $now ) ],
        ] );
    }

    public static function token( int $time ): string {
        return self::sign( self::TOKEN_PREFIX, $time );
    }

    /** 開始預載的端點用的 token（與補作業的不同，不能互換）。 */
    public static function startToken( int $time ): string {
        return self::sign( self::START_PREFIX, $time );
    }

    private static function sign( string $prefix, int $time ): string {
        return hash_hmac( 'sha256', $prefix . $time, wp_salt( 'auth' ) );
    }

    /** 時間必須是純數字，與現在相差不超過 TOKEN_WINDOW 秒，token 吻合（$start 為 true 時比對開始預載的 token）。 */
    public static function verify( $time, $token, int $now, bool $start = false ): bool {
        if ( ! is_string( $time ) || ! is_string( $token ) || preg_match( '/\A[1-9][0-9]{0,11}\z/', $time ) !== 1 ) {
            return false;
        }
        return abs( $now - (int) $time ) <= self::TOKEN_WINDOW && hash_equals( self::sign( $start ? self::START_PREFIX : self::TOKEN_PREFIX, (int) $time ), $token );
    }

    /**
     * 這次請求排入了預載（YSCachePreload::persist() 寫入佇列之後）：已登入的使用者清除了頁面，送一個不等待的請求立刻開始一輪預載，
     * 不必等下一次 WP-Cron。WordPress 在請求開頭（wp_loaded）就判斷要不要啟動 WP-Cron，那時這次的清除還沒發生，清掉的頁面要等到
     * 下一個載入 WordPress 的請求。30 秒內最多派送一次；預載正在跑時，那個請求拿不到 preload-run.lock 就結束，正在跑的那一輪
     * 結束時再決定要不要接力（relay()）。只有能編輯內容的使用者（edit_posts）派送：訪客與已登入顧客的請求（下單、留言造成的清除）
     * 不加這個請求，留給下一次 WP-Cron；命令列也不派送。
     */
    public static function kick(): void {
        try {
            if ( ! self::enabled() || ( defined( 'WP_CLI' ) && WP_CLI ) || ! current_user_can( 'edit_posts' ) || empty( YSCache::settings()['preload'] ) ) {
                return;
            }
            $now = time();
            if ( self::acquire( $now, self::KICK_LOCK_OPTION, self::KICK_LOCK_SECONDS ) ) {
                self::send( self::START_ACTION, self::START_PREFIX, $now );
            }
        } catch ( \Throwable $failure ) {
            return;
        }
    }

    /**
     * 接力：這一輪預載結束時還有工作，WP-Cron 又跟不上（YSCachePreload::shouldRelay()），直接派送下一輪。
     * 只有釋放 preload-run.lock 之前持有它的那一輪會呼叫，同一時間只會有一個，所以不經過派送鎖。
     */
    public static function relay(): void {
        try {
            if ( self::enabled() ) {
                self::send( self::START_ACTION, self::START_PREFIX, time() );
            }
        } catch ( \Throwable $failure ) {
            return;
        }
    }

    /** 開始預載的端點：驗證後以 WP-Cron 的身分跑一輪預載；這一輪結束時由 YSCachePreload::run() 決定要不要接力。 */
    public static function handleStart(): void {
        $method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '';
        $post = is_array( $_POST ?? null ) ? $_POST : [];
        if ( $method !== 'POST' || ! self::enabled() || ! self::verify( $post['time'] ?? null, $post['token'] ?? null, time(), true ) ) {
            status_header( 403 );
            wp_die( '', '', [ 'response' => 403 ] );
        }
        // 派送端不等回應就斷線：不要因此半途停下。
        ignore_user_abort( true );
        // 同一時間只讓一個開始預載的請求等待，預載正在跑時不等；上一輪開始不到 60 秒就等到滿 60 秒，維持設定的每分鐘頁數
        // （YSCachePreload::loopbackTurn()，篩選器 ys_cache_preload_start_wait 可以縮短）。
        $turn = YSCachePreload::loopbackTurn( static function ( int $seconds ): void {
            // 等待也算進執行時間的主機（例如 Windows）不要因此中止：同 YSCachePreload::run() 的做法，只在上限太短時放寬。
            $limit = (int) ini_get( 'max_execution_time' );
            if ( $limit > 0 && $limit < 120 + $seconds && function_exists( 'set_time_limit' ) ) {
                @set_time_limit( 120 + $seconds ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 主機以 php_admin_value 鎖住時會警告。
            }
            sleep( $seconds );
        } );
        if ( ! $turn ) {
            wp_die();
        }
        if ( ! defined( 'DOING_CRON' ) ) {
            define( 'DOING_CRON', true );
        }
        YSCachePreload::startedByLoopback();
        YSCachePreload::run();
        wp_die();
    }

    /** WP-Cron 的鎖現在的值（同 wp-cron.php 的 _get_cron_lock()：直接讀資料庫，或外部物件快取的最新值）。 */
    private static function cronLock(): string {
        global $wpdb;
        if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
            $value = wp_cache_get( 'doing_cron', 'transient', true );
        } else {
            $value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_doing_cron' ) );
        }
        return is_string( $value ) || is_int( $value ) || is_float( $value ) ? (string) $value : '';
    }

    /** admin-ajax 端點。 */
    public static function handle(): void {
        $method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '';
        $post = is_array( $_POST ?? null ) ? $_POST : [];
        if ( $method !== 'POST' || ! self::enabled() || ! self::verify( $post['time'] ?? null, $post['token'] ?? null, time() ) ) {
            status_header( 403 );
            wp_die( '', '', [ 'response' => 403 ] );
        }
        self::execute( time() );
        wp_die();
    }

    /**
     * 照 wp-cron.php 的做法執行到期的自有事件：週期事件先重新排程，再刪除這一筆，最後才執行（執行中出錯也不會卡住排程）。
     * DOING_CRON 讓只在 cron／命令列執行的工作（YSCachePreload::run()）照常運作。刪除失敗代表別的程序已經接手這一筆，略過它。
     *
     * @return int 執行了幾個事件
     */
    public static function execute( int $now ): int {
        // 瀏覽器或代理中斷這個請求時不要半途停下。
        ignore_user_abort( true );
        // WP-Cron（wp-cron.php 或另一個補作業）正在跑：不要同時改排程清單，留給它。
        $gmt = microtime( true );
        $held = self::cronLock();
        $timeout = defined( 'WP_CRON_LOCK_TIMEOUT' ) && is_numeric( WP_CRON_LOCK_TIMEOUT ) ? (float) WP_CRON_LOCK_TIMEOUT : (float) self::CRON_LOCK_SECONDS;
        if ( $held !== '' && is_numeric( $held ) && (float) $held + $timeout > $gmt ) {
            return 0;
        }
        $key = sprintf( '%.22F', $gmt );
        set_transient( 'doing_cron', $key );
        if ( ! defined( 'DOING_CRON' ) ) {
            define( 'DOING_CRON', true );
        }
        // 補跑的預載算是 WP-Cron 跟不上時的補救：預載據此判斷 WP-Cron 的間隔（見 YSCachePreload::shouldRelay()）。
        if ( class_exists( YSCachePreload::class ) && method_exists( YSCachePreload::class, 'startedByLoopback' ) ) {
            YSCachePreload::startedByLoopback();
        }
        $started = microtime( true );
        $ran = 0;
        $ours = array_flip( self::hooks() );
        $cron = _get_cron_array();
        try {
            if ( is_array( $cron ) ) {
                ksort( $cron, SORT_NUMERIC );
                foreach ( $cron as $timestamp => $events ) {
                    if ( ! is_int( $timestamp ) || $timestamp > $now || ! is_array( $events ) ) {
                        continue;
                    }
                    foreach ( array_intersect_key( $events, $ours ) as $hook => $keys ) {
                        foreach ( is_array( $keys ) ? $keys : [] as $event ) {
                            // 同 wp-cron.php：鎖被別人接手（執行太久而過期）就停下，不再改排程清單。
                            if ( microtime( true ) - $started > self::RUN_BUDGET || self::cronLock() !== $key ) {
                                break 3;
                            }
                            $args = is_array( $event['args'] ?? null ) ? $event['args'] : [];
                            $schedule = $event['schedule'] ?? false;
                            if ( is_string( $schedule ) && $schedule !== '' ) {
                                wp_reschedule_event( $timestamp, $schedule, $hook, $args, true );
                            }
                            $removed = wp_unschedule_event( $timestamp, $hook, $args, true );
                            if ( $removed === false || is_wp_error( $removed ) ) {
                                continue;
                            }
                            do_action_ref_array( $hook, $args );
                            $ran++;
                        }
                    }
                }
            }
        } finally {
            if ( self::cronLock() === $key ) {
                delete_transient( 'doing_cron' );
            }
        }
        // 真的補跑了才記下（WP-Cron 剛好先跑完、事件被別人先移除時，設定頁仍說還沒有需要過）。
        if ( $ran > 0 ) {
            update_option( self::LAST_OPTION, time(), false );
        }
        return $ran;
    }
}
