<?php
/**
 * 每個檔案用到的 YS CACHE 類別都找得到：有命名空間的檔案沒有 use 就直接寫類別名稱時，PHP 會把它解析成同一個命名空間底下的類別
 * （例如 YangSheep\Cache\Admin 裡寫 YSCacheCatchUp:: 會找 YangSheep\Cache\Admin\YSCacheCatchUp），自動載入找不到檔案就是致命錯誤，
 * 而只有實際跑到那一行（例如開啟設定頁）才會發生。這裡用 PHP 的 tokenizer 掃過 src/、templates/ 與主程式，
 * 把每個 YSCache* 類別的參考照 PHP 的規則解析，再照 ys-cache.php 的自動載入規則找檔案。
 */

$root = dirname( __DIR__ );
$prefix = 'YangSheep\\Cache\\';

$files = [ $root . '/ys-cache.php' ];
foreach ( [ 'src', 'templates' ] as $folder ) {
    $iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $folder, FilesystemIterator::SKIP_DOTS ) );
    foreach ( $iterator as $file ) {
        if ( $file->isFile() && $file->getExtension() === 'php' ) {
            $files[] = $file->getPathname();
        }
    }
}
sort( $files );

/** 類別照自動載入規則（YangSheep\Cache\X → src/X.php）找得到檔案，或就定義在同一個檔案裡。 */
$resolvable = static function ( string $class, array $defined ) use ( $root, $prefix ): bool {
    $class = ltrim( $class, '\\' );
    if ( in_array( strtolower( $class ), $defined, true ) ) {
        return true;
    }
    if ( strpos( $class, $prefix ) !== 0 ) {
        return false;
    }
    return is_file( $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php' );
};

$problems = [];
$checked = 0;
foreach ( $files as $path ) {
    $tokens = token_get_all( (string) file_get_contents( $path ) );
    // 去掉空白與註解，只留有意義的 token。
    $tokens = array_values( array_filter( $tokens, static fn ( $token ): bool => ! is_array( $token ) || ! in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) );
    $namespace = '';
    $imports = [];
    $defined = [];
    $depth = 0;
    $references = [];
    foreach ( $tokens as $i => $token ) {
        if ( $token === '{' || ( is_array( $token ) && in_array( $token[0], [ T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ], true ) ) ) {
            $depth++;
            continue;
        }
        if ( $token === '}' ) {
            $depth--;
            continue;
        }
        if ( ! is_array( $token ) ) {
            continue;
        }
        $next = $tokens[ $i + 1 ] ?? null;
        $previous = $tokens[ $i - 1 ] ?? null;
        if ( $token[0] === T_NAMESPACE && is_array( $next ) && in_array( $next[0], [ T_NAME_QUALIFIED, T_STRING ], true ) ) {
            $namespace = $next[1];
            $imports = [];
            continue;
        }
        // 最外層的 use 才是匯入（類別裡的 use 是 trait，函式後面的 use ( 是閉包）。
        if ( $token[0] === T_USE && $depth === 0 && is_array( $next ) && in_array( $next[0], [ T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING ], true ) ) {
            $name = ltrim( $next[1], '\\' );
            $after = $tokens[ $i + 2 ] ?? null;
            $alias = is_array( $after ) && $after[0] === T_AS && is_array( $tokens[ $i + 3 ] ?? null ) ? $tokens[ $i + 3 ][1] : substr( (string) strrchr( '\\' . $name, '\\' ), 1 );
            $imports[ strtolower( $alias ) ] = $name;
            continue;
        }
        if ( in_array( $token[0], [ T_CLASS, T_INTERFACE, T_TRAIT ], true ) && is_array( $next ) && $next[0] === T_STRING
            && ! ( is_array( $previous ) && $previous[0] === T_DOUBLE_COLON ) ) {
            $defined[] = strtolower( ( $namespace !== '' ? $namespace . '\\' : '' ) . $next[1] );
            continue;
        }
        // 只看 YS CACHE 自己的類別名稱：X::、new X、instanceof X、catch ( X。
        if ( ! in_array( $token[0], [ T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ], true ) || strpos( (string) substr( (string) strrchr( '\\' . $token[1], '\\' ), 1 ), 'YSCache' ) !== 0 ) {
            continue;
        }
        $used = $next === [ T_DOUBLE_COLON, '::' ] || ( is_array( $next ) && $next[0] === T_DOUBLE_COLON )
            || ( is_array( $previous ) && in_array( $previous[0], [ T_NEW, T_INSTANCEOF ], true ) );
        if ( ! $used ) {
            continue;
        }
        $name = $token[1];
        if ( $token[0] === T_NAME_FULLY_QUALIFIED ) {
            $class = ltrim( $name, '\\' );
        } elseif ( $token[0] === T_NAME_QUALIFIED ) {
            // 相對名稱：第一段是匯入的別名就用匯入的，否則接在目前的命名空間後面。
            $first = strtolower( strstr( $name, '\\', true ) );
            $class = isset( $imports[ $first ] ) ? $imports[ $first ] . strstr( $name, '\\' ) : ( $namespace !== '' ? $namespace . '\\' : '' ) . $name;
        } else {
            $class = $imports[ strtolower( $name ) ] ?? ( ( $namespace !== '' ? $namespace . '\\' : '' ) . $name );
        }
        $references[] = [ $class, $token[2] ];
    }
    foreach ( $references as [ $class, $line ] ) {
        $checked++;
        if ( ! $resolvable( $class, $defined ) ) {
            $problems[] = substr( $path, strlen( $root ) + 1 ) . ':' . $line . ' uses ' . $class . ', which the autoloader cannot find';
        }
    }
}

if ( $checked < 100 ) {
    throw new RuntimeException( 'Expected to check many class references, checked ' . $checked );
}
if ( $problems ) {
    throw new RuntimeException( "Unresolvable class references:\n" . implode( "\n", $problems ) );
}

echo 'Class reference checks passed (' . $checked . " references).\n";
