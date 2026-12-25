<?php
// OPcache 與物件快取（Redis）的定期整理（YSCacheUpkeep）。OPcache、Redis、時間與資料庫都是替身。這裡確認：
// - 每小時最多看一次，看的時候才讀 OPcache 與 Redis；兩個請求同時到期只有一個做；命令列（有自己的 OPcache）不做。
// - OPcache：滿了、在離峰時段才重設，一天最多一次；重設後第一次檢查又滿了就停七天，或等主機改了上限；每天、每週、關閉。
//   只在 PHP-FPM 沒有其他請求在跑的時候重設，不然一分鐘後再看；看不到其他請求的伺服器不自動重設，只提醒。
// - 物件快取：會自己淘汰舊資料的 Redis 不動；接近上限、或沒有上限而超過設定值時在離峰清除，快塞住時立刻清；清了沒用就停；
//   PHP 的 session 也放在 Redis 時不自動清；讀不到用量的物件快取只照固定週期清。
// - Redis 滿了、拒絕寫入時，Redis Object Cache 讓每個請求都變成錯誤頁：出錯的那個請求結束時就清，不等下一次檢查。
// - 先記下再清；物件快取壞掉、讀到舊紀錄時不會重複清；清不成不算清過；讀不到設定時不清，一分鐘後再看；任何錯誤都不影響訪客的請求。
// - 等這個請求在 shutdown 上的收尾都做完、回應也送出了才檢查與清除，但要在 WordPress 關閉物件快取之前；停用外掛時不會又把紀錄寫回去。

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
        return ! in_array( $name, $GLOBALS['missing_functions'], true ) && ( str_starts_with( $name, 'opcache_' ) || in_array( $name, [ 'fpm_get_status', 'fastcgi_finish_request' ], true ) || \function_exists( $name ) );
    }

    /** WordPress 的 shutdown 之後才輪到：物件快取的連線已經關了。 */
    function register_shutdown_function( callable $callback ): void {
        throw new \RuntimeException( 'after WordPress has closed the object cache' );
    }

    function fastcgi_finish_request(): bool {
        $GLOBALS['log'][] = 'response sent';
        return true;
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

    /** PHP-FPM 集區的狀態。active-processes 每秒才校正一次，ondemand 的新行程會少算；procs 是每個行程當下的狀態，這個請求自己也在裡面。 */
    function fpm_get_status() {
        $GLOBALS['log'][] = 'count requests';
        if ( $GLOBALS['fpm'] instanceof \Throwable ) {
            throw $GLOBALS['fpm'];
        }
        return is_int( $GLOBALS['fpm'] ) ? [ 'pool' => 'www', 'active-processes' => 1, 'procs' => [
            [ 'pid' => 1, 'state' => 'Idle' ],
            ...array_fill( 0, $GLOBALS['fpm'], [ 'pid' => 2, 'state' => 'Running' ] ),
        ] ] : $GLOBALS['fpm'];
    }

    function opcache_reset(): bool {
        $GLOBALS['log'][] = 'reset opcache';
        $GLOBALS['saved_before'][] = $GLOBALS['database'][ YSCacheUpkeep::OPTION ]['next'] ?? null;
        if ( $GLOBALS['reset_allowed'] === null ) {
            trigger_error( 'Zend OPcache API is restricted by "restrict_api" configuration directive', E_USER_WARNING );
            return false;
        }
        return $GLOBALS['reset_allowed'];
    }

    function wp_using_ext_object_cache(): bool {
        return $GLOBALS['external_cache'];
    }

    /** 和真的一樣：已經有物件快取時不會重新連線。 */
    function wp_cache_init(): void {
        if ( $GLOBALS['wp_object_cache'] === null ) {
            $GLOBALS['log'][] = 'connect again';
            $GLOBALS['wp_object_cache'] = new \FakeRedisObjectCache( $GLOBALS['redis_client'] );
        }
    }

    function doing_action( string $hook ): bool {
        return $GLOBALS['doing'] === $hook;
    }

    function wp_cache_flush(): bool {
        $GLOBALS['log'][] = 'flush object cache';
        $GLOBALS['saved_before'][] = $GLOBALS['database'][ YSCacheUpkeep::OPTION ]['next'] ?? null;
        if ( isset( $GLOBALS['on_flush'] ) ) {
            ( $GLOBALS['on_flush'] )();
        }
        return $GLOBALS['flush_works'];
    }

    final class YSCachePreload {
        /** 把這次請求排入的預載先寫下來。 */
        public static function checkpoint(): void {
            $GLOBALS['log'][] = 'store the preload queue';
        }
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
        /** 每個鎖佔到什麼時候：和真的一樣，拿到之後不會放開，只會到期。 */
        public static array $until = [];

        public static function acquire( int $now, string $option, int $seconds ): bool {
            $GLOBALS['log'][] = 'lock ' . $option;
            if ( ! self::$free || ( self::$until[ $option ] ?? 0 ) > $now ) {
                return false;
            }
            self::$until[ $option ] = $now + $seconds;
            return true;
        }
    }
}

