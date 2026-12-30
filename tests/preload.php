<?php

namespace YangSheep\Cache {
    /**
     * 測試用的時鐘：真的時間不走，只加上 $GLOBALS['clock'] 秒（模擬頁面要好幾秒才回應，不必真的等）。一輪做得完幾頁依經過的時間決定，
     * 機器忙的時候結果才不會少幾頁。
     */
    function microtime( bool $float = false ) {
        static $start = null;
        $start ??= \microtime( true );
        return $float ? $start + ( $GLOBALS['clock'] ?? 0.0 ) : \microtime();
    }

    final class YSCache {
        public static array $settings = [ 'early' => true, 'preload' => true, 'exclude_paths' => '' ];

        public static function settings( bool $fresh = false ): array {
            return self::$settings;
        }

        public static function geolocationRedirects(): bool {
            return $GLOBALS['geolocation_redirects'] ?? false;
        }
    }

    // 排入即開始與接力的派送（YSCacheCatchUp 有自己的測試 tests/catchup.php）：這裡只記下預載什麼時候要求派送。
    final class YSCacheCatchUp {
        public static int $kicks = 0;
        public static int $relays = 0;

        public static function kick(): void {
            self::$kicks++;
        }

        public static function relay(): void {
            self::$relays++;
        }

        /** 重新讀取排程清單（tests/cron-list.php 驗證）：$GLOBALS['schedule_read'] 是這時別的請求改過的。 */
        public static function reloadSchedule(): bool {
            $GLOBALS['schedule_asked'] = ( $GLOBALS['schedule_asked'] ?? 0 ) + 1;
            $GLOBALS['scheduled'] = $GLOBALS['schedule_read'] ?? $GLOBALS['scheduled'] ?? [];
            return empty( $GLOBALS['schedule_unread'] );
        }
    }

    final class YSCacheEarly {
        public static string $directory = '';

        public static function directory(): string {
            return self::$directory;
        }

        /** 與正式版相同：home_url() 是 https 時才是儲存區的主機；存成 http:// 的語言網域或只有 HTTP 的網站位址是空字串。 */
        public static function host(): string {
            return parse_url( home_url( '/' ), PHP_URL_SCHEME ) === 'https' ? self::storeHost() : '';
        }

        /** home 選項的主機：不隨語言網域或協定改變。 */
        public static function storeHost(): string {
            return 'store.example.test';
        }

        public static function wanted( array $settings ): bool {
            return ! empty( $settings['early'] );
        }

        /** 與正式版相同：請求看不出 HTTPS 時，以 drop-in 是否在為準（$GLOBALS['owned']：網站位址是 http、網頁由代理提供 https）。 */
        public static function possible( array $settings ): bool {
            return self::wanted( $settings ) && ( self::host() !== '' || self::owned() );
        }

        public static function owned(): bool {
            return $GLOBALS['owned'] ?? false;
        }

        public static function active( array $settings ): bool {
            return self::wanted( $settings ) && self::$directory !== '' && self::host() !== '';
        }

        /** 語言網域的請求（home_url() 是別的主機）：host() 是空字串時，網站本身的提前快取仍照常運作。 */
        public static function activeOnSite( array $settings ): bool {
            return self::active( $settings ) || ( self::wanted( $settings ) && self::$directory !== '' && parse_url( home_url( '/' ), PHP_URL_HOST ) !== self::storeHost() );
        }

        public static function config( array $settings ): array {
            return [ 'host' => self::host(), 'cache_query' => YSCacheEarlyRequest::YS_CART_QUERY_KEYS ];
        }

        public static function ysCartActive(): bool {
            return $GLOBALS['ys_cart_listed'] ?? true;
        }

        public static function ttl( array $settings, string $path ): int {
            return (int) ( $settings['ttl_seconds'] ?? 36000 );
        }

        public static function policyDigest(): string {
            return $GLOBALS['policy_digest'] ?? '';
        }
    }

    /** 測試替身：網頁觸發的 WP-Cron（不是命令列）；記下刪除命令列提示的呼叫。 */
    final class YSCacheStorage {
        public static function commandLine(): bool {
            return false;
        }

        public static function forgetCommandLine( string $reason, int $olderThan = 0 ): void {
            $GLOBALS['forgotten'][] = [ $reason, $olderThan ];
        }

        public static function noteHttpCron(): void {
            $GLOBALS['http_cron_notes'] = ( $GLOBALS['http_cron_notes'] ?? 0 ) + 1;
        }
    }
}

namespace YangSheep\Ecommerce\Services\Setup {
    /** 測試用的 YS CART 頁面解析：商店頁與分類網址（友善網址關閉的分類是查詢字串形式）。 */
    final class YSPageResolver {
        public static function shop_url(): string {
            return home_url( '/store/' );
        }

        public static function category_url( string $slug ): string {
            return $slug === 'query-only' ? home_url( '/store/?ys_ec_cat=' . $slug ) : home_url( '/store/category/' . $slug . '/' );
        }
    }
}

namespace YangSheep\Ecommerce\Bootstrap {
    /** 測試替身：YS CART 的商品網址前綴（$GLOBALS['ys_route_base']，預設 shop）。 */
    final class YSShopRoutingBootstrap {
        public static function route_base(): string {
            return $GLOBALS['ys_route_base'] ?? 'shop';
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSCategory {
        public static function get_all( bool $active_only = true, bool $include_hidden = false ): array {
            $GLOBALS['ys_category_query'] = [ $active_only, $include_hidden ];
            return [ (object) [ 'slug' => 'gift-box' ], (object) [ 'slug' => 'query-only' ], (object) [ 'name' => 'No slug' ] ];
        }
    }
}

namespace YangSheep\Ecommerce\Services {
    /** 測試用的 YS CART 商品 sitemap：英數 slug 是友善網址，中文 slug 由 YS CART 輸出成 ?product=，另有別的主機。 */
    final class YSProductSitemapService {
        public function build_sitemap(): string {
            return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
                . '<url><loc>https://store.example.test/store/ascii-gift/</loc><lastmod>2026-11-28T10:00:00+08:00</lastmod></url>'
                . '<url><loc>https://store.example.test/store/?product=%e4%b8%8a%e5%b8%9d-2</loc></url>'
                . '<url><loc>https://store.example.test/store/?product=12&amp;ref=x</loc></url>'
                . '<url><loc>https://other.example.test/store/elsewhere/</loc></url>'
                . '</urlset>';
        }
    }
}

namespace {
    /**
     * 測試用的 TranslatePress：開啟時把英文網址放在 /en/ 底下，預設語言維持原網址。
     * $GLOBALS['trp_default_prefix'] 模擬「預設語言也使用子目錄」：預設語言也換到 /zh/ 底下。
     */
    final class TRP_Translate_Press {
        public static function get_trp_instance(): self {
            return new self();
        }

        public function get_component( string $name ): ?object {
            if ( empty( $GLOBALS['trp_enabled'] ) || $name !== 'url_converter' ) {
                return null;
            }
            return new class {
                public function get_url_for_language( string $language, string $url, string $processed ): string {
                    $GLOBALS['trp_calls'] = ( $GLOBALS['trp_calls'] ?? 0 ) + 1;
                    $home = (string) parse_url( get_option( 'home' ), PHP_URL_PATH ); // WordPress 裝在子目錄時，語言前綴接在它後面。
                    if ( $url === ( $GLOBALS['trp_throw'] ?? null ) ) {
                        throw new \RuntimeException( 'converter failure' );
                    }
                    // 與 TranslatePress 相同：網址已有語言前綴時先去掉，換回來的是同一頁。
                    $url = (string) preg_replace( '~\A(https://[^/]+' . $home . ')/(?:zh|en)(?=/)~', '$1', $url );
                    if ( $language === 'en_US' && ! empty( $GLOBALS['trp_other_domain'] ) ) {
                        return (string) preg_replace( '~\Ahttps://[^/]+/~', 'https://en.example.test/', $url );
                    }
                    if ( $language === 'zh_HK' && ! empty( $GLOBALS['trp_default_prefix'] ) ) {
                        return (string) preg_replace( '~\A(https://[^/]+' . $home . ')/~', '$1/zh/', $url );
                    }
                    return $language === 'en_US' ? (string) preg_replace( '~\A(https://[^/]+' . $home . ')/~', '$1/en/', $url ) : $url;
                }
            };
        }
    }

    /**
     * 與 TranslatePress 進階設定「不翻譯某些路徑」的判斷相同：不翻譯的頁面，沒有語言前綴的網址不轉到預設語言的子目錄（回傳 false）。
     * 只看預設語言，先從網址開頭拿掉 home_url()，再與每條路徑比對；首頁寫成 {{home}}。
     */
    function trp_exclude_include_do_not_redirect_on_excluded_pages( $redirect, $language, $url ) {
        $rule = get_option( 'trp_advanced_settings', [] )['translateable_content'] ?? [];
        if ( empty( $rule['paths'] ) || $language !== 'zh_HK' ) {
            return $redirect;
        }
        $slug = trim( explode( '?', str_replace( home_url() . '/', '', $url ) )[0], '/' );
        $listed = in_array( $slug === '' ? '{{home}}' : $slug, array_map( static fn ( string $path ): string => trim( $path, '/' ), explode( "\n", $rule['paths'] ) ), true );
        return $listed === ( $rule['option'] === 'exclude' ) ? false : $redirect;
    }
}

namespace {
    use YangSheep\Cache\YSCache;
    use YangSheep\Cache\YSCacheCatchUp;
    use YangSheep\Cache\YSCacheEarly;
    use YangSheep\Cache\YSCacheEarlyRequest as Request;
    use YangSheep\Cache\YSCacheEarlyStore as Store;
    use YangSheep\Cache\YSCacheIntegrations;
    use YangSheep\Cache\YSCachePreload as Preload;
    use YangSheep\Cache\YSCacheSitemaps;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    final class WP_Term {
        public function __construct( public string $taxonomy, public string $slug ) {}
    }

    final class WP_Error {
        public function __construct( private string $message ) {}

        public function get_error_message(): string {
            return $this->message;
        }
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
        }
    }

    function apply_filters( string $hook, $value, ...$args ) {
        return array_key_exists( $hook, $GLOBALS['filters'] ?? [] ) ? $GLOBALS['filters'][ $hook ] : $value;
    }

    function add_filter( string $hook, $callback, int $priority = 10, int $accepted = 1 ): void {
        $GLOBALS['hooks'][] = [ 'filter', $hook, $callback, $priority ];
    }

    function add_action( string $hook, $callback, int $priority = 10, int $accepted = 1 ): void {
        $GLOBALS['hooks'][] = [ 'action', $hook, $callback, $priority ];
    }

    function remove_filter( string $hook, $callback, int $priority = 10 ): bool {
        $GLOBALS['hooks'][] = [ 'remove_filter', $hook, $callback, $priority ];
        return true;
    }

    function get_taxonomies( array $args = [], string $output = 'names' ): array {
        $GLOBALS['taxonomy_query'] = [ $args, $output ];
        return $GLOBALS['fixture_taxonomies'] ?? [];
    }

    function get_post_types( array $args = [], string $output = 'names' ): array {
        $GLOBALS['post_type_query'] = [ $args, $output ];
        return [ 'post' => 'post', 'page' => 'page', 'attachment' => 'attachment', 'product' => 'product', 'portfolio' => 'portfolio', 'hidden_type' => 'hidden_type',
            'ct_content_block' => 'ct_content_block', 'bricks_template' => 'bricks_template', ...( $GLOBALS['more_types'] ?? [] ) ];
    }

    function is_post_type_viewable( $type ): bool {
        return $type !== 'hidden_type';
    }

    function has_shortcode( string $content, string $tag ): bool {
        return str_contains( $content, '[' . $tag . ']' );
    }

    function has_block( string $block, $post = null ): bool {
        return is_string( $post ) && str_contains( $post, '<!-- wp:' . $block . ' ' );
    }

    function WC() {
        return null;
    }

    function wp_remote_retrieve_header( $response, string $header ) {
        return $response['headers'][ strtolower( $header ) ] ?? '';
    }

    function wp_salt( string $scope ): string {
        return 'preload-fixture-' . $scope;
    }

    function wp_next_scheduled( string $hook ) {
        return $GLOBALS['scheduled'][ $hook ] ?? false;
    }

    function wp_schedule_event( int $time, string $recurrence, string $hook ): bool {
        $GLOBALS['scheduled'][ $hook ] = $time;
        $GLOBALS['recurrence'][ $hook ] = $recurrence;
        return true;
    }

    function wp_clear_scheduled_hook( string $hook ): int {
        unset( $GLOBALS['scheduled'][ $hook ] );
        return 1;
    }

    function wp_unschedule_event( int $time, string $hook ): bool {
        unset( $GLOBALS['scheduled'][ $hook ] );
        return true;
    }

    function wp_doing_cron(): bool {
        return $GLOBALS['doing_cron'] ?? false;
    }

    /** 每一輪在送出第一個請求前呼叫：$GLOBALS['prepare_seconds'] 模擬整理預載清單花掉的時間（只算一次）。 */
    function get_locale(): string {
        if ( isset( $GLOBALS['prepare_seconds'] ) ) {
            $GLOBALS['clock'] = ( $GLOBALS['clock'] ?? 0.0 ) + $GLOBALS['prepare_seconds'];
            unset( $GLOBALS['prepare_seconds'] );
        }
        return 'zh_TW';
    }

    /**
     * $GLOBALS['home_host'] 模擬多語外掛把 home_url() 換成語言網域的請求（例如 WP-Cron 在語言網域執行）；
     * $GLOBALS['home_scheme'] = 'http' 模擬存成 http:// 的語言網域，或只有 HTTP 的網站位址。
     * $GLOBALS['home_prefix'] = '/de' 模擬 TranslatePress 在語言前綴的前台請求裡把 home_url() 換成語言首頁（home 選項不變）；
     * trp_skip_add_language_to_home_url 傳回 true 時它不加。
     */
    function home_url( string $path = '' ): string {
        $skip = null;
        foreach ( $GLOBALS['hooks'] ?? [] as [ $type, $hook, $callback ] ) {
            if ( $hook === 'trp_skip_add_language_to_home_url' ) {
                $skip = $type === 'filter' ? $callback : null;
            }
        }
        $prefix = $skip !== null && $skip( false ) ? '' : ( $GLOBALS['home_prefix'] ?? '' );
        return ( $GLOBALS['home_scheme'] ?? 'https' ) . '://' . ( $GLOBALS['home_host'] ?? 'store.example.test' ) . $prefix . $path;
    }

    function wc_get_page_permalink( string $page ): string {
        return home_url( '/' . $page . '/' );
    }

    function wc_get_page_id( string $page ): int {
        return [ 'cart' => 5, 'checkout' => 6, 'myaccount' => 7, 'shop' => $GLOBALS['shop_page'] ?? 9 ][ $page ] ?? -1;
    }

    /** 與 WordPress 相同：完整網址不在 home_url() 底下時認不出來。 */
    function url_to_postid( string $url ): int {
        return str_starts_with( $url, 'https:' ) && ! str_starts_with( $url, home_url( '/' ) ) ? 0 : ( $GLOBALS['url_ids'][ $url ] ?? 0 );
    }

    function get_post_status( int $id ): string {
        return $GLOBALS['post_status'][ $id ] ?? 'publish';
    }

    function get_post( int $id ): ?object {
        if ( ! isset( $GLOBALS['post_types'][ $id ] ) && ! isset( $GLOBALS['permalinks'][ $id ] ) ) {
            return null;
        }
        return (object) [ 'ID' => $id, 'post_type' => $GLOBALS['post_types'][ $id ] ?? 'page', 'post_status' => $GLOBALS['post_status'][ $id ] ?? 'publish',
            'post_password' => $GLOBALS['post_password'][ $id ] ?? '' ];
    }

    function pll_get_post_translations( int $id ): array {
        return $GLOBALS['pll_translations'][ $id ] ?? [];
    }

    function pll_languages_list( array $args = [] ): array {
        return $GLOBALS['pll_languages'] ?? [];
    }

    function pll_home_url( string $language = '' ): string {
        return $GLOBALS['pll_homes'][ $language ] ?? home_url( '/' );
    }

    /** $GLOBALS['pll_default_locale'] 是 Polylang 預設語言的語系；沒有設定時與 Polylang 一樣回傳 false（還沒有語言）。 */
    function pll_default_language( string $field = 'slug' ) {
        return $field === 'locale' ? ( $GLOBALS['pll_default_locale'] ?? false ) : false;
    }

    /** $GLOBALS['site_options'] 覆寫測試網站的選項。 */
    function get_option( string $name, $default = false ) {
        return ( $GLOBALS['site_options'] ?? [] )[ $name ] ?? [ 'page_for_posts' => 8, 'show_on_front' => 'page', 'ys_ec_page_shop_id' => '13', 'ys_ec_page_cart_id' => '41', 'ys_ec_page_checkout_id' => '42',
            'trp_settings' => [ 'publish-languages' => [ 'zh_HK', 'en_US' ], 'default-language' => 'zh_HK' ] + ( $GLOBALS['trp_extra'] ?? [] ),
            'trp_advanced_settings' => $GLOBALS['trp_advanced'] ?? [], 'home' => $GLOBALS['home_option'] ?? 'https://store.example.test' ][ $name ] ?? $default;
    }

    /** 固定網址由 home_url() 組成：語言前綴的前台請求裡也帶著前綴。 */
    function get_permalink( $post ) {
        $link = $GLOBALS['permalinks'][ is_object( $post ) ? $post->ID : (int) $post ] ?? false;
        return is_string( $link ) && ( $GLOBALS['home_prefix'] ?? '' ) !== '' ? str_replace( 'https://store.example.test/', home_url( '/' ), $link ) : $link;
    }

    function taxonomy_exists( string $taxonomy ): bool {
        return in_array( $taxonomy, [ 'product_cat', 'product_tag' ], true );
    }

    function get_terms( array $args ): array {
        $GLOBALS['term_queries'][] = $args;
        return $GLOBALS['fixture_terms'][ $args['taxonomy'] ] ?? [];
    }

    function get_term_link( WP_Term $term ): string {
        return home_url( '/' . $term->taxonomy . '/' . $term->slug . '/' );
    }

    function post_type_exists( string $type ): bool {
        return in_array( $type, [ 'page', 'post', 'product', 'portfolio', 'ct_content_block', 'bricks_template', ...( $GLOBALS['more_types'] ?? [] ) ], true );
    }

    function get_object_taxonomies( string $type ): array {
        return $type === 'product' ? [ 'product_cat', 'product_tag' ] : [ 'category', 'post_tag' ];
    }

    function get_posts( array $args ): array {
        // 「不要快取這個頁面」一次查多種內容類型（陣列）：記在 'any' 底下。
        $type = is_array( $args['post_type'] ) ? 'any' : $args['post_type'];
        $GLOBALS['post_queries'][ $type ] = $args;
        $GLOBALS['post_pages'][ $type ][] = $args['paged'] ?? null;
        $exclude = array_map( 'intval', (array) ( $args['exclude'] ?? [] ) );
        $all = array_values( array_filter( $GLOBALS['fixture_posts'][ $type ] ?? [], static fn ( object $post ): bool => ! in_array( (int) $post->ID, $exclude, true ) ) );
        $size = (int) ( $args['numberposts'] ?? count( $all ) );
        return array_slice( $all, ( max( 1, (int) ( $args['paged'] ?? 1 ) ) - 1 ) * $size, $size );
    }

    function is_wp_error( $thing ): bool {
        return $thing instanceof WP_Error;
    }

    function wp_remote_retrieve_response_code( $response ) {
        return $response['response']['code'] ?? '';
    }

