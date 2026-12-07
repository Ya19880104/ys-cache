<?php

namespace YangSheep\Cache {
    /** 測試替身：設定與其他快取外掛（$GLOBALS['blocking']）。 */
    final class YSCache {
        public static function settings( bool $fresh = false ): array {
            return [ 'enabled' => true, 'early' => true ];
        }

        public static function blockingCache( ?array $settings = null ): string {
            return $GLOBALS['blocking'] ?? '';
        }
    }

    /** 測試替身：提前快取的條件與 drop-in（$GLOBALS['wanted']、$GLOBALS['owned']），記錄 attachSoon() 的次數。 */
    final class YSCacheEarly {
        public static function wanted( array $settings ): bool {
            return $GLOBALS['wanted'] ?? true;
        }

        public static function host(): string {
            return $GLOBALS['host'] ?? 'store.example.test';
        }

        public static function owned(): bool {
            return $GLOBALS['owned'] ?? false;
        }

        public static function attachSoon(): void {
            $GLOBALS['attach_soon'] = ( $GLOBALS['attach_soon'] ?? 0 ) + 1;
        }
    }
}

namespace {
    use YangSheep\Cache\YSCacheWpConfig as Config;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    function apply_filters( string $hook, $value, ...$args ) {
        return array_key_exists( $hook, $GLOBALS['filters'] ?? [] ) ? $GLOBALS['filters'][ $hook ] : $value;
    }

    function is_multisite(): bool {
        return $GLOBALS['multisite'] ?? false;
    }

    function wp_doing_ajax(): bool {
        return $GLOBALS['ajax'] ?? false;
    }

    function current_user_can( string $capability ): bool {
        return $GLOBALS['can'] ?? true;
    }

    function add_action( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
        $GLOBALS['hooks'][ $hook ][] = $callback;
        return true;
    }

    function __( string $text, string $domain = 'default' ): string {
        return $text;
    }

    function esc_html( string $text ): string {
        return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
    }

    function esc_html__( string $text, string $domain = 'default' ): string {
        return esc_html( $text );
    }

    function esc_url( string $url ): string {
        return $url;
    }

    function admin_url( string $path ): string {
        return 'https://store.example.test/wp-admin/' . $path;
    }

