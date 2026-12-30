<?php
/** Run php tests/delegated-html.php to check real PHP output buffers and response headers locally. */

if ( PHP_SAPI === 'cli-server' && getenv( 'YS_CACHE_TEST_STORAGE' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    define( 'YS_CACHE_DIR', ABSPATH );
    define( 'YS_CACHE_VERSION', 'test' );
    define( 'YS_CACHE_STORAGE_ROOT', getenv( 'YS_CACHE_TEST_STORAGE' ) );
    define( 'MINUTE_IN_SECONDS', 60 );
    define( 'DAY_IN_SECONDS', 86400 );
    define( 'LSCWP_V', '7.9.2' );

    function is_admin() { return false; }
    function wp_doing_cron() { return false; }
    function is_ssl() { return isset( $_SERVER['HTTP_X_FIXTURE_HTTPS'] ); }
    function is_user_logged_in() { return false; }
    function is_404() { return false; }
    function is_search() { return false; }
    function is_feed() { return false; }
    function is_preview() { return false; }
    function is_trackback() { return false; }
    function is_embed() { return false; }
    function is_customize_preview() { return false; }
    function wp_is_mobile() {
        // 外掛掛在 wp_is_mobile 篩選器上的回呼出錯。
        if ( str_ends_with( (string) $_SERVER['REQUEST_URI'], 'tagged-device-error/' ) ) {
            throw new TypeError( 'fixture: the wp_is_mobile callback failed' );
        }
        return isset( $_SERVER['HTTP_X_FIXTURE_PHONE'] );
    }
    function is_singular() { return false; }
    function did_action( string $hook ): int { return 0; }
    function add_action( ...$args ) {
        if ( $args[0] === 'wp' && is_array( $args[1] ) && $args[1][1] === 'protectCartHeaders' ) {
            $GLOBALS['fixture_cart_header_hook'] = $args[1];
        }
        if ( $args[0] === 'trp_translateable_information' ) {
            $GLOBALS['fixture_slug_hooks'][] = $args[1];
        }
        // 其他外掛的清除動作，與送出它們的 shutdown（YSCacheInvalidation）。
        if ( $args[0] === 'ys_cache_purge_urls' || ( $args[0] === 'shutdown' && is_array( $args[1] ) && $args[1][0] instanceof YangSheep\Cache\YSCacheInvalidation ) ) {
            $GLOBALS['fixture_given'][ $args[0] ] = $args[1];
        }
        if ( $args[0] === 'ys_cache_tagged_pages' ) {
            // 依執行的順序列出。
            $GLOBALS['fixture_tag_job'][ $args[2] ?? 10 ] = implode( '::', $args[1] );
            ksort( $GLOBALS['fixture_tag_job'] );
            header( 'X-Fixture-Tag-Job: ' . implode( ', ', $GLOBALS['fixture_tag_job'] ) );
        }
    }
    function sanitize_title( $title ) { return trim( (string) preg_replace( '~[^a-z0-9]+~', '-', strtolower( $title ) ), '-' ); }
    function add_filter( ...$args ) {
        // 記下 WordPress 內的快取請 PixelYourSite 不開 session 的篩選器（YSCache::skipPixelSession）。
        if ( $args[0] === 'pys_skip_session' ) {
            $GLOBALS['fixture_pys_skip'][] = $args[1];
        }
    }
    // 確定不寫入的請求撤掉它（YSCache::endSharedRender()）。
    function remove_filter( $hook, $callback, $priority = 10 ) {
        if ( $hook === 'pys_skip_session' ) {
            $GLOBALS['fixture_pys_skip'] = array_filter( $GLOBALS['fixture_pys_skip'] ?? [], static fn ( $added ): bool => $added !== $callback );
        }
        return true;
    }
    // 記下拿掉的動作（舊版 PixelYourSite 開 session 的 controllSessionStart）。
    function remove_action( ...$args ) {
        $GLOBALS['fixture_removed_actions'][] = $args;
        return true;
    }
    function has_action( ...$args ) { return false; }
    // 背景清除的排程都已登記。
    function wp_next_scheduled( ...$args ) { return time(); }
    function apply_filters( $name, $value, ...$args ) {
        if ( $name === 'nonce_life' ) {
            // 一般的動作在這個測試裡不會到期；樣板裡外掛自己的動作用 $GLOBALS['fixture_plugin_life']。主檔把 sawNonce() 掛在最後。
            return YangSheep\Cache\YSCacheIntegrations::sawNonce( ( $args[0] ?? -1 ) === 'fixture-plugin' ? $GLOBALS['fixture_plugin_life']
                : 2 * ( time() + ( $_SERVER['REQUEST_URI'] === '/nonce-expiring/' ? 2 : 3600 ) ), $args[0] ?? -1 );
        }
        // 站方的 ys_cache_allow_html 回呼出錯。
        if ( $name === 'ys_cache_allow_html' && str_ends_with( (string) $_SERVER['REQUEST_URI'], 'throwing/' ) ) {
            throw new TypeError( 'fixture: the ys_cache_allow_html callback failed' );
        }
        return $value;
    }
    function get_option( $name, $default = false ) {
        // 路徑以 -blocked/ 結尾：另一個頁面快取（WP Rocket）在運作。
        if ( $name === 'active_plugins' && str_ends_with( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ), '-blocked/' ) ) {
            return [ 'wp-rocket/wp-rocket.php' ];
        }
        if ( $name === 'trp_machine_translation_settings' && $_SERVER['REQUEST_URI'] === '/edge-translated/' ) {
            return [ 'machine-translation' => 'yes', 'block-crawlers' => 'yes' ];
        }
        return $name === 'trp_settings' && $_SERVER['REQUEST_URI'] === '/stock-test-purge/'
            ? [ 'publish-languages' => [ 'en_US', 'zh_TW' ] ] : $default;
    }
    function get_site_option( $name, $default = false ) { return $default; }
    function is_multisite() { return false; }
    function wp_parse_url( $url ) { return parse_url( $url ); }
    function wp_normalize_path( $path ) { return str_replace( '\\', '/', $path ); }
    function wp_salt( $scope ) { return 'local-test'; }
    function get_current_blog_id() { return 1; }
    function determine_locale() { return $_SERVER['HTTP_X_FIXTURE_LOCALE'] ?? 'en_US'; }
    function get_queried_object() { return null; }
    function wp_nonce_tick( $action = -1 ) { return 1234; }
    function home_url() { return 'http://' . $_SERVER['SERVER_NAME'] . ':' . $_SERVER['SERVER_PORT']; }
    function wp_get_upload_dir() { return [ 'baseurl' => home_url() . '/wp-content/uploads' ]; }
    function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
    function wp_json_encode( $value ) { return json_encode( $value ); }
    function wp_check_invalid_utf8( $value ) { return $value; }
    function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
    function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
    function __( $message, $domain = '' ) { return $message; }

    // 沒有在等別的頁面快取離開（那種網站見 tests/takeover.php、tests/activation.php）。holds()：少了排除規則、還沒決定的，只問還在等的網站。
    eval( 'namespace YangSheep\Cache\Admin; final class YSCacheTakeover { public static function waiting( array $settings ): bool { return false; }
        public static function holds( array $settings ): bool { return empty( $settings["resume"] ) ? throw new \LogicException( "Only a waiting site is asked" ) : $settings["resume"] === "on"; } }' );

    $path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
    // LiteSpeed Cache 的快取控制：伺服器預設存 300 秒，limitLiteSpeedTtl() 縮短時記下的秒數以 X-Fixture-Native-Ttl 回報。
    final class FixtureLiteSpeed {
        public static function cls( string $name ): self { return new self(); }
        public function get_ttl(): int { return 300; }
        public static function set_custom_ttl( int $ttl, string $reason ): void { header( 'X-Fixture-Native-Ttl: ' . $ttl ); }
    }
    class_alias( FixtureLiteSpeed::class, 'LiteSpeed\Root' );
    class_alias( FixtureLiteSpeed::class, 'LiteSpeed\Control' );
    final class FixtureNginx {
        public static function configured(): bool { return ! str_starts_with( $GLOBALS['path'], '/nginx-offline' ); }
        public static function purge( array $urls ): array {
            return [ 'layer' => 'Nginx', 'status' => 'ok', 'message' => implode( ',', $urls ), 'http' => 204 ];
        }
    }
    class_alias( FixtureNginx::class, 'YangSheep\Cache\YSCacheNginx' );
    // 預載有自己的測試（tests/preload.php）；這裡只驗證 HTML 標頭與磁碟行為。
    final class FixturePreload {
        public const HOOK = 'ys_cache_preload';
        public const TARGETS = [ 'home', 'pages', 'posts' ];
        public static function register(): void {}
        public static function speed( array $settings ): array {
            return [ 45, 0.5 ];
        }
        public static function skipped( array $settings ): array {
            return [];
        }
        public static function seen( string $path, string $query = '' ): void {}
        public static function checkpoint(): void {}
        // 補作業（YSCacheCatchUp::register()）不在預載請求登記：這裡都是訪客請求。
        public static function isPreloadRequest(): bool {
            return false;
        }
    }
    class_alias( FixturePreload::class, 'YangSheep\Cache\YSCachePreload' );
    $wpdb = new class( $path ) {
        public string $prefix = 'wp_';
        private string $path;
        public function __construct( string $path ) { $this->path = $path; }
        private function database(): array {
            $file = YS_CACHE_STORAGE_ROOT . '/generations.json';
            return is_file( $file ) ? json_decode( file_get_contents( $file ), true ) : [ 'generation' => '1' ];
        }
        public function get_var( string $query ): string {
            if ( str_contains( $query, "setting_name = 'generation'" ) ) {
                return $this->database()['generation'];
            }
            $native = str_starts_with( $this->path, '/native-' );
            $nginx = str_starts_with( $this->path, '/nginx-' );
            $edge = str_starts_with( $this->path, '/edge' ) || $this->path === '/native-edge/';
            $local = $edge || str_starts_with( $this->path, '/local' ) || str_ends_with( $this->path, '-purge/' );
            // 路徑含 tagged 的頁面存半小時：效期三分鐘的頁面不記快取標籤。
            // held：等著接手、少了排除規則；added：加過了；off：在設定頁關掉的。
            $state = preg_match( '~-?(held|added|off)(?:-pys)?/\z~', $this->path, $found ) && ! str_contains( $this->path, 'auto-off' )
                ? [ 'enabled' => false ] + [ 'held' => [ 'resume' => 'on' ], 'added' => [ 'resume' => 'saved' ], 'off' => [] ][ $found[1] ] : [];
            return json_encode( $state + [ 'enabled' => true, 'ttl' => str_contains( $this->path, 'tagged' ) ? 30 : 3,
                'auto_purge' => $this->path !== '/auto-off-purge/' && ! str_ends_with( $this->path, 'tagged-auto-off/' ), 'exclude_paths' => '/protected/',
                'ttl_paths' => "/edge-short/* 9\n/edge-short 6\n/local-short 1\n/local-short 0", 'providers' => [
                'enhance' => [ 'enabled' => ! $local && ! $native && ! $nginx, 'delegate_html' => ! $local && ! $native && ! $nginx, 'rules_verified' => ! str_starts_with( $this->path, '/unverified' ) ],
                'litespeed' => [ 'enabled' => $native, 'rules_verified' => ! str_starts_with( $this->path, '/native-unverified' ) ],
                'nginx' => [ 'enabled' => $nginx, 'rules_verified' => ! str_starts_with( $this->path, '/nginx-unverified' ) ],
                'alias_hosts' => [ 'store-alias.example.test' ],
                'cdn' => $edge ? [[ 'provider' => 'cloudflare', 'enabled' => true, 'scope' => $this->path === '/edge-static/' ? 'static' : 'html',
                    'html_cache_verified' => $this->path !== '/edge-unverified/' ]] : [],
            ] ] );
        }
        public function prepare( string $query, ...$values ): string {
            return vsprintf( str_replace( '%s', "'%s'", $query ), $values );
        }
        public function get_results( string $query ): array {
            preg_match_all( "/'(generation|page:[0-9a-f]+)'/", $query, $matches );
            $rows = [];
            foreach ( array_intersect_key( $this->database(), array_flip( $matches[1] ) ) as $name => $value ) {
                $rows[] = (object) [ 'setting_name' => $name, 'setting_value' => $value ];
            }
            return $rows;
        }
        public function replace( string $table, array $row ): int {
            $data = $this->database();
            $data[$row['setting_name']] = $row['setting_value'];
            return (int) file_put_contents( YS_CACHE_STORAGE_ROOT . '/generations.json', json_encode( $data ) );
        }
        public function query( string $query ): int { return 0; }
        // 主機層與 CDN 的清除佇列：不在這裡檢查，當成寫入成功。
        public function update( ...$args ): int { return 1; }
    };

    foreach ( [ 'Admin/YSCacheAdminBar', 'Database/YSCacheSettingsRepo', 'YSCache', 'YSCacheAliases', 'YSCacheAssetOptimization', 'YSCacheCatchUp', 'YSCacheEarly', 'YSCacheEarlyRequest', 'YSCacheEarlyStore', 'YSCacheEmptyCart', 'YSCacheEnhancePurge', 'YSCacheIntegrations', 'YSCacheInvalidation', 'YSCacheLiteSpeed', 'YSCachePreloadRules', 'YSCachePrune', 'YSCacheProviders', 'YSCacheSiteHealth', 'YSCacheSitemaps', 'YSCacheStorage', 'YSCacheTagIndex', 'YSCacheTags', 'YSCacheUpkeep' ] as $class ) {
        require ABSPATH . 'src/' . $class . '.php';
    }
    $cache = YangSheep\Cache\YSCache::instance();
    $native = str_starts_with( $path, '/native-' );
    if ( $native ) {
        // LiteSpeed Cache 對同一份內容依序套用 litespeed_buffer_before 與 litespeed_buffer_finalize。
        ob_start( static fn ( string $html ): string => $cache->protectLiteSpeedBody( $cache->protectLiteSpeedBody( $html ) ) );
    }
    if ( $_SERVER['REQUEST_METHOD'] === 'POST' && str_ends_with( $path, '-purge/' ) ) {
        header( 'Content-Type: application/json' );
        if ( $path === '/nginx-page-purge/' ) {
            $generations = YangSheep\Cache\Database\YSCacheSettingsRepo::pageGenerations( '/nginx-standard/' );
            $results = $cache::purgePage( home_url() . '/nginx-standard/' );
            $updated = YangSheep\Cache\Database\YSCacheSettingsRepo::pageGenerations( '/nginx-standard/' );
            echo json_encode( [ $results, $generations[0] === $updated[0], $generations[1] !== $updated[1] ] );
            return;
        }
        if ( $path === '/stock-test-purge/' ) {
            class TRP_Translate_Press {
                public static function get_trp_instance(): self { return new self(); }
                public function get_component( $name ): self { return $this; }
                public function get_url_for_language( $lang, $url ): string {
                    return $lang === 'zh_TW' ? str_replace( '/local-stock/', '/local-stock-zh/', $url ) : $url;
                }
            }
            $variantResolver = new ReflectionMethod( $cache, 'translatedPurgeUrls' );
            if ( PHP_VERSION_ID < 80100 ) {
                $variantResolver->setAccessible( true );
            }
            $urls = $variantResolver->invoke( null, [ home_url() . '/local-stock/' ] );
            echo json_encode( $cache::purgeStockPages( $urls, [] ) );
            return;
        }
        if ( $path === '/alias-test-purge/' ) {
            $sameSite = $cache::purgePage( 'http://store-alias.example.test:' . $_SERVER['SERVER_PORT'] . '/local-stock/' );
            $unknown = $cache::purgePage( 'http://unconfigured.example.test:' . $_SERVER['SERVER_PORT'] . '/local-stock/' );
            // 其他外掛給的網址（ys_cache_purge_urls）：網站本身與設定的網域別名是本站的頁面，其他網域與看不懂的路徑不是。
            $own = array_map( [ $cache, 'ownAddress' ], [ home_url() . '/local-stock/', 'http://store-alias.example.test:' . $_SERVER['SERVER_PORT'] . '/local-stock/',
                'http://unconfigured.example.test:' . $_SERVER['SERVER_PORT'] . '/local-stock/', home_url() . '/local/../stock/', home_url() . '/local%2Fstock/' ] );
            echo json_encode( [ $sameSite[0]['status'], $unknown[0]['status'], $own ] );
            return;
        }
        if ( $path === '/given-purge/' ) {
            // do_action( 'ys_cache_purge_urls' ) 走真正的接線：別名網域的網址是本站的頁面；別的網站的網址不算，超過 300 個也不清全站。
            $generation = YangSheep\Cache\Database\YSCacheSettingsRepo::generation();
            $GLOBALS['fixture_given']['ys_cache_purge_urls']( [ 'http://store-alias.example.test:' . $_SERVER['SERVER_PORT'] . '/local-stock/',
                ...array_map( static fn ( int $i ): string => 'https://unconfigured.example.test/' . $i . '/', range( 1, 301 ) ) ] );
            $GLOBALS['fixture_given']['shutdown']();
            echo json_encode( $generation === YangSheep\Cache\Database\YSCacheSettingsRepo::generation() );
            return;
        }
        if ( $path === '/settings-roundtrip-purge/' ) {
            $saved = $cache::save( [ 'ttl_seconds' => 61, 'ttl_unit' => 'min', 'auto_purge' => false ] );
            echo json_encode( [ 'saved' => $saved ] + array_intersect_key( $cache::settings(), array_flip( [ 'ttl_seconds', 'ttl_unit', 'auto_purge' ] ) ) );
            return;
        }
        if ( str_starts_with( $path, '/auto-' ) ) {
            $cache->invalidateOnChange();
            $result = [ 'generation' => YangSheep\Cache\Database\YSCacheSettingsRepo::generation() ];
            if ( $path === '/auto-off-purge/' ) {
                // 關閉自動清除時逐頁清除也不做：回傳 false，YSCacheInvalidation 不再計算上一篇／下一篇。
                $result['pages'] = $cache->invalidateStockOnChange( [ home_url( '/local-other/' ) ], true );
            }
            echo json_encode( $result );
            return;
        }
        $results = $path === '/site-purge/' ? $cache::purge( 'all' ) : $cache::purgePage( home_url() . '/local' );
        echo json_encode( $results );
        return;
    }
    // 以 asked/ 結尾：Polylang 依訪客的偏好決定這一頁的語言。
    if ( str_ends_with( $path, 'asked/' ) ) {
        require __DIR__ . '/fixtures/polylang.php';
    }
    // 以 crawled/ 結尾：Cookie Notice 不對爬蟲顯示同意聲明。
    $noticed = str_ends_with( $path, 'crawled/' );
    if ( $noticed ) {
        require __DIR__ . '/fixtures/crawler-plugins.php';
    }
    // PixelYourSite 的主物件：old-pys 是不讀 pys_skip_session 的舊版，new-pys 是讀得到篩選器的版本。
    if ( str_contains( $path, 'old-pys' ) || str_contains( $path, 'new-pys' ) ) {
        require __DIR__ . '/fixtures/pixelyoursite.php';
        $GLOBALS['fixture_pys'] = str_contains( $path, 'old-pys' ) ? new PixelYourSite\LegacyPYS() : new PixelYourSite\CurrentPYS();
    }
    // wp 之前就確定不會寫入的請求：外掛在 init 送出禁止快取或 Set-Cookie 標頭、外掛讓未登入訪客各有自己的 nonce、
    // TranslatePress 依瀏覽器自動切換語言、購物車頁（WordPress 內的快取在 wp 最後送出 no-store）。
    if ( $path === '/local-early-private-pys/' ) {
        header( 'Cache-Control: no-cache' );
    }
    if ( $path === '/local-early-cookie-pys/' ) {
        header( 'Set-Cookie: fixture-plugin=1; path=/', false );
    }
    if ( str_ends_with( $path, 'jetpack-vary-pys/' ) ) {
        // 已連線的 Jetpack 在 init 送出的 Vary，比 PixelYourSite 在 wp 開 session 更早。
        header( 'Vary: accept, content-type' );
    }
    if ( $path === '/local-guest-nonce-pys/' ) {
        $GLOBALS['wp_filter']['nonce_user_logged_out'] = (object) [ 'callbacks' => [ 10 => [ 'fixture_guest_nonce' => [ 'function' => 'fixture_guest_nonce', 'accepted_args' => 2 ] ] ] ];
    }
    if ( $path === '/local-autodetect-pys/' ) {
        class TRP_Translate_Press {}
        class TRP_IN_Automatic_Language_Detection {}
    }
    if ( $path === '/local-cart-pys/' ) {
        function WC() {}
        function is_cart() { return true; }
        function is_checkout() { return false; }
    }
    if ( str_starts_with( $path, '/translated-' ) || $path === '/edge-translated/' || str_ends_with( $path, '-translated-slug/' ) ) {
        // TranslatePress 的非預設語言：translate_page() 是 init 開始的輸出緩衝，翻譯整頁時先以同一個方法翻譯頁面裡的 HTML 片段，
        // 每一次都以 trp_translated_html 結束。/translated-token/ 的訪客權杖只出現在翻譯後的整頁。/translated-snippet/ 的篩選器不是從
        // translate_page() 套用的，不能確定拿到的是整頁。/edge-translated/ 開了自動翻譯，不替爬蟲翻譯。以 -translated-slug/ 結尾：
        // SEO Pack 在這次渲染裡翻譯並存下了這一頁的 slug，之後這個網址會轉址。
        class TRP_Translate_Press {}
        $TRP_LANGUAGE = 'de_DE';
        ob_start( [ new class( $cache ) {
            public function __construct( private YangSheep\Cache\YSCache $cache ) {}
            public function translate_snippet( string $output ): string {
                return $this->cache->rewriteTranslatedHtml( str_replace( '<p>fixture</p>', '<p>Vorlage</p>', $output ), 'de_DE', 'en_US', false );
            }
            public function translate_page( string $output ): string {
                $crawler = $GLOBALS['path'] === '/edge-translated/' && str_contains( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 'Googlebot' );
                if ( ! $crawler && str_contains( $output, '<p>fixture</p>' ) ) {
                    $output = str_replace( '<p>fixture</p>', $this->translate_page( '<p>Vorlage</p>' )
                        . ( $GLOBALS['path'] === '/translated-token/' ? '<script>example = {"guestToken":"fixture"};</script>' : '' )
                        . ( $GLOBALS['path'] === '/translated-nonce/' ? '<script nonce="fixture">example();</script>' : '' ), $output );
                }
                foreach ( str_ends_with( $GLOBALS['path'], '-translated-slug/' ) ? $GLOBALS['fixture_slug_hooks'] ?? [] : [] as $callback ) {
                    $callback( [ 'nodes' => [ [ 'type' => 'post_slug', 'post_id' => 7 ] ] ], [ 'Neuer Slug' ] );
                }
                return $this->cache->rewriteTranslatedHtml( $output, 'de_DE', 'en_US', false );
            }
        }, $path === '/translated-snippet/' ? 'translate_snippet' : 'translate_page' ] );
    }
    // 以 -spelled/ 結尾：WordPress 正規化後才找到內容的別名寫法（YSCacheAliases）。佈景之後以 query_posts() 等改了查詢時不受影響。
    $alias = (object) [ 'query_vars' => [ 'page_id' => '00' ] ];
    $wp = str_ends_with( $path, '-spelled/' ) ? $alias : null;
    $cache->holdExternalHtml();
    $cache->captureGeneration();
    $cache->reviewSharedRender();
    $wp = $wp === null ? $alias : null;
    if ( str_contains( $path, 'pys' ) ) {
        // PixelYourSite 在 wp 優先序 10 呼叫 session_start()；PHP 的 session.cache_limiter=nocache 隨之送出這些標頭。讀得到
        // pys_skip_session 的版本在篩選器回傳 true 時不呼叫；舊版只有拿掉 controllSessionStart 這個動作時才不會呼叫。
        $removed = isset( $GLOBALS['fixture_pys'] ) &&
            in_array( [ 'wp', [ $GLOBALS['fixture_pys'], 'controllSessionStart' ], 10 ], $GLOBALS['fixture_removed_actions'] ?? [], true );
        header( 'X-Fixture-Pys-Action: ' . ( $removed ? 'removed' : 'kept' ) );
        $skip = false;
        if ( ! str_contains( $path, 'old-pys' ) ) {
            foreach ( $GLOBALS['fixture_pys_skip'] ?? [] as $callback ) {
                $skip = $callback( $skip );
            }
        }
        if ( ! $skip && ! $removed ) {
            header( 'Set-Cookie: PHPSESSID=fixture-pys; path=/', false );
            header( 'Expires: Thu, 19 Nov 1981 08:52:00 GMT' );
            header( 'Cache-Control: no-store, no-cache, must-revalidate' );
            header( 'Pragma: no-cache' );
        }
    }
    if ( $path === '/local-cart-pys/' ) {
        ( $GLOBALS['fixture_cart_header_hook'] )();
    }
    header( 'Content-Type: text/html; charset=UTF-8' );
    header( $path === '/nonce-header/' ? 'Content-Security-Policy: script-src \'nonce-fixture\'' : 'Content-Security-Policy: upgrade-insecure-requests' );
    header( 'Strict-Transport-Security: max-age=63072000' );
    header( 'Permissions-Policy: camera=()' );
    header( 'Cross-Origin-Embedder-Policy: unsafe-none' );
    header( 'Cross-Origin-Opener-Policy: unsafe-none' );
    header( 'Cross-Origin-Resource-Policy: cross-origin' );
    if ( $path === '/already-private/' ) {
        header( 'Cache-Control: private' );
    }
    if ( str_ends_with( $path, '-jetpack-vary/' ) ) {
        // 已連線的 Jetpack 在 init 判斷前台請求時送出的 Vary（Request::is_frontend()）。
        header( 'Vary: accept, content-type' );
    }
    $cache->protectPrivateResponse();
    if ( in_array( $path, [ '/local-late-woo-cart/', '/local-late-ys-cart/', '/local-late-non-cart/' ], true ) ) {
        if ( $path === '/local-late-woo-cart/' ) {
            function WC() {}
            function is_cart() { return true; }
            function is_checkout() { return false; }
        }
        if ( $path === '/local-late-ys-cart/' ) {
            define( 'YS_ECOMMERCE_VERSION', 'test' );
            function get_query_var( $name, $default ) {
                return $name === 'ys_ec_checkout_partition' ? 'fixture' : $default;
            }
        }
        header_register_callback( static function (): void {
            header( 'X-Fixture-Header-Callback: preserved' );
        } );
        ( $GLOBALS['fixture_cart_header_hook'] )();
        // Emulate a WooCommerce Coming Soon callback whose template_include handler exits.
        header( 'Cache-Control: max-age=60', true );
        echo '<!doctype html><html><p>Coming soon</p></html>';
        exit;
    }
    if ( $cache->serveOrCapture( 'test-template' ) !== 'test-template' ) {
        $cache->renderCachedPage();
        return;
    }
    if ( str_contains( $path, 'plugin-nonce' ) ) {
        // 外掛在樣板裡產生有效期較短的 nonce：目前的半週期剩 40 秒（-ending/ 剩 1 秒）。設定的壽命是 180 秒。
        $GLOBALS['fixture_plugin_life'] = 2 * ( time() + ( str_ends_with( $path, '-ending/' ) ? 1 : 40 ) );
        apply_filters( 'nonce_life', DAY_IN_SECONDS, 'fixture-plugin' );
    }
    if ( in_array( $path, [ '/late-cookie/', '/local-late-cookie/' ], true ) ) {
        header( 'Set-Cookie: fixture=private; HttpOnly' );
    }
    if ( str_ends_with( $path, 'late-timing/' ) ) {
        // 渲染開始後才送出、與頁面內容無關的標頭。
        header( 'Server-Timing: wp-before-template;dur=53.2' );
        header( 'Link: </hero.webp>; rel=preload; as=image', false );
        header( 'X-Fixture-Late: 1' );
    }
    $lateHeader = [ '/local-late-private/' => 'Cache-Control: private', '/local-late-vary/' => 'Vary: Cookie', '/local-late-pragma/' => 'Pragma: no-cache', '/local-late-type/' => 'Content-Type: application/xhtml+xml',
        '/local-late-policy/' => "Content-Security-Policy: script-src 'nonce-5f4dcc3b5aa765d6'", '/local-late-validator/' => 'ETag: "plugin"', '/local-late-accel/' => 'X-Accel-Expires: off', '/local-late-expires/' => 'Expires: 0',
        '/edge-late-vary/' => 'Vary: Cookie', '/late-private/' => 'Cache-Control: private', '/local-tagged-private/' => 'Cache-Control: private',
        '/native-tagged-private/' => 'Cache-Control: private' ][ $path ] ?? null;
    if ( $lateHeader !== null ) {
        header( $lateHeader );
    }
    if ( $path === '/local-late-guest-nonce/' ) {
        // 外掛在樣板輸出期間才讓每位訪客有自己的 nonce 身分：頁面裡是這位訪客的 nonce，本機寫入端在輸出時再查一次。
        $GLOBALS['wp_filter']['nonce_user_logged_out'] = (object) [ 'callbacks' => [ 10 => [ 'fixture_guest_nonce' => [ 'function' => 'fixture_guest_nonce', 'accepted_args' => 2 ] ] ] ];
    }
    if ( $native ) {
        header( 'X-LiteSpeed-Cache-Control: public,max-age=300,esi=on', true );
        header( 'X-LiteSpeed-Tag: native-fixture', true );
    }
    if ( $path === '/native-late-private/' ) {
        header( 'Cache-Control: private', true );
    }
    if ( $path === '/native-stale-generation/' ) {
        YangSheep\Cache\Database\YSCacheSettingsRepo::invalidate();
    }
    if ( in_array( $path, [ '/guest-token/', '/native-guest-token/', '/nginx-guest-token/' ], true ) ) {
        echo '<!doctype html><html><script>example = {"guestToken":"fixture"};</script></html>';
    } elseif ( str_ends_with( $path, '-inline-nonce/' ) ) {
        // 網頁伺服器送出 nonce 型 CSP（WordPress 看不到），PHP 只把這次的 nonce 印進內嵌腳本。
        echo '<!doctype html><html><script nonce="fixture">example();</script><p>fixture</p></html>';
    } elseif ( str_ends_with( $path, '-fixed-nonce/' ) ) {
        // Facebook 粉絲專頁的嵌入碼：外部腳本帶著固定的 nonce 屬性，網站沒有 nonce 型 CSP。
        echo '<!doctype html><html><p>fixture</p><script async defer crossorigin="anonymous" src="https://connect.facebook.net/zh_TW/sdk.js#xfbml=1&version=v18.0" nonce="AbCdEf12"></script></html>';
    } elseif ( $noticed && ! Cookie_Notice()->bot_detect->is_crawler() ) {
        echo '<!doctype html><html><p>fixture</p><div id="cookie-notice">Cookies</div></html>';
    } elseif ( str_contains( $path, 'tagged' ) ) {
        echo '<!doctype html><html><p>fixture</p><a href="/product/soap/">Soap</a></html>';
    } else {
        echo '<!doctype html><html><p>fixture</p></html>';
    }
    if ( str_starts_with( $path, '/native-plugin-nonce' ) ) {
        // LiteSpeed Cache 可能在 shutdown 先算好標頭（litespeed_control_finalize），之後才以輸出緩衝檢查頁面內容。
        $cache->limitLiteSpeedTtl();
    }
    return;
}

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

