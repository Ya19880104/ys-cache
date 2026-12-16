<?php
// DoS 防護的 WordPress 端（YSCacheGuard，設計 9.6 第 4、8、9 步）。這裡確認：
// - 防護資料夾：路徑規則、只在網頁請求建立（命令列不建立）、symlink、權限與擁有者檢查（3.4 節）。
// - config.json：結構與鍵的順序（configPayload() 的說明）、hash、同樣的設定寫兩次逐位元組相同、ensure() 只在不一致時重寫、
//   模式關閉時刪除 config.json、永遠不碰 guard.off；改寫上限只算成功的 auto 與 repair，管理員與命令列不受限；Windows 上 rename 退避重試。
// - 救援：rescueOff()、rescueOn()；只有管理員與命令列能開啟觀察模式。
// - 儲存防護設定不會清除快取：YSCacheEarly::observeChanges() 與 YSCacheInvalidation::optionChanged() 都不認 ys_cache_guard*。
// - 清除紀錄：每個呼叫位置各寫一行（巢狀的清除只算一次）、觸發來源、掛勾、使用者、命令列旗標、達到 1 MB 輪替、不在防護資料夾以外寫入。
// - 讀取器失敗標記：產生的 drop-in 在子程序裡載入會丟出例外的讀取器，標記出現、60 秒內不重寫、不建立資料夾，頁面照常交給
//   WordPress；設定頁與全站後台的提示。
// - 停用外掛的清理；YS_CACHE_GUARD 為 false 時（子程序）完全不動作，讀取器失敗提示照常顯示。
// Windows 沒有 posix 擴充：以 posix_geteuid() 替身，以及 YangSheep\Cache 命名空間裡的 is_link()、fileperms()、fileowner()、rename()
// 替身模擬 symlink、權限、擁有者與 rename 失敗。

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

    /** 測試替身：$GLOBALS['fake_owner'] 列出的路徑屬於指定的使用者。 */
    function fileowner( $path ) {
        return $GLOBALS['fake_owner'][ guard_test_key( (string) $path ) ] ?? \fileowner( $path );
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
    use YangSheep\Cache\YSCacheGuard as Guard;
    use YangSheep\Cache\YSCacheInvalidation as Invalidation;
    use YangSheep\Cache\YSCacheStorage as Storage;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    // 子程序：在 WordPress 載入前的位置執行產生的 drop-in（與 wp-settings.php 相同，ABSPATH 已經定義），之後印出 wordpress：
    // 代表 drop-in 沒有任何輸出，請求照常交給 WordPress。
    if ( ( $argv[1] ?? '' ) === '--dropin' ) {
        define( 'ABSPATH', (string) ( $argv[3] ?? '' ) );
        include (string) ( $argv[2] ?? '' );
        echo 'wordpress';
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

    /** 選項快取：與 WordPress 相同存序列化過的原值，永遠與「資料庫」一致。 */
    function wp_cache_get( string $key, string $group = '' ) {
        if ( $group !== 'options' || ! array_key_exists( $key, $GLOBALS['options'] ?? [] ) ) {
            return false;
        }
        return maybe_serialize( $GLOBALS['options'][ $key ] );
    }

    function wp_cache_delete( string $key, string $group = '' ): bool {
        return true;
    }

    /** 與 WordPress 相同：值沒變不寫入；寫入後觸發 added_option 或 updated_option。自動載入旗標記在 autoload。 */
    function update_option( string $name, $value, $autoload = null ): bool {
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

    function current_user_can( string $capability ): bool {
        return $GLOBALS['can'] ?? true;
    }

    function get_current_user_id(): int {
        return $GLOBALS['user_id'] ?? 0;
    }

    /** 測試替身：Polylang 的 language 分類沒有公開的彙整頁。 */
    function is_taxonomy_viewable( string $taxonomy ): bool {
        return false;
    }

    function get_current_screen() {
        return isset( $GLOBALS['screen'] ) ? (object) [ 'id' => $GLOBALS['screen'] ] : null;
    }

    function admin_url( string $path = '' ): string {
        return 'https://store.example.test/wp-admin/' . $path;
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

    function wp_clear_scheduled_hook( string $hook ): int {
        $GLOBALS['cleared_hooks'][] = $hook;
        return 0;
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

    function remove_tree( string $path ): void {
        if ( is_dir( $path ) && ! \is_link( $path ) ) {
            foreach ( scandir( $path ) ?: [] as $name ) {
                if ( $name !== '.' && $name !== '..' ) {
                    remove_tree( $path . '/' . $name );
                }
            }
            @rmdir( $path );
        } elseif ( file_exists( $path ) || \is_link( $path ) ) {
            @unlink( $path );
        }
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

    // 讀取器的替身：被呼叫時丟出例外（讀取器與 drop-in 版本不一致）；語法錯誤（在 PHP 8.0 載入 PHP 8.1 的語法）。
    $readerThrows = "<?php\nreturn static function ( array \$config ): void {\n    throw new \\RuntimeException( 'Reader exploded for the guard test' );\n};\n";
    $readerBroken = "<?php\nreturn static fn ( array \$config ) => ;\n";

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
            'YSCacheIntegrations', 'YSCacheAliases', 'Database/YSCacheSettingsRepo', 'YSCacheGuard' ] as $file ) {
            require $repository . 'src/' . $file . '.php';
        }
        // 這支測試在命令列執行，但模擬網頁請求（命令列的部分另外切換）。
        set_static( Storage::class, 'sapi', 'fpm-fcgi' );
        set_static( Guard::class, 'fpm', static function () {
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
            expect_same( [ false, false, false ], [ Guard::saveSettings( [ 'mode' => 'observe' ], 'admin' ), Guard::writeConfig( 'admin' ), Guard::rescueOn() ],
                'Nothing can turn the guard on' );
            expect_same( [ false, [] ], [ file_exists( $guardDir ), $GLOBALS['option_writes'] ], 'No folder and no option write' );
            file_put_contents( $marker, json_encode( [ 't' => time(), 'class' => 'ParseError', 'message' => 'syntax error', 'file' => 'early-cache.php',
                'line' => 12, 'php' => '8.0.30' ] ) );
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
        expect_same( true, in_array( [ [ Guard::class, 'notices' ], 1, 10 ], $GLOBALS['hooks']['admin_notices'] ?? [], true ), 'The notices are registered' );

        // 一、沒有設定：觀察模式關閉，網頁請求的 ensure() 不建立資料夾、不查詢也不寫入任何選項；清除紀錄與 touch() 也不動作。
        expect_same( [ 'mode' => 'off', 'workers' => 0, 'cron_sources' => [], 'cf_ranges' => [], 'tele_routes' => [], 'tele_actions' => [] ], Guard::settings(),
            'Observation is off by default' );
        $GLOBALS['option_reads'] = [];
        $GLOBALS['option_writes'] = [];
        $GLOBALS['primed'] = [];
        Guard::ensure();
        Guard::setTrigger( 'cpfence_settings' );
        Guard::notePurge( 'site', 'settings' );
        Guard::touch();
        expect_same( [ false, [], [], [] ], [ file_exists( $guardDir ), $GLOBALS['option_reads'], $GLOBALS['option_writes'], $GLOBALS['primed'] ],
            'A site without observation pays nothing: no folder, no option query and no write' );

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
        guard_store( 'active_plugins', [ 'woocommerce/woocommerce.php', 'ys-cart/ys-cart.php', 'ys-cache/ys-cache.php' ], true );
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
        expect_same( true, Guard::saveSettings( [ 'mode' => 'observe', 'workers' => '8', 'cron_sources' => "10.169.0.69\n127.0.0.1 bogus, ::ffff:10.0.0.5\n10.169.0.69",
            'cf_ranges' => [ '2400:cb00::/32', '173.245.48.0/20', '10.0.0.0/33', '0.0.0.0/7', '2000::/15', 'x' ], 'tele_routes' => [ 'PYS/v1/Events', 'pys-facebook/v1/event', 'bad route', 'single' ],
            'tele_actions' => [ 'pys_api_event', 'bad action!' ] ], 'admin' ), 'An administrator turns observation on' );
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
            'paths', 'endpoints', 'cron_sources', 'cf_ranges', 'tele_routes', 'tele_actions' ], array_keys( $decoded ), 'The documented keys in the documented order' );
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
        expect_same( [ [ 'thankyou', 'store/結帳/thankyou/' ], [ 'category', 'product-category/' ], [ 'checkout', 'store/結帳/' ], [ 'tag', 'product-tag/' ],
            [ 'account', 'my-account/' ], [ 'cart', 'cart/' ], [ 'shop', 'shop/' ] ], $decoded['paths'],
            'Page paths from stored IDs and post_name chains, and the stored permalink bases, longest first (the product base under shop/ gives way to the shop page)' );
        expect_same( [ 'order_received' => 'order-received', 'order_pay' => 'order-pay' ], $decoded['endpoints'], 'Stored endpoint names, with the default when missing' );
        expect_same( [ '10.0.0.5', '10.169.0.69', '127.0.0.1' ], $decoded['cron_sources'], 'Valid internal cron sources, canonical and sorted' );
        expect_same( [ '173.245.48.0/20', '2400:cb00::/32' ], $decoded['cf_ranges'], 'Valid extra Cloudflare ranges (wider than /8 or /16 means trusting everyone)' );
        expect_same( [ [ 'pys-facebook/v1/event', 'pys/v1/events' ], [ 'pys_api_event' ] ], [ $decoded['tele_routes'], $decoded['tele_actions'] ],
            'Valid telemetry routes and actions' );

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
        Guard::ensure();
        expect_same( [ 0, [], $first ], [ $GLOBALS['config_renames'], $GLOBALS['option_writes'], (string) file_get_contents( $config ) ],
            'ensure() leaves a matching file alone without writing anything' );
        guard_set_auto( [] );
        unlink( $config );
        Guard::ensure();
        expect_same( [ 1, $first, 1 ], [ $GLOBALS['config_renames'], (string) file_get_contents( $config ), count( guard_state()['auto'] ) ],
            'ensure() puts a missing file back with the same bytes, and the repair counts toward the hourly limit' );
        file_put_contents( $config, '{"v":1}' );
        touch( $config, time() - 120 );
        Guard::ensure();
        expect_same( [ 2, $first ], [ $GLOBALS['config_renames'], (string) file_get_contents( $config ) ], 'ensure() rewrites a file that changed' );
        touch( $config, time() - 300 );
        $GLOBALS['option_writes'] = [];
        Guard::ensure();
        expect_same( [ 2, $first, [] ], [ $GLOBALS['config_renames'], (string) file_get_contents( $config ), $GLOBALS['option_writes'] ],
            'Only the modification time changed: nothing is rewritten' );
        $GLOBALS['option_writes'] = [];
        Guard::touch();
        expect_same( [ [ Guard::REV_OPTION ], $rev['rev'] + 1, $first ], [ $GLOBALS['option_writes'], $GLOBALS['options'][ Guard::REV_OPTION ]['rev'], (string) file_get_contents( $config ) ],
            'touch() only bumps the revision' );
        $GLOBALS['fpm_status'] = false;
        Guard::ensure();
        $second = (string) file_get_contents( $config );
        expect_same( [ 3, $rev['rev'] + 1, 3 ], [ $GLOBALS['config_renames'], json_decode( $second, true )['rev'], count( guard_state()['auto'] ) ],
            'The next web request writes the new revision as an automatic rewrite' );
        // 內容只依選項：這次請求的主機、home_url() 的語言前綴都不影響。
        $_SERVER['HTTP_HOST'] = 'other.example.test';
        $GLOBALS['home_url_prefix'] = '/en';
        expect_same( json_decode( $second, true ), Guard::configPayload() + [ 'hash' => json_decode( $second, true )['hash'] ], 'The payload ignores the request' );
        unset( $_SERVER['HTTP_HOST'], $GLOBALS['home_url_prefix'] );
        // 重設金鑰：新的金鑰、新的 rev，管理員的寫入不算進上限。
        $oldSecret = $decoded['secret'];
        Guard::resetSecret();
        $third = json_decode( (string) file_get_contents( $config ), true );
        expect_same( [ true, $rev['rev'] + 2, 3 ], [ $third['secret'] !== $oldSecret && $third['secret'] === $GLOBALS['options'][ Guard::SECRET_OPTION ], $third['rev'],
            count( guard_state()['auto'] ) ], 'Resetting the secret writes the new secret right away' );
        // 主設定儲存（YSCacheSettingsRepo::save()）只遞增 rev；下一個網頁請求的自動改寫先重新收集執行期的值（設計 3.10 節）。
        guard_store( 'WPLANG', 'ja', true );
        expect_same( true, Repo::save( Repo::defaults() ), 'Save the main settings' );
        expect_same( [ $rev['rev'] + 3, $third['rev'] ], [ $GLOBALS['options'][ Guard::REV_OPTION ]['rev'], json_decode( (string) file_get_contents( $config ), true )['rev'] ],
            'Saving the main settings bumps the revision and leaves config.json to the next web request' );
        Guard::ensure();
        $fourth = json_decode( (string) file_get_contents( $config ), true );
        expect_same( [ 'ja', $rev['rev'] + 4 ], [ $fourth['locale'], $fourth['rev'] ], 'The automatic rewrite collects the runtime values first' );

        // 五、改寫上限：一小時內最多 6 次成功的 auto 與 repair；失敗、管理員與命令列的寫入都不算，也不受限。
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
        $GLOBALS['screen'] = 'dashboard';
        expect_same( true, str_contains( guard_notices(), 'more than 6 times in an hour' ), 'The administrator sees why config.json stopped changing' );
        expect_same( [ true, true, 6 ], [ Guard::writeConfig( 'admin' ), Guard::writeConfig( 'cli' ), count( guard_state()['auto'] ) ],
            'Administrator and command-line writes are never limited and never counted' );
        unlink( $config );
        Guard::ensure();
        expect_same( false, is_file( $config ), 'ensure() respects the limit' );
        Guard::touch();
        guard_store( 'WPLANG', 'fr_FR', true );
        $runtime = $GLOBALS['options'][ Guard::RUNTIME_OPTION ];
        Guard::ensure();
        expect_same( [ false, $runtime ], [ is_file( $config ), $GLOBALS['options'][ Guard::RUNTIME_OPTION ] ],
            'An automatic rewrite after touch() respects the limit too, without collecting the runtime values' );
        guard_store( 'WPLANG', 'zh_TW', true );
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
        $GLOBALS['rename_failures'] = 0;
        expect_same( [ 'config.json' ], array_values( array_diff( scandir( $guardDir ) ?: [], [ '.', '..' ] ) ), 'No temporary file is left behind' );

        // 七、guard.off：ensure() 永遠不刪。模式關閉（另一個程序改了選項）時 ensure() 刪除 config.json，不再寫回。
        file_put_contents( $off, '' );
        Guard::ensure();
        expect_same( [ true, true ], [ is_file( $off ), is_file( $config ) ], 'ensure() never deletes guard.off' );
        guard_store( Guard::OPTION, array_replace( Guard::settings(), [ 'mode' => 'off' ] ), true );
        Guard::ensure();
        expect_same( [ false, true ], [ is_file( $config ), is_file( $off ) ], 'With observation off, ensure() deletes config.json and keeps guard.off' );
        Guard::ensure();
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
        Guard::ensure();
        expect_same( false, is_file( $config ), 'The next web request deletes config.json' );
        expect_same( true, Guard::rescueOn(), 'Turn it back on from the settings page' );
        set_static( Storage::class, 'sapi', 'cli' );
        expect_same( [ true, true, false ], [ Guard::rescueOff( 'cli' ), is_file( $off ), is_file( $config ) ], 'The folder owner on the command line writes the marker' );
        expect_same( [ true, false, true, 'observe' ], [ Guard::rescueOn(), is_file( $off ), is_file( $config ), Guard::settings()['mode'] ],
            'and turns it back on' );
        guard_set_auto( [] );
        unlink( $config );
        Guard::ensure();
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
        // 達到 1 MB 時改名成 .1。
        file_put_contents( $purges, str_repeat( "x\n", 524288 ) );
        Guard::setTrigger( '' );
        Guard::notePurge( 'site', 'settings' );
        expect_same( [ 1048576, [ [ 'site', 'settings', '-', '0', '0' ] ] ], [ filesize( $purges . '.1' ), guard_purges( $purges ) ], 'The log rotates at 1 MB' );
        // 不在防護資料夾以外寫入：purges.tsv 是 symlink、資料夾不在（不建立）、觀察關閉，都不寫。
        $GLOBALS['fake_links'][ key_of( $purges ) ] = true;
        Guard::setTrigger( '' );
        Guard::notePurge( 'site', 'settings' );
        unset( $GLOBALS['fake_links'] );
        expect_same( 1, count( guard_purges( $purges ) ), 'A symlinked log is not written' );
        remove_tree( $guardDir );
        $storage = scandir( YS_CACHE_STORAGE_ROOT );
        Guard::setTrigger( '' );
        Guard::notePurge( 'site', 'settings' );
        expect_same( [ false, $storage ], [ file_exists( $guardDir ), scandir( YS_CACHE_STORAGE_ROOT ) ], 'Without the folder nothing is written anywhere' );
        Guard::ensure();
        expect_same( true, is_file( $config ), 'The next web request rebuilds the folder and config.json' );
        expect_same( true, Guard::saveSettings( [ 'mode' => 'off' ], 'admin' ), 'Turn observation off' );
        Guard::setTrigger( '' );
        Guard::notePurge( 'site', 'settings' );
        expect_same( [ false, false ], [ is_file( $purges ), is_file( $config ) ], 'With observation off nothing is recorded and config.json is gone' );

        // 十一、collect()：W 依 3.5 節偵測（static 取 total；碰過上限取 max active；FPM 重新啟動時 W_fpm 與 W_seen 歸零；W 已知時 total 比它大也取），
        // 值有變才遞增 rev。W 未知時池大小 32。
        expect_same( true, Guard::saveSettings( [ 'mode' => 'observe', 'workers' => 0 ], 'admin' ), 'Turn observation on without a manual W' );
        $GLOBALS['fpm_status'] = [ 'process-manager' => 'dynamic', 'start-time' => 100, 'total-processes' => 5, 'max-active-processes' => 5, 'max-children-reached' => 0 ];
        Guard::collect();
        expect_same( [ 0, '', 32 ], [ Guard::configPayload()['workers'], Guard::configPayload()['workers_src'], Guard::configPayload()['slots'] ],
            'A dynamic pool that never hit its limit tells nothing: W stays unknown' );
        $GLOBALS['fpm_status'] = [ 'process manager' => 'static', 'start time' => 100, 'total processes' => 12, 'max active processes' => 3, 'max children reached' => 0 ];
        Guard::collect();
        expect_same( [ 12, 'fpm', 16 ], [ Guard::configPayload()['workers'], Guard::configPayload()['workers_src'], Guard::configPayload()['slots'] ],
            'A static pool gives its size (status keys with spaces are accepted)' );
        $GLOBALS['fpm_status'] = [ 'process-manager' => 'dynamic', 'start-time' => 100, 'total-processes' => 9, 'max-active-processes' => 14, 'max-children-reached' => 2 ];
        Guard::collect();
        expect_same( 14, Guard::configPayload()['workers'], 'After the limit was hit, max active processes is the limit' );
        $GLOBALS['fpm_status'] = [ 'process-manager' => 'dynamic', 'start-time' => 100, 'total-processes' => 20, 'max-active-processes' => 20, 'max-children-reached' => 0 ];
        Guard::collect();
        expect_same( 20, Guard::configPayload()['workers'], 'More processes than the known W raise it' );
        $rev = $GLOBALS['options'][ Guard::REV_OPTION ]['rev'];
        Guard::collect();
        expect_same( $rev, $GLOBALS['options'][ Guard::REV_OPTION ]['rev'], 'Nothing changed: the revision stays' );
        $runtime = $GLOBALS['options'][ Guard::RUNTIME_OPTION ];
        guard_store( Guard::RUNTIME_OPTION, array_replace( $runtime, [ 'w_seen' => 30 ] ) );
        expect_same( [ 30, 'seen', 34 ], [ Guard::configPayload()['workers'], Guard::configPayload()['workers_src'], Guard::configPayload()['slots'] ], 'W seen by the drop-in' );
        $GLOBALS['fpm_status'] = [ 'process-manager' => 'dynamic', 'start-time' => 200, 'total-processes' => 3, 'max-active-processes' => 3, 'max-children-reached' => 0 ];
        Guard::collect();
        expect_same( [ 0, 0, 200, $rev + 1 ], [ $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['w_fpm'], $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['w_seen'],
            $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['fpm_start'], $GLOBALS['options'][ Guard::REV_OPTION ]['rev'] ], 'An FPM restart starts the detection over' );
        expect_same( true, Guard::saveSettings( [ 'workers' => 8 ], 'admin' ), 'Set a manual W' );
        $GLOBALS['fpm_status'] = [ 'process-manager' => 'static', 'start-time' => 200, 'total-processes' => 8 ];
        Guard::collect();
        expect_same( [ 8, 8, 'manual' ], [ $GLOBALS['options'][ Guard::RUNTIME_OPTION ]['w_fpm'], Guard::configPayload()['workers'], Guard::configPayload()['workers_src'] ],
            'The manual W wins a tie' );
        $GLOBALS['fpm_status'] = [ 'process-manager' => 'static', 'start-time' => 200, 'total-processes' => 999 ];
        Guard::collect();
        expect_same( [ 256, 260 ], [ Guard::configPayload()['workers'], Guard::configPayload()['slots'] ], 'W is capped at 256' );
        $GLOBALS['fpm_status'] = false;
        $runtime = $GLOBALS['options'][ Guard::RUNTIME_OPTION ];
        Guard::collect();
        expect_same( $runtime, $GLOBALS['options'][ Guard::RUNTIME_OPTION ], 'Without FPM status nothing changes' );
        // WooCommerce 的 session 篩選器（WooCommerce 自己也用它）；沒有 WooCommerce 時這些值是空的、也沒有商店頁與固定網址前綴。
        $GLOBALS['filters']['woocommerce_cookie'] = 'custom_session';
        $GLOBALS['filters']['woocommerce_session_handler'] = 'Custom_Session_Handler';
        Guard::collect();
        expect_same( [ 'custom_session', 'Custom_Session_Handler' ], [ Guard::configPayload()['woo_cookie'], Guard::configPayload()['woo_handler'] ],
            'The session cookie and handler WooCommerce really uses' );
        unset( $GLOBALS['filters'] );
        guard_store( 'active_plugins', [ 'ys-cache/ys-cache.php' ], true );
        Guard::collect();
        expect_same( [ '', '', [] ], [ Guard::configPayload()['woo_cookie'], Guard::configPayload()['woo_handler'], Guard::configPayload()['paths'] ],
            'Without WooCommerce or YS CART there are no session cookie and no shop paths' );
        guard_store( 'active_plugins', [ 'woocommerce/woocommerce.php' ], true );
        guard_store( 'woocommerce_permalinks', [ 'product_base' => '/%E5%95%86%E5%93%81', 'category_base' => '', 'tag_base' => 'tag/%product_tag%' ], true );
        guard_store( 'woocommerce_checkout_pay_endpoint', 'pay/now' );
        Guard::collect();
        expect_same( [ [ 'category', 'product-category/' ], [ 'checkout', 'store/結帳/' ], [ 'account', 'my-account/' ], [ 'product', '商品/' ], [ 'cart', 'cart/' ],
            [ 'shop', 'shop/' ], [ 'tag', 'tag/' ] ], Guard::configPayload()['paths'], 'Decoded bases, defaults for empty ones, no YS CART pages without YS CART' );
        expect_same( 'order-pay', Guard::configPayload()['endpoints']['order_pay'], 'An endpoint with a slash falls back to the default' );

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
        expect_same( true, Guard::saveSettings( [ 'workers' => 256, 'cron_sources' => $sources, 'cf_ranges' => $ranges, 'tele_routes' => $routes, 'tele_actions' => $actions ], 'admin' ),
            'Save the longest settings' );
        $settings = Guard::settings();
        expect_same( [ 4, 16, 16, 16 ], [ count( $settings['cron_sources'] ), count( $settings['cf_ranges'] ), count( $settings['tele_routes'] ), count( $settings['tele_actions'] ) ],
            'Each list is capped' );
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
        guard_store( Guard::RUNTIME_OPTION, [ 'woo_cookie' => str_repeat( 'w', 128 ), 'woo_handler' => str_repeat( 'H', 100 ), 'login_cookie' => str_repeat( 'l', 128 ),
            'salt_fp' => str_repeat( 'f', 64 ), 'locale' => str_repeat( 'z', 20 ), 'paths' => $paths,
            'endpoints' => [ 'order_received' => str_repeat( 'é', 10 ), 'order_pay' => str_repeat( 'p', 64 ) ], 'w_fpm' => 0, 'fpm_start' => 0, 'w_seen' => 0 ] );
        expect_same( true, Guard::writeConfig( 'admin' ), 'Write the largest config.json' );
        $largest = (string) file_get_contents( $config );
        $payload = Guard::configPayload();
        expect_same( [ true, 12, 8, 20, 128, 100 ], [ strlen( $largest ) <= 8192, count( $payload['paths'] ), count( $payload['cron_sources'] ), strlen( $payload['locale'] ),
            strlen( $payload['woo_cookie'] ), strlen( $payload['woo_handler'] ) ], 'The largest config.json stays within 8 KB (12 paths, 8 cron sources)' );
        expect_same( [ 'fe80:eeee:eeee:eeee:eeee:eeee:eeee:eee3', 'fe80:eeee:eeee:eeee:eeee:eeee:eeee:eee4', 'fe80:eeee:eeee:eeee:eeee:eeee:eeee:eee5',
            'fe80:eeee:eeee:eeee:eeee:eeee:eeee:eee6' ], array_slice( $payload['cron_sources'], 0, 4 ), 'The four most recently seen learned sources' );
        expect_same( false, in_array( [ 'cart', str_repeat( 'é', 32 ) . '/' ], $payload['paths'], true ), 'A path over the length limit is dropped' );
        expect_same( str_repeat( 'é', 10 ), $payload['endpoints']['order_received'], 'Non-ASCII endpoints are kept (escaped in the file)' );
        guard_store( Guard::LEARNED_OPTION, [] );

        // 十三、讀取器失敗標記：drop-in 載入讀取器失敗時照常交給 WordPress，並在儲存區（不是防護資料夾）留下標記，每 60 秒最多寫一次，不建立資料夾。
        $dropin = WP_CONTENT_DIR . '/advanced-cache.php';
        $code = (string) file_get_contents( $dropin );
        expect_same( true, str_contains( $code, 'dirname( ' . var_export( $early, true ) . " ) . '/early-reader-error.json'" ),
            'The marker sits next to the early storage directory that the drop-in already carries' );
        [ $lintCode, $lintOutput ] = run_php( [ $repository . 'tools/php80-lint.php', $dropin ] );
        expect_same( 0, $lintCode, "The generated drop-in keeps PHP 8.0 syntax:\n" . $lintOutput );
        @unlink( $marker );
        expect_same( [ 0, 'wordpress' ], run_php( [ __FILE__, '--dropin', $dropin, ABSPATH ] ), 'A failing reader hands the request to WordPress without output' );
        $record = json_decode( (string) file_get_contents( $marker ), true );
        expect_same( [ 't', 'class', 'message', 'file', 'line', 'php' ], array_keys( (array) $record ), 'The marker fields' );
        expect_same( [ 'RuntimeException', 'Reader exploded for the guard test', 'early-cache.php', 3, PHP_VERSION, true ],
            [ $record['class'], $record['message'], $record['file'], $record['line'], $record['php'], abs( $record['t'] - time() ) < 60 ], 'The marker names the failure' );
        file_put_contents( YS_CACHE_DIR . 'templates/early-cache.php', $readerBroken );
        expect_same( [ 0, 'wordpress' ], run_php( [ __FILE__, '--dropin', $dropin, ABSPATH ] ), 'A reader that does not parse also hands the request to WordPress' );
        expect_same( 'RuntimeException', json_decode( (string) file_get_contents( $marker ), true )['class'], 'Within 60 seconds the marker is not rewritten' );
        touch( $marker, time() - 61 );
        run_php( [ __FILE__, '--dropin', $dropin, ABSPATH ] );
        $record = json_decode( (string) file_get_contents( $marker ), true );
        expect_same( [ 'ParseError', 'early-cache.php', 2 ], [ $record['class'], $record['file'], $record['line'] ], 'After 60 seconds the marker is rewritten' );
        $storageArea = dirname( $early );
        rename( $storageArea, $storageArea . '-moved' );
        try {
            expect_same( [ 0, 'wordpress' ], run_php( [ __FILE__, '--dropin', $dropin, ABSPATH ] ), 'Without the storage area the request still goes to WordPress' );
            expect_same( false, file_exists( $storageArea ), 'and no directory is created' );
        } finally {
            rename( $storageArea . '-moved', $storageArea );
        }
        // 提示：24 小時內、比目前的 drop-in 新的標記；所有網站都有（觀察關閉也一樣），只給管理員看。
        expect_same( true, Guard::saveSettings( [ 'mode' => 'off' ], 'admin' ), 'Turn observation off' );
        $error = Guard::readerError();
        expect_same( [ 'ParseError', 'early-cache.php', 2, PHP_VERSION ], [ $error['class'] ?? null, $error['file'] ?? null, $error['line'] ?? null, $error['php'] ?? null ],
            'readerError() returns the marker' );
        // 另一個外掛的 drop-in（修改時間不變）：YS CACHE 的讀取器根本不會載入，留下的標記不算。
        $ownCode = (string) file_get_contents( $dropin );
        $ownTime = (int) filemtime( $dropin );
        file_put_contents( $dropin, "<?php\n// Another cache plugin.\n" );
        touch( $dropin, $ownTime );
        expect_same( null, Guard::readerError(), 'With another plugin\'s drop-in the marker is not reported' );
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
        file_put_contents( $marker, 'not json' );
        expect_same( [ true, false ], [ str_contains( guard_notices(), 'The early cache reader failed to load' ), str_contains( guard_notices(), 'line' ) ],
            'An unreadable marker still means the reader failed' );
        $dropinTime = (int) filemtime( $dropin );
        file_put_contents( $marker, json_encode( [ 't' => $dropinTime - 1, 'class' => 'ParseError', 'message' => '', 'file' => 'early-cache.php', 'line' => 2, 'php' => PHP_VERSION ] ) );
        expect_same( null, Guard::readerError(), 'A failure before the drop-in was last rewritten is over' );
        file_put_contents( $marker, json_encode( [ 't' => time() - 86401, 'class' => 'ParseError', 'message' => '', 'file' => 'early-cache.php', 'line' => 2, 'php' => PHP_VERSION ] ) );
        touch( $dropin, time() - 90000 );
        expect_same( [ null, '' ], [ Guard::readerError(), guard_notices() ], 'A failure older than 24 hours is over' );
        unlink( $marker );
        expect_same( null, Guard::readerError(), 'No marker, no failure' );

        // 十四、YS_CACHE_GUARD 為 false（子程序）。
        [ $disabledCode, $disabledOutput ] = run_php( [ __FILE__, '--disabled' ] );
        expect_same( 0, $disabledCode, "YS_CACHE_GUARD false:\n" . $disabledOutput );

        // 十五、停用外掛：刪除防護資料夾、取消排程、刪除 runtime 與 stats；保留管理員的設定與金鑰。
        expect_same( true, Guard::saveSettings( [ 'mode' => 'observe' ], 'admin' ), 'Turn observation on' );
        mkdir( $guardDir . '/slots' );
        file_put_contents( $guardDir . '/slots/g0', '' );
        file_put_contents( $off, '' );
        guard_store( Guard::STATS_OPTION, [ '20261216' => [] ] );
        $GLOBALS['cleared_hooks'] = [];
        Guard::deactivate();
        expect_same( [ false, [ Guard::HOURLY_HOOK ] ], [ file_exists( $guardDir ), $GLOBALS['cleared_hooks'] ], 'Deactivation removes the folder and the schedule' );
        expect_same( [ false, false, true, true ], [ isset( $GLOBALS['options'][ Guard::RUNTIME_OPTION ] ), isset( $GLOBALS['options'][ Guard::STATS_OPTION ] ),
            isset( $GLOBALS['options'][ Guard::OPTION ] ), isset( $GLOBALS['options'][ Guard::SECRET_OPTION ] ) ], 'and the runtime values and statistics, not the settings or the secret' );

        // 十六、翻譯：提示的中文與設計相同，.mo 已重新編譯。
        $po = (string) file_get_contents( $repository . 'languages/ys-cache-zh_TW.po' );
        $mo = (string) file_get_contents( $repository . 'languages/ys-cache-zh_TW.mo' );
        foreach ( [
            'The early cache reader failed to load, so WordPress is generating every page.' => '提前快取的讀取器載入失敗，目前所有頁面都由 WordPress 產生。',
        ] as $english => $chinese ) {
            expect_same( true, str_contains( $po, 'msgid "' . $english . "\"\nmsgstr \"" . $chinese . '"' ), 'The translation of: ' . $english );
            expect_same( true, str_contains( $mo, $english ) && str_contains( $mo, $chinese ), 'The compiled translation of: ' . $english );
        }

        echo "Guard WordPress-side checks passed.\n";
    } finally {
        remove_tree( $root );
    }
}
