<?php
// wp-content/advanced-cache.php 是誰的（YSCacheDropin）：
// - 已知快取外掛留下、外掛已經停用或刪除的檔案（leftover），和原廠的完全相同才自動刪除：改過的可能是網站自己還在用的。外掛還在用（active）、
//   認不得的（unknown）、YS CACHE 自己的、符號連結都不自動刪。
// - 剛寫的檔案也不自動刪：外掛啟用時先寫檔案，之後才進啟用清單。
// - 啟用中的外掛以資料夾、外掛標頭的名稱，或檔案內容裡的路徑認出來：資料夾改過名稱、放在 mu-plugins 也算還在用。
// - 除錯工具只在這位管理員的請求裡藏起來的外掛、不在啟用清單但由 mu-plugins 載入的外掛，也都還在用。
// - 網站管理員按下刪除時，檔案要和他看到的是同一份；刪不掉時改成清空。

namespace YangSheep\Cache {
    /** 測試替身：刪不掉（資料夾不能寫入）。 */
    function unlink( string $path ): bool {
        return empty( $GLOBALS['unlink_fails'] ) && \unlink( $path );
    }

    /** 測試替身：符號連結（這台機器不一定能建立真的）。 */
    function is_link( string $path ): bool {
        return ! empty( $GLOBALS['linked'] ) || \is_link( $path );
    }

    function opcache_invalidate( string $path, bool $force = false ): bool {
        $GLOBALS['invalidated'][] = [ basename( $path ), $force ];
        return true;
    }
}

namespace {
    use YangSheep\Cache\YSCacheDropin as Dropin;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    define( 'ABSPATH', sys_get_temp_dir() . '/ys-cache-dropin-' . bin2hex( random_bytes( 6 ) ) . '/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    define( 'WPMU_PLUGIN_DIR', WP_CONTENT_DIR . '/mu-plugins' );
    define( 'WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins' );
    define( 'DAY_IN_SECONDS', 86400 );
    const FILE = WP_CONTENT_DIR . '/advanced-cache.php';
    mkdir( ABSPATH . 'wp-admin/includes', 0700, true );
    mkdir( WPMU_PLUGIN_DIR, 0700, true );
    foreach ( [ 'hyper-cache/plugin.php', 'surge/surge.php', 'surge/include/serve.php' ] as $name ) {
        is_dir( dirname( WP_PLUGIN_DIR . '/' . $name ) ) || mkdir( dirname( WP_PLUGIN_DIR . '/' . $name ), 0700, true );
        touch( WP_PLUGIN_DIR . '/' . $name );
    }
    /** 外掛的主程式：有外掛標頭。 */
    const MAIN = "<?php\n/**\n * Plugin Name: A page cache\n */\n";
    file_put_contents( WP_PLUGIN_DIR . '/surge/surge.php', MAIN );
    touch( ABSPATH . 'wp-admin/includes/plugin.php' );
    register_shutdown_function( static function (): void {
        is_file( FILE ) && unlink( FILE );
        is_dir( WPMU_PLUGIN_DIR . '/breeze' ) && rmdir( WPMU_PLUGIN_DIR . '/breeze' );
        foreach ( [ WPMU_PLUGIN_DIR . '/company/speedycache/speedycache.php', WPMU_PLUGIN_DIR . '/company/vendor/psr/simple-cache/src/CacheInterface.php', WPMU_PLUGIN_DIR . '/company/integrations/wp-rocket/compat.php',
            ABSPATH . 'company/flying-press/flying-press.php', ABSPATH . 'company/cache-enabler/constants.php' ] as $file ) {
            is_file( $file ) && unlink( $file );
        }
        foreach ( [ WPMU_PLUGIN_DIR . '/company/speedycache', ...array_map( static fn ( string $folder ): string => WPMU_PLUGIN_DIR . '/company/' . $folder, [ 'vendor/psr/simple-cache/src', 'vendor/psr/simple-cache', 'vendor/psr', 'vendor',
            'integrations/wp-rocket', 'integrations' ] ), WPMU_PLUGIN_DIR . '/company', ABSPATH . 'company/flying-press', ABSPATH . 'company/cache-enabler', ABSPATH . 'company/wp-rocket', ABSPATH . 'company',
            WP_PLUGIN_DIR . '/wp-rocket', WP_CONTENT_DIR . '/cache/wp-rocket', WP_CONTENT_DIR . '/cache' ] as $folder ) {
            is_dir( $folder ) && rmdir( $folder );
        }
        rmdir( WPMU_PLUGIN_DIR );
        foreach ( [ 'hyper-cache/plugin.php', 'surge/include/serve.php', 'surge/surge.php' ] as $name ) {
            unlink( WP_PLUGIN_DIR . '/' . $name );
            rmdir( dirname( WP_PLUGIN_DIR . '/' . $name ) );
        }
        rmdir( WP_PLUGIN_DIR );
        rmdir( WP_CONTENT_DIR );
        unlink( ABSPATH . 'wp-admin/includes/plugin.php' );
        rmdir( ABSPATH . 'wp-admin/includes' );
        rmdir( ABSPATH . 'wp-admin' );
        rmdir( ABSPATH );
    } );

    function get_option( string $name, $default = false ) {
        return $name === 'active_plugins' ? $GLOBALS['active'] : $default;
    }

    function is_multisite(): bool {
        return $GLOBALS['multisite'] ?? false;
    }

    function get_site_option( string $name, $default = false ) {
        return $name === 'active_sitewide_plugins' ? $GLOBALS['network'] ?? [] : $default;
    }

    /** 存在資料庫裡的啟用清單，不經過篩選器；平常與 get_option() 相同。 */
    function wp_load_alloptions(): array {
        return [ 'active_plugins' => $GLOBALS['stored_active'] ?? serialize( $GLOBALS['active'] ) ];
    }

    function maybe_unserialize( $value ) {
        return is_string( $value ) && str_starts_with( $value, 'a:' ) ? unserialize( $value ) : $value;
    }

    function get_plugins(): array {
        $GLOBALS['scans']++;
        if ( isset( $GLOBALS['during_scan'] ) ) {
            file_put_contents( FILE, $GLOBALS['during_scan'] );
        }
        return $GLOBALS['installed'];
    }

    function get_mu_plugins(): array {
        return $GLOBALS['must_use'] ?? [];
    }

    function set_transient( string $name, $value, int $time ): bool {
        $GLOBALS['transients'][ $name ] = $value;
        return true;
    }

    function wp_check_invalid_utf8( string $text, bool $strip = false ): string {
        return mb_check_encoding( $text, 'UTF-8' ) ? $text : ( $strip ? mb_convert_encoding( $text, 'UTF-8', 'UTF-8' ) : '' );
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
        }
    }

