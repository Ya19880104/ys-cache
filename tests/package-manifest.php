<?php
// 發佈用的 ZIP 只收 scripts/build.ps1 列出的檔案。清單漏列的類別檔不會讓打包失敗，外掛的自動載入找不到檔案也不報錯，
// 要等網站用到那個類別才會整頁錯誤（0.2.0-beta.6 開發中曾漏列 YSCachePreloadRules.php：儲存「不預載這些頁面」就出錯）。
// 這裡確認外掛執行時用到的檔案都在清單上、清單上的檔案都存在，程式碼提到的 YSCache 類別也都有對應的檔案。

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

$root = dirname( __DIR__ );

function expect_true( bool $condition, string $message ): void {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
}

/** build.ps1 某個 @( ... ) 陣列列出的路徑（與 build.ps1 的寫法相同：每行一個單引號字串，陣列以獨立一行的右括號結束）。 */
function manifest_list( string $source, string $name ): array {
    expect_true( preg_match( '/\$' . $name . '\s*=\s*@\((.*?)\n\)/s', $source, $match ) === 1, "build.ps1 沒有 \${$name}" );
    preg_match_all( "/'([^']+)'/", $match[1], $paths );
    return $paths[1];
}

/** 資料夾內所有檔案，相對於外掛根目錄、使用正斜線。 */
function files_under( string $root, string $directory ): array {
    $files = [];
    $iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $directory, FilesystemIterator::SKIP_DOTS ) );
    foreach ( $iterator as $file ) {
        if ( $file->isFile() ) {
            $files[] = $directory . '/' . str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root . '/' . $directory ) + 1 ) );
        }
    }
    sort( $files );
    return $files;
}

$source = (string) file_get_contents( $root . '/scripts/build.ps1' );
$listed = manifest_list( $source, 'mainFiles' );
expect_true( count( $listed ) === count( array_unique( $listed ) ), '清單有重複的檔案' );

foreach ( $listed as $path ) {
    expect_true( is_file( $root . '/' . $path ), "清單上的檔案不存在：$path" );
}

// 外掛執行時會用到的檔案：根目錄的 PHP、assets、src、templates，以及編譯後的翻譯檔（.po 不隨外掛發佈）。
$runtime = array_map( 'basename', glob( $root . '/*.php' ) ?: [] );
foreach ( [ 'assets', 'languages', 'src', 'templates' ] as $directory ) {
    foreach ( files_under( $root, $directory ) as $path ) {
        if ( ! preg_match( '~\Alanguages/[^/]+\.po\z~', $path ) ) {
            $runtime[] = $path;
        }
    }
}
expect_true( in_array( 'src/YSCachePreloadRules.php', $runtime, true ), '找不到預載規則的類別檔，測試沒有掃到 src' );
$unlisted = array_values( array_diff( $runtime, $listed ) );
expect_true( $unlisted === [], '這些檔案沒有列在 build.ps1：' . implode( ', ', $unlisted ) );

// 程式碼提到的 YSCache 類別都要有對應的檔案（自動載入依命名空間找 src 底下同名的檔案）。
$classes = [];
foreach ( files_under( $root, 'src' ) as $path ) {
    $classes[ basename( $path, '.php' ) ] = $path;
}
$mentioned = [];
foreach ( array_merge( [ 'ys-cache.php' ], files_under( $root, 'src' ), files_under( $root, 'templates' ) ) as $path ) {
    preg_match_all( '/\bYSCache[A-Z][A-Za-z0-9_]*/', (string) file_get_contents( $root . '/' . $path ), $names );
    $mentioned = array_merge( $mentioned, $names[0] );
}
$mentioned = array_unique( $mentioned );
expect_true( in_array( 'YSCachePreloadRules', $mentioned, true ), '沒有找到程式碼提到的類別' );
$orphans = array_values( array_diff( $mentioned, array_keys( $classes ) ) );
expect_true( $orphans === [], '這些類別沒有對應的檔案：' . implode( ', ', $orphans ) );

echo 'package manifest: ' . count( $listed ) . " files listed, every runtime file included\n";
