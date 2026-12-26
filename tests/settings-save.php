<?php
// 設定存檔後留什麼、清什麼，用真正的設定、清除與後台端點。這裡確認：
// - 每一項設定都有預設值、存得進去，設定頁的腳本也有送出。
// - OPcache 與物件快取（整理本身見 tests/upkeep.php）：清除整站不重設 OPcache、不清物件快取，舊版存下的「清除整站時重設 OPcache」
//   也不算；兩個按鈕各清各的，不動頁面快取。只改整理的設定時，頁面照常留著、也不重新預載、不清 CDN；看不懂的值存成預設。
//   設定頁、網站健康狀態與 wp ys-cache status 用的是同一份概況。
// - 電腦與手機共用一份（share_devices）：預設關閉；改變時清除頁面與 CDN。
// - 搜尋結果也快取（cache_search）：預設關閉；只在提前快取，改變時不清 CDN。
// - 購物車有商品的 YS CART 訪客（serve_ys_cart_visitors）：預設關閉；也只在提前快取。
// - 清除全站的紀錄（YSCacheClears，內容見 tests/clears.php）：按鈕、存設定、內容變更各記下自己的原因；只清單頁、只改整理的設定不算。
//   設定頁列出來。
// - 讀不到設定時不改寫：存檔、開啟、停用都不會用預設值蓋掉存著的設定，每個請求的檢查也不會把提前快取卸下、把排程取消。
//   這時內容改變：自己的頁面當場全部清掉，伺服器與 CDN 欠著，讀得到時再清（佇列見 tests/enhance-purge-automation.php）。
// - 「不要快取這個頁面」：不論從哪裡勾選，每個請求都會清掉那些頁面，CDN 只排一筆工作；自動清除關著也一樣（判斷本身見 tests/post-admin.php）。

namespace YangSheep\Cache {
    function opcache_reset(): bool {
        $GLOBALS['cleared'][] = 'opcache';
        return $GLOBALS['opcache_allowed'];
    }
    function opcache_get_status( bool $scripts = true ) {
        return $GLOBALS['opcache_status'];
    }
    function fpm_get_status(): array {
        return [ 'active-processes' => 1 ];
    }
    function function_exists( string $name ): bool {
        return $name === 'fpm_get_status' ? $GLOBALS['fpm'] : str_starts_with( $name, 'opcache_' ) || \function_exists( $name );
    }
}

namespace {
    use YangSheep\Cache\Admin\YSCacheAdmin;
    use YangSheep\Cache\YSCacheClears;
    use YangSheep\Cache\Admin\YSCachePostAdmin;
    use YangSheep\Cache\Database\YSCacheSettingsRepo;
    use YangSheep\Cache\YSCache;
    use YangSheep\Cache\YSCacheCli;
    use YangSheep\Cache\YSCacheEarly;
    use YangSheep\Cache\YSCacheEarlyStore;
    use YangSheep\Cache\YSCacheEnhancePurge;
    use YangSheep\Cache\YSCacheInvalidation;
    use YangSheep\Cache\YSCachePreload;
    use YangSheep\Cache\YSCachePrune;
    use YangSheep\Cache\YSCacheSiteHealth;
    use YangSheep\Cache\YSCacheStorage;
    use YangSheep\Cache\YSCacheUpkeep;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    const MB = 1048576;

    $root = sys_get_temp_dir() . '/ys-upkeep-' . bin2hex( random_bytes( 6 ) );
    mkdir( $root . '/public/wp-content', 0700, true );
    mkdir( $root . '/storage', 0700, true );
    register_shutdown_function( static function () use ( $root ): void {
        $delete = static function ( string $path ) use ( &$delete ): void {
            foreach ( is_dir( $path ) ? array_diff( scandir( $path ), [ '.', '..' ] ) : [] as $name ) {
                $delete( $path . '/' . $name );
            }
            is_dir( $path ) ? rmdir( $path ) : unlink( $path );
        };
        $delete( $root );
    } );

