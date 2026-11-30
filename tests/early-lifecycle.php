<?php

namespace YangSheep\Cache {
    final class YSCache {
        public static function usesLocalHtml( array $settings ): bool {
            return $settings['enabled'];
        }

        public static function hasEdgeHtml( array $settings ): bool {
            return false;
        }

        public static function blockingCache( array $settings ): string {
            return '';
        }

        public static function pathLifetime( int $lifetime, string $rules, string $path ): int {
            return $lifetime;
        }
    }
}

namespace YangSheep\Ecommerce\Models {
    /** 測試替身：YS CART 商品與分類。 */
    final class YSProduct {
        public static function find( int $id ): ?object {
            return [ 7 => (object) [ 'id' => 7, 'slug' => 'soap' ], 9 => (object) [ 'id' => 9, 'slug' => 'draft-soap' ], 10 => (object) [ 'id' => 10, 'slug' => 'pretty' ] ][ $id ] ?? null;
        }

        public static function purchasable_statuses(): array {
            return [ 'publish', 'hidden' ];
        }
    }

    final class YSCategory {
        public static function find( int $id ): ?object {
            return $id === 3 ? (object) [ 'id' => 3, 'slug' => 'soap-cat' ] : null;
        }
    }
}

namespace YangSheep\Ecommerce\Services\Setup {
    final class YSPageResolver {
        public static function product_url( string $slug ): string {
            return $slug === 'pretty' ? home_url( '/shop/pretty/' ) : home_url( '/shop/?product=' . $slug );
        }

        public static function product_preview_url( string $slug, int $id ): string {
            return self::product_url( $slug );
        }

        public static function category_url( string $slug ): string {
            return home_url( '/shop/?ys_ec_cat=' . $slug );
        }
    }
}

namespace YangSheep\Cache\Database {
    /** 測試替身：全站清除只轉給早期儲存區，並記錄次數。 */
    final class YSCacheSettingsRepo {
        public static int $purges = 0;

        public static function invalidate(): bool {
            self::$purges++;
            return \YangSheep\Cache\YSCacheEarly::invalidate();
        }
    }
}

namespace {
    use YangSheep\Cache\YSCacheEarly as Early;
    use YangSheep\Cache\YSCacheEarlyStore as Store;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    function home_url( string $path ): string {
        return 'https://store.example.test' . $path;
    }

    function is_multisite(): bool {
        return false;
    }

    function wp_parse_url( string $url ): array {
        return parse_url( $url );
    }

    function wp_normalize_path( string $path ): string {
        return str_replace( '\\', '/', $path );
    }

    function get_current_blog_id(): int {
        return 1;
    }

    function wp_salt( string $scope ): string {
        return 'early-lifecycle-fixture-' . $scope;
    }

    function apply_filters( string $hook, $value, ...$args ) {
        return $value;
    }

    function get_option( string $name, $default = false ) {
        return $GLOBALS['options'][ $name ] ?? $default;
    }

    function update_option( string $name, $value, $autoload = null ): bool {
        $GLOBALS['options'][ $name ] = $value;
        return true;
    }

    function delete_option( string $name ): bool {
        unset( $GLOBALS['options'][ $name ] );
        return true;
    }

    /** 未經篩選的自動載入選項（逐頁停用外掛的工具只篩選 get_option() 的結果）。 */
    function wp_load_alloptions(): array {
        return $GLOBALS['alloptions'] ?? [];
    }

    function maybe_unserialize( $value ) {
        return is_string( $value ) && $value !== '' ? @unserialize( $value, [ 'allowed_classes' => false ] ) : $value;
    }

    /** 與 WordPress 相同：外掛目錄裡的檔案回傳相對路徑，其他檔案回傳去掉前後斜線的完整路徑。 */
    function plugin_basename( string $file ): string {
        $file = str_replace( '\\', '/', $file );
        $root = defined( 'WP_PLUGIN_DIR' ) ? rtrim( str_replace( '\\', '/', WP_PLUGIN_DIR ), '/' ) . '/' : null;
        return trim( $root !== null && str_starts_with( $file, $root ) ? substr( $file, strlen( $root ) ) : $file, '/' );
    }

    /** 記下註冊的動作，測試直接呼叫。 */
    function add_action( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
        $GLOBALS['hooks'][ $hook ][] = [ $callback, $accepted ];
        return true;
    }

