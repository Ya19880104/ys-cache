<?php
// 別的快取擋著 YS CACHE 的時候（Admin\YSCacheTakeover）：
// - 後台頁面載入時：已經不在用的外掛留下的 advanced-cache.php 自動刪除；第一次安裝、或停用前是開著的，擋著的東西不在了就開啟快取。
//   網站管理員關掉的快取、多站台、沒有權限的人、還在還原的匯入都不動。
// - 認不得的 advanced-cache.php：給網站管理員看內容，按下才刪；刪的一定是他看到的那一份。刪完接著匯入 WP Rocket、FlyingPress，或直接開啟。
// - WP Rocket、FlyingPress 還在運作：一個按鈕匯入並切換，上次沒有成功的原因也寫出來。
// - 其他快取外掛還在運作：說明是哪一個，按一下就停用它（WordPress 自己的停用網址），之後 YS CACHE 自己開始。

namespace YangSheep\Cache\Database {
    final class YSCacheSettingsRepo {
        public static function stored(): bool {
            $GLOBALS['stored_reads'] = ( $GLOBALS['stored_reads'] ?? 0 ) + 1;
            return $GLOBALS['stored'];
        }
    }
}

namespace YangSheep\Cache\Migration {
    final class YSCacheImport {
        public static function findSourcePlugin(): string {
            return $GLOBALS['source'] ?? '';
        }

        public static function sourceActive(): bool {
            return ! empty( $GLOBALS['source'] );
        }

        public static function pending(): bool {
            return $GLOBALS['pending'] ?? false;
        }

        public static function lastResult(): array {
            return $GLOBALS['last'] ?? [];
        }

        public static function migrate( bool $activeSourceOnly = false ) {
            $GLOBALS['log'][] = 'migrate';
            return $GLOBALS['migrated'];
        }
    }
}

namespace YangSheep\Cache {
    final class YSCache {
        public static function knownSettings( bool $fresh = false ): ?array {
            return $GLOBALS['settings'];
        }

        public static function settings( bool $fresh = false ): array {
            return $GLOBALS['settings'] ?? [];
        }

        public static function blockingCache( ?array $settings = null ): string {
            return $GLOBALS['blocking'] ?? ( is_file( FILE ) && ! YSCacheEarly::owned() ? 'advanced-cache.php' : '' );
        }

        public static function usesLocalHtml( array $settings ): bool {
            return ! empty( $settings['enabled'] );
        }

        public static function hasEdgeHtml( array $settings ): bool {
            return false;
        }

        public static function blockingNotice( string $blocking ): string {
            return $blocking . ' caches the pages.';
        }

        public static function enable( ?array $settings = null, ?string $id = null ): bool {
            $GLOBALS['log'][] = 'enable';
            if ( empty( $GLOBALS['can_enable'] ) ) {
                return false;
            }
            $GLOBALS['settings']['enabled'] = true;
            return true;
        }
    }

    final class YSCacheWpConfig {
        public static function ensure( array $settings, bool $fromFile = false ): string {
            $GLOBALS['log'][] = 'wp-config';
            return 'on';
        }
    }
}

