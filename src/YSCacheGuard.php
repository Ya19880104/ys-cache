<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * DoS 防護的 WordPress 端（設計 9.6 第 4、8、9 步）。
 *
 * - 防護資料夾（directory()）：快取儲存區旁的「<儲存區名稱>-guard」，與 drop-in 端用同一條路徑規則（3.4 節）。只由網頁請求建立
 *   （命令列可能是 root 或部署帳號，會建出網頁使用者用不了的資料夾）；權限 0700、擁有者是這個程序的使用者、不可以是 symlink。
 * - config.json：drop-in 端的防護讀的設定，內容只由選項決定（configPayload()），先寫暫存檔再改名（writeConfig()）。init 優先序 1 的
 *   ensure() 在 rev、修改時間或內容與選項記下的不一致時重寫；自動改寫（auto、repair）一小時最多 6 次，管理員與命令列不受限。
 * - 觀察模式預設關閉，只有管理員（manage_options）與命令列能開啟（saveSettings()）。rescueOff() 寫入 guard.off 立即停用；
 *   ensure() 永遠不刪 guard.off，只有 rescueOn() 刪除。
 * - YS_CACHE_GUARD 定義為 false 時完全不動作：不建立資料夾、不寫 config.json、不記清除。讀取器失敗的提示與防護無關，照常顯示。
 * - 選項（9.4 節）：ys_cache_guard 自動載入；_rev、_state、_secret、_runtime、_learned、_stats 不自動載入。這些名稱不符合
 *   YSCacheEarly::observeChanges() 與 YSCacheInvalidation::optionChanged() 的清除規則，儲存它們不會清除快取。
 * - 清除紀錄（setTrigger()、notePurge()）：防護資料夾的 purges.tsv。
 * - 讀取器失敗（readerError()、notices()）：drop-in 載入讀取器失敗時在快取儲存區留下 early-reader-error.json，所有網站的後台都提示。
 */
final class YSCacheGuard {
    /** 管理員設定（自動載入）：mode、workers、cron_sources、cf_ranges、tele_routes、tele_actions，見 sanitize()。 */
    public const OPTION = 'ys_cache_guard';
    /** config.json 的版本：['rev' => 遞增的整數, 'time' => 遞增當時的 Unix 秒]。 */
    public const REV_OPTION = 'ys_cache_guard_rev';
    /**
     * 上次成功寫入的 config.json：['rev', 'mtime', 'hash'（整個檔案的 sha256）, 'auto'（一小時內成功的自動改寫時間）,
     * 'blocked'（最近一次自動改寫被上限擋下的時間，最多每 5 分鐘更新）]。
     */
    public const STATE_OPTION = 'ys_cache_guard_state';
    /** 來源雜湊的金鑰：64 個小寫十六進位字元。 */
    public const SECRET_OPTION = 'ys_cache_guard_secret';
    /** 執行期收集的值（collect()）：drop-in 自己算不出來、又不能隨請求改變的值。 */
    public const RUNTIME_OPTION = 'ys_cache_guard_runtime';
    /** 學到的內部排程來源：['<IP>' => 最近一次看到的 Unix 秒]（由每小時彙總寫入）。 */
    public const LEARNED_OPTION = 'ys_cache_guard_learned';
    /** 每日統計（由每小時彙總寫入）。 */
    public const STATS_OPTION = 'ys_cache_guard_stats';
    public const HOURLY_HOOK = 'ys_cache_guard_hourly';
    public const CONFIG_VERSION = 1;
    public const CONFIG_FILE = 'config.json';
    public const OFF_FILE = 'guard.off';
    public const PURGE_FILE = 'purges.tsv';
    /** 讀取器失敗標記：放在快取儲存區（YSCacheStorage::directory()），不在防護資料夾。 */
    public const READER_ERROR_FILE = 'early-reader-error.json';
    public const MAX_CONFIG_BYTES = 8192;
    /** 一小時內成功的自動改寫（auto、repair）上限。 */
    public const AUTO_WRITES_PER_HOUR = 6;
    /** writeConfig() 的來源：admin、cli 不受上限限制；auto（rev 改變）、repair（檔案缺少或內容不符）計入上限。 */
    private const SOURCES = [ 'admin', 'cli', 'auto', 'repair' ];
    /** paths 的種類。 */
    private const KINDS = [ 'cart', 'checkout', 'thankyou', 'account', 'shop', 'product', 'category', 'tag' ];
    private const SALT_PROBE = 'ys-cache-guard-salt-probe|v1';
    private const MIN_WORKERS = 2;
    private const MAX_WORKERS = 256;
    /** W 已知時池大小是 W 加這個數；W 未知時池大小是 UNKNOWN_SLOTS。 */
    private const SLOT_MARGIN = 4;
    private const UNKNOWN_SLOTS = 32;
    /** 手動的內部排程來源最多 4 個，學到的再取最近看到的 4 個。 */
    private const MAX_CRON_SOURCES = 4;
    /** cf_ranges、tele_routes、tele_actions 各自的上限。 */
    private const MAX_LIST = 16;
    private const MAX_ROUTE_LENGTH = 96;
    private const MAX_PATHS = 12;
    /** 路徑前綴與端點名稱解碼後的長度上限（UTF-8 bytes）：寫進 config.json 時非 ASCII 字元最多膨脹成三倍。 */
    private const MAX_PREFIX_BYTES = 64;
    private const PURGE_LOG_BYTES = 1048576;
    /** 同一範圍的清除在這段時間（秒）內只記一次：巢狀的呼叫（invalidateSite() → YSCacheSettingsRepo::invalidate() → invalidate()）。 */
    private const PURGE_COLLAPSE = 1.0;
    private const READER_ERROR_AGE = 86400;
    /** 改寫上限的提示紀錄（state 的 blocked）最多每隔這麼多秒更新一次。 */
    private const BLOCKED_REFRESH = 300;
    /** 測試用：取代 DIRECTORY_SEPARATOR（'/' 時檢查權限位元；'\\' 是 Windows，rename 失敗時退避重試）。 */
    private static ?string $separator = null;
    /** 測試用：取代 fpm_get_status()。 */
    private static ?\Closure $fpm = null;
    /** 這個請求最近一次由選項觸發的清除（setTrigger()）：記在它之後的第一筆全站清除。 */
    private static string $trigger = '';
    /** 這個請求記過的清除範圍與時間（microtime）。 */
    private static array $noted = [];

    public static function register(): void {
        // 讀取器失敗的提示與防護無關，所有網站都有。
        add_action( 'admin_notices', [ self::class, 'notices' ] );
        if ( self::disabled() ) {
            return;
        }
        add_action( 'init', [ self::class, 'ensure' ], 1, 0 );
    }

    /** wp-config.php 把 YS_CACHE_GUARD 定義為 false：防護完全關閉。 */
    public static function disabled(): bool {
        return defined( 'YS_CACHE_GUARD' ) && ! YS_CACHE_GUARD;
    }

    /** 管理員設定。只讀自動載入的原值：從沒儲存過的網站不多一次查詢，也不經過篩選器。 */
    public static function settings(): array {
        return self::sanitize( self::storedSettings() ?? [] );
    }

