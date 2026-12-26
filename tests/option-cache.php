<?php
// 有物件快取（Redis）的網站：WordPress 的選項除了資料庫，還存在 Redis 與這個請求的記憶體裡，而且會留下舊的副本。
// - 兩個請求重疊時，get_option() 會替自動載入的選項另外存一份單獨的鍵；之後 delete_option() 只改整批的 alloptions，那一份還留著，
//   靠 notoptions（「沒有這個選項」的清單）擋住。Redis 滿了丟掉 notoptions，或有人刪掉它，舊值就又被讀到。
// - 讀到舊值時，update_option() 以為那一列還在，只做 UPDATE，影響 0 列，什麼都沒存。
// 這裡確認：
// - 網頁請求記下的儲存環境（ys_cache_web_store）存得進資料庫；命令列看到舊的紀錄時先向資料庫確認，不把網頁的儲存區當成別人的。
// - 寫接回紀錄時不刪 notoptions：那會讓其他外掛刪掉的選項又出現。
// - 重新讀取整批選項時資料庫沒有回應：這個請求原來讀到的要留著，之後別的外掛排工作時，整個網站的排程才不會只剩那一項。
// 選項函式的替身與 WordPress 7.1 的 option.php 相同（讀取順序、寫入哪一份、刪除哪一份）。

