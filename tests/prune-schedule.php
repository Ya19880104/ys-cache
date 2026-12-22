<?php
// 過期快取的定期清理事件（YSCachePrune）：排程、取消與每次執行。儲存區都是替身，只記下被呼叫的方式。這裡確認：
// - 本機 HTML 快取在用時排一個每小時的事件（只排一次），不用或停用外掛時取消。
// - 每次執行對提前快取與內嵌快取各給 2 秒的預算，內嵌快取以設定的壽命判斷。
// - 儲存區用不了（命令列是別的使用者、看到另一個暫存目錄）時什麼都不做。
// - 0.2.0-beta.8～beta.12 的 DoS 觀察模式留下的選項、排程與紀錄資料夾刪除一次；沒開過的網站什麼都不碰，不跟隨連結。
// 檔案本身的清理見 tests/prune.php。

namespace YangSheep\Cache {
    /** 測試替身：$GLOBALS['strangers'] 的路徑屬於別的使用者。 */
    function fileowner( string $path ): int {
        return in_array( $path, $GLOBALS['strangers'] ?? [], true ) ? 1002 : 1001;
    }

    /** 測試替身：$GLOBALS['links'] 的路徑當成 symlink（Windows 建立 symlink 要權限）。 */
    function is_link( string $path ): bool {
        return in_array( $path, $GLOBALS['links'] ?? [], true );
    }

    final class YSCache {
        public static function settings(): array {
            return $GLOBALS['settings'];
        }

        public static function usesLocalHtml( array $settings ): bool {
            return ! empty( $settings['enabled'] ) && empty( $settings['delegated'] );
        }
    }

    final class YSCacheEarly {
        public static function wanted( array $settings ): bool {
            return ! empty( $settings['early'] ) && YSCache::usesLocalHtml( $settings );
        }

        public static function directory(): string {
            return $GLOBALS['storage'] === '' ? '' : $GLOBALS['storage'] . '/early';
        }
    }

    final class YSCacheEarlyStore {
        public static function prune( string $directory, float $budget = 5.0 ): int {
            $GLOBALS['calls'][] = [ 'early', $directory, $budget ];
            return 3;
        }
    }

    final class YSCacheStorage {
        public static function directory(): string {
            return $GLOBALS['storage'];
        }

        public static function prune( string $directory, int $ttl, float $budget = 2.0 ): int {
            $GLOBALS['calls'][] = [ 'inline', $directory, $ttl, $budget ];
            return 5;
        }
    }
}

