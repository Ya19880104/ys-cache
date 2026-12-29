<?php

namespace YangSheep\Cache\Admin;

use YangSheep\Cache\YSCache;
use YangSheep\Cache\YSCacheEarly;

defined( 'ABSPATH' ) || exit;

final class YSCacheAdminBar {
    private const ACTION = 'ys_cache_toolbar_purge';
    private const HANDLE = 'ys-cache-admin-bar';
    /** 這個請求「清除此頁」的網址（currentPage()）。 */
    private static ?string $page = null;

    public static function register(): void {
        add_action( 'admin_bar_menu', [ self::class, 'menu' ], 90 );
        add_action( 'wp_enqueue_scripts', [ self::class, 'enqueue' ] );
        add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
        add_action( 'wp_ajax_' . self::ACTION, [ self::class, 'purge' ] );
    }

    private static function canShow(): bool {
        return is_admin_bar_showing() && current_user_can( 'manage_options' );
    }

    public static function menu( $bar ): void {
        if ( ! $bar instanceof \WP_Admin_Bar || ! self::canShow() ) {
            return;
        }
        $bar->add_node( [
            'id'    => 'ys-cache-purge',
            'title' => esc_html__( 'Purge cache', 'ys-cache' ),
            'meta'  => [ 'tabindex' => 0 ],
        ] );
        // 「清除此頁」只在算得出這一頁的公開網址時出現：前台的公開頁面，以及後台編輯已發布的內容。點了直接清除那個網址，
        // 不會要求輸入網址；後台其他畫面沒有「這一頁」，只提供清除全站。
        if ( self::currentPage() !== '' ) {
            $bar->add_node( [
                'id'     => 'ys-cache-purge-page',
                'parent' => 'ys-cache-purge',
                'title'  => esc_html__( 'Purge this page', 'ys-cache' ),
                'href'   => '#',
            ] );
        }
        $bar->add_node( [
            'id'     => 'ys-cache-purge-site',
            'parent' => 'ys-cache-purge',
            'title'  => esc_html__( 'Purge entire site', 'ys-cache' ),
            'href'   => '#',
        ] );
    }

    public static function enqueue(): void {
        if ( ! self::canShow() ) {
            return;
        }
        wp_enqueue_script( self::HANDLE, plugin_dir_url( YS_CACHE_FILE ) . 'assets/js/ys-cache-admin-bar.js', [ 'wp-a11y' ], YS_CACHE_VERSION, true );
        wp_localize_script( self::HANDLE, 'ysCacheToolbar', [
            'endpoint' => admin_url( 'admin-ajax.php' ),
            'action'   => self::ACTION,
            'nonce'    => wp_create_nonce( self::ACTION ),
            'page'     => self::currentPage(),
            'pending'  => __( 'Purging cache…', 'ys-cache' ),
            'complete' => __( 'Cache purge finished.', 'ys-cache' ),
            'failed'   => __( 'Cache purge failed. Reload the page and try again.', 'ys-cache' ),
            'close'    => __( 'Close', 'ys-cache' ),
        ] );
        wp_add_inline_style( 'admin-bar', '@media screen and (max-width: 782px) { #wpadminbar li#wp-admin-bar-ys-cache-purge { display: block; } }'
            // 清除的結果（ys-cache-admin-bar.js）。前台的佈景樣式也會套到它，所以外觀全部自己寫。
            . '#ys-cache-notice { position: fixed; z-index: 99999; top: calc(var(--wp-admin--admin-bar--height, 32px) + 12px); inset-inline-end: 16px; box-sizing: border-box;'
            . ' max-width: min(420px, calc(100vw - 32px)); max-height: 60vh; overflow: auto; margin: 0; padding: 12px 16px; padding-inline-end: 48px; border: 0;'
            . ' border-inline-start: 4px solid #00a32a; background: #fff; color: #1d2327; box-shadow: 0 3px 16px rgba(0, 0, 0, .3); text-align: start; overflow-wrap: anywhere;'
            . ' font: 400 14px/1.6 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; white-space: pre-line; }'
            . '#ys-cache-notice div { all: unset; display: block; }'
            . '#ys-cache-notice.ys-cache-failed { border-inline-start-color: #d63638; }'
            . '#ys-cache-notice button { all: unset; position: absolute; top: 4px; inset-inline-end: 4px; width: 36px; height: 36px; text-align: center; font-size: 20px; line-height: 36px; cursor: pointer; }'
            . '#ys-cache-notice button:focus-visible { outline: 2px solid #2271b1; outline-offset: -4px; }' );
    }

    /**
     * 「清除此頁」的網址，每個請求只算一次：第一次是載入腳本時（wp_enqueue_scripts 在 wp_head 裡、後台的 admin_enqueue_scripts），
     * 主查詢剛完成。主題沒有呼叫 wp_body_open() 時工具列到 wp_footer 才輸出，範本可能已用 query_posts() 換掉主查詢；
     * 選單沿用同一個結果，出現「清除此頁」時腳本一定拿到網址。
     */
    private static function currentPage(): string {
        return self::$page ??= self::computePage();
    }

