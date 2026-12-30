<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 在 wp-config.php 開啟 WP_CACHE：WordPress 只在 WP_CACHE 為 true 時載入 wp-content/advanced-cache.php，提前快取才會運作。
 * 與 WP Rocket 相同，由 YS CACHE 自動加上；做不到時，設定頁、儀表板與外掛頁說明原因，設定頁另外依檔案內容說明怎麼自己修改。
 *
 * 不會重複定義：
 * - 這個請求的 WP_CACHE 已經是 true 就不碰檔案。
 * - 以 PHP 語法分析（token_get_all）找出檔案裡所有有效的 define( 'WP_CACHE', … )，註解與字串裡的不算。已經有定義時不再加入；
 *   唯一的定義是明確的 false（例如 WP Rocket 停用時改寫成的那一行）時，只把這個值就地換成等長的 true（false 換成 'true '、
 *   0 換成 1），並移除 YS CACHE 先前加入的那一行，檔案裡只留一個定義。
 * - 加入的那一行放在載入 wp-settings.php 的那一行之前，並以 defined() 保護：前面引入的設定檔（例如 Bedrock 的
 *   config/application.php）已經定義時不會再定義一次，也不會出現「Constant WP_CACHE already defined」警告。
 *   放在同一行的大括號裡：其他快取外掛以正規表示式刪掉 define( 'WP_CACHE', … ); 時，剩下的 if (…) { } 仍是完整的敘述。
 * - 改完再分析一次，確認語法正確、而且不需要再改。
 *
 * 寫入（write()）：
 * - Linux 等系統：先寫同一個目錄的暫存檔，確認真的寫進儲存裝置、讀回的內容正確，再以 rename() 取代原檔，其他請求與 OPcache
 *   不會讀到寫到一半的檔案。保留權限位元與群組；擁有者或群組會因此改變時不寫入。ACL、延伸屬性與 SELinux 標籤屬於原本的檔案，
 *   不會跟著保留。
 * - Windows：就地改寫，保留原檔的 ACL、擁有者與屬性（見 overwrite()）。
 */
final class YSCacheWpConfig {
    /** YS CACHE 加入 wp-config.php 的那一行；停用外掛時只移除與它完全相同、而且是有效程式碼的行。 */
    public const LINE = "if ( ! defined( 'WP_CACHE' ) ) { define( 'WP_CACHE', true ); } // Added by YS CACHE";
    /** 請網站管理員自己加上的寫法。 */
    public const MANUAL_LINE = "define( 'WP_CACHE', true );";
    /** 需要網站管理員自己修改、設定頁說明怎麼改的結果（見 manual()；'dropin' 要先刪掉別的外掛留下的檔案，另外說明）。 */
    public const MANUAL = [ 'missing', 'readonly', 'owner', 'defined', 'anchor', 'error' ];
    /** 提前快取因為 WP_CACHE 不能運作的結果。 */
    public const PROBLEMS = [ 'present', 'dropin', 'missing', 'readonly', 'owner', 'defined', 'anchor', 'error' ];
    /** wp-config.php 一般只有幾 KB；過大的檔案不分析。 */
    private const MAX_BYTES = 262144;

    /** 這個請求最近一次 ensure() 的結果；沒有執行過是 null。 */
    private static ?string $status = null;
    /** 這個請求最近一次 ensure() 讀檔後決定的改法：add（加上那一行）或 change（把現有的 false 改成 true）；沒讀到檔案是 null。 */
    private static ?string $kind = null;

    public static function register(): void {
        add_action( 'admin_init', [ self::class, 'maintain' ], 20, 0 );
        add_action( 'admin_notices', [ self::class, 'notice' ] );
    }

