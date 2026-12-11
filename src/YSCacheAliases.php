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
 * - /embed/ 只對單篇內容有作用：彙整與部落格首頁加 /embed/ 顯示的是一般的彙整頁。
 * 每一種寫法各自是一個快取鍵，也各自是一個清除群組。如果寫入，外人就能無限產生共用副本、擠掉其他頁面，
 * 下架或清除正式網址時也清不到這些副本。
 *
 * 讀取器在 WordPress 載入前分不出這些別名與舊版 WordPress 存下的 slug，因為兩者含有同樣的編碼字元，所以改由寫入端判斷。
 * WordPress 從網址解析出的查詢變數（$wp->query_vars）解碼後，必須與找到的內容存的 slug（也解碼）完全相同。
 * 查詢變數保持網址上的寫法：一般伺服器（Apache、nginx、LiteSpeed）上是百分比編碼的原樣，有 PATH_INFO 時是解碼後的文字，
 * 所以兩邊一律解碼再比較。這些查詢變數還沒經過 WP_Query 清理；外掛在 request 篩選器改過的值，以改過的為準。
 * 舊文章存的 slug 就是它的固定網址，照常寫入。
 * 這裡只檢查 WordPress 核心與 YS CART 以 slug 查詢的變數，其他外掛的路由與端點（例如 /amp/）照常快取；
 * 端點後面帶了值（/amp/任何字/）時不寫入，外掛可用 ys_cache_endpoint_value_allowed 篩選器放行（參數：false、端點的查詢變數
 * 名稱或沒有查詢變數時的端點名稱、解碼後的值）。
 * 有些外掛（例如 Permalink Manager）會移除 WordPress 的標準轉址，所以 WordPress 本來會轉走的寫法（單篇文章的 /page/N/、
 * 關閉分頁留言時的 comment-page-N）也在這裡判斷，不依賴轉址。
 */
final class YSCacheAliases {

    /** parse_request 動作一開始的查詢變數（request 篩選器之後、其他外掛的 parse_request 之前）；沒有記錄時是 null。 */
    private static ?array $requestVars = null;

    /** parse_request 動作時比對到的規則與它當時的樣板（[規則, 樣板]）；沒有記錄時是 null。 */
    private static ?array $requestRule = null;

    /**
     * parse_request 動作（最先執行）：記下這時的查詢變數。request 篩選器已經跑完，外掛改過的值（文章格式的 post-format-aside、
     * 舊版 SEO Pack 翻譯過的分類 slug、Permalink Manager 的自訂網址）都在裡面；Custom Post Type Permalinks 之類的外掛之後才在
     * parse_request 把階層式分類的值縮成最後一段。
     *
     * 也記下比對到的規則這時的樣板：parse_request() 剛讀過規則（$wp_rewrite->rules），不必重讀。Custom Post Type Permalinks 的分類
     * 在文章類型之前註冊時，分類連結的規則不在已存的規則裡：找不到內容時 resolve_term_link() 以 option_rewrite_rules 篩選器暫時放進
     * 規則、重新解析（這個動作會再執行一次），解析完就拿掉，之後再讀規則就找不到這條。
     */
    public static function recordRequest( $wp = null ): void {
        global $wp_rewrite;
        self::$requestVars = is_object( $wp ) && is_array( $wp->query_vars ?? null ) ? $wp->query_vars : null;
        $rule = is_object( $wp ) ? (string) ( $wp->matched_rule ?? '' ) : '';
        $rules = $rule !== '' && is_object( $wp_rewrite ) && is_array( $wp_rewrite->rules ?? null ) ? $wp_rewrite->rules : [];
        self::$requestRule = is_string( $rules[ $rule ] ?? null ) ? [ $rule, $rules[ $rule ] ] : null;
    }

