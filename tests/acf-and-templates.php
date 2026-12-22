<?php
/**
 * ACF 選項頁存檔（acf/save_post 優先序 20：各種 post_id、edit_posts 權限與防護觸發名稱 acf:<post_id>）
 * 以及補齊的頁面產生器範本類型（Oxygen、Breakdance、Brizy、Elementor、Divi）全站清除驗證。
 */

namespace YangSheep\Cache {
    final class YSCacheGuard {
        public static array $triggers = [];
        public static function setTrigger( string $trigger ): void {
            self::$triggers[] = $trigger;
        }
    }
}

namespace {
    use YangSheep\Cache\YSCacheGuard;
    use YangSheep\Cache\YSCacheInvalidation;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    define( 'ABSPATH', __DIR__ . '/' );

    set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
        if ( ! ( error_reporting() & $severity ) ) { return false; }
        throw new ErrorException( $message, 0, $severity, $file, $line );
    } );

    final class WP_Post {
        public function __construct(
            public int $ID,
            public string $post_type,
            public string $post_status,
            public int $post_parent = 0,
            public string $post_name = 'tpl',
            public int $post_author = 1,
            public string $post_date = '2026-01-01 00:00:00',
            public string $post_title = 'Template',
            public string $post_excerpt = '',
            public string $post_content = '',
            public int $menu_order = 0,
            public string $post_password = ''
        ) {}
    }

    $GLOBALS['actions'] = [];
    $GLOBALS['can_edit_posts'] = true;
    $GLOBALS['posts'] = [];

    function add_action( $hook, $cb, $prio = 10, $args = 1 ) {
        $GLOBALS['actions'][ $hook ][ $prio ][] = [ $cb, $args ];
    }
    function add_filter( $hook, $cb, $prio = 10, $args = 1 ) {}
    function apply_filters( $hook, $value, ...$args ) { return $value; }
    function current_user_can( $cap ) { return $cap === 'edit_posts' && ! empty( $GLOBALS['can_edit_posts'] ); }
    function get_post( $id ) { return $GLOBALS['posts'][ (int) $id ] ?? null; }
    function is_post_type_viewable( $type ) { return false; }
    function is_post_status_viewable( $status ) { return $status === 'publish'; }
    function is_customize_preview() { return false; }
    function doing_action( $name ) { return false; }
    function is_admin() { return true; }
    function doing_filter( $name ) { return false; }
    function get_current_blog_id() { return 1; }
    function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
    function home_url( $path = '/' ) { return 'https://store.example.test' . $path; }
    function get_option( $name, $default = false ) { return $default; }

    require dirname( __DIR__ ) . '/src/YSCacheInvalidation.php';

    function expect_same( $expected, $actual, string $label ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $label . "\nexpected: " . var_export( $expected, true ) . "\nactual:   " . var_export( $actual, true ) );
        }
    }

    function fire( string $hook, ...$args ): void {
        $groups = $GLOBALS['actions'][ $hook ] ?? [];
        ksort( $groups );
        foreach ( $groups as $callbacks ) {
            foreach ( $callbacks as [ $cb, $accepted ] ) {
                $cb( ...array_slice( $args, 0, $accepted ) );
            }
        }
    }

    $fullPurges = 0;
    $pagePurges = 0;
    $reset = static function () use ( &$fullPurges, &$pagePurges ): YSCacheInvalidation {
        $GLOBALS['actions'] = [];
        YSCacheGuard::$triggers = [];
        $fullPurges = 0;
        $pagePurges = 0;
        $inv = new YSCacheInvalidation(
            static function () use ( &$fullPurges ): void { $fullPurges++; },
            static function ( array $urls, bool $content ) use ( &$pagePurges ): bool { $pagePurges++; return true; }
        );
        $inv->register();
        return $inv;
    };

    // 一、acf/save_post 掛在優先序 20（ACF 存完值之後）。
    $reset();
    expect_same( true, isset( $GLOBALS['actions']['acf/save_post'][20] ), 'acf/save_post is hooked at priority 20' );
    expect_same( false, isset( $GLOBALS['actions']['acf/save_post'][10] ), 'acf/save_post is not hooked at priority 10' );

    // 二、ACF 選項頁 post_id：options、option、自訂選項頁 ID、多語選項頁 ID 皆觸發全站清除並記錄 acf:<post_id>。
    $GLOBALS['can_edit_posts'] = true;
    foreach ( [
        'options'       => 'acf:options',
        'option'        => 'acf:option',
        'site-settings' => 'acf:site-settings',
        'theme_options' => 'acf:theme_options',
        'options_zh_TW' => 'acf:options_zh_TW',
        '  footer_bar ' => 'acf:footer_bar',
    ] as $postId => $expectedTrigger ) {
        $reset();
        fire( 'acf/save_post', $postId );
        fire( 'shutdown' );
        expect_same( [ 1, 0, [ $expectedTrigger ] ], [ $fullPurges, $pagePurges, YSCacheGuard::$triggers ],
            'ACF options page post_id purges whole site and records trigger: ' . var_export( $postId, true ) );
    }

    // 三、非選項頁的 post_id（數字、數字字串、user_／term_／comment_／block_、空白、非字串型別）不觸發全站清除。
    foreach ( [
        42, '42', 0, '0', ' 123 ', -1, 3.14,
        'user_5', 'USER_9', 'term_12', 'Term_3', 'comment_7', 'block_abc123',
        '', '   ', null, false, true, [], (object) [ 'id' => 'options' ],
    ] as $ignored ) {
        $reset();
        fire( 'acf/save_post', $ignored );
        fire( 'shutdown' );
        expect_same( [ 0, 0, [] ], [ $fullPurges, $pagePurges, YSCacheGuard::$triggers ],
            'Ignore non-options ACF post_id: ' . var_export( $ignored, true ) );
    }

    // 四、權限不足（無 edit_posts，例如訪客或一般會員經前台 acf_form() 送出）即使傳入 options 也不清除全站。
    $GLOBALS['can_edit_posts'] = false;
    foreach ( [ 'options', 'theme_options', 'site-settings' ] as $postId ) {
        $reset();
        fire( 'acf/save_post', $postId );
        fire( 'shutdown' );
        expect_same( [ 0, 0, [] ], [ $fullPurges, $pagePurges, YSCacheGuard::$triggers ],
            'Do not purge when current user lacks edit_posts: ' . $postId );
    }
    $GLOBALS['can_edit_posts'] = true;

    // 五、新增的 12 種頁面產生器範本類型（Oxygen、Breakdance、Brizy、Elementor、Divi）：
    // 發布／更新／下架觸發全站清除；草稿存草稿不清除；GLOBAL_POST_TYPES 無重複項目。
    $ref = new ReflectionClass( YSCacheInvalidation::class );
    $globalTypes = $ref->getConstant( 'GLOBAL_POST_TYPES' );
    expect_same( count( $globalTypes ), count( array_unique( $globalTypes ) ), 'GLOBAL_POST_TYPES has no duplicate entries' );

    $newTemplates = [
        'ct_template',
        'breakdance_template', 'breakdance_header', 'breakdance_footer', 'breakdance_block',
        'brizy-layout', 'brizy-global-block',
        'elementor_snippet', 'elementor_font', 'elementor_icons',
        'et_code_snippet', 'et_theme_options',
    ];
    foreach ( $newTemplates as $type ) {
        expect_same( true, in_array( $type, $globalTypes, true ), 'GLOBAL_POST_TYPES includes ' . $type );
        $published = new WP_Post( 88, $type, 'publish' );
        $draft = new WP_Post( 88, $type, 'draft' );
        $GLOBALS['posts'][88] = $published;

        $reset();
        fire( 'wp_after_insert_post', 88, $published, true, $published );
        fire( 'shutdown' );
        expect_same( [ 1, 0 ], [ $fullPurges, $pagePurges ], 'Published template update purges whole site: ' . $type );

        $reset();
        fire( 'wp_after_insert_post', 88, $draft, true, $published );
        fire( 'shutdown' );
        expect_same( [ 1, 0 ], [ $fullPurges, $pagePurges ], 'Unpublishing template purges whole site: ' . $type );

        $reset();
        fire( 'wp_after_insert_post', 88, $draft, true, $draft );
        fire( 'shutdown' );
        expect_same( [ 0, 0 ], [ $fullPurges, $pagePurges ], 'Draft-to-draft template save does not purge: ' . $type );
    }

    echo "ACF options page and page builder template invalidation checks passed.\n";
}
