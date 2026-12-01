<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 寫入端的網址別名判斷：只寫入 WordPress 解析出的內容「自己的網址」。
 *
 * WordPress 以網址裡的 slug 與頁碼找內容時會先正規化，所以同一個內容有很多種寫法都能開啟：
 * - slug：分類與 YS CART 的網址會把重音字母換成英文字母，並去掉零寬字元與破折號（sanitize_title() 的 save 情境，
 *   例如 /category/uncategorized%e2%80%8b/）。
 * - 單篇內容只以自己的 slug 查詢：網址裡的分類段（%category%、自訂文章類型的 %分類%）、日期段沒補 0、數字型網址的前置 0，
 *   寫什麼都會顯示同一篇；附件規則也不檢查上層那一段（/任何字/附件/）。
 * - 階層式分類只以最後一段查詢（/category/任何字/子分類/）。
 * - 頁碼以 absint() 讀取：/page/01/、/page/0/、/page/1/ 與 /page2/ 都會顯示內容；留言分頁超過最後一頁也會顯示。
 * - slug、文章 ID 或日期是 0 時當成沒有指定（/category/任何字/0/、/archives/000/、/0000/、/2026/00/），改顯示首頁或上一層彙整。
 * - 靜態首頁以自己的 slug 開啟時（/home/page/2/）顯示首頁，但正式網址是 /。
 * 每一種寫法各自是一個快取鍵，也各自是一個清除群組。如果寫入，外人就能無限產生共用副本、擠掉其他頁面，
 * 下架或清除正式網址時也清不到這些副本。
 *
 * 讀取器在 WordPress 載入前分不出這些別名與舊版 WordPress 存下的 slug，因為兩者含有同樣的編碼字元，所以改由寫入端判斷。
 * WordPress 從網址解析出的查詢變數（$wp->query_vars）解碼後，必須與找到的內容存的 slug（也解碼）完全相同。
 * 查詢變數保持網址上的寫法：一般伺服器（Apache、nginx、LiteSpeed）上是百分比編碼的原樣，有 PATH_INFO 時是解碼後的文字，
 * 所以兩邊一律解碼再比較。這些查詢變數還沒經過 WP_Query 清理；外掛在 request 篩選器改過的值，以改過的為準。
 * 舊文章存的 slug 就是它的固定網址，照常寫入。
 * 這裡只檢查 WordPress 核心與 YS CART 以 slug 查詢的變數，其他外掛的路由與端點（例如 /amp/）照常快取；
 * 端點後面帶了值（/amp/任何字/）時不寫入，外掛可用 ys_cache_endpoint_value_allowed 篩選器放行。
 * 有些外掛（例如 Permalink Manager）會移除 WordPress 的標準轉址，所以 WordPress 本來會轉走的寫法（單篇文章的 /page/N/、
 * 關閉分頁留言時的 comment-page-N）也在這裡判斷，不依賴轉址。
 */
final class YSCacheAliases {

    /**
     * 這次渲染的網址是別名寫法時回傳 true（不寫入早期快取）。
     *
     * @param string $path 讀取器的標準路徑（訪客請求網址的路徑部分，十六進位小寫）。
     */
    public static function isAlias( string $path ): bool {
        global $wp;
        if ( ! is_object( $wp ) || ! isset( $wp->query_vars ) || ! is_array( $wp->query_vars ) ) {
            return false;
        }
        $vars = $wp->query_vars;
        $request = (string) ( $wp->request ?? '' );
        $rule = (string) ( $wp->matched_rule ?? '' );
        return self::zeroAlias( $vars ) || self::dateAlias( $vars ) || self::pageAlias( $vars, $rule, $request )
            || self::endpointAlias( $vars, $rule, (string) ( $wp->matched_query ?? '' ) )
            || self::objectAlias( $vars, $path, $request ) || self::ysCartAlias( $vars );
    }