    function site( ?string $code, array $active = [], array $names = [] ): void {
        clearstatcache();
        is_file( FILE ) && unlink( FILE );
        if ( $code !== null ) {
            file_put_contents( FILE, $code );
            touch( FILE, time() - 3600 );
            clearstatcache();
        }
        $GLOBALS['active'] = array_merge( [ 'ys-cache/ys-cache.php' ], $active );
        $GLOBALS['installed'] = [ 'ys-cache/ys-cache.php' => [ 'Name' => 'YS CACHE' ] ];
        foreach ( $active as $i => $file ) {
            $GLOBALS['installed'][ $file ] = [ 'Name' => $names[ $i ] ?? 'Some plugin' ];
        }
        $GLOBALS['must_use'] = $GLOBALS['transients'] = $GLOBALS['invalidated'] = [];
        $GLOBALS['unlink_fails'] = $GLOBALS['linked'] = $GLOBALS['multisite'] = false;
        $GLOBALS['stored_active'] = $GLOBALS['during_scan'] = null;
        $GLOBALS['scans'] = 0;
    }

    require dirname( __DIR__ ) . '/src/YSCacheEarly.php';
    // 原廠檔案的清單加上測試用的幾份：WP Rocket、FlyingPress、Cache Enabler 寫檔時填進路徑與設定，這裡是填之前的樣子。
    const TEMPLATES = [
        'WP Rocket'     => "<?php\nuse WP_Rocket\\Buffer\\Cache;\ndefine( 'WP_ROCKET_ADVANCED_CACHE', true );\n\$rocket_path = '/wp-rocket/';\n\$rocket_config_path = '/wp-rocket-config/';\n\$rocket_cache_path = '/wp-rocket/';\nif ( version_compare( phpversion(), '', '<' ) ) {\n\treturn;\n}\ninclude_once '/wp-rocket/inc/detect.php';\n",
        'FlyingPress'   => "<?php\n// FlyingPress\n\n\$config = CONFIG_TO_REPLACE;\n\nif (!headers_sent()) {\n  header('x-flying-press-cache: MISS');\n}\n",
        'Cache Enabler' => "<?php\n/**\n * The advanced-cache.php drop-in file for Cache Enabler.\n */\n\$cache_enabler_constants_file = '/constants.php';\nrequire \$cache_enabler_constants_file;\n",
    ];
    ( require __DIR__ . '/fixtures/dropin-class.php' )( TEMPLATES );

    // Surge 1.2.2 的 advanced-cache.php（GPL），原樣複製到 wp-content。
    const SURGE = "<?php\n/**\n * Surge advanced-cache.php dropin\n *\n * @package Surge\n */\n\nnamespace Surge;\n\n\$filename = WP_CONTENT_DIR . '/plugins/surge/include/serve.php';\nif ( defined( 'WP_PLUGIN_DIR' ) ) {\n\t\$filename = WP_PLUGIN_DIR . '/surge/include/serve.php';\n}\n\ninclude_once( \$filename );\n";

