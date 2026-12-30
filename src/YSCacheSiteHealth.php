<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 「工具 → 網站健康」的三項直接檢查（WP Rocket 的 WPCache::add_wp_cache_status_test）：頁面快取、背景工作，與 OPcache 和物件快取。
 * 篩選器只登記回呼；檢查本身只在 WordPress 跑網站健康的直接測試時才計算，一般的前台與後台請求都不會執行。
 */
final class YSCacheSiteHealth {
    public static function register(): void {
        add_filter( 'site_status_tests', [ self::class, 'addTests' ] );
    }

    public static function addTests( $tests ): array {
        $tests = is_array( $tests ) ? $tests : [];
        // skip_cron：WordPress 每週在 WP-Cron 裡重跑網站健康的檢查，記下的結果顯示在控制台。WP-Cron 可能由命令列（另一個使用者、
        // 看不到網站的儲存區）或以 http:// 呼叫 wp-cron.php 的主機排程執行，那裡看不到提前快取在運作，會誤報「建議改善」。
        $tests['direct']['ys_cache_page_cache'] = [
            'label'     => __( 'YS CACHE page cache', 'ys-cache' ),
            'test'      => [ self::class, 'pageCache' ],
            'skip_cron' => true,
        ];
        $tests['direct']['ys_cache_background_jobs'] = [
            'label'     => __( 'YS CACHE background jobs', 'ys-cache' ),
            'test'      => [ self::class, 'backgroundJobs' ],
            'skip_cron' => true,
        ];
        $tests['direct']['ys_cache_upkeep'] = [
            'label'     => __( 'OPcache and object cache', 'ys-cache' ),
            'test'      => [ self::class, 'upkeep' ],
            'skip_cron' => true,
        ];
        return $tests;
    }

    /**
     * 頁面快取：誰在快取 HTML（與設定頁的說明相同：YS CLOUD、Nginx、LiteSpeed 優先於本機快取的開關）；有沒有別的頁面快取讓
     * YS CACHE 讓開（與設定頁頂端的提醒相同：YSCache::serveOrCapture() 這時不論誰快取 HTML 都不寫入、也不送出讓 CDN 或伺服器
     * 快取的標頭）；提前快取該運作時，WP_CACHE、drop-in 是不是我們的、提前快取是否運作。CDN 快取 HTML、TranslatePress 自動偵測
     * 語言或多站台時，提前快取的開關不論開關都不會運作（YSCacheEarly::wanted()），本機快取照常運作，不要求打開它、開 WP_CACHE
     * 或換掉 drop-in。提前快取在運作，但預載打開的公開頁面一頁也存不進去時（YSCachePreload::nothingStored()），也不能說一切正常。
     */
    public static function pageCache(): array {
        $settings = YSCache::settings();
        $problems = [];
        $running = __( 'The page cache is running.', 'ys-cache' );
        $owner = '';
        if ( YSCache::delegatesToCloud( $settings ) ) {
            $owner = __( 'YS CLOUD manages the HTML cache.', 'ys-cache' );
        } elseif ( YSCache::usesNginx( $settings ) ) {
            $owner = __( 'Nginx manages the HTML cache.', 'ys-cache' );
        } elseif ( YSCache::usesLiteSpeed( $settings ) ) {
            $owner = __( 'LiteSpeed Cache manages the HTML cache.', 'ys-cache' );
        }
        $blocking = $owner !== '' || ! empty( $settings['enabled'] ) ? YSCache::blockingCache( $settings ) : '';
        if ( empty( $settings['enabled'] ) && ( $owner === '' || Admin\YSCacheTakeover::holds( $settings ) ) ) {
            // 還在等別的頁面快取離開（設定頁的開關是開的）：說明是哪一個、之後會怎麼樣。少了排除規則、還沒決定的網站，頁面也不交給
            // 伺服器快取，說明要做什麼。
            $other = Admin\YSCacheTakeover::waiting( $settings ) ? Admin\YSCacheTakeover::blocking( $settings ) : '';
            if ( $other !== '' ) {
                $problems = [ YSCache::blockingNotice( $other ), Admin\YSCacheTakeover::next( $other, $settings ) ];
            } else {
                $problems = [ Admin\YSCacheTakeover::undecided( $settings ) ? Admin\YSCacheTakeover::next( '', $settings ) : __( 'The page cache is turned off in the YS CACHE settings.', 'ys-cache' ) ];
            }
        } elseif ( $blocking !== '' ) {
            $problems[] = YSCache::blockingNotice( $blocking );
        } elseif ( $owner !== '' ) {
            $running = $owner;
        } elseif ( ! YSCacheEarly::wanted( array_merge( $settings, [ 'early' => true ] ) ) || ( function_exists( 'is_multisite' ) && is_multisite() ) ) {
            // 提前快取在這個網站本來就不用（見上），開關開著或關著都一樣，本機快取照常運作。
            $running = __( 'The page cache is running.', 'ys-cache' );
        } else {
            if ( empty( $settings['early'] ) ) {
                $problems[] = __( 'The early cache is turned off, so cached pages are served after WordPress has loaded. Turn it on in the YS CACHE settings.', 'ys-cache' );
            } elseif ( ! defined( 'WP_CACHE' ) || ! WP_CACHE ) {
                $problems[] = __( 'WP_CACHE is not enabled in wp-config.php, so WordPress does not load the early cache.', 'ys-cache' );
            } elseif ( ! YSCacheEarly::owned() ) {
                $problems[] = __( 'wp-content/advanced-cache.php is not the YS CACHE file. Another caching plugin may have replaced it.', 'ys-cache' );
            } elseif ( ! YSCacheEarly::active( $settings ) ) {
                $problems[] = __( 'The early cache is not running: the site address may not use HTTPS, or the cache storage folder cannot be used.', 'ys-cache' );
            } elseif ( ! empty( $settings['preload'] ) && is_callable( [ YSCachePreload::class, 'nothingStored' ] ) && YSCachePreload::nothingStored( YSCachePreload::status() ) ) {
                $problems[] = __( 'Preload opened the public pages, but none of them could be stored, so every visitor waits for WordPress. The YS CACHE settings page shows what happened to each page.', 'ys-cache' );
            }
        }
        $result = self::result( 'ys_cache_page_cache', __( 'YS CACHE page cache', 'ys-cache' ), $problems === [] );
        $result['description'] = '<p>' . implode( '</p><p>', array_map( 'esc_html', $problems === [] ? [ $running ] : $problems ) ) . '</p>';
        return $result;
    }

