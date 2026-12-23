<?php
// OPcache 與物件快取（Redis）的定期整理（YSCacheUpkeep）。OPcache、Redis、時間與資料庫都是替身。這裡確認：
// - 每小時最多看一次，看的時候才讀 OPcache 與 Redis；兩個請求同時到期只有一個做；命令列（有自己的 OPcache）不做。
// - OPcache：滿了、在離峰時段才重設，一天最多一次；重設後第一次檢查又滿了就停七天，或等主機改了上限；每天、每週、關閉。
// - 物件快取：會自己淘汰舊資料的 Redis 不動；接近上限、或沒有上限而超過設定值時在離峰清除，快塞住時立刻清；清了沒用就停；
//   PHP 的 session 也放在 Redis 時不自動清；讀不到用量的物件快取只照固定週期清。
// - 先記下再清；物件快取壞掉、讀到舊紀錄時不會重複清；任何錯誤都不影響訪客的請求。

namespace YangSheep\Cache {
    /** 測試裡的時間。 */
    function time(): int {
        return $GLOBALS['now'];
    }

    function usleep( int $microseconds ): void {
        $GLOBALS['slept'] += $microseconds;
        foreach ( $GLOBALS['after_sleep'] as $change ) {
            $change();
        }
    }

    function function_exists( string $name ): bool {
        return ! in_array( $name, $GLOBALS['missing_functions'], true ) && ( str_starts_with( $name, 'opcache_' ) || \function_exists( $name ) );
    }

    function ini_get( string $name ) {
        return $GLOBALS['ini'][ $name ] ?? \ini_get( $name );
    }

    function opcache_get_status( bool $scripts = true ) {
        $GLOBALS['log'][] = 'read opcache';
        if ( $scripts ) {
            throw new \RuntimeException( 'the list of every cached file is never needed' );
        }
        if ( $GLOBALS['opcache'] instanceof \Throwable ) {
            throw $GLOBALS['opcache'];
        }
        return $GLOBALS['opcache'];
    }

    function opcache_reset(): bool {
        $GLOBALS['log'][] = 'reset opcache';
        $GLOBALS['saved_before'][] = $GLOBALS['database'][ YSCacheUpkeep::OPTION ]['next'] ?? null;
        return $GLOBALS['reset_allowed'];
    }

    function wp_using_ext_object_cache(): bool {
        return $GLOBALS['external_cache'];
    }

    function wp_cache_flush(): bool {
        $GLOBALS['log'][] = 'flush object cache';
        $GLOBALS['saved_before'][] = $GLOBALS['database'][ YSCacheUpkeep::OPTION ]['next'] ?? null;
        if ( isset( $GLOBALS['on_flush'] ) ) {
            ( $GLOBALS['on_flush'] )();
        }
        return true;
    }

    final class YSCache {
        public static array $settings = [];

        public static function settings(): array {
            return self::$settings;
        }
    }

    final class YSCacheStorage {
        public static bool $commandLine = false;

        public static function commandLine(): bool {
            return self::$commandLine;
        }
    }

    final class YSCacheCatchUp {
        public static bool $free = true;

        public static function acquire( int $now, string $option, int $seconds ): bool {
            $GLOBALS['log'][] = 'lock ' . $option;
            return self::$free;
        }
    }
}