    function run_hook( string $hook, array $args ): void {
        foreach ( $GLOBALS['hooks'][ $hook ] ?? [] as [ $callback, $accepted ] ) {
            $callback( ...array_slice( $args, 0, $accepted ) );
        }
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message );
        }
    }

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-lifecycle-test-' . bin2hex( random_bytes( 8 ) );
    define( 'ABSPATH', $root . '/public/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    define( 'YS_CACHE_STORAGE_ROOT', $root . '/storage' );
    define( 'YS_CACHE_DIR', dirname( __DIR__ ) . '/' );
    define( 'WP_CACHE', true );
    $_SERVER['DOCUMENT_ROOT'] = ABSPATH;
    if ( ! mkdir( WP_CONTENT_DIR, 0700, true ) || ! mkdir( YS_CACHE_STORAGE_ROOT, 0700 ) ) {
        throw new RuntimeException( 'Could not set up isolated WordPress fixture directories.' );
    }

    try {
        require YS_CACHE_DIR . 'src/YSCacheStorage.php';
        require YS_CACHE_DIR . 'src/YSCacheEarlyStore.php';
        require YS_CACHE_DIR . 'src/YSCacheEarlyRequest.php';
        require YS_CACHE_DIR . 'src/YSCacheEarly.php';
        require YS_CACHE_DIR . 'src/YSCacheEmptyCart.php';
        define( 'DAY_IN_SECONDS', 86400 );

        $dropin = WP_CONTENT_DIR . '/advanced-cache.php';
        $settings = [ 'early' => true, 'enabled' => true, 'exclude_agents' => "ExampleBot
", 'exclude_cookies' => "private_session_*
", 'ignore_params' => "campaign_ref
", 'ttl_seconds' => 36000, 'ttl_paths' => '' ];
        $path = '/guest/';
        $host = Early::host();
        $variant = 'd';
        $headers = [ 'Content-Type: text/html; charset=UTF-8' ];
        $previous = '<!doctype html><html><body>Before the content edit</body></html>';
        $current = '<!doctype html><html><body>After the content edit</body></html>';

        expect_same( 0, file_put_contents( $dropin, '' ), 'Create an existing empty host drop-in' );
        expect_same( true, Early::sync( $settings ), 'Attach the early reader' );
        expect_same( true, Early::owned(), 'Identify the installed reader as ours' );
        $directory = Early::directory();
        $old = Store::snapshot( $directory, $path );
        expect_same( true, is_array( $old ), 'Read the attached generation' );
        expect_same( true, Store::write( $directory, $host, $path, $old, $headers, $previous, 300, $variant ), 'Seed a valid fresh response' );
        expect_same( $previous, gzdecode( Store::read( $directory, $host, $path, $variant )['body'] ?? '' ), 'The original response is eligible while attached' );
        $code = file_get_contents( $dropin );
        expect_same( false, str_contains( $code, 'REQUEST_URI' ), 'The drop-in no longer limits early serving to a path list' );
        expect_same( true, str_contains( $code, "'private_session_'" ) && str_contains( $code, "'wordpress_logged_in_'" ) && str_contains( $code, "'woocommerce_items_in_cart'" ), 'The drop-in denies configured, login and cart cookies' );
        expect_same( true, str_contains( $code, "'campaign_ref'" ) && str_contains( $code, "'ExampleBot'" ), 'The drop-in carries extra ignored parameters and excluded agents' );
        // 另外快取的參數與寫入端一律不存的路徑都只依設定決定，drop-in 內容不隨請求改變。
        $queryConfig = Early::config( array_replace( $settings, [ 'cache_query_params' => "color\nBad Name\nsize", 'exclude_paths' => "/members/*", 'public_cf7_paths' => "/contact/" ] ), true );
        expect_same( [ 'product', 'ys_ec_cat', 'ys_ec_page', 'color', 'size' ], $queryConfig['cache_query'], 'Cache YS CART parameters and the valid configured names' );
        expect_same( [ '/members/*', '/contact/' ], $queryConfig['never_store_paths'], 'Hand excluded and public form paths to the reader' );
        expect_same( true, str_contains( $code, "'cache_query'" ) && str_contains( $code, "'ys_ec_page'" ) && str_contains( $code, "'never_store_paths'" ), 'The drop-in carries the cached parameters and never-store paths' );
        Early::config( $settings, true );
        expect_same( false, str_contains( $code, "'woocommerce_items_in_cart'" ) && Early::sync( array_replace( $settings, [ 'serve_cart_visitors' => true ] ) ) && str_contains( (string) file_get_contents( $dropin ), "'woocommerce_items_in_cart'" ), 'Serving cart visitors removes the cart cookies from the deny list' );
        expect_same( true, Early::sync( $settings ), 'Restore the default cart policy' );
        // YS CART 的空購物車工作階段固定寫入讀取器設定；管理員在 Cookie 排除明列它或它的前綴時，改為一律交給 WordPress。
        expect_same( [ 'ys_ec_session' ], Early::config( $settings, true )['empty_cart_sessions'], 'Let the reader verify empty YS CART sessions' );
        foreach ( [ "ys_ec_session\n", "ys_ec_*\n", "ys_ec_session*\n" ] as $optOut ) {
            expect_same( [], Early::config( array_replace( $settings, [ 'exclude_cookies' => $optOut ] ), true )['empty_cart_sessions'], 'A cookie exclusion for the YS CART session opts out: ' . trim( $optOut ) );
        }
        expect_same( [ 'ys_ec_session' ], Early::config( array_replace( $settings, [ 'exclude_cookies' => "ys_ec_session_landing\n" ] ), true )['empty_cart_sessions'], 'A longer, unrelated exclusion keeps the default cart verified' );
        Early::config( $settings, true );
        expect_same( 36000, Early::ttl( $settings, $path ), 'Keep the configured 10-hour lifetime' );
        expect_same( 42900, Early::ttl( array_replace( $settings, [ 'ttl_seconds' => 604800 ] ), $path ), 'Cap lifetimes inside the nonce window' );
        expect_same( true, Early::sync( $settings ), 'Repeated sync on the same installed gate is successful' );
        expect_same( $old, Store::snapshot( $directory, $path ), 'Do not invalidate when an identical gate is already attached' );

        expect_same( true, Early::sync( array_replace( $settings, [ 'enabled' => false ] ) ), 'Detach on disabling local HTML' );
        expect_same( false, Early::owned(), 'Clear ownership while detached' );
        expect_same( '', file_get_contents( $dropin ), 'Restore the previous empty host drop-in' );
        expect_same( true, Early::invalidate( $path ), 'Accept a content-change signal while no early gate is attached' );
        expect_same( false, Early::owned(), 'An invalidation never reattaches the gate' );

        expect_same( true, Early::sync( $settings ), 'Reattach the reader' );
        $fresh = Store::snapshot( $directory, $path );
        expect_same( true, is_array( $fresh ) && $old !== $fresh, 'Reattachment must retire the previous generation' );
        expect_same( null, Store::read( $directory, $host, $path, $variant ), 'Do not serve the pre-detachment cached response' );
        expect_same( false, Store::write( $directory, $host, $path, $old, $headers, $previous, 300, $variant ), 'An in-flight response cannot publish under the retired snapshot' );
        expect_same( true, Store::write( $directory, $host, $path, $fresh, $headers, $current, 300, $variant ), 'The reattached reader can cache new content' );
        expect_same( $current, gzdecode( Store::read( $directory, $host, $path, $variant )['body'] ?? '' ), 'The new generation serves only the fresh content' );

        // 審查修正：drop-in 以新檔名呼叫讀取器並包上例外處理，外掛退回舊版時不會讓整站出錯。
        $code = (string) file_get_contents( $dropin );
        expect_same( true, str_contains( $code, 'early-cache.php' ), 'The drop-in calls the renamed reader' );
        expect_same( false, str_contains( $code, 'early-reader.php' ), 'The drop-in never calls the 0.1 reader file' );
        expect_same( true, str_contains( $code, 'catch ( \Throwable' ), 'The reader call is wrapped so a version mismatch falls back to WordPress' );

        // 審查修正：/tmp（tmpfs）清空後自動重建儲存區，清除時不再卸下 drop-in。
        $wipe = static function ( string $path ): void {
            if ( ! is_dir( $path ) ) {
                return;
            }
            $items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
            foreach ( $items as $item ) {
                $item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
            }
            rmdir( $path );
        };
        $resetStore = static function (): void {
            $property = new ReflectionProperty( Early::class, 'storeReady' );
            if ( PHP_VERSION_ID < 80100 ) {
                $property->setAccessible( true );
            }
            $property->setValue( null, null );
        };
        expect_same( true, Store::write( $directory, $host, $path, Store::snapshot( $directory, $path ), $headers, $current, 300, $variant ), 'Seed an entry before the wipe' );
        $wipe( $directory );
        $resetStore();
        expect_same( true, Early::active( $settings ), 'The early cache heals itself after /tmp is wiped' );
        expect_same( true, is_array( Store::snapshot( $directory, $path ) ), 'The store directory, lock and epoch are recreated' );
        expect_same( null, Store::read( $directory, $host, $path, $variant ), 'Nothing from before the wipe is served' );
        $wipe( $directory );
        $resetStore();
        expect_same( true, Early::invalidate( $path ), 'A purge with a missing store succeeds' );
        expect_same( true, Early::owned(), 'A purge with a missing store keeps the drop-in' );
        expect_same( true, is_array( Store::snapshot( $directory, $path ) ), 'The purge recreated the store' );

        // 審查修正：drop-in 與目前設定不一致時，maybeUpgrade() 自動重新同步（例如 TranslatePress 網址、排除規則或外掛版本改變）。
        expect_same( true, file_put_contents( $dropin, $code . "// stale\n" ) > 0, 'Simulate a stale drop-in' );
        $beforeResync = Store::snapshot( $directory, $path );
        $purges = \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges;
        Early::maybeUpgrade( $settings );
        expect_same( $code, file_get_contents( $dropin ), 'maybeUpgrade rewrites a drop-in that no longer matches the settings' );
        expect_same( $purges + 1, \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges, 'A settings drift purges the whole site once' );
        expect_same( true, $beforeResync !== Store::snapshot( $directory, $path ), 'Entries from before the drift are retired' );
        Early::maybeUpgrade( $settings );
        expect_same( $purges + 1, \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges, 'A matching drop-in causes no further purges' );
        Early::maybeUpgrade( array_replace( $settings, [ 'exclude_cookies' => "another_session_*\n" ] ) );
        expect_same( true, str_contains( (string) file_get_contents( $dropin ), "'another_session_'" ), 'A settings change reaches the drop-in without a manual save' );
        Early::maybeUpgrade( $settings );

        // 語言建議清單：這次請求沒有載入 TranslatePress 或 YS TP Addons 時沿用最近一次算出的清單，drop-in 不會來回改寫、清除全站。
        $GLOBALS['options']['trp_settings'] = [ 'publish-languages' => [ 'zh_HK', 'en_US' ], 'default-language' => 'zh_HK', 'url-slugs' => [ 'zh_HK' => 'zh-hk', 'en_US' => 'en' ] ];
        expect_same( [], Early::config( $settings, true )['languages'], 'No language variants before the translation plugins reported any' );
        $GLOBALS['options'][ Early::LANGUAGES_OPTION ] = [ 'languages' => [ 'zh_HK', 'en_US' ], 'plugins' => [] ];
        expect_same( [ 'zh_HK', 'en_US' ], Early::config( $settings, true )['languages'], 'Reuse the saved language list on requests without the translation plugins' );
        Early::maybeUpgrade( $settings );
        $purges = \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges;
        Early::maybeUpgrade( $settings );
        expect_same( $purges, \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges, 'The saved list keeps the drop-in stable across requests' );
        // 存下清單的外掛要仍然列在未經篩選的 active_plugins、資料夾也還在，才沿用：靜默停用或直接刪除資料夾後不再分語言。
        define( 'WP_PLUGIN_DIR', $root . '/plugins' );
        expect_same( true, mkdir( WP_PLUGIN_DIR . '/translatepress-multilingual', 0700, true ), 'Create the plugin folder fixture' );
        $GLOBALS['options'][ Early::LANGUAGES_OPTION ] = [ 'languages' => [ 'zh_HK', 'en_US' ], 'plugins' => [ 'translatepress-multilingual' ] ];
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'translatepress-multilingual/index.php', 'ys-cache/ys-cache.php' ] ) ];
        expect_same( [ 'zh_HK', 'en_US' ], Early::config( $settings, true )['languages'], 'Reuse the list while its plugins stay active, even when a request filters them out' );
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'ys-cache/ys-cache.php' ] ) ];
        expect_same( [], Early::config( $settings, true )['languages'], 'Drop the list once its plugin is no longer active' );
        // active_plugins 沒有自動載入時無從判斷：資料夾還在就沿用，不讓 drop-in 來回改寫。
        $GLOBALS['alloptions'] = [];
        expect_same( [ 'zh_HK', 'en_US' ], Early::config( $settings, true )['languages'], 'Reuse the list when the plugin list cannot be read' );
        $GLOBALS['alloptions'] = [ 'active_plugins' => serialize( [ 'translatepress-multilingual/index.php' ] ) ];
        rmdir( WP_PLUGIN_DIR . '/translatepress-multilingual' );
        expect_same( [], Early::config( $settings, true )['languages'], 'Drop the list once its plugin folder is gone' );
        $GLOBALS['options'][ Early::LANGUAGES_OPTION ] = [ 'languages' => [ 'zh_HK', 'en_US' ], 'plugins' => [] ];
        Early::maybeUpgrade( $settings );
        $purges = \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges;
        // 外掛類別從外掛目錄載入：只記下現在就列在 active_plugins 的資料夾。由 mu-plugin 強制載入、沒有列在清單裡的外掛不記下，沿用時也不檢查。
        expect_same( true, mkdir( WP_PLUGIN_DIR . '/translatepress-multilingual', 0700, true ) && mkdir( WP_PLUGIN_DIR . '/ys-tp-forced', 0700, true ), 'Create the plugin file fixtures' );
        file_put_contents( WP_PLUGIN_DIR . '/translatepress-multilingual/fixture-trp.php', "<?php\nfinal class FixtureTrpPlugin {}\n" );
        file_put_contents( WP_PLUGIN_DIR . '/ys-tp-forced/fixture-modules.php', "<?php\nfinal class FixtureTpModulesPlugin { public static function is_enabled( string \$module ): bool { return \$module === 'auto_detect' && ! empty( \$GLOBALS['tp_auto_detect'] ); } }\n" );
        require WP_PLUGIN_DIR . '/translatepress-multilingual/fixture-trp.php';
        require WP_PLUGIN_DIR . '/ys-tp-forced/fixture-modules.php';
        class_alias( 'FixtureTpModulesPlugin', 'YangSheep\TPAddons\Support\YSTPAddonsModules' );
        class_alias( 'FixtureTrpPlugin', 'TRP_Translate_Press' );
        $GLOBALS['tp_auto_detect'] = true;
        Early::maybeUpgrade( $settings );
        expect_same( $purges, \YangSheep\Cache\Database\YSCacheSettingsRepo::$purges, 'Loading the plugins with the same languages changes nothing' );
        expect_same( [ 'languages' => [ 'zh_HK', 'en_US' ], 'plugins' => [ 'translatepress-multilingual' ] ], $GLOBALS['options'][ Early::LANGUAGES_OPTION ] ?? null,
            'Record only plugin folders that are listed as active right now' );
        $GLOBALS['tp_auto_detect'] = false;
        expect_same( [], Early::config( $settings, true )['languages'], 'Turning the language suggestion off empties the list' );
        expect_same( [ 'languages' => [], 'plugins' => [ 'translatepress-multilingual' ] ], $GLOBALS['options'][ Early::LANGUAGES_OPTION ] ?? null, 'Save the new list for requests without the plugins' );
        Early::maybeUpgrade( $settings );
        // 單純啟用或調整外掛順序時保留紀錄；有外掛被移除才清掉，讓下一個請求重新判斷。
        Early::activePluginsChanged( [ 'a/a.php', 'b/b.php' ], [ 'b/b.php', 'a/a.php', 'c/c.php' ] );
        expect_same( true, isset( $GLOBALS['options'][ Early::LANGUAGES_OPTION ] ), 'Keep the record when plugins are only added or reordered' );
        Early::activePluginsChanged( [ 'a/a.php', 'b/b.php' ], [ 'b/b.php' ] );
        expect_same( false, isset( $GLOBALS['options'][ Early::LANGUAGES_OPTION ] ), 'Clear the record when a plugin is removed' );

        // YS CART 的商品與分類下架、刪除或停用時，不論「自動清除」設定都清掉它們自己的網址；只清確實有副本的路徑，
        // 從未公開的草稿、複製與從回收桶還原都不會牽動其他頁面。
        $GLOBALS['hooks'] = [];
        Early::observeChanges();
        $seed = static function () use ( $directory, $host, $headers, $current ): void {
            foreach ( [ [ '/shop/', 'product=soap' ], [ '/shop/', 'ys_ec_cat=soap-cat' ], [ '/shop/', '' ], [ '/shop/pretty/', '' ], [ '/about/', '' ] ] as [ $route, $query ] ) {
                Store::write( $directory, $host, $route, Store::snapshot( $directory, $route ), $headers, $current, 300, 'm', '', null, $query );
            }
        };
        $copies = static fn (): array => [
            'product' => Store::read( $directory, $host, '/shop/', 'm', 'product=soap' ) !== null,
            'category' => Store::read( $directory, $host, '/shop/', 'm', 'ys_ec_cat=soap-cat' ) !== null,
            'shop' => Store::read( $directory, $host, '/shop/', 'm' ) !== null,
            'pretty' => Store::read( $directory, $host, '/shop/pretty/', 'm' ) !== null,
            'about' => Store::read( $directory, $host, '/about/', 'm' ) !== null,
        ];
        $all = [ 'product' => true, 'category' => true, 'shop' => true, 'pretty' => true, 'about' => true ];
        $shopCleared = [ 'product' => false, 'category' => false, 'shop' => false, 'pretty' => true, 'about' => true ];
        foreach ( [
            'a public product set to draft' => [ 'ys_ec_product_saved', [ 7, [ 'status' => 'draft', 'price' => 10 ], true ], $shopCleared ],
            'a bulk action that sets a public product to draft' => [ 'ys_ec_product_saved', [ 7, [ 'status' => 'draft' ], true ], $shopCleared ],
            'a public product moved to the trash' => [ 'ys_ec_product_deleted', [ 7, 'trash' ], $shopCleared ],
            'a scheduled unpublish' => [ 'ys_ec_product_auto_unpublished', [ 7 ], $shopCleared ],
            'a deactivated category' => [ 'ys_ec_category_saved', [ 3, [ 'is_active' => 0, 'name' => 'Soap' ], true ], $shopCleared ],
            'a friendly-URL product set to draft' => [ 'ys_ec_product_saved', [ 10, [ 'status' => 'private' ], true ], array_replace( $all, [ 'pretty' => false ] ) ],
            'a deleted category that no longer exists' => [ 'ys_ec_category_deleted', [ 44 ], array_fill_keys( array_keys( $all ), false ) ],
        ] as $label => [ $hook, $args, $expected ] ) {
            $seed();
            expect_same( $all, $copies(), 'Seed every copy before ' . $label );
            run_hook( $hook, $args );
            expect_same( $expected, $copies(), 'Clear only the affected copies for ' . $label );
        }
        foreach ( [
            'a new draft' => [ 'ys_ec_product_saved', [ 11, [ 'status' => 'draft' ], false ] ],
            'a duplicated product' => [ 'ys_ec_product_saved', [ 7, [ 'status' => 'draft', 'title' => 'Copy' ], false ] ],
            'a draft that was never public' => [ 'ys_ec_product_saved', [ 9, [ 'status' => 'draft' ], true ] ],
            'a permanently deleted product' => [ 'ys_ec_product_deleted', [ 7, 'force' ] ],
            'a published save' => [ 'ys_ec_product_saved', [ 7, [ 'status' => 'publish', 'price' => 10 ], true ] ],
            'a stock change' => [ 'ys_ec_product_saved', [ 7, [ 'stock_qty' => 3 ], true ] ],
            'a hidden product' => [ 'ys_ec_product_saved', [ 7, [ 'status' => 'hidden' ], true ] ],
            'a hidden category' => [ 'ys_ec_category_saved', [ 3, [ 'is_hidden' => 1 ], true ] ],
            'a new inactive category' => [ 'ys_ec_category_saved', [ 3, [ 'is_active' => 0 ], false ] ],
        ] as $label => [ $hook, $args ] ) {
            $seed();
            run_hook( $hook, $args );
            expect_same( $all, $copies(), 'Keep every copy for ' . $label );
        }

        expect_same( true, Early::sync( array_replace( $settings, [ 'early' => false ] ) ), 'Turning the early setting off detaches' );
        expect_same( false, Early::owned(), 'No owned reader remains when early serving is off' );
        $thirdParty = "<?php\n// Another plugin owns this fixture.\n";
        expect_same( strlen( $thirdParty ), file_put_contents( $dropin, $thirdParty ), 'Create the third-party fixture' );
        expect_same( false, Early::sync( $settings ), 'Leave an independently owned drop-in installed' );
        expect_same( true, Early::remove(), 'Do not remove independently owned drop-ins on disable' );
        expect_same( $thirdParty, file_get_contents( $dropin ), 'Third-party drop-in bytes stay intact' );

        echo "Early reader attachment lifecycle checks passed.\n";
    } finally {
        $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $files as $entry ) {
            if ( $entry->isDir() && ! $entry->isLink() ) {
                rmdir( $entry->getPathname() );
            } else {
                unlink( $entry->getPathname() );
            }
        }
        rmdir( $root );
    }
}
