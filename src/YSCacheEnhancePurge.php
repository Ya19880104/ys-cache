<?php

namespace YangSheep\Cache;

use YangSheep\Cache\Database\YSCacheSettingsRepo;

defined( 'ABSPATH' ) || exit;

final class YSCacheEnhancePurge {
    private const HOOK = 'ys_cache_retry_enhance_purge';
    private const PENDING = 'enhance_purge_pending';
    private const STOCK_PENDING = 'stock_purge_pending';
    private const RESULT = 'enhance_purge_result';
    private const RECOVERY = 'ys_cache_purge_recovery';
    /** HOOK 的參數：內容改變了，伺服器與 CDN 卻還沒有清，也排不進佇列（owe()）。 */
    private const OWED = 'ys_cache_purge_owed';
    private const COALESCE_SECONDS = 15;
    private const STOCK_COALESCE_SECONDS = 60;
    private const RECOVERY_SECONDS = 300;
    private const RETRY_WINDOW = 86400;
    private const RETRY_DELAYS = [ 30, 120, 300, 900, 1800, 3600, 7200, 14400 ];
    private const STOCK_BATCH = 20;
    private const WRITE_ATTEMPTS = 8;
    /** 這個請求停用了外掛的站（deactivate()；多站網路可以在一個請求裡逐站停用）=> 已經當場清過了沒有。 */
    private static array $off = [];
    /** 正在執行欠著的那一次清除（runOwed()）：又沒有做成了沒有；其他時候是 null。 */
    private static ?bool $again = null;
    /** 這個請求已經記過一次：排程清單讀不到或寫不進去，欠的清除排不進去（owe()）。 */
    private static bool $unread = false;

    public static function register(): void {
        add_action( self::HOOK, [ self::class, 'run' ], 10, 2 );
        add_action( 'admin_init', [ self::class, 'recoverSchedule' ] );
        add_filter( 'cron_schedules', [ self::class, 'cronSchedules' ] );
    }

    public static function onContentChange( array $settings ): void {
        self::enqueue( self::PENDING, $settings, [] );
    }

    /**
     * 內容改變了，現在卻清不了：讀不到設定（YSCache::invalidateUnread()），不知道要清哪些服務；自己的頁面沒有清成；或是佇列寫不進去。排一個工作，
     * 之後再清一次整站。記在 WP-Cron，不記在 PENDING：那一筆要有服務的身分，而且和設定在同一張資料表，多半也寫不進去。
     *
     * 又沒有做成時由 runOwed() 接著試。
     *
     * 先重讀排程清單才看有沒有排過：手上的是請求開始時的，欠著的那一次可能剛被 WP-Cron 做掉，這次的改變在它之後，要再做一次。
     *
     * @param int $wait 幾秒之後做第一次。
     */
    public static function owe( int $wait = self::STOCK_COALESCE_SECONDS ): void {
        if ( isset( self::$off[ get_current_blog_id() ] ) ) {
            return;
        }
        if ( self::$again !== null ) {
            self::$again = true;
            return;
        }
        if ( ! self::add( $wait, [ self::OWED ] ) ) {
            self::lost();
        }
    }

    /**
     * 已經排著，或現在排進去了。有外部物件快取時，資料庫斷線了清單還是讀得到，所以寫入的結果也要看。只有一次沒寫進去的話，再寫一次就好；資料庫整個
     * 斷線時每一個查詢都等好幾秒，不再試（同 YSCacheCatchUp::reloadSchedule()）。
     */
    private static function add( int $wait, array $args ): bool {
        $start = microtime( true );
        if ( YSCacheCatchUp::reloadSchedule() === false ) {
            return false;
        }
        return wp_next_scheduled( self::HOOK, $args ) || wp_schedule_single_event( time() + $wait, self::HOOK, $args )
            || ( microtime( true ) - $start < 2 && wp_schedule_single_event( time() + $wait, self::HOOK, $args ) );
    }

    /** 整站的清除排不進去，沒有別的地方記得它了：留一行紀錄，一個請求一行。 */
    private static function lost(): void {
        if ( ! self::$unread ) {
            self::$unread = true;
            error_log( 'YS CACHE: the scheduled tasks could not be read or saved, so a purge of the whole site was not scheduled. Use "Purge entire site" if visitors see old pages.' );
        }
    }

