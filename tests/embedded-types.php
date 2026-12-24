<?php
// 沒有自己頁面的內容（常見問題、合作夥伴、彈出訊息）：類型不能公開瀏覽，內容由短碼、區塊或佈景印在其他頁面裡。這裡確認後台人員改了它們之後：
// - 清首頁與「永遠清除」的路徑，其他頁面以快取標籤 =類型 與編號交給排程查找（產生頁面時記下標籤的那一端見 tests/tags.php）；印在大多數頁面上
//   （由標籤索引判斷，見 tests/tag-index.php）才清全站。
// - 儲存、發佈、下架、刪除、改欄位、換分組、分組改名、換圖片都算；排程發佈由 WP-Cron 執行，沒有登入的使用者，也算。
// - 訪客的請求（表單紀錄、折價券）、後台人員瀏覽前台、草稿、編輯鎖定、沒有後台介面的類型不算。
// - WooCommerce 的訂單不算：店員整天都在改訂單，它們不會印在頁面上。

namespace YangSheep\Cache {
    /** 測試替身：Polylang 的語言首頁。 */
    final class YSCacheIntegrations {
        public static function polylangUrls( string $kind, int $id, array $pages, array $archives = [] ): array {
            return $kind === 'post' && $pages === [] && $archives === [] ? $GLOBALS['language_homes'] : [ 'unexpected' ];
        }

        public static function polylangTranslations( int $id ): array {
            return [];
        }

        public static function translatedUrls( array $urls ): array {
            return [];
        }

        public static function languageHosts(): array {
            return [];
        }
    }
}

