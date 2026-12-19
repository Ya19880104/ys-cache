<?php
// DoS 防護的設定頁分頁（YSCacheGuardAdmin）與 WP-CLI（YSCacheGuardCli）（設計 4.1、4.3 節，9.6 第 11 步）。這裡確認：
// - 動作：先檢查權限與各自的 nonce；只把 mode 與 workers 交給 saveSettings()；立即停用、重新開啟、重設金鑰的結果與轉回的網址；
//   下載診斷包的標頭與內容（子程序：它以 exit 結束），不含先前的輸出；標頭已經送不出去時不下載。
// - 分頁：關閉、觀察中、立即停用之後各有哪些欄位與按鈕；每個表單用自己動作的 nonce、id 不重複；資料都經過跳脫；
//   YS_CACHE_GUARD 為 false 時（子程序）只有說明，不註冊任何動作。
// - 提示與狀態摘要：每一條的條件（含界線）與文字。
// - 命令列：status、off、on、export；使用者不是防護資料夾的擁有者、看到另一個暫存目錄、設定存不了、檔案寫不完；匯出的檔案只有自己讀得到。
// 防護本身用真的程式（見 tests/guard-wp.php），統計與診斷包的內容見 tests/guard-stats.php。

namespace YangSheep\Cache {
    /** 測試替身：主設定，沒有其他頁面快取。 */
    final class YSCache {
        public static function settings( bool $fresh = false ): array {
            return [ 'enabled' => true, 'early' => true, 'auto_purge' => true ];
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
    }

    /** 測試替身：$GLOBALS['other_owner'] 為真時防護資料夾屬於另一個使用者。 */
    function fileowner( $path ) {
        return ! empty( $GLOBALS['other_owner'] ) && str_ends_with( (string) $path, '-guard' ) ? 4242 : \fileowner( $path );
    }

    /** 測試替身：接下來的 $GLOBALS['short_writes'] 次只寫得進一半（磁碟滿了）。 */
    function fwrite( $handle, string $data ) {
        $short = ( $GLOBALS['short_writes'] ?? 0 ) > 0;
        $GLOBALS['short_writes'] = max( 0, ( $GLOBALS['short_writes'] ?? 0 ) - 1 );
        return \fwrite( $handle, $short ? substr( $data, 0, intdiv( strlen( $data ), 2 ) ) : $data );
    }

    /** 測試替身：$GLOBALS['umask'] 是目前的 umask（Windows 只認得擁有者的位元）。 */
    function umask( int $mask ): int {
        $before = $GLOBALS['umask'];
        $GLOBALS['umask'] = $mask;
        return $before;
    }

    /** 測試替身：記下以寫入方式打開檔案時的 umask。 */
    function fopen( string $path, string $mode ) {
        if ( $mode === 'wb' ) {
            $GLOBALS['created'][] = $GLOBALS['umask'];
        }
        return \fopen( $path, $mode );
    }
}

namespace YangSheep\Cache\Admin {
    /** 測試替身：句子以空白相連（與英文相同）。 */
    final class YSCacheAdmin {
        public static function sentences( array $sentences ): string {
            return implode( ' ', $sentences );
        }
    }

    /** 測試替身：標頭寫到 STDERR，由父程序核對。 */
    function header( string $line ): void {
        fwrite( STDERR, $line . "\n" );
    }

    /** 測試替身：$GLOBALS['headers_sent'] 為真時已經有內容送到瀏覽器。 */
    function headers_sent(): bool {
        return ! empty( $GLOBALS['headers_sent'] );
    }
}

namespace {
    use YangSheep\Cache\Admin\YSCacheGuardAdmin as Admin;
    use YangSheep\Cache\YSCacheEarly as Early;
    use YangSheep\Cache\YSCacheEarlyGuard as EarlyGuard;
    use YangSheep\Cache\YSCacheGuard as Guard;
    use YangSheep\Cache\YSCacheGuardCli as Cli;
    use YangSheep\Cache\YSCacheGuardStats as Stats;
    use YangSheep\Cache\YSCacheStorage as Storage;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    $mode = (string) ( $argv[1] ?? '' );

    set_error_handler( static function ( int $severity, string $message, string $file = '', int $line = 0 ): bool {
        if ( ! ( error_reporting() & $severity ) ) {
            return false;
        }
        throw new ErrorException( $message, 0, $severity, $file, $line );
    } );

    /** 轉址、wp_die() 與 WP_CLI::error() 都會結束程式：以例外代替。 */
    final class GuardTestStop extends RuntimeException {
    }

    final class WP_CLI {
        public static function line( string $text = '' ): void {
            $GLOBALS['cli'][] = $text;
        }

        public static function success( string $text ): void {
            $GLOBALS['cli'][] = 'Success: ' . $text;
        }

        public static function warning( string $text ): void {
            $GLOBALS['cli'][] = 'Warning: ' . $text;
        }

        public static function error( string $text ): void {
            $GLOBALS['cli'][] = 'Error: ' . $text;
            throw new GuardTestStop( 'cli' );
        }
    }

    if ( ! function_exists( 'posix_geteuid' ) ) {
        function posix_geteuid(): int {
            return 0;
        }
    }

    // ---- WordPress 的替身
    function maybe_serialize( $value ) {
        return is_array( $value ) ? serialize( $value ) : $value;
    }

    function maybe_unserialize( $value ) {
        $result = is_string( $value ) ? @unserialize( $value, [ 'allowed_classes' => false ] ) : $value;
        return $result === false && $value !== 'b:0;' ? $value : $result;
    }

    function wp_load_alloptions(): array {
        return $GLOBALS['alloptions'];
    }

    function wp_cache_get( string $key, string $group = '' ) {
        return $group === 'options' && isset( $GLOBALS['options'][ $key ] ) ? maybe_serialize( $GLOBALS['options'][ $key ] ) : false;
    }

    function wp_cache_delete( string $key, string $group = '' ): bool {
        return true;
    }

    function get_option( string $name, $default = false ) {
        return $GLOBALS['options'][ $name ] ?? $default;
    }

    /** 與 WordPress 相同：資料庫拒絕寫入時回傳 false，不丟例外。 */
    function update_option( string $name, $value, $autoload = null ): bool {
        if ( ! empty( $GLOBALS['database_down'] ) ) {
            return false;
        }
        $GLOBALS['options'][ $name ] = $value;
        if ( $autoload === true ) {
            $GLOBALS['alloptions'][ $name ] = maybe_serialize( $value );
        }
        return true;
    }

    function delete_option( string $name ): bool {
        unset( $GLOBALS['options'][ $name ], $GLOBALS['alloptions'][ $name ] );
        return true;
    }

    function apply_filters( string $hook, $value ) {
        return $value;
    }

    function add_action( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
        $GLOBALS['hooks'][ $hook ] = $callback;
        return true;
    }

    function add_filter( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
        return add_action( $hook, $callback );
    }

    function do_action( string $hook ): void {
    }

    function is_admin(): bool {
        return $GLOBALS['is_admin'];
    }

    function is_multisite(): bool {
        return false;
    }