    /**
     * 模擬本機回送：伺服器端驗證簽章，寫入端只在乾淨請求時依請求的裝置寫入早期儲存區。
     * 與 WordPress 的 HTTP 函式庫（Requests 的 IRI 正規化）相同，送出的網址百分比編碼一律是大寫。
     */
    function wp_remote_get( string $url, array $args ) {
        $GLOBALS['remote'][] = [ $url, $args ];
        $GLOBALS['clock'] = ( $GLOBALS['clock'] ?? 0.0 ) + ( $GLOBALS['page_seconds'] ?? 0.0 );
        $parts = parse_url( $url );
        $sent = (string) preg_replace_callback( '~%[0-9a-f]{2}~i', static fn ( array $octet ): string => strtoupper( $octet[0] ),
            $parts['path'] . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' ) );
        $server = [
            'REQUEST_METHOD' => 'GET', 'HTTPS' => 'on', 'HTTP_HOST' => $parts['host'], 'REQUEST_URI' => $sent,
            'HTTP_USER_AGENT' => $args['user-agent'], 'HTTP_ACCEPT' => $args['headers']['Accept'],
            'HTTP_ACCEPT_LANGUAGE' => $args['headers']['Accept-Language'], 'HTTP_SEC_CH_UA_MOBILE' => $args['headers']['Sec-CH-UA-Mobile'],
            Request::PRELOAD_HEADER => $args['headers']['X-YS-Cache-Preload'],
        ];
        if ( ! Preload::verify( $server, wp_salt( 'auth' ), time() ) ) {
            return [ 'response' => [ 'code' => 403 ] ];
        }
        // 只有部分網址轉址（$GLOBALS['redirect_paths']）。
    if ( in_array( (string) parse_url( $url, PHP_URL_PATH ), $GLOBALS['redirect_paths'] ?? [], true ) ) {
        return [ 'response' => [ 'code' => 301 ], 'headers' => [ 'location' => 'https://store.example.test/elsewhere/' ] ];
    }
    // 整站暫時轉址（$GLOBALS['site_redirects'] 是目標網址）。
        if ( ( $GLOBALS['site_redirects'] ?? null ) !== null ) {
            return [ 'response' => [ 'code' => 307 ], 'headers' => [ 'location' => $GLOBALS['site_redirects'] ] ];
        }
        // 回送由網站本身的網域以 HTTPS 處理，寫入端的主機是 storeHost()：存成 http:// 的語言網域觸發的預載也一樣。
        $site = array_replace( YSCacheEarly::config( [] ), [ 'host' => YSCacheEarly::storeHost() ] );
        $writer = Request::writerPath( $server + [ 'QUERY_STRING' => (string) ( explode( '?', $sent, 2 )[1] ?? '' ) ], $args['cookies'], $site );
        if ( $writer !== null && ! in_array( $writer['path'], $GLOBALS['uncacheable'] ?? [], true ) ) {
            Store::write( YSCacheEarly::$directory, YSCacheEarly::storeHost(), $writer['path'], Store::snapshot( YSCacheEarly::$directory, $writer['path'] ),
                [ 'Content-Type: text/html; charset=UTF-8' ], '<!doctype html><html><body>' . $writer['path'] . '</body></html>', $GLOBALS['page_ttl'][ $writer['path'] ] ?? 36000, $writer['variant'], $GLOBALS['policy_digest'] ?? '',
                null, $writer['query'] ?? '' );
        }
        return [ 'response' => [ 'code' => 200 ] ];
    }

    /** sitemap 讀取（YSCacheSitemaps）：$GLOBALS['sitemap_files'] 是網址 => 內容（WP_Error 表示連線失敗），其他網址回應 404。 */
    function wp_safe_remote_get( string $url, array $args ) {
        $GLOBALS['sitemap_requests'][] = $url;
        $GLOBALS['sitemap_args'] = $args;
        $body = $GLOBALS['sitemap_files'][ $url ] ?? null;
        if ( $body instanceof WP_Error ) {
            return $body;
        }
        return $body === null ? [ 'response' => [ 'code' => 404 ], 'body' => 'Not found' ] : [ 'response' => [ 'code' => 200 ], 'body' => $body ];
    }

    function wp_remote_retrieve_body( $response ): string {
        return (string) ( $response['body'] ?? '' );
    }

    function __( string $text, string $domain = 'default' ): string {
        return $text;
    }

    function get_transient( string $name ) {
        return $GLOBALS['transients'][ $name ] ?? false;
    }

    function set_transient( string $name, $value, int $expiration = 0 ): bool {
        $GLOBALS['transients'][ $name ] = $value;
        $GLOBALS['transient_ttl'][ $name ] = $expiration;
        return true;
    }

    function delete_transient( string $name ): bool {
        unset( $GLOBALS['transients'][ $name ] );
        return true;
    }

    function registered( string $type, string $hook ): array {
        return array_values( array_filter( $GLOBALS['hooks'] ?? [], static fn ( array $entry ): bool => $entry[0] === $type && $entry[1] === $hook ) );
    }

    $wpdb = new class {
        public string $options = 'wp_options';

        public function esc_like( string $text ): string {
            return addcslashes( $text, '_%\\' );
        }

        public function prepare( string $query, ...$args ): string {
            $GLOBALS['wpdb_like'] = $args[0];
            return $query;
        }

        public function get_col( string $query ): array {
            return [ '41', '0', 'not-a-number' ];
        }
    };

    // 子程序（這個檔案以 --locked-fatal <儲存區目錄> 執行）：讀取佇列時記憶體用盡（攔不到的致命錯誤，發生在 preload.lock 裡），
    // 之後的 shutdown 函式照常執行，再寫一次佇列（逐頁清除後的 checkpoint()）。先回報這個請求的加鎖旗標，寫入回來後再回報一次。
    // 鎖本身的狀態只供判讀：PHP 8.5.4 這時仍持有它，8.5.13 已經先釋放。
    if ( ( $argv[1] ?? '' ) === '--locked-fatal' ) {
        $directory = (string) ( $argv[2] ?? '' );
        define( 'ABSPATH', $directory . '/public/' );
        require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
        require dirname( __DIR__ ) . '/src/YSCacheEarlyRequest.php';
        require dirname( __DIR__ ) . '/src/YSCacheIntegrations.php';
        require dirname( __DIR__ ) . '/src/YSCachePreload.php';
        YSCacheEarly::$directory = $directory;
        register_shutdown_function( static function () use ( $directory ): void {
            ini_set( 'memory_limit', '-1' );
            $other = fopen( $directory . '/preload.lock', 'c+b' );
            echo flock( $other, LOCK_EX | LOCK_NB ) ? "lock free\n" : "lock held\n";
            fclose( $other );
            echo ( new ReflectionProperty( Preload::class, 'locking' ) )->getValue() ? "guard set\n" : "guard clear\n";
            Preload::purgedPage( '/after-fatal/' );
            Preload::checkpoint();
            echo "checkpoint returned\n";
        } );
        ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 4194304 ) );
        Preload::writeQueue( $directory, [ '/during-fatal/' ], false );
        echo "no fatal error\n";
        exit;
    }

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-preload-test-' . bin2hex( random_bytes( 8 ) );
    define( 'ABSPATH', $root . '/public/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    $_SERVER['DOCUMENT_ROOT'] = ABSPATH;
    if ( ! mkdir( WP_CONTENT_DIR, 0700, true ) ) {
        throw new RuntimeException( 'Could not create the fixture document root.' );
    }

    try {
        require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
        require dirname( __DIR__ ) . '/src/YSCacheEarlyRequest.php';
        require dirname( __DIR__ ) . '/src/YSCacheIntegrations.php';
        require dirname( __DIR__ ) . '/src/YSCacheInvalidation.php';
        require dirname( __DIR__ ) . '/src/YSCachePreload.php';
        require dirname( __DIR__ ) . '/src/YSCacheSitemaps.php';
        define( 'YS_ECOMMERCE_VERSION', '3.0.1' );
        $host = YSCacheEarly::host();
        $key = wp_salt( 'auth' );

        // 簽章：<unix>.<HMAC>，綁定路徑，300 秒內有效。
        $now = 1764000000;
        $token = Preload::sign( '/product/soap/', $now, $key );
        expect_same( 1, preg_match( '~\A1764000000\.[a-f0-9]{64}\z~', $token ), 'Token format' );
        expect_same( hash_hmac( 'sha256', 'ys-cache-preload|1764000000|/product/soap/', $key ), substr( $token, 11 ), 'Token message layout' );
        $signed = [ 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/product/soap/', Request::PRELOAD_HEADER => $token ];
        expect_same( true, Preload::verify( $signed, $key, $now ), 'Accept a valid token' );
        expect_same( true, Preload::verify( $signed, $key, $now + 300 ), 'Accept a token at the edge of the window' );
        expect_same( true, Preload::verify( array_replace( $signed, [ 'REQUEST_METHOD' => 'HEAD' ] ), $key, $now ), 'Accept HEAD' );
        expect_same( false, Preload::verify( $signed, $key, $now + 301 ), 'Reject an expired token' );
        expect_same( false, Preload::verify( $signed, $key, $now - 301 ), 'Reject a token from the future' );
        expect_same( false, Preload::verify( array_replace( $signed, [ 'REQUEST_URI' => '/product/other/' ] ), $key, $now ), 'Reject a token for another path' );
        expect_same( false, Preload::verify( array_replace( $signed, [ 'REQUEST_URI' => '/product/soap/?add-to-cart=12' ] ), $key, $now ), 'Reject a query string' );
        expect_same( false, Preload::verify( array_replace( $signed, [ 'REQUEST_METHOD' => 'POST' ] ), $key, $now ), 'Reject POST' );
        $tampered = substr( $token, 0, -1 ) . ( substr( $token, -1 ) === '0' ? '1' : '0' );
        expect_same( false, Preload::verify( array_replace( $signed, [ Request::PRELOAD_HEADER => $tampered ] ), $key, $now ), 'Reject a tampered signature' );
        expect_same( false, Preload::verify( array_replace( $signed, [ Request::PRELOAD_HEADER => ( $now + 1 ) . substr( $token, 10 ) ] ), $key, $now ), 'Reject a moved timestamp' );
        expect_same( false, Preload::verify( array_replace( $signed, [ Request::PRELOAD_HEADER => strtoupper( $token ) ] ), $key, $now ), 'Reject a malformed token' );
        expect_same( false, Preload::verify( array_replace( $signed, [ Request::PRELOAD_HEADER => [ $token ] ] ), $key, $now ), 'Reject a non-string header' );
        expect_same( false, Preload::verify( $signed, 'another-site-salt', $now ), 'Reject a token signed with another key' );
        expect_same( false, Preload::verify( $signed, '', $now ), 'Reject when no key is available' );
        expect_same( false, Preload::verify( array_diff_key( $signed, [ Request::PRELOAD_HEADER => true ] ), $key, $now ), 'Reject a request without the header' );
        // WordPress 的 HTTP 函式庫（Requests）送出前把百分比編碼改成大寫：以小寫固定網址簽章的預載仍要通過驗證。
        $lowerPath = '/product-category/%e6%89%8b%e5%b7%a5%e7%9a%82/';
        $upperPath = '/product-category/%E6%89%8B%E5%B7%A5%E7%9A%82/';
        $loopback = [ 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $upperPath, Request::PRELOAD_HEADER => Preload::sign( $lowerPath, $now, $key ) ];
        expect_same( true, Preload::verify( $loopback, $key, $now ), 'Accept a loopback whose percent-encoding the HTTP library uppercased' );
        expect_same( Preload::sign( $lowerPath, $now, $key ), Preload::sign( $upperPath, $now, $key ), 'Sign the canonical path' );
        expect_same( false, Preload::verify( array_replace( $signed, [ 'REQUEST_URI' => '/Product/soap/' ] ), $key, $now ), 'Letter case outside percent-encoding is still another path' );
        // YS CART 的 ?product= 等另外快取的參數：簽章綁定路徑加正規化的參數。
        $productItem = '/store/?product=%e4%b8%8a%e5%b8%9d-2';
        $productLoopback = [ 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/store/?product=%E4%B8%8A%E5%B8%9D-2', Request::PRELOAD_HEADER => Preload::sign( $productItem, $now, $key ) ];
        expect_same( true, Preload::verify( $productLoopback, $key, $now ), 'Accept a signed product item even with uppercased encoding' );
        expect_same( false, Preload::verify( array_replace( $productLoopback, [ 'REQUEST_URI' => '/store/?product=other' ] ), $key, $now ), 'The signature covers the parameter value' );
        expect_same( false, Preload::verify( array_replace( $productLoopback, [ 'REQUEST_URI' => '/store/' ] ), $key, $now ), 'The signature covers the presence of the parameter' );
        expect_same( false, Preload::verify( array_replace( $productLoopback, [ 'REQUEST_URI' => '/store/?ys_ec_page=2&ys_ec_cat=soap', Request::PRELOAD_HEADER => Preload::sign( '/store/?ys_ec_page=2&ys_ec_cat=soap', $now, $key ) ] ), $key, $now ),
            'Reject a noncanonical (unsorted) query even when signed' );

        // register()：掛上排程、清除事件，並讓有效的預載請求不建立 PixelYourSite session（同一請求只判斷一次）。
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/shop/';
        $_SERVER[ Request::PRELOAD_HEADER ] = Preload::sign( '/shop/', time(), $key );
        Preload::register();
        expect_same( true, Preload::isPreloadRequest(), 'Recognize the signed loopback request' );
        $skip = registered( 'filter', 'pys_skip_session' );
        expect_same( 1, count( $skip ), 'Skip the tracking session for preload renders' );
        expect_same( [ '__return_true', PHP_INT_MAX ], [ $skip[0][2], $skip[0][3] ], 'Skip the tracking session with the last word' );
        Preload::skipTrackingSession();
        expect_same( 1, count( registered( 'filter', 'pys_skip_session' ) ), 'Add the session filter once' );
        $limiter = registered( 'filter', 'ys_ec_rate_limit_enabled' );
        expect_same( [ 1, '__return_false', PHP_INT_MAX ], [ count( $limiter ), $limiter[0][2] ?? null, $limiter[0][3] ?? null ], 'Exempt signed preloads from the YS CART filter rate limit' );
        unset( $_SERVER[ Request::PRELOAD_HEADER ] );
        expect_same( true, Preload::isPreloadRequest(), 'Cache the decision for the request' );
        expect_same( [ Preload::class, 'run' ], registered( 'action', 'ys_cache_preload' )[0][2] ?? null, 'Run on the cron event' );
        expect_same( [ Preload::class, 'enqueueAll' ], registered( 'action', 'ys_cache_purged_all' )[0][2] ?? null, 'Queue all pages after a site purge' );
        expect_same( [ Preload::class, 'purgedPage' ], registered( 'action', 'ys_cache_purged_page' )[0][2] ?? null, 'Queue a page after a page purge' );
        expect_same( 0, registered( 'action', 'plugins_loaded' )[0][3] ?? null, 'Re-check the session skip early when loaded before pluggable functions' );
        expect_same( 1, count( registered( 'action', 'init' ) ), 'Maintain the schedule on init' );
        expect_same( [ 'existing' => [ 'interval' => 300 ], 'ys_cache_minute' => [ 'interval' => 60, 'display' => 'YS CACHE' ] ],
            Preload::cronSchedules( [ 'existing' => [ 'interval' => 300 ] ] ), 'Add a one-minute schedule' );

        // 預載的兩種身分：與 wp_is_mobile() 相同地對應到桌機 d 與手機 m。
        foreach ( [ 'd' => '?0', 'm' => '?1' ] as $device => $hint ) {
            $args = Preload::requestArgs( $device, 'signed-token', 'zh_TW' );
            expect_same( $device === 'm' ? Preload::PHONE_AGENT : Preload::DESKTOP_AGENT, $args['user-agent'], 'Use the device user agent: ' . $device );
            expect_same( true, str_ends_with( $args['user-agent'], ' YSCachePreload/1' ), 'Identify the preloader in the user agent' );
            expect_same( $device, Request::variant( Preload::server( $device, 'zh_TW' ), [] ), 'Map the preload identity to the variant: ' . $device );
            expect_same( $device, Request::variant( [ 'HTTP_USER_AGENT' => $args['user-agent'] ], [] ), 'The user agent alone selects the same variant: ' . $device );
            expect_same( $device === 'm', Request::isMobile( [ 'HTTP_USER_AGENT' => $args['user-agent'] ] ), 'Match wp_is_mobile(): ' . $device );
            expect_same( $device . '-zh_tw', Request::variant( Preload::server( $device, 'zh_TW' ), [ 'languages' => [ 'en_US', 'zh_TW' ] ] ), 'Fill the site-language suggestion variant: ' . $device );
            expect_same( [
                'timeout' => 20, 'redirection' => 0, 'limit_response_size' => 8388608, 'sslverify' => false, 'cookies' => [], 'user-agent' => $args['user-agent'],
                'headers' => [ 'Accept' => 'text/html,application/xhtml+xml', 'Accept-Language' => 'zh-TW,zh;q=0.9', 'Sec-CH-UA-Mobile' => $hint, 'X-YS-Cache-Preload' => 'signed-token' ],
            ], $args, 'Send a cookie-free, non-following request that keeps at most 8 MB of the response: ' . $device );
            $loopback = [ 'REQUEST_METHOD' => 'GET', 'HTTPS' => 'on', 'HTTP_HOST' => $host, 'REQUEST_URI' => '/shop/', 'HTTP_ACCEPT' => $args['headers']['Accept'],
                Request::PRELOAD_HEADER => 'signed-token' ] + Preload::server( $device, 'zh_TW' );
            expect_same( [ 'path' => '/shop/', 'variant' => $device ], Request::writerPath( $loopback, [], [ 'host' => $host ] ), 'The loopback qualifies as a clean writer request: ' . $device );
        }
        $GLOBALS['filters']['https_local_ssl_verify'] = true;
        expect_same( true, Preload::requestArgs( 'd', 't', 'en_US' )['sslverify'], 'Honor https_local_ssl_verify' );
        unset( $GLOBALS['filters']['https_local_ssl_verify'] );
        foreach ( [ 'zh_TW' => 'zh-TW,zh;q=0.9', 'en_US' => 'en-US,en;q=0.9', 'ja' => 'ja', 'de_DE_formal' => 'de-DE,de;q=0.9', 'es_419' => 'es-419,es;q=0.9', '' => 'en-US,en;q=0.9', '../x' => 'en-US,en;q=0.9' ] as $locale => $header ) {
            expect_same( $header, Preload::acceptLanguage( (string) $locale ), 'Accept-Language for ' . $locale );
        }

        // 網址轉成本站路徑。
        expect_same( '/product/soap/', Preload::sitePath( 'https://store.example.test/product/soap/', $host ), 'Accept a same-site https URL' );
        expect_same( '/', Preload::sitePath( 'https://STORE.example.test', $host ), 'Treat a bare host as the home path' );
        expect_same( '/x/', Preload::sitePath( 'https://store.example.test:8443/x/', 'store.example.test:8443' ), 'Match an explicit port' );
        foreach ( [
            'http://store.example.test/x/', 'https://other.example.test/x/', 'https://store.example.test/?p=12', 'https://store.example.test/x/#top',
            'https://user:secret@store.example.test/x/', 'https://store.example.test:8443/x/', 'https://store.example.test/wp-admin/',
            'https://store.example.test/feed/', 'https://store.example.test/index.php', 'https://store.example.test/a//b/', 'not a url',
        ] as $url ) {
            expect_same( null, Preload::sitePath( $url, $host ), 'Reject ' . $url );
        }
        $encoded = '/%E6%89%8B%E5%B7%A5%E7%9A%82/';
        $exclude = "/members/*\n/private-page/\n/sale-*\n/手工皂/禮盒/*";
        // 與 YSCache 相同：/private-page/ 不排除沒有結尾斜線的 /private-page（WordPress 會轉址到有斜線的網址）。
        // 百分比編碼統一成小寫的標準路徑，大小寫不同的同一頁只排入一次。
        expect_same( [ '/', '/shop/', '/product/soap/', '/private-page', strtolower( $encoded ) ], Preload::sitePaths( [
            'https://store.example.test/', 'https://store.example.test/shop/', 'https://store.example.test/shop/', '/product/soap/',
            'https://store.example.test/members', 'https://store.example.test/members/vip/', 'https://store.example.test/private-page/',
            'https://store.example.test/private-page', 'https://store.example.test/sale-2026/', 'https://store.example.test' . $encoded,
            strtolower( $encoded ),
            'https://store.example.test' . $encoded . '%E7%A6%AE%E7%9B%92/', 'https://store.example.test/cart/?x=1', false, null, 12, '',
            '//evil.example/x/', '/wp-json/wc/store/', '/' . str_repeat( 'a', 600 ) . '/',
        ], $host, $exclude, 2000 ), 'Keep unique, servable, non-excluded paths' );
        expect_same( [ '/', '/shop/' ], Preload::sitePaths( [ '/', '/shop/', '/about/' ], $host, '', 2 ), 'Cap the number of paths' );
        expect_same( [ '/%e6%89%8b%e5%b7%a5%e7%9a%82/', '/%e6%9b%b8/x/' ], Preload::sitePaths( [ 'https://store.example.test/手工皂/', '/書/x/' ], $host, '', 10 ), 'Percent-encode raw UTF-8 addresses the way browsers send them' );
        // 查詢字串比照讀取器：另外快取的參數正規化後保留，追蹤參數拿掉，其他參數整個略過；排除規則只看路徑。
        expect_same( [ '/store/?product=%e4%b8%8a%e5%b8%9d-2', '/store/?ys_ec_cat=soap&ys_ec_page=2', '/landing/', '/store/?product=a%20b' ], Preload::sitePaths( [
            'https://store.example.test/store/?product=%E4%B8%8A%E5%B8%9D-2', 'https://store.example.test/store/?product=上帝-2',
            '/store/?ys_ec_page=2&ys_ec_cat=soap', 'https://store.example.test/landing/?utm_source=fb', 'https://store.example.test/store/?product=a+b',
            'https://store.example.test/store/?product=12&ref=x', 'https://store.example.test/?p=12', 'https://store.example.test/store/?product=x#reviews',
            'https://store.example.test/members/?product=x', 'https://store.example.test/store/?product=a&product=b',
        ], $host, '/members/*', 20 ), 'Keep cached parameters, strip tracking and skip other query strings' );
        expect_same( [ '/shop/' ], Preload::sitePaths( [ '/sh~op/', '/shop--/', '/-shop/', '/shop/', 'https://store.example.test/Shop/' ], $host, '', 20 ), 'Skip aliases of WordPress slugs' );
        // 外掛產生的 .html 正式網址（Permalink Manager、.html on PAGES）照常預載；/shop./ 這類寫法交給寫入端以 slug 比對。
        expect_same( [ '/sample-page.html', '/product/abc-soap.html' ], Preload::sitePaths( [ '/sample-page.html', '/product/abc-soap.html' ], $host, '', 20 ), 'Preload dotted addresses that plugins generate' );
        expect_same( true, Preload::excluded( '/Members/*', '/members' ), 'Match exclusions case-insensitively like YSCache' );
        expect_same( false, Preload::excluded( '/members/*', '/membership/' ), 'Do not over-match a wildcard base' );
        // 直接輸入中文的規則：「全」（E5 85 A8）、「清」（E6 B8 85）這類含 0x85 位元組的字不會把一條規則切成兩段。
        expect_same( true, Preload::excluded( "/全部商品/*\n/清潔用品/", '/%e5%85%a8%e9%83%a8%e5%95%86%e5%93%81/soap/' ), 'Exclude under a Chinese rule whose characters contain the 0x85 byte' );
        expect_same( true, Preload::excluded( "/全部商品/*\r\n/清潔用品/", '/%e6%b8%85%e6%bd%94%e7%94%a8%e5%93%81/' ), 'Exclude the second Chinese rule after a CRLF' );
        // 錯誤原因可能是翻譯過的中文：截斷時不切在字元中間，preload.json 才寫得回去。
        $message = new ReflectionMethod( Preload::class, 'message' );
        foreach ( [ 0, 1, 2 ] as $shift ) {
            $cut = $message->invoke( null, str_repeat( 'a', $shift ) . str_repeat( '使用者已封鎖透過 HTTP 傳送的要求。', 20 ) );
            expect_same( [ true, true ], [ strlen( $cut ) <= 300 && strlen( $cut ) >= 297, preg_match( '//u', $cut ) === 1 ], 'Cut a Chinese error at a character boundary (shift ' . $shift . ')' );
        }

        // paths()：依重要性排列——首頁與商店頁、頁面（排除私有頁）、分類、商品（含 YS CART）、全部文章與其他內容類型、標籤。
        $directory = $root . '/storage';
        expect_same( true, Store::initialize( $directory ), 'Create the isolated early store' );
        YSCacheEarly::$directory = $directory;
        YSCache::$settings['exclude_paths'] = "/members/*";
        $GLOBALS['permalinks'] = [
            8 => home_url( '/blog/' ), 13 => home_url( '/store/' ), 20 => home_url( '/about/' ), 21 => home_url( '/members/' ), 22 => home_url( '/about/' ),
            23 => home_url( '/my-cart/' ), 24 => home_url( '/basket/' ),
            30 => home_url( '/2026/11/hello/' ), 31 => home_url( '/?p=31' ), 40 => home_url( '/product/soap/' ), 41 => 'https://other.example.test/x/',
            50 => home_url( '/portfolio/work/' ), 51 => home_url( '/ct_content_block/header/' ), 52 => home_url( '/template/footer/' ),
        ];
        $GLOBALS['fixture_taxonomies'] = [
            'category' => (object) [ 'name' => 'category', 'hierarchical' => true ],
            'post_tag' => (object) [ 'name' => 'post_tag', 'hierarchical' => false ],
            'post_format' => (object) [ 'name' => 'post_format', 'hierarchical' => false ],
            'product_cat' => (object) [ 'name' => 'product_cat', 'hierarchical' => true ],
            'product_tag' => (object) [ 'name' => 'product_tag', 'hierarchical' => false ],
        ];
        $GLOBALS['fixture_terms'] = [
            'category' => [ new WP_Term( 'category', 'news' ) ], 'post_tag' => [ new WP_Term( 'post_tag', 'soap' ) ], 'post_format' => [ new WP_Term( 'post_format', 'aside' ) ],
            'product_cat' => [ new WP_Term( 'product_cat', 'soap' ) ], 'product_tag' => [ new WP_Term( 'product_tag', 'gift' ) ],
        ];
        $GLOBALS['fixture_posts'] = [
            // 13 是 YS CART 的商店頁（公開）；23、24 是 YS CART 購物車短代碼與 WooCommerce 購物車區塊頁（私有）。
            'page' => [ (object) [ 'ID' => 20 ], (object) [ 'ID' => 21 ], (object) [ 'ID' => 22 ], (object) [ 'ID' => 13 ],
                (object) [ 'ID' => 23, 'post_content' => '[ys_ec_cart]' ], (object) [ 'ID' => 24, 'post_content' => '<!-- wp:woocommerce/cart /-->' ] ],
            'post' => [ (object) [ 'ID' => 30 ], (object) [ 'ID' => 31 ] ],
            'product' => [ (object) [ 'ID' => 40 ], (object) [ 'ID' => 41 ] ],
            'portfolio' => [ (object) [ 'ID' => 50 ] ],
            // 版面區塊與範本（Blocksy、Bricks）：內容類型雖然公開，訪客打開是 404 或轉址，不預載。
            'ct_content_block' => [ (object) [ 'ID' => 51 ] ], 'bricks_template' => [ (object) [ 'ID' => 52 ] ],
        ];
        $GLOBALS['hooks'] = [];
        $sitePaths = [ '/', '/shop/', '/store/', '/blog/', '/about/', '/category/news/', '/product_cat/soap/', '/store/category/gift-box/',
            '/store/?ys_ec_cat=query-only', '/product/soap/', '/store/ascii-gift/', '/store/?product=%e4%b8%8a%e5%b8%9d-2', '/2026/11/hello/', '/portfolio/work/',
            '/post_tag/soap/', '/product_tag/gift/' ];
        expect_same( $sitePaths, Preload::paths(), 'Collect the public pages to warm, most important first' );
        expect_same( [ 5, 6, 7, 41, 42 ], $GLOBALS['post_queries']['page']['exclude'], 'Exclude cart, checkout, account and private YS CART pages, but not the YS CART shop' );
        foreach ( [ 'page', 'post', 'product', 'portfolio' ] as $type ) {
            $query = $GLOBALS['post_queries'][ $type ];
            expect_same( [ 'publish', false, 200, 1 ], [ $query['post_status'], $query['has_password'], $query['numberposts'], $query['paged'] ], 'Query published, unprotected ' . $type . ' in batches' );
        }
        expect_same( false, isset( $GLOBALS['post_queries']['hidden_type'] ) || isset( $GLOBALS['post_queries']['attachment'] ), 'Skip attachments and content types that cannot be viewed' );
        expect_same( [ [ 'public' => true, 'publicly_queryable' => true ], 'objects' ], $GLOBALS['taxonomy_query'], 'Look up every public taxonomy' );
        expect_same( [ 'category', 'product_cat', 'post_tag', 'product_tag' ], array_column( $GLOBALS['term_queries'], 'taxonomy' ), 'Warm categories before tags and skip post formats' );
        expect_same( [ true ], array_values( array_unique( array_column( $GLOBALS['term_queries'], 'hide_empty' ) ) ), 'Warm only non-empty terms' );
        expect_same( [ [ '' ], [ '' ] ], [ array_values( array_unique( array_column( $GLOBALS['post_queries'], 'lang' ) ) ), array_values( array_unique( array_column( $GLOBALS['term_queries'], 'lang' ) ) ) ],
            'Ask Polylang for every language, not only the language of the current request' );
        expect_same( [ true, false ], $GLOBALS['ys_category_query'], 'List only visible YS CART categories' );
        $sitemapHooks = array_values( array_filter( $GLOBALS['hooks'], static fn ( array $hook ): bool => $hook[1] === 'ys_ec_product_sitemap_limit' ) );
        expect_same( [ 'filter', 'remove_filter' ], array_column( $sitemapHooks, 0 ), 'Cap the YS CART product sitemap only while reading it' );
        // 商品之前已有 10 個路徑（首頁、商店、文章列表、頁面、分類與 WooCommerce 商品），YS CART 只需要補滿剩下的名額。
        expect_same( [ 1990, true ], [ ( $sitemapHooks[0][2] )(), $sitemapHooks[0][2] === $sitemapHooks[1][2] ], 'Ask YS CART only for the products that still fit' );

        // 全部文章都會列入（每批 200 篇）；超過 2,000 個網址時保留重要性較高的頁面、分類與商品。
        foreach ( range( 1, 2100 ) as $i ) {
            $GLOBALS['permalinks'][ 1000 + $i ] = home_url( '/post-' . $i . '/' );
        }
        $GLOBALS['fixture_posts']['post'] = array_map( static fn ( int $i ): object => (object) [ 'ID' => 1000 + $i ], range( 1, 450 ) );
        $GLOBALS['post_pages'] = [];
        $paths = Preload::paths();
        expect_same( [ 1, 2, 3 ], $GLOBALS['post_pages']['post'], 'Query every post in batches of 200' );
        expect_same( [ true, true ], [ in_array( '/post-1/', $paths, true ), in_array( '/post-450/', $paths, true ) ], 'Include older posts as well as recent ones' );
        $GLOBALS['fixture_posts']['post'] = array_map( static fn ( int $i ): object => (object) [ 'ID' => 1000 + $i ], range( 1, 2100 ) );
        $GLOBALS['post_pages'] = [];
        $GLOBALS['term_queries'] = [];
        $paths = Preload::paths();
        expect_same( 2000, count( $paths ), 'Cap the list at 2,000 paths' );
        expect_same( [ 10, false, [ 'category', 'product_cat' ] ], [ count( $GLOBALS['post_pages']['post'] ), isset( $GLOBALS['post_pages']['portfolio'] ), array_column( $GLOBALS['term_queries'], 'taxonomy' ) ],
            'Stop loading posts once the list is full and skip the sources after it' );
        expect_same( [ 'menu_order' => 'ASC', 'ID' => 'ASC' ], $GLOBALS['post_queries']['page']['orderby'], 'Break ties by ID so batch boundaries never repeat or skip a page' );
        expect_same( [ true, true, true, false, false ], [ in_array( '/category/news/', $paths, true ), in_array( '/store/ascii-gift/', $paths, true ),
            in_array( '/post-1/', $paths, true ), in_array( '/post-2000/', $paths, true ), in_array( '/product_tag/gift/', $paths, true ) ], 'Keep pages, categories and products ahead of the oldest posts and tags' );
        $GLOBALS['fixture_posts']['post'] = [ (object) [ 'ID' => 30 ], (object) [ 'ID' => 31 ] ];

        // 帶其他查詢字串的本站網址提前快取不能送出：預載略過，但記下來讓設定頁說明。YS CART 的 ?product= 等另外快取的參數照常排入。
        expect_same( [ '/?p=2', '/store/?product=x&ref=1' ], Preload::queryUrls( [ 'https://store.example.test/store/?product=x', 'https://other.example.test/?p=1', '/relative/?x=1',
            'https://store.example.test/plain/', 'http://store.example.test/?p=3', 'https://STORE.example.test/?p=2', 'https://store.example.test/store/?product=x&ref=1',
            'https://store.example.test/landing/?utm_source=fb' ], $host ), 'Collect same-site addresses whose query string cannot be cached' );

        // TranslatePress：每個網址的各語言版本緊跟在後，重要頁面的翻譯先排入。
        $GLOBALS['trp_enabled'] = true;
        $translated = Preload::paths();
        expect_same( [ '/', '/en/', '/shop/', '/en/shop/', '/store/', '/en/store/' ], array_slice( $translated, 0, 6 ), 'Interleave translated addresses after each page' );
        expect_same( count( $sitePaths ) * 2, count( $translated ), 'Preload every page in every published language' );
        // 「預設語言也使用子目錄」：每個發布語言都換出與原網址不同的網址，原網址只會轉址到它們，只排入轉換結果。
        $GLOBALS['trp_default_prefix'] = true;
        $prefixed = Preload::paths();
        expect_same( [ [ '/zh/', '/en/', '/zh/shop/', '/en/shop/' ], count( $sitePaths ) * 2, false, false ],
            [ array_slice( $prefixed, 0, 4 ), count( $prefixed ), in_array( '/', $prefixed, true ), in_array( '/shop/', $prefixed, true ) ],
            'Leave out the original address when every published language has its own address' );
        unset( $GLOBALS['trp_default_prefix'] );
        // 「不翻譯某些路徑」：不翻譯的頁面只有沒有語言前綴的網址能看，各語言的網址（包括預設語言的子目錄）都轉址到它，所以只排入它。
        // 只翻譯指定的路徑時，有翻譯的頁面也不從這個網址轉到預設語言的子目錄，連同各語言的網址一起排入。
        $rules = [ 'exclude' => "{{home}}\n/about/\n/store/", 'include' => '/shop/' ];
        $watched = [ '/', '/zh/', '/en/', '/shop/', '/zh/shop/', '/en/shop/', '/about/', '/zh/about/', '/en/about/',
            '/store/?product=%e4%b8%8a%e5%b8%9d-2', '/zh/store/?product=%e4%b8%8a%e5%b8%9d-2', '/en/store/?product=%e4%b8%8a%e5%b8%9d-2' ];
        $listed = static fn (): array => array_values( array_intersect( $GLOBALS['trp_list'] = Preload::paths(), $watched ) );
        $useRule = static function ( string $mode ) use ( $rules ): void {
            $GLOBALS['trp_advanced'] = [ 'translateable_content' => [ 'option' => $mode, 'paths' => $rules[ $mode ] ] ];
        };
        foreach ( [ [ false, 'exclude', [ '/shop/', '/en/shop/' ] ], [ false, 'include', [ '/shop/', '/en/shop/' ] ],
            [ true, 'exclude', [ '/zh/shop/', '/en/shop/' ] ], [ true, 'include', [ '/shop/', '/zh/shop/', '/en/shop/' ] ] ] as [ $prefix, $mode, $shop ] ) {
            $GLOBALS['trp_default_prefix'] = $prefix;
            $GLOBALS['trp_extra'] = $prefix ? [ 'add-subdirectory-to-default-language' => 'yes', 'url-slugs' => [ 'zh_HK' => 'zh', 'en_US' => 'en' ] ] : [];
            $useRule( $mode );
            expect_same( [ '/', ...$shop, '/about/', '/store/?product=%e4%b8%8a%e5%b8%9d-2' ], $listed(),
                'List the addresses that answer under the path rules of TranslatePress: ' . $mode . ( $prefix ? ', default language in a subdirectory' : '' ) );
            if ( $mode === 'include' ) {
                expect_same( count( $sitePaths ) - 1 + count( $shop ), count( $GLOBALS['trp_list'] ), 'List every page that is not translated once' );
            }
        }
        // WordPress 裝在子目錄：規則比對的是網站位址底下的路徑。沒有列在規則裡的頁面照一般規則處理（null）。
        $GLOBALS['home_option'] = 'https://store.example.test/blog';
        $GLOBALS['home_prefix'] = '/blog';
        $useRule( 'exclude' );
        expect_same( [ '/blog/about/', '/blog/about/', '/blog/store/?product=x', '/blog/', null, null ], array_map( static fn ( string $path ): ?string =>
            YSCacheIntegrations::plainAddress( 'https://store.example.test' . $path )['path'] ?? null, [ '/blog/about/', '/blog/en/about/', '/blog/zh/store/?product=x', '/blog/zh/', '/blog/shop/', '/blog/en/shop/' ] ),
            'Compare the path below a site address that has a path of its own' );
        unset( $GLOBALS['home_option'], $GLOBALS['home_prefix'], $GLOBALS['trp_default_prefix'], $GLOBALS['trp_extra'], $GLOBALS['trp_advanced'] );
        // 轉換器對某個網址出錯時只略過那個網址的翻譯；清單滿了就不再轉換。
        $GLOBALS['trp_throw'] = 'https://store.example.test/shop/';
        $broken = Preload::paths();
        expect_same( [ true, false, true ], [ in_array( '/shop/', $broken, true ), in_array( '/en/shop/', $broken, true ), in_array( '/en/store/', $broken, true ) ], 'Skip only the translation that failed' );
        $GLOBALS['trp_throw'] = null;
        $GLOBALS['fixture_posts']['post'] = array_map( static fn ( int $i ): object => (object) [ 'ID' => 1000 + $i ], range( 1, 2100 ) );
        $GLOBALS['trp_calls'] = 0;
        $capped = Preload::paths();
        expect_same( [ 2000, '/', '/en/' ], [ count( $capped ), $capped[0], $capped[1] ], 'Translations share the 2,000-address cap' );
        expect_same( true, $GLOBALS['trp_calls'] <= 2002, 'Stop translating once the list is full: ' . $GLOBALS['trp_calls'] . ' conversions' );
        // 被排除或在別的網域的翻譯不占名額：放得下的原網址照常列入。
        YSCache::$settings['exclude_paths'] = "/members/*\n/en/*";
        $excluded = Preload::paths();
        expect_same( [ 2000, [] ], [ count( $excluded ), array_values( array_filter( $excluded, static fn ( string $path ): bool => str_starts_with( $path, '/en/' ) ) ) ],
            'Excluded translations leave room for the original addresses' );
        YSCache::$settings['exclude_paths'] = "/members/*";
        $GLOBALS['trp_other_domain'] = true;
        expect_same( 2000, count( Preload::paths() ), 'Translations on another domain leave room for the original addresses' );
        $GLOBALS['trp_other_domain'] = false;
        $GLOBALS['fixture_posts']['post'] = [ (object) [ 'ID' => 30 ], (object) [ 'ID' => 31 ] ];
        $GLOBALS['trp_enabled'] = false;

        // 預載對象：取消的分組不列入；首頁、文章列表頁與商店頁本身也是頁面，取消時也從頁面裡拿掉。分類依文章類型分成商品分類與其他分類。
        YSCache::$settings['preload_skip'] = [ 'posts', 'tags', 'product_categories', 'ys_products', 'unknown' ];
        $GLOBALS['term_queries'] = [];
        expect_same( [ '/', '/shop/', '/store/', '/blog/', '/about/', '/category/news/', '/store/category/gift-box/', '/store/?ys_ec_cat=query-only', '/product/soap/',
            '/portfolio/work/' ], Preload::paths(), 'Leave out the unchecked groups' );
        expect_same( [ 'category' ], array_column( $GLOBALS['term_queries'], 'taxonomy' ), 'Query only the categories that are still checked' );
        YSCache::$settings['preload_skip'] = [ 'home', 'shop', 'blog', 'pages', 'categories', 'product_categories', 'ys_categories', 'products', 'other' ];
        expect_same( [ '/store/ascii-gift/', '/store/?product=%e4%b8%8a%e5%b8%9d-2', '/2026/11/hello/', '/post_tag/soap/', '/product_tag/gift/' ], Preload::paths(),
            'Preload only YS CART products, posts and tags' );
        YSCache::$settings['preload_skip'] = [ 'home', 'shop', 'blog' ];
        $GLOBALS['pll_translations'] = [ 9 => [ 'zh' => 9, 'en' => 90 ], 8 => [ 'zh' => 8, 'en' => 80 ] ];
        $paths = Preload::paths();
        expect_same( [ [ false, false, false, true ], [ 5, 6, 7, 41, 42, 9, 90, 13, 8, 80 ] ], [ [ in_array( '/', $paths, true ), in_array( '/shop/', $paths, true ),
            in_array( '/store/', $paths, true ), in_array( '/about/', $paths, true ) ], $GLOBALS['post_queries']['page']['exclude'] ],
            'Leave out the front, shop and posts pages and their Polylang translations, also from the page list' );
        unset( $GLOBALS['pll_translations'] );
        // WooCommerce 沒有設定商店頁時 wc_get_page_permalink() 退回首頁網址：取消首頁時不能經由「商店頁」加回來。
        YSCache::$settings['preload_skip'] = [ 'home' ];
        $GLOBALS['shop_page'] = -1;
        expect_same( [ false, true ], [ in_array( '/', Preload::paths(), true ), in_array( '/store/', Preload::paths(), true ) ],
            'Keep the front page out when WooCommerce has no shop page' );
        unset( $GLOBALS['shop_page'] );
        // 不取消任何分組的清單（整批預載據此算出取消的對象的網址）。
        expect_same( true, in_array( '/', Preload::paths( [] ), true ), 'List every group when asked to skip nothing' );
        unset( YSCache::$settings['preload_skip'] );

        // 之後才發布的內容依內容類型判斷屬於哪個預載對象；判斷不出來的照常預載。
        // 商店頁與文章列表頁顯示的是彙整，真實的 url_to_postid() 回傳 0：依它們的固定網址判斷。
        $GLOBALS['url_ids'] = [ 'https://store.example.test/new-post/' => 70, 'https://store.example.test/new-page/' => 71,
            'https://store.example.test/product/new/' => 72, 'https://store.example.test/work/new/' => 73 ];
        $GLOBALS['post_types'] = [ 70 => 'post', 71 => 'page', 9 => 'page', 8 => 'page', 72 => 'product', 73 => 'portfolio' ];
        $GLOBALS['permalinks'][9] = home_url( '/shop/' );
        expect_same( [ 'posts', 'pages', 'shop', 'blog', 'products', 'other', 'home', 'ys_products', 'ys_categories', '' ],
            array_map( static fn ( string $item ): string => Preload::itemGroup( $item, 'store.example.test' ),
                [ '/new-post/', '/new-page/', '/shop/', '/blog/', '/product/new/', '/work/new/', '/', '/store/?product=gift', '/store/?ys_ec_cat=boxes', '/category/news/' ] ),
            'Tell the group of content published after the last full preload' );
        // Polylang 翻譯的文章列表頁：url_to_postid() 回傳翻譯的 ID，仍屬於文章列表頁，不是一般頁面。
        $GLOBALS['pll_translations'] = [ 8 => [ 'zh' => 8, 'en' => 80 ] ];
        $GLOBALS['url_ids']['https://store.example.test/en/blog-en/'] = 80;
        $GLOBALS['post_types'][80] = 'page';
        expect_same( 'blog', Preload::itemGroup( '/en/blog-en/', 'store.example.test' ), 'A Polylang translation of the posts page belongs to the posts page' );
        // 沒有 ID 時以翻譯的固定網址比對：還沒發布的翻譯（草稿的連結是「語言首頁?page_id=N」、私人頁面）與帶查詢字串的連結都不能拿來比對，
        // 否則語言首頁或私人頁面會被當成文章列表頁、商店頁；已發布翻譯的一般固定網址照常比對。
        $GLOBALS['pll_translations'] = [ 8 => [ 'zh' => 8, 'en' => 81, 'de' => 82 ], 9 => [ 'zh' => 9, 'fr' => 90, 'it' => 91 ] ];
        $GLOBALS['post_status'] = [ 81 => 'draft', 82 => 'private' ];
        $GLOBALS['permalinks'] += [ 81 => 'https://store.example.test/en/?page_id=81', 82 => 'https://store.example.test/de/blog-de/',
            90 => 'https://store.example.test/fr/?page_id=90', 91 => 'https://store.example.test/it/shop-it/' ];
        expect_same( [ '', '', '', 'shop' ], array_map( static fn ( string $item ): string => Preload::itemGroup( $item, 'store.example.test' ),
            [ '/en/', '/de/blog-de/', '/fr/', '/it/shop-it/' ] ), 'Match the shop and posts pages only by clean permalinks of published translations' );
        unset( $GLOBALS['post_status'], $GLOBALS['permalinks'][81], $GLOBALS['permalinks'][82], $GLOBALS['permalinks'][90], $GLOBALS['permalinks'][91] );
        unset( $GLOBALS['pll_translations'], $GLOBALS['permalinks'][9] );
        // YS CART 商店頁的 slug 不是 shop、商品網址前綴維持 shop：友善網址解析不到商店頁（url_to_postid() 是 0），依規則的形狀判斷。
        expect_same( [ 'ys_products', 'ys_categories' ], array_map( static fn ( string $item ): string => Preload::itemGroup( $item, 'store.example.test' ),
            [ '/shop/abc-soap/', '/shop/category/soap-cat/' ] ), 'Tell YS CART friendly addresses when the shop page has another slug' );
        // TranslatePress「預設語言也使用子目錄」：預設語言的網址也帶前綴，去掉後再判斷。
        $GLOBALS['trp_extra'] = [ 'add-subdirectory-to-default-language' => 'yes', 'url-slugs' => [ 'zh_HK' => 'zh', 'en_US' => 'en' ] ];
        expect_same( [ 'posts', 'home' ], array_map( static fn ( string $item ): string => Preload::itemGroup( $item, 'store.example.test' ),
            [ '/zh/new-post/', '/zh/' ] ), 'Tell the group under the default language subdirectory of TranslatePress' );
        unset( $GLOBALS['trp_extra'] );
        // 分類彙整依分類法的改寫前綴判斷（清單滿了沒列入的標籤、整批預載時還沒有文章的分類）；YS CART 友善網址解析成商店頁，
        // 依商店頁底下的路徑分成商品與分類。
        $GLOBALS['wp_rewrite'] = new class {
            public function get_extra_permastruct( string $name ): string {
                return [ 'category' => '/category/%category%', 'post_tag' => '/tag/%post_tag%', 'product_cat' => '/product-category/%product_cat%',
                    'product_tag' => '/product-tag/%product_tag%' ][ $name ] ?? '';
            }
        };
        $GLOBALS['permalinks'][13] = 'https://store.example.test/store/';
        $GLOBALS['url_ids'] = [ 'https://store.example.test/store/abc/' => 13, 'https://store.example.test/store/category/boxes/' => 13, 'https://store.example.test/store/' => 13 ];
        $GLOBALS['post_types'] = [ 13 => 'page' ];
        expect_same( [ 'categories', 'tags', 'product_categories', 'tags', 'categories', '', 'ys_products', 'ys_categories', 'shop' ],
            array_map( static fn ( string $item ): string => Preload::itemGroup( $item, 'store.example.test' ),
                [ '/category/news/', '/tag/soap/page/2/', '/product-category/gift/', '/product-tag/new/', '/category/a/b/', '/tags/x/', '/store/abc/', '/store/category/boxes/', '/store/' ] ),
            'Tell the group of term archives and YS CART friendly addresses' );
        // YS CART 的商品網址前綴改成 product（沿用 WooCommerce 搬家前的網址）：友善網址不在商店頁底下，依前綴判斷。
        $GLOBALS['ys_route_base'] = 'product';
        $GLOBALS['url_ids'] = [ 'https://store.example.test/product/abc/' => 13, 'https://store.example.test/product/category/boxes/' => 13, 'https://store.example.test/store/' => 13 ];
        expect_same( [ 'ys_products', 'ys_categories', 'shop' ], array_map( static fn ( string $item ): string => Preload::itemGroup( $item, 'store.example.test' ),
            [ '/product/abc/', '/product/category/boxes/', '/store/' ] ), 'Tell YS CART friendly addresses under another product base' );
        unset( $GLOBALS['ys_route_base'] );
        // 中文的分類前綴（WooCommerce 的商品分類前綴改成「商品分類」）：佇列裡的路徑是百分比編碼。
        $GLOBALS['wp_rewrite'] = new class {
            public function get_extra_permastruct( string $name ): string {
                return [ 'product_cat' => '/商品分類/%product_cat%', 'post_tag' => '/標籤/%post_tag%' ][ $name ] ?? '';
            }
        };
        expect_same( [ 'product_categories', 'tags' ], array_map( static fn ( string $item ): string => Preload::itemGroup( $item, 'store.example.test' ),
            [ '/' . strtolower( rawurlencode( '商品分類' ) ) . '/gift/', '/' . strtolower( rawurlencode( '標籤' ) ) . '/soap/' ] ), 'Tell term archives under a Chinese base' );
        // 語言網域觸發的 WP-Cron（home_url() 是語言網域）：url_to_postid() 會拒絕網站本身網域的網址，改傳路徑。
        $GLOBALS['home_host'] = 'de.example.test';
        $GLOBALS['url_ids'] = [ '/new-post/' => 70 ];
        $GLOBALS['post_types'] = [ 70 => 'post' ];
        expect_same( 'posts', Preload::itemGroup( '/new-post/', 'store.example.test' ), 'Tell the group of new content from WP-Cron on a language domain' );
        unset( $GLOBALS['home_host'], $GLOBALS['url_ids'], $GLOBALS['post_types'] );
        // Polylang 其他語言的分類彙整（/en/商品分類/…）：去掉語言前綴後依分類前綴判斷；判斷不出來的照常預載。
        $GLOBALS['pll_languages'] = [ 'zh', 'en' ];
        expect_same( [ 'product_categories', 'tags', '' ], array_map( static fn ( string $item ): string => Preload::itemGroup( $item, 'store.example.test' ),
            [ '/en/' . strtolower( rawurlencode( '商品分類' ) ) . '/gift/', '/en/' . strtolower( rawurlencode( '標籤' ) ) . '/soap/', '/en/unknown/x/' ] ),
            'Tell term archives of other Polylang languages' );
        unset( $GLOBALS['pll_languages'] );
        unset( $GLOBALS['wp_rewrite'], $GLOBALS['url_ids'], $GLOBALS['post_types'], $GLOBALS['permalinks'][13] );
        // 商店頁設定指向已刪除的頁面：同樣不經由「商店頁」把取消的首頁加回來。
        YSCache::$settings['preload_skip'] = [ 'home' ];
        $GLOBALS['post_status'] = [ 9 => 'trash' ];
        expect_same( false, in_array( '/', Preload::paths(), true ), 'Keep the front page out when the shop page was deleted' );
        unset( $GLOBALS['post_status'] );
        // 取消「頁面」而保留首頁、商店頁與文章列表頁：它們的 Polylang 各語言版本照常預載。
        YSCache::$settings['preload_skip'] = [ 'pages' ];
        $GLOBALS['pll_translations'] = [ 8 => [ 'zh' => 8, 'en' => 80 ], 9 => [ 'zh' => 9, 'en' => 90 ] ];
        $GLOBALS['permalinks'][80] = 'https://store.example.test/en/blog-en/';
        $GLOBALS['permalinks'][90] = 'https://store.example.test/en/shop-en/';
        $kept = Preload::paths();
        expect_same( [ true, true ], [ in_array( '/en/blog-en/', $kept, true ), in_array( '/en/shop-en/', $kept, true ) ],
            'Keep the translations of the kept front, shop and posts pages' );
        // 草稿、私人與密碼保護的翻譯不列入。
        $GLOBALS['post_status'] = [ 80 => 'draft' ];
        $GLOBALS['post_password'] = [ 90 => 'secret' ];
        $kept = Preload::paths();
        expect_same( [ false, false ], [ in_array( '/en/blog-en/', $kept, true ), in_array( '/en/shop-en/', $kept, true ) ],
            'Leave out draft and password-protected translations' );
        unset( $GLOBALS['post_status'], $GLOBALS['post_password'] );
        unset( $GLOBALS['pll_translations'], $GLOBALS['permalinks'][80], $GLOBALS['permalinks'][90], YSCache::$settings['preload_skip'] );
        // Polylang 每種語言都有自己的首頁，全部列入。預設語言也帶前綴時 / 只會轉址到語言首頁，不列入。
        $homes = static fn (): array => array_values( array_filter( Preload::paths(), static fn ( string $path ): bool =>
            preg_match( '~\\A/(?:(?:zh|en|fr|it|de)/(?:home-[a-z]+/)?)?\\z~', $path ) === 1 ) );
        $GLOBALS['pll_languages'] = [ 'zh', 'en' ];
        foreach ( [ 'posts' => 0, 'page' => 10 ] as $show => $front ) {
            $GLOBALS['site_options'] = [ 'show_on_front' => $show, 'page_on_front' => $front ];
            foreach ( [ '/' => '/en/', '/zh/' => '/en/home-en/' ] as $default => $other ) {
                $GLOBALS['pll_homes'] = [ 'zh' => 'https://store.example.test' . $default, 'en' => 'https://store.example.test' . $other ];
                expect_same( [ $default, $other ], $homes(), 'Preload the front page of every Polylang language: ' . $show . ', ' . $default );
            }
        }
        // 靜態首頁的翻譯還沒發布或有密碼時，那個語言的首頁不能看或不能共用，不列入；完全沒有翻譯的語言，首頁顯示它的文章。
        // 取消「頁面」時首頁仍照常預載；預載在 /en/ 的前台請求裡執行時（Polylang 把 page_on_front 換成英文首頁），清單也一樣。
        $GLOBALS['pll_languages'] = [ 'zh', 'en', 'fr', 'it', 'de' ];
        $GLOBALS['pll_homes'] = array_map( static fn ( string $path ): string => 'https://store.example.test' . $path,
            [ 'zh' => '/', 'en' => '/en/home-en/', 'fr' => '/fr/', 'it' => '/it/home-it/', 'de' => '/de/' ] );
        $frontPages = [ 'zh' => 10, 'en' => 100, 'fr' => 101, 'it' => 102 ];
        $GLOBALS['pll_translations'] = array_fill_keys( $frontPages, $frontPages );
        foreach ( $frontPages as $slug => $id ) {
            $GLOBALS['permalinks'][ $id ] = $GLOBALS['pll_homes'][ $slug ];
        }
        $GLOBALS['post_status'] = [ 101 => 'draft' ];
        $GLOBALS['post_password'] = [ 102 => 'secret' ];
        // 改回「最新文章」後 page_on_front 可能還留著舊頁面（自訂工具不會清掉）：不再看它的翻譯。
        $GLOBALS['site_options'] = [ 'show_on_front' => 'posts', 'page_on_front' => 10 ];
        expect_same( [ '/', '/en/home-en/', '/fr/', '/it/home-it/', '/de/' ], $homes(), 'Ignore the former front page when the front page shows the latest posts' );
        foreach ( [ 10, 100 ] as $front ) {
            $GLOBALS['site_options'] = [ 'show_on_front' => 'page', 'page_on_front' => $front ];
            foreach ( [ [], [ 'pages' ] ] as $unchecked ) {
                YSCache::$settings['preload_skip'] = $unchecked;
                expect_same( [ '/', '/en/home-en/', '/de/' ], $homes(), 'Preload the published front pages: ' . $front . json_encode( $unchecked ) );
            }
            YSCache::$settings['preload_skip'] = [ 'home' ];
            $GLOBALS['fixture_posts']['page'][] = (object) [ 'ID' => 100 ];
            expect_same( [], $homes(), 'Leave out the front page of every language when it is unchecked' );
            array_pop( $GLOBALS['fixture_posts']['page'] );
        }
        foreach ( $frontPages as $id ) {
            unset( $GLOBALS['permalinks'][ $id ] );
        }
        unset( $GLOBALS['pll_translations'], $GLOBALS['pll_languages'], $GLOBALS['pll_homes'], $GLOBALS['site_options'], $GLOBALS['post_status'], $GLOBALS['post_password'], YSCache::$settings['preload_skip'] );
        expect_same( [ [ 'home', 'pages' ], [] ], [ Preload::skipped( [ 'preload_skip' => [ 'pages', 'home', 'bad' ] ] ), Preload::skipped( [ 'preload_skip' => 'home' ] ) ],
            'Keep only known groups, in a fixed order' );
        expect_same( [ [ 45, 0.5 ], [ 1, 0.0 ], [ 500, 10.0 ], [ 120, 1.3 ] ], [ Preload::speed( [] ), Preload::speed( [ 'preload_pages' => '0', 'preload_delay' => -1 ] ),
            Preload::speed( [ 'preload_pages' => 9999, 'preload_delay' => '60' ] ), Preload::speed( [ 'preload_pages' => '120', 'preload_delay' => 1.25 ] ) ],
            'Default to the WP Rocket speed and keep the settings in range' );

        $GLOBALS['filters']['ys_cache_preload_paths'] = [ '/', '/landing/', '/wp-admin/', 'https://store.example.test/campaign/', '/members/vip/', '/landing/' ];
        expect_same( [ '/', '/landing/', '/campaign/' ], Preload::paths(), 'Revalidate filtered paths' );
        unset( $GLOBALS['filters']['ys_cache_preload_paths'] );

        // 「不預載這些頁面」（preload_exclude）：與排除路徑相同的寫法（* 為萬用字元，/path/* 也包括 /path），只影響預載。
        YSCache::$settings['preload_exclude'] = "/about\n/product_cat/*\n*/gift/";
        $limited = Preload::paths();
        expect_same( [ false, false, false, true, true ], [ in_array( '/about/', $limited, true ), in_array( '/product_cat/soap/', $limited, true ),
            in_array( '/product_tag/gift/', $limited, true ), in_array( '/category/news/', $limited, true ), in_array( '/store/', $limited, true ) ],
            'Leave out the paths not to preload' );
        expect_same( "/members/*\n/about\n/product_cat/*\n*/gift/", Preload::excludeRules( YSCache::$settings ), 'Combine the never-cache paths with the paths not to preload' );
        // regex: 開頭的規則整段比對路徑，結尾斜線可有可無。
        expect_same( [ true, true, true, false, true ], [ Preload::excluded( "/x/\nregex:/(tag|author)/.+", '/author/admin/' ), Preload::excluded( 'regex:/tag/[0-9]+', '/tag/2026/' ),
            Preload::excluded( 'regex:/手.*', '/%e6%89%8b%e5%b7%a5/' ), Preload::excluded( 'regex:/tag', '/tag/2026/' ), Preload::excluded( 'regex:/(', '/tag/' ) ], 'Regular expression rules' );
        unset( YSCache::$settings['preload_exclude'] );
        // WP Rocket 的 /author/(.*) 存成 /author/*/（YSCache::preloadRuleList()）：與 WP Rocket 相同，不含 /author/ 本身。
        expect_same( [ false, false, true, true ], [ Preload::excluded( '/author/*/', '/author/' ), Preload::excluded( '/author/*/', '/author' ),
            Preload::excluded( '/author/*/', '/author/admin/' ), Preload::excluded( '/author/*/', '/author/admin/page/2/' ) ],
            'A rule copied from WP Rocket leaves the directory itself preloaded' );
        // WP Rocket 比對前也替網址補上結尾斜線：/events/(.*)、(.*).html 存成 /events/*/、*.html/，照樣排除 .html 這類沒有結尾斜線的
        // 網址（Permalink Manager 等外掛產生的頁面）。沒有 * 的規則照 YS CACHE 的寫法比對。
        expect_same( [ true, true, true, false, false ], [ Preload::excluded( '/events/*/', '/events/spring-fair.html' ), Preload::excluded( '*.html/', '/docs/guide.html' ),
            Preload::excluded( "/other/\n*.html/", '/docs/%E6%8C%87%E5%8D%97.html' ), Preload::excluded( '*.html/', '/docs/guide.htm' ), Preload::excluded( '/events/', '/events' ) ],
            'Rules copied from WP Rocket also match addresses without a trailing slash' );

        // sitemap 裡其他分組沒有涵蓋的網址（作者頁、外掛的頁面）排在最後。只在 WP-Cron 與 WP-CLI 讀取：robots.txt 的 Sitemap: 行，
        // 索引逐層展開，檔名看得出是其他分組列舉的內容（文章、頁面、商品分類）時不下載；別的主機、帶其他參數的網址不列入。
        YSCacheSitemaps::forget();
        $sitemapIndex = '<?xml version="1.0" encoding="UTF-8"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . '<sitemap><loc>https://store.example.test/post-sitemap.xml</loc></sitemap><sitemap><loc>https://store.example.test/page-sitemap.xml</loc></sitemap>'
            . '<sitemap><loc>https://store.example.test/product_cat-sitemap.xml</loc></sitemap><sitemap><loc>https://store.example.test/author-sitemap.xml</loc></sitemap>'
            . '<sitemap><loc>http://store.example.test/event-sitemap.xml</loc></sitemap><sitemap><loc>https://other.example.test/x-sitemap.xml</loc></sitemap></sitemapindex>';
        $authors = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">'
            . '<url><loc>https://store.example.test/author/alice/</loc><image:image><image:loc>https://store.example.test/wp-content/uploads/a.jpg</image:loc></image:image></url>'
            . '<url><loc> https://store.example.test/author/bob/ </loc></url><url><loc>https://store.example.test/about/</loc></url>'
            . '<url><loc>https://store.example.test/2026/11/hello/</loc></url><url><loc>https://store.example.test/author/alice/#top</loc></url></urlset>';
        $events = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>http://store.example.test/events/fair/</loc></url>'
            . '<url><loc><![CDATA[https://store.example.test/events/?day=1&amp;x=2]]></loc></url><url><loc>https://store.example.test/members/x/</loc></url>'
            . '<url><loc>https://store.example.test/events/caf&#233;/</loc></url></urlset>';
        $GLOBALS['sitemap_files'] = [
            'https://store.example.test/robots.txt' => "User-agent: *\nDisallow: /wp-admin/\n\nSITEMAP: https://store.example.test/sitemap_index.xml\nSitemap:https://other.example.test/sitemap.xml\n",
            'https://store.example.test/sitemap_index.xml' => $sitemapIndex,
            'https://store.example.test/author-sitemap.xml' => $authors,
            'https://store.example.test/event-sitemap.xml' => gzencode( $events ),
        ];
        $GLOBALS['sitemap_requests'] = [];
        expect_same( $sitePaths, Preload::paths(), 'Read sitemaps only from WP-Cron or WP-CLI' );
        expect_same( [], $GLOBALS['sitemap_requests'], 'Send no sitemap request from a web request' );
        $GLOBALS['doing_cron'] = true;
        $withSitemaps = Preload::paths();
        expect_same( [ ...$sitePaths, '/author/alice/', '/author/bob/', '/events/fair/', '/events/caf%c3%a9/' ], $withSitemaps,
            'Add the sitemap addresses that no group covers at the end' );
        expect_same( [ 'https://store.example.test/robots.txt', 'https://store.example.test/sitemap_index.xml', 'https://store.example.test/author-sitemap.xml',
            'https://store.example.test/event-sitemap.xml' ], $GLOBALS['sitemap_requests'], 'Skip the sitemaps of covered content and of other hosts' );
        expect_same( [ 10, 3, 10485760, [], YangSheep\Cache\YSCachePreload::DESKTOP_AGENT ], [ $GLOBALS['sitemap_args']['timeout'], $GLOBALS['sitemap_args']['redirection'],
            $GLOBALS['sitemap_args']['limit_response_size'], $GLOBALS['sitemap_args']['cookies'], $GLOBALS['sitemap_args']['user-agent'] ], 'Fetch sitemaps without cookies and within limits' );
        $sitemapState = YSCacheSitemaps::status();
        expect_same( [ 'store.example.test', [ 'https://store.example.test/sitemap_index.xml' ], [ '/author/alice/', '/author/bob/', '/events/fair/', '/members/x/', '/events/caf%c3%a9/' ], '' ],
            [ $sitemapState['host'], $sitemapState['sitemaps'], $sitemapState['pages'], $sitemapState['error'] ], 'Remember what the sitemaps listed' );
        expect_same( [ true, 43200 ], [ abs( $sitemapState['at'] - time() ) < 5, $GLOBALS['transient_ttl'][ YSCacheSitemaps::TRANSIENT ] ], 'Keep the sitemap result for 12 hours' );
        $GLOBALS['sitemap_requests'] = [];
        expect_same( $withSitemaps, Preload::paths(), 'Reuse the sitemap result within the run' );
        expect_same( [], $GLOBALS['sitemap_requests'], 'Read the sitemaps once per run' );
        // ALTERNATE_WP_CRON 讓整批預載在 /de/ 這類語言前綴的前台請求裡執行（home_url() 是語言首頁）：網站的 sitemap 照常讀到。
        YSCacheSitemaps::forget();
        $GLOBALS['home_prefix'] = '/de';
        $GLOBALS['sitemap_requests'] = [];
        YSCacheSitemaps::pages( $host, 10, array_fill_keys( $sitePaths, true ) );
        $languageState = YSCacheSitemaps::status();
        expect_same( [ $sitemapState['sitemaps'], $sitemapState['pages'], '', [ 'https://store.example.test/robots.txt', 'https://store.example.test/sitemap_index.xml',
            'https://store.example.test/author-sitemap.xml', 'https://store.example.test/event-sitemap.xml' ] ],
            [ $languageState['sitemaps'], $languageState['pages'], $languageState['error'], $GLOBALS['sitemap_requests'] ], 'Read the site sitemaps from a request under a language prefix' );
        unset( $GLOBALS['home_prefix'] );
        // 存下的結果在網頁請求也能用（不重新讀取）；「不預載這些頁面」與排除路徑的網址不占名額。
        $GLOBALS['doing_cron'] = false;
        YSCache::$settings['preload_exclude'] = '/author/*';
        $stored = new ReflectionProperty( YSCacheSitemaps::class, 'memo' );
        $stored->setValue( null, null );
        expect_same( [ ...$sitePaths, '/events/fair/', '/events/caf%c3%a9/' ], Preload::paths(), 'Use the stored sitemap result and leave out excluded addresses' );
        expect_same( [ '/events/fair/' ], YSCacheSitemaps::pages( $host, 1, [], "/members/*\n/author/*" ), 'Excluded sitemap addresses do not take a place' );
        unset( YSCache::$settings['preload_exclude'] );
        // 取消「sitemap 裡的其他頁面」：不列入。
        YSCache::$settings['preload_skip'] = [ 'sitemap' ];
        expect_same( $sitePaths, Preload::paths(), 'Leave out the sitemap addresses when the group is unchecked' );
        unset( YSCache::$settings['preload_skip'] );
        // 清單已有的項目（其他分組列入的網址）不重複；清單滿了就不讀 sitemap。
        expect_same( [ '/events/fair/' ], YSCacheSitemaps::pages( $host, 5, array_flip( [ '/author/alice/', '/author/bob/', '/members/x/', '/events/caf%c3%a9/' ] ) ),
            'Skip addresses already on the list' );
        expect_same( [], YSCacheSitemaps::pages( $host, 0 ), 'Return nothing when the list is full' );

        // 讀不到列出的 sitemap 時記下錯誤，一小時後再試；robots.txt 連不到時不再讀其他檔案。
        $GLOBALS['doing_cron'] = true;
        YSCacheSitemaps::forget();
        $GLOBALS['sitemap_files']['https://store.example.test/robots.txt'] = "Sitemap: https://store.example.test/missing.xml\nSitemap: https://store.example.test/author-sitemap.xml\n";
        $GLOBALS['sitemap_requests'] = [];
        $failed = Preload::paths();
        expect_same( [ '/author/alice/', '/author/bob/' ], array_slice( $failed, count( $sitePaths ) ), 'Keep reading the other sitemaps after one fails' );
        expect_same( [ 'https://store.example.test/missing.xml: HTTP 404', 3600 ], [ YSCacheSitemaps::status()['error'], $GLOBALS['transient_ttl'][ YSCacheSitemaps::TRANSIENT ] ],
            'Report a listed sitemap that cannot be read and retry within an hour' );
        YSCacheSitemaps::forget();
        $GLOBALS['sitemap_files']['https://store.example.test/robots.txt'] = "Sitemap: https://store.example.test/page.xml\n";
        $GLOBALS['sitemap_files']['https://store.example.test/page.xml'] = '<!doctype html><html><body>Not found</body></html>';
        expect_same( $sitePaths, Preload::paths(), 'Preload the groups when a listed sitemap is an HTML page' );
        expect_same( 'https://store.example.test/page.xml: not a sitemap', YSCacheSitemaps::status()['error'], 'Report a listed address that is not a sitemap' );
        unset( $GLOBALS['sitemap_files']['https://store.example.test/page.xml'] );
        YSCacheSitemaps::forget();
        $GLOBALS['sitemap_files']['https://store.example.test/robots.txt'] = new WP_Error( 'cURL error 7: Failed to connect' );
        $GLOBALS['sitemap_requests'] = [];
        expect_same( $sitePaths, Preload::paths(), 'Preload the groups when the site cannot be reached' );
        expect_same( [ [ 'https://store.example.test/robots.txt' ], 'robots.txt: cURL error 7: Failed to connect', [] ],
            [ $GLOBALS['sitemap_requests'], YSCacheSitemaps::status()['error'], YSCacheSitemaps::status()['sitemaps'] ], 'Stop when robots.txt cannot be reached' );
        // robots.txt 沒有 Sitemap: 行、WordPress 內建 sitemap 關閉：依序試常見的位置，用第一個讀得到的，試探不到的位置不算錯誤。
        YSCacheSitemaps::forget();
        $GLOBALS['sitemap_files']['https://store.example.test/robots.txt'] = "User-agent: *\nDisallow:\n";
        unset( $GLOBALS['sitemap_files']['https://store.example.test/sitemap_index.xml'] );
        $GLOBALS['sitemap_files']['https://store.example.test/sitemap.xml'] = $authors;
        $GLOBALS['sitemap_files']['https://store.example.test/sitemaps.xml'] = $events;
        $GLOBALS['sitemap_requests'] = [];
        expect_same( [ '/author/alice/', '/author/bob/' ], array_slice( Preload::paths(), count( $sitePaths ) ), 'Find the sitemap at a common location' );
        expect_same( [ [ 'https://store.example.test/robots.txt', 'https://store.example.test/sitemap_index.xml', 'https://store.example.test/sitemap.xml' ], '',
            [ 'https://store.example.test/sitemap.xml' ] ], [ $GLOBALS['sitemap_requests'], YSCacheSitemaps::status()['error'], YSCacheSitemaps::status()['sitemaps'] ],
            'Stop probing at the first sitemap found' );
        YSCacheSitemaps::forget();
        unset( $GLOBALS['sitemap_files']['https://store.example.test/sitemap.xml'], $GLOBALS['sitemap_files']['https://store.example.test/sitemaps.xml'] );
        $GLOBALS['sitemap_requests'] = [];
        expect_same( $sitePaths, Preload::paths(), 'Preload the groups when the site has no sitemap' );
        expect_same( [ 5, '', [] ], [ count( $GLOBALS['sitemap_requests'] ), YSCacheSitemaps::status()['error'], YSCacheSitemaps::status()['sitemaps'] ],
            'Try each common location once without reporting an error' );
        // ys_cache_preload_sitemaps 篩選器改寫要讀的 sitemap（仍只讀網站本身主機的網址）。
        YSCacheSitemaps::forget();
        $GLOBALS['filters']['ys_cache_preload_sitemaps'] = [ 'https://other.example.test/author-sitemap.xml', 'https://store.example.test/author-sitemap.xml' ];
        $GLOBALS['sitemap_requests'] = [];
        expect_same( [ '/author/alice/', '/author/bob/' ], array_slice( Preload::paths(), count( $sitePaths ) ), 'Read the sitemaps from the filter' );
        expect_same( [ 'https://store.example.test/robots.txt', 'https://store.example.test/author-sitemap.xml' ], $GLOBALS['sitemap_requests'], 'Read only same-site sitemaps from the filter' );
        unset( $GLOBALS['filters']['ys_cache_preload_sitemaps'] );
        // 下載上限：索引指向的子 sitemap 再多，每次最多下載 50 個檔案（含 robots.txt）。
        YSCacheSitemaps::forget();
        $GLOBALS['sitemap_files']['https://store.example.test/robots.txt'] = "Sitemap: https://store.example.test/sitemap_index.xml\n";
        $GLOBALS['sitemap_files']['https://store.example.test/sitemap_index.xml'] = '<sitemapindex>' . implode( '', array_map(
            static fn ( int $i ): string => '<sitemap><loc>https://store.example.test/extra-sitemap' . $i . '.xml</loc></sitemap>', range( 1, 80 ) ) ) . '</sitemapindex>';
        $GLOBALS['sitemap_requests'] = [];
        Preload::paths();
        expect_same( 50, count( $GLOBALS['sitemap_requests'] ), 'Download at most 50 files' );
        // sitemap 列出的非網頁檔案（Local SEO 外掛的 /locations.kml、根目錄的 PDF）寫入端不會存，不列入；.html 的網頁照常列入。
        YSCacheSitemaps::forget();
        $GLOBALS['sitemap_files']['https://store.example.test/robots.txt'] = "Sitemap: https://store.example.test/local-sitemap.xml\n";
        $GLOBALS['sitemap_files']['https://store.example.test/local-sitemap.xml'] = '<urlset><url><loc>https://store.example.test/locations.kml</loc></url>'
            . '<url><loc>https://store.example.test/menu.PDF</loc></url><url><loc>https://store.example.test/catalog.docx</loc></url>'
            . '<url><loc>https://store.example.test/media/intro.m4v</loc></url><url><loc>https://store.example.test/events/x.html</loc></url></urlset>';
        expect_same( [ '/events/x.html' ], array_slice( Preload::paths(), count( $sitePaths ) ), 'Leave out sitemap addresses that are not web pages' );
        expect_same( [ [ '/events/x.html' ], '' ], [ YSCacheSitemaps::status()['pages'], YSCacheSitemaps::status()['error'] ], 'Store only the web pages' );
        // 網站地圖的頁面排在 2,000 個網址的最後：只有清單滿了、而且有網站地圖頁面沒排進去時才記下排進去幾頁（設定頁據此說明）。
        $share = new ReflectionMethod( Preload::class, 'sitemapShare' );
        $fullPaths = array_map( static fn ( int $i ): string => '/post-' . $i . '/', range( 1, 2000 ) );
        expect_same( [ [ 'included' => 0, 'available' => 1 ], null, null, null ], [
            $share->invoke( null, $fullPaths, YSCache::$settings ),
            $share->invoke( null, array_merge( array_slice( $fullPaths, 1 ), [ '/events/x.html' ] ), YSCache::$settings ),
            $share->invoke( null, array_slice( $fullPaths, 1 ), YSCache::$settings ),
            $share->invoke( null, $fullPaths, [ 'preload_skip' => [ 'sitemap' ] ] + YSCache::$settings ),
        ], 'Record the sitemap pages that fit only when the full list left some out' );
        unset( $fullPaths );
        // RSS、Atom 與純文字的 sitemap（AIOSEO 會在 robots.txt 列出 sitemap.rss）：讀到、不算錯誤，結果照常保留 12 小時；
        // RSS、Atom 不列網址，純文字檔每行一個網址。HTML 頁面仍是錯誤（上面的 page.xml）。
        YSCacheSitemaps::forget();
        $GLOBALS['sitemap_files']['https://store.example.test/robots.txt'] = "Sitemap: https://store.example.test/sitemap.rss\nSitemap: https://store.example.test/atom.xml\n"
            . "Sitemap: https://store.example.test/sitemap.txt\n";
        $GLOBALS['sitemap_files']['https://store.example.test/sitemap.rss'] = "\xEF\xBB\xBF<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<?xml-stylesheet type=\"text/xsl\" href=\"/sitemap.xsl\"?>\n"
            . "<!-- generated -->\n<rss version=\"2.0\" xmlns:atom=\"http://www.w3.org/2005/Atom\"><channel><item><link>https://store.example.test/events/rss/</link></item></channel></rss>";
        $GLOBALS['sitemap_files']['https://store.example.test/atom.xml'] = "<?xml version=\"1.0\"?><feed xmlns=\"http://www.w3.org/2005/Atom\"><entry><link href=\"https://store.example.test/events/atom/\"/></entry></feed>";
        $GLOBALS['sitemap_files']['https://store.example.test/sitemap.txt'] = "\xEF\xBB\xBF\r\nhttps://store.example.test/events/text/\r\nhttp://store.example.test/events/plain/ \nnot an address\n"
            . "https://store.example.test/locations.kml\nhttps://store.example.test/events/香皂包裝/\nhttps://store.example.test/events/持久保濕/\n";
        $GLOBALS['transient_ttl'] = [];
        // 「包」（E5 8C 85）、「久」（E4 B9 85）含 0x85：只以 CR、LF 分行，網址不會從中間切開。
        expect_same( [ '/events/text/', '/events/plain/', '/events/%e9%a6%99%e7%9a%82%e5%8c%85%e8%a3%9d/', '/events/%e6%8c%81%e4%b9%85%e4%bf%9d%e6%bf%95/' ],
            array_slice( Preload::paths(), count( $sitePaths ) ), 'Read a plain-text sitemap and list nothing from feeds' );
        expect_same( [ [ 'https://store.example.test/sitemap.rss', 'https://store.example.test/atom.xml', 'https://store.example.test/sitemap.txt' ], '', 43200 ],
            [ YSCacheSitemaps::status()['sitemaps'], YSCacheSitemaps::status()['error'], $GLOBALS['transient_ttl'][ YSCacheSitemaps::TRANSIENT ] ?? null ],
            'Feeds and text files are sitemaps, not errors' );
        expect_same( [ null, null, null ], [ YSCacheSitemaps::parse( "<!DOCTYPE html>\n<html><body><a href=\"/feed/\">rss</a></body></html>" ),
            YSCacheSitemaps::parse( "Not Found\nhttps://store.example.test/" ), YSCacheSitemaps::parse( '<?xml version="1.0"?><feedback>' ) ], 'Pages that only mention feeds are not sitemaps' );
        expect_same( [ 'index' => false, 'locs' => [] ], YSCacheSitemaps::parse( "<?xml version=\"1.0\"?>\n<!DOCTYPE rss PUBLIC \"-//Netscape Communications//DTD RSS 0.91//EN\" \"x.dtd\">\n<rss version=\"0.91\"></rss>" ),
            'Read an RSS file with a DOCTYPE' );
        // 設定頁的頁數以目前的排除路徑與「不預載這些頁面」計數，與實際排入的頁面相同；舊版存下的非網頁檔案也不算。
        $sitemapPagesStored = [ '/author/alice/', '/author/bob/', '/events/fair/', '/members/x/', '/events/caf%c3%a9/', '/locations.kml' ];
        expect_same( [ 5, 2, 3 ], [ YSCacheSitemaps::listedCount( $sitemapPagesStored, [] ),
            YSCacheSitemaps::listedCount( $sitemapPagesStored, [ 'exclude_paths' => '/members/*', 'preload_exclude' => '/author/*' ] ),
            YSCacheSitemaps::listedCount( $sitemapPagesStored, [ 'exclude_paths' => '', 'preload_exclude' => "/author/alice/\n/events/caf%c3%a9/" ] ) ],
            'Count the sitemap pages with the current rules' );
        $settingsTemplate = (string) file_get_contents( dirname( __DIR__ ) . '/templates/admin/settings.php' );
        expect_same( 1, substr_count( $settingsTemplate, "YSCacheSitemaps::listedCount( \$sitemapStatus['pages'], \$settings )" ),
            'The settings page counts the sitemap pages with the current rules' );
        // 上次整批預載沒有排進任何 sitemap 頁面時的說明依頁數用單數或複數（只有一頁時不說 these pages）。
        expect_same( 1, substr_count( $settingsTemplate, "_n( 'Preload lists at most 2,000 addresses, translations included, and the groups above filled them in the last full preload, so this page was not preloaded.', "
            . "'Preload lists at most 2,000 addresses, translations included, and the groups above filled them in the last full preload, so these pages were not preloaded.', \$sitemapPages, 'ys-cache' )" ),
            'The note that no sitemap page was preloaded uses the page count for its plural form' );
        YSCacheSitemaps::forget();
        unset( $GLOBALS['sitemap_files'], $GLOBALS['sitemap_requests'], $GLOBALS['sitemap_args'] );
        $GLOBALS['doing_cron'] = false;

        // 解析：索引與網址清單、CDATA 與字元參照；圖片等擴充標籤不是頁面。robots.txt 的 Sitemap: 行不分大小寫。
        expect_same( [ 'index' => false, 'locs' => [ 'https://a.test/x/', 'https://a.test/?a=1&b=2', 'https://a.test/é/' ] ],
            YSCacheSitemaps::parse( '<urlset><url><loc>https://a.test/x/</loc><image:loc>https://a.test/i.jpg</image:loc></url><url><loc><![CDATA[https://a.test/?a=1&b=2]]></loc></url>'
                . '<url><LOC>https://a.test/&#xe9;/</LOC></url></urlset>' ), 'Parse a URL set' );
        expect_same( [ 'index' => true, 'locs' => [ 'https://a.test/s1.xml' ] ], YSCacheSitemaps::parse( "<?xml version='1.0'?>\n<sitemapindex xmlns='x'>\n<sitemap>\n<loc>\n https://a.test/s1.xml\n</loc>\n</sitemap></sitemapindex>" ),
            'Parse a sitemap index' );
        expect_same( [ null, null ], [ YSCacheSitemaps::parse( '<html><body>Not found</body></html>' ), YSCacheSitemaps::parse( '<urlsetting>' ) ], 'Reject pages that are not sitemaps' );
        expect_same( [ 'https://a.test/s.xml', 'https://a.test/t.xml' ], YSCacheSitemaps::robots( "sitemap: https://a.test/s.xml\n  Sitemap : https://a.test/t.xml\r\n# Sitemap: https://a.test/c.xml\nsitemap: https://a.test/s.xml" ),
            'Read the Sitemap lines of robots.txt' );
        [ $kindTypes, $kindTaxonomies ] = Preload::listedKinds();
        expect_same( [ true, true, true, true, false, false, true, false ], array_map( static fn ( string $url ): bool => YSCacheSitemaps::covered( $url, $kindTypes, $kindTaxonomies ), [
            'https://a.test/wp-sitemap-posts-post-1.xml', 'https://a.test/wp-sitemap-taxonomies-product_cat-2.xml', 'https://a.test/portfolio-sitemap3.xml', 'https://a.test/post_tag-sitemap.xml',
            'https://a.test/wp-sitemap-users-1.xml', 'https://a.test/author-sitemap.xml', 'https://a.test/attachment-sitemap.xml', 'https://a.test/sitemap-1.xml' ] ), 'Tell which child sitemaps other groups cover' );
        expect_same( [ true, true ], array_map( static fn ( string $url ): bool => YSCacheSitemaps::covered( $url, $kindTypes, $kindTaxonomies ),
            [ 'https://a.test/bricks_template-sitemap.xml', 'https://a.test/wp-sitemap-posts-ct_content_block-1.xml' ] ), 'Sitemaps do not bring layout templates back' );
        // slide 是 Avada 的投影片，沒有自己的網址；別的佈景用這個名稱做有網址的內容時照常預載。
        $GLOBALS['more_types'] = [ 'slide' => 'slide' ];
        expect_same( true, in_array( 'slide', Closure::bind( static fn (): array => Preload::contentTypes(), null, Preload::class )(), true ), 'Slides with an address of their own are preloaded' );
        unset( $GLOBALS['more_types'] );
        expect_same( [ 'https://a.test/blog/x.xml', 'https://a.test/blog/?p=1' ], YSCacheSitemaps::local( [ 'http://A.test/blog/x.xml#frag', 'https://a.test/other.xml', 'https://b.test/blog/y.xml',
            'ftp://a.test/blog/z.xml', 'https://user:pass@a.test/blog/w.xml', 'https://a.test/blog/?p=1', 'https://a.test:8443/blog/v.xml', 42 ], 'a.test', '/blog/' ), 'Keep same-site addresses under the site address' );

        // 佇列檔：位於早期儲存區（網站目錄外），0600，去除重複並依序排列。
        expect_same( [ 'pending' => 0, 'last_run' => null, 'last_rendered' => 0, 'last_error' => '', 'last_failure' => null, 'full' => false, 'last_full' => null, 'total' => 0,
            'skipped' => 0, 'notes' => [], 'coverage' => null, 'query' => null, 'sitemap' => null, 'pace' => null, 'seen' => 0, 'unstored' => 0 ], Preload::status(), 'Start with an empty queue' );
        expect_same( true, Preload::writeQueue( $directory, [ '/a/', '/b/', '/a/', '/wp-admin/', 'https://store.example.test/c/' ], false ), 'Write the queue' );
        $state = Preload::readState( $directory );
        expect_same( [ '/a/' => 1, '/b/' => 1 ], $state['pending'], 'Store valid unique paths in order' );
        expect_same( false, file_exists( ABSPATH . 'preload.json' ) || file_exists( WP_CONTENT_DIR . '/preload.json' ), 'Never write the queue into the web root' );
        if ( DIRECTORY_SEPARATOR === '/' ) {
            expect_same( 0600, fileperms( $directory . '/preload.json' ) & 0777, 'Restrict the queue file' );
            expect_same( 0600, fileperms( $directory . '/preload.lock' ) & 0777, 'Restrict the lock file' );
        }
        $moved = Preload::withResult( $state, '/a/', 1, [ 1, 0 ], false, false, true, $now );
        expect_same( [ '/b/', '/a/' ], array_keys( $moved['pending'] ), 'Move a failed path behind the others' );
        expect_same( [ '/a/' => [ 1, 0 ] ], $moved['attempts'], 'Remember the attempts' );
        $requeued = Preload::withQueued( $moved, [ '/a/' ], false );
        expect_same( [ '/a/' => 2, '/b/' => 1 ], $requeued['pending'], 'A purge moves the path to the front with a new sequence' );
        expect_same( [], $requeued['attempts'], 'A purge resets the attempts' );
        expect_same( $moved, Preload::withResult( $moved, '/a/', 99, [ 2, 2 ], true, true, true, $now ), 'Ignore a result for a superseded sequence' );

        expect_same( true, Preload::writeQueue( $directory, array_map( static fn ( int $i ): string => '/p' . $i . '/', range( 1, 4100 ) ), false ), 'Queue a large batch' );
        $state = Preload::readState( $directory );
        expect_same( 4000, count( $state['pending'] ), 'Cap the queue at 4,000 paths' );
        expect_same( [ '/p1/', '/p4000/' ], [ array_key_first( $state['pending'] ), array_key_last( $state['pending'] ) ], 'Keep the newest explicit paths first' );
        expect_same( false, isset( $state['pending']['/a/'] ), 'Drop the oldest entries beyond the cap' );

        Preload::enqueuePaths( [ '/fresh-news/', '/wp-login.php', 5, '/fresh-news/' ] );
        Preload::enqueueAll();
        expect_same( [ 4001, true ], [ Preload::status()['pending'], Preload::status()['full'] ], 'Report queued work before shutdown' );
        Preload::persist();
        $state = Preload::readState( $directory );
        expect_same( [ '/fresh-news/', 4000, true ], [ array_key_first( $state['pending'] ), count( $state['pending'] ), $state['full'] ], 'Persist the request queue once at shutdown' );
        YSCache::$settings['preload'] = false;
        Preload::enqueuePaths( [ '/ignored/' ] );
        Preload::persist();
        expect_same( false, isset( Preload::readState( $directory )['pending']['/ignored/'] ), 'Do not queue while preloading is off' );
        YSCache::$settings['preload'] = true;
        Preload::enqueuePaths( [ '/cancelled/' ] );
        Preload::cancel();
        Preload::persist();
        expect_same( false, isset( Preload::readState( $directory )['pending']['/cancelled/'] ), 'Cancel drops unsaved work' );
        // 語言網域存成 http:// 的請求（前台工具列「清除此頁」、語言網域觸發的 WP-Cron）：possible() 不成立，網站本身的提前快取卻照常運作
        // （activeOnSite()），清掉的網站本身頁面照樣排入。網站位址本身只有 HTTP 時兩者都不成立，不碰儲存區。
        $GLOBALS['home_scheme'] = 'http';
        $GLOBALS['home_host'] = 'de.example.test';
        Preload::enqueuePaths( [ '/language-purge/' ] );
        Preload::persist();
        unset( $GLOBALS['home_host'] );
        Preload::enqueuePaths( [ '/http-only/' ] );
        Preload::persist();
        unset( $GLOBALS['home_scheme'] );
        $pending = Preload::readState( $directory )['pending'];
        expect_same( [ true, false ], [ isset( $pending['/language-purge/'] ), isset( $pending['/http-only/'] ) ],
            'Queue purges from an http language domain while the site serves early, but not on an http-only site' );
        // 逐頁清除後先寫入（checkpoint()，見 YSCache::invalidateStockOnChange()）：YSCacheInvalidation 接著查上一篇／下一篇時遇到攔不到的
        // 致命錯誤、shutdown 的 persist() 不會執行時，已清除的頁面仍已排入。之後清除的前後篇排在它們後面（withQueued() 把寫入的路徑放在
        // 最前面，所以連同先寫入的依排入順序重送）；沒有新排入時不再寫一次，預載在這之間處理完的頁面不會被排回去。
        file_put_contents( $directory . '/preload.json', '{"pending":{"/older/":1},"seq":1}' );
        Preload::purgedPage( '/own/' );
        Preload::checkpoint();
        expect_same( [ '/own/', '/older/' ], array_keys( Preload::readState( $directory )['pending'] ), 'Write the purged pages before looking up their neighbours' );
        Preload::purgedPage( '/neighbour/' );
        Preload::checkpoint();
        expect_same( [ '/own/', '/neighbour/', '/older/' ], array_keys( Preload::readState( $directory )['pending'] ), 'Queue the neighbours behind the pages purged first' );
        file_put_contents( $directory . '/preload.json', '{"pending":{"/neighbour/":3},"seq":3}' );
        Preload::checkpoint();
        Preload::persist();
        expect_same( [ '/neighbour/' ], array_keys( Preload::readState( $directory )['pending'] ), 'Write nothing again when nothing new was queued' );
        Preload::purgedPage( '/own-2/' );
        Preload::checkpoint();
        Preload::purgedPage( '/late/' );
        Preload::persist();
        expect_same( [ '/own-2/', '/late/', '/neighbour/' ], array_keys( Preload::readState( $directory )['pending'] ), 'Shutdown queues a later purge behind the earlier ones' );
        // 沒有寫入的 checkpoint()（預載關閉）或取消後再排入的路徑：shutdown 照常寫入。
        YSCache::$settings['preload'] = false;
        Preload::purgedPage( '/while-off/' );
        Preload::checkpoint();
        YSCache::$settings['preload'] = true;
        Preload::persist();
        Preload::purgedPage( '/before-cancel/' );
        Preload::checkpoint();
        Preload::cancel();
        Preload::purgedPage( '/after-cancel/' );
        Preload::persist();
        $pending = Preload::readState( $directory )['pending'];
        expect_same( [ true, true ], [ isset( $pending['/while-off/'] ), isset( $pending['/after-cancel/'] ) ],
            'A checkpoint that wrote nothing or was cancelled does not skip the shutdown write' );
        // 儲存區寫不進去的 checkpoint() 也不算寫入，shutdown 照常寫入：儲存區目錄不見了，或鎖檔打不開（這裡是同名的資料夾）。
        mkdir( $root . '/lock-taken/preload.lock', 0700, true );
        foreach ( [ 'missing' => $root . '/missing-storage', 'lock' => $root . '/lock-taken' ] as $case => $refused ) {
            YSCacheEarly::$directory = $refused;
            Preload::purgedPage( '/refused-' . $case . '/' );
            Preload::checkpoint();
            YSCacheEarly::$directory = $directory;
            Preload::persist();
            expect_same( true, isset( Preload::readState( $directory )['pending'][ '/refused-' . $case . '/' ] ),
                'A checkpoint the storage refused does not skip the shutdown write: ' . $case );
        }
        // 整批預載：checkpoint() 之前要求的跟著先寫入，之後沒有再排入時不再寫一次；checkpoint() 之後才要求的（沒有新路徑）由 shutdown 寫入。
        file_put_contents( $directory . '/preload.json', '{"pending":{},"seq":1}' );
        Preload::enqueueAll();
        Preload::checkpoint();
        expect_same( true, Preload::readState( $directory )['full'], 'Write a whole-site request at the checkpoint' );
        Preload::persist();
        file_put_contents( $directory . '/preload.json', '{"pending":{},"seq":1}' );
        Preload::enqueueAll();
        Preload::purgedPage( '/with-full/' );
        Preload::checkpoint();
        // 預載在這之間展開了整批清單。
        file_put_contents( $directory . '/preload.json', '{"pending":{},"seq":5}' );
        Preload::persist();
        expect_same( false, Preload::readState( $directory )['full'], 'Do not write a whole-site request twice' );
        Preload::purgedPage( '/before-full/' );
        Preload::checkpoint();
        Preload::enqueueAll();
        Preload::persist();
        expect_same( true, Preload::readState( $directory )['full'], 'Shutdown writes a whole-site request made after the checkpoint' );
        // preload.lock 裡遇到攔不到的致命錯誤（例如 WP-Cron 的預載讀寫大佇列時記憶體用盡）：finally 不會執行。PHP 8.5.4 的鎖要到請求
        // 結束才釋放，同一個請求之後的 shutdown 函式（清除後的 checkpoint() 與 persist()）以新的檔案代號加鎖會永遠等下去，還擋住其他要
        // 寫佇列的請求；8.5.13 在 shutdown 函式之前就釋放。兩種情況都要放棄寫入：不會卡住，佇列檔一個位元組都不變。
        // 在另一個 PHP 程序執行（約 3 MB 的佇列，記憶體上限只多 4 MB），最多等 20 秒。
        $locked = $root . '/locked-fatal';
        mkdir( $locked, 0700 );
        $big = [];
        for ( $i = 0; $i < 25000; $i++ ) {
            $big[ '/locked/' . str_pad( (string) $i, 110, 'x' ) . '/' ] = 1;
        }
        $before = json_encode( [ 'pending' => $big, 'seq' => 1 ], JSON_UNESCAPED_SLASHES );
        file_put_contents( $locked . '/preload.json', $before );
        unset( $big );
        $log = $root . '/locked-fatal.log';
        $child = proc_open( [ PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', __FILE__, '--locked-fatal', $locked ],
            [ 1 => [ 'file', $log, 'w' ], 2 => [ 'redirect', 1 ] ], $pipes );
        $deadline = microtime( true ) + 20;
        while ( proc_get_status( $child )['running'] && microtime( true ) < $deadline ) {
            usleep( 50000 );
        }
        $hung = proc_get_status( $child )['running'];
        if ( $hung ) {
            proc_terminate( $child, 9 );
        }
        proc_close( $child );
        $output = (string) file_get_contents( $log );
        expect_same( [ false, true, true, false ], [ $hung, str_contains( $output, 'guard set' ), str_contains( $output, 'checkpoint returned' ), str_contains( $output, 'no fatal error' ) ],
            'After a fatal error inside the queue lock, later writes in the same request give up instead of waiting for the lock (' . trim( $output ) . ')' );
        expect_same( true, file_get_contents( $locked . '/preload.json' ) === $before, 'A request that died inside the queue lock leaves the queue file untouched' );
        unset( $before );

        file_put_contents( $directory . '/preload.json', '{"pending":{"/ok/":3,"/../x/":4,"/neg/":-1},"attempts":{"/ok/":[7,"x"]},"seq":3,"full":"yes","last_error":"bad\u0001byte"}' );
        $state = Preload::readState( $directory );
        expect_same( [ [ '/ok/' => 3 ], [ '/ok/' => [ 2, 0 ] ], false, 'bad byte' ], [ $state['pending'], $state['attempts'], $state['full'], $state['last_error'] ], 'Sanitize a damaged queue file' );
        // 上次預載錯誤的欄位（設定頁以它組出翻譯後的說明）：只接受預載寫下的格式，損壞或沒有 last_error 時當成沒有。
        $failure = [ 'reason' => 'request', 'path' => '/%e7%a6%ae/', 'device' => 'm', 'status' => 200, 'error' => '' ];
        $paused = [ 'reason' => 'pixelyoursite' ];
        $failureOf = static fn ( $value, string $error = 'x' ): ?array => Preload::normalize( [ 'last_error' => $error, 'last_failure' => $value ], time() )['last_failure'];
        expect_same( [ $failure, $paused, null, null ], [ $failureOf( $failure ), $failureOf( $paused ), $failureOf( $failure, '' ), $failureOf( null ) ],
            'Keep a clean failure record only next to an error message' );
        expect_same( [ null, null, null, null, null, null ], [ $failureOf( 'bad' ), $failureOf( [ 'reason' => 'pixelyoursite', 'x' => 1 ] ), $failureOf( array_diff_key( $failure, [ 'error' => true ] ) ),
            $failureOf( [ 'path' => 'https://x.test/' ] + $failure ), $failureOf( [ 'device' => 'tablet' ] + $failure ), $failureOf( [ 'status' => '200' ] + $failure ) ],
            'Drop a damaged failure record' );
        expect_same( [ 'status' => 999, 'error' => '' ], array_intersect_key( $failureOf( [ 'error' => 'only for connection failures', 'status' => 1200 ] + $failure ), [ 'error' => 1, 'status' => 1 ] ),
            'Keep the error text only for connection failures and clamp the status' );
        expect_same( 512, strlen( $failureOf( [ 'path' => '/' . str_repeat( 'a', 900 ) ] + $failure )['path'] ), 'Cap the stored path' );
        file_put_contents( $directory . '/preload.json', '{"pending":{},"last_error":"old message"}' );
        expect_same( [ 'old message', null ], [ Preload::status()['last_error'], Preload::status()['last_failure'] ], 'A queue file from an older version has no failure record' );
        file_put_contents( $directory . '/preload.json', '{not json' );
        expect_same( 0, Preload::status()['pending'], 'Treat an unreadable queue as empty' );
        YSCacheEarly::$directory = '';
        expect_same( 0, Preload::status()['pending'], 'Report an empty queue without storage' );
        YSCacheEarly::$directory = $directory;

        // 整批預載與排程時機。
        $epoch = str_repeat( 'a', 32 );
        $state = Preload::normalize( [ 'pending' => [ '/x/' => 3 ], 'seq' => 3, 'full' => true,
            'cooldown' => [ '/cool/' => $now + 100, '/expired/' => $now - 1 ] ], $now );
        expect_same( [ '/cool/' => $now + 100 ], $state['cooldown'], 'Forget expired cooldowns' );
        // 失敗次數與冷卻只屬於寫下它們的外掛版本：升級後清掉，新版本修正過的頁面馬上重新預載；佇列保留。
        $previous = [ 'pending' => [ '/x/' => 3 ], 'attempts' => [ '/x/' => [ 1, 1 ] ], 'cooldown' => [ '/cool/' => $now + 100 ], 'version' => '0.2.0-beta.1' ];
        $upgraded = Preload::normalize( $previous, $now, '0.2.0-beta.2' );
        expect_same( [ [ '/x/' => 3 ], [], [] ], [ $upgraded['pending'], $upgraded['attempts'], $upgraded['cooldown'] ], 'Forget failure verdicts written by another plugin version' );
        expect_same( '0.2.0-beta.2', $upgraded['version'], 'Stamp the state with the running version' );
        $unchanged = Preload::normalize( $previous, $now, '0.2.0-beta.1' );
        expect_same( [ [ '/x/' => [ 1, 1 ] ], [ '/cool/' => $now + 100 ] ], [ $unchanged['attempts'], $unchanged['cooldown'] ], 'Keep verdicts written by the running version' );
        expect_same( [], Preload::normalize( array_diff_key( $previous, [ 'version' => true ] ), $now, '0.2.0-beta.2' )['cooldown'], 'A queue file from before versioning counts as another version' );
        $noted = [ 'cooldown' => [ '/a/' => $now + 100 ], 'version' => 'v', 'notes' => [
            '/a/' => [ 'status' => 301, 'location' => "https://x.example/\n", 'time' => $now ],
            '/b/' => [ 'status' => 404, 'location' => '', 'time' => $now ],
            '/c/' => [ 'status' => '301', 'location' => '', 'time' => $now ],
        ], 'coverage' => [ 'at' => $now, 'paths' => 3, 'desktop' => 2, 'phone' => -1, 'skipped' => 0 ] ];
        expect_same( [ '/a/' => [ 'time' => $now, 'status' => 301, 'location' => 'https://x.example/' ] ], Preload::normalize( $noted, $now, 'v' )['notes'], 'Keep clean skip reasons only for cooled-down paths' );
        expect_same( [], Preload::normalize( $noted, $now, 'w' )['notes'], 'Forget skip reasons written by another plugin version' );
        expect_same( null, Preload::normalize( $noted, $now, 'v' )['coverage'], 'Drop a damaged coverage record' );
        expect_same( [ [ 'included' => 3, 'available' => 9 ], null ], [ Preload::normalize( [ 'sitemap' => [ 'included' => 3, 'available' => 9, 'extra' => 1 ] ], $now, 'v' )['sitemap'],
            Preload::normalize( [ 'sitemap' => [ 'included' => '3', 'available' => 9 ] ], $now, 'v' )['sitemap'] ], 'Keep a clean sitemap record and drop a damaged one' );
        $full = Preload::withFull( $state, [ '/', '/x/', '/cool/', '/y/', '/wp-admin/' ], $now, $epoch );
        expect_same( [ '/x/' => 3, '/' => 4, '/y/' => 4 ], $full['pending'], 'Append unqueued paths outside their cooldown' );
        expect_same( [ false, $now, 5, $epoch ], [ $full['full'], $full['last_full'], $full['total'], $full['epoch'] ], 'Record the full refresh' );
        // 清除全站後（儲存區換代）冷卻中的路徑也重新檢查，排在最後；每小時補件與讀不到世代時照常冷卻。
        $cooled = [ 'pending' => [ '/x/' => 3 ], 'notes' => [ '/cool/' => [ 'time' => $now, 'status' => 307, 'location' => 'https://store.example.test/cool/?v=1' ] ] ] + $full;
        $wanted = [ '/cool/', '/', '/x/', '/y/' ];
        $recheck = Preload::withFull( $cooled, $wanted, $now, str_repeat( 'b', 32 ) );
        expect_same( [ '/' => 5, '/x/' => 5, '/y/' => 5, '/cool/' => 5 ], $recheck['pending'], 'After a site-wide purge, start again from the top and check the cooled-down paths last' );
        expect_same( [ $cooled['cooldown'], $cooled['notes'] ], [ $recheck['cooldown'], $recheck['notes'] ], 'A path waiting for its re-check stays on the skipped list' );
        // 上一輪還沒查完又清除全站：首頁等正常頁仍然最先，等著重新檢查的路徑仍然最後；每小時補件也一樣。
        $waiting = [ 'pending' => [ '/cool/' => 5 ] ] + $recheck;
        expect_same( [ '/' => 6, '/x/' => 6, '/y/' => 6, '/cool/' => 6 ], Preload::withFull( $waiting, $wanted, $now, str_repeat( 'c', 32 ) )['pending'],
            'Re-checks left over from the previous purge never go before the pages the next purge emptied' );
        expect_same( [ [ '/' => 6, '/x/' => 6, '/y/' => 6, '/cool/' => 6 ], $cooled['cooldown'] ],
            [ ( $hourly = Preload::withFull( $waiting, $wanted, $now, str_repeat( 'b', 32 ) ) )['pending'], $hourly['cooldown'] ], 'The hourly refresh also keeps waiting re-checks last' );
        $stopped = Preload::withFull( $waiting, $wanted, $now, str_repeat( 'c', 32 ), false );
        expect_same( [ [ '/' => 6, '/x/' => 6, '/y/' => 6 ], $cooled['cooldown'] ], [ $stopped['pending'], $stopped['cooldown'] ],
            'Once WooCommerce redirects every address, waiting re-checks return to their cooldown' );
        // 清除全站後每一頁都要重新產生：還沒輪到的正常頁也回到清單的順序；沒有清除時先處理還沒輪到的。
        $left = [ 'pending' => [ '/y/' => 5, '/gone/' => 5, '/cool/' => 5 ] ] + $recheck;
        expect_same( [ '/' => 6, '/x/' => 6, '/y/' => 6, '/gone/' => 6, '/cool/' => 6 ], Preload::withFull( $left, $wanted, $now, str_repeat( 'c', 32 ) )['pending'],
            'After a purge the home page goes before pages the previous pass had not reached' );
        expect_same( [ '/y/' => 5, '/gone/' => 5, '/' => 6, '/x/' => 6, '/cool/' => 6 ], Preload::withFull( $left, $wanted, $now, str_repeat( 'b', 32 ) )['pending'],
            'Without a purge, pages the previous pass had not reached go first' );
        $edited = Preload::withFull( Preload::withQueued( $left, [ '/x/', '/edited/' ], true ), $wanted, $now, str_repeat( 'c', 32 ) );
        expect_same( [ '/x/', '/edited/', '/', '/y/', '/gone/', '/cool/' ], array_keys( $edited['pending'] ), 'Pages purged on their own since the last full pass stay first' );
        expect_same( [ '/', '/x/', '/y/', '/edited/', '/gone/', '/cool/' ], array_keys( Preload::withFull( $edited, $wanted, $now, str_repeat( 'd', 32 ) )['pending'] ),
            'They join the normal order at the next purge' );
        expect_same( [ 7, 0 ], [ Preload::normalize( [ 'full_seq' => 7 ], $now )['full_seq'], Preload::normalize( [ 'full_seq' => 'x' ], $now )['full_seq'] ], 'Store the order marker' );
        // 0.2.0-beta.5 的佇列檔沒有 full_seq：升級時清除全站那一次，上一版還沒輪到的頁面同樣回到清單的順序，從首頁開始。
        $legacy = Preload::normalize( [ 'pending' => [ '/y/' => 5, '/gone/' => 5 ], 'seq' => 5, 'epoch' => str_repeat( 'b', 32 ), 'version' => '0.2.0-beta.5' ], $now, '0.2.0-beta.6' );
        expect_same( [ '/', '/x/', '/y/', '/gone/' ], array_keys( Preload::withFull( $legacy, [ '/', '/x/', '/y/' ], $now, str_repeat( 'c', 32 ) )['pending'] ),
            'After the update purge, pages left in an older queue file do not go before the home page' );
        // 重新檢查有了結果：成功就離開略過清單，仍然失敗就重新冷卻並換成新的原因。
        $fixed = Preload::withResult( $recheck, '/cool/', 5, [ 1, 1 ], true, false, false, $now + 5 );
        expect_same( [ false, [], [] ], [ isset( $fixed['pending']['/cool/'] ), $fixed['cooldown'], $fixed['notes'] ], 'A page that works again leaves the skipped list' );
        $still = Preload::withResult( $recheck, '/cool/', 5, [ 2, 2 ], true, true, false, $now + 5, [ 'status' => 404, 'location' => '' ] );
        expect_same( [ [ '/cool/' => $now + 5 + 21600 ], [ '/cool/' => [ 'time' => $now + 5, 'status' => 404, 'location' => '' ] ] ], [ $still['cooldown'], $still['notes'] ],
            'A page that still fails cools down again with the new reason' );
        $half = Preload::withResult( $recheck, '/cool/', 5, [ 1, 1 ], false, false, true, $now + 5 );
        expect_same( [ '/', '/x/', '/y/', '/cool/' ], array_keys( Preload::withFull( $half, $wanted, $now + 6, str_repeat( 'c', 32 ) )['pending'] ), 'A re-check that failed once still waits behind the other pages' );
        // 第一次失敗的正常頁移到其他正常頁後面，仍在重新檢查的路徑前面；重新檢查的路徑輪流，這次沒查到的下次先查。
        expect_same( [ '/x/', '/y/', '/', '/cool/' ], array_keys( Preload::withResult( $recheck, '/', 5, [ 1, 0 ], false, false, true, $now + 5 )['pending'] ),
            'A page whose first attempt failed is tried again before the re-checks' );
        $two = [ 'cooldown' => [ '/cool/' => $now + 100, '/cold/' => $now + 100 ], 'pending' => [ '/cold/' => 5 ] ] + $recheck;
        expect_same( [ '/', '/x/', '/y/', '/cold/', '/cool/' ], array_keys( Preload::withFull( $two, [ '/cool/', '/cold/', '/', '/x/', '/y/' ], $now, str_repeat( 'c', 32 ) )['pending'] ),
            'Re-checks that were not reached go before the ones already made' );
        expect_same( [ '/', '/x/', '/y/', '/cool/' ], array_keys( Preload::withFull( $two, $wanted, $now, str_repeat( 'c', 32 ) )['pending'] ), 'A waiting path that is no longer listed is not checked again' );
        expect_same( [ '/cold/', '/cool/' ], array_keys( Preload::withResult( [ 'pending' => [ '/cool/' => 5, '/cold/' => 5 ] ] + $two, '/cool/', 5, [ 1, 0 ], false, false, true, $now + 5 )['pending'] ),
            'A re-check whose first attempt failed is tried again after the other re-checks' );
        expect_same( [ [ '/x/' => 3, '/' => 5, '/y/' => 5 ], [ '/cool/' => $now + 100 ], [ '/cool/' ] ],
            [ ( $hourly = Preload::withFull( $cooled, $wanted, $now, $epoch ) )['pending'], $hourly['cooldown'], array_keys( $hourly['notes'] ) ], 'The hourly refresh keeps the cooldown' );
        expect_same( [ '/x/' => 3, '/cool/' => 5, '/' => 5, '/y/' => 5 ], Preload::withFull( $cooled, $wanted, $now + 100, $epoch )['pending'], 'Once its cooldown is over, a page is listed at its usual place' );
        expect_same( [ '/cool/' => $now + 100 ], Preload::withFull( $cooled, $wanted, $now, '' )['cooldown'], 'An unreadable generation keeps the cooldown' );
        expect_same( [ '/cool/' => $now + 100 ], Preload::withFull( [ 'epoch' => '' ] + $cooled, $wanted, $now, $epoch )['cooldown'], 'The first full pass is not a purge' );
        $redirecting = Preload::withFull( $cooled, $wanted, $now, str_repeat( 'b', 32 ), false );
        expect_same( [ [ '/' => 5, '/x/' => 5, '/y/' => 5 ], [ '/cool/' => $now + 100 ], str_repeat( 'b', 32 ) ], [ $redirecting['pending'], $redirecting['cooldown'], $redirecting['epoch'] ],
            'A purge keeps the cooldown while WooCommerce still redirects every address' );
        $many = array_map( static fn ( int $i ): string => '/q' . $i . '/', range( 1, 3999 ) );
        $packed = Preload::withFull( $cooled, [ '/cool/', ...$many ], $now, str_repeat( 'b', 32 ) );
        expect_same( [ 4000, false, true ], [ count( $packed['pending'] ), isset( $packed['pending']['/cool/'] ), isset( $packed['cooldown']['/cool/'] ) ],
            'Cooled-down paths never push the queue over its limit' );
        expect_same( false, Preload::fullDue( $full, $now + 3599, $epoch ), 'Wait an hour between full refreshes' );
        expect_same( true, Preload::fullDue( $full, $now + 3600, $epoch ), 'Refresh every hour' );
        expect_same( true, Preload::fullDue( $full, $now + 10, str_repeat( 'b', 32 ) ), 'Refresh after a site-wide generation change' );
        expect_same( false, Preload::fullDue( $full, $now + 10, '' ), 'An unreadable generation does not force a refresh' );
        expect_same( true, Preload::fullDue( Preload::withQueued( $full, [], true ), $now + 10, $epoch ), 'Refresh when requested' );
        expect_same( [ 3600, 5400 ], Preload::timing( 36000 ), 'A 10-hour lifetime refreshes hourly and renews pages with less than 90 minutes left' );
        $multilingual = [ 'languages' => [ 'en_US', 'zh_TW' ], 'language_slugs' => [ 'zh-tw' => 'zh_TW' ], 'default_language' => 'en_US' ];
        expect_same( 'zh_TW', Preload::pathLocale( '/zh-tw/shop/', $multilingual, 'en_US' ), 'Preload translated pages in their own language' );
        expect_same( 'en_US', Preload::pathLocale( '/shop/', $multilingual, 'zh_TW' ), 'Preload default-language pages in the default language' );
        expect_same( 'zh_TW', Preload::pathLocale( '/shop/', [], 'zh_TW' ), 'Single-language sites use the site locale' );
        $preloadVariant = static fn ( string $path, string $device ): ?string => YangSheep\Cache\YSCacheEarlyRequest::variant(
            Preload::server( $device, Preload::pathLocale( $path, $multilingual, 'en_US' ) ) + [ 'REQUEST_URI' => $path ], $multilingual );
        expect_same( [ 'd', 'm', 'd', 'm' ], [ $preloadVariant( '/shop/', 'd' ), $preloadVariant( '/shop/', 'm' ), $preloadVariant( '/zh-tw/shop/', 'd' ), $preloadVariant( '/zh-tw/shop/', 'm' ) ],
            'Preloaded pages are the shared no-suggestion variants that same-language visitors hit' );
        expect_same( [ 450, 675 ], Preload::timing( 900 ), 'A 15-minute lifetime shortens both so pages never expire between refreshes' );
        expect_same( [ 300, 90 ], Preload::timing( 120 ), 'Very short lifetimes wait 5 minutes between full refreshes and count a fresh render as fresh' );
        expect_same( [ 900, 1350 ], Preload::timing( 1800 ), 'A 30-minute path rule gets its own threshold' );
        expect_same( true, Preload::fullDue( $full, $now + 450, $epoch, 450 ), 'Short lifetimes refresh sooner' );
        $crowded = Preload::withFull( Preload::normalize( [], $now ), array_map( static fn ( int $i ): string => '/q' . $i . '/', range( 1, 4100 ) ), $now, '' );
        expect_same( 4000, count( $crowded['pending'] ), 'Cap the full refresh' );
        $overfull = [ 'pending' => array_fill_keys( array_map( static fn ( int $i ): string => '/old' . $i . '/', range( 1, 4000 ) ), 1 ), 'epoch' => $epoch ] + $crowded;
        $overfull = Preload::withFull( $overfull, [ '/', '/new/' ], $now, str_repeat( 'b', 32 ) );
        expect_same( [ 4000, '/', '/new/', '/old1/' ], [ count( $overfull['pending'] ), ...array_slice( array_keys( $overfull['pending'] ), 0, 3 ) ],
            'A full queue makes room for the list after a purge' );

        // process()：每個路徑處理桌機與手機，跳過新鮮項目，失敗兩次或轉址就放棄並進入冷卻。
        $config = [ 'host' => $host ];
        $variant = static fn ( string $device ): string => Request::variant( Preload::server( $device, 'zh_TW' ), $config );
        // 門檻依副本實際的壽命計算：寫入端因為頁面裡的 nonce 縮短壽命（YSCacheEarly::ttl()）的頁面，剛寫入時也要算新鮮，否則每一輪都重做。
        foreach ( [ [ 28800, 5400, true ], [ 28800, 5399, false ], [ 43200, 5400, true ], [ 3300, 3300, true ], [ 3300, 2475, true ], [ 3300, 2474, false ],
            [ 198, 198, true ], [ 198, 167, false ], [ 20, 20, true ] ] as [ $lifetime, $remaining, $expected ] ) {
            $entry = [ 'created' => $now - ( $lifetime - $remaining ), 'expires' => $now + $remaining, 'policy' => 'p' ];
            expect_same( $expected, Preload::fresh( $entry, 'p', $now ), 'A copy with ' . $remaining . ' of ' . $lifetime . ' seconds left' );
            expect_same( false, Preload::fresh( $entry, 'q', $now ), 'A copy made under another security policy is never fresh' );
        }
        expect_same( false, Preload::fresh( null, 'p', $now ), 'A page without a copy is not fresh' );
        $stored = static fn ( string $path, string $device, string $query = '' ): bool =>
            ( Store::read( $directory, $host, $path, $variant( $device ), $query )['expires'] ?? 0 ) - time() >= 1800;
        $fresh = static fn ( string $path, string $device ): bool => $stored( $path, $device );
        $store = static function ( string $path, string $device, int $ttl = 3600 ) use ( $directory, $host, $variant ): void {
            expect_same( true, Store::write( $directory, $host, $path, Store::snapshot( $directory, $path ), [ 'Content-Type: text/html; charset=UTF-8' ],
                '<!doctype html><html><body>' . $path . $device . '</body></html>', $ttl, $variant( $device ) ), 'Seed ' . $path . ' ' . $device );
        };
        $calls = [];
        $fetch = static function ( string $path, string $device ) use ( &$calls, $store ): array {
            $calls[] = $path . ' ' . $device;
            if ( $path === '/redirect/' ) {
                return [ 'status' => 301, 'error' => '', 'seconds' => 0.1, 'location' => 'https://other.example.test/' ];
            }
            if ( $path === '/uncacheable/' ) {
                return [ 'status' => 200, 'error' => '', 'seconds' => 0.1 ];
            }
            $store( $path, $device );
            return [ 'status' => 200, 'error' => '', 'seconds' => 0.1 ];
        };
        $reset = static function ( array $paths ) use ( $directory ): void {
            @unlink( $directory . '/preload.json' );
            expect_same( true, Preload::writeQueue( $directory, $paths, false ), 'Reset the queue' );
        };
        // 桌機與手機共用一份時，每一頁只產生一次；覆蓋率的手機欄位算的也是這一份。
        $separate = $variant;
        $variant = static fn ( string $device ): string => Request::variant( Preload::server( $device, 'zh_TW' ), [ 'share_devices' => true ] );
        $sharedFresh = static fn ( string $path, string $device ): bool => ( Store::read( $directory, $host, $path, $variant( $device ) )['expires'] ?? 0 ) - time() >= 1800;
        $rendered = [];
        $sharedFetch = static function ( string $path, string $device ) use ( &$rendered, $directory, $host, $variant ): array {
            $rendered[] = $path . ' ' . $device;
            Store::write( $directory, $host, $path, Store::snapshot( $directory, $path ), [ 'Content-Type: text/html; charset=UTF-8' ],
                '<!doctype html><html><body>' . $path . '</body></html>', 3600, $variant( $device ) );
            return [ 'status' => 200, 'error' => '', 'seconds' => 0.1 ];
        };
        $reset( [ '/shared-1/', '/shared-2/' ] );
        Preload::process( $directory, $sharedFetch, $sharedFresh, 40.0 );
        expect_same( [ [ '/shared-1/ d', '/shared-2/ d' ], [] ], [ $rendered, Preload::readState( $directory )['pending'] ], 'A shared copy is rendered once' );
        $shared = Preload::coverage( [ '/shared-1/', '/shared-2/', '/shared-3/' ], $sharedFresh, [], $now );
        expect_same( [ 3, 2, 2 ], [ $shared['paths'], $shared['desktop'], $shared['phone'] ], 'Phones are covered by the shared copy' );
        $variant = $separate;

        $store( '/fresh/', 'd' );
        $store( '/fresh/', 'm' );
        $store( '/stale/', 'd', 600 );
        $reset( [ '/fresh/', '/render/', '/redirect/', '/uncacheable/', '/stale/' ] );
        $summary = Preload::process( $directory, $fetch, $fresh, 40.0 );
        expect_same( [ '/render/ d', '/render/ m', '/redirect/ d', '/redirect/ m', '/uncacheable/ d', '/uncacheable/ m', '/stale/ d', '/stale/ m' ], $calls, 'Render only stale variants' );
        expect_same( [ 5, 8, 4, 2, '' ], [ $summary['checked'], $summary['requests'], $summary['rendered'], $summary['skipped'], $summary['stopped'] ], 'Summarize the run' );
        $state = Preload::readState( $directory );
        expect_same( [ '/uncacheable/' => 1 ], $state['pending'], 'Remove finished paths and keep the failed one' );
        expect_same( [ '/uncacheable/' => [ 1, 1 ] ], $state['attempts'], 'Count one attempt per device' );
        expect_same( [ true, false ], [ isset( $state['cooldown']['/redirect/'] ), isset( $state['cooldown']['/uncacheable/'] ) ], 'Give up on redirects immediately' );
        $status = Preload::status();
        expect_same( [ 1, 4, '/uncacheable/ (phone): HTTP 200, not cached' ], [ $status['pending'], $status['last_rendered'], $status['last_error'] ], 'Record the run result' );
        expect_same( [ 'reason' => 'request', 'path' => '/uncacheable/', 'device' => 'm', 'status' => 200, 'error' => '' ], $status['last_failure'],
            'Record the fields of the last error for the settings page' );
        expect_same( [ 1, 301, 'https://other.example.test/' ], [ $status['skipped'], $status['notes']['/redirect/']['status'] ?? null, $status['notes']['/redirect/']['location'] ?? null ],
            'Show where a skipped page redirects instead of reporting an error' );
        expect_same( true, abs( $status['last_run'] - time() ) <= 2, 'Record the run time' );
        expect_same( true, $fresh( '/render/', 'd' ) && $fresh( '/render/', 'm' ) && $fresh( '/stale/', 'd' ), 'Fill both devices' );

        $calls = [];
        Preload::process( $directory, $fetch, $fresh, 40.0 );
        expect_same( [ '/uncacheable/ d', '/uncacheable/ m' ], $calls, 'Retry a failed path once' );
        $state = Preload::readState( $directory );
        expect_same( [ [], [], true ], [ $state['pending'], $state['attempts'], isset( $state['cooldown']['/uncacheable/'] ) ], 'Give up after two attempts per device' );
        expect_same( [ 200, '' ], [ $state['notes']['/uncacheable/']['status'] ?? null, $state['notes']['/uncacheable/']['location'] ?? null ], 'Remember why a page could not be cached' );
        expect_same( [ 2, 1 ], [ Preload::status()['skipped'], Preload::status()['unstored'] ], 'Count the pages that opened but could not be stored, not the redirects' );
        expect_same( false, isset( Preload::withQueued( $state, [ '/redirect/' ], false )['notes']['/redirect/'] ), 'A purge clears the skip reason' );
        expect_same( [ '/fresh/' => $state['seq'] + 1 ], Preload::withFull( $state, [ '/fresh/', '/redirect/', '/uncacheable/' ], time(), '' )['pending'], 'Skip cooled-down paths in a full refresh' );
        expect_same( true, isset( Preload::withQueued( $state, [ '/redirect/' ], false )['pending']['/redirect/'] ) && ! isset( Preload::withQueued( $state, [ '/redirect/' ], false )['cooldown']['/redirect/'] ), 'A purge clears the cooldown' );

        $reset( [ '/redirect/' ] );
        $summary = Preload::process( $directory, $fetch, $fresh, 40.0 );
        expect_same( [ '', 2, '', null ], [ $summary['error'], $summary['skipped'], Preload::status()['last_error'], Preload::status()['last_failure'] ], 'A redirect is not a preload error' );

        $calls = [];
        $reset( [ '/fresh/', '/render/' ] );
        $summary = Preload::process( $directory, $fetch, $fresh, 40.0 );
        expect_same( [ [], 0, 0, [] ], [ $calls, $summary['requests'], $summary['rendered'], Preload::readState( $directory )['pending'] ], 'Drop already fresh paths without requests' );

        $calls = [];
        $reset( [ '/s1/', '/s2/', '/s3/' ] );
        $slow = static function ( string $path, string $device ) use ( &$calls, $store ): array {
            $calls[] = $path . ' ' . $device;
            $store( $path, $device );
            return [ 'status' => 200, 'error' => '', 'seconds' => 11.0 ];
        };
        $summary = Preload::process( $directory, $slow, $fresh, 40.0 );
        expect_same( [ [ '/s1/ d', '/s1/ m' ], 'slow' ], [ $calls, $summary['stopped'] ], 'Stop after two slow responses' );
        expect_same( [ '/s2/' => 1, '/s3/' => 1 ], Preload::readState( $directory )['pending'], 'Keep the remaining paths untouched' );

        $calls = [];
        $reset( [ '/e1/', '/e2/' ] );
        $broken = static function ( string $path, string $device ) use ( &$calls ): array {
            $calls[] = $path . ' ' . $device;
            return [ 'status' => 0, 'error' => "cURL error 7: Failed to connect\n", 'seconds' => 0.01 ];
        };
        $summary = Preload::process( $directory, $broken, $fresh, 40.0 );
        $state = Preload::readState( $directory );
        expect_same( [ [ '/e1/ d' ], 'error', [ '/e2/', '/e1/' ], [ '/e1/' => [ 1, 0 ] ] ], [ $calls, $summary['stopped'], array_keys( $state['pending'] ), $state['attempts'] ], 'Stop at a connection failure and rotate the path' );
        expect_same( '/e1/ (desktop): cURL error 7: Failed to connect', $state['last_error'], 'Record a readable error' );
        expect_same( [ 'reason' => 'request', 'path' => '/e1/', 'device' => 'd', 'status' => 0, 'error' => 'cURL error 7: Failed to connect' ], $state['last_failure'],
            'Record the connection error for the settings page' );

        foreach ( [ 404 => '', 503 => 'error', 500 => '' ] as $code => $stopped ) {
            $calls = [];
            $reset( [ '/status/', '/next/' ] );
            $summary = Preload::process( $directory, static function ( string $path, string $device ) use ( &$calls, $code, $store ): array {
                $calls[] = $path . ' ' . $device;
                if ( $path === '/next/' ) {
                    $store( $path, $device );
                    return [ 'status' => 200, 'error' => '', 'seconds' => 0.1 ];
                }
                return [ 'status' => $code, 'error' => '', 'seconds' => 0.1 ];
            }, $fresh, 40.0 );
            expect_same( $stopped, $summary['stopped'], 'Stop decision for HTTP ' . $code );
            $state = Preload::readState( $directory );
            if ( $code === 404 ) {
                expect_same( [ [], true, 404 ], [ $state['pending'], isset( $state['cooldown']['/status/'] ), $state['notes']['/status/']['status'] ?? null ], 'Give up on missing pages at once' );
                expect_same( [ '', null ], [ $state['last_error'], $state['last_failure'] ], 'A missing page is not a preload error' );
            } elseif ( $code === 503 ) {
                expect_same( [ [ '/status/ d' ], [ '/next/', '/status/' ] ], [ $calls, array_keys( $state['pending'] ) ], 'Back off while the server is busy' );
            } else {
                expect_same( [ [ '/status/ d', '/status/ m', '/next/ d', '/next/ m' ], [ '/status/' ] ], [ $calls, array_keys( $state['pending'] ) ], 'Continue after a page error' );
            }
            Store::invalidatePath( $directory, '/next/' );
        }

        $reset( [ '/race/' ] );
        $racing = static function ( string $path, string $device ) use ( $directory, $store ): array {
            $store( $path, $device );
            if ( $device === 'm' ) {
                // 渲染期間另一個請求清除並重新排入同一路徑。
                Preload::writeQueue( $directory, [ $path ], false );
            }
            return [ 'status' => 200, 'error' => '', 'seconds' => 0.1 ];
        };
        Preload::process( $directory, $racing, $fresh, 40.0 );
        $state = Preload::readState( $directory );
        expect_same( [ [ '/race/' => 2 ], [] ], [ $state['pending'], $state['attempts'] ], 'Keep a path that was queued again during its render' );

        $reset( [ '/later/' ] );
        $before = Preload::readState( $directory );
        $summary = Preload::process( $directory, $fetch, $fresh, 0.0 );
        expect_same( [ 0, 0, 'budget' ], [ $summary['checked'], $summary['requests'], $summary['stopped'] ], 'Respect the time budget' );
        expect_same( $before, Preload::readState( $directory ), 'Leave the queue untouched when no time remains' );

        // 預載速度：每輪最多替幾個網址送出請求（新鮮而不必請求的不算），每個請求之間等待設定的時間；之後的網址留到下一輪。
        $calls = [];
        $slept = [];
        $reset( [ '/fresh/', '/p1/', '/p2/', '/p3/' ] );
        $pause = static function ( int $microseconds ) use ( &$slept ): void {
            $slept[] = $microseconds;
        };
        $summary = Preload::process( $directory, $fetch, $fresh, 40.0, 2, 0.5, $pause );
        expect_same( [ [ '/p1/ d', '/p1/ m', '/p2/ d', '/p2/ m' ], 'limit', [ 500000, 500000, 500000 ] ], [ $calls, $summary['stopped'], $slept ],
            'Render at most the set number of pages per run, with the set pause between requests' );
        expect_same( [ '/p3/' => 1 ], Preload::readState( $directory )['pending'], 'Leave the remaining pages for the next run' );
        $calls = [];
        $slept = [];
        Preload::process( $directory, $fetch, $fresh, 40.0, 2, 0.0, $pause );
        expect_same( [ [ '/p3/ d', '/p3/ m' ], [] ], [ $calls, $slept ], 'No pause when the delay is 0' );

        // 預載對象有取消的分組時：上次整批預載記下的取消清單（excluded）裡的項目直接移出，不算失敗；預載清單（listed）裡的照常處理；
        // 兩份都沒有的（之後才發布的內容）交給判斷函式依內容類型決定。沒有取消的分組時（判斷函式是 null）不篩選。
        $calls = [];
        $asked = [];
        $reset( [ '/q1/', '/q2/', '/new-post/', '/new-page/' ] );
        $state = Preload::readState( $directory );
        $state['listed'] = [ '/q2/' ];
        $state['excluded'] = [ '/q1/' ];
        expect_same( true, file_put_contents( $directory . '/preload.json', json_encode( $state ) ) > 0, 'Record the preload lists' );
        $exclude = static function ( string $item, bool $listed = false ) use ( &$asked ): bool {
            $asked[] = [ $item, $listed ];
            return $item === '/new-post/';
        };
        Preload::process( $directory, $fetch, $fresh, 40.0, PHP_INT_MAX, 0.0, null, $exclude );
        $state = Preload::readState( $directory );
        expect_same( [ [ '/q2/ d', '/q2/ m', '/new-page/ d', '/new-page/ m' ], [ [ '/q2/', true ], [ '/new-post/', false ], [ '/new-page/', false ] ], [], [] ],
            [ $calls, $asked, $state['pending'], $state['cooldown'] ],
            'Skip queued pages of unchecked groups, including new content of an unchecked type; tell the check which pages are listed' );
        // 整批預載之後才勾選「不要快取這個頁面」的文章：在 listed 清單裡也移出佇列，不送請求（送了也不會寫入，只會記成失敗）。
        $calls = [];
        $reset( [ '/q2/' ] );
        $state = Preload::readState( $directory );
        $state['listed'] = [ '/q2/' ];
        file_put_contents( $directory . '/preload.json', json_encode( $state ) );
        Preload::process( $directory, $fetch, $fresh, 40.0, PHP_INT_MAX, 0.0, null, static fn ( string $item, bool $listed = false ): bool => $item === '/q2/' );
        expect_same( [ [], [], [] ], [ $calls, Preload::readState( $directory )['pending'], Preload::readState( $directory )['cooldown'] ],
            'A listed page marked never-cached afterwards leaves the queue without a request' );
        // 取消全部分組時清單是空的，仍然篩選。
        $calls = [];
        $reset( [ '/q1/', '/q2/' ] );
        Preload::process( $directory, $fetch, $fresh, 40.0, PHP_INT_MAX, 0.0, null, static fn ( string $item ): bool => true );
        expect_same( [ [], [] ], [ $calls, Preload::readState( $directory )['pending'] ], 'Skip everything when every group is unchecked' );
        // 沒有取消的分組：照常處理，不看清單。
        $calls = [];
        $reset( [ '/q1/' ] );
        $state = Preload::readState( $directory );
        $state['excluded'] = [ '/q1/' ];
        file_put_contents( $directory . '/preload.json', json_encode( $state ) );
        Preload::process( $directory, $fetch, $fresh, 40.0 );
        expect_same( [ '/q1/ d', '/q1/ m' ], $calls, 'Ignore old lists when no group is unchecked' );
        expect_same( [ [], [ '/x/' ], [ '/y/' ] ], [ Preload::normalize( [ 'listed' => 'bad' ], time() )['listed'], Preload::normalize( [ 'listed' => [ '/x/', 'not a path', 7 ] ], time() )['listed'],
            Preload::normalize( [ 'excluded' => [ '/y/', 'bad' ] ], time() )['excluded'] ], 'Keep only valid listed and excluded paths' );

        // 排程：設定開啟且早期快取作用中時每分鐘執行，關閉時取消。
        $GLOBALS['scheduled'] = [];
        Preload::maintainSchedule();
        expect_same( [ true, 'ys_cache_minute' ], [ isset( $GLOBALS['scheduled']['ys_cache_preload'] ), $GLOBALS['recurrence']['ys_cache_preload'] ?? null ], 'Schedule the minute preload' );
        YSCache::$settings['preload'] = false;
        Preload::maintainSchedule();
        expect_same( false, isset( $GLOBALS['scheduled']['ys_cache_preload'] ), 'Unschedule when preloading is off' );
        YSCache::$settings['preload'] = true;
        YSCache::$settings['early'] = false;
        $GLOBALS['scheduled']['ys_cache_preload'] = time();
        Preload::maintainSchedule();
        expect_same( false, isset( $GLOBALS['scheduled']['ys_cache_preload'] ), 'Unschedule when early serving is off' );
        YSCache::$settings['early'] = true;
        $GLOBALS['scheduled']['ys_cache_preload'] = time();
        Preload::cancel();
        expect_same( false, isset( $GLOBALS['scheduled']['ys_cache_preload'] ), 'Cancel clears the schedule' );
        // 所有外掛的排程在同一份清單裡：改之前先重新讀取，再看一次。已經是對的就不讀，讀不到就不寫。
        $schedule = static function ( array $before, array $read, bool $preload, callable $does, bool $unread = false ): array {
            [ $GLOBALS['scheduled'], $GLOBALS['schedule_read'], $GLOBALS['schedule_unread'], $GLOBALS['schedule_asked'], $GLOBALS['recurrence'] ] = [ $before, $read, $unread, 0, [] ];
            YSCache::$settings['preload'] = $preload;
            $does();
            return [ array_keys( $GLOBALS['scheduled'] ), $GLOBALS['schedule_asked'], $GLOBALS['recurrence'] !== [] ];
        };
        $keep = static fn () => Preload::maintainSchedule();
        [ $ours, $article ] = [ [ 'ys_cache_preload' => 5 ], [ 'publish_future_post' => 9 ] ];
        expect_same( [ [ 'publish_future_post', 'ys_cache_preload' ], 1, true ], $schedule( [], $article, true, $keep ), 'What another request has scheduled stays when preloading is scheduled' );
        expect_same( [ [ 'ys_cache_preload' ], 1, false ], $schedule( [], $ours, true, $keep ), 'Another request has already scheduled it' );
        expect_same( [ [ 'publish_future_post' ], 1, false ], $schedule( $ours, $ours + $article, false, $keep ), 'and when it is cancelled' );
        expect_same( [ [ 'publish_future_post' ], 1, false ], $schedule( $ours, $ours + $article, true, static fn () => Preload::cancel() ), 'and when the plugin is deactivated' );
        expect_same( [ [ 'ys_cache_preload' ], 0, false ], $schedule( $ours, [], true, $keep ), 'Nothing is read when it is scheduled already' );
        expect_same( [ [], 0, false ], $schedule( [], $ours, false, $keep ), 'or when it is off and not scheduled' );
        expect_same( [ [], 1, false ], $schedule( [], [], true, $keep, true ), 'Nothing is written when the list cannot be read' );
        unset( $GLOBALS['schedule_read'], $GLOBALS['schedule_unread'] );
        YSCache::$settings['preload'] = true;

        // run()：只在 cron 執行；第一次展開全部網址並以兩種身分渲染，之後只處理清除過的頁面。
        @unlink( $directory . '/preload.json' );
        $GLOBALS['filters']['ys_cache_preload_paths'] = [ '/', '/about/', '/product/soap/' ];
        $GLOBALS['remote'] = [];
        Preload::run();
        expect_same( [], $GLOBALS['remote'], 'Do not preload outside cron' );
        $GLOBALS['doing_cron'] = true;
        Preload::run();
        expect_same( 6, count( $GLOBALS['remote'] ), 'Render every path for both devices' );
        expect_same( 'https://store.example.test/about/', $GLOBALS['remote'][2][0], 'Request the site URL for the path' );
        expect_same( [ Preload::DESKTOP_AGENT, Preload::PHONE_AGENT ], [ $GLOBALS['remote'][2][1]['user-agent'], $GLOBALS['remote'][3][1]['user-agent'] ], 'Alternate desktop and phone' );
        foreach ( [ '/', '/about/', '/product/soap/' ] as $path ) {
            expect_same( true, $fresh( $path, 'd' ) && $fresh( $path, 'm' ), 'Warm both devices for ' . $path );
        }
        $status = Preload::status();
        expect_same( [ 0, 6, '', 3 ], [ $status['pending'], $status['last_rendered'], $status['last_error'], $status['total'] ], 'Record the full preload' );
        expect_same( [ 3, 3, 3, 0 ], [ $status['coverage']['paths'] ?? null, $status['coverage']['desktop'] ?? null, $status['coverage']['phone'] ?? null, $status['coverage']['skipped'] ?? null ],
            'Measure the real coverage once the full preload finishes' );
        expect_same( true, abs( ( $status['coverage']['at'] ?? 0 ) - time() ) <= 2, 'Record when the coverage was measured' );
        expect_same( [ 2, '/store/?product=12&ref=x', '/?p=31' ], [ $status['query']['count'] ?? null, $status['query']['examples'][0] ?? null, $status['query']['examples'][1] ?? null ],
            'Report the addresses preload had to skip because of their query string' );
        $GLOBALS['remote'] = [];
        Preload::run();
        expect_same( [], $GLOBALS['remote'], 'Do nothing while every page is fresh' );
        Store::invalidatePath( $directory, '/about/' );
        Preload::purgedPage( '/about/' );
        Preload::persist();
        Preload::run();
        expect_same( [ 'https://store.example.test/about/', 'https://store.example.test/about/' ], array_column( $GLOBALS['remote'], 0 ), 'Re-render only the purged page' );
        // Polylang 開啟「偵測瀏覽器語言」時，首頁的語言依 Accept-Language 決定：預載以 Polylang 的預設語言送出。WP-Cron 裡的 get_locale()
        // 是網站語言（WPLANG），可能是另一種語言，Polylang 會把首頁轉走，預載就永遠補不上。
        $acceptLanguages = static fn (): array => array_map( static fn ( array $sent ): string => $sent[1]['headers']['Accept-Language'], $GLOBALS['remote'] );
        expect_same( [ 'zh-TW,zh;q=0.9', 'zh-TW,zh;q=0.9' ], $acceptLanguages(), 'Preload in the site language without Polylang' );
        $GLOBALS['pll_default_locale'] = 'en_US';
        Store::invalidatePath( $directory, '/about/' );
        Preload::purgedPage( '/about/' );
        Preload::persist();
        $GLOBALS['remote'] = [];
        Preload::run();
        expect_same( [ 'en-US,en;q=0.9', 'en-US,en;q=0.9' ], $acceptLanguages(), 'Preload in the Polylang default language' );
        // 預設語言的語系是空的（語言資料不完整）時，沿用網站語言，不送出空的 Accept-Language。
        $GLOBALS['pll_default_locale'] = '';
        Store::invalidatePath( $directory, '/about/' );
        Preload::purgedPage( '/about/' );
        Preload::persist();
        $GLOBALS['remote'] = [];
        Preload::run();
        expect_same( [ 'zh-TW,zh;q=0.9', 'zh-TW,zh;q=0.9' ], $acceptLanguages(), 'Preload in the site language when the Polylang default has no locale' );
        unset( $GLOBALS['pll_default_locale'] );
        $GLOBALS['remote'] = [];
        Store::invalidateAll( $directory );
        $before = Preload::status()['coverage']['at'];
        Preload::run();
        expect_same( 6, count( $GLOBALS['remote'] ), 'Refill everything after a site-wide generation change' );
        expect_same( [ 3, 3 ], [ Preload::status()['coverage']['desktop'], Preload::status()['coverage']['phone'] ], 'Measure the coverage again after the refill' );
        expect_same( true, Preload::status()['coverage']['at'] >= $before, 'Keep the newest coverage measurement' );
        // 整站暫時轉址時（WooCommerce 的「地理位置（支援頁面快取）」、要求登入的外掛）每一頁都進入冷卻，每小時補件不再請求；
        // 轉址結束後清除全站，整批預載馬上補回每一頁。
        $GLOBALS['remote'] = [];
        $GLOBALS['site_redirects'] = 'https://store.example.test/login/';
        Store::invalidateAll( $directory );
        Preload::run();
        expect_same( [ 6, 3, 0, '' ], [ count( $GLOBALS['remote'] ), Preload::status()['skipped'], Preload::status()['last_rendered'], Preload::status()['last_error'] ],
            'While the whole site redirects, every page cools down' );
        $GLOBALS['remote'] = [];
        Preload::enqueueAll();
        Preload::persist();
        Preload::run();
        expect_same( [ [], 3 ], [ $GLOBALS['remote'], Preload::status()['skipped'] ], 'A refresh without a purge keeps the cooldown' );
        $GLOBALS['geolocation_redirects'] = true;
        Store::invalidateAll( $directory );
        Preload::run();
        expect_same( [ [], 3 ], [ $GLOBALS['remote'], Preload::status()['skipped'] ], 'While WooCommerce redirects every address, a purge does not request them again' );
        $GLOBALS['geolocation_redirects'] = false;
        $GLOBALS['site_redirects'] = null;
        Store::invalidateAll( $directory );
        Preload::run();
        expect_same( [ 6, 0, 6 ], [ count( $GLOBALS['remote'] ), Preload::status()['skipped'], Preload::status()['last_rendered'] ],
            'Once the redirects end, a site-wide purge preloads every page again' );
        // 清單裡有一部分一直轉址，而且還沒重新檢查完又清除全站：每次清除後都先補回首頁等正常頁，覆蓋率在正常頁補完時就更新，
        // 略過清單保持完整；重新檢查後恢復的頁面也算進覆蓋率。
        $listedPaths = $GLOBALS['filters']['ys_cache_preload_paths'];
        $GLOBALS['filters']['ys_cache_preload_paths'] = [ '/', '/r1/', '/r2/', '/r3/', '/about/', '/product/soap/' ];
        $GLOBALS['redirect_paths'] = [ '/r1/', '/r2/', '/r3/' ];
        YSCache::$settings = array_merge( YSCache::$settings, [ 'preload_pages' => 4, 'preload_delay' => 0 ] );
        $requested = static fn (): array => array_values( array_unique( array_map( static fn ( array $call ): string => (string) parse_url( $call[0], PHP_URL_PATH ), $GLOBALS['remote'] ) ) );
        Store::invalidateAll( $directory );
        Preload::run();
        Preload::run();
        expect_same( [ 0, 3 ], [ Preload::status()['pending'], Preload::status()['skipped'] ], 'The redirecting pages cool down after the first pass' );
        // 把上次檢查覆蓋率的時間往前挪，之後是不是重新檢查過才看得出來。
        $backdate = static function ( int $full, int $measured ) use ( $directory ): void {
            $state = json_decode( (string) file_get_contents( $directory . '/preload.json' ), true );
            $state['last_full'] = time() - $full;
            $state['coverage']['at'] = time() - $measured;
            file_put_contents( $directory . '/preload.json', json_encode( $state ) );
        };
        $coverage = static fn (): array => array_values( array_diff_key( Preload::status()['coverage'], [ 'at' => true ] ) );
        foreach ( [ 'first' => '/r1/', 'second' => '/r2/' ] as $purge => $checked ) {
            $GLOBALS['remote'] = [];
            Store::invalidateAll( $directory );
            $backdate( 120, 60 );
            Preload::run();
            expect_same( [ [ '/', '/about/', '/product/soap/', $checked ], 2, 3 ], [ $requested(), Preload::status()['pending'], Preload::status()['skipped'] ],
                'After the ' . $purge . ' purge, preload the normal pages first, then the page that has waited longest, and keep the skipped list complete' );
            expect_same( [ [ 6, 3, 3, 3 ], true ], [ $coverage(), time() - Preload::status()['coverage']['at'] < 30 ], 'Measure the coverage once the normal pages are done (' . $purge . ' purge)' );
        }
        $GLOBALS['redirect_paths'] = [];
        $GLOBALS['remote'] = [];
        $backdate( 120, 60 );
        YSCache::$settings['preload_pages'] = 1;
        Preload::run();
        expect_same( [ [ '/r3/' ], 1, 2, true ], [ $requested(), Preload::status()['pending'], Preload::status()['skipped'], time() - Preload::status()['coverage']['at'] >= 60 ],
            'The coverage is not measured again before every re-check is done' );
        YSCache::$settings['preload_pages'] = 4;
        Preload::run();
        expect_same( [ [ '/r3/', '/r1/' ], 0, 1 ], [ $requested(), Preload::status()['pending'], Preload::status()['skipped'] ], 'The re-checks go on where they stopped' );
        expect_same( [ 6, 5, 5, 1 ], $coverage(), 'Pages that work again count in the coverage' );
        $GLOBALS['remote'] = [];
        $backdate( 120, 60 );
        Preload::run();
        expect_same( [ [], true ], [ $GLOBALS['remote'], time() - Preload::status()['coverage']['at'] >= 60 ], 'Nothing is measured again without a change' );
        unset( YSCache::$settings['preload_pages'], YSCache::$settings['preload_delay'], $GLOBALS['redirect_paths'] );
        $GLOBALS['filters']['ys_cache_preload_paths'] = $listedPaths;
        // ALTERNATE_WP_CRON 讓預載在 /en/ 的前台請求裡執行：TranslatePress 這時替 home_url() 加上語言前綴，WordPress 認不出 sitemap 裡的
        // 網址是哪一頁。執行期間請它不要加，清單就與 wp-cron.php 裡的相同：購物車頁與取消的預載對象不會混進來。結束後恢復。
        $fixedPaths = $GLOBALS['filters']['ys_cache_preload_paths'];
        unset( $GLOBALS['filters']['ys_cache_preload_paths'] );
        $GLOBALS['trp_enabled'] = true;
        YSCache::$settings = array_merge( YSCache::$settings, [ 'preload_skip' => [ 'posts' ], 'preload_delay' => 0 ] );
        $GLOBALS['sitemap_files'] = [
            'https://store.example.test/robots.txt' => "Sitemap: https://store.example.test/all.xml\n",
            'https://store.example.test/all.xml' => '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . implode( '', array_map( static fn ( string $path ): string =>
                '<url><loc>https://store.example.test' . $path . '</loc></url>', [ '/', '/cart/', '/2026/11/hello/', '/category/news/', '/author/alice/' ] ) ) . '</urlset>',
        ];
        $GLOBALS['url_ids'] = [ 'https://store.example.test/cart/' => 5, 'https://store.example.test/2026/11/hello/' => 30 ];
        $GLOBALS['post_types'] = [ 5 => 'page', 30 => 'post' ];
        foreach ( [ [ false, '' ], [ true, '' ], [ true, 'exclude' ], [ true, 'include' ] ] as [ $prefix, $mode ] ) {
            $GLOBALS['trp_default_prefix'] = $prefix;
            $GLOBALS['trp_extra'] = $prefix ? [ 'add-subdirectory-to-default-language' => 'yes', 'url-slugs' => [ 'zh_HK' => 'zh', 'en_US' => 'en' ] ] : [];
            $GLOBALS['trp_advanced'] = $mode === '' ? [] : [ 'translateable_content' => [ 'option' => $mode, 'paths' => "/shop/\n/about/" ] ];
            $requested = [];
            foreach ( [ '', '/en' ] as $context ) {
                $GLOBALS['home_prefix'] = $context;
                $GLOBALS['remote'] = [];
                YSCacheSitemaps::forget();
                Store::invalidateAll( $directory );
                Preload::run();
                $requested[] = array_values( array_unique( array_map( static fn ( array $request ): string => substr( $request[0], strlen( 'https://store.example.test' ) ), $GLOBALS['remote'] ) ) );
            }
            $label = ( $prefix ? 'default language in a subdirectory' : 'default language without a prefix' ) . ( $mode === '' ? '' : ', path rules: ' . $mode );
            expect_same( $requested[0], $requested[1], 'Preload the same pages when WP-Cron runs in a visit to /en/: ' . $label );
            expect_same( [ true, [] ], [ preg_grep( '~/author/alice/\\z~', $requested[0] ) !== [], preg_grep( '~/cart/|/2026/11/hello/~', $requested[0] ) ],
                'Keep private pages and unchecked groups out: ' . $label );
            expect_same( 'https://store.example.test/en/', home_url( '/' ), 'TranslatePress adds its language again after the run: ' . $label );
        }
        // sitemap 列出的是預設語言子目錄的網址（例如作者頁）：不翻譯的頁面也改排入沒有前綴的網址，子目錄的網址只會轉址。
        $GLOBALS['home_prefix'] = '';
        $GLOBALS['trp_advanced'] = [ 'translateable_content' => [ 'option' => 'exclude', 'paths' => '/author/alice/' ] ];
        $GLOBALS['sitemap_files']['https://store.example.test/all.xml'] = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . '<url><loc>https://store.example.test/zh/author/alice/</loc></url><url><loc>https://store.example.test/zh/author/bob/</loc></url></urlset>';
        YSCacheSitemaps::forget();
        expect_same( [ '/author/alice/', '/zh/author/bob/', '/en/author/bob/' ], array_values( preg_grep( '~/author/~', Preload::paths() ) ), 'List an untranslated page of the sitemap at its plain address' );
        $GLOBALS['trp_enabled'] = false;
        $GLOBALS['filters']['ys_cache_preload_paths'] = $fixedPaths;
        unset( $GLOBALS['home_prefix'], $GLOBALS['trp_default_prefix'], $GLOBALS['trp_extra'], $GLOBALS['trp_advanced'], $GLOBALS['url_ids'], $GLOBALS['post_types'],
            YSCache::$settings['preload_skip'], YSCache::$settings['preload_delay'] );
        $GLOBALS['sitemap_files'] = [];
        YSCacheSitemaps::forget();
        Store::invalidateAll( $directory );
        Preload::run();
        // WP-Cron 在語言網域執行（home_url() 是語言網域）：只處理已排入的路徑，整批預載留給網站本身網域的執行。
        $GLOBALS['remote'] = [];
        $GLOBALS['home_host'] = 'de.example.test';
        Store::invalidatePath( $directory, '/about/' );
        Preload::purgedPage( '/about/' );
        Preload::enqueueAll();
        Preload::persist();
        Preload::run();
        $state = Preload::readState( $directory );
        expect_same( [ [ 'https://store.example.test/about/', 'https://store.example.test/about/' ], true, 3 ], [ array_column( $GLOBALS['remote'], 0 ), $state['full'], $state['total'] ],
            'On a language domain, render the queued page on the site itself and keep the full preload for later' );
        // 語言網域存成 http://：host() 是空字串、active() 不成立，網站本身的提前快取卻照常運作（activeOnSite()）。同樣只處理佇列：
        // 以網站本身的主機（storeHost()）檢查新鮮度並送出請求，整批預載留給網站本身；不刪命令列「沒有 HTTPS」的提示，也不取消排程。
        $GLOBALS['remote'] = [];
        $GLOBALS['forgotten'] = [];
        $GLOBALS['scheduled']['ys_cache_preload'] = time();
        Store::invalidatePath( $directory, '/about/' );
        Preload::enqueuePaths( [ '/about/', '/' ] );
        Preload::persist();
        $GLOBALS['home_scheme'] = 'http';
        Preload::run();
        $state = Preload::readState( $directory );
        expect_same( [ [ 'https://store.example.test/about/', 'https://store.example.test/about/' ], [], true, 3, [], true ], [ array_column( $GLOBALS['remote'], 0 ),
            $state['pending'], $state['full'], $state['total'], $GLOBALS['forgotten'], isset( $GLOBALS['scheduled']['ys_cache_preload'] ) ],
            'On an http language domain, render only the stale queued page on the site host and keep the full preload, the command-line note and the schedule' );
        unset( $GLOBALS['home_host'] );
        // 網站位址是 http、網頁由代理提供 https（drop-in 是我們的），主機排程卻以 http:// 呼叫 wp-cron.php（wp-cron.php 已把
        // 這個週期事件排到一分鐘後）：不預載、不取消排程，改成立即到期，並記下「沒有 HTTPS」的提示。
        $GLOBALS['owned'] = true;
        $GLOBALS['remote'] = [];
        $GLOBALS['http_cron_notes'] = 0;
        $GLOBALS['scheduled']['ys_cache_preload'] = time() + 60;
        $_SERVER['REQUEST_URI'] = '/wp-cron.php';
        Preload::run();
        expect_same( [ [], 1, true, true, 3, [] ], [ $GLOBALS['remote'], $GLOBALS['http_cron_notes'], ( $GLOBALS['scheduled']['ys_cache_preload'] ?? PHP_INT_MAX ) <= time(),
            Preload::readState( $directory )['full'], Preload::readState( $directory )['total'], $GLOBALS['forgotten'] ],
            'A server cron job calling wp-cron.php over http on a proxied https site keeps the schedule due, records the HTTPS note and leaves the queue alone' );
        // 純 http 的訪客請求觸發的 WP-Cron 不記提示、清掉排程（下一個 https 請求由 maintainSchedule() 重新排入）：立即到期會讓
        // 每個純 http 請求都再觸發一次 WP-Cron。spawn_cron() 的回呼帶 doing_wp_cron；ALTERNATE_WP_CRON 在訪客請求裡直接執行，
        // 請求的不是 wp-cron.php。
        foreach ( [ '/wp-cron.php?doing_wp_cron=1765400000.1234567890123456789012' => 'WP-Cron spawned by a plain http request',
            '/sample-page/' => 'WP-Cron run inside a plain http visit (ALTERNATE_WP_CRON)' ] as $uri => $label ) {
            $_SERVER['REQUEST_URI'] = $uri;
            if ( str_contains( $uri, 'doing_wp_cron' ) ) {
                $_GET['doing_wp_cron'] = '1765400000.1234567890123456789012';
            }
            $GLOBALS['scheduled']['ys_cache_preload'] = time() + 60;
            Preload::run();
            expect_same( [ [], 1, false ], [ $GLOBALS['remote'], $GLOBALS['http_cron_notes'], isset( $GLOBALS['scheduled']['ys_cache_preload'] ) ],
                $label . ' clears the schedule without a note' );
            unset( $_GET['doing_wp_cron'] );
        }
        $_SERVER['REQUEST_URI'] = '/wp-cron.php';
        $GLOBALS['scheduled']['ys_cache_preload'] = time() + 60;
        $GLOBALS['owned'] = false;
        Preload::run();
        expect_same( [ 1, false ], [ $GLOBALS['http_cron_notes'], isset( $GLOBALS['scheduled']['ys_cache_preload'] ) ], 'An http-only site without the drop-in clears the schedule' );
        unset( $GLOBALS['home_scheme'], $GLOBALS['owned'] );
        $_SERVER['REQUEST_URI'] = '/shop/';
        $GLOBALS['scheduled']['ys_cache_preload'] = time();
        $GLOBALS['remote'] = [];
        Preload::run();
        expect_same( [ false, 3 ], [ Preload::readState( $directory )['full'], Preload::readState( $directory )['total'] ], 'Expand the full preload on the site itself' );
        expect_same( [ [ 'https', 600 ] ], $GLOBALS['forgotten'], 'Forget an old command-line note once web-triggered WP-Cron preloads the site itself' );
        // 中文網址：WordPress 固定網址是小寫百分比編碼，回送時被 HTTP 函式庫改成大寫；仍要寫入，並由預載確認完成。
        $GLOBALS['remote'] = [];
        $chinese = '/%e6%89%8b%e5%b7%a5%e7%9a%82/';
        Preload::enqueuePaths( [ '/%E6%89%8B%E5%B7%A5%E7%9A%82/' ] );
        Preload::persist();
        expect_same( [ $chinese ], array_keys( Preload::readState( $directory )['pending'] ), 'Queue the canonical path' );
        Preload::run();
        expect_same( 2, count( $GLOBALS['remote'] ), 'Render a Chinese page once per device' );
        expect_same( true, $fresh( $chinese, 'd' ) && $fresh( $chinese, 'm' ), 'Store the Chinese page where visitors and preload look for it' );
        expect_same( [ 0, '' ], [ Preload::status()['pending'], Preload::status()['last_error'] ], 'No "not cached" report for percent-encoded paths' );
        // YS CART 的 ?product= 商品：以「路徑?參數」排入，回送時帶著參數，寫入端依參數值存放，預載確認完成。
        $GLOBALS['remote'] = [];
        $productItem = '/store/?product=%e4%b8%8a%e5%b8%9d-2';
        Preload::enqueuePaths( [ '/store/?product=%E4%B8%8A%E5%B8%9D-2', '/store/?ys_ec_page=2&ys_ec_cat=soap' ] );
        Preload::persist();
        expect_same( [ $productItem ], array_keys( Preload::readState( $directory )['pending'] ), 'Queue the canonical product item and drop a noncanonical query' );
        Preload::run();
        expect_same( [ 'https://store.example.test' . $productItem, 'https://store.example.test' . $productItem ], array_column( $GLOBALS['remote'], 0 ), 'Request the product URL once per device' );
        $freshQuery = static fn ( string $device ): bool => $stored( '/store/', $device, 'product=%e4%b8%8a%e5%b8%9d-2' );
        expect_same( [ true, true, false ], [ $freshQuery( 'd' ), $freshQuery( 'm' ), $fresh( '/store/', 'd' ) ], 'Store the product variant, not the plain shop page' );
        expect_same( [ 0, '' ], [ Preload::status()['pending'], Preload::status()['last_error'] ], 'Product items finish without a "not cached" report' );
        // 清除一個路徑會讓它所有參數值的副本一起失效：整批預載記下的參數項目，同群組的一起重新排入。
        $GLOBALS['filters']['ys_cache_preload_paths'] = [ '/', '/store/', $productItem, '/other/?product=x' ];
        Preload::enqueueAll();
        Preload::persist();
        $GLOBALS['remote'] = [];
        Preload::run();
        expect_same( [ $productItem, '/other/?product=x' ], Preload::readState( $directory )['query_items'], 'Record the parameter items of the full preload list' );
        Store::invalidatePath( $directory, '/store/' );
        Preload::purgedPage( '/store/' );
        Preload::persist();
        expect_same( [ '/store/', $productItem ], array_keys( Preload::readState( $directory )['pending'] ), 'Queue the purged path with its parameter items, not other paths' );
        expect_same( [ '/store/' ], array_keys( Preload::withQueued( Preload::normalize( [ 'query_items' => [ '/store/?Bad=1', 'not a path', '/x/' ] ], time() ), [ '/store/' ], false )['pending'] ),
            'Ignore malformed or plain items in the stored list' );
        $GLOBALS['filters']['ys_cache_preload_paths'] = [ '/', '/about/', '/product/soap/' ];
        $GLOBALS['remote'] = [];
        $GLOBALS['uncacheable'] = [ '/product/soap/' ];
        Store::invalidatePath( $directory, '/product/soap/' );
        Preload::enqueuePaths( [ '/product/soap/' ] );
        Preload::persist();
        Preload::run();
        expect_same( '/product/soap/ (phone): HTTP 200, not cached', Preload::status()['last_error'], 'Report a page the writer refused' );
        $handle = fopen( $directory . '/preload-run.lock', 'c+b' );
        flock( $handle, LOCK_EX );
        $GLOBALS['remote'] = [];
        Preload::run();
        flock( $handle, LOCK_UN );
        fclose( $handle );
        expect_same( [], $GLOBALS['remote'], 'Skip while another preload run holds the lock' );
        YSCache::$settings['preload'] = false;
        $GLOBALS['scheduled']['ys_cache_preload'] = time();
        Preload::run();
        expect_same( false, isset( $GLOBALS['scheduled']['ys_cache_preload'] ), 'A disabled preload unschedules itself' );

        // PixelYourSite 在渲染時送出伺服器事件（有啟用中的像素開了伺服器 API，且未同時開兩個 Ajax 選項）：暫停預載並說明原因，佇列保留。
        // 免費版只定義 PYS_FREE_VERSION、沒有 PYS_VERSION，同樣要暫停。在這之前 PixelYourSite\PYS() 不存在（外掛沒有啟用），
        // 上面的預載照常執行，判斷也不能在函式不存在時呼叫它。
        YSCache::$settings['preload'] = true;
        $GLOBALS['uncacheable'] = [];
        define( 'PYS_FREE_VERSION', '11.4.7' );
        $pixel = static fn ( bool $enabled, bool $server ): object => new class( $enabled, $server ) {
            public function __construct( private bool $on, private bool $server ) {}

            public function enabled(): bool {
                return $this->on;
            }

            public function isServerApiEnabled(): bool {
                return $this->server;
            }
        };
        $GLOBALS['fixture_pys'] = new class {
            public function getOption( string $key ) {
                return $GLOBALS['pys_options'][ $key ] ?? null;
            }

            public function getRegisteredPixels() {
                return $GLOBALS['pys_pixels'];
            }
        };
        require __DIR__ . '/fixtures/pixelyoursite.php';
        $GLOBALS['pys_options'] = [ 'server_event_use_ajax' => true, 'server_static_event_use_ajax' => false ];
        // Pro 版 GA 的伺服器 API 只送訂單事件：排在前面也要略過，繼續看後面開了轉換 API 的 Meta。
        $GLOBALS['pys_pixels'] = [ 'ga' => $pixel( true, true ), 'facebook' => $pixel( true, true ) ];
        Store::invalidatePath( $directory, '/' );
        Preload::enqueuePaths( [ '/' ] );
        Preload::persist();
        $GLOBALS['remote'] = [];
        Preload::run();
        $status = Preload::status();
        // 佇列另有先前被寫入端拒絕、尚未用完嘗試次數的 /product/soap/。
        expect_same( [ [], 2 ], [ $GLOBALS['remote'], $status['pending'] ], 'Pause while PixelYourSite sends server events during renders' );
        expect_same( true, str_starts_with( $status['last_error'], 'Paused: PixelYourSite sends server events while rendering' ), 'Explain the pause' );
        expect_same( [ 'reason' => 'pixelyoursite' ], $status['last_failure'], 'Record the pause for the translated explanation' );
        // 舊版寫下的暫停只有英文說明：下一次暫停補上欄位，設定頁就能顯示翻譯後的說明。
        $saved = json_decode( (string) file_get_contents( $directory . '/preload.json' ), true );
        unset( $saved['last_failure'] );
        file_put_contents( $directory . '/preload.json', json_encode( $saved ) );
        expect_same( null, Preload::status()['last_failure'], 'A pause written by an older version has no failure record' );
        Preload::run();
        expect_same( [ [], [ 'reason' => 'pixelyoursite' ] ], [ $GLOBALS['remote'], Preload::status()['last_failure'] ], 'The next paused run adds the failure record' );
        $GLOBALS['pys_options']['server_static_event_use_ajax'] = true;
        Preload::run();
        expect_same( [ 'https://store.example.test/', 'https://store.example.test/', 'https://store.example.test/product/soap/', 'https://store.example.test/product/soap/' ],
            array_column( $GLOBALS['remote'], 0 ), 'Resume once both Ajax options are on, purged page first' );
        expect_same( [ 0, '', null ], [ Preload::status()['pending'], Preload::status()['last_error'], Preload::status()['last_failure'] ], 'Clear the pause message after a clean run' );
        // 沒有啟用中的像素開伺服器 API（沒填存取權杖的 Meta、只送訂單事件的 Pro 版 GA、沒有伺服器 API 的 GTM、停用的 TikTok）：
        // 有 Ajax 選項沒開也不會在渲染時送出伺服器事件，照常預載。
        $GLOBALS['pys_options']['server_static_event_use_ajax'] = false;
        $GLOBALS['pys_pixels'] = [ 'facebook' => $pixel( true, false ), 'ga' => $pixel( true, true ), 'gtm' => new class {}, 'tiktok' => $pixel( false, true ) ];
        $GLOBALS['remote'] = [];
        Store::invalidatePath( $directory, '/' );
        Preload::enqueuePaths( [ '/' ] );
        Preload::persist();
        Preload::run();
        expect_same( [ [ 'https://store.example.test/', 'https://store.example.test/' ], 0, '', null ],
            [ array_column( $GLOBALS['remote'], 0 ), Preload::status()['pending'], Preload::status()['last_error'], Preload::status()['last_failure'] ],
            'Preload while no enabled pixel has a server API' );
        // 「Pixel IDs」總開關關閉時，前台只註冊 GTM，不送任何伺服器事件。ALTERNATE_WP_CRON 在後台頁面的 GET 裡執行 WP-Cron 時
        // PixelYourSite 仍註冊所有像素（is_admin() 為真），所以要自己套用總開關，照常預載。值與 PixelYourSite 的判斷相同，以真假值看待。
        $GLOBALS['pys_pixels'] = [ 'facebook' => $pixel( true, true ), 'gtm' => new class {} ];
        foreach ( [ false, '0' ] as $off ) {
            $GLOBALS['pys_options']['enable_all_tracking_ids'] = $off;
            $GLOBALS['remote'] = [];
            Store::invalidatePath( $directory, '/' );
            Preload::enqueuePaths( [ '/' ] );
            Preload::persist();
            Preload::run();
            expect_same( [ [ 'https://store.example.test/', 'https://store.example.test/' ], 0, null ],
                [ array_column( $GLOBALS['remote'], 0 ), Preload::status()['pending'], Preload::status()['last_failure'] ],
                'Preload while the PixelYourSite master switch is off, even with every pixel registered' );
        }
        // 總開關開著時，同一份像素清單照樣暫停。
        $GLOBALS['pys_options']['enable_all_tracking_ids'] = true;
        $GLOBALS['remote'] = [];
        Store::invalidatePath( $directory, '/' );
        Preload::enqueuePaths( [ '/' ] );
        Preload::persist();
        Preload::run();
        expect_same( [ [], 1, [ 'reason' => 'pixelyoursite' ] ], [ $GLOBALS['remote'], Preload::status()['pending'], Preload::status()['last_failure'] ],
            'Pause with the same pixels while the master switch is on' );
        $GLOBALS['pys_options']['server_static_event_use_ajax'] = true;
        Preload::run();
        // 總開關關閉時前台仍註冊 GTM：它若開了伺服器 API（目前的版本都沒有），照樣算在內。
        $GLOBALS['pys_options']['server_static_event_use_ajax'] = false;
        $GLOBALS['pys_options']['enable_all_tracking_ids'] = false;
        $GLOBALS['pys_pixels'] = [ 'facebook' => $pixel( true, false ), 'gtm' => $pixel( true, true ) ];
        $GLOBALS['remote'] = [];
        Store::invalidatePath( $directory, '/' );
        Preload::enqueuePaths( [ '/' ] );
        Preload::persist();
        Preload::run();
        expect_same( [ [], 1, [ 'reason' => 'pixelyoursite' ] ], [ $GLOBALS['remote'], Preload::status()['pending'], Preload::status()['last_failure'] ],
            'Count GTM, which stays registered with the master switch off, when it has a server API' );
        unset( $GLOBALS['pys_options']['enable_all_tracking_ids'] );
        $GLOBALS['pys_options']['server_static_event_use_ajax'] = true;
        Preload::run();
        $GLOBALS['pys_options']['server_static_event_use_ajax'] = false;
        // 讀不到像素清單時保守暫停：沒有 getRegisteredPixels() 的版本，或傳回的不是清單。
        $withPixels = $GLOBALS['fixture_pys'];
        $GLOBALS['fixture_pys'] = new class {
            public function getOption( string $key ) {
                return $GLOBALS['pys_options'][ $key ] ?? null;
            }
        };
        $GLOBALS['remote'] = [];
        Store::invalidatePath( $directory, '/' );
        Preload::enqueuePaths( [ '/' ] );
        Preload::persist();
        Preload::run();
        expect_same( [ [], 1, [ 'reason' => 'pixelyoursite' ] ], [ $GLOBALS['remote'], Preload::status()['pending'], Preload::status()['last_failure'] ],
            'Pause when PixelYourSite cannot list its pixels' );
        $GLOBALS['fixture_pys'] = $withPixels;
        $GLOBALS['pys_pixels'] = null;
        $GLOBALS['pys_options']['server_static_event_use_ajax'] = true;
        Preload::run();
        $GLOBALS['remote'] = [];
        Store::invalidatePath( $directory, '/' );
        Preload::enqueuePaths( [ '/' ] );
        Preload::persist();
        $GLOBALS['pys_options']['server_static_event_use_ajax'] = false;
        Preload::run();
        expect_same( [ [], 1, [ 'reason' => 'pixelyoursite' ] ], [ $GLOBALS['remote'], Preload::status()['pending'], Preload::status()['last_failure'] ],
            'Pause when the pixel list is not a list' );
        $GLOBALS['pys_options']['server_static_event_use_ajax'] = true;
        Preload::run();

        // 主機安全政策改變後，讀取器拒送舊副本：預載把它們當成過期，依新政策重新產生，而不是等到快過期。
        $GLOBALS['remote'] = [];
        $GLOBALS['policy_digest'] = str_repeat( 'b', 64 );
        Preload::enqueuePaths( [ '/about/' ] );
        Preload::persist();
        Preload::run();
        expect_same( [ 'https://store.example.test/about/', 'https://store.example.test/about/' ], array_column( $GLOBALS['remote'], 0 ), 'Re-render copies written under another security policy' );
        expect_same( true, Store::cached( $directory, $host, '/about/', $variant( 'd' ), $GLOBALS['policy_digest'] ), 'Store the page under the current policy' );
        $GLOBALS['policy_digest'] = '';

        // 頁面裡的 nonce 讓這一頁只能存 50 分鐘（網站的壽命是 10 小時）：下一次整批預載時它仍然新鮮，不重送、也不算無法快取。
        $GLOBALS['page_ttl'] = [ '/form/' => 3000 ];
        foreach ( [ 2, 0 ] as $requests ) {
            $GLOBALS['remote'] = [];
            Preload::enqueuePaths( [ '/form/' ] );
            Preload::persist();
            Preload::run();
            expect_same( [ $requests, 0, '' ], [ count( $GLOBALS['remote'] ), Preload::status()['pending'], Preload::status()['last_error'] ],
                'Do not render a page with a shorter lifetime again while its copy is fresh' );
        }
        unset( $GLOBALS['page_ttl'] );

        // 排程是否有被觸發：快取命中不會啟動 WP-Cron，停用 WP-Cron 的網站要由主機排程呼叫 wp-cron.php。
        $GLOBALS['scheduled']['ys_cache_preload'] = 1000;
        expect_same( [ 'next' => 1000, 'overdue' => 0, 'cron_disabled' => false ], Preload::schedule( 1600 ), 'A run due ten minutes ago is not overdue yet' );
        expect_same( 3000, Preload::schedule( 4000 )['overdue'], 'Report how long the preload has been waiting for WP-Cron' );
        unset( $GLOBALS['scheduled']['ys_cache_preload'] );
        expect_same( [ 'next' => null, 'overdue' => 0, 'cron_disabled' => false ], Preload::schedule( 4000 ), 'Nothing is overdue without a schedule' );
        define( 'DISABLE_WP_CRON', true );
        expect_same( true, Preload::schedule( 4000 )['cron_disabled'], 'Report that WP-Cron is disabled on the site' );
        // 停用 WP-Cron 的網站只有主機排程會呼叫 wp-cron.php：帶 doing_wp_cron（常見的 wget …/wp-cron.php?doing_wp_cron=…）也記下提示。
        $GLOBALS['home_scheme'] = 'http';
        $GLOBALS['owned'] = true;
        $GLOBALS['http_cron_notes'] = 0;
        $_GET['doing_wp_cron'] = '1765400000';
        $_SERVER['REQUEST_URI'] = '/wp-cron.php?doing_wp_cron=1765400000';
        $GLOBALS['scheduled']['ys_cache_preload'] = time() + 60;
        Preload::run();
        expect_same( [ 1, true ], [ $GLOBALS['http_cron_notes'], ( $GLOBALS['scheduled']['ys_cache_preload'] ?? PHP_INT_MAX ) <= time() ],
            'With WP-Cron disabled, an http call to wp-cron.php is the server cron job even with doing_wp_cron' );
        unset( $GLOBALS['home_scheme'], $GLOBALS['owned'], $_GET['doing_wp_cron'] );
        $_SERVER['REQUEST_URI'] = '/shop/';

        // 清單滿 2,000 個、sitemap 的其他頁面沒有全部排入：整批預載記下實際排入與可排入的頁數，設定頁據此說明。
        YSCacheSitemaps::forget();
        $GLOBALS['transients'][ YSCacheSitemaps::TRANSIENT ] = [ 'host' => 'store.example.test', 'at' => time(), 'sitemaps' => [ 'https://store.example.test/sitemap.xml' ],
            'pages' => [ '/events/a/', '/events/b/', '/events/c/' ], 'error' => '' ];
        $GLOBALS['filters']['ys_cache_preload_paths'] = array_merge( [ '/events/a/' ], array_map( static fn ( int $i ): string => '/post-' . $i . '/', range( 1, 1999 ) ) );
        // 只看整批預載開始時記下的數字：這一輪渲染 1 頁就停，不必跑滿 40 秒。
        YSCache::$settings['preload_pages'] = 1;
        Preload::enqueueAll();
        Preload::persist();
        Preload::run();
        expect_same( [ 'included' => 1, 'available' => 3 ], Preload::status()['sitemap'], 'Record how many sitemap pages fit in the full preload list' );
        YSCacheSitemaps::forget();
        unset( $GLOBALS['filters']['ys_cache_preload_paths'], YSCache::$settings['preload_pages'] );

        // 0.2.0-beta.9：預載依回應時間自動調速（WP Rocket 的負載保護）。平均回應時間是指數移動平均（0.7 × 舊 + 0.3 × 新，同 WP Rocket），
        // 每輪頁數照 WP Rocket 的 round(-5 × 平均 + 55)（5 到 45 頁）換算成設定頁數的比例：平均 2 秒以下照設定，越慢越少，最少 5 頁；
        // 設定少於 5 頁時照設定，沒有限制（PHP_INT_MAX，測試與命令列直接呼叫）時不換算。
        foreach ( [ [ 45, null, 45 ], [ 45, 0.0, 45 ], [ 45, 2.0, 45 ], [ 45, 5.0, 30 ], [ 45, 8.0, 15 ], [ 45, 10.0, 5 ], [ 45, 20.0, 5 ],
            [ 200, 5.0, 133 ], [ 200, 20.0, 22 ], [ 3, 20.0, 3 ], [ 1, 5.0, 1 ], [ PHP_INT_MAX, 20.0, PHP_INT_MAX ] ] as [ $max, $pace, $expected ] ) {
            expect_same( $expected, Preload::pagesFor( $max, $pace ), 'Pages per run for ' . $max . ' at ' . var_export( $pace, true ) . ' seconds' );
        }
        expect_same( [ 2.0, 5.0, 0.1, 0.001, 120.0 ], [ Preload::pace( null, 2.0 ), Preload::pace( 2.0, 12.0 ), Preload::pace( null, 0.1 ), Preload::pace( null, 0.0 ), Preload::pace( null, 500.0 ) ],
            'Average response times like WP Rocket' );
        foreach ( [ 'x', -1, 0, 121, [ 1 ] ] as $bad ) {
            expect_same( null, Preload::normalize( [ 'pace' => $bad ], time() )['pace'], 'Ignore an invalid average: ' . var_export( $bad, true ) );
        }
        expect_same( 3.25, Preload::normalize( [ 'pace' => 3.25 ], time() )['pace'], 'Keep a valid average' );
        // 每個送出的預載請求都併入平均回應時間，記在佇列檔；status() 讀得到（設定頁、WP-CLI）。
        $calls = [];
        $reset( [ '/pace-a/', '/pace-b/' ] );
        $timed = static function ( string $path, string $device ) use ( &$calls, $store ): array {
            $calls[] = $path . ' ' . $device;
            $store( $path, $device );
            return [ 'status' => 200, 'error' => '', 'seconds' => 1.0 ];
        };
        Preload::process( $directory, $timed, $fresh, 40.0 );
        expect_same( [ 4, 1.0, 1.0 ], [ count( $calls ), Preload::readState( $directory )['pace'], Preload::status()['pace'] ], 'Record the average response time' );
        // 上一輪平均 10 秒：這一輪只處理 5 頁（設定 45 頁）。超過 5 分鐘沒有執行就重新量（WP Rocket 的平均存在 5 分鐘的暫存裡）。
        $slowRun = static function ( string $prefix, int $ago ) use ( &$calls, $reset, $directory, $fetch, $fresh ): array {
            $calls = [];
            $reset( array_map( static fn ( int $i ): string => '/' . $prefix . '-' . $i . '/', range( 1, 8 ) ) );
            $state = Preload::readState( $directory );
            $state['pace'] = 10.0;
            $state['last_run'] = time() - $ago;
            file_put_contents( $directory . '/preload.json', json_encode( $state ) );
            return Preload::process( $directory, $fetch, $fresh, 40.0, 45 );
        };
        $summary = $slowRun( 'slow', 60 );
        expect_same( [ 10, 'limit' ], [ count( $calls ), $summary['stopped'] ], 'Render only 5 pages right after a slow run' );
        $summary = $slowRun( 'later', 301 );
        expect_same( [ 16, '' ], [ count( $calls ), $summary['stopped'] ], 'Measure again when the last run is more than 5 minutes old' );
        // 狀態只帶出 5 分鐘內的平均：更舊的下一輪不會再用，設定頁也不說「正在放慢」。
        $paceShown = [];
        foreach ( [ 60, 301 ] as $ago ) {
            $state = Preload::readState( $directory );
            $state['pace'] = 10.0;
            $state['last_run'] = time() - $ago;
            file_put_contents( $directory . '/preload.json', json_encode( $state ) );
            $paceShown[] = Preload::status()['pace'];
        }
        expect_same( [ 10.0, null ], $paceShown, 'Report the average response time only while preload still uses it' );
        // 記憶體用到 memory_limit 的 90%（同 Action Scheduler）：送出下一個請求前結束這一輪，佇列留著。
        $calls = [];
        $reset( [ '/memory-a/', '/memory-b/' ] );
        $summary = Preload::process( $directory, $fetch, $fresh, 40.0, 45, 0.0, null, null, static fn (): bool => true );
        expect_same( [ [], 'memory', [ '/memory-a/', '/memory-b/' ] ], [ $calls, $summary['stopped'], array_keys( Preload::readState( $directory )['pending'] ) ],
            'Stop before the next request when memory is nearly used up' );
        Preload::process( $directory, $fetch, $fresh, 40.0, 45, 0.0, null, null, static fn (): bool => false );
        expect_same( [ '/memory-a/ d', '/memory-a/ m', '/memory-b/ d', '/memory-b/ m' ], $calls, 'Preload normally with memory to spare' );
        foreach ( [ [ '256M', 268435456 ], [ '1G', 1073741824 ], [ '512k', 524288 ], [ '134217728', 134217728 ], [ '-1', -1 ], [ '', -1 ], [ 'abc', -1 ] ] as [ $limit, $bytes ] ) {
            expect_same( $bytes, Preload::memoryBytes( $limit ), 'Read the memory limit ' . var_export( $limit, true ) );
        }

        // 0.2.0-beta.9：訪客的渲染寫入快取時記下網址（WP Rocket 把訪客產生快取的網址加進預載清單，一個月沒人看就刪），預載時整理進佇列檔，
        // 整批預載排在清單後面；30 天沒有再寫入就淘汰，最多 1,000 個。命中不執行 PHP，所以只在寫入快取時記，命中沒有成本。
        $seenLog = $directory . '/preload-seen.log';
        @unlink( $seenLog );
        // 這個測試程序先前模擬過預載請求（isPreloadRequest() 每個請求只判斷一次）：這裡改回訪客的請求，最後還原。
        $preloadRequest = new ReflectionProperty( Preload::class, 'preloadRequest' );
        $wasPreload = $preloadRequest->getValue();
        $preloadRequest->setValue( null, false );
        Preload::seen( '/blog/page/2/' );
        Preload::seen( '/store/', 'product=12' );
        Preload::seen( 'not a path' );
        Preload::seen( '/blog/page/2/' );
        $log = (string) file_get_contents( $seenLog );
        expect_same( [ 3, true, true ], [ substr_count( $log, "\n" ), str_contains( $log, "\t/blog/page/2/\n" ), str_contains( $log, "\t/store/?product=12\n" ) ],
            'Append one line per stored visitor render, keeping a separately cached query value' );
        $preloadRequest->setValue( null, true );
        Preload::seen( '/rendered-by-preload/' );
        $preloadRequest->setValue( null, false );
        YSCache::$settings['preload'] = false;
        Preload::seen( '/preload-off/' );
        YSCache::$settings['preload'] = true;
        $log = (string) file_get_contents( $seenLog );
        expect_same( [ false, false ], [ str_contains( $log, '/rendered-by-preload/' ), str_contains( $log, '/preload-off/' ) ],
            'Do not record preload renders, or anything while preloading is off' );
        file_put_contents( $seenLog, str_repeat( 'x', 262144 ) );
        Preload::seen( '/too-late/' );
        $preloadRequest->setValue( null, $wasPreload );
        clearstatcache();
        expect_same( 262144, filesize( $seenLog ), 'Stop appending once the log reaches 256 KB' );
        // 整理：合併進佇列檔（同一網址取最近一次），最新的排前面；30 天前的、格式不對的、未來的時間都丟掉，之後清空紀錄檔（保留檔案本身，
        // 擁有者不變：命令列以其他使用者執行時，網頁仍能附加）。
        $now = time();
        file_put_contents( $seenLog, implode( '', [ ( $now - 100 ) . "\t/blog/page/2/\n", ( $now - 50 ) . "\t/blog/page/2/\n", ( $now - 31 * 86400 ) . "\t/old/\n",
            "garbage\n", ( $now - 10 ) . "\tnot-a-path\n", ( $now - 5 ) . "\t/store/?product=12\n", ( $now + 3600 ) . "\t/future/\n" ] ) );
        $reset( [] );
        $state = Preload::readState( $directory );
        $state['seen'] = [ '/kept/' => $now - 86400, '/expired/' => $now - 31 * 86400 ];
        file_put_contents( $directory . '/preload.json', json_encode( $state ) );
        Preload::absorbSeen( $directory, $now );
        expect_same( [ '/store/?product=12' => $now - 5, '/blog/page/2/' => $now - 50, '/kept/' => $now - 86400 ], Preload::readState( $directory )['seen'],
            'Merge the log into the queue file, newest first, dropping stale and invalid lines' );
        clearstatcache();
        expect_same( [ true, 0 ], [ is_file( $seenLog ), filesize( $seenLog ) ], 'Empty the log after merging it, keeping the file' );
        $lines = '';
        foreach ( range( 1, 1005 ) as $i ) {
            $lines .= ( $now - 2000 + $i ) . "\t/many-" . $i . "/\n";
        }
        file_put_contents( $seenLog, $lines );
        Preload::absorbSeen( $directory, $now );
        $seen = Preload::readState( $directory )['seen'];
        expect_same( [ 1000, true, true, false, false ], [ count( $seen ), isset( $seen['/many-1005/'] ), isset( $seen['/store/?product=12'] ), isset( $seen['/many-7/'] ), isset( $seen['/kept/'] ) ],
            'Keep the 1,000 most recently stored addresses' );
        expect_same( 1000, Preload::status()['seen'], 'Report how many visited addresses preload knows' );
        $recent = time() - 100;
        expect_same( [ [], [ '/x/' => $recent ] ], [ Preload::normalize( [ 'seen' => 'bad' ], time() )['seen'],
            Preload::normalize( [ 'seen' => [ '/x/' => $recent, 'bad' => 6, '/y/' => 'z', '/z/' => time() + 3600, '/old/' => time() - 2592000 - 10 ] ], time() )['seen'] ],
            'Keep only valid visited addresses, not ones last visited more than 30 days ago' );
        // 整批預載接在清單後面的學到的網址自己也只取 30 天內的：讀取狀態之後才跨過 30 天的不混進來。
        $visited = new ReflectionMethod( Preload::class, 'visited' );
        expect_same( [ '/fresh-visit/' ], $visited->invoke( null, [ '/fresh-visit/' => time() - 100, '/stale-visit/' => time() - 2592000 - 1 ], [], [], 'store.example.test', '', time() ),
            'Append only addresses visited in the last 30 days to a full preload' );
        // 預載拿到轉址或不存在：從學到的網址裡刪掉（WP Rocket 遇到 404 刪列），不再排入整批預載。
        $calls = [];
        $reset( [ '/redirect/' ] );
        $state = Preload::readState( $directory );
        $state['seen'] = [ '/redirect/' => $now, '/kept/' => $now ];
        file_put_contents( $directory . '/preload.json', json_encode( $state ) );
        Preload::process( $directory, $fetch, $fresh, 40.0 );
        expect_same( [ '/kept/' => $now ], Preload::readState( $directory )['seen'], 'Forget an address that now redirects' );
        // 整批預載：清單後面接上學到的網址（已在清單裡、符合排除規則或「不要快取這個頁面」的不接）；覆蓋率也算它們。
        @unlink( $directory . '/preload.json' );
        Store::invalidateAll( $directory );
        $GLOBALS['doing_cron'] = true;
        $GLOBALS['filters']['ys_cache_preload_paths'] = [ '/', '/about/' ];
        $state = Preload::readState( $directory );
        $state['seen'] = [ '/visited/' => $now - 10, '/about/' => $now - 20, '/no-cache/' => $now - 30, '/never/' => $now - 40 ];
        file_put_contents( $directory . '/preload.json', json_encode( $state ) );
        YSCache::$settings['exclude_paths'] = '/no-cache/';
        // 「不要快取這個頁面」：每次整批預載查一次有這個 meta 的已發布文章。
        $GLOBALS['fixture_posts']['any'] = [ (object) [ 'ID' => 77 ] ];
        $GLOBALS['permalinks'][77] = 'https://store.example.test/never/';
        $GLOBALS['remote'] = [];
        Preload::enqueueAll();
        Preload::persist();
        Preload::run();
        expect_same( [ 'https://store.example.test/', 'https://store.example.test/', 'https://store.example.test/about/', 'https://store.example.test/about/',
            'https://store.example.test/visited/', 'https://store.example.test/visited/' ], array_column( $GLOBALS['remote'], 0 ),
            'Preload visited addresses after the listed pages, skipping excluded and never-cached ones' );
        $query = $GLOBALS['post_queries']['any'] ?? [];
        expect_same( [ '_ys_cache_never_cache', '1', 'ids' ], [ $query['meta_key'] ?? null, $query['meta_value'] ?? null, $query['fields'] ?? null ],
            'Look up never-cached posts by their meta' );
        $status = Preload::status();
        expect_same( [ 3, 3 ], [ $status['total'], $status['coverage']['paths'] ?? null ], 'Count visited addresses in the full list and the coverage' );
        $GLOBALS['filters']['ys_cache_preload_paths'] = [ '/', '/about/', '/never/' ];
        expect_same( [ '/', '/about/' ], Preload::paths(), 'Leave never-cached posts out of the preload list' );
        // 與文章編輯畫面的方塊相同：公開、可瀏覽的內容類型，不含附件（'any' 會漏掉 exclude_from_search 的公開類型）。
        expect_same( [ 'post', 'page', 'product', 'portfolio', 'ct_content_block', 'bricks_template' ], $query['post_type'] ?? null, 'Look up never-cached posts of every public viewable post type' );
        // TranslatePress：同一篇文章的各語言網址也不排入；「預設語言也使用子目錄」時原網址只會轉址，各語言的網址也一起排除。
        $neverCache = new ReflectionProperty( Preload::class, 'neverCache' );
        $GLOBALS['trp_enabled'] = true;
        $GLOBALS['filters']['ys_cache_preload_paths'] = [ '/', '/en/', '/never/', '/en/never/' ];
        $neverCache->setValue( null, null );
        expect_same( [ '/', '/en/' ], Preload::paths(), 'Leave the translations of a never-cached post out of the preload list' );
        $GLOBALS['trp_default_prefix'] = true;
        $GLOBALS['filters']['ys_cache_preload_paths'] = [ '/zh/', '/en/', '/zh/never/', '/en/never/' ];
        $neverCache->setValue( null, null );
        expect_same( [ '/zh/', '/en/' ], Preload::paths(), 'Leave out every language address of a never-cached post when the default language has its own folder' );
        unset( $GLOBALS['trp_enabled'], $GLOBALS['trp_default_prefix'] );
        $neverCache->setValue( null, null );
        YSCache::$settings['exclude_paths'] = '';
        unset( $GLOBALS['filters']['ys_cache_preload_paths'], $GLOBALS['fixture_posts']['any'], $GLOBALS['permalinks'][77] );

        // 0.2.0-beta.9：排入就開始（FlyingPress 排入即派送）。這次請求排入了預載，寫入佇列之後要求派送一次開始的請求；
        // 沒有排入就不派送（YSCacheCatchUp::kick() 再判斷是不是已登入的使用者、30 秒內有沒有派送過）。
        YSCacheCatchUp::$kicks = 0;
        Preload::enqueuePaths( [ '/kick-a/' ] );
        Preload::persist();
        expect_same( 1, YSCacheCatchUp::$kicks, 'Ask to start preloading once something is queued' );
        Preload::persist();
        expect_same( 1, YSCacheCatchUp::$kicks, 'Nothing queued, nothing to start' );
        YSCache::$settings['preload'] = false;
        Preload::enqueuePaths( [ '/kick-b/' ] );
        Preload::persist();
        YSCache::$settings['preload'] = true;
        expect_same( 1, YSCacheCatchUp::$kicks, 'Nothing is written or started while preloading is off' );

        // 接力（FlyingPress 自我接力）：WP-Cron 跟不上、這一輪正常用完時間或頁數、還有工作、連續接力未滿 120 輪。平均 10 秒以內都接力。
        $now = time();
        $relayState = static fn ( array $data ): array => Preload::normalize( $data + [ 'pending' => [ '/x/' => 1 ], 'cron_at' => $now - 900, 'cron_starts' => 1 ], $now );
        foreach ( [
            [ [], 'budget', true, 'WP-Cron runs every 15 minutes' ],
            [ [], 'limit', true, 'The page limit was reached' ],
            [ [ 'cron_at' => $now - 60, 'cron_starts' => 3 ], 'budget', false, 'WP-Cron runs every minute' ],
            [ [ 'cron_at' => $now - 150, 'cron_starts' => 3 ], 'budget', false, 'WP-Cron runs every 150 seconds' ],
            [ [ 'cron_at' => $now - 151, 'cron_starts' => 3 ], 'budget', true, 'WP-Cron stopped running' ],
            [ [ 'cron_at' => $now - 30, 'cron_starts' => 1 ], 'budget', true, 'Only one WP-Cron run seen so far' ],
            [ [ 'cron_at' => $now - 30, 'cron_starts' => 2 ], 'budget', true, 'Two WP-Cron runs close together' ],
            [ [ 'cron_at' => 0, 'cron_starts' => 0 ], 'budget', true, 'WP-Cron never started preload' ],
            [ [], 'error', false, 'A server error ends the chain' ],
            [ [], 'slow', false, 'Slow responses end the chain' ],
            [ [], 'memory', false, 'Low memory ends the chain' ],
            [ [], '', false, 'Everything left is waiting for a retry' ],
            [ [ 'pace' => 2.5 ], 'budget', true, 'Pages take 2.5 seconds' ],
            [ [ 'pace' => 10.0 ], 'limit', true, 'Pages take 10 seconds' ],
            [ [ 'pace' => 10.1 ], 'budget', false, 'Pages take more than 10 seconds' ],
            [ [ 'relays' => 120 ], 'budget', false, '120 relays in a row' ],
            [ [ 'relays' => 119 ], 'budget', true, '119 relays in a row' ],
            [ [ 'pending' => [] ], 'budget', false, 'Nothing left to do' ],
        ] as [ $data, $stopped, $expected, $label ] ) {
            expect_same( $expected, Preload::shouldRelay( $relayState( $data ), [ 'stopped' => $stopped ], $now ), 'Relay: ' . $label );
        }
        expect_same( [ 0, 0, 3, 0, 120 ], [ Preload::normalize( [ 'cron_at' => 'x' ], $now )['cron_at'], Preload::normalize( [ 'cron_starts' => -5 ], $now )['cron_starts'],
            Preload::normalize( [ 'cron_starts' => 99 ], $now )['cron_starts'], Preload::normalize( [], $now )['relays'], Preload::normalize( [ 'relays' => 500 ], $now )['relays'] ], 'Keep only valid WP-Cron timing and relay counts' );
        // 實際執行：WP-Cron 每 15 分鐘才跑一次時，WP-Cron 開始的一輪用完頁數就接力，迴路請求開始的下一輪也接力；
        // WP-Cron 恢復每分鐘執行後不再接力，連續接力的輪數歸零。
        @unlink( $directory . '/preload.json' );
        Store::invalidateAll( $directory );
        $GLOBALS['doing_cron'] = true;
        $GLOBALS['filters']['ys_cache_preload_paths'] = array_map( static fn ( int $i ): string => '/relay-' . $i . '/', range( 1, 8 ) );
        YSCache::$settings['preload_pages'] = 2;
        YSCache::$settings['preload_delay'] = 0;
        $state = Preload::readState( $directory );
        $state['cron_at'] = $now - 900;
        file_put_contents( $directory . '/preload.json', json_encode( $state ) );
        YSCacheCatchUp::$relays = 0;
        $GLOBALS['remote'] = [];
        Preload::run();
        $state = Preload::readState( $directory );
        expect_same( [ 4, 1, 1, true ], [ count( $GLOBALS['remote'] ), YSCacheCatchUp::$relays, $state['relays'], $state['cron_starts'] === 1 ],
            'A WP-Cron run that used up its pages relays when WP-Cron runs every 15 minutes' );
        expect_same( true, abs( $state['cron_at'] - time() ) <= 2, 'Record when WP-Cron started preload' );
        // 迴路請求開始的一輪（開始預載的端點、補作業）拿到鎖後再確認間隔：上一輪開始不到一分鐘就不跑。
        Preload::startedByLoopback();
        Preload::run();
        expect_same( [ 4, 1 ], [ count( $GLOBALS['remote'] ), YSCacheCatchUp::$relays ], 'A loopback run within a minute of the previous run start renders nothing' );
        $state = Preload::readState( $directory );
        $state['run_at'] = time() - 61;
        file_put_contents( $directory . '/preload.json', json_encode( $state ) );
        Preload::startedByLoopback();
        Preload::run();
        $state = Preload::readState( $directory );
        expect_same( [ 8, 2, 2 ], [ count( $GLOBALS['remote'] ), YSCacheCatchUp::$relays, $state['relays'] ], 'The relayed run relays again' );
        // 兩次 WP-Cron 剛好靠得很近不算跟得上（部署時手動執行 wp cron event run，前後正好有主機排程；訪客觸發的 WP-Cron 落在主機排程
        // 旁邊）：不接力的話，佇列要停到下一次主機排程，可能是 15 分鐘或 1 小時。連續三次都在 150 秒內才交給 WP-Cron。
        $noteCron = new ReflectionMethod( Preload::class, 'noteCron' );
        $starts = static function ( int $before, int $gap ) use ( $noteCron, $directory, $now ): int {
            $state = Preload::readState( $directory );
            $state['cron_at'] = $gap === 0 ? 0 : $now - $gap;
            $state['cron_starts'] = $before;
            file_put_contents( $directory . '/preload.json', json_encode( $state ) );
            $noteCron->invoke( null, $directory, $now );
            return Preload::readState( $directory )['cron_starts'];
        };
        expect_same( [ 1, 2, 3, 3, 1, 3 ], [ $starts( 0, 0 ), $starts( 1, 115 ), $starts( 2, 150 ), $starts( 3, 60 ), $starts( 3, 151 ), $starts( 3, 29 ) ],
            'Count WP-Cron runs in a row: at most 150 seconds apart, repeats within 30 seconds left out, up to three' );
        $GLOBALS['remote'] = [];
        YSCacheCatchUp::$relays = 0;
        $state = Preload::readState( $directory );
        $state['cron_at'] = time() - 115;
        $state['cron_starts'] = 1;
        file_put_contents( $directory . '/preload.json', json_encode( $state ) );
        Preload::run();
        $state = Preload::readState( $directory );
        expect_same( [ 4, 1, 1, 2 ], [ count( $GLOBALS['remote'] ), YSCacheCatchUp::$relays, $state['relays'], $state['cron_starts'] ],
            'A manual WP-Cron run next to the server cron job still relays' );
        Preload::enqueuePaths( array_map( static fn ( int $i ): string => '/relay-again-' . $i . '/', range( 1, 8 ) ) );
        Preload::persist();
        $GLOBALS['remote'] = [];
        YSCacheCatchUp::$relays = 0;
        $state = Preload::readState( $directory );
        $state['cron_at'] = time() - 60;
        file_put_contents( $directory . '/preload.json', json_encode( $state ) );
        Preload::run();
        $state = Preload::readState( $directory );
        expect_same( [ 4, 0, 0, 3 ], [ count( $GLOBALS['remote'] ), YSCacheCatchUp::$relays, $state['relays'], $state['cron_starts'] ],
            'Leave the next run to WP-Cron once it runs every minute' );

        // 慢的伺服器：每一輪照樣用滿 40 秒，不論由誰開始。一次只送一個請求，頁面越慢，同樣的時間本來就做得越少；時間再減，慢的網站
        // 清空後要好幾小時才補得滿（0.2.0-beta.13：平均 4.5 秒、424 頁的網站每分鐘只做 2 頁）。
        YSCache::$settings['preload_pages'] = 45;
        $round = static function ( bool $loopback, float $seconds ) use ( $directory ): array {
            Store::invalidateAll( $directory );
            Preload::enqueuePaths( array_map( static fn ( int $i ): string => '/slow-' . $i . '/', range( 1, 30 ) ) );
            Preload::persist();
            $state = Preload::readState( $directory );
            $state = [ 'pace' => $seconds, 'last_run' => time(), 'run_at' => time() - 61, 'cron_at' => time() - 900, 'cron_starts' => 1, 'relays' => 0 ] + $state;
            file_put_contents( $directory . '/preload.json', json_encode( $state ) );
            $GLOBALS['remote'] = [];
            $GLOBALS['page_seconds'] = $seconds;
            YSCacheCatchUp::$relays = 0;
            if ( $loopback ) {
                Preload::startedByLoopback();
            }
            Preload::run();
            unset( $GLOBALS['page_seconds'], $GLOBALS['clock'] );
            return [ count( $GLOBALS['remote'] ), YSCacheCatchUp::$relays ];
        };
        expect_same( [ [ 14, 1 ], [ 14, 1 ], [ 27, 1 ], [ 27, 1 ], [ 5, 1 ], [ 5, 1 ] ],
            [ $round( false, 3.0 ), $round( true, 3.0 ), $round( false, 1.5 ), $round( true, 1.5 ), $round( false, 8.0 ), $round( true, 8.0 ) ],
            'A run takes its full 40 seconds on a slow server too, whoever starts it, and the next one follows' );
        $GLOBALS['prepare_seconds'] = 25.0;
        expect_same( [ 10, 1 ], $round( true, 1.5 ), 'The time a run spends on the list of pages counts toward its 40 seconds' );
        YSCache::$settings['preload_pages'] = 2;
        $state = Preload::readState( $directory );
        // 迴路請求開始的一輪與上一輪開始至少隔 60 秒，設定的每分鐘頁數才成立（loopbackWait()）。
        expect_same( true, abs( $state['run_at'] - time() ) <= 2, 'Record when the run started rendering' );
        $now = time();
        $waits = [];
        foreach ( [ [ $now - 45, 15 ], [ $now - 59, 1 ], [ $now - 60, 0 ], [ $now - 600, 0 ], [ 0, 0 ], [ $now + 100, 0 ] ] as [ $runAt, $expected ] ) {
            $state['run_at'] = $runAt;
            file_put_contents( $directory . '/preload.json', json_encode( $state ) );
            $waits[] = [ $runAt === 0 ? 0 : $runAt - $now, Preload::loopbackWait( $now ) ];
        }
        expect_same( [ [ -45, 15 ], [ -59, 1 ], [ -60, 0 ], [ -600, 0 ], [ 0, 0 ], [ 100, 0 ] ], $waits,
            'A loopback run waits until a minute after the previous run started (not for runs long ago or a clock in the future)' );
        expect_same( [ 0, 0 ], [ Preload::normalize( [ 'run_at' => 'x' ], $now )['run_at'], Preload::normalize( [ 'run_at' => -3 ], $now )['run_at'] ], 'Keep only a valid run start' );

        // 開始預載的請求（loopbackTurn()）：同一時間只讓一個請求等待；預載正在跑時不等；等待期間別的一輪開始又結束時接著等。
        // 測試裡的「等待」把上一輪開始的時間往前移，等於時間過去了。
        $setRunAt = static function ( int $runAt ) use ( $directory, &$state ): void {
            $state['run_at'] = $runAt;
            file_put_contents( $directory . '/preload.json', json_encode( $state ) );
        };
        $elapse = static function ( int $seconds ) use ( &$state, $setRunAt ): void {
            $setRunAt( $state['run_at'] - $seconds );
        };
        $setRunAt( time() - 45 );
        $slept = [];
        $nested = null;
        $nestedSlept = [];
        $turn = Preload::loopbackTurn( static function ( int $seconds ) use ( &$slept, &$nested, &$nestedSlept, $elapse ): void {
            $slept[] = $seconds;
            // 等待中又來一個開始的請求：輪不到它，立即結束，不等待（它的等待會讓時間過去，沒有被擋下就會回報輪到它）。
            $nested = Preload::loopbackTurn( static function ( int $seconds ) use ( &$nestedSlept, $elapse ): void {
                $nestedSlept[] = $seconds;
                $elapse( $seconds );
            } );
            $elapse( $seconds );
        } );
        expect_same( [ true, 1, true, false, [] ], [ $turn, count( $slept ), in_array( $slept[0] ?? -1, [ 14, 15 ], true ), $nested, $nestedSlept ],
            'One start request waits out the minute; another one arriving meanwhile ends at once without waiting' );
        $setRunAt( time() - 600 );
        $slept = [];
        $turn = Preload::loopbackTurn( static function ( int $seconds ) use ( &$slept ): void {
            $slept[] = $seconds;
        } );
        expect_same( [ true, [] ], [ $turn, $slept ], 'The next start request starts at once when the previous run began long ago' );
        // 預載正在跑（preload-run.lock 有人持有）：不等，那一輪結束時自己決定要不要接力。
        $running = fopen( $directory . '/preload-run.lock', 'c+b' );
        flock( $running, LOCK_EX );
        $slept = [];
        $turn = Preload::loopbackTurn( static function ( int $seconds ) use ( &$slept ): void {
            $slept[] = $seconds;
        } );
        flock( $running, LOCK_UN );
        fclose( $running );
        expect_same( [ false, [] ], [ $turn, $slept ], 'No waiting while a preload run is in progress' );
        // 等待期間別的一輪（WP-Cron、補作業）開始又結束：它派送的下一輪輪不到，由這裡從它開始的時間起再等，預載不會停下。
        $setRunAt( time() - 30 );
        $slept = [];
        $turn = Preload::loopbackTurn( static function ( int $seconds ) use ( &$slept, $setRunAt, $elapse ): void {
            $slept[] = $seconds;
            if ( count( $slept ) === 1 ) {
                $setRunAt( time() - 5 );
                return;
            }
            $elapse( $seconds );
        } );
        expect_same( [ true, 2, true ], [ $turn, count( $slept ), in_array( $slept[1] ?? -1, [ 54, 55 ], true ) ],
            'After a run that started and ended during the wait, start a minute after that run began' );
        // 醒來時另一輪正在跑：交給它。
        $setRunAt( time() - 30 );
        $running = null;
        $turn = Preload::loopbackTurn( static function ( int $seconds ) use ( $directory, &$running ): void {
            $running = fopen( $directory . '/preload-run.lock', 'c+b' );
            flock( $running, LOCK_EX );
        } );
        flock( $running, LOCK_UN );
        fclose( $running );
        expect_same( false, $turn, 'A run in progress when the wait ends takes the turn' );
        // 一直有別的一輪插進來：最多等 4 次，不讓一個 PHP 程序一直空等。
        $setRunAt( time() - 30 );
        $slept = [];
        $turn = Preload::loopbackTurn( static function ( int $seconds ) use ( &$slept, $setRunAt ): void {
            $slept[] = $seconds;
            $setRunAt( time() - 5 );
        } );
        expect_same( [ false, 4 ], [ $turn, count( $slept ) ], 'Give up after four waits' );
        // 前三次等待都有別的一輪插進來，第四次等完已經可以開始：照常開始，不白等一次就放棄（等待期間它擋下的接力請求不會接手，
        // 放棄了預載就停在這裡）。
        $setRunAt( time() - 30 );
        $slept = [];
        $turn = Preload::loopbackTurn( static function ( int $seconds ) use ( &$slept, $setRunAt, $elapse ): void {
            $slept[] = $seconds;
            if ( count( $slept ) < 4 ) {
                $setRunAt( time() - 5 );
                return;
            }
            $elapse( $seconds );
        } );
        expect_same( [ true, 4 ], [ $turn, count( $slept ) ], 'Start after the fourth wait when the turn has come' );
        // 篩選器 ys_cache_preload_start_wait 縮短兩輪之間的一分鐘，限制在 0 到 60 秒。
        // 同一個時間點算，跨過一秒的邊界也不影響結果。
        $now = time();
        $setRunAt( $now - 15 );
        $spacing = [];
        foreach ( [ 20, -5, 600 ] as $value ) {
            $GLOBALS['filters']['ys_cache_preload_start_wait'] = $value;
            $spacing[] = [ Preload::loopbackSpacing(), Preload::loopbackWait( $now ) ];
        }
        unset( $GLOBALS['filters']['ys_cache_preload_start_wait'] );
        expect_same( [ [ 20, 5 ], [ 0, 0 ], [ 60, 45 ] ], $spacing, 'The filter shortens the minute between runs, within 0 to 60 seconds' );
        $slept = [];
        $GLOBALS['filters']['ys_cache_preload_start_wait'] = 0;
        $turn = Preload::loopbackTurn( static function ( int $seconds ) use ( &$slept ): void {
            $slept[] = $seconds;
        } );
        unset( $GLOBALS['filters']['ys_cache_preload_start_wait'] );
        expect_same( [ true, [] ], [ $turn, $slept ], 'No wait when the filter asks for none' );
        // 狀態寫不進去（例如磁碟滿了，preload.json 還讀得到）：這一輪照跑，但開始時間與接力次數都記不下來，不接力，
        // 否則間隔與 120 輪的上限都失效，一輪接一輪不停。
        Preload::enqueuePaths( [ '/disk-a/', '/disk-b/', '/disk-c/', '/disk-d/' ] );
        Preload::persist();
        $state = Preload::readState( $directory );
        $state['run_at'] = time() - 61;
        $state['cron_at'] = time() - 900;
        $state['relays'] = 0;
        file_put_contents( $directory . '/preload.json', json_encode( $state ) );
        @unlink( $directory . '/preload.lock' );
        mkdir( $directory . '/preload.lock' );
        $GLOBALS['remote'] = [];
        YSCacheCatchUp::$relays = 0;
        Preload::run();
        rmdir( $directory . '/preload.lock' );
        expect_same( [ true, 0 ], [ count( $GLOBALS['remote'] ) > 0, YSCacheCatchUp::$relays ], 'Do not relay when the preload state cannot be saved' );
        // 寫得進去時同樣的一輪會接力（對照組）。
        $state = Preload::readState( $directory );
        $state['run_at'] = time() - 61;
        $state['cron_at'] = time() - 900;
        file_put_contents( $directory . '/preload.json', json_encode( $state ) );
        Preload::run();
        expect_same( 1, YSCacheCatchUp::$relays, 'The same run relays when the state can be saved' );

        // 主機排程以 wp cron event run 執行（WP-CLI 也定義 DOING_CRON）：一樣記下 WP-Cron 的時間，接力才知道 WP-Cron 跟得上；
        // wp ys-cache preload（沒有 DOING_CRON）不算。放在最後：常數定義了就拿不掉。
        define( 'WP_CLI', true );
        $state = Preload::readState( $directory );
        $state['cron_at'] = 0;
        file_put_contents( $directory . '/preload.json', json_encode( $state ) );
        $GLOBALS['doing_cron'] = false;
        Preload::run();
        $command = Preload::readState( $directory )['cron_at'];
        $GLOBALS['doing_cron'] = true;
        Preload::run();
        $cron = Preload::readState( $directory )['cron_at'];
        expect_same( [ 0, true ], [ $command, abs( $cron - time() ) <= 2 ], 'A server cron job through WP-CLI counts as WP-Cron; the preload command does not' );
        // wp cron event run 的一輪還有工作、WP-Cron 每 15 分鐘才跑一次時照常接力（我們的主機排程多半是這樣，否則佇列每 15 分鐘
        // 只前進一輪）；手動的 wp ys-cache preload 不接力。
        Preload::enqueuePaths( [ '/cli-a/', '/cli-b/', '/cli-c/', '/cli-d/', '/cli-e/', '/cli-f/' ] );
        Preload::persist();
        $relayFor = static function ( bool $doingCron ) use ( $directory ): array {
            $state = Preload::readState( $directory );
            $state['run_at'] = time() - 61;
            $state['cron_at'] = time() - 900;
            $state['cron_starts'] = 1;
            $state['relays'] = 0;
            file_put_contents( $directory . '/preload.json', json_encode( $state ) );
            $GLOBALS['doing_cron'] = $doingCron;
            YSCacheCatchUp::$relays = 0;
            $ran = Preload::run();
            return [ $ran, YSCacheCatchUp::$relays, Preload::readState( $directory )['pending'] !== [] ];
        };
        expect_same( [ [ true, 0, true ], [ true, 1, true ] ], [ $relayFor( false ), $relayFor( true ) ],
            'A server cron job through WP-CLI relays when WP-Cron runs every 15 minutes; the preload command does not' );
        unset( $GLOBALS['filters']['ys_cache_preload_paths'], YSCache::$settings['preload_pages'], YSCache::$settings['preload_delay'] );

        echo "Preload checks passed.\n";
    } finally {
        $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $files as $entry ) {
            if ( $entry->isDir() && ! $entry->isLink() ) {
                rmdir( $entry->getPathname() );
            } else {
                unlink( $entry->getPathname() );
            }
        }
        rmdir( $root );
    }
}
