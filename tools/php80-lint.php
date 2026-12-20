<?php
/**
 * drop-in 端檔案的 PHP 8.0 語法檢查（設計 7.2 節）。
 *
 * 提前快取的讀取器在 WordPress 載入前執行（wp-content/advanced-cache.php → templates/early-cache.php），外掛標示 Requires PHP: 8.0，
 * 網站的 PHP 可能只有 8.0。測試套件只跑 PHP 8.5，看不出這些檔案用了 8.1 以後才有的語法或函式；這裡以 token_get_all()（TOKEN_PARSE）
 * 掃描 FILES 列出的檔案，回報「檔名:行號: 名稱」。
 *
 * - 語法：enum、readonly 屬性與類別、never 型別、initializer 裡的 new、first-class callable、交集型別、DNF 型別、獨立的 true／false／null
 *   型別、有型別的類別常數、0o 八進位、動態類別常數存取、property hooks、非對稱可見性；另外也找 final 類別常數、final 屬性、trait 裡的
 *   常數、不加括號的 new、管線運算子、(void) 轉型、final 提升屬性、全域常數的 attribute、clone with。
 * - 常數運算式（常數、類別常數、屬性與參數的預設值、attribute 參數、靜態變數的初始值）只接受 PHP 8.0 允許的寫法：字面值、常數、類別常數
 *   與 ::class、魔術常數、陣列、括號與運算子，其他一律回報（new、轉型、->、閉包、函式呼叫、match……）。PHP 8.0 遇到這些是編譯錯誤，
 *   不是 ParseError，drop-in 的 try … catch 接不住，整個網站每個請求都會失敗。
 * - 函式：FUNCTIONS 列出的 PHP 8.1 以後才有的函式，算函式呼叫（含 use function 的別名、沒有命名空間時的 namespace\f()）與 use function
 *   匯入；方法呼叫、字串、attribute 的類別名稱不算。呼叫的是這個檔案宣告的同名函式（polyfill：命名空間裡的 function array_find()，
 *   或 use function 匯入的其他命名空間函式）時也不算；polyfill 寫在別的檔案時，請以 \命名空間\array_find() 或 namespace\array_find() 呼叫。
 * - 要用 PHP 8.5 的命令列（php）執行：比較舊的 PHP 解析不了的檔案（例如有 8.4 的 property hooks）只會回報無法解析，結束碼一樣不是 0；
 *   php-cgi 之類不是命令列的 PHP 不檢查，結束碼 2。
 *
 * 用法：
 *   php tools/php80-lint.php            檢查 FILES 列出的 drop-in 端檔案
 *   php tools/php80-lint.php 檔案 ...    檢查指定的檔案
 *   php tools/php80-lint.php --list     列出 FILES
 * 結束碼：0 沒有問題；1 找到 PHP 8.1 以後的語法或函式；2 有檔案無法檢查（讀不到，或這個 PHP 無法解析），或不是以命令列執行。
 * scripts/build.ps1 在打包前執行，結束碼不是 0、或最後一行不是「no PHP 8.1+ syntax or functions」就中止。
 */

namespace YangSheep\Cache\Tools;

if ( PHP_SAPI !== 'cli' ) {
    // php-cgi 之類：不檢查，也不能被當成通過。
    echo 'php80-lint: run this check with the command-line PHP (php), not ', PHP_SAPI, "\n";
    exit( 2 );
}