namespace {
    use YangSheep\Cache\YSCacheInvalidation;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    define( 'ABSPATH', __DIR__ );
    set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
        throw new ErrorException( $message, 0, $severity, $file, $line );
    } );

    final class WP_Post {
        public function __construct(
            public int $ID,
            public string $post_type,
            public string $post_status = 'publish',
            public string $post_title = 'Shipping',
            public string $post_name = 'shipping',
            public int $post_parent = 0,
            public int $post_author = 1,
            public string $post_date = '2026-01-01 00:00:00',
            public string $post_excerpt = '',
            public string $post_content = '',
            public int $menu_order = 0,
            public string $post_password = ''
        ) {}
    }

    /** 只回答圖片被哪些文章當成精選圖片的查詢。 */
    final class FixtureDb {
        public string $posts = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $termmeta = 'wp_termmeta';

        public function prepare( string $query, ...$arguments ): string {
            return $query;
        }

        public function get_results( string $query ): array {
            return array_map( static fn ( int $id ): object => (object) [ 'post_id' => (string) $id, 'featured' => '1' ], $GLOBALS['featured'] );
        }

        public function get_col( string $query ): array {
            return [];
        }

        public function get_var( string $query ): ?string {
            return null;
        }
    }

    function add_action( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): void {
        $GLOBALS['actions'][ $hook ][ $priority ][] = [ $callback, $accepted ];
    }

    function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): void {}

    function fire( string $hook, ...$arguments ): void {
        $priorities = $GLOBALS['actions'][ $hook ] ?? [];
        ksort( $priorities );
        foreach ( $priorities as $callbacks ) {
            foreach ( $callbacks as [ $callback, $accepted ] ) {
                $callback( ...array_slice( $arguments, 0, $accepted ) );
            }
        }
    }

    function apply_filters( string $hook, $value, ...$arguments ) {
        return $hook === 'ys_cache_global_post_types' ? [ ...$value, ...$GLOBALS['global_types'] ] : $value;
    }

    function did_action( string $hook ): int {
        return $hook === 'init' && $GLOBALS['initialized'] ? 1 : 0;
    }

    /** init 之前詢問權限會提早決定使用者，REST 的應用程式密碼就認不得了。 */
    function current_user_can( string $capability ): bool {
        if ( ! $GLOBALS['initialized'] ) {
            throw new RuntimeException( 'The user is determined before init' );
        }
        return $GLOBALS['editor'] && $capability === 'edit_posts';
    }

    function is_admin(): bool {
        return $GLOBALS['admin'];
    }

    function wp_doing_cron(): bool {
        return defined( 'DOING_CRON' ) && DOING_CRON;
    }

    function doing_action( string $hook ): bool {
        return false;
    }

    function doing_filter( string $hook ): bool {
        return $hook === $GLOBALS['running'];
    }

    function get_current_blog_id(): int {
        return 1;
    }

    function get_post( int $id ): ?WP_Post {
        return $GLOBALS['posts'][ $id ] ?? null;
    }

    function get_post_meta( int $id, string $key, bool $single = false ) {
        return $single ? '' : [];
    }

    /**
     * faq、partner：沒有自己的頁面，後台可以編輯。logo：外掛依目前使用者的權限決定要不要顯示後台介面（Easy Accordion、Logo Carousel）。
     * entry：表單紀錄，沒有後台介面。shop_order、shop_subscription：訂單與定期訂單，後台可以編輯。gone 沒有登記。
     */
    function get_post_type_object( string $type ): ?object {
        return in_array( $type, [ 'post', 'faq', 'partner', 'logo', 'entry', 'shop_coupon', 'shop_order', 'shop_subscription', 'product_variation', 'attachment', 'revision', 'popup' ], true )
            ? (object) [ 'name' => $type, 'show_ui' => $type === 'logo' ? $GLOBALS['editor'] : $type !== 'entry' ] : null;
    }

    function is_post_type_viewable( object $type ): bool {
        return in_array( $type->name, [ 'post', 'attachment' ], true );
    }

    /** wc-shipped：外掛加的訂單狀態，登記成公開（YITH Custom Order Status 的做法）。WooCommerce 自己的訂單狀態不公開。 */
    function is_post_status_viewable( string $status ): bool {
        return in_array( $status, [ 'publish', 'wc-shipped' ], true );
    }

    /** WooCommerce 登記的訂單類型，Subscriptions 等外掛會再加。 */
    function wc_get_order_types(): array {
        return [ 'shop_order', 'shop_order_refund', 'shop_subscription' ];
    }

    function is_post_type_hierarchical( string $type ): bool {
        return false;
    }

    /** faq_group：常見問題的分組，沒有彙整頁。 */
    function get_taxonomy( string $taxonomy ) {
        return [
            'faq_group' => (object) [ 'public' => false, 'object_type' => [ 'faq' ] ],
            'level' => (object) [ 'public' => false, 'object_type' => [ 'user', 'post' ] ],
        ][ $taxonomy ] ?? false;
    }

    function is_taxonomy_viewable( string $taxonomy ): bool {
        return false;
    }

    function get_object_taxonomies( string $type ): array {
        return [];
    }

    function get_term( int $id ) {
        return null;
    }

    function get_permalink( $post ): string {
        $post = $post instanceof WP_Post ? $post : $GLOBALS['posts'][ $post ];
        return $post->post_type === 'post' ? home_url( '/' . $post->post_name . '/' ) : home_url( '/?p=' . $post->ID );
    }

    function get_post_type_archive_link( string $type ) {
        return false;
    }

    function get_author_posts_url( int $author ): string {
        return home_url( '/author/' . $author . '/' );
    }

    function get_year_link( int $year ): string {
        return home_url( '/' . $year . '/' );
    }

    function get_month_link( int $year, int $month ): string {
        return home_url( '/' . $year . '/' . $month . '/' );
    }

    function get_day_link( int $year, int $month, int $day ): string {
        return home_url( '/' . $year . '/' . $month . '/' . $day . '/' );
    }

    function home_url( string $path = '/' ): string {
        return 'https://site.test' . $path;
    }

    function wp_parse_url( string $url ) {
        return parse_url( $url );
    }

    function get_option( string $name, $default = false ) {
        return $name === 'home' ? 'https://site.test' : $default;
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . "\nexpected: " . json_encode( $expected, JSON_UNESCAPED_SLASHES ) . "\nactual:   " . json_encode( $actual, JSON_UNESCAPED_SLASHES ) );
        }
    }

    require dirname( __DIR__ ) . '/src/YSCacheInvalidation.php';
    require dirname( __DIR__ ) . '/src/YSCacheTags.php';

    /** 一次請求：預設是後台人員送出表單。 */
    function defaults(): void {
        $GLOBALS['initialized'] = $GLOBALS['editor'] = $GLOBALS['admin'] = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $GLOBALS['language_homes'] = $GLOBALS['global_types'] = $GLOBALS['featured'] = [];
        $GLOBALS['running'] = '';
        $GLOBALS['everywhere'] = false;
        $GLOBALS['wpdb'] = new FixtureDb();
        $GLOBALS['posts'] = [
            12 => new WP_Post( 12, 'post', 'publish', 'News', 'news' ),
            31 => new WP_Post( 31, 'faq' ),
            32 => new WP_Post( 32, 'partner' ),
            33 => new WP_Post( 33, 'entry' ),
            34 => new WP_Post( 34, 'shop_coupon' ),
            35 => new WP_Post( 35, 'faq', 'draft' ),
            36 => new WP_Post( 36, 'gone' ),
            37 => new WP_Post( 37, 'product_variation' ),
            38 => new WP_Post( 38, 'logo' ),
            39 => new WP_Post( 39, 'shop_order', 'wc-shipped' ),
            40 => new WP_Post( 40, 'shop_subscription', 'wc-shipped' ),
            88 => new WP_Post( 88, 'attachment', 'inherit' ),
        ];
    }

    /**
     * 執行一次請求裡的變更，回傳 [ 全站清除幾次, 逐頁清除的網址, 要找的標籤 ]。$GLOBALS['embedded_tags'] 是其中屬於沒有自己頁面的內容的；
     * $GLOBALS['everywhere'] 是標籤索引的答案：它們印在大多數頁面上。
     */
    function changed( callable $changes ): array {
        $GLOBALS['actions'] = $GLOBALS['embedded_tags'] = [];
        $result = [ 0, [], [] ];
        ( new YSCacheInvalidation(
            static function ( string $reason = '' ) use ( &$result ): void {
                ++$result[0];
                $GLOBALS['purge_reason'] = $reason;
            },
            static function ( array $urls, bool $content ) use ( &$result ): bool {
                expect_same( true, $content, 'a content change, not stock' );
                array_push( $result[1], ...$urls );
                return true;
            },
            static function ( array $tags, array $embedded = [] ) use ( &$result ): bool {
                array_push( $result[2], ...$tags );
                $GLOBALS['embedded_tags'] = $embedded;
                return $GLOBALS['everywhere'];
            },
            static fn (): array => [ '/support/*' ]
        ) )->register();
        $changes();
        fire( 'shutdown' );
        return $result;
    }

    $shown = static fn ( int $id ): array => [ (string) $id, $id . 'c', $id . 'p', $id . 'cp' ];
    $pages = [ 'https://site.test/', 'https://site.test/support/*' ];
    $found = [ 0, $pages, [ '=faq', ...$shown( 31 ) ] ];
    $nothing = [ 0, [], [] ];

    // 每一種變更：首頁與「永遠清除」的路徑當場清，其他頁面從標籤找。
    $faq = new WP_Post( 31, 'faq' );
    $hidden = static fn ( string $status ): WP_Post => new WP_Post( 31, 'faq', $status );
    $changes = [
        'saved' => static fn () => fire( 'wp_after_insert_post', 31, $faq, true, $faq ),
        'added' => static fn () => fire( 'wp_after_insert_post', 31, $faq, false, null ),
        'published' => static fn () => fire( 'wp_after_insert_post', 31, $faq, true, $hidden( 'draft' ) ),
        'taken offline' => static fn () => fire( 'wp_after_insert_post', 31, $hidden( 'draft' ), true, $faq ),
        'moved to the trash' => static fn () => fire( 'wp_after_insert_post', 31, $hidden( 'trash' ), true, $faq ),
        'published by a plugin that only changes the status' => static fn () => fire( 'transition_post_status', 'publish', 'draft', $faq ),
        'taken offline by such a plugin' => static fn () => fire( 'transition_post_status', 'draft', 'publish', $hidden( 'draft' ) ),
        'deleted' => static function () use ( $faq ): void {
            fire( 'before_delete_post', 31, $faq );
            fire( 'deleted_post', 31, $faq );
        },
        'a field added' => static fn () => fire( 'added_post_meta', 1, 31, 'answer', 'Three days' ),
        'a field changed' => static fn () => fire( 'updated_post_meta', 1, 31, '_answer', 'Two days' ),
        'a field removed' => static fn () => fire( 'deleted_post_meta', [ 1 ], 31, 'answer', '' ),
        'put in a group' => static fn () => fire( 'added_term_relationship', 31, 7, 'faq_group' ),
        'taken out of a group' => static fn () => fire( 'deleted_term_relationships', 31, [ 7 ], 'faq_group' ),
    ];
    foreach ( $changes as $what => $change ) {
        defaults();
        expect_same( $found, changed( $change ), 'An item ' . $what );
    }
    // 分組改名、新增、刪除：名稱印在列出那些內容的頁面上，沒有哪一篇改變。
    foreach ( [ 'created_term', 'edited_term', 'delete_term' ] as $hook ) {
        defaults();
        expect_same( [ 0, $pages, [ '=faq' ] ], changed( static fn () => fire( $hook, 7, 7, 'faq_group' ) ), 'A group of items: ' . $hook );
        expect_same( $nothing, changed( static fn () => fire( $hook, 8, 8, 'level' ) ), 'A hidden taxonomy of posts and users: ' . $hook );
        expect_same( $nothing, changed( static fn () => fire( $hook, 9, 9, 'gone' ) ), 'A taxonomy that is not registered: ' . $hook );
    }
    // 換掉或刪除當成精選圖片（合作夥伴的標誌）的圖片。
    foreach ( [
        'replaced' => static fn () => fire( 'updated_post_meta', 1, 88, '_wp_attached_file', '2026/logo-2.png' ),
        'deleted' => static fn () => fire( 'delete_attachment', 88, $GLOBALS['posts'][88] ),
    ] as $what => $change ) {
        defaults();
        $GLOBALS['featured'] = [ 32 ];
        expect_same( [ 0, $pages, [ '=partner', ...$shown( 32 ) ] ], changed( $change ), 'A logo ' . $what );
    }
    // 印在大多數頁面上：改清全站。標籤索引只對沒有自己頁面的內容這樣判斷，同一次請求也改了文章時分開給。
    defaults();
    expect_same( $found, changed( $changes['saved'] ), 'An item on a few pages' );
    expect_same( [ '=faq', ...$shown( 31 ) ], $GLOBALS['embedded_tags'], 'The index gets its tags' );
    $GLOBALS['everywhere'] = true;
    expect_same( [ 1, $pages, $found[2] ], changed( $changes['saved'] ), 'An item on most pages' );
    expect_same( 'everywhere faq', $GLOBALS['purge_reason'], 'The reason names the type' );
    $news = $GLOBALS['posts'][12];
    $older = new WP_Post( 12, 'post', 'publish', 'News', 'news', 0, 1, '2026-01-01 00:00:00', '', 'Older' );
    $both = static function () use ( $changes, $news, $older ): void {
        fire( 'wp_after_insert_post', 12, $news, true, $older );
        fire( 'updated_post_meta', 1, 32, 'logo', '88' );
        $changes['saved']();
    };
    expect_same( [ 1, true ], [ ( $result = changed( $both ) )[0], in_array( '12c', $result[2], true ) ], 'An article and two items in one request' );
    expect_same( [ '=partner', ...$shown( 32 ), '=faq', ...$shown( 31 ) ], $GLOBALS['embedded_tags'], 'Only the items are counted' );
    $GLOBALS['everywhere'] = false;
    expect_same( [ 0, true, [] ], [ ( $result = changed( static fn () => fire( 'wp_after_insert_post', 12, $news, true, $older ) ) )[0], in_array( '12c', $result[2], true ), $GLOBALS['embedded_tags'] ], 'An article alone' );

    // 只是補產生缺少的圖片尺寸：原本的圖片照常顯示。
    defaults();
    $GLOBALS['featured'] = [ 32 ];
    $GLOBALS['running'] = 'image_downsize';
    expect_same( $nothing, changed( static fn () => fire( 'updated_post_meta', 1, 88, '_wp_attachment_metadata', [] ) ), 'A missing size of a logo is made' );

    // 不影響頁面的變更。
    foreach ( [
        'a draft is saved' => static fn () => fire( 'wp_after_insert_post', 35, $GLOBALS['posts'][35], true, $GLOBALS['posts'][35] ),
        'a field of a draft changes' => static fn () => fire( 'updated_post_meta', 1, 35, 'answer', 'x' ),
        'an item in the trash is deleted' => static fn () => fire( 'before_delete_post', 31, $hidden( 'trash' ) ),
        'the editor is opened' => static function (): void {
            fire( 'added_post_meta', 1, 31, '_edit_lock', '1:1' );
            fire( 'updated_post_meta', 1, 31, '_edit_lock', '2:1' );
            fire( 'updated_post_meta', 1, 31, '_edit_last', '1' );
        },
        'a type without a screen in the admin area' => static fn () => fire( 'wp_after_insert_post', 33, $GLOBALS['posts'][33], true, $GLOBALS['posts'][33] ),
        'a coupon' => static fn () => fire( 'wp_after_insert_post', 34, $GLOBALS['posts'][34], true, $GLOBALS['posts'][34] ),
        'a type that is not registered' => static fn () => fire( 'wp_after_insert_post', 36, $GLOBALS['posts'][36], true, $GLOBALS['posts'][36] ),
        'a variation without a product' => static fn () => fire( 'wp_after_insert_post', 37, $GLOBALS['posts'][37], true, $GLOBALS['posts'][37] ),
        'an order is shipped' => static function (): void {
            $before = new WP_Post( 39, 'shop_order', 'wc-processing' );
            fire( 'transition_post_status', 'wc-shipped', 'wc-processing', $GLOBALS['posts'][39] );
            fire( 'wp_after_insert_post', 39, $GLOBALS['posts'][39], true, $before );
            fire( 'updated_post_meta', 1, 39, '_tracking_number', '907' );
        },
        'a shipped order is completed, then deleted' => static function (): void {
            $after = new WP_Post( 39, 'shop_order', 'wc-completed' );
            fire( 'transition_post_status', 'wc-completed', 'wc-shipped', $after );
            fire( 'wp_after_insert_post', 39, $after, true, $GLOBALS['posts'][39] );
            fire( 'before_delete_post', 39, $GLOBALS['posts'][39] );
        },
        'an order type of another plugin' => static fn () => fire( 'updated_post_meta', 1, 40, '_schedule_next_payment', '2026-12-24' ),
        'a user or link with the same number joins a group' => static fn () => fire( 'added_term_relationship', 31, 8, 'level' ),
    ] as $what => $change ) {
        defaults();
        expect_same( $nothing, changed( $change ), 'Nothing is cleared: ' . $what );
    }

    // 誰的請求：訪客的不算，後台人員在前台看頁面時外掛寫下的計數也不算。
    $requests = [
        // 說明 => [ 能編輯, 在後台, 請求方法, 結果 ]
        'a visitor sends a form' => [ false, false, 'POST', $nothing ],
        'a visitor through admin-ajax.php' => [ false, true, 'POST', $nothing ],
        'an editor views a page of the site' => [ true, false, 'GET', $nothing ],
        'an editor checks a page of the site' => [ true, false, 'HEAD', $nothing ],
        'an editor saves through the REST API' => [ true, false, 'PUT', $found ],
        'an editor uses a form on the site' => [ true, false, 'POST', $found ],
        'an editor clicks a link in the admin area' => [ true, true, 'GET', $found ],
    ];
    foreach ( $requests as $what => [ $canEdit, $inAdmin, $method, $expected ] ) {
        defaults();
        [ $GLOBALS['editor'], $GLOBALS['admin'], $_SERVER['REQUEST_METHOD'] ] = [ $canEdit, $inAdmin, $method ];
        expect_same( $expected, changed( $changes['a field changed'] ), 'Who: ' . $what );
    }
    // init 之前還不知道是誰：不問，也不清除。
    defaults();
    $GLOBALS['initialized'] = false;
    expect_same( $nothing, changed( $changes['saved'] ), 'Before init' );
    // 排程發佈：WP-Cron 沒有登入的使用者。其他由 WP-Cron 寫入的（清理過期的紀錄）不算。
    defaults();
    [ $GLOBALS['editor'], $GLOBALS['admin'], $_SERVER['REQUEST_METHOD'] ] = [ false, false, 'GET' ];
    expect_same( $found, changed( static fn () => fire( 'transition_post_status', 'publish', 'future', $faq ) ), 'A scheduled item goes online' );
    expect_same( [ 0, $pages, [ '=logo', ...$shown( 38 ) ] ], changed( static fn () => fire( 'transition_post_status', 'publish', 'future', $GLOBALS['posts'][38] ) ),
        'A scheduled item whose type only shows its screens to staff goes online' );
    expect_same( $nothing, changed( static fn () => fire( 'transition_post_status', 'trash', 'publish', $hidden( 'trash' ) ) ), 'A cleanup job' );

    // 一次改很多筆（匯入、批次編輯）：照樣不清全站，編號最多列 300 個，其他頁面由類型找到。
    defaults();
    $many = changed( static function (): void {
        foreach ( range( 1001, 1400 ) as $id ) {
            fire( 'wp_after_insert_post', $id, new WP_Post( $id, 'faq' ), false, null );
        }
    } );
    expect_same( [ 0, $pages, 1 + 300 * 4, '=faq', '1001', '1300cp' ], [ $many[0], $many[1], count( $many[2] ), $many[2][0], $many[2][1], $many[2][1200] ], 'Many items at once' );
    // 同一次請求改了兩種類型，以及一篇文章。
    defaults();
    $both = changed( static function () use ( $faq ): void {
        fire( 'wp_after_insert_post', 31, $faq, true, $faq );
        fire( 'updated_post_meta', 1, 32, 'link', 'x' );
        fire( 'updated_post_meta', 1, 12, '_thumbnail_id', '88' );
    } );
    expect_same( [ 0, true, true, [], [] ], [ $both[0], in_array( 'https://site.test/news/', $both[1], true ), $both[1][0] === 'https://site.test/',
        array_diff( [ '=faq', '=partner', ...$shown( 31 ), ...$shown( 32 ), ...$shown( 12 ) ], $both[2] ),
        array_diff( $both[2], [ '=faq', '=partner', ...$shown( 31 ), ...$shown( 32 ), ...$shown( 12 ) ] ) ], 'Two such types and a post' );
    // 改成有自己頁面的類型：原本列出它的頁面也要更新。
    defaults();
    $GLOBALS['posts'][31] = new WP_Post( 31, 'post' );
    $moved = changed( static fn () => fire( 'wp_after_insert_post', 31, $GLOBALS['posts'][31], true, $faq ) );
    expect_same( [ 0, true, true ], [ $moved[0], in_array( '=faq', $moved[2], true ), in_array( 'https://site.test/shipping/', $moved[1], true ) ], 'An item becomes a post' );
    // Polylang：語言的首頁也清。
    defaults();
    $GLOBALS['language_homes'] = [ 'https://site.test/en/' ];
    expect_same( [ 0, [ 'https://site.test/', 'https://site.test/en/', 'https://site.test/support/*' ], $found[2] ], changed( $changes['saved'] ), 'The home page of its language' );
    // 網站以 ys_cache_global_post_types 指定為版面共用的類型：照舊清全站。
    defaults();
    $GLOBALS['global_types'] = [ 'faq' ];
    expect_same( [ 1, [], [] ], changed( $changes['saved'] ), 'A type that the site declares as layout' );

    // WP-CLI 沒有登入的使用者。
    defaults();
    [ $GLOBALS['editor'], $GLOBALS['admin'], $GLOBALS['initialized'] ] = [ false, false, false ];
    unset( $_SERVER['REQUEST_METHOD'] );
    define( 'WP_CLI', true );
    expect_same( $found, changed( $changes['saved'] ), 'WP-CLI' );
    // 主機排程以 wp cron event run 執行的工作與 WP-Cron 相同：排程發佈算，其他寫入不算。
    define( 'DOING_CRON', true );
    expect_same( $nothing, changed( $changes['saved'] ), 'A scheduled job that WP-CLI runs' );
    expect_same( $found, changed( static fn () => fire( 'transition_post_status', 'publish', 'future', $faq ) ), 'A scheduled item goes online by WP-CLI' );

    echo "Content without pages of its own checks passed.\n";
}
