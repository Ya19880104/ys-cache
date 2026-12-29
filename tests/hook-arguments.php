<?php
// 別的外掛掛在同一個篩選器上卻忘了回傳時，下一個函式收到的是 null；自己觸發 WordPress 動作的外掛也可能少給參數。函式的參數寫死型別時，
// PHP 會丟 TypeError，整個畫面就停在那裡（0.2.0-beta.21 以前，某個外掛的設定頁因此在頁尾出錯，網站主收到錯誤通知信）。
// 一、WordPress 會呼叫的每一個函式，參數都不寫型別，第二個以後都有預設值。二、真的拿 null、false、陣列、物件呼叫，不出錯，而且原來的值照樣
// 交回去。

namespace {
    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    error_reporting( E_ALL );
    set_error_handler( static function ( int $level, string $message, string $file, int $line ): bool {
        throw new ErrorException( $message, 0, $level, $file, $line );
    } );

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
        }
    }

    $root = dirname( __DIR__ );

    /* 一、原始碼 */

    /** 括號裡的文字：$open 是左括號的位置。字串裡的括號不算。 */
    function inside( string $source, int $open ): string {
        $depth = 0;
        for ( $i = $open, $end = strlen( $source ); $i < $end; $i++ ) {
            $char = $source[ $i ];
            if ( $char === "'" || $char === '"' ) {
                for ( $i++; $i < $end && $source[ $i ] !== $char; $i++ ) {
                    $i += $source[ $i ] === '\\' ? 1 : 0;
                }
            } elseif ( $char === '(' || $char === '[' || $char === '{' ) {
                $depth++;
            } elseif ( ( $char === ')' || $char === ']' || $char === '}' ) && --$depth === 0 ) {
                return substr( $source, $open + 1, $i - $open - 1 );
            }
        }
        throw new RuntimeException( 'No closing bracket: ' . substr( $source, $open, 80 ) );
    }

    /** 以最外層的逗號分開。 */
    function pieces( string $list ): array {
        $pieces = [ '' ];
        for ( $i = 0, $end = strlen( $list ); $i < $end; $i++ ) {
            $char = $list[ $i ];
            if ( strpbrk( $char, '([{' ) !== false ) {
                $body = inside( $list, $i );
                $pieces[ count( $pieces ) - 1 ] .= $char . $body . $list[ $i + strlen( $body ) + 1 ];
                $i += strlen( $body ) + 1;
            } elseif ( $char === "'" || $char === '"' ) {
                $from = $i;
                for ( $i++; $list[ $i ] !== $char; $i++ ) {
                    $i += $list[ $i ] === '\\' ? 1 : 0;
                }
                $pieces[ count( $pieces ) - 1 ] .= substr( $list, $from, $i - $from + 1 );
            } elseif ( $char === ',' ) {
                $pieces[] = '';
            } else {
                $pieces[ count( $pieces ) - 1 ] .= $char;
            }
        }
        return array_values( array_filter( array_map( 'trim', $pieces ), 'strlen' ) );
    }

    /** 去掉註解：註解裡的括號與引號不成對。行數不變。 */
    function without_comments( string $source ): string {
        $code = '';
        foreach ( token_get_all( $source ) as $token ) {
            $code .= ! is_array( $token ) ? $token : ( in_array( $token[0], [ T_COMMENT, T_DOC_COMMENT ], true )
                ? str_repeat( "\n", substr_count( $token[1], "\n" ) ) : $token[1] );
        }
        return $code;
    }

    $sources = [ $root . '/ys-cache.php' => '' ];
    foreach ( [ 'src', 'templates', 'vendor/yangsheep' ] as $folder ) {
        foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $folder, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
            if ( $file->getExtension() === 'php' ) {
                $sources[ $file->getPathname() ] = '';
            }
        }
    }
    foreach ( $sources as $path => $_ ) {
        $sources[ $path ] = without_comments( file_get_contents( $path ) );
    }
    $classes = [];
    foreach ( $sources as $path => $source ) {
        $classes[ basename( $path, '.php' ) ] = $source;
    }

    $found = 0;
    $typed = [];
    $needed = [];
    $listed = 0;
    foreach ( $sources as $path => $source ) {
        preg_match_all( '/\b(add_filter|add_action|add_meta_box|register_(?:de)?activation_hook)\s*(\()/', $source, $calls, PREG_OFFSET_CAPTURE );
        $registered = [];
        foreach ( $calls[2] as $index => [ , $open ] ) {
            $arguments = pieces( inside( $source, $open ) );
            if ( $arguments !== [ '...$hook' ] ) {
                $registered[] = [ $calls[1][ $index ][0], $open, $arguments ];
                continue;
            }
            // foreach ( $hooks as $hook ) { add_filter( ...$hook ); }：往前找最近的 $hooks 清單，一列就是一次註冊。
            expect_same( 1, preg_match( '/.*\$hooks\s*=\s*(\[)/s', substr( $source, 0, $open ), $list, PREG_OFFSET_CAPTURE ), 'The list of hooks is found' );
            foreach ( pieces( inside( $source, $list[1][1] ) ) as $row ) {
                $registered[] = [ 'add_filter', $open, pieces( inside( $row, 0 ) ) ];
                $listed++;
            }
        }
        foreach ( $registered as [ $function, $open, $arguments ] ) {
            if ( $function === 'add_meta_box' ) {
                $arguments = [ $arguments[0], $arguments[2], '10', '2' ]; // 文章與這個方塊的資料。
            }
            if ( count( $arguments ) < 2 || ( $arguments[3] ?? '1' ) === '0' ) {
                continue; // accepted_args 為 0 時不會收到參數。
            }
            $callback = $arguments[1];
            $where = basename( $path ) . ':' . ( substr_count( $source, "\n", 0, $open ) + 1 );
            if ( preg_match( "/^(?:\[|array\s*\()\s*(self::class|\\\$this|__CLASS__|\\\$\w+|[\\\\\w]+::class)\s*,\s*'(\w+)'/", $callback, $method ) ) {
                $class = in_array( $method[1], [ 'self::class', '$this', '__CLASS__' ], true ) ? basename( $path, '.php' )
                    : basename( str_replace( [ '::class', '\\' ], [ '', '/' ], $method[1] ) );
                if ( ! isset( $classes[ $class ] ) ) {
                    continue; // WordPress 自己的函式（$upgrader 的 check_package）。
                }
                expect_same( 1, preg_match( '/\bfunction\s+' . $method[2] . '\s*(\()/', $classes[ $class ], $name, PREG_OFFSET_CAPTURE ), "$where: $class::{$method[2]}() exists" );
                $parameters = inside( $classes[ $class ], $name[1][1] );
                $what = $class . '::' . $method[2] . '()';
            } elseif ( preg_match( '/^(?:static\s+)?(?:function|fn)\s*(\()/', $callback, $closure, PREG_OFFSET_CAPTURE ) ) {
                $parameters = inside( $callback, $closure[1][1] );
                $what = 'the closure on ' . $arguments[0];
            } elseif ( preg_match( '/^\$\w+$/', $callback ) && preg_match( '/' . preg_quote( $callback, '/' ) . '\s*=\s*(?:static\s+)?(?:function|fn)\s*(\()/', $source, $closure, PREG_OFFSET_CAPTURE ) ) {
                $parameters = inside( $source, $closure[1][1] );
                $what = $callback;
            } else {
                expect_same( 1, preg_match( "/^'__return_\w+'$|^\[ \\\$this, \\\$\w+ \]$|^\[ self::class, \\\$\w+ \]$/", $callback ), "$where: this test can read the callback $callback" );
                continue;
            }
            $found++;
            foreach ( array_slice( pieces( $parameters ), 0, (int) ( $arguments[3] ?? 1 ) ) as $position => $parameter ) {
                if ( ! preg_match( '/^&?\$\w+/', $parameter ) ) {
                    $typed[] = "$where $what: $parameter";
                }
                if ( $position > 0 && strpos( $parameter, '=' ) === false ) {
                    $needed[] = "$where $what: $parameter";
                }
            }
        }
    }
    if ( $found < 100 || $listed < 3 ) {
        throw new RuntimeException( "Only $found callbacks were read, $listed of them from a list" );
    }
    expect_same( [], $typed, 'Functions that WordPress calls accept whatever the other plugins pass on' );
    expect_same( [], $needed, 'Functions that WordPress calls do without the values that another plugin leaves out' );
}

