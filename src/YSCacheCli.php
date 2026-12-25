<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the YS CACHE page cache.
 *
 * ## EXAMPLES
 *
 *     # Show the cache, preload and background job status.
 *     $ wp ys-cache status
 *
 *     # Clear one page, or the whole cache.
 *     $ wp ys-cache purge https://example.com/shop/
 *     $ wp ys-cache purge --all
 *
 *     # Run one preload round, or queue every public page.
 *     $ wp ys-cache preload
 *     $ wp ys-cache preload --all
 */
final class YSCacheCli {
    // 上面與各方法的說明是 wp help 顯示的文字，所以用英文。儲存區的判斷全部沿用 YSCacheStorage：以網頁使用者以外的身分、或看到另一個暫存目錄時，
    // YSCacheEarly::directory() 回傳空字串（不建立資料夾、不寫出 root 擁有的檔案），這裡照實說出來，不繞過去。

    /**
     * Shows the page cache, preload and background job status.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     * ---
     *
     * @param string[]             $args       Positional arguments.
     * @param array<string,string> $assoc_args Named arguments.
     */
    public function status( $args = [], $assoc_args = [] ): void {
        self::requireSettings();
        $report = self::report();
        if ( ( $assoc_args['format'] ?? 'table' ) === 'json' ) {
            // 以名稱為鍵的清單（逾時的工作、預載的備註、沒有 OPcache 或物件快取的網站）空的時候也輸出成物件 {}：
            // jq '.jobs.overdue_seconds.ys_cache_preload' 才不會因為 [] 失敗。
            $report['jobs']['overdue_seconds'] = (object) $report['jobs']['overdue_seconds'];
            $report['upkeep']['opcache'] = (object) $report['upkeep']['opcache'];
            $report['upkeep']['object'] = (object) $report['upkeep']['object'];
            if ( isset( $report['preload']['notes'] ) && is_array( $report['preload']['notes'] ) ) {
                $report['preload']['notes'] = (object) $report['preload']['notes'];
            }
            \WP_CLI::line( (string) wp_json_encode( $report ) );
            return;
        }
        foreach ( self::lines( $report ) as $key => $value ) {
            \WP_CLI::line( $key . ': ' . $value );
        }
        if ( ( $report['storage']['available'] ?? true ) === false ) {
            \WP_CLI::warning( __( 'This command line cannot use the cache storage of the website (another user, or another temporary folder). Run the command as the user of the website, or see the YS CACHE settings.', 'ys-cache' ) );
        }
    }

    /**
     * Clears the cache of one or more pages, or of the whole site.
     *
     * ## OPTIONS
     *
     * [<url>...]
     * : Public page URLs of this site, without a query string.
     *
     * [--all]
     * : Clear the whole cache.
     *
     * @param string[]             $args       Positional arguments.
     * @param array<string,string> $assoc_args Named arguments.
     */
    public function purge( $args = [], $assoc_args = [] ): void {
        $urls = array_values( array_filter( array_map( 'strval', (array) $args ), static fn ( string $url ): bool => $url !== '' ) );
        $all = ! empty( $assoc_args['all'] );
        if ( $urls === [] && ! $all ) {
            \WP_CLI::error( __( 'Give at least one page URL, or use --all to clear the whole cache.', 'ys-cache' ) );
            return;
        }
        $failed = false;
        if ( $all ) {
            $failed = self::print( YSCache::purge( 'all' ), __( 'Whole site', 'ys-cache' ) ) || $failed;
        }
        foreach ( $urls as $url ) {
            $failed = self::print( YSCache::purgePage( $url ), $url ) || $failed;
        }
        if ( $failed ) {
            \WP_CLI::error( __( 'Some layers could not be cleared.', 'ys-cache' ) );
            return;
        }
        \WP_CLI::success( __( 'Cache cleared.', 'ys-cache' ) );
    }

