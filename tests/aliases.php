<?php
// 寫入端的網址別名判斷（YSCacheAliases）：WordPress 從網址解析出的查詢變數，解碼後必須是找到的內容存的 slug。
// 一般伺服器（Apache、nginx、LiteSpeed、Enhance）上查詢變數保持網址上的百分比編碼原樣；PHP 內建伺服器等有 PATH_INFO 時是解碼後的文字。兩種都要測。

namespace YangSheep\Ecommerce\Models {
    /** 測試替身：YS CART 商品（MySQL 預設定序不分大小寫、比較時忽略結尾空白）。 */
    final class YSProduct {
        public static function find_by_slug( string $slug ): ?object {
            foreach ( $GLOBALS['ys_products'] as $id => $row ) {
                if ( strcasecmp( rtrim( $row['slug'] ), rtrim( $slug ) ) === 0 && $row['status'] !== 'trash' ) {
                    return (object) ( [ 'id' => $id ] + $row );
                }
            }
            return null;
        }
    }

    final class YSCategory {
        public static function table(): string {
            return 'wp_ys_ec_categories';
        }

        public static function reachable_sql(): string {
            return 'is_active = 1';
        }
    }
}

namespace {
    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    use YangSheep\Cache\YSCacheAliases as Aliases;

    define( 'ABSPATH', __DIR__ . '/' );
    require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
    require dirname( __DIR__ ) . '/src/YSCacheAliases.php';

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
        }
    }

    class WP_Post {
        public function __construct( public int $ID, public string $post_name, public string $post_type = 'post', public int $post_parent = 0,
            public string $post_date = '2026-09-30 08:05:07' ) {}
    }

    class WP_Term {
        public function __construct( public int $term_id, public string $slug, public string $taxonomy, public int $parent = 0 ) {}
    }

    class WP_User {
        public function __construct( public string $user_nicename ) {}
    }

    function get_queried_object() {
        return $GLOBALS['queried'] ?? null;
    }

    function get_page_uri( $post ) {
        $uri = $post->post_name;
        for ( $parent = $post->post_parent; $parent > 0; $parent = $GLOBALS['posts'][ $parent ]->post_parent ) {
            $uri = $GLOBALS['posts'][ $parent ]->post_name . '/' . $uri;
        }
        return $uri;
    }

    function is_post_type_hierarchical( string $type ): bool {
        return in_array( $type, [ 'page', 'guide' ], true );
    }

    function get_post_type_object( string $type ) {
        return (object) [ 'query_var' => in_array( $type, [ 'product', 'guide', 'doc' ], true ) ? $type : false ];
    }

    function get_taxonomy( string $taxonomy ) {
        return (object) [ 'name' => $taxonomy, 'query_var' => [ 'category' => 'category_name', 'post_tag' => 'tag', 'product_cat' => 'product_cat', 'doc_cat' => 'doc_cat' ][ $taxonomy ] ?? false ];
    }

    /** 已註冊的分類（含 Polylang 那種以分類記錄語言、查詢變數是 lang 的外掛）。 */
    function get_taxonomies( array $args = [], string $output = 'names' ): array {
        return array_map( 'get_taxonomy', [ 'category', 'post_tag', 'product_cat', 'doc_cat', 'private_tax' ] )
            + [ 'language' => (object) [ 'name' => 'language', 'query_var' => 'lang' ], 'post_format' => (object) [ 'name' => 'post_format', 'query_var' => 'post_format' ] ];
    }

    function get_post_types( array $args = [], string $output = 'names' ): array {
        return array_map( 'get_post_type_object', [ 'post', 'page', 'attachment', 'product', 'guide', 'doc' ] );
    }

    function get_object_taxonomies( string $type, string $output = 'names' ): array {
        $names = [ 'post' => [ 'category', 'post_tag' ], 'product' => [ 'product_cat' ], 'doc' => [ 'doc_cat', 'private_tax' ] ][ $type ] ?? [];
        return array_map( 'get_taxonomy', $names );
    }

    function get_the_terms( $post, string $taxonomy ) {
        $terms = array_values( array_filter( array_map( static fn ( int $id ) => $GLOBALS['terms'][ $id ], $GLOBALS['post_terms'][ $post->ID ] ?? [] ),
            static fn ( $term ) => $term->taxonomy === $taxonomy ) );
        return $terms === [] ? false : $terms;
    }

    function get_ancestors( int $id, string $taxonomy, string $type ): array {
        $ancestors = [];
        for ( $parent = $GLOBALS['terms'][ $id ]->parent; $parent > 0; $parent = $GLOBALS['terms'][ $parent ]->parent ) {
            $ancestors[] = $parent;
        }
        return $ancestors;
    }

    function get_term( int $id, string $taxonomy ) {
        return $GLOBALS['terms'][ $id ] ?? null;
    }

    /** TranslatePress 的語言前綴（$GLOBALS['language_prefix']，例如 /de）與 home_url() 篩選器相同，加在固定網址前面。 */
    function get_permalink( $post ): string {
        return 'https://store.example.test' . ( $GLOBALS['language_prefix'] ?? '' ) . '/' . ( $post->post_type === 'attachment' && $post->post_parent === 31 ? 'guides/' : '' ) . get_page_uri( $post ) . '/';
    }

    function wp_parse_url( string $url, int $component = -1 ) {
        return parse_url( $url, $component );
    }

    function get_option( string $name ) {
        return $GLOBALS['options'][ $name ] ?? false;
    }

    function is_date(): bool {
        return ! empty( $GLOBALS['is_date'] );
    }

    function apply_filters( string $hook, $value, ...$args ) {
        return isset( $GLOBALS['filters'][ $hook ] ) ? ( $GLOBALS['filters'][ $hook ] )( $value, ...$args ) : $value;
    }

    function wp_unslash( $value ) {
        return is_string( $value ) ? stripslashes( $value ) : $value;
    }

    /** 留言數：每篇文章的留言列表（parent 0 是最上層），只回傳筆數。 */
    function get_comments( array $args ): int {
        $comments = $GLOBALS['comments'][ $args['post_id'] ] ?? [];
        return count( isset( $args['parent'] ) ? array_filter( $comments, static fn ( int $parent ) => $parent === $args['parent'] ) : $comments );
    }

    /** 簡化的 sanitize_title()：小寫、UTF-8 位元組編碼成小寫十六進位、去掉其他標點、空白換成連字號（保留已編碼的位元組）。 */
    function sanitize_title( string $title ): string {
        $title = (string) preg_replace_callback( '~[\x80-\xff]~', static fn ( array $byte ): string => '%' . bin2hex( $byte[0] ), strtolower( $title ) );
        $title = (string) preg_replace( '~[^%a-z0-9 _-]~', '', $title );
        return trim( (string) preg_replace( '~[\s-]+~', '-', $title ), '-' );
    }

    // YS CART 分類頁以完整的值查詢可直達的分類（MySQL 不分大小寫、忽略結尾空白）。
    $GLOBALS['wpdb'] = new class() {
        public function prepare( string $sql, ...$args ): array {
            return $args;
        }

        public function get_var( array $args ) {
            foreach ( $GLOBALS['ys_categories'] as $row ) {
                if ( $row['is_active'] && strcasecmp( rtrim( $row['slug'] ), rtrim( (string) $args[0] ) ) === 0 ) {
                    return $row['slug'];
                }
            }
            return null;
        }
    };
    $GLOBALS['wp_rewrite'] = (object) [ 'pagination_base' => 'page', 'endpoints' => [ [ 1, 'print', 'print' ] ] ];
    $GLOBALS['ys_products'] = [ 1 => [ 'slug' => 'abc-soap', 'status' => 'publish' ], 2 => [ 'slug' => '%e6%89%8b%e5%b7%a5%e7%9a%82', 'status' => 'publish' ] ];
    $GLOBALS['ys_categories'] = [ [ 'slug' => 'soap-cat', 'is_active' => 1 ], [ 'slug' => '%e6%89%8b', 'is_active' => 1 ] ];
    $GLOBALS['posts'] = [
        10 => new WP_Post( 10, 'hello-world' ),
        20 => new WP_Post( 20, 'parent', 'page' ),
        21 => new WP_Post( 21, 'child', 'page', 20 ),
        22 => new WP_Post( 22, '%e9%97%9c%e6%96%bc', 'page' ),
        23 => new WP_Post( 23, '%e5%ad%90%e9%a0%81', 'page', 22 ),
        30 => new WP_Post( 30, 'a', 'guide' ),
        31 => new WP_Post( 31, 'b', 'guide', 30 ),
    ];
    $GLOBALS['terms'] = [
        1 => new WP_Term( 1, 'uncategorized', 'category' ),
        2 => new WP_Term( 2, 'parent', 'category' ),
        3 => new WP_Term( 3, 'child', 'category', 2 ),
        4 => new WP_Term( 4, 'news', 'post_tag' ),
        5 => new WP_Term( 5, 'x', 'private_tax' ),
        6 => new WP_Term( 6, '%e7%89%b9%e6%83%a0', 'product_cat' ),
        7 => new WP_Term( 7, '%e4%bb%bb2%e4%bb%b6', 'product_cat', 6 ),
        8 => new WP_Term( 8, 'setup', 'doc_cat' ),
    ];
    $GLOBALS['post_terms'] = [ 10 => [ 1, 3 ], 40 => [ 7 ], 50 => [ 8, 5 ] ];
    $GLOBALS['options'] = [ 'comments_per_page' => 2 ];
    $GLOBALS['comments'] = [ 10 => [ 0, 0, 0, 7, 7 ] ];
    $hello = $GLOBALS['posts'][10];
    $child = $GLOBALS['posts'][21];
    $category = $GLOBALS['terms'][1];
    $childCategory = $GLOBALS['terms'][3];
    $shop = new WP_Post( 5, 'shop', 'page' );
    $chinesePost = new WP_Post( 11, '%e6%89%8b%e5%b7%a5%e7%9a%82' );
    $product = new WP_Post( 40, '%e8%96%b0%e8%a1%a3%e8%8d%89', 'product' );
    $doc = new WP_Post( 50, 'install', 'doc' );

    $check = static function ( $queried, array $vars, bool $expected, string $label, string $path = '/', string $rule = '', string $request = '', string $query = '' ): void {
        $GLOBALS['queried'] = $queried;
        $GLOBALS['wp'] = (object) [ 'query_vars' => $vars, 'matched_rule' => $rule, 'request' => $request, 'matched_query' => $query ];
        expect_same( $expected, Aliases::isAlias( $path ), ( $expected ? 'Refuse the alias: ' : 'Store the address: ' ) . $label );
    };

    // 文章、頁面與自訂文章類型。
    $check( $hello, [ 'name' => 'hello-world', 'page' => '' ], false, 'a post at its permalink' );
    $check( $hello, [ 'name' => 'hello-world', 'amp' => '' ], false, 'an endpoint another plugin adds' );
    $check( $hello, [ 'name' => 'hello-world!' ], true, 'punctuation that the query drops (decoded by PATH_INFO)' );
    $check( $hello, [ 'name' => 'hello-world%21' ], true, 'encoded punctuation as an ordinary server passes it' );
    $check( $hello, [ 'name' => 'hello world' ], true, 'a plus sign or space in the slug' );
    $check( $hello, [ 'name' => "hello-world\\'" ], true, 'a quote that WordPress escapes' );
    // 非英文 slug：一般伺服器上查詢變數是網址的百分比編碼原樣（大小寫依訪客），PATH_INFO 下是解碼後的文字，都是正式網址。
    foreach ( [ '%e6%89%8b%e5%b7%a5%e7%9a%82', '%E6%89%8B%E5%B7%A5%E7%9A%82', '手工皂' ] as $value ) {
        $check( $chinesePost, [ 'name' => $value ], false, 'a Chinese slug written as ' . $value );
    }
    $check( new WP_Post( 12, '%d0%bf%d1%80%d0%b8%d0%b2%d0%b5%d1%82' ), [ 'name' => 'ПРИВЕТ' ], true, 'uppercase non-ASCII letters' );
    $check( new WP_Post( 12, '%d0%bf%d1%80%d0%b8%d0%b2%d0%b5%d1%82' ), [ 'name' => '%D0%9F%D0%A0%D0%98%D0%92%D0%95%D0%A2' ], true, 'encoded uppercase non-ASCII letters' );
    // 舊版 WordPress 存下、含零寬字元或項目符號的 slug：固定網址就是它，照常寫入。
    $check( new WP_Post( 13, '%e6%89%8b%e5%b7%a5%e2%80%8b%e7%9a%82' ), [ 'name' => '%e6%89%8b%e5%b7%a5%e2%80%8b%e7%9a%82' ], false, 'a legacy slug with a zero-width space' );
    $check( new WP_Post( 13, '%e6%89%8b%e5%b7%a5%e2%80%8b%e7%9a%82' ), [ 'name' => "手工\u{200B}皂" ], false, 'a legacy slug with a zero-width space under PATH_INFO' );
    $check( new WP_Post( 14, 'gift%ef%bb%bf-box', 'page' ), [ 'pagename' => 'gift%EF%BB%BF-box' ], false, 'a legacy page slug with a BOM' );
    $check( $child, [ 'pagename' => 'parent/child' ], false, 'a child page' );
    $check( $child, [ 'pagename' => 'Parent/child' ], true, 'a child page with another letter case' );
    $check( $GLOBALS['posts'][23], [ 'pagename' => '%e9%97%9c%e6%96%bc/%e5%ad%90%e9%a0%81' ], false, 'a Chinese child page under a Chinese parent' );
    $check( $shop, [ 'pagename' => 'shop' ], false, 'the posts or shop page' );
    $check( $shop, [], false, 'the static front page' );
    $check( $product, [ 'product' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'name' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'post_type' => 'product' ], false, 'a WooCommerce product with a Chinese slug' );
    $check( $product, [ 'product' => 'x%e8%96%b0', 'name' => 'x%e8%96%b0', 'post_type' => 'product' ], true, 'another product slug' );
    $check( $GLOBALS['posts'][31], [ 'guide' => 'a/b', 'name' => 'a/b', 'post_type' => 'guide' ], false, 'a hierarchical custom post type' );
    $check( $GLOBALS['posts'][31], [ 'guide' => 'x/b', 'name' => 'x/b', 'post_type' => 'guide' ], true, 'a hierarchical custom post type under another parent' );
    // 數字型固定網址（/archives/%post_id%）：WP_Query 以 absint() 讀取，前置 0 也會顯示同一篇。
    $check( $hello, [ 'p' => '10' ], false, 'a numeric permalink' );
    $check( $hello, [ 'p' => '010' ], true, 'a numeric permalink with a leading zero' );
    $check( $shop, [ 'page_id' => 5, 'ys_ec_product_slug' => 'abc-soap' ], false, 'a page ID that a plugin sets for the page it renders' );
    // 附件：只接受它自己的固定網址（附件規則不檢查上層那一段；階層式文章類型底下的附件會把上層併進 name）。
    $image = new WP_Post( 60, 'my-image', 'attachment', 10 );
    $check( $image, [ 'attachment' => 'my-image' ], false, 'an attachment at its permalink', '/hello-world/my-image/' );
    $check( $image, [ 'attachment' => 'my-image' ], true, 'an attachment under any other parent', '/anything/my-image/' );
    $check( $image, [ 'pagename' => 'hello-world/my-image' ], false, 'an attachment found by its page path', '/hello-world/my-image/' );
    $check( new WP_Post( 61, 'guide-image', 'attachment', 31 ), [ 'guide' => 'a/b/guide-image', 'name' => 'a/b/guide-image', 'post_type' => 'guide' ], false,
        'an attachment under a hierarchical custom post type', '/guides/a/b/guide-image/' );
    // 單篇內容網址裡的分類段：必須是這篇內容的分類（WP_Query 查單篇內容時不看分類）。
    $check( $hello, [ 'category_name' => 'uncategorized', 'name' => 'hello-world' ], false, 'a %category% permalink with one of the post categories' );
    $check( $hello, [ 'category_name' => 'parent/child', 'name' => 'hello-world' ], false, 'a %category% permalink with the full category path' );
    $check( $hello, [ 'category_name' => 'news', 'name' => 'hello-world' ], true, 'a %category% permalink with a category the post does not have' );
    $check( $hello, [ 'category_name' => 'other/child', 'name' => 'hello-world' ], true, 'a %category% permalink with the wrong parent' );
    $check( $doc, [ 'doc_cat' => 'setup', 'doc' => 'install', 'name' => 'install' ], false, 'a custom post type permalink with its own term' );
    $check( $doc, [ 'doc_cat' => 'any-text-here', 'doc' => 'install', 'name' => 'install' ], true, 'a custom post type permalink with any text as its term' );
    $check( $doc, [ 'taxonomy' => 'private_tax', 'term' => 'x', 'doc' => 'install', 'name' => 'install' ], false, 'a term given as taxonomy and term' );
    $check( $doc, [ 'taxonomy' => 'private_tax', 'term' => 'y', 'doc' => 'install', 'name' => 'install' ], true, 'another term given as taxonomy and term' );
    $check( $product, [ 'product_cat' => '%e7%89%b9%e6%83%a0/%e4%bb%bb2%e4%bb%b6', 'product' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'name' => '%e8%96%b0%e8%a1%a3%e8%8d%89' ], false,
        'a product permalink with its Chinese category path' );
    // 日期型固定網址：年月日必須與發佈日期一致（補 0），沒補 0 的寫法清不到。
    $check( $hello, [ 'year' => '2026', 'monthnum' => '09', 'day' => '30', 'name' => 'hello-world' ], false, 'a date permalink' );
    $check( $hello, [ 'year' => '2026', 'monthnum' => '9', 'day' => '30', 'name' => 'hello-world' ], true, 'a date permalink without the zero' );
    $check( $hello, [ 'year' => '2026', 'monthnum' => '09', 'day' => '30', 'hour' => '08', 'minute' => '05', 'second' => '07', 'name' => 'hello-world' ], false, 'a date permalink with the time' );
    $check( new WP_Post( 41, 'event', 'product', 0, '2026-01-02 00:00:00' ), [ 'year' => '2026', 'monthnum' => '1', 'product' => 'event', 'name' => 'event' ], false,
        'a date in a custom post type permalink, which plugins write their own way' );

    // 留言分頁：只有開啟「分頁顯示留言」時才有；超過最後一頁不寫入。這篇有 3 則最上層留言、2 則回覆，每頁 2 則。
    // 關閉分頁留言時 WordPress 會把 comment-page-N 轉回文章網址；移除標準轉址的外掛（例如 Permalink Manager）下它是別名。
    $check( $hello, [ 'name' => 'hello-world', 'cpage' => '9' ], true, 'any comment page while paged comments are off', '/hello-world/comment-page-9/' );
    $check( $hello, [ 'name' => 'hello-world', 'cpage' => '1' ], true, 'comment page 1 while paged comments are off', '/hello-world/comment-page-1/' );
    $GLOBALS['options']['page_comments'] = '1';
    $check( $hello, [ 'name' => 'hello-world', 'cpage' => '3' ], false, 'comment page 3 of 5 comments', '/hello-world/comment-page-3/' );
    $check( $hello, [ 'name' => 'hello-world', 'cpage' => '3' ], false, 'comment page 3 without the trailing slash', '/hello-world/comment-page-3' );
    $check( $hello, [ 'name' => 'hello-world', 'cpage' => '4' ], true, 'a comment page past the last one', '/hello-world/comment-page-4/' );
    // TranslatePress SEO Pack 翻譯了留言分頁那一段：清除群組只會去掉 /comment-page-N，翻譯後的副本清不到，不寫入。
    $check( $hello, [ 'name' => 'hello-world', 'cpage' => '3' ], true, 'a comment page whose segment SEO Pack translated', '/de/hallo-welt/kommentar-seite-3/' );
    $check( $hello, [ 'name' => 'hello-world', 'cpage' => '3' ], false, 'a comment page with only a language prefix', '/de/hello-world/comment-page-3/' );
    $check( $hello, [ 'name' => 'hello-world', 'cpage' => '3' ], true, 'a comment page whose segment names another page', '/hello-world/comment-page-30/' );
    $GLOBALS['options']['thread_comments'] = '1';
    $check( $hello, [ 'name' => 'hello-world', 'cpage' => '2' ], false, 'comment page 2 of 3 threads', '/hello-world/comment-page-2/' );
    $check( $hello, [ 'name' => 'hello-world', 'cpage' => '3' ], true, 'a comment page past the last thread', '/hello-world/comment-page-3/' );
    unset( $GLOBALS['options']['page_comments'], $GLOBALS['options']['thread_comments'] );

    // 分類彙整。
    $check( $category, [ 'category_name' => 'uncategorized' ], false, 'a category archive' );
    foreach ( [ 'uncategorized%e2%80%8b', 'uncategorized%E2%80%91', 'uncategoriz' . "\u{00E9}" . 'd', "uncategorized\u{2011}", "uncategorized\u{200B}", 'un<x>categorized', 'Uncategorized' ] as $alias ) {
        $check( $category, [ 'category_name' => $alias ], true, 'a category slug WordPress normalizes: ' . rawurlencode( $alias ) );
    }
    $check( $childCategory, [ 'category_name' => 'parent/child' ], false, 'a child category under its parent' );
    $check( $childCategory, [ 'category_name' => 'parent/child/' ], false, 'a child category with a trailing slash in the variable' );
    $check( $childCategory, [ 'category_name' => 'child' ], false, 'a child category without its parent, which some plugins link' );
    $check( $childCategory, [ 'category_name' => 'anything/child' ], true, 'a child category under any other parent' );
    $check( $GLOBALS['terms'][7], [ 'product_cat' => '%e7%89%b9%e6%83%a0/%e4%bb%bb2%e4%bb%b6' ], false, 'a Chinese child product category under its Chinese parent' );
    $check( $GLOBALS['terms'][7], [ 'product_cat' => '%E7%89%B9%E6%83%A0/%E4%BB%BB2%E4%BB%B6' ], false, 'the same path with uppercase hex' );
    $check( $GLOBALS['terms'][7], [ 'product_cat' => 'x/%e4%bb%bb2%e4%bb%b6' ], true, 'a Chinese child product category under another parent' );
    $check( $GLOBALS['terms'][4], [ 'tag' => 'news' ], false, 'a tag archive' );
    $check( $GLOBALS['terms'][4], [ 'tag' => 'news,sports' ], true, 'several tags in one address' );
    $check( $GLOBALS['terms'][5], [ 'taxonomy' => 'private_tax', 'term' => 'x' ], false, 'a taxonomy without a query variable' );
    $check( $GLOBALS['terms'][5], [ 'taxonomy' => 'private_tax', 'term' => 'x!' ], true, 'a taxonomy without a query variable, with punctuation' );
    $check( $category, [ 'cat' => '1' ], false, 'a category found by its ID' );

    // 作者彙整。
    $check( new WP_User( 'demo_c5cf66b4' ), [ 'author_name' => 'demo_c5cf66b4' ], false, 'an author archive' );
    $check( new WP_User( 'demo_c5cf66b4' ), [ 'author_name' => 'demo_c5cf66b4%21' ], true, 'an author archive with punctuation' );
    $check( new WP_User( '%e5%b0%8f%e6%98%8e' ), [ 'author_name' => '%E5%B0%8F%E6%98%8E' ], false, 'a Chinese author name' );

    // 頁碼。
    $categoryRule = 'category/(.+?)/page/?([0-9]{1,})/?$';
    $check( $category, [ 'category_name' => 'uncategorized', 'paged' => '2' ], false, 'page 2 of a category', '/', $categoryRule, 'category/uncategorized/page/2' );
    $check( $category, [ 'category_name' => 'uncategorized', 'paged' => '2' ], true, 'page 2 without the slash', '/', $categoryRule, 'category/uncategorized/page2' );
    foreach ( [ '02', '0', '1', '0001' ] as $page ) {
        $check( $category, [ 'category_name' => 'uncategorized', 'paged' => $page ], true, 'page number ' . $page, '/', $categoryRule, 'category/uncategorized/page/' . $page );
    }
    $check( null, [ 'paged' => '2' ], false, 'page 2 of the blog', '/', 'page/?([0-9]{1,})/?$', 'page/2' );
    $check( null, [ 'paged' => '2' ], true, 'page 2 of the blog without the slash', '/', 'page/?([0-9]{1,})/?$', 'page2' );
    $check( null, [ 'paged' => '2' ], false, 'page 2 under a pagination rule of another plugin', '/', 'events/pagina/([0-9]+)/?$', 'events/pagina/2' );
    $check( null, [ 'paged' => [ '2' ] ], true, 'a page number that is not a single value' );
    $GLOBALS['options']['page_comments'] = '1';
    $check( $hello, [ 'name' => 'hello-world', 'cpage' => '1' ], false, 'comment page 1, which WordPress may link', '/hello-world/comment-page-1/' );
    $check( $hello, [ 'name' => 'hello-world', 'cpage' => '01' ], true, 'a comment page with a leading zero', '/hello-world/comment-page-01/' );
    // 留言分頁只屬於單篇內容：分類、日期彙整與首頁帶 comment-page-N 都顯示同一頁。
    $check( $category, [ 'category_name' => 'uncategorized', 'cpage' => '3' ], true, 'a comment page on a category archive' );
    $GLOBALS['is_date'] = true;
    $check( null, [ 'year' => '2026', 'monthnum' => '09', 'cpage' => '987654' ], true, 'a comment page on a date archive' );
    unset( $GLOBALS['options']['page_comments'], $GLOBALS['is_date'] );
    $check( $hello, [ 'name' => 'hello-world', 'page' => '02' ], true, 'a post page with a leading zero' );
    $check( $hello, [ 'name' => 'hello-world', 'page' => '/2' ], false, 'a post page from an older rewrite rule' );

    // 單篇文章不以 /page/N/ 分頁（WordPress 會轉回文章網址）；頁面的 /page/N/ 由自訂迴圈使用，照常寫入。
    $check( $hello, [ 'name' => 'hello-world', 'paged' => '5' ], true, 'page 5 of a single post', '/', '(.?.+?)/page/?([0-9]{1,})/?$', 'hello-world/page/5' );
    $check( $child, [ 'pagename' => 'parent/child', 'paged' => '5' ], false, 'page 5 of a page with its own loop', '/', '(.?.+?)/page/?([0-9]{1,})/?$', 'parent/child/page/5' );
    $check( $GLOBALS['posts'][31], [ 'guide' => 'a/b', 'name' => 'a/b', 'post_type' => 'guide', 'paged' => '2' ], false, 'page 2 of a custom post type, which forums use' );

    // 外掛的端點：端點本身照常寫入，端點後面帶值（/print/任何字/）不寫入，除非外掛以篩選器放行。
    $check( $hello, [ 'name' => 'hello-world', 'print' => '' ], false, 'an endpoint without a value' );
    $check( $hello, [ 'name' => 'hello-world', 'print' => 'a/b/c' ], true, 'any text after an endpoint' );
    $GLOBALS['filters']['ys_cache_endpoint_value_allowed'] = static fn ( $allowed, $name, $value ) => $name === 'print' && $value === 'large';
    $check( $hello, [ 'name' => 'hello-world', 'print' => 'large' ], false, 'an endpoint value a plugin allows' );
    unset( $GLOBALS['filters'] );

    // 固定網址結構含 .（/%postname%.html）：WordPress 的規則沒有跳脫 .，網址必須以文章的固定網址開頭。
    $GLOBALS['options']['permalink_structure'] = '/%postname%.html';
    $dotted = new WP_Post( 70, 'hello-dot' );
    $GLOBALS['posts'][70] = $dotted;
    $check( $dotted, [ 'name' => 'hello-dot' ], true, 'a dotted permalink written with another character', '/hello-dotxhtml' );
    unset( $GLOBALS['options']['permalink_structure'] );

    // 日期彙整：get_month_link()、get_day_link() 一律補 0。
    $GLOBALS['is_date'] = true;
    $check( null, [ 'year' => '2026', 'monthnum' => '09', 'day' => '30' ], false, 'a day archive' );
    $check( null, [ 'year' => '2026', 'monthnum' => '9', 'day' => '30' ], true, 'a day archive without the zero' );
    $check( null, [ 'year' => '2026', 'monthnum' => '09', 'day' => '5' ], true, 'a day without the zero' );
    unset( $GLOBALS['is_date'] );

    // 文章格式：連結只用 /type/aside/，/type/post-format-aside/ 是別名（WordPress 在 request 篩選器把兩者都換成 post-format-aside）。
    $GLOBALS['terms'][9] = new WP_Term( 9, 'post-format-aside', 'post_format' );
    $check( $GLOBALS['terms'][9], [ 'post_format' => 'post-format-aside' ], false, 'a post format archive', '/', '', 'type/aside' );
    $check( $GLOBALS['terms'][9], [ 'post_format' => 'post-format-aside' ], true, 'a post format archive with the internal slug', '/', '', 'type/post-format-aside' );

    // TranslatePress SEO Pack 翻譯了 slug：wp 階段的固定網址還是原文寫法，與 WordPress 實際解析的網址（改寫後的 REQUEST_URI）相同就照常寫入。
    $GLOBALS['language_prefix'] = '/de';
    $_SERVER['REQUEST_URI'] = '/de/hello-world/my-image/';
    $check( $image, [ 'attachment' => 'my-image' ], false, 'a translated attachment address that WordPress parsed as the original', '/de/hallo-welt/mein-bild/' );
    $_SERVER['REQUEST_URI'] = '/de/xyz/my-image/';
    $check( $image, [ 'attachment' => 'my-image' ], true, 'a translated attachment under another parent', '/de/xyz/mein-bild/' );
    unset( $_SERVER['REQUEST_URI'], $GLOBALS['language_prefix'] );

    // YS CART 的友善網址：YS CART 以原值查詢（一般伺服器上是百分比編碼），找到的商品或分類存的 slug 必須就是網址的寫法。
    $check( $shop, [ 'page_id' => 5, 'ys_ec_product_slug' => 'abc-soap' ], false, 'a YS CART product' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_product_slug' => 'abc-soap!' ], true, 'a YS CART product slug with punctuation' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_product_slug' => 'abc-soap ' ], true, 'a YS CART product slug with a trailing space' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_product_slug' => 'abc-so' . "\u{00E1}" . 'p' ], true, 'a YS CART product slug with an accent' );
    foreach ( [ '%e6%89%8b%e5%b7%a5%e7%9a%82', '%E6%89%8B%E5%B7%A5%E7%9A%82', '手工皂' ] as $value ) {
        $check( $shop, [ 'pagename' => 'shop', 'ys_ec_product_slug' => $value ], false, 'a YS CART product with a Chinese slug written as ' . $value );
    }
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_product_slug' => 'missing' ], true, 'a YS CART product that does not exist' );
    $check( $shop, [ 'page_id' => 5, 'ys_ec_category_slug' => 'soap-cat' ], false, 'a YS CART category' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_category_slug' => 'soap-cat!' ], true, 'a YS CART category slug with punctuation' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_category_slug' => '%e6%89%8b' ], false, 'a YS CART category with a Chinese slug, as an ordinary server passes it' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_category_slug' => '手' ], true, 'a decoded Chinese category that the YS CART list page cannot find' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_category_slug' => 'soap-cat', 'ys_ec_temperature_path' => 'frozen' ], true, 'a YS CART 3 temperature and category path, whose temperature only an add-on can verify' );

    // slug 或 ID 是 0：WordPress 當成沒有指定，改顯示首頁或文章列表（查詢物件是 null），不寫入；階層式分類只看最後一段。
    foreach ( [
        [ 'category_name' => '0' ], [ 'category_name' => 'aaa/0' ], [ 'category_name' => 'bbb/ccc/0/' ], [ 'product_cat' => 'zz-%e4%bb%bb%e6%84%8f/0' ],
        [ 'product_cat' => '0', 'paged' => '2' ], [ 'tag' => '0' ], [ 'post_format' => '0' ], [ 'product' => '0', 'name' => '0', 'post_type' => 'product' ],
        [ 'doc' => '0' ], [ 'p' => '0' ], [ 'p' => '000000' ], [ 'page_id' => '0' ], [ 'p' => 0 ], [ 'year' => '2026', 'p' => '000' ],
    ] as $vars ) {
        $check( null, $vars, true, 'a zero slug or ID ' . json_encode( $vars ) );
    }
    $check( $hello, [ 'p' => '0', 'name' => 'hello-world' ], true, 'post ID 0 in front of the real slug (/%post_id%/%postname%/)' );
    $GLOBALS['terms'][10] = new WP_Term( 10, '0-sugar', 'product_cat' );
    $check( $GLOBALS['terms'][10], [ 'product_cat' => '0-sugar' ], false, 'a category slug that starts with 0' );
    $check( $category, [ 'category_name' => 'uncategorized', 'lang' => 'en' ], false, 'a language that Polylang keeps as a taxonomy' );

    // 日期是 0 或超出範圍：WordPress 以 absint() 讀取，改顯示上一層彙整或首頁（/0000/ 是首頁，is_date() 也不成立）。
    foreach ( [
        [ 'year' => '0000' ], [ 'year' => '0000', 'monthnum' => '0' ], [ 'year' => '0000', 'monthnum' => '00', 'day' => '00' ], [ 'year' => '2026', 'monthnum' => '00' ],
        [ 'year' => '2026', 'monthnum' => '09', 'day' => '00' ], [ 'year' => '2026', 'monthnum' => '00', 'day' => '00' ], [ 'year' => '2026', 'monthnum' => '13' ],
        [ 'year' => '2026', 'monthnum' => '09', 'day' => '32' ], [ 'year' => '0000', 'paged' => '2' ], [ 'year' => [ '2026' ] ],
    ] as $vars ) {
        $check( null, $vars, true, 'a zero or out-of-range date ' . json_encode( $vars ) );
    }
    $GLOBALS['is_date'] = true;
    $check( null, [ 'year' => '2026', 'monthnum' => '12', 'day' => '31' ], false, 'the last day of a year' );
    $check( null, [ 'year' => '2026', 'monthnum' => '01' ], false, 'January' );
    unset( $GLOBALS['is_date'] );

    // 靜態首頁以自己的 slug 開啟：正式網址是 /（/page/N/、/comment-page-N/ 以 page_id 查詢），更新首頁時只清 / 群組，不寫入。
    $front = new WP_Post( 80, 'home', 'page' );
    $GLOBALS['options']['show_on_front'] = 'page';
    $GLOBALS['options']['page_on_front'] = '80';
    $check( $front, [], false, 'the static front page at its address' );
    $check( $front, [ 'paged' => '2' ], false, 'page 2 of the static front page', '/page/2/', 'page/?([0-9]{1,})/?$', 'page/2' );
    $check( $front, [ 'pagename' => 'home' ], true, 'the static front page by its slug, where a plugin removed the canonical redirect', '/home/' );
    $check( $front, [ 'pagename' => 'home', 'paged' => '5' ], true, 'a page of the static front page by its slug', '/home/page/5/', '(.?.+?)/page/?([0-9]{1,})/?$', 'home/page/5' );
    $GLOBALS['options']['page_comments'] = '1';
    $check( $front, [ 'page_id' => '80', 'cpage' => '1' ], false, 'comment page 1 of the static front page', '/comment-page-1/' );
    $check( $front, [ 'pagename' => 'home', 'cpage' => '1' ], true, 'a comment page of the static front page by its slug', '/home/comment-page-1/' );
    unset( $GLOBALS['options']['page_comments'] );
    $check( $child, [ 'pagename' => 'parent/child' ], false, 'another page while a static front page is set' );
    $GLOBALS['options']['page_on_front'] = '5';
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_product_slug' => 'abc-soap' ], false, 'a YS CART product when the shop page is the front page' );
    $check( $shop, [ 'pagename' => 'shop' ], true, 'the shop page by its slug when it is the front page' );
    unset( $GLOBALS['options']['show_on_front'], $GLOBALS['options']['page_on_front'] );

    // AMP 這類外掛在 request 篩選器把空的端點值改成 1：以 WordPress 從網址解析出的值（matched_query）判斷，/hello-world/amp/ 照常寫入。
    $GLOBALS['wp_rewrite']->endpoints[] = [ 1, 'amp', 'amp' ];
    $ampRule = '([^/]+)/amp(/(.*))?/?$';
    $check( $hello, [ 'name' => 'hello-world', 'amp' => 1 ], false, 'an endpoint whose empty value a plugin turns into 1', '/hello-world/amp/', $ampRule, 'hello-world/amp', 'name=hello-world&amp=' );
    $check( $hello, [ 'name' => 'hello-world', 'amp' => 1 ], true, 'text after an endpoint that a plugin turns into 1', '/hello-world/amp/x/', $ampRule, 'hello-world/amp/x', 'name=hello-world&amp=x' );
    $check( $hello, [ 'name' => 'hello-world', 'amp' => 'amp' ], true, 'the endpoint name repeated after the endpoint', '/hello-world/amp/amp/', $ampRule, 'hello-world/amp/amp', 'name=hello-world&amp=amp' );
    array_pop( $GLOBALS['wp_rewrite']->endpoints );

    // 端點沒有註冊查詢變數（add_rewrite_endpoint 第三個參數是 false）：值不進查詢變數，規則的查詢字串是「&=值」。
    $GLOBALS['wp_rewrite']->endpoints[] = [ 1, 'share', false ];
    $shareRule = '([^/]+)/share(/(.*))?/?$';
    $check( $hello, [ 'name' => 'hello-world' ], false, 'an endpoint without a query variable or a value', '/hello-world/share/', $shareRule, 'hello-world/share', 'name=hello-world&=' );
    $check( $hello, [ 'name' => 'hello-world' ], true, 'any text after an endpoint without a query variable', '/hello-world/share/x/', $shareRule, 'hello-world/share/x', 'name=hello-world&=x' );
    $check( $hello, [ 'name' => 'hello-world' ], false, 'a rule of no endpoint', '/hello-world/', '([^/]+)(?:/([0-9]+))?/?$', 'hello-world', 'name=hello-world&page=' );
    $GLOBALS['filters']['ys_cache_endpoint_value_allowed'] = static fn ( $allowed, $name, $value ) => $name === 'share' && $value === 'x';
    $check( $hello, [ 'name' => 'hello-world' ], false, 'an endpoint value a plugin allows without a query variable', '/hello-world/share/x/', $shareRule, 'hello-world/share/x', 'name=hello-world&=x' );
    unset( $GLOBALS['filters'] );
    array_pop( $GLOBALS['wp_rewrite']->endpoints );

    $GLOBALS['wp'] = null;
    expect_same( false, Aliases::isAlias( '/' ), 'Without a parsed request there is nothing to compare' );

    echo "Writer alias checks passed.\n";
}
