<?php
// 過期快取的定期清理事件（YSCachePrune）：排程、取消與每次執行。儲存區都是替身，只記下被呼叫的方式。這裡確認：
// - 本機 HTML 快取在用時排一個每小時的事件（只排一次），不用或停用外掛時取消。
// - 每次執行對提前快取與內嵌快取各給 2 秒的預算，內嵌快取以設定的壽命判斷。
// - 儲存區用不了（命令列是別的使用者、看到另一個暫存目錄）時什麼都不做。
// - 0.2.0-beta.8～beta.12 的 DoS 觀察模式留下的選項、排程與紀錄資料夾：更新後第一個進到 WordPress 的網頁請求就刪除，不管本機快取有沒有在用；
//   停用外掛時也刪。沒開過的網站什麼都不碰，不跟隨連結。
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

    /** 重新讀取排程清單（tests/cron-list.php 驗證）。 */
    final class YSCacheCatchUp {
        public static function reloadSchedule(): bool {
            return true;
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

    /** 測試替身：這個程序的使用者（Windows 沒有 posix，下面另外定義全域函式讓 function_exists() 成立）。 */
    function posix_geteuid(): int {
        return 1001;
    }

    final class YSCacheStorage {
        public static function directory(): string {
            return $GLOBALS['storage'];
        }

        public static function location(): string {
            return $GLOBALS['storage'];
        }

        public static function commandLine(): bool {
            return $GLOBALS['cli'] ?? false;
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
    // 選項資料表，與持久性物件快取裡的副本（$GLOBALS['cached']；沒有物件快取時是 null）。
    $GLOBALS['options'] = [];
    $GLOBALS['cached'] = null;
    function wp_load_alloptions(): array {
        return array_map( 'serialize', $GLOBALS['cached'] ?? $GLOBALS['options'] );
    }
    function wp_using_ext_object_cache(): bool {
        return $GLOBALS['cached'] !== null;
    }
    $GLOBALS['dropped'] = 0;
    function wp_cache_delete( string $key, string $group = '' ): bool {
        if ( [ $key, $group ] === [ 'alloptions', 'options' ] ) {
            $GLOBALS['cached'] = null;
            $GLOBALS['dropped']++;
        }
        return true;
    }
    if ( ! function_exists( 'posix_geteuid' ) ) {
        function posix_geteuid(): int {
            return 1001;
        }
    }
    /** 與 WordPress 相同：資料表裡沒有這個選項時直接返回，不碰物件快取。 */
    function delete_option( string $name ): bool {
        $GLOBALS['deleted'][] = $name;
        if ( ! isset( $GLOBALS['options'][ $name ] ) ) {
            return false;
        }
        unset( $GLOBALS['options'][ $name ], $GLOBALS['cached'][ $name ] );
        return true;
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
    expect_same( false, isset( $GLOBALS['scheduled']['ys_cache_prune'] ), 'Deactivation cancels it' );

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
        $GLOBALS['settings'] = [ 'enabled' => true ];
        $GLOBALS['scheduled'] = [ 'ys_cache_prune' => 1, 'ys_cache_guard_hourly' => 2 ];
        $GLOBALS['storage'] = $root . '/store';
        $GLOBALS['options'] = [ 'ys_cache_web_store' => 'x' ];
        Prune::maintainSchedule();
        expect_same( [ [ 'ys_cache_web_store' ], [ 'ys_cache_prune', 'ys_cache_guard_hourly' ], true ], $leftovers(), 'Without the setting nothing is touched' );
        $GLOBALS['options'] += array_fill_keys( $guard, [ 'mode' => 'observe' ] );
        $GLOBALS['cli'] = true;
        Prune::maintainSchedule();
        expect_same( [ [ 'ys_cache_web_store', ...$guard ], [ 'ys_cache_prune', 'ys_cache_guard_hourly' ], true ], $leftovers(),
            'A command line may not see the web storage, so it leaves it to the next web request' );
        $GLOBALS['cli'] = false;
        $GLOBALS['strangers'] = [ $folder ];
        Prune::maintainSchedule();
        expect_same( [ [ 'ys_cache_web_store' ], [ 'ys_cache_prune' ], 3 ], [ ...array_slice( $leftovers(), 0, 2 ), count( glob( $folder . '/{,*/}*.{json,tsv}', GLOB_BRACE ) ) ], 'A folder of another user stays' );
        $GLOBALS['strangers'] = [];
        // 連結只刪掉連結本身，不走進它指向的地方：紀錄資料夾本身是連結，或裡面有連結。
        foreach ( [ [ $folder, 3 ], [ $folder . '/cnt', 1 ] ] as [ $link, $left ] ) {
            $GLOBALS['options']['ys_cache_guard'] = [ 'mode' => 'observe' ];
            $GLOBALS['links'] = [ $link ];
            Prune::maintainSchedule();
            expect_same( $left, count( glob( $folder . '/{,*/}*.{json,tsv}', GLOB_BRACE ) ), 'A link is not followed: ' . basename( $link ) );
        }
        $GLOBALS['links'] = [];
        // 本機快取沒有在用（交給 Nginx、YS CLOUD，或關掉 HTML 快取）：照樣清除。
        $GLOBALS['settings'] = [ 'enabled' => true, 'delegated' => true ];
        $GLOBALS['options'] += array_fill_keys( $guard, [ 'mode' => 'observe' ] );
        $GLOBALS['scheduled'] = [ 'ys_cache_guard_hourly' => 2 ];
        $GLOBALS['deleted'] = [];
        Prune::maintainSchedule();
        expect_same( [ [ 'ys_cache_web_store' ], [], false ], $leftovers(), 'The options, the hourly event and the folder are removed' );
        expect_same( 'ys_cache_guard', end( $GLOBALS['deleted'] ), 'The setting goes last: a run that stops halfway is repeated' );
        expect_same( true, is_dir( $root . '/store' ), 'The cache storage stays' );
        // wp-cron.php 手上是這一輪開始時的清單：先刪掉的事件輪到它時會再排一次。設定已經沒有了，由事件自己清掉。
        $GLOBALS['scheduled'] = [ 'ys_cache_prune' => 1, 'ys_cache_guard_hourly' => 2 ];
        [ $callback, $priority ] = $GLOBALS['actions']['ys_cache_guard_hourly'][0] ?? [ static fn () => null, 10 ];
        $callback();
        expect_same( [ [ 'ys_cache_web_store' ], [ 'ys_cache_prune' ], false ], $leftovers(), 'An event that WordPress scheduled again removes itself' );
        // 只有選項、沒有資料夾（開過又關掉）；資料夾的位置是檔案時（不是我們的）不動它。
        $GLOBALS['options']['ys_cache_guard'] = [ 'mode' => 'off' ];
        Prune::maintainSchedule();
        expect_same( [ 'ys_cache_web_store' ], $leftovers()[0], 'Only the setting is left' );
        file_put_contents( $folder, 'x' );
        $GLOBALS['options']['ys_cache_guard'] = [ 'mode' => 'off' ];
        Prune::maintainSchedule();
        expect_same( [ [ 'ys_cache_web_store' ], true ], [ $leftovers()[0], $leftovers()[2] ], 'A file at that place is not ours' );
        unlink( $folder );
        // 沒有外部物件快取的網站，這個請求手上的整批選項（裡面有整個網站的排程）不能丟：重讀時資料庫沒有回應，就當成沒有任何排程。
        expect_same( 0, $GLOBALS['dropped'], 'Without an object cache the request keeps the options it has read' );
        // 選項已經從資料表刪除，物件快取裡卻還有舊的一份（清除的同時，另一個請求把整批選項寫回去）：丟掉那一份，不會每個請求都再清一次。
        $GLOBALS['cached'] = $GLOBALS['options'] + [ 'ys_cache_guard' => [ 'mode' => 'off' ] ];
        Prune::maintainSchedule();
        $GLOBALS['deleted'] = [];
        Prune::maintainSchedule();
        expect_same( [], $GLOBALS['deleted'], 'A stale copy in the object cache is cleaned once, not on every request' );
        // 更新後還沒有網頁請求就停用外掛（wp plugin deactivate）：之後沒有人會清，所以當場刪除。
        mkdir( $folder, 0700 );
        file_put_contents( $folder . '/config.json', 'x' );
        $GLOBALS['cli'] = true;
        $GLOBALS['options'] += array_fill_keys( $guard, [ 'mode' => 'observe' ] );
        $GLOBALS['scheduled'] = [ 'ys_cache_prune' => 1, 'ys_cache_guard_hourly' => 2 ];
        Prune::cancel();
        expect_same( [ [ 'ys_cache_web_store' ], [], false ], $leftovers(), 'Deactivation removes everything, also from the command line' );
        $GLOBALS['scheduled'] = [ 'ys_cache_guard_hourly' => 2 ];
        Prune::cancel();
        expect_same( [], $GLOBALS['scheduled'], 'Also an event that WordPress scheduled again after the setting was gone' );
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