    /**
     * 儲存管理員設定。$source 是 admin（有 manage_options 的網頁請求）或 cli（命令列）；自動來源不能改設定，所以只有管理員與命令列
     * 能開啟觀察。值有變才寫入並遞增 rev：關閉時刪除 config.json（不建立資料夾），開啟時重新收集執行期的值並立即寫入。
     * 寫入失敗（例如命令列碰不到資料夾）時設定照樣存下，交給下一個網頁請求的 ensure()。
     */
    public static function saveSettings( array $input, string $source ): bool {
        if ( self::disabled() || ! self::allowed( $source ) ) {
            return false;
        }
        try {
            $before = self::settings();
            $next = self::sanitize( array_replace( $before, $input ) );
            if ( $next === $before ) {
                return true;
            }
            update_option( self::OPTION, $next, true );
            self::bumpRev();
            if ( $next['mode'] !== 'observe' ) {
                self::removeConfig();
                return true;
            }
            self::collect();
            self::writeConfig( $source );
            return true;
        } catch ( \Throwable $error ) {
            return false;
        }
    }

    /** 來源雜湊的金鑰；還沒有（或存的值不合格）時產生一把新的。 */
    public static function secret(): string {
        $secret = self::storedSecret();
        if ( $secret !== '' ) {
            return $secret;
        }
        $secret = bin2hex( random_bytes( 32 ) );
        update_option( self::SECRET_OPTION, $secret, false );
        return $secret;
    }

    /** 換一把新的金鑰；觀察開啟時立即寫入 config.json（管理員或命令列的寫入，不受上限限制）。 */
    public static function resetSecret(): void {
        if ( self::disabled() ) {
            return;
        }
        update_option( self::SECRET_OPTION, bin2hex( random_bytes( 32 ) ), false );
        if ( self::settings()['mode'] === 'observe' ) {
            self::bumpRev();
            self::writeConfig( YSCacheStorage::commandLine() ? 'cli' : 'admin' );
        }
    }

    /**
     * 防護資料夾：快取儲存區旁的「<儲存區名稱>-guard」（不在儲存區裡面，清除全站時刪不到）。$create 為 true 時在網頁請求建立
     * （0700）；命令列一律不建立。檢查與 YSCacheStorage::directory() 相同：不可以是 symlink、要可寫、POSIX 上群組與其他人沒有任何權限、
     * 有 posix 擴充時擁有者要是這個程序的使用者。不能用時回傳空字串。
     */
    public static function directory( bool $create = false ): string {
        $path = self::path();
        if ( $path === '' ) {
            return '';
        }
        clearstatcache( true, $path );
        if ( ! is_dir( $path ) && ! is_link( $path ) ) {
            if ( ! $create || YSCacheStorage::commandLine() || file_exists( $path ) ) {
                return '';
            }
            if ( ! @mkdir( $path, 0700 ) && ! is_dir( $path ) ) {
                return '';
            }
        }
        return self::usable( $path ) ? $path : '';
    }

    /**
     * config.json 的內容：選項的純函式（ys_cache_guard、ys_cache_guard_runtime、ys_cache_guard_learned、ys_cache_guard_secret，
     * 加上 ys_cache_guard_rev 的 rev 與時間）。不經過篩選器、home_url()、get_locale()、請求的主機或任何隨請求改變的值，
     * 同樣的選項寫出逐位元組相同的檔案（多台主機各自的 config.json 也相同）。檔案的寫法見 configBytes()。
     *
     * 結構（v 1，鍵依下列順序；讀取端（drop-in 第 1a 階段）缺少的鍵用預設值，型別不對或超過上限時整份不作用，認不得的鍵略過）：
     * - v：int，1。不是 1 時整份不作用。
     * - rev：int ≥ 0，預設 0。ys_cache_guard_rev 的 rev：設定、執行期的值、主設定或 drop-in 改變時遞增。
     * - written：int（Unix 秒），預設 0。rev 遞增的時間（不是寫檔的時間，所以內容逐位元組相同）。
     * - mode：string，'observe' 或 'off'，預設 'off'。ys_cache_guard 的 mode（寫出的檔案一定是 observe；關閉時刪除檔案）。
     * - workers：int 0–256，預設 0（W 未知）。手動值（ys_cache_guard 的 workers，2–256）、FPM 回報的 w_fpm、drop-in 看到的 w_seen
     *   （ys_cache_guard_runtime）三者取最大，上限 256。
     * - workers_src：string，''、'manual'、'fpm' 或 'seen'，預設 ''。決定 workers 的來源；同值時依 manual、fpm、seen 的順序；W 未知時是 ''。
     * - slots：int，workers 已知時是 workers + 4（最多 260），未知時 32，預設 32。g 池的槽位數。
     * - secret：string，64 個小寫十六進位字元，預設 ''（不計算來源雜湊）。ys_cache_guard_secret（寫入前一定先建立）。
     * - salt_fp：string，64 個小寫十六進位字元或 ''，預設 ''。hash_hmac( 'sha256', 'ys-cache-guard-salt-probe|v1', wp_salt( 'auth' ) )：
     *   drop-in 以 wp-config.php 的常數算出同樣的值，相同才表示它的鹽與 WordPress 一致。
     * - woo_cookie：string，1–128 個 cookie 名稱字元（RFC 6265 token）或 ''，預設 ''。WooCommerce 實際用的 session cookie 名稱
     *   （woocommerce_cookie 篩選器，預設 wp_woocommerce_session_<COOKIEHASH>），沒有 WooCommerce 時是 ''。
     * - woo_handler：string，[A-Za-z0-9_\\] 1–100 個字元或 ''，預設 ''。woocommerce_session_handler 篩選器（預設 WC_Session_Handler）。
     * - login_cookie：string，同 woo_cookie 的格式，預設 ''。LOGGED_IN_COOKIE。
     * - locale：string，[A-Za-z0-9_] 2–20 個字元或 ''，預設 ''。已存的 WPLANG（選項不存在時用 WPLANG 常數；空值是 en_US）。
     * - paths：list，每項 [ 種類, 前綴 ]，最多 12 項，預設 []。種類是 cart、checkout、thankyou、account、shop、product、category、tag；
     *   前綴是網站路徑與語言前綴之後的路徑：解碼後的 UTF-8、ASCII 小寫、不以 / 開頭、以 / 結尾、沒有空的路徑段，不含空白、控制字元
     *   與 " # % ? \，最多 64 bytes。依長度（bytes）由長到短、同長依字串排序，讀取端取第一個符合的前綴。來源：WooCommerce 的購物車、
     *   結帳、我的帳號、商店頁與 YS CART 的購物車、結帳、付款完成、會員頁（已存的頁面 ID 加 post_name 鏈），以及 woocommerce_permalinks
     *   的商品、分類、標籤基底原值（空值用 product、product-category、product-tag，%product_cat% 之後不算）；前綴重複時先收集的優先。
     * - endpoints：object { order_received, order_pay }，各是一個路徑段（格式同前綴但不含 /），預設 'order-received'、'order-pay'。
     *   woocommerce_checkout_order_received_endpoint、woocommerce_checkout_pay_endpoint 的原值。
     * - cron_sources：list<string>，標準寫法的 IP（IPv4 對應的 IPv6 寫成 IPv4），排序，最多 8 個，預設 []。ys_cache_guard 的
     *   cron_sources（最多 4 個）加上 ys_cache_guard_learned 最近看到的 4 個（同時間依 IP 排序）。
     * - cf_ranges：list<string>，標準寫法的 CIDR（IPv4 前綴 8–32、IPv6 16–128），排序，最多 16 個，預設 []。另外信任的 Cloudflare 範圍。
     * - tele_routes：list<string>，小寫的 REST 路由（[a-z0-9_-]+ 加一段以上的 /[a-z0-9_.-]+，不含 /wp-json/），最多 96 字元，排序，
     *   最多 16 條，預設 []。
     * - tele_actions：list<string>，admin-ajax 的 action（[A-Za-z0-9_-] 1–64 字元），排序，最多 16 個，預設 []。
     * - hash：string，64 個小寫十六進位字元：去掉 hash 成員之後的內容的 sha256。不符時整份不作用。
     * 語言前綴與網站路徑不在這裡：drop-in 端用它本來就有的 $config（home_path、languages、language_slugs）去掉。
     * 所有欄位都填到上限時約 7.6 KB，不超過 MAX_CONFIG_BYTES（8192）。
     */
    public static function configPayload(): array {
        $settings = self::settings();
        $runtime = self::runtime();
        $rev = self::rev();
        $workers = min( self::MAX_WORKERS, max( $settings['workers'], $runtime['w_fpm'], $runtime['w_seen'] ) );
        $source = '';
        if ( $workers > 0 ) {
            $source = $workers === $settings['workers'] ? 'manual' : ( $workers === $runtime['w_fpm'] ? 'fpm' : 'seen' );
        }
        $sources = array_values( array_unique( array_merge( $settings['cron_sources'], self::learned() ) ) );
        sort( $sources, SORT_STRING );
        return [
            'v'            => self::CONFIG_VERSION,
            'rev'          => $rev['rev'],
            'written'      => $rev['time'],
            'mode'         => $settings['mode'],
            'workers'      => $workers,
            'workers_src'  => $source,
            'slots'        => $workers > 0 ? $workers + self::SLOT_MARGIN : self::UNKNOWN_SLOTS,
            'secret'       => self::storedSecret(),
            'salt_fp'      => $runtime['salt_fp'],
            'woo_cookie'   => $runtime['woo_cookie'],
            'woo_handler'  => $runtime['woo_handler'],
            'login_cookie' => $runtime['login_cookie'],
            'locale'       => $runtime['locale'],
            'paths'        => $runtime['paths'],
            'endpoints'    => $runtime['endpoints'],
            'cron_sources' => $sources,
            'cf_ranges'    => $settings['cf_ranges'],
            'tele_routes'  => $settings['tele_routes'],
            'tele_actions' => $settings['tele_actions'],
        ];
    }