    // 各外掛寫出來的檔案開頭（公開版的原始碼），外掛的資料夾與名稱。
    $files = [
        'WP Rocket'          => [ "<?php\n\nuse WP_Rocket\\Buffer\\Cache;\n\ndefined( 'ABSPATH' ) || exit;\n\ndefine( 'WP_ROCKET_ADVANCED_CACHE', true );\n", 'wp-rocket/wp-rocket.php' ],
        'FlyingPress'        => [ "<?php\n// FlyingPress\n\nif (!headers_sent()) {\n  header('x-flying-press-cache: HIT');\n}\n", 'flying-press/flying-press.php' ],
        'WP Super Cache'     => [ "<?php\n# WP SUPER CACHE 1.2\nfunction wpcache_broken_message() {\n}\nif ( ! @include WPCACHEHOME . 'wp-cache-phase1.php' ) {\n}\n", 'wp-super-cache/wp-cache.php' ],
        'W3 Total Cache'     => [ "<?php\n/**\n * W3 Total Cache advanced cache module\n */\nif ( ! defined( 'W3TC_DIR' ) ) {\n}\n", 'w3-total-cache/w3-total-cache.php' ],
        'Cache Enabler'      => [ "<?php\n/**\n * The advanced-cache.php drop-in file for Cache Enabler.\n */\n", 'cache-enabler/cache-enabler.php' ],
        'Breeze'             => [ "<?php\ndefined( 'ABSPATH' ) || exit;\ndefine( 'BREEZE_ADVANCED_CACHE', true );\n", 'breeze/breeze.php' ],
        'WP-Optimize'        => [ "<?php\n\nif (!defined('ABSPATH')) die('No direct access allowed');\n\n// WP-Optimize advanced-cache.php (written by version: 4.2.4)\n", 'wp-optimize/wp-optimize.php' ],
        'Hummingbird'        => [ "<?php\ndefine( 'WPHB_ADVANCED_CACHE', true );\n", 'hummingbird-performance/wp-hummingbird.php' ],
        'NitroPack'          => [ "<?php\ndefine( 'NITROPACK_ADVANCED_CACHE', true );\n", 'nitropack/main.php' ],
        'SpeedyCache'        => [ "<?php\nspeedycache_ac_serve_cache();\n", 'speedycache/speedycache.php' ],
        'Surge'              => [ "<?php\nnamespace Surge;\ninclude_once( WP_CONTENT_DIR . '/plugins/surge/include/serve.php' );\n", 'surge/surge.php' ],
        'Super Page Cache'   => [ "<?php\ndefine( 'SWCFPC_ADVANCED_CACHE', true );\n", 'wp-cloudflare-page-cache/wp-cloudflare-super-page-cache.php' ],
        'Jetpack Boost'      => [ "<?php\n// Boost Cache Plugin 0.1.0\n", 'jetpack-boost/jetpack-boost.php' ],
        'Powered Cache'      => [ "<?php\ndefined( 'ABSPATH' ) || exit;\ndefine( 'POWERED_CACHE_PAGE_CACHING', true );\n", 'powered-cache/powered-cache.php' ],
        'Simple Cache'       => [ "<?php\ndefined( 'ABSPATH' ) || exit;\ndefine( 'SC_ADVANCED_CACHE', true );\n", 'simple-cache/simple-cache.php' ],
        'Hyper Cache'        => [ "<?php\n\nglobal \$hyper_cache_stop;\n\n\$hyper_cache_stop = false;\n", 'hyper-cache/plugin.php' ],
        'Seraphinite Accelerator' => [ "<?php\n/* seraphinite-accelerator */\n", 'seraphinite-accelerator/plugin_root.php' ],
        'Speed Optimizer'    => [ "<?php\nuse SiteGround_Optimizer\\File_Cacher\\Cache;\n", 'sg-cachepress/sg-cachepress.php' ],
        'Comet Cache'        => [ "<?php\nnamespace WebSharks\\CometCache;\nif (!defined('COMET_CACHE_AC_FILE_VERSION')) {\n}\n", 'comet-cache/comet-cache.php' ],
    ];
    foreach ( $files as $label => [ $code, $plugin ] ) {
        site( $code );
        $found = Dropin::inspect();
        expect_same( [ 'leftover', $label ], [ $found['status'], $found['plugin'] ], 'Left behind by a plugin that is not active: ' . $label );
        site( $code, [ $plugin ], [ $label ] );
        $found = Dropin::inspect();
        expect_same( [ 'active', $label, 0 ], [ $found['status'], $found['plugin'], $GLOBALS['scans'] ], 'In use by an active plugin, found without reading the plugin folder: ' . $label );
        expect_same( false, Dropin::clearLeftover(), 'and not touched' );
        // 外掛標頭的名稱改過（白牌）：以資料夾認出來。
        site( $code, [ $plugin ], [ 'Company speed' ] );
        expect_same( 'active', Dropin::inspect()['status'], 'A renamed plugin: ' . $label );
        // 資料夾改過名稱：以外掛標頭的名稱認出來。
        site( $code, [ 'renamed-folder/main.php' ], [ $label . ' Pro' ] );
        expect_same( 'active', Dropin::inspect()['status'], 'A renamed plugin folder: ' . $label );
        // 有那個外掛的標記，內容卻不是原廠的：留給網站管理員決定。
        site( $code );
        expect_same( [ false, false, $code, [] ], [ $found['original'], Dropin::clearLeftover(), file_get_contents( FILE ), $GLOBALS['transients'] ], 'Not the file that the plugin wrote: ' . $label );
        expect_same( [ 'removed', false ], [ Dropin::remove( hash( 'sha256', $code ) ), is_file( FILE ) ], 'The administrator can delete it: ' . $label );
    }

