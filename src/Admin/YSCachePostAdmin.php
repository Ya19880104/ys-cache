<?php

namespace YangSheep\Cache\Admin;

use YangSheep\Cache\YSCache;
use YangSheep\Cache\YSCacheClears;
use YangSheep\Cache\YSCacheIntegrations;

defined( 'ABSPATH' ) || exit;

/**
 * 文章編輯頁「YS CACHE」側欄中繼方塊（不要快取這個頁面）與文章／分類列表的「清除快取」列動作。
 * 兩者都需要 manage_options 權限，並於表單存檔與 admin-post.php 請求時驗證 nonce。
 */
final class YSCachePostAdmin {
    public const META_KEY = YSCache::NEVER_CACHE_META;
    private const METABOX_ID = 'ys-cache-post-options';
    private const METABOX_NONCE = 'ys_cache_post_options';
    private const METABOX_NONCE_FIELD = 'ys_cache_post_options_nonce';
    private const ROW_ACTION = 'ys_cache_row_purge';
    private const RESULT = 'ys_cache_purged';
    private const NOTICE_PREFIX = 'ys_cache_row_purge_notice_';
    /** 請求結束時要清除整站的原因（marked()）；null 是不必。 */
    private static ?string $siteReason = null;

    public static function register(): void {
        add_action( 'add_meta_boxes', [ self::class, 'addMetaBox' ], 10, 2 );
        add_action( 'save_post', [ self::class, 'saveMetaBox' ], 10, 2 );
        add_filter( 'post_row_actions', [ self::class, 'postRowAction' ], 10, 2 );
        add_filter( 'page_row_actions', [ self::class, 'postRowAction' ], 10, 2 );
        add_action( 'admin_init', [ self::class, 'registerTaxonomyRowActions' ] );
        add_action( 'admin_post_' . self::ROW_ACTION, [ self::class, 'handleRowPurge' ] );
        add_action( 'admin_notices', [ self::class, 'renderNotice' ] );
        add_filter( 'removable_query_args', static fn ( $names ): array => array_merge( is_array( $names ) ? $names : [], [ self::RESULT ] ) );
    }

    /** 只對公開、可瀏覽且非媒體附件的文章類型顯示中繼方塊與列動作。 */
    private static function isPublicPostType( string $postType ): bool {
        if ( $postType === '' || $postType === 'attachment' ) {
            return false;
        }
        $object = get_post_type_object( $postType );
        return is_object( $object ) && ! empty( $object->public )
            && ( ! function_exists( 'is_post_type_viewable' ) || is_post_type_viewable( $object ) );
    }

    /** 公開且可瀏覽的分類法列表都加上「清除快取」列動作。 */
    public static function registerTaxonomyRowActions(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        foreach ( (array) get_taxonomies( [ 'public' => true ], 'objects' ) as $taxonomy ) {
            if ( is_object( $taxonomy ) && ! empty( $taxonomy->name ) && is_string( $taxonomy->name )
                && ( ! function_exists( 'is_taxonomy_viewable' ) || is_taxonomy_viewable( $taxonomy ) ) ) {
                add_filter( $taxonomy->name . '_row_actions', [ self::class, 'termRowAction' ], 10, 2 );
            }
        }
    }

    public static function addMetaBox( $postType, $post = null ): void {
        if ( ! is_string( $postType ) || ! current_user_can( 'manage_options' ) || ! self::isPublicPostType( $postType ) ) {
            return;
        }
        add_meta_box( self::METABOX_ID, 'YS CACHE', [ self::class, 'renderMetaBox' ], $postType, 'side', 'default' );
    }

    /** 別的外掛可能把編輯畫面的 $post 換成別的東西：不是文章就不印。沒有印就沒有 nonce，存檔時原來的設定不變。 */
    public static function renderMetaBox( $post, $box = null ): void {
        if ( ! $post instanceof \WP_Post ) {
            return;
        }
        $checked = get_post_meta( (int) $post->ID, self::META_KEY, true ) === '1';
        wp_nonce_field( self::METABOX_NONCE . '_' . (int) $post->ID, self::METABOX_NONCE_FIELD );
        ?>
        <p>
            <label for="ys-cache-never-cache">
                <input id="ys-cache-never-cache" type="checkbox" name="ys_cache_never_cache" value="1" <?php checked( $checked ); ?>>
                <?php esc_html_e( 'Do not cache this page', 'ys-cache' ); ?>
            </label>
        </p>
        <?php
    }

