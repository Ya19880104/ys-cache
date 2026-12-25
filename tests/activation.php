<?php
// 啟用與停用外掛（YSCache::activate()、disable()）：
// - 第一次安裝直接開啟快取。
// - 停用時關閉快取、卸下讀取器；重新啟用時恢復成停用前的樣子：原本開著就開啟（與 WP Rocket 相同），原本關著就維持關閉。
// - 期間換成別的頁面快取時不開啟；它不在了之後再啟用一次就恢復。啟用中的 WP Rocket 或 FlyingPress 交給自動移轉，沒有完成的移轉
//   先等它還原。
// - 沒有經過停用（外掛資料夾被直接刪除）、設定仍是開啟的，啟用時也清掉舊副本；讀不到設定時也清，設定不動。
// - 之後在設定頁儲存過，就以那次的設定為準。

namespace YangSheep\Cache\Migration {
    final class YSCacheImport {
        public static function sourceActive(): bool {
            return $GLOBALS['source'] ?? false;
        }

        public static function pending(): bool {
            return $GLOBALS['pending'] ?? false;
        }
    }
}

namespace YangSheep\Cache {
    /** 測試替身：讀取器（advanced-cache.php）在不在。 */
    final class YSCacheEarly {
        public static function sync( array $settings ): bool {
            $GLOBALS['reader'] = ! empty( $settings['enabled'] ) && YSCacheStorage::directory() !== '';
            return $GLOBALS['reader'] === ! empty( $settings['enabled'] );
        }

        public static function attachSoon(): void {
            $GLOBALS['log'][] = 'attach soon';
        }

        public static function remove(): bool {
            $GLOBALS['reader'] = false;
            return true;
        }

        public static function owned(): bool {
            return $GLOBALS['reader'];
        }

        public static function invalidate( ?string $path = null, string $reason = '' ): bool {
            $GLOBALS['log'][] = 'clear';
            $GLOBALS['clear_reason'] = $reason;
            return true;
        }

        public static function wanted( array $settings ): bool {
            return ! empty( $settings['enabled'] );
        }
    }

    // 外掛剛更新時，OPcache 可能還在用舊版的類別（沒有 leftToWeb()）：以 older 這個參數另外執行一次。
    if ( ( $argv[1] ?? '' ) === 'older' ) {
        final class YSCacheStorage {
            public static function directory(): string {
                return '';
            }
        }
    } else {
        final class YSCacheStorage {
            /** ok：能用；web：只有網頁用得了，這個命令列不行；none：誰都不能用。 */
            public static function directory(): string {
                return ( $GLOBALS['storage'] ?? 'ok' ) === 'ok' ? __DIR__ : '';
            }

            public static function leftToWeb(): bool {
                return ( $GLOBALS['storage'] ?? 'ok' ) === 'web';
            }
        }
    }

    // 停用與清除的紀錄（tests/enhance-purge-automation.php、tests/clears.php）：啟用時先回到平常的樣子。舊版沒有這個方法。
    if ( ( $argv[1] ?? '' ) === 'older' ) {
        final class YSCacheEnhancePurge {}

        final class YSCacheClears {
            public static function record( string $reason = '' ): void {}
        }
    } else {
        final class YSCacheEnhancePurge {
            public static function activate(): void {
                $GLOBALS['on_again'][] = [ 'purges', $GLOBALS['log'] ?? [] ];
            }
        }

        final class YSCacheClears {
            public static function activate(): void {
                $GLOBALS['on_again'][] = [ 'list', $GLOBALS['log'] ?? [] ];
            }

            public static function record( string $reason = '' ): void {}
        }
    }

    final class YSCacheTagIndex {
        public static function clear(): void {
        }
    }

    final class YSCacheWpConfig {
        public static function ensure( array $settings ): string {
            $GLOBALS['log'][] = 'wp-config ' . ( empty( $settings['enabled'] ) ? 'off' : 'on' );
            return '';
        }
    }
}