    function get_current_screen() {
        return isset( $GLOBALS['screen'] ) ? (object) [ 'id' => $GLOBALS['screen'] ] : null;
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
        }
    }

    /** 以另一個 PHP 程序執行（不經過命令列殼層），回傳輸出（含錯誤訊息）。 */
    function run_php( array $arguments ): string {
        $process = proc_open( array_merge( [ PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1' ], $arguments ), [ 1 => [ 'pipe', 'w' ], 2 => [ 'redirect', 1 ] ], $pipes );
        if ( ! is_resource( $process ) ) {
            throw new RuntimeException( 'Could not start a PHP process.' );
        }
        $output = (string) stream_get_contents( $pipes[1] );
        fclose( $pipes[1] );
        proc_close( $process );
        return $output;
    }

    function remove_tree( string $path ): void {
        if ( is_link( $path ) || is_file( $path ) ) {
            @chmod( $path, 0644 );
            unlink( $path );
            return;
        }
        if ( ! is_dir( $path ) ) {
            return;
        }
        foreach ( scandir( $path ) as $name ) {
            if ( $name !== '.' && $name !== '..' ) {
                remove_tree( $path . '/' . $name );
            }
        }
        rmdir( $path );
    }

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-wp-config-test-' . bin2hex( random_bytes( 8 ) );
    define( 'ABSPATH', $root . '/site/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    define( 'YS_CACHE_DIR', dirname( __DIR__ ) . '/' );
    if ( in_array( '--wp-cache-on', $argv, true ) ) {
        define( 'WP_CACHE', true );
    }
    if ( ! mkdir( WP_CONTENT_DIR, 0755, true ) ) {
        throw new RuntimeException( 'Could not set up isolated WordPress fixture directories.' );
    }

    try {
        require YS_CACHE_DIR . 'src/YSCacheWpConfig.php';

        if ( in_array( '--wp-cache-on', $argv, true ) ) {
            file_put_contents( ABSPATH . 'wp-config.php', "<?php\nrequire_once ABSPATH . 'wp-settings.php';\n" );
            expect_same( 'on', Config::ensure( [] ), 'WP_CACHE already on leaves wp-config.php alone' );
            expect_same( "<?php\nrequire_once ABSPATH . 'wp-settings.php';\n", file_get_contents( ABSPATH . 'wp-config.php' ), 'Nothing is written while WP_CACHE is on' );
            echo "wp-cache-on ok\n";
            return;
        }

        $line = Config::LINE;
        $require = "require_once ABSPATH . 'wp-settings.php';";
        $sample = "<?php\n/**\n * The base configuration for WordPress\n */\n\n// ** Database settings ** //\ndefine( 'DB_NAME', 'database_name_here' );\n\n"
            . "/* Add any custom values between this line and the \"stop editing\" line. */\n\n\n\n/* That's all, stop editing! Happy publishing. */\n\n"
            . "/** Absolute path to the WordPress directory. */\nif ( ! defined( 'ABSPATH' ) ) {\n\tdefine( 'ABSPATH', __DIR__ . '/' );\n}\n\n"
            . "/** Sets up WordPress vars and included files. */\n" . $require . "\n";
        $inserted = str_replace( $require, $line . "\n" . $require, $sample );
        $plan = static fn ( string $code ): array => Config::plan( $code );
        $status = static fn ( string $code ): string => Config::plan( $code )['status'];

        // 一般的 wp-config.php：加在載入 wp-settings.php 的那一行上面，再分析一次就不需要再改。
        expect_same( [ 'status' => 'change', 'code' => $inserted ], $plan( $sample ), 'The setting goes right above the line that loads wp-settings.php' );
        expect_same( 'present', $status( $inserted ), 'A file with the YS CACHE line needs no second line' );
        expect_same( 1, substr_count( $inserted, "define( 'WP_CACHE'" ), 'Exactly one definition is added' );

        // Windows 換行：加入的那一行也用 \r\n。
        $crlf = str_replace( "\n", "\r\n", $sample );
        expect_same( str_replace( $require, $line . "\r\n" . $require, $crlf ), $plan( $crlf )['code'] ?? null, 'CRLF files get a CRLF line' );

        // 縮排：沿用那一行的縮排。
        $indented = str_replace( $require, "\t" . $require, $sample );
        expect_same( str_replace( "\t" . $require, "\t" . $line . "\n\t" . $require, $indented ), $plan( $indented )['code'] ?? null, 'The added line keeps the indentation' );

        // 註解與字串裡的 define 不算數。
        foreach ( [
            "// define( 'WP_CACHE', true );\n",
            "# define( 'WP_CACHE', true );\n",
            "/* define( 'WP_CACHE', true ); */\n",
            "/** define( 'WP_CACHE', true ); */\n",
            "\$note = \"define( 'WP_CACHE', true );\";\n",
            "\$note = <<<TXT\ndefine( 'WP_CACHE', true );\nTXT;\n",
            "\$note = 'define( \"WP_CACHE\", true );';\n",
        ] as $inactive ) {
            $code = str_replace( "/* That's all", $inactive . "/* That's all", $sample );
            expect_same( str_replace( $require, $line . "\n" . $require, $code ), $plan( $code )['code'] ?? null, 'Inactive text is not a definition: ' . trim( $inactive ) );
        }

        // 其他物件的 define 方法、不同大小寫的常數名稱不是 WP_CACHE 的定義。
        foreach ( [ "\$config->define( 'WP_CACHE', false );\n", "\$config?->define( 'WP_CACHE', false );\n", "Config::define( 'WP_CACHE', false );\n", "define( 'wp_cache', false );\n" ] as $unrelated ) {
            $code = str_replace( "/* That's all", "class Config { public static function define( \$a, \$b ) {} }\n\$config = null;\n" . $unrelated . "/* That's all", $sample );
            expect_same( 'change', $status( $code ), 'Not a WP_CACHE definition: ' . trim( $unrelated ) );
            expect_same( 'present', $status( $plan( $code )['code'] ), 'One line is added: ' . trim( $unrelated ) );
        }

        // 唯一的定義是頂層的 false（例如 WP Rocket 停用時寫的那一行）：只把 false 換成 true。
        foreach ( [
            [ "define( 'WP_CACHE', false ); // Added by WP Rocket", "define( 'WP_CACHE', true ); // Added by WP Rocket" ],
            [ "define('WP_CACHE', FALSE);", "define('WP_CACHE', true);" ],
            [ "define(\"WP_CACHE\", false);", "define(\"WP_CACHE\", true);" ],
            [ "\\define( 'WP_CACHE', \\false );", "\\define( 'WP_CACHE', true );" ],
            [ "define( 'WP_CACHE', 0 );", "define( 'WP_CACHE', true );" ],
            [ "define('WP_CACHE',false);//x", "define('WP_CACHE',true);//x" ],
            [ "define( 'WP_CACHE', false, true );", "define( 'WP_CACHE', true, true );" ],
            [ "define( /* cache */ 'WP_CACHE', /* off */ false );", "define( /* cache */ 'WP_CACHE', /* off */ true );" ],
        ] as [ $before, $after ] ) {
            $code = "<?php\n" . $before . "\n" . substr( $sample, 6 );
            expect_same( "<?php\n" . $after . "\n" . substr( $sample, 6 ), $plan( $code )['code'] ?? null, 'Only the false value changes: ' . $before );
        }
        $top = "<?php define( 'WP_CACHE', false ); ?>\n<?php\n" . substr( $sample, 6 );
        expect_same( str_replace( 'false', 'true', $top ), $plan( $top )['code'] ?? null, 'A definition closed by ?> is changed in place' );

        // YS CACHE 的那一行已在，WP Rocket 停用時又在最上面寫了 false：把那個 false 改成 true，不再加一行。
        $rocketAgain = "<?php\ndefine( 'WP_CACHE', false ); // Added by WP Rocket\n" . substr( $inserted, 6 );
        expect_same( "<?php\ndefine( 'WP_CACHE', true ); // Added by WP Rocket\n" . substr( $inserted, 6 ), $plan( $rocketAgain )['code'] ?? null, 'An earlier false is changed instead of adding a line' );

        // 已經是 true（這個請求卻仍是關閉的）：不改。
        foreach ( [ "define( 'WP_CACHE', true );", "define( 'WP_CACHE', 1 );", "define( 'WP_CACHE', \\TRUE );" ] as $true ) {
            expect_same( 'present', $status( "<?php\n" . $true . "\n" . substr( $sample, 6 ) ), 'An existing true definition is left alone: ' . $true );
        }

        // YS CACHE 不改的定義：運算式、多個定義、條件裡的定義、const。
        foreach ( [
            "define( 'WP_CACHE', getenv( 'WP_CACHE' ) === 'on' );",
            "define( 'WP_CACHE', \$cache );",
            "if ( \$a ) { define( 'WP_CACHE', true ); } else { define( 'WP_CACHE', false ); }",
            "if ( ! defined( 'WP_CACHE' ) ) { define( 'WP_CACHE', false ); }",
            "defined( 'WP_CACHE' ) || define( 'WP_CACHE', false );",
            "if ( \$a )\n    define( 'WP_CACHE', false );",
            "@define( 'WP_CACHE', false );",
            "function ys_cache_off() { define( 'WP_CACHE', false ); }",
            "const WP_CACHE = false;",
            "const YS_A = 1, WP_CACHE = false;",
            "define( 'WP_CACHE', false );\ndefine( 'WP_CACHE', false );",
        ] as $defined ) {
            expect_same( 'defined', $status( "<?php\n\$a = \$cache = false;\n" . $defined . "\n" . substr( $sample, 6 ) ), 'Left for the site owner: ' . $defined );
        }

        // 載入 wp-settings.php 之後才定義的不會生效：照樣加在前面。
        foreach ( [ "define( 'WP_CACHE', true );", "define( 'WP_CACHE', false );" ] as $late ) {
            $code = $sample . $late . "\n";
            expect_same( $inserted . $late . "\n", $plan( $code )['code'] ?? null, 'A definition after wp-settings.php does not count: ' . $late );
        }

        // 找不到唯一一行頂層的載入 wp-settings.php：不改。
        foreach ( [
            "<?php\nrequire __DIR__ . '/../config/wp-config-real.php';\n",
            "<?php\nif ( \$a ) {\n\trequire_once ABSPATH . 'wp-settings.php';\n} else {\n\trequire_once ABSPATH . 'wp-settings.php';\n}\n",
            "<?php\nrequire_once ABSPATH . 'wp-settings.php';\nrequire_once ABSPATH . 'wp-settings.php';\n",
            "<?php\nif ( \$a )\n\trequire_once ABSPATH . 'wp-settings.php';\n",
            "<?php\nif ( \$a ) {\n\trequire_once ABSPATH . 'wp-settings.php';\n}\n",
            "<?php\nif ( \$a ) :\n\tdefine( 'YS_A', 1 );\nendif;\nrequire_once ABSPATH . 'wp-settings.php';\n",
        ] as $anchor ) {
            expect_same( 'anchor', $status( $anchor ), 'No single top-level wp-settings.php line: ' . $anchor );
        }

        // 其他載入 wp-settings.php 的寫法。
        foreach ( [
            "require_once( ABSPATH . 'wp-settings.php' );",
            "require_once __DIR__ . '/wp-settings.php';",
            "require \"{\$dir}/wp-settings.php\";",
            "include_once ABSPATH . \"wp-settings.php\";",
        ] as $load ) {
            $code = "<?php\n\$dir = __DIR__;\n" . $load . "\n";
            expect_same( "<?php\n\$dir = __DIR__;\n" . $line . "\n" . $load . "\n", $plan( $code )['code'] ?? null, 'Another way to load wp-settings.php: ' . $load );
        }

        // 同一行前面還有別的程式碼：自成一行插在它前面，語法仍然正確。
        $sameLine = "<?php define( 'ABSPATH', __DIR__ . '/' ); " . $require . "\n";
        expect_same( "<?php define( 'ABSPATH', __DIR__ . '/' ); \n" . $line . "\n" . $require . "\n", $plan( $sameLine )['code'] ?? null, 'A require after other code on its line' );
        $openTag = "<?php " . $require;
        expect_same( "<?php \n" . $line . "\n" . $require, $plan( $openTag )['code'] ?? null, 'A require right after the opening tag' );

        // declare、BOM、結尾的 PHP 結束標記。
        foreach ( [ "<?php\ndeclare( strict_types = 1 );\n", "\xEF\xBB\xBF<?php\n" ] as $head ) {
            $code = $head . substr( $sample, 6 );
            expect_same( $head . substr( $inserted, 6 ), $plan( $code )['code'] ?? null, 'Inserted below the file head: ' . bin2hex( substr( $head, 0, 3 ) ) );
        }
        expect_same( $inserted . "?>\n", $plan( $sample . "?>\n" )['code'] ?? null, 'A closing tag at the end' );

        // 語法錯誤：不改。
        expect_same( 'error', $status( "<?php\ndefine( 'WP_CACHE', false\n" . $require . "\n" ), 'A file with a syntax error is left alone' );

        // 實際執行改過的 wp-config.php：WP_CACHE 是 true，沒有任何警告；前面引入的設定檔已經定義時沿用它，也沒有警告。
        $site = $root . '/run/';
        mkdir( $site );
        file_put_contents( $site . 'wp-settings.php', "<?php\necho 'WP_CACHE=', var_export( defined( 'WP_CACHE' ) ? WP_CACHE : null, true ), \"\\n\";\n" );
        $runner = $root . '/runner.php';
        file_put_contents( $runner, "<?php\nset_error_handler( static function ( int \$level, string \$message ): bool { echo 'PHP: ', \$message, \"\\n\"; return true; } );\nrequire \$argv[1];\n" );
        $execute = static function ( string $code ) use ( $site, $runner ): string {
            file_put_contents( $site . 'wp-config.php', $code );
            return trim( run_php( [ $runner, $site . 'wp-config.php' ] ) );
        };
        expect_same( 'WP_CACHE=NULL', $execute( $sample ), 'Fixture: the sample runs without WP_CACHE' );
        expect_same( 'WP_CACHE=true', $execute( $inserted ), 'The added line turns on WP_CACHE' );
        expect_same( 'WP_CACHE=true', $execute( $plan( $rocketAgain )['code'] ), 'The changed WP Rocket line turns on WP_CACHE without a warning' );
        file_put_contents( $site . 'application.php', "<?php\ndefine( 'WP_CACHE', false );\n" );
        $bedrock = "<?php\nrequire_once __DIR__ . '/application.php';\ndefine( 'ABSPATH', __DIR__ . '/' );\n" . $require . "\n";
        $bedrockPlan = $plan( $bedrock );
        expect_same( 'change', $bedrockPlan['status'], 'A config file that includes another one gets the guarded line' );
        expect_same( 'WP_CACHE=false', $execute( $bedrockPlan['code'] ), 'An earlier definition in an included file wins without a warning' );
        expect_same( 'present', $status( $bedrockPlan['code'] ), 'The guarded line is not added twice' );
        $twice = str_replace( $line, $line . "\n" . $line, $inserted );
        expect_same( 'WP_CACHE=true', $execute( $twice ), 'Even a duplicated YS CACHE line does not warn' );
        $lateRun = $inserted . "define( 'WP_CACHE', true );\n";
        expect_same( 'present', $status( $lateRun ), 'Fixture: a late definition stays where it is' );

        // ensure()：實際寫入 wp-config.php。
        $configFile = ABSPATH . 'wp-config.php';
        $temporaries = static fn (): array => array_merge( glob( ABSPATH . '.ys-cache-wp-config-*' ) ?: [], glob( dirname( ABSPATH ) . '/.ys-cache-wp-config-*' ) ?: [] );
        file_put_contents( $configFile, $sample );
        if ( DIRECTORY_SEPARATOR === '/' ) {
            chmod( $configFile, 0640 );
        }
        $GLOBALS['attach_soon'] = 0;
        expect_same( 'written', Config::ensure( [] ), 'ensure() writes the line' );
        expect_same( 'written', Config::status(), 'The status is remembered for the settings page' );
        expect_same( $inserted, file_get_contents( $configFile ), 'The file now has the line' );
        expect_same( 1, $GLOBALS['attach_soon'], 'The next web request attaches the drop-in' );
        expect_same( [], $temporaries(), 'No temporary file is left behind' );
        if ( DIRECTORY_SEPARATOR === '/' ) {
            clearstatcache();
            expect_same( 0640, fileperms( $configFile ) & 0777, 'The file mode is kept' );
        }
        $mtime = filemtime( $configFile );
        expect_same( 'present', Config::ensure( [] ), 'A second run finds the line and does not add another' );
        expect_same( $inserted, file_get_contents( $configFile ), 'The second run does not write' );
        expect_same( 1, $GLOBALS['attach_soon'], 'The second run does not ask for another attach' );

        // 停用外掛：只移除 YS CACHE 的那一行，回到原本的內容；再執行一次沒有東西要移除。
        expect_same( 'written', Config::restore(), 'Deactivation removes the line' );
        expect_same( $sample, file_get_contents( $configFile ), 'The file is back to its original content' );
        expect_same( 'skipped', Config::restore(), 'Nothing left to remove' );
        expect_same( [], $temporaries(), 'Restore leaves no temporary file' );

        // 只移除有效程式碼裡的那一行：註解裡的、別人的定義都留著；重複的兩行都移除。
        $commented = str_replace( $require, "/*\n" . $line . "\n*/\n" . $require, $sample );
        file_put_contents( $configFile, $commented );
        expect_same( 'skipped', Config::restore(), 'A commented-out copy is not code' );
        expect_same( $commented, file_get_contents( $configFile ), 'The comment stays' );
        file_put_contents( $configFile, str_replace( "\n", "\r\n", $plan( $rocketAgain )['code'] ) );
        $doubled = str_replace( $line, $line . "\r\n  " . $line, file_get_contents( $configFile ) );
        file_put_contents( $configFile, $doubled );
        expect_same( 'written', Config::restore(), 'Both copies of the line are removed' );
        expect_same( str_replace( "\n", "\r\n", "<?php\ndefine( 'WP_CACHE', true ); // Added by WP Rocket\n" . substr( $sample, 6 ) ), file_get_contents( $configFile ), 'Other definitions and CRLF line ends stay' );

        // WP Rocket 停用後留下 false：ensure() 改成 true。
        file_put_contents( $configFile, "<?php\ndefine( 'WP_CACHE', false ); // Added by WP Rocket\n" . substr( $sample, 6 ) );
        expect_same( 'written', Config::ensure( [] ), 'A leftover false is turned on' );
        expect_same( "<?php\ndefine( 'WP_CACHE', true ); // Added by WP Rocket\n" . substr( $sample, 6 ), file_get_contents( $configFile ), 'Only the value changed' );
        expect_same( 'skipped', Config::restore(), 'Deactivation does not touch a line YS CACHE did not add' );

        // 不需要提前快取、交給其他快取外掛、篩選器關閉、多站台或 http：不改。
        file_put_contents( $configFile, $sample );
        foreach ( [ 'wanted' => false, 'blocking' => 'wp-rocket', 'multisite' => true, 'host' => '' ] as $key => $value ) {
            $GLOBALS[ $key ] = $value;
            expect_same( 'skipped', Config::ensure( [] ), 'Not needed: ' . $key );
            unset( $GLOBALS[ $key ] );
        }
        $GLOBALS['filters']['ys_cache_manage_wp_config'] = false;
        expect_same( 'skipped', Config::ensure( [] ), 'The filter turns the automatic change off' );
        unset( $GLOBALS['filters'] );
        expect_same( $sample, file_get_contents( $configFile ), 'Skipped runs do not write' );

        // 別的外掛留下的 advanced-cache.php：開啟 WP_CACHE 會讓 WordPress 載入它，不改。空檔案或 YS CACHE 自己的照常。
        $dropin = WP_CONTENT_DIR . '/advanced-cache.php';
        file_put_contents( $dropin, "<?php // another cache plugin\n" );
        expect_same( 'dropin', Config::ensure( [] ), 'A foreign drop-in blocks the change' );
        $GLOBALS['owned'] = true;
        $GLOBALS['attach_soon'] = 0;
        expect_same( 'written', Config::ensure( [] ), 'The YS CACHE drop-in does not block the change' );
        expect_same( 0, $GLOBALS['attach_soon'], 'An attached drop-in needs no reattach' );
        unset( $GLOBALS['owned'] );
        file_put_contents( $dropin, '' );
        file_put_contents( $configFile, $sample );
        expect_same( 'written', Config::ensure( [] ), 'An empty drop-in does not block the change' );
        unlink( $dropin );

        // 無法寫入：不改，設定頁說明怎麼自己加上。
        file_put_contents( $configFile, $sample );
        chmod( $configFile, 0444 );
        clearstatcache();
        if ( ! is_writable( $configFile ) ) {
            expect_same( 'readonly', Config::ensure( [] ), 'A read-only wp-config.php is left alone' );
            expect_same( $sample, file_get_contents( $configFile ), 'Nothing was written' );
        }
        chmod( $configFile, 0644 );

        // 寫入前檔案被別人改過：放棄，不覆蓋別人的修改。
        $write = new ReflectionMethod( Config::class, 'write' );
        expect_same( 'error', $write->invoke( null, $configFile, $sample . '// changed elsewhere', $inserted ), 'A file changed meanwhile is not overwritten' );
        expect_same( $sample, file_get_contents( $configFile ), 'The other change stays' );
        expect_same( [], $temporaries(), 'An aborted write leaves no temporary file' );

        // 上一層的 wp-config.php（與 wp-load.php 相同）：上一層有 wp-settings.php 時屬於另一個 WordPress，不碰。
        unlink( $configFile );
        $parentConfig = dirname( ABSPATH ) . '/wp-config.php';
        file_put_contents( $parentConfig, $sample );
        expect_same( 'written', Config::ensure( [] ), 'wp-config.php one level up is used' );
        expect_same( $inserted, file_get_contents( $parentConfig ), 'The parent wp-config.php has the line' );
        file_put_contents( $parentConfig, $sample );
        file_put_contents( dirname( ABSPATH ) . '/wp-settings.php', '<?php' );
        expect_same( 'missing', Config::ensure( [] ), 'A parent folder with another WordPress is not used' );
        expect_same( $sample, file_get_contents( $parentConfig ), 'The other WordPress is untouched' );
        unlink( dirname( ABSPATH ) . '/wp-settings.php' );
        unlink( $parentConfig );
        expect_same( 'missing', Config::ensure( [] ), 'No wp-config.php at all' );

        // 符號連結：改寫連結指向的檔案，連結本身保留。
        $shared = $root . '/shared-wp-config.php';
        file_put_contents( $shared, $sample );
        if ( @symlink( $shared, $configFile ) ) {
            expect_same( 'written', Config::ensure( [] ), 'A symlinked wp-config.php is updated' );
            clearstatcache();
            expect_same( true, is_link( $configFile ), 'The symlink stays a symlink' );
            expect_same( $inserted, file_get_contents( $shared ), 'The target file has the line' );
            expect_same( 'written', Config::restore(), 'Restore follows the symlink too' );
            expect_same( $sample, file_get_contents( $shared ), 'The target is restored' );
            unlink( $configFile );
        }

        // 後台檢查：AJAX、權限不足時不做；儀表板顯示結果。
        file_put_contents( $configFile, $sample );
        $GLOBALS['ajax'] = true;
        Config::maintain();
        expect_same( $sample, file_get_contents( $configFile ), 'AJAX requests do not write' );
        $GLOBALS['ajax'] = false;
        $GLOBALS['can'] = false;
        Config::maintain();
        expect_same( $sample, file_get_contents( $configFile ), 'Users without manage_options do not write' );
        $GLOBALS['can'] = true;
        Config::maintain();
        expect_same( $inserted, file_get_contents( $configFile ), 'Loading an admin page writes the line' );
        $GLOBALS['screen'] = 'dashboard';
        ob_start();
        Config::notice();
        $notice = (string) ob_get_clean();
        expect_same( true, str_contains( $notice, 'notice-success' ) && str_contains( $notice, 'turned on WP_CACHE' ), 'The dashboard reports the change' );
        $GLOBALS['screen'] = 'edit-post';
        ob_start();
        Config::notice();
        expect_same( '', (string) ob_get_clean(), 'Other screens stay quiet' );
        Config::register();
        expect_same( [ 'admin_init', 'admin_notices' ], array_keys( $GLOBALS['hooks'] ), 'Hooks are registered' );

        // 每個需要說明的結果都有訊息；其他結果沒有。
        foreach ( array_merge( Config::PROBLEMS, [ 'written' ] ) as $result ) {
            expect_same( true, Config::message( $result ) !== '', 'A message for ' . $result );
        }
        foreach ( [ 'on', 'skipped' ] as $result ) {
            expect_same( '', Config::message( $result ), 'No message for ' . $result );
        }

        // WP_CACHE 已經開啟：完全不碰檔案（另一個程序，常數只能定義一次）。
        expect_same( 'wp-cache-on ok', trim( run_php( [ __FILE__, '--wp-cache-on' ] ) ), 'WP_CACHE already on' );

        echo "wp-config tests passed\n";
    } finally {
        remove_tree( $root );
    }
}
