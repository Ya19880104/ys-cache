<?php
// 過期快取的定期清理事件（YSCachePrune）：排程、取消與每次執行。儲存區都是替身，只記下被呼叫的方式。這裡確認：
// - 本機 HTML 快取在用時排一個每小時的事件（只排一次），不用或停用外掛時取消。
// - 每次執行對提前快取與內嵌快取各給 2 秒的預算，內嵌快取以設定的壽命判斷。
// - 儲存區用不了（命令列是別的使用者、看到另一個暫存目錄）時什麼都不做。
// 檔案本身的清理見 tests/prune.php。

namespace YangSheep\Cache {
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

    echo "Prune schedule tests passed.\n";
}
