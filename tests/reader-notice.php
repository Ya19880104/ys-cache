<?php
// 提前快取的讀取器載入失敗：drop-in 留下的標記（YSCacheEarly::dropinCode()）與後台提示（YSCacheReaderNotice）。這裡確認：
// - 標記：產生的 drop-in 在網頁子程序（php -S）裡載入會丟出例外的讀取器，頁面照常交給 WordPress，標記出現在快取儲存區（記下 drop-in 的
//   編號），60 秒內不重寫，不建立資料夾。儲存區是 symlink 或 junction、標記是 symlink、儲存區屬於別的使用者或 POSIX 上群組與其他人有權限
//   時不寫；錯誤處理器把 @ 壓下的警告變成例外也照常交給 WordPress；命令列不寫。
// - 提示：後台每一頁都有，只給管理員看；24 小時內、目前這份 drop-in 以同一個 PHP 版本留下的標記才算；每個欄位都經過跳脫。
// - drop-in 不是 YS CACHE 的網站：標記不算，也不建立儲存區、不讀寫任何選項。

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

        public static function pathLifetime( int $lifetime, string $rules, string $path ): int {
            return $lifetime;
        }
    }
}

namespace YangSheep\Cache\Admin {
    /** 測試替身：$GLOBALS['linked'] 為真時，標記是 symlink（這台機器不一定能建立真的）。 */
    function is_link( string $path ): bool {
        return ! empty( $GLOBALS['linked'] ) || \is_link( $path );
    }

    /** 測試替身：句子以空白相連（與英文相同）。 */
    final class YSCacheAdmin {
        public static function sentences( array $sentences ): string {
            return implode( ' ', $sentences );
        }
    }
}

namespace {
    use YangSheep\Cache\Admin\YSCacheReaderNotice as Notice;
    use YangSheep\Cache\YSCacheEarly as Early;
    use YangSheep\Cache\YSCacheStorage as Storage;

    // 網頁子程序（php -S 以這支測試當路由器，PHP_SAPI 是 cli-server）：在 WordPress 載入前的位置執行產生的 drop-in，之後印出 wordpress，
    // 代表 drop-in 沒有任何輸出、請求照常交給 WordPress。YS_TEST_THROWING：裝上不看 error_reporting() 的錯誤處理器（有些 wp-config.php 或
    // auto_prepend_file 會裝），@ 壓下的警告也變成例外。YS_TEST_EUID：沒有 posix 擴充時定義 posix_geteuid()，模擬這個程序的使用者。
    if ( PHP_SAPI === 'cli-server' && getenv( 'YS_TEST_DROPIN' ) ) {
        if ( getenv( 'YS_TEST_THROWING' ) ) {
            set_error_handler( static function ( int $severity, string $message ): bool {
                throw new ErrorException( $message, 0, $severity );
            } );
        }
        if ( getenv( 'YS_TEST_EUID' ) !== false && ! function_exists( 'posix_geteuid' ) ) {
            function posix_geteuid(): int {
                return (int) getenv( 'YS_TEST_EUID' );
            }
        }
        define( 'ABSPATH', (string) getenv( 'YS_TEST_ABSPATH' ) );
        include (string) getenv( 'YS_TEST_DROPIN' );
        echo 'wordpress';
        return;
    }

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    // 子程序（命令列）：同樣執行產生的 drop-in。
    if ( ( $argv[1] ?? '' ) === '--dropin' ) {
        define( 'ABSPATH', (string) ( $argv[3] ?? '' ) );
        include (string) ( $argv[2] ?? '' );
        echo 'wordpress';
        exit( 0 );
    }

    set_error_handler( static function ( int $severity, string $message, string $file = '', int $line = 0 ): bool {
        if ( ! ( error_reporting() & $severity ) ) {
            return false;
        }
        throw new ErrorException( $message, 0, $severity, $file, $line );
    } );

