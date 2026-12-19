<?php

namespace YangSheep\Cache;

use YangSheep\Cache\Admin\YSCacheGuardAdmin;

defined( 'ABSPATH' ) || exit;

/**
 * DoS 防護的 WordPress 端（設計 9.6 第 4、8～11 步）。
 *
 * - 防護資料夾（directory()）：快取儲存區旁的「<儲存區名稱>-guard」，與 drop-in 端用同一條路徑規則（3.4 節）。只由網頁請求建立
 *   （命令列可能是 root 或部署帳號，會建出網頁使用者用不了的資料夾）；權限 0700、擁有者是這個程序的使用者、不可以是 symlink。
 * - config.json：drop-in 端的防護讀的設定，內容只由選項決定（configPayload()），先寫暫存檔再改名（writeConfig()）。init 優先序 1 的
 *   ensure() 在 rev、修改時間、擁有者、權限或內容與選項記下的不一致時重寫；自動改寫（auto、repair）一小時最多 6 次，管理員（包括主設定
 *   的儲存）與命令列不受限。可能讀到舊選項的請求（rev 在它開始之後才遞增）不改寫也不刪除；寫入失敗後 60 秒內不再嘗試。
 * - 觀察模式預設關閉，只有管理員（manage_options）與命令列能開啟（saveSettings()）。rescueOff() 寫入 guard.off 立即停用；
 *   ensure() 永遠不刪 guard.off，只有 rescueOn() 刪除。
 * - YS_CACHE_GUARD 定義為 false 時完全不動作：不建立資料夾、不寫 config.json、不記清除。讀取器失敗的提示與防護無關，照常顯示。
 * - 選項（9.4 節）：ys_cache_guard 自動載入；_rev、_state、_secret、_runtime、_learned、_stats 不自動載入。這些名稱不符合
 *   YSCacheEarly::observeChanges() 與 YSCacheInvalidation::optionChanged() 的清除規則，儲存它們不會清除快取。
 *   寫入 ys_cache_guard、_runtime、_learned、_secret 而改變 configPayload() 結果的程式都要遞增 rev（bumpRev() 或 touch()）：ensure() 的
 *   快路徑只比 rev 與檔案，不比內容。
 * - 每小時彙總（hourly()，觀察開啟時由 WP-Cron 執行）：重新偵測工作程序上限 W、學內部排程來源，統計交給 YSCacheGuardStats。排程不見了由
 *   下一個請求補回（ensure()）；關閉觀察時最後併一次（finish()）。
 * - 狀態（status()）：設定頁的「DoS 防護」分頁（YSCacheGuardAdmin）、診斷包與 WP-CLI（YSCacheGuardCli）共用。
 * - 清除紀錄（setTrigger()、notePurge()）：防護資料夾的 purges.tsv，在 purges.lock 的鎖裡輪替與寫入。
 * - 讀取器失敗（readerError()、notices()）：drop-in 在網頁請求載入讀取器失敗時在快取儲存區留下 early-reader-error.json（記下 drop-in
 *   的編號），所有網站的後台都提示。
 */
