<?php
// 快取標籤（YSCacheTags）：一次渲染顯示了哪些內容、列出哪一類清單、連到哪裡，以及變更時要找的標籤。這裡確認：
// - 每個掛鉤記下的標籤，而且一律原值傳回；沒有開始記錄時什麼都不做。
// - 次要查詢：指定的編號（目前沒顯示的也記）、清單、分類限制的各種寫法、特價與依價格排序、看不懂的條件當成沒有限制；
//   沒有自己頁面的類型（常見問題、合作夥伴）只記類型；以編號直接載入的（圖庫、電子書的短碼）記編號。
// - 最後的 HTML：站內連結的各種寫法、不算的連結、連結之後有沒有價格、只有購買按鈕的商品。
// - 變更那一端產生的標籤（shownTags、linkTags、listTags）與頁面記下的是同一種寫法：同一個詞彙以編號、slug、term_taxonomy_id 查詢都找得到。
// 索引、排程與清除見 tests/tag-index.php；每一種變更對應到哪些標籤見 tests/invalidation.php。

namespace YangSheep\Cache {
    /** 測試替身：TranslatePress Multiple Domains 的語言網域。 */
    final class YSCacheIntegrations {
        public static function languageHosts(): array {
            return [ 'de.example.test' ];
        }
    }
}

