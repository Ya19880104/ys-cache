<?php
// 清除全站的紀錄（YSCacheClears）：設定頁與 wp ys-cache status 列出最近幾次是什麼時候、被什麼觸發的。這裡確認：
// - 原因：清除的程式說明的，沒有說明時是正在執行的 WordPress 掛鉤；shutdown 與我們自己的動作不算，外層的掛鉤（AJAX 動作、排程的工作）附在後面。
// - 誰觸發的：排程、命令列、登入的使用者、沒有登入的請求；WordPress 還沒有決定使用者時不去問，免得提早觸發其他外掛。
// - 一個請求從幾個地方清除只算一次；一小時內同樣的原因算在同一筆、次數加一，不會擠掉之前的紀錄；留 10 筆，新的在前面。
// - 資料壞掉時當成沒有；寫不進去也不影響清除；停用外掛時刪掉，同一個請求之後的清除不會又寫回去。
// - YSCacheInvalidation 說得出是哪個掛鉤、哪個選項或哪一篇，以及「一次太多頁」與「印在大多數頁面上」。

namespace YangSheep\Cache {
    function time(): int {
        return $GLOBALS['now'];
    }

    /** 測試替身：是不是命令列。 */
    final class YSCacheStorage {
        public static function commandLine(): bool {
            return in_array( $GLOBALS['source'], [ 'cli', 'cron on the command line' ], true );
        }
    }
}

