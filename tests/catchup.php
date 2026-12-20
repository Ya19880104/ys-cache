<?php
// 排程遲到補作業（YSCacheCatchUp）。WordPress 函式、資料庫與排程清單都是替身。這裡確認：
// - 到期判斷：超過 60 秒才補、只認 YS CACHE 自己的事件、排程清單裡的 version 鍵不影響。
// - 觸發：只有已登入的後台請求；訪客、WP-Cron、補作業請求本身、WP-CLI 都不掛；常數與篩選器能關閉。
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
    }
    final class YSCacheTagIndex {
        public const HOOK = 'ys_cache_tagged_pages';
    }
    final class YSCacheGuard {
        public const HOURLY_HOOK = 'ys_cache_guard_hourly';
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
        unset( $GLOBALS['before_update'] );
    };
    /** 排程清單的一筆事件。 */
    $event = static fn ( string $hook, ?string $schedule = null, array $args = [] ): array => [
        $hook => [ md5( $hook . serialize( $args ) ) => [ 'schedule' => $schedule ?? false, 'args' => $args ] + ( $schedule ? [ 'interval' => 3600 ] : [] ) ],
    ];

    // 自己的事件名稱。
    expect_same( [ 'ys_cache_preload', 'ys_cache_tagged_pages', 'ys_cache_retry_enhance_purge', 'ys_cache_guard_hourly', 'ys_cache_rocket_import_recover', 'ys_cache_prune' ],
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
    CatchUp::maybeDispatch();
    expect_same( 1, count( $GLOBALS['posts'] ), 'The lock allows one dispatch a minute' );

    // 訪客不觸發。
    $reset();
    $GLOBALS['cron'] = [ time() - 600 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ) ];
    $GLOBALS['logged_in'] = false;
    CatchUp::maybeDispatch();
    expect_same( [], $GLOBALS['posts'], 'A visitor never dispatches a catch-up' );
    expect_same( [], $GLOBALS['wpdb']->rows, 'A visitor does not even take the lock' );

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
    expect_same( false, isset( $GLOBALS['actions']['shutdown'] ), 'A front-end request adds nothing at shutdown' );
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
        $now + 600 => $event( 'ys_cache_guard_hourly', 'hourly' ),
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
        'cron_disabled' => false, 'last' => null,
    ], CatchUp::lateness( $now ), 'Per-job lateness, with the 10 minute threshold' );
    $GLOBALS['cron'] = [ $now - 600 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ) ];
    expect_same( false, CatchUp::lateness( $now )['late'], 'Exactly the threshold is not late yet' );
    $GLOBALS['cron'] = [];
    $GLOBALS['options']['ys_cache_catchup_last'] = $now - 30;
    $quiet = CatchUp::lateness( $now );
    expect_same( [ [], 0, false, $now - 30 ], [ $quiet['hooks'], $quiet['worst'], $quiet['late'], $quiet['last'] ], 'Nothing is late, and the last catch-up is reported' );
    $GLOBALS['cron'] = [ $now - 700 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ) ];

    // 以下常數一旦定義就拿不掉。
    define( 'DISABLE_WP_CRON', true );
    $disabled = CatchUp::lateness( $now );
    expect_same( [ 3600, true, false ], [ $disabled['threshold'], $disabled['cron_disabled'], $disabled['late'] ], 'With DISABLE_WP_CRON the threshold is one hour' );
    $GLOBALS['cron'] = [ $now - 3601 => $event( 'ys_cache_preload', 'ys_cache_every_minute' ) ];
    expect_same( true, CatchUp::lateness( $now )['late'], 'Late after an hour' );

    $reset();
    $GLOBALS['actions'] = [];
    define( 'WP_CLI', true );
    CatchUp::register();
    expect_same( false, isset( $GLOBALS['actions']['shutdown'] ), 'WP-CLI does not trigger a catch-up' );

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
