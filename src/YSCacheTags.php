<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 快取標籤：產生共用快取頁時，記下這一頁顯示了哪些文章與商品、列出哪一類清單、連到哪些網址；內容改變之後由排程查出這些頁面清除
 *（YSCacheTagIndex）。只加清除：YSCacheInvalidation 推算的網址照舊清除，記不到標籤的頁面就和沒有標籤時相同。
 *
 * 標籤（索引裡以空白分隔）：
 * - 12、12c、12p、12cp：顯示了編號 12 的內容；c 是內文或摘要，p 是價格或購買按鈕。沒有自己頁面的內容（圖庫、電子書）由短碼以編號載入時也是。
 * - ~雜湊、~雜湊p：最後的 HTML 裡有連到這個路徑的連結；p 表示連結之後、下一個連結之前有價格（商品卡片）。
 * - +product、+product:product_cat=59、+page^80、+*：列出這一類內容的清單（新內容上架時可能出現）。
 * - $product：依價格或評價決定的商品清單（特價，依價格或評價排序）。
 * - =faq：查詢了沒有自己頁面的類型（常見問題、合作夥伴，見 YSCacheInvalidation::embeddedType()）。內容只印在這一頁裡，不看查詢的條件，
 *   那個類型的任何一筆改變都要更新這一頁。
 */
final class YSCacheTags {
    /** 一頁最多記幾篇內容、幾個連結、幾個清單。超過的不記：HTML 網站地圖、上千個連結的選單不會因此每次變更都被找到。 */
    private const MAX_SHOWN = 1000;
    private const MAX_LINKS = 1000;
    private const MAX_LISTS = 200;
    /** 查詢指定的編號（post__in）與詞彙最多記幾個。 */
    private const MAX_FIXED = 100;
    private const MAX_TERMS = 50;

    private const CONTENT = 1;
    private const PRICE = 2;

    private static bool $recording = false;
    /** 這次渲染顯示的內容：編號 => CONTENT、PRICE 的位元和。 */
    private static array $shown = [];
    /** 這次渲染的清單標籤 => true。 */
    private static array $lists = [];
    /** 讀過自訂欄位的編號 => true。 */
    private static array $read = [];

    /** 這次渲染可能寫入共用快取：開始記錄。掛鉤一律原值傳回，只記下編號。 */
    public static function start(): void {
        if ( self::$recording ) {
            return;
        }
        self::$recording = true;
        self::$shown = [];
        self::$lists = [];
        self::$read = [];
        add_action( 'the_post', [ self::class, 'sawPost' ], PHP_INT_MAX, 1 );
        add_action( 'ys_cache_shows_post', [ self::class, 'declared' ], 10, 1 );
        add_filter( 'get_the_excerpt', [ self::class, 'sawExcerpt' ], PHP_INT_MAX, 2 );
        add_filter( 'the_content', [ self::class, 'sawContent' ], PHP_INT_MAX, 1 );
        add_filter( 'post_thumbnail_id', [ self::class, 'sawThumbnail' ], PHP_INT_MAX, 2 );
        foreach ( [ 'woocommerce_product_get_description', 'woocommerce_product_get_short_description' ] as $hook ) {
            add_filter( $hook, [ self::class, 'sawDescription' ], PHP_INT_MAX, 2 );
        }
        foreach ( [ 'woocommerce_product_title', 'woocommerce_product_get_image_id' ] as $hook ) {
            add_filter( $hook, [ self::class, 'sawProduct' ], PHP_INT_MAX, 2 );
        }
        add_filter( 'woocommerce_get_price_html', [ self::class, 'sawPrice' ], PHP_INT_MAX, 2 );
        // 加購、向上銷售與短碼先問商品要不要顯示：下架或缺貨隱藏的也記，恢復時才找得到這一頁。
        add_filter( 'woocommerce_product_is_visible', [ self::class, 'sawVisibility' ], PHP_INT_MAX, 2 );
        add_filter( 'render_block', [ self::class, 'sawBlock' ], PHP_INT_MAX, 2 );
        add_filter( 'do_shortcode_tag', [ self::class, 'sawShortcodeTag' ], PHP_INT_MAX, 3 );
        add_filter( 'get_post_metadata', [ self::class, 'sawMeta' ], PHP_INT_MAX, 2 );
        add_action( 'parse_query', [ self::class, 'sawQuery' ], PHP_INT_MAX, 1 );
        add_filter( 'woocommerce_shortcode_products_query_results', [ self::class, 'sawShortcode' ], PHP_INT_MAX, 2 );
        add_filter( 'widget_display_callback', [ self::class, 'sawWidget' ], PHP_INT_MAX, 2 );
    }