namespace {
    use YangSheep\Cache\Admin\YSCacheTakeover as Takeover;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    define( 'ABSPATH', sys_get_temp_dir() . '/ys-cache-takeover-' . bin2hex( random_bytes( 6 ) ) . '/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    define( 'DAY_IN_SECONDS', 86400 );
    define( 'YS_CACHE_FILE', 'ys-cache/ys-cache.php' );
    define( 'YS_CACHE_VERSION', 'test' );
    // 另外以 off 這個參數執行一次：WP_CACHE 關閉，WordPress 不載入 advanced-cache.php。
    define( 'WP_CACHE', ( $argv[1] ?? '' ) !== 'off' );
    const FILE = WP_CONTENT_DIR . '/advanced-cache.php';
    const LEFT = "<?php\ndefine( 'BREEZE_ADVANCED_CACHE', true );\n";
    const OWN = "<?php\n// <script>company</script> page cache\n";
    mkdir( ABSPATH . 'wp-admin/includes', 0700, true );
    mkdir( WP_CONTENT_DIR, 0700, true );
    touch( ABSPATH . 'wp-admin/includes/plugin.php' );
    register_shutdown_function( static function (): void {
        is_file( FILE ) && unlink( FILE );
        rmdir( WP_CONTENT_DIR );
        unlink( ABSPATH . 'wp-admin/includes/plugin.php' );
        rmdir( ABSPATH . 'wp-admin/includes' );
        rmdir( ABSPATH . 'wp-admin' );
        rmdir( ABSPATH );
    } );

    final class WP_Error {
        public function __construct( private string $code, private string $message ) {}

        public function get_error_code(): string {
            return $this->code;
        }

        public function get_error_message(): string {
            return $this->message;
        }
    }

    /** wp_send_json_*() 結束請求。 */
    final class Sent extends Exception {}

    function wp_send_json_success( $data ): void {
        throw new Sent( json_encode( [ true, 200, $data ] ) );
    }

    function wp_send_json_error( $data, int $status = 200 ): void {
        throw new Sent( json_encode( [ false, $status, $data ] ) );
    }

    function is_wp_error( $value ): bool {
        return $value instanceof WP_Error;
    }

    function add_action( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
        $GLOBALS['hooks'][ $hook ][] = [ $callback[1], $priority ];
        return true;
    }

    function check_ajax_referer( string $action, string $name, bool $stop ): bool {
        return ( $_POST[ $name ] ?? '' ) === 'nonce-' . $action;
    }

    function wp_create_nonce( string $action ): string {
        return 'nonce-' . $action;
    }

    function current_user_can( string $capability, ...$args ): bool {
        return in_array( $capability, $GLOBALS['can'], true ) || ( $capability === 'deactivate_plugin' && ( $GLOBALS['may_deactivate'] ?? true ) );
    }

    function is_multisite(): bool {
        return $GLOBALS['multisite'] ?? false;
    }

    function wp_doing_ajax(): bool {
        return $GLOBALS['ajax'] ?? false;
    }

    function get_option( string $name, $default = false ) {
        return [ 'active_plugins' => $GLOBALS['active'] ?? [], 'date_format' => 'Y-m-d', 'time_format' => 'H:i' ][ $name ] ?? $default;
    }

    function get_plugins(): array {
        return [ 'wp-rocket/wp-rocket.php' => [ 'Name' => 'WP Rocket' ], 'breeze/breeze.php' => [ 'Name' => 'Breeze' ] ];
    }

    function get_mu_plugins(): array {
        return [];
    }

    function set_transient( string $name, $value, int $time ): bool {
        $GLOBALS['transients'][ $name ] = $value;
        return true;
    }

    function get_transient( string $name ) {
        return $GLOBALS['transients'][ $name ] ?? false;
    }

    function delete_transient( string $name ): bool {
        unset( $GLOBALS['transients'][ $name ] );
        return true;
    }

    function wp_check_invalid_utf8( string $text, bool $strip = false ): string {
        return $text;
    }

    function wp_unslash( $value ) {
        return is_string( $value ) ? stripslashes( $value ) : $value;
    }

    function get_current_screen() {
        return (object) [ 'id' => $GLOBALS['screen'] ];
    }

    function wp_enqueue_script( string $name, string $url, array $needs, string $version, bool $footer ): void {
        $GLOBALS['scripts'][] = [ $name, $url ];
    }

    function plugins_url( string $path, string $file ): string {
        return '/plugins/ys-cache/' . $path;
    }

    function wp_date( string $format, int $time ): string {
        return gmdate( $format, $time );
    }

    function size_format( int $bytes ): string {
        return $bytes . ' B';
    }

    function __( string $text, string $domain ): string {
        return $text;
    }

    function esc_html( string $text ): string {
        return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
    }

    function esc_attr( string $text ): string {
        return esc_html( $text );
    }

    function esc_url( string $url ): string {
        return esc_html( $url );
    }

    function esc_html__( string $text, string $domain ): string {
        return esc_html( $text );
    }

    function admin_url( string $path ): string {
        return '/wp-admin/' . $path;
    }

    function self_admin_url( string $path ): string {
        return admin_url( $path );
    }

    function wp_nonce_url( string $url, string $action ): string {
        return $url . '&_wpnonce=nonce-' . $action;
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
        }
    }

