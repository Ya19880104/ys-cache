<?php
// 網站健康檢查（YSCacheSiteHealth）的兩項直接檢查。設定、提前快取與逾時資料都是替身。這裡確認：
// - 篩選器只登記回呼，不計算任何東西；原有的測試不被動到。
// - 頁面快取：關閉、本機快取沒開提前快取、WP_CACHE 沒開、drop-in 不是我們的、提前快取沒在運作，都標「建議改善」並說明原因；正常標 good。
//   由外部提供者快取 HTML 時沒有本機的東西可檢查。
// - 背景工作：逾時超過門檻標「建議改善」並列出每項工作；說明 DISABLE_WP_CRON、主機排程與最近一次補作業。
// - 輸出的說明已經跳脫。

namespace YangSheep\Cache {
    final class YSCache {
        public static function settings(): array {
            $GLOBALS['computed']++;
            return $GLOBALS['settings'];
        }

        public static function usesLocalHtml( array $settings ): bool {
            return ! empty( $settings['enabled'] ) && empty( $settings['delegated'] );
        }
    }

    final class YSCacheEarly {
        public static function owned(): bool {
            return $GLOBALS['owned'];
        }

        public static function active( array $settings ): bool {
            return $GLOBALS['active'];
        }
    }

    final class YSCacheCatchUp {
        public static function lateness( ?int $now = null ): array {
            $GLOBALS['computed']++;
            return $GLOBALS['lateness'];
        }

        public static function label( string $hook ): string {
            return 'Job <' . $hook . '>';
        }
    }
}