    public static function recording(): bool {
        return self::$recording;
    }

    public static function sawPost( $post ): void {
        self::note( is_object( $post ) ? ( $post->ID ?? 0 ) : $post );
    }

    /** ys_cache_shows_post 動作：佈景或外掛自己宣告這一頁顯示了某篇內容（文章或編號）。看不出印了哪些部分，內文與價格都算。 */
    public static function declared( $post ): void {
        self::note( is_object( $post ) ? ( $post->ID ?? 0 ) : $post, self::CONTENT | self::PRICE );
    }

    public static function sawExcerpt( $excerpt, $post = null ) {
        self::note( is_object( $post ) ? ( $post->ID ?? 0 ) : 0, self::CONTENT );
        return $excerpt;
    }

    /** the_content 沒有傳入文章：套用時的全域 $post。 */
    public static function sawContent( $content ) {
        $post = $GLOBALS['post'] ?? null;
        self::note( is_object( $post ) ? ( $post->ID ?? 0 ) : 0, self::CONTENT );
        return $content;
    }

    public static function sawThumbnail( $thumbnail, $post = null ) {
        self::note( is_object( $post ) ? ( $post->ID ?? 0 ) : $post );
        return $thumbnail;
    }

    public static function sawDescription( $description, $product = null ) {
        self::noteProduct( $product, self::CONTENT );
        return $description;
    }

    /** 商品的名稱或圖片。 */
    public static function sawProduct( $value, $product = null ) {
        self::noteProduct( $product );
        return $value;
    }

    public static function sawPrice( $price, $product = null ) {
        self::noteProduct( $product, self::PRICE );
        return $price;
    }

    public static function sawVisibility( $visible, $productId = 0 ) {
        self::note( $productId );
        return $visible;
    }

    /** 指定單一商品的區塊（精選商品等）：商品是草稿時沒有任何輸出，編號只在區塊的屬性裡。 */
    public static function sawBlock( $html, $block = null ) {
        if ( is_array( $block ) && isset( $block['attrs']['productId'] ) ) {
            self::note( $block['attrs']['productId'] );
        }
        return $html;
    }

    /** 短碼的 id 屬性指定的內容（[dflip id="31"]）：是草稿、沒有任何輸出時也記，發佈之後才找得到這一頁。 */
    public static function sawShortcodeTag( $output, $tag = '', $attributes = [] ) {
        self::note( is_array( $attributes ) ? $attributes['id'] ?? 0 : 0 );
        return $output;
    }

    /**
     * 讀了某一筆的自訂欄位：外掛以編號直接載入（get_post()）沒有自己頁面的內容時沒有任何掛鉤，只有讀它的設定時看得出來。一頁讀上千次，
     * 同一個編號只看一次；已經記下整個類型（=faq）時不必再記編號。
     */
    public static function sawMeta( $value, $id = 0 ) {
        if ( is_int( $id ) && ! isset( self::$read[ $id ] ) ) {
            self::$read[ $id ] = true;
            $type = (string) get_post_type( $id );
            if ( YSCacheInvalidation::embeddedType( $type ) && ! isset( self::$lists[ self::embeddedTag( $type ) ] ) ) {
                self::note( $id );
            }
        }
        return $value;
    }

    public static function sawQuery( $query ): void {
        if ( ! $query instanceof \WP_Query || $query->is_main_query() ) {
            return;
        }
        $vars = is_array( $query->query_vars ) ? $query->query_vars : [];
        $terms = $query->tax_query->queries ?? $vars['tax_query'] ?? [];
        self::noteQuery( $vars, is_array( $terms ) ? $terms : [], (bool) $query->is_tax );
    }

