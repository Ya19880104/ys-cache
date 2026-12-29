<?php
// WordPress 的排程清單：所有外掛的排程存在同一個設定裡，每個程序只讀一次，寫的時候把手上的整份寫回去。替身照核心的做法：資料庫一份，
// 每個程序手上一份，有外部物件快取時再加共用的一份。這裡確認別的請求在下列期間排入或取消的工作（例如編輯者排程的文章）都還算數：
// - WP-Cron 或 WP-CLI 執行 YS CACHE 的工作期間（預載一輪最多 40 秒），之後同一個程序還有別的外掛的工作要處理。
// - 補作業的端點依序執行自己的工作期間；別的程序先接手的工作不再執行一次。
// - 開始預載的端點等待與執行期間，之後這個請求又寫了排程清單。
// - 請求開始之後、YS CACHE 排入自己的清除工作之前，以及它取消自己的工作（停用外掛、關閉自動清除）之前。
// 重新讀取時資料庫剛好沒有回應，寫的那一刻又好了：WordPress 把讀不到當成沒有任何排程，那一次寫入不能讓整個網站的排程只剩一項。

namespace YangSheep\Cache\Migration {
    final class YSCacheImport {
        public const RECOVERY_EVENT = 'ys_cache_rocket_import_recover';
    }
}

namespace YangSheep\Cache {
    final class YSCachePreload {
        public const HOOK = 'ys_cache_preload';
        public static bool $turn = true;
        /** @var ?callable 等待期間發生的事。 */
        public static $waiting = null;
        /** @var ?callable 這一輪期間發生的事。 */
        public static $running = null;

        public static function isPreloadRequest(): bool {
            return false;
        }

        public static function loopbackTurn( callable $sleep ): bool {
            ( self::$waiting )();
            return self::$turn;
        }

        public static function startedByLoopback(): void {}

        /** 真的 run() 在提前快取不能用時取消自己的排程，這也會寫排程清單。 */
        public static function run(): void {
            wp_clear_scheduled_hook( self::HOOK );
            ( self::$running )();
        }
    }
    final class YSCache {
        public static function settings( bool $refresh = false ): array {
            return [ 'enabled' => true, 'auto_purge' => true, 'preload' => true ];
        }

        public static bool $local = true;

        public static function usesLocalHtml( array $settings ): bool {
            return self::$local;
        }

        public static function delegatesToCloud( array $settings ): bool {
            return false;
        }
    }
    /** 資料庫沒有回應時，核心每一個查詢都等好幾秒（$GLOBALS['wait']）：時鐘往前走，測試不必真的等。 */
    function microtime( bool $float = false ): float {
        return \microtime( true ) + $GLOBALS['clock'];
    }

    final class YSCacheStorage {
        public static string $directory = '';

        public static function location(): string {
            return self::$directory;
        }

        public static function commandLine(): bool {
            return false;
        }
    }
}

namespace YangSheep\Cache\Database {
    final class YSCacheSettingsRepo {
        public static function readPurgeRecord( string $name ): array {
            return [ 'change' => 'fixture', 'next_run' => time() + 45 ];
        }

        public static function changePurgeRecord( string $name, array $from, ?array $to ): bool {
            return true;
        }
    }
}

