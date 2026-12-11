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

namespace YangSheep\Cache {
    /** 測試替身：TranslatePress 各語言的網址（$GLOBALS['translated_urls']，以原網址為鍵）。 */
    final class YSCacheIntegrations {
        public static function translatedUrls( array $urls ): array {
            return array_intersect_key( $GLOBALS['translated_urls'] ?? [], array_flip( array_filter( $urls, 'is_string' ) ) );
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

    class WP_Post_Type {
        public function __construct( public string $name ) {}
    }

    function get_queried_object() {
        return $GLOBALS['queried'] ?? null;
    }

    function get_post( $id ) {
        return $GLOBALS['posts'][ (int) $id ] ?? null;
    }

    function get_post_ancestors( $post ): array {
        $ancestors = [];
        for ( $parent = $post->post_parent; $parent > 0; $parent = $GLOBALS['posts'][ $parent ]->post_parent ) {
            $ancestors[] = $parent;
        }
        return $ancestors;
    }

    /** 與 WordPress 相同，結果經過 get_page_uri 篩選器（TranslatePress 舊版 SEO Pack 以它依語言回傳翻譯 slug）。 */
    function get_page_uri( $post ) {
        $uri = $post->post_name;
        foreach ( get_post_ancestors( $post ) as $parent ) {
            $uri = $GLOBALS['posts'][ $parent ]->post_name . '/' . $uri;
        }
        return apply_filters( 'get_page_uri', $uri, $post );
    }

    function is_front_page(): bool {
        return ! empty( $GLOBALS['is_front_page'] );
    }

    function is_author(): bool {
        return ! empty( $GLOBALS['is_author'] );
    }

    function is_singular(): bool {
        return ! empty( $GLOBALS['is_singular'] );
    }

    function is_post_type_hierarchical( string $type ): bool {
        return in_array( $type, [ 'page', 'guide' ], true );
    }

    function get_post_type_object( string $type ) {
        return (object) [ 'query_var' => in_array( $type, [ 'product', 'guide', 'doc' ], true ) ? $type : false ];
    }

    /** genre 以另一個查詢變數（genre_q）註冊，private_tax 與 shelf 沒有查詢變數（shelf 前台可查詢）。 */
    function get_taxonomy( string $taxonomy ) {
        $var = [ 'category' => 'category_name', 'post_tag' => 'tag', 'product_cat' => 'product_cat', 'doc_cat' => 'doc_cat', 'post_format' => 'post_format', 'genre' => 'genre_q' ][ $taxonomy ] ?? false;
        return (object) [ 'name' => $taxonomy, 'query_var' => $var, 'rewrite' => $var === false ? false : [ 'slug' => $taxonomy ] ];
    }

    /** 前台可查詢的分類：private_tax 不公開。 */
    function is_taxonomy_viewable( $taxonomy ): bool {
        return ( is_object( $taxonomy ) ? $taxonomy->name : $taxonomy ) !== 'private_tax';
    }

    /** 已註冊的分類（含 Polylang 那種以分類記錄語言、查詢變數是 lang 的外掛）。 */
    function get_taxonomies( array $args = [], string $output = 'names' ): array {
        return array_map( 'get_taxonomy', [ 'category', 'post_tag', 'product_cat', 'doc_cat', 'private_tax', 'genre', 'shelf' ] )
            + [ 'language' => (object) [ 'name' => 'language', 'query_var' => 'lang', 'rewrite' => false ],
                'post_format' => (object) [ 'name' => 'post_format', 'query_var' => 'post_format', 'rewrite' => [ 'slug' => 'type' ] ] ];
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

    /** 與 WordPress 相同，以 slug 查詢時先清理（小寫、百分比編碼）再比對存的 slug。 */
    function get_term_by( string $field, $value, string $taxonomy ) {
        foreach ( $GLOBALS['terms'] as $term ) {
            if ( $field === 'slug' && $term->taxonomy === $taxonomy && rawurldecode( $term->slug ) === mb_strtolower( rawurldecode( (string) $value ) ) ) {
                return $term;
            }
        }
        return false;
    }

    /** 分類 meta（$GLOBALS['term_meta'][分類 ID][meta key]），例如舊版 SEO Pack 存的譯名。 */
    function get_term_meta( int $term_id, string $key = '', bool $single = false ) {
        return $GLOBALS['term_meta'][ $term_id ][ $key ] ?? ( $single ? '' : [] );
    }

    /**
     * TranslatePress 的語言前綴（$GLOBALS['language_prefix']，例如 /de）與 home_url() 篩選器相同，加在固定網址前面。
     * 與 WordPress 相同，靜態首頁的固定網址是首頁網址；$GLOBALS['permalinks'] 模擬外掛改過的固定網址（Polylang、.html 外掛）。
     */
    function get_permalink( $post ): string {
        if ( isset( $GLOBALS['permalinks'][ $post->ID ] ) ) {
            return $GLOBALS['permalinks'][ $post->ID ];
        }
        $home = 'https://store.example.test' . ( $GLOBALS['language_prefix'] ?? '' ) . '/';
        if ( ( $GLOBALS['options']['show_on_front'] ?? '' ) === 'page' && (int) ( $GLOBALS['options']['page_on_front'] ?? 0 ) === $post->ID ) {
            return $home;
        }
        return $home . ( $post->post_type === 'attachment' && $post->post_parent === 31 ? 'guides/' : '' ) . get_page_uri( $post ) . '/';
    }

    function wp_parse_url( string $url, int $component = -1 ) {
        return parse_url( $url, $component );
    }

    /**
     * 彙整的正式網址：分類是 /<分類法>/<slug>/，作者是 /author/<nicename>/，商品彙整是 /shop/。$GLOBALS['term_links'] 模擬外掛改過的
     * 分類連結（Custom Post Type Permalinks 的 /novels/<分類>/<上層>/<項目>/）。
     */
    function get_term_link( $term ) {
        return $GLOBALS['term_links'][ $term->term_id ] ?? 'https://store.example.test/' . $term->taxonomy . '/' . $term->slug . '/';
    }

    function get_author_posts_url( int $id, string $nicename = '' ): string {
        return 'https://store.example.test/author/' . $nicename . '/';
    }

    function get_post_type_archive_link( string $type ) {
        return 'https://store.example.test/' . ( $type === 'product' ? 'shop' : $type ) . '/';
    }

    function get_year_link( $year ): string {
        return sprintf( 'https://store.example.test/%04d/', $year );
    }

    function get_month_link( $year, $month ): string {
        return sprintf( 'https://store.example.test/%04d/%02d/', $year, $month );
    }

    function get_day_link( $year, $month, $day ): string {
        return sprintf( 'https://store.example.test/%04d/%02d/%02d/', $year, $month, $day );
    }

    function get_option( string $name ) {
        return $GLOBALS['options'][ $name ] ?? false;
    }

    function is_date(): bool {
        return ! empty( $GLOBALS['is_date'] );
    }

    function is_home(): bool {
        return ! empty( $GLOBALS['is_home'] );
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

    /** 簡化的 sanitize_title_with_dashes()：save 情境另外刪掉零寬空白與軟連字號（query 情境保留）。 */
    function sanitize_title_with_dashes( string $title, string $raw = '', string $context = 'display' ): string {
        $title = sanitize_title( $title );
        return $context === 'save' ? str_replace( [ '%e2%80%8b', '%c2%ad' ], '', $title ) : $title;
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
        91 => new WP_Term( 91, 'romance', 'genre' ),
        92 => new WP_Term( 92, 'slow-burn', 'genre', 91 ),
        93 => new WP_Term( 93, 'nq1', 'shelf' ),
        94 => new WP_Term( 94, 'nq1c', 'shelf', 93 ),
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

    // 沒有指定規則時視為有規則比對到（真實的請求都是如此）；'NONE' 代表沒有任何規則比對到（首頁，或查詢變數來自 request 篩選器）。
    // $recorded 是 parse_request 一開始（request 篩選器之後）的查詢變數；沒有指定時與最後的查詢變數相同（沒有外掛在 parse_request 改值）。
    $check = static function ( $queried, array $vars, bool $expected, string $label, string $path = '/', string $rule = '', string $request = '', string $query = '', ?array $recorded = null ): void {
        $GLOBALS['queried'] = $queried;
        $GLOBALS['wp'] = (object) [ 'query_vars' => $vars, 'matched_rule' => $rule === 'NONE' ? '' : ( $rule === '' ? 'test-rule' : $rule ),
            'request' => $request, 'matched_query' => $query, 'public_query_vars' => $GLOBALS['public_query_vars'] ?? null ];
        Aliases::recordRequest( (object) [ 'query_vars' => $recorded ?? $vars ] );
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
    // 舊版 SEO Pack 在 request 篩選器把翻譯過的分類段換回原文：以換回的值檢查，不看 matched_query。
    $check( $hello, [ 'category_name' => 'parent/child', 'name' => 'hello-world' ], false, 'a translated category segment that the request filter maps back',
        '/de/eltern/kind/hello-world/', '(.+?)/([^/]+)(?:/([0-9]+))?/?$', 'eltern/kind/hello-world', 'category_name=eltern%2Fkind&name=hello-world&page=' );
    $check( $doc, [ 'doc_cat' => 'setup', 'doc' => 'install', 'name' => 'install' ], false, 'a custom post type permalink with its own term' );
    $check( $doc, [ 'doc_cat' => 'any-text-here', 'doc' => 'install', 'name' => 'install' ], true, 'a custom post type permalink with any text as its term' );
    $check( $doc, [ 'taxonomy' => 'private_tax', 'term' => 'x', 'doc' => 'install', 'name' => 'install' ], false, 'a term given as taxonomy and term' );
    $check( $doc, [ 'taxonomy' => 'private_tax', 'term' => 'y', 'doc' => 'install', 'name' => 'install' ], true, 'another term given as taxonomy and term' );
    // 不公開查詢的分類段：WordPress 丟掉規則取出的值（查詢變數，或 taxonomy／term），改從 matched_query 檢查。
    $docRule = 'docs/(.+?)/([^/]+)/?$';
    $check( $doc, [ 'doc' => 'install', 'name' => 'install' ], false, 'a permalink with its term of a taxonomy that is not publicly queryable',
        '/docs/x/install/', $docRule, '', 'private_tax=x&doc=install' );
    $check( $doc, [ 'doc' => 'install', 'name' => 'install' ], true, 'any text as the term of a taxonomy that is not publicly queryable',
        '/docs/zzz/install/', $docRule, '', 'private_tax=zzz&doc=install' );
    $check( $doc, [ 'doc' => 'install', 'name' => 'install' ], true, 'any text as a dropped taxonomy and term pair',
        '/docs/zzz/install/', $docRule, '', 'taxonomy=private_tax&term=zzz&doc=install' );
    // 兩組以上的 taxonomy／term：同名變數後面覆蓋前面，查詢變數只剩最後一組；每一組都要檢查。
    $pairRule = 'widgets/([^/]+)/([^/]+)/([^/]+)/?$';
    $check( $doc, [ 'taxonomy' => 'private_tax', 'term' => 'x', 'doc' => 'install', 'name' => 'install' ], false, 'two taxonomy and term pairs of its own terms',
        '/widgets/setup/x/install/', $pairRule, '', 'taxonomy=doc_cat&term=setup&taxonomy=private_tax&term=x&doc=install' );
    $check( $doc, [ 'taxonomy' => 'private_tax', 'term' => 'x', 'doc' => 'install', 'name' => 'install' ], true, 'any text as the first of two taxonomy and term pairs',
        '/widgets/zzz/x/install/', $pairRule, '', 'taxonomy=doc_cat&term=zzz&taxonomy=private_tax&term=x&doc=install' );
    $check( $doc, [ 'doc' => 'install', 'name' => 'install' ], true, 'any text as the first of two dropped taxonomy and term pairs',
        '/widgets/zzz/x/install/', $pairRule, '', 'taxonomy=doc_cat&term=zzz&taxonomy=private_tax&term=x&doc=install' );
    $check( $product, [ 'product_cat' => '%e7%89%b9%e6%83%a0/%e4%bb%bb2%e4%bb%b6', 'product' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'name' => '%e8%96%b0%e8%a1%a3%e8%8d%89' ], false,
        'a product permalink with its Chinese category path' );
    // 日期型固定網址：年月日必須與發佈日期一致（補 0），沒補 0 的寫法清不到。只看單篇渲染。
    $GLOBALS['is_singular'] = true;
    $check( $hello, [ 'year' => '2026', 'monthnum' => '09', 'day' => '30', 'name' => 'hello-world' ], false, 'a date permalink' );
    $check( $hello, [ 'year' => '2026', 'monthnum' => '9', 'day' => '30', 'name' => 'hello-world' ], true, 'a date permalink without the zero' );
    $check( $hello, [ 'year' => '2026', 'monthnum' => '09', 'day' => '30', 'hour' => '08', 'minute' => '05', 'second' => '07', 'name' => 'hello-world' ], false, 'a date permalink with the time' );
    // 自訂文章類型的日期段由外掛產生：沒補 0 的寫法要就是它的固定網址（在清除群組裡）才寫入；Custom Post Type Permalinks 會補 0。
    $GLOBALS['permalinks'][41] = 'https://store.example.test/2026/1/event/';
    $check( new WP_Post( 41, 'event', 'product', 0, '2026-01-02 00:00:00' ), [ 'year' => '2026', 'monthnum' => '1', 'product' => 'event', 'name' => 'event' ], false,
        'a date in a custom post type permalink, which plugins write their own way', '/2026/1/event/' );
    $GLOBALS['permalinks'][41] = 'https://store.example.test/2026/01/event/';
    $check( new WP_Post( 41, 'event', 'product', 0, '2026-01-02 00:00:00' ), [ 'year' => '2026', 'monthnum' => '1', 'product' => 'event', 'name' => 'event' ], true,
        'a custom post type date without the zero when the permalink has it', '/2026/1/event/' );
    // 固定網址不補 0 時，補 0 的寫法雖然與發佈日期一致，卻不在固定網址的清除群組裡。
    $GLOBALS['permalinks'][41] = 'https://store.example.test/2026/1/event/';
    $check( new WP_Post( 41, 'event', 'product', 0, '2026-01-02 00:00:00' ), [ 'year' => '2026', 'monthnum' => '01', 'product' => 'event', 'name' => 'event' ], true,
        'a custom post type date with the zero when the permalink has none', '/2026/01/event/' );
    // 帶端點的寫法在固定網址的群組裡：有查詢變數的端點、沒有查詢變數的端點（比對到的是它的規則時）。
    $GLOBALS['wp_rewrite']->endpoints[] = [ 1, 'share', false ];
    $eventShareRule = '([0-9]{4})/([0-9]{1,2})/([^/]+)/share(/(.*))?/?$';
    $check( new WP_Post( 41, 'event', 'product', 0, '2026-01-02 00:00:00' ), [ 'year' => '2026', 'monthnum' => '1', 'product' => 'event', 'name' => 'event' ], false,
        'an endpoint without a query variable after a custom post type date permalink', '/2026/1/event/share/', $eventShareRule );
    $check( new WP_Post( 41, 'event', 'product', 0, '2026-01-02 00:00:00' ), [ 'year' => '2026', 'monthnum' => '1', 'product' => 'event', 'name' => 'event' ], true,
        'any text after that endpoint', '/2026/1/event/share/x/', $eventShareRule );
    // slug 剛好和沒有查詢變數的端點同名的內容：比對到的是它自己的規則，不是端點頁，照常寫入。
    $GLOBALS['permalinks'][42] = 'https://store.example.test/2026/1/share/';
    $check( new WP_Post( 42, 'share', 'product', 0, '2026-01-02 00:00:00' ), [ 'year' => '2026', 'monthnum' => '1', 'product' => 'share', 'name' => 'share' ], false,
        'a custom post type whose slug is the name of an endpoint without a query variable', '/2026/1/share/', '([0-9]{4})/([0-9]{1,2})/([^/]+)/?$' );
    $check( new WP_Post( 42, 'share', 'product', 0, '2026-01-02 00:00:00' ), [ 'year' => '2026', 'monthnum' => '1', 'product' => 'share', 'name' => 'share' ], false,
        'the endpoint page of content whose slug is the endpoint name', '/2026/1/share/share/', $eventShareRule );
    array_pop( $GLOBALS['wp_rewrite']->endpoints );
    $check( new WP_Post( 41, 'event', 'product', 0, '2026-01-02 00:00:00' ), [ 'year' => '2026', 'monthnum' => '1', 'product' => 'event', 'name' => 'event', 'print' => '' ], false,
        'an endpoint after a custom post type date permalink', '/2026/1/event/print/' );
    // 數字 slug 的內容：第 2 頁的群組是 /2026/1/24680，固定網址的群組是 /2026/1；去掉頁碼後就是固定網址，照常寫入。
    $GLOBALS['permalinks'][42] = 'https://store.example.test/2026/1/24680/';
    $numeric = new WP_Post( 42, '24680', 'product', 0, '2026-01-02 00:00:00' );
    $check( $numeric, [ 'year' => '2026', 'monthnum' => '1', 'product' => '24680', 'name' => '24680', 'page' => '2' ], false,
        'page 2 of a custom post type with a numeric slug', '/2026/1/24680/2/' );
    $check( $numeric, [ 'year' => '2026', 'monthnum' => '01', 'product' => '24680', 'name' => '24680', 'page' => '2' ], true,
        'page 2 of a numeric slug written with the zero the permalink does not have', '/2026/01/24680/2/' );
    unset( $GLOBALS['permalinks'] );
    $GLOBALS['is_singular'] = false;
    // WooCommerce 11 的商品彙整：查詢物件是商店頁，外掛加的日期彙整（/shop/2026/12/）與商店頁的發佈日期無關。
    $check( $shop, [ 'year' => '2026', 'monthnum' => '12', 'post_type' => 'product' ], false, 'a product date archive that WooCommerce 11 renders with the shop page',
        '/shop/2026/12/', 'shop/([0-9]{4})/([0-9]{1,2})/?$', '', 'year=2026&monthnum=12&post_type=product' );
    unset( $GLOBALS['is_singular'] );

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
    // Custom Post Type Permalinks 在 parse_request 把階層式分類縮成最後一段：以縮短前（parse_request 一開始）的完整路徑檢查。
    $check( $GLOBALS['terms'][7], [ 'product_cat' => '%e4%bb%bb2%e4%bb%b6' ], true, 'a wrong parent that a plugin cut from the query variable',
        '/product-category/wrong/%e4%bb%bb2%e4%bb%b6/', 'product-category/(.+?)/?$', '', 'product_cat=wrong%2F%e4%bb%bb2%e4%bb%b6', [ 'product_cat' => 'wrong/%e4%bb%bb2%e4%bb%b6' ] );
    $check( $GLOBALS['terms'][7], [ 'product_cat' => '%e4%bb%bb2%e4%bb%b6' ], false, 'the right parent that a plugin cut from the query variable',
        '/product-category/%e7%89%b9%e6%83%a0/%e4%bb%bb2%e4%bb%b6/', 'product-category/(.+?)/?$', '', 'product_cat=%e7%89%b9%e6%83%a0%2F%e4%bb%bb2%e4%bb%b6',
        [ 'product_cat' => '%e7%89%b9%e6%83%a0/%e4%bb%bb2%e4%bb%b6' ] );
    // request 篩選器正當地改過的值以改過的為準，不看 matched_query：舊版 SEO Pack 把翻譯過的分類 slug 換回原文，
    // Permalink Manager 以自訂網址指定分類（網址剛好被分類規則比對到時，matched_query 是網址裡的整段路徑）。
    $check( $childCategory, [ 'category_name' => 'parent/child' ], false, 'a translated category path that the request filter maps back',
        '/de/kategorie/eltern/kind/', 'kategorie/(.+?)/?$', 'kategorie/eltern/kind', 'category_name=eltern%2Fkind' );
    $check( $childCategory, [ 'category_name' => 'child' ], false, 'a custom term address that a request filter routes',
        '/category/topics/child/', 'category/(.+?)/?$', 'category/topics/child', 'category_name=topics%2Fchild' );
    $check( $childCategory, [ 'category_name' => 'child' ], false, 'a child category when nothing was recorded at parse_request',
        '/category/wrong/child/', 'category/(.+?)/?$', 'category/wrong/child', 'category_name=wrong%2Fchild', [] );
    // 開啟 TranslatePress「Load legacy SEO Pack」（trp_advanced_settings 的 load_legacy_seo_pack 是 yes）時，上面第一種寫法不寫入：改寫規則
    // 比對到譯名、request 篩選器才換回原文，清除時只算得出原文 slug 的語言網址，翻譯 slug 的副本清不到。譯名存在分類 meta
    // （人工翻譯 _trp_translated_slug_<語言>、自動翻譯 _trp_automatically_translated_slug_<語言>），語言是 TranslatePress 的 $TRP_LANGUAGE。
    $GLOBALS['options']['trp_advanced_settings'] = [ 'load_legacy_seo_pack' => 'yes' ];
    $GLOBALS['TRP_LANGUAGE'] = 'de_DE';
    $GLOBALS['term_meta'] = [ 1 => [ '_trp_translated_slug_de_DE' => 'unkategorisiert' ], 2 => [ '_trp_automatically_translated_slug_de_DE' => 'eltern' ],
        3 => [ '_trp_translated_slug_de_DE' => 'kind' ], 4 => [ '_trp_translated_slug_de_DE' => 'nachrichten' ], 5 => [ '_trp_translated_slug_de_DE' => 'ix' ] ];
    $check( $category, [ 'category_name' => 'uncategorized' ], true, 'a category slug that the legacy SEO Pack translated',
        '/de/category/unkategorisiert/', 'category/(.+?)/?$', 'category/unkategorisiert', 'category_name=unkategorisiert' );
    $check( $childCategory, [ 'category_name' => 'parent/child' ], true, 'a category path that the legacy SEO Pack translated',
        '/de/category/eltern/kind/', 'category/(.+?)/?$', 'category/eltern/kind', 'category_name=eltern%2Fkind' );
    $check( $childCategory, [ 'category_name' => 'parent/child' ], true, 'a category path that mixes original and translated segments',
        '/de/category/parent/kind/', 'category/(.+?)/?$', 'category/parent/kind', 'category_name=parent%2Fkind' );
    $check( $GLOBALS['terms'][4], [ 'tag' => 'news' ], true, 'a tag slug that the legacy SEO Pack translated', '/de/tag/nachrichten/', 'tag/([^/]+)/?$', 'tag/nachrichten', 'tag=nachrichten' );
    // 沒有查詢變數的分類（query_var 是 false）：規則寫成 taxonomy=X&term=$1，舊版 SEO Pack 一樣換回 term 的原文。
    $check( $GLOBALS['terms'][5], [ 'taxonomy' => 'private_tax', 'term' => 'x' ], true, 'a term of a taxonomy without a query variable that the legacy SEO Pack translated',
        '/de/private/ix/', 'private/([^/]+)/?$', 'private/ix', 'taxonomy=private_tax&term=ix' );
    $check( $GLOBALS['terms'][5], [ 'taxonomy' => 'private_tax', 'term' => 'x' ], false, 'the original term of a taxonomy without a query variable while the legacy SEO Pack is on',
        '/de/private/x/', 'private/([^/]+)/?$', 'private/x', 'taxonomy=private_tax&term=x' );
    // 不是舊版 SEO Pack 存的譯名就照常判斷：其他 request 篩選器改的值、Permalink Manager 的自訂網址（段數不同）、別的語言的譯名，
    // 以及 TranslatePress 沒有設定語言的請求。
    $check( $category, [ 'category_name' => 'uncategorized' ], false, 'a category value that another request filter renamed while the legacy SEO Pack is on',
        '/de/category/allgemein/', 'category/(.+?)/?$', 'category/allgemein', 'category_name=allgemein' );
    $check( $childCategory, [ 'category_name' => 'child' ], false, 'a custom term address that a request filter routes while the legacy SEO Pack is on',
        '/category/topics/child/', 'category/(.+?)/?$', 'category/topics/child', 'category_name=topics%2Fchild' );
    $GLOBALS['TRP_LANGUAGE'] = 'fr_FR';
    $check( $category, [ 'category_name' => 'uncategorized' ], false, 'a slug translated for another language while the legacy SEO Pack is on',
        '/fr/category/unkategorisiert/', 'category/(.+?)/?$', 'category/unkategorisiert', 'category_name=unkategorisiert' );
    unset( $GLOBALS['TRP_LANGUAGE'] );
    $check( $category, [ 'category_name' => 'uncategorized' ], false, 'a renamed value without a TranslatePress language while the legacy SEO Pack is on',
        '/de/category/unkategorisiert/', 'category/(.+?)/?$', 'category/unkategorisiert', 'category_name=unkategorisiert' );
    $GLOBALS['TRP_LANGUAGE'] = 'de_DE';
    // 原文寫法照常寫入；只差在編碼（一般伺服器上 matched_query 是再編碼一次的值，訪客寫成大寫十六進位、request 篩選器寫回存的小寫）、
    // 或記下之後才被外掛縮短（Custom Post Type Permalinks）的值都不是翻譯。
    $check( $category, [ 'category_name' => 'uncategorized' ], false, 'the original category slug under a language while the legacy SEO Pack is on',
        '/de/category/uncategorized/', 'category/(.+?)/?$', 'category/uncategorized', 'category_name=uncategorized' );
    $check( $GLOBALS['terms'][7], [ 'product_cat' => '%e7%89%b9%e6%83%a0/%e4%bb%bb2%e4%bb%b6' ], false, 'an original Chinese category path that differs only in hex case while the legacy SEO Pack is on',
        '/de/product-category/%e7%89%b9%e6%83%a0/%e4%bb%bb2%e4%bb%b6/', 'product-category/(.+?)/?$', '', 'product_cat=%25E7%2589%25B9%25E6%2583%25A0%2F%25E4%25BB%25BB2%25E4%25BB%25B6' );
    $check( $GLOBALS['terms'][7], [ 'product_cat' => '%e4%bb%bb2%e4%bb%b6' ], false, 'a category path that a plugin cut after parse_request while the legacy SEO Pack is on',
        '/de/product-category/%e7%89%b9%e6%83%a0/%e4%bb%bb2%e4%bb%b6/', 'product-category/(.+?)/?$', '', 'product_cat=%25e7%2589%25b9%25e6%2583%25a0%2F%25e4%25bb%25bb2%25e4%25bb%25b6',
        [ 'product_cat' => '%e7%89%b9%e6%83%a0/%e4%bb%bb2%e4%bb%b6' ] );
    // 沒有可比較的值時照常判斷：規則沒有從網址取出這個分類（request 篩選器自己指定），或 parse_request 沒有記下它。
    $check( $category, [ 'category_name' => 'uncategorized' ], false, 'a category that a request filter routes without a rewrite rule while the legacy SEO Pack is on',
        '/de/themen/', 'NONE', 'themen', '' );
    $check( $category, [ 'category_name' => 'uncategorized' ], false, 'a category archive when nothing was recorded at parse_request while the legacy SEO Pack is on',
        '/de/category/uncategorized/', 'category/(.+?)/?$', 'category/uncategorized', 'category_name=uncategorized', [] );
    $GLOBALS['options']['trp_advanced_settings'] = [ 'load_legacy_seo_pack' => 'no' ];
    $check( $category, [ 'category_name' => 'uncategorized' ], false, 'a translated category slug while the legacy SEO Pack is off',
        '/de/category/unkategorisiert/', 'category/(.+?)/?$', 'category/unkategorisiert', 'category_name=unkategorisiert' );
    // TP Developer 1.4.1 以前還沒有這個設定，載入的就是舊版 SEO Pack：舊版的 TRP_IN_SP_Slug_Manager 有 change_term_slug_var_in_request()。
    // 類別宣告在條件裡，執行到這裡才存在，前面的測試看不到它。
    if ( ! class_exists( 'TRP_IN_SP_Slug_Manager', false ) ) {
        class TRP_IN_SP_Slug_Manager {
            public function change_term_slug_var_in_request( $query_vars ) {
                return $query_vars;
            }
        }
    }
    unset( $GLOBALS['options']['trp_advanced_settings'] );
    $check( $category, [ 'category_name' => 'uncategorized' ], true, 'a translated category slug from a legacy SEO Pack that predates the setting',
        '/de/category/unkategorisiert/', 'category/(.+?)/?$', 'category/unkategorisiert', 'category_name=unkategorisiert' );
    $check( $category, [ 'category_name' => 'uncategorized' ], false, 'the original category slug from a legacy SEO Pack that predates the setting',
        '/de/category/uncategorized/', 'category/(.+?)/?$', 'category/uncategorized', 'category_name=uncategorized' );
    unset( $GLOBALS['options']['trp_advanced_settings'], $GLOBALS['TRP_LANGUAGE'], $GLOBALS['term_meta'] );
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

    // 固定網址含 .（/%postname%.html 結構，或替頁面、文章加上 .html 的外掛）：產生它的規則可能沒有跳脫 .，網址必須以固定網址開頭。
    $GLOBALS['options']['permalink_structure'] = '/%postname%.html';
    $dotted = new WP_Post( 70, 'hello-dot' );
    $GLOBALS['posts'][70] = $dotted;
    $GLOBALS['permalinks'][70] = 'https://store.example.test/hello-dot.html';
    $check( $dotted, [ 'name' => 'hello-dot' ], false, 'a dotted permalink', '/hello-dot.html' );
    $check( $dotted, [ 'name' => 'hello-dot', 'page' => '2' ], false, 'page 2 of a dotted permalink', '/hello-dot.html/2' );
    $check( $dotted, [ 'name' => 'hello-dot' ], true, 'a dotted permalink written with another character', '/hello-dotxhtml' );
    unset( $GLOBALS['options']['permalink_structure'] );
    // .html on PAGES 與 Permalink Manager：固定網址結構沒有 .，但外掛產生的正式網址有。
    $GLOBALS['permalinks'][20] = 'https://store.example.test/parent.html';
    $check( $GLOBALS['posts'][20], [ 'pagename' => 'parent' ], false, 'a page that a plugin gives a .html address', '/parent.html' );
    $check( $GLOBALS['posts'][20], [ 'pagename' => 'parent' ], true, 'that page written with another character', '/parentxhtml' );
    $GLOBALS['permalinks'][10] = 'https://store.example.test/hello-world.html';
    $check( $hello, [ 'name' => 'hello-world' ], false, 'a post with a custom .html address', '/hello-world.html' );
    $check( $hello, [ 'name' => 'hello-world.' ], true, 'a dot that WordPress turns into nothing', '/hello-world./' );
    unset( $GLOBALS['permalinks'] );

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
    // 規則從網址取出的是 aside（matched_query），request 篩選器才換成 post-format-aside：照常寫入。
    $check( $GLOBALS['terms'][9], [ 'post_format' => 'post-format-aside' ], false, 'a post format archive that the request filter renamed',
        '/type/aside/', 'type/([^/]+)/?$', 'type/aside', 'post_format=aside' );
    // 開啟舊版 SEO Pack 時也一樣：aside 換成 post-format-aside 是 WordPress 的改值，不是譯名。
    $GLOBALS['options']['trp_advanced_settings'] = [ 'load_legacy_seo_pack' => 'yes' ];
    $GLOBALS['TRP_LANGUAGE'] = 'de_DE';
    $check( $GLOBALS['terms'][9], [ 'post_format' => 'post-format-aside' ], false, 'a post format archive that the request filter renamed while the legacy SEO Pack is on',
        '/de/type/aside/', 'type/([^/]+)/?$', 'type/aside', 'post_format=aside' );
    unset( $GLOBALS['options']['trp_advanced_settings'], $GLOBALS['TRP_LANGUAGE'] );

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
    // name、attachment、author_name 是 0 時 WordPress 會照常查詢：標題是 0 的文章、檔名 0.jpg 的附件打得開，照常寫入。
    $zeroImage = new WP_Post( 62, '0', 'attachment', 10 );
    $GLOBALS['permalinks'][62] = 'https://store.example.test/hello-world/attachment/0/';
    $check( $zeroImage, [ 'attachment' => '0' ], false, 'an attachment whose slug is 0', '/hello-world/attachment/0/' );
    $zeroPost = new WP_Post( 63, '0' );
    $GLOBALS['post_terms'][63] = [ 1 ];
    $check( $zeroPost, [ 'category_name' => 'uncategorized', 'name' => '0' ], false, 'a post whose slug is 0 under /%category%/%postname%/' );
    $check( null, [ 'author_name' => '0' ], false, 'an author name 0, which WordPress answers with 404' );
    $check( null, [ 'guide' => 'a/0' ], false, 'a hierarchical custom post type path ending in 0, which WordPress looks up' );
    unset( $GLOBALS['permalinks'], $GLOBALS['post_terms'][63] );
    // WordPress 解析數字 slug 文章時把 page 設成整數 0（wp_resolve_numeric_slug_conflicts()）：這是文章的正式網址，照常寫入。
    $check( new WP_Post( 64, '2025' ), [ 'page' => 0, 'name' => '2025' ], false, 'a numeric slug that WordPress resolves with page set to the integer 0', '/2025/' );
    $check( new WP_Post( 65, '50', 'post', 0, '2026-12-02 08:00:00' ), [ 'page' => 0, 'name' => '50', 'year' => '2026', 'monthnum' => '12' ], false,
        'a numeric slug under /%year%/%monthnum%/%postname%/', '/2026/12/50/' );
    $check( $hello, [ 'name' => 'hello-world', 'page' => '0' ], true, 'a post page 0 written in the address', '/hello-world/0/' );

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
    // TranslatePress：德文首頁的正式網址是 /de/，以 slug 開啟（/de/home/）是別名。
    $GLOBALS['language_prefix'] = '/de';
    $check( $front, [ 'pagename' => 'home' ], true, 'the front page by its slug under a TranslatePress language', '/de/home/' );
    unset( $GLOBALS['language_prefix'] );
    // Polylang 預設設定（redirect_lang 關閉）：英文首頁的正式網址就是 /en/home-en/（get_permalink() 與清除都用它），照常寫入。
    $frontEn = new WP_Post( 81, 'home-en', 'page' );
    $GLOBALS['options']['page_on_front'] = '81';
    $GLOBALS['permalinks'][81] = 'https://store.example.test/en/home-en/';
    $check( $frontEn, [ 'pagename' => 'home-en', 'lang' => 'en' ], false, 'a Polylang front page translation at its own address', '/en/home-en/' );
    $check( $frontEn, [ 'pagename' => 'home-en', 'lang' => 'en', 'paged' => '2' ], false, 'page 2 of that front page', '/en/home-en/page/2/', '(.?.+?)/page/?([0-9]{1,})/?$', 'en/home-en/page/2' );
    $check( $frontEn, [ 'pagename' => 'home-en', 'lang' => 'en' ], true, 'that front page under another path', '/en/elsewhere/home-en/' );
    unset( $GLOBALS['permalinks'] );
    $GLOBALS['options']['page_on_front'] = '5';
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_product_slug' => 'abc-soap' ], false, 'a YS CART product when the shop page is the front page' );
    $check( $shop, [ 'pagename' => 'shop' ], true, 'the shop page by its slug when it is the front page', '/shop/' );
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
    // 停用外掛後殘留的端點規則：名稱已不是查詢變數（也不再註冊），WordPress 丟掉它照樣顯示文章。
    $staleRule = '([^/]+)/v7print(/(.*))?/?$';
    $check( $hello, [ 'name' => 'hello-world' ], true, 'text after an endpoint rule that a deactivated plugin left', '/hello-world/v7print/x/', $staleRule,
        'hello-world/v7print/x', 'name=hello-world&v7print=x' );
    $check( $hello, [ 'name' => 'hello-world' ], false, 'the endpoint itself of a rule that a deactivated plugin left', '/hello-world/v7print/', $staleRule,
        'hello-world/v7print', 'name=hello-world&v7print=' );
    // 端點另取查詢變數名稱，或沒有查詢變數（規則的查詢字串是「&=值」）。
    $check( $hello, [ 'name' => 'hello-world' ], true, 'text after a left endpoint rule with its own query variable name', '/hello-world/r13named/x/',
        '([^/]+)/r13named(/(.*))?/?$', 'hello-world/r13named/x', 'name=hello-world&r13named_view=x' );
    $check( $hello, [ 'name' => 'hello-world' ], true, 'text after a left endpoint rule without a query variable', '/hello-world/r13novar/x/',
        '([^/]+)/r13novar(/(.*))?/?$', 'hello-world/r13novar/x', 'name=hello-world&=x' );
    $check( $hello, [ 'name' => 'hello-world', 'print' => 'x' ], true, 'a registered endpoint keeps its own check', '/hello-world/print/x/',
        '([^/]+)/print(/(.*))?/?$', 'hello-world/print/x', 'name=hello-world&print=x' );
    $GLOBALS['filters']['ys_cache_endpoint_value_allowed'] = static fn ( $allowed, $name, $value ) => $name === 'share' && $value === 'x';
    $check( $hello, [ 'name' => 'hello-world' ], false, 'an endpoint value a plugin allows without a query variable', '/hello-world/share/x/', $shareRule, 'hello-world/share/x', 'name=hello-world&=x' );
    // 篩選器一律收到解碼後的文字：WordPress 把 matched_query 裡的值再編碼一次（中文值是雙重編碼）。
    $GLOBALS['filters']['ys_cache_endpoint_value_allowed'] = static fn ( $allowed, $name, $value ) => in_array( $name, [ 'share', 'print' ], true ) && $value === '大圖';
    $check( $hello, [ 'name' => 'hello-world' ], false, 'a Chinese endpoint value a plugin allows without a query variable', '/hello-world/share/%e5%a4%a7%e5%9c%96/', $shareRule,
        'hello-world/share/%e5%a4%a7%e5%9c%96', 'name=hello-world&=%25e5%25a4%25a7%25e5%259c%2596' );
    $check( $hello, [ 'name' => 'hello-world', 'print' => '%e5%a4%a7%e5%9c%96' ], false, 'a Chinese endpoint value a plugin allows', '/hello-world/print/%e5%a4%a7%e5%9c%96/',
        '([^/]+)/print(/(.*))?/?$', 'hello-world/print/%e5%a4%a7%e5%9c%96', 'name=hello-world&print=%25e5%25a4%25a7%25e5%259c%2596' );
    unset( $GLOBALS['filters'] );
    array_pop( $GLOBALS['wp_rewrite']->endpoints );

    // 規則取出的值被 WordPress 丟掉（不是公開查詢變數）：核心的 .*wp-register.php$、非公開卻有改寫規則的文章類型，任意寫法都顯示首頁。
    $GLOBALS['public_query_vars'] = [ 'p', 'page_id', 'name', 'pagename', 'page', 'paged', 'cpage', 'category_name', 'tag', 'lang', 'print', 'product', 'post_type' ];
    $GLOBALS['is_home'] = true;
    $check( null, [], true, 'the core wp-register rule with any text', '/aaa/bbb/wp-register0php/', '.*wp-register.php$', 'aaa/bbb/wp-register0php', 'register=true' );
    $check( null, [ 'page' => '' ], true, 'a non-public post type that still has rewrite rules', '/gspbstylebook/x/', 'gspbstylebook/([^/]+)(?:/([0-9]+))?/?$', 'gspbstylebook/x', 'gspbstylebook=x&page=' );
    $check( $hello, [ 'name' => 'hello-world', 'page' => '' ], false, 'a rule with only public variables', '/hello-world/', '([^/]+)(?:/([0-9]+))?/?$', 'hello-world', 'name=hello-world&page=' );
    // 首頁的其他寫法：只有頁碼的部落格首頁，網址必須是首頁本身或 /page/N/；查詢變數是 0 的首頁不寫入。
    $check( null, [], false, 'the blog front page', '/', 'NONE', '' );
    $check( null, [ 'paged' => '2' ], false, 'page 2 of the blog front page', '/page/2/', 'page/?([0-9]{1,})/?$', 'page/2' );
    $check( null, [], true, 'a rule of another plugin that drops the whole query', '/foo/bar/', 'foo/(.+)/?$', 'foo/bar', '' );
    $check( null, [ 'lang' => 'en' ], false, 'a Polylang language front page', '/en/', 'en/?$', 'en', 'lang=en' );
    $check( null, [ 'wc-api-version' => '1', 'wc-api-route' => '0' ], true, 'a WooCommerce API route of 0 that falls back to the front page', '/wc-api/v10/', 'wc-api/v([1-3]{1})/?$', 'wc-api/v10', 'wc-api-version=1&wc-api-route=0' );
    $check( null, [ 'paged' => 0 ], false, 'an integer 0 that WordPress or a plugin set is not a route value', '/', 'NONE', '' );
    $check( null, [ 'filter' => '0' ], false, 'a query-string value of 0 on the blog front page, which no rule took from the address', '/', 'NONE', '', '' );
    // 首頁上的端點本身（值是空的）照常快取，與其他端點相同；沒有查詢變數的端點也一樣。
    $check( null, [ 'print' => '' ], false, 'an endpoint of the front page', '/print/', 'print(/(.*))?/?$', 'print', 'print=' );
    $GLOBALS['wp_rewrite']->endpoints[] = [ 1, 'share', false ];
    $check( null, [], false, 'an endpoint of the front page without a query variable', '/share/', 'share(/(.*))?/?$', 'share', '=' );
    array_pop( $GLOBALS['wp_rewrite']->endpoints );
    unset( $GLOBALS['is_home'] );
    $GLOBALS['options']['show_on_front'] = 'page';
    $GLOBALS['options']['page_on_front'] = '80';
    $check( $front, [], false, 'the static front page at its address with no rule', '/', 'NONE', '' );
    $check( $front, [], true, 'the static front page under a rule that dropped the query', '/foo/bar/', 'foo/(.+)/?$', 'foo/bar', '' );
    $GLOBALS['options']['page_comments'] = '1';
    $check( $front, [ 'page_id' => '80', 'cpage' => '1' ], false, 'a comment page of the static front page', '/comment-page-1/', 'comment-page-([0-9]{1,})/?$', 'comment-page-1', 'page_id=80&cpage=1' );
    unset( $GLOBALS['options']['show_on_front'], $GLOBALS['options']['page_on_front'], $GLOBALS['options']['page_comments'], $GLOBALS['public_query_vars'] );
    // 外掛在查詢之後換成另一種內容：分類彙整的網址顯示 Elementor 到達頁（到達頁沒有這個分類）。
    $landing = new WP_Post( 77, 'promo-lp', 'e-landing-page' );
    $check( $landing, [ 'category_name' => 'promo-lp', 'paged' => '2' ], true, 'a category address that a plugin turned into a landing page', '/category/promo-lp/page/2/',
        'category/(.+?)/page/?([0-9]{1,})/?$', 'category/promo-lp/page/2' );
    $check( $landing, [ 'category_name' => 'promo-lp' ], true, 'that landing page without a page number', '/category/promo-lp/', 'category/(.+?)/?$', 'category/promo-lp' );
    // 在 %category% 結構下，到達頁自己的網址 /promo-lp/ 也被解析成 category_name，再由同一段程式救回：它是正式網址，照常寫入。
    $check( $landing, [ 'category_name' => 'promo-lp' ], false, 'a landing page at its own address under /%category%/%postname%/', '/promo-lp/', '(.+?)/?$', 'promo-lp', 'category_name=promo-lp' );
    // 沒有任何規則比對到、查詢變數來自 request 篩選器（Rank Math「移除商品前綴」只看最後一段）：網址必須在商品固定網址的群組裡。
    $productPath = '/%e8%96%b0%e8%a1%a3%e8%8d%89/';
    $check( $product, [ 'schema-preview' => '', 'name' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'product' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'post_type' => 'product' ], false,
        'a product at its address after a request filter removed the base', $productPath, 'NONE', ltrim( $productPath, '/' ) );
    $check( $product, [ 'schema-preview' => '', 'name' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'product' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'post_type' => 'product' ], true,
        'any prefix and suffix that the request filter ignores', '/x/y' . $productPath . 'schema-preview-zzz/', 'NONE', 'x/y/%e8%96%b0%e8%a1%a3%e8%8d%89/schema-preview-zzz' );
    $check( $product, [ 'name' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'product' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'post_type' => 'product', 'page' => '2' ], false,
        'page 2 of that product with no rule', rtrim( $productPath, '/' ) . '/2/', 'NONE' );
    // 兩段式的寫法先被附件規則比對到（matched_query 是 attachment），request 篩選器再把查詢換成商品：物件變數與 matched_query 對不上。
    $check( $product, [ 'schema-preview' => '', 'name' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'product' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'post_type' => 'product' ], true,
        'a two-segment address that an attachment rule matched before a request filter replaced the query', $productPath . 'schema-preview-x/',
        '[^/]+/([^/]+)/?$', ltrim( $productPath, '/' ) . 'schema-preview-x', 'attachment=schema-preview-x' );
    $check( $product, [ 'product' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'name' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'post_type' => 'product' ], false,
        'a product whose query matches what the rule took from the address', '/product' . $productPath, 'product/([^/]+)/?$', 'product' . rtrim( $productPath, '/' ),
        'product=%E8%96%B0%E8%A1%A3%E8%8D%89' );
    // WordPress 解析數字 slug 的文章時把 year 改寫成 name：仍是文章自己的網址，照常寫入。
    $check( new WP_Post( 66, '2024' ), [ 'page' => 0, 'name' => '2024' ], false, 'a numeric slug that WordPress rewrote from a year archive', '/2024/', '([0-9]{4})/?$', '2024', 'year=2024' );
    // Permalink Manager 的自訂網址加上端點、沒有比對到規則：去掉端點後在固定網址的群組裡。
    $GLOBALS['wp_rewrite']->endpoints[] = [ 1, 'amp', 'amp' ];
    $GLOBALS['permalinks'][10] = 'https://store.example.test/custom/hello/';
    $check( $hello, [ 'name' => 'hello-world', 'amp' => '' ], false, 'a custom address with an endpoint and no rewrite rule', '/custom/hello/amp/', 'NONE', 'custom/hello/amp' );
    $check( $hello, [ 'name' => 'hello-world' ], true, 'that post under another address with no rewrite rule', '/other/hello/', 'NONE', 'other/hello' );
    array_pop( $GLOBALS['wp_rewrite']->endpoints );
    unset( $GLOBALS['permalinks'] );
    $check( $shop, [ 'page_id' => 5, 'ys_ec_product_slug' => 'abc-soap' ], false, 'a YS CART route, whose handler clears the matched rule', '/shop/abc-soap/', 'NONE' );
    // 群組比對也接受 TranslatePress 各語言的固定網址（取得固定網址時沒有語言前綴也不誤擋）。
    $GLOBALS['translated_urls'] = [ 'https://store.example.test/hello-world/' => [ 'https://store.example.test/de/hallo-welt/' ] ];
    $check( $hello, [ 'name' => 'hello-world' ], false, 'a translated address whose permalink came back without the language', '/de/hallo-welt/', 'NONE', 'de/hallo-welt' );
    $check( $hello, [ 'name' => 'hello-world' ], true, 'another address of that post with no rule', '/de/anders/', 'NONE', 'de/anders' );
    unset( $GLOBALS['translated_urls'] );
    // 被丟掉的查詢變數只在首頁渲染時判斷：停用外掛後殘留的規則不讓一般頁面不寫入。
    $GLOBALS['public_query_vars'] = [ 'name', 'page' ];
    $check( $hello, [ 'name' => 'hello-world', 'page' => '' ], false, 'a post under a leftover rule with an unregistered variable', '/hello-world/', '([^/]+)(?:/([0-9]+))?/?$',
        'hello-world', 'name=hello-world&leftover=x&page=' );
    unset( $GLOBALS['public_query_vars'] );

    // 規則從網址取出（樣板是 $matches[N]）、卻被 WordPress 丟掉的值：停用外掛後殘留的虛擬頁規則、不公開的分類以自訂查詢變數寫進
    // 固定網址的規則。網址必須在內容固定網址的群組裡；樣板裡的常數與分類變數不算。
    $plainRewrite = $GLOBALS['wp_rewrite'];
    $GLOBALS['wp_rewrite'] = new class( $plainRewrite ) {
        public string $pagination_base;
        public array $endpoints;
        /** parse_request() 讀過的規則（WP_Rewrite::$rules）；沒有指定時是 null。 */
        public ?array $rules = null;

        public function __construct( object $plain ) {
            $this->pagination_base = $plain->pagination_base;
            $this->endpoints = $plain->endpoints;
        }

        public function wp_rewrite_rules(): array {
            return $GLOBALS['rewrite_rules'] ?? [];
        }
    };
    $GLOBALS['rewrite_rules'] = [
        '^r13route/([^/]+)/?$' => 'index.php?pagename=parent&r13route_id=$matches[1]',
        '^r13card/([^/]+)/([^/]+)/?$' => 'index.php?name=$matches[1]&r13card=$matches[2]',
        '([^/]+)(?:/([0-9]+))?/?$' => 'index.php?name=$matches[1]&leftover=x&page=$matches[2]',
        'gadgets/(.+?)/([^/]+)(?:/([0-9]+))?/?$' => 'index.php?gline=$matches[1]&doc=$matches[2]&page=$matches[3]',
        'kits/([^/]+)/([^/]+)/?$' => 'index.php?private_tax=$matches[1]&doc=$matches[2]',
    ];
    $GLOBALS['public_query_vars'] = [ 'p', 'page_id', 'name', 'pagename', 'page', 'paged', 'post_type', 'doc' ];
    $parentPage = $GLOBALS['posts'][20];
    $check( $parentPage, [ 'pagename' => 'parent' ], true, 'a virtual page route that a deactivated plugin left', '/r13route/alice/', '^r13route/([^/]+)/?$',
        'r13route/alice', 'pagename=parent&r13route_id=alice' );
    $check( $hello, [ 'name' => 'hello-world' ], true, 'a sub-route of a post that a deactivated plugin left', '/r13card/hello-world/blue/', '^r13card/([^/]+)/([^/]+)/?$',
        'r13card/hello-world/blue', 'name=hello-world&r13card=blue' );
    $check( $hello, [ 'name' => 'hello-world', 'page' => '' ], false, 'a constant in the rule that is not in the address', '/hello-world/', '([^/]+)(?:/([0-9]+))?/?$',
        'hello-world', 'name=hello-world&leftover=x&page=' );
    $GLOBALS['public_query_vars'][] = 'r13route_id';
    $check( $parentPage, [ 'pagename' => 'parent', 'r13route_id' => 'alice' ], false, 'the virtual page route of an active plugin', '/r13route/alice/', '^r13route/([^/]+)/?$',
        'r13route/alice', 'pagename=parent&r13route_id=alice' );
    array_pop( $GLOBALS['public_query_vars'] );
    $GLOBALS['permalinks'][50] = 'https://store.example.test/gadgets/line-a/install/';
    $gadget = [ 'doc' => 'install', 'name' => 'install', 'post_type' => 'doc', 'page' => '' ];
    $check( $doc, $gadget, false, 'a term segment with a custom query variable at the permalink', '/gadgets/line-a/install/', 'gadgets/(.+?)/([^/]+)(?:/([0-9]+))?/?$',
        'gadgets/line-a/install', 'gline=line-a&doc=install&page=' );
    $check( $doc, $gadget, true, 'any term segment with a custom query variable that WordPress drops', '/gadgets/a/b/c/install/', 'gadgets/(.+?)/([^/]+)(?:/([0-9]+))?/?$',
        'gadgets/a/b/c/install', 'gline=a%2Fb%2Fc&doc=install&page=' );
    $check( $doc, [ 'doc' => 'install', 'name' => 'install', 'post_type' => 'doc' ], false, 'an assigned term of a taxonomy name variable is left to the term check',
        '/kits/x/install/', 'kits/([^/]+)/([^/]+)/?$', 'kits/x/install', 'private_tax=x&doc=install' );
    // Custom Post Type Permalinks：每條規則都有寫死的擷取群組 (docs) => slug=$matches[1]，值永遠是那段文字，不算被丟掉的網址值；
    // 它又在解析後把階層式分類縮成最後一段，所以分類段以 matched_query 的完整路徑檢查。
    $GLOBALS['rewrite_rules']['(docs)/(.+?)/([^/]+)/?$'] = 'index.php?post_type=doc&slug=$matches[1]&doc_cat=$matches[2]&doc=$matches[3]';
    $check( $doc, [ 'doc' => 'install', 'name' => 'install', 'post_type' => 'doc', 'doc_cat' => 'setup' ], false, 'another assigned term under a CPTP rule',
        '/docs/setup/install/', '(docs)/(.+?)/([^/]+)/?$', 'docs/setup/install', 'post_type=doc&slug=docs&doc_cat=setup&doc=install' );
    $check( $doc, [ 'doc' => 'install', 'name' => 'install', 'post_type' => 'doc', 'doc_cat' => 'setup' ], true, 'a wrong parent that CPTP cut from the query variable',
        '/docs/wrong/setup/install/', '(docs)/(.+?)/([^/]+)/?$', 'docs/wrong/setup/install', 'post_type=doc&slug=docs&doc_cat=wrong%2Fsetup&doc=install',
        [ 'doc' => 'install', 'name' => 'install', 'post_type' => 'doc', 'doc_cat' => 'wrong/setup' ] );
    // 彙整也一樣：停用外掛後殘留的彙整路由、自訂文章類型網址帶分類段時各層目錄的規則（兩組以上 taxonomy/term）。
    $GLOBALS['rewrite_rules'] += [
        'product-category/(.+?)/filter/([^/]+)/?$' => 'index.php?product_cat=$matches[1]&r14_filter=$matches[2]',
        'product-category/(.+?)/?$' => 'index.php?product_cat=$matches[1]&leftover=x',
        'gizmos/([^/]+)/([^/]+)/?$' => 'index.php?taxonomy=doc_cat&term=$matches[1]&taxonomy=private_tax&term=$matches[2]',
        'author/([^/]+)/tab/([^/]+)/?$' => 'index.php?author_name=$matches[1]&r14_tab=$matches[2]',
        'shop/filter/([^/]+)/?$' => 'index.php?post_type=product&r14_filter=$matches[1]',
    ];
    $gift = $GLOBALS['terms'][6];
    $check( $gift, [ 'product_cat' => $gift->slug ], true, 'any value of a term archive route that a deactivated plugin left',
        '/product_cat/' . $gift->slug . '/filter/zzz/', 'product-category/(.+?)/filter/([^/]+)/?$', '', 'product_cat=' . $gift->slug . '&r14_filter=zzz' );
    $check( $gift, [ 'product_cat' => $gift->slug ], false, 'a term archive whose rule has a constant the address does not carry',
        '/product_cat/' . $gift->slug . '/', 'product-category/(.+?)/?$', '', 'product_cat=' . $gift->slug . '&leftover=x' );
    $check( $GLOBALS['terms'][5], [ 'taxonomy' => 'private_tax', 'term' => 'x' ], true, 'a directory rule whose earlier term pair the last one overrides',
        '/gizmos/zzz/x/', 'gizmos/([^/]+)/([^/]+)/?$', '', 'taxonomy=doc_cat&term=zzz&taxonomy=private_tax&term=x' );
    $check( new WP_User( 'demo' ), [ 'author_name' => 'demo' ], true, 'any value of an author archive route that a deactivated plugin left',
        '/author/demo/tab/zzz/', 'author/([^/]+)/tab/([^/]+)/?$', '', 'author_name=demo&r14_tab=zzz' );
    $check( new WP_Post_Type( 'product' ), [ 'post_type' => 'product' ], true, 'any value of a shop archive route that a deactivated plugin left',
        '/shop/filter/zzz/', 'shop/filter/([^/]+)/?$', '', 'post_type=product&r14_filter=zzz' );
    // 前台或 WP-Cron 重建規則後，不公開查詢的分類只剩一組 taxonomy=…&term=，WordPress 把它丟掉：那一段寫什麼都顯示同一頁。
    $check( $GLOBALS['terms'][8], [ 'doc_cat' => 'setup' ], true, 'any value of a dropped taxonomy and term pair before a term archive',
        '/gadgets/zzz/setup/', 'gadgets/([^/]+)/([^/]+)/?$', '', 'taxonomy=private_tax&term=zzz&doc_cat=setup' );
    $check( $GLOBALS['terms'][8], [ 'doc_cat' => 'setup' ], false, 'the term archive itself', '/doc_cat/setup/', 'doc_cat/(.+?)/?$', '', 'doc_cat=setup' );
    // 自訂文章類型的目錄層規則帶兩個有查詢變數的分類：第二個分類必須存在（交集頁照常寫入），不存在的值顯示空彙整，不寫入。
    $check( $GLOBALS['terms'][8], [ 'doc_cat' => 'setup', 'product_cat' => 'zzz' ], true, 'a second taxonomy value that is no term',
        '/widgets/setup/zzz/', 'widgets/(.+?)/(.+?)/?$', '', 'doc_cat=setup&product_cat=zzz' );
    $check( $GLOBALS['terms'][8], [ 'doc_cat' => 'setup', 'product_cat' => '%e7%89%b9%e6%83%a0' ], false, 'the intersection of two existing terms',
        '/widgets/setup/%e7%89%b9%e6%83%a0/', 'widgets/(.+?)/(.+?)/?$', '', 'doc_cat=setup&product_cat=%e7%89%b9%e6%83%a0' );
    $check( $GLOBALS['terms'][8], [ 'doc_cat' => 'setup', 'product_cat' => 'x/%e4%bb%bb2%e4%bb%b6' ], true, 'a second taxonomy value under the wrong parent',
        '/widgets/setup/x/%e4%bb%bb2%e4%bb%b6/', 'widgets/(.+?)/(.+?)/?$', '', 'doc_cat=setup&product_cat=x%2F%e4%bb%bb2%e4%bb%b6' );
    $check( $GLOBALS['terms'][8], [ 'doc_cat' => 'setup', 'lang' => 'en' ], false, 'a Polylang language on a term archive' );
    // Custom Post Type Permalinks 把 %分類% 換成「分類名稱=」：分類沒有查詢變數（query_var=false）時 WordPress 丟掉那一段，
    // 彙整頁寫什麼都顯示同一頁。單篇內容的同一種寫法交給分類檢查（上面的 /kits/x/install/）。
    $GLOBALS['rewrite_rules'] += [
        'kitsets/(.+?)/(.+?)/?$' => 'index.php?doc_cat=$matches[1]&private_tax=$matches[2]',
        'doc-archive/(.+?)/?$' => 'index.php?post_type=doc&private_tax=$matches[1]',
    ];
    $check( $GLOBALS['terms'][8], [ 'doc_cat' => 'setup' ], true, 'any value of a taxonomy name without a query variable after a term archive',
        '/kitsets/setup/zzz/', 'kitsets/(.+?)/(.+?)/?$', '', 'doc_cat=setup&private_tax=zzz' );
    $check( $GLOBALS['terms'][8], [ 'doc_cat' => 'setup' ], true, 'an existing term of a taxonomy name without a query variable after a term archive',
        '/kitsets/setup/x/', 'kitsets/(.+?)/(.+?)/?$', '', 'doc_cat=setup&private_tax=x' );
    $check( new WP_Post_Type( 'doc' ), [ 'post_type' => 'doc' ], true, 'any value of a taxonomy name without a query variable after a post type archive',
        '/doc-archive/zzz/', 'doc-archive/(.+?)/?$', '', 'post_type=doc&private_tax=zzz' );
    // 分類在文章類型之前註冊時，Custom Post Type Permalinks 的分類連結規則不在已存的規則裡：找不到內容時 resolve_term_link() 以
    // option_rewrite_rules 篩選器暫時放進規則、重新解析，解析完就拿掉。以 parse_request 時記下的樣板判斷。
    $termLinkRule = 'novels/bgenre/(.+?)/?$';
    $reparsed = static function ( bool $recorded, string $path, string $query, string $taxonomy = 'private_tax', string $rule = '', array $vars = [ 'post_type' => 'doc' ] ) use ( $termLinkRule ): bool {
        $rule = $rule === '' ? $termLinkRule : $rule;
        $GLOBALS['queried'] = new WP_Post_Type( 'doc' );
        $GLOBALS['wp'] = (object) [ 'query_vars' => $vars, 'matched_rule' => $rule, 'request' => trim( $path, '/' ),
            'matched_query' => $query, 'public_query_vars' => $GLOBALS['public_query_vars'] ];
        $GLOBALS['wp_rewrite']->rules = [ $rule => 'index.php?' . $taxonomy . '=$matches[1]' . ( isset( $vars['paged'] ) ? '&paged=$matches[2]' : '' ) . '&post_type=doc' ]
            + $GLOBALS['rewrite_rules'];
        Aliases::recordRequest( $recorded ? $GLOBALS['wp'] : (object) [ 'query_vars' => $vars ] );
        $GLOBALS['wp_rewrite']->rules = $GLOBALS['rewrite_rules'];
        return Aliases::isAlias( $path );
    };
    // 分類連結（get_term_link()）本身是網站自己的網址，照常寫入（先快取原則）；任意上層、找不到的項目、逗號或加號的多個項目照舊拒絕。
    $GLOBALS['term_links'] = [ 5 => 'https://store.example.test/novels/bgenre/x/', 91 => 'https://store.example.test/novels/bgenre/romance/',
        92 => 'https://store.example.test/novels/bgenre/romance/slow-burn/' ];
    expect_same( true, $reparsed( true, '/novels/bgenre/zzz/x/', 'private_tax=zzz%2Fx&post_type=doc' ),
        'Refuse the alias: any parent under a term link rule that CPTP adds only while it parses the request again' );
    expect_same( true, $reparsed( true, '/novels/bgenre/x/', 'private_tax=x&post_type=doc' ),
        'Refuse the alias: the CPTP term link of a taxonomy that is not publicly queryable, which a content change never purges' );
    expect_same( false, $reparsed( false, '/novels/bgenre/zzz/x/', 'private_tax=zzz%2Fx&post_type=doc' ),
        'Store the address: a rule that neither the recorded request nor the stored rules know' );
    expect_same( [ false, false, false ], [ $reparsed( true, '/novels/bgenre/romance/', 'genre=romance&post_type=doc', 'genre' ),
        $reparsed( true, '/novels/bgenre/romance/slow-burn/', 'genre=romance%2Fslow-burn&post_type=doc', 'genre' ),
        $reparsed( true, '/novels/bgenre/romance/slow-burn/page/2/', 'genre=romance%2Fslow-burn&paged=2&post_type=doc', 'genre', 'novels/bgenre/(.+?)/page/?([0-9]{1,})/?$',
            [ 'post_type' => 'doc', 'paged' => '2' ] ) ],
        'Store the address: the CPTP term links of a taxonomy with another query variable, and their pages' );
    expect_same( [ true, true, true, true, true ], [ $reparsed( true, '/novels/bgenre/zzz/slow-burn/', 'genre=zzz%2Fslow-burn&post_type=doc', 'genre' ),
        $reparsed( true, '/novels/bgenre/slow-burn/', 'genre=slow-burn&post_type=doc', 'genre' ),
        $reparsed( true, '/novels/bgenre/nope/', 'genre=nope&post_type=doc', 'genre' ),
        $reparsed( true, '/novels/bgenre/romance,slow-burn/', 'genre=romance%2Cslow-burn&post_type=doc', 'genre' ),
        $reparsed( true, '/novels/bgenre/romance+slow-burn/', 'genre=romance+slow-burn&post_type=doc', 'genre' ) ],
        'Refuse the alias: a wrong or missing parent, a missing term, or several terms under a CPTP term link rule' );
    // 沒有查詢變數（query_var=false）、前台可查詢的分類（shelf）也一樣：分類連結本身照常寫入，寫錯的上層照舊拒絕。
    $GLOBALS['term_links'] += [ 93 => 'https://store.example.test/novels/bgenre/nq1/', 94 => 'https://store.example.test/novels/bgenre/nq1/nq1c/' ];
    expect_same( [ false, false, true ], [ $reparsed( true, '/novels/bgenre/nq1/', 'shelf=nq1&post_type=doc', 'shelf' ),
        $reparsed( true, '/novels/bgenre/nq1/nq1c/', 'shelf=nq1%2Fnq1c&post_type=doc', 'shelf' ),
        $reparsed( true, '/novels/bgenre/zzz/nq1c/', 'shelf=zzz%2Fnq1c&post_type=doc', 'shelf' ) ],
        'Store the CPTP term links of a publicly queryable taxonomy without a query variable, and refuse a wrong parent' );
    // 分類在文章類型之後註冊時，分類連結的規則在已存的規則裡：同樣只放行分類連結本身。
    $GLOBALS['rewrite_rules'][ $termLinkRule ] = 'index.php?genre=$matches[1]&post_type=doc';
    expect_same( [ false, true ], [ $reparsed( false, '/novels/bgenre/romance/slow-burn/', 'genre=romance%2Fslow-burn&post_type=doc', 'genre' ),
        $reparsed( false, '/novels/bgenre/zzz/slow-burn/', 'genre=zzz%2Fslow-burn&post_type=doc', 'genre' ) ],
        'A stored CPTP term link rule stores only the term link itself' );
    unset( $GLOBALS['rewrite_rules'][ $termLinkRule ], $GLOBALS['term_links'] );
    $GLOBALS['wp_rewrite']->rules = null;
    Aliases::recordRequest();
    // 日期彙整也一樣（查詢物件是 null）：殘留的路由要在日期彙整正式網址的清除群組裡，一般的日期彙整照常寫入。
    $GLOBALS['rewrite_rules'] += [
        '([0-9]{4})/([0-9]{1,2})/events/([^/]+)/?$' => 'index.php?year=$matches[1]&monthnum=$matches[2]&r15_event=$matches[3]',
        '([0-9]{4})/([0-9]{1,2})/?$' => 'index.php?year=$matches[1]&monthnum=$matches[2]',
        'kit/(.+?)/date/([0-9]{4})/([0-9]{1,2})/?$' => 'index.php?private_tax=$matches[1]&year=$matches[2]&monthnum=$matches[3]',
    ];
    $GLOBALS['is_date'] = true;
    $check( null, [ 'year' => '2026', 'monthnum' => '09' ], true, 'any value of a date archive route that a deactivated plugin left',
        '/2026/09/events/zzz/', '([0-9]{4})/([0-9]{1,2})/events/([^/]+)/?$', '2026/09/events/zzz', 'year=2026&monthnum=09&r15_event=zzz' );
    $check( null, [ 'year' => '2026', 'monthnum' => '09' ], false, 'a month archive',
        '/2026/09/', '([0-9]{4})/([0-9]{1,2})/?$', '2026/09', 'year=2026&monthnum=09' );
    $check( null, [ 'year' => '2026', 'monthnum' => '09' ], true, 'any value of a taxonomy name without a query variable before a date archive',
        '/kit/zzz/date/2026/09/', 'kit/(.+?)/date/([0-9]{4})/([0-9]{1,2})/?$', 'kit/zzz/date/2026/09', 'private_tax=zzz&year=2026&monthnum=09' );
    unset( $GLOBALS['is_date'] );
    $GLOBALS['public_query_vars'][] = 'r14_filter';
    $check( new WP_Post_Type( 'product' ), [ 'post_type' => 'product', 'r14_filter' => 'red' ], false, 'the filter route of an active plugin',
        '/shop/filter/red/', 'shop/filter/([^/]+)/?$', '', 'post_type=product&r14_filter=red' );
    array_pop( $GLOBALS['public_query_vars'] );
    unset( $GLOBALS['permalinks'], $GLOBALS['rewrite_rules'], $GLOBALS['public_query_vars'] );
    $GLOBALS['wp_rewrite'] = $plainRewrite;

    // WooCommerce 的商店頁設為首頁：首頁顯示商品彙整（查詢物件是文章類型），WordPress 不把其他寫法轉回首頁，與其他首頁同樣判斷。
    $GLOBALS['public_query_vars'] = [ 'p', 'page_id', 'name', 'pagename', 'page', 'paged', 'post_type' ];
    $GLOBALS['is_front_page'] = true;
    $shopType = new WP_Post_Type( 'product' );
    $check( $shopType, [], false, 'the shop page as the front page', '/', 'NONE', '' );
    $check( $shopType, [ 'paged' => '2' ], false, 'page 2 of the shop front page', '/page/2/', 'page/?([0-9]{1,})/?$', 'page/2' );
    $check( $shopType, [], true, 'the core wp-register rule on the shop front page', '/aaa/x-wp-registerzphp/', '.*wp-register.php$', 'aaa/x-wp-registerzphp', 'register=true' );
    $check( $shopType, [ 'page' => '' ], true, 'a non-public post type rule on the shop front page', '/e_global_class/x/', 'e_global_class/([^/]+)(?:/([0-9]+))?/?$',
        'e_global_class/x', 'e_global_class=x&page=' );
    $check( $shopType, [], true, 'a rule of another plugin that drops the whole query on the shop front page', '/foo/bar/', 'foo/(.+)/?$', 'foo/bar', '' );
    unset( $GLOBALS['is_front_page'] );
    $check( $shopType, [ 'post_type' => 'product' ], false, 'the product archive itself', '/shop/', 'shop/?$', 'shop', 'post_type=product' );
    unset( $GLOBALS['public_query_vars'] );

    // 找不到的作者：WordPress 改以 post_author = 0 查詢（主查詢的 SQL），網站上有作者是 0 的文章時回 200。
    $GLOBALS['wp_query'] = new class() {
        public string $request = '';
        public array $vars = [];
        public function get( string $name ) {
            return $this->vars[ $name ] ?? '';
        }
    };
    $GLOBALS['wp_query']->request = 'SELECT wp_posts.ID FROM wp_posts WHERE 1=1 AND (wp_posts.post_author = 0) AND wp_posts.post_type = \'post\'';
    $GLOBALS['wp_query']->vars = [ 'author_name' => 'nobody' ];
    $check( null, [ 'author_name' => 'nobody' ], true, 'an author archive for a name that does not exist', '/author/nobody/' );
    $check( false, [ 'author_name' => 'nobody' ], true, 'the same on WordPress 7.0 and earlier, whose queried object is false', '/author/nobody/' );
    $GLOBALS['wp_query']->vars = [ 'author_name' => 'anyone' ];
    $check( $hello, [ 'author_name' => 'anyone', 'name' => 'hello-world' ], true, 'any author segment of a %author% permalink for a post without an author', '/anyone/hello-world/' );
    // 訪客作者外掛（WP Post Author）換掉作者 0 的條件、列出真正的作者頁：照常寫入；WordPress 清理過的名稱不同時是另一種寫法。
    $GLOBALS['wp_query']->request = 'SELECT wp_posts.ID FROM wp_posts WHERE 1=1 AND wpma_author = \'guest-1\'';
    $GLOBALS['wp_query']->vars = [ 'author_name' => 'guest-writer' ];
    $check( null, [ 'author_name' => 'guest-writer' ], false, 'a guest author page of WP Post Author', '/author/guest-writer/' );
    $check( null, [ 'author_name' => 'guest.writer' ], true, 'another spelling of that guest author', '/author/guest.writer/' );
    $GLOBALS['wp_query']->request = 'SELECT wp_posts.ID FROM wp_posts WHERE 1=1 AND (wp_posts.post_author = 5)';
    $GLOBALS['wp_query']->vars = [ 'author_name' => 'demo' ];
    $check( new WP_User( 'demo' ), [ 'author_name' => 'demo' ], false, 'a real author archive', '/author/demo/' );
    $check( $hello, [ 'author_name' => 'demo', 'name' => 'hello-world' ], false, 'a %author% permalink of a real author', '/demo/hello-world/' );
    $GLOBALS['wp_query']->vars = [ 'author_name' => 'guest' ];
    $check( (object) [ 'ID' => 9, 'user_nicename' => 'guest' ], [ 'author_name' => 'guest' ], false, 'a Co-Authors Plus guest author, whose queried object is not a user',
        '/author/guest/' );
    // Co-Authors Plus 以儲存時的清理找訪客作者，零寬空白、軟連字號被刪掉後仍是同一位；查詢時的清理保留它們。
    foreach ( [ 'guest%e2%80%8b', '%e2%80%8b%e2%80%8bguest', 'gue%c2%adst' ] as $spelling ) {
        $GLOBALS['wp_query']->vars = [ 'author_name' => $spelling ];
        $check( (object) [ 'ID' => 9, 'user_nicename' => 'guest' ], [ 'author_name' => $spelling ], true, 'a guest author name with ' . $spelling, '/author/' . $spelling . '/' );
    }
    $GLOBALS['wp_query']->vars = [ 'author_name' => '%e5%b0%8f%e6%98%8e' ];
    $check( (object) [ 'ID' => 9, 'user_nicename' => '%e5%b0%8f%e6%98%8e' ], [ 'author_name' => '%E5%B0%8F%E6%98%8E' ], false, 'a Chinese guest author name',
        '/author/%E5%B0%8F%E6%98%8E/' );
    unset( $GLOBALS['wp_query'] );

    // WooCommerce 11 把商店頁當首頁時，/shop/ 的查詢物件是商店頁（WP_Post），規則的 post_type=product 仍在查詢變數裡：不是被丟掉的類型。
    $GLOBALS['options']['show_on_front'] = 'page';
    $GLOBALS['options']['page_on_front'] = '5';
    $check( $shop, [ 'post_type' => 'product' ], false, 'the WooCommerce 11 shop archive when the shop page is the front page', '/shop/', 'shop/?$', 'shop', 'post_type=product' );
    unset( $GLOBALS['options']['show_on_front'], $GLOBALS['options']['page_on_front'] );

    // TranslatePress 舊版 SEO Pack：get_page_uri 篩選器依語言回傳翻譯 slug，request 篩選器卻把 pagename 換回原文。
    // 網址在翻譯後固定網址的群組裡就寫入，混用原文與翻譯段落的寫法不寫入。
    $GLOBALS['language_prefix'] = '/de';
    $GLOBALS['filters']['get_page_uri'] = static fn ( string $uri ): string => strtr( $uri, [ 'parent' => 'eltern', 'child' => 'kind', 'a/b' => 'a-de/b-de' ] );
    $check( $child, [ 'pagename' => 'parent/child' ], false, 'a translated page that the legacy SEO Pack resolved back to the stored slug', '/de/eltern/kind/' );
    $check( $child, [ 'pagename' => 'eltern/kind' ], false, 'the filtered path in the query', '/de/eltern/kind/' );
    $check( $child, [ 'pagename' => 'parent/child' ], true, 'a spelling that mixes original and translated segments', '/de/parent/kind/' );
    $check( $child, [ 'pagename' => 'parent/other' ], true, 'a path that is neither stored nor translated', '/de/eltern/kind/' );
    $check( $GLOBALS['posts'][31], [ 'guide' => 'a/b' ], false, 'a hierarchical custom post type the legacy SEO Pack resolved back', '/de/a-de/b-de/' );
    $check( $GLOBALS['posts'][31], [ 'guide' => 'a/b' ], true, 'that custom post type under its original spelling', '/de/a/b/' );
    // 文章列表頁除外：清除時算出的翻譯網址只是在原文 slug 前加語言前綴，翻譯 slug 的副本清不到。
    $GLOBALS['options']['page_for_posts'] = '21';
    $check( $child, [ 'pagename' => 'parent/child' ], true, 'the posts page under its translated slug', '/de/eltern/kind/' );
    unset( $GLOBALS['filters'], $GLOBALS['language_prefix'], $GLOBALS['options']['page_for_posts'] );

    // /embed/ 只對單篇內容有作用：彙整與部落格首頁加 /embed/ 顯示的是一般的彙整頁（WordPress 只在單篇或 404 保留 is_embed）。
    $check( $childCategory, [ 'category_name' => 'parent/child', 'embed' => 'true' ], true, 'a category archive with /embed/', '/category/parent/child/embed/' );
    $GLOBALS['is_home'] = true;
    $check( null, [ 'embed' => 'true' ], true, 'the blog front page with /embed/', '/embed/', 'embed/?$', 'embed', '&embed=true' );
    unset( $GLOBALS['is_home'] );
    $GLOBALS['is_singular'] = true;
    $check( $hello, [ 'name' => 'hello-world', 'embed' => 'true' ], false, 'the embed view of a post, which the writer skips as an embed', '/hello-world/embed/' );
    unset( $GLOBALS['is_singular'] );

    // 規則指定的文章類型被 WordPress 丟掉（不公開、query_var 是 false、卻保留改寫規則），name 照留：另一篇文章以這個網址顯示。
    $check( $hello, [ 'name' => 'hello-world', 'page' => '' ], true, 'a post shown under the rewrite rule of a post type that is not public', '/custom-css-js/hello-world/',
        'custom-css-js/([^/]+)(?:/([0-9]+))?/?$', 'custom-css-js/hello-world', 'post_type=custom-css-js&name=hello-world&page=' );
    $check( $child, [ 'pagename' => 'parent/child' ], false, 'a site rule that names the page post type', '/vanity/', '^vanity/?$', 'vanity', 'post_type=page&pagename=parent/child' );
    $check( $product, [ 'product' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'name' => '%e8%96%b0%e8%a1%a3%e8%8d%89', 'post_type' => 'product' ], false,
        'a product rule that names its own post type', '/product/%e8%96%b0%e8%a1%a3%e8%8d%89/', 'product/([^/]+)/?$', 'product/%e8%96%b0%e8%a1%a3%e8%8d%89',
        'post_type=product&product=%E8%96%B0%E8%A1%A3%E8%8D%89' );

    // 沒有指派分類的內容：固定網址以預設或替代的分類填入（Custom Post Type Permalinks、post_type_link 篩選器），照常寫入；其他分類仍是別名。
    $noCategory = new WP_Post( 70, 'no-cat' );
    $GLOBALS['permalinks'][70] = 'https://store.example.test/news/uncategorized/no-cat/';
    $check( $noCategory, [ 'category_name' => 'uncategorized', 'name' => 'no-cat' ], false, 'a permalink that carries the default category of a post without one',
        '/news/uncategorized/no-cat/' );
    $check( $noCategory, [ 'category_name' => 'uncategorized', 'name' => 'no-cat', 'page' => '2' ], false, 'page 2 of that permalink',
        '/news/uncategorized/no-cat/2/' );
    $check( $noCategory, [ 'category_name' => 'parent', 'name' => 'no-cat' ], true, 'that post under another category', '/news/parent/no-cat/' );
    $check( $hello, [ 'category_name' => 'parent', 'name' => 'hello-world' ], true, 'a post with categories under one it does not have', '/parent/hello-world/' );
    unset( $GLOBALS['permalinks'] );

    $GLOBALS['wp'] = null;
    expect_same( false, Aliases::isAlias( '/' ), 'Without a parsed request there is nothing to compare' );

    echo "Writer alias checks passed.\n";
}