    /** WooCommerce 的商品短碼把結果存在 transient，第二次渲染不再查詢：改從短碼自己的查詢參數取得。 */
    public static function sawShortcode( $results, $shortcode = null ) {
        if ( is_object( $shortcode ) && is_callable( [ $shortcode, 'get_query_args' ] ) ) {
            $vars = $shortcode->get_query_args();
            if ( is_array( $vars ) ) {
                self::noteQuery( $vars, is_array( $vars['tax_query'] ?? null ) ? $vars['tax_query'] : [] );
            }
        }
        return $results;
    }

    /**
     * WooCommerce 的商品小工具把整段 HTML 存在物件快取，有 Redis 等持久物件快取時，之後的渲染不再查詢：依小工具的設定記下它的清單。
     * 列出的商品由最後的 HTML 裡的連結找到。
     */
    public static function sawWidget( $instance, $widget = null ) {
        $type = is_object( $widget ) ? $widget->id_base ?? '' : '';
        if ( is_array( $instance ) && in_array( $type, [ 'woocommerce_products', 'woocommerce_top_rated_products' ], true ) ) {
            if ( ( $instance['show'] ?? '' ) === 'onsale' ) {
                self::noteTag( '$product' );
            } else {
                self::noteQuery( [ 'post_type' => 'product', 'orderby' => $type === 'woocommerce_products' ? $instance['orderby'] ?? '' : 'rating' ], [] );
            }
        }
        return $instance;
    }

    private static function note( $id, int $part = 0 ): void {
        $id = is_numeric( $id ) ? (int) $id : 0;
        if ( $id > 0 && ( isset( self::$shown[ $id ] ) || count( self::$shown ) < self::MAX_SHOWN ) ) {
            self::$shown[ $id ] = ( self::$shown[ $id ] ?? 0 ) | $part;
        }
    }

    /** 變體記成它所屬的商品：變更時也以所屬商品查找。 */
    private static function noteProduct( $product, int $part = 0 ): void {
        if ( is_object( $product ) && is_callable( [ $product, 'get_parent_id' ] ) ) {
            self::note( $product->get_parent_id() ?: $product->get_id(), $part );
        }
    }

    private static function noteTag( string $tag ): void {
        if ( isset( self::$lists[ $tag ] ) || count( self::$lists ) < self::MAX_LISTS ) {
            self::$lists[ $tag ] = true;
        }
    }

    /**
     * 一個次要查詢找的是哪些內容：
     * - 指定一篇（p、page_id）或一組固定的編號（post__in）：記成顯示這些編號，目前沒列出來的也記（下架或缺貨隱藏的商品恢復時才找得到）。
     *   編號比要顯示的多時（隨機相關商品要 100 個只顯示 4 個）不記，實際顯示的由其他掛鉤記下。WooCommerce 的特價清單記 $product。
     * - 沒有自己頁面的類型只記類型（=faq），以名稱指定的也是。
     * - 其他類型以名稱指定的單一內容不記。
     * - 其他是清單：新內容上架時可能出現。看不懂或寬鬆的條件（OR、NOT IN、名稱、meta）當成沒有限制，寧可多清。
     */
    private static function noteQuery( array $vars, array $terms, bool $anyType = false ): void {
        foreach ( [ 'p', 'page_id' ] as $single ) {
            if ( ! empty( $vars[ $single ] ) ) {
                self::note( $vars[ $single ] );
                return;
            }
        }
        $types = array_filter( (array) ( $vars['post_type'] ?? '' ), static fn ( $type ): bool => is_string( $type ) && $type !== '' );
        $types = $types === [] ? [ $anyType ? '*' : 'post' ] : ( in_array( 'any', $types, true ) ? [ '*' ] : $types );
        foreach ( $types as $type ) {
            if ( YSCacheInvalidation::embeddedType( $type ) ) {
                self::noteTag( self::embeddedTag( $type ) );
            }
        }
        foreach ( [ 'attachment_id', 'name', 'pagename' ] as $single ) {
            if ( ! empty( $vars[ $single ] ) ) {
                return;
            }
        }
        $types = array_filter( $types, static fn ( string $type ): bool => $type === '*' || is_post_type_viewable( $type ) );
        if ( $types === [] ) {
            return;
        }
        $product = in_array( 'product', $types, true );
        if ( ! empty( $vars['post__in'] ) ) {
            $ids = array_filter( array_map( 'intval', array_filter( (array) $vars['post__in'], 'is_numeric' ) ), static fn ( int $id ): bool => $id > 0 );
            if ( $product && self::onSale( $ids ) ) {
                self::noteTag( '$product' );
            } elseif ( count( $ids ) <= self::MAX_FIXED && self::showsAll( $vars, count( $ids ) ) ) {
                foreach ( $ids as $id ) {
                    self::note( $id );
                }
            }
            return;
        }
        if ( $product && self::byValue( $vars ) ) {
            self::noteTag( '$product' );
        }
        $parent = is_numeric( $vars['post_parent'] ?? null ) ? (int) $vars['post_parent'] : 0;
        $limits = $parent > 0 ? [ '^' . $parent ] : self::termLimits( $terms );
        foreach ( $types as $type ) {
            foreach ( $limits === [] ? [ '' ] : $limits as $limit ) {
                self::noteTag( '+' . $type . $limit );
            }
        }
    }

