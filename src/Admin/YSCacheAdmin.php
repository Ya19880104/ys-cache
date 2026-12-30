<?php

namespace YangSheep\Cache\Admin;

use YangSheep\Cache\YSCache;
use YangSheep\Cache\YSCacheCatchUp;
use YangSheep\Cache\YSCacheCdnDiscovery;
use YangSheep\Cache\YSCacheEarly;
use YangSheep\Cache\YSCacheEarlyStore;
use YangSheep\Cache\YSCacheEnhanceIntegration;
use YangSheep\Cache\YSCacheEnhancePurge;
use YangSheep\Cache\YSCacheIntegrations;
use YangSheep\Cache\YSCacheLiteSpeed;
use YangSheep\Cache\YSCacheNginx;
use YangSheep\Cache\YSCachePreload;
use YangSheep\Cache\YSCacheProviders;
use YangSheep\Cache\YSCacheStorage;
use YangSheep\Cache\YSCacheUpkeep;
use YangSheep\Cache\YSCacheWpConfig;

defined( 'ABSPATH' ) || exit;

final class YSCacheAdmin {
    public const PRELOAD_NOW = 'ys_cache_preload_now';
    public const PRELOAD_RESULT = 'ys-cache-preload';

    public static function register(): void {
        YSCacheWpConfig::register();
        YSCachePostAdmin::register();
        add_action( 'admin_menu', [ self::class, 'menu' ], 25 );
        add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
        add_action( 'wp_ajax_ys_cache_save', [ self::class, 'save' ] );
        add_action( 'wp_ajax_ys_cache_purge', [ self::class, 'purge' ] );
        add_action( 'wp_ajax_ys_cache_enhance', [ self::class, 'enhance' ] );
        add_action( 'wp_ajax_ys_cache_cdn_discover', [ self::class, 'discoverCdn' ] );
        add_action( 'wp_ajax_ys_cache_preload_status', [ self::class, 'preloadStatus' ] );
        add_action( 'admin_post_' . self::PRELOAD_NOW, [ self::class, 'handlePreloadNow' ] );
        add_filter( 'removable_query_args', static fn ( $names ): array => array_merge( is_array( $names ) ? $names : [], [ self::PRELOAD_RESULT ] ) );
        add_filter( 'plugin_action_links_' . plugin_basename( YS_CACHE_FILE ), static function ( $links ): array {
            $links = is_array( $links ) ? $links : [];
            array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'ys-cache' ) . '</a>' );
            return $links;
        } );
    }

    private static function url(): string {
        return admin_url( 'admin.php?page=ys-cache' );
    }

    public static function menu(): void {
        $label = __( 'Cache Management', 'ys-cache' );
        add_menu_page( $label, $label, 'manage_options', 'ys-cache', [ self::class, 'render' ], 'dashicons-performance', 2.1 );
    }

    public static function enqueue(): void {
        $screen = get_current_screen();
        if ( ! $screen || $screen->id !== 'toplevel_page_ys-cache' ) {
            return;
        }
        $url = plugin_dir_url( YS_CACHE_FILE );
        wp_enqueue_style( 'ys-cache-admin', $url . 'assets/css/ys-cache-admin.css', [], YS_CACHE_VERSION );
        wp_enqueue_script( 'ys-cache-admin', $url . 'assets/js/ys-cache-admin.js', [], YS_CACHE_VERSION, true );
    }

    public static function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        // is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的 YSCache（save() 也是）。
        $settings = is_callable( [ YSCache::class, 'knownSettings' ] ) ? YSCache::knownSettings() : YSCache::settings();
        if ( $settings === null ) {
            // 存檔會送出畫面上的每一項：畫面上只有預設值時，不能讓人存下。
            echo '<div class="wrap"><h1>' . esc_html( __( 'Cache Management', 'ys-cache' ) ) . '</h1><div class="notice notice-error"><p>'
                . esc_html( __( 'The settings could not be read from the database. The form is not shown, because saving it now would replace your settings with the defaults. Reload this page. If this message stays, deactivate YS CACHE and activate it again.', 'ys-cache' ) )
                . '</p></div></div>';
            return;
        }
        $blocking = YSCacheTakeover::waiting( $settings ) ? YSCacheTakeover::blocking( $settings ) : YSCache::blockingCache();
        $providers = $settings['providers'];
        $delegated = YSCache::delegatesToCloud( $settings );
        $liteSpeed = YSCacheLiteSpeed::status();
        $nginx = YSCacheNginx::status();
        $storageReady = YSCache::delegatesHtml( $settings ) || YSCache::usesLiteSpeed( $settings ) || YSCacheStorage::directory() !== '';
        $hasEnhanceConnection = YSCacheProviders::enhanceConnection( $providers['enhance'] ?? [] ) !== null;
        $lastAutoPurge = YSCacheEnhancePurge::lastResult();
        $forms = YSCacheIntegrations::formPlugins();
        $integrations = YSCacheIntegrations::activeModules();
        $earlyActive = YSCacheEarly::active( $settings );
        $earlyStats = $earlyActive ? YSCacheEarlyStore::stats( YSCacheEarly::directory() ) : null;
        $preloadStatus = ! empty( $settings['preload'] ) && self::preloadSupports( 'status' ) ? YSCachePreload::status() : null;
        $jobLateness = class_exists( YSCacheCatchUp::class ) ? YSCacheCatchUp::lateness() : null;
        $preloadSchedule = $preloadStatus !== null && $earlyActive && self::preloadSupports( 'schedule' ) ? YSCachePreload::schedule() : null;
        // 這個頁面載入時（admin_init）已經試過在 wp-config.php 開啟 WP_CACHE：結果與要自己修改的檔案。
        $wpConfigStatus = YSCacheWpConfig::status();
        $wpConfigPath = YSCacheWpConfig::located();
        require YS_CACHE_DIR . 'templates/admin/settings.php';
    }

    /** 冷卻中頁面的原因：轉址顯示目標網址，其他依 HTTP 狀態說明。 */
    public static function preloadNote( array $note ): string {
        $status = (int) ( $note['status'] ?? 0 );
        $location = is_string( $note['location'] ?? null ) ? $note['location'] : '';
        if ( $status >= 300 && $status < 400 ) {
            return $location !== ''
                /* translators: 1: the address the page redirects to, 2: HTTP status code. */
                ? sprintf( __( 'redirects to %1$s (HTTP %2$d)', 'ys-cache' ), $location, $status )
                /* translators: %d: HTTP status code. */
                : sprintf( __( 'redirects (HTTP %d)', 'ys-cache' ), $status );
        }
        if ( $status === 404 || $status === 410 ) {
            /* translators: %d: HTTP status code. */
            return sprintf( __( 'no longer exists (HTTP %d)', 'ys-cache' ), $status );
        }
        if ( $status === 200 ) {
            return __( 'was rendered but not cached: it is excluded, or the page carries visitor-specific content', 'ys-cache' );
        }
        if ( $status === 0 ) {
            return __( 'did not respond', 'ys-cache' );
        }
        /* translators: %d: HTTP status code. */
        return sprintf( __( 'answered HTTP %d', 'ys-cache' ), $status );
    }

    /**
     * 預載是否因 PixelYourSite 暫停（YSCachePreload::status() 的 last_failure 記下 pixelyoursite）。暫停時預載在完整預載之前就返回，
     * 「完整預載」的旗標會一直留著，設定頁不顯示「下次執行開始完整預載」，免得與暫停的說明互相矛盾。
     */
    public static function preloadPaused( array $status ): bool {
        return is_array( $status['last_failure'] ?? null ) && ( $status['last_failure']['reason'] ?? '' ) === 'pixelyoursite';
    }

    /**
     * 設定頁的「上次預載錯誤」：依預載記下的欄位（YSCachePreload::status() 的 last_failure）組出翻譯後的說明，路徑解碼顯示，
     * 裝置與原因都翻譯（原因與冷卻清單相同，見 preloadNote()）；PixelYourSite 讓預載暫停時說明原因。舊版只記下英文說明
     * （last_error），照原樣顯示。沒有錯誤時回傳空字串。
     */
    public static function preloadError( array $status ): string {
        $failure = is_array( $status['last_failure'] ?? null ) ? $status['last_failure'] : [];
        if ( self::preloadPaused( $status ) ) {
            return __( 'Preload is paused: PixelYourSite sends server events while rendering, so preloading would record fake visits. Pages are still cached when visitors open them.', 'ys-cache' );
        }
        if ( ( $failure['reason'] ?? '' ) === 'request' && is_string( $failure['path'] ?? null ) ) {
            $code = (int) ( $failure['status'] ?? 0 );
            $error = is_string( $failure['error'] ?? null ) ? trim( $failure['error'] ) : '';
            $path = self::displayPath( $failure['path'] );
            $device = ( $failure['device'] ?? '' ) === 'm' ? _x( 'phone', 'preload device', 'ys-cache' ) : _x( 'desktop', 'preload device', 'ys-cache' );
            if ( $code === 0 && $error !== '' ) {
                /* translators: 1: page address, 2: "desktop" or "phone", 3: the connection error WordPress reported. */
                return sprintf( __( 'Last preload error: %1$s (%2$s) did not respond: %3$s', 'ys-cache' ), $path, $device, $error );
            }
            /* translators: 1: page address, 2: "desktop" or "phone", 3: what happened, such as "answered HTTP 503". */
            return sprintf( __( 'Last preload error: %1$s (%2$s) %3$s', 'ys-cache' ), $path, $device, self::preloadNote( [ 'status' => $code ] ) );
        }
        $error = is_string( $status['last_error'] ?? null ) ? trim( $status['last_error'] ) : '';
        /* translators: %s: error message from the last preload run. */
        return $error !== '' ? sprintf( __( 'Last preload error: %s', 'ys-cache' ), $error ) : '';
    }

    /**
     * 設定頁顯示的網址路徑：解碼成看得懂的文字。存下的網址可能截在 300 位元組，切在百分比編碼或中文字中間：去掉結尾殘缺的
     * 部分；解碼後中間仍有無效的位元組時改顯示原本的編碼（只留可見的 ASCII），整段說明才不會因為無效的 UTF-8 變成空白。
     * 不用 wp_check_invalid_utf8( $text, true )：WordPress 6.9 以前它以 iconv() 去除，遇到殘缺的位元組回傳 false 並發出 notice。
     */
    public static function displayPath( string $path ): string {
        $decoded = rawurldecode( (string) preg_replace( '/%[0-9A-Fa-f]?\z/', '', $path ) );
        // 結尾不完整的 UTF-8 字元：首位元組後面的延續位元組不夠。
        $decoded = (string) preg_replace( '/(?:[\xC2-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF4][\x80-\xBF]{0,2})\z/', '', $decoded );
        return preg_match( '//u', $decoded ) === 1 ? $decoded : (string) preg_replace( '/[^\x20-\x7E]/', '', $path );
    }

    /** 預載類別可能尚未載入或版本不同，呼叫前先確認方法存在。 */
    private static function preloadSupports( string $method ): bool {
        return class_exists( YSCachePreload::class ) && method_exists( YSCachePreload::class, $method );
    }

    private static function authorize(): void {
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! current_user_can( 'manage_options' ) ||
            ! check_ajax_referer( 'ys_cache_admin', 'nonce', false ) ) {
            wp_send_json_error( [ 'message' => __( 'Access or verification failed. Reload the settings page.', 'ys-cache' ) ], 403 );
        }
    }

    public static function save(): void {
        self::authorize();
        // 整份設定的上限要大於各欄位上限的總和：8 個規則欄位各 12000 位元組、4 個排除欄位各 48000，經 JSON 與 wp_magic_quotes() 跳脫後
        // 最多約四倍，再加上其他設定。上限太小時，每個欄位都合法的設定會被當成格式錯誤而整份存不進去。
        $settings = self::postedObject( 'settings', 1300000 );
        if ( YSCache::oversizedRules( $settings ) ) {
            wp_send_json_error( [ 'message' => __( 'A rule list is too long, so the settings were not saved. Exclusion lists may have up to 48,000 bytes (about 16,000 Chinese characters), the others 12,000 bytes (about 4,000). Shorten the list and save again.', 'ys-cache' ) ], 400 );
        }
        foreach ( [
            'exclude_paths' => [ true, __( 'Paths', 'ys-cache' ) ],
            'exclude_cookies' => [ false, 'Cookie' ],
            'exclude_agents' => [ false, 'User-Agent' ],
            'preload_exclude' => [ true, __( 'Do not preload these pages', 'ys-cache' ) ],
        ] as $field => [ $path, $label ] ) {
            $value = $settings[ $field ] ?? '';
            if ( ! is_string( $value ) || stripos( $value, 'regex:' ) === false ) {
                continue;
            }
            // 更新外掛的那幾秒，OPcache 裡可能還是看不懂正規式的舊版 YSCache：這時不存，免得規則存進去卻沒有作用。
            if ( ! method_exists( YSCache::class, 'regexProblem' ) ) {
                wp_send_json_error( [ 'message' => __( 'YS CACHE was just updated. Wait a few seconds, then save again.', 'ys-cache' ) ], 409 );
            }
            $broken = YSCache::regexProblem( $value, $path );
            if ( $broken !== null ) {
                wp_send_json_error( [ 'message' => sprintf(
                    match ( $broken['problem'] ) {
                        /* translators: 1: 1-based line number, 2: name of the settings field, 3: the rule on that line. */
                        'everyone' => __( 'Line %1$d of “%2$s” (%3$s) matches every visitor, so the settings were not saved. Remove or narrow that rule and save again.', 'ys-cache' ),
                        /* translators: 1: 1-based line number, 2: name of the settings field, 3: the rule on that line. */
                        'slow' => __( 'Line %1$d of “%2$s” (%3$s) takes too long to compare with ordinary addresses, so the settings were not saved. A repeated group inside another repeat, such as ([a-z]+/?)+, usually causes this. Simplify that rule and save again.', 'ys-cache' ),
                        /* translators: 1: 1-based line number, 2: name of the settings field, 3: the rule on that line. */
                        'empty' => __( 'Line %1$d of “%2$s” (%3$s) would also exclude the front page, because the whole expression can match nothing. The settings were not saved. Remove the extra | or the ? at the end and save again. To exclude the front page, add a line with only /.', 'ys-cache' ),
                        /* translators: 1: 1-based line number, 2: name of the settings field, 3: the rule on that line. */
                        default => __( 'Line %1$d of “%2$s” (%3$s) is not a valid regular expression, so the settings were not saved. Fix or remove that rule and save again.', 'ys-cache' ),
                    },
                    $broken['line'],
                    $label,
                    $broken['rule']
                ) ], 400 );
            }
        }
        $wholeSiteExclude = YSCache::wholeSiteRule( $settings['exclude_paths'] ?? '', false );
        if ( $wholeSiteExclude !== null ) {
            wp_send_json_error( [ 'message' => sprintf(
                /* translators: 1: 1-based line number in Paths, 2: the rule on that line. */
                __( 'Line %1$d of “Paths” (%2$s) matches the entire site, so the settings were not saved. Remove or narrow that rule and save again.', 'ys-cache' ),
                $wholeSiteExclude['line'],
                $wholeSiteExclude['rule']
            ) ], 400 );
        }
        $wholeSitePreload = YSCache::wholeSiteRule( $settings['preload_exclude'] ?? '', true );
        if ( $wholeSitePreload !== null ) {
            wp_send_json_error( [ 'message' => sprintf(
                /* translators: 1: 1-based line number in "Do not preload these pages", 2: the rule on that line. */
                __( 'Line %1$d of “Do not preload these pages” (%2$s) matches the entire site, so the settings were not saved. Remove or narrow that rule and save again.', 'ys-cache' ),
                $wholeSitePreload['line'],
                $wholeSitePreload['rule']
            ) ], 400 );
        }
        $alwaysPurge = YSCache::alwaysPurgeList( $settings['always_purge'] ?? '' );
        if ( $alwaysPurge['overflow'] ) {
            wp_send_json_error( [ 'message' => sprintf(
                /* translators: %d: maximum number of lines in "Always purge these pages". */
                __( '“Always purge these pages” accepts at most %d lines, so the settings were not saved.', 'ys-cache' ),
                YSCache::MAX_ALWAYS_PURGE
            ) ], 400 );
        }
        if ( $alwaysPurge['errors'] !== [] ) {
            wp_send_json_error( [ 'message' => self::alwaysPurgeError( $alwaysPurge['errors'][0] ) ], 400 );
        }
        $before = self::storedSettings();
        $candidate = YSCacheProviders::sanitize( (array) ( $settings['providers'] ?? $before['providers'] ), $before['providers'] );
        $candidateSettings = [ 'providers' => $candidate ];
        $wasDelegated = YSCache::delegatesToCloud( $before );
        $delegated = YSCache::delegatesToCloud( $candidateSettings );
        $wasNginx = YSCache::usesNginx( $before );
        $usesNginx = YSCache::usesNginx( $candidateSettings );
        $enablingNginx = $usesNginx && ! $wasNginx;
        $usesLiteSpeed = YSCache::usesLiteSpeed( $candidateSettings );
        $enablingLiteSpeed = $usesLiteSpeed && ! YSCache::usesLiteSpeed( $before );
        $beforeEnhance = $before['providers']['enhance'] ?? [];
        $enhanceChanged = $candidate['enhance'] !== array_diff_key( $beforeEnhance, [ 'auto_purge' => true ] );
        // 另一個頁面快取在運作時，只擋下這次存檔要開啟的快取（與 YSCache::save() 相同）：已經開著時照常儲存其他設定（例如排除規則），
        // drop-in 由 YSCache::save() 卸下。例如 SiteGround 網站在主機開啟動態快取後，不必先關掉 YS CACHE 才能改設定。
        // 裝上之後還在等著接手的也照常儲存（例如先加上排除規則），那個頁面快取不在了才開始；這次存檔要開啟伺服器快取時仍然擋下。
        $waits = YSCacheTakeover::waiting( $before );
        $blocking = $waits ? YSCacheTakeover::blocking( $candidateSettings ) : YSCache::blockingCache( $candidateSettings );
        $enablingLocal = YSCache::usesLocalHtml( [ 'enabled' => ! empty( $settings['enabled'] ), 'providers' => $candidate ] ) && ! YSCache::usesLocalHtml( $before );
        $enablingServer = ( $delegated && ! $wasDelegated ) || $enablingLiteSpeed || $enablingNginx;
        $enabling = ( ! empty( $settings['enabled'] ) && empty( $before['enabled'] ) ) || $enablingLocal || $enablingServer;
        $waiting = $waits && ! empty( $settings['enabled'] ) && $blocking !== '' && ! $enablingServer;
        if ( $enabling && $blocking !== '' && ! $waiting ) {
            wp_send_json_error( [ 'message' => YSCache::blockingNotice( $blocking ) ], 409 );
        }
        if ( ( $delegated && $usesLiteSpeed ) || ( $usesNginx && ( $usesLiteSpeed || ! empty( $candidate['enhance']['enabled'] ) ) ) ) {
            wp_send_json_error( [ 'message' => __( 'Choose one server integration to manage HTML caching.', 'ys-cache' ) ], 409 );
        }
        if ( $usesLiteSpeed && empty( $candidate['litespeed']['rules_verified'] ) ) {
            wp_send_json_error( [ 'message' => __( 'Verify the LiteSpeed server bypass rules for stateful requests before enabling the integration.', 'ys-cache' ) ], 409 );
        }
        if ( $enablingLiteSpeed ) {
            $state = YSCacheLiteSpeed::status();
            if ( ! $state['available'] ) {
                wp_send_json_error( [ 'message' => $state['message'] ], 409 );
            }
        }
        if ( $usesNginx && empty( $candidate['nginx']['rules_verified'] ) ) {
            wp_send_json_error( [ 'message' => __( 'Verify the Nginx server bypass rules for stateful requests before enabling the integration.', 'ys-cache' ) ], 409 );
        }
        if ( $enablingNginx ) {
            $state = YSCacheNginx::status();
            if ( ! $state['available'] || ! $state['supports_all'] ) {
                wp_send_json_error( [ 'message' => $state['message'] ], 409 );
            }
        }
        if ( $delegated ) {
            $enhance = $candidate['enhance'];
            if ( empty( $enhance['rules_verified'] ) ) {
                wp_send_json_error( [ 'message' => __( 'Verify that Nginx bypasses its cache before looking up login, cart, form, and other stateful requests.', 'ys-cache' ) ], 409 );
            }
            if ( ! $wasDelegated || $enhanceChanged ) {
                $state = YSCacheEnhanceIntegration::status( $candidate );
                if ( $state['enabled'] !== true ) {
                    wp_send_json_error( [ 'message' => __( 'YS CLOUD must confirm that the server cache is enabled for this domain before it can manage HTML.', 'ys-cache' ) ], 409 );
                }
            }
        }
        $attachedBefore = YSCacheEarly::owned();
        if ( ! YSCache::save( $settings ) ) {
            wp_send_json_error( [ 'message' => __( 'Unable to save settings. Check database table and cache directory permissions.', 'ys-cache' ) ], 500 );
        }
        $saved = YSCache::settings();
        // 只改預載設定時 YSCache::save() 不清除 HTML 快取，伺服器與 CDN 層也不必清除。drop-in 不見而這次存檔把它接回時，
        // 接回前換了一個世代，原本的頁面已經失效，訊息要照實說。
        $preloadOnly = YSCache::onlyPreloadChanged( $saved, $before );
        $kept = $preloadOnly && ( $attachedBefore || ! YSCacheEarly::owned() );
        $autoPurge = ! empty( $saved['auto_purge'] );
        if ( ! $autoPurge && ! empty( $before['auto_purge'] ) ) {
            YSCacheEnhancePurge::cancel();
        }
        $cdnChanged = ( $candidate['alias_hosts'] ?? [] ) !== ( $before['providers']['alias_hosts'] ?? [] ) ||
            $candidate['cdn'] !== ( $before['providers']['cdn'] ?? [] );
        // 會改變哪些請求可以快取的設定：變更後一併清除伺服器與 CDN 層。
        $requestRules = array_flip( [ 'enabled', 'ttl_seconds', 'early', 'serve_cart_visitors', 'share_devices', 'ignore_params', 'cache_query_params', 'ttl_paths', 'public_cf7_paths', 'public_form_fragments', 'exclude_paths', 'exclude_cookies', 'exclude_agents' ] );
        $rulesChanged = array_intersect_key( $saved, $requestRules ) !== array_intersect_key( $before, $requestRules );
        $results = $wasDelegated && ( ! $delegated ||
            YSCacheEnhanceIntegration::fingerprint( $beforeEnhance ) !==
            YSCacheEnhanceIntegration::fingerprint( $candidate['enhance'] ) )
            ? YSCacheProviders::purge( $before['providers'], 'enhance' ) : [];
        if ( $wasNginx && ! $usesNginx ) {
            $results = array_merge( $results, YSCacheProviders::purge( $before['providers'], 'nginx' ) );
        }
        if ( ! $preloadOnly && ( $delegated || $usesLiteSpeed || $usesNginx || $wasNginx || $cdnChanged || $rulesChanged ) && ! in_array( 'error', array_column( $results, 'status' ), true ) ) {
            if ( $autoPurge ) {
                YSCacheEnhancePurge::onContentChange( $saved );
            } elseif ( $enablingLiteSpeed ) {
                $results = array_merge( $results, YSCacheProviders::purge( $candidate, 'litespeed' ) );
            } elseif ( $enablingNginx ) {
                $results = array_merge( $results, YSCacheProviders::purge( $candidate, 'nginx' ) );
            } elseif ( $delegated && $enhanceChanged ) {
                $results = array_merge( $results, YSCacheProviders::purge( $candidate, 'enhance' ) );
            }
        }
        $waitingText = $waiting ? self::sentences( [ YSCache::blockingNotice( $blocking ), YSCacheTakeover::next( $blocking, $saved ) ] ) : '';
        $messages = $waiting ? [ __( 'Settings saved.', 'ys-cache' ), $waitingText ]
            : [ $kept ? __( 'Settings saved. Cached pages were kept.', 'ys-cache' ) : __( 'Settings saved. The existing YS CACHE HTML cache was invalidated.', 'ys-cache' ) ];
        // 開啟提前快取時一併在 wp-config.php 開啟 WP_CACHE（AJAX 請求不經過 YSCacheWpConfig::maintain()）。
        $wpConfig = YSCacheWpConfig::ensure( $saved );
        if ( $wpConfig === 'written' ) {
            $messages[] = __( 'WP_CACHE was turned on in wp-config.php, so the early cache starts with the next page load.', 'ys-cache' );
        } elseif ( in_array( $wpConfig, YSCacheWpConfig::PROBLEMS, true ) ) {
            $messages[] = __( 'The early cache cannot run while WP_CACHE is off. Reload this page to see why and how to turn it on.', 'ys-cache' );
        }
        // 「不預載這些頁面」存檔時拿掉或比對不到頁面的規則（YSCache::preloadRuleList()）：照常儲存，只說明原因，欄位改顯示存下的規則。
        $preloadRules = YSCache::preloadRuleList( $settings['preload_exclude'] ?? '' );
        if ( $preloadRules['query'] ) {
            $messages[] = sprintf(
                /* translators: %s is a list of rules. */
                __( 'Rules in “Do not preload these pages” with a query string were removed, because preload matches paths only and such a rule never matches a page: %s.', 'ys-cache' ),
                self::ruleList( $preloadRules['query'] )
            );
        }
        if ( $preloadRules['syntax'] ) {
            $messages[] = sprintf(
                /* translators: %s is a list of rules. */
                __( 'These rules in “Do not preload these pages” use syntax that is not supported, such as an address without https: or a regular expression that does not start with regex:, so they match no page. Rewrite them as paths with *, or put regex: in front: %s.', 'ys-cache' ),
                self::ruleList( $preloadRules['syntax'] )
            );
        }
        wp_send_json_success( [
            'message' => self::sentences( $messages ),
            'preload_exclude' => (string) ( $saved['preload_exclude'] ?? '' ),
            'always_purge' => (string) ( $saved['always_purge'] ?? '' ),
            'delegated' => $delegated,
            'nginx_enabled' => $usesNginx,
            'litespeed_enabled' => $usesLiteSpeed,
            'local_enabled' => YSCache::usesLocalHtml( $saved ),
            'waiting' => $waiting,
            'waiting_text' => $waitingText,
            'enhance_enabled' => ! empty( $candidate['enhance']['enabled'] ),
            'has_enhance_connection' => YSCacheProviders::enhanceConnection( $candidate['enhance'] ) !== null,
            'results' => $results,
            'alias_hosts' => $candidate['alias_hosts'] ?? [],
            'cdn' => array_map( static fn ( array $row ): array => array_intersect_key( $row, array_flip( [ 'provider', 'zone_id', 'auth_email', 'hostname', 'auto_purge', 'html_cache_verified', 'enabled' ] ) ) + [
                'has_credential' => YSCacheProviders::cdnHasCredential( $row ),
                'purge_ready' => YSCacheProviders::cdnPurgeReady( $row ),
            ], $candidate['cdn'] ),
        ] );
    }

    /** 把幾句話接成一段：句子之間的分隔可翻譯（英文是空白，中文的句號後面不加空白）。設定頁的範本也用它。 */
    public static function sentences( array $sentences ): string {
        $text = (string) array_shift( $sentences );
        foreach ( $sentences as $sentence ) {
            /* translators: 1: a sentence, 2: the sentence that follows it. */
            $text = sprintf( _x( '%1$s %2$s', 'join two sentences', 'ys-cache' ), $text, $sentence );
        }
        return $text;
    }

    /** 「永遠清除」欄位單行驗證錯誤訊息（附 1-based 行號與原因）。 */
    private static function alwaysPurgeError( array $error ): string {
        $line = (int) ( $error['line'] ?? 0 );
        $value = (string) ( $error['value'] ?? '' );
        switch ( (string) ( $error['reason'] ?? '' ) ) {
            case 'host':
                /* translators: 1: 1-based line number, 2: invalid entry. */
                return sprintf( __( 'Line %1$d of “Always purge these pages” (%2$s) is not on this site, so the settings were not saved.', 'ys-cache' ), $line, $value );
            case 'query':
                /* translators: 1: 1-based line number, 2: invalid entry. */
                return sprintf( __( 'Line %1$d of “Always purge these pages” (%2$s) contains a query string, which is not supported, so the settings were not saved.', 'ys-cache' ), $line, $value );
            case 'wildcard':
                /* translators: 1: 1-based line number, 2: invalid entry. */
                return sprintf( __( 'Line %1$d of “Always purge these pages” (%2$s) contains a wildcard (*), which is not supported, so the settings were not saved.', 'ys-cache' ), $line, $value );
            default:
                /* translators: 1: 1-based line number, 2: invalid entry. */
                return sprintf( __( 'Line %1$d of “Always purge these pages” (%2$s) is not a valid path on this site, so the settings were not saved.', 'ys-cache' ), $line, $value );
        }
    }

    /** 訊息裡列出的規則：最多五條，以 WordPress 的清單分隔符號接起來，更多時以 … 結尾。 */
    private static function ruleList( array $rules ): string {
        return implode( wp_get_list_item_separator(), array_slice( $rules, 0, 5 ) ) . ( count( $rules ) > 5 ? '…' : '' );
    }

    /** 存著的設定；讀不到時直接回答請稍後再試：照預設值做，存檔會換掉沒送的設定，同步排除路徑什麼都沒送、畫面卻說完成。 */
    private static function storedSettings(): array {
        $settings = is_callable( [ YSCache::class, 'knownSettings' ] ) ? YSCache::knownSettings() : YSCache::settings();
        if ( $settings === null ) {
            wp_send_json_error( [ 'message' => __( 'The YS CACHE settings could not be read from the database. Try again in a moment.', 'ys-cache' ) ], 503 );
        }
        return $settings;
    }

    private static function postedObject( string $name, int $limit ): array {
        $input = $_POST[ $name ] ?? null;
        $value = is_string( $input ) && strlen( $input ) <= $limit ? json_decode( wp_unslash( $input ), true ) : null;
        if ( ! is_array( $value ) ) {
            wp_send_json_error( [ 'message' => __( 'Invalid settings format.', 'ys-cache' ) ], 400 );
        }
        return $value;
    }

    public static function enhance(): void {
        self::authorize();
        $operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( $_POST['operation'] ) : '';
        $settings = self::storedSettings();
        $providers = $settings['providers'];
        if ( $operation === 'status' ) {
            $enhance = self::postedObject( 'connection', 5000 );
            $providers = YSCacheProviders::sanitize( [ 'enhance' => $enhance ], $providers );
            wp_send_json_success( YSCacheEnhanceIntegration::status( $providers ) );
        }
        if ( $operation === 'preview' ) {
            wp_send_json_success( YSCacheEnhanceIntegration::preview( $providers, $settings ) );
        }
        if ( $operation === 'sync' ) {
            $result = YSCacheEnhanceIntegration::sync( $providers, $settings );
            if ( ! empty( $result['added'] ) && YSCache::delegatesToCloud( $settings ) ) {
                if ( ! empty( $settings['auto_purge'] ) ) {
                    YSCache::instance()->invalidateOnChange( 'settings' );
                } else {
                    $result['purge'] = YSCache::purge( 'enhance' );
                }
            }
            wp_send_json_success( $result );
        }
        wp_send_json_error( [ 'message' => __( 'Invalid YS CLOUD operation.', 'ys-cache' ) ], 400 );
    }

    public static function discoverCdn(): void {
        self::authorize();
        $row = self::postedObject( 'row', 6000 );
        $index = filter_var( $_POST['index'] ?? null, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0, 'max_range' => YSCacheProviders::MAX_CDN_LAYERS - 1 ] ] );
        $saved = $index !== false ? ( self::storedSettings()['providers']['cdn'][ $index ] ?? [] ) : [];
        $result = YSCacheCdnDiscovery::discover( $row, $saved );
        if ( $result['status'] !== 'ok' ) {
            wp_send_json_error( $result, 422 );
        }
        wp_send_json_success( $result );
    }

    public static function purge(): void {
        self::authorize();
        $scope = isset( $_POST['scope'] ) && is_string( $_POST['scope'] ) ? sanitize_key( $_POST['scope'] ) : '';
        if ( ! in_array( $scope, [ 'local', 'all', 'opcache', 'object', 'enhance', 'litespeed', 'nginx', 'cdn' ], true ) ) {
            wp_send_json_error( [ 'message' => __( 'Invalid purge scope.', 'ys-cache' ) ], 400 );
        }
        wp_send_json_success( [ 'results' => YSCache::purge( $scope ) ] );
    }

    /**
     * 設定頁「立即預載」表單動作：只排入整批預載（enqueueAll() 會在 shutdown 寫入佇列），不直接執行預載也不送迴路請求。
     */
    public static function handlePreloadNow(): void {
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to start preloading.', 'ys-cache' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( self::PRELOAD_NOW );
        $settings = YSCache::settings();
        if ( ! empty( $settings['preload'] ) && YSCacheEarly::active( $settings ) && self::preloadSupports( 'enqueueAll' ) ) {
            YSCachePreload::enqueueAll();
            $result = 'queued';
        } else {
            $result = 'unavailable';
        }
        wp_safe_redirect( add_query_arg( self::PRELOAD_RESULT, $result, self::url() ) );
        exit;
    }

    /** 設定頁「OPcache 與 Redis」的用量、上一次整理與要請主機處理的事；$cache 是 opcache 或 object。 */
    public static function upkeepStatusHtml( string $cache ): string {
        $status = YSCacheUpkeep::status();
        $usage = $status[ $cache ];
        $lines = [];
        if ( $cache === 'opcache' ) {
            if ( $usage === [] ) {
                $lines[] = __( 'This PHP runtime must have OPcache enabled and allow WordPress to reset it.', 'ys-cache' );
            } else {
                $lines[] = sprintf(
                    /* translators: 1: memory in use, 2: total memory, 3: number of PHP files, 4: percentage of requests for a file that found it in OPcache. */
                    __( 'Now: %1$s of %2$s in use, %3$s PHP files, hit rate %4$s%%.', 'ys-cache' ),
                    size_format( $usage['used'] ),
                    size_format( $usage['total'] ),
                    number_format_i18n( $usage['files'] ),
                    number_format_i18n( $usage['rate'], 1 )
                );
                if ( $usage['full'] ) {
                    $lines[] = __( 'It is full: PHP compiles the files that do not fit again on every request.', 'ys-cache' );
                }
                if ( ! $usage['fpm'] ) {
                    $lines[] = __( 'Automatic resets take place only under PHP-FPM, at a moment when no other request is running. This server runs PHP in another way.', 'ys-cache' );
                }
            }
        } elseif ( $usage === [] ) {
            $lines[] = __( 'This site does not use an object cache such as Redis.', 'ys-cache' );
        } elseif ( $usage['used'] === null ) {
            $lines[] = sprintf(
                /* translators: %s: name of the object cache, such as Redis Object Cache Drop-In. */
                __( 'Object cache: %s. YS CACHE cannot read how much memory it uses, so it only cleans it on a daily or weekly schedule.', 'ys-cache' ),
                get_file_data( WP_CONTENT_DIR . '/object-cache.php', [ 'name' => 'Plugin Name' ] )['name'] ?: 'object-cache.php'
            );
        } else {
            $lines[] = $usage['limit'] > 0
                /* translators: 1: memory in use, 2: memory limit, 3: name of the Redis memory policy, such as allkeys-lru. */
                ? sprintf( __( 'Now: Redis uses %1$s, its limit is %2$s (policy: %3$s).', 'ys-cache' ), size_format( $usage['used'] ), size_format( $usage['limit'] ), $usage['policy'] )
                /* translators: %s: memory in use. */
                : sprintf( __( 'Now: Redis uses %s and has no limit.', 'ys-cache' ), size_format( $usage['used'] ) );
            if ( $usage['evicts'] ) {
                $lines[] = __( 'It removes old data by itself, so it does not need cleaning when it is full.', 'ys-cache' );
            }
        }
        if ( $usage !== [] && $usage['last'] > 0 ) {
            /* translators: %s: date and time. */
            $lines[] = sprintf( __( 'Last automatic cleaning: %s.', 'ys-cache' ), wp_date( 'Y-m-d H:i', $usage['last'] ) );
        }
        $html = '<p class="description" data-upkeep="' . $cache . '">' . esc_html( self::sentences( $lines ) ) . '</p>';
        $advice = YSCacheUpkeep::advice( array_replace( [ 'opcache' => [], 'object' => [] ], [ $cache => $usage ] ) );
        return $advice === [] ? $html
            : $html . '<div class="notice notice-warning inline"><p>' . esc_html( self::sentences( $advice ) ) . '</p></div>';
    }

    /** 設定頁預載狀態自動更新端點（只給登入的管理員，驗證 nonce，回傳與初次載入完全相同的 HTML）。 */
    public static function preloadStatus(): void {
        self::authorize();
        $settings = YSCache::settings();
        $earlyActive = YSCacheEarly::active( $settings );
        $earlyStats = $earlyActive ? YSCacheEarlyStore::stats( YSCacheEarly::directory() ) : null;
        $preloadStatus = ! empty( $settings['preload'] ) && self::preloadSupports( 'status' ) ? YSCachePreload::status() : null;
        $jobLateness = class_exists( YSCacheCatchUp::class ) ? YSCacheCatchUp::lateness() : null;
        wp_send_json_success( [
            'html'   => self::preloadStatusHtml( $settings, $preloadStatus, $earlyStats, $jobLateness, $earlyActive ),
            'active' => self::preloadStatusActive( $preloadStatus, $earlyActive ),
        ] );
    }

    /** 預載佇列是否仍在進行中（有待處理網址或已排入待展開的整批預載，且未因 PixelYourSite 暫停）。 */
    public static function preloadStatusActive( ?array $preloadStatus, bool $earlyActive = true ): bool {
        // 提前快取沒在運作時預載不會前進（YSCachePreload::run() 直接結束）：不必每 15 秒更新。
        if ( $preloadStatus === null || ! $earlyActive || self::preloadPaused( $preloadStatus ) ) {
            return false;
        }
        return max( 0, (int) ( $preloadStatus['pending'] ?? 0 ) ) > 0 || ! empty( $preloadStatus['full'] );
    }

    /** 「立即預載」導回設定頁後顯示一次性的結果通知。 */
    public static function preloadNotice(): void {
        $result = $_GET[ self::PRELOAD_RESULT ] ?? '';
        if ( ! is_string( $result ) ) {
            return;
        }
        if ( $result === 'queued' ) {
            echo '<div class="notice notice-success is-dismissible" data-preload-notice="queued"><p>'
                . esc_html__( 'A full preload of all public pages has been queued and will start on the next run.', 'ys-cache' )
                . '</p></div>';
        } elseif ( $result === 'unavailable' ) {
            echo '<div class="notice notice-warning is-dismissible" data-preload-notice="unavailable"><p>'
                . esc_html__( 'Preload could not be queued because preloading or the early cache is not active.', 'ys-cache' )
                . '</p></div>';
        }
    }

    /**
     * 產生設定頁的預載狀態區塊 HTML：初次載入（templates/admin/settings.php）與自動更新（wp_ajax_ys_cache_preload_status）共用，
     * 確保兩條路輸出完全相同的標記。
     */
    public static function preloadStatusHtml( array $settings, ?array $preloadStatus, ?array $earlyStats, ?array $jobLateness, bool $earlyActive ): string {
        if ( $preloadStatus === null && $earlyStats === null ) {
            return '';
        }
        $active = self::preloadStatusActive( $preloadStatus, $earlyActive );
        // PixelYourSite 讓預載暫停時，排進去的整批預載也不會開始：不提供這個按鈕（暫停的原因顯示在上面）。
        $showPreloadNow = ! empty( $settings['preload'] ) && $earlyActive && self::preloadSupports( 'enqueueAll' )
            && ! ( $preloadStatus !== null && self::preloadPaused( $preloadStatus ) );
        ob_start();
        ?>
        <div id="ys-cache-preload-status" data-preload-status data-preload-active="<?php echo $active ? '1' : '0'; ?>">
            <?php if ( $preloadStatus !== null ) : ?>
                <?php
                $preloadPending = number_format_i18n( max( 0, (int) ( $preloadStatus['pending'] ?? 0 ) ) );
                $preloadLastRun = (int) ( $preloadStatus['last_run'] ?? 0 );
                $preloadRendered = max( 0, (int) ( $preloadStatus['last_rendered'] ?? 0 ) );
                // 上次預載錯誤：路徑解碼、裝置與原因翻譯後的說明（舊版只記下英文說明時照原樣顯示）。
                $preloadError = self::preloadError( $preloadStatus );
                $preloadPace = isset( $preloadStatus['pace'] ) && is_numeric( $preloadStatus['pace'] ) ? (float) $preloadStatus['pace'] : null;
                $preloadSeen = max( 0, (int) ( $preloadStatus['seen'] ?? 0 ) );
                ?>
                <p class="description"><?php
                    if ( $preloadLastRun > 0 ) {
                        echo esc_html( sprintf(
                            /* translators: 1: number of pages waiting to preload, 2: date and time, 3: number of pages rendered. */
                            _n( 'Preload queue: %1$s pending. Last run: %2$s, %3$s page rendered.', 'Preload queue: %1$s pending. Last run: %2$s, %3$s pages rendered.', $preloadRendered, 'ys-cache' ),
                            $preloadPending,
                            wp_date( 'Y-m-d H:i:s', $preloadLastRun ),
                            number_format_i18n( $preloadRendered )
                        ) );
                    } else {
                        /* translators: %s: number of pages waiting to preload. */
                        echo esc_html( sprintf( __( 'Preload queue: %s pending. Preload has not run yet.', 'ys-cache' ), $preloadPending ) );
                    }
                ?></p>
                <?php // PixelYourSite 讓預載暫停時，完整預載的旗標會留著但不會執行，只顯示暫停的說明。 ?>
                <?php if ( ! empty( $preloadStatus['full'] ) && ! self::preloadPaused( $preloadStatus ) ) : ?>
                    <p class="description"><?php esc_html_e( 'A full preload of all public pages starts on the next run.', 'ys-cache' ); ?></p>
                <?php endif; ?>
                <?php if ( $preloadPace !== null ) : ?>
                    <?php
                    $paceSentences = [
                        sprintf(
                            /* translators: %s: average preload response time in seconds, formatted to one decimal place. */
                            __( 'Average preload response time: %s seconds.', 'ys-cache' ),
                            number_format_i18n( $preloadPace, 1 )
                        ),
                    ];
                    if ( $preloadPace > 2.0 ) {
                        $paceSentences[] = __( 'Preload is running slower because pages respond slowly.', 'ys-cache' );
                    }
                    ?>
                    <p class="description" data-preload-pace><?php echo esc_html( self::sentences( $paceSentences ) ); ?></p>
                <?php endif; ?>
                <?php if ( $preloadSeen > 0 ) : ?>
                    <p class="description" data-preload-seen><?php
                        echo esc_html( sprintf(
                            /* translators: %s: number of addresses learned from visitors. */
                            _n( '%s address learned from visitors is preloaded after the listed pages.', '%s addresses learned from visitors are preloaded after the listed pages.', $preloadSeen, 'ys-cache' ),
                            number_format_i18n( $preloadSeen )
                        ) );
                    ?></p>
                <?php endif; ?>
                <?php if ( $preloadError !== '' ) : ?>
                    <p class="description" data-preload-error><?php echo esc_html( $preloadError ); ?></p>
                <?php endif; ?>
                <?php
                $preloadCoverage = is_array( $preloadStatus['coverage'] ?? null ) ? $preloadStatus['coverage'] : null;
                $preloadSkipped = max( 0, (int) ( $preloadStatus['skipped'] ?? 0 ) );
                $preloadNotes = is_array( $preloadStatus['notes'] ?? null ) ? $preloadStatus['notes'] : [];
                ?>
                <?php if ( $preloadCoverage !== null && (int) $preloadCoverage['paths'] > 0 ) : ?>
                    <p class="description" data-preload-coverage><?php
                        echo esc_html( sprintf(
                            /* translators: 1: date and time, 2: number of preload addresses, 3: addresses cached for desktop, 4: addresses cached for phones. */
                            _n( 'Coverage after the full preload (%1$s): desktop %3$s and phone %4$s of %2$s preload address.', 'Coverage after the full preload (%1$s): desktop %3$s and phone %4$s of %2$s preload addresses.', (int) $preloadCoverage['paths'], 'ys-cache' ),
                            wp_date( 'Y-m-d H:i', (int) $preloadCoverage['at'] ),
                            number_format_i18n( (int) $preloadCoverage['paths'] ),
                            number_format_i18n( (int) $preloadCoverage['desktop'] ),
                            number_format_i18n( (int) $preloadCoverage['phone'] )
                        ) );
                    ?></p>
                <?php endif; ?>
                <?php if ( self::preloadSupports( 'nothingStored' ) && YSCachePreload::nothingStored( $preloadStatus ) ) : ?>
                    <div class="notice notice-warning inline" data-preload-nothing-stored><p><?php
                        esc_html_e( 'None of the public pages could be stored, so every visitor waits for WordPress. The list below shows what happened to each page.', 'ys-cache' );
                    ?></p></div>
                <?php endif; ?>
                <?php
                $preloadQuery = is_array( $preloadStatus['query'] ?? null ) ? $preloadStatus['query'] : null;
                $preloadQueryCount = $preloadQuery !== null ? max( 0, (int) $preloadQuery['count'] ) : 0;
                $preloadQueryExample = $preloadQueryCount > 0 && is_string( $preloadQuery['examples'][0] ?? null ) ? $preloadQuery['examples'][0] : '';
                ?>
                <?php if ( $preloadQueryCount > 0 && $preloadQueryExample !== '' ) : ?>
                    <p class="description" data-preload-query><?php
                        echo esc_html( sprintf(
                            /* translators: 1: number of addresses, 2: an example address with a query string. */
                            _n( '%1$s public address has a query string that is not cached separately, for example %2$s, so WordPress renders it on every visit and preload skips it.', '%1$s public addresses have a query string that is not cached separately, for example %2$s, so WordPress renders them on every visit and preload skips them.', $preloadQueryCount, 'ys-cache' ),
                            number_format_i18n( $preloadQueryCount ),
                            // 例子截在 300 位元組，可能切在百分比編碼的中文字中間：解碼後去掉殘缺的位元組，不讓整段說明變成空白。
                            self::displayPath( $preloadQueryExample )
                        ) );
                    ?></p>
                <?php endif; ?>
                <?php if ( $preloadSkipped > 0 ) : ?>
                    <p class="description" data-preload-skipped><?php
                        echo esc_html( sprintf(
                            /* translators: %s: number of pages. */
                            _n( '%s page redirects, no longer exists or cannot be cached. Preload checks it again after 6 hours or when it is purged.', '%s pages redirect, no longer exist or cannot be cached. Preload checks them again after 6 hours or when they are purged.', $preloadSkipped, 'ys-cache' ),
                            number_format_i18n( $preloadSkipped )
                        ) );
                    ?></p>
                    <?php if ( $preloadNotes ) : ?>
                        <ul class="ys-cache-preload-notes">
                            <?php foreach ( $preloadNotes as $notePath => $note ) : ?>
                                <li><code><?php echo esc_html( self::displayPath( (string) $notePath ) ); ?></code> <?php echo esc_html( is_array( $note ) ? self::preloadNote( $note ) : '' ); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                <?php endif; ?>
                <?php // 預載與其他背景工作（清除其他頁面、Enhance 重試…）任何一項等 WP-Cron 太久都在這裡提醒。 ?>
                <?php if ( is_array( $jobLateness ) && ! empty( $jobLateness['late'] ) ) : ?>
                    <div class="notice notice-warning inline" data-preload-overdue data-jobs-overdue>
                        <p><?php
                            $lateJobs = [];
                            foreach ( $jobLateness['hooks'] as $lateHook => $lateSeconds ) {
                                $label = class_exists( YSCacheCatchUp::class ) ? YSCacheCatchUp::label( (string) $lateHook ) : (string) $lateHook;
                                $lateJobs[] = $label . ' (' . human_time_diff( time() - (int) $lateSeconds, time() ) . ')';
                            }
                            echo esc_html( self::sentences( [
                                sprintf(
                                    /* translators: %s: list of background jobs, each with how long it has been waiting, such as "Preload (2 hours)". */
                                    __( 'Background jobs have been waiting for WP-Cron: %s.', 'ys-cache' ),
                                    implode( ', ', $lateJobs )
                                ),
                                ! empty( $jobLateness['cron_disabled'] )
                                    ? __( 'WP-Cron is disabled on this site (DISABLE_WP_CRON), so a server cron job must request wp-cron.php every minute, for example:', 'ys-cache' )
                                    : __( 'WP-Cron only runs when a visit reaches WordPress, and cached pages never do. Add a server cron job that requests wp-cron.php every minute, for example:', 'ys-cache' ),
                            ] ) );
                        ?></p>
                        <p><code><?php echo esc_html( '* * * * * curl -fsS -o /dev/null ' . site_url( 'wp-cron.php' ) ); ?></code></p>
                        <?php if ( $jobLateness['catchup'] ?? true ) : // 補作業被常數或篩選器關掉時不說會自己補跑。 ?>
                        <p class="description"><?php
                            echo esc_html( ! empty( $jobLateness['last'] )
                                /* translators: %s: date and time. */
                                ? sprintf( __( 'YS CACHE also runs late jobs itself: jobs left by a change whenever a request reaches WordPress, and every job while someone is logged in to the admin area. Last catch-up: %s.', 'ys-cache' ), wp_date( 'Y-m-d H:i:s', (int) $jobLateness['last'] ) )
                                : __( 'YS CACHE also runs late jobs itself: jobs left by a change whenever a request reaches WordPress, and every job while someone is logged in to the admin area. It has not been needed yet.', 'ys-cache' ) );
                        ?></p>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ( $earlyStats !== null ) : ?>
                <?php $earlyEntries = max( 0, (int) ( $earlyStats['entries'] ?? 0 ) ); ?>
                <p class="description"><?php
                    echo esc_html( sprintf(
                        /* translators: 1: number of cached page entries, 2: storage size such as 2 MB. */
                        _n( 'Early cache storage: %1$s entry, %2$s.', 'Early cache storage: %1$s entries, %2$s.', $earlyEntries, 'ys-cache' ),
                        number_format_i18n( $earlyEntries ),
                        size_format( max( 0, (int) ( $earlyStats['bytes'] ?? 0 ) ), 1 )
                    ) );
                ?></p>
            <?php endif; ?>
            <?php if ( $showPreloadNow ) : ?>
                <p class="ys-cache-actions"><button type="submit" class="button" form="ys-cache-preload-now" data-preload-now><?php esc_html_e( 'Preload now', 'ys-cache' ); ?></button></p>
            <?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }
}
