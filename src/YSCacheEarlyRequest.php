<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 早期讀取器、寫入端與預載共用的請求判斷，不依賴 WordPress。
 *
 * 送出採 WP Rocket 式排除清單：只有會改變頁面內容的 cookie 才略過，追蹤參數不影響命中。
 * 寫入則更嚴格：只接受不帶 session 或狀態 cookie 的乾淨請求，避免把某位訪客的狀態寫進共用快取。
 */
final class YSCacheEarlyRequest {
    public const PRELOAD_HEADER = 'HTTP_X_YS_CACHE_PRELOAD';

    /**
     * 不影響頁面內容的追蹤參數（取自 WP Rocket 3.24 dynamic-lists，再補上常見廣告平台），都是小寫。openExternalBrowser、openInAppBrowser 由 LINE 的 App
     * 讀，決定用哪個瀏覽器打開連結；_ly_ 開頭的是 Yahoo! JAPAN 搜尋廣告自動加上的點擊編號。
     */
    public const IGNORED_PARAMS = [
        '_bta_c', '_bta_tid', '_ga', '_gl', '_hsenc', '_hsmi', '_ke', '_kx', '_ly_c', '_ly_r', '_ly_rt', '_ly_src', '_sc', '_se', 'adgroupid', 'adid',
        'campaignid', 'dclid', 'dm_i', 'ef_id', 'epik', 'fb_action_ids', 'fb_action_types', 'fb_source', 'fbadid', 'fbclid',
        'gad', 'gad_campaignid', 'gad_source', 'gadid', 'gbraid', 'gclid', 'gclsrc', 'gdffi', 'gdfms', 'gdftrk', 'igshid',
        'irclickid', 'li_fat_id', 'mc_cid', 'mc_eid', 'mibextid', 'mkwid', 'msclkid', 'openexternalbrowser', 'openinappbrowser', 'pcrid', 'rdt_cid', 'redirect_log_mongo_id',
        'redirect_mongo_id', 's_kwcid', 'sb_referer_host', 'sccid', 'srsltid', 'sscid', 'ssp_iaba', 'ssp_iabi', 'ttclid',
        'twclid', 'usqp', 'vgo_ee', 'wbraid', 'wickedid', 'yclid',
    ];
    /** 以這些前綴開頭的參數一律視為追蹤參數。 */
    public const IGNORED_PARAM_PREFIXES = [ 'utm_', 'hsa_', 'mtm_', 'pk_', 'sfmc_', 'trk_' ];

    /**
     * YS CART 前台頁面讀取的參數（商品、分類、分頁）：YS CART 列在外掛清單時另外快取，依參數值各存一份。
     * 是否列入只看未經篩選的外掛清單（YSCacheEarly::ysCartActive()），不看這次請求有沒有載入 YS CART，drop-in 內容才不會隨請求改變。
     * 寫入前由 YSCacheIntegrations::queryVariantAllowed() 確認參數值是 YS CART 自己產生的寫法、指向存在的內容。
     * 沒有 YS CART 時這些名稱屬於其他外掛，照常交給 WordPress；管理員自行加入時與其他設定的參數相同。
     */
    public const YS_CART_QUERY_KEYS = [ 'product', 'ys_ec_cat', 'ys_ec_page' ];

    /**
     * 不是網頁的常見檔案（文件、圖片、影音、壓縮檔與安裝檔）的網址：寫入端只存 HTML，不預載，也不為它們開啟最外層的輸出緩衝。
     * WordPress 的 slug 不含「.」；.html 結尾的網頁不在此列。
     */
    public const NOT_PAGE = '~\.(?:xml|xsl|kml|kmz|rss|atom|rdf|txt|json|csv|ics|vcf|pdf|rtf|epub|docx?|xlsx?|pptx?|od[tsp]|zip|gz|tgz|tar|bz2|xz|7z|rar'
        . '|exe|msi|dmg|iso|apk|jpe?g|png|gif|webp|avif|svg|ico|bmp|tiff?|heic|psd|mp[34]|m4[av]|mpe?g|webm|mov|avi|mkv|wmv|flv|ogv|3gp|wav|flac|og[ga]|aac|wma'
        . '|css|js|woff2?|ttf|otf|eot)\z~i';

    /** 一個請求最多拿掉的追蹤參數段落數；超過時不快取這個請求。 */
    public const MAX_STRIPPED = 32;

    /**
     * 會改變頁面內容或代表私有狀態的 cookie 名稱前綴：帶有就不送快取。
     * YS CART 的 ys_ec_tks_<訂單編號>（下單後給的訂單鑰匙，瀏覽器關閉就消失）不在這裡：只有感謝頁、結帳頁與帳戶頁會讀它，那些頁面都不存，
     * 剛下單的訪客在其他頁面看到的和別人相同。寫入端仍不接受它。
     */
    public const DENY_COOKIES = [
        'wordpress_logged_in_', 'wordpress_sec_', 'wp-postpass_', 'comment_author_', 'wordpressuser_', 'wordpresspass_',
        'ys_ec_session', '__Host-ys_ec_coupon_handoff',
        'blc_products_wish_list', 'blc_products_compare_list', 'yith_wcwl_session_', 'tinv_wishlistkey',
        'woocommerce_current_currency', 'wmc_current_currency', 'woocs_current_currency', 'aelia_cs_selected_currency',
        'wcml_client_currency', 'trp_language', 'woo-share',
        // Weglot 的未公開語言：開過私人連結的訪客在語言切換選單看得到它。
        'weglot_allow_private',
        // Jetpack 電子報的付費訂閱者看得到付費牆後面的內容（Jetpack 也替 WP Super Cache 登記這個 cookie）。
        'wp-jp-premium-content-session',
    ];
    /**
     * 後來才排除的 cookie。上面那份清單寫在每個網站的 drop-in 裡，多一個名稱，更新外掛就會清除全站；這裡的不寫進 drop-in，由讀這份清單的地方
     * 自己加上：cookieReason()（讀取器與寫入端都經過它）、sentCookies() 與 YSCache::earlyStateCookies()。下次 YSCacheEarly::PAGES_VERSION
     * 加 1 時併入上面。
     */
    public const LATER_COOKIES = [ 'yith_wcmcs_currency' ];
    /**
     * 購物車可能有商品：WooCommerce（傳統流程與區塊的 Store API）加入商品時設定前兩個 cookie，購物車清空時刪掉；它們在瀏覽器關閉時
     * 消失，wp_woocommerce_session_ 則保留約兩天，所以重開瀏覽器後回訪、購物車仍有商品的顧客只剩 session cookie。
     * 「對購物車內有商品的顧客也送出快取頁面」關閉時三者都交給 WordPress（WooCommerce 在那次渲染補回購物車 cookie）；
     * 開啟時照常送出快取頁面，由 WooCommerce fragments 更新迷你購物車。迷你購物車片段的快取一律不送給這些訪客。
     * 寫入端不寫入帶這些 cookie 的渲染。
     */
    public const CART_COOKIES = [ 'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_' ];

    /**
     * 寫入端可接受的分析 cookie：只供 JavaScript 或伺服器事件讀取，渲染頁面時不會用到。
     * TikTok 像素在網站網域設 _ttp、_tt_enable_cookie、ttcsid（與 ttcsid_<像素代碼>）、ttclid；LINE Tag 設 __lt__cid、__lt__sid。
     * ys_ec_src_attr 是 YS CART 記下的訂單來源：從外站或帶活動參數進站的每位訪客都有，而且在同一次渲染就寫進 $_COOKIE，只在結帳時讀取。
     * 不列在這裡，從搜尋引擎、廣告或社群進站的訪客就永遠補不上快取。
     * woocommerce_geo_hash 是 WooCommerce「地理位置（支援頁面快取）」的 geolocation.js 記下的所在地雜湊，只有這支腳本讀取
     * （WooCommerce 的 PHP 只在結帳更新時設定它）；頁面依網址的 ?v= 渲染，所以它與 ?v= 相同時照常能寫入（不同時見 evaluate()）。
     * 最後一列是 Polylang、Linguise、Weglot、GTranslate 與 ConveyThis 記住語言或記住轉址過的 cookie，回訪的訪客都有：後四個外掛只用它決定
     * 要不要轉到另一個網址，頁面的內容由網址決定；Polylang 用它決定語言的頁面另有標記（prefersLanguage()）。
     */
    public const ANALYTICS_COOKIES = [
        '_ga', '_gid', '_gat', '_gcl_', '_fbp', '_fbc', '_ttp', '_tt_enable_cookie', 'ttcsid', 'ttclid', '__lt__', '_clck', '_clsk', '_uet', '_pin_', 'sbjs_',
        'pys_', 'last_pys', 'pysTrafficSource', 'last_pysTrafficSource', 'pbid', 'select_prod_list', 'productlist',
        'ys_ec_src_attr', 'woocommerce_geo_hash',
        'pll_language', 'linguise_lang', 'WG_CHOOSE_ORIGINAL', 'gt_auto_switch', 'conveythis-autoredirected',
    ];

    /**
     * 寫入端另外接受的 cookie，名稱要完全相同：第三方腳本在瀏覽器裡設的訪客識別碼，網站的 PHP 不讀，或只在送出表單、送出統計資料時讀，
     * 渲染頁面時用不到。回訪的訪客都帶著它們，不接受的話，他們開的頁面都不會存，也不能當重做頁面的那一個。
     * 不用前綴比對：名稱相近的 cookie 可能是 PHP 會讀的，例如 Brevo 外掛的 email_id、session_id 與 tracking_email。
     * - WR_UNQ_VID、WR_ACT_ARR：WiserReview 評論工具的訪客編號，以及訪客看過哪些評論區塊。
     * - sib_cuid：Brevo（Sendinblue）追蹤腳本的訪客編號。
     * - _wpfuuid：WPForms 的訪客編號，PHP 只在送出表單時記下。
     * - awca_ga4_session_id：Advanced WC Analytics 從 gtag 取得的工作階段編號，PHP 只放進送給 GA4 的資料。
     */
    public const BROWSER_COOKIES = [ 'WR_UNQ_VID', 'WR_ACT_ARR', 'sib_cuid', '_wpfuuid', 'awca_ga4_session_id' ];