    foreach ( [ 'YSCacheEarly', 'YSCacheDropin', 'Admin/YSCacheTakeover' ] as $name ) {
        require dirname( __DIR__ ) . '/src/' . $name . '.php';
    }

    /** 一個新的後台請求。 */
    function site( ?string $code, array $state = [] ): void {
        is_file( FILE ) && unlink( FILE );
        $code === null || file_put_contents( FILE, $code );
        $defaults = [ 'settings' => [ 'enabled' => true ], 'stored' => true, 'source' => '', 'pending' => false, 'last' => [], 'can' => [ 'manage_options', 'activate_plugins' ],
            'multisite' => false, 'ajax' => false, 'active' => [], 'transients' => [], 'screen' => 'plugins', 'can_enable' => true, 'log' => [], 'scripts' => [], 'blocking' => null, 'stored_reads' => 0, 'may_deactivate' => true ];
        foreach ( array_replace( $defaults, $state ) as $name => $value ) {
            $GLOBALS[ $name ] = $value;
        }
        foreach ( [ 'offer' => false, 'started' => false ] as $name => $value ) {
            ( new ReflectionProperty( Takeover::class, $name ) )->setValue( null, $value );
        }
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    function shown(): string {
        ob_start();
        Takeover::enqueue();
        Takeover::show();
        return (string) ob_get_clean();
    }

    if ( ( $argv[1] ?? '' ) === 'off' ) {
        $asked = [];
        foreach ( [ true, false ] as $early ) {
            site( OWN, [ 'settings' => [ 'enabled' => true, 'early' => $early ] ] );
            $asked[] = shown() !== '';
        }
        echo json_encode( $asked );
        exit;
    }
    expect_same( '[true,false]', shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' off' ), 'With WP_CACHE off the file is only in the way of the early cache' );
    Takeover::register();
    expect_same( [ 'admin_init' => [ [ 'maintain', 10 ] ], 'admin_enqueue_scripts' => [ [ 'enqueue', 10 ] ], 'admin_notices' => [ [ 'show', 10 ] ], 'wp_ajax_ys_cache_remove_dropin' => [ [ 'ajax', 10 ] ] ],
        $GLOBALS['hooks'], 'Before wp-config.php is looked after (priority 20)' );

