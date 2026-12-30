<?php
// 網站健康檢查（YSCacheSiteHealth）的三項直接檢查（OPcache 與物件快取那一項的內容見 tests/settings-save.php）。設定、提前快取與逾時資料都是替身。這裡確認：
// - 篩選器只登記回呼，不計算任何東西；原有的測試不被動到。
// - 頁面快取：關閉、本機快取沒開提前快取、WP_CACHE 沒開、drop-in 不是我們的、提前快取沒在運作，都標「建議改善」並說明原因；正常標 good。
//   YS CLOUD、Nginx、LiteSpeed 快取 HTML 時說明由誰快取（本機快取的開關關著也一樣）。別的頁面快取外掛在運作時說明它讓 YS CACHE 讓開。
//   CDN 快取 HTML、TranslatePress 自動偵測語言或多站台時提前快取本來就不用：不要求 WP_CACHE 或換掉 drop-in。
//   提前快取在運作、整批預載卻沒有一頁存得進去時（YSCachePreload::nothingStored()）標「建議改善」。
// - 兩項檢查都不在 WP-Cron 裡跑（skip_cron）。
// - 背景工作：逾時超過門檻標「建議改善」並列出每項工作；說明 DISABLE_WP_CRON、主機排程與最近一次補作業。
// - 輸出的說明已經跳脫。

namespace YangSheep\Cache {
    final class YSCache {
        public static function settings(): array {
            $GLOBALS['computed']++;
            return $GLOBALS['settings'];
        }

        public static function usesLocalHtml( array $settings ): bool {
            return ! empty( $settings['enabled'] ) && empty( $settings['delegated'] ) && empty( $settings['nginx'] ) && empty( $settings['litespeed'] );
        }

        public static function delegatesToCloud( array $settings ): bool {
            return ! empty( $settings['delegated'] );
        }

        public static function usesNginx( array $settings ): bool {
            return ! empty( $settings['nginx'] );
        }

        public static function usesLiteSpeed( array $settings ): bool {
            return ! empty( $settings['litespeed'] );
        }

        public static function hasEdgeHtml( array $settings ): bool {
            return ! empty( $settings['edge'] );
        }

        public static function blockingCache( ?array $settings = null ): string {
            return $settings['blocking'] ?? '';
        }

        public static function blockingNotice( string $blocking ): string {
            return '<' . $blocking . '> is active and has its own page cache.';
        }
    }

    final class YSCacheEarly {
        public static function owned(): bool {
            return $GLOBALS['owned'];
        }

        /** 與真的 wanted() 相同的條件：開了提前快取、本機快取、沒有 CDN 快取 HTML、沒有 TranslatePress 自動偵測語言。 */
        public static function wanted( array $settings ): bool {
            return ! empty( $settings['early'] ) && YSCache::usesLocalHtml( $settings ) && ! YSCache::hasEdgeHtml( $settings ) && empty( $settings['auto_language'] );
        }

        public static function active( array $settings ): bool {
            return $GLOBALS['active'];
        }
    }