    /** 這個查詢會把 $count 篇全部列出來。 */
    private static function showsAll( array $vars, int $count ): bool {
        $limit = is_numeric( $vars['posts_per_page'] ?? null ) ? (int) $vars['posts_per_page'] : 0;
        $limit = $limit !== 0 ? $limit : (int) get_option( 'posts_per_page', 10 );
        return ! empty( $vars['nopaging'] ) || $limit < 0 || $limit >= $count;
    }

    /**
     * 這組固定編號就是 WooCommerce 目前的特價商品；目前沒有特價時兩邊都是空的。列出特價商品的查詢之前，wc_get_product_ids_on_sale() 剛把結果
     * 寫進這個 transient。不呼叫那個函式：儲存商品或扣庫存會刪掉 transient，其他查詢（指定編號的商品）會因此多算一次全店的特價商品。
     */
    private static function onSale( array $ids ): bool {
        $onSale = get_transient( 'wc_products_onsale' );
        return is_array( $onSale ) && count( $ids ) === count( $onSale ) && array_diff( array_map( 'intval', $onSale ), $ids ) === [];
    }

    /** 清單依價格或評價排序（WooCommerce 的 orderby=price、rating，或以它們的 meta 排序）。 */
    private static function byValue( array $vars ): bool {
        $order = $vars['orderby'] ?? '';
        $order = is_array( $order ) ? implode( ' ', array_keys( $order ) ) . ' ' . implode( ' ', array_filter( $order, 'is_string' ) ) : ( is_string( $order ) ? $order : '' );
        return str_contains( $order, 'price' ) || str_contains( $order, 'rating' )
            || in_array( $vars['meta_key'] ?? '', [ '_price', '_sale_price', '_regular_price', '_wc_average_rating' ], true );
    }

    /**
     * 分類條件換成標籤的後綴（:分類法=詞彙）：最外層是 AND 時，第一個可公開瀏覽分類法的 IN（或 AND）條件；有多個詞彙時各一個。
     * 詞彙照查詢的寫法（編號、slug 或 term_taxonomy_id）記下，不另外查詢；變更時把文章的詞彙三種寫法都列出來（listTags()）。
     *
     * @return string[] 空陣列表示沒有可用的限制。
     */
    private static function termLimits( array $queries ): array {
        $relation = is_string( $queries['relation'] ?? null ) ? strtoupper( $queries['relation'] ) : 'AND';
        $clauses = array_filter( $queries, 'is_array' );
        if ( $relation !== 'AND' && count( $clauses ) > 1 ) {
            return [];
        }
        foreach ( $clauses as $clause ) {
            $taxonomy = $clause['taxonomy'] ?? '';
            $operator = is_string( $clause['operator'] ?? null ) ? strtoupper( $clause['operator'] ) : 'IN';
            $field = $clause['field'] ?? 'term_id';
            if ( ! is_string( $taxonomy ) || ! in_array( $field, [ 'term_id', 'id', 'slug', 'term_taxonomy_id' ], true )
                || ! in_array( $operator, [ 'IN', 'AND' ], true ) || ! is_taxonomy_viewable( $taxonomy ) ) {
                continue;
            }
            $limits = [];
            foreach ( (array) ( $clause['terms'] ?? [] ) as $term ) {
                $term = is_scalar( $term ) ? ( $field === 'slug' ? sanitize_title( (string) $term ) : (string) (int) $term ) : '';
                if ( $term === '' || $term === '0' ) {
                    return [];
                }
                $limits[ self::termLimit( $taxonomy, $field === 'term_taxonomy_id' ? 't' . $term : $term ) ] = true;
            }
            if ( $limits !== [] && count( $limits ) <= self::MAX_TERMS ) {
                return array_map( 'strval', array_keys( $limits ) );
            }
        }
        return [];
    }