    /**
     * 寫入 config.json：一行可列印的 ASCII（非 ASCII 字元以 \uXXXX 跳脫，斜線不跳脫），結尾是 ,"hash":"<sha256>"}，沒有換行。
     * 讀取端驗證：檔案不超過 8192 bytes；以 ~,"hash":"([0-9a-f]{64})"\}\z~ 取出 hash，把這一段換成 } 之後的 sha256 要相同。
     * 先寫同一個資料夾裡的暫存檔（0600）再改名；Windows 上改名失敗時間隔 1–5 毫秒重試 3 次（被讀取中的檔案改名會失敗）。
     * $source 是 admin、cli、auto 或 repair：auto 與 repair 一小時內最多成功 6 次（失敗與重試不算），超過時不寫，沿用最後一份並提示；
     * admin 與 cli 永遠允許、不計入。觀察關閉時不寫。
     */
    public static function writeConfig( string $source ): bool {
        if ( self::disabled() || ! in_array( $source, self::SOURCES, true ) ) {
            return false;
        }
        try {
            if ( self::settings()['mode'] !== 'observe' ) {
                return false;
            }
            $now = time();
            $state = self::state();
            $recent = self::recent( $state['auto'], $now );
            $counted = $source === 'auto' || $source === 'repair';
            if ( $counted && count( $recent ) >= self::AUTO_WRITES_PER_HOUR ) {
                self::noteCapped( $state, $now );
                return false;
            }
            $directory = self::directory( true );
            if ( $directory === '' ) {
                return false;
            }
            self::secret();
            $payload = self::configPayload();
            $bytes = self::configBytes( $payload );
            $file = $directory . '/' . self::CONFIG_FILE;
            if ( $bytes === '' || strlen( $bytes ) > self::MAX_CONFIG_BYTES || ! self::replace( $directory, $file, $bytes ) ) {
                return false;
            }
            clearstatcache( true, $file );
            $state['rev'] = $payload['rev'];
            $state['mtime'] = (int) @filemtime( $file );
            $state['hash'] = hash( 'sha256', $bytes );
            $state['auto'] = $counted ? array_merge( $recent, [ $now ] ) : $recent;
            self::saveState( $state );
            return true;
        } catch ( \Throwable $error ) {
            return false;
        }
    }

    /**
     * init 優先序 1，只在網頁請求：觀察開啟時確認 config.json 是目前這一版，不一致才重寫（rev 改變是 auto，先重新收集執行期的值；
     * 檔案缺少或內容不符是 repair）。只有修改時間不同、內容正確時不寫任何東西（多台主機共用資料庫時各自的檔案修改時間不同）。
     * 觀察關閉時刪除 config.json，不再寫回。永遠不碰 guard.off。從沒儲存過防護設定的網站直接返回，不多任何查詢。
     */
    public static function ensure(): void {
        if ( self::disabled() || YSCacheStorage::commandLine() ) {
            return;
        }
        try {
            $stored = self::storedSettings();
            if ( $stored === null ) {
                return;
            }
            if ( self::sanitize( $stored )['mode'] !== 'observe' ) {
                self::removeConfig();
                return;
            }
            $directory = self::directory( true );
            if ( $directory === '' ) {
                return;
            }
            self::prime();
            $rev = self::rev()['rev'];
            $state = self::state();
            $file = $directory . '/' . self::CONFIG_FILE;
            clearstatcache( true, $file );
            $mtime = ! is_link( $file ) && is_file( $file ) ? (int) @filemtime( $file ) : 0;
            if ( $mtime > 0 && $state['rev'] === $rev && $state['mtime'] === $mtime ) {
                return;
            }
            $source = $state['rev'] === $rev ? 'repair' : 'auto';
            if ( $source === 'auto' ) {
                if ( count( self::recent( $state['auto'], time() ) ) >= self::AUTO_WRITES_PER_HOUR ) {
                    self::noteCapped( $state, time() );
                    return;
                }
                self::collect();
            }
            self::secret();
            $payload = self::configPayload();
            $bytes = self::configBytes( $payload );
            if ( $bytes !== '' && $mtime > 0 && (string) @file_get_contents( $file, false, null, 0, self::MAX_CONFIG_BYTES + 1 ) === $bytes ) {
                // 內容已經是這一版（另一台主機寫的，或只有修改時間變了）：rev 或內容與紀錄不同時才記下。
                $hash = hash( 'sha256', $bytes );
                if ( $state['rev'] !== $payload['rev'] || $state['hash'] !== $hash ) {
                    $state['rev'] = $payload['rev'];
                    $state['mtime'] = $mtime;
                    $state['hash'] = $hash;
                    self::saveState( $state );
                }
                return;
            }
            self::writeConfig( $source );
        } catch ( \Throwable $error ) {
        }
    }

    /** 主設定儲存、drop-in 改寫之後：只遞增 rev（觀察開啟時），config.json 由下一個網頁請求的 ensure() 重寫。 */
    public static function touch(): void {
        if ( self::disabled() ) {
            return;
        }
        try {
            if ( self::settings()['mode'] === 'observe' ) {
                self::bumpRev();
            }
        } catch ( \Throwable $error ) {
        }
    }

