<?php
// 排程遲到補作業（YSCacheCatchUp）。WordPress 函式、資料庫與排程清單都是替身。這裡確認：
// - 到期判斷：超過 60 秒才補、只認 YS CACHE 自己的事件、排程清單裡的 version 鍵不影響。
// - 觸發：每個載入 WordPress 的網頁請求都掛 shutdown；已登入的後台請求看所有自有事件，其他請求（訪客、REST）只看單次事件；
//   WP-Cron、補作業請求本身、預載抓頁面的請求、WP-CLI 都不掛；停用 WP-Cron 時逾時 10 秒就補；常數與篩選器能關閉。
// - 鎖：INSERT IGNORE 加「值相同才更新」；同時兩個請求只有一個派送，鎖到期後可以再搶，被別人先接手時放棄。
// - token：時間格式、前後 120 秒、竄改。
// - 端點：只跑到期的自有事件，週期事件先重新排程再刪除再執行，單次事件刪除；別的程序先接手的事件略過。
// - lateness()：每項工作的逾時秒數與門檻（停用 WP-Cron 時放寬到 1 小時）。
// 常數一旦定義就拿不掉，所以放在最後測。

namespace YangSheep\Cache\Migration {
    final class YSCacheImport {
        public const RECOVERY_EVENT = 'ys_cache_rocket_import_recover';
    }
}

namespace YangSheep\Cache {
    final class YSCachePreload {
        public const HOOK = 'ys_cache_preload';
        public const RUN_SPACING = 60;
        public static array $calls = [];
        /** 上一輪開始到現在還要等幾秒（真的類別讀 preload.json 的 run_at）。 */
        public static int $wait = 0;
        /** 輪不輪得到這個請求（真的類別看開始鎖與 preload-run.lock，tests/preload.php 驗證）。 */
        public static bool $turn = true;
        /** 這次請求是預載抓頁面的請求（真的類別驗證簽章標頭）。 */
        public static bool $preloadRequest = false;

        public static function isPreloadRequest(): bool {
            return self::$preloadRequest;
        }

        public static function loopbackWait( int $now ): int {
            return self::$wait;
        }

        /** 真的類別在等待前後檢查開始鎖、preload-run.lock 與 run_at（tests/preload.php 驗證）；這裡只照 $wait 呼叫等待。 */
        public static function loopbackTurn( callable $sleep ): bool {
            if ( self::$wait > 0 ) {
                $sleep( self::$wait );
            }
            return self::$turn;
        }

        public static function startedByLoopback(): void {
            self::$calls[] = 'loopback';
        }

        public static function run(): void {
            self::$calls[] = 'run';
        }
    }
    final class YSCache {
        public static array $settings = [ 'preload' => true ];

        public static function settings(): array {
            return self::$settings;
        }
    }
    final class YSCacheTagIndex {
        public const HOOK = 'ys_cache_tagged_pages';
    }
    /** 重讀排程清單：這裡的清單只有一份，只看讀不讀得到（真的類別由 tests/cron-list.php 驗證）。 */
    final class YSCacheOptions {
        public static bool $answers = true;

        public static function reload( string $option ): bool {
            return self::$answers;
        }
    }
}

