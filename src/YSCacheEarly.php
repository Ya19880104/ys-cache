<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 管理 wp-content/advanced-cache.php：WordPress 載入前，替所有公開網址送出已快取的完整 HTML。
 *
 * 送出規則與 WP Rocket 相同（cookie 排除清單、忽略追蹤參數、另外快取的參數依值各存一份、桌機與手機兩種變體）；
 * 寫入規則較嚴格，見 YSCacheEarlyRequest::writerPath() 與 YSCache 的寫入檢查。
 */
final class YSCacheEarly {
    private const MARK = "<?php\n// YS CACHE guest reader v1";
    /**
     * 已存頁面的版本，寫在 drop-in 的第三行。快取檔的格式、鍵、存下的 HTML（後處理）或「可不可以存」的規則改變時一定要加 1：更新外掛後就會
     * 清除全站。沒有加時，只差外掛版本號的更新保留已存的頁面（maybeUpgrade()）。
     * 5：YS CART 的溫層屬性緊接在前一個屬性後面的頁面不再存（YSCacheEarlyStore::validHtml()）。
     * beta.25 沒有加：只改了 PCRE 比對不完的排除規則，一般的規則與網址不受影響，不值得每個網站都清除一次；真的有這種頁面，最久到效期結束。
     */
    public const PAGES_VERSION = 5;
    /** 上面的數字從這一版起才照規則維護：從更舊的版本更新一律清除全站。 */
    private const PAGES_VERSION_SINCE = '0.2.0-beta.15';
    /** drop-in 的 catch 這一行：開頭到這一行（含）的 md5 是這份 drop-in 的編號（dropinId()）。 */
    private const CATCH_LINE = "} catch ( \\Throwable \$ysError ) {\n";
    private const NONCE_MARGIN = 300;
    /** 最近一次算出的語言建議清單（見 suggestionLanguages()）。 */
    public const LANGUAGES_OPTION = 'ys_cache_suggestion_languages';
    /** invalidate() 清不掉而卸下 drop-in 時記下的選項，值是最近一次卸下或網頁請求嘗試重新接上的時間（見 maybeReattach()）。 */
    public const REATTACH_OPTION = 'ys_cache_early_reattach';
    /** 卸下或接回失敗之後，下一次嘗試接回前至少等待的秒數。 */
    private const REATTACH_RETRY = 300;
    /** 卸下期間清不到儲存區的清除最多每隔這麼多秒更新一次接回紀錄（postponeReattach()）。 */
    private const REATTACH_REFRESH = 60;
    private static ?string $directory = null;
    private static ?array $config = null;
    private static ?bool $storeReady = null;
    /** YS CART 編輯器存檔前的 slug 與是否公開（rememberYsCartRows()）。 */
    private static array $ysCartBefore = [ 'product' => [], 'category' => [] ];
    /** 即將隱藏的文章在狀態改變之前算好的各語言網址（以文章 ID 為鍵，post_updated 用完就丟）。 */
    private static array $hiding = [];

