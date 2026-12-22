<?php
// DoS 防護的 WordPress 端（YSCacheGuard，設計 9.6 第 4、8～11 步）。這裡確認：
// - 防護資料夾：路徑規則、只在網頁請求建立（命令列不建立）、symlink、權限與擁有者檢查（3.4 節）；沒有觀察、也還沒算過快取儲存區的
//   請求（ensure()、後台提示、停用外掛）不建立儲存區、不碰任何選項。
// - config.json：結構與鍵的順序（configPayload() 的說明）、hash、同樣的設定寫兩次逐位元組相同、ensure() 只在不一致時重寫、
//   模式關閉（或設定不在自動載入的清單）時刪除 config.json（資料夾不能用時連 rev 都不讀）、永遠不碰 guard.off；改寫上限只算成功的
//   auto 與 repair，管理員（包括主設定的儲存）與命令列不受限，每小時彙總收集到的改變算自動的；被擋下的提示紀錄最多每 5 分鐘寫一次；
//   Windows 上 rename 退避重試；寫入失敗後 60 秒內不再嘗試；可能讀到舊選項的請求（rev 在它開始之後才遞增，容許遞增 rev 的主機時鐘
//   快 60 秒）不改寫也不刪除；symlink、不屬於資料夾擁有者、群組或其他人有權限的檔案重寫，這個程序建立的檔案不屬於資料夾擁有者時不用。
// - 救援：rescueOff()、rescueOn()；只有管理員與命令列能開啟觀察模式。
// - 儲存防護設定不會清除快取：YSCacheEarly::observeChanges() 與 YSCacheInvalidation::optionChanged() 都不認 ys_cache_guard*。
// - 清除紀錄：每個呼叫位置各寫一行（巢狀的清除只算一次）、觸發來源、掛勾、使用者、命令列旗標、達到 1 MB 輪替（在獨佔鎖裡重新量大小）、
//   新的鎖檔與紀錄檔是 0600、不在防護資料夾以外寫入（鎖檔或紀錄檔是 symlink 時不寫）、記過的範圍有上限。
// - 讀取器失敗標記：產生的 drop-in 在網頁子程序（php -S）裡載入會丟出例外的讀取器，標記出現（記下 drop-in 的編號）、60 秒內不重寫、
//   不建立資料夾，頁面照常交給 WordPress；儲存區是 symlink 或 junction、標記是 symlink、儲存區屬於別的使用者或 POSIX 上群組與其他人
//   有權限時不寫；錯誤處理器把 @ 壓下的警告變成例外也照常交給 WordPress；命令列不寫標記；設定頁與全站後台的提示（每個欄位都經過
//   跳脫；別的 PHP 版本留下的標記不算）。
// - 每小時彙總：只在觀察開啟時排程，排程不見了由下一個請求補回；命令列用不了資料夾時讓網頁請求的排程接手；同一時間只有一個程序在做、
//   drop-in 看到的忙碌數併入 W、兩個 PHP-FPM 共用資料庫時 W 不來回、學內部排程來源，config.json 的內容有變才遞增 rev；關閉觀察時最後
//   併一次（統計本身見 tests/guard-stats.php）。
// - 資料庫拒絕寫入時不算成功；rev 從資料庫重新讀，不用長時間的程序留著的舊值。
// - 狀態：只讀、不含金鑰；資料夾不能用的原因、drop-in 現在會不會記錄、每小時彙總是不是太久沒執行、防護自己的錯誤標記。打開分頁時的
//   彙總：間隔與時間上限（分頁、WP-CLI 見 tests/guard-admin.php）。
// - 停用外掛的清理；YS_CACHE_GUARD 為 false 時（子程序）完全不動作，讀取器失敗提示照常顯示。
// Windows 沒有 posix 擴充：以 posix_geteuid() 替身，以及 YangSheep\Cache 命名空間裡的 is_link()、fileperms()、fileowner()、rename()、
// chmod() 替身模擬 symlink、權限、擁有者與 rename 失敗，並記下設定的權限。真的連結在 Windows 以 mklink 建立（PHP 的 symlink() 要權限）。

namespace YangSheep\Cache {
    /** 測試替身：主設定（$GLOBALS['ys_settings']），沒有其他頁面快取。 */
    final class YSCache {
        public static function settings( bool $fresh = false ): array {
            return $GLOBALS['ys_settings'];
        }

        public static function usesLocalHtml( array $settings ): bool {
            return ! empty( $settings['enabled'] );
        }

        public static function hasEdgeHtml( array $settings ): bool {
            return false;
        }

        public static function blockingCache( array $settings ): string {
            return '';
        }

        public static function pathLifetime( int $lifetime, string $rules, string $path ): int {
            return $lifetime;
        }
    }

    function guard_test_key( string $path ): string {
        return str_replace( '\\', '/', $path );
    }

    /** 測試替身：$GLOBALS['fake_links'] 列出的路徑是 symlink。 */
    function is_link( $path ): bool {
        return isset( $GLOBALS['fake_links'][ guard_test_key( (string) $path ) ] ) || \is_link( $path );
    }

    /** 測試替身：$GLOBALS['fake_perms'] 列出的路徑回傳指定的權限（Windows 一律回報 0777）。 */
    function fileperms( $path ) {
        return $GLOBALS['fake_perms'][ guard_test_key( (string) $path ) ] ?? \fileperms( $path );
    }

    /**
     * 測試替身：$GLOBALS['fake_owner'] 列出的路徑屬於指定的使用者；$GLOBALS['fake_owner_inside'] 列出的資料夾裡的檔案（不含資料夾本身）
     * 都屬於指定的使用者（沒有 posix 擴充時，以 root 執行的命令列在網頁使用者的資料夾裡建立的檔案）。
     */
    function fileowner( $path ) {
        $key = guard_test_key( (string) $path );
        if ( isset( $GLOBALS['fake_owner'][ $key ] ) ) {
            return $GLOBALS['fake_owner'][ $key ];
        }
        foreach ( $GLOBALS['fake_owner_inside'] ?? [] as $folder => $owner ) {
            if ( str_starts_with( strtolower( $key ), strtolower( $folder ) . '/' ) ) {
                return $owner;
            }
        }
        return \fileowner( $path );
    }

    /** 測試替身：$GLOBALS['rename_failures'] 是 config.json 接下來 rename 失敗的次數（例如 Windows 上別的程序正開著它）；每次嘗試都記在 config_renames。 */
    function rename( string $from, string $to ): bool {
        if ( str_ends_with( guard_test_key( $to ), '/config.json' ) ) {
            $GLOBALS['config_renames'] = ( $GLOBALS['config_renames'] ?? 0 ) + 1;
            if ( ( $GLOBALS['rename_failures'] ?? 0 ) > 0 ) {
                $GLOBALS['rename_failures']--;
                return false;
            }
        }
        return \rename( $from, $to );
    }

    /**
     * 測試替身：防護資料夾不能用時（directory() 是空字串），程式不可以把檔名接在空字串後面去動磁碟根目錄的檔案。$GLOBALS['fake_files']
     * 列出的根目錄檔案看起來存在，刪除與開啟只記在 root_files，不真的去碰。
     */
    function guard_test_root( string $path ): bool {
        return preg_match( '~\A/[^/]*\z~', guard_test_key( $path ) ) === 1;
    }

    function is_file( $path ): bool {
        return isset( $GLOBALS['fake_files'][ guard_test_key( (string) $path ) ] ) || \is_file( $path );
    }

    function unlink( string $path ): bool {
        if ( guard_test_root( $path ) ) {
            $GLOBALS['root_files'][] = $path;
            return false;
        }
        return \unlink( $path );
    }

    function fopen( string $path, string $mode ) {
        if ( guard_test_root( $path ) ) {
            $GLOBALS['root_files'][] = $path;
            return false;
        }
        return \fopen( $path, $mode );
    }

    /** 測試替身：$GLOBALS['fake_readonly'] 列出的路徑不能寫入。 */
    function is_writable( string $path ): bool {
        return ! isset( $GLOBALS['fake_readonly'][ guard_test_key( $path ) ] ) && \is_writable( $path );
    }

    /** 測試替身：$GLOBALS['fake_free'] 是磁碟剩餘的 bytes（false 是查不到）；記下查的路徑。 */
    function disk_free_space( string $path ) {
        $GLOBALS['free_paths'][] = guard_test_key( $path );
        return $GLOBALS['fake_free'] ?? \disk_free_space( $path );
    }

    /** 測試替身：$GLOBALS['fake_now'] 是現在的 Unix 秒。 */
    function time(): int {
        return $GLOBALS['fake_now'] ?? \time();
    }

    /** 測試替身：$GLOBALS['clock_step'] 有值時，每讀一次時間就再快這麼多秒。 */
    function microtime( bool $float = false ) {
        if ( empty( $GLOBALS['clock_step'] ) ) {
            return \microtime( $float );
        }
        $GLOBALS['clock_ahead'] = ( $GLOBALS['clock_ahead'] ?? 0.0 ) + $GLOBALS['clock_step'];
        return \microtime( true ) + $GLOBALS['clock_ahead'];
    }

    /** 測試替身：記下 random_int() 的範圍，再照常執行。 */
    function random_int( int $min, int $max ): int {
        $GLOBALS['random_ranges'][] = [ $min, $max ];
        return \random_int( $min, $max );
    }

    /** 測試替身：記下 chmod() 設定的權限（$GLOBALS['chmods']，以路徑為鍵），再照常執行。 */
    function chmod( string $path, int $mode ): bool {
        $GLOBALS['chmods'][ guard_test_key( $path ) ] = $mode;
        return \chmod( $path, $mode );
    }
}

namespace YangSheep\Cache\Admin {
    /** 測試替身：句子以空白相連（與英文相同）。 */
    final class YSCacheAdmin {
        public static function sentences( array $sentences ): string {
            return implode( ' ', $sentences );
        }
    }
}

namespace {
    use YangSheep\Cache\Database\YSCacheSettingsRepo as Repo;
    use YangSheep\Cache\YSCacheEarly as Early;
    use YangSheep\Cache\YSCacheEarlyGuard as EarlyGuard;
    use YangSheep\Cache\YSCacheGuard as Guard;
    use YangSheep\Cache\YSCacheInvalidation as Invalidation;
    use YangSheep\Cache\YSCacheStorage as Storage;

    // 網頁子程序（php -S 以這支測試當路由器，PHP_SAPI 是 cli-server）：與 --dropin 相同，在 WordPress 載入前的位置執行產生的 drop-in，
    // 之後印出 wordpress。YS_GUARD_THROWING：裝上不看 error_reporting() 的錯誤處理器（有些 wp-config.php 或 auto_prepend_file 會裝），
    // @ 壓下的警告也變成例外。YS_GUARD_EUID：沒有 posix 擴充時定義 posix_geteuid()，模擬這個程序的使用者。
    if ( PHP_SAPI === 'cli-server' && getenv( 'YS_GUARD_DROPIN' ) ) {
        if ( getenv( 'YS_GUARD_THROWING' ) ) {
            set_error_handler( static function ( int $severity, string $message ): bool {
                throw new ErrorException( $message, 0, $severity );
            } );
        }
        if ( getenv( 'YS_GUARD_EUID' ) !== false && ! function_exists( 'posix_geteuid' ) ) {
            function posix_geteuid(): int {
                return (int) getenv( 'YS_GUARD_EUID' );
            }
        }
        define( 'ABSPATH', (string) getenv( 'YS_GUARD_ABSPATH' ) );
        include (string) getenv( 'YS_GUARD_DROPIN' );
        echo 'wordpress';
        return;
    }

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    // 子程序（命令列）：在 WordPress 載入前的位置執行產生的 drop-in（與 wp-settings.php 相同，ABSPATH 已經定義），之後印出 wordpress：
    // 代表 drop-in 沒有任何輸出，請求照常交給 WordPress。
    if ( ( $argv[1] ?? '' ) === '--dropin' ) {
        define( 'ABSPATH', (string) ( $argv[3] ?? '' ) );
        include (string) ( $argv[2] ?? '' );
        echo 'wordpress';
        exit( 0 );
    }

    // 子程序：另一個正在輪替清除紀錄的程序。拿著 purges.lock 的鎖，告訴父程序之後把 purges.tsv 改名成 .1、寫一行新的紀錄，再放開鎖。
    // 它只拿共用鎖（LOCK_SH）：父程序要拿獨佔鎖才會等它放開；父程序也拿共用鎖的話兩者同時進入，測試就分得出來。
    if ( ( $argv[1] ?? '' ) === '--rotate' ) {
        $folder = (string) ( $argv[2] ?? '' );
        $lock = fopen( $folder . '/purges.lock', 'c' );
        flock( $lock, LOCK_SH );
        fwrite( STDOUT, "locked\n" );
        fflush( STDOUT );
        usleep( 500000 );
        rename( $folder . '/purges.tsv', $folder . '/purges.tsv.1' );
        file_put_contents( $folder . '/purges.tsv', "1765000000000\tsite\tother-process\t-\t0\t0\n" );
        flock( $lock, LOCK_UN );
        fclose( $lock );
        exit( 0 );
    }
    $disabled = ( $argv[1] ?? '' ) === '--disabled';

    // 宣告放在條件裡，PHP 不會提前登記：有真正的 posix 擴充時用它，fake_owner 改成別的使用者。
    if ( ! function_exists( 'posix_geteuid' ) ) {
        function posix_geteuid(): int {
            return 0;
        }
    }

    set_error_handler( static function ( int $severity, string $message, string $file = '', int $line = 0 ): bool {
        if ( ! ( error_reporting() & $severity ) ) {
            return false;
        }
        throw new ErrorException( $message, 0, $severity, $file, $line );
    } );

    function home_url( string $path = '' ): string {
        return 'https://store.example.test' . ( $GLOBALS['home_url_prefix'] ?? '' ) . $path;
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
        return 'guard-wp-fixture-' . $scope;
    }

    function is_multisite(): bool {
        return false;
    }

    function apply_filters( string $hook, $value, ...$args ) {
        return array_key_exists( $hook, $GLOBALS['filters'] ?? [] ) ? $GLOBALS['filters'][ $hook ] : $value;
    }

    function maybe_serialize( $value ) {
        return is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value;
    }

    function maybe_unserialize( $value ) {
        if ( ! is_string( $value ) || $value === '' ) {
            return $value;
        }
        $result = @unserialize( $value, [ 'allowed_classes' => false ] );
        return $result === false && $value !== 'b:0;' ? $value : $result;
    }

    /** 與 WordPress 相同：自動載入的選項以資料庫的原值（序列化過）放在 alloptions。 */
    function wp_load_alloptions(): array {
        return $GLOBALS['alloptions'] ?? [];
    }

    /** 經過 option_<名稱> 篩選器（$GLOBALS['option_filters']）的讀取，記在 option_reads。 */
    function get_option( string $name, $default = false ) {
        $GLOBALS['option_reads'][] = $name;
        if ( array_key_exists( $name, $GLOBALS['alloptions'] ?? [] ) ) {
            $value = maybe_unserialize( $GLOBALS['alloptions'][ $name ] );
        } elseif ( array_key_exists( $name, $GLOBALS['options'] ?? [] ) ) {
            $value = $GLOBALS['options'][ $name ];
        } else {
            return $default;
        }
        $filter = $GLOBALS['option_filters'][ $name ] ?? null;
        return is_callable( $filter ) ? $filter( $value ) : $value;
    }

    function wp_prime_option_caches( array $names ): void {
        $GLOBALS['primed'][] = $names;
    }

    /**
     * 選項快取：與 WordPress 相同存序列化過的原值，與「資料庫」一致；$GLOBALS['stale_cache'] 列出的是這個程序先前讀過、別的程序已經改掉的舊值
     * （長時間執行的排程），刪掉快取之後才讀得到新的。
     */
    function wp_cache_get( string $key, string $group = '' ) {
        if ( $group === 'options' && isset( $GLOBALS['stale_cache'][ $key ] ) ) {
            return maybe_serialize( $GLOBALS['stale_cache'][ $key ] );
        }
        if ( $group !== 'options' || ! array_key_exists( $key, $GLOBALS['options'] ?? [] ) ) {
            return false;
        }
        return maybe_serialize( $GLOBALS['options'][ $key ] );
    }

    function wp_cache_delete( string $key, string $group = '' ): bool {
        if ( $group === 'options' ) {
            unset( $GLOBALS['stale_cache'][ $key ] );
        }
        return true;
    }

    /**
     * 與 WordPress 相同：值沒變不寫入；寫入後觸發 added_option 或 updated_option。自動載入旗標記在 autoload。$GLOBALS['database_down'] 為真時
     * 資料庫拒絕寫入：只回傳 false，不丟例外。
     */
    function update_option( string $name, $value, $autoload = null ): bool {
        if ( ! empty( $GLOBALS['database_down'] ) ) {
            return false;
        }
        unset( $GLOBALS['stale_cache'][ $name ] );
        $exists = array_key_exists( $name, $GLOBALS['options'] ?? [] );
        $old = $exists ? $GLOBALS['options'][ $name ] : false;
        if ( $exists && $old === $value ) {
            return false;
        }
        $GLOBALS['options'][ $name ] = $value;
        $GLOBALS['option_writes'][] = $name;
        $GLOBALS['autoload'][ $name ] = $autoload;
        if ( $autoload === true ) {
            $GLOBALS['alloptions'][ $name ] = maybe_serialize( $value );
        } else {
            unset( $GLOBALS['alloptions'][ $name ] );
        }
        if ( $exists ) {
            run_hook( 'updated_option', [ $name, $old, $value ] );
        } else {
            run_hook( 'added_option', [ $name, $value ] );
        }
        return true;
    }

    function delete_option( string $name ): bool {
        if ( ! array_key_exists( $name, $GLOBALS['options'] ?? [] ) ) {
            return false;
        }
        unset( $GLOBALS['options'][ $name ], $GLOBALS['alloptions'][ $name ] );
        $GLOBALS['option_writes'][] = $name;
        run_hook( 'deleted_option', [ $name ] );
        return true;
    }

    /** 與 WordPress 6.4 起相同：只改自動載入旗標（選項不存在時回傳 false），alloptions 跟著更新。 */
    function wp_set_option_autoload( string $name, $autoload ): bool {
        if ( ! array_key_exists( $name, $GLOBALS['options'] ?? [] ) ) {
            return false;
        }
        $GLOBALS['autoload'][ $name ] = (bool) $autoload;
        if ( $autoload ) {
            $GLOBALS['alloptions'][ $name ] = maybe_serialize( $GLOBALS['options'][ $name ] );
        } else {
            unset( $GLOBALS['alloptions'][ $name ] );
        }
        return true;
    }

    /** 直接改「資料庫」，不經過 update_option()（例如另一個程序改了設定）。 */
    function guard_store( string $name, $value, bool $autoload = false ): void {
        $GLOBALS['options'][ $name ] = $value;
        if ( $autoload ) {
            $GLOBALS['alloptions'][ $name ] = maybe_serialize( $value );
        }
    }

    function add_action( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
        $GLOBALS['hooks'][ $hook ][] = [ $callback, $accepted, $priority ];
        return true;
    }

    function add_filter( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
        return add_action( $hook, $callback, $priority, $accepted );
    }

    function do_action( string $hook, ...$args ): void {
        $GLOBALS['actions'][] = $hook;
        run_hook( $hook, $args );
    }

    /** 與 WordPress 相同：執行掛勾期間 current_filter() 是它的名稱。 */
    function run_hook( string $hook, array $args ): void {
        $GLOBALS['filter_stack'][] = $hook;
        try {
            foreach ( $GLOBALS['hooks'][ $hook ] ?? [] as [ $callback, $accepted ] ) {
                $callback( ...array_slice( $args, 0, $accepted ) );
            }
        } finally {
            array_pop( $GLOBALS['filter_stack'] );
        }
    }

    /** 在某個掛勾裡執行（例如 shutdown 的清除、init 的同步）。 */
    function in_hook( string $hook, callable $callback ) {
        $GLOBALS['filter_stack'][] = $hook;
        try {
            return $callback();
        } finally {
            array_pop( $GLOBALS['filter_stack'] );
        }
    }

    function current_filter() {
        $stack = $GLOBALS['filter_stack'] ?? [];
        return $stack === [] ? false : end( $stack );
    }

    function doing_action( string $hook = '' ): bool {
        return in_array( $hook, $GLOBALS['filter_stack'] ?? [], true );
    }

