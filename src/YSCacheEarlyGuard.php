<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * DoS 防護的 drop-in 端（設計 9.6 第 5～7 步）：觀察模式，只記錄、不拒絕任何請求。WordPress 載入前執行，不依賴 WordPress，語法維持
 * PHP 8.0（tools/php80-lint.php）。
 *
 * 讀取器（templates/early-cache.php）把請求交給 WordPress 之前呼叫 admit()，每個請求只判斷一次。命中快取的請求不經過這裡；防護資料夾
 * 沒有 config.json 的網站連這個檔案都不載入。
 * - 不送標頭、不開輸出緩衝、不改任何超全域變數；任何錯誤都放行（fail() 留下 guard-error.json，每 60 秒最多一次）。
 * - 貼標籤（labels()）；拿一格 g 槽位，索引是其他處理中請求數的下限（acquire()），在 .info 留下持有者摘要（writeInfo()）。
 * - g 索引接近工作程序上限 W，或最近 10 秒內有證據時問 PHP-FPM（fpmStatus()）：有證據塞住就記進 press.bin（evidence()、markSecond()）；
 *   接近滿、開始排隊或又碰到上限時拍快照（maybeIncident()），記下那一刻每個工作程序在跑什麼。
 * - 請求結束時（flush()，排在 WordPress 所有 shutdown 工作之後）寫一行紀錄（writeTsv()）、累加每小時計數（bumpCounters()）。
 *
 * 防護資料夾與 config.json 由 WordPress 端的 YSCacheGuard 建立與寫入，格式見 YSCacheGuard::configPayload()；這裡只在資料夾裡建立
 * 子資料夾與紀錄檔。不記訪客的 IP、User-Agent 原字串、cookie 值與參數值；路徑與名稱裡可能是個資或權杖的部分換成代號（mask()）。
 */
final class YSCacheEarlyGuard {
    /** 請求紀錄（log-0.tsv～log-2.tsv）的欄位，以 tab 分隔（設計 4.2 節，各欄見 flush() 與 labels()）。 */
    public const LOG_COLUMNS = [ 't', 'd', 'cpu', 'mb', 'gu', 'sx', 'g', 's', 'c', 'fl', 'r', 'k', 'w', 'fq', 'fa', 'src', 'st', 'ip', 'ua', 'sfs', 'ref',
        'hv', 'm', 'pk', 'q', 'lp' ];
    /** .info/g<索引> 第一行的欄位：開始時間（Unix 毫秒）、程序編號與標籤；請求結束時補上第二行「end、時間」。 */
    public const INFO_COLUMNS = [ 't', 'pid', 'c', 'fl', 'r', 'm', 'pk', 'lp', 'src', 'st', 'ua' ];
    /**
     * incidents.tsv 的欄位：時間（Unix 毫秒）、快照的流水號（沒拍成是 -）、原因（incidentReasons()）、結果（ok、rate、lock、space、fail）、
     * FPM 的 listen queue、active processes、total processes、max children reached、W、g 索引、正在跑的請求數與各類別的數目。
     */
    public const INCIDENT_COLUMNS = [ 't', 'n', 'why', 'result', 'fq', 'fa', 'ft', 'fm', 'w', 'g', 'run', 'top' ];
    /** 快照的檔名輪流覆寫的份數。 */
    public const INCIDENT_FILES = 50;
    /** press.bin 記得的秒數：第 t % 600 格是有證據的那一秒（uint32，little-endian）。 */
    public const PRESS_SECONDS = 600;
    /** 有證據之後的這麼多秒內，每個請求都問 PHP-FPM。 */
    private const PRESS_LATELY = 10;
    /** 每小時計數的直方圖：d 是 1、2、4、…、65536 毫秒，gu 是 8、16、…、4096 微秒，各再加一格更大的。 */
    public const DURATION_BUCKETS = 17;
    public const COST_BUCKETS = 10;

    private const CONFIG_FILE = 'config.json';
    private const OFF_FILE = 'guard.off';
    private const MAX_CONFIG_BYTES = 8192;
    /** W 已知時 g 池的槽位數是 W 加這個數；W 未知時是 UNKNOWN_SLOTS（與 YSCacheGuard 相同）。 */
    private const SLOT_MARGIN = 4;
    private const UNKNOWN_SLOTS = 32;
    private const MAX_WORKERS = 256;
    /** g 索引不小於 W 減這個數時問 PHP-FPM；W 未知時用固定的 UNKNOWN_NEAR（第 7 個同時處理中的請求）。 */
    private const NEAR = 2;
    private const UNKNOWN_NEAR = 6;
    /**
     * 不能呼叫 fpm_get_status() 的 PHP 版本：[ 第一個, 第一個修好的 ]。拿不到計分板的鎖時 php-src 沒有檢查 NULL，工作程序會當掉、訪客看到 502
     * （2026-12-20 逐版核對 sapi/fpm/fpm/fpm_status.c；8.5.13 的發行說明列為修正，8.3 到 8.3.38 還沒有修）。
     */
    private const FPM_STATUS_CRASHES = [ [ 80000, 80127 ], [ 80200, 80214 ], [ 80300, 80301 ], [ 80328, 80400 ], [ 80415, 80428 ], [ 80500, 80513 ] ];
    private const KINDS = [ 'cart', 'checkout', 'thankyou', 'account', 'shop', 'product', 'category', 'tag' ];
    private const SALT_PROBE = 'ys-cache-guard-salt-probe|v1';

    private const LOG_BYTES = 2097152;
    private const INCIDENT_LOG_BYTES = 1048576;
    private const INCIDENT_INTERVAL = 60;
    private const SNAPSHOT_BYTES = 65536;
    /** 防護資料夾所在的磁碟（多半是 tmpfs）剩餘空間不到這個數時，不拍快照、不寫紀錄；計數照常。 */
    public const FREE_BYTES = 67108864;
    /** flush() 開始前至少要有的記憶體。 */
    private const FLUSH_MEMORY = 2097152;
    /** 沒有 FPM 的程序清單時，開始超過這麼久、沒有結束標記的持有者不算正在跑（被殺掉的程序留下的摘要）。 */
    private const HOLDER_AGE = 180;
    /** 一個計數檔最多這麼多種「類別|出口|狀態|決定」，再多的併進「其他」。 */
    private const MAX_COUNTERS = 256;
    /** 計數檔留多久（小時）：每小時彙總會刪掉已經併入的；彙總沒有在跑時，由 drop-in 刪掉更舊的。 */
    private const COUNTER_HOURS = 72;
    private const ERROR_INTERVAL = 60;
    private const MAX_PARAMS = 64;

    /** 私有網段。 */
    private const PRIVATE_RANGES = [ '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7', 'fe80::/10' ];
    private const LOOPBACK_RANGES = [ '127.0.0.0/8', '::1/128' ];
    /** Cloudflare 公布的網段（https://www.cloudflare.com/ips-v4、ips-v6，2026-12-19 讀取）；config.json 的 cf_ranges 可以補充。 */
    private const CLOUDFLARE_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20',
        '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** 自家金流、物流與結帳外掛註冊給訪客的 admin-ajax action（2026-12-15 從原始碼核對）。 */
    private const CALLBACK_ACTIONS = [
        'ys_paynow_get_sdk_config', 'ys_paynow_save_store', 'ys_paynow_get_map_url', 'ys_paynow_clear_store_data',
        'ys_shopline_get_sdk_config', 'ys_shopline_pay_for_order',
        'yangsheep_update_cart_qty', 'yangsheep_remove_cart_item', 'apply_checkout_coupon',
        'ys_payuni_load_form', 'ys_payuni_submit_application', 'ys_payuni_query_status', 'ys_shopline_load_form', 'ys_shopline_submit_application',
    ];
    /** 金流、物流與 POS 回呼的 REST 路由（設計 3.8 節）。 */
    private const CALLBACK_ROUTES = [
        'ys-paynow/v1/webhook', 'ys-shopline/v1/webhook', 'ys-payuni-agent/v1/notify',
        'ys-ecommerce/v1/ecpay/notify', 'ys-ecommerce/v1/ecpay/return', 'ys-ecommerce/v1/ecpay/logistics-notify', 'ys-ecommerce/v1/ecpay/payment-info',
        'ys-ecommerce/v1/newebpay/notify', 'ys-ecommerce/v1/newebpay/return', 'ys-ecommerce/v1/newebpay/store-callback', 'ys-ecommerce/v1/newebpay/shipping-notify',
        'ys-ecommerce/v1/paynow/store-callback', 'ys-ecommerce-headless/v1/payment/jkopay/callback', 'ys-pos/v1/orders', 'ys-pos/v1/status',
    ];
    /** wc-api 的名稱：LINE Pay，以及 YS 外掛（ys…、woocommerce_api_ys…）。 */
    private const CALLBACK_API = '~\A(?:wc_gateway_linepay_handler|(?:woocommerce_api_)?ys)~';

    /** WordPress、WooCommerce 與 YS CART 自己讀的查詢參數：不算不認得（追蹤參數與設定的參數另外比對，見 knownParam()）。 */
    private const KNOWN_PARAMS = [
        'm', 'p', 'posts', 'w', 'cat', 'withcomments', 'withoutcomments', 's', 'search', 'exact', 'sentence', 'calendar', 'page', 'paged', 'more', 'tb', 'pb',
        'author', 'order', 'orderby', 'year', 'monthnum', 'day', 'hour', 'minute', 'second', 'name', 'category_name', 'tag', 'feed', 'author_name', 'pagename',
        'page_id', 'error', 'attachment', 'attachment_id', 'subpost', 'subpost_id', 'preview', 'preview_id', 'preview_nonce', 'robots', 'favicon', 'taxonomy',
        'term', 'cpage', 'post_type', 'embed', 'rest_route', 'doing_wp_cron', 'replytocom', 'unapproved', 'moderation-hash', '_wpnonce', '_locale', '_fields',
        '_embed', 'per_page', 'include', 'exclude', 'context', 'action', 'redirect_to', 'reauth', 'loggedout', 'interim-login', 'login', 'ver', 'sitemap',
        'sitemap-subtype', 'sitemap-stylesheet', 'customize_changeset_uuid', 'post', 'id', 'tab', 'section',
        'wc-ajax', 'wc-api', 'add-to-cart', 'quantity', 'variation_id', 'product_id', 'min_price', 'max_price', 'rating_filter', 'product_cat', 'product_tag',
        'product', 'product-page', 'remove_item', 'undo_item', 'removed_item', 'update_cart', 'cancel_order', 'order_again', 'order_id', 'order-received',
        'order-pay', 'view-order', 'key', 'pay_for_order', 'change_payment_method', 'download_file', 'email', 'uid', 'v', 'reset-link-sent', 'show-reset-form',
        'ys_ec_cat', 'ys_ec_page', 'ys_ec_session_check',
    ];
    private const KNOWN_PARAM_PREFIXES = [ 'filter_', 'query_type_', 'attribute_' ];

    /** 靜態檔案的副檔名。 */
    private const STATIC_FILE = '~\.(?:css|js|mjs|map|jpe?g|png|gif|webp|avif|svg|ico|bmp|tiff?|woff2?|ttf|otf|eot|mp[34]|m4[av]|webm|mov|ogg|wav|pdf|zip|gz|docx?|xlsx?|pptx?)\z~';
    /** 掃描器常打的路徑：以點開頭的路徑段（/.well-known/ 除外）、設定與備份檔、不屬於 WordPress 的程式檔、.php 後面多了東西（.php5、.php~、.php.bak）。 */
    private const SCAN_PATH = '~(?:\A|/)\.(?!well-known(?:/|\z))[^/]|\.(?:env|sql|bak|old|orig|swp|ini|db|log|tar|tgz|7z|rar|aspx?|jsp|cgi)\z|(?<!/index)(?<!\Aindex)\.php(?:/|\z)|\.php[^/?&=;%]~';
    /** 像權杖的英數字串（8 個字元以上，見 mask()）：同時有數字、小寫與大寫；16 個字元以上、同時有數字與字母；5 段以上的單字與數字相接。 */
    private const TOKEN = '~\A(?:(?=.*[0-9])(?=.*[a-z]).*[A-Z]|(?=.{16})(?=.*[0-9]).*[A-Za-z]|(?:(?>[A-Z]?[a-z]+|[A-Z]+|[0-9]+)(?=.)){4})~';