    // 和原廠完全相同：自動刪除，並記下是誰留下的（後台說明一次）。FTP 換過的換行字元也算相同。
    foreach ( [ SURGE, str_replace( "\n", "\r\n", SURGE ) ] as $code ) {
        site( $code );
        expect_same( [ [ 'leftover', 'Surge', true ], true ], [ array_values( array_intersect_key( Dropin::inspect(), [ 'status' => 1, 'plugin' => 1, 'original' => 1 ] ) ), Dropin::clearLeftover() ], 'The original file is deleted' );
        expect_same( [ false, [ Dropin::REMOVED => 'Surge' ], [ [ 'advanced-cache.php', true ] ] ], [ is_file( FILE ), $GLOBALS['transients'], $GLOBALS['invalidated'] ], 'The file is gone and the screen can say so' );
    }
    // 改過任何地方就不是：可能是網站自己接手維護、還在用的。
    foreach ( [ 'Code added at the end' => SURGE . "include '/srv/own-cache.php';\n", 'Code added at the start' => str_replace( "<?php\n", "<?php\nif ( isset( \$_COOKIE['vip'] ) ) { return; }\n", SURGE ),
        'Another path' => str_replace( "WP_PLUGIN_DIR . '/surge/", "'/srv/kept/surge/", SURGE ), 'A line removed' => str_replace( "namespace Surge;\n", "namespace Surge;\nreturn;\n", SURGE ), 'Cut off' => substr( SURGE, 0, -5 ) ] as $why => $code ) {
        site( $code );
        expect_same( [ 'leftover', false, false, $code ], [ Dropin::inspect()['status'], Dropin::inspect()['original'], Dropin::clearLeftover(), file_get_contents( FILE ) ], 'A customized file is kept: ' . $why );
    }
    // 剛寫的檔案：外掛正在啟用時，檔案寫好了、啟用清單裡還沒有它。時間在未來的也看不出來。
    foreach ( [ 5 => false, 599 => false, -86400 => false, 601 => true ] as $age => $cleared ) {
        site( SURGE );
        touch( FILE, time() - $age );
        clearstatcache();
        expect_same( [ true, $cleared, ! $cleared ], [ Dropin::inspect()['original'], Dropin::clearLeftover(), is_file( FILE ) ], 'Written ' . $age . ' seconds ago' );
    }
    // 讀取外掛資料夾的時候，別的程序換上另一個檔案：看過的是舊的那一份，新的不刪。
    site( SURGE );
    $GLOBALS['during_scan'] = $files['Breeze'][0];
    expect_same( [ false, $files['Breeze'][0], [] ], [ Dropin::clearLeftover(), file_get_contents( FILE ), $GLOBALS['transients'] ], 'A file that was replaced while YS CACHE looked at it' );