namespace {
    use YangSheep\Cache\YSCache;
    use YangSheep\Cache\YSCacheCatchUp;
    use YangSheep\Cache\YSCacheStorage;
    use YangSheep\Cache\YSCacheUpkeep;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    define( 'ABSPATH', sys_get_temp_dir() . '/' );
    const MB = 1048576;

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
        }
    }
    function verify( bool $condition, string $message ): void {
        if ( ! $condition ) {
            throw new RuntimeException( $message );
        }
    }

    function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): void {
        $GLOBALS['actions'][ $hook ][] = $callback;
    }
    function __( string $text, string $domain = '' ): string {
        return $text;
    }
    function _n( string $one, string $many, int $count, string $domain = '' ): string {
        return $count === 1 ? $one : $many;
    }
    function number_format_i18n( $number, int $decimals = 0 ): string {
        return number_format( (float) $number, $decimals );
    }
    function size_format( $bytes, int $decimals = 0 ): string {
        return round( $bytes / MB ) . ' MB';
    }
    function human_time_diff( int $from, int $to ): string {
        return round( ( $to - $from ) / 60 ) . ' mins';
    }
    /** 網站時區是台北。 */
    function wp_date( string $format, ?int $timestamp = null ): string {
        return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( new DateTimeZone( 'Asia/Taipei' ) )->format( $format );
    }
    function maybe_unserialize( $value ) {
        return is_string( $value ) ? unserialize( $value, [ 'allowed_classes' => false ] ) : $value;
    }
    function get_option( string $name, $default = false ) {
        return $GLOBALS['cached_options'][ $name ] ?? $default;
    }
    function update_option( string $name, $value, $autoload = null ): bool {
        expect_same( true, $autoload, 'the state is loaded with the other options, so an ordinary request needs no extra query' );
        $GLOBALS['database'][ $name ] = $value;
        if ( ! $GLOBALS['cache_stuck'] ) {
            $GLOBALS['cached_options'][ $name ] = $value;
        }
        return true;
    }
    function delete_option( string $name ): bool {
        unset( $GLOBALS['database'][ $name ], $GLOBALS['cached_options'][ $name ] );
        $GLOBALS['deleted'][] = $name;
        return true;
    }

    final class FakeWpdb {
        public string $options = 'wp_options';

        public function prepare( string $query, ...$args ): string {
            return $query . "\0" . json_encode( $args );
        }

        public function get_var( string $prepared ) {
            $name = json_decode( explode( "\0", $prepared, 2 )[1], true )[0];
            return isset( $GLOBALS['database'][ $name ] ) ? serialize( $GLOBALS['database'][ $name ] ) : null;
        }
    }

    /** PhpRedis 的 info()：一層陣列，值多半是字串。 */
    class FakeRedis {
        public array $memory = [];
        public ?Throwable $failure = null;

        public function info( string $section ) {
            $GLOBALS['log'][] = 'read redis';
            expect_same( 'memory', $section, 'only the memory section is asked for' );
            if ( $this->failure !== null ) {
                throw $this->failure;
            }
            return $this->memory;
        }
    }

    /** Redis Object Cache 的 drop-in。 */
    final class FakeRedisObjectCache {
        public bool $connected = true;

        public function __construct( private object $client ) {}

        public function redis_status(): bool {
            return $this->connected;
        }

        public function redis_instance(): object {
            return $this->client;
        }
    }

    /** PhpRedis 的叢集連線：info() 的第一個參數是鍵，回答的是存那個鍵的那一台。 */
    final class RedisCluster {
        public function info( string $key ): array {
            return [ 'used_memory' => (string) ( 5000 * MB ), 'maxmemory' => '0', 'maxmemory_policy' => 'noeviction' ];
        }
    }

    /** WP Redis（Pantheon）的 drop-in：連線在公開的屬性。 */
    final class FakeWpRedis {
        public bool $is_redis_connected = true;

        public function __construct( public ?object $redis ) {}
    }

    function at( string $time ): int {
        return ( new DateTimeImmutable( $time, new DateTimeZone( 'Asia/Taipei' ) ) )->getTimestamp();
    }

    function opcache( bool $full, array $change = [] ): array {
        return array_replace_recursive( [
            'opcache_enabled' => true,
            'cache_full' => $full,
            'restart_pending' => false,
            'restart_in_progress' => false,
            'memory_usage' => [ 'used_memory' => ( $full ? 127 : 90 ) * MB, 'free_memory' => ( $full ? 0 : 37 ) * MB, 'wasted_memory' => MB, 'current_wasted_percentage' => 0.8 ],
            'opcache_statistics' => [ 'num_cached_scripts' => 3000, 'num_cached_keys' => 5000, 'max_cached_keys' => 16229, 'opcache_hit_rate' => $full ? 55.3 : 99.9 ],
        ], $change );
    }

    /** 每個情境從頭開始：沒有紀錄、OPcache 沒滿、沒有物件快取。 */
    function fresh( array $settings = [] ): void {
        $GLOBALS['now'] = at( '2026-12-23 12:00' );
        $GLOBALS['wpdb'] = new FakeWpdb();
        $GLOBALS['wp_object_cache'] = new stdClass();
        foreach ( [ 'log', 'saved_before', 'actions', 'database', 'cached_options', 'deleted', 'missing_functions', 'after_sleep' ] as $list ) {
            $GLOBALS[ $list ] = [];
        }
        unset( $GLOBALS['on_flush'] );
        $GLOBALS['slept'] = 0;
        $GLOBALS['ini'] = [ 'opcache.memory_consumption' => '128', 'opcache.max_accelerated_files' => '10000', 'session.save_handler' => 'files' ];
        $GLOBALS['opcache'] = opcache( false );
        $GLOBALS['reset_allowed'] = true;
        $GLOBALS['external_cache'] = false;
        $GLOBALS['cache_stuck'] = false;
        YSCacheStorage::$commandLine = false;
        YSCacheCatchUp::$free = true;
        YSCache::$settings = $settings + YSCacheUpkeep::sanitize( [] );
    }

    /** 一個載入 WordPress 的網頁請求在 $time 結束；回傳它清了什麼。 */
    function visit( string $time ): array {
        $GLOBALS['now'] = at( $time );
        $GLOBALS['log'] = [];
        YSCacheUpkeep::maybeRun();
        return array_values( array_filter( $GLOBALS['log'], static fn ( string $entry ): bool => str_starts_with( $entry, 'reset' ) || str_starts_with( $entry, 'flush' ) ) );
    }

    function redis( int $megabytes, int $limit = 0, string $policy = 'noeviction' ): FakeRedis {
        $client = new FakeRedis();
        $client->memory = [ 'used_memory' => (string) ( $megabytes * MB ), 'maxmemory' => (string) ( $limit * MB ), 'maxmemory_policy' => $policy ];
        $GLOBALS['external_cache'] = true;
        $GLOBALS['wp_object_cache'] = new FakeRedisObjectCache( $client );
        // 清除之後只剩 5 MB。
        $GLOBALS['on_flush'] = static function () use ( $client ): void {
            $client->memory['used_memory'] = (string) ( 5 * MB );
        };
        return $client;
    }

    require dirname( __DIR__ ) . '/src/YSCacheUpkeep.php';

    const RESET = [ 'reset opcache' ];
    const FLUSH = [ 'flush object cache' ];

    try {
        // 設定：看不懂的值用預設。
        $defaults = [ 'opcache_upkeep' => 'full', 'object_upkeep' => 'full', 'object_limit_mb' => 256, 'upkeep_hour' => 5 ];
        expect_same( $defaults, YSCacheUpkeep::sanitize( [] ), 'defaults' );
        expect_same( $defaults, YSCacheUpkeep::sanitize( [ 'opcache_upkeep' => 'hourly', 'object_upkeep' => [ 'x' ], 'object_limit_mb' => 'a lot', 'upkeep_hour' => 24 ] ), 'unknown values fall back to the defaults' );
        expect_same( [ 'opcache_upkeep' => 'weekly', 'object_upkeep' => 'off', 'object_limit_mb' => 32, 'upkeep_hour' => 0 ],
            YSCacheUpkeep::sanitize( [ 'opcache_upkeep' => 'weekly', 'object_upkeep' => 'off', 'object_limit_mb' => '1', 'upkeep_hour' => '0' ] ), 'known values are kept and a tiny limit is raised' );
        expect_same( 65536, YSCacheUpkeep::sanitize( [ 'object_limit_mb' => 9999999 ] )['object_limit_mb'], 'a huge limit is lowered' );
        expect_same( array_keys( $defaults ), YSCacheUpkeep::KEYS, 'the list of setting names matches the settings' );

        // 掛在請求結束時；命令列有自己的 OPcache，不掛。
        fresh();
        YSCacheUpkeep::register();
        expect_same( [ [ YSCacheUpkeep::class, 'maybeRun' ] ], $GLOBALS['actions']['shutdown'] ?? [], 'every request that loads WordPress checks when it ends' );
        fresh();
        YSCacheStorage::$commandLine = true;
        YSCacheUpkeep::register();
        expect_same( [], $GLOBALS['actions'], 'the command line never checks' );

        // 每小時最多看一次。
        fresh();
        visit( '2026-12-23 12:00' );
        expect_same( [ 'lock ' . YSCacheUpkeep::LOCK_OPTION, 'read opcache' ], $GLOBALS['log'], 'the first request looks' );
        visit( '2026-12-23 12:59' );
        expect_same( [], $GLOBALS['log'], 'within the hour nothing is read, not even the lock' );
        visit( '2026-12-23 13:00' );
        expect_same( [ 'lock ' . YSCacheUpkeep::LOCK_OPTION, 'read opcache' ], $GLOBALS['log'], 'an hour later it looks again' );
        fresh();
        YSCacheCatchUp::$free = false;
        visit( '2026-12-23 12:00' );
        expect_same( [ 'lock ' . YSCacheUpkeep::LOCK_OPTION ], $GLOBALS['log'], 'another request already holds the lock' );

        // OPcache：滿了才重設，而且等到離峰（05:00 起三小時，網站時區），一天一次。
        fresh();
        expect_same( [], visit( '2026-12-24 05:10' ), 'OPcache with room left is not reset' );
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        expect_same( [], visit( '2026-12-23 14:00' ), 'a full OPcache waits for the quiet hours' );
        expect_same( [], visit( '2026-12-24 04:58' ), 'just before the quiet hours' );
        expect_same( RESET, visit( '2026-12-24 05:58' ), 'a full OPcache is reset during the quiet hours' );
        verify( $GLOBALS['saved_before'][0] === at( '2026-12-24 06:58' ), 'the check is recorded before the reset' );
        $GLOBALS['opcache'] = opcache( false );
        expect_same( [], visit( '2026-12-24 06:59' ), 'room again' );
        $GLOBALS['opcache'] = opcache( true );
        expect_same( [], visit( '2026-12-24 07:59' ), 'full again within the same quiet hours: once a day is enough' );
        expect_same( [], visit( '2026-12-24 13:00' ), 'and it is not reset during the day' );
        expect_same( RESET, visit( '2026-12-25 05:00' ), 'the next morning it is reset again' );
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        expect_same( RESET, visit( '2026-12-24 07:59' ), 'the last minute of the quiet hours' );
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        expect_same( [], visit( '2026-12-24 08:00' ), 'the quiet hours are over' );
        fresh( [ 'upkeep_hour' => 23 ] );
        $GLOBALS['opcache'] = opcache( true );
        expect_same( RESET, visit( '2026-12-24 01:59' ), 'quiet hours run past midnight' );
        fresh();
        $GLOBALS['opcache'] = opcache( false, [ 'opcache_statistics' => [ 'num_cached_keys' => 16229 ] ] );
        expect_same( RESET, visit( '2026-12-24 05:10' ), 'no room for another file name counts as full' );

        // 重設後第一次檢查又滿了：檔案本來就放不下，再重設也沒用。停七天，或等主機改了上限。
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        expect_same( RESET, visit( '2026-12-24 05:00' ), 'reset' );
        expect_same( [], visit( '2026-12-24 06:10' ), 'full again an hour later' );
        expect_same( [], visit( '2026-12-25 05:00' ), 'a reset that does not help is not repeated' );
        $advice = implode( ' ', YSCacheUpkeep::advice() );
        verify( str_contains( $advice, 'opcache.memory_consumption' ) && str_contains( $advice, '128 MB' ), 'the advice names the setting and its present value: ' . $advice );
        verify( str_contains( $advice, '70 mins' ), 'and how soon it was full again: ' . $advice );
        $GLOBALS['ini']['opcache.memory_consumption'] = '256';
        expect_same( RESET, visit( '2026-12-26 05:00' ), 'a new limit gives resetting another chance' );
        expect_same( [], visit( '2026-12-26 06:10' ), 'full again' );
        expect_same( [], visit( '2027-01-02 05:00' ), 'six days and 23 hours later it still waits' );
        expect_same( RESET, visit( '2027-01-02 06:10' ), 'after seven days it tries once more' );

        // 重設後過了好幾個小時才又滿：第二天照樣重設，但請主機加大。
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        visit( '2026-12-24 05:00' );
        $GLOBALS['opcache'] = opcache( false );
        visit( '2026-12-24 06:00' );
        expect_same( [], YSCacheUpkeep::advice(), 'room left: nothing to advise' );
        $GLOBALS['opcache'] = opcache( true );
        visit( '2026-12-24 11:00' );
        verify( str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'opcache.memory_consumption' ), 'full again on the same day: the limit is too low' );
        expect_same( RESET, visit( '2026-12-25 05:00' ), 'but the reset does help for some hours, so it goes on' );
        // 撐了好幾天才滿：每天的整理就夠了，不必請主機加大。
        $GLOBALS['opcache'] = opcache( false );
        visit( '2026-12-25 06:00' );
        $GLOBALS['opcache'] = opcache( true );
        visit( '2026-12-28 11:00' );
        expect_same( [], YSCacheUpkeep::advice(), 'full after three days: the resets are enough' );
        // 檔案名稱的數量先到上限時，該加大的是另一個設定。
        fresh();
        $GLOBALS['opcache'] = opcache( true, [ 'opcache_statistics' => [ 'num_cached_keys' => 16229 ] ] );
        visit( '2026-12-24 05:00' );
        visit( '2026-12-24 06:10' );
        verify( str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'opcache.max_accelerated_files' ), 'the advice names the limit that was reached' );

        // 每天、每週、關閉。
        fresh( [ 'opcache_upkeep' => 'daily' ] );
        expect_same( [], visit( '2026-12-23 20:00' ), 'a daily reset waits for the quiet hours' );
        expect_same( RESET, visit( '2026-12-24 05:00' ), 'every day, full or not' );
        expect_same( [], visit( '2026-12-24 06:10' ), 'once a day' );
        expect_same( RESET, visit( '2026-12-25 05:00' ), 'the next day' );
        fresh( [ 'opcache_upkeep' => 'daily' ] );
        $GLOBALS['opcache'] = opcache( true );
        visit( '2026-12-24 05:00' );
        visit( '2026-12-24 06:10' );
        expect_same( RESET, visit( '2026-12-25 05:00' ), 'a schedule the owner chose is kept even when resetting does not help' );
        fresh( [ 'opcache_upkeep' => 'weekly' ] );
        expect_same( RESET, visit( '2026-12-24 05:30' ), 'weekly' );
        expect_same( [], visit( '2026-12-30 05:00' ), 'six days later' );
        expect_same( RESET, visit( '2026-12-31 05:00' ), 'seven days later' );
        fresh( [ 'opcache_upkeep' => 'off' ] );
        $GLOBALS['opcache'] = opcache( true );
        expect_same( [], visit( '2026-12-24 05:00' ), 'off' );

        // 主機不讓 PHP 讀或重設 OPcache，或 OPcache 正在重來。
        foreach ( [ [ 'opcache_get_status' ], [ 'opcache_reset' ] ] as $missing ) {
            fresh();
            $GLOBALS['opcache'] = opcache( true );
            $GLOBALS['missing_functions'] = $missing;
            expect_same( [], visit( '2026-12-24 05:00' ), $missing[0] . ' is disabled' );
            expect_same( [], YSCacheUpkeep::opcache(), 'nothing to show without ' . $missing[0] );
        }
        foreach ( [ false, [ 'opcache_enabled' => false ], opcache( true, [ 'restart_pending' => true ] ), opcache( true, [ 'restart_in_progress' => true ] ) ] as $status ) {
            fresh();
            $GLOBALS['opcache'] = $status;
            expect_same( [], visit( '2026-12-24 05:00' ), 'no reset with ' . json_encode( $status ) );
        }

        // 物件快取：沒有外部物件快取時不讀也不清。
        fresh( [ 'object_upkeep' => 'daily' ] );
        expect_same( [], visit( '2026-12-24 05:00' ), 'no object cache' );
        expect_same( [], YSCacheUpkeep::objectCache(), 'nothing to show without an object cache' );

        // 會自己淘汰舊資料的 Redis：滿了也不用清。
        fresh();
        redis( 1020, 1024, 'allkeys-lru' );
        expect_same( [], visit( '2026-12-24 05:00' ), 'Redis that evicts by itself is left alone, even when full' );
        expect_same( [], YSCacheUpkeep::advice(), 'and needs no advice' );

        // 有上限、不會自己淘汰：到九成在離峰清，到 97% 立刻清。
        fresh();
        $client = redis( 921, 1024, 'volatile-lru' );
        expect_same( [], visit( '2026-12-24 05:00' ), 'below nine tenths of the limit' );
        fresh();
        $client = redis( 922, 1024, 'volatile-lru' );
        expect_same( [], visit( '2026-12-23 14:00' ), 'nine tenths of the limit wait for the quiet hours' );
        expect_same( FLUSH, visit( '2026-12-24 05:00' ), 'and are cleaned then' );
        verify( $GLOBALS['saved_before'][0] === at( '2026-12-24 06:00' ), 'the check is recorded before the cleaning' );
        $client->memory['used_memory'] = (string) ( 950 * MB );
        expect_same( [], visit( '2026-12-24 07:00' ), 'once a day' );
        expect_same( FLUSH, visit( '2026-12-25 05:00' ), 'the next morning' );
        verify( str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'allkeys-lru' ), 'the advice names the policy that evicts by itself' );
        fresh();
        $client = redis( 994, 1024 );
        expect_same( FLUSH, visit( '2026-12-23 14:00' ), 'Redis that is about to refuse data is cleaned at once' );
        $client->memory['used_memory'] = (string) ( 1000 * MB );
        expect_same( FLUSH, visit( '2026-12-23 15:00' ), 'and again when it fills up again' );

        // 沒有上限：超過設定的大小在離峰清，到四倍立刻清。
        fresh();
        redis( 255 );
        expect_same( [], visit( '2026-12-24 05:00' ), 'below the size in the settings' );
        verify( str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'maxmemory' ), 'Redis without a limit: ask for one' );
        fresh();
        redis( 256 );
        expect_same( [], visit( '2026-12-23 14:00' ), 'over the size in the settings it waits for the quiet hours' );
        expect_same( FLUSH, visit( '2026-12-24 05:00' ), 'and is cleaned then' );
        fresh();
        redis( 1023 );
        expect_same( [], visit( '2026-12-23 14:00' ), 'just below four times the size' );
        fresh();
        redis( 1024 );
        expect_same( FLUSH, visit( '2026-12-23 14:00' ), 'four times the size is cleaned at once' );
        fresh( [ 'object_limit_mb' => 2048 ] );
        redis( 2047 );
        expect_same( [], visit( '2026-12-24 05:00' ), 'the size in the settings is respected' );
        fresh( [ 'object_upkeep' => 'off' ] );
        redis( 5000 );
        expect_same( [], visit( '2026-12-24 05:00' ), 'off' );
        fresh( [ 'object_upkeep' => 'weekly' ] );
        redis( 5000 );
        expect_same( FLUSH, visit( '2026-12-23 14:00' ), 'a fixed schedule does not wait either when the server is about to run out of memory' );

        // 固定週期：會自己淘汰的也清。
        fresh( [ 'object_upkeep' => 'daily' ] );
        redis( 10, 1024, 'allkeys-lru' );
        expect_same( [], visit( '2026-12-23 14:00' ), 'a daily cleaning waits for the quiet hours' );
        expect_same( FLUSH, visit( '2026-12-24 05:00' ), 'every day' );
        expect_same( [], visit( '2026-12-24 06:00' ), 'once a day' );
        fresh( [ 'object_upkeep' => 'weekly' ] );
        redis( 10, 1024, 'allkeys-lru' );
        expect_same( FLUSH, visit( '2026-12-24 05:00' ), 'every week' );
        expect_same( [], visit( '2026-12-30 05:00' ), 'six days later' );
        expect_same( FLUSH, visit( '2026-12-31 05:00' ), 'seven days later' );

        // 清了用量沒有下降：用量是別的網站的，停七天。
        fresh();
        redis( 2000 );
        $GLOBALS['on_flush'] = static function (): void {};
        expect_same( FLUSH, visit( '2026-12-23 14:00' ), 'cleaned once' );
        expect_same( 2000000, $GLOBALS['slept'], 'Redis gets two seconds to free the memory' );
        expect_same( [], visit( '2026-12-23 15:00' ), 'cleaning that does not help is not repeated' );
        expect_same( [], visit( '2026-12-24 05:00' ), 'not during the quiet hours either' );
        verify( str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'did not bring the usage down' ), 'the advice says why it stopped' );
        expect_same( FLUSH, visit( '2026-12-30 14:00' ), 'after seven days it tries once more' );
        // 背景釋放（lazyfree）：等到降下來為止。
        fresh();
        $client = redis( 2000 );
        $GLOBALS['on_flush'] = static function (): void {};
        $GLOBALS['after_sleep'][] = static function () use ( $client ): void {
            $client->memory['used_memory'] = (string) ( (int) $client->memory['used_memory'] - 300 * MB );
        };
        visit( '2026-12-23 14:00' );
        expect_same( 400000, $GLOBALS['slept'], 'it waits only until the usage has dropped' );
        $client->memory['used_memory'] = (string) ( 2000 * MB );
        expect_same( FLUSH, visit( '2026-12-23 15:00' ), 'memory freed in the background counts as help' );

        // PHP 的 session 也放在 Redis：清掉會讓訪客登出或購物車不見，不自動清。只清自己前綴的不受影響。
        fresh( [ 'object_upkeep' => 'daily' ] );
        redis( 5000 );
        $GLOBALS['ini']['session.save_handler'] = 'redis';
        expect_same( [], visit( '2026-12-24 05:00' ), 'Redis that also holds PHP sessions is never cleaned automatically' );
        verify( str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'sessions' ), 'the advice says why' );

        // Predis 的 info() 多一層；WP Redis 的連線在公開的屬性。
        fresh();
        $client = redis( 0 );
        $client->memory = [ 'Memory' => [ 'used_memory' => 300 * MB, 'maxmemory' => 0, 'maxmemory_policy' => 'noeviction' ] ];
        expect_same( FLUSH, visit( '2026-12-24 05:00' ), 'Predis reports sections' );
        fresh();
        $GLOBALS['wp_object_cache'] = new FakeWpRedis( redis( 300 ) );
        expect_same( FLUSH, visit( '2026-12-24 05:00' ), 'WP Redis' );

        // 讀不到用量的物件快取：滿不滿無從判斷，只照固定週期清。叢集問到的只是其中一台的用量，不能當成全部。
        foreach ( [
            'a Redis cluster' => static function (): void { $GLOBALS['wp_object_cache'] = new FakeWpRedis( new RedisCluster() ); },
            'another object cache' => static function (): void { $GLOBALS['wp_object_cache'] = new stdClass(); },
            'a lost connection' => static function (): void { redis( 5000 ); $GLOBALS['wp_object_cache']->connected = false; },
            'a lost WP Redis connection' => static function (): void { $GLOBALS['wp_object_cache'] = new FakeWpRedis( null ); $GLOBALS['wp_object_cache']->is_redis_connected = false; },
            'an error from Redis' => static function (): void { redis( 5000 )->failure = new Exception( 'NOPERM' ); },
            'an answer without the usage' => static function (): void { redis( 5000 )->memory = [ 'maxmemory' => '0' ]; },
        ] as $case => $prepare ) {
            fresh();
            $GLOBALS['external_cache'] = true;
            $prepare();
            expect_same( [], visit( '2026-12-24 05:00' ), $case . ': nothing to go by' );
            expect_same( [], YSCacheUpkeep::advice(), $case . ': no advice' );
            expect_same( null, YSCacheUpkeep::objectCache()['used'], $case . ': the usage is unknown' );
            YSCache::$settings['object_upkeep'] = 'daily';
            expect_same( FLUSH, visit( '2026-12-25 05:00' ), $case . ': the daily schedule still works' );
            expect_same( 0, $GLOBALS['slept'], $case . ': nothing to wait for' );
        }

        // 物件快取壞掉、寫不進去：讀到的一直是舊紀錄。拿到鎖之後以資料庫的紀錄為準，不會每次都再清一次。
        fresh();
        redis( 5000 );
        $GLOBALS['cache_stuck'] = true;
        expect_same( FLUSH, visit( '2026-12-23 14:00' ), 'cleaned' );
        redis( 5000 );
        expect_same( [], visit( '2026-12-23 14:10' ), 'the database remembers the check when the object cache does not' );

        // 兩個都該清時各清各的；其中一個出錯不影響訪客的請求，也不影響另一個。
        fresh();
        redis( 300 );
        $GLOBALS['opcache'] = opcache( true );
        expect_same( [ 'reset opcache', 'flush object cache' ], visit( '2026-12-24 05:00' ), 'both' );
        fresh();
        redis( 300 );
        $GLOBALS['opcache'] = new Error( 'broken' );
        expect_same( FLUSH, visit( '2026-12-24 05:00' ), 'an error in OPcache does not stop the object cache' );
        fresh();
        $GLOBALS['wpdb'] = null;
        expect_same( [], visit( '2026-12-24 05:00' ), 'an error never reaches the visitor' );

        // 命令列看不到網站的 OPcache：顯示上一次網頁檢查記下的內容。
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        redis( 100, 1024, 'allkeys-lru' );
        visit( '2026-12-23 14:00' );
        YSCacheStorage::$commandLine = true;
        $GLOBALS['opcache'] = opcache( false );
        $GLOBALS['log'] = [];
        $status = YSCacheUpkeep::status();
        expect_same( [], array_values( array_diff( $GLOBALS['log'], [ 'read redis' ] ) ), 'the command line does not read its own OPcache' );
        expect_same( at( '2026-12-23 14:00' ), $status['checked'], 'when the site was last checked' );
        expect_same( [ true, 128 * MB ], [ $status['opcache']['full'], $status['opcache']['total'] ], 'what the site saw' );
        expect_same( [ 100 * MB, 1024 * MB, 'allkeys-lru' ], [ $status['object']['used'], $status['object']['limit'], $status['object']['policy'] ], 'the object cache is the same server' );
        YSCacheStorage::$commandLine = false;
        expect_same( false, YSCacheUpkeep::status()['opcache']['full'], 'a web request reads the present state' );
        fresh();
        expect_same( [ 'checked' => 0, 'opcache' => [ 'full' ], 'object' => [] ], [ 'checked' => YSCacheUpkeep::status()['checked'],
            'opcache' => array_intersect( [ 'full' ], array_keys( YSCacheUpkeep::status()['opcache'] ) ), 'object' => YSCacheUpkeep::status()['object'] ], 'before the first check' );

        // 停用外掛。
        fresh();
        visit( '2026-12-23 14:00' );
        YSCacheUpkeep::deactivate();
        expect_same( [ YSCacheUpkeep::OPTION, YSCacheUpkeep::LOCK_OPTION ], $GLOBALS['deleted'], 'deactivation removes the state' );
        expect_same( 1, preg_match( '~register_deactivation_hook\( __FILE__, static function \(\): void \{[^}]*YSCacheUpkeep::deactivate\(\);~', (string) file_get_contents( dirname( __DIR__ ) . '/ys-cache.php' ) ),
            'the deactivation hook calls it' );

        // 物件快取外掛只清這個網站前綴的鍵：session 留著，可以清。常數定義之後拿不掉，放在最後。
        fresh();
        redis( 5000 );
        $GLOBALS['ini']['session.save_handler'] = 'redis';
        define( 'WP_REDIS_PREFIX', 'shop_' );
        expect_same( true, YSCacheUpkeep::objectCache()['sessions'], 'a prefix alone does not protect the sessions' );
        define( 'WP_REDIS_SELECTIVE_FLUSH', true );
        expect_same( FLUSH, visit( '2026-12-24 05:00' ), 'PHP sessions survive a cleaning that only removes the keys of this site' );
    } catch ( Throwable $failure ) {
        fwrite( STDERR, 'FAIL: ' . $failure->getMessage() . ' (' . basename( $failure->getFile() ) . ':' . $failure->getLine() . ")\n" );
        foreach ( $failure->getTrace() as $frame ) {
            if ( basename( $frame['file'] ?? '' ) === 'upkeep.php' ) {
                fwrite( STDERR, '  at line ' . $frame['line'] . "\n" );
            }
        }
        exit( 1 );
    }
    echo "OPcache and object cache upkeep tests passed.\n";
}
