<?php

namespace YangSheep\Cache;

use YangSheep\Cache\Admin\YSCacheAdmin;
use YangSheep\Cache\Admin\YSCacheAdminBar;
use YangSheep\Cache\Admin\YSCachePostAdmin;
use YangSheep\Cache\Admin\YSCacheReaderNotice;
use YangSheep\Cache\Admin\YSCacheTakeover;
use YangSheep\Cache\Database\YSCacheSettingsRepo;

defined( 'ABSPATH' ) || exit;

final class YSCache {
    /** 預載設定的鍵：不影響任何頁面的內容或快取規則。 */
    public const PRELOAD_KEYS = [ 'preload', 'preload_pages', 'preload_delay', 'preload_skip', 'preload_exclude' ];
    /**
     * 不改變任何頁面內容或快取規則的設定：預載設定、「永遠清除這些頁面」（只決定之後清除時多清哪些網址），以及 OPcache 與物件快取的
     * 整理。只改這些時不清除 HTML 快取（onlyPreloadChanged()），本機快取的鍵也不含它們。
     */
    public const KEEP_CACHE_KEYS = [ ...self::PRELOAD_KEYS, 'always_purge', ...YSCacheUpkeep::KEYS ];
    /** 「永遠清除」網址清單的上限行數。 */
    public const MAX_ALWAYS_PURGE = 50;
    /** 單篇文章不快取的 post meta 鍵（值為 '1' 時停用所有快取層寫入）。 */
    public const NEVER_CACHE_META = '_ys_cache_never_cache';
    /** 檢查排除規則是否會涵蓋整個網站的探測路徑（三個都符合代表整站被排除）。 */
    private const WHOLE_SITE_PROBES = [ '/', '/ys-cache-probe/', '/a/b/c/' ];
    /** 規則欄位的上限（位元組）。排除規則與「不預載這些頁面」可能從別的快取外掛接手很長的清單，上限較大。設定頁的 data-max-bytes 與此相同。 */
    public const RULE_BYTES = 12000;
    public const EXCLUSION_BYTES = 48000;
    /** 排除規則的欄位 => 是不是比對路徑（其他比對 cookie 名稱或 User-Agent）。這幾個欄位可以用 regex: 開頭的規則。 */
    private const EXCLUSIONS = [ 'exclude_paths' => true, 'exclude_cookies' => false, 'exclude_agents' => false, 'preload_exclude' => true ];
    /** 啟用時 YS CACHE 讓開的頁面快取外掛（外掛資料夾 => 名稱，設定頁的說明指名用）。 */
    private const CACHE_PLUGINS = [
        'wp-rocket'              => 'WP Rocket',
        'wp-super-cache'         => 'WP Super Cache',
        'w3-total-cache'         => 'W3 Total Cache',
        'litespeed-cache'        => 'LiteSpeed Cache',
        'cache-enabler'          => 'Cache Enabler',
        'wp-fastest-cache'       => 'WP Fastest Cache',
        'breeze'                 => 'Breeze',
        'flying-press'           => 'FlyingPress',
        'swift-performance'      => 'Swift Performance',
        'swift-performance-lite' => 'Swift Performance Lite',
        'comet-cache'            => 'Comet Cache',
    ];
    private static ?bool $siteGround = null;
    private static ?self $instance = null;
    private bool $privateResponse = false;
    private ?string $originCacheControl = null;
    private ?string $cachedHtml = null;
    private bool $frontendTemplate = false;
    private ?string $requestGeneration = null;
    private ?array $requestPageGenerations = null;
    private bool $externalHold = false;
    private bool $edgeHtml = false;
    private bool $liteSpeedHtml = false;
    private bool $liteSpeedCandidate = false;
    private ?string $liteSpeedNonce = null;
    private int $liteSpeedExpiry = 0;
    private ?array $pendingSharedHtml = null;
    /** 這次渲染的快取標籤已經記下，或不必記（rememberTags()）。 */
    private bool $tagsRemembered = false;
    /** 早期快取寫入候選：YSCacheEarlyRequest::writerPath() 回傳的路徑與變體。 */
    private ?array $earlyRequest = null;
    private ?array $earlySnapshot = null;
    /** 可以寫入共用快取的迷你購物車片段請求（YSCacheEarlyRequest::fragmentsWriterPath()）與渲染開始時的世代。 */
    private ?array $fragmentsRequest = null;
    private ?array $fragmentsSnapshot = null;
    /** 渲染開始時的主機安全政策檔雜湊（寫入早期快取時一併記錄）。 */
    private string $earlyPolicy = '';
    /** 這次渲染由最外層的輸出緩衝寫入提前快取（captureEarly()）。 */
    private bool $earlyCapture = false;
    /** 這一頁的主查詢，樣板開始之前的樣子（askOtherSlash()）。 */
    private ?object $earlyQuery = null;
    /** 這次渲染寫入 WordPress 內的快取，或交給伺服器、CDN 的快取（captureHtml()）。 */
    private bool $htmlCapture = false;
    /** wp 階段已檢查過別名與 YS CART 參數形狀（reviewSharedRender()）。 */
    private bool $sharedRenderReviewed = false;
    /** 共用渲染期間從 $_COOKIE 拿掉的「最近看過的商品」（hideViewed()）：名稱 => 最後的值。 */
    private static array $viewed = [];
    /** 同一次渲染出現過的每一份清單：訪客送來的，與外掛加上目前的商品之後的。 */
    private static array $viewedLists = [];
    /** 一份清單最多比這麼多次（printsInOrder()）。 */
    private const VIEWED_CHECKS = 50000;
    /**
     * 清單裡兩個編號之間的部分（1 到 16 個字）加上後面的編號。網址（%2C，網址裡的網址是 %252C）、HTML（&#039;）與 JSON（\u0022）的跳脫各算一個字，
     * 裡面的數字才不會被當成編號。
     */
    private const NEXT_IN_LIST = '~\G(?:%(?:25)*(?:\d[\dA-F]|[A-F]\d)|&#(?:\d{1,7}|x[\dA-F]{1,6});|\\\\u[\dA-F]{4}|\D){1,16}+(\d+)~i';

    public static function instance(): self {
        return self::$instance ??= new self();
    }

    private function __construct() {
        if ( is_admin() ) {
            YSCacheAdmin::register();
            YSCacheReaderNotice::register();
            YSCacheTakeover::register();
        }
        YSCacheAdminBar::register();
        YSCacheAssetOptimization::register();
        YSCachePreload::register();
        YSCacheEmptyCart::register();
        YSCacheEarly::observeChanges();
        // 外掛更新後，舊版 drop-in 仍以舊格式呼叫讀取器；maybeUpgrade() 只在 drop-in 屬於 YS CACHE 時重新同步。讀不到設定時什麼都不做：
        // 預設值是關閉，照它做就把整站的提前快取卸下了。
        add_action( 'init', static function (): void {
            $settings = self::settings();
            if ( self::readable() ) {
                YSCacheEarly::maybeUpgrade( $settings );
            }
        }, 1, 0 );

        // 讀取器拿掉了追蹤參數（YS_CACHE_STRIPPED_QUERY）：WordPress 轉址到本站時補回，廣告歸因不會在轉址時遺失。
        if ( defined( 'YS_CACHE_STRIPPED_QUERY' ) ) {
            add_filter( 'wp_redirect', [ self::class, 'restoreStrippedQuery' ], PHP_INT_MAX );
            // is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的 YSCacheIntegrations。
            if ( is_callable( [ YSCacheIntegrations::class, 'wrapYsCartSource' ] ) ) {
                add_action( 'init', [ YSCacheIntegrations::class, 'wrapYsCartSource' ], 0, 0 );
            }
        }
        self::expectSharedRender();
        add_action( 'init', [ $this, 'holdExternalHtml' ], 0, 0 );
        // 最先執行：記下 request 篩選器之後、其他外掛在 parse_request 改值之前的查詢變數（別名判斷用，見 YSCacheAliases::unshortened()）。
        add_action( 'parse_request', [ YSCacheAliases::class, 'recordRequest' ], PHP_INT_MIN );
        add_action( 'parse_request', [ $this, 'captureGeneration' ], 0, 0 );
        add_action( 'wp', [ $this, 'reviewSharedRender' ], 0, 0 );
        add_action( 'wp', [ $this, 'protectCartHeaders' ], PHP_INT_MAX );
        add_action( 'template_redirect', [ $this, 'applyNeverCachePost' ], 0, 0 );
        add_action( 'template_redirect', [ $this, 'protectPrivateResponse' ], PHP_INT_MAX );
        add_filter( 'template_include', [ $this, 'serveOrCapture' ], PHP_INT_MAX );
        // 提前快取或本機快取在用時，縮短留言者 cookie 壽命讓留過言或商品評價的訪客很快恢復命中快取。
        add_filter( 'comment_cookie_lifetime', [ self::class, 'commentCookieLifetime' ] );
        add_filter( 'blocksy:cache-manager:page-is-cached', [ self::class, 'pagesCached' ] );
        // 購物車、結帳、帳戶頁與其他不快取的網址：預取可能建立 WooCommerce session 或多一次未快取的渲染（見 YSCachePrefetch）。
        add_filter( 'wp_speculation_rules_href_exclude_paths', [ YSCachePrefetch::class, 'excludeUncached' ] );
        add_filter( 'wp_speculation_rules_configuration', [ $this, 'speculationConfiguration' ] );
        // 不支援 Speculation Rules 的瀏覽器（例如 Firefox）與 WordPress 6.8 以前：頁尾的小腳本改用 <link rel="prefetch">。
        add_action( 'wp_footer', [ YSCachePrefetch::class, 'printFallback' ], 20, 0 );
        add_filter( 'trp_translated_html', [ $this, 'rewriteTranslatedHtml' ], PHP_INT_MAX, 4 );
        // TranslatePress SEO Pack 在優先序 10 存下這次渲染自動翻譯的 slug。
        add_action( 'trp_translateable_information', [ $this, 'slugsTranslated' ], 11, 2 );
        add_filter( 'litespeed_buffer_before', [ $this, 'protectLiteSpeedBody' ], PHP_INT_MAX );
        add_filter( 'litespeed_buffer_finalize', [ $this, 'protectLiteSpeedBody' ], PHP_INT_MAX );
        add_action( 'litespeed_control_finalize', [ $this, 'limitLiteSpeedTtl' ], PHP_INT_MAX, 0 );

        ( new YSCacheInvalidation( [ $this, 'invalidateOnChange' ], [ $this, 'invalidateStockOnChange' ], [ YSCacheTagIndex::class, 'changed' ], [ self::class, 'alwaysPurgePaths' ], [ self::class, 'ownAddress' ] ) )->register();
        // 「不要快取這個頁面」可能在後台以外勾選（YS MCP、命令列、其他外掛）：每個請求都要清掉那一頁。別的欄位不載入後台的類別。
        foreach ( [ 'added_post_meta', 'updated_post_meta' ] as $hook ) {
            add_action( $hook, static function ( $metaId, $postId = 0, $key = '', $value = null ): void {
                // is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的 YSCachePostAdmin，網站的存檔不能因此中斷。
                if ( $key === self::NEVER_CACHE_META && is_callable( [ YSCachePostAdmin::class, 'marked' ] ) ) {
                    YSCachePostAdmin::marked( $metaId, $postId, $key, $value );
                }
            }, 10, 4 );
        }
        YSCacheEnhancePurge::register();
        YSCacheTagIndex::register();
        // 排程的清理、遲到時由後台補跑的作業，與網站健康檢查（都只登記掛鉤，不增加前台命中的成本）。
        YSCachePrune::register();
        YSCacheCatchUp::register();
        YSCacheSiteHealth::register();
    }