final class YSCachePhp80Lint {
    /**
     * drop-in 端的檔案（相對於外掛根目錄）：WordPress 載入前執行，語法要維持 PHP 8.0。drop-in 加入新的檔案時加在這裡，這是唯一的清單
     * （tests/php80-lint.php 也確認這些檔案載入的檔案都在上面）。
     */
    public const FILES = [
        'templates/early-cache.php',
        'src/YSCacheEarlyRequest.php',
        'src/YSCacheEarlyStore.php',
        'src/YSCacheEarlyOutput.php',
        'src/YSCachePreloadToken.php',
        'src/YSCacheEarlyGuard.php',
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
        $declared = self::scanDeclarations( $tokens, $pairs );
        self::scanTokens( $tokens, $pairs, $declared );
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

    /**
     * 只看單一 token（與它前後的 token）就能判斷的語法，以及函式呼叫與 use function。$declared 是這個檔案宣告的函式（小寫的完整名稱）。
     */
    private static function scanTokens( array $tokens, array $pairs, array $declared ): void {
        $setVisibility = [ self::token( 'T_PUBLIC_SET' ), self::token( 'T_PROTECTED_SET' ), self::token( 'T_PRIVATE_SET' ) ];
        // 目前的命名空間（小寫，全域是空字串）、這個命名空間的 use function（別名 => 完整名稱）、attribute 的類別名稱位置。
        $namespace = '';
        $imports = [];
        $attributeNames = [];
        foreach ( $tokens as $index => [ $id, $text, $line ] ) {
            $previous = $tokens[ $index - 1 ][0] ?? null;
            $next = $tokens[ $index + 1 ][0] ?? null;
            if ( $id === T_NAMESPACE ) {
                $namespace = self::namespaceName( $tokens, $index );
                $imports = [];
            } elseif ( $id === T_USE ) {
                foreach ( self::functionImports( $tokens, $index ) as $alias => [ $name, $importLine ] ) {
                    $imports[ $alias ] = $name;
                    // use function array_find [as af];：匯入 PHP 8.1 以後的全域函式（這個檔案沒有宣告同名的 polyfill）。
                    if ( isset( self::FUNCTIONS[ $name ] ) && ! isset( $declared[ $name ] ) ) {
                        self::add( $importLine, $name . '() (PHP ' . self::FUNCTIONS[ $name ] . ')' );
                    }
                }
            } elseif ( $id === T_ATTRIBUTE ) {
                $attributeNames += self::attributeNames( $tokens, $pairs, $index );
            } elseif ( $id === self::token( 'T_ENUM' ) ) {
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
            } elseif ( ( $id === T_LNUMBER || $id === T_DNUMBER ) && preg_match( '~\A0[oO]~', $text ) ) {
                // 超過整數範圍的 0o… 是 T_DNUMBER。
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
                // new Foo()->bar()、new class {}->bar()、new Foo()()：PHP 8.4 以前要寫成 ( new Foo() )->bar()。
                $after = self::afterNew( $tokens, $pairs, $index );
                if ( $after !== null && in_array( $tokens[ $after ][0] ?? null, [ T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, '[', '(' ], true ) ) {
                    self::add( $line, 'new without parentheses (PHP 8.4)' );
                }
            } elseif ( $id === T_CLONE && $next === '(' && isset( $pairs[ $index + 1 ] ) ) {
                // clone( $a, [ … ] )、clone( object: $a )、clone( ...$a )：PHP 8.5 起 clone 可以像函式一樣接參數；clone( $a ) 只是括號。
                $first = $tokens[ $index + 2 ][0] ?? null;
                $second = $tokens[ $index + 3 ][0] ?? null;
                if ( ( $tokens[ self::end( $tokens, $pairs, $index + 2, [ ',' ] ) ][0] ?? null ) === ','
                    || ( $first === T_STRING && $second === ':' ) || ( $first === T_ELLIPSIS && $second !== ')' ) ) {
                    self::add( $line, 'clone with (PHP 8.5)' );
                }
            } elseif ( in_array( $id, [ T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE ], true ) && $next === '(' && ! isset( $attributeNames[ $index ] ) ) {
                // 函式呼叫：array_find(、\array_find(、use function 的別名，以及沒有命名空間時的 namespace\array_find(。
                // 方法、靜態方法、new 的類別、宣告同名的函式或方法、attribute 的類別名稱不算。
                $declaration = in_array( $previous, [ T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW ], true )
                    || ( self::ampersand( $previous ) && ( $tokens[ $index - 2 ][0] ?? null ) === T_FUNCTION );
                $name = $declaration ? null : self::calledFunction( $id, $text, $namespace, $imports, $declared );
                if ( $name !== null && isset( self::FUNCTIONS[ $name ] ) ) {
                    self::add( $line, $name . '() (PHP ' . self::FUNCTIONS[ $name ] . ')' );
                }
            }
        }
    }

    /**
     * 要看宣告結構才能判斷的語法：參數、回傳值與屬性的型別，類別常數，property hooks，各種初始值，attribute。逐一走過 token，記下每個 {
     * 是類別本體、函式本體或其他區塊；類別本體第一層的每個成員交給 member()。回傳這個檔案宣告的函式（不含方法）：小寫的完整名稱 => true。
     */
    private static function scanDeclarations( array $tokens, array $pairs ): array {
        $bodies = [];
        $scopes = [];
        $declared = [];
        $namespace = '';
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
            } elseif ( $id === T_NAMESPACE ) {
                $namespace = self::namespaceName( $tokens, $index );
            } elseif ( $id === T_FUNCTION || $id === T_FN ) {
                $body = self::signature( $tokens, $pairs, $index );
                if ( $body !== null ) {
                    $bodies[ $body ] = [ 'function', '' ];
                }
                // 函式宣告（不是方法、閉包）：呼叫同名的函式時用的是它（polyfill）。
                $name = $index + ( self::ampersand( $tokens[ $index + 1 ][0] ?? null ) ? 2 : 1 );
                if ( $id === T_FUNCTION && ! $inClass && ( $tokens[ $name ][0] ?? null ) === T_STRING && ( $tokens[ $name + 1 ][0] ?? null ) === '(' ) {
                    $declared[ ltrim( $namespace . '\\' . strtolower( $tokens[ $name ][1] ), '\\' ) ] = true;
                }
            } elseif ( in_array( $id, [ T_CLASS, T_INTERFACE, T_TRAIT, self::token( 'T_ENUM' ) ], true ) ) {
                // 類別本體：跳過匿名類別的建構子參數，找到第一個 {。Foo::class 的 class 在 TOKEN_PARSE 是 T_STRING，不會到這裡。
                $body = $index + 1;
                while ( $body < $count && $tokens[ $body ][0] !== '{' ) {
                    $body = $tokens[ $body ][0] === '(' ? self::skip( $pairs, $body ) : $body + 1;
                }
                $bodies[ $body ] = [ 'class', strtolower( $tokens[ $index ][1] ) ];
            } elseif ( $id === T_CONST && ! $inClass && ( $tokens[ $index - 1 ][0] ?? null ) !== T_USE ) {
                // 全域常數（類別常數在 member()）。
                self::declarators( $tokens, $pairs, $index + 1, self::end( $tokens, $pairs, $index + 1, [ ';' ] ), false );
            } elseif ( $id === T_STATIC && ( $tokens[ $index + 1 ][0] ?? null ) === T_VARIABLE && ! $inClass ) {
                // 靜態變數：static $a = …, $b = …;
                self::declarators( $tokens, $pairs, $index + 1, self::end( $tokens, $pairs, $index + 1, [ ';' ] ), true );
            } elseif ( $id === T_ATTRIBUTE && isset( $pairs[ $index ] ) ) {
                self::attribute( $tokens, $pairs, $index, $inClass );
            }
        }
        return $declared;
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
            self::declarators( $tokens, $pairs, $index + 1, $end, false );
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
        if ( $final ) {
            // final 屬性與 property hooks 一起在 PHP 8.4 加入；PHP 8.0 編譯時就失敗。
            self::add( $line, 'final property (PHP 8.4)' );
        }
        $end = self::end( $tokens, $pairs, $variable + 1, [ ';', '{' ] );
        self::declarators( $tokens, $pairs, $variable, $end, false );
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
            self::expression( $tokens, $pairs, $variable + 2, $stop, false );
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