    function did_action( string $hook ): int {
        return $GLOBALS['did_actions'][ $hook ] ?? 0;
    }

    function is_admin(): bool {
        return false;
    }

    function current_user_can( string $capability ): bool {
        return $GLOBALS['can'] ?? true;
    }

    function get_current_user_id(): int {
        return $GLOBALS['user_id'] ?? 0;
    }

    /** 測試替身：Polylang 的 language 分類沒有公開的彙整頁。 */
    /** @return object|false */
    function get_taxonomy( string $taxonomy ) {
        return false;
    }
    function is_taxonomy_viewable( string $taxonomy ): bool {
        return false;
    }

    function get_current_screen() {
        return isset( $GLOBALS['screen'] ) ? (object) [ 'id' => $GLOBALS['screen'] ] : null;
    }

    /** $GLOBALS['admin_url_tail'] 接在後面：篩選器改過、含特殊字元的網址。 */
    function admin_url( string $path = '' ): string {
        return 'https://store.example.test/wp-admin/' . $path . ( $GLOBALS['admin_url_tail'] ?? '' );
    }

    function esc_html( $text ): string {
        return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
    }

    function esc_url( $url ): string {
        return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
    }

    function __( string $text, string $domain = 'default' ): string {
        return $text;
    }

    function esc_html__( string $text, string $domain = 'default' ): string {
        return esc_html( $text );
    }

    function _x( string $text, string $context, string $domain = 'default' ): string {
        return $text;
    }

    /** 排程：$GLOBALS['cron'] 是 [ 掛勾 => [ 時間, 週期 ] ]；cron_reads 是查了幾次。 */
    function wp_next_scheduled( string $hook ) {
        $GLOBALS['cron_reads'] = ( $GLOBALS['cron_reads'] ?? 0 ) + 1;
        return $GLOBALS['cron'][ $hook ][0] ?? false;
    }

    function wp_schedule_event( int $time, string $recurrence, string $hook ): bool {
        $GLOBALS['cron'][ $hook ] = [ $time, $recurrence ];
        return true;
    }

    function wp_clear_scheduled_hook( string $hook ): int {
        $GLOBALS['cleared_hooks'][] = $hook;
        unset( $GLOBALS['cron'][ $hook ] );
        return 0;
    }

    function wp_date( string $format, ?int $timestamp = null ) {
        return gmdate( $format, $timestamp ?? time() );
    }

    function wp_json_encode( $data ) {
        return json_encode( $data );
    }

    function wp_generate_uuid4(): string {
        return bin2hex( random_bytes( 16 ) );
    }

    /** 測試替身：文章物件（只帶這些測試用到的欄位）。 */
    final class WP_Post {
        public int $ID = 0;
        public string $post_type = 'page';
        public string $post_name = '';
        public string $post_status = 'publish';

        public function __construct( array $fields ) {
            foreach ( $fields as $name => $value ) {
                $this->$name = $value;
            }
        }
    }

    function get_post( $id ) {
        return $GLOBALS['posts'][ (int) $id ] ?? null;
    }

    /** 測試替身：上層頁面 ID，由近到遠（$GLOBALS['ancestors']，以頁面 ID 為鍵）。 */
    function get_post_ancestors( $post ): array {
        return $GLOBALS['ancestors'][ $post->ID ] ?? [];
    }

    /** 測試替身：$wpdb 只需要 YS CACHE 設定表的 replace()。 */
    final class GuardTestDb {
        public string $prefix = 'wp_';
        public array $rows = [];

