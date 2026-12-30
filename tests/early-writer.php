<?php
/**
 * php tests/early-writer.php
 *
 * 早期快取寫入端：PixelYourSite 共用防護、noscript eid 移除與 Set-Cookie 規則的純函式檢查，
 * 以及用 PHP 內建伺服器跑完整流程（早期讀取器 MISS → WordPress 渲染並寫入 → 早期讀取器命中）。
 */

namespace PixelYourSite {
    /** 測試用的 PixelYourSite 主程式：只提供寫入端會詢問的機器人與快取預載判斷（沒有設定時與沒有載入主物件相同）。 */
    function PYS(): ?object {
        return $GLOBALS['fixture_pys'] ?? null;
    }
}

namespace {
    use YangSheep\Cache\YSCacheIntegrations as Integrations;

    const FIXTURE_HOST = 'store.example.test';
    const FIXTURE_DESKTOP = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/148.0.0.0 Safari/537.36';
    const FIXTURE_PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';
    const FIXTURE_EVENT_ID = 'abcdef01-2345-4678-9abc-def012345678';

    /** PixelYourSite Pro 12.6.8 在 AJAX 伺服器事件模式下替訪客輸出的設定（節錄）。 */
    function pixel_options( array $overrides = [] ): array {
        return array_replace_recursive( [
            'staticEvents' => [ 'facebook' => [ 'init_event' => [ [
                'name' => 'PageView', 'eventID' => FIXTURE_EVENT_ID, 'pixelIds' => [ '123456789012345' ],
                'params' => [ 'page_title' => 'Fixture', 'post_type' => 'page', 'plugin' => 'PixelYourSite', 'user_role' => 'guest' ],
            ] ] ] ],
            'dynamicEvents' => [], 'triggerEvents' => [], 'triggerEventTypes' => [],
            'facebook' => [ 'pixelIds' => [ '123456789012345' ], 'advancedMatching' => [], 'advancedMatchingEnabled' => false ],
            'ga' => [ 'trackingIds' => [ 'G-FIXTURE' ] ],
            'ajaxUrl' => 'https://' . FIXTURE_HOST . '/wp-admin/admin-ajax.php',
            'ajax_event' => 'a1b2c3d4e5',
            'ajaxForServerEvent' => '1', 'ajaxForServerStaticEvent' => '1', 'send_external_id' => '1',
            'tracking_analytics' => [ 'TrafficSource' => 'direct', 'userDataEnable' => true,
                'userData' => [ 'emails' => [], 'phones' => [], 'addresses' => [] ] ],
            'user_id' => '0',
        ], $overrides );
    }

    function pixel_markup( array $options, string $eid = '123456789012345' . FIXTURE_EVENT_ID ): string {
        return '<script id="pys-js-extra">' . "\nvar pysOptions = " . json_encode( $options ) . ";\n//# sourceURL=pys-js-extra\n</script>\n"
            . '<script id="pys-js" defer src="https://' . FIXTURE_HOST . '/wp-content/plugins/pixelyoursite-pro/dist/scripts/public.js?ver=12.6.8"></script>'
            // PixelYourSite 每頁都印這段靜態觀察程式，即使沒有 late event。
            . "<script>document.addEventListener('DOMContentLoaded',function(){window.pysLate=document.getElementById('pys_late_event');});</script>"
            . '<noscript><img height="1" width="1" style="display: none;" src="https://www.facebook.com/tr?id=123456789012345&ev=PageView&noscript=1&cd%5Bpage_title%5D=Fixture&eid=' . $eid . '" alt=""></noscript>';
    }

    function fixture_page( string $body ): string {
        return '<!doctype html><html lang="zh-TW"><head><meta charset="utf-8"><title>Fixture</title></head><body>' . $body . '</body></html>';
    }

    if ( PHP_SAPI === 'cli-server' && getenv( 'YS_EARLY_WRITER_ROOT' ) ) {
        $root = (string) getenv( 'YS_EARLY_WRITER_ROOT' );
        define( 'ABSPATH', $root . '/public/' );
        define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
        define( 'YS_CACHE_DIR', dirname( __DIR__ ) . '/' );
        define( 'YS_CACHE_VERSION', 'test' );
        define( 'YS_CACHE_STORAGE_ROOT', $root . '/storage' );
        define( 'WP_CACHE', true );
        define( 'DAY_IN_SECONDS', 86400 );
        define( 'HOUR_IN_SECONDS', 3600 );
        define( 'MINUTE_IN_SECONDS', 60 );
        define( 'MONTH_IN_SECONDS', 30 * DAY_IN_SECONDS );
        $_SERVER['DOCUMENT_ROOT'] = ABSPATH;
        // TLS 由前端代理終止。
        $_SERVER['HTTPS'] = 'on';
        $path = (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
        if ( isset( $_SERVER['HTTP_X_FIXTURE_COMPRESS'] ) ) {
            ini_set( 'zlib.output_compression', '4096' ); // 主機讓 PHP 自己壓縮頁面，每 4 KB 送出一段。
        }
        // 模擬 wp-config.php 在讀取器之前存下原始網址（之後由 /raw-uri/ 印出）。
        $GLOBALS['fixture_raw_uri'] = (string) $_SERVER['REQUEST_URI'];

        // wp-settings.php 在 WordPress 載入前執行 advanced-cache.php。
        if ( ! str_starts_with( $path, '/__' ) && is_file( WP_CONTENT_DIR . '/advanced-cache.php' ) ) {
            include WP_CONTENT_DIR . '/advanced-cache.php';
        }
        // TranslatePress SEO Pack：plugins_loaded 時把翻譯後的 slug 換回原文，WordPress 以原文 slug 解析。
        if ( str_starts_with( $path, '/de/hallo-welt/' ) ) {
            $_SERVER['REQUEST_URI'] = '/de/hello-world/' . substr( (string) $_SERVER['REQUEST_URI'], strlen( '/de/hallo-welt/' ) );
        }

        function fixture_log( string $line ): void {
            file_put_contents( getenv( 'YS_EARLY_WRITER_ROOT' ) . '/events.log', $line . "\n", FILE_APPEND | LOCK_EX );
        }
        function is_admin() { return false; }
        function is_multisite() { return false; }
        function add_action( string $hook, $callback, int $priority = 10, int $accepted = 1 ) {
            $GLOBALS['fixture_actions'][ $hook ][] = [ $callback, $priority, $accepted ];
            return true;
        }
        // 寫入端用自己的回呼（YSCache::skipPixelSession）；預載與其他外掛加上的 __return_true 不能被它撤掉。
        function remove_filter( string $hook, $callback, ...$args ) {
            if ( $hook === 'wp_redirect' ) {
                $kept = array_filter( $GLOBALS['fixture_redirect_filters'][ $args[0] ?? 10 ] ?? [], static fn ( $one ): bool => $one !== $callback );
                $GLOBALS['fixture_redirect_filters'][ $args[0] ?? 10 ] = $kept;
            }
            if ( $hook === 'pys_skip_session' ) {
                header( $callback === [ 'YangSheep\Cache\YSCache', 'skipPixelSession' ] ? 'X-Fixture-Pys-Skip-Session-Removed: yes' : 'X-Fixture-Pys-Foreign-Filter-Removed: yes' );
            }
            return true;
        }
        // wp_redirect 的回呼照優先序記下來，供 wp_redirect() 使用（結尾斜線的測試）。
        function add_filter( string $hook, $callback, ...$args ) {
            if ( $hook === 'wp_redirect' ) {
                $GLOBALS['fixture_redirect_filters'][ $args[0] ?? 10 ][] = $callback;
                ksort( $GLOBALS['fixture_redirect_filters'] );
            }
            if ( $hook === 'pys_skip_session' ) {
                header( 'X-Fixture-Pys-Skip-Session: ' . ( $callback === [ 'YangSheep\Cache\YSCache', 'skipPixelSession' ] ? 'yes' : 'other' ) );
            }
            if ( $hook === 'wp_redirect' && $callback === [ 'YangSheep\Cache\YSCache', 'restoreStrippedQuery' ] ) {
                header( 'X-Fixture-Redirect-Filter: yes' );
            }
            return true;
        }
        function has_filter( ...$args ) { return false; }
        function did_filter( string $hook ): int { return $GLOBALS['fixture_did_filter'][ $hook ] ?? 0; }
        // 舊版 PixelYourSite（X-Fixture-Legacy-Pys）：寫入端拿掉它在 wp 優先序 10 開 session 的動作。
        function remove_action( string $hook, $callback, $priority = 10 ) {
            $GLOBALS['fixture_removed_actions'][] = [ $hook, $callback, $priority ];
            $GLOBALS['fixture_actions'][ $hook ] = array_filter( $GLOBALS['fixture_actions'][ $hook ] ?? [], static fn ( array $step ): bool => $step[0] !== $callback || $step[1] !== $priority );
            if ( $hook === 'wp' && $priority === 10 && is_array( $callback ) && $callback === [ $GLOBALS['fixture_pys'] ?? null, 'controllSessionStart' ] ) {
                header( 'X-Fixture-Pys-Action-Removed: yes' );
            }
            return true;
        }
        function apply_filters( string $hook, $value, ...$args ) {
            if ( $hook === 'nonce_life' ) {
                // 主檔載入時就把 sawNonce() 掛在最後（ys-cache.php）。
                return YangSheep\Cache\YSCacheIntegrations::sawNonce( $GLOBALS['fixture_nonce_lives'][ $args[0] ?? -1 ] ?? $GLOBALS['fixture_nonce_life'] ?? $value, $args[0] ?? -1 );
            }
            // YS CART 3.0.7 起：這個網站的快取頁也能給購物車有商品的訪客看。throw：它的回呼出錯。
            if ( $hook === 'ys_ec_page_cache_cart_visitors' && isset( $_SERVER['HTTP_X_FIXTURE_SHOPPERS'] ) ) {
                return $_SERVER['HTTP_X_FIXTURE_SHOPPERS'] === 'throw' ? throw new Error( 'fixture: YS CART failed' ) : [ 'yes' => true, 'word' => 'yes' ][ $_SERVER['HTTP_X_FIXTURE_SHOPPERS'] ] ?? $value;
            }
            // 網站放寬寫入端接受的 cookie。
            if ( $hook === 'ys_cache_writer_cookie_prefixes' && isset( $_SERVER['HTTP_X_FIXTURE_WRITER_PREFIX'] ) ) {
                return [ ...$value, $_SERVER['HTTP_X_FIXTURE_WRITER_PREFIX'] ];
            }
            // 網站開啟 Fluent Forms 的 nonce 驗證。
            if ( $hook === 'fluentform/nonce_verify' ) {
                return isset( $_SERVER['HTTP_X_FIXTURE_VERIFY_FORMS'] ) ? true : $value;
            }
            if ( $hook === 'ys_cache_allow_request' ) {
                return $GLOBALS['fixture_allow_request'] ?? $value;
            }
            // 站方宣告依訪客所在地計價（ys_cache_varies_by_location）。
            if ( $hook === 'ys_cache_varies_by_location' && isset( $_SERVER['HTTP_X_FIXTURE_VARIES_BY_LOCATION'] ) ) {
                return true;
            }
            // 站方的 ys_cache_allow_html 回呼出錯（例如參數型別不符的 TypeError）。
            if ( $hook === 'ys_cache_allow_html' && isset( $_SERVER['HTTP_X_FIXTURE_THROW_HTML'] ) ) {
                throw new TypeError( 'fixture: the ys_cache_allow_html callback failed' );
            }
            // 站方的篩選器：X-Fixture-Deny-Html 否決這次回應，X-Fixture-Deny-Marker 否決帶有會員標記的 HTML，
            // X-Fixture-Personal-Cookie 登記會員外掛自己的 cookie 名稱。
            if ( $hook === 'ys_cache_allow_html' && isset( $_SERVER['HTTP_X_FIXTURE_DENY_HTML'] ) ) {
                return false;
            }
            if ( $hook === 'ys_cache_allow_html' && isset( $_SERVER['HTTP_X_FIXTURE_DENY_MARKER'] ) && str_contains( (string) ( $args[0] ?? '' ), '<span class="fixture-private">' ) ) {
                return false;
            }
            if ( $hook === 'ys_cache_personal_response_cookies' && isset( $_SERVER['HTTP_X_FIXTURE_PERSONAL_COOKIE'] ) ) {
                return [ ...(array) $value, 'fixture_member_' ];
            }
            return $value;
        }
        function do_action( string $hook, ...$args ) {
            if ( $hook === 'ys_cache_purged_page' ) {
                fixture_log( 'purged ' . $args[0] );
            } elseif ( $hook === 'ys_cache_purged_all' ) {
                fixture_log( 'purged all' );
            }
        }
        function is_user_logged_in() { return $GLOBALS['path'] === '/logged-in/'; }
        // 結尾斜線（/slash-*）：WordPress 的 redirect_canonical()。只問（第二個參數是 false）時回傳會轉去的網址，不轉時是 null。
        if ( str_starts_with( $path, '/slash-' ) || $path === '/' ) {
            function has_action( string $hook, $callback = false ) {
                return $hook === 'template_redirect' && $callback === 'redirect_canonical' && ! str_starts_with( $GLOBALS['path'], '/slash-unhooked' ) ? 10 : false;
            }
            function wp_redirect( string $location, int $status = 302 ): bool {
                $GLOBALS['wp_current_filter'][] = 'wp_redirect';
                foreach ( array_merge( ...array_values( $GLOBALS['fixture_redirect_filters'] ?? [] ) ) as $callback ) {
                    $location = $callback( $location, $status );
                }
                array_pop( $GLOBALS['wp_current_filter'] );
                header( 'Location: ' . $location, true, $status );
                return true;
            }
            function redirect_canonical( $requested = null, $redirect = true ) {
                fixture_log( 'canonical ' . $requested . ' ' . json_encode( $redirect ) . ( [ $GLOBALS['wp_query']->page, $GLOBALS['wp_the_query'], $GLOBALS['post'] ] === [ $GLOBALS['path'], $GLOBALS['wp_query'], 'its post' ] ? '' : ' with another query' ) );
                $GLOBALS['wp_current_filter'][] = 'redirect_canonical';
                $case = trim( $GLOBALS['path'], '/' );
                if ( $case === 'slash-cancelled' ) {
                    return null; // 外掛的篩選器取消了轉址（YS CART 的商品頁）。
                }
                if ( $case === 'slash-fails' ) {
                    throw new TypeError( 'fixture: a redirect_canonical callback failed' );
                }
                if ( $case === 'slash-redirects' ) {
                    nocache_headers();
                    wp_redirect( home_url( $GLOBALS['path'] ), 301 ); // 外掛在篩選器裡自己轉址就結束。
                    exit;
                }
                if ( $case === 'slash-reads' && $_SERVER['REQUEST_URI'] === '/slash-reads' ) {
                    return null; // 外掛的篩選器不看參數，自己讀網址決定不轉。
                }
                if ( $case === 'slash-forbids' ) {
                    nocache_headers(); // 外掛的篩選器照常回答，但是替那個網址送出了標頭。
                }
                if ( $case === 'slash-prints' ) {
                    echo '<!-- fixture: asked -->'; // 外掛的篩選器照常回答，但是印出了文字。
                }
                if ( $case === 'slash-keeps' ) {
                    ob_start( null, 0, 0 ); // 外掛的篩選器照常回答，但是開了一個關不掉的緩衝。
                }
                if ( $case === 'slash-missing' ) {
                    $GLOBALS['wp_query']->is_404 = true; // $wp_query->set_404(); status_header( 404 );
                    header( 'HTTP/1.1 404 Not Found', true, 404 );
                    return null;
                }
                if ( $case === 'slash-dies' ) {
                    header( 'HTTP/1.1 500 Internal Server Error', true, 500 ); // wp_die()
                    die( 'fixture: died' );
                }
                if ( $case === 'slash-ends' || str_starts_with( $case, 'slash-empties' ) ) {
                    for ( $tries = 0; $case !== 'slash-ends' && ob_get_level() > 0; $tries++ ) {
                        if ( $tries === 1000 ) {
                            fixture_log( 'never ends' ); // 真的外掛會一直試到執行時間用完。
                            break;
                        }
                        ob_end_clean();
                    }
                    header( 'Location: ' . home_url( $GLOBALS['path'] ), true, 301 ); // 外掛自己送出轉址，不經過 wp_redirect()。
                    exit;
                }
                array_pop( $GLOBALS['wp_current_filter'] );
                return home_url( $case === 'slash-elsewhere' ? '/somewhere-else/' : $GLOBALS['path'] );
            }
            function nocache_headers(): void {
                header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
            }
            $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = (object) [ 'is_404' => false, 'page' => $GLOBALS['path'], 'post' => 'its post' ];
            $GLOBALS['post'] = 'its post';
            if ( $path === '/slash-fastcgi/' ) {
                function fastcgi_finish_request(): bool { // 只有 PHP-FPM 有。
                    fixture_log( 'finished' );
                    return true;
                }
            }
        }
        function wp_is_mobile() { return false; }
        function is_404() { return in_array( $GLOBALS['path'], [ '/missing/', '/viewed-missing/' ], true ); }
        function is_search() { return ( isset( $_GET['s'] ) && ! isset( $_SERVER['HTTP_X_FIXTURE_NO_SEARCH'] ) ) || str_starts_with( $GLOBALS['path'], '/search/' ); }
        // 網址不是 WordPress 找到的內容自己的網址（YSCacheAliases::isAlias()；各種情形見 tests/aliases.php）。
        if ( isset( $_SERVER['HTTP_X_FIXTURE_ALIAS'] ) ) {
            $GLOBALS['wp'] = (object) [ 'query_vars' => [ 'p' => '0' ] ];
        }
        function is_feed() { return false; }
        function is_preview() { return false; }
        function is_trackback() { return false; }
        function is_embed() { return false; }
        function is_customize_preview() { return false; }
        function is_singular( $types = '' ) { return $types === 'product' && str_starts_with( $GLOBALS['path'], '/viewed-' ) && ! str_starts_with( $GLOBALS['path'], '/viewed-category' ); }
        function is_front_page() { return false; }
        function post_password_required() { return false; }
        function get_option( string $name, $default = false ) { return $GLOBALS['fixture_options'][ $name ] ?? ( $name === 'home' ? 'https://' . FIXTURE_HOST : $default ); }
        function update_option( string $name, $value, $autoload = null ) { $GLOBALS['fixture_options'][ $name ] = $value; return true; }
        function wp_doing_cron() { return false; }
        function did_action( string $hook ) { return 0; }
        function get_site_option( string $name, $default = false ) { return $default; }
        function wp_parse_url( string $url, int $component = -1 ) { return parse_url( $url, $component ); }
        // TranslatePress Multiple Domains 在語言網域的請求把 home_url() 換成語言網域（fixture_home_host）。
        // 網站位址是 http、由代理提供 https 時，沒有 HTTPS 的命令列看到 http（fixture_home_scheme）。
        function home_url( string $path = '' ) { return ( $GLOBALS['fixture_home_scheme'] ?? 'https' ) . '://' . ( $GLOBALS['fixture_home_host'] ?? FIXTURE_HOST ) . $path; }
        function wp_normalize_path( string $path ) { return str_replace( '\\', '/', $path ); }
        function wp_salt( string $scheme = 'auth' ) { return 'early-writer-fixture-' . $scheme; }
        function get_current_blog_id() { return 1; }
        final class WP_Post {
            public int $ID = 42;
            public function __construct( public string $post_content ) {}
        }
        function get_queried_object() {
            return $GLOBALS['path'] === '/wpforms-page/'
                ? new WP_Post( '<!-- wp:wpforms/form-selector {"formId":"6"} /-->' . "\n" . '[wpforms id="6"]' ) : null;
        }
        function wp_nonce_tick( $action = -1 ) { return 1234; }
        function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
        function wp_json_encode( $value ) { return json_encode( $value ); }
        function wp_unslash( $value ) { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value ); }
        function wp_check_invalid_utf8( $value ) { return $value; }
        function sanitize_text_field( string $text ): string { return trim( $text ); }
        function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
        function sanitize_email( $value ) { return $value; }
        function wp_get_upload_dir() { return [ 'baseurl' => home_url( '/wp-content/uploads' ) ]; }
        function is_ssl() { return true; }
        function determine_locale() { return 'zh_TW'; }
        function __( $text, $domain = '' ) { return $text; }
        function _x( $text, $context, $domain = '' ) { return $text; }

        $wpdb = new class {
            public string $prefix = 'wp_';
            public string $options = 'wp_options';
            public function suppress_errors( bool $quiet = true ): bool { return false; }
            private function file(): string { return (string) getenv( 'YS_EARLY_WRITER_ROOT' ) . '/db.json'; }
            private function rows(): array {
                $rows = is_file( $this->file() ) ? json_decode( (string) file_get_contents( $this->file() ), true ) : null;
                return is_array( $rows ) ? $rows : [];
            }
            public function prepare( string $query, ...$values ): string { return vsprintf( str_replace( '%s', "'%s'", $query ), $values ); }
            public function get_var( ?string $query = null ) {
                if ( $query === null ) {
                    return 'a:0:{}';
                }
                if ( ! preg_match( "/setting_name = '([^']+)'/", $query, $match ) ) {
                    return null;
                }
                $value = $this->rows()[ $match[1] ] ?? null;
                // X-Fixture-Settings：這次請求暫時改用的設定（JSON，例如把首頁加入排除）。標頭可能已加上魔術引號。
                if ( $match[1] === 'settings' && is_string( $value ) && isset( $_SERVER['HTTP_X_FIXTURE_SETTINGS'] ) ) {
                    $value = (string) json_encode( array_merge( (array) json_decode( $value, true ),
                        (array) json_decode( stripslashes( (string) $_SERVER['HTTP_X_FIXTURE_SETTINGS'] ), true ) ) );
                }
                return $value;
            }
            public function get_results( string $query ): array {
                preg_match_all( "/'(generation|page:[0-9a-f]+)'/", $query, $matches );
                $rows = $this->rows();
                $found = [];
                foreach ( $matches[1] as $name ) {
                    if ( isset( $rows[ $name ] ) ) {
                        $found[] = (object) [ 'setting_name' => $name, 'setting_value' => $rows[ $name ] ];
                    }
                }
                return $found;
            }
            public function replace( string $table, array $row ): int {
                $rows = $this->rows();
                $rows[ $row['setting_name'] ] = $row['setting_value'];
                file_put_contents( $this->file(), json_encode( $rows ), LOCK_EX );
                return 1;
            }
            /** 找過期頁面世代的次數（YSCacheSettingsRepo::invalidatePage()）；其他寫入當成沒有改到資料。 */
            public int $searches = 0;
            public function query( string $query ): int {
                // WordPress 的選項（YSCacheOptions::reload()）：讀得到排程清單。
                if ( str_starts_with( $query, 'SELECT option_value FROM wp_options' ) ) {
                    return 1;
                }
                if ( ! preg_match( "/\ADELETE FROM wp_ys_cache_settings WHERE setting_name LIKE 'page:%' AND setting_value < '(\d{10}:)' LIMIT (\d+)\z/", trim( $query ), $match ) ) {
                    return 0;
                }
                ++$this->searches;
                $rows = $this->rows();
                $old = array_filter( $rows, static fn ( $value, $name ): bool => str_starts_with( $name, 'page:' ) && strcmp( (string) $value, $match[1] ) < 0, ARRAY_FILTER_USE_BOTH );
                $old = array_slice( $old, 0, (int) $match[2], true );
                file_put_contents( $this->file(), json_encode( array_diff_key( $rows, $old ) ), LOCK_EX );
                return count( $old );
            }
            /** YS CART 分類：soap 可直達，gone 已刪除（is_active = 0）；比照 MySQL 預設定序不分大小寫。 */
            public function get_col( string $query ): array {
                if ( ! str_contains( $query, 'ys_ec_categories' ) ) {
                    return [];
                }
                return array_values( array_filter( [ 'soap' ], static fn ( string $slug ): bool => stripos( $query, "'" . $slug . "'" ) !== false ) );
            }
        };

        // 預載、失效收集與 CDN 佇列各有自己的測試；這裡只記錄寫入端如何呼叫它們。
        final class FixturePreload {
            public const HOOK = 'ys_cache_preload';
            public const TARGETS = [ 'home', 'pages', 'posts' ];
            public static function register(): void {}
            public static function speed( array $settings ): array {
                return [ (int) ( $settings['preload_pages'] ?? 45 ), (float) ( $settings['preload_delay'] ?? 0.5 ) ];
            }
            public static function enqueueAll(): void {
                file_put_contents( (string) getenv( 'YS_EARLY_WRITER_ROOT' ) . '/events.log', "preload-all\n", FILE_APPEND );
            }
            public static function checkpoint(): void {
                fixture_log( 'preload-checkpoint' );
            }
            public static function skipped( array $settings ): array {
                return [];
            }
            // 測試中只有簽章值 fixture 視為有效的預載請求。
            public static function isPreloadRequest(): bool {
                return ( $_SERVER['HTTP_X_YS_CACHE_PRELOAD'] ?? '' ) === 'fixture';
            }
            // 寫入端在副本寫入成功後把網址記給預載（訪客看過的網址；預載自己的請求由 YSCachePreload::seen() 略過）。
            public static function seen( string $path, string $query = '' ): void {
                file_put_contents( (string) getenv( 'YS_EARLY_WRITER_ROOT' ) . '/seen.log', $path . ( $query === '' ? '' : '?' . $query ) . "\n", FILE_APPEND | LOCK_EX );
            }
        }
        class_alias( FixturePreload::class, 'YangSheep\Cache\YSCachePreload' );
        final class FixtureInvalidation {
            public function __construct( callable $invalidateAll, ?callable $invalidatePages = null ) {}
            public function register(): void {}
        }
        class_alias( FixtureInvalidation::class, 'YangSheep\Cache\YSCacheInvalidation' );
        final class FixtureEnhancePurge {
            public static function register(): void {}
            public static function onContentChange( array $settings ): void { fixture_log( 'content' ); }
            public static function onStockChange( array $settings, array $urls ): void { fixture_log( 'stock ' . implode( ' ', $urls ) ); }
            public static function onTaggedPages( array $settings, array $urls ): void { fixture_log( 'tagged ' . implode( ' ', $urls ) ); }
            public static function room( array $settings ): int { return PHP_INT_MAX; }
        }
        class_alias( FixtureEnhancePurge::class, 'YangSheep\Cache\YSCacheEnhancePurge' );
        spl_autoload_register( static function ( string $class ): void {
            $prefix = 'YangSheep\\Cache\\';
            $file = YS_CACHE_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
            if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) {
                require_once $file;
            }
        } );