    // 後台頁面載入時自動做的。
    $maintained = static function ( ?string $code, array $state = [] ): array {
        site( $code, $state );
        Takeover::maintain();
        return [ is_file( FILE ), $GLOBALS['log'] ];
    };
    $new = [ 'settings' => [ 'enabled' => false ], 'stored' => false ];
    $resume = [ 'settings' => [ 'enabled' => false, 'resume' => true ] ];
    expect_same( [ false, [] ], $maintained( LEFT ), 'A leftover file is deleted while the cache is on' );
    expect_same( [ false, [ 'enable' ] ], $maintained( LEFT, $new ), 'A first install starts once nothing is in the way' );
    expect_same( [ false, [ 'enable' ] ], $maintained( null, $new ), 'for example because the other plugin is gone' );
    expect_same( [ false, [ 'enable' ] ], $maintained( null, $resume ), 'The same for a cache that was on before a deactivation' );
    expect_same( [ true, [] ], $maintained( OWN, $new ), 'An unknown file waits for the administrator' );
    expect_same( [ true, [] ], $maintained( LEFT, $new + [ 'active' => [ 'breeze/breeze.php' ] ] ), 'The file of an active plugin stays' );
    expect_same( [ false, [] ], $maintained( null, $new + [ 'blocking' => 'wp-super-cache' ] ), 'Another page cache is not replaced' );
    expect_same( [ false, [] ], $maintained( null, $new + [ 'source' => 'wp-rocket/wp-rocket.php' ] ), 'WP Rocket is switched by the import, not here' );
    expect_same( [ true, [] ], $maintained( LEFT, [ 'settings' => [ 'enabled' => false ] ] ), 'A cache that the administrator turned off needs nothing' );
    expect_same( [ true, [] ], $maintained( LEFT, [ 'settings' => null ] ), 'Settings that cannot be read' );
    foreach ( [ 'pending' => true, 'multisite' => true, 'ajax' => true, 'can' => [ 'manage_options' ] ] as $name => $value ) {
        expect_same( [ true, [] ], $maintained( LEFT, $new + [ $name => $value ] ), 'Nothing happens: ' . $name );
    }
    $maintained( null );
    expect_same( 0, $GLOBALS['stored_reads'], 'A site whose cache is on costs no query' );

    // 說明做了什麼：一次。
    $maintained( LEFT, $new );
    $html = shown();
    expect_same( [ true, true ], [ str_contains( $html, 'YS CACHE deleted wp-content/advanced-cache.php, which Breeze had left behind.' ), str_contains( $html, 'YS CACHE turned on its HTML cache.' ) ], 'What was done: ' . $html );
    ( new ReflectionProperty( Takeover::class, 'started' ) )->setValue( null, false );
    expect_same( '', shown(), 'Only once' );
    site( null, [ 'transients' => [ 'ys_cache_removed_dropin' => 'Breeze' ], 'screen' => 'edit-post' ] );
    expect_same( [ '', 1 ], [ shown(), count( $GLOBALS['transients'] ) ], 'Other screens show nothing and the message waits' );
    site( null, [ 'transients' => [ 'ys_cache_removed_dropin' => 'Breeze' ], 'can' => [] ] );
    expect_same( [ '', 1 ], [ shown(), count( $GLOBALS['transients'] ) ], 'Nor does somebody without the permission see it' );

    // 認不得的檔案。
    site( OWN );
    touch( FILE, 1700000000 );
    $html = shown();
    foreach ( [ 'could not find out which plugin wrote', '2023-11-14 22:13', strlen( OWN ) . ' B', '&lt;script&gt;company&lt;/script&gt; page cache', 'name="hash" value="' . hash( 'sha256', OWN ) . '"',
        'value="ys_cache_remove_dropin"', 'value="nonce-ys_cache_remove_dropin"', 'data-restore-nonce="nonce-ys_cache_import_settings"', 'data-confirm="', 'Delete the file and use YS CACHE' ] as $part ) {
        expect_same( true, str_contains( $html, $part ), 'The administrator can see the file and decide: ' . $part . "\n" . $html );
    }
    expect_same( [ false, [ [ 'ys-cache-takeover', '/plugins/ys-cache/assets/js/ys-cache-takeover.js' ] ], true ], [ str_contains( $html, '<script' ), $GLOBALS['scripts'], Takeover::offersFile() ], 'Escaped, with its script' );
    foreach ( [ 'dashboard' => true, 'edit-post' => false, 'toplevel_page_ys-cache' => false ] as $screen => $expected ) {
        site( OWN, [ 'screen' => $screen ] );
        expect_same( $expected, shown() !== '', 'Shown on ' . $screen );
    }
    // 設定頁印在版面裡（不經過 admin_notices），關掉的快取也看得到。
    site( OWN, [ 'screen' => 'toplevel_page_ys-cache', 'settings' => [ 'enabled' => false ] ] );
    Takeover::enqueue();
    ob_start();
    expect_same( [ true, true, 1 ], [ Takeover::settingsNotice(), str_contains( (string) ob_get_clean(), 'notice notice-warning inline' ), count( $GLOBALS['scripts'] ) ], 'On the settings page' );
    site( OWN, [ 'settings' => [ 'enabled' => false ] ] );
    expect_same( [ '', [], false ], [ shown(), $GLOBALS['scripts'], Takeover::offersFile() ], 'A cache that is off on purpose does not ask on other screens' );
    site( OWN, $new );
    expect_same( true, str_contains( shown(), 'Delete the file' ), 'A cache that never started does' );
    foreach ( [ 'can' => [ 'manage_options' ], 'multisite' => true, 'pending' => true ] as $name => $value ) {
        site( OWN, [ $name => $value ] );
        expect_same( '', shown(), 'Not shown: ' . $name );
    }
    site( LEFT, [ 'active' => [ 'breeze/breeze.php' ], 'screen' => 'toplevel_page_ys-cache', 'settings' => [ 'enabled' => false ] ] );
    expect_same( false, Takeover::settingsNotice(), 'YS CACHE is off on purpose: the file of an active plugin has the general explanation' );

