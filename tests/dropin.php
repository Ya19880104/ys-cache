<?php
// wp-content/advanced-cache.php 是誰的（YSCacheDropin）：
// - 已知快取外掛留下、外掛已經停用或刪除的檔案（leftover）可以自動刪除；外掛還在用（active）、認不得的（unknown）、YS CACHE 自己的、
//   符號連結都不自動刪。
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
    touch( ABSPATH . 'wp-admin/includes/plugin.php' );
    register_shutdown_function( static function (): void {
        is_file( FILE ) && unlink( FILE );
        is_dir( WPMU_PLUGIN_DIR . '/breeze' ) && rmdir( WPMU_PLUGIN_DIR . '/breeze' );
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
        }
        $GLOBALS['active'] = array_merge( [ 'ys-cache/ys-cache.php' ], $active );
        $GLOBALS['installed'] = [ 'ys-cache/ys-cache.php' => [ 'Name' => 'YS CACHE' ] ];
        foreach ( $active as $i => $file ) {
            $GLOBALS['installed'][ $file ] = [ 'Name' => $names[ $i ] ?? 'Some plugin' ];
        }
        $GLOBALS['must_use'] = $GLOBALS['transients'] = $GLOBALS['invalidated'] = [];
        $GLOBALS['unlink_fails'] = $GLOBALS['linked'] = $GLOBALS['multisite'] = false;
        $GLOBALS['stored_active'] = null;
        $GLOBALS['scans'] = 0;
    }

    require dirname( __DIR__ ) . '/src/YSCacheEarly.php';
    require dirname( __DIR__ ) . '/src/YSCacheDropin.php';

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
        // 自動刪除，並記下是誰留下的（後台說明一次）。
        site( $code );
        expect_same( true, Dropin::clearLeftover(), 'Deleted: ' . $label );
        expect_same( [ false, [ Dropin::REMOVED => $label ], [ [ 'advanced-cache.php', true ] ] ], [ is_file( FILE ), $GLOBALS['transients'], $GLOBALS['invalidated'] ], 'The file is gone and the screen can say so: ' . $label );
    }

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
    $GLOBALS['network'] = [];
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
    expect_same( [ 'status' => 'unknown', 'plugin' => '', 'size' => strlen( $own ), 'modified' => 1700000000, 'hash' => hash( 'sha256', $own ), 'lines' => trim( $own ) ], $found, 'What the administrator sees' );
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
        site( $files['Breeze'][0] );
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
    site( $files['Breeze'][0] );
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
    // 接手時剛剛才停用的外掛，這個請求裡已經載入過：它不算。
    expect_same( [ 'leftover', true, false ], [ Dropin::inspect( 'hyper-cache/plugin.php' )['status'], Dropin::clearLeftover( 'hyper-cache/plugin.php' ), is_file( FILE ) ], 'The plugin that was deactivated a moment ago' );
    // 接手之前先問（Admin\YSCacheTakeover::others()）：接著要停用的外掛還在啟用清單裡，也不算。別的外掛照舊算。
    site( $files['WP Rocket'][0], [ 'wp-rocket/wp-rocket.php', 'surge/surge.php' ] );
    expect_same( [ 'leftover', 'active', 'active' ], [ Dropin::inspect( 'wp-rocket/wp-rocket.php' )['status'], Dropin::inspect( 'surge/surge.php' )['status'], Dropin::inspect()['status'] ], 'The plugin that is about to be deactivated' );

    echo "Drop-in ownership tests passed.\n";
}