    /**
     * Runs one preload round, queues a full preload, or shows the preload status.
     *
     * ## OPTIONS
     *
     * [--all]
     * : Queue every public page for preloading instead of running a round now.
     *
     * [--status]
     * : Show the preload status only.
     *
     * @param string[]             $args       Positional arguments.
     * @param array<string,string> $assoc_args Named arguments.
     */
    public function preload( $args = [], $assoc_args = [] ): void {
        if ( ! empty( $assoc_args['status'] ) ) {
            foreach ( self::lines( [ 'preload' => self::preloadStatus() ] ) as $key => $value ) {
                \WP_CLI::line( $key . ': ' . $value );
            }
            return;
        }
        $settings = self::requireSettings();
        if ( empty( $settings['preload'] ) ) {
            \WP_CLI::error( __( 'Preload is turned off in the YS CACHE settings.', 'ys-cache' ) );
            return;
        }
        if ( empty( $settings['early'] ) ) {
            \WP_CLI::error( __( 'Preload needs the early cache. Turn it on in the YS CACHE settings.', 'ys-cache' ) );
            return;
        }
        // 提前快取開著卻本來就不用（CDN 快取 HTML、TranslatePress 自動偵測語言、HTML 由伺服器快取、多站台）：不要叫使用者再開一次。
        if ( ! YSCacheEarly::wanted( $settings ) || ( function_exists( 'is_multisite' ) && is_multisite() ) ) {
            \WP_CLI::error( __( 'The early cache is not running. It requires HTTPS, WP_CACHE enabled in wp-config.php, a single-site installation, and an advanced-cache.php file that YS CACHE can manage. It also stays off while a CDN layer caches HTML or TranslatePress automatic language detection is active.', 'ys-cache' ) );
            return;
        }
        $directory = YSCacheEarly::directory();
        if ( $directory === '' ) {
            \WP_CLI::error( __( 'This command line cannot use the cache storage of the website (another user, or another temporary folder). Run the command as the user of the website.', 'ys-cache' ) );
            return;
        }
        // 提前快取沒在運作時預載什麼都不做（YSCachePreload::run() 直接結束、persist() 寫不進去）：說明原因，不回報成功。
        $problem = self::earlyProblem( $settings );
        if ( $problem !== '' ) {
            \WP_CLI::error( $problem );
            return;
        }
        if ( ! empty( $assoc_args['all'] ) ) {
            YSCachePreload::enqueueAll();
            // 命令列沒有網頁請求的 shutdown：現在就把佇列寫進儲存區。
            YSCachePreload::persist();
            if ( empty( YSCachePreload::readState( $directory )['full'] ) ) {
                \WP_CLI::error( __( 'The preload queue could not be saved. Check that the cache storage folder can be written.', 'ys-cache' ) );
                return;
            }
            \WP_CLI::success( __( 'Every public page is queued for preloading. The next preload round starts the full preload.', 'ys-cache' ) );
            return;
        }
        if ( ! YSCachePreload::run() ) {
            // 依現在的設定判斷，不看佇列檔記下的暫停：關掉 PixelYourSite 的伺服器事件之後，舊的暫停紀錄要等下一輪跑完才清掉，
            // 那之前另一輪正在跑時不該說成暫停。
            \WP_CLI::error( YSCachePreload::trackingRendersServerEvents()
                ? __( 'Preload is paused: PixelYourSite sends server events while rendering, so preloading would record fake visits. Pages are still cached when visitors open them.', 'ys-cache' )
                : __( 'Another preload round is running. Try again in a minute.', 'ys-cache' ) );
            return;
        }
        \WP_CLI::success( __( 'One preload round finished.', 'ys-cache' ) );
    }

    /** 存著的設定；讀不到時以錯誤結束，不照預設值說「沒有啟用」。 */
    private static function requireSettings(): array {
        $settings = YSCache::knownSettings();
        if ( $settings === null ) {
            \WP_CLI::error( __( 'The YS CACHE settings could not be read from the database. Try again in a moment.', 'ys-cache' ) );
        }
        return (array) $settings;
    }