namespace {
    use YangSheep\Cache\YSCacheCatchUp;
    use YangSheep\Cache\YSCacheEarly;
    use YangSheep\Cache\YSCacheOptions;
    use YangSheep\Cache\YSCacheStorage;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
        }
    }

    if ( ! function_exists( 'posix_geteuid' ) ) {
        // Windows 的 fileowner() 一律是 0。
        function posix_geteuid(): int { return 0; }
    }
    function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
    function get_current_blog_id(): int { return 1; }
    function wp_salt( string $scope ): string { return 'option-cache-fixture-' . $scope; }
    function maybe_serialize( $value ) { return is_array( $value ) ? serialize( $value ) : (string) $value; }
    function maybe_unserialize( $value ) { return is_string( $value ) && str_starts_with( $value, 'a:' ) ? unserialize( $value ) : $value; }

    // 資料庫：選項名稱 => [ 值, 是否自動載入 ]。Redis：整站共用。memory：這個請求的記憶體。
    $GLOBALS['db'] = [ 'siteurl' => [ 'https://store.example.test', true ] ];
    $GLOBALS['redis'] = [];
    $GLOBALS['memory'] = [];
    $GLOBALS['dropped'] = [];
    $GLOBALS['written'] = [];
    $GLOBALS['external'] = true;
    // 資料庫先回應幾次，接下來幾次沒有回應。
    $GLOBALS['answered'] = 0;
    $GLOBALS['unanswered'] = 0;

    function database_answers(): bool {
        if ( $GLOBALS['answered'] > 0 ) {
            $GLOBALS['answered']--;
            return true;
        }
        return $GLOBALS['unanswered'] <= 0 || $GLOBALS['unanswered']-- <= 0;
    }
    function wp_using_ext_object_cache(): bool {
        // 'meanwhile'：這時另一個請求做的事，只做一次。
        [ $meanwhile, $GLOBALS['meanwhile'] ] = [ $GLOBALS['meanwhile'] ?? null, null ];
        $meanwhile && $meanwhile();
        return $GLOBALS['external'];
    }
    function wp_cache_get( $key, $group = '', $force = false ) {
        if ( ! $force && array_key_exists( $key, $GLOBALS['memory'] ) ) {
            return $GLOBALS['memory'][ $key ];
        }
        return array_key_exists( $key, $GLOBALS['redis'] ) ? $GLOBALS['memory'][ $key ] = $GLOBALS['redis'][ $key ] : false;
    }
    function wp_cache_set( $key, $value, $group = '' ): bool {
        $GLOBALS['memory'][ $key ] = $GLOBALS['redis'][ $key ] = $value;
        return true;
    }
    function wp_cache_add( $key, $value, $group = '' ): bool {
        return ! array_key_exists( $key, $GLOBALS['redis'] ) && wp_cache_set( $key, $value, $group );
    }
    function wp_cache_delete( $key, $group = '' ): bool {
        $GLOBALS['dropped'][] = $key;
        unset( $GLOBALS['memory'][ $key ], $GLOBALS['redis'][ $key ] );
        return true;
    }

    $GLOBALS['filters'] = [];
    function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): bool {
        $GLOBALS['filters'][ $hook ][] = $callback;
        return true;
    }
    function remove_filter( string $hook, callable $callback, int $priority = 10 ): bool {
        $GLOBALS['filters'][ $hook ] = array_filter( $GLOBALS['filters'][ $hook ], static fn ( callable $one ): bool => $one !== $callback );
        return true;
    }

    // 'error_page'：後台、REST 或 WP-Cron 的請求，值是 wp_die() 用的篩選器。連不上資料庫時，WordPress 送出錯誤頁就結束；錯誤頁自己也要讀選項。
    $GLOBALS['error_page'] = '';
    $GLOBALS['error_pages'] = 0;

    /** WordPress 送出錯誤頁。 */
    function error_page(): void {
        if ( ++$GLOBALS['error_pages'] > 3 ) {
            throw new RuntimeException( 'The error page of WordPress asks the database for the options, and shows another error page, and another' );
        }
        foreach ( $GLOBALS['filters'][ $GLOBALS['error_page'] ] ?? [] as $callback ) {
            $callback( '_default_wp_die_handler' );
        }
        get_option( 'siteurl' );
        throw new LogicException( 'WordPress has ended the request with its error page' );
    }

    function wp_load_alloptions( $force = false ): array {
        $all = wp_cache_get( 'alloptions', 'options', $force );
        if ( ! $all ) {
            $GLOBALS['asked'] = ( $GLOBALS['asked'] ?? 0 ) + 1;
            $answers = database_answers() || database_answers();
            if ( ! $answers && $GLOBALS['error_page'] !== '' ) {
                [ $meanwhile, $GLOBALS['meanwhile'] ] = [ $GLOBALS['meanwhile'] ?? null, null ];
                $meanwhile && $meanwhile();
                error_page();
            }
            $all = $answers
                ? array_map( static fn ( array $row ) => $row[0], array_filter( $GLOBALS['db'], static fn ( array $row ): bool => $row[1] ) ) : [];
            wp_cache_add( 'alloptions', $all, 'options' );
        }
        return $all;
    }
    function get_option( $name, $default = false ) {
        $all = wp_load_alloptions();
        if ( isset( $all[ $name ] ) ) {
            return maybe_unserialize( $all[ $name ] );
        }
        $missing = wp_cache_get( 'notoptions', 'options' );
        if ( ! is_array( $missing ) ) {
            $missing = [];
            wp_cache_set( 'notoptions', $missing, 'options' );
        }
        if ( isset( $missing[ $name ] ) ) {
            return $default;
        }
        $value = wp_cache_get( $name, 'options' );
        if ( $value === false ) {
            if ( ! database_answers() || ! isset( $GLOBALS['db'][ $name ] ) ) {
                $missing[ $name ] = true;
                wp_cache_set( 'notoptions', $missing, 'options' );
                return $default;
            }
            $value = $GLOBALS['db'][ $name ][0];
            wp_cache_add( $name, $value, 'options' );
        }
        return maybe_unserialize( $value );
    }
    /** 寫好資料庫之後更新快取：自動載入的寫進整批，其他的寫進單獨的鍵；再從「沒有這個選項」的清單移除。 */
    function option_stored( string $name, string $value, bool $autoload ): bool {
        $GLOBALS['written'][] = $name;
        if ( $autoload ) {
            $all = wp_load_alloptions( true );
            $all[ $name ] = $value;
            wp_cache_set( 'alloptions', $all, 'options' );
        } else {
            wp_cache_set( $name, $value, 'options' );
        }
        $missing = wp_cache_get( 'notoptions', 'options' );
        if ( is_array( $missing ) && isset( $missing[ $name ] ) ) {
            unset( $missing[ $name ] );
            wp_cache_set( 'notoptions', $missing, 'options' );
        }
        return true;
    }
    function add_option( $name, $value = '', $deprecated = '', $autoload = null ): bool {
        $missing = wp_cache_get( 'notoptions', 'options' );
        if ( ( ! is_array( $missing ) || ! isset( $missing[ $name ] ) ) && get_option( $name ) !== false ) {
            return false;
        }
        // INSERT … ON DUPLICATE KEY UPDATE：那一列已經在時改成新的值。
        $GLOBALS['db'][ $name ] = [ maybe_serialize( $value ), $autoload !== false ];
        return option_stored( $name, $GLOBALS['db'][ $name ][0], $autoload !== false );
    }
    function update_option( $name, $value, $autoload = null ): bool {
        $old = get_option( $name );
        if ( maybe_serialize( $value ) === maybe_serialize( $old ) ) {
            return false;
        }
        if ( $old === false ) {
            return add_option( $name, $value, '', $autoload );
        }
        // UPDATE：資料庫沒有這一列時影響 0 列，快取也不動。
        if ( ! isset( $GLOBALS['db'][ $name ] ) ) {
            return false;
        }
        $GLOBALS['db'][ $name ] = [ maybe_serialize( $value ), $autoload !== false ];
        unset( $GLOBALS['memory'][ $name ], $GLOBALS['redis'][ $name ] );
        return option_stored( $name, $GLOBALS['db'][ $name ][0], $autoload !== false );
    }
    function delete_option( $name ): bool {
        if ( ! isset( $GLOBALS['db'][ $name ] ) ) {
            return false;
        }
        $autoload = $GLOBALS['db'][ $name ][1];
        unset( $GLOBALS['db'][ $name ] );
        if ( $autoload ) {
            $all = wp_load_alloptions( true );
            unset( $all[ $name ] );
            wp_cache_set( 'alloptions', $all, 'options' );
        } else {
            unset( $GLOBALS['memory'][ $name ], $GLOBALS['redis'][ $name ] );
        }
        $missing = wp_cache_get( 'notoptions', 'options' );
        $missing = is_array( $missing ) ? $missing : [];
        $missing[ $name ] = true;
        wp_cache_set( 'notoptions', $missing, 'options' );
        return true;
    }

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-option-cache-test-' . bin2hex( random_bytes( 8 ) );
    define( 'ABSPATH', $root . '/public/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    define( 'YS_CACHE_STORAGE_ROOT', $root . '/storage' );
    $_SERVER['DOCUMENT_ROOT'] = '';
    if ( ! mkdir( WP_CONTENT_DIR, 0700, true ) || ! mkdir( YS_CACHE_STORAGE_ROOT, 0700 ) ) {
        throw new RuntimeException( 'Could not set up isolated fixture directories.' );
    }
    require dirname( __DIR__ ) . '/src/YSCacheStorage.php';
    require dirname( __DIR__ ) . '/src/YSCacheEarly.php';
    require dirname( __DIR__ ) . '/src/YSCacheOptions.php';
    require dirname( __DIR__ ) . '/src/YSCacheCatchUp.php';

    /** 一個新的請求或命令列程序：記憶體是空的，外掛的每個程序檢查一次的記號也都還沒設。 */
    $process = static function ( string $sapi, callable $work ) {
        $memory = $GLOBALS['memory'];
        $class = new ReflectionClass( YSCacheStorage::class );
        $before = [];
        foreach ( $class->getProperties( ReflectionProperty::IS_STATIC ) as $property ) {
            if ( PHP_VERSION_ID < 80100 ) {
                $property->setAccessible( true );
            }
            $before[ $property->getName() ] = $property->getValue();
            $property->setValue( null, $property->getDefaultValue() );
        }
        $class->getProperty( 'sapi' )->setValue( null, $sapi );
        $GLOBALS['memory'] = [];
        $GLOBALS['dropped'] = [];
        $GLOBALS['written'] = [];
        try {
            return $work();
        } finally {
            foreach ( $before as $name => $value ) {
                $class->getProperty( $name )->setValue( null, $value );
            }
            $GLOBALS['memory'] = $memory;
        }
    };
    $web = static fn ( callable $work ) => $process( 'fpm-fcgi', $work );
    $cli = static fn ( callable $work ) => $process( 'cli', $work );
    $record = static fn (): ?array => isset( $GLOBALS['db'][ YSCacheStorage::WEB_OPTION ] ) ? unserialize( $GLOBALS['db'][ YSCacheStorage::WEB_OPTION ][0] ) : null;
    $noted = static fn (): bool => isset( $GLOBALS['db'][ YSCacheStorage::COMMAND_LINE_MISMATCH_OPTION . '_root' ] );
    $old = serialize( [ 'user' => posix_geteuid(), 'root' => 'old:root' ] );
    /** 另一個外掛的選項：兩個請求重疊時多存了一份，之後它刪掉了自己的選項。 */
    $leave = static function () use ( $web ): void {
        $GLOBALS['db']['other_plugin'] = [ 'deleted value', true ];
        unset( $GLOBALS['redis']['alloptions'], $GLOBALS['redis']['notoptions'] );
        $web( static function (): void {
            $GLOBALS['memory']['alloptions'] = [ 'siteurl' => 'https://store.example.test' ];
            get_option( 'other_plugin' );
        } );
        $web( static fn () => delete_option( 'other_plugin' ) );
        expect_same( 'deleted value', $GLOBALS['redis']['other_plugin'] ?? null, 'Fixture: the option another plugin deleted leaves a copy behind' );
    };
    $gone = static fn (): bool => $web( static fn () => get_option( 'other_plugin', 'gone' ) ) === 'gone';

    try {
        // 先證明替身會留下舊副本：請求一載入整批選項之後，請求二寫下紀錄；請求一再讀，就另外存了一份單獨的鍵。
        $web( static function () use ( $web ): void {
            wp_load_alloptions();
            $web( [ YSCacheStorage::class, 'directory' ] );
            YSCacheStorage::directory();
        } );
        $right = $record();
        expect_same( [ true, true ], [ is_array( $right ), isset( $GLOBALS['redis'][ YSCacheStorage::WEB_OPTION ] ) ], 'Fixture: two overlapping requests leave a copy of its own' );
        $web( static fn () => delete_option( YSCacheStorage::WEB_OPTION ) );
        expect_same( [ null, true, 'gone' ], [ $record(), isset( $GLOBALS['redis'][ YSCacheStorage::WEB_OPTION ] ), $web( static fn () => get_option( YSCacheStorage::WEB_OPTION, 'gone' ) ) ],
            'Fixture: deleting the option leaves that copy behind, hidden by the list of missing options' );

        // 那一份是舊的儲存根目錄（資料夾重新建立過），Redis 又丟掉了「沒有這個選項」的清單。網頁請求仍要存得進資料庫，之後不必再寫。
        $GLOBALS['redis'][ YSCacheStorage::WEB_OPTION ] = $old;
        unset( $GLOBALS['redis']['notoptions'] );
        expect_same( 'old:root', $web( static fn () => get_option( YSCacheStorage::WEB_OPTION )['root'] ), 'Fixture: the old copy is read again' );
        $web( [ YSCacheStorage::class, 'directory' ] );
        expect_same( $right, $record(), 'A web request stores its record although an old copy is still in the object cache' );
        $web( static function (): void {
            YSCacheStorage::directory();
            expect_same( [ [], [] ], [ $GLOBALS['written'], $GLOBALS['dropped'] ], 'The next request finds it: it writes nothing and drops nothing from the object cache' );
        } );
        expect_same( [ true, false ], [ $cli( [ YSCacheStorage::class, 'directory' ] ) !== '', $noted() ], 'A command line of the same user uses the store of the web server' );

        // 兩個網頁後端輪流處理請求、使用者或儲存根目錄不同：紀錄每次都換，整批選項的副本要留著，別的外掛才不必每一頁都重讀全部的選項。
        $otherWeb = static fn () => $web( static function (): array {
            $GLOBALS['memory']['alloptions'] = $GLOBALS['redis']['alloptions'];
            update_option( YSCacheStorage::WEB_OPTION, [ 'user' => 0, 'root' => 'other:back-end' ], true );
            return $GLOBALS['dropped'];
        } );
        foreach ( [ 1, 2 ] as $round ) {
            $otherWeb();
            $dropped = $web( static function (): array {
                YSCacheStorage::directory();
                return $GLOBALS['dropped'];
            } );
            expect_same( [ $right, [] ], [ $record(), $dropped ], 'Two back ends in turn replace the record without dropping the options of the whole site, round ' . $round );
        }

        // 整批選項的副本是舊的（另一個請求同時把它手上的那一份寫回去），資料庫是對的：命令列先向資料庫確認，網頁請求也修得好。
        // 兩者都不能刪掉「沒有這個選項」的清單，否則其他外掛刪掉的選項會跟著復活。
        $leave();
        $GLOBALS['redis']['alloptions'][ YSCacheStorage::WEB_OPTION ] = $old;
        expect_same( [ true, false, $right, true ], [ $cli( [ YSCacheStorage::class, 'directory' ] ) !== '', $noted(), $record(), $gone() ],
            'A command line does not take the store for a foreign one because of an old copy' );
        expect_same( $right, $web( static fn () => get_option( YSCacheStorage::WEB_OPTION ) ), 'and everybody reads the right record again' );
        $GLOBALS['redis']['alloptions'][ YSCacheStorage::WEB_OPTION ] = $old;
        $cli( static fn () => expect_same( false, YSCacheStorage::leftToWeb(), 'Nor does it leave the start to a web request' ) );
        $GLOBALS['redis']['alloptions'][ YSCacheStorage::WEB_OPTION ] = $old;
        $web( [ YSCacheStorage::class, 'directory' ] );
        expect_same( [ $right, true ], [ $web( static fn () => get_option( YSCacheStorage::WEB_OPTION ) ), $gone() ], 'A web request repairs that copy as well' );
        // 「沒有這個選項」的清單是舊的，整批的副本裡也沒有：命令列不能當成還沒有紀錄。
        unset( $GLOBALS['redis']['alloptions'][ YSCacheStorage::WEB_OPTION ] );
        $GLOBALS['redis']['notoptions'] = [ YSCacheStorage::WEB_OPTION => true ];
        $GLOBALS['db'][ YSCacheStorage::WEB_OPTION ][0] = serialize( [ 'user' => posix_geteuid(), 'root' => 'another:root' ] );
        expect_same( [ '', true ], [ $cli( [ YSCacheStorage::class, 'directory' ] ), $noted() ], 'A record missing from the object cache still tells a foreign command line' );

        // 真的是另一個儲存根目錄：照舊不用，每個程序只向資料庫確認一次。
        $cli( static function (): void {
            foreach ( [ 1, 2, 3 ] as $call ) {
                expect_same( [ '', false ], [ YSCacheStorage::directory(), YSCacheStorage::missing() ], 'Another storage root is still another one, call ' . $call );
            }
            expect_same( 1, count( array_keys( $GLOBALS['dropped'], 'alloptions', true ) ), 'The database is asked once per process' );
        } );

        // 寫接回紀錄時也一樣。
        $GLOBALS['redis'] = [];
        $leave();
        $web( [ YSCacheEarly::class, 'attachSoon' ] );
        expect_same( [ '0', true ], [ $GLOBALS['db'][ YSCacheEarly::REATTACH_OPTION ][0] ?? null, $gone() ],
            'Noting that the early cache should start does not bring back what another plugin deleted' );

        // 沒有刪掉那份清單，紀錄仍然寫得進去：這個程序的選項是舊的（以為紀錄還在），或 Redis 以為資料庫沒有這一列。
        $web( static function () use ( $web ): void {
            wp_load_alloptions();
            $web( static fn () => delete_option( YSCacheEarly::REATTACH_OPTION ) );
            YSCacheEarly::attachSoon();
        } );
        expect_same( '0', $GLOBALS['db'][ YSCacheEarly::REATTACH_OPTION ][0] ?? null, 'The note is written again after another request removed it' );
        $GLOBALS['db'][ YSCacheEarly::REATTACH_OPTION ] = [ '123', true ];
        unset( $GLOBALS['redis']['alloptions'][ YSCacheEarly::REATTACH_OPTION ] );
        $GLOBALS['redis']['notoptions'][ YSCacheEarly::REATTACH_OPTION ] = true;
        $web( [ YSCacheEarly::class, 'attachSoon' ] );
        expect_same( [ '0', 0 ], [ $GLOBALS['db'][ YSCacheEarly::REATTACH_OPTION ][0], $web( static fn () => (int) ( wp_load_alloptions()[ YSCacheEarly::REATTACH_OPTION ] ?? 99 ) ) ],
            'and replaces a note that the object cache does not know about' );

        // 沒有 Redis 的網站，重讀整批選項時資料庫沒有回應，之後又好了。這個請求原來讀到的留著：之後別的外掛排一個工作，別人的都還在。
        $GLOBALS['external'] = false;
        $GLOBALS['db']['cron'] = [ serialize( [ 'the jobs of every plugin' ] ), true ];
        $GLOBALS['db'][ YSCacheStorage::WEB_OPTION ] = [ serialize( [ 'user' => 0, 'root' => 'another:root' ] ), true ];
        foreach ( [ 'a command line checks the record of the web server' => [ $cli, static fn () => YSCacheStorage::directory() ],
            'a note that the early cache should start' => [ $web, static fn () => YSCacheEarly::attachSoon() ] ] as $what => [ $as, $does ] ) {
            foreach ( range( 0, 20 ) as $misses ) {
                $GLOBALS['redis'] = [];
                $as( static function () use ( $does, $misses, $what ): void {
                    get_option( 'cron' );
                    $GLOBALS['unanswered'] = $misses;
                    $does();
                    $jobs = get_option( 'cron', [] );
                    $GLOBALS['unanswered'] = 0;
                    expect_same( [ 'the jobs of every plugin' ], $jobs, 'The schedule of the site is still at hand after the database misses ' . $misses . ' queries: ' . $what );
                } );
            }
        }

        // 排程清單不一定自動載入（有些優化外掛會改）：整批的讀得到、清單自己讀不到，一樣是讀不到。手上的要和原來一模一樣，也不能記成沒有這個選項。
        $GLOBALS['db']['cron'][1] = false;
        $GLOBALS['db']['an_empty_option'] = [ '0', false ];
        foreach ( [ 'the options answer, the schedule does not' => 1, 'nothing answers' => 0 ] as $what => $replies ) {
            $GLOBALS['redis'] = [];
            $web( static function () use ( $replies, $what ): void {
                get_option( 'an_empty_option' );
                $GLOBALS['answered'] = $replies;
                $GLOBALS['unanswered'] = 2;
                YSCacheOptions::reload( 'an_empty_option', true );
                $GLOBALS['unanswered'] = 0;
                expect_same( '0', $GLOBALS['memory']['an_empty_option'] ?? 'gone', 'An option with an empty value is put back as well: ' . $what );
            } );
            $GLOBALS['redis'] = [];
            $web( static function () use ( $replies, $what ): void {
                get_option( 'cron' );
                $before = $GLOBALS['memory'];
                $GLOBALS['answered'] = $replies;
                $GLOBALS['unanswered'] = 2;
                $read = YSCacheCatchUp::reloadSchedule();
                $GLOBALS['unanswered'] = 0;
                expect_same( false, $read, 'A schedule that cannot be read is not taken for an empty one: ' . $what );
                foreach ( [ 'alloptions', 'cron', 'notoptions' ] as $key ) {
                    expect_same( $before[ $key ] ?? 'none', $GLOBALS['memory'][ $key ] ?? 'none', 'What the request had is back as it was, ' . $key . ': ' . $what );
                }
                expect_same( [ 'the jobs of every plugin' ], get_option( 'cron' ), 'and the schedule is read as before: ' . $what );
            } );
        }
        // 清單自動載入時沒有單獨的一份，也不會多出一份。
        $GLOBALS['db']['cron'][1] = true;
        $GLOBALS['redis'] = [];
        $web( static function (): void {
            get_option( 'cron' );
            $GLOBALS['unanswered'] = 2;
            $read = YSCacheCatchUp::reloadSchedule();
            $GLOBALS['unanswered'] = 0;
            expect_same( false, $read, 'An autoloaded schedule cannot be read either' );
            expect_same( [ true, false ], [ isset( $GLOBALS['memory']['alloptions']['cron'] ), array_key_exists( 'cron', $GLOBALS['memory'] ) ], 'Its copy stays where it was' );
        } );
        // 有 Redis 的網站：那裡是大家共用的一份，丟掉的正是可能過期的，資料庫沒有回應時不放回去。
        $GLOBALS['external'] = true;
        $GLOBALS['redis'] = [ 'alloptions' => [ YSCacheStorage::WEB_OPTION => 'outdated' ], YSCacheStorage::WEB_OPTION => 'outdated' ];
        $web( static function (): void {
            $GLOBALS['unanswered'] = 2;
            $read = YSCacheOptions::reload( YSCacheStorage::WEB_OPTION );
            $GLOBALS['unanswered'] = 0;
            expect_same( false, $read, 'With Redis the options cannot be read either' );
        } );
        expect_same( false, str_contains( serialize( $GLOBALS['redis'] ), 'outdated' ), 'An old copy does not go back into the cache that every request shares' );
        // 這個請求手上是空的，另一個請求這時已經把整批存好了：那一份是好的，不能刪。
        $GLOBALS['redis'] = [];
        $web( static function () use ( $web ): void {
            $GLOBALS['unanswered'] = 2;
            $GLOBALS['meanwhile'] = static function () use ( $web ): void {
                unset( $GLOBALS['redis']['alloptions'] );
                $web( static fn (): array => wp_load_alloptions() );
            };
            expect_same( false, YSCacheOptions::reload( YSCacheStorage::WEB_OPTION ), 'The database misses the queries of one request only' );
        } );
        expect_same( 'https://store.example.test', $GLOBALS['redis']['alloptions']['siteurl'] ?? 'gone', 'The options that another request has just stored stay in the cache' );
        // WordPress 讀不到時存了一份空的。它佔著位置，之後讀到的存不進去，每個訪客每讀一個選項就查一次資料庫：不能留下。
        foreach ( [ 'with Redis, the next visitor' => true, 'without, the same request' => false ] as $who => $shared ) {
            $GLOBALS['external'] = $shared;
            $GLOBALS['redis'] = [];
            $fails = static function (): void {
                $GLOBALS['unanswered'] = 2;
                expect_same( false, YSCacheOptions::reload( YSCacheStorage::WEB_OPTION ), 'The first options of this request cannot be read' );
                $GLOBALS['unanswered'] = 0;
            };
            $reads = static function () use ( $who ): void {
                $GLOBALS['asked'] = 0;
                foreach ( range( 1, 5 ) as $time ) {
                    expect_same( 'https://store.example.test', get_option( 'siteurl' ), 'The options are read again: ' . $who );
                }
                expect_same( 1, $GLOBALS['asked'], 'All options are read once, not for every option: ' . $who );
            };
            $shared ? [ $web( $fails ), $web( $reads ) ] : $web( static fn () => [ $fails(), $reads() ] );
        }

        // 後台、REST 與 WP-Cron 的請求：重讀時資料庫不見了，WordPress 送出錯誤頁就結束。錯誤頁要讀選項，整批的剛好被丟掉：先放回原來那一份，
        // 不然它又去查資料庫、又送錯誤頁，直到資料庫恢復都佔著一個 PHP 行程。
        $pages = [ 'wp_die_handler', 'wp_die_ajax_handler', 'wp_die_json_handler', 'wp_die_jsonp_handler', 'wp_die_xmlrpc_handler', 'wp_die_xml_handler' ];
        $ends = static function (): void {
            $GLOBALS['unanswered'] = 9;
            try {
                YSCacheOptions::reload( YSCacheStorage::WEB_OPTION );
                throw new RuntimeException( 'Fixture: the database is away' );
            } catch ( LogicException $error ) {
                expect_same( 1, $GLOBALS['error_pages'], 'One error page is enough: ' . $GLOBALS['error_page'] );
            }
            $GLOBALS['unanswered'] = $GLOBALS['error_pages'] = 0;
        };
        foreach ( [ 'with Redis' => true, 'without' => false ] as $site => $shared ) {
            foreach ( $pages as $page ) {
                $GLOBALS['external'] = $shared;
                $GLOBALS['redis'] = [];
                $web( static function () use ( $ends, $page, $site ): void {
                    wp_load_alloptions();
                    $GLOBALS['error_page'] = $page;
                    $ends();
                    // 送出錯誤頁之後還會執行 shutdown。資料庫這時好了，別的外掛存的都要在，後存的看得到先存的。
                    update_option( 'other_plugin_list', 'one', true );
                    update_option( 'other_plugin_list', get_option( 'other_plugin_list' ) . ' two', true );
                    expect_same( 'one two', get_option( 'other_plugin_list' ), 'Another plugin sees what it has just saved: ' . $site );
                    // 之後重讀，拿到的是資料庫裡的。
                    $GLOBALS['db']['siteurl'][0] = 'https://moved.example.test';
                    expect_same( [ true, 'https://moved.example.test' ], [ YSCacheOptions::reload( YSCacheStorage::WEB_OPTION ), get_option( 'siteurl' ) ], 'The options come from the database again: ' . $site );
                    $GLOBALS['db']['siteurl'][0] = 'https://store.example.test';
                    unset( $GLOBALS['db']['other_plugin_list'] );
                    $GLOBALS['error_page'] = '';
                } );
            }
        }
        expect_same( [], array_filter( $GLOBALS['filters'] ), 'Nothing stays behind in the error page of WordPress' );
        // 這個請求還沒有讀過選項：沒有東西可以放回去，也不能留下空的，之後讀到的會存不進去。
        $web( static function (): void {
            [ $GLOBALS['redis'], $GLOBALS['unanswered'], $GLOBALS['error_page'] ] = [ [], 99, 'wp_die_handler' ];
            try {
                YSCacheOptions::reload( YSCacheStorage::WEB_OPTION );
            } catch ( RuntimeException $error ) {
                [ $GLOBALS['unanswered'], $GLOBALS['error_page'], $GLOBALS['error_pages'] ] = [ 0, '', 0 ];
            }
            expect_same( false, array_key_exists( 'alloptions', $GLOBALS['redis'] ), 'Nothing empty is left in the cache' );
        } );
        // 有 Redis，另一個請求這時已經存好新的：這個請求手上那一份可能是舊的，不能蓋掉它。
        $GLOBALS['external'] = true;
        $GLOBALS['redis'] = [];
        $web( static function () use ( $ends, $web ): void {
            wp_load_alloptions();
            $GLOBALS['meanwhile'] = static function () use ( $web ): void {
                $GLOBALS['unanswered'] = 0;
                $GLOBALS['db']['siteurl'][0] = 'https://moved.example.test';
                $web( static fn (): array => wp_load_alloptions() );
            };
            $GLOBALS['error_page'] = 'wp_die_handler';
            $ends();
            $GLOBALS['error_page'] = '';
        } );
        expect_same( 'https://moved.example.test', $GLOBALS['redis']['alloptions']['siteurl'] ?? null, 'A newer copy that another request has stored is not replaced' );
        // 另一個請求在這個請求讀過之後改了選項：手上的是舊的，放回大家共用的那裡的要是丟掉的那一份，不是手上的。
        $GLOBALS['redis'] = [];
        $web( static function () use ( $ends, $web ): void {
            wp_load_alloptions();
            $web( static fn (): bool => update_option( 'cron', [ 'the jobs of every plugin', 'one more' ], true ) );
            $GLOBALS['error_page'] = 'wp_die_handler';
            $ends();
            $GLOBALS['error_page'] = '';
        } );
        expect_same( [ 'the jobs of every plugin', 'one more' ], maybe_unserialize( $GLOBALS['redis']['alloptions']['cron'] ?? null ), 'What another request has saved since then is still in the cache' );
        $GLOBALS['db']['siteurl'][0] = 'https://store.example.test';

        echo "Option cache checks passed.\n";
    } finally {
        $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $files as $entry ) {
            $entry->isDir() && ! $entry->isLink() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
        }
        rmdir( $root );
    }
}