    public static function observeChanges(): void {
        foreach ( [ 'added_option', 'updated_option', 'deleted_option' ] as $hook ) {
            add_action( $hook, static function ( $option ): void {
                $option = is_scalar( $option ) ? (string) $option : '';
                // permalink_structure：副本記著另一種結尾斜線要轉到哪裡（YSCacheIntegrations::redirectsOtherSlash()）。
                if ( in_array( $option, YSCacheInvalidation::CLOSED_SITE_OPTIONS, true ) || preg_match( '/^(?:active_plugins$|template$|stylesheet$|home$|siteurl$|blog_public$|permalink_structure$|'
                    . 'pys_(?:core|facebook|ga|google_ads|consent|pbid_secret)$|xoo-el-|cpfence|'
                    . 'woocommerce_(?:coming_soon|store_pages_only|cart_page_id|checkout_page_id|myaccount_page_id|default_customer_address|currency|calc_taxes)$|'
                    // TranslatePress 的各組設定（附加元件頁開關 Multiple Domains、SEO Pack 等，與 YSCacheInvalidation 的清單相同）：
                    // 關閉自動清除時也要清提前快取，快取頁的 hreflang 與語言切換連結才不會停在舊設定。Polylang 的設定也一樣，
                    // 讀取器還依副本裡記下的預設語言與「偵測瀏覽器語言」決定要不要送出首頁。
                    . 'trp_(?:settings|advanced_settings|language_switcher_settings|add_ons_settings|ald_settings)$|ys_tp_settings$|polylang$)/i', $option ) ) {
                    self::invalidateSite( $option );
                }
            } );
        }
        // Polylang 的語言（language 分類）新增、修改或刪除時 polylang 選項不一定改變：副本裡記下的語言清單同樣過時，一樣清除。
        foreach ( [ 'created_term', 'edited_term', 'delete_term' ] as $hook ) {
            add_action( $hook, static function ( $term, $termTaxonomy = 0, $taxonomy = '' ): void {
                if ( $taxonomy === 'language' ) {
                    self::invalidateSite( 'language ' . (int) $term );
                }
            }, 10, 3 );
        }
        add_action( 'admin_init', static function (): void {
            // PixelYourSite 12 的設定寫在自己的資料表，從管理請求判斷。
            $action = $_POST['action'] ?? '';
            if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) === 'POST' && current_user_can( 'manage_options' )
                && ( isset( $_POST['pys'] ) || ( is_string( $action ) && str_starts_with( $action, 'pys_save_' ) ) ) ) {
                add_action( 'shutdown', static function (): void { self::invalidateSite( 'pixelyoursite' ); }, PHP_INT_MAX );
            }
        } );
        add_action( 'upgrader_process_complete', static function (): void { self::invalidateSite(); }, 10, 0 );
        // 啟用的外掛清單寫入之後（涵蓋靜默停用）：有外掛被移除才讓下一個請求重新判斷語言建議。逐頁停用外掛的工具不會寫入這個選項。
        add_action( 'update_option_active_plugins', [ self::class, 'activePluginsChanged' ], 10, 2 );
        // 一般內容編輯由 YSCacheInvalidation 依「自動清除」設定處理；隱藏內容（下架、設為私人、改密碼、刪除）不論設定都要清掉，
        // 讀取器在 WordPress 載入前送出，不會再檢查文章狀態或密碼。沒有公開頁面的類型（折價券、表單紀錄）不在此列，見 hasPage()。
        // 各語言網址在狀態改變之前先算好：舊版 SEO Pack 的翻譯網址依文章「目前」的狀態產生，改成草稿、待審或移到回收桶之後，
        // 就只算得出 ?page_id= 或原文路徑，清不到翻譯後的副本。
        add_action( 'pre_post_update', static function ( $id, $data = [] ): void {
            $post = function_exists( 'get_post' ) ? get_post( (int) $id ) : null;
            if ( self::hasPage( $post ) && $post->post_status === 'publish' && is_array( $data )
                && ( ( $data['post_status'] ?? 'publish' ) !== 'publish' || (string) ( $data['post_password'] ?? $post->post_password ) !== $post->post_password ) ) {
                self::$hiding[ (int) $id ] ??= self::translatedTargets( get_permalink( $post ) );
            }
        }, 10, 2 );
        // 移到回收桶時，WordPress 在觸發 pre_post_update 之前就把 slug 改成「slug__trashed」（直接寫入資料庫），這時算出的翻譯網址
        // 不是被快取的那一個：在 wp_trash_post（改名之前）先算好。
        add_action( 'wp_trash_post', static function ( $id ): void {
            $post = function_exists( 'get_post' ) ? get_post( (int) $id ) : null;
            if ( self::hasPage( $post ) && $post->post_status === 'publish' ) {
                self::$hiding[ (int) $id ] = self::translatedTargets( get_permalink( $post ) );
            }
        }, 10, 1 );
        add_action( 'post_updated', static function ( $id, $after = null, $before = null ): void {
            if ( self::hasPage( $before ) && $after instanceof \WP_Post && $before->post_status === 'publish' &&
                ( $after->post_status !== 'publish' || $after->post_password !== $before->post_password ) ) {
                self::invalidateTranslatedUrl( get_permalink( $before ), self::$hiding[ (int) $id ] ?? null );
            }
            unset( self::$hiding[ (int) $id ] );
        }, 10, 3 );
        add_action( 'before_delete_post', static function ( $id, $post = null ): void {
            $post = $post instanceof \WP_Post ? $post : get_post( (int) $id );
            if ( self::hasPage( $post ) && $post->post_status === 'publish' ) {
                self::invalidateTranslatedUrl( get_permalink( $post ) );
            }
        }, 10, 2 );
        // YS CART 的商品與分類不是 WordPress 文章：移到回收桶、排程下架、改成不可購買的狀態，或停用、刪除分類時，
        // 同樣不論「自動清除」設定都清掉它們的網址（讀取器在 WordPress 檢查狀態之前送出）。只清這個商品或分類自己的網址；
        // YS CART 編輯器存檔前就不公開的內容（草稿再存一次）不清。存檔的掛鉤只拿得到新的 slug，舊的在 admin_init 先記下。
        add_action( 'admin_init', [ self::class, 'rememberYsCartRows' ], 0, 0 );
        add_action( 'ys_ec_product_saved', static function ( $id, $changes = [], $update = true ): void {
            // 新增與複製的商品之前不可能公開，不會有副本。
            if ( $update && is_array( $changes ) && isset( $changes['status'] ) && ! in_array( $changes['status'], self::purchasableStatuses(), true ) ) {
                self::invalidateYsCartProduct( (int) $id );
            }
        }, 10, 3 );
        add_action( 'ys_ec_product_deleted', static function ( $id, $mode = 'trash' ): void {
            // 永久刪除的商品原本就在回收桶（移到回收桶時已清除），資料也已不在。
            if ( $mode !== 'force' ) {
                self::invalidateYsCartProduct( (int) $id );
            }
        }, 10, 2 );
        add_action( 'ys_ec_product_auto_unpublished', static function ( $id ): void {
            self::invalidateYsCartProduct( (int) $id );
        }, 10, 1 );
        add_action( 'ys_ec_category_saved', static function ( $id, $changes = [], $update = true ): void {
            if ( $update && is_array( $changes ) && array_key_exists( 'is_active', $changes ) && ! (int) $changes['is_active'] ) {
                self::invalidateYsCartCategory( (int) $id );
            }
        }, 10, 3 );
        add_action( 'ys_ec_category_deleted', static function ( $id ): void {
            self::invalidateYsCartCategory( (int) $id );
        }, 10, 1 );
    }

    /**
     * 有公開頁面顯示這篇文章。折價券、表單紀錄這類沒有公開頁面的類型不會有副本，而它們的固定網址是 /?post_type=…&p=…：
     * 只看路徑會清掉首頁，在翻譯網址換算不出來的網站（Weglot、ConveyThis）則會清掉整個提前快取。
     * WooCommerce 的商品變體也不是公開類型，但它的固定網址是父商品的，父商品頁列出它的選項與價格。
     */
    private static function hasPage( $post ): bool {
        return $post instanceof \WP_Post && ( $post->post_type === 'product_variation' || is_post_type_viewable( $post->post_type ) );
    }

    /**
     * YS CART 的後台在頁面輸出時才存檔（晚於 admin_init）：先記下存檔前的 slug 與是否公開。
     * 涵蓋編輯器表單、商品列表的批次動作，以及列表上的刪除與還原連結。同一次存檔改了 slug 時，舊網址也要清除；
     * 存檔前就不公開的內容（草稿、回收桶、已停用的分類）不必清除。只讀取資料，不影響 YS CART 的存檔。
     */
    public static function rememberYsCartRows(): void {
        if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $post = ( $_SERVER['REQUEST_METHOD'] ?? '' ) === 'POST';
        $ids = [ 'product' => [], 'category' => [] ];
        if ( $post && isset( $_POST['_ys_ec_product_nonce'] ) && is_scalar( $_POST['product_id'] ?? null ) ) {
            $ids['product'][] = (int) $_POST['product_id'];
        }
        if ( $post && isset( $_POST['_ys_ec_category_nonce'] ) && is_scalar( $_POST['category_id'] ?? null ) ) {
            $ids['category'][] = (int) $_POST['category_id'];
        }
        if ( $post && isset( $_POST['_ys_ec_product_bulk_nonce'] ) && is_array( $_POST['product_ids'] ?? null ) ) {
            foreach ( array_slice( $_POST['product_ids'], 0, 200 ) as $id ) {
                if ( is_scalar( $id ) ) {
                    $ids['product'][] = (int) $id;
                }
            }
        }
        $page = is_string( $_GET['page'] ?? null ) ? $_GET['page'] : '';
        $id = is_scalar( $_GET['id'] ?? null ) ? (int) $_GET['id'] : 0;
        if ( $id > 0 && in_array( $_GET['action'] ?? '', [ 'delete', 'restore' ], true ) ) {
            if ( $page === 'ys-ec-products' ) {
                $ids['product'][] = $id;
            } elseif ( $page === 'ys-ec-categories' ) {
                $ids['category'][] = $id;
            }
        }
        $models = [ 'product' => 'YangSheep\Ecommerce\Models\YSProduct', 'category' => 'YangSheep\Ecommerce\Models\YSCategory' ];
        foreach ( $ids as $type => $list ) {
            foreach ( array_unique( array_filter( $list, static fn ( int $id ): bool => $id > 0 ) ) as $id ) {
                $row = is_callable( [ $models[ $type ], 'find' ] ) ? $models[ $type ]::find( $id ) : null;
                if ( is_object( $row ) ) {
                    self::$ysCartBefore[ $type ][ $id ] = [
                        'slug' => (string) ( $row->slug ?? '' ),
                        'public' => $type === 'product' ? in_array( (string) ( $row->status ?? '' ), self::purchasableStatuses(), true ) : (bool) ( $row->is_active ?? true ),
                    ];
                }
            }
        }
    }

    /** YS CART 可購買的商品狀態（與 YSProduct::is_purchasable_status() 同源）。 */
    private static function purchasableStatuses(): array {
        $model = 'YangSheep\Ecommerce\Models\YSProduct';
        return is_callable( [ $model, 'purchasable_statuses' ] ) ? (array) $model::purchasable_statuses() : [ 'publish', 'hidden' ];
    }

    /**
     * YS CART 商品不再公開：清掉它的商品網址、友善網址與預覽網址（含存檔前的舊 slug）。找不到商品時清除全站。
     * 沒有 slug 的商品只有預覽網址（?product=<商品 ID>），一樣要清除。
     */
    private static function invalidateYsCartProduct( int $id ): void {
        $before = self::$ysCartBefore['product'][ $id ] ?? null;
        if ( $before !== null && ! $before['public'] ) {
            return;
        }
        $model = 'YangSheep\Ecommerce\Models\YSProduct';
        $resolver = 'YangSheep\Ecommerce\Services\Setup\YSPageResolver';
        $product = $id > 0 && is_callable( [ $model, 'find' ] ) ? $model::find( $id ) : null;
        if ( ! is_object( $product ) || ! is_callable( [ $resolver, 'product_url' ] ) ) {
            self::invalidate();
            return;
        }
        $urls = [];
        $slugs = array_unique( [ (string) ( $product->slug ?? '' ), (string) ( $before['slug'] ?? $product->slug ?? '' ) ] );
        foreach ( $slugs as $slug ) {
            // 預覽網址不論有沒有 slug 都要清除；沒有 slug 時 product_url() 是商店頁本身，不清。
            if ( is_callable( [ $resolver, 'product_preview_url' ] ) ) {
                $urls[] = (string) $resolver::product_preview_url( $slug, $id );
            }
            if ( $slug !== '' ) {
                $urls[] = (string) $resolver::product_url( $slug );
                $urls[] = self::ysCartFriendlyUrl( $slug, '' );
            }
        }
        self::invalidateYsCartUrls( array_values( array_filter( $urls ) ), false );
    }

    /** YS CART 分類停用或刪除：清掉它的分類網址（含存檔前的舊 slug）與所有分頁。找不到分類時清除全站。 */
    private static function invalidateYsCartCategory( int $id ): void {
        $before = self::$ysCartBefore['category'][ $id ] ?? null;
        if ( $before !== null && ! $before['public'] ) {
            return;
        }
        $model = 'YangSheep\Ecommerce\Models\YSCategory';
        $resolver = 'YangSheep\Ecommerce\Services\Setup\YSPageResolver';
        $category = $id > 0 && is_callable( [ $model, 'find' ] ) ? $model::find( $id ) : null;
        if ( ! is_object( $category ) || ! is_callable( [ $resolver, 'category_url' ] ) ) {
            self::invalidate();
            return;
        }
        $urls = [];
        foreach ( array_unique( array_filter( [ (string) ( $category->slug ?? '' ), (string) ( $before['slug'] ?? '' ) ] ) ) as $slug ) {
            $urls[] = (string) $resolver::category_url( $slug );
            $urls[] = self::ysCartFriendlyUrl( $slug, 'category/' );
        }
        self::invalidateYsCartUrls( array_filter( $urls ), true );
    }

    /**
     * YS CART 的友善網址（/<前綴>/<slug>/、/<前綴>/category/<slug>/）。YS CART 關閉友善連結時連結改成 ?product=，
     * 但舊連結或外部連結仍能以友善網址進入、也會被快取，所以下架時兩種形狀都要清除。
     * YS CART 的路由規則接受任何字元：slug 含中文等字元時，YS CART 雖然以 ?product= 連結，/<前綴>/<編碼的 slug>/ 仍會顯示商品
     * （例如沿用 WooCommerce 搬家前的商品網址），也一起清除。sanitize_title() 產生的就是小寫十六進位的標準路徑。
     */
    private static function ysCartFriendlyUrl( string $slug, string $section ): string {
        $routing = 'YangSheep\Ecommerce\Bootstrap\YSShopRoutingBootstrap';
        $slug = function_exists( 'sanitize_title' ) ? sanitize_title( $slug ) : $slug;
        if ( ! is_callable( [ $routing, 'route_base' ] ) || $slug === '' || str_contains( $slug, '/' ) ) {
            return '';
        }
        return home_url( '/' . (string) $routing::route_base() . '/' . $section . $slug . '/' );
    }

    /**
     * 清除 YS CART 商品或分類的網址（加上 TranslatePress 的各語言網址）：
     * - 友善網址（沒有查詢字串）是這個商品或分類自己的路徑群組：一律清除，連同它的分頁與參數副本，也讓正在渲染的舊內容寫不進去；
     * - 商店頁上的 ?ys_ec_cat=：清除商店頁的路徑群組（分類的分頁副本都在這裡；停用分類很少發生）；
     * - 商店頁上的 ?product=：確實有副本才清除商店頁的路徑群組（寫入端寫入前會重新確認商品可購買，正在渲染的舊內容寫不進去）。
     * YS CART 沒有設定商店頁時，任何嵌入商品列表的頁面都可能有 ?product= 或 ?ys_ec_cat= 副本，改為清除全站；
     * 翻譯頁的網址換算不出來時（YSCacheIntegrations::hasUnmappedTranslations()）也一樣。
     */
    private static function invalidateYsCartUrls( array $urls, bool $category ): void {
        $resolver = 'YangSheep\Ecommerce\Services\Setup\YSPageResolver';
        $hasQuery = array_filter( $urls, static fn ( string $url ): bool => (string) parse_url( $url, PHP_URL_QUERY ) !== '' ) !== [];
        if ( ( $hasQuery && ( ! is_callable( [ $resolver, 'page_id' ] ) || (int) $resolver::page_id( 'shop' ) <= 0 ) ) || self::hasUnmappedTranslations() ) {
            self::invalidate();
            return;
        }
        if ( class_exists( YSCacheIntegrations::class ) ) {
            foreach ( YSCacheIntegrations::translatedUrls( $urls ) as $translations ) {
                array_push( $urls, ...$translations );
            }
        }
        $config = self::$config ?? ( is_callable( [ YSCache::class, 'settings' ] ) ? self::config( YSCache::settings() ) : [] );
        $variants = YSCacheEarlyRequest::variants( $config );
        $directory = self::directory();
        // 網站本身網域的副本：語言網域存成 http:// 的請求或 WP-Cron、網站位址是 http 而命令列沒有 HTTPS 時，host() 是空字串。
        $host = self::storeHost();
        foreach ( array_unique( array_filter( $urls, 'is_string' ) ) as $url ) {
            $parts = parse_url( $url );
            if ( ! is_array( $parts ) || ! isset( $parts['path'] ) ) {
                continue;
            }
            $path = YSCacheEarlyStore::canonicalPath( (string) $parts['path'] );
            if ( ! isset( $parts['query'] ) || $category ) {
                self::invalidate( $path );
                continue;
            }
            $query = YSCacheEarlyRequest::queryParts( (string) $parts['query'], [ 'cache_query' => YSCacheEarlyRequest::YS_CART_QUERY_KEYS ] )['query'] ?? null;
            // 這個程序看不到儲存區（例如以其他使用者執行的命令列）時無從確認有沒有副本：照常清除，清不掉就卸下 drop-in。
            if ( $query !== null && $directory === '' ) {
                self::invalidate( $path );
                continue;
            }
            foreach ( $query === null ? [] : $variants as $variant ) {
                if ( YSCacheEarlyStore::cached( $directory, $host, $path, $variant, null, $query ) ) {
                    self::invalidate( $path );
                    break;
                }
            }
        }
    }

    /**
     * active_plugins 寫入之後：有外掛被移除（停用、靜默停用）時清掉語言建議紀錄。單純啟用或調整載入順序時保留，
     * 紀錄裡的外掛仍然啟用，清掉只會讓部分頁面不載入翻譯外掛的網站多改寫兩次 drop-in、多清兩次全站。
     */
    public static function activePluginsChanged( $old, $new = null ): void {
        if ( $new !== null && array_diff( array_filter( (array) $old, 'is_string' ), array_filter( (array) $new, 'is_string' ) ) !== [] ) {
            delete_option( self::LANGUAGES_OPTION );
        }
    }

    /**
     * 清除這個網址與 TranslatePress 各語言的網址（含 SEO Pack 翻譯過的 slug），以及 SEO Pack 翻譯分頁前綴後的分頁群組
     * （/de/beispiel-seite/seite/2/ 的群組是 /de/beispiel-seite/seite，不在 /de/beispiel-seite 底下）。$known 是狀態改變之前先算好的
     * 各語言網址（translatedTargets()），與現在算出的一起清除。翻譯頁的網址換算不出來時清除整個提前快取。
     *
     * @param array{urls:string[],paths:string[]}|null $known
     */
    private static function invalidateTranslatedUrl( $url, ?array $known = null ): void {
        if ( ! is_string( $url ) || $url === '' ) {
            return;
        }
        if ( self::hasUnmappedTranslations() ) {
            self::invalidate();
            return;
        }
        $targets = self::translatedTargets( $url );
        $urls = array_merge( [ $url ], $targets['urls'], $known['urls'] ?? [] );
        $paths = array_merge( $targets['paths'], $known['paths'] ?? [] );
        foreach ( array_unique( $urls ) as $target ) {
            self::invalidateUrl( $target );
        }
        foreach ( array_unique( $paths ) as $path ) {
            self::invalidate( $path );
        }
    }

    /** 見 YSCacheIntegrations::hasUnmappedTranslations()。 */
    private static function hasUnmappedTranslations(): bool {
        return class_exists( YSCacheIntegrations::class ) && YSCacheIntegrations::hasUnmappedTranslations();
    }

    /**
     * 網址的各語言網址與翻譯分頁路徑（沒有 TranslatePress 時都是空的）。
     *
     * @return array{urls:string[],paths:string[]}
     */
    private static function translatedTargets( $url ): array {
        if ( ! is_string( $url ) || $url === '' || ! class_exists( YSCacheIntegrations::class ) ) {
            return [ 'urls' => [], 'paths' => [] ];
        }
        return [ 'urls' => YSCacheIntegrations::translatedUrls( [ $url ] )[ $url ] ?? [], 'paths' => YSCacheIntegrations::paginationGroupPaths( [ $url ] ) ];
    }

    private static function invalidateUrl( $url ): void {
        $path = is_string( $url ) ? wp_parse_url( $url, PHP_URL_PATH ) : null;
        if ( is_string( $path ) && $path !== '' ) {
            self::invalidate( $path );
        }
    }

    public static function owned(): bool {
        $file = WP_CONTENT_DIR . '/advanced-cache.php';
        return ! is_link( $file ) && is_file( $file )
            && @file_get_contents( $file, false, null, 0, strlen( self::MARK ) ) === self::MARK;
    }

    public static function directory(): string {
        if ( self::$directory === null ) {
            $base = YSCacheStorage::directory();
            self::$directory = $base === '' ? '' : $base . '/early';
        }
        return self::$directory;
    }

    /**
     * drop-in 送出的主機：主機與連接埠取自 home 選項（get_option()，不經 home_url 篩選器；WP_HOME 常數與 option_home 篩選器
     * 照常生效），scheme 與 home_url() 相同。多語外掛會依請求的網域改寫 home_url()（TranslatePress 的 Multiple Domains 換成語言網域），
     * drop-in 的主機若跟著改變，每換一個網域就重寫 drop-in 並清除全站；提前快取開啟時語言網域不快取（讀取器與寫入端都只服務
     * 網站本身的網域）。home 本身依請求的主機改變的網站（以 $_SERVER['HTTP_HOST'] 組成 WP_HOME、
     * 依網域改寫 option_home 的外掛）每換一個主機仍會重寫 drop-in，文件建議固定 WP_HOME 或在伺服器把其他主機名稱轉址。
     */
    public static function host(): string {
        $request = wp_parse_url( home_url( '/' ) );
        return is_array( $request ) && ( $request['scheme'] ?? '' ) === 'https' ? self::storeHost() : '';
    }

    /**
     * 早期儲存區的主機鍵：home 選項的主機（小寫）與連接埠，不看這次請求的協定與 home_url()。語言網域（TranslatePress Multiple
     * Domains 存成 http://）或沒有 HTTPS 的請求，host() 是空字串，這裡仍是網站本身的主機。
     */
    public static function storeHost(): string {
        $home = function_exists( 'get_option' ) ? (string) get_option( 'home', '' ) : '';
        $stored = $home !== '' ? wp_parse_url( $home ) : wp_parse_url( home_url( '/' ) );
        return is_array( $stored ) && isset( $stored['host'] ) ? strtolower( $stored['host'] ) . ( isset( $stored['port'] ) ? ':' . $stored['port'] : '' ) : '';
    }

    /** 這次請求的 home_url() 是別的主機（TranslatePress Multiple Domains 的語言網域），不是網站本身。 */
    public static function foreignHomeRequest(): bool {
        $request = wp_parse_url( home_url( '/' ) );
        $site = (string) preg_replace( '~:[0-9]+\z~', '', self::storeHost() );
        return is_array( $request ) && isset( $request['host'] ) && $site !== '' && strtolower( $request['host'] ) !== $site;
    }

    /**
     * 提前快取在網站本身的網域運作：active()，或這次是語言網域的請求（home_url() 換成語言網域；存成 http:// 時 host() 是空字串，
     * active() 因此是 false），網站本身的讀取器與儲存區照常運作。語言網域觸發的 WP-Cron 不能因此取消預載或再清一次本機頁面。
     */
    public static function activeOnSite( array $settings ): bool {
        return self::active( $settings ) || ( self::foreignHomeRequest() && self::wanted( $settings ) && defined( 'WP_CACHE' ) && WP_CACHE
            && self::owned() && self::storeHost() !== '' && self::ensureStore() );
    }

    /** 舊版的路徑清單格式；0.2 起所有公開網址都送早期快取，只在遷移時讀取。 */
    public static function paths( string $input ): array {
        $paths = [];
        foreach ( preg_split( '/\r\n?|\n/', $input, -1, PREG_SPLIT_NO_EMPTY ) as $line ) {
            $line = trim( $line );
            if ( preg_match( '#\A/[a-zA-Z0-9_%./~-]*\z#D', $line ) && ! str_contains( $line, '..' )
                && ! str_contains( $line, '//' ) && strlen( $line ) <= 2048 ) {
                $paths[] = $line;
            }
        }
        return array_values( array_unique( $paths ) );
    }

    /** 設定是否要求早期快取（本機 HTML 模式，且沒有交給 CDN 快取 HTML）。 */
    public static function wanted( array $settings ): bool {
        return ! empty( $settings['early'] ) && YSCache::usesLocalHtml( $settings ) && ! YSCache::hasEdgeHtml( $settings )
            && ! self::automaticLanguageRedirect();
    }

    /**
     * 這個網站能用提前快取：設定要求（wanted()），WP_CACHE 開啟、不是多站台，而且網站位址是 HTTPS（sync() 接上 drop-in 的條件）。
     * 請求看不出 HTTPS 時（網站位址是 http、網頁由代理提供 https；命令列，或主機排程以純 http 直接呼叫原站的 wp-cron.php）
     * 以 drop-in 是否在為準：這種網站的 drop-in 只有 https 請求接得上，在就代表提前快取正為這個網站運作。網站位址是 https 時
     * 不看 drop-in 現在在不在：命令列的清除卸下 drop-in 時，提示與預載佇列仍然有意義。
     */
    public static function possible( array $settings ): bool {
        if ( ! self::wanted( $settings ) || ! defined( 'WP_CACHE' ) || ! WP_CACHE || ( function_exists( 'is_multisite' ) && is_multisite() ) ) {
            return false;
        }
        return self::host() !== '' || self::owned();
    }

    /** 早期讀取器已安裝，且這次請求可以使用寫入端。 */
    public static function active( array $settings ): bool {
        // WP_CACHE 關閉時 WordPress 不會載入 drop-in；儲存區不能用時也不能寫入。這兩種情況交還給舊的本機快取。
        return self::wanted( $settings ) && defined( 'WP_CACHE' ) && WP_CACHE && self::owned() && self::host() !== '' && self::ensureStore();
    }

    /** TranslatePress 官方自動偵測會依瀏覽器轉址，同一網址對不同訪客意義不同，不能共用。 */
    private static function automaticLanguageRedirect(): bool {
        return class_exists( '\TRP_IN_Automatic_Language_Detection' ) || class_exists( '\TRP_Automatic_Language_Detection' );
    }

    /**
     * 讀取器與寫入端共用的設定。
     *
     * @return array{directory:string,host:string,deny_cookies:array,deny_cookie_patterns:array,deny_agents:array,ignore_params:array,cache_query:array,cache_search:bool,share_devices:bool,never_store_paths:array,languages:array,language_hosts:array,translation_headers:array,writer_cookies:array,session_name:string,empty_cart_sessions:array,marked_cart_sessions:array}
     */
    public static function config( array $settings, bool $fresh = false ): array {
        if ( self::$config !== null && ! $fresh ) {
            return self::$config;
        }
        $deny = YSCacheEarlyRequest::DENY_COOKIES;
        if ( empty( $settings['serve_cart_visitors'] ) ) {
            array_push( $deny, ...YSCacheEarlyRequest::CART_COOKIES );
        }
        foreach ( [ 'LOGGED_IN_COOKIE', 'SECURE_AUTH_COOKIE', 'AUTH_COOKIE', 'PASS_COOKIE', 'USER_COOKIE' ] as $constant ) {
            if ( defined( $constant ) && is_string( constant( $constant ) ) && constant( $constant ) !== '' ) {
                $deny[] = constant( $constant );
            }
        }
        $custom = [];
        $patterns = [];
        foreach ( self::lines( $settings['exclude_cookies'] ?? '' ) as $name ) {
            // regex: 開頭的規則：讀取器以正規式比對名稱。升級途中舊的 YSCacheEarlyRequest 還沒有這個方法，那時也不會有這種規則。
            $pattern = stripos( $name, 'regex:' ) === 0 && is_callable( [ YSCacheEarlyRequest::class, 'regexSource' ] ) ? YSCacheEarlyRequest::regexSource( $name ) : null;
            if ( $pattern !== null ) {
                $patterns[] = $pattern;
            } elseif ( preg_match( '~\A[\x21-\x7e]{1,128}\z~', $name ) && ! str_contains( $name, '=' ) ) {
                $custom[] = rtrim( $name, '*' );
            }
        }
        array_push( $deny, ...$custom );
        // 管理員在「Cookie 排除」明列 YS CART 工作階段（或它的前綴）時，這些訪客一律交給 WordPress，不以空購物車標記放行。
        $emptyCartSessions = array_values( array_filter( [ YSCacheEmptyCart::SESSION_COOKIE ], static function ( string $session ) use ( $custom, $patterns ): bool {
            foreach ( $custom as $prefix ) {
                if ( $prefix !== '' && str_starts_with( $session, $prefix ) ) {
                    return false;
                }
            }
            foreach ( $patterns as $pattern ) {
                if ( YSCacheEarlyRequest::regexMatches( $pattern, $session ) ) {
                    return false;
                }
            }
            return true;
        } ) );
        $ignore = [];
        foreach ( self::lines( $settings['ignore_params'] ?? '' ) as $name ) {
            if ( preg_match( '~\A[a-zA-Z0-9_.\-\[\]]{1,64}\z~', $name ) ) {
                $ignore[] = strtolower( $name );
            }
        }
        $writer = (array) apply_filters( 'ys_cache_writer_cookie_prefixes', YSCacheEarlyRequest::ANALYTICS_COOKIES );
        $session = function_exists( 'session_name' ) ? (string) session_name() : '';
        $languages = self::suggestionLanguages();
        [ $slugs, $default ] = $languages ? self::languagePaths( $languages ) : [ [], '' ];
        return self::$config = [
            'directory'        => self::directory(),
            'host'             => self::host(),
            'deny_cookies'     => array_values( array_unique( array_filter( $deny, 'is_string' ) ) ),
            'deny_cookie_patterns' => array_values( array_unique( $patterns ) ),
            'deny_agents'      => self::lines( $settings['exclude_agents'] ?? '' ),
            'ignore_params'    => array_values( array_unique( $ignore ) ),
            'cache_query'      => self::cacheQueryKeys( $settings ),
            'cache_search'     => ! empty( $settings['cache_search'] ),
            'share_devices'    => ! empty( $settings['share_devices'] ),
            // 寫入端一律不存的路徑（排除路徑、公開表單路徑與商店私人頁）：讀取器交給 WordPress 時不拿掉這些頁面的追蹤參數。
            'never_store_paths' => array_values( array_unique( [ ...self::lines( $settings['exclude_paths'] ?? '' ), ...self::lines( $settings['public_cf7_paths'] ?? '' ),
                ...self::privatePagePaths() ] ) ),
            // 網站位址的路徑：判斷 slug 別名時不檢查這一段（YSCacheEarlyRequest::slugAlias()）。
            // 讀 home 選項（不經 home_url 篩選器）：TranslatePress 等多語外掛會依這次請求的語言改寫 home_url()（例如加上 /zh-tw/），
            // drop-in 內容若跟著改變，每次切換語言都會重新同步並清除全站。
            'home_path'        => rtrim( (string) wp_parse_url( (string) get_option( 'home', '' ), PHP_URL_PATH ), '/' ) . '/',
            'languages'        => $languages,
            'language_slugs'   => $slugs,
            'default_language' => $default,
            // TranslatePress Multiple Domains 的語言網域（已存的設定，不套用篩選器）：轉送主機的標頭指向它們時，讀取器交給 WordPress。
            'language_hosts'   => class_exists( YSCacheIntegrations::class ) ? YSCacheIntegrations::languageHostsFrom( self::storedOption( 'trp_settings' ) ) : [],
            // 翻譯服務抓原文頁時帶的標頭與網站啟用的語言：每個語言各存一份（YSCacheEarlyRequest::variant()）。
            'translation_headers' => self::translationHeaders(),
            'writer_cookies'   => array_values( array_filter( $writer, static fn ( $prefix ): bool => is_string( $prefix ) && $prefix !== '' ) ),
            'session_name'     => $session !== '' ? $session : 'PHPSESSID',
            // YS CART 的空購物車工作階段：YSCacheEmptyCart 確認購物車是空的才發出標記，讀取器看到相符的標記就送出快取。
            // 只依設定決定，不依這次請求有沒有載入 YS CART：逐頁停用外掛的工具或 YS CART 自己的相容性檢查讓某些請求沒有 YS CART 時，
            // drop-in 內容若跟著改變，每次切換都會重新同步並清除全站快取。沒有 YS CART 時不會有人發出標記。
            'empty_cart_sessions' => $emptyCartSessions,
            // 購物車有商品、帶著有效記號的 YS CART 工作階段（YSCacheEarlyRequest::markedCarts()）：店家打開設定才有。
            'marked_cart_sessions' => empty( $settings['serve_ys_cart_visitors'] ) ? [] : $emptyCartSessions,
            // WooCommerce 列在未經篩選的外掛清單：讀取器送出空購物車的迷你購物車片段（與 ysCartActive() 相同，只依已存的清單決定）。
            'woo_fragments'    => self::pluginListed( '~(?:\A|/)woocommerce\.php\z~' ),
            'fragments_homes'  => self::fragmentsHomes(),
        ];
    }

    /**
     * 迷你購物車片段的請求會送到的首頁路徑（WooCommerce 以 home_url() 組出 wc-ajax 網址），讀取器只送出這些路徑的片段：網站首頁。
     * TranslatePress 在自己的輸出緩衝裡處理非預設語言的回應（翻譯並拿掉 #!trpst# 標記），寫入端在它之前擷取，存到的是處理前的內容，
     * 所以語言首頁（/en/）不快取；預設語言也加子目錄時連首頁的 wc-ajax 網址都帶語言前綴，整個不快取。
     * Polylang：語言由網址目錄或子網域決定、而且預設語言不帶前綴也不放在子網域時，網站網域上沒有語言前綴的 /?wc-ajax=… 一律是預設語言，
     * 可以共用；每個語言一個網域時，網站網域就是預設語言的網域，也一樣。語言由內容決定，或預設語言也帶前綴、也放在子網域時，
     * 網站網域上的這個網址不屬於任何語言，Polylang 依訪客的 pll_language cookie 或瀏覽器語言決定，整個不快取。
     * 其他語言的子網域或網域不是網站主機，讀取器本來就交給 WordPress。
     * Weglot、Linguise：各語言的頁面可能向同一個 /?wc-ajax=… 要片段，它們依 Referer 的語言翻譯回應，整個不快取（weglot_version 在
     * Weglot 啟用時寫入，linguise_options 在 Linguise 存過設定後才有）。ConveyThis 不翻譯這種請求。
     * 只依已存的 home、trp_settings、polylang、weglot_version、linguise_options 選項與外掛清單決定，drop-in 內容不隨請求改變。
     */
    private static function fragmentsHomes(): array {
        $trp = self::storedOption( 'trp_settings' );
        if ( is_array( $trp ) && ( $trp['add-subdirectory-to-default-language'] ?? '' ) === 'yes' ) {
            return [];
        }
        // Polylang 啟用時就存有設定（啟用時建立）；沒有設定時（外掛清單無從判斷、Polylang 其實沒有啟用）不受限制。
        $polylang = self::pluginListed( '~(?:\A|/)polylang\.php\z~' ) ? self::storedOption( 'polylang' ) : null;
        if ( is_array( $polylang ) ) {
            $mode = is_numeric( $polylang['force_lang'] ?? null ) ? (int) $polylang['force_lang'] : 0;
            if ( $mode === 0 || ( in_array( $mode, [ 1, 2 ], true ) && empty( $polylang['hide_default'] ) ) ) {
                return [];
            }
        }
        foreach ( [ 'weglot' => 'weglot_version', 'linguise' => 'linguise_options' ] as $plugin => $option ) {
            if ( self::pluginListed( '~(?:\A|/)' . $plugin . '\.php\z~' ) && self::storedOption( $option ) !== null ) {
                return [];
            }
        }
        return [ rtrim( (string) wp_parse_url( (string) get_option( 'home', '' ), PHP_URL_PATH ), '/' ) . '/' ];
    }

    /**
     * 翻譯服務替某個語言抓原文頁時帶的標頭 => 網站啟用的語言（預設語言不會有人來抓），見 YSCacheEarlyRequest::TRANSLATION_HEADERS。
     * GTranslate 只有付費版（子目錄 pro_version、子網域 enterprise_version）經過翻譯網路；免費版在瀏覽器裡翻譯。
     * 只依外掛清單與已存的設定決定，drop-in 內容不隨請求改變。
     *
     * @return array<string,string[]>
     */
    private static function translationHeaders(): array {
        $languages = static fn ( array $codes, $default ): array => array_values( array_unique( array_filter( $codes,
            static fn ( $code ): bool => is_string( $code ) && $code !== $default && preg_match( '~\A[a-z]{2,3}(?:-[a-zA-Z]{2,4})?\z~', $code ) === 1 ) ) );
        $headers = [];
        $linguise = self::pluginListed( '~(?:\A|/)linguise\.php\z~' ) ? self::storedOption( 'linguise_options' ) : null;
        if ( is_array( $linguise ) ) {
            $headers['HTTP_LINGUISE_ORIGINAL_LANGUAGE'] = $languages( (array) ( $linguise['enabled_languages'] ?? [] ), $linguise['default_language'] ?? '' );
        }
        $gtranslate = self::pluginListed( '~(?:\A|/)gtranslate\.php\z~' ) ? self::storedOption( 'GTranslate' ) : null;
        if ( is_array( $gtranslate ) && ( ! empty( $gtranslate['pro_version'] ) || ! empty( $gtranslate['enterprise_version'] ) ) ) {
            $headers['HTTP_X_GT_LANG'] = $languages( array_merge( (array) ( $gtranslate['incl_langs'] ?? [] ), (array) ( $gtranslate['fincl_langs'] ?? [] ) ), $gtranslate['default_language'] ?? '' );
        }
        return $headers;
    }

    /**
     * TranslatePress 的網址語言前綴（小寫 slug => 語言代碼）與預設語言，用來判斷頁面語言。
     *
     * @return array{0:array<string,string>,1:string}
     */
    private static function languagePaths( array $languages ): array {
        $settings = (array) get_option( 'trp_settings', [] );
        $default = is_string( $settings['default-language'] ?? null ) ? $settings['default-language'] : '';
        $prefixDefault = ( $settings['add-subdirectory-to-default-language'] ?? 'no' ) === 'yes';
        $slugs = [];
        foreach ( $languages as $code ) {
            $slug = $settings['url-slugs'][ $code ] ?? '';
            if ( is_string( $slug ) && $slug !== '' && preg_match( '~\A[a-zA-Z0-9_-]{1,32}\z~', $slug ) && ( $code !== $default || $prefixDefault ) ) {
                $slugs[ strtolower( $slug ) ] = $code;
            }
        }
        return [ $slugs, $default ];
    }

    /**
     * YS TranslatePress Addons 依 Accept-Language 顯示語言建議時，以建議語言區分變體。
     *
     * 逐頁停用外掛的工具可能讓某些請求沒有載入 TranslatePress 或 YS TP Addons：這時沿用最近一次算出的清單，
     * drop-in 的內容才不會在請求之間來回改寫、每次都清除全站快取。啟用的外掛清單改變（update_option_active_plugins）時清掉這份紀錄，
     * 沿用前也確認提供清單的外掛仍然啟用、資料夾還在（pluginsStillActive()）。
     */
    private static function suggestionLanguages(): array {
        $modules = '\YangSheep\TPAddons\Support\YSTPAddonsModules';
        if ( ! class_exists( $modules ) || ! class_exists( '\TRP_Translate_Press' ) ) {
            $saved = get_option( self::LANGUAGES_OPTION, [] );
            return is_array( $saved ) && is_array( $saved['languages'] ?? null ) && self::pluginsStillActive( (array) ( $saved['plugins'] ?? [] ) )
                ? self::validLanguages( $saved['languages'] ) : [];
        }
        $settings = (array) get_option( 'trp_settings', [] );
        $languages = $modules::is_enabled( 'auto_detect' ) ? self::validLanguages( (array) ( $settings['publish-languages'] ?? [] ) ) : [];
        $record = [ 'languages' => $languages, 'plugins' => self::pluginDirectories( [ '\TRP_Translate_Press', $modules ] ) ];
        if ( get_option( self::LANGUAGES_OPTION, [] ) !== $record ) {
            update_option( self::LANGUAGES_OPTION, $record, true );
        }
        return $languages;
    }

    /**
     * 提供這些類別的外掛資料夾名稱。以 WordPress 的 plugin_basename() 取得（符號連結的外掛資料夾會換回 active_plugins 裡的名稱），
     * 而且只記下現在就通過 pluginsStillActive() 的資料夾：大小寫不同、由 mu-plugin 載入或無法對應的外掛不記下，沿用時不檢查，
     * 檢查只會在外掛清單或資料夾真的改變後才失敗。
     */
    private static function pluginDirectories( array $classes ): array {
        $directories = [];
        foreach ( $classes as $class ) {
            $file = function_exists( 'plugin_basename' ) && class_exists( $class ) ? ( new \ReflectionClass( $class ) )->getFileName() : false;
            if ( ! is_string( $file ) || $file === '' ) {
                continue;
            }
            $parts = explode( '/', plugin_basename( $file ), 2 );
            if ( count( $parts ) === 2 && preg_match( '~\A[^\\\\:/]+\z~', $parts[0] ) && self::pluginsStillActive( [ $parts[0] ] ) ) {
                $directories[] = $parts[0];
            }
        }
        return array_values( array_unique( $directories ) );
    }

    /**
     * 存下清單的外掛仍然啟用、資料夾也還在。讀取未經篩選的 active_plugins（逐頁停用外掛的工具是在讀取時篩選），
     * 涵蓋靜默停用與直接刪除外掛資料夾；停用當下仍在執行、還看到舊外掛清單的請求存回的紀錄，也會在這裡被擋下。
     * 例外：那個請求若已重讀到新清單（例如持久物件快取），存回的紀錄會略過剛停用的外掛，沿用到下一次 active_plugins 變更；
     * 這段期間只是維持停用前的語言建議分流，共用副本不受影響。無從判斷時沿用。
     */
    private static function pluginsStillActive( array $directories ): bool {
        if ( $directories === [] ) {
            return true;
        }
        if ( ! defined( 'WP_PLUGIN_DIR' ) || ! function_exists( 'wp_load_alloptions' ) ) {
            return false;
        }
        $options = wp_load_alloptions();
        $active = maybe_unserialize( $options['active_plugins'] ?? '' );
        foreach ( $directories as $directory ) {
            if ( ! is_string( $directory ) || $directory === '' || ! is_dir( WP_PLUGIN_DIR . '/' . $directory ) ) {
                return false;
            }
            // active_plugins 沒有自動載入（或被其他層移出 alloptions）時無從判斷：只確認資料夾還在。
            if ( ! is_array( $active ) ) {
                continue;
            }
            $listed = array_filter( $active, static fn ( $plugin ): bool => is_string( $plugin ) && str_starts_with( $plugin, $directory . '/' ) );
            if ( $listed === [] ) {
                return false;
            }
        }
        return true;
    }

    /**
     * 另外快取的參數：YS CART 啟用時固定的三個，加上設定的參數，依參數值各存一份（比照 WP Rocket 的 cache_query_strings），
     * 副本與路徑在同一個清除群組。只依設定與未經篩選的外掛清單決定，drop-in 內容不隨請求改變。
     * WooCommerce「地理位置（支援頁面快取）」的 v 也列入（見 geolocationHashes()）。
     */
    public static function cacheQueryKeys( array $settings ): array {
        $keys = self::ysCartActive() ? YSCacheEarlyRequest::YS_CART_QUERY_KEYS : [];
        if ( self::geolocationHashes() ) {
            $keys[] = 'v';
        }
        foreach ( self::lines( $settings['cache_query_params'] ?? '' ) as $name ) {
            // wc-ajax 保留給迷你購物車片段的 JSON 項目，不能當成頁面的參數另存。
            if ( preg_match( '~\A[a-z0-9_-]{1,64}\z~', $name ) && $name !== 'wc-ajax' ) {
                $keys[] = $name;
            }
        }
        return array_values( array_unique( $keys ) );
    }

    /**
     * YS CART 是否啟用：啟用時它的 product、ys_ec_cat、ys_ec_page 才另外快取。沒有 YS CART 時，這些名稱屬於其他外掛
     * （例如 WooCommerce 一般固定網址的 ?product=、表單頁的 ?product=），讀取器原樣交給 WordPress，不拿掉追蹤參數。
     * 讀取未經篩選的 active_plugins：逐頁停用外掛的工具會在讀取時篩選，drop-in 內容若跟著改變，每次換頁都會重新同步並清除全站。
     * 無從判斷時（active_plugins 沒有自動載入）視為啟用，與先前的版本相同。
     * 寫入端與預載也以它判斷：YS CART 沒有列在清單時，管理員自行加入的這三個名稱與其他設定的參數相同。
     */
    public static function ysCartActive(): bool {
        return self::pluginListed( '~(?:\A|/)ys-cart\.php\z~' );
    }

    /**
     * WooCommerce 的「預設顧客位置」是「地理位置（支援頁面快取）」（geolocation_ajax）：WooCommerce 把每個前台網址 307 轉到
     * ?v=<所在地雜湊>，只在雜湊與這位訪客的所在地相符時渲染，所以 ?v= 的每個值就是那個所在地的頁面，與 WP Rocket 相同依值各存一份；
     * 亂填或別人的值只會被轉址，不會寫入。WooCommerce 的 geolocation.js 之後替站內連結補上 ?v=。
     * 只依未經篩選的外掛清單與已存的選項決定，drop-in 內容不隨請求改變；這個選項改變時 observeChanges() 清除全站，
     * 下一個請求就同步 drop-in。
     */
    public static function geolocationHashes(): bool {
        return self::pluginListed( '~(?:\A|/)woocommerce\.php\z~' ) && self::storedOption( 'woocommerce_default_customer_address' ) === 'geolocation_ajax';
    }

    /** 外掛列在未經篩選的 active_plugins（逐頁停用外掛的工具只篩選 get_option() 的結果）；無法判斷時視為列在清單裡。 */
    public static function pluginListed( string $pattern ): bool {
        if ( ! function_exists( 'wp_load_alloptions' ) ) {
            return true;
        }
        $active = maybe_unserialize( wp_load_alloptions()['active_plugins'] ?? '' );
        if ( ! is_array( $active ) ) {
            return true;
        }
        foreach ( $active as $plugin ) {
            if ( is_string( $plugin ) && preg_match( $pattern, $plugin ) === 1 ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 寫入端在 WordPress 內一律不存的商店私人頁：WooCommerce 的購物車、結帳、我的帳戶（含底下的端點），以及 YS CART 的
     * 購物車、結帳、會員等頁面。列進 never_store_paths，讀取器交給 WordPress 時就保留這些頁面的追蹤參數。
     * 只取自已存的資料，drop-in 內容不隨請求改變：未經篩選的外掛清單、頁面設定的原值（多語外掛以 option_<名稱> 篩選器依語言
     * 回傳各語言的頁面），以及資料庫存的頁面路徑（TranslatePress 舊版 SEO Pack 以 get_page_uri 篩選器依語言回傳翻譯 slug）。
     * TranslatePress 的語言前綴（url-slugs）一併列入；翻譯過的 slug 與各語言另建的頁面要等 WordPress 載入後才知道。
     *
     * @return string[]
     */
    private static function privatePagePaths(): array {
        $options = [];
        if ( self::pluginListed( '~(?:\A|/)woocommerce\.php\z~' ) ) {
            array_push( $options, 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id' );
        }
        if ( self::ysCartActive() ) {
            foreach ( YSCacheIntegrations::YS_CART_PAGES as $page ) {
                $options[] = 'ys_ec_page_' . $page . '_id';
            }
        }
        if ( $options === [] || ! function_exists( 'get_post' ) ) {
            return [];
        }
        $home = rtrim( (string) wp_parse_url( (string) get_option( 'home', '' ), PHP_URL_PATH ), '/' );
        $prefixes = [ '' ];
        $translate = get_option( 'trp_settings', [] );
        foreach ( is_array( $translate ) && is_array( $translate['url-slugs'] ?? null ) ? $translate['url-slugs'] : [] as $slug ) {
            if ( is_string( $slug ) && preg_match( '~\A[a-zA-Z0-9_-]{1,32}\z~', $slug ) === 1 ) {
                $prefixes[] = '/' . strtolower( $slug );
            }
        }
        $paths = [];
        foreach ( $options as $option ) {
            $id = self::storedOption( $option );
            $page = is_scalar( $id ) && (int) $id > 0 ? get_post( (int) $id ) : null;
            $uri = $page instanceof \WP_Post ? trim( YSCacheAliases::storedPageUri( $page ), '/' ) : '';
            if ( $uri === '' ) {
                continue;
            }
            foreach ( array_unique( $prefixes ) as $prefix ) {
                $paths[] = $home . $prefix . '/' . $uri . '/*';
            }
        }
        return array_values( array_unique( $paths ) );
    }

    /**
     * 選項存在資料庫的原值，不套用 option_<名稱> 與 pre_option_<名稱> 篩選器：自動載入的取自 wp_load_alloptions()；其他的以
     * wp_prime_option_caches()（WordPress 6.4 起）從資料庫讀進 options 快取群組，再取快取裡的值。多語外掛以這些篩選器依這次請求的
     * 語言回傳各語言的頁面，drop-in 設定若跟著改變，每換一次語言就會改寫並清除全站。更舊的 WordPress 改由 get_option() 讀進快取
     * （pre_option_<名稱> 直接回傳值時快取裡沒有原值）。
     */
    public static function storedOption( string $name ) {
        $all = function_exists( 'wp_load_alloptions' ) ? wp_load_alloptions() : [];
        if ( is_array( $all ) && array_key_exists( $name, $all ) ) {
            return maybe_unserialize( $all[ $name ] );
        }
        if ( ! function_exists( 'wp_cache_get' ) ) {
            return null;
        }
        if ( function_exists( 'wp_prime_option_caches' ) ) {
            wp_prime_option_caches( [ $name ] );
        } elseif ( function_exists( 'get_option' ) ) {
            get_option( $name );
        }
        $raw = wp_cache_get( $name, 'options' );
        return $raw === false ? null : maybe_unserialize( $raw );
    }

    private static function validLanguages( array $codes ): array {
        return array_values( array_filter( $codes, static fn ( $code ): bool => is_string( $code ) && preg_match( '/\A[a-zA-Z0-9_-]{1,32}\z/', $code ) === 1 ) );
    }

    /**
     * 這個路徑的項目壽命：套用路徑規則，並確保頁面裡的訪客 nonce 在壽命內一直有效（YSCacheIntegrations::nonceTtl()）。
     * 寫入端傳入剛渲染的 $html，連同這次渲染用到的其他外掛的 nonce 一起計算；預載估算壽命時沒有頁面可看，只算固定清單。
     */
    public static function ttl( array $settings, string $path, ?string $html = null ): int {
        $ttl = YSCache::pathLifetime( (int) ( $settings['ttl_seconds'] ?? 0 ), (string) ( $settings['ttl_paths'] ?? '' ), $path );
        return YSCacheIntegrations::nonceTtl( min( $ttl, YSCacheEarlyStore::MAX_TTL ), self::NONCE_MARGIN, $html );
    }

    /**
     * 主機安全政策檔（cPFence）的位置；命中時重播的安全標頭必須來自這份政策。路徑寫進 drop-in，所以上層目錄取實體路徑：
     * WP-CLI 的 --path 經過符號連結、帶 ./ 或 ../，或 Windows 上斜線方向不同時，ABSPATH 與網頁請求的寫法不同，
     * 不取實體路徑的話 WP-CLI 與網頁請求會輪流改寫 drop-in，每次改寫都清除全站快取。
     */
    public static function policyFile(): string {
        $directory = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
        $parent = realpath( dirname( $directory ) );
        return ( is_string( $parent ) ? $parent . '/' . basename( $directory ) : $directory ) . '/cpfence.php';
    }

    /** 目前安全政策檔的雜湊（沒有政策檔時為空字串）；寫入端記錄在每份項目裡，讀取器據此判斷項目是否仍適用。 */
    public static function policyDigest(): string {
        $file = self::policyFile();
        $digest = is_file( $file ) ? @hash_file( 'sha256', $file ) : '';
        return is_string( $digest ) ? $digest : '';
    }

    /**
     * 依目前設定產生 drop-in 內容。設定或外掛版本改變時內容不同，maybeUpgrade() 會據此重新同步。
     * 讀取器檔名與 0.1 版不同：外掛退回舊版時，drop-in 找不到讀取器就直接交回 WordPress，不會以錯誤格式呼叫舊讀取器。
     */
    private static function dropinCode( array $settings ): ?string {
        $reader = realpath( YS_CACHE_DIR . 'templates/early-cache.php' );
        if ( ! $reader ) {
            return null;
        }
        $config = self::config( $settings, true );
        $readerConfig = [
            'directory'        => $config['directory'],
            'host'             => $config['host'],
            'deny_cookies'     => $config['deny_cookies'],
            'deny_agents'      => $config['deny_agents'],
            'ignore_params'    => $config['ignore_params'],
            'cache_query'      => $config['cache_query'],
            'cache_search'     => $config['cache_search'],
            'share_devices'    => $config['share_devices'],
            'never_store_paths' => $config['never_store_paths'],
            'home_path'        => $config['home_path'],
            'languages'        => $config['languages'],
            'language_slugs'   => $config['language_slugs'],
            'default_language' => $config['default_language'],
            // 轉送主機的標頭指向語言網域時，讀取器交給 WordPress（YSCacheEarlyRequest::forwardedLanguageHost()）。
            'language_hosts'   => $config['language_hosts'],
            // 翻譯服務抓原文頁時，每個啟用的語言各存一份（YSCacheEarlyRequest::variant()）。
            'translation_headers' => $config['translation_headers'],
            'policy_file'      => self::policyFile(),
            'empty_cart_sessions' => $config['empty_cart_sessions'],
            // 空購物車的迷你購物車片段由讀取器送出（YSCacheEarlyRequest::fragmentsRequest()）。
            'woo_fragments'    => $config['woo_fragments'],
            'fragments_homes'  => $config['fragments_homes'],
            // 設定關著、沒有 Cookie 排除的正規式時沒有這兩項：drop-in 和以前的版本相同，更新外掛才留得住已存的頁面（keepsPages()）。
        ] + ( $config['marked_cart_sessions'] === [] ? [] : [ 'marked_cart_sessions' => $config['marked_cart_sessions'] ] )
            + ( $config['deny_cookie_patterns'] === [] ? [] : [ 'deny_cookie_patterns' => $config['deny_cookie_patterns'] ] );
        $file = WP_CONTENT_DIR . '/advanced-cache.php';
        $restoreEmpty = is_file( $file ) && ( filesize( $file ) === 0 || str_contains( (string) file_get_contents( $file ), "// Restore empty drop-in\n" ) );
        $version = defined( 'YS_CACHE_VERSION' ) ? (string) YS_CACHE_VERSION : '';
        $head = self::MARK . "\n// YS CACHE early cache v" . self::PAGES_VERSION . ' ' . preg_replace( '~[^A-Za-z0-9._-]~', '', $version ) . "\n"
            . ( $restoreEmpty ? "// Restore empty drop-in\n" : '' )
            . "if ( ! defined( 'ABSPATH' ) || defined( 'MULTISITE' ) && MULTISITE ) return;\n"
            . "// opcache 不重新檢查檔案（validate_timestamps=0）時，清空或刪除這個檔案之後仍會執行已編譯的版本：檔案是空的或不在就不送出。\n"
            . "if ( (int) @filesize( __FILE__ ) === 0 ) return;\n"
            . '$ysReader = ' . var_export( $reader, true ) . ";\n"
            . "if ( ! is_file( \$ysReader ) ) return;\n"
            . "try {\n"
            . '    $ysRead = require $ysReader;' . "\n"
            . '    if ( is_callable( $ysRead ) ) $ysRead( ' . var_export( $readerConfig, true ) . " );\n"
            . self::CATCH_LINE;
        return $head . self::readerFailureCode( $config['directory'], md5( $head ) ) . "}\n";
    }

    /**
     * drop-in 的編號：開頭到 catch 這一行（含）的 md5（dropinCode() 寫進讀取器失敗標記的同一個值）。後台提示（YSCacheReaderNotice）以它
     * 判斷標記是不是目前這份 drop-in 留下的：外掛更新後，舊的 drop-in 載入新讀取器失敗、同一個請求就改寫了 drop-in 時，標記與 drop-in 的
     * 修改時間常落在同一秒。設定與讀取器路徑以 var_export() 寫入，單一反斜線不會出現在字串裡，catch 這一行只會是真正的那一行。
     * 沒有這一行（不是 YS CACHE 的 drop-in）時是空字串。
     */
    public static function dropinId( string $code ): string {
        $end = strpos( $code, self::CATCH_LINE );
        return $end === false ? '' : md5( substr( $code, 0, $end + strlen( self::CATCH_LINE ) ) );
    }

    /**
     * drop-in 的 catch 區塊（設計 3.2 節）：讀取器載入或執行失敗（版本不一致、在舊版 PHP 載入新語法）時照常交給 WordPress，並在
     * 早期儲存區的上一層（快取儲存區）寫 early-reader-error.json（記下這份 drop-in 的編號 $id），讓後台提示（YSCacheReaderNotice）。
     * 每 60 秒最多寫一次，只寫已存在的目錄、不建立目錄；寫不進去也不影響請求。命令列（WP-CLI、系統排程的 php wp-cron.php）不寫：
     * 命令列的 PHP 版本與使用者可能與網站不同（例如 PHP 7.4 的命令列載入 PHP 8 語法的讀取器必定失敗），網頁的提前快取卻正常；
     * 以 root 執行時寫出的標記網頁使用者也改寫不了。早期儲存區不能用時（目錄是空字串）不寫標記。
     * 不寫到儲存區以外：儲存區以 lstat 檢查，與 YSCacheStorage::directory() 相同（真的目錄，不是 symlink 或 Windows 的 junction；POSIX 上
     * 群組與其他人沒有任何權限；有 posix 擴充時擁有者是這個程序的使用者），標記不可以是 symlink。共用的 /tmp 在 tmpfs 重開機後，別的
     * 使用者可能先建立同名的 symlink 或資料夾。標記的寫入包在自己的 try 裡：wp-config.php 或 auto_prepend_file 裝了不看
     * error_reporting() 的錯誤處理器時，@ 壓下的警告（寫不進去）也會變成例外，catch 裡丟出的例外沒有人接住就是致命錯誤。
     * 產生的程式碼維持 PHP 8.0 語法，只用舊版 PHP 也能解析的寫法（命令列可能是更舊的 PHP，它也載入 drop-in）。
     */
    private static function readerFailureCode( string $directory, string $id ): string {
        if ( $directory === '' ) {
            return "    // 讀取器與 drop-in 版本不一致或讀取失敗時，交給 WordPress 照常處理。\n";
        }
        return "    // 讀取器載入或執行失敗：照常交給 WordPress，並留下標記，讓設定頁與全站後台提示（每 60 秒最多寫一次，不建立目錄）。\n"
            . "    // 命令列不寫：它的 PHP 版本與使用者可能與網站不同，網頁的提前快取卻正常。儲存區要是真的目錄（不是 symlink 或 junction）、\n"
            . "    // POSIX 上群組與其他人沒有權限、擁有者是這個程序的使用者，標記不可以是 symlink：不寫到儲存區以外。\n"
            . "    // 寫不進去、錯誤處理器把 @ 壓下的警告變成例外，都不影響請求。\n"
            . "    try {\n"
            . '        $ysMark = dirname( ' . var_export( $directory, true ) . " ) . '/early-reader-error.json';\n"
            . "        \$ysArea = in_array( PHP_SAPI, [ 'cli', 'phpdbg' ], true ) || ( defined( 'WP_CLI' ) && WP_CLI ) ? false : @lstat( dirname( \$ysMark ) );\n"
            . "        if ( \$ysArea && ( \$ysArea['mode'] & 0170000 ) === 0040000 && ( DIRECTORY_SEPARATOR !== '/' || ( \$ysArea['mode'] & 0077 ) === 0 )\n"
            . "            && ( ! function_exists( 'posix_geteuid' ) || \$ysArea['uid'] === posix_geteuid() ) && ! @is_link( \$ysMark )\n"
            . "            && ( ! @is_file( \$ysMark ) || (int) @filemtime( \$ysMark ) < time() - 60 ) ) {\n"
            . "            @file_put_contents( \$ysMark, (string) json_encode( [ 't' => time(), 'dropin' => " . var_export( $id, true ) . ", 'class' => get_class( \$ysError ),\n"
            . "                'message' => substr( \$ysError->getMessage(), 0, 300 ), 'file' => basename( \$ysError->getFile() ),\n"
            . "                'line' => \$ysError->getLine(), 'php' => PHP_VERSION ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ), LOCK_EX );\n"
            . "        }\n"
            . "    } catch ( \\Throwable \$ysIgnored ) {\n"
            . "    }\n";
    }

    public static function sync( array $settings ): bool {
        self::$config = null;
        self::$storeReady = null;
        if ( ! self::wanted( $settings ) ) {
            return self::remove();
        }
        if ( ! defined( 'WP_CACHE' ) || ! WP_CACHE || is_multisite() || self::host() === '' || YSCache::blockingCache( $settings ) !== '' ) {
            return false;
        }
        $directory = self::directory();
        if ( $directory === '' || ! YSCacheEarlyStore::initialize( $directory ) ) {
            return false;
        }
        $file = WP_CONTENT_DIR . '/advanced-cache.php';
        if ( is_link( $file ) || ( file_exists( $file ) && ! self::owned() && filesize( $file ) !== 0 ) ) {
            return false;
        }
        // drop-in 不在時內容與設定都可能改變，重新接上前先換一個世代，舊檔案不會再被送出。
        if ( ! self::owned() && ! YSCacheEarlyStore::invalidateAll( $directory ) ) {
            return false;
        }
        $code = self::dropinCode( $settings );
        if ( $code === null ) {
            return false;
        }
        YSCacheEarlyStore::purgeLegacy( $directory );
        if ( self::owned() && file_get_contents( $file ) === $code ) {
            return self::attached();
        }
        $tmp = @tempnam( WP_CONTENT_DIR, '.ys-early-' );
        if ( ! $tmp ) {
            return false;
        }
        try {
            if ( realpath( dirname( $tmp ) ) !== realpath( WP_CONTENT_DIR ) || file_put_contents( $tmp, $code ) !== strlen( $code ) ) {
                return false;
            }
            @chmod( $tmp, 0644 );
            if ( is_link( $file ) || ( is_file( $file ) && filesize( $file ) > 0 && ! self::owned() ) ) {
                return false;
            }
            if ( ! @rename( $tmp, $file ) ) {
                return false;
            }
            if ( function_exists( 'opcache_invalidate' ) ) {
                @opcache_invalidate( $file, true );
            }
            return self::attached();
        } finally {
            if ( is_file( $tmp ) ) {
                @unlink( $tmp );
            }
        }
    }

    /**
     * 每個請求（init）檢查一次：drop-in 內容與目前設定、外掛版本不一致時重新同步（外掛更新、TranslatePress 網址或
     * 排除規則改變），儲存區不見時重建（tmpfs 的 /tmp 重開機後會清空）。
     */
    public static function maybeUpgrade( array $settings ): void {
        if ( ! self::owned() ) {
            self::maybeReattach( $settings );
            return;
        }
        // 另一個頁面快取開始運作（例如在 SiteGround 開啟動態快取：只改選項，不動 advanced-cache.php 與 WP_CACHE）：卸下自己的
        // drop-in。寫入端已經讓開，留著的讀取器會繼續送出舊頁面、預載也照跑卻存不進去。記下時間，那個快取關閉後由之後的網頁請求
        // 接回（maybeReattach()，換一個世代並清除全站）。命令列不卸下：它的 open_basedir 等環境可能與網頁請求不同，判斷不一致時
        // 會與網頁請求來回卸下、接回。
        if ( self::wanted( $settings ) && ! self::commandLine() && YSCache::blockingCache( $settings ) !== '' ) {
            if ( self::remove() ) {
                self::recordDetached();
            }
            return;
        }
        self::ensureStore();
        $code = self::wanted( $settings ) ? self::dropinCode( $settings ) : null;
        $installed = (string) @file_get_contents( WP_CONTENT_DIR . '/advanced-cache.php' );
        if ( $code !== null && $installed === $code ) {
            return;
        }
        // 設定或版本變了（語言、排除規則、外掛更新），舊項目的變體與內容可能不再正確：同步成功後清除全站，交給預載補回。
        // 只在同步真的成功時清除，避免寫不進 drop-in 時每個請求都在清快取。
        // 外掛更新而舊頁面仍然正確時不清除：整站同時重做每一頁，忙碌的網站在更新後的幾分鐘記憶體會不夠。
        if ( self::sync( $settings ) && $code !== null && self::owned() && ! self::keepsPages( $installed, $code ) ) {
            \YangSheep\Cache\Database\YSCacheSettingsRepo::invalidate( self::rewriteReason( $installed, $code ) );
        }
    }

    /** 改寫 drop-in 的原因（YSCacheClears）：版本不同，或同一版但規則、語言不同。後者一再發生時，是有外掛讓設定隨請求改變。 */
    private static function rewriteReason( string $old, string $new ): string {
        return preg_match( '~^// YS CACHE early cache v.+$~m', $new, $line ) === 1 && str_contains( $old, $line[0] . "\n" ) ? 'rules' : 'updated';
    }

    /** 往新版更新，已存頁面的版本相同，兩份 drop-in 除了外掛版本號與由它算出的編號（dropinId()）之外也完全相同。 */
    private static function keepsPages( string $old, string $new ): bool {
        $versions = $plain = [];
        foreach ( [ $old, $new ] as $code ) {
            if ( preg_match( '~^// YS CACHE early cache v' . self::PAGES_VERSION . ' (.+)$~m', $code, $line ) !== 1 ) {
                return false;
            }
            $versions[] = $line[1];
            $plain[] = str_replace( [ $line[0], self::dropinId( $code ) ], '', $code );
        }
        return $plain[0] === $plain[1] && version_compare( $versions[0], self::PAGES_VERSION_SINCE, '>=' ) && version_compare( $versions[0], $versions[1], '<' );
    }

    /**
     * invalidate() 清不掉而卸下 drop-in 之後（例如 WP-CLI 或系統排程以 root、另一個帳號執行，存取不到網頁建立的儲存區），
     * 由之後的網頁請求重新接上：sync() 重新接上前會先換一個世代，舊副本不會復活；接上後清除全站，讓預載補回。
     * 命令列不重新接上（它正是存取不到儲存區的那一方）。最近一次卸下、卸下期間清不到儲存區的清除（postponeReattach()）或接回失敗後
     * 5 分鐘內不嘗試，命令列工作一再清除時等它停下來才接回。這個網頁請求本來就接不上時不嘗試，也不佔用這次機會：用不了儲存區、
     * 這個請求的 WP_CACHE 仍是 false（wp-config.php 剛開啟 WP_CACHE 之前就開始的請求、OPcache 還在用舊的編譯結果），
     * 或沒有 HTTPS（網站位址是 http、由代理提供 https 時的 http 請求）。另一個頁面快取仍在運作時也不嘗試（不改寫紀錄，阻擋期間
     * 不會每 5 分鐘寫一次資料庫）。紀錄的時間在未來（系統時鐘往回調過）時不再等。先看自動載入的選項清單，平常的請求不會多一次查詢
     * （例外見 storedNote()）。
     */
    private static function maybeReattach( array $settings ): void {
        $options = self::commandLine() || ! function_exists( 'wp_load_alloptions' ) ? null : wp_load_alloptions();
        $noted = is_array( $options ) ? $options[ self::REATTACH_OPTION ] ?? self::storedNote( $settings ) : null;
        if ( $noted === null ) {
            return;
        }
        if ( ! self::wanted( $settings ) ) {
            delete_option( self::REATTACH_OPTION );
            return;
        }
        if ( abs( time() - (int) $noted ) < self::REATTACH_RETRY || ! self::attachable( $settings ) ) {
            return;
        }
        update_option( self::REATTACH_OPTION, time(), true );
        if ( self::sync( $settings ) && self::owned() ) {
            \YangSheep\Cache\Database\YSCacheSettingsRepo::invalidate( 'attached' );
        }
    }

    /** 這個請求接得上 drop-in：WP_CACHE 已經開啟、不是多站台、有 HTTPS、用得了儲存區、寫得進 wp-content，也沒有另一個頁面快取在運作。 */
    private static function attachable( array $settings ): bool {
        return defined( 'WP_CACHE' ) && WP_CACHE && ! is_multisite() && self::host() !== '' && self::directory() !== '' && is_writable( WP_CONTENT_DIR ) && YSCache::blockingCache( $settings ) === '';
    }

    /**
     * 資料庫裡的接回紀錄。卸下 drop-in 的命令列用不到網頁的物件快取（Redis）時，紀錄只寫進了資料庫，網頁讀到的自動載入選項裡沒有。只在網站有
     * 物件快取、drop-in 該在卻不在，而且這個請求接得上時才查：永遠接不上的網站（例如另一個外掛的 advanced-cache.php 在運作）不必每個請求
     * 多一次查詢。沒有物件快取時，那份清單就是這個請求剛從資料庫讀的。
     */
    private static function storedNote( array $settings ): ?string {
        global $wpdb;
        return wp_using_ext_object_cache() && self::wanted( $settings ) && self::attachable( $settings )
            ? $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::REATTACH_OPTION ) ) : null;
    }

    /**
     * drop-in 已接上：不再需要 maybeReattach() 的紀錄（只在紀錄存在時寫入資料庫）。刪除之前，存取不到儲存區的命令列可能剛好
     * 又卸下了 drop-in，它寫入的紀錄會被這裡一起刪掉：刪除後 drop-in 已經不在時補寫紀錄，之後的網頁請求才會再接回。
     */
    private static function attached(): bool {
        if ( function_exists( 'wp_load_alloptions' ) && array_key_exists( self::REATTACH_OPTION, (array) wp_load_alloptions() ) ) {
            delete_option( self::REATTACH_OPTION );
            clearstatcache( true, WP_CONTENT_DIR . '/advanced-cache.php' );
            if ( ! self::owned() ) {
                self::recordDetached();
            }
        }
        return true;
    }

    /**
     * drop-in 卸下期間又有清除，而且這個程序同樣清不到儲存區（例如長時間的命令列工作每隔幾分鐘就清除一次）：把接回紀錄更新成現在，
     * 等待改從最近一次這種清除起算，工作停下來 REATTACH_RETRY 秒後才接回，不會每 5 分鐘就接回並清除全站一次。
     * 最多每 REATTACH_REFRESH 秒寫一次；判斷只用這個程序的選項快取。卸下期間由 WordPress 內的本機快取送出頁面。
     */
    private static function postponeReattach(): void {
        $options = function_exists( 'wp_load_alloptions' ) ? wp_load_alloptions() : [];
        if ( ! is_array( $options ) || ! array_key_exists( self::REATTACH_OPTION, $options )
            || (int) $options[ self::REATTACH_OPTION ] > time() - self::REATTACH_REFRESH
            || self::directory() !== '' || YSCacheStorage::missing() ) {
            return;
        }
        self::recordDetached();
    }

    /** 命令列程序（見 YSCacheStorage::commandLine()）。 */
    private static function commandLine(): bool {
        return YSCacheStorage::commandLine();
    }

    /** 早期儲存區不見時重建（只建立目錄、鎖與新的世代，不會讓任何舊資料復活）；每個請求只檢查一次。 */
    public static function ensureStore(): bool {
        if ( self::$storeReady !== null ) {
            return self::$storeReady;
        }
        $directory = self::directory();
        if ( $directory === '' ) {
            return self::$storeReady = false;
        }
        if ( YSCacheEarlyStore::snapshot( $directory, '/' ) !== null ) {
            return self::$storeReady = true;
        }
        return self::$storeReady = YSCacheEarlyStore::initialize( $directory ) && YSCacheEarlyStore::snapshot( $directory, '/' ) !== null;
    }

    public static function remove(): bool {
        self::$config = null;
        if ( ! self::owned() ) {
            return true;
        }
        $file = WP_CONTENT_DIR . '/advanced-cache.php';
        $empty = str_contains( (string) file_get_contents( $file ), "// Restore empty drop-in\n" );
        $removed = $empty ? file_put_contents( $file, '', LOCK_EX ) === 0 : @unlink( $file );
        // 改寫之後才讓這個程序的 opcache 失效；其他程序（PHP-FPM）裡的舊編譯版本由 drop-in 自己的檔案大小檢查擋下。
        if ( function_exists( 'opcache_invalidate' ) ) {
            @opcache_invalidate( $file, true );
        }
        return $removed;
    }

    /**
     * 影響全站輸出的設定或程式改變（observeChanges()）：提前快取不論設定一律清除（讀取器在 WordPress 載入前送出，不會再檢查
     * 這些設定）。開啟「自動清除」時改清全站，與一般內容變更相同：WordPress 內的本機快取（關閉提前快取的網站、公開表單頁）一併
     * 清除，預載重新排入所有公開網址，Nginx、YS CLOUD、LiteSpeed 與 CDN 也排入整站清除；只換提前快取的世代時，這些層都繼續送出
     * 舊頁面，預載也不會補回。$what 是改了什麼，與正在執行的掛鉤一起記成原因（YSCacheClears）。
     */
    private static function invalidateSite( string $what = '' ): void {
        // is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的 YSCache。
        $settings = is_callable( [ YSCache::class, 'knownSettings' ] ) ? YSCache::knownSettings()
            : ( is_callable( [ YSCache::class, 'settings' ] ) ? YSCache::settings() : [] );
        $reason = class_exists( YSCacheClears::class ) ? YSCacheClears::hook( $what ) : '';
        if ( $settings === null ) {
            YSCache::invalidateUnread( $reason );
            return;
        }
        if ( ! empty( $settings['auto_purge'] ) && class_exists( \YangSheep\Cache\Database\YSCacheSettingsRepo::class ) ) {
            // 先清下層，免得重新補滿的上游又拿到舊 HTML（與 YSCache::invalidateOnChange() 相同）。
            // 更新（upgrader_process_complete）的外部整站清除由 YSCacheInvalidation 在請求結束時排入一次：背景自動更新逐項觸發、
            // 整輪可能超過一分鐘，在這裡就排入的話，更新途中執行的 WP-Cron 會多送幾次 YS CLOUD／CDN 整站清除。
            if ( ! \YangSheep\Cache\Database\YSCacheSettingsRepo::invalidate( $reason ) ) {
                // 沒有清成：之後再清一次整站。
                if ( is_callable( [ YSCacheEnhancePurge::class, 'owe' ] ) ) {
                    YSCacheEnhancePurge::owe();
                }
            } elseif ( class_exists( YSCacheEnhancePurge::class ) && ! ( function_exists( 'doing_action' ) && doing_action( 'upgrader_process_complete' ) ) ) {
                YSCacheEnhancePurge::onContentChange( $settings );
            }
            return;
        }
        self::invalidate( null, $reason );
    }

    /** 清除一個路徑群組；$path 是 null 時清除整個提前快取，$reason 是記下的原因（YSCacheClears）。 */
    public static function invalidate( ?string $path = null, string $reason = '' ): bool {
        // 帶參數的網址屬於同一個路徑群組：清除路徑會連同所有另外快取的參數值一起失效。
        if ( $path !== null ) {
            $path = explode( '?', explode( '#', $path, 2 )[0], 2 )[0];
        }
        if ( ! self::owned() ) {
            self::postponeReattach();
            return true;
        }
        // 儲存區不會存放這種路徑（例如含 ; 或 %2f），沒有項目需要清除；不要因此卸下 drop-in。
        if ( $path !== null && ! YSCacheEarlyStore::purgeablePath( $path ) ) {
            return true;
        }
        $directory = self::directory();
        if ( $directory !== '' && YSCacheEarlyStore::snapshot( $directory, '/' ) === null ) {
            // 儲存區不見了（例如 /tmp 重開機後清空）：沒有任何項目可清，重建後就是全新的世代。
            self::$storeReady = null;
            if ( self::ensureStore() ) {
                return true;
            }
        }
        if ( $directory !== '' && ( $path === null ? YSCacheEarlyStore::invalidateAll( $directory ) : YSCacheEarlyStore::invalidatePath( $directory, $path ) ) ) {
            // 清除一個路徑時，儲存區也可能不得不連全站一起清（YSCacheEarlyStore::tookAll()）：同樣記下。
            if ( $path !== null ) {
                $reason = is_callable( [ YSCacheEarlyStore::class, 'tookAll' ] ) ? YSCacheEarlyStore::tookAll() : '';
            }
            if ( ( $path === null || $reason !== '' ) && class_exists( YSCacheClears::class ) ) {
                YSCacheClears::record( $reason );
            }
            return true;
        }
        // 儲存區根本不存在（命令列不一定會建立它，交給網頁請求）：沒有任何副本可清，不必卸下。
        if ( $directory === '' && YSCacheStorage::missing() ) {
            return true;
        }
        // 清不掉（例如 WP-CLI 以別的使用者執行、存取不到儲存區）：卸下 drop-in，讀取器就不會再送出舊內容；
        // 記下時間，讓之後的網頁請求在 REATTACH_RETRY 秒後重新接上（maybeReattach()）。長時間的命令列工作會一再清除，
        // 卸下期間的清除也會延後接回（postponeReattach()），等到它停下來才接回；這段期間由 WordPress 內的本機快取送出頁面。
        if ( ! self::remove() ) {
            return false;
        }
        self::recordDetached();
        return true;
    }

    private static function recordDetached(): void {
        self::recordReattach( time() );
    }

    /**
     * wp-config.php 剛開啟 WP_CACHE（YSCacheWpConfig）：這個請求的 WP_CACHE 仍是 false，接不上 drop-in。接回紀錄記成 0，
     * 下一個能接上的網頁請求就由 maybeReattach() 接上（不必等 REATTACH_RETRY 秒），網站管理員不必再存一次設定。
     */
    public static function attachSoon(): void {
        self::recordReattach( 0 );
    }

    /**
     * WP_CACHE 已經開啟、drop-in 卻不在，也沒有接回紀錄：網站管理員照設定頁的說明自己開啟了 WP_CACHE，或刪掉了別的外掛留下的
     * advanced-cache.php（YSCacheWpConfig 在後台載入時呼叫）。與 attachSoon() 相同，交給下一個網頁請求（maybeReattach()）接上，
     * 不必再存一次設定。條件與 sync() 接上 drop-in 的前提相同；已有紀錄時不覆寫（命令列卸下 drop-in 後的等待照舊），wp-content
     * 不能寫入時也不記錄（反正接不上，不必每 5 分鐘重試一次）。回傳是否記下了。
     */
    public static function attachIfDetached( array $settings ): bool {
        if ( ! self::wanted( $settings ) || self::owned() || ! self::attachable( $settings ) ) {
            return false;
        }
        $file = WP_CONTENT_DIR . '/advanced-cache.php';
        clearstatcache( true, $file );
        if ( is_link( $file ) || ( is_file( $file ) && filesize( $file ) > 0 ) ) {
            return false;
        }
        if ( ! function_exists( 'wp_load_alloptions' ) || array_key_exists( self::REATTACH_OPTION, (array) wp_load_alloptions() ) || self::storedNote( $settings ) !== null ) {
            return false;
        }
        self::attachSoon();
        return true;
    }

    /**
     * 寫入接回紀錄。同一個程序先前寫過紀錄、之後網頁請求接回並刪掉了這一列時，這個程序的選項快取已經過期，
     * update_option() 會以為選項還在而只做 UPDATE（影響 0 列）：先向資料庫重新讀取再寫入。
     * 不刪 notoptions（見 YSCacheStorage::rereadRecord()）：WordPress 新增選項時本來就會覆寫已經在的那一列。
     */
    private static function recordReattach( int $time ): void {
        if ( ! function_exists( 'update_option' ) ) {
            return;
        }
        // class_exists()：更新外掛的那幾秒，新舊檔案可能混著用。
        if ( class_exists( YSCacheOptions::class ) ) {
            YSCacheOptions::reload( self::REATTACH_OPTION );
        }
        update_option( self::REATTACH_OPTION, $time, true );
    }

    private static function lines( $value ): array {
        if ( ! is_string( $value ) ) {
            return [];
        }
        return array_values( array_filter( array_map( 'trim', preg_split( '/\r\n?|\n/', $value, -1, PREG_SPLIT_NO_EMPTY ) ?: [] ),
            static fn ( string $line ): bool => $line !== '' ) );
    }
}
