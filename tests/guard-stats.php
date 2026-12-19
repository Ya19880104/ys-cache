<?php
// DoS 防護的每日統計與診斷包（YSCacheGuardStats，設計 4.1、4.2 節，9.6 第 10、11 步）。這裡確認：
// - 兩端的格式一致：drop-in 端（YSCacheEarlyGuard）真的寫出計數、紀錄與快照，再由這裡彙總。
// - 計數檔：只併已經結束兩分鐘以上的小時、依網站時區分日、加總、直方圖、槽位分布；不合格的內容不算；組合太多時只留總耗時最多的。
// - 統計存好之後才刪計數檔：存不了時留著，刪不掉時清空，存好之後、刪掉之前中斷時下一次認得出來，都不會少算或算兩次。
// - 關閉觀察時的最後一次：還沒結束的這一小時也併。
// - 對帳：FPM 碰到上限的次數在哪兩次讀數之間增加、連到 5 分鐘內最近的快照、FPM 重新啟動、先後顛倒的讀數；另一個 PHP-FPM（多台主機共用
//   資料庫）的次數不互相比較。
// - 請求紀錄：內部排程來源、反向代理的跡象，只看最近 24 小時。
// - 時間上限：到時就停，沒併的計數檔留到下一次，不會少算或算兩次。
// - 防護的成本（百分位數）、最近碰到上限的次數與從什麼時候算起、狀態的文字、診斷包（由舊到新、欄位名稱、不含金鑰、資料夾不能用時不讀檔案、
//   下載途中輪替也完整）與檔名。
// 預期值都是手算的。每小時彙總的排程、W 與來源的學習見 tests/guard-wp.php。

namespace YangSheep\Cache {
    /** 測試替身：$GLOBALS['unlink_fails'] 為真時刪不掉（Windows 上被開著的檔案）。 */
    function unlink( string $path ): bool {
        return empty( $GLOBALS['unlink_fails'] ) && \unlink( $path );
    }

    /** 測試替身：$GLOBALS['micro'] 是接下來每次讀到的時間，用完之後是真的時間。 */
    function microtime( bool $float = false ) {
        return empty( $GLOBALS['micro'] ) ? \microtime( $float ) : array_shift( $GLOBALS['micro'] );
    }

    /** 測試替身：drop-in 端註冊的 shutdown 函式只記下。 */
    function register_shutdown_function( callable $callback, ...$arguments ): void {
        $GLOBALS['shutdown'][] = $callback;
    }
}

