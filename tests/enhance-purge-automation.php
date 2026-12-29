<?php

namespace YangSheep\Cache {
    function time(): int {
        return $GLOBALS['now'];
    }

    function usleep( int $microseconds ): void {
        $GLOBALS['pauses'][] = $microseconds;
    }

    /** 重新讀取排程清單（tests/cron-list.php 驗證）。 */
    final class YSCacheCatchUp {
        /** $GLOBALS['schedule_unread']：讀不到排程清單。 */
        public static function reloadSchedule(): bool { return empty( $GLOBALS['schedule_unread'] ); }
    }

    final class YSCacheLiteSpeed {
        /** 命令列與別的伺服器上清不了 LiteSpeed。 */
        public static function status(): array { return [ 'available' => $GLOBALS['litespeed_here'] ?? true ]; }
    }

    final class YSCacheNginx {
        public static function fingerprint(): string { return $GLOBALS['nginx_fingerprint'] ?? 'configured-host'; }
        /** beta.5 以這次請求的 home_url() 算出的身分；與目前相同時是空字串。 */
        public static function legacyFingerprint(): string { return $GLOBALS['nginx_legacy'] ?? ''; }
    }

    final class YSCache {
        /** 測試替身：$GLOBALS['unreadable'] 是這次請求讀不到設定，settings() 給的是預設值；'at first' 是 knownSettings() 再讀一次就讀到了。 */
        public static function settings( bool $fresh = false ): array {
            $GLOBALS['fresh_reads'] += (int) $fresh;
            return $GLOBALS['unreadable'] ? [ 'providers' => [], 'auto_purge' => true, 'enabled' => false ] :
                [ 'providers' => $GLOBALS['provider_settings'], 'auto_purge' => $GLOBALS['master_auto_purge'], 'enabled' => $GLOBALS['local_cache'] ];
        }

        public static function knownSettings( bool $fresh = false ): ?array {
            if ( $GLOBALS['unreadable'] === 'at first' ) {
                $GLOBALS['unreadable'] = false;
            }
            $settings = self::settings( $fresh );
            return $GLOBALS['unreadable'] ? null : $settings;
        }

        public static function instance(): self {
            return new self();
        }

        /** 'site_purge_fails'：清不掉、寫不進去，真的 invalidateOnChange() 這時再欠一次。 */
        public function invalidateOnChange( string $reason = '' ): void {
            $GLOBALS['site_purges'][] = $reason;
            if ( $GLOBALS['database_goes'] ?? false ) {
                $GLOBALS['schedule_unread'] = true;
            }
            if ( $GLOBALS['site_purge_breaks'] ?? false ) {
                throw new \RuntimeException( 'Another plugin failed' );
            }
            if ( $GLOBALS['site_purge_fails'] ) {
                YSCacheEnhancePurge::owe();
            }
            if ( $GLOBALS['database_returns'] ?? false ) {
                $GLOBALS['schedule_unread'] = false;
            }
        }

        public static function purgeStockPages( array $urls, array $providers ): array {
            \verify( $GLOBALS['running_worker'], 'stock dispatch only runs in the worker' );
            \verify( count( $urls ) <= 20, 'stock worker respects its per-dispatch URL limit' );
            $GLOBALS['stock_dispatched'][] = [ $urls, $providers ];
            return \test_provider_response();
        }
    }

    final class YSCacheProviders {
        public static function targetBatchLimit( array $providers ): int {
            $GLOBALS['batch_providers'] = $providers;
            return $GLOBALS['stock_batch_limit'];
        }

        public static function scopeSupportsHtml( array $layer ): bool {
            return ( $layer['scope'] ?? 'all' ) !== 'static';
        }

        public static function autoPurgePolicy( array $layer ): string {
            return in_array( $layer['auto_purge'] ?? 'inherit', [ 'off', false ], true ) ? 'off' : 'inherit';
        }
        public static function purge( array $providers, string $scope = 'all' ): array {
            if ( $GLOBALS['switched_off'] ) {
                $GLOBALS['sent_at_once'][] = [ $providers, $scope ];
                return \test_provider_response();
            }
            \verify( $GLOBALS['running_worker'], 'provider dispatch only runs in the worker' );
            \verify( $scope === $GLOBALS['purge_scope'], 'automatic dispatch uses the expected scope' );
            \verify( $providers === ( $GLOBALS['purge_settings'] ?? $GLOBALS['provider_settings'] ), 'uses current provider settings' );
            $pending = \YangSheep\Cache\Database\YSCacheSettingsRepo::readPurgeRecord( 'enhance_purge_pending' );
            \verify( ! empty( $pending['change'] ) && ! empty( $pending['target'] ), 'pending recorded before dispatch' );
            \verify( $pending['next_run'] > time(), 'recovery recorded before dispatch' );
            $GLOBALS['dispatched'][] = $pending['change'];
            return \test_provider_response();
        }
    }
}

namespace {
    use YangSheep\Cache\Database\YSCacheSettingsRepo;
    use YangSheep\Cache\YSCacheEnhancePurge;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    define( 'ABSPATH', __DIR__ );
    define( 'DB_NAME', 'enhance-purge-test' );

    function get_current_blog_id(): int {
        return $GLOBALS['blog'] ?? 1;
    }

    final class TestPurgeDatabase {
        public string $prefix = 'wp_';
        public string $options = 'wp_options';
        public array $rows = [];
        public bool $locked = false;
        public bool $rejectWrites = false;
        public $beforeInsert = null;
        /** 還有幾次寫入前被別人搶先（同一刻完成的訂單）。 */
        public int $rivals = 0;

        public function prepare( string $query, string ...$parameters ): array {
            return [ $query, ...$parameters ];
        }

        public function query( array $query ): int|false {
            [ $sql, $name, $value ] = $query;
            verify( str_starts_with( $sql, 'INSERT IGNORE INTO wp_ys_cache_settings' ), 'queue insert only touches the settings table' );
            if ( $this->beforeInsert ) {
                ( $this->beforeInsert )();
            }
            if ( $this->rejectWrites ) {
                return false;
            }
            if ( isset( $this->rows[ $name ] ) ) {
                return 0;
            }
            $this->rows[ $name ] = $value;
            return 1;
        }

        public function get_var( array $query ): ?string {
            [ $sql, $argument ] = $query;
            if ( str_contains( $sql, 'GET_LOCK' ) ) {
                if ( $this->locked ) {
                    return '0';
                }
                $this->locked = true;
                return '1';
            }
            if ( str_contains( $sql, 'RELEASE_LOCK' ) ) {
                $this->locked = false;
                return '1';
            }
            return $this->rows[ $argument ] ?? null;
        }