    // WP Rocket、Cache Enabler 填進檔案的路徑每個網站不同，路徑以外要相同。
    $rocket = static fn ( string $path, string $config, string $cache, string $php = '7.3' ): string => str_replace( [ "\$rocket_path = '/wp-rocket/'", "\$rocket_config_path = '/wp-rocket-config/'", "\$rocket_cache_path = '/wp-rocket/'", "phpversion(), ''", "include_once '/wp-rocket/" ],
        [ "\$rocket_path = '$path'", "\$rocket_config_path = '$config'", "\$rocket_cache_path = '$cache'", "phpversion(), '$php'", "include_once '$path" ], TEMPLATES['WP Rocket'] );
    $written = $rocket( '/home/a/public_html/wp-content/plugins/wp-rocket/', '/home/a/public_html/wp-content/wp-rocket-config/', '/home/a/public_html/wp-content/cache/wp-rocket/' );
    $enabler = str_replace( "'/constants.php'", "'/home/a/public_html/wp-content/plugins/cache-enabler/constants.php'", TEMPLATES['Cache Enabler'] );
    foreach ( [ [ $written, true ], [ $rocket( 'C:\\site\\plugins\\wp-rocket/', 'C:\\site/wp-rocket-config/', 'C:\\site/cache/wp-rocket/', '5.6' ), true ], [ $written . "// kept by the shop\n", false ],
        [ $rocket( '/srv/own-cache/', '/home/a/wp-content/wp-rocket-config/', '/home/a/wp-content/cache/wp-rocket/' ), false ], [ str_replace( "<?php\n", "<?php\ninclude '/srv/wp-rocket/own.php';\n", $written ), false ],
        [ str_replace( "'7.3'", 'PHP_VERSION', $written ), false ], [ $enabler, true ], [ str_replace( "'/constants.php'", "'C:\\site\\wp-content\\plugins\\cache-enabler\\constants.php'", TEMPLATES['Cache Enabler'] ), true ],
        [ str_replace( 'cache-enabler', 'own-cache', $enabler ), false ], [ str_replace( 'constants.php', 'own.php', $enabler ), false ], [ $enabler . "require '/srv/constants.php';\n", false ] ] as $n => [ $code, $original ] ) {
        site( $code );
        expect_same( [ 'leftover', $original, $original ], [ Dropin::inspect()['status'], Dropin::inspect()['original'], Dropin::clearLeftover() ], 'Paths that the plugin filled in, ' . $n );
    }
    // 路徑指著另一個還在的資料夾：有人改成載入自己的程式，或外掛裝在別的地方，還在用。指著已經不在的（搬過家）、外掛自己的資料夾，
    // 或還留著的快取資料夾，都不算。
    foreach ( [ ABSPATH . 'company/cache-enabler', ABSPATH . 'company/wp-rocket', WP_PLUGIN_DIR . '/wp-rocket', WP_CONTENT_DIR . '/cache/wp-rocket' ] as $folder ) {
        mkdir( $folder, 0700, true );
    }
    touch( ABSPATH . 'company/cache-enabler/constants.php' );
    $path = static fn ( string $plugins, string $cache = '/home/a/wp-content/cache/wp-rocket/' ): string => $rocket( $plugins, '/home/a/wp-content/wp-rocket-config/', $cache );
    foreach ( [
        'The folder of the plugin'      => [ $path( WP_PLUGIN_DIR . '/wp-rocket/' ), true ],
        'Its cache folder is still there' => [ $path( WP_PLUGIN_DIR . '/wp-rocket/', WP_CONTENT_DIR . '/cache/wp-rocket/' ), true ],
        'A folder that is gone'         => [ $path( '/home/a/wp-content/plugins/wp-rocket/' ), true ],
        'A path that nothing can load'  => [ str_replace( '/home/a/wp-content/plugins/', "/home/a\0/wp-content/plugins/", $path( '/home/a/wp-content/plugins/wp-rocket/' ) ), true ],
        'Another folder'                => [ $path( ABSPATH . 'company/wp-rocket/' ), false ],
        'Another folder in one line'    => [ str_replace( "include_once '/home/a/wp-content/plugins/", "include_once '" . ABSPATH . 'company/', $path( '/home/a/wp-content/plugins/wp-rocket/' ) ), false ],
        'Cache Enabler, another folder' => [ str_replace( '/home/a/public_html/wp-content/plugins', ABSPATH . 'company', $enabler ), false ],
    ] as $why => [ $code, $original ] ) {
        site( $code );
        expect_same( [ 'leftover', $original, $original ], [ Dropin::inspect()['status'], Dropin::inspect()['original'], Dropin::clearLeftover() ], 'Where the paths point: ' . $why );
    }
    // FlyingPress 以 var_export() 把設定寫進檔案：設定不同不算改過，裡面有程式就算。
    $press = static fn ( string $config ): string => str_replace( 'CONFIG_TO_REPLACE', $config, TEMPLATES['FlyingPress'] );
    $options = [ 'cache_logged_in' => false, 'cache_mobile' => true, 'cdn' => null, 'lifetime' => -12, 'ratio' => 0.5, 'small' => 1.0E-10, 'cache_bypass_urls' => [ '/a', "it's \\", '中文' ], 'cache_include_cookies' => [], 'nested' => [ [ 'x' => [ 1 ] ] ],
        'css' => "a {\n  color: red;\n}\n);\nevil();\n", 'nul' => "a\0b", 5 => 'five' ];
    foreach ( [ 'Usual settings' => [ var_export( $options, true ), true ], 'No settings' => [ var_export( [], true ), true ], 'Very long settings' => [ var_export( [ 'urls' => array_fill( 0, 4000, '/a/long/address/' ), 'css' => str_repeat( "a { color: 'red'; }\n", 4000 ) ], true ), true ],
        'A call in the settings' => [ "array (\n  'a' => evil(),\n)", false ], 'Code after the settings' => [ "array (\n  'a' => true,\n);\nevil(\n)", false ], 'Code between the settings' => [ "array (\n  'a' => true,\n);\nevil();\n\$b = array (\n)", false ],
        'A constant' => [ "array (\n  'a' => OWN,\n)", false ], 'A joined text' => [ "array (\n  'a' => 'b' . \$_GET['c'],\n)", false ], 'Not filled in' => [ 'CONFIG_TO_REPLACE ', false ] ] as $why => [ $config, $original ] ) {
        site( $press( $config ) );
        expect_same( [ 'leftover', 'FlyingPress', $original, $original ], [ Dropin::inspect()['status'], Dropin::inspect()['plugin'], Dropin::inspect()['original'], Dropin::clearLeftover() ], 'FlyingPress: ' . $why );
    }
    // 只讀開頭的 256 KB：後面還有什麼看不到，剛好讀到範本的結尾也不算。
    $filled = $press( var_export( [ 'css' => '' ], true ) );
    $large = $press( var_export( [ 'css' => str_repeat( 'a', 262144 - strlen( $filled ) ) ], true ) );
    foreach ( [ 'to the last byte' => [ $large, false ], 'and own code after that' => [ $large . "include '/srv/own-cache.php';\n", false ], 'one byte less' => [ str_replace( "'a", "'", $large ), true ] ] as $why => [ $code, $original ] ) {
        site( $code );
        expect_same( [ 'FlyingPress', $original, hash( 'sha256', $code ) ], [ Dropin::inspect()['plugin'], Dropin::inspect()['original'], Dropin::inspect()['hash'] ], 'A file that YS CACHE reads ' . $why );
    }
    // 清單裡的名稱都是認得出來的外掛，雜湊是 16 碼而且不重複。
    $originals = ( new ReflectionClassConstant( Dropin::class, 'ORIGINALS' ) )->getValue();
    $hashes = array_merge( ...array_values( $originals ) );
    expect_same( [ [], [], count( array_unique( $hashes ) ) ], [ array_diff_key( $originals, $files ), preg_grep( '/\A[0-9a-f]{16}\z/', $hashes, PREG_GREP_INVERT ), count( $hashes ) ], 'The list of original files' );

