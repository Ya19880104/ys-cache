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
        $report = self::report();
        if ( ( $assoc_args['format'] ?? 'table' ) === 'json' ) {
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
        $settings = YSCache::settings();
        if ( empty( $settings['preload'] ) ) {
            \WP_CLI::error( __( 'Preload is turned off in the YS CACHE settings.', 'ys-cache' ) );
            return;
        }
        if ( ! YSCacheEarly::wanted( $settings ) ) {
            \WP_CLI::error( __( 'Preload needs the early cache. Turn it on in the YS CACHE settings.', 'ys-cache' ) );
            return;
        }
        if ( YSCacheEarly::directory() === '' ) {
            \WP_CLI::error( __( 'This command line cannot use the cache storage of the website (another user, or another temporary folder). Run the command as the user of the website.', 'ys-cache' ) );
            return;
        }
        if ( ! empty( $assoc_args['all'] ) ) {
            YSCachePreload::enqueueAll();
            // 命令列沒有網頁請求的 shutdown：現在就把佇列寫進儲存區。
            YSCachePreload::persist();
            \WP_CLI::success( __( 'Every public page is queued for preloading. The next preload round starts the full preload.', 'ys-cache' ) );
            return;
        }
        YSCachePreload::run();
        \WP_CLI::success( __( 'One preload round finished.', 'ys-cache' ) );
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