        public function replace( string $table, array $row ): int|false {
            verify( $table === 'wp_ys_cache_settings', 'writes stay in the settings table' );
            if ( $this->rejectWrites ) {
                return false;
            }
            $this->rows[ $row['setting_name'] ] = $row['setting_value'];
            return 1;
        }

        public function delete( string $table, array $where ): int {
            verify( $table === 'wp_ys_cache_settings', 'conditional delete stays in the settings table' );
            $name = $where['setting_name'];
            if ( ( $this->rows[ $name ] ?? null ) !== $where['setting_value'] ) {
                return 0;
            }
            unset( $this->rows[ $name ] );
            return 1;
        }

        public function update( string $table, array $row, array $where ): int {
            verify( $table === 'wp_ys_cache_settings', 'conditional retry stays in the settings table' );
            $name = $where['setting_name'];
            if ( $this->rivals > 0 ) {
                $this->rivals--;
                $record = json_decode( $this->rows[ $name ], true );
                $record['urls'][ 'https://example.test/rival-' . $this->rivals . '/' ] = 'rival';
                $this->rows[ $name ] = json_encode( $record );
            }
            if ( ( $this->rows[ $name ] ?? null ) !== $where['setting_value'] ) {
                return 0;
            }
            $this->rows[ $name ] = $row['setting_value'];
            return 1;
        }
    }

    function add_action( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): void {
        $GLOBALS['hooks'][ $hook ] = $callback;
        $GLOBALS['accepted'][ $hook ] = $accepted;
    }

    function add_filter( string $hook, callable $callback ): void {
        $GLOBALS['filters'][ $hook ] = $callback;
    }

    function wp_next_scheduled( string $hook, array $args = [] ): int|false {
        return $GLOBALS['scheduled'][ event_key( $hook, $args ) ]['when'] ?? false;
    }

    function wp_schedule_single_event( int $when, string $hook, array $args ): bool {
        $GLOBALS['scheduled'][ event_key( $hook, $args ) ] = [ 'when' => $when, 'recurs' => 0 ];
        return true;
    }

    function wp_schedule_event( int $when, string $recurrence, string $hook, array $args ): bool {
        $schedule = ( $GLOBALS['filters']['cron_schedules'] )( [] );
        $GLOBALS['scheduled'][ event_key( $hook, $args ) ] = [ 'when' => $when, 'recurs' => $schedule[ $recurrence ]['interval'] ];
        return true;
    }

    function wp_clear_scheduled_hook( string $hook, array $args = [] ): void {
        unset( $GLOBALS['scheduled'][ event_key( $hook, $args ) ] );
    }

    function wp_unschedule_hook( string $hook ): bool {
        foreach ( array_keys( $GLOBALS['scheduled'] ) as $key ) {
            if ( str_starts_with( $key, $hook . '|' ) ) {
                unset( $GLOBALS['scheduled'][ $key ] );
            }
        }
        return true;
    }

    function event_key( string $hook, array $args ): string {
        return $hook . '|' . serialize( $args );
    }

    function wp_generate_uuid4(): string {
        return 'mutation-' . ++$GLOBALS['uuid'];
    }

    function wp_json_encode( array $record ): string {
        return json_encode( $record, JSON_THROW_ON_ERROR );
    }

    function verify( bool $condition, string $label ): void {
        if ( ! $condition ) {
            throw new RuntimeException( 'Failed: ' . $label );
        }
    }

    function prepare_fixture( array $overrides = [] ): array {
        $GLOBALS['wpdb'] = new TestPurgeDatabase();
        $GLOBALS['scheduled'] = $GLOBALS['responses'] = $GLOBALS['dispatched'] = $GLOBALS['stock_dispatched'] = [];
        $GLOBALS['now'] = 1700000000;
        $GLOBALS['uuid'] = 0;
        $GLOBALS['on_dispatch'] = null;
        $GLOBALS['running_worker'] = $GLOBALS['unreadable'] = false;
        $GLOBALS['fresh_reads'] = 0;
        $GLOBALS['site_purges'] = $GLOBALS['pauses'] = $GLOBALS['sent_at_once'] = [];
        $GLOBALS['site_purge_fails'] = $GLOBALS['switched_off'] = false;
        $GLOBALS['master_auto_purge'] = true;
        $GLOBALS['local_cache'] = false;
        $GLOBALS['stock_batch_limit'] = 100;
        $GLOBALS['purge_scope'] = 'enhance';
        $GLOBALS['purge_settings'] = null;
        return $GLOBALS['provider_settings'] = [ 'enhance' => array_replace( [
            'enabled'    => true,
            'url'        => 'https://panel.example.test',
            'domain_id'  => 'c3100bbd-93c1-405f-8e69-88a57b24512e',
            'token'      => 'test-token',
        ], $overrides ) ];
    }

    function pending( bool $stock = false ): array {
        return YSCacheSettingsRepo::readPurgeRecord( $stock ? 'stock_purge_pending' : 'enhance_purge_pending' );
    }

    function content_change( array $providers ): void {
        YSCacheEnhancePurge::onContentChange( [ 'providers' => $providers, 'auto_purge' => $GLOBALS['master_auto_purge'] ] );
    }

    function test_provider_response(): array {
        if ( $GLOBALS['on_dispatch'] ) {
            ( $GLOBALS['on_dispatch'] )();
        }
        $response = array_shift( $GLOBALS['responses'] );
        return isset( $response['status'] ) ? [ $response ] : $response;
    }

    function stock_change( array $urls ): void {
        YSCacheEnhancePurge::onStockChange( \YangSheep\Cache\YSCache::settings(), $urls );
    }

    /** 欠著的整站清除（owe()）最早排在什麼時候，包括沒有做成、再試的；沒有欠是 null。 */
    function owed(): ?int {
        $jobs = array_filter( $GLOBALS['scheduled'], static fn ( string $key ): bool => str_contains( $key, 'ys_cache_purge_owed' ), ARRAY_FILTER_USE_KEY );
        return $jobs === [] ? null : min( array_column( $jobs, 'when' ) );
    }

    function run_worker( ?int $at = null ): void {
        $hook = 'ys_cache_retry_enhance_purge';
        if ( $at === null ) {
            verify( count( $GLOBALS['scheduled'] ) > 0, 'scheduled worker is registered' );
            $at = min( array_column( $GLOBALS['scheduled'], 'when' ) );
        }
        $GLOBALS['now'] = max( $GLOBALS['now'], $at );
        foreach ( $GLOBALS['scheduled'] as $key => $event ) {
            if ( $event['when'] <= $GLOBALS['now'] ) {
                if ( $event['recurs'] > 0 ) {
                    $GLOBALS['scheduled'][ $key ]['when'] = $GLOBALS['now'] + $event['recurs'];
                } else {
                    unset( $GLOBALS['scheduled'][ $key ] );
                }
            }
        }
        $GLOBALS['running_worker'] = true;
        try {
            ( $GLOBALS['hooks'][ $hook ] )();
        } finally {
            $GLOBALS['running_worker'] = false;
        }
    }