namespace {
    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    define( 'ABSPATH', sys_get_temp_dir() . '/' );
    define( 'ARRAY_A', 'ARRAY_A' );

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
        }
    }

    // 資料庫（option_name => [ 值, 自動載入 ]）、外部物件快取、這個程序手上的快取。
    $GLOBALS['database'] = [];
    $GLOBALS['shared'] = [];
    $GLOBALS['local'] = [];
    $GLOBALS['persistent'] = $GLOBALS['evicts'] = false;
    $GLOBALS['hooks'] = [];
    // 接下來幾次查詢資料庫沒有回應（寫入時已經恢復）。
    $GLOBALS['unanswered'] = 0;
    // 接下來幾次寫入沒有寫進去。
    $GLOBALS['unwritten'] = 0;
    // 問過、寫過幾次沒有得到回應，每一次等幾秒，總共等了多久；問了幾次。
    $GLOBALS['misses'] = $GLOBALS['wait'] = $GLOBALS['clock'] = $GLOBALS['asked'] = 0;

    /** 這一次查詢有沒有得到回應。 */
    function database_answers( string $kind = 'unanswered' ): bool {
        $GLOBALS['asked']++;
        if ( $GLOBALS[ $kind ] <= 0 ) {
            return true;
        }
        $GLOBALS[ $kind ]--;
        $GLOBALS['misses']++;
        $GLOBALS['clock'] += $GLOBALS['wait'];
        return false;
    }

    /** 別的請求：從空的程序快取開始，結束後回到原本的程序。$GLOBALS['evicts'] 時，外部物件快取接著因為滿了而擠掉共用的選項。 */
    function another_request( callable $does ): void {
        $mine = $GLOBALS['local'];
        $GLOBALS['local'] = [];
        $does();
        $GLOBALS['local'] = $mine;
        if ( $GLOBALS['evicts'] ) {
            unset( $GLOBALS['shared']['alloptions'], $GLOBALS['shared']['notoptions'], $GLOBALS['shared']['cron'] );
        }
    }

    function wp_using_ext_object_cache(): bool {
        return $GLOBALS['persistent'];
    }
    function wp_cache_get( string $key, string $group = '', bool $force = false ) {
        if ( $GLOBALS['persistent'] && ( $force || ! isset( $GLOBALS['local'][ $key ] ) ) ) {
            // 同 Redis Object Cache：共用的那一份不在時回傳 false，但手上原有的不丟掉，下一次一般讀取拿到的還是它。
            if ( ! isset( $GLOBALS['shared'][ $key ] ) ) {
                return false;
            }
            $GLOBALS['local'][ $key ] = $GLOBALS['shared'][ $key ];
        }
        return $GLOBALS['local'][ $key ] ?? false;
    }
    function wp_cache_set( string $key, $value, string $group = '' ): bool {
        $GLOBALS['local'][ $key ] = $value;
        if ( $GLOBALS['persistent'] ) {
            $GLOBALS['shared'][ $key ] = $value;
        }
        return true;
    }
    function wp_cache_add( string $key, $value, string $group = '' ): bool {
        return wp_cache_get( $key, $group ) === false && wp_cache_set( $key, $value, $group );
    }
    function wp_cache_delete( string $key, string $group = '' ): bool {
        unset( $GLOBALS['local'][ $key ], $GLOBALS['shared'][ $key ] );
        return true;
    }
    function wp_load_alloptions( bool $force = false ): array {
        $all = wp_cache_get( 'alloptions', 'options', $force );
        if ( ! $all ) {
            // 同核心：整批的查詢沒有結果時再試一次，兩次都沒有就當成空的。
            $all = database_answers() || database_answers()
                ? array_map( static fn ( array $row ) => $row[0], array_filter( $GLOBALS['database'], static fn ( array $row ): bool => $row[1] ) ) : [];
            wp_cache_add( 'alloptions', $all, 'options' );
        }
        return $all;
    }
    /** 資料庫與物件快取裡存的是字串。 */
    function maybe_unserialize( $value ) {
        return is_string( $value ) && str_starts_with( $value, 'a:' ) ? unserialize( $value ) : $value;
    }
    function get_option( string $name, $default = false ) {
        $all = wp_load_alloptions();
        if ( isset( $all[ $name ] ) ) {
            return maybe_unserialize( $all[ $name ] );
        }
        $missing = wp_cache_get( 'notoptions', 'options' ) ?: [];
        if ( isset( $missing[ $name ] ) ) {
            return $default;
        }
        $value = wp_cache_get( $name, 'options' );
        if ( $value === false ) {
            if ( ! database_answers() || ! isset( $GLOBALS['database'][ $name ] ) ) {
                // 同核心：讀不到和沒有這個選項分不出來。
                wp_cache_set( 'notoptions', $missing + [ $name => true ], 'options' );
                return $default;
            }
            $value = $GLOBALS['database'][ $name ][0];
            wp_cache_set( $name, $value, 'options' );
        }
        return maybe_unserialize( $value );
    }
    function update_option( string $name, $value, $autoload = null ): bool {
        if ( get_option( $name ) === $value ) {
            return false;
        }
        // 同核心：沒有寫進去時，物件快取裡的都不動。
        if ( ! database_answers( 'unwritten' ) ) {
            return false;
        }
        $missing = wp_cache_get( 'notoptions', 'options' );
        if ( isset( $missing[ $name ] ) ) {
            unset( $missing[ $name ] );
            wp_cache_set( 'notoptions', $missing, 'options' );
        }
        $value = is_array( $value ) ? serialize( $value ) : $value;
        $loaded = $GLOBALS['database'][ $name ][1] ?? false;
        $GLOBALS['database'][ $name ] = [ $value, $loaded ];
        if ( $loaded ) {
            $all = wp_load_alloptions( true );
            $all[ $name ] = $value;
            wp_cache_set( 'alloptions', $all, 'options' );
        } else {
            wp_cache_set( $name, $value, 'options' );
        }
        return true;
    }
    function delete_option( string $name ): bool {
        $GLOBALS['deleted'][] = $name;
        return true;
    }
    /** WP-Cron 的鎖：有外部物件快取時存在那裡，沒有時在資料庫。 */
    function set_transient( string $name, $value ): bool {
        return $GLOBALS['persistent'] ? wp_cache_set( $name, $value, 'transient' ) : update_option( '_transient_' . $name, $value );
    }
    function delete_transient( string $name ): bool {
        unset( $GLOBALS['database'][ '_transient_' . $name ] );
        return wp_cache_delete( $GLOBALS['persistent'] ? $name : '_transient_' . $name );
    }

    function _get_cron_array(): array {
        return get_option( 'cron', [] );
    }
    function _set_cron_array( array $cron ): bool {
        ksort( $cron );
        return update_option( 'cron', $cron );
    }
    function wp_next_scheduled( string $hook, array $args = [] ) {
        foreach ( _get_cron_array() as $time => $events ) {
            if ( isset( $events[ $hook ][ md5( serialize( $args ) ) ] ) ) {
                return $time;
            }
        }
        return false;
    }
    function wp_schedule_event( int $time, string $recurrence, string $hook, array $args = [] ): bool {
        $cron = _get_cron_array();
        $cron[ $time ][ $hook ][ md5( serialize( $args ) ) ] = [ 'schedule' => $recurrence === '' ? false : $recurrence, 'args' => $args, 'interval' => 3600 ];
        return _set_cron_array( $cron );
    }
    function wp_schedule_single_event( int $time, string $hook, array $args = [] ): bool {
        return wp_schedule_event( $time, '', $hook, $args );
    }
    function wp_reschedule_event( int $time, string $recurrence, string $hook, array $args = [], bool $wp_error = false ): bool {
        return wp_schedule_event( time() + 3600, $recurrence, $hook, $args );
    }
    function wp_unschedule_event( int $time, string $hook, array $args = [], bool $wp_error = false ): bool {
        $cron = _get_cron_array();
        unset( $cron[ $time ][ $hook ][ md5( serialize( $args ) ) ] );
        if ( empty( $cron[ $time ][ $hook ] ) ) {
            unset( $cron[ $time ][ $hook ] );
        }
        if ( empty( $cron[ $time ] ) ) {
            unset( $cron[ $time ] );
        }
        return _set_cron_array( $cron );
    }
    function wp_clear_scheduled_hook( string $hook, array $args = [] ): void {
        while ( $time = wp_next_scheduled( $hook, $args ) ) {
            wp_unschedule_event( $time, $hook, $args );
        }
    }
    function wp_unschedule_hook( string $hook ): bool {
        $cron = _get_cron_array();
        foreach ( $cron as $time => $events ) {
            unset( $cron[ $time ][ $hook ] );
        }
        return _set_cron_array( array_filter( $cron ) );
    }
    function is_wp_error( $value ): bool {
        return false;
    }
    function get_current_blog_id(): int {
        return 1;
    }

    function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): void {
        $GLOBALS['hooks'][ $hook ][ $priority ][] = $callback;
    }
    function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): void {
        add_action( $hook, $callback, $priority, $args );
    }
    function apply_filters( string $hook, $value ) {
        return $value;
    }
    function do_action_ref_array( string $hook, array $args ): void {
        $GLOBALS['ran'][] = $hook;
        $callbacks = $GLOBALS['hooks'][ $hook ] ?? [];
        ksort( $callbacks );
        foreach ( array_merge( ...$callbacks ) as $callback ) {
            $callback();
        }
    }
    function wp_doing_cron(): bool {
        return true;
    }
    function wp_salt( string $scheme ): string {
        return 'cron-list-fixture';
    }
    function status_header( int $code ): void {}
    function wp_die( $message = '', $title = '', $args = [] ): void {
        throw new RuntimeException( 'die:' . (int) ( $args['response'] ?? 0 ) );
    }
    /** 補作業直接讀資料庫裡 WP-Cron 的鎖。 */
    final class FakeWpdb {
        public string $options = 'wp_options';
        private $value = null;

        public function prepare( string $query, ...$args ): string {
            return is_array( $args[0] ) ? 'autoload ' . implode( ' ', $args[0] ) : (string) end( $args );
        }

        public function suppress_errors( bool $quiet = true ): bool {
            return false;
        }

        public function query( string $name ) {
            $this->value = null;
            if ( ! database_answers() ) {
                return false;
            }
            $this->value = $GLOBALS['database'][ $name ][0] ?? null;
            return (int) ( $this->value !== null );
        }

        /** 整批自動載入的選項。 */
        public function get_results( string $query, $output ): array {
            return ! database_answers() ? [] : array_map( static fn ( string $name ): array => [ 'option_name' => $name, 'option_value' => $GLOBALS['database'][ $name ][0] ],
                array_keys( array_filter( $GLOBALS['database'], static fn ( array $row ): bool => $row[1] ) ) );
        }

        public function get_var( ?string $name = null ) {
            return $name === null ? $this->value : $GLOBALS['database'][ $name ][0] ?? null;
        }
    }
    $GLOBALS['wpdb'] = new FakeWpdb();

    require dirname( __DIR__ ) . '/src/YSCachePrune.php';
    require dirname( __DIR__ ) . '/src/YSCacheEnhancePurge.php';
    require dirname( __DIR__ ) . '/src/YSCacheTagIndex.php';
    require dirname( __DIR__ ) . '/src/YSCacheCatchUp.php';
    require dirname( __DIR__ ) . '/src/YSCacheOptions.php';

    use YangSheep\Cache\YSCache;
    use YangSheep\Cache\YSCacheCatchUp as CatchUp;
    use YangSheep\Cache\YSCacheEnhancePurge;
    use YangSheep\Cache\YSCachePreload;
    use YangSheep\Cache\YSCachePrune;
    use YangSheep\Cache\YSCacheStorage;
    use YangSheep\Cache\YSCacheTagIndex;

    /** 同核心的 wp-cron.php 與 wp cron event run：先讀出到期的工作，再一項一項重新排程、移除、執行。 */
    $cron = static function (): void {
        foreach ( _get_cron_array() as $time => $events ) {
            foreach ( $time <= time() ? $events : [] as $hook => $instances ) {
                foreach ( $instances as $event ) {
                    if ( $event['schedule'] ) {
                        wp_reschedule_event( $time, $event['schedule'], $hook, $event['args'], true );
                    }
                    wp_unschedule_event( $time, $hook, $event['args'], true );
                    do_action_ref_array( $hook, $event['args'] );
                }
            }
        }
    };
    /** 編輯者排程一篇文章、取消另一篇的排程，也改了網站名稱。 */
    $editor = static function (): void {
        another_request( static function (): void {
            update_option( 'blogname', 'Renamed ' . bin2hex( random_bytes( 4 ) ) );
            wp_schedule_single_event( time() + 900, 'publish_future_post', [ 71 ] );
            wp_clear_scheduled_hook( 'publish_future_post', [ 72 ] );
        } );
    };
    /** 新的請求看到的排程：兩篇文章的工作還在不在。別人改過的其他設定也要是新的：手上舊的整批選項不能放回共用的地方。 */
    $articles = static function (): array {
        $found = [];
        another_request( static function () use ( &$found ): void {
            expect_same( $GLOBALS['database']['blogname'][0], get_option( 'blogname' ), 'The site name that another request saved is what everyone reads' );
            $found = [ wp_next_scheduled( 'publish_future_post', [ 71 ] ) !== false, wp_next_scheduled( 'publish_future_post', [ 72 ] ) !== false ];
        } );
        return $found;
    };
    /** 另一個請求看到的這項工作。 */
    $scheduled = static function ( string $hook, array $args = [] ): bool {
        $found = false;
        another_request( static function () use ( $hook, $args, &$found ): void {
            $found = wp_next_scheduled( $hook, $args ) !== false;
        } );
        return $found;
    };
    $start = static function ( bool $persistent, bool $autoload, array $events ): void {
        $GLOBALS['persistent'] = $persistent;
        $GLOBALS['database'] = [ 'cron' => [ serialize( [] ), $autoload ], 'blogname' => [ 'Fixture', true ] ];
        $GLOBALS['shared'] = $GLOBALS['local'] = $GLOBALS['hooks'] = $GLOBALS['ran'] = [];
        // 新的請求還沒有記過「排不進去」。
        ( new ReflectionProperty( YSCacheEnhancePurge::class, 'unread' ) )->setValue( null, false );
        another_request( static function () use ( $events ): void {
            foreach ( $events as [ $late, $recurrence, $hook ] ) {
                wp_schedule_event( time() - $late, $recurrence, $hook );
            }
            wp_schedule_single_event( time() + 600, 'publish_future_post', [ 72 ] );
        } );
    };

    foreach ( [ 'no object cache' => [ false, true, false ], 'an object cache' => [ true, true, false ], 'no object cache, list not autoloaded' => [ false, false, false ],
        'an object cache, list not autoloaded' => [ true, false, false ], 'an object cache that is full' => [ true, true, true ],
        'an object cache that is full, list not autoloaded' => [ true, false, true ] ] as $site => [ $persistent, $autoload, $evicts ] ) {
        $GLOBALS['evicts'] = $evicts;
        // 工作執行期間編輯者改了排程，之後同一個程序處理別的外掛的工作。
        foreach ( CatchUp::hooks() as $hook ) {
            $start( $persistent, $autoload, [ [ 60, 'hourly', $hook ], [ 30, 'hourly', 'other_plugin_job' ] ] );
            add_action( $hook, $editor );
            CatchUp::register();
            $cron();
            expect_same( [ $hook, 'other_plugin_job' ], $GLOBALS['ran'], 'Both jobs ran: ' . $hook . ', ' . $site );
            expect_same( [ true, false ], $articles(), 'An article scheduled while ' . $hook . ' runs stays scheduled, and one unscheduled stays out: ' . $site );
            expect_same( [ true, true ], [ $scheduled( $hook ), $scheduled( 'other_plugin_job' ) ], 'Both jobs are scheduled again: ' . $hook . ', ' . $site );
        }

        // 補作業：第一項執行期間，編輯者改了排程，另一個程序做完了第二項。
        $start( $persistent, $autoload, [ [ 300, '', 'ys_cache_tagged_pages' ], [ 200, 'hourly', 'ys_cache_prune' ], [ 100, '', 'ys_cache_retry_enhance_purge' ] ] );
        add_action( 'ys_cache_tagged_pages', static function () use ( $editor ): void {
            $editor();
            another_request( static function (): void {
                wp_reschedule_event( time() - 200, 'hourly', 'ys_cache_prune' );
                wp_unschedule_event( time() - 200, 'ys_cache_prune' );
            } );
        } );
        CatchUp::register();
        expect_same( 2, CatchUp::execute( time() ), 'The catch-up leaves a job that another process finished: ' . $site );
        expect_same( [ 'ys_cache_tagged_pages', 'ys_cache_retry_enhance_purge' ], $GLOBALS['ran'], 'It runs the others: ' . $site );
        expect_same( [ [ true, false ], true ], [ $articles(), $scheduled( 'ys_cache_prune' ) ], 'The changes made while the catch-up ran stay: ' . $site );

        // 補作業的請求載入 WordPress 的一兩秒裡，編輯者改了排程，另一個程序也做完了第一項：不重做，也不把載入時的清單寫回去。
        $start( $persistent, $autoload, [ [ 300, '', 'ys_cache_tagged_pages' ], [ 100, '', 'ys_cache_retry_enhance_purge' ] ] );
        wp_next_scheduled( 'anything' );
        $editor();
        another_request( static function (): void {
            wp_unschedule_event( time() - 300, 'ys_cache_tagged_pages' );
        } );
        CatchUp::register();
        expect_same( [ 1, [ 'ys_cache_retry_enhance_purge' ] ], [ CatchUp::execute( time() ), $GLOBALS['ran'] ], 'The catch-up does not repeat a job that was finished while WordPress loaded: ' . $site );
        expect_same( [ true, false ], $articles(), 'The changes made while WordPress loaded stay: ' . $site );

        // 開始預載的端點：等待期間與這一輪期間都有人改排程；結束時別的外掛又寫了清單。
        foreach ( [ 'the wait' => 'waiting', 'the round' => 'running', 'a wait without a turn' => 'refused' ] as $when => $case ) {
            $start( $persistent, $autoload, [ [ 60, 'hourly', 'ys_cache_preload' ] ] );
            wp_next_scheduled( 'anything' );
            YSCachePreload::$turn = $case !== 'refused';
            YSCachePreload::$waiting = $case === 'running' ? static function (): void {} : $editor;
            YSCachePreload::$running = $case === 'running' ? $editor : static function (): void {};
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = [ 'time' => (string) time(), 'token' => CatchUp::startToken( time() ) ];
            try {
                CatchUp::handleStart();
            } catch ( RuntimeException $end ) {
                expect_same( 'die:0', $end->getMessage(), 'The start endpoint ends normally' );
            }
            wp_schedule_single_event( time() + 60, 'other_plugin_at_shutdown' );
            expect_same( [ [ true, false ], true ], [ $articles(), $scheduled( 'other_plugin_at_shutdown' ) ], 'The changes made during ' . $when . ' of the start endpoint stay: ' . $site );
        }

        // 排入自己的清除工作：手上的清單是請求開始時的。那時還排著的工作，現在已經有人做完了。
        $start( $persistent, $autoload, [ [ 5, '', YSCacheTagIndex::HOOK ] ] );
        YSCacheStorage::$directory = sys_get_temp_dir() . '/ys-cache-cron-list-' . bin2hex( random_bytes( 6 ) ) . '/';
        mkdir( YSCacheStorage::$directory );
        $events = YSCacheStorage::$directory . ( new ReflectionClassConstant( YSCacheTagIndex::class, 'EVENTS' ) )->getValue();
        file_put_contents( $events, "1.000\tp1\n" );
        expect_same( true, wp_next_scheduled( YSCacheTagIndex::HOOK ) !== false, 'The request read the list while the job was still waiting: ' . $site );
        $editor();
        another_request( static function (): void {
            wp_unschedule_event( time() - 5, YSCacheTagIndex::HOOK );
        } );
        YSCacheTagIndex::recover();
        expect_same( [ [ true, false ], true ], [ $articles(), $scheduled( YSCacheTagIndex::HOOK ) ], 'Clearing the pages that show an item is scheduled again, and the articles stay as they are: ' . $site );
        unlink( $events );
        rmdir( YSCacheStorage::$directory );

        // 送往 CDN 等服務的清除：每 5 分鐘一次的補救工作，另一個請求已經排好時不重複。
        foreach ( [ 'nothing scheduled' => false, 'another request scheduled it' => true ] as $before => $recovery ) {
            $start( $persistent, $autoload, [] );
            wp_next_scheduled( 'anything' );
            $editor();
            if ( $recovery ) {
                another_request( static fn (): bool => wp_schedule_event( time() + 200, 'ys_cache_purge_recovery', 'ys_cache_retry_enhance_purge', [ 'ys_cache_purge_recovery' ] ) );
            }
            YSCacheEnhancePurge::recoverSchedule();
            expect_same( [ true, false ], $articles(), 'Scheduling a purge retry leaves the articles as they are: ' . $before . ', ' . $site );
            $jobs = [];
            foreach ( unserialize( $GLOBALS['database']['cron'][0] ) as $events ) {
                array_push( $jobs, ...array_column( $events['ys_cache_retry_enhance_purge'] ?? [], 'schedule' ) );
            }
            sort( $jobs );
            expect_same( [ false, 'ys_cache_purge_recovery' ], $jobs, 'One retry and one recovery job are scheduled: ' . $before . ', ' . $site );
        }

        // 停用外掛、關閉自動清除、每頁開始時補排或取消每小時的清理：這個請求開始之後編輯者改過排程，寫回去的不能是那時的清單。
        foreach ( [
            'automatic purging is turned off' => [ 'ys_cache_retry_enhance_purge', static fn () => YSCacheEnhancePurge::cancel(), true, false ],
            'deactivating, pages that show an item' => [ YSCacheTagIndex::HOOK, static fn () => YSCacheTagIndex::cancel(), true, false ],
            'deactivating, the cleanup' => [ 'ys_cache_prune', static fn () => YSCachePrune::cancel(), true, false ],
            'the cache is off, so is the cleanup' => [ 'ys_cache_prune', static fn () => YSCachePrune::maintainSchedule(), false, false ],
            'the cleanup is not scheduled yet' => [ 'other_plugin_job', static fn () => YSCachePrune::maintainSchedule(), true, true ],
        ] as $when => [ $hook, $does, $local, $after ] ) {
            YSCache::$local = $local;
            $start( $persistent, $autoload, [ [ -300, '', $hook ] ] );
            wp_next_scheduled( 'anything' );
            $editor();
            $does();
            expect_same( [ [ true, false ], $after ], [ $articles(), $scheduled( $after ? 'ys_cache_prune' : $hook ) ], 'The articles stay as they are: ' . $when . ', ' . $site );
        }
        // 另一個請求已經排好了：不再排一次。
        $start( $persistent, $autoload, [] );
        wp_next_scheduled( 'anything' );
        another_request( static fn (): bool => wp_schedule_event( time() + 120, 'hourly', 'ys_cache_prune' ) );
        YSCachePrune::maintainSchedule();
        expect_same( 1, count( array_filter( array_column( unserialize( $GLOBALS['database']['cron'][0] ), 'ys_cache_prune' ) ) ), 'The cleanup is scheduled once: ' . $site );
        // 已經是對的：不多一次查詢，也不寫。
        wp_next_scheduled( 'anything' );
        $GLOBALS['asked'] = 0;
        YSCachePrune::maintainSchedule();
        expect_same( 0, $GLOBALS['asked'], 'Nothing is asked when the schedule is as it should be: ' . $site );
    }

    $GLOBALS['evicts'] = false;
    // 排不進去時會寫一行紀錄，下面會看。
    $log = tempnam( sys_get_temp_dir(), 'ys-cache-log-' );
    register_shutdown_function( 'unlink', $log );
    ini_set( 'error_log', $log );
    ini_set( 'log_errors', '1' );

    // 重新讀取排程清單時資料庫沒有回應，之後任何一刻又好了：別人的工作一件都不能少。逐一試每一個恢復的時間點。
    $others = [ 'publish_future_post' => [ 72 ], 'other_plugin_job' => [], 'other_plugin_once' => [] ];
    $lost = static function () use ( $others, $scheduled ): array {
        $GLOBALS['unanswered'] = 0;
        return array_keys( array_filter( $others, static fn ( array $args, string $hook ): bool => ! $scheduled( $hook, $args ), ARRAY_FILTER_USE_BOTH ) );
    };
    $folder = sys_get_temp_dir() . '/ys-cache-cron-list-' . bin2hex( random_bytes( 6 ) ) . '/';
    mkdir( $folder );
    file_put_contents( $folder . ( new ReflectionClassConstant( YSCacheTagIndex::class, 'EVENTS' ) )->getValue(), "1.000\tp1\n" );
    $writers = [
        'a purge that is owed' => [ static fn () => YSCacheEnhancePurge::owe(), 'ys_cache_retry_enhance_purge', [ 'ys_cache_purge_owed' ] ],
        'a purge retry' => [ static fn () => YSCacheEnhancePurge::recoverSchedule(), 'ys_cache_retry_enhance_purge', [ 'ys_cache_purge_recovery' ] ],
        'clearing the pages that show an item' => [ static function () use ( $folder ): void {
            YSCacheStorage::$directory = $folder;
            YSCacheTagIndex::recover();
        }, YSCacheTagIndex::HOOK, [] ],
        'the hourly cleanup' => [ static fn () => YSCachePrune::maintainSchedule(), 'ys_cache_prune', [] ],
        // 自己的工作做完、預載等待過之後：接著寫清單的是別的外掛。
        'another plugin after one of our jobs' => [ static function (): void {
            CatchUp::reloadSchedule();
            wp_schedule_single_event( time() + 60, 'other_plugin_at_shutdown' );
        }, 'other_plugin_at_shutdown', [] ],
    ];
    foreach ( [ 'no object cache' => [ false, true ], 'no object cache, list not autoloaded' => [ false, false ],
        'an object cache that dropped the options' => [ true, true ], 'an object cache that dropped the list' => [ true, false ] ] as $site => [ $persistent, $autoload ] ) {
        foreach ( $writers as $who => [ $write, $hook, $args ] ) {
            if ( $persistent && $who === 'another plugin after one of our jobs' ) {
                // 物件快取丟掉了清單、資料庫又沒有回應：網站的每個請求都一樣，與這個外掛無關。
                continue;
            }
            foreach ( range( 0, 12 ) as $silent ) {
                $start( $persistent, $autoload, [ [ -900, 'hourly', 'other_plugin_job' ], [ -800, '', 'other_plugin_once' ] ] );
                // 這個請求開始時讀過清單。
                wp_next_scheduled( 'anything' );
                if ( $persistent ) {
                    $GLOBALS['shared'] = [];
                }
                $GLOBALS['unanswered'] = $silent;
                $write();
                expect_same( [], $lost(), 'Nothing of the other plugins is lost when the database misses ' . $silent . ' queries and answers again (' . $who . ', ' . $site . ')' );
                if ( $silent === 0 || $who === 'another plugin after one of our jobs' ) {
                    expect_same( true, $scheduled( $hook, $args ), 'The job itself is scheduled, ' . $silent . ' queries missed: ' . $who . ', ' . $site );
                }
            }
        }
    }
    array_map( 'unlink', glob( $folder . '*' ) );
    rmdir( $folder );

    // 讀不到時告訴呼叫的人，讀得到時也是。只漏一次的話再讀一次就好；資料庫整個斷線、每個查詢都等好幾秒時不再試。
    $start( false, true, [] );
    wp_next_scheduled( 'anything' );
    foreach ( [ 'one missed query' => [ 1, 0, true, 1 ], 'two missed queries' => [ 2, 0, false, 2 ], 'a slow database' => [ 9, 5, false, 1 ] ] as $when => [ $misses, $seconds, $read, $tries ] ) {
        [ $GLOBALS['unanswered'], $GLOBALS['wait'], $GLOBALS['misses'] ] = [ $misses, $seconds, 0 ];
        expect_same( [ $read, $tries ], [ CatchUp::reloadSchedule(), $GLOBALS['misses'] ], 'reloadSchedule() says whether the list was read: ' . $when );
        $GLOBALS['unanswered'] = $GLOBALS['wait'] = $GLOBALS['clock'] = 0;
        expect_same( true, CatchUp::reloadSchedule(), 'The database answers again: ' . $when );
    }

    // 自己的工作執行期間編輯者改了排程，做完重讀時資料庫漏了一次。之後處理別的外掛的工作（WP-Cron），或自己的下一項（補作業）：都不能把手上舊的
    // 清單寫回去。補作業看得到讀不讀得到，漏幾次都一樣：讀不到就停，剩下的留給下一次。
    foreach ( [ 'no object cache' => [ false, true ], 'no object cache, list not autoloaded' => [ false, false ], 'an object cache that is full' => [ true, true ],
        'an object cache that is full, list not autoloaded' => [ true, false ] ] as $site => [ $persistent, $autoload ] ) {
        $GLOBALS['evicts'] = $persistent;
        $missed = static fn ( int $silent ): \Closure => static function () use ( $editor, $silent ): void {
            $editor();
            $GLOBALS['unanswered'] = $silent;
        };
        $start( $persistent, $autoload, [ [ 60, 'hourly', 'ys_cache_preload' ], [ 30, 'hourly', 'other_plugin_job' ] ] );
        add_action( 'ys_cache_preload', $missed( 1 ) );
        CatchUp::register();
        $cron();
        $GLOBALS['unanswered'] = 0;
        expect_same( [ true, false ], $articles(), 'WP-Cron goes on with the job of another plugin after one missed query: ' . $site );
        foreach ( range( 0, 9 ) as $silent ) {
            $start( $persistent, $autoload, [ [ 300, '', 'ys_cache_tagged_pages' ], [ 100, 'hourly', 'ys_cache_prune' ] ] );
            add_action( 'ys_cache_tagged_pages', $missed( $silent ) );
            CatchUp::register();
            $ran = CatchUp::execute( time() );
            $GLOBALS['unanswered'] = 0;
            expect_same( [ true, false ], $articles(), 'The catch-up goes on, or stops, after ' . $silent . ' missed queries: ' . $site );
            expect_same( [ true, false ], [ $scheduled( 'ys_cache_prune' ), $scheduled( 'ys_cache_tagged_pages' ) ], 'Its other job stays on the list: ' . $site );
            if ( $silent < 2 ) {
                expect_same( 2, $ran, 'One missed query does not end the catch-up: ' . $site );
            }
        }
    }
    $GLOBALS['evicts'] = false;

    // 停用外掛、關閉自動清除、刪除舊的觀察模式：這個請求開始之後編輯者改過排程，重讀時又讀不到。寧可留下自己的工作，也不能把舊的清單寫回去。
    foreach ( [ 'no object cache' => [ false, true ], 'no object cache, list not autoloaded' => [ false, false ] ] as $site => [ $persistent, $autoload ] ) {
        foreach ( [
            'automatic purging is turned off' => static fn () => YSCacheEnhancePurge::cancel(),
            'deactivating, pages that show an item' => static fn () => YSCacheTagIndex::cancel(),
            'deactivating, the cleanup' => static fn () => YSCachePrune::cancel(),
            'every request, the old observation mode is there' => static fn () => YSCachePrune::maintainSchedule(),
        ] as $when => $does ) {
            foreach ( range( 0, 4 ) as $silent ) {
                $start( $persistent, $autoload, [ [ -300, 'hourly', 'ys_cache_guard_hourly' ], [ -300, 'hourly', 'ys_cache_prune' ] ] );
                $GLOBALS['database']['ys_cache_guard'] = [ '1', true ];
                $GLOBALS['local'] = $GLOBALS['shared'] = [];
                wp_next_scheduled( 'anything' );
                $editor();
                $GLOBALS['unanswered'] = $silent;
                $does();
                $GLOBALS['unanswered'] = 0;
                expect_same( [ true, false ], $articles(), 'The articles stay as they are, ' . $silent . ' queries missed: ' . $when . ', ' . $site );
                if ( $silent === 0 && str_contains( $when, 'clean' ) ) {
                    expect_same( [ false, false ], [ $scheduled( 'ys_cache_guard_hourly' ), $scheduled( 'ys_cache_prune' ) ], 'Our own jobs are gone: ' . $when );
                }
            }
        }
    }
    // 觀察模式的排程這次清不掉：選項留著，下一個請求再清一次。
    $start( false, true, [ [ -300, 'hourly', 'ys_cache_guard_hourly' ], [ -300, 'hourly', 'ys_cache_prune' ] ] );
    $GLOBALS['database']['ys_cache_guard'] = [ '1', true ];
    foreach ( [ [ 9, [], true ], [ 0, [ 'ys_cache_guard_rev', 'ys_cache_guard_state', 'ys_cache_guard_secret', 'ys_cache_guard_runtime', 'ys_cache_guard_learned', 'ys_cache_guard_stats', 'ys_cache_guard' ], false ] ] as [ $silent, $deleted, $left ] ) {
        $GLOBALS['local'] = $GLOBALS['deleted'] = [];
        wp_next_scheduled( 'anything' );
        $GLOBALS['unanswered'] = $silent;
        YSCachePrune::maintainSchedule();
        $GLOBALS['unanswered'] = 0;
        expect_same( [ $deleted, $left ], [ $GLOBALS['deleted'], $scheduled( 'ys_cache_guard_hourly' ) ], 'The old observation mode is removed when the list can be read, ' . $silent . ' queries missed' );
    }

    // 補作業拿到鎖之後重讀清單時資料庫沒有回應：這次不做，留給下一次；鎖也放掉。別人的工作一件都不能少。
    foreach ( [ 'no object cache' => [ false, true ], 'no object cache, list not autoloaded' => [ false, false ] ] as $site => [ $persistent, $autoload ] ) {
        foreach ( range( 0, 12 ) as $silent ) {
            $start( $persistent, $autoload, [ [ 100, '', 'ys_cache_retry_enhance_purge' ], [ -900, 'hourly', 'other_plugin_job' ] ] );
            wp_next_scheduled( 'anything' );
            another_request( static fn (): bool => wp_schedule_single_event( time() + 800, 'other_plugin_once' ) );
            $GLOBALS['unanswered'] = $silent;
            $ran = CatchUp::execute( time() );
            expect_same( [], $lost(), 'Nothing of the other plugins is lost when the database misses ' . $silent . ' queries during the catch-up: ' . $site );
            expect_same( $ran === 0, $scheduled( 'ys_cache_retry_enhance_purge' ), 'A job that was not run stays scheduled, ' . $silent . ' queries missed: ' . $site );
        }
        expect_same( 0, $ran, 'The catch-up does not run without the list: ' . $site );
    }

    // 每小時的清理要補排，重讀清單時資料庫卻連漏兩次：這次不寫，手上的是請求開始時的，寫回去就少了這段時間排的。下一個請求再補。
    $start( false, true, [ [ -900, 'hourly', 'other_plugin_job' ] ] );
    wp_next_scheduled( 'anything' );
    another_request( static fn (): bool => wp_schedule_single_event( time() + 800, 'other_plugin_once' ) );
    $GLOBALS['unanswered'] = 2;
    YSCachePrune::maintainSchedule();
    expect_same( [ [], false ], [ $lost(), $scheduled( 'ys_cache_prune' ) ], 'The cleanup is not scheduled with an old list' );

    // 清單沒有自動載入，這個請求第一次讀它時資料庫漏了一次：WordPress 記成沒有這個選項，之後不再查。資料庫馬上好了，工作照樣排得進去。
    foreach ( [ 'no object cache' => false, 'an object cache' => true ] as $site => $persistent ) {
        $start( $persistent, false, [ [ -900, 'hourly', 'other_plugin_job' ], [ -800, '', 'other_plugin_once' ] ] );
        $GLOBALS['shared'] = [];
        wp_load_alloptions();
        $GLOBALS['unanswered'] = 1;
        YSCacheEnhancePurge::owe();
        expect_same( [ [], true ], [ $lost(), $scheduled( 'ys_cache_retry_enhance_purge', [ 'ys_cache_purge_owed' ] ) ], 'One query that failed does not keep the job from being scheduled: ' . $site );
    }
    // 這個請求開始時已經欠著一次整站清除，中途 WP-Cron 把它做完了。之後才又有要清的（例如 Avada 剛刪掉樣式檔）：手上的清單還有那一件，
    // 不能當成已經排過。
    $owed = [ 'ys_cache_retry_enhance_purge', [ 'ys_cache_purge_owed' ] ];
    foreach ( [ 'no object cache' => false, 'an object cache' => true ] as $site => $persistent ) {
        $start( $persistent, true, [ [ -900, 'hourly', 'other_plugin_job' ], [ -800, '', 'other_plugin_once' ] ] );
        another_request( static fn () => YSCacheEnhancePurge::owe() );
        expect_same( true, wp_next_scheduled( ...$owed ) !== false, 'The purge is owed when this request starts: ' . $site );
        another_request( static fn () => wp_clear_scheduled_hook( ...$owed ) );
        YSCacheEnhancePurge::owe();
        expect_same( [ [], true ], [ $lost(), $scheduled( ...$owed ) ], 'A purge that WP-Cron has done since is owed again: ' . $site );
    }

    // 讀不到排程清單就不能排，留一行紀錄：這一次清除之後不會有人做。讀得到時不記。
    file_put_contents( $log, '' );
    $start( false, true, [ [ -900, 'hourly', 'other_plugin_job' ], [ -800, '', 'other_plugin_once' ] ] );
    wp_next_scheduled( 'anything' );
    YSCacheEnhancePurge::owe();
    $quiet = (string) file_get_contents( $log );
    $start( false, true, [ [ -900, 'hourly', 'other_plugin_job' ], [ -800, '', 'other_plugin_once' ] ] );
    wp_next_scheduled( 'anything' );
    $GLOBALS['unanswered'] = 99;
    YSCacheEnhancePurge::owe();
    YSCacheEnhancePurge::owe();
    $lines = (string) file_get_contents( $log );
    expect_same( [ [], false ], [ $lost(), $scheduled( ...$owed ) ], 'Nothing is written while the list cannot be read' );
    expect_same( [ '', 1 ], [ $quiet, substr_count( $lines, 'YS CACHE: ' ) ], 'The purge that could not be scheduled is in the PHP error log, once per request' );

    // 寫不進去也一樣要留一行：有外部物件快取時，資料庫斷線了清單還是讀得到。只漏一次的話，再試一次就排進去了。資料庫整個斷線時每一個查詢
    // 都等好幾秒：不再試第二次，不多佔住一個 PHP 行程。下面各欠兩次，問的次數是兩次加起來的。
    foreach ( [
        'an object cache, the database is away' => [ true, 99, 99, 0, false, 1, 4 ],
        'an object cache, the database is away and slow' => [ true, 99, 99, 5, false, 1, 2 ],
        'no object cache, the database is away' => [ false, 99, 99, 0, false, 1, 4 ],
        'no object cache, the database is away and slow' => [ false, 99, 99, 5, false, 1, 2 ],
        'no object cache, away when the list is written' => [ false, 0, 99, 0, false, 1, 4 ],
        'an object cache, one write failed' => [ true, 0, 1, 0, true, 0, 1 ],
        'no object cache, one write failed' => [ false, 0, 1, 0, true, 0, 1 ],
        'no object cache, one query failed' => [ false, 1, 0, 0, true, 0, 1 ],
    ] as $site => [ $cache, $reads, $writes, $seconds, $done, $lines, $tries ] ) {
        file_put_contents( $log, '' );
        $start( $cache, true, [ [ -900, 'hourly', 'other_plugin_job' ], [ -800, '', 'other_plugin_once' ] ] );
        wp_next_scheduled( 'anything' );
        [ $GLOBALS['unanswered'], $GLOBALS['unwritten'], $GLOBALS['wait'], $GLOBALS['misses'] ] = [ $reads, $writes, $seconds, 0 ];
        YSCacheEnhancePurge::owe();
        YSCacheEnhancePurge::owe();
        $missed = $GLOBALS['misses'];
        $GLOBALS['unwritten'] = $GLOBALS['wait'] = $GLOBALS['clock'] = 0;
        expect_same( [ [], $done, $lines, $tries ], [ $lost(), $scheduled( ...$owed ), substr_count( (string) file_get_contents( $log ), 'YS CACHE: ' ), $missed ], 'Nothing is lost, and what was not scheduled is in the error log: ' . $site );
    }

    // 有外部物件快取，這個請求很久以前問過另一個外掛的選項，那時還沒有。期間它存好了；這個請求手上的「沒有這個選項」不能寫回大家共用的那一份。
    $start( true, false, [] );
    get_option( 'other_plugin_settings' );
    another_request( static fn (): bool => update_option( 'other_plugin_settings', 'saved' ) );
    unset( $GLOBALS['shared']['cron'] );
    $GLOBALS['unanswered'] = 1;
    CatchUp::reloadSchedule();
    $GLOBALS['unanswered'] = 0;
    another_request( static fn () => expect_same( 'saved', get_option( 'other_plugin_settings' ), 'An option that another plugin has just added stays readable' ) );

    // 外部物件快取裡是大家共用的一份：重新讀取時不刪除，否則每個請求都要再向資料庫讀一次。
    $start( true, true, [] );
    wp_load_alloptions();
    CatchUp::reloadSchedule();
    expect_same( true, isset( $GLOBALS['shared']['alloptions'] ), 'Reading the list again keeps the shared copy in the object cache' );

    // hooks() 寫死的名稱與各類別的相同。
    foreach ( [ 'YSCacheEnhancePurge.php' => 'const HOOK', 'Migration/YSCacheImport.php' => 'const RECOVERY_EVENT' ] as $file => $constant ) {
        expect_same( 1, preg_match( '~' . $constant . " = '([a-z_]+)'~", (string) file_get_contents( dirname( __DIR__ ) . '/src/' . $file ), $name ), 'The job name is in ' . $file );
        expect_same( true, in_array( $name[1], CatchUp::hooks(), true ), 'The job of ' . $file . ' is one of our jobs' );
    }

    echo "Cron list tests passed.\n";
}