    /**
     * 立即停用（設定頁或命令列，3.8 節）：選項改成關閉，寫入空的 guard.off 並刪除 config.json，不受改寫上限限制。
     * 命令列不是資料夾擁有者（例如 root）時只改選項、回傳 false，由下一個網頁請求的 ensure() 刪除 config.json。
     */
    public static function rescueOff( string $source ): bool {
        if ( self::disabled() || ! self::allowed( $source ) ) {
            return false;
        }
        try {
            $settings = self::settings();
            if ( $settings['mode'] !== 'off' ) {
                update_option( self::OPTION, array_replace( $settings, [ 'mode' => 'off' ] ), true );
                self::bumpRev();
            }
            $directory = self::directory( ! YSCacheStorage::commandLine() );
            if ( $directory === '' ) {
                return false;
            }
            $off = $directory . '/' . self::OFF_FILE;
            if ( is_link( $off ) ) {
                @unlink( $off );
            }
            if ( ! is_file( $off ) ) {
                if ( @file_put_contents( $off, '' ) !== 0 ) {
                    return false;
                }
                @chmod( $off, 0600 );
            }
            $config = $directory . '/' . self::CONFIG_FILE;
            if ( is_file( $config ) || is_link( $config ) ) {
                @unlink( $config );
            }
            clearstatcache( true, $config );
            return ! file_exists( $config ) && ! is_link( $config );
        } catch ( \Throwable $error ) {
            return false;
        }
    }

    /** 重新開啟（管理員或命令列）：刪除 guard.off 後開啟觀察。標記刪不掉（命令列不是資料夾擁有者）時不改任何東西。 */
    public static function rescueOn(): bool {
        $source = YSCacheStorage::commandLine() ? 'cli' : 'admin';
        if ( self::disabled() || ! self::allowed( $source ) ) {
            return false;
        }
        try {
            $path = self::path();
            $off = $path === '' ? '' : $path . '/' . self::OFF_FILE;
            if ( $off !== '' && ( is_file( $off ) || is_link( $off ) ) && ( self::directory( $source === 'admin' ) === '' || ! @unlink( $off ) ) ) {
                return false;
            }
            return self::saveSettings( [ 'mode' => 'observe' ], $source );
        } catch ( \Throwable $error ) {
            return false;
        }
    }

    /**
     * 執行期的值（觀察開啟時；啟用、儲存設定與 rev 改變後的自動改寫前各收集一次）：WooCommerce 的 session cookie 名稱與 handler、
     * 登入 cookie 名稱、鹽指紋、網站語言、商店頁的路徑前綴、付款完成與付款頁的端點名稱，以及 FPM 回報的工作程序上限 W_fpm。
     * 只取已存的資料（未經篩選的外掛清單、頁面 ID 與 post_name 鏈、固定網址與端點的原值）；WooCommerce 的 cookie 與 handler
     * 取它自己也用的篩選器結果。值有變才寫入 ys_cache_guard_runtime 並遞增 rev（下一次改寫算自動來源，受上限限制）。
     */
    public static function collect(): array {
        $current = self::runtime();
        if ( self::disabled() || self::settings()['mode'] !== 'observe' ) {
            return $current;
        }
        $woo = YSCacheEarly::pluginListed( '~(?:\A|/)woocommerce\.php\z~' );
        $cookie = $woo && defined( 'COOKIEHASH' ) && function_exists( 'apply_filters' ) ? apply_filters( 'woocommerce_cookie', 'wp_woocommerce_session_' . COOKIEHASH ) : '';
        $handler = $woo && function_exists( 'apply_filters' ) ? apply_filters( 'woocommerce_session_handler', 'WC_Session_Handler' ) : '';
        $next = self::cleanRuntime( [
            'woo_cookie'   => is_string( $cookie ) ? $cookie : '',
            'woo_handler'  => is_string( $handler ) ? $handler : '',
            'login_cookie' => defined( 'LOGGED_IN_COOKIE' ) && is_string( LOGGED_IN_COOKIE ) ? LOGGED_IN_COOKIE : '',
            'salt_fp'      => function_exists( 'wp_salt' ) ? hash_hmac( 'sha256', self::SALT_PROBE, (string) wp_salt( 'auth' ) ) : '',
            'locale'       => self::locale(),
            'paths'        => self::collectPaths( $woo, YSCacheEarly::ysCartActive() ),
            'endpoints'    => [
                'order_received' => self::lower( trim( (string) self::scalarOption( 'woocommerce_checkout_order_received_endpoint' ) ) ),
                'order_pay'      => self::lower( trim( (string) self::scalarOption( 'woocommerce_checkout_pay_endpoint' ) ) ),
            ],
        ] + self::workers( $current, self::fpmStatus(), self::settings()['workers'] ) );
        if ( $next !== $current ) {
            update_option( self::RUNTIME_OPTION, $next, false );
            self::bumpRev();
        }
        return $next;
    }

    /** fpm_get_status() 的結果，鍵改成小寫、空白改成連字號（不同 PHP 版本的寫法不同），不含 procs；不是 FPM 或失敗時是 null。 */
    public static function fpmStatus(): ?array {
        if ( self::$fpm !== null ) {
            $status = ( self::$fpm )();
        } else {
            $status = function_exists( 'fpm_get_status' ) ? @fpm_get_status() : false;
        }
        if ( ! is_array( $status ) ) {
            return null;
        }
        $normal = [];
        foreach ( $status as $key => $value ) {
            if ( is_string( $key ) && $key !== 'procs' ) {
                $normal[ str_replace( ' ', '-', self::lower( $key ) ) ] = $value;
            }
        }
        return $normal;
    }

    /** 由選項觸發的清除：記下選項名稱，作為下一筆全站清除的觸發來源，並開始新的一筆（之後同一範圍的清除不再合併）。 */
    public static function setTrigger( string $trigger ): void {
        self::$trigger = $trigger;
        self::$noted = [];
    }

    /**
     * 清除紀錄：在防護資料夾的 purges.tsv 加一行「Unix 毫秒、範圍、觸發來源、掛勾、使用者 ID、是否命令列（1 或 0）」，以 tab 分隔。
     * 範圍是 site 或路徑（去掉控制字元與空白，最多 200 bytes）；觸發來源是 setTrigger() 的選項名稱（只用在它之後的第一筆全站清除）、
     * 呼叫端給的名稱（settings、dropin、reattach）或 -；掛勾是 current_filter()；使用者在 WordPress 決定登入者之後才記，之前是 0。
     * 同一範圍 1 秒內（setTrigger() 之後重新計算）只記一次，巢狀的清除只寫一行。檔案達到 1 MB 時改名成 purges.tsv.1。
     * 觀察關閉、資料夾不存在或檢查不過（不建立）、紀錄檔是 symlink 時不寫；任何錯誤都不往外丟。
     */
    public static function notePurge( string $scope, string $trigger = '' ): void {
        if ( self::disabled() ) {
            return;
        }
        try {
            if ( self::settings()['mode'] !== 'observe' ) {
                return;
            }
            $scope = substr( (string) preg_replace( '~[\x00-\x20\x7f]+~', '', $scope ), 0, 200 );
            $scope = $scope === '' ? '-' : $scope;
            $now = microtime( true );
            if ( isset( self::$noted[ $scope ] ) && $now - self::$noted[ $scope ] < self::PURGE_COLLAPSE ) {
                return;
            }
            self::$noted[ $scope ] = $now;
            if ( $scope === 'site' && self::$trigger !== '' ) {
                $trigger = self::$trigger;
                self::$trigger = '';
            }
            $directory = self::directory();
            if ( $directory === '' ) {
                return;
            }
            $hook = function_exists( 'current_filter' ) ? current_filter() : '';
            $user = function_exists( 'did_action' ) && did_action( 'set_current_user' ) && function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
            $line = (int) floor( $now * 1000 ) . "\t" . $scope . "\t" . self::field( $trigger ) . "\t" . self::field( is_string( $hook ) ? $hook : '' )
                . "\t" . $user . "\t" . ( YSCacheStorage::commandLine() ? '1' : '0' ) . "\n";
            $file = $directory . '/' . self::PURGE_FILE;
            clearstatcache( true, $file );
            if ( is_link( $file ) ) {
                return;
            }
            $size = @filesize( $file );
            if ( is_int( $size ) && $size >= self::PURGE_LOG_BYTES ) {
                @rename( $file, $file . '.1' );
            }
            $created = ! is_file( $file );
            if ( @file_put_contents( $file, $line, FILE_APPEND | LOCK_EX ) !== false && $created ) {
                @chmod( $file, 0600 );
            }
        } catch ( \Throwable $error ) {
        }
    }