namespace {
    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    define( 'ABSPATH', sys_get_temp_dir() . '/' );

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
        }
    }
    function expect_contains( string $needle, string $haystack, string $message ): void {
        if ( strpos( $haystack, $needle ) === false ) {
            throw new RuntimeException( $message . ': ' . $haystack );
        }
    }

    $GLOBALS['filters'] = [];
    $GLOBALS['computed'] = 0;
    function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): void {
        $GLOBALS['filters'][ $hook ][] = $callback;
    }
    function __( string $text, string $domain = '' ): string {
        return $text;
    }
    function esc_html( string $text ): string {
        return htmlspecialchars( $text, ENT_QUOTES );
    }
    function human_time_diff( int $from, int $to = 0 ): string {
        return ( $to - $from ) . ' seconds';
    }
    function wp_date( string $format, int $time ): string {
        return gmdate( $format, $time );
    }

    require dirname( __DIR__ ) . '/src/YSCacheSiteHealth.php';
    use YangSheep\Cache\YSCacheSiteHealth as Health;

    Health::register();
    expect_same( [ [ Health::class, 'addTests' ] ], $GLOBALS['filters']['site_status_tests'], 'The tests are added through site_status_tests' );
    $tests = Health::addTests( [ 'direct' => [ 'php_version' => [ 'label' => 'PHP', 'test' => 'php_version' ] ], 'async' => [ 'x' => 1 ] ] );
    expect_same( [ 'php_version', 'ys_cache_page_cache', 'ys_cache_background_jobs' ], array_keys( $tests['direct'] ), 'Two direct tests are added next to the existing ones' );
    expect_same( [ 'x' => 1 ], $tests['async'], 'Async tests are untouched' );
    expect_same( 0, $GLOBALS['computed'], 'Nothing is computed when the tests are only registered' );
    expect_same( [ 'YS CACHE page cache', 'YS CACHE background jobs' ], [ $tests['direct']['ys_cache_page_cache']['label'], $tests['direct']['ys_cache_background_jobs']['label'] ], 'The labels' );
    expect_same( [], array_filter( $tests['direct'], static fn ( $test ): bool => ! is_callable( $test['test'] ) && $test['test'] !== 'php_version' ), 'Our tests are callable' );
    expect_same( [ 'direct' => [ 'ys_cache_page_cache' => $tests['direct']['ys_cache_page_cache'], 'ys_cache_background_jobs' => $tests['direct']['ys_cache_background_jobs'] ] ], array_diff_key( Health::addTests( 'broken' ), [ 'x' => 1 ] ), 'A broken filter value does not break the screen' );

    // 頁面快取。
    $check = static function ( array $settings, bool $owned = true, bool $active = true ): array {
        $GLOBALS['settings'] = $settings;
        $GLOBALS['owned'] = $owned;
        $GLOBALS['active'] = $active;
        return Health::pageCache();
    };
    $result = $check( [ 'enabled' => false ] );
    expect_same( [ 'recommended', 'ys_cache_page_cache', 'orange' ], [ $result['status'], $result['test'], $result['badge']['color'] ], 'A page cache that is off is worth a look' );
    expect_contains( 'turned off', $result['description'], 'The reason is explained' );
    expect_same( 'good', $check( [ 'enabled' => true, 'delegated' => true, 'early' => true ] )['status'], 'HTML cached elsewhere has nothing local to check' );
    $result = $check( [ 'enabled' => true, 'early' => false ] );
    expect_same( 'recommended', $result['status'], 'Early cache off' );
    expect_contains( 'early cache is turned off', $result['description'], 'Early cache off reason' );
    $result = $check( [ 'enabled' => true, 'early' => true ] );
    expect_same( 'recommended', $result['status'], 'WP_CACHE is not defined' );
    expect_contains( 'WP_CACHE', $result['description'], 'WP_CACHE reason' );
    define( 'WP_CACHE', true );
    $result = $check( [ 'enabled' => true, 'early' => true ], false, false );
    expect_same( 'recommended', $result['status'], 'The drop-in belongs to someone else' );
    expect_contains( 'advanced-cache.php', $result['description'], 'Drop-in reason' );
    $result = $check( [ 'enabled' => true, 'early' => true ], true, false );
    expect_same( 'recommended', $result['status'], 'Not running' );
    expect_contains( 'not running', $result['description'], 'Not running reason' );
    $result = $check( [ 'enabled' => true, 'early' => true ] );
    expect_same( [ 'good', 'blue', '<p>The page cache is running.</p>' ], [ $result['status'], $result['badge']['color'], $result['description'] ], 'Everything is fine' );
    foreach ( [ 'label', 'status', 'badge', 'description', 'actions', 'test' ] as $field ) {
        expect_same( true, array_key_exists( $field, $result ), 'The result has the field ' . $field );
    }

    // 背景工作。
    $late = [ 'hooks' => [], 'worst' => 0, 'threshold' => 600, 'late' => false, 'cron_disabled' => false, 'last' => null ];
    $GLOBALS['lateness'] = $late;
    $result = Health::backgroundJobs();
    expect_same( [ 'good', 'ys_cache_background_jobs' ], [ $result['status'], $result['test'] ], 'On time' );
    expect_contains( 'run on time', $result['description'], 'On time message' );
    expect_contains( 'has not been needed yet', $result['description'], 'No catch-up yet' );
    $GLOBALS['lateness'] = [ 'last' => 1_800_000_000, 'cron_disabled' => true ] + $late;
    $result = Health::backgroundJobs();
    expect_same( 'good', $result['status'], 'On time with host cron' );
    expect_contains( 'DISABLE_WP_CRON', $result['description'], 'Host cron is explained' );
    expect_contains( 'Last catch-up: 2027-01-15 08:00:00', $result['description'], 'The last catch-up time' );
    $GLOBALS['lateness'] = [ 'hooks' => [ 'ys_cache_preload' => 4000, 'ys_cache_tagged_pages' => 700 ], 'worst' => 4000, 'late' => true ] + $late;
    $result = Health::backgroundJobs();
    expect_same( [ 'recommended', 'orange' ], [ $result['status'], $result['badge']['color'] ], 'Late jobs are worth a look' );
    expect_contains( 'Job &lt;ys_cache_preload&gt; (4000 seconds), Job &lt;ys_cache_tagged_pages&gt; (700 seconds)', $result['description'], 'Every late job is listed, escaped' );
    expect_contains( 'Add a server cron job', $result['description'], 'The advice for a site with WP-Cron' );
    $GLOBALS['lateness']['cron_disabled'] = true;
    expect_contains( 'a server cron job must request wp-cron.php', Health::backgroundJobs()['description'], 'The advice for a site with DISABLE_WP_CRON' );

    echo "Site Health tests passed.\n";
}