    /**
     * 宣告清單（$start 到 $end 之前）：A = …, B = …（常數）或 $a = …, $b = …（屬性、靜態變數），每個 = 後面是常數運算式。
     */
    private static function declarators( array $tokens, array $pairs, int $start, int $end, bool $static ): void {
        for ( $index = $start; $index < $end; ) {
            $stop = min( self::end( $tokens, $pairs, $index, [ ',', ';', '{' ] ), $end );
            $equals = $index;
            while ( $equals < $stop && $tokens[ $equals ][0] !== '=' ) {
                $equals++;
            }
            if ( $equals < $stop ) {
                self::expression( $tokens, $pairs, $equals + 1, $stop, $static );
            }
            $index = $stop + 1;
        }
    }

    /**
     * 一個常數運算式（$start 到 $end 之前）。PHP 8.0 只接受字面值、常數、類別常數與 ::class、魔術常數、陣列（含展開）、括號與運算子，
     * 其他寫法在 PHP 8.0 編譯時整個檔案失敗；回報第一個不接受的寫法就停止。$static 是靜態變數的初始值（PHP 8.3 起可以是任何運算式）；
     * 其他位置是常數、類別常數、屬性與參數的預設值、attribute 參數：8.1 起可以 new，8.2 起可以 ->，8.5 起可以轉型與閉包。
     */
    private static function expression( array $tokens, array $pairs, int $start, int $end, bool $static ): void {
        for ( $index = $start; $index < $end; $index++ ) {
            $id = $tokens[ $index ][0];
            $next = $tokens[ $index + 1 ][0] ?? null;
            if ( $id === T_ATTRIBUTE && isset( $pairs[ $index ] ) ) {
                // 閉包前面的 attribute：參數由 attribute() 另外檢查。
                $index = $pairs[ $index ];
                continue;
            }
            if ( self::constantToken( $id, $tokens[ $index - 1 ][0] ?? null, $next ) ) {
                continue;
            }
            if ( $id === T_NEW ) {
                $construct = 'new in initializer (PHP 8.1)';
            } elseif ( $static ) {
                $construct = 'non-constant static variable initializer (PHP 8.3)';
            } elseif ( $id === T_FUNCTION || $id === T_FN || ( $id === T_STATIC && ( $next === T_FUNCTION || $next === T_FN ) ) ) {
                $construct = 'closure in constant expression (PHP 8.5)';
            } elseif ( in_array( $id, [ T_INT_CAST, T_DOUBLE_CAST, T_STRING_CAST, T_ARRAY_CAST, T_OBJECT_CAST, T_BOOL_CAST, T_UNSET_CAST ], true ) ) {
                $construct = 'cast in constant expression (PHP 8.5)';
            } elseif ( $id === T_OBJECT_OPERATOR || $id === T_NULLSAFE_OBJECT_OPERATOR ) {
                $construct = 'property fetch in constant expression (PHP 8.2)';
            } elseif ( $id === '(' && $next === T_ELLIPSIS && ( $tokens[ $index + 2 ][0] ?? null ) === ')' ) {
                $construct = 'first-class callable syntax (PHP 8.1)';
            } elseif ( $id === T_DOUBLE_COLON && $next === '{' && ( $tokens[ ( $pairs[ $index + 1 ] ?? $index ) + 1 ][0] ?? null ) !== '(' ) {
                $construct = 'dynamic class constant fetch (PHP 8.3)';
            } else {
                $construct = 'not a PHP 8.0 constant expression';
            }
            self::add( $tokens[ $index ][2], $construct );
            return;
        }
    }