    /** 測試用：取代現在的時間（Unix 秒，可以有小數）。 */
    private static ?\Closure $clock = null;
    /** 測試用：取代 fpm_get_status()。 */
    private static ?\Closure $fpm = null;
    /** 測試用：取代 DIRECTORY_SEPARATOR（'/' 時檢查權限位元）。 */
    private static ?string $separator = null;
    /** 這個請求判斷過了。 */
    private static bool $judged = false;
    /** 拿到的槽位檔案，留到請求結束由 PHP 關閉、鎖才釋放：放在區域變數會提早釋放。 */
    private static array $held = [];
    /** 通過檢查、正在記錄的防護資料夾；沒有在觀察時是空字串。 */
    private static string $dir = '';
    /** flush() 要寫的資料（admit() 準備好）。 */
    private static ?array $record = null;

    /**
     * 讀取器把請求交給 WordPress 之前呼叫；只有第一次會判斷。這一版一律放行，什麼都不回傳、不送出。
     *
     * @param string $dir    防護資料夾（不保證存在或能用）
     * @param string $exit   出口：cron、sent、preload、entry、env、fragments、post、negotiated、miss、policy、language，或
     *                       YSCacheEarlyRequest::evaluate() 的略過原因（method、host、path、query、header、agent、cookie）
     * @param mixed  $detail 出口 fragments 的原因；出口 preload 的判定（沒有給時在這裡算）；其他出口不用
     * @param array  $config 讀取器的設定（drop-in 寫好的那一份）
     */
    public static function admit( string $dir, string $exit, $detail, array $config ): void {
        if ( self::$judged ) {
            return;
        }
        self::$judged = true;
        $clock = hrtime( true );
        try {
            $cfg = self::readConfig( $dir );
            if ( $cfg === null || $cfg['mode'] !== 'observe' ) {
                return;
            }
            self::$dir = $dir;
            $cpu = self::cpu();
            $now = self::now();
            if ( $exit === 'preload' && $detail === null ) {
                require_once __DIR__ . '/YSCachePreloadToken.php';
                $detail = YSCachePreloadToken::verdict( $_SERVER, (int) $now );
            }
            $labels = self::labels( [ 'server' => $_SERVER, 'cookie' => $_COOKIE, 'get' => $_GET, 'post' => $_POST, 'entry' => self::entry() ], $exit, $detail, $cfg, $config );
            $slot = self::acquire( 'g', $cfg['slots'] );
            // 耗時從請求開始算（wp-cron.php 先回應，再載入 WordPress）；時間不合理時從這裡算。
            $began = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
            $lead = is_float( $began ) && $now >= $began && $now - $began < 60 ? $now - $began : 0.0;
            $start = (int) floor( ( $now - $lead ) * 1000 );
            self::$record = [ 'clock' => $clock, 'lead' => $lead * 1000, 'start' => $start, 'cpu' => $cpu, 'slot' => $slot, 'labels' => $labels,
                'gu' => 0, 'sx' => 0, 'fq' => '-', 'fa' => '-' ];
            self::writeInfo( $slot, $labels, $start );
            register_shutdown_function( [ self::class, 'outerShutdown' ] );
            $workers = $cfg['workers'];
            $status = null;
            $failed = false;
            $ask = $slot === -1 || ( $slot !== null && $slot >= ( $workers > 0 ? $workers - self::NEAR : self::UNKNOWN_NEAR ) ) || self::pressedLately( (int) $now );
            if ( $ask ) {
                $workers = self::effectiveWorkers( $workers );
                self::noteSeen( $slot === -1 ? $cfg['slots'] + 1 : (int) $slot + 1, $workers );
                $status = self::fpmStatus( $failed );
                if ( $status !== null ) {
                    self::$record['fq'] = $status['listen-queue'];
                    self::$record['fa'] = $status['active-processes'];
                }
                if ( self::evidence( $status, $workers ) ) {
                    self::markSecond( (int) $now );
                }
            }
            self::$record['gu'] = intdiv( hrtime( true ) - $clock, 1000 );
            // 問 FPM 失敗時不知道現在的狀態：留給下一個請求，不用掉這一分鐘的快照。
            if ( $ask && ! $failed ) {
                $clock = hrtime( true );
                $why = self::incidentReasons( $status, $workers, $slot );
                if ( $why !== [] ) {
                    self::maybeIncident( $why, $status, $workers, $slot, $cfg );
                }
                self::$record['sx'] = intdiv( hrtime( true ) - $clock, 1000 );
            }
        } catch ( \Throwable $failure ) {
            self::fail( $failure );
        }
    }

    /**
     * 讀 config.json（格式與驗證步驟見 YSCacheGuard::configPayload()、writeConfig()）。防護資料夾是 symlink、權限或擁有者不對，有
     * guard.off，檔案缺少、不是一般檔案、權限或擁有者不對、太大、hash 不符、版本不認得，或任何欄位的型別與值不合格時回傳 null：放行、
     * 不記錄。缺少的欄位用預設值，認不得的略過。
     */
    public static function readConfig( string $dir ): ?array {
        $folder = self::stat( $dir );
        if ( $folder === null || ( $folder['mode'] & 0170000 ) !== 0040000 || ! self::privateMode( $folder['mode'] )
            || ( function_exists( 'posix_geteuid' ) && $folder['uid'] !== posix_geteuid() ) || self::stat( $dir . '/' . self::OFF_FILE ) !== null ) {
            return null;
        }
        $file = self::stat( $dir . '/' . self::CONFIG_FILE );
        if ( $file === null || ( $file['mode'] & 0170000 ) !== 0100000 || ! self::privateMode( $file['mode'] ) || $file['uid'] !== $folder['uid']
            || $file['size'] > self::MAX_CONFIG_BYTES ) {
            return null;
        }
        $bytes = @file_get_contents( $dir . '/' . self::CONFIG_FILE, false, null, 0, self::MAX_CONFIG_BYTES + 1 );
        if ( ! is_string( $bytes ) || strlen( $bytes ) > self::MAX_CONFIG_BYTES || preg_match( '~,"hash":"([0-9a-f]{64})"\}\z~', $bytes, $match ) !== 1
            || ! hash_equals( $match[1], hash( 'sha256', substr( $bytes, 0, -strlen( $match[0] ) ) . '}' ) ) ) {
            return null;
        }
        $raw = json_decode( $bytes, true );
        return is_array( $raw ) ? self::validConfig( $raw ) : null;
    }

    /** config.json 的欄位檢查；任何一欄不合格時整份不用（null）。 */
    private static function validConfig( array $raw ): ?array {
        $defaults = [ 'rev' => 0, 'written' => 0, 'mode' => 'off', 'workers' => 0, 'workers_src' => '', 'secret' => '', 'salt_fp' => '', 'woo_cookie' => '',
            'woo_handler' => '', 'login_cookie' => '', 'locale' => '', 'lang_prefixes' => [], 'paths' => [], 'endpoints' => [], 'cron_sources' => [],
            'cf_ranges' => [], 'tele_routes' => [], 'tele_actions' => [] ];
        $cfg = array_intersect_key( $raw, $defaults ) + $defaults;
        $hex = '~\A(?:[0-9a-f]{64})?\z~';
        $cookie = '~\A[A-Za-z0-9!#$%&\'*+.^_`|\~-]{0,128}\z~';
        $segment = '~\A[^/\x00-\x20\x7f"#%?\\\\A-Z]{1,64}\z~u';
        foreach ( [ 'workers_src' => '~\A(?:manual|fpm|seen)?\z~', 'secret' => $hex, 'salt_fp' => $hex, 'woo_cookie' => $cookie, 'login_cookie' => $cookie,
            'woo_handler' => '~\A[A-Za-z0-9_\\\\]{0,100}\z~', 'locale' => '~\A(?:[A-Za-z0-9_]{2,20})?\z~' ] as $key => $pattern ) {
            if ( ! is_string( $cfg[ $key ] ) || preg_match( $pattern, $cfg[ $key ] ) !== 1 ) {
                return null;
            }
        }
        foreach ( [ 'lang_prefixes' => [ 12, '~\A[a-z0-9_-]{1,32}\z~' ], 'cron_sources' => [ 4, '~\A[0-9a-f.:]{2,45}\z~' ], 'cf_ranges' => [ 16, '~\A[0-9a-f.:]{2,45}/[0-9]{1,3}\z~' ],
            'tele_routes' => [ 16, '~\A(?=.{1,96}\z)[a-z0-9_-]+(?:/[a-z0-9_.-]+)+\z~' ], 'tele_actions' => [ 16, '~\A[A-Za-z0-9_-]{1,64}\z~' ] ] as $key => [ $limit, $pattern ] ) {
            if ( ! self::isList( $cfg[ $key ], $limit ) ) {
                return null;
            }
            foreach ( $cfg[ $key ] as $item ) {
                if ( ! is_string( $item ) || preg_match( $pattern, $item ) !== 1 ) {
                    return null;
                }
            }
        }
        if ( ( $raw['v'] ?? null ) !== 1 || ! is_int( $cfg['rev'] ) || $cfg['rev'] < 0 || ! is_int( $cfg['written'] ) || $cfg['written'] < 0
            || ! in_array( $cfg['mode'], [ 'observe', 'off' ], true ) || ! is_int( $cfg['workers'] ) || $cfg['workers'] < 0 || $cfg['workers'] > self::MAX_WORKERS
            || ! self::isList( $cfg['paths'], 12 ) || ! is_array( $cfg['endpoints'] ) ) {
            return null;
        }
        $cfg['slots'] = $cfg['workers'] > 0 ? $cfg['workers'] + self::SLOT_MARGIN : self::UNKNOWN_SLOTS;
        if ( array_key_exists( 'slots', $raw ) && $raw['slots'] !== $cfg['slots'] ) {
            return null;
        }
        foreach ( $cfg['paths'] as $index => $path ) {
            if ( ! self::isList( $path, 3 ) || count( $path ) < 2 || ! in_array( $path[0], self::KINDS, true ) || ! is_string( $path[1] ) || strlen( $path[1] ) > 64
                || preg_match( '~\A(?:[^/\x00-\x20\x7f"#%?\\\\A-Z]+/)+\z~u', $path[1] ) !== 1 || ! in_array( $path[2] ?? 0, [ 0, 1 ], true ) ) {
                return null;
            }
            $cfg['paths'][ $index ] = [ $path[0], $path[1], $path[2] ?? 0 ];
        }
        $endpoints = $cfg['endpoints'] + [ 'order_received' => 'order-received', 'order_pay' => 'order-pay' ];
        foreach ( [ 'order_received', 'order_pay' ] as $key ) {
            if ( ! is_string( $endpoints[ $key ] ) || strlen( $endpoints[ $key ] ) > 64 || preg_match( $segment, $endpoints[ $key ] ) !== 1 ) {
                return null;
            }
        }
        $cfg['endpoints'] = $endpoints;
        return $cfg;
    }

