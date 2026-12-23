<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * OPcache 與物件快取（Redis）的定期整理。和頁面快取各自獨立：清除頁面、改快取效期都不動它們，清它們也不影響頁面快取。目的只有一個，
 * 不讓它們塞滿主機給的記憶體。
 *
 * 為什麼需要：
 * - OPcache 的記憶體是固定的。滿了之後，放不進去的 PHP 檔案每次請求都要重新編譯；PHP 只有在作廢的部分超過 5% 時才會自己重來，平常就一直
 *   滿著，清除（重設）才會空出來。
 * - Redis 沒有設上限（maxmemory）時只進不出，會把伺服器的記憶體用完；設了上限、政策卻不是 allkeys-* 時，滿了就寫不進去。
 *
 * 做法：載入 WordPress 的網頁請求結束時，大約每小時看一次用量。預設滿了才清，而且等到離峰時段（設定的時刻起三小時，網站時區）、一天最多
 * 一次；也可以改成每天、每週固定清，或關閉。
 * - 清了沒有用就停七天：OPcache 重設後第一次檢查又滿了，代表檔案本來就放不下，要請主機加大；Redis 清完用量沒有下降，代表用量是同一台
 *   Redis 的其他網站的。原因由 advice() 說明，顯示在設定頁與網站健康狀態。
 * - Redis 快到上限（97%），或沒有上限而用到設定值的四倍時不等離峰：再等下去網站會先塞住。
 * - PHP 的 session 也放在 Redis 時不自動清：訪客會登出、購物車會不見。
 *
 * 只在網頁請求裡做：命令列（WP-CLI、主機排程）有自己的 OPcache，在那裡重設不會動到網站的。平常的請求只比對一個已經載入的時間。
 */
final class YSCacheUpkeep {
    /** 紀錄：下一次檢查的時間、上一次看到的用量、上一次清除與結果。跟著其他選項一起載入，平常的請求不多一次查詢。 */
    public const OPTION = 'ys_cache_upkeep';
    public const LOCK_OPTION = 'ys_cache_upkeep_lock';
    /** 滿了才清、每天、每週、不清。 */
    public const MODES = [ 'full', 'daily', 'weekly', 'off' ];
    /** 這裡的設定。只改它們時不清除頁面快取（YSCache::KEEP_CACHE_KEYS）。 */
    public const KEYS = [ 'opcache_upkeep', 'object_upkeep', 'object_limit_mb', 'upkeep_hour' ];
    public const DEFAULT_HOUR = 5;
    /** 沒有上限的 Redis 用超過這麼多 MB 就清。 */
    public const DEFAULT_LIMIT_MB = 256;
    public const MIN_LIMIT_MB = 32;
    public const MAX_LIMIT_MB = 65536;
    /** 離峰時段從設定的時刻起幾個小時：每小時才看一次，快取命中也不載入 WordPress，只給一個小時可能剛好沒有請求。 */
    public const WINDOW_HOURS = 3;
    private const INTERVAL = 3600;
    private const LOCK_SECONDS = 300;
    /** 兩次清除至少間隔：比一天、一週少幾個小時，下一次才不會因為差幾分鐘而錯過離峰時段。 */
    private const DAILY = 72000;
    private const WEEKLY = 561600;
    /** 重設之後這段時間內又滿了，就是重設沒有用（每小時看一次，晚一點看到也算）。 */
    private const REFILL = 7200;
    /** 清了沒有用時停多久。 */
    private const HOLD = 604800;
    /** 清完還剩超過這個比例，就是沒有用。 */
    private const LEFT = 0.8;
    private const NOTHING = [ 'last' => 0, 'refilled' => 0, 'held' => 0, 'limits' => '' ];

    public static function register(): void {
        if ( ! YSCacheStorage::commandLine() ) {
            add_action( 'shutdown', [ self::class, 'maybeRun' ], 90, 0 );
        }
    }