namespace {
    use YangSheep\Cache\YSCacheEarlyGuard as Early;
    use YangSheep\Cache\YSCacheGuard as Guard;
    use YangSheep\Cache\YSCacheGuardStats as Stats;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    // 以 @ 壓下的警告記在 suppressed：檔案還不存在是平常的情形，不可以每小時都產生警告（有些網站的錯誤處理器不看 @）。
    set_error_handler( static function ( int $severity, string $message, string $file = '', int $line = 0 ): bool {
        if ( ! ( error_reporting() & $severity ) ) {
            $GLOBALS['suppressed'][] = $message;
            return false;
        }
        throw new ErrorException( $message, 0, $severity, $file, $line );
    } );

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
        }
    }

    function maybe_unserialize( $value ) {
        $result = is_string( $value ) ? @unserialize( $value, [ 'allowed_classes' => false ] ) : $value;
        return $result === false ? $value : $result;
    }

    function wp_load_alloptions(): array {
        return [];
    }

    function wp_cache_get( string $key, string $group = '' ) {
        return $group === 'options' ? ( $GLOBALS['options'][ $key ] ?? false ) : false;
    }

    function wp_cache_delete( string $key, string $group = '' ): bool {
        $GLOBALS['cache_deletes'][] = $group . ':' . $key;
        return true;
    }

    /** $GLOBALS['database_down'] 為真時寫不進去；$GLOBALS['interrupted'] 為真時寫進去之後中斷（別的外掛掛在 updated_option 上出錯）。 */
    function update_option( string $name, $value, $autoload = null ): bool {
        if ( ! empty( $GLOBALS['database_down'] ) ) {
            return false;
        }
        $GLOBALS['options'][ $name ] = $value;
        $GLOBALS['autoload'][ $name ] = $autoload;
        if ( ! empty( $GLOBALS['interrupted'] ) ) {
            throw new RuntimeException( 'Interrupted.' );
        }
        return true;
    }

    function wp_date( string $format, ?int $timestamp = null ) {
        return ( new DateTimeImmutable( '@' . ( $timestamp ?? time() ) ) )->setTimezone( new DateTimeZone( $GLOBALS['zone'] ?? 'Asia/Taipei' ) )->format( $format );
    }

    function home_url( string $path = '' ): string {
        return $GLOBALS['home'] . $path;
    }

    function wp_parse_url( string $url, int $component = -1 ) {
        return parse_url( $url, $component );
    }

    function set_static( string $name, $value ): void {
        ( new ReflectionProperty( Early::class, $name ) )->setValue( null, $value );
    }

    function remove_tree( string $path ): void {
        foreach ( is_dir( $path ) ? scandir( $path ) : [] as $name ) {
            if ( $name !== '.' && $name !== '..' ) {
                is_dir( $path . '/' . $name ) ? remove_tree( $path . '/' . $name ) : unlink( $path . '/' . $name );
            }
        }
        if ( is_dir( $path ) ) {
            rmdir( $path );
        }
    }

    define( 'ABSPATH', str_replace( '\\', '/', sys_get_temp_dir() ) . '/ys-cache-guard-stats-site/' );
    define( 'YS_CACHE_VERSION', '0.0.0-guard-test' );
    foreach ( [ 'YSCacheEarlyStore', 'YSCacheEarlyRequest', 'YSCacheEarlyGuard', 'YSCacheEarly', 'YSCacheGuard', 'YSCacheGuardStats' ] as $class ) {
        require dirname( __DIR__ ) . '/src/' . $class . '.php';
    }

    $root = str_replace( '\\', '/', sys_get_temp_dir() ) . '/ys-cache-guard-stats-' . bin2hex( random_bytes( 6 ) );
    $dir = $root . '/ys-cache-0-guard';
    mkdir( $dir . '/cnt', 0700, true );
    $empty = [ 'v' => 1, 't' => 0, 'h' => 0, 'days' => [], 'fpm' => [ 0, 0, 0 ], 'limits' => [], 'proxy' => [ 0, 0, 0 ], 'done' => [] ];
    $blank = [ 'n' => [], 'd' => array_fill( 0, 18, 0 ), 'gu' => array_fill( 0, 11, 0 ), 'g' => [], 'over' => 0 ];
    $counter = static fn ( string $name, $content ) => file_put_contents( $dir . '/cnt/' . $name, is_string( $content ) ? $content : json_encode( $content ) );
    $clean = static function () use ( $dir ): void {
        foreach ( glob( $dir . '/cnt/*' ) as $file ) {
            unlink( $file );
        }
        foreach ( [ 'incidents.tsv', 'incidents.tsv.1', 'log-0.tsv', 'log-1.tsv', 'log-2.tsv' ] as $name ) {
            if ( is_file( $dir . '/' . $name ) ) {
                unlink( $dir . '/' . $name );
            }
        }
    };
    $names = static fn (): array => array_map( 'basename', glob( $dir . '/cnt/*' ) );
    $saved = static fn (): array => json_decode( $GLOBALS['options'][ Guard::STATS_OPTION ], true );
    /** 2026 年 12 月的 UTC 時間（預設 19 日）。 */
    $utc = static fn ( int $hour, int $minute = 0, int $second = 0, int $day = 19 ): int => gmmktime( $hour, $minute, $second, 12, $day, 2026 );

    try {
        // ---- 讀取選項
        expect_same( $empty, Stats::load(), 'No statistics yet' );
        foreach ( [ 'broken JSON' => '{"v":1', 'another version' => '{"v":2,"t":5}', 'no object' => '7', 'an array' => serialize( [ 'v' => 1, 't' => 5 ] ) ] as $case => $raw ) {
            $GLOBALS['options'][ Guard::STATS_OPTION ] = $raw;
            expect_same( $empty, Stats::load(), 'Start over with ' . $case );
        }
        $GLOBALS['options'][ Guard::STATS_OPTION ] = json_encode( [ 'v' => 1, 't' => '5', 'h' => '6', 'done' => [ 'a.json' => 7, 'b.json' => '8' ], 'days' => [
            '2026-12-18' => [ 'n' => [ 'anon|miss|2xx|admit' => [ 3, 300, 200, 150 ], 'anon|miss|2xx' => [ 1, 1, 1, 1 ], 'x|y|zxx|admit' => [ 1, 1, 1, 1 ], 'cust|miss|2xx|admit' => [ 1, 2, 3 ],
                'bg|miss|2xx|admit' => [ 1, 2, 3, -4 ], 'cb:x|post|2xx|admit' => [ 1, 2, 3, '4' ], 'cb:s|post|2xx|admit' => 5, '*|*|*|admit' => [ 1, 2, 3, 4 ] ],
                'd' => array_fill( 0, 17, 1 ), 'gu' => array_fill( 0, 11, 2 ), 'g' => [ 0 => 3, 5 => '1', 'x' => 2 ], 'over' => 1.5 ],
            '2026-12-17' => 'x',
        ], 'fpm' => [ 100, 1, -1 ], 'limits' => [ 'broken', [ 1, 2, 3, 4 ], [ 1, 2, 3, 4, 5 ], [ 1, 2, 3, '4', '' ], [ 1, 2, 3, 4, 'anon=1' ] ], 'proxy' => [ 1, 2, 3, 4 ] ] );
        expect_same( [ 'v' => 1, 't' => 0, 'h' => 0, 'days' => [
            '2026-12-18' => [ 'n' => [ 'anon|miss|2xx|admit' => [ 3, 300, 200, 150 ], '*|*|*|admit' => [ 1, 2, 3, 4 ] ], 'd' => array_fill( 0, 18, 0 ), 'gu' => array_fill( 0, 11, 2 ), 'g' => [ 0 => 3 ], 'over' => 0 ],
            '2026-12-17' => $blank,
        ], 'fpm' => [ 0, 0, 0 ], 'limits' => [ [ 1, 2, 3, 4, 'anon=1' ] ], 'proxy' => [ 0, 0, 0 ], 'done' => [ 'a.json' => 7 ] ], Stats::load(), 'Keep only the valid parts' );
        expect_same( [], $GLOBALS['cache_deletes'] ?? [], 'A page reads the option as usual' );
        Stats::load( true );
        expect_same( [ 'options:' . Guard::STATS_OPTION ], $GLOBALS['cache_deletes'], 'The rollup reads the option again' );
        unset( $GLOBALS['options'][ Guard::STATS_OPTION ] );

        // ---- 計數檔：哪些小時可以併（16 點那一小時結束後 120 秒）
        $one = [ 'n' => [ 'anon|miss|2xx|admit' => [ 1, 10, 5, 10 ] ] ];
        foreach ( [ '2026121915-g0.json', '2026121916-g0.json', '2026121917-g0.json', '2026122016-g0.json', '2026121915-g0.json.tmp', '2026121915-x0.json', 'readme.txt' ] as $name ) {
            $counter( $name, $one );
        }
        $merged = static fn ( int $now ): array => array_map( 'basename', Stats::mergeCounters( $empty, $dir, $now )[1] );
        expect_same( [ '2026121915-g0.json' ], $merged( $utc( 17, 1, 59 ) ), 'Leave an hour alone until two minutes after its end' );
        expect_same( [ '2026121915-g0.json', '2026121916-g0.json' ], $merged( $utc( 17, 2 ) ), 'Merge an hour two minutes after its end' );
        expect_same( [ [], [] ], [ $merged( $utc( 15 ) ), Stats::mergeCounters( $empty, $root, $utc( 23 ) )[1] ], 'Nothing to merge' );
        // 台北時間 12 月 20 日 0 點是 UTC 19 日 16 點。
        expect_same( [ '2026-12-19' => 1, '2026-12-20' => 1 ], array_map( static fn ( array $day ): int => $day['n']['anon|miss|2xx|admit'][0], Stats::mergeCounters( $empty, $dir, $utc( 17, 2 ) )[0]['days'] ),
            'Count each hour on its day in the time zone of the site' );
        $GLOBALS['zone'] = 'UTC';
        expect_same( [ '2026-12-19' ], array_keys( Stats::mergeCounters( $empty, $dir, $utc( 17, 2 ) )[0]['days'] ), 'Both hours are on the same day in UTC' );
        unset( $GLOBALS['zone'] );
        $clean();

        // ---- 計數檔：加總
        $first = [ 'n' => [ 'anon|miss|2xx|admit' => [ 2, 300, 200, 250 ], 'tele|entry:ajax|2xx|admit' => [ 1, 900, 50, 900 ] ], 'd' => [ 0, 1, 2 ] + array_fill( 0, 18, 0 ), 'gu' => [ 3 ] + array_fill( 0, 11, 0 ) ];
        $second = [ 'n' => [ 'anon|miss|2xx|admit' => [ 3, 100, 80, 60 ], 'cron:int|cron|2xx|admit' => [ 1, 40, 30, 40 ], 'bad key' => [ 9, 9, 9, 9 ], 'anon|miss|5xx|admit' => [ 1, 2, 3 ] ],
            'd' => array_fill( 0, 18, 1 ), 'gu' => array_fill( 0, 10, 1 ) ];
        $counter( '2026121901-g0.json', $first );
        $counter( '2026121902-g0.json', $second );
        $counter( '2026121902-g119.json', [ 'n' => [ 'anon|miss|2xx|admit' => [ 1, 5, 5, 500 ] ] ] );
        $counter( '2026121902-g3.json', [ 'n' => [ 'anon|miss|2xx|admit' => [ 4, 5, 5, 5 ] ] ] );
        $counter( '2026121902-over.json', [ 'n' => [ 'anon|miss|2xx|gover' => [ 7, 70, 7, 20 ] ] ] );
        $counter( '2026121903-g0.json', '{"n":{"anon|mi' );
        $counter( '2026121904-g0.json', '' );
        $before = $empty;
        $before['days'] = [ '2026-12-19' => array_replace( $blank, [ 'n' => [ 'anon|miss|2xx|admit' => [ 10, 1000, 100, 400 ] ], 'g' => [ 2 => 10 ], 'over' => 1 ] ) ];
        [ $after, $files ] = Stats::mergeCounters( $before, $dir, $utc( 12 ) );
        expect_same( [ '2026-12-19' => [
            'n'    => [ 'anon|miss|2xx|admit' => [ 20, 1410, 390, 500 ], 'tele|entry:ajax|2xx|admit' => [ 1, 900, 50, 900 ], 'cron:int|cron|2xx|admit' => [ 1, 40, 30, 40 ], 'anon|miss|2xx|gover' => [ 7, 70, 7, 20 ] ],
            'd'    => [ 1, 2, 3 ] + array_fill( 0, 18, 1 ),
            'gu'   => [ 3 ] + array_fill( 0, 11, 0 ),
            'g'    => [ 0 => 7, 2 => 10, 3 => 4, 119 => 1 ],
            'over' => 8,
        ] ], $after['days'], 'Add the hours to the day' );
        expect_same( 7, count( $files ), 'A broken file has nothing to add, and is done as well' );
        $clean();

        // ---- 組合太多：64 種以內原樣；超過時留總耗時最多的 56 種，其餘依決定合併
        $many = static function ( int $count ): array {
            $counters = [];
            for ( $index = 1; $index <= $count; $index++ ) {
                $counters[ 'c' . $index . '|miss|2xx|' . ( $index % 2 ? 'admit' : 'gover' ) ] = [ 1, $index * 10, 1, $index ];
            }
            return $counters;
        };
        $counter( '2026121901-g0.json', [ 'n' => $many( 64 ) ] );
        expect_same( $many( 64 ), Stats::mergeCounters( $empty, $dir, $utc( 12 ) )[0]['days']['2026-12-19']['n'], 'Keep 64 combinations as they are' );
        $counter( '2026121901-g0.json', [ 'n' => $many( 70 ) ] );
        $folded = Stats::mergeCounters( $empty, $dir, $utc( 12 ) )[0]['days']['2026-12-19']['n'];
        // 最少的 14 種（c1～c14）：單數是 admit（1+3+…+13=49），雙數是 gover（2+4+…+14=56）。
        expect_same( [ 58, [ 1, 700, 1, 70 ], [ 1, 150, 1, 15 ], false, [ 7, 490, 7, 13 ], [ 7, 560, 7, 14 ] ], [ count( $folded ), $folded['c70|miss|2xx|gover'], $folded['c15|miss|2xx|admit'],
            isset( $folded['c14|miss|2xx|gover'] ), $folded['*|*|*|admit'], $folded['*|*|*|gover'] ], 'Merge the combinations that took the least time' );
        // 再併 c1～c10：共 68 種，合併過的兩列也在最多的 56 種裡，這次併進去的是 c16、c15 與 c1～c10。
        $again = $empty;
        $again['days']['2026-12-19'] = array_replace( $blank, [ 'n' => $folded ] );
        $counter( '2026121901-g0.json', [ 'n' => $many( 10 ) ] );
        $folded = Stats::mergeCounters( $again, $dir, $utc( 12 ) )[0]['days']['2026-12-19']['n'];
        expect_same( [ 56, 80, 24850 + 550, [ 13, 490 + 150 + 250, 13, 15 ] ], [ count( $folded ), array_sum( array_column( $folded, 0 ) ), array_sum( array_column( $folded, 1 ) ), $folded['*|*|*|admit'] ],
            'Nothing is lost when merging again' );
        $clean();

        // ---- 彙總：先存再刪
        $counter( '2026121901-g0.json', $one );
        $GLOBALS['database_down'] = true;
        Stats::roll( $dir, null, $utc( 12 ) );
        expect_same( [ [ '2026121901-g0.json' ], false ], [ $names(), isset( $GLOBALS['options'][ Guard::STATS_OPTION ] ) ], 'Keep the counters when the statistics cannot be saved' );
        unset( $GLOBALS['database_down'] );
        $GLOBALS['unlink_fails'] = true;
        $GLOBALS['cache_deletes'] = [];
        Stats::roll( $dir, null, $utc( 12 ) );
        unset( $GLOBALS['unlink_fails'] );
        expect_same( [ 'options:' . Guard::STATS_OPTION ], $GLOBALS['cache_deletes'], 'Start from what is in the database' );
        expect_same( [ [ '2026121901-g0.json' ], 1 ], [ $names(), $saved()['days']['2026-12-19']['n']['anon|miss|2xx|admit'][0] ], 'A file that cannot be deleted stays' );
        // 清空：關閉觀察時併掉的這一小時，重新開啟後會接著寫同一個檔案；舊的數字留著就會再算一次。
        expect_same( '', file_get_contents( $dir . '/cnt/2026121901-g0.json' ), 'Nothing counted is left in a file that stays' );
        Stats::roll( $dir, null, $utc( 12, 0, 1 ) );
        expect_same( [ [], 1, false, $utc( 12, 0, 1 ) ], [ $names(), $saved()['days']['2026-12-19']['n']['anon|miss|2xx|admit'][0], $GLOBALS['autoload'][ Guard::STATS_OPTION ], $saved()['t'] ],
            'Count a file once even when it could not be deleted' );
        // 存好之後、刪掉檔案之前中斷：下一次只刪，不再算一次；時間不夠、還沒輪到的檔案留著記號。內容變了的是新的檔案。
        unset( $GLOBALS['options'][ Guard::STATS_OPTION ] );
        $three = [ '2026121901-g0.json', '2026121901-g1.json', '2026121902-g0.json' ];
        foreach ( $three as $name ) {
            $counter( $name, $one );
        }
        $GLOBALS['interrupted'] = true;
        try {
            Stats::roll( $dir, null, $utc( 12 ) );
            $end = 'returned';
        } catch ( RuntimeException $error ) {
            $end = $error->getMessage();
        }
        unset( $GLOBALS['interrupted'] );
        $total = static fn (): int => $saved()['days']['2026-12-19']['n']['anon|miss|2xx|admit'][0];
        expect_same( [ 'Interrupted.', 3, $three ], [ $end, $total(), $names() ], 'Interrupted after saving: the files are still there' );
        $GLOBALS['micro'] = [ 1.0, 9.0 ];
        Stats::roll( $dir, null, $utc( 12 ), 8.0 );
        expect_same( [ 3, array_slice( $three, 1 ) ], [ $total(), $names() ], 'The next rollup deletes a counted file without counting it again' );
        $counter( $three[1], [ 'n' => [ 'anon|miss|2xx|admit' => [ 5, 10, 5, 10 ] ] ] );
        Stats::roll( $dir, null, $utc( 12 ) );
        expect_same( [ 8, [] ], [ $total(), $names() ], 'A file that was not reached is still known as counted, and a changed file is new' );
        // 剛併完就刪掉的檔案，同一個小時又寫了一份內容一模一樣的（關閉觀察又馬上打開）：修改時間不同，算新的。
        $counter( $three[2], $one );
        touch( $dir . '/cnt/' . $three[2], $utc( 12 ) );
        expect_same( true, isset( $saved()['done'][ $three[2] ] ), 'The last rollup remembers the file it deleted' );
        Stats::roll( $dir, null, $utc( 12 ) );
        expect_same( [ 9, [] ], [ $total(), $names() ], 'A new file with the same name and content counts' );
        Stats::roll( $dir, null, $utc( 12 ) );
        expect_same( [], $saved()['done'], 'Forget the files that are gone' );

        // ---- 關閉觀察時的最後一次：還沒結束的這一小時也併（平常等到結束兩分鐘之後）
        unset( $GLOBALS['options'][ Guard::STATS_OPTION ] );
        foreach ( [ '2026121911-g0.json', '2026121912-g0.json', '2026121912-over.json', '2026121914-g0.json' ] as $name ) {
            $counter( $name, $one );
        }
        Stats::roll( $dir, null, $utc( 12, 30 ), 99.0 * time() );
        expect_same( [ 1, 3 ], [ $total(), count( $names() ) ], 'While observing, the current hour waits' );
        Stats::roll( $dir, null, $utc( 12, 30 ), 99.0 * time(), true );
        expect_same( [ 3, [ '2026121914-g0.json' ] ], [ $total(), $names() ], 'The last rollup takes the current hour, but nothing from the future' );
        $clean();

        // ---- 排程的彙總（沒有時間上限）另外記下時間；打開分頁時的彙總只更新 t
        unset( $GLOBALS['options'][ Guard::STATS_OPTION ] );
        Stats::roll( $dir, null, $utc( 12 ), 99.0 * time() );
        expect_same( [ $utc( 12 ), 0 ], [ $saved()['t'], $saved()['h'] ], 'A rollup from the settings page is not the hourly job' );
        Stats::roll( $dir, null, $utc( 13 ) );
        Stats::roll( $dir, null, $utc( 14 ), 99.0 * time() );
        expect_same( [ $utc( 14 ), $utc( 13 ) ], [ $saved()['t'], $saved()['h'] ], 'Remember when the hourly job last ran' );
        unset( $GLOBALS['options'][ Guard::STATS_OPTION ] );

        // ---- 保留 30 天（12 月 20 日往前到 11 月 21 日），碰到上限的紀錄最多 200 筆
        $now = $utc( 18 );
        $old = $empty;
        foreach ( [ '2026-12-21', '2026-12-20', '2026-11-20', '2026-11-21' ] as $date ) {
            $old['days'][ $date ] = $blank;
        }
        $old['limits'] = [ [ $now - 2592001, $now - 2592000, 1, 1, 'too old' ], [ $now - 2592001, $now - 2591999, 1, 2, 'kept' ] ];
        $GLOBALS['options'][ Guard::STATS_OPTION ] = json_encode( $old );
        Stats::roll( $dir, null, $now );
        expect_same( [ [ '2026-11-21', '2026-12-20' ], [ 2 ] ], [ array_keys( $saved()['days'] ), array_column( $saved()['limits'], 3 ) ], 'Keep 30 days' );
        $old['limits'] = array_map( static fn ( int $index ): array => [ $now - 10, $now - 5, 1, $index, '' ], range( 1, 201 ) );
        $GLOBALS['options'][ Guard::STATS_OPTION ] = json_encode( $old );
        Stats::roll( $dir, null, $now );
        expect_same( [ 200, 2, 201 ], [ count( $saved()['limits'] ), $saved()['limits'][0][3], $saved()['limits'][199][3] ], 'Keep the latest 200 limit events' );

        // ---- 對帳：上次讀數在 $at（10 次），這次在一小時後；時間都寫成 $at 之後的秒數
        $at = $utc( 12 );
        /** incidents.tsv 的一行：時間、流水號（0 是沒拍成）、碰到上限的次數（null 是沒有 FPM 狀態）、各類別的數目。 */
        $incident = static fn ( float $after, int $number, ?int $reached, string $classes = '-' ): string => implode( "\t", [ (int) ( ( $at + $after ) * 1000 ), $number ?: '-', 'full', $number ? 'ok' : 'rate',
            0, 8, 8, $reached ?? '-', 8, 7, $number ? 8 : '-', $classes ] ) . "\n";
        // 一行紀錄有壞掉的位元組（寫到一半）：統計照樣存得了。
        file_put_contents( $dir . '/incidents.tsv', $incident( 5, 1, 11, "anon=\xe8\xa8" ) );
        $GLOBALS['options'][ Guard::STATS_OPTION ] = json_encode( [ 'fpm' => [ $at, 10, 0 ] ] + $empty );
        Stats::roll( $dir, [ 'max-children-reached' => 11 ], $at + 60 );
        expect_same( [ $at + 60, "anon=\u{fffd}" ], [ $saved()['t'], $saved()['limits'][0][4] ], 'Save the statistics in spite of a broken line' );
        $reconcile = static function ( array $lines, int $reached, int $start = -5000, array $older = [], int $last = 0, int $master = -5000 ) use ( $dir, $empty, $at ): array {
            file_put_contents( $dir . '/incidents.tsv', implode( '', $lines ) );
            file_put_contents( $dir . '/incidents.tsv.1', implode( '', $older ) );
            $stats = Stats::reconcile( [ 'fpm' => [ $at + $last, 10, $at + $master ] ] + $empty, $dir, [ 'max-children-reached' => $reached, 'start-time' => $at + $start ], $at + 3600 );
            expect_same( [ $at + 3600, $reached, $at + $start ], $stats['fpm'], 'Remember this reading' );
            return array_map( static fn ( array $row ): array => [ $row[0] - $at, $row[1] - $at, $row[2], $row[3], $row[4] ], $stats['limits'] );
        };
        expect_same( $empty, Stats::reconcile( $empty, $dir, null, $at ), 'Nothing to compare without a reading' );
        expect_same( [], $reconcile( [ $incident( 10, 1, 12 ) ], 12, -5000, [], - $at ), 'The first reading is only remembered' );
        expect_same( [], $reconcile( [ $incident( 10, 1, 10 ) ], 10 ), 'No increase' );
        expect_same( [ [ 0, 3600, 3, 0, '' ] ], $reconcile( [], 13 ), 'An increase that no snapshot saw' );
        expect_same( [ [ 0, 1000, 1, 5, 'tele=6,anon=2' ] ], $reconcile( [ $incident( 1000, 5, 11, 'tele=6,anon=2' ) ], 11 ), 'The snapshot that saw the increase' );
        expect_same( [ [ 0, 1000, 1, 5, 'anon=8' ], [ 1000, 3600, 2, 0, '' ] ], $reconcile( [ $incident( 1000, 5, 11, 'anon=8' ) ], 13 ), 'Another increase after the last snapshot' );
        expect_same( [ [ 3300, 3600, 1, 4, 'x=1' ] ], $reconcile( [ $incident( 3300, 4, 10, 'x=1' ) ], 11 ), 'A snapshot up to five minutes away' );
        expect_same( [ [ 3299, 3600, 1, 0, '' ] ], $reconcile( [ $incident( 3299, 4, 10, 'x=1' ) ], 11 ), 'A snapshot more than five minutes away is something else' );
        expect_same( [ [ 800, 1000, 1, 6, 'after' ] ], $reconcile( [ $incident( 800, 4, 10, 'before' ), $incident( 1000, 0, 11 ), $incident( 1100, 6, 11, 'after' ) ], 11 ), 'The nearest snapshot comes after' );
        expect_same( [ [ 950, 1000, 1, 4, 'before' ] ], $reconcile( [ $incident( 950, 4, 10, 'before' ), $incident( 1000, 0, 11 ), $incident( 1100, 6, 11, 'after' ) ], 11 ), 'The nearest snapshot comes before' );
        expect_same( [ [ 900, 1000, 1, 4, 'before' ] ], $reconcile( [ $incident( 900, 4, 10, 'before' ), $incident( 1000, 0, 11 ), $incident( 1100, 6, 11, 'after' ) ], 11 ), 'At the same distance, the one before the increase' );
        expect_same( [ [ 0, 100, 2, 0, '' ], [ 100, 200, 3, 0, '' ] ], $reconcile( [ $incident( 100, 0, 12 ), $incident( 200, 0, 15 ) ], 15 ), 'Lines without a snapshot are readings as well' );
        expect_same( [ [ 0, 200, 1, 3, 'y=1' ] ], $reconcile( [ $incident( 150, 3, null, 'y=1' ), $incident( 200, 0, 11 ) ], 11 ), 'A snapshot without PHP-FPM status is no reading' );
        // 兩個程序同時寫，後寫的讀數比較舊（11 之後又出現 10）：不看，也不會再算一次。
        expect_same( [ [ 0, 100, 1, 0, '' ], [ 101, 300, 1, 0, '' ] ], $reconcile( [ $incident( 100, 0, 11 ), $incident( 100.2, 0, 10 ), $incident( 101, 0, 11 ), $incident( 300, 0, 12 ) ], 12 ), 'Skip a reading that arrived late' );
        expect_same( [ [ 100, 3600, 1, 0, '' ] ], $reconcile( [ $incident( 100, 0, 10 ), $incident( 99, 0, 10 ) ], 11 ), 'The time never goes back' );
        // FPM 在 2000 秒時重新啟動：之前的增加照舊的次數算，之後從 0 算起。
        expect_same( [ [ 0, 500, 2, 0, '' ], [ 2000, 2500, 1, 0, '' ], [ 2500, 3600, 3, 0, '' ] ], $reconcile( [ $incident( 500, 0, 12 ), $incident( 2500, 0, 1 ) ], 4, 2000 ), 'Start from zero when PHP-FPM restarts' );
        expect_same( [ [ 2000, 2000, 12, 0, '' ] ], $reconcile( [ $incident( 2000, 0, 12 ) ], 12, 2000 ), 'A reading in the second of the restart' );
        expect_same( [ [ 2000, 3600, 12, 0, '' ] ], $reconcile( [], 12, 2000 ), 'Count everything since the restart' );
        expect_same( [], $reconcile( [], 0, 2000 ), 'A restart by itself is no event' );
        // 另一個 PHP-FPM：啟動時間不同，又不晚於上次讀數（不是重新啟動）。次數是它自己的，不能和上次的比。
        expect_same( [], $reconcile( [ $incident( 500, 1, 60 ) ], 77, -6000 ), 'The numbers of another PHP-FPM, started earlier' );
        expect_same( [], $reconcile( [ $incident( 500, 1, 60 ) ], 77, -1 ), 'The numbers of another PHP-FPM, started later' );
        expect_same( [ [ 0, 3600, 12, 0, '' ] ], $reconcile( [], 12, 0 ), 'A restart in the second of the last reading' );
        expect_same( [ [ 2000, 3600, 2, 0, '' ] ], $reconcile( [ $incident( 2500, 3, null ) ], 2, 2000 ), 'After a restart as well, a line without PHP-FPM status is no reading' );
        expect_same( [], $reconcile( [ $incident( 0, 0, 12 ), $incident( -5, 0, 13 ), $incident( 3601, 0, 14 ) ], 10 ), 'Only lines after the last reading, up to now' );
        expect_same( [ [ 90, 100, 1, 9, 'z=1' ] ], $reconcile( [ $incident( 200, 0, 11 ) ], 11, -5000, [ $incident( 90, 9, 10, 'z=1' ), $incident( 100, 0, 11 ) ] ), 'Read the rotated file first' );
        expect_same( [ [ 0, 4, 1, 8, 'earlier' ] ], $reconcile( [ $incident( -295, 8, 10, 'earlier' ), $incident( 4, 0, 11 ) ], 11 ), 'A snapshot from before the last reading' );
        expect_same( [ [ 0, 3600, 1, 0, '' ] ], $reconcile( [ "broken line\n", $incident( 3600, 0, 11 ) ], 11 ), 'Skip broken lines' );
        expect_same( 200, strlen( $reconcile( [ $incident( 5, 1, 11, str_repeat( 'c', 300 ) ) ], 11 )[0][4] ), 'Limit the length of the classes' );
        expect_same( [ [ 1, 2, 3, 0, 'kept' ], [ $at, $at + 3600, 1, 0, '' ] ], Stats::reconcile( [ 'fpm' => [ $at, 10, 0 ], 'limits' => [ [ 1, 2, 3, 0, 'kept' ] ] ] + $empty, $root, [ 'max-children-reached' => '11' ], $at + 3600 )['limits'],
            'Add to the earlier events' );
        $clean();

        // ---- 請求紀錄
        $now = $utc( 12 );
        $line = static fn ( array $row ): string => implode( "\t", array_replace( array_fill_keys( Early::LOG_COLUMNS, '-' ), [ 'r' => 'miss', 'src' => 'aaaaaaaa', 'st' => 'pub' ], $row, [ 't' => ( $row['t'] ?? $now - 60 ) * 1000 ] ) ) . "\n";
        $scan = static function ( array $rows ) use ( $dir, $line, $now ): array {
            file_put_contents( $dir . '/log-0.tsv', implode( '', array_map( $line, $rows ) ) );
            return Stats::scanLogs( $dir, $now );
        };
        $cron = [ 'r' => 'cron', 'st' => 'priv', 'ip' => '10.0.0.5', 'src' => 'cccccccc' ];
        $GLOBALS['suppressed'] = [];
        expect_same( [ [], [ 0, 0, 0 ] ], Stats::scanLogs( $dir, $now ), 'No log yet' );
        Stats::reconcile( [ 'fpm' => [ $at, 10, 0 ] ] + $empty, $dir, [ 'max-children-reached' => 10 ], $at + 60 );
        Stats::mergeCounters( $empty, $root, $now );
        expect_same( [], $GLOBALS['suppressed'], 'Nothing to read is no warning, not even a suppressed one' );
        expect_same( [ [ '10.0.0.5' => [ 3, $now - 10 ], '127.0.0.1' => [ 1, $now - 60 ] ], [ 0, 0, 0 ] ],
            $scan( [ [ 't' => $now - 20 ] + $cron, [ 't' => $now - 10 ] + $cron, [ 't' => $now - 30 ] + $cron, [ 'st' => 'lo', 'ip' => '127.0.0.1' ] + $cron, [ 'st' => 'pub', 'ip' => '-' ] + $cron ] ), 'Count the calls of wp-cron.php from inside' );
        expect_same( [ '10.0.0.5' => [ 3, $now - 60 ] ], $scan( array_map( static fn ( string $flags ): array => [ 'fl' => $flags ] + $cron, [ 'S', 'C', 'L', 'Y', 'CLQ', 'Q', 'HX', 'N' ] ) )[0], 'A call with a cookie is a visitor' );
        expect_same( [ [ '10.0.0.5' => [ 2, $now ] ], [ 1, 1, 0 ] ], $scan( [ [ 't' => $now - 86400 ] + $cron, [ 't' => $now - 86399 ] + $cron, [ 't' => $now ] + $cron, [ 't' => $now + 1 ] + $cron, [ 't' => $now - 86400 ], [ 't' => $now - 86399 ], [ 't' => $now + 1 ] ] ),
            'Only the last 24 hours' );
        expect_same( [ 6, 5, 3 ], $scan( [ [ 'src' => '1' ], [ 'src' => '1' ], [ 'src' => '2', 'st' => 'cf' ], [ 'src' => '3', 'st' => 'priv' ], [ 'src' => '4', 'st' => 'lo' ], [ 'src' => '5', 'st' => '-' ], $cron ] )[1], 'Count the different sources' );
        file_put_contents( $dir . '/log-1.tsv', $line( [ 'src' => 'one' ] ) . "short\tline\n" . rtrim( $line( [ 'src' => 'two' ] ), "\n" ) );
        file_put_contents( $dir . '/log-2.tsv', $line( [ 'src' => 'three' ] ) . rtrim( $line( [] ), "\n" ) . "\textra\n" );
        expect_same( [ 4, 4, 0 ], $scan( [ [ 'src' => 'zero' ] ] )[1], 'Read the rotated logs, and skip broken lines' );
        foreach ( [ [ [ 99, 3, 3 ], false ], [ [ 100, 3, 3 ], true ], [ [ 5000, 1, 1 ], true ], [ [ 100, 4, 2 ], false ], [ [ 100, 5, 3 ], true ], [ [ 100, 300, 1 ], false ], [ [ 0, 0, 0 ], false ] ] as [ $proxy, $expected ] ) {
            expect_same( $expected, Stats::behindProxy( [ 'proxy' => $proxy ] + $empty ), 'Behind a proxy: ' . implode( ',', $proxy ) );
        }
        $clean();

        // ---- 時間上限：每個檔案之前看一次，到了就停；沒併的檔案留到下一次
        foreach ( [ 0, 1, 2 ] as $slot ) {
            $counter( '2026121910-g' . $slot . '.json', [ 'n' => [ 'anon|miss|2xx|admit' => [ 10 ** $slot, 1, 1, 1 ] ] ] );
        }
        $count = static fn ( array $stats ): int => $stats['days']['2026-12-19']['n']['anon|miss|2xx|admit'][0] ?? 0;
        $GLOBALS['micro'] = [ 7.0, 7.9, 8.0 ];
        [ $stats, $files ] = Stats::mergeCounters( $empty, $dir, $utc( 12 ), 8.0 );
        expect_same( [ 11, [ '2026121910-g0.json', '2026121910-g1.json' ], [] ], [ $count( $stats ), array_map( 'basename', $files ), $GLOBALS['micro'] ], 'Stop at the deadline' );
        unset( $GLOBALS['options'][ Guard::STATS_OPTION ] );
        $GLOBALS['micro'] = [ 1.0, 9.0 ];
        Stats::roll( $dir, null, $utc( 12 ), 8.0 );
        expect_same( [ 1, [ '2026121910-g1.json', '2026121910-g2.json' ] ], [ $count( $saved() ), $names() ], 'A rollup that runs out of time keeps the rest for the next one' );
        Stats::roll( $dir, null, $utc( 12 ) );
        expect_same( [ 111, [] ], [ $count( $saved() ), $names() ], 'and the next one adds only the rest' );

        // ---- 百分位數：那一格的上限；最後一格沒有上限
        foreach ( [ [ [ 0, 0, 0 ], 0.5, 0 ], [ [], 0.5, 0 ], [ [ 1, 0, 0 ], 0.5, 8 ], [ [ 1, 1, 0 ], 0.5, 8 ], [ [ 1, 1, 0 ], 0.99, 16 ], [ [ 1, 2, 0 ], 0.5, 16 ], [ [ 99, 1, 0 ], 0.99, 8 ],
            [ [ 98, 2, 0 ], 0.99, 16 ], [ [ 98, 0, 2 ], 0.99, PHP_INT_MAX ], [ [ 0, 0, 5 ], 0.5, PHP_INT_MAX ], [ [ 0, 3, 0 ], 0.0, 16 ], [ [ 0, 0, 0, 4, 0 ], 0.5, 64 ] ] as [ $histogram, $share, $expected ] ) {
            expect_same( $expected, Stats::percentile( $histogram, 8, $share ), 'Percentile ' . $share . ' of ' . implode( ',', $histogram ) );
        }
        // 防護的成本：網站時區的今天（12-20，UTC 還是 19 日）與昨天，更早的不算。
        $at = $utc( 17 );
        $cost = static fn ( array $days ): array => Stats::cost( [ 'days' => array_map( static fn ( array $gu ): array => [ 'gu' => $gu + array_fill( 0, 11, 0 ) ] + $blank, $days ) ] + $empty, $at );
        expect_same( [ 0, 0 ], Stats::cost( $empty, $at ), 'No cost yet' );
        expect_same( [ 0, 0 ], $cost( [ '2026-12-18' => [ 5 => 100 ], '2026-12-21' => [ 5 => 100 ] ] ), 'Other days do not count' );
        expect_same( [ 32, 1024 ], $cost( [ '2026-12-18' => [ 9 => 900 ], '2026-12-19' => [ 2 => 60, 4 => 30 ], '2026-12-20' => [ 3 => 8, 7 => 2 ] ] ), 'Add up today and yesterday' );
        expect_same( [ 4096, PHP_INT_MAX ], $cost( [ '2026-12-20' => [ 9 => 9, 10 => 1 ] ] ), 'The last bucket has no upper limit' );
        // 碰到上限的次數：發現的時間在 $since 之後的才算；從最早的那一段開始算起；附近有沒有快照。
        $limits = [ 'limits' => [ [ 10, 100, 5, 0, '' ], [ 90, 101, 3, 7, 'anon=1' ], [ 101, 200, 1, 0, '' ] ] ] + $empty;
        expect_same( [ [ 4, 90, true ], [ 1, 101, false ], [ 0, 0, false ], [ 9, 10, true ], [ 0, 0, false ] ], [ Stats::limitHits( $limits, 100 ), Stats::limitHits( $limits, 101 ), Stats::limitHits( $limits, 200 ),
            Stats::limitHits( $limits, 0 ), Stats::limitHits( $empty, 0 ) ], 'Count how often the limit was reached' );

        // ---- 狀態的文字：固定的英文，時間是網站時區
        $at = $utc( 10, 30 );
        $idle = [ 'mode' => 'off', 'stopped' => false, 'early' => false, 'recording' => false, 'directory' => '', 'problem' => 'location', 'free' => null, 'rev' => 0, 'written' => 0, 'workers' => 0,
            'source' => '', 'manual' => 0, 'reported' => 0, 'seen' => 0, 'fpm' => null, 'unsafe' => false, 'cron' => [], 'stats' => $empty, 'late' => false, 'error' => null, 'reader' => null ];
        expect_same( [ 'ys-cache: 0.0.0-guard-test', 'php: ' . PHP_VERSION . ' (cli)', 'time: 2026-12-19 18:30:00 +08:00', 'observation: off', 'early cache: not running, so nothing is recorded',
            'recording: no', 'folder: none (no writable storage outside the website folder)', 'config: none', 'workers: unknown, entered 0, reported by php-fpm 0, seen at once 0', 'php-fpm: no status',
            'worker limit reached in the last 24 hours: no', 'cost per request: no data', 'behind a proxy: no sign (0, 0, 0)', 'internal cron: none', 'last rollup: never, by the hourly job: never', 'guard error: none',
            'reader error: none' ], Stats::statusLines( $idle, $at ), 'The status of a site without observation' );
        $error = [ 't' => $utc( 9 ), 'class' => 'TypeError', 'message' => "two\nlines\t here", 'file' => 'x.php', 'line' => 12, 'php' => '8.1.2', 'dropin' => '' ];
        $fpm = [ 'process-manager' => 'ondemand', 'active-processes' => 4, 'total-processes' => 5, 'listen-queue' => 1, 'listen-queue-len' => 511, 'max-children-reached' => 12, 'start-time' => $utc( 8 ) ];
        $active = [ 'mode' => 'observe', 'early' => true, 'recording' => true, 'directory' => '/store-guard', 'problem' => '', 'free' => 5 * 1048576 + 1048575, 'rev' => 3, 'written' => $utc( 7 ), 'workers' => 8,
            'source' => 'seen', 'manual' => 4, 'reported' => 5, 'seen' => 6, 'fpm' => $fpm, 'cron' => [ '10.0.0.1', '10.0.0.2' ], 'error' => $error, 'reader' => [ 'class' => '' ] + $error,
            'stats' => [ 't' => $utc( 6 ), 'h' => $utc( 5 ), 'days' => [ '2026-12-19' => [ 'gu' => [ 4 => 98, 10 => 2 ] + array_fill( 0, 11, 0 ) ] + $blank ], 'limits' => [ [ 1, $at - 86400, 4, 0, '' ], [ $utc( 7 ), $at - 86399, 2, 0, '' ] ],
                'proxy' => [ 100, 5, 3 ] ] + $empty ] + $idle;
        expect_same( [ 'observation: on', 'early cache: running', 'recording: yes', 'folder: /store-guard (ready, 5 MB free)', 'config: rev 3, written 2026-12-19 15:00:00 +08:00',
            'workers: 8 (seen), entered 4, reported by php-fpm 5, seen at once 6', 'php-fpm: ondemand, 4 of 5 busy, queue 1 of 511, worker limit reached 12 times since 2026-12-19 16:00:00 +08:00',
            'worker limit reached in the last 24 hours: 2 times since 2026-12-19 15:00:00 +08:00', 'cost per request: half up to 128 us, 99% over 4096 us', 'behind a proxy: probably (100, 5, 3)',
            'internal cron: 10.0.0.1, 10.0.0.2', 'last rollup: 2026-12-19 14:00:00 +08:00, by the hourly job: 2026-12-19 13:00:00 +08:00', 'guard error: 2026-12-19 17:00:00 +08:00 TypeError: two lines here (x.php:12, PHP 8.1.2)', 'reader error: 2026-12-19 17:00:00 +08:00 (no details)' ],
            array_slice( Stats::statusLines( $active, $at ), 3 ), 'The status of a site with observation' );
        expect_same( [ 'observation: stopped (guard.off)', 'recording: unknown to this user' ], array_values( array_intersect_key( Stats::statusLines( [ 'stopped' => true, 'recording' => null ] + $active, $at ), [ 3 => 1, 5 => 1 ] ) ),
            'Stopped, and seen by another user' );
        expect_same( 'php-fpm: not asked, because PHP ' . PHP_VERSION . ' can crash a worker when it is', Stats::statusLines( [ 'fpm' => null, 'unsafe' => true ] + $active, $at )[9], 'A PHP version that must not be asked' );
        expect_same( 'last rollup: 2026-12-19 14:00:00 +08:00, by the hourly job: 2026-12-19 13:00:00 +08:00 (late)', Stats::statusLines( [ 'late' => true ] + $active, $at )[14], 'The hourly job is late' );
        foreach ( [ 'link' => 'a symbolic link', 'missing' => 'does not exist', 'file' => 'not a folder', 'owner' => 'belongs to another user', 'mode' => 'other users have permissions', 'write' => 'not writable' ] as $problem => $text ) {
            expect_same( 'folder: /store-guard (' . $text . ')', Stats::statusLines( [ 'problem' => $problem, 'free' => null ] + $active, $at )[6], 'The folder: ' . $problem );
        }

        // ---- 兩端的格式一致：drop-in 端寫、這裡彙總
        $body = json_encode( [ 'v' => 1, 'rev' => 1, 'mode' => 'observe', 'workers' => 2, 'workers_src' => 'manual', 'slots' => 6, 'secret' => str_repeat( 'ab', 32 ) ], JSON_UNESCAPED_SLASHES );
        file_put_contents( $dir . '/config.json', substr( $body, 0, -1 ) . ',"hash":"' . hash( 'sha256', $body ) . '"}' );
        $clock = $utc( 10, 30 );
        set_static( 'separator', '\\' );
        set_static( 'clock', static function () use ( &$clock ): float {
            return (float) $clock;
        } );
        $reached = 4;
        set_static( 'fpm', static function () use ( &$reached, $utc ): array {
            return [ 'process-manager' => 'ondemand', 'start-time' => $utc( 8 ), 'listen-queue-len' => 511, 'listen-queue' => 1, 'active-processes' => 2, 'total-processes' => 2,
                'max-active-processes' => 2, 'max-children-reached' => $reached, 'procs' => [] ];
        } );
        $visit = static function ( string $exit, array $server = [] ) use ( $dir ): void {
            $_SERVER = $server + [ 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'REMOTE_ADDR' => '203.0.113.7', 'SCRIPT_NAME' => '/index.php' ];
            set_static( 'judged', false );
            set_static( 'held', [] );
            Early::admit( $dir, $exit, null, [ 'host' => 'store.example.test' ] );
            Early::flush();
        };
        $visit( 'miss' );
        $visit( 'miss', [ 'REMOTE_ADDR' => '203.0.113.8' ] );
        for ( $index = 0; $index < 3; $index++ ) {
            $visit( 'cron', [ 'REMOTE_ADDR' => '10.169.0.69', 'REQUEST_URI' => '/wp-cron.php' ] );
        }
        $clock = $utc( 10, 40 );
        $reached = 5;
        $visit( 'miss' );
        set_static( 'held', [] );
        $GLOBALS['options'][ Guard::STATS_OPTION ] = json_encode( [ 'fpm' => [ $utc( 10 ), 4, $utc( 8 ) ] ] + $empty );
        $sources = Stats::roll( $dir, [ 'max-children-reached' => 5, 'start-time' => $utc( 8 ) ], $utc( 11, 5 ) );
        $day = $saved()['days']['2026-12-19'];
        expect_same( [ [ '10.169.0.69' => [ 3, $utc( 10, 30 ) ] ], [ 3, 2, 0 ], [ 'anon|miss|0xx|admit' => 3, 'cron:priv|cron|0xx|admit' => 3 ], [ 6 ], 6, 6, 0, [] ], [ $sources, $saved()['proxy'],
            array_map( static fn ( array $row ): int => $row[0], $day['n'] ), $day['g'], array_sum( $day['d'] ), array_sum( $day['gu'] ), $day['over'], $names() ], 'Roll up what the drop-in wrote' );
        expect_same( [ [ $utc( 10, 30 ), $utc( 10, 40 ), 1, 2, 'anon=1' ] ], $saved()['limits'], 'Explain the limit with the snapshot of the drop-in' );

        // ---- 診斷包：狀態、每日統計、碰到上限、快照（由舊到新），以及三種紀錄的原文（由舊到新，第一行是欄位名稱）
        $export = static fn ( array $status ): string => implode( '', iterator_to_array( Stats::export( $status, $at ), false ) );
        $now = (string) file_get_contents( $dir . '/log-0.tsv' );
        $incidents = (string) file_get_contents( $dir . '/incidents.tsv' );
        foreach ( [ 'log-2.tsv' => "oldest\n", 'log-1.tsv' => str_repeat( 'x', 70000 ) . "\n", 'incidents.tsv.1' => "earlier\n", 'purges.tsv.1' => "purge one\n", 'purges.tsv' => "purge two\n" ] as $name => $text ) {
            file_put_contents( $dir . '/' . $name, $text );
        }
        // 快照的檔名是流水號除以 50 的餘數：內容裡的流水號才是順序。壞掉的也放進去；不是快照的檔案不算。
        file_put_contents( $dir . '/incidents/incident-1.json', '{"n":51}' );
        file_put_contents( $dir . '/incidents/incident-7.json', 'broken' );
        file_put_contents( $dir . '/incidents/.incident.tmp', '{"n":52}' );
        file_put_contents( $dir . '/incidents/incident-x.json', '{"n":53}' );
        file_put_contents( $dir . '/incidents/old-incident-3.json.bak', '{"n":54}' );
        $second = (string) file_get_contents( $dir . '/incidents/incident-2.json' );
        $status = [ 'directory' => $dir, 'stats' => Stats::load() ] + $active;
        $text = $export( $status );
        $parts = [];
        foreach ( array_slice( explode( "\n== ", "\n" . $text ), 1 ) as $part ) {
            $parts[ strstr( $part, " ==\n", true ) ] = substr( (string) strstr( $part, " ==\n" ), 4 );
        }
        expect_same( [ 'status', 'days', 'worker limit', 'snapshots', 'incidents.tsv', 'purges.tsv', 'requests' ], array_keys( $parts ), 'The parts of the diagnostics' );
        expect_same( implode( "\n", Stats::statusLines( $status, $at ) ) . "\n", $parts['status'], 'The status' );
        expect_same( '2026-12-19 ' . json_encode( $day ), explode( "\n", $parts['days'] )[1], 'One line for each day, below an explanation' );
        expect_same( json_encode( $saved()['limits'][0] ), explode( "\n", $parts['worker limit'] )[1], 'One line for each time the limit was reached' );
        expect_same( [ 'broken', $second, '{"n":51}' ], explode( "\n", trim( $parts['snapshots'] ) ), 'The snapshots, oldest first' );
        expect_same( implode( "\t", Early::INCIDENT_COLUMNS ) . "\nearlier\n" . $incidents, $parts['incidents.tsv'], 'The incidents, oldest first' );
        expect_same( "t\tscope\ttrigger\thook\tuser\tcli\npurge one\npurge two\n", $parts['purges.tsv'], 'The purges, oldest first' );
        expect_same( implode( "\t", Early::LOG_COLUMNS ) . "\noldest\n" . str_repeat( 'x', 70000 ) . "\n" . $now, $parts['requests'], 'The requests, oldest first' );
        expect_same( [ true, false, true ], [ str_contains( (string) file_get_contents( $dir . '/config.json' ), str_repeat( 'ab', 32 ) ), str_contains( $text, str_repeat( 'ab', 32 ) ),
            max( array_map( 'strlen', iterator_to_array( Stats::export( $status, $at ), false ) ) ) <= 65536 ], 'Not the secret, and the logs only in pieces' );
        $refused = $export( [ 'problem' => 'owner' ] + $status );
        expect_same( [ false, false, false, false, true ], [ str_contains( $refused, 'oldest' ), str_contains( $refused, 'purge one' ), str_contains( $refused, 'earlier' ), str_contains( $refused, '{"n":51}' ),
            str_contains( $refused, '2026-12-19 {' ) ], 'A folder that cannot be used is not read; the statistics come from the database' );
        // 下載途中有請求在輪替紀錄：下載的是開始時的內容，不多也不少（最舊的改名：Windows 上刪掉還開著的檔案，名稱要等關閉才空出來）。
        $rotated = '';
        foreach ( Stats::export( $status, $at ) as $index => $part ) {
            $rotated .= $part;
            if ( $index === 0 ) {
                rename( $dir . '/log-2.tsv', $dir . '/log-3.tsv' );
                rename( $dir . '/log-1.tsv', $dir . '/log-2.tsv' );
                rename( $dir . '/log-0.tsv', $dir . '/log-1.tsv' );
                file_put_contents( $dir . '/log-0.tsv', "newest\n" );
            }
        }
        expect_same( $text, $rotated, 'The logs may rotate during the download' );
        remove_tree( $dir . '/incidents' );
        $GLOBALS['suppressed'] = [];
        expect_same( [ true, [] ], [ str_contains( $export( $status ), "\n== snapshots ==\n\n\n== incidents.tsv ==\n" ), $GLOBALS['suppressed'] ], 'No snapshots yet' );
        foreach ( [ 'https://Store.Example.test/shop' => 'store.example.test', 'https://xn--fiq.example:8443' => 'xn--fiq.example', 'http://[2001:db8::1]' => '-2001-db8-1-' ] as $home => $host ) {
            $GLOBALS['home'] = $home;
            expect_same( 'ys-cache-guard-' . $host . '-20261219183000.txt', Stats::exportName( $at ), 'The file name of ' . $home );
        }
    } finally {
        set_static( 'held', [] );
        remove_tree( $root );
    }
    echo "Guard statistics checks passed.\n";
}
