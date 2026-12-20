<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 「工具 → 網站健康」的兩項直接檢查（WP Rocket 的 WPCache::add_wp_cache_status_test）：頁面快取，與背景工作。
 * 篩選器只登記回呼；檢查本身只在 WordPress 跑網站健康的直接測試時才計算，一般的前台與後台請求都不會執行。
 */
final class YSCacheSiteHealth {
    public static function register(): void {
        add_filter( 'site_status_tests', [ self::class, 'addTests' ] );
    }

    public static function addTests( $tests ): array {
        $tests = is_array( $tests ) ? $tests : [];
        $tests['direct']['ys_cache_page_cache'] = [
            'label' => __( 'YS CACHE page cache', 'ys-cache' ),
            'test'  => [ self::class, 'pageCache' ],
        ];
        $tests['direct']['ys_cache_background_jobs'] = [
            'label' => __( 'YS CACHE background jobs', 'ys-cache' ),
            'test'  => [ self::class, 'backgroundJobs' ],
        ];
        return $tests;
    }

    /** 頁面快取：WP_CACHE、drop-in 是不是我們的、提前快取是否運作。 */
    public static function pageCache(): array {
        $settings = YSCache::settings();
        $problems = [];
        if ( empty( $settings['enabled'] ) ) {
            $problems[] = __( 'The page cache is turned off in the YS CACHE settings.', 'ys-cache' );
        } elseif ( YSCache::usesLocalHtml( $settings ) ) {
            if ( empty( $settings['early'] ) ) {
                $problems[] = __( 'The early cache is turned off, so cached pages are served after WordPress has loaded. Turn it on in the YS CACHE settings.', 'ys-cache' );
            } elseif ( ! defined( 'WP_CACHE' ) || ! WP_CACHE ) {
                $problems[] = __( 'WP_CACHE is not enabled in wp-config.php, so WordPress does not load the early cache.', 'ys-cache' );
            } elseif ( ! YSCacheEarly::owned() ) {
                $problems[] = __( 'wp-content/advanced-cache.php is not the YS CACHE file. Another caching plugin may have replaced it.', 'ys-cache' );
            } elseif ( ! YSCacheEarly::active( $settings ) ) {
                $problems[] = __( 'The early cache is not running: the site address may not use HTTPS, or the cache storage folder cannot be used.', 'ys-cache' );
            }
        }
        $result = self::result( 'ys_cache_page_cache', __( 'YS CACHE page cache', 'ys-cache' ), $problems === [] );
        $result['description'] = '<p>' . implode( '</p><p>', array_map( 'esc_html', $problems === []
            ? [ __( 'The page cache is running.', 'ys-cache' ) ]
            : $problems ) ) . '</p>';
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
        $lines[] = $late['last'] !== null
            ? sprintf(
                /* translators: %s: date and time. */
                __( 'When jobs fall behind, YS CACHE runs them while someone is logged in to the admin area. Last catch-up: %s.', 'ys-cache' ),
                wp_date( 'Y-m-d H:i:s', $late['last'] )
            )
            : __( 'When jobs fall behind, YS CACHE runs them while someone is logged in to the admin area. It has not been needed yet.', 'ys-cache' );
        $result['description'] = '<p>' . implode( '</p><p>', array_map( 'esc_html', $lines ) ) . '</p>';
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
