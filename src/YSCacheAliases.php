<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 寫入端的網址別名判斷：只寫入 WordPress 解析出的內容「自己的網址」。
 *
 * WordPress 以網址裡的 slug 與頁碼找內容時會先正規化，所以同一個內容有很多種寫法都能開啟：
 * - slug：文章、頁面與作者會去掉標點並轉成小寫，非英文字母也一樣（/hello-world%21/、/%D0%9F%D0%A0.../）。
 *   分類與 YS CART 的網址另外會把重音字母換成英文字母，並去掉零寬字元與破折號（sanitize_title() 的 save 情境，例如 /category/caf%C3%A9/）。
 * - 階層式分類只以最後一段查詢（/category/任何字/子分類/）；附件規則不檢查上層那一段（/任何字/附件/）。
 * - 頁碼以 absint() 讀取：/page/01/、/page/0/、/page/1/ 與 /page2/ 都會顯示內容。
 * 每一種寫法各自是一個快取鍵，也各自是一個清除群組。如果寫入，外人就能無限產生共用副本、擠掉其他頁面，
 * 下架或清除正式網址時也清不到這些副本。
 *
 * 讀取器在 WordPress 載入前分不出這些別名與舊版 WordPress 存下的 slug，因為兩者含有同樣的編碼字元，所以改由寫入端判斷。
 * WordPress 從網址解析出的查詢變數（$wp->query_vars）解碼後，必須與找到的內容存的 slug 完全相同。
 * 這些查詢變數還沒經過 WP_Query 清理；外掛在 request 篩選器改過的值，以改過的為準。
 * 舊文章存的 slug 就是它的固定網址，照常寫入。
 * 這裡只檢查 WordPress 核心與 YS CART 以 slug 查詢的變數，其他外掛的路由與端點（例如 /amp/）照常快取。
 */
final class YSCacheAliases {

    /**
     * 這次渲染的網址是別名寫法時回傳 true（不寫入早期快取）。
     *
     * @param string $path 讀取器的標準路徑（請求網址的路徑部分，十六進位小寫）。
     */
    public static function isAlias( string $path ): bool {
        global $wp;
        if ( ! is_object( $wp ) || ! isset( $wp->query_vars ) || ! is_array( $wp->query_vars ) ) {
            return false;
        }
        $vars = $wp->query_vars;
        return self::pageAlias( $vars, (string) ( $wp->matched_rule ?? '' ), (string) ( $wp->request ?? '' ) )
            || self::objectAlias( $vars, $path ) || self::ysCartAlias( $vars );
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
    private static function objectAlias( array $vars, string $path ): bool {
        $object = function_exists( 'get_queried_object' ) ? get_queried_object() : null;
        if ( $object instanceof \WP_Post ) {
            return self::postAlias( $vars, $object, $path );
        }
        if ( $object instanceof \WP_Term ) {
            return self::termAlias( $vars, $object );
        }
        if ( $object instanceof \WP_User ) {
            $value = self::text( $vars['author_name'] ?? '' );
            return $value === null || ( $value !== '' && $value !== rawurldecode( (string) $object->user_nicename ) );
        }
        return false;
    }

    /**
     * 文章、頁面、附件與自訂文章類型：name、pagename、attachment 與文章類型自己的查詢變數，都必須是它的 slug。
     * 階層式的頁面與文章類型要比對含上層的完整路徑，與 get_page_uri() 相同。
     * 附件規則（<上層>/<附件>/）不檢查上層那一段，所以以附件規則找到的附件，網址必須是它自己的固定網址。
     */
    private static function postAlias( array $vars, \WP_Post $post, string $path ): bool {
        $slug = rawurldecode( (string) $post->post_name );
        $uri = function_exists( 'get_page_uri' ) ? rawurldecode( (string) get_page_uri( $post ) ) : $slug;
        $hierarchical = function_exists( 'is_post_type_hierarchical' ) && is_post_type_hierarchical( (string) $post->post_type );
        $expected = [ 'name' => $hierarchical ? $uri : $slug, 'pagename' => $uri, 'attachment' => $slug ];
        $type = function_exists( 'get_post_type_object' ) ? get_post_type_object( (string) $post->post_type ) : null;
        if ( is_object( $type ) && is_string( $type->query_var ?? null ) && $type->query_var !== '' ) {
            $expected[ $type->query_var ] = $expected['name'];
        }
        foreach ( $expected as $name => $value ) {
            $requested = self::text( $vars[ $name ] ?? '' );
            if ( $requested === null || ( $requested !== '' && trim( $requested, '/' ) !== $value ) ) {
                return true;
            }
        }
        if ( self::text( $vars['attachment'] ?? '' ) === '' || ! function_exists( 'get_permalink' ) ) {
            return false;
        }
        $link = (string) wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH );
        return $link !== '' && YSCacheEarlyStore::canonicalPath( $link ) !== $path;
    }

    /**
     * 分類彙整：分類的查詢變數（category_name、tag、自訂分類的 query_var，或 taxonomy 搭配 term）最後一段必須是它的 slug。
     * 階層式分類只以最後一段查詢；網址帶有上層那幾段時，它們也必須是這個分類真正的上層（與 get_term_link() 相同）。
     * 只有最後一段的寫法（/category/子分類/）照常寫入，因為有些外掛以它為正式網址。
     */
    private static function termAlias( array $vars, \WP_Term $term ): bool {
        $taxonomy = function_exists( 'get_taxonomy' ) ? get_taxonomy( (string) $term->taxonomy ) : null;
        $name = is_object( $taxonomy ) && is_string( $taxonomy->query_var ?? null ) ? $taxonomy->query_var : '';
        $value = $name !== '' ? self::text( $vars[ $name ] ?? '' ) : '';
        if ( $value === '' && ( $vars['taxonomy'] ?? '' ) === $term->taxonomy ) {
            $value = self::text( $vars['term'] ?? '' );
        }
        if ( $value === null ) {
            return true;
        }
        if ( $value === '' ) {
            return false;
        }
        $parts = explode( '/', trim( $value, '/' ) );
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
     *   所以 /shop/abc-soap%21/ 也會顯示 abc-soap；
     * - 分類頁只以完整的值找分類（與 YSProductListShortcode 相同），找不到時顯示整個商店。
     * 網址裡的值解碼後，必須是找到的商品或分類存的 slug。YS CART 的類別不存在時無法判斷，照常寫入。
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
            return $slug !== null && $slug !== $product;
        }
        if ( $category !== '' ) {
            $slug = self::ysCartCategorySlug( $category );
            return $slug !== null && $slug !== $category;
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