    /** 背景工作：逾時超過門檻標「建議改善」，並說明 DISABLE_WP_CRON、主機排程與最近一次補作業。 */
    public static function backgroundJobs(): array {
        $late = YSCacheCatchUp::lateness();
        $result = self::result( 'ys_cache_background_jobs', __( 'YS CACHE background jobs', 'ys-cache' ), ! $late['late'] );
        $lines = [];
        if ( $late['late'] ) {
            $parts = [];
            foreach ( $late['hooks'] as $hook => $seconds ) {
                $parts[] = YSCacheCatchUp::label( $hook ) . ' (' . human_time_diff( 0, $seconds ) . ')';
            }
            $lines[] = sprintf(
                /* translators: %s: list of background jobs with how long each has been waiting. */
                __( 'Background jobs are waiting for WP-Cron: %s.', 'ys-cache' ),
                implode( ', ', $parts )
            );
            $lines[] = $late['cron_disabled']
                ? __( 'WP-Cron is disabled on this site (DISABLE_WP_CRON), so a server cron job must request wp-cron.php, for example every minute.', 'ys-cache' )
                : __( 'WP-Cron only runs when a visit reaches WordPress, and cached pages never do. Add a server cron job that requests wp-cron.php every minute.', 'ys-cache' );
        } else {
            $lines[] = __( 'Background jobs run on time.', 'ys-cache' );
            if ( $late['cron_disabled'] ) {
                $lines[] = __( 'WP-Cron is disabled on this site (DISABLE_WP_CRON), so the server cron job requesting wp-cron.php keeps them running.', 'ys-cache' );
            }
        }
        // 補作業被常數 YS_CACHE_CATCHUP 或篩選器關掉時不說會自己補跑。
        if ( $late['catchup'] ?? true ) {
            $lines[] = $late['last'] !== null
                ? sprintf(
                    /* translators: %s: date and time. */
                    __( 'When jobs fall behind, YS CACHE runs them itself: jobs left by a change whenever a request reaches WordPress, and every job while someone is logged in to the admin area. Last catch-up: %s.', 'ys-cache' ),
                    wp_date( 'Y-m-d H:i:s', $late['last'] )
                )
                : __( 'When jobs fall behind, YS CACHE runs them itself: jobs left by a change whenever a request reaches WordPress, and every job while someone is logged in to the admin area. It has not been needed yet.', 'ys-cache' );
        }
        $result['description'] = '<p>' . implode( '</p><p>', array_map( 'esc_html', $lines ) ) . '</p>';
        return $result;
    }

    /** OPcache 與物件快取：有要請主機處理的事（YSCacheUpkeep::advice()）時標「建議改善」。 */
    public static function upkeep(): array {
        $advice = YSCacheUpkeep::advice();
        $result = self::result( 'ys_cache_upkeep', __( 'OPcache and object cache', 'ys-cache' ), $advice === [] );
        $result['description'] = '<p>' . implode( '</p><p>', array_map( 'esc_html', $advice ?: [ __( 'Neither cache needs attention.', 'ys-cache' ) ] ) ) . '</p>';
        return $result;
    }

    private static function result( string $test, string $label, bool $good ): array {
        return [
            'label'       => $label,
            'status'      => $good ? 'good' : 'recommended',
            'badge'       => [ 'label' => __( 'Performance', 'ys-cache' ), 'color' => $good ? 'blue' : 'orange' ],
            'description' => '',
            'actions'     => '',
            'test'        => $test,
        ];
    }
}