    define( 'ABSPATH', $root . '/public/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    define( 'YS_CACHE_DIR', dirname( __DIR__ ) . '/' );
    define( 'YS_CACHE_FILE', YS_CACHE_DIR . 'ys-cache.php' );
    define( 'YS_CACHE_VERSION', 'test' );
    define( 'YS_CACHE_STORAGE_ROOT', $root . '/storage' );
    define( 'WP_CACHE', true );
    $_SERVER['DOCUMENT_ROOT'] = ABSPATH;
    $_SERVER['HTTPS'] = 'on';
    $_SERVER['HTTP_HOST'] = 'store.example.test';
    $_SERVER['REQUEST_METHOD'] = 'POST';

    set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
        if ( ! ( error_reporting() & $severity ) ) {
            return false;
        }
        throw new ErrorException( $message, 0, $severity, $file, $line );
    } );

    final class WP_Post {
        public string $post_type = 'page';
        public function __construct( public int $ID = 42 ) {}
    }

    final class JsonResponse extends RuntimeException {
        public function __construct( public bool $ok, public array $data ) {
            parent::__construct( 'response' );
        }
    }

    function __( $text, $domain = '' ) { return $text; }
    function _x( $text, $context, $domain = '' ) { return $text; }
    function _n( $one, $many, $count, $domain = '' ) { return (int) $count === 1 ? $one : $many; }
    function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
    function number_format_i18n( $number, $decimals = 0 ) { return number_format( (float) $number, (int) $decimals ); }
    function size_format( $bytes, $decimals = 0 ) { return round( $bytes / MB ) . ' MB'; }
    function human_time_diff( $from, $to = 0 ) { return round( ( $to - $from ) / 60 ) . ' mins'; }
    function wp_date( $format, $time = null ) { return gmdate( $format, (int) $time ); }
    function home_url( $path = '/' ) { return 'https://store.example.test' . $path; }
    function site_url( $path = '' ) { return home_url( '/' . ltrim( $path, '/' ) ); }
    function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
    function wp_normalize_path( $path ) { return str_replace( '\\', '/', $path ); }
    function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
    function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
    function wp_check_invalid_utf8( $value ) { return (string) $value; }
    function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
    function sanitize_key( $value ) { return strtolower( (string) $value ); }
    function sanitize_email( $value ) { return (string) $value; }
    function wp_json_encode( $value ) { return json_encode( $value ); }
    function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
    function wp_salt( $scope = 'auth' ) { return 'upkeep-salt'; }
    function is_multisite() { return false; }
    function is_ssl() { return true; }
    function is_admin() { return true; }
    function get_current_blog_id() { return 1; }
    function current_user_can( $capability ) { return true; }
    function check_ajax_referer( $action, $field, $stop = true ) { return true; }
    function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['actions'][ $hook ][ $priority ][] = $callback; }
    function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {}
    function apply_filters( $hook, $value, ...$args ) { return $value; }
    function do_action( $hook, ...$args ) {
        foreach ( $hook === 'ys_cache_purge_urls' ? $GLOBALS['actions'][ $hook ][10] ?? [] : [] as $callback ) {
            $callback( ...$args );
        }
    }
    function wp_login_url() { return site_url( 'wp-login.php' ); }
    function rest_url() { return home_url( '/wp-json/' ); }
    function wp_safe_remote_request( $url, $args ) {
        if ( isset( $GLOBALS['cloud_api'] ) ) {
            return $GLOBALS['cloud_api']( $url, $args );
        }
        $GLOBALS['http'][] = json_decode( $args['body'], true );
        return [ 'code' => 200, 'body' => '{"success":true}' ];
    }
    function wp_remote_retrieve_response_code( $response ) { return $response['code']; }
    function wp_remote_retrieve_body( $response ) { return $response['body']; }
    function wp_remote_retrieve_header( $response, $name ) { return 'application/json'; }
    function is_wp_error( $value ) { return false; }
    function wp_send_json_success( $data ) { throw new JsonResponse( true, (array) $data ); }
    function wp_send_json_error( $data, $status = 400 ) { throw new JsonResponse( false, (array) $data ); }
    function get_option( $name, $default = false ) {
        return [ 'home' => 'https://store.example.test', 'active_plugins' => [] ][ $name ] ?? $GLOBALS['options'][ $name ] ?? $default;
    }
    function get_site_option( $name, $default = false ) { return $default; }
    function update_option( $name, $value, $autoload = null ) { $GLOBALS['options'][ $name ] = $value; return true; }
    function delete_option( $name ) { unset( $GLOBALS['options'][ $name ] ); return true; }
    function wp_load_alloptions() { return $GLOBALS['options']; }
    function maybe_unserialize( $value ) { return $value; }
    /** WP-Cron 的清單：[ 掛鉤, 參數 ]。 */
    function wp_next_scheduled( $hook, $args = [] ) { return in_array( [ $hook, $args ], $GLOBALS['cron'], true ) ? time() + 60 : false; }
    function wp_schedule_single_event( $time, $hook, $args = [] ) { $GLOBALS['cron'][] = [ $hook, $args ]; return true; }
    function wp_clear_scheduled_hook( $hook, $args = [] ) { $GLOBALS['cron'] = array_values( array_diff_key( $GLOBALS['cron'], array_flip( array_keys( $GLOBALS['cron'], [ $hook, $args ], true ) ) ) ); return 0; }
    function wp_cache_delete( ...$args ) { return true; }
    function wp_cache_get( ...$args ) { return false; }
    function wp_cache_add( ...$args ) { return true; }
    function wp_cache_set( ...$args ) { return true; }
    function wp_schedule_event( $time, $recurrence, $hook, $args = [] ) { return wp_schedule_single_event( $time, $hook, $args ); }
    function wp_get_schedule( $hook ) { return false; }
    function wp_installing() { return false; }
    function _get_cron_array() { return []; }
    function plugin_basename( $file ) { return 'ys-cache/ys-cache.php'; }
    function get_post( $id ) { return in_array( $id, [ 42, 43 ], true ) ? new WP_Post( $id ) : null; }
    function is_post_publicly_viewable( $post ) { return true; }
    function get_permalink( $post ) { return home_url( $post->ID === 42 ? '/members/' : '/staff/' ); }
    function wp_get_upload_dir() { return [ 'baseurl' => home_url( '/wp-content/uploads' ) ]; }
    function is_customize_preview() { return false; }
    function doing_action( $hook ) { return $hook === ( $GLOBALS['doing_action'] ?? null ); }
    function did_action( $hook ) { return 0; }
    function wp_doing_cron() { return $GLOBALS['cron_request'] ?? false; }
    function is_user_logged_in() { return true; }
    function get_file_data( $file, $headers ) { return array_map( static fn (): string => 'Example Object Cache Drop-In', $headers ); }
    function wp_using_ext_object_cache() { return $GLOBALS['external_cache']; }
    function wp_cache_flush() {
        $GLOBALS['cleared'][] = 'object cache';
        return $GLOBALS['flush_works'];
    }

    $wpdb = new class {
        public string $prefix = 'wp_';
        public string $options = 'wp_options';
        public array $rows = [];
        /** 接下來這麼多次讀取設定會失敗（資料庫忙、連線斷掉）；-1 是一直失敗。 */
        public int $failing = 0;
        /** 資料表不見或壞掉：也寫不進去。 */
        public bool $broken = false;
        private ?string $found = null;

        /** 與 WordPress 相同：沒有這一列和查詢失敗都是 null；不給查詢時，回傳上一次 query() 找到的值。 */
        public function get_var( $query = null ) {
            if ( $query !== null ) {
                $this->query( $query );
            }
            return $this->found;
        }
        public function replace( $table, $row ) {
            if ( $this->broken ) {
                return false;
            }
            $this->rows[ $row['setting_name'] ] = $row['setting_value'];
            return 1;
        }
        public function prepare( $query, ...$args ) { return vsprintf( str_replace( '%s', "'%s'", $query ), $args ); }
        // 讀取：找到幾列，失敗是 false。寫入只用來排入清除 CDN 的工作（YSCacheSettingsRepo::changePurgeRecord()）；其他寫入當成沒有改到資料。
        public function query( $query ) {
            if ( preg_match( "/\ASELECT .*setting_name = '(\w+)'/s", (string) $query, $match ) === 1 ) {
                $this->found = null;
                if ( $match[1] === 'settings' && $this->failing !== 0 ) {
                    $this->failing--;
                    return false;
                }
                $this->found = $this->rows[ $match[1] ] ?? null;
                return $this->found === null ? 0 : 1;
            }
            // WordPress 的選項（YSCacheOptions::reload()）：讀得到排程清單。
            if ( str_starts_with( (string) $query, 'SELECT option_value FROM wp_options' ) ) {
                $this->found = 'a:0:{}';
                return 1;
            }
            if ( preg_match( "/\AINSERT IGNORE INTO wp_ys_cache_settings .*? VALUES \('(\w+)', '(.*)'\)\z/s", $query, $match ) !== 1 || isset( $this->rows[ $match[1] ] ) ) {
                return 0;
            }
            $this->rows[ $match[1] ] = $match[2];
            return 1;
        }
        public function suppress_errors( $quiet = true ) { return false; }
        public function get_results( $query ) { return []; }
        public function get_col( $query ) { return []; }
        public function esc_like( $text ) { return $text; }
    };

    spl_autoload_register( static function ( string $class ): void {
        $prefix = 'YangSheep\\Cache\\';
        $file = YS_CACHE_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
        if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) {
            require_once $file;
        }
    } );

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
        }
    }

    function endpoint( callable $action, array $post ): JsonResponse {
        $_POST = $post;
        try {
            $action();
        } catch ( JsonResponse $response ) {
            return $response;
        }
        throw new RuntimeException( 'The endpoint did not answer' );
    }

    /** 提前快取的世代：全站清除時改變。 */
    function epoch(): string {
        return (string) file_get_contents( YSCacheEarly::directory() . '/.epoch' );
    }

    // 設定頁與網站健康狀態是網頁請求。
    ( new ReflectionProperty( YSCacheStorage::class, 'sapi' ) )->setValue( null, 'fpm-fcgi' );
    $GLOBALS['options'] = $GLOBALS['cron'] = [];
    $GLOBALS['cleared'] = [];
    $GLOBALS['opcache_allowed'] = true;
    $GLOBALS['fpm'] = true;
    $GLOBALS['flush_works'] = true;
    $GLOBALS['external_cache'] = true;
    $GLOBALS['opcache_status'] = [
        'opcache_enabled' => true, 'cache_full' => true,
        'memory_usage' => [ 'used_memory' => 126 * MB, 'free_memory' => 0, 'wasted_memory' => 2 * MB ],
        'opcache_statistics' => [ 'num_cached_scripts' => 2700, 'num_cached_keys' => 4100, 'max_cached_keys' => 16229, 'opcache_hit_rate' => 55.31 ],
    ];

    YSCache::instance();
    expect_same( true, YSCache::save( [ 'enabled' => true ] ), 'the page cache is on' );
    expect_same( true, YSCacheEarly::owned(), 'with the early cache attached' );

    // 每一項設定：存檔會保留（YSCache::sanitize()），設定頁的腳本也會送出。漏了其中一邊，那一項就永遠存不進去或被改回預設。
    $keys = array_keys( YSCacheSettingsRepo::defaults() );
    $stored = array_keys( json_decode( $wpdb->rows['settings'], true ) );
    expect_same( [ [], [] ], [ array_values( array_diff( $keys, $stored ) ), array_values( array_diff( $stored, $keys, [ 'ttl_unit' ] ) ) ], 'every setting has a default and is stored' );
    preg_match( '~const settings = \{\n(.*?)\n            \};~s', (string) file_get_contents( YS_CACHE_DIR . 'assets/js/ys-cache-admin.js' ), $payload );
    preg_match_all( '~^ {16}(\w+):~m', $payload[1] ?? '', $sent );
    // preload_types 由伺服器換成 preload_skip；後面三項已停用，只保留欄位供遷移判斷。
    expect_same( [], array_values( array_diff( $keys, $sent[1], [ 'preload_skip', 'early_paths', 'early_pixel_shell', 'guest_template' ] ) ), 'the settings page sends every setting' );

    // 新安裝與舊版升級都用預設，不必先存檔。
    expect_same( [ 'opcache_upkeep' => 'full', 'object_upkeep' => 'full', 'object_limit_mb' => 256, 'upkeep_hour' => 5 ],
        array_intersect_key( YSCacheSettingsRepo::defaults(), array_flip( YSCacheUpkeep::KEYS ) ), 'the defaults of the settings table' );

    // 清除整站：只清頁面（與伺服器、CDN），不重設 OPcache、不清物件快取。0.2.0-beta.14 以前偵測到 OPcache 就會存下 enabled。
    $stored = json_decode( $wpdb->rows['settings'], true );
    $stored['providers']['opcache'] = [ 'enabled' => true ];
    $wpdb->rows['settings'] = json_encode( $stored );
    YSCacheSettingsRepo::get( true );
    $before = epoch();
    $layers = array_column( YSCache::purge( 'all' ), 'layer' );
    expect_same( [ 'YS CACHE' ], $layers, 'clearing the entire site clears the pages' );
    expect_same( [], $GLOBALS['cleared'], 'and neither OPcache nor the object cache' );
    expect_same( true, epoch() !== $before, 'the pages are gone' );

    // 兩個按鈕各清各的，頁面照常留著。
    $before = epoch();
    $response = endpoint( [ YSCacheAdmin::class, 'purge' ], [ 'scope' => 'opcache' ] );
    expect_same( [ true, [ 'opcache' ], 'OPcache', 'ok' ], [ $response->ok, $GLOBALS['cleared'], $response->data['results'][0]['layer'], $response->data['results'][0]['status'] ], 'the OPcache button' );
    $GLOBALS['cleared'] = [];
    $response = endpoint( [ YSCacheAdmin::class, 'purge' ], [ 'scope' => 'object' ] );
    expect_same( [ true, [ 'object cache' ], 'ok' ], [ $response->ok, $GLOBALS['cleared'], $response->data['results'][0]['status'] ], 'the object cache button' );
    expect_same( 1, count( $response->data['results'] ), 'and nothing else is reported' );
    expect_same( $before, epoch(), 'neither button clears a page' );
    $GLOBALS['flush_works'] = false;
    expect_same( 'error', YSCache::purge( 'object' )[0]['status'], 'a failed cleaning is reported' );
    $GLOBALS['external_cache'] = false;
    $GLOBALS['cleared'] = [];
    expect_same( [ 'skipped', [] ], [ YSCache::purge( 'object' )[0]['status'], $GLOBALS['cleared'] ], 'without an object cache there is nothing to clean' );
    $GLOBALS['external_cache'] = true;
    $GLOBALS['flush_works'] = true;
    $GLOBALS['opcache_allowed'] = false;
    expect_same( 'error', YSCache::purge( 'opcache' )[0]['status'], 'a host that refuses the reset is reported' );
    $GLOBALS['opcache_allowed'] = true;

    // 只改整理的設定：頁面留著，也不重新預載。
    YSCachePreload::persist();
    $queue = YSCachePreload::readState( YSCacheEarly::directory() );
    $queue['full'] = false;
    file_put_contents( YSCacheEarly::directory() . '/preload.json', json_encode( $queue ) );
    $submitted = array_replace( YSCache::settings(), [ 'opcache_upkeep' => 'daily', 'object_upkeep' => 'weekly', 'object_limit_mb' => '512', 'upkeep_hour' => '3' ] );
    $response = endpoint( [ YSCacheAdmin::class, 'save' ], [ 'settings' => addslashes( json_encode( $submitted ) ) ] );
    expect_same( [ true, 'Settings saved. Cached pages were kept.' ], [ $response->ok, $response->data['message'] ], 'the pages stay' );
    expect_same( $before, epoch(), 'really' );
    YSCachePreload::persist();
    expect_same( false, YSCachePreload::readState( YSCacheEarly::directory() )['full'], 'no full preload is queued' );
    expect_same( [ 'opcache_upkeep' => 'daily', 'object_upkeep' => 'weekly', 'object_limit_mb' => 512, 'upkeep_hour' => 3 ],
        array_intersect_key( YSCache::settings( true ), array_flip( YSCacheUpkeep::KEYS ) ), 'the settings are stored' );
    expect_same( true, YSCache::save( [ 'opcache_upkeep' => 'sometimes', 'upkeep_hour' => 99 ] ), 'unknown values' );
    expect_same( [ 'full', 'weekly', 5 ], [ YSCache::settings( true )['opcache_upkeep'], YSCache::settings()['object_upkeep'], YSCache::settings()['upkeep_hour'] ],
        'become the defaults, the others stay' );
    expect_same( $before, epoch(), 'still without clearing a page' );
    expect_same( false, isset( YSCache::settings()['providers']['opcache'] ), 'the old switch is no longer stored' );

    // 電腦與手機共用一份：頁面的內容與份數都變了，本機頁面與 CDN 一起清。只改整理的設定時不清 CDN。
    expect_same( false, YSCacheSettingsRepo::defaults()['share_devices'], 'computers and phones have their own copies by default' );
    $layer = [ 'provider' => 'bunny', 'enabled' => true, 'auto_purge' => 'inherit', 'zone_id' => '7', 'token' => 'fixture', 'scope' => 'static', 'hostname' => 'cdn.example.test' ];
    expect_same( true, YSCache::save( [ 'auto_purge' => true, 'providers' => [ 'cdn' => [ $layer ] ] ] ), 'a CDN layer' );
    $change = static function ( array $changes ) use ( $wpdb ): array {
        unset( $wpdb->rows['enhance_purge_pending'] );
        $before = epoch();
        $response = endpoint( [ YSCacheAdmin::class, 'save' ], [ 'settings' => addslashes( json_encode( array_replace( YSCache::settings( true ), $changes ) ) ) ] );
        return [ $response->ok, epoch() !== $before, isset( $wpdb->rows['enhance_purge_pending'] ) ];
    };
    expect_same( [ true, false, false ], $change( [ 'upkeep_hour' => 2 ] ), 'the quiet hours: no page and no CDN is cleared' );
    expect_same( [ true, true, true ], $change( [ 'share_devices' => true ] ), 'one copy for computers and phones: the pages and the CDN are cleared' );
    expect_same( true, YSCache::settings( true )['share_devices'], 'the option is stored' );
    expect_same( [ true, true, true ], $change( [ 'share_devices' => false ] ), 'and again when it is turned off' );
    // 搜尋結果只存在提前快取：CDN 與主機快取沒有副本，不必清。
    expect_same( [ false, false ], [ YSCacheSettingsRepo::defaults()['cache_search'], YSCacheEarly::config( YSCache::settings(), true )['cache_search'] ], 'searches are not cached by default' );
    expect_same( [ true, true, false ], $change( [ 'cache_search' => true ] ), 'caching searches leaves the CDN alone' );
    expect_same( [ true, true ], [ YSCache::settings( true )['cache_search'], YSCacheEarly::config( YSCache::settings(), true )['cache_search'] ], 'the option reaches the early cache' );
    expect_same( [ true, true, false ], $change( [ 'cache_search' => false ] ), 'and again when it is turned off' );
    expect_same( [ false, [] ], [ YSCacheSettingsRepo::defaults()['serve_ys_cart_visitors'], YSCacheEarly::config( YSCache::settings(), true )['marked_cart_sessions'] ], 'shoppers of YS CART get no cached pages by default' );
    expect_same( [ true, true, false ], $change( [ 'serve_ys_cart_visitors' => true ] ), 'serving them leaves the CDN alone' );
    expect_same( [ true, [ 'ys_ec_session' ] ], [ YSCache::settings( true )['serve_ys_cart_visitors'], YSCacheEarly::config( YSCache::settings(), true )['marked_cart_sessions'] ], 'the option reaches the reader' );
    expect_same( [ true, true, false ], $change( [ 'serve_ys_cart_visitors' => false ] ), 'and it can be turned off again' );

    // 「不要快取這個頁面」：YS MCP、命令列與其他外掛直接改文章欄位，每個請求都要聽得到；只清勾選的頁面。
    $layer = array_replace( $layer, [ 'provider' => 'cloudflare', 'zone_id' => str_repeat( 'a', 32 ), 'scope' => 'all', 'hostname' => '' ] );
    expect_same( true, YSCache::save( [ 'auto_purge' => false, 'providers' => [ 'cdn' => [ $layer ] ] ] ), 'a CDN that keeps the pages, automatic purges off' );
    $mark = static function ( int $post, string $hook ): void {
        $listeners = array_filter( $GLOBALS['actions'][ $hook ][10] ?? [], static fn ( $callback ): bool => $callback instanceof Closure );
        expect_same( 1, count( $listeners ), 'every request listens to ' . $hook );
        array_values( $listeners )[0]( 1, $post, YSCache::NEVER_CACHE_META, '1' );
    };
    $pages = [ '/members/', '/staff/', '/shop/' ];
    $seen = null;
    $changed = static function () use ( $pages, &$seen ): array {
        $now = array_map( static fn ( string $path ): ?array => YSCacheEarlyStore::snapshot( YSCacheEarly::directory(), $path ), $pages );
        $result = array_map( static fn ( ?array $old, ?array $new ): bool => $old !== $new, $seen ?? $now, $now );
        $seen = $now;
        return $result;
    };
    $changed();
    $GLOBALS['http'] = [];
    $mark( 42, 'added_post_meta' );
    expect_same( [ [ true, false, false ], [ [ 'files' => [ home_url( '/members/' ) ] ] ] ], [ $changed(), $GLOBALS['http'] ], 'automatic purges off: the marked page is cleared at once, on the CDN too' );
    // 自動清除開著：同一個請求勾的頁面在請求結束時一次清除，CDN 只排一筆工作，勾選當下不連外。
    expect_same( true, YSCache::save( [ 'auto_purge' => true, 'providers' => [ 'cdn' => [ $layer ] ] ] ), 'automatic purges on' );
    $changed();
    $GLOBALS['http'] = [];
    unset( $wpdb->rows['stock_purge_pending'] );
    $mark( 42, 'added_post_meta' );
    $mark( 43, 'updated_post_meta' );
    foreach ( $GLOBALS['actions']['shutdown'][ PHP_INT_MAX ] as $callback ) {
        if ( is_array( $callback ) && $callback[0] instanceof YSCacheInvalidation ) {
            $callback();
        }
    }
    $queued = array_keys( json_decode( $wpdb->rows['stock_purge_pending'] ?? '[]', true )['urls'] ?? [] );
    expect_same( [ [ true, true, false ], [ home_url( '/members/' ), home_url( '/staff/' ) ], [] ], [ $changed(), $queued, $GLOBALS['http'] ],
        'automatic purges on: both marked pages are cleared, and the CDN gets one job for them that is retried' );

    // 設定頁的說明。
    $GLOBALS['options'][ YSCacheUpkeep::OPTION ] = [
        'checked' => 1_800_000_000, 'next' => 1_800_003_600,
        'opcache' => [ 'last' => 1_799_990_000, 'refilled' => 7000, 'held' => 1_799_997_000, 'limits' => '128|10000', 'seen' => [] ],
        'object' => [],
    ];
    $html = YSCacheAdmin::upkeepStatusHtml( 'opcache' );
    foreach ( [ '128 MB', '2,700', '55.3%', 'opcache.memory_consumption', '117 mins' ] as $part ) {
        expect_same( true, str_contains( $html, $part ), 'the OPcache part of the settings page shows ' . $part . ': ' . $html );
    }
    expect_same( false, str_contains( $html, 'PHP-FPM' ), 'nothing about the server: ' . $html );
    $GLOBALS['fpm'] = false;
    $html = YSCacheAdmin::upkeepStatusHtml( 'opcache' );
    expect_same( true, str_contains( $html, 'only under PHP-FPM' ), 'a server without PHP-FPM: the page says why nothing is reset: ' . $html );
    $GLOBALS['fpm'] = true;
    $html = YSCacheAdmin::upkeepStatusHtml( 'object' );
    expect_same( true, str_contains( $html, 'Example Object Cache Drop-In' ), 'an object cache whose usage is unknown is shown by name: ' . $html );
    $GLOBALS['external_cache'] = false;
    expect_same( true, str_contains( YSCacheAdmin::upkeepStatusHtml( 'object' ), 'does not use an object cache' ), 'no object cache' );
    $GLOBALS['opcache_status'] = false;
    expect_same( true, str_contains( YSCacheAdmin::upkeepStatusHtml( 'opcache' ), 'must have OPcache enabled' ), 'no OPcache' );

    // 網站健康狀態：有事要請主機處理時才是「建議改善」。
    expect_same( true, isset( YSCacheSiteHealth::addTests( [] )['direct']['ys_cache_upkeep'] ), 'Site Health has a check for both caches' );
    $result = YSCacheSiteHealth::upkeep();
    expect_same( [ 'good', 'ys_cache_upkeep' ], [ $result['status'], $result['test'] ], 'nothing to do' );
    $GLOBALS['opcache_status'] = [ 'opcache_enabled' => true, 'cache_full' => true, 'memory_usage' => [ 'used_memory' => 128 * MB ] ];
    $result = YSCacheSiteHealth::upkeep();
    expect_same( [ 'recommended', true ], [ $result['status'], str_contains( $result['description'], 'opcache.memory_consumption' ) ], 'OPcache is too small' );

    // 清除全站的紀錄。沒有 CDN：這裡只看頁面快取。
    expect_same( true, YSCache::save( [ 'auto_purge' => true, 'providers' => [ 'cdn' => [] ] ] ), 'without a CDN' );
    $reason = static function ( callable $act ): ?string {
        ( new ReflectionProperty( YSCacheClears::class, 'recorded' ) )->setValue( null, [] );
        unset( $GLOBALS['options'][ YSCacheClears::OPTION ] );
        $act();
        return YSCacheClears::recent()[0]['reason'] ?? null;
    };
    foreach ( [
        'the purge button' => [ 'manual', static fn () => YSCache::purge( 'all' ) ],
        'the CDN button (the pages go too)' => [ 'manual', static fn () => YSCache::purge( 'cdn' ) ],
        'a purge by YS CACHE itself' => [ 'added_post_meta _ys_cache_never_cache 10', static fn () => YSCache::purge( 'all', 'added_post_meta _ys_cache_never_cache 10' ) ],
        'other settings' => [ 'settings', static fn () => YSCache::save( [ 'ttl_seconds' => 7200 ] ) ],
        'only the upkeep settings' => [ null, static fn () => YSCache::save( [ 'upkeep_hour' => 4 ] ) ],
        'a change that YSCacheInvalidation explains' => [ 'updated_option blogname', static fn () => YSCache::instance()->invalidateOnChange( 'updated_option blogname' ) ],
        'a change without an explanation' => [ 'wp_ajax_ys_cache_enhance', static function (): void {
            $GLOBALS['wp_current_filter'] = [ 'wp_ajax_ys_cache_enhance' ];
            YSCache::instance()->invalidateOnChange();
            unset( $GLOBALS['wp_current_filter'] );
        } ],
        'one page' => [ null, static fn () => YSCacheSettingsRepo::invalidatePage( '/about/' ) ],
        'the OPcache button' => [ null, static fn () => YSCache::purge( 'opcache' ) ],
    ] as $label => [ $expected, $act ] ) {
        expect_same( $expected, $reason( $act ), 'The reason of ' . $label );
        expect_same( $expected === null ? 0 : 1, YSCacheClears::recent()[0]['count'] ?? 0, 'Counted once: ' . $label );
    }
    // 沒有提前快取的網站（HTML 由 WordPress 或伺服器保存）一樣記下。
    expect_same( [ true, false ], [ YSCache::save( [ 'early' => false ] ), YSCacheEarly::owned() ], 'without the early cache' );
    expect_same( 'manual', $reason( static fn () => YSCache::purge( 'all' ) ), 'The reason without the early cache' );
    expect_same( [ true, true ], [ YSCache::save( [ 'early' => true ] ), YSCacheEarly::owned() ], 'and with it again' );

    // YS CLOUD 保存 HTML 時按「同步排除路徑」：新的路徑要整站清除一次才生效，原因是改了 YS CACHE 的設定，不是一個看不懂的掛鉤名稱。
    $cloud = [ 'enabled' => true, 'delegate_html' => true, 'url' => 'https://cloud.example.test', 'org_id' => 'a1b2c3d4-0000-4000-8000-000000000001',
        'domain_id' => 'a1b2c3d4-0000-4000-8000-000000000002', 'token' => str_repeat( 'f', 40 ) ];
    $before = $GLOBALS['wpdb']->rows;
    expect_same( true, YSCache::save( [ 'providers' => [ 'enhance' => $cloud ] ] ), 'a site whose pages are kept by YS CLOUD' );
    expect_same( [ true, true ], [ YSCache::delegatesToCloud( YSCache::settings( true ) ), YSCache::purgesWholeSite( YSCache::settings() ) ], 'which can only be purged as a whole' );
    $known = [];
    $GLOBALS['cloud_api'] = static function ( string $url, array $args ) use ( &$known ): array {
        if ( $args['method'] === 'POST' ) {
            $known[] = json_decode( $args['body'] );
        }
        return [ 'code' => 200, 'body' => json_encode( str_ends_with( $url, 'excluded_paths' ) ? $known : true ) ];
    };
    expect_same( 'settings', $reason( static function (): void {
        $GLOBALS['wp_current_filter'] = [ 'wp_ajax_ys_cache_enhance' ];
        $answer = endpoint( [ YSCacheAdmin::class, 'enhance' ], [ 'operation' => 'sync' ] );
        unset( $GLOBALS['wp_current_filter'] );
        expect_same( [ true, true ], [ $answer->ok, ( $answer->data['added'] ?? [] ) !== [] ], 'the paths are sent to YS CLOUD' );
    } ), 'The reason of a purge after new YS CLOUD exclusions' );
    unset( $GLOBALS['cloud_api'] );
    $GLOBALS['wpdb']->rows = $before;
    // 沒有把 HTML 交給 YS CLOUD 時可以逐頁清除；Weglot、ConveyThis 的翻譯頁網址換算不出來，也只能清除整站（檔尾）。
    expect_same( [ false, false ], [ YSCache::purgesWholeSite( YSCache::settings( true ) ), YSCache::purgesWholeSite( [ 'providers' => [ 'enhance' => [ 'delegate_html' => false ] + $cloud ] ] ) ],
        'other sites can purge single pages' );

    // YS CLOUD 連上了、頁面卻由 CDN（Cloudflare）保存：YS CLOUD 自己的伺服器快取裡沒有這些頁面（交給 CDN 的頁面都帶 X-Accel-Expires: 0），開著、
    // 關著或沒有回答都不必問它，照常逐頁清除 CDN：背景工作（內容或庫存改變）和「清除這一頁」（按鈕、命令、剛勾選「不要快取這個頁面」）都一樣。
    // 沒有 CDN 保存頁面時才問，它只能清除整站；HTML 交給它的網站不必問。只清本機（第二個參數是 false）時哪裡都不連。
    // CDN 連上了、但沒有確認過它會存頁面：照樣問。它的伺服器快取開著時，背景工作仍然逐頁清除 CDN；它沒有回答時先不清（CDN 會從它那裡拿回舊頁），稍後重試。
    $edge = [ 'provider' => 'cloudflare', 'enabled' => true, 'zone_id' => '0123456789abcdef0123456789abcdef', 'token' => str_repeat( 'e', 40 ), 'hostname' => 'store.example.test',
        'scope' => 'all', 'html_cache_verified' => true ];
    $unsure = [ 'html_cache_verified' => false ] + $edge;
    $single = [ [ 'YS CACHE ok', 'Cloudflare (store.example.test) ok' ], [ 'POST cloudflare' ] ];
    foreach ( [
        'a CDN, its server cache off' => [ false, false, [ $edge ], $single, $single ],
        'a CDN, its server cache on' => [ false, true, [ $edge ], $single, $single ],
        'a CDN, no answer from it' => [ false, null, [ $edge ], $single, $single ],
        'a CDN, the pages kept by it' => [ true, true, [ $edge ], [ [ 'YS CACHE ok', 'YS CLOUD skipped' ], [] ], [ [ 'YS CACHE skipped', 'YS CLOUD error' ], [] ] ],
        'no CDN, its server cache off' => [ false, false, [], [ [ 'YS CACHE ok' ], [ 'GET cloud' ] ], [ [ 'YS CACHE ok' ], [ 'GET cloud' ] ] ],
        'no CDN, its server cache on' => [ false, true, [], [ [ 'YS CACHE ok', 'YS CLOUD skipped' ], [ 'GET cloud' ] ], [ [ 'YS CACHE ok', 'YS CLOUD error' ], [ 'GET cloud' ] ] ],
        'no CDN, no answer from it' => [ false, null, [], [ [ 'YS CACHE ok', 'YS CLOUD error, later again' ], [ 'GET cloud' ] ], [ [ 'YS CACHE ok', 'YS CLOUD error' ], [ 'GET cloud' ] ] ],
        'a CDN that may not keep pages, its server cache off' => [ false, false, [ $unsure ], [ $single[0], [ 'GET cloud', 'POST cloudflare' ] ], [ $single[0], [ 'GET cloud', 'POST cloudflare' ] ] ],
        'a CDN that may not keep pages, its server cache on' => [ false, true, [ $unsure ], [ [ 'YS CACHE ok', 'YS CLOUD skipped', $single[0][1] ], [ 'GET cloud', 'POST cloudflare' ] ], [ [ 'YS CACHE ok', 'YS CLOUD error' ], [ 'GET cloud' ] ] ],
        'a CDN that may not keep pages, no answer from it' => [ false, null, [ $unsure ], [ [ 'YS CACHE ok', 'YS CLOUD error, later again' ], [ 'GET cloud' ] ], [ [ 'YS CACHE ok', 'YS CLOUD error' ], [ 'GET cloud' ] ] ],
    ] as $label => [ $delegated, $state, $layers, $job, $button ] ) {
        expect_same( true, YSCache::save( [ 'providers' => [ 'enhance' => [ 'delegate_html' => $delegated ] + $cloud, 'cdn' => $layers ] ] ), 'YS CLOUD connected: ' . $label );
        $settings = YSCache::settings( true );
        expect_same( [ $delegated, $layers === [ $edge ], $layers !== [] ], [ YSCache::delegatesToCloud( $settings ), YSCache::hasEdgeHtml( $settings ), ! empty( $settings['providers']['cdn'][0]['enabled'] ) ], 'the settings are stored: ' . $label );
        $asked = [];
        $files = [];
        $GLOBALS['cloud_api'] = static function ( string $url, array $args ) use ( &$asked, &$files, $state ): array {
            $cdn = str_contains( $url, 'api.cloudflare.com' );
            $asked[] = $args['method'] . ( $cdn ? ' cloudflare' : ' cloud' );
            $files = $cdn ? json_decode( $args['body'], true ) : $files;
            return $cdn ? [ 'code' => 200, 'body' => '{"success":true}' ] : [ 'code' => $state === null ? 503 : 200, 'body' => json_encode( $state ) ];
        };
        $told = static function ( array $results ) use ( &$asked, &$files ): array {
            $told = [ array_map( static fn ( array $result ): string => $result['layer'] . ' ' . $result['status'] . ( empty( $result['retryable'] ) ? '' : ', later again' ), $results ), $asked, $files ];
            [ $asked, $files ] = [ [], [] ];
            return $told;
        };
        $page = 'https://store.example.test/soap/';
        $cleared = static fn ( array $expected ): array => [ ...$expected, in_array( 'POST cloudflare', $expected[1], true ) ? [ 'files' => [ $page ] ] : [] ];
        expect_same( $cleared( $job ), $told( YSCache::purgeStockPages( [ $page ], $settings['providers'] ) ), 'A changed page, YS CLOUD connected: ' . $label );
        expect_same( $cleared( $button ), $told( YSCache::purgePage( $page ) ), 'Purging one page, YS CLOUD connected: ' . $label );
        expect_same( [ [ $button[0][0] ], [], [] ], $told( YSCache::purgePage( $page, false ) ), 'Purging only the own copy, YS CLOUD connected: ' . $label );
        unset( $GLOBALS['cloud_api'] );
        $GLOBALS['wpdb']->rows = $before;
    }
    YSCache::settings( true );

    // 讀不到設定（資料庫忙、連線剛好斷掉）不是「還沒有設定」，這時手上的是預設值：照它存檔，沒送的設定（CDN 金鑰、排除規則）就不見了；
    // 照它檢查 drop-in，這一個請求就把整站的提前快取關掉。
    expect_same( [ true, true ], [ YSCache::save( [ 'enabled' => true, 'exclude_paths' => '/private/', 'always_purge' => '/news/', 'providers' => [ 'cdn' => [ $layer ] ] ] ), YSCacheEarly::owned() ], 'settings that must not get lost' );
    $stored = $wpdb->rows['settings'];
    $pages = epoch();
    // 一個新的請求：還沒有讀過設定，接下來 $failing 次讀取失敗（問「有沒有存過設定」的查詢也算）。
    $request = static function ( int $failing ) use ( $wpdb ): void {
        foreach ( [ 'settings', 'unread' ] as $name ) {
            ( new ReflectionProperty( YSCacheSettingsRepo::class, $name ) )->setValue( null, [] );
        }
        $wpdb->failing = $failing;
    };
    // init：每個請求都檢查 drop-in。
    $attached = static function (): bool {
        foreach ( $GLOBALS['actions']['init'][1] as $callback ) {
            $callback();
        }
        return YSCacheEarly::owned();
    };
    $request( 1 );
    expect_same( [ '/private/', 1, true ], [ YSCache::settings()['exclude_paths'], count( YSCache::settings()['providers']['cdn'] ?? [] ), $attached() ], 'a read that fails once is tried again' );
    $request( -1 );
    expect_same( [ true, $pages ], [ $attached(), epoch() ], 'a request that cannot read the settings leaves the early cache alone' );
    // 資料表壞掉好幾天時每個請求都走到這裡：讀不到就不做，不必馬上再讀一次。沒有值時會再問一次，所以是兩個查詢。
    expect_same( -3, $wpdb->failing, 'and does not ask again right away' );
    // 預載與清理的排程也是每個請求檢查：預設值是快取關著，照它做就取消了。
    $scheduled = static function (): array {
        YSCachePrune::maintainSchedule();
        YSCachePreload::maintainSchedule();
        return array_values( array_intersect( [ YSCachePreload::HOOK, YSCachePrune::HOOK ], array_column( $GLOBALS['cron'], 0 ) ) );
    };
    foreach ( [ 'a normal request schedules both jobs' => 0, 'a request that cannot read the settings keeps them' => -1 ] as $label => $failing ) {
        $request( $failing );
        expect_same( [ YSCachePreload::HOOK, YSCachePrune::HOOK ], $scheduled(), $label );
    }
    $request( -1 );
    $GLOBALS['cron_request'] = true;
    expect_same( [ false, [ YSCachePreload::HOOK, YSCachePrune::HOOK ] ], [ YSCachePreload::run(), $scheduled() ], 'and so does the preload itself' );
    $GLOBALS['cron_request'] = false;
    $request( -1 );
    expect_same( [ false, true ], [ YSCacheSettingsRepo::readable(), YSCacheSettingsRepo::stored() ], 'asked first: they cannot be read, and that is not a new site' );
    $request( 0 );
    expect_same( [ true, true ], [ YSCacheSettingsRepo::readable(), YSCacheSettingsRepo::stored() ], 'asked first: they can be read' );
    foreach ( [
        'one setting' => static fn (): bool => YSCache::save( [ 'upkeep_hour' => 4 ] ),
        'turning the cache on' => static fn (): bool => YSCache::enable(),
        'the settings page' => static function (): bool {
            $response = endpoint( [ YSCacheAdmin::class, 'save' ], [ 'settings' => addslashes( json_encode( [ 'upkeep_hour' => 4 ] ) ) ] );
            expect_same( true, $response->ok || str_contains( $response->data['message'], 'could not be read' ), 'the settings page says why: ' . json_encode( $response->data ) );
            return $response->ok;
        },
    ] as $label => $act ) {
        $request( -1 );
        expect_same( [ false, $stored, $pages ], [ $act(), $wpdb->rows['settings'], epoch() ], 'settings that cannot be read are not written over: ' . $label );
        $request( 0 );
        expect_same( [ true, '/private/', 1 ], [ $act(), YSCache::settings( true )['exclude_paths'], count( YSCache::settings()['providers']['cdn'] ?? [] ) ], 'and the next request keeps the others: ' . $label );
        $wpdb->rows['settings'] = $stored;
        $pages = epoch();
    }
    // YS CLOUD 的三個動作、尋找 CDN 的設定也一樣：照預設值同步的話，沒有送出排除路徑，畫面卻說已經同步；照預設值找，存著的金鑰就不見了。
    $asked = 0;
    $GLOBALS['cloud_api'] = static function () use ( &$asked ): array {
        $asked++;
        return [ 'code' => 200, 'body' => 'true' ];
    };
    foreach ( [ 'status', 'preview', 'sync' ] as $operation ) {
        $request( -1 );
        $response = endpoint( [ YSCacheAdmin::class, 'enhance' ], [ 'operation' => $operation, 'connection' => '{}' ] );
        expect_same( [ false, true, 0 ], [ $response->ok, str_contains( $response->data['message'] ?? '', 'could not be read' ), $asked ], 'YS CLOUD, settings that cannot be read: ' . $operation );
    }
    $request( -1 );
    $response = endpoint( [ YSCacheAdmin::class, 'discoverCdn' ], [ 'row' => '{"provider":"cloudflare"}', 'index' => '0' ] );
    expect_same( [ false, true, 0 ], [ $response->ok, str_contains( $response->data['message'] ?? '', 'could not be read' ), $asked ], 'looking up a CDN, settings that cannot be read' );
    unset( $GLOBALS['cloud_api'] );
    // 同一個請求先讀到了、重新讀取時才失敗：用先前讀到的。
    $request( 0 );
    YSCache::settings();
    $wpdb->failing = -1;
    expect_same( [ '/private/', true ], [ YSCache::settings( true )['exclude_paths'], YSCache::knownSettings() !== null ], 'an earlier read of this request is used when reading again fails' );
    // 設定頁把畫面上的每一項都存回去：讀不到時不顯示表單。
    $request( -1 );
    ob_start();
    YSCacheAdmin::render();
    $page = (string) ob_get_clean();
    expect_same( [ false, true ], [ str_contains( $page, '<form' ), str_contains( $page, 'could not be read' ) ], 'the settings page shows no form with defaults that could be saved' );
    // 別的請求剛改了設定：背景工作要的是現在存著的。
    $request( 0 );
    YSCache::settings();
    $wpdb->rows['settings'] = json_encode( [ 'exclude_paths' => '/other/' ] + json_decode( $stored, true ) );
    expect_same( [ '/private/', '/other/' ], [ YSCache::knownSettings()['exclude_paths'], YSCache::knownSettings( true )['exclude_paths'] ], 'settings that another request has changed are read again when asked for' );
    // 重讀失敗時手上的是舊的：背景工作照它判斷，會把別的請求剛替新的 CDN 排入的工作刪掉。
    $other = $wpdb->rows['settings'];
    foreach ( [ 'once' => [ 2, '/other/' ], 'every time' => [ -1, null ] ] as $label => [ $failing, $expected ] ) {
        $wpdb->rows['settings'] = $stored;
        $request( 0 );
        YSCache::settings();
        $wpdb->rows['settings'] = $other;
        $wpdb->failing = $failing;
        expect_same( $expected, YSCache::knownSettings( true )['exclude_paths'] ?? null, 'reading them again fails ' . $label );
    }
    $wpdb->rows['settings'] = $stored;
    $wpdb->failing = 0;
    // 請求開始時讀不到、後來讀得到：要改寫或清除之前再讀一次，照存著的設定做，不是照手上的預設值。
    $soap = home_url( '/soap/' );
    $group = static fn (): ?array => YSCacheEarlyStore::snapshot( YSCacheEarly::directory(), '/soap/' );
    $late = static function () use ( $request ): void {
        $request( 2 );
        expect_same( '', YSCache::settings()['exclude_paths'], 'the first read of this request fails' );
    };
    $late();
    $response = endpoint( [ YSCacheAdmin::class, 'save' ], [ 'settings' => addslashes( json_encode( [ 'upkeep_hour' => 3 ] ) ) ] );
    expect_same( [ true, 'Settings saved. Cached pages were kept.', '/private/', $pages ], [ $response->ok, $response->data['message'], YSCache::settings( true )['exclude_paths'], epoch() ],
        'read again: the settings page compares with the stored settings' );
    $wpdb->rows['settings'] = $stored;
    $late();
    expect_same( [ '/news/' ], YSCache::alwaysPurgePaths(), 'read again: the pages that are always purged' );
    $late();
    unset( $wpdb->rows['stock_purge_pending'] );
    $old = $group();
    expect_same( [ true, true, $pages, [ $soap ] ], [ YSCache::instance()->invalidateStockOnChange( [ $soap ], true ), $group() !== $old, epoch(), array_keys( json_decode( $wpdb->rows['stock_purge_pending'] ?? '[]', true )['urls'] ?? [] ) ],
        'read again: a changed page is cleared alone, and the CDN gets its job' );
    $wpdb->rows['settings'] = json_encode( [ 'auto_purge' => false ] + json_decode( $stored, true ) );
    $late();
    $changed();
    $GLOBALS['http'] = [];
    $mark( 42, 'added_post_meta' );
    expect_same( [ [ true, false, false ], [ [ 'files' => [ home_url( '/members/' ) ] ] ] ], [ $changed(), $GLOBALS['http'] ], 'read again: a page marked “never cache” is cleared at once when automatic purges are off' );
    // 勾選當下兩次都讀不到、請求結束時讀得到：自己的副本當場清掉，CDN 在請求結束時清。
    $request( 4 );
    $GLOBALS['http'] = $GLOBALS['actions']['shutdown'][0] = [];
    $mark( 42, 'added_post_meta' );
    expect_same( [ [ true, false, false ], [], 0 ], [ $changed(), $GLOBALS['http'], $wpdb->failing ], 'not readable while the page is marked: its own copy is gone at once' );
    $GLOBALS['doing_action'] = 'shutdown';
    foreach ( $GLOBALS['actions']['shutdown'][0] as $callback ) {
        $callback();
    }
    $GLOBALS['doing_action'] = null;
    expect_same( [ [ 'files' => [ home_url( '/members/' ) ] ] ], $GLOBALS['http'], 'and the CDN gets it at the end of the request' );
    $wpdb->rows['settings'] = $stored;
    // 只有提前快取在看的選項（YSCacheEarly::observeChanges()）：CDN 一樣要排入。
    $option = static function ( string $name ): void {
        foreach ( $GLOBALS['actions']['updated_option'][10] as $callback ) {
            $callback instanceof Closure ? $callback( $name ) : $callback( $name, 'no', 'yes' );
        }
    };
    foreach ( [ 'readable' => 0, 'read again' => 2, 'not readable at all' => -1 ] as $label => $failing ) {
        $request( $failing );
        YSCache::settings();
        unset( $wpdb->rows['enhance_purge_pending'] );
        $GLOBALS['cron'] = [];
        $pages = epoch();
        $option( 'woocommerce_coming_soon' );
        expect_same( [ true, $failing >= 0, $failing < 0 ], [ epoch() !== $pages, isset( $wpdb->rows['enhance_purge_pending'] ), in_array( [ 'ys_cache_retry_enhance_purge', [ 'ys_cache_purge_owed' ] ], $GLOBALS['cron'], true ) ],
            'an option that only the early cache watches: ' . $label );
    }
    // 其他外掛給的網址：讀不到設定就不知道有沒有網域別名，不能當成別的網站丟掉。
    foreach ( [ 'readable' => [ 0, null ], 'not readable' => [ -1, 'https://www.example.test/soap/' ] ] as $label => [ $failing, $expected ] ) {
        $request( $failing );
        expect_same( $expected, YSCache::ownAddress( 'https://www.example.test/soap/' ), 'an address on another host: ' . $label );
    }

    // 一直讀不到：不知道有哪些層，也不知道「永遠清除」的清單，自己的頁面全部清掉。讀取器留著，不清的話舊的價格與庫存會一直送到到期。
    foreach ( [
        'a changed page' => [ 'unreadable', static fn (): bool => YSCache::instance()->invalidateStockOnChange( [ $soap ], true ) ],
        'a sold product' => [ 'unreadable', static fn (): bool => YSCache::instance()->invalidateStockOnChange( [ $soap ] ) ],
        'a change of the whole site' => [ 'updated_option blogname', static function (): bool {
            YSCache::instance()->invalidateOnChange( 'updated_option blogname' );
            return false;
        } ],
    ] as $label => [ $expected, $act ] ) {
        $request( -1 );
        $pages = epoch();
        $answer = null;
        expect_same( $expected, $reason( static function () use ( $act, &$answer ): void {
            $answer = $act();
        } ), 'The reason, settings that cannot be read: ' . $label );
        expect_same( [ false, true, true ], [ $answer, epoch() !== $pages, YSCacheEarly::owned() ], 'all own pages are cleared, and the reader stays: ' . $label );
    }
    // 伺服器與 CDN：等讀得到設定時清一次整站。還是讀不到就再等，不重複清自己的頁面。
    $owed = [ 'ys_cache_retry_enhance_purge', [ 'ys_cache_purge_owed' ] ];
    // 沒有做成、再試的那一個，參數多了期限。
    $again = static fn (): int => count( array_filter( $GLOBALS['cron'], static fn ( array $event ): bool => $event[0] === $owed[0] && $event[1][0] === $owed[1][0] && count( $event[1] ) === 2 ) );
    expect_same( [ $owed ], $GLOBALS['cron'], 'the server and the CDN get one job for all of these changes' );
    foreach ( [ 'still not readable' => -1, 'readable, reading fails once' => 2, 'readable' => 0 ] as $label => $failing ) {
        $request( $failing );
        $GLOBALS['cron'] = [];
        unset( $wpdb->rows['enhance_purge_pending'] );
        $pages = epoch();
        YSCacheEnhancePurge::run( ...$owed[1] );
        expect_same( [ $failing >= 0, $failing >= 0, $failing < 0 ], [ epoch() !== $pages, isset( $wpdb->rows['enhance_purge_pending'] ), $again() === 1 ], 'the job for the server and the CDN: ' . $label );
    }
    // 讀得到設定，清除卻沒有做成（資料表寫不進去；命令列以別的使用者執行，碰不到存頁面的資料夾）：外層先不清，免得又從我們這裡拿到舊頁面。
    // 一樣欠著，讓排程再清一次整站。
    foreach ( [
        'a change of the whole site' => static fn () => YSCache::instance()->invalidateOnChange( 'updated_option blogname' ),
        'an option that only the early cache watches' => static fn () => $option( 'woocommerce_coming_soon' ),
    ] as $label => $act ) {
        $request( 0 );
        $GLOBALS['cron'] = [];
        unset( $wpdb->rows['enhance_purge_pending'] );
        $wpdb->broken = true;
        $act();
        expect_same( [ [ $owed ], false ], [ $GLOBALS['cron'], isset( $wpdb->rows['enhance_purge_pending'] ) ], 'a clear that failed is owed: ' . $label );
        $wpdb->broken = false;
        $GLOBALS['cron'] = [];
        $act();
        expect_same( [ false, true ], [ in_array( $owed, $GLOBALS['cron'], true ), isset( $wpdb->rows['enhance_purge_pending'] ) ], 'a clear that worked is not: ' . $label );
    }
    $GLOBALS['cron'] = [];
    unset( $wpdb->rows['enhance_purge_pending'] );
    $wpdb->broken = true;
    expect_same( [ 'owed', [] ], [ $reason( static function () use ( $wpdb, $owed, $again ): void {
        YSCacheEnhancePurge::run( ...$owed[1] );
        expect_same( [ 1, 1 ], [ $again(), count( $GLOBALS['cron'] ) ], 'the job fails as well: it stays owed' );
        $wpdb->broken = false;
        $GLOBALS['cron'] = [];
        YSCacheEnhancePurge::run( ...$owed[1] );
    } ), array_values( array_filter( $GLOBALS['cron'], static fn ( array $event ): bool => $event[1][0] === $owed[1][0] ) ) ], 'the job works: nothing is owed any more, and the list of clears says why' );
    expect_same( true, str_contains( YSCacheClears::describe( [ 'reason' => 'owed', 'source' => 'cron', 'count' => 1, 'first' => 1, 'last' => 1 ] ), 'earlier change' ), 'in words' );
    // 按鈕與命令：自己的頁面照樣清掉，並說明其他層還沒有清。只清自己的頁面、OPcache、物件快取時用不到設定，不必說。
    $told = static fn ( array $results ): array => array_map( static fn ( array $result ): string => $result['layer'] . ' ' . $result['status']
        . ( str_contains( $result['message'], 'could not be read' ) ? ', could not be read' : '' ), $results );
    $unread = 'YS CACHE error, could not be read';
    foreach ( [
        'all' => [ [ 'YS CACHE ok', $unread ], true ],
        'cdn' => [ [ 'YS CACHE ok', $unread ], true ],
        'local' => [ [ 'YS CACHE ok' ], true ],
        'opcache' => [ [ 'OPcache ok' ], false ],
        'object' => [ [ 'Object cache skipped' ], false ],
    ] as $scope => $expected ) {
        $request( -1 );
        $pages = epoch();
        $GLOBALS['cleared'] = [];
        expect_same( $expected, [ $told( YSCache::purge( $scope ) ), epoch() !== $pages ], 'Purging without readable settings: ' . $scope );
    }
    // 資料表不見或壞掉時也寫不進去：同樣要說出原因。
    $wpdb->broken = true;
    foreach ( [ 'all' => [ 'YS CACHE error', $unread ], 'local' => [ 'YS CACHE error' ] ] as $scope => $expected ) {
        $request( -1 );
        expect_same( $expected, $told( YSCache::purge( $scope ) ), 'Purging without the table: ' . $scope );
    }
    $request( -1 );
    expect_same( [ 'YS CACHE error', $unread ], $told( YSCache::purgePage( $soap ) ), 'Purging one page without the table' );
    $wpdb->broken = false;
    foreach ( [ 'this page' => [ true, [ 'YS CACHE ok', $unread ] ], 'only the own copy' => [ false, [ 'YS CACHE ok' ] ] ] as $label => [ $outer, $expected ] ) {
        $request( -1 );
        $pages = epoch();
        $old = $group();
        expect_same( [ $expected, true, $pages ], [ $told( YSCache::purgePage( $soap, $outer ) ), $group() !== $old, epoch() ], 'Purging one page without readable settings: ' . $label );
    }
    // 停用外掛：讀取器照樣卸下，設定留著。
    $request( -1 );
    expect_same( [ false, $stored, false ], [ YSCache::disable(), $wpdb->rows['settings'], YSCacheEarly::owned() ], 'switching the plugin off removes the reader and keeps the settings' );
    // 還沒有存過設定和讀不到是兩回事。設定真的寫著關閉時，照樣卸下留著的 drop-in。
    $request( 0 );
    expect_same( [ true, true ], [ YSCache::save( [] ), YSCacheEarly::owned() ], 'attached again' );
    $wpdb->rows['settings'] = json_encode( [ 'enabled' => false ] + json_decode( $stored, true ) );
    $request( 0 );
    expect_same( false, $attached(), 'settings that say off remove the reader' );
    unset( $wpdb->rows['settings'] );
    $request( 0 );
    expect_same( [ false, false, true ], [ YSCacheSettingsRepo::stored(), YSCache::knownSettings()['enabled'] ?? null, YSCache::enable() ], 'a site without stored settings can turn the cache on' );

    // 命令列的 status：命令列有自己的 OPcache，顯示的是網頁上一次檢查記下的用量。
    ( new ReflectionProperty( YSCacheStorage::class, 'sapi' ) )->setValue( null, null );
    $GLOBALS['options'][ YSCacheUpkeep::OPTION ]['opcache']['seen'] = [ 'full' => true, 'names_full' => false, 'used' => 120 * MB, 'total' => 128 * MB, 'files' => 2700, 'rate' => 55.3, 'restarting' => false, 'limits' => '128|10000' ];
    $GLOBALS['opcache_status'] = false;
    $shown = YSCacheCli::report()['upkeep'];
    expect_same( [ 1_800_000_000, 128 * MB, true, 7000, [] ], [ $shown['checked'], $shown['opcache']['total'], $shown['opcache']['full'], $shown['opcache']['refilled'], $shown['object'] ],
        'wp ys-cache status shows what the website saw' );

    define( 'WEGLOT_VERSION', '6.5.1' );
    expect_same( true, YSCache::purgesWholeSite( YSCache::settings() ), 'translated addresses that nobody can work out need a purge of the whole site' );

    echo "Settings tests passed.\n";
}