    /**
     * 讀取器失敗標記（drop-in 寫在快取儲存區的 early-reader-error.json）：24 小時內、比目前的 drop-in 新，而且 drop-in 是 YS CACHE 的
     * 才算數（外掛更新改寫 drop-in 之後，舊的失敗就過去了）。內容讀不懂時仍算失敗，只是沒有細節。沒有時回傳 null。
     *
     * @return array{t:int,class:string,message:string,file:string,line:int,php:string}|null
     */
    public static function readerError(): ?array {
        try {
            $early = YSCacheEarly::directory();
            if ( $early === '' ) {
                return null;
            }
            $file = dirname( $early ) . '/' . self::READER_ERROR_FILE;
            clearstatcache( true, $file );
            if ( is_link( $file ) || ! is_file( $file ) || ! YSCacheEarly::owned() ) {
                return null;
            }
            $raw = @file_get_contents( $file, false, null, 0, 4096 );
            $record = is_string( $raw ) ? json_decode( $raw, true ) : null;
            $record = is_array( $record ) ? $record : [];
            $time = is_int( $record['t'] ?? null ) ? $record['t'] : (int) @filemtime( $file );
            $dropin = (int) @filemtime( WP_CONTENT_DIR . '/advanced-cache.php' );
            if ( $time <= time() - self::READER_ERROR_AGE || $time < $dropin ) {
                return null;
            }
            $text = static fn ( $value ): string => is_string( $value ) && strlen( $value ) <= 1200 ? $value : '';
            return [
                't'       => $time,
                'class'   => $text( $record['class'] ?? '' ),
                'message' => $text( $record['message'] ?? '' ),
                'file'    => $text( $record['file'] ?? '' ),
                'line'    => is_int( $record['line'] ?? null ) ? $record['line'] : 0,
                'php'     => $text( $record['php'] ?? '' ),
            ];
        } catch ( \Throwable $error ) {
            return null;
        }
    }