    function get_current_blog_id(): int {
        return 1;
    }

    function wp_salt( string $scope ): string {
        return 'guard-admin-fixture-' . $scope;
    }

    function wp_generate_uuid4(): string {
        return bin2hex( random_bytes( 16 ) );
    }

    function wp_normalize_path( string $path ): string {
        return str_replace( '\\', '/', $path );
    }

    function wp_parse_url( string $url, int $component = -1 ) {
        return parse_url( $url, $component );
    }

    function home_url( string $path = '' ): string {
        return 'https://store.example.test' . $path;
    }

    function admin_url( string $path = '' ): string {
        return 'https://store.example.test/wp-admin/' . $path;
    }

    function plugin_dir_url( string $file ): string {
        return 'https://store.example.test/plugin/';
    }

    function wp_next_scheduled( string $hook ) {
        return $GLOBALS['cron'][ $hook ] ?? false;
    }

    function wp_schedule_event( int $time, string $recurrence, string $hook ): bool {
        $GLOBALS['cron'][ $hook ] = $time;
        return true;
    }

    function wp_clear_scheduled_hook( string $hook ): int {
        unset( $GLOBALS['cron'][ $hook ] );
        return 0;
    }

    function current_user_can( string $capability ): bool {
        return $capability === $GLOBALS['can'];
    }

    function wp_create_nonce( string $action ): string {
        return 'nonce-' . $action;
    }

    function check_admin_referer( string $action ): void {
        if ( ( $_POST['_wpnonce'] ?? '' ) !== wp_create_nonce( $action ) ) {
            throw new GuardTestStop( 'nonce' );
        }
    }

    function wp_die( string $message, string $title, array $arguments ): void {
        throw new GuardTestStop( 'die ' . $arguments['response'] . ' ' . $message );
    }

    function wp_safe_redirect( string $url ): bool {
        throw new GuardTestStop( $url );
    }

    function nocache_headers(): void {
        fwrite( STDERR, "nocache\n" );
    }

    function wp_enqueue_script( ...$arguments ): void {
        $GLOBALS['scripts'][] = $arguments;
    }

    function wp_unslash( $value ) {
        return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
    }

    function wp_date( string $format, ?int $timestamp = null ) {
        return gmdate( $format, $timestamp ?? time() );
    }

    function number_format_i18n( float $number, int $decimals = 0 ): string {
        return number_format( $number, $decimals );
    }

    function size_format( $bytes, int $decimals = 0 ): string {
        return number_format( $bytes / 1048576, $decimals ) . ' MB';
    }

    function esc_html( $text ): string {
        return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
    }

    function esc_attr( $text ): string {
        return esc_html( $text );
    }

    function esc_url( $url ): string {
        return esc_html( $url );
    }

    function __( string $text, string $domain = 'default' ): string {
        return $text;
    }

    function esc_html__( string $text, string $domain = 'default' ): string {
        return esc_html( $text );
    }

    function esc_html_e( string $text, string $domain = 'default' ): void {
        echo esc_html( $text );
    }

    function _n( string $single, string $plural, int $number, string $domain = 'default' ): string {
        return $number === 1 ? $single : $plural;
    }

    function checked( bool $checked ): void {
        echo $checked ? 'checked' : '';
    }

    function disabled( bool $disabled ): void {
        echo $disabled ? 'disabled' : '';
    }

