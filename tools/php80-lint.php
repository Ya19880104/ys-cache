<?php
/**
 * drop-in 端檔案的 PHP 8.0 語法檢查（設計 7.2 節）。
 *
 * 提前快取的讀取器在 WordPress 載入前執行（wp-content/advanced-cache.php → templates/early-cache.php），外掛標示 Requires PHP: 8.0，
 * 網站的 PHP 可能只有 8.0。測試套件只跑 PHP 8.5，看不出這些檔案用了 8.1 以後才有的語法或函式；這裡以 token_get_all()（TOKEN_PARSE）
 * 掃描 FILES 列出的檔案，回報「檔名:行號: 名稱」。
 *
 * - 語法：enum、readonly 屬性與類別、never 型別、initializer 裡的 new、first-class callable、交集型別、DNF 型別、獨立的 true／false／null
 *   型別、有型別的類別常數、0o 八進位、動態類別常數存取、property hooks、非對稱可見性；另外也找 final 類別常數、trait 裡的常數、
 *   靜態變數的非常數初始值、不加括號的 new、管線運算子、(void) 轉型、常數運算式裡的閉包、final 提升屬性。
 * - 函式：FUNCTIONS 列出的 PHP 8.1 以後才有的函式，只算函式呼叫（方法呼叫、字串、有命名空間的同名函式不算）。
 * - 要用 PHP 8.5 執行：比較舊的 PHP 解析不了的檔案（例如有 8.4 的 property hooks）只會回報無法解析，結束碼一樣不是 0。
 *
 * 用法：
 *   php tools/php80-lint.php            檢查 FILES 列出的 drop-in 端檔案
 *   php tools/php80-lint.php 檔案 ...    檢查指定的檔案
 *   php tools/php80-lint.php --list     列出 FILES
 * 結束碼：0 沒有問題；1 找到 PHP 8.1 以後的語法或函式；2 有檔案無法檢查（讀不到，或這個 PHP 無法解析）。
 * scripts/build.ps1 在打包前執行，結束碼不是 0 就中止。
 */

namespace YangSheep\Cache\Tools;

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

final class YSCachePhp80Lint {
    /**
     * drop-in 端的檔案（相對於外掛根目錄）：WordPress 載入前執行，語法要維持 PHP 8.0。drop-in 加入新的檔案時加在這裡，這是唯一的清單
     * （tests/php80-lint.php 也確認 templates/early-cache.php 載入的檔案都在上面）。
     */
    public const FILES = [
        'templates/early-cache.php',
        'src/YSCacheEarlyRequest.php',
        'src/YSCacheEarlyStore.php',
        'src/YSCacheEarlyOutput.php',
        'src/YSCachePreloadToken.php',
    ];

    /**
     * PHP 8.1 以後才有的函式與加入的版本（函式名稱不分大小寫）。8.3 以後的部分取自 PHP 8.5 與 8.2 的函式清單差異；
     * 沒有在這兩個版本載入的擴充（sodium、gd、sockets……）不列入。
     */
    private const FUNCTIONS = [
        'array_is_list' => '8.1', 'enum_exists' => '8.1', 'fdatasync' => '8.1', 'fsync' => '8.1', 'mysqli_fetch_column' => '8.1',
        'pcntl_rfork' => '8.1',
        'curl_upkeep' => '8.2', 'ini_parse_quantity' => '8.2', 'libxml_get_external_entity_loader' => '8.2', 'memory_reset_peak_usage' => '8.2',
        'mysqli_execute_query' => '8.2', 'openssl_cipher_key_length' => '8.2',
        'json_validate' => '8.3', 'mb_str_pad' => '8.3', 'posix_eaccess' => '8.3', 'posix_fpathconf' => '8.3', 'posix_pathconf' => '8.3',
        'posix_sysconf' => '8.3', 'str_decrement' => '8.3', 'str_increment' => '8.3', 'stream_context_set_options' => '8.3',
        'array_all' => '8.4', 'array_any' => '8.4', 'array_find' => '8.4', 'array_find_key' => '8.4', 'bcceil' => '8.4', 'bcdivmod' => '8.4',
        'bcfloor' => '8.4', 'bcround' => '8.4', 'fpow' => '8.4', 'grapheme_str_split' => '8.4', 'http_clear_last_response_headers' => '8.4',
        'http_get_last_response_headers' => '8.4', 'intltz_get_iana_id' => '8.4', 'mb_lcfirst' => '8.4', 'mb_ltrim' => '8.4', 'mb_rtrim' => '8.4',
        'mb_trim' => '8.4', 'mb_ucfirst' => '8.4', 'opcache_jit_blacklist' => '8.4', 'pcntl_getcpu' => '8.4', 'pcntl_getcpuaffinity' => '8.4',
        'pcntl_getqos_class' => '8.4', 'pcntl_setcpuaffinity' => '8.4', 'pcntl_setns' => '8.4', 'pcntl_setqos_class' => '8.4', 'pcntl_waitid' => '8.4',
        'request_parse_body' => '8.4',
        'array_first' => '8.5', 'array_last' => '8.5', 'curl_multi_get_handles' => '8.5', 'curl_share_init_persistent' => '8.5',
        'get_error_handler' => '8.5', 'get_exception_handler' => '8.5', 'grapheme_levenshtein' => '8.5', 'locale_add_likely_subtags' => '8.5',
        'locale_is_right_to_left' => '8.5', 'locale_minimize_subtags' => '8.5', 'opcache_is_script_cached_in_file_cache' => '8.5',
    ];