    /** WP-Cron 執行最早的那個事件，把它的參數交給掛鉤（add_action() 登記了要收幾個）。 */
    function run_event(): void {
        $key = array_search( min( array_column( $GLOBALS['scheduled'], 'when' ) ), array_map( static fn ( array $event ): int => $event['when'], $GLOBALS['scheduled'] ), true );
        [ $hook, $args ] = explode( '|', $key, 2 );
        $GLOBALS['now'] = $GLOBALS['scheduled'][ $key ]['when'];
        unset( $GLOBALS['scheduled'][ $key ] );
        ( $GLOBALS['hooks'][ $hook ] )( ...array_slice( unserialize( $args ), 0, $GLOBALS['accepted'][ $hook ] ) );
    }

    require dirname( __DIR__ ) . '/src/Database/YSCacheSettingsRepo.php';
    require dirname( __DIR__ ) . '/src/YSCacheEnhancePurge.php';
    YSCacheEnhancePurge::register();

    foreach ( [ [ 'enabled' => false ], [ 'token' => '' ] ] as $overrides ) {
        content_change( prepare_fixture( $overrides ) );
        verify( ! $dispatched && ! $scheduled && ! pending(), 'disabled or incomplete credentials do not dispatch' );
    }

    $settings = prepare_fixture();
    $master_auto_purge = false;
    content_change( $settings );
    verify( ! $dispatched && ! $scheduled && ! pending(), 'master off prevents all provider dispatch' );

    // 寫不進去（資料表壞了）：不能就這樣漏掉，欠一次整站清除，記在 WP-Cron。
    foreach ( [ 'the site' => static fn ( array $settings ) => content_change( $settings ), 'one page' => static fn () => stock_change( [ 'https://example.test/soap/' ] ) ] as $what => $change ) {
        $settings = prepare_fixture();
        $wpdb->rejectWrites = true;
        $change( $settings );
        verify( ! $dispatched && count( $scheduled ) === 1 && owed() === $now + 60, 'a purge that cannot be recorded is owed: ' . $what );
    }

    $settings = prepare_fixture();
    $responses = [ [ 'status' => 'ok', 'http' => 204 ] ];
    content_change( $settings );
    $first_deadline = pending()['next_run'];
    verify( YSCacheEnhancePurge::lastResult()['status'] === 'queued' && YSCacheEnhancePurge::lastResult()['next_attempt'] === $first_deadline, 'status reports the first queued job before provider dispatch' );
    $now += 7;
    content_change( $settings );
    verify( $dispatched === [] && pending()['next_run'] === $first_deadline && pending()['change'] === 'mutation-2', 'content edits merge without dispatch or postponing the deadline' );
    run_worker( $first_deadline - 1 );
    verify( $dispatched === [], 'early worker execution keeps the first deadline' );
    run_worker();
    verify( $dispatched === [ 'mutation-2' ] && ! pending(), 'merged edits perform one successful purge in the worker' );
    verify( YSCacheEnhancePurge::lastResult()['status'] === 'ok', 'successful purge records status' );
    run_worker();
    verify( count( $dispatched ) === 1, 'pre-scheduled worker is a no-op after success' );

    $settings = prepare_fixture();
    $responses = [ [ 'status' => 'error', 'http' => 503 ], [ 'status' => 'ok', 'http' => 204 ] ];
    content_change( $settings );
    run_worker();
    verify( ( pending()['attempt'] ?? null ) === 1 && count( $dispatched ) === 1, 'retryable error increments pending attempt' );
    verify( YSCacheEnhancePurge::lastResult()['status'] === 'retry', 'transient failure records retry state' );
    $retry_due = pending()['next_run'];
    content_change( $settings );
    verify( pending()['next_run'] === $retry_due && pending()['attempt'] === 1 && count( $dispatched ) === 1, 'new edits keep the active backoff' );
    run_worker( $retry_due );
    verify( $dispatched === [ 'mutation-1', 'mutation-2' ] && ! pending(), 'scheduled retry covers all edits accumulated during backoff' );

    $settings = prepare_fixture();
    $responses = [ [ 'status' => 'error', 'http' => 503 ] ];
    content_change( $settings );
    run_worker();
    $master_auto_purge = false;
    run_worker();
    verify( $dispatched === [ 'mutation-1' ] && ! pending(), 'disabling automatic purges cancels a pending retry' );

    // 讀不到設定（資料庫忙）：預設值裡沒有 CDN，照它判斷會把工作刪掉，CDN 就一直送出舊頁面。工作留著，一分鐘內再試。
    $settings = prepare_fixture();
    $responses = [ [ 'status' => 'ok', 'http' => 204 ] ];
    content_change( $settings );
    $queued = pending();
    $unreadable = true;
    $fresh_reads = 0;
    run_worker();
    verify( $fresh_reads > 0, 'the worker reads the settings again, others may have changed them' );
    verify( $dispatched === [] && pending() === $queued && min( array_column( $scheduled, 'when' ) ) - $now <= 60, 'settings that cannot be read keep the purge for a run soon after' );
    $unreadable = false;
    run_worker();
    verify( $dispatched === [ 'mutation-1' ] && ! pending(), 'the kept purge runs once the settings can be read' );
    $settings = prepare_fixture();
    $responses = [ [ 'status' => 'ok', 'http' => 204 ] ];
    content_change( $settings );
    $unreadable = 'at first';
    run_worker();
    verify( $dispatched === [ 'mutation-1' ] && ! pending(), 'settings that can be read the second time are the ones the purge is checked against' );