    // 按下刪除。
    $pressed = static function ( array $post = [], string $method = 'POST' ): array {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST = array_replace( [ '_ajax_nonce' => 'nonce-ys_cache_remove_dropin', 'hash' => (string) @hash_file( 'sha256', FILE ) ], $post );
        try {
            Takeover::ajax();
        } catch ( Sent $sent ) {
            return json_decode( $sent->getMessage(), true );
        }
        return [];
    };
    site( OWN );
    [ $done, , $data ] = $pressed();
    expect_same( [ true, false, [ 'enable', 'wp-config' ], '/wp-admin/admin.php?page=ys-cache' ], [ $done, is_file( FILE ), $GLOBALS['log'], $data['next'] ], 'Deleted, and the cache starts' );
    site( OWN, [ 'source' => 'wp-rocket/wp-rocket.php', 'migrated' => [ 'message' => 'Imported.', 'warnings' => [ 'One' ] ] ] );
    expect_same( [ [ true, 200, [ 'message' => 'Imported.', 'warnings' => [ 'One' ], 'next' => '/wp-admin/tools.php?page=ys-cache-import' ] ], [ 'migrate' ] ], [ $pressed(), $GLOBALS['log'] ], 'With WP Rocket active the import follows' );
    site( OWN, [ 'source' => 'wp-rocket/wp-rocket.php', 'migrated' => new WP_Error( 'restore', 'Restoring.' ) ] );
    expect_same( [ false, 409, [ 'message' => 'Restoring.', 'restore' => true ] ], $pressed(), 'A switch that failed halfway is rolled back by the screen' );
    site( OWN, [ 'source' => 'wp-rocket/wp-rocket.php', 'migrated' => new WP_Error( 'settings', 'No settings.' ) ] );
    expect_same( [ false, 409, [ 'message' => 'No settings.', 'restore' => false ] ], $pressed(), 'A switch that did not begin' );
    site( OWN, [ 'blocking' => 'wp-super-cache' ] );
    [ $done, , $data ] = $pressed();
    expect_same( [ true, [], true ], [ $done, $GLOBALS['log'], str_contains( $data['message'], 'wp-super-cache caches the pages.' ) ], 'Another page cache is still active' );
    site( OWN, [ 'can_enable' => false ] );
    [ $done, $status, $data ] = $pressed();
    expect_same( [ false, 500, false, true ], [ $done, $status, is_file( FILE ), str_contains( $data['message'], 'The file was deleted, but' ) ], 'The cache cannot start' );
    $refused = [
        'nonce'       => [ [], [ '_ajax_nonce' => 'x' ], 'POST', 403 ],
        'GET'         => [ [], [], 'GET', 403 ],
        'permission'  => [ [ 'can' => [ 'manage_options' ] ], [], 'POST', 403 ],
        'multisite'   => [ [ 'multisite' => true ], [], 'POST', 403 ],
        'pending'     => [ [ 'pending' => true ], [], 'POST', 409 ],
        'other file'  => [ [], [ 'hash' => hash( 'sha256', 'x' ) ], 'POST', 409 ],
        'not text'    => [ [], [ 'hash' => [ 'x' ] ], 'POST', 409 ],
        'active'      => [ [ 'active' => [ 'breeze/breeze.php' ] ], [], 'POST', 409 ],
    ];
    foreach ( $refused as $name => [ $state, $post, $method, $expected ] ) {
        site( $name === 'active' ? LEFT : OWN, $state );
        [ $done, $status, $data ] = $pressed( $post, $method );
        expect_same( [ false, $expected, true, [], true ], [ $done, $status, is_file( FILE ), $GLOBALS['log'], $data['message'] !== '' ], 'Refused: ' . $name );
    }