    function home_url( string $path = '' ): string {
        return 'https://store.example.test' . $path;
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
        return 'reader-notice-fixture-' . $scope;
    }

    function is_multisite(): bool {
        return false;
    }

    function apply_filters( string $hook, $value, ...$args ) {
        return $value;
    }

    function maybe_unserialize( $value ) {
        return $value;
    }

    /** 選項的讀寫都記在 $GLOBALS['touched']。 */
    function wp_load_alloptions(): array {
        return $GLOBALS['options'] ?? [];
    }

    function get_option( string $name, $default = false ) {
        $GLOBALS['touched'][] = $name;
        return $GLOBALS['options'][ $name ] ?? $default;
    }

    function update_option( string $name, $value, $autoload = null ): bool {
        $GLOBALS['touched'][] = $name;
        $GLOBALS['options'][ $name ] = $value;
        return true;
    }

    function add_action( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
        $GLOBALS['hooks'][ $hook ][] = $callback;
        return true;
    }

    function current_user_can( string $capability ): bool {
        return $capability === 'manage_options' && ( $GLOBALS['can'] ?? true );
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

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
        }
    }

    function set_static( string $class, string $property, $value ): void {
        ( new ReflectionProperty( $class, $property ) )->setValue( null, $value );
    }

    /** 後台印出的提示。 */
    function notice(): string {
        ob_start();
        Notice::show();
        return (string) ob_get_clean();
    }

    /**
     * 網頁子程序：php -S 以這支測試當路由器，每個請求執行一次產生的 drop-in（PHP_SAPI 是 cli-server，代表網頁請求）。
     * $extra 是另外的環境變數（見路由器）。回傳 [ 程序, 位址, 管線 ]，用完以 stop_web() 結束。
     */
    function start_web( string $dropin, string $log, array $extra = [] ): array {
        $probe = stream_socket_server( 'tcp://127.0.0.1:0' );
        if ( ! $probe ) {
            throw new RuntimeException( 'Could not reserve a local port.' );
        }
        $address = stream_socket_get_name( $probe, false );
        fclose( $probe );
        $environment = array_merge( getenv(), [ 'YS_TEST_DROPIN' => $dropin, 'YS_TEST_ABSPATH' => ABSPATH ], $extra );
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

    /** 刪掉檔案或連結（Windows 上資料夾的 symlink 與 junction 要用 rmdir）。 */
    function remove_link( string $path ): void {
        if ( ! @unlink( $path ) ) {
            @rmdir( $path );
        }
        clearstatcache();
    }

    /** 只走進真的資料夾：symlink 與 Windows 的 junction（lstat 的類型是 0）只刪掉連結本身。 */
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
            remove_link( $path );
        }
    }

    /**
     * 建立連結 $link → $target：$kind 是 file、dir（symlink）或 junction（只有 Windows）。PHP 的 symlink() 在 Windows 要權限，
     * 改以 mklink 建立（/D 是資料夾的 symlink，/J 是 junction，不要權限）。建立不了時回傳 false，呼叫端略過那一項檢查。
     */
    function make_link( string $target, string $link, string $kind ): bool {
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

    // 讀取器的替身：被呼叫時丟出例外（讀取器與 drop-in 版本不一致）；語法錯誤（舊版 PHP 載入新語法）；訊息有 305 bytes，開頭是無效的 UTF-8，
    // 第 300 個 byte 切在中文字中間。
    $readerThrows = "<?php\nreturn static function ( array \$config ): void {\n    throw new \\RuntimeException( 'Reader exploded for the test' );\n};\n";
    $readerBroken = "<?php\nreturn static fn ( array \$config ) => ;\n";
    $readerLong = "<?php\nreturn static function ( array \$config ): void {\n    throw new \\RuntimeException( \"\\xff\" . str_repeat( 'a', 298 ) . '訂單' );\n};\n";

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-reader-notice-' . bin2hex( random_bytes( 8 ) );
    define( 'ABSPATH', $root . '/public/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    define( 'YS_CACHE_STORAGE_ROOT', $root . '/storage' );
    // 外掛資料夾的替身：產生的 drop-in 指向這裡的讀取器（會丟出例外），程式本身從這個儲存庫載入。
    define( 'YS_CACHE_DIR', $root . '/plugin/' );
    define( 'YS_CACHE_VERSION', '0.0.0-reader-test' );
    define( 'WP_CACHE', true );
    define( 'COOKIEHASH', md5( 'https://store.example.test' ) );
    define( 'LOGGED_IN_COOKIE', 'wordpress_logged_in_' . COOKIEHASH );
    $_SERVER['DOCUMENT_ROOT'] = ABSPATH;
    if ( ! mkdir( WP_CONTENT_DIR, 0700, true ) || ! mkdir( YS_CACHE_STORAGE_ROOT, 0700 ) || ! mkdir( YS_CACHE_DIR . 'templates', 0700, true ) ) {
        throw new RuntimeException( 'Could not set up isolated fixture directories.' );
    }
    file_put_contents( YS_CACHE_DIR . 'templates/early-cache.php', $readerThrows );
    $repository = dirname( __DIR__ ) . '/';
    $dropin = WP_CONTENT_DIR . '/advanced-cache.php';

    try {
        foreach ( [ 'YSCacheStorage', 'YSCacheEarlyStore', 'YSCacheEarlyRequest', 'YSCacheEarly', 'YSCacheEmptyCart', 'YSCacheIntegrations', 'Admin/YSCacheReaderNotice' ] as $file ) {
            require $repository . 'src/' . $file . '.php';
        }
        // 這支測試在命令列執行，但模擬後台的網頁請求。
        set_static( Storage::class, 'sapi', 'fpm-fcgi' );

        // 一、只在後台登記，每一頁都有。
        Notice::register();
        expect_same( [ 'admin_notices' => [ [ Notice::class, 'show' ] ] ], $GLOBALS['hooks'], 'The notice is shown on every admin page' );
        expect_same( 1, preg_match( '/if \( is_admin\(\) \) \{\s*YSCacheAdmin::register\(\);\s*YSCacheReaderNotice::register\(\);\s*YSCacheTakeover::register\(\);\s*\}/',
            (string) file_get_contents( $repository . 'src/YSCache.php' ) ), 'and registered only in the admin area' );

        // 二、drop-in 不是 YS CACHE 的網站（快取關閉、HTML 交給其他快取）：儲存區可能根本不存在，不為了提示建立它，也不碰任何選項。
        foreach ( [ 'no drop-in' => null, 'the drop-in of another plugin' => "<?php\n// Another cache plugin.\n" ] as $case => $code ) {
            if ( $code !== null ) {
                file_put_contents( $dropin, $code );
            }
            $GLOBALS['touched'] = [];
            expect_same( [ '', [ '.', '..' ], [] ], [ notice(), scandir( YS_CACHE_STORAGE_ROOT ), $GLOBALS['touched'] ], 'Nothing is created or read with ' . $case );
        }

        // 三、標記：drop-in 在網頁請求載入讀取器失敗時照常交給 WordPress，並在儲存區留下標記，每 60 秒最多寫一次，不建立資料夾。
        // 命令列（WP-CLI、系統排程，PHP 版本與使用者可能與網站不同）不寫。
        file_put_contents( $dropin, '' );
        expect_same( true, Early::sync( YangSheep\Cache\YSCache::settings() ), 'Attach the drop-in' );
        $early = Early::directory();
        $storageArea = dirname( $early );
        $marker = $storageArea . '/early-reader-error.json';
        $code = (string) file_get_contents( $dropin );
        expect_same( true, str_contains( $code, 'dirname( ' . var_export( $early, true ) . " ) . '/early-reader-error.json'" ),
            'The marker sits next to the early storage directory that the drop-in already carries' );
        $dropinId = Early::dropinId( $code );
        expect_same( [ 1, true ], [ preg_match( '~\A[0-9a-f]{32}\z~', $dropinId ), str_contains( $code, "'dropin' => '" . $dropinId . "'" ) ],
            'The drop-in carries its own id (the md5 of everything up to its catch line)' );
        [ $lintCode, $lintOutput ] = run_php( [ $repository . 'tools/php80-lint.php', $dropin ] );
        expect_same( 0, $lintCode, "The generated drop-in keeps PHP 8.0 syntax:\n" . $lintOutput );
        expect_same( [ 0, 'wordpress' ], run_php( [ __FILE__, '--dropin', $dropin, ABSPATH ] ), 'On the command line a failing reader hands the request to WordPress' );
        expect_same( false, file_exists( $marker ), 'but leaves no marker' );
        expect_same( '', notice(), 'No marker, no notice' );
        $web = start_web( $dropin, $root . '/web.log' );
        try {
            expect_same( 'wordpress', web_get( $web ), 'A failing reader hands the web request to WordPress without output' );
            $thrown = (string) @file_get_contents( $marker );
            $record = json_decode( $thrown, true );
            expect_same( [ 't', 'dropin', 'class', 'message', 'file', 'line', 'php' ], array_keys( (array) $record ), 'The marker fields' );
            expect_same( [ $dropinId, 'RuntimeException', 'Reader exploded for the test', 'early-cache.php', 3, PHP_VERSION, true ],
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
            // 訊息超過 300 bytes、開頭是無效的 UTF-8、第 300 個 byte 切在中文字中間：標記仍是合法的 JSON，壞掉的位元組換成替代字元。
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

        // 四、提示。每一頁都說明後果、失敗的位置與 PHP 版本；設定頁以外附上連結。只有管理員看得到。
        $says = 'The early cache reader failed to load, so WordPress is generating every page.';
        $GLOBALS['screen'] = 'dashboard';
        $html = notice();
        expect_same( [ true, true, true, true, true ], [ str_contains( $html, '<div class="notice notice-error"><p>' . $says . ' Error: ParseError: ' ),
            str_contains( $html, '(early-cache.php line 2, PHP ' . PHP_VERSION . ').' ), str_contains( $html, 'admin.php?page=ys-cache' ),
            str_contains( $html, 'Open YS CACHE settings' ), str_ends_with( $html, '</p></div>' ) ], 'The notice names the consequence, the location and the PHP version: ' . $html );
        $GLOBALS['screen'] = 'toplevel_page_ys-cache';
        $html = notice();
        expect_same( [ true, false ], [ str_contains( $html, $says ), str_contains( $html, 'admin.php?page=ys-cache' ) ], 'The settings page shows it too, without a link to itself' );
        $GLOBALS['can'] = false;
        expect_same( '', notice(), 'Only administrators see it' );
        $GLOBALS['can'] = true;
        $GLOBALS['screen'] = 'dashboard';

        // 標記怎樣才算數。沒有編號（讀不懂）的標記只比時間：與 drop-in 的修改時間同一秒算過去了。
        $dropinTime = (int) filemtime( $dropin );
        $failure = [ 'class' => 'ParseError', 'message' => '', 'file' => 'early-cache.php', 'line' => 2, 'php' => PHP_VERSION ];
        $shown = static function ( $record, ?int $modified = null ) use ( $marker, $says ): ?string {
            file_put_contents( $marker, is_string( $record ) ? $record : json_encode( $record ) );
            touch( $marker, $modified ?? time() );
            $html = notice();
            // 有提示時回傳細節（沒有細節是空字串），沒有提示時是 null。
            return $html === '' ? null : ( preg_match( '~' . preg_quote( $says, '~' ) . '(?: (Error: .*?\.))? <a ~', $html, $match ) === 1 ? $match[1] ?? '' : $html );
        };
        $detail = 'Error: ParseError (early-cache.php line 2, PHP ' . PHP_VERSION . ').';
        foreach ( [
            'of this drop-in, in the second it was written'                       => [ $detail, [ 't' => $dropinTime, 'dropin' => $dropinId ] + $failure ],
            'of the previous drop-in, in the second the drop-in was rewritten'    => [ null, [ 't' => $dropinTime, 'dropin' => md5( 'the previous drop-in' ) ] + $failure ],
            'under another PHP version'                                           => [ null, [ 't' => $dropinTime, 'dropin' => $dropinId, 'php' => '7.4.33' ] + $failure ],
            'before the drop-in was last rewritten'                               => [ null, [ 't' => $dropinTime - 1, 'dropin' => $dropinId ] + $failure ],
            'that cannot be read, newer than the drop-in'                         => [ '', 'not json', $dropinTime + 1 ],
            'that cannot be read, from the second the drop-in was rewritten'      => [ null, 'not json', $dropinTime ],
            'with values of the wrong type or too long'                           => [ '', [ 't' => 'now', 'class' => [], 'message' => str_repeat( 'm', 1201 ), 'line' => '3' ], $dropinTime + 1 ],
            'with a message'                                                      => [ 'Error: TypeError: Broken (x.php line 3, PHP ' . PHP_VERSION . ').',
                [ 't' => $dropinTime, 'dropin' => $dropinId, 'class' => 'TypeError', 'message' => 'Broken', 'file' => 'x.php', 'line' => 3 ] + $failure ],
            // 標記的內容來自例外訊息：每個欄位都經過跳脫。
            'with HTML in every field'                                            => [ 'Error: &lt;script&gt;alert(1)&lt;/script&gt;: Tom &amp; &quot;Jerry&quot; &lt;b&gt; (a&amp;b&lt;i&gt;.php line 9, PHP ' . PHP_VERSION . ').',
                [ 't' => $dropinTime, 'dropin' => $dropinId, 'class' => '<script>alert(1)</script>', 'message' => 'Tom & "Jerry" <b>', 'file' => 'a&b<i>.php', 'line' => 9 ] + $failure ],
        ] as $case => $arguments ) {
            $expected = array_shift( $arguments );
            expect_same( $expected, $shown( ...$arguments ), 'A failure ' . $case );
        }
        $GLOBALS['admin_url_tail'] = '&x="<y>';
        $html = notice();
        unset( $GLOBALS['admin_url_tail'] );
        expect_same( true, str_contains( $html, '<a href="https://store.example.test/wp-admin/admin.php?page=ys-cache&amp;x=&quot;&lt;y&gt;">Open YS CACHE settings</a>' ),
            'The link is escaped as well' );
        // 24 小時以前的算過去了（drop-in 更早就在）。
        touch( $dropin, time() - 90000 );
        expect_same( [ $detail, null ], [ $shown( [ 't' => time() - 86390, 'dropin' => $dropinId ] + $failure ), $shown( [ 't' => time() - 86401, 'dropin' => $dropinId ] + $failure ) ],
            'A failure older than 24 hours is over' );
        // 另一個外掛的 drop-in（修改時間不變）：YS CACHE 的讀取器根本不會載入，留下的標記不算。
        $current = [ 't' => time(), 'dropin' => $dropinId ] + $failure;
        expect_same( $detail, $shown( $current ), 'A current failure' );
        file_put_contents( $dropin, "<?php\n// Another cache plugin.\n" );
        expect_same( [ null, null ], [ $shown( $current ), $shown( 'not json' ) ], 'With another plugin\'s drop-in the marker is not reported' );
        file_put_contents( $dropin, $code );
        $GLOBALS['linked'] = true;
        expect_same( null, $shown( $current ), 'A symlinked marker is not read' );
        $GLOBALS['linked'] = false;
        unlink( $marker );

        // 五、標記不寫到儲存區以外（共用的 /tmp 在 tmpfs 重開機後，別的使用者可能先建立同名的 symlink 或資料夾）：標記是 symlink、儲存區是
        // 連到別處的 symlink 或 Windows 的 junction 時都不寫，請求照常交給 WordPress。
        $outside = $root . '/outside';
        mkdir( $outside, 0700 );
        $victim = $outside . '/victim.json';
        file_put_contents( $victim, 'keep' );
        touch( $victim, time() - 120 );
        $web = start_web( $dropin, $root . '/web.log' );
        try {
            expect_same( [ 'wordpress', true ], [ web_get( $web ), is_file( $marker ) ], 'A sound storage area gets the marker' );
            unlink( $marker );
            if ( make_link( $victim, $marker, 'file' ) ) {
                try {
                    expect_same( [ 'wordpress', 'keep' ], [ web_get( $web ), (string) file_get_contents( $victim ) ], 'A symlinked marker is not written through' );
                } finally {
                    remove_link( $marker );
                }
            } else {
                echo "Skipped the symlinked marker: this system cannot create symlinks.\n";
            }
            foreach ( [ 'dir', 'junction' ] as $kind ) {
                rename( $storageArea, $storageArea . '-moved' );
                try {
                    if ( ! make_link( $outside, $storageArea, $kind ) ) {
                        if ( $kind === 'dir' ) {
                            echo "Skipped the symlinked storage area: this system cannot create symlinks.\n";
                        }
                        continue;
                    }
                    try {
                        expect_same( [ 'wordpress', [ 'victim.json' ] ], [ web_get( $web ), array_values( array_diff( scandir( $outside ) ?: [], [ '.', '..' ] ) ) ],
                            'A storage area that is a ' . $kind . ' link to another folder gets no marker there' );
                    } finally {
                        remove_link( $storageArea );
                    }
                } finally {
                    rename( $storageArea . '-moved', $storageArea );
                }
            }
        } finally {
            stop_web( $web );
        }
        // 錯誤處理器不看 error_reporting()：標記的位置是資料夾、寫不進去的警告變成例外，也照常交給 WordPress，不是致命錯誤。
        mkdir( $marker );
        $web = start_web( $dropin, $root . '/web-throwing.log', [ 'YS_TEST_THROWING' => '1' ] );
        try {
            expect_same( [ 'wordpress', true ], [ web_get( $web ), is_dir( $marker ) ], 'A throwing error handler does not turn a failed marker write into a fatal error' );
        } finally {
            stop_web( $web );
            rmdir( $marker );
        }
        // 儲存區屬於別的使用者時不寫。沒有 posix 擴充時，子程序以 YS_TEST_EUID 定義 posix_geteuid()：先是儲存區的擁有者，再換成別人。
        if ( ! extension_loaded( 'posix' ) ) {
            $owner = (int) lstat( $storageArea )['uid'];
            foreach ( [ $owner => true, $owner + 1 => false ] as $euid => $allowed ) {
                $web = start_web( $dropin, $root . '/web-owner.log', [ 'YS_TEST_EUID' => (string) $euid ] );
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
        $posixCode = str_replace( "DIRECTORY_SEPARATOR !== '/'", "'/' !== '/'", $code );
        expect_same( true, $posixCode !== $code, 'The drop-in checks the permission bits on POSIX hosts' );
        file_put_contents( $posixDropin, $posixCode );
        if ( DIRECTORY_SEPARATOR === '/' ) {
            chmod( $storageArea, 0750 );
        }
        $web = start_web( $posixDropin, $root . '/web-posix.log' );
        try {
            expect_same( [ 'wordpress', false ], [ web_get( $web ), file_exists( $marker ) ], 'A storage area that the group or others may use gets no marker on POSIX hosts' );
        } finally {
            stop_web( $web );
        }
        expect_same( [ 'victim.json' ], array_values( array_diff( scandir( $outside ) ?: [], [ '.', '..' ] ) ), 'Nothing was written outside the storage area' );
    } finally {
        remove_tree( $root );
    }

    echo "Reader failure notice checks passed.\n";
}