    /**
     * 每次進入後台時檢查（與 WP Rocket 相同；AJAX 與自動儲存不做）：例如另一個快取外掛停用時把 WP_CACHE 改成 false，
     * 下一次進入後台就改回來。
     */
    public static function maintain(): void {
        if ( wp_doing_ajax() || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        self::ensure( YSCache::settings() );
    }

    /** 這個請求最近一次 ensure() 的結果。 */
    public static function status(): ?string {
        return self::$status;
    }

    /**
     * 提前快取需要 WP_CACHE、而這個請求的 WP_CACHE 不是 true 時，在 wp-config.php 開啟它。
     * 回傳 on（已經開啟）、attach（已經開啟、drop-in 卻不在：交給下一個請求接上）、skipped（用不到提前快取或交給篩選器關閉）、
     * written（剛寫入，下一個請求生效）、
     * present（檔案裡已經開啟，這個請求卻仍是關閉的），或其他說明原因的結果（見 message()）。
     *
     * $fromFile：不看這個請求的 WP_CACHE 常數，直接看檔案。自動移轉時用：FlyingPress 停用時從 wp-config.php 拿掉了 WP_CACHE，
     * 這個請求的常數卻還是 true，照常數判斷會以為已經開啟，要等下一次有人進後台才補上。
     */
    public static function ensure( array $settings, bool $fromFile = false ): string {
        self::$kind = null;
        try {
            self::$status = self::run( $settings, $fromFile );
        } catch ( \Throwable $error ) {
            self::$status = 'error';
        }
        return self::$status;
    }

    private static function run( array $settings, bool $fromFile ): string {
        if ( ! $fromFile && defined( 'WP_CACHE' ) && WP_CACHE ) {
            // drop-in 卻不在、也沒有接回紀錄（網站管理員照設定頁的說明自己開啟了 WP_CACHE，或刪掉了別的外掛留下的
            // advanced-cache.php）：與剛寫入時相同，交給下一個網頁請求接上，不必再存一次設定。
            return YSCacheEarly::attachIfDetached( $settings ) ? 'attach' : 'on';
        }
        // 與 YSCacheEarly::sync() 接上 drop-in 的條件相同：用不到提前快取時不改 wp-config.php。
        if ( ! YSCacheEarly::wanted( $settings ) || is_multisite() || YSCacheEarly::host() === '' || YSCache::blockingCache( $settings ) !== ''
            || ! apply_filters( 'ys_cache_manage_wp_config', true ) ) {
            return 'skipped';
        }
        // WP_CACHE 會讓 WordPress 載入 wp-content/advanced-cache.php：那是別的外掛留下的檔案時不能開啟。
        if ( self::foreignDropin() ) {
            return 'dropin';
        }
        $located = self::located();
        $path = $located === null ? false : realpath( $located );
        if ( ! is_string( $path ) || ! is_file( $path ) ) {
            return 'missing';
        }
        // 先讀檔決定怎麼改（只需要讀取權限）：寫不進去時，設定頁才能依檔案內容說明，已經有定義時不會叫人再加一行。
        $code = @file_get_contents( $path );
        if ( ! is_string( $code ) || $code === '' || strlen( $code ) > self::MAX_BYTES ) {
            return 'error';
        }
        $plan = self::plan( $code );
        if ( ! isset( $plan['code'] ) ) {
            return $plan['status'];
        }
        self::$kind = $plan['kind'];
        clearstatcache( true, $path );
        if ( ! is_writable( $path ) ) {
            return 'readonly';
        }
        // 以 root 或其他帳號執行的命令列寫入後，檔案會換成那個帳號擁有：先擋下，不必寫暫存檔才發現。
        if ( function_exists( 'posix_geteuid' ) && @fileowner( $path ) !== posix_geteuid() ) {
            return 'owner';
        }
        $result = self::write( $path, $code, $plan['code'] );
        if ( $result === 'written' ) {
            if ( $located !== $path && function_exists( 'opcache_invalidate' ) ) {
                @opcache_invalidate( $located, true );
            }
            // 這個請求的 WP_CACHE 仍是 false，接不上 drop-in：交給下一個網頁請求（YSCacheEarly::maybeReattach()）。
            if ( ! YSCacheEarly::owned() ) {
                YSCacheEarly::attachSoon();
            }
        }
        return $result;
    }

    /** wp-content 裡有別的外掛留下的 advanced-cache.php（非空檔案或符號連結）：WP_CACHE 開啟時 WordPress 會載入它。 */
    private static function foreignDropin(): bool {
        $dropin = WP_CONTENT_DIR . '/advanced-cache.php';
        clearstatcache( true, $dropin );
        return is_link( $dropin ) || ( is_file( $dropin ) && filesize( $dropin ) > 0 && ! YSCacheEarly::owned() );
    }

    /** WordPress 載入的 wp-config.php（與 wp-load.php 相同：網站目錄，或上一層、而且那一層不是另一個 WordPress）。 */
    public static function located(): ?string {
        $file = ABSPATH . 'wp-config.php';
        if ( @file_exists( $file ) ) {
            return $file;
        }
        $parent = dirname( ABSPATH );
        if ( @file_exists( $parent . '/wp-config.php' ) && ! @file_exists( $parent . '/wp-settings.php' ) ) {
            return $parent . '/wp-config.php';
        }
        return null;
    }

    /**
     * 決定 wp-config.php 要怎麼改：回傳 [ 'status' => 'change', 'kind' => add 或 change, 'code' => 新內容 ]，或不改的原因
     * （present：已經開啟；defined：有 YS CACHE 不改的定義；anchor：找不到唯一一行載入 wp-settings.php；error：無法解析）。
     */
    public static function plan( string $code, bool $verify = true ): array {
        $found = self::analyze( $code );
        if ( $found === null ) {
            return [ 'status' => 'error' ];
        }
        if ( $found['const'] ) {
            return [ 'status' => 'defined' ];
        }
        $anchor = count( $found['anchors'] ) === 1 && $found['anchors'][0]['simple'] ? $found['anchors'][0] : null;
        $ours = false;
        $relevant = [];
        foreach ( $found['defines'] as $define ) {
            if ( $define['ours'] ) {
                $ours = true;
            } elseif ( $anchor === null || ! $define['simple'] || $define['offset'] < $anchor['offset'] ) {
                // 載入 wp-settings.php 之後才定義的不會生效（WordPress 已經把 WP_CACHE 定義成 false），不算數。
                $relevant[] = $define;
            }
        }
        if ( $relevant === [] ) {
            if ( $ours ) {
                return [ 'status' => 'present' ];
            }
            if ( $anchor === null ) {
                return [ 'status' => 'anchor' ];
            }
            $kind = 'add';
            $updated = self::insert( $code, $anchor['offset'] );
        } elseif ( count( $relevant ) === 1 && $relevant[0]['literal'] === true ) {
            return [ 'status' => 'present' ];
        } elseif ( count( $relevant ) === 1 && $relevant[0]['literal'] === false && $relevant[0]['simple'] ) {
            // 唯一的定義是頂層、單獨一個敘述的 false（例如 WP Rocket 停用時寫的 define( 'WP_CACHE', false );）：只換掉這個值。
            // YS CACHE 先前加入的那一行一併移除：WP Rocket、Breeze 只認得行首的 define，看不到它才另外寫了這一行；兩個定義都留著的話，
            // 之後以正規表示式改寫每一個 define( 'WP_CACHE' … 的外掛（例如 SiteGround Speed Optimizer）會把兩行都換成沒有保護的定義，
            // 每個請求都出現「already defined」警告。
            // 換成等長的值（false 換成 'true '、\false 換成 'true  '、0 換成 1）：其他請求隨時可能正在讀，值後面的內容不錯開，
            // 就地改寫（overwrite()）時同時讀取的請求不會在 4 KB 頁的交界讀到新舊混合、錯開一個位元組的內容。
            $kind = 'change';
            [ $at, $text ] = $relevant[0]['value'];
            $edits = [ [ $at, $at + strlen( $text ), $text === '0' ? '1' : str_pad( 'true', strlen( $text ) ) ] ];
            foreach ( $found['defines'] as $define ) {
                if ( $define['ours'] ) {
                    [ $start, $end ] = self::lineRange( $code, $define['offset'] );
                    $edits[] = [ $start, $end, '' ];
                }
            }
            // 從後面往前改，前面各處的位置才不會改變。
            usort( $edits, static fn ( array $a, array $b ): int => $b[0] <=> $a[0] );
            $updated = $code;
            foreach ( $edits as [ $start, $end, $replacement ] ) {
                $updated = substr( $updated, 0, $start ) . $replacement . substr( $updated, $end );
            }
        } else {
            return [ 'status' => 'defined' ];
        }
        // 改完的內容要能解析，而且再分析一次時已經不需要再改。
        if ( $verify && self::plan( $updated, false )['status'] !== 'present' ) {
            return [ 'status' => 'error' ];
        }
        return [ 'status' => 'change', 'kind' => $kind, 'code' => $updated ];
    }

    /** 在載入 wp-settings.php 的那一行上面加入 LINE（沿用那一行的縮排與換行字元）。 */
    private static function insert( string $code, int $at ): string {
        $eol = str_contains( $code, "\r\n" ) ? "\r\n" : "\n";
        $start = strrpos( substr( $code, 0, $at ), "\n" );
        $start = $start === false ? 0 : $start + 1;
        $indent = substr( $code, $start, $at - $start );
        if ( trim( $indent, " \t" ) === '' ) {
            return substr( $code, 0, $start ) . $indent . self::LINE . $eol . substr( $code, $start );
        }
        // 同一行前面還有別的程式碼（例如 <?php 或另一個敘述）：自成一行插在它前面。
        return substr( $code, 0, $at ) . $eol . self::LINE . $eol . substr( $code, $at );
    }

    /**
     * 分析 wp-config.php 的內容：有效的 define( 'WP_CACHE', … ) 呼叫（註解與字串裡的不算）、頂層的 const WP_CACHE，
     * 以及載入 wp-settings.php 的 require／include。語法錯誤時回傳 null。
     *
     * simple 表示頂層、單獨一個完整的敘述：不在任何區塊或條件裡（沒有大括號，也沒有 if (): … endif; 這種寫法），
     * 前面是另一個敘述的結尾或 <?php。included 是第一個 require／include（任何檔案）的位置，沒有時是 null。
     *
     * @return array{defines: list<array{offset:int, value:?array{0:int, 1:string}, literal:?bool, simple:bool, ours:bool}>, const: bool, anchors: list<array{offset:int, simple:bool}>, included: ?int}|null
     */
    public static function analyze( string $code ): ?array {
        try {
            $raw = token_get_all( $code, TOKEN_PARSE );
        } catch ( \Throwable $error ) {
            return null;
        }
        // 只留有意義的符號（空白與註解不影響判斷），並記下每個符號在檔案裡的位置。
        $tokens = [];
        $offset = 0;
        foreach ( $raw as $token ) {
            $text = is_array( $token ) ? $token[1] : $token;
            if ( ! is_array( $token ) || ! in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) {
                $tokens[] = [ is_array( $token ) ? $token[0] : $token, $text, $offset ];
            }
            $offset += strlen( $text );
        }
        if ( $offset !== strlen( $code ) ) {
            return null;
        }
        $alternative = false;
        foreach ( $tokens as [ $id ] ) {
            $alternative = $alternative || in_array( $id, [ T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH, T_ENDSWITCH, T_ENDDECLARE ], true );
        }
        $result = [ 'defines' => [], 'const' => false, 'anchors' => [], 'included' => null ];
        $depth = 0;
        $count = count( $tokens );
        for ( $i = 0; $i < $count; $i++ ) {
            [ $id, $text, $at ] = $tokens[ $i ];
            if ( $id === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES ) {
                $depth++;
                continue;
            }
            if ( $id === '}' ) {
                $depth--;
                continue;
            }
            $previous = $i > 0 ? $tokens[ $i - 1 ][0] : null;
            $statement = $depth === 0 && ! $alternative && in_array( $previous, [ ';', '}', T_OPEN_TAG, T_CLOSE_TAG ], true );
            $name = is_string( $text ) ? strtolower( $text ) : '';
            if ( ( $id === T_STRING && $name === 'define' ) || ( $id === T_NAME_FULLY_QUALIFIED && $name === '\define' ) ) {
                // 物件或類別的方法、函式宣告都不是 WordPress 會用到的 define()。
                if ( in_array( $previous, [ T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST ], true ) ) {
                    continue;
                }
                $define = self::defineCall( $tokens, $i );
                if ( $define !== null ) {
                    $result['defines'][] = [
                        'offset'  => $at,
                        'value'   => $define['value'],
                        'literal' => $define['literal'],
                        'simple'  => $statement && in_array( $tokens[ $define['end'] + 1 ][0] ?? null, [ ';', T_CLOSE_TAG ], true ),
                        'ours'    => self::lineAt( $code, $at ) === self::LINE,
                    ];
                }
            } elseif ( $id === T_CONST && $depth === 0 ) {
                for ( $j = $i + 1; $j < $count && $tokens[ $j ][0] !== ';'; $j++ ) {
                    if ( $tokens[ $j ][0] === T_STRING && $tokens[ $j ][1] === 'WP_CACHE' && ( $tokens[ $j + 1 ][0] ?? null ) === '=' ) {
                        $result['const'] = true;
                    }
                }
            } elseif ( in_array( $id, [ T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ], true ) ) {
                $result['included'] ??= $at;
                if ( self::loadsSettings( $tokens, $i ) ) {
                    $result['anchors'][] = [ 'offset' => $at, 'simple' => $statement ];
                }
            }
        }
        return $result;
    }

    /**
     * define( 'WP_CACHE', 值 ) 呼叫：值的位置與文字（值只有一個符號時）、明確的 true／false，以及這個呼叫右括號的位置。
     * 第一個參數不是字串 'WP_CACHE' 時回傳 null（常數名稱區分大小寫）。
     */
    private static function defineCall( array $tokens, int $i ): ?array {
        if ( ( $tokens[ $i + 1 ][0] ?? null ) !== '(' || ( $tokens[ $i + 2 ][0] ?? null ) !== T_CONSTANT_ENCAPSED_STRING
            || ! in_array( $tokens[ $i + 2 ][1], [ "'WP_CACHE'", '"WP_CACHE"' ], true ) || ( $tokens[ $i + 3 ][0] ?? null ) !== ',' ) {
            return null;
        }
        $count = count( $tokens );
        $nesting = 0;
        $argument = 0;
        $value = [];
        for ( $j = $i + 1; $j < $count; $j++ ) {
            $id = $tokens[ $j ][0];
            $opens = in_array( $id, [ '(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE ], true );
            $closes = in_array( $id, [ ')', ']', '}' ], true );
            if ( $closes && $nesting === 1 ) {
                break;
            }
            if ( $nesting === 1 && $id === ',' ) {
                $argument++;
            } elseif ( $nesting >= 1 && $argument === 1 ) {
                $value[] = $tokens[ $j ];
            }
            $nesting += $opens ? 1 : ( $closes ? -1 : 0 );
        }
        if ( $j >= $count ) {
            return null;
        }
        $literal = null;
        $position = null;
        if ( count( $value ) === 1 ) {
            [ $id, $text, $at ] = $value[0];
            $word = strtolower( ltrim( $text, '\\' ) );
            if ( ( $id === T_STRING || $id === T_NAME_FULLY_QUALIFIED ) && in_array( $word, [ 'true', 'false' ], true ) ) {
                $literal = $word === 'true';
            } elseif ( $id === T_LNUMBER && in_array( $text, [ '0', '1' ], true ) ) {
                $literal = $text === '1';
            }
            $position = [ $at, $text ];
        }
        return [ 'value' => $position, 'literal' => $literal, 'end' => $j ];
    }

    /**
     * 這個 require／include 載入 wp-settings.php（它的運算式裡有含這個檔名的字串）。運算式在同一層的 ;、?>、逗號，或外層的
     * 右括號結束：包在括號、函式參數或陣列裡的 require（例如 define( 'DB_PASSWORD', require … );）不會一路掃到後面那一行。
     */
    private static function loadsSettings( array $tokens, int $i ): bool {
        $count = count( $tokens );
        $nesting = 0;
        for ( $j = $i + 1; $j < $count; $j++ ) {
            $id = $tokens[ $j ][0];
            if ( $nesting === 0 && ( $id === ';' || $id === T_CLOSE_TAG || $id === ',' ) ) {
                return false;
            }
            if ( ( $id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE ) && str_contains( $tokens[ $j ][1], 'wp-settings.php' ) ) {
                return true;
            }
            if ( in_array( $id, [ '(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ], true ) ) {
                $nesting++;
            } elseif ( in_array( $id, [ ')', ']', '}' ], true ) ) {
                if ( $nesting === 0 ) {
                    return false;
                }
                $nesting--;
            }
        }
        return false;
    }

    /** 包含這個位置的那一行（去掉前後空白與換行字元）。 */
    private static function lineAt( string $code, int $at ): string {
        [ $start, $end ] = self::lineRange( $code, $at );
        return trim( substr( $code, $start, $end - $start ) );
    }

    /** 包含這個位置的那一行從哪裡開始、到哪裡結束（含行尾的換行字元）。 */
    private static function lineRange( string $code, int $at ): array {
        $start = strrpos( substr( $code, 0, $at ), "\n" );
        $end = strpos( $code, "\n", $at );
        return [ $start === false ? 0 : $start + 1, $end === false ? strlen( $code ) : $end + 1 ];
    }

    /**
     * 停用外掛時移除 YS CACHE 加入的那一行（只移除與 LINE 完全相同、而且是有效程式碼的行）。從 false 改成 true 的別人的定義
     * 維持原狀。wp-content 裡還有別的外掛的 advanced-cache.php 時保留 WP_CACHE：例如先啟用另一個快取外掛、再停用 YS CACHE，
     * 那個外掛看到 WP_CACHE 已經是 true 就不自己定義，移除這一行它的頁面快取就停了（停用時 YS CACHE 自己的 drop-in
     * 已經先移除，還留著的非空檔案屬於別的外掛）；可以的話把這一行換成行首的定義（見 unwrap()）。篩選器關閉自動修改時也不移除。
     */
    public static function restore(): string {
        try {
            if ( ! apply_filters( 'ys_cache_manage_wp_config', true ) ) {
                return 'skipped';
            }
            if ( self::foreignDropin() ) {
                self::unwrap();
                return 'dropin';
            }
            $located = self::located();
            $path = $located === null ? false : realpath( $located );
            if ( ! is_string( $path ) || ! is_file( $path ) ) {
                return 'missing';
            }
            $code = @file_get_contents( $path );
            if ( ! is_string( $code ) || $code === '' || strlen( $code ) > self::MAX_BYTES ) {
                return 'error';
            }
            $found = self::analyze( $code );
            if ( $found === null ) {
                return 'error';
            }
            $updated = $code;
            // 從後面往前刪，前面各行的位置才不會改變。
            foreach ( array_reverse( $found['defines'] ) as $define ) {
                if ( $define['ours'] ) {
                    [ $start, $end ] = self::lineRange( $updated, $define['offset'] );
                    $updated = substr( $updated, 0, $start ) . substr( $updated, $end );
                }
            }
            if ( $updated === $code ) {
                return 'skipped';
            }
            $check = self::analyze( $updated );
            if ( $check === null || array_filter( $check['defines'], static fn ( array $define ): bool => $define['ours'] ) !== [] ) {
                return 'error';
            }
            clearstatcache( true, $path );
            if ( ! is_writable( $path ) ) {
                return 'readonly';
            }
            $result = self::write( $path, $code, $updated );
            if ( $result === 'written' && $located !== $path && function_exists( 'opcache_invalidate' ) ) {
                @opcache_invalidate( $located, true );
            }
            return $result;
        } catch ( \Throwable $error ) {
            return 'error';
        }
    }

    /**
     * 停用時保留給別的外掛的那一行，就地換成行首的 MANUAL_LINE（沿用縮排與換行字元）。WP Rocket、Breeze 只認得行首的 define：
     * 看不到包在 if 裡的這一行，停用時會另外寫一個 false，檔案從此有兩個定義；之後以正規表示式改寫每一個 define( 'WP_CACHE' …
     * 的外掛（SiteGround Speed Optimizer，連停用它都會）把兩行都換成沒有保護的定義，每個請求都出現「already defined」警告。
     * 換成行首的定義後，它們就地改這一行，不另外加。
     * 拿掉 defined() 保護只在確定不會重複定義時進行：這個請求的 WP_CACHE 是 true、檔案裡唯一的定義就是 YS CACHE 那一行，
     * 而且它前面沒有引入任何檔案（例如 Bedrock 的 config/application.php 可能已經定義）。其他情況或寫入失敗時維持原狀。
     */
    private static function unwrap(): void {
        if ( ! defined( 'WP_CACHE' ) || ! WP_CACHE ) {
            return;
        }
        $located = self::located();
        $path = $located === null ? false : realpath( $located );
        if ( ! is_string( $path ) || ! is_file( $path ) ) {
            return;
        }
        $code = @file_get_contents( $path );
        if ( ! is_string( $code ) || $code === '' || strlen( $code ) > self::MAX_BYTES ) {
            return;
        }
        $found = self::analyze( $code );
        if ( $found === null || $found['const'] || count( $found['defines'] ) !== 1 || ! $found['defines'][0]['ours']
            || ( $found['included'] !== null && $found['included'] < $found['defines'][0]['offset'] ) ) {
            return;
        }
        [ $start, $end ] = self::lineRange( $code, $found['defines'][0]['offset'] );
        $at = $start + strspn( $code, " \t", $start, $end - $start );
        if ( substr( $code, $at, strlen( self::LINE ) ) !== self::LINE ) {
            return;
        }
        $updated = substr_replace( $code, self::MANUAL_LINE, $at, strlen( self::LINE ) );
        if ( self::plan( $updated, false )['status'] !== 'present' ) {
            return;
        }
        clearstatcache( true, $path );
        if ( is_writable( $path ) && self::write( $path, $code, $updated ) === 'written' && $located !== $path && function_exists( 'opcache_invalidate' ) ) {
            @opcache_invalidate( $located, true );
        }
    }

    /**
     * 寫入改好的內容：Windows 就地改寫（overwrite()），其他系統以暫存檔取代（replace()）。回傳 written，或 readonly（資料夾不能
     * 建立暫存檔）、owner（改寫會改變擁有者或群組），以及 error（期間被別人改過、沒有完整寫進儲存裝置，或檔案能寫卻無法取代，
     * 例如正被別的程序開著，或以單一檔案掛載進容器）。
     */
    private static function write( string $path, string $original, string $updated ): string {
        $result = DIRECTORY_SEPARATOR === '\\' ? self::overwrite( $path, $original, $updated ) : self::replace( $path, $original, $updated );
        if ( $result === 'written' ) {
            clearstatcache( true, $path );
            if ( function_exists( 'opcache_invalidate' ) ) {
                @opcache_invalidate( $path, true );
            }
        }
        return $result;
    }

    /**
     * 以同一個目錄的暫存檔取代 wp-config.php（rename() 是原子操作，其他請求與 OPcache 不會讀到寫到一半的檔案）。
     * 檔案的擁有者或群組會因此改變時不寫入。換上去之前確認暫存檔真的寫進儲存裝置、內容正確，並再讀一次原檔，期間被別人改過就放棄，
     * 不覆蓋別人的修改。
     */
    private static function replace( string $path, string $original, string $updated ): string {
        // 暫存檔以 .php 結尾、權限 0600：萬一程序在換上去之前中斷而留下，網頁伺服器也不會把裡面的資料庫密碼當成文字送出。
        $temporary = dirname( $path ) . '/.ys-cache-wp-config-' . bin2hex( random_bytes( 8 ) ) . '.php';
        $handle = @fopen( $temporary, 'x' );
        if ( $handle === false ) {
            return 'readonly';
        }
        try {
            @chmod( $temporary, 0600 );
            $written = @fwrite( $handle, $updated );
            // NFS、SMB 這類網路儲存在寫回時才回報空間或配額不足：fwrite() 照樣回報整份寫入，fsync() 才失敗。讀回比對另外涵蓋
            // 沒有 fsync() 的 PHP 8.0，以及錯誤到關閉檔案時才回報的情況。沒有確實寫進去就不換上去，原檔保持完整。
            $synced = ! function_exists( 'fsync' ) || @fsync( $handle );
            fclose( $handle );
            $handle = null;
            clearstatcache( true, $temporary );
            if ( $written !== strlen( $updated ) || ! $synced || @file_get_contents( $temporary ) !== $updated ) {
                return 'error';
            }
            $group = @filegroup( $path );
            if ( is_int( $group ) && @filegroup( $temporary ) !== $group ) {
                @chgrp( $temporary, $group );
            }
            clearstatcache( true, $temporary );
            if ( @fileowner( $temporary ) !== @fileowner( $path ) || ( is_int( $group ) && @filegroup( $temporary ) !== $group ) ) {
                return 'owner';
            }
            $mode = @fileperms( $path );
            clearstatcache( true, $path );
            if ( @file_get_contents( $path ) !== $original ) {
                return 'error';
            }
            // 檔案與資料夾都能寫卻無法取代（例如以單一檔案掛載進容器，rename() 得到 EBUSY）：不是權限問題，不回報 readonly。
            if ( ! @rename( $temporary, $path ) ) {
                return 'error';
            }
            if ( is_int( $mode ) ) {
                @chmod( $path, $mode & 0777 );
            }
        } finally {
            if ( is_resource( $handle ) ) {
                fclose( $handle );
            }
            if ( is_file( $temporary ) ) {
                @unlink( $temporary );
            }
        }
        return 'written';
    }

    /**
     * Windows：就地改寫。rename() 換上的是暫存檔這個新的檔案物件，原檔的 ACL、擁有者與隱藏等屬性都會不見（暫存檔只有資料夾
     * 繼承的 ACL，裡面卻有資料庫密碼）；PHP 在 Windows 回報不出擁有者與群組，replace() 的檢查擋不下來；別的程序開著原檔時
     * rename() 也會失敗。不用 flock()：Windows 的檔案鎖是強制鎖，鎖住期間其他請求載入 wp-config.php 會讀到空內容。
     * 其他請求隨時可能正在讀，每一步之後的內容都要是完整、行為不變的 PHP（見下面的步驟與 filler()），而且每一步錯開的內容要短：
     * 一次寫入超過一個 4 KB 頁時，同時讀取的請求可能讀到新舊混合的內容。沒有完整寫進去時寫回原本的內容。
     */
    private static function overwrite( string $path, string $original, string $updated ): string {
        $handle = @fopen( $path, 'r+b' );
        if ( $handle === false ) {
            // is_writable() 已經通過：檔案正被別的程序以不允許寫入的方式開著（例如備份或防毒軟體）。
            return 'error';
        }
        $result = 'error';
        try {
            // 期間被別人改過就放棄，不覆蓋別人的修改。
            if ( stream_get_contents( $handle ) !== $original ) {
                return 'error';
            }
            // 每一步之後檔案都是完整、行為不變的 PHP：先在結尾補到新的長度（內容仍是原本的程式碼，見 filler()），再只改寫從第一個
            // 不同的位元組開始的部分（長度不變），最後截掉多出的部分。其他請求載入 wp-config.php 時先看檔案大小、再讀那麼多位元組：
            // 變長時兩步之間隔一下，看大小與讀內容就不會一個在補之前、一個在寫入新內容之後（讀到新內容被截斷的前半段）。
            // 改寫的那一段一次寫入，對同時讀取的請求不是原子的（超過一個 4 KB 頁時可能讀到新舊混合的內容），所以會錯開的部分要短：
            // 加入或移除的那一行就在載入 wp-settings.php 的那一行上面，通常是檔案最後幾行；false 改成 true 是等長替換（見 plan()），
            // 後面的內容不錯開。
            $length = max( strlen( $original ), strlen( $updated ) );
            $grow = self::filler( $original, $length - strlen( $original ) );
            $shrink = self::filler( $updated, $length - strlen( $updated ) );
            if ( $grow === null || $shrink === null ) {
                // 長度差放不下一段空的 PHP 區塊（例如 false 改成 true 只差 1 個位元組）：兩邊都多補 8 個位元組。
                $length += 8;
                $grow = (string) self::filler( $original, $length - strlen( $original ) );
                $shrink = (string) self::filler( $updated, $length - strlen( $updated ) );
            }
            $from = strspn( $original ^ $updated, "\0" );
            $padded = self::put( $handle, $original . $grow, strlen( $original ) );
            if ( $padded && $length > strlen( $original ) ) {
                usleep( 50000 );
            }
            if ( $padded && self::put( $handle, $updated . $shrink, $from ) && ftruncate( $handle, strlen( $updated ) )
                && fflush( $handle ) && ( ! function_exists( 'fsync' ) || @fsync( $handle ) ) ) {
                $result = 'written';
            } else {
                // 從頭整份寫回（檔案可能已被截短），截斷之前同樣是補過的原本內容。
                self::put( $handle, $original . $grow, 0 );
                ftruncate( $handle, strlen( $original ) );
                fflush( $handle );
            }
        } finally {
            fclose( $handle );
        }
        clearstatcache( true, $path );
        // 讀回確認：寫完之後立刻被別的程序改掉時不回報成功。
        return $result === 'written' && @file_get_contents( $path ) === $updated ? 'written' : 'error';
    }

    /**
     * 補到檔案結尾、讓長度一致的內容（寫入新內容或截斷之前的過渡狀態），不能改變程式的行為：一般是空白；檔案結尾在 PHP 程式碼之外
     * （例如舊版範本最後的 ?>）時空白會被當成輸出送出，改用不輸出任何東西的 <?php … ?>，不到 8 個位元組放不下時回傳 null。
     */
    private static function filler( string $code, int $bytes ): ?string {
        if ( $bytes <= 0 ) {
            return '';
        }
        $tokens = token_get_all( $code );
        $last = $tokens === [] ? null : $tokens[ count( $tokens ) - 1 ];
        if ( ! is_array( $last ) || ! in_array( $last[0], [ T_INLINE_HTML, T_CLOSE_TAG ], true ) ) {
            return str_repeat( ' ', $bytes );
        }
        return $bytes >= 8 ? '<?php ' . str_repeat( ' ', $bytes - 8 ) . '?>' : null;
    }

    /**
     * 寫入內容從 $from 開始的部分（檔案裡的同一個位置），並立刻交給作業系統。fsync() 會把串流轉成 C 執行階段的 stdio 緩衝
     * （php_stdiop_sync()）：它失敗後還原時寫入的資料會留在緩衝裡，接著的 ftruncate() 直接對作業系統截斷，緩衝晚一步寫出又把
     * 檔案撐長，跨過 4 KB 時中間留下 NUL 位元組，wp-config.php 無法解析。fsync() 之前沒有這個緩衝，fflush() 不做任何事。
     */
    private static function put( $handle, string $content, int $from ): bool {
        $part = (string) substr( $content, $from );
        return fseek( $handle, $from ) === 0 && @fwrite( $handle, $part ) === strlen( $part ) && fflush( $handle );
    }

    /** 說明 ensure() 結果的一句話；不需要說明的結果是空字串。 */
    public static function message( string $status ): string {
        switch ( $status ) {
            case 'written':
                return __( 'YS CACHE turned on WP_CACHE in wp-config.php. The early cache starts with the next page load.', 'ys-cache' );
            case 'attach':
                return __( 'WP_CACHE is on in wp-config.php, so the early cache starts with the next page load.', 'ys-cache' );
            case 'present':
                return __( 'wp-config.php turns on WP_CACHE, but WordPress still sees it as off, so the early cache cannot run. Check that the definition is not inside a condition that is false on this site, that it comes before the line that loads wp-settings.php, and that nothing earlier, such as another configuration file, sets WP_CACHE to false. If the server keeps running old PHP files, clear OPcache.', 'ys-cache' );
            case 'dropin':
                return __( 'WP_CACHE is off, so the early cache cannot run. YS CACHE does not turn it on while wp-content holds an advanced-cache.php file from another plugin. Delete that file if its plugin is no longer used.', 'ys-cache' );
            case 'missing':
                return __( 'WP_CACHE is off, so the early cache cannot run. YS CACHE could not find wp-config.php to turn it on.', 'ys-cache' );
            case 'readonly':
                return __( 'WP_CACHE is off, so the early cache cannot run. YS CACHE cannot turn it on because wp-config.php or its folder is not writable.', 'ys-cache' );
            case 'owner':
                return __( 'WP_CACHE is off, so the early cache cannot run. YS CACHE did not turn it on because rewriting wp-config.php would change the file’s owner or group.', 'ys-cache' );
            case 'defined':
                return __( 'WP_CACHE is off, so the early cache cannot run. wp-config.php sets WP_CACHE with a condition, an expression or more than once, so YS CACHE does not change it.', 'ys-cache' );
            case 'anchor':
                return __( 'WP_CACHE is off, so the early cache cannot run. YS CACHE did not change wp-config.php because it could not find the one line that loads wp-settings.php.', 'ys-cache' );
            case 'error':
                return __( 'WP_CACHE is off, so the early cache cannot run. YS CACHE could not read or safely update wp-config.php.', 'ys-cache' );
        }
        return '';
    }

    /**
     * 設定頁要網站管理員自己修改時的說明（%s 是 wp-config.php 的路徑，設定頁接著列出 MANUAL_LINE）；不需要自己修改的結果是空字串。
     * 依這個請求的 ensure() 讀到的檔案內容：已經有 WP_CACHE 定義時改那個定義，不能再加一行（重複定義只會產生警告，WordPress
     * 仍以先定義的為準）。沒讀到檔案時兩種情況都說明。
     */
    public static function manual( string $status ): string {
        if ( ! in_array( $status, self::MANUAL, true ) ) {
            return '';
        }
        $kind = [ 'defined' => 'replace', 'anchor' => 'add' ][ $status ] ?? self::$kind;
        switch ( $kind ) {
            case 'add':
                /* translators: %s: path of the wp-config.php file. */
                return __( 'To turn it on yourself, add this line to %s, above the line that loads wp-settings.php:', 'ys-cache' );
            case 'change':
                /* translators: %s: path of the wp-config.php file. */
                return __( 'To turn it on yourself, change the value of the existing WP_CACHE definition in %s from false to true:', 'ys-cache' );
            case 'replace':
                /* translators: %s: path of the wp-config.php file. */
                return __( 'To turn it on yourself, replace every WP_CACHE definition in %s with this one line, above the line that loads wp-settings.php. Do not add it next to the existing definitions:', 'ys-cache' );
        }
        /* translators: %s: path of the wp-config.php file. */
        return __( 'To turn it on yourself, edit %s. If it already defines WP_CACHE, change that definition to true instead of adding a line. Otherwise add this line above the line that loads wp-settings.php:', 'ys-cache' );
    }

    /** 儀表板與外掛頁的提醒（設定頁的提前快取區塊另有完整說明與怎麼自己修改）。 */
    public static function notice(): void {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        $status = self::$status;
        if ( $status === null || ! $screen || ! in_array( $screen->id, [ 'dashboard', 'plugins' ], true ) || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        // 同一個畫面已經提出要不要刪除那個檔案，不說兩次。
        if ( $status === 'dropin' && class_exists( Admin\YSCacheTakeover::class ) && Admin\YSCacheTakeover::offersFile() ) {
            return;
        }
        $message = self::message( $status );
        if ( $message === '' ) {
            return;
        }
        // 訊息與連結之間的分隔可翻譯（與設定頁的句子相同，中文的句號後面不加空白）。
        printf(
            '<div class="notice %1$s"><p>%2$s</p></div>',
            in_array( $status, [ 'written', 'attach' ], true ) ? 'notice-success' : 'notice-warning',
            Admin\YSCacheAdmin::sentences( [
                esc_html( $message ),
                sprintf( '<a href="%1$s">%2$s</a>', esc_url( admin_url( 'admin.php?page=ys-cache' ) ), esc_html__( 'Open YS CACHE settings', 'ys-cache' ) ),
            ] )
        );
    }
}