    /**
     * 後台提示（只給管理員；設定頁以外附上設定頁的連結）：讀取器載入失敗（所有網站都有，附錯誤類別、訊息、檔案、行號與 PHP 版本），
     * 以及 config.json 的自動改寫一小時超過上限（觀察開啟時）。
     */
    public static function notices(): void {
        try {
            if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
                return;
            }
            $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
            $link = is_object( $screen ) && ( $screen->id ?? '' ) === 'toplevel_page_ys-cache' ? '' : sprintf( '<a href="%1$s">%2$s</a>',
                esc_url( admin_url( 'admin.php?page=ys-cache' ) ), esc_html__( 'Open YS CACHE settings', 'ys-cache' ) );
            $error = self::readerError();
            if ( $error !== null ) {
                $sentences = [ esc_html__( 'The early cache reader failed to load, so WordPress is generating every page.', 'ys-cache' ) ];
                if ( $error['class'] !== '' ) {
                    $sentences[] = esc_html( sprintf(
                        /* translators: 1: PHP error class and message, 2: file name, 3: line number, 4: PHP version. */
                        __( 'Error: %1$s (%2$s line %3$d, PHP %4$s).', 'ys-cache' ),
                        $error['message'] !== '' ? $error['class'] . ': ' . $error['message'] : $error['class'],
                        $error['file'],
                        $error['line'],
                        $error['php']
                    ) );
                }
                self::printNotice( 'notice-error', $sentences, $link );
            }
            if ( ! self::disabled() && self::settings()['mode'] === 'observe' && self::state()['blocked'] > time() - 3600 ) {
                self::printNotice( 'notice-warning', [ esc_html( sprintf(
                    /* translators: %d: how many automatic rewrites are allowed in an hour. */
                    __( 'The DoS protection settings file was rewritten automatically more than %d times in an hour, so automatic rewrites have stopped and the last file stays in use.', 'ys-cache' ),
                    self::AUTO_WRITES_PER_HOUR
                ) ) ], $link );
            }
        } catch ( \Throwable $error ) {
        }
    }

    /**
     * 停用外掛（4.2 節）：取消每小時排程、刪除防護資料夾、刪除 ys_cache_guard_runtime 與 ys_cache_guard_stats；保留管理員設定與金鑰。
     * 命令列不是資料夾擁有者時刪不到資料夾（drop-in 也已卸下，不會再讀它）。
     */
    public static function deactivate(): void {
        try {
            if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
                wp_clear_scheduled_hook( self::HOURLY_HOOK );
            }
            $directory = self::directory();
            if ( $directory !== '' ) {
                self::removeTree( $directory, 3 );
            }
            if ( function_exists( 'delete_option' ) ) {
                delete_option( self::RUNTIME_OPTION );
                delete_option( self::STATS_OPTION );
            }
        } catch ( \Throwable $error ) {
        }
    }

    /** 防護資料夾的路徑（不檢查、不建立）；快取儲存區不能用時是空字串。 */
    private static function path(): string {
        $early = YSCacheEarly::directory();
        return $early === '' ? '' : dirname( $early, 2 ) . '/' . basename( dirname( $early ) ) . '-guard';
    }

    private static function usable( string $path ): bool {
        clearstatcache( true, $path );
        if ( is_link( $path ) || ! is_dir( $path ) || ! is_writable( $path ) ) {
            return false;
        }
        $perms = fileperms( $path );
        if ( $perms === false || ( self::posix() && ( $perms & 0077 ) !== 0 ) ) {
            return false;
        }
        return ! function_exists( 'posix_geteuid' ) || fileowner( $path ) === posix_geteuid();
    }

    /** 權限位元有意義的系統（Windows 一律回報 0777）。 */
    private static function posix(): bool {
        return ( self::$separator ?? DIRECTORY_SEPARATOR ) === '/';
    }

    /** 先寫同一個資料夾裡的暫存檔再改名；Windows 上改名失敗時退避重試 3 次。暫存檔一定刪除。 */
    private static function replace( string $directory, string $file, string $bytes ): bool {
        $tmp = @tempnam( $directory, '.config-' );
        if ( ! is_string( $tmp ) || $tmp === '' ) {
            return false;
        }
        try {
            if ( realpath( dirname( $tmp ) ) !== realpath( $directory ) || @file_put_contents( $tmp, $bytes ) !== strlen( $bytes ) ) {
                return false;
            }
            @chmod( $tmp, 0600 );
            $attempts = self::posix() ? 1 : 4;
            for ( $attempt = 1; $attempt <= $attempts; $attempt++ ) {
                if ( @rename( $tmp, $file ) ) {
                    return true;
                }
                if ( $attempt < $attempts ) {
                    usleep( random_int( 1000, 5000 ) );
                }
            }
            return false;
        } finally {
            if ( is_file( $tmp ) ) {
                @unlink( $tmp );
            }
        }
    }

    /** config.json 的位元組（見 writeConfig()）；編碼失敗時是空字串。 */
    private static function configBytes( array $payload ): string {
        $body = json_encode( $payload, JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $body ) || ! str_ends_with( $body, '}' ) ) {
            return '';
        }
        return substr( $body, 0, -1 ) . ',"hash":"' . hash( 'sha256', $body ) . '"}';
    }

    /** 觀察關閉：刪除 config.json（只在資料夾通過檢查時，不建立資料夾）。 */
    private static function removeConfig(): void {
        $path = self::path();
        $file = $path === '' ? '' : $path . '/' . self::CONFIG_FILE;
        if ( $file !== '' && ( is_file( $file ) || is_link( $file ) ) && self::directory() !== '' ) {
            @unlink( $file );
        }
    }

    /** 誰能改設定：admin 是有 manage_options 的網頁請求，cli 是命令列；自動來源（auto、repair）不能。 */
    private static function allowed( string $source ): bool {
        if ( $source === 'cli' ) {
            return YSCacheStorage::commandLine();
        }
        return $source === 'admin' && ! YSCacheStorage::commandLine() && function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
    }

    /** 自動載入的 ys_cache_guard 原值；從沒儲存過（不在自動載入的選項裡）時是 null。 */
    private static function storedSettings(): ?array {
        $all = function_exists( 'wp_load_alloptions' ) ? wp_load_alloptions() : [];
        if ( ! is_array( $all ) || ! array_key_exists( self::OPTION, $all ) || ! function_exists( 'maybe_unserialize' ) ) {
            return null;
        }
        $value = maybe_unserialize( $all[ self::OPTION ] );
        return is_array( $value ) ? $value : [];
    }

    /**
     * 管理員設定的格式：mode 是 observe 或 off（預設）；workers 是手動的工作程序上限 W（2–256，其他是 0，代表自動偵測）；
     * cron_sources（內部排程來源的 IP，最多 4 個）、cf_ranges（另外信任的 Cloudflare CIDR，最多 16 個）、tele_routes（遙測 REST 路由，
     * 最多 16 條）、tele_actions（遙測 admin-ajax action，最多 16 個）接受陣列，或以空白、換行、逗號分隔的字串；不合格的丟掉，
     * 換成標準寫法後去除重複、排序，再截到上限。
     */
    private static function sanitize( array $input ): array {
        $workers = $input['workers'] ?? 0;
        $workers = is_int( $workers ) || ( is_string( $workers ) && preg_match( '~\A\s*[0-9]{1,6}\s*\z~', $workers ) === 1 ) ? (int) $workers : 0;
        return [
            'mode'         => ( $input['mode'] ?? '' ) === 'observe' ? 'observe' : 'off',
            'workers'      => $workers >= self::MIN_WORKERS && $workers <= self::MAX_WORKERS ? $workers : 0,
            'cron_sources' => self::sortedList( $input['cron_sources'] ?? [], static fn ( string $value ): string => self::canonicalIp( $value ), self::MAX_CRON_SOURCES ),
            'cf_ranges'    => self::sortedList( $input['cf_ranges'] ?? [], static fn ( string $value ): string => self::canonicalRange( $value ), self::MAX_LIST ),
            'tele_routes'  => self::sortedList( $input['tele_routes'] ?? [], static function ( string $value ): string {
                $route = self::lower( trim( $value, '/' ) );
                return strlen( $route ) <= self::MAX_ROUTE_LENGTH && preg_match( '~\A[a-z0-9_-]+(?:/[a-z0-9_.-]+)+\z~', $route ) === 1 ? $route : '';
            }, self::MAX_LIST ),
            'tele_actions' => self::sortedList( $input['tele_actions'] ?? [], static fn ( string $value ): string => preg_match( '~\A[A-Za-z0-9_-]{1,64}\z~', $value ) === 1 ? $value : '', self::MAX_LIST ),
        ];
    }

    /** 清單：陣列或以空白、逗號分隔的字串，每項換成標準寫法（不合格是空字串），去除重複、排序後截到上限。 */
    private static function sortedList( $value, \Closure $canonical, int $limit ): array {
        $items = is_string( $value ) ? preg_split( '~[\s,]+~', $value, -1, PREG_SPLIT_NO_EMPTY ) : $value;
        $list = [];
        foreach ( is_array( $items ) ? array_slice( $items, 0, 256 ) : [] as $item ) {
            $item = is_string( $item ) ? $canonical( trim( $item ) ) : '';
            if ( $item !== '' ) {
                $list[] = $item;
            }
        }
        $list = array_values( array_unique( $list ) );
        sort( $list, SORT_STRING );
        return array_slice( $list, 0, $limit );
    }

    /** IP 的標準寫法（inet_ntop()）；IPv4 對應的 IPv6（::ffff:a.b.c.d）寫成 IPv4，與 REMOTE_ADDR 相同。不合格時是空字串。 */
    private static function canonicalIp( string $value ): string {
        $packed = filter_var( $value, FILTER_VALIDATE_IP ) === false ? false : @inet_pton( $value );
        if ( ! is_string( $packed ) ) {
            return '';
        }
        if ( strlen( $packed ) === 16 && strncmp( $packed, str_repeat( "\0", 10 ) . "\xff\xff", 12 ) === 0 ) {
            $packed = substr( $packed, 12 );
        }
        $ip = @inet_ntop( $packed );
        return is_string( $ip ) ? $ip : '';
    }

    /** CIDR 的標準寫法；前綴 IPv4 要 8–32、IPv6 要 16–128（太寬的範圍等於信任所有人）。不合格時是空字串。 */
    private static function canonicalRange( string $value ): string {
        $parts = explode( '/', $value );
        if ( count( $parts ) !== 2 || preg_match( '~\A[0-9]{1,3}\z~', $parts[1] ) !== 1 || filter_var( $parts[0], FILTER_VALIDATE_IP ) === false ) {
            return '';
        }
        $packed = @inet_pton( $parts[0] );
        $ip = is_string( $packed ) ? @inet_ntop( $packed ) : false;
        $bits = (int) $parts[1];
        if ( ! is_string( $ip ) || $bits > strlen( $packed ) * 8 || $bits < ( strlen( $packed ) === 4 ? 8 : 16 ) ) {
            return '';
        }
        return $ip . '/' . $bits;
    }

    /** 只轉 ASCII 的小寫（PHP 8.2 以前的 strtolower() 依 locale，會改到 UTF-8 的位元組）；drop-in 端用同樣的規則比對。 */
    private static function lower( string $value ): string {
        return strtr( $value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
    }

    /** ys_cache_guard_runtime 的值（cleanRuntime()）。 */
    private static function runtime(): array {
        return self::cleanRuntime( YSCacheEarly::storedOption( self::RUNTIME_OPTION ) );
    }

    /** 執行期的值的格式（見 configPayload() 的說明）：只檢查、不改寫，不合格的欄位換成預設值；paths 去掉重複、截到 12 項後排序。 */
    private static function cleanRuntime( $value ): array {
        $value = is_array( $value ) ? $value : [];
        $text = static fn ( $field, string $pattern ): string => is_string( $field ) && preg_match( $pattern, $field ) === 1 ? $field : '';
        $count = static fn ( $field ): int => is_int( $field ) && $field >= 0 && $field <= self::MAX_WORKERS ? $field : 0;
        $endpoints = is_array( $value['endpoints'] ?? null ) ? $value['endpoints'] : [];
        $cookie = '~\A[A-Za-z0-9!#$%&\'*+.^_`|\~-]{1,128}\z~';
        return [
            'woo_cookie'   => $text( $value['woo_cookie'] ?? '', $cookie ),
            'woo_handler'  => $text( $value['woo_handler'] ?? '', '~\A[A-Za-z0-9_\\\\]{1,100}\z~' ),
            'login_cookie' => $text( $value['login_cookie'] ?? '', $cookie ),
            'salt_fp'      => $text( $value['salt_fp'] ?? '', '~\A[0-9a-f]{64}\z~' ),
            'locale'       => $text( $value['locale'] ?? '', '~\A[A-Za-z0-9_]{2,20}\z~' ),
            'paths'        => self::cleanPaths( $value['paths'] ?? [] ),
            'endpoints'    => [
                'order_received' => self::segment( $endpoints['order_received'] ?? '' ) ? $endpoints['order_received'] : 'order-received',
                'order_pay'      => self::segment( $endpoints['order_pay'] ?? '' ) ? $endpoints['order_pay'] : 'order-pay',
            ],
            'w_fpm'        => $count( $value['w_fpm'] ?? 0 ),
            'fpm_start'    => is_int( $value['fpm_start'] ?? null ) && $value['fpm_start'] >= 0 ? $value['fpm_start'] : 0,
            'w_seen'       => $count( $value['w_seen'] ?? 0 ),
        ];
    }

    private static function cleanPaths( $value ): array {
        $paths = [];
        $seen = [];
        foreach ( is_array( $value ) ? $value : [] as $path ) {
            $kind = is_array( $path ) ? ( $path[0] ?? null ) : null;
            $prefix = is_array( $path ) ? ( $path[1] ?? null ) : null;
            if ( ! in_array( $kind, self::KINDS, true ) || ! is_string( $prefix ) || isset( $seen[ $prefix ] ) || ! self::validPrefix( $prefix ) ) {
                continue;
            }
            $seen[ $prefix ] = true;
            $paths[] = [ $kind, $prefix ];
            if ( count( $paths ) === self::MAX_PATHS ) {
                break;
            }
        }
        usort( $paths, static fn ( array $a, array $b ): int => strlen( $b[1] ) <=> strlen( $a[1] ) ?: strcmp( $a[1], $b[1] ) );
        return $paths;
    }

    /** 路徑前綴：一個以上的非空路徑段，各以 / 結尾；ASCII 小寫、合格的 UTF-8，不含空白、控制字元與 " # % ? \，最多 64 bytes。 */
    private static function validPrefix( string $prefix ): bool {
        return strlen( $prefix ) <= self::MAX_PREFIX_BYTES && preg_match( '~\A(?:[^/\x00-\x20\x7f"#%?\\\\A-Z]+/)+\z~u', $prefix ) === 1;
    }

    /** 端點名稱：一個路徑段（格式同前綴，但不含 /）。 */
    private static function segment( $value ): bool {
        return is_string( $value ) && strlen( $value ) <= self::MAX_PREFIX_BYTES && preg_match( '~\A[^/\x00-\x20\x7f"#%?\\\\A-Z]+\z~u', $value ) === 1;
    }

    /**
     * 商店頁的路徑前綴，依收集的順序（前綴重複時先收集的優先，超過 12 項時後面的不收）：WooCommerce 的購物車、結帳、我的帳號、商店頁，
     * YS CART 的購物車、結帳、付款完成、會員頁，最後是 WooCommerce 的商品、分類、標籤基底。頁面 ID 取已存的原值（多語外掛以篩選器
     * 依語言回傳別的頁面），路徑取資料庫存的 post_name 鏈（YSCacheAliases::storedPageUri()）。
     *
     * @return array<int,array{0:string,1:string}>
     */
    private static function collectPaths( bool $woo, bool $ysCart ): array {
        $pages = [];
        if ( $woo ) {
            array_push( $pages, [ 'cart', 'woocommerce_cart_page_id' ], [ 'checkout', 'woocommerce_checkout_page_id' ], [ 'account', 'woocommerce_myaccount_page_id' ],
                [ 'shop', 'woocommerce_shop_page_id' ] );
        }
        if ( $ysCart ) {
            array_push( $pages, [ 'cart', 'ys_ec_page_cart_id' ], [ 'checkout', 'ys_ec_page_checkout_id' ], [ 'thankyou', 'ys_ec_page_thankyou_id' ],
                [ 'account', 'ys_ec_page_dashboard_id' ] );
        }
        $paths = [];
        foreach ( $pages as [ $kind, $option ] ) {
            $id = YSCacheEarly::storedOption( $option );
            $post = is_scalar( $id ) && (int) $id > 0 && function_exists( 'get_post' ) ? get_post( (int) $id ) : null;
            if ( $post instanceof \WP_Post ) {
                $paths[] = [ $kind, self::prefix( rawurldecode( YSCacheAliases::storedPageUri( $post ) ) ) ];
            }
        }
        if ( $woo ) {
            $bases = YSCacheEarly::storedOption( 'woocommerce_permalinks' );
            $bases = is_array( $bases ) ? $bases : [];
            foreach ( [ 'product' => [ 'product_base', 'product' ], 'category' => [ 'category_base', 'product-category' ], 'tag' => [ 'tag_base', 'product-tag' ] ]
                as $kind => [ $key, $default ] ) {
                $base = $bases[ $key ] ?? '';
                $paths[] = [ $kind, self::basePrefix( is_string( $base ) && trim( $base, " /\t\n\r\0\x0B" ) !== '' ? $base : $default ) ];
            }
        }
        return $paths;
    }

    /**
     * 固定網址基底的前綴：%product_cat% 與其他 % 之後的部分不算（只留完整的路徑段），解碼後轉成小寫。
     * 例如 /shop/%product_cat%/ 是 shop/，/%E5%95%86%E5%93%81 是 商品/。
     */
    private static function basePrefix( string $base ): string {
        $cut = stripos( $base, '%product_cat%' );
        $decoded = rawurldecode( $cut === false ? $base : substr( $base, 0, $cut ) );
        $percent = strpos( $decoded, '%' );
        if ( $percent !== false ) {
            $decoded = substr( $decoded, 0, $percent );
        }
        if ( ( $cut !== false || $percent !== false ) && ! str_ends_with( $decoded, '/' ) ) {
            $decoded = substr( $decoded, 0, (int) strrpos( $decoded, '/' ) );
        }
        return self::prefix( $decoded );
    }

    /** 路徑寫成前綴：小寫，去掉頭尾的 /，再加上結尾的 /；空路徑是空字串（cleanPaths() 丟掉）。 */
    private static function prefix( string $path ): string {
        $path = trim( self::lower( $path ), '/' );
        return $path === '' ? '' : $path . '/';
    }

    /** 已存的選項原值，只接受純量（其他是空字串）。 */
    private static function scalarOption( string $name ): string {
        $value = YSCacheEarly::storedOption( $name );
        return is_scalar( $value ) ? (string) $value : '';
    }

    /** 網站語言：已存的 WPLANG（選項不存在時用 WPLANG 常數），空值是 en_US（與 get_locale() 相同，但不經過篩選器）。 */
    private static function locale(): string {
        $locale = YSCacheEarly::storedOption( 'WPLANG' );
        if ( $locale === null && defined( 'WPLANG' ) ) {
            $locale = constant( 'WPLANG' );
        }
        return is_string( $locale ) && $locale !== '' ? $locale : 'en_US';
    }

    /**
     * W 的偵測（3.5 節）：static 池取 total processes；碰過上限（max children reached > 0）時 max active processes 就是上限；
     * W 已知時 total processes 比它大也取。FPM 重新啟動（start time 改變）時 W_fpm 與 W_seen 歸零重新偵測。上限 256。
     * 沒有 FPM 狀態時不變。
     */
    private static function workers( array $runtime, ?array $status, int $manual ): array {
        $fpm = $runtime['w_fpm'];
        $start = $runtime['fpm_start'];
        $seen = $runtime['w_seen'];
        if ( $status !== null ) {
            $restart = is_numeric( $status['start-time'] ?? null ) ? (int) $status['start-time'] : 0;
            if ( $restart > 0 && $restart !== $start ) {
                if ( $start > 0 ) {
                    $fpm = 0;
                    $seen = 0;
                }
                $start = $restart;
            }
            $total = is_numeric( $status['total-processes'] ?? null ) ? (int) $status['total-processes'] : 0;
            $active = is_numeric( $status['max-active-processes'] ?? null ) ? (int) $status['max-active-processes'] : 0;
            $reached = is_numeric( $status['max-children-reached'] ?? null ) ? (int) $status['max-children-reached'] : 0;
            if ( self::lower( (string) ( $status['process-manager'] ?? '' ) ) === 'static' && $total > 0 ) {
                $fpm = $total;
            } elseif ( $reached > 0 && $active > 0 ) {
                $fpm = max( $fpm, $active );
            }
            $known = max( $manual, $fpm, $seen );
            if ( $known > 0 && $total > $known ) {
                $fpm = $total;
            }
            $fpm = min( self::MAX_WORKERS, max( 0, $fpm ) );
        }
        return [ 'w_fpm' => $fpm, 'fpm_start' => $start, 'w_seen' => $seen ];
    }

    /** 學到的內部排程來源：最近看到的 4 個（同時間依 IP 排序），不合格的略過。 */
    private static function learned(): array {
        $value = YSCacheEarly::storedOption( self::LEARNED_OPTION );
        $rows = [];
        foreach ( is_array( $value ) ? $value : [] as $ip => $seen ) {
            $ip = self::canonicalIp( (string) $ip );
            if ( $ip !== '' && is_int( $seen ) && $seen > 0 ) {
                $rows[ $ip ] = max( $seen, $rows[ $ip ] ?? 0 );
            }
        }
        $sorted = [];
        foreach ( $rows as $ip => $seen ) {
            $sorted[] = [ (string) $ip, $seen ];
        }
        usort( $sorted, static fn ( array $a, array $b ): int => $b[1] <=> $a[1] ?: strcmp( $a[0], $b[0] ) );
        return array_column( array_slice( $sorted, 0, self::MAX_CRON_SOURCES ), 0 );
    }

    /** @return array{rev:int,time:int} */
    private static function rev(): array {
        $value = YSCacheEarly::storedOption( self::REV_OPTION );
        $value = is_array( $value ) ? $value : [];
        return [
            'rev'  => is_int( $value['rev'] ?? null ) && $value['rev'] >= 0 ? $value['rev'] : 0,
            'time' => is_int( $value['time'] ?? null ) && $value['time'] >= 0 ? $value['time'] : 0,
        ];
    }

    private static function bumpRev(): void {
        update_option( self::REV_OPTION, [ 'rev' => self::rev()['rev'] + 1, 'time' => time() ], false );
    }

    /** @return array{rev:int,mtime:int,hash:string,auto:int[],blocked:int} */
    private static function state(): array {
        $value = YSCacheEarly::storedOption( self::STATE_OPTION );
        $value = is_array( $value ) ? $value : [];
        $auto = array_values( array_filter( is_array( $value['auto'] ?? null ) ? $value['auto'] : [], 'is_int' ) );
        return [
            'rev'     => is_int( $value['rev'] ?? null ) ? $value['rev'] : -1,
            'mtime'   => is_int( $value['mtime'] ?? null ) ? $value['mtime'] : 0,
            'hash'    => is_string( $value['hash'] ?? null ) ? $value['hash'] : '',
            'auto'    => array_slice( $auto, -32 ),
            'blocked' => is_int( $value['blocked'] ?? null ) ? $value['blocked'] : 0,
        ];
    }

    private static function saveState( array $state ): void {
        update_option( self::STATE_OPTION, $state, false );
    }

    /** 一小時內（不含一小時前那一秒，也不含未來的時間）成功的自動改寫。 */
    private static function recent( array $times, int $now ): array {
        return array_values( array_filter( $times, static fn ( int $time ): bool => $time > $now - 3600 && $time <= $now ) );
    }

    /** 自動改寫被上限擋下：記下時間讓後台提示，最多每 5 分鐘寫一次。 */
    private static function noteCapped( array $state, int $now ): void {
        if ( $state['blocked'] > $now - self::BLOCKED_REFRESH && $state['blocked'] <= $now ) {
            return;
        }
        $state['blocked'] = $now;
        $state['auto'] = self::recent( $state['auto'], $now );
        self::saveState( $state );
    }

    private static function storedSecret(): string {
        $value = YSCacheEarly::storedOption( self::SECRET_OPTION );
        return is_string( $value ) && preg_match( '~\A[0-9a-f]{64}\z~', $value ) === 1 ? $value : '';
    }

    /** 一次查詢讀進不自動載入的防護選項（WordPress 6.4 起；更舊的版本由 YSCacheEarly::storedOption() 逐一讀取）。 */
    private static function prime(): void {
        if ( function_exists( 'wp_prime_option_caches' ) ) {
            wp_prime_option_caches( [ self::REV_OPTION, self::STATE_OPTION, self::SECRET_OPTION, self::RUNTIME_OPTION, self::LEARNED_OPTION ] );
        }
    }

    /** 清除紀錄的欄位：只留可列印的 ASCII（不含空白），最多 100 個字元；空的是 -。 */
    private static function field( string $value ): string {
        $value = substr( (string) preg_replace( '~[^\x21-\x7e]+~', '', $value ), 0, 100 );
        return $value === '' ? '-' : $value;
    }

    private static function printNotice( string $class, array $sentences, string $link ): void {
        if ( $link !== '' ) {
            $sentences[] = $link;
        }
        printf( '<div class="notice %1$s"><p>%2$s</p></div>', $class, Admin\YSCacheAdmin::sentences( $sentences ) );
    }

    /** 刪除資料夾（最多 $depth 層，不跟隨 symlink）。 */
    private static function removeTree( string $path, int $depth ): void {
        if ( is_link( $path ) || ! is_dir( $path ) ) {
            @unlink( $path );
            return;
        }
        foreach ( $depth > 0 ? ( @scandir( $path ) ?: [] ) : [] as $name ) {
            if ( $name !== '.' && $name !== '..' ) {
                self::removeTree( $path . '/' . $name, $depth - 1 );
            }
        }
        @rmdir( $path );
    }
}