    /**
     * 最近看過的商品，名稱要完全相同：woocommerce_recently_viewed 是 WooCommerce（與 JetWooBuilder 等外掛）的，se-recently-viewed-products 是
     * Smart Search for WooCommerce（Searchanise）的。訪客開過一件由 WordPress 產生的商品頁之後就有，後者保留 180 天。
     * 和 BROWSER_COOKIES 不同，PHP 會讀，也會印在頁面上（後者印在每一頁），所以呼叫端在渲染期間從 $_COOKIE 拿掉它們（YSCache::hideViewed()）
     * 並這樣告訴 writerPath() 時，才不妨礙寫入：存下的頁面和新訪客做的相同，與命中快取的頁面一樣沒有誰的清單。
     */
    public const VIEWED_COOKIES = [ 'woocommerce_recently_viewed', 'se-recently-viewed-products' ];

    /**
     * YS CACHE 的空購物車標記。YS CART 只有工作階段 cookie、沒有「購物車有商品」的 cookie，
     * 所以由 YSCacheEmptyCart 在經過 PHP 的回應裡確認購物車是空的，才發出綁定這個工作階段的標記。
     */
    public const EMPTY_CART_COOKIE = 'ys_cache_empty_cart';

    /**
     * YS CART 3.0.7 起的購物車記號：<購物車的代號>.<時間，毫秒>.<件數>。頁首的腳本照它印出件數，抽屜打開時才問 YS CART，所以快取頁也能給
     * 購物車有商品的訪客看。舊版只有兩段，那時件數還是由 PHP 印的。內容只由那支腳本使用，讀取器只看寫法。
     */
    public const CART_MARK_COOKIE = 'ys_ec_cart_mark';
    private const CART_MARK = '~\A[0-9a-f]{16}\.[0-9]{13}\.[0-9]{1,6}\z~';

