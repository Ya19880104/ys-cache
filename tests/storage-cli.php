<?php
// 命令列（WP-CLI、系統排程執行 wp-cron.php、任何以 PHP 命令列載入 WordPress 的腳本）與儲存區：不是網頁使用者時不建立儲存區，
// 否則網頁使用者之後再也用不了（擁有者檢查失敗），早期快取與本機快取都停擺。網頁使用者由網頁請求記下；還沒有紀錄時以
// wp-content 的擁有者推斷。同一個使用者的命令列照常建立。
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

    function get_option( string $name, $default = false ) {
        return $GLOBALS['options'][ $name ] ?? $default;
    }

    function update_option( string $name, $value, $autoload = null ): bool {
        $GLOBALS['options'][ $name ] = $value;
        $GLOBALS['writes'][] = $name;
        return true;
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
    $sapi = new ReflectionProperty( $storage, 'sapi' );
    if ( PHP_VERSION_ID < 80100 ) {
        $sapi->setAccessible( true );
    }
    $stores = static fn (): array => glob( YS_CACHE_STORAGE_ROOT . DIRECTORY_SEPARATOR . 'ys-cache-*' ) ?: [];
    $wipe = static function () use ( $stores ): void {
        foreach ( $stores() as $store ) {
            rmdir( $store );
        }
    };

    try {
        expect_same( true, $storage::commandLine(), 'A plain PHP script that loads WordPress is a command-line run, also without WP-CLI or DOING_CRON' );
        $sapi->setValue( null, 'fpm-fcgi' );
        expect_same( false, $storage::commandLine(), 'A web request is not a command-line run' );
        $sapi->setValue( null, null );

        // 還沒有網頁請求記下使用者：wp-content 的擁有者（Windows 的 fileowner() 是 0）代表網頁使用者，root 或部署帳號 4242 不建立。
        $GLOBALS['test_euid'] = 4242;
        expect_same( true, $storage::missing(), 'Before anyone creates it, the store is missing: a purge has nothing to clear' );
        expect_same( '', $storage::directory(), 'A command line run by another user does not create the store' );
        expect_same( [ [], true ], [ $stores(), $storage::missing() ], 'Nothing is left behind for the web user to trip over' );

        // 網頁請求記下自己的使用者（值改變時才寫入），並照常建立儲存區。
        $sapi->setValue( null, 'fpm-fcgi' );
        $GLOBALS['test_euid'] = 0;
        $directory = $storage::directory();
        expect_same( [ true, '0', false ], [ $directory !== '' && is_dir( $directory ), (string) ( $GLOBALS['options'][ $storage::WEB_USER_OPTION ] ?? '' ), $storage::missing() ],
            'A web request creates the store and records its user' );
        $storage::directory();
        expect_same( [ $storage::WEB_USER_OPTION ], $GLOBALS['writes'] ?? [], 'The web user is written only when it changes' );
        $sapi->setValue( null, null );

        // 已存在的儲存區：其他使用者的命令列照舊拿到空字串（擁有者檢查），不會改動它。
        $GLOBALS['test_euid'] = 4242;
        expect_same( [ '', true ], [ $storage::directory(), is_dir( $directory ) ], 'Another user cannot use the existing store, which stays in place' );

        // 有紀錄之後以紀錄為準：檔案屬部署帳號（wp-content 擁有者 0）、網頁以 33 執行時，部署帳號的排程不建立儲存區。
        $wipe();
        $GLOBALS['options'][ $storage::WEB_USER_OPTION ] = 33;
        $GLOBALS['test_euid'] = 0;
        expect_same( [ '', [] ], [ $storage::directory(), $stores() ], 'The owner of wp-content does not create the store when the web server runs as another user' );
        $GLOBALS['test_euid'] = 33;
        $storage::directory();
        expect_same( 1, count( $stores() ), 'A command line run as the recorded web user creates the store' );

        // WP-CLI 一律是命令列。
        define( 'WP_CLI', true );
        $sapi->setValue( null, 'fpm-fcgi' );
        expect_same( true, $storage::commandLine(), 'WP-CLI is a command-line run' );
        $sapi->setValue( null, null );

        echo "Storage command-line checks passed.\n";
    } finally {
        $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $files as $entry ) {
            $entry->isDir() && ! $entry->isLink() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
        }
        rmdir( $root );
    }
}