    /**
     * PHP 8.0 的常數運算式接受的 token：( 不能是呼叫，:: 後面只能是名稱（Foo::BAR；TOKEN_PARSE 把 Foo::class 的 class 也標成 T_STRING）。
     */
    private static function constantToken( $id, $previous, $next ): bool {
        if ( $id === '(' ) {
            return ! in_array( $previous, [ T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_STATIC, T_VARIABLE,
                T_CONSTANT_ENCAPSED_STRING, ')', ']', '}' ], true );
        }
        if ( $id === T_DOUBLE_COLON ) {
            return $next === T_STRING;
        }
        return self::ampersand( $id ) || in_array( $id, [
            T_LNUMBER, T_DNUMBER, T_CONSTANT_ENCAPSED_STRING, T_START_HEREDOC, T_ENCAPSED_AND_WHITESPACE, T_END_HEREDOC,
            T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_ARRAY,
            T_LINE, T_FILE, T_DIR, T_FUNC_C, T_CLASS_C, T_METHOD_C, T_NS_C, T_TRAIT_C,
            '[', ']', ')', ',', T_DOUBLE_ARROW, T_ELLIPSIS, '?', ':', T_COALESCE,
            '+', '-', '*', '/', '%', T_POW, '.', T_SL, T_SR, '|', '^', '~', '!', '<', '>',
            T_BOOLEAN_AND, T_BOOLEAN_OR, T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR,
            T_IS_EQUAL, T_IS_NOT_EQUAL, T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL, T_SPACESHIP,
        ], true );
    }

