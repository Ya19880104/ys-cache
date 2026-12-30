<?php

namespace YangSheep\Cache {
    /** 測試替身：wp-content 不能寫入（$GLOBALS['locked']）。 */
    function is_writable( string $path ): bool {
        return empty( $GLOBALS['locked'] ) && \is_writable( $path );
    }

    final class YSCache {
        public static function usesLocalHtml( array $settings ): bool {
            return $settings['enabled'];
        }

        public static function hasEdgeHtml( array $settings ): bool {
            return false;
        }

        /** 測試替身：另一個頁面快取（$GLOBALS['blocking']）。 */
        public static function blockingCache( array $settings ): string {
            return $GLOBALS['blocking'] ?? '';
        }

        public static function pathLifetime( int $lifetime, string $rules, string $path ): int {
            return $lifetime;
        }
    }

    /** 測試替身：記下每一次清除全站與它的原因。 */
    final class YSCacheClears {
        public static array $records = [];

        public static function hook( string $what = '' ): string {
            return trim( 'hook ' . $what );
        }

        public static function record( string $reason = '' ): void {
            self::$records[] = $reason;
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    /** 測試替身：YS CART 商品與分類（$GLOBALS['ys_products'] 可在測試中改動）。 */
    final class YSProduct {
        public static function find( int $id ): ?object {
            $row = $GLOBALS['ys_products'][ $id ] ?? null;
            return is_array( $row ) ? (object) ( [ 'id' => $id ] + $row ) : null;
        }

        public static function purchasable_statuses(): array {
            return [ 'publish', 'hidden' ];
        }
    }

    final class YSCategory {
        public static function find( int $id ): ?object {
            $row = $GLOBALS['ys_categories'][ $id ] ?? null;
            return is_array( $row ) ? (object) ( [ 'id' => $id ] + $row ) : null;
        }
    }
}

namespace YangSheep\Ecommerce\Bootstrap {
    final class YSShopRoutingBootstrap {
        public static function route_base(): string {
            return 'shop';
        }
    }
}

namespace YangSheep\Ecommerce\Services\Setup {
    final class YSPageResolver {
        public static function page_id( string $slug ): int {
            return $slug === 'shop' ? (int) ( $GLOBALS['ys_shop_page'] ?? 5 ) : 0;
        }

        /** 英數 slug 在友善網址開啟時連到 /shop/<slug>/（這裡以 pretty 開頭的 slug 代表），其他以 ?product= 連結。 */
        public static function product_url( string $slug ): string {
            return str_starts_with( $slug, 'pretty' ) || $slug === 'fresh' ? home_url( '/shop/' . $slug . '/' ) : home_url( '/shop/?product=' . $slug );
        }

        /** 與 YS CART 相同：英數 slug 沿用 product_url()；空的或含中文等字元的 slug 以 ?product=<商品 ID> 連結。 */
        public static function product_preview_url( string $slug, int $id ): string {
            if ( preg_match( '/^[a-z0-9][a-z0-9_-]*$/', sanitize_title( $slug ) ) ) {
                return self::product_url( $slug );
            }
            return $id > 0 ? home_url( '/shop/?product=' . $id ) : home_url( '/shop/' );
        }

        public static function category_url( string $slug ): string {
            return home_url( '/shop/?ys_ec_cat=' . $slug );
        }
    }
}

namespace YangSheep\Cache\Database {
    /** 測試替身：全站清除只轉給早期儲存區，並記錄次數。 */
    final class YSCacheSettingsRepo {
        public static int $purges = 0;
        public static string $reason = '';

        public static function invalidate( string $reason = '' ): bool {
            self::$purges++;
            self::$reason = $reason;
            return \YangSheep\Cache\YSCacheEarly::invalidate( null, $reason );
        }
    }
}

namespace {
    use YangSheep\Cache\YSCacheEarly as Early;
    use YangSheep\Cache\YSCacheEarlyStore as Store;
    use YangSheep\Cache\YSCacheIntegrations as Integrations;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    // 目前的版本（ys-cache.php）：寫進 drop-in 的第三行。
    define( 'YS_CACHE_VERSION', preg_match( "~define\( 'YS_CACHE_VERSION', '([^']+)' \)~", (string) file_get_contents( dirname( __DIR__ ) . '/ys-cache.php' ), $found ) ? $found[1] : '' );

    /** 與 TranslatePress 相同：非預設語言的前台請求會在 home_url() 加上語言前綴（$GLOBALS['home_url_prefix']）。 */
    function home_url( string $path ): string {
        return ( $GLOBALS['home_url_scheme'] ?? 'https' ) . '://' . ( $GLOBALS['home_url_host'] ?? 'store.example.test' ) . ( $GLOBALS['home_url_prefix'] ?? '' ) . $path;
    }

    /** 測試替身：文章物件（只帶這些測試用到的欄位）與它的固定網址。 */
    final class WP_Post {
        public int $ID = 0;
        public string $post_type = 'post';
        public string $post_name = '';
        public string $post_status = 'publish';
        public string $post_password = '';

        public function __construct( array $fields ) {
            foreach ( $fields as $name => $value ) {
                $this->$name = $value;
            }
        }
    }

    /**
     * 與 WordPress 相同：沒有註冊固定網址的類型（折價券、表單紀錄）得到 /?post_type=…&p=…，路徑是首頁的。
     * WooCommerce 的商品變體同樣沒有公開頁面，但 WC_Post_Data::variation_post_link() 把它的網址換成父商品的，帶著變體的屬性。
     */
    function get_permalink( $post ): string {
        if ( $post->post_type === 'product_variation' ) {
            return home_url( '/shirt/?attribute_size=' . $post->post_name );
        }
        return home_url( $post->post_type === 'post' ? '/' . $post->post_name . '/' : '/?post_type=' . $post->post_type . '&p=' . $post->ID );
    }

    function is_post_type_viewable( $type ): bool {
        return $type === 'post';
    }

    function get_post( int $id ) {
        return $GLOBALS['posts'][ $id ] ?? null;
    }

    /** 測試替身：上層頁面 ID，由近到遠（$GLOBALS['ancestors']，以頁面 ID 為鍵）。 */
    function get_post_ancestors( $post ): array {
        return $GLOBALS['ancestors'][ $post->ID ] ?? [];
    }

    function sanitize_title( string $title ): string {
        return strtolower( trim( (string) preg_replace( '~[^A-Za-z0-9%_-]+~', '-', $title ), '-' ) );
    }

    function is_multisite(): bool {
        return $GLOBALS['multisite'] ?? false;
    }

    function wp_parse_url( string $url, int $component = -1 ) {
        return parse_url( $url, $component );
    }

    function wp_normalize_path( string $path ): string {
        return str_replace( '\\', '/', $path );
    }

    function get_current_blog_id(): int {
        return 1;
    }

    function wp_salt( string $scope ): string {
        return 'early-lifecycle-fixture-' . $scope;
    }

    function apply_filters( string $hook, $value, ...$args ) {
        return $value;
    }

    /**
     * 與 WordPress 相同：原值留在選項快取（wp_cache_get( 名稱, 'options' )），回傳值才經過 option_<名稱> 篩選器
     * （$GLOBALS['option_filters']，模擬依語言回傳各語言頁面的多語外掛）。
     */
    function get_option( string $name, $default = false ) {
        // pre_option_<名稱>（$GLOBALS['pre_option']）直接回傳值時，WordPress 不讀資料庫，原值也不進選項快取。
        if ( isset( $GLOBALS['pre_option'][ $name ] ) ) {
            return ( $GLOBALS['pre_option'][ $name ] )();
        }
        $value = $GLOBALS['options'][ $name ] ?? null;
        if ( $value === null ) {
            return $default;
        }
        $GLOBALS['option_cache'][ $name ] = $value;
        $filter = $GLOBALS['option_filters'][ $name ] ?? null;
        return is_callable( $filter ) ? $filter( $value ) : $value;
    }

    /** 與 WordPress 6.4 起相同：直接從資料庫讀進選項快取，不經過任何篩選器。 */
    function wp_prime_option_caches( array $names ): void {
        foreach ( $names as $name ) {
            if ( isset( $GLOBALS['options'][ $name ] ) && ! isset( $GLOBALS['alloptions'][ $name ] ) ) {
                $GLOBALS['option_cache'][ $name ] = $GLOBALS['options'][ $name ];
            }
        }
    }

    function wp_cache_get( string $key, string $group = '', bool $force = false ) {
        return $group === 'options' ? ( $key === 'alloptions' ? $GLOBALS['alloptions'] ?? false : $GLOBALS['option_cache'][ $key ] ?? false ) : false;
    }
    function wp_cache_set( string $key, $value, string $group = '' ): bool {
        if ( $key === 'alloptions' ) {
            $GLOBALS['alloptions'] = $value;
        } else {
            $GLOBALS['option_cache'][ $key ] = $value;
        }
        return true;
    }

    $GLOBALS['wpdb'] = new class {
        public string $options = 'wp_options';
        /** 直接用 get_var() 問了幾次。 */
        public int $asked = 0;
        private ?string $value = null;
        public function suppress_errors( bool $quiet = true ): bool { return false; }
        public function prepare( string $query, string $name ): array { return [ $query, $name ]; }
        public function query( array $query ): int {
            $value = str_starts_with( $query[0], 'SELECT option_value FROM wp_options WHERE option_name = %s' ) ? $GLOBALS['options'][ $query[1] ] ?? null : null;
            $this->value = $value === null ? null : (string) $value;
            return (int) ( $value !== null );
        }
        public function get_var( ?array $query = null ): ?string {
            if ( $query !== null ) {
                $this->asked++;
                $this->query( $query );
            }
            return $this->value;
        }
    };

    /**
     * 與 WordPress 相同：舊值取自這個程序的選項快取（自動載入的在 wp_load_alloptions()）；相同就不寫入，
     * 快取以為存在、資料庫卻已沒有這一列時，UPDATE 影響 0 列並回傳 false。自動載入的選項也放進 alloptions。
     */
    function update_option( string $name, $value, $autoload = null ): bool {
        $cached = array_key_exists( $name, $GLOBALS['alloptions'] ?? [] ) ? $GLOBALS['alloptions'][ $name ]
            : ( array_key_exists( $name, $GLOBALS['options'] ?? [] ) ? $GLOBALS['options'][ $name ] : false );
        if ( $cached === $value || ( $cached !== false && ! array_key_exists( $name, $GLOBALS['options'] ?? [] ) ) ) {
            return false;
        }
        $GLOBALS['options'][ $name ] = $value;
        if ( $autoload === true ) {
            $GLOBALS['alloptions'][ $name ] = $value;
        }
        return true;
    }

    function wp_cache_delete( string $key, string $group = '' ): bool {
        if ( $group === 'options' ) {
            if ( $key === 'alloptions' ) {
                throw new RuntimeException( 'The options of the whole site are never dropped' );
            }
            unset( $GLOBALS['option_cache'][ $key ] );
        }
        return true;
    }

    /** $GLOBALS['before_delete_option'] 模擬刪除前一刻另一個程序做的事（例如命令列剛好又卸下 drop-in）。 */
    function delete_option( string $name ): bool {
        if ( isset( $GLOBALS['before_delete_option'] ) ) {
            ( $GLOBALS['before_delete_option'] )( $name );
        }
        unset( $GLOBALS['options'][ $name ], $GLOBALS['alloptions'][ $name ], $GLOBALS['option_cache'][ $name ] );
        return true;
    }

    function trailingslashit( $value ): string {
        return rtrim( (string) $value, '/\\' ) . '/';
    }

    /** 測試替身：頁面的完整路徑（$GLOBALS['page_uris']，以頁面 ID 為鍵）。 */
    function get_page_uri( $page ) {
        return $GLOBALS['page_uris'][ (int) $page ] ?? false;
    }

    /** 未經篩選的自動載入選項（逐頁停用外掛的工具只篩選 get_option() 的結果）。 */
    function wp_load_alloptions(): array {
        return $GLOBALS['alloptions'] ?? [];
    }

    function wp_using_ext_object_cache(): bool {
        return $GLOBALS['external_cache'] ?? false;
    }

    /** 與 WordPress 相同：只還原序列化過的字串，其他值（例如頁面 ID '7'）原樣回傳。 */
    function maybe_unserialize( $value ) {
        if ( ! is_string( $value ) || $value === '' ) {
            return $value;
        }
        $result = @unserialize( $value, [ 'allowed_classes' => false ] );
        return $result === false && $value !== 'b:0;' ? $value : $result;
    }

    /** 與 WordPress 相同：外掛目錄裡的檔案回傳相對路徑，其他檔案回傳去掉前後斜線的完整路徑。 */
    function plugin_basename( string $file ): string {
        $file = str_replace( '\\', '/', $file );
        $root = defined( 'WP_PLUGIN_DIR' ) ? rtrim( str_replace( '\\', '/', WP_PLUGIN_DIR ), '/' ) . '/' : null;
        return trim( $root !== null && str_starts_with( $file, $root ) ? substr( $file, strlen( $root ) ) : $file, '/' );
    }

    /** 記下註冊的動作，測試直接呼叫。 */
    function add_action( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
        $GLOBALS['hooks'][ $hook ][] = [ $callback, $accepted ];
        return true;
    }

    function current_user_can( string $capability ): bool {
        return true;
    }

    /** 測試替身：$GLOBALS['did_actions'] 是動作已執行的次數。 */
    function did_action( string $hook ): int {
        return $GLOBALS['did_actions'][ $hook ] ?? 0;
    }

    /** 測試替身：WooCommerce 替這位訪客算出的所在地雜湊（$GLOBALS['wc_location_hash']），呼叫次數記在 wc_hash_calls。 */
    final class WC_Cache_Helper {
        public static function geolocation_ajax_get_location_hash() {
            $GLOBALS['wc_hash_calls'] = ( $GLOBALS['wc_hash_calls'] ?? 0 ) + 1;
            return $GLOBALS['wc_location_hash'] ?? null;
        }
    }

    /** 測試替身：WooCommerce 清理過的 User-Agent（$GLOBALS['wc_user_agent']，沒有設定時是一般瀏覽器）。 */
    function wc_get_user_agent(): string {
        return $GLOBALS['wc_user_agent'] ?? 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';
    }

