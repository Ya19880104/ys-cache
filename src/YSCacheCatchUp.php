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
 * 關閉：常數 YS_CACHE_CATCHUP 設為 false，或篩選器 ys_cache_catchup_enabled。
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

    public static function register(): void {
        add_action( 'wp_ajax_' . self::ACTION, [ self::class, 'handle' ], 10, 0 );
        // 補作業請求不帶 cookie。
        add_action( 'wp_ajax_nopriv_' . self::ACTION, [ self::class, 'handle' ], 10, 0 );
        // 只有後台請求才掛 shutdown：前台命中與訪客請求完全不增加成本。補作業請求本身、WP-Cron、WP-CLI 都不觸發。
        if ( is_admin() && ! self::ownRequest() && ! ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
            add_action( 'shutdown', [ self::class, 'maybeDispatch' ], 100, 0 );
        }
    }

    /** 這次請求是補作業端點本身。 */
    private static function ownRequest(): bool {
        return isset( $_REQUEST['action'] ) && $_REQUEST['action'] === self::ACTION;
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
    public static function acquire( int $now ): bool {
        global $wpdb;
        $until = (string) ( $now + self::LOCK_SECONDS );
        $created = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            self::LOCK_OPTION,
            $until
        ) );
        if ( $created === 1 ) {
            return true;
        }
        // 直接讀資料庫：物件快取可能是舊的。
        $current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
        if ( ! is_string( $current ) || ! ctype_digit( $current ) || (int) $current > $now ) {
            return false;
        }
        $taken = $wpdb->update( $wpdb->options, [ 'option_value' => $until ], [ 'option_name' => self::LOCK_OPTION, 'option_value' => $current ] ) === 1;
        if ( $taken && function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( self::LOCK_OPTION, 'options' );
        }
        return $taken;
    }

    /** 送出不等待的請求（同 WordPress 核心 spawn_cron() 的做法）。 */
    private static function dispatch( int $now ): void {
        wp_remote_post( admin_url( 'admin-ajax.php' ), [
            'timeout'   => 0.01,
            'blocking'  => false,
            'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
            'body'      => [ 'action' => self::ACTION, 'time' => $now, 'token' => self::token( $now ) ],
        ] );
    }

    public static function token( int $time ): string {
        return hash_hmac( 'sha256', self::TOKEN_PREFIX . $time, wp_salt( 'auth' ) );
    }

    /** 時間必須是純數字，與現在相差不超過 TOKEN_WINDOW 秒，token 吻合。 */
    public static function verify( $time, $token, int $now ): bool {
        if ( ! is_string( $time ) || ! is_string( $token ) || preg_match( '/\A[1-9][0-9]{0,11}\z/', $time ) !== 1 ) {
            return false;
        }
        return abs( $now - (int) $time ) <= self::TOKEN_WINDOW && hash_equals( self::token( (int) $time ), $token );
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
        if ( ! defined( 'DOING_CRON' ) ) {
            define( 'DOING_CRON', true );
        }
        $started = microtime( true );
        $ran = 0;
        $ours = array_flip( self::hooks() );
        $cron = _get_cron_array();
        if ( is_array( $cron ) ) {
            ksort( $cron, SORT_NUMERIC );
            foreach ( $cron as $timestamp => $events ) {
                if ( ! is_int( $timestamp ) || $timestamp > $now || ! is_array( $events ) ) {
                    continue;
                }
                foreach ( array_intersect_key( $events, $ours ) as $hook => $keys ) {
                    foreach ( is_array( $keys ) ? $keys : [] as $event ) {
                        if ( microtime( true ) - $started > self::RUN_BUDGET ) {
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
        update_option( self::LAST_OPTION, time(), false );
        return $ran;
    }
}