        $GLOBALS['fixture_options'] = [];
        // Linguise：替 /fr/… 抓原文頁來翻譯時帶 Linguise-Original-Language，頁面跟著改（文字方向、WooCommerce 的 AJAX 網址）。
        // 訪客從翻譯頁點到原文頁時，它也從 Referer 看得出語言，但頁面內容不變。
        if ( str_starts_with( $path, '/linguise-' ) || isset( $_GET['linguise'] ) ) {
            function maybe_unserialize( $value ) { return is_string( $value ) ? unserialize( $value ) : $value; }
            function wp_load_alloptions(): array {
                return [ 'active_plugins' => serialize( [ 'linguise/linguise.php' ] ), 'linguise_options' => serialize( [ 'default_language' => 'zh-tw', 'enabled_languages' => [ 'zh-tw', 'fr' ] ] ) ];
            }
            eval( 'namespace Linguise\WordPress; final class Helper { public static function getLanguageFromReferer(): ?string {
                return str_starts_with( (string) parse_url( $_SERVER["HTTP_REFERER"] ?? "", PHP_URL_PATH ), "/fr/" ) ? "fr" : null; } }' );
            $GLOBALS['fixture_language'] = $_SERVER['HTTP_LINGUISE_ORIGINAL_LANGUAGE'] ?? 'zh-tw';
        }
        if ( $path === '/__setup/' ) {
            header( 'Content-Type: application/json' );
            echo json_encode( [ 'synced' => YangSheep\Cache\YSCacheEarly::sync( YangSheep\Cache\YSCache::settings() ) ] );
            return;
        }
        if ( $path === '/__inspect/' ) {
            $entry = YangSheep\Cache\YSCacheEarlyStore::read( YangSheep\Cache\YSCacheEarly::directory(), YangSheep\Cache\YSCacheEarly::host(),
                (string) $_GET['path'], (string) ( $_GET['variant'] ?? 'd' ), (string) ( $_GET['query'] ?? '' ) );
            header( 'Content-Type: application/json' );
            echo json_encode( $entry === null ? null : [ 'headers' => $entry['headers'], 'html' => gzdecode( $entry['body'] ), 'language' => $entry['language'] ?? null,
                'ttl' => $entry['expires'] - $entry['created'], 'carts' => $entry['carts'] ?? null ] );
            return;
        }
        if ( $path === '/__early-directory/' ) {
            echo YangSheep\Cache\YSCacheEarly::directory();
            return;
        }
        if ( $path === '/__purge-page/' ) {
            echo YangSheep\Cache\Database\YSCacheSettingsRepo::invalidatePage( (string) $_GET['path'] ) ? 'ok' : 'failed';
            return;
        }
        // 一次請求清除三頁：資料庫裡另有兩筆過期的頁面世代，一筆還沒過期。
        if ( $path === '/__purge-pages/' ) {
            $records = [ 'page:' . md5( 'old-1' ) => 9 * 86400, 'page:' . md5( 'old-2' ) => 9 * 86400, 'page:' . md5( 'fresh' ) => 7 * 86400 ];
            foreach ( $records as $name => $age ) {
                $wpdb->replace( '', [ 'setting_name' => $name, 'setting_value' => sprintf( '%010d:%s', time() - $age, 'fixture' ) ] );
            }
            foreach ( [ '/several-1/', '/several-2/', '/several-3/' ] as $one ) {
                YangSheep\Cache\Database\YSCacheSettingsRepo::invalidatePage( $one, false );
            }
            $left = (array) json_decode( (string) file_get_contents( getenv( 'YS_EARLY_WRITER_ROOT' ) . '/db.json' ), true );
            echo json_encode( [ 'searches' => $wpdb->searches, 'left' => array_values( array_map( static fn ( string $name ): bool => isset( $left[ $name ] ), array_keys( $records ) ) ),
                'cleared' => count( array_filter( [ '/several-1/', '/several-2/', '/several-3/' ],
                    static fn ( string $one ): bool => YangSheep\Cache\Database\YSCacheSettingsRepo::pageGenerations( $one )[1] !== '0' ) ) ] );
            return;
        }
        if ( $path === '/__post-meta/' ) {
            // 任何外掛寫入文章欄位（?key=）。?older=1：更新外掛後的兩秒內，OPcache 可能還留著舊版的 YSCachePostAdmin，它沒有 marked()。
            function get_post( $id ) { fixture_log( 'marked ' . $id ); return null; }
            if ( isset( $_GET['older'] ) ) {
                class_alias( ( new class { public const META_KEY = '_ys_cache_never_cache'; } )::class, 'YangSheep\Cache\Admin\YSCachePostAdmin' );
            }
            YangSheep\Cache\YSCache::instance();
            foreach ( [ 'added_post_meta', 'updated_post_meta' ] as $hook ) {
                foreach ( $GLOBALS['fixture_actions'][ $hook ] as [ $callback, , $accepted ] ) {
                    call_user_func_array( $callback, array_slice( [ 7, 42, (string) $_GET['key'], '1' ], 0, $accepted ) );
                }
            }
            echo 'saved, class ' . ( class_exists( 'YangSheep\Cache\Admin\YSCachePostAdmin', false ) ? 'loaded' : 'not loaded' );
            return;
        }
        if ( $path === '/__stock/' ) {
            // 回傳 true：已逐頁清除，YSCacheInvalidation 接著計算上一篇／下一篇。
            echo YangSheep\Cache\YSCache::instance()->invalidateStockOnChange( [ home_url( '/stock-item/' ) ] ) === true ? 'ok' : 'not scoped';
            return;
        }
        if ( $path === '/__stock-foreign/' ) {
            // 沒有本站網址可清（全是別的網域）：仍是逐頁清除（回傳 true），不是關閉自動清除或改清全站。
            echo YangSheep\Cache\YSCache::instance()->invalidateStockOnChange( [ 'https://elsewhere.invalid/x/' ] ) === true ? 'ok' : 'not scoped';
            return;
        }
        if ( $path === '/__purge-stock/' ) {
            header( 'Content-Type: application/json' );
            echo json_encode( YangSheep\Cache\YSCache::purgeStockPages( [ home_url( '/stock-item/' ) ], [] ) );
            return;
        }
        if ( $path === '/__purge-stock-cli/' ) {
            // 系統排程以命令列執行 wp-cron.php：網站位址是 http、由代理提供 https，命令列看不出 HTTPS；佇列裡是網頁記下的 https 網址。
            define( 'WP_CLI', true );
            unset( $_SERVER['HTTPS'] );
            $GLOBALS['fixture_options']['home'] = 'http://' . FIXTURE_HOST;
            $GLOBALS['fixture_home_scheme'] = 'http';
            header( 'Content-Type: application/json' );
            echo json_encode( YangSheep\Cache\YSCache::purgeStockPages( [ 'https://' . FIXTURE_HOST . '/stock-item/' ], [] ) );
            return;
        }
        if ( $path === '/__purge-stock-http/' ) {
            // 主機排程以純 http 直接呼叫原站的 wp-cron.php（網頁請求，不是命令列）：網站位址是 http、沒有 HTTPS，佇列裡是網頁記下的
            // https 網址。?foreign=1 時 drop-in 換成別人的，提前快取沒有在運作，工作要照常清除。
            unset( $_SERVER['HTTPS'] );
            $GLOBALS['fixture_options']['home'] = 'http://' . FIXTURE_HOST;
            $GLOBALS['fixture_home_scheme'] = 'http';
            $dropin = WP_CONTENT_DIR . '/advanced-cache.php';
            $saved = ! empty( $_GET['foreign'] ) ? (string) file_get_contents( $dropin ) : null;
            if ( $saved !== null ) {
                file_put_contents( $dropin, "<?php\n// another cache plugin\n" );
            }
            try {
                $result = YangSheep\Cache\YSCache::purgeStockPages( [ 'https://' . FIXTURE_HOST . '/stock-item/' ], [] );
            } finally {
                if ( $saved !== null ) {
                    file_put_contents( $dropin, $saved );
                }
            }
            header( 'Content-Type: application/json' );
            echo json_encode( [ 'cli' => defined( 'WP_CLI' ), 'result' => $result ] );
            return;
        }
        if ( str_starts_with( $path, '/__tags-' ) ) {
            // 快取標籤：/__tags-changed/ 記下內容變更，/__tags-run/ 執行排程的工作（主機排程以純 http 呼叫 wp-cron.php，網站位址是 http）。
            function wp_cache_get( string $key, string $group = '', bool $force = false ) { return false; }
            function wp_cache_set( string $key, $value, string $group = '' ): bool { return true; }
            function wp_next_scheduled( string $hook ) { return false; }
            function wp_schedule_single_event( int $time, string $hook ) { fixture_log( 'schedule ' . $hook . ' ' . ( $time - time() ) ); }
            if ( $path === '/__tags-changed/' ) {
                YangSheep\Cache\YSCacheTagIndex::changed( explode( ' ', (string) $_GET['tags'] ) );
            } else {
                unset( $_SERVER['HTTPS'] );
                $GLOBALS['fixture_options']['home'] = 'http://' . FIXTURE_HOST;
                $GLOBALS['fixture_home_scheme'] = 'http';
                YangSheep\Cache\YSCacheTagIndex::run();
            }
            echo 'ok';
            return;
        }
        if ( $path === '/__save/' ) {
            $saved = YangSheep\Cache\YSCache::save( [ 'early' => '1', 'serve_cart_visitors' => '', 'preload' => 0,
                'ignore_params' => "campaign_ref\n<b>partner</b>", 'early_paths' => '/', 'early_pixel_shell' => true, 'guest_template' => true ] );
            header( 'Content-Type: application/json' );
            echo json_encode( [ 'saved' => $saved ] + array_intersect_key( YangSheep\Cache\YSCache::settings( true ), array_flip( [
                'early', 'serve_cart_visitors', 'preload', 'ignore_params', 'early_paths', 'early_pixel_shell', 'guest_template' ] ) ) );
            return;
        }
        if ( $path === '/__save-preload/' ) {
            // 只改預載設定：不清除 HTML 快取，只重新排入整批預載。
            $generation = YangSheep\Cache\Database\YSCacheSettingsRepo::generation();
            $saved = YangSheep\Cache\YSCache::save( [ 'preload_pages' => '10', 'preload_delay' => '2' ] );
            $settings = YangSheep\Cache\YSCache::settings( true );
            header( 'Content-Type: application/json' );
            echo json_encode( [ 'saved' => $saved, 'kept' => $generation === YangSheep\Cache\Database\YSCacheSettingsRepo::generation(),
                'speed' => [ (int) $settings['preload_pages'], (string) $settings['preload_delay'] ] ] );
            return;
        }
        if ( $path === '/__save-always-purge/' ) {
            // 只改「永遠清除這些頁面」：不清除 HTML 快取，也不重新預載。
            $generation = YangSheep\Cache\Database\YSCacheSettingsRepo::generation();
            $saved = YangSheep\Cache\YSCache::save( [ 'always_purge' => "/promo/\n/特價商品/" ] );
            header( 'Content-Type: application/json' );
            echo json_encode( [ 'saved' => $saved, 'kept' => $generation === YangSheep\Cache\Database\YSCacheSettingsRepo::generation(),
                'list' => YangSheep\Cache\YSCache::settings( true )['always_purge'] ], JSON_UNESCAPED_UNICODE );
            return;
        }
        if ( $path === '/__save-preload-unsyncable/' ) {
            // 只改預載設定時，這個程序同步不了 drop-in（例如另一個快取外掛啟用中）：drop-in 的內容不含預載設定，不卸下它。
            $GLOBALS['fixture_options']['active_plugins'] = [ 'wp-rocket/wp-rocket.php' ];
            $generation = YangSheep\Cache\Database\YSCacheSettingsRepo::generation();
            $saved = YangSheep\Cache\YSCache::save( [ 'preload_pages' => '20', 'preload_delay' => '1' ] );
            header( 'Content-Type: application/json' );
            echo json_encode( [ 'saved' => $saved, 'dropin' => is_file( WP_CONTENT_DIR . '/advanced-cache.php' ),
                'kept' => $generation === YangSheep\Cache\Database\YSCacheSettingsRepo::generation() ] );
            return;
        }
        if ( $path === '/__blocking/' ) {
            // 其他頁面快取外掛（YSCache::blockingCache()）：外掛清單與選項由查詢字串指定。siteground=1／0 時模擬 SG Speed Optimizer
            // 自己的主機判斷（SiteGround_Helper\Helper_Service::is_siteground()）；沒有時以檔案檢查（這台測試機不是 SiteGround）。
            $GLOBALS['fixture_options'] = [ 'active_plugins' => explode( ',', (string) $_GET['plugins'] ) ]
                + (array) json_decode( (string) ( $_GET['options'] ?? '{}' ), true );
            if ( isset( $_GET['siteground'] ) ) {
                eval( 'namespace SiteGround_Helper; final class Helper_Service { public static function is_siteground() { return ' . (int) $_GET['siteground'] . '; } }' );
            }
            $blocking = YangSheep\Cache\YSCache::blockingCache();
            echo $blocking, $blocking !== '' && isset( $_GET['notice'] ) ? "\n" . YangSheep\Cache\YSCache::blockingNotice( $blocking ) : '';
            return;
        }
        if ( $path === '/__admin-save/' ) {
            // 設定頁的儲存（YSCacheAdmin::save()）在另一個快取外掛啟用時：只擋下這次要開啟的快取，已經開著時照常儲存其他設定。
            function current_user_can( ...$args ) { return true; }
            function check_ajax_referer( ...$args ) { return true; }
            function maybe_unserialize( $value ) { return is_string( $value ) ? unserialize( $value ) : $value; }
            function wp_load_alloptions(): array { return [ 'active_plugins' => serialize( $GLOBALS['fixture_options']['active_plugins'] ) ]; }
            function wp_send_json_error( $data, $status = null ) { http_response_code( (int) $status ); echo json_encode( [ 'success' => false, 'data' => $data ] ); exit; }
            function wp_send_json_success( $data ) { echo json_encode( [ 'success' => true, 'data' => $data ] ); exit; }
            $GLOBALS['fixture_options']['active_plugins'] = [ 'wp-rocket/wp-rocket.php' ];
            $current = YangSheep\Cache\YSCache::settings();
            YangSheep\Cache\Database\YSCacheSettingsRepo::save( array_replace( $current, [ 'enabled' => ( $_GET['before'] ?? '' ) === '1' ], isset( $_GET['waiting'] ) ? [ 'resume' => true ] : [] ) );
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $posted = array_replace( $current, [ 'enabled' => ! isset( $_GET['off'] ), 'exclude_paths' => (string) ( $_GET['exclude'] ?? '' ) ] );
            if ( isset( $_GET['nginx'] ) ) {
                // before：Nginx 已經管理 HTML；now：這次存檔才要開啟。
                $nginx = static fn ( bool $on ): array => array_replace( (array) $current['providers'], [ 'nginx' => [ 'enabled' => $on, 'rules_verified' => true ] ] );
                $posted['providers'] = $nginx( true );
                YangSheep\Cache\Database\YSCacheSettingsRepo::save( array_replace( $current, [ 'enabled' => false, 'resume' => true, 'exclude_paths' => '', 'providers' => $nginx( $_GET['nginx'] === 'before' ) ] ) );
            }
            $_POST['settings'] = json_encode( $posted );
            YangSheep\Cache\Admin\YSCacheAdmin::save();
            return;
        }
        if ( $path === '/__save-blocked/' ) {
            // 另一個快取外掛啟用時讀取器無法依新設定接上：卸下舊 drop-in，設定照常儲存。
            $GLOBALS['fixture_options']['active_plugins'] = [ 'wp-rocket/wp-rocket.php' ];
            $saved = YangSheep\Cache\YSCache::save( [ 'ttl_seconds' => 30000 ] );
            header( 'Content-Type: application/json' );
            echo json_encode( [ 'saved' => $saved, 'dropin' => is_file( WP_CONTENT_DIR . '/advanced-cache.php' ),
                'ttl' => YangSheep\Cache\YSCache::settings( true )['ttl_seconds'] ] );
            return;
        }
        if ( $path === '/__delegated-change/' ) {
            // YS CLOUD 管理 HTML 時只能整站清除：內容變更改清全站，純庫存變更照舊排入佇列。
            $settings = YangSheep\Cache\YSCache::settings();
            $settings['providers']['enhance'] = [ 'enabled' => true, 'delegate_html' => true ];
            YangSheep\Cache\Database\YSCacheSettingsRepo::save( $settings );
            // 內容變更改清全站時回傳 false（不再計算上一篇／下一篇），純庫存變更逐頁清除時回傳 true。
            $content = YangSheep\Cache\YSCache::instance()->invalidateStockOnChange( [ home_url( '/stock-item/' ) ], true );
            $stock = YangSheep\Cache\YSCache::instance()->invalidateStockOnChange( [ home_url( '/stock-item/' ) ], false );
            $reason = YangSheep\Cache\YSCacheClears::recent()[0]['reason'] ?? null;
            echo $content === false && $stock === true && $reason === 'content' ? 'ok' : 'unexpected result: ' . var_export( $reason, true );
            return;
        }
        if ( $path === '/__translation-service-change/' ) {
            // Weglot、ConveyThis 的翻譯頁網址換算不出來：內容變更改清全站，純庫存變更照舊只清相關頁面。
            if ( $_GET['plugin'] === 'weglot' ) {
                define( 'WEGLOT_VERSION', '6.5.1' );
            } elseif ( $_GET['plugin'] === 'conveythis' ) {
                eval( 'final class ConveyThis {}' );
            }
            // 回傳值：改清全站時是 false（不再計算上一篇／下一篇），逐頁清除時是 true。
            echo json_encode( [
                YangSheep\Cache\YSCache::instance()->invalidateStockOnChange( [ home_url( '/stock-item/' ) ], true ),
                YangSheep\Cache\YSCache::instance()->invalidateStockOnChange( [ home_url( '/stock-item/' ) ], false ),
            ] );
            return;
        }
        if ( $path === '/__speculation-config/' ) {
            // 外掛讓每位未登入訪客有自己的 nonce 身分：整站不寫入。依訪客所在地計價由 X-Fixture-Varies-By-Location 經篩選器宣告。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_GUEST_NONCE'] ) ) {
                $GLOBALS['wp_filter']['nonce_user_logged_out'] = (object) [ 'callbacks' => [ 10 => [ 'fixture_guest_nonce' => [ 'function' => 'fixture_guest_nonce', 'accepted_args' => 2 ] ] ] ];
            }
            if ( isset( $_SERVER['HTTP_X_FORWARDED_HOST'] ) ) {
                // 代理以網站主機的 Host 轉送、語言網域放在 X-Forwarded-Host：TranslatePress 依轉送的主機把 home_url() 換成語言網域，home 選項不變。
                $GLOBALS['fixture_options']['home'] = 'https://' . FIXTURE_HOST;
                $GLOBALS['fixture_home_host'] = (string) $_SERVER['HTTP_X_FORWARDED_HOST'];
            }
            // WooCommerce 的「預設顧客位置」（X-Fixture-Customer-Address，值後面加 +tax 表示計稅）。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_CUSTOMER_ADDRESS'] ) ) {
                function WC() { return (object) [ 'cart' => null, 'session' => null ]; }
                [ $customerAddress, $tax ] = array_pad( explode( '+', (string) $_SERVER['HTTP_X_FIXTURE_CUSTOMER_ADDRESS'], 2 ), 2, '' );
                $GLOBALS['fixture_options']['woocommerce_default_customer_address'] = $customerAddress;
                $GLOBALS['fixture_options']['woocommerce_calc_taxes'] = $tax === 'tax' ? 'yes' : 'no';
            }
            // WooCommerce 停用後留下的「預設顧客位置」選項（沒有 WC()）。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_STALE_ADDRESS'] ) ) {
                $GLOBALS['fixture_options']['woocommerce_default_customer_address'] = (string) $_SERVER['HTTP_X_FIXTURE_STALE_ADDRESS'];
            }
            header( 'Content-Type: application/json' );
            $cache = YangSheep\Cache\YSCache::instance();
            echo json_encode( [
                'guest' => $cache->speculationConfiguration( [ 'mode' => 'auto', 'eagerness' => 'auto' ] ),
                'disabled' => $cache->speculationConfiguration( null ),
                // 其他外掛明確選定的模式與積極程度優先，只補上仍是預設（auto、沒有設定或無效）的值。
                'prerender' => $cache->speculationConfiguration( [ 'mode' => 'prerender', 'eagerness' => 'auto' ] ),
                'conservative' => $cache->speculationConfiguration( [ 'mode' => 'auto', 'eagerness' => 'conservative' ] ),
                'explicit' => $cache->speculationConfiguration( [ 'mode' => 'prefetch', 'eagerness' => 'eager' ] ),
                'missing' => $cache->speculationConfiguration( [ 'mode' => 'bogus' ] ),
            ] );
            return;
        }

        // WordPress 在 shutdown 動作（wp_ob_end_flush_all，優先序 1）清空輸出緩衝，早於 PHP 結束時釋放全域物件。
        register_shutdown_function( static function (): void {
            $GLOBALS['wp_current_filter'] = [ 'shutdown' ];
            foreach ( $GLOBALS['fixture_actions']['shutdown'] ?? [] as [ $callback, $priority ] ) {
                if ( $priority < 1 ) {
                    $callback();
                }
            }
            for ( $levels = ob_get_level(); $levels > 0; $levels-- ) {
                @ob_end_flush(); // PHP 的壓縮層關不掉時只有一行 Notice。
            }
            // 結尾斜線：全部的工作做完才問，包括 shutdown 動作裡才登記的（例如預載的佇列）；問完之後，還沒執行的工作看到的一切和問之前相同。
            if ( isset( $GLOBALS['wp_query'] ) ) {
                $GLOBALS['wp_current_filter'] = [];
                $state = static fn (): string => json_encode( [ $GLOBALS['wp_current_filter'], $GLOBALS['wp_query']->page, $GLOBALS['wp_the_query']->page, $GLOBALS['post'],
                    count( $GLOBALS['fixture_redirect_filters'][ PHP_INT_MIN ] ?? [] ), $_SERVER['REQUEST_URI'], ob_get_level(), set_error_handler( null ) ] );
                $before = $state();
                register_shutdown_function( static function () use ( $state, $before ): void {
                    fixture_log( 'done ' . $GLOBALS['path'] );
                    register_shutdown_function( static function () use ( $state, $before ): void {
                        file_put_contents( (string) getenv( 'YS_EARLY_WRITER_ROOT' ) . '/slash.log', $GLOBALS['path'] . ' ' . ( $state() === $before ? 'as before' : $before . ' => ' . $state() ) . "\n", FILE_APPEND );
                    } );
                } );
            }
            // 清空緩衝之後的 shutdown 工作，例如 WooCommerce 在優先序 20 儲存工作階段。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_THROW_HTML'] ) ) {
                file_put_contents( (string) getenv( 'YS_EARLY_WRITER_ROOT' ) . '/shutdown.log', "done\n", FILE_APPEND );
            }
        } );
        if ( str_starts_with( $path, '/woo-' ) || str_starts_with( $path, '/coming-soon' ) ) {
            final class FixtureWooCart {
                public function __construct( private bool $empty ) {}
                public function is_empty(): bool { return $this->empty; }
            }
            final class FixtureWooSession {
                public bool $minted = false;
                public function has_session(): bool { return $this->minted; }
            }
            function WC() {
                static $woocommerce;
                return $woocommerce ??= (object) [ 'cart' => new FixtureWooCart( $GLOBALS['path'] !== '/woo-cart/' ), 'session' => new FixtureWooSession() ];
            }
            function wc_notice_count() { return $GLOBALS['path'] === '/woo-notice/' ? 1 : 0; }
            function is_cart() { return $GLOBALS['path'] === '/woo-cart-page/'; }
            function is_checkout() { return false; }
            function is_account_page() { return false; }
            function is_wc_endpoint_url() { return false; }
            function is_woocommerce() { return $GLOBALS['path'] === '/coming-soon-store/'; }
            function is_shop() { return false; }
            function is_product() { return $GLOBALS['path'] === '/coming-soon-store/'; }
            function is_product_taxonomy() { return false; }
            if ( str_starts_with( $path, '/coming-soon' ) ) {
                $GLOBALS['fixture_options']['woocommerce_coming_soon'] = 'yes';
                $GLOBALS['fixture_options']['woocommerce_store_pages_only'] = $path === '/coming-soon/' ? 'no' : 'yes';
            }
            // 依地理定位計稅的商店：X-Fixture-Customer-Address 是「預設顧客位置」（geolocation 或 geolocation_ajax）。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_CUSTOMER_ADDRESS'] ) ) {
                $GLOBALS['fixture_options']['woocommerce_calc_taxes'] = 'yes';
                $GLOBALS['fixture_options']['woocommerce_default_customer_address'] = (string) $_SERVER['HTTP_X_FIXTURE_CUSTOMER_ADDRESS'];
            }
            // 多幣別外掛：同一個網址依訪客顯示不同的價格。YITH 的沒有固定的類別，只看它的版本常數。
            $currency = (string) ( $_SERVER['HTTP_X_FIXTURE_CURRENCY'] ?? '' );
            if ( $currency === 'YITH_WCMCS_VERSION' ) {
                define( $currency, '1.60.0' );
            } elseif ( $currency !== '' ) {
                class_alias( FixtureWooCart::class, $currency );
            }
        }
        if ( ( $_GET['wc-ajax'] ?? '' ) === 'get_refreshed_fragments' ) {
            // WooCommerce 的迷你購物車片段：X-Fixture-Cart-Items 模擬購物車有商品（例如 cookie 被擋掉）。
            final class FixtureFragmentsCart {
                public function is_empty(): bool { return ! isset( $_SERVER['HTTP_X_FIXTURE_CART_ITEMS'] ); }
            }
            function WC() {
                static $woocommerce;
                return $woocommerce ??= (object) [ 'cart' => new FixtureFragmentsCart() ];
            }
            // 與頁面相同的請求層排除：依地理定位計稅、整站「即將推出」、站方以 ys_cache_allow_request 否決。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_GEOLOCATION'] ) ) {
                $GLOBALS['fixture_options']['woocommerce_calc_taxes'] = 'yes';
                $GLOBALS['fixture_options']['woocommerce_default_customer_address'] = 'geolocation';
            }
            if ( isset( $_SERVER['HTTP_X_FIXTURE_COMING_SOON'] ) ) {
                $GLOBALS['fixture_options']['woocommerce_coming_soon'] = 'yes';
                $GLOBALS['fixture_options']['woocommerce_store_pages_only'] = 'no';
            }
            $GLOBALS['fixture_allow_request'] = isset( $_SERVER['HTTP_X_FIXTURE_DENY_REQUEST'] ) ? false : null;
            // 外掛讓每位未登入訪客有自己的 nonce 身分（nonce_user_logged_out 上有 WooCommerce 以外的回呼），或縮短 nonce 有效期。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_GUEST_NONCE'] ) ) {
                $GLOBALS['wp_filter']['nonce_user_logged_out'] = (object) [ 'callbacks' => [ 10 => [ 'fixture_guest_nonce' => [ 'function' => 'fixture_guest_nonce', 'accepted_args' => 2 ] ] ] ];
            }
            if ( isset( $_SERVER['HTTP_X_FIXTURE_NONCE_LIFE'] ) ) {
                $GLOBALS['fixture_nonce_life'] = (int) $_SERVER['HTTP_X_FIXTURE_NONCE_LIFE'];
            }
            // 另一個快取外掛仍在作用（例如匯入後沒有停用）。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_OTHER_CACHE'] ) ) {
                $GLOBALS['fixture_options']['active_plugins'] = [ 'wp-rocket/wp-rocket.php' ];
            }
        }
        if ( str_starts_with( $path, '/pixel-' ) ) {
            // 免費版只定義 PYS_FREE_VERSION。
            define( str_starts_with( $path, '/pixel-free-' ) ? 'PYS_FREE_VERSION' : 'PYS_VERSION', '12.6.8' );
            $GLOBALS['fixture_pys'] = new class( str_starts_with( $path, '/pixel-bot' ) || $path === '/pixel-free-bot/' ) {
                public function __construct( private bool $bot ) {}
                public function is_user_agent_bot(): bool { return $this->bot; }
                public function isCachePreload(): bool { return false; }
                // 站方不追蹤自己的 IP。
                public function getOption( string $name ) { return [ 'block_ip_enabled' => true, 'blocked_ips' => [ '198.51.100.77' ] ][ $name ] ?? null; }
                public function get_user_ip(): string { return trim( explode( ',', (string) ( $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '' ) )[0] ); }
                public function controllSessionStart(): void {}
                // 12.6.8 讀 pys_skip_session，寫入端不拿掉它開 session 的動作。
                private function shouldSkipSession(): bool { return false; }
            };
        }
        if ( str_ends_with( $path, '/hero/' ) ) {
            // 輪播首張圖：媒體庫裡的附件，與只處理頁面上那一張圖的 HTML 標籤處理器。
            function attachment_url_to_postid( string $url ): int { return 9; }
            function wp_get_attachment_url( int $id ): string { return 'https://' . FIXTURE_HOST . '/wp-content/uploads/2026/12/hero.jpg'; }
            function get_post_status( int $id ): string { return 'publish'; }
            function get_post_field( string $field, int $id ): string { return ''; }
            function wp_get_post_parent_id( int $id ): int { return 0; }
            function wp_get_attachment_image_srcset( int $id, string $size ): string { return wp_get_attachment_url( $id ) . ' 1600w'; }
            final class WP_HTML_Tag_Processor {
                private bool $read = false;
                public function __construct( private string $html ) {}
                public function next_tag( string $name ): bool { return ! $this->read && ( $this->read = true ); }
                public function get_attribute( string $name ): ?string { return preg_match( '~<img[^>]*\s' . $name . '="([^"]*)"~', $this->html, $value ) ? $value[1] : null; }
                public function set_attribute( string $name, string $value ): bool {
                    $this->html = str_replace( '<img', '<img ' . $name . '="' . $value . '"', $this->html );
                    return true;
                }
                public function get_updated_html(): string { return $this->html; }
            }
        }
        if ( in_array( $path, [ '/consent-banner/', '/outer-consent/' ], true ) ) {
            require __DIR__ . '/fixtures/crawler-plugins.php';
            // 一頁只開一個外掛，另一個外掛的規則才不會代為擋下。
            Cookie_Notice()->options['general']['bot_detection'] = $path === '/consent-banner/';
            iubenda()->options['cs']['parse'] = $path === '/outer-consent/';
        }
        if ( str_starts_with( $path, '/pll-' ) ) {
            require __DIR__ . '/fixtures/polylang.php';
        }
        if ( $path === '/crawled/' ) {
            // TranslatePress 已停用，設定還留在資料庫。
            $GLOBALS['fixture_options']['trp_settings'] = [ 'default-language' => 'zh_TW', 'publish-languages' => [ 'zh_TW', 'en_US' ] ];
            $GLOBALS['fixture_options']['trp_machine_translation_settings'] = [ 'machine-translation' => 'yes', 'block-crawlers' => 'yes' ];
        }
        if ( str_starts_with( $path, '/en/' ) ) {
            if ( str_starts_with( $path, '/en/slug-' ) ) {
                require __DIR__ . '/fixtures/translatepress-slugs.php';
            } else {
                final class TRP_Translate_Press {}
            }
            $GLOBALS['fixture_options']['trp_settings'] = [ 'default-language' => 'zh_TW', 'publish-languages' => [ 'zh_TW', 'en_US' ] ];
            $TRP_LANGUAGE = 'en_US';
            // 自動翻譯：新的文字在渲染時才翻譯，預設不替爬蟲翻譯（TRP_Machine_Translator::is_crawler()）。
            if ( str_starts_with( $path, '/en/auto-' ) ) {
                $GLOBALS['fixture_options']['trp_machine_translation_settings'] = [ 'machine-translation' => 'yes', 'block-crawlers' => $path === '/en/auto-any/' ? 'no' : 'yes' ];
            }
            // 與 TRP_Translation_Render::translate_page() 相同：TranslatePress 在 init 以它開始輸出緩衝。翻譯整頁時，解碼後是 HTML 的文字與
            // SEO Pack 的 JSON-LD 值再逐一交給同一個方法翻譯，每一次都以 trp_translated_html 結束。
            final class FixtureTranslationRender {
                public function translate_page( string $output ): string {
                    $output = (string) preg_replace_callback( '~(?<=<code>)&lt;[^<]*~', fn ( array $text ): string =>
                        htmlspecialchars( $this->translate_page( htmlspecialchars_decode( $text[0] ) ) ), $output );
                    $output = (string) preg_replace_callback( '~(?<="name":")[^"]+~', fn ( array $value ): string => $this->translate_page( $value[0] ), $output );
                    $blocked = ( $GLOBALS['fixture_options']['trp_machine_translation_settings']['block-crawlers'] ?? '' ) === 'yes' && stripos( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 'bot' ) !== false;
                    // do_action( 'trp_translateable_information', … )：SEO Pack 在優先序 10 存下翻譯後的 slug。
                    [ $information, $translated ] = class_exists( 'FixtureSlugs', false ) ? FixtureSlugs::translate() : [ [ 'nodes' => [ [ 'type' => 'text' ] ] ], [ 'Translated content' ] ];
                    $fire = static function ( bool $saved ) use ( $information, $translated ): void {
                        foreach ( $GLOBALS['fixture_actions']['trp_translateable_information'] ?? [] as [ $callback, $priority, $accepted ] ) {
                            if ( ( $priority > 10 ) === $saved ) {
                                $callback( ...array_slice( [ $information, $translated, 'en_US' ], 0, $accepted ) );
                            }
                        }
                    };
                    $fire( false );
                    if ( class_exists( 'FixtureSlugs', false ) ) {
                        FixtureSlugs::save( $information, $translated );
                    }
                    $fire( true );
                    return YangSheep\Cache\YSCache::instance()->rewriteTranslatedHtml( $blocked ? $output : str_replace( '原始內容', 'Translated content', $output ), 'en_US', 'zh_TW', false );
                }
            }
            ob_start( [ new FixtureTranslationRender(), 'translate_page' ] );
        }
        // 其他外掛的整頁輸出緩衝（翻譯、同意聲明封鎖腳本、修正 http 網址、合併資源……）：在 init 就開啟，比寫入端的緩衝（template_include）
        // 更外層，頁面最後才由它們改寫。
        if ( str_starts_with( $path, '/outer-' ) ) {
            if ( $path === '/outer-cleaned/' ) {
                // 外掛在 init 丟掉多餘的輸出，緩衝留著。
                echo "\n";
                ob_clean();
            }
            if ( str_starts_with( $path, '/outer-closed' ) ) {
                // 外掛在 init 關掉所有輸出緩衝。
                while ( ob_get_level() > 0 ) {
                    ob_end_clean();
                }
            }
            if ( str_starts_with( $path, '/outer-gzip' ) && $path !== '/outer-gzip-length/' ) {
                // 佈景或外掛自己壓縮頁面：以 ob_gzhandler，或在 init 就自己送出標頭。
                if ( $path === '/outer-gzip/' ) {
                    ob_start( 'ob_gzhandler' );
                } else {
                    header( 'Content-Encoding: gzip' );
                    header( 'Vary: Accept-Encoding' );
                    ob_start( static fn ( string $html ): string => (string) gzencode( $html ) );
                }
            }
            // Weglot：WordPress 當成 JSON 的請求（wp_is_json_request()）在外掛載入時就決定不翻譯這一頁。
            $untouched = in_array( $path, [ '/outer-closed/', '/outer-closed-ini/' ], true ) || ( $path === '/outer-negotiated/' && str_contains( (string) ( $_SERVER['HTTP_ACCEPT'] ?? '' ), 'application/json' ) );
            if ( ! $untouched ) {
                ob_start( static function ( string $html ) use ( $path ): string {
                    if ( $path === '/outer-consent/' && ( isset( $_SERVER['HTTP_X_REQUESTED_WITH'] ) || iubendaParser::bot_detected() ) ) {
                        // iubenda 不替這種請求封鎖追蹤腳本。
                        return $html;
                    }
                    if ( $path === '/outer-gzip-length/' ) {
                        // 外掛在自己的緩衝裡壓縮頁面，連同內容長度一起送出。
                        $html = (string) gzencode( str_replace( '<p>原始內容', '<p>其他外掛最後才改寫：原始內容', $html ) );
                        header( 'Content-Encoding: gzip' );
                        header( 'Vary: Accept-Encoding' );
                        header( 'Content-Length: ' . strlen( $html ) );
                        return $html;
                    }
                    if ( $path === '/outer-timing/' ) {
                        // 效能外掛最後才知道渲染時間。
                        header( 'Server-Timing: wp-total;dur=123.4' );
                    }
                    if ( $path === '/outer-gzip-cookie/' ) {
                        // 內容依 cookie 而不同。
                        header( 'Vary: Cookie', false );
                    } elseif ( $path === '/outer-nocache/' ) {
                        // 翻譯服務連不上時（Weglot）：宣告這一頁不能快取。
                        header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
                    } elseif ( $path === '/outer-donotcache/' ) {
                        define( 'DONOTCACHEPAGE', true );
                    } elseif ( $path === '/outer-visitor/' ) {
                        $html = str_replace( '</body>', '<input type="hidden" name="ip" value="' . $_SERVER['HTTP_CF_CONNECTING_IP'] . '"></body>', $html );
                    } elseif ( $path === '/outer-webp/' && str_contains( (string) ( $_SERVER['HTTP_ACCEPT'] ?? '' ), 'image/webp' ) ) {
                        // WebP Express：只在瀏覽器支援時把圖片網址換成 WebP。
                        $html = str_replace( 'photo.jpg', 'photo.webp', $html );
                    }
                    return str_replace( '<p>原始內容', '<p>其他外掛最後才改寫：原始內容', $html );
                } );
            }
        }

        if ( $path === '/wpforms-page/' ) {
            define( 'WPFORMS_VERSION', '1.10.1.1' );
        }
        if ( str_starts_with( $path, '/ys-cart-session' ) ) {
            // YS CART：唯讀查詢購物車數量，不會建立新的訪客身分。
            final class FixtureYsCartHandler {
                public static function get_instance(): self { return new self(); }
                public function peek_cart_count(): int { return $GLOBALS['path'] === '/ys-cart-session-items/' ? 2 : 0; }
                /** 與 YS CART 相同：標頭還沒送出才送 cookie，都寫進 $_COOKIE 給這次請求使用。 */
                public static function mint(): void {
                    if ( ! headers_sent() ) {
                        header( 'Set-Cookie: ys_ec_session=0f0e0d0c0b0a09080706050403020100; path=/; HttpOnly', false );
                    }
                    $_COOKIE['ys_ec_session'] = '0f0e0d0c0b0a09080706050403020100';
                }
            }
            class_alias( FixtureYsCartHandler::class, 'YangSheep\Ecommerce\Handlers\YSCartHandler' );
        }

        if ( str_starts_with( $path, '/shop/' ) || $path === '/landing-grid/' ) {
            // YS CART：商店頁（ID 5）的 ?product=、?ys_ec_cat=、?ys_ec_page=；/shop/<slug>/ 是友善網址的商品頁（同樣是商店頁）。
            define( 'YS_ECOMMERCE_VERSION', 'fixture' );
            $GLOBALS['fixture_pretty'] = isset( $_SERVER['HTTP_X_FIXTURE_PRETTY'] );
            function get_query_var( $name, $default = '' ) {
                return $name === 'ys_ec_product_slug' && preg_match( '~\A/shop/([a-z0-9-]+)/\z~', $GLOBALS['path'], $slug ) ? $slug[1] : $default;
            }
            function get_queried_object_id() { return str_starts_with( $GLOBALS['path'], '/shop/' ) ? 5 : 9; }
            function sanitize_title( $title ) {
                $title = strtolower( trim( (string) $title ) );
                $title = (string) preg_replace_callback( '~[\x80-\xff]~', static fn ( array $byte ): string => sprintf( '%%%02x', ord( $byte[0] ) ), $title );
                return trim( (string) preg_replace( '~[^a-z0-9%_-]+~', '-', $title ), '-' );
            }
            final class FixtureYsPageResolver {
                public static function page_id( string $slug ): int { return $slug === 'shop' && ! isset( $_SERVER['HTTP_X_FIXTURE_NO_SHOP_PAGE'] ) ? 5 : 0; }
                // 與 YS CART 相同：目前頁面的內容含商店短代碼時回傳它（/landing-grid/ 嵌入了商品列表）。
                public static function shortcode_page_id( string $slug ): int { return $GLOBALS['path'] === '/landing-grid/' ? 9 : 0; }
                // 與 YS CART 相同：英數 slug 在開啟友善網址時連到 /shop/<slug>/，其他以 ?product= 連結；預覽連結對非英數 slug 改用數字 ID。
                public static function product_url( string $slug ): string {
                    $slug = sanitize_title( $slug );
                    return ! empty( $GLOBALS['fixture_pretty'] ) && preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $slug )
                        ? home_url( '/shop/' . $slug . '/' ) : home_url( '/shop/?product=' . $slug );
                }
                public static function product_preview_url( string $slug, int $id ): string {
                    $clean = sanitize_title( $slug );
                    return $clean !== '' && preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $clean ) ? self::product_url( $slug ) : home_url( '/shop/?product=' . $id );
                }
                public static function category_url( string $slug, bool $friendly = true ): string {
                    return home_url( '/shop/?ys_ec_cat=' . sanitize_title( $slug ) );
                }
            }
            class_alias( FixtureYsPageResolver::class, 'YangSheep\Ecommerce\Services\Setup\YSPageResolver' );
            final class FixtureYsProduct {
                private const ROWS = [
                    [ 'id' => 42, 'slug' => 'abc-soap', 'status' => 'publish' ],
                    [ 'id' => 43, 'slug' => '%e6%89%8b%e5%b7%a5%e7%9a%82', 'status' => 'hidden' ],
                    [ 'id' => 44, 'slug' => 'draft-soap', 'status' => 'draft' ],
                ];
                public static function find( int $id ): ?object {
                    foreach ( self::ROWS as $row ) {
                        if ( $row['id'] === $id ) {
                            return (object) $row;
                        }
                    }
                    return null;
                }
                // MySQL 預設定序不分大小寫。
                public static function find_by_slug( string $slug ): ?object {
                    foreach ( self::ROWS as $row ) {
                        if ( strcasecmp( $row['slug'], $slug ) === 0 ) {
                            return (object) $row;
                        }
                    }
                    return null;
                }
                public static function is_purchasable( ?object $product ): bool {
                    return $product !== null && in_array( $product->status, [ 'publish', 'hidden' ], true );
                }
            }
            class_alias( FixtureYsProduct::class, 'YangSheep\Ecommerce\Models\YSProduct' );
            final class FixtureYsCategory {
                public static function table(): string { return 'wp_ys_ec_categories'; }
                public static function reachable_sql( string $alias = '' ): string { return 'is_active = 1'; }
                public static function find_reachable( int $id ): ?object { return $id === 7 ? (object) [ 'id' => 7, 'slug' => 'soap' ] : null; }
            }
            class_alias( FixtureYsCategory::class, 'YangSheep\Ecommerce\Models\YSCategory' );
        }

        $cache = YangSheep\Cache\YSCache::instance();
        // wp-settings.php 在 plugins_loaded 之後（wp_magic_quotes()）替這些超全域變數加上魔術引號；寫入端在 parse_request 才讀取。
        $slash = static function ( $value ) use ( &$slash ) {
            return is_array( $value ) ? array_map( $slash, $value ) : ( is_string( $value ) ? addslashes( $value ) : $value );
        };
        $_GET = $slash( $_GET );
        $_COOKIE = $slash( $_COOKIE );
        $_SERVER = $slash( $_SERVER );
        $_REQUEST = array_merge( $_GET, $_POST );
        if ( isset( $_SERVER['HTTP_X_FIXTURE_DROP_GET'] ) ) {
            // 模擬 PHP 漏掉參數（max_input_vars）或外掛改動 $_GET。
            unset( $_GET[ (string) $_SERVER['HTTP_X_FIXTURE_DROP_GET'] ] );
        }
        if ( isset( $_SERVER['HTTP_X_FIXTURE_LEGACY_PYS'] ) ) {
            require __DIR__ . '/fixtures/pixelyoursite.php';
            $GLOBALS['fixture_pys'] = new PixelYourSite\LegacyPYS();
        }
        // 外掛在 init 替還沒有這個 cookie 的訪客產生識別碼，寫進 $_COOKIE 給這次請求使用，並送出 Set-Cookie（Simple Membership 的
        // swpm_session：只用來找這位訪客的表單訊息，新的識別碼沒有訊息）。名稱取自 X-Fixture-Made-Cookie；帶 X-Fixture-Made-Quiet 時
        // 不送出 Set-Cookie。X-Fixture-Cookie-Names 回報 PHP 從 Cookie 標頭解析出的名稱。
        if ( isset( $_SERVER['HTTP_X_FIXTURE_MADE_COOKIE'] ) ) {
            header( 'X-Fixture-Cookie-Names: ' . implode( ',', array_keys( $_COOKIE ) ) );
            $made = (string) $_SERVER['HTTP_X_FIXTURE_MADE_COOKIE'];
            if ( ! isset( $_COOKIE[ $made ] ) ) {
                $_COOKIE[ $made ] = md5( uniqid( '', true ) );
                if ( ! isset( $_SERVER['HTTP_X_FIXTURE_MADE_QUIET'] ) ) {
                    header( 'Set-Cookie: ' . $made . '=' . $_COOKIE[ $made ] . '; path=/; HttpOnly', false );
                }
            }
        }
        // 流量來源外掛（HandL UTM Grabber）在 init 把這一頁與上一頁的網址寫進 $_COOKIE 與回應 cookie，之後印在連結與表單裡。
        if ( str_starts_with( $path, '/remembers-' ) ) {
            foreach ( [ 'fixture_url' => 'https://' . FIXTURE_HOST . $_SERVER['REQUEST_URI'], 'fixture_ref' => (string) ( $_SERVER['HTTP_REFERER'] ?? '' ) ] as $remembered => $value ) {
                $_COOKIE[ $remembered ] = $value;
                header( 'Set-Cookie: ' . $remembered . '=' . rawurlencode( $value ) . '; path=/', false );
            }
        }
        // YS CART 在 init（20）記下訪客從哪裡來，寫進 cookie；X-Fixture-Source 回報它看到的參數。只執行與它有關的 init 回呼。
        if ( str_starts_with( $path, '/ad-landing-source' ) ) {
            final class FixtureYsSource {
                public static function maybe_capture_visit(): void {
                    header( 'X-Fixture-Source: ' . rawurlencode( http_build_query( $_GET ) ) );
                    header( 'Set-Cookie: ys_ec_src_attr=' . rawurlencode( (string) json_encode( $_GET ) ) . '; path=/; HttpOnly', false );
                }
            }
            class_alias( FixtureYsSource::class, 'YangSheep\\Ecommerce\\Analytics\\YSOrderAttribution' );
            function wp_slash( array $values ): array { return array_map( 'addslashes', $values ); }
            function has_action( string $hook, $callback ) {
                foreach ( $GLOBALS['fixture_actions'][ $hook ] ?? [] as [ $one, $priority ] ) {
                    if ( $one === $callback ) {
                        return $priority;
                    }
                }
                return false;
            }
            add_action( 'init', [ 'YangSheep\\Ecommerce\\Analytics\\YSOrderAttribution', 'maybe_capture_visit' ], 20 );
            foreach ( range( 0, 20 ) as $at ) {
                foreach ( $GLOBALS['fixture_actions']['init'] as [ $callback, $priority ] ) {
                    if ( $priority === $at && is_array( $callback ) && in_array( $callback[0], [ 'YangSheep\\Cache\\YSCacheIntegrations', 'YangSheep\\Ecommerce\\Analytics\\YSOrderAttribution' ], true ) ) {
                        $callback();
                    }
                }
            }
        }
        // 外掛在 init 就讀走訪客看過的商品，之後才印出來（標頭可以指定印出的內容）。
        $GLOBALS['fixture_viewed'] = $path === '/viewed-remembered/' ? (string) ( $_SERVER['HTTP_X_FIXTURE_PRINTED_LIST'] ?? $_COOKIE['se-recently-viewed-products'] ?? '' ) : null;
        $cache->captureGeneration();
        // 主查詢：依看過的商品排序的搜尋外掛在這時讀清單。
        header( 'X-Fixture-Viewed-In-Query: ' . ( $_COOKIE['se-recently-viewed-products'] ?? '-' ) );
        // do_action( 'wp' )：查詢物件已知、PixelYourSite 開 session 之前。
        $cache->reviewSharedRender();
        if ( str_starts_with( $path, '/pll-' ) ) {
            PLL()->wp();
        }
        if ( ( $_GET['wc-ajax'] ?? '' ) === 'get_refreshed_fragments' ) {
            // WooCommerce 在 template_redirect 優先序 0 處理 wc-ajax，優先序更小的回呼已經執行過。
            foreach ( $GLOBALS['fixture_actions']['template_redirect'] as [ $callback, $priority ] ) {
                if ( $priority < 0 ) {
                    $callback();
                }
            }
            // 送出不快取的標頭，處理函式之前是寫入端（wc_ajax_get_refreshed_fragments 優先序 0）。
            // WC_AJAX::wc_ajax_headers()：send_nosniff_header()、wc_nocache_headers()，wp_send_json() 再換成 JSON。
            header( 'X-Content-Type-Options: nosniff' );
            header( 'Content-Type: application/json; charset=UTF-8' );
            header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
            header( 'X-Robots-Tag: noindex' );
            header( 'X-Fixture-Rendered: fragments' );
            $cache->captureFragments();
            if ( isset( $_SERVER['HTTP_X_FIXTURE_STATE_COOKIE'] ) ) {
                header( 'Set-Cookie: woocommerce_cart_hash=abc; path=/', false );
            }
            // 會員外掛的 cookie（由 ys_cache_personal_response_cookies 登記）、印進片段的新訪客識別碼、與訪客無關的同意 cookie。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_PERSONAL_COOKIE'] ) ) {
                header( 'Set-Cookie: fixture_member_level=gold; path=/', false );
            }
            if ( isset( $_SERVER['HTTP_X_FIXTURE_PRINTED_COOKIE'] ) ) {
                header( 'Set-Cookie: fixture_visitor=9f8e7d6c5b4a39281706; path=/', false );
            }
            if ( isset( $_SERVER['HTTP_X_FIXTURE_CONSENT_COOKIE'] ) ) {
                header( 'Set-Cookie: fixture_consent=1; path=/', false );
            }
            // 依瀏覽器語言輸出文字的外掛照規範送出 Vary（值取自 X-Fixture-Vary）。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_VARY'] ) ) {
                header( 'Vary: ' . $_SERVER['HTTP_X_FIXTURE_VARY'] );
            }
            // 新發的 cookie 值經 esc_attr() 印進片段：JSON 再跳脫一次後，與 cookie 原值和只跳脫一次的寫法都不同
            // （amp：權杖含 / 與 &；city：依 CDN 位置記下的城市含 ' 與 é）。
            $escaped = [ 'amp' => [ 'fixture_token', 'v1/69a7d4a135&k=8e1263ebe0' ], 'city' => [ 'fixture_city', "Saint-Jean-d'Angély" ] ][ $_SERVER['HTTP_X_FIXTURE_ESCAPED_COOKIE'] ?? '' ] ?? null;
            if ( $escaped !== null ) {
                header( 'Set-Cookie: ' . $escaped[0] . '=' . rawurlencode( $escaped[1] ) . '; path=/', false );
            }
            // 片段裡的表單或外掛帶著有效期較短的 nonce（值是秒數）。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_FRAGMENT_NONCE'] ) ) {
                $GLOBALS['fixture_nonce_lives']['fixture-fragment'] = (int) $_SERVER['HTTP_X_FIXTURE_FRAGMENT_NONCE'];
                apply_filters( 'nonce_life', DAY_IN_SECONDS, 'fixture-fragment' );
            }
            $empty = WC()->cart->is_empty();
            $fragmentsReply = [ 'fragments' => [ 'div.widget_shopping_cart_content' => '<div class="widget_shopping_cart_content"><p>' . ( $empty ? 'No products in the cart.' : '2 items' ) . '</p></div>',
                'span.count' => '<span class="count">' . ( $empty ? 0 : 2 ) . '</span>' ], 'cart_hash' => $empty ? '' : 'abc' ];
            if ( isset( $_SERVER['HTTP_X_FIXTURE_PRINTED_COOKIE'] ) ) {
                $fragmentsReply['fragments']['div.fixture-visitor'] = '<div class="fixture-visitor" data-visitor="9f8e7d6c5b4a39281706"></div>';
            }
            if ( $escaped !== null ) {
                $fragmentsReply['fragments']['span.fixture-escaped'] = '<span class="fixture-escaped" data-ref="' . htmlspecialchars( $escaped[1], ENT_QUOTES, 'UTF-8' ) . '"></span>';
            }
            if ( isset( $_SERVER['HTTP_X_FIXTURE_DENY_MARKER'] ) ) {
                $fragmentsReply['fragments']['span.fixture-private'] = '<span class="fixture-private">Gold member</span>';
            }
            // 片段裡有「最近看過的商品」。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_HISTORY'] ) ) {
                $fragmentsReply['fragments']['ul.fixture-history'] = '<ul class="fixture-history">' . ( $_COOKIE['se-recently-viewed-products'] ?? 'none' ) . '</ul>';
            }
            // 外掛直接從 Cookie 標頭讀出訪客看過的商品，印在片段裡。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_PRINTED_HISTORY'] ) && preg_match( '~se-recently-viewed-products=([^;]+)~', (string) $_SERVER['HTTP_COOKIE'], $printedHistory ) ) {
                $fragmentsReply['fragments']['ul.fixture-viewed'] = '<ul class="fixture-viewed">' . rawurldecode( $printedHistory[1] ) . '</ul>';
            }
            if ( isset( $_SERVER['HTTP_X_FIXTURE_GUEST_TOKEN'] ) ) {
                $fragmentsReply['fragments']['script.fixture-cart'] = '<script class="fixture-cart">var fixtureCart = {"guestToken":"g-7c1e2a9b4d"};</script>';
            }
            // 外掛以 wp_get_referer() 印出「繼續購物」連結：先讀 _wp_http_referer，再讀 Referer，都沒有時連到商店頁。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_BACK_LINK'] ) ) {
                $referer = stripslashes( (string) ( $_REQUEST['_wp_http_referer'] ?? $_SERVER['HTTP_REFERER'] ?? '' ) );
                $fragmentsReply['fragments']['a.fixture-back'] = '<a class="fixture-back" href="' . htmlspecialchars( $referer !== '' ? $referer : '/shop/', ENT_QUOTES, 'UTF-8' ) . '">Continue shopping</a>';
            }
            // 外掛在片段回呼裡才讓每位未登入訪客有自己的 nonce 身分（parse_request 時還沒登記）。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_LATE_GUEST_NONCE'] ) ) {
                $GLOBALS['wp_filter']['nonce_user_logged_out'] = (object) [ 'callbacks' => [ 10 => [ 'fixture_guest_nonce' => [ 'function' => 'fixture_guest_nonce', 'accepted_args' => 2 ] ] ] ];
            }
            // 開著 display_errors 的網站：外掛的 PHP 警告印在 JSON 前面，瀏覽器解析失敗。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_NOTICE'] ) ) {
                echo "<br />\n<b>Warning</b>:  Undefined array key \"fixture\" in <b>/fixture.php</b> on line <b>12</b><br />\n";
            }
            echo json_encode( $fragmentsReply );
            // 外掛丟掉緩衝裡的回應，改送自己的。
            if ( isset( $_SERVER['HTTP_X_FIXTURE_DISCARDED'] ) ) {
                ob_end_clean();
                echo json_encode( [ 'fragments' => [ 'div.fixture-own' => '<div class="fixture-own">Hello Alice</div>' ], 'cart_hash' => '' ] );
            }
            return;
        }
        if ( $path === '/redirect-canonical/' ) {
            // wp_redirect() 套用 wp_redirect 篩選器後送出 Location（例如 WordPress 補上結尾斜線的標準轉址）。
            header( 'Location: ' . YangSheep\Cache\YSCache::restoreStrippedQuery( 'https://' . FIXTURE_HOST . '/redirect-target/' ), true, 301 );
            return;
        }
        header( 'Content-Type: text/html; charset=UTF-8' );
        header( 'Strict-Transport-Security: max-age=63072000' );
        header( 'X-Frame-Options: SAMEORIGIN' );
        if ( $path === '/missing/' ) {
            http_response_code( 404 );
        }
        if ( $path === '/plugin-private/' ) {
            header( 'Cache-Control: no-cache, must-revalidate' );
        }
        if ( $path === '/session-read-close/' ) {
            // PixelYourSite 在 wc-ajax 的寫法：唯讀開啟後立刻關閉，session 狀態回到 NONE，$_SESSION 仍已讀進來。
            session_save_path( (string) getenv( 'YS_EARLY_WRITER_ROOT' ) );
            session_start( [ 'read_and_close' => true ] );
        }
        if ( in_array( $path, [ '/session-real/', '/session-read/', '/session-token/', '/nocache-then-session/', '/session-then-private/' ], true ) ) {
            // A plugin opens a PHP session at init or wp (a real session_start()).
            if ( $path === '/nocache-then-session/' ) {
                header( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT' );
                header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
            }
            session_save_path( (string) getenv( 'YS_EARLY_WRITER_ROOT' ) );
            session_start();
            if ( $path === '/session-token/' ) {
                $_SESSION['csrf'] = bin2hex( random_bytes( 8 ) );
            }
            session_write_close();
            if ( $path === '/session-then-private/' ) {
                header( 'Cache-Control: private', false );
            }
        }
        if ( $path === '/woo-early-session/' ) {
            header( 'Set-Cookie: wp_woocommerce_session_fixture=t_0a1b2c%7C%7C1800000000%7C%7C1799990000%7C%7Cdef; path=/; HttpOnly', false );
            WC()->session->minted = true;
        }
        if ( $path === '/session-limiter/' ) {
            // PHP 的 session_start()（session.cache_limiter=nocache）在 wp 階段送出的固定標頭。
            header( 'Set-Cookie: PHPSESSID=fixture-session-limiter; path=/', false );
            header( 'Expires: Thu, 19 Nov 1981 08:52:00 GMT' );
            header( 'Cache-Control: no-store, no-cache, must-revalidate' );
            header( 'Pragma: no-cache' );
        }
        if ( $path === '/wordpress-nocache/' ) {
            // WordPress nocache_headers()：外掛明確要求不快取。
            header( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT' );
            header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
        }
        if ( $path === '/recently-viewed/' ) {
            // WooCommerce 在 template_redirect 記錄瀏覽紀錄。
            header( 'Set-Cookie: woocommerce_recently_viewed=12%7C13; path=/; secure; HttpOnly', false );
        }
        if ( $path === '/vary-cookie/' ) {
            header( 'Vary: Accept-Encoding, Cookie' );
        }
        if ( $path === '/vary-jetpack/' ) {
            // 已連線的 Jetpack 在 init 判斷前台請求時送出的 Vary（Request::is_frontend()）。
            header( 'Vary: accept, content-type' );
        }
        if ( $path === '/validators/' ) {
            // SEO 外掛在 send_headers 替頁面送出自己的驗證標頭。
            header( 'ETag: "plugin-0a1b2c"' );
            header( 'Last-Modified: Wed, 02 Dec 2026 08:00:00 GMT' );
        }
        if ( $path === '/removed-cookie/' ) {
            // 購物車有商品，外掛之後又拿掉所有 cookie 標頭。
            header( 'Set-Cookie: woocommerce_items_in_cart=1; path=/', false );
        }
        if ( $path === '/redirect-header/' ) {
            header( 'Location: https://' . FIXTURE_HOST . '/clean/' );
            http_response_code( 200 );
        }
        $GLOBALS['fixture_allow_request'] = $path === '/allow-request-false/' ? false : null;
        $GLOBALS['fixture_nonce_life'] = $path === '/nonce-expiring/' ? 600 : null;
        if ( class_exists( 'FixtureSlugs', false ) && FixtureSlugs::redirect( home_url( $path ) ) !== '' ) {
            // TranslatePress 在 template_redirect 優先序 1 把原文 slug 的網址轉到翻譯後的 slug。
            header( 'Location: ' . FixtureSlugs::redirect( home_url( $path ) ), true, 301 );
            return;
        }
        if ( str_starts_with( $path, '/viewed-' ) ) {
            // template_redirect：Smart Search for WooCommerce（優先序 10）與 WooCommerce（優先序 20）讀出訪客看過的商品，加上目前的商品（99），
            // 再把清單送回去，也寫進 $_COOKIE 給這次請求使用；兩支都只在商品頁做。寫入端自己的靜態回呼照優先序一起執行。
            $track = static function ( string $name, string $separator, bool $first ): void {
                $seen = array_diff( array_filter( explode( $separator, (string) wp_unslash( $_COOKIE[ $name ] ?? '' ) ) ), [ '99' ] );
                $_COOKIE[ $name ] = implode( $separator, $first ? [ '99', ...$seen ] : [ ...$seen, '99' ] );
                header( 'Set-Cookie: ' . $name . '=' . rawurlencode( $_COOKIE[ $name ] ) . '; path=/', false );
            };
            $steps = array_filter( $GLOBALS['fixture_actions']['template_redirect'], static fn ( array $step ): bool => is_array( $step[0] ) && $step[0][0] === 'YangSheep\Cache\YSCache' );
            if ( is_singular( 'product' ) ) {
                $steps[] = [ static fn () => $track( 'se-recently-viewed-products', ',', true ), 10 ];
                $steps[] = [ static fn () => $track( 'woocommerce_recently_viewed', '|', false ), 20 ];
            }
            // 掛在最前面與最後面的外掛看到的清單。
            foreach ( [ 'First' => -1000, 'Last' => 1000 ] as $when => $priority ) {
                $steps[] = [ static fn () => header( 'X-Fixture-Viewed-' . $when . ': ' . ( $_COOKIE['se-recently-viewed-products'] ?? '-' ) ), $priority ];
            }
            usort( $steps, static fn ( array $a, array $b ): int => $a[1] <=> $b[1] );
            foreach ( $steps as [ $callback ] ) {
                $callback();
            }
            // 樣板之前：別的外掛在 template_include 較早的優先序看到的清單。
            header( 'X-Fixture-Viewed-In-Template: ' . ( $_COOKIE['se-recently-viewed-products'] ?? '-' ) );
            if ( $path === '/viewed-late-exclusion/' ) {
                define( 'DONOTCACHEPAGE', true );
            }
        }
        $cache->protectPrivateResponse();
        if ( str_starts_with( $path, '/ys-cart-session' ) ) {
            // WP::send_headers()，早於頁面渲染。
            foreach ( $GLOBALS['fixture_actions']['send_headers'] as [ $callback ] ) {
                $callback();
            }
        }
        if ( preg_match( '~\A/(printed|lost)-template-(\w+)/\z~', $path, $given ) === 1 ) {
            // 外掛在 template_include 自己印完整頁，交回沒有樣板的值；lost- 是什麼都沒印、樣板弄丟了。
            if ( $given[1] === 'printed' ) {
                echo fixture_page( '<p>外掛自己印的頁面</p>' );
            }
            $lost = [ 'false' => false, 'null' => null, 'empty' => '', 'array' => [ 'x' ] ][ $given[2] ];
            if ( $cache->serveOrCapture( $lost ) !== $lost ) {
                echo 'The template was changed';
            }
            return;
        }
        $cache->serveOrCapture( 'fixture-template.php' );
        if ( $path === '/slash-late-redirect/' ) {
            wp_redirect( home_url( '/somewhere-else/' ) ); // 佈景的樣板自己轉址。
            return;
        }
        if ( isset( $_SERVER['HTTP_X_FIXTURE_NONCE'] ) ) {
            [ $nonceAction, $nonceLife ] = explode( '=', (string) $_SERVER['HTTP_X_FIXTURE_NONCE'] );
            $GLOBALS['fixture_nonce_lives'][ $nonceAction ] = (int) $nonceLife;
            apply_filters( 'nonce_life', DAY_IN_SECONDS, $nonceAction );
        }

        // 以下模擬樣板輸出期間。
        if ( $path === '/session-cookie/' ) {
            header( 'Set-Cookie: PHPSESSID=fixture; path=/; HttpOnly', false );
        }
        if ( $path === '/pys-cleanup/' ) {
            header( 'Set-Cookie: select_prod_list=deleted; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0; path=/', false );
        }
        if ( $path === '/consent-cookie/' ) {
            header( 'Set-Cookie: fixture_consent=1; path=/', false );
        }
        if ( $path === '/reflected-cookie/' ) {
            header( 'Set-Cookie: fixture_visitor=9f8e7d6c5b4a39281706; path=/', false );
        }
        if ( $path === '/currency-cookie/' ) {
            header( 'Set-Cookie: yith_wcmcs_currency=USD; path=/', false );
        }
        if ( $path === '/state-cookie/' ) {
            header( 'Set-Cookie: woocommerce_items_in_cart=1; path=/', false );
        }
        if ( str_starts_with( $path, '/ys-cart-session' ) && $path !== '/ys-cart-session-footer/' ) {
            FixtureYsCartHandler::mint();
        }
        if ( str_starts_with( $path, '/woo-minted-' ) ) {
            WC()->session->minted = true;
            header( 'Set-Cookie: wp_woocommerce_session_fixture=t_4d5e6f%7C%7C1800000000%7C%7C1799990000%7C%7Cabc; path=/; HttpOnly', false );
        }
        if ( $path === '/late-private/' || $path === '/tagged-private/' ) {
            header( 'Cache-Control: private, no-store', true );
        }
        if ( $path === '/removed-cookie/' ) {
            header_remove( 'Set-Cookie' );
        }
        if ( $path === '/late-harmless/' ) {
            // 渲染開始後才送出、與頁面內容無關的標頭：效能外掛的 Server-Timing、預先載入提示、自訂標頭、頁面長度。
            header( 'Server-Timing: wp-before-template;dur=53.2' );
            header( 'Link: <https://' . FIXTURE_HOST . '/hero.webp>; rel=preload; as=image', false );
            header( 'X-Fixture-Late: 1' );
        }
        $lateHeader = [ '/late-vary/' => 'Vary: Cookie', '/late-type/' => 'Content-Type: application/xhtml+xml', '/late-download/' => 'Content-Disposition: attachment; filename="page.html"',
            '/late-nonce-policy/' => "Content-Security-Policy: script-src 'nonce-5f4dcc3b5aa765d6'", '/late-policy/' => "Content-Security-Policy: frame-ancestors 'self'",
            '/late-nocache/' => 'Pragma: no-cache', '/late-edge-control/' => 'CDN-Cache-Control: no-store',
            // Jetpack 的區塊（表單、分享按鈕）在渲染時才判斷前台請求；另一個外掛先送了 Vary: Cookie 時 Jetpack 併在一起送出。
            '/late-vary-jetpack/' => 'Vary: accept, content-type', '/late-vary-mixed/' => 'Vary: accept, content-type, cookie',
            '/clear-site-data/' => 'Clear-Site-Data: "cache"' ][ $path ] ?? null;
        if ( $lateHeader !== null ) {
            header( $lateHeader );
        }
        if ( $path === '/repeated-frame/' || $path === '/conflicting-frame/' ) {
            // 佈景與安全外掛各送一次 X-Frame-Options（header( …, false )）。
            header( 'X-Frame-Options: ' . ( $path === '/repeated-frame/' ? 'SAMEORIGIN' : 'DENY' ), false );
        }
        if ( $path === '/late-guest-nonce/' ) {
            // 外掛在樣板輸出期間才讓每位未登入訪客有自己的 nonce 身分（template_include 時還沒登記）。
            $GLOBALS['wp_filter']['nonce_user_logged_out'] = (object) [ 'callbacks' => [ 10 => [ 'fixture_guest_nonce' => [ 'function' => 'fixture_guest_nonce', 'accepted_args' => 2 ] ] ] ];
        }
        if ( $path === '/purged-during-render/' || $path === '/tagged-purged/' ) {
            YangSheep\Cache\Database\YSCacheSettingsRepo::invalidatePage( $path );
        }
        if ( in_array( $path, [ '/pixel-ajax/', '/pixel-bot-tracked/' ], true ) ) {
            echo fixture_page( '<p>原始內容</p>' . pixel_markup( pixel_options() ) );
        } elseif ( $path === '/pixel-server/' ) {
            echo fixture_page( '<p>原始內容</p>' . pixel_markup( pixel_options( [ 'ajaxForServerEvent' => '0' ] ) ) );
        } elseif ( in_array( $path, [ '/pixel-bot/', '/pixel-free-bot/' ], true ) ) {
            echo fixture_page( '<p>PixelYourSite skipped its tracking code for this crawler.</p>' );
        } elseif ( $path === '/pixel-blocked/' ) {
            echo fixture_page( '<p>原始內容</p>' . ( $GLOBALS['fixture_pys']->get_user_ip() === '198.51.100.77' ? '' : pixel_markup( pixel_options() ) ) );
        } elseif ( $path === '/consent-banner/' ) {
            // Cookie Notice 不對爬蟲顯示同意聲明。
            echo fixture_page( '<p>原始內容</p>' . ( Cookie_Notice()->bot_detect->is_crawler() ? '' : '<div id="cookie-notice">Cookies</div>' ) );
        } elseif ( str_starts_with( strtolower( $path ), '/ad-landing' ) || $path === '/private-page/' ) {
            // WordPress 看到的網址與參數（讀取器拿掉追蹤參數之後）。
            echo fixture_page( '<p>原始內容 ' . htmlspecialchars( (string) $_SERVER['REQUEST_URI'] . ' ' . json_encode( $_GET ) ) . '</p>' );
        } elseif ( str_starts_with( $path, '/tagged' ) || $path === '/en/tagged/' ) {
            echo fixture_page( '<p>原始內容</p><a href="/product/' . ( $path === '/tagged-other/' ? 'oil' : ( $path === '/en/tagged/' ? '原始內容' : 'soap' ) ) . '/">商品</a>' );
        } elseif ( str_starts_with( $path, '/linguise-' ) ) {
            echo fixture_page( '<p lang="' . $GLOBALS['fixture_language'] . '">原始內容</p>' );
        } elseif ( str_starts_with( $path, '/pll-' ) ) {
            echo fixture_page( '<p lang="' . pll_current_language() . '">原始內容</p>' );
        } elseif ( $path === '/raw-uri/' ) {
            echo fixture_page( '<link rel="alternate" href="https://' . FIXTURE_HOST . htmlspecialchars( $GLOBALS['fixture_raw_uri'] ) . '">' );
        } elseif ( str_starts_with( $path, '/shop/' ) || $path === '/landing-grid/' ) {
            $page = (string) wp_unslash( $_GET['ys_ec_page'] ?? '' );
            echo fixture_page( '<p>原始內容 ' . htmlspecialchars( $path . ' ' . (string) wp_unslash( $_GET['product'] ?? '' ) ) . '</p>'
                // 訪客留言（kses 允許 abbr 的 title）想偽造分頁標記。
                . ( $path === '/landing-grid/' ? '<div class="comment"><abbr title="ys-ec-page-current">777</abbr></div>' : '' )
                . ( $path === '/shop/' && in_array( $page, [ '1', '2' ], true ) ? '<div class="ys-ec-pagination"><span class="ys-ec-page-link ys-ec-page-current">' . $page . '</span></div>' : '' )
                . ( $page === '3' || wp_unslash( $_GET['color'] ?? '' ) === 'alert' ? '<div class="ys-ec-alert ys-ec-alert-error"><p>操作太頻繁，請稍後再試。</p></div>' : '' ) );
        } elseif ( str_ends_with( $path, '/hero/' ) ) {
            echo fixture_page( '<p>原始內容</p><div class="ysslide-swiper" data-ys-cache-carousel><img class="ysslidepcimg" src="' . wp_get_attachment_url( 9 ) . '" alt=""></div>' );
        } elseif ( $path === '/late-error/' ) {
            // 樣板途中才決定回應錯誤。
            http_response_code( 500 );
            echo fixture_page( '<p>原始內容</p>' );
        } elseif ( $path === '/flushed-head/' ) {
            // 佈景先送出 <head>：只清空最內層的緩衝。
            [ $head, $rest ] = explode( '<body', fixture_page( '<p>原始內容</p>' ), 2 );
            echo $head;
            ob_flush();
            flush();
            echo '<body' . $rest;
        } elseif ( $path === '/flushed-died/' ) {
            // 標頭已送出，途中才 wp_die()（例如資料庫斷線）：狀態碼改不了，錯誤頁接在半頁之後，結尾一樣是完整的 HTML。
            echo explode( '</body>', fixture_page( '<p>原始內容</p>' ), 2 )[0];
            ob_flush();
            flush();
            $GLOBALS['fixture_did_filter']['wp_die_handler'] = 1;
            echo fixture_page( '<h1>Error establishing a database connection</h1>' );
        } elseif ( $path === '/outer-large/' ) {
            echo fixture_page( '<p>原始內容</p>' . str_repeat( '<p>0123456789abcdef</p>', 110000 ) );
        } elseif ( $path === '/outer-webp/' ) {
            echo fixture_page( '<p>原始內容</p><img src="/photo.jpg" alt="">' );
        } elseif ( $path === '/en/translated-code/' ) {
            echo fixture_page( '<p>原始內容</p><code>&lt;p&gt;原始內容&lt;/p&gt;</code>' );
        } elseif ( $path === '/en/translated-document/' ) {
            // 留言或文章以文字顯示一份完整的 HTML 文件。
            echo fixture_page( '<p>原始內容</p><code>' . htmlspecialchars( fixture_page( '<script>fixtureInjected()</script>' ) ) . '</code>' );
        } elseif ( $path === '/en/translated-json/' ) {
            echo fixture_page( '<script type="application/ld+json">{"name":"原始內容"}</script><p>原始內容</p>' );
        } elseif ( $path === '/reflected-cookie/' ) {
            echo fixture_page( '<input type="hidden" name="visitor" value="9f8e7d6c5b4a39281706">' );
        } elseif ( $path === '/ys-cart-session-footer/' ) {
            // 頁尾的迷你購物車才建立工作階段。
            [ $page, $footer ] = explode( '</body>', fixture_page( '<p>原始內容</p>' . str_repeat( '<p>0123456789abcdef</p>', 1000 ) ), 2 );
            echo $page;
            FixtureYsCartHandler::mint();
            echo '</body>' . $footer;
        } elseif ( $path === '/wpforms-page/' ) {
            // WPForms prints this request's Referer into url_referer on the server.
            echo fixture_page( '<form id="wpforms-form-6" class="wpforms-validate wpforms-form" data-formid="6" method="post" data-token="53a4719a6f6b748701a53cebbac09451" data-token-time="1795843668">'
                . '<input type="hidden" name="wpforms[id]" value="6"><input type="hidden" name="url_referer" value="' . htmlspecialchars( (string) ( $_SERVER['HTTP_REFERER'] ?? '' ) ) . '"><button type="submit">送出</button></form>' );
        } elseif ( str_starts_with( $path, '/viewed-' ) ) {
            // Smart Search for WooCommerce 把看過的商品印在每一頁的設定裡；WooCommerce 的「最近瀏覽的商品」小工具印成商品。
            echo fixture_page( '<script>var searchanise_options = {"recentlyViewedProducts":"' . htmlspecialchars( $GLOBALS['fixture_viewed'] ?? (string) wp_unslash( $_COOKIE['se-recently-viewed-products'] ?? '' ) ) . '"};</script>'
                . '<ul class="viewed">' . htmlspecialchars( (string) wp_unslash( $_COOKIE['woocommerce_recently_viewed'] ?? '' ) ) . '</ul>' );
        } elseif ( $path === '/member-printed/' ) {
            echo fixture_page( '<script>var member = {"session":"' . htmlspecialchars( (string) ( $_COOKIE['swpm_session'] ?? '' ) ) . '"};</script>' );
        } elseif ( str_starts_with( $path, '/remembers-' ) ) {
            echo fixture_page( '<link rel="canonical" href="' . htmlspecialchars( $_COOKIE['fixture_url'] ) . '"><input type="hidden" name="page" value="' . htmlspecialchars( $_COOKIE['fixture_url'] ) . '">'
                . ( $path === '/remembers-referer/' ? '<a href="' . htmlspecialchars( $_COOKIE['fixture_ref'] ) . '">回上一頁</a>' : '' ) );
        } elseif ( $path === '/form-identity/' ) {
            echo fixture_page( '<form class="frm-fluent-form"><input type="hidden" name="ga" value="' . htmlspecialchars( (string) ( $_COOKIE['_ga'] ?? '' ) ) . '"></form>' );
        } elseif ( $path === '/fluent-form/' ) {
            echo fixture_page( '<form data-form_id="3" id="fluentform_3" class="frm-fluent-form"><input type="hidden" name="_fluentform_3_fluentformnonce" value="a1b2c3d4e5"></form>' );
        } elseif ( str_starts_with( $path, '/for-shoppers' ) ) {
            // 有工作階段的訪客，PHP 印出他的件數。
            echo fixture_page( ( str_contains( $path, 'no-script' ) ? '' : '<script>window.ysEcCartPage={"owner":""}</script>' ) . '<p>商品</p><p>' . ( isset( $_COOKIE['ys_ec_session'] ) ? 2 : 0 ) . ' 件</p>' );
        } elseif ( $path === '/form-ip/' ) {
            echo fixture_page( '<form class="wpforms-form"><input type="hidden" name="ip" value="' . htmlspecialchars( (string) ( $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '' ) ) . '"></form>' );
        } elseif ( $path === '/session-token/' ) {
            echo fixture_page( '<form><input type="hidden" name="csrf" value="' . ( $_SESSION['csrf'] ?? '' ) . '"></form>' );
        } elseif ( $path === '/woo-minted-cart-token/' ) {
            echo fixture_page( '<script>wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( JSON.parse( decodeURIComponent( "%7B%22%2Fwc%2Fstore%2Fv1%2Fcart%22%3A%7B%22headers%22%3A%7B%22Cart-Token%22%3A%22eyJ0eXAiOiJKV1Qi.e30.sig%22%7D%7D%7D" ) ) ) );</script>' );
        } elseif ( $path === '/jfb-csrf/' ) {
            echo fixture_page( '<form class="jet-form-builder"><input type="hidden" name="_jet_engine_booking_form_id" value="9"><input type="hidden" name="_jfb_csrf_token" value="7c1e5a9b"></form>' );
        } elseif ( $path === '/woo-minted-nonce/' ) {
            echo fixture_page( '<form class="woocommerce-form-login"><input type="hidden" name="woocommerce-login-nonce" value="a1b2c3d4e5"></form>' );
        } elseif ( $path === '/fixed-nonce/' ) {
            // Facebook 粉絲專頁的嵌入碼：外部腳本帶著固定的 nonce 屬性，網站沒有 CSP。
            echo fixture_page( '<p>原始內容</p><div id="fb-root"></div><script async defer crossorigin="anonymous" src="https://connect.facebook.net/zh_TW/sdk.js#xfbml=1&version=v18.0" nonce="AbCdEf12"></script>' );
        } elseif ( str_starts_with( $path, '/slash-' ) ) {
            // 樣板讀取主查詢。/slash-queried/ 改了它又換掉它（query_posts() 而沒有 wp_reset_query()），/slash-flushed/ 先送出標頭。
            header( 'Link: <https://store.example.test/wp-json/>; rel="https://api.w.org/"', false );
            header( 'Link: <https://store.example.test/?p=42>; rel=shortlink', false );
            // 壓縮的那一頁要夠長：PHP 的壓縮層送出第一段之後才關不掉。
            echo fixture_page( '<p>原始內容 ' . ( $GLOBALS['wp_query']->is_404 ? 'not found' : 'found' ) . '</p>' . str_repeat( ' long', isset( $_SERVER['HTTP_X_FIXTURE_COMPRESS'] ) ? 2000 : 0 ) );
            if ( $path === '/slash-queried/' ) {
                $GLOBALS['wp_query']->page = 'changed';
                $GLOBALS['wp_query'] = (object) [ 'is_404' => false, 'page' => 'other' ];
                $GLOBALS['post'] = 'another post';
            }
            if ( $path === '/slash-flushed/' ) {
                flush();
            }
        } elseif ( $path === '/inline-nonce/' ) {
            // 網頁伺服器送出 nonce 型 CSP（WordPress 看不到），PHP 只把這次的 nonce 印進內嵌腳本。
            echo fixture_page( '<p>原始內容</p><script nonce="AbCdEf12">fixtureInline();</script>' );
        } else {
            echo fixture_page( '<p>原始內容 ' . htmlspecialchars( $path ) . '</p>' );
        }
        return;
    }

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
        }
    }

    define( 'ABSPATH', sys_get_temp_dir() . '/ys-cache-early-writer-unit/' );
    require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
    require dirname( __DIR__ ) . '/src/YSCacheEarlyRequest.php';
    require dirname( __DIR__ ) . '/src/YSCacheIntegrations.php';

    // 讀取器拿掉的追蹤參數仍被頁面印出（例如先存下原始網址的程式，或以 filter_input() 讀取原始請求的外掛）時不寫入。
    $stripped = static fn ( string $body, string $segments ): bool => Integrations::printsStrippedQuery( fixture_page( $body ), $segments );
    foreach ( [
        'a short segment printed as is' => [ '<link rel="alternate" href="https://store.example.test/p/?utm_id=42">', 'utm_id=42' ],
        'a segment printed URL-encoded' => [ '<a href="https://www.facebook.com/sharer.php?u=https%3A%2F%2Fstore.example.test%2Fp%2F%3Futm_source%3Dfb">Share</a>', 'utm_source=fb' ],
        'a segment printed with lowercase percent-encoding' => [ '<a href="/login/?redirect_to=%2fp%2f%3futm_source%3dfb">Log in</a>', 'utm_source=fb' ],
        'a decoded segment' => [ '<p>?utm_campaign=spring sale</p>', 'utm_campaign=spring+sale' ],
        'a form field bound to the parameter' => [ '<form><input type="hidden" name="utm_source" value="fb"></form>', 'utm_source=fb' ],
        'a form field with value first' => [ "<input value='cpc' type='hidden' name='utm_medium'>", 'utm_medium=cpc' ],
        'a form field with the value escaped' => [ '<input type="hidden" name="utm_campaign" value="soap &amp; oil">', 'utm_campaign=soap+%26+oil' ],
        'a form field with the value in lowercase' => [ '<input type="hidden" name="utm_campaign" value="spring">', 'utm_campaign=Spring' ],
        'a JSON value bound to the parameter' => [ '<script>var lead = {"utm_source":"fb"};</script>', 'utm_source=fb' ],
        'a JSON value with escaped characters' => [ '<script>var lead = {"utm_campaign": "soap\/oil"};</script>', 'utm_campaign=soap%2Foil' ],
        'a click id printed alone' => [ '<script>var click = "IwAR0abcdefghijklmnop";</script>', 'fbclid=IwAR0abcdefghijklmnop' ],
        'a Klaviyo profile token printed alone' => [ '<script>var kx = "abcDEF123=.SVaMJW";</script>', '_kx=abcDEF123%3D.SVaMJW' ],
        'a base64 e-mail token printed alone' => [ '<p>bWFpbEBleGFtcGxlLnRlc3Q=</p>', '_ke=bWFpbEBleGFtcGxlLnRlc3Q%3D' ],
    ] as $label => [ $body, $segments ] ) {
        expect_same( true, $stripped( $body, $segments ), 'Refuse ' . $label );
    }
    foreach ( [
        'a campaign value that is part of the page address' => [ '<link rel="canonical" href="https://store.example.test/summer-sale-2026/"><body class="page-summer-sale-2026">', 'utm_source=fb&utm_campaign=summer-sale-2026' ],
        'a keyword that is also page text' => [ '<h1>Handmade lavender soap</h1>', 'utm_term=Handmade+lavender+soap' ],
        'a short value alone' => [ '<p>Follow us on fb</p>', 'utm_source=fb' ],
        'a short click id alone' => [ '<p>abc</p>', 'gclid=abc' ],
        'a referring domain that the page also loads' => [ '<script src="https://www.google.com/recaptcha/api.js"></script>', 'sb_referer_host=www.google.com' ],
        'a parameter without a value' => [ '<script>var keys = ["utm_source", "fbclid"];</script>', 'utm_source&fbclid=' ],
        'a field for another parameter' => [ '<input type="hidden" name="utm_medium" value="fb">', 'utm_source=fb' ],
        'a JSON value of another parameter' => [ '<script>var lead = {"utm_source":"","utm_medium":"fb"};</script>', 'utm_source=fb' ],
    ] as $label => [ $body, $segments ] ) {
        expect_same( false, $stripped( $body, $segments ), 'Keep caching ' . $label );
    }

    // PixelYourSite：和 WP Rocket 一樣照常共用，不看它的設定；只有真的出現某位訪客的資料時才不寫入。
    $allowed = fixture_page( '<p>Products</p>' . pixel_markup( pixel_options() ) );
    expect_same( false, Integrations::pixelYourSiteVisitorData( $allowed ), 'AJAX-mode guest HTML has no visitor data' );
    expect_same( true, Integrations::cacheableHtml( $allowed ), 'cacheableHtml shares PixelYourSite pages' );
    foreach ( [
        'server-side events' => [ 'ajaxForServerEvent' => '0' ],
        'server-side static events' => [ 'ajaxForServerStaticEvent' => false ],
        'boolean and integer switches' => [ 'ajaxForServerEvent' => true, 'ajaxForServerStaticEvent' => 1 ],
        'integer guest id' => [ 'user_id' => 0 ],
        'a PixelYourSite identifier' => [ 'facebook' => [ 'advancedMatching' => [ 'external_id' => 'pbid-1234' ] ] ],
        'empty matching fields' => [ 'facebook' => [ 'advancedMatching' => [ 'external_id' => '', 'em' => null, 'ph' => [], 'lang' => 'zh_TW' ] ] ],
        'other static events' => [ 'staticEvents' => [ 'facebook' => [ 'woo_view_content' => [ [ 'name' => 'ViewContent' ] ] ] ] ],
        'JSON string containing a statement end' => [ 'staticEvents' => [ 'facebook' => [ 'init_event' => [ [ 'params' => [ 'page_title' => 'Soap};var x=1;' ] ] ] ] ] ],
    ] as $label => $overrides ) {
        $page = fixture_page( pixel_markup( pixel_options( $overrides ) ) );
        expect_same( false, Integrations::pixelYourSiteVisitorData( $page ), 'No visitor data with ' . $label );
        expect_same( true, Integrations::cacheableHtml( $page ), 'Share pages with ' . $label );
    }
    $withoutUser = pixel_options();
    unset( $withoutUser['user_id'], $withoutUser['ajaxForServerStaticEvent'] );
    expect_same( false, Integrations::pixelYourSiteVisitorData( fixture_page( pixel_markup( $withoutUser ) ) ), 'Missing fields are not visitor data' );
    $legacy = '<script type="text/javascript" id="pys-js-extra">' . "\n/* <![CDATA[ */\nvar pysOptions = " . json_encode( pixel_options( [ 'user_id' => '17' ] ) ) . ";\n/* ]]> */\n</script>";
    expect_same( true, Integrations::pixelYourSiteVisitorData( fixture_page( $legacy ) ), 'Parse CDATA-wrapped localization from older themes' );
    foreach ( [
        'pages without PixelYourSite' => fixture_page( '<p>No tracking plugin</p>' ),
        'plain tracking references' => '<p>PixelYourSite and pysOptions documentation</p>',
        'broken JSON' => '<script id="pys-js-extra">var pysOptions = {"user_id":"5",};</script>',
        'an assignment outside the localization script' => "<script>var pysOptions = {'user_id': 5};</script>",
        'a localization script without options' => '<script id="pys-js-extra">window.trackingFixture();</script>',
    ] as $label => $page ) {
        expect_same( false, Integrations::pixelYourSiteVisitorData( $page ), 'Unparseable or absent output is not treated as visitor data: ' . $label );
    }

    // 出現某位訪客的資料時不寫入（乾淨請求不會發生，這是最後一道保險）。
    foreach ( [
        'a customer id' => pixel_options( [ 'user_id' => '17' ] ),
        'an integer customer id' => pixel_options( [ 'user_id' => 17 ] ),
        'a hashed email' => pixel_options( [ 'facebook' => [ 'advancedMatching' => [ 'em' => 'f1e2d3c4' ] ] ] ),
        'a phone list' => pixel_options( [ 'facebook' => [ 'advancedMatching' => [ 'ph' => [ '886912345678' ] ] ] ] ),
        'nested matching data' => pixel_options( [ 'facebook' => [ 'advancedMatching' => [ '123456789012345' => [ 'fn' => 'Ming' ] ] ] ] ),
        'another pixel with matching data' => pixel_options( [ 'pinterest' => [ 'advancedMatching' => [ 'ct' => 'taipei' ] ] ] ),
        'snake-case matching data' => pixel_options( [ 'tiktok' => [ 'advanced_matching' => [ 'country' => 'tw' ] ] ] ),
        'a non-empty matching scalar' => pixel_options( [ 'facebook' => [ 'advancedMatching' => 'em=f1e2' ] ] ),
        'visitor email data' => pixel_options( [ 'tracking_analytics' => [ 'userData' => [ 'emails' => [ 'buyer@example.test' ] ] ] ] ),
        'visitor address data' => pixel_options( [ 'tracking_analytics' => [ 'userData' => [ 'addresses' => [ [ 'city' => 'Taipei' ] ] ] ] ] ),
        'a WooCommerce purchase' => pixel_options( [ 'staticEvents' => [ 'facebook' => [ 'woo_purchase' => [ [ 'name' => 'Purchase' ] ] ] ] ] ),
        'an EDD purchase' => pixel_options( [ 'staticEvents' => [ 'ga' => [ 'edd_purchase' => [ [ 'name' => 'purchase' ] ] ] ] ] ),
    ] as $label => $options ) {
        $page = fixture_page( pixel_markup( $options ) );
        expect_same( true, Integrations::pixelYourSiteVisitorData( $page ), 'Detect ' . $label );
        expect_same( false, Integrations::cacheableHtml( $page ), 'cacheableHtml refuses ' . $label );
    }
    foreach ( [
        'a late event payload' => fixture_page( pixel_markup( pixel_options() ) . '<script id="pys_late_event">window.pysLateEvent = {};</script>' ),
        'a late event without options' => "<script ID='pys_late_event'>window.trackingFixture();</script>",
    ] as $label => $page ) {
        expect_same( true, Integrations::pixelYourSiteVisitorData( $page ), 'Detect ' . $label );
    }

    $now = 1800000000;
    $base = [ 'Content-Type: text/html; charset=UTF-8', 'X-Frame-Options: SAMEORIGIN' ];

    // 先快取：回應 cookie 一律不存入共用副本，只有代表這次渲染已個人化的 cookie 才讓回應不寫入。
    $state = [ 'wordpress_logged_in_', 'woocommerce_items_in_cart', 'fixture_private_' ];
    $plain = fixture_page( '<p>Shared page</p>' );
    $shareable = static fn ( array $headers, string $html = '', array $server = [] ): ?array =>
        Integrations::shareableResponseHeaders( $headers, $html === '' ? $plain : $html, $state, $now, $server );
    expect_same( $base, $shareable( [ $base[0], 'Set-Cookie: PHPSESSID=abc123; path=/; HttpOnly', $base[1] ] ), 'A new PHP session cookie is left out of the shared copy' );
    expect_same( $base, $shareable( [ $base[0], 'Set-Cookie: ys_ec_session=0f0e0d0c0b0a09080706050403020100; path=/', $base[1] ] ), 'An unrelated session identity is left out' );
    expect_same( $base, $shareable( [ $base[0], 'Set-Cookie: woocommerce_items_in_cart=deleted; Max-Age=0; path=/', $base[1] ] ), 'Deleting a state cookie is harmless' );
    expect_same( null, $shareable( [ 'Set-Cookie: woocommerce_items_in_cart=1; path=/' ] ), 'A cart with items makes the render personal' );
    expect_same( null, $shareable( [ 'Set-Cookie: wordpress_logged_in_abc=user; path=/' ] ), 'A login cookie makes the render personal' );
    expect_same( null, $shareable( [ 'Set-Cookie: fixture_private_flag=1; path=/' ] ), 'Configured cookie exclusions make the render personal' );
    $reflected = fixture_page( '<input type="hidden" name="visitor" value="9f8e7d6c5b4a39281706">' );
    expect_same( null, $shareable( [ 'Set-Cookie: fixture_visitor=9f8e7d6c5b4a39281706; path=/' ], $reflected ), 'A cookie value printed in the page makes it personal' );
    expect_same( null, $shareable( [ 'Set-Cookie: fixture_visitor=9f8e7d6c5b4a%3D39281706; path=/' ], fixture_page( '<p>9f8e7d6c5b4a=39281706</p>' ) ), 'Encoded cookie values are matched after decoding' );
    expect_same( [], $shareable( [ 'Set-Cookie: fixture_flag=yes; path=/' ], fixture_page( '<p>yes</p>' ) ), 'Short values are too common to count as a visitor identifier' );
    expect_same( null, $shareable( [ 'Set-Cookie: member_email=jo%40ex.co; path=/' ], fixture_page( '<p>Signed up as jo@ex.co</p>' ) ), 'A short email cookie printed in the page makes it personal' );
    expect_same( null, $shareable( [ 'Set-Cookie: fixture_visitor=9f8e7d6c5b4a%26x%3D1; path=/' ], fixture_page( '<p>9f8e7d6c5b4a&amp;x=1</p>' ) ), 'An HTML-escaped cookie value printed in the page makes it personal' );
    expect_same( null, $shareable( [ 'Set-Cookie: no-value' ] ), 'Malformed cookie headers are not shared' );
    expect_same( null, $shareable( [ 'Content-Type: text/html', 42 ] ), 'Malformed header lists are not shared' );

    // 先快取：表單、登入視窗與訪客 nonce 照常快取，只有某位訪客的資料才不共用。
    $wpforms = fixture_page( '<form id="wpforms-form-6" class="wpforms-validate wpforms-form" data-formid="6" method="post" data-token="53a4719a6f6b748701a53cebbac09451" data-token-time="1795843668">'
        . '<input type="hidden" name="wpforms[id]" value="6"><input type="hidden" name="url_referer" value=""></form>' );
    expect_same( true, Integrations::shareableHtml( $wpforms ), 'A WPForms form with its time-based token is shared' );
    expect_same( true, Integrations::shareableHtml( fixture_page( '<form class="frm-fluent-form"><input type="hidden" name="_fluentform_3_fluentformnonce" value="a1b2c3d4e5"></form>' ) ), 'A guest nonce is the same for every visitor' );
    expect_same( true, Integrations::shareableHtml( fixture_page( '<template id="ct-account-modal-template"><form id="loginform"><input type="hidden" name="woocommerce-login-nonce" value="a1b2c3"></form></template>' ) ), 'A login modal with guest nonces is shared' );
    expect_same( false, Integrations::shareableHtml( fixture_page( '<script>var ysEc = {"guestToken":"abc123"};</script>' ) ), 'A YS CART guest token belongs to one visitor' );
    expect_same( false, Integrations::shareableHtml( fixture_page( pixel_markup( pixel_options( [ 'user_id' => '17' ] ) ) ) ), 'PixelYourSite customer data belongs to one visitor' );
    $jetForm = '<form class="jet-form-builder"><input type="hidden" name="_jet_engine_booking_form_id" value="9"><input type="hidden" name="_wpnonce" value="a1b2c3">';
    expect_same( true, Integrations::shareableHtml( fixture_page( $jetForm . '</form>' ) ), 'A JetFormBuilder form without CSRF protection is shared' );
    expect_same( false, Integrations::shareableHtml( fixture_page( $jetForm . '<input type="hidden" name="_jfb_csrf_token" value="7c1e"></form>' ) ), 'A JetFormBuilder CSRF token is bound to the visitor who loaded the page' );

    // 頁面印出這次請求帶來的訪客身分（分析 cookie、IP、PHP session 裡的值）時不共用，例如表單的智慧標籤。
    $identity = static fn ( string $body, array $cookies = [], array $server = [], array $session = [] ): bool =>
        Integrations::printsRequestIdentity( fixture_page( $body ), $cookies, $server, $session );
    $ga = [ '_ga' => 'GA1.1.111111111.1700000000' ];
    expect_same( true, $identity( '<input type="hidden" name="ga" value="GA1.1.111111111.1700000000">', $ga ), 'An analytics cookie printed by a form is that visitor\'s identity' );
    expect_same( false, $identity( '<p>No visitor values</p>', $ga ), 'Analytics cookies that are not printed do not matter' );
    expect_same( false, $identity( '<script>var external_id = "0123456789abcdef0123";</script>', [ 'pbid' => '0123456789abcdef0123' ] ), 'PixelYourSite swaps its browser id on the client, so it is not a shared identity' );
    // WooCommerce「地理位置（支援頁面快取）」的所在地雜湊就是網址 ?v= 的值：商店頁的排序表單、語言切換連結會印出它，那是這一份副本的鍵。
    expect_same( false, $identity( '<form class="woocommerce-ordering" method="get"><input type="hidden" name="v" value="84de8e2b14bb"></form>', [ 'woocommerce_geo_hash' => '84de8e2b14bb' ] ),
        'The WooCommerce location hash printed from the address is not a visitor identity' );
    expect_same( true, $identity( '<p>fb.1.1700&amp;click=x1y2z3</p>', [ '_fbc' => 'fb.1.1700&click=x1y2z3' ] ), 'Escaped cookie values are matched too' );
    expect_same( true, $identity( '<input type="hidden" name="ip" value="198.51.100.23">', [], [ 'HTTP_CF_CONNECTING_IP' => '198.51.100.23' ] ), 'A client IP printed in the page is that visitor\'s identity' );
    expect_same( true, $identity( '<script>var visitor = {"ip":"198.51.100.23"};</script>', [], [ 'HTTP_X_FORWARDED_FOR' => '198.51.100.23, 10.0.0.1' ] ), 'The first forwarded address counts' );
    expect_same( false, $identity( '<p>Release 198.51.100.230 notes</p>', [], [ 'REMOTE_ADDR' => '198.51.100.23' ] ), 'An address inside other text is not a match' );
    expect_same( false, $identity( '<input value="127.0.0.1">', [], [ 'REMOTE_ADDR' => '127.0.0.1' ] ), 'A loopback proxy address is not a visitor identity' );
    // 沒有加引號的 IP（例如印在段落或表格裡）也算；前後接著數字或另一段位址時不算，句尾的句點可以。
    expect_same( true, $identity( '<p>Your IP: 198.51.100.23</p>', [], [ 'REMOTE_ADDR' => '198.51.100.23' ] ), 'A client IP printed as page text is that visitor\'s identity' );
    expect_same( true, $identity( '<p>Connected from 198.51.100.23.</p>', [], [ 'REMOTE_ADDR' => '198.51.100.23' ] ), 'A sentence-ending period still ends the address' );
    expect_same( true, $identity( '<td>2606:4700:4700::1111</td>', [], [ 'HTTP_CF_CONNECTING_IP' => '2606:4700:4700::1111' ] ), 'An IPv6 client address printed as text is an identity' );
    expect_same( true, $identity( '<td>2606:4700:4700::AB01</td>', [], [ 'HTTP_CF_CONNECTING_IP' => '2606:4700:4700::ab01' ] ), 'An IPv6 client address is an identity in capital letters too' );
    expect_same( false, $identity( '<p>Version 1.198.51.100.23 notes</p>', [], [ 'REMOTE_ADDR' => '198.51.100.23' ] ), 'An address inside a longer dotted number is not a match' );
    expect_same( false, $identity( '<p>2606:4700:4700::11112</p>', [], [ 'REMOTE_ADDR' => '2606:4700:4700::1111' ] ), 'An IPv6 address inside a longer one is not a match' );
    // 私有與保留位址是代理或內部網路的位址，不是訪客身分：介紹路由器設定的文章印出 192.168.1.1 仍照常快取。
    expect_same( false, $identity( '<p>Open 192.168.1.1 in the browser</p>', [], [ 'REMOTE_ADDR' => '192.168.1.1' ] ), 'A private proxy address is not a visitor identity' );
    expect_same( false, $identity( '<p>Gateway 10.0.0.1</p>', [], [ 'HTTP_X_FORWARDED_FOR' => '10.0.0.1' ] ), 'A private forwarded address is not a visitor identity' );
    expect_same( [ false, true ], [ $identity( '<p>172.20.0.5</p>', [], [ 'REMOTE_ADDR' => '172.20.0.5' ] ), $identity( '<p>172.32.0.1</p>', [], [ 'REMOTE_ADDR' => '172.32.0.1' ] ) ],
        'Only 172.16.0.0/12 is private' );
    expect_same( [ false, false, false ], [ $identity( '<p>fe80::1</p>', [], [ 'REMOTE_ADDR' => 'fe80::1' ] ), $identity( '<p>fd12:3456::1</p>', [], [ 'REMOTE_ADDR' => 'fd12:3456::1' ] ),
        $identity( '<p>169.254.10.2</p>', [], [ 'REMOTE_ADDR' => '169.254.10.2' ] ) ], 'Link-local and unique local addresses are not visitor identities' );
    // 雙協定堆疊的伺服器把 IPv4 訪客寫成 ::ffff:198.51.100.23；PHP 8.3.16、8.4.3 起把這種位址算成「保留位址」，仍要辨識成訪客。
    expect_same( true, $identity( '<input type="hidden" name="ip" value="::ffff:198.51.100.23">', [], [ 'REMOTE_ADDR' => '::ffff:198.51.100.23' ] ), 'An IPv4-mapped client address printed as is is an identity' );
    expect_same( true, $identity( '<p>198.51.100.23</p>', [], [ 'REMOTE_ADDR' => '::FFFF:198.51.100.23' ] ), 'An IPv4-mapped client address printed as plain IPv4 is an identity' );
    expect_same( false, $identity( '<p>10.0.0.7</p>', [], [ 'REMOTE_ADDR' => '::ffff:10.0.0.7' ] ), 'An IPv4-mapped private address is still private' );
    // Cloudflare Pseudo IPv4「覆寫標頭」把 IPv6 訪客改寫成 240.0.0.0/4 的位址，每位訪客不同。
    expect_same( true, $identity( '<input type="hidden" name="ip" value="240.16.88.3">', [], [ 'HTTP_CF_CONNECTING_IP' => '240.16.88.3' ] ), 'A Cloudflare pseudo IPv4 address is that visitor\'s identity' );
    // 電子郵件再短也是個人資料；其他少於 12 個字元的值太常見，不視為訪客身分。
    expect_same( true, $identity( '<p>Hi a@b.co</p>', [], [], [ 'contact' => [ 'email' => 'a@b.co' ] ] ), 'A short email address kept in the session is an identity' );
    expect_same( true, $identity( '<input type="email" value="amy@x.tw">', [ 'newsletter' => rawurlencode( 'amy@x.tw' ) ] ), 'A short email cookie printed in the page is an identity' );
    expect_same( false, $identity( '<p>Write to us at hello@store.example.test</p>', [], [], [ 'step' => 'cart' ] ), 'Short session values that are not email addresses are ignored' );
    expect_same( true, $identity( '<input type="hidden" name="csrf" value="a8f3c2e9d1b7465f">', [], [], [ 'plugin' => [ 'csrf' => 'a8f3c2e9d1b7465f' ] ] ), 'A token kept in the PHP session and printed in the page belongs to one visitor' );
    expect_same( false, $identity( '<a href="https://store.example.test/landing/">Landing</a>', [], [], [ 'landing' => 'https://store.example.test/landing/' ] ), 'Session URLs are page addresses, not identities' );
    expect_same( false, $identity( '<p>Shared page</p>', [], [], [ 'csrf' => 'a8f3c2e9d1b7465f' ] ), 'Session values that are not printed do not matter' );
    // 外掛常把目前這一頁的網址記進 cookie（流量來源、登入後要回到的頁面），而每一頁都印著自己的網址（canonical、選單、隱藏欄位）：這個值每位
    // 訪客都一樣，不是訪客身分。別的頁面的網址是這位訪客去過的地方，印在哪裡都算。
    $address = 'https://store.example.test/product-category/soap/';
    $own = [ 'HTTP_HOST' => 'store.example.test', 'REQUEST_URI' => '/product-category/soap/?utm_source=fb' ];
    $printed = '<link rel="canonical" href="' . $address . '"><input type="hidden" name="landing" value="' . $address . '">';
    foreach ( [ 'as is' => $address, 'encoded' => rawurlencode( $address ), 'without the last slash' => rtrim( $address, '/' ) ] as $label => $value ) {
        expect_same( [ false, [] ], [ $identity( $printed, [ 'fixture_last' => $value ], $own ), $shareable( [ 'Set-Cookie: fixture_last=' . $value . '; path=/' ], fixture_page( $printed ), $own ) ],
            'The address of the page itself (' . $label . ') is the same for every visitor' );
    }
    $chinese = 'https://store.example.test/%e8%82%a5%e7%9a%82/';
    expect_same( false, $identity( '<link rel="canonical" href="' . $chinese . '">', [ 'fixture_last' => $chinese ], [ 'HTTP_HOST' => 'store.example.test', 'REQUEST_URI' => '/%E8%82%A5%E7%9A%82/' ] ),
        'Browsers and WordPress write the percent-encoding of the same address in different cases' );
    foreach ( [ 'a link' => '<a href="' . $address . '">Back</a>', 'a field' => '<input type="hidden" name="back" value="' . $address . '">', 'a text area' => '<textarea>From ' . $address . '</textarea>',
        'a script' => '<script>var back = {"url":"https:\/\/store.example.test\/product-category\/soap\/"};</script>', 'a longer address' => '<a href="' . $address . '?login=ok">Back</a>' ] as $label => $body ) {
        foreach ( [ 'on another page' => [ 'REQUEST_URI' => '/contact/' ] + $own, 'without the address of the request' => [] ] as $where => $server ) {
            expect_same( [ true, null ], [ $identity( $body, [ 'fixture_last' => $address ], $server ), $shareable( [ 'Set-Cookie: fixture_last=' . rawurlencode( $address ) . '; path=/' ], fixture_page( $body ), $server ) ],
                'An address printed in ' . $label . ' ' . $where . ' tells where that visitor was' );
        }
    }
    foreach ( [ 'a query string' => $address . '?key=9f8e7d6c5b4a', 'a fragment' => $address . '#9f8e7d6c5b4a', 'credentials' => 'https://jo:secret@store.example.test/product-category/soap/',
        'another host' => 'https://en.store.example.test/product-category/soap/', 'another port' => 'https://store.example.test:8443/product-category/soap/' ] as $label => $value ) {
        expect_same( [ true, null ], [ $identity( '<a href="' . $value . '">Continue</a>', [ 'fixture_last' => $value ], $own ),
            $shareable( [ 'Set-Cookie: fixture_last=' . rawurlencode( $value ) . '; path=/' ], fixture_page( '<a href="' . $value . '">Continue</a>' ), $own ) ], 'The path of the page itself with ' . $label . ' can carry a visitor identity' );
    }

    echo "Early writer guard checks passed.\n";

    if ( ! function_exists( 'curl_init' ) || ! function_exists( 'proc_open' ) ) {
        echo "Early writer HTTP checks skipped (curl or proc_open unavailable).\n";
        exit( 0 );
    }

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-early-writer-' . bin2hex( random_bytes( 6 ) );
    mkdir( $root . '/public/wp-content', 0700, true );
    mkdir( $root . '/storage', 0700 );
    file_put_contents( $root . '/db.json', json_encode( [ 'generation' => '1', 'settings' => json_encode( [
        'enabled' => true, 'early' => true, 'auto_detect' => false, 'auto_purge' => true, 'ttl_seconds' => 36000, 'serve_ys_cart_visitors' => true,
        'exclude_paths' => "/private-page/\n/全部商品/*", 'public_cf7_paths' => '/contact/', 'providers' => [], 'assets' => [], 'cache_query_params' => "color\nBad Name\nv\nrev",
        'ttl_paths' => "/清潔用品/* 60",
    ] ) ] ) );
    $probe = stream_socket_server( 'tcp://127.0.0.1:0' );
    $address = stream_socket_get_name( $probe, false );
    fclose( $probe );
    $log = $root . '/server.log';
    // 與正式站相同，PHP 警告（例如超過 max_input_vars）寫進記錄、不印進回應。
    // 先等前面的伺服器接受連線才開始測；另一個 php.ini 設定的伺服器共用同一個儲存區。
    $start = static function ( string $address, array $options = [] ) use ( $root, $log ) {
        $server = proc_open( [ PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'display_startup_errors=0', ...$options, '-S', $address, __FILE__ ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $log, 'a' ], 2 => [ 'file', $log, 'a' ] ],
            $pipes, $root . '/public', array_merge( getenv(), [ 'YS_EARLY_WRITER_ROOT' => $root ] ) );
        $ready = false;
        for ( $i = 0; $i < 50 && ! $ready; $i++ ) {
            usleep( 100000 );
            $socket = @stream_socket_client( 'tcp://' . $address, $errno, $error, 0.2 );
            if ( $socket ) {
                fclose( $socket );
                $ready = true;
            }
        }
        expect_same( true, $ready, 'Start the PHP built-in server' );
        return $server;
    };
    $servers = [];
    // 更新外掛後的兩秒內，OPcache 可能還留著舊版的 YSCacheEarlyRequest，它沒有 VIEWED_COOKIES：新的 YSCache 照常執行，不動這些 cookie。
    file_put_contents( $root . '/mixed.php', '<?php namespace YangSheep\Cache; define( "ABSPATH", __DIR__ ); class YSCacheEarlyRequest {} require $argv[1];
        $_COOKIE = [ "woocommerce_recently_viewed" => "12" ]; YSCache::hideViewed(); YSCache::showViewed(); echo json_encode( $_COOKIE );' );
    $mixed = proc_open( [ PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', $root . '/mixed.php', dirname( __DIR__ ) . '/src/autoload.php' ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'redirect', 1 ] ], $pipes );
    expect_same( '{"woocommerce_recently_viewed":"12"}', stream_get_contents( $pipes[1] ), 'The new writer together with the request class of the previous version' );
    proc_close( $mixed );
    // PHP 的每個行程保留最近 4,096 個編譯過的正則表達式。每位訪客的清單、位址與廣告參數都不同，組進表達式的話，那些編譯結果會讓每個行程多佔上百 MB：
    // 頁面沒有印出這位訪客的值時，不論是誰，用的都是同一組表達式。
    file_put_contents( $root . '/patterns.php', '<?php namespace YangSheep\Cache; define( "ABSPATH", __DIR__ );
        function preg_match( $pattern, $subject, &$matches = null, $flags = 0, $offset = 0 ) { $GLOBALS["patterns"][] = $pattern; return \preg_match( $pattern, $subject, $matches, $flags, $offset ); }
        require $argv[1]; $printed = new \ReflectionMethod( YSCache::class, "printsViewed" );
        $page = "<input name=\"fbclid\" value=\"\"><p data-id=\"812\">812 813 814 912 913 914 198.51.100.7 2001:db8::7</p>"; $used = [];
        foreach ( [ [ "812|813|815", "198.51.100.8", "2001:db8::8", "IwAR0first-visitor" ], [ "912|913|915", "203.0.113.19", "2001:DB8::19", "IwAR0second-visitor" ] ] as [ $list, $ip, $ip6, $click ] ) {
            $GLOBALS["patterns"] = []; $_COOKIE = [ "woocommerce_recently_viewed" => $list ]; YSCache::hideViewed();
            $answers[] = [ $printed->invoke( null, $page ), YSCacheIntegrations::printsRequestIdentity( $page, [], [ "REMOTE_ADDR" => $ip, "HTTP_X_FORWARDED_FOR" => $ip6 ], [] ), YSCacheIntegrations::printsStrippedQuery( $page, "fbclid=" . $click ) ];
            $patterns = array_unique( $GLOBALS["patterns"] ); sort( $patterns ); $used[] = $patterns;
            foreach ( [ "viewed", "viewedLists" ] as $property ) { ( new \ReflectionProperty( YSCache::class, $property ) )->setValue( null, [] ); }
        }
        $_COOKIE = [ "woocommerce_recently_viewed" => "16|15|1500" ]; YSCache::hideViewed(); $wrong = [];
        foreach ( [ true => [ "16,15,1500", "1500|15|16", "[16, 15, 1500]", "[\"16\",\"15\",\"1500\"]", "&#039;16&#039;,&#039;15&#039;,&#039;1500&#039;", "&#x27;16&#x27;, &#x27;15&#x27;, &#x27;1500&#x27;", "&quot;16&quot;, &quot;15&quot;, &quot;1500&quot;",
            "[\\u002216\\u0022,\\u002215\\u0022,\\u00221500\\u0022]", "?ids=16%2C15%2c1500", "?ids=%5B%2216%22%2C%2215%22%2C%221500%22%5D", "?next=%2Fshop%3Fids%3D16%257C15%257C1500", "?next=%252522ids%25252216%25252C15%25252C1500",
            "16,17,16%AB%AB,15 16-15-1500", "116,15,1500 16,15,1500", "16%AB%AB%AB%AB%AB%AB%AB%AB%AB%AB,15,1500 16,15,1500", "16----------------15,1500" ],
            false => [ "116,15,1500", "16,15,15000", "16,15,150", "16,150,1500", "15,16,1500", "16,&#8211;1,15,1500", "16,&#15;,1500", "16,15", "16-----------------15,1500", "%216,15,1500", "" ] ] as $expected => $pages ) {
            foreach ( $pages as $printedPage ) { foreach ( [ $printedPage, "<p>7 " . $printedPage . " 7</p>" ] as $html ) { if ( $printed->invoke( null, $html ) !== (bool) $expected ) { $wrong[] = [ (bool) $expected, $html ]; } } }
        }
        // WooCommerce 最多記 15 件。更長的清單只比前 16 件：頁面有一長串相同的數字（圖表的資料）、cookie 也是很長一串時，才不會每個位置都比到底。
        $long = range( 101, 120 ); $lists = new \ReflectionProperty( YSCache::class, "viewedLists" ); $lists->setValue( null, [ implode( "|", $long ) ] );
        foreach ( [ 20, 16, 15 ] as $count ) { $part = array_slice( $long, 0, $count ); $capped[] = [ $printed->invoke( null, implode( ",", $part ) . " 999 116 117" ), $printed->invoke( null, "101 " . implode( ", ", array_reverse( $part ) ) . " 116" ) ]; }
        // 清單是訪客送來的，可以刻意排得讓頁面上的每個數字都比到底：比太多次就不再比，這一頁不存。數字多的正常頁面照樣比完。
        foreach ( [ [ "1|2|3", "2 3 ", "1 " ], [ "1|1|1|1|1|1|1|1|1|1|1|1|1|1|1|2", "2 9 ", "1 " ], [ "1|2|3", "2 3 ", "11" ] ] as [ $list, $start, $numbers ] ) {
            $lists->setValue( null, [ $list ] ); $GLOBALS["patterns"] = [];
            $many[] = [ $printed->invoke( null, $start . str_repeat( $numbers, 300000 ) ), count( $GLOBALS["patterns"] ) < 50010, $printed->invoke( null, $start . str_repeat( $numbers, 1000 ) ) ];
        }
        // 拿掉的清單和其他 cookie 一起比對；cookie 的名稱剛好是數字時也不能漏。
        $lists->setValue( null, [ "16|15|14|13|12", "99|98|97|96|95" ] ); $_COOKIE = [ "0" => "member-7781-anna", "1" => "member-7782-anna" ]; $cookies = ( new \ReflectionMethod( YSCache::class, "requestCookies" ) )->invoke( null );
        foreach ( [ "member-7781-anna", "member-7782-anna", "16|15|14|13|12", "99|98|97|96|95", "member-7783-anna" ] as $value ) { $named[] = YSCacheIntegrations::printsRequestIdentity( "<p>" . $value . "</p>", $cookies, [], [] ); }
        echo json_encode( [ $answers, array_values( array_diff( $used[0], $used[1] ) ), array_values( array_diff( $used[1], $used[0] ) ), $wrong, $capped, $named, $many ] );' );
    $patterns = proc_open( [ PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', $root . '/patterns.php', dirname( __DIR__ ) . '/src/autoload.php' ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'redirect', 1 ] ], $pipes );
    expect_same( '[[[false,false,false],[false,false,false]],[],[],[],[[true,true],[true,true],[false,false]],[true,true,true,true,false],[[true,true,false],[true,true,false],[true,true,false]]]', stream_get_contents( $pipes[1] ),
        'No pattern is made for a single visitor, and a list of numbers is found in any notation' );
    proc_close( $patterns );

    $fetch = static function ( string $path, array $extra = [], bool $head = false, ?string $server = null ) use ( $address ): array {
        $curl = curl_init( 'http://' . ( $server ?? $address ) . $path );
        curl_setopt_array( $curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_NOBODY => $head,
            CURLOPT_ENCODING => '',
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => array_merge( [ 'Host: ' . FIXTURE_HOST, 'User-Agent: ' . FIXTURE_DESKTOP,
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8' ], $extra ),
        ] );
        $response = (string) curl_exec( $curl );
        $status = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
        $size = (int) curl_getinfo( $curl, CURLINFO_HEADER_SIZE );
        $headers = [];
        foreach ( explode( "\r\n", substr( $response, 0, $size ) ) as $line ) {
            if ( str_contains( $line, ':' ) ) {
                [ $name, $value ] = explode( ':', $line, 2 );
                $headers[ strtolower( trim( $name ) ) ][] = trim( $value );
            }
        }
        return [ 'status' => $status, 'headers' => $headers, 'body' => substr( $response, $size ) ];
    };
    $header = static fn ( array $response, string $name ): string => implode( ', ', $response['headers'][ $name ] ?? [] );
    $stored = static function ( string $path, string $variant = 'd', string $query = '' ) use ( $fetch ): ?array {
        return json_decode( $fetch( '/__inspect/?' . http_build_query( [ 'path' => $path, 'variant' => $variant, 'query' => $query ] ) )['body'], true );
    };
    $bypassed = static function ( array $response, string $label ) use ( $header ): void {
        expect_same( 'BYPASS', $header( $response, 'x-ys-cache' ), $label . ' is not written' );
        expect_same( true, str_contains( $header( $response, 'cache-control' ), 'no-store' ), $label . ' keeps no-store' );
    };

    try {
        $servers[] = $start( $address );
        expect_same( [ 'synced' => true ], json_decode( $fetch( '/__setup/' )['body'], true ), 'Attach the early reader' );
        // 清除（含接上讀取器時的新世代）之後，同一秒內開始的請求可能讀到清除前的設定，寫入端會拒絕；等到下一秒再測寫入。
        $nextSecond = static function (): void {
            $now = microtime( true );
            usleep( (int) ( ( floor( $now ) + 1 - $now ) * 1000000 ) + 20000 );
        };
        $nextSecond();

        // 乾淨請求：MISS 時寫入，下一次由早期讀取器直接送出。
        $miss = $fetch( '/clean/' );
        expect_same( 200, $miss['status'], 'Render the first request in WordPress' );
        expect_same( 'MISS', $header( $miss, 'x-ys-cache' ), 'A clean request is an early cache candidate' );
        expect_same( 'miss', $header( $miss, 'x-ys-cache-early' ), 'The reader reported the missing entry' );
        expect_same( 1, preg_match( '~\Aprivate, no-cache, must-revalidate, ys-cache-hold="[0-9a-f]{16}"\z~', $header( $miss, 'cache-control' ) ), 'The candidate keeps bfcache with the hold header' );
        expect_same( 'yes', $header( $miss, 'x-fixture-pys-skip-session' ), 'PixelYourSite does not start a session for a shared render' );
        $entry = $stored( '/clean/' );
        expect_same( true, is_array( $entry ) && $entry['ttl'] === 36000, 'Store the page with the configured lifetime' );
        // 直接輸入中文的規則：「全」（E5 85 A8）、「清」（E6 B8 85）這類含 0x85 位元組的字不會把一條規則切成兩段。
        $cjkExcluded = '/%e5%85%a8%e9%83%a8%e5%95%86%e5%93%81/soap/';
        $bypassed( $fetch( $cjkExcluded ), 'A page under a Chinese exclusion rule' );
        expect_same( null, $stored( $cjkExcluded ), 'A page under a Chinese exclusion rule is not stored' );
        $seenLog = (string) @file_get_contents( $root . '/seen.log' );
        expect_same( [ true, false ], [ str_contains( $seenLog, "/clean/\n" ), str_contains( $seenLog, '%e5%85%a8' ) ],
            'Tell preload about a stored visitor render, but not about a page that was not stored' );
        $cjkShort = '/%e6%b8%85%e6%bd%94%e7%94%a8%e5%93%81/';
        expect_same( 'MISS', $header( $fetch( $cjkShort ), 'x-ys-cache' ), 'A page under a Chinese shorter-lifetime rule renders as a candidate' );
        $cjkEntry = $stored( $cjkShort );
        expect_same( true, is_array( $cjkEntry ) && $cjkEntry['ttl'] === 60, 'A Chinese shorter-lifetime rule applies' );
        expect_same( [ 'Content-Type: text/html; charset=UTF-8', 'Strict-Transport-Security: max-age=63072000', 'X-Frame-Options: SAMEORIGIN' ], $entry['headers'], 'Store only the replayable public headers' );
        $hit = $fetch( '/clean/' );
        expect_same( 'HIT', $header( $hit, 'x-ys-cache' ), 'Serve the second request before WordPress' );
        expect_same( 'early', $header( $hit, 'x-ys-cache-engine' ), 'The early reader served the hit' );
        expect_same( 'private, no-cache', $header( $hit, 'cache-control' ), 'Hits revalidate without no-store' );
        expect_same( 'max-age=63072000', $header( $hit, 'strict-transport-security' ), 'Replay HSTS' );
        expect_same( 'SAMEORIGIN', $header( $hit, 'x-frame-options' ), 'Replay frame options' );
        expect_same( $miss['body'], $hit['body'], 'The hit body equals the rendered page' );
        expect_same( 304, $fetch( '/clean/', [ 'If-None-Match: ' . $header( $hit, 'etag' ) ] )['status'], 'Conditional reloads are answered early' );
        expect_same( 'HIT', $header( $fetch( '/clean/?utm_source=newsletter&fbclid=abc' ), 'x-ys-cache' ), 'Tracking parameters share the clean entry' );

        // 帶追蹤參數的著陸頁未命中：讀取器拿掉參數後交給 WordPress，渲染結果存成乾淨網址的副本（先快取，不因 utm 而不寫入）。
        $landing = $fetch( '/ad-landing/?utm_source=fb&utm_campaign=spring&fbclid=IwAR0abcdefghijklmnop' );
        expect_same( [ 'MISS', 'miss' ], [ $header( $landing, 'x-ys-cache' ), $header( $landing, 'x-ys-cache-early' ) ], 'A tracked landing renders as a candidate' );
        expect_same( true, str_contains( $landing['body'], '/ad-landing/ []' ), 'WordPress renders the clean URL without the tracking parameters' );
        $landingEntry = $stored( '/ad-landing/' );
        expect_same( true, is_array( $landingEntry ) && str_contains( $landingEntry['html'], '/ad-landing/ []' ) && ! str_contains( $landingEntry['html'], 'IwAR0' ), 'Store the clean render under the clean URL' );
        expect_same( 'HIT', $header( $fetch( '/ad-landing/' ), 'x-ys-cache' ), 'The clean URL hits the entry written from ad traffic' );
        expect_same( 'HIT', $header( $fetch( '/ad-landing/?gclid=Cj0KCQiA' ), 'x-ys-cache' ), 'Other ad traffic hits the same entry' );
        // YS CART 記訂單來源：產生快取頁的訪客從廣告來時，它看得到拿掉的參數；頁面看不到，照樣存成乾淨網址的副本。
        $source = $fetch( '/ad-landing-source/?utm_source=fb&gclid=Test-Click_123' );
        expect_same( [ 'MISS', 'utm_source=fb&gclid=Test-Click_123', true ],
            [ $header( $source, 'x-ys-cache' ), rawurldecode( $header( $source, 'x-fixture-source' ) ), str_contains( $source['body'], '/ad-landing-source/ []' ) ], 'YS CART sees the campaign that the page does not' );
        expect_same( true, is_array( $stored( '/ad-landing-source/' ) ), 'The page is stored although YS CART noted the source in a cookie' );
        expect_same( [ 'MISS', '' ], [ $header( $plain = $fetch( '/ad-landing-source-plain/' ), 'x-ys-cache' ), rawurldecode( $header( $plain, 'x-fixture-source' ) ) ], 'Without a campaign YS CART sees the plain request' );
        // 不會寫入的請求不拿掉追蹤參數：排除路徑、公開表單路徑、帶寫入端不接受的 cookie（表單照常讀到 utm）。
        $excludedLanding = $fetch( '/private-page/?utm_source=newsletter' );
        expect_same( [ 'BYPASS', true ], [ $header( $excludedLanding, 'x-ys-cache' ), str_contains( $excludedLanding['body'], 'utm_source' ) ], 'An excluded path keeps its tracking parameters' );
        $consentLanding = $fetch( '/ad-landing-consent/?utm_source=newsletter', [ 'Cookie: cookieyes-consent=consent:yes' ] );
        expect_same( [ 'BYPASS', true ], [ $header( $consentLanding, 'x-ys-cache' ), str_contains( $consentLanding['body'], 'utm_source' ) ], 'A visitor the writer refuses keeps the tracking parameters' );
        expect_same( 'MISS', $header( $fetch( '/ad-landing-consent/?utm_source=newsletter', [ 'Cookie: _ga=GA1.1.1' ] ), 'x-ys-cache' ), 'A visitor with analytics cookies is stripped and cached' );
        // 帶 PHP session cookie、渲染時沒有開啟 session 的訪客：一樣拿掉追蹤參數並寫入（與 WP Rocket 相同）。
        $sessionLanding = $fetch( '/ad-landing-session/?utm_source=newsletter', [ 'Cookie: PHPSESSID=visitor' ] );
        expect_same( [ 'MISS', false ], [ $header( $sessionLanding, 'x-ys-cache' ), str_contains( $sessionLanding['body'], 'utm_source' ) ], 'A PHP session visitor is stripped and cached' );
        expect_same( true, is_array( $stored( '/ad-landing-session/' ) ), 'The clean render of a PHP session visitor is stored' );
        // 頁面仍從別處印出這位訪客的追蹤值（wp-config.php 先存下原始網址）：不寫入；乾淨的渲染照常寫入。
        $bypassed( $fetch( '/raw-uri/?fbclid=IwAR0abcdefghijklmnop' ), 'A page that prints a stripped click id' );
        $bypassed( $fetch( '/raw-uri/?utm_source=fb' ), 'A page that prints a stripped tracking segment' );
        $bypassed( $fetch( '/raw-uri/?utm_id=42' ), 'A page that prints a short stripped segment' );
        expect_same( null, $stored( '/raw-uri/' ), 'A render that printed a stripped value is not stored' );
        expect_same( 'MISS', $header( $fetch( '/raw-uri/' ), 'x-ys-cache' ), 'A clean render of that page is a candidate' );
        expect_same( true, is_array( $stored( '/raw-uri/' ) ), 'The clean render of that page is stored' );
        // WordPress 轉址時補回拿掉的追蹤參數（例如補上結尾斜線），廣告歸因不會在轉址時遺失。
        $redirect = $fetch( '/redirect-canonical/?utm_source=fb&fbclid=IwAR0abc' );
        expect_same( [ 301, 'https://' . FIXTURE_HOST . '/redirect-target/?utm_source=fb&fbclid=IwAR0abc', 'yes' ],
            [ $redirect['status'], $header( $redirect, 'location' ), $header( $redirect, 'x-fixture-redirect-filter' ) ], 'Restore tracking parameters on same-site redirects' );
        expect_same( [ 'https://' . FIXTURE_HOST . '/redirect-target/', '' ], [ $header( $fetch( '/redirect-canonical/' ), 'location' ), $header( $fetch( '/redirect-canonical/' ), 'x-fixture-redirect-filter' ) ],
            'Leave redirects alone when nothing was stripped' );

        // 每一次寫入文章欄位都經過我們的掛鉤：只有「不要快取這個頁面」才載入後台的類別；那個類別還是舊版時，寫入照常完成。
        file_put_contents( $root . '/events.log', '' );
        foreach ( [ 'key=_price' => 'saved, class not loaded', 'key=_ys_cache_never_cache' => 'saved, class loaded',
            'key=_price&older=1' => 'saved, class loaded', 'key=_ys_cache_never_cache&older=1' => 'saved, class loaded' ] as $query => $answer ) {
            $written = $fetch( '/__post-meta/?' . $query );
            expect_same( [ 200, $answer ], [ $written['status'], $written['body'] ], 'Writing a post field: ' . $query );
        }
        expect_same( "marked 42\nmarked 42\n", (string) file_get_contents( $root . '/events.log' ), 'Only the current class acts on the flag, and only on the flag' );

        // 只差結尾斜線的網址（/slash-page 而不是 /slash-page/）：頁面存好之後問 WordPress 會不會從那裡轉到這一頁，會的話讀取器之後直接回 301。
        // 兩種固定網址（有或沒有結尾斜線）都一樣；WordPress 回傳的百分比編碼大小寫不影響。整個請求的工作都做完（done）才問。
        file_put_contents( $root . '/events.log', '' );
        foreach ( [ '/slash-page/' => '/slash-page', '/slash-none' => '/slash-none/', '/slash-%E8%82%A5%E7%9A%82/' => '/slash-%E8%82%A5%E7%9A%82' ] as $page => $typed ) {
            expect_same( 'MISS', $header( $fetch( $page ), 'x-ys-cache' ), 'Render ' . $page );
            $moved = $fetch( $typed . '?utm_source=fb' );
            expect_same( [ 301, 'https://' . FIXTURE_HOST . $page . '?utm_source=fb', 'HIT' ], [ $moved['status'], $header( $moved, 'location' ), $header( $moved, 'x-ys-cache' ) ],
                'The reader redirects the other slash: ' . $typed );
        }
        expect_same( "done /slash-page/\ncanonical https://" . FIXTURE_HOST . "/slash-page false\ndone /slash-none\ncanonical https://" . FIXTURE_HOST . "/slash-none/ false\ndone /slash-%E8%82%A5%E7%9A%82/\ncanonical https://" . FIXTURE_HOST . "/slash-%e8%82%a5%e7%9a%82 false\n",
            (string) file_get_contents( $root . '/events.log' ), 'Ask WordPress once per stored page, without redirecting, when everything else is done' );
        // 外掛的回呼是替真的要轉址的請求寫的，問的時候可能送出標頭、改狀態碼、改主查詢、印出文字、清空緩衝，甚至結束請求：都不能留在這
        // 一頁上，頁面照常產生、照常存下來。沒有回答會轉到這一頁的，那個網址照舊由 WordPress 回答。
        // Cache-Control 裡的 ys-cache-hold 每次不同。
        $caching = static fn ( array $response ): string => (string) preg_replace( '~ys-cache-hold="[0-9a-f]+"~', 'held', $header( $response, 'cache-control' ) );
        $ordinary = $caching( $fetch( '/slash-ordinary/' ) );
        expect_same( 'private, no-cache, must-revalidate, held', $ordinary, 'What a page that is stored normally says' );
        file_put_contents( $root . '/slash.log', '' );
        $answer = [ 'forbids' => 301, 'prints' => 301, 'keeps' => 301 ];
        foreach ( [ 'cancelled' => 'cancels the redirect', 'elsewhere' => 'redirects elsewhere', 'unhooked' => 'turned the redirect off', 'fails' => 'fails', 'reads' => 'reads the address of the request',
            'redirects' => 'redirects by itself while it is only asked', 'forbids' => 'sends headers', 'prints' => 'prints a text', 'keeps' => 'leaves a buffer that cannot be closed', 'missing' => 'turns the request into a 404', 'dies' => 'shows an error page',
            'ends' => 'sends a redirect and ends the request', 'empties' => 'empties the output buffers first' ] as $case => $label ) {
            $rendered = $fetch( '/slash-' . $case . '/' );
            expect_same( [ 200, 'MISS', '', $ordinary, 2, fixture_page( '<p>原始內容 found</p>' ) ], [ $rendered['status'], $header( $rendered, 'x-ys-cache' ), $header( $rendered, 'location' ), $caching( $rendered ),
                count( $rendered['headers']['link'] ?? [] ), $rendered['body'] ], 'Send the page as usual when a plugin ' . $label );
            $copy = $fetch( '/slash-' . $case . '/' );
            expect_same( [ 200, 'HIT', $rendered['body'] ], [ $copy['status'], $header( $copy, 'x-ys-cache' ), $copy['body'] ], 'The next visitor gets the same page when a plugin ' . $label );
            $asked = $fetch( '/slash-' . $case );
            expect_same( isset( $answer[ $case ] ) ? [ 301, 'HIT' ] : [ 200, 'MISS' ], [ $asked['status'], $header( $asked, 'x-ys-cache' ) ], 'The other slash when a plugin ' . $label );
        }
        // 問完之後，掛鉤的堆疊、主查詢、網址與錯誤處理都恢復原狀：排在更後面的工作還要用。例外：直接結束請求的回呼讓它們執行不到，
        // 關不掉的緩衝會留著。
        expect_same( [ '/slash-cancelled/', '/slash-elsewhere/', '/slash-unhooked/', '/slash-fails/', '/slash-reads/', '/slash-redirects/', '/slash-forbids/', '/slash-prints/', '/slash-missing/' ],
            array_values( array_filter( explode( "\n", str_replace( ' as before', '', (string) file_get_contents( $root . '/slash.log' ) ) ), static fn ( string $line ): bool => str_ends_with( $line, '/' ) ) ), 'Nothing of the question is left behind for what runs later' );
        // 樣板換掉主查詢（query_posts()）或已經送出標頭，也問得到這一頁自己的答案。
        file_put_contents( $root . '/events.log', '' );
        file_put_contents( $root . '/slash.log', '' );
        foreach ( [ 'queried' => 'replaces the main query', 'flushed' => 'sends the headers early' ] as $case => $label ) {
            expect_same( 'MISS', $header( $fetch( '/slash-' . $case . '/' ), 'x-ys-cache' ), 'Store the page of a template that ' . $label );
            expect_same( 301, $fetch( '/slash-' . $case )['status'], 'The reader redirects to the page of a template that ' . $label );
        }
        expect_same( [ "done /slash-queried/\ncanonical https://" . FIXTURE_HOST . "/slash-queried false\ndone /slash-flushed/\ncanonical https://" . FIXTURE_HOST . "/slash-flushed false\n", "/slash-queried/ as before\n/slash-flushed/ as before\n" ],
            [ (string) file_get_contents( $root . '/events.log' ), (string) file_get_contents( $root . '/slash.log' ) ], 'WordPress is asked about the query of the page, and the query of the template is put back' );

        // PHP-FPM：先把整頁送完再問，訪客不必等，回呼印出的東西也到不了他的頁面。
        file_put_contents( $root . '/events.log', '' );
        $fetch( '/slash-fastcgi/' );
        expect_same( "done /slash-fastcgi/\nfinished\ncanonical https://" . FIXTURE_HOST . "/slash-fastcgi false\n", (string) file_get_contents( $root . '/events.log' ), 'Send the whole page before asking' );
        // PHP 自己壓縮頁面（zlib.output_compression）、又沒有這種函式：壓縮層關不掉，先清空所有緩衝的回呼會一直試，所以不問。
        file_put_contents( $root . '/events.log', '' );
        $rendered = $fetch( '/slash-empties-compressed/', [ 'X-Fixture-Compress: 1' ] );
        expect_same( [ 'MISS', 'gzip', fixture_page( '<p>原始內容 found</p>' . str_repeat( ' long', 2000 ) ), "done /slash-empties-compressed/\n" ], [ $header( $rendered, 'x-ys-cache' ), $header( $rendered, 'content-encoding' ), $rendered['body'],
            (string) file_get_contents( $root . '/events.log' ) ], 'Do not ask while an output layer cannot be closed' );
        expect_same( [ 200, 'MISS' ], [ ( $asked = $fetch( '/slash-empties-compressed' ) )['status'], $header( $asked, 'x-ys-cache' ) ], 'WordPress keeps answering that address' );

        // 問過之後，網站自己的轉址照常送出。
        $late = $fetch( '/slash-late-redirect/' );
        expect_same( [ 302, 'https://' . FIXTURE_HOST . '/somewhere-else/' ], [ $late['status'], $header( $late, 'location' ) ], 'A template that redirects still can' );
        // 另外快取的參數、首頁：不問。
        file_put_contents( $root . '/events.log', '' );
        expect_same( [ 'MISS', 'miss', "done /slash-query/\ndone /slash-query\n" ], [ $header( $fetch( '/slash-query/?color=red' ), 'x-ys-cache' ), $header( $fetch( '/slash-query?color=red' ), 'x-ys-cache-early' ), (string) file_get_contents( $root . '/events.log' ) ],
            'Do not ask for a page with a content parameter' );
        expect_same( [ 'MISS', "done /slash-query/\ndone /slash-query\ndone /\n" ], [ $header( $fetch( '/', [ 'X-YS-Cache-Preload: fixture' ] ), 'x-ys-cache' ), (string) file_get_contents( $root . '/events.log' ) ], 'The home page has no other form' );
        expect_same( [ 0, 0 ], [ substr_count( (string) file_get_contents( $root . '/server.log' ), 'fixture: a redirect_canonical callback failed' ), preg_match_all( '~headers already sent.*early-writer\.php~', (string) file_get_contents( $root . '/server.log' ) ) ],
            'What a callback does wrong while it is asked is not an error of the page' );

        // YS CART 的 ?product=、?ys_ec_cat=、?ys_ec_page= 與設定的參數：依參數值各存一份。
        foreach ( [
            '/shop/?product=abc-soap' => 'product=abc-soap',
            '/shop/?product=43' => 'product=43',
            '/shop/?product=%E6%89%8B%E5%B7%A5%E7%9A%82' => 'product=%e6%89%8b%e5%b7%a5%e7%9a%82',
            '/shop/?ys_ec_cat=soap' => 'ys_ec_cat=soap',
            '/shop/?ys_ec_page=2&utm_source=line' => 'ys_ec_page=2',
            '/shop/?ys_ec_page=1' => 'ys_ec_page=1',
            '/clean-color/?color=red' => 'color=red',
        ] as $uri => $query ) {
            expect_same( 'MISS', $header( $fetch( $uri ), 'x-ys-cache' ), 'A cached parameter renders as a candidate: ' . $uri );
            expect_same( true, is_array( $stored( (string) parse_url( $uri, PHP_URL_PATH ), 'd', $query ) ), 'Store it under the canonical query: ' . $uri );
            expect_same( 'HIT', $header( $fetch( $uri ), 'x-ys-cache' ), 'Serve it early: ' . $uri );
        }
        expect_same( 'HIT', $header( $fetch( '/shop/?product=%e6%89%8b%e5%b7%a5%e7%9a%82' ), 'x-ys-cache' ), 'Another spelling of the same value hits the entry' );
        expect_same( [ null, null ], [ $stored( '/shop/' ), $stored( '/clean-color/' ) ], 'Parameter variants never fill the plain page' );
        expect_same( 'MISS', $header( $fetch( '/clean-color/?color=blue' ), 'x-ys-cache' ), 'Each value of a configured parameter is its own page' );
        foreach ( [
            '/shop/?product=ABC-soap' => [ 'A letter-case alias of a product slug', 'product=ABC-soap' ],
            '/shop/?product=042' => [ 'A zero-padded product id', 'product=042' ],
            '/shop/?product=42' => [ 'The id of a product YS CART links by slug', 'product=42' ],
            '/shop/?product=abc-soap&ys_ec_cat=soap' => [ 'A product combined with a category', 'product=abc-soap&ys_ec_cat=soap' ],
            '/shop/?product=abc-soap&ys_ec_page=1' => [ 'A product combined with a page number', 'product=abc-soap&ys_ec_page=1' ],
            '/shop/abc-soap/?product=43' => [ 'A product parameter on a friendly product URL', 'product=43' ],
            '/shop/abc-soap/?ys_ec_cat=soap' => [ 'A category parameter on a friendly product URL', 'ys_ec_cat=soap' ],
            '/shop/?ys_ec_cat=7' => [ 'The id of a category YS CART links by slug', 'ys_ec_cat=7' ],
            '/landing-grid/?ys_ec_page=1' => [ 'Page 1 where no pagination marks it', 'ys_ec_page=1' ],
            '/shop/?color=alert' => [ 'The YS CART rate-limit message under a configured parameter', 'color=alert' ],
            '/shop/?product=missing-soap' => [ 'A product that does not exist', 'product=missing-soap' ],
            '/shop/?product=draft-soap' => [ 'A product that cannot be bought', 'product=draft-soap' ],
            '/shop/?ys_ec_cat=gone' => [ 'A deleted category', 'ys_ec_cat=gone' ],
            '/shop/?ys_ec_page=9' => [ 'A page number past the last page', 'ys_ec_page=9' ],
            '/shop/?ys_ec_page=3' => [ 'The YS CART rate-limit message', 'ys_ec_page=3' ],
            '/landing-grid/?product=abc-soap' => [ 'A product parameter on another listing page while a shop page is set', 'product=abc-soap' ],
            '/landing-grid/?ys_ec_page=777' => [ 'A page number whose marker a visitor comment forged', 'ys_ec_page=777' ],
            '/shop/?color=red&product=43' => [ 'A product link with another cached parameter', 'color=red&product=43' ],
            '/no-cart/?product=abc-soap' => [ 'A product parameter without YS CART', 'product=abc-soap' ],
        ] as $uri => [ $label, $query ] ) {
            $bypassed( $fetch( $uri ), $label );
            expect_same( null, $stored( (string) parse_url( $uri, PHP_URL_PATH ), 'd', $query ), $label . ' is not stored' );
        }
        // YS CART 參數不是它會連結的形狀：wp 階段（PixelYourSite 開 session 之前）就撤掉 pys_skip_session。
        $wrongShape = $fetch( '/landing-grid/?product=abc-soap' );
        expect_same( [ 'BYPASS', 'yes', 'yes', '' ], [ $header( $wrongShape, 'x-ys-cache' ), $header( $wrongShape, 'x-fixture-pys-skip-session' ),
            $header( $wrongShape, 'x-fixture-pys-skip-session-removed' ), $header( $wrongShape, 'x-fixture-pys-foreign-filter-removed' ) ],
            'A render that is never stored gets its PixelYourSite session back before the session starts, without touching filters of others' );
        expect_same( '', $header( $fetch( '/shop/?product=43' ), 'x-fixture-pys-skip-session-removed' ), 'A shared render keeps skipping the PixelYourSite session' );
        // 舊版 PixelYourSite 不讀 pys_skip_session：共用渲染在 wp 階段拿掉它開 session 的動作，不會寫入的渲染不動它。
        $legacyShared = $fetch( '/legacy-pixel/', [ 'X-Fixture-Legacy-Pys: 1' ] );
        expect_same( [ 'MISS', 'yes' ], [ $header( $legacyShared, 'x-ys-cache' ), $header( $legacyShared, 'x-fixture-pys-action-removed' ) ],
            'A legacy PixelYourSite does not start a session for a shared render' );
        $legacyPrivate = $fetch( '/landing-grid/?product=abc-soap', [ 'X-Fixture-Legacy-Pys: 1' ] );
        expect_same( [ 'BYPASS', '' ], [ $header( $legacyPrivate, 'x-ys-cache' ), $header( $legacyPrivate, 'x-fixture-pys-action-removed' ) ],
            'A legacy PixelYourSite keeps its session on a render that is never stored' );
        // 提前快取在 wp 階段就能確定不寫入的請求（404、排除路徑、購物車頁、依訪客所在地計價的商店）：撤掉 pys_skip_session，
        // 舊版 PixelYourSite 開 session 的動作也不拿掉，它照常記得訪客的著陸頁與來源。回應照樣是 BYPASS、no-store，也不寫入。
        foreach ( [ [ '/missing/', [], 'A 404 page' ], [ '/private-page/', [], 'An excluded path' ], [ '/woo-cart-page/', [], 'A WooCommerce cart page' ],
            [ '/location-priced/', [ 'X-Fixture-Varies-By-Location: 1' ], 'A store that prices by the visitor\'s location' ],
            [ '/pll-pixel/', [ 'Accept-Language: en' ], 'A page that Polylang shows in the language of this visitor' ] ] as [ $path, $extra, $label ] ) {
            $never = $fetch( $path, [ 'X-Fixture-Legacy-Pys: 1', ...$extra ] );
            $bypassed( $never, $label );
            expect_same( [ 'yes', 'yes', '' ], [ $header( $never, 'x-fixture-pys-skip-session' ), $header( $never, 'x-fixture-pys-skip-session-removed' ),
                $header( $never, 'x-fixture-pys-action-removed' ) ], $label . ' keeps its PixelYourSite session' );
            expect_same( null, $stored( $path ), $label . ' is not stored' );
        }
        // 同一頁沒有依所在地計價時照常是共用渲染。
        $locationShared = $fetch( '/location-priced/', [ 'X-Fixture-Legacy-Pys: 1' ] );
        expect_same( [ 'MISS', '', 'yes' ], [ $header( $locationShared, 'x-ys-cache' ), $header( $locationShared, 'x-fixture-pys-skip-session-removed' ),
            $header( $locationShared, 'x-fixture-pys-action-removed' ) ], 'The same page without location pricing is a shared render' );
        // 公開表單頁不進提前快取，改由 WordPress 內的快取寫入：照樣是共用渲染。
        $formShared = $fetch( '/contact/', [ 'X-Fixture-Legacy-Pys: 1' ] );
        expect_same( [ 'yes', 'yes' ], [ $header( $formShared, 'x-fixture-pys-skip-session' ), $header( $formShared, 'x-fixture-pys-action-removed' ) ],
            'A public form page that the WordPress cache stores is a shared render' );
        // YS CART 列在外掛清單、這次卻沒有載入時，?product= 無法確認：不是寫入候選，保留 Referer 與 PixelYourSite 的 session。
        $foreignProduct = $fetch( '/wpforms-page/?product=hoodie', [ 'Referer: https://www.google.com/search?q=hoodie' ] );
        $bypassed( $foreignProduct, 'A product parameter of another plugin' );
        expect_same( [ '', true ], [ $header( $foreignProduct, 'x-fixture-pys-skip-session' ), str_contains( $foreignProduct['body'], 'value="https://www.google.com/search?q=hoodie"' ) ],
            'A render that is never stored keeps its Referer and PixelYourSite session' );
        $bypassed( $fetch( '/clean-color/?Bad%20Name=x' ), 'A parameter name the settings rejected' );
        // 外掛在讀取器之後改寫 REQUEST_URI（TranslatePress SEO Pack 換回原文 slug）：寫入端以訪客的網址為鍵，讀取器才命中，也清得到。
        expect_same( 'MISS', $header( $fetch( '/de/hallo-welt/?utm_source=fb' ), 'x-ys-cache' ), 'A page whose address a plugin rewrites renders as a candidate' );
        expect_same( [ true, null ], [ is_array( $stored( '/de/hallo-welt/' ) ), $stored( '/de/hello-world/' ) ], 'Store the copy under the address the visitor requested' );
        expect_same( 'HIT', $header( $fetch( '/de/hallo-welt/' ), 'x-ys-cache' ), 'The visitor address hits the copy' );
        expect_same( 'query', $header( $fetch( '/clean-color/?Bad%20Name=x' ), 'x-ys-cache-early' ), 'Rejected names never reach the reader configuration' );
        // 清除路徑時，所有參數值一起失效（帶參數的網址清除的也是整個路徑）。
        expect_same( 'ok', $fetch( '/__purge-page/?' . http_build_query( [ 'path' => '/shop/?product=abc-soap' ] ) )['body'], 'Purge a product URL' );
        expect_same( [ null, null, null ], [ $stored( '/shop/', 'd', 'product=abc-soap' ), $stored( '/shop/', 'd', 'product=43' ), $stored( '/shop/', 'd', 'ys_ec_page=2' ) ],
            'Purging the product URL clears every parameter value of the shop path' );
        $nextSecond();
        // 開啟友善網址時，英數 slug 的 ?product= 是 /shop/<slug>/ 的別名，不另存。
        $bypassed( $fetch( '/shop/?product=abc-soap', [ 'X-Fixture-Pretty: 1' ] ), 'A product query that YS CART links as a friendly URL' );
        expect_same( null, $stored( '/shop/', 'd', 'product=abc-soap' ), 'The friendly-URL alias is not stored' );
        // 追蹤參數多到超過 max_input_vars（PHP 的 $_GET 會漏掉後面的 product）：遠超過拿掉的上限，整個交給 WordPress，不寫入。
        $flooded = $fetch( '/shop/?' . str_repeat( '_kx&', 1000 ) . 'product=abc-soap' );
        expect_same( [ 'query', 'BYPASS' ], [ $header( $flooded, 'x-ys-cache-early' ), $header( $flooded, 'x-ys-cache' ) ], 'A flood of tracking tokens goes to WordPress untouched' );
        expect_same( null, $stored( '/shop/', 'd', 'product=abc-soap' ), 'Nothing is stored for the flooded request' );
        // 上限內的追蹤參數：拿掉後以乾淨的查詢字串重建 $_GET，渲染的商品與快取鍵一致。
        $tracked = $fetch( '/shop/?' . str_repeat( '_kx&', 30 ) . 'product=abc-soap&utm_source=ad' );
        expect_same( [ 'MISS', true ], [ $header( $tracked, 'x-ys-cache' ), str_contains( $tracked['body'], '/shop/ abc-soap' ) ], 'Tracking tokens around a product link still render the product' );
        $trackedEntry = $stored( '/shop/', 'd', 'product=abc-soap' );
        expect_same( true, is_array( $trackedEntry ) && str_contains( $trackedEntry['html'], '/shop/ abc-soap' ), 'The stored product copy shows the product' );
        // 沒有拿掉參數的請求（帶寫入端不接受的 cookie）不寫入；PHP 漏掉的參數也不會讓別的內容存到這個鍵底下。
        $bypassed( $fetch( '/shop/?' . str_repeat( '_kx&', 1000 ) . 'ys_ec_cat=soap', [ 'Cookie: cookieyes-consent=consent:yes' ] ), 'A flooded request that is not stripped' );
        expect_same( null, $stored( '/shop/', 'd', 'ys_ec_cat=soap' ), 'Nothing is stored for the flooded category request' );
        $bypassed( $fetch( '/shop/?ys_ec_cat=soap', [ 'X-Fixture-Drop-Get: ys_ec_cat' ] ), 'A render whose $_GET lost the cached parameter' );
        expect_same( null, $stored( '/shop/', 'd', 'ys_ec_cat=soap' ), 'A render without the cached parameter is never stored under it' );
        // 沒有設定商店頁時，YS CART 的商品連結指向含商店短代碼的頁面，那裡的 ?product= 照常快取。
        expect_same( 'MISS', $header( $fetch( '/landing-grid/?product=43', [ 'X-Fixture-No-Shop-Page: 1' ] ), 'x-ys-cache' ), 'A product link on the shortcode page renders as a candidate when no shop page is set' );
        expect_same( true, is_array( $stored( '/landing-grid/', 'd', 'product=43' ) ), 'Store the product on the shortcode page when no shop page is set' );
        // 路徑別名（把英數字編碼、大寫字母）交給 WordPress，不寫入，也不拿掉追蹤參數。/clean./ 這類句點寫法改由寫入端以 WordPress 解析的
        // slug 擋下（見 tests/aliases.php），外掛產生的 .html 正式網址才能快取。
        foreach ( [ '/sh~op/?product=43', '/shop--/?product=43' ] as $slugAlias ) {
            $aliasResponse = $fetch( $slugAlias );
            expect_same( [ 'path', 'BYPASS' ], [ $header( $aliasResponse, 'x-ys-cache-early' ), $header( $aliasResponse, 'x-ys-cache' ) ], 'A slug alias goes to WordPress: ' . $slugAlias );
        }
        $encodedAlias = $fetch( '/%63lean/' );
        expect_same( [ 'path', 'BYPASS' ], [ $header( $encodedAlias, 'x-ys-cache-early' ), $header( $encodedAlias, 'x-ys-cache' ) ], 'An encoded alias of a cached page goes to WordPress' );
        expect_same( null, $stored( '/%63lean/' ), 'The encoded alias is never stored' );
        $upperLanding = $fetch( '/Ad-Landing-Upper/?utm_source=newsletter' );
        expect_same( [ 'path', true ], [ $header( $upperLanding, 'x-ys-cache-early' ), str_contains( $upperLanding['body'], 'utm_source' ) ], 'A capitalized landing keeps its tracking parameters' );
        // 追蹤參數超過上限：整個交給 WordPress，不拿掉也不寫入（不會為了數百個參數掃描頁面）。
        $manyTokens = $fetch( '/ad-landing-many/?' . implode( '&', array_fill( 0, 40, '_ga=1' ) ) );
        expect_same( [ 'query', 'BYPASS', true ], [ $header( $manyTokens, 'x-ys-cache-early' ), $header( $manyTokens, 'x-ys-cache' ), str_contains( $manyTokens['body'], '_ga' ) ], 'Leave requests with too many tracking parameters to WordPress' );
        // WordPress 的魔術引號：參數值含 ' 時，寫入端仍以瀏覽器送來的值計算鍵。
        expect_same( 'MISS', $header( $fetch( "/clean-color/?color=o'neil" ), 'x-ys-cache' ), 'A value with a quote renders as a candidate' );
        expect_same( true, is_array( $stored( '/clean-color/', 'd', 'color=o%27neil' ) ), 'Store it under the key of the value the browser sent' );
        expect_same( 'HIT', $header( $fetch( "/clean-color/?color=o'neil" ), 'x-ys-cache' ), 'The same address hits' );

        // 手機與桌機分開存放。
        expect_same( 'MISS', $header( $fetch( '/clean/', [ 'User-Agent: ' . FIXTURE_PHONE ] ), 'x-ys-cache' ), 'The phone variant renders separately' );
        expect_same( true, is_array( $stored( '/clean/', 'm' ) ), 'Store the phone variant' );
        expect_same( 'HIT', $header( $fetch( '/clean/', [ 'User-Agent: ' . FIXTURE_PHONE ] ), 'x-ys-cache' ), 'Serve the phone variant early' );

        // 百分比編碼大小寫不同仍是同一頁：Google、通訊軟體與 WordPress 的 HTTP 函式庫常送大寫，WordPress 的連結是小寫。
        $upperEncoded = '/%E6%89%8B%E5%B7%A5%E7%9A%82/';
        $lowerEncoded = '/%e6%89%8b%e5%b7%a5%e7%9a%82/';
        expect_same( 'MISS', $header( $fetch( $upperEncoded ), 'x-ys-cache' ), 'An uppercase-encoded request renders as a candidate' );
        expect_same( true, is_array( $stored( $lowerEncoded ) ), 'Store it under the lowercase permalink path' );
        expect_same( 'HIT', $header( $fetch( $lowerEncoded ), 'x-ys-cache' ), 'A visitor following the WordPress link hits the same entry' );
        expect_same( 'HIT', $header( $fetch( $upperEncoded ), 'x-ys-cache' ), 'The uppercase address hits the same entry' );

        // 不乾淨的請求只讀不寫。
        $consent = $fetch( '/consent-visitor/', [ 'Cookie: cookieyes-consent=consent:yes; _ga=GA1.1.1' ] );
        $bypassed( $consent, 'A request with a cookie the writer does not accept' );
        expect_same( '', $header( $consent, 'x-fixture-pys-skip-session' ), 'Only shared renders skip the PixelYourSite session' );
        expect_same( null, $stored( '/consent-visitor/' ), 'Nothing was stored from that request' );
        expect_same( 'MISS', $header( $fetch( '/consent-visitor/', [ 'Cookie: _ga=GA1.1.1; _fbp=fb.1.2' ] ), 'x-ys-cache' ), 'Analytics cookies may write' );
        expect_same( 'HIT', $header( $fetch( '/consent-visitor/', [ 'Cookie: cookieyes-consent=consent:yes' ] ), 'x-ys-cache' ), 'That cookie still receives the shared page' );
        // 帶 PHP session cookie 的訪客（PixelYourSite 在購物車片段請求開的 PHPSESSID）：共用渲染不讓 PixelYourSite 開 session，
        // 沒有程式開啟這個 session 時與一般訪客相同，可以寫入（與 WP Rocket 相同）。
        $session = $fetch( '/session-visitor/', [ 'Cookie: PHPSESSID=abc; _ga=GA1.1.1' ] );
        expect_same( [ 'MISS', 'yes' ], [ $header( $session, 'x-ys-cache' ), $header( $session, 'x-fixture-pys-skip-session' ) ], 'A PHP session visitor renders as a candidate without a PixelYourSite session' );
        expect_same( true, is_array( $stored( '/session-visitor/' ) ), 'The render of a PHP session visitor is stored' );
        expect_same( 'HIT', $header( $fetch( '/session-visitor/', [ 'Cookie: PHPSESSID=abc' ] ), 'x-ys-cache' ), 'A session cookie receives the shared page' );
        // 外掛在這次渲染才產生、瀏覽器沒有送來的 cookie（Simple Membership 在 init 替每位新訪客寫進 $_COOKIE 的 swpm_session）不是
        // 訪客帶來的狀態：與渲染時送出的回應 cookie 相同，不存入副本、照常寫入。瀏覽器送來的同名 cookie（含 PHP 解析成同一個名稱的
        // 寫法）、排除清單上的名稱，以及值印在頁面上時，照舊不寫入。
        $member = [ 'X-Fixture-Made-Cookie: swpm_session' ];
        $madePage = $fetch( '/member-site/', $member );
        $madeCookie = preg_match( '~\Aswpm_session=([0-9a-f]{32});~', $header( $madePage, 'set-cookie' ), $madeValue ) === 1 ? $madeValue[1] : '';
        expect_same( [ 'MISS', true ], [ $header( $madePage, 'x-ys-cache' ), $madeCookie !== '' ], 'A cookie a plugin makes during the render does not stop the write' );
        $memberEntry = $stored( '/member-site/' );
        expect_same( [ true, false ], [ is_array( $memberEntry ), str_contains( implode( "\n", $memberEntry['headers'] ?? [] ), 'swpm_session' ) ], 'The page is stored without that cookie' );
        expect_same( 'HIT', $header( $fetch( '/member-site/', [ 'Cookie: swpm_session=' . $madeCookie, ...$member ] ), 'x-ys-cache' ), 'The visitor who received the cookie gets the shared page' );
        foreach ( [ 'swpm_session', 'swpm.session', 'swpm session', ' swpm_session', "\tswpm_session", 'swpm[session' ] as $index => $spelling ) {
            $returning = $fetch( '/member-returning-' . $index . '/', [ 'Cookie: _ga=GA1.1.1; ' . $spelling . '=0123456789abcdef0123456789abcdef', ...$member ] );
            expect_same( '_ga,swpm_session', $header( $returning, 'x-fixture-cookie-names' ), 'PHP reads the cookie sent as "' . $spelling . '" as swpm_session' );
            $bypassed( $returning, 'A render with the cookie the browser sent as "' . $spelling . '"' );
            expect_same( null, $stored( '/member-returning-' . $index . '/' ), 'Nothing was stored for the cookie sent as "' . $spelling . '"' );
        }
        // 名稱含有查詢字串符號的 cookie 也是瀏覽器送來的（另外帶一個寫入端接受的 cookie：全部濾掉時另有「標頭解析不出來」的規則擋下）。
        $oddName = $fetch( '/member-odd-name/', [ 'Cookie: _ga=GA1.1.1; fixture&state=1', ...$member ] );
        expect_same( '_ga,fixture&state', $header( $oddName, 'x-fixture-cookie-names' ), 'PHP keeps the ampersand in the cookie name' );
        $bypassed( $oddName, 'A render with a cookie whose name has an ampersand' );
        expect_same( null, $stored( '/member-odd-name/' ), 'Nothing was stored for a cookie whose name has an ampersand' );
        $bypassed( $fetch( '/member-state/', [ 'X-Fixture-Made-Cookie: woocommerce_items_in_cart', 'X-Fixture-Made-Quiet: 1' ] ), 'A render with a cart cookie a plugin made without sending it' );
        expect_same( null, $stored( '/member-state/' ), 'Nothing was stored for a cart cookie made during the render' );
        // 後來才排除的 cookie（LATER_COOKIES）不在 drop-in 的清單裡，外掛在這次渲染才選好幣別時同樣不寫入，不管有沒有送出 cookie。
        foreach ( [ 'sent' => [], 'quiet' => [ 'X-Fixture-Made-Quiet: 1' ] ] as $how => $quiet ) {
            $bypassed( $fetch( '/member-currency-' . $how . '/', [ 'X-Fixture-Made-Cookie: yith_wcmcs_currency', ...$quiet ] ), 'A render with a currency a plugin chose, ' . $how );
            expect_same( null, $stored( '/member-currency-' . $how . '/' ), 'Nothing was stored for a currency chosen during the render, ' . $how );
        }
        $bypassed( $fetch( '/currency-cookie/' ), 'A page that sends a currency cookie' );
        expect_same( null, $stored( '/currency-cookie/' ), 'Nothing was stored for a page that sends a currency cookie' );
        $bypassed( $fetch( '/member-printed/', $member ), 'A page that prints the cookie made during the render' );
        expect_same( null, $stored( '/member-printed/' ), 'Nothing was stored for a page that prints the cookie made during the render' );
        // WooCommerce 迷你購物車片段：cart-fragments.js 以 POST 送到首頁的 ?wc-ajax=get_refreshed_fragments。購物車是空的訪客由讀取器
        // 在 WordPress 載入前送出存下的 JSON（比照 WP Rocket）；購物車有商品時一律交給 WooCommerce。
        $post = static function ( string $path, array $extra = [], string $body = 'time=1796400000000' ) use ( $address ): array {
            $curl = curl_init( 'http://' . $address . $path );
            curl_setopt_array( $curl, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPHEADER => array_merge( [ 'Host: ' . FIXTURE_HOST, 'User-Agent: ' . FIXTURE_DESKTOP, 'Accept: */*', 'X-Requested-With: XMLHttpRequest',
                    'Origin: https://' . FIXTURE_HOST ], $extra ),
            ] );
            $response = (string) curl_exec( $curl );
            $size = (int) curl_getinfo( $curl, CURLINFO_HEADER_SIZE );
            $headers = [];
            foreach ( explode( "\r\n", substr( $response, 0, $size ) ) as $line ) {
                if ( str_contains( $line, ':' ) ) {
                    [ $name, $value ] = explode( ':', $line, 2 );
                    $headers[ strtolower( trim( $name ) ) ][] = trim( $value );
                }
            }
            return [ 'status' => (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ), 'headers' => $headers, 'body' => substr( $response, $size ) ];
        };
        $fragmentsUrl = '/?wc-ajax=get_refreshed_fragments';
        $fragmentsQuery = 'wc-ajax=get_refreshed_fragments';
        $firstFragments = $post( $fragmentsUrl );
        expect_same( [ 'miss', 'fragments', 'yes' ], [ $header( $firstFragments, 'x-ys-cache-early' ), $header( $firstFragments, 'x-fixture-rendered' ), $header( $firstFragments, 'x-fixture-pys-skip-session' ) ],
            'The first empty-cart fragments request reaches WooCommerce without a PixelYourSite session' );
        $fragmentsEntry = $stored( '/', 'd', $fragmentsQuery );
        expect_same( [ [ 'Content-Type: application/json; charset=UTF-8', 'X-Content-Type-Options: nosniff' ], $firstFragments['body'] ],
            [ $fragmentsEntry['headers'] ?? null, $fragmentsEntry['html'] ?? null ], 'Store the empty-cart fragments as JSON, keeping WooCommerce\'s nosniff header' );
        $cachedFragments = $post( $fragmentsUrl, [ 'Cookie: PHPSESSID=abc; _ga=GA1.1.1' ] );
        expect_same( [ 200, 'HIT', 'early', '', $firstFragments['body'] ], [ $cachedFragments['status'], $header( $cachedFragments, 'x-ys-cache' ), $header( $cachedFragments, 'x-ys-cache-engine' ),
            $header( $cachedFragments, 'x-fixture-rendered' ), $cachedFragments['body'] ], 'Serve the fragments before WordPress loads' );
        expect_same( [ 'application/json; charset=UTF-8', true, 'nosniff', 'noindex' ], [ $header( $cachedFragments, 'content-type' ), str_contains( $header( $cachedFragments, 'cache-control' ), 'no-store' ),
            $header( $cachedFragments, 'x-content-type-options' ), $header( $cachedFragments, 'x-robots-tag' ) ],
            'Replay the JSON content type and nosniff, and keep browsers, CDNs and search engines from storing it' );
        $cartFragments = $post( $fragmentsUrl, [ 'Cookie: woocommerce_items_in_cart=1; woocommerce_cart_hash=abc' ] );
        expect_same( [ 'cookie', 'fragments' ], [ $header( $cartFragments, 'x-ys-cache-early' ), $header( $cartFragments, 'x-fixture-rendered' ) ], 'A cart with items gets live fragments' );
        // 重開瀏覽器後回訪的顧客只剩 WooCommerce 工作階段 cookie（購物車 cookie 隨瀏覽器關閉消失），購物車可能仍有商品：不送出存下的空購物車片段。
        $wooSessionCookie = 'Cookie: wp_woocommerce_session_0a1b2c=t_0a1b2c%7C%7C1800000000%7C%7C1799990000%7C%7Cdef';
        $returningFragments = $post( $fragmentsUrl, [ $wooSessionCookie, 'X-Fixture-Cart-Items: 1' ] );
        expect_same( [ 'cookie', 'fragments', true ], [ $header( $returningFragments, 'x-ys-cache-early' ), $header( $returningFragments, 'x-fixture-rendered' ),
            str_contains( $returningFragments['body'], '2 items' ) ], 'A returning shopper with only a WooCommerce session cookie gets live fragments' );
        $foreignFragments = $post( $fragmentsUrl, [ 'Origin: https://evil.example' ] );
        expect_same( [ 'header', 'fragments' ], [ $header( $foreignFragments, 'x-ys-cache-early' ), $header( $foreignFragments, 'x-fixture-rendered' ) ], 'Another origin gets live fragments' );
        expect_same( [ 'miss', true ], [ $header( $post( $fragmentsUrl, [ 'User-Agent: ' . FIXTURE_PHONE ] ), 'x-ys-cache-early' ), is_array( $stored( '/', 'm', $fragmentsQuery ) ) ],
            'Phones get and store their own fragments' );
        $homePage = $fetch( '/' );
        expect_same( [ true, false ], [ str_starts_with( $header( $homePage, 'content-type' ), 'text/html' ), str_contains( $homePage['body'], 'cart_hash' ) ], 'The home page itself never gets the fragments' );
        expect_same( 'ok', $fetch( '/__purge-page/?' . http_build_query( [ 'path' => '/' ] ) )['body'], 'Purging the home page clears the fragments first' );
        $nextSecond();
        // 看過商品的訪客也補上片段，裡面沒有他的清單；清單從別的地方印出來時不存。不會存的片段（購物車有商品）照舊有他自己的清單。
        $history = [ 'Cookie: _ga=GA1.1.1; woocommerce_recently_viewed=12%7C13%7C14%7C15%7C16; se-recently-viewed-products=16%2C15%2C14%2C13%2C12' ];
        foreach ( [ [ [ ...$history, 'X-Fixture-Printed-History: 1', 'X-Fixture-History: 1' ], 'none', false, 'printed from the header' ],
            [ [ 'Cookie: se-recently-viewed-products=16%2C15', 'X-Fixture-Printed-History: 1', 'X-Fixture-History: 1' ], 'none', false, 'a short list printed from the header' ],
            [ [ 'Cookie: se-recently-viewed-products=' . rawurlencode( 'A16;B15;C14;D13' ), 'X-Fixture-Printed-History: 1', 'X-Fixture-History: 1' ], 'none', false, 'a list of other values printed from the header' ],
            [ [ 'Cookie: se-recently-viewed-products=16', 'X-Fixture-History: 1', 'X-Fixture-Cart-Items: 1' ], '16', false, 'with products in the cart' ],
            [ [ 'Cookie: se-recently-viewed-products=16', 'X-Fixture-History: 1' ], 'none', true, 'with one product viewed' ] ] as [ $extra, $list, $expected, $label ] ) {
            $historyFragments = $post( $fragmentsUrl, $extra );
            expect_same( [ 'miss', 'fragments', true, $expected ], [ $header( $historyFragments, 'x-ys-cache-early' ), $header( $historyFragments, 'x-fixture-rendered' ),
                str_contains( $historyFragments['body'], 'fixture-history\">' . $list . '<' ), is_array( $stored( '/', 'd', $fragmentsQuery ) ) ], 'The fragments of a visitor who viewed products, ' . $label );
        }
        // 寫入端不存的回應：購物車其實有商品（cookie 被擋掉）、回應設定了購物車 cookie。清除首頁後，乾淨的請求又會寫入。
        expect_same( 'ok', $fetch( '/__purge-page/?' . http_build_query( [ 'path' => '/' ] ) )['body'], 'Purging the home page clears the fragments' );
        $nextSecond();
        // 片段的檢查與頁面相同，而且對解碼後的 HTML 做：值經 HTML 與 JSON 兩層跳脫、篩選器比對帶雙引號的標記、HTML 裡的 guestToken 都抓得到。
        foreach ( [ 'X-Fixture-Cart-Items: 1' => 'A cart that still has items', 'X-Fixture-State-Cookie: 1' => 'A reply that sets a cart cookie',
            'X-Fixture-Personal-Cookie: 1' => 'A reply that sets a cookie added with ys_cache_personal_response_cookies',
            'X-Fixture-Printed-Cookie: 1' => 'A reply that prints a new cookie value', 'X-Fixture-Deny-Html: 1' => 'A reply refused by ys_cache_allow_html',
            'X-Fixture-Escaped-Cookie: amp' => 'A reply that prints a new token with / and & through esc_attr()',
            'X-Fixture-Escaped-Cookie: city' => 'A reply that prints a new city cookie with \' and an accent through esc_attr()',
            'X-Fixture-Deny-Marker: 1' => 'A reply whose fragment HTML a ys_cache_allow_html filter matches by its quoted markup',
            'X-Fixture-Guest-Token: 1' => 'A reply whose fragment carries a guest token',
            'X-Fixture-Vary: Accept-Language' => 'A reply that varies by the browser language',
            'X-Fixture-Late-Guest-Nonce: 1' => 'A reply rendered after a plugin gave each guest their own nonce',
            'X-Fixture-Notice: 1' => 'A reply with a PHP warning printed before the JSON',
            'X-Fixture-Discarded: 1' => 'A reply that a plugin discards and replaces with its own',
            'X-Fixture-Throw-Html: 1' => 'A reply whose ys_cache_allow_html callback throws' ] as $flag => $label ) {
            $refused = $post( $fragmentsUrl, [ $flag ] );
            expect_same( [ 'fragments', true ], [ $header( $refused, 'x-fixture-rendered' ), str_contains( $refused['body'], 'cart_hash' ) ], $label . ' reaches WooCommerce and the visitor' );
            expect_same( null, $stored( '/', 'd', $fragmentsQuery ), $label . ' is not stored' );
        }
        // 片段裡的 nonce 也讓片段提早到期：一半有效期是 40000 秒，存到半週期結束，或至少還剩 300 秒有效。
        $before = time();
        $post( $fragmentsUrl, [ 'X-Fixture-Fragment-Nonce: 80000' ] );
        $left = (int) ( ceil( $before / 40000 ) * 40000 ) - $before;
        $ttl = $stored( '/', 'd', $fragmentsQuery )['ttl'] ?? 0;
        expect_same( true, abs( $ttl - min( 36000, max( $left - 2, min( 40000, $left + 40000 ) - 300 ) ) ) <= 5, 'A short-lived nonce in the fragments leaves room for the default lifetime' );
        expect_same( 'ok', $fetch( '/__purge-page/?' . http_build_query( [ 'path' => '/' ] ) )['body'], 'Purge the fragments before the short nonce' );
        $nextSecond();
        $before = time();
        $post( $fragmentsUrl, [ 'X-Fixture-Fragment-Nonce: 7200' ] );
        $ttl = $stored( '/', 'd', $fragmentsQuery )['ttl'] ?? 0;
        expect_same( true, $ttl >= 3300 - 5 && $ttl <= 3600, 'A short-lived nonce in the fragments limits how long they are stored (' . $ttl . ')' );
        expect_same( 'ok', $fetch( '/__purge-page/?' . http_build_query( [ 'path' => '/' ] ) )['body'], 'Purge the fragments after the short nonce' );
        $nextSecond();
        $logged = static fn (): int => (int) preg_match_all( '~YS CACHE: .+ TypeError: fixture: the ys_cache_allow_html callback failed~', (string) file_get_contents( $log ) );
        expect_same( [ "done\n", 1 ], [ (string) @file_get_contents( $root . '/shutdown.log' ), $logged() ], 'Later shutdown work runs after a failing callback in a fragments request, and the error is logged' );
        @unlink( $root . '/shutdown.log' );
        // 與頁面相同的請求層排除：這些請求不當成共用渲染（PixelYourSite 照常開 session），回應也不寫入。
        foreach ( [ 'X-Fixture-Geolocation: 1' => 'A store that taxes by the visitor\'s location', 'X-Fixture-Coming-Soon: 1' => 'A store in coming-soon mode',
            'X-Fixture-Deny-Request: 1' => 'A request refused by ys_cache_allow_request',
            'X-Fixture-Guest-Nonce: 1' => 'A site that gives each guest their own nonce',
            'X-Fixture-Settings: {"exclude_paths":"/"}' => 'A home page listed in the exclusions',
            'X-Fixture-Other-Cache: 1' => 'A site where another cache plugin is still active' ] as $flag => $label ) {
            $vetoed = $post( $fragmentsUrl, [ $flag ] );
            expect_same( [ 'miss', 'fragments', '' ], [ $header( $vetoed, 'x-ys-cache-early' ), $header( $vetoed, 'x-fixture-rendered' ), $header( $vetoed, 'x-fixture-pys-skip-session' ) ],
                $label . ' gets live fragments rendered as that visitor' );
            expect_same( null, $stored( '/', 'd', $fragmentsQuery ), $label . ': the fragments are not stored' );
        }
        // 寫入者只接受 cart-fragments.js 送出的內容（空白或 time=<數字>）：其他參數（例如自訂的 _wp_http_referer）可能被外掛印進片段，
        // 這樣的請求照常即時回應，但不寫入。
        foreach ( [ [ '_wp_http_referer=%2F%3Fs%3Dcall-0912-000-000', [], 'call-0912-000-000' ], [ '{"time":1796400000000}', [ 'Content-Type: application/json' ], 'Continue shopping' ],
            [ 'time=1796400000000&coupon=fixture', [], 'Continue shopping' ] ] as [ $body, $extra, $printed ] ) {
            $odd = $post( $fragmentsUrl, [ 'X-Fixture-Back-Link: 1', ...$extra ], $body );
            expect_same( [ 'miss', 'fragments', '', true ], [ $header( $odd, 'x-ys-cache-early' ), $header( $odd, 'x-fixture-rendered' ), $header( $odd, 'x-fixture-pys-skip-session' ),
                str_contains( $odd['body'], $printed ) ], 'A fragments request with the body ' . $body . ' gets its own live fragments' );
            expect_same( null, $stored( '/', 'd', $fragmentsQuery ), 'A fragments request with the body ' . $body . ' is not stored' );
        }
        // 片段本來就是 JSON：佈景主題自己的腳本（jQuery 的 dataType: 'json'）在 Accept 列出 JSON，照常寫入。
        $post( $fragmentsUrl, [ 'Accept: application/json, text/javascript, */*; q=0.01' ] );
        expect_same( true, is_array( $stored( '/', 'd', $fragmentsQuery ) ), 'The fragments are stored for a theme script that asks for JSON' );
        expect_same( 'ok', $fetch( '/__purge-page/?' . http_build_query( [ 'path' => '/' ] ) )['body'], 'Purge the home page after the JSON check' );
        $nextSecond();
        // Vary 只有 accept-encoding 或 origin 時照常寫入（讀取器只送給同網站或不帶 Origin 的請求）。
        $post( $fragmentsUrl, [ 'X-Fixture-Vary: Accept-Encoding, Origin' ] );
        expect_same( true, is_array( $stored( '/', 'd', $fragmentsQuery ) ), 'A reply that varies only by encoding and origin is stored' );
        expect_same( 'ok', $fetch( '/__purge-page/?' . http_build_query( [ 'path' => '/' ] ) )['body'], 'Purge the home page after the Vary check' );
        $nextSecond();
        // 與訪客無關的 cookie（同意設定）不影響寫入：觸發的訪客照常收到，共用副本不帶 cookie。
        $consentFragments = $post( $fragmentsUrl, [ 'X-Fixture-Consent-Cookie: 1' ] );
        $consentEntry = $stored( '/', 'd', $fragmentsQuery );
        expect_same( [ 'fixture_consent=1; path=/', [ 'Content-Type: application/json; charset=UTF-8', 'X-Content-Type-Options: nosniff' ] ],
            [ $header( $consentFragments, 'set-cookie' ), $consentEntry['headers'] ?? null ], 'A reply with an unrelated new cookie is stored without the cookie' );
        expect_same( 'ok', $fetch( '/__purge-page/?' . http_build_query( [ 'path' => '/' ] ) )['body'], 'Purge the home page again' );
        $nextSecond();
        // 外掛在這次渲染才產生的 cookie（Simple Membership 的 swpm_session）同樣不妨礙片段寫入。
        $madeFragments = $post( $fragmentsUrl, $member );
        expect_same( [ true, [ 'Content-Type: application/json; charset=UTF-8', 'X-Content-Type-Options: nosniff' ] ],
            [ str_starts_with( $header( $madeFragments, 'set-cookie' ), 'swpm_session=' ), $stored( '/', 'd', $fragmentsQuery )['headers'] ?? null ],
            'A reply with a cookie a plugin made during the render is stored without the cookie' );
        expect_same( 'ok', $fetch( '/__purge-page/?' . http_build_query( [ 'path' => '/' ] ) )['body'], 'Purge the home page after the made cookie check' );
        $nextSecond();
        // 只帶 WooCommerce 工作階段 cookie：購物車是空的也交給 WooCommerce，回應不寫入。
        $sessionFragments = $post( $fragmentsUrl, [ $wooSessionCookie ] );
        expect_same( [ 'cookie', 'fragments', null ], [ $header( $sessionFragments, 'x-ys-cache-early' ), $header( $sessionFragments, 'x-fixture-rendered' ), $stored( '/', 'd', $fragmentsQuery ) ],
            'An empty cart behind a WooCommerce session cookie reaches WooCommerce and is not stored' );
        $post( $fragmentsUrl );
        expect_same( true, is_array( $stored( '/', 'd', $fragmentsQuery ) ), 'A clean empty-cart request stores the fragments again' );
        // 片段的壽命與首頁相同：設定的壽命、首頁的壽命路徑規則，也不超過 nonce 有效期的一半（減去安全邊際）。
        expect_same( 36000, $stored( '/', 'd', $fragmentsQuery )['ttl'] ?? null, 'The fragments keep the configured lifetime' );
        foreach ( [ [ [ 'X-Fixture-Settings: {"ttl_paths":"/ 120"}' ], 120, 'A lifetime rule for the home page' ],
            [ [ 'X-Fixture-Nonce-Life: 14400' ], 6900, 'A four-hour nonce lifetime' ] ] as [ $extra, $ttl, $label ] ) {
            expect_same( 'ok', $fetch( '/__purge-page/?' . http_build_query( [ 'path' => '/' ] ) )['body'], $label . ': purge the home page' );
            $nextSecond();
            $post( $fragmentsUrl, $extra );
            expect_same( $ttl, $stored( '/', 'd', $fragmentsQuery )['ttl'] ?? null, $label . ' also limits the lifetime of the fragments' );
        }
        // 要寫入的渲染不帶觸發者的 Referer（與頁面寫入端相同）：外掛以 wp_get_referer() 印出的「繼續購物」連結，在共用片段裡是預設的商店頁。
        expect_same( 'ok', $fetch( '/__purge-page/?' . http_build_query( [ 'path' => '/' ] ) )['body'], 'Purge the home page before the Referer check' );
        $nextSecond();
        $refererFragments = $post( $fragmentsUrl, [ 'X-Fixture-Back-Link: 1', 'Referer: https://' . FIXTURE_HOST . '/?s=private-search-term&fbclid=IwAR0visitor1' ] );
        $refererEntry = $stored( '/', 'd', $fragmentsQuery );
        expect_same( [ 'miss', true, false, false ], [ $header( $refererFragments, 'x-ys-cache-early' ), str_contains( (string) ( $refererEntry['html'] ?? '' ), 'Continue shopping' ),
            str_contains( (string) ( $refererEntry['html'] ?? '' ), 'private-search-term' ), str_contains( $refererFragments['body'], 'private-search-term' ) ],
            'The shared fragments carry no Referer from the visitor who triggered them' );

        // 渲染時有外掛開啟這位訪客的 session（包括 read_and_close：狀態回到 NONE，$_SESSION 已讀進來）：頁面可能印出 session 裡的短值，不寫入。
        foreach ( [ '/session-read/' => 'A plugin that opens the visitor\'s PHP session', '/session-read-close/' => 'A plugin that reads the visitor\'s PHP session and closes it' ] as $path => $label ) {
            $bypassed( $fetch( $path, [ 'Cookie: PHPSESSID=abc' ] ), $label );
            expect_same( null, $stored( $path ), $label . ' is not stored' );
            expect_same( 'MISS', $header( $fetch( $path ), 'x-ys-cache' ), $label . ': a cookieless render starts a new session and is still a candidate' );
            expect_same( true, is_array( $stored( $path ) ), $label . ': the cookieless render is stored' );
        }
        $query = $fetch( '/tracked-query/?orderby=price' );
        expect_same( 'query', $header( $query, 'x-ys-cache-early' ), 'Functional queries bypass the reader' );
        $bypassed( $query, 'A functional query' );
        expect_same( null, $stored( '/tracked-query/' ), 'A query render is never stored for the clean URL' );
        $loggedIn = $fetch( '/logged-in/' );
        $bypassed( $loggedIn, 'A logged-in render' );
        expect_same( null, $stored( '/logged-in/' ), 'Logged-in renders are not stored' );
        $headOnly = $fetch( '/head-only/', [], true );
        expect_same( 'BYPASS', $header( $headOnly, 'x-ys-cache' ), 'HEAD renders are not stored' );
        expect_same( null, $stored( '/head-only/' ), 'HEAD stores nothing' );

        // 回應 cookie。
        $viewed = $fetch( '/recently-viewed/' );
        expect_same( 'MISS', $header( $viewed, 'x-ys-cache' ), 'Recently viewed history is ignorable' );
        expect_same( true, str_starts_with( $header( $viewed, 'set-cookie' ), 'woocommerce_recently_viewed=' ), 'The visitor still receives the history cookie' );
        $viewedHit = $fetch( '/recently-viewed/' );
        expect_same( 'HIT', $header( $viewedHit, 'x-ys-cache' ), 'Serve the page early' );
        expect_same( '', $header( $viewedHit, 'set-cookie' ), 'The shared entry carries no cookie' );
        // 看過商品的回訪訪客：PHP 會讀他的清單，也會印在頁面上。共用渲染看不到清單，存下的頁面與新訪客做的相同；他自己的清單照樣加上這件商品。
        $newcomer = $fetch( '/viewed-newcomer/' );
        expect_same( [ 'MISS', true, 'se-recently-viewed-products=99; path=/, woocommerce_recently_viewed=99; path=/' ], [ $header( $newcomer, 'x-ys-cache' ), str_contains( $newcomer['body'], '"recentlyViewedProducts":""};</script><ul class="viewed"></ul>' ),
            $header( $newcomer, 'set-cookie' ) ], 'A new visitor has not viewed any product, and the list starts with this one' );
        $returned = $fetch( '/viewed-product/', $history );
        expect_same( [ 'MISS', '-', '-', $newcomer['body'] ], [ $header( $returned, 'x-ys-cache' ), $header( $returned, 'x-fixture-viewed-in-query' ), $header( $returned, 'x-fixture-viewed-in-template' ), $returned['body'] ],
            'A visitor who viewed products renders the page a new visitor would get' );
        expect_same( [ '16,15,14,13,12', '99,16,15,14,13,12' ], [ $header( $returned, 'x-fixture-viewed-first' ), $header( $returned, 'x-fixture-viewed-last' ) ], 'Every plugin sees the own list during template_redirect of a product page' );
        expect_same( 'se-recently-viewed-products=99%2C16%2C15%2C14%2C13%2C12; path=/, woocommerce_recently_viewed=12%7C13%7C14%7C15%7C16%7C99; path=/', $header( $returned, 'set-cookie' ), 'The visitor keeps the own lists, with this product added' );
        $shared = $fetch( '/viewed-product/' );
        expect_same( [ 'HIT', $newcomer['body'], '' ], [ $header( $shared, 'x-ys-cache' ), $shared['body'], $header( $shared, 'set-cookie' ) ], 'Everybody gets that page, without a list' );
        // 只帶著看過的商品、清單只有一件（短到比對不出是誰的值）的訪客也一樣。
        $single = $fetch( '/viewed-single/', [ 'Cookie: se-recently-viewed-products=16' ] );
        expect_same( [ 'MISS', $newcomer['body'], $newcomer['body'] ], [ $header( $single, 'x-ys-cache' ), $single['body'], $stored( '/viewed-single/' )['html'] ?? null ], 'A visitor with nothing but one viewed product' );
        // 只有商品頁的外掛要讀清單（加上目前的商品）：其他頁面從頭到尾都看不到，訪客的清單也沒有被改掉。
        $category = $fetch( '/viewed-category/', $history );
        expect_same( [ 'MISS', '-', '-', '', $newcomer['body'], $newcomer['body'] ], [ $header( $category, 'x-ys-cache' ), $header( $category, 'x-fixture-viewed-first' ), $header( $category, 'x-fixture-viewed-last' ),
            $header( $category, 'set-cookie' ), $category['body'], $stored( '/viewed-category/' )['html'] ?? null ], 'No plugin sees the list on other pages' );
        $array = $fetch( '/viewed-category-array/', [ 'Cookie: se-recently-viewed-products[0]=16' ] );
        expect_same( [ 'MISS', 200, $newcomer['body'] ], [ $header( $array, 'x-ys-cache' ), $array['status'], $array['body'] ], 'A list that is not a string' );
        // 不會存的頁面照舊印出訪客自己的清單，連外掛剛加進去的這件商品也在：帶著寫入端不接受的 cookie 的、在 wp 階段就知道不存的（404），
        // 與在 template_redirect 才知道的。
        $ownLists = '"recentlyViewedProducts":"99,16,15,14,13,12"};</script><ul class="viewed">12|13|14|15|16|99</ul>';
        foreach ( [ '/viewed-unknown/' => [ 'A render with an unknown cookie', [ $history[0] . '; fixture_state=1' ], '99,16,15,14,13,12' ],
            '/viewed-missing/' => [ 'A page that was not found', $history, '99,16,15,14,13,12' ],
            '/viewed-late-exclusion/' => [ 'A page that a plugin excludes in template_redirect', $history, '-' ] ] as $path => [ $label, $extra, $template ] ) {
            $own = $fetch( $path, $extra );
            $bypassed( $own, $label );
            expect_same( $template, $header( $own, 'x-fixture-viewed-in-template' ), $label . ' hides the lists only as long as it may be stored' );
            expect_same( [ true, null ], [ str_contains( $own['body'], $ownLists ), $stored( $path ) ], $label . ' shows the visitor\'s own lists and is not stored' );
            expect_same( 'se-recently-viewed-products=99%2C16%2C15%2C14%2C13%2C12; path=/, woocommerce_recently_viewed=12%7C13%7C14%7C15%7C16%7C99; path=/', $header( $own, 'set-cookie' ), $label . ' also adds this product to the lists' );
        }
        // 外掛更早就讀走清單、之後才印出來：頁面印著這位訪客的值，不寫入。
        $bypassed( $fetch( '/viewed-remembered/', $history ), 'A page that still prints the list of the visitor' );
        expect_same( null, $stored( '/viewed-remembered/' ), 'A page that still prints the list of the visitor is not stored' );
        // 兩三件商品的清單很短，一般的比對（12 個字以上）認不出來：整串另外比。外掛把目前的商品寫進 $_COOKIE 之後，送來的與加過的清單都算。
        // 外掛換一種寫法印出來也算：倒過來、陣列、加引號、放在網址裡。
        // 別的數字裡剛好有這一段、或只看過一件（單獨的商品編號，頁面上到處都有）時照常存；編號隔得很遠（印成商品）的認不出來。
        foreach ( [ [ '16,15', '16,15', false, 'the short list' ], [ '16,99', '99,16', false, 'the short list with this product moved to the front' ], [ '16,15', '116,15', true, 'another list that ends alike' ],
            [ '16,15', '[15, 16]', false, 'the short list the other way round' ], [ '16,15,14', '["16","15","14"]', false, 'the list with every number in quotes' ],
            [ '16,15', '/?ids=16%7C15', false, 'the short list in an address' ], [ '16,15', '16</li><li class="product">15', true, 'the numbers far apart' ],
            [ '16,15', "'16','15'", false, 'the short list with the quotes escaped' ],
            [ '16,15,14', '16,14,15', true, 'the same products in another order' ], [ '16,15', '15,160', true, 'another list that starts alike the other way round' ],
            [ '16,15', '16,150', true, 'another list that starts alike' ], [ '16', '16', true, 'one product' ],
            [ '16', '99,16', false, 'the list of one product with this product added' ],
            [ 'A16;B15;C14;D13', 'A16;B15;C14;D13', false, 'a list that is not made of product numbers' ] ] as [ $sent, $printed, $expected, $label ] ) {
            $short = $fetch( '/viewed-remembered/', [ 'Cookie: se-recently-viewed-products=' . rawurlencode( $sent ), 'X-Fixture-Printed-List: ' . $printed ] );
            expect_same( [ $expected ? 'MISS' : 'BYPASS', $expected ], [ $header( $short, 'x-ys-cache' ), is_array( $stored( '/viewed-remembered/' ) ) ], 'A page that prints ' . $label );
            expect_same( 'ok', $fetch( '/__purge-page/?' . http_build_query( [ 'path' => '/viewed-remembered/' ] ) )['body'], 'Clear it again' );
            $nextSecond();
        }
        foreach ( [ '/pys-cleanup/' => 'A PixelYourSite list cookie deletion', '/consent-cookie/' => 'A filter-approved cookie' ] as $path => $label ) {
            expect_same( 'MISS', $header( $fetch( $path ), 'x-ys-cache' ), $label . ' renders as a candidate' );
            expect_same( true, is_array( $stored( $path ) ), $label . ' does not block the write' );
        }
        // 外掛在 template_include 自己印完整頁，再交回 false 或 null，不讓佈景載入樣板：照常快取。樣板弄丟、什麼都沒印的不寫入。
        foreach ( [ 'false', 'null', 'empty', 'array' ] as $kind ) {
            $printed = $fetch( '/printed-template-' . $kind . '/' );
            expect_same( fixture_page( '<p>外掛自己印的頁面</p>' ), $printed['body'], 'The visitor gets the page that a plugin printed, template ' . $kind );
            expect_same( [ 'MISS', 'HIT' ], [ $header( $printed, 'x-ys-cache' ), $header( $fetch( '/printed-template-' . $kind . '/' ), 'x-ys-cache' ) ],
                'A page that a plugin printed itself is stored, template ' . $kind );
            $lost = $fetch( '/lost-template-' . $kind . '/' );
            expect_same( [ '', null ], [ $lost['body'], $stored( '/lost-template-' . $kind . '/' ) ], 'An empty page is never stored, template ' . $kind );
        }
        // 先快取：渲染時才開的工作階段不影響頁面，cookie 只給觸發渲染的訪客，不存入共用副本。
        $sessionCookie = $fetch( '/session-cookie/' );
        expect_same( 'MISS', $header( $sessionCookie, 'x-ys-cache' ), 'A render that starts a PHP session is still a candidate' );
        expect_same( true, str_starts_with( $header( $sessionCookie, 'set-cookie' ), 'PHPSESSID=' ), 'The rendering visitor still receives the session cookie' );
        expect_same( true, is_array( $stored( '/session-cookie/' ) ), 'A new session cookie no longer blocks the write' );
        $sessionHit = $fetch( '/session-cookie/' );
        expect_same( 'HIT', $header( $sessionHit, 'x-ys-cache' ), 'Later visitors get the shared page' );
        expect_same( '', $header( $sessionHit, 'set-cookie' ), 'The shared copy never hands out the session cookie' );
        // 要寫入的渲染不帶觸發者的 Referer（與預載相同）：WPForms 的 url_referer 在共用副本中是空的，頁面照常快取。
        $formReferer = $fetch( '/wpforms-page/', [ 'Referer: https://store.example.test/?s=private-search-term' ] );
        expect_same( 'MISS', $header( $formReferer, 'x-ys-cache' ), 'A page with a WPForms form, also in its post content, renders as a candidate' );
        $formEntry = $stored( '/wpforms-page/' );
        expect_same( true, is_array( $formEntry ) && str_contains( $formEntry['html'], 'name="url_referer" value=""' ) && ! str_contains( $formEntry['html'], 'private-search-term' ),
            'The shared copy carries no Referer from the visitor who triggered the render' );
        $formHit = $fetch( '/wpforms-page/' );
        expect_same( [ 'HIT', false ], [ $header( $formHit, 'x-ys-cache' ), str_contains( $formHit['body'], 'private-search-term' ) ], 'Later visitors never see that Referer' );
        foreach ( [
            '/ys-cart-session/' => 'A YS CART session minted with an empty cart',
            '/woo-minted-session/' => 'A WooCommerce session minted with an empty cart',
            '/woo-early-session/' => 'A WooCommerce session minted before the template with an empty cart',
            '/session-real/' => 'A page whose plugin really opens a PHP session',
        ] as $path => $label ) {
            $first = $fetch( $path );
            expect_same( 'MISS', $header( $first, 'x-ys-cache' ), $label . ' renders as a candidate' );
            expect_same( '', $header( $first, 'pragma' ) . $header( $first, 'expires' ), $label . ' sends no session cache-limiter headers' );
            expect_same( true, is_array( $stored( $path ) ), $label . ' is cached' );
            $again = $fetch( $path );
            expect_same( [ 'HIT', '' ], [ $header( $again, 'x-ys-cache' ), $header( $again, 'set-cookie' ) ], $label . ' is served early without a cookie' );
        }

        // 寫入端留住整頁：渲染中才建立的 YS CART 工作階段，同一個回應就拿到空購物車標記，訪客的下一頁由讀取器送出。
        $session = '0f0e0d0c0b0a09080706050403020100';
        $marked = [ 'ys_ec_session=' . $session, 'ys_cache_empty_cart=' . YangSheep\Cache\YSCacheEarlyRequest::emptyCartMarker( $session ) ];
        $sent = static fn ( array $response ): array => array_map( static fn ( string $line ): string => explode( ';', $line )[0], $response['headers']['set-cookie'] ?? [] );
        foreach ( [
            '/ys-cart-session-header/' => [ 'MISS', $marked, 'A session made in the header' ],
            '/ys-cart-session-footer/' => [ 'MISS', $marked, 'A session made in the footer' ],
            '/ys-cart-session-items/' => [ 'BYPASS', [ $marked[0], 'ys_cache_empty_cart=deleted' ], 'A session that already has items' ],
            // 不寫入的頁面沒有留住：標頭在渲染途中就送出，標記由下一個回應補上。
            '/ys-cart-session-header/?ysck=1' => [ 'BYPASS', [ $marked[0] ], 'A page that is not held back' ],
        ] as $url => [ $state, $cookies, $label ] ) {
            $response = $fetch( $url );
            expect_same( [ $state, $cookies ], [ $header( $response, 'x-ys-cache' ), $sent( $response ) ], $label );
        }
        foreach ( [ '/ys-cart-session-header/', '/ys-cart-session-footer/' ] as $url ) {
            $next = $fetch( $url, [ 'Cookie: ' . implode( '; ', $marked ) ] );
            expect_same( [ 'HIT', [] ], [ $header( $next, 'x-ys-cache' ), $sent( $next ) ], 'The next page of that visitor comes from the cache, without cookies' );
        }
        $bypassed( $fetch( '/ys-cart-session-header/', [ 'Cookie: ' . $marked[0] ] ), 'A session without the marker' );

        // 購物車有商品的訪客能不能看這一份，由 YS CART 決定（ys_ec_page_cache_cart_visitors），頁面上也要有它更新件數的腳本。記的是這一頁本身的事，
        // 與設定開不開無關。它的回呼出錯時頁面照常存，只是不給他們看。
        foreach ( [ '/for-shoppers-yes/' => [ 'yes', true ], '/for-shoppers-old/' => [ '', false ], '/for-shoppers-word/' => [ 'word', false ], '/for-shoppers-no-script/' => [ 'yes', false ],
            '/for-shoppers-throw/' => [ 'throw', false ] ] as $path => [ $says, $expected ] ) {
            $first = $fetch( $path, $says === '' ? [] : [ 'X-Fixture-Shoppers: ' . $says ] );
            expect_same( [ 'MISS', $expected ], [ $header( $first, 'x-ys-cache' ), $stored( $path )['carts'] ?? null ], 'Which copies shoppers may get: ' . $path );
        }
        // 從讀取到寫入走一遍（這裡的設定是開著的）：為有商品的訪客產生的頁面印著他的件數，一律不存，網站用篩選器加了 ys_ec_ 也一樣。別人存好之後，
        // 他拿到的是同一份。
        $shopper = [ 'Cookie: _ga=GA1.1.1.1; ys_ec_session=0f0e0d0c0b0a09080706050403020100; ys_ec_cart_mark=a1b2c3d4e5f60718.1798076626123.2', 'X-Fixture-Shoppers: yes' ];
        $count = static fn ( array $response ): array => [ $header( $response, 'x-ys-cache' ), $header( $response, 'x-ys-cache-early' ), preg_match( '~<p>(\d) 件</p>~', $response['body'], $items ) ? $items[1] : null ];
        foreach ( [ 'as usual' => [], 'also when the site allows its cookies' => [ 'X-Fixture-Writer-Prefix: ys_ec_' ] ] as $case => $site ) {
            expect_same( [ [ 'BYPASS', 'miss', '2' ], null ], [ $count( $fetch( '/for-shoppers-flow/', [ ...$shopper, ...$site ] ) ), $stored( '/for-shoppers-flow/' ) ], 'A page that was made for a shopper is not stored: ' . $case );
        }
        expect_same( [ 'MISS', 'miss', '0' ], $count( $fetch( '/for-shoppers-flow/', [ 'X-Fixture-Shoppers: yes' ] ) ), 'Another visitor fills the cache' );
        expect_same( [ [ 'HIT', '', '0' ], [ 'HIT', '', '0' ] ], [ $count( $fetch( '/for-shoppers-flow/', $shopper ) ), $count( $fetch( '/for-shoppers-flow/' ) ) ], 'The shopper gets the same copy as everyone else' );

        // 請求帶來的訪客身分印在頁面上時不寫入；沒有這些值的渲染（無 cookie 的訪客或預載）照常寫入。
        $bypassed( $fetch( '/form-identity/', [ 'Cookie: _ga=GA1.1.111111111.1700000000' ] ), 'A form that prints the visitor\'s analytics cookie' );
        expect_same( null, $stored( '/form-identity/' ), 'A render with a printed analytics cookie is not stored' );
        expect_same( 'MISS', $header( $fetch( '/form-identity/' ), 'x-ys-cache' ), 'A cookieless render of the same page is a candidate' );
        expect_same( true, is_array( $stored( '/form-identity/' ) ), 'The cookieless render of that page is stored' );
        $bypassed( $fetch( '/form-ip/', [ 'CF-Connecting-IP: 198.51.100.23' ] ), 'A form that prints the visitor\'s IP address' );
        expect_same( null, $stored( '/form-ip/' ), 'A render with a printed client IP is not stored' );
        expect_same( 'MISS', $header( $fetch( '/form-ip/', [ 'X-YS-Cache-Preload: fixture', 'CF-Connecting-IP: 203.0.113.10' ] ), 'x-ys-cache' ), 'Preload renders that page with the address of the server' );
        expect_same( true, is_array( $stored( '/form-ip/' ) ), 'The address of the server is not a visitor\'s, so that render is stored' );
        // 外掛把這一頁自己的網址記進 cookie 再印出來：訪客與預載的渲染都照常寫入。印出這位訪客的上一頁時不寫入。
        expect_same( [ 'MISS', 'HIT' ], [ $header( $fetch( '/remembers-page/' ), 'x-ys-cache' ), $header( $fetch( '/remembers-page/' ), 'x-ys-cache' ) ], 'A page that prints its own address from a cookie is cached' );
        expect_same( [ 'MISS', 'HIT' ], [ $header( $fetch( '/remembers-page-preloaded/', [ 'X-YS-Cache-Preload: fixture' ] ), 'x-ys-cache' ), $header( $fetch( '/remembers-page-preloaded/' ), 'x-ys-cache' ) ],
            'Preload stores a page that prints its own address from a cookie' );
        $bypassed( $fetch( '/remembers-referer/', [ 'Referer: https://' . FIXTURE_HOST . '/members/jane-doe/' ] ), 'A page that prints the previous page of that visitor' );
        expect_same( null, $stored( '/remembers-referer/' ), 'A render with the previous page of that visitor is not stored' );
        // 讀取端先關掉 session 的快取限制器，看到的禁止快取標頭一定是外掛自己送的，不論與 session_start() 的先後。
        foreach ( [
            '/reflected-cookie/' => 'A page that prints the new cookie value',
            '/state-cookie/' => 'A render that fills the cart',
            '/ys-cart-session-items/' => 'A YS CART session that already has items',
            '/woo-minted-nonce/' => 'A WooCommerce nonce bound to the new session',
            '/woo-minted-cart-token/' => 'A Store API Cart-Token for the new WooCommerce session',
            '/session-token/' => 'A token kept in the PHP session and printed in the page',
            '/jfb-csrf/' => 'A JetFormBuilder CSRF token bound to the rendering visitor',
            '/wordpress-nocache/' => 'A plugin calling nocache_headers()',
            '/nocache-then-session/' => 'nocache_headers() followed by a plugin opening a session',
            '/session-then-private/' => 'A private header sent after a plugin opened a session',
            '/session-limiter/' => 'A plugin that sends the session no-cache headers itself',
        ] as $path => $label ) {
            $bypassed( $fetch( $path ), $label );
            expect_same( null, $stored( $path ), $label . ' is not stored' );
        }

        // 外掛自行宣告不可快取、頁面類型與排除規則。
        $latePrivate = $fetch( '/late-private/' );
        expect_same( 'BYPASS', $header( $latePrivate, 'x-ys-cache' ), 'A late private header blocks the write' );
        expect_same( 'private, no-store', $header( $latePrivate, 'cache-control' ), 'The plugin header is preserved' );
        expect_same( null, $stored( '/late-private/' ), 'Late private pages are not stored' );
        // 渲染開始後才送出的標頭以最後的清單判斷：與能否共用無關的照常寫入，副本只留讀取器會重播的公開標頭。
        $lateMiss = $fetch( '/late-harmless/' );
        $lateHit = $fetch( '/late-harmless/' );
        expect_same( [ 'MISS', 'wp-before-template;dur=53.2', 'HIT', $lateMiss['body'] ],
            [ $header( $lateMiss, 'x-ys-cache' ), $header( $lateMiss, 'server-timing' ), $header( $lateHit, 'x-ys-cache' ), $lateHit['body'] ], 'A page that sends harmless headers while it renders is cached' );
        expect_same( [ 'Content-Type: text/html; charset=UTF-8', 'Strict-Transport-Security: max-age=63072000', 'X-Frame-Options: SAMEORIGIN' ], $stored( '/late-harmless/' )['headers'] ?? null,
            'The copy does not repeat the headers of that render' );
        $fetch( '/late-policy/' );
        expect_same( [ 'HIT', "frame-ancestors 'self'" ], [ $header( $latePolicy = $fetch( '/late-policy/' ), 'x-ys-cache' ), $header( $latePolicy, 'content-security-policy' ) ],
            'A security header sent while the page renders is replayed' );
        foreach ( [ '/late-vary/' => 'A late Vary: Cookie', '/late-type/' => 'A late content type other than HTML', '/late-download/' => 'A late download header',
            '/late-nonce-policy/' => 'A late policy with a nonce', '/late-nocache/' => 'A late Pragma: no-cache',
            '/late-edge-control/' => 'A late header that keeps the page out of a CDN', '/removed-cookie/' => 'A cart cookie that was removed again',
            '/late-vary-mixed/' => 'A late Vary that adds the cookie to the request type' ] as $path => $label ) {
            $bypassed( $fetch( $path ), $label );
            expect_same( null, $stored( $path ), $label . ' is not stored' );
        }
        // 已連線的 Jetpack 在每個前台頁面送出 Vary: accept, content-type：寫入端只存一般瀏覽器請求的 HTML，照常寫入；副本不存這個 Vary，
        // 讀取器命中時送出自己的 Vary: Accept-Encoding。
        foreach ( [ '/vary-jetpack/', '/late-vary-jetpack/' ] as $path ) {
            $jetpackMiss = $fetch( $path );
            $jetpackHit = $fetch( $path );
            expect_same( [ 'MISS', 'HIT', 'Accept-Encoding', $jetpackMiss['body'] ], [ $header( $jetpackMiss, 'x-ys-cache' ), $header( $jetpackHit, 'x-ys-cache' ), $header( $jetpackHit, 'vary' ), $jetpackHit['body'] ],
                'A page with the Vary of a connected Jetpack is cached: ' . $path );
            expect_same( [ 'Content-Type: text/html; charset=UTF-8', 'Strict-Transport-Security: max-age=63072000', 'X-Frame-Options: SAMEORIGIN' ], $stored( $path )['headers'] ?? null,
                'The copy does not keep the Vary of Jetpack: ' . $path );
            // 這個 Vary 表示同一個網址可能依請求的類型回別的格式（ActivityPub 對 JSON 請求回 JSON）：JSON、XML 請求交給 WordPress。
            $data = $fetch( $path, [ 'Accept: application/activity+json, text/html;q=0.1' ] );
            expect_same( [ 'header', false ], [ $header( $data, 'x-ys-cache-early' ), $header( $data, 'x-ys-cache' ) === 'HIT' ],
                'A JSON request for a page that negotiates goes to WordPress: ' . $path );
        }
        // 外部腳本上的固定 nonce（Facebook 嵌入碼）與再送一次的同一行標頭照常寫入，副本只存一行。
        foreach ( [ '/fixed-nonce/' => 'A page with a fixed nonce on an external script', '/repeated-frame/' => 'A page that sends X-Frame-Options twice' ] as $path => $label ) {
            $first = $fetch( $path );
            $second = $fetch( $path );
            expect_same( [ 'MISS', 'HIT', $first['body'], 'SAMEORIGIN' ], [ $header( $first, 'x-ys-cache' ), $header( $second, 'x-ys-cache' ), $second['body'], $header( $second, 'x-frame-options' ) ], $label . ' is cached' );
        }
        // 寫入時才被拒、而且每次都會被拒的回應標成 BYPASS 並恢復 no-store，不會一直顯示 MISS：內嵌腳本帶 nonce、同一個標頭有兩個不同的值、
        // 要瀏覽器清除網站資料。渲染期間被清除這種暫時的拒絕仍是 MISS（見下面的 /purged-during-render/）。
        foreach ( [ '/inline-nonce/' => 'A page whose inline script carries a nonce', '/conflicting-frame/' => 'A page with two different X-Frame-Options',
            '/clear-site-data/' => 'A response that clears site data' ] as $path => $label ) {
            $bypassed( $fetch( $path ), $label );
            expect_same( null, $stored( $path ), $label . ' is not stored' );
        }
        // 外掛自己的 ETag、Last-Modified 不進副本，讀取器命中時送出自己的。
        $validatorsMiss = $fetch( '/validators/' );
        $validatorsHit = $fetch( '/validators/' );
        expect_same( [ 'MISS', '"plugin-0a1b2c"', 'HIT', $validatorsMiss['body'] ],
            [ $header( $validatorsMiss, 'x-ys-cache' ), $header( $validatorsMiss, 'etag' ), $header( $validatorsHit, 'x-ys-cache' ), $validatorsHit['body'] ], 'A page with a plugin\'s own validators is cached' );
        expect_same( [ 1, 1, false, false ], [ count( $validatorsHit['headers']['etag'] ?? [] ), count( $validatorsHit['headers']['last-modified'] ?? [] ),
            str_contains( $header( $validatorsHit, 'etag' ), 'plugin' ), $header( $validatorsHit, 'last-modified' ) === 'Wed, 02 Dec 2026 08:00:00 GMT' ], 'Hits carry only the validators of the copy' );
        // ys_cache_allow_html 的回呼丟出例外：這次不寫入，頁面完整送出，之後的 shutdown 工作照常執行。
        $thrown = $fetch( '/throwing-filter/', [ 'X-Fixture-Throw-Html: 1' ] );
        $bypassed( $thrown, 'A page whose ys_cache_allow_html callback throws' );
        expect_same( [ 200, true, null, "done\n", 2 ], [ $thrown['status'], str_ends_with( rtrim( $thrown['body'] ), '</html>' ), $stored( '/throwing-filter/' ), (string) @file_get_contents( $root . '/shutdown.log' ),
            $logged() ], 'The page is delivered whole, later shutdown work runs and the error is logged' );
        @unlink( $root . '/shutdown.log' );
        expect_same( 'MISS', $header( $fetch( '/throwing-filter/' ), 'x-ys-cache' ), 'The next request without the failure is stored' );
        $fetch( '/late-guest-nonce/' );
        expect_same( null, $stored( '/late-guest-nonce/' ), 'A page rendered after a plugin gave each guest their own nonce is not stored' );
        foreach ( [
            '/plugin-private/' => 'A response the plugin marked private',
            '/missing/' => 'A 404 page',
            '/private-page/' => 'An excluded path',
            '/allow-request-false/' => 'A request refused by ys_cache_allow_request',
            '/woo-cart/' => 'A WooCommerce cart with items',
            '/woo-notice/' => 'A pending WooCommerce notice',
            '/coming-soon/' => 'A site in coming-soon mode',
            '/coming-soon-store/' => 'A store page in store-only coming-soon mode',
            '/pixel-bot/' => 'A crawler render without tracking code',
            '/pixel-free-bot/' => 'A crawler render without tracking code from the free PixelYourSite',
        ] as $path => $label ) {
            $response = $fetch( $path );
            $bypassed( $response, $label );
            expect_same( null, $stored( $path ), $label . ' is not stored' );
        }
        // 依訪客所在地計稅的商店不寫入。「地理位置（支援頁面快取）」把所在地寫在網址的 ?v=，WooCommerce 只渲染雜湊相符的網址，照常寫入；
        // 網站的程式移除了它的轉址時，沒有 ?v= 的網址也會渲染，看不出是哪裡的含稅價，不寫入。
        $bypassed( $fetch( '/woo-geo/', [ 'X-Fixture-Customer-Address: geolocation' ] ), 'A store that taxes by the visitor\'s location' );
        foreach ( [ 'WOOCS', 'WOOMULTI_CURRENCY', 'WOOMULTI_CURRENCY_F', 'WC_Aelia_CurrencySwitcher', 'WCPBC_Pricing_Zones', 'WC_Product_Price_Based_Country',
            'YITH_WCMCS_VERSION' ] as $currency ) {
            $bypassed( $fetch( '/woo-geo/', [ 'X-Fixture-Currency: ' . $currency ] ), 'A store that shows prices in the visitor\'s currency (' . $currency . ')' );
        }
        expect_same( null, $stored( '/woo-geo/' ), 'A store that taxes by the visitor\'s location is not stored' );
        foreach ( [ 'v=84de8e2b14bb', 'color=red&v=84de8e2b14bb' ] as $query ) {
            expect_same( 'MISS', $header( $fetch( '/woo-geo-hash/?' . $query, [ 'X-Fixture-Customer-Address: geolocation_ajax' ] ), 'x-ys-cache' ), 'A taxed store that keeps the location in ?v= is a candidate (' . $query . ')' );
            expect_same( true, is_array( $stored( '/woo-geo-hash/', 'd', $query ) ), 'A taxed store that keeps the location in ?v= is stored (' . $query . ')' );
        }
        foreach ( [ '', 'color=red', 'rev=2' ] as $query ) {
            $bypassed( $fetch( '/woo-geo-hash/' . ( $query === '' ? '' : '?' . $query ), [ 'X-Fixture-Customer-Address: geolocation_ajax' ] ), 'A taxed page whose address does not name the location (' . $query . ')' );
            expect_same( null, $stored( '/woo-geo-hash/', 'd', $query ), 'A taxed page whose address does not name the location is not stored (' . $query . ')' );
        }
        expect_same( 404, $fetch( '/missing/' )['status'], 'The 404 status is preserved' );
        foreach ( [ '/woo-clean/' => 'An empty WooCommerce cart', '/coming-soon-blog/' => 'A non-store page in store-only coming-soon mode',
            '/pixel-bot-tracked/' => 'A crawler render that kept the tracking code' ] as $path => $label ) {
            expect_same( 'MISS', $header( $fetch( $path ), 'x-ys-cache' ), $label . ' is a candidate' );
            expect_same( true, is_array( $stored( $path ) ), $label . ' is stored' );
        }
        // 頁面裡其他外掛的 nonce 有效期較短：這一頁的壽命跟著縮短，其他頁面不受影響；有效期太短就不寫入。
        foreach ( [ 0 => 'A form page without a shorter nonce', 7200 => 'A form whose nonce action lives two hours', -1 => 'A form whose nonce lifetime is not a positive number' ] as $life => $label ) {
            expect_same( 'ok', $fetch( '/__purge-page/?' . http_build_query( [ 'path' => '/fluent-form/' ] ) )['body'], $label . ': purge the form page' );
            $nextSecond();
            $before = time();
            $formReply = $fetch( '/fluent-form/', $life === 0 ? [] : [ 'X-Fixture-Nonce: fluentform-submit-form=' . $life ] );
            // 兩小時：到目前這一小時結束，或 55 分鐘，取較長的。
            $expected = $life === 0 ? 36000 : ( $life < 0 ? 0 : max( 3300, (int) ceil( $before / 3600 ) * 3600 - $before - 2 ) );
            $ttl = $stored( '/fluent-form/' )['ttl'] ?? 0;
            expect_same( [ $expected === 0 ? 'BYPASS' : 'MISS', true ], [ $header( $formReply, 'x-ys-cache' ), abs( $ttl - $expected ) <= 3 || ( $life > 0 && $ttl >= 3300 && $ttl <= 3600 ) ],
                $label . ' decides how long the page is stored (' . $ttl . ')' );
        }
        // 網站開啟表單的 nonce 驗證：只存到目前這個半週期結束，最後一刻打開的頁面仍有至少一半的有效期。
        expect_same( 'ok', $fetch( '/__purge-page/?' . http_build_query( [ 'path' => '/fluent-form/' ] ) )['body'], 'Purge the form page before the verification check' );
        $nextSecond();
        $before = time();
        $fetch( '/fluent-form/', [ 'X-Fixture-Nonce: fluentform-submit-form=80000', 'X-Fixture-Verify-Forms: 1' ] );
        $verifiedForm = $stored( '/fluent-form/' );
        $left = (int) ( ceil( $before / 40000 ) * 40000 ) - $before - 2;
        expect_same( true, $left < 60 || ( is_array( $verifiedForm ) && abs( $verifiedForm['ttl'] - min( 36000, $left ) ) <= 5 ), 'A verified form is stored until its nonce period ends' );
        $bypassed( $fetch( '/nonce-expiring/' ), 'A page whose nonces would expire within the lifetime' );
        expect_same( null, $stored( '/nonce-expiring/' ), 'Never store a page whose nonces would expire first' );
        foreach ( [ '/vary-cookie/' => 'A page that varies by cookie', '/redirect-header/' => 'A response with a Location header' ] as $path => $label ) {
            $bypassed( $fetch( $path ), $label );
            expect_same( null, $stored( $path ), $label . ' is not stored' );
        }
        expect_same( 'MISS', $header( $fetch( '/purged-during-render/' ), 'x-ys-cache' ), 'A purge during the render' );
        expect_same( null, $stored( '/purged-during-render/' ), 'A render that started before a purge is discarded' );
        // 另一個請求正在寫入（鎖被占住）：這次寫不進去，但下一次請求就會寫入，所以維持 MISS，不標成 BYPASS。
        $lock = fopen( $fetch( '/__early-directory/' )['body'] . '/.lock', 'r+b' );
        expect_same( true, flock( $lock, LOCK_EX ), 'Hold the early store lock as a request that is writing' );
        $busy = $fetch( '/lock-busy/' );
        flock( $lock, LOCK_UN );
        fclose( $lock );
        expect_same( [ 'MISS', null ], [ $header( $busy, 'x-ys-cache' ), $stored( '/lock-busy/' ) ], 'A busy lock leaves the page a candidate' );
        expect_same( [ 'MISS', true ], [ $header( $fetch( '/lock-busy/' ), 'x-ys-cache' ), is_array( $stored( '/lock-busy/' ) ) ], 'The next request stores the page' );

        // PixelYourSite：共用版本移除 noscript eid，當次回應保留。
        $pixelMiss = $fetch( '/pixel-ajax/' );
        expect_same( 'MISS', $header( $pixelMiss, 'x-ys-cache' ), 'AJAX-mode PixelYourSite pages are candidates' );
        expect_same( [ 'yes', '' ], [ $header( $pixelMiss, 'x-fixture-pys-skip-session' ), $header( $pixelMiss, 'x-fixture-pys-action-removed' ) ],
            'A PixelYourSite that reads pys_skip_session skips its session through the filter and keeps its action' );
        expect_same( true, str_contains( $pixelMiss['body'], '&eid=123456789012345' ), 'The visitor who triggered the render keeps the event id' );
        $pixelHit = $fetch( '/pixel-ajax/' );
        expect_same( 'HIT', $header( $pixelHit, 'x-ys-cache' ), 'Serve the PixelYourSite page early' );
        expect_same( true, str_contains( $pixelHit['body'], '&eid=123456789012345' ), 'The shared copy keeps the PixelYourSite output unchanged' );
        expect_same( true, str_contains( $pixelHit['body'], 'var pysOptions' ), 'The shared copy keeps the browser event configuration' );

        // 站方在 PixelYourSite 封鎖自己的 IP（不追蹤自己）：自己開的頁面沒有追蹤程式碼，不能給其他訪客。
        $office = [ 'X-Forwarded-For: 198.51.100.77' ];
        $untracked = $fetch( '/pixel-blocked/', $office );
        $bypassed( $untracked, 'A page without tracking code for an address the store blocked in PixelYourSite' );
        expect_same( [ false, null ], [ str_contains( $untracked['body'], 'pysOptions' ), $stored( '/pixel-blocked/' ) ], 'A page without tracking code for a blocked address is not stored' );
        $trackedMiss = $fetch( '/pixel-blocked/' );
        expect_same( [ 'MISS', true, 'HIT' ], [ $header( $trackedMiss, 'x-ys-cache' ), str_contains( $trackedMiss['body'], 'pysOptions' ), $header( $fetch( '/pixel-blocked/', $office ), 'x-ys-cache' ) ],
            'The next visitor stores the page with its tracking code' );

        // PixelYourSite 不論設定都照常快取；公開表單頁不進早期快取，交給 WordPress 內的本機快取。
        expect_same( 'MISS', $header( $fetch( '/pixel-server/' ), 'x-ys-cache' ), 'Render-time server-event pages are candidates' );
        expect_same( true, is_array( $stored( '/pixel-server/' ) ), 'PixelYourSite settings do not block caching' );
        $contact = $fetch( '/contact/' );
        expect_same( 200, $contact['status'], 'The public form page renders' );
        expect_same( null, $stored( '/contact/' ), 'A public form path is never written to the early store' );

        // TranslatePress 非預設語言寫入翻譯後的 HTML。
        $translated = $fetch( '/en/translated/' );
        expect_same( 'MISS', $header( $translated, 'x-ys-cache' ), 'Translated pages are candidates' );
        expect_same( true, str_contains( $translated['body'], 'Translated content' ), 'The visitor receives the translation' );
        $translatedHit = $fetch( '/en/translated/' );
        expect_same( 'HIT', $header( $translatedHit, 'x-ys-cache' ), 'Serve the translated page early' );
        expect_same( true, str_contains( $translatedHit['body'], 'Translated content' ) && ! str_contains( $translatedHit['body'], '原始內容' ), 'Store the translated HTML, not the source language' );
        // 頁面裡的 HTML 片段、以文字顯示的完整 HTML 文件與 JSON-LD 的值各自翻譯時也套用 trp_translated_html：寫入的是整頁，不是其中一段。
        foreach ( [ '/en/translated-code/' => 'an HTML fragment shown as text', '/en/translated-document/' => 'an HTML document shown as text',
            '/en/translated-json/' => 'translated JSON-LD values' ] as $path => $label ) {
            $translated = $fetch( $path );
            expect_same( 'MISS', $header( $translated, 'x-ys-cache' ), 'A translated page with ' . $label . ' is a candidate' );
            expect_same( true, str_contains( $translated['body'], '<p>Translated content</p>' ), 'The visitor receives the translated page with ' . $label );
            $translatedHit = $fetch( $path );
            expect_same( [ 'HIT', $translated['body'] ], [ $header( $translatedHit, 'x-ys-cache' ), $translatedHit['body'] ], 'Store the whole translated page with ' . $label );
        }

        // SEO Pack 的自動翻譯 slug：第一次以原文 slug 開啟翻譯頁時，在這次渲染裡翻譯並存下 slug，之後 TranslatePress 把這個網址轉到
        // 翻譯後的 slug，內容變更時也只清翻譯後的網址。這次渲染寫入的話，原文 slug 的網址會一直送出這份舊頁面，文章下架後也看得到。
        file_put_contents( $root . '/events.log', '' );
        foreach ( [ '/en/slug-new/' => [ 'a slug', '/en/fresh-slug/' ], '/en/slug-legacy/' => [ 'a slug with the legacy SEO Pack', '/en/old-pack-slug/' ],
            '/en/slug-legacy-term/' => [ 'the slug of a category with the legacy SEO Pack', '/en/old-pack-term/' ] ] as $path => [ $label, $target ] ) {
            $first = $fetch( $path );
            expect_same( [ 200, true, null ], [ $first['status'], str_contains( $first['body'], 'Translated content' ), $stored( $path ) ], 'The render that translates ' . $label . ' is not stored' );
            $next = $fetch( $path );
            expect_same( [ 301, 'https://' . FIXTURE_HOST . $target ], [ $next['status'], $header( $next, 'location' ) ], 'TranslatePress redirects the original address once it translated ' . $label );
        }
        expect_same( '', (string) file_get_contents( $root . '/events.log' ), 'An address that only redirects from now on is not preloaded' );
        // 翻譯服務故障時，頁面以原文 slug 寫入。之後手機的渲染翻譯了 slug：桌機那一份也清除，不會留在已經轉址的網址上。
        $fetch( '/en/slug-late/', [ 'X-Fixture-No-Engine: 1' ] );
        expect_same( 'HIT', $header( $fetch( '/en/slug-late/' ), 'x-ys-cache' ), 'A page is stored at its original slug while the translation service is down' );
        expect_same( 200, $fetch( '/en/slug-late/', [ 'User-Agent: ' . FIXTURE_PHONE ] )['status'], 'A phone opens the page after the translation service is back' );
        expect_same( [ null, null, 301 ], [ $stored( '/en/slug-late/' ), $stored( '/en/slug-late/', 'm' ), $fetch( '/en/slug-late/' )['status'] ],
            'Translating the slug also clears the copy for the other device type' );
        // 不會轉址的照常寫入：翻譯後與原文相同，或 SEO Pack 存不下來（每次渲染都重新翻譯，不能因此永遠不快取）。
        foreach ( [ '/en/slug-kept/' => 'a translated slug that equals the original', '/en/slug-unsaved/' => 'a slug that TranslatePress cannot save',
            '/en/slug-legacy-empty/' => 'a slug whose translation is empty in the legacy SEO Pack',
            '/en/slug-legacy-archive/' => 'a tag archive whose base slug the legacy SEO Pack translates again on every render' ] as $path => $label ) {
            expect_same( [ 'MISS', 'HIT' ], [ $header( $fetch( $path ), 'x-ys-cache' ), $header( $fetch( $path ), 'x-ys-cache' ) ], 'Store a page with ' . $label );
        }

        // 自動翻譯預設不替爬蟲翻譯：爬蟲先開到有新文字的頁面時，那些文字仍是原文，不給其他訪客。一般訪客的渲染寫入後，爬蟲照常拿到它。
        $crawler = [ 'User-Agent: Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ];
        $untranslated = $fetch( '/en/auto-new/', $crawler );
        $bypassed( $untranslated, 'A translated page that a crawler opens first while TranslatePress translates automatically' );
        expect_same( [ true, null ], [ str_contains( $untranslated['body'], '原始內容' ), $stored( '/en/auto-new/' ) ], 'Text that TranslatePress left untranslated for a crawler is not stored' );
        $autoMiss = $fetch( '/en/auto-new/' );
        $autoHit = $fetch( '/en/auto-new/', $crawler );
        expect_same( [ 'MISS', 'HIT', true ], [ $header( $autoMiss, 'x-ys-cache' ), $header( $autoHit, 'x-ys-cache' ), str_contains( $autoHit['body'], 'Translated content' ) ],
            'The next visitor stores the translated page, which crawlers receive as well' );
        foreach ( [ '/en/auto-any/' => 'when crawlers may trigger translations', '/en/crawled/' => 'without automatic translation', '/crawled/' => 'after TranslatePress was deactivated' ] as $path => $label ) {
            expect_same( 'MISS', $header( $fetch( $path, $crawler ), 'x-ys-cache' ), 'A crawler render is a candidate ' . $label );
            expect_same( true, is_array( $stored( $path ) ), 'A crawler render is stored ' . $label );
        }

        // 同意聲明外掛不對爬蟲顯示聲明（Cookie Notice），或不替爬蟲封鎖追蹤腳本（iubenda）：爬蟲的頁面不寫入。一般訪客的頁面寫入後，
        // 爬蟲照常拿到它。
        $noBanner = $fetch( '/consent-banner/', $crawler );
        $bypassed( $noBanner, 'A page whose cookie notice was left out for a crawler' );
        expect_same( [ false, null ], [ str_contains( $noBanner['body'], 'cookie-notice' ), $stored( '/consent-banner/' ) ], 'A page without its cookie notice is not stored' );
        $bannerMiss = $fetch( '/consent-banner/' );
        $bannerHit = $fetch( '/consent-banner/', $crawler );
        expect_same( [ 'MISS', 'HIT', true, $bannerMiss['body'] ], [ $header( $bannerMiss, 'x-ys-cache' ), $header( $bannerHit, 'x-ys-cache' ), str_contains( $bannerHit['body'], 'cookie-notice' ), $bannerHit['body'] ],
            'The next visitor stores the page with its cookie notice, which crawlers receive as well' );

        // Polylang：網址與內容都沒有語言的頁面，依訪客的 cookie 或瀏覽器語言決定語言。副本只存預設語言，而且只送給也會看到預設語言的訪客；
        // 偏好其他語言的訪客每次都由 Polylang 決定，他們的頁面不寫入。
        $chinese = [ 'Accept-Language: zh-TW,zh;q=0.9,en;q=0.8' ];
        $english = [ 'Accept-Language: en-US,en;q=0.9' ];
        $language = static fn ( array $response ): string => preg_match( '~<p lang="(\w*)">~', $response['body'], $match ) ? $match[1] : '';
        $mark = [ 'cookie' => 'pll_language', 'default' => 'zh', 'browser' => [ 'zh' => 'zh-TW', 'en' => 'en-US' ] ];
        foreach ( [ '/pll-product/' => 'an address without a language', '/pll-content/' => 'content without a language' ] as $path => $label ) {
            $first = $fetch( $path, $english );
            $bypassed( $first, 'The language of the first visitor for ' . $label );
            expect_same( [ 'en', null ], [ $language( $first ), $stored( $path ) ], 'That visitor receives the page in English and it is not stored for ' . $label );
            $defaultMiss = $fetch( $path, $chinese );
            $defaultHit = $fetch( $path );
            expect_same( [ 'MISS', 'HIT', 'zh', $mark ], [ $header( $defaultMiss, 'x-ys-cache' ), $header( $defaultHit, 'x-ys-cache' ), $language( $defaultHit ), $stored( $path )['language'] ?? null ],
                'The default language is stored with its mark for ' . $label );
            $other = $fetch( $path, $english );
            expect_same( [ 'language', 'BYPASS', 'en' ], [ $header( $other, 'x-ys-cache-early' ), $header( $other, 'x-ys-cache' ), $language( $other ) ], 'A visitor with another language still receives it for ' . $label );
            expect_same( [ 'HIT', 'zh' ], [ $header( $fetch( $path, $chinese ), 'x-ys-cache' ), $language( $fetch( $path, $chinese ) ) ], 'The stored copy stays in the default language for ' . $label );
        }
        // Polylang 在每一頁記下語言 cookie：回訪的訪客照樣補上快取，cookie 先於瀏覽器語言。
        expect_same( [ 'MISS', 'HIT', 'language' ], [ $header( $fetch( '/pll-returning/', [ 'Cookie: pll_language=zh', ...$english ] ), 'x-ys-cache' ), $header( $fetch( '/pll-returning/', [ 'Cookie: pll_language=zh', ...$english ] ), 'x-ys-cache' ),
            $header( $fetch( '/pll-returning/', [ 'Cookie: pll_language=en', ...$chinese ] ), 'x-ys-cache-early' ) ], 'A returning visitor fills the cache, and the language cookie comes before the browser' );
        // 網址寫著語言的頁面與訪客的偏好無關：照常共用一份。
        expect_same( [ 'MISS', 'HIT', [] ], [ $header( $fetch( '/pll-english/', [ 'Cookie: pll_language=en' ] ), 'x-ys-cache' ), $header( $fetch( '/pll-english/', $chinese ), 'x-ys-cache' ), $stored( '/pll-english/' )['language'] ?? null ],
            'A page with the language in its address is shared with everyone' );
        // 沒有開「偵測瀏覽器語言」：瀏覽器語言不影響，記得其他語言的訪客仍看到那個語言。
        expect_same( [ 'MISS', 'HIT', 'language' ], [ $header( $fetch( '/pll-undetected/', $english ), 'x-ys-cache' ), $header( $fetch( '/pll-undetected/', $english ), 'x-ys-cache' ),
            $header( $fetch( '/pll-undetected/', [ 'Cookie: pll_language=en' ] ), 'x-ys-cache-early' ) ], 'Only the language cookie matters while detection is off' );
        // 每種語言各有網域：網域就決定了語言，首頁也給同一個網域的每一位訪客共用。
        expect_same( [ 'MISS', 'HIT', [] ], [ $header( $fetch( '/pll-domains/', $english ), 'x-ys-cache' ), $header( $fetch( '/pll-domains/', $chinese ), 'x-ys-cache' ), $stored( '/pll-domains/' )['language'] ?? null ],
            'With one domain per language the home page is shared with everyone' );
        // 網站自己命名的語言 cookie。
        expect_same( [ 'MISS', [ 'cookie' => 'site_language' ] + $mark, 'language' ], [ $header( $fetch( '/pll-renamed/', $chinese ), 'x-ys-cache' ), $stored( '/pll-renamed/' )['language'] ?? null,
            $header( $fetch( '/pll-renamed/', [ 'Cookie: site_language=en', ...$chinese ] ), 'x-ys-cache-early' ) ], 'The mark carries the name of the language cookie' );
        // 另一個外掛也決定偏好的語言（例如依國家）：讀取器比對不出來，不寫入。
        $located = $fetch( '/pll-located/', $chinese );
        $bypassed( $located, 'A page whose language another plugin chooses' );
        expect_same( null, $stored( '/pll-located/' ), 'A page whose language another plugin chooses is not stored' );
        // 開著語言偵測的首頁：偏好其他語言的訪客由 Polylang 轉走，其他人看到預設語言。從網站裡點到首頁時 Polylang 不問偏好，副本一樣要標記。
        // Polylang 為了別的快取外掛替這一頁定義 DONOTCACHEPAGE：讀取器自己判斷語言，不需要它。
        $home = [ ...$chinese, 'Referer: https://' . FIXTURE_HOST . '/clean/' ];
        expect_same( [ 302, 'MISS', 'HIT', $mark ], [ $fetch( '/pll-home/', $english )['status'], $header( $fetch( '/pll-home/', $home ), 'x-ys-cache' ), $header( $fetch( '/pll-home/', $chinese ), 'x-ys-cache' ), $stored( '/pll-home/' )['language'] ?? null ],
            'The home page is cached for visitors who prefer the default language' );
        // 首頁的第 2 頁（/page/2/）不問訪客偏好，對每個人都是預設語言；Polylang 照樣替它定義 DONOTCACHEPAGE。
        expect_same( [ 'MISS', 'HIT', [] ], [ $header( $fetch( '/pll-home/page/2/', $english ), 'x-ys-cache' ), $header( $fetch( '/pll-home/page/2/', $chinese ), 'x-ys-cache' ), $stored( '/pll-home/page/2/' )['language'] ?? null ],
            'Further pages of the home page are the same for everyone' );
        // 提前快取不寫入的渲染（依訪客所在地計價）：照 Polylang 的意思不讓別的快取外掛存下首頁。
        expect_same( [ 'yes', 'BYPASS', '' ], [ $header( $denied = $fetch( '/pll-denied-home/', [ 'X-Fixture-Varies-By-Location: 1', ...$home ] ), 'x-fixture-home-not-cached' ), $header( $denied, 'x-ys-cache' ),
            $header( $fetch( '/pll-denied-home/', $home ), 'x-fixture-home-not-cached' ) ], 'Polylang keeps the home page out of other caches when this render is not stored' );
        $redirected = $fetch( '/pll-home/', $english );
        expect_same( [ 302, 'language' ], [ $redirected['status'], $header( $redirected, 'x-ys-cache-early' ) ], 'Other visitors are still redirected from the home page' );
        expect_same( [ 'MISS', 'HIT', [] ], [ $header( $fetch( '/pll-undetected-home/' ), 'x-ys-cache' ), $header( $fetch( '/pll-undetected-home/', [ 'Cookie: pll_language=en' ] ), 'x-ys-cache' ), $stored( '/pll-undetected-home/' )['language'] ?? null ],
            'Without detection the home page is the same for everyone' );

        // 公開版本補上輪播首張圖的 srcset：網站原文由樣板的緩衝處理，翻譯頁在翻譯完成後處理，訪客與快取拿到的相同。
        foreach ( [ '/hero/', '/en/hero/' ] as $path ) {
            $heroMiss = $fetch( $path );
            $heroHit = $fetch( $path );
            expect_same( [ 'HIT', 1, $heroMiss['body'] ], [ $header( $heroHit, 'x-ys-cache' ), substr_count( $heroHit['body'], 'srcset="https://' . FIXTURE_HOST . '/wp-content/uploads/2026/12/hero.jpg 1600w"' ), $heroHit['body'] ],
                'The first carousel image has its responsive sources in ' . $path );
        }

        // 其他外掛在更外層的輸出緩衝最後才改寫頁面：存下的是訪客收到的版本，不是改寫之前的版本。
        $rewritten = '<p>其他外掛最後才改寫：原始內容';
        foreach ( [ '/outer-rewrite/' => 'that another plugin rewrites at the end', '/outer-cleaned/' => 'on a site where a plugin discards stray output',
            '/outer-gzip/' => 'that another plugin compresses', '/outer-gzip-early/' => 'that another plugin marks as compressed before the template',
            '/outer-gzip-length/' => 'that another plugin compresses and sends with its length', '/outer-timing/' => 'to which another plugin adds a Server-Timing header at the end' ] as $path => $label ) {
            $outerMiss = $fetch( $path );
            expect_same( [ 'MISS', true ], [ $header( $outerMiss, 'x-ys-cache' ), str_contains( $outerMiss['body'], $rewritten ) ], 'The visitor receives a page ' . $label );
            $outerHit = $fetch( $path );
            expect_same( [ 'HIT', $outerMiss['body'] ], [ $header( $outerHit, 'x-ys-cache' ), $outerHit['body'] ], 'Store the page ' . $label . ' as the visitor received it' );
        }
        expect_same( false, str_contains( implode( "\n", $stored( '/outer-gzip/' )['headers'] ), 'Content-Encoding' ), 'The stored copy of a compressed page is not marked as compressed' );
        expect_same( 'MISS', $header( $fetch( '/outer-preload/', [ 'X-YS-Cache-Preload: fixture' ] ), 'x-ys-cache' ), 'A preload render that another plugin rewrites is a candidate' );
        expect_same( true, str_contains( $fetch( '/outer-preload/' )['body'], $rewritten ), 'A preloaded page is stored as visitors receive it' );
        // 佈景先送出 <head>（ob_flush）只清空最內層的緩衝：最外層仍拿到整頁。
        $flushedMiss = $fetch( '/flushed-head/' );
        $flushedHit = $fetch( '/flushed-head/' );
        expect_same( [ 'MISS', 'HIT', $flushedMiss['body'] ], [ $header( $flushedMiss, 'x-ys-cache' ), $header( $flushedHit, 'x-ys-cache' ), $flushedHit['body'] ], 'A theme that flushes its head early is cached whole' );
        $lateError = $fetch( '/late-error/' );
        $bypassed( $lateError, 'A page that fails while the template runs' );
        expect_same( [ 500, null ], [ $lateError['status'], $stored( '/late-error/' ) ], 'An error status that the template sets is not stored' );
        $died = $fetch( '/flushed-died/' );
        expect_same( [ 200, true, null ], [ $died['status'], str_contains( $died['body'], 'Error establishing' ), $stored( '/flushed-died/' ) ], 'A page that ends in wp_die() after its headers were sent is not stored' );
        // 外掛關掉所有緩衝後沒有再開：寫入端自己就是最外層。又開了自己的緩衝：看不到最後的版本，不寫入。
        $closedMiss = $fetch( '/outer-closed/' );
        $closedHit = $fetch( '/outer-closed/' );
        expect_same( [ 'MISS', 'HIT', $closedMiss['body'] ], [ $header( $closedMiss, 'x-ys-cache' ), $header( $closedHit, 'x-ys-cache' ), $closedHit['body'] ], 'A site where a plugin closes every output buffer is still cached' );
        $reopened = $fetch( '/outer-closed-reopened/' );
        $bypassed( $reopened, 'A page that a plugin rewrites in a buffer we cannot see' );
        expect_same( [ true, null ], [ str_contains( $reopened['body'], $rewritten ), $stored( '/outer-closed-reopened/' ) ], 'That page is delivered as usual and not stored' );
        // php.ini 開著 output_buffering（預設 4096）時，外掛的迴圈連那一層也關掉，再開自己的：一樣看不到最後的版本，不寫入。沒有再開的照常寫入。
        $probe = stream_socket_server( 'tcp://127.0.0.1:0' );
        $buffered = stream_socket_get_name( $probe, false );
        fclose( $probe );
        $servers[] = $start( $buffered, [ '-d', 'output_buffering=4096' ] );
        $iniReopened = $fetch( '/outer-closed-reopened-ini/', [], false, $buffered );
        $bypassed( $iniReopened, 'A page that a plugin rewrites in a buffer that replaced the one of php.ini' );
        expect_same( [ true, null ], [ str_contains( $iniReopened['body'], $rewritten ), $stored( '/outer-closed-reopened-ini/' ) ], 'That page is delivered as usual and not stored either' );
        foreach ( [ '/outer-closed-ini/' => false, '/outer-rewrite-ini/' => true ] as $path => $changed ) {
            $iniMiss = $fetch( $path, [], false, $buffered );
            $iniHit = $fetch( $path, [], false, $buffered );
            expect_same( [ 'MISS', 'HIT', $changed, $iniMiss['body'] ], [ $header( $iniMiss, 'x-ys-cache' ), $header( $iniHit, 'x-ys-cache' ), str_contains( $iniHit['body'], $rewritten ), $iniHit['body'] ],
                'Pages are cached as delivered while php.ini buffers the output: ' . $path );
        }
        // 標頭與內容都以最後的版本判斷。
        foreach ( [ '/outer-nocache/' => 'A page that another plugin marks as uncacheable at the end', '/outer-donotcache/' => 'A page for which another plugin defines DONOTCACHEPAGE at the end',
            '/outer-visitor/' => 'A page to which another plugin adds the visitor\'s address', '/outer-gzip-cookie/' => 'A compressed page that varies by cookie' ] as $path => $label ) {
            $outer = $fetch( $path, [ 'CF-Connecting-IP: 203.0.113.77' ] );
            $bypassed( $outer, $label );
            expect_same( [ true, null ], [ str_contains( $outer['body'], $rewritten ), $stored( $path ) ], $label . ' is delivered as usual and not stored' );
        }
        // 依瀏覽器的 Accept 決定圖片格式的外掛：共用的頁面用所有瀏覽器都看得到的圖片。
        $fetch( '/outer-webp/', [ 'Accept: text/html,image/avif,image/webp,*/*;q=0.8' ] );
        $webpHit = $fetch( '/outer-webp/' );
        expect_same( [ 'HIT', true ], [ $header( $webpHit, 'x-ys-cache' ), str_contains( $webpHit['body'], '/photo.jpg' ) ], 'A page rendered for a WebP browser is shared with the original images' );
        // iubenda 不替爬蟲與帶著 X-Requested-With 的請求封鎖追蹤腳本。爬蟲的頁面不寫入；LINE、Facebook 在 Android 的內建瀏覽器以這個標頭
        // 帶上 App 的套件名稱，渲染時拿掉它，這位訪客與之後的訪客拿到的頁面相同。
        $unblocked = $fetch( '/outer-consent/', $crawler );
        $bypassed( $unblocked, 'A page whose scripts a consent plugin left alone for a crawler' );
        expect_same( [ false, null ], [ str_contains( $unblocked['body'], $rewritten ), $stored( '/outer-consent/' ) ], 'A page whose scripts were not blocked is not stored' );
        $blockedMiss = $fetch( '/outer-consent/', [ 'X-Requested-With: jp.naver.line.android' ] );
        $blockedHit = $fetch( '/outer-consent/', $crawler );
        expect_same( [ 'MISS', true, 'HIT', $blockedMiss['body'] ], [ $header( $blockedMiss, 'x-ys-cache' ), str_contains( $blockedMiss['body'], $rewritten ), $header( $blockedHit, 'x-ys-cache' ), $blockedHit['body'] ],
            'An in-app browser stores the page that every other visitor receives, with its scripts blocked' );
        // 任何人都能送出 WordPress 當成 JSON 的請求：外掛因此沒有處理的頁面不能給其他訪客；存好的頁面照常送給這種請求。
        $json = [ 'Accept: text/html, application/json' ];
        $negotiated = $fetch( '/outer-negotiated/', $json );
        $bypassed( $negotiated, 'A page rendered for a JSON request' );
        expect_same( [ false, null ], [ str_contains( $negotiated['body'], $rewritten ), $stored( '/outer-negotiated/' ) ], 'The page that another plugin left alone for a JSON request is not stored' );
        $negotiatedMiss = $fetch( '/outer-negotiated/' );
        $negotiatedHit = $fetch( '/outer-negotiated/', $json );
        expect_same( [ 'MISS', 'HIT', true, $negotiatedMiss['body'] ], [ $header( $negotiatedMiss, 'x-ys-cache' ), $header( $negotiatedHit, 'x-ys-cache' ), str_contains( $negotiatedHit['body'], $rewritten ), $negotiatedHit['body'] ],
            'The next visitor receives and stores the whole page, which is served to JSON requests as well' );
        // 超過可存大小的頁面照常完整送出，不寫入。
        $large = $fetch( '/outer-large/' );
        $bypassed( $large, 'A page over the size limit' );
        expect_same( [ true, true, null ], [ strlen( $large['body'] ) > 2097152, str_ends_with( rtrim( $large['body'] ), '</html>' ), $stored( '/outer-large/' ) ], 'A page over the size limit is delivered whole and not stored' );

        // 搜尋結果：預設不快取。開啟「搜尋結果也快取」後每個字詞各存一份，最多一小時；不記給預載。首頁清除時留著，也不影響還在渲染的搜尋。
        $soapSearch = '/?s=%E8%82%A5%E7%9A%82&ct_post_type=post%3Aproduct';
        $soapQuery = 'ct_post_type=post%3aproduct&s=%e8%82%a5%e7%9a%82';
        $plainSearch = $fetch( $soapSearch );
        $bypassed( $plainSearch, 'A search while the option is off' );
        expect_same( [ 'query', null ], [ $header( $plainSearch, 'x-ys-cache-early' ), $stored( '/', 'd', $soapQuery ) ], 'Searches are not cached by default' );
        $cacheSearches = static function ( bool $on, array $more = [] ) use ( $root, $fetch, $nextSecond ): void {
            $rows = json_decode( (string) file_get_contents( $root . '/db.json' ), true );
            $rows['settings'] = json_encode( [ 'cache_search' => $on ] + $more + json_decode( $rows['settings'], true ) );
            file_put_contents( $root . '/db.json', json_encode( $rows ) );
            expect_same( true, json_decode( $fetch( '/__setup/' )['body'], true )['synced'] ?? null, 'Sync the reader after changing the search option' );
            $nextSecond();
        };
        $cacheSearches( true );
        $seenBefore = (string) @file_get_contents( $root . '/seen.log' );
        $searchMiss = $fetch( $soapSearch );
        $searchHit = $fetch( '/?s=%e8%82%a5%e7%9a%82&ct_post_type=post:product&utm_source=line' );
        expect_same( [ 'MISS', 'HIT', $searchMiss['body'], 3600 ], [ $header( $searchMiss, 'x-ys-cache' ), $header( $searchHit, 'x-ys-cache' ), $searchHit['body'], $stored( '/', 'd', $soapQuery )['ttl'] ?? null ],
            'The next visitor who searches for the same words gets the same page for up to an hour' );
        expect_same( $seenBefore, (string) @file_get_contents( $root . '/seen.log' ), 'Searches are not preloaded' );
        expect_same( [ 'MISS', 'MISS', 'HIT' ], [ $header( $fetch( '/?s=oil' ), 'x-ys-cache' ), $header( $fetch( '/page/2/?s=oil' ), 'x-ys-cache' ), $header( $fetch( '/page/2/?s=oil' ), 'x-ys-cache' ) ],
            'Every search and every page of its results has its own copy' );
        expect_same( 60, ( $fetch( '/%E6%B8%85%E6%BD%94%E7%94%A8%E5%93%81/?s=oil' ) ? $stored( '/%e6%b8%85%e6%bd%94%e7%94%a8%e5%93%81/', 'd', 's=oil' )['ttl'] ?? null : null ), 'A shorter lifetime for the address still counts' );
        $bypassed( $fetch( '/?post_type=product' ), 'A content type without a search' );
        $bypassed( $fetch( '/?s=oil&orderby=price' ), 'A search with another parameter' );
        $bypassed( $fetch( '/logged-in/?s=oil' ), 'A search of a member' );
        expect_same( [ 'cookie', null ], [ $header( $fetch( $soapSearch, [ 'Cookie: wordpress_logged_in_x=1' ] ), 'x-ys-cache-early' ), $stored( '/logged-in/', 'd', 's=oil' ) ], 'Members always search themselves' );
        expect_same( [ 'MISS', 'ok', null, 'HIT' ], [ $header( $fetch( '/' ), 'x-ys-cache' ), $fetch( '/__purge-page/?path=/' )['body'], $stored( '/' ), $header( $fetch( $soapSearch ), 'x-ys-cache' ) ],
            'Clearing the home page keeps the searches' );
        expect_same( [ 'MISS', true ], [ $header( $fetch( '/purged-during-render/?s=soap' ), 'x-ys-cache' ), is_array( $stored( '/purged-during-render/', 'd', 's=soap' ) ) ], 'A page that is cleared while a search renders does not stop the search from being stored' );
        // WooCommerce 的商品搜尋（?s=…&post_type=product）：WordPress 找到的是商店頁，網址卻是首頁。搜尋結果不靠路徑清除，網址是不是內容自己的不重要。
        $productSearch = static fn ( string $uri ): string => (string) $header( $fetch( $uri, [ 'X-Fixture-Alias: 1' ] ), 'x-ys-cache' );
        expect_same( [ 'BYPASS', 'BYPASS' ], [ $productSearch( '/other-address/' ), $productSearch( '/other-address/' ) ], 'Another address of a page is not stored' );
        expect_same( [ 'MISS', 'HIT' ], [ $productSearch( '/?s=soap&post_type=product' ), $productSearch( '/?s=soap&post_type=product' ) ], 'A search is stored whatever address it has' );
        // 關掉搜尋功能的網站（外掛把 is_search 改成 false）顯示的是別的頁面：不能當成搜尋結果存，清除那一頁時清不到。
        expect_same( [ 'BYPASS', null ], [ $header( $fetch( '/?s=disabled', [ 'X-Fixture-No-Search: 1' ] ), 'x-ys-cache' ), $stored( '/', 'd', 's=disabled' ) ], 'What a site without searches shows is not stored as a search' );
        // 固定網址的搜尋沒有 s 參數：分不出來，也就不能另外放，照舊不寫入。
        expect_same( [ 'BYPASS', 'BYPASS', null ], [ $header( $fetch( '/search/soap/' ), 'x-ys-cache' ), $header( $fetch( '/search/soap/' ), 'x-ys-cache' ), $stored( '/search/soap/' ) ], 'A search at /search/words/ is not stored' );
        $cacheSearches( false );
        expect_same( 'query', $header( $fetch( $soapSearch ), 'x-ys-cache-early' ), 'Searches go to WordPress again' );
        // 沒有開啟搜尋快取，卻把 s 列為另外快取的參數：帶 ?s= 的文章或頁面也不存，清除那一頁時清不到搜尋結果的副本。
        $listed = json_decode( (string) json_decode( (string) file_get_contents( $root . '/db.json' ), true )['settings'], true )['cache_query_params'];
        $cacheSearches( false, [ 'cache_query_params' => $listed . "\ns" ] );
        $noSearch = [ 'X-Fixture-No-Search: 1' ];
        expect_same( [ 'miss', 'BYPASS', 'BYPASS', null ], [ $header( $first = $fetch( '/about-us/?s=word', $noSearch ), 'x-ys-cache-early' ), $header( $first, 'x-ys-cache' ), $header( $fetch( '/about-us/?s=word', $noSearch ), 'x-ys-cache' ), $stored( '/about-us/', 'd', 's=word' ) ],
            'A page with search words is not stored where clearing the page does not reach it' );
        expect_same( [ 'BYPASS', null ], [ $header( $fetch( '/?s=word' ), 'x-ys-cache' ), $stored( '/', 'd', 's=word' ) ], 'Searches still need their own option' );
        $cacheSearches( false, [ 'cache_query_params' => $listed ] );

        // 清過的頁面很多時，找過期的世代比清除本身慢得多：一次請求清除很多頁，只找一次。
        expect_same( [ 'searches' => 1, 'left' => [ false, false, true ], 'cleared' => 3 ], json_decode( $fetch( '/__purge-pages/' )['body'], true ),
            'Clearing many pages in one request removes the expired page records once' );

        // Linguise 替每個語言抓原文頁：各存一份，原文頁的訪客仍拿到原文頁自己的副本。
        expect_same( true, json_decode( $fetch( '/__setup/?linguise=1' )['body'], true )['synced'] ?? null, 'Sync the reader on a Linguise site' );
        foreach ( [ 'fr' => [ 'Linguise-Original-Language: fr' ], 'zh-tw' => [] ] as $language => $extra ) {
            $proxyMiss = $fetch( '/linguise-page/', $extra );
            $proxyHit = $fetch( '/linguise-page/', $extra );
            expect_same( [ 'MISS', 'HIT', true, $proxyMiss['body'] ], [ $header( $proxyMiss, 'x-ys-cache' ), $header( $proxyHit, 'x-ys-cache' ), str_contains( $proxyHit['body'], '<p lang="' . $language . '">' ), $proxyHit['body'] ],
                'The page as rendered for ' . $language . ' has its own copy' );
        }
        expect_same( [ true, true ], [ is_array( $stored( '/linguise-page/', 'd--fr' ) ), is_array( $stored( '/linguise-page/' ) ) ], 'Both copies are stored side by side' );
        // 網站沒有啟用的語言（任何人都能送這個標頭）：照常渲染，不寫入。
        $foreign = $fetch( '/linguise-back/', [ 'Linguise-Original-Language: de' ] );
        $bypassed( $foreign, 'A language the site has not turned on' );
        expect_same( [ true, null ], [ str_contains( $foreign['body'], '<p lang="de">' ), $stored( '/linguise-back/' ) ], 'It is delivered as usual and not stored' );
        // 從翻譯頁點過來的訪客拿到的原文頁與其他訪客相同，照常寫入。
        $fromTranslation = $fetch( '/linguise-back/', [ 'Referer: https://' . FIXTURE_HOST . '/fr/linguise-back/' ] );
        $proxyHit = $fetch( '/linguise-back/' );
        expect_same( [ 'MISS', 'HIT', true, $fromTranslation['body'] ], [ $header( $fromTranslation, 'x-ys-cache' ), $header( $proxyHit, 'x-ys-cache' ), str_contains( $proxyHit['body'], '<p lang="zh-tw">' ), $proxyHit['body'] ],
            'A visitor who comes from a translated page shares the original page' );
        expect_same( [ 'ok', null, null ], [ $fetch( '/__purge-page/?path=/linguise-page/' )['body'], $stored( '/linguise-page/', 'd--fr' ), $stored( '/linguise-page/' ) ], 'Clearing the page clears its copy in every language' );
        expect_same( true, json_decode( $fetch( '/__setup/' )['body'], true )['synced'] ?? null, 'Sync the reader again without Linguise' );

        // 預載請求一律交給 WordPress 重新渲染並寫入。
        $preload = $fetch( '/preloaded/', [ 'X-YS-Cache-Preload: fixture' ] );
        expect_same( '', $header( $preload, 'x-ys-cache-early' ), 'The reader leaves preload requests to WordPress' );
        expect_same( 'MISS', $header( $preload, 'x-ys-cache' ), 'A preload render is a candidate' );
        expect_same( 'HIT', $header( $fetch( '/preloaded/' ), 'x-ys-cache' ), 'Visitors receive the preloaded page' );
        $forged = $fetch( '/forged-preload/', [ 'X-YS-Cache-Preload: forged' ] );
        expect_same( '', $header( $forged, 'x-ys-cache-early' ), 'A forged preload header still skips the reader' );
        expect_same( null, $stored( '/forged-preload/' ), 'A forged preload header cannot write or overwrite shared entries' );
        $upper = $fetch( '/Clean-Upper/' );
        expect_same( 200, $upper['status'], 'Mixed-case aliases still render' );
        expect_same( null, $stored( '/Clean-Upper/' ), 'Mixed-case aliases are not stored as separate copies' );

        // 範圍清除：本機頁面同步清除並通知預載，CDN 照舊排入佇列，接著立即寫入預載佇列（checkpoint()：之後 YSCacheInvalidation 查
        // 上一篇／下一篇時遇到攔不到的致命錯誤，已清除的頁面照樣預載）。CDN 的佇列排在前面：寫入預載佇列要讀寫整份佇列檔，是這段
        // 最耗記憶體的一步，在這裡用盡記憶體時，CDN 與主機層的清除已經排入。
        $fetch( '/stock-item/' );
        expect_same( 'HIT', $header( $fetch( '/stock-item/' ), 'x-ys-cache' ), 'Warm the stock fixture' );
        @unlink( $root . '/events.log' );
        expect_same( 'ok', $fetch( '/__stock/' )['body'], 'Run a scoped purge' );
        expect_same( "purged /stock-item/\nstock https://" . FIXTURE_HOST . "/stock-item/\npreload-checkpoint\n", (string) @file_get_contents( $root . '/events.log' ),
            'Clear the page now and notify the preloader, queue CDN work, then write the preload queue' );
        expect_same( null, $stored( '/stock-item/' ), 'The scoped purge removed the early entry immediately' );
        $nextSecond();
        expect_same( 'MISS', $header( $fetch( '/stock-item/' ), 'x-ys-cache' ), 'The next visitor renders fresh content' );
        @unlink( $root . '/events.log' );
        expect_same( [ 'ok', '' ], [ $fetch( '/__stock-foreign/' )['body'], (string) @file_get_contents( $root . '/events.log' ) ],
            'A purge with no address on this site still counts as page by page and clears nothing' );
        @unlink( $root . '/events.log' );
        $worker = json_decode( $fetch( '/__purge-stock/' )['body'], true );
        expect_same( 'ok', $worker[0]['status'] ?? null, 'The background stock job reports success' );
        expect_same( 'HIT', $header( $fetch( '/stock-item/' ), 'x-ys-cache' ), 'The background job keeps the refilled early entry' );
        expect_same( '', (string) @file_get_contents( $root . '/events.log' ), 'The background job does not purge the page twice' );
        // 同一個背景工作改由命令列執行（網站位址是 http、由代理提供 https）：drop-in 仍屬於這個網站，同樣不再清一次。
        $cliWorker = json_decode( $fetch( '/__purge-stock-cli/' )['body'], true );
        expect_same( 'ok', $cliWorker[0]['status'] ?? null, 'The background stock job run from the command line reports success' );
        expect_same( '', (string) @file_get_contents( $root . '/events.log' ), 'The command-line job does not purge the page twice' );
        expect_same( 'HIT', $header( $fetch( '/stock-item/' ), 'x-ys-cache' ), 'The command-line job keeps the refilled early entry' );
        // 主機排程以純 http 呼叫 wp-cron.php（網頁請求、沒有 HTTPS）：drop-in 仍屬於這個網站，同樣不再清一次。
        $httpWorker = json_decode( $fetch( '/__purge-stock-http/' )['body'], true );
        expect_same( [ false, 'ok' ], [ $httpWorker['cli'] ?? null, $httpWorker['result'][0]['status'] ?? null ], 'The background stock job run by plain-http WP-Cron reports success' );
        expect_same( '', (string) @file_get_contents( $root . '/events.log' ), 'The plain-http WP-Cron job does not purge the page twice' );
        expect_same( 'HIT', $header( $fetch( '/stock-item/' ), 'x-ys-cache' ), 'The plain-http WP-Cron job keeps the refilled early entry' );
        // drop-in 不是我們的（提前快取沒有在運作）時，工作照常清除本機頁面。
        $foreignWorker = json_decode( $fetch( '/__purge-stock-http/?foreign=1' )['body'], true );
        expect_same( 'ok', $foreignWorker['result'][0]['status'] ?? null, 'The plain-http job with another drop-in reports success' );
        expect_same( "purged /stock-item/\n", (string) @file_get_contents( $root . '/events.log' ), 'Without our drop-in the plain-http job purges the page' );
        @unlink( $root . '/events.log' );

        // 快取標籤：每一次寫入附加一行（路徑與另外快取的參數、裝置變體、效期、頁面裡的連結）。命中、不寫入或被拒絕的渲染不附加。
        $tagFile = static fn (): string => glob( $root . '/storage/ys-cache-*/tags.tsv' )[0] ?? '';
        $tagLines = static fn (): array => $tagFile() === '' ? [] : array_map( static fn ( string $line ): array => explode( "\t", $line ), file( $tagFile(), FILE_IGNORE_NEW_LINES ) );
        expect_same( [], $tagLines(), 'Pages that show no product and link to nothing are not tagged' );
        [ $soap, $oil, $translatedLink ] = array_map( static fn ( string $link ): string => '~' . substr( strtr( base64_encode( md5( $link, true ) ), '+/', '-_' ), 0, 6 ),
            [ '/product/soap', '/product/oil', '/product/translated content' ] );
        $began = time();
        foreach ( [ [ '/tagged/' ], [ '/tagged/?color=red' ], [ '/tagged/', [ 'User-Agent: ' . FIXTURE_PHONE ] ], [ '/tagged-other/' ] ] as $case ) {
            expect_same( [ 'MISS', 'HIT' ], [ $header( $fetch( ...$case ), 'x-ys-cache' ), $header( $fetch( ...$case ), 'x-ys-cache' ) ], 'Store a page with links: ' . $case[0] );
        }
        expect_same( [ [ 'd', '/tagged/', $soap ], [ 'd', '/tagged/?color=red', $soap ], [ 'm', '/tagged/', $soap ], [ 'd', '/tagged-other/', $oil ] ],
            array_map( static fn ( array $line ): array => array_slice( $line, 2 ), $tagLines() ), 'One line for each stored copy' );
        foreach ( $tagLines() as [ $start, $expires ] ) {
            expect_same( [ true, true ], [ (float) $start >= $began - 1 && (float) $start <= time() + 1, (int) $expires >= $began + 36000 && (int) $expires <= time() + 36000 ],
                'A line carries the start of the render and the lifetime of the copy' );
        }
        $bypassed( $fetch( '/tagged-private/' ), 'A linked page that turns private while rendering' );
        $bypassed( $fetch( '/tagged-consent/', [ 'Cookie: cookieyes-consent=consent:yes' ] ), 'A linked page for a visitor the writer refuses' );
        $bypassed( $fetch( '/tagged-head/', [], true ), 'A HEAD request for a linked page' );
        expect_same( 'MISS', $header( $fetch( '/tagged-purged/' ), 'x-ys-cache' ), 'A linked page that is purged while rendering' );
        expect_same( 'MISS', $header( $fetch( '/tagged-auto-off/', [ 'X-Fixture-Settings: {"auto_purge":false}' ] ), 'x-ys-cache' ), 'A linked page while automatic purging is off' );
        expect_same( [ 4, true ], [ count( $tagLines() ), is_array( $stored( '/tagged-auto-off/' ) ) ], 'Renders that were not stored, or that no change may clear, add no line' );
        // TranslatePress 的翻譯頁：標籤取自存下來的內容，連結是翻譯後的網址。
        expect_same( 'MISS', $header( $fetch( '/en/tagged/' ), 'x-ys-cache' ), 'Store a translated page with links' );
        expect_same( [ true, [ 'd', '/en/tagged/', $translatedLink ] ],
            [ str_contains( $stored( '/en/tagged/' )['html'] ?? '', 'href="/product/Translated content/"' ), array_slice( $tagLines()[4] ?? [], 2 ) ], 'The links of a translated page are the translated addresses' );

        // 內容改變：請求只記下標籤並排程；工作清掉連到它的頁面（一個網址的各裝置與參數一次清完），其他頁面照常命中。
        $tagEvents = static fn (): string => dirname( $tagFile() ) . '/tags.events';
        $runTags = static function ( array $expected, string $label ) use ( $root, $fetch ): void {
            @unlink( $root . '/events.log' );
            expect_same( 'ok', $fetch( '/__tags-run/' )['body'], $label );
            expect_same( $expected, array_filter( explode( "\n", (string) @file_get_contents( $root . '/events.log' ) ) ), $label );
        };
        @unlink( $root . '/events.log' );
        expect_same( 'ok', $fetch( '/__tags-changed/?tags=' . rawurlencode( $soap . ' 42p' ) )['body'], 'Note a change' );
        expect_same( [ "schedule ys_cache_tagged_pages 31\n", 1 ], [ (string) file_get_contents( $root . '/events.log' ),
            preg_match( '~\A\d+\.\d{3}\t' . preg_quote( $soap, '~' ) . ' 42p\n\z~', (string) file_get_contents( $tagEvents() ) ) ], 'A change only leaves a note and schedules the job' );
        $runTags( [ 'schedule ys_cache_tagged_pages 60' ], 'A change of a moment ago waits' );
        expect_same( 'HIT', $header( $fetch( '/tagged/' ), 'x-ys-cache' ), 'The page is still served' );
        // 把渲染與變更的時間都往前調，等於過了一會兒。
        file_put_contents( $tagFile(), implode( '', array_map( static fn ( array $line ): string => implode( "\t", [ sprintf( '%.3F', $line[0] - 100 ), ...array_slice( $line, 1 ) ] ) . "\n", $tagLines() ) ) );
        file_put_contents( $tagEvents(), sprintf( "%.3F\t%s\n", microtime( true ) - 60, $soap . ' 42p' ) );
        $runTags( [ 'purged /tagged/', 'tagged https://' . FIXTURE_HOST . '/tagged/', 'schedule ys_cache_tagged_pages 60' ], 'Clear the page that links to the product once' );
        expect_same( [ null, null, null, true, true ], [ $stored( '/tagged/' ), $stored( '/tagged/', 'd', 'color=red' ), $stored( '/tagged/', 'm' ), is_array( $stored( '/tagged-other/' ) ),
            is_array( $stored( '/en/tagged/' ) ) ], 'Every copy of that page is gone, and nothing else' );
        $nextSecond();
        expect_same( [ 'MISS', 'HIT', 'HIT' ], [ $header( $fetch( '/tagged/' ), 'x-ys-cache' ), $header( $fetch( '/tagged/' ), 'x-ys-cache' ), $header( $fetch( '/tagged-other/' ), 'x-ys-cache' ) ],
            'The page is rendered again by the next visitor' );
        $runTags( [ 'tagged ' ], 'A page rendered after the change is current' );
        expect_same( [ 'HIT', '' ], [ $header( $fetch( '/tagged/' ), 'x-ys-cache' ), (string) file_get_contents( $tagEvents() ) ], 'The change is done' );
        @unlink( $root . '/events.log' );

        // 推測式預取的排除（購物車、結帳、帳戶頁等）由 YSCachePrefetch::excludeUncached() 負責，見 tests/prefetch.php。
        expect_same( [ 'guest' => [ 'mode' => 'prefetch', 'eagerness' => 'moderate' ], 'disabled' => null,
            'prerender' => [ 'mode' => 'prerender', 'eagerness' => 'moderate' ], 'conservative' => [ 'mode' => 'prefetch', 'eagerness' => 'conservative' ],
            'explicit' => [ 'mode' => 'prefetch', 'eagerness' => 'eager' ], 'missing' => [ 'mode' => 'prefetch', 'eagerness' => 'moderate' ] ],
            json_decode( $fetch( '/__speculation-config/' )['body'], true ), 'Prefetch on hover while the early cache runs; keep explicit choices and WordPress disabling it for logged-in users' );
        // 語言網域的頁面一律由 WordPress 產生：請求的主機是網站本身、home_url() 卻是語言網域（代理轉送）時也維持 WordPress 的預設。
        expect_same( [ 'guest' => [ 'mode' => 'auto', 'eagerness' => 'auto' ], 'disabled' => null,
            'prerender' => [ 'mode' => 'prerender', 'eagerness' => 'auto' ], 'conservative' => [ 'mode' => 'auto', 'eagerness' => 'conservative' ],
            'explicit' => [ 'mode' => 'prefetch', 'eagerness' => 'eager' ], 'missing' => [ 'mode' => 'bogus' ] ],
            json_decode( $fetch( '/__speculation-config/', [ 'X-Forwarded-Host: de.example.test' ] )['body'], true ), 'Keep the WordPress default when a proxy forwards a language domain under the site host' );
        // 整站都不寫入的網站同樣維持 WordPress 的預設：依訪客所在地計價的商店，以及讓每位未登入訪客各有自己 nonce 的網站。
        // WooCommerce「地理位置（支援頁面快取）」的商店也維持預設（計不計稅都一樣）：頁面裡的連結沒有 ?v=，每次都先由 WordPress 轉址。
        foreach ( [ 'X-Fixture-Varies-By-Location: 1' => 'Keep the WordPress default on a store that prices by the visitor\'s location',
            'X-Fixture-Guest-Nonce: 1' => 'Keep the WordPress default on a site that gives each guest their own nonce',
            'X-Fixture-Customer-Address: geolocation+tax' => 'Keep the WordPress default on a store that taxes by the visitor\'s location',
            'X-Fixture-Customer-Address: geolocation_ajax' => 'Keep the WordPress default on a store that redirects bare links to its location hash',
            'X-Fixture-Customer-Address: geolocation_ajax+tax' => 'Keep the WordPress default on a taxed store that redirects bare links to its location hash' ] as $flag => $label ) {
            expect_same( [ 'guest' => [ 'mode' => 'auto', 'eagerness' => 'auto' ], 'disabled' => null,
                'prerender' => [ 'mode' => 'prerender', 'eagerness' => 'auto' ], 'conservative' => [ 'mode' => 'auto', 'eagerness' => 'conservative' ],
                'explicit' => [ 'mode' => 'prefetch', 'eagerness' => 'eager' ], 'missing' => [ 'mode' => 'bogus' ] ],
                json_decode( $fetch( '/__speculation-config/', [ $flag ] )['body'], true ), $label );
        }
        // 依商店地址計稅、或地理定位但不計稅的商店：頁面照常寫入，照常預先抓取。WooCommerce 停用後留下的選項也不影響。
        foreach ( [ 'X-Fixture-Customer-Address: base+tax', 'X-Fixture-Customer-Address: geolocation', 'X-Fixture-Stale-Address: geolocation_ajax' ] as $flag ) {
            expect_same( [ 'mode' => 'prefetch', 'eagerness' => 'moderate' ], json_decode( $fetch( '/__speculation-config/', [ $flag ] )['body'], true )['guest'] ?? null,
                'Prefetch on hover with ' . $flag );
        }

        // 搜尋結果裡的商品改變：只刪列出它的那幾份，其他搜尋照常命中；也不清那個路徑（多半是首頁）。
        $cacheSearches( true );
        expect_same( 'ok', $fetch( '/__purge-page/?path=/tagged/' )['body'], 'Only the searches of the page are cached' );
        $nextSecond();
        foreach ( [ '/tagged/?s=soap', '/tagged/?s=more', '/tagged-other/?s=oil' ] as $search ) {
            expect_same( [ 'MISS', 'HIT' ], [ $header( $fetch( $search ), 'x-ys-cache' ), $header( $fetch( $search ), 'x-ys-cache' ) ], 'Store a search: ' . $search );
        }
        expect_same( 'ok', $fetch( '/__tags-changed/?tags=' . rawurlencode( $soap ) )['body'], 'Note a change of the product' );
        file_put_contents( $tagFile(), implode( '', array_map( static fn ( array $line ): string => implode( "\t", [ sprintf( '%.3F', $line[0] - 100 ), ...array_slice( $line, 1 ) ] ) . "\n", $tagLines() ) ) );
        file_put_contents( $tagEvents(), sprintf( "%.3F\t%s\n", microtime( true ) - 60, $soap ) );
        $runTags( [ 'tagged ', 'schedule ys_cache_tagged_pages 60' ], 'Remove the searches that show the product' );
        expect_same( [ null, null, true ], [ $stored( '/tagged/', 'd', 's=soap' ), $stored( '/tagged/', 'd', 's=more' ), is_array( $stored( '/tagged-other/', 'd', 's=oil' ) ) ], 'Only the searches that show it are gone' );
        expect_same( [ 'MISS', 'HIT' ], [ $header( $fetch( '/tagged/?s=soap' ), 'x-ys-cache' ), $header( $fetch( '/tagged-other/?s=oil' ), 'x-ys-cache' ) ], 'The next visitor who searches gets fresh results at once' );
        $cacheSearches( false );

        // 設定：新欄位、停用的舊欄位，以及儲存後同步讀取器設定。
        expect_same( [ 'saved' => true, 'early' => true, 'serve_cart_visitors' => false, 'preload' => false, 'ignore_params' => "campaign_ref\npartner",
            'early_paths' => '', 'early_pixel_shell' => false, 'guest_template' => false ], json_decode( $fetch( '/__save/' )['body'], true ), 'Sanitize and save the 0.2 settings' );
        $nextSecond();
        expect_same( 'MISS', $header( $fetch( '/clean/' ), 'x-ys-cache' ), 'Saving settings clears the early cache' );
        expect_same( '', $tagFile(), 'Clearing the whole site clears the tag index' );
        expect_same( 'HIT', $header( $fetch( '/clean/?campaign_ref=spring' ), 'x-ys-cache' ), 'The reader honors the newly ignored parameter' );
        // 購物車訪客交給 WordPress（serve_cart_visitors 關閉）時，迷你購物車片段同樣不寫入、也不送給只帶 WooCommerce 工作階段 cookie 的請求。
        $offFragments = $post( $fragmentsUrl, [ $wooSessionCookie ] );
        expect_same( [ 'cookie', 'fragments', null ], [ $header( $offFragments, 'x-ys-cache-early' ), $header( $offFragments, 'x-fixture-rendered' ), $stored( '/', 'd', $fragmentsQuery ) ],
            'With cart shoppers left to WordPress, an empty cart behind a WooCommerce session cookie reaches WooCommerce and is not stored' );
        $post( $fragmentsUrl );
        expect_same( [ true, 'cookie' ], [ is_array( $stored( '/', 'd', $fragmentsQuery ) ), $header( $post( $fragmentsUrl, [ $wooSessionCookie, 'X-Fixture-Cart-Items: 1' ] ), 'x-ys-cache-early' ) ],
            'With cart shoppers left to WordPress, a clean request stores the fragments and a WooCommerce session cookie still gets live ones' );
        // 只改預載速度：已快取的頁面保留，預載重新排入。
        file_put_contents( $root . '/events.log', '' );
        expect_same( [ 'saved' => true, 'kept' => true, 'speed' => [ 10, '2' ] ], json_decode( $fetch( '/__save-preload/' )['body'], true ),
            'Save the preload speed without invalidating the HTML cache' );
        $nextSecond();
        expect_same( [ 'HIT', "preload-all\n" ], [ $header( $fetch( '/clean/' ), 'x-ys-cache' ), (string) @file_get_contents( $root . '/events.log' ) ],
            'Cached pages stay after saving only the preload settings, and preload checks them again' );
        file_put_contents( $root . '/events.log', '' );
        expect_same( [ 'saved' => true, 'dropin' => true, 'kept' => true ], json_decode( $fetch( '/__save-preload-unsyncable/' )['body'], true ),
            'Keep the reader when only the preload settings change and this process cannot sync it' );
        $nextSecond();
        expect_same( 'HIT', $header( $fetch( '/clean/' ), 'x-ys-cache' ), 'Cached pages are still served after that save' );
        file_put_contents( $root . '/events.log', '' );
        // 只改「永遠清除這些頁面」：它只決定之後清除時多清哪些網址，已快取的頁面保留，也不重新預載。
        expect_same( [ 'saved' => true, 'kept' => true, 'list' => "/promo/\n/特價商品/" ], json_decode( $fetch( '/__save-always-purge/' )['body'], true ),
            'Save the always-purge list without invalidating the HTML cache' );
        $nextSecond();
        expect_same( [ 'HIT', '' ], [ $header( $fetch( '/clean/' ), 'x-ys-cache' ), (string) @file_get_contents( $root . '/events.log' ) ],
            'Cached pages stay after saving only the always-purge list, and no full preload is queued' );
        file_put_contents( $root . '/events.log', '' );

        // SiteGround Speed Optimizer（資料夾 sg-cachepress，SiteGround 主機預先安裝）：只在它的快取真的在運作時讓開。檔案快取在任何主機
        // 都會運作；動態快取是 SiteGround 主機的 NGINX 快取，網站搬到別的主機後選項仍是 1，SG 自己也不再理會，這時照常快取。
        $dynamic = [ 'siteground_optimizer_enable_cache' => 1 ];
        foreach ( [
            [ 'sg-cachepress/sg-cachepress.php', [], null, '' ],
            [ 'sg-cachepress/sg-cachepress.php', [ 'siteground_optimizer_enable_cache' => 0, 'siteground_optimizer_file_caching' => '0' ], 1, '' ],
            [ 'sg-cachepress/sg-cachepress.php', $dynamic, 1, 'sg-cachepress' ],
            [ 'sg-cachepress/sg-cachepress.php', $dynamic, 0, '' ],
            [ 'sg-cachepress/sg-cachepress.php', $dynamic, null, '' ],
            [ 'sg-cachepress/sg-cachepress.php', [ 'siteground_optimizer_file_caching' => '1' ], 0, 'sg-cachepress' ],
            [ 'sg-cachepress/sg-cachepress.php', [ 'siteground_optimizer_file_caching' => '1' ], null, 'sg-cachepress' ],
            [ 'wp-rocket/wp-rocket.php', [], null, 'wp-rocket' ],
            [ 'woocommerce/woocommerce.php', $dynamic, 1, '' ],
        ] as [ $plugin, $options, $siteGround, $expected ] ) {
            $query = [ 'plugins' => $plugin, 'options' => json_encode( (object) $options ) ] + ( $siteGround === null ? [] : [ 'siteground' => $siteGround ] );
            expect_same( $expected, $fetch( '/__blocking/?' . http_build_query( $query ) )['body'],
                'Another page cache: ' . $plugin . ' ' . json_encode( (object) $options ) . ' on SiteGround: ' . var_export( $siteGround, true ) );
        }
        // 設定頁的說明指名是哪一個快取、由誰快取，不叫網站管理員停用它。
        foreach ( [
            [ [ 'plugins' => 'sg-cachepress/sg-cachepress.php', 'options' => json_encode( $dynamic ), 'siteground' => 1 ], 'Dynamic Caching in SiteGround Speed Optimizer is on, so the SiteGround server caches the pages.' ],
            [ [ 'plugins' => 'sg-cachepress/sg-cachepress.php', 'options' => json_encode( [ 'siteground_optimizer_file_caching' => '1' ] ) ], 'File-Based Caching in SiteGround Speed Optimizer is on, so it caches the pages.' ],
            [ [ 'plugins' => 'wp-rocket/wp-rocket.php' ], 'WP Rocket is active and has its own page cache.' ],
        ] as [ $query, $start ] ) {
            $body = explode( "\n", $fetch( '/__blocking/?' . http_build_query( $query + [ 'notice' => 1 ] ) )['body'], 2 )[1] ?? '';
            expect_same( [ true, false ], [ str_starts_with( $body, $start ), stripos( $body, 'disable' ) !== false ], 'The notice names the other page cache: ' . $query['plugins'] );
        }

        // 讀取器無法重新接上時，設定仍可儲存，舊的 drop-in 不會繼續以舊規則送出頁面。
        expect_same( [ 'saved' => true, 'dropin' => false, 'ttl' => 30000 ], json_decode( $fetch( '/__save-blocked/' )['body'], true ),
            'Save settings and detach the stale reader when it cannot be re-attached' );
        $detached = $fetch( '/clean/' );
        expect_same( '', $header( $detached, 'x-ys-cache-early' ) . $header( $detached, 'x-ys-cache-engine' ), 'No early reader runs after detaching' );
        expect_same( 'MISS', $header( $detached, 'x-ys-cache' ), 'The site falls back to the in-WordPress local cache' );

        // 設定頁儲存時另一個快取外掛啟用中：這次存檔要開啟快取才擋下（409，訊息指名它）；已經開著時照常儲存其他設定。
        $blockedSave = $fetch( '/__admin-save/?' . http_build_query( [ 'before' => 0, 'exclude' => '/admin-save-blocked/' ] ) );
        expect_same( [ 409, false, 'WP Rocket is active and has its own page cache. YS CACHE does not serve or store pages while it is active.' ],
            [ $blockedSave['status'], json_decode( $blockedSave['body'], true )['success'] ?? null, json_decode( $blockedSave['body'], true )['data']['message'] ?? null ],
            'Turning the cache on while another page cache is active is refused with its name' );
        // 等著接手（裝上時就有別的頁面快取）：設定存得了，例如先加上排除規則；它不在了才開始。存成關閉就不再等。
        $stored = static function () use ( $root ): array {
            $settings = json_decode( (string) ( json_decode( (string) file_get_contents( $root . '/db.json' ), true )['settings'] ?? '' ), true );
            return [ $settings['enabled'] ?? null, $settings['resume'] ?? null, $settings['exclude_paths'] ?? null ];
        };
        $waitingSave = $fetch( '/__admin-save/?' . http_build_query( [ 'waiting' => 1, 'exclude' => '/admin-save-waiting/' ] ) );
        $answer = json_decode( $waitingSave['body'], true );
        expect_same( [ 200, true, true, false, 'Settings saved. WP Rocket is active and has its own page cache. YS CACHE does not serve or store pages while it is active. YS CACHE takes over on its own once that plugin is deactivated.' ],
            [ $waitingSave['status'], $answer['success'] ?? null, $answer['data']['waiting'] ?? null, $answer['data']['local_enabled'] ?? null, $answer['data']['message'] ?? null ], 'The settings can be saved while YS CACHE waits' );
        expect_same( [ false, 'saved', '/admin-save-waiting/' ], $stored(), 'It keeps waiting, with the new rule' );
        expect_same( 'WP Rocket is active and has its own page cache. YS CACHE does not serve or store pages while it is active. YS CACHE takes over on its own once that plugin is deactivated.', $answer['data']['waiting_text'] ?? null,
            'The settings page repeats it below the switch' );
        // Nginx 管理 HTML 的網站等著接手時也存得了設定；這時才要開啟 Nginx 整合的仍然擋下。
        $nginxSave = $fetch( '/__admin-save/?' . http_build_query( [ 'waiting' => 1, 'nginx' => 'before', 'exclude' => '/admin-save-nginx/' ] ) );
        expect_same( [ 200, true, [ false, 'saved', '/admin-save-nginx/' ] ], [ $nginxSave['status'], json_decode( $nginxSave['body'], true )['data']['waiting'] ?? null, $stored() ], 'A waiting site whose HTML Nginx manages can be saved' );
        $nginxOn = $fetch( '/__admin-save/?' . http_build_query( [ 'waiting' => 1, 'nginx' => 'now', 'exclude' => '/admin-save-nginx-on/' ] ) );
        expect_same( [ 409, 'WP Rocket is active and has its own page cache. YS CACHE does not serve or store pages while it is active.', false ],
            [ $nginxOn['status'], json_decode( $nginxOn['body'], true )['data']['message'] ?? null, str_contains( (string) json_encode( $stored() ), 'nginx-on' ) ], 'Turning on a server cache next to another page cache is still refused' );
        $offSave = $fetch( '/__admin-save/?' . http_build_query( [ 'waiting' => 1, 'off' => 1, 'exclude' => '/admin-save-off/' ] ) );
        expect_same( [ 200, false, false ], [ $offSave['status'], json_decode( $offSave['body'], true )['data']['waiting'] ?? null, str_contains( $offSave['body'], 'takes over' ) ], 'Saved with the switch off' );
        expect_same( [ false, null, '/admin-save-off/' ], $stored(), 'It no longer waits' );
        $keptSave = $fetch( '/__admin-save/?' . http_build_query( [ 'before' => 1, 'exclude' => '/admin-save-kept/' ] ) );
        expect_same( [ 200, true, false ], [ $keptSave['status'], json_decode( $keptSave['body'], true )['success'] ?? null, is_file( $root . '/public/wp-content/advanced-cache.php' ) ],
            'Other settings are saved while the cache stays on, without a reader' );
        $storedSettings = json_decode( (string) ( json_decode( (string) file_get_contents( $root . '/db.json' ), true )['settings'] ?? '' ), true );
        expect_same( [ true, '/admin-save-kept/' ], [ $storedSettings['enabled'] ?? null, $storedSettings['exclude_paths'] ?? null ], 'The saved exclusion is stored and the cache stays on' );

        // Weglot、ConveyThis 的翻譯頁網址換算不出來：內容變更改清全站；只有庫存變更時只清相關頁面。沒有這類外掛時兩者都逐頁清除。
        foreach ( [ 'weglot' => "purged all\ncontent\n", 'conveythis' => "purged all\ncontent\n",
            'none' => "purged /stock-item/\nstock https://" . FIXTURE_HOST . "/stock-item/\npreload-checkpoint\n" ] as $plugin => $expected ) {
            @unlink( $root . '/events.log' );
            expect_same( json_encode( [ $plugin === 'none', true ] ), $fetch( '/__translation-service-change/?plugin=' . $plugin )['body'],
                'Change content and stock with ' . $plugin . ' (whether each change was purged page by page)' );
            expect_same( $expected . "purged /stock-item/\nstock https://" . FIXTURE_HOST . "/stock-item/\npreload-checkpoint\n", (string) @file_get_contents( $root . '/events.log' ),
                'What a content change and a stock change clear with ' . $plugin );
        }

        // 最後切換成 YS CLOUD 管理 HTML（之後的請求都會是這個設定）。
        @unlink( $root . '/events.log' );
        expect_same( 'ok', $fetch( '/__delegated-change/' )['body'], 'Run scoped purges with YS CLOUD managing HTML' );
        expect_same( "purged all\ncontent\nstock https://" . FIXTURE_HOST . "/stock-item/\n", (string) @file_get_contents( $root . '/events.log' ),
            'A content change purges the whole site when only site-wide clearing exists; a stock change stays scoped' );

        echo "Early writer HTTP checks passed.\n";
    } catch ( Throwable $error ) {
        fwrite( STDERR, $error->getMessage() . "\n" . (string) @file_get_contents( $log ) );
        $failure = true;
    } finally {
        foreach ( array_filter( $servers, 'is_resource' ) as $server ) {
            proc_terminate( $server );
            proc_close( $server );
        }
        $entries = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $entries as $entry ) {
            $entry->isDir() && ! $entry->isLink() ? @rmdir( $entry->getPathname() ) : @unlink( $entry->getPathname() );
        }
        @rmdir( $root );
    }
    if ( ! empty( $failure ) ) {
        exit( 1 );
    }
}
