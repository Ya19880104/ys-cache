<?php
// 命令列（WP-CLI、系統排程執行 wp-cron.php、任何以 PHP 命令列載入 WordPress 的腳本）與儲存區：不是網頁使用者時不建立儲存區，
// 否則網頁使用者之後再也用不了（擁有者檢查失敗），早期快取與本機快取都停擺。網頁使用者由網頁請求記下；還沒有紀錄時以
// wp-content 的擁有者推斷。同一個使用者的命令列照常建立。
// Windows 沒有 posix 擴充，fileowner() 一律回傳 0：以 posix_geteuid() 替身（$GLOBALS['test_euid']）模擬不同使用者。

namespace YangSheep\Cache {
    /** 檔案系統不讓改修改時間時的替身。 */
    function touch( string $file, ?int $time = null ): bool {
        return empty( $GLOBALS['test_touch_fails'] ) && \touch( $file, $time ?? time() );
    }
}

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

    function delete_option( string $name ): bool {
        unset( $GLOBALS['options'][ $name ] );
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
    // 每個原因各存一個選項（ys_cache_cli_mismatch_<原因>），同時執行的命令列寫入不同原因時不會互相覆蓋。
    $option = static fn ( string $cause ): string => $storage::COMMAND_LINE_MISMATCH_OPTION . '_' . $cause;
    $causes = static fn (): array => array_values( array_filter( [ 'user', 'root', 'location', 'https' ],
        static fn ( string $cause ): bool => isset( $GLOBALS['options'][ $option( $cause ) ] ) ) );
    $setNotes = static function ( array $notes ) use ( $option ): void {
        foreach ( [ 'user', 'root', 'location', 'https' ] as $cause ) {
            unset( $GLOBALS['options'][ $option( $cause ) ] );
        }
        foreach ( $notes as $cause => $note ) {
            $GLOBALS['options'][ $option( $cause ) ] = $note;
        }
    };
    $here = [ 'node' => php_uname( 'n' ), 'base' => YS_CACHE_STORAGE_ROOT ];

    try {
        expect_same( true, $storage::commandLine(), 'A plain PHP script that loads WordPress is a command-line run, also without WP-CLI or DOING_CRON' );
        $sapi->setValue( null, 'fpm-fcgi' );
        expect_same( false, $storage::commandLine(), 'A web request is not a command-line run' );
        $sapi->setValue( null, null );

        // 還沒有網頁請求記下環境：wp-content 的擁有者（Windows 的 fileowner() 是 0）代表網頁使用者，root 或部署帳號 4242 不建立；
        // 也無從確認看到的是網頁的暫存目錄，看不到儲存區不代表它不存在（清除照舊卸下 drop-in）。
        $GLOBALS['test_euid'] = 4242;
        expect_same( [ '', [], false ], [ $storage::directory(), $stores(), $storage::missing() ],
            'A command line run by another user does not create the store and cannot tell whether it is missing' );
        // 設定頁據此提示：命令列存取不到網頁的儲存區時，在這個原因底下記下時間與它的環境（每個程序檢查一次）。
        $note = $GLOBALS['options'][ $option( 'user' ) ] ?? [];
        expect_same( [ true, 4242 ], [ ( $note['time'] ?? 0 ) >= time() - 5, $note['user'] ?? null ],
            'Note that a command line run by another user cannot use the store' );
        $checked = new ReflectionProperty( $storage, 'mismatchChecked' );
        if ( PHP_VERSION_ID < 80100 ) {
            $checked->setAccessible( true );
        }

        // 網頁請求記下自己的使用者與儲存根目錄（值改變時才寫入），並照常建立儲存區。
        $GLOBALS['writes'] = [];
        $sapi->setValue( null, 'fpm-fcgi' );
        $GLOBALS['test_euid'] = 0;
        $directory = $storage::directory();
        $record = $GLOBALS['options'][ $storage::WEB_OPTION ] ?? [];
        expect_same( [ true, 0, true, false ], [ $directory !== '' && is_dir( $directory ), $record['user'] ?? null, ( $record['root'] ?? '' ) !== '', $storage::missing() ],
            'A web request creates the store and records its user and storage root' );
        $storage::directory();
        expect_same( [ $storage::WEB_OPTION ], $GLOBALS['writes'] ?? [], 'The record is written only when it changes' );

        // 頁面裡的 nonce 較早失效：檔案的修改時間往前調，read() 提早視為過期。調不動時不寫入，否則會多存。
        $key = hash( 'sha256', 'page' );
        $storage::write( $directory, $key, '<html>page</html>', 100 );
        expect_same( [ null, '<html>page</html>' ], [ $storage::read( $directory, $key, 99 ), $storage::read( $directory, $key, 160 ) ], 'A page stored 100 seconds shorter expires earlier' );
        $GLOBALS['test_touch_fails'] = true;
        $late = hash( 'sha256', 'late' );
        $storage::write( $directory, $late, '<html>late</html>', 100 );
        $storage::write( $directory, $key, '<html>newer</html>' );
        $GLOBALS['test_touch_fails'] = false;
        expect_same( [ null, '<html>newer</html>' ], [ $storage::read( $directory, $late, 3600 ), $storage::read( $directory, $key, 3600 ) ],
            'A page that must expire earlier is not stored when its time cannot be set' );
        foreach ( [ $key, $late ] as $name ) {
            $bucket = $directory . DIRECTORY_SEPARATOR . $name[0];
            $files = is_dir( $bucket ) ? array_values( array_diff( scandir( $bucket ), [ '.', '..' ] ) ) : [];
            expect_same( $name === $key ? [ '.lock', $key . '.html' ] : [ '.lock' ], $files, 'No temporary files are left' );
            array_map( static fn ( string $file ): bool => unlink( $bucket . DIRECTORY_SEPARATOR . $file ), $files );
            rmdir( $bucket );
        }
        $sapi->setValue( null, null );

        // 已存在的儲存區：其他使用者的命令列照舊拿到空字串（擁有者檢查），不會改動它。
        $GLOBALS['test_euid'] = 4242;
        expect_same( [ '', true ], [ $storage::directory(), is_dir( $directory ) ], 'Another user cannot use the existing store, which stays in place' );

        // 看到的是網頁的暫存目錄、儲存區不在（例如重開機清空 /tmp 之後）：清除沒有東西要清。
        $wipe();
        expect_same( true, $storage::missing(), 'A command line that sees the web server storage root can tell the store is missing' );

        // 有紀錄之後以紀錄為準：檔案屬部署帳號（wp-content 擁有者 0）、網頁以 33 執行時，部署帳號的排程不建立儲存區。
        $GLOBALS['options'][ $storage::WEB_OPTION ]['user'] = 33;
        $GLOBALS['test_euid'] = 0;
        expect_same( [ '', [] ], [ $storage::directory(), $stores() ], 'The owner of wp-content does not create the store when the web server runs as another user' );
        $GLOBALS['test_euid'] = 33;
        $storage::directory();
        expect_same( 1, count( $stores() ), 'A command line run as the recorded web user creates the store' );
        // 能存取時只刪掉同一個環境留下的提示：另一個命令列（使用者 4242）留下的保留，直到它自己能存取或三天後不再顯示。
        // （Windows 的擁有者檢查會失敗，以 0 這個與 fileowner() 相同的使用者模擬能存取的命令列。）
        $GLOBALS['options'][ $storage::WEB_OPTION ]['user'] = 0;
        $GLOBALS['test_euid'] = 0;
        $checked->setValue( null, false );
        $other = $GLOBALS['options'][ $option( 'user' ) ] ?? null;
        expect_same( [ true, $other ], [ $storage::directory() !== '', $GLOBALS['options'][ $option( 'user' ) ] ?? null ],
            'Keep the note another command line left' );
        $webRoot = $GLOBALS['options'][ $storage::WEB_OPTION ]['root'];
        $setNotes( [ 'location' => [ 'time' => time() - 60, 'user' => 0, 'root' => $webRoot ] + $here, 'user' => $other ] );
        $checked->setValue( null, false );
        expect_same( [ true, [ 'user' ] ], [ $storage::directory() !== '', $causes() ],
            'Forget only the note the same command line left once it can reach the store' );
        // 另一台主機唯讀掛載同一個資料夾（儲存根目錄識別與網頁相同，只有不能寫）：網頁主機上正常的命令列不刪它的提醒。
        $setNotes( [ 'location' => [ 'time' => time() - 60, 'user' => 0, 'root' => $webRoot, 'node' => 'read-only-mount' ] + $here ] );
        $checked->setValue( null, false );
        expect_same( [ true, [ 'location' ] ], [ $storage::directory() !== '', $causes() ],
            'Keep the note of a read-only mount on another host with the same storage root' );
        // 儲存根目錄原本不存在（location 記下的識別是空的，與補上之後一定不同）：同一個使用者之後能用，代表資料夾已補上。
        $setNotes( [ 'location' => [ 'time' => time() - 60, 'user' => 0, 'root' => '' ] + $here, 'user' => $other ] );
        $checked->setValue( null, false );
        expect_same( [ true, [ 'user' ] ], [ $storage::directory() !== '', $causes() ],
            'Forget a missing storage root note once the same command line can reach the store' );
        // 同一個使用者、但在另一台主機（獨立的 WP-CLI 容器）或另一個儲存根目錄寫法（另一個 TMPDIR）的命令列仍在失敗：不刪它的提醒。
        foreach ( [ [ 'node' => 'wp-cli-container' ] + $here, [ 'base' => '/elsewhere' ] + $here ] as $elsewhere ) {
            $setNotes( [ 'location' => [ 'time' => time() - 60, 'user' => 0, 'root' => '' ] + $elsewhere ] );
            $checked->setValue( null, false );
            expect_same( [ true, [ 'location' ] ], [ $storage::directory() !== '', $causes() ], 'Keep the note of another failing command line of the same user' );
        }
        $setNotes( [] );
        // 只存時間或只存一筆的舊格式（只有測試版寫過）：無從判斷是否仍成立，不顯示。
        $sapi->setValue( null, 'fpm-fcgi' );
        foreach ( [ (string) ( time() - 60 ), [ 'time' => time() - 60, 'reason' => 'root', 'user' => 0, 'root' => 'another:root' ],
            [ 'root' => [ 'time' => time() - 60, 'user' => 0, 'root' => 'another:root' ] ] ] as $old ) {
            $GLOBALS['options'][ $storage::COMMAND_LINE_MISMATCH_OPTION ] = $old;
            expect_same( [ [], false ], [ $storage::commandLineNotes(), isset( $GLOBALS['options'][ $storage::COMMAND_LINE_MISMATCH_OPTION ] ) ], 'Ignore and remove a note in an old format' );
        }
        // 設定頁（網頁請求）：命令列記下的使用者或暫存目錄已經與網頁相同時不顯示（例如重開機後網頁請求還沒記下新的暫存目錄）。
        $setNotes( [ 'root' => [ 'time' => time() - 60, 'user' => 0, 'root' => $webRoot ] ] );
        expect_same( [], $storage::commandLineNotes(), 'Hide a temporary directory note when the web server sees the same one' );
        // 記下之後網頁換了儲存根目錄（例如照提示定義了 YS_CACHE_STORAGE_ROOT）：那是換之前的狀況，不顯示。
        $setNotes( [ 'root' => [ 'time' => time() - 60, 'user' => 0, 'root' => 'another:root', 'web' => 'old:root' ] ] );
        expect_same( [], $storage::commandLineNotes(), 'Hide a temporary directory note recorded against another web storage root' );
        $GLOBALS['options'][ $option( 'root' ) ]['web'] = $webRoot;
        expect_same( [ 'root' ], array_keys( $storage::commandLineNotes() ), 'Show a temporary directory note recorded against the current web storage root' );
        // 網頁觸發的 WP-Cron 能預載時只刪掉 10 分鐘以上沒有再記下的 https 提示（仍在失敗的命令列每 5 分鐘更新一次時間）。
        $setNotes( [ 'https' => [ 'time' => time() - 120, 'user' => 0, 'root' => $webRoot ] ] );
        $storage::forgetCommandLine( 'https', 600 );
        expect_same( [ 'https' ], $causes(), 'Keep an https note recorded within ten minutes' );
        $GLOBALS['options'][ $option( 'https' ) ]['time'] = time() - 700;
        $storage::forgetCommandLine( 'https', 600 );
        expect_same( [], $causes(), 'Forget an https note not recorded for ten minutes' );
        // 網頁請求觸發的 WP-Cron 沒有 HTTPS（網站位址是 http，主機排程以 http:// 呼叫 wp-cron.php）：同樣記在 https 底下，
        // 最多每 5 分鐘更新一次時間，設定頁照常顯示；命令列不經這裡記下（由 noteCommandLine() 記）。
        $storage::noteHttpCron();
        expect_same( [ [ 'https' ], true ], [ $causes(), ( $GLOBALS['options'][ $option( 'https' ) ]['time'] ?? 0 ) >= time() - 5 ],
            'A web-triggered WP-Cron without HTTPS records the https note' );
        $stamp = time() - 120;
        $GLOBALS['options'][ $option( 'https' ) ]['time'] = $stamp;
        $storage::noteHttpCron();
        expect_same( $stamp, $GLOBALS['options'][ $option( 'https' ) ]['time'], 'Refresh the web note at most every five minutes' );
        $GLOBALS['options'][ $option( 'https' ) ]['time'] = time() - 400;
        $storage::noteHttpCron();
        expect_same( [ true, [ 'https' ] ], [ $GLOBALS['options'][ $option( 'https' ) ]['time'] >= time() - 5, array_keys( $storage::commandLineNotes() ) ],
            'Refresh a web note older than five minutes and show it on the settings page' );
        $setNotes( [] );
        $sapi->setValue( null, null );
        $storage::noteHttpCron();
        $sapi->setValue( null, 'fpm-fcgi' );
        expect_same( [], $causes(), 'A command line does not record through the web entry point' );
        $setNotes( [ 'root' => [ 'time' => time() - 3 * 86400 - 60, 'user' => 0, 'root' => 'another:root' ],
            'https' => [ 'time' => time() - 30, 'user' => 0, 'root' => $webRoot ], 'user' => [ 'time' => time() - 90, 'user' => 4242, 'root' => $webRoot ] ] );
        expect_same( [ 'https', 'user' ], array_keys( $storage::commandLineNotes() ), 'Show every recent cause, newest first, without the three-day-old one' );
        $storage::forgetCommandLine( 'https' );
        expect_same( [ 'user', 'root' ], $causes(), 'Forget only the https note' );
        $sapi->setValue( null, null );
        $GLOBALS['options'][ $storage::WEB_OPTION ]['user'] = 33;

        // 命令列看到另一個暫存目錄（systemd 的 PrivateTmp、獨立的 WP-CLI 容器、不同的 TMPDIR）：同一個路徑的儲存區不是網頁那一份，
        // 不使用也不建立；看不到儲存區也不代表網頁的不存在。
        $GLOBALS['options'][ $storage::WEB_OPTION ]['root'] = 'another:root';
        expect_same( [ '', false ], [ $storage::directory(), $storage::missing() ], 'A command line in another temporary directory leaves that store alone' );
        $wipe();
        expect_same( [ '', [], false ], [ $storage::directory(), $stores(), $storage::missing() ],
            'It neither creates a store there nor trusts that the web store is missing' );

        // 以命令列啟用外掛時，快取該不該交給下一個網頁請求開始（YSCache::activate()）：命令列用不了儲存區、網頁多半用得了的時候。
        $left = static function ( array $record, int $user, ?string $as = null ) use ( $storage, $sapi, $wipe ): bool {
            $before = $GLOBALS['options'][ $storage::WEB_OPTION ];
            $GLOBALS['options'][ $storage::WEB_OPTION ] = $record;
            $GLOBALS['test_euid'] = $user;
            $sapi->setValue( null, $as );
            $result = $storage::leftToWeb();
            $sapi->setValue( null, null );
            $GLOBALS['test_euid'] = 0;
            $GLOBALS['options'][ $storage::WEB_OPTION ] = $before;
            $wipe();
            return $result;
        };
        $stat = stat( YS_CACHE_STORAGE_ROOT );
        $same = $stat['dev'] . ':' . $stat['ino'];
        expect_same( [ true, false, true, true, false ], [
            $left( [ 'user' => 0, 'root' => '1:1' ], 0 ),
            $left( [ 'user' => 0, 'root' => $same ], 0 ),
            $left( [ 'user' => 0, 'root' => $same ], 4242 ),
            $left( [], 4242 ),
            $left( [], 0 ),
        ], 'Leave the start to a web request: another storage root, the same root, another user, another user before any web request, the first install by the same user' );
        expect_same( false, $left( [ 'user' => 0, 'root' => '1:1' ], 0, 'fpm-fcgi' ), 'A web request never leaves it to another one' );

        // 命令列連儲存根目錄都用不了（例如 YS_CACHE_STORAGE_ROOT 不存在），網頁記下過可用的儲存區：記下原因 location。
        $wipe();
        rmdir( YS_CACHE_STORAGE_ROOT );
        $setNotes( [] );
        $checked->setValue( null, false );
        expect_same( [ '', [ 'location' ] ], [ $storage::directory(), $causes() ],
            'Note a storage root that the command line cannot use' );
        expect_same( true, $storage::leftToWeb(), 'The web used a store before: leave the start to it' );
        $sapi->setValue( null, 'fpm-fcgi' );
        expect_same( false, $storage::leftToWeb(), 'A web request that cannot use the store has nobody to leave it to' );
        $sapi->setValue( null, null );
        // https 由預載另外記下（不受每個程序一次的限制），不會蓋掉其他原因的紀錄。
        $GLOBALS['writes'] = [];
        $storage::noteCommandLine( false, 'https' );
        expect_same( [ [ 'location', 'https' ], [ $option( 'https' ) ] ], [ $causes(), $GLOBALS['writes'] ],
            'Write only the https option and keep the other causes when noting https' );
        expect_same( [ 'another:root', $here['node'], $here['base'] ], [ $GLOBALS['options'][ $option( 'https' ) ]['web'] ?? null,
            $GLOBALS['options'][ $option( 'https' ) ]['node'] ?? null, $GLOBALS['options'][ $option( 'https' ) ]['base'] ?? null ],
            'Record the web storage root, host name and storage root setting with the note' );
        // 同一個環境、同一個原因最多每 5 分鐘更新一次時間（設定頁的「最近一次」最多晚 5 分鐘）。
        $recent = time() - 200;
        $GLOBALS['options'][ $option( 'https' ) ]['time'] = $recent;
        $storage::noteCommandLine( false, 'https' );
        expect_same( $recent, $GLOBALS['options'][ $option( 'https' ) ]['time'], 'Keep the time of a note refreshed within five minutes' );
        $GLOBALS['options'][ $option( 'https' ) ]['time'] = time() - 400;
        $storage::noteCommandLine( false, 'https' );
        expect_same( true, $GLOBALS['options'][ $option( 'https' ) ]['time'] >= time() - 5, 'Refresh the time after five minutes' );
        $GLOBALS['options'][ $option( 'https' ) ]['time'] = $recent;
        $GLOBALS['options'][ $storage::WEB_OPTION ]['root'] = 'new:root';
        $storage::noteCommandLine( false, 'https' );
        expect_same( [ true, 'new:root' ], [ $GLOBALS['options'][ $option( 'https' ) ]['time'] >= time() - 5,
            $GLOBALS['options'][ $option( 'https' ) ]['web'] ], 'Refresh a note at once when the web storage root changed' );
        $GLOBALS['options'][ $storage::WEB_OPTION ]['root'] = 'another:root';
        mkdir( YS_CACHE_STORAGE_ROOT, 0700 );

        // WP-CLI 一律是命令列。
        define( 'WP_CLI', true );
        $sapi->setValue( null, 'fpm-fcgi' );
        expect_same( true, $storage::commandLine(), 'WP-CLI is a command-line run' );
        $sapi->setValue( null, null );

        // 相對路徑的 YS_CACHE_STORAGE_ROOT 不依工作目錄解析（wp-admin 的請求在 wp-admin 執行）：依序以 DOCUMENT_ROOT、
        // WordPress 目錄與它的上一層為基準，取第一個能用的位置。常數只能定義一次，每個情境另開一個程序檢查。
        $probe = $root . '/relative-probe.php';
        file_put_contents( $probe, '<?php [ , $abspath, $constant, $document, $cwd, $source ] = $argv;'
            . ' define( "ABSPATH", $abspath ); define( "WP_CONTENT_DIR", $abspath . "wp-content" ); define( "YS_CACHE_STORAGE_ROOT", $constant );'
            . ' function wp_salt( $scope ) { return "probe"; } function get_current_blog_id() { return 1; }'
            . ' function wp_normalize_path( $path ) { return str_replace( "\\\\", "/", $path ); }'
            . ' if ( $document !== "-" ) { $_SERVER["DOCUMENT_ROOT"] = $document; } require $source; chdir( $cwd );'
            . ' if ( isset( $argv[6] ) ) { function get_option( $name, $default = false ) { return [ "user" => null, "root" => $GLOBALS["argv"][6] ]; } }'
            . ' echo realpath( ( new ReflectionMethod( YangSheep\Cache\YSCacheStorage::class, "storageBase" ) )->invoke( null ) );' );
        $resolve = static fn ( string $abspath, string $constant, string $document, string $cwd, string ...$record ): string => (string) shell_exec( implode( ' ', array_map( 'escapeshellarg',
            [ PHP_BINARY, $probe, $abspath, $constant, $document, $cwd, dirname( __DIR__ ) . '/src/YSCacheStorage.php', ...$record ] ) ) );
        expect_same( realpath( YS_CACHE_STORAGE_ROOT ), $resolve( $root . '/public/', '../storage', '-', $root . '/public/wp-content' ),
            'Resolve a relative storage root from the WordPress directory, not the working directory' );
        // WordPress 放在子目錄、index.php 在上一層（文件根目錄 site/，WordPress 在 site/wp/），常數以文件根目錄為基準寫成 ../store：
        // 前台、wp-admin 與命令列都解析到同一個文件根目錄外的資料夾。
        mkdir( $root . '/site/wp/wp-admin', 0700, true );
        mkdir( $root . '/store', 0700 );
        $subdirectory = realpath( $root . '/store' );
        expect_same( $subdirectory, $resolve( $root . '/site/wp/', '../store', $root . '/site', $root . '/site' ), 'A subdirectory install resolves from the document root on the front end' );
        expect_same( $subdirectory, $resolve( $root . '/site/wp/', '../store', $root . '/site', $root . '/site/wp/wp-admin' ), 'wp-admin resolves to the same folder' );
        expect_same( $subdirectory, $resolve( $root . '/site/wp/', '../store', '-', $root ), 'The command line finds the same folder without a document root' );
        // 前一個候選（site/store）也能用時，命令列選網頁記下的那一個，兩邊才會用同一份儲存區；紀錄對不上任何候選時選第一個能用的。
        mkdir( $root . '/site/store', 0700 );
        $web = stat( $subdirectory );
        expect_same( [ $subdirectory, realpath( $root . '/site/store' ) ], [
            $resolve( $root . '/site/wp/', '../store', '-', $root, $web['dev'] . ':' . $web['ino'] ),
            $resolve( $root . '/site/wp/', '../store', '-', $root, 'another:root' ),
        ], 'The command line prefers the folder that the web server recorded' );
        rmdir( $root . '/site/store' );

        // 資料夾還不存在時，命令列的 location 提示記下第一個候選（WordPress 目錄底下的 ../store）；補上之後同一個命令列解析到
        // 上一層的資料夾，仍是同一個命令列（使用者、主機名稱、常數寫法都相同），要刪掉自己留下的提示。另一台主機的提示保留。
        $notes = $root . '/note-probe.php';
        file_put_contents( $notes, '<?php [ , $abspath, $constant, $source, $node ] = $argv;'
            . ' define( "ABSPATH", $abspath ); define( "WP_CONTENT_DIR", $abspath . "wp-content" ); define( "YS_CACHE_STORAGE_ROOT", $constant );'
            . ' function wp_salt( $scope ) { return "probe"; } function get_current_blog_id() { return 1; }'
            . ' function wp_normalize_path( $path ) { return str_replace( "\\\\", "/", $path ); }'
            . ' $GLOBALS["options"] = []; function get_option( $name, $default = false ) { return $GLOBALS["options"][ $name ] ?? $default; }'
            . ' function update_option( $name, $value, $autoload = null ) { $GLOBALS["options"][ $name ] = $value; return true; }'
            . ' function delete_option( $name ) { unset( $GLOBALS["options"][ $name ] ); return true; }'
            . ' require $source; $storage = YangSheep\Cache\YSCacheStorage::class; $name = $storage::COMMAND_LINE_MISMATCH_OPTION . "_location";'
            . ' $GLOBALS["options"][ $name ] = [ "time" => time() - 60, "user" => null, "root" => "", "web" => "",'
            . ' "node" => $node === "-" ? php_uname( "n" ) : $node, "base" => rtrim( $abspath, "/\\\\" ) . "/" . $constant ];'
            . ' $storage::noteCommandLine( true ); echo isset( $GLOBALS["options"][ $name ] ) ? "kept" : "forgotten";' );
        $note = static fn ( string $abspath, string $constant, string $node ): string => (string) shell_exec( implode( ' ', array_map( 'escapeshellarg',
            [ PHP_BINARY, $notes, $abspath, $constant, dirname( __DIR__ ) . '/src/YSCacheStorage.php', $node ] ) ) );
        expect_same( 'forgotten', $note( $root . '/site/wp/', '../store', '-' ),
            'Forget a missing folder note recorded with the first candidate once the same command line uses another candidate' );
        mkdir( $root . '/flat', 0700 );
        mkdir( $root . '/flat-store', 0700 );
        expect_same( 'forgotten', $note( $root . '/flat/', 'flat-store', '-' ),
            'Also for a relative name that resolves above the WordPress directory of a standard install' );
        expect_same( 'kept', $note( $root . '/site/wp/', '../store', 'wp-cli-container' ),
            'Keep the note of a command line on another host' );

        echo "Storage command-line checks passed.\n";
    } finally {
        $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $files as $entry ) {
            $entry->isDir() && ! $entry->isLink() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
        }
        rmdir( $root );
    }
}