namespace YangSheep\Cache\Database {
    /** 直接讀自己的資料表：外掛還沒載入時也用得到。 */
    final class YSCacheSettingsRepo {
        public static function get(): array {
            $GLOBALS['log'][] = 'read settings';
            return self::readable() ? \YangSheep\Cache\YSCache::$settings : [];
        }

        /** $GLOBALS['unreadable']：這次讀不到設定，get() 給的是預設值。 */
        public static function readable(): bool {
            return empty( $GLOBALS['unreadable'] );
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
        $GLOBALS['actions'][ $hook ][ $priority ][] = $callback;
    }
    function remove_action( string $hook, $callback, int $priority = 10 ): bool {
        $left = array_filter( $GLOBALS['actions'][ $hook ][ $priority ] ?? [], static fn ( $added ): bool => $added !== $callback );
        $removed = count( $left ) < count( $GLOBALS['actions'][ $hook ][ $priority ] ?? [] );
        $GLOBALS['actions'][ $hook ][ $priority ] = $left;
        return $removed;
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
    /** 讀取 WordPress 的選項：alloptions 不在 Redis 裡時會寫進去，Redis 拒絕寫入時請求就結束了。沒有連線時只留在記憶體。 */
    function read_options(): void {
        if ( $GLOBALS['refusing'] && $GLOBALS['wp_object_cache']->connected ) {
            throw new Error( 'the request ends here' );
        }
    }
    /** 網站時區是台北。 */
    function wp_date( string $format, ?int $timestamp = null ): string {
        read_options();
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
        if ( $GLOBALS['refusing'] ) {
            // Redis Object Cache 寫不進去：顯示錯誤頁、結束程式。
            throw new Error( 'the request ends here' );
        }
        if ( ! $GLOBALS['cache_stuck'] ) {
            $GLOBALS['cached_options'][ $name ] = $value;
        }
        return true;
    }
    function delete_option( string $name ): bool {
        // 鎖也是一個選項：刪掉就等於放開。
        unset( $GLOBALS['database'][ $name ], $GLOBALS['cached_options'][ $name ], YSCacheCatchUp::$until[ $name ] );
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

        /** 只有一種：直接寫下紀錄，不經過快取。 */
        public function query( string $prepared ): int {
            [ $query, $args ] = explode( "\0", $prepared, 2 );
            [ $name, $value ] = json_decode( $args, true );
            expect_same( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES (%s, %s, 'yes') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", $query, 'the query' );
            $GLOBALS['database'][ $name ] = unserialize( $value );
            return 1;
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

    /** PhpRedis 的分散連線：回答的是每一台各一份。 */
    final class RedisArray {
        public function info( string $section ): array {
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
        $GLOBALS['fpm'] = 1;
        $GLOBALS['flush_works'] = true;
        $GLOBALS['refusing'] = false;
        $GLOBALS['doing'] = '';
        $GLOBALS['external_cache'] = false;
        $GLOBALS['cache_stuck'] = false;
        YSCacheStorage::$commandLine = false;
        YSCacheCatchUp::$free = true;
        YSCacheCatchUp::$until = [];
        YSCache::$settings = $settings + YSCacheUpkeep::sanitize( [] );
    }

    /** 一個載入 WordPress 的網頁請求在 $time 結束；回傳它清了什麼。 */
    function visit( string $time, ?callable $during = null ): array {
        $GLOBALS['now'] = at( $time );
        $GLOBALS['log'] = [];
        // 新的請求：上一個請求裡發生的事都忘了。
        ( new ReflectionProperty( YSCacheUpkeep::class, 'refused' ) )->setValue( null, false );
        if ( $during !== null ) {
            $during();
        }
        YSCacheUpkeep::maybeRun();
        expect_same( [], $GLOBALS['log'], 'during the shutdown hook nothing is read or cleaned: other code still has work to do' );
        late();
        return array_values( array_filter( $GLOBALS['log'], static fn ( string $entry ): bool => str_starts_with( $entry, 'reset' ) || str_starts_with( $entry, 'flush' ) ) );
    }

    /** Redis Object Cache 出錯：這個請求從此當作沒有連線，先通知其他外掛，再顯示錯誤頁、結束程式。 */
    function redis_error( string $message ): void {
        $GLOBALS['wp_object_cache']->connected = false;
        foreach ( $GLOBALS['actions']['redis_object_cache_error'] ?? [] as $callbacks ) {
            foreach ( $callbacks as $callback ) {
                $callback( new Exception( $message ) );
            }
        }
    }

    /** Redis 滿了，拒絕寫入；清得掉就好了。 */
    function refuse(): void {
        $GLOBALS['refusing'] = true;
        redis_error( "OOM command not allowed when used memory > 'maxmemory'." );
    }

    /** shutdown 的最後一個優先序：執行期間才加上的排在原本就有的後面。 */
    function late(): void {
        $callbacks = $GLOBALS['actions']['shutdown'][ PHP_INT_MAX ] ?? [];
        unset( $GLOBALS['actions']['shutdown'][ PHP_INT_MAX ] );
        foreach ( $callbacks as $callback ) {
            $callback();
        }
    }

    function redis( int $megabytes, int $limit = 0, string $policy = 'noeviction' ): FakeRedis {
        $client = new FakeRedis();
        $client->memory = [ 'used_memory' => (string) ( $megabytes * MB ), 'maxmemory' => (string) ( $limit * MB ), 'maxmemory_policy' => $policy ];
        $GLOBALS['external_cache'] = true;
        $GLOBALS['redis_client'] = $client;
        $GLOBALS['wp_object_cache'] = new FakeRedisObjectCache( $client );
        // 清除之後只剩 5 MB。
        $GLOBALS['on_flush'] = static function () use ( $client ): void {
            $client->memory['used_memory'] = (string) ( 5 * MB );
            $GLOBALS['refusing'] = false;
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
        expect_same( [ [ [ YSCacheUpkeep::class, 'maybeRun' ] ] ], array_values( $GLOBALS['actions']['shutdown'] ?? [] ), 'every request that loads WordPress checks when it ends' );
        expect_same( 1, preg_match( '~^\\\\YangSheep\\\\Cache\\\\YSCacheUpkeep::register\(\);~m', (string) file_get_contents( dirname( __DIR__ ) . '/ys-cache.php' ) ),
            'it does so as soon as the plugin loads: when Redis is full, the request can end while other plugins start' );
        fresh();
        YSCacheStorage::$commandLine = true;
        YSCacheUpkeep::register();
        expect_same( [], $GLOBALS['actions'], 'the command line never checks' );

        // 停用外掛的那個請求也會走到 shutdown：不能又把紀錄寫回去。
        fresh();
        YSCacheUpkeep::register();
        visit( '2026-12-23 12:00' );
        verify( isset( $GLOBALS['database'][ YSCacheUpkeep::OPTION ] ), 'there is a record' );
        YSCacheUpkeep::deactivate();
        foreach ( $GLOBALS['actions']['shutdown'] as $callbacks ) {
            foreach ( $callbacks as $callback ) {
                $callback();
            }
        }
        late();
        redis( 1025, 1024 );
        $GLOBALS['doing'] = 'shutdown';
        redis_error( 'OOM command not allowed' );
        expect_same( [ [], [ YSCacheUpkeep::OPTION, YSCacheUpkeep::LOCK_OPTION ] ], [ $GLOBALS['database'], $GLOBALS['deleted'] ], 'deactivation leaves nothing behind' );

        // 每小時最多看一次。
        fresh();
        visit( '2026-12-23 12:00' );
        expect_same( [ 'lock ' . YSCacheUpkeep::LOCK_OPTION, 'response sent', 'store the preload queue', 'read settings', 'read opcache' ], $GLOBALS['log'], 'the first request looks, after the visitor has the page' );
        visit( '2026-12-23 12:59' );
        expect_same( [], $GLOBALS['log'], 'within the hour nothing is read, not even the lock' );
        visit( '2026-12-23 13:00' );
        expect_same( [ 'lock ' . YSCacheUpkeep::LOCK_OPTION, 'response sent', 'store the preload queue', 'read settings', 'read opcache' ], $GLOBALS['log'], 'an hour later it looks again' );
        fresh();
        $GLOBALS['missing_functions'] = [ 'fastcgi_finish_request' ];
        visit( '2026-12-23 12:00' );
        expect_same( [ 'lock ' . YSCacheUpkeep::LOCK_OPTION, 'store the preload queue', 'read settings', 'read opcache' ], $GLOBALS['log'], 'a server that cannot send the response first still looks' );
        // 時鐘曾經往前跑、又調回來：記下的時間在未來，不等到那時候。
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        visit( '2027-03-01 05:00' );
        YSCacheCatchUp::$until = [];
        expect_same( RESET, visit( '2026-12-24 05:00' ), 'a clock that was set back does not stop the checks or the resets' );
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
        expect_same( [], visit( '2026-12-24 04:00' ), 'before the quiet hours' );
        expect_same( RESET, visit( '2026-12-24 05:00' ), 'a full OPcache is reset during the quiet hours' );
        verify( $GLOBALS['saved_before'][0] === at( '2026-12-24 06:00' ), 'the check is recorded before the reset' );
        $GLOBALS['opcache'] = opcache( false );
        expect_same( [], visit( '2026-12-24 06:00' ), 'room again' );
        $GLOBALS['opcache'] = opcache( true );
        expect_same( [], visit( '2026-12-24 07:59' ), 'full again within the same quiet hours: once a day is enough' );
        expect_same( [], visit( '2026-12-24 13:00' ), 'and it is not reset during the day' );
        expect_same( RESET, visit( '2026-12-25 05:00' ), 'the next morning it is reset again' );
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        expect_same( RESET, visit( '2026-12-24 07:59' ), 'the last minute of the quiet hours' );
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        expect_same( [], visit( '2026-12-24 04:59' ), 'the last minute before the quiet hours' );
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        expect_same( [], visit( '2026-12-24 08:00' ), 'the quiet hours are over' );
        fresh( [ 'upkeep_hour' => 23 ] );
        $GLOBALS['opcache'] = opcache( true );
        expect_same( RESET, visit( '2026-12-24 01:59' ), 'quiet hours run past midnight' );
        fresh();
        $GLOBALS['opcache'] = opcache( false, [ 'opcache_statistics' => [ 'num_cached_keys' => 16229 ] ] );
        expect_same( RESET, visit( '2026-12-24 05:10' ), 'no room for another file name counts as full' );

        // 有別的請求在跑時不重設（PHP 清空的瞬間，剛開始的請求可能當掉或存下壞掉的程式碼）：一分鐘後再看，不算重設過。
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        $GLOBALS['fpm'] = 2;
        expect_same( [], visit( '2026-12-23 12:00' ), 'not due yet' );
        verify( ! in_array( 'count requests', $GLOBALS['log'], true ), 'other requests only matter when a reset is due' );
        expect_same( [], visit( '2026-12-24 05:10' ), 'another request is running' );
        verify( in_array( 'count requests', $GLOBALS['log'], true ), 'the other requests were counted' );
        visit( '2026-12-24 05:10' );
        expect_same( [], $GLOBALS['log'], 'it does not look again at once' );
        $GLOBALS['fpm'] = 1;
        expect_same( RESET, visit( '2026-12-24 05:11' ), 'a minute later only this request is running' );
        visit( '2026-12-24 05:13' );
        expect_same( [], $GLOBALS['log'], 'after the reset it looks once an hour again' );
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        $GLOBALS['fpm'] = 5;
        expect_same( [ [], [], [] ], [ visit( '2026-12-24 05:00' ), visit( '2026-12-24 06:30' ), visit( '2026-12-24 07:59' ) ], 'a site that is never quiet is left alone' );
        expect_same( [], visit( '2026-12-24 08:00' ), 'the quiet hours are over' );
        visit( '2026-12-24 08:30' );
        expect_same( [], $GLOBALS['log'], 'and with them the checks every minute' );
        foreach ( [ 'no status' => false, 'an incomplete status' => [ 'pool' => 'www' ], 'an error' => new Error( 'fpm_get_status() failed' ) ] as $case => $answer ) {
            fresh();
            $GLOBALS['opcache'] = opcache( true );
            $GLOBALS['fpm'] = $answer;
            expect_same( [], visit( '2026-12-24 05:10' ), $case . ': other requests may be running' );
        }

        // 不是 PHP-FPM（例如 LiteSpeed）：看不到其他請求，不自動重設，固定週期也一樣；照常一小時看一次，滿了就提醒。
        foreach ( [ 'full', 'daily', 'weekly' ] as $mode ) {
            fresh( [ 'opcache_upkeep' => $mode ] );
            $GLOBALS['missing_functions'] = [ 'fpm_get_status' ];
            expect_same( [], YSCacheUpkeep::advice(), $mode . ' without PHP-FPM: room left, nothing to advise' );
            $GLOBALS['opcache'] = opcache( true );
            expect_same( [], visit( '2026-12-24 05:10' ), $mode . ' without PHP-FPM: no automatic reset' );
            visit( '2026-12-24 05:12' );
            expect_same( [], $GLOBALS['log'], $mode . ' without PHP-FPM: still one check an hour' );
            $advice = implode( ' ', YSCacheUpkeep::advice() );
            verify( str_contains( $advice, 'opcache.memory_consumption' ) && str_contains( $advice, '128 MB' ), $mode . ' without PHP-FPM: the advice says what to raise: ' . $advice );
        }

        // 站長自己按「重設 OPcache」：等一個沒有其他請求的時候，最多三秒，等不到照樣重設。
        fresh();
        expect_same( [ true, 0 ], [ YSCacheUpkeep::resetOpcache(), $GLOBALS['slept'] ], 'nobody else is there: reset at once' );
        fresh();
        $GLOBALS['fpm'] = 3;
        $GLOBALS['after_sleep'] = [ static function (): void { $GLOBALS['fpm']--; } ];
        expect_same( [ true, 200000 ], [ YSCacheUpkeep::resetOpcache(), $GLOBALS['slept'] ], 'wait until the other two requests are done' );
        expect_same( 'reset opcache', end( $GLOBALS['log'] ), 'then reset' );
        fresh();
        $GLOBALS['fpm'] = 3;
        expect_same( [ true, 3000000 ], [ YSCacheUpkeep::resetOpcache(), $GLOBALS['slept'] ], 'a busy site: after three seconds the button works all the same' );
        fresh();
        $GLOBALS['missing_functions'] = [ 'fpm_get_status' ];
        $GLOBALS['fpm'] = new Error( 'Call to undefined function fpm_get_status()' );
        expect_same( [ true, 0 ], [ YSCacheUpkeep::resetOpcache(), $GLOBALS['slept'] ], 'without PHP-FPM there is nothing to wait for' );
        $GLOBALS['reset_allowed'] = false;
        expect_same( false, YSCacheUpkeep::resetOpcache(), 'PHP refused' );
        $GLOBALS['missing_functions'] = [ 'opcache_reset' ];
        $GLOBALS['fpm'] = 3;
        expect_same( [ false, 0 ], [ YSCacheUpkeep::resetOpcache(), $GLOBALS['slept'] ], 'no OPcache: no waiting either' );

        // 重設後第一次檢查又滿了：檔案本來就放不下，再重設也沒用。停七天，或等主機改了上限。
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        expect_same( RESET, visit( '2026-12-24 05:00' ), 'reset' );
        expect_same( [], visit( '2026-12-24 06:10' ), 'full again an hour later' );
        expect_same( [], visit( '2026-12-25 05:00' ), 'a reset that does not help is not repeated' );
        $advice = implode( ' ', YSCacheUpkeep::advice() );
        verify( str_contains( $advice, 'opcache.memory_consumption' ) && str_contains( $advice, '128 MB' ), 'the advice names the setting and its present value: ' . $advice );
        verify( str_contains( $advice, '70 mins' ), 'and how soon it was full again: ' . $advice );
        verify( str_contains( $advice, 'pause for seven days' ), 'and that the resets pause: ' . $advice );
        // 讀不到一次（例如 OPcache 暫時關閉）不會取消暫停。
        $GLOBALS['opcache'] = false;
        visit( '2026-12-25 06:30' );
        $GLOBALS['opcache'] = opcache( true );
        expect_same( [], visit( '2026-12-25 07:40' ), 'one check without an answer does not end the pause' );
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
        verify( ! str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'pause' ), 'nothing is paused' );
        $GLOBALS['opcache'] = opcache( false );
        expect_same( [], YSCacheUpkeep::advice(), 'PHP was restarted, there is room now: nothing to advise until it is full again' );
        $GLOBALS['opcache'] = opcache( true );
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
        verify( ! str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'pause' ), 'a daily schedule does not pause, and the advice does not say so' );
        expect_same( RESET, visit( '2026-12-25 05:00' ), 'a schedule the owner chose is kept even when resetting does not help' );
        // 每小時看一次，過了兩個多小時才看到又滿了，也算兩小時內。
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        visit( '2026-12-24 05:00' );
        $GLOBALS['opcache'] = opcache( false );
        visit( '2026-12-24 06:10' );
        $GLOBALS['opcache'] = opcache( true );
        visit( '2026-12-24 07:20' );
        expect_same( [], visit( '2026-12-25 05:00' ), 'full again at the second check: resetting did not help' );
        fresh( [ 'opcache_upkeep' => 'weekly' ] );
        expect_same( RESET, visit( '2026-12-24 05:30' ), 'weekly' );
        expect_same( [], visit( '2026-12-30 05:00' ), 'six days later' );
        expect_same( RESET, visit( '2026-12-31 05:00' ), 'seven days later' );
        fresh( [ 'opcache_upkeep' => 'off' ] );
        $GLOBALS['opcache'] = opcache( true );
        expect_same( [], visit( '2026-12-24 05:00' ), 'off' );
        // 這次讀不到設定：手上是預設值（滿了就清），網站卻可能把整理關掉了。不清，一分鐘後再檢查；不記下時間的話，資料表壞掉的那幾天每個請求都來搶鎖。
        foreach ( [ 'off' => [], 'full' => [ ...FLUSH, ...RESET ] ] as $mode => $cleaned ) {
            fresh( [ 'opcache_upkeep' => $mode, 'object_upkeep' => $mode ] );
            $GLOBALS['opcache'] = opcache( true );
            redis( 300 );
            $GLOBALS['unreadable'] = true;
            expect_same( [], visit( '2026-12-24 05:00' ), 'nothing is cleaned while the settings cannot be read: ' . $mode );
            unset( $GLOBALS['unreadable'] );
            expect_same( [ [], $cleaned ], [ visit( '2026-12-24 05:00:55' ), visit( '2026-12-24 05:01' ) ], 'the check a minute later knows the settings: ' . $mode );
        }

        // Redis 拒絕寫入的請求也一樣：不清，也不能存選項（又出錯，程式就結束了）。
        fresh();
        YSCacheUpkeep::register();
        redis( 1025, 1024 );
        $GLOBALS['unreadable'] = true;
        expect_same( [ [], [] ], [ visit( '2026-12-24 05:00', 'refuse' ), $GLOBALS['database'] ], 'Redis refuses new data and the settings cannot be read' );
        unset( $GLOBALS['unreadable'] );
        expect_same( FLUSH, visit( '2026-12-24 05:01', 'refuse' ), 'the next refusal is cleaned' );

        // 主機不讓 PHP 讀或重設 OPcache，或 OPcache 正在重來。
        foreach ( [ [ 'opcache_get_status' ], [ 'opcache_reset' ] ] as $missing ) {
            fresh();
            $GLOBALS['opcache'] = opcache( true );
            $GLOBALS['missing_functions'] = $missing;
            expect_same( [], visit( '2026-12-24 05:00' ), $missing[0] . ' is disabled' );
            expect_same( [], YSCacheUpkeep::opcache(), 'nothing to show without ' . $missing[0] );
        }
        fresh();
        $GLOBALS['opcache'] = opcache( true );
        $GLOBALS['reset_allowed'] = null;
        $shown = [];
        set_error_handler( static function ( int $level, string $message ) use ( &$shown ): bool {
            if ( error_reporting() & $level ) {
                $shown[] = $message;
            }
            return true;
        } );
        expect_same( RESET, visit( '2026-12-24 05:00' ), 'PHP refuses the reset' );
        restore_error_handler();
        expect_same( [], $shown, 'its warning does not end up in the error log' );
        foreach ( [ false, [ 'opcache_enabled' => false ], opcache( true, [ 'restart_pending' => true ] ), opcache( true, [ 'restart_in_progress' => true ] ) ] as $status ) {
            fresh();
            $GLOBALS['opcache'] = $status;
            expect_same( [], visit( '2026-12-24 05:00' ), 'no reset with ' . json_encode( $status ) );
        }

        // 物件快取：沒有外部物件快取時不讀也不清。
        fresh( [ 'object_upkeep' => 'daily' ] );
        expect_same( [], visit( '2026-12-24 05:00' ), 'no object cache' );
        expect_same( [], YSCacheUpkeep::objectCache(), 'nothing to show without an object cache' );

        // Redis 滿了、拒絕寫入：網站的每個請求都會變成錯誤頁。出錯的這個請求結束時就清，不等下一次檢查。先直接寫下紀錄（update_option()
        // 更新快取時又會出錯、結束程式），重新連線之後才清得掉。
        fresh();
        YSCacheUpkeep::register();
        $client = redis( 700, 1024 );
        expect_same( [], visit( '2026-12-23 14:00' ), 'room left' );
        $client->memory['used_memory'] = (string) ( 1025 * MB );
        expect_same( FLUSH, visit( '2026-12-23 14:20', 'refuse' ), 'Redis refuses new data: it is cleaned at the end of the very request that failed' );
        expect_same( [ 'lock ' . YSCacheUpkeep::LOCK_OPTION, 'response sent', 'store the preload queue', 'read settings', 'connect again' ], array_slice( $GLOBALS['log'], 0, 5 ), 'after a new connection' );
        expect_same( [ at( '2026-12-23 15:20' ) ], $GLOBALS['saved_before'], 'the check is recorded before the cleaning' );
        expect_same( [ at( '2026-12-23 14:20' ), 0 ], [ YSCacheUpkeep::status()['object']['last'], YSCacheUpkeep::status()['object']['held'] ], 'and the cleaning as well' );
        expect_same( [], visit( '2026-12-23 14:21' ), 'the next request has nothing to do' );
        // 又滿了：再清一次，和上一次隔多久無關。
        $client->memory['used_memory'] = (string) ( 1025 * MB );
        expect_same( FLUSH, visit( '2026-12-23 14:22', 'refuse' ), 'full again' );
        // 同時出錯的其他請求：只有一個清。
        $client->memory['used_memory'] = (string) ( 1025 * MB );
        expect_same( [], visit( '2026-12-23 14:22', 'refuse' ), 'another request is already doing it' );
        // 清了沒有用而停下來的、PHP 的 session 也在裡面的：網站已經打不開，還是要清。
        fresh();
        YSCacheUpkeep::register();
        $client = redis( 1025, 1024 );
        $GLOBALS['ini']['session.save_handler'] = 'redis';
        $GLOBALS['on_flush'] = static function (): void { $GLOBALS['refusing'] = false; };
        expect_same( FLUSH, visit( '2026-12-23 14:00', 'refuse' ), 'sessions: a site that does not open has no use for them' );
        verify( YSCacheUpkeep::status()['object']['held'] > 0, 'cleaning did not bring the usage down' );
        expect_same( FLUSH, visit( '2026-12-23 14:10', 'refuse' ), 'it is tried again nevertheless, as long as the site fails' );
        expect_same( [], visit( '2026-12-23 15:20' ), 'but not at an ordinary check' );
        // 讀不到用量也清。
        fresh();
        YSCacheUpkeep::register();
        redis( 0 )->failure = new Exception( 'NOPERM' );
        expect_same( FLUSH, visit( '2026-12-23 14:00', 'refuse' ), 'the refusal says enough' );
        // 站長關閉了自動清理。
        fresh( [ 'object_upkeep' => 'off' ] );
        YSCacheUpkeep::register();
        redis( 1025, 1024 );
        expect_same( [], visit( '2026-12-23 14:00', 'refuse' ), 'never means never' );
        // 其他錯誤（連不上、逾時）不是滿了。
        fresh();
        YSCacheUpkeep::register();
        redis( 100, 1024 );
        visit( '2026-12-23 14:00' );
        expect_same( [], visit( '2026-12-23 14:20', static fn () => redis_error( 'read error on connection to 127.0.0.1:6379' ) ), 'other errors do not clean anything' );
        expect_same( [], $GLOBALS['log'], 'and do not start a check' );
        // 出錯的地方就在 shutdown 裡（Redis Object Cache 自己的統計）：之後的 shutdown 都不會執行，當場就清。
        fresh();
        YSCacheUpkeep::register();
        redis( 1025, 1024 );
        $GLOBALS['now'] = at( '2026-12-23 14:00' );
        $GLOBALS['doing'] = 'shutdown';
        refuse();
        expect_same( 1, count( array_keys( $GLOBALS['log'], 'flush object cache', true ) ), 'an error during the shutdown hook: nothing after it will run, so it is cleaned on the spot' );
        // 出錯時還沒到 shutdown：訪客還沒拿到回應，先不動。
        fresh();
        YSCacheUpkeep::register();
        redis( 1025, 1024 );
        refuse();
        expect_same( [], $GLOBALS['log'], 'before the shutdown hook it only takes note' );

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
        expect_same( FLUSH, visit( '2026-12-23 15:00' ), 'and again when it fills up again: a site without room in Redis stops working' );
        // volatile-* 滿了會先淘汰有期限的資料，不是馬上出錯：等離峰時段。
        fresh();
        redis( 1024, 1024, 'volatile-lru' );
        expect_same( [], visit( '2026-12-23 14:00' ), 'Redis that can still remove data with an expiry time waits for the quiet hours' );
        expect_same( FLUSH, visit( '2026-12-24 05:00' ), 'and is cleaned then' );
        // 主機調高上限：重新給一次機會。
        fresh();
        $client = redis( 1000, 1024 );
        $GLOBALS['on_flush'] = static function (): void {};
        expect_same( FLUSH, visit( '2026-12-23 14:00' ), 'cleaned, without any effect' );
        expect_same( [], visit( '2026-12-24 05:00' ), 'so it pauses' );
        $client->memory = [ 'used_memory' => (string) ( 2000 * MB ), 'maxmemory' => (string) ( 2048 * MB ), 'maxmemory_policy' => 'noeviction' ];
        expect_same( FLUSH, visit( '2026-12-24 06:00' ), 'a new limit gives cleaning another chance' );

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
        redis( 256, 0, 'allkeys-lru' );
        expect_same( FLUSH, visit( '2026-12-24 05:00' ), 'a policy without a limit never evicts anything' );
        fresh();
        redis( 1023 );
        expect_same( [], visit( '2026-12-23 14:00' ), 'just below four times the size' );
        fresh();
        redis( 1024 );
        expect_same( FLUSH, visit( '2026-12-23 14:00' ), 'four times the size is cleaned at once' );
        redis( 1024 );
        expect_same( [], visit( '2026-12-23 15:00' ), 'without a limit nothing fails yet: not every hour' );
        expect_same( [], visit( '2026-12-23 19:59' ), 'not within six hours' );
        expect_same( FLUSH, visit( '2026-12-23 20:59' ), 'after six hours it is cleaned again' );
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
        YSCache::$settings['object_upkeep'] = 'daily';
        verify( ! str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'pause' ), 'a daily schedule does not pause' );
        YSCache::$settings['object_upkeep'] = 'full';
        $GLOBALS['wp_object_cache']->connected = false;
        visit( '2026-12-24 07:00' );
        $GLOBALS['wp_object_cache']->connected = true;
        expect_same( [], visit( '2026-12-24 08:00' ), 'one check without an answer from Redis does not end the pause' );
        expect_same( FLUSH, visit( '2026-12-30 14:00' ), 'after seven days it tries once more' );
        // 清不成（Redis 停用 FLUSHDB，或連不上）：不算清過，下一次檢查再試；不等用量下降，也不說是別的網站佔的。
        fresh();
        redis( 300 );
        $GLOBALS['flush_works'] = false;
        $GLOBALS['on_flush'] = static function (): void {};
        expect_same( [ FLUSH, 0 ], [ visit( '2026-12-24 05:00' ), $GLOBALS['slept'] ], 'the object cache refuses to be cleared' );
        expect_same( 0, YSCacheUpkeep::status()['object']['last'], 'that was not a cleaning' );
        $advice = implode( ' ', YSCacheUpkeep::advice() );
        verify( str_contains( $advice, 'could not be cleared' ) && ! str_contains( $advice, 'other sites' ), 'the advice says so: ' . $advice );
        YSCache::$settings['object_upkeep'] = 'off';
        verify( ! str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'could not be cleared' ), 'but not once automatic cleaning is off' );
        YSCache::$settings['object_upkeep'] = 'full';
        expect_same( FLUSH, visit( '2026-12-24 06:00' ), 'it tries again at the next check' );
        $GLOBALS['flush_works'] = true;
        expect_same( FLUSH, visit( '2026-12-24 07:00' ), 'and again' );
        expect_same( at( '2026-12-24 07:00' ), YSCacheUpkeep::status()['object']['last'], 'this time it worked' );
        verify( ! str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'could not be cleared' ), 'and the advice is gone' );
        // 回答逾時，其實已經清掉：用量降下來就不必再說。
        fresh();
        $client = redis( 300 );
        $GLOBALS['flush_works'] = false;
        visit( '2026-12-24 05:00' );
        $client->memory['used_memory'] = (string) ( 300 * MB );
        visit( '2026-12-24 08:00' );
        verify( str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'could not be cleared' ), 'still full: the advice stays' );
        $GLOBALS['wp_object_cache']->connected = false;
        visit( '2026-12-24 09:00' );
        $GLOBALS['wp_object_cache']->connected = true;
        verify( str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'could not be cleared' ), 'one check without an answer does not remove it' );
        $client->memory['used_memory'] = (string) ( 10 * MB );
        visit( '2026-12-24 10:00' );
        verify( ! str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'could not be cleared' ), 'there is room again: nothing to say' );
        // Redis Object Cache 清不成時直接結束程式，等不到結果：之後從用量看得出有沒有清掉。每天、每週也一樣。
        foreach ( [ 'full', 'daily' ] as $mode ) {
            fresh( [ 'object_upkeep' => $mode ] );
            $client = redis( 300 );
            $GLOBALS['on_flush'] = static function (): void { throw new Error( 'the request ends here' ); };
            expect_same( FLUSH, visit( '2026-12-24 05:00' ), $mode . ': the request ends while it cleans' );
            visit( '2026-12-24 06:00' );
            verify( str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'could not be cleared' ), $mode . ': nothing has changed: the cleaning failed' );
            $client->memory['used_memory'] = (string) ( 241 * MB );
            visit( '2026-12-24 08:00' );
            verify( str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'could not be cleared' ), $mode . ': more than eighty percent left' );
            $client->memory['used_memory'] = (string) ( 240 * MB );
            visit( '2026-12-24 09:00' );
            verify( ! str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'could not be cleared' ), $mode . ': it was cleaned after all, only the answer was missing' );
        }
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
        expect_same( FLUSH, visit( '2026-12-23 20:00' ), 'memory freed in the background counts as help' );

        // PHP 的 session 也放在 Redis：清掉會讓訪客登出或購物車不見，不自動清。只清自己前綴的不受影響。
        fresh( [ 'object_upkeep' => 'daily' ] );
        redis( 5000 );
        $GLOBALS['ini']['session.save_handler'] = 'redis';
        expect_same( [], visit( '2026-12-24 05:00' ), 'Redis that also holds PHP sessions is never cleaned automatically' );
        verify( str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'sessions' ), 'the advice says why' );
        foreach ( [ 'rediscluster', 'Relay' ] as $handler ) {
            fresh();
            redis( 5000 );
            $GLOBALS['ini']['session.save_handler'] = $handler;
            expect_same( [], visit( '2026-12-24 05:00' ), 'sessions through ' . $handler );
        }
        // 固定週期因為 session 而沒有做的時候也要說，即使 Redis 會自己淘汰，或讀不到用量。滿了才清時，這兩種本來就不清，不必說。
        foreach ( [
            'Redis that evicts by itself' => static function (): void { redis( 100, 1024, 'allkeys-lru' ); },
            'unknown usage' => static function (): void { $GLOBALS['external_cache'] = true; },
        ] as $case => $prepare ) {
            foreach ( [ 'weekly' => true, 'full' => false, 'off' => false ] as $mode => $told ) {
                fresh( [ 'object_upkeep' => $mode ] );
                $prepare();
                $GLOBALS['ini']['session.save_handler'] = 'redis';
                expect_same( [], visit( '2026-12-24 05:00' ), $case . ', ' . $mode . ': not cleaned' );
                expect_same( $told, str_contains( implode( ' ', YSCacheUpkeep::advice() ), 'sessions' ), $case . ', ' . $mode . ': the advice about sessions' );
            }
        }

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
            'a Redis array' => static function (): void { $GLOBALS['wp_object_cache'] = new FakeWpRedis( new RedisArray() ); },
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
        $GLOBALS['on_flush'] = static function (): void {};
        expect_same( [ 'flush object cache', 'reset opcache' ], visit( '2026-12-24 05:00' ), 'both: OPcache comes last, so that it is not off while Redis frees its memory' );
        expect_same( [ 2000000, [ at( '2026-12-24 06:00' ), at( '2026-12-24 06:00' ) ] ], [ $GLOBALS['slept'], $GLOBALS['saved_before'] ], 'each is recorded before it starts' );
        // 等 Redis 的那兩秒裡有別的請求進來：OPcache 一分鐘後再看。
        fresh();
        redis( 300 );
        $GLOBALS['opcache'] = opcache( true );
        $GLOBALS['on_flush'] = static function (): void { $GLOBALS['fpm'] = 2; };
        expect_same( FLUSH, visit( '2026-12-24 05:00' ), 'another request started in the meantime' );
        $GLOBALS['fpm'] = 1;
        expect_same( RESET, visit( '2026-12-24 05:01' ), 'OPcache follows a minute later' );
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
        fresh();
        $GLOBALS['wp_object_cache'] = new FakeWpRedis( redis( 5000 ) );
        $GLOBALS['ini']['session.save_handler'] = 'redis';
        expect_same( [], visit( '2026-12-24 05:00' ), 'those constants mean nothing to WP Redis, which clears everything' );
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