namespace {
    use YangSheep\Cache\YSCacheClears;
    use YangSheep\Cache\YSCacheInvalidation;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    define( 'ABSPATH', __DIR__ );
    set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
        throw new ErrorException( $message, 0, $severity, $file, $line );
    } );
    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            fwrite( STDERR, $message . ': ' . var_export( $actual, true ) . PHP_EOL );
            exit( 1 );
        }
    }

    final class WP_Post {
        public int $post_parent = 0;
        public string $post_status = 'publish';
        public string $post_password = '';

        public function __construct( public int $ID, public string $post_type ) {}
    }

    function get_current_blog_id(): int {
        return $GLOBALS['blog'] ?? 1;
    }
    function get_option( string $name, $default = false ) {
        return $GLOBALS['options'][ $name ] ?? $default;
    }
    function update_option( string $name, $value, $autoload = null ): bool {
        if ( $GLOBALS['broken'] ) {
            throw new RuntimeException( 'fixture: the database is gone' );
        }
        $GLOBALS['options'][ $name ] = $value;
        $GLOBALS['autoload'][ $name ] = $autoload;
        ++$GLOBALS['writes'];
        return true;
    }
    function delete_option( string $name ): bool {
        unset( $GLOBALS['options'][ $name ] );
        return true;
    }
    function wp_doing_cron(): bool {
        return in_array( $GLOBALS['source'], [ 'cron', 'cron on the command line' ], true );
    }
    function did_action( string $hook ): int {
        return $hook === 'init' && $GLOBALS['source'] !== 'before init' ? 1 : 0;
    }
    function is_user_logged_in(): bool {
        expect_same( true, $GLOBALS['source'] !== 'before init', 'Never ask for the user before WordPress has decided' );
        return $GLOBALS['source'] === 'user';
    }
    function wp_date( string $format, int $time ): string {
        return gmdate( $format, $time );
    }
    function number_format_i18n( $number ): string {
        return number_format( $number );
    }
    function __( string $text, string $domain = '' ): string {
        return $text;
    }
    /** 目前的 REST 伺服器。還沒有的時候去要一個，會提早執行其他外掛的 rest_api_init。 */
    class WP_REST_Server {
        public function get_namespaces(): array {
            return [ 'wp/v2', 'wc/v3/settings-x', 'wc', 'wc/v3', 'plain' ];
        }
    }
    function rest_get_server(): never {
        throw new LogicException( 'fixture: this starts the REST API' );
    }
    function add_action( ...$arguments ): void {}
    function add_filter( ...$arguments ): void {}
    function apply_filters( string $hook, $value, ...$arguments ) {
        return $value;
    }
    function get_post( $id ) {
        return new WP_Post( (int) $id, 'post' );
    }

    require dirname( __DIR__ ) . '/src/YSCacheClears.php';
    require dirname( __DIR__ ) . '/src/YSCacheInvalidation.php';

    /** 新的請求：類別裡的靜態屬性回到最初。$hooks 是正在執行的掛鉤，外層在前。 */
    $request = static function ( int $now, string $source, array $hooks = [] ): void {
        $class = new ReflectionClass( YSCacheClears::class );
        foreach ( $class->getDefaultProperties() as $name => $value ) {
            $class->setStaticPropertyValue( $name, $value );
        }
        $GLOBALS['now'] = $now;
        $GLOBALS['source'] = $source;
        $GLOBALS['wp_current_filter'] = $hooks;
    };
    /** 只看紀錄的這幾個欄位。 */
    $rows = static fn ( string ...$fields ): array => array_map(
        static fn ( array $clear ): array => array_map( static fn ( string $field ) => $clear[ $field ], $fields ), YSCacheClears::recent()
    );
    $options = $autoload = [];
    $writes = 0;
    $broken = false;
    $day = 1798070400; // 2026-12-24 00:00:00 UTC

    // 次數與保留多少。
    expect_same( [], YSCacheClears::recent(), 'Nothing yet' );
    $request( $day, 'user' );
    YSCacheClears::record( 'updated_option sidebars_widgets' );
    expect_same( [ [ 'first' => $day, 'last' => $day, 'count' => 1, 'reason' => 'updated_option sidebars_widgets', 'source' => 'user' ] ], YSCacheClears::recent(), 'One clear' );
    expect_same( false, $autoload[ YSCacheClears::OPTION ], 'Ordinary requests do not load the list' );
    YSCacheClears::record( 'many' );
    expect_same( [ 1, [ [ 'updated_option sidebars_widgets', 1 ] ] ], [ $writes, $rows( 'reason', 'count' ) ], 'Once for each request, however often it clears' );
    // 匯入：每個請求都清，中間夾著別的原因。
    foreach ( [ 60 => 'updated_option sidebars_widgets', 70 => 'manual', 1800 => 'updated_option sidebars_widgets', 5400 => 'updated_option sidebars_widgets' ] as $later => $reason ) {
        $request( $day + $later, 'user' );
        YSCacheClears::record( $reason );
    }
    expect_same( [ [ 'updated_option sidebars_widgets', $day, $day + 5400, 4 ], [ 'manual', $day + 70, $day + 70, 1 ] ], $rows( 'reason', 'first', 'last', 'count' ),
        'The same reason within an hour of the last time counts up and comes first' );
    $request( $day + 5400 + 3601, 'user' );
    YSCacheClears::record( 'updated_option sidebars_widgets' );
    $request( $day + 5400 + 3602, 'cron' );
    YSCacheClears::record( 'updated_option sidebars_widgets' );
    expect_same( [ [ 'cron', 1 ], [ 'user', 1 ], [ 'user', 4 ], [ 'user', 1 ] ], $rows( 'source', 'count' ), 'More than an hour later, or started by something else: a row of its own' );
    // 命令列一個程序跑很久：隔 10 秒再清就是另一次。
    $request( $day + 20000, 'cli' );
    YSCacheClears::record( 'manual' );
    $now += 9;
    YSCacheClears::record( 'manual' );
    $now += 1;
    YSCacheClears::record( 'manual' );
    expect_same( [ 'cli', 2, $day + 20000, $day + 20010 ], $rows( 'source', 'count', 'first', 'last' )[0], 'A long command counts again after ten seconds' );
    for ( $n = 0; $n < 14; ++$n ) {
        $request( $day + 60000 + $n, 'cron' );
        YSCacheClears::record( 'hook_' . $n );
    }
    expect_same( [ 10, [ 'hook_13' ], [ 'hook_4' ] ], [ count( YSCacheClears::recent() ), $rows( 'reason' )[0], $rows( 'reason' )[9] ], 'Keep the ten newest' );
    // 時鐘調回去過：不和未來的紀錄算在一起。
    $request( $day, 'cron' );
    YSCacheClears::record( 'hook_13' );
    expect_same( [ $day, $day, 1 ], $rows( 'first', 'last', 'count' )[0], 'Never count with a time in the future' );

    // 沒有說明原因時是正在執行的掛鉤。
    foreach ( [
        [ [ 'update_option_home' ], 'update_option_home' ],
        [ [ 'init', 'init' ], 'init' ],
        [ [ 'wp_ajax_save-widget', 'updated_option' ], 'updated_option in wp_ajax_save-widget' ],
        [ [ 'nightly_sync', 'save_post', 'updated_option' ], 'updated_option in nightly_sync' ],
        [ [ 'updated_option', 'ys_cache_purged_all' ], 'updated_option' ],
        [ [ 'shutdown', 'updated_option' ], 'updated_option' ],
        [ [ 'shutdown' ], '' ],
        [ [], '' ],
        [ [ str_repeat( '選', 300 ) ], str_repeat( '選', 120 ) ],
        [ [ "odd\x1b[31m\n\"hook\"" ], 'odd 31m hook' ],
        [ [ "broken \xff" ], '' ],
        // 選單名稱是中文的後台頁面，WordPress 給的掛鉤名稱是編碼過的。
        [ [ 'load-%e5%95%86%e5%93%81_page_import', 'updated_option' ], 'updated_option in load-商品_page_import' ],
        [ [ 'broken_%ff%fe_page' ], 'broken_ ff fe_page' ],
        [ [ 'odd%1b%5b31m%3Cb%3E%0a' ], 'odd 31m b' ],
    ] as $n => [ $hooks, $expected ] ) {
        $request( $day + 200000 + $n * 4000, 'visitor', $hooks );
        YSCacheClears::record();
        expect_same( [ $expected, 'visitor' ], $rows( 'reason', 'source' )[0], 'The hook that is running: ' . $expected );
    }
    // 改變當下記住、請求結束時才清除的原因也一樣。
    $request( $day + 300000, 'user' );
    YSCacheClears::record( 'updated_option x in %e5%95%86%e5%93%81_page_import' );
    expect_same( 'updated_option x in 商品_page_import', $rows( 'reason' )[0][0], 'A reason that was noted before' );
    $GLOBALS['wp_current_filter'] = [ 'nightly_sync', 'updated_option' ];
    expect_same( 'updated_option widget_text in nightly_sync', YSCacheClears::hook( 'widget_text' ), 'What the hook was about' );
    // Action Scheduler（WooCommerce 等外掛的排隊工作）由 WP-Cron 或自己的 AJAX 請求執行：說得出是哪個外掛的是它裡面的工作，不是執行佇列的掛鉤。
    foreach ( [
        'updated_option x in acme_feed_import' => [ [ 'action_scheduler_run_queue', 'acme_feed_import', 'updated_option' ], [ 'wp_ajax_nopriv_as_async_request_queue_runner', 'action_scheduler_run_queue', 'acme_feed_import', 'updated_option' ],
            [ 'wp_ajax_as_async_request_queue_runner', 'action_scheduler_run_queue', 'acme_feed_import', 'save_post', 'updated_option' ] ],
        'updated_option x in action_scheduler_run_queue' => [ [ 'action_scheduler_run_queue', 'updated_option' ] ],
        'acme_feed_import x in action_scheduler_run_queue' => [ [ 'action_scheduler_run_queue', 'acme_feed_import' ] ],
        'updated_option x in wp_ajax_acme' => [ [ 'wp_ajax_acme', 'action_scheduler_run_queue', 'updated_option' ] ],
        'acme_feed_import x' => [ [ 'acme_feed_import' ], [ 'acme_feed_import', 'acme_feed_import' ] ],
    ] as $expected => $stacks ) {
        foreach ( $stacks as $stack ) {
            $GLOBALS['wp_current_filter'] = $stack;
            expect_same( $expected, YSCacheClears::hook( 'x' ), 'Hooks ' . implode( ' > ', $stack ) );
        }
    }
    $GLOBALS['wp_current_filter'] = [ 'nightly_sync', 'updated_option' ];
    // REST API 的請求都包在 parse_request 裡：改記命名空間，才看得出是哪個外掛；網址的其他部分可能有權杖，不記。
    foreach ( [
        '/wc/v3/settings/general/x' => 'updated_option x in REST wc/v3',
        '/wc/v3'                    => 'updated_option x in REST wc/v3',
        '/wc/v3/settings-x/secret'  => 'updated_option x in REST wc/v3/settings-x',
        '/wc/v31/secret'            => 'updated_option x in REST wc',
        '/plain/secret'             => 'updated_option x in REST plain',
        '/plainer/secret'           => 'updated_option x in parse_request',
        '/'                         => 'updated_option x in parse_request',
    ] as $route => $expected ) {
        $GLOBALS['wp'] = (object) [ 'query_vars' => [ 'rest_route' => $route ] ];
        $GLOBALS['wp_rest_server'] = new WP_REST_Server();
        $GLOBALS['wp_current_filter'] = [ 'parse_request', 'updated_option' ];
        expect_same( $expected, YSCacheClears::hook( 'x' ), 'The REST namespace of ' . $route );
        $GLOBALS['wp_current_filter'] = [ 'nightly_sync', 'parse_request', 'updated_option' ];
        expect_same( 'updated_option x in nightly_sync', YSCacheClears::hook( 'x' ), 'Only the outermost hook counts' );
    }
    foreach ( [ 'a list instead of a route' => [ 'rest_route' => [ '/wc/v3' ] ], 'an ordinary page' => [] ] as $label => $vars ) {
        $GLOBALS['wp'] = (object) [ 'query_vars' => $vars ];
        $GLOBALS['wp_current_filter'] = [ 'parse_request', 'updated_option' ];
        expect_same( 'updated_option x in parse_request', YSCacheClears::hook( 'x' ), $label );
    }
    $GLOBALS['wp'] = (object) [ 'query_vars' => [ 'rest_route' => '/wc/v3/settings' ] ];
    unset( $GLOBALS['wp_rest_server'] );
    expect_same( 'updated_option x in parse_request', YSCacheClears::hook( 'x' ), 'Before the REST API has started' );
    unset( $GLOBALS['wp'] );
    expect_same( 'updated_option x in parse_request', YSCacheClears::hook( 'x' ), 'Without a main query' );
    unset( $GLOBALS['wp_current_filter'] );
    expect_same( 'widget_text', YSCacheClears::hook( 'widget_text' ), 'No hook at all' );
    foreach ( [ 'cron on the command line' => 'cron', 'before init' => 'visitor' ] as $source => $expected ) {
        $request( $now + 4000, $source );
        YSCacheClears::record( $source );
        expect_same( [ $source, $expected ], $rows( 'reason', 'source' )[0], 'Started by: ' . $source );
    }

    // 壞掉的資料、寫不進去、停用。
    $good = [ 'first' => 1, 'last' => 2, 'count' => 3, 'reason' => 'a', 'source' => 'user' ];
    foreach ( [ 'text' => 'broken', 'numbers' => [ 1, 2 ], 'an incomplete row' => [ [ 'first' => 5 ] ], 'other types' => [ [ 'first' => 'x' ] + $good, [ 'reason' => [] ] + $good, [ 'source' => 1 ] + $good, [ 'count' => '3' ] + $good, [ 'last' => null ] + $good ] ] as $label => $value ) {
        $options[ YSCacheClears::OPTION ] = $value;
        expect_same( [], YSCacheClears::recent(), 'Ignore damaged data: ' . $label );
    }
    $options[ YSCacheClears::OPTION ] = [ 'x' => 1, 'y' => $good ];
    expect_same( [ $good ], YSCacheClears::recent(), 'Keep the rows that are fine' );
    $request( $day, 'user' );
    $broken = true;
    YSCacheClears::record( 'manual' );
    $broken = false;
    expect_same( [ $good ], YSCacheClears::recent(), 'A failed write does not stop the clearing' );
    $request( $day, 'user' );
    YSCacheClears::forget();
    YSCacheClears::record( 'deactivated_plugin' );
    expect_same( false, isset( $options[ YSCacheClears::OPTION ] ), 'Deactivation leaves nothing behind, not even when the request goes on to clear the site' );
    $blog = 2;
    YSCacheClears::record( 'manual' );
    expect_same( true, isset( $options[ YSCacheClears::OPTION ] ), 'Another site of the network, where the plugin is still on, keeps its list' );
    $blog = 1;
    unset( $options[ YSCacheClears::OPTION ] );
    $request( $day, 'user' );
    YSCacheClears::record( 'manual' );
    YSCacheClears::forget();
    YSCacheClears::activate();
    YSCacheClears::record( 'activated' );
    expect_same( [ [ 'activated' ] ], $rows( 'reason' ), 'The list starts again when the same request switches the plugin on again' );
    // 多站網路在同一個請求裡逐站清除：每一站都記在自己的清單裡。
    unset( $options[ YSCacheClears::OPTION ] );
    $blog = 3;
    YSCacheClears::record( 'manual' );
    $blog = 1;
    expect_same( [ [ 'manual' ] ], $rows( 'reason' ), 'Another site that is cleared in the same request' );
    expect_same( 1, preg_match( '~register_deactivation_hook\( __FILE__, static function \(\): void \{[^}]*YSCacheClears::forget\(\);~', (string) file_get_contents( dirname( __DIR__ ) . '/ys-cache.php' ) ),
        'The plugin forgets the list when it is deactivated' );
    // 退回舊版的那幾秒，OPcache 裡的新設定頁與主檔案可能配上沒有這個類別的舊資料夾：少一段清單，頁面和停用都照常完成。
    foreach ( [ 'ys-cache.php' => 'YSCacheClears::forget()', 'templates/admin/settings.php' => 'YSCacheClears::recent()' ] as $file => $call ) {
        $code = (string) file_get_contents( dirname( __DIR__ ) . '/' . $file );
        $guard = strpos( $code, 'class_exists( \YangSheep\Cache\YSCacheClears::class )' );
        expect_same( [ 1, true ], [ substr_count( $code, $call ), $guard !== false && $guard < strpos( $code, $call ) && strpos( $code, $call ) - $guard < 120 ], $file . ' asks whether the list exists' );
    }

    // 給人看的說明。
    foreach ( [
        [ 'updated_option sidebars_widgets', 'user', 1, '2026-12-24 07:44 — updated_option sidebars_widgets (signed-in user)' ],
        [ 'many', 'cron', 1037, '2026-12-24 07:44 — more than 300 pages changed at once (WP-Cron), 1,037 times since 2026-12-24 06:44' ],
        [ 'manual', 'cli', 1, '2026-12-24 07:44 — purge button or command (command line)' ],
        [ 'settings', 'user', 2, '2026-12-24 07:44 — YS CACHE settings saved (signed-in user), 2 times since 2026-12-24 06:44' ],
        [ 'activated', 'user', 1, '2026-12-24 07:44 — the cache was turned on (signed-in user)' ],
        [ 'updated', 'visitor', 1, '2026-12-24 07:44 — YS CACHE updated (request without sign-in)' ],
        [ 'rules', 'visitor', 1, '2026-12-24 07:44 — the cache rules or the languages of the site changed (request without sign-in)' ],
        [ 'attached', 'visitor', 1, '2026-12-24 07:44 — advanced-cache.php was put back (request without sign-in)' ],
        [ 'content', 'user', 1, '2026-12-24 07:44 — content changed, and this site can only be purged as a whole (signed-in user)' ],
        [ 'pages', 'cron', 1, '2026-12-24 07:44 — too many pages were purged one by one (WP-Cron)' ],
        [ 'folder', 'cli', 1, '2026-12-24 07:44 — a single page could not be purged in the cache folder (command line)' ],
        [ 'unreadable', 'visitor', 1, '2026-12-24 07:44 — content changed while the YS CACHE settings could not be read from the database (request without sign-in)' ],
        [ 'everywhere popup faq', 'user', 1, '2026-12-24 07:44 — content that most pages show changed: popup faq (signed-in user)' ],
        [ '', 'visitor', 1, '2026-12-24 07:44 — unknown (request without sign-in)' ],
        [ 'a', 'something new', 1, '2026-12-24 07:44 — a (something new)' ],
    ] as [ $reason, $source, $count, $expected ] ) {
        expect_same( $expected, YSCacheClears::describe( [ 'first' => $day + 24240, 'last' => $day + 27840 ] + compact( 'count', 'reason', 'source' ) ), 'Describe ' . $reason );
    }

    // YSCacheInvalidation 說明原因：第一個要求清除全站的改變。
    $reasons = [];
    $run = static function ( callable $changes, ?callable $tagged = null ) use ( &$reasons ): void {
        $invalidation = new YSCacheInvalidation( static function ( string $reason = '-' ) use ( &$reasons ): void {
            $reasons[] = $reason;
        }, static function (): void {}, $tagged );
        $changes( $invalidation );
        $GLOBALS['wp_current_filter'] = [ 'shutdown' ];
        $invalidation->flush();
    };
    $run( static function ( YSCacheInvalidation $invalidation ): void {
        $GLOBALS['wp_current_filter'] = [ 'wp_ajax_save-widget', 'updated_option' ];
        $invalidation->optionUpdated( 'widget_text', [ 1 ], [ 2 ] );
        $invalidation->optionChanged( 'sidebars_widgets' );
    } );
    $run( static function ( YSCacheInvalidation $invalidation ): void {
        $GLOBALS['wp_current_filter'] = [ 'wp_update_nav_menu' ];
        $invalidation->mark();
    } );
    expect_same( [ 'updated_option widget_text in wp_ajax_save-widget', 'wp_update_nav_menu' ], $reasons, 'The first change, not the last one' );

    echo "Whole-site clear history checks passed.\n";
}