namespace {
    use YangSheep\Cache\YSCacheTags as Tags;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    define( 'ABSPATH', __DIR__ );
    set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
        throw new ErrorException( $message, 0, $severity, $file, $line );
    } );
    $finished = false;
    register_shutdown_function( static function () use ( &$finished ): void {
        if ( ! $finished ) {
            fwrite( STDERR, "tests/tags.php stopped before the end.\n" );
            exit( 1 );
        }
    } );

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
        }
    }

    $GLOBALS['hooks'] = [];
    $GLOBALS['options'] = [ 'home' => 'https://Example.test', 'posts_per_page' => 10 ];
    $GLOBALS['on_sale'] = [];

    function add_filter( string $hook, callable $callback, int $priority = 10, int $arguments = 1 ): bool {
        $GLOBALS['hooks'][ $hook ][] = [ $callback, $priority, $arguments ];
        return true;
    }

    function add_action( string $hook, callable $callback, int $priority = 10, int $arguments = 1 ): bool {
        return add_filter( $hook, $callback, $priority, $arguments );
    }

    /** 以 WordPress 的方式套用：只傳宣告的參數個數。 */
    function apply_filters( string $hook, $value, ...$arguments ) {
        foreach ( $GLOBALS['hooks'][ $hook ] ?? [] as [ $callback, , $count ] ) {
            $value = $callback( ...array_slice( [ $value, ...$arguments ], 0, $count ) );
        }
        return $value;
    }

    function do_action( string $hook, ...$arguments ): void {
        foreach ( $GLOBALS['hooks'][ $hook ] ?? [] as [ $callback, , $count ] ) {
            $callback( ...array_slice( $arguments, 0, $count ) );
        }
    }

    function get_option( string $name, $default = false ) {
        return $GLOBALS['options'][ $name ] ?? $default;
    }

    function wp_parse_url( string $url ) {
        return parse_url( $url );
    }

    function sanitize_title( string $title ): string {
        return strtolower( rawurlencode( strtr( strtolower( trim( $title ) ), ' ', '-' ) ) );
    }

    function is_post_type_viewable( $type ): bool {
        return in_array( is_object( $type ) ? $type->name : $type, [ 'post', 'page', 'product' ], true );
    }

    /** 登記過的類型。faq、partner：外掛登記的，沒有自己的頁面。 */
    function get_post_type_object( string $type ): ?object {
        return in_array( $type, [ 'post', 'page', 'product', 'product_variation', 'shop_coupon', 'revision', 'nav_menu_item', 'faq', 'partner' ], true )
            ? (object) [ 'name' => $type ] : null;
    }

    /** 每一頁讀上千次自訂欄位：同一個編號只問一次類型。55 是選單項目，77 已經刪除。 */
    function get_post_type( int $id ) {
        $GLOBALS['types_asked'][] = $id;
        return [ 12 => 'post', 31 => 'faq', 32 => 'partner', 55 => 'nav_menu_item' ][ $id ] ?? false;
    }

    function is_taxonomy_viewable( $taxonomy ): bool {
        return in_array( $taxonomy, [ 'category', 'post_tag', 'product_cat', 'product_tag' ], true );
    }

    /** 特價清單只能讀 WooCommerce 剛寫好的 transient：替這一頁重新計算會多一次全店查詢。 */
    function get_transient( string $name ) {
        return [ 'wc_products_onsale' => $GLOBALS['on_sale'] ][ $name ] ?? false;
    }

    function wc_get_product_ids_on_sale(): array {
        throw new RuntimeException( 'The sale list is calculated again' );
    }

    final class WP_Post {
        public int $post_parent = 0;

        public function __construct( public int $ID, public string $post_type = 'post' ) {}
    }

    final class WP_Term {
        public function __construct( public int $term_id, public string $slug, public int $term_taxonomy_id, public string $taxonomy, public int $parent = 0 ) {}
    }

    function get_object_taxonomies( $type ): array {
        return [ 'product' => [ 'product_type', 'product_cat', 'product_tag' ], 'post' => [ 'category', 'post_tag' ] ][ $type ] ?? [];
    }

    function get_the_terms( $post, string $taxonomy ) {
        return $GLOBALS['terms'][ $post->ID ][ $taxonomy ] ?? false;
    }

    function get_term( int $id, string $taxonomy ) {
        return $GLOBALS['all_terms'][ $id ] ?? null;
    }

    function get_ancestors( int $id, string $taxonomy, string $kind ): array {
        expect_same( 'taxonomy', $kind, 'ancestors of a term, not of a post' );
        $ancestors = [];
        while ( ( $id = $GLOBALS['all_terms'][ $id ]->parent ?? 0 ) > 0 ) {
            $ancestors[] = $id;
        }
        return $ancestors;
    }

    final class WP_Query {
        public ?object $tax_query = null;
        public bool $is_tax = false;

        public function __construct( public array $query_vars = [], private bool $main = false, array $parsed = [] ) {
            $this->tax_query = $parsed === [] ? null : (object) [ 'queries' => $parsed ];
        }

        public function is_main_query(): bool {
            return $this->main;
        }
    }

    final class Product {
        public function __construct( private int $id, private int $parent = 0 ) {}

        public function get_id(): int {
            return $this->id;
        }

        public function get_parent_id(): int {
            return $this->parent;
        }
    }

    final class Shortcode {
        public function __construct( private array $arguments ) {}

        public function get_query_args(): array {
            return $this->arguments;
        }
    }

    require dirname( __DIR__ ) . '/src/YSCacheInvalidation.php';
    require dirname( __DIR__ ) . '/src/YSCacheTags.php';

    /** 重新開始記錄，執行 $render 之後取得這一頁的標籤。 */
    function page( callable $render, string $html = '<html></html>' ): string {
        ( new ReflectionProperty( Tags::class, 'recording' ) )->setValue( null, false );
        $GLOBALS['hooks'] = [];
        $GLOBALS['post'] = null;
        Tags::start();
        $render();
        return Tags::tags( $html );
    }

    /** 連結的路徑雜湊（不含 ~）。 */
    function link_hash( string $path ): string {
        return substr( strtr( base64_encode( md5( $path, true ) ), '+/', '-_' ), 0, 6 );
    }

    // 沒有開始記錄：不掛鉤，也沒有標籤。
    expect_same( [], $GLOBALS['hooks'], 'nothing is hooked before recording starts' );
    expect_same( false, Tags::recording(), 'not recording yet' );
    expect_same( '', Tags::tags( '<a href="/about/">About</a>' ), 'no tags without recording' );

    // 每個掛鉤：記下的標籤與原值。
    $article = new WP_Post( 12 );
    expect_same( '12', page( static function () use ( $article ): void {
        do_action( 'the_post', $article );
        do_action( 'the_post', $article );
    } ), 'the_post records the post once' );
    expect_same( true, Tags::recording(), 'recording after start' );
    $hooked = count( $GLOBALS['hooks']['the_post'] );
    Tags::start();
    expect_same( $hooked, count( $GLOBALS['hooks']['the_post'] ), 'starting twice does not hook twice' );
    // 宣告的內容看不出印了哪些部分：內文與價格改變時都要找得到。
    expect_same( '7cp', page( static fn () => do_action( 'ys_cache_shows_post', 7 ) ), 'a theme can declare a post by ID' );
    expect_same( '7cp', page( static fn () => do_action( 'ys_cache_shows_post', new WP_Post( 7 ) ) ), 'or by object' );
    expect_same( '12c', page( static function () use ( $article ): void {
        expect_same( 'excerpt', apply_filters( 'get_the_excerpt', 'excerpt', $article ), 'the excerpt is returned unchanged' );
    } ), 'an excerpt is content' );
    expect_same( '12c', page( static function () use ( $article ): void {
        $GLOBALS['post'] = $article;
        expect_same( 'content', apply_filters( 'the_content', 'content' ), 'the content is returned unchanged' );
    } ), 'the content of the global post' );
    expect_same( '', page( static fn () => apply_filters( 'the_content', 'content' ) ), 'content without a global post records nothing' );
    expect_same( '12 13', page( static function () use ( $article ): void {
        expect_same( 88, apply_filters( 'post_thumbnail_id', 88, $article ), 'the thumbnail is returned unchanged' );
        expect_same( false, apply_filters( 'post_thumbnail_id', false, 13 ), 'a missing thumbnail is returned unchanged' );
    } ), 'featured images by object and by ID' );
    expect_same( '20c 21 22p', page( static function (): void {
        expect_same( 'short', apply_filters( 'woocommerce_product_get_short_description', 'short', new Product( 20 ) ), 'short description unchanged' );
        expect_same( 'long', apply_filters( 'woocommerce_product_get_description', 'long', new Product( 20 ) ), 'description unchanged' );
        expect_same( 'Soap', apply_filters( 'woocommerce_product_title', 'Soap', new Product( 21 ) ), 'title unchanged' );
        expect_same( '$5', apply_filters( 'woocommerce_get_price_html', '$5', new Product( 22 ) ), 'price unchanged' );
    } ), 'product hooks' );
    expect_same( '20cp', page( static function (): void {
        apply_filters( 'woocommerce_get_price_html', '$5', new Product( 20 ) );
        apply_filters( 'woocommerce_product_get_description', '', new Product( 20 ) );
        apply_filters( 'woocommerce_product_title', 'Soap', new Product( 20 ) );
    } ), 'the parts of one product are combined' );
    expect_same( '20p', page( static fn () => apply_filters( 'woocommerce_get_price_html', '$5', new Product( 205, 20 ) ) ), 'a variation counts as its product' );
    // 只有圖片與名稱的商品（近期商品評論小工具）。
    expect_same( '23 24', page( static function (): void {
        expect_same( 88, apply_filters( 'woocommerce_product_get_image_id', 88, new Product( 23 ) ), 'image unchanged' );
        expect_same( '', apply_filters( 'woocommerce_product_get_image_id', '', new Product( 24 ) ), 'a missing image unchanged' );
    } ), 'product images' );
    expect_same( '31 32', page( static function (): void {
        expect_same( false, apply_filters( 'woocommerce_product_is_visible', false, 31 ), 'a hidden product stays hidden' );
        expect_same( true, apply_filters( 'woocommerce_product_is_visible', true, 32 ), 'a visible product stays visible' );
    } ), 'hidden products are recorded too' );
    expect_same( '41', page( static function (): void {
        expect_same( '', apply_filters( 'render_block', '', [ 'blockName' => 'woocommerce/featured-product', 'attrs' => [ 'productId' => 41 ] ] ), 'block output unchanged' );
        apply_filters( 'render_block', '<p></p>', [ 'blockName' => 'core/paragraph', 'attrs' => [] ] );
        apply_filters( 'render_block', '<p></p>', null );
        apply_filters( 'render_block', '<p></p>', [ 'attrs' => [ 'productId' => [ 'x' ] ] ] );
    } ), 'a block for one product' );
    expect_same( '', page( static function (): void {
        foreach ( [ 0, -3, 'abc', '', null, [], new stdClass() ] as $id ) {
            do_action( 'ys_cache_shows_post', $id );
        }
        apply_filters( 'get_the_excerpt', 'x', null );
        apply_filters( 'get_the_excerpt', 'x', new stdClass() );
        apply_filters( 'post_thumbnail_id', 88, new stdClass() );
        apply_filters( 'woocommerce_get_price_html', 'x', null );
        apply_filters( 'woocommerce_product_title', 'x', new stdClass() );
        do_action( 'the_post', new stdClass() );
        $GLOBALS['post'] = new stdClass();
        apply_filters( 'the_content', 'x' );
    } ), 'unusable values are ignored' );

    // 以編號直接載入（get_post()）的內容沒有查詢，也沒有其他掛鉤：讀它的自訂欄位時記下，只記沒有自己頁面的類型。
    $GLOBALS['types_asked'] = [];
    expect_same( '31 32', page( static function (): void {
        foreach ( [ 31, 12, 55, 77, 31, 12, 32 ] as $id ) {
            expect_same( null, apply_filters( 'get_post_metadata', null, $id, 'answer', true, 'post' ), 'a field is read unchanged' );
        }
        expect_same( [ 'x' ], apply_filters( 'get_post_metadata', [ 'x' ], 31, '', false, 'post' ), 'a field that another plugin fills in' );
    } ), 'items without pages of their own that are loaded by ID' );
    expect_same( [ 31, 12, 55, 77, 32 ], $GLOBALS['types_asked'], 'the type of an item is looked up once' );
    expect_same( '32 =faq', page( static function (): void {
        do_action( 'parse_query', new WP_Query( [ 'post_type' => 'faq' ] ) );
        apply_filters( 'get_post_metadata', null, 31, 'answer', true, 'post' );
        apply_filters( 'get_post_metadata', null, 32, 'logo', true, 'post' );
    } ), 'the items of a type that is listed are not recorded one by one' );
    // 短碼的 id 屬性（[dflip id="31"]）：指定的內容目前是草稿、沒有輸出時也記。
    expect_same( '35 12', page( static function (): void {
        expect_same( '', apply_filters( 'do_shortcode_tag', '', 'dflip', [ 'id' => '35' ], [] ), 'an empty shortcode stays empty' );
        expect_same( '<p>x</p>', apply_filters( 'do_shortcode_tag', '<p>x</p>', 'add_to_cart', [ 'id' => 12, 'class' => 'y' ], [] ), 'the output of a shortcode is unchanged' );
        foreach ( [ '', [], [ 'id' => 'b5c1e3f' ], [ 'id' => '12e4567' ], [ 'id' => '' ], [ 'id' => [ 5 ] ], [ 'slug' => 'spring' ] ] as $attributes ) {
            apply_filters( 'do_shortcode_tag', 'x', 'contact-form-7', $attributes, [] );
        }
    } ), 'the item that a shortcode names' );

    // 次要查詢。每一項：說明、查詢變數、解析後的分類條件（或 null）、標籤。
    $many = range( 101, 201 );
    $queries = [
        [ 'the latest posts', [], null, '+post' ],
        [ 'an empty post type', [ 'post_type' => '' ], null, '+post' ],
        [ 'products', [ 'post_type' => 'product' ], null, '+product' ],
        [ 'several types', [ 'post_type' => [ 'post', 'product' ] ], null, '+post +product' ],
        [ 'any type', [ 'post_type' => 'any' ], null, '+*' ],
        [ 'a layout type, whose changes clear the whole site', [ 'post_type' => 'nav_menu_item' ], null, '' ],
        [ 'a layout type next to posts', [ 'post_type' => [ 'nav_menu_item', 'post' ] ], null, '+post' ],
        [ 'a type without pages of its own', [ 'post_type' => 'faq' ], null, '=faq' ],
        [ 'two such types', [ 'post_type' => [ 'faq', 'partner' ] ], null, '=faq =partner' ],
        [ 'such a type next to posts', [ 'post_type' => [ 'post', 'faq' ] ], null, '=faq +post' ],
        [ 'one group of such a type', [ 'post_type' => 'faq' ], [ [ 'taxonomy' => 'category', 'terms' => [ 3 ] ] ], '=faq' ],
        [ 'chosen items of such a type', [ 'post_type' => 'faq', 'post__in' => [ 5, 6 ], 'posts_per_page' => -1 ], null, '=faq' ],
        [ 'one item of such a type by ID', [ 'post_type' => 'faq', 'p' => 12 ], null, '12' ],
        [ 'one item of such a type by name', [ 'post_type' => 'faq', 'name' => 'shipping' ], null, '=faq' ],
        [ 'variations, images and revisions belong to a post', [ 'post_type' => [ 'product', 'product_variation', 'revision' ] ], null, '+product' ],
        [ 'coupons are not shown', [ 'post_type' => 'shop_coupon' ], null, '' ],
        [ 'a type that is not registered', [ 'post_type' => 'gone' ], null, '' ],
        [ 'one post by ID', [ 'p' => 12 ], null, '12' ],
        [ 'one page by ID', [ 'page_id' => '80', 'post_type' => 'page' ], null, '80' ],
        [ 'one post by name', [ 'name' => 'hello' ], null, '' ],
        [ 'one page by path', [ 'pagename' => 'about/team' ], null, '' ],
        [ 'one attachment', [ 'attachment_id' => 9 ], null, '' ],
        [ 'child pages', [ 'post_type' => 'page', 'post_parent' => 80 ], null, '+page^80' ],
        [ 'top-level pages', [ 'post_type' => 'page', 'post_parent' => 0 ], null, '+page' ],
        [ 'chosen products', [ 'post_type' => 'product', 'post__in' => [ 5, '6', 0, 'x', -1 ], 'posts_per_page' => -1 ], null, '5 6' ],
        [ 'chosen products that all fit', [ 'post_type' => 'product', 'post__in' => [ 5, 6 ], 'posts_per_page' => 2 ], null, '5 6' ],
        [ 'a random choice from a pool', [ 'post_type' => 'product', 'post__in' => [ 5, 6, 7 ], 'posts_per_page' => 2 ], null, '' ],
        [ 'the default number of posts', [ 'post__in' => range( 1, 11 ) ], null, '' ],
        [ 'the default number of posts is enough', [ 'post__in' => [ 1, 2 ] ], null, '1 2' ],
        [ 'no paging', [ 'post__in' => [ 1, 2, 3 ], 'posts_per_page' => 1, 'nopaging' => true ], null, '1 2 3' ],
        [ 'a hundred chosen posts', [ 'post__in' => range( 101, 200 ), 'posts_per_page' => -1 ], null, implode( ' ', range( 101, 200 ) ) ],
        [ 'too many chosen posts', [ 'post__in' => $many, 'posts_per_page' => -1 ], null, '' ],
        [ 'ordered by price', [ 'post_type' => 'product', 'orderby' => 'meta_value_num', 'meta_key' => '_price' ], null, '$product +product' ],
        [ 'ordered by price, WooCommerce style', [ 'post_type' => 'product', 'orderby' => 'price' ], null, '$product +product' ],
        [ 'ordered by sale price', [ 'post_type' => 'product', 'orderby' => 'meta_value_num', 'meta_key' => '_sale_price' ], null, '$product +product' ],
        [ 'ordered by regular price', [ 'post_type' => 'product', 'orderby' => 'meta_value_num', 'meta_key' => '_regular_price' ], null, '$product +product' ],
        [ 'ordered by average rating', [ 'post_type' => 'product', 'orderby' => 'meta_value_num', 'meta_key' => '_wc_average_rating' ], null, '$product +product' ],
        [ 'ordered by sales', [ 'post_type' => 'product', 'orderby' => 'meta_value_num', 'meta_key' => 'total_sales' ], null, '+product' ],
        [ 'ordered by rating', [ 'post_type' => 'product', 'orderby' => [ 'rating' => 'DESC' ] ], null, '$product +product' ],
        [ 'ordered by date', [ 'post_type' => 'product', 'orderby' => 'date' ], null, '+product' ],
        [ 'posts ordered by price', [ 'orderby' => 'price' ], null, '+post' ],
        [ 'a category by ID', [ 'post_type' => 'product' ], [ [ 'taxonomy' => 'product_cat', 'terms' => [ 59 ], 'field' => 'term_id', 'operator' => 'IN' ] ], '+product:product_cat=59' ],
        [ 'a category by slug', [ 'post_type' => 'product' ], [ [ 'taxonomy' => 'product_cat', 'terms' => 'Soap Bar', 'field' => 'slug' ] ], '+product:product_cat=soap-bar' ],
        [ 'a category by a Chinese slug', [ 'post_type' => 'product' ], [ [ 'taxonomy' => 'product_cat', 'terms' => [ '手工皂' ], 'field' => 'slug' ] ], '+product:product_cat=' . strtolower( rawurlencode( '手工皂' ) ) ],
        [ 'a category by term_taxonomy_id', [ 'post_type' => 'product' ], [ [ 'taxonomy' => 'product_cat', 'terms' => [ 7 ], 'field' => 'term_taxonomy_id' ] ], '+product:product_cat=t7' ],
        [ 'a category by ID, the old way', [], [ [ 'taxonomy' => 'category', 'terms' => [ 3 ], 'field' => 'id' ] ], '+post:category=3' ],
        [ 'several categories', [], [ [ 'taxonomy' => 'category', 'terms' => [ 3, 4 ] ] ], '+post:category=3 +post:category=4' ],
        [ 'posts in all of several categories', [], [ [ 'taxonomy' => 'category', 'terms' => [ 3, 4 ], 'operator' => 'and' ] ], '+post:category=3 +post:category=4' ],
        [ 'a category by name and one tag', [], [ [ 'taxonomy' => 'category', 'terms' => [ 'News' ], 'field' => 'name' ], [ 'taxonomy' => 'post_tag', 'terms' => [ 9 ] ] ], '+post:post_tag=9' ],
        [ 'two conditions without a relation', [], [ [ 'taxonomy' => 'category', 'terms' => [ 3 ] ], [ 'taxonomy' => 'post_tag', 'terms' => [ 9 ] ] ], '+post:category=3' ],
        [ 'visible products in a category', [ 'post_type' => 'product' ], [ 'relation' => 'AND', [ 'taxonomy' => 'product_visibility', 'terms' => [ 'exclude-from-catalog' ], 'field' => 'name', 'operator' => 'NOT IN' ], [ 'taxonomy' => 'product_cat', 'terms' => [ 59 ] ] ], '+product:product_cat=59' ],
        [ 'either of two taxonomies', [ 'post_type' => 'product' ], [ 'relation' => 'OR', [ 'taxonomy' => 'product_cat', 'terms' => [ 59 ] ], [ 'taxonomy' => 'product_tag', 'terms' => [ 60 ] ] ], '+product' ],
        [ 'OR with a single condition', [], [ 'relation' => 'or', [ 'taxonomy' => 'category', 'terms' => [ 3 ] ] ], '+post:category=3' ],
        [ 'everything outside a category', [], [ [ 'taxonomy' => 'category', 'terms' => [ 3 ], 'operator' => 'NOT IN' ] ], '+post' ],
        [ 'a category by name', [], [ [ 'taxonomy' => 'category', 'terms' => [ 'News' ], 'field' => 'name' ] ], '+post' ],
        [ 'a private taxonomy', [ 'post_type' => 'product' ], [ [ 'taxonomy' => 'product_visibility', 'terms' => [ 2 ] ] ], '+product' ],
        [ 'an empty term', [], [ [ 'taxonomy' => 'category', 'terms' => [ '' ] ] ], '+post' ],
        [ 'a nested condition', [], [ [ 'relation' => 'OR', [ 'taxonomy' => 'category', 'terms' => [ 3 ] ] ] ], '+post' ],
        [ 'fifty categories', [], [ [ 'taxonomy' => 'category', 'terms' => range( 1, 50 ) ] ], '+post:category=' . implode( ' +post:category=', range( 1, 50 ) ) ],
        [ 'too many categories', [], [ [ 'taxonomy' => 'category', 'terms' => range( 1, 51 ) ] ], '+post' ],
        [ 'too many categories and one tag', [], [ [ 'taxonomy' => 'category', 'terms' => range( 1, 51 ) ], [ 'taxonomy' => 'post_tag', 'terms' => [ 9 ] ] ], '+post:post_tag=9' ],
        [ 'a parent page wins over terms', [ 'post_type' => 'page', 'post_parent' => 80 ], [ [ 'taxonomy' => 'category', 'terms' => [ 3 ] ] ], '+page^80' ],
        [ 'the current post left out', [ 'post__not_in' => [ 12 ] ], [ [ 'taxonomy' => 'category', 'terms' => [ 3 ] ] ], '+post:category=3' ],
    ];
    foreach ( $queries as [ $what, $vars, $terms, $expected ] ) {
        expect_same( $expected, page( static fn () => do_action( 'parse_query', new WP_Query( $vars, false, $terms ?? [] ) ) ), 'query: ' . $what );
        // WooCommerce 的商品短碼第二次渲染讀 transient、不再查詢：以同樣的參數從短碼取得。
        $arguments = $terms === null ? $vars : $vars + [ 'tax_query' => $terms ];
        expect_same( $expected, page( static function () use ( $arguments ): void {
            expect_same( [ 'ids' ], apply_filters( 'woocommerce_shortcode_products_query_results', [ 'ids' ], new Shortcode( $arguments ) ), 'shortcode results unchanged' );
        } ), 'shortcode: ' . $what );
    }
    // 沒有指定數量時是網站設定的每頁文章數。
    $GLOBALS['options']['posts_per_page'] = 3;
    expect_same( [ '1 2 3', '' ], [ page( static fn () => do_action( 'parse_query', new WP_Query( [ 'post__in' => [ 1, 2, 3 ] ] ) ) ),
        page( static fn () => do_action( 'parse_query', new WP_Query( [ 'post__in' => [ 1, 2, 3, 4 ] ] ) ) ) ], 'the number of posts per page in the settings' );
    $GLOBALS['options']['posts_per_page'] = 10;
    expect_same( '', page( static fn () => do_action( 'parse_query', new WP_Query( [], true ) ) ), 'the main query is not a list' );
    expect_same( '', page( static fn () => do_action( 'parse_query', null ) ), 'no query object' );
    expect_same( '+post:category=3', page( static fn () => do_action( 'parse_query', new WP_Query( [ 'tax_query' => [ [ 'taxonomy' => 'category', 'terms' => [ 3 ] ] ] ] ) ) ), 'conditions that are not parsed yet' );
    expect_same( '+*:product_cat=59', page( static function (): void {
        $query = new WP_Query( [], false, [ [ 'taxonomy' => 'product_cat', 'terms' => [ 59 ] ] ] );
        $query->is_tax = true;
        do_action( 'parse_query', $query );
    } ), 'a taxonomy query without a post type' );
    // 特價清單：WooCommerce 以目前所有特價商品當作 post__in（短碼在前面多一個 0）。
    $GLOBALS['on_sale'] = [ 5, 6 ];
    expect_same( '$product', page( static fn () => do_action( 'parse_query', new WP_Query( [ 'post_type' => 'product', 'post__in' => [ 0, 5, 6 ], 'posts_per_page' => -1 ] ) ) ), 'the products on sale' );
    expect_same( '5 7', page( static fn () => do_action( 'parse_query', new WP_Query( [ 'post_type' => 'product', 'post__in' => [ 5, 7 ], 'posts_per_page' => -1 ] ) ) ), 'other chosen products while a sale is on' );
    expect_same( '5 6', page( static fn () => do_action( 'parse_query', new WP_Query( [ 'post__in' => [ 5, 6 ], 'posts_per_page' => -1 ] ) ) ), 'chosen posts are not the sale' );
    $GLOBALS['on_sale'] = [];
    expect_same( '$product', page( static fn () => do_action( 'parse_query', new WP_Query( [ 'post_type' => 'product', 'post__in' => [ 0 ], 'posts_per_page' => -1 ] ) ) ), 'nothing is on sale' );
    // 沒有 transient：這個查詢的編號不是剛算出來的特價清單。
    $GLOBALS['on_sale'] = null;
    expect_same( '5 6', page( static fn () => do_action( 'parse_query', new WP_Query( [ 'post_type' => 'product', 'post__in' => [ 5, 6 ], 'posts_per_page' => -1 ] ) ) ), 'the sale is not known' );
    expect_same( '', page( static fn () => do_action( 'parse_query', new WP_Query( [ 'post_type' => 'product', 'post__in' => [ 0 ], 'posts_per_page' => -1 ] ) ) ), 'no chosen products and no sale' );
    $GLOBALS['on_sale'] = [];

    // WooCommerce 的商品小工具從物件快取取出整段 HTML 時沒有查詢：依小工具的設定記下它的清單，和它自己查詢時記的相同。
    foreach ( [
        [ '+product', 'woocommerce_products', [ 'number' => 5, 'show' => '', 'orderby' => 'date' ] ], [ '+product', 'woocommerce_products', [] ], [ '+product', 'woocommerce_products', [ 'show' => 'featured' ] ],
        [ '$product +product', 'woocommerce_products', [ 'orderby' => 'price' ] ], [ '$product', 'woocommerce_products', [ 'show' => 'onsale', 'orderby' => 'date' ] ],
        [ '$product +product', 'woocommerce_top_rated_products', [ 'number' => 5 ] ], [ '', 'recent-posts', [ 'number' => 5 ] ], [ '', 'woocommerce_products', false ], [ '', null, [] ],
    ] as [ $expected, $type, $instance ] ) {
        expect_same( $expected, page( static function () use ( $type, $instance ): void {
            expect_same( $instance, apply_filters( 'widget_display_callback', $instance, $type === null ? null : (object) [ 'id_base' => $type ], [] ), 'widget settings unchanged' );
        } ), 'widget: ' . json_encode( [ $type, $instance ] ) );
    }
    expect_same( '', page( static fn () => apply_filters( 'widget_display_callback', [], new stdClass() ) ), 'a widget without a type' );

    // 最後的 HTML：站內連結。每一項：HTML、連到的路徑（加 p 表示之後有價格）。
    $price = '<span class="woocommerce-Price-amount amount">$5</span>';
    $links = [
        'absolute' => [ '<a href="https://example.test/product/soap/">', [ '/product/soap' ] ],
        'another scheme' => [ '<a href="http://example.test/product/soap/">', [ '/product/soap' ] ],
        'without a scheme' => [ '<a href="//example.test/product/soap/">', [ '/product/soap' ] ],
        'relative to the root' => [ '<a href="/product/soap">', [ '/product/soap' ] ],
        'host in capitals' => [ '<a href="https://EXAMPLE.test/product/soap/">', [ '/product/soap' ] ],
        'a language domain' => [ '<a href="https://de.example.test/produkt/seife/">', [ '/produkt/seife' ] ],
        'single quotes and other attributes' => [ "<a class='x' data-id=\"3\" href='/about/'>", [ '/about' ] ],
        'no quotes' => [ '<a href=/about/ class=x>', [ '/about' ] ],
        'capitals and a line break' => [ "<A\nHREF = \"/about/\">", [ '/about' ] ],
        'query and fragment' => [ '<a href="/about/?a=1&amp;b=2#team">', [ '/about' ] ],
        'entities' => [ '<a href="/r&#38;d/">', [ '/r&d' ] ],
        'an apostrophe, the way esc_url() writes it' => [ '<a href="/it&#039;s/">', [ "/it's" ] ],
        'spaces around the address' => [ '<a href=" /about/ ">', [ '/about' ] ],
        'after an anchor without an address' => [ '<a name="top"></a><a href="/about/">', [ '/about' ] ],
        // 雜湊剛好全是數字（185038）：PHP 把它當成整數的鍵。
        'a hash of digits only' => [ '<a href="/about/"><a href="/p14976/">', [ '/about', '/p14976' ] ],
        'encoded Chinese' => [ '<a href="/%E5%95%86%E5%93%81/A/">', [ '/商品/a' ] ],
        'plain Chinese' => [ '<a href="/商品/a/">', [ '/商品/a' ] ],
        'twice the same' => [ '<a href="/about/"><a href="/about">', [ '/about' ] ],
        'a card with a price' => [ '<a href="/product/soap/">Soap</a> ' . $price, [ '/product/soap', 'p' ] ],
        'the price belongs to the last link' => [ '<a href="/about/">About</a><a href="/product/soap/">Soap</a>' . $price . '<a href="/cart/">Cart</a>', [ '/about', '/product/soap', 'p', '/cart' ] ],
        'a price on the second link to the same page' => [ '<a href="/product/soap/"><img></a><a href="/product/soap/">Soap</a>' . $price, [ '/product/soap', 'p' ] ],
    ];
    foreach ( $links as $what => [ $html, $paths ] ) {
        $expected = [];
        foreach ( $paths as $path ) {
            if ( $path === 'p' ) {
                $expected[ count( $expected ) - 1 ] .= 'p';
            } else {
                $expected[] = '~' . link_hash( $path );
            }
        }
        expect_same( implode( ' ', $expected ), page( static fn () => null, $html ), 'link: ' . $what );
    }
    foreach ( [ 'https://other.test/about/', 'https://example.test:8443/about/', 'mailto:a@example.test', 'javascript:void(0)', '#top', '', '?a=1', 'about/', '/', 'https://example.test',
        'https://example.test/?p=5', '/wp-admin/', '/wp-json/wp/v2/posts', '/wp-content/uploads/a.pdf', '/wp-login.php', '/xmlrpc.php', '/about/feed/', '/logo.png', '/style.css?ver=1' ] as $url ) {
        expect_same( '', page( static fn () => null, '<a href="' . $url . '">x</a>' ), 'not a page of this site: ' . substr( $url, 0, 60 ) );
    }
    expect_same( '', page( static fn () => null, '<abbr href="/about/"><a title="x"><link href="/about/"><a data-href="/about/">' ), 'not a link' );
    expect_same( '~' . link_hash( '/about' ), page( static fn () => null, '<a data-href="/x/" href="/about/">' ), 'data-href is not the address' );
    expect_same( '~' . link_hash( '/wp-admin-tips' ), page( static fn () => null, '<a href="/wp-admin-tips/">' ), 'a page whose name starts like wp-admin' );
    $GLOBALS['options']['home'] = 'https://example.test:8443/Blog/';
    expect_same( '~' . link_hash( '/blog/about' ), page( static fn () => null, '<a href="https://example.test:8443/blog/about/"><a href="https://example.test:8443/blog/"><a href="https://example.test/blog/x/">' ), 'WordPress in a subfolder and on a port' );
    $GLOBALS['options']['home'] = 'https://example.test';
    expect_same( '', page( static fn () => null, '<a href="/">' ), 'the home page again' );

    // 只有購買按鈕的商品（[add_to_cart show_price="false"]）：缺貨時按鈕要換。
    expect_same( '22p 5 ~' . link_hash( '/cart' ), page( static function (): void {
        do_action( 'the_post', new WP_Post( 22 ) );
        do_action( 'the_post', new WP_Post( 5 ) );
    }, '<a href="/cart/" class="button" data-product_id="22" data-product_sku="">' ), 'a button marks the price part of a product' );
    expect_same( '22p 23p 24p', page( static fn () => null, "<button data-product-id='22'></button><div data-product_id=23></div><div\nDATA-PRODUCT_ID = \"24\"></div><i data-product_id=\"0\"></i><i data-product_idx=\"9\"></i>" ), 'button markup' );
    expect_same( '', page( static fn () => null, '<i data-product_id="123456789012345678901"></i><i xdata-product_id="5"></i>' ), 'not a product ID' );

    // 順序與上限：內容、連結、清單；各自最多 1000、1000、200 個，已經記下的仍會補上部分。
    expect_same( '12 ~' . link_hash( '/about' ) . ' +post', page( static function () use ( $article ): void {
        do_action( 'parse_query', new WP_Query() );
        do_action( 'the_post', $article );
    }, '<a href="/about/">' ), 'posts, links, lists' );
    $tags = explode( ' ', page( static function (): void {
        foreach ( range( 1, 1001 ) as $id ) {
            do_action( 'the_post', new WP_Post( $id ) );
        }
        apply_filters( 'woocommerce_get_price_html', '', new Product( 1 ) );
        apply_filters( 'woocommerce_get_price_html', '', new Product( 1001 ) );
        foreach ( range( 1, 201 ) as $parent ) {
            do_action( 'parse_query', new WP_Query( [ 'post_type' => 'page', 'post_parent' => $parent ] ) );
        }
        do_action( 'parse_query', new WP_Query( [ 'post_type' => 'page', 'post_parent' => 1 ] ) );
    }, implode( '', array_map( static fn ( int $n ): string => '<a href="/l' . $n . '/">', range( 1, 1001 ) ) ) ) );
    expect_same( 2200, count( $tags ), 'the limits' );
    expect_same( [ '1p', '1000', '~' . link_hash( '/l1' ), '~' . link_hash( '/l1000' ), '+page^1', '+page^200' ], [ $tags[0], $tags[999], $tags[1000], $tags[1999], $tags[2000], $tags[2199] ], 'the first ones are kept' );

    // 變更那一端的標籤。
    expect_same( [ '12', '12c', '12p', '12cp' ], Tags::shownTags( 12 ), 'every way to show a post' );
    expect_same( [ '12c', '12cp' ], Tags::shownTags( 12, 'c' ), 'its content' );
    expect_same( [ '12p', '12cp' ], Tags::shownTags( 12, 'p' ), 'its price' );
    $hash = link_hash( '/product/soap' );
    expect_same( [ '~' . $hash, '~' . $hash . 'p' ], Tags::linkTags( 'https://example.test/product/soap/' ), 'links to an address' );
    expect_same( [ '~' . $hash . 'p' ], Tags::linkTags( 'http://example.test/product/Soap', true ), 'cards that link to an address' );
    expect_same( [], Tags::linkTags( 'https://example.test/' ), 'links to the home page are not tagged' );
    expect_same( [], Tags::linkTags( 'https://other.test/product/soap/' ), 'another site' );

    $GLOBALS['all_terms'] = [
        59 => new WP_Term( 59, 'soap', 70, 'product_cat' ),
        60 => new WP_Term( 60, rawurlencode( '橄欖皂' ), 71, 'product_cat', 59 ),
        61 => new WP_Term( 61, 'new', 72, 'product_tag' ),
        2 => new WP_Term( 2, 'simple', 2, 'product_type' ),
    ];
    $GLOBALS['terms'] = [ 12 => [ 'product_cat' => [ $GLOBALS['all_terms'][60] ], 'product_tag' => [ $GLOBALS['all_terms'][61] ], 'product_type' => [ $GLOBALS['all_terms'][2] ] ] ];
    $product = new WP_Post( 12, 'product' );
    $listed = Tags::listTags( $product );
    expect_same( [
        '+product', '+*',
        '+product:product_cat=60', '+*:product_cat=60',
        '+product:product_cat=' . strtolower( rawurlencode( '橄欖皂' ) ), '+*:product_cat=' . strtolower( rawurlencode( '橄欖皂' ) ),
        '+product:product_cat=t71', '+*:product_cat=t71',
        '+product:product_cat=59', '+*:product_cat=59', '+product:product_cat=soap', '+*:product_cat=soap', '+product:product_cat=t70', '+*:product_cat=t70',
        '+product:product_tag=61', '+*:product_tag=61', '+product:product_tag=new', '+*:product_tag=new', '+product:product_tag=t72', '+*:product_tag=t72',
    ], $listed, 'the lists a product appears in, with the parent category' );
    $child = new WP_Post( 13, 'page' );
    $child->post_parent = 80;
    expect_same( [ '+page', '+*', '+page^80', '+*^80' ], Tags::listTags( $child ), 'the lists a child page appears in' );
    // 兩端的寫法相同：以編號、slug 或 term_taxonomy_id 指定它的分類或上層分類的清單都找得到。
    foreach ( [ [ 60, 'term_id' ], [ '橄欖皂', 'slug' ], [ rawurlencode( '橄欖皂' ), 'slug' ], [ 71, 'term_taxonomy_id' ], [ '59', 'id' ], [ 'SOAP', 'slug' ], [ 70, 'term_taxonomy_id' ] ] as [ $term, $field ] ) {
        $tag = page( static fn () => do_action( 'parse_query', new WP_Query( [ 'post_type' => 'product' ], false, [ [ 'taxonomy' => 'product_cat', 'terms' => $term, 'field' => $field ] ] ) ) );
        if ( $field === 'slug' && str_contains( (string) $term, '%' ) ) {
            // 已經編碼的 slug：WordPress 的 sanitize_title() 不會再編碼一次，這裡的替身會，不比較。
            continue;
        }
        expect_same( true, in_array( $tag, $listed, true ), 'a list by ' . $field . ' ' . $term . ' is found (' . $tag . ')' );
    }

    $finished = true;
    echo "Cache tag checks passed.\n";
}