function check( $actual, $expected, $label ) {
    if ( $actual !== $expected ) {
        throw new RuntimeException( $label . ': ' . var_export( [ $actual, $expected ], true ) );
    }
}

function request( string $address, string $path, array $headers = [], string $method = 'GET' ): array {
    $context = stream_context_create( [ 'http' => [ 'method' => $method, 'header' => $headers, 'timeout' => 5 ] ] );
    $body = @file_get_contents( 'http://' . $address . $path, false, $context );
    // 中斷的頁面沒有標頭，看起來和「照規則沒有送」一樣。
    if ( str_contains( (string) $body, 'Fatal error' ) ) {
        throw new RuntimeException( $path . ":\n" . strip_tags( (string) $body ) );
    }
    $received = [];
    $lines = function_exists( 'http_get_last_response_headers' ) ? http_get_last_response_headers() : ( $http_response_header ?? [] );
    foreach ( $lines ?? [] as $line ) {
        $header = explode( ':', $line, 2 );
        if ( count( $header ) === 2 ) {
            $received[ strtolower( $header[0] ) ] = trim( $header[1] );
        }
    }
    return [ $body, $received ];
}

$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
if ( ! $socket ) {
    throw new RuntimeException( 'Unable to reserve a local port.' );
}
$address = stream_socket_get_name( $socket, false );
fclose( $socket );
$root = sys_get_temp_dir() . '/ys-cache-delegated-' . bin2hex( random_bytes( 8 ) );
mkdir( $root, 0700 );
$log = $root . '/server.log';
$environment = array_merge( getenv(), [ 'YS_CACHE_TEST_STORAGE' => $root ] );
$process = proc_open( [ PHP_BINARY, '-S', $address, __FILE__ ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $log, 'a' ], 2 => [ 'file', $log, 'a' ] ], $pipes, dirname( __DIR__ ), $environment );