    function run_hook( string $hook, array $args ): void {
        foreach ( $GLOBALS['hooks'][ $hook ] ?? [] as [ $callback, $accepted ] ) {
            $callback( ...array_slice( $args, 0, $accepted ) );
        }
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
        }
    }

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-lifecycle-test-' . bin2hex( random_bytes( 8 ) );
    define( 'ABSPATH', $root . '/public/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    // WP-CLI 的 --path 帶 ../ 或 ./ 時，常數照原樣保留這些片段（網頁請求的 ABSPATH 來自 __DIR__，已是實體路徑）。
    define( 'WPMU_PLUGIN_DIR', ABSPATH . 'wp-content/../wp-content/./mu-plugins' );
    define( 'YS_CACHE_STORAGE_ROOT', $root . '/storage' );
    define( 'YS_CACHE_DIR', dirname( __DIR__ ) . '/' );
    $_SERVER['DOCUMENT_ROOT'] = ABSPATH;
    if ( ! mkdir( WP_CONTENT_DIR, 0700, true ) || ! mkdir( YS_CACHE_STORAGE_ROOT, 0700 ) ) {
        throw new RuntimeException( 'Could not set up isolated WordPress fixture directories.' );
    }

    try {
        require YS_CACHE_DIR . 'src/YSCacheOptions.php';
        require YS_CACHE_DIR . 'src/YSCacheStorage.php';
        require YS_CACHE_DIR . 'src/YSCacheEarlyStore.php';
        require YS_CACHE_DIR . 'src/YSCacheEarlyRequest.php';
        require YS_CACHE_DIR . 'src/YSCacheEarly.php';
    require YS_CACHE_DIR . 'src/YSCacheInvalidation.php';
        require YS_CACHE_DIR . 'src/YSCacheEmptyCart.php';
        require YS_CACHE_DIR . 'src/YSCacheIntegrations.php';
        require YS_CACHE_DIR . 'src/YSCacheAliases.php';
        define( 'DAY_IN_SECONDS', 86400 );
        // 這支測試在命令列執行，但模擬網頁請求（WP-CLI 的部分另外定義 WP_CLI）。
        $sapi = new ReflectionProperty( \YangSheep\Cache\YSCacheStorage::class, 'sapi' );
        if ( PHP_VERSION_ID < 80100 ) {
            $sapi->setAccessible( true );
        }
        $sapi->setValue( null, 'fpm-fcgi' );

        $dropin = WP_CONTENT_DIR . '/advanced-cache.php';
        $settings = [ 'early' => true, 'enabled' => true, 'exclude_agents' => "ExampleBot
", 'exclude_cookies' => "private_session_*
", 'ignore_params' => "campaign_ref
", 'ttl_seconds' => 36000, 'ttl_paths' => '' ];
        $path = '/guest/';
        $host = Early::host();
        $variant = 'd';
        $headers = [ 'Content-Type: text/html; charset=UTF-8' ];
        $previous = '<!doctype html><html><body>Before the content edit</body></html>';
        $current = '<!doctype html><html><body>After the content edit</body></html>';

        expect_same( 0, file_put_contents( $dropin, '' ), 'Create an existing empty host drop-in' );
        // wp-config.php 剛開啟 WP_CACHE（attachSoon() 把紀錄記成 0），這個請求在那之前就開始：接不上，也不佔用這次機會。
        Early::attachSoon();
        Early::maybeUpgrade( $settings );
        expect_same( [ false, 0 ], [ Early::owned(), $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ?? null ], 'A request that began before WP_CACHE was turned on does not use up the attach' );
        define( 'WP_CACHE', true );
        expect_same( true, Early::sync( $settings ), 'Attach the early reader' );
        expect_same( true, Early::owned(), 'Identify the installed reader as ours' );
        $directory = Early::directory();
        $old = Store::snapshot( $directory, $path );
        expect_same( true, is_array( $old ), 'Read the attached generation' );
        expect_same( true, Store::write( $directory, $host, $path, $old, $headers, $previous, 300, $variant ), 'Seed a valid fresh response' );
        expect_same( $previous, gzdecode( Store::read( $directory, $host, $path, $variant )['body'] ?? '' ), 'The original response is eligible while attached' );
        $code = file_get_contents( $dropin );
        expect_same( false, str_contains( $code, 'REQUEST_URI' ), 'The drop-in no longer limits early serving to a path list' );
        expect_same( true, str_contains( $code, "'private_session_'" ) && str_contains( $code, "'wordpress_logged_in_'" ) && str_contains( $code, "'woocommerce_items_in_cart'" ), 'The drop-in denies configured, login and cart cookies' );
        expect_same( true, str_contains( $code, "'campaign_ref'" ) && str_contains( $code, "'ExampleBot'" ), 'The drop-in carries extra ignored parameters and excluded agents' );
        // 主機安全政策檔的路徑寫進 drop-in：上層目錄取實體路徑，WP-CLI 與網頁請求寫出相同的內容，不會輪流改寫 drop-in（每次都清除全站）。
        expect_same( realpath( WP_CONTENT_DIR ) . '/mu-plugins/cpfence.php', Early::policyFile(), 'Resolve the security policy directory to its physical path' );
        expect_same( true, str_contains( $code, "'policy_file' => " . var_export( Early::policyFile(), true ) . ',' ), 'The drop-in carries the resolved policy path' );
        // 另外快取的參數與寫入端一律不存的路徑都只依設定決定，drop-in 內容不隨請求改變。
        $queryConfig = Early::config( array_replace( $settings, [ 'cache_query_params' => "color\nBad Name\nsize", 'exclude_paths' => "/members/*", 'public_cf7_paths' => "/contact/" ] ), true );
        expect_same( [ 'product', 'ys_ec_cat', 'ys_ec_page', 'color', 'size' ], $queryConfig['cache_query'], 'Cache YS CART parameters and the valid configured names' );
        // YS CART 沒有列在未經篩選的外掛清單時，product 等名稱屬於其他外掛，原樣交給 WordPress；逐頁停用外掛的篩選不影響。
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'woocommerce/woocommerce.php', 'ys-cache/ys-cache.php' ] ) ];
        expect_same( [ 'color' ], Early::config( array_replace( $settings, [ 'cache_query_params' => 'color' ] ), true )['cache_query'], 'Without YS CART only the configured names are cached' );
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'ys-cart/ys-cart.php', 'ys-cache/ys-cache.php' ] ) ];
        expect_same( [ 'product', 'ys_ec_cat', 'ys_ec_page' ], Early::config( $settings, true )['cache_query'], 'An active YS CART adds its parameters' );
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'woocommerce/woocommerce.php' ] ) ];
        expect_same( [ [ 'product' ], false ], [ Early::config( array_replace( $settings, [ 'cache_query_params' => 'product' ] ), true )['cache_query'], Early::ysCartActive() ],
            'Without YS CART a product parameter listed by the administrator is cached like any other' );
        // WooCommerce「地理位置（支援頁面快取）」把每個網址轉到 ?v=<所在地雜湊>：依已存的選項列入 v（與 WP Rocket 相同），
        // 管理員自己也列了 v 時不重複；其他預設位置、或 WooCommerce 沒有列在未經篩選的外掛清單時不列入。
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'woocommerce/woocommerce.php' ] ), 'woocommerce_default_customer_address' => 'geolocation_ajax' ];
        expect_same( [ [ 'v', 'color' ], true ], [ Early::config( array_replace( $settings, [ 'cache_query_params' => "color\nv" ] ), true )['cache_query'], Early::geolocationHashes() ],
            'Cache WooCommerce location hashes when it geolocates with page caching support' );
        $GLOBALS['alloptions']['woocommerce_default_customer_address'] = 'geolocation';
        expect_same( [], Early::config( $settings, true )['cache_query'], 'Geolocation without page caching support adds no parameter' );
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'ys-cache/ys-cache.php' ] ), 'woocommerce_default_customer_address' => 'geolocation_ajax' ];
        expect_same( [], Early::config( $settings, true )['cache_query'], 'A stored geolocation setting without WooCommerce adds no parameter' );
        // 寫入端只存 WooCommerce 替這位訪客算出的所在地雜湊本身：wc_clean() 清得掉的空白、標籤與百分比編碼別名、別處訪客的雜湊、
        // 沒有經過 wp 的請求都不寫入。雜湊在 wp 階段算一次，寫入前（輸出緩衝的回呼裡）只沿用結果。
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'woocommerce/woocommerce.php' ] ), 'woocommerce_default_customer_address' => 'geolocation_ajax' ];
        $GLOBALS['did_actions'] = [ 'wp' => 1 ];
        $GLOBALS['wc_location_hash'] = '84de8e2b14bb';
        $GLOBALS['wc_hash_calls'] = 0;
        $page = '<!doctype html><html><body>Shop</body></html>';
        expect_same( [ true, true, false, false, false, false, true ], [ Integrations::queryVariantAllowed( 'v=84de8e2b14bb' ), Integrations::queryVariantAllowed( 'v=84de8e2b14bb', $page ),
            Integrations::queryVariantAllowed( 'v=84de8e2b14bb%20' ), Integrations::queryVariantAllowed( 'v=84de8e2b14bb%20', $page ),
            Integrations::queryVariantAllowed( 'v=%3Cb%3E84de8e2b14bb', $page ), Integrations::queryVariantAllowed( 'v=' ), Integrations::queryVariantAllowed( 'color=red', $page ) ],
            'Store only the location hash that WooCommerce computes for the visitor, not the aliases that wc_clean() reduces to it' );
        expect_same( 3, $GLOBALS['wc_hash_calls'], 'Compute the hash before the render only, never in the output buffer' );
        $GLOBALS['wc_location_hash'] = 'a1b2c3d4e5f6';
        expect_same( [ false, false ], [ Integrations::queryVariantAllowed( 'v=84de8e2b14bb' ), Integrations::queryVariantAllowed( 'v=84de8e2b14bb', $page ) ],
            'A visitor elsewhere never stores the copy of another location' );
        // WooCommerce 不替 User-Agent 含 bot、spider、crawl 的請求定位，也不載入 geolocation.js：這種渲染即使雜湊相符也不寫入。
        $crawlerRenders = [];
        foreach ( [ 'Mozilla/5.0 (compatible; Googlebot/2.1)', 'Baiduspider/2.0', 'Example Web Crawler', 'BOT' ] as $number => $agent ) {
            $GLOBALS['wc_user_agent'] = $agent;
            $GLOBALS['wc_location_hash'] = 'b0b0b0b0b00' . $number;
            $crawlerRenders[] = Integrations::queryVariantAllowed( 'v=b0b0b0b0b00' . $number );
            $crawlerRenders[] = Integrations::queryVariantAllowed( 'v=b0b0b0b0b00' . $number, $page );
        }
        unset( $GLOBALS['wc_user_agent'] );
        expect_same( array_fill( 0, 8, false ), $crawlerRenders, 'A crawler render lacks the geolocation script, so it is never stored for visitors' );
        $GLOBALS['did_actions'] = [];
        expect_same( [ false, false ], [ Integrations::queryVariantAllowed( 'v=a1b2c3d4e5f6' ), Integrations::queryVariantAllowed( 'v=a1b2c3d4e5f6', $page ) ],
            'Store no location copy for a request that never reached wp' );
        $GLOBALS['did_actions'] = [ 'wp' => 1 ];
        $GLOBALS['wc_location_hash'] = null;
        $nullHash = Integrations::queryVariantAllowed( 'v=a1b2c3d4e5f6' );
        $GLOBALS['wc_location_hash'] = '';
        expect_same( [ false, false ], [ $nullHash, Integrations::queryVariantAllowed( 'v=' ) ], 'Store no location copy when WooCommerce computes no hash' );
        $GLOBALS['alloptions']['woocommerce_default_customer_address'] = 'geolocation';
        expect_same( true, Integrations::queryVariantAllowed( 'v=any%20value', $page ), 'A v parameter that the administrator listed is cached like any other' );
        unset( $GLOBALS['alloptions'], $GLOBALS['did_actions'], $GLOBALS['wc_location_hash'], $GLOBALS['wc_hash_calls'] );
        $queryConfig = Early::config( array_replace( $settings, [ 'cache_query_params' => "color\nBad Name\nsize", 'exclude_paths' => "/members/*", 'public_cf7_paths' => "/contact/" ] ), true );
        expect_same( [ '/members/*', '/contact/' ], $queryConfig['never_store_paths'], 'Hand excluded and public form paths to the reader' );
        // 直接輸入中文的規則：「全」（E5 85 A8）、「公」（E5 85 AC）這類含 0x85 位元組的字不會把一條規則切成兩段。
        // regex: 開頭的規則：cookie 名稱的正規式另外交給讀取器（有這種規則才有這一項，沒有的網站 drop-in 不變），路徑與 User-Agent 原樣交給它。
        $regexSettings = array_replace( $settings, [ 'exclude_paths' => "/members/*\nregex:/(news|event)/.+", 'exclude_cookies' => "regex:_tier_[0-9]+$\nprivate_session_*", 'exclude_agents' => 'regex:Mobile.*Safari' ] );
        $regexConfig = Early::config( $regexSettings, true );
        expect_same( [ [ '/members/*', 'regex:/(news|event)/.+' ], [ '_tier_[0-9]+$' ], [ 'regex:Mobile.*Safari' ], true, false ],
            [ $regexConfig['never_store_paths'], $regexConfig['deny_cookie_patterns'], $regexConfig['deny_agents'], in_array( 'private_session_', $regexConfig['deny_cookies'], true ),
                (bool) preg_grep( '~regex~', $regexConfig['deny_cookies'] ) ], 'Hand regular expression rules to the reader' );
        $dropinCode = new ReflectionMethod( Early::class, 'dropinCode' );
        expect_same( [ false, true ], [ str_contains( $dropinCode->invoke( null, $settings ), 'deny_cookie_patterns' ), str_contains( $dropinCode->invoke( null, $regexSettings ), "'deny_cookie_patterns'" ) ],
            'The drop-in only changes for sites with a cookie pattern' );
        // 正規式涵蓋 YS CART 的工作階段時，和明列它一樣：這些訪客一律交給 WordPress。
        expect_same( [ [], [ 'ys_ec_session' ] ], [ Early::config( array_replace( $settings, [ 'exclude_cookies' => 'regex:^ys_ec_' ] ), true )['empty_cart_sessions'],
            Early::config( array_replace( $settings, [ 'exclude_cookies' => 'regex:^ys_ec_landing' ] ), true )['empty_cart_sessions'] ], 'A pattern for the YS CART session opts out as well' );
        $cjkConfig = Early::config( array_replace( $settings, [ 'exclude_paths' => "/全部商品/*\r\n/會員專區/*", 'public_cf7_paths' => "/公司簡介/" ] ), true );
        expect_same( [ '/全部商品/*', '/會員專區/*', '/公司簡介/' ], $cjkConfig['never_store_paths'], 'Chinese rules with the 0x85 byte stay whole for the reader' );
        // 商店私人頁（WooCommerce 的購物車、結帳、我的帳戶，YS CART 的購物車等）寫入端一律不存：讀取器保留它們的追蹤參數。
        // 只取自已存的資料：未經篩選的外掛清單、頁面設定的原值（自動載入的，以及 YS CART 這種不自動載入的）與資料庫存的頁面路徑，
        // TranslatePress 的語言前綴一併列入。
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'woocommerce/woocommerce.php', 'ys-cart/ys-cart.php' ] ),
            'woocommerce_cart_page_id' => '7', 'woocommerce_checkout_page_id' => '8', 'woocommerce_myaccount_page_id' => '0' ];
        $GLOBALS['options'] = ( $GLOBALS['options'] ?? [] ) + [ 'ys_ec_page_cart_id' => '9', 'trp_settings' => [ 'url-slugs' => [ 'zh_TW' => 'zh-tw', 'en_US' => 'EN', 'bad' => '../x' ] ] ];
        $GLOBALS['posts'] = [ 6 => new WP_Post( [ 'ID' => 6, 'post_name' => 'shop' ] ), 7 => new WP_Post( [ 'ID' => 7, 'post_name' => 'cart' ] ),
            8 => new WP_Post( [ 'ID' => 8, 'post_name' => 'checkout' ] ), 9 => new WP_Post( [ 'ID' => 9, 'post_name' => '%e8%b3%bc%e7%89%a9%e8%bb%8a' ] ) ];
        $GLOBALS['ancestors'] = [ 8 => [ 6 ] ];
        $privatePaths = [ '/members/*', '/cart/*', '/zh-tw/cart/*', '/en/cart/*', '/shop/checkout/*', '/zh-tw/shop/checkout/*', '/en/shop/checkout/*',
            '/%e8%b3%bc%e7%89%a9%e8%bb%8a/*', '/zh-tw/%e8%b3%bc%e7%89%a9%e8%bb%8a/*', '/en/%e8%b3%bc%e7%89%a9%e8%bb%8a/*' ];
        $memberSettings = array_replace( $settings, [ 'exclude_paths' => '/members/*' ] );
        expect_same( $privatePaths, Early::config( $memberSettings, true )['never_store_paths'], 'Keep the tracking parameters of private store pages' );
        // 多語外掛依這次請求的語言篩選頁面設定（Polylang for WooCommerce、WCML 的 option_woocommerce_cart_page_id）或頁面路徑
        // （TranslatePress 舊版 SEO Pack 的 get_page_uri）：drop-in 設定不變，不會每換一次語言就改寫 drop-in、清除全站。
        $GLOBALS['option_filters'] = [ 'ys_ec_page_cart_id' => static fn (): string => '7', 'woocommerce_cart_page_id' => static fn (): string => '8' ];
        $GLOBALS['page_uris'] = [ 7 => 'warenkorb', 8 => 'shop/kasse', 9 => 'einkaufswagen' ];
        expect_same( $privatePaths, Early::config( $memberSettings, true )['never_store_paths'], 'Language filters on page settings and page paths leave the drop-in alone' );
        // pre_option_<名稱> 只在某些語言直接回傳值（不自動載入的頁面設定）：原值由 wp_prime_option_caches() 讀進快取，結果不變。
        $GLOBALS['pre_option'] = [ 'ys_ec_page_cart_id' => static fn (): string => '7' ];
        unset( $GLOBALS['option_cache'] );
        expect_same( $privatePaths, Early::config( $memberSettings, true )['never_store_paths'], 'A pre_option filter for one language leaves the drop-in alone' );
        unset( $GLOBALS['pre_option'], $GLOBALS['option_cache'] );
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'ys-cache/ys-cache.php' ] ) ];
        expect_same( [], Early::config( $settings, true )['never_store_paths'], 'Without WooCommerce or YS CART their page settings are ignored' );
        unset( $GLOBALS['alloptions'], $GLOBALS['page_uris'], $GLOBALS['posts'], $GLOBALS['ancestors'], $GLOBALS['option_filters'],
            $GLOBALS['options']['ys_ec_page_cart_id'], $GLOBALS['options']['trp_settings'] );
        // 網站位址的路徑取自未經篩選的 home 選項：多語外掛依請求語言改寫 home_url() 時，drop-in 內容不能跟著改變。
        $GLOBALS['options']['home'] = 'https://store.example.test/~shop';
        $GLOBALS['options']['permalink_structure'] = '/%year%/%postname%.html';
        $homeConfig = Early::config( $settings, true );
        expect_same( [ '/~shop/', false ], [ $homeConfig['home_path'], array_key_exists( 'dotted_permalinks', $homeConfig ) ], 'Read the site path from the stored home option' );
        unset( $GLOBALS['options']['home'], $GLOBALS['options']['permalink_structure'] );
        expect_same( '/', Early::config( $settings, true )['home_path'], 'A root site' );
        // TranslatePress 在 /en/ 請求改寫 home_url()：drop-in 內容不變，maybeUpgrade() 不會重寫、也不會清除全站。
        $dropinBefore = (string) file_get_contents( $dropin );
        $epochBefore = Store::snapshot( $directory, $path );
        $GLOBALS['home_url_prefix'] = '/en';
        Early::maybeUpgrade( $settings );
        unset( $GLOBALS['home_url_prefix'] );
        expect_same( [ $dropinBefore, $epochBefore ], [ (string) file_get_contents( $dropin ), Store::snapshot( $directory, $path ) ], 'A language-prefixed home_url() never rewrites the drop-in or purges' );
        // TranslatePress 的 Multiple Domains 依請求的網域改寫 home_url()：drop-in 的主機取自 home 選項，語言網域的請求不改寫、不清除全站。
        $GLOBALS['options']['home'] = 'https://store.example.test';
        $GLOBALS['home_url_host'] = 'de.example.test';
        expect_same( 'store.example.test', Early::host(), 'Read the early cache host from the home option' );
        Early::maybeUpgrade( $settings );
        unset( $GLOBALS['home_url_host'] );
        // 這次請求不是 HTTPS（home_url() 是 http）時沒有提前快取的主機；命令列也一樣，sync() 因此不會在命令列改寫 drop-in。
        $GLOBALS['home_url_scheme'] = 'http';
        expect_same( '', Early::host(), 'A request over http has no early cache host' );
        $sapi->setValue( null, null );
        expect_same( '', Early::host(), 'Neither has a command line whose home_url() is http' );
        $sapi->setValue( null, 'fpm-fcgi' );
        unset( $GLOBALS['home_url_scheme'], $GLOBALS['options']['home'] );
        expect_same( [ $dropinBefore, $epochBefore ], [ (string) file_get_contents( $dropin ), Store::snapshot( $directory, $path ) ], 'A request on a language domain never rewrites the drop-in or purges' );
        Early::config( $settings, true );
        expect_same( true, str_contains( $code, "'cache_query'" ) && str_contains( $code, "'ys_ec_page'" ) && str_contains( $code, "'never_store_paths'" ), 'The drop-in carries the cached parameters and never-store paths' );
        Early::config( $settings, true );
        expect_same( false, str_contains( $code, "'woocommerce_items_in_cart'" ) && Early::sync( array_replace( $settings, [ 'serve_cart_visitors' => true ] ) ) && str_contains( (string) file_get_contents( $dropin ), "'woocommerce_items_in_cart'" ), 'Serving cart visitors removes the cart cookies from the deny list' );
        expect_same( true, Early::sync( $settings ), 'Restore the default cart policy' );
        // 重開瀏覽器後回訪、購物車仍有商品的顧客只剩 wp_woocommerce_session_（約保留兩天）：設定關閉時它與兩個購物車 cookie
        // 一起交給 WordPress，drop-in 的排除清單也要有它；開啟時三者都不在排除清單，照常送出快取頁面。
        $cartCookies = [ 'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_' ];
        $servedDeny = Early::config( array_replace( $settings, [ 'serve_cart_visitors' => true ] ), true )['deny_cookies'];
        expect_same( [ [], true, [] ], [ array_values( array_diff( $cartCookies, Early::config( $settings, true )['deny_cookies'] ) ),
            str_contains( (string) file_get_contents( $dropin ), "'wp_woocommerce_session_'" ), array_values( array_intersect( $cartCookies, $servedDeny ) ) ],
            'With cart serving off the WooCommerce session cookie is denied with the cart cookies; with it on none of them is' );
        // YS CART 的空購物車工作階段固定寫入讀取器設定；管理員在 Cookie 排除明列它或它的前綴時，改為一律交給 WordPress。
        expect_same( [ 'ys_ec_session' ], Early::config( $settings, true )['empty_cart_sessions'], 'Let the reader verify empty YS CART sessions' );
        foreach ( [ "ys_ec_session\n", "ys_ec_*\n", "ys_ec_session*\n" ] as $optOut ) {
            expect_same( [], Early::config( array_replace( $settings, [ 'exclude_cookies' => $optOut ] ), true )['empty_cart_sessions'], 'A cookie exclusion for the YS CART session opts out: ' . trim( $optOut ) );
        }
        expect_same( [ 'ys_ec_session' ], Early::config( array_replace( $settings, [ 'exclude_cookies' => "ys_ec_session_landing\n" ] ), true )['empty_cart_sessions'], 'A longer, unrelated exclusion keeps the default cart verified' );
        // 購物車有商品的 YS CART 訪客（serve_ys_cart_visitors）預設關閉。關著時 drop-in 裡沒有這一項：內容和以前的版本相同，更新外掛才留得住已存的頁面。
        expect_same( [ [], false ], [ Early::config( $settings, true )['marked_cart_sessions'], str_contains( $code, 'marked_cart_sessions' ) ], 'Shoppers of YS CART go to WordPress by default' );
        $shoppers = array_replace( $settings, [ 'serve_ys_cart_visitors' => true ] );
        expect_same( [ [ 'ys_ec_session' ], [] ], [ Early::config( $shoppers, true )['marked_cart_sessions'], Early::config( array_replace( $shoppers, [ 'exclude_cookies' => "ys_ec_session\n" ] ), true )['marked_cart_sessions'] ],
            'The setting admits marked sessions, unless the session cookie is excluded' );
        expect_same( [ true, true ], [ Early::sync( $shoppers ), str_contains( (string) file_get_contents( $dropin ), "'marked_cart_sessions'" ) ], 'The drop-in carries the setting' );
        expect_same( [ true, false ], [ Early::sync( $settings ), str_contains( (string) file_get_contents( $dropin ), 'marked_cart_sessions' ) ], 'and drops it again' );
        Early::config( $settings, true );
        expect_same( 36000, Early::ttl( $settings, $path ), 'Keep the configured 10-hour lifetime' );
        expect_same( 42900, Early::ttl( array_replace( $settings, [ 'ttl_seconds' => 604800 ] ), $path ), 'Cap lifetimes inside the nonce window' );
        expect_same( true, Early::sync( $settings ), 'Repeated sync on the same installed gate is successful' );
        expect_same( $old, Store::snapshot( $directory, $path ), 'Do not invalidate when an identical gate is already attached' );

        expect_same( true, Early::sync( array_replace( $settings, [ 'enabled' => false ] ) ), 'Detach on disabling local HTML' );
        expect_same( false, Early::owned(), 'Clear ownership while detached' );
        expect_same( '', file_get_contents( $dropin ), 'Restore the previous empty host drop-in' );
        expect_same( true, Early::invalidate( $path ), 'Accept a content-change signal while no early gate is attached' );
        expect_same( false, Early::owned(), 'An invalidation never reattaches the gate' );

        expect_same( true, Early::sync( $settings ), 'Reattach the reader' );
        $fresh = Store::snapshot( $directory, $path );
        expect_same( true, is_array( $fresh ) && $old !== $fresh, 'Reattachment must retire the previous generation' );
        expect_same( null, Store::read( $directory, $host, $path, $variant ), 'Do not serve the pre-detachment cached response' );
        expect_same( false, Store::write( $directory, $host, $path, $old, $headers, $previous, 300, $variant ), 'An in-flight response cannot publish under the retired snapshot' );
        expect_same( true, Store::write( $directory, $host, $path, $fresh, $headers, $current, 300, $variant ), 'The reattached reader can cache new content' );
        expect_same( $current, gzdecode( Store::read( $directory, $host, $path, $variant )['body'] ?? '' ), 'The new generation serves only the fresh content' );

        // 審查修正：drop-in 以新檔名呼叫讀取器並包上例外處理，外掛退回舊版時不會讓整站出錯。
        $code = (string) file_get_contents( $dropin );
        expect_same( true, str_contains( $code, 'early-cache.php' ), 'The drop-in calls the renamed reader' );
        expect_same( false, str_contains( $code, 'early-reader.php' ), 'The drop-in never calls the 0.1 reader file' );
        expect_same( true, str_contains( $code, 'catch ( \Throwable' ), 'The reader call is wrapped so a version mismatch falls back to WordPress' );
        // opcache 不重新檢查檔案時，清空或刪除 drop-in 之後仍會執行已編譯的版本：drop-in 先確認自己的檔案還有內容。
        expect_same( true, str_contains( $code, "if ( (int) @filesize( __FILE__ ) === 0 ) return;\n\$ysReader" ),
            'The drop-in stops when its own file was emptied or deleted, even from a stale opcode cache' );
        // 轉送主機的標頭指向語言網域時讀取器交給 WordPress：language_hosts 必須寫進 drop-in 傳給讀取器的設定（只放在 config() 到不了讀取器）。
        $GLOBALS['options']['trp_settings'] = [ 'trp-multiple-domains' => [ 'de_DE' => [ 'enabled' => true, 'domain' => 'https://DE.example.test' ] ] ];
        unset( $GLOBALS['option_cache']['trp_settings'] );
        expect_same( true, Early::sync( $settings ), 'Sync the reader on a site with a language domain' );
        $languageCode = (string) file_get_contents( $dropin );
        $readerArgs = substr( $languageCode, (int) strpos( $languageCode, '$ysRead( ' ) );
        expect_same( [ true, true ], [ str_contains( $readerArgs, "'language_hosts' => " ), str_contains( $readerArgs, "'de.example.test'" ) ],
            'The drop-in passes the language domains to the reader' );
        unset( $GLOBALS['options']['trp_settings'], $GLOBALS['option_cache']['trp_settings'] );
        expect_same( true, Early::sync( $settings ), 'Sync the reader again without the language domain' );
        // 迷你購物車片段的首頁路徑寫進 drop-in：只有網站首頁。TranslatePress 在自己的輸出緩衝裡處理語言首頁的回應（寫入端存到的是
        // 處理前的內容），所以 /en/ 不快取；預設語言也加子目錄時連首頁都不快取。
        $GLOBALS['options']['trp_settings'] = [ 'publish-languages' => [ 'zh_TW', 'en_US' ], 'default-language' => 'zh_TW', 'url-slugs' => [ 'zh_TW' => 'zh-tw', 'en_US' => 'EN' ] ];
        unset( $GLOBALS['option_cache']['trp_settings'] );
        expect_same( [ '/' ], Early::config( $settings, true )['fragments_homes'], 'Serve fragments on the home page only, not on TranslatePress language homes' );
        expect_same( true, Early::sync( $settings ) && str_contains( (string) file_get_contents( $dropin ), "'fragments_homes' => " ), 'The drop-in passes the fragment home paths to the reader' );
        $GLOBALS['options']['trp_settings']['add-subdirectory-to-default-language'] = 'yes';
        unset( $GLOBALS['option_cache']['trp_settings'] );
        expect_same( [], Early::config( $settings, true )['fragments_homes'], 'No fragments when the default language also has a subdirectory' );
        unset( $GLOBALS['options']['trp_settings'], $GLOBALS['option_cache']['trp_settings'] );
        expect_same( true, Early::sync( $settings ), 'Sync the reader again without TranslatePress' );
        // Polylang：語言由網址目錄或子網域決定、預設語言不帶前綴也不放在子網域時，網站網域上的 /?wc-ajax=… 一律是預設語言；
        // 每個語言一個網域時網站網域就是預設語言。語言由內容決定，或預設語言也帶前綴、也放在子網域時，網站網域上的網址不屬於
        // 任何語言，Polylang 依訪客的 cookie 或瀏覽器語言決定，不快取。
        foreach ( [ 'polylang/polylang.php', 'polylang-pro/polylang.php' ] as $plugin ) {
            $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ $plugin, 'woocommerce/woocommerce.php' ] ) ];
            foreach ( [ [ [ 'force_lang' => 1, 'hide_default' => 1 ], [ '/' ], 'a directory per language without one for the default language' ],
                [ [ 'force_lang' => 1, 'hide_default' => 0 ], [], 'a directory for the default language too' ],
                [ [ 'force_lang' => 0, 'hide_default' => 1 ], [], 'the language set from the content' ],
                [ [ 'force_lang' => 2, 'hide_default' => 1 ], [ '/' ], 'a subdomain per language without one for the default language' ],
                [ [ 'force_lang' => 2, 'hide_default' => 0 ], [], 'a subdomain for the default language too' ],
                [ [ 'force_lang' => 2 ], [], 'a subdomain per language without the default-language setting' ],
                [ [ 'force_lang' => 3, 'hide_default' => 0 ], [ '/' ], 'a domain per language' ],
                [ [ 'hide_default' => 1 ], [], 'settings without a URL mode' ] ] as [ $polylang, $homes, $label ] ) {
                $GLOBALS['options']['polylang'] = $polylang;
                unset( $GLOBALS['option_cache']['polylang'] );
                expect_same( $homes, Early::config( $settings, true )['fragments_homes'], $plugin . ' with ' . $label );
            }
        }
        // 設定還在，但 Polylang 已停用。
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'woocommerce/woocommerce.php' ] ) ];
        $GLOBALS['options']['polylang'] = [ 'force_lang' => 0, 'hide_default' => 1 ];
        unset( $GLOBALS['option_cache']['polylang'] );
        expect_same( [ '/' ], Early::config( $settings, true )['fragments_homes'], 'Leftover settings of a deactivated Polylang do not matter' );
        // 外掛清單無從判斷時，只有存在 Polylang 設定才受限制。
        unset( $GLOBALS['alloptions'], $GLOBALS['options']['polylang'], $GLOBALS['option_cache']['polylang'] );
        expect_same( [ '/' ], Early::config( $settings, true )['fragments_homes'], 'Without a plugin list or Polylang settings the home page keeps its fragments' );
        $GLOBALS['options']['polylang'] = [ 'force_lang' => 0, 'hide_default' => 1 ];
        expect_same( [], Early::config( $settings, true )['fragments_homes'], 'Without a plugin list, Polylang settings that pick the language per visitor turn fragments off' );
        unset( $GLOBALS['options']['polylang'], $GLOBALS['option_cache']['polylang'] );
        // Weglot：各語言的頁面都向 /?wc-ajax=… 要片段，它依 Referer 的語言翻譯，同一個網址對不同語言的訪客內容不同，不快取。
        // weglot_version 在啟用時寫入：外掛清單無從判斷時，有它才受限制。
        $GLOBALS['options']['weglot_version'] = '6.5.1';
        unset( $GLOBALS['option_cache']['weglot_version'] );
        foreach ( [ 'weglot listed' => [ [ 'active_plugins' => serialize( [ 'weglot/weglot.php', 'woocommerce/woocommerce.php' ] ) ], [] ],
            'weglot deactivated' => [ [ 'active_plugins' => serialize( [ 'woocommerce/woocommerce.php' ] ) ], [ '/' ] ],
            'no plugin list' => [ null, [] ] ] as $label => [ $list, $homes ] ) {
            if ( $list === null ) {
                unset( $GLOBALS['alloptions'] );
            } else {
                $GLOBALS['alloptions'] = $list;
            }
            expect_same( $homes, Early::config( $settings, true )['fragments_homes'], 'Weglot translates fragments by the page that asks for them: ' . $label );
        }
        unset( $GLOBALS['options']['weglot_version'], $GLOBALS['option_cache']['weglot_version'] );
        // 翻譯服務替某個語言抓原文頁時帶的標頭（Linguise、付費版 GTranslate）：網站啟用的語言各存一份，清單只依已存的設定決定。
        // Linguise 另外依 Referer 的語言翻譯迷你購物車片段，所以片段不快取。
        foreach ( [
            'Linguise' => [ 'linguise/linguise.php', 'linguise_options', [ 'default_language' => 'en', 'enabled_languages' => [ 'en', 'fr', 'zh-tw', '../x', 12, [ 'ar' ], 'hmn' ] ],
                [ 'HTTP_LINGUISE_ORIGINAL_LANGUAGE' => [ 'fr', 'zh-tw', 'hmn' ] ], [] ],
            'Linguise without languages' => [ 'linguise/linguise.php', 'linguise_options', [ 'default_language' => 'en' ], [ 'HTTP_LINGUISE_ORIGINAL_LANGUAGE' => [] ], [] ],
            'a deactivated Linguise' => [ 'woocommerce/woocommerce.php', 'linguise_options', [ 'default_language' => 'en', 'enabled_languages' => [ 'fr' ] ], [], [ '/' ] ],
            'GTranslate with translated directories' => [ 'gtranslate/gtranslate.php', 'GTranslate', [ 'pro_version' => 1, 'enterprise_version' => '', 'default_language' => 'en',
                'incl_langs' => [ 'en', 'fr', 'ja' ], 'fincl_langs' => [ 'fr', 'zh-CN' ] ], [ 'HTTP_X_GT_LANG' => [ 'fr', 'ja', 'zh-CN' ] ], [ '/' ] ],
            'GTranslate with translated domains' => [ 'gtranslate/gtranslate.php', 'GTranslate', [ 'pro_version' => '', 'enterprise_version' => 1, 'default_language' => 'ar',
                'incl_langs' => [ 'ar' ], 'fincl_langs' => [ 'ar', 'en' ] ], [ 'HTTP_X_GT_LANG' => [ 'en' ] ], [ '/' ] ],
            'a deactivated GTranslate' => [ 'woocommerce/woocommerce.php', 'GTranslate', [ 'pro_version' => 1, 'default_language' => 'en', 'incl_langs' => [ 'fr' ] ], [], [ '/' ] ],
            // 免費版在瀏覽器裡翻譯，沒有翻譯服務會來抓頁面。
            'the free GTranslate' => [ 'gtranslate/gtranslate.php', 'GTranslate', [ 'pro_version' => '', 'enterprise_version' => '', 'default_language' => 'en', 'incl_langs' => [ 'fr' ] ], [], [ '/' ] ],
        ] as $label => [ $plugin, $option, $stored, $languages, $homes ] ) {
            $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ $plugin, 'woocommerce/woocommerce.php' ] ) ];
            $GLOBALS['options'][ $option ] = $stored;
            unset( $GLOBALS['option_cache'][ $option ] );
            $config = Early::config( $settings, true );
            expect_same( [ $languages, $homes ], [ $config['translation_headers'], $config['fragments_homes'] ], 'The languages a translation service fetches with ' . $label );
            if ( $label === 'Linguise' ) {
                expect_same( true, Early::sync( $settings ), 'Sync the reader on a Linguise site' );
                $readerArgs = (string) file_get_contents( $dropin );
                $readerArgs = substr( $readerArgs, (int) strpos( $readerArgs, '$ysRead( ' ) );
                expect_same( [ true, true, false ], [ str_contains( $readerArgs, "'HTTP_LINGUISE_ORIGINAL_LANGUAGE' => " ), str_contains( $readerArgs, "'zh-tw'" ), str_contains( $readerArgs, '../x' ) ],
                    'The drop-in passes the languages to the reader' );
            }
            unset( $GLOBALS['options'][ $option ], $GLOBALS['option_cache'][ $option ] );
        }
        unset( $GLOBALS['alloptions'] );
        expect_same( [ [], [ '/' ] ], [ Early::config( $settings, true )['translation_headers'], Early::config( $settings, true )['fragments_homes'] ], 'Without a plugin list or their settings nothing changes' );
        expect_same( true, Early::sync( $settings ), 'Sync the reader again without Polylang' );

        // 審查修正：/tmp（tmpfs）清空後自動重建儲存區，清除時不再卸下 drop-in。
        $wipe = static function ( string $path ): void {
            if ( ! is_dir( $path ) ) {
                return;
            }
            $items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
            foreach ( $items as $item ) {
                $item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
            }
            rmdir( $path );
        };
        $resetStore = static function (): void {
            $property = new ReflectionProperty( Early::class, 'storeReady' );
            if ( PHP_VERSION_ID < 80100 ) {
                $property->setAccessible( true );
            }
            $property->setValue( null, null );
        };
        expect_same( true, Store::write( $directory, $host, $path, Store::snapshot( $directory, $path ), $headers, $current, 300, $variant ), 'Seed an entry before the wipe' );
        $wipe( $directory );
        $resetStore();
        expect_same( true, Early::active( $settings ), 'The early cache heals itself after /tmp is wiped' );
        expect_same( true, is_array( Store::snapshot( $directory, $path ) ), 'The store directory, lock and epoch are recreated' );
        expect_same( null, Store::read( $directory, $host, $path, $variant ), 'Nothing from before the wipe is served' );
        $wipe( $directory );
        $resetStore();
        expect_same( true, Early::invalidate( $path ), 'A purge with a missing store succeeds' );
        expect_same( true, Early::owned(), 'A purge with a missing store keeps the drop-in' );
        expect_same( true, is_array( Store::snapshot( $directory, $path ) ), 'The purge recreated the store' );

        // 審查修正：清不掉而卸下 drop-in 之後（例如 WP-CLI 以別的使用者執行，存取不到網頁建立的儲存區），
        // 下一個網頁請求自動重新接上，換一個世代並清除全站，不必等管理員重新儲存設定。
        $setDirectory = static function ( ?string $value ): void {
            $property = new ReflectionProperty( Early::class, 'directory' );
            if ( PHP_VERSION_ID < 80100 ) {
                $property->setAccessible( true );
            }
            $property->setValue( null, $value );
        };
        expect_same( true, Store::write( $directory, $host, $path, Store::snapshot( $directory, $path ), $headers, $previous, 300, $variant ), 'Seed an entry before the failed purge' );
        $setDirectory( $dropin . DIRECTORY_SEPARATOR . 'early' );
        $resetStore();
        expect_same( true, Early::invalidate( $path ), 'A purge that cannot reach the store detaches the reader' );
        $setDirectory( null );
        $resetStore();
        $detachedAt = $GLOBALS['options'][ Early::REATTACH_OPTION ] ?? null;
        expect_same( [ false, true, true ], [ Early::owned(), is_int( $detachedAt ) && $detachedAt >= time() - 5, ( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ?? null ) === $detachedAt ],
            'Remember when the reader was detached, in an autoloaded option' );
        // 卸下後先等一段時間：長時間的命令列工作一再清除時，不會每清一次就接回並清除全站（這段期間由 WordPress 內的本機快取送出）。
        Early::maybeUpgrade( $settings );
        expect_same( false, Early::owned(), 'Wait a while after the reader was detached' );
        update_option( Early::REATTACH_OPTION, time() - 301, true );
        $purges = \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges;
        Early::maybeUpgrade( $settings );
        expect_same( [ true, false, false ], [ Early::owned(), isset( $GLOBALS['options'][ Early::REATTACH_OPTION ] ), isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ) ],
            'After the wait the next web request reattaches the reader and forgets the record' );
        expect_same( $code, file_get_contents( $dropin ), 'The reattached drop-in is the current one' );
        expect_same( $purges + 1, \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges, 'Reattaching purges the whole site so preloading refills it' );
        expect_same( null, Store::read( $directory, $host, $path, $variant ), 'Nothing from before the failed purge is served after reattaching' );
        // 同一個程序再卸下一次：網頁請求已接回並刪掉紀錄，這個程序的選項快取卻還留著舊值，update_option() 會以為選項還在而只做 UPDATE。
        $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] = time() - 1000;
        $setDirectory( $dropin . DIRECTORY_SEPARATOR . 'early' );
        $resetStore();
        expect_same( true, Early::invalidate( $path ), 'A second purge from the same process that cannot reach the store detaches again' );
        $setDirectory( null );
        $resetStore();
        expect_same( [ false, true ], [ Early::owned(), is_int( $GLOBALS['options'][ Early::REATTACH_OPTION ] ?? null ) && $GLOBALS['options'][ Early::REATTACH_OPTION ] >= time() - 5 ],
            'The record is written again even though this process cached an old value' );
        // 接不上時每 5 分鐘最多重試一次；設定不再要求早期快取時直接忘掉紀錄。
        Early::maybeUpgrade( $settings );
        expect_same( false, Early::owned(), 'Wait before retrying a recent attempt' );
        update_option( Early::REATTACH_OPTION, time() - 301, true );
        Early::maybeUpgrade( $settings );
        expect_same( [ true, false ], [ Early::owned(), isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ) ], 'Retry once the wait is over' );
        // 記下之後系統時鐘調回來過，時間在未來：分不出等了多久，當作等夠了，不會停到時鐘走到那個時間。
        Early::remove();
        update_option( Early::REATTACH_OPTION, time() + 7200, true );
        Early::maybeUpgrade( $settings );
        expect_same( [ true, false ], [ Early::owned(), isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ) ], 'A record from the future does not hold the reader back' );
        // 卸下 drop-in 的命令列用不到網頁的物件快取（Redis）：接回紀錄只寫進了資料庫，網頁讀的整批選項裡沒有。drop-in 該在卻不在時向資料庫確認，
        // 才不會一直停在沒有提前快取的狀態。沒有物件快取時整批選項就是從資料庫讀的，不必多查。
        $missed = static function ( int $time ) use ( $settings ): array {
            Early::remove();
            $GLOBALS['options'][ Early::REATTACH_OPTION ] = $time;
            unset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] );
            $GLOBALS['wpdb']->asked = 0;
            Early::maybeUpgrade( $settings );
            return [ Early::owned(), $GLOBALS['wpdb']->asked ];
        };
        expect_same( [ false, 0 ], $missed( time() - 301 ), 'Without an object cache nothing more is asked' );
        $GLOBALS['external_cache'] = true;
        expect_same( [ false, 1 ], $missed( time() - 200 ), 'A record that only the database has: the wait is the same' );
        expect_same( [ true, 1, false ], [ ...$missed( time() - 301 ), isset( $GLOBALS['options'][ Early::REATTACH_OPTION ] ) ], 'and after it the reader is attached again' );
        Early::maybeUpgrade( $settings );
        expect_same( 1, $GLOBALS['wpdb']->asked, 'With the reader attached nobody asks the database' );
        expect_same( true, Early::remove(), 'Detach without a record' );
        Early::maybeUpgrade( array_replace( $settings, [ 'early' => false ] ) );
        expect_same( 1, $GLOBALS['wpdb']->asked, 'nor when the early cache is not wanted' );
        Early::maybeUpgrade( $settings );
        expect_same( [ false, 2 ], [ Early::owned(), $GLOBALS['wpdb']->asked ], 'Without a record anywhere a missing drop-in is left alone' );
        // 這個請求本來就接不上時不問資料庫：這種網站（例如另一個外掛的 advanced-cache.php 在運作、網站位址沒有 HTTPS）每個請求都會走到這裡。
        $GLOBALS['options'][ Early::REATTACH_OPTION ] = time() - 301;
        foreach ( [ 'another page cache runs' => [ 'blocking', 'other-cache' ], 'the address has no HTTPS' => [ 'home_url_scheme', 'http' ], 'the site is a network' => [ 'multisite', true ], 'wp-content cannot be written' => [ 'locked', true ] ] as $label => [ $name, $value ] ) {
            $GLOBALS[ $name ] = $value;
            Early::maybeUpgrade( $settings );
            unset( $GLOBALS[ $name ] );
            expect_same( [ false, 2 ], [ Early::owned(), $GLOBALS['wpdb']->asked ], 'Nothing is asked while ' . $label );
        }
        $setDirectory( '' );
        Early::maybeUpgrade( $settings );
        $setDirectory( null );
        $resetStore();
        expect_same( [ false, 2 ], [ Early::owned(), $GLOBALS['wpdb']->asked ], 'Nothing is asked without a cache folder' );
        // 後台頁面：命令列剛卸下、紀錄只在資料庫時，不能把等待時間蓋成 0（下一個請求就會接上並清除全站）。
        $noted = $GLOBALS['options'][ Early::REATTACH_OPTION ] = time() - 200;
        expect_same( [ false, $noted, false ], [ Early::attachIfDetached( $settings ), $GLOBALS['options'][ Early::REATTACH_OPTION ], isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ) ],
            'An administrator keeps the wait that only the database knows' );
        unset( $GLOBALS['options'][ Early::REATTACH_OPTION ] );
        expect_same( [ true, 0 ], [ Early::attachIfDetached( $settings ), $GLOBALS['options'][ Early::REATTACH_OPTION ] ?? null ], 'and without a record the next request may attach' );
        unset( $GLOBALS['options'][ Early::REATTACH_OPTION ], $GLOBALS['alloptions'][ Early::REATTACH_OPTION ], $GLOBALS['external_cache'] );
        expect_same( true, Early::sync( $settings ), 'Attach for the following checks' );
        expect_same( true, Early::remove(), 'Detach again' );
        update_option( Early::REATTACH_OPTION, 0, true );
        Early::maybeUpgrade( array_replace( $settings, [ 'early' => false ] ) );
        expect_same( [ false, false ], [ Early::owned(), isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ) ], 'Forget the record when the early cache is no longer wanted' );
        // wp-content 不能寫入時接不上：不每 5 分鐘試一次、改一次資料庫；能寫入之後下一個請求就接上。
        $waited = time() - 301;
        update_option( Early::REATTACH_OPTION, $waited, true );
        $GLOBALS['locked'] = true;
        Early::maybeUpgrade( $settings );
        unset( $GLOBALS['locked'] );
        expect_same( [ false, $waited ], [ Early::owned(), $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ?? null ], 'Nothing is tried while wp-content cannot be written' );
        Early::maybeUpgrade( $settings );
        expect_same( [ true, false ], [ Early::owned(), isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ) ], 'and the reader is attached as soon as it can' );
        expect_same( true, Early::remove(), 'Detach for the following checks' );
        Early::maybeUpgrade( $settings );
        expect_same( false, Early::owned(), 'Without the record a missing drop-in is left alone' );
        expect_same( true, Early::sync( $settings ), 'Reattach for the following checks' );

        // wp-config.php 剛開啟 WP_CACHE（attachSoon() 把紀錄記成 0）：本來就接不上的請求（沒有 HTTPS；WP_CACHE 仍是 false 的在最前面測過）
        // 不佔用這次機會，下一個能接上的請求立刻接上，不必等 5 分鐘。
        expect_same( true, Early::remove(), 'Detach before WP_CACHE is turned on' );
        Early::attachSoon();
        $GLOBALS['home_url_scheme'] = 'http';
        Early::maybeUpgrade( $settings );
        unset( $GLOBALS['home_url_scheme'] );
        expect_same( [ false, 0 ], [ Early::owned(), $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ?? null ], 'A request without HTTPS does not use up the attach' );
        Early::maybeUpgrade( $settings );
        expect_same( [ true, false ], [ Early::owned(), isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ) ], 'The next HTTPS request attaches right away' );

        // 卸下期間又有清不到儲存區的清除（長時間的命令列工作，directory() 是空字串）：等待從最近一次這種清除起算，最多每分鐘寫一次。
        $setDirectory( '' );
        $resetStore();
        expect_same( [ true, false ], [ Early::invalidate( $path ), Early::owned() ], 'A purge that cannot reach the store detaches the reader' );
        update_option( Early::REATTACH_OPTION, time() - 290, true );
        expect_same( true, Early::invalidate( $path ), 'Another purge that cannot reach the store while the reader is detached' );
        $refreshed = $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ?? 0;
        expect_same( true, $refreshed >= time() - 5, 'The wait restarts from the latest purge that could not reach the store' );
        update_option( Early::REATTACH_OPTION, $refreshed - 30, true );
        expect_same( true, Early::invalidate( $path ), 'A purge half a minute later' );
        expect_same( $refreshed - 30, $GLOBALS['alloptions'][ Early::REATTACH_OPTION ], 'The record is written at most once a minute' );
        $setDirectory( null );
        $resetStore();
        update_option( Early::REATTACH_OPTION, time() - 290, true );
        expect_same( true, Early::invalidate( $path ), 'A purge from a process that can reach the store while the reader is detached' );
        expect_same( true, $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] <= time() - 290, 'A process that can reach the store does not delay reattaching' );
        update_option( Early::REATTACH_OPTION, time() - 301, true );
        Early::maybeUpgrade( $settings );
        expect_same( [ true, false ], [ Early::owned(), isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ) ], 'Reattach once the purges stopped' );

        // 另一個頁面快取開始運作（例如在 SiteGround 開啟動態快取：只改選項，不動 advanced-cache.php）：目前版本的 drop-in 也卸下，
        // 讀取器不再送出舊頁面、預載停止。阻擋期間不改寫接回紀錄；關閉後等待時間過了，下一個網頁請求接回並清除全站。
        expect_same( $code, file_get_contents( $dropin ), 'Fixture: the current drop-in is attached' );
        $GLOBALS['blocking'] = 'sg-cachepress';
        Early::maybeUpgrade( $settings );
        $blockedAt = $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ?? null;
        expect_same( [ false, false, true ], [ Early::owned(), Early::active( $settings ), is_int( $blockedAt ) && $blockedAt >= time() - 5 ],
            'Another page cache detaches the current drop-in and records when' );
        $waited = time() - 301;
        update_option( Early::REATTACH_OPTION, $waited, true );
        Early::maybeUpgrade( $settings );
        expect_same( [ false, $waited ], [ Early::owned(), $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ?? null ], 'While it runs the record is left alone' );
        unset( $GLOBALS['blocking'] );
        $purges = \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges;
        Early::maybeUpgrade( $settings );
        expect_same( [ true, false, $purges + 1 ], [ Early::owned(), isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ), \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges ],
            'Once it is off the next web request reattaches the reader and purges the whole site' );
        expect_same( 'attached', \YangSheep\Cache\Database\YSCacheSettingsRepo::$reason, 'and says why' );

        // 網頁請求接回之後、刪除紀錄之前，命令列剛好又卸下了 drop-in 並在同一秒寫入紀錄：補寫紀錄，之後的網頁請求才會再接回。
        expect_same( true, Early::remove(), 'Detach before the race' );
        update_option( Early::REATTACH_OPTION, time() - 301, true );
        $GLOBALS['before_delete_option'] = static function () use ( $dropin ): void {
            unset( $GLOBALS['before_delete_option'] );
            file_put_contents( $dropin, '' );
            update_option( Early::REATTACH_OPTION, time(), true );
        };
        Early::maybeUpgrade( $settings );
        expect_same( [ false, true ], [ Early::owned(), isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ) ], 'A detach that raced with reattaching keeps its record' );
        update_option( Early::REATTACH_OPTION, time() - 301, true );
        Early::maybeUpgrade( $settings );
        expect_same( true, Early::owned(), 'The next web request after the wait reattaches' );

        // 網站管理員照設定頁的說明自己開啟 WP_CACHE，或刪掉別的外掛留下的 advanced-cache.php：drop-in 不在、也沒有接回紀錄。
        // 後台載入時（YSCacheWpConfig::run()）記成 0，下一個網頁請求接上，不必再存一次設定。
        expect_same( false, Early::attachIfDetached( $settings ), 'An attached drop-in needs nothing' );
        expect_same( true, Early::remove(), 'Detach without a record, as before WP_CACHE was turned on by hand' );
        Early::maybeUpgrade( $settings );
        expect_same( [ false, false ], [ Early::owned(), isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ) ], 'Fixture: without a record nothing attaches' );
        $GLOBALS['blocking'] = 'wp-rocket';
        expect_same( [ false, false ], [ Early::attachIfDetached( $settings ), isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ) ], 'Not while another page cache runs' );
        unset( $GLOBALS['blocking'] );
        file_put_contents( $dropin, "<?php // another cache plugin\n" );
        expect_same( [ false, false ], [ Early::attachIfDetached( $settings ), isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ) ], 'Not while another plugin\'s drop-in is there' );
        unlink( $dropin );
        expect_same( false, Early::attachIfDetached( array_replace( $settings, [ 'early' => false ] ) ), 'Not when the early cache is off' );
        $GLOBALS['home_url_scheme'] = 'http';
        expect_same( false, Early::attachIfDetached( $settings ), 'Not without HTTPS' );
        unset( $GLOBALS['home_url_scheme'] );
        expect_same( [ true, 0 ], [ Early::attachIfDetached( $settings ), $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ?? null ], 'A missing drop-in is left to the next request' );
        $purges = \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges;
        Early::maybeUpgrade( $settings );
        expect_same( [ true, false, $purges + 1 ], [ Early::owned(), isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ), \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges ],
            'The next web request attaches it and purges the whole site' );
        // 已有紀錄（命令列清不到儲存區而卸下）時不覆寫，等待照舊。
        expect_same( true, Early::remove(), 'Detach again, as a purge that cannot reach the store does' );
        $recent = time() - 10;
        update_option( Early::REATTACH_OPTION, $recent, true );
        expect_same( [ false, $recent ], [ Early::attachIfDetached( $settings ), $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ?? null ], 'An existing record keeps its wait' );
        update_option( Early::REATTACH_OPTION, time() - 301, true );
        Early::maybeUpgrade( $settings );
        expect_same( true, Early::owned(), 'Reattached once the wait is over' );

        // 儲存區根本不存在（重開機清空 /tmp 之後、網頁請求還沒建立它），這個程序也不建立它（以其他使用者執行的命令列）：
        // 沒有東西可清，drop-in 照常接著；下一個網頁請求建立儲存區。
        $wipe( dirname( $directory ) );
        $setDirectory( '' );
        $resetStore();
        expect_same( [ true, true, false ], [ Early::invalidate( $path ), Early::owned(), isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ) ],
            'With no store at all a purge has nothing to clear and keeps the reader' );
        $setDirectory( null );
        $resetStore();
        expect_same( true, Early::active( $settings ), 'The next web request creates the store again' );

        // 審查修正：drop-in 與目前設定不一致時，maybeUpgrade() 自動重新同步（例如 TranslatePress 網址、排除規則或外掛版本改變）。
        expect_same( true, file_put_contents( $dropin, $code . "// stale\n" ) > 0, 'Simulate a stale drop-in' );
        $beforeResync = Store::snapshot( $directory, $path );
        $purges = \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges;
        Early::maybeUpgrade( $settings );
        expect_same( $code, file_get_contents( $dropin ), 'maybeUpgrade rewrites a drop-in that no longer matches the settings' );
        expect_same( $purges + 1, \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges, 'A settings drift purges the whole site once' );
        expect_same( 'rules', \YangSheep\Cache\Database\YSCacheSettingsRepo::$reason, 'and says that only the rules differ' );
        expect_same( true, $beforeResync !== Store::snapshot( $directory, $path ), 'Entries from before the drift are retired' );
        Early::maybeUpgrade( $settings );
        expect_same( $purges + 1, \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges, 'A matching drop-in causes no further purges' );
        Early::maybeUpgrade( array_replace( $settings, [ 'exclude_cookies' => "another_session_*\n" ] ) );
        expect_same( true, str_contains( (string) file_get_contents( $dropin ), "'another_session_'" ), 'A settings change reaches the drop-in without a manual save' );
        Early::maybeUpgrade( $settings );
        // 更新外掛：drop-in 只差外掛版本號，已存頁面的版本（PAGES_VERSION）相同時，只改寫 drop-in，不清全站。其他情況照樣清除。
        $line = static fn ( int $pages, string $version ): string => "// YS CACHE early cache v$pages $version\n";
        expect_same( 1, substr_count( $code, "\n" . $line( Early::PAGES_VERSION, YS_CACHE_VERSION ) ), 'The drop-in names the version of the stored pages and of the plugin' );
        // drop-in 的內容（三個檔案路徑、版本號與由它們算出的編號除外）鎖在這裡：改了任何一個字，每個網站更新時都會清除全站。真的要改時，
        // PAGES_VERSION 加 1，再換掉這個值；只是多排除一個 cookie，放進 YSCacheEarlyRequest::LATER_COOKIES，由讀取器自己看。
        $paths = array_map( static fn ( string $file ): string => var_export( $file, true ), [ (string) realpath( YS_CACHE_DIR . 'templates/early-cache.php' ), $directory, Early::policyFile() ] );
        $plain = str_replace( [ ...$paths, $line( Early::PAGES_VERSION, YS_CACHE_VERSION ), Early::dropinId( $code ) ], '', $code, $replaced );
        expect_same( [ 6, 5, 'f590e9a6434f7c13acea697f4061816f' ], [ $replaced, Early::PAGES_VERSION, md5( $plain ) ], 'An update leaves the drop-in as it is, so that the stored pages stay' );
        $written = static function ( string $version, string $more = '', int $pages = Early::PAGES_VERSION ) use ( $code, $line ): string {
            $other = str_replace( $line( Early::PAGES_VERSION, YS_CACHE_VERSION ), $line( $pages, $version ) . $more, $code );
            return str_replace( Early::dropinId( $code ), Early::dropinId( $other ), $other );
        };
        foreach ( [
            'that stores the same pages'                     => [ $written( '0.2.0-beta.15' ), 0 ],
            'that stores other pages than before'            => [ $written( '0.2.0-beta.15', '', Early::PAGES_VERSION - 1 ), 1 ],
            'from before the pages had a version of their own' => [ $written( '0.2.0-beta.14' ), 1 ],
            'back from a newer version'                      => [ $written( '99.0.0' ), 1 ],
            'back from a newer version with other pages'     => [ $written( '99.0.0', '', Early::PAGES_VERSION + 1 ), 1 ],
            'from an unknown version'                        => [ $written( '' ), 1 ],
            'with another difference besides the version'    => [ $written( '0.2.0-beta.15', "// Another line\n" ), 1 ],
            'with a difference after the reader call'        => [ $written( '0.2.0-beta.15' ) . "// Another line\n", 1 ],
        ] as $label => [ $older, $cleared ] ) {
            file_put_contents( $dropin, $older );
            $before = Store::snapshot( $directory, $path );
            $purges = \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges;
            \YangSheep\Cache\YSCacheClears::$records = [];
            Early::maybeUpgrade( $settings );
            expect_same( [ true, $cleared, $cleared === 0 ], [ file_get_contents( $dropin ) === $code, \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges - $purges,
                Store::snapshot( $directory, $path ) === $before ], 'An update ' . $label );
            expect_same( $cleared ? [ 'updated' ] : [], \YangSheep\Cache\YSCacheClears::$records, 'The reason of an update ' . $label );
        }

        // 清除一頁時儲存區不得不連全站一起清（逐頁清除的標記滿了，或寫不進去）：也記下，原因是儲存區說的那一種。只清一頁的不記。
        $group = hash( 'sha256', Store::groupPath( '/one-more-page/' ) );
        $bucket = $directory . '/' . substr( $group, 0, 2 );
        foreach ( [ 'a purged page' => [ null, [] ], 'too many purged pages' => [ 256, [ 'pages' ] ], 'a page whose mark cannot be written' => [ 0, [ 'folder' ] ], 'the next page' => [ null, [] ] ] as $label => [ $marks, $records ] ) {
            is_dir( $bucket ) || mkdir( $bucket, 0700 );
            array_map( 'unlink', glob( $bucket . '/*.generation' ) ?: [] );
            for ( $i = 0; $i < (int) $marks; $i++ ) {
                file_put_contents( $mark = $bucket . '/' . substr( $group, 0, 2 ) . hash( 'sha256', 'mark ' . $i ) . '.generation', md5( (string) $i ) );
                chmod( $mark, 0600 );
            }
            if ( $marks === 0 ) {
                mkdir( $bucket . '/' . $group . '.generation' );
            }
            $before = Store::snapshot( $directory, '/' );
            \YangSheep\Cache\YSCacheClears::$records = [];
            expect_same( [ true, $records !== [], $records ], [ Early::invalidate( '/one-more-page/' ), Store::snapshot( $directory, '/' ) !== $before, \YangSheep\Cache\YSCacheClears::$records ], 'The list after ' . $label );
            if ( $marks === 0 ) {
                rmdir( $bucket . '/' . $group . '.generation' );
            }
        }

        // 語言建議清單：這次請求沒有載入 TranslatePress 或 YS TP Addons 時沿用最近一次算出的清單，drop-in 不會來回改寫、清除全站。
        $GLOBALS['options']['trp_settings'] = [ 'publish-languages' => [ 'zh_HK', 'en_US' ], 'default-language' => 'zh_HK', 'url-slugs' => [ 'zh_HK' => 'zh-hk', 'en_US' => 'en' ] ];
        expect_same( [], Early::config( $settings, true )['languages'], 'No language variants before the translation plugins reported any' );
        $GLOBALS['options'][ Early::LANGUAGES_OPTION ] = [ 'languages' => [ 'zh_HK', 'en_US' ], 'plugins' => [] ];
        expect_same( [ 'zh_HK', 'en_US' ], Early::config( $settings, true )['languages'], 'Reuse the saved language list on requests without the translation plugins' );
        Early::maybeUpgrade( $settings );
        $purges = \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges;
        Early::maybeUpgrade( $settings );
        expect_same( $purges, \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges, 'The saved list keeps the drop-in stable across requests' );
        // 存下清單的外掛要仍然列在未經篩選的 active_plugins、資料夾也還在，才沿用：靜默停用或直接刪除資料夾後不再分語言。
        define( 'WP_PLUGIN_DIR', $root . '/plugins' );
        expect_same( true, mkdir( WP_PLUGIN_DIR . '/translatepress-multilingual', 0700, true ), 'Create the plugin folder fixture' );
        $GLOBALS['options'][ Early::LANGUAGES_OPTION ] = [ 'languages' => [ 'zh_HK', 'en_US' ], 'plugins' => [ 'translatepress-multilingual' ] ];
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'translatepress-multilingual/index.php', 'ys-cache/ys-cache.php' ] ) ];
        expect_same( [ 'zh_HK', 'en_US' ], Early::config( $settings, true )['languages'], 'Reuse the list while its plugins stay active, even when a request filters them out' );
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'ys-cache/ys-cache.php' ] ) ];
        expect_same( [], Early::config( $settings, true )['languages'], 'Drop the list once its plugin is no longer active' );
        // active_plugins 沒有自動載入時無從判斷：資料夾還在就沿用，不讓 drop-in 來回改寫。
        $GLOBALS['alloptions'] = [];
        expect_same( [ 'zh_HK', 'en_US' ], Early::config( $settings, true )['languages'], 'Reuse the list when the plugin list cannot be read' );
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'translatepress-multilingual/index.php' ] ) ];
        rmdir( WP_PLUGIN_DIR . '/translatepress-multilingual' );
        expect_same( [], Early::config( $settings, true )['languages'], 'Drop the list once its plugin folder is gone' );
        $GLOBALS['options'][ Early::LANGUAGES_OPTION ] = [ 'languages' => [ 'zh_HK', 'en_US' ], 'plugins' => [] ];
        Early::maybeUpgrade( $settings );
        $purges = \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges;
        // 外掛類別從外掛目錄載入：只記下現在就列在 active_plugins 的資料夾。由 mu-plugin 強制載入、沒有列在清單裡的外掛不記下，沿用時也不檢查。
        expect_same( true, mkdir( WP_PLUGIN_DIR . '/translatepress-multilingual', 0700, true ) && mkdir( WP_PLUGIN_DIR . '/ys-tp-forced', 0700, true ), 'Create the plugin file fixtures' );
        // TranslatePress 的網址轉換：en_US 在主機後面加上 /en，預設語言不變；$GLOBALS['trp_translate_page'] 模擬 SEO Pack 把分頁前綴翻成 seite。
        file_put_contents( WP_PLUGIN_DIR . '/translatepress-multilingual/fixture-trp.php', "<?php\n"
            . "final class FixtureTrpConverter { public function get_url_for_language( \$language, \$url, \$tag ) { if ( \$language !== 'en_US' ) { return \$url; } if ( ! empty( \$GLOBALS['trp_hidden'] ) ) { return 'https://store.example.test/en/?page_id=51'; } \$url = preg_replace( '~^(https://[^/]+)~', '\$1/en', \$url ); return empty( \$GLOBALS['trp_translate_page'] ) ? \$url : str_replace( '/page/', '/seite/', \$url ); } }\n"
            . "final class FixtureTrpPlugin { public static function get_trp_instance(): self { return new self(); } public function get_component( \$name ) { return \$name === 'url_converter' ? new FixtureTrpConverter() : null; } }\n" );
        file_put_contents( WP_PLUGIN_DIR . '/ys-tp-forced/fixture-modules.php', "<?php\nfinal class FixtureTpModulesPlugin { public static function is_enabled( string \$module ): bool { return \$module === 'auto_detect' && ! empty( \$GLOBALS['tp_auto_detect'] ); } }\n" );
        require WP_PLUGIN_DIR . '/translatepress-multilingual/fixture-trp.php';
        require WP_PLUGIN_DIR . '/ys-tp-forced/fixture-modules.php';
        class_alias( 'FixtureTpModulesPlugin', 'YangSheep\TPAddons\Support\YSTPAddonsModules' );
        class_alias( 'FixtureTrpPlugin', 'TRP_Translate_Press' );
        $GLOBALS['tp_auto_detect'] = true;
        Early::maybeUpgrade( $settings );
        expect_same( $purges, \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges, 'Loading the plugins with the same languages changes nothing' );
        expect_same( [ 'languages' => [ 'zh_HK', 'en_US' ], 'plugins' => [ 'translatepress-multilingual' ] ], $GLOBALS['options'][ Early::LANGUAGES_OPTION ] ?? null,
            'Record only plugin folders that are listed as active right now' );
        $GLOBALS['tp_auto_detect'] = false;
        expect_same( [], Early::config( $settings, true )['languages'], 'Turning the language suggestion off empties the list' );
        expect_same( [ 'languages' => [], 'plugins' => [ 'translatepress-multilingual' ] ], $GLOBALS['options'][ Early::LANGUAGES_OPTION ] ?? null, 'Save the new list for requests without the plugins' );
        Early::maybeUpgrade( $settings );
        // 單純啟用或調整外掛順序時保留紀錄；有外掛被移除才清掉，讓下一個請求重新判斷。
        Early::activePluginsChanged( [ 'a/a.php', 'b/b.php' ], [ 'b/b.php', 'a/a.php', 'c/c.php' ] );
        expect_same( true, isset( $GLOBALS['options'][ Early::LANGUAGES_OPTION ] ), 'Keep the record when plugins are only added or reordered' );
        Early::activePluginsChanged( [ 'a/a.php', 'b/b.php' ] );
        Early::activePluginsChanged( [ 'a/a.php', 'b/b.php' ], null );
        expect_same( true, isset( $GLOBALS['options'][ Early::LANGUAGES_OPTION ] ), 'Keep the record when the new list is not given' );
        Early::activePluginsChanged( [ 'a/a.php', 'b/b.php' ], [ 'b/b.php' ] );
        expect_same( false, isset( $GLOBALS['options'][ Early::LANGUAGES_OPTION ] ), 'Clear the record when a plugin is removed' );

        // YS CART 的商品與分類下架、刪除或停用時，不論「自動清除」設定都清掉它們自己的網址（讀取器在 WordPress 檢查狀態前送出）。
        $GLOBALS['hooks'] = [];
        Early::observeChanges();
        // 維護模式、即將推出與全站密碼外掛的開關：訪客看到的每一頁都換了，清除全站。這些外掛的其他選項不清（CMP 的訂閱名單由訪客寫入）。
        foreach ( [ 'elementor_maintenance_mode_mode' => true, 'elementor_maintenance_mode_template_id' => true, 'elementor_maintenance_mode_exclude_mode' => false,
            'elementor_safe_mode' => false, 'wpmm_settings' => true, 'seedprod_settings' => true, 'mtnc-options' => true, 'maintenance_options' => true,
            'ucp_options' => true, 'signals_csmm_options' => true, 'niteoCS_status' => true, 'niteoCS_activation' => true, 'wp_maintenance_active' => true,
            'password_protected_status' => true, 'jr_ps_settings' => true, 'members_settings' => true, 'niteoCS_subscribers_list' => false,
            'ucp_notices' => false, 'wpmm_settings_redirect' => false,
            // 固定網址結構：副本記著另一種結尾斜線要轉到哪裡，結構改了就會轉到舊的寫法。分類與標籤的基底不影響它。
            'permalink_structure' => true, 'category_base' => false ] as $option => $purges ) {
            $beforeOption = Store::snapshot( $directory, $path );
            \YangSheep\Cache\YSCacheClears::$records = [];
            run_hook( 'updated_option', [ $option ] );
            expect_same( $purges, $beforeOption !== Store::snapshot( $directory, $path ), 'Saving ' . $option );
            expect_same( $purges ? [ 'hook ' . $option ] : [], \YangSheep\Cache\YSCacheClears::$records, 'The reason names the option ' . $option );
        }
        foreach ( [ null, false, [ 'permalink_structure' ], new stdClass() ] as $lost ) {
            $beforeOption = Store::snapshot( $directory, $path );
            run_hook( 'updated_option', [ $lost ] );
            expect_same( $beforeOption, Store::snapshot( $directory, $path ), 'An option name that is not text clears nothing' );
        }
        // Polylang 的設定與語言（language 分類）：讀取器依副本裡記下的預設語言與語言清單送出首頁，改了就清除提前快取（關閉自動清除時也一樣）。
        // 新增語言時 polylang 選項不一定改變。一般分類照「自動清除」設定處理。
        foreach ( [ [ 'updated_option', [ 'polylang' ], true ], [ 'created_term', [ 5, 5, 'language', [] ], true ], [ 'edited_term', [ 5, 5, 'language', [] ], true ],
            [ 'delete_term', [ 5, 5, 'language', null, [] ], true ], [ 'created_term', [ 6, 6, 'category', [] ], false ], [ 'delete_term', [ 6, 6, 'post_tag', null, [] ], false ],
            [ 'updated_option', [ 'polylang_wpml_strings' ], false ] ] as [ $hook, $args, $purges ] ) {
            $beforeLanguage = Store::snapshot( $directory, $path );
            \YangSheep\Cache\YSCacheClears::$records = [];
            run_hook( $hook, $args );
            expect_same( $purges, $beforeLanguage !== Store::snapshot( $directory, $path ), $hook . ' ' . ( $args[2] ?? $args[0] ) );
            expect_same( $purges ? [ 'hook ' . ( isset( $args[2] ) ? 'language 5' : 'polylang' ) ] : [], \YangSheep\Cache\YSCacheClears::$records, 'The reason of ' . $hook . ' ' . ( $args[2] ?? $args[0] ) );
        }
        $resetRows = static function (): void {
            $GLOBALS['ys_products'] = [ 7 => [ 'slug' => 'soap', 'status' => 'publish' ], 9 => [ 'slug' => 'draft-soap', 'status' => 'draft' ],
                10 => [ 'slug' => 'pretty', 'status' => 'publish' ], 11 => [ 'slug' => 'fresh', 'status' => 'draft' ] ];
            $GLOBALS['ys_categories'] = [ 3 => [ 'slug' => 'soap-cat', 'is_active' => '1' ] ];
            $GLOBALS['ys_shop_page'] = 5;
            $_POST = [];
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $before = new ReflectionProperty( Early::class, 'ysCartBefore' );
            if ( PHP_VERSION_ID < 80100 ) {
                $before->setAccessible( true );
            }
            $before->setValue( null, [ 'product' => [], 'category' => [] ] );
        };
        $copyKeys = [
            'friendly' => [ '/shop/soap/', '' ], 'friendlycat' => [ '/shop/category/soap-cat/', 'ys_ec_page=2' ],
            'product' => [ '/shop/', 'product=soap' ], 'category' => [ '/shop/', 'ys_ec_cat=soap-cat' ], 'catpage' => [ '/shop/', 'ys_ec_cat=soap-cat&ys_ec_page=2' ],
            'shop' => [ '/shop/', '' ], 'pretty' => [ '/shop/pretty/', '' ], 'prettycolor' => [ '/shop/pretty/', 'color=red' ], 'fresh' => [ '/shop/fresh/', '' ], 'about' => [ '/about/', '' ],
        ];
        $seed = static function ( array $skip = [] ) use ( $directory, $host, $headers, $current, $copyKeys ): void {
            foreach ( $copyKeys as $name => [ $route, $query ] ) {
                if ( ! in_array( $name, $skip, true ) ) {
                    Store::write( $directory, $host, $route, Store::snapshot( $directory, $route ), $headers, $current, 300, 'm', '', null, $query );
                }
            }
        };
        $copies = static function () use ( $directory, $host, $copyKeys ): array {
            $state = [];
            foreach ( $copyKeys as $name => [ $route, $query ] ) {
                $state[ $name ] = Store::read( $directory, $host, $route, 'm', $query ) !== null;
            }
            return $state;
        };
        $all = array_fill_keys( array_keys( $copyKeys ), true );
        $none = array_fill_keys( array_keys( $copyKeys ), false );
        $shopCleared = array_replace( $all, [ 'product' => false, 'category' => false, 'catpage' => false, 'shop' => false, 'friendly' => false ] );
        $categoryCleared = array_replace( $shopCleared, [ 'friendly' => true, 'friendlycat' => false ] );
        foreach ( [
            'a public product set to draft' => [ [], 'ys_ec_product_saved', [ 7, [ 'status' => 'draft', 'price' => 10 ], true ], [], $shopCleared ],
            'a bulk action that sets a public product to draft' => [ [], 'ys_ec_product_saved', [ 7, [ 'status' => 'draft' ], true ], [], $shopCleared ],
            'a public product moved to the trash' => [ [], 'ys_ec_product_deleted', [ 7, 'trash' ], [], $shopCleared ],
            'a scheduled unpublish' => [ [], 'ys_ec_product_auto_unpublished', [ 7 ], [], $shopCleared ],
            'a deactivated category whose first page has no copy' => [ [ 'category' ], 'ys_ec_category_saved', [ 3, [ 'is_active' => 0, 'name' => 'Soap' ], true ], [], $categoryCleared ],
            'a friendly-URL product set to private' => [ [], 'ys_ec_product_saved', [ 10, [ 'status' => 'private' ], true ], [], array_replace( $all, [ 'pretty' => false, 'prettycolor' => false ] ) ],
            'a friendly-URL product whose bare page has no copy' => [ [ 'pretty' ], 'ys_ec_product_saved', [ 10, [ 'status' => 'draft' ], true ], [], array_replace( $all, [ 'pretty' => false, 'prettycolor' => false ] ) ],
            'a deleted category that no longer exists' => [ [], 'ys_ec_category_deleted', [ 44 ], [], $none ],
            'a product unpublished while no shop page is set' => [ [], 'ys_ec_product_saved', [ 7, [ 'status' => 'draft' ], true ], [ 'shop' => 0 ], $none ],
            'a product renamed and set to draft in one save' => [ [], 'ys_ec_product_saved', [ 7, [ 'slug' => 'soap-2025', 'status' => 'draft' ], true ], [ 'edit' => [ 'product', 7, [ 'slug' => 'soap-2025', 'status' => 'draft' ] ] ], $shopCleared ],
            'a deleted category' => [ [], 'ys_ec_category_deleted', [ 3 ], [ 'get' => [ 'ys-ec-categories', 'delete', 3 ] ], $categoryCleared ],
            'a friendly-URL product renamed and set to draft' => [ [], 'ys_ec_product_saved', [ 10, [ 'slug' => 'pretty-2025', 'status' => 'draft' ], true ], [ 'edit' => [ 'product', 10, [ 'slug' => 'pretty-2025', 'status' => 'draft' ] ] ], array_replace( $all, [ 'pretty' => false, 'prettycolor' => false ] ) ],
        ] as $label => [ $skip, $hook, $args, $setup, $expected ] ) {
            $resetRows();
            $seed( $skip );
            if ( isset( $setup['shop'] ) ) {
                $GLOBALS['ys_shop_page'] = $setup['shop'];
            }
            if ( isset( $setup['get'] ) ) {
                // 列表上的刪除連結：admin_init 先記下刪除前的資料。
                [ $page, $action, $id ] = $setup['get'];
                $_GET = [ 'page' => $page, 'action' => $action, 'id' => (string) $id ];
                run_hook( 'admin_init', [] );
                $_GET = [];
            }
            if ( isset( $setup['edit'] ) ) {
                // 編輯器送出表單：admin_init 先記下存檔前的資料，YS CART 存檔後才觸發掛鉤。
                [ $type, $id, $after ] = $setup['edit'];
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = [ '_ys_ec_' . $type . '_nonce' => 'nonce', $type . '_id' => (string) $id ];
                run_hook( 'admin_init', [] );
                $GLOBALS['ys_products'][ $id ] = $after;
            }
            \YangSheep\Cache\YSCacheClears::$records = [];
            run_hook( $hook, $args );
            expect_same( $expected, $copies(), 'Clear only the affected copies for ' . $label );
            // 直接清掉整個提前快取的也記下（沒有說明原因時，紀錄用正在執行的掛鉤）；只清幾頁的不記。
            expect_same( $expected === $none ? [ '' ] : [], \YangSheep\Cache\YSCacheClears::$records, 'Whole-site clears are recorded for ' . $label );
        }
        // 語言網域存成 http:// 時，它觸發的 WP-Cron（YS CART 的排程下架）裡 home_url() 是 http://de.example.test；網站位址是 http、
        // 網頁由代理提供 https 時，命令列也沒有 HTTPS。兩者的 host() 都是空字串：?product= 的副本仍以網站本身的主機（home 選項）確認，
        // 商店頁照樣清除。
        foreach ( [
            'WP-Cron on a language domain saved as http://' => [ 'https://store.example.test', 'de.example.test', 'fpm-fcgi' ],
            'a command line on an http site address' => [ 'http://store.example.test', 'store.example.test', null ],
        ] as $label => [ $homeOption, $requestHost, $runtime ] ) {
            $resetRows();
            $seed();
            [ $GLOBALS['options']['home'], $GLOBALS['home_url_host'], $GLOBALS['home_url_scheme'] ] = [ $homeOption, $requestHost, 'http' ];
            $sapi->setValue( null, $runtime );
            $hosts = [ Early::host(), Early::storeHost() ];
            run_hook( 'ys_ec_product_auto_unpublished', [ 7 ] );
            $sapi->setValue( null, 'fpm-fcgi' );
            unset( $GLOBALS['options']['home'], $GLOBALS['home_url_host'], $GLOBALS['home_url_scheme'] );
            expect_same( [ [ '', 'store.example.test' ], $shopCleared ], [ $hosts, $copies() ], 'Clear the store copies of a scheduled unpublish during ' . $label );
        }
        // 商品頁的副本只有翻譯服務抓過的那一份（GTranslate 付費版的 X-GT-Lang）：下架時照樣清除，翻譯服務才不會繼續收到它。
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'gtranslate/gtranslate.php', 'ys-cart/ys-cart.php' ] ) ] + ( $GLOBALS['alloptions'] ?? [] );
        $GLOBALS['options']['GTranslate'] = [ 'pro_version' => 1, 'default_language' => 'zh-TW', 'incl_langs' => [ 'zh-TW', 'fr' ], 'fincl_langs' => [ 'zh-CN' ] ];
        Early::config( $settings, true );
        foreach ( [ 'd--fr', 'm--zh-cn' ] as $proxied ) {
            $resetRows();
            Store::write( $directory, $host, '/shop/', Store::snapshot( $directory, '/shop/' ), $headers, $current, 300, $proxied, '', null, 'product=soap' );
            expect_same( true, Store::read( $directory, $host, '/shop/', $proxied, 'product=soap' ) !== null, 'Fixture: the translation service fetched the product page: ' . $proxied );
            run_hook( 'ys_ec_product_auto_unpublished', [ 7 ] );
            expect_same( null, Store::read( $directory, $host, '/shop/', $proxied, 'product=soap' ), 'Clear the copy of an unpublished product that only a translation service fetched: ' . $proxied );
        }
        unset( $GLOBALS['alloptions']['active_plugins'], $GLOBALS['options']['GTranslate'], $GLOBALS['option_cache']['GTranslate'] );
        Early::config( $settings, true );
        foreach ( [
            'a new draft' => [ 'ys_ec_product_saved', [ 12, [ 'status' => 'draft' ], false ], [] ],
            'a duplicated product' => [ 'ys_ec_product_saved', [ 7, [ 'status' => 'draft', 'title' => 'Copy' ], false ], [] ],
            'a query-linked draft that was never cached' => [ 'ys_ec_product_saved', [ 9, [ 'status' => 'draft' ], true ], [] ],
            'a friendly draft saved again in the editor' => [ 'ys_ec_product_saved', [ 11, [ 'status' => 'draft' ], true ], [ 'edit' => [ 'product', 11, [ 'slug' => 'fresh', 'status' => 'draft' ] ] ] ],
            'a permanently deleted product' => [ 'ys_ec_product_deleted', [ 7, 'force' ], [] ],
            'a published save' => [ 'ys_ec_product_saved', [ 7, [ 'status' => 'publish', 'price' => 10 ], true ], [] ],
            'a stock change' => [ 'ys_ec_product_saved', [ 7, [ 'stock_qty' => 3 ], true ], [] ],
            'a hidden product' => [ 'ys_ec_product_saved', [ 7, [ 'status' => 'hidden' ], true ], [] ],
            'a hidden category' => [ 'ys_ec_category_saved', [ 3, [ 'is_hidden' => 1 ], true ], [] ],
            'a new inactive category' => [ 'ys_ec_category_saved', [ 3, [ 'is_active' => 0 ], false ], [] ],
            'an inactive category saved again in the editor' => [ 'ys_ec_category_saved', [ 3, [ 'is_active' => 0 ], true ], [ 'edit' => [ 'category', 3, [ 'slug' => 'soap-cat', 'is_active' => '0' ] ], 'before' => [ 'slug' => 'soap-cat', 'is_active' => '0' ] ] ],
            'a product restored from the trash without a shop page' => [ 'ys_ec_product_saved', [ 7, [ 'status' => 'draft' ], true ], [ 'shop' => 0, 'row' => [ 7, [ 'slug' => 'soap', 'status' => 'trash' ] ], 'get' => [ 'ys-ec-products', 'restore', 7 ] ] ],
            'a bulk draft of a product that was already a draft' => [ 'ys_ec_product_saved', [ 9, [ 'status' => 'draft' ], true ], [ 'shop' => 0, 'bulk' => [ 9 ] ] ],
            'a deleted category that was already inactive' => [ 'ys_ec_category_deleted', [ 3 ], [ 'before' => [ 'slug' => 'soap-cat', 'is_active' => '0' ], 'get' => [ 'ys-ec-categories', 'delete', 3 ] ] ],
        ] as $label => [ $hook, $args, $setup ] ) {
            $resetRows();
            $seed();
            if ( isset( $setup['before'] ) ) {
                $GLOBALS['ys_categories'][3] = $setup['before'];
            }
            if ( isset( $setup['shop'] ) ) {
                $GLOBALS['ys_shop_page'] = $setup['shop'];
            }
            if ( isset( $setup['row'] ) ) {
                $GLOBALS['ys_products'][ $setup['row'][0] ] = $setup['row'][1];
            }
            if ( isset( $setup['get'] ) ) {
                [ $page, $action, $id ] = $setup['get'];
                $_GET = [ 'page' => $page, 'action' => $action, 'id' => (string) $id ];
                run_hook( 'admin_init', [] );
                $_GET = [];
            }
            if ( isset( $setup['bulk'] ) ) {
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = [ '_ys_ec_product_bulk_nonce' => 'nonce', 'product_ids' => array_map( 'strval', $setup['bulk'] ) ];
                run_hook( 'admin_init', [] );
            }
            if ( isset( $setup['edit'] ) ) {
                [ $type, $id, $after ] = $setup['edit'];
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = [ '_ys_ec_' . $type . '_nonce' => 'nonce', $type . '_id' => (string) $id ];
                run_hook( 'admin_init', [] );
                $GLOBALS[ $type === 'product' ? 'ys_products' : 'ys_categories' ][ $id ] = $after;
            }
            run_hook( $hook, $args );
            expect_same( $all, $copies(), 'Keep every copy for ' . $label );
        }
        // 沒有 slug 的商品只有預覽網址 ?product=<商品 ID>。slug 含中文的商品，YS CART 以 ?product=<商品 ID> 連結，
        // 但它的路由規則接受任何字元，/shop/<編碼的 slug>/ 也會顯示這個商品（例如沿用搬家前的商品網址）。下架時都要清除。
        $extraKeys = [ 'slugless' => [ '/shop/', 'product=45' ], 'encoded' => [ '/shop/%e6%89%8b%e5%b7%a5%e7%9a%82/', '' ],
            'encodedpreview' => [ '/shop/', 'product=13' ], 'about' => [ '/about/', '' ] ];
        foreach ( [
            'a slug-less product moved to the trash' => [ 45, [ 'slugless' => false, 'encoded' => true, 'encodedpreview' => false, 'about' => true ] ],
            'a product with a Chinese slug moved to the trash' => [ 13, [ 'slugless' => false, 'encoded' => false, 'encodedpreview' => false, 'about' => true ] ],
        ] as $label => [ $id, $expected ] ) {
            $resetRows();
            $GLOBALS['ys_products'][45] = [ 'slug' => '', 'status' => 'publish' ];
            $GLOBALS['ys_products'][13] = [ 'slug' => '%e6%89%8b%e5%b7%a5%e7%9a%82', 'status' => 'publish' ];
            foreach ( $extraKeys as [ $route, $query ] ) {
                Store::write( $directory, $host, $route, Store::snapshot( $directory, $route ), $headers, $current, 300, 'm', '', null, $query );
            }
            run_hook( 'ys_ec_product_deleted', [ $id, 'trash' ] );
            $state = [];
            foreach ( $extraKeys as $name => [ $route, $query ] ) {
                $state[ $name ] = Store::read( $directory, $host, $route, 'm', $query ) !== null;
            }
            expect_same( $expected, $state, 'Clear the copies of ' . $label );
        }
        $resetRows();

        // 文章下架、設為私人、改密碼或刪除時，不論「自動清除」設定都清掉它的網址，連同 TranslatePress 各語言的網址。
        $postKeys = [ 'post' => '/hidden-post/', 'english' => '/en/hidden-post/', 'other' => '/en/about/' ];
        $published = new WP_Post( [ 'ID' => 51, 'post_name' => 'hidden-post', 'post_status' => 'publish', 'post_password' => '' ] );
        foreach ( [
            'a post set to private' => [ 'post_updated', [ 51, new WP_Post( [ 'ID' => 51, 'post_name' => 'hidden-post', 'post_status' => 'private', 'post_password' => '' ] ), $published ] ],
            'a post given a password' => [ 'post_updated', [ 51, new WP_Post( [ 'ID' => 51, 'post_name' => 'hidden-post', 'post_status' => 'publish', 'post_password' => 'secret' ] ), $published ] ],
            'a deleted post' => [ 'before_delete_post', [ 51, $published ] ],
        ] as $label => [ $hook, $args ] ) {
            foreach ( $postKeys as $route ) {
                Store::write( $directory, $host, $route, Store::snapshot( $directory, $route ), $headers, $current, 300, 'm' );
            }
            run_hook( $hook, $args );
            $state = [];
            foreach ( $postKeys as $name => $route ) {
                $state[ $name ] = Store::read( $directory, $host, $route, 'm' ) !== null;
            }
            expect_same( [ 'post' => false, 'english' => false, 'other' => true ], $state, 'Clear every language of ' . $label );
        }
        // SEO Pack 也翻譯分頁前綴時（/en/hidden-post/seite/2/），分頁副本的群組不在 /en/hidden-post 底下：隱藏文章時一併清掉。
        $GLOBALS['wp_rewrite'] = (object) [ 'pagination_base' => 'page' ];
        $GLOBALS['trp_translate_page'] = true;
        $pagedKeys = [ 'paged' => '/en/hidden-post/seite/2/', 'later' => '/en/hidden-post/seite/7/', 'other' => '/en/about/seite/2/' ];
        foreach ( $pagedKeys as $route ) {
            Store::write( $directory, $host, $route, Store::snapshot( $directory, $route ), $headers, $current, 300, 'm' );
        }
        run_hook( 'post_updated', [ 51, new WP_Post( [ 'ID' => 51, 'post_name' => 'hidden-post', 'post_status' => 'private', 'post_password' => '' ] ), $published ] );
        $state = [];
        foreach ( $pagedKeys as $name => $route ) {
            $state[ $name ] = Store::read( $directory, $host, $route, 'm' ) !== null;
        }
        expect_same( [ 'paged' => false, 'later' => false, 'other' => true ], $state, 'Clear the translated pagination of a hidden post' );
        unset( $GLOBALS['wp_rewrite'], $GLOBALS['trp_translate_page'] );
        // 舊版 SEO Pack 依文章「目前」的狀態產生翻譯網址：狀態改變之後就算不出來（$GLOBALS['trp_hidden']）。狀態改變之前先算好的網址一起清除。
        $GLOBALS['posts'] = [ 51 => $published ];
        foreach ( $postKeys as $route ) {
            Store::write( $directory, $host, $route, Store::snapshot( $directory, $route ), $headers, $current, 300, 'm' );
        }
        run_hook( 'pre_post_update', [ 51, [ 'post_status' => 'draft', 'post_password' => '' ] ] );
        $GLOBALS['trp_hidden'] = true;
        run_hook( 'post_updated', [ 51, new WP_Post( [ 'ID' => 51, 'post_name' => 'hidden-post', 'post_status' => 'draft', 'post_password' => '' ] ), $published ] );
        $state = [];
        foreach ( $postKeys as $name => $route ) {
            $state[ $name ] = Store::read( $directory, $host, $route, 'm' ) !== null;
        }
        expect_same( [ 'post' => false, 'english' => false, 'other' => true ], $state, 'Clear the translated address that was computed before the post was hidden' );
        unset( $GLOBALS['posts'], $GLOBALS['trp_hidden'] );
        // 沒有公開頁面的內容（折價券、表單紀錄）刪除、移到回收桶或改成草稿：沒有任何一頁顯示它，什麼都不清。它們的固定網址是
        // /?post_type=…&p=…，只看路徑會清掉首頁；在 Weglot、ConveyThis 的網站則會清掉整個提前快取。
        $coupon = new WP_Post( [ 'ID' => 61, 'post_type' => 'shop_coupon', 'post_name' => 'welcome10', 'post_status' => 'publish' ] );
        $hideCoupon = static function ( string $label ) use ( $coupon, $directory, $host, $headers, $current ): void {
            foreach ( [
                'deleted' => [ [ 'before_delete_post', [ 61, $coupon ] ] ],
                'moved to the trash' => [ [ 'wp_trash_post', [ 61 ] ], [ 'pre_post_update', [ 61, [ 'post_status' => 'trash' ] ] ],
                    [ 'post_updated', [ 61, new WP_Post( [ 'ID' => 61, 'post_type' => 'shop_coupon', 'post_status' => 'trash' ] ), $coupon ] ] ],
            ] as $change => $events ) {
                foreach ( [ '/', '/hidden-post/', '/fr/article-cache/' ] as $route ) {
                    Store::write( $directory, $host, $route, Store::snapshot( $directory, $route ), $headers, $current, 300, 'm' );
                }
                $GLOBALS['posts'] = [ 61 => $coupon ];
                foreach ( $events as [ $hook, $args ] ) {
                    run_hook( $hook, $args );
                }
                unset( $GLOBALS['posts'] );
                $state = [];
                foreach ( [ '/', '/hidden-post/', '/fr/article-cache/' ] as $route ) {
                    $state[ $route ] = Store::read( $directory, $host, $route, 'm' ) !== null;
                }
                expect_same( [ '/' => true, '/hidden-post/' => true, '/fr/article-cache/' => true ], $state, 'Keep every page when a coupon is ' . $change . ' ' . $label );
            }
        };
        $hideCoupon( 'on a site without a translation service' );
        // 商品變體也沒有自己的頁面，但父商品頁顯示它：刪除、停用或移到回收桶時清除父商品頁，其他頁面不受影響。
        $variation = new WP_Post( [ 'ID' => 62, 'post_type' => 'product_variation', 'post_name' => 'small', 'post_status' => 'publish' ] );
        $hidden = static fn ( string $status ): WP_Post => new WP_Post( [ 'ID' => 62, 'post_type' => 'product_variation', 'post_name' => 'small', 'post_status' => $status ] );
        foreach ( [
            'deleted' => [ [ 'before_delete_post', [ 62, $variation ] ] ],
            'disabled' => [ [ 'pre_post_update', [ 62, [ 'post_status' => 'private' ] ] ], [ 'post_updated', [ 62, $hidden( 'private' ), $variation ] ] ],
            'moved to the trash' => [ [ 'wp_trash_post', [ 62 ] ], [ 'pre_post_update', [ 62, [ 'post_status' => 'trash' ] ] ], [ 'post_updated', [ 62, $hidden( 'trash' ), $variation ] ] ],
        ] as $change => $events ) {
            foreach ( [ '/', '/shirt/', '/hidden-post/' ] as $route ) {
                Store::write( $directory, $host, $route, Store::snapshot( $directory, $route ), $headers, $current, 300, 'm' );
            }
            $GLOBALS['posts'] = [ 62 => $variation ];
            foreach ( $events as [ $hook, $args ] ) {
                run_hook( $hook, $args );
            }
            unset( $GLOBALS['posts'] );
            $state = [];
            foreach ( [ '/', '/shirt/', '/hidden-post/' ] as $route ) {
                $state[ $route ] = Store::read( $directory, $host, $route, 'm' ) !== null;
            }
            expect_same( [ '/' => true, '/shirt/' => false, '/hidden-post/' => true ], $state, 'Clear only the product page when one of its variations is ' . $change );
        }
        // Weglot、ConveyThis 的翻譯頁以它們服務上的 slug 為網址（/fr/article-cache/），換算不出來：隱藏內容時清除整個提前快取。
        define( 'WEGLOT_VERSION', '6.5.1' );
        $hideCoupon( 'on a Weglot site' );
        $serviceKeys = [ 'post' => '/hidden-post/', 'translated' => '/fr/article-cache/', 'other' => '/about/' ];
        $resetRows();
        $GLOBALS['ys_products'][13] = [ 'slug' => 'ceramic', 'status' => 'publish' ];
        foreach ( [
            'a post set to private' => [ 'post_updated', [ 51, new WP_Post( [ 'ID' => 51, 'post_name' => 'hidden-post', 'post_status' => 'private', 'post_password' => '' ] ), $published ] ],
            'a YS CART product moved to the trash' => [ 'ys_ec_product_deleted', [ 13, 'trash' ] ],
        ] as $label => [ $hook, $args ] ) {
            foreach ( $serviceKeys as $route ) {
                Store::write( $directory, $host, $route, Store::snapshot( $directory, $route ), $headers, $current, 300, 'm' );
            }
            run_hook( $hook, $args );
            $state = [];
            foreach ( $serviceKeys as $name => $route ) {
                $state[ $name ] = Store::read( $directory, $host, $route, 'm' ) !== null;
            }
            expect_same( [ 'post' => false, 'translated' => false, 'other' => false ], $state, 'Clear the translated pages at unknown addresses of ' . $label );
        }
        $resetRows();

        // WP-CLI 等程序的 DOCUMENT_ROOT 是空字串：在儲存根目錄的上層執行時，儲存區仍要可用（否則清除會連 drop-in 一起卸下）。
        $documentRoot = $_SERVER['DOCUMENT_ROOT'];
        $workingDirectory = getcwd();
        $_SERVER['DOCUMENT_ROOT'] = '';
        chdir( dirname( YS_CACHE_STORAGE_ROOT ) );
        expect_same( true, \YangSheep\Cache\YSCacheStorage::directory() !== '', 'An empty DOCUMENT_ROOT falls back to the WordPress directory' );
        chdir( $workingDirectory );
        $_SERVER['DOCUMENT_ROOT'] = $documentRoot;

        // WP-CLI 與系統排程以命令列執行時不重新接上（它可能正是存取不到儲存區的那一方），留給網頁請求；儲存設定時照常接上並忘掉紀錄。
        expect_same( true, Early::remove(), 'Detach before the command-line check' );
        update_option( Early::REATTACH_OPTION, 0, true );
        define( 'WP_CLI', true );
        Early::maybeUpgrade( $settings );
        expect_same( [ false, 0 ], [ Early::owned(), $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ?? null ], 'WP-CLI leaves reattaching to web requests' );
        expect_same( true, Early::sync( $settings ), 'Saving the settings reattaches the reader' );
        expect_same( false, isset( $GLOBALS['alloptions'][ Early::REATTACH_OPTION ] ), 'A successful attach forgets the record' );

        expect_same( true, Early::sync( array_replace( $settings, [ 'early' => false ] ) ), 'Turning the early setting off detaches' );
        expect_same( false, Early::owned(), 'No owned reader remains when early serving is off' );
        $thirdParty = "<?php\n// Another plugin owns this fixture.\n";
        expect_same( strlen( $thirdParty ), file_put_contents( $dropin, $thirdParty ), 'Create the third-party fixture' );
        expect_same( false, Early::sync( $settings ), 'Leave an independently owned drop-in installed' );
        expect_same( true, Early::remove(), 'Do not remove independently owned drop-ins on disable' );
        expect_same( $thirdParty, file_get_contents( $dropin ), 'Third-party drop-in bytes stay intact' );

        // 設定頁列出的整合模組：免費版 PixelYourSite 只定義 PYS_FREE_VERSION（沒有 PYS_VERSION），與 Pro 版共用 PixelYourSite\PYS()。
        expect_same( false, in_array( 'PixelYourSite', \YangSheep\Cache\YSCacheIntegrations::activeModules(), true ), 'PixelYourSite is not listed before it loads' );
        define( 'PYS_FREE_VERSION', '11.4.7' );
        require __DIR__ . '/fixtures/pixelyoursite.php';
        expect_same( true, in_array( 'PixelYourSite', \YangSheep\Cache\YSCacheIntegrations::activeModules(), true ), 'List the free PixelYourSite as an active module' );

        echo "Early reader attachment lifecycle checks passed.\n";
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