    private static function termLimit( string $taxonomy, string $term ): string {
        return ':' . $taxonomy . '=' . strtolower( (string) preg_replace( '/\s+/', '', $term ) );
    }

    /** 查詢了沒有自己頁面的類型的標籤。 */
    public static function embeddedTag( string $type ): string {
        return '=' . $type;
    }

    /**
     * 顯示了這篇內容的標籤。$part 是空字串時不限部分，c 是內文或摘要，p 是價格或購買按鈕。
     *
     * @return string[]
     */
    public static function shownTags( int $id, string $part = '' ): array {
        $parts = match ( $part ) {
            'c' => [ 'c', 'cp' ],
            'p' => [ 'p', 'cp' ],
            default => [ '', 'c', 'p', 'cp' ],
        };
        return array_map( static fn ( string $letters ): string => $id . $letters, $parts );
    }

    /**
     * 連到這個網址的標籤；$priced 為 true 時只要連結之後有價格的。不是本站網址、首頁或靜態檔時是空陣列。
     *
     * @return string[]
     */
    public static function linkTags( string $url, bool $priced = false ): array {
        $hash = self::linkHash( $url );
        return $hash === '' ? [] : ( $priced ? [ '~' . $hash . 'p' ] : [ '~' . $hash, '~' . $hash . 'p' ] );
    }