namespace {
    use YangSheep\Cache\YSCache;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    // YSCacheSettingsRepo::install() 會載入 WordPress 的 upgrade.php（dbDelta()，下面另外定義）。
    define( 'ABSPATH', sys_get_temp_dir() . '/ys-cache-activation-' . bin2hex( random_bytes( 6 ) ) . '/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    mkdir( ABSPATH . 'wp-admin/includes', 0700, true );
    touch( ABSPATH . 'wp-admin/includes/upgrade.php' );
    register_shutdown_function( static function (): void {
        unlink( ABSPATH . 'wp-admin/includes/upgrade.php' );
        rmdir( ABSPATH . 'wp-admin/includes' );
        rmdir( ABSPATH . 'wp-admin' );
        rmdir( ABSPATH );
    } );

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
        }
    }

    /** 測試替身：設定資料表（$GLOBALS['rows']：名稱 => 內容），接下來 $GLOBALS['failing'] 次查詢失敗。設定類別是真的。 */
    $GLOBALS['wpdb'] = new class() {
        public string $prefix = 'wp_';
        private ?string $found = null;

        public function get_charset_collate(): string {
            return '';
        }

        public function get_var( ?string $query = null ): ?string {
            if ( $query !== null ) {
                $this->query( $query );
            }
            return $this->found;
        }

        public function query( string $query ): int|false {
            $this->found = null;
            if ( ( $GLOBALS['failing'] ?? 0 ) > 0 ) {
                $GLOBALS['failing']--;
                return false;
            }
            preg_match( "~SELECT setting_value FROM wp_ys_cache_settings WHERE setting_name = '(\\w+)'~", $query, $part );
            $this->found = $GLOBALS['rows'][ $part[1] ] ?? null;
            return $this->found === null ? 0 : 1;
        }

        public function replace( string $table, array $row ): int {
            $GLOBALS['rows'][ $row['setting_name'] ] = $row['setting_value'];
            return 1;
        }
    };

    function dbDelta( string $query ): void {
        $GLOBALS['log'][] = 'table';
    }

    function wp_generate_uuid4(): string {
        return bin2hex( random_bytes( 16 ) );
    }

    function do_action( string $hook, ...$arguments ): void {
    }

    function get_option( string $name, $default = false ) {
        return $name === 'active_plugins' ? [ 'ys-cache/ys-cache.php', ...( $GLOBALS['others'] ?? [] ) ] : $default;
    }

    function is_multisite(): bool {
        return false;
    }

    function wp_parse_url( string $url, int $component = -1 ) {
        return parse_url( $url, $component );
    }

    function home_url( string $path = '' ): string {
        return 'https://store.example.test' . $path;
    }

    function wp_json_encode( $data ) {
        return json_encode( $data );
    }

    function apply_filters( string $hook, $value ) {
        return $value;
    }

    function wp_strip_all_tags( string $text ): string {
        return strip_tags( $text );
    }

    function wp_check_invalid_utf8( string $text ): string {
        return $text;
    }

    spl_autoload_register( static function ( string $class ): void {
        $file = dirname( __DIR__ ) . '/src/' . str_replace( [ 'YangSheep\\Cache\\', '\\' ], [ '', '/' ], $class ) . '.php';
        if ( is_file( $file ) ) {
            require_once $file;
        }
    } );

    $state = static fn (): array => [ YSCache::settings()['enabled'], $GLOBALS['reader'] ];
    $activate = static function () use ( $state ): array {
        $GLOBALS['log'] = [];
        YSCache::activate();
        return $state();
    };
    $GLOBALS['rows'] = [];
    $GLOBALS['reader'] = false;
    $GLOBALS['log'] = [];

    if ( ( $argv[1] ?? '' ) === 'older' ) {
        echo json_encode( $activate() );
        exit;
    }
    expect_same( '[false,false]', shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' older' ),
        'An older storage class right after an update does not interrupt the activation' );
    expect_same( [ true, true ], $activate(), 'A first install turns the cache on' );
    expect_same( [ 'table', 'clear', 'wp-config on' ], $GLOBALS['log'], 'The table comes first and WP_CACHE follows the new setting' );
    expect_same( 'activated', $GLOBALS['clear_reason'], 'The first install says why the site was cleared' );
    expect_same( [ [ 'purges', [] ], [ 'list', [] ] ], $GLOBALS['on_again'], 'A deactivation earlier in the same request is over before anything else happens' );

    YSCache::disable();
    expect_same( [ false, false ], $state(), 'Deactivation turns the cache off and removes the reader' );
    expect_same( [ true, true ], $activate(), 'Activating the plugin again brings the cache back' );
    // 停用期間的內容變更沒有人清除：恢復之前要清掉舊副本。
    expect_same( [ 'table', 'clear', 'wp-config on' ], $GLOBALS['log'], 'Copies from before the deactivation are cleared' );
    expect_same( 'activated', $GLOBALS['clear_reason'], 'and nobody saved the settings' );
    // 外掛資料夾被直接刪除時，WordPress 不執行停用的掛鉤，設定仍是開啟的：那段時間的內容變更同樣沒有人清除。
    expect_same( [ true, true ], $activate(), 'Activating it without a deactivation keeps the cache on' );
    expect_same( [ 'table', 'clear', 'wp-config on' ], $GLOBALS['log'], 'Copies from before the plugin folder went away are cleared too' );
    expect_same( 'activated', $GLOBALS['clear_reason'], 'and the reason says so' );

    expect_same( true, YSCache::save( [ 'enabled' => false ] ), 'The cache is turned off in the settings' );
    YSCache::disable();
    expect_same( [ false, false ], $activate(), 'A cache that was off stays off' );
    expect_same( [ 'table', 'wp-config off' ], $GLOBALS['log'], 'Nothing is cleared for it' );

    YSCache::enable();
    YSCache::disable();
    $GLOBALS['others'] = [ 'w3-total-cache/w3-total-cache.php' ];
    expect_same( [ false, false ], $activate(), 'Another page cache is not replaced' );
    YSCache::disable();
    $GLOBALS['others'] = [];
    expect_same( [ true, true ], $activate(), 'Once it is gone, the next activation brings the cache back' );

    YSCache::disable();
    $GLOBALS['source'] = true;
    expect_same( [ false, false ], $activate(), 'An active WP Rocket or FlyingPress is left to the automatic import' );
    $GLOBALS['source'] = false;
    // 移轉失敗、還沒還原（WP Rocket 已經停用）：開啟快取會佔住 advanced-cache.php，之後就還原不了。
    $GLOBALS['pending'] = true;
    expect_same( [ false, false ], $activate(), 'An unfinished import is rolled back first' );
    $GLOBALS['pending'] = false;
    expect_same( [ true, true ], $activate(), 'After that, the next activation brings the cache back' );

    // 以用不了網頁儲存區的命令列啟用（別的使用者，或停用期間 /tmp 清空、資料夾換過）：存下「開啟」，讀取器交給下一個網頁請求接上，
    // 它會先清掉停用前的頁面。在這裡接上的話，網頁會繼續送出停用前的舊頁面。
    YSCache::disable();
    $GLOBALS['storage'] = 'web';
    expect_same( [ true, false ], $activate(), 'A command line that cannot use the web store leaves the reader to the next web request' );
    expect_same( [ 'table', 'clear', 'attach soon', 'wp-config on' ], $GLOBALS['log'], 'The next web request is told to attach it' );
    YSCache::disable();
    $GLOBALS['others'] = [ 'w3-total-cache/w3-total-cache.php' ];
    expect_same( [ false, false ], $activate(), 'It does not replace another page cache either' );
    expect_same( [ 'table', 'wp-config off' ], $GLOBALS['log'], 'Nothing is left to the web request then' );
    $GLOBALS['others'] = [];
    $GLOBALS['storage'] = 'none';
    expect_same( [ false, false ], $activate(), 'A store that nobody can use keeps the cache off' );
    expect_same( [ 'table', 'wp-config off' ], $GLOBALS['log'], 'No web request could attach it' );
    $GLOBALS['storage'] = 'ok';
    expect_same( [ true, true ], $activate(), 'Once it can be used, the next activation brings the cache back' );
    $rows = $GLOBALS['rows'];
    $GLOBALS['rows'] = [];
    YSCache::settings( true );
    $GLOBALS['storage'] = 'web';
    expect_same( [ true, false ], $activate(), 'A first install from such a command line starts the same way' );
    $GLOBALS['storage'] = 'ok';
    $GLOBALS['rows'] = $rows;
    YSCache::settings( true );

    // 恢復不了、之後在設定頁儲存成關閉：那次的設定算數。
    YSCache::enable();
    YSCache::disable();
    $GLOBALS['others'] = [ 'w3-total-cache/w3-total-cache.php' ];
    $activate();
    expect_same( true, YSCache::save( [ 'ttl_seconds' => 3600, 'enabled' => false ] ), 'The settings are saved with the cache off' );
    $GLOBALS['others'] = [];
    YSCache::disable();
    expect_same( [ false, false ], $activate(), 'Saving the settings with the cache off counts' );

    // 資料庫讀不到設定時啟用：不是第一次安裝。照第一次安裝處理的話，網站管理員關掉的快取會打開，設定也換成預設值。
    // 一直讀不到時，快取可能是開著的（外掛資料夾被直接刪除）：停用期間的舊副本照樣清掉。
    foreach ( [ 'only at first' => [ 2, [ 'table', 'wp-config off' ] ], 'the whole time' => [ 99, [ 'table', 'clear', 'wp-config off' ] ] ] as $label => [ $times, $steps ] ) {
        $rows = $GLOBALS['rows'];
        foreach ( [ 'settings', 'unread' ] as $name ) {
            ( new ReflectionProperty( YangSheep\Cache\Database\YSCacheSettingsRepo::class, $name ) )->setValue( null, [] );
        }
        $GLOBALS['failing'] = $times;
        expect_same( [ false, false ], $activate(), 'Settings that cannot be read are not a first install: ' . $label );
        $GLOBALS['failing'] = 0;
        expect_same( $rows['settings'], $GLOBALS['rows']['settings'], 'and they are kept: ' . $label );
        expect_same( $steps, $GLOBALS['log'], 'Copies that nobody may have cleared: ' . $label );
    }
    // 資料表不見了（搬站時漏了），用同一個程序停用再啟用：外掛載入時讀不到設定，資料表建好之後要再讀一次。
    foreach ( [ 'settings', 'unread' ] as $name ) {
        ( new ReflectionProperty( YangSheep\Cache\Database\YSCacheSettingsRepo::class, $name ) )->setValue( null, [] );
    }
    $GLOBALS['rows'] = [];
    $GLOBALS['failing'] = 2;
    YSCache::settings();
    expect_same( [ 0, true, true ], [ $GLOBALS['failing'], ...$activate() ], 'A site whose table was missing while the plugin loaded' );

    echo "Activation tests passed.\n";
}