    // 內容改變時讀不到設定（YSCache::invalidateUnread()）：不知道要清哪些服務，只排一個工作，讀得到時清一次整站。資料表多半也寫不進去，不靠它記。
    prepare_fixture();
    $wpdb->rejectWrites = true;
    $due = $now + 60;
    YSCacheEnhancePurge::owe();
    $now += 30;
    YSCacheEnhancePurge::owe();
    verify( array_column( $scheduled, 'when' ) === [ $due ], 'several changes owe one purge, within a minute' );
    YSCacheEnhancePurge::cancel();
    YSCacheEnhancePurge::owe( 240 );
    $now += 5;
    YSCacheEnhancePurge::owe( 235 );
    verify( array_column( $scheduled, 'when' ) === [ $now + 235 ], 'a purge that can wait is owed for later, once' );
    YSCacheEnhancePurge::cancel();
    $now -= 5;
    $due = $now + 60;
    YSCacheEnhancePurge::owe();
    $unreadable = true;
    run_event();
    verify( $now === $due && $site_purges === [] && array_column( $scheduled, 'when' ) === [ $due + 300 ], 'the settings still cannot be read: the purge waits five minutes' );
    // 讀得到、卻清不掉或寫不進去：還是欠著，同樣隔五分鐘，不會每分鐘清一次整站。
    $unreadable = false;
    $site_purge_fails = true;
    $due = owed();
    run_event();
    verify( $site_purges === [ 'owed' ] && owed() === $due + 300, 'a purge that fails again stays owed' );
    $site_purge_fails = false;
    $unreadable = 'at first';
    $fresh_reads = 0;
    run_event();
    verify( $fresh_reads > 0 && $site_purges === [ 'owed', 'owed' ] && $scheduled === [], 'the site is purged once the settings can be read, without waiting for another job' );
    YSCacheEnhancePurge::owe();
    verify( owed() === $now + 60, 'a later change is purged within a minute again' );
    YSCacheEnhancePurge::cancel();
    verify( $scheduled === [], 'turning automatic purges off, or deactivating the plugin, cancels it as well' );
    // 掛在清除上的其他程式出錯：同一個程序（命令列、一次執行好幾個工作的 WP-Cron）之後欠下的照樣一分鐘後做。
    $site_purge_breaks = true;
    try {
        YSCacheEnhancePurge::run( 'ys_cache_purge_owed' );
        verify( false, 'the error is passed on' );
    } catch ( RuntimeException $error ) {
        $site_purge_breaks = false;
    }
    verify( owed() === $now + 300, 'the purge that broke off is tried again in five minutes' );
    YSCacheEnhancePurge::owe();
    verify( owed() === $now + 60 && array_pop( $site_purges ) === 'owed', 'an error in between does not delay later purges' );
    YSCacheEnhancePurge::cancel();
    // 做到一半資料庫斷線：WP-Cron 執行之前就已經移掉這個工作，下一次要先排好，不能等做完才排。
    foreach ( [ 'the purge fails' => true, 'the purge works' => false ] as $what => $fails ) {
        prepare_fixture();
        $site_purge_fails = $fails;
        YSCacheEnhancePurge::owe();
        $database_goes = true;
        run_event();
        $database_goes = $schedule_unread = false;
        verify( owed() === $now + 300 && count( $scheduled ) === 1, 'the database goes away during the purge, it is tried again in five minutes: ' . $what );
        $site_purge_fails = false;
        run_event();
        verify( $scheduled === [] && $site_purges === [ 'owed', 'owed' ], 'and done once the database is back: ' . $what );
    }
    // 開始時讀不到排程清單、做完時又讀得到了：沒有做成就在這時排。
    prepare_fixture();
    YSCacheEnhancePurge::owe();
    $unreadable = $schedule_unread = true;
    $log = tempnam( sys_get_temp_dir(), 'ys-cache-log-' );
    register_shutdown_function( 'unlink', $log );
    $logs = [ ini_set( 'error_log', $log ), ini_set( 'log_errors', '1' ) ];
    run_event();
    ini_set( 'error_log', (string) $logs[0] );
    ini_set( 'log_errors', (string) $logs[1] );
    verify( $scheduled === [], 'nothing is written while the schedule cannot be read' );
    verify( substr_count( (string) file_get_contents( $log ), 'YS CACHE: ' ) === 1, 'the purge that is on no list any more is in the PHP error log' );
    $schedule_unread = false;
    prepare_fixture();
    YSCacheEnhancePurge::owe();
    $site_purge_fails = $schedule_unread = true;
    $database_returns = true;
    run_event();
    $database_returns = $schedule_unread = $site_purge_fails = false;
    verify( owed() === $now + 300, 'the database is back when the purge has failed: tried again in five minutes' );
    YSCacheEnhancePurge::cancel();
    // 一直做不成（設定的資料表壞了，只能讀）：每 5 分鐘一次，至少試一天，最多兩天，然後停止。每一次都清掉自己的整站，不能沒完沒了。
    foreach ( [ 'the settings can be read, the purge fails' => false, 'the settings cannot be read' => true ] as $what => $unread ) {
        prepare_fixture();
        $changed = $now;
        $unreadable = $unread;
        $site_purge_fails = true;
        YSCacheEnhancePurge::owe();
        for ( $runs = 0; $scheduled !== [] && $runs < 2000; $runs++ ) {
            run_event();
        }
        verify( $scheduled === [] && $now - $changed >= 86400 && $now - $changed <= 2 * 86400, 'a purge that never works is given up after one or two days: ' . $what );
        verify( count( $site_purges ) === ( $unread ? 0 : $runs ) && $runs <= 2 * 288, 'it is tried every five minutes until then: ' . $what );
        // 之後的改變照樣欠著，重新算起。
        $changed = $now;
        YSCacheEnhancePurge::owe();
        verify( owed() === $now + 60, 'a change after that is owed again: ' . $what );
        for ( $runs = 0; $scheduled !== [] && $runs < 2000; $runs++ ) {
            run_event();
        }
        verify( $now - $changed >= 86400, 'for a day at least: ' . $what );
    }
    // 壞掉的期間一直有人改內容：每一次改變都還有一天的時間，但始終只有一串在重試，不會越清越多。
    prepare_fixture();
    $site_purge_fails = true;
    $changed = $now;
    $times = [];
    foreach ( range( 1, 5 * 24 ) as $hour ) {
        $changed = $now;
        YSCacheEnhancePurge::owe();
        $until = $changed + 3600;
        while ( $scheduled !== [] && min( array_column( $scheduled, 'when' ) ) < $until ) {
            $before = count( $site_purges );
            run_event();
            $times[] = [ $now, count( $site_purges ) - $before ];
        }
        $now = $until;
    }
    $late = count( array_filter( $scheduled, static fn ( array $event ): bool => $event['recurs'] === 0 ) );
    verify( $late <= 2 && array_sum( array_column( $times, 1 ) ) <= 5 * 24 * 14, 'changes that keep coming do not add up to more and more purges: ' . array_sum( array_column( $times, 1 ) ) );
    while ( $scheduled !== [] && $now - $changed < 5 * 86400 ) {
        run_event();
    }
    verify( $scheduled === [] && $now - $changed >= 86400, 'the last change is tried for a day as well' );
    $site_purge_fails = false;
    prepare_fixture();
    $wpdb->rejectWrites = true;
    // 其他工作的參數是它的時間：照常處理佇列，不清整站。
    $responses = [ [ 'status' => 'ok', 'http' => 204 ] ];
    $wpdb->rejectWrites = false;
    content_change( $provider_settings );
    $running_worker = true;
    run_event();
    $running_worker = false;
    verify( $dispatched !== [] && $site_purges === [], 'the other jobs work as before' );