    /** 最多 $limit 項、鍵是 0 開始連續整數的陣列。 */
    private static function isList( $value, int $limit ): bool {
        return is_array( $value ) && count( $value ) <= $limit && array_values( $value ) === $value;
    }

    /**
     * 診斷標籤（設計 3.3 節）：只記錄，不影響任何行為。每個請求一個類別 c（依序判斷，第一個符合的），另有一組不分先後的旗標 fl。
     *
     * 類別：count（標頭在讀取器之前就送出）、cron:<int|lo|priv|pub>（int 是內部排程來源）、preload:<valid|forged|unknown>、bg（Action Scheduler
     * 的非同步執行器，帶著觸發它的訪客的 cookie）、tele（遙測事件；tele:buy 是購買情境，tele:nonce 帶 X-WP-Nonce）、cb:x／cb:s（回呼：
     * 名稱在清單內／只是形狀像）、cust（帶 WooCommerce session cookie，真假見 hv）、login、yscart、return（付款完成或付款頁）、anon。
     * 旗標：S WooCommerce session cookie、C 只有購物車 cookie、L 登入 cookie、Y YS CART 的 session、N X-WP-Nonce、R 付款完成或付款頁的形狀、
     * Q 有不認得的查詢參數、A 加入購物車、H 帶 Range 或 If-Range、X 帶 X-Requested-With；都沒有時是 -。
     *
     * @param array{server:array,cookie:array,get:array,post:array,entry:string} $request 超全域變數與 entry() 的結果
     * @return array<string,string> c、fl、r、src、st、ip、ua、sfs、ref、hv、m、pk、q、lp
     */
    public static function labels( array $request, string $exit, $detail, array $cfg, array $config ): array {
        [ 'server' => $server, 'cookie' => $cookie, 'get' => $get, 'post' => $post, 'entry' => $entry ] = $request;
        [ $path, $query ] = self::target( $server );
        $method = (string) ( $server['REQUEST_METHOD'] ?? '' );
        $method = preg_match( '~\A[A-Za-z]{1,12}\z~', $method ) === 1 ? $method : 'other';
        $source = self::source( $server, $cfg );
        $cookies = self::cookieFacts( $cookie, $cfg );
        [ $names, $unknown ] = self::queryNames( $query, $config );
        $plain = rawurldecode( substr( $path, 0, 2048 ) );
        $decoded = self::lower( $plain );
        $site = self::sitePath( $path, $cfg, $config );
        // 路由與 wc-api 的名稱留著原本的大小寫：mask() 靠大小寫認出權杖。
        $named = self::restRoute( $plain, $get );
        $route = $named === null ? null : self::lower( $named );
        $ajax = $entry === 'ajax' || str_ends_with( $decoded, '/wp-admin/admin-ajax.php' ) ? self::text( $post['action'] ?? $get['action'] ?? '' ) : null;
        $api = self::text( $get['wc-api'] ?? '' );
        if ( $api === '' && preg_match( '~(?:\A|/)wc-api/([^/]+)~i', $plain, $match ) === 1 ) {
            $api = $match[1];
        }
        $wcAjax = self::text( $get['wc-ajax'] ?? '' );
        $return = self::returnShape( (string) $site, $get, $cfg );
        $nonce = self::text( $server['HTTP_X_WP_NONCE'] ?? '' ) !== '';
        $writes = ! in_array( $method, [ 'GET', 'HEAD', 'OPTIONS' ], true );
        $script = self::lower( self::text( $server['SCRIPT_NAME'] ?? '' ) );
        $facts = [ 'entry' => $entry, 'decoded' => $decoded, 'site' => $site, 'named' => $named, 'route' => $route, 'ajax' => $ajax, 'api' => $api, 'wc_ajax' => $wcAjax,
            // 請求的就是執行中的那一支程式（外掛自己的 .php 端點，由它載入 WordPress）時，它不是掃描器猜的檔名：只看它後面接的路徑。
            'guess' => $script !== '' && str_starts_with( $decoded . '/', $script . '/' ) ? substr( $decoded, strlen( $script ) ) : $decoded ];
        $callback = self::callback( $facts, $get, $writes );
        if ( $exit === 'sent' ) {
            $class = 'count';
        } elseif ( $exit === 'cron' ) {
            $class = 'cron:' . ( $source['ip'] !== '' && in_array( $source['ip'], $cfg['cron_sources'], true ) ? 'int' : ( in_array( $source['type'], [ 'lo', 'priv' ], true ) ? $source['type'] : 'pub' ) );
        } elseif ( $exit === 'preload' ) {
            $class = 'preload:' . ( in_array( $detail, [ 'valid', 'forged' ], true ) ? $detail : 'unknown' );
        } elseif ( $ajax === 'as_async_request_queue_runner' ) {
            $class = 'bg';
        } elseif ( self::telemetry( $route, $ajax, $writes, $cfg ) ) {
            $class = 'tele' . ( self::purchaseContext( $server, $post, $cfg, $config ) ? ':buy' : ( $nonce ? ':nonce' : '' ) );
        } elseif ( $callback !== '' ) {
            $class = 'cb:' . $callback;
        } elseif ( $cookies['session'] !== null ) {
            $class = 'cust';
        } elseif ( $cookies['login_valid'] || str_ends_with( $decoded, '/wp-login.php' ) ) {
            $class = 'login';
        } elseif ( $cookies['yscart'] ) {
            $class = 'yscart';
        } else {
            $class = $return ? 'return' : 'anon';
        }
        $flags = ( $cookies['session'] !== null ? 'S' : ( $cookies['cart'] ? 'C' : '' ) ) . ( $cookies['login'] ? 'L' : '' ) . ( $cookies['yscart'] ? 'Y' : '' )
            . ( $nonce ? 'N' : '' ) . ( $return ? 'R' : '' ) . ( $unknown ? 'Q' : '' )
            . ( isset( $get['add-to-cart'] ) || isset( $post['add-to-cart'] ) || $wcAjax === 'add_to_cart' || preg_match( '~\Awc/store(?:/v\d+)?/cart/add-item\z~', (string) $route ) === 1 ? 'A' : '' )
            . ( isset( $server['HTTP_RANGE'] ) || isset( $server['HTTP_IF_RANGE'] ) ? 'H' : '' ) . ( isset( $server['HTTP_X_REQUESTED_WITH'] ) ? 'X' : '' );
        return [
            'c'   => $class,
            'fl'  => $flags === '' ? '-' : $flags,
            'r'   => $exit . ( $exit === 'entry' && $entry !== '' ? ':' . $entry : ( $exit === 'fragments' && is_string( $detail ) && $detail !== '' ? ':' . self::name( $detail ) : '' ) ),
            'src' => $source['key'] !== '' && $cfg['secret'] !== '' ? substr( hash_hmac( 'sha256', $source['key'], $cfg['secret'] ), 0, 8 ) : '-',
            'st'  => $source['type'],
            // 原始位址只記內部的排程來源（不是訪客），每小時彙總用它學習內部排程來源。
            'ip'  => $exit === 'cron' && in_array( $source['type'], [ 'lo', 'priv' ], true ) ? $source['ip'] : '-',
            'ua'  => self::agentLabel( self::text( $server['HTTP_USER_AGENT'] ?? '' ) ),
            'sfs' => in_array( $server['HTTP_SEC_FETCH_SITE'] ?? null, [ 'none', 'same-origin', 'same-site', 'cross-site' ], true ) ? $server['HTTP_SEC_FETCH_SITE'] : '-',
            'ref' => self::refererLabel( self::text( $server['HTTP_REFERER'] ?? '' ), $config ),
            'hv'  => $cookies['session'] === null ? '-' : ( $cookies['foreign'] ? 'forged' : self::wooSession( $cookies['session'], $cfg, (int) self::now() ) ),
            'm'   => $method,
            'pk'  => self::pathKind( $facts, $get, $cfg ),
            'q'   => $names,
            'lp'  => self::pathShape( $path ),
        ];
    }

    /** WordPress 的入口常數：admin、ajax、cron、xmlrpc、rest、installing、shortinit、donotcache；一般頁面是空字串。 */
    public static function entry(): string {
        foreach ( [ 'DOING_CRON' => 'cron', 'DOING_AJAX' => 'ajax', 'XMLRPC_REQUEST' => 'xmlrpc', 'REST_REQUEST' => 'rest', 'WP_INSTALLING' => 'installing',
            'SHORTINIT' => 'shortinit', 'WP_ADMIN' => 'admin', 'DONOTCACHEPAGE' => 'donotcache' ] as $constant => $entry ) {
            if ( defined( $constant ) && constant( $constant ) ) {
                return $entry;
            }
        }
        return '';
    }