    public static function onStockChange( array $settings, array $urls ): void {
        $urls = array_values( array_filter( $urls, static fn ( $url ): bool => is_string( $url ) && $url !== '' && strlen( $url ) <= 2048 ) );
        if ( $urls !== [] ) {
            self::enqueue( self::STOCK_PENDING, $settings, $urls );
        }
    }

    /** 快取標籤找到的頁面（YSCacheTagIndex，本機已清除）：有 CDN、Nginx 或 LiteSpeed 時排進同一個佇列，只有本機快取時不必再做什麼。 */
    public static function onTaggedPages( array $settings, array $urls ): void {
        if ( self::pageTarget( $settings ) !== '' ) {
            self::onStockChange( $settings, $urls );
        }
    }

    /**
     * 逐頁清除的佇列還放得下幾個網址，下一次執行就全部送得完：標籤找到的頁面不會排在內容變更本身的頁面前面拖慢它。只有本機快取時不限。
     */
    public static function room( array $settings ): int {
        if ( self::pageTarget( $settings ) === '' ) {
            return PHP_INT_MAX;
        }
        $providers = (array) ( $settings['providers'] ?? [] );
        $limit = min( self::STOCK_BATCH, YSCacheProviders::targetBatchLimit( self::dispatchProviders( $providers, self::automaticCdnLayers( $providers ) ) ) );
        return max( 0, $limit - count( (array) ( YSCacheSettingsRepo::readPurgeRecord( self::STOCK_PENDING )['urls'] ?? [] ) ) );
    }

    /** 本機快取以外、逐頁清除要送到的服務的身分（target()）；沒有時是空字串。 */
    private static function pageTarget( array $settings ): string {
        $providers = (array) ( $settings['providers'] ?? [] );
        return self::target( $providers, self::automaticCdnLayers( $providers ), true, false );
    }

    private static function enqueue( string $name, array $settings, array $urls ): void {
        if ( empty( $settings['auto_purge'] ) ) {
            return;
        }
        $stock = $name === self::STOCK_PENDING;
        $providers = (array) ( $settings['providers'] ?? [] );
        $target = self::target( $providers, self::automaticCdnLayers( $providers ), $stock, ! empty( $settings['enabled'] ) );
        if ( $target === '' ) {
            return;
        }
        $sent = self::$off[ get_current_blog_id() ] ?? null;
        if ( $sent !== null ) {
            // 停用外掛的請求結束前還會送來整站清除（deactivate()），只送一次。只放圖片與樣式檔的 CDN 沒有頁面，不必清。
            if ( ! $stock && ! $sent ) {
                self::$off[ get_current_blog_id() ] = true;
                if ( ! YSCacheLiteSpeed::status()['available'] ) {
                    // 命令列清不了 LiteSpeed。留著的話，它的失敗會讓排在後面的 CDN 也不清，這裡又沒有下一次。
                    unset( $providers['litespeed'] );
                }
                try {
                    self::send( $providers, array_values( array_filter( self::automaticCdnLayers( $providers ), [ YSCacheProviders::class, 'scopeSupportsHtml' ] ) ) );
                } catch ( \Throwable $error ) {
                    // 停用照常完成：這些頁面等它們自己到期。
                }
            }
            return;
        }
        $change = wp_generate_uuid4();
        $now = time();
        $legacy = self::legacyTarget( $providers, self::automaticCdnLayers( $providers ), $stock, ! empty( $settings['enabled'] ) );
        for ( $try = 0; $try < self::WRITE_ATTEMPTS; $try++ ) {
            if ( $try > 1 ) {
                // 同一刻還有很多請求在寫（訂單一起完成）：錯開一點再試。
                usleep( random_int( 1000, 20000 ) );
            }
            $previous = YSCacheSettingsRepo::readPurgeRecord( $name );
            // 升級前以舊身分排入的同一個設定的工作：合併後換成目前的身分（legacyTarget()）。
            $sameTarget = ( $previous['target'] ?? '' ) === $target || ( $legacy !== '' && ( $previous['target'] ?? '' ) === $legacy );
            if ( $previous !== [] && ! $sameTarget ) {
                $current = self::current();
                if ( $current === null ) {
                    // 分不出哪一份設定比較新：排好的工作不動，讀得到時再清整站。
                    self::owe();
                    return;
                }
                $currentProviders = (array) ( $current['providers'] ?? [] );
                if ( empty( $current['auto_purge'] ) || self::target( $currentProviders, self::automaticCdnLayers( $currentProviders ), $stock, ! empty( $current['enabled'] ) ) !== $target ) {
                    // A request using older settings must not replace a newer target.
                    return;
                }
            }
            $pending = $sameTarget ? $previous : [];
            $pending['change'] = $change;
            $pending['target'] = $target;
            $pending['updated_at'] = max( (int) ( $pending['updated_at'] ?? 0 ), $now );
            $pending['next_run'] ??= $now + ( $stock ? self::STOCK_COALESCE_SECONDS : self::COALESCE_SECONDS );
            $pending['attempt'] ??= 0;
            if ( $stock ) {
                $pending['urls'] = array_replace( (array) ( $pending['urls'] ?? [] ), array_fill_keys( $urls, $change ) );
            }
            // A competing save keeps its first deadline, and a worker keeps its backoff.
            if ( YSCacheSettingsRepo::changePurgeRecord( $name, $previous ?: null, $pending ) ) {
                self::ensureRecovery();
                self::schedule( (int) $pending['next_run'] );
                return;
            }
        }
        // 寫不進去：不能就這樣漏掉。
        self::owe();
    }