    $settings = prepare_fixture();
    $responses = [ [ 'status' => 'error', 'http' => 403 ] ];
    content_change( $settings );
    run_worker();
    verify( ! pending() && YSCacheEnhancePurge::lastResult()['status'] === 'error', 'HTTP 403 is terminal' );
    run_worker();
    verify( count( $dispatched ) === 1, 'HTTP 403 does not dispatch again' );

    $settings = prepare_fixture();
    $responses = [ [ 'status' => 'error', 'http' => 429 ] ];
    content_change( $settings );
    run_worker();
    $provider_settings['enhance']['domain_id'] = 'c9dc5866-52cf-4ce6-a91d-f7d06eb64692';
    run_worker();
    verify( count( $dispatched ) === 1 && ! pending(), 'obsolete target is discarded instead of clearing a different site' );

    $settings = prepare_fixture();
    $responses = [ [ 'status' => 'ok', 'http' => 204 ], [ 'status' => 'ok', 'http' => 204 ] ];
    $on_dispatch = static function () use ( $settings ): void {
        $GLOBALS['on_dispatch'] = null;
        content_change( $settings );
    };
    content_change( $settings );
    run_worker();
    verify( $dispatched === [ 'mutation-1' ] && ( pending()['change'] ?? '' ) === 'mutation-2', 'older completion preserves the newer generation' );
    verify( ! str_contains( json_encode( $wpdb->rows ), 'test-token' ), 'pending and result records do not store credentials' );
    run_worker();
    verify( $dispatched === [ 'mutation-1', 'mutation-2' ] && ! pending(), 'worker dispatches the newer generation' );

    prepare_fixture();
    $provider_settings['cdn'] = [
        [ 'provider' => 'bunny', 'enabled' => true, 'zone_id' => '7', 'token' => 'bunny-secret' ],
        [ 'provider' => 'gcore', 'enabled' => true, 'auto_purge' => 'off', 'zone_id' => '8', 'token' => 'gcore-secret' ],
        [ 'provider' => 'cloudflare', 'enabled' => true, 'auto_purge' => 'inherit', 'zone_id' => 'cf-zone', 'token' => 'cf-secret' ],
    ];
    $provider_settings['opcache'] = [ 'enabled' => true ];
    $purge_scope = 'all';
    $purge_settings = [
        'enhance' => $provider_settings['enhance'],
        'cdn' => [ $provider_settings['cdn'][0], $provider_settings['cdn'][2] ],
    ];
    $origin_ok = [ 'layer' => 'Enhance Nginx', 'status' => 'ok', 'http' => 204 ];
    $bunny_ok = [ 'layer' => 'Bunny CDN', 'status' => 'ok', 'http' => 204 ];
    $cloudflare_ok = [ 'layer' => 'Cloudflare', 'status' => 'ok', 'http' => 200 ];
    $responses = [
        [ $origin_ok, array_replace( $bunny_ok, [ 'status' => 'error', 'http' => 429 ] ) ],
        [ $origin_ok, $bunny_ok, $cloudflare_ok ],
    ];
    content_change( $provider_settings );
    run_worker();
    verify( YSCacheEnhancePurge::lastResult()['status'] === 'retry', 'temporary CDN failure retries the ordered chain' );
    verify( array_column( YSCacheEnhancePurge::lastResult()['layers'], 'layer' ) === [ 'Enhance Nginx', 'Bunny CDN' ], 'result includes only attempted layers in order' );
    verify( ! str_contains( json_encode( $wpdb->rows ), 'bunny-secret' ), 'CDN credentials stay outside job state' );
    run_worker();
    verify( $dispatched === [ 'mutation-1', 'mutation-1' ] && ! pending(), 'automatic CDN retry succeeds' );
    verify( YSCacheEnhancePurge::lastResult()['layers'] === [ $origin_ok, $bunny_ok, $cloudflare_ok ], 'success records all three layers in original order' );

    $responses = [ [ $origin_ok, array_replace( $bunny_ok, [ 'status' => 'error', 'http' => 503 ] ) ] ];
    content_change( $provider_settings );
    run_worker( pending()['next_run'] );
    $provider_settings['cdn'] = array_reverse( $provider_settings['cdn'] );
    run_worker();
    verify( count( $dispatched ) === 3 && ! pending(), 'changed CDN order discards obsolete retry' );

    prepare_fixture( [ 'enabled' => false ] );
    $provider_settings['litespeed'] = [ 'enabled' => true ];
    $provider_settings['cdn'] = [
        [ 'provider' => 'bunny', 'enabled' => true, 'zone_id' => '7' ],
        [ 'provider' => 'gcore', 'enabled' => true, 'auto_purge' => 'off', 'zone_id' => '8' ],
    ];
    $purge_scope = 'all';
    $purge_settings = [
        'enhance' => $provider_settings['enhance'],
        'cdn' => [ $provider_settings['cdn'][0] ],
        'litespeed' => $provider_settings['litespeed'],
    ];
    $native_ok = [ 'layer' => 'LiteSpeed Cache', 'status' => 'ok', 'http' => 400 ];
    $native_unconfirmed = [ 'layer' => 'LiteSpeed Cache', 'status' => 'error', 'http' => 400, 'retryable' => true ];
    $responses = [ [ $native_unconfirmed ], [ $native_ok, $bunny_ok ], [ $native_unconfirmed ] ];
    content_change( $provider_settings );
    run_worker();
    verify( YSCacheEnhancePurge::lastResult()['status'] === 'retry', 'unconfirmed native dispatch remains eligible for retry' );
    verify( YSCacheEnhancePurge::lastResult()['layers'] === [ $native_unconfirmed ], 'automatic job reports no CDN attempts while native dispatch is unconfirmed' );
    run_worker();
    verify( YSCacheEnhancePurge::lastResult()['layers'] === [ $native_ok, $bunny_ok ], 'retry clears LiteSpeed before CDN layers that follow the main setting' );
    content_change( $provider_settings );
    run_worker( pending()['next_run'] );
    $provider_settings['litespeed']['enabled'] = false;
    run_worker();
    verify( count( $dispatched ) === 3 && ! pending(), 'changing the origin owner discards the previous retry' );

    $settings = prepare_fixture();
    $wpdb->beforeInsert = static function () use ( $settings ): void {
        $GLOBALS['wpdb']->beforeInsert = null;
        $GLOBALS['now'] += 1;
        content_change( $settings );
    };
    $responses = [ $origin_ok ];
    content_change( $settings );
    verify( pending()['next_run'] === $now + 15, 'concurrent insert preserves the first committed deadline' );
    verify( count( array_filter( $scheduled, static fn ( array $event ): bool => ! $event['recurs'] ) ) === 1, 'concurrent saves schedule one first wake-up' );
    $scheduled = array_filter( $scheduled, static fn ( array $event ): bool => $event['recurs'] > 0 );
    run_worker();
    verify( count( $dispatched ) === 1 && ! pending(), 'recovery watchdog dispatches when a wake-up was lost' );