        public function replace( string $table, array $data ) {
            $this->rows[ (string) $data['setting_name'] ] = (string) $data['setting_value'];
            return 1;
        }
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
        }
    }

    function set_static( string $class, string $property, $value ): void {
        $reflection = new ReflectionProperty( $class, $property );
        if ( PHP_VERSION_ID < 80100 ) {
            $reflection->setAccessible( true );
        }
        $reflection->setValue( null, $value );
    }

    function get_static( string $class, string $property ) {
        $reflection = new ReflectionProperty( $class, $property );
        if ( PHP_VERSION_ID < 80100 ) {
            $reflection->setAccessible( true );
        }
        return $reflection->getValue();
    }

    /**
     * 新的網頁請求：在目前為止所有的 rev 遞增之後才開始（REQUEST_TIME 比現在晚一秒），執行 init 優先序 1 的 ensure()。
     * rev 在請求開始之後才遞增時，ensure() 把這個請求當成可能讀到舊選項的請求，不改寫也不刪除。
     */
    function guard_request(): void {
        $_SERVER['REQUEST_TIME'] = time() + 1;
        Guard::ensure();
    }

    /**
     * 網頁子程序：php -S 以這支測試當路由器，每個請求執行一次產生的 drop-in（PHP_SAPI 是 cli-server，代表網頁請求）。
     * $extra 是另外的環境變數（YS_GUARD_THROWING、YS_GUARD_EUID，見路由器）。回傳 [ 程序, 位址, 管線 ]，用完以 stop_web() 結束。
     */
    function start_web( string $dropin, string $log, array $extra = [] ): array {
        $probe = stream_socket_server( 'tcp://127.0.0.1:0' );
        if ( ! $probe ) {
            throw new RuntimeException( 'Could not reserve a local port.' );
        }
        $address = stream_socket_get_name( $probe, false );
        fclose( $probe );
        $environment = array_merge( getenv(), [ 'YS_GUARD_DROPIN' => $dropin, 'YS_GUARD_ABSPATH' => ABSPATH ], $extra );
        // 內建伺服器不受 opcache.enable_cli 限制：關掉 OPcache，否則請求之間換掉的讀取器在 revalidate_freq 秒內仍是舊的編譯結果。
        $process = proc_open( [ PHP_BINARY, '-d', 'opcache.enable=0', '-S', $address, __FILE__ ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $log, 'a' ], 2 => [ 'file', $log, 'a' ] ],
            $pipes, __DIR__, $environment );
        if ( ! is_resource( $process ) ) {
            throw new RuntimeException( 'Could not start the PHP web server.' );
        }
        $server = [ $process, $address, $pipes ];
        for ( $attempt = 0; $attempt < 100; $attempt++ ) {
            $socket = @stream_socket_client( 'tcp://' . $address, $code, $error, 0.1 );
            if ( $socket ) {
                fclose( $socket );
                return $server;
            }
            usleep( 50000 );
        }
        stop_web( $server );
        throw new RuntimeException( "The PHP web server did not start:\n" . (string) @file_get_contents( $log ) );
    }

    function stop_web( array $server ): void {
        [ $process, , $pipes ] = $server;
        if ( is_resource( $process ) ) {
            fclose( $pipes[0] );
            proc_terminate( $process );
            proc_close( $process );
        }
    }

    /** 對網頁子程序發一個請求，回傳內容（drop-in 交給 WordPress 時是 wordpress）。 */
    function web_get( array $server ): string {
        $context = stream_context_create( [ 'http' => [ 'timeout' => 10, 'ignore_errors' => true ] ] );
        return (string) @file_get_contents( 'http://' . $server[1] . '/', false, $context );
    }

    /** 以另一個 PHP 程序（不經過命令列殼層）執行，回傳 [ 結束碼, 輸出 ]。 */
    function run_php( array $arguments ): array {
        $process = proc_open( array_merge( [ PHP_BINARY ], $arguments ), [ 1 => [ 'pipe', 'w' ], 2 => [ 'redirect', 1 ] ], $pipes, __DIR__ );
        if ( ! is_resource( $process ) ) {
            throw new RuntimeException( 'Could not start a PHP process.' );
        }
        $output = (string) stream_get_contents( $pipes[1] );
        fclose( $pipes[1] );
        return [ proc_close( $process ), $output ];
    }

    /** 只走進真的資料夾：symlink 與 Windows 的 junction（lstat 的類型是 0）只刪掉連結本身（資料夾的連結在 Windows 以 rmdir 刪除）。 */
    function remove_tree( string $path ): void {
        clearstatcache();
        $stat = @lstat( $path );
        if ( $stat === false ) {
            return;
        }
        if ( ( $stat['mode'] & 0170000 ) === 0040000 ) {
            foreach ( scandir( $path ) ?: [] as $name ) {
                if ( $name !== '.' && $name !== '..' ) {
                    remove_tree( $path . '/' . $name );
                }
            }
            @rmdir( $path );
        } else {
            guard_unlink( $path );
        }
    }

    /**
     * 建立連結 $link → $target：$kind 是 file、dir（symlink）或 junction（只有 Windows）。PHP 的 symlink() 在 Windows 要權限，
     * 改以 mklink 建立（/D 是資料夾的 symlink，/J 是 junction，不要權限）。建立不了時回傳 false，呼叫端略過那一項檢查。
     */
    function guard_link( string $target, string $link, string $kind ): bool {
        if ( $kind !== 'junction' && @symlink( $target, $link ) ) {
            return true;
        }
        if ( DIRECTORY_SEPARATOR !== '\\' ) {
            return false;
        }
        $flag = [ 'file' => '', 'dir' => '/D ', 'junction' => '/J ' ][ $kind ];
        exec( 'mklink ' . $flag . escapeshellarg( str_replace( '/', '\\', $link ) ) . ' ' . escapeshellarg( str_replace( '/', '\\', $target ) ) . ' 2>NUL',
            $output, $code );
        clearstatcache();
        return $code === 0 && is_array( @lstat( $link ) );
    }

    /** 刪掉檔案或連結（Windows 上資料夾的 symlink 與 junction 要用 rmdir）。 */
    function guard_unlink( string $path ): void {
        if ( ! @unlink( $path ) ) {
            @rmdir( $path );
        }
        clearstatcache();
    }

    function key_of( string $path ): string {
        return str_replace( '\\', '/', $path );
    }

    /** purges.tsv 的每一行去掉時間欄；時間欄必須是 epoch 毫秒。 */
    function guard_purges( string $file ): array {
        $rows = [];
        foreach ( is_file( $file ) ? ( file( $file, FILE_IGNORE_NEW_LINES ) ?: [] ) : [] as $line ) {
            $fields = explode( "\t", $line );
            if ( count( $fields ) !== 6 || preg_match( '~\A[0-9]{13}\z~', $fields[0] ) !== 1 ) {
                throw new RuntimeException( 'Malformed purge line: ' . $line );
            }
            $rows[] = array_slice( $fields, 1 );
        }
        return $rows;
    }

    function guard_state(): array {
        return (array) ( $GLOBALS['options'][ Guard::STATE_OPTION ] ?? [] );
    }

    /** 改寫上限的紀錄：直接改「資料庫」。 */
    function guard_set_auto( array $times ): void {
        $state = guard_state();
        $state['auto'] = $times;
        $state['blocked'] = 0;
        guard_store( Guard::STATE_OPTION, $state );
    }

    function guard_notices(): string {
        ob_start();
        Guard::notices();
        return (string) ob_get_clean();
    }

    function site_purges(): int {
        return count( array_keys( $GLOBALS['actions'] ?? [], 'ys_cache_purged_all', true ) );
    }

    // 讀取器的替身：被呼叫時丟出例外（讀取器與 drop-in 版本不一致）；語法錯誤（在 PHP 8.0 載入 PHP 8.1 的語法）；訊息有 305 bytes，
    // 開頭是無效的 UTF-8，第 300 個 byte 切在中文字中間。
    $readerThrows = "<?php\nreturn static function ( array \$config ): void {\n    throw new \\RuntimeException( 'Reader exploded for the guard test' );\n};\n";
    $readerBroken = "<?php\nreturn static fn ( array \$config ) => ;\n";
    $readerLong = "<?php\nreturn static function ( array \$config ): void {\n    throw new \\RuntimeException( \"\\xff\" . str_repeat( 'a', 298 ) . '訂單' );\n};\n";

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-guard-test-' . bin2hex( random_bytes( 8 ) );
    define( 'ABSPATH', $root . '/public/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    define( 'YS_CACHE_STORAGE_ROOT', $root . '/storage' );
    // 外掛資料夾的替身：產生的 drop-in 指向這裡的讀取器（會丟出例外），程式本身從這個儲存庫載入。
    define( 'YS_CACHE_DIR', $root . '/plugin/' );
    define( 'YS_CACHE_VERSION', '0.0.0-guard-test' );
    define( 'WP_CACHE', true );
    define( 'COOKIEHASH', md5( 'https://store.example.test' ) );
    define( 'LOGGED_IN_COOKIE', 'wordpress_logged_in_' . COOKIEHASH );
    define( 'DAY_IN_SECONDS', 86400 );
    if ( $disabled ) {
        define( 'YS_CACHE_GUARD', false );
    }
    $_SERVER['DOCUMENT_ROOT'] = ABSPATH;
    if ( ! mkdir( WP_CONTENT_DIR, 0700, true ) || ! mkdir( YS_CACHE_STORAGE_ROOT, 0700 ) || ! mkdir( YS_CACHE_DIR . 'templates', 0700, true ) ) {
        throw new RuntimeException( 'Could not set up isolated fixture directories.' );
    }
    file_put_contents( YS_CACHE_DIR . 'templates/early-cache.php', $readerThrows );
    $repository = dirname( __DIR__ ) . '/';
    $GLOBALS['wpdb'] = new GuardTestDb();
    $GLOBALS['ys_settings'] = [ 'enabled' => true, 'early' => true, 'auto_purge' => true ];

    try {
        foreach ( [ 'YSCacheStorage', 'YSCacheEarlyStore', 'YSCacheEarlyRequest', 'YSCacheEarly', 'YSCacheInvalidation', 'YSCacheEmptyCart',
            'YSCacheIntegrations', 'YSCacheAliases', 'Database/YSCacheSettingsRepo', 'YSCacheEarlyGuard', 'YSCacheGuard', 'YSCacheGuardStats' ] as $file ) {
            require $repository . 'src/' . $file . '.php';
        }
        // 這支測試在命令列執行，但模擬網頁請求（命令列的部分另外切換）。
        set_static( Storage::class, 'sapi', 'fpm-fcgi' );
        set_static( EarlyGuard::class, 'fpm', static function () {
            return $GLOBALS['fpm_status'] ?? false;
        } );
        $early = Early::directory();
        expect_same( true, $early !== '', 'The fixture storage area is usable' );
        // 3.4 節的路徑規則，與 drop-in 端相同。
        $guardDir = dirname( $early, 2 ) . '/' . basename( dirname( $early ) ) . '-guard';
        $config = $guardDir . '/config.json';
        $off = $guardDir . '/guard.off';
        $purges = $guardDir . '/purges.tsv';
        $marker = dirname( $early ) . '/early-reader-error.json';

        if ( $disabled ) {
            // YS_CACHE_GUARD 為 false：完全不動作（不註冊 ensure、不建立資料夾、不寫 config、不記清除），讀取器失敗的提示照常。
            Guard::register();
            expect_same( [ 'admin_notices' ], array_keys( $GLOBALS['hooks'] ?? [] ), 'Only the reader-failure notice is registered' );
            // 讀取器失敗的提示只在 drop-in 是 YS CACHE 的時候顯示：先接上 drop-in（改寫 drop-in 的 touch() 也不動作）。
            file_put_contents( WP_CONTENT_DIR . '/advanced-cache.php', '' );
            expect_same( true, Early::sync( $GLOBALS['ys_settings'] ), 'Attach the drop-in' );
            guard_store( Guard::OPTION, [ 'mode' => 'observe' ], true );
            $GLOBALS['option_writes'] = [];
            Guard::ensure();
            Guard::notePurge( 'site', 'settings' );
            Guard::touch();
            Guard::schedule();
            mkdir( $guardDir );
            Guard::hourly();
            expect_same( [ [], [], [ '.', '..' ] ], [ $GLOBALS['cron'] ?? [], $GLOBALS['cleared_hooks'] ?? [], scandir( $guardDir ) ], 'No hourly rollup' );
            rmdir( $guardDir );
            expect_same( [ false, false, false ], [ Guard::saveSettings( [ 'mode' => 'observe' ], 'admin' ), Guard::writeConfig( 'admin' ), Guard::rescueOn() ],
                'Nothing can turn the guard on' );
            expect_same( [ false, [] ], [ file_exists( $guardDir ), $GLOBALS['option_writes'] ], 'No folder and no option write' );
            file_put_contents( $marker, json_encode( [ 't' => time(), 'dropin' => Early::dropinId( (string) file_get_contents( WP_CONTENT_DIR . '/advanced-cache.php' ) ),
                'class' => 'ParseError', 'message' => 'syntax error', 'file' => 'early-cache.php', 'line' => 12, 'php' => PHP_VERSION ] ) );
            expect_same( true, str_contains( guard_notices(), 'The early cache reader failed to load' ), 'The reader-failure notice does not depend on the guard' );
            echo "YS_CACHE_GUARD false keeps the guard inert.\n";
            // return（不是 exit）：finally 照樣刪掉這個子程序的暫存目錄。
            return;
        }

        Early::observeChanges();
        $invalidation = new Invalidation( static function (): void {
            $GLOBALS['content_purges'] = ( $GLOBALS['content_purges'] ?? 0 ) + 1;
            Repo::invalidate();
        } );
        $invalidation->register();
        Guard::register();
        expect_same( [ [ [ Guard::class, 'ensure' ], 0, 1 ] ], $GLOBALS['hooks']['init'] ?? null, 'ensure() runs on init priority 1' );
        expect_same( [ [ [ Guard::class, 'hourly' ], 0, 10 ] ], $GLOBALS['hooks'][ Guard::HOURLY_HOOK ] ?? null, 'hourly() runs on its own event' );
        expect_same( true, in_array( [ [ Guard::class, 'notices' ], 1, 10 ], $GLOBALS['hooks']['admin_notices'] ?? [], true ), 'The notices are registered' );

        // 一、沒有設定：觀察模式關閉，網頁請求的 ensure() 不建立資料夾、不查詢也不寫入任何選項；清除紀錄與 touch() 也不動作。
        expect_same( [ 'mode' => 'off', 'workers' => 0, 'cron_sources' => [], 'cron_exclude' => [], 'cf_ranges' => [], 'tele_routes' => [], 'tele_actions' => [] ],
            Guard::settings(), 'Observation is off by default' );
        $GLOBALS['option_reads'] = [];
        $GLOBALS['option_writes'] = [];
        $GLOBALS['primed'] = [];
        Guard::ensure();
        Guard::setTrigger( 'cpfence_settings' );
        Guard::notePurge( 'site', 'settings' );
        Guard::touch();
        expect_same( [ false, [], [], [] ], [ file_exists( $guardDir ), $GLOBALS['option_reads'], $GLOBALS['option_writes'], $GLOBALS['primed'] ],
            'A site without observation pays nothing: no folder, no option query and no write' );
        // drop-in 不是 YS CACHE 的網站（快取關閉、HTML 交給其他快取）：maybeUpgrade() 不算早期儲存區，儲存區也可能根本不存在（tmpfs 的
        // /tmp 重開機後）。ensure()、後台提示與停用外掛找資料夾都只算位置（YSCacheStorage::location()），不建立儲存區、不寫
        // ys_cache_web_store，也不查詢任何選項。
        remove_tree( dirname( $early ) );
        set_static( Early::class, 'directory', null );
        set_static( Storage::class, 'webChecked', false );
        unset( $GLOBALS['options'][ Storage::WEB_OPTION ], $GLOBALS['alloptions'][ Storage::WEB_OPTION ] );
        $storage = scandir( YS_CACHE_STORAGE_ROOT );
        $GLOBALS['option_reads'] = [];
        Guard::ensure();
        $html = guard_notices();
        Guard::deactivate();
        expect_same( [ $storage, '', [], [], [] ], [ scandir( YS_CACHE_STORAGE_ROOT ), $html, $GLOBALS['option_reads'], $GLOBALS['option_writes'], $GLOBALS['primed'] ],
            'Without the storage area computed, the guard and its notices create no storage area and touch no option' );
        // 儲存區由快取本身照常建立，位置相同。早期儲存區留到第十節接上 drop-in 時才算：之前的防護資料夾都由 location() 推導。
        expect_same( dirname( $early ), Storage::directory(), 'The cache creates its storage area where it was' );

        // 二、防護資料夾：命令列不建立；網頁請求建立；symlink、權限過寬、擁有者不同、路徑上是檔案都不可用。
        set_static( Storage::class, 'sapi', 'cli' );
        expect_same( [ '', false ], [ Guard::directory( true ), file_exists( $guardDir ) ], 'A command-line request never creates the folder' );
        set_static( Storage::class, 'sapi', 'fpm-fcgi' );
        expect_same( [ '', false ], [ Guard::directory(), file_exists( $guardDir ) ], 'Looking the folder up does not create it' );
        expect_same( [ $guardDir, true ], [ Guard::directory( true ), is_dir( $guardDir ) ], 'A web request creates the folder next to the storage area' );
        if ( DIRECTORY_SEPARATOR === '/' ) {
            expect_same( 0700, fileperms( $guardDir ) & 0777, 'The folder is private' );
        }
        $GLOBALS['fake_links'][ key_of( $guardDir ) ] = true;
        expect_same( '', Guard::directory( true ), 'A symlinked folder is refused' );
        unset( $GLOBALS['fake_links'] );
        set_static( Guard::class, 'separator', '/' );
        $GLOBALS['fake_perms'][ key_of( $guardDir ) ] = 040750;
        expect_same( '', Guard::directory(), 'A folder that others may read is refused on POSIX hosts' );
        $GLOBALS['fake_perms'][ key_of( $guardDir ) ] = 040701;
        expect_same( '', Guard::directory(), 'A folder that others may enter is refused on POSIX hosts' );
        $GLOBALS['fake_perms'][ key_of( $guardDir ) ] = 040700;
        expect_same( $guardDir, Guard::directory(), 'A private folder is accepted' );
        set_static( Guard::class, 'separator', '\\' );
        $GLOBALS['fake_perms'][ key_of( $guardDir ) ] = 040777;
        expect_same( $guardDir, Guard::directory(), 'Windows reports every folder as 0777, so the mode is not checked there' );
        unset( $GLOBALS['fake_perms'] );
        set_static( Guard::class, 'separator', null );
        $GLOBALS['fake_owner'][ key_of( $guardDir ) ] = posix_geteuid() + 1;
        expect_same( '', Guard::directory(), 'A folder that belongs to another user is refused' );
        unset( $GLOBALS['fake_owner'] );
        rmdir( $guardDir );
        file_put_contents( $guardDir, '' );
        expect_same( '', Guard::directory( true ), 'A file at the folder path is refused' );
        unlink( $guardDir );

        // 三、開啟觀察：只有管理員（manage_options）與命令列能開，自動來源、沒有權限的使用者、假裝成命令列的網頁請求都不行。
        $GLOBALS['can'] = false;
        expect_same( [ false, 'off' ], [ Guard::saveSettings( [ 'mode' => 'observe' ], 'admin' ), Guard::settings()['mode'] ],
            'A user without manage_options cannot turn observation on' );
        $GLOBALS['can'] = true;
        expect_same( [ false, false, false, false, 'off' ], [ Guard::saveSettings( [ 'mode' => 'observe' ], 'auto' ), Guard::saveSettings( [ 'mode' => 'observe' ], 'repair' ),
            Guard::saveSettings( [ 'mode' => 'observe' ], 'cli' ), Guard::saveSettings( [ 'mode' => 'observe' ], 'bogus' ), Guard::settings()['mode'] ],
            'Automatic sources and a web request that claims to be the command line cannot turn observation on' );
        expect_same( false, file_exists( $guardDir ), 'Refused saves create nothing' );
        // 執行期的值只取已存的資料：未經篩選的外掛清單、頁面 ID 的原值（option_ 篩選器改成別頁也不理會）、post_name 鏈、固定網址前綴。
        guard_store( 'active_plugins', [ 'woocommerce/woocommerce.php', 'ys-cart/ys-cart.php', 'translatepress-multilingual/index.php', 'ys-cache/ys-cache.php' ], true );
        guard_store( 'trp_settings', [ 'default-language' => 'zh_TW', 'add-subdirectory-to-default-language' => 'no',
            'url-slugs' => [ 'zh_TW' => 'zh', 'en_US' => 'EN', 'ja' => 'ja', 'fr_FR' => 'bad slug!' ] ], true );
        guard_store( 'woocommerce_cart_page_id', '7', true );
        guard_store( 'woocommerce_checkout_page_id', '8', true );
        guard_store( 'woocommerce_myaccount_page_id', '9', true );
        guard_store( 'woocommerce_shop_page_id', '6', true );
        guard_store( 'ys_ec_page_thankyou_id', '11' );
        guard_store( 'woocommerce_permalinks', [ 'product_base' => '/shop/%product_cat%/', 'category_base' => 'Product-Category', 'tag_base' => '' ], true );
        guard_store( 'woocommerce_checkout_order_received_endpoint', 'Order-Received', true );
        guard_store( 'WPLANG', 'zh_TW', true );
        $GLOBALS['option_filters']['woocommerce_cart_page_id'] = static fn () => '6';
        $GLOBALS['posts'] = [
            6  => new WP_Post( [ 'ID' => 6, 'post_name' => 'shop' ] ),
            7  => new WP_Post( [ 'ID' => 7, 'post_name' => 'cart' ] ),
            8  => new WP_Post( [ 'ID' => 8, 'post_name' => '%e7%b5%90%e5%b8%b3' ] ),
            9  => new WP_Post( [ 'ID' => 9, 'post_name' => 'my-account' ] ),
            10 => new WP_Post( [ 'ID' => 10, 'post_name' => 'store' ] ),
            11 => new WP_Post( [ 'ID' => 11, 'post_name' => 'thankyou' ] ),
        ];
        $GLOBALS['ancestors'] = [ 8 => [ 10 ], 11 => [ 8, 10 ] ];
        $GLOBALS['fpm_status'] = [ 'pool' => 'www', 'process manager' => 'dynamic', 'start time' => 1765000000, 'total processes' => 5,
            'max active processes' => 6, 'max children reached' => 0, 'procs' => [] ];
        // Cloudflare 範圍：IPv4 對應的 IPv6 範圍寫成 IPv4（前綴減 96），主機位元歸零，重複的只留一個。遙測路由：貼上 /wp-json/…、?rest_route=…
        // 或完整網址都存成 wp-json/ 之後、解碼後的小寫路由；從開發者工具複製的網址帶的查詢字串與片段不算。
        expect_same( true, Guard::saveSettings( [ 'mode' => 'observe', 'workers' => '8', 'cron_sources' => "10.169.0.69\n127.0.0.1 bogus, ::ffff:10.0.0.5\n10.169.0.69",
            'cron_exclude' => '10.9.9.9 bogus', 'cf_ranges' => [ '2400:cb00::/32', '173.245.48.0/20', '10.0.0.0/33', '0.0.0.0/7', '2000::/15', 'x',
            '::ffff:173.245.48.0/116', '103.21.244.9/22', '2400:cb00::1/32', '::ffff:10.0.0.0/100', '::ffff:198.41.128.0/113' ],
            'tele_routes' => [ 'PYS/v1/Events', 'pys-facebook/v1/event', 'bad route', 'single', '/wp-json/pys/v1/collect', '?rest_route=%2FPYS%2Fv1%2Ftrack%2F', '/wp-json/',
            'https://store.example.test/en/wp-json/pys/v1/lead/', 'https://store.example.test/zh/wp-json/pys/v1/query/?x=1&y=%2F', '/wp-json/pys/v1/frag#top' ],
            'tele_actions' => [ 'pys_api_event', 'bad action!' ] ], 'admin' ), 'An administrator turns observation on' );
        expect_same( [ '10.9.9.9' ], Guard::settings()['cron_exclude'], 'Learned cron sources the administrator removed' );
        expect_same( true, is_file( $config ), 'Turning it on writes config.json' );
        expect_same( [ true, false, false, false, false ], [ $GLOBALS['autoload'][ Guard::OPTION ], $GLOBALS['autoload'][ Guard::REV_OPTION ],
            $GLOBALS['autoload'][ Guard::STATE_OPTION ], $GLOBALS['autoload'][ Guard::SECRET_OPTION ], $GLOBALS['autoload'][ Guard::RUNTIME_OPTION ] ],
            'Only the administrator settings are autoloaded' );
        $bytes = (string) file_get_contents( $config );
        // config.json 的驗證方式（configPayload() 的說明）：結尾是 hash 成員，hash 是去掉它之後的內容的 sha256。
        expect_same( 1, preg_match( '~,"hash":"([0-9a-f]{64})"\}\z~', $bytes, $hash ), 'config.json ends with the hash member' );
        $body = substr( $bytes, 0, -strlen( $hash[0] ) ) . '}';
        expect_same( hash( 'sha256', $body ), $hash[1], 'The hash is the sha256 of the file without the hash member' );
        $decoded = json_decode( $body, true );
        expect_same( [ 'v', 'rev', 'written', 'mode', 'workers', 'workers_src', 'slots', 'secret', 'salt_fp', 'woo_cookie', 'woo_handler', 'login_cookie', 'locale',
            'lang_prefixes', 'paths', 'endpoints', 'cron_sources', 'cf_ranges', 'tele_routes', 'tele_actions' ], array_keys( $decoded ), 'The documented keys in the documented order' );
        expect_same( $decoded, Guard::configPayload(), 'The file is exactly the payload' );
        expect_same( 1, preg_match( '~\A\{[\x20-\x7e]+\}\z~', $bytes ), 'One line of printable ASCII' );
        expect_same( [ 1, 'observe', 8, 'manual', 12 ], [ $decoded['v'], $decoded['mode'], $decoded['workers'], $decoded['workers_src'], $decoded['slots'] ],
            'The manual W and its pool size' );
        expect_same( [ true, $GLOBALS['options'][ Guard::REV_OPTION ]['rev'], $GLOBALS['options'][ Guard::REV_OPTION ]['time'] ],
            [ $decoded['rev'] >= 1, $decoded['rev'], $decoded['written'] ], 'rev and written come from the revision option' );
        expect_same( [ 1, $GLOBALS['options'][ Guard::SECRET_OPTION ] ], [ preg_match( '~\A[0-9a-f]{64}\z~', $decoded['secret'] ), $decoded['secret'] ],
            'A private secret for the source hashes' );
        expect_same( hash_hmac( 'sha256', 'ys-cache-guard-salt-probe|v1', wp_salt( 'auth' ) ), $decoded['salt_fp'], 'The salt fingerprint' );
        expect_same( [ 'wp_woocommerce_session_' . COOKIEHASH, 'WC_Session_Handler', LOGGED_IN_COOKIE, 'zh_TW' ],
            [ $decoded['woo_cookie'], $decoded['woo_handler'], $decoded['login_cookie'], $decoded['locale'] ], 'Values the drop-in cannot compute itself' );
        // 商店頁只比對自己與分頁（精確），商品基底在商店頁底下時兩個都留下：/shop/ 與 /shop/page/2/ 是 shop，/shop/香皂/x/ 是 product。
        expect_same( [ [ 'thankyou', 'store/結帳/thankyou/', 0 ], [ 'category', 'product-category/', 0 ], [ 'checkout', 'store/結帳/', 0 ], [ 'tag', 'product-tag/', 0 ],
            [ 'account', 'my-account/', 0 ], [ 'cart', 'cart/', 0 ], [ 'shop', 'shop/', 1 ], [ 'product', 'shop/', 0 ] ], $decoded['paths'],
            'Page paths from stored IDs and post_name chains, and the stored permalink bases, longest first; the exact shop page comes before the product base under it' );
        expect_same( [ 'en', 'ja' ], $decoded['lang_prefixes'], 'TranslatePress language prefixes from the stored settings, without the default language' );
        expect_same( [ 'order_received' => 'order-received', 'order_pay' => 'order-pay' ], $decoded['endpoints'], 'Stored endpoint names, with the default when missing' );
        expect_same( [ '10.0.0.5', '10.169.0.69', '127.0.0.1' ], $decoded['cron_sources'], 'Valid internal cron sources, canonical and sorted' );
        expect_same( [ '103.21.244.0/22', '173.245.48.0/20', '198.41.128.0/17', '2400:cb00::/32' ], $decoded['cf_ranges'],
            'Valid extra Cloudflare ranges (wider than /8 or /16 means trusting everyone), as the network address, IPv4-mapped ranges as IPv4, without duplicates' );
        expect_same( [ [ 'pys-facebook/v1/event', 'pys/v1/collect', 'pys/v1/events', 'pys/v1/frag', 'pys/v1/lead', 'pys/v1/query', 'pys/v1/track' ], [ 'pys_api_event' ] ],
            [ $decoded['tele_routes'], $decoded['tele_actions'] ], 'Valid telemetry routes (the part after wp-json/, without a query string or fragment) and actions' );

        // 四、同樣的設定寫兩次逐位元組相同：written 是 rev 的時間，不是寫入的時間。ensure() 只在 rev、mtime 或內容不一致時重寫。
        $rev = $GLOBALS['options'][ Guard::REV_OPTION ];
        guard_store( Guard::REV_OPTION, [ 'rev' => $rev['rev'], 'time' => 1700000000 ] );
        expect_same( true, Guard::writeConfig( 'admin' ), 'Write the file again' );
        $first = (string) file_get_contents( $config );
        expect_same( 1700000000, json_decode( $first, true )['written'], 'written is the time of the revision, not of the write' );
        expect_same( true, Guard::writeConfig( 'admin' ), 'Write the file a third time' );
        expect_same( $first, (string) file_get_contents( $config ), 'The same settings give a byte-identical file' );
        $GLOBALS['config_renames'] = 0;
        $GLOBALS['option_writes'] = [];
        guard_request();
        expect_same( [ 0, [], $first ], [ $GLOBALS['config_renames'], $GLOBALS['option_writes'], (string) file_get_contents( $config ) ],
            'ensure() leaves a matching file alone without writing anything' );
        guard_set_auto( [] );
        unlink( $config );
        guard_request();
        expect_same( [ 1, $first, 1 ], [ $GLOBALS['config_renames'], (string) file_get_contents( $config ), count( guard_state()['auto'] ) ],
            'ensure() puts a missing file back with the same bytes, and the repair counts toward the hourly limit' );
        file_put_contents( $config, '{"v":1}' );
        touch( $config, time() - 120 );
        guard_request();
        expect_same( [ 2, $first ], [ $GLOBALS['config_renames'], (string) file_get_contents( $config ) ], 'ensure() rewrites a file that changed' );
        touch( $config, time() - 300 );
        $GLOBALS['option_writes'] = [];
        guard_request();
        expect_same( [ 2, $first, [] ], [ $GLOBALS['config_renames'], (string) file_get_contents( $config ), $GLOBALS['option_writes'] ],
            'Only the modification time changed: nothing is rewritten' );
        $GLOBALS['option_writes'] = [];
        Guard::touch();
        expect_same( [ [ Guard::REV_OPTION ], $rev['rev'] + 1, $first ], [ $GLOBALS['option_writes'], $GLOBALS['options'][ Guard::REV_OPTION ]['rev'], (string) file_get_contents( $config ) ],
            'touch() only bumps the revision' );
        // 可能讀到舊選項的請求（3.10 節）：請求開始之後，另一個程序才存了設定並遞增 rev（REQUEST_TIME 不晚於 rev 的時間），這個請求開始時
        // 載入的 alloptions 可能還是舊的。它不改寫，交給下一個請求；否則舊設定會蓋上新的 rev，之後的請求都以為檔案是最新的。
        $fresh = $GLOBALS['alloptions'][ Guard::OPTION ];
        $GLOBALS['alloptions'][ Guard::OPTION ] = maybe_serialize( array_replace( Guard::settings(), [ 'tele_actions' => [ 'stale_action' ] ] ) );
        $_SERVER['REQUEST_TIME'] = $GLOBALS['options'][ Guard::REV_OPTION ]['time'];
        Guard::ensure();
        expect_same( [ 2, $first ], [ $GLOBALS['config_renames'], (string) file_get_contents( $config ) ],
            'A request that started before the revision changed may hold old options: it leaves the new revision to the next request' );
        $GLOBALS['alloptions'][ Guard::OPTION ] = $fresh;
        $GLOBALS['fpm_status'] = false;
        guard_request();
        $second = (string) file_get_contents( $config );
        expect_same( [ 3, $rev['rev'] + 1, 3, [ 'pys_api_event' ] ], [ $GLOBALS['config_renames'], json_decode( $second, true )['rev'], count( guard_state()['auto'] ),
            json_decode( $second, true )['tele_actions'] ], 'The next web request writes the new revision as an automatic rewrite' );
        unlink( $config );
        $_SERVER['REQUEST_TIME'] = $GLOBALS['options'][ Guard::REV_OPTION ]['time'];
        Guard::ensure();
        expect_same( [ 3, false ], [ $GLOBALS['config_renames'], is_file( $config ) ], 'Such a request does not put a missing file back either' );
        guard_request();
        expect_same( [ 4, $second, 4 ], [ $GLOBALS['config_renames'], (string) file_get_contents( $config ), count( guard_state()['auto'] ) ], 'The next request does' );
        // 內容只依選項：這次請求的主機、home_url() 的語言前綴都不影響。
        $_SERVER['HTTP_HOST'] = 'other.example.test';
        $GLOBALS['home_url_prefix'] = '/en';
        expect_same( json_decode( $second, true ), Guard::configPayload() + [ 'hash' => json_decode( $second, true )['hash'] ], 'The payload ignores the request' );
        unset( $_SERVER['HTTP_HOST'], $GLOBALS['home_url_prefix'] );
        // 重設金鑰：新的金鑰、新的 rev，管理員的寫入不算進上限。
        $oldSecret = $decoded['secret'];
        Guard::resetSecret();
        $third = json_decode( (string) file_get_contents( $config ), true );
        expect_same( [ true, $rev['rev'] + 2, 4 ], [ $third['secret'] !== $oldSecret && $third['secret'] === $GLOBALS['options'][ Guard::SECRET_OPTION ], $third['rev'],
            count( guard_state()['auto'] ) ], 'Resetting the secret writes the new secret right away' );
        // 主設定儲存（YSCacheSettingsRepo::save()）只遞增 rev；下一個網頁請求的改寫先重新收集執行期的值（設計 3.10 節）。
        guard_store( 'WPLANG', 'ja', true );
        expect_same( true, Repo::save( Repo::defaults() ), 'Save the main settings' );
        expect_same( [ $rev['rev'] + 3, $third['rev'] ], [ $GLOBALS['options'][ Guard::REV_OPTION ]['rev'], json_decode( (string) file_get_contents( $config ), true )['rev'] ],
            'Saving the main settings bumps the revision and leaves config.json to the next web request' );
        guard_request();
        $fourth = json_decode( (string) file_get_contents( $config ), true );
        expect_same( [ 'ja', $rev['rev'] + 4 ], [ $fourth['locale'], $fourth['rev'] ], 'The rewrite collects the runtime values first' );
        // rev 由自動的來源遞增（touch()）時，改寫前收集到的改變也是自動的：ensure() 依 rev 的 admin 收集。
        Guard::touch();
        guard_store( 'WPLANG', 'en_GB', true );
        guard_request();
        expect_same( [ 'en_GB', false ], [ json_decode( (string) file_get_contents( $config ), true )['locale'] ?? null, $GLOBALS['options'][ Guard::REV_OPTION ]['admin'] ?? null ],
            'A change collected before an automatic rewrite stays automatic' );
        // config.json 不屬於資料夾的擁有者（沒有 posix 擴充時以 root 執行的命令列寫的），或 POSIX 上群組、其他人讀得到（主機的「修正權限」
        // 工具，chmod 不改修改時間）：rev 與修改時間都對也重寫（3.9 節），內容相同也一樣。
        guard_set_auto( [] );
        $GLOBALS['config_renames'] = 0;
        $GLOBALS['fake_owner'][ key_of( $config ) ] = posix_geteuid() + 1;
        guard_request();
        unset( $GLOBALS['fake_owner'] );
        $written = (string) file_get_contents( $config );
        expect_same( 1, $GLOBALS['config_renames'], 'A config.json that belongs to another user is written again by the web user' );
        // symlink 的 config.json 換成真的檔案（drop-in 端不讀 symlink）。
        $GLOBALS['fake_links'][ key_of( $config ) ] = true;
        guard_request();
        unset( $GLOBALS['fake_links'] );
        expect_same( 2, $GLOBALS['config_renames'], 'A symlinked config.json is replaced by a file' );
        // 群組或其他人有任何一種權限都重寫：0644、只有群組能讀、只有其他人能讀、群組能寫、其他人能寫（五次修復，上限先清空）。
        guard_set_auto( [] );
        set_static( Guard::class, 'separator', '/' );
        $GLOBALS['fake_perms'][ key_of( $guardDir ) ] = 040700;
        foreach ( [ 0100644, 0100640, 0100604, 0100620, 0100602 ] as $mode ) {
            $GLOBALS['fake_perms'][ key_of( $config ) ] = $mode;
            guard_request();
        }
        // Windows 的檔案一律回報 0666，這裡以 0600 代替。
        $GLOBALS['fake_perms'][ key_of( $config ) ] = 0100600;
        guard_request();
        unset( $GLOBALS['fake_perms'] );
        set_static( Guard::class, 'separator', null );
        expect_same( [ 7, $written ], [ $GLOBALS['config_renames'], (string) file_get_contents( $config ) ],
            'So is a config.json that the group or others may read or write on POSIX hosts; a private one is left alone' );
        // 這個程序建立的暫存檔不屬於資料夾的擁有者（沒有 posix 擴充，problem() 無從比對）：不用它，刪掉，寫入失敗。
        $GLOBALS['fake_owner_inside'][ key_of( $guardDir ) ] = posix_geteuid() + 1;
        expect_same( false, Guard::writeConfig( 'admin' ), 'A temporary file that belongs to another user is not used' );
        unset( $GLOBALS['fake_owner_inside'] );
        expect_same( [ 7, [ 'config.json' ] ], [ $GLOBALS['config_renames'], array_values( array_diff( scandir( $guardDir ) ?: [], [ '.', '..' ] ) ) ],
            'and it is removed' );

        // 五、改寫上限：一小時內最多 6 次成功的 auto 與 repair；失敗、管理員（包括主設定的儲存）與命令列的寫入都不算，也不受限。
        guard_set_auto( [] );
        $writes = [];
        for ( $index = 0; $index < 6; $index++ ) {
            $writes[] = Guard::writeConfig( $index % 2 === 0 ? 'auto' : 'repair' );
        }
        expect_same( array_fill( 0, 6, true ), $writes, 'Six automatic rewrites in an hour are allowed' );
        $limited = (string) file_get_contents( $config );
        expect_same( [ false, false ], [ Guard::writeConfig( 'auto' ), Guard::writeConfig( 'repair' ) ], 'The seventh is refused' );
        expect_same( $limited, (string) file_get_contents( $config ), 'and the last file stays' );
        expect_same( true, guard_state()['blocked'] > time() - 5, 'The refusal is recorded for the notice' );
        // 提示的紀錄最多每 5 分鐘寫一次（被擋下的請求不是每個都寫選項）；紀錄的時間在未來（時鐘被往回調）時照樣更新。
        $blockedAt = time() - 10;
        $state = guard_state();
        $state['blocked'] = $blockedAt;
        guard_store( Guard::STATE_OPTION, $state );
        $GLOBALS['option_writes'] = [];
        expect_same( [ false, [], $blockedAt ], [ Guard::writeConfig( 'auto' ), $GLOBALS['option_writes'], guard_state()['blocked'] ],
            'Another refusal within 5 minutes writes no option' );
        $state['blocked'] = time() + 3600;
        guard_store( Guard::STATE_OPTION, $state );
        expect_same( [ false, true ], [ Guard::writeConfig( 'repair' ), guard_state()['blocked'] <= time() ], 'A refusal time in the future is replaced' );
        $GLOBALS['screen'] = 'dashboard';
        expect_same( true, str_contains( guard_notices(), 'more than 6 times in an hour' ), 'The administrator sees why config.json stopped changing' );
        expect_same( [ true, true, 6 ], [ Guard::writeConfig( 'admin' ), Guard::writeConfig( 'cli' ), count( guard_state()['auto'] ) ],
            'Administrator and command-line writes are never limited and never counted' );
        // ensure() 被上限擋下時也記下提示（上一筆紀錄超過 5 分鐘）：缺少的檔案（repair）與 rev 改變（auto）都一樣。
        unlink( $config );
        $state = guard_state();
        $state['blocked'] = time() - 400;
        guard_store( Guard::STATE_OPTION, $state );
        guard_request();
        expect_same( [ false, true ], [ is_file( $config ), guard_state()['blocked'] > time() - 5 ], 'ensure() respects the limit and records it for the notice' );
        Guard::touch();
        guard_store( 'WPLANG', 'fr_FR', true );
        $runtime = $GLOBALS['options'][ Guard::RUNTIME_OPTION ];
        $state = guard_state();
        $state['blocked'] = time() - 400;
        guard_store( Guard::STATE_OPTION, $state );
        guard_request();
        expect_same( [ false, $runtime, true ], [ is_file( $config ), $GLOBALS['options'][ Guard::RUNTIME_OPTION ], guard_state()['blocked'] > time() - 5 ],
            'An automatic rewrite after touch() respects the limit too, without collecting the runtime values, and records it' );
        // 主設定的儲存是管理員的動作（YSCacheSettingsRepo::save() 以 touch( true ) 遞增 rev）：下一個請求的改寫不受上限限制、也不計入。
        expect_same( true, Repo::save( Repo::defaults() ), 'Save the main settings while the limit is reached' );
        guard_request();
        expect_same( [ true, 6, 'fr_FR' ], [ is_file( $config ), count( guard_state()['auto'] ), json_decode( (string) file_get_contents( $config ), true )['locale'] ?? null ],
            'The rewrite after a main settings save is not blocked and not counted, and it collects first' );
        // 管理員的動作之後、ensure() 改寫前收集到的改變也算管理員的寫入（ensure() 依 rev 的 admin 收集）：這次寫入失敗，60 秒後的請求
        // 再寫時仍不受上限限制。
        guard_store( 'WPLANG', 'de_DE', true );
        expect_same( true, Repo::save( Repo::defaults() ), 'Save the main settings again while the limit is reached' );
        $GLOBALS['rename_failures'] = 4;
        guard_request();
        $GLOBALS['rename_failures'] = 0;
        $state = guard_state();
        $state['failed'] = time() - 60;
        guard_store( Guard::STATE_OPTION, $state );
        guard_request();
        expect_same( [ 'de_DE', 6 ], [ json_decode( (string) file_get_contents( $config ), true )['locale'] ?? null, count( guard_state()['auto'] ) ],
            'A change collected after an administrator action is still the administrator\'s write after a failed attempt' );
        guard_store( 'WPLANG', 'zh_TW', true );
        // 每小時彙總（之後的批次）收集到的改變是自動的（collect( false )）：剛好接在管理員的動作之後，也不能借它的 admin 繞過上限。
        $limited = (string) file_get_contents( $config );
        Guard::collect( false );
        $state = guard_state();
        $state['blocked'] = 0;
        guard_store( Guard::STATE_OPTION, $state );
        guard_request();
        expect_same( [ false, $limited, true, 6 ], [ $GLOBALS['options'][ Guard::REV_OPTION ]['admin'] ?? null, (string) file_get_contents( $config ),
            guard_state()['blocked'] > time() - 5, count( guard_state()['auto'] ) ],
            'A change the hourly aggregation collects is automatic, so its rewrite respects the limit even right after an administrator action' );
        // 管理員或命令列儲存設定時收集到的改變也是它們的（collect( true )）：命令列不是資料夾的擁有者、寫不進去時，下一個網頁請求照樣
        // 不受上限限制。
        guard_store( 'WPLANG', 'it_IT', true );
        set_static( Storage::class, 'sapi', 'cli' );
        $GLOBALS['fake_owner'][ key_of( $guardDir ) ] = posix_geteuid() + 1;
        expect_same( true, Guard::saveSettings( [ 'tele_actions' => [ 'pys_api_event', 'cli_action' ] ], 'cli' ), 'Another user on the command line saves the settings' );
        unset( $GLOBALS['fake_owner'] );
        set_static( Storage::class, 'sapi', 'fpm-fcgi' );
        expect_same( [ $limited, true ], [ (string) file_get_contents( $config ), $GLOBALS['options'][ Guard::REV_OPTION ]['admin'] ?? null ],
            'It cannot write config.json, and the change it collected stays an administrator change' );
        guard_request();
        $saved = json_decode( (string) file_get_contents( $config ), true );
        expect_same( [ 'it_IT', [ 'cli_action', 'pys_api_event' ], 6 ], [ $saved['locale'] ?? null, $saved['tele_actions'] ?? null, count( guard_state()['auto'] ) ],
            'so the next web request writes it despite the limit, without counting it' );
        guard_store( 'WPLANG', 'zh_TW', true );
        expect_same( true, Guard::saveSettings( [ 'tele_actions' => [ 'pys_api_event' ] ], 'admin' ), 'Back to the earlier telemetry actions' );
        $now = time();
        guard_set_auto( [ $now - 3600, $now + 600, $now - 10, $now - 10, $now - 10, $now - 10, $now - 10 ] );
        expect_same( [ true, false ], [ Guard::writeConfig( 'auto' ), Guard::writeConfig( 'auto' ) ],
            'Only the last hour counts (an entry an hour old or from the future does not)' );
        guard_set_auto( [ $now, $now, $now, $now, $now ] );
        $GLOBALS['rename_failures'] = 1;
        $GLOBALS['config_renames'] = 0;
        // '/' 也會檢查權限位元：Windows 的資料夾一律回報 0777，這裡以 0700 代替。
        set_static( Guard::class, 'separator', '/' );
        $GLOBALS['fake_perms'][ key_of( $guardDir ) ] = 040700;
        expect_same( [ false, 1, 5 ], [ Guard::writeConfig( 'auto' ), $GLOBALS['config_renames'], count( guard_state()['auto'] ) ], 'A failed write does not count' );
        unset( $GLOBALS['fake_perms'] );
        guard_set_auto( [] );
        expect_same( '', guard_notices(), 'No notice once the limit is over' );

        // 六、Windows：rename 失敗時退避重試 3 次，重試不算進上限；其他系統不重試；不留下暫存檔。
        set_static( Guard::class, 'separator', '\\' );
        $GLOBALS['rename_failures'] = 3;
        $GLOBALS['config_renames'] = 0;
        expect_same( [ true, 4, 1 ], [ Guard::writeConfig( 'auto' ), $GLOBALS['config_renames'], count( guard_state()['auto'] ) ],
            'Windows retries the rename three times, and one success counts once' );
        $GLOBALS['rename_failures'] = 4;
        $GLOBALS['config_renames'] = 0;
        expect_same( [ false, 4, 1 ], [ Guard::writeConfig( 'auto' ), $GLOBALS['config_renames'], count( guard_state()['auto'] ) ],
            'After three retries the write is left to the next request and not counted' );
        set_static( Guard::class, 'separator', '/' );
        $GLOBALS['fake_perms'][ key_of( $guardDir ) ] = 040700;
        $GLOBALS['rename_failures'] = 1;
        $GLOBALS['config_renames'] = 0;
        expect_same( [ false, 1 ], [ Guard::writeConfig( 'auto' ), $GLOBALS['config_renames'] ], 'Other systems do not retry' );
        unset( $GLOBALS['fake_perms'] );
        set_static( Guard::class, 'separator', null );
        // 寫入失敗（這裡是改名失敗）之後的 60 秒內，網頁請求不再收集執行期的值、也不再嘗試寫入；之後才重試。
        guard_set_auto( [] );
        unlink( $config );
        $GLOBALS['rename_failures'] = 4;
        $GLOBALS['config_renames'] = 0;
        guard_request();
        expect_same( [ false, 4, true ], [ is_file( $config ), $GLOBALS['config_renames'], ( guard_state()['failed'] ?? 0 ) > time() - 5 ], 'A failed rewrite is recorded' );
        $GLOBALS['rename_failures'] = 0;
        guard_request();
        expect_same( [ false, 4 ], [ is_file( $config ), $GLOBALS['config_renames'] ], 'For 60 seconds after a failure no request tries again' );
        $state = guard_state();
        $state['failed'] = time() - 55;
        guard_store( Guard::STATE_OPTION, $state );
        guard_request();
        expect_same( [ false, 4 ], [ is_file( $config ), $GLOBALS['config_renames'] ], 'not even 55 seconds after it' );
        $state = guard_state();
        $state['failed'] = time() - 60;
        guard_store( Guard::STATE_OPTION, $state );
        guard_request();
        expect_same( [ true, 5, 0 ], [ is_file( $config ), $GLOBALS['config_renames'], guard_state()['failed'] ],
            'After 60 seconds the next request writes the file and clears the failure' );
        $GLOBALS['rename_failures'] = 0;
        expect_same( [ 'config.json' ], array_values( array_diff( scandir( $guardDir ) ?: [], [ '.', '..' ] ) ), 'No temporary file is left behind' );
        // 失敗的時間在未來（時鐘被往回調）時不算：照樣寫入。
        unlink( $config );
        $state = guard_state();
        $state['failed'] = time() + 3600;
        guard_store( Guard::STATE_OPTION, $state );
        guard_request();
        expect_same( [ true, 0 ], [ is_file( $config ), guard_state()['failed'] ], 'A failure time in the future does not hold writes back' );
        // 多台主機共用資料庫：遞增 rev 的主機時鐘快 30 秒，rev 的時間比這台主機的現在晚，這個請求仍可能讀到舊選項，不寫（最多延後
        // 60 秒）。晚一小時（時鐘被往回調、rev 的時間錯了）時不算，否則一直不寫；沒有 REQUEST_TIME 時也不算。
        $revision = $GLOBALS['options'][ Guard::REV_OPTION ];
        unlink( $config );
        guard_store( Guard::REV_OPTION, array_replace( $revision, [ 'time' => time() + 30 ] ) );
        $_SERVER['REQUEST_TIME'] = time();
        Guard::ensure();
        expect_same( false, is_file( $config ), 'A revision from a host whose clock runs ahead still holds the request back' );
        guard_store( Guard::REV_OPTION, array_replace( $revision, [ 'time' => time() + 3600 ] ) );
        $_SERVER['REQUEST_TIME'] = time();
        Guard::ensure();
        expect_same( true, is_file( $config ), 'A revision an hour ahead does not hold writes back forever' );
        guard_store( Guard::REV_OPTION, $revision );
        unlink( $config );
        unset( $_SERVER['REQUEST_TIME'] );
        Guard::ensure();
        expect_same( true, is_file( $config ), 'Without REQUEST_TIME the request is not held back' );

        // 七、guard.off：ensure() 永遠不刪。模式關閉（另一個程序改了選項）時 ensure() 刪除 config.json，不再寫回；可能讀到舊選項的請求
        // （rev 在它開始之後才遞增）不刪。
        file_put_contents( $off, '' );
        guard_request();
        expect_same( [ true, true ], [ is_file( $off ), is_file( $config ) ], 'ensure() never deletes guard.off' );
        guard_store( Guard::OPTION, array_replace( Guard::settings(), [ 'mode' => 'off' ] ), true );
        $_SERVER['REQUEST_TIME'] = $GLOBALS['options'][ Guard::REV_OPTION ]['time'];
        Guard::ensure();
        expect_same( true, is_file( $config ), 'A request that may hold old options does not delete config.json' );
        // 資料夾不能用（權限、擁有者被改）時刪不掉 config.json：先檢查資料夾，不讀 rev（不自動載入，沒有持久物件快取時是一次查詢），
        // 每個請求只多幾次 stat。
        set_static( Guard::class, 'separator', '/' );
        $GLOBALS['fake_perms'][ key_of( $guardDir ) ] = 040750;
        $GLOBALS['primed'] = [];
        guard_request();
        unset( $GLOBALS['fake_perms'] );
        set_static( Guard::class, 'separator', null );
        expect_same( [ true, [] ], [ is_file( $config ), $GLOBALS['primed'] ], 'A config.json in a folder that cannot be used stays, and the revision is not read' );
        guard_request();
        expect_same( [ false, true ], [ is_file( $config ), is_file( $off ) ], 'With observation off, ensure() deletes config.json and keeps guard.off' );
        guard_request();
        expect_same( [ false, false ], [ is_file( $config ), Guard::writeConfig( 'admin' ) ], 'and never writes it back' );
        unlink( $off );

        // 八、救援：rescueOff() 寫 guard.off、刪 config.json、模式改成關閉，不受上限限制；rescueOn() 由管理員刪除標記並重新開啟。
        // 命令列的使用者不是資料夾擁有者時只改選項，由下一個網頁請求刪除 config.json。
        expect_same( true, Guard::saveSettings( [ 'mode' => 'observe' ], 'admin' ), 'Turn observation on again' );
        guard_set_auto( [ $now, $now, $now, $now, $now, $now ] );
        expect_same( true, Guard::rescueOff( 'admin' ), 'Stop now (settings page)' );
        expect_same( [ true, 0, false, 'off' ], [ is_file( $off ), filesize( $off ), is_file( $config ), Guard::settings()['mode'] ],
            'The marker is written, config.json is gone and the option is off, despite the limit' );
        $GLOBALS['can'] = false;
        expect_same( [ false, true ], [ Guard::rescueOn(), is_file( $off ) ], 'Only an administrator turns it back on' );
        $GLOBALS['can'] = true;
        expect_same( true, Guard::rescueOn(), 'Turn it back on' );
        expect_same( [ false, true, 'observe' ], [ is_file( $off ), is_file( $config ), Guard::settings()['mode'] ], 'The marker is gone and config.json is back' );
        set_static( Storage::class, 'sapi', 'cli' );
        $GLOBALS['fake_owner'][ key_of( $guardDir ) ] = posix_geteuid() + 1;
        expect_same( false, Guard::rescueOff( 'cli' ), 'Another user on the command line' );
        expect_same( [ 'off', true, false ], [ Guard::settings()['mode'], is_file( $config ), is_file( $off ) ], 'only changes the option' );
        unset( $GLOBALS['fake_owner'] );
        set_static( Storage::class, 'sapi', 'fpm-fcgi' );
        guard_request();
        expect_same( false, is_file( $config ), 'The next web request deletes config.json' );
        expect_same( true, Guard::rescueOn(), 'Turn it back on from the settings page' );
        set_static( Storage::class, 'sapi', 'cli' );
        expect_same( [ true, true, false ], [ Guard::rescueOff( 'cli' ), is_file( $off ), is_file( $config ) ], 'The folder owner on the command line writes the marker' );
        expect_same( [ true, false, true, 'observe' ], [ Guard::rescueOn(), is_file( $off ), is_file( $config ), Guard::settings()['mode'] ],
            'and turns it back on' );
        guard_set_auto( [] );
        unlink( $config );
        guard_request();
        expect_same( false, is_file( $config ), 'ensure() does nothing on the command line' );
        set_static( Storage::class, 'sapi', 'fpm-fcgi' );

        // 九、儲存防護設定不會清除快取：上面每一次寫入都經過 observeChanges() 與 YSCacheInvalidation 的選項掛勾。
        $invalidation->flush();
        expect_same( [ 0, 0 ], [ site_purges(), $GLOBALS['content_purges'] ?? 0 ], 'No guard write purged anything' );
        foreach ( [ Guard::OPTION, Guard::REV_OPTION, Guard::STATE_OPTION, Guard::SECRET_OPTION, Guard::RUNTIME_OPTION, Guard::LEARNED_OPTION, Guard::STATS_OPTION ] as $name ) {
            run_hook( 'added_option', [ $name, 'x' ] );
            run_hook( 'updated_option', [ $name, 'x', 'y' ] );
            run_hook( 'deleted_option', [ $name ] );
            $fresh = new Invalidation( static function (): void {
                $GLOBALS['content_purges'] = ( $GLOBALS['content_purges'] ?? 0 ) + 1;
            } );
            $fresh->optionChanged( $name );
            $fresh->optionUpdated( $name, 'x', 'y' );
            $fresh->flush();
        }
        expect_same( [ 0, 0 ], [ site_purges(), $GLOBALS['content_purges'] ?? 0 ], 'Neither purge rule matches ys_cache_guard*' );

        // 十、清除紀錄：時間（毫秒）、範圍、觸發來源、掛勾、使用者、是否命令列。巢狀的清除（invalidateSite → SettingsRepo → YSCacheEarly）只寫一行。
        guard_set_auto( [] );
        $GLOBALS['did_actions']['set_current_user'] = 1;
        $GLOBALS['user_id'] = 7;
        Guard::setTrigger( '' );
        $before = (int) floor( microtime( true ) * 1000 );
        update_option( 'cpfence_settings', [ 'waf' => 1 ] );
        $after = (int) floor( microtime( true ) * 1000 );
        expect_same( [ [ 'site', 'cpfence_settings', 'added_option', '7', '0' ] ], guard_purges( $purges ), 'A purge from an option names the option' );
        $time = (int) explode( "\t", (string) file_get_contents( $purges ) )[0];
        expect_same( [ true, 1 ], [ $time >= $before && $time <= $after, site_purges() ], 'The time is in milliseconds and the site really was purged' );
        unlink( $purges );
        $shop = new Invalidation( static function (): void {
            Repo::invalidate();
        } );
        $shop->optionChanged( 'theme_mods_storefront' );
        in_hook( 'shutdown', static function () use ( $shop ): void {
            $shop->flush();
        } );
        expect_same( [ [ 'site', 'theme_mods_storefront', 'shutdown', '7', '0' ] ], guard_purges( $purges ), 'optionChanged() names the option for the purge at shutdown' );
        unlink( $purges );
        Guard::setTrigger( '' );
        in_hook( 'admin_post_ys_cache_purge', static function (): void {
            Repo::invalidate();
        } );
        expect_same( [ [ 'site', 'settings', 'admin_post_ys_cache_purge', '7', '0' ] ], guard_purges( $purges ), 'YSCacheSettingsRepo::invalidate() records settings' );
        unlink( $purges );
        Guard::setTrigger( '' );
        Early::invalidate( '/shop/sale/?orderby=price#top' );
        expect_same( [ [ '/shop/sale/', '-', '-', '7', '0' ] ], guard_purges( $purges ), 'YSCacheEarly::invalidate() records the path without the query' );
        unlink( $purges );
        Guard::setTrigger( '' );
        run_hook( 'created_term', [ 5, 6, 'language' ] );
        expect_same( [ [ 'site', '-', 'created_term', '7', '0' ] ], guard_purges( $purges ), 'invalidateSite() without an option records the hook' );
        // 把 drop-in 接上（同步成功、改寫了 drop-in 就遞增 rev），再改設定：maybeUpgrade() 同步後的清除記為 dropin。
        file_put_contents( WP_CONTENT_DIR . '/advanced-cache.php', '' );
        $rev = $GLOBALS['options'][ Guard::REV_OPTION ]['rev'];
        expect_same( true, Early::sync( $GLOBALS['ys_settings'] ), 'Attach the drop-in' );
        expect_same( $rev + 1, $GLOBALS['options'][ Guard::REV_OPTION ]['rev'], 'Rewriting the drop-in bumps the revision' );
        expect_same( true, Early::sync( $GLOBALS['ys_settings'] ), 'Sync the same drop-in' );
        expect_same( $rev + 1, $GLOBALS['options'][ Guard::REV_OPTION ]['rev'], 'An unchanged drop-in leaves the revision alone' );
        @unlink( $purges );
        Guard::setTrigger( '' );
        $purgedBefore = site_purges();
        in_hook( 'init', static function (): void {
            Early::maybeUpgrade( array_replace( $GLOBALS['ys_settings'], [ 'exclude_agents' => "GuardBot\n" ] ) );
        } );
        expect_same( [ [ 'site', 'dropin', 'init', '7', '0' ] ], guard_purges( $purges ), 'The purge after a drop-in upgrade' );
        expect_same( $purgedBefore + 1, site_purges(), 'The upgrade purged the site once' );
        unlink( $purges );
        // drop-in 被卸下之後由網頁請求接回（maybeReattach()）：接回後的清除記為 reattach。
        unlink( WP_CONTENT_DIR . '/advanced-cache.php' );
        guard_store( Early::REATTACH_OPTION, time() - 301, true );
        Guard::setTrigger( '' );
        in_hook( 'init', static function (): void {
            Early::maybeUpgrade( array_replace( $GLOBALS['ys_settings'], [ 'exclude_agents' => "GuardBot\n" ] ) );
        } );
        expect_same( [ true, [ [ 'site', 'reattach', 'init', '7', '0' ] ] ], [ Early::owned(), guard_purges( $purges ) ], 'The purge after the drop-in is attached again' );
        unlink( $purges );
        // 命令列的清除；使用者還沒決定時記 0（不提早觸發登入判斷）。
        unset( $GLOBALS['did_actions']['set_current_user'] );
        set_static( Storage::class, 'sapi', 'cli' );
        Guard::notePurge( "/cart/\tx\n" );
        set_static( Storage::class, 'sapi', 'fpm-fcgi' );
        expect_same( [ [ '/cart/x', '-', '-', '0', '1' ] ], guard_purges( $purges ), 'A command-line purge, with tabs and line breaks removed' );
        unlink( $purges );
        // 同一個請求裡：setTrigger() 開始新的一筆，選項名稱只記在它之後的第一筆全站清除（路徑的清除不是選項造成的，排在前面也不拿走它）；
        // 同一範圍 1 秒內只記一次；超過 1 秒是另一次清除，記呼叫端給的名稱。
        Guard::setTrigger( 'cpfence_a' );
        Guard::notePurge( '/' );
        Guard::notePurge( 'site' );
        Guard::notePurge( 'site', 'settings' );
        Guard::notePurge( '/' );
        Guard::setTrigger( 'cpfence_b' );
        Guard::notePurge( 'site', 'settings' );
        set_static( Guard::class, 'noted', [ 'site' => microtime( true ) - 1.5 ] );
        Guard::notePurge( 'site', 'settings' );
        expect_same( [ [ '/', '-', '-', '0', '0' ], [ 'site', 'cpfence_a', '-', '0', '0' ], [ 'site', 'cpfence_b', '-', '0', '0' ],
            [ 'site', 'settings', '-', '0', '0' ] ], guard_purges( $purges ), 'Nested purges collapse; separate purges do not; a path purge leaves the option to the site purge' );
        // 記過的範圍最多留 256 個，留下最近的（長時間的命令列工作清除成千上萬個路徑時，記憶體不會一直增加）。
        unlink( $purges );
        Guard::setTrigger( '' );
        for ( $index = 0; $index < 300; $index++ ) {
            Guard::notePurge( '/p' . $index . '/' );
        }
        $noted = get_static( Guard::class, 'noted' );
        Guard::notePurge( '/p299/' );
        expect_same( [ true, true, false, 300 ], [ count( $noted ) <= 256, isset( $noted['/p299/'] ), isset( $noted['/p0/'] ), count( guard_purges( $purges ) ) ],
            'The request remembers at most 256 scopes, the most recent ones' );
        // 再記一次（超過 1 秒）的範圍排到最後：之後擠掉舊範圍時留下它。
        $fresh = microtime( true );
        $full = [ '/first/' => $fresh - 1.5 ];
        foreach ( range( 1, 255 ) as $index ) {
            $full[ '/q' . $index . '/' ] = $fresh;
        }
        set_static( Guard::class, 'noted', $full );
        Guard::notePurge( '/first/' );
        Guard::notePurge( '/last/' );
        $noted = get_static( Guard::class, 'noted' );
        expect_same( [ true, true, false ], [ isset( $noted['/first/'] ), isset( $noted['/last/'] ), isset( $noted['/q1/'] ) ],
            'A scope noted again moves to the end and outlives older ones' );
        // 達到 1 MB 時改名成 .1。
        file_put_contents( $purges, str_repeat( "x\n", 524288 ) );
        Guard::setTrigger( '' );
        Guard::notePurge( 'site', 'settings' );
        expect_same( [ 1048576, [ [ 'site', 'settings', '-', '0', '0' ] ] ], [ filesize( $purges . '.1' ), guard_purges( $purges ) ], 'The log rotates at 1 MB' );
        // 兩個程序同時輪替：量大小、改名與寫入都在 purges.lock 的獨佔鎖裡，拿到鎖之後重新量大小。另一個程序剛輪替完時不再輪替，
        // 不會把它剛寫的新檔改名、蓋掉 1 MB 的 .1（子程序只拿共用鎖，見 --rotate）。
        file_put_contents( $purges, str_repeat( "x\n", 524288 ) );
        unlink( $purges . '.1' );
        $child = proc_open( [ PHP_BINARY, __FILE__, '--rotate', $guardDir ], [ 1 => [ 'pipe', 'w' ] ], $childPipes, __DIR__ );
        expect_same( "locked\n", fgets( $childPipes[1] ), 'Another process holds the log lock while it rotates' );
        Guard::setTrigger( '' );
        Guard::notePurge( 'site', 'settings' );
        stream_get_contents( $childPipes[1] );
        fclose( $childPipes[1] );
        expect_same( 0, proc_close( $child ), 'The other process finished' );
        expect_same( [ 1048576, [ [ 'site', 'other-process', '-', '0', '0' ], [ 'site', 'settings', '-', '0', '0' ] ] ], [ filesize( $purges . '.1' ), guard_purges( $purges ) ],
            'The rotation waits for the lock and measures the log again: the full log stays in .1 and both lines are kept' );
        // 不在防護資料夾以外寫入：purges.tsv 是 symlink、資料夾不在（不建立）、觀察關閉，都不寫。
        $GLOBALS['fake_links'][ key_of( $purges ) ] = true;
        Guard::setTrigger( '' );
        Guard::notePurge( 'site', 'settings' );
        unset( $GLOBALS['fake_links'] );
        expect_same( 2, count( guard_purges( $purges ) ), 'A symlinked log is not written' );
        $GLOBALS['fake_links'][ key_of( $guardDir . '/purges.lock' ) ] = true;
        Guard::setTrigger( '' );
        Guard::notePurge( 'site', 'settings' );
        unset( $GLOBALS['fake_links'] );
        expect_same( 2, count( guard_purges( $purges ) ), 'nor is the log when the lock file is a symlink' );
        // 這個程序建立的檔案不屬於資料夾的擁有者時（沒有 posix 擴充、以 root 執行的命令列）：新建的 purges.tsv 刪掉，不留給網頁使用者
        // 寫不進去的檔案；鎖檔也一樣，這一行不記。
        unlink( $purges );
        $GLOBALS['fake_owner'][ key_of( $purges ) ] = posix_geteuid() + 1;
        Guard::setTrigger( '' );
        Guard::notePurge( 'site', 'settings' );
        unset( $GLOBALS['fake_owner'] );
        expect_same( false, file_exists( $purges ), 'A log created by another user is removed' );
        $GLOBALS['fake_owner'][ key_of( $guardDir . '/purges.lock' ) ] = posix_geteuid() + 1;
        Guard::setTrigger( '' );
        Guard::notePurge( 'site', 'settings' );
        unset( $GLOBALS['fake_owner'] );
        expect_same( [ false, false ], [ file_exists( $purges ), file_exists( $guardDir . '/purges.lock' ) ], 'So is a lock file of another user, and the line is skipped' );
        $GLOBALS['chmods'] = [];
        Guard::setTrigger( '' );
        Guard::notePurge( 'site', 'settings' );
        expect_same( 1, count( guard_purges( $purges ) ), 'The web user writes the log again' );
        expect_same( [ 0600, 0600 ], [ $GLOBALS['chmods'][ key_of( $guardDir . '/purges.lock' ) ] ?? null, $GLOBALS['chmods'][ key_of( $purges ) ] ?? null ],
            'The new lock file and the new log are private' );
        remove_tree( $guardDir );
        $storage = scandir( YS_CACHE_STORAGE_ROOT );
        Guard::setTrigger( '' );
        Guard::notePurge( 'site', 'settings' );
        expect_same( [ false, $storage ], [ file_exists( $guardDir ), scandir( YS_CACHE_STORAGE_ROOT ) ], 'Without the folder nothing is written anywhere' );
        guard_request();
        expect_same( true, is_file( $config ), 'The next web request rebuilds the folder and config.json' );
        // 設定不在自動載入的清單時（被刪除、資料庫還原、其他工具關掉自動載入）等於關閉：下一個網頁請求刪除 config.json。管理員再存一次
        // （值與資料庫相同，update_option() 不改自動載入旗標）時改回自動載入並寫入；選項不在時存「關閉」也刪除 config.json。
        $stored = $GLOBALS['options'][ Guard::OPTION ];
        unset( $GLOBALS['alloptions'][ Guard::OPTION ] );
        expect_same( 'off', Guard::settings()['mode'], 'Settings that are not autoloaded read as off' );
        guard_request();
        expect_same( false, is_file( $config ), 'and the next web request deletes config.json' );
        expect_same( true, Guard::saveSettings( $stored, 'admin' ), 'Save the same settings again' );
        expect_same( [ true, true, true ], [ $GLOBALS['autoload'][ Guard::OPTION ], array_key_exists( Guard::OPTION, $GLOBALS['alloptions'] ), is_file( $config ) ],
            'Saving puts the settings back into autoload and writes config.json' );
        delete_option( Guard::OPTION );
        expect_same( [ true, false ], [ Guard::saveSettings( [ 'mode' => 'off' ], 'admin' ), is_file( $config ) ],
            'Saving off after the settings were deleted still deletes config.json' );
        expect_same( true, Guard::saveSettings( $stored, 'admin' ), 'Turn observation back on' );
        expect_same( true, Guard::saveSettings( [ 'mode' => 'off' ], 'admin' ), 'Turn observation off' );
        Guard::setTrigger( '' );
        Guard::notePurge( 'site', 'settings' );
        expect_same( [ false, false ], [ is_file( $purges ), is_file( $config ) ], 'With observation off nothing is recorded and config.json is gone' );

        // 十一、collect()：W 依 3.5 節偵測（static 取 total；碰過上限取 max active；FPM 重新啟動時 W_fpm 與 W_seen 歸零；W 已知時 total 比它大也取），
        // 值有變才遞增 rev。W 未知時池大小 32。這裡以每小時彙總的方式呼叫（collect( false )，自動來源）。
        expect_same( true, Guard::saveSettings( [ 'mode' => 'observe', 'workers' => 0 ], 'admin' ), 'Turn observation on without a manual W' );
        $GLOBALS['fpm_status'] = [ 'process-manager' => 'dynamic', 'start-time' => 1766000100, 'total-processes' => 5, 'max-active-processes' => 5, 'max-children-reached' => 0 ];
        Guard::collect( false );
        expect_same( [ 0, '', 32 ], [ Guard::configPayload()['workers'], Guard::configPayload()['workers_src'], Guard::configPayload()['slots'] ],
            'A dynamic pool that never hit its limit tells nothing: W stays unknown' );
        $GLOBALS['fpm_status'] = [ 'process manager' => 'static', 'start time' => 1766000100, 'total processes' => 12, 'max active processes' => 3, 'max children reached' => 0 ];
        Guard::collect( false );
        expect_same( [ 12, 'fpm', 16 ], [ Guard::configPayload()['workers'], Guard::configPayload()['workers_src'], Guard::configPayload()['slots'] ],
            'A static pool gives its size (status keys with spaces are accepted)' );
        $GLOBALS['fpm_status'] = [ 'process-manager' => 'dynamic', 'start-time' => 1766000100, 'total-processes' => 9, 'max-active-processes' => 14, 'max-children-reached' => 2 ];
        Guard::collect( false );
        expect_same( 14, Guard::configPayload()['workers'], 'After the limit was hit, max active processes is the limit' );
        $GLOBALS['fpm_status'] = [ 'process-manager' => 'dynamic', 'start-time' => 1766000100, 'total-processes' => 20, 'max-active-processes' => 20, 'max-children-reached' => 0 ];
        Guard::collect( false );
        expect_same( 20, Guard::configPayload()['workers'], 'More processes than the known W raise it' );
        $rev = $GLOBALS['options'][ Guard::REV_OPTION ]['rev'];
        Guard::collect( false );
        expect_same( $rev, $GLOBALS['options'][ Guard::REV_OPTION ]['rev'], 'Nothing changed: the revision stays' );
        $runtime = $GLOBALS['options'][ Guard::RUNTIME_OPTION ];
        guard_store( Guard::RUNTIME_OPTION, array_replace( $runtime, [ 'w_seen' => 30 ] ) );
        expect_same( [ 30, 'seen', 34 ], [ Guard::configPayload()['workers'], Guard::configPayload()['workers_src'], Guard::configPayload()['slots'] ], 'W seen by the drop-in' );
        $GLOBALS['fpm_status'] = [ 'process-manager' => 'dynamic', 'start-time' => 1766000200, 'total-processes' => 3, 'max-active-processes' => 3, 'max-children-reached' => 0 ];
        Guard::collect( false );
        expect_same( [ 0, 0, 1766000200, $rev + 1 ], [ $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['w_fpm'], $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['w_seen'],
            $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['fpm_start'], $GLOBALS['options'][ Guard::REV_OPTION ]['rev'] ], 'An FPM restart starts the detection over' );
        expect_same( true, Guard::saveSettings( [ 'workers' => 8 ], 'admin' ), 'Set a manual W' );
        $GLOBALS['fpm_status'] = [ 'process-manager' => 'static', 'start-time' => 1766000200, 'total-processes' => 8 ];
        Guard::collect( false );
        expect_same( [ 8, 8, 'manual' ], [ $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['w_fpm'], Guard::configPayload()['workers'], Guard::configPayload()['workers_src'] ],
            'The manual W wins a tie' );
        $GLOBALS['fpm_status'] = [ 'process-manager' => 'static', 'start-time' => 1766000200, 'total-processes' => 999 ];
        Guard::collect( false );
        expect_same( [ 256, 260 ], [ Guard::configPayload()['workers'], Guard::configPayload()['slots'] ], 'W is capped at 256' );
        $GLOBALS['fpm_status'] = false;
        $runtime = $GLOBALS['options'][ Guard::RUNTIME_OPTION ];
        Guard::collect( false );
        expect_same( $runtime, $GLOBALS['options'][ Guard::RUNTIME_OPTION ], 'Without FPM status nothing changes' );
        // WooCommerce 的 session 篩選器（WooCommerce 自己也用它）；沒有 WooCommerce 時這些值是空的、也沒有商店頁與固定網址前綴。
        $GLOBALS['filters']['woocommerce_cookie'] = 'custom_session';
        $GLOBALS['filters']['woocommerce_session_handler'] = 'Custom_Session_Handler';
        Guard::collect( false );
        expect_same( [ 'custom_session', 'Custom_Session_Handler' ], [ Guard::configPayload()['woo_cookie'], Guard::configPayload()['woo_handler'] ],
            'The session cookie and handler WooCommerce really uses' );
        unset( $GLOBALS['filters'] );
        guard_store( 'active_plugins', [ 'ys-cache/ys-cache.php' ], true );
        Guard::collect( false );
        expect_same( [ '', '', [], [] ], [ Guard::configPayload()['woo_cookie'], Guard::configPayload()['woo_handler'], Guard::configPayload()['paths'],
            Guard::configPayload()['lang_prefixes'] ], 'Without WooCommerce, YS CART or TranslatePress there are no session cookie, no shop paths and no language prefixes' );
        guard_store( 'active_plugins', [ 'woocommerce/woocommerce.php' ], true );
        guard_store( 'woocommerce_permalinks', [ 'product_base' => '/%E5%95%86%E5%93%81', 'category_base' => '', 'tag_base' => 'tag/%product_tag%' ], true );
        guard_store( 'woocommerce_checkout_pay_endpoint', 'pay/now' );
        // WooCommerce 以 sanitize_title() 存端點名稱：中文存成小寫的百分比編碼。
        guard_store( 'woocommerce_checkout_order_received_endpoint', '%e8%a8%82%e5%96%ae%e5%ae%8c%e6%88%90', true );
        Guard::collect( false );
        expect_same( [ [ 'category', 'product-category/', 0 ], [ 'checkout', 'store/結帳/', 0 ], [ 'account', 'my-account/', 0 ], [ 'product', '商品/', 0 ],
            [ 'cart', 'cart/', 0 ], [ 'shop', 'shop/', 1 ], [ 'tag', 'tag/', 0 ] ], Guard::configPayload()['paths'],
            'Decoded bases, defaults for empty ones, no YS CART pages without YS CART' );
        expect_same( [ 'order_received' => '訂單完成', 'order_pay' => 'order-pay' ], Guard::configPayload()['endpoints'],
            'A percent-encoded endpoint is decoded; an endpoint with a slash falls back to the default' );
        // 預設語言也加子目錄時，每個語言的前綴都算；不合格的略過，排序後最多 12 個。
        guard_store( 'active_plugins', [ 'woocommerce/woocommerce.php', 'translatepress-multilingual/index.php' ], true );
        $slugs = [ 'xx' => str_repeat( 'x', 33 ) ];
        foreach ( range( 14, 1 ) as $index ) {
            $slugs[ 'l' . $index ] = sprintf( 'L%02d', $index );
        }
        guard_store( 'trp_settings', [ 'default-language' => 'l1', 'add-subdirectory-to-default-language' => 'yes', 'url-slugs' => $slugs ], true );
        Guard::collect( false );
        expect_same( [ 'l01', 'l02', 'l03', 'l04', 'l05', 'l06', 'l07', 'l08', 'l09', 'l10', 'l11', 'l12' ], Guard::configPayload()['lang_prefixes'],
            'With the default language in a subdirectory every slug counts, at most 12, sorted' );

        // 十二、上限：清單截在上限，無效的項目丟掉；設定都填滿時 config.json 也不超過 8 KB。
        $routes = [];
        $actions = [];
        $ranges = [];
        for ( $index = 0; $index < 20; $index++ ) {
            $routes[] = 'n' . str_pad( (string) $index, 2, '0', STR_PAD_LEFT ) . '/' . str_repeat( 'r', 92 );
            $actions[] = 'a' . str_pad( (string) $index, 2, '0', STR_PAD_LEFT ) . str_repeat( 'b', 61 );
            $ranges[] = sprintf( 'fe80:ffff:ffff:ffff:ffff:ffff:ffff:ff%02x/128', $index );
        }
        $routes[] = 'n99/' . str_repeat( 'r', 93 );
        $actions[] = str_repeat( 'c', 65 );
        $sources = [ 'fe80:ffff:ffff:ffff:ffff:ffff:ffff:fff1', 'fe80:ffff:ffff:ffff:ffff:ffff:ffff:fff2', 'fe80:ffff:ffff:ffff:ffff:ffff:ffff:fff3',
            'fe80:ffff:ffff:ffff:ffff:ffff:ffff:fff4', 'fe80:ffff:ffff:ffff:ffff:ffff:ffff:fff5' ];
        $excluded = [];
        for ( $index = 0; $index < 20; $index++ ) {
            $excluded[] = sprintf( 'fe80:dddd:dddd:dddd:dddd:dddd:dddd:dd%02x', $index );
        }
        expect_same( true, Guard::saveSettings( [ 'workers' => 256, 'cron_sources' => $sources, 'cron_exclude' => $excluded, 'cf_ranges' => $ranges, 'tele_routes' => $routes,
            'tele_actions' => $actions ], 'admin' ), 'Save the longest settings' );
        $settings = Guard::settings();
        expect_same( [ 4, 16, 16, 16, 16 ], [ count( $settings['cron_sources'] ), count( $settings['cron_exclude'] ), count( $settings['cf_ranges'] ), count( $settings['tele_routes'] ),
            count( $settings['tele_actions'] ) ], 'Each list is capped' );
        expect_same( [ false, false ], [ in_array( 'n99/' . str_repeat( 'r', 93 ), $settings['tele_routes'], true ), in_array( str_repeat( 'c', 65 ), $settings['tele_actions'], true ) ],
            'Names over the length limit are dropped' );
        expect_same( [ 0, 0 ], [ Guard::saveSettings( [ 'workers' => 1 ], 'admin' ) ? Guard::settings()['workers'] : -1,
            Guard::saveSettings( [ 'workers' => 257 ], 'admin' ) ? Guard::settings()['workers'] : -1 ], 'A manual W outside 2-256 means automatic' );
        expect_same( true, Guard::saveSettings( [ 'workers' => 256 ], 'admin' ), 'Back to the largest manual W' );
        $sameRev = $GLOBALS['options'][ Guard::REV_OPTION ]['rev'];
        $GLOBALS['option_writes'] = [];
        expect_same( [ true, $sameRev, [] ], [ Guard::saveSettings( [ 'workers' => 256 ], 'admin' ), $GLOBALS['options'][ Guard::REV_OPTION ]['rev'], $GLOBALS['option_writes'] ],
            'Saving the same settings changes nothing' );
        $learned = [];
        foreach ( range( 1, 6 ) as $index ) {
            $learned[ sprintf( 'fe80:eeee:eeee:eeee:eeee:eeee:eeee:eee%d', $index ) ] = 1765000000 + $index;
        }
        $learned['not an address'] = 1765000099;
        guard_store( Guard::LEARNED_OPTION, $learned );
        // 接近最長的路徑：解碼後 63 bytes（上限 64），每個 é 在 config.json 裡跳脫成 6 個字元。
        $longest = str_repeat( 'é', 30 ) . '/';
        $paths = [];
        foreach ( [ 'cart', 'checkout', 'thankyou', 'account', 'shop', 'product', 'category', 'tag', 'cart', 'checkout', 'thankyou', 'account', 'shop' ] as $index => $kind ) {
            $paths[] = [ $kind, sprintf( '%02d', $index ) . $longest ];
        }
        $paths[] = [ 'cart', str_repeat( 'é', 32 ) . '/' ];
        $paths[] = [ 'bogus', 'x/' ];
        $languages = [];
        foreach ( range( 1, 13 ) as $index ) {
            $languages[] = sprintf( '%02d', $index ) . str_repeat( 'g', 30 );
        }
        guard_store( Guard::RUNTIME_OPTION, [ 'woo_cookie' => str_repeat( 'w', 128 ), 'woo_handler' => str_repeat( 'H', 100 ), 'login_cookie' => str_repeat( 'l', 128 ),
            'salt_fp' => str_repeat( 'f', 64 ), 'locale' => str_repeat( 'z', 20 ), 'lang_prefixes' => $languages, 'paths' => $paths,
            'endpoints' => [ 'order_received' => str_repeat( 'é', 10 ), 'order_pay' => str_repeat( 'p', 64 ) ], 'w_fpm' => 0, 'fpm_start' => 0, 'w_seen' => 0 ] );
        expect_same( true, Guard::writeConfig( 'admin' ), 'Write the largest config.json' );
        $largest = (string) file_get_contents( $config );
        $payload = Guard::configPayload();
        expect_same( [ true, 12, 4, 12, 20, 128, 100 ], [ strlen( $largest ) <= 8192, count( $payload['paths'] ), count( $payload['cron_sources'] ), count( $payload['lang_prefixes'] ),
            strlen( $payload['locale'] ), strlen( $payload['woo_cookie'] ), strlen( $payload['woo_handler'] ) ],
            'The largest config.json stays within 8 KB (12 paths, 4 cron sources, 12 language prefixes)' );
        expect_same( $settings['cron_sources'], $payload['cron_sources'], 'Four manual cron sources leave no room for learned ones' );
        expect_same( false, in_array( [ 'cart', str_repeat( 'é', 32 ) . '/', 0 ], $payload['paths'], true ), 'A path over the length limit is dropped' );
        expect_same( str_repeat( 'é', 10 ), $payload['endpoints']['order_received'], 'Non-ASCII endpoints are kept (escaped in the file)' );
        // 手動的來源少於 4 個時，其餘依序取學到的、最近看到的來源（3.8 節，共 4 個）；管理員排除的不算。
        expect_same( true, Guard::saveSettings( [ 'cron_sources' => [ '10.169.0.69' ], 'cron_exclude' => [ 'fe80:eeee:eeee:eeee:eeee:eeee:eeee:eee6' ] ], 'admin' ),
            'One manual cron source, and one learned source removed' );
        expect_same( [ '10.169.0.69', 'fe80:eeee:eeee:eeee:eeee:eeee:eeee:eee3', 'fe80:eeee:eeee:eeee:eeee:eeee:eeee:eee4', 'fe80:eeee:eeee:eeee:eeee:eeee:eeee:eee5' ],
            Guard::configPayload()['cron_sources'], 'The rest are the most recently seen learned sources that were not removed, four in all' );
        guard_store( Guard::LEARNED_OPTION, [] );

        // 十三、讀取器失敗標記：drop-in 在網頁請求載入讀取器失敗時照常交給 WordPress，並在儲存區（不是防護資料夾）留下標記（記下這份
        // drop-in 的編號），每 60 秒最多寫一次，不建立資料夾。命令列（WP-CLI、系統排程，PHP 版本與使用者可能與網站不同）不寫。
        // 網頁請求以 php -S（PHP_SAPI 是 cli-server）執行，這支測試當路由器。
        $dropin = WP_CONTENT_DIR . '/advanced-cache.php';
        $code = (string) file_get_contents( $dropin );
        expect_same( true, str_contains( $code, 'dirname( ' . var_export( $early, true ) . " ) . '/early-reader-error.json'" ),
            'The marker sits next to the early storage directory that the drop-in already carries' );
        $dropinId = Early::dropinId( $code );
        expect_same( [ 1, true ], [ preg_match( '~\A[0-9a-f]{32}\z~', $dropinId ), str_contains( $code, "'dropin' => '" . $dropinId . "'" ) ],
            'The drop-in carries its own id (the md5 of everything up to its catch line)' );
        [ $lintCode, $lintOutput ] = run_php( [ $repository . 'tools/php80-lint.php', $dropin ] );
        expect_same( 0, $lintCode, "The generated drop-in keeps PHP 8.0 syntax:\n" . $lintOutput );
        @unlink( $marker );
        expect_same( [ 0, 'wordpress' ], run_php( [ __FILE__, '--dropin', $dropin, ABSPATH ] ), 'On the command line a failing reader hands the request to WordPress' );
        expect_same( false, file_exists( $marker ), 'but leaves no marker' );
        $web = start_web( $dropin, $root . '/web.log' );
        try {
            expect_same( 'wordpress', web_get( $web ), 'A failing reader hands the web request to WordPress without output' );
            $thrown = (string) @file_get_contents( $marker );
            $record = json_decode( $thrown, true );
            expect_same( [ 't', 'dropin', 'class', 'message', 'file', 'line', 'php' ], array_keys( (array) $record ), 'The marker fields' );
            expect_same( [ $dropinId, 'RuntimeException', 'Reader exploded for the guard test', 'early-cache.php', 3, PHP_VERSION, true ],
                [ $record['dropin'], $record['class'], $record['message'], $record['file'], $record['line'], $record['php'], abs( $record['t'] - time() ) < 60 ],
                'The marker names the failure and the drop-in' );
            file_put_contents( YS_CACHE_DIR . 'templates/early-cache.php', $readerBroken );
            expect_same( 'wordpress', web_get( $web ), 'A reader that does not parse also hands the request to WordPress' );
            expect_same( $thrown, (string) file_get_contents( $marker ), 'Within 60 seconds the marker is not rewritten' );
            // 剛好 60 秒還不改寫：從新的一秒開始，整個請求在同一秒內完成才算數（跨秒時重來）。
            for ( $attempt = 0; $attempt < 5; $attempt++ ) {
                $tick = time();
                while ( time() === $tick ) {
                    usleep( 2000 );
                }
                file_put_contents( $marker, $thrown );
                touch( $marker, $tick + 1 - 60 );
                web_get( $web );
                if ( time() === $tick + 1 ) {
                    break;
                }
            }
            expect_same( $thrown, (string) file_get_contents( $marker ), 'Exactly 60 seconds old: the marker is still not rewritten' );
            // 訊息超過 300 bytes、開頭是無效的 UTF-8、第 300 個 byte 切在中文字中間：標記仍是合法的 JSON，訊息截到 300 bytes，壞掉的位元組換成替代字元。
            file_put_contents( YS_CACHE_DIR . 'templates/early-cache.php', $readerLong );
            touch( $marker, time() - 61 );
            web_get( $web );
            expect_same( "\u{FFFD}" . str_repeat( 'a', 298 ) . "\u{FFFD}", json_decode( (string) file_get_contents( $marker ), true )['message'] ?? null,
                'A long message with invalid UTF-8 is cut at 300 bytes and stays valid JSON' );
            file_put_contents( YS_CACHE_DIR . 'templates/early-cache.php', $readerBroken );
            touch( $marker, time() - 61 );
            web_get( $web );
            $record = json_decode( (string) file_get_contents( $marker ), true );
            expect_same( [ 'ParseError', 'early-cache.php', 2 ], [ $record['class'] ?? null, $record['file'] ?? null, $record['line'] ?? null ],
                'After 60 seconds the marker is rewritten' );
            $storageArea = dirname( $early );
            rename( $storageArea, $storageArea . '-moved' );
            try {
                expect_same( 'wordpress', web_get( $web ), 'Without the storage area the request still goes to WordPress' );
                expect_same( false, file_exists( $storageArea ), 'and no directory is created' );
            } finally {
                rename( $storageArea . '-moved', $storageArea );
            }
        } finally {
            stop_web( $web );
        }
        // 提示：24 小時內、目前這份 drop-in 留下的標記；所有網站都有（觀察關閉也一樣），只給管理員看。
        expect_same( true, Guard::saveSettings( [ 'mode' => 'off' ], 'admin' ), 'Turn observation off' );
        $error = Guard::readerError();
        expect_same( [ 'ParseError', 'early-cache.php', 2, PHP_VERSION ], [ $error['class'] ?? null, $error['file'] ?? null, $error['line'] ?? null, $error['php'] ?? null ],
            'readerError() returns the marker' );
        // 另一個外掛的 drop-in（修改時間不變）：YS CACHE 的讀取器根本不會載入，留下的標記不算；沒有編號（讀不懂）、比 drop-in 新的標記也一樣。
        $ownCode = (string) file_get_contents( $dropin );
        $ownTime = (int) filemtime( $dropin );
        $ownMarker = (string) file_get_contents( $marker );
        file_put_contents( $dropin, "<?php\n// Another cache plugin.\n" );
        touch( $dropin, $ownTime );
        expect_same( null, Guard::readerError(), 'With another plugin\'s drop-in the marker is not reported' );
        file_put_contents( $marker, 'not json' );
        touch( $marker, $ownTime + 1 );
        expect_same( null, Guard::readerError(), 'nor is a newer marker without an id' );
        file_put_contents( $marker, $ownMarker );
        file_put_contents( $dropin, $ownCode );
        touch( $dropin, $ownTime );
        $GLOBALS['screen'] = 'dashboard';
        $html = guard_notices();
        expect_same( [ true, true, true, true ], [ str_contains( $html, 'The early cache reader failed to load, so WordPress is generating every page.' ),
            str_contains( $html, 'early-cache.php line 2, PHP ' . PHP_VERSION ), str_contains( $html, 'ParseError: ' ), str_contains( $html, 'admin.php?page=ys-cache' ) ],
            'Every admin page shows the failure with the PHP version and the location' );
        $GLOBALS['screen'] = 'toplevel_page_ys-cache';
        $html = guard_notices();
        expect_same( [ true, false ], [ str_contains( $html, 'The early cache reader failed to load' ), str_contains( $html, 'admin.php?page=ys-cache' ) ],
            'The settings page shows it too, without a link to itself' );
        $GLOBALS['can'] = false;
        expect_same( '', guard_notices(), 'Only administrators see it' );
        $GLOBALS['can'] = true;
        // 標記的內容來自例外訊息：提示裡的每個欄位都經過跳脫，設定頁的連結（篩選器可能改過網址）也一樣。PHP 版本只會是這個請求的
        // 版本（別的版本留下的標記不算，見下面）。
        file_put_contents( $marker, json_encode( [ 't' => time(), 'dropin' => $dropinId, 'class' => '<script>alert(1)</script>', 'message' => 'Tom & "Jerry" <b>',
            'file' => 'a&b<i>.php', 'line' => 9, 'php' => PHP_VERSION ] ) );
        $GLOBALS['screen'] = 'dashboard';
        $GLOBALS['admin_url_tail'] = '&x="<y>';
        $html = guard_notices();
        unset( $GLOBALS['admin_url_tail'] );
        expect_same( [ true, true, true, false, false, false ], [
            str_contains( $html, 'Error: &lt;script&gt;alert(1)&lt;/script&gt;: Tom &amp; &quot;Jerry&quot; &lt;b&gt; (a&amp;b&lt;i&gt;.php line 9, PHP ' . esc_html( PHP_VERSION ) . ').' ),
            str_contains( $html, '<a href="https://store.example.test/wp-admin/admin.php?page=ys-cache&amp;x=&quot;&lt;y&gt;">Open YS CACHE settings</a>' ),
            str_contains( $html, 'The early cache reader failed to load' ), str_contains( $html, '<script>' ), str_contains( $html, '<b>' ), str_contains( $html, '"<y>' ) ],
            'Every field of the notice is escaped, and so is the link' );
        file_put_contents( $marker, 'not json' );
        expect_same( [ true, false ], [ str_contains( guard_notices(), 'The early cache reader failed to load' ), str_contains( guard_notices(), 'line' ) ],
            'An unreadable marker still means the reader failed' );
        // 失敗與 drop-in 改寫落在同一秒（外掛更新後舊的 drop-in 載入新讀取器失敗，同一個請求就改寫了 drop-in）：標記的編號不是目前這份
        // drop-in 的就算過去了，是目前這份的就算數。沒有編號（讀不懂）的標記以修改時間判斷，同一秒算過去了。
        $dropinTime = (int) filemtime( $dropin );
        $failure = [ 'class' => 'ParseError', 'message' => '', 'file' => 'early-cache.php', 'line' => 2, 'php' => PHP_VERSION ];
        file_put_contents( $marker, json_encode( [ 't' => $dropinTime, 'dropin' => md5( 'the previous drop-in' ) ] + $failure ) );
        expect_same( null, Guard::readerError(), 'A failure the previous drop-in left in the second the drop-in was rewritten is over' );
        file_put_contents( $marker, json_encode( [ 't' => $dropinTime, 'dropin' => $dropinId ] + $failure ) );
        expect_same( 'ParseError', Guard::readerError()['class'] ?? null, 'A failure of this drop-in in the second it was written counts' );
        // 標記記下的 PHP 版本與這個請求的不同：主機升級 PHP 修好了失敗時 drop-in 不會改寫，舊版本留下的失敗就過去了（仍失敗的話，
        // 新版本在標記滿 60 秒後重寫）。
        file_put_contents( $marker, json_encode( [ 't' => $dropinTime, 'dropin' => $dropinId ] + array_replace( $failure, [ 'php' => '7.4.33' ] ) ) );
        expect_same( null, Guard::readerError(), 'A failure under another PHP version is over' );
        file_put_contents( $marker, json_encode( [ 't' => $dropinTime - 1, 'dropin' => $dropinId ] + $failure ) );
        expect_same( null, Guard::readerError(), 'A failure before the drop-in was last rewritten is over' );
        file_put_contents( $marker, 'not json' );
        touch( $marker, $dropinTime );
        expect_same( null, Guard::readerError(), 'A marker without an id from the second the drop-in was rewritten is over' );
        file_put_contents( $marker, json_encode( [ 't' => time() - 86401, 'dropin' => $dropinId ] + $failure ) );
        touch( $dropin, time() - 90000 );
        expect_same( [ null, '' ], [ Guard::readerError(), guard_notices() ], 'A failure older than 24 hours is over' );
        unlink( $marker );
        expect_same( null, Guard::readerError(), 'No marker, no failure' );
        // 標記不寫到儲存區以外（共用的 /tmp 在 tmpfs 重開機後，別的使用者可能先建立同名的 symlink 或資料夾）：標記是 symlink、儲存區是
        // 連到別處的 symlink 或 Windows 的 junction 時都不寫，請求照常交給 WordPress。
        $outside = $root . '/outside';
        mkdir( $outside, 0700 );
        $victim = $outside . '/victim.json';
        file_put_contents( $victim, 'keep' );
        touch( $victim, time() - 120 );
        $storageArea = dirname( $early );
        $web = start_web( $dropin, $root . '/web.log' );
        try {
            expect_same( [ 'wordpress', true ], [ web_get( $web ), is_file( $marker ) ], 'A sound storage area gets the marker' );
            unlink( $marker );
            if ( guard_link( $victim, $marker, 'file' ) ) {
                try {
                    expect_same( [ 'wordpress', 'keep' ], [ web_get( $web ), (string) file_get_contents( $victim ) ], 'A symlinked marker is not written through' );
                } finally {
                    guard_unlink( $marker );
                }
            } else {
                echo "Skipped the symlinked marker: this system cannot create symlinks.\n";
            }
            foreach ( [ 'dir', 'junction' ] as $kind ) {
                rename( $storageArea, $storageArea . '-moved' );
                try {
                    if ( ! guard_link( $outside, $storageArea, $kind ) ) {
                        if ( $kind === 'dir' ) {
                            echo "Skipped the symlinked storage area: this system cannot create symlinks.\n";
                        }
                        continue;
                    }
                    try {
                        expect_same( [ 'wordpress', [ 'victim.json' ] ], [ web_get( $web ), array_values( array_diff( scandir( $outside ) ?: [], [ '.', '..' ] ) ) ],
                            'A storage area that is a ' . $kind . ' link to another folder gets no marker there' );
                    } finally {
                        guard_unlink( $storageArea );
                    }
                } finally {
                    rename( $storageArea . '-moved', $storageArea );
                }
            }
        } finally {
            stop_web( $web );
        }
        // 錯誤處理器不看 error_reporting()（有些 wp-config.php 或 auto_prepend_file 會裝）：標記的位置是資料夾、寫不進去的警告變成例外，
        // 也照常交給 WordPress，不是致命錯誤。
        mkdir( $marker );
        $web = start_web( $dropin, $root . '/web-throwing.log', [ 'YS_GUARD_THROWING' => '1' ] );
        try {
            expect_same( [ 'wordpress', true ], [ web_get( $web ), is_dir( $marker ) ], 'A throwing error handler does not turn a failed marker write into a fatal error' );
        } finally {
            stop_web( $web );
            rmdir( $marker );
        }
        // 儲存區屬於別的使用者時不寫。沒有 posix 擴充時，子程序以 YS_GUARD_EUID 定義 posix_geteuid()：先是儲存區的擁有者，再換成別人。
        if ( ! extension_loaded( 'posix' ) ) {
            $owner = (int) lstat( $storageArea )['uid'];
            foreach ( [ $owner => true, $owner + 1 => false ] as $euid => $allowed ) {
                $web = start_web( $dropin, $root . '/web-owner.log', [ 'YS_GUARD_EUID' => (string) $euid ] );
                try {
                    expect_same( [ 'wordpress', $allowed ], [ web_get( $web ), is_file( $marker ) ],
                        $allowed ? 'The owner of the storage area writes the marker' : 'A storage area of another user gets no marker' );
                } finally {
                    stop_web( $web );
                    @unlink( $marker );
                }
            }
        }
        // POSIX 上群組或其他人有權限的儲存區不寫。Windows 的資料夾一律回報 0777：以 DIRECTORY_SEPARATOR 換成 '/' 的 drop-in 複本模擬
        // POSIX 主機；POSIX 主機上另外把儲存區改成 0750。
        $posixDropin = $root . '/posix-dropin.php';
        $posixCode = str_replace( "DIRECTORY_SEPARATOR !== '/'", "'/' !== '/'", (string) file_get_contents( $dropin ) );
        expect_same( true, $posixCode !== (string) file_get_contents( $dropin ), 'The drop-in checks the permission bits on POSIX hosts' );
        file_put_contents( $posixDropin, $posixCode );
        if ( DIRECTORY_SEPARATOR === '/' ) {
            chmod( $storageArea, 0750 );
        }
        $web = start_web( $posixDropin, $root . '/web-posix.log' );
        try {
            expect_same( [ 'wordpress', false ], [ web_get( $web ), file_exists( $marker ) ], 'A storage area that the group or others may use gets no marker on POSIX hosts' );
        } finally {
            stop_web( $web );
            if ( DIRECTORY_SEPARATOR === '/' ) {
                chmod( $storageArea, 0700 );
            }
        }
        expect_same( [ 'victim.json' ], array_values( array_diff( scandir( $outside ) ?: [], [ '.', '..' ] ) ), 'Nothing was written outside the storage area' );

        // 十四、每小時彙總。排程：觀察開啟時才有，已經排定時不動；不見了（另一個程序把它讀到的舊 cron 選項寫回去）由下一個請求補回。
        $GLOBALS['fpm_status'] = false;
        $GLOBALS['cron'] = [];
        $quiet = [ 'workers' => 8, 'cron_sources' => [], 'cron_exclude' => [ '10.0.0.7' ], 'cf_ranges' => [], 'tele_routes' => [], 'tele_actions' => [] ];
        guard_store( Guard::LEARNED_OPTION, [] );
        guard_set_auto( [] );
        Guard::saveSettings( [ 'mode' => 'off' ] + $quiet, 'admin' );
        Guard::schedule();
        expect_same( [], $GLOBALS['cron'], 'Nothing is scheduled with observation off' );
        $GLOBALS['random_ranges'] = [];
        expect_same( true, Guard::saveSettings( [ 'mode' => 'observe' ], 'admin' ), 'Turn observation on' );
        expect_same( true, in_array( [ 180, 900 ], $GLOBALS['random_ranges'], true ), 'Spread the event over 3 to 15 minutes' );
        [ $first, $recurrence ] = $GLOBALS['cron'][ Guard::HOURLY_HOOK ];
        expect_same( [ 'hourly', true, true ], [ $recurrence, $first % 3600 >= 180 && $first % 3600 <= 900, $first > time() && $first <= time() + 3600 + 900 ],
            'The rollup runs every hour, a few minutes after the hour' );
        $GLOBALS['cron'][ Guard::HOURLY_HOOK ] = [ 123, 'hourly' ];
        Guard::saveSettings( [ 'mode' => 'observe' ], 'admin' );
        expect_same( 123, $GLOBALS['cron'][ Guard::HOURLY_HOOK ][0], 'An event that is already scheduled stays' );
        guard_request();
        expect_same( 123, $GLOBALS['cron'][ Guard::HOURLY_HOOK ][0], 'and a request leaves it alone' );
        $GLOBALS['cron'] = [];
        $GLOBALS['option_writes'] = [];
        guard_request();
        expect_same( [ [ Guard::HOURLY_HOOK ], [] ], [ array_keys( $GLOBALS['cron'] ), $GLOBALS['option_writes'] ], 'A request with a current config.json puts a lost event back' );
        Guard::touch( true );
        $GLOBALS['cron'] = [];
        guard_request();
        expect_same( [ Guard::HOURLY_HOOK ], array_keys( $GLOBALS['cron'] ), 'Rewriting config.json does so as well' );
        expect_same( [ true, [] ], [ Guard::rescueOff( 'admin' ), $GLOBALS['cron'] ], 'Turning the guard off at once removes the event' );
        expect_same( [ true, [ Guard::HOURLY_HOOK ] ], [ Guard::rescueOn(), array_keys( $GLOBALS['cron'] ) ], 'and turning it on again adds it' );
        expect_same( [ true, [] ], [ Guard::saveSettings( [ 'mode' => 'off' ], 'admin' ), $GLOBALS['cron'] ], 'Turning observation off removes the event' );
        $GLOBALS['cron_reads'] = 0;
        guard_request();
        expect_same( [ [], 0 ], [ $GLOBALS['cron'], $GLOBALS['cron_reads'] ], 'Without observation, a request does not look at the schedule' );
        $GLOBALS['cron'][ Guard::HOURLY_HOOK ] = [ 123, 'hourly' ];
        Guard::hourly();
        expect_same( [], $GLOBALS['cron'], 'An event left behind removes itself' );

        // 彙總：計數檔併進統計；另一個程序正在做時不做；資料夾不能用時（排程以別的使用者從命令列跑）不做。
        expect_same( true, Guard::saveSettings( [ 'mode' => 'observe' ], 'admin' ), 'Turn observation on again' );
        unset( $GLOBALS['options'][ Guard::STATS_OPTION ] );
        $hourAgo = time() - 10800;
        $counts = $guardDir . '/cnt/' . gmdate( 'YmdH', $hourAgo ) . '-g0.json';
        is_dir( $guardDir . '/cnt' ) || mkdir( $guardDir . '/cnt', 0700 );
        file_put_contents( $counts, '{"n":{"anon|miss|2xx|admit":[5,50,40,20]}}' );
        // 以共用鎖佔住：彙總要拿獨佔鎖才進不去（拿共用鎖的話兩者會同時進行）。
        $busy = fopen( $guardDir . '/hourly.lock', 'c' );
        flock( $busy, LOCK_SH );
        Guard::hourly();
        expect_same( [ true, false ], [ is_file( $counts ), isset( $GLOBALS['options'][ Guard::STATS_OPTION ] ) ], 'One rollup at a time' );
        fclose( $busy );
        $GLOBALS['fake_owner'] = [ key_of( $guardDir ) => 4242 ];
        $GLOBALS['fake_files'] = [ '/w.seen' => true ];
        $GLOBALS['root_files'] = [];
        Guard::hourly();
        Guard::collect( false );
        unset( $GLOBALS['fake_owner'], $GLOBALS['fake_files'] );
        expect_same( [ true, false, [] ], [ is_file( $counts ), isset( $GLOBALS['options'][ Guard::STATS_OPTION ] ), $GLOBALS['root_files'] ], 'No rollup without a usable folder' );
        // 系統排程以別的使用者從命令列跑：WordPress 已經把事件排到下一個小時，改成立即到期，下一個網頁請求觸發的 WP-Cron 才接得到。網頁請求
        // 自己用不了資料夾時不改，否則每個請求都再觸發一次。
        $GLOBALS['fake_now'] = time();
        $next = [ $GLOBALS['fake_now'] + 3500, 'hourly' ];
        foreach ( [ 'fpm-fcgi' => [ $next, 0 ], 'cli' => [ [ $GLOBALS['fake_now'], 'hourly' ], 1 ] ] as $sapi => $expected ) {
            $GLOBALS['cron'][ Guard::HOURLY_HOOK ] = $next;
            $GLOBALS['cleared_hooks'] = [];
            $GLOBALS['fake_owner'] = [ key_of( $guardDir ) => 4242 ];
            set_static( Storage::class, 'sapi', $sapi );
            Guard::hourly();
            set_static( Storage::class, 'sapi', 'fpm-fcgi' );
            unset( $GLOBALS['fake_owner'] );
            expect_same( $expected, [ $GLOBALS['cron'][ Guard::HOURLY_HOOK ], count( $GLOBALS['cleared_hooks'] ) ], 'No usable folder, from ' . $sapi );
        }
        unset( $GLOBALS['fake_now'] );
        unlink( $guardDir . '/hourly.lock' );
        Guard::hourly();
        $rolled = json_decode( (string) $GLOBALS['options'][ Guard::STATS_OPTION ], true );
        expect_same( [ false, [ 5, 50, 40, 20 ], 0600 ], [ is_file( $counts ), $rolled['days'][ gmdate( 'Y-m-d', $hourAgo ) ]['n']['anon|miss|2xx|admit'] ?? null,
            $GLOBALS['chmods'][ key_of( $guardDir . '/hourly.lock' ) ] ?? null ], 'Roll up the counters' );
        // WordPress 以掛勾執行這個事件：丟出例外會中斷同一次 wp-cron.php 裡其他外掛的排程。
        unset( $GLOBALS['options'][ Guard::STATS_OPTION ] );
        $GLOBALS['hooks']['added_option']['guard-test'] = [ static function (): void {
            $GLOBALS['thrown'] = true;
            throw new \RuntimeException( 'The database went away.' );
        }, 0, 10 ];
        Guard::hourly();
        unset( $GLOBALS['hooks']['added_option']['guard-test'] );
        expect_same( true, $GLOBALS['thrown'] ?? false, 'An error in the rollup stays inside' );

        // W：drop-in 看到的忙碌數（w.seen）併進 W_seen，併完刪除；FPM 在那之後重新啟動過時不算。沒有改變 config.json 的內容時 rev 不變。
        $noted = $guardDir . '/w.seen';
        $revision = static fn (): array => [ $GLOBALS['options'][ Guard::REV_OPTION ]['rev'], $GLOBALS['options'][ Guard::REV_OPTION ]['admin'] ];
        $workers = static fn (): array => [ Guard::configPayload()['workers'], Guard::configPayload()['workers_src'] ];
        $hour = static function ( ?string $seen, int $age = 0 ) use ( $noted ): void {
            if ( $seen !== null ) {
                file_put_contents( $noted, $seen );
                touch( $noted, time() - $age );
            }
            Guard::hourly();
            expect_same( false, is_file( $noted ), 'w.seen is used once' );
        };
        guard_store( Guard::RUNTIME_OPTION, array_replace( $GLOBALS['options'][ Guard::RUNTIME_OPTION ], [ 'w_fpm' => 0, 'w_seen' => 0, 'fpm_start' => 0 ] ) );
        [ $rev ] = $revision();
        $hour( '12' );
        expect_same( [ [ 12, 'seen' ], [ $rev + 1, false ] ], [ $workers(), $revision() ], 'More requests at once than the manual W raise it' );
        $hour( '9' );
        expect_same( [ [ 12, 'seen' ], [ $rev + 1, false ] ], [ $workers(), $revision() ], 'A smaller number changes nothing' );
        foreach ( [ '999' => 256, 'x' => 8, '-5' => 8, '' => 8 ] as $seen => $expected ) {
            guard_store( Guard::RUNTIME_OPTION, array_replace( $GLOBALS['options'][ Guard::RUNTIME_OPTION ], [ 'w_seen' => 0 ] ) );
            $hour( (string) $seen );
            expect_same( $expected, $workers()[0], 'w.seen is "' . $seen . '"' );
        }
        guard_store( Guard::RUNTIME_OPTION, array_replace( $GLOBALS['options'][ Guard::RUNTIME_OPTION ], [ 'w_seen' => 12, 'fpm_start' => 100 ] ) );
        $started = time() - 100;
        $GLOBALS['fpm_status'] = [ 'process-manager' => 'ondemand', 'start-time' => $started, 'total-processes' => 2, 'max-active-processes' => 2, 'max-children-reached' => 0 ];
        $hour( '14', 101 );
        expect_same( [ 8, 'manual' ], $workers(), 'After a restart of PHP-FPM the earlier numbers do not count' );
        $hour( '14', 100 );
        expect_same( [ 14, 'seen' ], $workers(), 'A number from the second of the restart counts' );
        // W_seen 14 已知時，FPM 回報的 total processes 15 比它大也取（W_fpm）。
        guard_store( Guard::RUNTIME_OPTION, array_replace( $GLOBALS['options'][ Guard::RUNTIME_OPTION ], [ 'w_seen' => 0 ] ) );
        $GLOBALS['fpm_status']['total-processes'] = 13;
        $hour( '14', 50 );
        expect_same( [ [ 14, 'seen' ], 0 ], [ $workers(), $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['w_fpm'] ], 'Compare the total processes with the number seen' );
        guard_store( Guard::RUNTIME_OPTION, array_replace( $GLOBALS['options'][ Guard::RUNTIME_OPTION ], [ 'w_seen' => 0, 'w_fpm' => 0 ] ) );
        [ $rev ] = $revision();
        $GLOBALS['fpm_status']['start-time'] = $started + 50;
        $GLOBALS['fpm_status']['total-processes'] = 2;
        $hour( null );
        expect_same( [ $started + 50, $rev ], [ $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['fpm_start'], $revision()[0] ], 'A restart that leaves W alone does not rewrite config.json' );
        $GLOBALS['fpm_status']['max-children-reached'] = 3;
        $GLOBALS['fpm_status']['max-active-processes'] = 8;
        Guard::hourly();
        $rolled = json_decode( $GLOBALS['options'][ Guard::STATS_OPTION ], true );
        expect_same( [ [ $rolled['t'], 3, $started + 50 ], $rolled['t'] ], [ $rolled['fpm'], $rolled['h'] ], 'The rollup keeps the reading of PHP-FPM, and the time of the hourly job' );
        // 兩個 PHP-FPM 共用資料庫（多台主機）：較早啟動的那個不是重新啟動，W 不會歸零，也不會每次都改寫 config.json。
        [ $rev ] = $revision();
        $first = $GLOBALS['fpm_status'];
        $other = [ 'start-time' => $started + 20, 'max-children-reached' => 0, 'max-active-processes' => 1 ] + $first;
        foreach ( [ $other, $first, $other ] as $GLOBALS['fpm_status'] ) {
            Guard::hourly();
            expect_same( [ 8, $started + 50, $rev ], [ $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['w_fpm'], $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['fpm_start'], $revision()[0] ], 'Another PHP-FPM is not a restart' );
        }
        // static 的程序數：同一個 PHP-FPM 正在換一個程序時少一個，不算變小；重新啟動之後才重新算。
        foreach ( [ [ 12, 12, 0 ], [ 11, 12, 0 ], [ 10, 10, 10 ] ] as [ $total, $expected, $restart ] ) {
            $GLOBALS['fpm_status'] = [ 'process-manager' => 'static', 'start-time' => $started + 50 + $restart, 'total-processes' => $total ] + $first;
            Guard::hourly();
            expect_same( $expected, $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['w_fpm'], 'A static pool with ' . $total . ' processes' );
        }
        guard_store( Guard::RUNTIME_OPTION, array_replace( $GLOBALS['options'][ Guard::RUNTIME_OPTION ], [ 'w_fpm' => 8, 'fpm_start' => $started + 50 ] ) );
        $GLOBALS['fpm_status'] = $first;

        // 內部排程來源：24 小時內從內部網段呼叫 wp-cron.php 30 次以上；管理員排除的不記；30 天沒再出現的移除；最多 4 個。
        $now = time();
        $calls = static function ( array $counts ) use ( $guardDir, $now ): void {
            $lines = '';
            foreach ( $counts as $ip => [ $count, $last ] ) {
                $row = array_replace( array_fill_keys( \YangSheep\Cache\YSCacheEarlyGuard::LOG_COLUMNS, '-' ), [ 't' => ( $now - $last ) * 1000, 'r' => 'cron', 'st' => 'priv', 'ip' => $ip ] );
                $lines .= str_repeat( implode( "\t", $row ) . "\n", $count );
            }
            file_put_contents( $guardDir . '/log-0.tsv', $lines );
            Guard::hourly();
        };
        $learned = static fn (): ?array => $GLOBALS['options'][ Guard::LEARNED_OPTION ] ?? null;
        [ $rev ] = $revision();
        unset( $GLOBALS['options'][ Guard::LEARNED_OPTION ] );
        $GLOBALS['option_writes'] = [];
        $calls( [ '10.0.0.5' => [ 29, 60 ], '10.0.0.7' => [ 40, 60 ] ] );
        expect_same( [ null, $rev ], [ $learned(), $revision()[0] ], 'Too few calls, and an excluded address' );
        $calls( [ '10.0.0.5' => [ 30, 60 ], '10.0.0.6' => [ 29, 60 ] ] );
        expect_same( [ [ '10.0.0.5' => $now - 60 ], false, [ '10.0.0.5' ], [ $rev + 1, false ] ], [ $learned(), $GLOBALS['autoload'][ Guard::LEARNED_OPTION ], Guard::configPayload()['cron_sources'],
            $revision() ], 'Learn the source of the system schedule' );
        $calls( [ '10.0.0.5' => [ 30, 5 ] ] );
        expect_same( [ [ '10.0.0.5' => $now - 5 ], [ $rev + 1, false ] ], [ $learned(), $revision() ], 'Seeing it again keeps config.json' );
        $calls( [ '10.0.0.5' => [ 30, 90 ] ] );
        expect_same( [ '10.0.0.5' => $now - 5 ], $learned(), 'The latest time never goes back' );
        guard_store( Guard::LEARNED_OPTION, [ '10.0.0.8' => $now - 2592000 + 60, '10.0.0.9' => $now - 2592000, '10.0.0.5' => $now - 5 ] );
        $calls( [] );
        expect_same( [ '10.0.0.5' => $now - 5, '10.0.0.8' => $now - 2592000 + 60 ], $learned(), 'Forget a source after 30 days' );
        $calls( [ '10.0.0.4' => [ 30, 20 ], '10.0.0.3' => [ 30, 20 ], '10.0.0.2' => [ 30, 30 ], '10.0.0.1' => [ 30, 40 ] ] );
        expect_same( [ '10.0.0.5' => $now - 5, '10.0.0.3' => $now - 20, '10.0.0.4' => $now - 20, '10.0.0.2' => $now - 30 ], $learned(), 'Keep the four latest sources' );
        guard_store( Guard::LEARNED_OPTION, 'broken' );
        $calls( [] );
        expect_same( [], $learned(), 'Replace a broken list' );
        $GLOBALS['fpm_status'] = false;

        // rev：管理員在排程執行途中存檔（另一個程序），這個程序還留著舊的 rev。從資料庫重新讀，兩次改變不會拿到同一個號碼。
        [ $rev ] = $revision();
        $GLOBALS['stale_cache'][ Guard::REV_OPTION ] = [ 'rev' => $rev - 1, 'time' => 1, 'admin' => false ];
        Guard::touch();
        expect_same( $rev + 1, $revision()[0], 'Count on from the number in the database' );

        // 資料庫拒絕寫入（update_option() 回傳 false）：不算成功，什麼都不改。
        $GLOBALS['database_down'] = true;
        $GLOBALS['option_writes'] = [];
        $bytes = (string) file_get_contents( $config );
        expect_same( [ false, false, false, $bytes, 'observe' ], [ Guard::saveSettings( [ 'workers' => 77 ], 'admin' ), Guard::saveSettings( [ 'mode' => 'off' ], 'admin' ), Guard::resetSecret(),
            (string) file_get_contents( $config ), Guard::settings()['mode'] ], 'The database refuses the settings and the key' );
        unset( $GLOBALS['database_down'] );
        expect_same( [ true, true ], [ Guard::saveSettings( [], 'admin' ), Guard::resetSecret() ], 'Saving the same settings is fine, and so is a new key' );

        // 關閉觀察：剩下的計數檔（包括這一小時的）併進每日總計，之後沒有排程會再併。已經關閉時不再做；命令列用不了資料夾時留著。
        $late = static function ( int $requests ) use ( $guardDir ): void {
            file_put_contents( $guardDir . '/cnt/' . gmdate( 'YmdH' ) . '-g0.json', '{"n":{"anon|miss|2xx|admit":[' . $requests . ',1,1,1]}}' );
        };
        $left = static fn (): array => [ count( glob( $guardDir . '/cnt/*' ) ), json_decode( (string) ( $GLOBALS['options'][ Guard::STATS_OPTION ] ?? '[]' ), true )['days'][ gmdate( 'Y-m-d' ) ]['n']['anon|miss|2xx|admit'][0] ?? 0 ];
        foreach ( [ 'saveSettings' => static fn (): bool => Guard::saveSettings( [ 'mode' => 'off' ], 'admin' ), 'rescueOff' => static fn (): bool => Guard::rescueOff( 'admin' ) ] as $name => $stop ) {
            Guard::rescueOn();
            unset( $GLOBALS['options'][ Guard::STATS_OPTION ] );
            $late( 1000 );
            Guard::hourly();
            expect_same( [ 1, 0 ], $left(), 'The hourly job leaves the current hour alone' );
            guard_store( Guard::STATS_OPTION, '{"v":1,"t":5,"h":4}' );
            expect_same( [ true, [ 0, 1000 ], 4 ], [ $stop(), $left(), json_decode( $GLOBALS['options'][ Guard::STATS_OPTION ], true )['h'] ], $name . ' counts what is left' );
            $late( 500 );
            expect_same( [ true, [ 1, 1000 ] ], [ $stop(), $left() ], $name . ' when observation is already off' );
        }
        unlink( $guardDir . '/cnt/' . gmdate( 'YmdH' ) . '-g0.json' );
        Guard::rescueOn();
        $GLOBALS['hooks']['updated_option']['guard-test'] = [ static function ( string $name ): void {
            if ( $name === Guard::STATS_OPTION ) {
                throw new \RuntimeException( 'The database went away.' );
            }
        }, 1, 10 ];
        $late( 250 );
        $GLOBALS['option_writes'] = [];
        expect_same( [ true, true ], [ Guard::rescueOff( 'admin' ), in_array( Guard::STATS_OPTION, $GLOBALS['option_writes'], true ) ], 'An error in the last rollup does not matter' );
        unset( $GLOBALS['hooks']['updated_option']['guard-test'] );
        unlink( $guardDir . '/cnt/' . gmdate( 'YmdH' ) . '-g0.json' );
        Guard::rescueOn();

        // 十五、狀態（設定頁的分頁、診斷包與 WP-CLI 共用）：只讀。drop-in 是 YS CACHE 的，觀察開啟。
        guard_set_auto( [] );
        expect_same( true, Guard::saveSettings( [ 'mode' => 'observe' ] + $quiet, 'admin' ), 'Turn observation on' );
        $dropin = WP_CONTENT_DIR . '/advanced-cache.php';
        expect_same( true, Early::sync( $GLOBALS['ys_settings'] ), 'Attach the drop-in' );
        guard_store( Guard::RUNTIME_OPTION, array_replace( $GLOBALS['options'][ Guard::RUNTIME_OPTION ], [ 'w_fpm' => 5, 'w_seen' => 11 ] ) );
        guard_store( Guard::LEARNED_OPTION, [ '10.0.0.5' => time() ] );
        guard_store( Guard::STATS_OPTION, '{"v":1,"t":7}' );
        Guard::touch( true );
        guard_request();
        file_put_contents( $marker, json_encode( [ 't' => time() + 5, 'dropin' => Early::dropinId( (string) file_get_contents( $dropin ) ), 'class' => 'ParseError', 'message' => 'syntax error',
            'file' => 'early-cache.php', 'line' => 12, 'php' => PHP_VERSION ] ) );
        $GLOBALS['fpm_status'] = [ 'pool' => 'www', 'process manager' => 'ondemand', 'start time' => 1765000000, 'active processes' => 2, 'total processes' => 5, 'max active processes' => 6,
            'max children reached' => 1, 'procs' => [ [ 'pid' => 7, 'request uri' => '/private/' ] ] ];
        $GLOBALS['fake_free'] = 1234.0;
        $GLOBALS['free_paths'] = [];
        $GLOBALS['option_writes'] = [];
        $listing = scandir( $guardDir );
        $status = Guard::status();
        expect_same( [ [], $listing, [ key_of( $guardDir ) ] ], [ $GLOBALS['option_writes'], scandir( $guardDir ), $GLOBALS['free_paths'] ], 'The status changes nothing' );
        expect_same( [ 'mode' => 'observe', 'stopped' => false, 'early' => true, 'recording' => true, 'directory' => $guardDir, 'problem' => '', 'free' => 1234, 'rev' => $revision()[0],
            'written' => filemtime( $config ), 'workers' => 11, 'source' => 'seen', 'manual' => 8, 'reported' => 5, 'seen' => 11 ], array_slice( $status, 0, 14, true ), 'The status' );
        expect_same( [ 'fpm', 'unsafe', 'cron', 'stats', 'late', 'error', 'reader' ], array_keys( array_slice( $status, 14, null, true ) ), 'The rest of the status' );
        expect_same( ! EarlyGuard::fpmStatusSafe( PHP_VERSION_ID ) && function_exists( 'fpm_get_status' ), $status['unsafe'], 'Whether PHP-FPM may be asked' );
        expect_same( [ 2, 1, false ], [ $status['fpm']['active-processes'], $status['fpm']['max-children-reached'], isset( $status['fpm']['procs'] ) ], 'PHP-FPM, without the list of requests' );
        expect_same( [ [ '10.0.0.5' ], 7, null, 'ParseError', 12 ], [ $status['cron'], $status['stats']['t'], $status['error'], $status['reader']['class'], $status['reader']['line'] ], 'Sources, statistics and errors' );
        $text = serialize( $status );
        expect_same( [ false, false, 64, 64 ], [ str_contains( $text, $GLOBALS['options'][ Guard::SECRET_OPTION ] ), str_contains( $text, $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['salt_fp'] ),
            strlen( $GLOBALS['options'][ Guard::SECRET_OPTION ] ), strlen( $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['salt_fp'] ) ], 'No secret and no fingerprint of the salt' );
        $GLOBALS['fpm_status'] = false;
        $GLOBALS['fake_free'] = false;
        expect_same( [ null, null ], [ Guard::status()['fpm'], Guard::status()['free'] ], 'No PHP-FPM status, and an unknown disk' );
        unset( $GLOBALS['fake_free'] );
        guard_unlink( $marker );
        // 記錄與否以 drop-in 自己的讀法判斷：別的外掛的 drop-in、沒有 config.json、內容壞掉、寫著關閉。
        $facts = static fn (): array => array_values( array_intersect_key( Guard::status(), [ 'early' => 1, 'recording' => 1, 'rev' => 1, 'written' => 1 ] ) );
        $written = filemtime( $config );
        $bytes = (string) file_get_contents( $config );
        $ours = (string) file_get_contents( $dropin );
        file_put_contents( $dropin, '<?php // another plugin' );
        expect_same( [ false, false, $revision()[0], $written ], $facts(), 'The drop-in of another plugin' );
        file_put_contents( $dropin, $ours );
        $idle = substr( str_replace( '"mode":"observe"', '"mode":"off"', $bytes ), 0, - strlen( ',"hash":"' . str_repeat( 'x', 64 ) . '"}' ) );
        file_put_contents( $config, $idle . ',"hash":"' . hash( 'sha256', $idle . '}' ) . '"}' );
        touch( $config, $written );
        expect_same( [ true, false, $revision()[0], $written ], $facts(), 'A config.json that says off' );
        file_put_contents( $config, $bytes . ' ' );
        expect_same( [ true, false, 0, 0 ], $facts(), 'A broken config.json' );
        unlink( $config );
        expect_same( [ true, false, 0, 0 ], $facts(), 'No config.json' );
        // 立即停用：標記在就算，是 symlink 也一樣。
        file_put_contents( $off, '' );
        expect_same( [ true, 'observe' ], [ Guard::status()['stopped'], Guard::status()['mode'] ], 'guard.off is there' );
        unlink( $off );
        $GLOBALS['fake_links'][ key_of( $off ) ] = true;
        expect_same( true, Guard::status()['stopped'], 'guard.off is a symlink' );
        unset( $GLOBALS['fake_links'] );
        file_put_contents( $config, $bytes );
        // 資料夾不能用的原因：原因不是空的時候不看裡面的檔案，也不查磁碟。
        $error = $guardDir . '/guard-error.json';
        file_put_contents( $error, json_encode( [ 't' => time(), 'class' => 'TypeError', 'message' => 'Broken', 'file' => 'x.php', 'line' => 3, 'php' => '8.1.2' ] ) );
        $reason = static function (): array {
            $GLOBALS['free_paths'] = [];
            $status = Guard::status();
            return [ $status['problem'], $status['recording'], $status['written'], $status['free'], $status['error'] === null, $GLOBALS['free_paths'] ];
        };
        $blind = [ false, 0, null, true, [] ];
        $GLOBALS['fake_links'][ key_of( $guardDir ) ] = true;
        expect_same( array_merge( [ 'link' ], $blind ), $reason(), 'A symlinked folder' );
        unset( $GLOBALS['fake_links'] );
        $GLOBALS['fake_owner'][ key_of( $guardDir ) ] = posix_geteuid() + 1;
        expect_same( array_merge( [ 'owner' ], $blind ), $reason(), 'The folder of another user' );
        // 命令列用不了資料夾（別的使用者、另一個暫存目錄裡沒有）時看不出網站有沒有在記錄。
        set_static( Storage::class, 'sapi', 'cli' );
        expect_same( [ 'owner', null ], array_slice( $reason(), 0, 2 ), 'On the command line, another user cannot tell' );
        unset( $GLOBALS['fake_owner'] );
        rename( $guardDir, $guardDir . '-away' );
        expect_same( [ 'missing', null ], array_slice( $reason(), 0, 2 ), 'nor one with another temporary folder' );
        rename( $guardDir . '-away', $guardDir );
        set_static( Storage::class, 'sapi', 'fpm-fcgi' );
        $GLOBALS['fake_readonly'][ key_of( $guardDir ) ] = true;
        expect_same( array_merge( [ 'write' ], $blind ), $reason(), 'A read-only folder' );
        unset( $GLOBALS['fake_readonly'] );
        set_static( Guard::class, 'separator', '/' );
        $GLOBALS['fake_perms'][ key_of( $guardDir ) ] = 040750;
        expect_same( array_merge( [ 'mode' ], $blind ), $reason(), 'A folder that others may read' );
        unset( $GLOBALS['fake_perms'] );
        set_static( Guard::class, 'separator', null );
        rename( $guardDir, $guardDir . '-away' );
        expect_same( array_merge( [ 'missing' ], $blind ), $reason(), 'No folder' );
        file_put_contents( $guardDir, '' );
        expect_same( array_merge( [ 'file' ], $blind ), $reason(), 'A file instead of the folder' );
        unlink( $guardDir );
        rename( $guardDir . '-away', $guardDir );
        $problem = new ReflectionMethod( Guard::class, 'problem' );
        if ( PHP_VERSION_ID < 80100 ) {
            $problem->setAccessible( true );
        }
        expect_same( 'location', $problem->invoke( null, '' ), 'No usable storage root' );
        // 防護自己的錯誤標記：24 小時內的才算；讀不懂時只有檔案的時間。
        $GLOBALS['fake_now'] = time();
        $record = [ 't' => $GLOBALS['fake_now'] - 86399, 'class' => 'TypeError', 'message' => str_repeat( 'm', 1200 ), 'file' => 'x.php', 'line' => 3, 'php' => '8.1.2' ];
        $marked = static function ( $content ) use ( $error ): ?array {
            file_put_contents( $error, is_string( $content ) ? $content : json_encode( $content ) );
            touch( $error, $GLOBALS['fake_now'] - 50 );
            return Guard::status()['error'];
        };
        $blank = [ 'class' => '', 'message' => '', 'file' => '', 'line' => 0, 'php' => '', 'dropin' => '' ];
        expect_same( $record + [ 'dropin' => '' ], $marked( $record ), 'An error within 24 hours' );
        expect_same( null, $marked( [ 't' => $GLOBALS['fake_now'] - 86400 ] + $record ), 'An error 24 hours ago' );
        expect_same( [ 't' => $GLOBALS['fake_now'] - 50 ] + $blank, $marked( 'broken' ), 'A record that cannot be read' );
        expect_same( [ 't' => $GLOBALS['fake_now'] - 50 ] + $blank, $marked( [ 't' => 'now', 'class' => [], 'message' => str_repeat( 'm', 1201 ), 'line' => '3' ] ), 'Values of the wrong type or too long' );
        $GLOBALS['fake_links'][ key_of( $error ) ] = true;
        expect_same( null, Guard::status()['error'], 'A symlink is not a record' );
        unset( $GLOBALS['fake_links'] );
        unlink( $error );
        expect_same( null, Guard::status()['error'], 'No error' );
        expect_same( [ 'Error: TypeError: Broken (x.php line 3, PHP 8.1.2).', 'Error: TypeError (x.php line 3, PHP 8.1.2).', '' ], [ Guard::errorDetail( [ 'message' => 'Broken' ] + $record ),
            Guard::errorDetail( [ 'message' => '' ] + $record ), Guard::errorDetail( $blank ) ], 'The details of an error' );

        // 每小時彙總超過一天沒執行（WP-Cron 沒有在跑，或用不了資料夾）：從上次執行，或上次改設定起算；打開分頁時的彙總不算，關閉時不看。
        $late = static function ( int $job, int $saved, string $mode = 'observe' ): bool {
            guard_store( Guard::STATS_OPTION, json_encode( [ 'v' => 1, 't' => $GLOBALS['fake_now'], 'h' => $job ] ) );
            guard_store( Guard::REV_OPTION, array_replace( $GLOBALS['options'][ Guard::REV_OPTION ], [ 'time' => $saved ] ) );
            $settings = maybe_unserialize( $GLOBALS['alloptions'][ Guard::OPTION ] );
            guard_store( Guard::OPTION, [ 'mode' => $mode ] + $settings, true );
            $late = Guard::status()['late'];
            guard_store( Guard::OPTION, $settings, true );
            return $late;
        };
        $day = $GLOBALS['fake_now'] - 86400;
        expect_same( [ true, false, false, true, false ], [ $late( $day - 1, $day - 1 ), $late( $day, $day - 1 ), $late( 0, $day ), $late( 0, 0 ), $late( 0, 0, 'off' ) ], 'The hourly job has not run for a day' );
        // 打開分頁時先彙總一次：上次彙總是 10 分鐘以前（或時間在未來）時；併計數檔最多花 2 秒，沒併完的留給下一次。
        foreach ( [ [ 0, false ], [ -599, false ], [ -600, true ], [ 599, false ], [ 600, true ] ] as [ $offset, $expected ] ) {
            guard_store( Guard::STATS_OPTION, json_encode( [ 'v' => 1, 't' => $GLOBALS['fake_now'] + $offset ] ) );
            $GLOBALS['option_writes'] = [];
            $GLOBALS['cron'] = [];
            Guard::refresh();
            expect_same( [ $expected, [ Guard::HOURLY_HOOK ] ], [ in_array( Guard::STATS_OPTION, $GLOBALS['option_writes'], true ), array_keys( $GLOBALS['cron'] ) ], 'Opening the tab, last rollup ' . $offset . ' s away' );
        }
        $write = static function () use ( $guardDir ): void {
            foreach ( [ 3, 4, 5 ] as $ago ) {
                file_put_contents( $guardDir . '/cnt/' . gmdate( 'YmdH', $GLOBALS['fake_now'] - $ago * 3600 ) . '-g0.json', '{"n":{"anon|miss|2xx|admit":[1,1,1,1]}}' );
            }
        };
        $write();
        guard_store( Guard::STATS_OPTION, '' );
        $GLOBALS['clock_step'] = 0.7;
        Guard::refresh();
        expect_same( 1, count( glob( $guardDir . '/cnt/*' ) ), 'Merging stops after two seconds' );
        $write();
        Guard::hourly();
        expect_same( [], glob( $guardDir . '/cnt/*' ), 'The hourly event merges everything' );
        unset( $GLOBALS['clock_step'], $GLOBALS['fake_now'] );
        Guard::saveSettings( [ 'mode' => 'off' ], 'admin' );
        guard_store( Guard::STATS_OPTION, '' );
        $GLOBALS['option_writes'] = [];
        Guard::refresh();
        expect_same( [ [], [] ], [ $GLOBALS['option_writes'], $GLOBALS['cron'] ], 'Nothing happens with observation off' );

        // 十六、YS_CACHE_GUARD 為 false（子程序）。
        [ $disabledCode, $disabledOutput ] = run_php( [ __FILE__, '--disabled' ] );
        expect_same( 0, $disabledCode, "YS_CACHE_GUARD false:\n" . $disabledOutput );

        // 十七、停用外掛：刪除防護資料夾、取消排程、刪除 runtime 與 stats；保留管理員的設定與金鑰。
        expect_same( true, Guard::saveSettings( [ 'mode' => 'observe' ], 'admin' ), 'Turn observation on' );
        is_dir( $guardDir . '/slots' ) || mkdir( $guardDir . '/slots' );
        file_put_contents( $guardDir . '/slots/g0', '' );
        file_put_contents( $off, '' );
        guard_store( Guard::STATS_OPTION, [ '20261216' => [] ] );
        $GLOBALS['cleared_hooks'] = [];
        Guard::deactivate();
        expect_same( [ false, [ Guard::HOURLY_HOOK ] ], [ file_exists( $guardDir ), $GLOBALS['cleared_hooks'] ], 'Deactivation removes the folder and the schedule' );
        expect_same( [ false, false, true, true ], [ isset( $GLOBALS['options'][ Guard::RUNTIME_OPTION ] ), isset( $GLOBALS['options'][ Guard::STATS_OPTION ] ),
            isset( $GLOBALS['options'][ Guard::OPTION ] ), isset( $GLOBALS['options'][ Guard::SECRET_OPTION ] ) ], 'and the runtime values and statistics, not the settings or the secret' );

        // 十八、翻譯：提示的中文與設計相同，.mo 已重新編譯。
        $po = (string) file_get_contents( $repository . 'languages/ys-cache-zh_TW.po' );
        $mo = (string) file_get_contents( $repository . 'languages/ys-cache-zh_TW.mo' );
        foreach ( [
            'The early cache reader failed to load, so WordPress is generating every page.' => '提前快取的讀取器載入失敗，目前所有頁面都由 WordPress 產生。',
            'Observation mode' => '觀察模式',
            'Stop now' => '立即停用',
            'Download diagnostics' => '下載診斷包',
            'The number of PHP workers is not known yet. Enter pm.max_children from the PHP-FPM settings, or ask your host for it.' => '還不知道這個網站有多少個 PHP 工作程序。請填入 PHP-FPM 設定的 pm.max_children，或詢問主機商。',
        ] as $english => $chinese ) {
            expect_same( true, str_contains( $po, 'msgid "' . $english . "\"\nmsgstr \"" . $chinese . '"' ), 'The translation of: ' . $english );
            expect_same( true, str_contains( $mo, $english ) && str_contains( $mo, $chinese ), 'The compiled translation of: ' . $english );
        }

        echo "Guard WordPress-side checks passed.\n";
    } finally {
        remove_tree( $root );
    }
}