    /**
     * 來源：REMOTE_ADDR 的標準寫法（::ffff:a.b.c.d 寫成 IPv4）、來源鍵（IPv4 是完整位址，IPv6 是 /64）與類型：lo、priv、cf（Cloudflare）、
     * pub；不是合格的 IP 時 ip 與 key 是空字串、類型是 -。不看 X-Forwarded-For 這類請求者能自己加的標頭。
     *
     * @return array{ip:string,key:string,type:string}
     */
    public static function source( array $server, array $cfg ): array {
        $address = self::text( $server['REMOTE_ADDR'] ?? '' );
        $packed = filter_var( $address, FILTER_VALIDATE_IP ) === false ? false : inet_pton( $address );
        if ( ! is_string( $packed ) ) {
            return [ 'ip' => '', 'key' => '', 'type' => '-' ];
        }
        if ( strlen( $packed ) === 16 && strncmp( $packed, str_repeat( "\0", 10 ) . "\xff\xff", 12 ) === 0 ) {
            $packed = substr( $packed, 12 );
        }
        $ip = (string) inet_ntop( $packed );
        $type = 'pub';
        foreach ( [ 'lo' => self::LOOPBACK_RANGES, 'priv' => self::PRIVATE_RANGES, 'cf' => array_merge( self::CLOUDFLARE_RANGES, $cfg['cf_ranges'] ) ] as $name => $ranges ) {
            foreach ( $ranges as $range ) {
                if ( self::inRange( $packed, $range ) ) {
                    $type = $name;
                    break 2;
                }
            }
        }
        return [ 'ip' => $ip, 'key' => strlen( $packed ) === 4 ? $ip : inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64', 'type' => $type ];
    }

    private static function inRange( string $packed, string $range ): bool {
        [ $network, $bits ] = explode( '/', $range );
        if ( str_contains( $network, ':' ) !== ( strlen( $packed ) === 16 ) || filter_var( $network, FILTER_VALIDATE_IP ) === false ) {
            return false;
        }
        $base = (string) inet_pton( $network );
        $bits = min( (int) $bits, strlen( $packed ) * 8 );
        $bytes = intdiv( $bits, 8 );
        if ( strncmp( $packed, $base, $bytes ) !== 0 ) {
            return false;
        }
        $mask = 0xff << ( 8 - $bits % 8 ) & 0xff;
        return $bits % 8 === 0 || ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $base[ $bytes ] ) & $mask );
    }

    /**
     * WooCommerce session cookie 的判定（hv 欄，設計 3.3 節）：值是「編號|到期|快到期|雜湊」（也接受舊的 || 分隔），雜湊是
     * hash_hmac( 'md5', '編號|到期', wp_hash( '編號|到期' ) )。鹽只取 wp-config.php 的常數；常數不能用、指紋與 WordPress 端算的不同（有 salt
     * 篩選器）或 session handler 不是 WC_Session_Handler 時是 unverifiable。WooCommerce 10 在 WordPress 6.8 以上改用 wp_fast_hash()
     *（$generic$ 加 40 個字元）：沒有金鑰，誰都算得出來，也是 unverifiable。其他是 valid、expired（過期）、forged、malformed。
     */
    public static function wooSession( string $value, array $cfg, int $now ): string {
        if ( ltrim( $cfg['woo_handler'], '\\' ) !== 'WC_Session_Handler' || $cfg['woo_cookie'] === '' ) {
            return 'unverifiable';
        }
        if ( preg_match( '~\A([A-Za-z0-9_-]{1,64})\|{1,2}([0-9]{10})\|{1,2}[0-9]{10}\|{1,2}([0-9a-f]{32}|\$generic\$[A-Za-z0-9_-]{40})\z~', $value, $parts ) !== 1 ) {
            return 'malformed';
        }
        if ( $parts[3][0] === '$' ) {
            return (int) $parts[2] < $now ? 'expired' : 'unverifiable';
        }
        require_once __DIR__ . '/YSCachePreloadToken.php';
        if ( ! YSCachePreloadToken::constantsUsable() || ! hash_equals( $cfg['salt_fp'], hash_hmac( 'sha256', self::SALT_PROBE, \AUTH_KEY . \AUTH_SALT ) ) ) {
            return 'unverifiable';
        }
        $message = $parts[1] . '|' . $parts[2];
        if ( ! hash_equals( hash_hmac( 'md5', $message, hash_hmac( 'md5', $message, \AUTH_KEY . \AUTH_SALT ) ), $parts[3] ) ) {
            return 'forged';
        }
        return (int) $parts[2] < $now ? 'expired' : 'valid';
    }

    /**
     * 請求帶的 cookie：session 是 WooCommerce session cookie 的值（沒有時是 null；foreign 表示名稱不是這個網站的）、cart（購物車 cookie）、
     * login（登入 cookie）、login_valid（登入 cookie 的格式正確：帳號|到期|權杖|雜湊）、yscart。
     */
    private static function cookieFacts( array $cookie, array $cfg ): array {
        $facts = [ 'session' => null, 'foreign' => false, 'cart' => false, 'login' => false, 'login_valid' => false, 'yscart' => false ];
        foreach ( $cookie as $name => $value ) {
            $name = (string) $name;
            $value = self::text( $value );
            $ours = $cfg['woo_cookie'] !== '' && $name === $cfg['woo_cookie'];
            if ( $ours || str_starts_with( $name, 'wp_woocommerce_session_' ) ) {
                if ( $ours || $facts['session'] === null ) {
                    $facts['session'] = $value;
                    $facts['foreign'] = ! $ours && $cfg['woo_cookie'] !== '';
                }
            } elseif ( $name === 'woocommerce_items_in_cart' || $name === 'woocommerce_cart_hash' ) {
                $facts['cart'] = true;
            } elseif ( ( $cfg['login_cookie'] !== '' && $name === $cfg['login_cookie'] ) || str_starts_with( $name, 'wordpress_logged_in_' ) ) {
                $facts['login'] = true;
                $facts['login_valid'] = $facts['login_valid'] || preg_match( '~\A[^|]{1,240}\|[0-9]{10,12}\|[A-Za-z0-9]{16,64}\|[0-9a-f]{32,64}\z~', $value ) === 1;
            } elseif ( str_starts_with( $name, 'ys_ec_session' ) ) {
                $facts['yscart'] = true;
            }
        }
        return $facts;
    }

    /**
     * 遙測事件（設計 3.3 節）：PixelYourSite 的 REST 路由（pys/v1/events、pys-facebook/v1/event……）、admin-ajax 的 pys_…event，以及設定的
     * 路由與 action；只算 GET、HEAD、OPTIONS 以外的方法。
     */
    private static function telemetry( ?string $route, ?string $ajax, bool $writes, array $cfg ): bool {
        if ( ! $writes ) {
            return false;
        }
        if ( $route !== null && ( preg_match( '~\Apys(?:-[a-z]+)?/v\d+/(?:[^/]+/)*[^/]*event[^/]*\z~', $route ) === 1 || in_array( $route, $cfg['tele_routes'], true ) ) ) {
            return true;
        }
        return $ajax !== null && ( preg_match( '~\Apys_[a-z_]*event\z~', $ajax ) === 1 || in_array( $ajax, $cfg['tele_actions'], true ) );
    }

    /**
     * 購買情境的遙測事件：表單本文的 event 是 Purchase、帶訂單（woo_order、edd_order、order_key），或 Referer 是付款完成頁。
     * JSON 格式的本文不讀（只在要拒絕之前才讀，那是之後的階段）。
     */
    private static function purchaseContext( array $server, array $post, array $cfg, array $config ): bool {
        $order = static fn ( string $key ): bool => ! in_array( self::text( $post[ $key ] ?? '' ), [ '', '0' ], true );
        if ( self::lower( self::text( $post['event'] ?? '' ) ) === 'purchase' || $order( 'woo_order' ) || $order( 'edd_order' ) || $order( 'order_key' ) ) {
            return true;
        }
        if ( preg_match( '~\Ahttps?://[^/?#]+(/[^?#]*)~i', self::text( $server['HTTP_REFERER'] ?? '' ), $match ) !== 1 ) {
            return false;
        }
        $site = (string) self::sitePath( $match[1], $cfg, $config );
        return self::configKind( $site, $cfg ) === 'thankyou' || in_array( $cfg['endpoints']['order_received'], explode( '/', $site ), true );
    }

    /**
     * 回呼的形狀：x 是名稱在清單內（自家金流、物流外掛與 LINE Pay），s 是只有形狀像（任何 wc-api、非 GET 的 REST、ys_ec_session_check、
     * download_file）；都不是時是空字串。WooCommerce 購物車與結帳區塊的 Store API 不是回呼。
     */
    private static function callback( array $facts, array $get, bool $writes ): string {
        if ( in_array( $facts['ajax'], self::CALLBACK_ACTIONS, true ) || in_array( $facts['route'], self::CALLBACK_ROUTES, true )
            || ( $facts['api'] !== '' && preg_match( self::CALLBACK_API, self::lower( $facts['api'] ) ) === 1 ) ) {
            return 'x';
        }
        $rest = $writes && $facts['route'] !== null && ! str_starts_with( $facts['route'], 'wc/store' );
        return $facts['api'] !== '' || $rest || isset( $get['ys_ec_session_check'] ) || isset( $get['download_file'] ) ? 's' : '';
    }

    /**
     * 付款完成或付款頁的形狀：YS CART 的付款完成頁；order-received、order-pay 端點（名稱取自設定）接數字訂單編號、查詢帶 key=wc_order_…；
     * 純文字固定網址的 ?order-received=<編號>&key=…。
     */
    private static function returnShape( string $site, array $get, array $cfg ): bool {
        if ( self::configKind( $site, $cfg ) === 'thankyou' ) {
            return true;
        }
        if ( ! str_starts_with( self::text( $get['key'] ?? '' ), 'wc_order_' ) ) {
            return false;
        }
        $parts = explode( '/', $site );
        foreach ( $cfg['endpoints'] as $endpoint ) {
            $at = is_string( $endpoint ) ? array_search( $endpoint, $parts, true ) : false;
            if ( ( $at !== false && ctype_digit( $parts[ $at + 1 ] ?? '' ) ) || ( is_string( $endpoint ) && ctype_digit( self::text( $get[ $endpoint ] ?? '' ) ) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 請求網址的路徑（未解碼）與查詢字串。代理寫法（GET https://host/path）去掉協定與主機。
     *
     * @return array{0:string,1:string}
     */
    private static function target( array $server ): array {
        $uri = self::text( $server['REQUEST_URI'] ?? '' );
        if ( $uri !== '' && $uri[0] !== '/' ) {
            $uri = (string) preg_replace( '~\Ahttps?://[^/?#]*~i', '', $uri );
        }
        $parts = explode( '?', $uri, 2 );
        return [ $parts[0], $parts[1] ?? '' ];
    }

    /** 網站路徑與語言前綴之後的路徑：解碼、ASCII 小寫、不以 / 開頭。不在這個網站的路徑底下時是 null。 */
    private static function sitePath( string $path, array $cfg, array $config ): ?string {
        $home = self::text( $config['home_path'] ?? '/' );
        $path = substr( $path, 0, 2048 );
        if ( $home !== '' && $home !== '/' ) {
            $path = $path . '/' === $home ? $home : $path;
            if ( ! str_starts_with( $path, $home ) ) {
                return null;
            }
            $path = substr( $path, strlen( $home ) );
        }
        $path = ltrim( self::lower( rawurldecode( $path ) ), '/' );
        $first = explode( '/', $path, 2 )[0];
        if ( $first !== '' && ( in_array( $first, $cfg['lang_prefixes'], true ) || isset( $config['language_slugs'][ $first ] ) ) ) {
            $path = ltrim( substr( $path, strlen( $first ) ), '/' );
        }
        return $path;
    }

    /** 設定的頁面種類（cart、checkout、thankyou、account、shop、product、category、tag）；比對規則見 YSCacheGuard::configPayload()。 */
    private static function configKind( string $site, array $cfg ): string {
        if ( $site === '' ) {
            return '';
        }
        $site = str_ends_with( $site, '/' ) ? $site : $site . '/';
        foreach ( $cfg['paths'] as [ $kind, $prefix, $exact ] ) {
            if ( str_starts_with( $site, $prefix ) && ( $exact === 0 || preg_match( '~\A(?:page/[0-9]+/)?\z~', substr( $site, strlen( $prefix ) ) ) === 1 ) ) {
                return $kind;
            }
        }
        return '';
    }

    /** REST 路由（/wp-json/ 之後的部分，或 rest_route 參數）：解碼、頭尾沒有 /、大小寫不變；不是 REST 請求時是 null。 */
    private static function restRoute( string $plain, array $get ): ?string {
        $at = strpos( self::lower( $plain ) . '/', '/wp-json/' );
        if ( $at !== false ) {
            return trim( substr( $plain, $at + 8 ), '/' );
        }
        return isset( $get['rest_route'] ) && is_string( $get['rest_route'] ) ? trim( substr( $get['rest_route'], 0, 2048 ), '/' ) : null;
    }

    /** 路徑種類（pk 欄）；後面接的名稱見 name()。 */
    private static function pathKind( array $facts, array $get, array $cfg ): string {
        $decoded = $facts['decoded'];
        $file = substr( $decoded, (int) strrpos( $decoded, '/' ) + 1 );
        if ( $facts['entry'] === 'cron' || $file === 'wp-cron.php' ) {
            return 'cron';
        }
        if ( $facts['ajax'] !== null ) {
            return 'ajax:' . self::name( $facts['ajax'] );
        }
        $core = [ 'xmlrpc.php' => 'xmlrpc', 'wp-login.php' => 'login', 'wp-signup.php' => 'login', 'wp-activate.php' => 'login', 'wp-comments-post.php' => 'comment',
            'wp-trackback.php' => 'comment' ][ $file ] ?? '';
        if ( $core !== '' ) {
            return $core;
        }
        if ( $facts['entry'] === 'admin' || str_contains( $decoded, '/wp-admin/' ) ) {
            return 'admin';
        }
        if ( $facts['route'] !== null ) {
            return 'rest:' . self::name( self::routeName( $facts['named'] ) );
        }
        if ( $facts['api'] !== '' ) {
            return 'wc-api:' . self::name( $facts['api'] );
        }
        if ( $facts['wc_ajax'] !== '' ) {
            return 'wc-ajax:' . self::name( $facts['wc_ajax'] );
        }
        if ( $file === 'robots.txt' || isset( $get['robots'] ) ) {
            return 'robots';
        }
        if ( isset( $get['sitemap'] ) || preg_match( '~sitemap[^/]*\.(?:xml|xsl|html?|gz)\z~', $file ) === 1 ) {
            return 'sitemap';
        }
        if ( isset( $get['feed'] ) || preg_match( '~(?:\A|/)feed(?:/(?:rss2?|rdf|atom))?/?\z~', $decoded ) === 1 ) {
            return 'feed';
        }
        if ( preg_match( self::SCAN_PATH, $facts['guess'] ) === 1 ) {
            return 'scan';
        }
        if ( preg_match( self::STATIC_FILE, $file ) === 1 ) {
            return 'static';
        }
        if ( isset( $get['s'] ) || preg_match( '~\Asearch/[^/]~', (string) $facts['site'] ) === 1 ) {
            return 'search';
        }
        if ( $facts['site'] === null ) {
            return 'other';
        }
        $kind = self::configKind( $facts['site'], $cfg );
        if ( $kind !== '' ) {
            return $kind;
        }
        if ( $facts['site'] === '' || $facts['site'] === 'index.php' ) {
            return isset( $get['page_id'] ) ? 'page' : ( isset( $get['p'] ) ? 'post' : 'home' );
        }
        return 'other';
    }

    /** REST 路由的命名空間加第一段：wc/store/v1/cart、pys/v1/events；沒有版本段時取前兩段。 */
    private static function routeName( string $route ): string {
        $parts = explode( '/', $route );
        $take = 2;
        foreach ( $parts as $index => $part ) {
            if ( preg_match( '~\Av\d+\z~i', $part ) === 1 ) {
                $take = $index + 2;
                break;
            }
        }
        return implode( '/', array_slice( $parts, 0, $take ) );
    }

    /**
     * 路徑形狀（lp 欄）：解碼兩次（有些信件會再編碼一次），個資與機密換成代號（mask()），/search/ 後面的搜尋詞換成 :s，超過 40 個字元的路徑段
     * 截斷，最多 120 個字元。不含查詢字串；少了 ? 或 ? 被編碼、參數混進路徑的網址，從那裡開始換成 :q。
     */
    public static function pathShape( string $path ): string {
        $text = rawurldecode( rawurldecode( substr( $path, 0, 1024 ) ) );
        $bare = self::bare( $text );
        $shape = (string) preg_replace( '~(?<![^/])(search/)[^/]+~i', '$1:s', self::mask( $bare ) ) . ( $bare === $text ? '' : ':q' );
        $shape = (string) preg_replace( [ '~([^/]{40})[^/]+~u', '~\A(.{119}).{2,}\z~us' ], [ '$1…', '$1…' ], $shape );
        return $shape === '' ? '-' : $shape;
    }

    /** 第一個 ?、&、=、; 或 # 之前的部分：後面是參數，可能有參數值。 */
    private static function bare( string $text ): string {
        return substr( $text, 0, strcspn( $text, '?&=;#' ) );
    }

    /**
     * 請求者的文字裡可能是個資或機密的部分換成代號：有 @ 的路徑段是 :e（電子郵件）；有權杖的路徑段是 :t（WooCommerce 的訂單金鑰、TOKEN）；
     * 16 位以上的十六進位字串與 UUID 是 :h；4 位以上的數字，以及以符號分組、7 位以上的號碼（電話、日期、IP）是 :n。空白、控制字元、引號與
     * 角括號換成 _。
     */
    private static function mask( string $text ): string {
        if ( preg_match( '//u', $text ) !== 1 ) {
            $text = (string) preg_replace( '~[^\x20-\x7e]+~', '?', $text );
        }
        $text = (string) preg_replace( [ '~[\p{Z}\p{C}<>"\'`\\\\]+~u', '~[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}|[0-9a-f]{16,}~i' ], [ '_', ':h' ], $text );
        $parts = explode( '/', $text );
        foreach ( $parts as $index => $part ) {
            if ( str_contains( $part, '@' ) ) {
                $parts[ $index ] = ':e';
            } elseif ( str_contains( $part, 'wc_order_' ) || ( preg_match_all( '~[0-9A-Za-z]{8,}~', $part, $words ) > 0 && preg_grep( self::TOKEN, $words[0] ) !== [] ) ) {
                $parts[ $index ] = ':t';
            }
        }
        return (string) preg_replace( '~\p{Nd}(?:[\p{Pd}_.()+]{0,2}\p{Nd}){6,}|\p{Nd}{4,}~u', ':n', implode( '/', $parts ) );
    }

    /**
     * 查詢字串的參數名稱（q 欄）：不認得的前面加 ?，排序後最多 8 個（? 排在英文字母前面），以逗號相連；第二個值是有沒有不認得的參數。
     * 不記參數值：沒有 =、名稱也不認得的是 ?~（?ann@example.com 整個都是值）；陣列的鍵不留（a[b] 是 a[]）；名稱裡的個資與權杖換成代號（mask()），
     * 超過 24 個字元時只留前 8 個字元加 ~。
     *
     * @return array{0:string,1:bool}
     */
    private static function queryNames( string $query, array $config ): array {
        $names = [];
        $unknown = false;
        foreach ( explode( '&', substr( $query, 0, 8192 ), self::MAX_PARAMS + 1 ) as $index => $pair ) {
            if ( $pair === '' ) {
                continue;
            }
            $name = rawurldecode( str_replace( '+', ' ', explode( '=', $pair, 2 )[0] ) );
            $known = $index < self::MAX_PARAMS && self::knownParam( $name, $config );
            $unknown = $unknown || ! $known;
            $short = self::bare( rawurldecode( $name ) );
            if ( ! $known && ! str_contains( $pair, '=' ) && ! self::knownParam( $short, $config ) ) {
                $names['?~'] = true;
                continue;
            }
            $short = (string) preg_replace( '~\[.*~s', '[]', self::mask( $short ) );
            $long = strlen( $short ) > 24;
            $names[ ( $known ? '' : '?' ) . preg_replace( '~[^A-Za-z0-9_.\[\]:-]~', '_', $long ? substr( $short, 0, 8 ) : $short ) . ( $long ? '~' : '' ) ] = true;
        }
        $names = array_map( 'strval', array_keys( $names ) );
        sort( $names, SORT_STRING );
        return [ $names === [] ? '-' : implode( ',', array_slice( $names, 0, 8 ) ), $unknown ];
    }

    private static function knownParam( string $name, array $config ): bool {
        $base = explode( '[', self::lower( $name ), 2 )[0];
        if ( in_array( $base, self::KNOWN_PARAMS, true ) || in_array( $name, (array) ( $config['cache_query'] ?? [] ), true ) ) {
            return true;
        }
        foreach ( self::KNOWN_PARAM_PREFIXES as $prefix ) {
            if ( str_starts_with( $base, $prefix ) ) {
                return true;
            }
        }
        return $name !== '' && YSCacheEarlyRequest::onlyIgnoredParams( rawurlencode( $name ), (array) ( $config['ignore_params'] ?? [] ) );
    }

    /**
     * User-Agent 的種類（ua 欄），不存原字串：empty、wordpress（WordPress 自己的 HTTP 請求，例如回環的排程）、tool、googlebot、google-other、
     * bingbot、line、meta、applebot、ai-bot、seo-bot、other-bot、line-app 與 meta-app（App 內建瀏覽器的訪客）、browser、other。
     */
    public static function agentLabel( string $agent ): string {
        if ( trim( $agent ) === '' ) {
            return 'empty';
        }
        foreach ( [
            'wordpress'    => '~\Awordpress/~i',
            'tool'         => '~\A(?:(?:curl|wget|python|aiohttp|httpx|java|okhttp|lwp|php|ruby|perl|axios|node|undici|got|httpie|scrapy|dart)\b|go-http|apache-http|libwww|guzzle|postman|insomnia)'
                . '|headlesschrome|phantomjs|nikto|sqlmap|nuclei|zgrab|masscan|wpscan|gobuster|dirbuster|feroxbuster~i',
            'googlebot'    => '~googlebot~i',
            'google-other' => '~google-|-google|googleother|feedfetcher~i',
            'bingbot'      => '~bingbot|bingpreview|adidxbot|msnbot~i',
            'line'         => '~line-poker|linespider|line-parts~i',
            'meta'         => '~facebookexternalhit|facebot|facebookcatalog|meta-external|meta-webindexer~i',
            'applebot'     => '~applebot~i',
            'ai-bot'       => '~gptbot|oai-searchbot|chatgpt|claude|anthropic|perplexity|ccbot|bytespider|amazonbot|cohere|diffbot|youbot|mistral|ai2bot|deepseek~i',
            'seo-bot'      => '~ahrefs|semrush|mj12bot|dotbot|blexbot|dataforseo|serpstat|petalbot|barkrowler|screaming frog|siteaudit|megaindex|linkfluence|zoominfo|seokicks|rogerbot~i',
            'other-bot'    => '~(?<!cu)bot(?:[/;:),_ -]|\z)|crawl|spider|slurp|monitor|uptime|pingdom|preview|fetcher|checker|scanner|validator|lighthouse|gtmetrix|archiver~i',
            'line-app'     => '~\bline/~i',
            'meta-app'     => '~\bfb(?:an|av|_iab)/|instagram|\bbarcelona ~i',
            'browser'      => '~\A(?:mozilla|opera)/~i',
        ] as $label => $pattern ) {
            if ( preg_match( $pattern, substr( $agent, 0, 512 ) ) === 1 ) {
                return $label;
            }
        }
        return 'other';
    }

    /** Referer 的種類（ref 欄）：none、self、google、facebook（含 Instagram、Threads）、line、other。 */
    private static function refererLabel( string $referer, array $config ): string {
        if ( $referer === '' ) {
            return 'none';
        }
        if ( preg_match( '~\A[a-z][a-z0-9+.-]*://(?:[^/?#@]*@)?([^/?#:]+)~i', $referer, $match ) !== 1 ) {
            return 'other';
        }
        $bare = static fn ( $host ): string => is_string( $host ) ? (string) preg_replace( [ '~:\d+\z~', '~\Awww\.~' ], '', self::lower( $host ) ) : '';
        $host = $bare( $match[1] );
        foreach ( [ $config['host'] ?? '', ...array_values( (array) ( $config['language_hosts'] ?? [] ) ), ...array_keys( (array) ( $config['language_hosts'] ?? [] ) ) ] as $own ) {
            if ( $host === $bare( $own ) ) {
                return 'self';
            }
        }
        // android-app://com.google.android.gm/ 這類 App 的 Referer 以套件名稱當主機。
        foreach ( [ 'google' => '~(?:\A|\.)google\.[a-z.]{2,6}\z|\Acom\.google\.|doubleclick\.net\z|googlesyndication\.com\z~',
            'facebook' => '~(?:\A|\.)(?:facebook|instagram|threads|fb)\.(?:com|net|me)\z|\Acom\.(?:facebook|instagram)\.~',
            'line' => '~(?:\A|\.)line(?:-apps)?\.(?:me|com)\z|\Ajp\.naver\.line~' ] as $label => $pattern ) {
            if ( preg_match( $pattern, $host ) === 1 ) {
                return $label;
            }
        }
        return 'other';
    }

    /**
     * 拿一格槽位：依序試 <池>0、<池>1……，拿到第一格沒有人持有的。前面的格子都有人持有，所以索引是其他處理中請求數的下限，不是它的數目：池子
     * 一直滿的時候，新請求拿到的是剛放開的那一格，索引平均分布在 0 到 W - 1。鎖由核心管理：程序不論怎麼結束（exit、致命錯誤、逾時、被殺）都會釋放，
     * 不會留下殘留的佔用。以 close-on-exec 開檔，外掛執行的子程序不會繼承鎖。不探測、不重試：失敗就是真的有人持有。
     *
     * @return int|null 索引；全部都有人持有時是 -1；槽位檔建不出來或檔案系統不支援 flock 時是 null。
     */
    private static function acquire( string $pool, int $size ): ?int {
        $folder = self::folder( 'slots' );
        for ( $index = 0; $folder !== '' && $index < $size; $index++ ) {
            $handle = @fopen( $folder . '/' . $pool . $index, 'ce' );
            if ( $handle === false ) {
                return null;
            }
            $busy = 0;
            if ( flock( $handle, LOCK_EX | LOCK_NB, $busy ) ) {
                self::$held[ $pool ] = $handle;
                return $index;
            }
            fclose( $handle );
            if ( $busy !== 1 ) {
                return null;
            }
        }
        return $folder === '' ? null : -1;
    }

    /**
     * 持有者摘要 .info/g<索引>（INFO_COLUMNS），不上鎖：Windows 的檔案鎖是強制的，鎖住的槽位檔別的程序讀不到。拿到槽位時寫一次，
     * flush() 補上結束標記；只有持有這一格的程序會寫。
     */
    private static function writeInfo( ?int $slot, array $labels, int $start ): void {
        $folder = $slot !== null && $slot >= 0 ? self::folder( '.info' ) : '';
        if ( $folder !== '' ) {
            $row = [ 't' => $start, 'pid' => function_exists( 'getmypid' ) ? (int) getmypid() : 0 ] + $labels;
            @file_put_contents( $folder . '/g' . $slot, implode( "\t", array_map( static fn ( string $column ): string => (string) $row[ $column ], self::INFO_COLUMNS ) ) . "\n" );
        }
    }

    /** 這個 PHP 版本（PHP_VERSION_ID）可以呼叫 fpm_get_status()：失敗時回傳 false，不會讓工作程序當掉（FPM_STATUS_CRASHES）。 */
    public static function fpmStatusSafe( int $version ): bool {
        foreach ( self::FPM_STATUS_CRASHES as [ $first, $fixed ] ) {
            if ( $version >= $first && $version < $fixed ) {
                return false;
            }
        }
        return true;
    }

    /**
     * fpm_get_status() 的結果：鍵改成小寫、空白改成連字號（狀態頁與函式的寫法不同），池的數字一律是整數（缺少時是 0），程序清單在 procs。
     * 不是 FPM、函式被停用、這個 PHP 版本不能呼叫，或這一次失敗時是 null；$failed 為 true 是最後一種（計分板正被別的程序鎖住，再問一次多半
     * 就有）。active-processes 包含呼叫者自己。
     */
    public static function fpmStatus( ?bool &$failed = null ): ?array {
        $status = self::$fpm !== null ? ( self::$fpm )() : ( function_exists( 'fpm_get_status' ) && self::fpmStatusSafe( PHP_VERSION_ID ) ? @fpm_get_status() : null );
        $failed = $status === false;
        if ( ! is_array( $status ) || $status === [] ) {
            return null;
        }
        $hyphen = static function ( array $values ): array {
            $result = [];
            foreach ( $values as $key => $value ) {
                $result[ str_replace( ' ', '-', self::lower( (string) $key ) ) ] = $value;
            }
            return $result;
        };
        $status = $hyphen( $status );
        foreach ( [ 'start-time', 'accepted-conn', 'listen-queue', 'max-listen-queue', 'listen-queue-len', 'idle-processes', 'active-processes', 'total-processes',
            'max-active-processes', 'max-children-reached', 'slow-requests' ] as $key ) {
            $status[ $key ] = is_numeric( $status[ $key ] ?? null ) ? (int) $status[ $key ] : 0;
        }
        $status['process-manager'] = self::lower( self::text( $status['process-manager'] ?? '' ) );
        $status['procs'] = array_map( $hyphen, array_values( array_filter( is_array( $status['procs'] ?? null ) ? $status['procs'] : [], 'is_array' ) ) );
        return $status;
    }

    /**
     * 判斷證據用的工作程序上限 W_now（設計 3.5 節）：$w（W 加上看到的最大忙碌數）、static 的 total processes、碰過上限時的 max active
     * processes 取最大。只靠 $w 時，W 填得比實際少，忙碌數每創一次新高都會被當成全滿。pool 不是 static、而且 FPM 啟動以來沒碰過上限時是 0：
     * 一定還有空的工作程序可以開，不算證據。WordPress 端（預載讓路）也用這個方法。
     */
    public static function workersNow( array $status, int $w ): int {
        $static = $status['process-manager'] === 'static';
        if ( ! $static && $status['max-children-reached'] < 1 ) {
            return 0;
        }
        return max( $w, $static ? $status['total-processes'] : 0, $status['max-active-processes'] );
    }

    /**
     * PHP-FPM 現在有沒有證據真的塞住（設計 3.5 節）：全部的工作程序都在忙；看得到佇列（TCP 監聽，listen queue len 大於 0）時還要有人在排隊。
     * 沒有 FPM 狀態，或不知道上限時沒有證據。
     */
    public static function evidence( ?array $status, int $w ): bool {
        $workers = $status === null ? 0 : self::workersNow( $status, $w );
        return $workers > 0 && $status['active-processes'] >= $workers && ( $status['listen-queue-len'] < 1 || $status['listen-queue'] >= 1 );
    }

    /** W 加上 drop-in 看到的最大忙碌數（w.seen）；W 未知時是 0。只在 g 索引接近 W 時讀。 */
    private static function effectiveWorkers( int $w ): int {
        return $w > 0 ? min( self::MAX_WORKERS, max( $w, (int) self::get( 'w.seen' ) ) ) : 0;
    }

    /** 同時處理中的請求比 W 多：W 填得太低。記下看到的數目，WordPress 端下一次彙總時併入 W。 */
    private static function noteSeen( int $busy, int $w ): void {
        if ( $w > 0 && $busy > $w ) {
            self::put( 'w.seen', (string) min( self::MAX_WORKERS, $busy ) );
        }
    }

    /** 把有證據的這一秒寫進 press.bin（同一秒只寫一次，不上鎖：各程序寫的是同一個值）。 */
    private static function markSecond( int $now ): void {
        $handle = @fopen( self::$dir . '/press.bin', 'c+b' );
        if ( $handle === false ) {
            return;
        }
        $at = ( $now % self::PRESS_SECONDS ) * 4;
        $value = pack( 'V', $now );
        // 磁碟滿時 fwrite() 會留下 notice，這時 WordPress 還沒載入：印在頁面前面會讓 cookie 與轉址失效。
        if ( fseek( $handle, $at ) === 0 && @fread( $handle, 4 ) !== $value && fseek( $handle, $at ) === 0 ) {
            @fwrite( $handle, $value );
        }
        fclose( $handle );
    }

    /** 最近 10 秒內有沒有證據。有證據才會寫 press.bin，檔案最近沒有改過時不必讀內容。 */
    private static function pressedLately( int $now ): bool {
        $file = self::$dir . '/press.bin';
        clearstatcache( true, $file );
        return is_file( $file ) && (int) @filemtime( $file ) > $now - self::PRESS_LATELY && self::pressedSeconds( self::$dir, $now, self::PRESS_LATELY ) > 0;
    }

    /** 最近 $window 秒（最多 600）裡有證據的秒數；未來的時間（時鐘被往回調）與檔案尾端不完整的一格不算。 */
    public static function pressedSeconds( string $dir, int $now, int $window = self::PRESS_SECONDS ): int {
        $file = $dir . '/press.bin';
        $bytes = is_file( $file ) ? (string) @file_get_contents( $file, false, null, 0, self::PRESS_SECONDS * 4 ) : '';
        $count = 0;
        foreach ( unpack( 'V*', $bytes ) ?: [] as $second ) {
            $count += $second > $now - $window && $second <= $now ? 1 : 0;
        }
        return $count;
    }

    /**
     * 要不要拍快照，以及原因：limit（FPM 又碰到上限）、queue（有人在排隊）、full（全部在忙）、near（只剩一個空的）；slots 是沒有 FPM 狀態時
     * 只知道 g 索引接近 W，或槽位全滿。W 未知時以 7 個同時忙碌當作接近滿。條件比 evidence() 寬：快照只是紀錄。只有一個請求在跑時不算接近滿：
     * 只有 2 個工作程序的池子，一位訪客慢慢逛就會一直拍。
     *
     * @param int|null $slot g 索引（acquire()）
     * @return string[]
     */
    private static function incidentReasons( ?array $status, int $w, ?int $slot ): array {
        if ( $status === null ) {
            return $slot === 0 ? [] : [ 'slots' ];
        }
        $why = self::limitReached( $status ) ? [ 'limit' ] : [];
        if ( $status['listen-queue'] >= 1 ) {
            $why[] = 'queue';
        }
        $workers = max( $w, self::workersNow( $status, $w ) );
        $busy = $status['active-processes'];
        if ( $busy >= 2 && $busy >= ( $workers > 0 ? $workers - 1 : self::UNKNOWN_NEAR + 1 ) ) {
            $why[] = $workers > 0 && $busy >= $workers ? 'full' : 'near';
        }
        return $why === [] && $slot === -1 ? [ 'slots' ] : $why;
    }

    /**
     * FPM 的「碰到上限」次數比上次看到的多（fpm.last 記「start time、次數」，數值改變時才寫）。第一次看到時只記下。FPM 重新啟動（start time
     * 改變）後次數從 0 算起，工作程序上限可能也改了：看過的最大忙碌數（w.seen）作廢。
     */
    private static function limitReached( array $status ): bool {
        $start = $status['start-time'];
        $reached = $status['max-children-reached'];
        $last = array_map( 'intval', explode( "\t", self::get( 'fpm.last' ) ) );
        $known = count( $last ) === 2;
        if ( $known && $last[0] === $start && $reached <= $last[1] ) {
            return false;
        }
        self::put( 'fpm.last', $start . "\t" . $reached );
        if ( $known && $last[0] !== $start && is_file( self::$dir . '/w.seen' ) ) {
            @unlink( self::$dir . '/w.seen' );
        }
        return $known && $reached > 0;
    }

    /**
     * 拍一份快照（每 60 秒最多一份，拿到 incident.lock 才拍，剩餘空間要夠）。incident.last 記「流水號、時間」，先更新再拍：拍的途中出錯也不會
     * 每個請求都重試。沒拍成時只在 incidents.tsv 記一行，每秒最多一行。
     */
    private static function maybeIncident( array $why, ?array $status, int $w, ?int $slot, array $cfg ): void {
        $now = self::now();
        $recent = static function () use ( $now ): array {
            $last = array_map( 'intval', explode( "\t", self::get( 'incident.last' ) ) );
            $age = count( $last ) === 2 ? (int) $now - $last[1] : self::INCIDENT_INTERVAL;
            return [ $last[0], $age >= 0 && $age < self::INCIDENT_INTERVAL ];
        };
        $line = [ 't' => (int) floor( $now * 1000 ), 'n' => '-', 'why' => implode( ',', $why ), 'result' => 'rate', 'fq' => $status['listen-queue'] ?? '-',
            'fa' => $status['active-processes'] ?? '-', 'ft' => $status['total-processes'] ?? '-', 'fm' => $status['max-children-reached'] ?? '-', 'w' => $w,
            'g' => $slot ?? '-', 'run' => '-', 'top' => '-' ];
        $lock = $recent()[1] ? null : @fopen( self::$dir . '/incident.lock', 'ce' );
        if ( is_resource( $lock ) ) {
            try {
                $line['result'] = 'lock';
                if ( flock( $lock, LOCK_EX | LOCK_NB ) ) {
                    [ $number, $tooSoon ] = $recent();
                    $line['result'] = $tooSoon ? 'rate' : ( self::roomy() ? 'fail' : 'space' );
                    if ( $line['result'] === 'fail' ) {
                        self::put( 'incident.last', ( $number + 1 ) . "\t" . (int) $now );
                        $snapshot = self::snapshot( $number + 1, $why, $status, $w, $slot, $cfg, $now );
                        $classes = array_count_values( array_map( static fn ( array $holder ): string => $holder['c'], $snapshot['running'] ) );
                        arsort( $classes );
                        $line['run'] = count( $snapshot['running'] );
                        $line['top'] = implode( ',', array_map( static fn ( string $class, int $count ): string => $class . '=' . $count, array_keys( $classes ), $classes ) ) ?: '-';
                        if ( self::saveSnapshot( $number + 1, $snapshot ) ) {
                            $line['result'] = 'ok';
                            $line['n'] = $number + 1;
                        }
                    }
                    $log = self::$dir . '/incidents.tsv';
                    clearstatcache( true, $log );
                    if ( is_file( $log ) && (int) @filesize( $log ) > self::INCIDENT_LOG_BYTES ) {
                        @rename( $log, $log . '.1' );
                    }
                }
            } finally {
                fclose( $lock );
            }
        }
        $log = self::$dir . '/incidents.tsv';
        clearstatcache( true, $log );
        if ( $line['result'] === 'ok' || ! is_file( $log ) || (int) @filemtime( $log ) !== (int) $now ) {
            self::append( $log, implode( "\t", array_map( static fn ( string $column ): string => (string) $line[ $column ], self::INCIDENT_COLUMNS ) ) . "\n" );
        }
    }

    /**
     * 快照的內容（設計 4.2 節）：原因、W、FPM 的池與每個工作程序、正在跑的請求（runningHolders()）、最近 10 分鐘的清除紀錄。網址只留路徑形狀
     * 與參數名稱。
     */
    private static function snapshot( int $number, array $why, ?array $status, int $w, ?int $slot, array $cfg, float $now ): array {
        $pool = null;
        $processes = [];
        if ( $status !== null ) {
            $pool = array_intersect_key( $status, array_flip( [ 'pool', 'process-manager', 'start-time', 'accepted-conn', 'listen-queue', 'max-listen-queue', 'listen-queue-len',
                'idle-processes', 'active-processes', 'total-processes', 'max-active-processes', 'max-children-reached', 'slow-requests' ] ) );
            foreach ( $status['procs'] as $process ) {
                [ $path, $query ] = self::target( [ 'REQUEST_URI' => $process['request-uri'] ?? '' ] );
                $query = self::text( $process['query-string'] ?? '' ) !== '' ? self::text( $process['query-string'] ) : $query;
                $script = str_replace( '\\', '/', self::text( $process['script'] ?? '' ) );
                $root = rtrim( str_replace( '\\', '/', (string) ABSPATH ), '/' ) . '/';
                $processes[] = [
                    'pid'      => (int) ( $process['pid'] ?? 0 ),
                    'state'    => substr( self::text( $process['state'] ?? '' ), 0, 40 ),
                    'ms'       => intdiv( (int) ( $process['request-duration'] ?? 0 ), 1000 ),
                    'requests' => (int) ( $process['requests'] ?? 0 ),
                    'm'        => preg_match( '~\A[A-Za-z]{0,12}\z~', self::text( $process['request-method'] ?? '' ) ) === 1 ? (string) ( $process['request-method'] ?? '' ) : 'other',
                    'lp'       => self::pathShape( $path ),
                    'q'        => self::queryNames( $query, [] )[0],
                    // 同一個池也服務其他網站時，只留檔名。
                    'script'   => str_starts_with( $script, $root ) ? substr( $script, strlen( $root ) ) : '…/' . basename( $script ),
                    'cpu'      => round( (float) ( $process['last-request-cpu'] ?? 0 ), 2 ),
                    'mem'      => (int) ( $process['last-request-memory'] ?? 0 ),
                    'length'   => (int) ( $process['request-length'] ?? $process['content-length'] ?? 0 ),
                ];
            }
        }
        return [
            'v'         => 1,
            'n'         => $number,
            't'         => (int) floor( $now * 1000 ),
            'why'       => $why,
            'mode'      => $cfg['mode'],
            'w'         => $w,
            'w_src'     => $cfg['workers_src'],
            'w_now'     => $status === null ? 0 : self::workersNow( $status, $w ),
            'g'         => $slot,
            'pressed'   => self::pressedSeconds( self::$dir, (int) $now ),
            'fpm'       => $pool,
            'running'   => self::runningHolders( $cfg['slots'], $status === null ? [] : $status['procs'], $now ),
            'processes' => $processes,
            'purges'    => self::purgesTail( $now ),
        ];
    }

    /**
     * 正在跑的請求：讀 .info 裡有開始時間、沒有結束標記的摘要。FPM 有程序清單時以它為準：同一個程序還在跑、而且這個請求不是在摘要寫下之後
     * 才開始的（工作程序會接著處理下一個請求，被殺掉或 shutdown 裡 exit 的請求沒有結束標記）。沒有程序清單，或摘要沒有程序編號（主機停用
     * getmypid()）時，只算開始不到 180 秒的。
     *
     * @return array<int,array<string,mixed>>
     */
    private static function runningHolders( int $slots, array $processes, float $now ): array {
        $started = [];
        foreach ( $processes as $process ) {
            if ( self::lower( self::text( $process['state'] ?? '' ) ) !== 'idle' ) {
                $started[ (int) ( $process['pid'] ?? 0 ) ] = $now - (int) ( $process['request-duration'] ?? 0 ) / 1000000;
            }
        }
        $running = [];
        for ( $slot = 0; $slot < $slots; $slot++ ) {
            $file = self::$dir . '/.info/g' . $slot;
            $lines = is_file( $file ) ? explode( "\n", (string) @file_get_contents( $file, false, null, 0, 2048 ) ) : [];
            $values = explode( "\t", $lines[0] ?? '' );
            if ( count( $values ) !== count( self::INFO_COLUMNS ) || str_starts_with( $lines[1] ?? '', 'end' ) ) {
                continue;
            }
            $holder = array_combine( self::INFO_COLUMNS, $values );
            $age = $now - (int) $holder['t'] / 1000;
            $begin = $started[ (int) $holder['pid'] ] ?? null;
            if ( $started !== [] && (int) $holder['pid'] > 0 ? $begin === null || $begin > $now - $age + 1 : $age >= self::HOLDER_AGE ) {
                continue;
            }
            unset( $holder['t'] );
            $holder['pid'] = (int) $holder['pid'];
            $running[] = [ 'slot' => $slot, 'ms' => max( 0, (int) round( $age * 1000 ) ) ] + $holder;
        }
        return $running;
    }

    /**
     * 最近 10 分鐘的清除紀錄（purges.tsv 由 WordPress 端寫入）：只讀最後 64 KB，最多 200 行。讀到的第一行多半不完整，它開頭的數字比完整的
     * 時間小（少了前面幾位，或根本不是時間），會被當成舊的紀錄略過。
     */
    private static function purgesTail( float $now ): array {
        $file = self::$dir . '/purges.tsv';
        $size = is_file( $file ) ? (int) @filesize( $file ) : 0;
        $bytes = $size > 0 ? (string) @file_get_contents( $file, false, null, max( 0, $size - 65536 ), 65536 ) : '';
        return array_values( array_filter( array_slice( explode( "\n", trim( $bytes ) ), -200 ), static fn ( string $line ): bool => (int) $line > ( $now - 600 ) * 1000 ) );
    }

    /** 寫入 incidents/incident-<流水號 % 50>.json，先寫暫存檔再改名。超過 64 KB 時依序截短清除紀錄、程序清單與正在跑的請求。 */
    private static function saveSnapshot( int $number, array $snapshot ): bool {
        $folder = self::folder( 'incidents' );
        $encode = static fn ( array $data ): string => (string) json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
        $json = $encode( $snapshot );
        foreach ( [ [ 'purges', -50 ], [ 'processes', 64 ], [ 'purges', 0 ], [ 'processes', 16 ], [ 'running', 64 ] ] as [ $key, $keep ] ) {
            if ( strlen( $json ) <= self::SNAPSHOT_BYTES ) {
                break;
            }
            $snapshot[ $key ] = $keep < 0 ? array_slice( $snapshot[ $key ], $keep ) : array_slice( $snapshot[ $key ], 0, $keep );
            $snapshot['cut'] = true;
            $json = $encode( $snapshot );
        }
        if ( $folder === '' || $json === '' || strlen( $json ) > self::SNAPSHOT_BYTES ) {
            return false;
        }
        $temporary = $folder . '/.incident.tmp';
        return @file_put_contents( $temporary, $json ) === strlen( $json ) && @rename( $temporary, $folder . '/incident-' . $number % self::INCIDENT_FILES . '.json' );
    }

    /** 第一個 shutdown 函式只再註冊一次 flush()：真正的 flush 就排在 WordPress 的 shutdown_action_hook() 與其他外掛之後。 */
    public static function outerShutdown(): void {
        try {
            register_shutdown_function( [ self::class, 'flush' ] );
        } catch ( \Throwable $failure ) {
            self::fail( $failure );
        }
    }

    /**
     * 請求結束：寫一行紀錄、累加每小時計數、在 .info 補上結束標記。排在 WordPress 所有 shutdown 工作之後，所以耗時包含外掛在 shutdown 呼叫
     * 外部 API 的時間，這裡出錯也不會讓 WooCommerce 存不了 session。記憶體不夠時什麼都不做。
     *
     * 紀錄的欄位（LOG_COLUMNS）：t 開始時間（Unix 毫秒）、d 總耗時（毫秒）、cpu（毫秒）、mb 記憶體最高用量、gu 防護本身的耗時（微秒：讀設定、貼標籤、
     * 拿槽位、問 FPM）、sx 快照與輪替的耗時（微秒）、g 槽位索引（開始時至少還有這麼多個請求在跑；-1 是全滿，- 是沒有檔案鎖）、s 狀態碼、k 決定（admit；槽位全滿時是 gover）、
     * w 這一行代表幾筆、fq 與 fa 問到的 FPM 佇列與忙碌數；其他見 labels()。
     */
    public static function flush(): void {
        $record = self::$record;
        self::$record = null;
        if ( $record === null ) {
            return;
        }
        try {
            if ( ! self::memoryLeft() ) {
                return;
            }
            $clock = hrtime( true );
            $rotating = false;
            $logs = self::rotate( $rotating );
            $rotated = $rotating ? intdiv( hrtime( true ) - $clock, 1000 ) : 0;
            $status = http_response_code();
            $slot = $record['slot'];
            $row = [
                't'   => $record['start'],
                'd'   => max( 0, (int) round( ( $clock - $record['clock'] ) / 1000000 + $record['lead'] ) ),
                'cpu' => max( 0, intdiv( self::cpu() - $record['cpu'], 1000 ) ),
                'mb'  => function_exists( 'memory_get_peak_usage' ) ? round( memory_get_peak_usage() / 1048576, 1 ) : 0,
                'gu'  => $record['gu'],
                'sx'  => $record['sx'] + $rotated,
                'g'   => $slot ?? '-',
                's'   => is_int( $status ) ? $status : 0,
                'k'   => $slot === -1 ? 'gover' : 'admit',
                'w'   => 1,
                'fq'  => $record['fq'],
                'fa'  => $record['fa'],
            ] + $record['labels'];
            if ( $logs ) {
                self::append( self::$dir . '/log-0.tsv', implode( "\t", array_map( static fn ( string $column ): string => (string) $row[ $column ], self::LOG_COLUMNS ) ) . "\n" );
            }
            if ( $slot !== null ) {
                self::bumpCounters( $row, $slot );
            }
            $info = self::$dir . '/.info/g' . $slot;
            if ( $slot !== null && $slot >= 0 && is_file( $info ) ) {
                self::append( $info, "end\t" . (int) floor( self::now() * 1000 ) . "\n" );
            }
        } catch ( \Throwable $failure ) {
            self::fail( $failure );
        }
    }

    /**
     * log-0.tsv 超過 2 MB 時輪替成 log-1.tsv、log-2.tsv；拿到 log.lock 才做，並在鎖裡重新量大小，別的程序剛輪替完就不再做。輪替不了
     * （Windows 上檔案被開著）而且超過 4 MB，或剩餘空間不夠時回傳 false：停止追加。$rotating 是有沒有要輪替（耗時才記進 sx）。
     */
    private static function rotate( bool &$rotating ): bool {
        $file = self::$dir . '/log-0.tsv';
        $size = static function () use ( $file ): int {
            clearstatcache( true, $file );
            return is_file( $file ) ? (int) @filesize( $file ) : 0;
        };
        if ( ! self::roomy() ) {
            return false;
        }
        $rotating = $size() > self::LOG_BYTES;
        if ( ! $rotating ) {
            return true;
        }
        $lock = @fopen( self::$dir . '/log.lock', 'ce' );
        if ( $lock !== false ) {
            if ( flock( $lock, LOCK_EX | LOCK_NB ) && $size() > self::LOG_BYTES ) {
                if ( is_file( self::$dir . '/log-1.tsv' ) ) {
                    @rename( self::$dir . '/log-1.tsv', self::$dir . '/log-2.tsv' );
                }
                @rename( $file, self::$dir . '/log-1.tsv' );
            }
            fclose( $lock );
        }
        return $size() <= self::LOG_BYTES * 2;
    }

    /**
     * 每小時計數 cnt/<YmdH>-g<索引>.json（UTC，以請求結束的時間為準）：n 是「類別|出口|狀態碼區間|決定」→ [ 次數, 耗時總和, CPU 總和, 最長耗時 ]
     * （毫秒），d 與 gu 是耗時與防護耗時的 log2 直方圖。依持有的 g 槽位分檔，同一時間只有一個程序讀寫，不必上鎖；g 索引的分布就是各檔的次數
     * （索引只是下限，見 acquire()：池子一直滿時平均分布在每一格）。
     * 槽位全滿的請求寫進 <YmdH>-over.json，拿到鎖才寫（試 5 次）。
     */
    private static function bumpCounters( array $row, int $slot ): void {
        $folder = self::folder( 'cnt' );
        if ( $folder === '' ) {
            return;
        }
        $hour = gmdate( 'YmdH', (int) self::now() );
        $file = $folder . '/' . $hour . ( $slot < 0 ? '-over' : '-g' . $slot ) . '.json';
        clearstatcache( true, $file );
        $fresh = ! is_file( $file );
        $handle = @fopen( $file, 'c+b' );
        if ( $handle === false ) {
            return;
        }
        for ( $try = 0, $locked = $slot >= 0; ! $locked && $try < 5; $try++ ) {
            $locked = flock( $handle, LOCK_EX | LOCK_NB );
            if ( ! $locked ) {
                usleep( random_int( 200, 1000 ) );
            }
        }
        if ( $locked ) {
            $old = (string) @stream_get_contents( $handle );
            $data = json_decode( $old, true );
            $data = [ 'n' => is_array( $data['n'] ?? null ) ? $data['n'] : [], 'd' => self::buckets( $data['d'] ?? null, self::DURATION_BUCKETS ), 'gu' => self::buckets( $data['gu'] ?? null, self::COST_BUCKETS ) ];
            $key = $row['c'] . '|' . $row['r'] . '|' . intdiv( $row['s'], 100 ) . 'xx|' . $row['k'];
            if ( ! isset( $data['n'][ $key ] ) && count( $data['n'] ) >= self::MAX_COUNTERS ) {
                $key = '*|*|*|' . $row['k'];
            }
            [ $count, $time, $cpu, $longest ] = is_array( $data['n'][ $key ] ?? null ) && count( $data['n'][ $key ] ) === 4 ? array_map( 'intval', array_values( $data['n'][ $key ] ) ) : [ 0, 0, 0, 0 ];
            $data['n'][ $key ] = [ $count + 1, $time + $row['d'], $cpu + $row['cpu'], max( $longest, $row['d'] ) ];
            $data['d'][ self::bucket( $row['d'], 1, self::DURATION_BUCKETS ) ]++;
            $data['gu'][ self::bucket( $row['gu'], 8, self::COST_BUCKETS ) ]++;
            $json = (string) json_encode( $data, JSON_UNESCAPED_SLASHES );
            // 先寫再截斷：內容只會變長或差幾個位元組，途中被殺時最多是這一份讀不懂（下次從頭算）。磁碟滿、只寫進一部分時把原本的內容放回去
            // （那些區塊本來就是這個檔案的），這個請求不算。
            foreach ( [ $json, $old ] as $bytes ) {
                if ( rewind( $handle ) && @fwrite( $handle, $bytes ) === strlen( $bytes ) ) {
                    ftruncate( $handle, strlen( $bytes ) );
                    break;
                }
            }
        }
        fclose( $handle );
        if ( $fresh && $slot === 0 ) {
            self::pruneCounters( $folder );
        }
    }

    /** 每小時彙總沒有在跑（WP-Cron 停了）時，計數檔不會無限增加：換到新的一小時時刪掉 72 小時以前的。 */
    private static function pruneCounters( string $folder ): void {
        $oldest = gmdate( 'YmdH', (int) self::now() - self::COUNTER_HOURS * 3600 );
        foreach ( @scandir( $folder ) ?: [] as $name ) {
            if ( preg_match( '~\A([0-9]{10})-~', $name, $match ) === 1 && strcmp( $match[1], $oldest ) < 0 ) {
                @unlink( $folder . '/' . $name );
            }
        }
    }

    /** 直方圖的格數不對（檔案壞掉或版本不同）時從 0 算起。 */
    private static function buckets( $value, int $count ): array {
        return self::isList( $value, $count + 1 ) && count( $value ) === $count + 1 ? array_map( 'intval', $value ) : array_fill( 0, $count + 1, 0 );
    }

    /** 數值落在第幾格：第一格是 ≤ $first，每格加倍，超過最後一格的是 $count。 */
    private static function bucket( int $value, int $first, int $count ): int {
        for ( $index = 0; $index < $count; $index++, $first *= 2 ) {
            if ( $value <= $first ) {
                return $index;
            }
        }
        return $count;
    }

    /** 防護自己的錯誤：放行，並在 guard-error.json 留下最近一次（每 60 秒最多寫一次），設定頁會提示。 */
    private static function fail( \Throwable $failure ): void {
        try {
            $file = self::$dir . '/guard-error.json';
            clearstatcache( true, $file );
            if ( self::$dir === '' || ( is_file( $file ) && (int) @filemtime( $file ) > time() - self::ERROR_INTERVAL ) ) {
                return;
            }
            @file_put_contents( $file, (string) json_encode( [ 't' => time(), 'class' => get_class( $failure ), 'message' => substr( $failure->getMessage(), 0, 300 ),
                'file' => basename( $failure->getFile() ), 'line' => $failure->getLine(), 'php' => PHP_VERSION ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) );
        } catch ( \Throwable $ignored ) {
        }
    }

    /** 防護資料夾裡的子資料夾；不在時建立（0700），建不出來時是空字串。 */
    private static function folder( string $name ): string {
        $folder = self::$dir . '/' . $name;
        return is_dir( $folder ) || @mkdir( $folder, 0700 ) || is_dir( $folder ) ? $folder : '';
    }

    /** 防護資料夾裡的小檔案；不在時是空字串。 */
    private static function get( string $name ): string {
        $file = self::$dir . '/' . $name;
        return is_file( $file ) ? (string) @file_get_contents( $file, false, null, 0, 256 ) : '';
    }

    private static function put( string $name, string $value ): void {
        @file_put_contents( self::$dir . '/' . $name, $value );
    }

    /** 追加一行。Linux 上一次 write() 就是完整的一行；Windows 的追加不是單一動作，要上鎖才不會互相蓋掉。 */
    private static function append( string $file, string $line ): void {
        @file_put_contents( $file, $line, DIRECTORY_SEPARATOR === '\\' ? FILE_APPEND | LOCK_EX : FILE_APPEND );
    }

    private static function roomy(): bool {
        $free = function_exists( 'disk_free_space' ) ? @disk_free_space( self::$dir ) : false;
        return $free === false || $free >= self::FREE_BYTES;
    }

    /** 記憶體還夠不夠寫紀錄：離上限至少 2 MB，而且拿得到新的區塊（2 MB），或已經拿到的區塊裡還有 1 MB。主機停用了這兩個函式時當作夠。 */
    private static function memoryLeft(): bool {
        if ( ! function_exists( 'ini_get' ) || ! function_exists( 'memory_get_usage' ) ) {
            return true;
        }
        $setting = trim( (string) ini_get( 'memory_limit' ) );
        $limit = (int) $setting * ( [ 'g' => 1073741824, 'm' => 1048576, 'k' => 1024 ][ self::lower( substr( $setting, -1 ) ) ] ?? 1 );
        if ( $limit <= 0 ) {
            return true;
        }
        $used = memory_get_usage();
        $taken = memory_get_usage( true );
        return $limit - $used >= self::FLUSH_MEMORY && ( $limit - $taken >= self::FLUSH_MEMORY || $taken - $used >= self::FLUSH_MEMORY / 2 );
    }

    /** 這個程序到目前用掉的 CPU 時間（使用者加系統，微秒）；PHP-FPM 的工作程序會累計，只有差值有意義。 */
    private static function cpu(): int {
        $usage = function_exists( 'getrusage' ) ? getrusage() : false;
        return is_array( $usage ) ? ( ( $usage['ru_utime.tv_sec'] ?? 0 ) + ( $usage['ru_stime.tv_sec'] ?? 0 ) ) * 1000000 + ( $usage['ru_utime.tv_usec'] ?? 0 ) + ( $usage['ru_stime.tv_usec'] ?? 0 ) : 0;
    }

    private static function now(): float {
        return self::$clock !== null ? (float) ( self::$clock )() : microtime( true );
    }

    /** lstat()（不跟隨 symlink）；不存在時是 null。 */
    private static function stat( string $path ): ?array {
        clearstatcache( true, $path );
        $stat = file_exists( $path ) || is_link( $path ) ? @lstat( $path ) : false;
        return is_array( $stat ) ? $stat : null;
    }

    /** POSIX 上群組與其他人沒有任何權限（Windows 的權限位元沒有意義）。 */
    private static function privateMode( int $mode ): bool {
        return ( self::$separator ?? DIRECTORY_SEPARATOR ) !== '/' || ( $mode & 0077 ) === 0;
    }

    /** 字串原樣回傳，其他型別（例如 ?action[]=x 的陣列）是空字串。 */
    private static function text( $value ): string {
        return is_string( $value ) ? $value : '';
    }

    /** 只轉 ASCII 的小寫（PHP 8.2 以前的 strtolower() 依 locale，會改到 UTF-8 的位元組）。 */
    private static function lower( string $value ): string {
        return strtr( $value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
    }

    /** 請求者決定的名稱（action、端點、路由）：個資與權杖換成代號（mask()），只留 [a-z0-9_/:-]，最多 40 個字元；空的是 -。 */
    private static function name( string $value ): string {
        $value = substr( (string) preg_replace( '~[^a-z0-9_/:-]+~', '', self::lower( self::mask( self::bare( substr( $value, 0, 200 ) ) ) ) ), 0, 40 );
        return $value === '' ? '-' : $value;
    }
}