    [ $breeze ] = $files['Breeze'];
    // 內容像某個快取外掛的，但載入的是另一個啟用中外掛的程式（從它分出來的外掛）：是那個外掛在用。
    site( $breeze . "include WP_CONTENT_DIR . '/plugins/company-cache/cache.php';\n", [ 'company-cache/main.php' ] );
    expect_same( [ 'active', false, true ], [ Dropin::inspect()['status'], Dropin::clearLeftover(), is_file( FILE ) ], 'A fork that kept the mark of the original' );

    // 同一家的小外掛，名稱裡提到快取外掛，但不是它：檔案照樣是留下的。
    foreach ( [ 'Heartbeat Control by Breeze' => 'leftover', 'Breeze | Customize something' => 'leftover', 'Breezeway' => 'leftover', 'Breeze' => 'active', 'Breeze – WordPress Cache Plugin' => 'active', 'breeze (company edition)' => 'active' ] as $name => $status ) {
        site( $breeze, [ 'other/main.php' ], [ $name ] );
        expect_same( $status, Dropin::inspect()['status'], 'Active plugin with a similar name: ' . $name );
    }

    // 除錯工具只在這位管理員的請求裡把外掛藏起來：存下的啟用清單還有它，其他人的請求照樣載入。清單讀不出來時照看得到的判斷。
    site( $breeze );
    $GLOBALS['stored_active'] = serialize( [ 'ys-cache/ys-cache.php', 'breeze/breeze.php' ] );
    expect_same( [ 'active', false, true ], [ Dropin::inspect()['status'], Dropin::clearLeftover(), is_file( FILE ) ], 'A plugin that is hidden in this session only' );
    foreach ( [ 'a:1:{broken', '', serialize( [ [ 'x' ] ] ) ] as $stored ) {
        site( $breeze );
        $GLOBALS['stored_active'] = str_contains( $stored, 'broken' ) ? 'x' . $stored : $stored;
        expect_same( 'leftover', Dropin::inspect()['status'], 'A stored list that cannot be read: ' . $stored );
    }

    // mu-plugins 裡的快取外掛每個請求都會載入，不在啟用清單。
    site( $breeze );
    $GLOBALS['must_use'] = [ 'loader.php' => [ 'Name' => 'Breeze' ] ];
    expect_same( 'active', Dropin::inspect()['status'], 'A must-use plugin by name' );
    site( $breeze );
    mkdir( WPMU_PLUGIN_DIR . '/breeze' );
    expect_same( 'active', Dropin::inspect()['status'], 'A must-use plugin by folder' );
    rmdir( WPMU_PLUGIN_DIR . '/breeze' );
    site( $breeze );
    $GLOBALS['multisite'] = true;
    $GLOBALS['network'] = [ 'breeze/breeze.php' => 1 ];
    $GLOBALS['installed']['breeze/breeze.php'] = [ 'Name' => 'Breeze' ];
    expect_same( 'active', Dropin::inspect()['status'], 'A plugin that is active for the network' );
    site( SURGE );
    $GLOBALS['multisite'] = true;
    expect_same( [ 'leftover', false, true ], [ Dropin::inspect()['status'], Dropin::clearLeftover(), is_file( FILE ) ], 'Nothing is deleted on a multisite network' );

    // 認不得的檔案：內容以路徑提到啟用中的外掛資料夾時，是那個外掛的。
    $own = "<?php\n// company page cache\nrequire WP_CONTENT_DIR . '/plugins/company-cache/early.php';\n";
    site( $own, [ 'company-cache/company-cache.php' ], [ 'Company Cache' ] );
    $found = Dropin::inspect();
    expect_same( [ 'active', 'Company Cache' ], [ $found['status'], $found['plugin'] ], 'A file that loads an active plugin' );
    expect_same( [ 'kept', true ], [ Dropin::remove( $found['hash'] ), is_file( FILE ) ], 'It cannot be deleted from here' );
    site( $own, [ 'company/company.php', 'cache/cache.php' ] );
    expect_same( 'unknown', Dropin::inspect()['status'], 'Part of a folder name or a common word is not a path' );
    // 提到的是 YS CACHE 自己（例如別人包了一層）：不是任何外掛的，交給網站管理員決定。
    site( "<?php\nrequire '/srv/wp-content/plugins/ys-cache/x.php';\n" );
    expect_same( 'unknown', Dropin::inspect()['status'], 'YS CACHE itself does not count' );

    // 網站管理員看到的：大小、時間、開頭幾行。
    site( $own );
    touch( FILE, 1700000000 );
    clearstatcache();
    $found = Dropin::inspect();
    expect_same( [ 'status' => 'unknown', 'plugin' => '', 'size' => strlen( $own ), 'modified' => 1700000000, 'hash' => hash( 'sha256', $own ), 'lines' => trim( $own ), 'original' => false ], $found, 'What the administrator sees' );
    expect_same( [ false, true, [] ], [ Dropin::clearLeftover(), is_file( FILE ), $GLOBALS['transients'] ], 'An unknown file is never deleted on its own' );
    site( "<?php\n\n\n" . implode( "\n", array_map( static fn ( int $i ): string => str_repeat( (string) $i, 100 ), range( 0, 9 ) ) ) );
    expect_same( [ 600, 6 ], [ strlen( Dropin::inspect()['lines'] ), substr_count( Dropin::inspect()['lines'], "\n" ) ], 'Not more than 600 characters, without empty lines' );
    site( "<?php\n" . implode( "\n", range( 1, 30 ) ) );
    expect_same( "<?php\n" . implode( "\n", range( 1, 9 ) ), Dropin::inspect()['lines'], 'Not more than ten lines' );
    site( "<?php // \xA4\xA4" );
    expect_same( true, mb_check_encoding( Dropin::inspect()['lines'], 'UTF-8' ), 'Another encoding does not break the screen' );