    $settings = prepare_fixture();
    $legacy_target = hash( 'sha256', wp_json_encode( [ $settings['enhance']['url'], $settings['enhance']['domain_id'], '' ] ) );
    YSCacheSettingsRepo::writePurgeRecord( 'enhance_purge_pending', [ 'target' => $legacy_target, 'change' => 'legacy', 'attempt' => 1 ] );
    $responses = [ $origin_ok ];
    $hooks['admin_init']();
    run_worker();
    verify( $dispatched === [ 'legacy' ] && ! pending(), 'older durable jobs are recovered without a schema change' );

    $settings = prepare_fixture();
    $responses = array_fill( 0, 24, [ 'status' => 'error', 'http' => 503 ] );
    content_change( $settings );
    $expires = $now + 86400;
    $delays = [];
    while ( pending() ) {
        $due = pending()['next_run'];
        run_worker( $due );
        if ( pending() ) {
            $delays[] = pending()['next_run'] - $due;
        }
    }
    verify( $now === $expires && count( $dispatched ) > 8, 'retryable outages get a final attempt at the full-day window' );
    verify( array_slice( $delays, 0, 3 ) === [ 30, 120, 300 ] && in_array( 14400, $delays, true ), 'backoff reaches hours without polling provider on each page view' );
    verify( YSCacheEnhancePurge::lastResult()['status'] === 'error' && YSCacheEnhancePurge::lastResult()['next_attempt'] === 0, 'expiry reports a terminal error and no due retry' );

    $settings = prepare_fixture();
    $responses = [ [ 'status' => 'error', 'http' => 503 ], [ 'status' => 'ok', 'http' => 200 ] ];
    content_change( $settings );
    $expiry = $now + 86400;
    run_worker( pending()['next_run'] );
    $on_dispatch = static function (): void {
        $GLOBALS['last_claim'] = pending();
    };
    run_worker( $expiry + 300 );
    verify( count( $dispatched ) === 2 && ! pending() && YSCacheEnhancePurge::lastResult()['status'] === 'ok', 'a late worker actually purges after the deadline' );
    YSCacheSettingsRepo::writePurgeRecord( 'enhance_purge_pending', $last_claim );
    run_worker( $last_claim['next_run'] );
    verify( count( $dispatched ) === 2 && ! pending() && YSCacheEnhancePurge::lastResult()['status'] === 'error', 'an interrupted final attempt cannot cause unbounded repeat dispatch' );

    $old_settings = prepare_fixture();
    content_change( $old_settings );
    $provider_settings['enhance']['domain_id'] = 'c9dc5866-52cf-4ce6-a91d-f7d06eb64692';
    content_change( $provider_settings );
    $new_target = pending();
    content_change( $old_settings );
    verify( pending() === $new_target, 'a stale settings request cannot replace a newer provider target' );
    // 重讀失敗：分不出哪一份設定比較新。排好的工作不動，等讀得到時再清整站。
    $before = $scheduled;
    $unreadable = true;
    content_change( $old_settings );
    verify( pending() === $new_target && count( array_diff_key( $scheduled, $before ) ) === 1, 'which provider is newer cannot be told: the queued job stays, and the site is purged later' );
    $unreadable = false;
    $scheduled = $before;
    YSCacheEnhancePurge::cancel();
    verify( ! pending() && $scheduled === [], 'cancel removes the durable job and all wake-ups' );

    prepare_fixture( [ 'enabled' => false ] );
    $local_cache = true;
    $responses = array_fill( 0, 4, [ 'status' => 'skipped', 'http' => 0 ] );
    $stock_urls = array_map( static fn ( int $index ): string => "https://shop.example.test/products/example-{$index}/", range( 1, 45 ) );
    stock_change( array_slice( $stock_urls, 0, 30 ) );
    $stock_due = pending( true )['next_run'];
    $now += 12;
    stock_change( array_slice( $stock_urls, 20 ) );
    verify( ! pending() && count( pending( true )['urls'] ) === 45 && pending( true )['next_run'] === $stock_due && ! $stock_dispatched, 'stock only accumulates unique URLs in its own fixed window' );
    $on_dispatch = static function () use ( $stock_urls ): void {
        $GLOBALS['on_dispatch'] = null;
        stock_change( [ $stock_urls[0] ] );
    };
    run_worker( $stock_due );
    verify( count( pending( true )['urls'] ) === 26 && pending( true )['next_run'] === $stock_due + 60, 'stock keeps the unprocessed URLs and a URL edited during dispatch' );
    run_worker( pending( true )['next_run'] );
    run_worker( pending( true )['next_run'] );
    verify( array_column( $stock_dispatched, 1 ) === array_fill( 0, 3, [ 'enhance' => $provider_settings['enhance'], 'cdn' => [] ] ), 'stock worker does not enable an unrelated provider' );
    verify( count( array_unique( array_merge( ...array_column( $stock_dispatched, 0 ) ) ) ) === 45 && ! pending( true ) && ! $dispatched, 'stock completes every target without a full-site purge' );
    verify( YSCacheEnhancePurge::lastResult()['scope'] === 'stock' && YSCacheEnhancePurge::lastResult()['status'] === 'skipped', 'benign scoped skips report completion as skipped' );

    prepare_fixture( [ 'enabled' => false ] );
    $local_cache = true;
    $stock_batch_limit = 3;
    $responses = array_fill( 0, 2, [ 'status' => 'ok', 'http' => 200 ] );
    stock_change( array_slice( $stock_urls, 0, 5 ) );
    run_worker( pending( true )['next_run'] );
    verify( count( $stock_dispatched[0][0] ) === 3 && count( pending( true )['urls'] ) === 2, 'provider fanout limits the full job, not just the payload' );
    run_worker( pending( true )['next_run'] );
    verify( count( $stock_dispatched[1][0] ) === 2 && ! pending( true ), 'remaining targets run in the next stock window' );

    prepare_fixture( [ 'enabled' => false ] );
    $local_cache = true;
    $stock_batch_limit = 3;
    $responses = array_fill( 0, 2, [ 'status' => 'ok', 'http' => 200 ] );
    stock_change( array_slice( $stock_urls, 0, 5 ) );
    run_worker( $now + 90000 );
    run_worker( pending( true )['next_run'] );
    verify( count( $stock_dispatched ) === 2 && ! pending( true ), 'delayed stock work processes every batch after the deadline' );

