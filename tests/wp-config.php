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

        /** 測試替身：$GLOBALS['detached'] 代表 drop-in 不在、也沒有接回紀錄。 */
        public static function attachIfDetached( array $settings ): bool {
            return ! empty( $GLOBALS['detached'] );
        }
    }

    /**
     * 測試替身：$GLOBALS['fsync_fails'] 模擬網路儲存在寫回時才回報的錯誤（例如 NFS 配額已滿）：資料沒有留下，回傳 false。
     * 先呼叫真正的 fsync()：它會把串流轉成 stdio 緩衝，之後的還原才會經過與實際失敗時相同的緩衝。
     */
    function fsync( $stream ): bool {
        if ( ! empty( $GLOBALS['fsync_fails'] ) ) {
            \fsync( $stream );
            ftruncate( $stream, 0 );
            return false;
        }
        return \fsync( $stream );
    }

    /** 測試替身：$GLOBALS['rename_fails'] 模擬檔案與資料夾都能寫、卻無法取代原檔（例如以單一檔案掛載進容器）。 */
    function rename( string $from, string $to ): bool {
        return empty( $GLOBALS['rename_fails'] ) && \rename( $from, $to );
    }
}

namespace YangSheep\Cache\Admin {
    /** 測試替身：同一個畫面已經提出要不要刪除 advanced-cache.php（$GLOBALS['offered']）。 */
    final class YSCacheTakeover {
        public static function offersFile(): bool {
            return $GLOBALS['offered'] ?? false;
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

    /** 句子之間的分隔：zh_TW 翻成不加空白（與 languages/ys-cache-zh_TW.po 相同）。 */
    function _x( string $text, string $context, string $domain = 'default' ): string {
        return $context === 'join two sentences' && ( $GLOBALS['fixture_locale'] ?? '' ) === 'zh_TW' ? '%1$s%2$s' : $text;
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
        require YS_CACHE_DIR . 'src/Admin/YSCacheAdmin.php';

        if ( in_array( '--wp-cache-on', $argv, true ) ) {
            file_put_contents( ABSPATH . 'wp-config.php', "<?php\nrequire_once ABSPATH . 'wp-settings.php';\n" );
            expect_same( 'on', Config::ensure( [] ), 'WP_CACHE already on leaves wp-config.php alone' );
            expect_same( "<?php\nrequire_once ABSPATH . 'wp-settings.php';\n", file_get_contents( ABSPATH . 'wp-config.php' ), 'Nothing is written while WP_CACHE is on' );
            // 網站管理員自己開啟 WP_CACHE 後 drop-in 還不在：交給下一個請求接上，設定頁說明下一次載入就開始運作。
            $GLOBALS['detached'] = true;
            expect_same( 'attach', Config::ensure( [] ), 'WP_CACHE turned on by hand gets the drop-in attached' );
            expect_same( true, str_contains( Config::message( 'attach' ), 'next page load' ), 'The settings page says when the early cache starts' );
            unset( $GLOBALS['detached'] );
            expect_same( "<?php\nrequire_once ABSPATH . 'wp-settings.php';\n", file_get_contents( ABSPATH . 'wp-config.php' ), 'Attaching never writes wp-config.php' );

            // 停用 YS CACHE 時 wp-content 裡是別的外掛的 advanced-cache.php：WP_CACHE 保留給它，YS CACHE 那一行換成行首的定義，
            // WP Rocket、Breeze 停用時才找得到它、就地改成 false，不會另外加一個定義（之後 SiteGround Speed Optimizer 改寫時
            // 也就不會變成兩個沒有保護的定義）。沿用縮排與換行字元。
            $require = "require_once ABSPATH . 'wp-settings.php';";
            $kept = "<?php\n\$table_prefix = 'wp_';\n\t" . Config::LINE . "\r\n" . $require . "\n";
            file_put_contents( ABSPATH . 'wp-config.php', $kept );
            file_put_contents( WP_CONTENT_DIR . '/advanced-cache.php', "<?php // another cache plugin\n" );
            expect_same( 'dropin', Config::restore(), 'Another plugin\'s drop-in keeps WP_CACHE on' );
            expect_same( str_replace( Config::LINE, Config::MANUAL_LINE, $kept ), file_get_contents( ABSPATH . 'wp-config.php' ),
                'The kept line becomes a plain definition that other plugins find' );
            expect_same( 'present', Config::plan( (string) file_get_contents( ABSPATH . 'wp-config.php' ) )['status'], 'The plain definition needs nothing more' );
            // 拿掉 defined() 保護可能重複定義時維持原狀：前面引入了別的檔案（例如 Bedrock 的 config/application.php）、
            // 還有另一個定義，或 WordPress 不認得的寫法。
            foreach ( [
                'a file loaded first' => "<?php\nrequire_once __DIR__ . '/application.php';\n" . Config::LINE . "\n" . $require . "\n",
                'another definition' => "<?php\ndefine( 'WP_CACHE', false );\n" . Config::LINE . "\n" . $require . "\n",
                'two YS CACHE lines' => "<?php\n" . Config::LINE . "\n" . Config::LINE . "\n" . $require . "\n",
            ] as $label => $guarded ) {
                file_put_contents( ABSPATH . 'wp-config.php', $guarded );
                expect_same( 'dropin', Config::restore(), 'The other plugin keeps WP_CACHE with ' . $label );
                expect_same( $guarded, file_get_contents( ABSPATH . 'wp-config.php' ), 'The guarded line stays with ' . $label );
            }
            unlink( WP_CONTENT_DIR . '/advanced-cache.php' );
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
        expect_same( [ 'status' => 'change', 'kind' => 'add', 'code' => $inserted ], $plan( $sample ), 'The setting goes right above the line that loads wp-settings.php' );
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

        // 唯一的定義是頂層的 false（例如 WP Rocket 停用時寫的那一行）：只把這個值換成等長的 true（後面的內容不錯開，就地改寫時
        // 同時讀取的請求不會讀到錯開一個位元組的混合內容）。
        foreach ( [
            [ "define( 'WP_CACHE', false ); // Added by WP Rocket", "define( 'WP_CACHE', true  ); // Added by WP Rocket" ],
            [ "define('WP_CACHE', FALSE);", "define('WP_CACHE', true );" ],
            [ "define(\"WP_CACHE\", false);", "define(\"WP_CACHE\", true );" ],
            [ "\\define( 'WP_CACHE', \\false );", "\\define( 'WP_CACHE', true   );" ],
            [ "define( 'WP_CACHE', 0 );", "define( 'WP_CACHE', 1 );" ],
            [ "define('WP_CACHE',false);//x", "define('WP_CACHE',true );//x" ],
            [ "define( 'WP_CACHE', false, true );", "define( 'WP_CACHE', true , true );" ],
            [ "define( /* cache */ 'WP_CACHE', /* off */ false );", "define( /* cache */ 'WP_CACHE', /* off */ true  );" ],
        ] as [ $before, $after ] ) {
            $code = "<?php\n" . $before . "\n" . substr( $sample, 6 );
            $changed = $plan( $code )['code'] ?? null;
            expect_same( "<?php\n" . $after . "\n" . substr( $sample, 6 ), $changed, 'Only the false value changes: ' . $before );
            expect_same( [ strlen( $code ), 'present' ], [ strlen( (string) $changed ), $status( (string) $changed ) ], 'The value keeps its length and turns WP_CACHE on: ' . $before );
        }
        $top = "<?php define( 'WP_CACHE', false ); ?>\n<?php\n" . substr( $sample, 6 );
        expect_same( str_replace( 'false', 'true ', $top ), $plan( $top )['code'] ?? null, 'A definition closed by ?> is changed in place' );

        // YS CACHE 的那一行已在，WP Rocket 停用時又在最上面寫了 false（它看不到包在 if 裡的那一行）：把那個 false 改成 true，
        // 並移除 YS CACHE 的那一行，檔案裡只留一個定義（之後改寫每個 define 的外掛不會把它變成兩個沒有保護的定義）。
        $rocketAgain = "<?php\ndefine( 'WP_CACHE', false ); // Added by WP Rocket\n" . substr( $inserted, 6 );
        $rocketOn = "<?php\ndefine( 'WP_CACHE', true  ); // Added by WP Rocket\n" . substr( $sample, 6 );
        expect_same( [ 'status' => 'change', 'kind' => 'change', 'code' => $rocketOn ], $plan( $rocketAgain ), 'An earlier false is changed and the YS CACHE line goes' );
        expect_same( 1, substr_count( $plan( $rocketAgain )['code'], "define( 'WP_CACHE'" ), 'One definition is left' );
        expect_same( $rocketOn, $plan( str_replace( $line, $line . "\n" . $line, $rocketAgain ) )['code'] ?? null, 'Every copy of the YS CACHE line goes' );
        expect_same( str_replace( "/* That's all", "define( 'WP_CACHE', true  );\n/* That's all", $sample ),
            $plan( str_replace( "/* That's all", "define( 'WP_CACHE', false );\n/* That's all", $inserted ) )['code'] ?? null, 'A false in the middle of the file' );
        expect_same( str_replace( $require, "define( 'WP_CACHE', true  );\n" . $require, $sample ),
            $plan( str_replace( $line . "\n", $line . "\ndefine( 'WP_CACHE', false );\n", $inserted ) )['code'] ?? null, 'A false right below the YS CACHE line' );
        $rocketCrlf = str_replace( "\n", "\r\n", $rocketAgain );
        expect_same( str_replace( "\n", "\r\n", $rocketOn ), $plan( $rocketCrlf )['code'] ?? null, 'The YS CACHE line goes with its CRLF line end' );

        // 已經是 true（這個請求卻仍是關閉的）：不改。
        foreach ( [ "define( 'WP_CACHE', true );", "define( 'WP_CACHE', 1 );", "define( 'WP_CACHE', \\TRUE );" ] as $true ) {
            expect_same( 'present', $status( "<?php\n" . $true . "\n" . substr( $sample, 6 ) ), 'An existing true definition is left alone: ' . $true );
        }
        // 條件裡的 true（例如只在正式站開啟）在條件不成立的網站上仍是關閉的：不改，說明先提到條件。
        expect_same( 'present', $status( "<?php\nif ( getenv( 'WP_ENV' ) === 'production' ) { define( 'WP_CACHE', true ); }\n" . substr( $sample, 6 ) ),
            'A true definition inside a condition is left alone' );
        expect_same( true, str_contains( Config::message( 'present' ), 'Check that the definition is not inside a condition that is false on this site' ),
            'The explanation names the condition first' );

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

        // 包在括號、函式參數或陣列裡的 require／include 不是載入 wp-settings.php 的那一行：它的運算式在外層的右括號或逗號結束，
        // 不會一路掃到真正那一行而變成兩個（以前因此回報找不到唯一一行）。包括舊版沒有大括號的結尾。
        $oldTail = "if ( !defined('ABSPATH') )\n\tdefine('ABSPATH', dirname(__FILE__) . '/');\nrequire_once(ABSPATH . 'wp-settings.php');\n";
        foreach ( [
            "<?php\ndefine( 'DB_PASSWORD', require __DIR__ . '/secret.php' );\n" . $oldTail,
            "<?php\nforeach ( ( require __DIR__ . '/salts.php' ) as \$k => \$v ) { define( \$k, \$v ); }\n" . substr( $sample, 6 ),
            "<?php\nforeach ( ( require __DIR__ . '/salts.php' ) as \$k => \$v ) define( \$k, \$v );\n" . substr( $sample, 6 ),
            "<?php\n\$cfg = [ 'local' => include __DIR__ . '/local.php' ];\n" . $oldTail,
            "<?php\n\$files = [ require __DIR__ . '/a.php', 'wp-settings.php' ];\n" . $oldTail,
            "<?php\nif ( is_file( __DIR__ . '/env.php' ) && ( \$env = include __DIR__ . '/env.php' ) ) { define( 'YS_ENV', \$env ); }\n" . substr( $sample, 6 ),
        ] as $nested ) {
            $label = strtok( substr( $nested, 6 ), "\n" );
            $nestedPlan = $plan( $nested );
            expect_same( 'change', $nestedPlan['status'], 'A nested require is not the wp-settings.php line: ' . $label );
            expect_same( 1, substr_count( $nestedPlan['code'] ?? '', $line . "\nrequire_once" ), 'The line goes above the real wp-settings.php line: ' . $label );
        }
        expect_same( 'anchor', $status( "<?php\ndefine( 'DB_PASSWORD', require __DIR__ . '/secret.php' );\n" . $oldTail . "require_once(ABSPATH . 'wp-settings.php');\n" ),
            'Two real wp-settings.php lines are still ambiguous' );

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
        file_put_contents( $configFile, str_replace( "\n", "\r\n", "<?php\ndefine( 'WP_CACHE', true ); // Added by WP Rocket\n" . substr( $inserted, 6 ) ) );
        $doubled = str_replace( $line, $line . "\r\n  " . $line, file_get_contents( $configFile ) );
        file_put_contents( $configFile, $doubled );
        expect_same( 'written', Config::restore(), 'Both copies of the line are removed' );
        expect_same( str_replace( "\n", "\r\n", "<?php\ndefine( 'WP_CACHE', true ); // Added by WP Rocket\n" . substr( $sample, 6 ) ), file_get_contents( $configFile ), 'Other definitions and CRLF line ends stay' );

        // WP Rocket 停用後留下 false：ensure() 改成 true。
        file_put_contents( $configFile, "<?php\ndefine( 'WP_CACHE', false ); // Added by WP Rocket\n" . substr( $sample, 6 ) );
        expect_same( 'written', Config::ensure( [] ), 'A leftover false is turned on' );
        expect_same( "<?php\ndefine( 'WP_CACHE', true  ); // Added by WP Rocket\n" . substr( $sample, 6 ), file_get_contents( $configFile ), 'Only the value changed' );
        expect_same( 'skipped', Config::restore(), 'Deactivation does not touch a line YS CACHE did not add' );

        // 檔案裡同時有 YS CACHE 的那一行與 WP Rocket 停用時寫的 false：改成 true 並移除那一行，只留一個定義。
        file_put_contents( $configFile, $rocketAgain );
        expect_same( 'written', Config::ensure( [] ), 'The false is turned on and the YS CACHE line removed' );
        expect_same( $rocketOn, file_get_contents( $configFile ), 'One definition is left in the file' );

        // 停用時 wp-content 裡還有別的外掛的 advanced-cache.php（例如先啟用另一個快取外掛、再停用 YS CACHE）：那個外掛看到
        // WP_CACHE 已經是 true 就沒有自己定義，保留那一行它的頁面快取才不會停。YS CACHE 自己的 drop-in 移除不掉時照常移除那一行。
        $dropin = WP_CONTENT_DIR . '/advanced-cache.php';
        file_put_contents( $configFile, $inserted );
        file_put_contents( $dropin, "<?php // another cache plugin\n" );
        expect_same( 'dropin', Config::restore(), 'Another plugin\'s drop-in keeps the line' );
        expect_same( $inserted, file_get_contents( $configFile ), 'The line stays for the other plugin' );
        $GLOBALS['owned'] = true;
        expect_same( 'written', Config::restore(), 'A YS CACHE drop-in that could not be removed does not keep the line' );
        expect_same( $sample, file_get_contents( $configFile ), 'The line is removed' );
        unset( $GLOBALS['owned'] );
        file_put_contents( $dropin, '' );
        file_put_contents( $configFile, $inserted );
        expect_same( 'written', Config::restore(), 'An empty drop-in does not keep the line' );
        unlink( $dropin );
        // 篩選器關閉自動修改時，停用也不移除那一行。
        file_put_contents( $configFile, $inserted );
        $GLOBALS['filters']['ys_cache_manage_wp_config'] = false;
        expect_same( 'skipped', Config::restore(), 'The filter turns the removal off too' );
        unset( $GLOBALS['filters'] );
        expect_same( $inserted, file_get_contents( $configFile ), 'The filtered deactivation leaves the file alone' );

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

        // 無法寫入：不改，設定頁依檔案內容說明怎麼自己修改。已經有定義時改那個定義，不叫人再加一行（重複定義只會產生警告）。
        file_put_contents( $configFile, $sample );
        chmod( $configFile, 0444 );
        clearstatcache();
        if ( ! is_writable( $configFile ) ) {
            expect_same( 'readonly', Config::ensure( [] ), 'A read-only wp-config.php is left alone' );
            expect_same( $sample, file_get_contents( $configFile ), 'Nothing was written' );
            expect_same( true, str_starts_with( Config::manual( 'readonly' ), 'To turn it on yourself, add this line to %s' ), 'Without a definition the settings page shows the line to add' );
            chmod( $configFile, 0644 );
            file_put_contents( $configFile, "<?php\ndefine( 'WP_CACHE', false ); // Added by WP Rocket\n" . substr( $sample, 6 ) );
            chmod( $configFile, 0444 );
            clearstatcache();
            expect_same( 'readonly', Config::ensure( [] ), 'A read-only file with a false definition is left alone' );
            expect_same( true, str_contains( Config::manual( 'readonly' ), 'change the value of the existing WP_CACHE definition in %s from false to true' ),
                'With a false definition the settings page asks to change it instead of adding a line' );
            chmod( $configFile, 0644 );
            file_put_contents( $configFile, $inserted );
            chmod( $configFile, 0444 );
            clearstatcache();
            expect_same( 'present', Config::ensure( [] ), 'A read-only file that already has the line reports why WP_CACHE is still off' );
        }
        chmod( $configFile, 0644 );
        file_put_contents( $configFile, "<?php\ndefined( 'WP_CACHE' ) || define( 'WP_CACHE', false );\n" . substr( $sample, 6 ) );
        expect_same( 'defined', Config::ensure( [] ), 'A guarded false is left for the site owner' );
        expect_same( true, str_contains( Config::manual( 'defined' ), 'replace every WP_CACHE definition in %s with this one line' ), 'Existing definitions are replaced, not added to' );
        expect_same( true, str_contains( Config::manual( 'anchor' ), 'add this line to %s' ), 'Without the wp-settings.php line there is no definition to change' );
        file_put_contents( $configFile, $sample );
        foreach ( [ 'present', 'dropin', 'written', 'on', 'skipped' ] as $result ) {
            expect_same( '', Config::manual( $result ), 'Nothing to change by hand for ' . $result );
        }
        $template = (string) file_get_contents( YS_CACHE_DIR . 'templates/admin/settings.php' );
        expect_same( true, str_contains( $template, 'YSCacheWpConfig::manual( $wpConfigStatus )' ) && ! str_contains( $template, 'To turn it on yourself' ),
            'The settings page takes its instructions from manual()' );

        // 寫入前檔案被別人改過：放棄，不覆蓋別人的修改。
        $write = new ReflectionMethod( Config::class, 'write' );
        expect_same( 'error', $write->invoke( null, $configFile, $sample . '// changed elsewhere', $inserted ), 'A file changed meanwhile is not overwritten' );
        expect_same( $sample, file_get_contents( $configFile ), 'The other change stays' );
        expect_same( [], $temporaries(), 'An aborted write leaves no temporary file' );

        // 兩種寫法在任何系統都測：Windows 的就地改寫（overwrite()）與其他系統的暫存檔取代（replace()）。
        $replace = new ReflectionMethod( Config::class, 'replace' );
        $overwrite = new ReflectionMethod( Config::class, 'overwrite' );
        foreach ( [ 'replace' => $replace, 'overwrite' => $overwrite ] as $name => $method ) {
            file_put_contents( $configFile, $sample );
            expect_same( 'written', $method->invoke( null, $configFile, $sample, $inserted ), $name . ': the new content is written' );
            expect_same( $inserted, file_get_contents( $configFile ), $name . ': the file has the line' );
            expect_same( 'written', $method->invoke( null, $configFile, $inserted, $sample ), $name . ': a shorter content is written' );
            expect_same( $sample, file_get_contents( $configFile ), $name . ': nothing is left after the shorter content' );
            expect_same( 'error', $method->invoke( null, $configFile, $sample . '// changed elsewhere', $inserted ), $name . ': a file changed meanwhile is not overwritten' );
            expect_same( $sample, file_get_contents( $configFile ), $name . ': the other change stays' );
            // 網路儲存在寫回時才回報空間或配額不足：fwrite() 回報整份寫入、fsync() 才失敗。原檔要完整保留，不能換成空檔。
            foreach ( [ [ $sample, $inserted ], [ $inserted, $sample ] ] as [ $before, $after ] ) {
                file_put_contents( $configFile, $before );
                $GLOBALS['fsync_fails'] = true;
                expect_same( 'error', $method->invoke( null, $configFile, $before, $after ), $name . ': a failed fsync() is an error' );
                unset( $GLOBALS['fsync_fails'] );
                expect_same( $before, file_get_contents( $configFile ), $name . ': the file is intact after a failed fsync()' );
            }
            expect_same( [], $temporaries(), $name . ': no temporary file is left behind' );
        }
        // 就地改寫的過渡狀態（補到同一個長度）不能改變程式的行為：一般補空白；檔案結尾在 PHP 結束標記之後時，
        // 空白會被當成輸出送出，改補一段空的 PHP 區塊。（單行註解裡不能寫結束標記本身，否則 PHP 在這裡就離開程式碼。）
        file_put_contents( $configFile, $sample . "?>\n" );
        expect_same( 'written', $overwrite->invoke( null, $configFile, $sample . "?>\n", $inserted . "?>\n" ), 'overwrite: a file that ends with ?> gets the line' );
        expect_same( $inserted . "?>\n", file_get_contents( $configFile ), 'overwrite: nothing is left after ?>' );
        $filler = new ReflectionMethod( Config::class, 'filler' );
        expect_same( str_repeat( ' ', 84 ), $filler->invoke( null, $sample, 84 ), 'A file that ends in PHP code is padded with spaces' );
        $closedFill = $filler->invoke( null, $sample . "?>\n", 84 );
        expect_same( [ 84, true ], [ strlen( $closedFill ), str_starts_with( $closedFill, '<?php ' ) && str_ends_with( $closedFill, '?>' ) ], 'A file that ends after ?> is padded with an empty PHP block' );
        foreach ( [ $sample . str_repeat( ' ', 84 ), $sample . "?>\n" . $closedFill ] as $padded ) {
            file_put_contents( $site . 'wp-config.php', $padded );
            expect_same( "WP_CACHE=NULL\n", run_php( [ $runner, $site . 'wp-config.php' ] ), 'A padded file runs the same and prints nothing extra' );
        }
        expect_same( [ null, str_repeat( ' ', 5 ), '' ], [ $filler->invoke( null, $sample . "?>\n", 5 ), $filler->invoke( null, $sample, 5 ), $filler->invoke( null, $sample . "?>\n", 0 ) ],
            'Less than 8 bytes cannot hold a PHP block; nothing to pad is empty' );
        // 只差 1 個位元組（false 改成 true）又結尾在 PHP 程式碼之外：兩邊都多補 8 個位元組，來回都寫得進去。
        $closedFalse = "<?php\ndefine( 'WP_CACHE', false );\n" . substr( $sample, 6 ) . "?>\n";
        $closedTrue = str_replace( "'WP_CACHE', false", "'WP_CACHE', true", $closedFalse );
        file_put_contents( $configFile, $closedFalse );
        expect_same( 'written', $overwrite->invoke( null, $configFile, $closedFalse, $closedTrue ), 'overwrite: one byte shorter after ?> is written' );
        expect_same( $closedTrue, file_get_contents( $configFile ), 'overwrite: the shorter content is exact' );
        expect_same( 'written', $overwrite->invoke( null, $configFile, $closedTrue, $closedFalse ), 'overwrite: one byte longer after ?> is written' );
        expect_same( $closedFalse, file_get_contents( $configFile ), 'overwrite: the longer content is exact' );
        $GLOBALS['fsync_fails'] = true;
        expect_same( 'error', $overwrite->invoke( null, $configFile, $closedFalse, $closedTrue ), 'overwrite: a failed fsync() after ?> is an error' );
        unset( $GLOBALS['fsync_fails'] );
        expect_same( $closedFalse, file_get_contents( $configFile ), 'overwrite: the file after ?> is intact after a failed fsync()' );
        // fsync() 失敗後還原的內容補過長度、跨過 4 KB：還原寫入的資料若留在 stdio 緩衝，截斷之後才寫出，中間會留下 NUL 位元組。
        $sized = static function ( string $head, string $tail, int $bytes ) use ( $sample ): string {
            $body = $head . substr( $sample, 6 );
            return str_replace( "/* That's all", '// ' . str_repeat( 'x', $bytes - strlen( $body . $tail ) - 4 ) . "\n/* That's all", $body ) . $tail;
        };
        $near = $sized( "<?php\n", '', 4050 );
        $closedNear = $sized( "<?php\ndefine( 'WP_CACHE', false );\n", "?>\n", 4090 );
        foreach ( [
            'a line added to 4050 bytes' => [ $near, str_replace( $require, $line . "\n" . $require, $near ) ],
            'one byte shorter after ?> at 4090 bytes' => [ $closedNear, str_replace( "'WP_CACHE', false", "'WP_CACHE', true", $closedNear ) ],
        ] as $label => [ $before, $after ] ) {
            expect_same( [ 4050, 4090 ], [ strlen( $near ), strlen( $closedNear ) ], 'Fixture: file sizes right below a 4 KB boundary' );
            file_put_contents( $configFile, $before );
            $GLOBALS['fsync_fails'] = true;
            expect_same( 'error', $overwrite->invoke( null, $configFile, $before, $after ), 'overwrite: a failed fsync() is an error for ' . $label );
            unset( $GLOBALS['fsync_fails'] );
            $left = (string) file_get_contents( $configFile );
            expect_same( [ true, false ], [ $left === $before, str_contains( $left, "\0" ) ], 'overwrite: the file is restored exactly, without NUL bytes, for ' . $label );
        }

        // 檔案與資料夾都能寫、卻無法取代（例如以單一檔案掛載進容器）：不是權限問題，回報 error，不叫人去改權限。
        file_put_contents( $configFile, $sample );
        $GLOBALS['rename_fails'] = true;
        expect_same( 'error', $replace->invoke( null, $configFile, $sample, $inserted ), 'A file that cannot be replaced is an error, not read-only' );
        unset( $GLOBALS['rename_fails'] );
        expect_same( $sample, file_get_contents( $configFile ), 'The file stays when it cannot be replaced' );
        expect_same( [], $temporaries(), 'No temporary file is left after a failed replace' );
        if ( DIRECTORY_SEPARATOR === '\\' ) {
            // Windows：別的程序開著 wp-config.php 時 rename() 無法取代它；就地改寫不受影響，也不建立含資料庫密碼的暫存檔。
            $hold = fopen( $configFile, 'r' );
            expect_same( 'error', $replace->invoke( null, $configFile, $sample, $inserted ), 'Windows: an open file cannot be replaced' );
            expect_same( 'written', $write->invoke( null, $configFile, $sample, $inserted ), 'Windows: the file is rewritten in place while it is open' );
            fclose( $hold );
            expect_same( $inserted, file_get_contents( $configFile ), 'Windows: the rewritten file has the line' );
            expect_same( [], $temporaries(), 'Windows: no temporary file' );
            file_put_contents( $configFile, $sample );
        }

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
        // 訊息與設定頁連結之間的分隔可翻譯：英文是一個空白，中文的句號後面不加空白。
        $link = '<a href="https://store.example.test/wp-admin/admin.php?page=ys-cache">Open YS CACHE settings</a>';
        expect_same( '<div class="notice notice-success"><p>' . esc_html( Config::message( 'written' ) ) . ' ' . $link . '</p></div>', $notice, 'The link follows the message after a space' );
        $GLOBALS['fixture_locale'] = 'zh_TW';
        ob_start();
        Config::notice();
        $notice = (string) ob_get_clean();
        unset( $GLOBALS['fixture_locale'] );
        expect_same( '<div class="notice notice-success"><p>' . esc_html( Config::message( 'written' ) ) . $link . '</p></div>', $notice, 'Chinese joins the link without a space' );
        $GLOBALS['screen'] = 'edit-post';
        ob_start();
        Config::notice();
        expect_same( '', (string) ob_get_clean(), 'Other screens stay quiet' );
        // 認不得的 advanced-cache.php：提出刪除的畫面不再說一次；沒有提出時（例如它屬於啟用中的外掛）照樣說明。
        $GLOBALS['screen'] = 'plugins';
        $status = new ReflectionProperty( Config::class, 'status' );
        $known = $status->getValue();
        foreach ( [ [ 'dropin', true, false ], [ 'dropin', false, true ], [ 'written', true, true ] ] as [ $result, $GLOBALS['offered'], $said ] ) {
            $status->setValue( null, $result );
            ob_start();
            Config::notice();
            expect_same( $said, (string) ob_get_clean() !== '', 'Said once: ' . $result . ( $GLOBALS['offered'] ? ' with the offer' : '' ) );
        }
        $status->setValue( null, $known );
        $GLOBALS['offered'] = false;
        Config::register();
        expect_same( [ 'admin_init', 'admin_notices' ], array_keys( $GLOBALS['hooks'] ), 'Hooks are registered' );

        // 每個需要說明的結果都有訊息；其他結果沒有。
        foreach ( array_merge( Config::PROBLEMS, [ 'written', 'attach' ] ) as $result ) {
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