    /**
     * 分類查詢變數被外掛在 parse_request 縮成最後一段時（Custom Post Type Permalinks），取回縮短前的完整路徑，寫錯的上層才看得到。
     * 只在記下的值有上層、最後一段就是現在的值時採用；其他情況（包括 request 篩選器改過的值）以現在的值為準。
     */
    private static function unshortened( string $name, string $value ): string {
        $recorded = $value !== '' && is_array( self::$requestVars ) ? self::text( self::$requestVars[ $name ] ?? '' ) : '';
        if ( $recorded === null || ! str_contains( trim( $recorded, '/' ), '/' ) ) {
            return $value;
        }
        $parts = explode( '/', rawurldecode( trim( $recorded, '/' ) ) );
        return end( $parts ) === rawurldecode( trim( $value, '/' ) ) ? $recorded : $value;
    }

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
        $query = (string) ( $wp->matched_query ?? '' );
        return self::zeroAlias( $vars ) || self::dateAlias( $vars ) || self::pageAlias( $vars, $rule, $request )
            || self::endpointAlias( $vars, $rule, $query ) || self::embedAlias( $vars ) || self::objectAlias( $vars, $path, $request )
            || self::ysCartAlias( $vars );
    }

    /**
     * WordPress 只替單篇內容（或 404）保留 embed：彙整與部落格首頁加 /embed/ 顯示的是一般的彙整頁，卻是另一個快取鍵與清除群組，
     * 清除彙整時清不到。單篇的嵌入頁本來就不寫入（is_embed()）；embed 也是保留的 slug，正式網址不會以 /embed/ 結尾。
     */
    private static function embedAlias( array $vars ): bool {
        if ( ! array_key_exists( 'embed', $vars ) ) {
            return false;
        }
        $value = self::text( $vars['embed'] );
        return ( $value === null || $value !== '' ) && ! ( function_exists( 'is_singular' ) && is_singular() );
    }

    /**
     * 首頁渲染時，規則從網址取出、卻因為不是公開查詢變數而被 WordPress 丟掉的值（WP::parse_request() 只保留 public_query_vars）：
     * 這段網址不影響顯示的內容。例如核心的 .*wp-register.php$（register=true，規則裡的點沒有跳脫），以及非公開卻仍有改寫規則的
     * 文章類型（Elementor 4 的 e_global_class、Greenshift 的 gspbstylebook），任意寫法都顯示首頁（含後面接 /embed/、/wc-api/ 的寫法）。
     * 只在首頁渲染時判斷：停用外掛後殘留的改寫規則、或之後被 request 篩選器覆蓋的規則，matched_query 也可能帶著沒有註冊的變數，
     * 一般頁面不能因此不寫入。
     */
    private static function droppedVarAlias(): bool {
        global $wp;
        $query = is_object( $wp ) ? (string) ( $wp->matched_query ?? '' ) : '';
        if ( $query === '' || ! is_array( $wp->public_query_vars ?? null ) ) {
            return false;
        }
        foreach ( array_keys( self::matchedQuery( $query ) ) as $name ) {
            if ( $name !== '' && ! in_array( $name, $wp->public_query_vars, true ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 解析 matched_query（WordPress 依規則從網址產生、request 篩選器之前的查詢字串）。自己切開而不用 parse_str()：
     * parse_str() 會把名稱裡的 . 與空白換成 _，名稱含這些字元的公開查詢變數會被誤判。值與 WordPress 讀取時一樣以 urldecode() 解碼
     * （保留 WordPress 加上的斜線，與 $wp->query_vars 一致）。
     *
     * @return array<string,string>
     */
    private static function matchedQuery( string $query ): array {
        $vars = [];
        foreach ( explode( '&', $query ) as $pair ) {
            if ( $pair === '' ) {
                continue;
            }
            [ $name, $value ] = array_pad( explode( '=', $pair, 2 ), 2, '' );
            $vars[ urldecode( $name ) ] = urldecode( $value );
        }
        return $vars;
    }

    /**
     * WordPress 當成沒有指定而丟掉的 0：分類的查詢變數（階層式只取最後一段，WP_Tax_Query 再以 array_filter() 丟掉 "0"）與
     * 文章類型的查詢變數（WP::parse_request() 以 empty() 判斷，整個值是 "0" 時丟掉）改顯示首頁或文章列表
     * （/category/0/、/product-category/任意/0/、/type/0/、/product/0/）；p、page_id 以 absint() 讀取，/archives/000/ 也是首頁。
     * 這些 0 的內容 WordPress 自己也開不了，所以不會擋到正式網址。name、pagename、attachment、author_name 不在此列：
     * WP_Query 以 '' !== 判斷，slug 為 0 的文章與附件（標題是 0、檔名 0.jpg）打得開，找不到時 WordPress 回 404。
     */
    private static function zeroAlias( array $vars ): bool {
        foreach ( [ 'p', 'page_id' ] as $name ) {
            $value = self::text( $vars[ $name ] ?? '' );
            if ( $value !== null && preg_match( '~\A0+\z~', $value ) === 1 ) {
                return true;
            }
        }
        $terms = [ 'category_name', 'tag', 'term', 'post_format' ];
        foreach ( function_exists( 'get_taxonomies' ) ? (array) get_taxonomies( [], 'objects' ) : [] as $taxonomy ) {
            if ( is_object( $taxonomy ) && is_string( $taxonomy->query_var ?? null ) && $taxonomy->query_var !== '' ) {
                $terms[] = $taxonomy->query_var;
            }
        }
        foreach ( array_unique( $terms ) as $name ) {
            $value = self::text( $vars[ $name ] ?? '' );
            if ( $value !== null && $value !== '' ) {
                $parts = explode( '/', rawurldecode( trim( $value, '/' ) ) );
                if ( end( $parts ) === '0' ) {
                    return true;
                }
            }
        }
        foreach ( function_exists( 'get_post_types' ) ? (array) get_post_types( [], 'objects' ) : [] as $type ) {
            $name = is_object( $type ) && is_string( $type->query_var ?? null ) ? $type->query_var : '';
            $value = $name !== '' && ! in_array( $name, $terms, true ) ? self::text( $vars[ $name ] ?? '' ) : '';
            if ( $value !== null && $value !== '' && rawurldecode( trim( $value, '/' ) ) === '0' ) {
                return true;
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
        $matched = self::matchedQuery( $query );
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
                // 篩選器一律收到解碼後的文字：matched_query 裡的值經 WordPress 再編碼一次，要解兩次。
                if ( ! apply_filters( 'ys_cache_endpoint_value_allowed', false, $label, rawurldecode( urldecode( $match[1] ) ) ) ) {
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
            if ( $value === null || ( $value !== '' && ! apply_filters( 'ys_cache_endpoint_value_allowed', false, $name, rawurldecode( $value ) ) ) ) {
                return true;
            }
        }
        // 停用外掛後殘留的端點規則（外掛停用時直接 flush_rewrite_rules()，當下端點仍註冊著，規則照樣存回資料庫）：規則仍以
        //「名稱(/(.*))?/?$」結尾，端點的值（matched_query 的最後一個變數；端點另取查詢變數名稱，或沒有查詢變數時名稱是空的）
        // 卻已不是查詢變數，WordPress 丟掉它照樣顯示原內容。這個名稱沒有註冊成端點、值不是空的就是別名；空值是端點本身，照常寫入。
        // 規則重建（例如開啟固定網址設定頁、WooCommerce 更新）後這些規則就消失。
        if ( preg_match( '~(?:\A|/)([^/()]+)\(/\(\.\*\)\)\?/\?\$\z~', $rule, $tail ) === 1 ) {
            $pairs = array_values( array_filter( explode( '&', $query ), static fn ( string $pair ): bool => $pair !== '' ) );
            [ $last, $value ] = array_pad( explode( '=', (string) end( $pairs ), 2 ), 2, '' );
            $last = urldecode( $last );
            $labels = array_map( static fn ( $endpoint ): string => is_array( $endpoint ) && is_string( $endpoint[1] ?? null ) ? $endpoint[1] : '', $endpoints );
            if ( $pairs !== [] && ! in_array( $tail[1], $labels, true ) && ( $last === '' || ! array_key_exists( $last, $vars ) ) && urldecode( $value ) !== '' ) {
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
            $value = self::pageValue( $vars, $name );
            if ( $value === null ) {
                return true;
            }
            if ( $value !== '' && ( preg_match( '~\A[1-9][0-9]*\z~', $value ) !== 1 || ( $name === 'paged' && $value === '1' ) ) ) {
                return true;
            }
        }
        $paged = (string) self::pageValue( $vars, 'paged' );
        $base = is_object( $wp_rewrite ) && is_string( $wp_rewrite->pagination_base ?? null ) ? $wp_rewrite->pagination_base : '';
        return $paged !== '' && $base !== '' && str_contains( $rule, $base . '/?' )
            && preg_match( '#(?:\A|/)' . preg_quote( $base, '#' ) . '/' . $paged . '\z#', trim( $request, '/' ) ) !== 1;
    }

    /** WordPress 以 slug 找到的文章、分類或作者：網址裡的 slug 不是它存的 slug（兩邊都解碼後比較）。 */
    private static function objectAlias( array $vars, string $path, string $request ): bool {
        $object = function_exists( 'get_queried_object' ) ? get_queried_object() : null;
        // 留言分頁只屬於單篇內容；分類、日期彙整與首頁帶 comment-page-N 都顯示同一頁。
        if ( (string) self::pageValue( $vars, 'cpage' ) !== '' && ! $object instanceof \WP_Post ) {
            return true;
        }
        if ( self::homeRender( $vars, $object ) && ( self::droppedVarAlias() || self::homeAlias( $vars, $object, $request ) ) ) {
            return true;
        }
        if ( ! $object instanceof \WP_User && self::authorFallback( $vars ) ) {
            return true;
        }
        if ( $object instanceof \WP_Post ) {
            return self::postAlias( $vars, $object, $path );
        }
        if ( $object instanceof \WP_Term ) {
            return self::termAlias( $vars, $object, $request ) || self::otherTermsAlias( $vars, $object ) || self::archiveRouteAlias( $object, $vars, $path );
        }
        if ( ( $object instanceof \WP_User || $object instanceof \WP_Post_Type ) && self::archiveRouteAlias( $object, $vars, $path ) ) {
            return true;
        }
        // 日期彙整沒有查詢物件：get_month_link()、get_day_link() 一律補 0，/2026/9/ 是 /2026/09/ 的別名。
        if ( $object === null && function_exists( 'is_date' ) && is_date() ) {
            foreach ( [ 'year' => 4, 'monthnum' => 2, 'day' => 2, 'hour' => 2, 'minute' => 2, 'second' => 2 ] as $name => $width ) {
                $value = self::text( $vars[ $name ] ?? '' );
                if ( $value === null || ( $value !== '' && preg_match( '~\A[0-9]{' . $width . '}\z~', $value ) !== 1 ) ) {
                    return true;
                }
            }
            // 停用外掛後殘留的日期彙整路由（例如 /2026/09/events/任意/）：網址要在日期彙整正式網址的清除群組裡。
            if ( self::archiveRouteAlias( null, $vars, $path ) ) {
                return true;
            }
        }
        if ( $object instanceof \WP_User ) {
            $value = self::text( $vars['author_name'] ?? '' );
            return $value === null || ( $value !== '' && rawurldecode( $value ) !== rawurldecode( (string) $object->user_nicename ) );
        }
        return false;
    }

    /**
     * 首頁的其他寫法：WordPress 顯示的是部落格首頁（查詢物件是 null 而且 is_home()），或以 page_on_front 顯示靜態首頁，查詢變數裡
     * 卻只有頁碼（page、paged、cpage），其他變數都沒有值——代表網址的其他部分都被忽略了，例如外掛的規則把整個查詢丟掉。這時網址必須是
     * 首頁本身或它的分頁（<分頁前綴>/N）。已註冊的端點即使值是空的也算有列出的變數（端點本身照常快取）；Polylang 的各語言首頁帶 lang，
     * 也不受影響。部落格首頁的查詢變數剛好是字串 "0" 時一律不寫入：那個變數被它的外掛以 empty() 當成沒有指定，才會退回首頁
     * （WooCommerce 的 /wc-api/v10/、/wc-auth/v1/0/）。只看網址解析出的字串，WordPress 自己設的整數 0 不算。
     */
    private static function homeAlias( array $vars, $object, string $request ): bool {
        global $wp_rewrite, $wp;
        $blog = $object === null;
        $rule = is_object( $wp ) ? (string) ( $wp->matched_rule ?? '' ) : '';
        $matched = is_object( $wp ) ? self::matchedQuery( (string) ( $wp->matched_query ?? '' ) ) : [];
        $endpoints = [];
        foreach ( is_object( $wp_rewrite ) && is_array( $wp_rewrite->endpoints ?? null ) ? $wp_rewrite->endpoints : [] as $endpoint ) {
            if ( ! is_array( $endpoint ) ) {
                continue;
            }
            if ( is_string( $endpoint[2] ?? null ) && $endpoint[2] !== '' ) {
                $endpoints[] = $endpoint[2];
            } elseif ( is_string( $endpoint[1] ?? null ) && $endpoint[1] !== '' && str_ends_with( $rule, $endpoint[1] . '(/(.*))?/?$' ) ) {
                return false;
            }
        }
        $meaningful = false;
        foreach ( $vars as $name => $value ) {
            if ( in_array( $name, [ 'page', 'paged', 'cpage' ], true ) ) {
                continue;
            }
            // 只看網址路徑帶進來的 0（規則取出的值也是 0）：查詢字串或外掛篩選器設的值不算。
            if ( $blog && $value === '0' && ( $matched[ $name ] ?? null ) === '0' ) {
                return true;
            }
            $meaningful = $meaningful || in_array( $name, $endpoints, true ) || ! in_array( $value, [ '', null, false, 0 ], true );
        }
        if ( $meaningful ) {
            return false;
        }
        $base = is_object( $wp_rewrite ) && is_string( $wp_rewrite->pagination_base ?? null ) && $wp_rewrite->pagination_base !== ''
            ? $wp_rewrite->pagination_base : 'page';
        $request = rawurldecode( trim( $request, '/' ) );
        return $request !== '' && preg_match( '~\A' . preg_quote( $base, '~' ) . '/[1-9][0-9]*\z~', $request ) !== 1;
    }

    /**
     * 網址的作者名稱（作者彙整，或 %author% 固定網址的作者段）沒有對應到作者：
     * - WordPress 找不到這個使用者時改以 post_author = 0 查詢，網站上有作者是 0 的文章（命令列或匯入時沒有指定作者）時不回 404，
     *   任何名稱都顯示這些文章。只看主查詢的 SQL：訪客作者外掛（WP Post Author、Co-Authors Plus）換掉這個條件、列出真正的
     *   作者頁時照常寫入；PublishPress Authors 會把 is_author() 改成 false，所以不看它。WordPress 7.0 以前查詢物件是 false。
     * - 網址的寫法與 WordPress 清理後的名稱不同（例如 . 換成 -）：同一位作者的另一種寫法。
     * - 網址的寫法與儲存時的清理（save 情境）結果不同：WordPress 與訪客作者外掛產生的 nicename 都經過這種清理，它會刪掉零寬空白、
     *   軟連字號等字元，查詢時的清理（query 情境）卻保留。Co-Authors Plus 以 save 情境找出訪客作者，/author/guest%e2%80%8b/
     *   也會顯示同一位訪客，而且零寬空白可以重複任意次。直接呼叫 sanitize_title_with_dashes()，不經過可能改值的轉寫外掛。
     * 作者是 WordPress 使用者時由 objectAlias() 比對 user_nicename。
     */
    private static function authorFallback( array $vars ): bool {
        global $wp_query;
        $name = self::text( $vars['author_name'] ?? '' );
        if ( $name === null ) {
            return true;
        }
        if ( $name === '' || ! is_object( $wp_query ) ) {
            return false;
        }
        $sql = is_string( $wp_query->request ?? null ) ? $wp_query->request : '';
        $clean = is_callable( [ $wp_query, 'get' ] ) ? (string) $wp_query->get( 'author_name' ) : '';
        $saved = function_exists( 'sanitize_title_with_dashes' ) ? (string) sanitize_title_with_dashes( $name, '', 'save' ) : '';
        return preg_match( '~\.post_author = 0\)~', $sql ) === 1 || ( $clean !== '' && rawurldecode( $name ) !== rawurldecode( $clean ) )
            || ( $saved !== '' && rawurldecode( $name ) !== rawurldecode( $saved ) );
    }

    /**
     * WordPress 顯示的是首頁：部落格首頁（查詢物件是 null 而且 is_home()），或沒有以 page_id、pagename、p、name 指定的靜態首頁。
     * WooCommerce 的商店頁設為首頁時，首頁顯示的是商品彙整（查詢物件是文章類型），WordPress 也不會把其他寫法轉回首頁，同樣算首頁。
     */
    private static function homeRender( array $vars, $object ): bool {
        if ( $object === null ) {
            return function_exists( 'is_home' ) && is_home();
        }
        if ( $object instanceof \WP_Post_Type ) {
            if ( ! function_exists( 'is_front_page' ) || ! is_front_page() ) {
                return false;
            }
        } elseif ( ! $object instanceof \WP_Post || ! function_exists( 'get_option' ) || get_option( 'show_on_front' ) !== 'page'
            || (int) get_option( 'page_on_front' ) !== (int) $object->ID ) {
            return false;
        }
        foreach ( [ 'page_id', 'pagename', 'p', 'name' ] as $name ) {
            $value = self::text( $vars[ $name ] ?? '' );
            if ( $value === null || $value !== '' ) {
                return false;
            }
        }
        return true;
    }

    /**
     * 網址（或 WordPress 實際解析的網址，都去掉結尾的端點）在內容固定網址的清除群組裡。TranslatePress 各語言的固定網址也算，
     * 與隱藏內容時實際清除的網址相同，取得固定網址時沒有加上語言前綴也不會誤擋。取不到固定網址時回傳 null。
     */
    private static function inPermalinkGroup( \WP_Post $post, string $path, array $vars ): ?bool {
        $link = self::permalinkPath( $post );
        if ( $link === '' ) {
            return null;
        }
        $parsed = self::parsedPath();
        $groups = [ YSCacheEarlyStore::groupPath( self::withoutEndpoint( $path, $vars ) ) ];
        if ( $parsed !== '' ) {
            $groups[] = YSCacheEarlyStore::groupPath( self::withoutEndpoint( $parsed, $vars ) );
        }
        if ( in_array( YSCacheEarlyStore::groupPath( $link ), $groups, true ) ) {
            return true;
        }
        // 數字 slug 的內容（/notices/2026/9/24680/）：群組規則連 slug 都去掉，它的第 2 頁與留言分頁卻在以它為名的群組。網址去掉結尾的
        // 頁碼或 comment-page-N 後就是固定網址時也算（清除固定網址時一併清除這個群組，見 YSCacheEarlyStore::purgeGroups()）。
        if ( self::text( $vars['page'] ?? '' ) !== '' || self::text( $vars['cpage'] ?? '' ) !== '' ) {
            $exact = static fn ( string $value ): string => strtolower( rtrim( rawurldecode( $value ), '/' ) );
            foreach ( array_filter( [ $path, $parsed ] ) as $candidate ) {
                $base = (string) preg_replace( '~/(?:[0-9]+|comment-page-[0-9]+)/?\z~', '', self::withoutEndpoint( $candidate, $vars ) );
                if ( $base !== '' && $exact( $base ) === $exact( $link ) ) {
                    return true;
                }
            }
        }
        if ( class_exists( YSCacheIntegrations::class ) ) {
            $url = (string) get_permalink( $post );
            foreach ( YSCacheIntegrations::translatedUrls( [ $url ] )[ $url ] ?? [] as $variant ) {
                $variantPath = (string) wp_parse_url( (string) $variant, PHP_URL_PATH );
                if ( $variantPath !== '' && in_array( YSCacheEarlyStore::groupPath( YSCacheEarlyStore::canonicalPath( $variantPath ) ), $groups, true ) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 單篇內容不是 WordPress 依規則從網址查到的，而是外掛在之後給的或換掉的。這時網址裡的 slug 檢查不到別名，訪客網址（或 WordPress
     * 實際解析的網址，去掉結尾的端點）必須在內容固定網址的清除群組裡。三種情況：
     * - 沒有任何改寫規則比對到（matched_rule 是空的）：查詢變數來自 request 篩選器或其他外掛的路由。首頁本身就是如此，網址是 /。
     * - 查詢結果裡的物件變數（name、pagename、p、page_id、attachment、文章類型的查詢變數），沒有一個與規則從網址取出的值
     *   （matched_query）相同：request 篩選器改寫了查詢。例如 Rank Math「移除商品前綴」只看最後一段，/任意/商品/schema-preview任意/
     *   也會顯示商品（兩段式的寫法會先被附件規則比對到）；WordPress 解析數字 slug 的文章時也會改寫，正式網址照常寫入。
     * - 查詢變數帶有某個有彙整網址的分類，這個分類卻沒有註冊給查詢到的文章類型：外掛換掉了內容（Elementor 到達頁在 category_name
     *   找不到分類時改顯示同名的到達頁）。到達頁自己的網址在 %category% 結構下也是這樣解析的，所以以群組判斷，而不是一律不寫入。
     *   Polylang 以分類記錄語言（lang，rewrite 是 false），不屬於這種情況。
     * - 規則指定的文章類型不是查到的內容的類型：WordPress 丟掉了不公開的 post_type（publicly_queryable 是 false、query_var 是
     *   false 卻保留改寫規則），只留下 name 或 pagename，另一篇文章或頁面就以這個網址顯示（例如 Simple Custom CSS and JS 的
     *   /custom-css-js/任何文章/）。站台自訂、指定 post_type=page 的規則查到的就是頁面，不受影響。
     * YS CART 的友善網址交給 YS CART 的檢查。
     */
    private static function rewrittenAlias( array $vars, \WP_Post $post, string $path ): bool {
        global $wp;
        if ( ! is_object( $wp ) || self::text( $vars['ys_ec_product_slug'] ?? '' ) !== '' || self::text( $vars['ys_ec_category_slug'] ?? '' ) !== '' ) {
            return false;
        }
        $query = (string) ( $wp->matched_query ?? '' );
        $type = self::matchedQuery( $query )['post_type'] ?? '';
        // 只在 WordPress 丟掉了規則的 post_type（查詢變數裡沒有、或值不同）而查到別種內容時才算：WooCommerce 11 的商店彙整
        // 保留 post_type=product，查詢物件卻是商店頁。
        $dropped = ( $type !== '' && $type !== (string) $post->post_type && (string) self::text( $vars['post_type'] ?? '' ) !== $type )
            || self::droppedCapture( $vars, $query );
        if ( (string) ( $wp->matched_rule ?? '' ) !== '' && ! self::objectVarsRewritten( $vars, $query ) && ! self::foreignTerm( $vars, $post ) && ! $dropped ) {
            return false;
        }
        return self::inPermalinkGroup( $post, $path, $vars ) === false;
    }

    /**
     * 規則從網址取出的值（規則樣板裡是 $matches[N]）被 WordPress 丟掉了：這個變數不是公開查詢變數，request 篩選器也沒有放回，
     * 網址的這一段不影響顯示的內容。停用外掛後殘留的虛擬頁規則（pagename=固定頁&x=$matches[1]、name=$matches[1]&x=$matches[2]），
     * 以及不公開的分類以自訂查詢變數寫進固定網址的規則（前台的 WP_Taxonomy 把 query_var 改成 false）都是這樣。
     * 樣板裡的常數不在網址裡，不算；規則裡寫死的擷取群組也不算（Custom Post Type Permalinks 的 (events)/… => slug=$matches[1]，
     * 值永遠是那段文字）。單篇內容的分類名稱與 taxonomy／term 交給 postTermsAlias()（已指派的其他分類也接受）；名稱是空的（沒有
     * 查詢變數的端點）交給 endpointAlias()。彙整頁（$archive）沒有那種檢查：taxonomy／term 交給 archiveRouteAlias() 的配對判斷，
     * 分類名稱只有現在仍是某個分類的查詢變數時才放過。分類以 query_var=false 或另一個名稱註冊、或前台不公開查詢時，規則寫的
     * 分類名稱（Custom Post Type Permalinks 把 %分類% 換成「分類名稱=」）一定被 WordPress 丟掉，那一段寫什麼都顯示同一頁。
     * 規則的樣板以 parse_request 時記下的為準（recordRequest()）：外掛暫時放進去的規則（Custom Post Type Permalinks 的分類連結）
     * 之後讀不到；沒有記錄或記下的不是這條規則時才重讀已存的規則。
     */
    private static function droppedCapture( array $vars, string $query, bool $archive = false ): bool {
        global $wp, $wp_rewrite;
        $rule = is_object( $wp ) ? (string) ( $wp->matched_rule ?? '' ) : '';
        if ( $rule === '' || $query === '' || ! is_array( $wp->public_query_vars ?? null ) ) {
            return false;
        }
        if ( self::$requestRule !== null && self::$requestRule[0] === $rule ) {
            $source = self::$requestRule[1];
        } else {
            $rules = is_object( $wp_rewrite ) && method_exists( $wp_rewrite, 'wp_rewrite_rules' ) ? $wp_rewrite->wp_rewrite_rules() : [];
            $source = is_array( $rules ) && is_string( $rules[ $rule ] ?? null ) ? $rules[ $rule ] : '';
        }
        $template = (string) preg_replace( '~\A[^?]*\?~', '', $source );
        $captured = [];
        foreach ( explode( '&', $template ) as $pair ) {
            [ $name, $value ] = array_pad( explode( '=', $pair, 2 ), 2, '' );
            if ( $name !== '' && str_contains( $value, '$matches[' ) ) {
                $captured[ urldecode( $name ) ] = true;
            }
        }
        if ( $captured === [] ) {
            return false;
        }
        $taxonomyVars = [ 'taxonomy', 'term' ];
        foreach ( function_exists( 'get_taxonomies' ) ? (array) get_taxonomies( [], 'objects' ) : [] as $taxonomy ) {
            foreach ( $archive ? [ $taxonomy->query_var ?? null ] : [ $taxonomy->name ?? null, $taxonomy->query_var ?? null ] as $name ) {
                if ( is_string( $name ) && $name !== '' ) {
                    $taxonomyVars[] = $name;
                }
            }
        }
        foreach ( self::matchedQuery( $query ) as $name => $value ) {
            if ( $name !== '' && $value !== '' && isset( $captured[ $name ] ) && ! array_key_exists( $name, $vars )
                && ! in_array( $name, $wp->public_query_vars, true ) && ! in_array( $name, $taxonomyVars, true )
                && ! str_contains( $rule, '(' . $value . ')' ) && ! str_contains( $rule, '(' . preg_quote( $value, '~' ) . ')' ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 分類、作者、文章類型與日期彙整的規則有段落不影響顯示的內容時，網址必須在彙整正式網址的清除群組裡（比照單篇的 rewrittenAlias()）：
     * - 規則從網址取出的值被 WordPress 丟掉（droppedCapture()）：停用外掛後殘留的彙整路由，例如 /product-category/x/filter/任意/；
     *   規則寫的分類名稱在前台不是查詢變數（Custom Post Type Permalinks 的目錄層或分類日期規則，分類以 query_var=false 註冊）。
     *   文章類型彙整時，Custom Post Type Permalinks 的分類連結本身（前台可查詢的分類）也算正式網址（droppedTermLinks()）。
     * - 規則有兩組以上 taxonomy=…&term=（自訂文章類型網址帶分類段時，WordPress 替各層目錄產生的規則）：前面幾組被最後一組覆蓋。
     * - 規則的 taxonomy=…&term= 被 WordPress 丟掉（不公開查詢的分類在前台或 WP-Cron 重建規則後只剩這種寫法，WP::parse_request()
     *   把它 unset）：那一段寫什麼都顯示同一頁。
     * 一般的彙整規則與外掛以公開查詢變數註冊的路由不受影響。分頁（含自訂分頁前綴）與端點先去掉；TranslatePress 各語言的網址也算。
     */
    private static function archiveRouteAlias( ?object $object, array $vars, string $path ): bool {
        global $wp;
        $query = is_object( $wp ) ? (string) ( $wp->matched_query ?? '' ) : '';
        $pairs = self::termPairs( $query );
        $droppedPair = false;
        foreach ( $pairs as [ $pairTaxonomy, $pairTerm ] ) {
            $droppedPair = $droppedPair || ( $pairTerm !== '' && ( $vars['taxonomy'] ?? null ) !== $pairTaxonomy );
        }
        if ( ! is_object( $wp ) || (string) ( $wp->matched_rule ?? '' ) === '' || ( count( $pairs ) < 2 && ! $droppedPair && ! self::droppedCapture( $vars, $query, true ) ) ) {
            return false;
        }
        $link = '';
        if ( $object instanceof \WP_Term && function_exists( 'get_term_link' ) ) {
            $link = get_term_link( $object );
        } elseif ( $object instanceof \WP_User && function_exists( 'get_author_posts_url' ) ) {
            $link = get_author_posts_url( (int) ( $object->ID ?? 0 ), (string) ( $object->user_nicename ?? '' ) );
        } elseif ( $object instanceof \WP_Post_Type && function_exists( 'get_post_type_archive_link' ) ) {
            $link = get_post_type_archive_link( (string) $object->name );
        } elseif ( $object === null ) {
            // 日期彙整：網址沒有年份（例如只有 m 或 w）時無從比對，照常寫入。
            $link = self::dateLink( $vars );
            if ( $link === '' ) {
                return false;
            }
        }
        // 文章類型彙整：Custom Post Type Permalinks 的分類連結（droppedTermLinks()）也是網站自己的網址。
        $links = [ $link, ...( $object instanceof \WP_Post_Type ? self::droppedTermLinks( $query ) : [] ) ];
        $variants = [];
        foreach ( $links as $one ) {
            $linkPath = is_string( $one ) && $one !== '' ? (string) wp_parse_url( $one, PHP_URL_PATH ) : '';
            if ( $linkPath === '' ) {
                continue;
            }
            $variants[] = $linkPath;
            if ( class_exists( YSCacheIntegrations::class ) ) {
                foreach ( YSCacheIntegrations::translatedUrls( [ $one ] )[ $one ] ?? [] as $variant ) {
                    $variants[] = (string) wp_parse_url( (string) $variant, PHP_URL_PATH );
                }
            }
        }
        if ( $variants === [] ) {
            return true;
        }
        $groups = [];
        foreach ( array_filter( [ $path, self::parsedPath() ] ) as $candidate ) {
            $groups[] = YSCacheEarlyStore::groupPath( self::withoutPagination( self::withoutEndpoint( $candidate, $vars ), $vars ) );
        }
        foreach ( array_filter( $variants ) as $variant ) {
            if ( in_array( YSCacheEarlyStore::groupPath( YSCacheEarlyStore::canonicalPath( $variant ) ), $groups, true ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Custom Post Type Permalinks 的分類連結（get_term_link()，例如 /novels/<分類>/<上層>/<項目>/）：分類以另一個查詢變數註冊或
     * 沒有查詢變數（query_var=false）時，規則寫的分類名稱被 WordPress 丟掉，頁面顯示整個文章類型彙整。這是網站自己連到的網址，
     * 每個分類項目一個，照常寫入（先快取原則）；清除時跟著該項目的文章（YSCacheInvalidation 以那篇文章當作全域 $post 計算連結），
     * 其他文章變更時依效期更新。
     * 只認前台可查詢的分類（is_taxonomy_viewable()：不公開的分類連結不會因內容變更而清除）、單一項目（值不含逗號、加號或空白），
     * 階層式取最後一段找項目。找不到的值沒有連結；任意上層的寫法不在連結的清除群組裡，照舊不寫入。
     *
     * @return string[]
     */
    private static function droppedTermLinks( string $query ): array {
        if ( ! function_exists( 'get_taxonomies' ) || ! function_exists( 'get_term_by' ) || ! function_exists( 'get_term_link' ) ) {
            return [];
        }
        $taxonomies = [];
        foreach ( (array) get_taxonomies( [], 'objects' ) as $taxonomy ) {
            if ( is_object( $taxonomy ) && is_string( $taxonomy->name ?? null ) ) {
                $taxonomies[ $taxonomy->name ] = $taxonomy;
            }
        }
        $links = [];
        foreach ( self::matchedQuery( $query ) as $name => $value ) {
            $taxonomy = $taxonomies[ $name ] ?? null;
            if ( $taxonomy === null || ( $taxonomy->query_var ?? null ) === $name || trim( $value, '/' ) === '' || strpbrk( $value, ', +' ) !== false
                || ! ( function_exists( 'is_taxonomy_viewable' ) ? is_taxonomy_viewable( $name ) : ! empty( $taxonomy->publicly_queryable ) ) ) {
                continue;
            }
            $parts = explode( '/', trim( $value, '/' ) );
            $term = get_term_by( 'slug', (string) end( $parts ), $name );
            $link = is_object( $term ) ? get_term_link( $term ) : null;
            if ( is_string( $link ) && $link !== '' ) {
                $links[] = $link;
            }
        }
        return $links;
    }

    /** 日期彙整的正式網址（get_day_link()、get_month_link()、get_year_link()）；沒有年份時回傳空字串。 */
    private static function dateLink( array $vars ): string {
        $year = (int) self::text( $vars['year'] ?? '' );
        $month = (int) self::text( $vars['monthnum'] ?? '' );
        $day = (int) self::text( $vars['day'] ?? '' );
        if ( $year < 1 ) {
            return '';
        }
        if ( $month > 0 && $day > 0 ) {
            return function_exists( 'get_day_link' ) ? (string) get_day_link( $year, $month, $day ) : '';
        }
        if ( $month > 0 ) {
            return function_exists( 'get_month_link' ) ? (string) get_month_link( $year, $month ) : '';
        }
        return function_exists( 'get_year_link' ) ? (string) get_year_link( $year ) : '';
    }

    /** 去掉路徑結尾的分頁（<分頁前綴>/N，前綴不一定是 page）；這次請求沒有頁碼時原樣回傳。 */
    private static function withoutPagination( string $path, array $vars ): string {
        global $wp_rewrite;
        $paged = (string) self::pageValue( $vars, 'paged' );
        $base = is_object( $wp_rewrite ) && is_string( $wp_rewrite->pagination_base ?? null ) ? $wp_rewrite->pagination_base : 'page';
        if ( $paged === '' || $base === '' ) {
            return $path;
        }
        return (string) preg_replace( '~/' . preg_quote( strtolower( rawurlencode( $base ) ), '~' ) . '/' . preg_quote( $paged, '~' ) . '/?\z~', '/', $path );
    }

    /** 查詢結果有物件變數，卻沒有一個與規則從網址取出的值相同（兩邊都解碼後比較）。 */
    private static function objectVarsRewritten( array $vars, string $query ): bool {
        if ( $query === '' ) {
            return false;
        }
        $names = [ 'name', 'pagename', 'p', 'page_id', 'attachment' ];
        foreach ( function_exists( 'get_post_types' ) ? (array) get_post_types( [], 'objects' ) : [] as $type ) {
            if ( is_object( $type ) && is_string( $type->query_var ?? null ) && $type->query_var !== '' ) {
                $names[] = $type->query_var;
            }
        }
        $matched = self::matchedQuery( $query );
        $present = false;
        foreach ( array_unique( $names ) as $name ) {
            $value = self::text( $vars[ $name ] ?? '' );
            if ( $value === null || $value === '' ) {
                continue;
            }
            $present = true;
            if ( array_key_exists( $name, $matched ) && rawurldecode( trim( $matched[ $name ], '/' ) ) === rawurldecode( trim( $value, '/' ) ) ) {
                return false;
            }
        }
        return $present;
    }

    /** 查詢變數帶有某個有彙整網址（rewrite）的分類，這個分類卻沒有註冊給這篇內容的文章類型。 */
    private static function foreignTerm( array $vars, \WP_Post $post ): bool {
        if ( ! function_exists( 'get_taxonomies' ) || ! function_exists( 'get_object_taxonomies' ) ) {
            return false;
        }
        $own = array_map( static fn ( $taxonomy ): string => is_object( $taxonomy ) ? (string) ( $taxonomy->name ?? '' ) : (string) $taxonomy,
            (array) get_object_taxonomies( (string) $post->post_type ) );
        foreach ( (array) get_taxonomies( [], 'objects' ) as $taxonomy ) {
            $name = is_object( $taxonomy ) && is_string( $taxonomy->name ?? null ) ? $taxonomy->name : '';
            if ( $name === '' || empty( $taxonomy->rewrite ) || in_array( $name, $own, true ) ) {
                continue;
            }
            $var = is_string( $taxonomy->query_var ?? null ) ? $taxonomy->query_var : '';
            if ( ( $var !== '' && (string) self::text( $vars[ $var ] ?? '' ) !== '' )
                || ( ( $vars['taxonomy'] ?? '' ) === $name && (string) self::text( $vars['term'] ?? '' ) !== '' ) ) {
                return true;
            }
        }
        return false;
    }

    /** 去掉路徑結尾的端點（查詢變數裡有這個端點、值是空的），端點本身照常快取（/自訂網址/amp/）。 */
    private static function withoutEndpoint( string $path, array $vars ): string {
        global $wp_rewrite, $wp;
        $rule = is_object( $wp ) ? (string) ( $wp->matched_rule ?? '' ) : '';
        foreach ( is_object( $wp_rewrite ) && is_array( $wp_rewrite->endpoints ?? null ) ? $wp_rewrite->endpoints : [] as $endpoint ) {
            $label = is_array( $endpoint ) && is_string( $endpoint[1] ?? null ) ? $endpoint[1] : '';
            $var = is_array( $endpoint ) && is_string( $endpoint[2] ?? null ) ? $endpoint[2] : '';
            // 有查詢變數的端點只在這次請求帶著它時去掉；沒有查詢變數的端點（第三個參數是 false）只在比對到的就是它的規則時去掉
            // （slug 剛好和端點同名的內容不是端點頁）。
            // 取最右邊的端點（前綴是貪婪比對）：內容的 slug 剛好和端點同名時（/…/share/share/），結尾那段才是端點。
            if ( $label === '' || ( $var !== '' && ! array_key_exists( $var, $vars ) ) || ( $var === '' && ! str_ends_with( $rule, $label . '(/(.*))?/?$' ) )
                || preg_match( '~\A(.*)/' . preg_quote( strtolower( rawurlencode( $label ) ), '~' ) . '(?:/([^/]+))?/?\z~', $path, $match ) !== 1 ) {
                continue;
            }
            // 端點本身，或 ys_cache_endpoint_value_allowed 放行的值（與 endpointAlias() 相同，傳解碼後的文字）。
            $value = isset( $match[2] ) && $match[2] !== '' ? rawurldecode( $match[2] ) : '';
            if ( $value === '' || apply_filters( 'ys_cache_endpoint_value_allowed', false, $var !== '' ? $var : $label, $value ) ) {
                $path = $match[1] . '/';
            }
        }
        return $path;
    }

    /**
     * 文章、頁面、附件與自訂文章類型。
     * - 附件只接受它自己的固定網址：附件規則不檢查上層那一段，階層式文章類型底下的附件又會把上層併進 name。
     * - p、page_id（數字型固定網址 /archives/123 等）必須就是內容的 ID，/archives/0123 是別名。
     * - name、pagename 與文章類型自己的查詢變數必須是它的 slug；階層式的頁面與文章類型比對含上層的完整路徑（get_page_uri()）。
     *   外掛篩選過的路徑與資料庫存的不同時，資料庫的寫法也接受，但網址必須在固定網址的清除群組裡（storedPageUri()）。
     * - 網址裡的分類段、日期段與留言分頁另外檢查（WP_Query 查單篇內容時不看分類與頁數）。
     */
    private static function postAlias( array $vars, \WP_Post $post, string $path ): bool {
        if ( $post->post_type === 'attachment' ) {
            $link = self::permalinkPath( $post );
            return $link === '' || ! in_array( $link, [ $path, self::parsedPath() ], true );
        }
        // 單篇文章只以 <!--nextpage-->（page 變數）分頁；WordPress 會把 /page/N/ 轉回文章網址，移除標準轉址的外掛下它是別名。
        if ( $post->post_type === 'post' && (string) self::pageValue( $vars, 'paged' ) !== '' ) {
            return true;
        }
        foreach ( [ 'p', 'page_id' ] as $name ) {
            $id = self::text( $vars[ $name ] ?? '' );
            if ( $id === null || ( $id !== '' && $id !== (string) $post->ID ) ) {
                return true;
            }
        }
        // 靜態首頁以自己的 slug 開啟（帶 pagename）：訪客網址必須在首頁正式網址（get_permalink()）的清除群組裡。
        // YS CART 的商店頁設為首頁時，它的友善網址也帶 pagename，交給下面的 YS CART 檢查。
        if ( self::text( $vars['pagename'] ?? '' ) !== '' && self::text( $vars['ys_ec_product_slug'] ?? '' ) === ''
            && self::text( $vars['ys_ec_category_slug'] ?? '' ) === '' && function_exists( 'get_option' )
            && get_option( 'show_on_front' ) === 'page' && (int) get_option( 'page_on_front' ) === (int) $post->ID
            && self::frontPageAlias( $post, $path, $vars ) ) {
            return true;
        }
        $slug = rawurldecode( (string) $post->post_name );
        $stored = rawurldecode( self::storedPageUri( $post ) );
        $uri = function_exists( 'get_page_uri' ) ? rawurldecode( (string) get_page_uri( $post ) ) : $stored;
        $hierarchical = function_exists( 'is_post_type_hierarchical' ) && is_post_type_hierarchical( (string) $post->post_type );
        $expected = [ 'name' => $hierarchical ? $uri : $slug, 'pagename' => $uri ];
        $storedExpected = [ 'name' => $hierarchical ? $stored : $slug, 'pagename' => $stored ];
        $type = function_exists( 'get_post_type_object' ) ? get_post_type_object( (string) $post->post_type ) : null;
        if ( is_object( $type ) && is_string( $type->query_var ?? null ) && $type->query_var !== '' ) {
            $expected[ $type->query_var ] = $expected['name'];
            $storedExpected[ $type->query_var ] = $storedExpected['name'];
        }
        foreach ( $expected as $name => $value ) {
            $requested = self::text( $vars[ $name ] ?? '' );
            if ( $requested === null ) {
                return true;
            }
            if ( $requested === '' ) {
                continue;
            }
            $requested = rawurldecode( trim( $requested, '/' ) );
            // 外掛以 get_page_uri 篩選器改了路徑、request 篩選器卻把查詢變數換回資料庫存的寫法（TranslatePress 舊版 SEO Pack：
            // /de/beispiel/ 的 pagename 是 sample-page，get_page_uri() 卻依語言回傳 beispiel）：網址必須在固定網址的清除群組裡，
            // 混用原文與翻譯的寫法（/de/sample-page/kind/）不寫入。
            // 文章列表頁除外：清除時算出的翻譯網址只是在原文 slug 前加語言前綴，翻譯 slug 的副本清不到。
            if ( $requested !== $value && ( $requested !== $storedExpected[ $name ] || self::inPermalinkGroup( $post, $path, $vars ) !== true
                || ( function_exists( 'get_option' ) && (int) get_option( 'page_for_posts' ) === (int) $post->ID ) ) ) {
                return true;
            }
        }
        return self::postTermsAlias( $vars, $post, $path ) || self::postDateAlias( $vars, $post, $path ) || self::commentPageAlias( $vars, $post, $path )
            || self::dottedPermalinkAlias( $post, $path ) || self::rewrittenAlias( $vars, $post, $path );
    }

    /**
     * 固定網址或請求網址（網站位址之後的部分）含 . 時，產生它的規則可能沒有跳脫 .：固定網址結構含 . 時（/%postname%.html）
     * WordPress 自己的規則，以及替頁面或文章加上 .html 的外掛，/hello-worldxhtml 也會顯示同一篇。網址必須以內容的固定網址開頭
     * （後面可接頁碼、留言分頁或端點）；外掛產生的 .html 正式網址（Permalink Manager、.html on PAGES）就是固定網址，照常寫入。
     */
    private static function dottedPermalinkAlias( \WP_Post $post, string $path ): bool {
        $link = self::permalinkPath( $post );
        if ( $link === '' ) {
            return false;
        }
        $home = function_exists( 'get_option' ) ? rtrim( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ), '/' ) : '';
        $candidates = [ $path, self::parsedPath() ];
        $dotted = false;
        foreach ( [ $link, ...$candidates ] as $candidate ) {
            $rest = $home !== '' && str_starts_with( $candidate, $home . '/' ) ? substr( $candidate, strlen( $home ) ) : $candidate;
            $dotted = $dotted || str_contains( $rest, '.' );
        }
        if ( ! $dotted ) {
            return false;
        }
        foreach ( $candidates as $candidate ) {
            if ( str_starts_with( $candidate, $link ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * 以 slug 開啟靜態首頁時，訪客網址（或 WordPress 實際解析的網址）必須在首頁正式網址的清除群組裡。純 WordPress 的首頁正式網址是 /，
     * /home/、/home/page/2/、/home/comment-page-1/ 的群組是 /home，更新首頁時清不到；Polylang 預設設定下各語言首頁的正式網址是
     * /en/home-en/（get_permalink() 與清除都用它），照常寫入。取不到固定網址時不寫入。
     */
    private static function frontPageAlias( \WP_Post $post, string $path, array $vars ): bool {
        return self::inPermalinkGroup( $post, $path, $vars ) !== true;
    }

    /**
     * 內容存在資料庫的完整路徑：各層上層的 post_name 加上自己的（與 get_page_uri() 相同，但不套用 get_page_uri 篩選器）。
     * TranslatePress 舊版 SEO Pack 以這個篩選器依這次請求的語言回傳翻譯 slug；drop-in 設定與 slug 比對都需要不隨請求改變的值。
     */
    public static function storedPageUri( \WP_Post $post ): string {
        $uri = (string) $post->post_name;
        foreach ( function_exists( 'get_post_ancestors' ) && function_exists( 'get_post' ) ? (array) get_post_ancestors( $post ) : [] as $ancestor ) {
            $parent = get_post( $ancestor );
            if ( $parent instanceof \WP_Post && (string) $parent->post_name !== '' ) {
                $uri = $parent->post_name . '/' . $uri;
            }
        }
        return $uri;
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
     * 所以必須是這篇內容的分類（可帶上層路徑）。例外是內容自己的固定網址（在它的清除群組裡）：沒有指派分類的內容，固定網址會以
     * 預設或替代的分類填入（核心的 %category% 用預設分類，Custom Post Type Permalinks 與外掛的 post_type_link 篩選器也一樣）。
     */
    private static function postTermsAlias( array $vars, \WP_Post $post, string $path ): bool {
        global $wp;
        if ( ! function_exists( 'get_object_taxonomies' ) || ! function_exists( 'get_the_terms' ) ) {
            return false;
        }
        $query = is_object( $wp ) ? (string) ( $wp->matched_query ?? '' ) : '';
        $matched = self::matchedQuery( $query );
        $pairs = self::termPairs( $query );
        $taxonomies = get_object_taxonomies( (string) $post->post_type, 'objects' );
        foreach ( is_array( $taxonomies ) ? $taxonomies : [] as $taxonomy ) {
            $name = is_object( $taxonomy ) && is_string( $taxonomy->query_var ?? null ) ? $taxonomy->query_var : '';
            $taxonomyName = is_object( $taxonomy ) && is_string( $taxonomy->name ?? null ) ? $taxonomy->name : '';
            $values = [];
            if ( $name !== '' && array_key_exists( $name, $vars ) ) {
                // 外掛可能在解析之後把階層式分類的值縮成最後一段（Custom Post Type Permalinks）：取回縮短前的完整路徑。
                $current = self::text( $vars[ $name ] );
                $values[] = $current === null ? $vars[ $name ] : self::unshortened( $name, $current );
            }
            if ( $taxonomyName !== '' && ( $vars['taxonomy'] ?? '' ) === $taxonomyName ) {
                $values[] = $vars['term'] ?? '';
            }
            // 不公開查詢的分類（publicly_queryable 是 false）：WordPress 丟掉規則從網址取出的分類段（查詢變數，或 taxonomy／term），
            // 網址的這一段寫什麼都顯示同一篇。改從 matched_query 取值，照樣檢查。
            if ( $taxonomyName !== '' && array_key_exists( $taxonomyName, $matched ) && ! array_key_exists( $taxonomyName, $vars ) ) {
                $values[] = $matched[ $taxonomyName ];
            }
            // 沒有查詢變數的分類（query_var 是 false，或前台重建規則的不公開分類），規則寫成 taxonomy=X&term=$1：網址帶兩個以上
            // 這種分類段時，同名的變數後面覆蓋前面，查詢變數只剩最後一組。依序配對 matched_query 的每一組，各自檢查。
            foreach ( $pairs as [ $pairTaxonomy, $pairTerm ] ) {
                if ( $pairTaxonomy === $taxonomyName ) {
                    $values[] = $pairTerm;
                }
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
                if ( ! $assigned && self::inPermalinkGroup( $post, $path, $vars ) !== true ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * matched_query 裡依序出現的 taxonomy=X、term=Y 配對（規則對沒有查詢變數的分類這樣寫，一條規則可以有好幾組）。
     *
     * @return array<int,array{0:string,1:string}>
     */
    private static function termPairs( string $query ): array {
        $pairs = [];
        $taxonomy = null;
        foreach ( explode( '&', $query ) as $pair ) {
            [ $name, $value ] = array_pad( explode( '=', $pair, 2 ), 2, '' );
            $name = urldecode( $name );
            if ( $name === 'taxonomy' ) {
                $taxonomy = urldecode( $value );
            } elseif ( $name === 'term' && $taxonomy !== null ) {
                $pairs[] = [ $taxonomy, urldecode( $value ) ];
                $taxonomy = null;
            }
        }
        return $pairs;
    }

    /**
     * 單篇內容網址裡的日期段：WP_Query 以整數比對發佈日期，沒補 0 的寫法（/2026/9/30/）也顯示同一篇。
     * - post：必須與發佈日期（補 0，與 get_permalink() 相同）一致。
     * - 自訂文章類型：日期段由外掛產生，可能補 0（Custom Post Type Permalinks），也可能不補。網址帶日期段時一律要在固定網址的
     *   清除群組裡，另一種寫法（補 0 或不補 0）的副本清除時清不到。
     * 只看單篇渲染：WooCommerce 11 把商品彙整（包括外掛加的 /shop/2026/12/ 日期彙整）的查詢物件設成商店頁，網址的日期與
     * 商店頁自己的發佈日期無關。
     */
    private static function postDateAlias( array $vars, \WP_Post $post, string $path ): bool {
        if ( function_exists( 'is_singular' ) && ! is_singular() ) {
            return false;
        }
        $date = explode( ' ', str_replace( [ '-', ':' ], ' ', (string) $post->post_date ) );
        $present = false;
        $mismatch = false;
        foreach ( [ 'year', 'monthnum', 'day', 'hour', 'minute', 'second' ] as $index => $name ) {
            $value = self::text( $vars[ $name ] ?? '' );
            if ( $value === '' ) {
                continue;
            }
            $present = true;
            $mismatch = $mismatch || $value === null || $value !== ( $date[ $index ] ?? '' );
        }
        if ( $post->post_type === 'post' ) {
            return $mismatch;
        }
        return $present && self::inPermalinkGroup( $post, $path, $vars ) !== true;
    }

    /**
     * 留言分頁：關閉「分頁顯示留言」時 WordPress 會把 comment-page-N 轉回文章網址（移除標準轉址的外掛下就是別名）；
     * 開啟時，超過最後一頁的 comment-page-N 也會顯示同一篇。兩種都不寫入。
     * 訪客網址的最後一段也必須是 comment-page-N，因為清除群組只會去掉這種寫法（YSCacheEarlyStore::groupPath()）：
     * TranslatePress SEO Pack 可以翻譯這一段（/de/hallo-welt/kommentar-seite-1/），外掛也可能改掉留言分頁前綴，
     * 這種副本的清除群組不在文章底下，文章更新、新留言或隱藏文章都清不到。
     */
    private static function commentPageAlias( array $vars, \WP_Post $post, string $path ): bool {
        $page = (int) self::pageValue( $vars, 'cpage' );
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
        // 沒有查詢變數的分類（query_var 是 false）以 taxonomy=X&term=$1 查詢，舊版 SEO Pack 一樣把 term 的譯名換回原文。
        $legacyName = $name !== '' ? $name : ( ( $vars['taxonomy'] ?? '' ) === $term->taxonomy ? 'term' : '' );
        if ( self::legacyTranslatedTerm( $legacyName, (string) $term->taxonomy ) ) {
            return true;
        }
        $value = $name !== '' ? self::text( $vars[ $name ] ?? '' ) : '';
        // 外掛可能在解析之後把階層式分類的值縮成最後一段（Custom Post Type Permalinks 的 parse_request），寫錯的上層就看不到。
        // 不用 matched_query：request 篩選器會正當地改值（/type/aside/ 改成 post-format-aside、翻譯過的 slug 換回原文）。
        if ( $value !== null ) {
            $value = self::unshortened( $name, $value );
        }
        if ( $value === '' && ( $vars['taxonomy'] ?? '' ) === $term->taxonomy ) {
            $value = self::text( $vars['term'] ?? '' );
        }
        if ( $value === null ) {
            return true;
        }
        return $value !== '' && self::termPathAlias( $value, $term );
    }

    /**
     * 舊版 SEO Pack（TranslatePress 進階設定「Load legacy SEO Pack」）翻譯過的分類 slug：網址寫的是譯名，request 篩選器換回原文。
     * 清除時 TranslatePress 的網址轉換器只算得出原文 slug 的語言網址（舊版 SEO Pack 只在前台依這次請求的語言翻譯分類連結），
     * 這種副本寫入後內容變更時清不到；與舊版 SEO Pack 文章列表頁的翻譯網址相同，不寫入。原文寫法（/de/category/原文/）照常寫入。
     * 比對改寫規則比對到的原始值（matched_query）與 request 篩選器之後記下的值（recordRequest()），逐段（/ 與 , 分隔）找出被換掉的段落；
     * 只有換回的分類存著這次請求語言的譯名（舊版 SEO Pack 的 _trp_translated_slug_／_trp_automatically_translated_slug_ 分類 meta），
     * 而且譯名就是網址寫的那段時才算翻譯。其他正當的改值照常判斷：WordPress 把文章格式 aside 換成 post-format-aside、
     * Permalink Manager 以自訂網址指定分類（段數不同）。
     */
    private static function legacyTranslatedTerm( string $name, string $taxonomy ): bool {
        global $wp, $TRP_LANGUAGE;
        if ( $name === '' || ! is_array( self::$requestVars ) || ! is_object( $wp ) || ! is_string( $TRP_LANGUAGE ?? null ) || $TRP_LANGUAGE === ''
            || ! function_exists( 'get_option' ) || ! function_exists( 'get_term_by' ) || ! function_exists( 'get_term_meta' ) ) {
            return false;
        }
        if ( ! self::legacySeoPack() ) {
            return false;
        }
        parse_str( stripslashes( (string) ( $wp->matched_query ?? '' ) ), $matched );
        $before = self::text( $matched[ $name ] ?? '' );
        $after = self::text( self::$requestVars[ $name ] ?? '' );
        if ( $before === null || $after === null || $before === '' || $after === '' ) {
            return false;
        }
        $segments = static fn ( string $value ): array => array_map( static fn ( string $part ): array => explode( ',', $part ), explode( '/', trim( $value, '/' ) ) );
        $written = $segments( $before );
        $original = $segments( $after );
        if ( count( $written ) !== count( $original ) ) {
            return false;
        }
        foreach ( $written as $index => $values ) {
            if ( count( $values ) !== count( $original[ $index ] ) ) {
                return false;
            }
            foreach ( $values as $position => $value ) {
                $translated = strtolower( rawurldecode( $value ) );
                $slug = $original[ $index ][ $position ];
                if ( $translated === '' || $translated === strtolower( rawurldecode( $slug ) ) ) {
                    continue;
                }
                $term = get_term_by( 'slug', $slug, $taxonomy );
                if ( ! $term instanceof \WP_Term ) {
                    continue;
                }
                foreach ( [ '_trp_translated_slug_', '_trp_automatically_translated_slug_' ] as $key ) {
                    $stored = get_term_meta( $term->term_id, $key . $TRP_LANGUAGE, true );
                    if ( is_string( $stored ) && strtolower( rawurldecode( trim( $stored, '/\\' ) ) ) === $translated ) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * 舊版 SEO Pack 是否載入：TranslatePress 進階設定「Load legacy SEO Pack」，或還沒有這個設定的 TP Developer 1.4.1 以前
     * （載入的就是舊版程式碼，TranslatePress 搭配 1.4.6 以前的 SEO Pack 時也走舊版網址邏輯）。舊版的 TRP_IN_SP_Slug_Manager
     * 在 request 篩選器以 change_term_slug_var_in_request() 把分類譯名換回原文，新版的同名類別沒有這個方法。
     */
    private static function legacySeoPack(): bool {
        $advanced = get_option( 'trp_advanced_settings' );
        if ( is_array( $advanced ) && ( $advanced['load_legacy_seo_pack'] ?? '' ) === 'yes' ) {
            return true;
        }
        return class_exists( 'TRP_IN_SP_Slug_Manager', false ) && method_exists( 'TRP_IN_SP_Slug_Manager', 'change_term_slug_var_in_request' );
    }

    /**
     * 分類彙整的網址同時帶其他分類的值（自訂文章類型的 rewrite slug 帶兩個分類時，WordPress 替目錄層產生
     * /<前綴>/<分類 A>/<分類 B>/ 的規則）：查詢物件只是 A，B 寫成不存在的值時 WP_Tax_Query 找不到內容，WordPress 仍以 200 顯示
     * A 的空彙整，任意值都會各自寫入。其他分類的值（查詢變數，或保留下來的 taxonomy／term）必須是存在的分類（含正確的上層），
     * 否則不寫入；兩者都存在的交集頁照常寫入。沒有改寫規則的分類（Polylang 記錄語言的 language）不檢查，被 WordPress 丟掉的
     * taxonomy／term 配對交給 archiveRouteAlias()。
     */
    private static function otherTermsAlias( array $vars, \WP_Term $term ): bool {
        if ( ! function_exists( 'get_taxonomies' ) || ! function_exists( 'get_term_by' ) ) {
            return false;
        }
        $values = [];
        foreach ( (array) get_taxonomies( [], 'objects' ) as $taxonomy ) {
            $name = is_object( $taxonomy ) && is_string( $taxonomy->name ?? null ) ? $taxonomy->name : '';
            $var = is_object( $taxonomy ) && is_string( $taxonomy->query_var ?? null ) ? $taxonomy->query_var : '';
            if ( $name !== '' && $var !== '' && $name !== $term->taxonomy && ( $taxonomy->rewrite ?? false ) !== false && array_key_exists( $var, $vars ) ) {
                $values[] = [ $name, $var, $vars[ $var ] ];
            }
        }
        if ( is_string( $vars['taxonomy'] ?? null ) && $vars['taxonomy'] !== '' && $vars['taxonomy'] !== $term->taxonomy && array_key_exists( 'term', $vars ) ) {
            $values[] = [ $vars['taxonomy'], '', $vars['term'] ];
        }
        foreach ( $values as [ $name, $var, $raw ] ) {
            $value = self::text( $raw );
            if ( $value === null ) {
                return true;
            }
            if ( $value === '' ) {
                continue;
            }
            $value = $var !== '' ? self::unshortened( $var, $value ) : $value;
            $parts = explode( '/', rawurldecode( trim( $value, '/' ) ) );
            $found = get_term_by( 'slug', (string) end( $parts ), $name );
            if ( ! $found instanceof \WP_Term || self::termPathAlias( $value, $found ) ) {
                return true;
            }
        }
        return false;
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

    /**
     * 頁碼變數（paged、page、cpage）去掉前後斜線的文字值。WordPress 自己設的整數 0 代表沒有頁碼：數字 slug 的文章與日期規則撞形時，
     * wp_resolve_numeric_slug_conflicts() 解析回這篇文章並把 page 設成整數 0（/2025/、/2026/12/50/）。網址解析出的值一定是字串。
     */
    private static function pageValue( array $vars, string $name ): ?string {
        $raw = $vars[ $name ] ?? '';
        if ( $raw === 0 ) {
            return '';
        }
        $value = self::text( $raw );
        return $value === null ? null : trim( $value, '/' );
    }

    /** 查詢變數的文字值：沒有設定時是空字串；陣列等不是單一值時回傳 null（WordPress 不會從網址路徑產生這種值）。 */
    private static function text( $value ): ?string {
        if ( $value === null || $value === false ) {
            return '';
        }
        return is_string( $value ) ? $value : ( is_int( $value ) ? (string) $value : null );
    }
}