    // 刪除：和網站管理員看到的是同一份才刪。
    site( $own );
    $hash = Dropin::inspect()['hash'];
    file_put_contents( FILE, $own . '// newer' );
    expect_same( [ 'changed', true ], [ Dropin::remove( $hash ), is_file( FILE ) ], 'A file that changed in the meantime is kept' );
    expect_same( [ 'changed', true ], [ Dropin::remove( '' ), is_file( FILE ) ], 'No hash' );
    expect_same( [ 'removed', false ], [ Dropin::remove( Dropin::inspect()['hash'] ), is_file( FILE ) ], 'The file that was shown' );
    expect_same( 'removed', Dropin::remove( $hash ), 'Somebody else deleted it already' );
    // 資料夾不能寫入、檔案可以：清空，WordPress 載入空檔案沒有作用。
    site( $own );
    $GLOBALS['unlink_fails'] = true;
    expect_same( [ 'removed', '' ], [ Dropin::remove( hash( 'sha256', $own ) ), file_get_contents( FILE ) ], 'A file that cannot be deleted is emptied' );
    clearstatcache();
    expect_same( 'empty', Dropin::inspect()['status'], 'An empty file belongs to nobody' );
    expect_same( [ [ 'advanced-cache.php', true ] ], $GLOBALS['invalidated'], 'OPcache drops the old code' );
    site( $own );
    chmod( FILE, 0444 );
    $GLOBALS['unlink_fails'] = true;
    clearstatcache();
    if ( ! is_writable( FILE ) ) {
        expect_same( [ 'readonly', $own ], [ Dropin::remove( hash( 'sha256', $own ) ), file_get_contents( FILE ) ], 'Neither works' );
        chmod( FILE, 0644 );
        site( SURGE );
        chmod( FILE, 0444 );
        $GLOBALS['unlink_fails'] = true;
        clearstatcache();
        expect_same( [ 'leftover', false, [] ], [ Dropin::inspect()['status'], Dropin::clearLeftover(), $GLOBALS['transients'] ], 'Nothing is announced when it is still there' );
    }
    chmod( FILE, 0644 );

    // 不是能刪的檔案。
    site( null );
    expect_same( [ 'none', 'removed' ], [ Dropin::inspect()['status'], Dropin::remove( 'x' ) ], 'No file' );
    site( '' );
    expect_same( [ 'empty', 'removed', true ], [ Dropin::inspect()['status'], Dropin::remove( 'x' ), is_file( FILE ) ], 'An empty file does nothing' );
    // 只有空白的檔案不是空的：其他地方看檔案大小，當成別人的檔案，所以照樣給網站管理員一個按鈕。
    site( "  \n" );
    expect_same( [ 'unknown', '', false, 'removed' ], [ Dropin::inspect()['status'], Dropin::inspect()['lines'], Dropin::clearLeftover(), Dropin::remove( hash_file( 'sha256', FILE ) ) ], 'Only spaces' );
    site( ( new ReflectionClassConstant( YangSheep\Cache\YSCacheEarly::class, 'MARK' ) )->getValue() . "\n" );
    expect_same( [ 'ours', 'kept', true ], [ Dropin::inspect()['status'], Dropin::remove( hash_file( 'sha256', FILE ) ), is_file( FILE ) ], 'The file of YS CACHE' );
    site( SURGE );
    $GLOBALS['linked'] = true;
    expect_same( [ 'link', false, 'kept', true ], [ Dropin::inspect()['status'], Dropin::clearLeftover(), Dropin::remove( hash_file( 'sha256', FILE ) ), is_file( FILE ) ], 'A symbolic link, for example from the hosting company' );
    site( null );
    mkdir( FILE );
    expect_same( [ 'unreadable', 'kept' ], [ Dropin::inspect()['status'], Dropin::remove( 'x' ) ], 'Not a file' );
    rmdir( FILE );
    // 很大的檔案照樣認得出來，雜湊算的是整個檔案。
    $big = $files['Cache Enabler'][0] . str_repeat( "// filler\n", 200000 );
    site( $big );
    expect_same( [ 'leftover', hash( 'sha256', $big ), strlen( $big ) ], [ Dropin::inspect()['status'], Dropin::inspect()['hash'], Dropin::inspect()['size'] ], 'A large file' );

