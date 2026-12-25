<?php

namespace YangSheep\Cache\Database;

defined( 'ABSPATH' ) || exit;

final class YSCacheSettingsRepo {
    public const DEFAULT_TTL_SECONDS = 28800;
    /** 頁面內的訪客 nonce 至少有效 12 小時，快取壽命不能超過這個範圍。 */
    public const MAX_TTL_SECONDS = 43200;
    private const PAGE_PREFIX = 'page:';
    private const MAX_HTML_AGE = 604800 + 86400;
    private static array $settings = [];
    /** 這次請求讀不到設定的資料表（readable()）。 */
    private static array $unread = [];
    /** 這次請求已經刪過過期頁面世代的資料表。 */
    private static array $expiredDeleted = [];

    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'ys_cache_settings';
    }

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collation = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$table} (
            setting_name varchar(64) NOT NULL,
            setting_value longtext NOT NULL,
            PRIMARY KEY  (setting_name)
        ) {$collation};" );
    }

    /**
     * 資料表裡有存過的設定（第一次安裝時沒有；停用時 YSCache::disable() 會存一次）。讀不到時當成有：啟用外掛時不會把它當成第一次安裝，
     * 打開網站管理員關掉的快取。
     */
    public static function stored(): bool {
        return self::read( self::table() ) !== null;
    }

    public static function defaults(): array {
        return [
            'enabled'         => false,
            'ttl_seconds'     => self::DEFAULT_TTL_SECONDS,
            'ttl_unit'        => 's',
            'auto_purge'      => true,
            // 內容變更時永遠一併清除的本站路徑（每行一條、不支援萬用字元、最多 50 行）。
            'always_purge'    => '',
            'auto_detect'     => true,
            'early'           => true,
            // 購物車有商品的顧客也送快取頁面（與 WP Rocket 相同）：迷你購物車由 WooCommerce 購物車片段更新，購物車、結帳與帳戶頁
            // 一律不快取，也不會從這些顧客的渲染寫入。已存過設定的網站保留原本的選擇。
            'serve_cart_visitors' => true,
            // YS CART 購物車有商品的訪客也送快取頁面，件數由 YS CART 的腳本更新。需要 YS CART 3.0.7；YS CART 不允許時沒有作用。
            'serve_ys_cart_visitors' => false,
            // 電腦與手機共用同一份頁面（內容不因裝置而異的網站）：每頁只產生、只存一次。
            'share_devices'   => false,
            'preload'         => true,
            // 預載速度：每輪（每分鐘）最多替幾個網址送出請求、每個請求之間間隔幾秒，預設與 WP Rocket 相同
            // （YSCachePreload::DEFAULT_RUN_PAGES、DEFAULT_DELAY）；不預載的分組（YSCachePreload::TARGETS），預設全部預載。
            'preload_pages'   => 45,
            'preload_delay'   => 0.5,
            'preload_skip'    => [],
            // 不預載的路徑（每行一條，* 為萬用字元，與 exclude_paths 的寫法相同）：照常快取，只是預載不主動產生。
            'preload_exclude' => '',
            'prefetch'        => true,
            // OPcache 與物件快取（Redis）的定期整理，和頁面快取各自獨立（YSCacheUpkeep）：滿了才清、每天、每週或不清；
            // 沒有上限的 Redis 用超過幾 MB 就清；離峰時段從幾點開始（網站時區）。
            'opcache_upkeep'  => 'full',
            'object_upkeep'   => 'full',
            'object_limit_mb' => 256,
            'upkeep_hour'     => 5,
            'ignore_params'   => '',
            // 另外快取的查詢參數（每行一個）：依參數值各存一份；YS CART 啟用時，它的商品、分類與分頁參數固定列入。
            'cache_query_params' => '',
            // 搜尋結果也快取：每個字詞各存一份，最多一小時（YSCacheEarlyStore::SEARCH_TTL）。
            'cache_search'    => false,
            // 0.1 版設定，只在遷移時讀取。
            'early_paths'     => '',
            'early_pixel_shell' => false,
            'guest_template' => false,
            'exclude_paths'   => '',
            'exclude_cookies' => '',
            'exclude_agents'  => '',
            'ttl_paths'       => '',
            'public_cf7_paths' => '',
            'public_form_fragments' => false,
            'providers'       => [],
            'assets'          => [],
        ];
    }

    /**
     * 存著的設定，沒有的欄位以預設值補上。資料庫讀不到時是這次請求先前讀到的；從來沒有讀到過就是預設值，這時不能據此改寫任何東西
     * （readable()）。
     */
    public static function get( bool $fresh = false ): array {
        $table = self::table();
        if ( $fresh || ! ( isset( self::$settings[ $table ] ) || isset( self::$unread[ $table ] ) ) ) {
            $value = self::read( $table );
            if ( $value === false ) {
                self::$unread[ $table ] = true;
                return self::$settings[ $table ] ?? self::defaults();
            }
            unset( self::$unread[ $table ] );
            $stored = is_string( $value ) ? json_decode( $value, true ) : null;
            $stored = is_array( $stored ) ? $stored : [];
            if ( ! isset( $stored['ttl_seconds'] ) && isset( $stored['ttl'] ) ) {
                $stored['ttl_seconds'] = self::legacyTtlToSeconds( $stored['ttl'] );
            }
            unset( $stored['ttl'] );
            self::$settings[ $table ] = array_replace( self::defaults(), $stored );
        }
        return self::$settings[ $table ] ?? self::defaults();
    }

    /**
     * get() 給的是網站的設定（還沒有存過時是預設值）。false：這次請求讀不到，給的只是預設值，存回去或照它關掉提前快取都不對。
     * $fresh：最近一次讀取也要成功；先前讀到、重讀時失敗，手上的可能已經被別的請求改過。
     */
    public static function readable( bool $fresh = false ): bool {
        self::get();
        $table = self::table();
        return isset( self::$settings[ $table ] ) && ! ( $fresh && isset( self::$unread[ $table ] ) );
    }

    /**
     * 資料表裡的設定；還沒有存過是 null，讀不到是 false。get_var() 分不出這兩種，沒有值時用 query() 再問一次：它在查詢失敗時回傳 false。
     * 連線剛好斷掉時 wpdb 在下一次查詢會重新連線，這一次多半就讀到了。
     */
    private static function read( string $table ): string|false|null {
        global $wpdb;
        $query = "SELECT setting_value FROM {$table} WHERE setting_name = 'settings'";
        $value = $wpdb->get_var( $query );
        if ( $value !== null ) {
            return (string) $value;
        }
        $found = $wpdb->query( $query );
        return $found === false ? false : ( $found ? $wpdb->get_var() : null );
    }

    public static function legacyTtlToSeconds( $minutes ): int {
        return max( 1, min( 1440, (int) $minutes ) ) * 60;
    }

    public static function save( array $settings ): bool {
        global $wpdb;
        $encoded = wp_json_encode( $settings );
        if ( ! is_string( $encoded ) ) {
            return false;
        }
        $table = self::table();
        $result = $wpdb->replace( $table, [ 'setting_name' => 'settings', 'setting_value' => $encoded ] );
        if ( false === $result ) {
            return false;
        }
        self::$settings[ $table ] = $settings;
        return true;
    }

    public static function generation(): string {
        global $wpdb;
        $table = self::table();
        $value = $wpdb->get_var( "SELECT setting_value FROM {$table} WHERE setting_name = 'generation'" );
        return is_string( $value ) ? $value : '0';
    }

    /** 清除全站。$reason 是記下的原因（YSCacheClears）；沒有說明時是正在執行的掛鉤。 */
    public static function invalidate( string $reason = '' ): bool {
        global $wpdb;
        if ( class_exists( '\YangSheep\Cache\YSCacheEarly' ) && ! \YangSheep\Cache\YSCacheEarly::invalidate( null, $reason ) ) {
            return false;
        }
        // 快取標籤的索引：頁面都不在了。
        if ( class_exists( '\YangSheep\Cache\YSCacheTagIndex' ) ) {
            \YangSheep\Cache\YSCacheTagIndex::clear();
        }
        $saved = false !== $wpdb->replace( self::table(), [
            'setting_name'  => 'generation',
            'setting_value' => wp_generate_uuid4(),
        ] );
        // 提前快取清除時已經記下（同一個請求只記一次）；這裡是沒有提前快取的網站。
        if ( $saved && class_exists( '\YangSheep\Cache\YSCacheClears' ) ) {
            \YangSheep\Cache\YSCacheClears::record( $reason );
        }
        if ( $saved && function_exists( 'do_action' ) ) {
            /** 全站快取已清除（預載會重新排入所有公開網址）。 */
            do_action( 'ys_cache_purged_all' );
        }
        return $saved;
    }

    /** Return the site and page generations in one indexed query. */
    public static function pageGenerations( string $path ): array {
        global $wpdb;
        $table = self::table();
        $key = self::pageKey( $path );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT setting_name, setting_value FROM {$table} WHERE setting_name IN ('generation', %s)",
            $key
        ) );
        $generations = [ 'generation' => '0', $key => '0' ];
        foreach ( (array) $rows as $row ) {
            $generations[ $row->setting_name ] = $row->setting_value;
        }
        return [ $generations['generation'], $generations[ $key ] ];
    }

    /**
     * 清除一個路徑群組。$preload 為 false 時不通知預載（ys_cache_purged_page），用於多半不存在、只是保險起見清除的路徑。
     */
    public static function invalidatePage( string $path, bool $preload = true ): bool {
        global $wpdb;
        if ( class_exists( '\YangSheep\Cache\YSCacheEarly' ) && ! \YangSheep\Cache\YSCacheEarly::invalidate( $path ) ) {
            return false;
        }
        $table = self::table();
        // 數字結尾的路徑另有它自己的分頁群組（YSCacheEarlyStore::purgeGroups()）。
        $groups = class_exists( '\YangSheep\Cache\YSCacheEarlyStore' ) ? \YangSheep\Cache\YSCacheEarlyStore::purgeGroups( $path )
            : [ rtrim( rawurldecode( $path ), '/' ) ?: '/' ];
        $value = sprintf( '%010d:%s', time(), wp_generate_uuid4() );
        foreach ( $groups as $group ) {
            if ( false === $wpdb->replace( $table, [ 'setting_name' => self::groupKey( $group ), 'setting_value' => $value ] ) ) {
                return false;
            }
        }
        // 被它取代的檔案都過期後，世代就不必再記。這句查詢要看過每一筆世代，清過的頁面有兩萬個時要 18 毫秒，是清除本身的十幾倍：
        // 批次匯入與排程一次清幾百頁，一次請求只刪一次。
        if ( ! isset( self::$expiredDeleted[ $table ] ) ) {
            self::$expiredDeleted[ $table ] = true;
            $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$table} WHERE setting_name LIKE %s AND setting_value < %s LIMIT 1000",
                self::PAGE_PREFIX . '%',
                sprintf( '%010d:', time() - self::MAX_HTML_AGE )
            ) );
        }
        if ( $preload && function_exists( 'do_action' ) ) {
            /** 單一路徑群組的快取已清除（預載會重新產生這個路徑）。 */
            do_action( 'ys_cache_purged_page', $path );
        }
        return true;
    }

    /**
     * 這些商品（YS CART 的編號）到 $at 為止的改變處理完了：頁面清了，連到它們的頁面也排入了。不能用頁面世代代替：頁面也會因為別的原因清除
     * （清除此頁；代稱是數字的商品和商店頁同一組），那時連到它的頁面沒有清。名稱以 page: 開頭，過期的由 invalidatePage() 一起刪除。
     */
    public static function noteItems( array $ids, int $at ): void {
        global $wpdb;
        $table = self::table();
        foreach ( array_chunk( $ids, 300 ) as $some ) {
            $values = [];
            foreach ( $some as $id ) {
                array_push( $values, self::groupKey( 'item ' . $id ), sprintf( '%010d:', $at ) );
            }
            $rows = implode( ', ', array_fill( 0, count( $some ), '(%s, %s)' ) );
            $wpdb->query( $wpdb->prepare( "REPLACE INTO {$table} (setting_name, setting_value) VALUES {$rows}", $values ) );
        }
    }

    /** noteItems() 記下的時間；沒有時是 0。 */
    public static function itemTime( int $id ): int {
        global $wpdb;
        $table = self::table();
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT setting_value FROM {$table} WHERE setting_name = %s", self::groupKey( 'item ' . $id ) ) );
    }

    private static function pageKey( string $path ): string {
        // 與早期儲存區相同的群組規則：大小寫變體、分頁與留言分頁跟主頁共用同一個世代。
        $path = class_exists( '\YangSheep\Cache\YSCacheEarlyStore' )
            ? \YangSheep\Cache\YSCacheEarlyStore::groupPath( $path )
            : ( rtrim( rawurldecode( $path ), '/' ) ?: '/' );
        return self::groupKey( $path );
    }

    /** 群組路徑（已套用群組規則）的世代鍵。 */
    private static function groupKey( string $group ): string {
        return self::PAGE_PREFIX . substr( hash( 'sha256', $group ), 0, 64 - strlen( self::PAGE_PREFIX ) );
    }

    public static function readPurgeRecord( string $name ): array {
        global $wpdb;
        $table = self::table();
        $value = $wpdb->get_var( $wpdb->prepare(
            "SELECT setting_value FROM {$table} WHERE setting_name = %s",
            $name
        ) );
        $record = is_string( $value ) ? json_decode( $value, true ) : null;
        return is_array( $record ) ? $record : [];
    }

    public static function writePurgeRecord( string $name, array $record ): bool {
        global $wpdb;
        $value = wp_json_encode( $record );
        return is_string( $value ) && false !== $wpdb->replace( self::table(), [
            'setting_name' => $name,
            'setting_value' => $value,
        ] );
    }

    public static function changePurgeRecord( string $name, ?array $previous, ?array $next ): bool {
        global $wpdb;
        if ( $previous === null ) {
            $value = $next === null ? false : wp_json_encode( $next );
            if ( ! is_string( $value ) ) {
                return false;
            }
            $table = self::table();
            return 1 === $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO {$table} (setting_name, setting_value) VALUES (%s, %s)",
                $name,
                $value
            ) );
        }
        $expected = [ 'setting_name' => $name, 'setting_value' => wp_json_encode( $previous ) ];
        if ( $next === null ) {
            return 1 === $wpdb->delete( self::table(), $expected );
        }
        return 1 === $wpdb->update( self::table(), [ 'setting_value' => wp_json_encode( $next ) ], $expected );
    }
}
