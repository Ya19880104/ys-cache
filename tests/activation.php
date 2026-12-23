<?php
// 啟用與停用外掛（YSCache::activate()、disable()）：
// - 第一次安裝直接開啟快取。
// - 停用時關閉快取、卸下讀取器；重新啟用時恢復成停用前的樣子：原本開著就開啟（與 WP Rocket 相同），原本關著就維持關閉。
// - 期間換成別的頁面快取時不開啟；它不在了之後再啟用一次就恢復。啟用中的 WP Rocket 或 FlyingPress 交給自動移轉，沒有完成的移轉
//   先等它還原。
// - 沒有經過停用（外掛資料夾被直接刪除）、設定仍是開啟的，啟用時也清掉舊副本。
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
            $GLOBALS['reader'] = ! empty( $settings['enabled'] );
            return true;
        }

        public static function remove(): bool {
            $GLOBALS['reader'] = false;
            return true;
        }

        public static function owned(): bool {
            return $GLOBALS['reader'];
        }

        public static function invalidate(): bool {
            $GLOBALS['log'][] = 'clear';
            return true;
        }

        public static function wanted( array $settings ): bool {
            return ! empty( $settings['enabled'] );
        }
    }

    final class YSCacheStorage {
        /** 命令列看到的儲存根目錄（root）與網頁記下的（web_root）不同時拿到空字串。 */
        public static function directory(): string {
            return in_array( $GLOBALS['web_root'] ?? '', [ '', $GLOBALS['root'] ?? 'a' ], true ) ? __DIR__ : '';
        }

        public static function forgetWeb(): void {
            unset( $GLOBALS['web_root'] );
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

    /** 測試替身：設定資料表（$GLOBALS['rows']：名稱 => 內容）。設定類別是真的。 */
    $GLOBALS['wpdb'] = new class() {
        public string $prefix = 'wp_';

        public function get_charset_collate(): string {
            return '';
        }

        public function get_var( string $query ): ?string {
            preg_match( "~SELECT (\\w+) FROM wp_ys_cache_settings WHERE setting_name = '(\\w+)'~", $query, $part );
            $value = $GLOBALS['rows'][ $part[2] ] ?? null;
            return $value === null || $part[1] === 'setting_value' ? $value : $part[2];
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

    expect_same( [ true, true ], $activate(), 'A first install turns the cache on' );
    expect_same( [ 'table', 'clear', 'wp-config on' ], $GLOBALS['log'], 'The table comes first and WP_CACHE follows the new setting' );

    YSCache::disable();
    expect_same( [ false, false ], $state(), 'Deactivation turns the cache off and removes the reader' );
    expect_same( [ true, true ], $activate(), 'Activating the plugin again brings the cache back' );
    // 停用期間的內容變更沒有人清除：恢復之前要清掉舊副本。
    expect_same( [ 'table', 'clear', 'wp-config on' ], $GLOBALS['log'], 'Copies from before the deactivation are cleared' );
    // 外掛資料夾被直接刪除時，WordPress 不執行停用的掛鉤，設定仍是開啟的：那段時間的內容變更同樣沒有人清除。
    expect_same( [ true, true ], $activate(), 'Activating it without a deactivation keeps the cache on' );
    expect_same( [ 'table', 'clear', 'wp-config on' ], $GLOBALS['log'], 'Copies from before the plugin folder went away are cleared too' );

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

    // 停用期間儲存根目錄換了（主機重開機清空 /tmp，或資料夾刪掉重建），沒有網頁請求更新紀錄：以命令列啟用時照樣恢復。
    $GLOBALS['web_root'] = 'a';
    YSCache::disable();
    $GLOBALS['root'] = 'b';
    expect_same( [ true, true ], $activate(), 'A storage root replaced while the plugin was off does not keep the cache off' );

    // 恢復不了、之後在設定頁儲存成關閉：那次的設定算數。
    YSCache::enable();
    YSCache::disable();
    $GLOBALS['others'] = [ 'w3-total-cache/w3-total-cache.php' ];
    $activate();
    expect_same( true, YSCache::save( [ 'ttl_seconds' => 3600, 'enabled' => false ] ), 'The settings are saved with the cache off' );
    $GLOBALS['others'] = [];
    YSCache::disable();
    expect_same( [ false, false ], $activate(), 'Saving the settings with the cache off counts' );

    echo "Activation tests passed.\n";
}