try {
    if ( ! is_resource( $process ) ) {
        throw new RuntimeException( 'Unable to start PHP for native headers.' );
    }
    for ( $i = 0; $i < 50; $i++ ) {
        $ready = @stream_socket_client( 'tcp://' . $address, $code, $error, 0.1 );
        if ( $ready ) {
            fclose( $ready );
            break;
        }
        usleep( 20000 );
    }

    $before = time();
    [ , $headers ] = request( $address, '/native-public/' );
    check( $headers['x-litespeed-cache-control'] ?? '', 'public,max-age=300,esi=on', 'Public guest may use the verified native cache' );
    foreach ( [ '/native-late-private/', '/native-guest-token/', '/native-unverified/' ] as $path ) {
        [ , $headers ] = request( $address, $path );
        check( $headers['x-litespeed-cache-control'] ?? '', 'no-cache,esi=on', 'Reject native caching for ' . $path );
        check( $headers['cache-control'] ?? '', 'private, no-cache, no-store, must-revalidate', 'Reject edge caching for ' . $path );
    }
    [ , $headers ] = request( $address, '/native-edge/' );
    check( $headers['x-litespeed-cache-control'] ?? '', 'public,max-age=300,esi=on', 'Native header remains public when HTML edge caching is approved' );
    check( str_contains( $headers['cache-control'] ?? '', 's-maxage=' ), true, 'Native shutdown metadata allows the verified edge to cache public HTML' );
    [ , $headers ] = request( $address, '/nginx-standard/' );
    check( $headers['x-ys-cache'] ?? '', 'DELEGATED', 'The verified Nginx owner receives eligible HTML' );
    check( str_starts_with( $headers['x-accel-expires'] ?? '', '@' ), true, 'Nginx receives an absolute, nonce-aware cache expiry' );
    foreach ( [ '/nginx-unverified/', '/nginx-offline/', '/nginx-guest-token/' ] as $path ) {
        [ , $headers ] = request( $address, $path );
        check( $headers['x-accel-expires'] ?? '', '0', 'Nginx keeps unverified or stateful HTML private for ' . $path );
        check( str_contains( $headers['cache-control'] ?? '', 'no-store' ), true, 'An upstream cache cannot store the rejected Nginx response' );
    }
    // 等著接手、少了 WP Rocket 的排除規則，還沒決定：交給伺服器快取或 CDN 的頁面也不送出。加過排除規則，或在設定頁關掉的，照常交給它們。
    foreach ( [ 'held' => false, 'added' => true, 'off' => true ] as $state => $shared ) {
        foreach ( [ '/' . $state . '/' => [ 'x-accel-expires', '~\A@~' ], '/nginx-' . $state . '/' => [ 'x-accel-expires', '~\A@~' ], '/native-' . $state . '/' => [ 'x-litespeed-cache-control', '~\Apublic~' ],
            '/edge-' . $state . '/' => [ 'cache-control', '~s-maxage=~' ] ] as $path => [ $name, $public ] ) {
            [ $body, $headers ] = request( $address, $path );
            check( [ str_contains( $body, 'fixture' ), preg_match( $public, $headers[ $name ] ?? '' ) === 1, str_contains( $headers['cache-control'] ?? '', 'no-store' ) ], [ true, $shared, ! $shared ],
                'A server cache or CDN may keep the page: ' . $path );
        }
    }
    [ $body, $headers ] = request( $address, '/guest/' );
    check( $body, '<!doctype html><html><p>fixture</p></html>', 'Successful public guest render' );
    check( $headers['x-ys-cache'] ?? '', 'DELEGATED', 'Only safe guest HTML is delegated' );
    $expiry = $headers['x-accel-expires'] ?? '';
    check( preg_match( '/\A@(\d+)\z/', $expiry, $expires ) === 1 && (int) $expires[1] >= $before + 180
        && (int) $expires[1] <= time() + 180, true, 'FastCGI gets the configured absolute TTL after full render' );
    check( $headers['content-security-policy'] ?? '', 'upgrade-insecure-requests', 'CSP remains' );
    // 樣板裡外掛自己的 nonce 只剩 40 秒的半週期：轉交的伺服器、LiteSpeed、CDN 都只存到那時；剩 1 秒就不共用。
    foreach ( [ '/plugin-nonce/' => 'Enhance', '/nginx-plugin-nonce/' => 'Nginx' ] as $path => $label ) {
        $before = time();
        [ , $headers ] = request( $address, $path );
        check( preg_match( '/\A@(\d+)\z/', $headers['x-accel-expires'] ?? '', $expires ) === 1 && (int) $expires[1] >= $before + 37
            && (int) $expires[1] <= time() + 38, true, $label . ' stores the page until the plugin nonce period ends' );
        [ , $headers ] = request( $address, str_replace( 'plugin-nonce/', 'plugin-nonce-ending/', $path ) );
        check( [ $headers['x-accel-expires'] ?? '', str_contains( $headers['cache-control'] ?? '', 'no-store' ) ], [ '0', true ], $label . ' does not store a page whose plugin nonce period is ending' );
    }
    [ , $headers ] = request( $address, '/native-plugin-nonce/' );
    check( [ $headers['x-litespeed-cache-control'] ?? '', in_array( (int) ( $headers['x-fixture-native-ttl'] ?? 0 ), [ 36, 37, 38 ], true ) ], [ 'public,max-age=300,esi=on', true ],
        'LiteSpeed stores a page until the plugin nonce period ends' );
    [ , $headers ] = request( $address, '/native-plugin-nonce-ending/' );
    check( [ $headers['x-litespeed-cache-control'] ?? '', str_contains( $headers['cache-control'] ?? '', 'no-store' ) ], [ 'no-cache,esi=on', true ], 'LiteSpeed does not store a page whose plugin nonce period is ending' );
    check( $headers['strict-transport-security'] ?? '', 'max-age=63072000', 'HSTS remains' );
    check( $headers['permissions-policy'] ?? '', 'camera=()', 'Permissions Policy remains' );
    check( $headers['cross-origin-embedder-policy'] ?? '', 'unsafe-none', 'COEP remains' );
    check( $headers['cross-origin-opener-policy'] ?? '', 'unsafe-none', 'COOP remains' );
    check( $headers['cross-origin-resource-policy'] ?? '', 'cross-origin', 'CORP remains' );
    // TranslatePress 的翻譯頁以翻譯後的整頁判斷能不能交給外層快取，不是先翻譯完的片段。
    foreach ( [ '/translated-page/' => [ 'DELEGATED', false ], '/translated-token/' => [ 'BYPASS', true ], '/translated-nonce/' => [ 'BYPASS', true ], '/translated-snippet/' => [ 'BYPASS', true ] ] as $path => $expected ) {
        [ $body, $headers ] = request( $address, $path );
        check( str_contains( (string) $body, '<p>Vorlage</p>' ), true, 'The visitor receives the translation of ' . $path );
        check( [ $headers['x-ys-cache'] ?? '', str_contains( $headers['cache-control'] ?? '', 'no-store' ) ], $expected, 'The whole translated page decides for ' . $path );
    }

    foreach ( [
        [ '/guest/', [ 'Cookie: wordpress_logged_in_mock=fixture' ] ],
        [ '/guest/', [ 'Cookie: wp_woocommerce_session_mock=fixture' ] ],
        [ '/guest/', [ 'Authorization: Bearer local-fixture' ] ],
        [ '/guest/?test=1', [] ], [ '/guest/', [], 'HEAD' ],
        [ '/protected/', [] ], [ '/nonce-header/', [] ], [ '/already-private/', [] ],
        [ '/late-cookie/', [] ], [ '/guest-token/', [] ], [ '/unverified/', [] ], [ '/nonce-expiring/', [] ],
    ] as $case ) {
        [ $path, $sent ] = $case;
        [ , $headers ] = request( $address, $path, $sent, $case[2] ?? 'GET' );
        check( $headers['x-ys-cache'] ?? '', 'BYPASS', 'WordPress keeps the response private for ' . $path );
        check( $headers['x-accel-expires'] ?? '', '0', 'Do not seed FastCGI cache for ' . $path );
        check( str_contains( $headers['cache-control'] ?? '', 'no-store' ), true, 'Do not seed CDN for ' . $path );
    }
    [ , $headers ] = request( $address, '/tagged/' );
    check( $headers['x-ys-cache'] ?? '', 'DELEGATED', 'YS CLOUD receives a page that lives longer' );
    check( glob( $root . '/ys-cache-*' ), [], 'Delegated mode did not even create a local cache directory' );
    [ , $headers ] = request( $address, '/local/' );
    foreach ( [ '/local-late-woo-cart/', '/local-late-ys-cart/' ] as $path ) {
        [ $body, $cartHeaders ] = request( $address, $path );
        check( $body, '<!doctype html><html><p>Coming soon</p></html>', $path . ' vendor page body' );
        check( $cartHeaders['cache-control'] ?? '', 'private, no-cache, no-store, must-revalidate', $path . ' late replacement cannot publish cart headers' );
        check( $cartHeaders['x-accel-expires'] ?? '', '0', $path . ' origin cache held' );
        check( $cartHeaders['x-fixture-header-callback'] ?? '', 'preserved', $path . ' existing header callback retained' );
    }
    [ , $nonCartHeaders ] = request( $address, '/local-late-non-cart/' );
    check( $nonCartHeaders['cache-control'] ?? '', 'max-age=60', 'unrelated route keeps its vendor policy' );
    check( $headers['x-ys-cache'] ?? '', 'MISS', 'Local cache is available after switching back' );
    check( count( glob( $root . '/ys-cache-*/*/*.html' ) ), 1, 'Local cache writes a file in local mode' );
    [ , $headers ] = request( $address, '/local/' );
    check( $headers['x-ys-cache'] ?? '', 'HIT', 'Local cache can serve a hit after switching back' );
    // WordPress 內的快取：檔案的修改時間往前調，read() 在外掛的 nonce 半週期結束時就視為過期；剩 1 秒的不寫入。
    $localFiles = static fn (): array => glob( $root . '/ys-cache-*/*/*.html' );
    $known = $localFiles();
    $before = time();
    [ , $headers ] = request( $address, '/local-plugin-nonce/' );
    $added = array_values( array_diff( $localFiles(), $known ) );
    check( [ $headers['x-ys-cache'] ?? '', count( $added ) ], [ 'MISS', 1 ], 'Store a page with a plugin nonce locally' );
    clearstatcache();
    $usable = (int) filemtime( $added[0] ) + 180 - $before;
    check( $usable >= 37 && $usable <= 40, true, 'The local copy expires with the plugin nonce period' );
    [ , $headers ] = request( $address, '/local-plugin-nonce/' );
    check( $headers['x-ys-cache'] ?? '', 'HIT', 'Serve the local copy until then' );
    touch( $added[0], time() - 180 );
    [ , $headers ] = request( $address, '/local-plugin-nonce/' );
    check( $headers['x-ys-cache'] ?? '', 'MISS', 'Render the page again afterwards' );
    $known = $localFiles();
    [ , $headers ] = request( $address, '/local-plugin-nonce-ending/' );
    check( [ $headers['x-ys-cache'] ?? '', $localFiles() ], [ 'BYPASS', $known ], 'Do not store a page whose plugin nonce period is ending' );
    request( $address, '/local-other/' );
    [ $results ] = request( $address, '/single-purge/', [], 'POST' );
    check( json_decode( $results, true )[0]['status'] ?? '', 'ok', 'Single-page purge succeeded' );
    [ , $headers ] = request( $address, '/local/' );
    check( $headers['x-ys-cache'] ?? '', 'MISS', 'Page purge invalidates the slash variant of the target' );
    [ , $headers ] = request( $address, '/local-other/' );
    check( $headers['x-ys-cache'] ?? '', 'HIT', 'Page purge preserves the unrelated warm page' );
    [ $offGeneration ] = request( $address, '/auto-off-purge/', [], 'POST' );
    check( json_decode( $offGeneration, true )['generation'] ?? '', '1', 'Master off preserves local files on content edits' );
    check( json_decode( $offGeneration, true )['pages'] ?? null, false, 'Master off reports that no page was purged' );
    [ , $headers ] = request( $address, '/local-other/' );
    check( $headers['x-ys-cache'] ?? '', 'HIT', 'A content edit leaves HTML intact when automatic purge is off' );
    [ $onGeneration ] = request( $address, '/auto-on-purge/', [], 'POST' );
    check( json_decode( $onGeneration, true )['generation'] !== '1', true, 'Master on invalidates local HTML on content edits' );
    [ , $headers ] = request( $address, '/local-other/' );
    check( $headers['x-ys-cache'] ?? '', 'MISS', 'Content edits invalidate HTML when automatic purge is on' );
    [ $results ] = request( $address, '/site-purge/', [], 'POST' );
    check( json_decode( $results, true )[0]['status'] ?? '', 'ok', 'Whole-site purge succeeded' );
    foreach ( [ '/local/', '/local-other/' ] as $path ) {
        [ , $headers ] = request( $address, $path );
        check( $headers['x-ys-cache'] ?? '', 'MISS', 'Whole-site purge invalidates ' . $path );
    }

    // 快取標籤：交給本機快取、Nginx、CDN 或 LiteSpeed 的每一次渲染各附加一行，從本機快取送出的頁面不必再記。
    $tagFile = glob( $root . '/ys-cache-*', GLOB_ONLYDIR )[0] . '/tags.tsv';
    $tagLines = static fn (): array => is_file( $tagFile ) ? file( $tagFile, FILE_IGNORE_NEW_LINES ) : [];
    check( $tagLines(), [], 'Pages that live three minutes are not tagged' );
    $soap = '~' . substr( strtr( base64_encode( md5( '/product/soap', true ) ), '+/', '-_' ), 0, 6 );
    $tagged = static function ( string $path, string $expected, array $sent = [], string $method = 'GET' ) use ( $address, $tagLines, $soap ): ?string {
        $before = $tagLines();
        $from = time();
        [ $body, $headers ] = request( $address, $path, $sent, $method );
        check( str_starts_with( $path, '/native-' ) ? $headers['x-litespeed-cache-control'] ?? '' : $headers['x-ys-cache'] ?? '', $expected, 'The response of ' . $method . ' ' . $path );
        $added = array_slice( $tagLines(), count( $before ) );
        if ( $added === [] ) {
            return null;
        }
        [ $start, $expires, $variant, $page, $tags ] = explode( "\t", $added[0] );
        check( [ count( $added ), $page, $tags ], [ 1, $path, $soap ], 'One line with the links of ' . $path );
        check( [ (float) $start >= $from - 1 && (float) $start <= time() + 1, (int) $expires >= $from + 1795 && (int) $expires <= time() + 1800 ], [ true, true ],
            'The line of ' . $path . ' carries the start of the request and the lifetime of the copy' );
        check( preg_match( '/\A' . ( in_array( 'X-Fixture-Https: 1', $sent, true ) ? 's' : 'h' ) . '[0-9a-f]{8}\z/', $variant ), 1, 'The line of ' . $path . ' names the scheme of the copy' );
        return $variant;
    };
    $variant = $tagged( '/local-tagged/', 'MISS' );
    check( is_string( $variant ), true, 'A page stored in the local cache is tagged' );
    check( $tagged( '/local-tagged/', 'HIT' ), null, 'A page served from the local cache is not tagged again' );
    check( [ $tagged( '/edge-tagged/', 'MISS' ), $tagged( '/edge-tagged/', 'HIT' ) ], [ $variant, null ], 'A page for the CDN is tagged once, when it is rendered' );
    check( $tagged( '/nginx-tagged/', 'DELEGATED' ), $variant, 'A page for Nginx is tagged' );
    check( $tagged( '/native-tagged/', 'public,max-age=300,esi=on' ), $variant, 'A page for LiteSpeed is tagged' );
    // 同一個網址的手機版與另一個語言是不同的副本。
    $copies = [ $variant, $tagged( '/nginx-tagged/', 'DELEGATED', [ 'X-Fixture-Phone: 1' ] ), $tagged( '/nginx-tagged/', 'DELEGATED', [ 'X-Fixture-Locale: de_DE' ] ) ];
    check( count( array_unique( array_filter( $copies ) ) ), 3, 'Each device and language has its own line' );
    check( $tagged( '/nginx-tagged/', 'DELEGATED', [ 'X-Fixture-Https: 1' ] ), 's' . substr( $variant, 1 ), 'A page that was requested over HTTPS' );
    check( request( $address, '/nginx-tagged/' )[1]['x-fixture-tag-job'] ?? '', 'YangSheep\Cache\YSCacheTagIndex::run, YangSheep\Cache\YSCacheCatchUp::reloadSchedule',
        'The job that clears the tagged pages has a handler, and the list of jobs is read again after it' );
    foreach ( [
        [ '/local-tagged-private/', 'BYPASS' ], [ '/native-tagged-private/', 'no-cache,esi=on' ], [ '/local-tagged-auto-off/', 'MISS' ], [ '/nginx-tagged-auto-off/', 'DELEGATED' ],
        [ '/nginx-tagged/', 'BYPASS', [ 'Cookie: wordpress_logged_in_mock=fixture' ] ], [ '/nginx-tagged/', 'BYPASS', [], 'HEAD' ],
    ] as $case ) {
        check( $tagged( ...$case ), null, 'No line for a response that is not stored, or while automatic purging is off: ' . $case[0] );
    }
    foreach ( [ [ '/local-tagged-spelled/', 'MISS' ], [ '/nginx-tagged-spelled/', 'DELEGATED' ], [ '/native-tagged-spelled/', 'public,max-age=300,esi=on' ] ] as $case ) {
        check( $tagged( ...$case ), null, 'An address that visitors can make up for the same page is cached as before, but not tagged: ' . $case[0] );
    }
    foreach ( [ [ '/local-tagged-device-error/', 'MISS' ], [ '/local-tagged-device-error/', 'HIT' ], [ '/native-tagged-device-error/', 'public,max-age=300,esi=on' ] ] as $case ) {
        check( $tagged( ...$case ), null, 'A failing filter of another plugin only keeps the page out of the tag index: ' . $case[0] );
    }
    check( count( $tagLines() ), 8, 'All lines of this fixture' );
    request( $address, '/site-purge/', [], 'POST' );
    check( is_file( $tagFile ), false, 'Clearing the whole site clears the tag index' );

    foreach ( [ 'MISS', 'HIT' ] as $expected ) {
        [ , $headers ] = request( $address, '/edge/' );
        check( $headers['x-ys-cache'] ?? '', $expected, 'Confirmed HTML CDN scope preserves local cache ' . $expected );
        check( preg_match( '/^public, max-age=0, s-maxage=\d+, must-revalidate$/', $headers['cache-control'] ?? '' ), 1, 'Eligible HTML can enter the CDN cache' );
        check( $headers['x-accel-expires'] ?? '', '0', 'FastCGI remains bypassed when cache storage is local' );
    }
    [ , $headers ] = request( $address, '/edge-plugin-nonce/' );
    check( preg_match( '/s-maxage=(\d+)/', $headers['cache-control'] ?? '', $age ) === 1 && (int) $age[1] <= 38 && (int) $age[1] >= 34, true, 'The CDN stores the page until the plugin nonce period ends' );
    foreach ( [ [ '/edge/', [ 'Cookie: wordpress_logged_in_mock=fixture' ] ], [ '/edge-static/', [] ], [ '/edge-unverified/', [] ] ] as [ $path, $sent ] ) {
        [ , $headers ] = request( $address, $path, $sent );
        check( str_contains( $headers['cache-control'] ?? '', 'no-store' ), true, 'Ineligible edge HTML remains private for ' . $path );
    }
    // 另一個頁面快取在運作、YS CACHE 讓開：只用本機 HTML 時不送 private、no-store（那個快取才能存頁面），也不寫入；
    // 有 CDN 依標頭決定能不能存時照舊保持私人。
    $stored = count( glob( $root . '/ys-cache-*/*/*.html' ) );
    foreach ( [ 1, 2 ] as $attempt ) {
        [ $body, $headers ] = request( $address, '/local-blocked/' );
        check( [ $body, $headers['x-ys-cache'] ?? '', $headers['cache-control'] ?? '' ], [ '<!doctype html><html><p>fixture</p></html>', '', '' ],
            'Leave the page headers to the other page cache in local mode, request ' . $attempt );
    }
    check( count( glob( $root . '/ys-cache-*/*/*.html' ) ), $stored, 'Store nothing while another page cache runs' );
    // 外掛在樣板輸出期間才登記訪客各自的 nonce 身分：本機快取不寫入，下一位訪客不會拿到這位訪客的 nonce。
    foreach ( [ 1, 2 ] as $attempt ) {
        [ , $headers ] = request( $address, '/local-late-guest-nonce/' );
        check( $headers['x-ys-cache'] ?? '', 'BYPASS', 'A page whose guest nonce identity appeared during rendering is not stored, request ' . $attempt );
    }
    check( count( glob( $root . '/ys-cache-*/*/*.html' ) ), $stored, 'Store nothing for a late guest nonce identity' );
    // 渲染開始後才送出的標頭：只有影響能否共用的才讓這次不寫入。
    foreach ( [ 'private', 'vary', 'pragma', 'type', 'policy', 'validator', 'accel', 'expires', 'cookie' ] as $late ) {
        [ , $headers ] = request( $address, '/local-late-' . $late . '/' );
        check( $headers['x-ys-cache'] ?? '', 'BYPASS', 'A late header that matters for sharing blocks the write: ' . $late );
    }
    foreach ( [ '/edge-late-vary/', '/late-private/' ] as $path ) {
        [ , $headers ] = request( $address, $path );
        check( preg_match( '~s-maxage=|public~', $headers['cache-control'] ?? '' ), 0, 'A late header that matters for sharing keeps the page private: ' . $path );
    }
    check( count( glob( $root . '/ys-cache-*/*/*.html' ) ), $stored, 'Store nothing after a late header that matters for sharing' );
    foreach ( [ 'MISS', 'HIT' ] as $expected ) {
        [ , $headers ] = request( $address, '/local-late-timing/' );
        check( $headers['x-ys-cache'] ?? '', $expected, 'Harmless late headers do not matter to the local cache: ' . $expected );
        [ , $headers ] = request( $address, '/edge-late-timing/' );
        check( [ $headers['x-ys-cache'] ?? '', str_contains( $headers['cache-control'] ?? '', 's-maxage=' ) ], [ $expected, true ], 'Harmless late headers do not keep a page from the CDN: ' . $expected );
    }
    [ , $headers ] = request( $address, '/late-timing/' );
    check( [ $headers['x-ys-cache'] ?? '', $headers['server-timing'] ?? '' ], [ 'DELEGATED', 'wp-before-template;dur=53.2' ], 'Harmless late headers do not keep a page from the server cache' );
    // 外部腳本上的固定 nonce（Facebook 嵌入碼）不影響共用；內嵌腳本帶 nonce 時每一層都不存。已連線的 Jetpack 的 Vary: accept, content-type
    // 只進本機快取：WordPress 內的讀取器不把快取頁送給 JSON、XML 請求。CDN、Nginx 與 LiteSpeed 不一定依 Accept 分開存放，
    // 同一個網址依請求的類型回 JSON 的外掛（ActivityPub）會拿到 HTML，所以照 beta.5 不交給它們。
    foreach ( [ 'MISS', 'HIT' ] as $expected ) {
        foreach ( [ '/local-fixed-nonce/', '/local-jetpack-vary/' ] as $path ) {
            [ , $headers ] = request( $address, $path );
            check( $headers['x-ys-cache'] ?? '', $expected, 'The local cache stores ' . $path . ': ' . $expected );
        }
        [ , $headers ] = request( $address, '/edge-fixed-nonce/' );
        check( [ $headers['x-ys-cache'] ?? '', str_contains( $headers['cache-control'] ?? '', 's-maxage=' ) ], [ $expected, true ], 'A fixed nonce on an external script can enter the CDN cache: ' . $expected );
        [ , $headers ] = request( $address, '/edge-jetpack-vary/' );
        check( [ $headers['x-ys-cache'] ?? '', preg_match( '~s-maxage=|public~', $headers['cache-control'] ?? '' ) ], [ $expected, 0 ],
            'A page that negotiates by the request type stays out of the CDN while the local cache stores it: ' . $expected );
    }
    [ , $headers ] = request( $address, '/local-inline-nonce/' );
    check( $headers['x-ys-cache'] ?? '', 'BYPASS', 'The local cache does not store a page whose inline script carries a nonce' );
    [ , $headers ] = request( $address, '/edge-inline-nonce/' );
    check( [ $headers['x-ys-cache'] ?? '', str_contains( $headers['cache-control'] ?? '', 's-maxage=' ) ], [ 'BYPASS', false ], 'An inline script with a nonce keeps the page out of the CDN' );
    foreach ( [ '/native-fixed-nonce/' => 'public,max-age=300,esi=on', '/native-jetpack-vary/' => 'no-cache,esi=on', '/native-inline-nonce/' => 'no-cache,esi=on' ] as $path => $expected ) {
        [ , $headers ] = request( $address, $path );
        check( $headers['x-litespeed-cache-control'] ?? '', $expected, 'LiteSpeed caching for ' . $path );
    }
    [ , $headers ] = request( $address, '/nginx-fixed-nonce/' );
    check( [ $headers['x-ys-cache'] ?? '', str_starts_with( $headers['x-accel-expires'] ?? '', '@' ) ], [ 'DELEGATED', true ], 'Nginx receives a page with a fixed nonce on an external script' );
    [ , $headers ] = request( $address, '/nginx-jetpack-vary/' );
    check( [ $headers['x-ys-cache'] ?? '', $headers['x-accel-expires'] ?? '', str_contains( $headers['cache-control'] ?? '', 'no-store' ) ], [ 'BYPASS', '0', true ],
        'Nginx does not receive a page that negotiates by the request type' );
    [ , $headers ] = request( $address, '/nginx-inline-nonce/' );
    check( [ $headers['x-accel-expires'] ?? '', str_contains( $headers['cache-control'] ?? '', 'no-store' ) ], [ '0', true ], 'Nginx does not store a page whose inline script carries a nonce' );
    // ys_cache_allow_html 的回呼丟出例外：頁面完整送出，任何一層都不存。
    foreach ( [ '/local-throwing/' => [ 'x-ys-cache', 'BYPASS' ], '/throwing/' => [ 'x-ys-cache', 'BYPASS' ], '/native-throwing/' => [ 'x-litespeed-cache-control', 'no-cache,esi=on' ] ] as $path => [ $name, $expected ] ) {
        [ $body, $headers ] = request( $address, $path );
        check( [ $body, $headers[ $name ] ?? '' ], [ '<!doctype html><html><p>fixture</p></html>', $expected ], 'A failing ys_cache_allow_html callback only keeps the page out of the cache: ' . $path );
    }
    check( preg_match_all( '~YS CACHE: .+ TypeError: fixture: the ys_cache_allow_html callback failed~', (string) file_get_contents( $log ) ), 3, 'Each failure is logged once' );
    [ , $headers ] = request( $address, '/edge-blocked/' );
    check( str_contains( $headers['cache-control'] ?? '', 'no-store' ), true, 'Keep HTML private for the CDN while another page cache runs' );
    [ , $headers ] = request( $address, '/edge-short/' );
    check( preg_match( '/s-maxage=([1-6]),/', $headers['cache-control'] ?? '' ), 1, 'Shortest matching path lifetime caps eligible edge HTML' );
    request( $address, '/local-short/' );
    sleep( 1 );
    [ , $headers ] = request( $address, '/local-short/' );
    check( $headers['x-ys-cache'] ?? '', 'MISS', 'The local cache honors a shorter path lifetime' );
    [ $roundtrip ] = request( $address, '/settings-roundtrip-purge/', [], 'POST' );
    check( json_decode( $roundtrip, true ), [ 'saved' => true, 'ttl_seconds' => 61, 'ttl_unit' => 'min', 'auto_purge' => false ], 'Store an exact lifetime, display unit, and master auto purge choice' );
    [ , $headers ] = request( $address, '/native-stale-generation/' );
    check( $headers['x-litespeed-cache-control'] ?? '', 'no-cache,esi=on', 'An inflight guest page cannot repopulate native cache after a purge' );
    foreach ( [ '/local-stock/', '/local-stock-zh/', '/local-stock-other/' ] as $path ) {
        request( $address, $path );
        [ , $headers ] = request( $address, $path );
        check( $headers['x-ys-cache'] ?? '', 'HIT', 'Warm inventory fixture ' . $path );
    }
    [ $stock ] = request( $address, '/stock-test-purge/', [], 'POST' );
    check( json_decode( $stock, true )[0]['status'] ?? '', 'ok', 'Scoped background stock purge succeeded' );
    foreach ( [ '/local-stock/' => 'MISS', '/local-stock-zh/' => 'MISS', '/local-stock-other/' => 'HIT' ] as $path => $label ) {
        [ , $headers ] = request( $address, $path );
        check( $headers['x-ys-cache'] ?? '', $label, 'Inventory purge retains unrelated HTML ' . $path );
    }
    [ $alias ] = request( $address, '/alias-test-purge/', [], 'POST' );
    check( json_decode( $alias, true ), [ 'ok', 'error', [ 'http://' . $address . '/local-stock/', 'http://' . $address . '/local-stock/', null, null, null ] ],
        'Page clearing accepts only known aliases, also from other plugins' );
    foreach ( [ '/local-stock/', '/local-stock-other/' ] as $path ) {
        request( $address, $path );
        [ , $headers ] = request( $address, $path );
        check( $headers['x-ys-cache'] ?? '', 'HIT', 'Warm the page that another plugin clears ' . $path );
    }
    [ $given ] = request( $address, '/given-purge/', [], 'POST' );
    check( $given, 'true', 'Addresses of other sites never lead to clearing the whole site' );
    foreach ( [ '/local-stock/' => 'MISS', '/local-stock-other/' => 'HIT' ] as $path => $label ) {
        [ , $headers ] = request( $address, $path );
        check( $headers['x-ys-cache'] ?? '', $label, 'Another plugin clears only the page it names ' . $path );
    }
    [ $nginxReceipt ] = request( $address, '/nginx-page-purge/', [], 'POST' );
    [ $results, $sameSite, $pageMoved ] = json_decode( $nginxReceipt, true );
    check( array_column( $results, 'status' ), [ 'skipped', 'ok' ], 'A single-page purge can reach standard Nginx without local files' );
    check( $sameSite && $pageMoved, true, 'Nginx invalidates only the selected page generation before purging' );
    // 外掛替爬蟲少輸出內容的頁面：WordPress 內的快取、Enhance、獨立 Nginx、CDN 與 LiteSpeed 都不共用。一般訪客的頁面照常共用，
    // 存在本機的也照常送給爬蟲。
    $crawler = [ 'User-Agent: Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ];
    foreach ( [ '/local-crawled/' => [ 'BYPASS', 'MISS' ], '/crawled/' => [ 'BYPASS', 'DELEGATED' ], '/nginx-crawled/' => [ 'BYPASS', 'DELEGATED' ] ] as $path => $expected ) {
        [ $body, $headers ] = request( $address, $path, $crawler );
        check( [ $headers['x-ys-cache'] ?? '', str_contains( (string) $body, 'cookie-notice' ) ], [ $expected[0], false ], 'A page without its cookie notice is not shared: ' . $path );
        check( str_contains( $headers['cache-control'] ?? '', 'no-store' ), true, 'No outer cache may store a page without its cookie notice: ' . $path );
        [ $body, $headers ] = request( $address, $path );
        check( [ $headers['x-ys-cache'] ?? '', str_contains( (string) $body, 'cookie-notice' ) ], [ $expected[1], true ], 'The next visitor shares the page with its cookie notice: ' . $path );
    }
    [ $body, $headers ] = request( $address, '/local-crawled/', $crawler );
    check( [ $headers['x-ys-cache'] ?? '', str_contains( (string) $body, 'cookie-notice' ) ], [ 'HIT', true ], 'A crawler receives the stored page' );
    foreach ( [ '/edge-crawled/' => [ 'cache-control', '~no-store~', '~s-maxage=~' ], '/native-crawled/' => [ 'x-litespeed-cache-control', '~\Ano-cache~', '~\Apublic~' ] ] as $path => [ $name, $private, $public ] ) {
        check( preg_match( $private, request( $address, $path, $crawler )[1][ $name ] ?? '' ), 1, 'A page without its cookie notice stays private: ' . $path );
        check( preg_match( $public, request( $address, $path )[1][ $name ] ?? '' ), 1, 'The page with its cookie notice may be shared: ' . $path );
    }
    // Polylang 依訪客偏好決定語言的頁面：Enhance、獨立 Nginx、LiteSpeed 與 CDN 只看網址，不交給它們。WordPress 內的快取以語言區分，照常。
    foreach ( [ 'Accept-Language: zh-TW', 'Accept-Language: en' ] as $sent ) {
        foreach ( [ '/asked/', '/nginx-asked/' ] as $path ) {
            [ , $headers ] = request( $address, $path, [ $sent ] );
            check( [ $headers['x-ys-cache'] ?? '', $headers['x-accel-expires'] ?? '', str_contains( $headers['cache-control'] ?? '', 'no-store' ) ], [ 'BYPASS', '0', true ],
                'The server cache does not store the language of one visitor: ' . $path . ' ' . $sent );
        }
        check( preg_match( '~\Ano-cache~', request( $address, '/native-asked/', [ $sent ] )[1]['x-litespeed-cache-control'] ?? '' ), 1, 'LiteSpeed does not store the language of one visitor: ' . $sent );
        check( str_contains( request( $address, '/edge-asked/', [ $sent ] )[1]['cache-control'] ?? '', 'no-store' ), true, 'The CDN does not store the language of one visitor: ' . $sent );
    }
    foreach ( [ 'MISS', 'HIT' ] as $expected ) {
        check( request( $address, '/local-asked/' )[1]['x-ys-cache'] ?? '', $expected, 'The cache inside WordPress keeps one copy per language: ' . $expected );
    }
    // WordPress 內的快取存的是翻譯前的頁面，TranslatePress 每次送出時才翻譯：爬蟲命中它時新的文字還是原文，這份翻譯頁不交給 CDN。
    foreach ( [ 'MISS' => [], 'HIT' => [], 'HIT ' => $crawler, ' HIT' => [] ] as $expected => $sent ) {
        [ $body, $headers ] = request( $address, '/edge-translated/', $sent );
        check( [ $headers['x-ys-cache'] ?? '', str_contains( (string) $body, '<p>Vorlage</p>' ), str_contains( $headers['cache-control'] ?? '', 's-maxage=' ), str_contains( $headers['cache-control'] ?? '', 'no-store' ) ],
            [ trim( $expected ), $sent === [], $sent === [], $sent !== [] ], 'Only a translated page reaches the CDN: ' . $expected . ( $sent === [] ? ' for a visitor' : ' for a crawler' ) );
    }
    // TranslatePress 在這次渲染翻譯了這一頁的 slug：這個網址之後會轉址，內容變更時也不會清除它，不交給只看網址的外層快取。
    foreach ( [ '/nginx-translated-slug/' => 'x-accel-expires', '/edge-translated-slug/' => 'cache-control', '/native-translated-slug/' => 'x-litespeed-cache-control' ] as $path => $name ) {
        [ $body, $headers ] = request( $address, $path );
        check( [ str_contains( (string) $body, '<p>Vorlage</p>' ), preg_match( '~\A(?:0\z|no-cache|.*no-store)~', $headers[ $name ] ?? '' ) ], [ true, 1 ],
            'An address that TranslatePress just translated is not handed to an outer cache: ' . $path );
    }
    // PixelYourSite 的 session 讓 PHP 送出 no-store：WordPress 內的快取（本機、交給伺服器快取、LiteSpeed）在 wp 階段請它不要開，
    // 頁面照常寫入與命中。帶著狀態 cookie 的訪客不會拿到共用頁面，session 照常開。
    foreach ( [ 'MISS', 'HIT' ] as $expected ) {
        [ , $headers ] = request( $address, '/local-pys/' );
        check( [ $headers['x-ys-cache'] ?? '', $headers['set-cookie'] ?? '' ], [ $expected, '' ], 'PixelYourSite does not start a session on a shared local render: ' . $expected );
    }
    [ , $headers ] = request( $address, '/pys/' );
    check( [ $headers['x-ys-cache'] ?? '', $headers['set-cookie'] ?? '' ], [ 'DELEGATED', '' ], 'PixelYourSite does not start a session on delegated HTML' );
    [ , $headers ] = request( $address, '/native-pys/' );
    check( [ $headers['x-litespeed-cache-control'] ?? '', $headers['set-cookie'] ?? '' ], [ 'public,max-age=300,esi=on', '' ], 'PixelYourSite does not start a session on LiteSpeed HTML' );
    [ , $headers ] = request( $address, '/local-pys/', [ 'Cookie: wp_woocommerce_session_mock=fixture' ] );
    check( [ $headers['x-ys-cache'] ?? '', $headers['set-cookie'] ?? '' ], [ 'BYPASS', 'PHPSESSID=fixture-pys; path=/' ], 'A visitor with a state cookie keeps the PixelYourSite session' );
    // 舊版 PixelYourSite 不讀 pys_skip_session：共用渲染拿掉它在 wp 開 session 的動作，頁面照常寫入與命中。讀得到篩選器的
    // 版本照常由篩選器處理、不拿掉動作；帶狀態 cookie 的訪客照常開 session。
    foreach ( [ 'MISS', 'HIT' ] as $expected ) {
        [ , $headers ] = request( $address, '/local-old-pys/' );
        check( [ $headers['x-ys-cache'] ?? '', $headers['set-cookie'] ?? '', $headers['x-fixture-pys-action'] ?? '' ], [ $expected, '', 'removed' ],
            'A legacy PixelYourSite does not start a session on a shared local render: ' . $expected );
        [ , $headers ] = request( $address, '/local-new-pys/' );
        check( [ $headers['x-ys-cache'] ?? '', $headers['set-cookie'] ?? '', $headers['x-fixture-pys-action'] ?? '' ], [ $expected, '', 'kept' ],
            'A current PixelYourSite skips its session through the filter: ' . $expected );
    }
    [ , $headers ] = request( $address, '/old-pys/' );
    check( [ $headers['x-ys-cache'] ?? '', $headers['set-cookie'] ?? '' ], [ 'DELEGATED', '' ], 'A legacy PixelYourSite does not start a session on delegated HTML' );
    [ , $headers ] = request( $address, '/local-old-pys/', [ 'Cookie: wp_woocommerce_session_mock=fixture' ] );
    check( [ $headers['x-ys-cache'] ?? '', $headers['set-cookie'] ?? '', $headers['x-fixture-pys-action'] ?? '' ], [ 'BYPASS', 'PHPSESSID=fixture-pys; path=/', 'kept' ],
        'A legacy PixelYourSite keeps the session of a visitor with a state cookie' );
    // 依請求的類型協商的頁面（已連線的 Jetpack）照常寫入本機快取（/edge 也寫入本機），PixelYourSite 不開 session。
    foreach ( [ 'MISS', 'HIT' ] as $expected ) {
        foreach ( [ '/local-jetpack-vary-pys/', '/edge-jetpack-vary-pys/' ] as $path ) {
            [ , $headers ] = request( $address, $path );
            check( [ $headers['x-ys-cache'] ?? '', $headers['set-cookie'] ?? '' ], [ $expected, '' ], 'PixelYourSite does not start a session on a negotiated local render: ' . $path . ' ' . $expected );
        }
    }
    // 一定不會寫入或送出的渲染照常讓 PixelYourSite 開 session，它才記得到訪客的著陸頁：外部快取的規則未驗證、Nginx 沒有設定
    // 清除、外掛在 wp 之前送出禁止快取或 Set-Cookie 標頭、訪客各有自己的 nonce、依瀏覽器自動切換語言、購物車頁，以及只交給
    // Nginx、LiteSpeed 的協商頁面。
    foreach ( [ '/unverified-pys/', '/nginx-unverified-pys/', '/nginx-offline-pys/', '/native-unverified-pys/', '/local-early-private-pys/',
        '/local-early-cookie-pys/', '/local-guest-nonce-pys/', '/local-autodetect-pys/', '/local-cart-pys/',
        '/nginx-jetpack-vary-pys/', '/native-jetpack-vary-pys/', '/jetpack-vary-pys/', '/nginx-held-pys/', '/native-held-pys/', '/held-pys/' ] as $path ) {
        [ , $headers ] = request( $address, $path );
        check( $headers['set-cookie'] ?? '', 'PHPSESSID=fixture-pys; path=/', 'PixelYourSite keeps its session on a render that is never stored: ' . $path );
    }
} catch ( Throwable $error ) {
    fwrite( STDERR, $error->getMessage() . "\n" . (string) @file_get_contents( $log ) );
    $failure = true;
} finally {
    if ( is_resource( $process ) ) {
        fclose( $pipes[0] );
        proc_terminate( $process );
        proc_close( $process );
    }
    @unlink( $log );
    @unlink( $root . '/generations.json' );
    foreach ( glob( $root . '/ys-cache-*/*', GLOB_ONLYDIR ) as $bucket ) {
        foreach ( glob( $bucket . '/*.html' ) as $file ) {
            unlink( $file );
        }
        @unlink( $bucket . '/.lock' );
        rmdir( $bucket );
    }
    foreach ( glob( $root . '/ys-cache-*', GLOB_ONLYDIR ) as $directory ) {
        array_map( 'unlink', glob( $directory . '/tags*' ) );
        rmdir( $directory );
    }
    rmdir( $root );
}

if ( ! empty( $failure ) ) {
    exit( 1 );
}
echo "Delegated HTML native header and disk checks passed.\n";
