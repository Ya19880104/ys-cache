<?php

namespace YangSheep\Cache;

use YangSheep\Cache\Database\YSCacheSettingsRepo;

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
 * - OPcache 只在 PHP-FPM 沒有其他請求在跑的時候重設，不然一分鐘後再看（見 alone()）；不是 PHP-FPM 就不自動重設，只提醒。
 * - Redis 快到上限（97%）而且不會自己淘汰，或沒有上限而用到設定值的四倍時不等離峰：再等下去網站會先塞住。
 * - Redis 滿了、拒絕寫入時，Redis Object Cache 會讓每個請求都變成錯誤頁：出錯的那個請求結束時就清（refused()），不等下一次檢查。
 * - PHP 的 session 也放在 Redis 時不自動清：訪客會登出、購物車會不見。
 *
 * 只在網頁請求裡做：命令列（WP-CLI、主機排程）有自己的 OPcache，在那裡重設不會動到網站的。平常的請求只比對一個已經載入的時間；
 * 該檢查時，等 shutdown 上的程式都做完、回應也送給訪客之後才開始。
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
    /** 該重設 OPcache、卻有別的請求在跑時，過多久再看。 */
    private const RETRY = 60;
    /** 鎖不會放開，只會到期：比 RETRY 短，一分鐘後才看得了。它只要撐到這次檢查寫下紀錄，清除是之後的事。 */
    private const LOCK_SECONDS = 50;
    /** 兩次清除至少間隔：比一天、一週少幾個小時，下一次才不會因為差幾分鐘而錯過離峰時段。 */
    private const DAILY = 72000;
    private const WEEKLY = 561600;
    /** 沒有上限的 Redis 不等離峰的清除至少隔這麼久：還沒有東西出錯，很快又滿時不必一直清。 */
    private const URGENT = 21600;
    /** 重設之後這段時間內又滿了，就是重設沒有用。每小時才看一次，第二次檢查會落在兩小時多一點，所以留半小時。 */
    private const REFILL = 9000;
    /** 清了沒有用時停多久。 */
    private const HOLD = 604800;
    /** 清完還剩超過這個比例，就是沒有用。 */
    private const LEFT = 0.8;
    private const NOTHING = [ 'last' => 0, 'refilled' => 0, 'held' => 0, 'failed' => 0, 'limits' => '' ];
    /** 這個請求遇到 Redis 滿了、拒絕寫入。 */
    private static bool $refused = false;

    public static function register(): void {
        if ( ! YSCacheStorage::commandLine() ) {
            add_action( 'shutdown', [ self::class, 'maybeRun' ], 90, 0 );
            add_action( 'redis_object_cache_error', [ self::class, 'refused' ] );
        }
    }

    /** 停用外掛：刪掉紀錄與鎖。停用的這個請求結束時不再檢查，不然又會寫回去。 */
    public static function deactivate(): void {
        remove_action( 'shutdown', [ self::class, 'maybeRun' ], 90 );
        remove_action( 'redis_object_cache_error', [ self::class, 'refused' ] );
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

    /**
     * shutdown：到了檢查的時間，就排到 shutdown 的最後（run()）。同一個優先序上還有別的收尾，例如清除頁面快取，這時才加上的排在它們後面。
     * 不用 PHP 的 shutdown 函式：那時 WordPress 已經關閉物件快取（wp_cache_close()），有些物件快取就清不了了。
     */
    public static function maybeRun(): void {
        if ( self::$refused || ! self::waiting( self::state(), time() ) ) {
            add_action( 'shutdown', [ self::class, 'run' ], PHP_INT_MAX, 0 );
        }
    }

    /**
     * Redis Object Cache 出錯，接著就會顯示錯誤頁、結束程式。錯誤是 Redis 滿了、拒絕寫入時，網站的每個請求都會這樣：這個請求結束時就清。
     * 已經在 shutdown 裡時，之後的 shutdown 都不會執行，當場就清（回應已經送出了）。
     */
    public static function refused( $failure ): void {
        if ( ! $failure instanceof \Throwable || ! str_starts_with( $failure->getMessage(), 'OOM ' ) ) {
            return;
        }
        self::$refused = true;
        if ( doing_action( 'shutdown' ) ) {
            self::run();
        }
    }

    /** shutdown 的最後：搶到鎖就先把回應送給訪客，再檢查。任何失敗都不影響這次請求。 */
    public static function run(): void {
        try {
            $now = time();
            if ( ! YSCacheCatchUp::acquire( $now, self::LOCK_OPTION, self::LOCK_SECONDS ) ) {
                return;
            }
            if ( function_exists( 'fastcgi_finish_request' ) ) {
                fastcgi_finish_request();
            } elseif ( function_exists( 'litespeed_finish_request' ) ) {
                litespeed_finish_request();
            }
            // Redis Object Cache 清不成時會直接結束程式，之後的收尾都不會執行：這次請求排入的預載先寫下來。
            YSCachePreload::checkpoint();
            self::check( $now );
        } catch ( \Throwable $failure ) {
            return;
        }
    }

    /** 還沒到下一次檢查的時間。記下的時間比一次的間隔還遠，是時鐘調回去過，不等。 */
    private static function waiting( array $state, int $now ): bool {
        $next = (int) ( $state['next'] ?? 0 );
        return $now < $next && $next <= $now + self::INTERVAL;
    }

    private static function check( int $now ): void {
        // 物件快取滿了、寫不進去時，快取裡的紀錄一直是舊的：搶到鎖之後以資料庫的為準，不會每次搶到都再清一次。
        $state = self::state( true );
        if ( ! self::$refused && self::waiting( $state, $now ) ) {
            return;
        }
        $settings = self::sanitize( YSCacheSettingsRepo::get() );
        // 讀不到設定時手上是預設值（滿了就清），網站卻可能把整理關掉了：這次不做，一分鐘後再看。
        // is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的 YSCacheSettingsRepo。
        if ( is_callable( [ YSCacheSettingsRepo::class, 'readable' ] ) && ! YSCacheSettingsRepo::readable() ) {
            if ( ! self::$refused ) {
                // Redis 拒絕寫入的請求不能存選項：又出錯，程式就結束了。
                $state['next'] = $now + self::RETRY;
                update_option( self::OPTION, $state, true );
            }
            return;
        }
        $quiet = ( (int) wp_date( 'G', $now ) - $settings['upkeep_hour'] + 24 ) % 24 < self::WINDOW_HOURS;
        $state['next'] = $now + self::INTERVAL;
        $state['checked'] = $now;
        if ( self::$refused ) {
            // 出錯之後這個請求就當作沒有連線：重新連一次，才讀得到用量、清得掉。從這裡到清除為止不能用到 WordPress 的選項（上面的設定與
            // 時區先讀好）：alloptions 不在 Redis 裡時會寫進去，又出錯而結束程式。
            $GLOBALS['wp_object_cache'] = null;
            wp_cache_init();
        }
        $object = self::objectCache();
        $last = (int) ( $state['object']['last'] ?? 0 );
        [ $flush, $state['object'] ] = self::planObjectCache( $settings['object_upkeep'], $settings['object_limit_mb'] * 1048576, $object, $state['object'] ?? [], $quiet, $now );
        if ( $flush ) {
            // 先記下再動手：清除途中被中止時，下一個請求不會又從頭清一次。先記成沒有清成：Redis Object Cache 清不成時直接結束程式，輪不到下面。
            $state['object']['failed'] = $now;
            $state['object']['before'] = (int) $object['used'];
            self::record( $state );
            $left = self::flush( $object['used'] );
            if ( $left === false ) {
                // 沒有清成：不算清過，下一次檢查再試。
                $state['object']['last'] = $last;
            } else {
                $state['object']['failed'] = 0;
            }
            if ( is_int( $left ) ) {
                $state['object']['after'] = $left;
                $state['object']['held'] = $left > $object['used'] * self::LEFT ? $now : 0;
            }
        }
        // OPcache 排在最後：重設之後要等這個請求結束才會重新開始快取，不能讓它等 Redis 釋放記憶體。
        [ $reset, $state['opcache'], $busy ] = self::planOpcache( $settings['opcache_upkeep'], self::opcache(), $state['opcache'] ?? [], $quiet, $now );
        if ( $busy ) {
            $state['next'] = $now + self::RETRY;
        }
        update_option( self::OPTION, $state, true );
        if ( $reset ) {
            // opcache.restrict_api 不允許時發出警告並回傳 false。
            @opcache_reset();
        }
    }

    /**
     * OPcache 這次要不要重設，以及新的紀錄：last 上一次重設、refilled 重設後過了幾秒又滿（0 是還沒滿）、held 從什麼時候起不再重設、
     * limits 當時的上限、seen 看到的用量。第三個值是「該重設了，但有別的請求在跑」。
     *
     * @return array{0:bool,1:array,2:bool}
     */
    private static function planOpcache( string $mode, array $usage, array $before, bool $quiet, int $now ): array {
        $state = self::carried( $before, $usage['limits'] ?? '', $now );
        $state['seen'] = $usage;
        if ( $usage === [] ) {
            return [ false, $state, false ];
        }
        if ( $usage['full'] && $state['last'] > 0 && $state['refilled'] === 0 ) {
            $state['refilled'] = $now - $state['last'];
            $state['held'] = $state['refilled'] <= self::REFILL ? $now : 0;
        }
        $due = $usage['fpm'] && ! $usage['restarting'] && self::due( $mode, $usage['full'], false, $state, $quiet, $now );
        $busy = $due && ! self::alone();
        if ( $due && ! $busy ) {
            $state['last'] = $now;
            $state['refilled'] = 0;
        }
        return [ $due && ! $busy, $state, $busy ];
    }

    /**
     * 這個 PHP-FPM 集區現在是不是只有這一個請求；看不出來時當成不是。PHP 清空 OPcache 的瞬間，剛開始執行的其他請求可能正在讀裡面的內容：
     * 那個行程會當掉，或把壞掉的程式碼存起來，整站跟著出錯（php-src 的 #14471，PHP-FPM 至今沒有修正）。只有一個請求時不會遇到；
     * 也不會有執行很久的請求擋住重設，三分鐘後被 PHP 中止（opcache.force_restart_timeout）。
     */
    private static function alone(): bool {
        try {
            $status = fpm_get_status();
        } catch ( \Throwable $failure ) {
            return false;
        }
        // 不用 active-processes：它每秒才校正一次，ondemand 剛開的行程處理第一個請求時會少算一個。procs 是每個行程當下的狀態。
        $busy = array_filter( (array) ( $status['procs'] ?? [] ), static fn ( $process ): bool => ( $process['state'] ?? '' ) !== 'Idle' );
        return count( $busy ) === 1;
    }

    /** 站長自己按「重設 OPcache」：最多等三秒，挑沒有其他請求的時候（見 alone()）；等不到照樣重設。回傳 PHP 有沒有接受。 */
    public static function resetOpcache(): bool {
        if ( ! function_exists( 'opcache_reset' ) ) {
            return false;
        }
        for ( $wait = 0; $wait < 30 && function_exists( 'fpm_get_status' ) && ! self::alone(); $wait++ ) {
            usleep( 100000 );
        }
        // opcache.restrict_api 不允許時發出警告並回傳 false。
        return @opcache_reset();
    }

    /**
     * 物件快取這次要不要清，以及新的紀錄（同上；before 與 after 是上一次清除前後的用量）。
     *
     * @return array{0:bool,1:array}
     */
    private static function planObjectCache( string $mode, int $size, array $usage, array $before, bool $quiet, int $now ): array {
        $state = self::carried( $before, ( $usage['used'] ?? null ) === null ? '' : $usage['limit'] . '|' . $usage['policy'] . '|' . $size, $now );
        $state['seen'] = $usage;
        if ( $usage === [] || ( $usage['sessions'] && ! self::$refused ) ) {
            return [ false, $state ];
        }
        $full = false;
        $urgent = false;
        if ( $usage['used'] !== null && ! $usage['evicts'] ) {
            $full = $usage['used'] >= ( $usage['limit'] > 0 ? $usage['limit'] * 0.9 : $size );
            // volatile-* 滿了會先淘汰有期限的資料，不是馬上出錯。
            $urgent = $usage['limit'] > 0
                ? $usage['used'] >= $usage['limit'] * 0.97 && ! str_starts_with( $usage['policy'], 'volatile-' )
                : $usage['used'] >= $size * 4 && $now - $state['last'] >= self::URGENT;
        }
        if ( $usage['used'] !== null && $usage['used'] <= ( $state['before'] ?? 0 ) * self::LEFT ) {
            // 上一次沒有等到結果，其實已經清掉了。
            $state['failed'] = 0;
        }
        $due = self::$refused ? $mode !== 'off' : self::due( $mode, $full, $urgent, $state, $quiet, $now );
        if ( $due ) {
            $state['last'] = $now;
        }
        return [ $due, $state ];
    }

    /** 上一次的紀錄；上限改了，或停了七天之後，重新給一次機會。$limits 是空字串（這次讀不到）時沿用原本的。 */
    private static function carried( array $before, string $limits, int $now ): array {
        $state = array_replace( self::NOTHING, $before );
        foreach ( [ 'last', 'held' ] as $time ) {
            // 記下的時間在未來，是時鐘調回去過。
            $state[ $time ] = $state[ $time ] > $now ? 0 : $state[ $time ];
        }
        if ( $limits !== '' && $limits !== $state['limits'] ) {
            $state['limits'] = $limits;
            $state['refilled'] = 0;
            $state['held'] = 0;
        } elseif ( $now - $state['held'] >= self::HOLD ) {
            $state['held'] = 0;
        }
        return $state;
    }

    /** 站長選了固定週期時照週期做，清了沒有用也照做；快塞住的時候不論哪一種都不等離峰，除非上一次清了沒有用。 */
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

    /**
     * 清除物件快取，回傳清完的用量（讀不到用量時是 null），沒有清成時是 false。Redis 可能在背景釋放記憶體（lazyfree）：最多等兩秒。
     *
     * @return int|null|false
     */
    private static function flush( ?int $before ) {
        if ( ! wp_cache_flush() ) {
            return false;
        }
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
     * 這個程序的 OPcache 用量；沒有 OPcache，或主機不讓 PHP 讀取、重設時是空陣列。fpm 是看不看得到有沒有其他請求在跑。
     *
     * @return array{}|array{full:bool,names_full:bool,used:int,total:int,files:int,rate:float,restarting:bool,fpm:bool,limits:string}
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
            'fpm'        => function_exists( 'fpm_get_status' ),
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
        // Redis Object Cache 設定成只清這個網站前綴的鍵時，session 不受影響。其他物件快取不認得這兩個常數。
        $ownKeysOnly = is_object( $GLOBALS['wp_object_cache'] ?? null ) && method_exists( $GLOBALS['wp_object_cache'], 'redis_instance' )
            && defined( 'WP_REDIS_PREFIX' ) && (string) WP_REDIS_PREFIX !== '' && defined( 'WP_REDIS_SELECTIVE_FLUSH' ) && WP_REDIS_SELECTIVE_FLUSH;
        return [
            'used'     => $known ? (int) $memory['used_memory'] : null,
            'limit'    => $limit,
            'policy'   => $policy,
            // 到了上限就自己淘汰最少用的資料，不必清。
            'evicts'   => $limit > 0 && str_starts_with( $policy, 'allkeys-' ),
            'sessions' => ! $ownKeysOnly && in_array( strtolower( (string) ini_get( 'session.save_handler' ) ), [ 'redis', 'rediscluster', 'relay' ], true ),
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
        $modes = self::sanitize( YSCache::settings() );
        $advice = [];
        $opcache = $status['opcache'];
        $names = ! empty( $opcache['names_full'] );
        $limit = $names ? 'opcache.max_accelerated_files' : 'opcache.memory_consumption';
        $present = $names ? (string) ini_get( 'opcache.max_accelerated_files' ) : size_format( $opcache['total'] ?? 0 );
        // 現在不滿（例如 PHP 重新啟動過）就沒有事，等又滿了再說。
        if ( empty( $opcache['full'] ) ) {
            $opcache = [];
        }
        if ( $opcache !== [] && ! $opcache['fpm'] ) {
            $advice[] = sprintf(
                /* translators: 1: name of the PHP setting, 2: its present value. */
                __( 'OPcache is full. Ask your host to raise %1$s (now %2$s).', 'ys-cache' ),
                $limit,
                $present
            );
        } elseif ( $opcache !== [] && $opcache['refilled'] > 0 && $opcache['refilled'] < 86400 ) {
            $advice[] = sprintf(
                /* translators: 1: how long it took, such as "3 hours", 2: name of the PHP setting, 3: its present value. */
                __( 'OPcache was full again %1$s after the last automatic reset, so it is too small for this site. Ask your host to raise %2$s (now %3$s).', 'ys-cache' ),
                human_time_diff( 0, $opcache['refilled'] ),
                $limit,
                $present
            );
            if ( $opcache['held'] > 0 && $modes['opcache_upkeep'] === 'full' ) {
                $advice[] = __( 'Resetting does not help until then, so automatic resets pause for seven days.', 'ys-cache' );
            }
        }
        $object = $status['object'];
        $mode = $modes['object_upkeep'];
        if ( $object === [] ) {
            return $advice;
        }
        if ( $object['failed'] > 0 && $mode !== 'off' ) {
            $advice[] = __( 'The object cache could not be cleared automatically. Check its connection, and whether your host allows clearing it.', 'ys-cache' );
        }
        // 會自己淘汰的、讀不到用量的，「滿了才清」本來就不會清；選了固定週期卻因為 session 沒有做，才要說。
        if ( $object['sessions'] && $mode !== 'off' && ( $mode !== 'full' || ( $object['used'] !== null && ! $object['evicts'] ) ) ) {
            $advice[] = __( 'PHP sessions may be stored in the same Redis server, so YS CACHE does not clean it automatically: visitors could be logged out or lose their cart.', 'ys-cache' );
        }
        if ( $object['used'] === null ) {
            return $advice;
        }
        if ( $object['limit'] === 0 ) {
            $advice[] = __( 'This Redis server has no memory limit, so it can use up the memory of the whole server. Ask your host to set maxmemory, with the policy allkeys-lru.', 'ys-cache' );
        } elseif ( ! $object['evicts'] ) {
            $advice[] = sprintf(
                /* translators: %s: name of the Redis memory policy, such as noeviction. */
                __( 'When this Redis server reaches its limit, it can refuse new data instead of removing old data (policy: %s), and the site may then show an error page. Ask your host to set the policy allkeys-lru.', 'ys-cache' ),
                $object['policy']
            );
        }
        if ( $object['held'] > 0 && $mode === 'full' ) {
            $advice[] = __( 'The last automatic cleaning did not bring the usage down, so other sites probably use the same Redis server. Automatic cleaning pauses for seven days.', 'ys-cache' );
        }
        return $advice;
    }

    /**
     * 清除之前的紀錄直接寫進資料庫：Redis 拒絕寫入時，update_option() 更新快取又會出錯，程式在清除之前就結束了。快取裡的舊紀錄
     * 接著就清掉。
     */
    private static function record( array $state ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'yes') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
            self::OPTION,
            serialize( $state )
        ) );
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