    /** 停用外掛：刪掉紀錄與鎖。 */
    public static function deactivate(): void {
        delete_option( self::OPTION );
        delete_option( self::LOCK_OPTION );
    }

    /** 這幾項設定的合法值；看不懂的用預設。 */
    public static function sanitize( array $settings ): array {
        $mode = static fn ( $value ): string => in_array( $value, self::MODES, true ) ? $value : self::MODES[0];
        $hour = filter_var( $settings['upkeep_hour'] ?? null, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0, 'max_range' => 23 ] ] );
        $limit = filter_var( $settings['object_limit_mb'] ?? null, FILTER_VALIDATE_INT );
        return [
            'opcache_upkeep'  => $mode( $settings['opcache_upkeep'] ?? '' ),
            'object_upkeep'   => $mode( $settings['object_upkeep'] ?? '' ),
            'object_limit_mb' => $limit === false ? self::DEFAULT_LIMIT_MB : max( self::MIN_LIMIT_MB, min( self::MAX_LIMIT_MB, $limit ) ),
            'upkeep_hour'     => $hour === false ? self::DEFAULT_HOUR : $hour,
        ];
    }

    /** shutdown：到了檢查的時間、搶到鎖就檢查。任何失敗都不影響這次請求。 */
    public static function maybeRun(): void {
        try {
            $now = time();
            if ( $now < (int) ( self::state()['next'] ?? 0 ) || ! YSCacheCatchUp::acquire( $now, self::LOCK_OPTION, self::LOCK_SECONDS ) ) {
                return;
            }
            self::check( $now );
        } catch ( \Throwable $failure ) {
            return;
        }
    }

    private static function check( int $now ): void {
        // 物件快取滿了、寫不進去時，快取裡的紀錄一直是舊的：搶到鎖之後以資料庫的為準，不會每次搶到都再清一次。
        $state = self::state( true );
        if ( $now < (int) ( $state['next'] ?? 0 ) ) {
            return;
        }
        $settings = self::sanitize( YSCache::settings() );
        $quiet = ( (int) wp_date( 'G', $now ) - $settings['upkeep_hour'] + 24 ) % 24 < self::WINDOW_HOURS;
        $state['next'] = $now + self::INTERVAL;
        $state['checked'] = $now;
        $opcache = self::opcache();
        $object = self::objectCache();
        [ $reset, $state['opcache'] ] = self::planOpcache( $settings['opcache_upkeep'], $opcache, $state['opcache'] ?? [], $quiet, $now );
        [ $flush, $state['object'] ] = self::planObjectCache( $settings['object_upkeep'], $settings['object_limit_mb'] * 1048576, $object, $state['object'] ?? [], $quiet, $now );
        // 先記下再動手：清除途中被中止時，下一個請求不會又從頭清一次。
        update_option( self::OPTION, $state, true );
        if ( $reset ) {
            opcache_reset();
        }
        if ( $flush ) {
            $left = self::flush( $object['used'] );
            if ( $object['used'] !== null ) {
                $state['object']['before'] = $object['used'];
                $state['object']['after'] = $left;
                $state['object']['held'] = $left > $object['used'] * self::LEFT ? $now : 0;
            }
            update_option( self::OPTION, $state, true );
        }
    }

    /**
     * OPcache 這次要不要重設，以及新的紀錄：last 上一次重設、refilled 重設後過了幾秒又滿（0 是還沒滿）、held 從什麼時候起不再重設、
     * limits 當時的上限、seen 看到的用量。
     *
     * @return array{0:bool,1:array}
     */
    private static function planOpcache( string $mode, array $usage, array $before, bool $quiet, int $now ): array {
        $state = self::carried( $before, $usage['limits'] ?? '', $now );
        $state['seen'] = $usage;
        if ( $usage === [] ) {
            return [ false, $state ];
        }
        if ( $usage['full'] && $state['last'] > 0 && $state['refilled'] === 0 ) {
            $state['refilled'] = $now - $state['last'];
            $state['held'] = $state['refilled'] <= self::REFILL ? $now : 0;
        }
        $due = ! $usage['restarting'] && self::due( $mode, $usage['full'], false, $state, $quiet, $now );
        if ( $due ) {
            $state['last'] = $now;
            $state['refilled'] = 0;
        }
        return [ $due, $state ];
    }

    /**
     * 物件快取這次要不要清，以及新的紀錄（同上；before 與 after 是上一次清除前後的用量）。
     *
     * @return array{0:bool,1:array}
     */
    private static function planObjectCache( string $mode, int $size, array $usage, array $before, bool $quiet, int $now ): array {
        $state = self::carried( $before, $usage === [] ? '' : $usage['limit'] . '|' . $usage['policy'] . '|' . $size, $now );
        $state['seen'] = $usage;
        if ( $usage === [] || $usage['sessions'] ) {
            return [ false, $state ];
        }
        $full = false;
        $urgent = false;
        if ( $usage['used'] !== null && ! $usage['evicts'] ) {
            $full = $usage['used'] >= ( $usage['limit'] > 0 ? $usage['limit'] * 0.9 : $size );
            $urgent = $usage['used'] >= ( $usage['limit'] > 0 ? $usage['limit'] * 0.97 : $size * 4 );
        }
        $due = self::due( $mode, $full, $urgent, $state, $quiet, $now );
        if ( $due ) {
            $state['last'] = $now;
        }
        return [ $due, $state ];
    }

    /** 上一次的紀錄；上限改了，或停了七天之後，重新給一次機會。 */
    private static function carried( array $before, string $limits, int $now ): array {
        $state = array_replace( self::NOTHING, $before );
        if ( $limits !== $state['limits'] ) {
            $state['limits'] = $limits;
            $state['refilled'] = 0;
            $state['held'] = 0;
        } elseif ( $now - $state['held'] >= self::HOLD ) {
            $state['held'] = 0;
        }
        return $state;
    }

    /** 站長選了固定週期時照週期做，清了沒有用也照做；快塞住的時候不論哪一種都立刻清，除非上一次清了沒有用。 */
    private static function due( string $mode, bool $full, bool $urgent, array $state, bool $quiet, int $now ): bool {
        if ( $mode === 'off' ) {
            return false;
        }
        if ( $urgent && $state['held'] === 0 ) {
            return true;
        }
        return $quiet && $now - $state['last'] >= ( $mode === 'weekly' ? self::WEEKLY : self::DAILY )
            && ( $mode !== 'full' || ( $full && $state['held'] === 0 ) );
    }

    /** 清除物件快取，回傳清完的用量。Redis 可能在背景釋放記憶體（lazyfree）：最多等兩秒。讀不到用量時不等。 */
    private static function flush( ?int $before ): ?int {
        wp_cache_flush();
        if ( $before === null ) {
            return null;
        }
        $left = self::objectCache()['used'] ?? null;
        for ( $wait = 0; $wait < 10 && ( $left ?? $before ) > $before * self::LEFT; $wait++ ) {
            usleep( 200000 );
            $left = self::objectCache()['used'] ?? null;
        }
        return $left ?? $before;
    }

    /**
     * 這個程序的 OPcache 用量；沒有 OPcache，或主機不讓 PHP 讀取、重設時是空陣列。
     *
     * @return array{}|array{full:bool,names_full:bool,used:int,total:int,files:int,rate:float,restarting:bool,limits:string}
     */
    public static function opcache(): array {
        try {
            // opcache.restrict_api 不允許時回傳 false 並發出警告。
            $status = function_exists( 'opcache_get_status' ) && function_exists( 'opcache_reset' ) ? @opcache_get_status( false ) : false;
        } catch ( \Throwable $failure ) {
            $status = false;
        }
        if ( ! is_array( $status ) || empty( $status['opcache_enabled'] ) || ! is_array( $status['memory_usage'] ?? null ) ) {
            return [];
        }
        $memory = $status['memory_usage'];
        $counts = is_array( $status['opcache_statistics'] ?? null ) ? $status['opcache_statistics'] : [];
        // 檔案數（opcache.max_accelerated_files）到上限時，記憶體還有空間也放不進新的檔案。
        $namesFull = ( $counts['max_cached_keys'] ?? 0 ) > 0 && ( $counts['num_cached_keys'] ?? 0 ) >= $counts['max_cached_keys'];
        return [
            'full'       => $namesFull || ! empty( $status['cache_full'] ),
            'names_full' => $namesFull,
            'used'       => (int) ( ( $memory['used_memory'] ?? 0 ) + ( $memory['wasted_memory'] ?? 0 ) ),
            'total'      => (int) ( ( $memory['used_memory'] ?? 0 ) + ( $memory['wasted_memory'] ?? 0 ) + ( $memory['free_memory'] ?? 0 ) ),
            'files'      => (int) ( $counts['num_cached_scripts'] ?? 0 ),
            'rate'       => round( (float) ( $counts['opcache_hit_rate'] ?? 0 ), 1 ),
            'restarting' => ! empty( $status['restart_pending'] ) || ! empty( $status['restart_in_progress'] ),
            'limits'     => ini_get( 'opcache.memory_consumption' ) . '|' . ini_get( 'opcache.max_accelerated_files' ),
        ];
    }

    /**
     * 這個網站的外部物件快取與用量；沒有外部物件快取時是空陣列，讀不到用量時 used 是 null。只認得 Redis Object Cache 與 WP Redis 的連線。
     * 用量是整台 Redis 的，同一台的其他網站也算在內。
     *
     * @return array{}|array{used:?int,limit:int,policy:string,evicts:bool,sessions:bool}
     */
    public static function objectCache(): array {
        if ( ! wp_using_ext_object_cache() ) {
            return [];
        }
        $memory = [];
        try {
            $client = self::redis();
            $memory = $client === null ? [] : $client->info( 'memory' );
        } catch ( \Throwable $failure ) {
            $memory = [];
        }
        // Predis 依段落分組。
        $memory = is_array( $memory['Memory'] ?? null ) ? $memory['Memory'] : $memory;
        $known = is_array( $memory ) && is_numeric( $memory['used_memory'] ?? null );
        $limit = $known ? (int) ( $memory['maxmemory'] ?? 0 ) : 0;
        $policy = $known ? (string) ( $memory['maxmemory_policy'] ?? '' ) : '';
        // 只清這個網站前綴的鍵時，session 不受影響。
        $ownKeysOnly = defined( 'WP_REDIS_PREFIX' ) && (string) WP_REDIS_PREFIX !== '' && defined( 'WP_REDIS_SELECTIVE_FLUSH' ) && WP_REDIS_SELECTIVE_FLUSH;
        return [
            'used'     => $known ? (int) $memory['used_memory'] : null,
            'limit'    => $limit,
            'policy'   => $policy,
            // 到了上限就自己淘汰最少用的資料，不必清。
            'evicts'   => $limit > 0 && str_starts_with( $policy, 'allkeys-' ),
            'sessions' => ! $ownKeysOnly && str_starts_with( strtolower( (string) ini_get( 'session.save_handler' ) ), 'redis' ),
        ];
    }

    /** 物件快取外掛現在的 Redis 連線（PhpRedis、Predis 或 Relay）；沒有連線、不是 Redis 或是叢集（要逐台查詢）時是 null。 */
    private static function redis(): ?object {
        $cache = $GLOBALS['wp_object_cache'] ?? null;
        if ( ! is_object( $cache ) ) {
            return null;
        }
        if ( method_exists( $cache, 'redis_instance' ) && method_exists( $cache, 'redis_status' ) ) {
            $client = $cache->redis_status() ? $cache->redis_instance() : null;
        } else {
            $client = ! empty( $cache->is_redis_connected ) ? ( $cache->redis ?? null ) : null;
        }
        return is_object( $client ) && ! $client instanceof \RedisCluster && ! $client instanceof \RedisArray ? $client : null;
    }

    /**
     * 設定頁、網站健康狀態與命令列用的概況：上一次檢查的時間，以及兩種快取的用量與上一次清除的結果。命令列看不到網站的 OPcache，
     * 用網頁上一次檢查記下的。
     *
     * @return array{checked:int,opcache:array,object:array}
     */
    public static function status(): array {
        $state = self::state();
        $commandLine = YSCacheStorage::commandLine();
        $opcache = $commandLine ? ( $state['opcache']['seen'] ?? [] ) : self::opcache();
        $object = self::objectCache();
        return [
            'checked' => (int) ( $state['checked'] ?? 0 ),
            'opcache' => $opcache === [] ? [] : $opcache + self::history( $state['opcache'] ?? [] ),
            'object'  => $object === [] ? [] : $object + self::history( $state['object'] ?? [] ) + [
                'before' => (int) ( $state['object']['before'] ?? 0 ),
                'after'  => (int) ( $state['object']['after'] ?? 0 ),
            ],
        ];
    }

    private static function history( array $state ): array {
        return array_diff_key( array_replace( self::NOTHING, array_intersect_key( $state, self::NOTHING ) ), [ 'limits' => true ] );
    }

    /**
     * 要請主機處理的事（設定頁與網站健康狀態共用）；沒有時是空陣列。
     *
     * @return string[]
     */
    public static function advice( ?array $status = null ): array {
        $status ??= self::status();
        $advice = [];
        $opcache = $status['opcache'];
        if ( $opcache !== [] && $opcache['refilled'] > 0 && $opcache['refilled'] < 86400 ) {
            $names = $opcache['names_full'];
            $advice[] = sprintf(
                /* translators: 1: how long it took, such as "3 hours", 2: name of the PHP setting, 3: its present value. */
                __( 'OPcache was full again %1$s after the last automatic reset, so it is too small for this site. Ask your host to raise %2$s (now %3$s).', 'ys-cache' ),
                human_time_diff( 0, $opcache['refilled'] ),
                $names ? 'opcache.max_accelerated_files' : 'opcache.memory_consumption',
                $names ? (string) ini_get( 'opcache.max_accelerated_files' ) : size_format( $opcache['total'] )
            );
            if ( $opcache['held'] > 0 ) {
                $advice[] = __( 'Resetting does not help until then, so automatic resets pause for seven days.', 'ys-cache' );
            }
        }
        $object = $status['object'];
        if ( $object === [] || $object['used'] === null ) {
            return $advice;
        }
        if ( $object['limit'] === 0 ) {
            $advice[] = __( 'This Redis server has no memory limit, so it can use up the memory of the whole server. Ask your host to set maxmemory, with the policy allkeys-lru.', 'ys-cache' );
        } elseif ( ! $object['evicts'] ) {
            $advice[] = sprintf(
                /* translators: %s: name of the Redis memory policy, such as noeviction. */
                __( 'When this Redis server reaches its limit, it refuses new data instead of removing old data (policy: %s). Ask your host to set the policy allkeys-lru.', 'ys-cache' ),
                $object['policy']
            );
        }
        if ( $object['sessions'] && ! $object['evicts'] ) {
            $advice[] = __( 'PHP sessions may be stored in the same Redis server, so YS CACHE does not clean it automatically: visitors could be logged out or lose their cart.', 'ys-cache' );
        }
        if ( $object['held'] > 0 ) {
            $advice[] = __( 'The last automatic cleaning did not bring the usage down, so other sites probably use the same Redis server. Automatic cleaning pauses for seven days.', 'ys-cache' );
        }
        return $advice;
    }

    /** 紀錄；$fresh 時直接讀資料庫。 */
    private static function state( bool $fresh = false ): array {
        global $wpdb;
        $state = $fresh
            ? maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ) )
            : get_option( self::OPTION, [] );
        return is_array( $state ) ? $state : [];
    }
}
