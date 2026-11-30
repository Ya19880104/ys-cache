<?php
// 寫入端的網址別名判斷（YSCacheAliases）：WordPress 從網址解析出的查詢變數，解碼後必須是找到的內容存的 slug。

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
        public function __construct( public int $ID, public string $post_name, public string $post_type = 'post', public int $post_parent = 0 ) {}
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
        return (object) [ 'query_var' => in_array( $type, [ 'product', 'guide' ], true ) ? $type : false ];
    }

    function get_taxonomy( string $taxonomy ) {
        return (object) [ 'query_var' => [ 'category' => 'category_name', 'post_tag' => 'tag', 'product_cat' => 'product_cat' ][ $taxonomy ] ?? false ];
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

    function get_permalink( $post ): string {
        return 'https://store.example.test/' . get_page_uri( $post ) . '/';
    }

    function wp_parse_url( string $url, int $component = -1 ) {
        return parse_url( $url, $component );
    }

    /** 簡化的 sanitize_title()：小寫、UTF-8 位元組編碼成小寫十六進位、去掉其他標點、空白換成連字號。 */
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
    $GLOBALS['wp_rewrite'] = (object) [ 'pagination_base' => 'page' ];
    $GLOBALS['ys_products'] = [ 1 => [ 'slug' => 'abc-soap', 'status' => 'publish' ], 2 => [ 'slug' => '%e6%89%8b%e5%b7%a5%e7%9a%82', 'status' => 'publish' ] ];
    $GLOBALS['ys_categories'] = [ [ 'slug' => 'soap-cat', 'is_active' => 1 ], [ 'slug' => '%e6%89%8b', 'is_active' => 1 ] ];
    $GLOBALS['posts'] = [
        10 => new WP_Post( 10, 'hello-world' ),
        20 => new WP_Post( 20, 'parent', 'page' ),
        21 => new WP_Post( 21, 'child', 'page', 20 ),
        30 => new WP_Post( 30, 'a', 'guide' ),
        31 => new WP_Post( 31, 'b', 'guide', 30 ),
    ];
    $GLOBALS['terms'] = [
        1 => new WP_Term( 1, 'uncategorized', 'category' ),
        2 => new WP_Term( 2, 'parent', 'category' ),
        3 => new WP_Term( 3, 'child', 'category', 2 ),
        4 => new WP_Term( 4, 'news', 'post_tag' ),
        5 => new WP_Term( 5, 'x', 'private_tax' ),
    ];
    $hello = $GLOBALS['posts'][10];
    $child = $GLOBALS['posts'][21];
    $category = $GLOBALS['terms'][1];
    $childCategory = $GLOBALS['terms'][3];
    $shop = new WP_Post( 5, 'shop', 'page' );

    $check = static function ( $queried, array $vars, bool $expected, string $label, string $path = '/', string $rule = '', string $request = '' ): void {
        $GLOBALS['queried'] = $queried;
        $GLOBALS['wp'] = (object) [ 'query_vars' => $vars, 'matched_rule' => $rule, 'request' => $request ];
        expect_same( $expected, Aliases::isAlias( $path ), ( $expected ? 'Refuse the alias: ' : 'Store the address: ' ) . $label );
    };

    // 文章、頁面與自訂文章類型。
    $check( $hello, [ 'name' => 'hello-world', 'page' => '' ], false, 'a post at its permalink' );
    $check( $hello, [ 'name' => 'hello-world', 'amp' => '' ], false, 'an endpoint another plugin adds' );
    $check( $hello, [ 'name' => 'hello-world!' ], true, 'punctuation that the query drops' );
    $check( $hello, [ 'name' => 'hello world' ], true, 'a plus sign or space in the slug' );
    $check( $hello, [ 'name' => "hello-world'" ], true, 'a quote that WordPress escapes' );
    $check( new WP_Post( 11, '%d0%bf%d1%80%d0%b8%d0%b2%d0%b5%d1%82' ), [ 'name' => 'ПРИВЕТ' ], true, 'uppercase non-ASCII letters' );
    $check( new WP_Post( 11, '%d0%bf%d1%80%d0%b8%d0%b2%d0%b5%d1%82' ), [ 'name' => 'привет' ], false, 'a Cyrillic slug' );
    // 舊版 WordPress 存下、含零寬字元或項目符號的 slug：固定網址就是它，照常寫入。
    $check( new WP_Post( 12, '%e6%89%8b%e5%b7%a5%e2%80%8b%e7%9a%82' ), [ 'name' => "手工\u{200B}皂" ], false, 'a legacy slug with a zero-width space' );
    $check( new WP_Post( 13, '%e6%89%8b%e5%b7%a5%e7%9a%82%e2%80%a2%e8%96%b0%e8%a1%a3%e8%8d%89' ), [ 'name' => "手工皂\u{2022}薰衣草" ], false, 'a legacy slug with a bullet' );
    $check( new WP_Post( 14, 'gift%ef%bb%bf-box', 'page' ), [ 'pagename' => "gift\u{FEFF}-box" ], false, 'a legacy page slug with a BOM' );
    $check( $child, [ 'pagename' => 'parent/child' ], false, 'a child page' );
    $check( $child, [ 'pagename' => 'Parent/child' ], true, 'a child page with another letter case' );
    $check( $shop, [ 'pagename' => 'shop' ], false, 'the posts or shop page' );
    $check( $shop, [], false, 'the static front page' );
    $check( new WP_Post( 40, 'soap', 'product' ), [ 'product' => 'soap', 'name' => 'soap', 'post_type' => 'product' ], false, 'a custom post type' );
    $check( new WP_Post( 40, 'soap', 'product' ), [ 'product' => 'soap!', 'name' => 'soap!', 'post_type' => 'product' ], true, 'a custom post type alias' );
    $check( $GLOBALS['posts'][31], [ 'guide' => 'a/b', 'name' => 'a/b', 'post_type' => 'guide' ], false, 'a hierarchical custom post type' );
    $check( $GLOBALS['posts'][31], [ 'guide' => 'x/b', 'name' => 'x/b', 'post_type' => 'guide' ], true, 'a hierarchical custom post type under another parent' );
    $image = new WP_Post( 50, 'my-image', 'attachment', 10 );
    $check( $image, [ 'attachment' => 'my-image' ], false, 'an attachment at its permalink', '/hello-world/my-image/' );
    $check( $image, [ 'attachment' => 'my-image' ], true, 'an attachment under any other parent', '/anything/my-image/' );
    $check( $image, [ 'pagename' => 'hello-world/my-image' ], false, 'an attachment found by its page path', '/hello-world/my-image/' );

    // 分類彙整。
    $check( $category, [ 'category_name' => 'uncategorized' ], false, 'a category archive' );
    foreach ( [ 'uncategorized!', 'uncategoriz' . "\u{00E9}" . 'd', "uncategorized\u{2011}", "uncategorized\u{200B}", 'un<x>categorized', 'Uncategorized' ] as $alias ) {
        $check( $category, [ 'category_name' => $alias ], true, 'a category slug WordPress normalizes: ' . rawurlencode( $alias ) );
    }
    $check( $childCategory, [ 'category_name' => 'parent/child' ], false, 'a child category under its parent' );
    $check( $childCategory, [ 'category_name' => 'parent/child/' ], false, 'a child category with a trailing slash in the variable' );
    $check( $childCategory, [ 'category_name' => 'child' ], false, 'a child category without its parent, which some plugins link' );
    $check( $childCategory, [ 'category_name' => 'anything/child' ], true, 'a child category under any other parent' );
    $check( $GLOBALS['terms'][4], [ 'tag' => 'news' ], false, 'a tag archive' );
    $check( $GLOBALS['terms'][4], [ 'tag' => 'news,sports' ], true, 'several tags in one address' );
    $check( $GLOBALS['terms'][5], [ 'taxonomy' => 'private_tax', 'term' => 'x' ], false, 'a taxonomy without a query variable' );
    $check( $GLOBALS['terms'][5], [ 'taxonomy' => 'private_tax', 'term' => 'x!' ], true, 'a taxonomy without a query variable, with punctuation' );
    $check( $category, [ 'cat' => '1' ], false, 'a category found by its ID' );

    // 作者彙整。
    $check( new WP_User( 'demo_c5cf66b4' ), [ 'author_name' => 'demo_c5cf66b4' ], false, 'an author archive' );
    $check( new WP_User( 'demo_c5cf66b4' ), [ 'author_name' => 'demo_c5cf66b4!' ], true, 'an author archive with punctuation' );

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
    $check( $hello, [ 'name' => 'hello-world', 'cpage' => '1' ], false, 'comment page 1, which WordPress may link' );
    $check( $hello, [ 'name' => 'hello-world', 'cpage' => '01' ], true, 'a comment page with a leading zero' );
    $check( $hello, [ 'name' => 'hello-world', 'page' => '02' ], true, 'a post page with a leading zero' );
    $check( $hello, [ 'name' => 'hello-world', 'page' => '/2' ], false, 'a post page from an older rewrite rule' );

    // YS CART 的友善網址。
    $check( $shop, [ 'page_id' => 5, 'ys_ec_product_slug' => 'abc-soap' ], false, 'a YS CART product' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_product_slug' => 'abc-soap!' ], true, 'a YS CART product slug with punctuation' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_product_slug' => 'abc-soap ' ], true, 'a YS CART product slug with a trailing space' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_product_slug' => 'abc-so' . "\u{00E1}" . 'p' ], true, 'a YS CART product slug with an accent' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_product_slug' => '手工皂' ], false, 'a YS CART product with a Chinese slug' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_product_slug' => 'missing' ], true, 'a YS CART product that does not exist' );
    $check( $shop, [ 'page_id' => 5, 'ys_ec_category_slug' => 'soap-cat' ], false, 'a YS CART category' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_category_slug' => 'soap-cat!' ], true, 'a YS CART category slug with punctuation' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_category_slug' => '手' ], true, 'a YS CART category that its list page cannot find' );
    $check( $shop, [ 'pagename' => 'shop', 'ys_ec_category_slug' => 'soap-cat', 'ys_ec_temperature_path' => 'frozen' ], true, 'a YS CART 3 temperature and category path, whose temperature only an add-on can verify' );

    $GLOBALS['wp'] = null;
    expect_same( false, Aliases::isAlias( '/' ), 'Without a parsed request there is nothing to compare' );

    echo "Writer alias checks passed.\n";
}