    // WP Rocket 還在運作：一個按鈕匯入並切換。
    $rocket = [ 'source' => 'wp-rocket/wp-rocket.php', 'blocking' => 'wp-rocket' ];
    site( null, $rocket );
    $html = shown();
    foreach ( [ 'WP Rocket is active, so YS CACHE does not serve or store pages.', 'value="ys_cache_import_settings"', 'name="stage" value="migrate"', 'value="nonce-ys_cache_import_settings"',
        'data-next="/wp-admin/tools.php?page=ys-cache-import"', 'Import its settings and switch to YS CACHE' ] as $part ) {
        expect_same( true, str_contains( $html, $part ), 'One click switches: ' . $part . "\n" . $html );
    }
    expect_same( [ false, false, 1 ], [ str_contains( $html, 'data-confirm' ), Takeover::offersFile(), count( $GLOBALS['scripts'] ) ], 'It can be undone, so it does not ask twice' );
    site( null, $rocket + [ 'last' => [ 'state' => 'error', 'message' => 'The list is <too> long.' ] ] );
    expect_same( true, str_contains( shown(), 'The last try did not succeed: The list is &lt;too&gt; long.' ), 'Why it did not switch on its own' );
    site( null, $rocket + [ 'last' => [ 'state' => 'success', 'message' => 'Old success.' ] ] );
    expect_same( false, str_contains( shown(), 'Old success' ), 'An earlier success is not a reason' );
    site( null, $rocket + [ 'pending' => true ] );
    expect_same( '', shown(), 'An unfinished import is rolled back on its own screen' );
    site( null, [ 'settings' => [ 'enabled' => false ] ] + $rocket );
    expect_same( '', shown(), 'YS CACHE is off on purpose: no reminder on every screen' );
    site( null, [ 'settings' => [ 'enabled' => false ], 'screen' => 'toplevel_page_ys-cache' ] + $rocket );
    ob_start();
    expect_same( [ true, true ], [ Takeover::settingsNotice(), str_contains( (string) ob_get_clean(), 'Import its settings' ) ], 'The settings page offers it' );
    // 兩件事都擋著：先處理檔案，刪完接著匯入。
    site( OWN, $rocket );
    expect_same( [ true, false ], [ str_contains( $html = shown(), 'Delete the file and use YS CACHE' ), str_contains( $html, 'Import its settings and switch' ) ], 'The file comes first' );
    site( null );
    expect_same( [ '', [] ], [ shown(), $GLOBALS['scripts'] ], 'Nothing in the way, nothing shown' );