    // 不在啟用清單，由 mu-plugins 的程式載入一般外掛資料夾裡的快取外掛：主程式已經載入，還在用。只載入它的其他檔案（留下的
    // advanced-cache.php 自己就會載入）不算。
    include_once WP_PLUGIN_DIR . '/surge/include/serve.php';
    site( $files['Surge'][0] );
    $GLOBALS['installed']['surge/surge.php'] = [ 'Name' => 'Surge' ];
    expect_same( 'leftover', Dropin::inspect()['status'], 'A leftover file loads part of its plugin' );
    include_once WP_PLUGIN_DIR . '/hyper-cache/plugin.php';
    site( $files['Hyper Cache'][0] );
    $GLOBALS['installed']['hyper-cache/plugin.php'] = [ 'Name' => 'Company cache' ];
    expect_same( [ 'active', false, true ], [ Dropin::inspect()['status'], Dropin::clearLeftover(), is_file( FILE ) ], 'A cache plugin that a must-use plugin loads' );
    // 只有它自己的檔案不必等：另一個外掛可能正好在啟用。資料夾改過名稱時看外掛標頭。
    foreach ( [ 'flying-press/flying-press.php' => [ 'FlyingPress', false ], 'surge-tools/surge-tools.php' => [ 'Surge | Tools', false ], 'fast/surge.php' => [ 'Surge', true ] ] as $gone => [ $name, $cleared ] ) {
        site( SURGE );
        touch( FILE );
        clearstatcache();
        $GLOBALS['installed'][ $gone ] = [ 'Name' => $name ];
        expect_same( [ true, $cleared, ! $cleared ], [ Dropin::inspect( $gone )['original'], Dropin::clearLeftover( $gone ), is_file( FILE ) ], 'Just written, and this plugin was deactivated a moment ago: ' . $gone );
    }
    // 接手時剛剛才停用的外掛，這個請求裡已經載入過：它不算。它的檔案不必等：是這個請求停用它的，沒有人正在啟用。改過的照樣不刪。
    include_once WP_PLUGIN_DIR . '/surge/surge.php';
    foreach ( [ SURGE => true, SURGE . "// own\n" => false ] as $code => $cleared ) {
        site( $code );
        touch( FILE );
        clearstatcache();
        $GLOBALS['installed']['surge/surge.php'] = [ 'Name' => 'Surge' ];
        expect_same( [ 'active', false, 'leftover', $cleared, ! $cleared ], [ Dropin::inspect()['status'], Dropin::clearable( Dropin::inspect(), true ), Dropin::inspect( 'surge/surge.php' )['status'], Dropin::clearLeftover( 'surge/surge.php' ), is_file( FILE ) ], 'The plugin that was deactivated a moment ago' );
    }
    // mu-plugins 裡的載入器從更深的資料夾載入的：還在用。
    mkdir( WPMU_PLUGIN_DIR . '/company/speedycache', 0700, true );
    file_put_contents( WPMU_PLUGIN_DIR . '/company/speedycache/speedycache.php', MAIN );
    site( $files['SpeedyCache'][0] );
    expect_same( 'leftover', Dropin::inspect()['status'], 'Only there, nobody loads it' );
    include_once WPMU_PLUGIN_DIR . '/company/speedycache/speedycache.php';
    expect_same( [ 'active', 'SpeedyCache', false ], [ Dropin::inspect()['status'], Dropin::inspect()['plugin'], Dropin::clearLeftover() ], 'Loaded by a must-use plugin' );
    site( $files['Breeze'][0] );
    expect_same( 'leftover', Dropin::inspect()['status'], 'Another plugin is not' );
    // 同名資料夾裡的別的程式不算：Composer 的 psr/simple-cache，公司外掛裡處理 WP Rocket 相容的檔案。
    foreach ( [ 'vendor/psr/simple-cache/src/CacheInterface.php' => 'Simple Cache', 'integrations/wp-rocket/compat.php' => 'WP Rocket' ] as $file => $label ) {
        mkdir( dirname( WPMU_PLUGIN_DIR . '/company/' . $file ), 0700, true );
        touch( WPMU_PLUGIN_DIR . '/company/' . $file );
        include_once WPMU_PLUGIN_DIR . '/company/' . $file;
        site( $files[ $label ][0] );
        expect_same( [ 'leftover', $label ], [ Dropin::inspect()['status'], Dropin::inspect()['plugin'] ], 'Only the name of the folder is the same: ' . $file );
    }
    // 載入器從 mu-plugins 以外的地方載入的（幾個網站共用的資料夾；mu-plugins 裡的連結也一樣，PHP 記的是真正的路徑）：也還在用。
    mkdir( ABSPATH . 'company/flying-press', 0700, true );
    file_put_contents( ABSPATH . 'company/flying-press/flying-press.php', MAIN );
    site( $files['FlyingPress'][0] );
    expect_same( 'leftover', Dropin::inspect()['status'], 'Only there, nobody loads it from the shared folder' );
    include_once ABSPATH . 'company/flying-press/flying-press.php';
    expect_same( [ 'active', 'FlyingPress', false, true ], [ Dropin::inspect()['status'], Dropin::inspect()['plugin'], Dropin::clearLeftover(), is_file( FILE ) ], 'Loaded from a shared folder' );
    // 接手之前先問（Admin\YSCacheTakeover::others()）：接著要停用的外掛還在啟用清單裡，也不算。別的外掛照舊算。
    site( $files['WP Rocket'][0], [ 'wp-rocket/wp-rocket.php', 'surge/surge.php' ] );
    expect_same( [ 'leftover', 'active', 'active' ], [ Dropin::inspect( 'wp-rocket/wp-rocket.php' )['status'], Dropin::inspect( 'surge/surge.php' )['status'], Dropin::inspect()['status'] ], 'The plugin that is about to be deactivated' );

    echo "Drop-in ownership tests passed.\n";
}