    public static function lastResult(): array {
        $result = YSCacheSettingsRepo::readPurgeRecord( self::RESULT );
        $next = 0;
        $queued = [];
        foreach ( [ self::PENDING => 'all', self::STOCK_PENDING => 'stock' ] as $name => $scope ) {
            $pending = YSCacheSettingsRepo::readPurgeRecord( $name );
            if ( ! empty( $pending['change'] ) ) {
                $due = (int) ( $pending['next_run'] ?? time() );
                if ( $next === 0 || $due < $next ) {
                    $next = $due;
                    $queued = [ 'status' => 'queued', 'time' => (int) ( $pending['updated_at'] ?? time() ), 'scope' => $scope ];
                }
            }
        }
        if ( $result === [] && $queued === [] ) {
            return [];
        }
        $result = $result ?: $queued;
        if ( $next === 0 && ( $result['status'] ?? '' ) === 'retry' ) {
            $result['status'] = 'skipped';
        }
        $result['next_attempt'] = $next;
        return $result;
    }

    public static function cancel(): void {
        foreach ( [ self::PENDING, self::STOCK_PENDING ] as $name ) {
            for ( $try = 0; $try < self::WRITE_ATTEMPTS; $try++ ) {
                $pending = YSCacheSettingsRepo::readPurgeRecord( $name );
                if ( $pending === [] || YSCacheSettingsRepo::changePurgeRecord( $name, $pending, null ) ) {
                    break;
                }
            }
        }
        // 所有外掛的排程在同一份清單裡：改之前先重新讀取，讀不到就留著（YSCacheCatchUp::reloadSchedule()）：
        // 佇列已經空了，時間到了沒有東西要送，欠著的整站也只是多清一次。
        if ( YSCacheCatchUp::reloadSchedule() !== false ) {
            wp_unschedule_hook( self::HOOK );
        }
    }

    /**
     * 停用外掛：排好的工作都取消。停用本身也是一次整站變更：WordPress 接著改 active_plugins、結束請求，這時才會送來（YSCacheEarly 與
     * YSCacheInvalidation）。外掛已經停了，排進佇列也沒有人執行，所以當場清一次（enqueue()），CDN 才不會留著舊頁面到它們自己到期。
     */
    public static function deactivate(): void {
        self::$off[ get_current_blog_id() ] = false;
        self::cancel();
    }

    /** 啟用外掛：同一個請求裡先停用過的話，回到平常的樣子。 */
    public static function activate(): void {
        unset( self::$off[ get_current_blog_id() ] );
    }