/* 二、真的呼叫 */

namespace YangSheep\Cache\Database {
    final class YSCacheSettingsRepo {
        public static array $more = [];
        public static function get( bool $fresh = false ): array { return self::$more + [ 'providers' => [], 'auto_detect' => false ]; }
        public static function readable( bool $fresh = false ): bool { return true; }
    }
}

namespace {
    define( 'ABSPATH', __DIR__ . '/' );
    define( 'YS_CACHE_FILE', $root . '/ys-cache.php' );
    define( 'YS_CACHE_VERSION', 'test' );
    spl_autoload_register( static function ( string $class ) use ( $root ): void {
        foreach ( [ 'YangSheep\\Cache\\' => '/src/', 'YangSheep\\PluginHubClient\\' => '/vendor/yangsheep/ys-plugin-hub-client/src/' ] as $prefix => $folder ) {
            $path = $root . $folder . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
            if ( str_starts_with( $class, $prefix ) && is_file( $path ) ) {
                require_once $path;
            }
        }
    } );
    $GLOBALS['hooks'] = [];
    function add_filter( string $hook, $callback, int $priority = 10, int $arguments = 1 ): bool {
        $GLOBALS['hooks'][ $hook ][] = $callback;
        return true;
    }
    function add_action( string $hook, $callback, int $priority = 10, int $arguments = 1 ): bool {
        return add_filter( $hook, $callback, $priority, $arguments );
    }
    function remove_action( string $hook, $callback, int $priority = 10 ): bool {
        $GLOBALS['removed'][] = $hook;
        return true;
    }
    function translate_page( callable $filter ) { return $filter(); }
    function esc_url( string $url ): string { return $url; }
    function esc_html( string $text ): string { return $text; }
    function esc_html__( string $text, string $domain = '' ): string { return $text; }
    function plugin_basename( string $file ): string { return 'ys-cache/' . basename( $file ); }
    function admin_url( string $path = '' ): string { return 'https://example.test/wp-admin/' . $path; }
    function current_user_can( string $capability ): bool { return true; }
    function get_post_type_object( string $type ): ?object { return null; }
    function get_taxonomies( array $arguments = [], string $output = 'names' ): array { return []; }
    function is_admin_bar_showing(): bool { return true; }
    function is_feed(): bool { return true; }
    function in_the_loop(): bool { return true; }
    function get_the_ID(): int { return 7; }
    function get_queried_object_id(): int { return 7; }
    function doing_filter( string $hook = '' ): bool { return true; }
    function remove_filter( string $hook, $callback, int $priority = 10 ): bool { return true; }
    function get_post( $post = null ) { return null; }
    function get_term( $term ) { return null; }
    function get_comment( $comment ) { return null; }
    function sanitize_title( string $title ): string { return $title; }
    function get_taxonomy( $taxonomy ) { return false; }
    function is_taxonomy_viewable( $taxonomy ): bool { return false; }
    function get_option( string $option, $default = false ) { return $default; }
    function is_wp_error( $value ): bool { return false; }