    // 外掛剛更新時，OPcache 可能還在用舊版的預載類別（沒有 nothingStored()）：以 older 這個參數另外執行一次。
    if ( ( $argv[1] ?? '' ) === 'older' ) {
        final class YSCachePreload {
            public static function status(): array {
                return [];
            }
        }
    } else {
        final class YSCachePreload {
            public static function status(): array {
                $GLOBALS['computed']++;
                return [ 'coverage' => $GLOBALS['coverage'] ];
            }

            public static function nothingStored( array $status ): bool {
                return $status['coverage'] === 'nothing stored';
            }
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

namespace YangSheep\Cache\Admin {
    /** 等著接手的網站（tests/takeover.php）。hidden：只在這位管理員的請求裡藏起來的。 */
    final class YSCacheTakeover {
        public static function waiting( array $settings ): bool {
            return empty( $settings['enabled'] ) && ! empty( $settings['waiting'] );
        }

        public static function blocking( array $settings ): string {
            return $settings['blocking'] ?? $settings['hidden'] ?? '';
        }

        public static function next( string $blocking, array $settings ): string {
            return 'What happens after <' . $blocking . '>.';
        }

        /** 少了排除規則，不交給伺服器快取。 */
        public static function holds( array $settings ): bool {
            return ! empty( $settings['held'] );
        }

        public static function undecided( array $settings ): bool {
            return ! empty( $settings['held'] );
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
    function is_multisite(): bool {
        return $GLOBALS['multisite'] ?? false;
    }

    require dirname( __DIR__ ) . '/src/YSCacheSiteHealth.php';
    use YangSheep\Cache\YSCacheSiteHealth as Health;

    Health::register();
    expect_same( [ [ Health::class, 'addTests' ] ], $GLOBALS['filters']['site_status_tests'], 'The tests are added through site_status_tests' );
    $tests = Health::addTests( [ 'direct' => [ 'php_version' => [ 'label' => 'PHP', 'test' => 'php_version' ] ], 'async' => [ 'x' => 1 ] ] );
    expect_same( [ 'php_version', 'ys_cache_page_cache', 'ys_cache_background_jobs', 'ys_cache_upkeep' ], array_keys( $tests['direct'] ), 'Three direct tests are added next to the existing ones' );
    expect_same( [ 'x' => 1 ], $tests['async'], 'Async tests are untouched' );
    expect_same( 0, $GLOBALS['computed'], 'Nothing is computed when the tests are only registered' );
    $ours = array_diff_key( $tests['direct'], [ 'php_version' => 1 ] );
    expect_same( [ 'YS CACHE page cache', 'YS CACHE background jobs', 'OPcache and object cache' ], array_column( $ours, 'label' ), 'The labels' );
    expect_same( [ true, true, true ], array_column( $ours, 'skip_cron' ),
        'No test runs in the weekly WP-Cron check, where the command line or http:// cannot see the early cache or the OPcache of the website' );
    expect_same( [], array_filter( $tests['direct'], static fn ( $test ): bool => ! is_callable( $test['test'] ) && $test['test'] !== 'php_version' ), 'Our tests are callable' );
    expect_same( [ 'direct' => $ours ], Health::addTests( 'broken' ), 'A broken filter value does not break the screen' );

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
    // 誰在快取 HTML，與設定頁相同：YS CLOUD、Nginx、LiteSpeed 優先於本機快取的開關。
    foreach ( [ 'delegated' => 'YS CLOUD', 'nginx' => 'Nginx', 'litespeed' => 'LiteSpeed Cache' ] as $key => $name ) {
        $result = $check( [ 'enabled' => false, 'early' => true, $key => true ], false, false );
        expect_same( [ 'good', '<p>' . $name . ' manages the HTML cache.</p>' ], [ $result['status'], $result['description'] ], $name . ' caches HTML even with the local switch off' );
    }
    // 別的頁面快取外掛在運作：YS CACHE 不送出也不寫入頁面，也不送出讓 CDN、YS CLOUD、Nginx 或 LiteSpeed 快取的標頭，不論誰快取
    // HTML 都說明原因（與設定頁頂端的提醒相同）。
    $result = $check( [ 'enabled' => true, 'early' => true, 'blocking' => 'wp-rocket' ] );
    expect_same( [ 'recommended', '<p>&lt;wp-rocket&gt; is active and has its own page cache.</p>' ], [ $result['status'], $result['description'] ], 'Another page cache plugin is explained, escaped' );
    foreach ( [ 'edge' => [ 'enabled' => true, 'edge' => true ], 'delegated' => [ 'delegated' => true ], 'nginx' => [ 'nginx' => true ], 'litespeed' => [ 'litespeed' => true ] ] as $case => $extra ) {
        $result = $check( [ 'early' => true, 'blocking' => 'wp-rocket' ] + $extra, false, false );
        expect_same( [ 'recommended', '<p>&lt;wp-rocket&gt; is active and has its own page cache.</p>' ], [ $result['status'], $result['description'] ],
            'Another page cache plugin stops YS CACHE whoever caches HTML: ' . $case );
    }
    // 本機快取關閉、也沒有別人快取 HTML：說關閉就好（別的快取外掛這時不影響 YS CACHE）。
    $result = $check( [ 'enabled' => false, 'blocking' => 'wp-rocket' ] );
    expect_contains( 'turned off', $result['description'], 'A page cache that is off is just off' );
    // 等著接手的網站：設定頁的開關是開的，所以不能說關閉，要說是哪一個擋著、之後會怎麼樣。沒有東西擋著時仍是關閉。
    foreach ( [ 'blocking', 'hidden' ] as $where ) {
        $result = $check( [ 'enabled' => false, 'waiting' => true, $where => 'wp-rocket' ] );
        expect_same( [ 'recommended', '<p>&lt;wp-rocket&gt; is active and has its own page cache.</p><p>What happens after &lt;wp-rocket&gt;.</p>' ], [ $result['status'], $result['description'] ], 'A site that waits for another page cache to go: ' . $where );
    }
    $result = $check( [ 'enabled' => false, 'waiting' => true ] );
    expect_contains( 'turned off', $result['description'], 'Nothing is in the way' );
    // 少了 WP Rocket、FlyingPress 的排除規則、不會自己開始的：說明要做什麼。伺服器快取管理 HTML 的也一樣（這時不交給它），不能說一切正常。
    foreach ( [ 'local' => [], 'delegated' => [ 'delegated' => true ], 'nginx' => [ 'nginx' => true ], 'litespeed' => [ 'litespeed' => true ] ] as $case => $extra ) {
        $held = [ 'enabled' => false, 'waiting' => true, 'held' => true ] + $extra;
        $result = $check( $held );
        expect_same( [ 'recommended', '<p>What happens after &lt;&gt;.</p>' ], [ $result['status'], $result['description'] ], 'The administrator has to decide about the exclusions: ' . $case );
        $result = $check( $held + [ 'blocking' => 'wp-rocket' ] );
        expect_same( [ 'recommended', '<p>&lt;wp-rocket&gt; is active and has its own page cache.</p><p>What happens after &lt;wp-rocket&gt;.</p>' ], [ $result['status'], $result['description'] ], 'while another page cache is active: ' . $case );
    }
    expect_same( 'good', $check( [ 'enabled' => false, 'waiting' => true, 'nginx' => true ] )['status'], 'A waiting site without a failed import keeps its server cache' );
    // 提前快取本來就不用（CDN 快取 HTML、TranslatePress 自動偵測語言、多站台）：不要求 WP_CACHE（這時還沒定義）或換掉 drop-in，
    // 提前快取的開關關著也不要求打開（打開了也不會運作）。
    foreach ( [ 'edge' => [ 'edge' => true ], 'auto_language' => [ 'auto_language' => true ], 'multisite' => [] ] as $case => $extra ) {
        $GLOBALS['multisite'] = $case === 'multisite';
        foreach ( [ true, false ] as $early ) {
            $result = $check( [ 'enabled' => true, 'early' => $early ] + $extra, false, false );
            expect_same( [ 'good', '<p>The page cache is running.</p>' ], [ $result['status'], $result['description'] ], 'No early cache needed: ' . $case . ( $early ? '' : ', switch off' ) );
        }
    }
    $GLOBALS['multisite'] = false;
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
    if ( ( $argv[1] ?? '' ) === 'older' ) {
        echo $check( [ 'enabled' => true, 'early' => true, 'preload' => true ] )['status'];
        exit;
    }
    expect_same( 'good', shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' older' ), 'An older preload class right after an update is no fatal error' );
    // 提前快取在運作，但預載打開的公開頁面一頁也存不進去：整個網站等於沒有快取，不能說一切正常。
    $GLOBALS['coverage'] = 'nothing stored';
    $result = $check( [ 'enabled' => true, 'early' => true, 'preload' => true ] );
    expect_same( [ 'recommended', 'orange' ], [ $result['status'], $result['badge']['color'] ], 'A site where no page can be stored is worth a look' );
    expect_contains( 'none of them could be stored', $result['description'], 'The reason is explained' );
    // 關掉預載時沒有新的結果可看；別的原因讓提前快取沒有運作時只說那一個。
    expect_same( 'good', $check( [ 'enabled' => true, 'early' => true, 'preload' => false ] )['status'], 'Preload is off, so its old result says nothing' );
    expect_same( false, str_contains( $check( [ 'enabled' => true, 'early' => true, 'preload' => true ], true, false )['description'], 'none of them' ), 'Only the first reason is shown' );
    $GLOBALS['coverage'] = null;
    expect_same( 'good', $check( [ 'enabled' => true, 'early' => true, 'preload' => true ] )['status'], 'Pages are stored' );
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
    // 補作業被關掉（YS_CACHE_CATCHUP 或篩選器）：不說會自己補跑。
    $GLOBALS['lateness']['catchup'] = false;
    expect_same( false, str_contains( Health::backgroundJobs()['description'], 'When jobs fall behind' ), 'No catch-up sentence when the catch-up is off' );
    $GLOBALS['lateness']['catchup'] = true;
    expect_contains( 'When jobs fall behind', Health::backgroundJobs()['description'], 'The catch-up sentence when it is on' );

    echo "Site Health tests passed.\n";
}