    /** 這次檢查找到的項目：[ 行號, 名稱 ]。 */
    private static array $found = [];

    public static function main( array $argv ): int {
        $arguments = array_slice( $argv, 1 );
        if ( $arguments === [ '--list' ] ) {
            echo implode( "\n", self::FILES ), "\n";
            return 0;
        }
        $files = [];
        if ( $arguments === [] ) {
            foreach ( self::FILES as $file ) {
                $files[ $file ] = dirname( __DIR__ ) . '/' . $file;
            }
        } else {
            $files = array_combine( $arguments, $arguments );
        }
        $problems = 0;
        $failed = 0;
        foreach ( $files as $label => $path ) {
            $code = is_file( $path ) ? @file_get_contents( $path ) : false;
            if ( ! is_string( $code ) ) {
                echo $label, ": cannot read the file\n";
                $failed++;
                continue;
            }
            try {
                $found = self::check( $code );
            } catch ( \ParseError $error ) {
                echo $label, ':', $error->getLine(), ': cannot parse with PHP ', PHP_VERSION, ': ', $error->getMessage(), "\n";
                $failed++;
                continue;
            }
            foreach ( $found as [ $line, $construct ] ) {
                echo $label, ':', $line, ': ', $construct, "\n";
                $problems++;
            }
        }
        if ( $failed > 0 ) {
            echo 'php80-lint: ', $failed, ' of ', count( $files ), " files could not be checked\n";
            return 2;
        }
        if ( $problems > 0 ) {
            echo 'php80-lint: ', $problems, " problems (PHP 8.1+ syntax or functions); the drop-in side must keep PHP 8.0 syntax\n";
            return 1;
        }
        echo 'php80-lint: ', count( $files ), ' files checked with PHP ', PHP_VERSION, ", no PHP 8.1+ syntax or functions\n";
        return 0;
    }

    /**
     * 一段程式碼裡 PHP 8.1 以後的語法與函式：[ [ 行號, 名稱 ], ... ]，依行號排序、不重複。程式碼這個 PHP 無法解析時丟出 \ParseError。
     */
    public static function check( string $code ): array {
        $tokens = self::tokens( $code );
        $pairs = self::pairs( $tokens );
        self::$found = [];
        self::scanTokens( $tokens, $pairs );
        self::scanDeclarations( $tokens, $pairs );
        $found = [];
        foreach ( self::$found as [ $line, $construct ] ) {
            $found[ $line . "\n" . $construct ] = [ $line, $construct ];
        }
        $found = array_values( $found );
        usort( $found, static fn ( array $left, array $right ): int => $left[0] <=> $right[0] ?: strcmp( $left[1], $right[1] ) );
        return $found;
    }