    public static function cronSchedules( $schedules ): array {
        $schedules = is_array( $schedules ) ? $schedules : [];
        $schedules[self::RECOVERY] = [ 'interval' => self::RECOVERY_SECONDS, 'display' => 'YS CACHE' ];
        return $schedules;
    }

    public static function recoverSchedule(): void {
        if ( wp_next_scheduled( self::HOOK, [ self::RECOVERY ] ) ) {
            return;
        }
        foreach ( [ self::PENDING, self::STOCK_PENDING ] as $name ) {
            $pending = YSCacheSettingsRepo::readPurgeRecord( $name );
            if ( ! empty( $pending['change'] ) ) {
                self::ensureRecovery();
                self::schedule( (int) ( $pending['next_run'] ?? time() ) );
            }
        }
    }

    /** 現在存著的設定；讀不到時是 null。is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的 YSCache。 */
    private static function current(): ?array {
        return is_callable( [ YSCache::class, 'knownSettings' ] ) ? YSCache::knownSettings( true ) : YSCache::settings( true );
    }

    /**
     * @param mixed $job   WP-Cron 給的參數：OWED，或這個工作的時間、RECOVERY（這兩種不必分）。
     * @param mixed $until OWED 再試到什麼時候為止（runOwed()）；第一次沒有。
     */
    public static function run( $job = null, $until = 0 ): void {
        global $wpdb;
        if ( $job === self::OWED ) {
            self::runOwed( (int) $until );
            return;
        }
        $lock = 'ys_cache_enhance_' . substr( hash( 'sha256', DB_NAME . '/' . $wpdb->options ), 0, 44 );
        if ( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) !== '1' ) {
            self::schedule( time() + self::COALESCE_SECONDS );
            return;
        }
        try {
            self::runJob( self::PENDING );
            self::runJob( self::STOCK_PENDING );
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    /**
     * 清除欠著的整站。又沒有做成（還是讀不到設定、清不掉、寫不進去）就隔五分鐘再試，至少一天，最多兩天：每一次都清掉自己的整站，一直壞著的
     * 網站不能沒完沒了。期限跟著工作走，對齊到整天：同一天裡每次改變的期限相同，只排一個。
     *
     * 先排好下一次才做，做成了再取消：WP-Cron 執行之前就已經移掉這個工作，做到一半出錯或資料庫斷線時，還有下一次接著試。
     */
    private static function runOwed( int $until ): void {
        if ( $until > 0 && wp_next_scheduled( self::HOOK, [ self::OWED, $until + self::RETRY_WINDOW ] ) ) {
            // 隔天又有改變沒有清成，它的期限比較晚：由那一個接著試。
            return;
        }
        $next = [ self::OWED, $until ?: ( intdiv( time(), self::RETRY_WINDOW ) + 2 ) * self::RETRY_WINDOW ];
        self::scheduleRetry( $next );
        self::$again = false;
        try {
            if ( self::current() === null ) {
                self::$again = true;
            } else {
                YSCache::instance()->invalidateOnChange( 'owed' );
            }
            $again = self::$again;
        } finally {
            self::$again = null;
        }
        if ( $again ) {
            // 開始時讀不到排程清單的話，下一次還沒有排。
            if ( ! self::scheduleRetry( $next ) ) {
                self::lost();
            }
        } elseif ( YSCacheCatchUp::reloadSchedule() !== false ) {
            wp_clear_scheduled_hook( self::HOOK, $next );
        }
    }

    /**
     * 排好了，或已經過了期限、不必再試。
     *
     * @param array $next OWED 與期限。
     */
    private static function scheduleRetry( array $next ): bool {
        return time() >= $next[1] || wp_next_scheduled( self::HOOK, $next ) || self::add( self::RECOVERY_SECONDS, $next );
    }

    private static function runJob( string $name ): void {
        $pending = YSCacheSettingsRepo::readPurgeRecord( $name );
        if ( empty( $pending['change'] ) ) {
            return;
        }
        $settings = self::current();
        if ( $settings === null ) {
            // 這次讀不到設定：工作留著，晚一點再做。預設值裡沒有 CDN，照它判斷會把工作刪掉，CDN 就一直送出舊頁面。
            self::schedule( time() + self::COALESCE_SECONDS );
            return;
        }
        $stock = $name === self::STOCK_PENDING;
        $providers = (array) ( $settings['providers'] ?? [] );
        $cdn = self::automaticCdnLayers( $providers );
        $local = ! empty( $settings['enabled'] );
        $target = self::target( $providers, $cdn, $stock, $local );
        $legacy = $target !== '' && ( $pending['target'] ?? '' ) !== $target ? self::legacyTarget( $providers, $cdn, $stock, $local ) : '';
        if ( ! empty( $settings['auto_purge'] ) && $legacy !== '' && ( $pending['target'] ?? '' ) === $legacy ) {
            // 升級前以舊身分排入的同一個設定的工作：換成目前的身分照常執行，不當成別的設定整筆刪掉。
            $upgraded = array_replace( $pending, [ 'target' => $target ] );
            if ( ! YSCacheSettingsRepo::changePurgeRecord( $name, $pending, $upgraded ) ) {
                return;
            }
            $pending = $upgraded;
        }
        if ( empty( $settings['auto_purge'] ) || $target !== ( $pending['target'] ?? '' ) ) {
            YSCacheSettingsRepo::changePurgeRecord( $name, $pending, null );
            return;
        }
        $now = time();
        $due = (int) ( $pending['next_run'] ?? $now );
        if ( $due > $now ) {
            self::schedule( $due );
            return;
        }
        $dispatchProviders = self::dispatchProviders( $providers, $cdn );
        $batchLimit = $stock ? min( self::STOCK_BATCH, YSCacheProviders::targetBatchLimit( $dispatchProviders ) ) : 0;
        $batch = $stock ? array_slice( (array) ( $pending['urls'] ?? [] ), 0, $batchLimit, true ) : [];
        $attempt = max( 0, (int) ( $pending['attempt'] ?? 0 ) );
        $updated = (int) ( $pending['updated_at'] ?? $now );
        $expires = $updated + self::RETRY_WINDOW;
        if ( ( $stock && $batch === [] ) || ( $pending['final_attempt'] ?? null ) === $pending['change'] ) {
            self::finish( $name, $pending, $batch, $stock && $batch === [] ? 'skipped' : 'error', false, 0, [] );
            return;
        }

        $delay = self::RETRY_DELAYS[ min( $attempt, count( self::RETRY_DELAYS ) - 1 ) ];
        $claimed = array_replace( $pending, [
            'attempt'    => $attempt + 1,
            'updated_at' => $updated,
            'next_run'   => $now < $expires ? min( $now + $delay, $expires ) : $now + $delay,
        ] );
        // A real scheduler can wake after the retry deadline. Reserve one last dispatch
        // for this change, even then, without replaying it if its worker dies.
        if ( $now >= $expires ) {
            $claimed['final_attempt'] = $pending['change'];
        }
        if ( ! YSCacheSettingsRepo::changePurgeRecord( $name, $pending, $claimed ) ) {
            return;
        }
        // Reserve recovery before external calls. If PHP stops, the row still has a due time.
        self::ensureRecovery();
        self::schedule( $claimed['next_run'] );
        try {
            $results = $stock ? YSCache::purgeStockPages( array_keys( $batch ), $dispatchProviders ) : self::send( $providers, $cdn );
            $result = end( $results ) ?: [ 'status' => 'skipped' ];
        } catch ( \Throwable $error ) {
            $results = [];
            $result = [ 'retryable' => true ];
        }
        $status = $result['status'] ?? 'error';
        if ( $status === 'skipped' && in_array( 'ok', array_column( $results, 'status' ), true ) ) {
            $status = 'ok';
        }
        $http = (int) ( $result['http'] ?? 0 );
        $retryable = $status === 'error' && ( ! empty( $result['retryable'] ) || $http === 408 || $http === 429 || $http >= 500 );
        self::finish( $name, $claimed, $batch, $status, $retryable, $http, $results );
    }

    /** 清除整站：自動清除的每一個服務。 */
    private static function send( array $providers, array $cdn ): array {
        $targets = self::dispatchProviders( $providers, $cdn );
        return $cdn === [] && ! isset( $targets['litespeed'] ) && ! isset( $targets['nginx'] )
            ? YSCacheProviders::purge( $providers, 'enhance' ) : YSCacheProviders::purge( $targets );
    }

    private static function dispatchProviders( array $providers, array $cdn ): array {
        $origins = [ 'enhance' => $providers['enhance'] ?? [], 'cdn' => $cdn ];
        if ( ! empty( $providers['litespeed']['enabled'] ) ) {
            $origins['litespeed'] = $providers['litespeed'];
        }
        if ( ! empty( $providers['nginx']['enabled'] ) ) {
            $origins['nginx'] = $providers['nginx'];
        }
        if ( ! empty( $providers['alias_hosts'] ) ) {
            $origins['alias_hosts'] = $providers['alias_hosts'];
            $origins['cdn_topology'] = $providers['cdn'] ?? [];
        }
        return $origins;
    }

    private static function finish( string $name, array $claimed, array $batch, string $status, bool $retryable, int $http, array $results ): void {
        $stock = $name === self::STOCK_PENDING;
        $now = time();
        for ( $try = 0; $try < self::WRITE_ATTEMPTS; $try++ ) {
            $pending = YSCacheSettingsRepo::readPurgeRecord( $name );
            if ( ( $pending['target'] ?? '' ) !== $claimed['target'] ) {
                return;
            }
            $retry = $retryable && $now < ( (int) $pending['updated_at'] + self::RETRY_WINDOW );
            $next = $pending;
            if ( ! $retry ) {
                if ( $stock ) {
                    foreach ( $batch as $url => $change ) {
                        if ( ( $next['urls'][ $url ] ?? null ) === $change ) {
                            unset( $next['urls'][ $url ] );
                        }
                    }
                    $more = ! empty( $next['urls'] );
                } else {
                    $more = $next['change'] !== $claimed['change'];
                }
                $delay = $stock ? self::STOCK_COALESCE_SECONDS : self::COALESCE_SECONDS;
                $next = $more ? array_replace( $next, [ 'attempt' => 0, 'next_run' => $now + $delay ] ) : null;
                if ( $next !== null ) {
                    unset( $next['final_attempt'] );
                }
                if ( ! YSCacheSettingsRepo::changePurgeRecord( $name, $pending, $next ) ) {
                    continue;
                }
            }
            if ( $next !== null ) {
                self::schedule( (int) $next['next_run'] );
            }
            YSCacheSettingsRepo::writePurgeRecord( self::RESULT, [
                'status'       => $retry ? 'retry' : $status,
                'http'         => $http,
                'time'         => $now,
                'layers'       => $results,
                'scope'        => $stock ? 'stock' : 'all',
                'next_attempt' => (int) ( $next['next_run'] ?? 0 ),
            ] );
            return;
        }
    }

    private static function automaticCdnLayers( array $providers ): array {
        return array_values( array_filter( (array) ( $providers['cdn'] ?? [] ), static function ( $layer ): bool {
            return is_array( $layer ) && ! empty( $layer['enabled'] ) && YSCacheProviders::autoPurgePolicy( $layer ) === 'inherit';
        } ) );
    }

    /**
     * 從 0.2.0-beta.5 升級前排入的工作的身分：beta.5 以這次請求的 home_url() 算 Nginx 的身分（YSCacheNginx::legacyFingerprint()），
     * 網站位址是 http、由代理提供 https 時與目前不同。沒有不同的舊身分時回傳空字串。
     */
    private static function legacyTarget( array $providers, array $cdn, bool $stock, bool $local ): string {
        $nginx = ! empty( $providers['nginx']['enabled'] ) ? YSCacheNginx::legacyFingerprint() : '';
        return $nginx === '' ? '' : self::target( $providers, $cdn, $stock, $local, $nginx );
    }

    private static function target( array $providers, array $cdn, bool $stock, bool $local, string $nginx = '' ): string {
        $enhance = $providers['enhance'] ?? [];
        $enhance_enabled = ! empty( $enhance['enabled'] );
        $litespeed_enabled = ! empty( $providers['litespeed']['enabled'] );
        $nginx_enabled = ! empty( $providers['nginx']['enabled'] );
        if ( $cdn === [] && ! $enhance_enabled && ! $litespeed_enabled && ! $nginx_enabled && ! ( $stock && $local ) ) {
            return '';
        }
        $url = $enhance['url'] ?? '';
        $domain = $enhance['domain_id'] ?? '';
        $org = $enhance['org_id'] ?? '';
        $token = $enhance['token'] ?? '';
        if ( defined( 'YS_CACHE_ENHANCE_TOKEN' ) ) {
            $url = defined( 'YS_CACHE_ENHANCE_URL' ) ? YS_CACHE_ENHANCE_URL : '';
            $domain = defined( 'YS_CACHE_ENHANCE_DOMAIN_ID' ) ? YS_CACHE_ENHANCE_DOMAIN_ID : '';
            $org = defined( 'YS_CACHE_ENHANCE_ORG_ID' ) ? YS_CACHE_ENHANCE_ORG_ID : '';
            $token = YS_CACHE_ENHANCE_TOKEN;
        }
        $aliases = array_values( (array) ( $providers['alias_hosts'] ?? [] ) );
        if ( $cdn === [] && ! $litespeed_enabled && ! $nginx_enabled && ! ( $stock && $local ) ) {
            if ( ! $url || ! $domain || ! $token ) {
                return '';
            }
            if ( ! $stock && $aliases === [] ) {
                // Preserve the identity of pending jobs created by older versions.
                return hash( 'sha256', (string) wp_json_encode( [ $url, $domain, $org ] ) );
            }
        }

        $layerKeys = [ 'provider', 'zone_id', 'auth_email', 'hostname', 'role', 'purge_entire_zone' ];
        $identity = [
            'enhance' => $enhance_enabled ? [ $url, $domain, $org ] : [],
            'cdn'     => array_map( static fn ( array $layer ): array => array_intersect_key( $layer, array_flip( $layerKeys ) ), $cdn ),
        ];
        if ( $litespeed_enabled ) {
            $identity['litespeed'] = true;
        }
        if ( $nginx_enabled ) {
            $identity['nginx'] = $nginx !== '' ? $nginx : YSCacheNginx::fingerprint();
        }
        if ( $aliases !== [] ) {
            $identity['aliases'] = $aliases;
            $topologyKeys = array_merge( $layerKeys, [ 'scope', 'enabled', 'auto_purge' ] );
            $topology = array_values( array_filter( (array) ( $providers['cdn'] ?? [] ), 'is_array' ) );
            $identity['topology'] = array_map( static fn ( array $layer ): array => array_intersect_key( $layer, array_flip( $topologyKeys ) ), $topology );
        }
        if ( $stock ) {
            $identity['local'] = $local;
            $identity['scopes'] = array_column( $cdn, 'scope' );
        }
        return hash( 'sha256', (string) wp_json_encode( $identity ) );
    }

    private static function ensureRecovery(): void {
        if ( self::missing( [ self::RECOVERY ] ) ) {
            wp_schedule_event( time() + self::RECOVERY_SECONDS, self::RECOVERY, self::HOOK, [ self::RECOVERY ] );
        }
    }

    private static function schedule( int $due ): void {
        // Distinct due times avoid WordPress's ten-minute same-arguments duplicate window.
        $args = [ $due ];
        if ( self::missing( $args ) ) {
            wp_schedule_single_event( max( time(), $due ), self::HOOK, $args );
        }
    }

    /**
     * 這一筆還沒有排入，可以寫排程清單。要寫時才重新讀取：手上的是請求開始時或送出清除之前的，別的請求可能又排入了工作。讀不到時不寫
     * （YSCacheCatchUp::reloadSchedule()；更新外掛的那幾秒，舊版的不回傳值）。
     */
    private static function missing( array $args ): bool {
        return ! wp_next_scheduled( self::HOOK, $args ) && YSCacheCatchUp::reloadSchedule() !== false && ! wp_next_scheduled( self::HOOK, $args );
    }
}
