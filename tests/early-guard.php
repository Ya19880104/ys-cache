<?php
// DoS 防護的 drop-in 端（YSCacheEarlyGuard，設計 9.6 第 5～7 步，觀察模式）。這裡確認：
// - config.json 的讀取與驗證：資料夾與檔案的種類、權限、擁有者，guard.off、大小、hash、版本，以及每一個欄位不合格時整份不用。
// - 標籤（labels()）：類別的判斷順序、旗標、路徑種類、參數名稱與路徑形狀的遮罩、User-Agent 與 Referer 的種類、來源位址、WooCommerce
//   session cookie 的判定。預期值都是依設計文件 3.3、4.2 節手寫的。
// - 槽位（acquire()）、持有者摘要、請求紀錄（TSV）、輪替、每小時計數、記憶體與磁碟空間不足時的行為。
// - FPM：鍵名對照、W_now、證據判斷表（只要還有空的工作程序，就不會判定有證據）、press.bin、fpm.last、w.seen。
// - 快照：觸發原因、頻率、內容、64 KB 上限、50 個檔名輪流覆寫、誰算「正在跑」。
// - 放行時不留痕跡：不送標頭、不開輸出緩衝、不改超全域變數；任何例外都只留下 guard-error.json。
// Windows 沒有 posix 擴充，權限位元也沒有意義：以 YangSheep\Cache 命名空間裡的 lstat() 替身模擬權限、擁有者與 symlink。
// 真正的 shutdown 順序見 tests/early-guard-shutdown.php；讀取器的每個出口與「關閉、觀察逐位元組相同」見 tests/early-guard-http.php。

namespace YangSheep\Cache {
    function early_guard_key( string $path ): string {
        return str_replace( '\\', '/', $path );
    }

    /** 測試替身：$GLOBALS['fake_stat'] 列出的路徑蓋掉 mode 或 uid。 */
    function lstat( $path ) {
        $stat = \lstat( $path );
        $fake = $GLOBALS['fake_stat'][ early_guard_key( (string) $path ) ] ?? [];
        return is_array( $stat ) ? array_merge( $stat, $fake ) : $stat;
    }

    /** 測試替身：$GLOBALS['free_bytes'] 有值時是磁碟的剩餘空間。 */
    function disk_free_space( $path ) {
        return $GLOBALS['free_bytes'] ?? \disk_free_space( $path );
    }

    /**
     * 測試替身：$GLOBALS['flock_unsupported'] 為真時，檔案系統不支援 flock（失敗，而且不是有人持有）；$GLOBALS['before_lock'][檔名] 在上鎖之前
     * 執行一次（別的程序在這段時間做的事）；$GLOBALS['flock_busy'][檔名] 是接下來幾次當作別人持有。
     */
    function flock( $handle, int $operation, &$busy = null ): bool {
        $name = basename( (string) ( stream_get_meta_data( $handle )['uri'] ?? '' ) );
        if ( isset( $GLOBALS['before_lock'][ $name ] ) ) {
            $before = $GLOBALS['before_lock'][ $name ];
            unset( $GLOBALS['before_lock'][ $name ] );
            $before();
        }
        $busy = ( $GLOBALS['flock_busy'][ $name ] ?? 0 ) > 0 ? 1 : 0;
        if ( $busy === 1 ) {
            $GLOBALS['flock_busy'][ $name ]--;
        }
        if ( $busy === 1 || ! empty( $GLOBALS['flock_unsupported'] ) ) {
            return false;
        }
        return \flock( $handle, $operation, $busy );
    }

    /** 測試替身：$GLOBALS['rename_fails'] 為真時 rename 失敗（Windows 上別的程序正開著檔案）。 */
    function rename( string $from, string $to ): bool {
        return empty( $GLOBALS['rename_fails'] ) && \rename( $from, $to );
    }

    /**
     * 測試替身：$GLOBALS['disk_full'][檔名] 是磁碟滿的時候還寫得進去的位元組數（0 是一個都寫不進去）。PHP 的 fwrite() 失敗時會留下 notice。
     */
    function fwrite( $handle, string $data ) {
        $fits = $GLOBALS['disk_full'][ basename( (string) ( stream_get_meta_data( $handle )['uri'] ?? '' ) ) ] ?? null;
        if ( $fits === null || strlen( $data ) <= $fits ) {
            return \fwrite( $handle, $data );
        }
        trigger_error( 'fwrite(): Write of ' . strlen( $data ) . ' bytes failed with errno=28 No space left on device', E_USER_NOTICE );
        return $fits > 0 ? \fwrite( $handle, substr( $data, 0, $fits ) ) : false;
    }

    /** 測試替身：測試資料夾（$GLOBALS['root']）以外的寫入只記在 $GLOBALS['outside']，不真的寫。 */
    function file_put_contents( string $file, $data, int $flags = 0 ) {
        if ( ! str_starts_with( early_guard_key( $file ), $GLOBALS['root'] . '/' ) ) {
            $GLOBALS['outside'][] = $file;
            return false;
        }
        return \file_put_contents( $file, $data, $flags );
    }

    /** 測試替身：$GLOBALS['shutdown'] 是陣列時只記下，不註冊。 */
    function register_shutdown_function( callable $callback, ...$arguments ): void {
        $GLOBALS['shutdown'][] = $callback;
    }

    /** 測試替身：$GLOBALS['memory'] 有值時是 [ memory_limit, 用量, 已取得的區塊 ]。 */
    function ini_get( string $name ) {
        return $name === 'memory_limit' && isset( $GLOBALS['memory'] ) ? $GLOBALS['memory'][0] : \ini_get( $name );
    }

    function memory_get_usage( bool $real = false ): int {
        return isset( $GLOBALS['memory'] ) ? $GLOBALS['memory'][ $real ? 2 : 1 ] : \memory_get_usage( $real );
    }
}