    /**
     * 有意義的 token：[ 種類, 文字, 行號 ]，去掉空白與註解。TOKEN_PARSE 讓當成名稱使用的保留字（例如 Foo::READONLY、->enum）變成 T_STRING。
     */
    private static function tokens( string $code ): array {
        $skipped = [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_INLINE_HTML ];
        $tokens = [];
        $line = 1;
        foreach ( token_get_all( $code, TOKEN_PARSE ) as $token ) {
            [ $id, $text ] = is_array( $token ) ? $token : [ $token, $token ];
            $line = is_array( $token ) ? $token[2] : $line;
            if ( $id === T_CLOSE_TAG ) {
                // 結束標記（T_CLOSE_TAG）也結束一個敘述。
                $tokens[] = [ ';', $text, $line ];
            } elseif ( ! in_array( $id, $skipped, true ) ) {
                $tokens[] = [ $id, $text, $line ];
            }
            $line += substr_count( $text, "\n" );
        }
        return $tokens;
    }

    /** 每個左括號（( [ { #[，以及字串裡的 {$ 與 ${）對應的右括號位置。 */
    private static function pairs( array $tokens ): array {
        $pairs = [];
        $open = [];
        foreach ( $tokens as $index => $token ) {
            if ( in_array( $token[0], [ '(', '[', '{', T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ], true ) ) {
                $open[] = $index;
            } elseif ( in_array( $token[0], [ ')', ']', '}' ], true ) && $open !== [] ) {
                $pairs[ array_pop( $open ) ] = $index;
            }
        }
        return $pairs;
    }

    /** 只看單一 token（與它前後的 token）就能判斷的語法與函式呼叫。 */
    private static function scanTokens( array $tokens, array $pairs ): void {
        $setVisibility = [ self::token( 'T_PUBLIC_SET' ), self::token( 'T_PROTECTED_SET' ), self::token( 'T_PRIVATE_SET' ) ];
        $className = [ T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_STATIC, T_VARIABLE ];
        foreach ( $tokens as $index => [ $id, $text, $line ] ) {
            $previous = $tokens[ $index - 1 ][0] ?? null;
            $next = $tokens[ $index + 1 ][0] ?? null;
            if ( $id === self::token( 'T_ENUM' ) ) {
                self::add( $line, 'enum (PHP 8.1)' );
            } elseif ( $id === self::token( 'T_READONLY' ) ) {
                // readonly class 是 8.2（final、abstract 可以寫在中間）；屬性與建構子提升的參數是 8.1。
                $after = $index + 1;
                while ( in_array( $tokens[ $after ][0] ?? null, [ T_FINAL, T_ABSTRACT ], true ) ) {
                    $after++;
                }
                self::add( $line, ( $tokens[ $after ][0] ?? null ) === T_CLASS ? 'readonly class (PHP 8.2)' : 'readonly property (PHP 8.1)' );
            } elseif ( in_array( $id, $setVisibility, true ) ) {
                self::add( $line, 'asymmetric visibility (PHP 8.4)' );
            } elseif ( $id === T_LNUMBER && preg_match( '~\A0[oO]~', $text ) ) {
                self::add( $line, 'explicit octal 0o (PHP 8.1)' );
            } elseif ( $id === '(' && $next === T_ELLIPSIS && ( $tokens[ $index + 2 ][0] ?? null ) === ')' ) {
                // strlen(...)；f(...$args) 是展開參數，PHP 8.0 就有。
                self::add( $line, 'first-class callable syntax (PHP 8.1)' );
            } elseif ( $id === T_DOUBLE_COLON && $next === '{' && isset( $pairs[ $index + 1 ] ) && ( $tokens[ $pairs[ $index + 1 ] + 1 ][0] ?? null ) !== '(' ) {
                // Foo::{$name}；Foo::{'method'}() 是動態的靜態方法呼叫，PHP 8.0 就有。
                self::add( $line, 'dynamic class constant fetch (PHP 8.3)' );
            } elseif ( $id === self::token( 'T_PIPE' ) ) {
                self::add( $line, 'pipe operator (PHP 8.5)' );
            } elseif ( $id === self::token( 'T_VOID_CAST' ) ) {
                self::add( $line, '(void) cast (PHP 8.5)' );
            } elseif ( $id === T_NEW ) {
                // new Foo()->bar()：PHP 8.4 以前要寫成 ( new Foo() )->bar()。
                $arguments = $index + 2;
                if ( in_array( $next, $className, true ) && ( $tokens[ $arguments ][0] ?? null ) === '(' && isset( $pairs[ $arguments ] )
                    && in_array( $tokens[ $pairs[ $arguments ] + 1 ][0] ?? null, [ T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, '[' ], true ) ) {
                    self::add( $line, 'new without parentheses (PHP 8.4)' );
                }
            } elseif ( ( $id === T_STRING || $id === T_NAME_FULLY_QUALIFIED ) && $next === '(' ) {
                // 函式呼叫：array_find( 與 \array_find(。方法呼叫、靜態方法、宣告同名的函式或方法不算。
                $name = strtolower( ltrim( $text, '\\' ) );
                $declared = in_array( $previous, [ T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW ], true )
                    || ( self::ampersand( $previous ) && ( $tokens[ $index - 2 ][0] ?? null ) === T_FUNCTION );
                if ( isset( self::FUNCTIONS[ $name ] ) && ! $declared ) {
                    self::add( $line, $name . '() (PHP ' . self::FUNCTIONS[ $name ] . ')' );
                }
            }
        }
    }