namespace {
    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    define( 'ABSPATH', sys_get_temp_dir() . '/' );

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
        }
    }

    /** 資料庫替身：只有 wp_options 的 option_name／option_value。$GLOBALS['before_update'] 讓測試在「讀到」與「更新」之間插入別人的動作。 */
    final class FakeWpdb {
        public string $options = 'wp_options';
        public array $rows = [];

        public function prepare( string $query, ...$args ): string {
            return $query . "\0" . json_encode( $args );
        }

        public function query( string $prepared ) {
            [ $query, $args ] = explode( "\0", $prepared, 2 );
            $args = json_decode( $args, true );
            if ( strpos( $query, 'INSERT IGNORE' ) !== 0 ) {
                throw new RuntimeException( 'Unexpected query: ' . $query );
            }
            if ( isset( $this->rows[ $args[0] ] ) ) {
                return 0;
            }
            $this->rows[ $args[0] ] = $args[1];
            return 1;
        }

        public function get_var( string $prepared ) {
            [ , $args ] = explode( "\0", $prepared, 2 );
            $args = json_decode( $args, true );
            return $this->rows[ $args[0] ] ?? null;
        }

        public function update( string $table, array $data, array $where ) {
            if ( isset( $GLOBALS['before_update'] ) ) {
                $callback = $GLOBALS['before_update'];
                unset( $GLOBALS['before_update'] );
                $callback( $this );
            }
            if ( ( $this->rows[ $where['option_name'] ] ?? null ) !== $where['option_value'] ) {
                return 0;
            }
            $this->rows[ $where['option_name'] ] = $data['option_value'];
            return 1;
        }
    }

    $GLOBALS['wpdb'] = new FakeWpdb();
    $GLOBALS['options'] = [];
    $GLOBALS['actions'] = [];
    $GLOBALS['filters'] = [];
    $GLOBALS['events'] = [];
    $GLOBALS['posts'] = [];
    $GLOBALS['cron'] = [];
    $GLOBALS['unschedule_fails'] = [];
    $GLOBALS['admin'] = true;
    $GLOBALS['logged_in'] = true;
    $GLOBALS['cron_request'] = false;

    function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): void {
        $GLOBALS['actions'][ $hook ][] = $callback;
    }
    function is_admin(): bool {
        return $GLOBALS['admin'];
    }
    // 能編輯內容的使用者（排入即開始只替他們派送）：預設是已登入的編輯，can_edit 設為 false 是已登入的顧客。
    function current_user_can( string $capability ): bool {
        return $capability === 'edit_posts' && ! empty( $GLOBALS['logged_in'] ) && ( $GLOBALS['can_edit'] ?? true );
    }
    function is_user_logged_in(): bool {
        return $GLOBALS['logged_in'];
    }
    function wp_doing_cron(): bool {
        return $GLOBALS['cron_request'];
    }
    function apply_filters( string $hook, $value ) {
        return isset( $GLOBALS['filters'][ $hook ] ) ? $GLOBALS['filters'][ $hook ]( $value ) : $value;
    }
    function get_option( string $name, $default = false ) {
        return $GLOBALS['options'][ $name ] ?? $default;
    }
    function delete_option( string $name ): bool {
        unset( $GLOBALS['options'][ $name ] );
        return true;
    }
    function update_option( string $name, $value, $autoload = null ): bool {
        $GLOBALS['options'][ $name ] = $value;
        return true;
    }
    function wp_cache_delete( string $key, string $group = '' ): bool {
        return true;
    }
    function wp_salt( string $scheme ): string {
        return 'catchup-fixture-' . $scheme;
    }
    function admin_url( string $path ): string {
        return 'https://example.test/wp-admin/' . $path;
    }
    function wp_remote_post( string $url, array $args ) {
        $GLOBALS['posts'][] = [ $url, $args ];
        return [];
    }
    function _get_cron_array() {
        return $GLOBALS['cron'];
    }
    function wp_reschedule_event( int $timestamp, string $recurrence, string $hook, array $args, bool $wp_error ) {
        $GLOBALS['events'][] = [ 'reschedule', $hook, $recurrence ];
        return true;
    }
    function wp_unschedule_event( int $timestamp, string $hook, array $args, bool $wp_error ) {
        if ( in_array( $hook, $GLOBALS['unschedule_fails'], true ) ) {
            return false;
        }
        $GLOBALS['events'][] = [ 'unschedule', $hook ];
        return true;
    }
    function do_action_ref_array( string $hook, array $args ): void {
        $GLOBALS['events'][] = [ 'run', $hook, $args ];
        // 測試可以在事件跑完後做事（例如讓別人接手 WP-Cron 的鎖）。
        if ( isset( $GLOBALS['after_run'] ) ) {
            ( $GLOBALS['after_run'] )( $hook );
        }
    }
    function is_wp_error( $value ): bool {
        return false;
    }
    function status_header( int $code ): void {
        $GLOBALS['status'] = $code;
    }
    function wp_die( $message = '', $title = '', $args = [] ): void {
        throw new RuntimeException( 'die:' . ( is_array( $args ) ? (int) ( $args['response'] ?? 0 ) : (int) $args ) );
    }
    function __( string $text, string $domain = '' ): string {
        return $text;
    }
    // WP-Cron 的鎖（doing_cron 暫存）存在資料庫替身的 _transient_doing_cron 列，補作業直接讀資料庫比對。
    function set_transient( string $name, $value, int $expiration = 0 ): bool {
        $GLOBALS['wpdb']->rows[ '_transient_' . $name ] = (string) $value;
        return true;
    }
    function delete_transient( string $name ): bool {
        unset( $GLOBALS['wpdb']->rows[ '_transient_' . $name ] );
        return true;
    }

    require dirname( __DIR__ ) . '/src/YSCachePrune.php';
    require dirname( __DIR__ ) . '/src/YSCacheCatchUp.php';

    use YangSheep\Cache\YSCacheCatchUp as CatchUp;

    $now = 1_800_000_000;
    $reset = static function (): void {
        $GLOBALS['wpdb']->rows = [];
        $GLOBALS['options'] = [];
        $GLOBALS['posts'] = [];
        $GLOBALS['events'] = [];
        $GLOBALS['cron'] = [];
        $GLOBALS['unschedule_fails'] = [];
        $GLOBALS['filters'] = [];
        $GLOBALS['admin'] = true;
        $GLOBALS['logged_in'] = true;
        $GLOBALS['cron_request'] = false;
        unset( $GLOBALS['before_update'], $GLOBALS['after_run'], $GLOBALS['can_edit'] );
    };
    /** 排程清單的一筆事件。 */
    $event = static fn ( string $hook, ?string $schedule = null, array $args = [] ): array => [
        $hook => [ md5( $hook . serialize( $args ) ) => [ 'schedule' => $schedule ?? false, 'args' => $args ] + ( $schedule ? [ 'interval' => 3600 ] : [] ) ],
    ];

    // 自己的事件名稱。
    expect_same( [ 'ys_cache_preload', 'ys_cache_tagged_pages', 'ys_cache_retry_enhance_purge', 'ys_cache_rocket_import_recover', 'ys_cache_prune' ],
        CatchUp::hooks(), 'Only the YS CACHE events are handled' );

    // 到期判斷：60 秒門檻與別人的事件。
    $cron = [ $now - 61 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ), $now - 5000 => $event( 'woocommerce_cleanup_sessions', 'twicedaily' ), 'version' => 2 ];
    expect_same( [ 'ys_cache_preload' => 61 ], CatchUp::overdue( $cron, $now ), 'Late events are listed with their age; other plugins and the version key are ignored' );
    expect_same( [], CatchUp::overdue( [ $now => $event( 'ys_cache_preload' ), $now + 5 => $event( 'ys_cache_prune' ) ], $now ), 'Events that are not due yet are not late' );
    expect_same( [], CatchUp::overdue( false, $now ), 'No schedule list is not an error' );
    expect_same( [ 'ys_cache_prune' => 900 ], CatchUp::overdue( [ $now - 900 => $event( 'ys_cache_prune' ), $now - 100 => $event( 'ys_cache_prune', 'hourly' ) ], $now ), 'The oldest event of a hook counts' );

    // 觸發條件：只在超過 60 秒時派送。
    $reset();
    $GLOBALS['cron'] = [ time() - 59 => $event( 'ys_cache_preload' ) ];
    CatchUp::maybeDispatch();
    expect_same( [], $GLOBALS['posts'], 'An event late by less than 60 seconds is left to WP-Cron' );
    $GLOBALS['cron'] = [ time() - 5000 => $event( 'woocommerce_cleanup_sessions' ) ];
    CatchUp::maybeDispatch();
    expect_same( [], $GLOBALS['posts'], 'Late events of other plugins never trigger a catch-up' );
    $GLOBALS['cron'] = [ time() - 61 => $event( 'ys_cache_tagged_pages' ) ];
    CatchUp::maybeDispatch();
    expect_same( 1, count( $GLOBALS['posts'] ), 'A late YS CACHE event is dispatched' );
    [ $url, $args ] = $GLOBALS['posts'][0];
    expect_same( 'https://example.test/wp-admin/admin-ajax.php', $url, 'The request goes to admin-ajax.php' );
    expect_same( false, $args['blocking'], 'The request does not wait' );
    expect_same( 0.01, $args['timeout'], 'The request does not wait for an answer' );
    expect_same( false, $args['sslverify'], 'The loopback does not verify the certificate by default' );
    expect_same( 'ys_cache_catchup', $args['body']['action'], 'The action name' );
    expect_same( true, CatchUp::verify( (string) $args['body']['time'], $args['body']['token'], time() ), 'The dispatched token is valid' );
    expect_same( false, isset( $args['body']['scope'] ), 'An admin request runs every late job' );
    CatchUp::maybeDispatch();
    expect_same( 1, count( $GLOBALS['posts'] ), 'The lock allows one dispatch a minute' );

    // 訪客只補單次事件（有變更等著處理才會排入的工作），週期事件留給 WP-Cron、主機排程與後台。
    $reset();
    $GLOBALS['cron'] = [ time() - 600 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ), time() - 900 => $event( 'ys_cache_prune', 'hourly' ) ];
    $GLOBALS['logged_in'] = false;
    $GLOBALS['admin'] = false;
    CatchUp::maybeDispatch();
    expect_same( [], $GLOBALS['posts'], 'A visitor does not dispatch for late recurring jobs (preload, cleanup)' );
    expect_same( [], $GLOBALS['wpdb']->rows, 'And does not even take the lock' );
    $GLOBALS['cron'][ time() - 61 ] = $event( 'ys_cache_tagged_pages' );
    CatchUp::maybeDispatch();
    expect_same( 1, count( $GLOBALS['posts'] ), 'A visitor dispatches when a job left by a change is late (clearing other pages)' );
    $body = $GLOBALS['posts'][0][1]['body'];
    expect_same( [ 'ys_cache_catchup', 'single' ], [ $body['action'], $body['scope'] ?? null ], 'The same endpoint, limited to jobs left by a change' );
    expect_same( [ true, false ], [ CatchUp::verify( (string) $body['time'], $body['token'], time(), false, true ), CatchUp::verify( (string) $body['time'], $body['token'], time() ) ],
        'The visitor token opens only the single-jobs scope, so dropping scope=single cannot widen it' );
    CatchUp::maybeDispatch();
    expect_same( 1, count( $GLOBALS['posts'] ), 'The lock still allows one dispatch a minute' );
    // 單次與週期事件排在同一個時間：有單次的就算。
    $reset();
    $GLOBALS['logged_in'] = false;
    $GLOBALS['admin'] = false;
    $GLOBALS['cron'] = [ time() - 120 => $event( 'ys_cache_retry_enhance_purge', 'ys_cache_purge_recovery', [ 'ys_cache_purge_recovery' ] ) ];
    $GLOBALS['cron'][ time() - 120 ]['ys_cache_retry_enhance_purge'][ md5( 'retry' ) ] = [ 'schedule' => false, 'args' => [ 'retry' ] ];
    CatchUp::maybeDispatch();
    expect_same( 1, count( $GLOBALS['posts'] ), 'A single retry next to the recurring recovery event counts' );
    expect_same( [ 'ys_cache_retry_enhance_purge' => 120 ], CatchUp::overdue( $GLOBALS['cron'], time(), true ), 'overdue() with singleOnly lists it' );
    expect_same( [], CatchUp::overdue( [ time() - 120 => $event( 'ys_cache_prune', 'hourly' ) ], time(), true ), 'overdue() with singleOnly skips recurring events' );
    // 已登入、不在後台（區塊編輯器或 MCP 走的 REST、前台）：同訪客，只看單次事件；後台的已登入請求看全部。
    $reset();
    $GLOBALS['admin'] = false;
    $GLOBALS['cron'] = [ time() - 600 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ) ];
    CatchUp::maybeDispatch();
    expect_same( [], $GLOBALS['posts'], 'A logged-in REST or front-end request does not dispatch for recurring jobs' );
    $GLOBALS['cron'][ time() - 70 ] = $event( 'ys_cache_tagged_pages' );
    CatchUp::maybeDispatch();
    expect_same( 1, count( $GLOBALS['posts'] ), 'But it does for a job left by a change' );
    $reset();
    $GLOBALS['cron'] = [ time() - 600 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ) ];
    CatchUp::maybeDispatch();
    expect_same( 1, count( $GLOBALS['posts'] ), 'A logged-in admin request dispatches for recurring jobs too' );
    // 未登入的 admin-ajax（前台外掛替訪客送的 AJAX）：is_admin() 是 true，但仍然只看單次事件。
    $reset();
    $GLOBALS['logged_in'] = false;
    $GLOBALS['cron'] = [ time() - 600 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ) ];
    CatchUp::maybeDispatch();
    expect_same( [], $GLOBALS['posts'], 'A visitor admin-ajax request does not dispatch for recurring jobs' );

    // 掛鉤：只有後台請求掛 shutdown。
    $reset();
    $GLOBALS['actions'] = [];
    CatchUp::register();
    expect_same( [ [ CatchUp::class, 'handle' ] ], $GLOBALS['actions']['wp_ajax_ys_cache_catchup'], 'The endpoint is registered for logged-in users' );
    expect_same( [ [ CatchUp::class, 'handle' ] ], $GLOBALS['actions']['wp_ajax_nopriv_ys_cache_catchup'], 'The request carries no cookie, so the nopriv action is registered too' );
    expect_same( [ [ CatchUp::class, 'maybeDispatch' ] ], $GLOBALS['actions']['shutdown'], 'An admin request checks at shutdown' );
    $GLOBALS['actions'] = [];
    $GLOBALS['admin'] = false;
    CatchUp::register();
    expect_same( [ [ CatchUp::class, 'maybeDispatch' ] ], $GLOBALS['actions']['shutdown'], 'A front-end request that reaches WordPress checks at shutdown too' );
    $GLOBALS['actions'] = [];
    YangSheep\Cache\YSCachePreload::$preloadRequest = true;
    CatchUp::register();
    expect_same( false, isset( $GLOBALS['actions']['shutdown'] ), 'A page fetch by preload does not trigger a catch-up' );
    YangSheep\Cache\YSCachePreload::$preloadRequest = false;
    $GLOBALS['admin'] = true;
    $GLOBALS['actions'] = [];
    $GLOBALS['cron_request'] = true;
    CatchUp::register();
    expect_same( false, isset( $GLOBALS['actions']['shutdown'] ), 'WP-Cron does not trigger a catch-up' );
    $GLOBALS['cron_request'] = false;
    $GLOBALS['actions'] = [];
    $_REQUEST['action'] = 'ys_cache_catchup';
    CatchUp::register();
    expect_same( false, isset( $GLOBALS['actions']['shutdown'] ), 'The catch-up request itself does not trigger another one' );
    $_REQUEST['action'] = 'heartbeat';
    $GLOBALS['actions'] = [];
    CatchUp::register();
    expect_same( true, isset( $GLOBALS['actions']['shutdown'] ), 'Heartbeat requests do trigger' );
    unset( $_REQUEST['action'] );

    // 篩選器關閉。
    $reset();
    $GLOBALS['cron'] = [ time() - 600 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ) ];
    $GLOBALS['filters']['ys_cache_catchup_enabled'] = static fn ( $enabled ) => false;
    CatchUp::maybeDispatch();
    expect_same( [], $GLOBALS['posts'], 'The filter turns the catch-up off' );
    $GLOBALS['filters'] = [];

    // 鎖。
    $reset();
    expect_same( true, CatchUp::acquire( $now ), 'The first request takes the lock' );
    expect_same( false, CatchUp::acquire( $now ), 'A second request at the same time does not' );
    expect_same( false, CatchUp::acquire( $now + 59 ), 'The lock holds for 60 seconds' );
    expect_same( [ 'ys_cache_catchup_lock' => (string) ( $now + 60 ) ], $GLOBALS['wpdb']->rows, 'The lock stores its expiry time' );
    expect_same( true, CatchUp::acquire( $now + 60 ), 'An expired lock can be taken again' );
    expect_same( false, CatchUp::acquire( $now + 61 ), 'And holds again' );
    // 鎖到期後兩個請求同時搶：第二個在讀到值之後、更新之前被第一個接手，它的比對交換落空。
    $GLOBALS['wpdb']->rows = [ 'ys_cache_catchup_lock' => (string) $now ];
    $GLOBALS['before_update'] = static function ( FakeWpdb $db ) use ( $now ): void {
        $db->rows['ys_cache_catchup_lock'] = (string) ( $now + 61 );
    };
    expect_same( false, CatchUp::acquire( $now + 1 ), 'A request that lost the compare-and-swap does not dispatch' );
    $GLOBALS['wpdb']->rows = [ 'ys_cache_catchup_lock' => 'not a time' ];
    expect_same( false, CatchUp::acquire( $now ), 'A damaged lock value is left alone' );

    // token。
    $token = CatchUp::token( $now );
    expect_same( 64, strlen( $token ), 'An HMAC SHA-256 token' );
    expect_same( true, CatchUp::verify( (string) $now, $token, $now ), 'Valid token' );
    expect_same( true, CatchUp::verify( (string) $now, $token, $now + 120 ), 'Valid for 120 seconds after' );
    expect_same( true, CatchUp::verify( (string) $now, $token, $now - 120 ), 'Valid for 120 seconds before' );
    expect_same( false, CatchUp::verify( (string) $now, $token, $now + 121 ), 'Expired' );
    expect_same( false, CatchUp::verify( (string) $now, $token, $now - 121 ), 'From the future' );
    expect_same( false, CatchUp::verify( (string) $now, substr( $token, 0, 63 ) . ( $token[63] === 'a' ? 'b' : 'a' ), $now ), 'Altered token' );
    expect_same( false, CatchUp::verify( (string) ( $now + 1 ), $token, $now ), 'The time is part of the signature' );
    expect_same( false, CatchUp::verify( (string) $now, strtoupper( $token ), $now ), 'Token case matters' );
    foreach ( [ ' ' . $now, $now . ' ', '0' . $now, '1e9', '-' . $now, $now . '.0', '', '0x10', (string) $now . "\n" ] as $time ) {
        expect_same( false, CatchUp::verify( $time, CatchUp::token( (int) $time ), $now ), 'Bad time format ' . var_export( $time, true ) );
    }
    expect_same( false, CatchUp::verify( $now, $token, $now ), 'The time must arrive as a string' );
    expect_same( false, CatchUp::verify( (string) $now, [ $token ], $now ), 'The token must be a string' );
    expect_same( false, CatchUp::verify( null, null, $now ), 'Missing values' );

    // 端點執行：只跑到期的自有事件。
    $reset();
    $past = $now - 300;
    $GLOBALS['cron'] = [
        $past + 10 => $event( 'ys_cache_tagged_pages' ),
        $past      => $event( 'ys_cache_preload', 'ys_cache_every_minute' ) + $event( 'woocommerce_scheduled_sales', 'daily' ),
        $now + 600 => $event( 'ys_cache_prune', 'hourly' ),
        'version'  => 2,
    ];
    expect_same( 2, CatchUp::execute( $now ), 'Two due events of YS CACHE run' );
    expect_same( [
        [ 'reschedule', 'ys_cache_preload', 'ys_cache_every_minute' ],
        [ 'unschedule', 'ys_cache_preload' ],
        [ 'run', 'ys_cache_preload', [] ],
        [ 'unschedule', 'ys_cache_tagged_pages' ],
        [ 'run', 'ys_cache_tagged_pages', [] ],
    ], $GLOBALS['events'], 'A recurring event is rescheduled first, then removed, then run; a single event is removed and run; the oldest runs first; other plugins and future events are untouched' );
    expect_same( true, defined( 'DOING_CRON' ) && DOING_CRON, 'The endpoint runs as WP-Cron so preload accepts it' );
    expect_same( true, is_int( $GLOBALS['options']['ys_cache_catchup_last'] ), 'The time of the catch-up is recorded' );
    // 單次事件的參數原樣帶過去；別的程序先接手的事件略過。
    $GLOBALS['events'] = [];
    $GLOBALS['unschedule_fails'] = [ 'ys_cache_retry_enhance_purge' ];
    $GLOBALS['cron'] = [ $past => $event( 'ys_cache_retry_enhance_purge', null, [ 'retry' ] ) + $event( 'ys_cache_prune', 'hourly' ) ];
    expect_same( 1, CatchUp::execute( $now ), 'An event that another process already took is skipped' );
    expect_same( [ [ 'reschedule', 'ys_cache_prune', 'hourly' ], [ 'unschedule', 'ys_cache_prune' ], [ 'run', 'ys_cache_prune', [] ] ], $GLOBALS['events'], 'Only the event still pending runs' );

    // 端點：驗證。
    $reset();
    $GLOBALS['cron'] = [ $past => $event( 'ys_cache_tagged_pages' ) ];
    $call = static function () {
        try {
            CatchUp::handle();
        } catch ( RuntimeException $stop ) {
            return $stop->getMessage();
        }
        return 'returned';
    };
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [ 'time' => (string) time(), 'token' => CatchUp::token( time() ) ];
    expect_same( 'die:403', $call(), 'GET is refused' );
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = [ 'time' => (string) time(), 'token' => 'forged' ];
    expect_same( 'die:403', $call(), 'A forged token is refused' );
    $_POST = [ 'time' => (string) ( time() - 500 ), 'token' => CatchUp::token( time() - 500 ) ];
    expect_same( 'die:403', $call(), 'An old request is refused' );
    $_POST = [];
    expect_same( 'die:403', $call(), 'A request without values is refused' );
    expect_same( [], $GLOBALS['events'], 'Nothing ran for refused requests' );
    $_POST = [ 'time' => (string) time(), 'token' => CatchUp::token( time() ) ];
    $GLOBALS['cron'] = [ time() - 300 => $event( 'ys_cache_tagged_pages' ) ];
    expect_same( 'die:0', $call(), 'A signed request ends normally' );
    expect_same( [ [ 'unschedule', 'ys_cache_tagged_pages' ], [ 'run', 'ys_cache_tagged_pages', [] ] ], $GLOBALS['events'], 'A signed request runs the due events' );
    // 訪客派送的請求（scope=single）：只跑單次事件，週期事件（預載、每小時清理）留著；簽章要是這個範圍的。
    $GLOBALS['events'] = [];
    $GLOBALS['cron'] = [ time() - 300 => $event( 'ys_cache_tagged_pages' ) + $event( 'ys_cache_preload', 'ys_cache_every_minute' ) + $event( 'ys_cache_prune', 'hourly' ) ];
    $_POST = [ 'time' => (string) time(), 'token' => CatchUp::token( time(), true ), 'scope' => 'single' ];
    expect_same( 'die:0', $call(), 'A signed single-jobs request ends normally' );
    expect_same( [ [ 'unschedule', 'ys_cache_tagged_pages' ], [ 'run', 'ys_cache_tagged_pages', [] ] ], $GLOBALS['events'], 'It runs only the job left by a change' );
    $GLOBALS['events'] = [];
    $_POST = [ 'time' => (string) time(), 'token' => CatchUp::token( time(), true ) ];
    expect_same( [ 'die:403', [] ], [ $call(), $GLOBALS['events'] ], 'A single-jobs token without its scope is refused' );
    $_POST = [ 'time' => (string) time(), 'token' => CatchUp::token( time() ), 'scope' => 'single' ];
    $GLOBALS['cron'] = [ time() - 300 => $event( 'ys_cache_prune', 'hourly' ) ];
    expect_same( [ 'die:403', [] ], [ $call(), $GLOBALS['events'] ], 'An admin token sent with scope=single is refused too' );
    expect_same( 0, CatchUp::execute( time(), true ), 'execute() with singleOnly leaves recurring jobs' );
    $_POST = [ 'time' => (string) time(), 'token' => CatchUp::token( time() ) ];
    $GLOBALS['filters']['ys_cache_catchup_enabled'] = static fn ( $enabled ) => false;
    $GLOBALS['events'] = [];
    expect_same( 'die:403', $call(), 'The kill switch stops the endpoint too' );
    expect_same( [], $GLOBALS['events'], 'Nothing ran with the kill switch' );
    $GLOBALS['filters'] = [];

    // lateness()：每項工作的逾時、門檻、最近一次補作業。
    $reset();
    $GLOBALS['cron'] = [ $now - 700 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ), $now - 90 => $event( 'ys_cache_tagged_pages' ), $now - 9000 => $event( 'other_plugin_hook' ) ];
    expect_same( [
        'hooks' => [ 'ys_cache_preload' => 700, 'ys_cache_tagged_pages' => 90 ], 'worst' => 700, 'threshold' => 600, 'late' => true,
        'cron_disabled' => false, 'last' => null, 'catchup' => true,
    ], CatchUp::lateness( $now ), 'Per-job lateness, with the 10 minute threshold' );
    $GLOBALS['cron'] = [ $now - 600 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ) ];
    expect_same( false, CatchUp::lateness( $now )['late'], 'Exactly the threshold is not late yet' );
    $GLOBALS['cron'] = [];
    $GLOBALS['options']['ys_cache_catchup_last'] = $now - 30;
    $quiet = CatchUp::lateness( $now );
    expect_same( [ [], 0, false, $now - 30 ], [ $quiet['hooks'], $quiet['worst'], $quiet['late'], $quiet['last'] ], 'Nothing is late, and the last catch-up is reported' );
    $GLOBALS['filters']['ys_cache_catchup_enabled'] = static fn ( $enabled ) => false;
    expect_same( false, CatchUp::lateness( $now )['catchup'], 'The status says that the catch-up is off' );
    unset( $GLOBALS['filters']['ys_cache_catchup_enabled'] );
    $GLOBALS['cron'] = [ $now - 700 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ) ];

    // WP-Cron 的鎖：wp-cron.php 正在跑（鎖在 60 秒內）時不補；過期的鎖接手；補完刪掉自己的鎖，別人接手的鎖不動。
    $reset();
    $GLOBALS['cron'] = [ $past => $event( 'ys_cache_tagged_pages' ) ];
    $GLOBALS['wpdb']->rows['_transient_doing_cron'] = sprintf( '%.22F', microtime( true ) - 10 );
    expect_same( [ 0, [] ], [ CatchUp::execute( $now ), $GLOBALS['events'] ], 'WP-Cron is running: leave the events to it' );
    expect_same( true, isset( $GLOBALS['wpdb']->rows['_transient_doing_cron'] ), 'The lock of WP-Cron is left alone' );
    $GLOBALS['wpdb']->rows['_transient_doing_cron'] = sprintf( '%.22F', microtime( true ) - 61 );
    expect_same( 1, CatchUp::execute( $now ), 'An expired lock of WP-Cron is taken over' );
    expect_same( false, isset( $GLOBALS['wpdb']->rows['_transient_doing_cron'] ), 'The catch-up removes its own lock when done' );
    // 拿到鎖之後讀不到排程清單：這次不做，鎖也放掉，下一次再來。
    $reset();
    $GLOBALS['cron'] = [ $past => $event( 'ys_cache_tagged_pages' ) ];
    \YangSheep\Cache\YSCacheOptions::$answers = false;
    expect_same( [ 0, [], [] ], [ CatchUp::execute( $now ), $GLOBALS['events'], $GLOBALS['wpdb']->rows ], 'Nothing runs while the list cannot be read, and no lock is left' );
    \YangSheep\Cache\YSCacheOptions::$answers = true;
    // 執行中鎖被別人接手（這一輪跑太久）：停下，不再改排程清單，也不刪別人的鎖。
    $reset();
    $GLOBALS['cron'] = [ $past => $event( 'ys_cache_tagged_pages' ) + $event( 'ys_cache_prune', 'hourly' ) ];
    $GLOBALS['after_run'] = static function (): void {
        $GLOBALS['wpdb']->rows['_transient_doing_cron'] = sprintf( '%.22F', microtime( true ) );
    };
    expect_same( 1, CatchUp::execute( $now ), 'Stop once another runner takes over the lock of WP-Cron' );
    expect_same( [ [ 'unschedule', 'ys_cache_tagged_pages' ], [ 'run', 'ys_cache_tagged_pages', [] ] ], $GLOBALS['events'],
        'The second event is neither rescheduled, removed nor run' );
    expect_same( true, isset( $GLOBALS['wpdb']->rows['_transient_doing_cron'] ), 'The lock of the other runner is left alone' );
    // 補跑的預載算迴路請求開始的（不算進 WP-Cron 的間隔）。
    $reset();
    \YangSheep\Cache\YSCachePreload::$calls = [];
    $GLOBALS['cron'] = [ $past => $event( 'ys_cache_preload', 'ys_cache_minute' ) ];
    CatchUp::execute( $now );
    expect_same( [ 'loopback' ], \YangSheep\Cache\YSCachePreload::$calls, 'A preload run by the catch-up counts as started by a loopback request' );

    // 排入即開始：已登入、預載開著、30 秒內沒有派送過才送；送到開始預載的端點，token 與補作業的不能互換。
    $reset();
    CatchUp::kick();
    expect_same( 1, count( $GLOBALS['posts'] ), 'A logged-in user who queued pages starts preloading' );
    [ $url, $args ] = $GLOBALS['posts'][0];
    expect_same( [ 'https://example.test/wp-admin/admin-ajax.php', 'ys_cache_preload_start', false, 0.01 ], [ $url, $args['body']['action'], $args['blocking'], $args['timeout'] ],
        'The start request goes to admin-ajax.php without waiting' );
    $startTime = (string) $args['body']['time'];
    expect_same( [ true, false ], [ CatchUp::verify( $startTime, $args['body']['token'], time(), true ), CatchUp::verify( $startTime, $args['body']['token'], time() ) ],
        'The start token only opens the start endpoint' );
    expect_same( false, CatchUp::verify( $startTime, CatchUp::token( (int) $startTime ), time(), true ), 'The catch-up token does not open the start endpoint' );
    CatchUp::kick();
    expect_same( 1, count( $GLOBALS['posts'] ), 'At most one start request every 30 seconds' );
    expect_same( (string) ( (int) $GLOBALS['wpdb']->rows['ys_cache_preload_kick_lock'] - time() <= 30 ), '1', 'The start lock lasts 30 seconds' );
    expect_same( false, isset( $GLOBALS['wpdb']->rows['ys_cache_catchup_lock'] ), 'The start lock is separate from the catch-up lock' );
    $reset();
    $GLOBALS['logged_in'] = false;
    CatchUp::kick();
    expect_same( [ [], [] ], [ $GLOBALS['posts'], $GLOBALS['wpdb']->rows ], 'A visitor whose order or comment purged pages does not start preloading' );
    $reset();
    $GLOBALS['can_edit'] = false;
    CatchUp::kick();
    expect_same( [ [], [] ], [ $GLOBALS['posts'], $GLOBALS['wpdb']->rows ], 'A logged-in customer whose order purged pages does not start preloading' );
    $reset();
    \YangSheep\Cache\YSCache::$settings['preload'] = false;
    CatchUp::kick();
    \YangSheep\Cache\YSCache::$settings['preload'] = true;
    expect_same( [], $GLOBALS['posts'], 'Nothing starts while preloading is off' );
    $reset();
    $GLOBALS['filters']['ys_cache_catchup_enabled'] = static fn ( $enabled ) => false;
    CatchUp::kick();
    CatchUp::relay();
    expect_same( [], $GLOBALS['posts'], 'The kill switch also stops starting and relaying' );
    $GLOBALS['filters'] = [];

    // 接力：不經過派送鎖（只有持有 preload-run.lock 的那一輪會接力）。
    $reset();
    $GLOBALS['wpdb']->rows['ys_cache_preload_kick_lock'] = (string) ( time() + 30 );
    CatchUp::relay();
    CatchUp::relay();
    expect_same( [ 2, 'ys_cache_preload_start' ], [ count( $GLOBALS['posts'] ), $GLOBALS['posts'][0][1]['body']['action'] ], 'A relay is sent even while the start lock is held' );

    // 開始預載的端點：POST、開始預載的 token；以 WP-Cron 的身分、標成迴路請求開始，跑一輪預載。
    $start = static function () {
        try {
            CatchUp::handleStart();
        } catch ( RuntimeException $stop ) {
            return $stop->getMessage();
        }
        return 'returned';
    };
    $reset();
    \YangSheep\Cache\YSCachePreload::$calls = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [ 'time' => (string) time(), 'token' => CatchUp::startToken( time() ) ];
    expect_same( 'die:403', $start(), 'GET is refused by the start endpoint' );
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = [ 'time' => (string) time(), 'token' => CatchUp::token( time() ) ];
    expect_same( 'die:403', $start(), 'The catch-up token is refused by the start endpoint' );
    $_POST = [ 'time' => (string) ( time() - 500 ), 'token' => CatchUp::startToken( time() - 500 ) ];
    expect_same( 'die:403', $start(), 'An old start request is refused' );
    expect_same( [], \YangSheep\Cache\YSCachePreload::$calls, 'Nothing ran for refused start requests' );
    $_POST = [ 'time' => (string) time(), 'token' => CatchUp::startToken( time() ) ];
    $before = microtime( true );
    expect_same( 'die:0', $start(), 'A signed start request ends normally' );
    expect_same( [ [ 'loopback', 'run' ], true ], [ \YangSheep\Cache\YSCachePreload::$calls, microtime( true ) - $before < 0.9 ],
        'A signed start request runs one preload round at once, marked as started by a loopback' );
    // 上一輪開始不到 60 秒：等到滿 60 秒才開始。這裡要等 1 秒，端點真的等了一秒才跑。
    \YangSheep\Cache\YSCachePreload::$wait = 1;
    \YangSheep\Cache\YSCachePreload::$calls = [];
    $before = microtime( true );
    $start();
    expect_same( [ [ 'loopback', 'run' ], true ], [ \YangSheep\Cache\YSCachePreload::$calls, microtime( true ) - $before >= 0.9 ], 'The start endpoint really waits before the run' );
    \YangSheep\Cache\YSCachePreload::$wait = 0;
    // 輪不到這個請求（另一個開始預載的請求在等，或預載正在跑）：正常結束，不跑預載。
    \YangSheep\Cache\YSCachePreload::$turn = false;
    \YangSheep\Cache\YSCachePreload::$calls = [];
    expect_same( [ 'die:0', [] ], [ $start(), \YangSheep\Cache\YSCachePreload::$calls ], 'A start request that does not get the turn ends without running preload' );
    \YangSheep\Cache\YSCachePreload::$turn = true;
    $_POST = [];

    // 沒有事件可補（WP-Cron 剛好先跑完）：不記下補作業的時間，設定頁仍說還沒有需要過。
    $reset();
    $GLOBALS['cron'] = [ $now + 600 => $event( 'ys_cache_prune', 'hourly' ) ];
    expect_same( [ 0, false ], [ CatchUp::execute( $now ), isset( $GLOBALS['options']['ys_cache_catchup_last'] ) ], 'Nothing ran, so the time of the last catch-up stays as it was' );
    expect_same( true, CatchUp::lateness( $now )['catchup'], 'The status says that the catch-up is on' );

    // 停用外掛：刪掉補作業與開始預載的鎖和紀錄，其他選項不動；外掛主檔的停用鉤子呼叫它。
    $GLOBALS['options'] = [ 'ys_cache_catchup_lock' => 1, 'ys_cache_preload_kick_lock' => 2, 'ys_cache_catchup_last' => 3, 'other' => 4 ];
    CatchUp::deactivate();
    expect_same( [ 'other' => 4 ], $GLOBALS['options'], 'Deactivation removes the catch-up and start locks and the last catch-up time' );
    expect_same( 1, preg_match( '~register_deactivation_hook\( __FILE__, static function \(\): void \{[^}]*YSCacheCatchUp::deactivate\(\);~', (string) file_get_contents( dirname( __DIR__ ) . '/ys-cache.php' ) ),
        'The deactivation hook calls it' );

    // 以下常數一旦定義就拿不掉。
    // 網站把 WP_CRON_LOCK_TIMEOUT 改長（例如 300 秒）：90 秒前的鎖仍是 wp-cron.php 正在跑，不接手；超過才接手。
    $reset();
    define( 'WP_CRON_LOCK_TIMEOUT', 300 );
    $GLOBALS['cron'] = [ $past => $event( 'ys_cache_tagged_pages' ) ];
    $GLOBALS['wpdb']->rows['_transient_doing_cron'] = sprintf( '%.22F', microtime( true ) - 90 );
    expect_same( [ 0, [] ], [ CatchUp::execute( $now ), $GLOBALS['events'] ], 'A longer WP_CRON_LOCK_TIMEOUT keeps a 90-second-old lock fresh' );
    $GLOBALS['wpdb']->rows['_transient_doing_cron'] = sprintf( '%.22F', microtime( true ) - 301 );
    expect_same( 1, CatchUp::execute( $now ), 'The lock expires after WP_CRON_LOCK_TIMEOUT' );

    // 停用 WP-Cron 之前：60 秒門檻。
    expect_same( 60, CatchUp::lateSeconds(), 'With WP-Cron on, a job is caught up after 60 seconds' );
    define( 'DISABLE_WP_CRON', true );
    $disabled = CatchUp::lateness( $now );
    expect_same( [ 3600, true, false ], [ $disabled['threshold'], $disabled['cron_disabled'], $disabled['late'] ], 'With DISABLE_WP_CRON the threshold is one hour' );
    $GLOBALS['cron'] = [ $now - 3601 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ) ];
    expect_same( true, CatchUp::lateness( $now )['late'], 'Late after an hour' );
    // 停用 WP-Cron：只剩主機排程（常見每 15 分鐘），逾時 10 秒就補，訪客的請求也算。
    expect_same( 10, CatchUp::lateSeconds(), 'With DISABLE_WP_CRON, a job is caught up after 10 seconds' );
    $reset();
    $GLOBALS['logged_in'] = false;
    $GLOBALS['admin'] = false;
    $GLOBALS['cron'] = [ time() - 9 => $event( 'ys_cache_tagged_pages' ) ];
    CatchUp::maybeDispatch();
    expect_same( [], $GLOBALS['posts'], 'Late by 9 seconds is not caught up yet' );
    $GLOBALS['cron'] = [ time() - 11 => $event( 'ys_cache_tagged_pages' ) ];
    CatchUp::maybeDispatch();
    expect_same( 1, count( $GLOBALS['posts'] ), 'Late by 11 seconds: a visitor request starts the job instead of waiting for the server cron' );

    $reset();
    $GLOBALS['actions'] = [];
    define( 'WP_CLI', true );
    CatchUp::register();
    expect_same( false, isset( $GLOBALS['actions']['shutdown'] ), 'WP-CLI does not trigger a catch-up' );
    CatchUp::kick();
    expect_same( [], $GLOBALS['posts'], 'WP-CLI does not send a start request' );

    $reset();
    define( 'YS_CACHE_CATCHUP', false );
    $GLOBALS['cron'] = [ time() - 600 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ) ];
    CatchUp::maybeDispatch();
    expect_same( [], $GLOBALS['posts'], 'YS_CACHE_CATCHUP = false turns the catch-up off' );
    expect_same( [], $GLOBALS['wpdb']->rows, 'Turned off means not even the lock' );
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = [ 'time' => (string) time(), 'token' => CatchUp::token( time() ) ];
    expect_same( 'die:403', $call(), 'The constant stops the endpoint too' );

    echo "Catch-up tests passed.\n";
}