    prepare_fixture( [ 'enabled' => false ] );
    $provider_settings['alias_hosts'] = [ 'de.shop.example.test' ];
    $provider_settings['cdn'] = [
        [ 'provider' => 'cloudflare', 'enabled' => true, 'zone_id' => 'canonical-zone' ],
        [ 'provider' => 'cloudflare', 'enabled' => true, 'zone_id' => 'alias-zone', 'hostname' => 'de.shop.example.test', 'auto_purge' => 'off', 'token' => 'alias-secret' ],
    ];
    $purge_settings = [
        'enhance' => $provider_settings['enhance'],
        'cdn' => [ $provider_settings['cdn'][0] ],
        'alias_hosts' => $provider_settings['alias_hosts'],
        'cdn_topology' => $provider_settings['cdn'],
    ];
    $purge_scope = 'all';
    $responses = [ $cloudflare_ok, [] ];
    content_change( $provider_settings );
    stock_change( [ $stock_urls[0] ] );
    verify( pending( true )['next_run'] - pending()['next_run'] === 45, 'whole-site and stock queues have independent deadlines' );
    run_worker( pending()['next_run'] );
    run_worker( pending( true )['next_run'] );
    verify( count( $dispatched ) === 1 && count( $stock_dispatched ) === 1 && $stock_dispatched[0][1] === $purge_settings, 'stock and full receive complete target topology and only inherited purge layers' );
    verify( YSCacheEnhancePurge::lastResult()['status'] === 'skipped' && ! str_contains( json_encode( $wpdb->rows ), 'alias-secret' ), 'empty targets are benign and credentials are not persisted in queue state' );
    stock_change( [ $stock_urls[0] ] );
    $provider_settings['cdn'][1]['zone_id'] = 'different-manual-zone';
    run_worker( pending( true )['next_run'] );
    verify( count( $stock_dispatched ) === 1 && ! pending( true ), 'a changed manual alias route invalidates an older job target' );

    prepare_fixture( [ 'enabled' => false ] );
    $provider_settings['nginx'] = [ 'enabled' => true, 'rules_verified' => true ];
    $purge_scope = 'all';
    $purge_settings = [ 'enhance' => $provider_settings['enhance'], 'cdn' => [], 'nginx' => $provider_settings['nginx'] ];
    $nativeNginx = [ 'layer' => 'Nginx', 'status' => 'ok', 'http' => 204 ];
    $responses = [ $nativeNginx, $nativeNginx ];
    content_change( $provider_settings );
    verify( ! empty( pending() ) && ! $dispatched, 'Nginx-only sites queue full clearing in the background' );
    run_worker( pending()['next_run'] );
    verify( count( $dispatched ) === 1 && ! pending(), 'Nginx-only full worker dispatch succeeds without CDN' );
    stock_change( [ $stock_urls[0] ] );
    run_worker( pending( true )['next_run'] );
    verify( $stock_dispatched === [ [ [ $stock_urls[0] ], $purge_settings ] ], 'Nginx-only stock worker sends the exact URL scope' );
    content_change( $provider_settings );
    $nginx_fingerprint = 'reconfigured-host';
    run_worker( pending()['next_run'] );
    verify( count( $dispatched ) === 1 && ! pending(), 'A pending job cannot clear a different Nginx listener' );

    // 從 beta.5 手動升級：網站位址是 http、由代理提供 https 時，beta.5 的網頁請求以 home_url()（https）算 Nginx 的身分。
    // 升級前排入的工作換成目前的身分照常執行；升級後的變更與它合併，排入的頁面不會遺失。
    $responses = [ $nativeNginx, $nativeNginx ];
    $nginx_fingerprint = 'beta5-https-home';
    $nginx_legacy = '';
    stock_change( [ $stock_urls[0] ] );
    content_change( $provider_settings );
    $beta5Target = pending( true )['target'];
    $nginx_fingerprint = 'home-option-http';
    $nginx_legacy = 'beta5-https-home';
    stock_change( [ $stock_urls[1] ] );
    verify( pending( true )['target'] !== $beta5Target && array_keys( pending( true )['urls'] ) === [ $stock_urls[0], $stock_urls[1] ],
        'A stock change after the upgrade merges into the job queued before it' );
    // 庫存工作的合併視窗比整站工作長：輪到它時兩筆都執行。
    run_worker( pending( true )['next_run'] );
    verify( end( $stock_dispatched )[0] === [ $stock_urls[0], $stock_urls[1] ] && ! pending( true ), 'The merged stock job runs with every page' );
    verify( count( $dispatched ) === 2 && ! pending(), 'A full job queued before the upgrade still runs' );
    // 舊身分也對不上（例如連接埠改了）時照常刪掉。
    $nginx_fingerprint = 'beta5-https-home';
    $nginx_legacy = '';
    content_change( $provider_settings );
    $nginx_fingerprint = 'home-option-http';
    $nginx_legacy = 'another-listener';
    run_worker( pending()['next_run'] );
    verify( count( $dispatched ) === 2 && ! pending(), 'A job from another listener is still dropped after the upgrade' );
    unset( $nginx_fingerprint, $nginx_legacy );