    /**
     * 這篇內容會出現在哪些清單裡（上架、改日期、加入分類時查找）：它的類型，不限分類與它的每個分類（含上層），上層頁面。
     *
     * @return string[]
     */
    public static function listTags( \WP_Post $post ): array {
        $type = $post->post_type;
        $limits = [ '' ];
        if ( (int) $post->post_parent > 0 ) {
            $limits[] = '^' . (int) $post->post_parent;
        }
        foreach ( get_object_taxonomies( $type ) as $taxonomy ) {
            if ( ! is_string( $taxonomy ) || ! is_taxonomy_viewable( $taxonomy ) ) {
                continue;
            }
            $terms = get_the_terms( $post, $taxonomy );
            foreach ( is_array( $terms ) ? $terms : [] as $term ) {
                $list = $term instanceof \WP_Term ? [ $term ] : [];
                foreach ( $list === [] ? [] : get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) as $ancestor ) {
                    $list[] = get_term( (int) $ancestor, $taxonomy );
                }
                foreach ( $list as $item ) {
                    if ( $item instanceof \WP_Term ) {
                        array_push( $limits, self::termLimit( $taxonomy, (string) $item->term_id ), self::termLimit( $taxonomy, (string) $item->slug ),
                            self::termLimit( $taxonomy, 't' . $item->term_taxonomy_id ) );
                    }
                }
            }
        }
        $tags = [];
        foreach ( $limits as $limit ) {
            array_push( $tags, '+' . $type . $limit, '+*' . $limit );
        }
        return $tags;
    }

    /** 這一頁的標籤，以空白分隔；沒有在記錄或沒有任何標籤時是空字串。 */
    public static function tags( string $html ): string {
        if ( ! self::$recording ) {
            return '';
        }
        // 購買按鈕：不顯示價格的 [add_to_cart] 只有按鈕帶著商品編號，缺貨時按鈕要換成「查看內容」。
        if ( preg_match_all( '~\sdata-product[_-]id\s*=\s*["\']?(\d{1,18})(?!\d)~i', $html, $buttons ) ) {
            foreach ( $buttons[1] as $id ) {
                self::note( $id, self::PRICE );
            }
        }
        $tags = [];
        foreach ( self::$shown as $id => $parts ) {
            $tags[] = $id . ( $parts & self::CONTENT ? 'c' : '' ) . ( $parts & self::PRICE ? 'p' : '' );
        }
        foreach ( array_slice( self::links( $html ), 0, self::MAX_LINKS, true ) as $hash => $priced ) {
            $tags[] = '~' . $hash . ( $priced ? 'p' : '' );
        }
        return implode( ' ', [ ...$tags, ...array_map( 'strval', array_keys( self::$lists ) ) ] );
    }

    /**
     * HTML 裡所有站內連結（<a> 的 href，含沒有引號的寫法）：路徑雜湊 => 連結之後、下一個連結之前有沒有 WooCommerce 的價格。
     *
     * @return array<string,bool>
     */
    private static function links( string $html ): array {
        $links = [];
        $seen = [];
        $parts = preg_split( '~<a\s~i', $html );
        foreach ( array_slice( is_array( $parts ) ? $parts : [], 1 ) as $part ) {
            if ( preg_match( '~\A(?:[^>]*?\s)?href\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'<>]+))~i', $part, $match ) !== 1 ) {
                continue;
            }
            $url = $match[ count( $match ) - 1 ];
            $hash = $seen[ $url ] ??= self::linkHash( $url );
            if ( $hash !== '' ) {
                $links[ $hash ] = ( $links[ $hash ] ?? false ) || str_contains( $part, 'Price-amount' );
            }
        }
        return $links;
    }

    /**
     * 一個連結的路徑雜湊：本站（home 選項的主機或語言網域，不看協定）或以 / 開頭的網址，去掉查詢字串與片段、解碼、去尾斜線、英文
     * 字母小寫後，md5 取 6 個字元（36 位元；偶爾相撞只會多清一頁）。首頁、靜態檔、wp-admin、REST 與 feed 回傳空字串。
     */
    private static function linkHash( string $url ): string {
        $url = trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        $url = substr( $url, 0, strcspn( $url, '?#' ) );
        if ( preg_match( '~\A(?:https?:)?//([^/]*)(.*)\z~is', $url, $parts ) === 1 ) {
            if ( ! in_array( strtolower( $parts[1] ), self::site()['hosts'], true ) ) {
                return '';
            }
            $url = $parts[2];
        }
        if ( $url === '' || $url[0] !== '/' ) {
            return '';
        }
        $path = self::normalized( $url );
        if ( $path === '' || $path === self::site()['home']
            || preg_match( '~/(?:wp-(?:admin|content|includes|json)(?:/|\z)|wp-login\.php\z|xmlrpc\.php\z|feed\z)|\.(?:css|js|json|xml|txt|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|pdf|zip|mp[34]|webm)\z~', $path ) === 1 ) {
            return '';
        }
        return substr( strtr( base64_encode( md5( $path, true ) ), '+/', '-_' ), 0, 6 );
    }

    private static function normalized( string $path ): string {
        return strtr( rtrim( rawurldecode( $path ), '/' ), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
    }

    /**
     * 網站本身的主機（含連接埠）、語言網域，以及首頁的路徑（WordPress 裝在子目錄時是 /blog，否則是空字串）。取自 home 選項，
     * 不受多語外掛改寫 home_url() 影響。
     *
     * @return array{hosts:string[],home:string}
     */
    private static function site(): array {
        static $site = null, $for = null;
        $home = (string) get_option( 'home', '' );
        if ( $site === null || $for !== $home ) {
            $parts = wp_parse_url( $home );
            $host = strtolower( ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) );
            $site = [ 'hosts' => [ $host, ...YSCacheIntegrations::languageHosts() ], 'home' => self::normalized( $parts['path'] ?? '' ) ];
            $for = $home;
        }
        return $site;
    }
}