    private static function computePage(): string {
        if ( is_admin() ) {
            $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
            if ( ! $screen || $screen->base !== 'post' || $screen->action === 'add' ) {
                return '';
            }
            $post = get_post();
            $url = $post instanceof \WP_Post && is_post_publicly_viewable( $post ) ? wp_get_canonical_url( $post ) : false;
            return is_string( $url ) && wp_parse_url( $url, PHP_URL_QUERY ) === null ? $url : '';
        }
        if ( is_preview() || is_search() || is_404() || is_feed() || array_intersect( self::contentQueryVars(), array_keys( $_GET ) ) ) {
            return '';
        }
        // 訪客請求的網址（外掛可能改寫了 REQUEST_URI，例如 TranslatePress SEO Pack），快取以它為鍵寫入（同 YSCache::visitorUri()）：
        // 早期讀取器記下的網址優先，沒有讀取器時是 YS CACHE 載入時記下的網址。
        if ( defined( 'YS_CACHE_REQUEST_URI' ) && is_string( YS_CACHE_REQUEST_URI ) ) {
            $request = YS_CACHE_REQUEST_URI;
        } elseif ( defined( 'YS_CACHE_LOADED_REQUEST_URI' ) && is_string( YS_CACHE_LOADED_REQUEST_URI ) ) {
            $request = YS_CACHE_LOADED_REQUEST_URI;
        } else {
            $request = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
        }
        if ( $request === '' || strlen( $request ) > 4096 || ! str_starts_with( $request, '/' ) ||
            str_starts_with( $request, '//' ) || preg_match( '/[\x00-\x20\x7f\\\\]/', $request ) ) {
            return '';
        }
        $path = wp_parse_url( $request, PHP_URL_PATH );
        $home = wp_parse_url( home_url( '/' ) );
        if ( ! is_string( $path ) || ! isset( $home['scheme'], $home['host'] ) ) {
            return '';
        }
        $base = rtrim( $home['path'] ?? '', '/' );
        if ( $path !== $base && ! str_starts_with( $path, $base . '/' ) ) {
            return '';
        }
        $port = isset( $home['port'] ) ? ':' . $home['port'] : '';
        return $home['scheme'] . '://' . $home['host'] . $port . $path;
    }

    /**
     * 以查詢參數選出內容的參數：畫面上是那篇內容或彙整（/?pagename=x、/?author_name=x、/?product=x），路徑卻是首頁或別的頁面，
     * 清除路徑清不到這一頁，所以不提供「清除此頁」。包括 WordPress 的內容與日期參數、可公開查詢的文章類型與公開分類法的查詢變數。
     * 不包括 orderby、paged、cpage 等不換內容的參數，以及 YS CACHE 依參數值另存、副本在路徑群組裡的參數（YS CART 的 product 等與
     * 「另外快取的參數」）：清除路徑會一併清掉它們。
     */
    private static function contentQueryVars(): array {
        $vars = [ 'p', 'page_id', 'attachment_id', 'cat', 'tag', 'author', 'post_type', 'lang', 'name', 'pagename', 'author_name', 'category_name',
            'taxonomy', 'term', 'attachment', 'subpost', 'subpost_id', 'm', 'w', 'year', 'monthnum', 'day', 'hour', 'minute', 'second' ];
        $types = array_merge( array_values( (array) get_post_types( [ 'publicly_queryable' => true ], 'objects' ) ),
            array_values( (array) get_taxonomies( [ 'public' => true ], 'objects' ) ) );
        foreach ( $types as $type ) {
            if ( is_object( $type ) && is_string( $type->query_var ?? null ) && $type->query_var !== '' ) {
                $vars[] = $type->query_var;
            }
        }
        return array_values( array_diff( $vars, YSCacheEarly::cacheQueryKeys( YSCache::settings() ) ) );
    }

    public static function purge(): void {
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! current_user_can( 'manage_options' ) ||
            ! check_ajax_referer( self::ACTION, 'nonce', false ) ) {
            wp_send_json_error( [ 'message' => __( 'Access or verification failed. Reload the page.', 'ys-cache' ) ], 403 );
        }
        $scope = isset( $_POST['scope'] ) && is_string( $_POST['scope'] ) ? sanitize_key( $_POST['scope'] ) : '';
        if ( $scope === 'site' ) {
            wp_send_json_success( [ 'results' => YSCache::purge( 'all' ) ] );
        }
        if ( $scope === 'page' ) {
            $url = $_POST['url'] ?? null;
            if ( ! is_string( $url ) || strlen( $url ) > 2048 || trim( $url ) === '' ) {
                wp_send_json_error( [ 'message' => __( 'Enter a valid URL on this site.', 'ys-cache' ) ], 400 );
            }
            wp_send_json_success( [ 'results' => YSCache::purgePage( wp_unslash( $url ) ) ] );
        }
        wp_send_json_error( [ 'message' => __( 'Invalid purge scope.', 'ys-cache' ) ], 400 );
    }
}