    // 其他快取外掛還在運作：說明是哪一個，按一下停用它。YS CACHE 在它停用後的下一個後台頁面開始（maintain()）。
    $starts = 'YS CACHE takes over on its own once the other page cache is off.';
    $breeze = [ 'active' => [ 'ys-cache/ys-cache.php', 'breeze/breeze.php' ], 'blocking' => 'breeze' ];
    foreach ( [ 'on' => [], 'first install' => $new, 'on before a deactivation' => $resume ] as $name => $state ) {
        site( LEFT, $state + $breeze );
        $html = shown();
        foreach ( [ '<p>breeze caches the pages.</p><p>' . $starts, 'href="/wp-admin/plugins.php?action=deactivate&amp;plugin=breeze%2Fbreeze.php&amp;_wpnonce=nonce-deactivate-plugin_breeze/breeze.php"', '>Deactivate Breeze and use YS CACHE</a>', 'The settings of the other plugin are not imported.' ] as $part ) {
            expect_same( true, str_contains( $html, $part ), 'Another cache plugin (' . $name . '): ' . $part . "\n" . $html );
        }
        expect_same( [ false, [], false ], [ str_contains( $html, '<form' ), $GLOBALS['scripts'], Takeover::offersFile() ], 'A plain WordPress link' );
    }
    site( null, [ 'screen' => 'toplevel_page_ys-cache' ] + $breeze );
    ob_start();
    expect_same( [ true, 1 ], [ Takeover::settingsNotice(), substr_count( (string) ob_get_clean(), 'breeze caches the pages.' ) ], 'The settings page says it once' );
    foreach ( [ 'plugins', 'toplevel_page_ys-cache' ] as $screen ) {
        site( null, [ 'screen' => $screen, 'settings' => [ 'enabled' => false ] ] + $breeze );
        expect_same( [ '', false ], [ shown(), Takeover::settingsNotice() ], 'YS CACHE is off on purpose, it would not start: ' . $screen );
    }
    $explained = [
        'no permission for this plugin'   => [ $breeze + [ 'may_deactivate' => false ], 'breeze caches the pages.' ],
        'LiteSpeed Cache can work with it' => [ [ 'active' => [ 'litespeed-cache/litespeed-cache.php' ], 'blocking' => 'litespeed-cache' ], 'litespeed-cache caches the pages.' ],
        'a hosting plugin'                => [ [ 'active' => [ 'sg-cachepress/sg-cachepress.php' ], 'blocking' => 'sg-cachepress' ], 'sg-cachepress caches the pages.' ],
    ];
    foreach ( $explained as $name => [ $state, $part ] ) {
        site( null, $state );
        $html = shown();
        expect_same( [ true, false, false ], [ str_contains( $html, '<p>' . $part . '</p><p>' . $starts . '</p>' ), str_contains( $html, '<a ' ), str_contains( $html, 'not imported' ) ], 'Explained without a button: ' . $name . "\n" . $html );
    }
    // 不在快取外掛名單裡，但檔案是它寫的：指名是誰，而不是「另一個外掛」。
    site( LEFT, [ 'active' => [ 'breeze/breeze.php' ] ] );
    $html = shown();
    expect_same( [ true, false ], [ str_contains( $html, 'wp-content/advanced-cache.php belongs to Breeze, which is active.' ), str_contains( $html, '<a ' ) ], 'The owner of the file: ' . $html );
    site( null, [ 'blocking' => 'advanced-cache.php' ] );
    expect_same( '', shown(), 'A file that cannot be read or is a symbolic link has the general explanation' );