    /** wp_redirect 篩選器：轉到本站的網址補回讀取器拿掉的追蹤參數（wp_redirect() 之後仍會以 wp_sanitize_redirect() 清理）。 */
    public static function restoreStrippedQuery( $location ) {
        if ( ! is_string( $location ) || ! defined( 'YS_CACHE_STRIPPED_QUERY' ) ) {
            return $location;
        }
        return YSCacheEarlyRequest::restoreQuery( $location, (string) YS_CACHE_STRIPPED_QUERY, (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
    }

    public static function settings( bool $fresh = false ): array {
        $settings = YSCacheSettingsRepo::get( $fresh );
        if ( ! empty( $settings['auto_detect'] ) && ! isset( $settings['providers']['enhance'] ) && YSCacheProviders::enhanceConnection( [] ) !== null ) {
            $settings['providers']['enhance'] = [ 'enabled' => true ];
        }
        return $settings;
    }

    /**
     * 要改寫設定、清除頁面，或依設定卸下提前快取時用的設定；讀不到（資料庫忙、連線斷掉）時是 null。settings() 這時給的是預設值：存回去，
     * CDN 的金鑰、排除規則這些沒送的設定就不見了；照它清除，快取是關著的，什麼都不會清。
     * 這次請求先前讀不到時在這裡再讀一次：能寫入內容的請求，資料庫多半已經恢復。
     * $fresh：要的是現在存著的，不是這次請求先前讀到的；重讀失敗時也是 null。
     */
    public static function knownSettings( bool $fresh = false ): ?array {
        $settings = self::settings( $fresh );
        if ( self::readable( $fresh ) ) {
            return $settings;
        }
        $settings = self::settings( true );
        return self::readable( $fresh ) ? $settings : null;
    }

    /** settings() 給的是網站的設定。is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的 YSCacheSettingsRepo，它分不出讀不到和沒有存過。 */
    private static function readable( bool $fresh = false ): bool {
        return ! is_callable( [ YSCacheSettingsRepo::class, 'readable' ] ) || YSCacheSettingsRepo::readable( $fresh );
    }

    /**
     * 早期快取運作時，把 WordPress 推測載入的預設（auto）改為滑鼠停留約 0.2 秒就預先抓取（prefetch、moderate）。
     * 快取頁面幾十毫秒就能送出，點擊時頁面已在瀏覽器裡；登入者由 WordPress 本身排除（設定為 null）。
     * 其他外掛或程式碼明確選定的模式（prefetch、prerender）與積極程度（conservative、moderate、eager）優先，只補上仍是預設的值，
     * 與 WordPress 核心的約定相同（auto 交給預設決定）。
     */
    public function speculationConfiguration( $config ) {
        if ( ! is_array( $config ) || ! self::prefetchWanted( self::settings() ) ) {
            return $config;
        }
        if ( ! in_array( $config['mode'] ?? 'auto', [ 'prefetch', 'prerender' ], true ) ) {
            $config['mode'] = 'prefetch';
        }
        if ( ! in_array( $config['eagerness'] ?? 'auto', [ 'conservative', 'moderate', 'eager' ], true ) ) {
            $config['eagerness'] = 'moderate';
        }
        return $config;
    }

    /**
     * 「滑鼠停留時預先抓取連結」在這次請求是否適用：設定開啟，而且提前快取在運作（預先抓取的頁面由快取送出）。
     * 一律由 WordPress 產生的頁面維持 WordPress 的預設，不讓滑鼠停留多一次未快取的渲染：提前快取開啟時語言網域的頁面，以及
     * 整站都不寫入的網站，也就是依訪客所在地改變價格或幣別的商店、外掛讓每位未登入訪客各有自己 nonce 的網站（見 earlyRequestEligible()）。
     * 代理以網站主機的 Host 轉送、把語言網域放在 X-Forwarded-Host 時，請求的主機不是語言網域，home_url() 卻是。
     * WooCommerce「地理位置（支援頁面快取）」的商店也維持預設：頁面裡的連結沒有 ?v=，WooCommerce 每次都先由 WordPress 307 轉址，
     * 這一步無法快取；geolocation.js 補上 ?v= 之後連結帶查詢字串，WordPress 本來就不預先抓取。
     */
    public static function prefetchWanted( array $settings ): bool {
        return ! empty( $settings['prefetch'] ) && YSCacheEarly::active( $settings ) && ! self::languageHostRequest() && ! YSCacheEarly::foreignHomeRequest() &&
            ! self::variesByLocation() && YSCacheIntegrations::nonceVariant() !== null && ! self::geolocationRedirects();
    }

    /**
     * WooCommerce 的「預設顧客位置」是「地理位置（支援頁面快取）」：沒有 ?v= 的前台網址都先 307 轉到 ?v=<所在地雜湊>。
     * 預載請求的網址都沒有 ?v=，也只會得到這個轉址（YSCachePreload::withFull()）。
     */
    public static function geolocationRedirects(): bool {
        return function_exists( 'WC' ) && get_option( 'woocommerce_default_customer_address' ) === 'geolocation_ajax';
    }

    public static function enable( ?array $settings = null, ?string $rocketMigrationId = null ): bool {
        $before = self::knownSettings();
        if ( $before === null ) {
            return false;
        }
        $settings = self::sanitize( $settings ?? $before, $before );
        $settings['enabled'] = true;
        if ( $rocketMigrationId !== null ) {
            $settings['rocket_migration_id'] = $rocketMigrationId;
        }

        return self::blockingCache( $settings ) === '' && ( ! self::usesLocalHtml( $settings ) || YSCacheStorage::directory() !== '' ) &&
            self::persist( $settings, $before );
    }

    /**
     * 外掛啟用時（register_activation_hook）：建立設定資料表。第一次安裝（還沒有存過設定），或停用外掛時快取是開著的（disable()
     * 記下的 resume），直接開啟快取：裝上去就快取，不必再到設定頁開啟。別的快取外掛停用後留下的 advanced-cache.php 會擋住提前快取，
     * 和原廠的相同就先刪除（YSCacheDropin::clearLeftover()）。有 WP Rocket 或 FlyingPress 在運作時交給接著執行的自動移轉
     * （YSCacheImport，activated_plugin）；有其他頁面快取時 enable() 不會開啟，它不在了之後由管理員打開的下一個後台頁面開啟
     * （Admin\YSCacheTakeover::maintain()）。移轉失敗、還沒還原時也不開啟：
     * 我們的 advanced-cache.php 會擋住還原。匯入先前沒有成功而來源外掛停用了還留著時也不開啟：它的排除規則沒有接手，由網站管理員決定
     * （YSCacheTakeover::startsOnActivation()）。beta.23 或更早停用時 resume 寫成 true，而且只在快取開著時寫：先前沒有成功的匯入不算數，
     * 記號改成現在的寫法，之後沒有成功的匯入才算。
     * 命令列用不了網頁的儲存區時（別的使用者，或停用期間 /tmp 清空、資料夾換過）只存下「開啟」，由下一個網頁請求開始（enableLater()）。
     * 直接刪除外掛資料夾時 WordPress 不執行停用的掛鉤，設定仍是開啟的：那段時間的內容變更沒有人清除，啟用時清掉舊副本。讀不到設定時也清。
     * 最後，需要提前快取時在 wp-config.php 開啟 WP_CACHE。
     */
    public static function activate(): void {
        // 同一個請求裡先停用過：清除與它的紀錄回到平常的樣子。is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的類別。
        foreach ( [ YSCacheEnhancePurge::class, YSCacheClears::class ] as $class ) {
            if ( is_callable( [ $class, 'activate' ] ) ) {
                $class::activate();
            }
        }
        YSCacheSettingsRepo::install();
        $settings = self::knownSettings( true );
        if ( ( $settings['resume'] ?? false ) === true ) {
            self::forgetFailedImport();
            $settings['resume'] = 'on';
            YSCacheSettingsRepo::save( $settings );
        }
        $start = $settings !== null && Admin\YSCacheTakeover::startsOnActivation( $settings );
        if ( $settings !== null && ( $start || ! empty( $settings['enabled'] ) ) ) {
            YSCacheDropin::clearLeftover();
        }
        if ( $start && ! Migration\YSCacheImport::sourceActive() && ! Migration\YSCacheImport::pending() ) {
            if ( ! self::enable() && is_callable( [ YSCacheStorage::class, 'leftToWeb' ] ) && YSCacheStorage::leftToWeb() ) {
                self::enableLater();
            }
        } elseif ( $settings === null || ! empty( $settings['enabled'] ) ) {
            YSCacheSettingsRepo::invalidate( 'activated' );
        }
        YSCacheWpConfig::ensure( self::settings( true ) );
    }

    /**
     * 存下「開啟」，讀取器由下一個網頁請求接上：它先換一個世代、清掉停用前的頁面（YSCacheEarly::maybeReattach()）。命令列在這裡接上的話，
     * 清到的是它自己看到的儲存區，網頁會繼續送出停用前的舊頁面。
     */
    private static function enableLater(): void {
        $before = self::knownSettings();
        if ( $before === null ) {
            return;
        }
        $settings = self::sanitize( $before, $before );
        $settings['enabled'] = true;
        if ( self::blockingCache( $settings ) === '' && self::persist( $settings, $before ) ) {
            YSCacheEarly::attachSoon();
        }
    }

    /**
     * 停用外掛：關閉快取，並記下原本是開著的（resume 是 on），或還在等著接手（save()）。sanitize() 只留認得的設定，所以快取開啟或設定儲存之後，這個記號
     * 就不在了。讀不到設定時只卸下讀取器，設定原樣留著；從來沒有存過的也不存，下次啟用時仍是第一次安裝。
     * 快取開著時停用的：排除規則是用過的，更早之前沒有成功的匯入不再算數。
     */
    public static function disable(): bool {
        $settings = self::knownSettings();
        if ( $settings === null ) {
            YSCacheEarly::remove();
            return false;
        }
        if ( ! YSCacheSettingsRepo::stored() ) {
            return YSCacheEarly::remove();
        }
        if ( ! empty( $settings['enabled'] ) ) {
            self::forgetFailedImport();
            $settings['resume'] = 'on';
        } elseif ( ( $settings['resume'] ?? false ) === true ) {
            // 舊版寫下的，更新後還在等：沒有成功的匯入是這次等待的，不能在下次啟用時忘掉（activate()）。
            $settings['resume'] = 'on';
        }
        $settings['enabled'] = false;
        return YSCacheEarly::remove() && YSCacheSettingsRepo::save( $settings );
    }

    /** 快取開過，排除規則是用過的：先前沒有成功的匯入不再算數。is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的類別。 */
    private static function forgetFailedImport(): void {
        if ( is_callable( [ Migration\YSCacheImport::class, 'forgetFailure' ] ) ) {
            Migration\YSCacheImport::forgetFailure();
        }
    }

    public static function save( array $input ): bool {
        if ( ( array_key_exists( 'exclude_paths', $input ) && self::wholeSiteRule( $input['exclude_paths'], false ) !== null ) ||
            ( array_key_exists( 'preload_exclude', $input ) && self::wholeSiteRule( $input['preload_exclude'], true ) !== null ) ) {
            return false;
        }
        foreach ( self::EXCLUSIONS as $field => $path ) {
            if ( array_key_exists( $field, $input ) && self::regexProblem( $input[ $field ], $path ) !== null ) {
                return false;
            }
        }
        if ( array_key_exists( 'always_purge', $input ) ) {
            $always = self::alwaysPurgeList( $input['always_purge'] );
            if ( $always['overflow'] || $always['errors'] !== [] ) {
                return false;
            }
        }
        $before = self::knownSettings();
        if ( $before === null ) {
            return false;
        }
        $settings = self::sanitize( $input, $before );
        if ( ! empty( $settings['enabled'] ) && Admin\YSCacheTakeover::waiting( $before ) && Admin\YSCacheTakeover::blocking( $settings ) !== '' ) {
            // 還在等別的頁面快取離開：存下設定（例如先加上排除規則），繼續等。它不在了，Admin\YSCacheTakeover::maintain() 才開啟快取。
            // saved：改過排除規則。只改別的設定不算，免得匯入沒有成功的網站少了排除規則就自己開始。
            $rules = array_flip( [ 'exclude_paths', 'exclude_cookies', 'exclude_agents' ] );
            $decided = ( $before['resume'] ?? false ) === 'saved' || array_intersect_key( $settings, $rules ) !== array_intersect_key( self::sanitize( [], $before ), $rules );
            return YSCacheSettingsRepo::save( array_replace( $settings, [ 'enabled' => false, 'resume' => $decided ? 'saved' : 'on' ] ) );
        }
        if ( self::usesLocalHtml( $settings ) && ! self::usesLocalHtml( $before ) && ( self::blockingCache( $settings ) !== '' || YSCacheStorage::directory() === '' ) ) {
            return false;
        }
        // 儲存設定後的整批預載重新讀取 sitemap（例如剛裝好 SEO 外掛），不等上次結果的 12 小時到期。
        YSCacheSitemaps::forget();
        // 只改預載設定（開關、速度、對象）不會改變任何頁面的內容或快取規則：不清除 HTML 快取（主機忙時調低速度，
        // 不該讓所有頁面同時失效），只重新排入整批預載（新鮮的頁面不會重新產生）。drop-in 的內容不含預載設定，不必同步，也不能
        // 因為這個程序同步不了就卸下它；只在它不見時（例如命令列的清除卸下了它）試著接回（sync() 接回前會先換一個世代，舊副本
        // 不會復活）。接不回時保留原本的接回紀錄，交給之後的網頁請求（YSCacheEarly::maybeReattach()）。
        if ( self::onlyPreloadChanged( $settings, $before ) ) {
            if ( YSCacheEarly::wanted( $settings ) && ! YSCacheEarly::owned() ) {
                YSCacheEarly::sync( $settings );
            }
            if ( ! YSCacheSettingsRepo::save( $settings ) ) {
                return false;
            }
            // 只改「永遠清除這些頁面」或 OPcache、物件快取的整理時不必重新預載；其他時候（包括沒改任何設定就儲存）照常排入整批預載。
            $after = self::sanitize( [], $settings );
            $previous = self::sanitize( [], $before );
            $unrelated = array_flip( array_diff( self::KEEP_CACHE_KEYS, self::PRELOAD_KEYS ) );
            if ( $after === $previous || array_diff_key( $after, $unrelated ) !== array_diff_key( $previous, $unrelated ) ) {
                YSCachePreload::enqueueAll();
            }
            return true;
        }
        $saved = self::persist( $settings, $before, 'settings' );
        if ( $saved && ! empty( $before['enabled'] ) && empty( $settings['enabled'] ) ) {
            self::forgetFailedImport();
        }
        return $saved;
    }

    /** 新舊設定只差在不影響頁面的設定（KEEP_CACHE_KEYS）。 */
    public static function onlyPreloadChanged( array $settings, array $before ): bool {
        $kept = array_flip( self::KEEP_CACHE_KEYS );
        return array_diff_key( self::sanitize( [], $settings ), $kept ) === array_diff_key( self::sanitize( [], $before ), $kept );
    }

    /** 存下設定並清除全站。$reason 是記下的原因（YSCacheClears）：啟用外掛與匯入設定都是「開啟」。 */
    private static function persist( array $settings, array $before, string $reason = 'activated' ): bool {
        if ( ! YSCacheSettingsRepo::invalidate( $reason ) ) {
            return false;
        }
        // 早期快取預設開啟；主機無法接上讀取器時（沒有 WP_CACHE、不是 HTTPS、多站台等）仍要能儲存設定，
        // 網站改用 WordPress 內的本機快取。先卸下舊的 drop-in，避免它繼續以舊規則送出頁面。
        if ( ! YSCacheEarly::sync( $settings ) && ! YSCacheEarly::remove() ) {
            return false;
        }
        if ( YSCacheSettingsRepo::save( $settings ) ) {
            return true;
        }
        YSCacheEarly::sync( $before );
        return false;
    }

    public static function delegatesHtml( array $settings ): bool {
        return self::delegatesToCloud( $settings ) || self::usesNginx( $settings );
    }

    public static function delegatesToCloud( array $settings ): bool {
        $enhance = $settings['providers']['enhance'] ?? [];
        return ! empty( $enhance['enabled'] ) && ! empty( $enhance['delegate_html'] );
    }

    /** 內容改變時不能逐頁清除：YS CLOUD 只能清除整站；Weglot、ConveyThis 的翻譯頁網址換算不出來。 */
    public static function purgesWholeSite( array $settings ): bool {
        return self::delegatesToCloud( $settings ) || YSCacheIntegrations::hasUnmappedTranslations();
    }

    /**
     * 逐頁清除之前要不要問 YS CLOUD（它只能清除整站）：HTML 交給它保存，或沒有 CDN 保存頁面時。交給 CDN 的頁面都帶 X-Accel-Expires: 0
     * （holdExternalHtml()），它的伺服器快取開著也不會存，它沒有回答也不影響 CDN。
     */
    private static function cloudMayKeepPages( array $settings ): bool {
        return ! empty( $settings['providers']['enhance']['enabled'] ) && ( self::delegatesToCloud( $settings ) || ! self::hasEdgeHtml( $settings ) );
    }

    public static function usesNginx( array $settings ): bool {
        return ! empty( $settings['providers']['nginx']['enabled'] );
    }

    public static function usesLocalHtml( array $settings ): bool {
        return ! empty( $settings['enabled'] ) && ! self::delegatesHtml( $settings ) && ! self::usesLiteSpeed( $settings );
    }

    public static function usesLiteSpeed( array $settings ): bool {
        return ! empty( $settings['providers']['litespeed']['enabled'] );
    }

    private static function sanitize( array $input, array $before ): array {
        $settings = array_replace( $before, $input );
        $ttl = isset( $input['ttl'] ) ? YSCacheSettingsRepo::legacyTtlToSeconds( $input['ttl'] ) : (int) $settings['ttl_seconds'];
        return [
            'enabled'         => ! empty( $settings['enabled'] ),
            'ttl_seconds'     => max( 1, min( YSCacheSettingsRepo::MAX_TTL_SECONDS, $ttl ) ),
            'ttl_unit'        => in_array( $settings['ttl_unit'], [ 's', 'min', 'hr', 'day' ], true ) ? $settings['ttl_unit'] : 's',
            'auto_purge'      => ! empty( $settings['auto_purge'] ),
            'always_purge'    => implode( "\n", self::alwaysPurgeList( $settings['always_purge'] ?? '' )['paths'] ),
            'auto_detect'     => ! empty( $settings['auto_detect'] ),
            'early'           => ! empty( $settings['early'] ),
            'serve_cart_visitors' => ! empty( $settings['serve_cart_visitors'] ),
            'serve_ys_cart_visitors' => ! empty( $settings['serve_ys_cart_visitors'] ),
            'share_devices'   => ! empty( $settings['share_devices'] ),
            'preload'         => ! empty( $settings['preload'] ),
            'preload_pages'   => YSCachePreload::speed( $settings )[0],
            'preload_delay'   => YSCachePreload::speed( $settings )[1],
            'preload_skip'    => self::preloadSkip( $input, $settings ),
            'preload_exclude' => implode( "\n", self::preloadRuleList( $settings['preload_exclude'] ?? '' )['rules'] ),
            'prefetch'        => ! empty( $settings['prefetch'] ),
        ] + YSCacheUpkeep::sanitize( $settings ) + [
            'ignore_params'   => self::lines( $settings['ignore_params'] ?? '' ),
            'cache_query_params' => self::queryNames( $settings['cache_query_params'] ?? '' ),
            'cache_search'    => ! empty( $settings['cache_search'] ),
            // 0.1 版的路徑清單、pixel shell 與 guest template 已停用，只保留欄位供遷移判斷。
            'early_paths'     => '',
            'early_pixel_shell' => false,
            'guest_template'  => false,
            'exclude_paths'   => self::lines( $settings['exclude_paths'], self::EXCLUSION_BYTES ),
            'exclude_cookies' => self::lines( $settings['exclude_cookies'], self::EXCLUSION_BYTES ),
            'exclude_agents'  => self::lines( $settings['exclude_agents'], self::EXCLUSION_BYTES ),
            'ttl_paths'       => self::lines( $settings['ttl_paths'] ),
            'public_cf7_paths' => self::lines( $settings['public_cf7_paths'] ),
            'public_form_fragments' => ! empty( $settings['public_form_fragments'] ),
            'assets'          => YSCacheAssetOptimization::sanitize( (array) $settings['assets'] ),
            'providers'       => YSCacheProviders::sanitize(
                is_array( $settings['providers'] ) ? $settings['providers'] : [],
                is_array( $before['providers'] ) ? $before['providers'] : []
            ),
        ];
    }

    /**
     * 不預載的分組。設定頁送出這個網站適用的分組（preload_types：分組 => 是否預載），沒送出的分組（例如沒有 WooCommerce 時的商品）
     * 保留原本的選擇；直接儲存 preload_skip（匯入或程式呼叫）時以它為準。只保留已知的分組。
     */
    private static function preloadSkip( array $input, array $settings ): array {
        $skip = YSCachePreload::skipped( $settings );
        foreach ( is_array( $input['preload_types'] ?? null ) ? $input['preload_types'] : [] as $key => $enabled ) {
            if ( is_string( $key ) && in_array( $key, YSCachePreload::TARGETS, true ) ) {
                $skip = array_diff( $skip, [ $key ] );
                if ( $enabled !== true ) {
                    $skip[] = $key;
                }
            }
        }
        return array_values( array_intersect( YSCachePreload::TARGETS, $skip ) );
    }

    /**
     * 不預載的路徑（「不預載這些頁面」）：每行一條，* 為萬用字元，與排除路徑的寫法相同；沒有開頭斜線時補上，去除重複。
     * 每條規則的轉換（完整網址、錨點、WP Rocket 的 (.*) 與 /?(.*) 寫法、查詢字串、其他正規式語法）見 YSCachePreloadRules，
     * 從 WP Rocket 匯入時也用同一套；regex: 開頭的規則原樣存下。query 是含查詢字串、略過的規則（原文）；syntax 是比對不到頁面、存檔時列出提醒的規則，
     * 通常照存，但下一次存檔會被當成 HTML 標籤刪掉的 < 寫法不存，只列在提醒裡。
     *
     * @return array{rules:string[],query:string[],syntax:string[]}
     */
    public static function preloadRuleList( $value ): array {
        $rules = [];
        $query = [];
        $syntax = [];
        foreach ( preg_split( '/\r\n?|\n/', self::lines( $value, self::EXCLUSION_BYTES ), -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $line ) {
            [ $kind, $rule ] = YSCachePreloadRules::convert( $line );
            if ( $kind === 'query' ) {
                $query[ trim( $line ) ] = true;
            } elseif ( $kind === 'syntax' && wp_strip_all_tags( $rule ) !== $rule ) {
                // 轉換後 < 不再接空白（補上結尾斜線成為 </，或 < 成了最後一個字元）：下一次存檔時 lines() 會把它當成標籤刪掉，
                // *</ 變成 *（整站都不預載），多行時連同後面的規則一起刪掉。網址不會有 <，這種規則本來就比對不到頁面：
                // 不存下，只列在語法提醒裡。
                $syntax[ $rule ] = true;
            } elseif ( $kind !== 'empty' ) {
                $rules[ $rule ] = true;
                if ( $kind === 'syntax' ) {
                    $syntax[ $rule ] = true;
                }
            }
        }
        return [
            'rules' => array_map( 'strval', array_keys( $rules ) ),
            'query' => array_map( 'strval', array_keys( $query ) ),
            'syntax' => array_map( 'strval', array_keys( $syntax ) ),
        ];
    }

    /** 另外快取的參數名稱：每行一個，只接受小寫英數、底線與連字號（與 $_GET 的名稱完全相同才算），去除重複。 */
    private static function queryNames( $value ): string {
        $names = [];
        foreach ( preg_split( '/\r\n?|\n/', self::lines( $value ) ) ?: [] as $name ) {
            $name = trim( $name );
            if ( preg_match( '~\A[a-z0-9_-]{1,64}\z~', $name ) ) {
                $names[ $name ] = true;
            }
        }
        return implode( "\n", array_keys( $names ) );
    }

    /**
     * 設定頁送出的規則欄位有沒有超過上限（排除規則與「不預載這些頁面」48000 位元組，中文約 16000 字；其他 12000，約 4000 字。lines() 與
     * YSCacheAssetOptimization 只留這麼多）。超過時尾端的規則會被丟掉、對應的頁面變成可以快取，所以存檔前先檢查，超過就不存。設定頁在
     * 瀏覽器端也以位元組檢查（data-max-bytes），這裡是伺服器端的最後一道檢查。
     */
    public static function oversizedRules( array $input ): bool {
        $assets = is_array( $input['assets'] ?? null ) ? $input['assets'] : [];
        $fields = array_intersect_key( $input, array_flip( [ 'ignore_params', 'cache_query_params', 'always_purge', 'ttl_paths', 'public_cf7_paths' ] ) + self::EXCLUSIONS ) +
            array_intersect_key( $assets, array_flip( [ 'css_excludes', 'js_excludes', 'js_defer_include' ] ) );
        foreach ( $fields as $field => $value ) {
            $text = is_array( $value ) ? implode( "\n", array_filter( $value, 'is_string' ) ) : $value;
            if ( is_string( $text ) && strlen( $text ) > ( isset( self::EXCLUSIONS[ $field ] ) ? self::EXCLUSION_BYTES : self::RULE_BYTES ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 排除規則裡第一條不能用的 regex: 規則：
     * - error：寫錯的正規式。比對失敗時當成符合（YSCacheEarlyRequest::regexMatches()），存進去整個網站就不快取了。
     * - slow：重複裡面又有重複（例如 ([a-z0-9-]+/?)+），一般長度的網址就讓 PCRE 比對到上限，那些頁面會一直不快取。
     * - empty：路徑規則也符合空字串（例如多出來的 |）。結尾的斜線可有可無，首頁就跟著被排除；真的要排除首頁的寫法（^/$、/?）不算。
     * - everyone：符合每個 cookie 名稱、每個 User-Agent。會排除整個網站的路徑規則由 wholeSiteRule() 檢查。
     *
     * @return array{line:int,rule:string,problem:string}|null
     */
    public static function regexProblem( $value, bool $path ): ?array {
        $value = is_array( $value ) ? implode( "\n", array_filter( $value, 'is_string' ) ) : $value;
        foreach ( is_string( $value ) ? ( preg_split( '/\r\n?|\n/', $value ) ?: [] ) : [] as $index => $raw ) {
            // 先看有沒有 regex:：更新外掛的那幾秒，OPcache 裡可能還是舊版的 YSCacheEarlyRequest（下面兩處也是）。
            $source = stripos( $raw, 'regex:' ) === false ? null : YSCacheEarlyRequest::regexSource( self::lines( $raw, self::EXCLUSION_BYTES ) );
            if ( $source === null ) {
                continue;
            }
            $problem = '';
            // 單獨一條與包進整段比對的括號都要能用：/a)|(/b 只有包起來才湊成對，(?x) 的 # 註解會吃掉後面的括號。
            if ( $source === '' || ! self::regexCompiles( $source ) || ( $path && ! self::regexCompiles( '\A(?:' . $source . ')/?\z' ) ) ) {
                $problem = 'error';
            } elseif ( self::regexTooSlow( $path ? '\A(?:' . $source . ')/?\z' : $source ) ) {
                $problem = 'slow';
            } elseif ( $path && self::regexFinds( '\A(?:' . $source . ')\z', '' ) && ! self::regexFinds( '\A(?:' . $source . ')\z', '/' ) ) {
                $problem = 'empty';
            } elseif ( ! $path && ( YSCacheEarlyRequest::regexMatches( $source, '' ) ||
                ( YSCacheEarlyRequest::regexMatches( $source, 'ys-cache-probe' ) && YSCacheEarlyRequest::regexMatches( $source, '_ZQ=81' ) ) ) ) {
                $problem = 'everyone';
            }
            if ( $problem !== '' ) {
                return [ 'line' => $index + 1, 'rule' => trim( $raw ), 'problem' => $problem ];
            }
        }
        return null;
    }

    /** 正規式寫法正確（與 YSCacheEarlyRequest::regexMatches() 相同的界定符號與修飾符）。 */
    private static function regexCompiles( string $source ): bool {
        return self::regexFinds( $source, '' ) !== null;
    }

    /**
     * 正規式符合這段文字嗎；寫法錯誤或 PCRE 比對到上限時是 null（YSCacheEarlyRequest::regexMatches() 會當成符合）。規則經過 lines()，
     * 一定是有效的 UTF-8，所以都以文字比對。
     */
    private static function regexFinds( string $source, string $subject ): ?bool {
        $found = @preg_match( "\x01" . $source . "\x01iDu", $subject );
        return $found === false ? null : $found === 1;
    }

    /**
     * 比對一般長度的網址、User-Agent 或 cookie 名稱就到 PCRE 的上限。樣本含全部英文字母與數字：少了規則需要的字母，PCRE 會提早放棄，看不出來。
     * 規則以固定的文字開頭時（/shop/…），樣本也接在那段文字後面試：不然在第一個資料夾就不符合，比對不到後面慢的部分。
     */
    private static function regexTooSlow( string $source ): bool {
        $start = self::regexStart( $source );
        foreach ( [ '/the-quick-brown-fox-jumps-over-the-lazy-dog-0123456789/', '/2026/12/the-quick-brown-fox/jumps-over-the-lazy-dog/page/0123456789/',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.7 Mobile/15E148 Safari/604.1 QuickBrownFoxJumpsOverTheLazyDog/0123456789',
            'the_quick_brown_fox_jumps_over_the_lazy_dog_0123456789' ] as $sample ) {
            foreach ( $start === '' ? [ $sample ] : [ $sample, $start . $sample, $start . ltrim( $sample, '/' ) ] as $subject ) {
                if ( self::regexFinds( $source, $subject ) === null ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 正規式開頭固定的文字，到第一個不固定的地方為止；(en|zh) 這種固定的選擇取第一個。先略過 \A、^、(?i) 與包住整條的括號。開頭是
     * [a-z]{2} 或 (/en)? 這種認不出來的，就只試整條規則都適用的網址。
     */
    private static function regexStart( string $source ): string {
        $source = (string) preg_replace( '~\A(?:\\\\A|\^|\(\?[a-zA-Z]+\)|\((?!(?:\?:)?[\w-]+(?:\|[\w-]+)+\))(?:\?:)?)+~', '', $source );
        $text = '';
        while ( preg_match( '~\A(?:\\\\([^A-Za-z0-9])|([^\\\\^$.|?*+()\[\]{}\x80-\xff]|[\xc0-\xff][\x80-\xbf]++)|\((?:\?:)?([\w-]+)(?:\|[\w-]+)+\))(?![?*+{])~', $source, $next ) ) {
            $text .= end( $next );
            $source = substr( $source, strlen( $next[0] ) );
        }
        return $text;
    }

    /**
     * 提前快取或本機快取在用時，把留言者 cookie（comment_author_*）壽命縮短為 3 分鐘（同 WP Rocket）。
     * 留言者 cookie 會讓請求繞過快取；快取未啟用、交給伺服器管理或由其他快取外掛接手時保留原本壽命。
     */
    public static function commentCookieLifetime( $lifetime ) {
        $settings = self::settings();
        if ( ! self::usesLocalHtml( $settings ) || self::blockingCache( $settings ) !== '' ) {
            return $lifetime;
        }
        return max( 0, (int) apply_filters( 'ys_cache_comment_cookie_lifetime', 180 ) );
    }

    /**
     * Blocksy 只認得幾個快取外掛，其他的由這個篩選器回答。有頁面快取時，它才在瀏覽器裡更新依訪客而不同的部分：購物車保留倒數、
     * 深淺色切換、評論投票與願望清單的數量。
     */
    public static function pagesCached( $cached ) {
        return $cached || ! empty( self::settings()['enabled'] );
    }

    /**
     * 「永遠清除」的網址清單：一行一個本站路徑或本站完整網址（正規化為本站路徑），不支援萬用字元、查詢字串、錨點與外站網址，
     * 最多 MAX_ALWAYS_PURGE 行。保留行號供設定頁回報錯誤。
     *
     * @return array{paths:string[],errors:array<int,array{line:int,value:string,reason:string}>,overflow:bool}
     */
    public static function alwaysPurgeList( $value ): array {
        if ( is_array( $value ) ) {
            $value = implode( "\n", array_filter( $value, 'is_string' ) );
        }
        if ( ! is_string( $value ) ) {
            return [ 'paths' => [], 'errors' => [], 'overflow' => false ];
        }
        $site = self::siteBase();
        $siteHost = isset( $site['host'] ) && is_string( $site['host'] ) ? strtolower( $site['host'] ) : '';
        $siteScheme = isset( $site['scheme'] ) && is_string( $site['scheme'] ) ? strtolower( $site['scheme'] ) : '';
        $siteDefaultPort = $siteScheme === 'https' ? 443 : 80;
        $sitePort = isset( $site['port'] ) ? (int) $site['port'] : null;
        $sitePath = rtrim( rawurldecode( (string) ( $site['path'] ?? '/' ) ), '/' );

        $paths = [];
        $errors = [];
        $entries = 0;
        $overflow = false;
        foreach ( preg_split( '/\r\n?|\n/', $value ) ?: [] as $index => $raw ) {
            $lineNumber = $index + 1;
            $line = trim( $raw );
            if ( $line === '' ) {
                continue;
            }
            $entries++;
            if ( $entries > self::MAX_ALWAYS_PURGE ) {
                $overflow = true;
                continue;
            }
            if ( strlen( $line ) > 2300 || preg_match( '/[\x00-\x20\x7f\\\\]/', $line ) ) {
                $errors[] = [ 'line' => $lineNumber, 'value' => $line, 'reason' => 'invalid' ];
                continue;
            }
            $path = $line;
            if ( preg_match( '~\A[a-z][a-z0-9+.-]*://~i', $line ) ) {
                $parts = wp_parse_url( $line );
                $scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
                $host = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';
                if ( ! is_array( $parts ) || ! in_array( $scheme, [ 'http', 'https' ], true ) || $host === '' ||
                    isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
                    $errors[] = [ 'line' => $lineNumber, 'value' => $line, 'reason' => 'invalid' ];
                    continue;
                }
                $targetDefaultPort = $scheme === 'https' ? 443 : 80;
                $targetPort = isset( $parts['port'] ) ? (int) $parts['port'] : null;
                $samePort = ( $sitePort === null && $targetPort === null ) ||
                    ( ( $sitePort ?? $siteDefaultPort ) === ( $targetPort ?? $targetDefaultPort ) );
                if ( $siteHost !== '' && ( $host !== $siteHost || ! $samePort ) ) {
                    $errors[] = [ 'line' => $lineNumber, 'value' => $line, 'reason' => 'host' ];
                    continue;
                }
                if ( isset( $parts['query'] ) || str_contains( $line, '?' ) ) {
                    $errors[] = [ 'line' => $lineNumber, 'value' => $line, 'reason' => 'query' ];
                    continue;
                }
                if ( isset( $parts['fragment'] ) || str_contains( $line, '#' ) ) {
                    $errors[] = [ 'line' => $lineNumber, 'value' => $line, 'reason' => 'invalid' ];
                    continue;
                }
                $path = (string) ( $parts['path'] ?? '/' );
                if ( $path === '' ) {
                    $path = '/';
                }
            } else {
                if ( str_starts_with( $line, '//' ) ) {
                    $errors[] = [ 'line' => $lineNumber, 'value' => $line, 'reason' => 'host' ];
                    continue;
                }
                if ( str_contains( $line, '?' ) ) {
                    $errors[] = [ 'line' => $lineNumber, 'value' => $line, 'reason' => 'query' ];
                    continue;
                }
                if ( str_contains( $line, '#' ) ) {
                    $errors[] = [ 'line' => $lineNumber, 'value' => $line, 'reason' => 'invalid' ];
                    continue;
                }
            }
            if ( str_contains( $path, '*' ) ) {
                $errors[] = [ 'line' => $lineNumber, 'value' => $line, 'reason' => 'wildcard' ];
                continue;
            }
            $decoded = rawurldecode( $path );
            // 長度以清除時送出的標準寫法計算：中文每個字編碼後是 9 個位元組，清除（pagePurgeTarget()）會略過超過 2048 位元組的路徑。
            if ( strlen( self::encodedPath( $path ) ) > 2048 || ! str_starts_with( $path, '/' ) || str_contains( $path, '//' ) ||
                preg_match( '~%(?:2f|5c|25)|%(?![0-9a-f]{2})~i', $path ) ||
                preg_match( '~[\x00-\x20\x7f?#\\\\]|(?:^|/)\.{1,2}(?:/|$)~', $decoded ) ||
                wp_strip_all_tags( wp_check_invalid_utf8( $path ) ) !== $path ) {
                $errors[] = [ 'line' => $lineNumber, 'value' => $line, 'reason' => 'invalid' ];
                continue;
            }
            if ( $sitePath !== '' && $decoded !== $sitePath && ! str_starts_with( $decoded, $sitePath . '/' ) ) {
                $errors[] = [ 'line' => $lineNumber, 'value' => $line, 'reason' => 'host' ];
                continue;
            }
            // 直接輸入的中文路徑與複製來的百分比編碼是同一頁：以標準寫法去重，保留先寫的那一行原樣（設定頁照輸入的樣子顯示）。
            $paths[ self::encodedPath( $path ) ] ??= $path;
        }
        return [
            'paths' => array_values( array_map( 'strval', $paths ) ),
            'errors' => $errors,
            'overflow' => $overflow,
        ];
    }

    /**
     * 路徑的標準寫法：非 ASCII 的位元組改成百分比編碼、十六進位一律小寫。與提前快取的清除鍵（YSCacheEarlyStore::canonicalPath()）
     * 和預載的網址（YSCachePreload::validPath()）相同；CDN 的清除 API 也只收編碼過的網址。
     */
    public static function encodedPath( string $path ): string {
        return YSCacheEarlyStore::canonicalPath( (string) preg_replace_callback( '~[\x80-\xff]~', static fn ( array $byte ): string => sprintf( '%%%02x', ord( $byte[0] ) ), $path ) );
    }

    /** 目前設定的「永遠清除」路徑清單（供 YSCacheInvalidation::pageUrls() 使用）。 */
    public static function alwaysPurgePaths(): array {
        // 清除時一律用標準寫法：設定裡的中文路徑原樣送出，本機清除鍵比對不到、預載不收、CDN 也不認得。
        return array_map( [ self::class, 'encodedPath' ], self::alwaysPurgeList( self::knownSettings()['always_purge'] ?? '' )['paths'] );
    }

    /**
     * 檢查「不快取的路徑」（exclude_paths）或「不預載的路徑」（preload_exclude）是否含符合整個網站的規則。
     * 同時符合 /、/ys-cache-probe/、/a/b/c/ 三個探測路徑即視為涵蓋全站，回傳第一條違規規則的 1-based 行號與原文。網站裝在子資料夾時，
     * 探測路徑接在存下的網站位址（home 選項，不是會被多語外掛改寫的 home_url()）後面的也算。
     *
     * @return array{line:int,rule:string}|null
     */
    public static function wholeSiteRule( $value, bool $preload = false ): ?array {
        if ( is_array( $value ) ) {
            $value = implode( "\n", array_filter( $value, 'is_string' ) );
        }
        if ( ! is_string( $value ) ) {
            return null;
        }
        $home = get_option( 'home' );
        $home = rtrim( is_string( $home ) ? (string) parse_url( $home, PHP_URL_PATH ) : '', '/' );
        $folders = array_unique( [ '', $home ] );
        foreach ( preg_split( '/\r\n?|\n/', $value ) ?: [] as $index => $raw ) {
            $line = self::lines( $raw, self::EXCLUSION_BYTES );
            if ( $line === '' ) {
                continue;
            }
            $candidate = $line;
            if ( $preload ) {
                [ $kind, $rule ] = YSCachePreloadRules::convert( $line );
                if ( $kind === 'empty' || $kind === 'query' || ( $kind === 'syntax' && wp_strip_all_tags( $rule ) !== $rule ) ) {
                    continue;
                }
                $candidate = $rule;
            }
            foreach ( $folders as $folder ) {
                $allMatched = true;
                foreach ( self::WHOLE_SITE_PROBES as $probe ) {
                    if ( ! self::pathRuleMatches( $candidate, $folder . $probe, $preload ) ) {
                        $allMatched = false;
                        break;
                    }
                }
                if ( $allMatched ) {
                    return [ 'line' => $index + 1, 'rule' => trim( $raw ) ];
                }
            }
        }
        return null;
    }

    /** 單條路徑規則是否符合目標路徑；$allowSlashed 為 true 時比照預載規則處理結尾含斜線的萬用字元寫法。 */
    private static function pathRuleMatches( string $rule, string $subject, bool $allowSlashed = false ): bool {
        $rule = trim( $rule );
        if ( $rule === '' ) {
            return false;
        }
        $regex = stripos( $rule, 'regex:' ) === 0 ? YSCacheEarlyRequest::regexSource( $rule ) : null;
        if ( $regex !== null ) {
            return YSCacheEarlyRequest::regexMatches( $regex, $subject, true );
        }
        if ( str_ends_with( $rule, '/*' ) && strcasecmp( substr( $rule, 0, -2 ), rtrim( $subject, '/' ) ) === 0 ) {
            return true;
        }
        $pattern = '~\A' . str_replace( '\*', '.*', preg_quote( $rule, '~' ) ) . '/?\z~iD';
        if ( preg_match( $pattern, $subject ) === 1 ) {
            return true;
        }
        return $allowSlashed && str_ends_with( $rule, '/' ) && str_contains( $rule, '*' )
            && ! str_ends_with( $subject, '/' ) && preg_match( $pattern, $subject . '/' ) === 1;
    }

    /** 規則欄位存下的寫法：每行一條，去掉 HTML 標籤與控制字元，最多 $limit 位元組。 */
    private static function lines( $value, int $limit = self::RULE_BYTES ): string {
        if ( is_array( $value ) ) {
            $value = implode( "\n", array_filter( $value, 'is_string' ) );
        }
        if ( ! is_string( $value ) ) {
            return '';
        }
        // 超過上限時只留完整的規則行：中文一個字三個位元組，直接截斷可能切在字中間，wp_check_invalid_utf8() 會把
        // 整個欄位換成空字串，所有規則（包括英文規則）都消失。單一行就超過上限時才截在字元邊界。設定頁存檔時超過上限
        // 會先被 oversizedRules() 擋下，這裡處理匯入與程式呼叫。
        if ( strlen( $value ) > $limit ) {
            // 多看一個位元組：最後一個位元組之後剛好是換行時，最後一行也是完整的。
            $cut = substr( $value, 0, $limit + 1 );
            $break = max( (int) strrpos( $cut, "\n" ), (int) strrpos( $cut, "\r" ) );
            $value = $break > 0 ? substr( $cut, 0, $break ) : substr( $value, 0, $limit );
            for ( $drop = 0; $drop < 3 && preg_match( '//u', $value ) !== 1; $drop++ ) {
                $value = substr( $value, 0, -1 );
            }
        }
        $value = self::withoutTags( wp_check_invalid_utf8( $value ) );
        return trim( preg_replace( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $value ) ?? '' );
    }

    /**
     * 去掉 HTML 標籤，regex: 開頭的規則除外：(?<name>…)、(?<!…) 的 < 是正規式的語法。其他行一段一段分開處理，沒有收尾的 < 不會吃掉
     * 後面的正規式（少一條排除規則，該排除的頁面就會存起來）。
     */
    private static function withoutTags( string $value ): string {
        if ( stripos( $value, 'regex:' ) === false ) {
            return wp_strip_all_tags( $value );
        }
        $kept = [];
        $plain = [];
        foreach ( [ ...( preg_split( '/\r\n?|\n/', $value ) ?: [] ), null ] as $line ) {
            $regex = $line === null ? null : YSCacheEarlyRequest::regexSource( $line );
            if ( $line !== null && $regex === null ) {
                $plain[] = $line;
                continue;
            }
            $kept[] = wp_strip_all_tags( implode( "\n", $plain ) );
            $plain = [];
            if ( $regex !== null ) {
                $kept[] = 'regex:' . $regex;
            }
        }
        return implode( "\n", array_filter( $kept, static fn ( string $part ): bool => trim( $part ) !== '' ) );
    }

    public static function blockingCache( ?array $settings = null ): string {
        $settings ??= self::settings();
        // 單站沒有網路啟用的外掛：不查詢這個不存在的選項（沒有持續性物件快取時每個請求都會多一次資料庫查詢）。
        $active = array_merge( (array) get_option( 'active_plugins', [] ), is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) : [] );
        foreach ( $active as $plugin ) {
            $slug = explode( '/', $plugin, 2 )[0];
            if ( $slug === 'litespeed-cache' && self::usesLiteSpeed( $settings ) ) {
                continue;
            }
            // SiteGround Speed Optimizer（資料夾 sg-cachepress）在 SiteGround 主機上預先安裝、一直啟用：只在它的快取真的在運作時讓開。
            // - 檔案快取（File-Based Caching）寫入自己的 advanced-cache.php，在任何主機都會運作。
            // - 動態快取（Dynamic Caching）是 SiteGround 主機的 NGINX 快取，只在 SiteGround 上有作用。網站搬到別的主機後選項仍是 1
            //   （SG 不會改回 0，別的主機上它的開關也關不掉），SG 自己也不再理會它（不清除、不送快取標頭）：這時照常快取。
            if ( $slug === 'sg-cachepress' ) {
                if ( (int) get_option( 'siteground_optimizer_file_caching', 0 ) === 1
                    || ( (int) get_option( 'siteground_optimizer_enable_cache', 0 ) === 1 && self::onSiteGround() ) ) {
                    return $slug;
                }
                continue;
            }
            if ( array_key_exists( $slug, self::CACHE_PLUGINS ) ) {
                return $slug;
            }
        }
        $dropin = WP_CONTENT_DIR . '/advanced-cache.php';
        if ( defined( 'WP_CACHE' ) && WP_CACHE && is_file( $dropin ) && filesize( $dropin ) > 0 && ! YSCacheEarly::owned() ) {
            return 'advanced-cache.php';
        }
        return '';
    }

    /**
     * 網站在 SiteGround 主機上：與 SG Speed Optimizer 自己的判斷相同（SiteGround_Helper\Helper_Service::is_siteground()，
     * 有 open_basedir 限制時無法檢查，視為不是）。每個程序只檢查一次。
     */
    private static function onSiteGround(): bool {
        if ( self::$siteGround === null ) {
            self::$siteGround = is_callable( [ 'SiteGround_Helper\Helper_Service', 'is_siteground' ] )
                ? (bool) \SiteGround_Helper\Helper_Service::is_siteground()
                : (string) ini_get( 'open_basedir' ) === '' && ( @file_exists( '/etc/yum.repos.d/baseos.repo' ) || @file_exists( '/Z' ) );
        }
        return self::$siteGround;
    }

    /**
     * 這次渲染不寫入，也不交給伺服器快取或 CDN：另一個頁面快取在運作；或等著接手、少了 WP Rocket、FlyingPress 的排除規則而還沒決定
     * （Admin\YSCacheTakeover::holds()）。Nginx、YS CLOUD、LiteSpeed 與 CDN 不看快取的開關，所以在這裡擋下。
     */
    private static function standsAside( array $settings ): bool {
        return self::blockingCache( $settings ) !== '' || ( ! empty( $settings['resume'] ) && Admin\YSCacheTakeover::holds( $settings ) );
    }

    /**
     * 另一個頁面快取讓 YS CACHE 讓開時的說明（blockingCache() 的結果）：設定頁頂端、HTML 快取與提前快取區塊，以及開啟快取被擋下時
     * 的訊息。指名是哪一個、說明由它快取，YS CACHE 不送出也不寫入頁面；不叫網站管理員停用它（客戶網站的外掛由網站管理員決定）。
     */
    public static function blockingNotice( string $blocking ): string {
        if ( $blocking === 'sg-cachepress' ) {
            return (int) get_option( 'siteground_optimizer_file_caching', 0 ) === 1
                ? __( 'File-Based Caching in SiteGround Speed Optimizer is on, so it caches the pages. YS CACHE does not serve or store pages while it is on.', 'ys-cache' )
                : __( 'Dynamic Caching in SiteGround Speed Optimizer is on, so the SiteGround server caches the pages. YS CACHE does not serve or store pages while it is on.', 'ys-cache' );
        }
        if ( $blocking === 'advanced-cache.php' ) {
            return __( 'wp-content/advanced-cache.php belongs to another plugin, and WordPress runs it before every page. YS CACHE does not serve or store pages while it is there. Delete the file if its plugin is no longer used.', 'ys-cache' );
        }
        return sprintf(
            /* translators: %s: name of another page cache plugin, such as WP Rocket. */
            __( '%s is active and has its own page cache. YS CACHE does not serve or store pages while it is active.', 'ys-cache' ),
            self::CACHE_PLUGINS[ $blocking ] ?? $blocking
        );
    }

    /** 內容或外觀改變，清除全站（開啟「自動清除」時）。$reason 是記下的原因（YSCacheClears）。 */
    public function invalidateOnChange( string $reason = '' ): void {
        $settings = self::knownSettings();
        if ( $settings === null ) {
            self::invalidateUnread( $reason );
            return;
        }
        if ( empty( $settings['auto_purge'] ) ) {
            return;
        }
        // Clear the lower layer first so a refilled origin cannot reuse older HTML.
        if ( ( self::usesLocalHtml( $settings ) || self::delegatesHtml( $settings ) || self::usesLiteSpeed( $settings ) || self::hasEdgeHtml( $settings ) ) &&
            ! YSCacheSettingsRepo::invalidate( $reason ) ) {
            self::owe();
            return;
        }
        YSCacheEnhancePurge::onContentChange( $settings );
    }

    /**
     * 內容改變，卻讀不到設定：不知道有哪些層要清。自己的頁面用不到設定，現在就全部清掉，舊內容不會繼續送到到期；伺服器與 CDN 等讀得到時再清。
     */
    public static function invalidateUnread( string $reason ): void {
        YSCacheSettingsRepo::invalidate( $reason );
        self::owe();
    }

    /** 現在清不了，之後再清一次整站。is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的 YSCacheEnhancePurge。 */
    private static function owe(): void {
        if ( is_callable( [ YSCacheEnhancePurge::class, 'owe' ] ) ) {
            YSCacheEnhancePurge::owe();
        }
    }

    /**
     * 立即清除這些頁面：本機快取同步清除（同時通知預載重新產生），CDN 與主機層照舊排入背景佇列，接著立即寫入預載佇列。
     * $content 為 true 表示包含庫存以外的內容變更：YS CLOUD 只能整站清除，Weglot、ConveyThis 的翻譯頁網址換算不出來，這時改清全站。
     * 讀不到設定時也改清全站：不知道「永遠清除」的清單。
     * 回傳 false 表示沒有逐頁清除（關閉自動清除，或已改清全站）：YSCacheInvalidation 不再計算上一篇／下一篇。
     */
    public function invalidateStockOnChange( array $urls, bool $content = false ): bool {
        $settings = self::knownSettings();
        if ( $settings === null ) {
            self::invalidateUnread( 'unreadable' );
            return false;
        }
        if ( empty( $settings['auto_purge'] ) ) {
            return false;
        }
        if ( $content && self::purgesWholeSite( $settings ) ) {
            $this->invalidateOnChange( 'content' );
            return false;
        }
        $aliases = (array) ( $settings['providers']['alias_hosts'] ?? [] );
        $languages = YSCacheIntegrations::languageHosts();
        $urls = array_values( array_filter( (array) apply_filters( 'ys_cache_stock_purge_urls', $urls ), 'is_string' ) );
        $targets = [];
        $paths = [];
        $languagePaths = [];
        foreach ( self::translatedPurgeUrls( $urls ) as $url ) {
            $target = self::pagePurgeTarget( $url, $aliases );
            if ( $target !== null ) {
                $targets[ $target['url'] ] = true;
                $paths[ $target['path'] ] = true;
            } elseif ( $languages !== [] && ( $language = self::pagePurgeTarget( $url, $languages, true ) ) !== null ) {
                // 語言網域（TranslatePress Multiple Domains）的頁面只在關閉提前快取時由 WordPress 內的本機快取送出，本機快取以路徑分群：
                // 清除這個路徑群組；不送 CDN（語言網域不一定在同一個 CDN 區域），也不排進預載（預載只請求網站本身的網域）。
                $languagePaths[ $language['path'] ] = true;
            }
        }
        // 分頁前綴不是 page（網站自訂，或 TranslatePress SEO Pack 翻譯成 /de/seite/2/）時，分頁副本的清除群組是 …/seite，
        // 不在原網址底下，所以本機另外清除這些群組（只清本機，不送 CDN）。這些路徑大多沒有頁面（只有一頁的彙整、單篇內容），
        // 不排進預載。
        $extras = array_diff( [ ...YSCacheIntegrations::paginationGroupPaths( $urls ), ...array_keys( $languagePaths ) ], array_keys( $paths ) );
        if ( $paths === [] && $extras === [] ) {
            return true;
        }
        if ( self::usesLocalHtml( $settings ) ) {
            // 早期儲存區清除失敗時 YSCacheEarly 會卸下 drop-in，背景工作的 purgeStockPages() 便會再清一次本機頁面。
            foreach ( array_keys( $paths ) as $path ) {
                YSCacheSettingsRepo::invalidatePage( $path );
            }
            foreach ( $extras as $path ) {
                YSCacheSettingsRepo::invalidatePage( $path, false );
            }
        }
        YSCacheEnhancePurge::onStockChange( $settings, array_keys( $targets ) );
        if ( self::usesLocalHtml( $settings ) ) {
            // 預載佇列現在就寫入，不等 PHP 的 shutdown 函式：YSCacheInvalidation 接著在同一個 shutdown 查上一篇／下一篇，遇到攔不到的
            // 致命錯誤（記憶體用盡、執行時間上限）時，之後的 shutdown 函式都不會執行，已清除的頁面就不會預載。checkpoint() 留著這些路徑，
            // 之後清除的前後篇寫入時仍排在它們後面。排在 CDN 與主機層的佇列之後：它要讀寫整份佇列檔（最多 4 MB），是這裡最耗記憶體的
            // 一步，在這裡用盡記憶體時，這些頁面在 CDN 與主機層的清除已經排入，只少了預載。
            YSCachePreload::checkpoint();
        }
        return true;
    }

    /** Called by the background worker. Keep inventory purges limited to known pages. */
    public static function purgeStockPages( array $urls, array $providers ): array {
        $settings = self::settings();
        $targets = [];
        $paths = [];
        foreach ( $urls as $url ) {
            $target = self::pagePurgeTarget( $url );
            if ( $target !== null ) {
                $targets[ $target['url'] ] = true;
                $paths[ $target['path'] ] = true;
            }
        }
        if ( $targets === [] ) {
            return [];
        }

        $results = [];
        if ( self::usesLocalHtml( $settings ) || self::usesLiteSpeed( $settings ) || self::usesNginx( $settings ) || self::hasEdgeHtml( $settings ) ) {
            // 早期快取的頁面已在變更當下由 invalidateStockOnChange() 同步清除；再清一次只會丟掉預載剛補上的頁面。
            // 看不出 HTTPS 的命令列或純 http 的 WP-Cron（網站位址是 http、由代理提供 https）以 possible() 判斷：drop-in 仍屬於這個網站就不再清。
            foreach ( YSCacheEarly::activeOnSite( $settings ) || YSCacheEarly::possible( $settings ) ? [] : array_keys( $paths ) as $path ) {
                if ( ! YSCacheSettingsRepo::invalidatePage( $path ) ) {
                    return [ self::pagePurgeResult( 'YS CACHE', 'error', __( 'The page cache generation could not be updated.', 'ys-cache' ) ) + [ 'retryable' => true ] ];
                }
            }
            $results[] = self::pagePurgeResult( 'YS CACHE', 'ok', __( 'Inventory page cache generations updated.', 'ys-cache' ) );
        }
        if ( self::cloudMayKeepPages( $settings ) ) {
            $delegated = self::delegatesToCloud( $settings );
            $state = $delegated ? true : YSCacheEnhanceIntegration::status( $providers )['enabled'];
            if ( $state === true ) {
                $results[] = self::pagePurgeResult( 'YS CLOUD', 'skipped', __( 'YS CLOUD supports site-wide clearing only. Inventory changes use page-level clearing.', 'ys-cache' ) );
                if ( $delegated ) {
                    return $results;
                }
            }
            if ( $state === null ) {
                $results[] = self::pagePurgeResult( 'YS CLOUD', 'error', __( 'Unable to verify the YS CLOUD origin cache status. CDN purge was paused.', 'ys-cache' ) ) + [ 'retryable' => true ];
                return $results;
            }
        }
        return array_merge( $results, YSCacheProviders::purge( $providers, 'urls', array_keys( $targets ) ) );
    }

    private static function translatedPurgeUrls( array $urls ): array {
        $translated = $urls;
        foreach ( YSCacheIntegrations::translatedUrls( $urls ) as $variants ) {
            array_push( $translated, ...$variants );
        }
        return $translated;
    }

    public function captureGeneration(): void {
        $settings = self::settings();
        $early = YSCacheEarly::active( $settings );
        if ( $early ) {
            // 只有乾淨請求（無 session 或狀態 cookie；查詢字串只剩另外快取的參數）的渲染可以寫入早期快取。
            // 這時 WordPress 已替 $_SERVER、$_GET 與 $_COOKIE 加上魔術引號：去掉後才是瀏覽器送來的值，參數值含 \ ' " 時鍵才正確。
            // 外掛在 init 才寫進 $_COOKIE 的 cookie（例如 Simple Membership 替新訪客產生的 swpm_session）不是訪客帶來的，不算（sentCookies()）。
            $cookies = YSCacheEarlyRequest::sentCookies( wp_unslash( $_COOKIE ), (string) wp_unslash( $_SERVER['HTTP_COOKIE'] ?? '' ), YSCacheEarly::config( $settings ) );
            $request = YSCacheEarlyRequest::writerPath( YSCacheEarlyRequest::visitorServer( wp_unslash( $_SERVER ) ), $cookies, YSCacheEarly::config( $settings ), self::viewedCookies() );
            // PHP 實際交給應用程式的參數必須與快取鍵相同（max_input_vars 等上限會讓 PHP 漏掉參數，頁面就不是這個鍵的內容）。
            if ( $request !== null && ! YSCacheEarlyRequest::queryMatches( (string) ( $request['query'] ?? '' ), (array) wp_unslash( $_GET ) ) ) {
                $request = null;
            }
            // YS CART 列在外掛清單、這次請求卻沒有載入（逐頁停用外掛的工具、相容性檢查）：YS CART 參數的網址無法確認，永遠不會寫入，
            // 所以不當成寫入候選（不移除 Referer，也不停用 PixelYourSite 的 session）。YS CART 沒有列在清單時，這些名稱只有管理員
            // 自行加入才會在快取鍵裡，與其他設定的參數相同。
            if ( $request !== null && ! defined( 'YS_ECOMMERCE_VERSION' ) && YSCacheEarly::ysCartActive() ) {
                $names = array_map( static fn ( string $pair ): string => explode( '=', $pair, 2 )[0], array_filter( explode( '&', (string) ( $request['query'] ?? '' ) ) ) );
                if ( array_intersect( $names, YSCacheEarlyRequest::YS_CART_QUERY_KEYS ) !== [] ) {
                    $request = null;
                }
            }
            // 帶預載標頭卻沒有有效簽章的請求可以跳過讀取器，但不能覆寫共用快取。
            $forged = isset( $_SERVER[ YSCacheEarlyRequest::PRELOAD_HEADER ] ) && ! YSCachePreload::isPreloadRequest();
            $snapshot = ( $request === null || $forged || is_user_logged_in() ) ? null
                : YSCacheEarlyStore::snapshot( YSCacheEarly::directory(), $request['path'], (string) ( $request['query'] ?? '' ) );
            if ( $snapshot !== null ) {
                $this->earlyRequest = $request;
                $this->earlySnapshot = $snapshot;
                // 渲染開始時的安全政策：標頭由這份政策產生，讀取器據此判斷項目是否仍適用。
                $this->earlyPolicy = YSCacheEarly::policyDigest();
                // 這次渲染會給所有訪客共用：不讓 PixelYourSite 建立 PHP session（命中時本來就不會執行 PHP，行為一致）。
                // 用自己的回呼：wp 階段撤掉時不會連帶移除預載或其他外掛加上的 __return_true。
                self::startSharedRender( $settings );
            }
            // 空購物車的迷你購物車片段（WooCommerce 在 template_redirect 處理 wc-ajax）：回應給所有空購物車的訪客共用，
            // 同樣不讓 PixelYourSite 開 session（它在 wp 開）。購物車是否真的是空的，等 WooCommerce 載入購物車後再確認。
            $fragments = $request === null && ! $forged && ! is_user_logged_in()
                ? YSCacheEarlyRequest::fragmentsWriterPath( YSCacheEarlyRequest::visitorServer( wp_unslash( $_SERVER ) ), $cookies, YSCacheEarly::config( $settings ), self::viewedCookies() )
                : null;
            // 與頁面相同的請求層排除（earlyEligible()）：首頁列在排除路徑、依訪客所在地計價或換幣別的商店、站方以
            // ys_cache_allow_request 否決的請求、WooCommerce「即將推出」模式、外掛讓未登入訪客各有自己的 nonce、另一個快取外掛仍在作用。
            // 片段的小計、幣別與 nonce 跟頁面一樣會因訪客而不同。請求內容不是 cart-fragments.js 的形狀時也不寫入（fragmentsBodyAllowed()）。
            if ( $fragments !== null && ( ! self::fragmentsBodyAllowed() || self::excludedPath( $settings, (string) $fragments['path'] ) ||
                self::variesByLocation() || ! apply_filters( 'ys_cache_allow_request', true, (string) $fragments['path'] ) || self::comingSoon() ||
                YSCacheIntegrations::nonceVariant() === null || self::blockingCache( $settings ) !== '' ) ) {
                $fragments = null;
            }
            $fragmentsSnapshot = $fragments === null ? null : YSCacheEarlyStore::snapshot( YSCacheEarly::directory(), $fragments['path'] );
            if ( $fragmentsSnapshot !== null ) {
                $this->fragmentsRequest = $fragments;
                $this->fragmentsSnapshot = $fragmentsSnapshot;
                $this->earlyPolicy = YSCacheEarly::policyDigest();
                // 與頁面寫入端相同（captureEarly()）：共用的回應不帶觸發者的 Referer。wp_get_referer() 先讀 _wp_http_referer，
                // 外掛可能把它印成片段裡的「繼續購物」連結。WooCommerce 在 template_redirect 才處理 wc-ajax，這裡拿掉來得及。
                unset( $_SERVER['HTTP_REFERER'], $_REQUEST['_wp_http_referer'], $_POST['_wp_http_referer'], $_GET['_wp_http_referer'] );
                self::startSharedRender( $settings );
                add_action( 'wc_ajax_get_refreshed_fragments', [ $this, 'captureFragments' ], 0, 0 );
            }
        }
        // 這時已經知道不會寫入的請求：REST API（在 parse_request 優先序 10 回應，不會到 wp 階段），以及提前快取不寫入、也不由 WordPress 內的快取
        // 寫入（公開表單頁）的。
        if ( ! empty( $GLOBALS['wp']->query_vars['rest_route'] ) ||
            ( $early && $this->earlyRequest === null && $this->fragmentsRequest === null && ! self::publicFormPath( $settings ) ) ) {
            self::endSharedRender();
        }
        // 早期快取的另外快取參數（例如 ?product=）與路徑共用群組世代，同樣要記下渲染開始時的世代。
        if ( in_array( $_SERVER['REQUEST_METHOD'] ?? '', [ 'GET', 'HEAD' ], true ) && ( empty( $_SERVER['QUERY_STRING'] ) || $this->earlyRequest !== null ) ) {
            // A render that began before a save can never repopulate the new generation.
            if ( self::delegatesToCloud( $settings ) ) {
                $this->requestGeneration = YSCacheSettingsRepo::generation();
            } elseif ( self::usesLocalHtml( $settings ) || self::usesLiteSpeed( $settings ) || self::usesNginx( $settings ) || self::hasEdgeHtml( $settings ) ) {
                // 搜尋結果不屬於路徑的群組（YSCacheEarlyStore::generations()）：渲染期間清除首頁不影響它。
                if ( $this->cachedSearch( $settings ) ) {
                    $this->requestGeneration = YSCacheSettingsRepo::generation();
                } else {
                    $this->requestPageGenerations = YSCacheSettingsRepo::pageGenerations( self::requestPath() );
                }
                // 這次渲染可能存進共用快取：記下它顯示了哪些內容。提前快取運作時只有它的寫入候選，其他請求不會寫入。
                if ( $_SERVER['REQUEST_METHOD'] === 'GET' && ( ! $early || $this->earlyRequest !== null ) && ! is_user_logged_in() &&
                    YSCacheTagIndex::wanted( $settings ) ) {
                    YSCacheTags::start();
                }
            }
        }
    }

    /**
     * 查詢物件已知、PixelYourSite 還沒開 session（它在 wp 優先序 10 開）時，先排除一定不會寫入的請求。這次渲染不再當成共用
     * 渲染：撤掉 parse_request 時加上的篩選器（startSharedRender()），也不拿掉舊版 PixelYourSite 開 session 的動作，它才記得到訪客的
     * 著陸頁與來源。
     * - WordPress 正規化後才找到內容的別名寫法（YSCacheAliases），以及不是 YS CART 會連結的參數形狀：不再是提前快取的候選，
     *   之後也不移除 Referer。
     * - 提前快取這時就能確定不寫入的請求（earlyRequestEligible()：購物車、結帳與帳戶頁、404、排除路徑、依訪客所在地計價的
     *   商店等）：仍是候選，寫入與否、回應標頭照舊由 earlyEligible() 與 protectPrivateResponse() 決定。公開表單頁改由
     *   WordPress 內的快取判斷（inlineWriterCandidate()）。
     * Polylang 在 wp 優先序 10 替首頁關掉快取，也要在它之前處理（sharePolylangHome()）。
     */
    public function reviewSharedRender(): void {
        $this->sharedRenderReviewed = true;
        if ( $this->earlyRequest !== null && ! $this->sharedRenderAllowed() ) {
            $this->earlyRequest = null;
            $this->earlySnapshot = null;
            self::endSharedRender();
        } elseif ( $this->earlyRequest === null && YSCacheTags::recording() && YSCacheAliases::isAlias( YSCacheEarlyStore::canonicalPath( self::requestPath() ) ) ) {
            // 提前快取以外的快取照樣存別名寫法的網址，只是不記它的標籤：訪客可以任意製造，會佔掉排程每次清除的名額。
            $this->tagsRemembered = true;
        }
        $settings = self::settings();
        $early = $this->earlyRequest !== null && $this->earlyRequestEligible( $settings );
        if ( $this->earlyRequest !== null && ! $early ) {
            self::endSharedRender();
        }
        if ( $early ) {
            YSCacheIntegrations::sharePolylangHome();
        }
        // WordPress 內的快取（提前快取沒有作用：關閉、純 http 的請求、多站台、CDN 或伺服器快取 HTML；以及公開表單頁）寫入的渲染
        // 一樣給所有訪客共用。PixelYourSite 在 wp 優先序 10 呼叫 session_start()，PHP 隨之送出 no-store 與 Pragma: no-cache，
        // protectPrivateResponse() 就把每一頁當成私人回應（BYPASS），快取永遠是空的。與提前快取相同，請它不要開 session。
        $shared = $early || $this->fragmentsRequest !== null;
        if ( ! $shared && $this->inlineWriterCandidate( $settings ) ) {
            self::startSharedRender( $settings );
            $shared = true;
        }
        if ( $shared ) {
            self::skipLegacyPixelSession();
        } else {
            self::endSharedRender();
        }
    }

    /**
     * 這次渲染會由 WordPress 內的快取寫入或交給共用快取（不是提前快取）：在 wp 階段（PixelYourSite 開 session 之前）比對
     * serveOrCapture() 在渲染前就能確定的條件。不會寫入的請求照常讓 PixelYourSite 開 session，它才記得到訪客的著陸頁與來源。
     * - cachePath()：不帶查詢字串、沒有訪客 Cookie 的 GET 與 HEAD，不在排除路徑。
     * - 頁面類型與購物車、結帳頁（protectCartHeaders() 會送出 no-store）。
     * - 已經有 session（別的外掛在 wp 之前開的）、已經送出禁止快取的標頭（protectPrivateResponse() 會當成私人回應），或有寫入端
     *   不接受的標頭（Set-Cookie、Vary 等）。
     * - 有會寫入或送出的方式：本機 HTML（儲存區可用），或通過檢查的 YS CLOUD／Nginx、CDN、LiteSpeed（規則已驗證、不是語言網域、
     *   沒有依瀏覽器自動切換語言）。
     * - 語言與 nonce 不因訪客而不同。
     * 狀態碼與範本之後送出的標頭只有輸出時才知道，照樣由 serveOrCapture() 與寫入端判斷。
     */
    private function inlineWriterCandidate( array $settings ): bool {
        $early = YSCacheEarly::active( $settings ) || ( self::languageHostRequest() && YSCacheEarly::activeOnSite( $settings ) );
        $headers = headers_list();
        if ( ( $early && ! self::publicFormPath( $settings ) ) || self::standsAside( $settings ) ||
            is_user_logged_in() || is_404() || is_search() || is_feed() || is_preview() || is_trackback() || is_embed() || is_customize_preview() ||
            ( is_singular() && post_password_required() ) || self::isCartOrCheckout() ||
            ( function_exists( 'session_status' ) && session_status() === PHP_SESSION_ACTIVE ) ||
            self::privateHeaders( $headers ) || ! self::headersAllowCache( $headers ) ) {
            return false;
        }
        $localContactForm = false;
        if ( self::cachePath( $settings, $localContactForm ) === null ) {
            return false;
        }
        // 與 serveOrCapture() 相同的交付方式判斷（edgeHtml、liteSpeedHtml 的初始值見 protectPrivateResponse()）。
        $delegated = self::delegatesHtml( $settings );
        $liteSpeedHtml = self::usesLiteSpeed( $settings );
        $edgeHtml = ! $localContactForm && self::hasEdgeHtml( $settings ) && ! self::languageHostRequest();
        $externalLanguageSafe = ( $delegated || $edgeHtml || $liteSpeedHtml ) && ! self::languageHostRequest()
            && YSCacheIntegrations::allowsExternalHtml();
        $sharedSafe = $this->externalHold && $externalLanguageSafe;
        $fastcgi = $sharedSafe && $delegated && ( self::usesNginx( $settings )
            ? ! empty( $settings['providers']['nginx']['rules_verified'] ) && YSCacheNginx::configured()
            : ! empty( $settings['providers']['enhance']['rules_verified'] ) );
        $liteSpeed = ! $localContactForm && $liteSpeedHtml && $externalLanguageSafe && ! $delegated &&
            ! empty( $settings['providers']['litespeed']['rules_verified'] );
        $edgeHtml = $sharedSafe && $edgeHtml && ( ! $delegated || $fastcgi ) && ( ! $liteSpeedHtml || $liteSpeed );
        $local = self::usesLocalHtml( $settings );
        // 只交給其他共用快取層時，依請求的類型協商的頁面不會寫入（headersAllowCache() 的 $outside）。
        if ( $local ? YSCacheStorage::directory() === '' : ( ( ! $fastcgi && ! $edgeHtml && ! $liteSpeed ) || ! self::headersAllowCache( $headers, true ) ) ) {
            return false;
        }
        return YSCacheIntegrations::languageVariant() !== null && YSCacheIntegrations::nonceVariant() !== null;
    }

    /**
     * 電腦與手機共用一份（share_devices）時，存進 WordPress 內、伺服器或 CDN 快取的頁面沒有讀取器先替它掛上（templates/early-cache.php），從外掛
     * 載入起就當成電腦。這時只看得到請求本身；之後確定不寫入的，由 captureGeneration()、reviewSharedRender() 與 serveOrCapture() 恢復。
     */
    private static function expectSharedRender(): void {
        $settings = self::settings();
        if ( empty( $settings['enabled'] ) || empty( $settings['share_devices'] ) ) {
            return;
        }
        // 登入頁依裝置輸出 viewport；WPS Hide Login 這類外掛把它放在別的網址，看網址分不出來。
        add_action( 'login_init', [ self::class, 'endSharedRender' ], 0, 0 );
        $uri = self::plainRequest( $settings );
        if ( $uri !== null ) {
            YSCacheEarlyRequest::shareDevice( $uri );
        }
    }

    /**
     * 這次渲染會給所有訪客共用：不讓 PixelYourSite 開 session；電腦與手機共用一份（share_devices）時一律當成電腦，存下的內容才不會隨
     * 第一個訪客的裝置而變；訪客最近看過的商品不讓外掛看到，頁面才不會印出來。WooCommerce 與外掛在商品頁的 template_redirect 把目前的
     * 商品加進訪客的清單再送回去，所以商品頁的那一段放回原本的清單（showViewedOnProduct()），不然他的清單會只剩這一件。
     */
    private static function startSharedRender( array $settings ): void {
        add_filter( 'pys_skip_session', [ self::class, 'skipPixelSession' ], PHP_INT_MAX );
        if ( ! empty( $settings['share_devices'] ) ) {
            add_filter( 'wp_is_mobile', [ YSCacheEarlyRequest::class, 'sharedDevice' ], PHP_INT_MAX );
        }
        self::hideViewed();
        add_action( 'template_redirect', [ self::class, 'showViewedOnProduct' ], PHP_INT_MIN, 0 );
        add_action( 'template_redirect', [ self::class, 'hideViewed' ], PHP_INT_MAX, 0 );
    }

    /** 確定不會寫入的請求：恢復原狀，頁面照常依訪客的裝置、session 與看過的商品產生。 */
    public static function endSharedRender(): void {
        remove_filter( 'pys_skip_session', [ self::class, 'skipPixelSession' ], PHP_INT_MAX );
        remove_filter( 'wp_is_mobile', [ YSCacheEarlyRequest::class, 'sharedDevice' ], PHP_INT_MAX );
        remove_action( 'template_redirect', [ self::class, 'showViewedOnProduct' ], PHP_INT_MIN );
        remove_action( 'template_redirect', [ self::class, 'hideViewed' ], PHP_INT_MAX );
        self::showViewed();
        self::$viewed = self::$viewedLists = [];
    }

    /** 共用渲染期間拿掉的 cookie 名稱。更新外掛後的兩秒內，OPcache 可能還留著舊版的 YSCacheEarlyRequest，它沒有這份清單，也不接受這些訪客。 */
    private static function viewedCookies(): array {
        return defined( YSCacheEarlyRequest::class . '::VIEWED_COOKIES' ) ? YSCacheEarlyRequest::VIEWED_COOKIES : [];
    }

    /** 從 $_COOKIE 拿掉訪客最近看過的商品，並記下來：showViewed() 放回去，寫入前也確認頁面沒有從別的地方印出它（printsViewed()）。 */
    public static function hideViewed(): void {
        $names = array_flip( self::viewedCookies() );
        self::$viewed = array_intersect_key( $_COOKIE, $names ) + self::$viewed;
        self::$viewedLists = array_unique( array_filter( [ ...self::$viewedLists, ...array_values( self::$viewed ) ], 'is_string' ) );
        $_COOKIE = array_diff_key( $_COOKIE, $names );
    }

    /** template_redirect 開始：只有商品頁的外掛要讀清單，其他頁面從頭到尾都不放回去。 */
    public static function showViewedOnProduct(): void {
        if ( is_singular( 'product' ) ) {
            self::showViewed();
        }
    }

    /** 放回 hideViewed() 拿掉的 cookie。 */
    public static function showViewed(): void {
        $_COOKIE = self::$viewed + $_COOKIE;
    }

    /** 這次請求帶來的 cookie，加上共用渲染拿掉的清單。清單的鍵帶著空格：PHP 收到的 cookie 名稱沒有空格，不會蓋掉彼此。 */
    private static function requestCookies(): array {
        $cookies = $_COOKIE;
        foreach ( array_values( self::$viewedLists ) as $number => $list ) {
            $cookies[ 'viewed ' . $number ] = $list;
        }
        return $cookies;
    }

    /**
     * 頁面還是印出這位訪客看過的商品：外掛在清單拿掉之前就讀走了。一般的比對（printsRequestIdentity()）只認得 12 個字以上的值，兩三件商品
     * 的清單比較短，所以另外比：同樣的編號、同樣或相反的順序，中間隔著幾個字（NEXT_IN_LIST），不管外掛換成哪種寫法。
     * 只看過一件時是單獨的商品編號，頁面上到處都有，比不出是誰的；印成一張張商品的清單，編號隔得太遠，也認不出來。
     */
    private static function printsViewed( string $html ): bool {
        foreach ( self::$viewedLists as $list ) {
            if ( preg_match( '~\A\d++(?:\D\d++)++\z~', $list ) !== 1 ) {
                continue;
            }
            // WooCommerce 最多記 15 件。更長的清單只比前 16 件：整份印出來時，前 16 件一定也在。
            $ids = array_slice( (array) preg_split( '~\D~', $list, 17 ), 0, 16 );
            foreach ( $ids as $id ) {
                if ( ! str_contains( $html, $id ) ) {
                    continue 2;
                }
            }
            if ( self::printsInOrder( $html, $ids ) || self::printsInOrder( $html, array_reverse( $ids ) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 這些編號照順序印在一起。編號不組進正則表達式：每位訪客的清單都不同，而 PHP 的每個行程保留最近 4,096 個編譯過的表達式，清單有 15 件時
     * 每個行程會多佔約 90 MB（不算在 memory_limit 裡）。
     * 清單是訪客送來的，可以刻意排得讓頁面上的每個數字都比到底：比了 VIEWED_CHECKS 次還沒有結果，就當作印出來了，這一頁不存。
     */
    private static function printsInOrder( string $html, array $ids ): bool {
        $first = (string) array_shift( $ids );
        $checks = 0;
        for ( $start = strpos( $html, $first ); $start !== false; $start = strpos( $html, $first, $start + 1 ) ) {
            if ( ++$checks > self::VIEWED_CHECKS ) {
                return true;
            }
            // 前面緊接著數字：是更長的編號的後半段，除非那個數字屬於跳脫（%22、\u0022）。
            if ( $start > 0 && ctype_digit( $html[ $start - 1 ] ) &&
                preg_match( '~(?:%(?:25)*(?:\d[\dA-F]|[A-F]\d)|\\\\u[\dA-F]{4})\z~i', substr( $html, max( 0, $start - 12 ), min( 12, $start ) ) ) !== 1 ) {
                continue;
            }
            $end = $start + strlen( $first );
            foreach ( $ids as $id ) {
                ++$checks;
                if ( preg_match( self::NEXT_IN_LIST, $html, $next, 0, $end ) !== 1 || $next[1] !== $id ) {
                    continue 2;
                }
                $end += strlen( $next[0] );
            }
            return true;
        }
        return false;
    }

    /** pys_skip_session 篩選器：共用渲染不讓 PixelYourSite 建立 PHP session。 */
    public static function skipPixelSession(): bool {
        return true;
    }

    /**
     * 舊版 PixelYourSite（例如免費版 11.2.0.7）不讀 pys_skip_session：共用渲染直接拿掉它在 wp 優先序 10 開 session 的
     * 動作（controllSessionStart()），效果與篩選器相同。在 wp 優先序 0 呼叫，WordPress 這一輪就不會執行它。讀得到篩選器的版本
     * （有 shouldSkipSession()）照常由篩選器處理。
     */
    private static function skipLegacyPixelSession(): void {
        if ( ! function_exists( 'PixelYourSite\\PYS' ) ) {
            return;
        }
        $pixel = \PixelYourSite\PYS();
        if ( is_object( $pixel ) && ! method_exists( $pixel, 'shouldSkipSession' ) ) {
            remove_action( 'wp', [ $pixel, 'controllSessionStart' ], 10 );
        }
    }

    /**
     * wc_ajax_get_refreshed_fragments 動作（WooCommerce 的處理函式之前）：購物車是空的時，把 WooCommerce 送出的 JSON 存成共用的
     * 迷你購物車片段（讀取器之後在 WordPress 載入前送出）。規則與頁面寫入端相同，而且對片段解碼後的 HTML 檢查（JSON 跳脫會把 HTML
     * 裡的值變成另一種寫法）：購物車有商品、渲染讀了這位訪客的 PHP session、回應設定了狀態 cookie（購物車、WooCommerce 工作階段、
     * 排除清單或 ys_cache_personal_response_cookies 登記的名稱）、回應新發的 cookie 值印在片段裡、印出這次請求帶來的訪客身分、
     * 片段帶著訪客資料（shareableHtml()）、回應的 Vary 表示依請求而變，或站方以 ys_cache_allow_html 否決時不寫入。
     * 壽命與首頁相同：套用壽命的路徑規則與 nonce 有效期的上限（YSCacheEarly::ttl()）。
     */
    public function captureFragments(): void {
        $cart = $this->fragmentsRequest !== null && function_exists( 'WC' ) ? ( WC()->cart ?? null ) : null;
        if ( ! is_object( $cart ) || ! is_callable( [ $cart, 'is_empty' ] ) || ! $cart->is_empty() ) {
            self::endSharedRender();
            return;
        }
        $settings = self::settings();
        ob_start( function ( string $json, int $phase ) use ( $settings ): string {
            if ( ( $phase & PHP_OUTPUT_HANDLER_FINAL ) && ! ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) ) {
                try {
                    $this->storeFragments( $json, $settings );
                } catch ( \Throwable $failure ) {
                    self::logFailure( $failure );
                }
            }
            return $json;
        } );
    }

    /** WooCommerce 送出的片段 JSON 可以共用時寫入儲存區（規則見 captureFragments()）。 */
    private function storeFragments( string $json, array $settings ): void {
        $html = self::fragmentsHtml( $json );
        // 原始 JSON 與解碼後的 HTML 一起比對：值可能以任一種寫法出現。
        $content = $json . "\n" . $html;
        $ttl = YSCacheEarly::ttl( $settings, (string) $this->fragmentsRequest['path'], $content );
        $status = http_response_code();
        // 外掛在 parse_request 之後才讓未登入訪客各有自己的 nonce（例如在 wp 或片段回呼裡登記 nonce_user_logged_out）：輸出時再確認一次。
        if ( $html === null || $ttl <= 0 || headers_sent() || ( $status !== false && $status !== 200 ) || self::readVisitorSession() ||
            YSCacheIntegrations::nonceVariant() === null ||
            ! self::fragmentsVaryAllowed( headers_list() ) || self::fragmentsStateCookie( $settings, $content ) ||
            YSCacheIntegrations::printsRequestIdentity( $content, self::requestCookies(), $_SERVER, isset( $_SESSION ) && is_array( $_SESSION ) ? $_SESSION : [] ) ||
            self::printsViewed( $content ) ||
            ! YSCacheIntegrations::shareableHtml( $html ) || ! apply_filters( 'ys_cache_allow_html', true, $html ) ) {
            return;
        }
        // 共用副本只存內容類型（WooCommerce 送出 nosniff 時一併保留）；其他標頭由讀取器自己加上。
        $headers = [ 'Content-Type: application/json; charset=UTF-8' ];
        foreach ( headers_list() as $header ) {
            if ( preg_match( '~\AX-Content-Type-Options\s*:\s*nosniff\s*\z~i', $header ) === 1 ) {
                $headers[] = 'X-Content-Type-Options: nosniff';
                break;
            }
        }
        YSCacheEarlyStore::write( YSCacheEarly::directory(), YSCacheEarly::host(), (string) $this->fragmentsRequest['path'], (array) $this->fragmentsSnapshot,
            $headers, $json, $ttl, (string) $this->fragmentsRequest['variant'],
            $this->earlyPolicy, isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : null, YSCacheEarlyStore::FRAGMENTS_QUERY );
    }

    /**
     * 寫入端的檢查在輸出緩衝的回呼裡執行，會呼叫站方的篩選器（ys_cache_allow_html 等）與其他外掛的函式。它們丟出的例外若離開回呼，
     * 訪客會收到空白或不完整的頁面，之後的 shutdown 工作（例如 WooCommerce 儲存工作階段）也不執行：所以只記到 PHP 錯誤紀錄，
     * 回應照常送出、這次不寫入。
     */
    private static function logFailure( \Throwable $failure ): void {
        error_log( sprintf( 'YS CACHE: this response was not cached because a check failed: %s: %s in %s:%d', get_class( $failure ), $failure->getMessage(), $failure->getFile(), $failure->getLine() ) );
    }

    /**
     * 迷你購物車片段 JSON 裡的文字（各片段的 HTML、cart_hash 與鍵名）串成一段，給頁面的 HTML 檢查使用。
     * 不是 WooCommerce 的片段回應（不是 JSON，例如 PHP 警告印在前面，或沒有 fragments 物件）時回傳 null，不寫入。
     */
    private static function fragmentsHtml( string $json ): ?string {
        $data = json_decode( $json, true );
        if ( ! is_array( $data ) || ! is_array( $data['fragments'] ?? null ) ) {
            return null;
        }
        $parts = [];
        $collect = static function ( array $items ) use ( &$collect, &$parts ): void {
            foreach ( $items as $key => $value ) {
                if ( is_string( $key ) ) {
                    $parts[] = $key;
                }
                if ( is_array( $value ) ) {
                    $collect( $value );
                } elseif ( is_scalar( $value ) && ! is_bool( $value ) ) {
                    $parts[] = (string) $value;
                }
            }
        };
        $collect( $data );
        return implode( "\n", $parts );
    }

    /**
     * 片段回應的 Vary 只能是 accept-encoding 或 origin（讀取器只送給同網站或不帶 Origin 的請求，兩者回應相同）。
     * 其他值表示外掛依請求改變了回應（例如 Vary: Accept-Language），與頁面寫入端（headersAllowCache()）一樣不寫入。
     */
    private static function fragmentsVaryAllowed( array $headers ): bool {
        foreach ( $headers as $header ) {
            [ $name, $value ] = array_pad( explode( ':', (string) $header, 2 ), 2, '' );
            if ( strtolower( trim( $name ) ) === 'vary' &&
                array_diff( preg_split( '/\s*,\s*/', strtolower( trim( $value ) ) ), [ 'accept-encoding', 'origin' ] ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * 迷你購物車片段的請求內容是 cart-fragments.js 送出的形狀：沒有內容，或只有 time=<數字>。其他參數（例如 _wp_http_referer）
     * 可能被外掛印進片段：這樣的請求照常由 WordPress 即時回應（讀取器有快取時照常送出快取），只是不寫入共用快取。
     */
    private static function fragmentsBodyAllowed(): bool {
        if ( ! empty( $_FILES ) ) {
            return false;
        }
        $post = $_POST;
        if ( $post !== [] && ( array_keys( $post ) !== [ 'time' ] || ! is_string( $post['time'] ) || preg_match( '~\A[0-9]{1,20}\z~', $post['time'] ) !== 1 ) ) {
            return false;
        }
        // 表單編碼以外的內容（例如 JSON）不會進 $_POST，直接看原始內容（讀取器已限制在 256 位元組內）。
        $body = (string) file_get_contents( 'php://input', false, null, 0, 300 );
        return $body === '' || preg_match( '~\Atime=[0-9]{1,20}\z~', $body ) === 1;
    }

    /** 路徑列在排除路徑：原始與解碼後都比對（提前快取的頁面與迷你購物車片段共用）。 */
    private static function excludedPath( array $settings, string $path ): bool {
        $excluded = (string) ( $settings['exclude_paths'] ?? '' );
        return $excluded !== '' && ( self::match( $excluded, $path, 'path', true ) || self::match( $excluded, rawurldecode( $path ), 'path', true ) );
    }

    /**
     * 迷你購物車片段的回應代表這次渲染已個人化：設定了狀態 cookie（購物車、WooCommerce 工作階段、排除清單或
     * ys_cache_personal_response_cookies 登記的名稱；刪除 cookie 不算），或新發的 cookie 值印在片段裡。
     * 頁面寫入端（earlyHeaders()）用同一套規則；片段另外把整個 WooCommerce 工作階段算進去（購物車是否為空都一樣）。
     */
    private static function fragmentsStateCookie( array $settings, string $json ): bool {
        $state = array_values( array_unique( [ ...self::earlyStateCookies( $settings, $json ), ...self::patternCookies( $settings, headers_list() ), ...YSCacheEarlyRequest::CART_COOKIES ] ) );
        return YSCacheIntegrations::shareableResponseHeaders( headers_list(), $json, $state ) === null;
    }

    /**
     * 只有 WordPress 才知道的兩項請求檢查（不看頁面內容）：網址不是別名寫法，YS CART 參數是它會連結的形狀。
     * 搜尋結果不靠路徑清除，不檢查別名：WooCommerce 的商品搜尋（?s=字詞&post_type=product）查到的是商店頁，網址卻是首頁。
     */
    private function sharedRenderAllowed(): bool {
        return $this->earlyRequest !== null &&
            ( $this->cachedSearch( self::settings() ) || ! YSCacheAliases::isAlias( (string) $this->earlyRequest['path'] ) )
            && YSCacheIntegrations::queryVariantAllowed( (string) ( $this->earlyRequest['query'] ?? '' ) );
    }

    public static function hasEdgeHtml( array $settings ): bool {
        foreach ( (array) ( $settings['providers']['cdn'] ?? [] ) as $layer ) {
            if ( ! is_array( $layer ) || empty( $layer['enabled'] ) || empty( $layer['html_cache_verified'] ) ||
                ! YSCacheProviders::scopeSupportsHtml( $layer ) ) {
                continue;
            }
            $hostname = $layer['hostname'] ?? '';
            if ( $hostname === '' || $hostname === strtolower( (string) ( self::siteBase()['host'] ?? '' ) ) ) {
                return true;
            }
        }
        return false;
    }

    /** @param string $reason 清除整站的原因（YSCacheClears）：按鈕與命令是 manual。 */
    public static function purge( string $scope, string $reason = 'manual' ): array {
        $known = self::knownSettings();
        $settings = $known ?? self::settings();
        $providers = $settings['providers'];
        $results = [];
        // OPcache（opcache）與物件快取（object）和頁面快取各自獨立：各有自己的按鈕與定期整理（YSCacheUpkeep），不清頁面；清除整站也不動它們。
        if ( in_array( $scope, [ 'local', 'all', 'enhance', 'litespeed', 'nginx', 'cdn' ], true ) ) {
            $nativeOwner = self::usesLiteSpeed( $settings );
            $delegated = $nativeOwner || self::delegatesHtml( $settings );
            $ok = $delegated && $scope === 'local' ? true : YSCacheSettingsRepo::invalidate( $reason );
            $results[] = [
                'layer'   => 'YS CACHE',
                'status'  => ! $ok ? 'error' : ( $delegated ? 'skipped' : 'ok' ),
                'message' => ! $ok ? __( 'The cache generation could not be updated.', 'ys-cache' ) :
                    ( $delegated ? __( 'The server integration manages HTML caching.', 'ys-cache' ) : __( 'HTML cache cleared.', 'ys-cache' ) ),
                'http'    => 0,
            ];
            if ( $known === null && $scope !== 'local' ) {
                return [ ...$results, self::unreadable() ];
            }
            if ( ! $ok ) {
                return $results;
            }
        }
        if ( $scope !== 'local' ) {
            $providerScope = $scope === 'cdn' && ( ! empty( $providers['enhance']['enabled'] ) || self::usesLiteSpeed( $settings ) || self::usesNginx( $settings ) ) ? 'all' : $scope;
            $results = array_merge( $results, YSCacheProviders::purge( $providers, $providerScope ) );
        }
        return $results;
    }

    /** @param bool $outer 也清除 YS CLOUD 與 CDN；false 只清網站自己的副本，不連外。 */
    public static function purgePage( string $url, bool $outer = true ): array {
        $known = self::knownSettings();
        // 讀不到設定時當成快取開著：自己的副本照樣清得掉。
        $settings = $known ?? ( [ 'enabled' => true ] + self::settings() );
        $providers = $settings['providers'];
        $target = self::pagePurgeTarget( $url, (array) ( $providers['alias_hosts'] ?? [] ) );
        // 語言網域（TranslatePress Multiple Domains）的頁面只在 WordPress 內的本機快取：清除它的路徑群組，不送 CDN。
        $languageOnly = false;
        if ( $target === null ) {
            $languages = YSCacheIntegrations::languageHosts();
            $target = $languages !== [] ? self::pagePurgeTarget( $url, $languages, true ) : null;
            $languageOnly = $target !== null;
        }
        if ( $target === null ) {
            return [ self::pagePurgeResult( 'YS CACHE', 'error', __( 'Enter a public page URL on this site without a query string or fragment.', 'ys-cache' ) ) ];
        }

        $local = self::usesLocalHtml( $settings );
        // 語言網域的路徑不排進預載：預載只請求網站本身的網域，那裡通常沒有這個路徑。但清除群組只看路徑，主網域同一路徑的副本
        // （語言首頁就是 /、沒有翻譯 slug 的分類）也會一起清掉：清除前主網域有這份副本時照樣排進預載補回。
        $preload = ! $languageOnly || self::earlyCopyExists( $target['path'] );
        $cleared = ( ! $local && ! self::hasEdgeHtml( $settings ) && ! self::usesLiteSpeed( $settings ) && ! self::usesNginx( $settings ) ) ||
            YSCacheSettingsRepo::invalidatePage( $target['path'], $preload );
        // 分頁前綴不是 page 時（網站自訂，或 TranslatePress SEO Pack 翻譯成 /de/seite/2/），分頁副本的群組不在這個網址底下：
        // 本機一併清除，不排入預載。語言網域的網址也一樣（TranslatePress 能算出它翻譯後的分頁）。
        if ( $cleared && $local ) {
            foreach ( YSCacheIntegrations::paginationGroupPaths( [ $target['url'] ] ) as $path ) {
                YSCacheSettingsRepo::invalidatePage( $path, false );
            }
        }
        $results = [ self::pagePurgeResult( 'YS CACHE', $cleared ? ( $local ? 'ok' : 'skipped' ) : 'error', $cleared
            ? ( $local ? __( 'This page’s HTML cache was cleared.', 'ys-cache' ) : __( 'The local HTML cache is disabled.', 'ys-cache' ) )
            : __( 'The page cache generation could not be updated.', 'ys-cache' ) ) ];
        if ( $languageOnly || ! $outer ) {
            return $results;
        }
        if ( $known === null ) {
            return [ ...$results, self::unreadable() ];
        }
        if ( ! $cleared ) {
            return $results;
        }

        if ( self::cloudMayKeepPages( $settings ) ) {
            $state = self::delegatesToCloud( $settings ) ? true : YSCacheEnhanceIntegration::status( $providers )['enabled'];
            if ( $state !== false ) {
                $results[] = self::pagePurgeResult( 'YS CLOUD', 'error', $state === true
                    ? __( 'YS CLOUD uses entire-site purges. Use Purge entire site.', 'ys-cache' )
                    : __( 'Unable to verify the YS CLOUD origin cache status. CDN purge was paused.', 'ys-cache' ) );
                return $results;
            }
        }

        return array_merge( $results, YSCacheProviders::purge( $providers, 'urls', [ $target['url'] ] ) );
    }

    /** 提前快取裡有網站本身的網域這個路徑（桌機或手機）的有效副本（語言網域存成 http:// 時，這次請求的 host() 是空字串）。 */
    private static function earlyCopyExists( string $path ): bool {
        $directory = YSCacheEarly::directory();
        $host = YSCacheEarly::storeHost();
        return $directory !== '' && $host !== '' && YSCacheEarlyStore::validRequestPath( $path )
            && ( YSCacheEarlyStore::cached( $directory, $host, $path, 'd' ) || YSCacheEarlyStore::cached( $directory, $host, $path, 'm' ) );
    }

    private static function pagePurgeResult( string $layer, string $status, string $message ): array {
        return compact( 'layer', 'status', 'message' ) + [ 'http' => 0 ];
    }

    /** 讀不到設定時的清除結果多這一行：自己的頁面清了，伺服器與 CDN 還沒有。 */
    private static function unreadable(): array {
        return self::pagePurgeResult( 'YS CACHE', 'error', __( 'The YS CACHE settings could not be read from the database. Try again in a moment.', 'ys-cache' ) );
    }

    /**
     * 網站的 scheme、主機與路徑：主機與路徑取自 home 選項（get_option()，不經 home_url 篩選器；WP_HOME 與 option_home 篩選器照常生效），
     * scheme 與 home_url() 相同（HTTPS 請求一律是 https）。
     * TranslatePress 依這次請求的語言改寫 home_url()（非預設語言、或預設語言也加子目錄時加上語言前綴；Multiple Domains 換成
     * 語言網域），以它為基準時，清除會丟掉其他語言的網址，drop-in 也會隨網域改寫。語言網域的請求（含它觸發的 WP-Cron）裡
     * home_url() 的 scheme 是語言網域的（可能存成 http://），所以只在 home_url() 是網站本身的主機時沿用它的 scheme。
     */
    private static function siteBase(): array {
        $request = wp_parse_url( home_url( '/' ) );
        $home = function_exists( 'get_option' ) ? (string) get_option( 'home', '' ) : '';
        $site = $home !== '' ? wp_parse_url( rtrim( $home, '/' ) . '/' ) : $request;
        if ( ! is_array( $site ) ) {
            return [];
        }
        if ( is_array( $request ) && isset( $request['scheme'], $request['host'], $site['host'] ) && strcasecmp( $request['host'], $site['host'] ) === 0 ) {
            $site['scheme'] = $request['scheme'];
        }
        return $site;
    }

    /**
     * 本站頁面的網址，寫成網站本身的樣子（設定的網域別名、:443 換成網站的主機；語言網域照舊）；不是本站的頁面時是 null。
     * 其他外掛給的網址由此判斷（YSCacheInvalidation::givenUrls()）。讀不到設定就不知道有哪些網域別名：網址照舊，請求結束時再判斷
     * （invalidateStockOnChange()，那時還是讀不到就清全站）。
     */
    public static function ownAddress( string $url ): ?string {
        $target = self::pagePurgeTarget( $url, (array) ( self::settings()['providers']['alias_hosts'] ?? [] ) );
        if ( $target !== null ) {
            return $target['url'];
        }
        if ( ! self::readable() ) {
            return $url;
        }
        $languages = YSCacheIntegrations::languageHosts();
        return $languages !== [] && self::pagePurgeTarget( $url, $languages, true ) !== null ? $url : null;
    }

    /**
     * $anyPort：語言網域（WordPress 內的本機快取以路徑分群，不分主機與連接埠）不必與網站的協定與連接埠相同，
     * 例如 Multiple Domains 設成 https://de.example.com:8443 或 http://de.example.com:8080。
     */
    private static function pagePurgeTarget( string $url, array $aliases = [], bool $anyPort = false ): ?array {
        $url = trim( $url );
        if ( strlen( $url ) > 2300 || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
            return null;
        }
        $site = self::siteBase();
        $target = wp_parse_url( $url );
        // 命令列沒有 HTTPS 時，TranslatePress 產生的網址是 http://（連接埠與網站相同）：當成網站本身的 https 網址。
        if ( is_array( $target ) && ( $site['scheme'] ?? '' ) === 'https' && strtolower( (string) ( $target['scheme'] ?? '' ) ) === 'http' &&
            ( $target['port'] ?? null ) === ( $site['port'] ?? null ) ) {
            $target['scheme'] = 'https';
        }
        // 反方向：網站位址是 http、網頁由代理提供 https 時，沒有 HTTPS 的命令列或 WP-Cron 處理網頁請求記下的 https 網址
        // （背景清除佇列）。同一個主機、都沒有指定連接埠時是網站本身的網址：以 https 清除，CDN 上的副本才清得到。
        if ( is_array( $target ) && ( $site['scheme'] ?? '' ) === 'http' && strtolower( (string) ( $target['scheme'] ?? '' ) ) === 'https' &&
            ! isset( $site['port'] ) && ! isset( $target['port'] ) && isset( $site['host'], $target['host'] ) && strcasecmp( $site['host'], $target['host'] ) === 0 ) {
            $site['scheme'] = 'https';
        }
        $languageHost = $anyPort && isset( $site['host'], $target['host'] ) && strcasecmp( $site['host'], $target['host'] ) !== 0;
        if ( ! isset( $site['scheme'], $site['host'], $target['scheme'], $target['host'] ) ||
            ! in_array( $site['scheme'], [ 'http', 'https' ], true ) || ! in_array( strtolower( $target['scheme'] ), [ 'http', 'https' ], true ) ||
            ( $site['scheme'] !== strtolower( $target['scheme'] ) && ! $languageHost ) ||
            ( strcasecmp( $site['host'], $target['host'] ) !== 0 && ! in_array( strtolower( $target['host'] ), $aliases, true ) ) ||
            count( array_intersect( [ 'user', 'pass', 'query', 'fragment' ], array_keys( $target ) ) ) ) {
            return null;
        }

        $defaultPort = $site['scheme'] === 'https' ? 443 : 80;
        $path = $target['path'] ?? '/';
        $decoded = rawurldecode( $path );
        $sitePath = rtrim( rawurldecode( $site['path'] ?? '/' ), '/' );
        if ( ( ! $anyPort && ( $site['port'] ?? $defaultPort ) !== ( $target['port'] ?? $defaultPort ) ) ||
            strlen( $path ) > 2048 || ! str_starts_with( $path, '/' ) || str_contains( $path, '//' ) ||
            preg_match( '~%(?:2f|5c|25)|%(?![0-9a-f]{2})~i', $path ) ||
            preg_match( '~[\x00-\x20\x7f?#\\\\]|(?:^|/)\.{1,2}(?:/|$)~', $decoded ) ||
            ( $decoded !== $sitePath && ! str_starts_with( $decoded, $sitePath . '/' ) ) ) {
            return null;
        }

        $authority = $site['scheme'] . '://' . $site['host'];
        if ( isset( $site['port'] ) && $site['port'] !== $defaultPort ) {
            $authority .= ':' . $site['port'];
        }
        return [ 'url' => $authority . $path, 'path' => $path ];
    }

    public function holdExternalHtml(): void {
        $settings = self::settings();
        if ( ( ! self::delegatesHtml( $settings ) && ! self::hasEdgeHtml( $settings ) ) || headers_sent() ) {
            return;
        }
        $this->externalHold = ! array_filter( headers_list(), static fn ( string $header ): bool => stripos( $header, 'X-Accel-Expires:' ) === 0 );
        header( 'X-Accel-Expires: 0', true );
    }

    public function protectCartHeaders(): void {
        // 後台的文章列表也會查詢，查到的可能剛好是結帳頁。
        if ( headers_sent() || is_admin() ) {
            return;
        }
        $settings = self::settings();
        // 讀不到設定：外面可能有 CDN 或伺服器快取，當成有。帳戶、訂單完成之類的頁面平常由 protectPrivateResponse() 處理，它這時不知道有哪些層。
        $unread = ! self::readable();
        if ( ( ! $unread && ! self::usesLocalHtml( $settings ) && ! self::delegatesHtml( $settings ) &&
            ! self::hasEdgeHtml( $settings ) && ! self::usesLiteSpeed( $settings ) ) || ! ( self::isCartOrCheckout() || ( $unread && self::isAccount() ) ) ) {
            return;
        }
        self::sendPrivateNoStore();
        if ( $unread || self::usesLiteSpeed( $settings ) ) {
            YSCacheLiteSpeed::noCache();
        }
        // A vendor template can replace Cache-Control and exit before later WordPress hooks.
        // Reassert it at the first output flush without replacing an existing PHP header callback.
        ob_start( static function ( string $html ): string {
            self::sendPrivateNoStore();
            return $html;
        }, 8192 );
    }

    private static function isCartOrCheckout(): bool {
        if ( function_exists( 'WC' ) && ( is_cart() || is_checkout() ) ) {
            return true;
        }
        if ( ! defined( 'YS_ECOMMERCE_VERSION' ) ) {
            return false;
        }
        if ( get_query_var( 'ys_ec_checkout_partition', '' ) !== '' ) {
            return true;
        }
        $post = get_queried_object();
        if ( ! $post instanceof \WP_Post ) {
            return false;
        }
        foreach ( [ 'cart', 'checkout' ] as $page ) {
            if ( (int) $post->ID === (int) get_option( 'ys_ec_page_' . $page . '_id', 0 ) ||
                has_shortcode( $post->post_content, 'ys_ec_' . $page ) ) {
                return true;
            }
        }
        return false;
    }

    /** WooCommerce 的帳戶頁與它的端點，以及 YS CART 的會員、登入、訂單完成、訂單查詢等頁面。 */
    private static function isAccount(): bool {
        $post = get_queried_object();
        return ( function_exists( 'WC' ) && ( is_account_page() || is_wc_endpoint_url() ) ) || ( $post instanceof \WP_Post && YSCacheIntegrations::privatePost( $post ) );
    }

    private static function sendPrivateNoStore(): void {
        if ( ! headers_sent() ) {
            header( 'Cache-Control: private, no-cache, no-store, must-revalidate', true );
            header( 'X-Accel-Expires: 0', true );
        }
    }

    /** 主查詢是單篇且勾選了「不要快取這個頁面」（_ys_cache_never_cache = '1'）。 */
    public static function isNeverCachePost(): bool {
        if ( ! function_exists( 'get_post_meta' ) ) {
            return false;
        }
        $id = self::shownPostId();
        return $id > 0 && get_post_meta( $id, self::NEVER_CACHE_META, true ) === '1';
    }

    /**
     * 這次請求顯示的文章或頁面：單篇；設為「文章頁面」的頁面（is_home()，查詢對象是那個頁面，各分頁都算）；WooCommerce 的商店頁
     * （商品彙整，查詢對象是商品類型，用設定的商店頁）。這兩種頁面在編輯畫面一樣有「不要快取這個頁面」。其他彙整的查詢 ID
     * 是分類或作者，不是文章：回傳 0。
     */
    private static function shownPostId(): int {
        if ( function_exists( 'is_singular' ) && is_singular() ) {
            $id = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
            if ( $id <= 0 && function_exists( 'get_queried_object' ) ) {
                $object = get_queried_object();
                $id = $object instanceof \WP_Post ? (int) $object->ID : 0;
            }
            return $id;
        }
        if ( function_exists( 'is_home' ) && is_home() && function_exists( 'get_queried_object' ) ) {
            $object = get_queried_object();
            return $object instanceof \WP_Post ? (int) $object->ID : 0;
        }
        if ( function_exists( 'is_shop' ) && function_exists( 'wc_get_page_id' ) && is_shop() ) {
            return max( 0, (int) wc_get_page_id( 'shop' ) );
        }
        return 0;
    }

    /** 這次請求被常數 DONOTCACHEPAGE 或單篇 meta 標成不快取。 */
    private static function doNotCache(): bool {
        return ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || self::isNeverCachePost();
    }

    /**
     * template_redirect 時把勾選「不要快取這個頁面」的單篇標成不可快取：定義 DONOTCACHEPAGE 讓既有的四條快取路徑與其他外掛一致遵守，
     * 同時標記 privateResponse 與 LiteSpeed no-cache。讀不到設定時，protectPrivateResponse() 不知道外面有沒有 CDN 或伺服器快取，標頭在這裡送出。
     */
    public function applyNeverCachePost(): void {
        if ( ! self::isNeverCachePost() ) {
            return;
        }
        $this->privateResponse = true;
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true );
        }
        $settings = self::settings();
        $unread = ! self::readable();
        if ( $unread ) {
            self::sendPrivateNoStore();
        }
        if ( $unread || self::usesLiteSpeed( $settings ) ) {
            YSCacheLiteSpeed::noCache();
        }
    }

    public function protectPrivateResponse(): void {
        $this->applyNeverCachePost();
        $settings = self::settings();
        // 語言網域（TranslatePress Multiple Domains）的頁面清除時不送 CDN：不以 edge HTML 釋出，CDN 不會留著清不到的副本。
        $this->edgeHtml = self::hasEdgeHtml( $settings ) && ! self::languageHostRequest();
        $this->liteSpeedHtml = self::usesLiteSpeed( $settings );
        if ( ( ! self::usesLocalHtml( $settings ) && ! self::delegatesHtml( $settings ) && ! $this->edgeHtml && ! $this->liteSpeedHtml ) || headers_sent() ) {
            return;
        }
        // 另一個頁面快取在運作、YS CACHE 讓開（blockingCache()），而且只用本機 HTML（沒有 CDN、伺服器快取或 LiteSpeed 依這裡的
        // 標頭決定能不能存）：不送出 private、no-store。YS CACHE 這時不送出也不寫入頁面，這些標頭只會讓那個快取也存不了頁面
        // （SiteGround 的檔案快取看到 no-cache 就不存，NGINX 的快取一般也遵守 Cache-Control），整個網站變成沒有頁面快取。
        // 購物車與結帳頁仍由 protectCartHeaders() 保持私人。以設定判斷：語言網域的請求 $this->edgeHtml 是 false，CDN 卻仍在。
        if ( ! self::delegatesHtml( $settings ) && ! self::hasEdgeHtml( $settings ) && ! $this->liteSpeedHtml && self::blockingCache( $settings ) !== '' ) {
            return;
        }
        if ( self::delegatesHtml( $settings ) && ! in_array( 'X-Accel-Expires: 0', headers_list(), true ) ) {
            $this->externalHold = false;
            header( 'X-Accel-Expires: 0', true );
        }
        if ( self::privateHeaders( headers_list() ) ) {
            $this->privateResponse = true;
        }
        if ( ! $this->liteSpeedHtml || $this->edgeHtml || $this->privateResponse ) {
            // Shared HTML caching needs an explicit eligibility decision.
            $control = 'Cache-Control: private, no-cache, no-store, must-revalidate';
            if ( ! $this->privateResponse && $this->earlySnapshot !== null ) {
                // 早期快取候選與命中時一樣不送 no-store（保留上一頁快取）；hold 權杖讓寫入端分辨自己的標頭與外掛送出的標頭。
                $this->originCacheControl = 'Cache-Control: private, no-cache, must-revalidate, ys-cache-hold="' . bin2hex( random_bytes( 8 ) ) . '"';
                $control = $this->originCacheControl;
            }
            header( $control, true );
        }
        header( 'X-YS-Cache: BYPASS', true );
    }

    /** 已送出禁止共用的快取標頭（private、no-cache、no-store、max-age=0 或 Pragma: no-cache）：回應是私人回應。 */
    private static function privateHeaders( array $headers ): bool {
        foreach ( $headers as $header ) {
            if ( preg_match( '/^(?:Cache-Control:.*(?:private|no-cache|no-store|max-age\s*=\s*0\b)|Pragma:\s*no-cache)/i', $header ) ) {
                return true;
            }
        }
        return false;
    }

    private function excludeLiteSpeedResponse(): void {
        if ( $this->liteSpeedHtml ) {
            $this->liteSpeedCandidate = false;
            YSCacheLiteSpeed::noCache();
            if ( ! headers_sent() ) {
                header( 'Cache-Control: private, no-cache, no-store, must-revalidate', true );
                if ( defined( 'LSCWP_V' ) ) {
                    // LiteSpeed may have prepared its native header before the final body filter runs.
                    $esi = array_filter( headers_list(), static fn ( string $header ): bool =>
                        stripos( $header, 'X-LiteSpeed-Cache-Control:' ) === 0 && preg_match( '/,\s*esi=on\b/i', $header ) );
                    header( 'X-LiteSpeed-Cache-Control: no-cache' . ( $esi ? ',esi=on' : '' ), true );
                }
            }
        }
    }

    public function protectLiteSpeedBody( $html ) {
        if ( ! $this->liteSpeedHtml ) {
            return $html;
        }
        if ( ! is_string( $html ) ) { // 別的外掛把整頁內容換掉了：這一頁不存。
            $this->excludeLiteSpeedResponse();
            return $html;
        }
        $status = http_response_code();
        $headers = headers_list();
        try {
            $refused = ! $this->liteSpeedCandidate || headers_sent() || ( $status !== false && $status !== 200 ) ||
                ! self::isCompleteHtml( $html ) || ! YSCacheIntegrations::cacheableHtml( $html ) || YSCacheIntegrations::requesterSpecific( $html ) ||
                YSCacheEarlyStore::responseNonce( $html ) || ! self::headersAllowCache( $headers, true ) ||
                self::headersProhibitSharedCache( $headers ) || ! $this->requestGenerationUnchanged() ||
                $this->liteSpeedExpiry <= time() || $this->liteSpeedNonce !== YSCacheIntegrations::nonceVariant() ||
                self::doNotCache() || ! apply_filters( 'ys_cache_allow_html', true, $html );
        } catch ( \Throwable $failure ) {
            self::logFailure( $failure );
            $refused = true;
        }
        if ( $refused ) {
            $this->excludeLiteSpeedResponse();
        } else {
            $this->rememberTags( $this->liteSpeedExpiry, $html );
        }
        return $html;
    }

    /**
     * 這次渲染剛交給提前快取以外的快取：記下它的快取標籤，同一次渲染只記一次。變體是這份副本的協定、語言與裝置。本機快取命中時轉交給 CDN
     * 的頁面沒有經過渲染，不在這裡記：它的內容就是原本那一行的。
     */
    private function rememberTags( int $expiry, string $html ): void {
        if ( $this->tagsRemembered || ! YSCacheTags::recording() ) {
            return;
        }
        $this->tagsRemembered = true;
        try {
            $copy = implode( "\n", [ home_url(), determine_locale(), (string) YSCacheIntegrations::languageVariant(), wp_is_mobile() ? 'm' : 'd' ] );
        } catch ( \Throwable $failure ) {
            // 其他外掛掛在這些函式上的篩選器出錯：頁面照常送出與快取，只是不記。
            return;
        }
        YSCacheTagIndex::remember( self::requestPath(), ( is_ssl() ? 's' : 'h' ) . substr( md5( $copy ), 0, 8 ), $expiry, $html );
    }

    /** 共用回應的到期時間，再依這次渲染用到的其他 nonce 提前（YSCacheIntegrations::renderedHtmlTtl()）。 */
    private static function renderedExpiry( int $expiry ): int {
        $now = time();
        return $now + YSCacheIntegrations::renderedHtmlTtl( max( 0, $expiry - $now ) );
    }

    /** LiteSpeed Cache 在頁面渲染完成後算標頭時呼叫，可能在 protectLiteSpeedBody() 之前或之後。 */
    public function limitLiteSpeedTtl(): void {
        $this->liteSpeedExpiry = self::renderedExpiry( $this->liteSpeedExpiry );
        if ( $this->liteSpeedCandidate && ! YSCacheLiteSpeed::limitTtl( $this->liteSpeedExpiry - time() ) ) {
            $this->excludeLiteSpeedResponse();
        }
    }

    /**
     * $regex：排除規則的清單，regex: 開頭的規則以正規式比對（YSCacheEarlyRequest::regexMatches()）。比對不完當成符合，* 規則也是，所以只用在排除。
     */
    private static function match( string $list, string $subject, string $mode, bool $regex = false ): bool {
        foreach ( preg_split( '/\r\n?|\n/', $list, -1, PREG_SPLIT_NO_EMPTY ) as $item ) {
            $item = trim( $item );
            if ( $item === '' ) {
                continue;
            }
            $source = $regex && stripos( $item, 'regex:' ) === 0 ? YSCacheEarlyRequest::regexSource( $item ) : null;
            if ( $source !== null ) {
                if ( YSCacheEarlyRequest::regexMatches( $source, $subject, $mode === 'path' ) ) {
                    return true;
                }
                continue;
            }
            if ( $mode === 'contains' && stripos( $subject, $item ) !== false ) {
                return true;
            }
            if ( $mode === 'prefix' && ( $item === '*' || stripos( $subject, rtrim( $item, '*' ) ) === 0 ) ) {
                return true;
            }
            if ( $mode === 'path' && ! str_contains( $item, '*' ) ) {
                if ( strcasecmp( $item, $subject ) === 0 || strcasecmp( $item . '/', $subject ) === 0 ) {
                    return true;
                }
                continue;
            }
            if ( $mode === 'path' ) {
                if ( str_ends_with( $item, '/*' ) && strcasecmp( substr( $item, 0, -2 ), rtrim( $subject, '/' ) ) === 0 ) {
                    return true;
                }
                $pattern = str_replace( '\*', '.*', preg_quote( $item, '~' ) );
                $found = preg_match( '~\A' . $pattern . '/?\z~iD', $subject );
                if ( $found === 1 || ( $regex && $found === false ) ) {
                    return true;
                }
            }
        }
        return false;
    }

    public static function pathLifetime( int $lifetime, string $rules, string $path ): int {
        $decoded = rawurldecode( $path );
        foreach ( preg_split( '/\r\n?|\n/', $rules, -1, PREG_SPLIT_NO_EMPTY ) as $line ) {
            if ( preg_match( '~\A(/[^\s?#\\\\]*)\s+([1-9][0-9]{0,5})\z~', trim( $line ), $parts ) &&
                ( self::match( $parts[1], $path, 'path' ) || self::match( $parts[1], $decoded, 'path' ) ) ) {
                $lifetime = min( $lifetime, (int) $parts[2] );
            }
        }
        return $lifetime;
    }

    /**
     * 不帶查詢字串、沒有訪客 cookie、不在排除清單裡的 GET 或 HEAD：回傳訪客的網址，否則是 null。只看請求本身與設定，外掛一載入就能判斷
     * （expectSharedRender()）。$tracked：改看查詢字串只有追蹤參數（或是空的）的請求，回傳拿掉它們的網址。
     */
    private static function plainRequest( array $settings, bool $tracked = false ): ?string {
        // 排除路徑、公開表單路徑與本機快取鍵都以訪客請求的網址解讀（與早期讀取器、earlyEligible() 一致）。
        $uri = self::visitorUri();
        if ( $tracked ) {
            [ $uri, $query ] = array_pad( explode( '?', $uri, 2 ), 2, null );
            $parts = $query === null ? null : YSCacheEarlyRequest::queryParts( $query, [ 'ignore_params' => YSCacheEarly::config( $settings )['ignore_params'] ] );
            if ( $parts === null || $parts['query'] !== '' ) {
                return null;
            }
            // 伺服器的轉寫規則或外掛另外放進 $_GET 的參數，網址上看不到。
            parse_str( $query, $sent );
            if ( array_diff_key( $_GET, $sent ) !== [] ) {
                return null;
            }
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) || empty( $uri ) || strlen( $uri ) > 2048 ||
            strpos( $uri, '/' ) !== 0 || strpos( $uri, '//' ) !== false || strpbrk( $uri, "?#\\\r\n" ) !== false ||
            ( ! $tracked && ( ! empty( $_GET ) || ! empty( $_SERVER['QUERY_STRING'] ) ) ) || ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ||
            ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) || isset( $_SERVER['PHP_AUTH_USER'] ) ||
            ! empty( $_SERVER['HTTP_RANGE'] ) || ! empty( $_SERVER['HTTP_ORIGIN'] ) ||
            ! empty( $_SERVER['HTTP_X_REQUESTED_WITH'] ) || ! empty( $_SERVER['HTTP_X_WP_NONCE'] ) ||
            ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) ) {
            return null;
        }
        $decoded = rawurldecode( $uri );
        if ( preg_match( '~[\x00-\x20\x7f?#\\\\]|(?:^|/)\.{1,2}(?:/|$)~', $decoded ) ||
            preg_match( '~%(?:2f|5c|25)~i', $uri ) ||
            self::match( $settings['exclude_paths'], $uri, 'path', true ) ||
            self::match( $settings['exclude_paths'], $decoded, 'path', true ) ||
            self::match( $settings['exclude_agents'], (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 'contains', true ) ) {
            return null;
        }

        // Unknown cookies can carry personalization. Allowlisting is exact and opt-in for site integrations.
        $allowed = (array) apply_filters( 'ys_cache_public_cookie_names', [] );
        foreach ( $_COOKIE as $name => $value ) {
            if ( ! is_string( $name ) ||
                ( ! in_array( $name, $allowed, true ) && ! YSCacheIntegrations::isPublicCookie( $name, $value ) ) ||
                self::match( $settings['exclude_cookies'], $name, 'prefix', true ) ) {
                return null;
            }
            foreach ( YSCacheIntegrations::cookiePrefixes() as $prefix ) {
                if ( str_starts_with( $name, $prefix ) ) {
                    return null;
                }
            }
        }
        return empty( $_COOKIE ) && ! empty( $_SERVER['HTTP_COOKIE'] ) ? null : $uri;
    }

    private static function cachePath( array $settings, bool &$localContactForm, bool $tracked = false ): ?string {
        $uri = self::plainRequest( $settings, $tracked );
        if ( $uri === null || self::isNeverCachePost() ) {
            return null;
        }
        $decoded = rawurldecode( $uri );
        $paths = $settings['public_cf7_paths'];
        $fragments = ! empty( $settings['public_form_fragments'] );
        $localContactForm = $paths !== '' && self::usesLocalHtml( $settings ) &&
            ( self::match( $paths, $uri, 'path' ) || self::match( $paths, $decoded, 'path' ) ) &&
            ( $fragments ? YSCachePublicForms::fingerprint() !== '' : YSCacheIntegrations::supportsPublicContactForms() );
        if ( $localContactForm && ! $fragments ) {
            $post = get_queried_object();
            if ( ! $post instanceof \WP_Post || ! YSCachePublicForms::dedicatedContactContent( $post->post_content ) ) {
                return null;
            }
        }
        if ( ! self::hasCanonicalAuthority() ||
            YSCacheIntegrations::bypass( $localContactForm, $fragments ) || ! apply_filters( 'ys_cache_allow_request', true, $uri ) ) {
            return null;
        }
        return $uri;
    }

    /**
     * 這次請求的網域是多語外掛設定的語言網域（YSCacheIntegrations::languageHosts()，例如 TranslatePress Multiple Domains），
     * 而且 WordPress 以它為網站位址（home_url() 的主機與請求相同）。這種頁面的清除只送到本機快取，不以 edge HTML 交給 CDN，
     * 也不交給 Nginx、YS CLOUD 或 LiteSpeed 的伺服器快取。
     */
    private static function languageHostRequest(): bool {
        $request = strtolower( (string) preg_replace( '~:[0-9]+\z~', '', (string) ( $_SERVER['HTTP_HOST'] ?? '' ) ) );
        return $request !== '' && in_array( $request, YSCacheIntegrations::languageHosts(), true ) && self::hasCanonicalAuthority();
    }

    private static function hasCanonicalAuthority(): bool {
        $authority = (string) ( $_SERVER['HTTP_HOST'] ?? '' );
        if ( ! preg_match( '/\A(?:\[[0-9a-f:.]+\]|[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)(?::[0-9]{1,5})?\z/iD', $authority ) ) {
            return false;
        }
        $scheme = is_ssl() ? 'https' : 'http';
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $expected = wp_parse_url( home_url() );
        $actual = wp_parse_url( $scheme . '://' . $authority );
        return isset( $expected['host'], $actual['host'] ) &&
            strcasecmp( $expected['host'], $actual['host'] ) === 0 &&
            ( $expected['port'] ?? $defaultPort ) === ( $actual['port'] ?? $defaultPort );
    }

    /**
     * 回應標頭允許共用。$outside：交給 YS CACHE 以外的共用快取層（LiteSpeed、Nginx、CDN）。
     */
    private static function headersAllowCache( array $headers, bool $outside = false ): bool {
        foreach ( $headers as $header ) {
            [ $name, $value ] = array_pad( explode( ':', $header, 2 ), 2, '' );
            $name = strtolower( trim( $name ) );
            if ( in_array( $name, [ 'set-cookie', 'location', 'refresh', 'content-disposition', 'www-authenticate', 'x-accel-redirect', 'x-sendfile', 'content-length', 'content-encoding', 'etag', 'last-modified' ], true ) ||
                ( $name === 'content-type' && ! preg_match( '~^\s*text/html(?:;|$)~i', $value ) ) ||
                ( strpos( $name, 'content-security-policy' ) === 0 && stripos( $value, 'nonce-' ) !== false ) ) {
                return false;
            }
            // 只因編碼或請求的類型（已連線的 Jetpack 送出的 accept、content-type）而變的 Vary 可以存進 YS CACHE 自己的快取
            // （YSCacheEarlyStore::shareableVary()）：讀取器不把這種頁面送給 JSON、XML 請求。其他快取層不一定依 Accept 分開存放
            // （LiteSpeed、Cloudflare 只看網址），同一個網址依請求的類型回 JSON 的外掛（ActivityPub）會拿到 HTML，照 beta.5 只接受 Accept-Encoding。
            if ( $name === 'vary' && ( ! YSCacheEarlyStore::shareableVary( $value ) || ( $outside && YSCacheEarlyStore::negotiatedVary( $value ) ) ) ) {
                return false;
            }
        }
        return true;
    }

    private static function headersProhibitSharedCache( array $headers ): bool {
        foreach ( $headers as $header ) {
            if ( preg_match( '/^Pragma:\s*no-cache\b/i', $header ) ) {
                return true;
            }
            if ( stripos( $header, 'Cache-Control:' ) !== 0 ) {
                continue;
            }
            $directives = substr( $header, strlen( 'Cache-Control:' ) );
            if ( preg_match( '/(?:^|,)\s*(?:private|no-cache|no-store|s-maxage\s*=\s*0)\s*(?:[,=]|$)/i', $directives ) ||
                ( preg_match( '/(?:^|,)\s*max-age\s*=\s*0\s*(?:,|$)/i', $directives ) &&
                    ! preg_match( '/(?:^|,)\s*s-maxage\s*=\s*[1-9]\d*\s*(?:,|$)/i', $directives ) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 渲染期間送出的標頭仍允許共用：快取控制標頭與開始擷取（$baseline）時相同，最後的清單也沒有不能共用的標頭。其他標頭
     * （效能外掛的 Server-Timing、Link 預先載入提示、自訂的 X-*）與頁面能不能共用無關。$outside 見 headersAllowCache()。
     */
    private static function lateHeadersAllowCache( array $baseline, array $headers, bool $outside = false ): bool {
        return self::cacheControls( $baseline ) === self::cacheControls( $headers ) && self::headersAllowCache( $headers, $outside );
    }

    /** 宣告這次回應怎麼快取的標頭（給瀏覽器、CDN 與伺服器快取）：渲染期間變了，表示有外掛另外決定這次回應能不能共用。 */
    private static function cacheControls( array $headers ): array {
        return array_values( (array) preg_grep( '~\A(?:Cache-Control|Pragma|Expires|X-Accel-Expires|X-LiteSpeed-Cache-Control|Surrogate-Control|(?:Cloudflare-)?CDN-Cache-Control)\s*:~i', $headers ) );
    }

    private static function isCompleteHtml( string $html ): bool {
        return preg_match( '~<!doctype\s+html|<html(?:\s|>)~i', substr( $html, 0, 4096 ) ) === 1 &&
            preg_match( '~</html\s*>~i', substr( $html, -8192 ) ) === 1;
    }

    /**
     * 別的外掛可能忘了回傳樣板（null），或自己印完整頁再交回 false，不讓佈景載入樣板：不寫死型別，也照常擷取。什麼都沒印的頁面不是完整的
     * HTML，不會寫入。
     */
    public function serveOrCapture( $template ) {
        $usable = is_string( $template ) || $template instanceof \Stringable;
        $chosen = $this->chooseTemplate( $usable ? (string) $template : '' );
        if ( $usable || $chosen !== '' ) { // 本機快取命中時，換成送出副本的樣板。
            $template = $chosen;
        }
        // 到這裡才確定不寫入的頁面（例如別的外掛在 template_redirect 設了 DONOTCACHEPAGE）：樣板照常依訪客的裝置輸出。
        if ( ! $this->earlyCapture && ! $this->htmlCapture && ! $this->liteSpeedCandidate ) {
            self::endSharedRender();
        }
        return $template;
    }

    private function chooseTemplate( string $template ): string {
        $settings = self::settings();
        if ( headers_sent() || is_feed() || is_preview() || is_trackback() || is_embed() || is_customize_preview() ) {
            $this->excludeLiteSpeedResponse();
            $this->releaseEarlyHold();
            return $template;
        }

        $this->frontendTemplate = true;
        if ( YSCacheEarly::active( $settings ) ) {
            // 早期讀取器啟用時不讀寫舊的本機快取：只有符合條件的乾淨渲染會寫入早期儲存區。
            if ( $this->earlyEligible( $settings ) && $this->captureEarly( $settings ) ) {
                return $template;
            }
            $this->releaseEarlyHold();
            // 多語外掛的語言網域（drop-in 只服務網站本身的網域）不改用本機快取：本機快取不分桌機與手機，也沒有提前快取寫入端的
            // 共用檢查（依所在地計價、別名），只清提前快取的全站清除也清不到它。
            if ( ! self::publicFormPath( $settings ) ) {
                $this->excludeLiteSpeedResponse();
                $this->captureAssets( $settings['providers'] );
                return $template;
            }
            // 公開表單頁不進早期快取，沿用 WordPress 內的本機快取：每位訪客仍取得各自的新表單欄位。
        } elseif ( self::languageHostRequest() && YSCacheEarly::activeOnSite( $settings ) && ! self::publicFormPath( $settings ) ) {
            // 同上：提前快取開啟時語言網域不用本機快取。語言網域存成 http://（Multiple Domains 只在沒寫協定時補 https://）時，
            // 這種請求的 home_url() 不是 https，active() 是 false，仍要擋在這裡。提前快取在網站本身沒有作用時（WP_CACHE 關閉、
            // 儲存區不能用）與主網域相同，交還給本機快取。
            $this->releaseEarlyHold();
            $this->excludeLiteSpeedResponse();
            $this->captureAssets( $settings['providers'] );
            return $template;
        }

        $localContactForm = false;
        $path = self::cachePath( $settings, $localContactForm );
        // 只帶追蹤參數：有乾淨網址的副本就送出，沒有時不寫入（這一頁是帶著參數產生的）。公開表單頁除外：表單可能讀取這些參數。
        $tracked = $path === null && self::usesLocalHtml( $settings ) && ! self::publicFormPath( $settings );
        if ( $tracked ) {
            $path = self::cachePath( $settings, $localContactForm, true );
        }
        if ( $path === null || $this->privateResponse || is_user_logged_in() || is_404() || is_search() ||
            ( is_singular() && post_password_required() ) ) {
            $this->excludeLiteSpeedResponse();
            $this->captureAssets( $settings['providers'] );
            return $template;
        }

        if ( self::standsAside( $settings ) ) {
            // 不寫入，也不交給伺服器快取或 CDN。公開表單頁也不在這裡送出 no-store，交給那個快取決定（見 protectPrivateResponse()）。
            $this->excludeLiteSpeedResponse();
            $this->captureAssets( $settings['providers'] );
            return $template;
        }
        $settings['ttl_seconds'] = self::pathLifetime( $settings['ttl_seconds'], $settings['ttl_paths'], $path );
        if ( $localContactForm ) {
            $settings['ttl_seconds'] = min( $settings['ttl_seconds'], 300 );
            $this->edgeHtml = false;
            $this->excludeLiteSpeedResponse();
            self::sendPrivateNoStore();
        }
        // CDN 以整個網址分頁，清除時清不到帶參數的網址。
        $this->edgeHtml = $this->edgeHtml && ! $tracked;
        $delegated = self::delegatesHtml( $settings );
        $local = self::usesLocalHtml( $settings );
        // 語言網域（TranslatePress Multiple Domains）的網址清除時只清本機的路徑群組，不送 Nginx、YS CLOUD、LiteSpeed 或 CDN：
        // 不交給這些共用快取，它們不會留著清不到的副本（獨立 Nginx 的範例快取鍵也不含主機）。
        $externalLanguageSafe = ( $delegated || $this->edgeHtml || $this->liteSpeedHtml ) && ! self::languageHostRequest()
            && YSCacheIntegrations::allowsExternalHtml();
        $sharedSafe = $this->externalHold && $externalLanguageSafe;
        $fastcgi = $sharedSafe && $delegated && ( self::usesNginx( $settings )
            ? ! empty( $settings['providers']['nginx']['rules_verified'] ) && YSCacheNginx::configured()
            : ! empty( $settings['providers']['enhance']['rules_verified'] ) );
        $this->edgeHtml = $sharedSafe && $this->edgeHtml && ( ! $delegated || $fastcgi );
        $this->liteSpeedCandidate = ! $localContactForm && $this->liteSpeedHtml && $externalLanguageSafe && ! $delegated &&
            ! empty( $settings['providers']['litespeed']['rules_verified'] );
        if ( $this->liteSpeedHtml && ! $this->liteSpeedCandidate ) {
            $this->excludeLiteSpeedResponse();
            $this->edgeHtml = false;
        }
        if ( ! $local && ! $fastcgi && ! $this->edgeHtml && ! $this->liteSpeedCandidate ) {
            $this->excludeLiteSpeedResponse();
            $this->captureAssets( $settings['providers'] );
            return $template;
        }

        $language = YSCacheIntegrations::languageVariant();
        $nonce = $language === null ? null : YSCacheIntegrations::nonceVariant();
        $status = http_response_code();
        if ( $nonce === null || ( $status !== false && $status !== 200 ) ||
            ! self::headersAllowCache( headers_list() ) ) {
            $this->excludeLiteSpeedResponse();
            $this->captureAssets( $settings['providers'] );
            return $template;
        }
        if ( $this->liteSpeedCandidate ) {
            $this->liteSpeedNonce = $nonce;
            $this->liteSpeedExpiry = time() + YSCacheIntegrations::externalHtmlTtl( $settings['ttl_seconds'] );
        }

        if ( ! $local ) {
            if ( $fastcgi || $this->edgeHtml ) {
                $this->captureHtml( $settings, $nonce, null, null, $fastcgi );
            } else {
                $this->captureAssets( $settings['providers'] );
            }
            return $template;
        }

        $directory = YSCacheStorage::directory();
        if ( $directory === '' ) {
            $this->captureAssets( $settings['providers'] );
            return $template;
        }
        $this->requestPageGenerations ??= YSCacheSettingsRepo::pageGenerations( $path );
        $key = hash( 'sha256', implode( "\n", [
            YS_CACHE_VERSION, home_url(), is_ssl() ? 'https' : 'http', $path, determine_locale(), $language, $nonce,
            self::deviceVariant(),
            // 預載設定與「永遠清除這些頁面」不影響頁面內容：不放進鍵，只改它們時本機快取的頁面照常有效。
            implode( ':', $this->requestPageGenerations ), hash( 'sha256', serialize( array_diff_key( $settings, array_flip( self::KEEP_CACHE_KEYS ) ) ) ),
            $localContactForm ? ( ! empty( $settings['public_form_fragments'] ) ? YSCachePublicForms::fingerprint() : 'local-cf7/2:' . WPCF7_VERSION ) : '',
        ] ) );
        $remaining = null;
        $html = YSCacheStorage::read( $directory, $key, $settings['ttl_seconds'], $remaining );
        if ( $html !== null && $localContactForm ) {
            $beforeForm = $this->htmlResponseHeaders();
            try {
                $html = YSCachePublicForms::unpack( $html );
            } catch ( \Throwable $failure ) {
                $html = null;
            }
            if ( $beforeForm !== $this->htmlResponseHeaders() || self::doNotCache() ) {
                $html = null;
            }
            if ( $html === null ) {
                // A visitor-specific replay can change the output. Never store that native fallback as a new shared entry.
                $this->excludeLiteSpeedResponse();
                $this->captureAssets( $settings['providers'] );
                return $template;
            }
        }
        if ( $html !== null ) {
            header( 'X-YS-Cache: HIT', true );
            $this->cachedHtml = $html;
            if ( $this->edgeHtml && $_SERVER['REQUEST_METHOD'] === 'GET' ) {
                $this->releaseSharedHtml( $html, $this->sharedHtmlState( $nonce, $remaining ?? 0, false ) );
            }
            return YS_CACHE_DIR . 'templates/cached-page.php';
        }

        if ( $tracked ) {
            $this->captureAssets( $settings['providers'] );
            return $template;
        }
        if ( $_SERVER['REQUEST_METHOD'] === 'HEAD' ) {
            return $template;
        }
        header( 'X-YS-Cache: MISS', true );
        $this->captureHtml( $settings, $nonce, $directory, $key, false, $localContactForm );
        return $template;
    }

    /** 內嵌本機快取的裝置變體：與 WordPress 的 wp_is_mobile() 一致；外掛掛在該篩選器上的回呼出錯時退回請求標頭判斷，不影響頁面輸出。 */
    private static function deviceVariant(): string {
        try {
            return wp_is_mobile() ? 'm' : 'd';
        } catch ( \Throwable $failure ) {
            return class_exists( YSCacheEarlyRequest::class ) && YSCacheEarlyRequest::isMobile( $_SERVER ) ? 'm' : 'd';
        }
    }

    /**
     * 這次渲染能否寫入早期快取。請求本身已由 YSCacheEarlyRequest::writerPath() 確認是乾淨請求，這裡檢查只有 WordPress 才知道的
     * 條件：earlyRequestEligible() 的請求條件，加上回應已送出的標頭（protectPrivateResponse() 的判斷）、通知與購物車。
     */
    private function earlyEligible( array $settings ): bool {
        if ( $this->originCacheControl === null || $this->privateResponse || self::doNotCache() || ! $this->earlyRequestEligible( $settings ) ) {
            return false;
        }
        $woocommerce = function_exists( 'WC' ) ? WC() : null;
        if ( is_object( $woocommerce ) ) {
            if ( function_exists( 'wc_notice_count' ) && is_object( $woocommerce->session ) && (int) wc_notice_count() !== 0 ) {
                return false;
            }
            $cart = $woocommerce->cart;
            if ( is_object( $cart ) && ( ! is_callable( [ $cart, 'is_empty' ] ) || ! $cart->is_empty() ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * 提前快取的請求在查詢物件已知時（wp 階段）就能確定的寫入條件：頁面類型、排除規則、即將推出模式、依訪客所在地計價、
     * 語言與 nonce 身分。reviewSharedRender() 在 PixelYourSite 開 session 之前用同一套條件，找出一定不會寫入的請求。
     */
    private function earlyRequestEligible( array $settings ): bool {
        if ( $this->earlyRequest === null || ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'GET' || is_user_logged_in() || is_404() ||
            ( is_singular() && post_password_required() ) || self::doNotCache() ) {
            return false;
        }
        // 網址有搜尋字詞的副本放在搜尋結果的群組，清除頁面時清不到：WordPress 顯示的不是搜尋結果時（文章網址後面加 ?s=字詞、
        // 外掛關掉搜尋功能）不寫入，就算網站把 s 列為另外快取的參數也一樣。固定網址的搜尋（/search/字詞/）沒有 s 參數，也不寫入。
        if ( is_search() !== YSCacheEarlyStore::searches( (string) ( $this->earlyRequest['query'] ?? '' ) ) || ( is_search() && ! $this->cachedSearch( $settings ) ) ) {
            return false;
        }
        $path = $this->earlyRequest['path'];
        $decoded = rawurldecode( $path );
        // WordPress 的 slug 一律小寫；大小寫不同的網址是外部別名，不另存一份（清除時以小寫群組一併處理）。
        // 正規化後才找到內容的別名寫法與不合格的 YS CART 參數形狀，通常已在 wp 階段排除（reviewSharedRender()）；沒有經過 wp 時在這裡檢查。
        if ( preg_match( '~[A-Z]~', $decoded ) || ( ! $this->sharedRenderReviewed && ! $this->sharedRenderAllowed() ) ) {
            return false;
        }
        $forms = (string) $settings['public_cf7_paths'];
        // 快取鍵裡有 v 時，這次渲染的所在地就寫在網址（queryVariantAllowed() 已確認是這位訪客的雜湊）。
        $located = str_contains( '&' . ( $this->earlyRequest['query'] ?? '' ), '&v=' );
        // 公開表單頁需要每位訪客各自的表單權杖，不放進早期快取。
        if ( self::excludedPath( $settings, $path ) ||
            ( $forms !== '' && ( self::match( $forms, $path, 'path' ) || self::match( $forms, $decoded, 'path' ) ) ) ||
            YSCacheIntegrations::bypass( false, false, true ) || ! apply_filters( 'ys_cache_allow_request', true, $path ) || self::comingSoon() ||
            self::variesByLocation( $located ) ) {
            return false;
        }
        return YSCacheIntegrations::nonceVariant() !== null && YSCacheIntegrations::languageVariant() !== null &&
            YSCacheIntegrations::languagePreference() !== null && self::blockingCache( $settings ) === '';
    }

    /**
     * 可以寫入的搜尋：開啟了「搜尋結果也快取」，而且網址有搜尋字詞，每個字詞各存一份。只看設定與網址；WordPress 顯示的是不是搜尋結果由
     * earlyRequestEligible() 檢查。
     */
    private function cachedSearch( array $settings ): bool {
        return ! empty( $settings['cache_search'] ) && YSCacheEarlyStore::searches( (string) ( $this->earlyRequest['query'] ?? '' ) );
    }

    /** 這次請求的路徑是否列在「公開表單路徑」（不含查詢字串，原始與解碼後都比對）。 */
    private static function publicFormPath( array $settings ): bool {
        $forms = (string) ( $settings['public_cf7_paths'] ?? '' );
        if ( $forms === '' ) {
            return false;
        }
        $path = (string) strtok( self::visitorUri(), '?' );
        return self::match( $forms, $path, 'path' ) || self::match( $forms, rawurldecode( $path ), 'path' );
    }

    /**
     * 依訪客所在地改變價格或幣別時，沒有 cookie 的渲染也會因訪客而不同，不能共用：
     * WooCommerce 依地理定位計稅，或啟用了依國家定價／自動切換幣別的外掛。
     * WooCommerce「地理位置（支援頁面快取）」不算：所在地寫在網址的 ?v=，WooCommerce 只渲染雜湊與訪客所在地相符的網址，
     * 其他一律轉址，所以每個 ?v= 值的頁面人人相同，依值各存一份（YSCacheEarly::geolocationHashes()）。
     * $located 是 false 表示這一頁的網址沒有 ?v=：WooCommerce 沒有轉址（網站的程式移除了它），含稅價依訪客所在地而不同，網址卻看不出
     * 是哪裡。不針對單一頁面的判斷（預先抓取、迷你購物車片段）維持 true。
     */
    private static function variesByLocation( bool $located = true ): bool {
        $varies = false;
        if ( function_exists( 'WC' ) ) {
            $address = get_option( 'woocommerce_default_customer_address' );
            $varies = get_option( 'woocommerce_calc_taxes' ) === 'yes' && ( $address === 'geolocation' || ( ! $located && $address === 'geolocation_ajax' ) );
            foreach ( [ 'WOOCS', 'WOOMULTI_CURRENCY', 'WOOMULTI_CURRENCY_F', 'WC_Aelia_CurrencySwitcher', 'WCPBC_Pricing_Zones', 'WC_Product_Price_Based_Country' ] as $class ) {
                $varies = $varies || class_exists( $class, false );
            }
            $varies = $varies || defined( 'YITH_WCMCS_VERSION' ) || ( function_exists( 'wcml_is_multi_currency_on' ) && wcml_is_multi_currency_on() );
        }
        return (bool) apply_filters( 'ys_cache_varies_by_location', $varies );
    }

    /** WooCommerce「即將推出」模式會以同一網址輸出不同頁面；作用在這次請求時不寫入。 */
    private static function comingSoon(): bool {
        if ( ! function_exists( 'WC' ) || get_option( 'woocommerce_coming_soon' ) !== 'yes' ) {
            return false;
        }
        if ( get_option( 'woocommerce_store_pages_only' ) !== 'yes' ) {
            return true;
        }
        foreach ( [ 'is_woocommerce', 'is_shop', 'is_product', 'is_product_taxonomy' ] as $storePage ) {
            if ( function_exists( $storePage ) && $storePage() ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 早期快取 MISS：由讀取器開啟的最外層輸出緩衝（YSCacheEarlyOutput）在其他外掛都處理完之後寫入（finishEarly()）。
     * 回傳 false 表示看不到最後送給訪客的版本（別的外掛關掉了最外層的緩衝，又開了自己的），這次不寫入。
     */
    private function captureEarly( array $settings ): bool {
        $baseline = [];
        if ( ! YSCacheEarlyOutput::capture( function ( ?string $html ) use ( &$baseline, $settings ): void {
            try {
                $this->finishEarly( $html, $baseline, $settings );
            } catch ( \Throwable $failure ) {
                self::logFailure( $failure );
                $this->abandonEarly();
            }
        } ) ) {
            return false;
        }
        $this->earlyCapture = true;
        header( 'X-YS-Cache: MISS', true );
        // 共用渲染與預載渲染相同，不帶觸發者的 Referer：WPForms 等外掛會把訪客從哪一頁來（含搜尋字串、訂單網址）印進頁面。
        // 也不帶 X-Requested-With：LINE、Facebook 在 Android 的內建瀏覽器以它帶上 App 的套件名稱，iubenda 看到這個標頭就不封鎖追蹤腳本。
        unset( $_SERVER['HTTP_REFERER'], $_REQUEST['_wp_http_referer'], $_SERVER['HTTP_X_REQUESTED_WITH'] );
        // Accept 也與預載相同：依瀏覽器支援的格式改寫圖片網址的外掛（例如 WebP Express）輸出所有瀏覽器都能顯示的原圖。
        $_SERVER['HTTP_ACCEPT'] = 'text/html,application/xhtml+xml';
        $path = (string) ( $this->earlyRequest['path'] ?? '/' );
        // 首頁沒有另一種結尾斜線。樣板可能換掉主查詢，先留一份。
        if ( $path !== '/' && ( $this->earlyRequest['query'] ?? '' ) === '' && is_object( $GLOBALS['wp_query'] ?? null ) ) {
            $this->earlyQuery = clone $GLOBALS['wp_query'];
        }
        $baseline = $this->htmlResponseHeaders();
        ob_start( function ( string $html, int $phase ) use ( $settings ): string {
            if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) || ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) ) {
                return $html;
            }
            if ( $this->rewriteAssetsHere() ) {
                // 公開版本補上輪播首張圖的 srcset（再改寫資源網址），當次回應與快取內容一致。
                $html = YSCacheCarousel::completeHeroSources( $html );
            }
            return $this->rewriteAssets( $html, $settings['providers'] );
        } );
        return true;
    }

    /**
     * 最外層緩衝收到送給訪客的頁面：確認是完整、未個人化的公開回應，才寫入共用儲存區。
     * $html 是 null 表示不是一次送出的完整頁面（超過可存大小、中途送出或被丟掉）。佈景呼叫 flush() 可能已經先送出標頭：標頭從此
     * 不會再變，頁面仍完整留在緩衝裡，照常寫入。但途中 wp_die() 的錯誤頁這時改不了狀態碼，所以另外看有沒有呼叫過 wp_die()。
     */
    private function finishEarly( ?string $html, array $baseline, array $settings ): void {
        $headers = $this->htmlResponseHeaders();
        if ( $html !== null && preg_grep( '~\AContent-Encoding:\s*(?:gzip|deflate)\s*\z~i', $headers ) ) {
            // 佈景或外掛壓縮了頁面（ob_gzhandler）：存解壓縮的內容，讀取器依訪客的瀏覽器自己壓縮並送出 Vary。
            $decoded = @zlib_decode( $html, YSCacheEarlyStore::MAX_HTML + 1 );
            $html = is_string( $decoded ) ? $decoded : null;
            $uncompressed = static fn ( array $lines ): array => array_values( (array) preg_grep( '~\A(?:Content-Encoding:|Vary:\s*Accept-Encoding\s*\z)~i', $lines, PREG_GREP_INVERT ) );
            $baseline = $uncompressed( $baseline );
            $headers = $uncompressed( $headers );
        }
        $status = http_response_code();
        $shared = $html === null ? null : $this->earlyHeaders( $baseline, $headers, $html, $settings );
        if ( $shared === null || ( $status !== false && $status !== 200 ) || did_filter( 'wp_die_handler' ) > 0 ||
            self::doNotCache() || ! $this->earlyHtmlAllowed( $html ) ) {
            $this->abandonEarly();
            return;
        }
        $this->storeEarly( $settings, $html, $shared );
    }

    /**
     * 先快取：完整的 HTML 只要沒有某位訪客的資料就共用（表單與訪客 nonce 照常快取）。
     * 頁面印出這次請求帶來的訪客身分（請求 cookie、IP、PHP session 裡的值）時不寫入。外掛在樣板輸出期間才讓未登入訪客
     * 各有自己的 nonce（template_include 時還沒登記 nonce_user_logged_out）時也不寫入。
     */
    private function earlyHtmlAllowed( string $html ): bool {
        return self::isCompleteHtml( $html ) && YSCacheIntegrations::nonceVariant() !== null && YSCacheIntegrations::shareableHtml( $html ) && ! self::readVisitorSession() &&
            ! YSCacheIntegrations::printsRequestIdentity( $html, self::requestCookies(), YSCachePreload::isPreloadRequest() ? self::pageServer() : $_SERVER,
                isset( $_SESSION ) && is_array( $_SESSION ) ? $_SESSION : [] ) && ! self::printsViewed( $html ) &&
            // 另外快取的參數值不合格就不必再比對追蹤參數（較便宜的檢查先跑）。
            YSCacheIntegrations::queryVariantAllowed( (string) ( $this->earlyRequest['query'] ?? '' ), $html ) &&
            // 讀取器拿掉的追蹤參數仍出現在頁面上（例如 wp-config.php 先存下了原始網址）：這是這位訪客的值，不寫入。
            ! YSCacheIntegrations::printsStrippedQuery( $html, defined( 'YS_CACHE_STRIPPED_QUERY' ) ? (string) YS_CACHE_STRIPPED_QUERY : '' ) &&
            ! YSCacheIntegrations::requesterSpecific( $html ) && apply_filters( 'ys_cache_allow_html', true, $html );
    }

    /** 這一頁自己的網址：$_SERVER 的主機與路徑，不含訪客的 IP。 */
    private static function pageServer(): array {
        return array_intersect_key( $_SERVER, [ 'HTTP_HOST' => true, 'REQUEST_URI' => true ] );
    }

    /**
     * 這次渲染讀了訪客帶來的 PHP session：請求帶著 session cookie，而且有程式開啟過 session（$_SESSION 有定義；read_and_close
     * 之後狀態雖然回到 NONE，$_SESSION 仍已讀進來）。頁面可能印出 session 裡比對不出來的短值（名字、驗證碼），所以不寫入。
     * 沒有程式開啟時，頁面讀不到這位訪客的 session，與沒有 cookie 的訪客相同（共用渲染已請 PixelYourSite 不開 session）。
     */
    private static function readVisitorSession(): bool {
        if ( ! isset( $_SESSION ) ) {
            return false;
        }
        foreach ( [ (string) ini_get( 'session.name' ), function_exists( 'session_name' ) ? (string) session_name() : '' ] as $name ) {
            if ( $name !== '' && isset( $_COOKIE[ $name ] ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 先快取：回應 cookie 不存入共用副本（觸發渲染的訪客照常收到）。只有代表這次渲染已個人化的 cookie（earlyStateCookies()；
     * 開始擷取時送出、之後又拿掉的也算），或值印在頁面上的 cookie，以及渲染期間改變的快取控制標頭，才讓回應不寫入。
     * 渲染期間才送出的其他標頭照常：能不能共用由 storeEarly() 以最後的清單判斷，副本只留讀取器會重播的公開標頭。
     * 頁面的長度與外掛自己的驗證標頭（ETag、Last-Modified）不進副本：讀取器命中時送出自己的。
     */
    private function earlyHeaders( array $baseline, array $headers, string $html, array $settings ): ?array {
        $state = [ ...self::earlyStateCookies( $settings, $html ), ...self::patternCookies( $settings, [ ...$baseline, ...$headers ] ) ];
        $before = YSCacheIntegrations::shareableResponseHeaders( $baseline, $html, $state, null, self::pageServer() );
        $after = YSCacheIntegrations::shareableResponseHeaders( $headers, $html, $state, null, self::pageServer() );
        if ( $before === null || $after === null || self::cacheControls( $before ) !== self::cacheControls( $after ) ) {
            return null;
        }
        return array_values( (array) preg_grep( '~\A(?:Content-Length|ETag|Last-Modified)\s*:~i', $after, PREG_GREP_INVERT ) );
    }

    /**
     * 代表這次渲染已經個人化的回應 cookie 名稱前綴：讀取端的排除清單（登入、幣別、語言、願望清單、設定的 cookie 排除）
     * 加上購物車內容。渲染時才建立的 WooCommerce／YS CART 工作階段，購物車是空的就不算，頁面與一般訪客相同；
     * WooCommerce 會把新工作階段帶進 woocommerce-* nonce，頁面上有這類欄位時仍算個人化。
     * 其他外掛可用 ys_cache_personal_response_cookies 篩選器加入名稱。
     */
    private static function earlyStateCookies( array $settings, string $html ): array {
        $state = array_diff( YSCacheEarly::config( $settings )['deny_cookies'], [ 'ys_ec_session', 'wp_woocommerce_session_' ] );
        // 更新外掛時新舊檔案會同時存在一小段時間：舊的 YSCacheEarlyRequest 還沒有這份清單。
        $later = defined( YSCacheEarlyRequest::class . '::LATER_COOKIES' ) ? YSCacheEarlyRequest::LATER_COOKIES : [];
        array_push( $state, 'woocommerce_items_in_cart', 'woocommerce_cart_hash', ...$later );
        if ( ! self::emptyWooSession( $html ) ) {
            $state[] = 'wp_woocommerce_session_';
        }
        if ( ! self::emptyYsCartSession() ) {
            $state[] = 'ys_ec_session';
        }
        $listed = array_values( $state );
        $state = array_filter( (array) apply_filters( 'ys_cache_personal_response_cookies', $listed ), static fn ( $name ): bool => is_string( $name ) && $name !== '' );
        // 篩選器加入的名稱是明說「送出它的頁面是個人的」，只寫了工作階段名稱的前面一段也算。Cookie 排除設定裡的不是
        // （YSCacheIntegrations::shareableResponseHeaders()）；兩邊寫了同一個名稱時，清單裡會多出一個。
        $before = array_count_values( $listed );
        foreach ( array_count_values( $state ) as $name => $count ) {
            if ( $count > ( $before[ $name ] ?? 0 ) ) {
                array_push( $state, ...array_filter( [ 'ys_ec_session', 'wp_woocommerce_session_' ], static fn ( string $session ): bool => str_starts_with( $session, (string) $name ) ) );
            }
        }
        return array_values( array_unique( $state ) );
    }

    /**
     * 回應送出的 cookie 裡，名稱符合「Cookie 排除」的正規式的那些：與其他排除的 cookie 相同，代表這次渲染已經個人化。渲染時才建立的 YS CART、
     * WooCommerce 工作階段不算，購物車有商品時由 earlyStateCookies() 加入。瀏覽器看到的名稱與 $_COOKIE 裡的鍵（my.member 是 my_member，
     * member[level] 是 member）都比對。
     */
    private static function patternCookies( array $settings, array $headers ): array {
        $patterns = YSCacheEarly::config( $settings )['deny_cookie_patterns'] ?? [];
        $names = [];
        foreach ( $patterns === [] ? [] : $headers as $header ) {
            if ( ! is_string( $header ) || ! preg_match( '~\ASet-Cookie\s*:\s*([^=;]+)=~i', $header, $cookie ) ) {
                continue;
            }
            $name = trim( $cookie[1] );
            if ( $name === 'ys_ec_session' || str_starts_with( $name, 'wp_woocommerce_session_' ) ) {
                continue;
            }
            // is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的 YSCacheEarlyRequest。
            $key = is_callable( [ YSCacheEarlyRequest::class, 'cookieKey' ] ) ? YSCacheEarlyRequest::cookieKey( $name ) : strtr( $name, '. [', '___' );
            foreach ( $patterns as $pattern ) {
                if ( YSCacheEarlyRequest::regexMatches( $pattern, $name ) || YSCacheEarlyRequest::regexMatches( $pattern, $key ) ) {
                    $names[] = $name;
                    break;
                }
            }
        }
        return $names;
    }

    /** 這次渲染的 WooCommerce 工作階段可以共用：購物車是空的，頁面上也沒有綁定工作階段的 woocommerce-* nonce。 */
    private static function emptyWooSession( string $html ): bool {
        if ( ! function_exists( 'WC' ) ) {
            return true;
        }
        $cart = WC()->cart ?? null;
        return is_object( $cart ) && is_callable( [ $cart, 'is_empty' ] ) && $cart->is_empty()
            && preg_match( '~\bname\s*=\s*["\']?woocommerce-[a-z0-9_-]*nonce~i', $html ) !== 1
            // Store API 預載（例如 All Products 區塊）會把這個工作階段的 Cart-Token 印進頁面。
            && stripos( $html, 'Cart-Token' ) === false;
    }

    /** 這次渲染的 YS CART 訪客身分可以共用：購物車沒有商品（以 YS CART 不會建立新身分的唯讀查詢判斷）。 */
    private static function emptyYsCartSession(): bool {
        return ! class_exists( 'YangSheep\Ecommerce\Handlers\YSCartHandler' ) || YSCacheEmptyCart::cartCount() === 0;
    }

    /** 這次回應不會寫入早期快取。 */
    private function abandonEarly(): void {
        if ( ! headers_sent() ) {
            header( 'X-YS-Cache: BYPASS', true );
        }
        $this->releaseEarlyHold();
    }

    /** 不寫入早期快取的回應恢復 no-store，與其他不可共用的回應一致（只替換自己送出的 hold 標頭）。 */
    private function releaseEarlyHold(): void {
        if ( $this->originCacheControl !== null && ! headers_sent() && in_array( $this->originCacheControl, headers_list(), true ) ) {
            self::sendPrivateNoStore();
        }
    }

    /** 寫入早期儲存區。$headers 是 earlyHeaders() 整理過的最後清單。 */
    private function storeEarly( array $settings, string $html, array $headers ): void {
        if ( $this->earlyRequest === null || $this->earlySnapshot === null || $this->originCacheControl === null || self::doNotCache() ) {
            if ( self::doNotCache() ) {
                $this->abandonEarly();
            }
            return;
        }
        // 只能忽略自己送出的 hold 標頭；外掛另外送出的 private、no-cache 或 no-store 一律不寫入。
        $hold = array_search( $this->originCacheControl, $headers, true );
        if ( $hold !== false ) {
            unset( $headers[ $hold ] );
            // 共用副本永遠不帶 cookie（earlyHeaders() 已移除，這裡再保險一次）。
            $headers = array_values( array_filter( $headers, static fn ( string $header ): bool => stripos( $header, 'Set-Cookie:' ) !== 0 ) );
        }
        $path = $this->earlyRequest['path'];
        $search = $this->cachedSearch( $settings );
        $ttl = min( YSCacheEarly::ttl( $settings, $path, $html ), $search ? YSCacheEarlyStore::SEARCH_TTL : YSCacheEarlyStore::MAX_TTL );
        $language = YSCacheIntegrations::languagePreference();
        if ( $hold === false || $headers === null || ! self::headersAllowCache( $headers ) || self::headersProhibitSharedCache( $headers ) ||
            $ttl <= 0 || $language === null || is_user_logged_in() ) {
            $this->abandonEarly();
            return;
        }
        // 渲染期間這個頁面被清除過：不寫入，交給下一次請求重新產生。
        if ( $this->requestGenerationUnchanged() ) {
            $host = YSCacheEarly::host();
            $variant = $this->earlyRequest['variant'];
            $query = (string) ( $this->earlyRequest['query'] ?? '' );
            $carts = is_callable( [ YSCacheIntegrations::class, 'ysCartServesShoppers' ] ) && YSCacheIntegrations::ysCartServesShoppers( $html );
            $written = YSCacheEarlyStore::write( YSCacheEarly::directory(), $host, $path, $this->earlySnapshot, $headers, $html, $ttl, $variant, $this->earlyPolicy,
                isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : null, $query, $language, $carts );
            // 回應本身讓它永遠不能存（例如內嵌腳本帶 nonce、同一個標頭有兩個不同的值、壓縮後仍太大）：標成 BYPASS 並恢復 no-store，
            // 不要一直顯示 MISS。鎖被占住、渲染期間被清除是暫時的，維持 MISS，下一次請求再寫入。
            if ( $written ) {
                YSCacheTagIndex::remember( $path . ( $query === '' ? '' : '?' . $query ), $variant, time() + $ttl, $html );
                // 訪客看過的網址記給預載（清單裡沒有的分頁、篩選結果也會在整批預載時補上；預載自己的請求不記）。搜尋結果不預載。
                if ( ! $search ) {
                    YSCachePreload::seen( $path, $query );
                }
                if ( $language === [] ) {
                    $this->askOtherSlash( $host, $path, $variant );
                }
            } elseif ( ! YSCacheEarlyStore::storable( $host, $path, $this->earlySnapshot, $headers, $html, $ttl, $variant, $this->earlyPolicy, $query, $language, $carts ) ) {
                $this->abandonEarly();
            }
        }
    }

    /**
     * 頁面存好了：問 WordPress，只差結尾斜線的那個網址會不會轉到這一頁，會的話記在副本上。排到整個請求的最後：其他外掛的回呼做了什麼，
     * 都碰不到已經送出的頁面，也不會讓別的工作少做（YSCacheIntegrations::redirectsOtherSlash()）。結束時再登記一次，連 shutdown 動作裡
     * 才登記的工作（例如 YSCachePreload 的佇列）也排在它前面。
     */
    private function askOtherSlash( string $host, string $path, string $variant ): void {
        [ $query, $snapshot ] = [ $this->earlyQuery, $this->earlySnapshot ];
        // is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的類別。
        if ( $query !== null && $snapshot !== null && is_callable( [ YSCacheIntegrations::class, 'redirectsOtherSlash' ] ) && is_callable( [ YSCacheEarlyStore::class, 'redirectsHere' ] ) ) {
            $ask = static function () use ( $query, $snapshot, $host, $path, $variant ): void {
                if ( YSCacheIntegrations::redirectsOtherSlash( 'https://' . $host . $path, $query ) ) {
                    YSCacheEarlyStore::redirectsHere( YSCacheEarly::directory(), $host, $path, $variant, $snapshot );
                }
            };
            register_shutdown_function( static function () use ( $ask ): void {
                register_shutdown_function( $ask );
            } );
        }
    }

    private function captureHtml( array $settings, string $nonce, ?string $directory, ?string $key, bool $fastcgi = false, bool $localContactForm = false ): void {
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'GET' ) {
            return;
        }
        $this->htmlCapture = true;
        $baseline = $this->htmlResponseHeaders();
        $fragments = $localContactForm;
        if ( $fragments ) {
            YSCachePublicForms::capture();
        }
        $shared = $fastcgi || $this->edgeHtml ? $this->sharedHtmlState( $nonce, $settings['ttl_seconds'], $fastcgi ) : null;
        $complete = true;
        ob_start( function ( string $html, int $phase ) use ( &$complete, $baseline, $directory, $key, $settings, $shared, $localContactForm, $fragments, $nonce ): string {
            if ( !( $phase & PHP_OUTPUT_HANDLER_FINAL ) || ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) ) {
                $complete = false;
                return $html;
            }
            $responseHtml = $this->rewriteAssets( $html, $settings['providers'] );
            $record = $html;
            if ( $fragments ) {
                try {
                    $record = YSCachePublicForms::pack( $html );
                } catch ( \Throwable $failure ) {
                    $record = null;
                }
            }
            $status = http_response_code();
            // 這次渲染用到的其他外掛的 nonce 讓這一頁只能存這麼久（逐位訪客表單每次重新產生，不計入）。
            $ttl = YSCacheIntegrations::renderedHtmlTtl( $settings['ttl_seconds'], $fragments );
            // 外掛在樣板輸出期間才登記訪客各自的 nonce 身分（nonce_user_logged_out）或改了 nonce 有效期時，頁面裡是這位訪客自己的
            // nonce：與提前快取、LiteSpeed、共用 HTML 的寫入端相同，輸出時再查一次，不寫入。
            try {
                $refused = $ttl <= 0 || ! $complete || headers_sent() || ( $status !== false && $status !== 200 ) || YSCacheIntegrations::nonceVariant() !== $nonce ||
                    ! self::lateHeadersAllowCache( $baseline, $this->htmlResponseHeaders() ) || self::doNotCache() ||
                    ! self::isCompleteHtml( $html ) ||
                    YSCacheEarlyStore::responseNonce( $html ) ||
                    $record === null || ( ! $fragments && ! YSCacheIntegrations::cacheableHtml( $html, $localContactForm ) ) ||
                    YSCacheIntegrations::requesterSpecific( $html ) ||
                    ! apply_filters( 'ys_cache_allow_html', true, $html );
            } catch ( \Throwable $failure ) {
                self::logFailure( $failure );
                $refused = true;
            }
            if ( $refused ) {
                if ( $directory !== null && ! headers_sent() ) {
                    header( 'X-YS-Cache: BYPASS', true );
                }
                return $responseHtml;
            }

            if ( $directory !== null ) {
                YSCacheStorage::write( $directory, $key, $record, $settings['ttl_seconds'] - $ttl );
            }
            $this->rememberTags( time() + $ttl, $html );
            if ( $shared !== null ) {
                $this->releaseSharedHtml( $html, $shared );
            }
            return $responseHtml;
        } );
    }

    private function sharedHtmlState( string $nonce, int $ttl, bool $fastcgi ): array {
        return [ 'nonce' => $nonce, 'expiry' => time() + YSCacheIntegrations::externalHtmlTtl( $ttl ),
            'fastcgi' => $fastcgi, 'headers' => $this->htmlResponseHeaders() ];
    }

    private function htmlResponseHeaders(): array {
        $headers = headers_list();
        if ( ! $this->liteSpeedCandidate ) {
            return $headers;
        }
        // Native cache metadata is written at shutdown, before WordPress flushes its output buffers.
        return array_values( array_filter( $headers, static fn ( string $header ): bool =>
            ! preg_match( '/^X-LiteSpeed-(?:Cache-Control:\s*public(?:,|$)|Tag:|Purge:)/i', $header ) ) );
    }

    private function releaseSharedHtml( string $html, array $state, bool $translated = false ): void {
        if ( ! $translated && ! $this->rewriteAssetsHere() ) {
            // TranslatePress must finish replacing media and markup before an outer cache stores the response.
            $this->pendingSharedHtml = $state;
            return;
        }
        $state['expiry'] = self::renderedExpiry( $state['expiry'] );
        $remaining = $state['expiry'] - time();
        if ( $remaining <= 0 || headers_sent() || ! self::lateHeadersAllowCache( $state['headers'], $this->htmlResponseHeaders(), true ) ||
            ! YSCacheIntegrations::cacheableHtml( $html ) || YSCacheIntegrations::requesterSpecific( $html ) ||
            YSCacheEarlyStore::responseNonce( $html ) ||
            self::doNotCache() || $state['nonce'] !== YSCacheIntegrations::nonceVariant() ) {
            return;
        }
        if ( ! $this->requestGenerationUnchanged() || ! self::lateHeadersAllowCache( $state['headers'], $this->htmlResponseHeaders(), true ) ) {
            return;
        }
        header( $state['fastcgi'] ? 'X-Accel-Expires: @' . $state['expiry'] : 'X-Accel-Expires: 0', true );
        header( 'Cache-Control: public, max-age=0' . ( $this->edgeHtml ? ', s-maxage=' . $remaining : '' ) . ', must-revalidate', true );
        if ( $state['fastcgi'] ) {
            header( 'X-YS-Cache: DELEGATED', true );
        }
    }

    private function requestGenerationUnchanged(): bool {
        return $this->requestPageGenerations !== null
            ? $this->requestPageGenerations === YSCacheSettingsRepo::pageGenerations( self::requestPath() )
            : $this->requestGeneration === YSCacheSettingsRepo::generation();
    }

    /** 這次請求的路徑（不含查詢字串）：頁面世代以路徑分組。 */
    private static function requestPath(): string {
        $path = explode( '?', self::visitorUri(), 2 )[0];
        return $path === '' ? '/' : $path;
    }

    /**
     * 訪客請求的網址：早期快取讀取器交給 WordPress 時記下的網址（YS_CACHE_REQUEST_URI）；沒有讀取器時（關閉早期快取、
     * WP_CACHE 關閉、不是 HTTPS、CDN 模式等）是 YS CACHE 載入時記下的網址（YS_CACHE_LOADED_REQUEST_URI），最後才是 REQUEST_URI。
     * 外掛可能在 plugins_loaded 改寫 REQUEST_URI（例如 TranslatePress SEO Pack 把翻譯後的 slug 換回原文），世代與表單路徑都以訪客的網址為準。
     */
    public static function visitorUri(): string {
        if ( defined( 'YS_CACHE_REQUEST_URI' ) && is_string( YS_CACHE_REQUEST_URI ) ) {
            return YS_CACHE_REQUEST_URI;
        }
        if ( defined( 'YS_CACHE_LOADED_REQUEST_URI' ) && is_string( YS_CACHE_LOADED_REQUEST_URI ) ) {
            return YS_CACHE_LOADED_REQUEST_URI;
        }
        return (string) ( $_SERVER['REQUEST_URI'] ?? '' );
    }

    public function renderCachedPage(): void {
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'HEAD' ) {
            // This is the complete guest HTML response rendered by WordPress.
            echo $this->rewriteAssets( $this->cachedHtml ?? '', self::settings()['providers'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
    }

    private function captureAssets( array $providers ): void {
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'GET' || ! $this->rewriteAssetsHere() ||
            ( ! YSCacheProviders::hasUrlRewriting( $providers ) && ( ! function_exists( 'is_front_page' ) || ! is_front_page() ) ) ) {
            return;
        }
        ob_start( function ( string $html, int $phase ) use ( $providers ): string {
            return ( $phase & PHP_OUTPUT_HANDLER_FINAL ) && !( $phase & PHP_OUTPUT_HANDLER_CLEAN )
                ? $this->rewriteAssets( $html, $providers ) : $html;
        } );
    }

    private function rewriteAssetsHere(): bool {
        global $TRP_LANGUAGE;
        if ( ! class_exists( '\TRP_Translate_Press' ) ) {
            return true;
        }
        $settings = get_option( 'trp_settings', [] );
        return empty( $TRP_LANGUAGE ) || $TRP_LANGUAGE === ( $settings['default-language'] ?? '' );
    }

    private function rewriteAssets( string $html, array $providers ): string {
        if ( ! $this->rewriteAssetsHere() || ! preg_match( '~<!doctype\s+html|<html(?:\s|>)~i', substr( $html, 0, 4096 ) ) ) {
            return $html;
        }
        $html = YSCacheProviders::rewriteHtml( $html, $providers );
        return str_contains( $html, 'ysslide-swiper' ) ? YSCacheCarousel::rewriteHtml( $html ) : $html;
    }

    public function rewriteTranslatedHtml( $html, $language = null, $source = null, $preview = null ) {
        if ( ! is_string( $html ) || ! $this->frontendTemplate || ! empty( $preview ) || ! self::translatesPage() ) {
            return $html;
        }
        if ( $this->earlyCapture ) {
            $html = YSCacheCarousel::completeHeroSources( $html );
        }
        $html = YSCacheProviders::rewriteHtml( $html, self::settings()['providers'] );
        if ( str_contains( $html, 'ysslide-swiper' ) ) {
            $html = YSCacheCarousel::rewriteHtml( $html );
        }
        if ( $this->pendingSharedHtml !== null ) {
            $this->releaseSharedHtml( $html, $this->pendingSharedHtml, true );
            $this->pendingSharedHtml = null;
        }
        return $html;
    }

    /**
     * 自動翻譯 slug：第一次以原文 slug 開啟翻譯頁（/de/hello-world/）時，TranslatePress 在這次渲染裡翻譯並存下 slug，之後把這個網址
     * 轉到 /de/hallo-welt/，內容變更時也只清得到新網址。這份頁面若寫入，原文 slug 的網址會一直送出舊內容直到過期，文章下架後也看得到。
     * 清除這個網址：渲染期間清除過的頁面不會寫入，也不會交給外層快取（requestGenerationUnchanged()），先前寫入的副本（翻譯服務故障時、
     * 另一種裝置）一起清掉。與內容變更無關，不受「自動清除」設定影響，也不通知預載：這個網址之後只會轉址。
     */
    public function slugsTranslated( $information, $translated = null ): void {
        if ( YSCacheIntegrations::addressTranslated( $information, $translated ) ) {
            YSCacheSettingsRepo::invalidatePage( self::requestPath(), false );
        }
    }

    /**
     * 這次 trp_translated_html 的內容是不是整頁。TranslatePress 翻譯整頁時，解碼後是 HTML 的文字（程式碼範例、訪客留言裡的網頁原始碼）與
     * SEO Pack 的 JSON-LD 值會逐一再交給同一個 translate_page()，每一段也套用這個篩選器；訪客收到的頁面是最外層那一次。
     * 有些片段沒有套用篩選器就返回，不能以次數配對，所以看呼叫堆疊。找不到 translate_page() 時不當成整頁，不交給外層快取。
     */
    private static function translatesPage(): bool {
        $calls = array_count_values( array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ), 'function' ) );
        return ( $calls['translate_page'] ?? 0 ) === 1;
    }
}