    /**
     * slug 或 ID 是 0 的網址：WordPress 以 empty() 判斷 slug，"0" 等於沒有指定，於是丟掉這個條件，改顯示首頁或文章列表
     * （/category/0/、/product-category/任意/0/、/type/0/）；p、page_id 以 absint() 讀取，/archives/000/ 也是首頁。
     * WordPress 不會產生這種網址，slug 為 0 的內容它自己也開不了，所以不會擋到正式網址。階層式分類只看最後一段。
     */
    private static function zeroAlias( array $vars ): bool {
        foreach ( [ 'p', 'page_id' ] as $name ) {
            $value = self::text( $vars[ $name ] ?? '' );
            if ( $value !== null && preg_match( '~\A0+\z~', $value ) === 1 ) {
                return true;
            }
        }
        $names = [ 'name', 'pagename', 'attachment', 'category_name', 'tag', 'author_name', 'post_format', 'term' ];
        $objects = array_merge(
            function_exists( 'get_taxonomies' ) ? array_values( (array) get_taxonomies( [], 'objects' ) ) : [],
            function_exists( 'get_post_types' ) ? array_values( (array) get_post_types( [], 'objects' ) ) : []
        );
        foreach ( $objects as $object ) {
            if ( is_object( $object ) && is_string( $object->query_var ?? null ) && $object->query_var !== '' ) {
                $names[] = $object->query_var;
            }
        }
        foreach ( array_unique( $names ) as $name ) {
            $value = self::text( $vars[ $name ] ?? '' );
            if ( $value !== null && $value !== '' ) {
                $parts = explode( '/', rawurldecode( trim( $value, '/' ) ) );
                if ( end( $parts ) === '0' ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 日期：年、月、日有值時必須是正整數，月份 1–12、日期 1–31。WordPress 以 absint() 讀取，0、00、0000 都當成沒有指定，
     * 改顯示上一層彙整或首頁（/0000/ 是首頁、/2026/00/ 是年份彙整），get_year_link() 等連結從來不會這樣寫。
     * 沒補 0 的寫法另外在日期彙整與單篇文章的檢查裡處理。
     */
    private static function dateAlias( array $vars ): bool {
        foreach ( [ 'year' => 9999, 'monthnum' => 12, 'day' => 31 ] as $name => $max ) {
            $value = self::text( $vars[ $name ] ?? '' );
            if ( $value === null || ( $value !== '' && ( preg_match( '~\A[0-9]{1,4}\z~', $value ) !== 1 || (int) $value < 1 || (int) $value > $max ) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 外掛以 add_rewrite_endpoint() 註冊的端點：WordPress 的規則把端點後面的任何文字（含斜線）都當成端點的值，
     * 外掛不看這個值時，/amp/任何字/ 都顯示同一頁，而且不在這篇內容的清除群組。端點本身（值是空的）照常快取。
     * 端點沒有註冊查詢變數（第三個參數是 false）時，值不會進入查詢變數，規則的查詢字串是「&=值」，改從 matched_query 判斷。
     * 有查詢變數時也以 matched_query（WordPress 從網址解析出、request 篩選器之前的值）為準：AMP 這類外掛會把空的端點值
     * 改成 1，/文章/amp/ 本身仍是端點的正式網址。matched_query 沒有這個變數時（例如值來自查詢字串）才看查詢變數。
     */
    private static function endpointAlias( array $vars, string $rule, string $query ): bool {
        global $wp_rewrite;
        $endpoints = is_object( $wp_rewrite ) && is_array( $wp_rewrite->endpoints ?? null ) ? $wp_rewrite->endpoints : [];
        $matched = [];
        if ( $query !== '' ) {
            parse_str( $query, $matched );
        }
        foreach ( $endpoints as $endpoint ) {
            if ( ! is_array( $endpoint ) ) {
                continue;
            }
            $name = is_string( $endpoint[2] ?? null ) ? $endpoint[2] : '';
            if ( $name === '' ) {
                // 沒有查詢變數的端點：規則以「端點名稱(/(.*))?/?$」結尾，值在 matched_query 裡名稱為空的那一段。
                $label = is_string( $endpoint[1] ?? null ) ? $endpoint[1] : '';
                if ( $label === '' || ! str_ends_with( $rule, $label . '(/(.*))?/?$' )
                    || preg_match( '~(?:\A|&)=([^&]+)~', $query, $match ) !== 1 ) {
                    continue;
                }
                if ( ! apply_filters( 'ys_cache_endpoint_value_allowed', false, $label, $match[1] ) ) {
                    return true;
                }
                continue;
            }
            if ( array_key_exists( $name, $matched ) ) {
                $value = self::text( $matched[ $name ] );
            } elseif ( array_key_exists( $name, $vars ) ) {
                $value = self::text( $vars[ $name ] );
            } else {
                continue;
            }
            if ( $value === null || ( $value !== '' && ! apply_filters( 'ys_cache_endpoint_value_allowed', false, $name, $value ) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 頁碼不是 WordPress 產生的寫法：有前置 0、是 0、第 1 頁也帶頁碼（/page/1/），或分頁規則少了斜線（/page2/）。
     * WordPress 的分頁規則是 <分頁前綴>/?([0-9]{1,})，但它產生的連結一律是 /page/2/。
     */
    private static function pageAlias( array $vars, string $rule, string $request ): bool {
        global $wp_rewrite;
        foreach ( [ 'paged', 'page', 'cpage' ] as $name ) {
            $value = self::text( $vars[ $name ] ?? '' );
            if ( $value === null ) {
                return true;
            }
            $value = trim( $value, '/' );
            if ( $value !== '' && ( preg_match( '~\A[1-9][0-9]*\z~', $value ) !== 1 || ( $name === 'paged' && $value === '1' ) ) ) {
                return true;
            }
        }
        $paged = trim( (string) self::text( $vars['paged'] ?? '' ), '/' );
        $base = is_object( $wp_rewrite ) && is_string( $wp_rewrite->pagination_base ?? null ) ? $wp_rewrite->pagination_base : '';
        return $paged !== '' && $base !== '' && str_contains( $rule, $base . '/?' )
            && preg_match( '#(?:\A|/)' . preg_quote( $base, '#' ) . '/' . $paged . '\z#', trim( $request, '/' ) ) !== 1;
    }

    /** WordPress 以 slug 找到的文章、分類或作者：網址裡的 slug 不是它存的 slug（兩邊都解碼後比較）。 */
    private static function objectAlias( array $vars, string $path, string $request ): bool {
        $object = function_exists( 'get_queried_object' ) ? get_queried_object() : null;
        // 留言分頁只屬於單篇內容；分類、日期彙整與首頁帶 comment-page-N 都顯示同一頁。
        if ( trim( (string) self::text( $vars['cpage'] ?? '' ), '/' ) !== '' && ! $object instanceof \WP_Post ) {
            return true;
        }
        if ( $object instanceof \WP_Post ) {
            return self::postAlias( $vars, $object, $path );
        }
        if ( $object instanceof \WP_Term ) {
            return self::termAlias( $vars, $object, $request );
        }
        // 日期彙整沒有查詢物件：get_month_link()、get_day_link() 一律補 0，/2026/9/ 是 /2026/09/ 的別名。
        if ( $object === null && function_exists( 'is_date' ) && is_date() ) {
            foreach ( [ 'year' => 4, 'monthnum' => 2, 'day' => 2, 'hour' => 2, 'minute' => 2, 'second' => 2 ] as $name => $width ) {
                $value = self::text( $vars[ $name ] ?? '' );
                if ( $value === null || ( $value !== '' && preg_match( '~\A[0-9]{' . $width . '}\z~', $value ) !== 1 ) ) {
                    return true;
                }
            }
        }
        if ( $object instanceof \WP_User ) {
            $value = self::text( $vars['author_name'] ?? '' );
            return $value === null || ( $value !== '' && rawurldecode( $value ) !== rawurldecode( (string) $object->user_nicename ) );
        }
        return false;
    }

    /**
     * 文章、頁面、附件與自訂文章類型。
     * - 附件只接受它自己的固定網址：附件規則不檢查上層那一段，階層式文章類型底下的附件又會把上層併進 name。
     * - p、page_id（數字型固定網址 /archives/123 等）必須就是內容的 ID，/archives/0123 是別名。
     * - name、pagename 與文章類型自己的查詢變數必須是它的 slug；階層式的頁面與文章類型比對含上層的完整路徑（get_page_uri()）。
     * - 網址裡的分類段、日期段與留言分頁另外檢查（WP_Query 查單篇內容時不看分類與頁數）。
     */
    private static function postAlias( array $vars, \WP_Post $post, string $path ): bool {
        if ( $post->post_type === 'attachment' ) {
            $link = self::permalinkPath( $post );
            return $link === '' || ! in_array( $link, [ $path, self::parsedPath() ], true );
        }
        // 單篇文章只以 <!--nextpage-->（page 變數）分頁；WordPress 會把 /page/N/ 轉回文章網址，移除標準轉址的外掛下它是別名。
        if ( $post->post_type === 'post' && trim( (string) self::text( $vars['paged'] ?? '' ), '/' ) !== '' ) {
            return true;
        }
        foreach ( [ 'p', 'page_id' ] as $name ) {
            $id = self::text( $vars[ $name ] ?? '' );
            if ( $id === null || ( $id !== '' && $id !== (string) $post->ID ) ) {
                return true;
            }
        }
        // 靜態首頁的正式網址是 /（/page/N/、/comment-page-N/ 以 page_id 查詢）。以自己的 slug 開啟時（/home/page/2/、
        // /home/comment-page-1/，移除標準轉址的外掛下連 /home/ 也算）會寫在 /home 群組，更新首頁時只清 / 群組。
        // YS CART 的商店頁設為首頁時，它的友善網址也帶 pagename，交給下面的 YS CART 檢查。
        if ( self::text( $vars['pagename'] ?? '' ) !== '' && self::text( $vars['ys_ec_product_slug'] ?? '' ) === ''
            && self::text( $vars['ys_ec_category_slug'] ?? '' ) === '' && function_exists( 'get_option' )
            && get_option( 'show_on_front' ) === 'page' && (int) get_option( 'page_on_front' ) === (int) $post->ID ) {
            return true;
        }
        $slug = rawurldecode( (string) $post->post_name );
        $uri = function_exists( 'get_page_uri' ) ? rawurldecode( (string) get_page_uri( $post ) ) : $slug;
        $hierarchical = function_exists( 'is_post_type_hierarchical' ) && is_post_type_hierarchical( (string) $post->post_type );
        $expected = [ 'name' => $hierarchical ? $uri : $slug, 'pagename' => $uri ];
        $type = function_exists( 'get_post_type_object' ) ? get_post_type_object( (string) $post->post_type ) : null;
        if ( is_object( $type ) && is_string( $type->query_var ?? null ) && $type->query_var !== '' ) {
            $expected[ $type->query_var ] = $expected['name'];
        }
        foreach ( $expected as $name => $value ) {
            $requested = self::text( $vars[ $name ] ?? '' );
            if ( $requested === null || ( $requested !== '' && rawurldecode( trim( $requested, '/' ) ) !== $value ) ) {
                return true;
            }
        }
        return self::postTermsAlias( $vars, $post ) || self::postDateAlias( $vars, $post ) || self::commentPageAlias( $vars, $post, $path )
            || self::dottedPermalinkAlias( $post, $path );
    }

    /**
     * 固定網址結構含 . 時（例如 /%postname%.html），WordPress 產生的規則沒有跳脫 .，/hello-worldxhtml 也會顯示同一篇。
     * post 文章類型的網址必須以它的固定網址開頭（後面可接頁碼、留言分頁或端點）。
     */
    private static function dottedPermalinkAlias( \WP_Post $post, string $path ): bool {
        if ( $post->post_type !== 'post' || ! function_exists( 'get_option' ) || ! str_contains( (string) get_option( 'permalink_structure' ), '.' ) ) {
            return false;
        }
        $link = self::permalinkPath( $post );
        if ( $link === '' ) {
            return false;
        }
        foreach ( [ $path, self::parsedPath() ] as $candidate ) {
            if ( str_starts_with( $candidate, $link ) ) {
                return false;
            }
        }
        return true;
    }

    /** 內容固定網址的標準路徑（十六進位小寫）；取不到時回傳空字串。 */
    private static function permalinkPath( \WP_Post $post ): string {
        $link = function_exists( 'get_permalink' ) ? (string) wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH ) : '';
        return $link === '' ? '' : YSCacheEarlyStore::canonicalPath( $link );
    }

    /**
     * WordPress 實際解析的網址路徑（目前的 REQUEST_URI）。外掛可能在解析前改寫它（例如 TranslatePress SEO Pack 把翻譯後的 slug
     * 換回原文），這時固定網址在 wp 階段還是原文寫法，和訪客的網址不同。
     */
    private static function parsedPath(): string {
        $uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
        $uri = function_exists( 'wp_unslash' ) ? (string) wp_unslash( $uri ) : $uri;
        return YSCacheEarlyStore::canonicalPath( (string) parse_url( $uri, PHP_URL_PATH ) );
    }

    /**
     * 單篇內容網址裡的分類段（%category%、自訂文章類型的 %分類%）：WP_Query 查單篇內容時不看分類，網址的分類段寫什麼都會顯示，
     * 所以必須是這篇內容的分類（可帶上層路徑）。
     */
    private static function postTermsAlias( array $vars, \WP_Post $post ): bool {
        if ( ! function_exists( 'get_object_taxonomies' ) || ! function_exists( 'get_the_terms' ) ) {
            return false;
        }
        $taxonomies = get_object_taxonomies( (string) $post->post_type, 'objects' );
        foreach ( is_array( $taxonomies ) ? $taxonomies : [] as $taxonomy ) {
            $name = is_object( $taxonomy ) && is_string( $taxonomy->query_var ?? null ) ? $taxonomy->query_var : '';
            $values = [];
            if ( $name !== '' && array_key_exists( $name, $vars ) ) {
                $values[] = $vars[ $name ];
            }
            if ( is_object( $taxonomy ) && ( $vars['taxonomy'] ?? '' ) === ( $taxonomy->name ?? null ) ) {
                $values[] = $vars['term'] ?? '';
            }
            foreach ( $values as $raw ) {
                $value = self::text( $raw );
                if ( $value === null ) {
                    return true;
                }
                if ( $value === '' ) {
                    continue;
                }
                $assigned = false;
                $terms = get_the_terms( $post, (string) $taxonomy->name );
                foreach ( is_array( $terms ) ? $terms : [] as $term ) {
                    $assigned = $assigned || ( $term instanceof \WP_Term && ! self::termPathAlias( $value, $term ) );
                }
                if ( ! $assigned ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 日期型固定網址（post 文章類型，與 get_permalink() 相同取自發佈日期）：年月日時分秒必須與發佈日期一致，
     * 沒補 0 的寫法（/2026/9/30/hello-world/）也會顯示同一篇，但清除時只清 get_permalink() 的網址。
     */
    private static function postDateAlias( array $vars, \WP_Post $post ): bool {
        if ( $post->post_type !== 'post' ) {
            return false;
        }
        $date = explode( ' ', str_replace( [ '-', ':' ], ' ', (string) $post->post_date ) );
        foreach ( [ 'year', 'monthnum', 'day', 'hour', 'minute', 'second' ] as $index => $name ) {
            $value = self::text( $vars[ $name ] ?? '' );
            if ( $value === null || ( $value !== '' && $value !== ( $date[ $index ] ?? '' ) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 留言分頁：關閉「分頁顯示留言」時 WordPress 會把 comment-page-N 轉回文章網址（移除標準轉址的外掛下就是別名）；
     * 開啟時，超過最後一頁的 comment-page-N 也會顯示同一篇。兩種都不寫入。
     * 訪客網址的最後一段也必須是 comment-page-N，因為清除群組只會去掉這種寫法（YSCacheEarlyStore::groupPath()）：
     * TranslatePress SEO Pack 可以翻譯這一段（/de/hallo-welt/kommentar-seite-1/），外掛也可能改掉留言分頁前綴，
     * 這種副本的清除群組不在文章底下，文章更新、新留言或隱藏文章都清不到。
     */
    private static function commentPageAlias( array $vars, \WP_Post $post, string $path ): bool {
        $page = (int) trim( (string) self::text( $vars['cpage'] ?? '' ), '/' );
        if ( $page < 1 || ! function_exists( 'get_option' ) ) {
            return false;
        }
        if ( preg_match( '~/comment-page-' . $page . '/?\z~', $path ) !== 1 ) {
            return true;
        }
        if ( ! get_option( 'page_comments' ) ) {
            return true;
        }
        if ( $page < 2 || ! function_exists( 'get_comments' ) ) {
            return false;
        }
        // 與 get_comment_pages_count() 相同：串接留言只算最上層的留言，每頁筆數取自設定。
        $args = [ 'post_id' => (int) $post->ID, 'status' => 'approve', 'count' => true ];
        if ( get_option( 'thread_comments' ) ) {
            $args['parent'] = 0;
        }
        return $page > max( 1, (int) ceil( (int) get_comments( $args ) / max( 1, (int) get_option( 'comments_per_page' ) ) ) );
    }

    /**
     * 分類彙整：分類的查詢變數（category_name、tag、自訂分類的 query_var，或 taxonomy 搭配 term）最後一段必須是它的 slug。
     * 階層式分類只以最後一段查詢；網址帶有上層那幾段時，它們也必須是這個分類真正的上層（與 get_term_link() 相同）。
     * 只有最後一段的寫法（/category/子分類/）照常寫入，因為有些外掛以它為正式網址。
     */
    private static function termAlias( array $vars, \WP_Term $term, string $request ): bool {
        // 文章格式：WordPress 在 request 篩選器把 aside 換成 post-format-aside，/type/post-format-aside/ 也會顯示同一頁，
        // 但連結只用 /type/aside/。
        if ( $term->taxonomy === 'post_format' && str_contains( '/' . trim( $request, '/' ) . '/', '/post-format-' ) ) {
            return true;
        }
        $taxonomy = function_exists( 'get_taxonomy' ) ? get_taxonomy( (string) $term->taxonomy ) : null;
        $name = is_object( $taxonomy ) && is_string( $taxonomy->query_var ?? null ) ? $taxonomy->query_var : '';
        $value = $name !== '' ? self::text( $vars[ $name ] ?? '' ) : '';
        if ( $value === '' && ( $vars['taxonomy'] ?? '' ) === $term->taxonomy ) {
            $value = self::text( $vars['term'] ?? '' );
        }
        if ( $value === null ) {
            return true;
        }
        return $value !== '' && self::termPathAlias( $value, $term );
    }

    /** 網址裡的分類路徑（解碼後）不是這個分類：最後一段不是它的 slug，或寫出的上層不是它真正的上層。 */
    private static function termPathAlias( string $value, \WP_Term $term ): bool {
        $parts = explode( '/', rawurldecode( trim( $value, '/' ) ) );
        if ( array_pop( $parts ) !== rawurldecode( (string) $term->slug ) ) {
            return true;
        }
        if ( $parts === [] ) {
            return false;
        }
        $ancestors = [];
        foreach ( array_reverse( (array) get_ancestors( (int) $term->term_id, (string) $term->taxonomy, 'taxonomy' ) ) as $id ) {
            $parent = get_term( (int) $id, (string) $term->taxonomy );
            $ancestors[] = $parent instanceof \WP_Term ? rawurldecode( (string) $parent->slug ) : '';
        }
        return $parts !== $ancestors;
    }

    /**
     * YS CART 的友善網址（/<前綴>/<slug>/、/<前綴>/category/<slug>/），它的路由規則接受任何字元：
     * - 商品頁先以網址裡的值找商品，找不到再以 sanitize_title() 後的值找（與 YSProductDetailShortcode 相同），
     *   所以 /shop/abc%e2%80%91soap/ 也會顯示 abc-soap；
     * - 分類頁只以完整的值找分類（與 YSProductListShortcode 相同），找不到時顯示整個商店。
     * 網址裡的值解碼後，必須是找到的商品或分類存的 slug（查詢 YS CART 時與 YS CART 一樣用原值）。
     * YS CART 的類別不存在時無法判斷，照常寫入。
     * YS CART 3 的「溫層＋分類」友善路徑（/<前綴>/<溫層>/category/<分類>/，預設關閉）先不寫入：
     * 溫層是否存在由附加元件判斷，寫入端無從確認，分類下架時也清不到這些副本。
     */
    private static function ysCartAlias( array $vars ): bool {
        $product = self::text( $vars['ys_ec_product_slug'] ?? '' );
        $category = self::text( $vars['ys_ec_category_slug'] ?? '' );
        if ( $product === null || $category === null || self::text( $vars['ys_ec_temperature_path'] ?? '' ) !== '' ) {
            return true;
        }
        if ( $product !== '' ) {
            $slug = self::ysCartProductSlug( $product );
            return $slug !== null && $slug !== rawurldecode( $product );
        }
        if ( $category !== '' ) {
            $slug = self::ysCartCategorySlug( $category );
            return $slug !== null && $slug !== rawurldecode( $category );
        }
        return false;
    }

    /** @return string|null YS CART 商品頁會顯示的商品存的 slug（解碼後）；找不到時回傳空字串，無法判斷時回傳 null。 */
    private static function ysCartProductSlug( string $value ): ?string {
        $model = 'YangSheep\Ecommerce\Models\YSProduct';
        if ( ! is_callable( [ $model, 'find_by_slug' ] ) || ! function_exists( 'sanitize_title' ) ) {
            return null;
        }
        $product = $model::find_by_slug( $value );
        if ( ! is_object( $product ) ) {
            $alternate = sanitize_title( $value );
            $product = $alternate !== '' && $alternate !== $value ? $model::find_by_slug( $alternate ) : null;
        }
        return is_object( $product ) ? rawurldecode( (string) ( $product->slug ?? '' ) ) : '';
    }

    /** @return string|null YS CART 分類頁會顯示的可直達分類存的 slug（解碼後）；找不到時回傳空字串，無法判斷時回傳 null。 */
    private static function ysCartCategorySlug( string $value ): ?string {
        global $wpdb;
        $model = 'YangSheep\Ecommerce\Models\YSCategory';
        if ( ! is_object( $wpdb ) || ! is_callable( [ $model, 'table' ] ) || ! is_callable( [ $model, 'reachable_sql' ] ) ) {
            return null;
        }
        $table = (string) $model::table();
        if ( preg_match( '~\A[A-Za-z0-9_]+\z~', $table ) !== 1 ) {
            return null;
        }
        $slug = $wpdb->get_var( $wpdb->prepare(
            "SELECT slug FROM {$table} WHERE slug = %s AND " . (string) $model::reachable_sql() . ' LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
            $value
        ) );
        return is_string( $slug ) ? rawurldecode( $slug ) : '';
    }

    /** 查詢變數的文字值：沒有設定時是空字串；陣列等不是單一值時回傳 null（WordPress 不會從網址路徑產生這種值）。 */
    private static function text( $value ): ?string {
        if ( $value === null || $value === false ) {
            return '';
        }
        return is_string( $value ) ? $value : ( is_int( $value ) ? (string) $value : null );
    }
}