    // 按鈕的腳本，在 Node.js 裡執行：送出表單、成功後前往下一頁；切換到一半失敗時在新的請求裡還原。
    $node = getenv( 'NODE_BINARY' ) ?: '';
    foreach ( $node === '' ? explode( PATH_SEPARATOR, (string) getenv( 'PATH' ) ) : [] as $directory ) {
        foreach ( [ 'node', 'node.exe' ] as $name ) {
            if ( $node === '' && $directory !== '' && is_file( $directory . DIRECTORY_SEPARATOR . $name ) ) {
                $node = $directory . DIRECTORY_SEPARATOR . $name;
            }
        }
    }
    if ( $node === '' ) {
        echo "Takeover tests passed (script behavior skipped: Node.js unavailable).\n";
        exit( 0 );
    }
    $harness = ABSPATH . 'takeover-test.js';
    file_put_contents( $harness, <<<'JS'
'use strict';
const vm = require('vm');
const source = require('fs').readFileSync(process.argv[2], 'utf8');
class Fields extends Map {
    constructor(form) { super(form ? form.fields : []); }
}
const run = async (dataset, replies, confirmed = true) => {
    const button = { disabled: false };
    const status = { hidden: true, textContent: '' };
    const seen = { sent: [], went: null, asked: [], said: [] };
    let submit;
    const form = {
        fields: [['action', 'first'], ['_ajax_nonce', 'n1']],
        dataset: { next: '/results', busy: 'Working', failed: 'Unknown result', restoreNonce: 'n2', ...dataset },
        querySelector: (what) => (what === '[data-status]' ? status : button),
        getAttribute: () => '/ajax',
        addEventListener: (name, listener) => { submit = listener; },
    };
    const context = {
        document: { querySelectorAll: () => [form] },
        window: { confirm: (text) => { seen.asked.push(text); return confirmed; }, location: { assign: (url) => { seen.went = url; } } },
        FormData: Fields,
        fetch: async (url, options) => {
            seen.sent.push([url, options.method, options.credentials, Object.fromEntries(options.body)]);
            seen.said.push(status.textContent);
            const reply = replies.shift();
            if (reply === undefined) throw new Error('offline');
            return { json: async () => reply };
        },
        Error,
    };
    vm.runInNewContext(source, context);
    let stopped = false;
    await submit({ preventDefault: () => { stopped = true; } });
    return { ...seen, stopped, status: status.textContent, hidden: status.hidden, disabled: button.disabled };
};
(async () => {
    const first = ['/ajax', 'POST', 'same-origin', { action: 'first', _ajax_nonce: 'n1' }];
    const out = [];
    const same = (label, actual, expected) => { if (JSON.stringify(actual) !== JSON.stringify(expected)) out.push(label + ': ' + JSON.stringify(actual)); };
    let r = await run({ confirm: 'Sure?' }, [{ success: true, data: { message: 'Done', next: '/settings' } }]);
    same('deleted', [r.sent, r.went, r.asked, r.said, r.status, r.hidden, r.stopped, r.disabled], [[first], '/settings', ['Sure?'], ['Working'], 'Done', false, true, true]);
    r = await run({}, [{ success: true, data: { message: 'Done', warnings: [] } }]);
    same('switched', [r.went, r.asked], ['/results', []]);
    r = await run({ confirm: 'Sure?' }, [], false);
    same('not confirmed', [r.sent, r.went, r.stopped, r.disabled], [[], null, true, false]);
    r = await run({}, [{ success: false, data: { message: 'Refused', restore: false } }]);
    same('refused', [r.sent.length, r.went, r.status, r.disabled], [1, null, 'Refused', false]);
    r = await run({}, [{ success: false, data: { message: 'Restoring', restore: true } }, { success: true, data: { message: 'Restored' } }]);
    same('rolled back', [r.sent[1], r.said, r.went, r.status, r.disabled],
        [['/ajax', 'POST', 'same-origin', { action: 'ys_cache_import_settings', stage: 'restore', _ajax_nonce: 'n2' }], ['Working', 'Restoring'], null, 'Restored', false]);
    r = await run({}, []);
    same('no answer', [r.went, r.status, r.disabled], [null, 'Unknown result', false]);
    r = await run({}, [{ success: false }]);
    same('not the answer of YS CACHE', [r.went, r.status], [null, 'Unknown result']);
    console.log(out.length ? out.join('\n') : 'ok');
})();
JS
    );
    $output = trim( (string) shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( $harness ) . ' ' . escapeshellarg( dirname( __DIR__ ) . '/assets/js/ys-cache-takeover.js' ) . ' 2>&1' ) );
    unlink( $harness );
    expect_same( 'ok', $output, 'The buttons' );

    echo "Takeover tests passed.\n";
}