namespace {
    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    define( 'ABSPATH', sys_get_temp_dir() . '/' );

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
        }
    }

    $GLOBALS['actions'] = [];
    $GLOBALS['scheduled'] = [];
    $GLOBALS['cleared'] = 0;

    function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): void {
        $GLOBALS['actions'][ $hook ][] = [ $callback, $priority ];
    }
    function wp_next_scheduled( string $hook ) {
        return $GLOBALS['scheduled'][ $hook ] ?? false;
    }
    function wp_schedule_event( int $time, string $recurrence, string $hook ): bool {
        $GLOBALS['scheduled'][ $hook ] = $time;
        $GLOBALS['recurrence'][ $hook ] = $recurrence;
        return true;
    }
    function wp_clear_scheduled_hook( string $hook ): int {
        $GLOBALS['cleared']++;
        unset( $GLOBALS['scheduled'][ $hook ] );
        return 1;
    }
    $GLOBALS['options'] = [];
    function get_option( string $name, $default = false ) {
        return $GLOBALS['options'][ $name ] ?? $default;
    }
    function delete_option( string $name ): bool {
        $GLOBALS['deleted'][] = $name;
        $known = isset( $GLOBALS['options'][ $name ] );
        unset( $GLOBALS['options'][ $name ] );
        return $known;
    }

    require dirname( __DIR__ ) . '/src/YSCachePrune.php';
    use YangSheep\Cache\YSCachePrune as Prune;

    Prune::register();
    expect_same( [ [ Prune::class, 'run' ], 10 ], $GLOBALS['actions']['ys_cache_prune'][0], 'The event runs the cleanup' );
    expect_same( [ [ Prune::class, 'maintainSchedule' ], 20 ], $GLOBALS['actions']['init'][0], 'The schedule is kept up to date on init' );

    // 排程。
    $GLOBALS['settings'] = [ 'enabled' => true, 'early' => true, 'ttl_seconds' => 900 ];
    Prune::maintainSchedule();
    expect_same( true, isset( $GLOBALS['scheduled']['ys_cache_prune'] ), 'The local HTML cache in use schedules the cleanup' );
    expect_same( 'hourly', $GLOBALS['recurrence']['ys_cache_prune'], 'Once an hour' );
    $first = $GLOBALS['scheduled']['ys_cache_prune'];
    $GLOBALS['scheduled']['ys_cache_prune'] = $first - 1;
    Prune::maintainSchedule();
    expect_same( $first - 1, $GLOBALS['scheduled']['ys_cache_prune'], 'An existing schedule is left alone' );
    expect_same( 0, $GLOBALS['cleared'], 'Nothing was cancelled' );
    // 預載關閉不影響：不靠預載。提前快取關閉但本機快取在用，照樣排程。
    $GLOBALS['settings'] = [ 'enabled' => true, 'early' => false, 'preload' => false ];
    Prune::maintainSchedule();
    expect_same( 0, $GLOBALS['cleared'], 'The inline cache alone also needs the cleanup' );
    $GLOBALS['settings'] = [ 'enabled' => true, 'delegated' => true ];
    Prune::maintainSchedule();
    expect_same( [ 1, false ], [ $GLOBALS['cleared'], isset( $GLOBALS['scheduled']['ys_cache_prune'] ) ], 'Nothing is cached locally, so the cleanup is cancelled' );
    Prune::maintainSchedule();
    expect_same( 1, $GLOBALS['cleared'], 'Nothing to cancel the second time' );
    $GLOBALS['settings'] = [ 'enabled' => true ];
    Prune::maintainSchedule();
    Prune::cancel();
    expect_same( [ 2, false ], [ $GLOBALS['cleared'], isset( $GLOBALS['scheduled']['ys_cache_prune'] ) ], 'Deactivation cancels it' );

    // 執行。
    $GLOBALS['storage'] = '/store';
    $GLOBALS['calls'] = [];
    $GLOBALS['settings'] = [ 'enabled' => true, 'early' => true, 'ttl_seconds' => 900 ];
    expect_same( [ 'early' => 3, 'inline' => 5 ], Prune::run(), 'Both stores are cleaned' );
    expect_same( [ [ 'early', '/store/early', 2.0 ], [ 'inline', '/store', 900, 2.0 ] ], $GLOBALS['calls'], 'Each store gets two seconds; the inline cache uses the configured lifetime' );
    $GLOBALS['calls'] = [];
    $GLOBALS['settings'] = [ 'enabled' => true, 'early' => false, 'ttl_seconds' => 60 ];
    Prune::run();
    expect_same( [ [ 'inline', '/store', 60, 2.0 ] ], $GLOBALS['calls'], 'Without the early cache only the inline cache is cleaned' );
    $GLOBALS['calls'] = [];
    $GLOBALS['settings'] = [ 'enabled' => true, 'delegated' => true, 'early' => true ];
    Prune::run();
    expect_same( [], $GLOBALS['calls'], 'Nothing is cleaned when HTML is not cached locally' );
    $GLOBALS['settings'] = [ 'enabled' => true, 'early' => true, 'ttl_seconds' => 900 ];
    $GLOBALS['storage'] = '';
    Prune::run();
    expect_same( [], $GLOBALS['calls'], 'A command line that cannot use the web storage touches nothing' );

    // 拿掉的 DoS 觀察模式（0.2.0-beta.8～beta.12）：開過的網站留下七個選項、每小時的事件與儲存區旁的紀錄資料夾。
    $root = sys_get_temp_dir() . '/ys-cache-prune-schedule-' . bin2hex( random_bytes( 4 ) );
    $folder = $root . '/store-guard';
    $leftovers = static function () use ( $folder ): array {
        clearstatcache();
        return [ array_keys( $GLOBALS['options'] ), array_keys( $GLOBALS['scheduled'] ), file_exists( $folder ) ];
    };
    $guard = [ 'ys_cache_guard', 'ys_cache_guard_rev', 'ys_cache_guard_state', 'ys_cache_guard_secret', 'ys_cache_guard_runtime', 'ys_cache_guard_learned', 'ys_cache_guard_stats' ];
    mkdir( $root . '/store', 0700, true );
    try {
        mkdir( $folder . '/cnt', 0700, true );
        foreach ( [ 'config.json', 'purges.tsv', 'cnt/2026122100-g0.json' ] as $file ) {
            file_put_contents( $folder . '/' . $file, 'x' );
        }
        $GLOBALS['scheduled'] = [ 'ys_cache_prune' => 1, 'ys_cache_guard_hourly' => 2 ];
        $GLOBALS['storage'] = $root . '/store';
        $GLOBALS['options'] = [ 'ys_cache_web_store' => 'x' ];
        Prune::run();
        expect_same( [ [ 'ys_cache_web_store' ], [ 'ys_cache_prune', 'ys_cache_guard_hourly' ], true ], $leftovers(), 'Without the setting nothing is touched' );
        $GLOBALS['options'] += array_fill_keys( $guard, [ 'mode' => 'observe' ] );
        $GLOBALS['storage'] = '';
        Prune::run();
        expect_same( [ [ 'ys_cache_web_store', ...$guard ], [ 'ys_cache_prune', 'ys_cache_guard_hourly' ], true ], $leftovers(), 'A command line that cannot use the web storage leaves it to the next run' );
        $GLOBALS['storage'] = $root . '/store';
        $GLOBALS['strangers'] = [ $folder ];
        Prune::run();
        expect_same( [ [ 'ys_cache_web_store' ], [ 'ys_cache_prune' ], 3 ], [ ...array_slice( $leftovers(), 0, 2 ), count( glob( $folder . '/{,*/}*.{json,tsv}', GLOB_BRACE ) ) ], 'A folder of another user is not ours' );
        $GLOBALS['strangers'] = [];
        // 連結只刪掉連結本身，不走進它指向的地方：紀錄資料夾本身是連結，或裡面有連結。
        foreach ( [ [ $folder, 3 ], [ $folder . '/cnt', 1 ] ] as [ $link, $left ] ) {
            $GLOBALS['options']['ys_cache_guard'] = [ 'mode' => 'observe' ];
            $GLOBALS['links'] = [ $link ];
            Prune::run();
            expect_same( $left, count( glob( $folder . '/{,*/}*.{json,tsv}', GLOB_BRACE ) ), 'A link is not followed: ' . basename( $link ) );
        }
        $GLOBALS['links'] = [];
        $GLOBALS['options'] += array_fill_keys( $guard, [ 'mode' => 'observe' ] );
        $GLOBALS['scheduled']['ys_cache_guard_hourly'] = 2;
        $GLOBALS['deleted'] = [];
        Prune::run();
        expect_same( [ [ 'ys_cache_web_store' ], [ 'ys_cache_prune' ], false ], $leftovers(), 'The options, the hourly event and the folder are removed' );
        expect_same( 'ys_cache_guard', end( $GLOBALS['deleted'] ), 'The setting goes last: a run that stops halfway is repeated' );
        expect_same( true, is_dir( $root . '/store' ), 'The cache storage stays' );
        // 只有選項、沒有資料夾（開過又關掉）；資料夾的位置是檔案時（不是我們的）不動它。
        $GLOBALS['options']['ys_cache_guard'] = [ 'mode' => 'off' ];
        Prune::run();
        expect_same( [ [ 'ys_cache_web_store' ], [ 'ys_cache_prune' ], false ], $leftovers(), 'Only the setting is left' );
        file_put_contents( $folder, 'x' );
        $GLOBALS['options']['ys_cache_guard'] = [ 'mode' => 'off' ];
        Prune::run();
        expect_same( [ [ 'ys_cache_web_store' ], [ 'ys_cache_prune' ], true ], $leftovers(), 'A file at that place is not ours' );
    } finally {
        foreach ( [ '/store-guard/cnt/2026122100-g0.json', '/store-guard/purges.tsv', '/store-guard/config.json', '/store-guard' ] as $file ) {
            is_file( $root . $file ) && unlink( $root . $file );
        }
        foreach ( [ '/store-guard/cnt', '/store-guard', '/store', '' ] as $path ) {
            is_dir( $root . $path ) && rmdir( $root . $path );
        }
    }

    echo "Prune schedule tests passed.\n";
}
