<?php
// 命令列（WP-CLI、系統排程執行 wp-cron.php）與儲存區：以 wp-content 擁有者以外的使用者（例如 root）執行時不建立儲存區，
// 否則網頁使用者之後再也用不了（擁有者檢查失敗），早期快取與本機快取都停擺。同一個使用者的命令列照常建立。
// Windows 沒有 posix 擴充，fileowner() 一律回傳 0：以 posix_geteuid() 替身（$GLOBALS['test_euid']）模擬不同使用者。

namespace {
    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
        }
    }

    // 宣告放在條件裡，PHP 不會提前登記，才能先確認真正的 posix 擴充沒有載入。
    if ( function_exists( 'posix_geteuid' ) ) {
        echo "Storage command-line checks skipped: the posix extension is loaded.\n";
        exit;
    } else {
        function posix_geteuid(): int {
            return $GLOBALS['test_euid'];
        }
    }

    function wp_normalize_path( string $path ): string {
        return str_replace( '\\', '/', $path );
    }

    function get_current_blog_id(): int {
        return 1;
    }

    function wp_salt( string $scope ): string {
        return 'storage-cli-fixture-' . $scope;
    }

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-storage-cli-test-' . bin2hex( random_bytes( 8 ) );
    define( 'ABSPATH', $root . '/public/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    define( 'YS_CACHE_STORAGE_ROOT', $root . '/storage' );
    $_SERVER['DOCUMENT_ROOT'] = '';
    if ( ! mkdir( WP_CONTENT_DIR, 0700, true ) || ! mkdir( YS_CACHE_STORAGE_ROOT, 0700 ) ) {
        throw new RuntimeException( 'Could not set up isolated fixture directories.' );
    }

    require dirname( __DIR__ ) . '/src/YSCacheStorage.php';
    $storage = YangSheep\Cache\YSCacheStorage::class;

    try {
        expect_same( false, $storage::commandLine(), 'A plain PHP script is not treated as WP-CLI' );
        define( 'WP_CLI', true );
        expect_same( true, $storage::commandLine(), 'WP-CLI is a command-line run' );

        // root（或部署帳號）的命令列：wp-content 的擁有者是 0（Windows 的 fileowner()），有效使用者是 4242。
        $GLOBALS['test_euid'] = 4242;
        expect_same( '', $storage::directory(), 'A command line run by another user does not create the store' );
        $created = glob( YS_CACHE_STORAGE_ROOT . DIRECTORY_SEPARATOR . 'ys-cache-*' ) ?: [];
        expect_same( [], $created, 'Nothing is left behind for the web user to trip over' );

        // 與 wp-content 擁有者相同的命令列照常建立，之後網頁使用者（同一個擁有者）也能用。
        $GLOBALS['test_euid'] = 0;
        $directory = $storage::directory();
        expect_same( true, $directory !== '' && is_dir( $directory ), 'A command line run by the site user creates the store' );
        // 已存在的儲存區：其他使用者的命令列照舊拿到空字串（擁有者檢查），不會改動它。
        $GLOBALS['test_euid'] = 4242;
        expect_same( '', $storage::directory(), 'Another user cannot use the existing store' );
        expect_same( true, is_dir( $directory ), 'The existing store stays in place' );

        echo "Storage command-line checks passed.\n";
    } finally {
        $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $files as $entry ) {
            $entry->isDir() && ! $entry->isLink() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
        }
        rmdir( $root );
    }
}