    // ---- 工具
    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
        }
    }

    function set_static( string $class, string $name, $value ): void {
        ( new ReflectionProperty( $class, $name ) )->setValue( null, $value );
    }

    /** 呼叫分頁的私有方法。 */
    function admin_call( string $method, ...$arguments ) {
        return ( new ReflectionMethod( Admin::class, $method ) )->invoke( null, ...$arguments );
    }

    function printed( callable $work ): string {
        ob_start();
        try {
            $work();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    /** 執行會以轉址、wp_die() 或 WP_CLI::error() 結束的程式，回傳怎麼結束的；照常返回時是空字串。 */
    function stopped( callable $work ): string {
        try {
            $work();
        } catch ( GuardTestStop $stop ) {
            return $stop->getMessage();
        }
        return '';
    }

    function remove_tree( string $path ): void {
        foreach ( is_dir( $path ) ? scandir( $path ) : [] as $name ) {
            if ( $name !== '.' && $name !== '..' ) {
                is_dir( $path . '/' . $name ) ? remove_tree( $path . '/' . $name ) : unlink( $path . '/' . $name );
            }
        }
        if ( is_dir( $path ) ) {
            rmdir( $path );
        }
    }

    /** 以另一個 PHP 程序執行這支測試，回傳 [ 結束碼, 輸出, 標頭與錯誤 ]。 */
    function child( string $mode ): array {
        $errors = tempnam( sys_get_temp_dir(), 'ysg' );
        $process = proc_open( [ PHP_BINARY, __FILE__, $mode ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'file', $errors, 'w' ] ], $pipes, __DIR__ );
        $output = (string) stream_get_contents( $pipes[1] );
        fclose( $pipes[1] );
        $code = proc_close( $process );
        $text = (string) file_get_contents( $errors );
        unlink( $errors );
        return [ $code, $output, $text ];
    }

    $root = str_replace( '\\', '/', sys_get_temp_dir() ) . '/ys-cache-guard-admin-' . bin2hex( random_bytes( 6 ) );
    // 匯出以 exit 結束：暫存目錄在 shutdown 刪除。
    register_shutdown_function( 'remove_tree', $root );
    define( 'ABSPATH', $root . '/public/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    define( 'YS_CACHE_STORAGE_ROOT', $root . '/storage' );
    define( 'YS_CACHE_DIR', dirname( __DIR__ ) . '/' );
    define( 'YS_CACHE_FILE', YS_CACHE_DIR . 'ys-cache.php' );
    define( 'YS_CACHE_VERSION', '0.0.0-guard-test' );
    // 子程序 --disabled：wp-config.php 也沒有開啟 WP_CACHE（WordPress 不載入 drop-in）。
    define( 'WP_CACHE', $mode !== '--disabled' );
    if ( $mode === '--disabled' ) {
        define( 'YS_CACHE_GUARD', false );
    }
    $_SERVER['DOCUMENT_ROOT'] = ABSPATH;
    mkdir( WP_CONTENT_DIR, 0700, true );
    mkdir( YS_CACHE_STORAGE_ROOT, 0700 );
    foreach ( [ 'options' => [], 'alloptions' => [], 'hooks' => [], 'cron' => [], 'scripts' => [], 'cli' => [], 'is_admin' => true, 'can' => 'manage_options' ] as $name => $value ) {
        $GLOBALS[ $name ] = $value;
    }
    foreach ( [ 'YSCacheStorage', 'YSCacheEarlyStore', 'YSCacheEarlyRequest', 'YSCacheEarly', 'YSCacheEarlyGuard', 'YSCacheGuard', 'YSCacheGuardStats', 'YSCacheGuardCli', 'Admin/YSCacheGuardAdmin' ] as $class ) {
        require YS_CACHE_DIR . 'src/' . $class . '.php';
    }
    // 這支測試在命令列執行，但模擬網頁請求（命令列的部分另外切換）。
    set_static( Storage::class, 'sapi', 'fpm-fcgi' );
    set_static( EarlyGuard::class, 'fpm', static fn () => $GLOBALS['fpm'] ?? false );
    // drop-in 是 YS CACHE 的（YSCacheEarly::owned() 只看開頭的標記）。
    $dropin = WP_CONTENT_DIR . '/advanced-cache.php';
    $mark = (string) ( new ReflectionClassConstant( Early::class, 'MARK' ) )->getValue();
    file_put_contents( $dropin, $mark );
    $guardDir = dirname( Early::directory(), 2 ) . '/' . basename( dirname( Early::directory() ) ) . '-guard';

    if ( $mode === '--disabled' ) {
        Guard::register();
        echo implode( ',', array_keys( $GLOBALS['hooks'] ) ), "\n", printed( [ Admin::class, 'render' ] ), "\n";
        $command = new Cli();
        foreach ( [ 'on', 'off' ] as $name ) {
            echo stopped( [ $command, $name ] ), ' ', implode( ' ', $GLOBALS['cli'] ), "\n";
            $GLOBALS['cli'] = [];
        }
        $command->status();
        echo $GLOBALS['cli'][3], "\n", $GLOBALS['cli'][4], "\n", file_exists( $guardDir ) ? 'folder' : 'no folder';
        exit;
    }
    if ( $mode === '--export' ) {
        // 匯出之前有人輸出過東西，而且開著兩層輸出緩衝。
        Guard::saveSettings( [ 'mode' => 'observe', 'workers' => 8 ], 'admin' );
        $GLOBALS['cron'] = [];
        file_put_contents( $guardDir . '/log-0.tsv', "a request\n" );
        $_POST = [ '_wpnonce' => 'nonce-ys_cache_guard_export' ];
        ob_start();
        echo 'JUNK';
        ob_start();
        echo 'JUNK';
        Admin::handleExport();
        echo 'AFTER EXIT';
        exit;
    }

    // 分頁的動作以 exit 結束：測試沒有跑到最後就結束時要算失敗。
    register_shutdown_function( static function (): void {
        if ( empty( $GLOBALS['finished'] ) ) {
            exit( 1 );
        }
    } );
    $mode = static fn (): string => Guard::settings()['mode'];
    $secret = static fn (): string => (string) ( $GLOBALS['options'][ Guard::SECRET_OPTION ] ?? '' );
    $home = 'https://store.example.test/wp-admin/admin.php?page=ys-cache&ys-cache-guard=%s#ys-cache-panel-guard';
    /** 送出一個表單：欄位與 WordPress 相同先加上反斜線；nonce 預設是那個動作自己的。 */
    $post = static function ( string $handler, array $fields, ?string $nonce = null ): string {
        $actions = [ 'handleSave' => 'ys_cache_guard_save', 'handleOff' => 'ys_cache_guard_off', 'handleExport' => 'ys_cache_guard_export' ];
        $slash = static fn ( $value ) => is_array( $value ) ? array_map( 'addslashes', $value ) : addslashes( $value );
        $_POST = array_map( $slash, $fields ) + [ '_wpnonce' => $nonce ?? 'nonce-' . $actions[ $handler ] ];
        return stopped( [ Admin::class, $handler ] );
    };

    // ---- 註冊：只在後台；腳本只在設定頁載入；結果的參數由 WordPress 從網址列拿掉
    $GLOBALS['is_admin'] = false;
    Guard::register();
    expect_same( [ 'admin_notices', 'init', Guard::HOURLY_HOOK ], array_keys( $GLOBALS['hooks'] ), 'Nothing for the settings page outside the admin area' );
    $GLOBALS['is_admin'] = true;
    $GLOBALS['hooks'] = [];
    Guard::register();
    expect_same( [ 'admin_post_ys_cache_guard_save' => [ Admin::class, 'handleSave' ], 'admin_post_ys_cache_guard_off' => [ Admin::class, 'handleOff' ],
        'admin_post_ys_cache_guard_export' => [ Admin::class, 'handleExport' ], 'admin_enqueue_scripts' => [ Admin::class, 'enqueue' ] ],
        array_diff_key( $GLOBALS['hooks'], [ 'admin_notices' => 1, 'init' => 1, Guard::HOURLY_HOOK => 1, 'removable_query_args' => 1 ] ), 'The actions of the tab' );
    expect_same( [ 'updated', 'ys-cache-guard' ], ( $GLOBALS['hooks']['removable_query_args'] )( [ 'updated' ] ), 'The result does not stay in the address bar' );
    Admin::enqueue( 'plugins.php' );
    expect_same( [], $GLOBALS['scripts'], 'No script on other screens' );
    Admin::enqueue( 'toplevel_page_ys-cache' );
    expect_same( [ [ 'ys-cache-guard-admin', 'https://store.example.test/plugin/assets/js/ys-cache-guard-admin.js', [], '0.0.0-guard-test', true ] ], $GLOBALS['scripts'], 'The script of the settings page' );
    expect_same( true, is_file( YS_CACHE_DIR . 'assets/js/ys-cache-guard-admin.js' ), 'The script exists' );
    // 設定頁：有這個分頁，內容在主設定的表單之外（表單不能放在另一個表單裡）。
    $page = (string) file_get_contents( YS_CACHE_DIR . 'templates/admin/settings.php' );
    expect_same( [ 1, 1 ], [ substr_count( $page, "'guard' => __( 'DoS protection', 'ys-cache' )" ), preg_match( '~</form>(?:(?!<form).)*YSCacheGuardAdmin::render\(\)~s', $page ) ], 'The tab of the settings page' );

    // ---- 權限與 nonce：每個動作都先檢查，不通過就什麼都不做
    foreach ( [ 'handleSave' => [ 'mode' => 'observe' ], 'handleOff' => [], 'handleExport' => [] ] as $handler => $fields ) {
        $GLOBALS['can'] = 'edit_posts';
        expect_same( 'die 403 You are not allowed to change these settings.', $post( $handler, $fields ), $handler . ' needs manage_options' );
        $GLOBALS['can'] = 'manage_options';
        foreach ( [ 'bad', '', 'nonce-ys_cache_admin', 'nonce-ys_cache_guard_' . ( $handler === 'handleSave' ? 'off' : 'save' ) ] as $nonce ) {
            expect_same( 'nonce', $post( $handler, $fields, $nonce ), $handler . ' refuses the nonce "' . $nonce . '"' );
        }
    }
    // ys_cache_web_store 是上面找快取儲存區時寫的。
    expect_same( [ [ Storage::WEB_OPTION ], false ], [ array_keys( $GLOBALS['options'] ), file_exists( $guardDir ) ], 'Refused requests change nothing' );

    // ---- 儲存：只有 mode 與 workers；沒有送出的欄位不變
    expect_same( sprintf( $home, 'saved' ), $post( 'handleSave', [ 'mode' => 'observe', 'workers' => '8', 'cron_sources' => '10.0.0.1', 'cf_ranges' => '10.0.0.0/8', 'reset' => '0' ] ), 'Turn observation on' );
    expect_same( [ 'mode' => 'observe', 'workers' => 8, 'cron_sources' => [], 'cron_exclude' => [], 'cf_ranges' => [], 'tele_routes' => [], 'tele_actions' => [] ], Guard::settings(), 'Only the two fields of the tab' );
    expect_same( true, is_file( $guardDir . '/config.json' ), 'Observation starts right away' );
    $post( 'handleSave', [ 'workers' => '12' ] );
    expect_same( [ 'observe', 12 ], [ $mode(), Guard::settings()['workers'] ], 'A field that was not sent keeps its value' );
    foreach ( [ '' => 0, '1' => 0, '2' => 2, '256' => 256, '257' => 0, 'x' => 0 ] as $value => $expected ) {
        $post( 'handleSave', [ 'mode' => 'observe', 'workers' => (string) $value ] );
        expect_same( $expected, Guard::settings()['workers'], 'The worker limit "' . $value . '"' );
    }
    expect_same( [ sprintf( $home, 'saved' ), 0 ], [ $post( 'handleSave', [ 'mode' => 'observe', 'workers' => [ '8' ] ] ), Guard::settings()['workers'] ], 'A list is not a number' );
    $GLOBALS['database_down'] = true;
    expect_same( sprintf( $home, 'failed' ), $post( 'handleSave', [ 'mode' => 'observe', 'workers' => '8' ] ), 'The database is down' );
    unset( $GLOBALS['database_down'] );
    $post( 'handleSave', [ 'mode' => 'observe', 'workers' => '8' ] );
    // 重設金鑰：同一個動作，只有 reset 是 1 時；其他設定不變。
    $before = $secret();
    expect_same( [ sprintf( $home, 'reset' ), true, 64, 'observe', 8 ], [ $post( 'handleSave', [ 'reset' => '1', 'mode' => 'off', 'workers' => '3' ] ), $secret() !== $before, strlen( $secret() ), $mode(),
        Guard::settings()['workers'] ], 'Reset the key' );
    $before = $secret();
    $post( 'handleSave', [ 'reset' => [ '1' ], 'mode' => 'observe' ] );
    expect_same( $before, $secret(), 'Only the reset button resets the key' );
    $GLOBALS['database_down'] = true;
    expect_same( [ sprintf( $home, 'failed' ), $before ], [ $post( 'handleSave', [ 'reset' => '1' ] ), $secret() ], 'The database refuses the new key' );
    unset( $GLOBALS['database_down'] );

    // ---- 立即停用與重新開啟
    $off = $guardDir . '/guard.off';
    expect_same( [ sprintf( $home, 'off' ), true, 'off', false ], [ $post( 'handleOff', [] ), is_file( $off ), $mode(), is_file( $guardDir . '/config.json' ) ], 'Stop now' );
    expect_same( [ sprintf( $home, 'saved' ), true, 'off', 9 ], [ $post( 'handleSave', [ 'workers' => '9' ] ), is_file( $off ), $mode(), Guard::settings()['workers'] ], 'Saving the worker limit does not turn it on again' );
    expect_same( [ sprintf( $home, 'off' ), true ], [ $post( 'handleOff', [ 'on' => '0' ] ), is_file( $off ) ], 'Only the other button turns it on' );
    $GLOBALS['other_owner'] = true;
    expect_same( [ sprintf( $home, 'on-failed' ), 'off' ], [ $post( 'handleOff', [ 'on' => '1' ] ), $mode() ], 'guard.off cannot be deleted' );
    unset( $GLOBALS['other_owner'] );
    expect_same( [ sprintf( $home, 'on' ), false, 'observe', true ], [ $post( 'handleOff', [ 'on' => '1' ] ), is_file( $off ), $mode(), is_file( $guardDir . '/config.json' ) ], 'Turn it on again' );
    $GLOBALS['other_owner'] = true;
    $GLOBALS['database_down'] = true;
    expect_same( [ sprintf( $home, 'failed' ), 'observe' ], [ $post( 'handleOff', [] ), $mode() ], 'Neither the folder nor the database can be written' );
    unset( $GLOBALS['database_down'] );
    expect_same( [ sprintf( $home, 'off-failed' ), 'off' ], [ $post( 'handleOff', [] ), $mode() ], 'The folder cannot be written' );
    unset( $GLOBALS['other_owner'] );

    // ---- 下載：別的程式已經輸出過內容時，檔案的標頭送不出去，瀏覽器會把紀錄當成網頁
    $GLOBALS['headers_sent'] = true;
    $end = '';
    expect_same( [ '', 'die 500 The download could not start, because another plugin or the theme had already printed something. Run wp ys-cache guard export on the command line instead.' ],
        [ printed( static function () use ( $post, &$end ): void {
            $end = $post( 'handleExport', [] );
        } ), $end ], 'No download without its headers' );
    unset( $GLOBALS['headers_sent'] );

    // ---- 分頁的 HTML
    $render = static function ( string $result = '' ): string {
        $_GET = $result === '' ? [] : [ 'ys-cache-guard' => $result ];
        return printed( [ Admin::class, 'render' ] );
    };
    /** 每個表單：[ 動作, nonce 以外的隱藏欄位, 確認的問題 ]。順便核對 nonce、id 與標籤。 */
    $forms = static function ( string $html ): array {
        $forms = [];
        preg_match_all( '~<form ([^>]*)>(.*?)</form>~s', $html, $matches, PREG_SET_ORDER );
        expect_same( [ count( $matches ), count( $matches ) ], [ substr_count( $html, '<form' ), substr_count( $html, '</form>' ) ], 'Every form is closed' );
        foreach ( $matches as [ , $attributes, $content ] ) {
            preg_match( '~\Amethod="post" action="https://store\.example\.test/wp-admin/admin-post\.php\?action=([a-z_]+)"(?: id="[a-z-]+")?(?: data-confirm="([^"]+)")?\z~', $attributes, $match );
            preg_match_all( '~<input type="hidden" name="([^"]+)" value="([^"]*)">~', $content, $inputs );
            $hidden = array_combine( $inputs[1], $inputs[2] );
            expect_same( 'nonce-' . $match[1], $hidden['_wpnonce'] ?? null, 'The nonce of ' . $match[1] );
            unset( $hidden['_wpnonce'] );
            $forms[] = [ $match[1], $hidden, $match[2] ?? '' ];
        }
        preg_match_all( '~ id="([^"]+)"~', $html, $ids );
        expect_same( array_unique( $ids[1] ), $ids[1], 'No id appears twice' );
        foreach ( [ 'form', 'for', 'aria-describedby' ] as $attribute ) {
            preg_match_all( '~ ' . $attribute . '="([^"]+)"~', $html, $references );
            expect_same( [], array_diff( $references[1], $ids[1] ), 'Every ' . $attribute . ' points at something' );
        }
        return $forms;
    };
    $switch = static fn ( string $html ): string => preg_match( '~<input name="mode" type="checkbox"([^>]*)>~', $html, $match ) === 1 ? trim( (string) preg_replace( '~\s+~', ' ', $match[1] ) ) : 'none';
    $buttons = static function ( string $html ): array {
        preg_match_all( '~<button type="submit" class="button([^"]*)"([^>]*)>([^<]*)</button>~', $html, $matches, PREG_SET_ORDER );
        return array_map( static fn ( array $match ): string => $match[3] . $match[1] . $match[2], $matches );
    };
    $notices = static function ( string $html ): array {
        preg_match_all( '~<div class="notice notice-([a-z]+) inline"><p>(.*?)</p></div>~', $html, $matches, PREG_SET_ORDER );
        return array_map( static fn ( array $match ): array => [ $match[1], html_entity_decode( $match[2], ENT_QUOTES ) ], $matches );
    };
    $stopQuestion = 'Stop DoS protection now? Recording ends with the next request, and stays off until you turn it on again.';
    $resetQuestion = 'Reset the guard key? New records can no longer be matched with the old ones.';

    // 關閉（上面的停用寫不進資料夾，guard.off 不在）：不彙總（停用時併過最後一次）、沒有提示、沒有「立即停用」。
    $GLOBALS['cron'] = [];
    expect_same( true, isset( $GLOBALS['options'][ Guard::STATS_OPTION ] ), 'Stopping rolled up what was left' );
    unset( $GLOBALS['options'][ Guard::STATS_OPTION ] );
    $html = $render();
    expect_same( 1, preg_match( '~\A\s*<section class="ys-cache-form" role="tabpanel" data-tab-panel="guard" id="ys-cache-panel-guard" aria-labelledby="ys-cache-tab-guard" hidden>~', $html ), 'The panel of the tab' );
    expect_same( [ [ 'ys_cache_guard_save', [ 'mode' => 'off' ], '' ], [ 'ys_cache_guard_off', [], $stopQuestion ], [ 'ys_cache_guard_export', [], '' ], [ 'ys_cache_guard_save', [ 'reset' => '1' ], $resetQuestion ] ],
        $forms( $html ), 'The forms with observation off' );
    expect_same( [ 'role="switch" value="observe"', [ 'Save settings button-primary', 'Download diagnostics', 'Reset the guard key' ], [] ], [ $switch( $html ), $buttons( $html ), $notices( $html ) ], 'Observation off' );
    expect_same( [ [], false ], [ $GLOBALS['cron'], isset( $GLOBALS['options'][ Guard::STATS_OPTION ] ) ], 'No rollup with observation off' );
    expect_same( 1, preg_match( '~<input id="ys-cache-guard-workers" name="workers" type="number" min="2" max="256" step="1"\s+value="9" ~', $html ), 'The worker limit' );
    // 觀察中：打開分頁時彙總、排程。
    Guard::rescueOn();
    Guard::saveSettings( [ 'workers' => 0 ], 'admin' );
    $GLOBALS['cron'] = [];
    $html = $render( 'on' );
    expect_same( [ [ 'ys_cache_guard_save', [ 'mode' => 'off' ], '' ], [ 'ys_cache_guard_off', [], $stopQuestion ], [ 'ys_cache_guard_export', [], '' ], [ 'ys_cache_guard_save', [ 'reset' => '1' ], $resetQuestion ] ],
        $forms( $html ), 'The forms while observing' );
    expect_same( [ 'role="switch" value="observe" checked', [ 'Save settings button-primary', 'Stop now form="ys-cache-guard-switch"', 'Download diagnostics', 'Reset the guard key' ] ],
        [ $switch( $html ), $buttons( $html ) ], 'Observing' );
    expect_same( [ [ 'success', 'Observation mode is on again.' ], [ 'warning', 'The number of PHP workers is not known yet. Enter pm.max_children from the PHP-FPM settings, or ask your host for it.' ],
        [ 'info', 'PHP-FPM does not give its status here, so YS CACHE only has its own count of running requests.' ] ], $notices( $html ), 'The result comes first, then the notices' );
    expect_same( [ [ Guard::HOURLY_HOOK ], true ], [ array_keys( $GLOBALS['cron'] ), abs( Stats::load()['t'] - time() ) < 5 ], 'Opening the tab rolls up and schedules' );
    expect_same( 1, preg_match( '~name="workers"[^>]*value="" ~', $html ), 'An empty worker limit means automatic' );
    expect_same( true, str_contains( $html, 'Leave it blank to detect the limit. Reported by PHP-FPM: not known yet. Most requests seen at the same time: not known yet.' ), 'Nothing detected yet' );
    // 立即停用之後：開關停用，不送出 mode；另一個表單改成重新開啟，不必確認。
    Guard::rescueOff( 'admin' );
    $html = $render( 'off' );
    expect_same( [ [ 'ys_cache_guard_save', [], '' ], [ 'ys_cache_guard_off', [ 'on' => '1' ], '' ], [ 'ys_cache_guard_export', [], '' ], [ 'ys_cache_guard_save', [ 'reset' => '1' ], $resetQuestion ] ],
        $forms( $html ), 'The forms after Stop now' );
    expect_same( [ 'role="switch" value="observe" disabled', [ 'Save settings button-primary', 'Turn on again form="ys-cache-guard-switch"', 'Download diagnostics', 'Reset the guard key' ],
        [ [ 'success', 'DoS protection is stopped.' ] ], true ], [ $switch( $html ), $buttons( $html ), $notices( $html ),
        str_contains( $html, 'DoS protection is stopped. Nothing is recorded until you turn it on again.' ) ], 'After Stop now' );
    // 有人用 FTP 建立 guard.off（設定仍是觀察）：一樣是停用。
    Guard::rescueOn();
    file_put_contents( $off, '' );
    $html = $render();
    expect_same( [ 'role="switch" value="observe" disabled', 'Turn on again form="ys-cache-guard-switch"', [] ], [ $switch( $html ), $buttons( $html )[1], $notices( $html ) ], 'guard.off was created by hand' );
    unlink( $off );

    // 動作的結果；不認得的、不是字串的不顯示。
    foreach ( [
        'saved'      => [ 'success', 'DoS protection settings saved.' ],
        'failed'     => [ 'error', 'Could not save the DoS protection settings.' ],
        'off'        => [ 'success', 'DoS protection is stopped.' ],
        'off-failed' => [ 'error', 'Observation mode is off in the settings, but YS CACHE could not write to the guard folder. If requests are still being recorded, delete that folder or set YS_CACHE_GUARD to false in wp-config.php.' ],
        'on'         => [ 'success', 'Observation mode is on again.' ],
        'on-failed'  => [ 'error', 'Could not turn observation mode on again. Delete guard.off from the guard folder, then try again.' ],
        'reset'      => [ 'success', 'The guard key has been reset.' ],
    ] as $result => $expected ) {
        expect_same( $expected, $notices( $render( $result ) )[0], 'The result: ' . $result );
    }
    $plain = $notices( $render() );
    expect_same( $plain, $notices( $render( 'nonsense' ) ), 'An unknown result' );
    $_GET = [ 'ys-cache-guard' => [ 'saved' ] ];
    expect_same( $plain, $notices( printed( [ Admin::class, 'render' ] ) ), 'A result that is not text' );
    $_GET = [];

    // ---- 提示：每一條的條件
    $now = gmmktime( 12, 0, 0, 12, 19, 2026 );
    $empty = [ 'v' => 1, 't' => 0, 'h' => 0, 'days' => [], 'fpm' => [ 0, 0, 0 ], 'limits' => [], 'proxy' => [ 0, 0, 0 ], 'done' => [] ];
    $fpm = [ 'process-manager' => 'ondemand', 'active-processes' => 2, 'total-processes' => 5, 'max-active-processes' => 5, 'max-children-reached' => 3, 'listen-queue' => 0, 'listen-queue-len' => 511,
        'start-time' => $now - 60 ];
    $good = [ 'mode' => 'observe', 'stopped' => false, 'early' => true, 'recording' => true, 'directory' => '/store-guard', 'problem' => '', 'free' => 67108864, 'rev' => 3, 'written' => $now - 3600, 'workers' => 5,
        'source' => 'fpm', 'manual' => 0, 'reported' => 5, 'seen' => 0, 'fpm' => $fpm, 'unsafe' => false, 'cron' => [], 'stats' => $empty, 'late' => false, 'error' => null, 'reader' => null ];
    $alerts = static fn ( array $change ): array => admin_call( 'alerts', $change + $good, $now );
    $stats = static fn ( array $change ): array => [ 'stats' => $change + $empty ];
    /** 一半以上的請求在第 2 格（32 微秒），最慢的在 $bucket 格。 */
    $cost = static fn ( int $bucket ): array => $stats( [ 'days' => [ '2026-12-19' => [ 'gu' => [ 2 => 90, $bucket => 10 ] + array_fill( 0, 11, 0 ) ] ] ] );
    /** 從 $from 秒前到 $to 秒前之間碰到上限 $times 次，附近的快照是第 $snapshot 號。 */
    $hits = static fn ( int $from, int $to, int $times, int $snapshot = 0 ): array => $stats( [ 'limits' => [ [ $now - $from, $now - $to, $times, $snapshot, '' ] ] ] );
    $error = [ 't' => $now - 60, 'class' => 'TypeError', 'message' => 'Broken', 'file' => 'x.php', 'line' => 12, 'php' => '8.1.2' ];
    $early = 'Nothing is recorded, because the early cache is not running on this site. See the HTML cache tab in the YS CACHE settings.';
    $folder = 'Nothing is recorded, because the guard folder cannot be used. ';
    foreach ( [
        'all is well' => [ [], [] ],
        'no folder' => [ [ 'problem' => 'location', 'directory' => '', 'early' => false, 'recording' => false ],
            [ [ 'error', $folder . 'YS CACHE has no writable storage folder outside the website folder. Set YS_CACHE_STORAGE_ROOT in wp-config.php.' ] ] ],
        'a missing folder' => [ [ 'problem' => 'missing' ], [ [ 'error', $folder . '/store-guard does not exist.' ] ] ],
        'a linked folder' => [ [ 'problem' => 'link' ], [ [ 'error', $folder . '/store-guard is a symbolic link.' ] ] ],
        'a file' => [ [ 'problem' => 'file' ], [ [ 'error', $folder . '/store-guard is not a folder.' ] ] ],
        'another owner' => [ [ 'problem' => 'owner' ], [ [ 'error', $folder . '/store-guard belongs to another system user.' ] ] ],
        'permissions' => [ [ 'problem' => 'mode' ], [ [ 'error', $folder . 'Other system users have access to /store-guard. Its permissions must be 0700.' ] ] ],
        'a read-only folder' => [ [ 'problem' => 'write' ], [ [ 'error', $folder . '/store-guard is not writable.' ] ] ],
        'no early cache' => [ [ 'early' => false, 'recording' => false ], [ [ 'warning', $early ] ] ],
        'no settings file yet' => [ [ 'recording' => false ], [ [ 'warning', 'Nothing is recorded yet. The next page request writes the settings file.' ] ] ],
        'an error' => [ [ 'error' => $error ], [ [ 'error', 'DoS protection ran into an error at 2026-12-19 11:59:00. The request itself was not affected. Error: TypeError: Broken (x.php line 12, PHP 8.1.2).' ] ] ],
        'an unreadable error' => [ [ 'error' => [ 'class' => '' ] + $error ], [ [ 'error', 'DoS protection ran into an error at 2026-12-19 11:59:00. The request itself was not affected.' ] ] ],
        'W unknown' => [ [ 'workers' => 0, 'source' => '', 'reported' => 0 ],
            [ [ 'warning', 'The number of PHP workers is not known yet. Enter pm.max_children from the PHP-FPM settings, or ask your host for it.' ] ] ],
        'W raised by requests' => [ [ 'workers' => 9, 'source' => 'seen', 'manual' => 8 ],
            [ [ 'warning', 'There were 9 requests running at the same time, more than the 8 workers you entered, so YS CACHE now uses 9. Check pm.max_children with your host.' ] ] ],
        'W raised by PHP-FPM' => [ [ 'workers' => 5, 'manual' => 4 ],
            [ [ 'warning', 'PHP-FPM reports 5 workers, more than the 4 you entered, so YS CACHE now uses 5. Check pm.max_children with your host.' ] ] ],
        'W without a manual value' => [ [ 'workers' => 9, 'source' => 'seen' ], [] ],
        'W too high' => [ [ 'workers' => 6, 'source' => 'manual', 'manual' => 6 ],
            [ [ 'warning', 'You entered 6 workers, but PHP-FPM reports a limit of 5. If that is right, YS CACHE does not notice when every worker is busy. Check pm.max_children with your host.' ] ] ],
        'W the same' => [ [ 'source' => 'manual', 'manual' => 5 ], [] ],
        'W higher, but the limit was never reached' => [ [ 'workers' => 6, 'source' => 'manual', 'manual' => 6, 'fpm' => [ 'max-children-reached' => 0 ] + $fpm ], [] ],
        'no PHP-FPM status' => [ [ 'workers' => 6, 'source' => 'manual', 'manual' => 6, 'fpm' => null ],
            [ [ 'info', 'PHP-FPM does not give its status here, so YS CACHE only has its own count of running requests.' ] ] ],
        'a PHP version that must not ask' => [ [ 'workers' => 6, 'source' => 'manual', 'manual' => 6, 'fpm' => null, 'unsafe' => true ],
            [ [ 'info', 'On PHP ' . PHP_VERSION . ', asking PHP-FPM for its status can crash a PHP process, so YS CACHE does not ask and only has its own count of running requests. PHP 8.4.28 and 8.5.13 fix this.' ] ] ],
        'one limit' => [ $hits( 90000, 86399, 1, 7 ), [ [ 'warning', 'PHP-FPM ran out of workers 1 time since 2026-12-18 11:00:00. The diagnostics contain the records from those moments.' ] ] ],
        'many limits' => [ $hits( 3600, 60, 1200, 7 ), [ [ 'warning', 'PHP-FPM ran out of workers 1,200 times since 2026-12-19 11:00:00. The diagnostics contain the records from those moments.' ] ] ],
        'limits without a snapshot' => [ $hits( 3600, 60, 2 ), [ [ 'warning', 'PHP-FPM ran out of workers 2 times since 2026-12-19 11:00:00.' ] ] ],
        'an old limit' => [ $hits( 90000, 86400, 3, 7 ), [] ],
        'no hourly job' => [ [ 'late' => true ],
            [ [ 'warning', 'The hourly job has not run for more than a day, so daily totals may be missing. Check that WP-Cron runs on this site, as the same system user as the website.' ] ] ],
        'a low cost' => [ $cost( 7 ), [] ],
        'a high cost' => [ $cost( 8 ), [ [ 'warning', 'For 1 request in 100, observation takes more than 1 ms. If that is too much for this site, turn it off.' ] ] ],
        'a full disk' => [ [ 'free' => 67108863 ], [ [ 'warning', 'Less than 64 MB is free on the disk of the guard folder, so snapshots and logs have stopped.' ] ] ],
        'an unknown disk' => [ [ 'free' => null ], [] ],
        'a proxy' => [ $stats( [ 'proxy' => [ 100, 3, 2 ] ] ),
            [ [ 'info', 'Most visitors seem to come from Cloudflare, internal, or local addresses, so the site is probably behind a proxy. Ask your host to pass on the real visitor IP addresses.' ] ] ],
    ] as $case => [ $change, $expected ] ) {
        expect_same( $expected, $alerts( $change ), 'The notices: ' . $case );
    }
    $broken = [ 'early' => false, 'recording' => false, 'workers' => 0, 'fpm' => null, 'free' => 0, 'error' => $error ];
    expect_same( [ [], [], 5 ], [ $alerts( [ 'mode' => 'off' ] + $broken ), $alerts( [ 'stopped' => true ] + $broken ), count( $alerts( $broken ) ) ], 'Notices only while observing' );

    // ---- 狀態摘要
    $rows = static fn ( array $change ): array => array_column( admin_call( 'rows', $change + $good, $now ), 1, 0 );
    expect_same( [
        'Observation' => 'On, recording requests', 'Guard folder' => '/store-guard (64.0 MB free)', 'Settings file' => 'Version 3, written 2026-12-19 11:00:00', 'PHP workers' => '5, reported by PHP-FPM',
        'PHP-FPM' => 'Busy processes: 2 of 5. Worker limit reached since 2026-12-19 11:59:00: 3.', 'PHP counts as full when' => 'Every worker is busy and requests are waiting',
        'Cost per request' => 'Not known yet', 'Internal cron servers' => 'None', 'Statistics updated' => 'Not known yet',
    ], $rows( [] ), 'The status' );
    foreach ( [
        [ [ 'recording' => false ], 'Observation', 'On, but not recording' ],
        [ [ 'stopped' => true ], 'Observation', 'Stopped' ],
        [ [ 'mode' => 'off' ], 'Observation', 'Off' ],
        [ [ 'problem' => 'missing', 'free' => null ], 'Guard folder', '/store-guard does not exist.' ],
        [ [ 'written' => 0 ], 'Settings file', 'None' ],
        [ [ 'source' => 'manual' ], 'PHP workers', '5, entered here' ],
        [ [ 'source' => 'seen' ], 'PHP workers', '5, the most requests seen at the same time' ],
        [ [ 'source' => '', 'workers' => 0 ], 'PHP workers', 'Not known yet' ],
        [ [ 'fpm' => null ], 'PHP-FPM', 'No status available' ],
        [ [ 'fpm' => null ], 'PHP counts as full when', 'Unknown. YS CACHE only has its own count of running requests.' ],
        [ [ 'fpm' => [ 'listen-queue-len' => 0 ] + $fpm ], 'PHP counts as full when', 'Every worker is busy (PHP-FPM does not report waiting requests here)' ],
        [ $cost( 4 ), 'Cost per request', 'Half of the requests ≤ 0.03 ms, 99% of them ≤ 0.13 ms' ],
        [ $cost( 9 ), 'Cost per request', 'Half of the requests ≤ 0.03 ms, 99% of them ≤ 4.10 ms' ],
        [ $cost( 10 ), 'Cost per request', 'Half of the requests ≤ 0.03 ms, 99% of them > 4.10 ms' ],
        [ [ 'cron' => [ '10.0.0.1', '10.0.0.2' ] ], 'Internal cron servers', '10.0.0.1, 10.0.0.2' ],
        [ $stats( [ 't' => $now ] ), 'Statistics updated', '2026-12-19 12:00:00' ],
    ] as [ $change, $row, $expected ] ) {
        expect_same( $expected, $rows( $change )[ $row ], $row . ': ' . json_encode( $change ) );
    }
    // 資料都經過跳脫：路徑、錯誤訊息、排程來源。
    $evil = '<script>"\'&';
    $html = printed( static fn () => admin_call( 'panel', [ 'directory' => $evil, 'cron' => [ $evil ], 'error' => [ 'message' => $evil, 'file' => $evil ] + $error, 'reported' => 5, 'seen' => 1234 ] + $good ) );
    expect_same( [ 0, 4 ], [ substr_count( $html, '<script>' ), substr_count( $html, '&lt;script&gt;&quot;&#039;&amp;' ) ], 'Everything is escaped' );
    expect_same( [ true, 1 ], [ str_contains( $html, 'Reported by PHP-FPM: 5. Most requests seen at the same time: 1,234.' ), preg_match( '~name="workers"[^>]*value="" ~', $html ) ],
        'The detected numbers are shown, but not filled in' );

    // ---- 命令列
    $command = new Cli();
    $run = static function ( callable $work ): array {
        $GLOBALS['cli'] = [];
        $end = stopped( $work );
        return $end === '' ? $GLOBALS['cli'] : array_merge( $GLOBALS['cli'], [ $end ] );
    };
    set_static( Storage::class, 'sapi', 'cli' );
    $lines = $run( [ $command, 'status' ] );
    expect_same( array_slice( Stats::statusLines( Guard::status(), time() ), 3 ), array_slice( $lines, 3 ), 'wp ys-cache guard status' );
    expect_same( 'recording: yes', $lines[5], 'It is recording' );
    expect_same( [ [ 'Success: DoS protection is stopped.' ], true, 'off' ], [ $run( [ $command, 'off' ] ), is_file( $off ), $mode() ], 'wp ys-cache guard off' );
    expect_same( [ [ 'Success: Observation mode is on.' ], false, 'observe' ], [ $run( [ $command, 'on' ] ), is_file( $off ), $mode() ], 'wp ys-cache guard on' );
    // 使用者不是資料夾的擁有者：只改選項，等下一個網頁請求。
    $GLOBALS['other_owner'] = true;
    expect_same( [ [ 'Success: Observation mode is off. This user cannot write to the guard folder, so it takes effect with the next page request.' ], 'off', true ],
        [ $run( [ $command, 'off' ] ), $mode(), is_file( $guardDir . '/config.json' ) ], 'off by another user' );
    $blind = 'Warning: This user cannot see the guard folder of the website. If DoS protection was stopped, turn it on again on the DoS protection tab of the YS CACHE settings.';
    $partial = 'Warning: This user cannot read the guard folder of the website, so the diagnostics have only the status and the daily totals. Download them from the YS CACHE settings instead.';
    expect_same( [ [ $blind, 'Success: Observation mode is on. Recording starts with the next page request.' ], 'observe' ], [ $run( [ $command, 'on' ] ), $mode() ], 'on by another user' );
    expect_same( 'recording: unknown to this user', $run( [ $command, 'status' ] )[5], 'Another user cannot tell' );
    file_put_contents( $off, '' );
    expect_same( [ 'Error: Could not turn observation mode on again. Delete guard.off from the guard folder, then try again.', 'cli' ], $run( [ $command, 'on' ] ), 'guard.off belongs to someone else' );
    unset( $GLOBALS['other_owner'] );
    unlink( $off );
    // 看到另一個暫存目錄的使用者（系統服務各有自己的 /tmp）：資料夾不存在，網站的其實在別處。
    rename( $guardDir, $guardDir . '-away' );
    expect_same( [ [ $blind, 'Success: Observation mode is on. Recording starts with the next page request.' ], 'recording: unknown to this user' ], [ $run( [ $command, 'on' ] ), $run( [ $command, 'status' ] )[5] ],
        'on with another temporary folder' );
    rename( $guardDir . '-away', $guardDir );
    // 資料庫拒絕寫入：資料夾寫得進去時 guard.off 照樣停用；兩邊都不行時才是失敗。
    $GLOBALS['database_down'] = true;
    $GLOBALS['other_owner'] = true;
    expect_same( [ 'Error: Could not save the DoS protection settings.', 'cli' ], $run( [ $command, 'off' ] ), 'off with the database down, by another user' );
    unset( $GLOBALS['other_owner'] );
    expect_same( [ [ 'Success: DoS protection is stopped.' ], true ], [ $run( [ $command, 'off' ] ), is_file( $off ) ], 'off with the database down' );
    unset( $GLOBALS['database_down'] );
    // 設定沒有變過（一直是觀察），config.json 由下一個網頁請求寫回來。
    expect_same( [ [ 'Success: Observation mode is on. Recording starts with the next page request.' ], false ], [ $run( [ $command, 'on' ] ), is_file( $off ) ], 'on again' );
    file_put_contents( $dropin, '<?php // another plugin' );
    expect_same( [ 'Warning: ' . $early, 'Success: Observation mode is on. Recording starts with the next page request.' ], $run( [ $command, 'on' ] ), 'on without the early cache' );
    file_put_contents( $dropin, $mark );
    // 匯出：寫到檔案或標準輸出；打不開、寫不完時是錯誤。
    file_put_contents( $guardDir . '/log-0.tsv', "a request\n" );
    $file = $root . '/export.txt';
    $quiet = null;
    $GLOBALS['umask'] = 022;
    $GLOBALS['created'] = [];
    $output = printed( static function () use ( $command, $run, &$quiet ): void {
        $quiet = $run( static fn () => $command->export( [], [] ) );
    } );
    expect_same( [ [ 'Success: Diagnostics saved to ' . $file . '.' ], [], true, true ], [ $run( static fn () => $command->export( [], [ 'file' => $file ] ) ), $quiet,
        str_starts_with( $output, "== status ==\n" ), str_ends_with( $output, "\na request\n" ) ], 'wp ys-cache guard export' );
    // 再寫一次同一個檔案：取代，不是接在後面。
    $run( static fn () => $command->export( [], [ 'file' => $file ] ) );
    $stable = static fn ( string $text ): string => (string) preg_replace( '~^(?:time|folder): .*$~m', '', $text );
    expect_same( $stable( $output ), $stable( (string) file_get_contents( $file ) ), 'The file and the standard output are the same' );
    $missing = $root . '/no/such/folder.txt';
    expect_same( [ 'Error: Could not write to ' . $missing . '.', 'cli' ], $run( static fn () => $command->export( [], [ 'file' => $missing ] ) ), 'The file cannot be created' );
    expect_same( [ [ 0077, 0077, 0077, 0077 ], 022 ], [ $GLOBALS['created'], $GLOBALS['umask'] ], 'Only its owner can read a new file, and the umask of the command is put back' );
    $GLOBALS['other_owner'] = true;
    expect_same( [ [ $partial, 'Success: Diagnostics saved to ' . $file . '.' ], false ], [ $run( static fn () => $command->export( [], [ 'file' => $file ] ) ), str_contains( (string) file_get_contents( $file ), 'a request' ) ],
        'Another user gets only the status and the totals' );
    unset( $GLOBALS['other_owner'] );
    $GLOBALS['short_writes'] = 1;
    expect_same( [ 'Error: Could not write to ' . $file . '.', 'cli' ], $run( static fn () => $command->export( [], [ 'file' => $file ] ) ), 'The disk is full for a moment' );

    // ---- 下載診斷包（子程序）
    [ $code, $output, $headers ] = child( '--export' );
    expect_same( [ 0, 1 ], [ $code, preg_match( '~\Anocache\nContent-Type: text/plain; charset=UTF-8\nX-Content-Type-Options: nosniff\n'
        . 'Content-Disposition: attachment; filename="ys-cache-guard-store\.example\.test-[0-9]{14}\.txt"\n\z~', $headers ) ], "The headers of the download:\n" . $headers );
    expect_same( [ true, true, false, 1 ], [ str_starts_with( $output, "== status ==\nys-cache: 0.0.0-guard-test\n" ), str_ends_with( $output, "\na request\n" ), str_contains( $output, 'JUNK' ),
        preg_match( '~^last rollup: 2~m', $output ) ], "The download starts with the status, after a rollup:\n" . substr( $output, 0, 2000 ) );

    // ---- YS_CACHE_GUARD 為 false（子程序）
    [ $code, $output, $errors ] = child( '--disabled' );
    expect_same( [ 0, '' ], [ $code, $errors ], 'YS_CACHE_GUARD false' );
    $disabled = 'DoS protection is turned off because YS_CACHE_GUARD is set to false in wp-config.php.';
    $output = explode( "\n", $output );
    expect_same( [ 'admin_notices', [ 'cli Error: ' . $disabled, 'cli Error: ' . $disabled, 'observation: off', 'early cache: not running, so nothing is recorded', 'no folder' ] ],
        [ $output[0], array_slice( $output, -5 ) ], 'Nothing is registered, and the commands refuse; without WP_CACHE the early cache does not run' );
    $html = implode( "\n", $output );
    expect_same( [ [ [ 'info', $disabled ] ], 0, 0 ], [ $notices( $html ), substr_count( $html, '<form' ), substr_count( $html, '<button' ) ], 'Only an explanation in the tab' );

    $GLOBALS['finished'] = true;
    echo "Guard settings page and command checks passed.\n";
}