    // 快取標籤找到的頁面：只有本機快取時已經清完，不必排隊，也不限數量。
    $tagged_pages = static fn ( array $urls ) => YSCacheEnhancePurge::onTaggedPages( \YangSheep\Cache\YSCache::settings(), $urls );
    $room = static fn (): int => YSCacheEnhancePurge::room( \YangSheep\Cache\YSCache::settings() );
    prepare_fixture( [ 'enabled' => false ] );
    $local_cache = true;
    $tagged_pages( [ $stock_urls[0] ] );
    verify( ! pending( true ) && ! $scheduled && $room() === PHP_INT_MAX, 'tagged pages need no queue when only the local cache stores pages' );
    // 這個 CDN 不自動清除：同樣沒有要送的地方。
    $provider_settings['cdn'] = [ [ 'provider' => 'bunny', 'enabled' => true, 'zone_id' => '7', 'auto_purge' => 'off' ] ];
    $tagged_pages( [ $stock_urls[0] ] );
    verify( ! pending( true ) && $room() === PHP_INT_MAX, 'a CDN without automatic purging receives no tagged pages' );
    // 有 CDN 時排進庫存變更用的佇列；還放得下的數量讓下一次執行就全部送完，以實際要清除的服務計算。
    $provider_settings['cdn'][] = [ 'provider' => 'cloudflare', 'enabled' => true, 'zone_id' => 'cf-zone' ];
    verify( $room() === 20, 'a run of the queue takes at most 20 pages' );
    verify( $batch_providers === [ 'enhance' => $provider_settings['enhance'], 'cdn' => [ $provider_settings['cdn'][1] ] ], 'the batch limit counts only the layers that are purged automatically' );
    $stock_batch_limit = 5;
    verify( $room() === 5, 'a provider with a smaller batch leaves less room' );
    $tagged_pages( [] );
    verify( ! pending( true ) && ! $scheduled, 'no page, no job' );
    $tagged_pages( array_slice( $stock_urls, 0, 3 ) );
    verify( array_keys( pending( true )['urls'] ) === array_slice( $stock_urls, 0, 3 ) && ! pending() && $room() === 2, 'tagged pages wait in the page queue' );
    stock_change( array_slice( $stock_urls, 2, 5 ) );
    verify( count( pending( true )['urls'] ) === 7 && $room() === 0, 'no room is left while more pages wait than one run takes' );
    $responses = [ $cloudflare_ok, $cloudflare_ok ];
    run_worker( pending( true )['next_run'] );
    verify( $stock_dispatched[0][0] === array_slice( $stock_urls, 0, 5 ) && $room() === 3, 'the worker purges the tagged pages at the CDN' );
    run_worker( pending( true )['next_run'] );
    verify( ! pending( true ) && $room() === 5 && ! $dispatched, 'tagged pages never purge the whole site' );
    // 只有 Nginx 或 LiteSpeed 時也一樣。
    foreach ( [ 'nginx', 'litespeed' ] as $layer ) {
        prepare_fixture( [ 'enabled' => false ] );
        $provider_settings[ $layer ] = [ 'enabled' => true ];
        $tagged_pages( [ $stock_urls[0] ] );
        verify( array_keys( pending( true )['urls'] ?? [] ) === [ $stock_urls[0] ] && $room() === 19, 'tagged pages reach ' . $layer );
    }

    // 很多訂單在同一刻完成：每次寫入前都被別人搶先。前兩次馬上再試，之後錯開一點，頁面照樣排得進去，不必欠一次整站清除。
    prepare_fixture();
    stock_change( [ $stock_urls[0] ] );
    $wpdb->rivals = 7;
    stock_change( [ $stock_urls[1] ] );
    verify( isset( pending( true )['urls'][ $stock_urls[0] ], pending( true )['urls'][ $stock_urls[1] ] ) && count( pending( true )['urls'] ) === 9 && owed() === null,
        'a page is recorded although others keep writing' );
    verify( count( $pauses ) === 6 && min( $pauses ) >= 1000 && max( $pauses ) <= 20000 && count( array_unique( $pauses ) ) > 1, 'the later attempts wait a moment, not all for the same time' );
    prepare_fixture();
    stock_change( [ $stock_urls[0] ] );
    stock_change( [ $stock_urls[1] ] );
    verify( $pauses === [], 'nobody waits as long as nobody else writes' );

    // 停用外掛：WordPress 先叫停用的掛鉤，接著才改 active_plugins、結束請求，這兩步都會再送來一次整站清除（YSCacheEarly、YSCacheInvalidation）。
    // 之後沒有人執行佇列：當場清一次，不排入，也不欠。只放圖片與樣式檔的 CDN 沒有頁面，不必清。
    $settings = prepare_fixture();
    $provider_settings['cdn'] = [ [ 'provider' => 'bunny', 'enabled' => true, 'zone_id' => '7' ], [ 'provider' => 'gcore', 'enabled' => true, 'zone_id' => '8', 'auto_purge' => 'off' ],
        [ 'provider' => 'bunny', 'enabled' => true, 'zone_id' => '9', 'scope' => 'static' ] ];
    content_change( $provider_settings );
    YSCacheEnhancePurge::owe();
    verify( pending() !== [] && count( $scheduled ) === 3, 'jobs that wait when the plugin is switched off' );
    $switched_off = true;
    $on_dispatch = static function (): void {
        throw new RuntimeException( 'The CDN library failed' );
    };
    YSCacheEnhancePurge::deactivate();
    stock_change( [ $stock_urls[0] ] );
    YSCacheEnhancePurge::owe();
    verify( ! pending() && ! pending( true ) && ! $scheduled && ! $sent_at_once, 'switching the plugin off cancels the jobs' );
    content_change( $provider_settings );
    content_change( $provider_settings );
    verify( $sent_at_once === [ [ [ 'enhance' => $settings['enhance'], 'cdn' => [ $provider_settings['cdn'][0] ] ], 'all' ] ], 'the server and the CDN are purged once, at once' );
    verify( ! pending() && ! pending( true ) && ! $scheduled, 'and nothing is left behind, although that purge failed' );
    verify( preg_match( '~register_deactivation_hook\( __FILE__, static function \(\): void \{[^}]*YSCacheEnhancePurge::deactivate\(\);~', (string) file_get_contents( dirname( __DIR__ ) . '/ys-cache.php' ) ) === 1,
        'the deactivation hook calls it' );
    // 多站網路在同一個請求裡逐站停用（命令列、維護工具）：每個站各清一次。還開著的站照常排入佇列。
    $on_dispatch = null;
    $sent_at_once = [];
    $blog = 2;
    content_change( $provider_settings );
    verify( pending() !== [] && $sent_at_once === [], 'another site of the network is still on' );
    YSCacheEnhancePurge::deactivate();
    content_change( $provider_settings );
    $blog = 1;
    content_change( $provider_settings );
    verify( count( $sent_at_once ) === 1 && ! pending() && ! $scheduled, 'every site of a network is purged once' );
    // 同一個請求裡停用之後又啟用：回到平常的樣子，之後再停用也一樣清一次。
    YSCacheEnhancePurge::activate();
    content_change( $provider_settings );
    YSCacheEnhancePurge::owe();
    verify( pending() !== [] && owed() !== null && count( $sent_at_once ) === 1, 'switched on again: changes wait in the queue' );
    YSCacheEnhancePurge::deactivate();
    // 命令列清不了 LiteSpeed：不能因此連 CDN 都沒清。清得了時先清它。
    $provider_settings['litespeed'] = [ 'enabled' => true ];
    $litespeed_here = false;
    $sent_at_once = [];
    content_change( $provider_settings );
    verify( array_keys( $sent_at_once[0][0] ) === [ 'enhance', 'cdn' ] && ! $scheduled, 'LiteSpeed cannot be purged from here: the CDN still is' );
    YSCacheEnhancePurge::activate();
    YSCacheEnhancePurge::deactivate();
    $litespeed_here = true;
    content_change( $provider_settings );
    verify( array_keys( $sent_at_once[1][0] ) === [ 'enhance', 'cdn', 'litespeed' ], 'LiteSpeed can be purged from here' );
    YSCacheEnhancePurge::activate();
    $switched_off = false;

    echo "Automatic origin and CDN purge checks passed.\n";
}