    /**
     * 一組 attribute（#[A, B( … )]）：每個參數清單是常數運算式。接在全域常數前面是 PHP 8.5（類別常數、類別、函式、參數的 attribute
     * 在 8.0 就能用）。
     */
    private static function attribute( array $tokens, array $pairs, int $attribute, bool $inClass ): void {
        foreach ( array_keys( self::attributeNames( $tokens, $pairs, $attribute ) ) as $name ) {
            if ( ( $tokens[ $name + 1 ][0] ?? null ) === '(' && isset( $pairs[ $name + 1 ] ) ) {
                self::expression( $tokens, $pairs, $name + 2, $pairs[ $name + 1 ], false );
            }
        }
        $after = $pairs[ $attribute ] + 1;
        while ( ( $tokens[ $after ][0] ?? null ) === T_ATTRIBUTE && isset( $pairs[ $after ] ) ) {
            $after = $pairs[ $after ] + 1;
        }
        if ( ( $tokens[ $after ][0] ?? null ) === T_CONST && ! $inClass ) {
            self::add( $tokens[ $after ][2], 'attribute on constant (PHP 8.5)' );
        }
    }

    /** attribute 群組（#[A, B( … )]）裡每個類別名稱的位置 => true：名稱後面的 ( 是建構子的參數，不是函式呼叫。 */
    private static function attributeNames( array $tokens, array $pairs, int $attribute ): array {
        $names = [];
        $close = $pairs[ $attribute ] ?? $attribute;
        $index = $attribute + 1;
        while ( $index < $close ) {
            $names[ $index ] = true;
            $index++;
            if ( ( $tokens[ $index ][0] ?? null ) === '(' ) {
                $index = self::skip( $pairs, $index );
            }
            if ( ( $tokens[ $index ][0] ?? null ) !== ',' ) {
                break;
            }
            $index++;
        }
        return $names;
    }

    /**
     * new 運算式（類別與建構子參數）之後的位置：new 類別名稱(…)、new static(…)、new (運算式)(…)、new $變數->屬性[…](…)、匿名類別。
     * 沒有建構子參數（new Foo、new $a->b）時回傳 null：PHP 8.4 不加括號的寫法一定要有參數的括號。
     */
    private static function afterNew( array $tokens, array $pairs, int $new ): ?int {
        $index = $new + 1;
        while ( ( $tokens[ $index ][0] ?? null ) === T_ATTRIBUTE && isset( $pairs[ $index ] ) ) {
            $index = $pairs[ $index ] + 1;
        }
        while ( in_array( $tokens[ $index ][0] ?? null, [ self::token( 'T_READONLY' ), T_FINAL, T_ABSTRACT ], true ) ) {
            $index++;
        }
        if ( ( $tokens[ $index ][0] ?? null ) === T_CLASS ) {
            // 匿名類別：class [(參數)] [extends …] [implements …] { 本體 }
            while ( isset( $tokens[ $index ] ) && $tokens[ $index ][0] !== '{' ) {
                $index = self::skip( $pairs, $index );
            }
            return isset( $pairs[ $index ] ) ? $pairs[ $index ] + 1 : null;
        }
        $id = $tokens[ $index ][0] ?? null;
        if ( in_array( $id, [ '(', T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_STATIC, T_VARIABLE ], true ) ) {
            $index = self::skip( $pairs, $index );
        } else {
            // $$a、${'a'}
            while ( ( $tokens[ $index ][0] ?? null ) === '$' ) {
                $index++;
            }
            if ( ! in_array( $tokens[ $index ][0] ?? null, [ T_VARIABLE, '{' ], true ) ) {
                return null;
            }
            $index = self::skip( $pairs, $index );
        }
        // 類別是變數時可以接 ->屬性、?->屬性、::$靜態屬性、[索引]；類別名稱後面可以接 ::$靜態屬性。
        while ( true ) {
            $id = $tokens[ $index ][0] ?? null;
            if ( $id === T_OBJECT_OPERATOR || $id === T_NULLSAFE_OBJECT_OPERATOR ) {
                $index = self::skip( $pairs, $index + 1 );
            } elseif ( $id === T_DOUBLE_COLON && ( $tokens[ $index + 1 ][0] ?? null ) === T_VARIABLE ) {
                $index += 2;
            } elseif ( $id === '[' ) {
                $index = self::skip( $pairs, $index );
            } else {
                break;
            }
        }
        return ( $tokens[ $index ][0] ?? null ) === '(' && isset( $pairs[ $index ] ) ? $pairs[ $index ] + 1 : null;
    }