    /** 代理轉送的主機標頭：主題或外掛可能信任它們組出網址。 */
    private const FORWARDED_HOST_HEADERS = [ 'HTTP_X_FORWARDED_HOST', 'HTTP_X_HOST', 'HTTP_X_ORIGINAL_HOST', 'HTTP_X_HTTP_HOST_OVERRIDE' ];
    /** 代理轉送的協定標頭，值必須是 https。 */
    private const FORWARDED_SCHEME_HEADERS = [ 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_SCHEME', 'HTTP_X_SCHEME', 'HTTP_X_URL_SCHEME' ];
    /** 代理轉送的 HTTPS 開關，值必須是 on。 */
    private const FORWARDED_SSL_HEADERS = [ 'HTTP_X_FORWARDED_SSL', 'HTTP_FRONT_END_HTTPS' ];

    /** 會改變回應意義的請求標頭：帶有就交給 WordPress。 */
    private const UNSAFE_HEADERS = [
        'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'PHP_AUTH_DIGEST', 'AUTH_TYPE', 'REMOTE_USER', 'REDIRECT_REMOTE_USER',
        'HTTP_X_AUTH_TOKEN', 'HTTP_X_API_KEY', 'HTTP_X_WP_NONCE', 'HTTP_ORIGIN',
        'HTTP_RANGE', 'HTTP_IF_RANGE', 'HTTP_IF_MATCH', 'HTTP_IF_UNMODIFIED_SINCE',
        'HTTP_X_HTTP_METHOD_OVERRIDE', 'HTTP_X_METHOD_OVERRIDE', 'HTTP_TRANSFER_ENCODING', 'TRANSFER_ENCODING',
        'HTTP_X_FORWARDED_USER', 'HTTP_PROXY_AUTHORIZATION',
        'HTTP_X_YS_GUEST_TOKEN', 'HTTP_CART_TOKEN', 'HTTP_X_CART_TOKEN', 'HTTP_X_WC_STORE_API_NONCE',
        'HTTP_X_WC_STORE_API_TOKEN', 'HTTP_WC_STORE_API_NONCE', 'HTTP_NONCE', 'HTTP_X_WOOCOMMERCE_CART_TOKEN',
        'HTTP_X_WP_LOCALE', 'HTTP_X_WP_LANGUAGE', 'HTTP_X_LANGUAGE', 'HTTP_X_LOCALE', 'HTTP_X_OVERRIDE_LOCALE',
        'HTTP_X_TRP_LANGUAGE', 'HTTP_X_TRANSLATEPRESS_LANGUAGE', 'HTTP_X_WPML_LANGUAGE', 'HTTP_X_FORWARDED_LANGUAGE',
        'HTTP_X_ORIGINAL_URL', 'HTTP_X_ORIGINAL_URI', 'HTTP_X_REWRITE_URL',
        // 看得到 Weglot 的未公開語言，以及 Weglot 視覺編輯器的工作階段（外掛原樣轉給翻譯服務，頁面是編輯中的翻譯）：任何人都能送。
        'HTTP_WEGLOT_PRIVATE', 'HTTP_WG_EDITOR_SESSION',
    ];

    /**
     * 翻譯服務替某個語言抓原文頁來翻譯時帶的標頭，值是語言代碼：Linguise 向網站自己抓，GTranslate 付費版由它的翻譯網路抓。
     * 外掛依這個標頭改變頁面：兩者都換文字方向，Linguise 另外在 WooCommerce 的 AJAX 網址加上語言。網站啟用的語言（設定的
     * translation_headers，見 YSCacheEarly::translationHeaders()）各存一份；其他值交給 WordPress，因為任何人都能送這個標頭，
     * 不能讓它改到共用的副本。
     */
    public const TRANSLATION_HEADERS = [ 'HTTP_LINGUISE_ORIGINAL_LANGUAGE', 'HTTP_X_GT_LANG' ];

    /** 同步時未提供清單的預設排除 cookie（包含購物車）。 */
    public static function defaultDenyCookies(): array {
        return [ ...self::DENY_COOKIES, ...self::CART_COOKIES ];
    }

    /**
     * 判斷能否送出早期快取。
     *
     * @return array{path:string,variant:string}|string 可送出時回傳路徑與變體（carts：只能送 YS CART 說可以給有商品的訪客看的副本）；否則回傳略過原因。
     */
    public static function evaluate( array $server, array $cookies, array $config ): array|string {
        $path = self::common( $server, $config );
        if ( ! is_array( $path ) ) {
            return $path;
        }
        $shopper = self::markedCarts( $cookies, $config );
        $cookie = self::cookieReason( $server, $cookies, $config, [], $shopper );
        if ( $cookie !== null ) {
            return $cookie;
        }
        // WooCommerce「地理位置（支援頁面快取）」：訪客的所在地已記在 woocommerce_geo_hash，網址的 ?v= 卻是別處的（例如別國朋友分享的
        // 連結）。交給 WordPress，由 WooCommerce 轉到訪客自己的所在地；送出副本就不會被修正，因為 geolocation.js 問到的所在地與 cookie
        // 相同時不轉址。還沒有這個 cookie 的訪客由那支腳本轉址，照常送出。值以 queryParts() 的同一種寫法比對。
        $location = $cookies['woocommerce_geo_hash'] ?? '';
        $query = '&' . ( $path['query'] ?? '' ) . '&';
        if ( is_string( $location ) && $location !== '' && str_contains( $query, '&v=' )
            && ! str_contains( $query, '&v=' . YSCacheEarlyStore::canonicalPath( rawurlencode( $location ) ) . '&' ) ) {
            return 'cookie';
        }
        $variant = self::variant( $server, $config );
        if ( $variant === null ) {
            return 'header';
        }
        // query：另外快取參數的正規化字串（有才帶）；strip：讀取器交回 WordPress 前要拿掉的追蹤參數段落（有才帶）；
        // tidy：查詢字串有空段落，交回 WordPress 前要一起拿掉（有才帶）；alias：另外快取的參數是編碼過的別名寫法（有才帶）。
        return [ 'path' => $path['path'], 'variant' => $variant ] + array_intersect_key( $path, [ 'query' => true, 'strip' => true, 'tidy' => true, 'alias' => true ] )
            + ( $shopper === [] ? [] : [ 'carts' => true ] );
    }

    /**
     * 帶有排除清單（加上 $extra）裡的 cookie，或 Cookie 標頭解析不出來時回傳 'cookie'。YS CACHE 確認購物車是空的 YS CART 工作階段，以及
     * $allowed 裡的（markedCarts()）不算。排除清單裡的正規式（regex: 開頭的規則）在 deny_cookie_patterns，有這種規則時才有這一項。
     * PHP 把名稱裡的「.」、「[」與空白換成底線：排除規則照瀏覽器看到的名稱寫（my.member）時，也以 Cookie 標頭裡原本的名稱比對。
     */
    private static function cookieReason( array $server, array $cookies, array $config, array $extra = [], array $allowed = [] ): ?string {
        $deny = [ ...(array) ( $config['deny_cookies'] ?? self::defaultDenyCookies() ), ...self::LATER_COOKIES, ...$extra ];
        $patterns = (array) ( $config['deny_cookie_patterns'] ?? [] );
        $allowed += self::verifiedEmptyCarts( $cookies, $config );
        foreach ( array_keys( $cookies ) as $name ) {
            if ( ! is_string( $name ) || ( ! isset( $allowed[ $name ] ) && ( self::matches( $name, $deny ) || self::matchesPattern( $name, $patterns ) ) ) ) {
                return 'cookie';
            }
        }
        $header = (string) ( $server['HTTP_COOKIE'] ?? '' );
        // 內建的名稱都沒有這三種字元，只有網站自己的規則才需要看原本的名稱。
        if ( $header !== '' && ( $patterns !== [] || preg_grep( '~[.\[ ]~', array_filter( $deny, 'is_string' ) ) ) ) {
            foreach ( explode( ';', $header ) as $pair ) {
                $name = ltrim( explode( '=', $pair, 2 )[0], " \t\n\r\v\f" );
                if ( strpbrk( $name, '.[ ' ) !== false && ( self::matches( $name, $deny ) || self::matchesPattern( $name, $patterns ) ) ) {
                    return 'cookie';
                }
            }
        }
        return ! $cookies && trim( $header ) !== '' ? 'cookie' : null;
    }

    /** Cookie 標頭裡的名稱在 $_COOKIE 裡的鍵：PHP 換掉空白、「.」與「[」的規則與查詢字串相同，把名稱編碼後交給 parse_str()。 */
    public static function cookieKey( string $name ): string {
        parse_str( rawurlencode( $name ) . '=', $parsed );
        return $parsed ? (string) array_key_first( $parsed ) : '';
    }

    /**
     * WooCommerce 迷你購物車片段的請求：cart-fragments.js 在每個分頁的第一頁，把 POST 送到 home_url( '/?wc-ajax=get_refreshed_fragments' )
     * （TranslatePress 的語言首頁也一樣）。購物車是空的訪客拿到的回應人人相同，WP Rocket 也快取這個回應；讀取器在 WordPress 載入前送出。
     * 帶購物車或 WooCommerce 工作階段的 cookie（CART_COOKIES，不論「對購物車內有商品的顧客也送出快取頁面」的設定：重開瀏覽器後
     * 只剩工作階段 cookie 的顧客購物車可能仍有商品）、帶排除清單裡的 cookie，或其他標頭不像同網站的 AJAX 時交給 WordPress。
     *
     * @return array{path:string,variant:string,query:string}|string|null 不是這種請求（或網站沒有 WooCommerce）時回傳 null，照一般頁面處理；
     *                                                                    是這種請求但不能送出快取時回傳略過原因；可以送出時回傳快取鍵。
     */
    public static function fragmentsRequest( array $server, array $cookies, array $config ): array|string|null {
        $uri = (string) ( $server['REQUEST_URI'] ?? '' );
        $mark = strpos( $uri, '?' );
        $method = (string) ( $server['REQUEST_METHOD'] ?? '' );
        if ( empty( $config['woo_fragments'] ) || $mark === false || substr( $uri, $mark + 1 ) !== YSCacheEarlyStore::FRAGMENTS_QUERY ||
            ( $method !== 'POST' && $method !== 'GET' ) ) {
            return null;
        }
        $path = substr( $uri, 0, $mark );
        if ( ! YSCacheEarlyStore::validRequestPath( $path ) || ! in_array( YSCacheEarlyStore::canonicalPath( $path ), self::homePaths( $config ), true ) ) {
            return null;
        }
        $host = (string) ( $config['host'] ?? '' );
        if ( $host === '' || ! in_array( strtolower( (string) ( $server['HTTPS'] ?? '' ) ), [ 'on', '1' ], true ) ||
            strcasecmp( (string) ( $server['HTTP_HOST'] ?? '' ), $host ) !== 0 ||
            self::forwardedLanguageHost( $server, is_array( $config['language_hosts'] ?? null ) ? $config['language_hosts'] : [] ) ) {
            return 'host';
        }
        if ( isset( $server['QUERY_STRING'] ) && (string) $server['QUERY_STRING'] !== YSCacheEarlyStore::FRAGMENTS_QUERY ) {
            return 'query';
        }
        // 瀏覽器對同網站的 POST 也會帶 Origin：必須是這個網站本身。其他會改變回應意義的標頭與頁面相同。
        $origin = (string) ( $server['HTTP_ORIGIN'] ?? '' );
        if ( $origin !== '' && strcasecmp( $origin, 'https://' . $host ) !== 0 ) {
            return 'header';
        }
        foreach ( self::UNSAFE_HEADERS as $name ) {
            if ( $name !== 'HTTP_ORIGIN' && isset( $server[ $name ] ) && $server[ $name ] !== '' ) {
                return 'header';
            }
        }
        if ( isset( $server['PHP_AUTH_USER'] ) || isset( $server['PHP_AUTH_PW'] ) || (int) ( $server['CONTENT_LENGTH'] ?? 0 ) > 256 ) {
            return 'header';
        }
        $cookie = self::cookieReason( $server, $cookies, $config, self::CART_COOKIES );
        if ( $cookie !== null ) {
            return $cookie;
        }
        if ( self::agentListed( (array) ( $config['deny_agents'] ?? [] ), (string) ( $server['HTTP_USER_AGENT'] ?? '' ) ) ) {
            return 'agent';
        }
        $variant = self::variant( $server, $config );
        return $variant === null ? 'header' : [ 'path' => YSCacheEarlyStore::canonicalPath( $path ), 'variant' => $variant, 'query' => YSCacheEarlyStore::FRAGMENTS_QUERY ];
    }

    /** 迷你購物車片段的回應能否寫入共用快取：讀取器可以送出，cookie 只有寫入端接受的那些（$hidden 也與 writerPath() 相同），代理轉送的主機一致。 */
    public static function fragmentsWriterPath( array $server, array $cookies, array $config, array $hidden = [] ): ?array {
        $request = self::fragmentsRequest( $server, $cookies, $config );
        if ( ! is_array( $request ) || ! self::forwardedMatches( $server, (string) ( $config['host'] ?? '' ) ) ) {
            return null;
        }
        return self::writable( $cookies, $config, $hidden ) ? $request : null;
    }

    /** 網站首頁與 TranslatePress 各語言首頁的標準路徑（迷你購物車片段的請求只送到這些路徑，見 YSCacheEarly::fragmentsHomes()）。 */
    private static function homePaths( array $config ): array {
        $homes = is_array( $config['fragments_homes'] ?? null ) ? $config['fragments_homes'] : [ (string) ( $config['home_path'] ?? '/' ) ];
        return array_map( [ YSCacheEarlyStore::class, 'canonicalPath' ], array_values( array_filter( $homes, 'is_string' ) ) );
    }

    /**
     * 判斷這次 WordPress 渲染能否寫入共用快取：不能帶 session 或狀態 cookie，查詢字串只能是另外快取的參數
     * （追蹤參數應已由讀取器拿掉；還留著就不寫入，頁面可能印出了這位訪客的追蹤值），
     * 代理轉送的主機、協定與連接埠也必須與這次請求一致。
     *
     * @param string[] $hidden 呼叫端會先從 $_COOKIE 拿掉、頁面看不到的 cookie（VIEWED_COOKIES）。
     * @return array{path:string,variant:string,query?:string}|null
     */
    public static function writerPath( array $server, array $cookies, array $config, array $hidden = [] ): ?array {
        $uri = (string) ( $server['REQUEST_URI'] ?? '' );
        $mark = strpos( $uri, '?' );
        $query = $mark === false ? '' : substr( $uri, $mark + 1 );
        // 伺服器回報的查詢字串必須與網址相同（讀取器拿掉追蹤參數時兩者一起改）。
        if ( isset( $server['QUERY_STRING'] ) && (string) $server['QUERY_STRING'] !== $query ) {
            return null;
        }
        $request = self::evaluate( $server, $cookies, $config );
        // 讀取器沒有整理查詢字串（帶追蹤參數或空段落）的請求，WordPress 看到的網址與快取鍵不同，不寫入；
        // 參數名稱或值是編碼過的別名寫法時，WordPress 會把這個寫法印進頁面，也不寫入。
        if ( ! is_array( $request ) || ! empty( $request['strip'] ) || ! empty( $request['tidy'] ) || ! empty( $request['alias'] )
            || self::dataRequest( $server ) || ! self::forwardedMatches( $server, (string) ( $config['host'] ?? '' ) ) ) {
            return null;
        }
        // 工作階段已過期、只剩空購物車標記的訪客和一般訪客相同；帶著工作階段本身仍不寫入。
        // PHP session cookie（例如 PixelYourSite 在購物車片段請求開的 PHPSESSID）照常是寫入候選，與 WP Rocket 相同：共用渲染請
        // PixelYourSite 不開 session，渲染時仍有程式開啟這位訪客的 session 時，寫入端在輸出時放棄（YSCache::readVisitorSession()）。
        return self::writable( $cookies, $config, $hidden ) ? $request : null;
    }

    /**
     * 瀏覽器送來的 cookie：$cookies（$_COOKIE）去掉外掛在這次請求才寫進去、Cookie 標頭裡沒有的名稱，例如 Simple Membership 在 init 替
     * 每位新訪客產生、只用來找表單訊息的 swpm_session。這種 cookie 不是訪客帶來的狀態，與渲染時送出的回應 cookie 相同：不存入副本，
     * 名稱代表個人化或值印在頁面上時不寫入（YSCache::earlyHeaders()、YSCacheIntegrations::printsRequestIdentity()）。排除清單與購物車的
     * cookie 一律保留，照舊不寫入。
     */
    public static function sentCookies( array $cookies, string $header, array $config ): array {
        $sent = [];
        // PHP 以「;」分段、去掉名稱開頭的空白字元，名稱不解碼。
        foreach ( explode( ';', $header ) as $pair ) {
            $key = self::cookieKey( ltrim( explode( '=', $pair, 2 )[0], " \t\n\r\v\f" ) );
            if ( $key !== '' ) {
                $sent[ $key ] = true;
            }
        }
        $keep = [ ...(array) ( $config['deny_cookies'] ?? self::defaultDenyCookies() ), ...self::LATER_COOKIES, ...self::CART_COOKIES ];
        $patterns = (array) ( $config['deny_cookie_patterns'] ?? [] );
        return array_filter( $cookies, static fn ( $name ): bool => isset( $sent[ $name ] ) || self::matches( (string) $name, $keep ) ||
            self::matchesPattern( (string) $name, $patterns ), ARRAY_FILTER_USE_KEY );
    }

    /**
     * WordPress 會當成 JSON 或 XML 的請求（wp_is_json_request()、wp_is_xml_request() 看 Accept 與 Content-Type）。瀏覽器開頁面不會這樣送，
     * 但 Accept 同時列出 text/html 就能通過讀取器，而且任何人都能送。外掛在載入時就依它決定怎麼處理這一頁（例如 Weglot 不翻譯、也不印
     * 語言切換），比寫入端把 Accept 換成固定值（YSCache::captureEarly()）更早：渲染結果不寫入，已經存好的頁面照常送出；
     * 宣告依 Accept、Content-Type 協商的頁面除外（YSCacheEarlyStore::negotiatedVary()），外掛對這種請求回別的格式。
     */
    public static function dataRequest( array $server ): bool {
        return preg_match( '~json|text/xml|(?:rss|atom|rdf)\+xml|xml\+oembed~i',
            (string) ( $server['HTTP_ACCEPT'] ?? '' ) . ' ' . (string) ( $server['CONTENT_TYPE'] ?? '' ) ) === 1;
    }

    /**
     * 方法、主機、路徑、查詢字串與標頭檢查。
     *
     * @return array{path:string}|string 通過時回傳標準路徑；否則回傳略過原因。
     */
    private static function common( array $server, array $config ): array|string {
        $method = (string) ( $server['REQUEST_METHOD'] ?? '' );
        if ( $method !== 'GET' && $method !== 'HEAD' ) {
            return 'method';
        }
        $host = (string) ( $config['host'] ?? '' );
        if ( $host === '' || ! in_array( strtolower( (string) ( $server['HTTPS'] ?? '' ) ), [ 'on', '1' ], true ) ||
            strcasecmp( (string) ( $server['HTTP_HOST'] ?? '' ), $host ) !== 0 ) {
            return 'host';
        }
        // 代理以網站主機轉送語言網域（TranslatePress Multiple Domains）的請求、原網域放在 X-Forwarded-Host 這類標頭時，
        // WordPress 依轉送標頭以該語言渲染：不送出網站本身（預設語言）的副本。其他轉送主機照常送出（代理常帶內部主機名稱）。
        $languages = is_array( $config['language_hosts'] ?? null ) ? $config['language_hosts'] : [];
        if ( $languages !== [] && self::forwardedLanguageHost( $server, $languages ) ) {
            return 'host';
        }
        $uri = (string) ( $server['REQUEST_URI'] ?? '' );
        $mark = strpos( $uri, '?' );
        $path = $mark === false ? $uri : substr( $uri, 0, $mark );
        if ( ! YSCacheEarlyStore::validRequestPath( $path ) || self::slugAlias( $path, $config ) ) {
            return 'path';
        }
        $query = $mark === false ? [ 'query' => '', 'strip' => [] ] : self::queryParts( substr( $uri, $mark + 1 ), $config );
        if ( $query === null ) {
            return 'query';
        }
        foreach ( self::UNSAFE_HEADERS as $name ) {
            if ( isset( $server[ $name ] ) && $server[ $name ] !== '' ) {
                return 'header';
            }
        }
        // Android 內建瀏覽器（LINE、Facebook、Instagram）會以 X-Requested-With 帶上 App 套件名稱，只有 AJAX 才略過。
        if ( strcasecmp( trim( (string) ( $server['HTTP_X_REQUESTED_WITH'] ?? '' ) ), 'XMLHttpRequest' ) === 0 ) {
            return 'header';
        }
        if ( isset( $server['PHP_AUTH_USER'] ) || isset( $server['PHP_AUTH_PW'] ) ||
            ( isset( $server['CONTENT_LENGTH'] ) && $server['CONTENT_LENGTH'] !== '' && (string) $server['CONTENT_LENGTH'] !== '0' ) ) {
            return 'header';
        }
        $accept = (string) ( $server['HTTP_ACCEPT'] ?? '' );
        if ( $accept !== '' && ! preg_match( '~(?:^|,)\s*(?:text/html|\*/\*)(?:\s*[;,]|$)~i', $accept ) ) {
            return 'header';
        }
        if ( self::agentListed( (array) ( $config['deny_agents'] ?? [] ), (string) ( $server['HTTP_USER_AGENT'] ?? '' ) ) ) {
            return 'agent';
        }
        // %E6 與 %e6 是同一個網址：讀取端與寫入端都用標準路徑，同一頁只存一份。
        $request = [ 'path' => YSCacheEarlyStore::canonicalPath( $path ) ];
        if ( $query['query'] !== '' ) {
            $request['query'] = $query['query'];
        }
        if ( $query['strip'] !== [] ) {
            $request['strip'] = $query['strip'];
        }
        if ( ! empty( $query['tidy'] ) ) {
            $request['tidy'] = true;
        }
        if ( ! empty( $query['alias'] ) ) {
            $request['alias'] = true;
        }
        return $request;
    }

    /**
     * 搜尋結果也快取（cache_search）時依值各存一份的參數：WordPress 的搜尋字詞，以及 WooCommerce（post_type）與 Blocksy（ct_post_type）的
     * 搜尋表單另外帶的內容類型。
     */
    private const SEARCH_QUERY_KEYS = [ 's', 'post_type', 'ct_post_type' ];

    /**
     * 查詢字串怎麼處理，比照 WP Rocket 與 WP Fastest Cache 的允許清單：
     * - 追蹤參數（內建清單與設定的 ignore_params）不影響快取鍵。讀取器在 WordPress 載入前把它們拿掉，
     *   未命中時渲染的是乾淨網址，存進去的頁面不會印出這位訪客的追蹤值；瀏覽器網址列仍保留參數。
     * - 另外快取的參數（cache_query：YS CART 的 product 等，以及設定的參數）依參數值各存一份。
     *   同一參數同時列在兩邊時，以另外快取為準（內容參數不能被當成追蹤參數送錯頁）。
     * - 搜尋結果也快取（cache_search）時，搜尋字詞與跟著它的內容類型（SEARCH_QUERY_KEYS）和另外快取的參數相同。
     * - 其他參數一律交給 WordPress，不讀也不寫：可能是加入購物車、搜尋、預覽或一次性權杖。
     * - 空段落（/foo/?、?&&、廣告平台在 ? 後面接 &fbclid=）不影響內容：與追蹤參數一起拿掉，WordPress 渲染的是整理後的網址。
     * - 另外快取的參數名稱是編碼過的寫法（%63olor=red），或值把英數字與 - . _ ~ 編碼（product=abc%2Dsoap）時標記 alias：
     *   已有的副本照常送出（內容與正規寫法相同），但未命中時原樣交給 WordPress、不寫入，
     *   因為 WordPress 會把渲染時的網址印進頁面（例如 TranslatePress 的 hreflang），別名寫法會送給之後所有訪客。
     *   瀏覽器與表單會產生的寫法照常寫入：十六進位大小寫、以 + 表示空白、未編碼的保留字元。
     *
     * @return array{query:string,strip:string[],tidy:bool,alias:bool}|null query 是正規化後的另外快取參數（依名稱排序、值重新編碼成小寫十六進位），
     *                                                 strip 是要拿掉的追蹤參數原始段落，tidy 表示查詢字串有空段落（? 後面是空的也算），
     *                                                 alias 表示另外快取的參數是編碼過的別名寫法；不能快取時回傳 null。
     */
    public static function queryParts( string $query, array $config ): ?array {
        if ( strlen( $query ) > 4096 ) {
            return null;
        }
        $keys = array_values( array_filter( (array) ( $config['cache_query'] ?? [] ), 'is_string' ) );
        $search = empty( $config['cache_search'] ) ? [] : array_diff( self::SEARCH_QUERY_KEYS, $keys );
        $extra = (array) ( $config['ignore_params'] ?? [] );
        $cached = [];
        $strip = [];
        $tidy = false;
        $alias = false;
        foreach ( explode( '&', $query ) as $pair ) {
            if ( $pair === '' ) {
                $tidy = true;
                continue;
            }
            [ $rawName, $rawValue ] = array_pad( explode( '=', $pair, 2 ), 2, '' );
            // 與 PHP 填入 $_GET 相同的解碼方式（+ 為空白、解 %XX），應用程式看到相同參數的網址才對應同一份快取。
            $name = urldecode( $rawName );
            if ( in_array( $name, $keys, true ) || in_array( $name, $search, true ) ) {
                $value = urldecode( $rawValue );
                // 同一參數出現兩次（PHP 取最後一個）、值過長、不是 UTF-8 或含控制字元時不快取。
                if ( isset( $cached[ $name ] ) || strlen( $value ) > 512 || preg_match( '//u', $value ) !== 1 || preg_match( '~[\x00-\x1f\x7f]~', $value ) ) {
                    return null;
                }
                $alias = $alias || $rawName !== $name || YSCacheEarlyStore::encodesUnreserved( $rawValue );
                $cached[ $name ] = $value;
                continue;
            }
            $lower = strtolower( rawurldecode( str_replace( '+', ' ', $rawName ) ) );
            if ( $lower !== '' && ( in_array( $lower, self::IGNORED_PARAMS, true ) || in_array( $lower, $extra, true )
                || self::matches( $lower, self::IGNORED_PARAM_PREFIXES ) ) ) {
                $strip[] = $pair;
                // 正常的廣告與電子報網址不到 20 個追蹤參數；數百個參數只會讓寫入端的檢查變慢，整個交給 WordPress。
                if ( count( $strip ) > self::MAX_STRIPPED ) {
                    return null;
                }
                continue;
            }
            return null;
        }
        // 單獨出現的內容類型不是搜尋：WordPress 以它決定頁面（?post_type=product 是商店頁的別名）。
        if ( ! isset( $cached['s'] ) && array_intersect_key( $cached, array_flip( $search ) ) !== [] ) {
            return null;
        }
        ksort( $cached, SORT_STRING );
        $parts = [];
        foreach ( $cached as $name => $value ) {
            $parts[] = $name . '=' . YSCacheEarlyStore::canonicalPath( rawurlencode( $value ) );
        }
        $canonical = implode( '&', $parts );
        return strlen( $canonical ) > YSCacheEarlyStore::MAX_QUERY_LENGTH ? null : [ 'query' => $canonical, 'strip' => $strip, 'tidy' => $tidy, 'alias' => $alias ];
    }

    /**
     * 讀取器把請求交回 WordPress 渲染前，拿掉追蹤參數的原始段落與空段落：REQUEST_URI、QUERY_STRING（與 REDIRECT_QUERY_STRING）、
     * $_GET 與 $_REQUEST 一起改，WordPress、主題與外掛看到的就是乾淨網址，存進共用快取的頁面不會印出這位訪客的追蹤值。
     * 查詢字串整理後是空的時連 ? 一起拿掉。伺服器回報的查詢字串與網址不同時不改它（寫入端看到不一致就不寫入）。
     *
     * @return string 拿掉的追蹤段落（以 & 相連）；只拿掉空段落或沒有要整理的內容時回傳空字串。
     */
    public static function stripQuery( array &$server, array &$get, array &$request, array $segments ): string {
        $uri = (string) ( $server['REQUEST_URI'] ?? '' );
        $mark = strpos( $uri, '?' );
        $segments = array_values( array_filter( $segments, static fn ( $segment ): bool => is_string( $segment ) && $segment !== '' ) );
        if ( $mark === false ) {
            return '';
        }
        $original = substr( $uri, $mark + 1 );
        $query = self::withoutSegments( $original, $segments );
        // 沒有追蹤段落、也沒有空段落要拿掉：什麼都不改。
        if ( $segments === [] && $query === $original && $original !== '' ) {
            return '';
        }
        $server['REQUEST_URI'] = substr( $uri, 0, $mark ) . ( $query === '' ? '' : '?' . $query );
        foreach ( [ 'QUERY_STRING', 'REDIRECT_QUERY_STRING' ] as $key ) {
            if ( isset( $server[ $key ] ) && $server[ $key ] === $original ) {
                $server[ $key ] = $query;
            }
        }
        // CGI 開啟 register_argc_argv 時，argv 是以 + 切開的查詢字串。
        if ( isset( $server['argv'] ) && is_array( $server['argv'] ) && implode( '+', $server['argv'] ) === $original ) {
            $server['argv'] = $query === '' ? [] : explode( '+', $query );
            $server['argc'] = count( $server['argv'] );
        }
        $kept = [];
        parse_str( $query, $kept );
        $before = $get;
        if ( ! isset( $server['QUERY_STRING'] ) || $server['QUERY_STRING'] === $query ) {
            // PHP 由原本的查詢字串建立 $_GET：改以拿掉追蹤參數後的查詢字串重建，與乾淨網址的請求完全相同。
            // 不能只刪掉被拿掉的名稱：參數超過 max_input_vars 或巢狀層數上限時，PHP 會漏掉保留下來的參數（例如 product）。
            $get = $kept;
            // $_REQUEST 保留不是來自 $_GET 的值（request_order 含 C 時，同名 cookie 會蓋過查詢參數）。
            $others = array_filter( $request, static fn ( $value, $name ): bool => ! array_key_exists( $name, $before ) || $before[ $name ] !== $value, ARRAY_FILTER_USE_BOTH );
            $request = $others + $kept;
            return implode( '&', $segments );
        }
        // 伺服器回報的查詢字串與網址不同（寫入端不會寫入）：只拿掉追蹤參數的名稱，以 PHP 自己的解析取得（與 $_GET 相同的解碼與 . → _ 轉換）。
        $removed = [];
        parse_str( implode( '&', $segments ), $removed );
        foreach ( array_keys( $removed ) as $name ) {
            $fromGet = array_key_exists( $name, $request ) && array_key_exists( $name, $before ) && $request[ $name ] === $before[ $name ];
            unset( $get[ $name ] );
            if ( $fromGet ) {
                unset( $request[ $name ] );
            }
        }
        return implode( '&', $segments );
    }

    /**
     * 讀取器只在這次渲染可能寫入共用快取時才拿掉追蹤參數：排除路徑與公開表單路徑、帶有寫入端不接受的 cookie（同意聲明、
     * 工作階段等；PHP session cookie 可以寫入）或代理標頭不一致的請求不會寫入，拿掉參數只會讓頁面裡讀取 $_GET 的表單與外掛少了追蹤值，所以原樣交給 WordPress。
     * cookie 以寫入端預設的分析 cookie 清單判斷（ys_cache_writer_cookie_prefixes 篩選器加入的名稱不在 drop-in 裡，帶這些 cookie 的追蹤造訪照舊不寫入）。
     * 檔案的網址（NOT_PAGE）也不寫入，同樣原樣交給 WordPress：送檔的程式看得到參數，也不必開補轉址參數的那一層
     * （PHP 以 readfile() 一次寫入的檔案會整份收進那一層，見 restoreRedirects()）。
     */
    public static function strippable( array $server, array $cookies, array $config, string $path ): bool {
        // 升級途中，舊版 drop-in 仍以沒有 never_store_paths 的設定呼叫新的讀取器：不知道哪些路徑不寫入，就不拿掉參數。
        if ( ! array_key_exists( 'never_store_paths', $config ) || preg_match( self::NOT_PAGE, rtrim( $path, '/' ) ) ||
            self::pathListed( (array) $config['never_store_paths'], $path ) ||
            ! self::forwardedMatches( $server, (string) ( $config['host'] ?? '' ) ) ) {
            return false;
        }
        return self::writable( $cookies, [ 'session_name' => (string) ini_get( 'session.name' ) ], self::VIEWED_COOKIES ) &&
            ! ( ! $cookies && trim( (string) ( $server['HTTP_COOKIE'] ?? '' ) ) !== '' );
    }

    /**
     * 訪客帶來的 cookie 都不妨礙寫入：PHP session、BROWSER_COOKIES 與 $hidden（名稱完全相同），流量分析與空購物車標記（前綴）。
     * 排除清單裡的一律不行，網站用 ys_cache_writer_cookie_prefixes 加了也一樣：evaluate() 放行的兩種 YS CART 工作階段（確認過是空的、
     * 帶有效記號的）只能讀，YS CART 把工作階段與件數印在頁面裡。
     */
    private static function writable( array $cookies, array $config, array $hidden ): bool {
        $names = [ (string) ( $config['session_name'] ?? 'PHPSESSID' ), ...self::BROWSER_COOKIES, ...$hidden ];
        $prefixes = [ ...(array) ( $config['writer_cookies'] ?? self::ANALYTICS_COOKIES ), self::EMPTY_CART_COOKIE ];
        foreach ( array_keys( $cookies ) as $name ) {
            if ( self::matches( (string) $name, self::DENY_COOKIES ) || ( ! in_array( (string) $name, $names, true ) && ! self::matches( (string) $name, $prefixes ) ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * 讀取器把這個請求交給 WordPress 時，要不要開啟最外層的輸出緩衝（YSCacheEarlyOutput）：只有寫入端可能存下的頁面才開。
     * PHP 一次寫入整個檔案（readfile()）時會先把它全部收進緩衝，大檔案會用完記憶體、訪客收到 0 位元組；HEAD 請求、排除路徑、
     * 公開表單路徑與檔案的網址不寫入，所以不開，站方也能以「排除」讓 PHP 送出的下載照常運作。cookie 不在這裡判斷：
     * 寫入端接受的名稱可由 ys_cache_writer_cookie_prefixes 篩選器增加，不在 drop-in 裡。
     */
    public static function storablePage( array $server, array $config, string $path ): bool {
        return ( $server['REQUEST_METHOD'] ?? '' ) === 'GET' && ! preg_match( self::NOT_PAGE, rtrim( $path, '/' ) )
            && ! self::pathListed( (array) ( $config['never_store_paths'] ?? [] ), $path );
    }

    /**
     * 電腦與手機共用一份（share_devices）時，$path 這一頁從現在起一律當成電腦。讀取器把請求交給 WordPress 時、比外掛與佈景都早就掛上：佈景的
     * functions.php、init 與主查詢也會問 wp_is_mobile()，晚一點它們已經替手機挑好內容，存下來的就成了手機版。PHP 程式（wp-login.php）與檔案的
     * 網址不是頁面。之後確定不寫入時由 YSCache::endSharedRender() 撤掉。
     */
    public static function shareDevice( string $path ): void {
        $path = rtrim( $path, '/' );
        if ( ! preg_match( '~\.php\z~i', $path ) && ! preg_match( self::NOT_PAGE, $path ) ) {
            add_filter( 'wp_is_mobile', [ self::class, 'sharedDevice' ], PHP_INT_MAX );
        }
    }

    /** wp_is_mobile 篩選器：電腦與手機共用的那一份是電腦版。 */
    public static function sharedDevice(): bool {
        return false;
    }

    /**
     * 排除規則以 regex: 開頭時（例如 regex:/(news|event)/.+），冒號後面是正規式：回傳它，不是這種規則時回傳 null。從 WP Rocket、FlyingPress
     * 接手的規則，* 萬用字元表示不了的就這樣存。
     */
    public static function regexSource( string $rule ): ?string {
        $rule = trim( $rule );
        return strncasecmp( $rule, 'regex:', 6 ) === 0 ? trim( substr( $rule, 6 ) ) : null;
    }

    /**
     * 正規式符合這段文字，不分大小寫。路徑（$path）要整段符合，結尾的斜線可有可無（寫了 $ 的也一樣：^/shop$ 包括 /shop/），與其他
     * 路徑規則相同；cookie 名稱與 User-Agent 比對任何位置。設定頁不收寫錯的正規式（YSCache::regexProblem()），程式直接存進去的，或 PCRE 比對到上限時，都當成符合：寧可不快取，
     * 不把該排除的頁面存起來。
     * 例外寫成 (?!sale$) 時，/shop/sale/ 不是例外，和 WP Rocket 相同；說明書請網站管理員寫成 (?!sale/?$)。
     */
    public static function regexMatches( string $source, string $subject, bool $path = false ): bool {
        if ( $source === '' ) {
            return true;
        }
        // 中文以文字比對（u）；規則、網址或 User-Agent 裡有無效的 UTF-8 時才照位元組比對。先看文字再決定：比對到上限時也改用位元組的話，
        // 它可能很快就說不符合。
        $flags = "\x01iD" . ( preg_match( '//u', $source . "\n" . $subject ) === 1 ? 'u' : '' );
        $whole = static fn ( string $source ): string => "\x01" . ( $path ? '\A(?:' . $source . ')/?\z' : $source ) . $flags;
        $found = @preg_match( $whole( $source ), $subject );
        if ( $found === 0 && $path && strlen( $subject ) > 1 && str_ends_with( $subject, '/' ) && ( $relaxed = self::endBeforeSlash( $source ) ) !== $source ) {
            if ( $relaxed === null ) {
                return true;
            }
            $found = @preg_match( $whole( $relaxed ), $subject );
            // 改過之後不能用的寫法（連空字串都比對不了）：照原來的答案，不能把整個網站當成符合。
            if ( $found === false && @preg_match( $whole( $relaxed ), '' ) === false ) {
                $found = 0;
            }
        }
        return $found !== 0;
    }

    /**
     * 正規式裡的結尾（$、\z、\Z）改成「結尾，或只剩一個斜線」。網址不能先去掉斜線再比對：/shop/(?!sale/).+ 這種「某頁以外」的寫法，
     * 去掉斜線之後就認不出那一頁了。跳脫的 \$ 與字元類別裡的 [$] 是文字，\Q…\E、\c$、(?#…) 註解與 (*MARK) 裡的也不是結尾，都不動。
     * 規則長到改寫不完時是 null。
     */
    private static function endBeforeSlash( string $source ): ?string {
        if ( ! str_contains( $source, '$' ) && stripos( $source, '\z' ) === false ) {
            return $source;
        }
        return preg_replace_callback( '~\\\\Q.*?(?:\\\\E|\z)|\\\\c.|\(\?#[^)]*\)|\(\*[^)]*\)|\\\\[^zZ]|\[\^?\]?(?:\\\\.|\[:\^?\w+:\]|\[|[^\]\\\\[]++)*\]|(\$|\\\\[zZ])~s', static fn ( array $found ): string => isset( $found[1] ) ? '(?=/?\z)' : $found[0], $source );
    }

    /** User-Agent 含有清單裡的文字（不分大小寫），或符合 regex: 開頭的規則。 */
    private static function agentListed( array $rules, string $agent ): bool {
        foreach ( $rules as $rule ) {
            $rule = is_string( $rule ) ? trim( $rule ) : '';
            $regex = self::regexSource( $rule );
            if ( $rule !== '' && ( $regex === null ? stripos( $agent, $rule ) !== false : self::regexMatches( $regex, $agent ) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 路徑符合規則清單（與 YSCache 的路徑規則相同：* 為萬用字元，/path/* 也包含 /path 本身，原始與解碼後的路徑都比對，不分大小寫；
     * regex: 開頭的是正規式）。PCRE 比對不完時當成符合，理由與 regexMatches() 相同。
     */
    public static function pathListed( array $rules, string $path ): bool {
        $decoded = rawurldecode( $path );
        foreach ( $rules as $rule ) {
            $rule = is_string( $rule ) ? trim( $rule ) : '';
            if ( $rule === '' ) {
                continue;
            }
            $regex = self::regexSource( $rule );
            if ( $regex !== null ) {
                if ( self::regexMatches( $regex, $path, true ) || self::regexMatches( $regex, $decoded, true ) ) {
                    return true;
                }
                continue;
            }
            if ( ! str_contains( $rule, '*' ) ) {
                // 沒有 * 的規則直接比對文字：清單可以很長，每條各編譯一次正規式會超過 PHP 留住的數量，每個請求都重新編譯。
                foreach ( [ $path, $decoded ] as $subject ) {
                    if ( strcasecmp( $rule, $subject ) === 0 || strcasecmp( $rule . '/', $subject ) === 0 ) {
                        return true;
                    }
                }
                continue;
            }
            $pattern = '~\A' . str_replace( '\*', '.*', preg_quote( $rule, '~' ) ) . '/?\z~iD';
            foreach ( [ $path, $decoded ] as $subject ) {
                if ( ( str_ends_with( $rule, '/*' ) && strcasecmp( substr( $rule, 0, -2 ), rtrim( $subject, '/' ) ) === 0 ) || preg_match( $pattern, $subject ) !== 0 ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 寫入前確認 PHP 實際給應用程式的參數（$_GET）與快取鍵相同：每個另外快取的參數都在 $_GET 裡，而且值相同。
     * PHP 遇到 max_input_vars 或巢狀層數上限時會漏掉參數，這時頁面渲染的是另一個內容，不能存在這個鍵底下。
     *
     * @param array $get 去掉 WordPress 魔術引號後的 $_GET。
     */
    public static function queryMatches( string $query, array $get ): bool {
        foreach ( $query === '' ? [] : explode( '&', $query ) as $pair ) {
            [ $name, $value ] = array_pad( explode( '=', $pair, 2 ), 2, '' );
            if ( ! isset( $get[ $name ] ) || ! is_string( $get[ $name ] ) || $get[ $name ] !== rawurldecode( $value ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * 讀取器拿掉追蹤參數後 WordPress 轉址（例如補上結尾斜線）：轉到本站的網址補回這些段落，廣告與電子報的歸因不會在轉址時遺失。
     * 外站網址與非 http(s) 網址不變；目標網址已經有同名的參數時以它為準。段落接在原本的查詢字串後、#片段之前。
     *
     * @param string $host 網站主機（不含連接埠）；網址沒有主機（相對網址）時視為本站。
     */
    public static function restoreQuery( string $location, string $stripped, string $host ): string {
        if ( $location === '' || $stripped === '' ) {
            return $location;
        }
        $parts = parse_url( $location );
        if ( ! is_array( $parts ) || ( isset( $parts['scheme'] ) && ! in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true ) )
            || ( isset( $parts['host'] ) && strcasecmp( $parts['host'], $host ) !== 0 )
            || ( ! isset( $parts['host'] ) && ( isset( $parts['scheme'] ) || str_starts_with( $location, '//' ) ) ) ) {
            return $location;
        }
        $hash = strpos( $location, '#' );
        $fragment = $hash === false ? '' : substr( $location, $hash );
        $base = $hash === false ? $location : substr( $location, 0, $hash );
        $mark = strpos( $base, '?' );
        $name = static fn ( string $segment ): string => explode( '=', $segment, 2 )[0];
        $present = $mark === false ? [] : array_map( $name, explode( '&', substr( $base, $mark + 1 ) ) );
        $missing = array_values( array_filter( explode( '&', $stripped ), static fn ( string $segment ): bool => $segment !== '' && ! in_array( $name( $segment ), $present, true ) ) );
        if ( $missing === [] ) {
            return $location;
        }
        $joiner = $mark === false ? '?' : ( str_ends_with( $base, '?' ) || str_ends_with( $base, '&' ) ? '' : '&' );
        return $base . $joiner . implode( '&', $missing ) . $fragment;
    }

    /** restoreRedirects() 記下的追蹤參數段落與網站主機（restoreLocation() 使用）。 */
    private static array $restore = [];

    /**
     * PHP 送出標頭之前，替轉到本站的 Location 補回讀取器拿掉的追蹤參數。Weglot、GTranslate、Linguise 與 ConveyThis 依瀏覽器語言轉址時直接
     * 送出標頭，不經過 wp_redirect 篩選器；Weglot 的 slug 轉址則在 YS CACHE 載入之前。
     *
     * 以一層只改 Location 的輸出緩衝處理，不用 header_register_callback()：PHP 只保留最後登記的那一個，會取代網站在 wp-config.php 或
     * 防火牆先登記的回呼（例如加上安全標頭）。這一層開在最外層的緩衝（YSCacheEarlyOutput）裡面，內容原樣通過，逐段輸出的內容
     * 每 4 KB 往外送一次。但 PHP 一次寫入的內容（readfile()、一次 echo 整個檔案）不會照這個大小分段，會整份收進這一層，
     * 所以檔案的網址不拿掉參數，也就不開這一層（strippable()）。外掛關掉這一層之後才送出的 Location 補不到參數，
     * WordPress 的轉址仍由篩選器補回（YSCache::restoreStrippedQuery()）。
     *
     * @param string $authority 網站主機，可以帶連接埠。
     */
    public static function restoreRedirects( string $stripped, string $authority ): void {
        self::$restore = [ $stripped, (string) parse_url( 'https://' . $authority, PHP_URL_HOST ) ];
        ob_start( [ self::class, 'restoreLocation' ], 4096 );
    }

    /** restoreRedirects() 那一層輸出緩衝的回呼：標頭還沒送出時補回 Location 的追蹤參數（可重複執行），內容原樣送出。 */
    public static function restoreLocation( string $output ): string {
        if ( self::$restore !== [] && ! headers_sent() ) {
            [ $stripped, $host ] = self::$restore;
            foreach ( headers_list() as $header ) {
                if ( stripos( $header, 'Location:' ) === 0 ) {
                    header( 'Location: ' . self::restoreQuery( trim( substr( $header, 9 ) ), $stripped, $host ), true, (int) http_response_code() );
                }
            }
        }
        return $output;
    }

    /**
     * WordPress 查詢頁面與文章時會把 slug 正規化（sanitize_title_for_query）：~ 拿掉、連續的 - 合併、前後的 - 去掉，
     * 所以 /sh~op/、/shop--/、/-shop/ 都會顯示 /shop/。這些寫法 WordPress 自己不會產生，各存一份只會讓外人製造大量的鍵，
     * 所以和大寫、編碼的別名一樣交給 WordPress（不讀、不寫、不拿掉追蹤參數）。網站位址本身的路徑（home_path，例如 /~user/）不檢查。
     *
     * 這裡只檢查任何版本的 WordPress 都不會存進 slug 的寫法。. 不在此列：外掛會產生 .html 的正式網址（Permalink Manager、
     * .html on PAGES），而 /shop./ 這類寫法由寫入端以 WordPress 解析的 slug 比對擋下。標點、重音字母、零寬字元等編碼字元
     * 可能出現在舊版 WordPress 存下的 slug，讀取器同樣無法分辨，交給寫入端以 WordPress 解析的結果判斷（YSCacheAliases）。
     */
    public static function slugAlias( string $path, array $config ): bool {
        $home = (string) ( $config['home_path'] ?? '/' );
        if ( strlen( $home ) > 1 && str_starts_with( $path, $home ) ) {
            $path = substr( $path, strlen( $home ) - 1 );
        }
        $previous = '';
        foreach ( explode( '/', $path ) as $segment ) {
            if ( $segment !== '' && ( str_contains( $segment, '--' ) || $segment[0] === '-' || str_ends_with( $segment, '-' )
                || str_contains( $segment, '~' )
                // /page/01/ 與 comment-page-01 是 /page/1/ 與 comment-page-1 的別名。
                || ( $previous === 'page' && preg_match( '~\A0[0-9]+\z~', $segment ) ) || preg_match( '~\Acomment-page-0[0-9]+\z~', $segment ) ) ) {
                return true;
            }
            $previous = $segment;
        }
        return false;
    }

    /**
     * 寫入端看到的請求：以讀取器交給 WordPress 時記下的訪客網址（YS_CACHE_REQUEST_URI，追蹤參數與空段落已拿掉）取代 REQUEST_URI。
     * 外掛可能在 plugins_loaded 改寫 REQUEST_URI（例如 TranslatePress SEO Pack 把翻譯後的 slug 換回原文），寫入端以訪客的網址為鍵，
     * 讀取、預載簽章與清除才會對應同一份快取。沒有記下網址時（舊版 drop-in、讀取器沒有執行）沿用 REQUEST_URI。
     */
    public static function visitorServer( array $server ): array {
        if ( defined( 'YS_CACHE_REQUEST_URI' ) && is_string( YS_CACHE_REQUEST_URI ) ) {
            $server['REQUEST_URI'] = YS_CACHE_REQUEST_URI;
        }
        return $server;
    }

    /** 從查詢字串拿掉這些原始段落，其他段落保留原順序與原位元組。 */
    public static function withoutSegments( string $query, array $segments ): string {
        $remove = array_count_values( array_filter( $segments, 'is_string' ) );
        $kept = [];
        foreach ( explode( '&', $query ) as $pair ) {
            if ( $pair === '' ) {
                continue;
            }
            if ( ( $remove[ $pair ] ?? 0 ) > 0 ) {
                $remove[ $pair ]--;
                continue;
            }
            $kept[] = $pair;
        }
        return implode( '&', $kept );
    }

    /** 空購物車標記的值：由工作階段 cookie 的值導出（不含工作階段本身），換了工作階段就不再相符。 */
    public static function emptyCartMarker( string $session ): string {
        return substr( hash( 'sha256', 'ys-cache-empty-cart|' . $session ), 0, 32 );
    }

    /**
     * 已確認購物車是空的工作階段 cookie 名稱（作為鍵）。設定 empty_cart_sessions 列出可以這樣確認的 cookie；
     * 只有完全相同的名稱算數，YS CART 其他購物車範圍（ys_ec_session_<scope>）仍依排除清單略過。
     *
     * @return array<string,true>
     */
    private static function verifiedEmptyCarts( array $cookies, array $config ): array {
        $marker = $cookies[ self::EMPTY_CART_COOKIE ] ?? null;
        if ( ! is_string( $marker ) || ! preg_match( '~\A[a-f0-9]{32}\z~', $marker ) ) {
            return [];
        }
        $verified = [];
        foreach ( (array) ( $config['empty_cart_sessions'] ?? [] ) as $name ) {
            $session = is_string( $name ) ? ( $cookies[ $name ] ?? null ) : null;
            if ( is_string( $session ) && $session !== '' && hash_equals( self::emptyCartMarker( $session ), $marker ) ) {
                $verified[ $name ] = true;
            }
        }
        return $verified;
    }

    /**
     * 購物車可能有商品、但帶著有效記號（CART_MARK_COOKIE）的 YS CART 工作階段：店家打開「有商品的訪客也看快取頁」時才有。
     * 已經確認購物車是空的不在這裡，那位訪客看到的頁面和別人相同，不必另外要求。
     */
    private static function markedCarts( array $cookies, array $config ): array {
        $mark = $cookies[ self::CART_MARK_COOKIE ] ?? null;
        $marked = [];
        foreach ( is_string( $mark ) && preg_match( self::CART_MARK, $mark ) ? (array) ( $config['marked_cart_sessions'] ?? [] ) : [] as $name ) {
            if ( is_string( $name ) && is_string( $cookies[ $name ] ?? null ) && $cookies[ $name ] !== '' ) {
                $marked[ $name ] = true;
            }
        }
        return $marked === [] ? [] : array_diff_key( $marked, self::verifiedEmptyCarts( $cookies, $config ) );
    }

    /** 轉送主機的標頭（X-Forwarded-Host 等，以及 Forwarded 的 host=）指向某個語言網域。 */
    private static function forwardedLanguageHost( array $server, array $hosts ): bool {
        $names = [];
        foreach ( self::FORWARDED_HOST_HEADERS as $key ) {
            array_push( $names, ...self::headerValues( $server, $key ) );
        }
        $forwarded = $server['HTTP_FORWARDED'] ?? '';
        if ( is_string( $forwarded ) && preg_match_all( '~(?:\A|[;,])\s*host\s*=\s*("[^"]*"|[^;,\s]*)~i', $forwarded, $pairs ) ) {
            foreach ( $pairs[1] as $value ) {
                $names[] = trim( $value, '"' );
            }
        }
        foreach ( $names as $name ) {
            $name = strtolower( (string) preg_replace( '~:[0-9]+\z~', '', trim( (string) $name ) ) );
            if ( $name !== '' && in_array( $name, $hosts, true ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 代理轉送的主機、協定與連接埠與這次請求一致（沒有這些標頭也算一致）。
     * 主題或外掛信任這些標頭組出網址時，不一致的渲染會把別的主機或 http 網址寫進共用快取。
     */
    public static function forwardedMatches( array $server, string $host ): bool {
        $host = strtolower( $host );
        if ( $host === '' ) {
            return false;
        }
        $port = preg_match( '~:([0-9]{1,5})\z~', $host, $parts ) ? $parts[1] : '443';
        foreach ( self::FORWARDED_HOST_HEADERS as $key ) {
            foreach ( self::headerValues( $server, $key ) as $value ) {
                if ( ! self::sameHost( $value, $host ) ) {
                    return false;
                }
            }
        }
        foreach ( [ ...self::FORWARDED_SCHEME_HEADERS, ...self::FORWARDED_SSL_HEADERS ] as $key ) {
            $expected = in_array( $key, self::FORWARDED_SSL_HEADERS, true ) ? 'on' : 'https';
            $value = $server[ $key ] ?? '';
            if ( $value !== '' && ( ! is_string( $value ) || strcasecmp( trim( $value ), $expected ) !== 0 ) ) {
                return false;
            }
        }
        $forwardedPort = $server['HTTP_X_FORWARDED_PORT'] ?? '';
        if ( $forwardedPort !== '' && ( ! is_string( $forwardedPort ) || trim( $forwardedPort ) !== $port ) ) {
            return false;
        }
        // RFC 7239：Forwarded: for=…;proto=https;host=example.com，可能有多段（每個代理一段）。
        $forwarded = $server['HTTP_FORWARDED'] ?? '';
        if ( $forwarded !== '' ) {
            if ( ! is_string( $forwarded ) ) {
                return false;
            }
            preg_match_all( '~(?:\A|[;,])\s*(host|proto)\s*=\s*("[^"]*"|[^;,\s]*)~i', $forwarded, $pairs, PREG_SET_ORDER );
            foreach ( $pairs as $pair ) {
                $value = trim( $pair[2], '"' );
                if ( strcasecmp( $pair[1], 'proto' ) === 0 ? strcasecmp( $value, 'https' ) !== 0 : ! self::sameHost( $value, $host ) ) {
                    return false;
                }
            }
        }
        return true;
    }

    /** 逗號分隔的標頭值（每個代理一個）；空標頭沒有值。 */
    private static function headerValues( array $server, string $key ): array {
        $value = $server[ $key ] ?? '';
        if ( $value === '' ) {
            return [];
        }
        return is_string( $value ) ? array_map( 'trim', explode( ',', $value ) ) : [ '' ];
    }

    /** 轉送的主機與網站主機相同；網站使用預設的 443 連接埠時，寫明 :443 也算相同。 */
    private static function sameHost( string $value, string $host ): bool {
        $value = strtolower( trim( $value ) );
        return $value === $host || ( ! str_contains( $host, ':' ) && $value === $host . ':443' );
    }

    /**
     * 變體只分裝置（與 wp_is_mobile() 一致；share_devices 時電腦與手機共用一份），加上可選的語言建議，以及翻譯服務抓原文頁時的
     * 語言（TRANSLATION_HEADERS）。
     */
    public static function variant( array $server, array $config ): ?string {
        $agent = (string) ( $server['HTTP_USER_AGENT'] ?? '' );
        $hint = (string) ( $server['HTTP_SEC_CH_UA_MOBILE'] ?? '' );
        if ( strlen( $agent ) > 2048 || strlen( $hint ) > 8 ) {
            return null;
        }
        $variant = empty( $config['share_devices'] ) && self::isMobile( $server ) ? 'm' : 'd';
        $languages = $config['languages'] ?? null;
        if ( is_array( $languages ) && $languages ) {
            $suggested = self::suggestedLanguage( (string) ( $server['HTTP_ACCEPT_LANGUAGE'] ?? '' ), $languages );
            if ( $suggested === null ) {
                return null;
            }
            // 建議語言與頁面語言相同時不會出現語言建議，和沒有建議的訪客共用同一份。
            if ( $suggested !== '' && strcasecmp( $suggested, self::pageLanguage( (string) ( $server['REQUEST_URI'] ?? '' ), $config ) ) !== 0 ) {
                $variant .= '-' . strtolower( $suggested );
            }
        }
        foreach ( self::TRANSLATION_HEADERS as $header ) {
            // 空的標頭也算有帶：GTranslate 以 isset() 判斷。
            if ( ! isset( $server[ $header ] ) ) {
                continue;
            }
            if ( ! in_array( $server[ $header ], (array) ( $config['translation_headers'][ $header ] ?? [] ), true ) ) {
                return null;
            }
            $variant .= '--' . strtolower( $server[ $header ] );
        }
        return $variant;
    }

    /**
     * 這個網站可能存下的所有變體，與 variant() 的組法相同：清除前要確認某一頁有沒有副本的程式逐一檢查
     * （YSCacheEarly::invalidateYsCartUrls()）。variant() 增加新的變體時，這裡要一起增加。
     *
     * @return string[]
     */
    public static function variants( array $config ): array {
        $variants = $devices = empty( $config['share_devices'] ) ? [ 'd', 'm' ] : [ 'd' ];
        foreach ( (array) ( $config['languages'] ?? [] ) as $code ) {
            foreach ( is_string( $code ) && $code !== '' ? $devices : [] as $device ) {
                $variants[] = $device . '-' . strtolower( $code );
            }
        }
        foreach ( self::TRANSLATION_HEADERS as $header ) {
            $plain = $variants;
            foreach ( (array) ( $config['translation_headers'][ $header ] ?? [] ) as $language ) {
                foreach ( is_string( $language ) ? $plain : [] as $variant ) {
                    $variants[] = $variant . '--' . strtolower( $language );
                }
            }
        }
        return $variants;
    }

    /** 依網址第一段（TranslatePress 語言代碼）判斷頁面語言；沒有前綴時為預設語言。 */
    public static function pageLanguage( string $uri, array $config ): string {
        $slugs = (array) ( $config['language_slugs'] ?? [] );
        $path = explode( '?', $uri, 2 )[0];
        $first = strtolower( rawurldecode( explode( '/', ltrim( $path, '/' ), 2 )[0] ) );
        return isset( $slugs[ $first ] ) && is_string( $slugs[ $first ] ) ? $slugs[ $first ] : (string) ( $config['default_language'] ?? '' );
    }

    /** 與 WordPress 核心 wp_is_mobile() 相同的判斷（JetElements 等外掛直接依此輸出不同內容）。 */
    public static function isMobile( array $server ): bool {
        if ( isset( $server['HTTP_SEC_CH_UA_MOBILE'] ) ) {
            return $server['HTTP_SEC_CH_UA_MOBILE'] === '?1';
        }
        $agent = (string) ( $server['HTTP_USER_AGENT'] ?? '' );
        if ( $agent === '' ) {
            return false;
        }
        foreach ( [ 'Mobile', 'Android', 'Silk/', 'Kindle', 'BlackBerry', 'Opera Mini', 'Opera Mobi' ] as $token ) {
            if ( str_contains( $agent, $token ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 依 Accept-Language 對照已發布語言，與 YS TranslatePress Addons 自動偵測相同。
     *
     * @return string|null 沒有建議時回傳空字串；標頭異常時回傳 null。
     */
    public static function suggestedLanguage( string $header, array $published ): ?string {
        if ( strlen( $header ) > 1024 || preg_match( '~[^a-zA-Z0-9;=,. *_-]~', $header ) ) {
            return null;
        }
        $locales = [];
        $primary = [];
        foreach ( $published as $code ) {
            if ( is_string( $code ) && preg_match( '/\A[a-zA-Z0-9_-]{1,32}\z/', $code ) ) {
                $normalized = strtolower( $code );
                $locales[ $normalized ] ??= $code;
                $primary[ (string) strtok( $normalized, '_' ) ] ??= $code;
            }
        }
        $preferences = [];
        foreach ( explode( ',', $header ) as $part ) {
            $part = trim( $part );
            if ( $part === '' ) {
                continue;
            }
            [ $code, $quality ] = array_pad( explode( ';q=', $part, 2 ), 2, '1' );
            $preferences[] = [ str_replace( '-', '_', strtolower( trim( $code ) ) ), (float) $quality ];
        }
        usort( $preferences, static fn ( array $a, array $b ): int => $b[1] <=> $a[1] );
        foreach ( $preferences as [ $code ] ) {
            $matched = $locales[ $code ] ?? $primary[ (string) strtok( $code, '_' ) ] ?? '';
            if ( $matched !== '' ) {
                return $matched;
            }
        }
        return '';
    }

    /**
     * 語言依訪客的偏好決定的頁面，Polylang 會不會給這位訪客預設語言（副本的語言）。規則與 Polylang 相同：先看記住語言的 cookie；沒有時
     * 依偏好程度看瀏覽器接受的每個語言，先比對整個標籤，再比對「語言-地區」、地區與語言，第一個符合的網站語言就是答案，都不符合時是
     * 預設語言。標頭不是常見的寫法時回傳 false：交給 WordPress，由 Polylang 自己判斷。
     *
     * @param array $preference YSCacheIntegrations::languagePreference() 的標記。
     */
    public static function prefersLanguage( array $server, array $cookies, array $preference ): bool {
        $remembered = $cookies[ $preference['cookie'] ] ?? null;
        if ( $remembered !== null ) {
            return $remembered === $preference['default'];
        }
        $languages = $preference['browser'];
        $accepted = [];
        foreach ( $languages === [] ? [] : array_filter( array_map( 'trim', explode( ',', (string) ( $server['HTTP_ACCEPT_LANGUAGE'] ?? '' ) ) ) ) as $part ) {
            if ( ! preg_match( '~\A(?:\*|([a-z]{2,3})(?:-([a-z]{4}))?(?:-([a-z]{2}|[0-9]{3}))?)(?:\s*;\s*q\s*=\s*([01](?:\.[0-9]+)?))?\z~i', $part, $match, PREG_UNMATCHED_AS_NULL ) ) {
                return false;
            }
            $match[4] = (float) ( $match[4] ?? 1 );
            // * 不指明語言，q=0 表示不接受：Polylang 都不看。
            if ( $match[1] !== null && $match[4] > 0 ) {
                $accepted[] = $match;
            }
        }
        usort( $accepted, static fn ( array $a, array $b ): int => $b[4] <=> $a[4] );
        foreach ( $accepted as [ , $language, $script, $region ] ) {
            $tag = implode( '-', array_filter( [ $language, $script, $region ] ) );
            foreach ( $languages as $slug => $locale ) {
                if ( strcasecmp( $tag, $locale ) === 0 ) {
                    return $slug === $preference['default'];
                }
            }
            $subsets = $region === null ? [ $language ] : [ $language . '-' . $region, $region, $language ];
            foreach ( $languages as $slug => $locale ) {
                foreach ( $subsets as $subset ) {
                    if ( stripos( $subset, $slug ) === 0 || stripos( $locale, $subset ) === 0 ) {
                        return $slug === $preference['default'];
                    }
                }
            }
        }
        return true;
    }

    /** Accept-Encoding 是否接受 gzip（含 x-gzip 與 *，q=0 表示拒絕）。 */
    public static function acceptsGzip( string $header ): bool {
        $accepted = false;
        foreach ( explode( ',', strtolower( $header ) ) as $part ) {
            $pieces = array_map( 'trim', explode( ';', $part ) );
            $coding = array_shift( $pieces );
            $quality = 1.0;
            foreach ( $pieces as $parameter ) {
                if ( str_starts_with( $parameter, 'q=' ) ) {
                    $quality = (float) substr( $parameter, 2 );
                }
            }
            if ( $coding === 'gzip' || $coding === 'x-gzip' ) {
                return $quality > 0;
            }
            if ( $coding === '*' ) {
                $accepted = $quality > 0;
            }
        }
        return $accepted;
    }

    /** cookie 名稱符合清單裡的正規式。 */
    private static function matchesPattern( string $name, array $patterns ): bool {
        foreach ( $patterns as $pattern ) {
            if ( is_string( $pattern ) && self::regexMatches( $pattern, $name ) ) {
                return true;
            }
        }
        return false;
    }

    private static function matches( string $name, array $prefixes ): bool {
        foreach ( $prefixes as $prefix ) {
            if ( is_string( $prefix ) && $prefix !== '' && str_starts_with( $name, $prefix ) ) {
                return true;
            }
        }
        return false;
    }
}