final class YSCacheGuard {
    /** 管理員設定（自動載入）：mode、workers、cron_sources、cron_exclude、cf_ranges、tele_routes、tele_actions，見 sanitize()。 */
    public const OPTION = 'ys_cache_guard';
    /**
     * config.json 的版本：['rev' => 遞增的整數, 'time' => 遞增當時的 Unix 秒, 'admin' => 是否由管理員或命令列的動作遞增（下一次改寫
     * 不計入、也不受一小時 6 次的上限限制）]。
     */
    public const REV_OPTION = 'ys_cache_guard_rev';
    /**
     * 上次成功寫入的 config.json：['rev', 'mtime', 'hash'（整個檔案的 sha256）, 'auto'（一小時內成功的自動改寫時間）,
     * 'blocked'（最近一次自動改寫被上限擋下的時間，最多每 5 分鐘更新）, 'failed'（ensure() 最近一次寫入失敗的時間，成功後是 0）]。
     */
    public const STATE_OPTION = 'ys_cache_guard_state';
    /** 來源雜湊的金鑰：64 個小寫十六進位字元。 */
    public const SECRET_OPTION = 'ys_cache_guard_secret';
    /** 執行期收集的值（collect()）：drop-in 自己算不出來、又不能隨請求改變的值。 */
    public const RUNTIME_OPTION = 'ys_cache_guard_runtime';
    /** 學到的內部排程來源：['<IP>' => 最近一次看到的 Unix 秒]（由每小時彙總寫入）。 */
    public const LEARNED_OPTION = 'ys_cache_guard_learned';
    /** 每日統計（由每小時彙總寫入，見 YSCacheGuardStats）。 */
    public const STATS_OPTION = 'ys_cache_guard_stats';
    public const HOURLY_HOOK = 'ys_cache_guard_hourly';
    public const CONFIG_VERSION = 1;
    public const CONFIG_FILE = 'config.json';
    public const OFF_FILE = 'guard.off';
    public const PURGE_FILE = 'purges.tsv';
    /** 清除紀錄的鎖：量大小、輪替與寫入都在它的鎖裡。 */
    public const PURGE_LOCK = 'purges.lock';
    /** 每小時彙總的鎖：同一時間只有一個程序在彙總。 */
    private const HOURLY_LOCK = 'hourly.lock';
    /** drop-in 看到的最大忙碌數（YSCacheEarlyGuard::noteSeen()）。 */
    private const SEEN_FILE = 'w.seen';
    /** 讀取器失敗標記：放在快取儲存區（YSCacheStorage::directory()），不在防護資料夾。 */
    public const READER_ERROR_FILE = 'early-reader-error.json';
    /** drop-in 端的防護自己的錯誤（YSCacheEarlyGuard::fail()）。 */
    private const GUARD_ERROR_FILE = 'guard-error.json';
    public const MAX_CONFIG_BYTES = 8192;
    /** 一小時內成功的自動改寫（auto、repair）上限。 */
    public const AUTO_WRITES_PER_HOUR = 6;
    /** writeConfig() 的來源：admin、cli 不受上限限制；auto（rev 改變）、repair（檔案缺少或內容不符）計入上限。 */
    private const SOURCES = [ 'admin', 'cli', 'auto', 'repair' ];
    /** paths 的種類。 */
    private const KINDS = [ 'cart', 'checkout', 'thankyou', 'account', 'shop', 'product', 'category', 'tag' ];
    private const SALT_PROBE = 'ys-cache-guard-salt-probe|v1';
    /** 手動的工作程序上限 W 可以填的範圍。 */
    public const MIN_WORKERS = 2;
    public const MAX_WORKERS = 256;
    /** W 已知時池大小是 W 加這個數；W 未知時池大小是 UNKNOWN_SLOTS。 */
    private const SLOT_MARGIN = 4;
    private const UNKNOWN_SLOTS = 32;
    /** 內部排程來源最多 4 個（3.8 節）：手動的優先，其餘取學到的、最近看到的來源。 */
    private const MAX_CRON_SOURCES = 4;
    /** 24 小時內呼叫 wp-cron.php 這麼多次才算內部排程來源；這麼多天沒再出現就不算。 */
    private const CRON_REQUESTS = 30;
    private const CRON_DAYS = 30;
    /** cron_exclude、cf_ranges、tele_routes、tele_actions 各自的上限。 */
    private const MAX_LIST = 16;
    private const MAX_ROUTE_LENGTH = 96;
    private const MAX_PATHS = 12;
    /** 網址語言前綴的上限。 */
    private const MAX_LANGUAGES = 12;
    /** 路徑前綴與端點名稱解碼後的長度上限（UTF-8 bytes）：寫進 config.json 時非 ASCII 字元最多膨脹成三倍。 */
    private const MAX_PREFIX_BYTES = 64;
    private const PURGE_LOG_BYTES = 1048576;
    /** 同一範圍的清除在這段時間（秒）內只記一次：巢狀的呼叫（invalidateSite() → YSCacheSettingsRepo::invalidate() → invalidate()）。 */
    private const PURGE_COLLAPSE = 1.0;
    /** 一個請求最多記得這麼多個清除範圍，超過時只留最近的一半。 */
    private const NOTED_LIMIT = 256;
    /** 錯誤標記（讀取器與防護自己的）留多久（秒）。 */
    private const ERROR_AGE = 86400;
    /** 打開防護分頁時，上次彙總超過這麼多秒才先彙總一次；併計數檔最多花這麼多秒，沒併完的留給下一次。 */
    private const REFRESH_AGE = 600;
    private const REFRESH_SECONDS = 2.0;
    /** 每小時排程超過這麼多秒沒有彙總時提示。drop-in 只留 72 小時的計數檔，再久每日統計就會少。 */
    private const LATE = 86400;
    /** 改寫上限的提示紀錄（state 的 blocked）最多每隔這麼多秒更新一次。 */
    private const BLOCKED_REFRESH = 300;
    /** ensure() 寫入失敗之後，這段時間（秒）內的請求不再收集、不再嘗試。 */
    private const FAILURE_BACKOFF = 60;
    /** stale()：rev 的時間比這台主機的現在晚不超過這麼多秒（多台主機共用資料庫，遞增 rev 的主機時鐘較快）時仍算可能讀到舊選項。 */
    private const CLOCK_SKEW = 60;
    /** 測試用：取代 DIRECTORY_SEPARATOR（'/' 時檢查權限位元；'\\' 是 Windows，rename 失敗時退避重試）。 */
    private static ?string $separator = null;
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
        add_action( self::HOURLY_HOOK, [ self::class, 'hourly' ], 10, 0 );
        if ( is_admin() ) {
            YSCacheGuardAdmin::register();
        }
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
     * 能開啟觀察。值有變才寫入並遞增 rev，開啟時重新收集執行期的值並立即寫入。結果是關閉時不論值有沒有變都刪除 config.json
     * （不建立資料夾）：設定被刪除時設定頁顯示關閉，留下的檔案卻還在作用。設定在資料庫裡卻不在自動載入的清單時（其他工具關掉了
     * 自動載入；值與資料庫相同時 update_option() 不改旗標）改回自動載入，settings() 與 ensure() 只讀自動載入的原值。
     * 寫入 config.json 失敗（例如命令列碰不到資料夾）時設定照樣存下，交給下一個網頁請求的 ensure()；資料庫拒絕寫入時回傳 false，什麼都不改。
     */
    public static function saveSettings( array $input, string $source ): bool {
        if ( self::disabled() || ! self::allowed( $source ) ) {
            return false;
        }
        try {
            $before = self::settings();
            $next = self::sanitize( array_replace( $before, $input ) );
            $changed = $next !== $before;
            if ( $changed ) {
                // 值與資料庫相同、只是沒有自動載入時 update_option() 也回傳 false。
                if ( ! update_option( self::OPTION, $next, true ) && YSCacheEarly::storedOption( self::OPTION ) !== $next ) {
                    return false;
                }
                self::bumpRev( true );
            }
            if ( self::storedSettings() === null && function_exists( 'wp_set_option_autoload' ) ) {
                wp_set_option_autoload( self::OPTION, true );
            }
            if ( $next['mode'] !== 'observe' ) {
                self::removeConfig();
                self::unschedule();
                if ( $before['mode'] === 'observe' ) {
                    self::finish();
                }
                return true;
            }
            self::schedule();
            if ( $changed ) {
                self::collect( true );
                self::writeConfig( $source );
            }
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

    /** 換一把新的金鑰，存不了時回傳 false；觀察開啟時立即寫入 config.json（管理員或命令列的寫入，不受上限限制）。 */
    public static function resetSecret(): bool {
        if ( self::disabled() || ! update_option( self::SECRET_OPTION, bin2hex( random_bytes( 32 ) ), false ) ) {
            return false;
        }
        if ( self::observing() ) {
            self::bumpRev( true );
            self::writeConfig( YSCacheStorage::commandLine() ? 'cli' : 'admin' );
        }
        return true;
    }

    /**
     * 防護資料夾：快取儲存區旁的「<儲存區名稱>-guard」（不在儲存區裡面，清除全站時刪不到）。$create 為 true 時在網頁請求建立
     * （0700）；命令列一律不建立。檢查與 YSCacheStorage::directory() 相同：不可以是 symlink、要可寫、POSIX 上群組與其他人沒有任何權限、
     * 有 posix 擴充時擁有者要是這個程序的使用者。不能用時回傳空字串。
     */
    public static function directory( bool $create = false ): string {
        $path = self::path();
        $problem = self::problem( $path );
        if ( $problem === 'missing' && $create && ! YSCacheStorage::commandLine() && ( @mkdir( $path, 0700 ) || is_dir( $path ) ) ) {
            $problem = self::problem( $path );
        }
        return $problem === '' ? $path : '';
    }

    /**
     * 防護分頁、診斷包與 wp ys-cache guard status 顯示的狀態。只讀：不建立資料夾、不寫任何東西。不含金鑰與指紋：診斷包會交給別人看。
     *
     * - mode：observe 或 off。stopped：guard.off 在（立即停用過，重新開啟才會刪除）。early：WordPress 會載入 YS CACHE 的 drop-in，沒有的話
     *   防護不會動作。recording：drop-in 現在會不會記錄（以它自己的 readConfig() 判斷）；命令列用不了資料夾（別的使用者、另一個暫存目錄）時
     *   看不出來，是 null。
     * - directory、problem：防護資料夾與不能用的原因（見 problem()）。free：它所在的磁碟剩餘多少 bytes，查不到時是 null。
     * - rev、written：config.json 的版本與寫入時間；沒有合格的檔案時都是 0。
     * - workers、source：實際使用的 W 與來源（見 configPayload()）；manual、reported、seen：手動值、PHP-FPM 回報的、drop-in 看到的最大忙碌數。
     * - fpm：PHP-FPM 現在的狀態（YSCacheEarlyGuard::fpmStatus()，不含程序清單），問不到時是 null；unsafe：因為這個 PHP 版本一問就可能當掉，
     *   所以沒有問。cron：內部排程來源。
     * - stats：每日統計（YSCacheGuardStats::load()）。late：每小時排程超過一天沒有彙總（從上次彙總，或上次改變設定起算）。error：防護自己最近
     *   24 小時內的錯誤；reader：讀取器載入失敗（readerError()）。
     */
    public static function status(): array {
        $settings = self::settings();
        $runtime = self::runtime();
        $payload = self::configPayload();
        $path = self::path();
        $problem = self::problem( $path );
        $config = $problem === '' ? YSCacheEarlyGuard::readConfig( $path ) : null;
        $early = defined( 'WP_CACHE' ) && WP_CACHE && YSCacheEarly::owned();
        $fpm = YSCacheEarlyGuard::fpmStatus();
        $stats = YSCacheGuardStats::load();
        $free = $problem === '' && function_exists( 'disk_free_space' ) ? @disk_free_space( $path ) : false;
        return [
            'mode'      => $settings['mode'],
            'stopped'   => $path !== '' && ( file_exists( $path . '/' . self::OFF_FILE ) || is_link( $path . '/' . self::OFF_FILE ) ),
            'early'     => $early,
            'recording' => $problem !== '' && YSCacheStorage::commandLine() ? null : $early && $config !== null && $config['mode'] === 'observe',
            'directory' => $path,
            'problem'   => $problem,
            'free'      => $free === false ? null : (int) $free,
            'rev'       => $config['rev'] ?? 0,
            'written'   => $config === null ? 0 : (int) @filemtime( $path . '/' . self::CONFIG_FILE ),
            'workers'   => $payload['workers'],
            'source'    => $payload['workers_src'],
            'manual'    => $settings['workers'],
            'reported'  => $runtime['w_fpm'],
            'seen'      => $runtime['w_seen'],
            'fpm'       => $fpm === null ? null : array_diff_key( $fpm, [ 'procs' => true ] ),
            'unsafe'    => function_exists( 'fpm_get_status' ) && ! YSCacheEarlyGuard::fpmStatusSafe( PHP_VERSION_ID ),
            'cron'      => $payload['cron_sources'],
            'stats'     => $stats,
            'late'      => $settings['mode'] === 'observe' && time() - max( $stats['h'], self::rev()['time'] ) > self::LATE,
            'error'     => $problem === '' ? self::errorRecord( $path . '/' . self::GUARD_ERROR_FILE ) : null,
            'reader'    => self::readerError(),
        ];
    }

    /**
     * config.json 的內容：選項的純函式（ys_cache_guard、ys_cache_guard_runtime、ys_cache_guard_learned、ys_cache_guard_secret，
     * 加上 ys_cache_guard_rev 的 rev 與時間）。不經過 home_url()、get_locale()、請求的主機或任何隨請求改變的值，同樣的選項寫出逐位元組
     * 相同的檔案（多台主機各自的 config.json 也相同）。經過篩選器的只有收集當時的 woo_cookie、woo_handler（WooCommerce 自己也用這兩個
     * 篩選器的結果）與 salt_fp（wp_salt() 經過 salt 篩選器，這是刻意的：篩選器改了鹽時 drop-in 算出的指紋不同，就知道自己的鹽不能用）。
     * 改變這些選項、也改變這裡結果的程式都要遞增 rev，否則 ensure() 不會重寫檔案。檔案的寫法見 configBytes()。
     *
     * 結構（v 1，鍵依下列順序；讀取端（drop-in 第 1a 階段）缺少的鍵用預設值，型別不對或超過上限時整份不作用，認不得的鍵略過）：
     * - v：int，1。不是 1 時整份不作用。
     * - rev：int ≥ 0，預設 0。ys_cache_guard_rev 的 rev：設定、執行期的值、主設定或 drop-in 改變時遞增。
     * - written：int（Unix 秒），預設 0。rev 遞增的時間（不是寫檔的時間，所以內容逐位元組相同）。
     * - mode：string，'observe' 或 'off'，預設 'off'。ys_cache_guard 的 mode（寫出的檔案一定是 observe；關閉時刪除檔案）。
     * - workers：int 0–256，預設 0（W 未知）。手動值（ys_cache_guard 的 workers，2–256）、FPM 回報的 w_fpm、drop-in 看到的 w_seen
     *   （ys_cache_guard_runtime）三者取最大，上限 256。
     * - workers_src：string，''、'manual'、'fpm' 或 'seen'，預設 ''。決定 workers 的來源；同值時依 manual、fpm、seen 的順序；W 未知時是 ''。
     * - slots：int，workers 已知時是 workers + 4（最多 260），未知時 32；缺少時依 workers 算出，有值時必須等於這個算式。g 池的槽位數。
     * - secret：string，64 個小寫十六進位字元，預設 ''（不計算來源雜湊）。ys_cache_guard_secret（寫入前一定先建立）。
     * - salt_fp：string，64 個小寫十六進位字元或 ''，預設 ''。hash_hmac( 'sha256', 'ys-cache-guard-salt-probe|v1', wp_salt( 'auth' ) )：
     *   drop-in 以 wp-config.php 的常數算出同樣的值，相同才表示它的鹽與 WordPress 一致。
     * - woo_cookie：string，1–128 個 cookie 名稱字元（RFC 6265 token）或 ''，預設 ''。WooCommerce 實際用的 session cookie 名稱
     *   （woocommerce_cookie 篩選器，預設 wp_woocommerce_session_<COOKIEHASH>），沒有 WooCommerce 時是 ''。
     * - woo_handler：string，[A-Za-z0-9_\\] 1–100 個字元或 ''，預設 ''。woocommerce_session_handler 篩選器（預設 WC_Session_Handler）。
     * - login_cookie：string，同 woo_cookie 的格式，預設 ''。LOGGED_IN_COOKIE。
     * - locale：string，[A-Za-z0-9_] 2–20 個字元或 ''，預設 ''。已存的 WPLANG（選項不存在時用 WPLANG 常數；空值是 en_US）。
     * - lang_prefixes：list<string>，[a-z0-9_-] 1–32 個字元，排序，最多 12 個，預設 []。TranslatePress 的網址語言前綴：未經篩選的
     *   外掛清單列出 TranslatePress 時，取已存的 trp_settings 的 url-slugs（ASCII 小寫），預設語言只在「預設語言也加子目錄」時列入。
     * - paths：list，每項 [ 種類, 前綴, 精確 ]，最多 12 項，預設 []。種類是 cart、checkout、thankyou、account、shop、product、category、tag；
     *   前綴是網站路徑與語言前綴之後的路徑：解碼後的 UTF-8、ASCII 小寫、不以 / 開頭、以 / 結尾、沒有空的路徑段，不含空白、控制字元
     *   與 " # % ? \，最多 64 bytes。精確是 0 或 1：1 只比對前綴本身與「前綴 + page/<數字>/」，0 比對以前綴開頭的所有路徑。依前綴長度
     *   （bytes）由長到短、同長依字串排序、同前綴時精確的在前，讀取端取第一個符合的項目。來源：WooCommerce 的購物車、結帳、我的帳號、
     *   商店頁（精確）與 YS CART 的購物車、結帳、付款完成、會員頁（已存的頁面 ID 加 post_name 鏈），以及 woocommerce_permalinks 的商品、
     *   分類、標籤基底原值（空值用 product、product-category、product-tag，%product_cat% 之後不算）；前綴與精確都相同時先收集的優先。
     *   商品基底在商店頁底下（/shop/%product_cat%/）時，商店頁本身與分頁是 shop，其他路徑是 product。
     * - endpoints：object { order_received, order_pay }，各是一個路徑段（格式同前綴但不含 /），預設 'order-received'、'order-pay'。
     *   woocommerce_checkout_order_received_endpoint、woocommerce_checkout_pay_endpoint 的原值解碼後（WooCommerce 以 sanitize_title()
     *   存成百分比編碼）去掉頭尾的 / 並轉 ASCII 小寫；不合格時用預設值。
     * - cron_sources：list<string>，標準寫法的 IP（IPv4 對應的 IPv6 寫成 IPv4），排序，最多 4 個，預設 []。ys_cache_guard 的 cron_sources
     *   （手動，優先）加上 ys_cache_guard_learned 最近看到的來源（同時間依 IP 排序；ys_cache_guard 的 cron_exclude 列出的不算），共 4 個。
     * - cf_ranges：list<string>，標準寫法的 CIDR（IPv4 前綴 8–32、IPv6 16–128；主機位元為 0；IPv4 對應的 IPv6 範圍寫成 IPv4），排序，
     *   最多 16 個，預設 []。另外信任的 Cloudflare 範圍。
     * - tele_routes：list<string>，小寫的 REST 路由（[a-z0-9_-]+ 加一段以上的 /[a-z0-9_.-]+，wp-json/ 之後的部分），最多 96 字元，排序，
     *   最多 16 條，預設 []。
     * - tele_actions：list<string>，admin-ajax 的 action（[A-Za-z0-9_-] 1–64 字元），排序，最多 16 個，預設 []。
     * - hash：string，64 個小寫十六進位字元：去掉 hash 成員之後的內容的 sha256。不符時整份不作用。
     * 讀取端的比對：REMOTE_ADDR 先以 inet_pton()、inet_ntop() 寫成標準寫法（::ffff: 開頭的寫成 IPv4），與 cron_sources 完全相等、與
     * cf_ranges 以遮罩比對。路徑先去掉網站路徑（drop-in 的 $config 的 home_path），整段 rawurldecode 後轉 ASCII 小寫，第一段是
     * lang_prefixes 的值或 $config 的 language_slugs 的鍵時去掉，再依序比對 paths；種類是 checkout、而且接著是 endpoints 的名稱時是
     * 付款完成或付款頁，種類是 thankyou 時也是付款完成。REST 路由取路徑（不含查詢字串）裡 /wp-json/ 之後的部分或 rest_route 參數的值，
     * rawurldecode、轉 ASCII 小寫、去掉頭尾的 / 之後與 tele_routes 完全相等。
     * 所有欄位都填到上限時約 7.9 KB，不超過 MAX_CONFIG_BYTES（8192）。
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
            'lang_prefixes' => $runtime['lang_prefixes'],
            'paths'        => $runtime['paths'],
            'endpoints'    => $runtime['endpoints'],
            'cron_sources' => self::cronSources( $settings ),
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
     * admin 與 cli 永遠允許、不計入。觀察關閉時不寫。成功時清掉 ensure() 記下的寫入失敗。
     */
    public static function writeConfig( string $source ): bool {
        if ( self::disabled() || ! in_array( $source, self::SOURCES, true ) ) {
            return false;
        }
        try {
            if ( ! self::observing() ) {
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
            $state['failed'] = 0;
            self::saveState( $state );
            return true;
        } catch ( \Throwable $error ) {
            return false;
        }
    }

    /**
     * init 優先序 1，只在網頁請求：觀察開啟時確認 config.json 是目前這一版，不一致才重寫。rev 改變時先重新收集執行期的值：由管理員或
     * 命令列的動作遞增的（rev 的 admin）是 admin，其他是 auto；rev 沒變、檔案缺少、內容不符、不屬於資料夾的擁有者或 POSIX 上群組與
     * 其他人有權限（3.9 節）是 repair。只有修改時間不同、內容正確時不寫任何東西（多台主機共用資料庫時各自的檔案修改時間不同）。
     * 觀察關閉（或設定不在自動載入的清單：被刪除、資料庫還原、其他工具關掉了自動載入）時刪除 config.json，不再寫回；沒有 config.json
     * 時只看它在不在（removeConfig()），不查選項、不建立任何目錄，drop-in 不是 YS CACHE 的網站也不為此建立快取儲存區。rev 在這個請求
     * 開始之後才遞增時（stale()），這個請求的 alloptions 可能是舊的：不改寫也不刪除，交給下一個請求。寫入失敗後 60 秒內的請求不再收集、
     * 不再嘗試。每個請求也確認每小時彙總還在排程裡（cron 選項是自動載入的，不多查詢）：另一個程序可能把它先前讀到的舊 cron 選項寫回去，
     * 剛排定的事件就不見了。永遠不碰 guard.off。
     */
    public static function ensure(): void {
        if ( self::disabled() || YSCacheStorage::commandLine() ) {
            return;
        }
        try {
            if ( ( self::storedSettings()['mode'] ?? '' ) !== 'observe' ) {
                self::removeConfig( true );
                return;
            }
            $directory = self::directory( true );
            if ( $directory === '' ) {
                return;
            }
            self::prime();
            $now = time();
            $revision = self::rev();
            $rev = $revision['rev'];
            $state = self::state();
            $file = $directory . '/' . self::CONFIG_FILE;
            clearstatcache( true, $file );
            $mtime = ! is_link( $file ) && is_file( $file ) ? (int) @filemtime( $file ) : 0;
            $sound = $mtime > 0 && self::sound( $file, $directory );
            if ( $sound && $state['rev'] === $rev && $state['mtime'] === $mtime ) {
                self::schedule();
                return;
            }
            if ( self::stale( $revision, $now ) || ( $state['failed'] > $now - self::FAILURE_BACKOFF && $state['failed'] <= $now ) ) {
                return;
            }
            self::schedule();
            $source = $state['rev'] === $rev ? 'repair' : ( $revision['admin'] ? 'admin' : 'auto' );
            $capped = $source !== 'admin' && count( self::recent( $state['auto'], $now ) ) >= self::AUTO_WRITES_PER_HOUR;
            if ( $capped && $source === 'auto' ) {
                self::noteCapped( $state, $now );
                return;
            }
            if ( $source !== 'repair' ) {
                self::collect( $source === 'admin' );
            }
            self::secret();
            $payload = self::configPayload();
            $bytes = self::configBytes( $payload );
            if ( $sound && $bytes !== '' && (string) @file_get_contents( $file, false, null, 0, self::MAX_CONFIG_BYTES + 1 ) === $bytes ) {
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
            if ( $capped ) {
                self::noteCapped( $state, $now );
                return;
            }
            if ( ! self::writeConfig( $source ) ) {
                // 寫入失敗（資料夾滿了、唯讀、Windows 上檔案被開著）：60 秒內的請求不再收集、不再嘗試。不計入上限。
                $failed = self::state();
                $failed['failed'] = time();
                self::saveState( $failed );
            }
        } catch ( \Throwable $error ) {
        }
    }

    /**
     * 主設定儲存（$admin 為 true：管理員或命令列的動作，下一次改寫不計入上限）、drop-in 改寫之後：只遞增 rev（觀察開啟時），
     * config.json 由下一個網頁請求的 ensure() 重寫。之後的批次改變 ys_cache_guard_runtime、ys_cache_guard_learned 而改變
     * configPayload() 的結果時也呼叫它（見類別說明）。
     */
    public static function touch( bool $admin = false ): void {
        if ( self::disabled() ) {
            return;
        }
        try {
            if ( self::observing() ) {
                self::bumpRev( $admin );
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
                self::bumpRev( true );
            }
            self::unschedule();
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
            if ( $settings['mode'] !== 'off' ) {
                self::finish();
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
     * 執行期的值（觀察開啟時；啟用、儲存設定與 rev 改變後的改寫前各收集一次）：WooCommerce 的 session cookie 名稱與 handler、
     * 登入 cookie 名稱、鹽指紋、網站語言、TranslatePress 的網址語言前綴、商店頁的路徑前綴、付款完成與付款頁的端點名稱，以及 FPM 回報的
     * 工作程序上限 W_fpm。只取已存的資料（未經篩選的外掛清單、頁面 ID 與 post_name 鏈、固定網址與端點的原值、trp_settings）；
     * WooCommerce 的 cookie 與 handler 取它自己也用的篩選器結果。值有變才寫入 ys_cache_guard_runtime，configPayload() 的結果也變了才遞增
     * rev（見 change()）；$admin 由呼叫端指定，是 rev 的 admin（下一次改寫算不算管理員的寫入）：saveSettings() 是 true；ensure() 在改寫前
     * 收集時，rev 的 admin 是 true（管理員或命令列的動作遞增的）才是 true，這次儲存之後收集到的改變一起算管理員的寫入；每小時彙總
     * （hourly()）是 false：自動來源，計入改寫上限，不會因為上一次遞增來自管理員就繞過上限。
     * drop-in 看到的最大忙碌數（w.seen）也在這裡併入 W，併完刪除。
     */
    public static function collect( bool $admin ): array {
        $current = self::runtime();
        if ( self::disabled() || ! self::observing() ) {
            return $current;
        }
        $woo = YSCacheEarly::pluginListed( '~(?:\A|/)woocommerce\.php\z~' );
        $cookie = $woo && defined( 'COOKIEHASH' ) && function_exists( 'apply_filters' ) ? apply_filters( 'woocommerce_cookie', 'wp_woocommerce_session_' . COOKIEHASH ) : '';
        $handler = $woo && function_exists( 'apply_filters' ) ? apply_filters( 'woocommerce_session_handler', 'WC_Session_Handler' ) : '';
        $status = YSCacheEarlyGuard::fpmStatus();
        $directory = self::directory();
        $seen = $directory === '' ? '' : $directory . '/' . self::SEEN_FILE;
        $next = self::cleanRuntime( [
            'woo_cookie'    => is_string( $cookie ) ? $cookie : '',
            'woo_handler'   => is_string( $handler ) ? $handler : '',
            'login_cookie'  => defined( 'LOGGED_IN_COOKIE' ) && is_string( LOGGED_IN_COOKIE ) ? LOGGED_IN_COOKIE : '',
            'salt_fp'       => function_exists( 'wp_salt' ) ? hash_hmac( 'sha256', self::SALT_PROBE, (string) wp_salt( 'auth' ) ) : '',
            'locale'        => self::locale(),
            'lang_prefixes' => self::languagePrefixes(),
            'paths'         => self::collectPaths( $woo, YSCacheEarly::ysCartActive() ),
            'endpoints'     => [
                'order_received' => self::endpoint( 'woocommerce_checkout_order_received_endpoint' ),
                'order_pay'      => self::endpoint( 'woocommerce_checkout_pay_endpoint' ),
            ],
        ] + self::workers( $current, $status, self::settings()['workers'], self::seenWorkers( $seen, $status ) ) );
        if ( $next !== $current ) {
            self::change( self::RUNTIME_OPTION, $next, $admin );
        }
        if ( is_file( $seen ) ) {
            @unlink( $seen );
        }
        return $next;
    }

    /**
     * 每小時彙總（設計 4.2 節）：WP-Cron 的 HOURLY_HOOK 呼叫，設定頁的防護分頁在上次彙總太久以前時也先呼叫一次。重新收集執行期的值與 W
     * （collect()），彙總統計（YSCacheGuardStats::roll()），學內部排程來源（learnCronSources()）。都是自動來源：config.json 的內容有變才
     * 遞增 rev，由下一個網頁請求的 ensure() 重寫，計入改寫上限。另一個程序正在彙總時不做；觀察關閉時取消排程。命令列用不了防護資料夾時
     * （系統排程以別的使用者執行，或看到不同的暫存目錄）不做，把事件改成立即到期：WordPress 執行之前已把它排到下一個小時，立即到期之後，
     * 下一個網頁請求觸發的 WP-Cron 就能接手（同 YSCachePreload::dueNow()）。$seconds 是併計數檔最多花的時間，排程執行時沒有上限。
     */
    public static function hourly( float $seconds = INF ): void {
        if ( self::disabled() ) {
            return;
        }
        try {
            if ( ! self::observing() ) {
                self::unschedule();
                return;
            }
            $directory = self::directory();
            if ( $directory === '' ) {
                if ( YSCacheStorage::commandLine() ) {
                    self::unschedule();
                    wp_schedule_event( time(), 'hourly', self::HOURLY_HOOK );
                }
                return;
            }
            self::locked( $directory, self::HOURLY_LOCK, LOCK_EX | LOCK_NB, static function () use ( $directory, $seconds ): void {
                $now = time();
                self::collect( false );
                self::learnCronSources( YSCacheGuardStats::roll( $directory, YSCacheEarlyGuard::fpmStatus(), $now, microtime( true ) + $seconds ), $now );
            } );
        } catch ( \Throwable $error ) {
        }
    }

    /**
     * 關閉觀察之後，沒有排程會再彙總：把剩下的計數檔（包括還沒結束的這一小時）併進每日統計。只在設定已經生效之後呼叫；這裡做不到（另一個
     * 程序正在彙總、這個程序用不了資料夾、資料庫出錯）不影響關閉，檔案留著，重新開啟後再併。
     */
    private static function finish(): void {
        try {
            $directory = self::directory();
            if ( $directory !== '' ) {
                self::locked( $directory, self::HOURLY_LOCK, LOCK_EX | LOCK_NB, static function () use ( $directory ): void {
                    YSCacheGuardStats::roll( $directory, YSCacheEarlyGuard::fpmStatus(), time(), microtime( true ) + self::REFRESH_SECONDS, true );
                } );
            }
        } catch ( \Throwable $error ) {
        }
    }

    /** 打開防護分頁、匯出診斷包之前（觀察開啟時）：確認每小時彙總已經排定；上次彙總太久以前（或時間在未來）時先彙總一次。 */
    public static function refresh(): void {
        self::schedule();
        if ( ! self::disabled() && self::observing() && abs( time() - YSCacheGuardStats::load()['t'] ) >= self::REFRESH_AGE ) {
            self::hourly( self::REFRESH_SECONDS );
        }
    }

    /** 排定每小時彙總（觀察開啟、還沒排定時）：整點後 3～15 分鐘，上一個小時的計數檔都寫完了。 */
    public static function schedule(): void {
        if ( ! self::disabled() && self::observing() && wp_next_scheduled( self::HOURLY_HOOK ) === false ) {
            wp_schedule_event( ( intdiv( time(), 3600 ) + 1 ) * 3600 + random_int( 180, 900 ), 'hourly', self::HOURLY_HOOK );
        }
    }

    private static function unschedule(): void {
        wp_clear_scheduled_hook( self::HOURLY_HOOK );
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
     * 同一範圍 1 秒內（setTrigger() 之後重新計算）只記一次，巢狀的清除只寫一行；記過的範圍最多留 256 個（超過時只留最近的一半，
     * 長時間的命令列工作清除成千上萬個路徑時記憶體不會一直增加）。寫入見 appendPurge()：檔案達到 1 MB 時改名成 purges.tsv.1。
     * 觀察關閉、資料夾不存在或檢查不過（不建立）、紀錄檔是 symlink 時不寫；任何錯誤都不往外丟。
     */
    public static function notePurge( string $scope, string $trigger = '' ): void {
        if ( self::disabled() ) {
            return;
        }
        try {
            if ( ! self::observing() ) {
                return;
            }
            $scope = substr( (string) preg_replace( '~[\x00-\x20\x7f]+~', '', $scope ), 0, 200 );
            $scope = $scope === '' ? '-' : $scope;
            $now = microtime( true );
            if ( isset( self::$noted[ $scope ] ) && $now - self::$noted[ $scope ] < self::PURGE_COLLAPSE ) {
                return;
            }
            // 最近記的排在最後。
            unset( self::$noted[ $scope ] );
            self::$noted[ $scope ] = $now;
            if ( count( self::$noted ) > self::NOTED_LIMIT ) {
                self::$noted = array_slice( self::$noted, - intdiv( self::NOTED_LIMIT, 2 ), null, true );
            }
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
            self::appendPurge( $directory, (int) floor( $now * 1000 ) . "\t" . $scope . "\t" . self::field( $trigger ) . "\t"
                . self::field( is_string( $hook ) ? $hook : '' ) . "\t" . $user . "\t" . ( YSCacheStorage::commandLine() ? '1' : '0' ) . "\n" );
        } catch ( \Throwable $error ) {
        }
    }

    /**
     * 在 purges.lock 的鎖裡把一行加到 purges.tsv：拿到鎖之後才量大小，達到 1 MB 時改名成 purges.tsv.1。量大小、改名與寫入都在鎖裡，
     * 另一個程序剛輪替完時不會再輪替一次（把它剛寫的新檔改名、蓋掉 1 MB 的 .1）。鎖檔或紀錄檔是 symlink、拿不到鎖時不寫。
     * 這個程序建立的檔案不屬於資料夾的擁有者時（沒有 posix 擴充、以 root 執行的命令列，problem() 無從比對使用者）刪掉，不留給網頁
     * 使用者寫不進去的檔案；不屬於資料夾擁有者的鎖檔也刪掉，這一行不記。
     */
    private static function appendPurge( string $directory, string $line ): void {
        self::locked( $directory, self::PURGE_LOCK, LOCK_EX, static function () use ( $directory, $line ): void {
            $file = $directory . '/' . self::PURGE_FILE;
            clearstatcache( true, $file );
            if ( is_link( $file ) ) {
                return;
            }
            $size = @filesize( $file );
            if ( is_int( $size ) && $size >= self::PURGE_LOG_BYTES ) {
                @rename( $file, $file . '.1' );
                clearstatcache( true, $file );
            }
            $created = ! is_file( $file );
            if ( @file_put_contents( $file, $line, FILE_APPEND ) === false || ! $created ) {
                return;
            }
            if ( self::ownedBy( $file, $directory ) ) {
                @chmod( $file, 0600 );
            } else {
                @unlink( $file );
            }
        } );
    }

    /**
     * 拿到防護資料夾裡 $name 的鎖（$operation 是 LOCK_EX，加上 LOCK_NB 時不等）才執行 $work。鎖檔是 symlink 或打不開時不執行；不屬於資料夾
     * 擁有者的鎖檔（沒有 posix 擴充、以 root 執行的命令列建立的，problem() 無從比對使用者）刪掉，不留給網頁使用者寫不進去的檔案，也不執行。
     */
    private static function locked( string $directory, string $name, int $operation, \Closure $work ): void {
        $lock = $directory . '/' . $name;
        clearstatcache( true, $lock );
        $fresh = ! is_file( $lock );
        $handle = is_link( $lock ) ? false : @fopen( $lock, 'c' );
        if ( $handle === false ) {
            return;
        }
        $owned = self::ownedBy( $lock, $directory );
        try {
            if ( ! $owned || ! flock( $handle, $operation ) ) {
                return;
            }
            if ( $fresh ) {
                @chmod( $lock, 0600 );
            }
            $work();
        } finally {
            // 關閉檔案同時放開鎖。
            fclose( $handle );
            if ( ! $owned ) {
                @unlink( $lock );
            }
        }
    }

    /**
     * 讀取器失敗標記（drop-in 寫在快取儲存區的 early-reader-error.json）：24 小時內、drop-in 是 YS CACHE 的，而且是目前這份 drop-in
     * 留下的才算數（外掛更新改寫 drop-in 之後，舊的失敗就過去了）。drop-in 不是 YS CACHE 的時候讀取器根本不會載入，最先看這一點：
     * 那些網站的後台不計算快取儲存區（不建立儲存區、不寫選項）；是的話 maybeUpgrade() 已經在 init 算好了。標記記下 drop-in 的編號
     * （YSCacheEarly::dropinId()）時，編號要是目前這份的、時間不早於 drop-in 的修改時間：舊的 drop-in 失敗、同一個請求就改寫了 drop-in
     * 時兩者常落在同一秒，只比整秒的時間分不出先後。沒有編號（內容讀不懂）時只比時間，與 drop-in 的修改時間同一秒算過去了（目前這份
     * 仍失敗時 60 秒內會再寫一次）。標記記下的 PHP 版本與這個請求的不同時也算過去了：主機升級 PHP 修好了失敗（例如讀取器用了舊版
     * 不支援的語法）時 drop-in 不會改寫；仍失敗的話，下一個網頁請求在標記滿 60 秒後以新的版本重寫。後台與前台用不同 PHP 版本的網站
     * 因此看不到提示。內容讀不懂時仍算失敗，只是沒有細節。沒有時回傳 null。
     *
     * @return array{t:int,class:string,message:string,file:string,line:int,php:string}|null
     */
    public static function readerError(): ?array {
        try {
            if ( ! YSCacheEarly::owned() ) {
                return null;
            }
            $early = YSCacheEarly::directory();
            if ( $early === '' ) {
                return null;
            }
            $record = self::errorRecord( dirname( $early ) . '/' . self::READER_ERROR_FILE );
            if ( $record === null || ( $record['php'] !== '' && $record['php'] !== PHP_VERSION ) ) {
                return null;
            }
            $dropin = WP_CONTENT_DIR . '/advanced-cache.php';
            $changed = (int) @filemtime( $dropin );
            if ( $record['dropin'] !== '' ) {
                $code = @file_get_contents( $dropin, false, null, 0, 1048576 );
                if ( $record['t'] < $changed || $record['dropin'] !== YSCacheEarly::dropinId( is_string( $code ) ? $code : '' ) ) {
                    return null;
                }
            } elseif ( $record['t'] <= $changed ) {
                return null;
            }
            unset( $record['dropin'] );
            return $record;
        } catch ( \Throwable $error ) {
            return null;
        }
    }

    /**
     * 錯誤標記的內容（讀取器的 early-reader-error.json、防護自己的 guard-error.json）：24 小時內的才算。內容讀不懂時仍算失敗：時間是檔案的
     * 修改時間，沒有細節。沒有、太久以前或是 symlink 時是 null。
     */
    private static function errorRecord( string $file ): ?array {
        clearstatcache( true, $file );
        if ( is_link( $file ) || ! is_file( $file ) ) {
            return null;
        }
        $record = json_decode( (string) @file_get_contents( $file, false, null, 0, 4096 ), true );
        $record = is_array( $record ) ? $record : [];
        $time = is_int( $record['t'] ?? null ) ? $record['t'] : (int) @filemtime( $file );
        if ( $time <= time() - self::ERROR_AGE ) {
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
            'dropin'  => $text( $record['dropin'] ?? '' ),
        ];
    }

    /** 錯誤標記的細節（readerError() 與 status() 的 error）寫成一句話；沒有細節時是空字串。 */
    public static function errorDetail( array $error ): string {
        return $error['class'] === '' ? '' : sprintf(
            /* translators: 1: PHP error class and message, 2: file name, 3: line number, 4: PHP version. */
            __( 'Error: %1$s (%2$s line %3$d, PHP %4$s).', 'ys-cache' ),
            $error['message'] !== '' ? $error['class'] . ': ' . $error['message'] : $error['class'],
            $error['file'],
            $error['line'],
            $error['php']
        );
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
                if ( self::errorDetail( $error ) !== '' ) {
                    $sentences[] = esc_html( self::errorDetail( $error ) );
                }
                self::printNotice( 'notice-error', $sentences, $link );
            }
            if ( ! self::disabled() && self::observing() && self::state()['blocked'] > time() - 3600 ) {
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
     * 找資料夾不建立快取儲存區（path()）。命令列不是資料夾擁有者時刪不到資料夾（drop-in 也已卸下，不會再讀它）。
     */
    public static function deactivate(): void {
        try {
            self::unschedule();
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

    /**
     * 防護資料夾的路徑（不檢查、不建立）：快取儲存區的位置加上 -guard，儲存根目錄不能用時是空字串。這個請求已經算過早期儲存區時
     * 沿用它（drop-in 是 YS CACHE 的網站由 maybeUpgrade() 先算好，只多字串運算）；否則取 YSCacheStorage::location()：不建立儲存區、
     * 不寫 ys_cache_web_store，drop-in 不是 YS CACHE 的網站（快取關閉、HTML 交給其他快取）不必為了防護建立儲存區。兩者是同一個位置，
     * 與儲存區本身能不能用無關（資料夾另有自己的檢查，見 directory()）。
     */
    private static function path(): string {
        $early = YSCacheEarly::knownDirectory();
        $store = $early !== null && $early !== '' ? dirname( $early ) : YSCacheStorage::location();
        return $store === '' ? '' : dirname( $store ) . '/' . basename( $store ) . '-guard';
    }

    /**
     * 防護資料夾不能用的原因，能用時是空字串：location（儲存根目錄不能用，沒有路徑）、link（是 symlink）、missing（不存在）、file（不是資料夾）、
     * owner（屬於別的使用者）、mode（POSIX 上群組或其他人有權限）、write（不能寫入）。
     */
    private static function problem( string $path ): string {
        if ( $path === '' ) {
            return 'location';
        }
        clearstatcache( true, $path );
        if ( is_link( $path ) ) {
            return 'link';
        }
        if ( ! is_dir( $path ) ) {
            return file_exists( $path ) ? 'file' : 'missing';
        }
        if ( function_exists( 'posix_geteuid' ) && fileowner( $path ) !== posix_geteuid() ) {
            return 'owner';
        }
        $perms = fileperms( $path );
        if ( $perms === false || ( self::posix() && ( $perms & 0077 ) !== 0 ) ) {
            return 'mode';
        }
        return is_writable( $path ) ? '' : 'write';
    }

    /** 權限位元有意義的系統（Windows 一律回報 0777）。 */
    private static function posix(): bool {
        return ( self::$separator ?? DIRECTORY_SEPARATOR ) === '/';
    }

    /**
     * 先寫同一個資料夾裡的暫存檔再改名；Windows 上改名失敗時退避重試 3 次。暫存檔不屬於資料夾的擁有者時（沒有 posix 擴充、以 root
     * 執行的命令列，problem() 無從比對使用者）不用：drop-in 端不接受這樣的 config.json（3.4 節）。暫存檔一定刪除。
     */
    private static function replace( string $directory, string $file, string $bytes ): bool {
        $tmp = @tempnam( $directory, '.config-' );
        if ( ! is_string( $tmp ) || $tmp === '' ) {
            return false;
        }
        try {
            if ( realpath( dirname( $tmp ) ) !== realpath( $directory ) || ! self::ownedBy( $tmp, $directory )
                || @file_put_contents( $tmp, $bytes ) !== strlen( $bytes ) ) {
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

    /**
     * 觀察關閉：刪除 config.json（只在資料夾通過檢查時，不建立資料夾）。先看檔案在不在：沒有 config.json 的網站只多 is_file、is_link
     * （drop-in 不是 YS CACHE 的網站另有 path() 算位置的幾次 realpath、is_writable），不查選項、不寫入。$request 為 true 時是
     * ensure()：可能讀到舊選項的請求（stale()）不刪，交給下一個請求。先檢查資料夾再讀 rev（不自動載入，沒有持久物件快取時是一次
     * 查詢）：config.json 留在不能用的資料夾（權限、擁有者被改）時刪不掉，每個請求只多幾次 stat，不會每次都查詢。
     */
    private static function removeConfig( bool $request = false ): void {
        $path = self::path();
        $file = $path === '' ? '' : $path . '/' . self::CONFIG_FILE;
        if ( $file === '' || ! ( is_file( $file ) || is_link( $file ) ) || self::directory() === '' || ( $request && self::stale( self::rev(), time() ) ) ) {
            return;
        }
        @unlink( $file );
    }

    /**
     * 這個請求可能讀到舊選項：rev 在請求開始（REQUEST_TIME）之後才遞增（同一秒也算）。請求開始時載入的 alloptions（沒有持久物件快取時
     * 是這個請求自己的快取，有的話也只在開始時取一次）可能還沒有那次儲存的值，以它寫出的檔案會把舊設定蓋上新的 rev，之後的請求都以為
     * 檔案是最新的。rev 的時間比這台主機的現在晚 60 秒（CLOCK_SKEW）以內也算：多台主機共用資料庫、遞增 rev 的主機時鐘較快時，這台主機
     * 跨過那次儲存的請求仍要等，最多延後 60 秒寫入。晚更多（時鐘被往回調、rev 的時間錯了）時不算，否則一直不寫。遞增 rev 的主機時鐘
     * 較慢時分不出來（rev 的時間早於請求開始），只能靠其他主機的下一個請求（各自的 config.json 修改時間不同，會重新比對內容）。
     * 沒有 REQUEST_TIME 時不算。
     */
    private static function stale( array $revision, int $now ): bool {
        $started = (int) ( $_SERVER['REQUEST_TIME'] ?? 0 );
        return $started > 0 && $revision['time'] >= $started && $revision['time'] <= $now + self::CLOCK_SKEW;
    }

    /** 檔案屬於資料夾的擁有者（沒有 posix 擴充時 problem() 無從比對使用者，以這個確認這個程序建立的檔案）。 */
    private static function ownedBy( string $file, string $directory ): bool {
        clearstatcache( true, $file );
        $owner = @fileowner( $file );
        return $owner !== false && $owner === @fileowner( $directory );
    }

    /**
     * config.json 屬於資料夾的擁有者，POSIX 上群組與其他人也沒有任何權限（3.9 節：不符時重寫；chmod、chown 不改修改時間）。
     * 呼叫端剛以 filemtime() 讀過這個檔案，權限與擁有者取自同一份 stat 快取。
     */
    private static function sound( string $file, string $directory ): bool {
        $perms = @fileperms( $file );
        $owner = @fileowner( $file );
        return $perms !== false && $owner !== false && ( ! self::posix() || ( $perms & 0077 ) === 0 ) && $owner === @fileowner( $directory );
    }

    /** 觀察開啟：只看自動載入的原值的 mode，不做完整的 sanitize()（清除紀錄與 touch() 在每次清除、儲存時呼叫）。 */
    private static function observing(): bool {
        return ( self::storedSettings()['mode'] ?? '' ) === 'observe';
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
     * cron_sources（手動的內部排程來源 IP，最多 4 個）、cron_exclude（不採用的學到的來源 IP，最多 16 個，只在 WordPress 端使用）、
     * cf_ranges（另外信任的 Cloudflare CIDR，最多 16 個，見 canonicalRange()）、tele_routes（遙測 REST 路由，最多 16 條，見 route()）、
     * tele_actions（遙測 admin-ajax action，最多 16 個）接受陣列，或以空白、換行、逗號分隔的字串；不合格的丟掉，換成標準寫法後去除重複、
     * 排序，再截到上限。
     */
    private static function sanitize( array $input ): array {
        $workers = $input['workers'] ?? 0;
        $workers = is_int( $workers ) || ( is_string( $workers ) && preg_match( '~\A\s*[0-9]{1,6}\s*\z~', $workers ) === 1 ) ? (int) $workers : 0;
        $ip = static fn ( string $value ): string => self::canonicalIp( $value );
        return [
            'mode'         => ( $input['mode'] ?? '' ) === 'observe' ? 'observe' : 'off',
            'workers'      => $workers >= self::MIN_WORKERS && $workers <= self::MAX_WORKERS ? $workers : 0,
            'cron_sources' => self::sortedList( $input['cron_sources'] ?? [], $ip, self::MAX_CRON_SOURCES ),
            'cron_exclude' => self::sortedList( $input['cron_exclude'] ?? [], $ip, self::MAX_LIST ),
            'cf_ranges'    => self::sortedList( $input['cf_ranges'] ?? [], static fn ( string $value ): string => self::canonicalRange( $value ), self::MAX_LIST ),
            'tele_routes'  => self::sortedList( $input['tele_routes'] ?? [], static fn ( string $value ): string => self::route( $value ), self::MAX_LIST ),
            'tele_actions' => self::sortedList( $input['tele_actions'] ?? [], static fn ( string $value ): string => preg_match( '~\A[A-Za-z0-9_-]{1,64}\z~', $value ) === 1 ? $value : '', self::MAX_LIST ),
        ];
    }

    /**
     * 遙測 REST 路由的標準寫法，與讀取端處理請求的步驟相同：?rest_route=… 取參數的值；沒有這個參數時，查詢字串與片段（第一個 ? 或 #
     * 之後）不算（從瀏覽器開發者工具複製的網址常帶參數，讀取端也只比對路徑）。之後 rawurldecode、轉 ASCII 小寫、去掉頭尾的 /，
     * 含 wp-json 這一段時（貼上 /wp-json/…、/en/wp-json/… 或完整網址）只取它之後的部分。不合格（只有一段、含其他字元、超過 96 字元）
     * 時是空字串。
     */
    private static function route( string $value ): string {
        if ( preg_match( '~(?:\A|[?&])rest_route=([^&#]*)~i', $value, $match ) === 1 ) {
            $value = $match[1];
        } else {
            $value = (string) preg_replace( '~[?#].*\z~s', '', $value );
        }
        $route = trim( self::lower( rawurldecode( $value ) ), '/' );
        $at = strpos( '/' . $route . '/', '/wp-json/' );
        if ( $at !== false ) {
            $route = trim( substr( $route, $at + 8 ), '/' );
        }
        return strlen( $route ) <= self::MAX_ROUTE_LENGTH && preg_match( '~\A[a-z0-9_-]+(?:/[a-z0-9_.-]+)+\z~', $route ) === 1 ? $route : '';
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

    /**
     * CIDR 的標準寫法：網路位址（主機位元歸零，inet_ntop() 的寫法）加前綴，同一個範圍只有一種寫法。IPv4 對應的 IPv6 範圍
     * （::ffff:0:0/96 之內）寫成 IPv4、前綴減 96：讀取端把 ::ffff: 開頭的 REMOTE_ADDR 寫成 IPv4 再比對，IPv6 的寫法永遠比對不到。
     * 前綴 IPv4 要 8–32、IPv6 要 16–128（太寬的範圍等於信任所有人）。不合格時是空字串。
     */
    private static function canonicalRange( string $value ): string {
        $parts = explode( '/', $value );
        if ( count( $parts ) !== 2 || preg_match( '~\A[0-9]{1,3}\z~', $parts[1] ) !== 1 || filter_var( $parts[0], FILTER_VALIDATE_IP ) === false ) {
            return '';
        }
        $packed = @inet_pton( $parts[0] );
        $bits = (int) $parts[1];
        if ( ! is_string( $packed ) ) {
            return '';
        }
        if ( strlen( $packed ) === 16 && $bits >= 96 && strncmp( $packed, str_repeat( "\0", 10 ) . "\xff\xff", 12 ) === 0 ) {
            $packed = substr( $packed, 12 );
            $bits -= 96;
        }
        $length = strlen( $packed );
        if ( $bits > $length * 8 || $bits < ( $length === 4 ? 8 : 16 ) ) {
            return '';
        }
        for ( $byte = 0; $byte < $length; $byte++ ) {
            $keep = max( 0, min( 8, $bits - $byte * 8 ) );
            $packed[ $byte ] = chr( ord( $packed[ $byte ] ) & ( 0xff << ( 8 - $keep ) & 0xff ) );
        }
        $ip = @inet_ntop( $packed );
        return is_string( $ip ) ? $ip . '/' . $bits : '';
    }

    /** 只轉 ASCII 的小寫（PHP 8.2 以前的 strtolower() 依 locale，會改到 UTF-8 的位元組）；drop-in 端用同樣的規則比對。 */
    private static function lower( string $value ): string {
        return strtr( $value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
    }

    /** ys_cache_guard_runtime 的值（cleanRuntime()）。 */
    private static function runtime(): array {
        return self::cleanRuntime( YSCacheEarly::storedOption( self::RUNTIME_OPTION ) );
    }

    /**
     * 執行期的值的格式（見 configPayload() 的說明）：只檢查、不改寫，不合格的欄位換成預設值；lang_prefixes 去掉重複、排序後截到 12 個；
     * paths 去掉重複、截到 12 項後排序。
     */
    private static function cleanRuntime( $value ): array {
        $value = is_array( $value ) ? $value : [];
        $text = static fn ( $field, string $pattern ): string => is_string( $field ) && preg_match( $pattern, $field ) === 1 ? $field : '';
        $count = static fn ( $field ): int => is_int( $field ) && $field >= 0 && $field <= self::MAX_WORKERS ? $field : 0;
        $endpoints = is_array( $value['endpoints'] ?? null ) ? $value['endpoints'] : [];
        $cookie = '~\A[A-Za-z0-9!#$%&\'*+.^_`|\~-]{1,128}\z~';
        return [
            'woo_cookie'    => $text( $value['woo_cookie'] ?? '', $cookie ),
            'woo_handler'   => $text( $value['woo_handler'] ?? '', '~\A[A-Za-z0-9_\\\\]{1,100}\z~' ),
            'login_cookie'  => $text( $value['login_cookie'] ?? '', $cookie ),
            'salt_fp'       => $text( $value['salt_fp'] ?? '', '~\A[0-9a-f]{64}\z~' ),
            'locale'        => $text( $value['locale'] ?? '', '~\A[A-Za-z0-9_]{2,20}\z~' ),
            'lang_prefixes' => self::cleanLanguages( $value['lang_prefixes'] ?? [] ),
            'paths'         => self::cleanPaths( $value['paths'] ?? [] ),
            'endpoints'     => [
                'order_received' => self::segment( $endpoints['order_received'] ?? '' ) ? $endpoints['order_received'] : 'order-received',
                'order_pay'      => self::segment( $endpoints['order_pay'] ?? '' ) ? $endpoints['order_pay'] : 'order-pay',
            ],
            'w_fpm'         => $count( $value['w_fpm'] ?? 0 ),
            'fpm_start'     => is_int( $value['fpm_start'] ?? null ) && $value['fpm_start'] >= 0 ? $value['fpm_start'] : 0,
            'w_seen'        => $count( $value['w_seen'] ?? 0 ),
        ];
    }

    /** 網址語言前綴：[a-z0-9_-] 1–32 個字元，去掉重複、排序後截到 12 個。 */
    private static function cleanLanguages( $value ): array {
        $languages = array_values( array_unique( array_filter( is_array( $value ) ? $value : [],
            static fn ( $language ): bool => is_string( $language ) && preg_match( '~\A[a-z0-9_-]{1,32}\z~', $language ) === 1 ) ) );
        sort( $languages, SORT_STRING );
        return array_slice( $languages, 0, self::MAX_LANGUAGES );
    }

    /**
     * paths 的每一項是 [ 種類, 前綴, 精確（0 或 1）]（缺少的精確是 0）。前綴與精確都相同的只留先收集的，截到 12 項後依前綴長度由長到短、
     * 同長依字串、同前綴時精確的在前排序。
     */
    private static function cleanPaths( $value ): array {
        $paths = [];
        $seen = [];
        foreach ( is_array( $value ) ? $value : [] as $path ) {
            $kind = is_array( $path ) ? ( $path[0] ?? null ) : null;
            $prefix = is_array( $path ) ? ( $path[1] ?? null ) : null;
            $exact = is_array( $path ) && ( $path[2] ?? 0 ) === 1 ? 1 : 0;
            if ( ! in_array( $kind, self::KINDS, true ) || ! is_string( $prefix ) || isset( $seen[ $exact . $prefix ] ) || ! self::validPrefix( $prefix ) ) {
                continue;
            }
            $seen[ $exact . $prefix ] = true;
            $paths[] = [ $kind, $prefix, $exact ];
            if ( count( $paths ) === self::MAX_PATHS ) {
                break;
            }
        }
        usort( $paths, static fn ( array $a, array $b ): int => strlen( $b[1] ) <=> strlen( $a[1] ) ?: strcmp( $a[1], $b[1] ) ?: $b[2] <=> $a[2] );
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
     * 商店頁的路徑前綴，依收集的順序（前綴與精確都相同時先收集的優先，超過 12 項時後面的不收）：WooCommerce 的購物車、結帳、我的帳號、
     * 商店頁（精確：只有商店頁本身與分頁，商品基底可能就在它底下，例如「商店基底」的 /shop/%product_cat%/），YS CART 的購物車、結帳、
     * 付款完成、會員頁，最後是 WooCommerce 的商品、分類、標籤基底。頁面 ID 取已存的原值（多語外掛以篩選器依語言回傳別的頁面），
     * 路徑取資料庫存的 post_name 鏈（YSCacheAliases::storedPageUri()）。
     *
     * @return array<int,array{0:string,1:string,2:int}>
     */
    private static function collectPaths( bool $woo, bool $ysCart ): array {
        $pages = [];
        if ( $woo ) {
            array_push( $pages, [ 'cart', 'woocommerce_cart_page_id', 0 ], [ 'checkout', 'woocommerce_checkout_page_id', 0 ],
                [ 'account', 'woocommerce_myaccount_page_id', 0 ], [ 'shop', 'woocommerce_shop_page_id', 1 ] );
        }
        if ( $ysCart ) {
            array_push( $pages, [ 'cart', 'ys_ec_page_cart_id', 0 ], [ 'checkout', 'ys_ec_page_checkout_id', 0 ], [ 'thankyou', 'ys_ec_page_thankyou_id', 0 ],
                [ 'account', 'ys_ec_page_dashboard_id', 0 ] );
        }
        $paths = [];
        foreach ( $pages as [ $kind, $option, $exact ] ) {
            $id = YSCacheEarly::storedOption( $option );
            $post = is_scalar( $id ) && (int) $id > 0 && function_exists( 'get_post' ) ? get_post( (int) $id ) : null;
            if ( $post instanceof \WP_Post ) {
                $paths[] = [ $kind, self::prefix( rawurldecode( YSCacheAliases::storedPageUri( $post ) ) ), $exact ];
            }
        }
        if ( $woo ) {
            $bases = YSCacheEarly::storedOption( 'woocommerce_permalinks' );
            $bases = is_array( $bases ) ? $bases : [];
            foreach ( [ 'product' => [ 'product_base', 'product' ], 'category' => [ 'category_base', 'product-category' ], 'tag' => [ 'tag_base', 'product-tag' ] ]
                as $kind => [ $key, $default ] ) {
                $base = $bases[ $key ] ?? '';
                $paths[] = [ $kind, self::basePrefix( is_string( $base ) && trim( $base, " /\t\n\r\0\x0B" ) !== '' ? $base : $default ), 0 ];
            }
        }
        return $paths;
    }

    /**
     * TranslatePress 的網址語言前綴：未經篩選的外掛清單列出 TranslatePress 時，取已存的 trp_settings（不經篩選器）的 url-slugs，
     * 轉 ASCII 小寫。預設語言的網址不帶前綴，只在「預設語言也加子目錄」時列入。格式見 cleanLanguages()。
     */
    private static function languagePrefixes(): array {
        $settings = YSCacheEarly::pluginListed( '~\Atranslatepress-multilingual/index\.php\z~' ) ? YSCacheEarly::storedOption( 'trp_settings' ) : null;
        if ( ! is_array( $settings ) || ! is_array( $settings['url-slugs'] ?? null ) ) {
            return [];
        }
        $default = ( $settings['add-subdirectory-to-default-language'] ?? '' ) === 'yes' ? null : ( $settings['default-language'] ?? null );
        $prefixes = [];
        foreach ( $settings['url-slugs'] as $language => $slug ) {
            if ( is_string( $slug ) && $language !== $default ) {
                $prefixes[] = self::lower( $slug );
            }
        }
        return self::cleanLanguages( $prefixes );
    }

    /** 端點名稱：已存的原值解碼後（WooCommerce 以 sanitize_title() 存成百分比編碼）去掉頭尾的 / 與空白，轉 ASCII 小寫。 */
    private static function endpoint( string $option ): string {
        return self::lower( trim( rawurldecode( self::scalarOption( $option ) ), " /\t\n\r\0\x0B" ) );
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
     * drop-in 看到的最大忙碌數（w.seen；W 已知、同時處理中的請求比 W 多時才有）。PHP-FPM 在那之後重新啟動過時不算：工作程序上限可能也改了。
     */
    private static function seenWorkers( string $file, ?array $status ): int {
        clearstatcache( true, $file );
        if ( ! is_file( $file ) || (int) @filemtime( $file ) < (int) ( $status['start-time'] ?? 0 ) ) {
            return 0;
        }
        return (int) @file_get_contents( $file );
    }

    /**
     * W 的偵測（3.5 節）：static 池取看過最多的 total processes（正在換程序時會少一個）；碰過上限（max children reached > 0）時 max active
     * processes 就是上限；W 已知時 total processes 比它大也取。FPM 重新啟動（start time 變晚）時 W_fpm 與 W_seen 歸零重新偵測；start time
     * 較早的是另一個 PHP-FPM（多台主機共用資料庫），不歸零，否則每次彙總都來回、每次都改寫 config.json。$noted 是 drop-in 看到的最大忙碌數
     * （seenWorkers()），比 W_seen 大時取它。上限 256。沒有 FPM 狀態時 W_fpm 不變。
     */
    private static function workers( array $runtime, ?array $status, int $manual, int $noted ): array {
        $fpm = $runtime['w_fpm'];
        $start = $runtime['fpm_start'];
        $seen = $runtime['w_seen'];
        if ( $status !== null ) {
            $restart = $status['start-time'];
            if ( $restart > $start ) {
                if ( $start > 0 ) {
                    $fpm = 0;
                    $seen = 0;
                }
                $start = $restart;
            }
            $total = $status['total-processes'];
            if ( $status['process-manager'] === 'static' ) {
                $fpm = max( $fpm, $total );
            } elseif ( $status['max-children-reached'] > 0 ) {
                $fpm = max( $fpm, $status['max-active-processes'] );
            }
            $known = max( $manual, $fpm, $seen, $noted );
            if ( $known > 0 && $total > $known ) {
                $fpm = $total;
            }
            $fpm = min( self::MAX_WORKERS, max( 0, $fpm ) );
        }
        return [ 'w_fpm' => $fpm, 'fpm_start' => $start, 'w_seen' => min( self::MAX_WORKERS, max( $seen, $noted ) ) ];
    }

    /**
     * config.json 的內部排程來源（3.8 節，最多 4 個）：手動的來源優先，其餘依序取學到的、最近看到的來源（管理員排除的不算），排序。
     */
    private static function cronSources( array $settings ): array {
        $sources = $settings['cron_sources'];
        foreach ( array_keys( self::learned( $settings['cron_exclude'] ) ) as $ip ) {
            if ( count( $sources ) >= self::MAX_CRON_SOURCES ) {
                break;
            }
            if ( ! in_array( $ip, $sources, true ) ) {
                $sources[] = $ip;
            }
        }
        sort( $sources, SORT_STRING );
        return $sources;
    }

    /**
     * 學到的內部排程來源（[ IP => 最近一次看到的 Unix 秒 ]）加上 $more：最近看到的 4 個，同時間依 IP 排序；不合格的與 $exclude 列出的略過。
     *
     * @return array<string,int>
     */
    private static function learned( array $exclude, array $more = [] ): array {
        $value = YSCacheEarly::storedOption( self::LEARNED_OPTION );
        $sources = [];
        foreach ( [ is_array( $value ) ? $value : [], $more ] as $list ) {
            foreach ( $list as $ip => $seen ) {
                $ip = self::canonicalIp( (string) $ip );
                if ( $ip !== '' && is_int( $seen ) && $seen > 0 && ! in_array( $ip, $exclude, true ) ) {
                    $sources[ $ip ] = max( $seen, $sources[ $ip ] ?? 0 );
                }
            }
        }
        // 排序是穩定的：先依 IP，再依時間由新到舊。
        ksort( $sources, SORT_STRING );
        arsort( $sources, SORT_NUMERIC );
        return array_slice( $sources, 0, self::MAX_CRON_SOURCES, true );
    }

    /**
     * 學內部排程來源（3.8 節）：$seen 是最近 24 小時從本機或內部網段直接呼叫 wp-cron.php、沒有帶 cookie 的位址（YSCacheGuardStats::scanLogs()）。
     * 呼叫 30 次以上的算，30 天沒再出現的移除；管理員排除的不記。drop-in 以它分辨系統排程（cron:int）與其他呼叫 wp-cron.php 的來源。
     *
     * @param array<string,array{0:int,1:int}> $seen [ IP => [ 次數, 最近一次的時間 ] ]
     */
    private static function learnCronSources( array $seen, int $now ): void {
        $regular = array_filter( $seen, static fn ( array $row ): bool => $row[0] >= self::CRON_REQUESTS );
        $sources = array_filter( self::learned( self::settings()['cron_exclude'], array_map( static fn ( array $row ): int => $row[1], $regular ) ),
            static fn ( int $time ): bool => $time > $now - self::CRON_DAYS * 86400 );
        if ( $sources !== ( YSCacheEarly::storedOption( self::LEARNED_OPTION ) ?? [] ) ) {
            self::change( self::LEARNED_OPTION, $sources, false );
        }
    }

    /** @return array{rev:int,time:int,admin:bool} */
    private static function rev(): array {
        $value = YSCacheEarly::storedOption( self::REV_OPTION );
        $value = is_array( $value ) ? $value : [];
        return [
            'rev'   => is_int( $value['rev'] ?? null ) && $value['rev'] >= 0 ? $value['rev'] : 0,
            'time'  => is_int( $value['time'] ?? null ) && $value['time'] >= 0 ? $value['time'] : 0,
            'admin' => ( $value['admin'] ?? false ) === true,
        ];
    }

    /** 寫入 configPayload() 用到的選項；結果有變才遞增 rev（例如 PHP-FPM 只是重新啟動、W 沒變時，不必重寫 config.json）。 */
    private static function change( string $option, array $value, bool $admin ): void {
        $before = self::configPayload();
        update_option( $option, $value, false );
        if ( self::configPayload() !== $before ) {
            self::bumpRev( $admin );
        }
    }

    /**
     * 遞增 rev；$admin 是這次改變是否來自管理員或命令列的動作（下一次改寫算 admin，不計入、不受一小時 6 次的上限）。先丟掉這個程序留著的值：
     * 執行很久的排程讀到 rev 之後管理員又存了一次，照舊值加一會拿到同一個號碼，ensure() 就以為 config.json 是最新的。
     */
    private static function bumpRev( bool $admin ): void {
        wp_cache_delete( self::REV_OPTION, 'options' );
        update_option( self::REV_OPTION, [ 'rev' => self::rev()['rev'] + 1, 'time' => time(), 'admin' => $admin ], false );
    }

    /** @return array{rev:int,mtime:int,hash:string,auto:int[],blocked:int,failed:int} */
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
            'failed'  => is_int( $value['failed'] ?? null ) ? $value['failed'] : 0,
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