    /**
     * use 匯入的函式：[ 小寫的別名 => [ 小寫的完整名稱, 行號 ] ]。use function A\b [as c], …;、use function A\{b, c as d};、
     * use A\{function b, C};。匯入類別或常數、閉包的 use ( … )、引入 trait 都沒有函式。
     */
    private static function functionImports( array $tokens, int $use ): array {
        $index = $use + 1;
        $functions = ( $tokens[ $index ][0] ?? null ) === T_FUNCTION;
        $index += $functions ? 1 : 0;
        $imports = [];
        $prefix = '';
        while ( true ) {
            $function = $functions;
            if ( $prefix !== '' && in_array( $tokens[ $index ][0] ?? null, [ T_FUNCTION, T_CONST ], true ) ) {
                // 群組裡個別標示的 function、const。
                $function = $tokens[ $index ][0] === T_FUNCTION;
                $index++;
            }
            if ( ! in_array( $tokens[ $index ][0] ?? null, [ T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ], true ) ) {
                return $imports;
            }
            $name = ltrim( $tokens[ $index ][1], '\\' );
            if ( $prefix === '' && ( $tokens[ $index + 1 ][0] ?? null ) === T_NS_SEPARATOR && ( $tokens[ $index + 2 ][0] ?? null ) === '{' ) {
                // 群組：A\{ … }
                $prefix = $name . '\\';
                $index += 3;
                continue;
            }
            $aliased = ( $tokens[ $index + 1 ][0] ?? null ) === T_AS;
            $alias = $aliased ? (string) ( $tokens[ $index + 2 ][1] ?? '' ) : substr( (string) strrchr( '\\' . $name, '\\' ), 1 );
            if ( $function ) {
                $imports[ strtolower( $alias ) ] = [ strtolower( $prefix . $name ), $tokens[ $index ][2] ];
            }
            $index += $aliased ? 3 : 1;
            if ( ( $tokens[ $index ][0] ?? null ) !== ',' ) {
                return $imports;
            }
            $index++;
        }
    }

    /**
     * 函式呼叫用到的全域函式（小寫）：\f、沒有命名空間時的 namespace\f、use function 匯入的 f，以及命名空間裡沒有宣告同名函式時
     * 退回全域的 f。呼叫的是命名空間裡的函式、或這個檔案宣告的函式（polyfill）時回傳 null。
     */
    private static function calledFunction( $id, string $text, string $namespace, array $imports, array $declared ): ?string {
        $name = strtolower( $text );
        if ( $id === T_NAME_FULLY_QUALIFIED ) {
            $name = substr( $name, 1 );
        } elseif ( $id === T_NAME_RELATIVE ) {
            $name = ltrim( $namespace . '\\' . substr( $name, strlen( 'namespace\\' ) ), '\\' );
        } elseif ( isset( $imports[ $name ] ) ) {
            $name = $imports[ $name ];
        } elseif ( isset( $declared[ ltrim( $namespace . '\\' . $name, '\\' ) ] ) ) {
            return null;
        }
        return str_contains( $name, '\\' ) || isset( $declared[ $name ] ) ? null : $name;
    }

    /** namespace 宣告的名稱（小寫）；namespace { … } 是全域，回傳空字串。 */
    private static function namespaceName( array $tokens, int $index ): string {
        $name = $tokens[ $index + 1 ] ?? null;
        return $name !== null && in_array( $name[0], [ T_STRING, T_NAME_QUALIFIED ], true ) ? strtolower( $name[1] ) : '';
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