    /**
     * 要看宣告結構才能判斷的語法：參數、回傳值與屬性的型別，類別常數，property hooks，各種初始值。逐一走過 token，記下每個 { 是類別本體、
     * 函式本體或其他區塊；類別本體第一層的每個成員交給 member()。
     */
    private static function scanDeclarations( array $tokens, array $pairs ): void {
        $bodies = [];
        $scopes = [];
        $count = count( $tokens );
        for ( $index = 0; $index < $count; $index++ ) {
            $id = $tokens[ $index ][0];
            $scope = $scopes === [] ? null : $scopes[ count( $scopes ) - 1 ];
            $inClass = $scope !== null && $scope[0] === 'class';
            if ( $inClass && $index === $scope[2] && $id !== '}' ) {
                $scopes[ count( $scopes ) - 1 ][2] = self::member( $tokens, $pairs, $index, $scope[1] ) + 1;
            }
            if ( in_array( $id, [ '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ], true ) ) {
                $body = $bodies[ $index ] ?? [ 'block', '' ];
                $scopes[] = [ $body[0], $body[1], $index + 1 ];
            } elseif ( $id === '}' ) {
                array_pop( $scopes );
            } elseif ( $id === T_FUNCTION || $id === T_FN ) {
                $body = self::signature( $tokens, $pairs, $index );
                if ( $body !== null ) {
                    $bodies[ $body ] = [ 'function', '' ];
                }
            } elseif ( in_array( $id, [ T_CLASS, T_INTERFACE, T_TRAIT, self::token( 'T_ENUM' ) ], true ) && ( $tokens[ $index - 1 ][0] ?? null ) !== T_DOUBLE_COLON ) {
                // 類別本體：跳過匿名類別的建構子參數，找到第一個 {。
                $body = $index + 1;
                while ( $body < $count && $tokens[ $body ][0] !== '{' ) {
                    $body = $tokens[ $body ][0] === '(' ? self::skip( $pairs, $body ) : $body + 1;
                }
                $bodies[ $body ] = [ 'class', strtolower( $tokens[ $index ][1] ) ];
            } elseif ( $id === T_CONST && ! $inClass && ( $tokens[ $index - 1 ][0] ?? null ) !== T_USE ) {
                // 全域常數（類別常數在 member()）。
                self::initializer( $tokens, $pairs, $index + 1, self::end( $tokens, $pairs, $index + 1, [ ';' ] ) );
            } elseif ( $id === T_STATIC && ( $tokens[ $index + 1 ][0] ?? null ) === T_VARIABLE && ! $inClass ) {
                self::staticVariables( $tokens, $pairs, $index + 1 );
            } elseif ( $id === T_ATTRIBUTE && isset( $pairs[ $index ] ) ) {
                self::initializer( $tokens, $pairs, $index + 1, $pairs[ $index ] );
            }
        }
    }

    /** 類別本體第一層的一個成員（從 $start 開始），回傳它最後一個 token 的位置。$kind 是 class、interface、trait 或 enum。 */
    private static function member( array $tokens, array $pairs, int $start, string $kind ): int {
        $index = $start;
        while ( ( $tokens[ $index ][0] ?? null ) === T_ATTRIBUTE && isset( $pairs[ $index ] ) ) {
            $index = $pairs[ $index ] + 1;
        }
        $final = false;
        while ( in_array( $tokens[ $index ][0] ?? null, self::modifiers(), true ) ) {
            $final = $final || $tokens[ $index ][0] === T_FINAL;
            $index++;
        }
        $id = $tokens[ $index ][0] ?? null;
        $line = $tokens[ $index ][2] ?? 0;
        if ( $id === T_FUNCTION ) {
            // 方法：參數與回傳型別由 signature() 檢查，這裡只找結尾（本體的 }，或抽象方法的 ;）。
            $end = $index + 1;
            while ( isset( $tokens[ $end ] ) && $tokens[ $end ][0] !== '{' && $tokens[ $end ][0] !== ';' ) {
                $end = self::skip( $pairs, $end );
            }
            return ( $tokens[ $end ][0] ?? null ) === '{' ? $pairs[ $end ] ?? $end : $end;
        }
        if ( $id === T_CONST ) {
            if ( $final ) {
                self::add( $line, 'final class constant (PHP 8.1)' );
            }
            if ( $kind === 'trait' ) {
                self::add( $line, 'constant in trait (PHP 8.2)' );
            }
            $end = self::end( $tokens, $pairs, $index + 1, [ ';' ] );
            $equals = $index + 1;
            while ( $equals < $end && $tokens[ $equals ][0] !== '=' ) {
                $equals++;
            }
            // const 與第一個 = 之間不只常數名稱，就是有型別。
            if ( $equals - $index > 2 ) {
                self::add( $line, 'typed class constant (PHP 8.3)' );
            }
            self::initializer( $tokens, $pairs, $equals + 1, $end );
            return $end;
        }
        if ( $id === T_USE ) {
            // 引入 trait：use A, B; 或 use A, B { … }。
            $end = $index + 1;
            while ( isset( $tokens[ $end ] ) && $tokens[ $end ][0] !== ';' && $tokens[ $end ][0] !== '{' ) {
                $end++;
            }
            return ( $tokens[ $end ][0] ?? null ) === '{' ? $pairs[ $end ] ?? $end : $end;
        }
        if ( $id === T_CASE ) {
            return self::end( $tokens, $pairs, $index + 1, [ ';' ] );
        }
        // 屬性：[型別] $a [= 預設值][, $b [= 預設值]]; 或 [型別] $a [= 預設值] { hooks }。
        $variable = $index;
        while ( isset( $tokens[ $variable ] ) && $tokens[ $variable ][0] !== T_VARIABLE && $tokens[ $variable ][0] !== '}' ) {
            $variable++;
        }
        self::type( $tokens, $index, $variable );
        if ( ( $tokens[ $variable ][0] ?? null ) !== T_VARIABLE ) {
            return $variable - 1;
        }
        $end = self::end( $tokens, $pairs, $variable + 1, [ ';', '{' ] );
        self::initializer( $tokens, $pairs, $variable + 1, $end );
        if ( ( $tokens[ $end ][0] ?? null ) === '{' ) {
            self::add( $tokens[ $variable ][2], 'property hooks (PHP 8.4)' );
            return $pairs[ $end ] ?? $end;
        }
        return $end;
    }

    /**
     * 函式、方法、閉包或箭頭函式的參數與回傳型別。回傳函式本體 { 的位置；不是函式宣告（use function）或沒有本體時回傳 null。
     */
    private static function signature( array $tokens, array $pairs, int $function ): ?int {
        $parts = self::parts( $tokens, $pairs, $function );
        if ( $parts === null ) {
            return null;
        }
        [ $open, $typeStart, $typeEnd, $body ] = $parts;
        $close = $pairs[ $open ];
        for ( $index = $open + 1; $index < $close; ) {
            $end = min( self::end( $tokens, $pairs, $index, [ ',' ] ), $close );
            self::parameter( $tokens, $pairs, $index, $end );
            $index = $end + 1;
        }
        if ( $typeStart !== null ) {
            self::type( $tokens, $typeStart, $typeEnd );
        }
        return $body;
    }

    /**
     * 函式宣告各部分的位置：[ 參數的 (, 回傳型別的開始（沒有時 null）, 回傳型別的結尾, 本體的 {（沒有時 null） ]。
     * function 後面不是參數（use function、use const 之類）時回傳 null。
     */
    private static function parts( array $tokens, array $pairs, int $function ): ?array {
        $index = $function + 1;
        if ( self::ampersand( $tokens[ $index ][0] ?? null ) ) {
            $index++;
        }
        if ( ( $tokens[ $index ][0] ?? null ) === T_STRING ) {
            $index++;
        }
        if ( ( $tokens[ $index ][0] ?? null ) !== '(' || ! isset( $pairs[ $index ] ) ) {
            return null;
        }
        $open = $index;
        $index = $pairs[ $open ] + 1;
        if ( ( $tokens[ $index ][0] ?? null ) === T_USE && ( $tokens[ $index + 1 ][0] ?? null ) === '(' && isset( $pairs[ $index + 1 ] ) ) {
            $index = $pairs[ $index + 1 ] + 1;
        }
        $typeStart = null;
        if ( ( $tokens[ $index ][0] ?? null ) === ':' ) {
            $typeStart = $index + 1;
            $index = $typeStart;
            while ( isset( $tokens[ $index ] ) && ! in_array( $tokens[ $index ][0], [ '{', ';', T_DOUBLE_ARROW ], true ) ) {
                $index = self::skip( $pairs, $index );
            }
        }
        return [ $open, $typeStart, $index, ( $tokens[ $index ][0] ?? null ) === '{' ? $index : null ];
    }

    /** 一個參數（$start 到 $end 之前）：提升屬性的修飾詞、型別、預設值、property hooks。 */
    private static function parameter( array $tokens, array $pairs, int $start, int $end ): void {
        $index = $start;
        while ( $index < $end && $tokens[ $index ][0] === T_ATTRIBUTE && isset( $pairs[ $index ] ) ) {
            $index = $pairs[ $index ] + 1;
        }
        while ( $index < $end && in_array( $tokens[ $index ][0], self::modifiers(), true ) ) {
            if ( $tokens[ $index ][0] === T_FINAL ) {
                self::add( $tokens[ $index ][2], 'final promoted property (PHP 8.5)' );
            }
            $index++;
        }
        $variable = $index;
        while ( $variable < $end && $tokens[ $variable ][0] !== T_VARIABLE ) {
            $variable++;
        }
        // 型別在變數之前；緊接在變數前的 & 與 ... 是傳參考與可變參數，不屬於型別。
        $typeEnd = $variable;
        while ( $typeEnd > $index && ( $tokens[ $typeEnd - 1 ][0] === T_ELLIPSIS || self::ampersand( $tokens[ $typeEnd - 1 ][0] ) ) ) {
            $typeEnd--;
        }
        self::type( $tokens, $index, $typeEnd );
        if ( $variable >= $end ) {
            return;
        }
        $stop = min( self::end( $tokens, $pairs, $variable + 1, [ '{', ',' ] ), $end );
        if ( ( $tokens[ $variable + 1 ][0] ?? null ) === '=' ) {
            self::initializer( $tokens, $pairs, $variable + 2, $stop );
        }
        if ( $stop < $end && $tokens[ $stop ][0] === '{' ) {
            self::add( $tokens[ $variable ][2], 'property hooks (PHP 8.4)' );
        }
    }

    /** 型別（$start 到 $end 之前的 token）。 */
    private static function type( array $tokens, int $start, int $end ): void {
        if ( $start >= $end ) {
            return;
        }
        $line = $tokens[ $start ][2];
        $names = [];
        $grouped = false;
        $intersection = false;
        for ( $index = $start; $index < $end; $index++ ) {
            $id = $tokens[ $index ][0];
            if ( $id === '(' ) {
                $grouped = true;
            } elseif ( self::ampersand( $id ) ) {
                $intersection = true;
            } elseif ( ! in_array( $id, [ '?', ')', '|' ], true ) ) {
                $names[] = strtolower( ltrim( $tokens[ $index ][1], '\\' ) );
            }
        }
        if ( $grouped ) {
            self::add( $line, 'DNF type (PHP 8.2)' );
        } elseif ( $intersection ) {
            self::add( $line, 'intersection type (PHP 8.1)' );
        }
        if ( in_array( 'never', $names, true ) ) {
            self::add( $line, 'never type (PHP 8.1)' );
        }
        if ( in_array( 'true', $names, true ) ) {
            self::add( $line, 'true type (PHP 8.2)' );
        }
        // 只由 null 與 false 組成：null、false、?false、false|null。int|false、?int 在 PHP 8.0 就能用。
        if ( $names !== [] && array_diff( $names, [ 'null', 'false' ] ) === [] ) {
            self::add( $line, 'standalone null/false type (PHP 8.2)' );
        }
    }

    /** 常數運算式（參數預設值、常數、屬性預設值、attribute 參數）：PHP 8.1 起才能用 new，8.5 起才能放閉包。 */
    private static function initializer( array $tokens, array $pairs, int $start, int $end ): void {
        for ( $index = $start; $index < $end; $index++ ) {
            $id = $tokens[ $index ][0];
            if ( $id === T_NEW ) {
                self::add( $tokens[ $index ][2], 'new in initializer (PHP 8.1)' );
            } elseif ( $id === T_FUNCTION || $id === T_FN ) {
                self::add( $tokens[ $index ][2], 'closure in constant expression (PHP 8.5)' );
                $parts = self::parts( $tokens, $pairs, $index );
                if ( $parts !== null && $parts[3] !== null ) {
                    $index = $pairs[ $parts[3] ] ?? $index;
                }
            }
        }
    }

    /** static $a = …, $b = …; 的初始值：PHP 8.0 只接受常數運算式（8.1 起可以 new，8.3 起可以是任何運算式）。 */
    private static function staticVariables( array $tokens, array $pairs, int $variable ): void {
        $calls = [ T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_VARIABLE, T_STATIC, ')', ']', '}' ];
        while ( ( $tokens[ $variable ][0] ?? null ) === T_VARIABLE ) {
            $end = self::end( $tokens, $pairs, $variable + 1, [ ',', ';' ] );
            for ( $index = ( $tokens[ $variable + 1 ][0] ?? null ) === '=' ? $variable + 2 : $end; $index < $end; $index++ ) {
                $id = $tokens[ $index ][0];
                if ( $id === T_NEW ) {
                    self::add( $tokens[ $index ][2], 'new in initializer (PHP 8.1)' );
                    // 類別名稱與建構子的參數屬於 new。
                    $index++;
                    if ( ( $tokens[ $index + 1 ][0] ?? null ) === '(' && isset( $pairs[ $index + 1 ] ) ) {
                        $index = $pairs[ $index + 1 ];
                    }
                } elseif ( in_array( $id, [ T_VARIABLE, T_FUNCTION, T_FN, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ], true )
                    || ( $id === '(' && in_array( $tokens[ $index - 1 ][0], $calls, true ) ) ) {
                    self::add( $tokens[ $index ][2], 'non-constant static variable initializer (PHP 8.3)' );
                }
            }
            if ( ( $tokens[ $end ][0] ?? null ) !== ',' ) {
                return;
            }
            $variable = $end + 1;
        }
    }

    /**
     * 從 $start 往後，同一層第一個屬於 $stops 的 token，或包住這一段的右括號的位置（到檔案結尾時是 token 數）。
     * 跳過括號，以及閉包的本體（{ 不在 $stops 裡時，所有 { … } 都會跳過）。
     */
    private static function end( array $tokens, array $pairs, int $start, array $stops ): int {
        $closure = false;
        $index = $start;
        while ( isset( $tokens[ $index ] ) ) {
            $id = $tokens[ $index ][0];
            if ( $id === T_FUNCTION ) {
                $closure = true;
            } elseif ( $id === '{' && $closure ) {
                $closure = false;
                $index = self::skip( $pairs, $index );
                continue;
            }
            if ( in_array( $id, $stops, true ) || in_array( $id, [ ')', ']', '}' ], true ) ) {
                return $index;
            }
            $index = self::skip( $pairs, $index );
        }
        return $index;
    }

    /** 下一個位置：左括號跳到對應的右括號之後。 */
    private static function skip( array $pairs, int $index ): int {
        return isset( $pairs[ $index ] ) ? $pairs[ $index ] + 1 : $index + 1;
    }

    /** 類別成員與提升屬性的修飾詞。 */
    private static function modifiers(): array {
        return [ T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL, T_VAR, self::token( 'T_READONLY' ),
            self::token( 'T_PUBLIC_SET' ), self::token( 'T_PROTECTED_SET' ), self::token( 'T_PRIVATE_SET' ) ];
    }

    /** & 在 PHP 8.1 起分成兩種 token（後面是不是變數）。 */
    private static function ampersand( $id ): bool {
        return $id === '&' || $id === self::token( 'T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG' ) || $id === self::token( 'T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG' );
    }

    /** token 種類；執行的 PHP 沒有這個 token 時回傳名稱字串，不會等於任何 token。 */
    private static function token( string $name ) {
        return defined( $name ) ? constant( $name ) : $name;
    }

    private static function add( int $line, string $construct ): void {
        self::$found[] = [ $line, $construct ];
    }
}

exit( YSCachePhp80Lint::main( $argv ) );