    $strange = [ 'null' => null, 'false' => false, 'an array' => [ 'x' ], 'an object' => new stdClass() ];

    // 外掛中心元件的後台頁尾：前一個外掛把文字直接印出來、沒有回傳。
    $client = ( new ReflectionClass( \YangSheep\PluginHubClient\YSPluginHubClient::class ) )->newInstanceWithoutConstructor();
    $credit = \YangSheep\PluginHubClient\YSPluginHubClient::developer_credit_html( 'footer' );
    foreach ( $strange + [ 'an empty text' => '' ] as $name => $value ) {
        expect_same( $credit, $client->admin_footer_text( $value ), "The admin footer after another plugin returned $name" );
    }
    expect_same( 'Thank you | ' . $credit, $client->admin_footer_text( 'Thank you' ), 'The admin footer keeps the text of WordPress' );
    $footer = new class() {
        public function __toString(): string { return 'Shop footer'; }
    };
    expect_same( '2026 | ' . $credit, $client->admin_footer_text( 2026 ), 'The admin footer keeps a number' );
    expect_same( 'Shop footer | ' . $credit, $client->admin_footer_text( $footer ), 'The admin footer keeps an object that can be used as text' );

    // 網頁：值不是文字時原樣交回去，不擷取、也不改寫。
    $cache = ( new ReflectionClass( \YangSheep\Cache\YSCache::class ) )->newInstanceWithoutConstructor();
    foreach ( $strange as $name => $value ) {
        expect_same( $value, $cache->serveOrCapture( $value ), "template_include with $name" );
        expect_same( $value, $cache->rewriteTranslatedHtml( $value, null, null, null ), "trp_translated_html with $name" );
        expect_same( $value, $cache->protectLiteSpeedBody( $value ), "litespeed_buffer_finalize with $name" );
        expect_same( $value, \YangSheep\Cache\YSCacheAssetOptimization::minifyStyle( $value, 'theme', 'https://example.test/a.css' ), "style_loader_tag with $name" );
        expect_same( $value, \YangSheep\Cache\YSCacheAssetOptimization::minifyScript( $value, 'theme', 'https://example.test/a.js' ), "script_loader_tag with $name" );
        expect_same( $value, \YangSheep\Cache\YSCachePublicForms::reviewContent( $value ), "the_content with $name" );
        $GLOBALS['removed'] = [];
        expect_same( $value, \YangSheep\Cache\YSCachePublicForms::remember( $value, 'fluentform', [ 'id' => '1' ] ), "do_shortcode_tag with $name" );
        expect_same( [ 'all' ], $GLOBALS['removed'], "The hook that watches a form is taken off with $name" );
    }
    // 表單外掛交回來的不是文字：不記下這張表單。記下一張表單之後，文章內容不是文字時也原樣交回去。
    foreach ( $strange as $name => $value ) {
        expect_same( $value, \YangSheep\Cache\YSCachePublicForms::remember( $value, 'contact-form-7' ), "The output of a form with $name" );
    }
    $captured = new ReflectionProperty( \YangSheep\Cache\YSCachePublicForms::class, 'captured' );
    if ( PHP_VERSION_ID < 80100 ) {
        $captured->setAccessible( true );
    }
    expect_same( [], $captured->getValue(), 'A form without text is not remembered' );
    expect_same( '<form></form>', \YangSheep\Cache\YSCachePublicForms::remember( '<form></form>', 'contact-form-7' ), 'The output of a form' );
    expect_same( 1, count( $captured->getValue() ), 'A form with text is remembered' );
    foreach ( $strange as $name => $value ) {
        expect_same( $value, \YangSheep\Cache\YSCachePublicForms::reviewContent( $value ), "the_content with $name after a form" );
    }
    // 這一頁正由 LiteSpeed 處理、正在輸出前台樣板時也一樣：沒有這兩個狀態，上面兩支函式一開始就回去了。
    // translate_page()：翻譯外掛的函式名稱，rewriteTranslatedHtml() 從呼叫堆疊認出它。
    foreach ( [ 'liteSpeedHtml' => 'protectLiteSpeedBody', 'frontendTemplate' => 'rewriteTranslatedHtml' ] as $state => $method ) {
        $busy = ( new ReflectionClass( \YangSheep\Cache\YSCache::class ) )->newInstanceWithoutConstructor();
        ( new ReflectionProperty( $busy, $state ) )->setValue( $busy, true );
        foreach ( $strange as $name => $value ) {
            expect_same( $value, translate_page( static fn () => $busy->$method( $value ) ), "$method() at work, with $name" );
        }
    }
    // LiteSpeed 原本要存這一頁，但內容已經不是文字：除了原樣交回去，這一頁也不能讓 LiteSpeed 存起來。
    foreach ( $strange + [ 'an object that can be used as text' => $footer ] as $name => $value ) {
        $busy = ( new ReflectionClass( \YangSheep\Cache\YSCache::class ) )->newInstanceWithoutConstructor();
        foreach ( [ 'liteSpeedHtml', 'liteSpeedCandidate' ] as $state ) {
            ( new ReflectionProperty( $busy, $state ) )->setValue( $busy, true );
        }
        expect_same( $value, $busy->protectLiteSpeedBody( $value ), "A page for LiteSpeed with $name" );
        expect_same( false, ( new ReflectionProperty( $busy, 'liteSpeedCandidate' ) )->getValue( $busy ), "LiteSpeed does not store a page with $name" );
    }
    // 可以當文字用的樣板物件：WordPress 照樣載入，這裡也照文字處理。
    $template = new class() {
        public function __toString(): string { return 'template.php'; }
    };
    expect_same( 'template.php', $cache->serveOrCapture( $template ), 'A template object that can be used as text' );
    // 有的外掛自己呼叫 style_loader_tag 與 script_loader_tag 時不給網址，或給 null（WordPress 沒有來源的項目是 false）。
    foreach ( [ null, false ] as $source ) {
        expect_same( '<link>', \YangSheep\Cache\YSCacheAssetOptimization::minifyStyle( '<link>', 'theme', $source ), 'A style without an address' );
        expect_same( '<script>', \YangSheep\Cache\YSCacheAssetOptimization::minifyScript( '<script>', 'theme', $source ), 'A script without an address' );
    }
    expect_same( '<link>', \YangSheep\Cache\YSCacheAssetOptimization::minifyStyle( '<link>' ), 'A style with nothing else' );
    expect_same( '<script>', \YangSheep\Cache\YSCacheAssetOptimization::minifyScript( '<script>' ), 'A script with nothing else' );

