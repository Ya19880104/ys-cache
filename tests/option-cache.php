<?php
// 有物件快取（Redis）的網站：WordPress 的選項除了資料庫，還存在 Redis 與這個請求的記憶體裡，而且會留下舊的副本。
// - 兩個請求重疊時，get_option() 會替自動載入的選項另外存一份單獨的鍵；之後 delete_option() 只改整批的 alloptions，那一份還留著，
//   靠 notoptions（「沒有這個選項」的清單）擋住。Redis 滿了丟掉 notoptions，或有人刪掉它，舊值就又被讀到。
// - 讀到舊值時，update_option() 以為那一列還在，只做 UPDATE，影響 0 列，什麼都沒存。
// 這裡確認：
// - 網頁請求記下的儲存環境（ys_cache_web_store）存得進資料庫；命令列看到舊的紀錄時先向資料庫確認，不把網頁的儲存區當成別人的。
// - 寫接回紀錄時不刪 notoptions：那會讓其他外掛刪掉的選項又出現。
// - 重新讀取選項時資料庫沒有回應：物件快取裡的一樣都不動，之後別的外掛排工作時，整個網站的排程才不會只剩那一項，WordPress 的錯誤頁也讀得到選項。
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
    define( 'ARRAY_A', 'ARRAY_A' );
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
    // 接下來幾次查詢資料庫沒有回應。
    $GLOBALS['unanswered'] = 0;

    function database_answers(): bool {
        return $GLOBALS['unanswered'] <= 0 || $GLOBALS['unanswered']-- <= 0;
    }
    function wp_using_ext_object_cache(): bool {
        return $GLOBALS['external'];
    }
    function wp_cache_get( $key, $group = '', $force = false ) {
        if ( ! $force && array_key_exists( $key, $GLOBALS['memory'] ) ) {
            return $GLOBALS['memory'][ $key ];
        }
        return array_key_exists( $key, $GLOBALS['redis'] ) ? $GLOBALS['memory'][ $key ] = $GLOBALS['redis'][ $key ] : false;
    }
    function wp_cache_set( $key, $value, $group = '' ): bool {
        $GLOBALS['stored'] = ( $GLOBALS['stored'] ?? 0 ) + 1;
        $GLOBALS['memory'][ $key ] = $GLOBALS['redis'][ $key ] = $value;
        return true;
    }
    /** Redis Object Cache 只看共用的那一份在不在；有的物件快取（'strict'）手上有舊的就不放。 */
    function wp_cache_add( $key, $value, $group = '' ): bool {
        return ! array_key_exists( $key, $GLOBALS['redis'] ) && ( empty( $GLOBALS['strict'] ) || ! array_key_exists( $key, $GLOBALS['memory'] ) ) &&
            wp_cache_set( $key, $value, $group );
    }
    function wp_autoload_values_to_autoload(): array { return [ 'yes', 'on', 'auto-on', 'auto' ]; }
    function apply_filters( $hook, $value ) { return $value; }
    function wp_cache_delete( $key, $group = '' ): bool {
        $GLOBALS['dropped'][] = $key;
        unset( $GLOBALS['memory'][ $key ], $GLOBALS['redis'][ $key ] );
        return true;
    }

    // 後台、REST 或 WP-Cron 的請求（'admin'）：連不上資料庫時，WordPress 送出錯誤頁就結束；錯誤頁自己也要讀選項。
    $GLOBALS['admin'] = false;
    $GLOBALS['error_pages'] = 0;

    /** 這一次查詢沒有得到回應。 */
    function database_gone(): void {
        if ( ! $GLOBALS['admin'] ) {
            return;
        }
        if ( ++$GLOBALS['error_pages'] > 3 ) {
            throw new RuntimeException( 'The error page of WordPress asks the database for the options, and shows another error page, and another' );
        }
        get_option( 'siteurl' );
        throw new LogicException( 'WordPress has ended the request with its error page' );
    }

    $GLOBALS['wpdb'] = new class {
        public string $options = 'wp_options';
        private ?string $value = null;
        /** 問過的選項。 */
        public array $asked = [];
        public bool $quiet = false;
        /** 查詢送出、還沒有換掉物件快取的這時，另一個請求做的事。 */
        public ?Closure $meanwhile = null;
        /** 整批的查詢沒有送出（wpdb 沒有準備好，或 query 篩選器拿掉它）：get_results() 給的是上一次查詢的結果。 */
        public bool $unsent = false;

        public function suppress_errors( bool $quiet = true ): bool {
            [ $before, $this->quiet ] = [ $this->quiet, $quiet ];
            return $before;
        }
        public function prepare( string $sql, $name ): string {
            if ( is_array( $name ) ) {
                expect_same( [ 'SELECT option_name, option_value FROM wp_options WHERE autoload IN (%s, %s, %s, %s)', [ 'yes', 'on', 'auto-on', 'auto' ] ], [ $sql, $name ], 'All the autoloaded rows are read' );
                return 'autoloaded';
            }
            expect_same( 'SELECT option_value FROM wp_options WHERE option_name = %s LIMIT 1', $sql, 'One row is read' );
            return $name;
        }
        public function get_results( string $query, string $output ): array {
            $this->asked[] = $query;
            expect_same( [ 'autoloaded', 'ARRAY_A', true ], [ $query, $output, $this->quiet ], 'The rows are read as arrays, and a failed query is not shown on the page' );
            if ( ! database_answers() ) {
                database_gone();
                return [];
            }
            if ( $this->unsent ) {
                return [ [ 'option_value' => 'of the previous query' ] ];
            }
            $rows = [];
            foreach ( $GLOBALS['db'] as $name => [ $value, $autoload ] ) {
                if ( $autoload ) {
                    $rows[] = [ 'option_name' => $name, 'option_value' => $value ];
                }
            }
            [ $meanwhile, $this->meanwhile ] = [ $this->meanwhile, null ];
            $meanwhile && $meanwhile();
            return $rows;
        }
        public function query( string $name ) {
            $this->asked[] = $name;
            $this->value = null;
            expect_same( true, $this->quiet, 'A failed query is not shown on the page' );
            if ( ! database_answers() ) {
                database_gone();
                return false;
            }
            $this->value = $GLOBALS['db'][ $name ][0] ?? null;
            $rows = (int) ( $this->value !== null );
            [ $meanwhile, $this->meanwhile ] = [ $this->meanwhile, null ];
            $meanwhile && $meanwhile();
            return $rows;
        }
        /** 同核心：不給查詢時是上一次 query() 的結果，空字串也回傳 null。 */
        public function get_var(): ?string {
            return $this->value === '' ? null : $this->value;
        }
    };

    function wp_load_alloptions( $force = false ): array {
        $all = wp_cache_get( 'alloptions', 'options', $force );
        if ( ! $all ) {
            $answers = database_answers() || database_answers();
            $answers || database_gone();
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
        $GLOBALS['wpdb']->asked = [];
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
        $GLOBALS['redis']['notoptions'] = [ YSCacheStorage::WEB_OPTION => true, 'other_plugin' => true ];
        $GLOBALS['db'][ YSCacheStorage::WEB_OPTION ][0] = serialize( [ 'user' => posix_geteuid(), 'root' => 'another:root' ] );
        expect_same( [ '', true ], [ $cli( [ YSCacheStorage::class, 'directory' ] ), $noted() ], 'A record missing from the object cache still tells a foreign command line' );
        expect_same( [ 'other_plugin' => true ], array_intersect_key( $GLOBALS['redis']['notoptions'], [ YSCacheStorage::WEB_OPTION => 1, 'other_plugin' => 1 ] ), 'Only this option leaves the list of missing options' );

        // 真的是另一個儲存根目錄：照舊不用，每個程序只向資料庫確認一次。
        $cli( static function (): void {
            foreach ( [ 1, 2, 3 ] as $call ) {
                expect_same( [ '', false ], [ YSCacheStorage::directory(), YSCacheStorage::missing() ], 'Another storage root is still another one, call ' . $call );
            }
            expect_same( [ YSCacheStorage::WEB_OPTION ], $GLOBALS['wpdb']->asked, 'The database is asked once per process' );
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

        // 沒有 Redis 的網站，重讀選項時資料庫沒有回應，之後又好了。這個請求原來讀到的留著：之後別的外掛排一個工作，別人的都還在。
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

        // 讀不到：回傳 false，物件快取裡的一樣都不動，也不能記成沒有這個選項。排程清單不一定自動載入（有些優化外掛會改）。
        $GLOBALS['db']['an_empty_option'] = [ '0', false ];
        foreach ( [ 'with Redis' => true, 'without' => false ] as $site => $external ) {
            foreach ( [ 'autoloaded' => true, 'not autoloaded' => false ] as $kind => $autoload ) {
                $GLOBALS['external'] = $external;
                $GLOBALS['db']['cron'][1] = $autoload;
                $GLOBALS['redis'] = [];
                $web( static function () use ( $site, $kind ): void {
                    get_option( 'cron' );
                    get_option( 'an_empty_option' );
                    get_option( 'not_there' );
                    $before = [ $GLOBALS['memory'], $GLOBALS['redis'] ];
                    foreach ( [ 'cron', 'an_empty_option', 'not_there' ] as $option ) {
                        $GLOBALS['unanswered'] = 1;
                        expect_same( false, YSCacheOptions::reload( $option ), 'An option that cannot be read is not taken for a missing one, ' . $option . ': ' . $site . ', ' . $kind );
                        expect_same( 0, $GLOBALS['unanswered'], 'Fixture: the database was asked' );
                    }
                    expect_same( $before, [ $GLOBALS['memory'], $GLOBALS['redis'] ], 'What was read before stays as it was: ' . $site . ', ' . $kind );
                    // 後台、REST 與 WP-Cron 的請求：WordPress 送出錯誤頁就結束，錯誤頁讀得到選項。
                    [ $GLOBALS['admin'], $GLOBALS['unanswered'] ] = [ true, 99 ];
                    try {
                        YSCacheOptions::reload( 'cron' );
                        throw new RuntimeException( 'Fixture: the database is away' );
                    } catch ( LogicException $error ) {
                        expect_same( 1, $GLOBALS['error_pages'], 'One error page is enough: ' . $site . ', ' . $kind );
                    }
                    [ $GLOBALS['admin'], $GLOBALS['unanswered'], $GLOBALS['error_pages'] ] = [ false, 0, 0 ];
                    expect_same( $before, [ $GLOBALS['memory'], $GLOBALS['redis'] ], 'and what was read before is there for the functions that run at shutdown: ' . $site . ', ' . $kind );
                    $GLOBALS['wpdb']->quiet = false;
                } );
            }
        }

        // 讀到了：換成資料庫裡的，之後讀選項不必再查；資料庫裡沒有這一列時，哪裡都不留。
        $GLOBALS['external'] = true;
        foreach ( [ 'autoloaded' => true, 'not autoloaded' => false ] as $kind => $autoload ) {
            $GLOBALS['redis'] = [];
            $GLOBALS['db']['cron'] = [ serialize( [ 'the jobs of every plugin' ] ), $autoload ];
            $web( static fn () => [ get_option( 'cron' ), get_option( 'an_empty_option' ) ] );
            $GLOBALS['db']['cron'][0] = serialize( [ 'the jobs of every plugin', 'one more' ] );
            $GLOBALS['db']['an_empty_option'][0] = '';
            $web( static function () use ( $kind ): void {
                expect_same( [ true, true ], [ YSCacheOptions::reload( 'cron' ), YSCacheOptions::reload( 'an_empty_option' ) ], 'The options are read again: ' . $kind );
                $GLOBALS['unanswered'] = 99;
                expect_same( [ [ 'the jobs of every plugin', 'one more' ], '' ], [ get_option( 'cron' ), get_option( 'an_empty_option' ) ], 'and are there without asking the database once more: ' . $kind );
                $GLOBALS['unanswered'] = 0;
                expect_same( false, $GLOBALS['wpdb']->quiet, 'Other queries report their errors as before' );
            } );
            expect_same( [ 'the jobs of every plugin', 'one more' ], $web( static fn () => get_option( 'cron' ) ), 'The next request reads the same: ' . $kind );
            $GLOBALS['db']['an_empty_option'][0] = '0';
            $copy = $GLOBALS['db']['cron'];
            unset( $GLOBALS['db']['cron'] );
            $web( static function () use ( $kind ): void {
                expect_same( [ true, false, 'gone' ], [ YSCacheOptions::reload( 'cron' ), array_key_exists( 'cron', wp_load_alloptions() ), get_option( 'cron', 'gone' ) ], 'An option without a row leaves no copy behind: ' . $kind );
            } );
            expect_same( 'https://store.example.test', $GLOBALS['redis']['alloptions']['siteurl'] ?? 'gone', 'The other options stay in the cache' );
            $GLOBALS['db']['cron'] = $copy;
        }
        // 只換這一項：這時別的請求剛存好的不能蓋掉。沒有改變時連寫都不必寫。
        $GLOBALS['db']['cron'][1] = true;
        $GLOBALS['redis'] = [];
        $web( static function () use ( $web ): void {
            wp_load_alloptions();
            $GLOBALS['db'][ YSCacheStorage::WEB_OPTION ][0] = 'changed';
            $GLOBALS['wpdb']->meanwhile = static fn () => $web( static fn (): bool => update_option( 'siteurl', 'https://moved.example.test', true ) );
            YSCacheOptions::reload( YSCacheStorage::WEB_OPTION );
            expect_same( 'changed', get_option( YSCacheStorage::WEB_OPTION ), 'This option is the one of the database' );
        } );
        expect_same( 'https://moved.example.test', $GLOBALS['redis']['alloptions']['siteurl'], 'What another request has just saved is not replaced' );
        $GLOBALS['db']['siteurl'][0] = 'https://store.example.test';
        $GLOBALS['redis'] = [];
        $web( static function (): void {
            wp_load_alloptions();
            $GLOBALS['stored'] = 0;
            YSCacheOptions::reload( 'cron' );
            expect_same( 0, $GLOBALS['stored'], 'Nothing is written when the option has not changed' );
        } );

        // Redis 滿了，把共用的那一份擠掉了：手上的是請求開始時的，這段時間別的請求改過排程，也改過別的設定。
        // $first、$second 是第一次、第二次查詢之後馬上發生的事。
        $full = static function ( string $does, ?Closure $first = null, ?Closure $second = null, int $unanswered = 0 ) use ( $web ): array {
            $GLOBALS['redis'] = [];
            $GLOBALS['db']['cron'] = [ serialize( [ 'the jobs of every plugin' ] ), true ];
            $GLOBALS['db']['siteurl'][0] = 'https://store.example.test';
            return $web( static function () use ( $web, $does, $first, $second, $unanswered ): array {
                wp_load_alloptions();
                $web( static function (): void {
                    update_option( 'cron', [ 'the jobs of every plugin', 'an article' ], true );
                    update_option( 'siteurl', 'https://moved.example.test', true );
                } );
                $GLOBALS['redis'] = [];
                $GLOBALS['wpdb']->meanwhile = static function () use ( $first, $second ): void {
                    $first && $first();
                    $GLOBALS['wpdb']->meanwhile = $second;
                };
                $GLOBALS['unanswered'] = $unanswered;
                $read = $does === 'reload' ? YSCacheOptions::reload( 'cron' ) : YSCacheCatchUp::reloadSchedule();
                $GLOBALS['unanswered'] = 0;
                $GLOBALS['wpdb']->meanwhile = null;
                return [ $read, get_option( 'cron' ), get_option( 'siteurl' ), $GLOBALS['redis']['alloptions']['siteurl'] ?? 'gone' ];
            } );
        };
        $fresh = [ true, [ 'the jobs of every plugin', 'an article' ], 'https://moved.example.test', 'https://moved.example.test' ];
        foreach ( [ false, true ] as $GLOBALS['strict'] ) {
            foreach ( [ 'reload', 'reloadSchedule' ] as $does ) {
                expect_same( $fresh, $full( $does ), 'A full object cache does not leave the options of a moment ago in use: ' . $does );
            }
            // 讀整批的時候，別的請求又改了設定並放回去：那一份比較新。
            $newer = static fn () => $web( static fn (): bool => update_option( 'siteurl', 'https://again.example.test', true ) );
            expect_same( [ true, $fresh[1], 'https://again.example.test', 'https://again.example.test' ], $full( 'reload', $newer ), 'The newer copy that another request has put there stays' );
            // 別的請求這時又排了一項工作：查到的已經是舊的，不能蓋掉共用的那一份。
            $jobs = [ 'the jobs of every plugin', 'an article', 'another article' ];
            $job = static fn () => $web( static fn (): bool => update_option( 'cron', $jobs, true ) );
            foreach ( [ 'reload', 'reloadSchedule' ] as $does ) {
                expect_same( [ true, $jobs, $fresh[2], $fresh[3] ], $full( $does, $job ), 'A job that another request has just scheduled stays: ' . $does );
                expect_same( $jobs, unserialize( $GLOBALS['redis']['alloptions']['cron'] ?? '' ), 'and is what the next request reads: ' . $does );
            }
        }
        $GLOBALS['strict'] = false;
        // 共用的那一份還在、只是手上的舊了，也一樣。
        foreach ( [ 'reload', 'reloadSchedule' ] as $does ) {
            $GLOBALS['redis'] = [];
            $GLOBALS['db']['cron'] = [ serialize( [ 'the jobs of every plugin' ] ), true ];
            $web( static function () use ( $web, $does ): void {
                wp_load_alloptions();
                $GLOBALS['wpdb']->meanwhile = static fn () => $web( static fn (): bool => update_option( 'cron', [ 'the jobs of every plugin', 'an article' ], true ) );
                $does === 'reload' ? YSCacheOptions::reload( 'cron' ) : YSCacheCatchUp::reloadSchedule();
                $GLOBALS['wpdb']->meanwhile = null;
            } );
            if ( $does === 'reload' ) {
                expect_same( [ 'the jobs of every plugin', 'an article' ], unserialize( $GLOBALS['redis']['alloptions']['cron'] ), 'The shared copy is not replaced with the older one' );
            }
        }
        // 整批的查詢沒有送出：拿到的是別的查詢的結果，當成讀不到，不能放進共用的地方。
        $GLOBALS['wpdb']->unsent = true;
        foreach ( [ 'reload', 'reloadSchedule' ] as $does ) {
            expect_same( [ false, [ 'the jobs of every plugin' ], 'https://store.example.test', 'gone' ], $full( $does ), 'The rows of another query are not the options: ' . $does );
        }
        $GLOBALS['wpdb']->unsent = false;
        // 讀整批時沒有回應：當成讀不到，手上的不動，也不放回共用的地方。
        foreach ( [ 'reload', 'reloadSchedule' ] as $does ) {
            expect_same( [ false, [ 'the jobs of every plugin' ], 'https://store.example.test', 'gone' ], $full( $does, null, null, 99 ), 'Without an answer the options stay as they were: ' . $does );
        }
        // 清單沒有自動載入，第一次讀時沒有回應而記成「沒有這個選項」，接著那份清單也被擠掉了：說讀到了，就要真的讀得到。
        foreach ( [ 'reload', 'reloadSchedule' ] as $does ) {
            $GLOBALS['redis'] = [];
            $GLOBALS['db']['cron'] = [ serialize( [ 'the jobs of every plugin' ] ), false ];
            $web( static function () use ( $does ): void {
                wp_load_alloptions();
                $GLOBALS['unanswered'] = 1;
                expect_same( 'gone', get_option( 'cron', 'gone' ), 'Fixture: the schedule is noted as missing' );
                unset( $GLOBALS['redis']['notoptions'] );
                $read = $does === 'reload' ? YSCacheOptions::reload( 'cron' ) : YSCacheCatchUp::reloadSchedule();
                expect_same( [ true, [ 'the jobs of every plugin' ] ], [ $read, get_option( 'cron', 'gone' ) ], 'The schedule is there once the database answers: ' . $does );
            } );
        }

        echo "Option cache checks passed.\n";
    } finally {
        $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $files as $entry ) {
            $entry->isDir() && ! $entry->isLink() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
        }
        rmdir( $root );
    }
}