    /**
     * 儲存編輯頁「不要快取這個頁面」設定。
     * 只在表單送出有效 nonce（避免快速編輯或批次編輯誤刪既有設定）、非自動儲存／修訂版且具備權限時處理；
     * 數值真的改變才寫入或刪除 meta，寫入時由 marked() 清除這一頁的快取。
     */
    public static function saveMetaBox( $postId, $post = null ): void {
        $postId = is_numeric( $postId ) ? (int) $postId : 0;
        if ( $postId <= 0 || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ||
            ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $postId ) ) ||
            ( function_exists( 'wp_is_post_autosave' ) && wp_is_post_autosave( $postId ) ) ) {
            return;
        }
        $nonce = $_POST[ self::METABOX_NONCE_FIELD ] ?? null;
        if ( ! is_string( $nonce ) || ! wp_verify_nonce( wp_unslash( $nonce ), self::METABOX_NONCE . '_' . $postId ) ) {
            return;
        }
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_post', $postId ) ) {
            return;
        }
        $resolvedPost = $post instanceof \WP_Post ? $post : get_post( $postId );
        $postType = $resolvedPost instanceof \WP_Post ? (string) $resolvedPost->post_type : ( function_exists( 'get_post_type' ) ? (string) get_post_type( $postId ) : '' );
        if ( ! self::isPublicPostType( $postType ) ) {
            return;
        }
        $want = ! empty( $_POST['ys_cache_never_cache'] );
        $before = get_post_meta( $postId, self::META_KEY, true ) === '1';
        if ( $want === $before ) {
            return;
        }
        if ( $want ) {
            update_post_meta( $postId, self::META_KEY, '1' );
        } else {
            delete_post_meta( $postId, self::META_KEY );
        }
    }

    /**
     * 「不要快取這個頁面」剛被勾選（added_post_meta、updated_post_meta）：清除這一頁與它各語言的網址，自動清除關著也一樣。不論從哪裡勾選
     * （編輯頁、YS MCP、命令列、其他外掛），所以由 YSCache 在每個請求登記，不只後台。取消勾選不必清除：這一頁沒有副本。
     */
    public static function marked( $metaId, $postId, $key, $value = null ): void {
        if ( $key !== self::META_KEY || ! is_scalar( $value ) || (string) $value !== '1' ) {
            return;
        }
        $post = get_post( (int) $postId );
        if ( ! $post instanceof \WP_Post || ! is_post_publicly_viewable( $post ) ) {
            return;
        }
        $url = get_permalink( $post );
        if ( ! is_string( $url ) || $url === '' || wp_parse_url( $url, PHP_URL_QUERY ) !== null ) {
            return;
        }
        // 與內容變更走同一條路（YSCacheInvalidation）：請求結束時一次清除，一次勾很多頁不會逐頁連外；CDN 與主機層清不掉時會重試，
        // 只能整站清除的也清得到。
        // is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的 YSCache。
        $settings = is_callable( [ YSCache::class, 'knownSettings' ] ) ? YSCache::knownSettings() : YSCache::settings();
        if ( $settings === null && ! doing_action( 'shutdown' ) ) {
            // 讀不到設定，不知道自動清除開著沒有，也不知道還有哪些層：自己的副本先清掉，請求結束時再看一次。
            YSCache::purgePage( $url, false );
            add_action( 'shutdown', static function () use ( $metaId, $postId, $key, $value ): void {
                self::marked( $metaId, $postId, $key, $value );
            }, 0, 0 );
            return;
        }
        if ( $settings === null || ! empty( $settings['auto_purge'] ) ) {
            do_action( 'ys_cache_purge_urls', $url );
            return;
        }
        // 自動清除關著時那條路不動作：這裡直接清除一次，不重試。YS CLOUD 與換算不出網址的翻譯頁只能清除整站：網站自己的副本照樣當場清掉，
        // 其他的留到請求結束（在所有外掛之後），不論勾了幾頁都只清一次。
        $whole = self::$siteReason !== null || ( is_callable( [ YSCache::class, 'purgesWholeSite' ] ) && YSCache::purgesWholeSite( $settings ) );
        $translated = class_exists( YSCacheIntegrations::class ) ? ( YSCacheIntegrations::translatedUrls( [ $url ] )[ $url ] ?? [] ) : [];
        foreach ( array_values( array_unique( [ $url, ...$translated ] ) ) as $address ) {
            foreach ( YSCache::purgePage( $address, ! $whole ) as $result ) {
                // YS CLOUD 的伺服器快取也開著，或問不到它的狀態。
                $whole = $whole || ( $result['layer'] === 'YS CLOUD' && $result['status'] === 'error' );
            }
        }
        if ( ! $whole ) {
            return;
        }
        self::$siteReason ??= class_exists( YSCacheClears::class ) ? YSCacheClears::hook( self::META_KEY . ' ' . $post->ID ) : '';
        add_action( 'shutdown', [ self::class, 'purgeMarkedSite' ], PHP_INT_MAX, 0 );
    }

    /** 請求結束：這次勾選了不要快取的頁面，而這個網站只能清除整站（marked()）。 */
    public static function purgeMarkedSite(): void {
        $reason = self::$siteReason;
        self::$siteReason = null;
        if ( $reason !== null ) {
            YSCache::purge( 'all', $reason );
        }
    }

    /** 文章、頁面與公開 CPT 列表列動作：僅對已發布的公開內容加上「清除快取」。 */
    public static function postRowAction( $actions, $post = null ): array {
        $actions = is_array( $actions ) ? $actions : [];
        if ( ! current_user_can( 'manage_options' ) || ! $post instanceof \WP_Post ||
            $post->post_status !== 'publish' || ! self::isPublicPostType( (string) $post->post_type ) ||
            ( function_exists( 'is_post_publicly_viewable' ) && ! is_post_publicly_viewable( $post ) ) ) {
            return $actions;
        }
        $url = get_permalink( $post );
        if ( ! is_string( $url ) || $url === '' || wp_parse_url( $url, PHP_URL_QUERY ) !== null ) {
            return $actions;
        }
        $id = (int) $post->ID;
        $link = self::rowPurgeUrl( [ 'target' => 'post', 'id' => $id ], self::ROW_ACTION . '_post_' . $id );
        $actions['ys_cache_purge'] = '<a href="' . esc_url( $link ) . '">' . esc_html__( 'Purge cache', 'ys-cache' ) . '</a>';
        return $actions;
    }

    /** 公開分類法列表列動作：加上「清除快取」。 */
    public static function termRowAction( $actions, $term = null ): array {
        $actions = is_array( $actions ) ? $actions : [];
        if ( ! current_user_can( 'manage_options' ) || ! $term instanceof \WP_Term ||
            ( function_exists( 'is_taxonomy_viewable' ) && ! is_taxonomy_viewable( $term->taxonomy ) ) ) {
            return $actions;
        }
        $url = get_term_link( $term );
        if ( ( function_exists( 'is_wp_error' ) && is_wp_error( $url ) ) || ! is_string( $url ) || $url === '' ||
            wp_parse_url( $url, PHP_URL_QUERY ) !== null ) {
            return $actions;
        }
        $id = (int) $term->term_id;
        $taxonomy = (string) $term->taxonomy;
        $link = self::rowPurgeUrl( [ 'target' => 'term', 'id' => $id, 'taxonomy' => $taxonomy ], self::ROW_ACTION . '_term_' . $taxonomy . '_' . $id );
        $actions['ys_cache_purge'] = '<a href="' . esc_url( $link ) . '">' . esc_html__( 'Purge cache', 'ys-cache' ) . '</a>';
        return $actions;
    }

    private static function rowPurgeUrl( array $params, string $nonceAction ): string {
        $params = array_merge( [ 'action' => self::ROW_ACTION ], $params, [ '_wpnonce' => wp_create_nonce( $nonceAction ) ] );
        return add_query_arg( $params, admin_url( 'admin-post.php' ) );
    }

    /** 處理列表「清除快取」動作：驗證權限與 nonce，呼叫 YSCache::purgePage()，寫入通知後導回原列表頁。 */
    public static function handleRowPurge(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to purge the cache.', 'ys-cache' ), '', [ 'response' => 403 ] );
        }
        $target = isset( $_GET['target'] ) && is_string( $_GET['target'] ) ? sanitize_key( wp_unslash( $_GET['target'] ) ) : '';
        $id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
        $nonce = isset( $_GET['_wpnonce'] ) && is_string( $_GET['_wpnonce'] ) ? wp_unslash( $_GET['_wpnonce'] ) : '';
        $url = '';
        $fallback = admin_url( 'edit.php' );

        if ( $target === 'post' ) {
            if ( $id <= 0 || ! wp_verify_nonce( $nonce, self::ROW_ACTION . '_post_' . $id ) ) {
                wp_die( esc_html__( 'Verification failed. Reload the page and try again.', 'ys-cache' ), '', [ 'response' => 403 ] );
            }
            $post = get_post( $id );
            if ( $post instanceof \WP_Post && $post->post_type !== 'post' ) {
                $fallback = admin_url( 'edit.php?post_type=' . rawurlencode( (string) $post->post_type ) );
            }
            if ( $post instanceof \WP_Post && $post->post_status === 'publish' && self::isPublicPostType( (string) $post->post_type ) &&
                ( ! function_exists( 'is_post_publicly_viewable' ) || is_post_publicly_viewable( $post ) ) ) {
                $permalink = get_permalink( $post );
                if ( is_string( $permalink ) ) {
                    $url = $permalink;
                }
            }
        } elseif ( $target === 'term' ) {
            $taxonomy = isset( $_GET['taxonomy'] ) && is_string( $_GET['taxonomy'] ) ? sanitize_key( wp_unslash( $_GET['taxonomy'] ) ) : '';
            if ( $id <= 0 || $taxonomy === '' || ! wp_verify_nonce( $nonce, self::ROW_ACTION . '_term_' . $taxonomy . '_' . $id ) ) {
                wp_die( esc_html__( 'Verification failed. Reload the page and try again.', 'ys-cache' ), '', [ 'response' => 403 ] );
            }
            $fallback = admin_url( 'edit-tags.php?taxonomy=' . rawurlencode( $taxonomy ) );
            if ( ! function_exists( 'is_taxonomy_viewable' ) || is_taxonomy_viewable( $taxonomy ) ) {
                $term = get_term( $id, $taxonomy );
                if ( $term instanceof \WP_Term ) {
                    $termLink = get_term_link( $term );
                    if ( is_string( $termLink ) && ( ! function_exists( 'is_wp_error' ) || ! is_wp_error( $termLink ) ) ) {
                        $url = $termLink;
                    }
                }
            }
        } else {
            wp_die( esc_html__( 'Invalid purge target.', 'ys-cache' ), '', [ 'response' => 400 ] );
        }

        $results = $url !== ''
            ? YSCache::purgePage( $url )
            : [ [ 'layer' => 'YS CACHE', 'status' => 'error', 'message' => __( 'The target page URL could not be resolved.', 'ys-cache' ), 'http' => 0 ] ];

        $userId = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        set_transient( self::NOTICE_PREFIX . $userId, [ 'url' => $url, 'results' => $results ], 60 );

        $referer = wp_get_referer();
        $redirect = is_string( $referer ) && $referer !== '' ? $referer : $fallback;
        wp_safe_redirect( add_query_arg( self::RESULT, '1', $redirect ) );
        exit;
    }

    /** 導回列表頁後顯示這一次各快取層的清除結果（讀完即刪除 transient）。 */
    public static function renderNotice(): void {
        if ( ! current_user_can( 'manage_options' ) || ! isset( $_GET[ self::RESULT ] ) ) {
            return;
        }
        $userId = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $key = self::NOTICE_PREFIX . $userId;
        $payload = get_transient( $key );
        delete_transient( $key );
        if ( ! is_array( $payload ) || ! is_array( $payload['results'] ?? null ) || $payload['results'] === [] ) {
            return;
        }
        $results = $payload['results'];
        $statuses = array_column( $results, 'status' );
        $class = in_array( 'error', $statuses, true ) ? 'notice-error'
            : ( in_array( 'ok', $statuses, true ) ? 'notice-success' : 'notice-info' );
        $url = is_string( $payload['url'] ?? null ) ? $payload['url'] : '';
        $path = $url !== '' ? (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?? $url ) : '';
        ?>
        <div class="notice <?php echo esc_attr( $class ); ?> is-dismissible">
            <p><strong>YS CACHE:</strong> <?php
                echo $path !== ''
                    ? esc_html( sprintf(
                        /* translators: %s: path of the purged page. */
                        __( 'Cache purge finished for %s.', 'ys-cache' ),
                        YSCacheAdmin::displayPath( $path )
                    ) )
                    : esc_html__( 'Cache purge finished.', 'ys-cache' );
            ?></p>
            <ul>
                <?php foreach ( $results as $layer ) : ?>
                    <?php if ( is_array( $layer ) ) : ?>
                        <li><?php echo esc_html( trim( (string) ( $layer['layer'] ?? '' ) . ' — ' . (string) ( $layer['message'] ?? '' ) ) ); ?></li>
                    <?php endif; ?>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php
    }
}