    // 清單：別的外掛弄丟了清單時從空的開始，WordPress 接著用才不會出錯。
    \YangSheep\Cache\Admin\YSCacheAdmin::register(); // 也註冊文章列表的那一支。
    \YangSheep\Cache\Admin\YSCacheImportAdmin::register( YS_CACHE_FILE );
    foreach ( [ null, false, 'text' ] as $value ) {
        expect_same( [ 'recovery' ], array_map( static fn ( $schedule ): string => 'recovery', array_values( \YangSheep\Cache\YSCacheEnhancePurge::cronSchedules( $value ) ) ), 'cron_schedules' );
        expect_same( [], \YangSheep\Cache\Admin\YSCachePostAdmin::postRowAction( $value, null ), 'post_row_actions' );
        expect_same( [], \YangSheep\Cache\Admin\YSCachePostAdmin::termRowAction( $value, null ), 'tag_row_actions' );
        foreach ( [ 'removable_query_args' => 2, 'plugin_action_links_ys-cache/ys-cache.php' => 2 ] as $hook => $count ) {
            expect_same( $count, count( $GLOBALS['hooks'][ $hook ] ), "$hook is used" );
            foreach ( $GLOBALS['hooks'][ $hook ] as $callback ) {
                expect_same( 1, count( $callback( $value ) ), $hook );
            }
        }
    }
    expect_same( [ 'edit' => 'x' ], \YangSheep\Cache\Admin\YSCachePostAdmin::postRowAction( [ 'edit' => 'x' ], null ), 'The other row actions stay' );
    expect_same( 2, count( $GLOBALS['hooks']['removable_query_args'][0]( [ 'other' ] ) ), 'The other query arguments stay' );