namespace {
    use YangSheep\Cache\YSCacheEarlyGuard as Guard;
    use YangSheep\Cache\YSCacheEarlyStore as Store;
    use YangSheep\Cache\YSCachePreloadToken as Token;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
        }
    }

    define( 'ABSPATH', str_replace( '\\', '/', sys_get_temp_dir() ) . '/ys-cache-early-guard-site/' );
    require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
    require dirname( __DIR__ ) . '/src/YSCacheEarlyRequest.php';
    require dirname( __DIR__ ) . '/src/YSCacheEarlyGuard.php';

    // 子程序：定義指定的常數，回報 entry() 與一個 WooCommerce session cookie 的判定。
    if ( ( $argv[1] ?? '' ) === '--probe' ) {
        $input = json_decode( (string) base64_decode( (string) ( $argv[2] ?? '' ) ), true );
        foreach ( $input['constants'] as $name => $value ) {
            define( $name, $value );
        }
        echo json_encode( [ 'entry' => Guard::entry(), 'hv' => isset( $input['cookie'] ) ? Guard::wooSession( $input['cookie'], $input['cfg'], $input['now'] ) : '' ] );
        exit;
    }

    // 沒有 posix 擴充時（Windows）模擬這個程序的使用者：lstat() 在 Windows 回報的擁有者是 0。
    if ( ! function_exists( 'posix_geteuid' ) ) {
        function posix_geteuid(): int {
            return $GLOBALS['euid'] ?? 0;
        }
    }
    define( 'AUTH_KEY', 'guard test auth key 1' );
    define( 'AUTH_SALT', 'guard test auth salt 1' );

    /** 呼叫私有方法。 */
    function call( string $method, ...$arguments ) {
        return ( new ReflectionMethod( Guard::class, $method ) )->invoke( null, ...$arguments );
    }

    function set_static( string $name, $value ): void {
        ( new ReflectionProperty( Guard::class, $name ) )->setValue( null, $value );
    }

    function get_static( string $name ) {
        return ( new ReflectionProperty( Guard::class, $name ) )->getValue();
    }

    /** 在另一個 PHP 程序定義常數，回報 entry() 與 cookie 的判定。 */
    function probe( array $input ): array {
        $process = proc_open( [ PHP_BINARY, __FILE__, '--probe', base64_encode( (string) json_encode( $input ) ) ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'redirect', 1 ] ], $pipes );
        $output = (string) stream_get_contents( $pipes[1] );
        fclose( $pipes[1] );
        proc_close( $process );
        $result = json_decode( $output, true );
        if ( ! is_array( $result ) ) {
            throw new RuntimeException( 'The probe failed: ' . $output );
        }
        return $result;
    }

    /** config.json 的寫法（設定契約第 2 節，與 YSCacheGuard::configBytes() 相同）；保留小數，才測得到浮點數的欄位。 */
    function config_bytes( array $payload ): string {
        $body = (string) json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
        return substr( $body, 0, -1 ) . ',"hash":"' . hash( 'sha256', $body ) . '"}';
    }

    /** WordPress 的 wp_hash( $data, 'auth' )（pluggable.php）與 WC_Session_Handler 產生 cookie 的方法，獨立照原始碼寫一份。 */
    function woo_cookie( string $id, int $expiration, string $separator = '|', ?string $salt = null ): string {
        $data = $id . '|' . $expiration;
        $wpHash = hash_hmac( 'md5', $data, $salt ?? AUTH_KEY . AUTH_SALT );
        return implode( $separator, [ $id, $expiration, $expiration - 3600, hash_hmac( 'md5', $data, $wpHash ) ] );
    }

    function remove_tree( string $path ): void {
        if ( is_dir( $path ) && ! is_link( $path ) ) {
            foreach ( array_diff( scandir( $path ) ?: [], [ '.', '..' ] ) as $name ) {
                remove_tree( $path . '/' . $name );
            }
            @rmdir( $path );
        } else {
            @unlink( $path );
        }
    }

    $now = 1766102400; // 2025-12-19 00:00:00 UTC
    $payload = [
        'v' => 1, 'rev' => 7, 'written' => $now - 60, 'mode' => 'observe', 'workers' => 8, 'workers_src' => 'manual', 'slots' => 12,
        'secret' => str_repeat( '0f', 32 ), 'salt_fp' => hash_hmac( 'sha256', 'ys-cache-guard-salt-probe|v1', AUTH_KEY . AUTH_SALT ),
        'woo_cookie' => 'wp_woocommerce_session_0123456789abcdef0123456789abcdef', 'woo_handler' => 'WC_Session_Handler',
        'login_cookie' => 'wordpress_logged_in_0123456789abcdef0123456789abcdef', 'locale' => 'zh_TW', 'lang_prefixes' => [ 'en', 'ja' ],
        'paths' => [ [ 'category', 'product-category/', 0 ], [ 'tag', 'product-tag/', 0 ], [ 'account', 'my-account/', 0 ], [ 'checkout', 'checkout/', 0 ],
            [ 'product', 'product/', 0 ], [ 'cart', 'cart/', 0 ], [ 'shop', 'shop/', 1 ] ],
        'endpoints' => [ 'order_received' => 'order-received', 'order_pay' => 'order-pay' ], 'cron_sources' => [ '10.169.0.69', '203.0.113.200' ],
        'cf_ranges' => [ '2001:db8:cf::/48', '203.0.113.0/25' ], 'tele_routes' => [ 'metorik/v1/track' ], 'tele_actions' => [ 'Fbe_Track' ],
    ];
    $config = [ 'directory' => '/tmp/ys-cache-0/early', 'host' => 'www.example.com', 'home_path' => '/', 'ignore_params' => [ 'mytrack' ], 'cache_query' => [ 'product' ],
        'language_slugs' => [], 'language_hosts' => [ 'jp.example.com' => 'ja' ] ];

    $root = str_replace( '\\', '/', sys_get_temp_dir() ) . '/ys-cache-early-guard-' . bin2hex( random_bytes( 6 ) );
    $dir = $root . '/ys-cache-0-guard';
    mkdir( $dir, 0700, true );
    $GLOBALS['fake_stat'] = [];
    $GLOBALS['shutdown'] = [];
    // 防護在頁面上不能留下任何警告：沒有以 @ 壓住的都記下來，最後確認一個也沒有。
    $GLOBALS['php_errors'] = [];
    set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
        if ( ( error_reporting() & $severity ) !== 0 ) {
            $GLOBALS['php_errors'][] = $message . ' (' . basename( $file ) . ':' . $line . ')';
        }
        return true;
    } );
    $file = $dir . '/config.json';
    $store = static function ( array $payload ) use ( $file ): void {
        file_put_contents( $file, config_bytes( $payload ) );
        chmod( $file, 0600 );
    };

    try {
        // ---------------------------------------------------------------- 設定檔
        expect_same( null, Guard::readConfig( $root . '/missing' ), 'A missing folder is not used' );
        expect_same( null, Guard::readConfig( $dir ), 'A folder without config.json is not used' );
        $store( $payload );
        $cfg = Guard::readConfig( $dir );
        $expected = $payload;
        unset( $expected['v'] );
        ksort( $expected );
        $actual = $cfg;
        ksort( $actual );
        expect_same( $expected, $actual, 'Read every field of a valid config.json' );

        // 缺少的欄位用預設值；認不得的欄位略過。
        $store( [ 'v' => 1, 'mode' => 'observe', 'future' => [ 'x' => 1 ] ] );
        $minimal = Guard::readConfig( $dir );
        expect_same( [ 'observe', 0, 32, '', '', [], [ 'order_received' => 'order-received', 'order_pay' => 'order-pay' ], false ],
            [ $minimal['mode'], $minimal['workers'], $minimal['slots'], $minimal['secret'], $minimal['woo_cookie'], $minimal['paths'], $minimal['endpoints'], isset( $minimal['future'] ) ],
            'Missing fields use their defaults and unknown fields are ignored' );
        $store( [ 'v' => 1 ] );
        expect_same( 'off', Guard::readConfig( $dir )['mode'], 'A config without a mode is off' );
        $store( [ 'v' => 1, 'mode' => 'observe', 'workers' => 20 ] );
        expect_same( 24, Guard::readConfig( $dir )['slots'], 'Derive the slots from the workers' );
        $store( [ 'v' => 1, 'mode' => 'observe', 'endpoints' => [ 'order_pay' => '付款' ], 'paths' => [ [ 'product', '商品/' ] ] ] );
        $partial = Guard::readConfig( $dir );
        expect_same( [ [ 'order_pay' => '付款', 'order_received' => 'order-received' ], [ [ 'product', '商品/', 0 ] ] ], [ $partial['endpoints'], $partial['paths'] ],
            'A missing endpoint and a missing exact flag use their defaults' );

        // 檔案本身不合格。
        $bytes = config_bytes( $payload );
        foreach ( [
            'empty file'              => '',
            'broken JSON'             => substr( $bytes, 0, -40 ),
            'no hash'                 => (string) json_encode( $payload ),
            'wrong hash'              => preg_replace_callback( '~"hash":"([0-9a-f])~', static fn ( array $m ): string => '"hash":"' . ( $m[1] === '0' ? '1' : '0' ), $bytes ),
            'changed field'           => str_replace( '"rev":7', '"rev":8', $bytes ),
            'trailing newline'        => $bytes . "\n",
            'a list instead of a map' => config_bytes( [ 1, 2 ] ),
            'too large'               => config_bytes( $payload + [ 'pad' => str_repeat( 'x', 8192 ) ] ),
        ] as $label => $content ) {
            file_put_contents( $file, $content );
            expect_same( null, Guard::readConfig( $dir ), 'Do not use a config.json with: ' . $label );
        }
        // 剛好 8192 bytes 可以用，多 1 byte 就不行。
        $room = 8192 - strlen( config_bytes( $payload + [ 'pad' => '' ] ) );
        file_put_contents( $file, config_bytes( $payload + [ 'pad' => str_repeat( 'x', $room ) ] ) );
        expect_same( [ 8192, true ], [ strlen( (string) file_get_contents( $file ) ), Guard::readConfig( $dir ) !== null ], 'Accept exactly 8192 bytes' );
        file_put_contents( $file, config_bytes( $payload + [ 'pad' => str_repeat( 'x', $room + 1 ) ] ) );
        expect_same( null, Guard::readConfig( $dir ), 'Reject 8193 bytes' );

        // 每一個欄位不合格時整份不用。
        $invalid = [
            'v'             => [ 2, '1', 1.0, null ],
            'rev'           => [ -1, '7', 1.5 ],
            'written'       => [ -1, '7', null ],
            'mode'          => [ 'enforce', 'OBSERVE', '', 1, null ],
            'workers'       => [ -1, 257, '8', 8.0 ],
            'workers_src'   => [ 'guess', 1 ],
            'slots'         => [ 13, 8, '12', null ],
            'secret'        => [ 'abc', str_repeat( '0F', 32 ), str_repeat( '0f', 33 ), 5, "\n" ],
            'salt_fp'       => [ 'x', str_repeat( 'g', 64 ) ],
            'woo_cookie'    => [ 'a b', 'a=b', str_repeat( 'a', 129 ), 1, "a\n" ],
            'login_cookie'  => [ 'a;b', [] ],
            'woo_handler'   => [ 'A-B', str_repeat( 'a', 101 ), 3 ],
            'locale'        => [ 'a', 'zh-TW', str_repeat( 'a', 21 ) ],
            'lang_prefixes' => [ [ 'EN' ], [ '' ], [ 'a/b' ], [ 1 ], [ 'x' => 'en' ], array_fill( 0, 13, 'en' ), 'en' ],
            'cron_sources'  => [ [ 'host.example' ], [ '1' ], array_fill( 0, 5, '10.0.0.1' ), '10.0.0.1' ],
            'cf_ranges'     => [ [ '10.0.0.1' ], [ '10.0.0.0/1234' ], array_fill( 0, 17, '10.0.0.0/8' ) ],
            'tele_routes'   => [ [ 'pys' ], [ '/pys/v1' ], [ 'pys/v1/' ], [ 'PYS/v1' ], [ 'a/' . str_repeat( 'b', 95 ) ], array_fill( 0, 17, 'a/b' ) ],
            'tele_actions'  => [ [ 'a b' ], [ '' ], [ str_repeat( 'a', 65 ) ], array_fill( 0, 17, 'a' ) ],
            'paths'         => [ 'cart/', [ [ 'cart' ] ], [ [ 'basket', 'cart/', 0 ] ], [ [ 'cart', 'cart', 0 ] ], [ [ 'cart', '/cart/', 0 ] ], [ [ 'cart', 'Cart/', 0 ] ], [ [ 'cart', 'ca rt/', 0 ] ],
                [ [ 'cart', 'cart/', 2 ] ], [ [ 'cart', 'cart/', true ] ], [ [ 'cart', 'cart/', 0, 0 ] ], [ [ 'cart', 'a%20b/', 0 ] ], [ [ 'cart', str_repeat( 'a', 64 ) . '/', 0 ] ], [ [ 'cart', 5, 0 ] ],
                array_fill( 0, 13, [ 'cart', 'cart/', 0 ] ) ],
            'endpoints'     => [ 'order-pay', [ 'order_pay' => '' ], [ 'order_pay' => 'a/b' ], [ 'order_received' => 'A' ], [ 'order_received' => 5 ], [ 'order_received' => str_repeat( 'a', 65 ) ] ],
        ];
        $rejected = 0;
        foreach ( $invalid as $key => $values ) {
            foreach ( $values as $value ) {
                $store( array_merge( $payload, [ $key => $value ] ) );
                expect_same( null, Guard::readConfig( $dir ), 'Do not use a config.json where ' . $key . ' is ' . json_encode( $value ) );
                $rejected++;
            }
        }
        expect_same( true, $rejected > 80, 'Every field was checked' );
        foreach ( [ -1, 257 ] as $workers ) {
            $store( [ 'v' => 1, 'mode' => 'observe', 'workers' => $workers ] );
            expect_same( null, Guard::readConfig( $dir ), 'Do not use ' . $workers . ' workers when there are no slots to compare' );
        }
        // 上限值都接受。
        $store( array_merge( $payload, [ 'workers' => 256, 'slots' => 260, 'lang_prefixes' => array_map( static fn ( int $i ): string => 'l' . $i, range( 1, 12 ) ), 'paths' => array_fill( 0, 12, [ 'cart', 'cart/', 0 ] ),
            'cron_sources' => array_fill( 0, 4, '10.0.0.1' ), 'cf_ranges' => array_fill( 0, 16, '10.0.0.0/8' ), 'woo_cookie' => str_repeat( 'a', 128 ) ] ) );
        expect_same( 260, Guard::readConfig( $dir )['slots'] ?? null, 'Accept every limit' );

        // 資料夾與檔案的種類、權限、擁有者；guard.off 優先於一切。
        $store( $payload );
        expect_same( true, Guard::readConfig( $dir ) !== null, 'The fixture is valid again' );
        $owner = lstat( $dir )['uid'];
        $modes = static function ( array $fakes ) use ( $dir ): ?array {
            $GLOBALS['fake_stat'] = $fakes;
            try {
                return Guard::readConfig( $dir );
            } finally {
                $GLOBALS['fake_stat'] = [];
            }
        };
        set_static( 'separator', '/' );
        $private = [ $dir => [ 'mode' => 0040700 ], $file => [ 'mode' => 0100600 ] ];
        expect_same( true, $modes( $private ) !== null, 'Accept a private folder and file on POSIX' );
        foreach ( [
            'a symlinked folder'               => [ $dir => [ 'mode' => 0120777 ] ],
            'a private symlinked folder'       => [ $dir => [ 'mode' => 0120700 ] ],
            'a folder that others can read'    => [ $dir => [ 'mode' => 0040704 ] ],
            'a folder that the group can read' => [ $dir => [ 'mode' => 0040750 ] ],
            'a folder of another user'         => [ $dir => [ 'mode' => 0040700, 'uid' => $owner + 1 ] ],
            'everything of another user'       => [ $dir => [ 'mode' => 0040700, 'uid' => $owner + 1 ], $file => [ 'mode' => 0100600, 'uid' => $owner + 1 ] ],
            'a symlinked file'                 => [ $file => [ 'mode' => 0120777 ] ],
            'a private symlinked file'         => [ $file => [ 'mode' => 0120600 ] ],
            'a file that others can read'      => [ $file => [ 'mode' => 0100604 ] ],
            'a file that the group can write'  => [ $file => [ 'mode' => 0100620 ] ],
            'a file of another user'           => [ $file => [ 'mode' => 0100600, 'uid' => $owner + 1 ] ],
        ] as $label => $fakes ) {
            expect_same( null, $modes( $fakes + $private ), 'Do not use ' . $label );
        }
        set_static( 'separator', '\\' );
        expect_same( true, $modes( [ $dir => [ 'mode' => 0040777 ], $file => [ 'mode' => 0100666 ] ] ) !== null, 'Permission bits mean nothing on Windows' );
        set_static( 'separator', null );
        touch( $dir . '/guard.off' );
        expect_same( null, Guard::readConfig( $dir ), 'guard.off turns everything off' );
        unlink( $dir . '/guard.off' );
        unlink( $file );
        mkdir( $file );
        expect_same( null, Guard::readConfig( $dir ), 'A folder named config.json is not used' );
        rmdir( $file );
        $store( $payload );
        $cfg = Guard::readConfig( $dir );

        // ---------------------------------------------------------------- 標籤
        set_static( 'clock', static fn (): float => $now + 0.25 );
        $session = [ $payload['woo_cookie'] => woo_cookie( 't_0123456789', $now + 86400 ) ];
        $login = [ $payload['login_cookie'] => 'editor|' . ( $now + 86400 ) . '|' . str_repeat( 'A1', 21 ) . '|' . str_repeat( 'a', 64 ) ];
        $cart = [ 'woocommerce_items_in_cart' => '1', 'woocommerce_cart_hash' => 'abc' ];
        $label = static function ( string $line, array $options = [] ) use ( $cfg, $config ): array {
            [ $method, $uri ] = explode( ' ', $line, 2 );
            parse_str( explode( '?', $uri, 2 )[1] ?? '', $get );
            $server = [ 'REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri, 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '198.51.100.7',
                'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 Version/18.6 Mobile/15E148 Safari/604.1' ];
            return Guard::labels( [ 'server' => array_merge( $server, $options['server'] ?? [] ), 'cookie' => $options['cookie'] ?? [], 'get' => $get, 'post' => $options['post'] ?? [],
                'entry' => $options['entry'] ?? '' ], $options['exit'] ?? 'miss', $options['detail'] ?? null, array_merge( $cfg, $options['cfg'] ?? [] ), array_merge( $config, $options['config'] ?? [] ) );
        };
        $ajax = static fn ( string $action, array $more = [] ): array => array_merge( [ 'entry' => 'ajax', 'exit' => 'entry', 'post' => [ 'action' => $action ] ], $more );
        $from = static fn ( string $address ): array => [ 'exit' => 'cron', 'entry' => 'cron', 'server' => [ 'REMOTE_ADDR' => $address ] ];
        $thanks = [ 'server' => [ 'HTTP_REFERER' => 'https://www.example.com/checkout/order-received/123/?key=wc_order_a' ] ];
        $checked = 0;
        // 每一列：請求、類別 c、旗標 fl、路徑種類 pk、參數名稱 q、路徑形狀 lp（null 表示與請求的路徑相同）、其他條件、其他欄位的預期值。
        $rows = [
            // 一般頁面與網址參數
            [ 'GET /', 'anon', '-', 'home', '-', null ],
            [ 'HEAD /', 'anon', '-', 'home', '-', null, [], [ 'm' => 'HEAD' ] ],
            [ 'GET /?utm_source=fb&utm_medium=paid&fbclid=IwAR0abc', 'anon', '-', 'home', 'fbclid,utm_medium,utm_source', '/' ],
            [ 'GET /?mytrack=1', 'anon', '-', 'home', 'mytrack', '/' ],
            [ 'GET /?x=8151', 'anon', 'Q', 'home', '?x', '/', [ 'exit' => 'query' ], [ 'r' => 'query' ] ],
            [ 'GET /en/', 'anon', '-', 'home', '-', null ],
            [ 'GET /en', 'anon', '-', 'home', '-', null ],
            [ 'GET /ja/?ref=abc', 'anon', 'Q', 'home', '?ref', '/ja/' ],
            [ 'GET /fr/', 'anon', '-', 'other', '-', null ],
            [ 'GET /index.php', 'anon', '-', 'home', '-', null ],
            [ 'GET /?p=12', 'anon', '-', 'post', 'p', '/' ],
            [ 'GET /?page_id=12', 'anon', '-', 'page', 'page_id', '/' ],
            [ 'GET /?s=%E9%A6%99%E7%9A%82&post_type=product', 'anon', '-', 'search', 'post_type,s', '/' ],
            [ 'GET /search/soap/', 'anon', '-', 'search', '-', '/search/:s/' ],
            [ 'GET /en/search/%E7%8E%8B%E5%B0%8F%E6%98%8E%200912/page/2/', 'anon', '-', 'search', '-', '/en/search/:s/page/2/' ],
            [ 'GET /research/soap/', 'anon', '-', 'other', '-', null ],
            [ 'GET /search/', 'anon', '-', 'other', '-', null ],
            [ 'GET /shop/', 'anon', '-', 'shop', '-', null ],
            [ 'GET /shop', 'anon', '-', 'shop', '-', null ],
            [ 'GET /shop/page/2/', 'anon', '-', 'shop', '-', null ],
            [ 'GET /shop/page/2/x/', 'anon', '-', 'other', '-', null ],
            [ 'GET /shop/soap/', 'anon', '-', 'other', '-', null ],
            [ 'GET /shop/?orderby=price', 'anon', '-', 'shop', 'orderby', '/shop/' ],
            [ 'GET /shop/?orderby=popularity&x=81', 'anon', 'Q', 'shop', '?x,orderby', '/shop/' ],
            [ 'GET /shop/?filter_color=red&query_type_color=or&min_price=1&max_price=9&rating_filter=5', 'anon', '-', 'shop', 'filter_color,max_price,min_price,query_type_color,rating_filter', '/shop/' ],
            [ 'GET /product/soap/', 'anon', '-', 'product', '-', null ],
            [ 'GET /product/soap/?attribute_pa_scent=lavender', 'anon', '-', 'product', 'attribute_pa_scent', '/product/soap/' ],
            [ 'GET /product/soap/?openExternalBrowser=1', 'anon', 'Q', 'product', '?openExternalBrowser', '/product/soap/' ],
            [ 'GET /product/soap/?utm_source=fb&campaign_id=120211&ad_id=120219', 'anon', 'Q', 'product', '?ad_id,?campaign_id,utm_source', '/product/soap/' ],
            [ 'GET /product/soap/?coupon=SAVE10', 'anon', 'Q', 'product', '?coupon', '/product/soap/' ],
            [ 'GET /product/soap/?e-page-abc123=2', 'anon', 'Q', 'product', '?e-page-abc123', '/product/soap/' ],
            [ 'GET /about/?product-page=2', 'anon', '-', 'other', 'product-page', '/about/' ],
            [ 'GET /product/soap/?_=1734250000', 'anon', 'Q', 'product', '?_', '/product/soap/' ],
            [ 'GET /shop/?product=abc-soap', 'anon', '-', 'shop', 'product', '/shop/' ],
            [ 'GET /product/%E9%A6%99%E7%9A%82/', 'anon', '-', 'product', '-', '/product/香皂/' ],
            [ 'GET /PRODUCT/Soap/', 'anon', '-', 'product', '-', null, [ 'exit' => 'path' ], [ 'r' => 'path' ] ],
            [ 'GET /%70roduct/soap/', 'anon', '-', 'product', '-', '/product/soap/' ],
            [ 'GET /%65n/product/soap/', 'anon', '-', 'product', '-', '/en/product/soap/' ],
            [ 'GET /product-category/soap/?orderby=price-desc', 'anon', '-', 'category', 'orderby', '/product-category/soap/' ],
            [ 'GET /product-tag/gift/', 'anon', '-', 'tag', '-', null ],
            [ 'GET /cart/', 'anon', '-', 'cart', '-', null ],
            [ 'GET /ja/cart/', 'anon', '-', 'cart', '-', null ],
            [ 'GET /en/ja/cart/', 'anon', '-', 'other', '-', null ],
            [ 'GET /cart-notes/', 'anon', '-', 'other', '-', null ],
            [ 'GET /checkout/', 'anon', 'C', 'checkout', '-', null, [ 'cookie' => $cart ], [ 'hv' => '-' ] ],
            [ 'GET /my-account/orders/', 'anon', '-', 'account', '-', null ],
            [ 'GET /about-us/', 'anon', '-', 'other', '-', null ],
            [ 'GET /2026/12/hello/', 'anon', '-', 'other', '-', '/:n/12/hello/' ],
            [ 'GET /?author=1', 'anon', '-', 'home', 'author', '/' ],
            [ 'GET /?doing_wp_cron=1766102400.1', 'anon', '-', 'home', 'doing_wp_cron', '/' ],
            [ 'GET https://www.example.com/cart/?x=1', 'anon', 'Q', 'cart', '?x', '/cart/' ],

            // 加入購物車
            [ 'GET /?add-to-cart=58', 'anon', 'A', 'home', 'add-to-cart', '/' ],
            [ 'POST /product/soap/', 'anon', 'A', 'product', '-', null, [ 'exit' => 'post', 'post' => [ 'add-to-cart' => '58', 'quantity' => '1' ] ], [ 'r' => 'post', 'm' => 'POST' ] ],
            [ 'POST /?wc-ajax=add_to_cart', 'anon', 'A', 'wc-ajax:add_to_cart', 'wc-ajax', '/', [ 'exit' => 'post', 'post' => [ 'product_id' => '58' ] ] ],
            [ 'POST /wp-json/wc/store/v1/cart/add-item', 'anon', 'NA', 'rest:wc/store/v1/cart', '-', null, [ 'exit' => 'method', 'server' => [ 'HTTP_X_WP_NONCE' => 'a1b2c3' ] ], [ 'r' => 'method' ] ],
            [ 'POST /wp-json/wc/store/cart/add-item', 'anon', 'A', 'rest:wc/store', '-', null ],
            [ 'POST /wp-json/wc/store/v1/cart/remove-item', 'anon', '-', 'rest:wc/store/v1/cart', '-', null ],

            // wc-ajax、REST
            [ 'GET /?wc-ajax=get_refreshed_fragments', 'anon', 'C', 'wc-ajax:get_refreshed_fragments', 'wc-ajax', '/', [ 'exit' => 'fragments', 'detail' => 'cookie', 'cookie' => $cart ], [ 'r' => 'fragments:cookie' ] ],
            [ 'POST /?wc-ajax=get_refreshed_fragments', 'anon', '-', 'wc-ajax:get_refreshed_fragments', 'wc-ajax', '/', [ 'exit' => 'fragments', 'detail' => 'miss' ], [ 'r' => 'fragments:miss' ] ],
            [ 'GET /?wc-ajax=%25%25endpoint%25%25', 'anon', '-', 'wc-ajax:endpoint', 'wc-ajax', '/' ],
            [ 'GET /?wc-ajax[]=x', 'anon', '-', 'home', 'wc-ajax[]', '/' ],
            [ 'GET /wp-json/', 'anon', '-', 'rest:-', '-', null ],
            [ 'GET /wp-json', 'anon', '-', 'rest:-', '-', null ],
            [ 'GET /wp-json/wp/v2/posts/12?_fields=id&_embed=1', 'anon', '-', 'rest:wp/v2/posts', '_embed,_fields', '/wp-json/wp/v2/posts/12' ],
            [ 'GET /en/wp-json/wp/v2/users', 'anon', '-', 'rest:wp/v2/users', '-', null ],
            [ 'GET /wp-json/wc/store/v1/products?per_page=100', 'anon', '-', 'rest:wc/store/v1/products', 'per_page', '/wp-json/wc/store/v1/products' ],
            [ 'GET /?rest_route=/wc/store/v1/products&per_page=100', 'anon', '-', 'rest:wc/store/v1/products', 'per_page,rest_route', '/' ],
            [ 'GET /wp-json/oembed/1.0/embed', 'anon', '-', 'rest:oembed/10', '-', null ],
            [ 'POST /wp-json/wc/store/v1/checkout', 'anon', 'N', 'rest:wc/store/v1/checkout', '-', null, [ 'server' => [ 'HTTP_X_WP_NONCE' => 'x' ] ] ],
            [ 'POST /wp-json/wc/store/v1/checkout', 'cust', 'S', 'rest:wc/store/v1/checkout', '-', null, [ 'cookie' => $session ], [ 'hv' => 'valid' ] ],
            [ 'POST /wp-json/contact-form-7/v1/contact-forms/5/feedback', 'cb:s', '-', 'rest:contact-form-7/v1/contact-forms', '-', null ],

            // 遙測：REST、admin-ajax、設定的清單
            [ 'POST /wp-json/pys/v1/events', 'tele', '-', 'rest:pys/v1/events', '-', null ],
            [ 'POST /wp-json/pys-facebook/v1/event', 'tele', '-', 'rest:pys-facebook/v1/event', '-', null ],
            [ 'POST /wp-json/pys-openai/v1/event/', 'tele', '-', 'rest:pys-openai/v1/event', '-', null ],
            [ 'PUT /wp-json/pys-facebook/v1/event', 'tele', '-', 'rest:pys-facebook/v1/event', '-', null ],
            [ 'POST /en/wp-json/pys-facebook/v1/event', 'tele', '-', 'rest:pys-facebook/v1/event', '-', null ],
            [ 'POST /?rest_route=/pys-facebook/v1/event', 'tele', '-', 'rest:pys-facebook/v1/event', 'rest_route', '/' ],
            [ 'POST /?rest_route=%2FPYS-Facebook%2Fv1%2Fevent%2F', 'tele', '-', 'rest:pys-facebook/v1/event', 'rest_route', '/' ],
            [ 'GET /wp-json/pys-facebook/v1/event', 'anon', '-', 'rest:pys-facebook/v1/event', '-', null ],
            [ 'HEAD /wp-json/pys-facebook/v1/event', 'anon', '-', 'rest:pys-facebook/v1/event', '-', null ],
            [ 'OPTIONS /wp-json/pys-facebook/v1/event', 'anon', '-', 'rest:pys-facebook/v1/event', '-', null ],
            [ 'POST /wp-json/pys-facebook/v1/settings', 'cb:s', '-', 'rest:pys-facebook/v1/settings', '-', null ],
            [ 'POST /wp-json/pysx/v1/event', 'cb:s', '-', 'rest:pysx/v1/event', '-', null ],
            [ 'POST /wp-json/pys-facebook/event', 'cb:s', '-', 'rest:pys-facebook/event', '-', null ],
            [ 'POST /wp-json/pys-facebook/v1/event', 'tele', 'S', 'rest:pys-facebook/v1/event', '-', null, [ 'cookie' => $session ], [ 'hv' => 'valid' ] ],
            [ 'POST /wp-json/pys-facebook/v1/event', 'tele:nonce', 'N', 'rest:pys-facebook/v1/event', '-', null, [ 'server' => [ 'HTTP_X_WP_NONCE' => 'x' ] ] ],
            [ 'POST /wp-json/pys-facebook/v1/event', 'tele', '-', 'rest:pys-facebook/v1/event', '-', null, [ 'server' => [ 'HTTP_X_WP_NONCE' => '' ] ] ],
            [ 'POST /wp-json/pys-facebook/v1/event', 'tele:buy', '-', 'rest:pys-facebook/v1/event', '-', null, [ 'post' => [ 'event' => 'Purchase' ] ] ],
            [ 'POST /wp-json/pys-facebook/v1/event', 'tele:buy', 'N', 'rest:pys-facebook/v1/event', '-', null, [ 'post' => [ 'event' => 'purchase' ], 'server' => [ 'HTTP_X_WP_NONCE' => 'x' ] ] ],
            [ 'POST /wp-json/pys-facebook/v1/event', 'tele', '-', 'rest:pys-facebook/v1/event', '-', null, [ 'post' => [ 'event' => 'PageView', 'woo_order' => '0', 'edd_order' => '', 'order_key' => '' ] ] ],
            [ 'POST /wp-json/pys-facebook/v1/event', 'tele:buy', '-', 'rest:pys-facebook/v1/event', '-', null, [ 'post' => [ 'event' => 'Custom', 'woo_order' => '812' ] ] ],
            [ 'POST /wp-json/pys-facebook/v1/event', 'tele:buy', '-', 'rest:pys-facebook/v1/event', '-', null, [ 'post' => [ 'edd_order' => '9' ] ] ],
            [ 'POST /wp-json/pys-facebook/v1/event', 'tele:buy', '-', 'rest:pys-facebook/v1/event', '-', null, [ 'post' => [ 'order_key' => 'wc_order_a' ] ] ],
            [ 'POST /wp-json/pys-facebook/v1/event', 'tele:buy', '-', 'rest:pys-facebook/v1/event', '-', null, $thanks ],
            [ 'POST /wp-json/pys-facebook/v1/event', 'tele:buy', '-', 'rest:pys-facebook/v1/event', '-', null, [ 'server' => [ 'HTTP_REFERER' => 'https://www.example.com/en/checkout/order-received/123/' ] ] ],
            [ 'POST /wp-json/pys-facebook/v1/event', 'tele', '-', 'rest:pys-facebook/v1/event', '-', null, [ 'server' => [ 'HTTP_REFERER' => 'https://www.example.com/product/soap/?x=/order-received/' ] ] ],
            [ 'POST /wp-admin/admin-ajax.php', 'tele', '-', 'ajax:pys_api_event', '-', null, $ajax( 'pys_api_event' ), [ 'r' => 'entry:ajax' ] ],
            [ 'POST /wp-admin/admin-ajax.php', 'tele', '-', 'ajax:pys_openai_api_event', '-', null, $ajax( 'pys_openai_api_event' ) ],
            [ 'POST /wp-admin/admin-ajax.php', 'tele', '-', 'ajax:pys_pinterest_api_event', '-', null, $ajax( 'pys_pinterest_api_event' ) ],
            [ 'POST /wp-admin/admin-ajax.php?action=pys_api_event', 'tele', '-', 'ajax:pys_api_event', 'action', '/wp-admin/admin-ajax.php', [ 'entry' => 'ajax', 'exit' => 'entry' ] ],
            [ 'POST /wp-admin/admin-ajax.php', 'tele:buy', '-', 'ajax:pys_api_event', '-', null, $ajax( 'pys_api_event', [ 'post' => [ 'action' => 'pys_api_event', 'event' => 'Purchase' ] ] ) ],
            [ 'GET /wp-admin/admin-ajax.php?action=pys_api_event', 'anon', '-', 'ajax:pys_api_event', 'action', '/wp-admin/admin-ajax.php', [ 'entry' => 'ajax', 'exit' => 'entry' ] ],
            [ 'POST /wp-admin/admin-ajax.php', 'anon', '-', 'ajax:pys_get_gdpr_filters_values', '-', null, $ajax( 'pys_get_gdpr_filters_values' ) ],
            [ 'POST /wp-json/metorik/v1/track', 'tele', '-', 'rest:metorik/v1/track', '-', null ],
            [ 'POST /wp-json/metorik/v1/track/x', 'cb:s', '-', 'rest:metorik/v1/track', '-', null ],
            [ 'GET /wp-json/metorik/v1/track', 'anon', '-', 'rest:metorik/v1/track', '-', null ],
            [ 'POST /wp-admin/admin-ajax.php', 'tele', '-', 'ajax:fbe_track', '-', null, $ajax( 'Fbe_Track' ) ],
            [ 'POST /wp-admin/admin-ajax.php', 'anon', '-', 'ajax:fbe_track', '-', null, $ajax( 'fbe_track' ) ],

            // Action Scheduler 的非同步執行器帶著訪客的 cookie，仍然是 bg
            [ 'POST /wp-admin/admin-ajax.php?action=as_async_request_queue_runner&nonce=1a2b', 'bg', 'SQ', 'ajax:as_async_request_queue_runner', '?nonce,action', '/wp-admin/admin-ajax.php', [ 'entry' => 'ajax', 'exit' => 'entry', 'cookie' => $session ] ],

            // 回呼：名稱在清單內（x）與只有形狀像（s）
            [ 'GET /?wc-api=wc_gateway_linepay_handler&orderId=1', 'cb:x', 'Q', 'wc-api:wc_gateway_linepay_handler', '?orderId,wc-api', '/' ],
            [ 'GET /?wc-api=WC_Gateway_LinePay_Handler', 'cb:x', '-', 'wc-api:wc_gateway_linepay_handler', 'wc-api', '/' ],
            [ 'GET /wc-api/wc_gateway_linepay_handler', 'cb:x', '-', 'wc-api:wc_gateway_linepay_handler', '-', null ],
            [ 'POST /en/wc-api/wc_gateway_linepay_handler/', 'cb:x', '-', 'wc-api:wc_gateway_linepay_handler', '-', null ],
            [ 'POST /?wc-api=woocommerce_api_ys_payuni_notify', 'cb:x', '-', 'wc-api:woocommerce_api_ys_payuni_notify', 'wc-api', '/' ],
            [ 'POST /?wc-api=ys_shopline_return', 'cb:x', '-', 'wc-api:ys_shopline_return', 'wc-api', '/' ],
            [ 'POST /?wc-api=WC_Gateway_ECPay', 'cb:s', '-', 'wc-api:wc_gateway_ecpay', 'wc-api', '/' ],
            [ 'GET /?x=1&wc-api=x', 'cb:s', 'Q', 'wc-api:x', '?x,wc-api', '/' ],
            [ 'GET /wc-api/x/', 'cb:s', '-', 'wc-api:x', '-', null ],
            [ 'GET /wc-api/', 'anon', '-', 'other', '-', null ],
            [ 'POST /wp-json/x/v1/notify', 'cb:s', '-', 'rest:x/v1/notify', '-', null ],
            [ 'GET /wp-json/x/v1/notify', 'anon', '-', 'rest:x/v1/notify', '-', null ],
            [ 'DELETE /wp-json/x/v1/items/3', 'cb:s', '-', 'rest:x/v1/items', '-', null, [], [ 'm' => 'DELETE' ] ],
            [ 'GET /checkout/thankyou/?ys_ec_session_check=1', 'cb:s', '-', 'checkout', 'ys_ec_session_check', '/checkout/thankyou/' ],
            [ 'GET /?download_file=12&order=wc_order_a&email=a%40example.com&key=b', 'cb:s', '-', 'home', 'download_file,email,key,order', '/' ],
            [ 'POST /wp-json/x/v1/notify', 'cb:s', 'S', 'rest:x/v1/notify', '-', null, [ 'cookie' => $session ], [ 'hv' => 'valid' ] ],

            // 顧客、登入、YS CART
            [ 'GET /cart/', 'cust', 'S', 'cart', '-', null, [ 'cookie' => $session + $cart ], [ 'hv' => 'valid' ] ],
            [ 'GET /', 'cust', 'SL', 'home', '-', null, [ 'cookie' => $login + $session, 'exit' => 'cookie' ], [ 'hv' => 'valid', 'r' => 'cookie' ] ],
            [ 'GET /', 'cust', 'S', 'home', '-', null, [ 'cookie' => [ $payload['woo_cookie'] => 'x' ] ], [ 'hv' => 'malformed' ] ],
            [ 'GET /', 'cust', 'S', 'home', '-', null, [ 'cookie' => [ 'wp_woocommerce_session_x' => '1' ] ], [ 'hv' => 'forged' ] ],
            [ 'GET /', 'cust', 'S', 'home', '-', null, [ 'cookie' => [ 'wp_woocommerce_session_x' => '1' ] + $session ], [ 'hv' => 'valid' ] ],
            [ 'GET /', 'cust', 'S', 'home', '-', null, [ 'cookie' => $session + [ 'wp_woocommerce_session_x' => '1' ] ], [ 'hv' => 'valid' ] ],
            [ 'GET /', 'cust', 'S', 'home', '-', null, [ 'cookie' => [ $payload['woo_cookie'] => [ 'x' ] ] ], [ 'hv' => 'malformed' ] ],
            [ 'GET /', 'login', 'L', 'home', '-', null, [ 'cookie' => $login, 'exit' => 'cookie' ], [ 'hv' => '-' ] ],
            [ 'GET /', 'login', 'L', 'home', '-', null, [ 'cookie' => [ 'wordpress_logged_in_other' => reset( $login ) ] ] ],
            [ 'GET /', 'anon', 'L', 'home', '-', null, [ 'cookie' => [ 'wordpress_logged_in_x' => '1' ] ] ],
            [ 'GET /', 'anon', 'CL', 'home', '-', null, [ 'cookie' => [ 'wordpress_logged_in_x' => '1' ] + $cart ] ],
            [ 'GET /wp-login.php?redirect_to=%2F', 'login', '-', 'login', 'redirect_to', '/wp-login.php' ],
            [ 'POST /wp-login.php', 'login', '-', 'login', '-', null, [ 'exit' => 'post', 'post' => [ 'log' => 'a' ] ] ],
            [ 'GET /shop/', 'yscart', 'Y', 'shop', '-', null, [ 'cookie' => [ 'ys_ec_session' => 'abc' ] ] ],
            [ 'GET /shop/', 'login', 'LY', 'shop', '-', null, [ 'cookie' => [ 'ys_ec_session' => 'abc' ] + $login ] ],

            // 付款完成與付款頁
            [ 'GET /checkout/order-received/123/?key=wc_order_AbC', 'return', 'R', 'checkout', 'key', '/checkout/order-received/123/' ],
            [ 'GET /checkout/order-received/81234/?key=wc_order_AbC', 'return', 'R', 'checkout', 'key', '/checkout/order-received/:n/' ],
            [ 'GET /checkout/order-pay/123/?pay_for_order=true&key=wc_order_AbC', 'return', 'R', 'checkout', 'key,pay_for_order', '/checkout/order-pay/123/' ],
            [ 'GET /en/checkout/order-received/123/?key=wc_order_AbC', 'return', 'R', 'checkout', 'key', '/en/checkout/order-received/123/' ],
            [ 'GET /?page_id=9&order-received=123&key=wc_order_AbC', 'return', 'R', 'page', 'key,order-received,page_id', '/' ],
            [ 'GET /checkout/order-received/123/?key=wc_order_AbC', 'cust', 'SR', 'checkout', 'key', '/checkout/order-received/123/', [ 'cookie' => $session ] ],
            [ 'GET /checkout/order-received/123/', 'anon', '-', 'checkout', '-', null ],
            [ 'GET /checkout/order-received/123/?key=abc', 'anon', '-', 'checkout', 'key', '/checkout/order-received/123/' ],
            [ 'GET /checkout/order-received/abc/?key=wc_order_AbC', 'anon', '-', 'checkout', 'key', '/checkout/order-received/abc/' ],
            [ 'GET /checkout/order-received/?key=wc_order_AbC', 'anon', '-', 'checkout', 'key', '/checkout/order-received/' ],
            [ 'GET /?order-received[]=1&key=wc_order_AbC', 'anon', '-', 'home', 'key,order-received[]', '/' ],

            // 排程、已經送出標頭、預載
            [ 'POST /wp-cron.php?doing_wp_cron=1766102400.5', 'cron:int', '-', 'cron', 'doing_wp_cron', '/wp-cron.php', $from( '10.169.0.69' ), [ 'r' => 'cron', 'st' => 'priv', 'ip' => '10.169.0.69' ] ],
            [ 'GET /wp-cron.php', 'cron:int', '-', 'cron', '-', null, $from( '203.0.113.200' ), [ 'st' => 'pub', 'ip' => '-' ] ],
            [ 'GET /wp-cron.php', 'cron:lo', '-', 'cron', '-', null, $from( '127.0.0.1' ), [ 'st' => 'lo', 'ip' => '127.0.0.1' ] ],
            [ 'GET /wp-cron.php', 'cron:lo', '-', 'cron', '-', null, $from( '::1' ), [ 'st' => 'lo', 'ip' => '::1' ] ],
            [ 'GET /wp-cron.php', 'cron:priv', '-', 'cron', '-', null, $from( '192.168.1.2' ), [ 'st' => 'priv', 'ip' => '192.168.1.2' ] ],
            [ 'GET /wp-cron.php', 'cron:priv', '-', 'cron', '-', null, $from( '::ffff:10.0.0.9' ), [ 'st' => 'priv', 'ip' => '10.0.0.9' ] ],
            [ 'GET /wp-cron.php', 'cron:pub', '-', 'cron', '-', null, $from( '198.51.100.9' ), [ 'st' => 'pub', 'ip' => '-' ] ],
            [ 'GET /wp-cron.php', 'cron:pub', '-', 'cron', '-', null, $from( '104.16.1.1' ), [ 'st' => 'cf', 'ip' => '-' ] ],
            [ 'GET /wp-cron.php', 'cron:pub', '-', 'cron', '-', null, $from( '' ), [ 'st' => '-', 'ip' => '-', 'src' => '-' ] ],
            [ 'GET /', 'count', 'S', 'home', '-', null, [ 'exit' => 'sent', 'cookie' => $session ], [ 'r' => 'sent' ] ],
            [ 'GET /', 'preload:valid', '-', 'home', '-', null, [ 'exit' => 'preload', 'detail' => 'valid' ], [ 'r' => 'preload' ] ],
            [ 'GET /', 'preload:forged', '-', 'home', '-', null, [ 'exit' => 'preload', 'detail' => 'forged' ] ],
            [ 'GET /', 'preload:unknown', '-', 'home', '-', null, [ 'exit' => 'preload', 'detail' => 'unknown' ] ],
            [ 'GET /', 'preload:unknown', '-', 'home', '-', null, [ 'exit' => 'preload', 'detail' => "x\ty" ] ],

            // 其他入口
            [ 'POST /xmlrpc.php', 'anon', '-', 'xmlrpc', '-', null, [ 'entry' => 'xmlrpc', 'exit' => 'entry' ], [ 'r' => 'entry:xmlrpc' ] ],
            [ 'POST /wp-comments-post.php', 'anon', '-', 'comment', '-', null, [ 'exit' => 'post' ] ],
            [ 'GET /wp-admin/', 'anon', '-', 'admin', '-', null, [ 'entry' => 'admin', 'exit' => 'entry' ], [ 'r' => 'entry:admin' ] ],
            [ 'GET /wp-admin/edit.php?post_type=product', 'anon', '-', 'admin', 'post_type', '/wp-admin/edit.php', [ 'entry' => 'admin', 'exit' => 'entry' ] ],
            [ 'GET /wp-admin/admin-post.php', 'anon', '-', 'admin', '-', null, [ 'entry' => 'admin', 'exit' => 'entry' ] ],
            [ 'GET /', 'anon', '-', 'home', '-', null, [ 'exit' => 'entry', 'entry' => 'shortinit' ], [ 'r' => 'entry:shortinit' ] ],
            [ 'GET /', 'anon', '-', 'home', '-', null, [ 'exit' => 'env' ], [ 'r' => 'env' ] ],
            [ 'GET /wp-admin/admin-ajax.php', 'anon', '-', 'ajax:-', '-', null, [ 'entry' => 'ajax', 'exit' => 'entry' ] ],
            [ 'POST /wp-admin/admin-ajax.php', 'login', 'L', 'ajax:heartbeat', '-', null, $ajax( 'heartbeat', [ 'cookie' => $login ] ) ],
            [ 'POST /wp-admin/admin-ajax.php', 'anon', '-', 'ajax:a_b_script_c', '-', null, $ajax( "a b<script>\tc" ) ],
            [ 'POST /wp-admin/admin-ajax.php', 'anon', '-', 'ajax:' . str_repeat( 'g', 40 ), '-', null, $ajax( str_repeat( 'G', 60 ) ) ],
            [ 'GET /wp-admin/admin-ajax.php?action[]=x', 'anon', '-', 'ajax:-', 'action[]', '/wp-admin/admin-ajax.php', [ 'entry' => 'ajax', 'exit' => 'entry' ] ],
            // 名稱的位置是權杖、電子郵件或號碼
            [ 'GET /wp-json/myhook/aB3dE5gH7jK9mN1pQ3sTuV5wX7yZ9aBc', 'anon', '-', 'rest:myhook/:t', '-', '/wp-json/myhook/:t' ],
            [ 'GET /?rest_route=/MyHook/aB3dE5gH7jK9mN1pQ3sTuV5wX7yZ9aBc', 'anon', '-', 'rest:myhook/:t', 'rest_route', '/' ],
            [ 'GET /wp-json/tg/v1/123456789:AAEhBOweik6ad9r_QXMENQjcrGbqCr4K-bc', 'anon', '-', 'rest:tg/v1/:t', '-', '/wp-json/tg/v1/:t' ],
            [ 'GET /wp-json/myhook/ann%40example.com', 'anon', '-', 'rest:myhook/:e', '-', '/wp-json/myhook/:e' ],
            [ 'GET /wp-json/myhook%3Fkey%3Dab12', 'anon', '-', 'rest:myhook', '-', '/wp-json/myhook:q' ],
            [ 'GET /wc-api/aB3dE5gH7jK9mN1pQ3sT/', 'cb:s', '-', 'wc-api::t', '-', '/wc-api/:t/' ],
            [ 'POST /wp-admin/admin-ajax.php', 'anon', '-', 'ajax::e', '-', null, $ajax( 'ann.lee@example.com' ) ],
            [ 'GET /?wc-ajax=aB3dE5gH7jK9mN1pQ3sT', 'anon', '-', 'wc-ajax::t', 'wc-ajax', '/' ],
            // 大小寫不同的同一個端點；只靠大小寫認得出來的權杖
            [ 'GET /WP-JSON/Shop/V1/Items/7', 'anon', '-', 'rest:shop/v1/items', '-', null ],
            [ 'GET /WC-API/Pay_Return/', 'cb:s', '-', 'wc-api:pay_return', '-', null ],
            [ 'GET /wp-json/shop/v1/AbCdEfGhIj', 'anon', '-', 'rest:shop/v1/:t', '-', '/wp-json/shop/v1/:t' ],
            [ 'GET /wc-api/AbCdEfGhIj/', 'cb:s', '-', 'wc-api::t', '-', '/wc-api/:t/' ],

            // 固定檔案與掃描
            [ 'GET /robots.txt', 'anon', '-', 'robots', '-', null ],
            [ 'GET /?robots=1', 'anon', '-', 'robots', 'robots', '/' ],
            [ 'GET /sitemap_index.xml', 'anon', '-', 'sitemap', '-', null ],
            [ 'GET /product-sitemap1.xml', 'anon', '-', 'sitemap', '-', null ],
            [ 'GET /wp-sitemap-posts-product-1.xml', 'anon', '-', 'sitemap', '-', null ],
            [ 'GET /main-sitemap.xsl', 'anon', '-', 'sitemap', '-', null ],
            [ 'GET /sitemap.xml.gz', 'anon', '-', 'sitemap', '-', null ],
            [ 'GET /?sitemap=posts', 'anon', '-', 'sitemap', 'sitemap', '/' ],
            [ 'GET /feed/', 'anon', '-', 'feed', '-', null ],
            [ 'GET /comments/feed/', 'anon', '-', 'feed', '-', null ],
            [ 'GET /product/soap/feed/atom/', 'anon', '-', 'feed', '-', null ],
            [ 'GET /?feed=rss2', 'anon', '-', 'feed', 'feed', '/' ],
            [ 'GET /feedback/', 'anon', '-', 'other', '-', null ],
            [ 'GET /favicon.ico', 'anon', '-', 'static', '-', null ],
            [ 'GET /wp-content/uploads/2026/01/a-300x300.jpg', 'anon', '-', 'static', '-', '/wp-content/uploads/:n/01/a-300x300.jpg' ],
            [ 'GET /missing.css?ver=6', 'anon', '-', 'static', 'ver', '/missing.css' ],
            [ 'GET /.env', 'anon', '-', 'scan', '-', null ],
            [ 'GET /.git/config', 'anon', '-', 'scan', '-', null ],
            [ 'GET /wp-config.php.bak', 'anon', '-', 'scan', '-', null ],
            [ 'GET /backup.sql', 'anon', '-', 'scan', '-', null ],
            [ 'GET /wp-content/debug.log', 'anon', '-', 'scan', '-', null ],
            [ 'GET /vendor/phpunit/phpunit/src/Util/PHP/eval-stdin.php', 'anon', '-', 'scan', '-', null ],
            [ 'GET /wp-content/plugins/pay/notify.php', 'anon', '-', 'scan', '-', null ],
            // 外掛自己的 .php 端點（執行中的就是它）不是掃描
            [ 'POST /wp-content/plugins/pay/notify.php?a=1', 'anon', 'Q', 'other', '?a', '/wp-content/plugins/pay/notify.php', [ 'server' => [ 'SCRIPT_NAME' => '/wp-content/plugins/pay/notify.php' ] ] ],
            // index.php 的備份與變形、它後面的隱藏檔案；index.php 後面接路徑是 WordPress 的固定網址
            [ 'GET /index.php.bak', 'anon', '-', 'scan', '-', null ],
            [ 'GET /index.php~', 'anon', '-', 'scan', '-', null ],
            [ 'GET /index.php5', 'anon', '-', 'scan', '-', null ],
            [ 'GET /index.phps', 'anon', '-', 'scan', '-', null ],
            [ 'GET /old/index.php_old', 'anon', '-', 'scan', '-', null ],
            [ 'GET /index.php/.env', 'anon', '-', 'scan', '-', null ],
            [ 'GET /index.php/about/', 'anon', '-', 'other', '-', null ],
            [ 'GET /old/index.php', 'anon', '-', 'other', '-', null ],
            [ 'GET /wp-content/plugins/pay/notify.php.bak', 'anon', '-', 'scan', '-', null, [ 'server' => [ 'SCRIPT_NAME' => '/wp-content/plugins/pay/notify.php' ] ] ],
            [ 'GET /wp-content/plugins/pay/notify.php/return', 'anon', '-', 'other', '-', null, [ 'server' => [ 'SCRIPT_NAME' => '/wp-content/plugins/pay/notify.php' ] ] ],
            [ 'GET /.well-known/assetlinks.json', 'anon', '-', 'other', '-', null ],
            [ 'GET /.well-knownx/a', 'anon', '-', 'scan', '-', null ],

            // 標頭的旗標
            [ 'GET /', 'anon', 'H', 'home', '-', null, [ 'exit' => 'header', 'server' => [ 'HTTP_RANGE' => 'bytes=0-1' ] ], [ 'r' => 'header' ] ],
            [ 'GET /', 'anon', 'H', 'home', '-', null, [ 'server' => [ 'HTTP_IF_RANGE' => '"a"' ] ] ],
            [ 'GET /', 'anon', 'X', 'home', '-', null, [ 'server' => [ 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest' ] ] ],
            [ 'GET /?x=1&add-to-cart=2', 'cust', 'SLYNQAHX', 'home', '?x,add-to-cart', '/', [ 'cookie' => $session + $login + $cart + [ 'ys_ec_session' => '1' ],
                'server' => [ 'HTTP_X_WP_NONCE' => 'n', 'HTTP_RANGE' => 'bytes=0-1', 'HTTP_X_REQUESTED_WITH' => 'com.example' ] ] ],

            // 參數名稱：排序、數量、長度、陣列、空段落
            [ 'GET /?b=1&a=2&b=3', 'anon', 'Q', 'home', '?a,?b', '/' ],
            [ 'GET /?k=1&j=1&i=1&h=1&g=1&f=1&e=1&d=1&c=1&utm_source=x', 'anon', 'Q', 'home', '?c,?d,?e,?f,?g,?h,?i,?j', '/' ],
            [ 'GET /?abcdefghijklmnopqrstuvwxyz=1', 'anon', 'Q', 'home', '?abcdefgh~', '/' ],
            [ 'GET /?abcdefghijklmnopqrstuvwx=1', 'anon', 'Q', 'home', '?abcdefghijklmnopqrstuvwx', '/' ],
            [ 'GET /?abcdefghijklmnopqrstuvwxy=1', 'anon', 'Q', 'home', '?abcdefgh~', '/' ],
            [ 'GET /?filter%5Bcolor%5D=1', 'anon', 'Q', 'home', '?filter[]', '/' ],
            [ 'GET /?a[b][c]=1&a[d]=2&s[]=x', 'anon', 'Q', 'search', '?a[],s[]', '/' ],
            [ 'GET /?&&utm_source=a&', 'anon', '-', 'home', 'utm_source', '/' ],
            [ 'GET /?=1', 'anon', 'Q', 'home', '?', '/' ],

            // 查詢字串裡不是參數名稱的部分不留：沒有 = 的值、編碼過的 =、名稱裡的電子郵件、號碼與權杖
            [ 'GET /?ann@example.com', 'anon', 'Q', 'home', '?~', '/' ],
            [ 'GET /?0912345678', 'anon', 'Q', 'home', '?~', '/' ],
            [ 'GET /?wc_order_AbCdEfGh12345', 'anon', 'Q', 'home', '?~', '/' ],
            [ 'GET /?preview&x=1', 'anon', 'Q', 'home', '?x,preview', '/' ],
            [ 'GET /my-account/lost-password/?key%3DaB3dE5gH%26id%3D17', 'anon', 'Q', 'account', '?key', '/my-account/lost-password/' ],
            [ 'GET /?ann%3D1', 'anon', 'Q', 'home', '?~', '/' ],
            [ 'GET /?ann%40example.com=1', 'anon', 'Q', 'home', '?:e', '/' ],
            [ 'GET /?id=17?key=aB3dE5gH7jK9mN1p', 'anon', '-', 'home', 'id', '/' ],
            [ 'GET /?id%3F17=1', 'anon', 'Q', 'home', '?id', '/' ],
            [ 'GET /?pay_for_order=true&amp;key=wc_order_AbC', 'anon', 'Q', 'home', '?amp,pay_for_order', '/' ],
            [ 'GET /?tel0912345678=1&aB3dE5gH7jK9=1', 'anon', 'Q', 'home', '?:t,?tel:n', '/' ],
            [ 'GET /?ann%2540example.com=1', 'anon', 'Q', 'home', '?:e', '/' ],

            [ 'GET /?a%09b=1', 'anon', 'Q', 'home', '?a_b', '/' ],
            [ 'GET /?a+b=1', 'anon', 'Q', 'home', '?a_b', '/' ],
            [ 'GET /?a%21b=1', 'anon', 'Q', 'home', '?a_b', '/' ],
            [ 'GET /?UTM_Source=a', 'anon', '-', 'home', 'UTM_Source', '/' ],

            // 路徑形狀：控制字元、不合格的 UTF-8、電子郵件、權杖、長度
            [ 'GET /a%09b%0Ac/', 'anon', '-', 'other', '-', '/a_b_c/' ],
            [ 'GET /%FF%FE/', 'anon', '-', 'other', '-', '/?/' ],
            [ 'GET /unsubscribe/ann@example.com/', 'anon', '-', 'other', '-', '/unsubscribe/:e/' ],
            [ 'GET /unsubscribe/ann%40example.com/', 'anon', '-', 'other', '-', '/unsubscribe/:e/' ],
            [ 'GET /reset/0123456789abcdef0123456789ABCDEF/', 'anon', '-', 'other', '-', '/reset/:h/' ],
            [ 'GET /tel/0912345678/', 'anon', '-', 'other', '-', '/tel/:n/' ],
            [ 'GET /tel/0912-345-678/', 'anon', '-', 'other', '-', '/tel/:n/' ],
            [ 'GET /tel/%EF%BC%90%EF%BC%99%EF%BC%91%EF%BC%92%EF%BC%93%EF%BC%94/', 'anon', '-', 'other', '-', '/tel/:n/' ],
            [ 'GET /event-2026-12-20/', 'anon', '-', 'other', '-', '/event-:n/' ],
            [ 'GET /set-1-2-3/', 'anon', '-', 'other', '-', null ],
            [ 'GET /unsubscribe/ann.lee%2540example.com/', 'anon', '-', 'other', '-', '/unsubscribe/:e/' ],
            [ 'GET /order-status/550e8400-e29b-41d4-a716-446655440000/', 'anon', '-', 'other', '-', '/order-status/:h/' ],
            [ 'GET /cache/autoptimize_d41d8cd98f00b204e9800998ecf8427e.css', 'anon', '-', 'static', '-', '/cache/autoptimize_:h.css' ],
            [ 'GET /magic-login/aB3dE5gH7jK9mN1pQ3sTuV5wX7yZ9aBc/', 'anon', '-', 'other', '-', '/magic-login/:t/' ],
            [ 'GET /i/x7-aB3dE5gH.html', 'anon', '-', 'other', '-', '/i/:t' ],
            [ 'GET /verify/eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U', 'anon', '-', 'other', '-', '/verify/:t' ],
            [ 'GET /order/wc_order_AbCdEfGhIjKlM/', 'anon', '-', 'other', '-', '/order/:t/' ],
            [ 'GET /order/wc_order_abcdefghijklm/', 'anon', '-', 'other', '-', '/order/:t/' ],
            // 權杖與號碼的邊界：小寫、大寫加數字；16 個字元；5 段；7 個數字
            [ 'GET /i/Abcdefg1/', 'anon', '-', 'other', '-', '/i/:t/' ],
            [ 'GET /i/Abcdefgh/', 'anon', '-', 'other', '-', '/i/Abcdefgh/' ],
            [ 'GET /i/abcdefghijklmn12/', 'anon', '-', 'other', '-', '/i/:t/' ],
            [ 'GET /i/abcdefghijklm12/', 'anon', '-', 'other', '-', '/i/abcdefghijklm12/' ],
            [ 'GET /i/ab12cd34ef/', 'anon', '-', 'other', '-', '/i/:t/' ],
            [ 'GET /i/ab12cd34/', 'anon', '-', 'other', '-', '/i/ab12cd34/' ],
            [ 'GET /i/12-34-567/', 'anon', '-', 'other', '-', '/i/:n/' ],
            [ 'GET /i/12-34-56/', 'anon', '-', 'other', '-', '/i/12-34-56/' ],
            // 一般的代稱、檔名與尺寸照樣看得到
            [ 'GET /product/iphone15-pro-256gb/', 'anon', '-', 'product', '-', null ],
            [ 'GET /product/soap-100g-x-3-set-2-free-1/', 'anon', '-', 'product', '-', null ],
            [ 'GET /tools/phpMyAdmin/', 'anon', '-', 'other', '-', null ],
            [ 'GET /app/MyAccountPage/', 'anon', '-', 'other', '-', null ],
            // 少了 ? 或 ? 被編碼的網址：參數混進路徑
            [ 'GET /my-account/lost-password/&key=aB3dE5gH7jK9mN1pQ3sT&id=17', 'anon', '-', 'account', '-', '/my-account/lost-password/:q' ],
            [ 'GET /wp-login.php%3Faction=rp&key=aB3dE5gH7jK9mN1pQ3sT&login=ann', 'anon', '-', 'other', '-', '/wp-login.php:q' ],
            [ 'GET /wp-login.php%253Faction=rp&key=aB3dE5gH7jK9mN1pQ3sT', 'anon', '-', 'other', '-', '/wp-login.php:q' ],
            [ 'GET /page;jsessionid=ab12', 'anon', '-', 'other', '-', '/page:q' ],
            [ 'GET /token=ab12/', 'anon', '-', 'other', '-', '/token:q' ],
            [ 'GET /a%23ab12', 'anon', '-', 'other', '-', '/a:q' ],
            [ 'GET /a%3Cscript%3Ealert%28%27x%27%29%22%60%5C/', 'anon', '-', 'other', '-', '/a_script_alert(_x_)_/' ],
            [ 'GET /' . str_repeat( 'x', 60 ) . '/b/', 'anon', '-', 'other', '-', '/' . str_repeat( 'x', 40 ) . '…/b/' ],
            [ 'GET /' . str_repeat( 'ab/', 60 ), 'anon', '-', 'other', '-', '/' . substr( str_repeat( 'ab/', 60 ), 0, 118 ) . '…' ],
            [ 'GET ', 'anon', '-', 'home', '-', '-' ],

            // 方法
            [ 'FOO /', 'anon', '-', 'home', '-', null, [ 'exit' => 'method' ], [ 'm' => 'FOO' ] ],
            [ "G\tT /", 'anon', '-', 'home', '-', null, [ 'exit' => 'method' ], [ 'm' => 'other' ] ],

            // 語言 slug（TranslatePress 加上 YS TP Addons 的設定）也是語言前綴
            [ 'GET /zh-hant/cart/', 'anon', '-', 'cart', '-', null, [ 'config' => [ 'language_slugs' => [ 'zh-hant' => 'zh_TW' ] ] ] ],
            // 網站在子資料夾：不在網站路徑底下的請求不分種類
            [ 'GET /store/cart/', 'anon', '-', 'cart', '-', null, [ 'config' => [ 'home_path' => '/store/' ] ] ],
            [ 'GET /store', 'anon', '-', 'home', '-', null, [ 'config' => [ 'home_path' => '/store/' ] ] ],
            [ 'GET /store/', 'anon', '-', 'home', '-', null, [ 'config' => [ 'home_path' => '/store/' ] ] ],
            [ 'GET /cart/', 'anon', '-', 'other', '-', null, [ 'config' => [ 'home_path' => '/store/' ] ] ],
            [ 'POST /store/wp-json/pys/v1/events', 'tele', '-', 'rest:pys/v1/events', '-', null, [ 'config' => [ 'home_path' => '/store/' ] ] ],
            // YS CART 的付款完成頁與中文路徑
            [ 'GET /%E7%B5%90%E5%B8%B3/%E5%AE%8C%E6%88%90/?x=1', 'return', 'RQ', 'thankyou', '?x', '/結帳/完成/', [ 'cfg' => [ 'paths' => [ [ 'thankyou', '結帳/完成/', 0 ], [ 'checkout', '結帳/', 0 ] ] ] ] ],
            [ 'GET /%e7%b5%90%e5%b8%b3/', 'anon', '-', 'checkout', '-', '/結帳/', [ 'cfg' => [ 'paths' => [ [ 'thankyou', '結帳/完成/', 0 ], [ 'checkout', '結帳/', 0 ] ] ] ] ],
            [ 'GET /%E7%B5%90%E5%B8%B3/%E4%BB%98%E6%AC%BE/123/?key=wc_order_a', 'return', 'R', 'checkout', 'key', '/結帳/付款/123/', [ 'cfg' => [ 'paths' => [ [ 'checkout', '結帳/', 0 ] ], 'endpoints' => [ 'order_received' => 'order-received', 'order_pay' => '付款' ] ] ] ],
            [ 'POST /wp-json/pys/v1/events', 'tele:buy', '-', 'rest:pys/v1/events', '-', null, [ 'cfg' => [ 'paths' => [ [ 'thankyou', 'checkout/thankyou/', 0 ] ] ], 'server' => [ 'HTTP_REFERER' => 'https://www.example.com/checkout/thankyou/?o=1' ] ] ],

            // 只有其中一個購物車 cookie；改過名稱的登入 cookie（LOGGED_IN_COOKIE）
            [ 'GET /', 'anon', 'C', 'home', '-', null, [ 'cookie' => [ 'woocommerce_items_in_cart' => '1' ] ] ],
            [ 'GET /', 'anon', 'C', 'home', '-', null, [ 'cookie' => [ 'woocommerce_cart_hash' => 'abc' ] ] ],
            [ 'GET /', 'anon', 'L', 'home', '-', null, [ 'cookie' => [ 'my_login' => 'x' ], 'cfg' => [ 'login_cookie' => 'my_login' ] ] ],
            [ 'GET /', 'anon', '-', 'home', '-', null, [ 'cookie' => [ 'my_login' => 'x' ] ] ],
            // 網址是 wp-cron.php 或後台，但由 index.php 處理（子資料夾、不存在的檔案）
            [ 'GET /en/wp-cron.php', 'anon', '-', 'cron', '-', null, [ 'exit' => 'path' ] ],
            [ 'GET /wp-admin/x/', 'anon', '-', 'admin', '-', null ],
            // 參數太多時，第 64 個以後一律不認得；「另外快取的參數」也認得
            [ 'GET /?' . implode( '&', array_fill( 0, 64, 'utm_source=1' ) ), 'anon', '-', 'home', 'utm_source', '/' ],
            [ 'GET /?' . implode( '&', array_fill( 0, 65, 'utm_source=1' ) ), 'anon', 'Q', 'home', '?utm_source,utm_source', '/' ],
            [ 'GET /shop/?wlfilter=1', 'anon', 'Q', 'shop', '?wlfilter', '/shop/' ],
            [ 'GET /shop/?wlfilter=1', 'anon', '-', 'shop', 'wlfilter', '/shop/', [ 'config' => [ 'cache_query' => [ 'wlfilter' ] ] ] ],
            [ 'GET /', 'anon', '-', 'home', '-', null, [ 'config' => [ 'host' => 'shop.example:8443' ], 'server' => [ 'HTTP_REFERER' => 'https://shop.example:8443/a' ] ], [ 'ref' => 'self' ] ],
        ];
        foreach ( $rows as $row ) {
            [ $line, $class, $flags, $kind, $names, $shape ] = $row;
            $shape = $shape ?? explode( '?', explode( ' ', $line, 2 )[1], 2 )[0];
            $expected = [ 'c' => $class, 'fl' => $flags, 'pk' => $kind, 'q' => $names, 'lp' => $shape ] + ( $row[7] ?? [] );
            $result = $label( $line, $row[6] ?? [] );
            expect_same( $expected, array_intersect_key( array_replace( $expected, $result ), $expected ), 'Label ' . json_encode( [ $line, array_keys( $row[6] ?? [] ) ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
            $checked++;
        }

        // 金流與物流的回呼（設計 3.8 節）：三種寫法、GET 與 POST 都是 cb:x；有顧客的 cookie 時也一樣。
        foreach ( [ 'ys-paynow/v1/webhook', 'ys-shopline/v1/webhook', 'ys-payuni-agent/v1/notify', 'ys-ecommerce/v1/ecpay/notify', 'ys-ecommerce/v1/ecpay/return', 'ys-ecommerce/v1/ecpay/logistics-notify',
            'ys-ecommerce/v1/ecpay/payment-info', 'ys-pos/v1/orders', 'ys-pos/v1/status', 'ys-ecommerce/v1/newebpay/notify', 'ys-ecommerce/v1/newebpay/return', 'ys-ecommerce/v1/newebpay/store-callback',
            'ys-ecommerce/v1/newebpay/shipping-notify', 'ys-ecommerce/v1/paynow/store-callback', 'ys-ecommerce-headless/v1/payment/jkopay/callback' ] as $route ) {
            foreach ( [ '/wp-json/' . $route, '/?rest_route=/' . $route, '/ja/wp-json/' . $route . '/' ] as $uri ) {
                foreach ( [ 'GET', 'POST' ] as $method ) {
                    expect_same( 'cb:x', $label( $method . ' ' . $uri )['c'], 'Recognize the callback ' . $method . ' ' . $uri );
                    expect_same( 'cb:x', $label( $method . ' ' . $uri, [ 'cookie' => $session ] )['c'], 'A customer cookie does not change the callback ' . $method . ' ' . $uri );
                    $checked += 2;
                }
            }
        }
        // 自家外掛註冊給訪客的 14 個 action。
        foreach ( [ 'ys_paynow_get_sdk_config', 'ys_paynow_save_store', 'ys_paynow_get_map_url', 'ys_paynow_clear_store_data', 'ys_shopline_get_sdk_config', 'ys_shopline_pay_for_order', 'yangsheep_update_cart_qty',
            'yangsheep_remove_cart_item', 'apply_checkout_coupon', 'ys_payuni_load_form', 'ys_payuni_submit_application', 'ys_payuni_query_status', 'ys_shopline_load_form', 'ys_shopline_submit_application' ] as $action ) {
            foreach ( [ [], $session ] as $cookie ) {
                $result = $label( 'POST /wp-admin/admin-ajax.php', $ajax( $action, [ 'cookie' => $cookie ] ) );
                expect_same( [ 'cb:x', 'ajax:' . $action ], [ $result['c'], $result['pk'] ], 'Recognize the checkout action ' . $action );
                $checked++;
            }
        }
        expect_same( true, $checked >= 200, 'The label table has at least 200 rows' );

        // User-Agent 的種類。
        foreach ( [
            ''                                                                                                                                   => 'empty',
            ' '                                                                                                                                  => 'empty',
            'WordPress/7.1.2; https://www.example.com'                                                                                           => 'wordpress',
            'curl/8.5.0'                                                                                                                         => 'tool',
            'Wget/1.21'                                                                                                                          => 'tool',
            'python-requests/2.32'                                                                                                               => 'tool',
            'Go-http-client/2.0'                                                                                                                 => 'tool',
            'okhttp/4.12.0'                                                                                                                      => 'tool',
            'Java/17.0.1'                                                                                                                        => 'tool',
            'GuzzleHttp/7'                                                                                                                       => 'tool',
            'PostmanRuntime/7.36.0'                                                                                                              => 'tool',
            'Apache-HttpClient/4.5.13 (Java/11.0.19)'                                                                                            => 'tool',
            'libwww-perl/6.72'                                                                                                                   => 'tool',
            'gotham browser'                                                                                                                     => 'other',
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/140.0 Safari/537.36'                          => 'tool',
            'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'                                                           => 'googlebot',
            'Googlebot-Image/1.0'                                                                                                                => 'googlebot',
            'Mozilla/5.0 (X11; Linux x86_64; Storebot-Google/1.0) AppleWebKit/537.36'                                                            => 'google-other',
            'AdsBot-Google (+http://www.google.com/adsbot.html)'                                                                                 => 'google-other',
            'Mediapartners-Google'                                                                                                               => 'google-other',
            'Mozilla/5.0 (compatible; Google-InspectionTool/1.0;)'                                                                               => 'google-other',
            'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm) Chrome/116.0'         => 'bingbot',
            'facebookexternalhit/1.1;line-poker/1.0'                                                                                             => 'line',
            'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)'                                                          => 'meta',
            'meta-externalagent/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)'                                          => 'meta',
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/13.1.1 Safari/605.1.15 (Applebot/0.1; +http://www.apple.com/go/applebot)' => 'applebot',
            'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)'                             => 'ai-bot',
            'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)'                            => 'ai-bot',
            'Mozilla/5.0 (Linux; Android 5.0) AppleWebKit/537.36 (KHTML, like Gecko) Mobile Safari/537.36 (compatible; Bytespider; https://zhanzhang.toutiao.com/)' => 'ai-bot',
            'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)'                                                                 => 'seo-bot',
            'Mozilla/5.0 (compatible; SemrushBot/7~bl; +http://www.semrush.com/bot.html)'                                                        => 'seo-bot',
            'Mozilla/5.0 (compatible; YandexBot/3.0; +http://yandex.com/bots)'                                                                   => 'other-bot',
            'Baiduspider/2.0'                                                                                                                    => 'other-bot',
            'Mozilla/5.0 (compatible; UptimeRobot/2.0; http://www.uptimerobot.com/)'                                                             => 'other-bot',
            'Mozilla/5.0 (Linux; Android 13; CUBOT KING KONG) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36'          => 'browser',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Safari Line/15.1.0'   => 'line-app',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 Mobile/22G86 [FBAN/FBIOS;FBAV/530.0]'                   => 'meta-app',
            'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/127.0 Mobile Safari/537.36 Instagram 340.0.0.22 Android'                  => 'meta-app',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/148.0 Safari/537.36'                        => 'browser',
            'something else'                                                                                                                     => 'other',
        ] as $agent => $expected ) {
            expect_same( $expected, Guard::agentLabel( (string) $agent ), 'Classify the user agent ' . $agent );
        }
        foreach ( [ 'none' => 'none', 'same-origin' => 'same-origin', 'same-site' => 'same-site', 'cross-site' => 'cross-site', 'evil' => '-', '' => '-' ] as $sent => $expected ) {
            expect_same( $expected, $label( 'GET /', [ 'server' => [ 'HTTP_SEC_FETCH_SITE' => $sent ] ] )['sfs'], 'Sec-Fetch-Site ' . $sent );
        }
        foreach ( [
            '' => 'none', 'https://www.example.com/a' => 'self', 'https://EXAMPLE.com' => 'self', 'https://www.example.com:443/' => 'self', 'https://jp.example.com/x' => 'self',
            'https://www.google.com/' => 'google', 'https://www.google.com.tw/' => 'google', 'android-app://com.google.android.gm/' => 'google', 'https://googleads.g.doubleclick.net/x' => 'google',
            'https://l.facebook.com/l.php?u=x' => 'facebook', 'https://lm.facebook.com/' => 'facebook', 'https://l.instagram.com/' => 'facebook', 'https://www.threads.net/' => 'facebook',
            'https://liff.line.me/1' => 'line', 'https://line.me/' => 'line', 'https://notgoogle.example/' => 'other', 'https://www.example.com.evil.test/' => 'other', 'https://user@www.example.com/' => 'self',
            'about:blank' => 'other', '/relative' => 'other',
        ] as $referer => $expected ) {
            expect_same( $expected, $label( 'GET /', [ 'server' => [ 'HTTP_REFERER' => $referer ] ] )['ref'], 'Classify the referer ' . $referer );
        }

        // 來源位址：類型、來源鍵與雜湊。
        foreach ( [
            '198.51.100.7'          => [ 'pub', '198.51.100.7' ],
            '::ffff:198.51.100.7'   => [ 'pub', '198.51.100.7' ],
            '127.8.0.1'             => [ 'lo', '127.8.0.1' ],
            '::1'                   => [ 'lo', '::/64' ],
            '10.1.2.3'              => [ 'priv', '10.1.2.3' ],
            '172.16.0.1'            => [ 'priv', '172.16.0.1' ],
            '172.31.255.255'        => [ 'priv', '172.31.255.255' ],
            '172.32.0.1'            => [ 'pub', '172.32.0.1' ],
            '192.168.255.1'         => [ 'priv', '192.168.255.1' ],
            'fd12::1'               => [ 'priv', 'fd12::/64' ],
            'fe80::1'               => [ 'priv', 'fe80::/64' ],
            'fec0::1'               => [ 'pub', 'fec0::/64' ],
            '2001:db8:1:2:3:4:5:6'  => [ 'pub', '2001:db8:1:2::/64' ],
            '2001:DB8:1:2::9'       => [ 'pub', '2001:db8:1:2::/64' ],
            '173.245.48.1'          => [ 'cf', '173.245.48.1' ],
            '173.245.64.1'          => [ 'pub', '173.245.64.1' ],
            '104.16.0.1'            => [ 'cf', '104.16.0.1' ],
            '104.27.255.255'        => [ 'cf', '104.27.255.255' ],
            '104.28.0.1'            => [ 'pub', '104.28.0.1' ],
            '131.0.75.255'          => [ 'cf', '131.0.75.255' ],
            '131.0.76.0'            => [ 'pub', '131.0.76.0' ],
            '2606:4700::1111'       => [ 'cf', '2606:4700::/64' ],
            '2a06:98c7:ffff::1'     => [ 'cf', '2a06:98c7:ffff::/64' ],
            '2a06:98c8::1'          => [ 'pub', '2a06:98c8::/64' ],
            // 前 4 個位元組與 2400:cb00::/32 相同的 IPv4
            '36.0.203.0'            => [ 'pub', '36.0.203.0' ],
            '203.0.113.127'         => [ 'cf', '203.0.113.127' ],
            '203.0.113.128'         => [ 'pub', '203.0.113.128' ],
            '2001:db8:cf:1::1'      => [ 'cf', '2001:db8:cf:1::/64' ],
            'not an address'        => [ '-', '' ],
            '10.0.0.1, 10.0.0.2'    => [ '-', '' ],
        ] as $address => [ $type, $key ] ) {
            $source = Guard::source( [ 'REMOTE_ADDR' => $address ], $cfg );
            expect_same( [ $type, $key ], [ $source['type'], $source['key'] ], 'Classify the source ' . $address );
            $labels = $label( 'GET /', [ 'server' => [ 'REMOTE_ADDR' => $address, 'HTTP_X_FORWARDED_FOR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '127.0.0.1' ] ] );
            expect_same( [ $type, $key === '' ? '-' : substr( hash_hmac( 'sha256', $key, $payload['secret'] ), 0, 8 ), '-' ], [ $labels['st'], $labels['src'], $labels['ip'] ],
                'Record only a keyed hash of the source, and ignore forwarded headers: ' . $address );
        }
        expect_same( '-', $label( 'GET /', [ 'cfg' => [ 'secret' => '' ] ] )['src'], 'No source hash without a key' );
        expect_same( '-', $label( 'GET /', [ 'server' => [ 'REMOTE_ADDR' => '10.1.2.3' ] ] )['ip'], 'The address of an internal source is recorded only for WP-Cron' );

        // WooCommerce session cookie。
        $valid = woo_cookie( '42', $now + 10 );
        foreach ( [
            [ $valid, 'valid', [] ],
            [ woo_cookie( 't_' . str_repeat( 'a', 30 ), $now ), 'valid', [] ],
            [ woo_cookie( '42', $now + 10, '||' ), 'valid', [] ],
            [ woo_cookie( '42', $now - 1 ), 'expired', [] ],
            [ woo_cookie( '42', $now + 10, '|', 'another salt' ), 'forged', [] ],
            [ str_replace( '42|', '43|', $valid ), 'forged', [] ],
            [ str_replace( (string) ( $now + 10 ), (string) ( $now + 99 ), $valid ), 'forged', [] ],
            [ '', 'malformed', [] ],
            [ $valid . "\n", 'malformed', [] ],
            [ $valid . 'a', 'malformed', [] ],
            [ '|' . $valid, 'malformed', [] ],
            [ str_repeat( 'a', 65 ) . '|' . ( $now + 10 ) . '|' . $now . '|' . str_repeat( 'a', 32 ), 'malformed', [] ],
            [ '4 2|' . ( $now + 10 ) . '|' . $now . '|' . str_repeat( 'a', 32 ), 'malformed', [] ],
            // WooCommerce 10 在 WordPress 6.8 以上改用 wp_fast_hash()：沒有金鑰，誰都算得出來，只看得出過期
            [ 't_' . str_repeat( 'a', 30 ) . '|' . ( $now + 10 ) . '|' . $now . '|$generic$' . str_repeat( 'aB3-_', 8 ), 'unverifiable', [] ],
            [ '42|' . ( $now - 1 ) . '|' . ( $now - 9 ) . '|$generic$' . str_repeat( 'aB3-_', 8 ), 'expired', [] ],
            [ '42|' . ( $now + 10 ) . '|' . $now . '|$generic$' . str_repeat( 'a', 39 ), 'malformed', [] ],
            [ '42|' . ( $now + 10 ) . '|' . $now . '|$generic$' . str_repeat( 'a', 41 ), 'malformed', [] ],
            [ '42|' . ( $now + 10 ) . '|' . $now . '|$wp$' . str_repeat( 'a', 40 ), 'malformed', [] ],
            [ $valid, 'unverifiable', [ 'woo_handler' => 'My_Session_Handler' ] ],
            [ $valid, 'valid', [ 'woo_handler' => '\\WC_Session_Handler' ] ],
            [ $valid, 'unverifiable', [ 'woo_handler' => '' ] ],
            [ $valid, 'unverifiable', [ 'woo_cookie' => '' ] ],
            [ $valid, 'unverifiable', [ 'salt_fp' => str_repeat( 'a', 64 ) ] ],
            [ $valid, 'unverifiable', [ 'salt_fp' => '' ] ],
        ] as $index => [ $value, $expected, $changes ] ) {
            expect_same( $expected, Guard::wooSession( $value, array_merge( $cfg, $changes ), $now ), 'Judge the WooCommerce session cookie ' . $index );
        }
        // 不知道 cookie 名稱時，前綴符合的仍是顧客，但無法驗證。
        $unnamed = $label( 'GET /', [ 'cookie' => $session, 'cfg' => [ 'woo_cookie' => '' ] ] );
        expect_same( [ 'cust', 'S', 'unverifiable' ], [ $unnamed['c'], $unnamed['fl'], $unnamed['hv'] ], 'A session cookie without a known name cannot be verified' );
        // 鹽值常數是 wp-config-sample.php 的預設字串、缺少、或互相相同時，WordPress 改用資料庫的鹽：無法驗證。
        foreach ( [
            'good constants'     => [ [ 'AUTH_KEY' => 'k', 'AUTH_SALT' => 's' ], 'valid' ],
            'the default phrase' => [ [ 'AUTH_KEY' => 'put your unique phrase here', 'AUTH_SALT' => 's' ], 'unverifiable' ],
            'no salt'            => [ [ 'AUTH_KEY' => 'k' ], 'unverifiable' ],
            'the same value'     => [ [ 'AUTH_KEY' => 'k', 'AUTH_SALT' => 'k' ], 'unverifiable' ],
        ] as $case => [ $constants, $expected ] ) {
            $salt = ( $constants['AUTH_KEY'] ?? '' ) . ( $constants['AUTH_SALT'] ?? '' );
            $result = probe( [ 'constants' => $constants, 'cookie' => woo_cookie( '42', $now + 10, '|', $salt ), 'now' => $now,
                'cfg' => [ 'woo_handler' => 'WC_Session_Handler', 'woo_cookie' => 'x', 'salt_fp' => hash_hmac( 'sha256', 'ys-cache-guard-salt-probe|v1', $salt ) ] ] );
            expect_same( $expected, $result['hv'], 'Verify a session with ' . $case );
        }
        // 入口常數（定義之後無法取消，各開一個程序）。
        foreach ( [
            [ [], '' ], [ [ 'WP_ADMIN' => true ], 'admin' ], [ [ 'WP_ADMIN' => true, 'DOING_AJAX' => true ], 'ajax' ], [ [ 'DOING_CRON' => true ], 'cron' ], [ [ 'XMLRPC_REQUEST' => true ], 'xmlrpc' ],
            [ [ 'REST_REQUEST' => true ], 'rest' ], [ [ 'WP_INSTALLING' => true ], 'installing' ], [ [ 'SHORTINIT' => true ], 'shortinit' ], [ [ 'DONOTCACHEPAGE' => true ], 'donotcache' ], [ [ 'WP_ADMIN' => false ], '' ],
        ] as [ $constants, $expected ] ) {
            expect_same( $expected, probe( [ 'constants' => $constants ] )['entry'], 'Read the entry from ' . json_encode( $constants ) );
        }

        // ---------------------------------------------------------------- FPM 與證據
        $status = static fn ( array $values ): array => array_merge( [ 'pool' => 'www', 'process-manager' => 'ondemand', 'start-time' => $now - 86400, 'accepted-conn' => 100, 'listen-queue' => 0, 'max-listen-queue' => 0,
            'listen-queue-len' => 511, 'idle-processes' => 0, 'active-processes' => 1, 'total-processes' => 1, 'max-active-processes' => 1, 'max-children-reached' => 0, 'slow-requests' => 0, 'procs' => [] ], $values );
        $failed = true;
        set_static( 'fpm', static fn () => null );
        expect_same( [ null, false ], [ Guard::fpmStatus( $failed ), $failed ], 'No status without PHP-FPM' );
        set_static( 'fpm', static fn () => false );
        expect_same( [ null, true ], [ Guard::fpmStatus( $failed ), $failed ], 'Tell a failed call from a missing function' );
        set_static( 'fpm', static fn () => [] );
        expect_same( [ null, false ], [ Guard::fpmStatus( $failed ), $failed ], 'An empty status is no status' );
        // 這些版本的 fpm_get_status() 拿不到計分板的鎖時工作程序會當掉（逐版核對 php-src 的結果）。
        foreach ( [ 80000 => false, 80030 => false, 80100 => false, 80126 => false, 80127 => true, 80134 => true, 80200 => false, 80213 => false, 80214 => true, 80237 => true, 80300 => false, 80301 => true,
            80327 => true, 80328 => false, 80338 => false, 80400 => true, 80414 => true, 80415 => false, 80427 => false, 80428 => true, 80429 => true, 80500 => false, 80512 => false, 80513 => true, 80600 => true ] as $version => $safe ) {
            expect_same( $safe, Guard::fpmStatusSafe( $version ), 'Ask PHP-FPM on PHP ' . $version );
        }
        // 狀態頁的空格寫法與函式的連字號寫法都接受；缺少的數字是 0。
        set_static( 'fpm', static fn () => [ 'pool' => 'www', 'process manager' => 'Static', 'listen queue' => '3', 'active processes' => 4, 'max children reached' => 1,
            'procs' => [ [ 'pid' => 5, 'request duration' => 70, 'request uri' => '/a' ], 'junk' ] ] );
        $read = Guard::fpmStatus();
        Guard::fpmStatus( $failed );
        expect_same( false, $failed, 'A status is not a failure' );
        expect_same( [ 'static', 3, 4, 0, 1, [ [ 'pid' => 5, 'request-duration' => 70, 'request-uri' => '/a' ] ] ],
            [ $read['process-manager'], $read['listen-queue'], $read['active-processes'], $read['total-processes'], $read['max-children-reached'], $read['procs'] ], 'Normalize both spellings of the status keys' );
        set_static( 'fpm', null );

        // W_now（設計 3.5 節與 7.2 節的案例）。
        foreach ( [
            [ 16, [ 'process-manager' => 'static', 'total-processes' => 16 ], 8 ],
            [ 8, [ 'process-manager' => 'static', 'total-processes' => 4 ], 8 ],
            [ 16, [ 'process-manager' => 'static', 'total-processes' => 15, 'max-active-processes' => 16 ], 8 ],
            [ 0, [ 'process-manager' => 'ondemand', 'total-processes' => 16, 'max-active-processes' => 16 ], 8 ],
            [ 0, [ 'process-manager' => 'dynamic', 'total-processes' => 16, 'max-active-processes' => 16 ], 8 ],
            [ 16, [ 'process-manager' => 'ondemand', 'max-children-reached' => 1, 'max-active-processes' => 16 ], 8 ],
            [ 12, [ 'process-manager' => 'dynamic', 'max-children-reached' => 3, 'max-active-processes' => 8 ], 12 ],
            [ 16, [ 'process-manager' => 'dynamic', 'max-children-reached' => 1, 'max-active-processes' => 16 ], 0 ],
            [ 0, [ 'process-manager' => 'ondemand' ], 0 ],
        ] as $index => [ $expected, $values, $w ] ) {
            expect_same( $expected, Guard::workersNow( $status( $values ), $w ), 'Workers right now, case ' . $index );
        }
        expect_same( false, Guard::evidence( null, 8 ), 'No evidence without PHP-FPM status' );
        foreach ( [
            [ true, [ 'max-children-reached' => 1, 'max-active-processes' => 8, 'active-processes' => 8, 'listen-queue' => 1 ], 8, 'TCP, everyone busy and someone waits' ],
            [ false, [ 'max-children-reached' => 1, 'max-active-processes' => 8, 'active-processes' => 8, 'listen-queue' => 0 ], 8, 'TCP, everyone busy but nobody waits' ],
            [ false, [ 'max-children-reached' => 1, 'max-active-processes' => 8, 'active-processes' => 7, 'listen-queue' => 4 ], 8, 'TCP, a worker is still starting' ],
            [ false, [ 'active-processes' => 8, 'listen-queue' => 4, 'max-active-processes' => 8 ], 8, 'TCP, never reached the limit' ],
            [ true, [ 'max-children-reached' => 1, 'max-active-processes' => 8, 'active-processes' => 8, 'listen-queue-len' => 0 ], 8, 'Unix socket, everyone busy' ],
            [ false, [ 'max-children-reached' => 1, 'max-active-processes' => 8, 'active-processes' => 7, 'listen-queue-len' => 0 ], 8, 'Unix socket, one is free' ],
            [ true, [ 'process-manager' => 'static', 'total-processes' => 8, 'active-processes' => 8, 'listen-queue' => 2 ], 8, 'Static pool, everyone busy and someone waits' ],
            [ false, [ 'process-manager' => 'static', 'total-processes' => 16, 'active-processes' => 9, 'listen-queue' => 2 ], 8, 'Static pool larger than W' ],
            [ true, [ 'max-children-reached' => 1, 'max-active-processes' => 16, 'active-processes' => 16, 'listen-queue' => 1 ], 0, 'W unknown, PHP-FPM tells the limit' ],
            [ false, [ 'active-processes' => 16, 'listen-queue' => 9 ], 0, 'W unknown and PHP-FPM never reached the limit' ],
            [ false, [ 'max-children-reached' => 1, 'max-active-processes' => 8, 'active-processes' => 8, 'listen-queue' => 1 ], 12, 'W larger than the real limit never counts' ],
        ] as [ $expected, $values, $w, $case ] ) {
            expect_same( $expected, Guard::evidence( $status( $values ), $w ), 'Evidence: ' . $case );
        }
        // 性質：實際有 M 個工作程序時，只要還有空的，任何組合都不會判定有證據；全部都忙、而且碰過上限（或 static）時一定判定得出來。
        $combinations = 0;
        foreach ( [ 4, 8, 16 ] as $real ) {
            foreach ( [ 'static', 'dynamic', 'ondemand' ] as $manager ) {
                foreach ( [ 0, 1, 9 ] as $reached ) {
                    if ( $manager === 'static' && $reached > 0 ) {
                        continue; // static 不會累加。
                    }
                    foreach ( [ 511, 0 ] as $length ) {
                        foreach ( [ 0, 1, 5 ] as $queue ) {
                            for ( $active = 1; $active <= $real; $active++ ) {
                                foreach ( [ 0, 2, $real - 2, $real, $real + 4 ] as $w ) {
                                    // 碰過上限代表曾經全部忙過；沒碰過時，看過的最大忙碌數從現在的忙碌數到全部都可能。
                                    foreach ( $reached > 0 ? [ $real ] : [ $active, $real ] as $peak ) {
                                        $state = $status( [ 'process-manager' => $manager, 'max-children-reached' => $reached, 'listen-queue-len' => $length, 'listen-queue' => $length > 0 ? $queue : 0,
                                            'active-processes' => $active, 'total-processes' => $manager === 'static' ? $real : max( $active, 2 ), 'max-active-processes' => $peak ] );
                                        $evidence = Guard::evidence( $state, $w );
                                        $combinations++;
                                        if ( $active < $real ) {
                                            expect_same( false, $evidence, 'Never evidence while a worker is free: ' . json_encode( [ $real, $w, $state ] ) );
                                        } elseif ( $w <= $real && ( $manager === 'static' || $reached > 0 ) && ( $length === 0 || $queue > 0 ) ) {
                                            expect_same( true, $evidence, 'Evidence when every worker is busy: ' . json_encode( [ $real, $w, $state ] ) );
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        expect_same( true, $combinations > 5000, 'The evidence table covers every combination' );

        // press.bin：600 秒的環。
        set_static( 'dir', $dir );
        expect_same( 0, Guard::pressedSeconds( $dir, $now ), 'No pressed seconds before the first' );
        foreach ( [ 0, 0, 1, 5, 599 ] as $offset ) {
            call( 'markSecond', $now + $offset );
        }
        expect_same( [ 2400, 4 ], [ filesize( $dir . '/press.bin' ), Guard::pressedSeconds( $dir, $now + 599 ) ], 'Every second counts once' );
        expect_same( [ 3, 1, 2 ], [ Guard::pressedSeconds( $dir, $now + 600 ), Guard::pressedSeconds( $dir, $now + 599, 60 ), Guard::pressedSeconds( $dir, $now + 1 ) ],
            'Old seconds leave the window and future seconds do not count' );
        call( 'markSecond', $now + 600 );
        expect_same( 4, Guard::pressedSeconds( $dir, $now + 600 ), 'The ring overwrites the same position' );
        file_put_contents( $dir . '/press.bin', substr( (string) file_get_contents( $dir . '/press.bin' ), 0, 7 ) );
        clearstatcache();
        expect_same( 1, Guard::pressedSeconds( $dir, $now + 600 ), 'A damaged file counts what it can' );
        $GLOBALS['disk_full'] = [ 'press.bin' => 0 ];
        call( 'markSecond', $now + 601 );
        unset( $GLOBALS['disk_full'] );
        expect_same( [ 1, [] ], [ Guard::pressedSeconds( $dir, $now + 601 ), $GLOBALS['php_errors'] ], 'A full disk leaves no notice on the page' );
        unlink( $dir . '/press.bin' );
        // 最近 10 秒內有證據。
        expect_same( false, call( 'pressedLately', $now ), 'No evidence yet' );
        call( 'markSecond', $now );
        expect_same( [ true, true, false, false ], [ call( 'pressedLately', $now ), call( 'pressedLately', $now + 9 ), call( 'pressedLately', $now + 10 ), call( 'pressedLately', $now - 1 ) ],
            'Evidence counts as recent for 10 seconds, and never before it happened' );
        call( 'markSecond', time() );
        expect_same( true, call( 'pressedLately', time() ), 'Recent evidence with the real clock' );
        touch( $dir . '/press.bin', time() - 60 );
        expect_same( false, call( 'pressedLately', time() ), 'Do not read a file that has not changed lately' );
        unlink( $dir . '/press.bin' );

        // fpm.last 與 w.seen。
        $limit = static fn ( int $start, int $reached ): bool => call( 'limitReached', $status( [ 'start-time' => $start, 'max-children-reached' => $reached ] ) );
        expect_same( [ false, "5\t3" ], [ $limit( 5, 3 ), file_get_contents( $dir . '/fpm.last' ) ], 'The first look only remembers the count' );
        touch( $dir . '/fpm.last', $now - 500 );
        expect_same( [ false, $now - 500 ], [ $limit( 5, 3 ), filemtime( $dir . '/fpm.last' ) ], 'Nothing new is not written again' );
        expect_same( [ true, "5\t4" ], [ $limit( 5, 4 ), file_get_contents( $dir . '/fpm.last' ) ], 'Report a new time at the limit' );
        expect_same( false, $limit( 5, 2 ), 'A smaller count is not new' );
        file_put_contents( $dir . '/w.seen', '20' );
        expect_same( [ 20, 24 ], [ call( 'effectiveWorkers', 8 ), call( 'effectiveWorkers', 24 ) ], 'Use the largest number of busy workers seen' );
        expect_same( [ 8, 0, 256 ], [ call( 'effectiveWorkers', 8 ) > 20 ? 0 : 8, call( 'effectiveWorkers', 0 ), ( static function () use ( $dir ): int {
            file_put_contents( $dir . '/w.seen', '999' );
            return call( 'effectiveWorkers', 8 );
        } )() ], 'An unknown limit stays unknown and the value is capped' );
        expect_same( [ true, false ], [ $limit( 9, 1 ), is_file( $dir . '/w.seen' ) ], 'A restarted PHP-FPM starts over and forgets the busy workers seen' );
        expect_same( [ false, "12\t0" ], [ $limit( 12, 0 ), file_get_contents( $dir . '/fpm.last' ) ], 'A restart without the limit is not an incident' );
        expect_same( 8, call( 'effectiveWorkers', 8 ), 'Without w.seen, W is the configured value' );
        call( 'noteSeen', 8, 8 );
        call( 'noteSeen', 99, 0 );
        expect_same( false, is_file( $dir . '/w.seen' ), 'Do not write w.seen within the limit or while the limit is unknown' );
        call( 'noteSeen', 9, 8 );
        expect_same( '9', file_get_contents( $dir . '/w.seen' ), 'Remember more busy workers than W' );
        unlink( $dir . '/w.seen' );
        unlink( $dir . '/fpm.last' );

        // 快照的觸發原因。
        foreach ( [
            [ [ 'slots' ], null, 8, 6 ],
            [ [], [ 'active-processes' => 6, 'max-active-processes' => 6 ], 8, 6 ],
            [ [ 'near' ], [ 'active-processes' => 7 ], 8, 6 ],
            [ [ 'full' ], [ 'active-processes' => 8 ], 8, 6 ],
            [ [ 'queue', 'near' ], [ 'active-processes' => 7, 'listen-queue' => 1 ], 8, 6 ],
            [ [], [ 'active-processes' => 6 ], 0, 6 ],
            [ [ 'near' ], [ 'active-processes' => 7 ], 0, 6 ],
            [ [ 'slots' ], [ 'active-processes' => 2 ], 8, -1 ],
            [ [], [ 'process-manager' => 'static', 'total-processes' => 16, 'active-processes' => 8 ], 8, 6 ],
            // 很小的池子：只有一個請求在跑時不算接近滿（有人在排隊時照樣算），第二個開始才算
            [ [], [ 'process-manager' => 'static', 'total-processes' => 2, 'active-processes' => 1 ], 2, 0 ],
            [ [ 'full' ], [ 'process-manager' => 'static', 'total-processes' => 2, 'active-processes' => 2 ], 2, 1 ],
            [ [], [ 'process-manager' => 'static', 'total-processes' => 3, 'active-processes' => 1 ], 3, 1 ],
            [ [ 'near' ], [ 'process-manager' => 'static', 'total-processes' => 3, 'active-processes' => 2 ], 3, 1 ],
            [ [], [ 'process-manager' => 'static', 'total-processes' => 1, 'active-processes' => 1 ], 1, 0 ],
            [ [ 'queue' ], [ 'process-manager' => 'static', 'total-processes' => 1, 'active-processes' => 1, 'listen-queue' => 2 ], 1, 0 ],
            [ [], null, 2, 0 ],
            [ [ 'slots' ], null, 2, 1 ],
            [ [ 'slots' ], null, 2, -1 ],
        ] as $index => [ $expected, $values, $w, $slot ] ) {
            @unlink( $dir . '/fpm.last' );
            expect_same( $expected, call( 'incidentReasons', $values === null ? null : $status( $values ), $w, $slot ), 'Incident reasons, case ' . $index );
        }
        call( 'incidentReasons', $status( [ 'max-children-reached' => 1, 'max-active-processes' => 8, 'active-processes' => 3 ] ), 8, 6 );
        expect_same( [ 'limit', 'queue' ], call( 'incidentReasons', $status( [ 'max-children-reached' => 2, 'max-active-processes' => 8, 'active-processes' => 3, 'listen-queue' => 2 ] ), 8, 6 ), 'The limit was reached again' );
        unlink( $dir . '/fpm.last' );

        // ---------------------------------------------------------------- 槽位與持有者摘要
        $slots = $dir . '/slots';
        $others = [];
        $occupy = static function ( int $index ) use ( &$others, $slots ): void {
            $others[ $index ] = fopen( $slots . '/g' . $index, 'c' );
            expect_same( true, \flock( $others[ $index ], LOCK_EX | LOCK_NB ), 'The test holds slot ' . $index );
        };
        expect_same( 0, call( 'acquire', 'g', 3 ), 'The first request gets slot 0' );
        $mine = fopen( $slots . '/g0', 'c' );
        expect_same( false, \flock( $mine, LOCK_EX | LOCK_NB ), 'The slot stays locked after acquire() returns' );
        set_static( 'held', [] );
        expect_same( true, \flock( $mine, LOCK_EX | LOCK_NB ), 'Closing the handle releases the slot' );
        expect_same( 1, call( 'acquire', 'g', 3 ), 'Skip a busy slot' );
        set_static( 'held', [] );
        $occupy( 1 );
        $occupy( 2 );
        expect_same( -1, call( 'acquire', 'g', 3 ), 'Every slot is busy' );
        expect_same( 3, call( 'acquire', 'g', 4 ), 'A larger pool has another slot' );
        set_static( 'held', [] );
        $GLOBALS['flock_unsupported'] = true;
        expect_same( null, call( 'acquire', 'g', 3 ), 'No slot numbers where flock is not supported' );
        $GLOBALS['flock_unsupported'] = false;
        fclose( $mine );
        array_map( 'fclose', $others );
        $others = [];
        expect_same( null, ( static function () use ( $root ) {
            set_static( 'dir', $root . '/missing/guard' );
            return call( 'acquire', 'g', 3 );
        } )(), 'No slot where the folder cannot be created' );
        mkdir( $root . '/odd/slots/g0', 0700, true );
        set_static( 'dir', $root . '/odd' );
        expect_same( null, call( 'acquire', 'g', 3 ), 'No slot where a slot file cannot be opened' );
        set_static( 'dir', $dir );
        expect_same( [ 'g0', 'g1', 'g2', 'g3' ], array_values( array_diff( scandir( $slots ), [ '.', '..' ] ) ), 'Create only the slots that were tried' );

        // ---------------------------------------------------------------- 一個完整的請求
        $superglobals = static fn (): array => [ $_SERVER, $_GET, $_POST, $_COOKIE, $_REQUEST ];
        $tsv = static function ( string $name ) use ( $dir ): array {
            $lines = is_file( $dir . '/' . $name ) ? explode( "\n", (string) file_get_contents( $dir . '/' . $name ) ) : [ '' ];
            expect_same( '', array_pop( $lines ), $name . ' ends with a newline' );
            return array_map( static fn ( string $line ): array => explode( "\t", $line ), $lines );
        };
        $clock = $now + 0.75;
        $run = static function ( string $exit, array $request, ?Closure $fpm = null, $detail = null ) use ( $dir, $config, &$clock ): void {
            set_static( 'judged', false );
            set_static( 'held', [] );
            set_static( 'record', null );
            set_static( 'clock', static function () use ( &$clock ): float {
                return $clock;
            } );
            set_static( 'fpm', $fpm ?? static fn () => null );
            $GLOBALS['shutdown'] = [];
            $_SERVER = array_merge( [ 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '198.51.100.7', 'REQUEST_TIME_FLOAT' => $clock - 0.5,
                'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/148.0' ], $request['server'] ?? [] );
            parse_str( explode( '?', $_SERVER['REQUEST_URI'], 2 )[1] ?? '', $_GET );
            $_POST = $request['post'] ?? [];
            $_COOKIE = $request['cookie'] ?? [];
            $_REQUEST = $_GET + $_POST;
            Guard::admit( $dir, $exit, $detail, $config );
        };
        $finish = static function (): void {
            while ( $GLOBALS['shutdown'] !== [] ) {
                ( array_shift( $GLOBALS['shutdown'] ) )();
            }
            set_static( 'held', [] );
        };
        http_response_code( 200 );
        $levels = ob_get_level();
        $sent = headers_list();
        $secret = 'visitor-secret-value';
        $run( 'query', [ 'server' => [ 'REQUEST_URI' => '/product/soap/?x=' . $secret . '&utm_source=' . $secret, 'HTTP_USER_AGENT' => 'Mozilla/5.0 ' . $secret, 'HTTP_REFERER' => 'https://www.google.com/?q=' . $secret,
            'HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9' ], 'cookie' => [ $payload['woo_cookie'] => woo_cookie( $secret, $now + 99 ) ] ] );
        $before = $superglobals();
        Guard::admit( $dir, 'miss', null, $config );
        expect_same( [ 'query', 1 ], [ get_static( 'record' )['labels']['r'], count( $GLOBALS['shutdown'] ) ], 'Judge a request only once' );
        $info = explode( "\t", trim( (string) file_get_contents( $dir . '/.info/g0' ) ) );
        expect_same( [ (string) ( ( $now * 1000 ) + 250 ), (string) getmypid(), 'cust', 'SQ', 'query', 'GET', 'product', '/product/soap/' ], array_slice( $info, 0, 8 ), 'Write the holder summary when the request starts' );
        expect_same( count( Guard::INFO_COLUMNS ), count( $info ), 'The holder summary has every column' );
        expect_same( [], array_filter( scandir( $dir ), static fn ( string $name ): bool => str_starts_with( $name, 'log-' ) ), 'The log is written at the end of the request' );
        $callback = $GLOBALS['shutdown'][0];
        expect_same( [ Guard::class, 'outerShutdown' ], $callback, 'The first shutdown function only registers the second' );
        $clock += 1.5;
        http_response_code( 404 );
        $finish();
        http_response_code( 200 );
        expect_same( [ $before, $levels, $sent ], [ $superglobals(), ob_get_level(), headers_list() ], 'Leave no trace in the request, the headers or the output buffers' );
        [ $row ] = $tsv( 'log-0.tsv' );
        expect_same( 26, count( $row ), 'A log line has 26 columns' );
        $row = array_combine( Guard::LOG_COLUMNS, $row );
        expect_same( [ 't' => (string) ( $now * 1000 + 250 ), 'sx' => '0', 'g' => '0', 's' => '404', 'c' => 'cust', 'fl' => 'SQ', 'r' => 'query', 'k' => 'admit', 'w' => '1', 'fq' => '-', 'fa' => '-', 'st' => 'pub', 'ip' => '-',
            'ua' => 'browser', 'sfs' => 'cross-site', 'ref' => 'google', 'hv' => 'valid', 'm' => 'GET', 'pk' => 'product', 'q' => '?x,utm_source', 'lp' => '/product/soap/' ],
            array_diff_key( $row, array_flip( [ 'd', 'cpu', 'mb', 'gu', 'src' ] ) ), 'Record the labels of the request' );
        // 耗時：從請求開始（這裡早 0.5 秒）量到結束；真的時鐘量，所以只檢查範圍。
        expect_same( [ true, true, true, true ], [ (int) $row['d'] >= 500 && (int) $row['d'] < 5000, ctype_digit( $row['cpu'] ), (float) $row['mb'] > 0, ctype_digit( $row['gu'] ) && (int) $row['gu'] > 0 ], 'Record the cost of the request' );
        $everything = '';
        foreach ( [ 'log-0.tsv', '.info/g0' ] as $name ) {
            $everything .= file_get_contents( $dir . '/' . $name );
        }
        foreach ( glob( $dir . '/cnt/*' ) as $name ) {
            $everything .= file_get_contents( $name );
        }
        foreach ( [ $secret, '198.51.100.7', '203.0.113.9', $payload['woo_cookie'] ] as $private ) {
            expect_same( false, str_contains( $everything, $private ), 'Never record ' . $private );
        }
        $lines = explode( "\n", (string) file_get_contents( $dir . '/.info/g0' ) );
        expect_same( [ 3, "end\t" . ( ( $now + 2 ) * 1000 + 250 ), '' ], [ count( $lines ), $lines[1], $lines[2] ], 'Mark the holder summary as finished' );
        expect_same( [ '2025121900-g0.json' ], array_values( array_diff( scandir( $dir . '/cnt' ), [ '.', '..' ] ) ), 'Count per hour and slot' );
        $counts = json_decode( (string) file_get_contents( $dir . '/cnt/2025121900-g0.json' ), true );
        expect_same( [ [ 'cust|query|4xx|admit' => [ 1, (int) $row['d'], (int) $row['cpu'], (int) $row['d'] ] ], 18, 1, 11, 1 ],
            [ $counts['n'], count( $counts['d'] ), array_sum( $counts['d'] ), count( $counts['gu'] ), array_sum( $counts['gu'] ) ], 'Count the request with its time, CPU and histograms' );

        // 計數累加；結束的時間在下一小時就寫進下一小時。
        $run( 'miss', [] );
        $finish();
        $run( 'miss', [] );
        $clock += 3600;
        $finish();
        $counts = json_decode( (string) file_get_contents( $dir . '/cnt/2025121900-g0.json' ), true );
        expect_same( [ 'cust|query|4xx|admit' => 1, 'anon|miss|2xx|admit' => 1 ], array_map( static fn ( array $value ): int => $value[0], $counts['n'] ), 'Add to the counts of the hour' );
        expect_same( [ 2, 2 ], [ array_sum( $counts['d'] ), array_sum( $counts['gu'] ) ], 'Add to the histograms of the hour' );
        expect_same( true, is_file( $dir . '/cnt/2025121901-g0.json' ), 'Use the hour in which the request ended' );
        $clock = $now + 10.0;

        // 沒有合理的開始時間時，耗時從防護開始時算。
        foreach ( [ 'missing' => null, 'in the future' => $clock + 5, 'too old' => $clock - 61, 'not a float' => '1' ] as $case => $began ) {
            $run( 'miss', [ 'server' => [ 'REQUEST_TIME_FLOAT' => $began ] ] );
            expect_same( (int) ( $clock * 1000 ), get_static( 'record' )['start'], 'Start now when the request time is ' . $case );
            $finish();
        }
        foreach ( [ 59.5, 0.0 ] as $age ) {
            $run( 'miss', [ 'server' => [ 'REQUEST_TIME_FLOAT' => $clock - $age ] ] );
            expect_same( (int) floor( ( $clock - $age ) * 1000 ), get_static( 'record' )['start'], 'Use a request time ' . $age . ' seconds ago' );
            $finish();
        }

        // 預載的判定由防護自己算（讀取器只傳出口）。
        $token = Token::sign( '/about/', (int) $clock, AUTH_KEY . AUTH_SALT );
        foreach ( [ 'valid' => $token, 'forged' => 'x' ] as $verdict => $sentToken ) {
            $run( 'preload', [ 'server' => [ 'REQUEST_URI' => '/about/', 'HTTP_X_YS_CACHE_PRELOAD' => $sentToken ] ] );
            expect_same( 'preload:' . $verdict, get_static( 'record' )['labels']['c'], 'Judge the preload header: ' . $verdict );
            $finish();
        }

        // 沒有在觀察時什麼都不寫。
        $files = static function () use ( $root ): array {
            $list = [];
            foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) ) as $entry ) {
                // Windows 上被持有的槽位檔讀不到（強制鎖），內容永遠是空的。
                $list[ str_replace( '\\', '/', $entry->getPathname() ) ] = (string) @md5_file( $entry->getPathname() );
            }
            ksort( $list );
            return $list;
        };
        foreach ( [ 'guard.off' => static fn () => touch( $dir . '/guard.off' ), 'mode off' => static fn () => $store( array_merge( $payload, [ 'mode' => 'off' ] ) ), 'a broken config' => static fn () => file_put_contents( $file, '{}' ) ] as $case => $change ) {
            $change();
            $before = $files();
            $run( 'miss', [] );
            expect_same( [ [], $before ], [ $GLOBALS['shutdown'], $files() ], 'Write nothing with ' . $case );
            @unlink( $dir . '/guard.off' );
            $store( $payload );
        }

        // 槽位全滿：照樣放行，記成 gover，計數寫進 over 檔。
        for ( $index = 0; $index < 12; $index++ ) {
            $occupy( $index );
        }
        $run( 'miss', [] );
        expect_same( [ -1, false, '13' ], [ get_static( 'record' )['slot'], is_file( $dir . '/.info/g-1' ), file_get_contents( $dir . '/w.seen' ) ], 'A request without a slot is only noted' );
        $finish();
        $rows = $tsv( 'log-0.tsv' );
        $last = array_combine( Guard::LOG_COLUMNS, end( $rows ) );
        expect_same( [ '-1', 'gover' ], [ $last['g'], $last['k'] ], 'Log a request without a slot' );
        $over = $dir . '/cnt/2025121900-over.json';
        expect_same( [ 'anon|miss|2xx|gover' => 1 ], array_map( static fn ( array $value ): int => $value[0], json_decode( (string) file_get_contents( $over ), true )['n'] ), 'Count a request without a slot' );
        // over 檔別人鎖著時放棄，不等待。
        $lock = fopen( $over, 'c' );
        \flock( $lock, LOCK_EX );
        $run( 'miss', [] );
        $finish();
        \flock( $lock, LOCK_UN );
        fclose( $lock );
        expect_same( 1, json_decode( (string) file_get_contents( $over ), true )['n']['anon|miss|2xx|gover'][0], 'Skip the shared count while another request writes it' );
        // 別人很快就寫完：第 5 次拿到鎖還算；再久就放棄。
        foreach ( [ 4 => 2, 5 => 2 ] as $attempts => $expected ) {
            $GLOBALS['flock_busy'] = [ basename( $over ) => $attempts ];
            $run( 'miss', [] );
            $finish();
            expect_same( [ 0, $expected ], [ $GLOBALS['flock_busy'][ basename( $over ) ], json_decode( (string) file_get_contents( $over ), true )['n']['anon|miss|2xx|gover'][0] ], 'Try the shared count five times: ' . $attempts );
        }
        unset( $GLOBALS['flock_busy'] );
        array_map( 'fclose', $others );
        $others = [];
        unlink( $dir . '/w.seen' );

        // 不支援 flock：有紀錄（g 是 -），沒有計數與摘要。
        $GLOBALS['flock_unsupported'] = true;
        $before = $files();
        $run( 'miss', [] );
        $finish();
        $GLOBALS['flock_unsupported'] = false;
        $rows = $tsv( 'log-0.tsv' );
        $last = array_combine( Guard::LOG_COLUMNS, end( $rows ) );
        expect_same( [ '-', 'admit', [ $dir . '/log-0.tsv' ] ], [ $last['g'], $last['k'], array_keys( array_diff_assoc( $files(), $before ) ) ], 'Without flock only the log is written' );

        // ---------------------------------------------------------------- 輪替、空間、記憶體
        $log = $dir . '/log-0.tsv';
        $fill = static function ( int $bytes ) use ( $log ): void {
            file_put_contents( $log, str_repeat( str_repeat( 'x', 127 ) . "\n", intdiv( $bytes, 128 ) ) );
        };
        $sizes = static function () use ( $dir ): array {
            clearstatcache();
            return array_map( static fn ( int $index ): int => is_file( $dir . '/log-' . $index . '.tsv' ) ? (int) filesize( $dir . '/log-' . $index . '.tsv' ) : -1, [ 0, 1, 2 ] );
        };
        $request = static function () use ( $run, $finish ): void {
            $run( 'miss', [] );
            $finish();
        };
        $fill( 2097152 );
        $request();
        expect_same( [ -1, -1 ], array_slice( $sizes(), 1 ), 'Keep a log of exactly 2 MB' );
        $request();
        expect_same( [ true, true, -1 ], [ $sizes()[0] < 1000, $sizes()[1] > 2097152, $sizes()[2] ], 'Rotate a log larger than 2 MB' );
        $fill( 2097280 );
        $first = $sizes()[1];
        $request();
        expect_same( [ true, 2097280, $first ], [ $sizes()[0] < 1000, $sizes()[1], $sizes()[2] ], 'Keep two older logs' );
        expect_same( true, (int) array_combine( Guard::LOG_COLUMNS, $tsv( 'log-0.tsv' )[0] )['sx'] > 0, 'Log the time of the rotation' );
        file_put_contents( $log, str_repeat( 'x', 2097152 ) . "\n" );
        $request();
        expect_same( [ true, 2097153 ], [ $sizes()[0] < 1000, $sizes()[1] ], 'Rotate a log that is one byte too large' );
        // 等鎖的時候別的程序剛輪替完：不再輪替一次（否則會把剛寫的新檔推走、蓋掉舊的）。
        unlink( $dir . '/log-1.tsv' );
        unlink( $dir . '/log-2.tsv' );
        $fill( 2097280 );
        $GLOBALS['before_lock'] = [ 'log.lock' => static fn (): bool => rename( $log, $dir . '/log-1.tsv' ) ];
        $request();
        expect_same( [ true, 2097280, -1, [] ], [ $sizes()[0] < 1000, $sizes()[1], $sizes()[2], $GLOBALS['before_lock'] ], 'Rotate once when two requests want to' );
        // 別的程序正在輪替：這次不輪替，照樣寫。
        $fill( 2097280 );
        $lock = fopen( $dir . '/log.lock', 'c' );
        \flock( $lock, LOCK_EX );
        $request();
        \flock( $lock, LOCK_UN );
        fclose( $lock );
        expect_same( [ true, 2097280 ], [ $sizes()[0] > 2097280, $sizes()[1] ], 'Append while another request rotates' );
        // rename 失敗：4 MB 以前照樣寫，超過就停止追加；計數照常。
        $GLOBALS['rename_fails'] = true;
        $fill( 4194304 );
        $request();
        $grown = $sizes()[0];
        $countBefore = array_sum( json_decode( (string) file_get_contents( $dir . '/cnt/2025121900-g0.json' ), true )['d'] );
        $request();
        $countAfter = array_sum( json_decode( (string) file_get_contents( $dir . '/cnt/2025121900-g0.json' ), true )['d'] );
        expect_same( [ true, $grown, 1 ], [ $grown > 4194304, $sizes()[0], $countAfter - $countBefore ], 'Stop appending above 4 MB, but keep counting' );
        $GLOBALS['rename_fails'] = false;
        $request();
        expect_same( true, $sizes()[0] < 1000, 'Rotate as soon as it works again' );
        // 剩餘空間不到 64 MB：不寫紀錄，計數照常。
        $GLOBALS['free_bytes'] = 67108863;
        $small = $sizes()[0];
        $request();
        expect_same( [ $small, $countAfter + 2 ], [ $sizes()[0], array_sum( json_decode( (string) file_get_contents( $dir . '/cnt/2025121900-g0.json' ), true )['d'] ) ], 'Stop the log when the disk is nearly full, but keep counting' );
        $GLOBALS['free_bytes'] = 67108864;
        $request();
        expect_same( true, $sizes()[0] > $small, 'Exactly 64 MB is enough' );
        $small = $sizes()[0];
        $GLOBALS['free_bytes'] = false;
        $request();
        expect_same( true, $sizes()[0] > $small, 'Go on when the free space is unknown' );
        unset( $GLOBALS['free_bytes'] );
        // 記憶體：離上限不到 2 MB，或拿不到新的區塊而且手上的區塊剩不到 1 MB 時，什麼都不做。
        $mega = 1048576;
        foreach ( [
            [ [ '128M', 100 * $mega, 100 * $mega ], true ],
            [ [ '128M', 126 * $mega, 126 * $mega ], true ],
            [ [ '128M', 126 * $mega + 1, 126 * $mega + 1 ], false ],
            [ [ '128M', 125 * $mega, 128 * $mega ], true ],
            [ [ '128M', 127 * $mega, 128 * $mega ], false ],
            [ [ '128M', 126 * $mega, 126 * $mega + 1 ], false ],
            [ [ '-1', 900 * $mega, 900 * $mega ], true ],
            [ [ '0', 5 * $mega, 5 * $mega ], true ],
            [ [ '1G', 1000 * $mega, 1000 * $mega ], true ],
            [ [ '1g', 1023 * $mega, 1024 * $mega ], false ],
            [ [ '131072K', 126 * $mega, 126 * $mega ], true ],
            [ [ (string) ( 128 * $mega ), 127 * $mega, 127 * $mega ], false ],
        ] as $index => [ $memory, $enough ] ) {
            $GLOBALS['memory'] = $memory;
            expect_same( $enough, call( 'memoryLeft' ), 'Memory left, case ' . $index );
        }
        $GLOBALS['memory'] = [ '128M', 127 * $mega, 128 * $mega ];
        $run( 'miss', [] );
        $before = $files();
        $finish();
        expect_same( $before, $files(), 'Write nothing at the end without memory' );
        unset( $GLOBALS['memory'] );

        // ---------------------------------------------------------------- 計數檔
        $bump = static function ( array $changes, int $slot ) : void {
            call( 'bumpCounters', array_merge( [ 'c' => 'anon', 'r' => 'miss', 's' => 200, 'k' => 'admit', 'd' => 5, 'cpu' => 2, 'gu' => 20 ], $changes ), $slot );
        };
        $counter = $dir . '/cnt/2025121900-g5.json';
        $bump( [], 5 );
        $bump( [ 'd' => 40, 'cpu' => 3, 'gu' => 8 ], 5 );
        $bump( [ 'd' => 1, 'cpu' => 0, 'gu' => 5000 ], 5 );
        $bump( [ 'd' => 70000, 'cpu' => 1, 'gu' => 9, 's' => 503 ], 5 );
        $counts = json_decode( (string) file_get_contents( $counter ), true );
        expect_same( [ 'anon|miss|2xx|admit' => [ 3, 46, 5, 40 ], 'anon|miss|5xx|admit' => [ 1, 70000, 1, 70000 ] ], $counts['n'], 'Add up count, time, CPU and the longest request' );
        // 耗時：5 → ≤8（第 3 格）、40 → ≤64（第 6 格）、1 → ≤1（第 0 格）、70000 → 超過 65536（第 17 格）。
        expect_same( [ 0 => 1, 3 => 1, 6 => 1, 17 => 1 ], array_filter( $counts['d'] ), 'Histogram of the time' );
        // 防護耗時：20 → ≤32（第 2 格）、8 → ≤8（第 0 格）、5000 → 超過 4096（第 10 格）、9 → ≤16（第 1 格）。
        expect_same( [ 0 => 1, 1 => 1, 2 => 1, 10 => 1 ], array_filter( $counts['gu'] ), 'Histogram of the guard cost' );
        // 內容變短（例如壞掉的大檔案）時，檔案尾端不留下舊的位元組。
        file_put_contents( $counter, str_repeat( 'x', 5000 ) );
        $bump( [], 5 );
        $counts = json_decode( (string) file_get_contents( $counter ), true );
        expect_same( [ 'anon|miss|2xx|admit' => [ 1, 5, 2, 5 ] ], $counts['n'] ?? null, 'Start over with a damaged file' );
        file_put_contents( $counter, (string) json_encode( [ 'n' => [ 'anon|miss|2xx|admit' => [ 1, 2 ], 'x' => 1 ], 'd' => [ 1, 2 ], 'gu' => 'x' ] ) );
        $bump( [], 5 );
        $counts = json_decode( (string) file_get_contents( $counter ), true );
        expect_same( [ [ 1, 5, 2, 5 ], 1, 1 ], [ $counts['n']['anon|miss|2xx|admit'], array_sum( $counts['d'] ), array_sum( $counts['gu'] ) ], 'Start over with damaged values' );
        // 磁碟滿：寫不進去或只寫進一部分時，留著原本的計數，頁面上沒有 notice；有空間之後接著算。
        foreach ( [ 'nothing fits' => false, 'only the old size fits' => true ] as $case => $partly ) {
            $bytes = (string) file_get_contents( $counter );
            $GLOBALS['disk_full'] = [ basename( $counter ) => $partly ? strlen( $bytes ) : 0 ];
            $bump( [ 'r' => 'another exit' ], 5 );
            unset( $GLOBALS['disk_full'] );
            clearstatcache();
            expect_same( [ $bytes, [] ], [ (string) file_get_contents( $counter ), $GLOBALS['php_errors'] ], 'Keep the counts when the disk is full: ' . $case );
        }
        $bump( [], 5 );
        expect_same( 2, json_decode( (string) file_get_contents( $counter ), true )['n']['anon|miss|2xx|admit'][0], 'Go on counting once there is space again' );
        // 最多 256 種，其他的合併。
        unlink( $counter );
        for ( $index = 0; $index < 258; $index++ ) {
            $bump( [ 'r' => 'r' . $index ], 5 );
        }
        $bump( [ 'r' => 'r3' ], 5 );
        $counts = json_decode( (string) file_get_contents( $counter ), true );
        expect_same( [ 257, 2, 2 ], [ count( $counts['n'] ), $counts['n']['*|*|*|admit'][0], $counts['n']['anon|r3|2xx|admit'][0] ], 'Group the rest above 256 combinations' );
        expect_same( true, filesize( $counter ) < 20000, 'The counter file stays small' );
        // 彙總沒有在跑時：換到新的一小時，刪掉 72 小時以前的。
        foreach ( [ '2025121523-g1.json', '2025121600-g1.json', '2025121523-over.json', 'other.txt' ] as $name ) {
            file_put_contents( $dir . '/cnt/' . $name, '{}' );
        }
        $bump( [], 5 );
        expect_same( true, is_file( $dir . '/cnt/2025121523-g1.json' ), 'Only slot 0 removes old files' );
        $bump( [], 0 );
        expect_same( true, is_file( $dir . '/cnt/2025121523-g1.json' ), 'Only a new hour removes old files' );
        unlink( $dir . '/cnt/2025121900-g0.json' );
        $bump( [], 0 );
        expect_same( [ false, true, false, true ], array_map( static fn ( string $name ): bool => is_file( $dir . '/cnt/' . $name ), [ '2025121523-g1.json', '2025121600-g1.json', '2025121523-over.json', 'other.txt' ] ),
            'Remove counts older than 72 hours' );
        remove_tree( $dir . '/cnt' );

        // ---------------------------------------------------------------- 快照
        foreach ( [ 'log-0.tsv', 'log-1.tsv', 'log-2.tsv', 'incidents.tsv', 'incident.last', 'fpm.last', 'press.bin' ] as $name ) {
            @unlink( $dir . '/' . $name );
        }
        remove_tree( $dir . '/.info' );
        $full = static fn ( array $values = [] ): array => $status( array_merge( [ 'process-manager' => 'ondemand', 'listen-queue' => 3, 'active-processes' => 8, 'total-processes' => 8, 'max-active-processes' => 8,
            'max-children-reached' => 5, 'procs' => [] ], $values ) );
        // g 索引離 W 還有 3 個以上：不問 FPM。
        $asked = 0;
        $watch = static function () use ( &$asked, $full ): array {
            $asked++;
            return $full();
        };
        $run( 'miss', [], $watch );
        $finish();
        expect_same( [ 0, false ], [ $asked, is_file( $dir . '/incidents.tsv' ) ], 'Do not ask PHP-FPM far from the limit' );
        for ( $index = 0; $index < 5; $index++ ) {
            $occupy( $index );
        }
        $run( 'miss', [], $watch );
        $finish();
        expect_same( 0, $asked, 'Slot 5 of 8 workers does not ask PHP-FPM' );
        $occupy( 5 );
        $run( 'miss', [], $watch );
        expect_same( [ 1, 3, 8 ], [ $asked, get_static( 'record' )['fq'], get_static( 'record' )['fa'] ], 'Slot 6 of 8 workers asks PHP-FPM once' );
        $finish();
        $rows = $tsv( 'log-0.tsv' );
        $last = array_combine( Guard::LOG_COLUMNS, end( $rows ) );
        expect_same( [ '6', '3', '8', true ], [ $last['g'], $last['fq'], $last['fa'], (int) $last['sx'] > 0 ], 'Log the queue, the busy workers and the cost of the snapshot' );
        expect_same( 1, Guard::pressedSeconds( $dir, (int) $clock ), 'Remember the second with evidence' );
        $incident = array_combine( Guard::INCIDENT_COLUMNS, $tsv( 'incidents.tsv' )[0] );
        expect_same( [ 't' => (string) ( $clock * 1000 ), 'n' => '1', 'why' => 'queue,full', 'result' => 'ok', 'fq' => '3', 'fa' => '8', 'ft' => '8', 'fm' => '5', 'w' => '8', 'g' => '6', 'run' => '1', 'top' => 'anon=1' ], $incident,
            'Summarize the snapshot in one line' );
        $snapshot = json_decode( (string) file_get_contents( $dir . '/incidents/incident-1.json' ), true );
        expect_same( [ 1, 1, (int) ( $clock * 1000 ), [ 'queue', 'full' ], 'observe', 8, 'manual', 8, 6, 1 ],
            [ $snapshot['v'], $snapshot['n'], $snapshot['t'], $snapshot['why'], $snapshot['mode'], $snapshot['w'], $snapshot['w_src'], $snapshot['w_now'], $snapshot['g'], $snapshot['pressed'] ], 'Describe the moment in the snapshot' );
        expect_same( [ 'pool' => 'www', 'process-manager' => 'ondemand', 'start-time' => $now - 86400, 'accepted-conn' => 100, 'listen-queue' => 3, 'max-listen-queue' => 0, 'listen-queue-len' => 511, 'idle-processes' => 0,
            'active-processes' => 8, 'total-processes' => 8, 'max-active-processes' => 8, 'max-children-reached' => 5, 'slow-requests' => 0 ], $snapshot['fpm'], 'Keep every pool value' );

        // 10 秒內有證據：池子一直滿時，新請求拿到的是剛放開的那一格，索引不接近 W 也要問，證據才接得下去。
        fclose( $others[0] );
        unset( $others[0] );
        $asked = 0;
        $clock += 1;
        $run( 'miss', [], $watch );
        expect_same( [ 0, 1, 3, 2 ], [ get_static( 'record' )['slot'], $asked, get_static( 'record' )['fq'], Guard::pressedSeconds( $dir, (int) $clock ) ], 'Ask PHP-FPM from any slot while the evidence is recent' );
        $finish();
        expect_same( false, is_file( $dir . '/w.seen' ), 'A low slot says nothing about the number of workers' );
        $clock += 10;
        $run( 'miss', [], $watch );
        $finish();
        expect_same( [ 1, 2 ], [ $asked, Guard::pressedSeconds( $dir, (int) $clock ) ], 'Stop asking 10 seconds after the last evidence' );
        $clock -= 11;
        $occupy( 0 );

        // 看過的忙碌數比 W 多時以它為準：8 個忙碌、有人排隊還不算塞住；沒有人排隊時也不算。
        unlink( $dir . '/press.bin' );
        file_put_contents( $dir . '/w.seen', '16' );
        $run( 'miss', [], $watch );
        $finish();
        expect_same( [ false, '16' ], [ is_file( $dir . '/press.bin' ), file_get_contents( $dir . '/w.seen' ) ], 'Use the busy workers seen to judge the evidence' );
        unlink( $dir . '/w.seen' );
        $run( 'miss', [], static fn (): array => $full( [ 'listen-queue' => 0 ] ) );
        $finish();
        expect_same( [ false, false ], [ is_file( $dir . '/press.bin' ), is_file( $dir . '/w.seen' ) ], 'Asking PHP-FPM is not evidence by itself' );
        // 第 9 個同時處理中的請求：W（8）填得太低。
        $occupy( 6 );
        $occupy( 7 );
        $run( 'miss', [], $watch );
        $finish();
        expect_same( '9', file_get_contents( $dir . '/w.seen' ), 'Remember that nine requests ran at the same time' );
        unlink( $dir . '/w.seen' );
        foreach ( [ 6, 7 ] as $index ) {
            fclose( $others[ $index ] );
            unset( $others[ $index ] );
        }

        // W 未知時第 7 個同時處理中的請求開始問。
        $store( array_merge( $payload, [ 'workers' => 0, 'workers_src' => '', 'slots' => 32 ] ) );
        $asked = 0;
        $run( 'miss', [], $watch );
        $finish();
        fclose( $others[5] );
        unset( $others[5] );
        unlink( $dir . '/press.bin' );
        $run( 'miss', [], $watch );
        $finish();
        expect_same( 1, $asked, 'With an unknown limit, ask PHP-FPM from slot 6' );
        $store( $payload );
        $occupy( 5 );

        // 頻率：60 秒內只有一份；沒拍成的每秒最多記一行。
        unlink( $dir . '/incidents.tsv' );
        $again = static function () use ( $run, $finish, $full ): void {
            $run( 'miss', [], static fn (): array => $full() );
            $finish();
        };
        $results = static fn (): array => array_map( static fn ( array $line ): string => array_combine( Guard::INCIDENT_COLUMNS, $line )['result'], $tsv( 'incidents.tsv' ) );
        $again();
        touch( $dir . '/incidents.tsv', (int) $clock );
        $again();
        $again();
        expect_same( [ 'rate' ], $results(), 'Note at most one skipped snapshot per second' );
        touch( $dir . '/incidents.tsv', (int) $clock - 1 );
        $again();
        expect_same( [ 'rate', 'rate' ], $results(), 'Note a skipped snapshot in the next second' );
        $clock += 59;
        touch( $dir . '/incidents.tsv', 1 );
        $again();
        expect_same( false, is_file( $dir . '/incidents/incident-2.json' ), 'Wait 60 seconds between snapshots' );
        $clock += 1;
        $again();
        expect_same( [ true, "2\t" . (int) $clock ], [ is_file( $dir . '/incidents/incident-2.json' ), file_get_contents( $dir . '/incident.last' ) ], 'Take the next snapshot after 60 seconds' );
        // 別的程序正在拍、空間不夠。
        unlink( $dir . '/incidents.tsv' );
        $clock += 60;
        $lock = fopen( $dir . '/incident.lock', 'c' );
        \flock( $lock, LOCK_EX );
        $again();
        \flock( $lock, LOCK_UN );
        fclose( $lock );
        touch( $dir . '/incidents.tsv', 1 );
        $GLOBALS['free_bytes'] = 1000;
        $again();
        unset( $GLOBALS['free_bytes'] );
        expect_same( [ [ 'lock', 'space' ], false ], [ $results(), is_file( $dir . '/incidents/incident-3.json' ) ], 'Say why a snapshot was skipped' );
        // 時鐘往回調：不會永遠等。
        file_put_contents( $dir . '/incident.last', "48\t" . ( (int) $clock + 5000 ) );
        $again();
        expect_same( true, is_file( $dir . '/incidents/incident-49.json' ), 'A clock that went back does not stop the snapshots' );
        // 檔名輪流覆寫 50 個。
        $clock += 60;
        $again();
        $clock += 60;
        $again();
        expect_same( [ [ 'incident-0.json', 'incident-1.json', 'incident-2.json', 'incident-49.json' ], 51 ],
            [ array_values( array_diff( scandir( $dir . '/incidents' ), [ '.', '..' ] ) ), json_decode( (string) file_get_contents( $dir . '/incidents/incident-1.json' ), true )['n'] ], 'Reuse 50 file names' );
        // incidents.tsv 超過 1 MB 時改名。
        file_put_contents( $dir . '/incidents.tsv', str_repeat( "x\n", 600000 ) );
        $clock += 60;
        $again();
        expect_same( [ 1, 1200000 ], [ count( $tsv( 'incidents.tsv' ) ), filesize( $dir . '/incidents.tsv.1' ) ], 'Rotate the incident list at 1 MB' );
        // 沒有 FPM 狀態：只憑 g 索引。
        $clock += 60;
        $run( 'miss', [] );
        $finish();
        $lines = $tsv( 'incidents.tsv' );
        $last = array_combine( Guard::INCIDENT_COLUMNS, end( $lines ) );
        $number = (int) $last['n'];
        $snapshot = json_decode( (string) file_get_contents( $dir . '/incidents/incident-' . $number % 50 . '.json' ), true );
        expect_same( [ 'slots', 'ok', '-', '-', '6', null, 0, [] ], [ $last['why'], $last['result'], $last['fq'], $last['fa'], $last['g'], $snapshot['fpm'], $snapshot['w_now'], $snapshot['processes'] ], 'Take a snapshot without PHP-FPM status' );
        $taken = static fn ( int $n ): bool => is_file( $dir . '/incidents/incident-' . $n % 50 . '.json' );
        // 問 FPM 失敗一次：不知道現在的狀態，不拍（也不用掉這 60 秒的那一份），下一個請求問到了再拍。
        $clock += 60;
        unlink( $dir . '/incidents.tsv' );
        $run( 'miss', [], static fn () => false );
        $finish();
        expect_same( [ false, $number ], [ is_file( $dir . '/incidents.tsv' ), (int) file_get_contents( $dir . '/incident.last' ) ], 'Skip the snapshot when PHP-FPM does not answer' );
        $again();
        $number++;
        expect_same( [ [ 'ok' ], true ], [ $results(), $taken( $number ) ], 'Take it with the next request' );
        // 等鎖的時候別的程序剛拍完：不再拍一份。
        unlink( $dir . '/incidents.tsv' );
        $clock += 60;
        $number++;
        $GLOBALS['before_lock'] = [ 'incident.lock' => static fn () => file_put_contents( $dir . '/incident.last', $number . "\t" . (int) $clock ) ];
        $again();
        expect_same( [ [ 'rate' ], false, [] ], [ $results(), $taken( $number + 1 ), $GLOBALS['before_lock'] ], 'Take one snapshot when two requests want to' );
        // 拍的途中出錯：60 秒內不再試。
        $clock += 60;
        $number++;
        set_error_handler( static function ( int $severity, string $message ): bool {
            throw new ErrorException( $message, 0, $severity );
        }, E_WARNING );
        $run( 'miss', [], static fn (): array => $full( [ 'procs' => [ [ 'pid' => new stdClass() ] ] ] ) );
        restore_error_handler();
        $finish();
        $again();
        expect_same( [ true, false, $number . "\t" . (int) $clock ], [ is_file( $dir . '/guard-error.json' ), $taken( $number ), file_get_contents( $dir . '/incident.last' ) ], 'Do not try a broken snapshot again at once' );
        unlink( $dir . '/guard-error.json' );

        // 內容：每個程序的網址只留形狀與參數名稱，程式路徑去掉網站路徑；清除紀錄只留最近 10 分鐘。
        $clock += 60;
        $GLOBALS['processes'] = [
            [ 'pid' => 71, 'state' => 'Running', 'start-time' => $now, 'requests' => 9, 'request-duration' => 2500000, 'request-method' => 'GET', 'request-uri' => '/product/81234/?token=SECRET&utm_source=x', 'query-string' => 'token=SECRET&utm_source=x',
                'request-length' => 12, 'user' => '-', 'script' => ABSPATH . 'index.php', 'last-request-cpu' => 12.345, 'last-request-memory' => 4096 ],
            [ 'pid' => 72, 'state' => 'Idle', 'request-duration' => 100, 'request-uri' => '/a?b=1', 'script' => '/srv/other-site/private/index.php' ],
            // fpm_get_status() 的 request-uri 是程式的路徑，參數在 query-string。
            [ 'pid' => 73, 'state' => 'Running', 'request-uri' => '/index.php', 'query-string' => 's=SECRET&x=1', 'script' => ABSPATH . 'wp-admin/admin-ajax.php' ],
            [ 'pid' => 74, 'state' => 'Running', 'request-uri' => '/reset/&key=SECRET', 'query-string' => 'SECRET', 'request-method' => '<b>', 'script' => ABSPATH . 'index.php' ],
        ];
        file_put_contents( $dir . '/purges.tsv', implode( "\n", [ ( $clock - 601 ) * 1000 . "\tsite\told", ( $clock - 600 ) * 1000 + 1 . "\tsite\tnew", ( $clock - 1 ) * 1000 . "\tpage\tnewest" ] ) . "\n" );
        $run( 'miss', [], static fn (): array => $full( [ 'procs' => $GLOBALS['processes'] ] ) );
        $finish();
        $snapshot = json_decode( (string) file_get_contents( $dir . '/incidents/incident-' . ( $number + 1 ) % 50 . '.json' ), true );
        expect_same( [
            [ 'pid' => 71, 'state' => 'Running', 'ms' => 2500, 'requests' => 9, 'm' => 'GET', 'lp' => '/product/:n/', 'q' => '?token,utm_source', 'script' => 'index.php', 'cpu' => 12.35, 'mem' => 4096, 'length' => 12 ],
            [ 'pid' => 72, 'state' => 'Idle', 'ms' => 0, 'requests' => 0, 'm' => '', 'lp' => '/a', 'q' => '?b', 'script' => '…/index.php', 'cpu' => 0, 'mem' => 0, 'length' => 0 ],
            [ 'pid' => 73, 'state' => 'Running', 'ms' => 0, 'requests' => 0, 'm' => '', 'lp' => '/index.php', 'q' => '?x,s', 'script' => 'wp-admin/admin-ajax.php', 'cpu' => 0, 'mem' => 0, 'length' => 0 ],
            [ 'pid' => 74, 'state' => 'Running', 'ms' => 0, 'requests' => 0, 'm' => 'other', 'lp' => '/reset/:q', 'q' => '?~', 'script' => 'index.php', 'cpu' => 0, 'mem' => 0, 'length' => 0 ],
        ], $snapshot['processes'], 'Describe every PHP-FPM process without private values' );
        expect_same( [ ( $clock - 600 ) * 1000 + 1 . "\tsite\tnew", ( $clock - 1 ) * 1000 . "\tpage\tnewest" ], $snapshot['purges'], 'Add the purges of the last 10 minutes' );
        unlink( $dir . '/purges.tsv' );

        // 誰正在跑：有 FPM 的程序清單時以它為準；沒有時看開始時間（180 秒內）。結束標記一律不算。
        remove_tree( $dir . '/.info' );
        mkdir( $dir . '/.info' );
        $holder = static function ( int $slot, int $pid, float $age, bool $ended = false, string $class = 'anon' ) use ( $dir, &$clock ): void {
            $values = [ (string) (int) ( ( $clock - $age ) * 1000 ), $pid, $class, 'Q', 'query', 'GET', 'home', '/', 'abcdef01', 'pub', 'browser' ];
            file_put_contents( $dir . '/.info/g' . $slot, implode( "\t", $values ) . "\n" . ( $ended ? "end\t1\n" : '' ) );
        };
        $holder( 0, 100, 2.0 );
        $holder( 1, 101, 2.0, true );
        $holder( 2, 102, 400.0 );
        $holder( 3, 103, 5.0 );
        $holder( 4, 104, 5.0 );
        file_put_contents( $dir . '/.info/g5', "broken\n" );
        $holder( 12, 105, 1.0 );
        $running = static fn ( array $processes ): array => array_column( call( 'runningHolders', 12, $processes, $clock ), 'ms', 'slot' );
        expect_same( [ 0 => 2000, 3 => 5000, 4 => 5000 ], $running( [] ), 'Without a process list, count holders younger than 180 seconds' );
        $process = static fn ( int $pid, float $seconds, string $state = 'Running' ): array => [ 'pid' => $pid, 'state' => $state, 'request-duration' => (int) ( $seconds * 1000000 ) ];
        // 102 真的跑了 400 秒；103 已經閒置；104 的工作程序正在處理 1 秒前才開始的下一個請求。
        expect_same( [ 0 => 2000, 2 => 400000 ], $running( [ $process( 100, 2.1 ), $process( 101, 1.0 ), $process( 102, 400.0 ), $process( 103, 5.0, 'Idle' ), $process( 104, 1.0 ) ] ), 'With a process list, trust PHP-FPM' );
        expect_same( [ 'slot' => 0, 'ms' => 2000, 'pid' => 100, 'c' => 'anon', 'fl' => 'Q', 'r' => 'query', 'm' => 'GET', 'pk' => 'home', 'lp' => '/', 'src' => 'abcdef01', 'st' => 'pub', 'ua' => 'browser' ],
            call( 'runningHolders', 12, [], $clock )[0], 'Describe a running request' );
        $holder( 0, 100, 179.9 );
        $holder( 3, 103, 180.0 );
        expect_same( [ 0, 4 ], array_keys( $running( [] ) ), 'A holder without an end mark counts for 180 seconds' );
        $holder( 0, 0, 170.0 );
        $holder( 3, 0, 190.0 );
        expect_same( [ 0 => 170000, 4 => 5000 ], $running( [ $process( 104, 5.0 ) ] ), 'A holder without a process number counts for 180 seconds' );
        // 摘要列出各類別的數目，多的在前（這個請求自己是 anon）。
        $clock += 60;
        $number++;
        remove_tree( $dir . '/.info' );
        mkdir( $dir . '/.info' );
        $holder( 0, 100, 2.0 );
        $holder( 1, 101, 2.0, false, 'tele' );
        $holder( 2, 102, 2.0, false, 'tele' );
        $holder( 3, 103, 2.0, false, 'tele' );
        $again();
        $lines = $tsv( 'incidents.tsv' );
        $last = array_combine( Guard::INCIDENT_COLUMNS, end( $lines ) );
        expect_same( [ 'ok', '5', 'tele=3,anon=2' ], [ $last['result'], $last['run'], $last['top'] ], 'Count the running requests by class' );

        // 大小：超過 64 KB 時依序截短：清除紀錄剩 50 行、程序剩 64 個，還是太大就不留清除紀錄。
        $long = '/' . implode( '/', array_fill( 0, 9, str_repeat( '香', 30 ) ) ) . '/';
        $GLOBALS['processes'] = array_map( static fn ( int $pid ): array => [ 'pid' => $pid, 'state' => 'Running', 'request-duration' => 1000, 'request-method' => 'GET',
            'request-uri' => $long . '?' . implode( '&', array_map( static fn ( int $i ): string => 'parameter_number_' . $i . '=1', range( 1, 9 ) ) ), 'script' => ABSPATH . 'index.php' ], range( 1, 256 ) );
        foreach ( [
            'nothing to shorten'     => [ 3, 100, 3, 200, false ],
            'too many purges'        => [ 3, 400, 3, 50, true ],
            'too many processes'     => [ 256, 400, 64, 50, true ],
            'both, with long purges' => [ 256, 900, 64, 0, true ],
        ] as $case => [ $many, $length, $keptProcesses, $keptPurges, $cut ] ) {
            $clock += 60;
            $number++;
            $purges = array_map( static fn ( int $index ): string => ( $clock - 1 ) * 1000 + $index . "\t" . str_repeat( 'p', $length ), range( 100, 399 ) );
            file_put_contents( $dir . '/purges.tsv', implode( "\n", $purges ) . "\n" );
            $run( 'miss', [], static fn (): array => $full( [ 'procs' => array_slice( $GLOBALS['processes'], 0, $many ) ] ) );
            $finish();
            $path = $dir . '/incidents/incident-' . ( $number + 1 ) % 50 . '.json';
            clearstatcache();
            $snapshot = json_decode( (string) file_get_contents( $path ), true );
            // 清除紀錄只讀檔案的最後 64 KB（被截斷的第一行不算），最多 200 行；留下的都是最新的。
            expect_same( [ true, $cut, $keptProcesses ], [ filesize( $path ) <= 65536, isset( $snapshot['cut'] ), count( $snapshot['processes'] ) ], 'Keep a snapshot within 64 KB: ' . $case );
            expect_same( $keptPurges === 0 ? [] : array_slice( $purges, - $keptPurges ), $snapshot['purges'], 'Keep the newest purges: ' . $case );
        }
        unlink( $dir . '/purges.tsv' );
        array_map( 'fclose', $others );
        $others = [];

        // ---------------------------------------------------------------- 錯誤
        for ( $index = 0; $index < 6; $index++ ) {
            $occupy( $index );
        }
        $broken = static function (): array {
            throw new LogicException( 'status failed' );
        };
        $run( 'miss', [], $broken );
        $error = json_decode( (string) file_get_contents( $dir . '/guard-error.json' ), true );
        expect_same( [ 'LogicException', 'status failed', 'early-guard.php', PHP_VERSION, true ], [ $error['class'], $error['message'], $error['file'], $error['php'], abs( $error['t'] - time() ) < 60 ], 'Note a failure of the guard and go on' );
        $finish();
        expect_same( '6', array_combine( Guard::LOG_COLUMNS, array_slice( $tsv( 'log-0.tsv' ), -1 )[0] )['g'], 'The request is still logged after a failure' );
        file_put_contents( $dir . '/guard-error.json', 'kept' );
        $run( 'miss', [], $broken );
        $finish();
        expect_same( 'kept', file_get_contents( $dir . '/guard-error.json' ), 'Note at most one failure per minute' );
        touch( $dir . '/guard-error.json', time() - 61 );
        $run( 'miss', [], $broken );
        $finish();
        expect_same( true, str_contains( (string) file_get_contents( $dir . '/guard-error.json' ), 'status failed' ), 'Note the next failure after a minute' );
        array_map( 'fclose', $others );
        // 還不知道防護資料夾能不能用就出錯（例如主機停用了 lstat()）：不在別的地方留下檔案。
        set_static( 'dir', '' );
        call( 'fail', new LogicException( 'no folder yet' ) );
        // 防護資料夾在請求途中被刪掉（清空 tmpfs）：照樣放行，不重建資料夾。
        $run( 'miss', [] );
        set_static( 'held', [] );
        remove_tree( $dir );
        $finish();
        expect_same( false, is_dir( $dir ), 'Never create the guard folder itself' );
        expect_same( [ [], [] ], [ $GLOBALS['outside'] ?? [], $GLOBALS['php_errors'] ], 'Write nothing outside the guard folder, and leave no PHP warning or notice' );
    } finally {
        set_static( 'held', [] );
        foreach ( $others ?? [] as $handle ) {
            if ( is_resource( $handle ) ) {
                fclose( $handle );
            }
        }
        remove_tree( $root );
    }
    expect_same( false, is_dir( $root ), 'Clean up' );
    echo 'Early guard checks passed (', $checked, ' label rows, ', $combinations, " evidence combinations).\n";
}