    /** 提前快取沒有運作的原因（與網站健康狀態相同的說明）；運作中時回傳空字串。 */
    private static function earlyProblem( array $settings ): string {
        if ( YSCacheEarly::active( $settings ) ) {
            return '';
        }
        if ( ! defined( 'WP_CACHE' ) || ! WP_CACHE ) {
            return __( 'WP_CACHE is not enabled in wp-config.php, so WordPress does not load the early cache.', 'ys-cache' );
        }
        if ( ! YSCacheEarly::owned() ) {
            return __( 'wp-content/advanced-cache.php is not the YS CACHE file. Another caching plugin may have replaced it.', 'ys-cache' );
        }
        return __( 'The early cache is not running: the site address may not use HTTPS, or the cache storage folder cannot be used.', 'ys-cache' );
    }

    /** status 與 --format=json 共用的內容。預載的欄位照 YSCachePreload::status() 原樣帶出，不在這裡挑選。 */
    public static function report(): array {
        $settings = YSCache::settings();
        $directory = YSCacheEarly::directory();
        $report = [
            'version'    => defined( 'YS_CACHE_VERSION' ) ? YS_CACHE_VERSION : '',
            'enabled'    => ! empty( $settings['enabled'] ),
            'wp_cache'   => defined( 'WP_CACHE' ) && WP_CACHE,
            'dropin'     => YSCacheEarly::owned(),
            'early'      => YSCacheEarly::wanted( $settings ),
            'storage'    => [ 'available' => $directory !== '' ],
        ];
        if ( $directory !== '' ) {
            $report['storage'] += YSCacheEarlyStore::stats( $directory );
        }
        $report['preload'] = self::preloadStatus();
        $late = YSCacheCatchUp::lateness();
        $report['jobs'] = [
            'overdue_seconds' => $late['hooks'],
            'threshold'       => $late['threshold'],
            'cron_disabled'   => $late['cron_disabled'],
            'last_catch_up'   => $late['last'],
        ];
        $report['upkeep'] = YSCacheUpkeep::status();
        $report['whole_site_purges'] = array_map( [ YSCacheClears::class, 'describe' ], YSCacheClears::recent() );
        return $report;
    }

    /** 預載概況；儲存區用不了時回報不可用，不去讀。 */
    private static function preloadStatus(): array {
        if ( YSCacheEarly::directory() === '' ) {
            return [ 'available' => false ];
        }
        return YSCachePreload::status();
    }

    /**
     * 把巢狀的內容攤平成「鍵: 值」，鍵以點接起來；清單與空陣列、布林與空值都以固定寫法呈現。
     *
     * @return array<string,string>
     */
    public static function lines( array $data, string $prefix = '' ): array {
        $lines = [];
        foreach ( $data as $key => $value ) {
            $name = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if ( is_array( $value ) && $value !== [] ) {
                $lines += self::lines( $value, $name );
            } elseif ( is_array( $value ) ) {
                $lines[ $name ] = '-';
            } elseif ( is_bool( $value ) ) {
                $lines[ $name ] = $value ? 'yes' : 'no';
            } elseif ( $value === null || $value === '' ) {
                $lines[ $name ] = '-';
            } else {
                $lines[ $name ] = (string) $value;
            }
        }
        return $lines;
    }

    /** 印出各層清除的結果；回傳有沒有失敗的層。 */
    private static function print( array $results, string $target ): bool {
        $failed = false;
        foreach ( $results as $result ) {
            $status = is_array( $result ) ? (string) ( $result['status'] ?? '' ) : '';
            $failed = $failed || $status === 'error';
            \WP_CLI::line( sprintf( '%s | %s | %s | %s', $target, (string) ( $result['layer'] ?? '' ), $status, (string) ( $result['message'] ?? '' ) ) );
        }
        return $failed;
    }
}