    // 動作：有的外掛觸發時不給值，或給還沒有值的變數。
    foreach ( [ null, '', false, [ 'x' ] ] as $value ) {
        \YangSheep\Cache\Admin\YSCachePostAdmin::addMetaBox( $value );
        \YangSheep\Cache\Admin\YSCachePostAdmin::saveMetaBox( $value );
        \YangSheep\Cache\Admin\YSCacheAdminBar::menu( $value );
    }
    // 傳統編輯畫面：別的外掛把 $post 換成資料庫的一列或弄丟了，這個方塊就不印，編輯畫面照樣開得起來。
    foreach ( $strange as $name => $value ) {
        ob_start();
        \YangSheep\Cache\Admin\YSCachePostAdmin::renderMetaBox( $value );
        expect_same( '', ob_get_clean(), "The box on the edit screen with $name" );
    }
    // 自己改了文章、分類或留言的外掛，補觸發 WordPress 的動作時常常只給編號；後面的值也可能是別的東西。
    $invalidation = new \YangSheep\Cache\YSCacheInvalidation( static function (): void {} );
    foreach ( [
        'postUpdating', 'postSaved', 'postStatusChanged', 'postDeleting', 'attachmentDeleting', 'attachmentUpdated', 'postMetaDeleting', 'postMetaAdded',
        'postMetaChanged', 'termChanged', 'termEdited', 'termCreating', 'termRelationshipChanging', 'termDeleting', 'termRelationshipChanged',
        'termMetaChanged', 'commentSaved', 'commentStatusChanged', 'baseSlugsSaved', 'ysCartProductSaved',
    ] as $method ) {
        $invalidation->$method( 7 );
        foreach ( $strange as $value ) {
            if ( ! is_object( $value ) ) { // 第二個值多半是編號，物件換成數字時 PHP 只留一行警告。
                $invalidation->$method( 7, $value );
            }
            $invalidation->$method( 7, 7, $value );
        }
    }
    foreach ( $strange as $value ) {
        $cache->slugsTranslated( $value, $value );
        $cache->slugsTranslated( [ 'nodes' => [ [ 'type' => 'post_slug' ] ] ], is_array( $value ) ? [] : $value );
    }
    foreach ( $strange as $name => $value ) {
        expect_same( $value, $invalidation->fluentFormsRequest( $value ), "rest_request_after_callbacks with $name and nothing else" );
    }
    echo "Functions called by WordPress: $found callbacks read, passed.\n";
}
