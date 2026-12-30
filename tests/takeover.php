<?php
// 別的快取擋著 YS CACHE 的時候（Admin\YSCacheTakeover）：
// - 後台頁面載入時：已經不在用的外掛留下的 advanced-cache.php，和原廠的相同就自動刪除，改過的由網站管理員決定；第一次安裝、或停用前是開著的，擋著的東西不在了就開啟快取。
//   網站管理員關掉的快取、多站台、沒有權限的人、還在還原的匯入都不動。別的快取外掛正在更新（暫時停用）、只在這位管理員的請求裡
//   藏起來時也不動。匯入被擋下或還原過、來源外掛還留著時不自己開始，改提出匯入：少了它的排除規則，不該快取的頁面會被快取。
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
        /** $GLOBALS['installed_source']：裝著、沒有啟用的。 */
        public static function findSourcePlugin(): string {
            return $GLOBALS['source'] ?: $GLOBALS['installed_source'];
        }

        public static function sourceActive(): bool {
            $GLOBALS['source_reads']++;
            return ! empty( $GLOBALS['source'] ) || in_array( 'wp-rocket/wp-rocket.php', get_option( 'active_plugins' ), true );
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
        /** $GLOBALS['fresh']：別的請求剛存好的設定，重新讀取才看得到。 */
        public static function knownSettings( bool $fresh = false ): ?array {
            if ( $fresh && $GLOBALS['fresh'] !== false ) {
                $GLOBALS['settings'] = $GLOBALS['fresh'];
            }
            return $GLOBALS['settings'];
        }

        public static function settings( bool $fresh = false ): array {
            return $GLOBALS['settings'] ?? [];
        }

        public static function blockingCache( ?array $settings = null ): string {
            if ( $GLOBALS['blocking'] === 'throws' ) {
                throw new \Error( 'x' );
            }
            if ( isset( $GLOBALS['blocking'] ) ) {
                return $GLOBALS['blocking'];
            }
            // 和真正的一樣：啟用清單裡的第一個，沒有時才看檔案。
            foreach ( get_option( 'active_plugins' ) as $file ) {
                if ( in_array( explode( '/', $file )[0], $GLOBALS['caches'], true ) ) {
                    return explode( '/', $file )[0];
                }
            }
            return is_file( FILE ) && ! YSCacheEarly::owned() ? 'advanced-cache.php' : '';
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
    define( 'WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins' );
    define( 'DAY_IN_SECONDS', 86400 );
    define( 'MINUTE_IN_SECONDS', 60 );
    define( 'YS_CACHE_FILE', 'ys-cache/ys-cache.php' );
    define( 'YS_CACHE_VERSION', 'test' );
    // 另外以 off 這個參數執行一次：WP_CACHE 關閉，WordPress 不載入 advanced-cache.php。
    define( 'WP_CACHE', ( $argv[1] ?? '' ) !== 'off' );
    const FILE = WP_CONTENT_DIR . '/advanced-cache.php';
    const LEFT = "<?php\ndefine( 'BREEZE_ADVANCED_CACHE', true );\n";
    /** 同一個檔案，有人改過。 */
    const EDITED = LEFT . "include '/srv/own-cache.php';\n";
    const OWN = "<?php\n// <script>company</script> page cache\n";
    const ROCKET = "<?php\nuse WP_Rocket\\Buffer\\Cache;\ndefine( 'WP_ROCKET_ADVANCED_CACHE', true );\n";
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
        $GLOBALS['hooks'][ $hook ][] = [ $callback[1], $priority, $accepted ];
        return true;
    }

    function add_filter( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
        if ( is_array( $callback ) ) {
            return add_action( $hook, $callback, $priority, $accepted );
        }
        $GLOBALS['filters'][ $hook ][] = $callback;
        return true;
    }

    function remove_filter( string $hook, $callback, int $priority = 10 ): bool {
        $left = array_filter( $GLOBALS['filters'][ $hook ] ?? [], static fn ( $added ): bool => $added !== $callback );
        $same = count( $left ) < count( $GLOBALS['filters'][ $hook ] ?? [] );
        $GLOBALS['filters'][ $hook ] = $left;
        $GLOBALS['filters'] = array_filter( $GLOBALS['filters'] );
        return $same;
    }

    /** 存在資料庫裡的啟用清單，不經過篩選器；平常與 get_option() 相同。 */
    function wp_load_alloptions(): array {
        return [ 'active_plugins' => $GLOBALS['stored_active'] ?? serialize( $GLOBALS['active'] ) ];
    }

    function maybe_unserialize( $value ) {
        return is_string( $value ) && str_starts_with( $value, 'a:' ) ? unserialize( $value ) : $value;
    }

    function is_plugin_active( string $file ): bool {
        return in_array( $file, get_option( 'active_plugins' ), true );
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

    function wp_doing_cron(): bool {
        return $GLOBALS['cron'] ?? false;
    }

    function get_option( string $name, $default = false ) {
        if ( isset( $GLOBALS['filters'][ 'pre_option_' . $name ] ) ) {
            return end( $GLOBALS['filters'][ 'pre_option_' . $name ] )( false );
        }
        return [ 'active_plugins' => $GLOBALS['active'] ?? [], 'date_format' => 'Y-m-d', 'time_format' => 'H:i' ][ $name ] ?? $default;
    }

    function get_plugins(): array {
        return [ 'wp-rocket/wp-rocket.php' => [ 'Name' => 'WP Rocket' ], 'breeze/breeze.php' => [ 'Name' => 'Breeze' ], 'wp-super-cache/wp-cache.php' => [ 'Name' => 'WP Super Cache' ],
            'wp-rocket-stable/wp-rocket.php' => [ 'Name' => 'WP Rocket' ] ];
    }

    function get_mu_plugins(): array {
        return [];
    }

    function set_transient( string $name, $value, int $time ): bool {
        $GLOBALS['transients'][ $name ] = $value;
        $GLOBALS['lives'][ $name ] = $time;
        return true;
    }

    function get_transient( string $name ) {
        $GLOBALS['transient_reads']++;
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

    function _x( string $text, string $context, string $domain ): string {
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

    ( require __DIR__ . '/fixtures/dropin-class.php' )( [ 'Breeze' => LEFT, 'WP Rocket' => ROCKET ] );
    foreach ( [ 'YSCacheEarly', 'Admin/YSCacheAdmin', 'Admin/YSCacheTakeover' ] as $name ) {
        require dirname( __DIR__ ) . '/src/' . $name . '.php';
    }

    /** 一個新的後台請求。 */
    function site( ?string $code, array $state = [] ): void {
        is_file( FILE ) && unlink( FILE );
        if ( $code !== null ) {
            file_put_contents( FILE, $code );
            touch( FILE, time() - 3600 );
        }
        $defaults = [ 'settings' => [ 'enabled' => true ], 'stored' => true, 'source' => '', 'pending' => false, 'last' => [], 'can' => [ 'manage_options', 'activate_plugins' ],
            'multisite' => false, 'ajax' => false, 'cron' => false, 'active' => [], 'transients' => [], 'screen' => 'plugins', 'can_enable' => true, 'log' => [], 'scripts' => [], 'blocking' => null, 'caches' => [ 'wp-fastest-cache' ], 'stored_reads' => 0, 'may_deactivate' => true,
            'installed_source' => '', 'fresh' => false, 'stored_active' => null, 'filters' => [], 'lives' => [], 'transient_reads' => 0, 'source_reads' => 0, 'pagenow' => 'plugins.php' ];
        foreach ( array_replace( $defaults, $state ) as $name => $value ) {
            $GLOBALS[ $name ] = $value;
        }
        ( new ReflectionProperty( Takeover::class, 'offer' ) )->setValue( null, false );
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
    expect_same( [ 'admin_init' => [ [ 'maintain', 10, 0 ] ], 'upgrader_pre_install' => [ [ 'updating', 9, 2 ] ], 'deactivated_plugin' => [ [ 'deactivated', 10, 1 ] ], 'admin_enqueue_scripts' => [ [ 'enqueue', 10, 0 ] ],
        'admin_notices' => [ [ 'show', 10, 0 ] ], 'wp_ajax_ys_cache_remove_dropin' => [ [ 'ajax', 10, 0 ] ] ],
        $GLOBALS['hooks'], 'Before wp-config.php is looked after (priority 20), and before WordPress deactivates a plugin that it updates (priority 10)' );

    // 後台頁面載入時自動做的。
    $maintained = static function ( ?string $code, array $state = [] ): array {
        site( $code, $state );
        Takeover::maintain();
        return [ is_file( FILE ), $GLOBALS['log'] ];
    };
    $new = [ 'settings' => [ 'enabled' => false ], 'stored' => false ];
    $resume = [ 'settings' => [ 'enabled' => false, 'resume' => 'on' ] ];
    expect_same( [ false, [] ], $maintained( LEFT ), 'A leftover file is deleted while the cache is on' );
    expect_same( [ false, [ 'enable' ] ], $maintained( LEFT, $new ), 'A first install starts once nothing is in the way' );
    expect_same( [ false, [ 'enable' ] ], $maintained( null, $new ), 'for example because the other plugin is gone' );
    expect_same( [ false, [ 'enable' ] ], $maintained( null, $resume ), 'The same for a cache that was on before a deactivation' );
    expect_same( [ true, [] ], $maintained( OWN, $new ), 'An unknown file waits for the administrator' );
    foreach ( [ 'waiting' => $new, 'on' => [] ] as $name => $state ) {
        expect_same( [ [ true, [] ], EDITED, [] ], [ $maintained( EDITED, $state ), file_get_contents( FILE ), $GLOBALS['transients'] ], 'So does a file that somebody changed: ' . $name );
    }
    expect_same( [ true, [] ], $maintained( LEFT, $new + [ 'active' => [ 'breeze/breeze.php' ] ] ), 'The file of an active plugin stays' );
    expect_same( [ false, [] ], $maintained( null, $new + [ 'blocking' => 'wp-super-cache' ] ), 'Another page cache is not replaced' );
    expect_same( [ false, [] ], $maintained( LEFT, $new + [ 'blocking' => 'wp-super-cache' ] ), 'also when the file of a third one was in the way' );
    expect_same( [ false, [] ], $maintained( LEFT, $new + [ 'source' => 'wp-rocket/wp-rocket.php' ] ), 'nor WP Rocket' );
    expect_same( [ false, [] ], $maintained( null, $new + [ 'source' => 'wp-rocket/wp-rocket.php' ] ), 'WP Rocket is switched by the import, not here' );
    expect_same( [ true, [] ], $maintained( LEFT, [ 'settings' => [ 'enabled' => false ] ] ), 'A cache that the administrator turned off needs nothing' );
    expect_same( [ true, [] ], $maintained( LEFT, [ 'settings' => null ] ), 'Settings that cannot be read' );
    foreach ( [ 'pending' => true, 'multisite' => true, 'ajax' => true, 'can' => [ 'manage_options' ] ] as $name => $value ) {
        expect_same( [ true, [] ], $maintained( LEFT, $new + [ $name => $value ] ), 'Nothing happens: ' . $name );
    }
    $maintained( null );
    expect_same( [ 0, 0 ], [ $GLOBALS['stored_reads'], $GLOBALS['transient_reads'] ], 'A site whose cache is on costs no query' );
    $maintained( null, $new + [ 'blocking' => 'w3-total-cache' ] );
    expect_same( [ 0, 0 ], [ $GLOBALS['source_reads'], $GLOBALS['transient_reads'] ], 'Waiting next to another cache plugin does not read the plugin folder on every page' );

    // 更新啟用中的快取外掛（update.php）：WordPress 先靜靜停用它、換好檔案，再用另一個請求啟用。那之間它只是暫時不在。
    expect_same( [ true, [] ], $maintained( LEFT, $new + [ 'pagenow' => 'update.php' ] ), 'The screen that updates a plugin' );
    $plugin = [ 'plugin' => 'breeze/breeze.php', 'type' => 'plugin' ];
    site( LEFT, $new + [ 'active' => [ 'breeze/breeze.php' ] ] );
    expect_same( [ true, 'x', [ 'ys_cache_updating_plugin' => 'breeze/breeze.php' ], 300 ], [ Takeover::updating( true, $plugin ), Takeover::updating( 'x', $plugin ), $GLOBALS['transients'], $GLOBALS['lives']['ys_cache_updating_plugin'] ],
        'The update of an active plugin is written down, the answer of other filters passes through' );
    $GLOBALS['active'] = [];
    Takeover::maintain();
    expect_same( [ true, [], '' ], [ is_file( FILE ), $GLOBALS['log'], shown() ], 'Another admin page during the update leaves everything alone' );
    Takeover::deactivated( 'hello/hello.php' );
    Takeover::maintain();
    expect_same( [ true, [] ], [ is_file( FILE ), $GLOBALS['log'] ], 'Somebody deactivating another plugin changes nothing' );
    Takeover::deactivated( 'breeze/breeze.php' );
    Takeover::maintain();
    expect_same( [ false, [ 'enable' ] ], [ is_file( FILE ), $GLOBALS['log'] ], 'Deactivating it on purpose right after an update does not have to wait' );
    expect_same( [ false, [ 'enable' ] ], $maintained( LEFT, $new + [ 'active' => [ 'hello/hello.php' ], 'transients' => [ 'ys_cache_updating_plugin' => 'hello/hello.php' ] ] ), 'A plugin that is active again after its update is no reason to wait' );
    foreach ( [ [ true, [ 'plugin' => 'hello/hello.php', 'type' => 'plugin' ] ], [ true, [ 'theme' => 'x', 'type' => 'theme' ] ], [ true, null ], [ new WP_Error( 'x', 'x' ), $plugin ], [ true, [ 'plugin' => [ 'x' ], 'type' => 'plugin' ] ] ] as [ $answer, $extra ] ) {
        site( null, [ 'active' => [ 'breeze/breeze.php' ] ] );
        expect_same( [ $answer, [] ], [ Takeover::updating( $answer, $extra ), $GLOBALS['transients'] ], 'Not the update of an active plugin' );
    }
    // 只有 WordPress 真的先停用它的更新才算。AJAX 與批次更新（bulk_upgrade() 不帶 type）和背景更新（WP-Cron）不停用外掛：
    // 同時進行時也不能蓋掉正在更新的那一個，否則會刪掉它的檔案。
    foreach ( [ 'an AJAX update' => [ [ 'plugin' => 'hello/hello.php' ], false ], 'a background update' => [ [ 'plugin' => 'hello/hello.php', 'type' => 'plugin' ], true ] ] as $name => [ $extra, $background ] ) {
        site( LEFT, $new + [ 'active' => [ 'breeze/breeze.php', 'hello/hello.php' ] ] );
        Takeover::updating( true, $plugin );
        $GLOBALS['active'] = [ 'hello/hello.php' ];
        $GLOBALS['cron'] = $background;
        Takeover::updating( true, $extra );
        $GLOBALS['cron'] = false;
        Takeover::maintain();
        expect_same( [ true, [] ], [ is_file( FILE ), $GLOBALS['log'] ], 'While Breeze is updated, ' . $name . ' of another plugin starts' );
    }

    // 除錯工具只在這位管理員的請求裡把外掛藏起來：其他人的請求照樣由它快取。
    foreach ( [ 'breeze/breeze.php' => LEFT, 'wp-fastest-cache/wpFastestCache.php' => null, 'wp-rocket/wp-rocket.php' => null ] as $hidden => $code ) {
        expect_same( [ $code !== null, [] ], $maintained( $code, $new + [ 'active' => [ 'ys-cache/ys-cache.php' ], 'stored_active' => serialize( [ 'ys-cache/ys-cache.php', $hidden ] ) ] ), 'Hidden in this session only: ' . $hidden );
        expect_same( [ [], [ 'ys-cache/ys-cache.php' ] ], [ $GLOBALS['filters'], get_option( 'active_plugins' ) ], 'The tool keeps its own view afterwards' );
    }
    expect_same( [ false, [ 'enable' ] ], $maintained( LEFT, $new + [ 'active' => [ 'ys-cache/ys-cache.php' ], 'stored_active' => serialize( [ 'ys-cache/ys-cache.php', 'hello/hello.php' ] ) ] ), 'Any other hidden plugin does not matter' );
    expect_same( [ false, [ 'enable' ] ], $maintained( LEFT, $new + [ 'stored_active' => 'x' ] ), 'A stored list that cannot be read does not matter' );

    // 匯入被擋下、還原過：排除規則沒有接手，不自己開始。來源外掛已經刪除時開始，但說明少了什麼。
    foreach ( [ 'error', 'restored' ] as $before ) {
        $refused = $new + [ 'installed_source' => 'wp-rocket/wp-rocket.php', 'last' => [ 'state' => $before, 'message' => 'The list is too long.' ] ];
        expect_same( [ false, [] ], $maintained( null, $refused ), 'WP Rocket was deactivated after an import that did not succeed: ' . $before );
        $html = shown();
        foreach ( [ 'WP Rocket is no longer active, but its settings were not imported.', 'The last try did not succeed: The list is too long.', 'name="stage" value="migrate"', 'Import its settings and switch to YS CACHE' ] as $part ) {
            expect_same( true, str_contains( $html, $part ), 'The administrator decides: ' . $part . "\n" . $html );
        }
        $maintained( null, [ 'settings' => [ 'enabled' => false ] ] + $refused + [ 'screen' => 'toplevel_page_ys-cache' ] );
        site( null, [ 'settings' => [ 'enabled' => false ], 'stored' => true ] + $refused );
        expect_same( '', shown(), 'Not for a cache that is off on purpose' );
        expect_same( [ false, [ 'enable' ] ], $maintained( null, [ 'installed_source' => '' ] + $refused ), 'The old plugin was deleted: ' . $before );
        expect_same( true, str_contains( shown(), 'The settings of the previous cache plugin were never imported' ), 'and what is missing is said' );
        expect_same( [ false, [] ], $maintained( null, [ 'blocking' => 'breeze', 'active' => [ 'breeze/breeze.php' ] ] + $refused ), 'Yet another page cache' );
        $html = shown();
        foreach ( [ '<p>breeze caches the pages.</p><p>YS CACHE will not start on its own, because the settings of WP Rocket were not imported. Deactivate Breeze first and then import them, or add the pages that WP Rocket kept out of the cache to the exclusions in the YS CACHE settings.',
            '>Deactivate Breeze</a>' ] as $part ) {
            expect_same( true, str_contains( $html, $part ), 'comes first, without promising to start: ' . $part . "\n" . $html );
        }
        expect_same( [ false, false ], [ str_contains( $html, 'takes over on its own' ), str_contains( $html, 'and use YS CACHE' ) ], 'It would not start by itself' );
        expect_same( 'YS CACHE takes over on its own once that plugin is deactivated.', Takeover::next( 'breeze', [ 'enabled' => false, 'resume' => 'saved' ] ), 'Exclusions were added' );
        // 設定頁、存檔的回應、提示與網站健康狀態都說這一句。匯入會停用 WP Rocket 自己；它停用之後還有別的快取擋著的話，先請他關掉那一個。
        $import = 'Import them';
        $off = 'Turn off the other page cache first and then import them';
        $rocket = 'wp-rocket/wp-rocket.php';
        foreach ( [
            'nothing'                              => [ [], null, $import ],
            'WP Rocket itself'                     => [ [ $rocket ], null, $import ],
            'another plugin'                       => [ [ 'breeze/breeze.php' ], null, 'Deactivate Breeze first and then import them' ],
            'another plugin and WP Rocket'         => [ [ 'breeze/breeze.php', $rocket ], null, 'Deactivate Breeze first and then import them' ],
            'WP Rocket and another plugin'         => [ [ $rocket, 'wp-super-cache/wp-cache.php' ], null, 'Deactivate WP Super Cache first and then import them' ],
            'a hosting plugin'                     => [ [ 'sg-cachepress/sg-cachepress.php' ], null, $off ],
            'WP Rocket and a hosting plugin'       => [ [ $rocket, 'sg-cachepress/sg-cachepress.php' ], null, $off ],
            'a file nobody knows'                  => [ [], OWN, $off ],
            'a file that YS CACHE deletes'         => [ [], LEFT, $import ],
            'a file that somebody changed'         => [ [], EDITED, $off ],
            'the changed file of WP Rocket itself' => [ [ $rocket ], ROCKET . "// own\n", $import ],
            'what WP Rocket left, changed'         => [ [], ROCKET . "// own\n", $off ],
            'WP Rocket and a file somebody changed' => [ [ $rocket ], EDITED, $off ],
            'WP Rocket and the file of a plugin that is active, too' => [ [ $rocket, 'company-cache/company-cache.php' ], "<?php\ninclude '/srv/wp-content/plugins/company-cache/run.php';\n", $off ],
            'WP Rocket and its file'               => [ [ $rocket ], ROCKET, $import ],
            'WP Rocket in another folder, its file' => [ [ 'wp-rocket-stable/wp-rocket.php' ], ROCKET, $import ],
        ] as $name => [ $plugins, $file, $order ] ) {
            site( $file, [ 'active' => $plugins, 'installed_source' => in_array( 'wp-rocket-stable/wp-rocket.php', $plugins, true ) ? 'wp-rocket-stable/wp-rocket.php' : $rocket,
                'caches' => [ 'breeze', 'wp-rocket', 'wp-super-cache', 'sg-cachepress' ] ] + $refused );
            expect_same( [ 'YS CACHE will not start on its own, because the settings of WP Rocket were not imported. ' . $order . ', or add the pages that WP Rocket kept out of the cache to the exclusions in the YS CACHE settings.', [], $plugins ],
                [ Takeover::next( Takeover::blocking( $GLOBALS['settings'] ), $GLOBALS['settings'] ), $GLOBALS['filters'], get_option( 'active_plugins' ) ], 'What to do first while this is in the way: ' . $name );
        }
        site( null, [ 'active' => [ $rocket ], 'stored_active' => serialize( [ $rocket, 'breeze/breeze.php' ] ), 'installed_source' => $rocket, 'caches' => [ 'breeze', 'wp-rocket' ] ] + $refused );
        expect_same( [ 'breeze', [], [ $rocket ] ], [ Takeover::others( $rocket, $GLOBALS['settings'] ), $GLOBALS['filters'], get_option( 'active_plugins' ) ], 'Another cache that a tool hides in this session only' );
    }
    expect_same( [ false, [ 'enable' ] ], $maintained( null, $new + [ 'installed_source' => 'wp-rocket/wp-rocket.php' ] ), 'WP Rocket is only installed, nobody tried to import it' );
    expect_same( [ false, [ 'enable' ] ], $maintained( null, $new + [ 'installed_source' => 'wp-rocket/wp-rocket.php', 'last' => [ 'state' => 'idle' ] ] ), 'An attempt without a source plugin' );
    // 在設定頁存成開啟（YSCache::save()）：看過說明、自己加過排除規則，不必再問。
    expect_same( [ false, [ 'enable' ] ], $maintained( null, [ 'settings' => [ 'enabled' => false, 'resume' => 'saved' ], 'installed_source' => 'wp-rocket/wp-rocket.php', 'last' => [ 'state' => 'error', 'message' => 'x' ] ] ),
        'An administrator who added exclusions meanwhile has decided' );
    expect_same( false, str_contains( shown(), 'never imported' ), 'and is not told to add them' );
    expect_same( [ false, [] ], $maintained( null, $resume + [ 'installed_source' => 'wp-rocket/wp-rocket.php', 'last' => [ 'state' => 'error', 'message' => 'x' ] ] ), 'Saving any other setting is no decision about the exclusions' );

    // YSCache::activate()：啟用 YS CACHE 時要不要開始，與這裡一致。多站台不提出任何事，照舊。
    $failed = [ 'installed_source' => 'wp-rocket/wp-rocket.php', 'last' => [ 'state' => 'error', 'message' => 'x' ] ];
    foreach ( [
        'a first install'                      => [ $new, true ],
        'on before a deactivation'             => [ $resume, true ],
        'saved while waiting'                  => [ [ 'settings' => [ 'enabled' => false, 'resume' => 'saved' ] ], true ],
        'on'                                   => [ [], false ],
        'off on purpose'                       => [ [ 'settings' => [ 'enabled' => false ] ], false ],
        'a first install, import refused'      => [ $new + $failed, false ],
        'waiting, import refused'              => [ $resume + $failed, false ],
        'exclusions added, import refused'     => [ [ 'settings' => [ 'enabled' => false, 'resume' => 'saved' ] ] + $failed, true ],
        'a first install on multisite'         => [ $new + $failed + [ 'multisite' => true ], true ],
        'on before a deactivation, multisite'  => [ $resume + [ 'multisite' => true ], true ],
    ] as $name => [ $state, $expected ] ) {
        site( null, $state );
        expect_same( $expected, Takeover::startsOnActivation( $GLOBALS['settings'] ), 'Starts when YS CACHE is activated: ' . $name );
    }
    // 伺服器快取（Nginx、YS CLOUD、LiteSpeed、CDN）管理 HTML 的網站不看快取的開關：少了排除規則、還沒決定時也不交給它們。
    foreach ( [
        'was on, import refused'     => [ $resume + $failed, true ],
        'was on, import rolled back' => [ $resume + [ 'last' => [ 'state' => 'restored' ] ], true ],
        'was on'                     => [ $resume, false ],
        'was on, import worked'      => [ $resume + [ 'last' => [ 'state' => 'success' ] ], false ],
        // 切換沒有成功、還沒還原：WP Rocket 停用了，它的排除規則還沒有接手。沒有寫下結果的是請求中途斷了。
        'was on, not rolled back'    => [ $resume + [ 'last' => [ 'state' => 'restoring' ], 'pending' => true ], true ],
        'was on, import cut off'     => [ $resume + [ 'pending' => true ], true ],
        'added, not rolled back'     => [ [ 'settings' => [ 'enabled' => false, 'resume' => 'saved' ], 'pending' => true ], false ],
        'exclusions added'           => [ [ 'settings' => [ 'enabled' => false, 'resume' => 'saved' ] ] + $failed, false ],
        'on'                         => [ $failed, false ],
        'off on purpose'             => [ [ 'settings' => [ 'enabled' => false ] ] + $failed, false ],
        'multisite'                  => [ $resume + $failed + [ 'multisite' => true ], false ],
    ] as $name => [ $state, $expected ] ) {
        site( null, $state );
        expect_same( [ $expected, 0 ], [ Takeover::holds( $GLOBALS['settings'] ), $GLOBALS['stored_reads'] ], 'Pages are kept from the server cache: ' . $name );
    }
    // 多站台：maintain() 不做事，所以設定頁也不能說會自己接手。
    foreach ( [ $new, $resume ] as $state ) {
        foreach ( [ false, true ] as $multisite ) {
            site( null, [ 'multisite' => $multisite ] + $state );
            expect_same( ! $multisite, Takeover::waiting( $GLOBALS['settings'] ), 'Waits, except on multisite' );
        }
    }
    // 設定頁與儲存：等著接手時，只在這位管理員的請求裡藏起來的快取外掛也算擋著。
    site( null, $new + [ 'active' => [ 'ys-cache/ys-cache.php' ], 'stored_active' => serialize( [ 'ys-cache/ys-cache.php', 'wp-fastest-cache/wpFastestCache.php' ] ) ] );
    expect_same( [ 'wp-fastest-cache', [], [ 'ys-cache/ys-cache.php' ] ], [ Takeover::blocking( $GLOBALS['settings'] ), $GLOBALS['filters'], get_option( 'active_plugins' ) ], 'Hidden from this administrator, still in the way' );
    site( null, $new + [ 'blocking' => 'throws' ] );
    $GLOBALS['stored_active'] = serialize( [ 'x/x.php' ] );
    $thrown = false;
    try {
        Takeover::blocking( $GLOBALS['settings'] );
    } catch ( Error ) {
        $thrown = true;
    }
    expect_same( [ true, [] ], [ $thrown, $GLOBALS['filters'] ], 'The view of the tool is always given back' );

    // 同時進行的匯入剛存好設定：重新讀一次，不用稍早讀到的舊設定蓋掉它。
    expect_same( [ false, [] ], $maintained( null, $resume + [ 'fresh' => [ 'enabled' => true, 'exclude_paths' => '/member/*' ] ] ), 'An import that just finished in another request' );
    expect_same( [ false, [] ], $maintained( null, $resume + [ 'fresh' => null ] ), 'Settings that cannot be read a moment later' );
    expect_same( [ false, [ 'enable' ] ], $maintained( null, $resume + [ 'fresh' => $resume['settings'] ] ), 'Nothing changed in the meantime' );

    // 說明做了什麼：一次。
    $maintained( LEFT, $new );
    $html = shown();
    expect_same( [ true, true ], [ str_contains( $html, 'YS CACHE deleted wp-content/advanced-cache.php, which Breeze had left behind.' ), str_contains( $html, 'YS CACHE turned on its HTML cache.' ) ], 'What was done: ' . $html );
    expect_same( false, str_contains( $html, 'never imported' ), 'Nothing was missing' );
    expect_same( [ '', [] ], [ shown(), $GLOBALS['transients'] ], 'Only once' );
    // 第一個打開的後台頁面不是會顯示提示的畫面：說明等著，最多一天。
    $maintained( null, $new + [ 'screen' => 'edit-post' ] );
    expect_same( [ '', 86400 ], [ shown(), $GLOBALS['lives']['ys_cache_started'] ], 'The cache starts on another screen' );
    $GLOBALS['screen'] = 'dashboard';
    expect_same( [ true, '' ], [ str_contains( shown(), 'YS CACHE turned on its HTML cache.' ), shown() ], 'and the dashboard says so, once' );
    $maintained( null, $new + [ 'screen' => 'edit-post' ] );
    $GLOBALS['settings']['enabled'] = false;
    $GLOBALS['screen'] = 'dashboard';
    expect_same( [ '', [] ], [ shown(), $GLOBALS['transients'] ], 'Not after somebody turned it off again' );
    expect_same( [ false, [ 'enable' ], [] ], [ ...$maintained( null, $new + [ 'can_enable' => false ] ), $GLOBALS['transients'] ], 'Nothing is announced when it cannot start' );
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
    // 已經不在用的外掛的檔案，看不出有沒有人改過：說明為什麼沒有自動刪除。和原廠相同、只是剛寫好的不說這一句。
    $changed = 'YS CACHE cannot tell whether Breeze wrote this file or somebody changed it, so it does not delete it on its own. Look at it before you delete it.';
    foreach ( [ 'changed' => [ EDITED, 3600, true ], 'just written' => [ LEFT, 5, false ] ] as $name => [ $code, $age, $said ] ) {
        site( $code );
        touch( FILE, time() - $age );
        Takeover::maintain();
        $html = shown();
        expect_same( [ true, true, $said, true ], [ is_file( FILE ), str_contains( $html, 'Breeze is no longer active but left wp-content/advanced-cache.php behind.' ), str_contains( $html, $changed ), str_contains( $html, 'Delete the file and use YS CACHE' ) ],
            'The administrator decides about a file that was left behind: ' . $name . "\n" . $html );
    }
    site( OWN );
    $html = shown();
    expect_same( [ true, false ], [ str_contains( $html, 'YS CACHE could not find out which plugin wrote' ), str_contains( $html, 'cannot tell whether' ) ], 'A file nobody knows has one explanation' );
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
    site( OWN, [ 'active' => [ 'ys-cache/ys-cache.php' ], 'stored_active' => serialize( [ 'ys-cache/ys-cache.php', 'wp-fastest-cache/wpFastestCache.php' ] ) ] );
    [ $done, , $data ] = $pressed();
    expect_same( [ true, [], true, [] ], [ $done, $GLOBALS['log'], str_contains( $data['message'], 'wp-fastest-cache caches the pages.' ), $GLOBALS['filters'] ], 'Also when it is only hidden from this administrator' );
    // 匯入先前沒有成功、那個外掛還裝著：只刪檔案，接著提出匯入，不能少了它的排除規則就開始。按下之前就說明。
    foreach ( [ 'error', 'restored' ] as $before ) {
        foreach ( [ 'never started' => $new, 'was on' => $resume ] as $name => $state ) {
            foreach ( [ OWN, EDITED, ROCKET . "// own\n" ] as $code ) {
                site( $code, $state + [ 'installed_source' => 'wp-rocket/wp-rocket.php', 'last' => [ 'state' => $before, 'message' => 'x' ] ] );
                $html = shown();
                expect_same( [ true, true, false ], [ str_contains( $html, 'The settings of WP Rocket were not imported yet. After you delete the file, YS CACHE offers to import them.' ), str_contains( $html, '>Delete the file</button>' ), str_contains( $html, 'and use YS CACHE' ) ],
                    'Said before the click: ' . $before . ', ' . $name . "\n" . $html );
                [ $done, , $data ] = $pressed();
                expect_same( [ true, false, [], '/wp-admin/admin.php?page=ys-cache', true ], [ $done, is_file( FILE ), $GLOBALS['log'], $data['next'], str_starts_with( $data['message'], 'The file was deleted. YS CACHE will not start on its own, because the settings of WP Rocket were not imported. Import them, or' ) ],
                    'The import comes first: ' . $before . ', ' . $name . ': ' . $data['message'] );
                site( null, $state + [ 'installed_source' => 'wp-rocket/wp-rocket.php', 'last' => [ 'state' => $before, 'message' => 'x' ] ] );
                expect_same( true, str_contains( shown(), 'WP Rocket is no longer active, but its settings were not imported.' ), 'The next screen offers it' );
            }
        }
    }
    // 裝著兩個可以匯入的，失敗的那一個已經刪除：不提出另一個很久沒用的設定，照沒有得匯入的處理。另一個啟用中的不一樣，它的規則是現在的。
    $failed = static fn ( string $plugin, array $state = [] ): array => $state + $new + [ 'installed_source' => 'flying-press/flying-press.php', 'last' => [ 'state' => 'error', 'message' => 'x', 'plugin' => $plugin ] ];
    foreach ( [ 'it is gone' => [ $failed( 'wp-rocket/wp-rocket.php' ), false ], 'it is there' => [ $failed( 'flying-press/flying-press.php' ), true ], 'written by beta.24' => [ $failed( '' ), true ],
        'the other one is active' => [ $failed( 'wp-rocket/wp-rocket.php', [ 'source' => 'flying-press/flying-press.php', 'active' => [ 'flying-press/flying-press.php' ] ] ), true ] ] as $name => [ $state, $waits ] ) {
        site( OWN, $state );
        expect_same( $waits, Takeover::undecided( (array) $GLOBALS['settings'] ), 'The plugin whose import failed: ' . $name );
    }
    site( OWN, $failed( 'wp-rocket/wp-rocket.php' ) );
    $html = shown();
    expect_same( [ false, true, true ], [ str_contains( $html, 'were not imported yet' ), str_contains( $html, 'were never imported' ), str_contains( $html, 'Delete the file and use YS CACHE' ) ], 'The plugin whose import failed is gone' );
    // WP Rocket 還在運作時刪完接著匯入；加過排除規則、外掛已經刪除的直接開始：按鈕照原來的說法。
    foreach ( [ 'WP Rocket is active' => $new + [ 'source' => 'wp-rocket/wp-rocket.php', 'installed_source' => 'wp-rocket/wp-rocket.php' ], 'exclusions added' => [ 'settings' => [ 'enabled' => false, 'resume' => 'saved' ], 'installed_source' => 'wp-rocket/wp-rocket.php' ],
        'WP Rocket was deleted' => $new ] as $name => $state ) {
        site( OWN, $state + [ 'last' => [ 'state' => 'error', 'message' => 'x' ] ] );
        $html = shown();
        expect_same( [ false, true, $name === 'WP Rocket was deleted' ], [ str_contains( $html, 'were not imported yet' ), str_contains( $html, 'Delete the file and use YS CACHE' ), str_contains( $html, 'were never imported' ) ], 'The button starts the cache: ' . $name );
    }
    // 不再有得匯入，或在設定頁關掉的：按下的人決定開始，按下之前與之後都說明少了什麼。設定頁接著載入，那裡再說一次。
    foreach ( [ 'error' => true, 'restored' => true, 'success' => false, 'idle' => false ] as $before => $said ) {
        foreach ( [ 'nothing to import' => [ $new + [ 'installed_source' => '' ], $said ], 'exclusions added' => [ [ 'settings' => [ 'enabled' => false, 'resume' => 'saved' ] ], false ], 'already on' => [ [], false ],
            'off' => [ [ 'settings' => [ 'enabled' => false ], 'screen' => 'toplevel_page_ys-cache' ], $said ] ] as $name => [ $state, $expected ] ) {
            site( OWN, $state + [ 'installed_source' => 'wp-rocket/wp-rocket.php', 'last' => [ 'state' => $before, 'message' => 'x' ] ] );
            ob_start();
            Takeover::settingsNotice();
            expect_same( $expected, str_contains( (string) ob_get_clean(), 'were never imported' ), 'Said before the click: ' . $before . ', ' . $name );
            [ $done, , $data ] = $pressed();
            expect_same( [ true, [ 'enable', 'wp-config' ], $expected, $expected ? 'unimported' : null ], [ $done, $GLOBALS['log'], str_contains( $data['message'], 'never imported' ), $GLOBALS['transients']['ys_cache_started'] ?? null ], 'After an earlier import: ' . $before . ', ' . $name );
        }
    }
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
    $starts = 'YS CACHE takes over on its own once that plugin is deactivated.';
    $breeze = [ 'active' => [ 'ys-cache/ys-cache.php', 'breeze/breeze.php' ], 'blocking' => 'breeze' ];
    foreach ( [ 'on' => [], 'first install' => $new, 'on before a deactivation' => $resume ] as $name => $state ) {
        site( LEFT, $state + $breeze );
        $html = shown();
        foreach ( [ '<p>breeze caches the pages.</p><p>' . $starts, 'href="/wp-admin/plugins.php?action=deactivate&amp;plugin=breeze%2Fbreeze.php&amp;_wpnonce=nonce-deactivate-plugin_breeze/breeze.php"', '>Deactivate Breeze and use YS CACHE</a>', 'The settings of the other plugin are not imported: first add the pages it keeps out of the cache to the exclusions in the YS CACHE settings.' ] as $part ) {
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
        'no permission for this plugin'   => [ $breeze + [ 'may_deactivate' => false ], '<p>breeze caches the pages.</p><p>' . $starts . ' The settings', false ],
        'LiteSpeed Cache can work with it' => [ [ 'active' => [ 'litespeed-cache/litespeed-cache.php' ], 'blocking' => 'litespeed-cache' ], '<p>litespeed-cache caches the pages.</p><p>' . $starts
            . ' The settings of the other plugin are not imported: first add the pages it keeps out of the cache to the exclusions in the YS CACHE settings. On a LiteSpeed server you can also keep it: YS CACHE can use its server cache.</p><p><a href="/wp-admin/admin.php?page=ys-cache">', true ],
        // 主機商裝的外掛：關掉它的快取就好，不必停用。
        'a hosting plugin'                => [ [ 'active' => [ 'sg-cachepress/sg-cachepress.php' ], 'blocking' => 'sg-cachepress' ], '<p>sg-cachepress caches the pages.</p><p>YS CACHE takes over on its own once the other page cache is off.</p></div>', false ],
    ];
    foreach ( $explained as $name => [ $state, $part, $link ] ) {
        site( null, $state );
        $html = shown();
        expect_same( [ true, $link, false ], [ str_contains( $html, $part ), str_contains( $html, '<a ' ), str_contains( $html, 'action=deactivate' ) ], 'Explained without a button: ' . $name . "\n" . $html );
    }
    // 設定頁上不必再連到設定頁。
    site( null, [ 'screen' => 'toplevel_page_ys-cache' ] + $explained['LiteSpeed Cache can work with it'][0] );
    ob_start();
    Takeover::settingsNotice();
    expect_same( [ true, false ], [ str_contains( $html = (string) ob_get_clean(), 'use its server cache' ), str_contains( $html, '<a ' ) ], 'No link to the screen itself' );
    // 不在快取外掛名單裡，但檔案是它寫的：指名是誰，而不是「另一個外掛」。
    site( LEFT, [ 'active' => [ 'breeze/breeze.php' ] ] );
    $html = shown();
    expect_same( [ true, true, false ], [ str_contains( $html, 'wp-content/advanced-cache.php belongs to Breeze, which is active.' ), str_contains( $html, 'once the other page cache is off.' ), str_contains( $html, '<a ' ) ], 'The owner of the file: ' . $html );
    site( null, [ 'blocking' => 'advanced-cache.php' ] );
    expect_same( '', shown(), 'A file that cannot be read or is a symbolic link has the general explanation' );

    // 設定頁：等著接手時開關是開的（存檔會送出畫面上的每一項，顯示成關閉的話，存別的設定就不再等了），存檔之後的說明也一樣。
    $template = (string) file_get_contents( dirname( __DIR__ ) . '/templates/admin/settings.php' );
    $script = (string) file_get_contents( dirname( __DIR__ ) . '/assets/js/ys-cache-admin.js' );
    expect_same( [ true, true, true, true ], [ str_contains( $template, "\$waiting = '' !== \$blocking && \\YangSheep\\Cache\\Admin\\YSCacheTakeover::waiting( \$settings );" ),
        str_contains( $template, "<input name=\"enabled\" type=\"checkbox\" role=\"switch\" <?php checked( ! empty( \$settings['enabled'] ) || \$waiting ); ?>>" ),
        str_contains( $template, 'data-waiting="' ), str_contains( $script, "data.local_enabled ? 'local' : data.waiting ? 'waiting' : 'disabled'" ) ], 'The settings page while YS CACHE waits' );
    expect_same( [ true, true ], [ str_contains( $template, '\YangSheep\Cache\Admin\YSCacheTakeover::next( $blocking, $settings )' ), str_contains( $script, 'if (data.waiting) owner.dataset.waiting = data.waiting_text;' ) ],
        'It says what happens next, also after saving changed that' );
    expect_same( [ 'YS CACHE takes over on its own once that plugin is deactivated.', 'YS CACHE takes over on its own once the other page cache is off.' ], [ Takeover::starts( 'wp-rocket' ), Takeover::starts( 'advanced-cache.php' ) ],
        'What the settings page says' );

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
