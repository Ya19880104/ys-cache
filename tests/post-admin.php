<?php
/** F6 後台介面：編輯頁「不要快取這個頁面」中繼方塊（meta 存取、權限、nonce、改了才動作；從別處勾選也會清掉那一頁，這時讀不到設定就等請求結束再判斷）與文章／分類列表「清除快取」列動作。 */

namespace YangSheep\Cache {
    final class YSCache {
        public const NEVER_CACHE_META = '_ys_cache_never_cache';
        public static array $purgedUrls = [];
        /** 設定「內容變更時自動清除」。 */
        public static bool $autoPurge = false;
        public static array $purgeResults = [
            [ 'layer' => 'YS CACHE', 'status' => 'ok', 'message' => 'This page’s HTML cache was cleared.', 'http' => 0 ],
            [ 'layer' => 'Cloudflare', 'status' => 'ok', 'message' => 'Purged 1 URL.', 'http' => 200 ],
        ];

        /** 只能清除整站的網站（YS CLOUD 保存 HTML，或有換算不出網址的翻譯頁）。 */
        public static bool $wholeSite = false;
        public static array $purges = [];

        /** $GLOBALS['unreadable']：這次讀不到設定，settings() 給的是預設值（自動清除開著）。 */
        public static function settings(): array {
            return [ 'auto_purge' => self::$autoPurge || ! empty( $GLOBALS['unreadable'] ) ];
        }

        public static function knownSettings(): ?array {
            return empty( $GLOBALS['unreadable'] ) ? self::settings() : null;
        }

        public static function purgesWholeSite( array $settings ): bool {
            return self::$wholeSite && $settings === self::settings();
        }

        public static function purge( string $scope, string $reason = 'manual' ): array {
            self::$purges[] = [ $scope, $reason ];
            return self::$purgeResults;
        }

        public static function purgePage( string $url, bool $outer = true ): array {
            self::$purgedUrls[] = $outer ? $url : $url . ' (own copy)';
            return $outer ? self::$purgeResults : [ self::$purgeResults[0] ];
        }
    }
}

namespace YangSheep\Cache {
    /** TranslatePress 的各語言網址：$GLOBALS['translations'][原網址] = [ 翻譯網址... ]。 */
    final class YSCacheIntegrations {
        public static function translatedUrls( array $urls ): array {
            return array_intersect_key( $GLOBALS['translations'] ?? [], array_flip( $urls ) );
        }
    }
}

namespace YangSheep\Cache\Admin {
    final class YSCacheAdmin {
        public static function displayPath( string $path ): string {
            return rawurldecode( $path );
        }
    }
}

namespace {
    use YangSheep\Cache\Admin\YSCachePostAdmin;
    use YangSheep\Cache\YSCache;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    define( 'ABSPATH', __DIR__ . '/' );

    final class WP_Post {
        public function __construct(
            public int $ID,
            public string $post_type,
            public string $post_status = 'publish',
            public string $post_name = 'sample'
        ) {}
    }

    final class WP_Term {
        public function __construct(
            public int $term_id,
            public string $taxonomy,
            public string $slug = 'news'
        ) {}
    }

    final class WP_Error {}

    final class DieSignal extends RuntimeException {
        public function __construct( string $message, public int $status ) { parent::__construct( $message ); }
    }

    final class RedirectSignal extends RuntimeException {
        public function __construct( public string $location ) { parent::__construct( $location ); }
    }

    function __( $text, $domain = '' ) { return $text; }
    function esc_html__( $text, $domain = '' ) { return $text; }
    function esc_html_e( $text, $domain = '' ) { echo esc_html( $text ); }
    function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
    function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
    function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
    function checked( $checked, $current = true, $display = true ) {
        $out = (bool) $checked === (bool) $current ? " checked='checked'" : '';
        if ( $display ) { echo $out; }
        return $out;
    }
    function add_action( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['hooks']['actions'][ $hook ][] = $cb; $GLOBALS['priority'][ $hook ] = $prio; }
    function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['hooks']['filters'][ $hook ][] = $cb; }
    function do_action( $hook, ...$args ) { $GLOBALS['fired'][] = [ $hook, ...$args ]; }
    function doing_action( $hook ) { return in_array( $hook, $GLOBALS['wp_current_filter'] ?? [], true ); }
    function add_meta_box( $id, $title, $cb, $screen, $context, $priority ) {
        $GLOBALS['metaboxes'][] = compact( 'id', 'title', 'screen', 'context', 'priority' );
    }
    function wp_nonce_field( $action, $name ) {
        echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '">';
    }
    function wp_create_nonce( $action ) { return 'nonce:' . $action; }
    function wp_verify_nonce( $nonce, $action ) { return $nonce === 'nonce:' . $action ? 1 : false; }
    function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
    function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
    function absint( $value ) { return abs( (int) $value ); }
    function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
    function admin_url( $path = '' ) { return 'https://store.example.test/wp-admin/' . ltrim( $path, '/' ); }
    function add_query_arg( $key, $value = null, $url = null ) {
        if ( is_array( $key ) ) {
            $params = $key;
            $base = (string) $value;
        } else {
            $params = [ $key => $value ];
            $base = (string) $url;
        }
        $parts = parse_url( $base );
        $query = [];
        if ( isset( $parts['query'] ) ) {
            parse_str( $parts['query'], $query );
        }
        $query = array_merge( $query, $params );
        $prefix = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? 'store.example.test' ) . ( $parts['path'] ?? '' );
        return $prefix . '?' . http_build_query( $query );
    }
    function current_user_can( $cap, ...$args ) {
        if ( $cap === 'manage_options' ) { return ! empty( $GLOBALS['can_manage'] ); }
        if ( $cap === 'edit_post' ) { return ! empty( $GLOBALS['can_edit'] ); }
        return false;
    }
    function get_current_user_id() { return 7; }
    function get_post_type_object( $type ) {
        return in_array( $type, [ 'post', 'page', 'product', 'attachment' ], true )
            ? (object) [ 'public' => true, 'name' => $type ]
            : (object) [ 'public' => false, 'name' => $type ];
    }
    function is_post_type_viewable( $obj ) { return is_object( $obj ) && ! empty( $obj->public ); }
    // 和 WordPress 相同：沒有給文章（null）時看的是正在顯示的那一篇。
    function is_post_publicly_viewable( $post ) { $post ??= $GLOBALS['post'] ?? null; return $post instanceof WP_Post && $post->post_status === 'publish' && $post->post_type !== 'private_cpt'; }
    function get_taxonomies( $args, $output ) {
        return [
            'category' => (object) [ 'name' => 'category', 'public' => true ],
            'product_cat' => (object) [ 'name' => 'product_cat', 'public' => true ],
            'hidden_tax' => (object) [ 'name' => 'hidden_tax', 'public' => false ],
        ];
    }
    function is_taxonomy_viewable( $tax ) {
        $name = is_object( $tax ) ? $tax->name : (string) $tax;
        return in_array( $name, [ 'category', 'product_cat' ], true );
    }
    function get_post( $id ) { return $GLOBALS['posts'][ (int) $id ] ?? null; }
    function get_post_type( $id ) { return isset( $GLOBALS['posts'][ (int) $id ] ) ? $GLOBALS['posts'][ (int) $id ]->post_type : false; }
    function get_permalink( $post ) {
        $post ??= $GLOBALS['post'] ?? null;
        $post = $post instanceof WP_Post ? $post : ( $GLOBALS['posts'][ (int) $post ] ?? null );
        if ( ! $post ) { return false; }
        if ( $post->post_name === 'plain-query' ) { return 'https://store.example.test/?p=' . $post->ID; }
        return 'https://store.example.test/' . $post->post_name . '/';
    }
    function get_term( $id, $tax ) {
        $term = $GLOBALS['terms'][ (int) $id ] ?? null;
        return $term && $term->taxonomy === $tax ? $term : null;
    }
    function get_term_link( $term ) {
        if ( $term->slug === 'broken' ) { return new WP_Error(); }
        return 'https://store.example.test/' . $term->taxonomy . '/' . $term->slug . '/';
    }
    function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
    function get_post_meta( $id, $key, $single = false ) {
        $val = $GLOBALS['meta'][ $id ][ $key ] ?? '';
        return $single ? $val : ( $val === '' ? [] : [ $val ] );
    }
    /** 與 WordPress 相同：值沒有變就不寫入，也不觸發掛鉤；掛鉤在寫入之後，收到的是呼叫端給的值。 */
    function update_post_meta( $id, $key, $value ) {
        $old = $GLOBALS['meta'][ $id ][ $key ] ?? null;
        $new = is_array( $value ) ? serialize( $value ) : (string) $value;
        if ( $old === $new ) { return false; }
        $GLOBALS['meta'][ $id ][ $key ] = $new;
        foreach ( $GLOBALS['hooks']['actions'][ $old === null ? 'added_post_meta' : 'updated_post_meta' ] ?? [] as $callback ) { $callback( 1, $id, $key, $value ); }
        return true;
    }
    function delete_post_meta( $id, $key ) { unset( $GLOBALS['meta'][ $id ][ $key ] ); return true; }
    function wp_is_post_revision( $id ) { return ! empty( $GLOBALS['is_revision'] ); }
    function wp_is_post_autosave( $id ) { return ! empty( $GLOBALS['is_autosave'] ); }
    function set_transient( $key, $value, $ttl ) { $GLOBALS['transients'][ $key ] = $value; return true; }
    function get_transient( $key ) { return $GLOBALS['transients'][ $key ] ?? false; }
    function delete_transient( $key ) { unset( $GLOBALS['transients'][ $key ] ); return true; }
    function wp_get_referer() { return $GLOBALS['referer'] ?? false; }
    function wp_safe_redirect( $location ) { throw new RedirectSignal( (string) $location ); }
    function wp_die( $message, $title = '', $args = [] ) { throw new DieSignal( (string) $message, (int) ( $args['response'] ?? 500 ) ); }

    require dirname( __DIR__ ) . '/src/Admin/YSCachePostAdmin.php';
    require dirname( __DIR__ ) . '/src/YSCacheClears.php';

    function expect_same( $expected, $actual, string $label ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $label . "\nexpected: " . var_export( $expected, true ) . "\nactual:   " . var_export( $actual, true ) );
        }
    }

    YSCachePostAdmin::register();
    // 每個請求都由 YSCache 登記（tests/settings-save.php 確認）。
    add_action( 'added_post_meta', [ YSCachePostAdmin::class, 'marked' ], 10, 4 );
    add_action( 'updated_post_meta', [ YSCachePostAdmin::class, 'marked' ], 10, 4 );
    expect_same( true, isset( $GLOBALS['hooks']['actions']['add_meta_boxes'], $GLOBALS['hooks']['actions']['save_post'],
        $GLOBALS['hooks']['actions']['admin_init'], $GLOBALS['hooks']['actions']['admin_post_ys_cache_row_purge'],
        $GLOBALS['hooks']['actions']['admin_notices'], $GLOBALS['hooks']['filters']['post_row_actions'],
        $GLOBALS['hooks']['filters']['page_row_actions'], $GLOBALS['hooks']['filters']['removable_query_args'] ),
        'All metabox, row action, handler, and notice hooks are registered' );

    $GLOBALS['posts'] = [
        10 => new WP_Post( 10, 'post', 'publish', 'hello-world' ),
        11 => new WP_Post( 11, 'page', 'publish', 'landing' ),
        12 => new WP_Post( 12, 'post', 'draft', 'draft-post' ),
        13 => new WP_Post( 13, 'private_cpt', 'publish', 'internal' ),
        14 => new WP_Post( 14, 'attachment', 'inherit', 'photo' ),
        15 => new WP_Post( 15, 'post', 'publish', 'plain-query' ),
    ];
    $GLOBALS['terms'] = [
        20 => new WP_Term( 20, 'category', 'news' ),
        21 => new WP_Term( 21, 'product_cat', 'gifts' ),
        22 => new WP_Term( 22, 'category', 'broken' ),
    ];

    // 一、中繼方塊註冊與輸出。
    $GLOBALS['can_manage'] = false;
    $GLOBALS['metaboxes'] = [];
    YSCachePostAdmin::addMetaBox( 'post' );
    expect_same( [], $GLOBALS['metaboxes'], 'Non-admins do not see the metabox' );

    $GLOBALS['can_manage'] = true;
    YSCachePostAdmin::addMetaBox( 'attachment' );
    YSCachePostAdmin::addMetaBox( 'private_cpt' );
    expect_same( [], $GLOBALS['metaboxes'], 'Attachment and non-public post types get no metabox' );

    YSCachePostAdmin::addMetaBox( 'post' );
    YSCachePostAdmin::addMetaBox( 'product' );
    expect_same( [ 'post', 'product' ], array_column( $GLOBALS['metaboxes'], 'screen' ), 'Public post types register the sidebar YS CACHE metabox' );
    expect_same( [ 'YS CACHE', 'side' ], [ $GLOBALS['metaboxes'][0]['title'], $GLOBALS['metaboxes'][0]['context'] ], 'Metabox title and side placement match design' );

    ob_start();
    YSCachePostAdmin::renderMetaBox( $GLOBALS['posts'][10] );
    $uncheckedHtml = (string) ob_get_clean();
    expect_same( true, str_contains( $uncheckedHtml, 'ys_cache_never_cache' ) && ! str_contains( $uncheckedHtml, "checked='checked'" ), 'Unchecked post renders unchecked box' );

    // 二、中繼方塊存檔：權限、nonce、修訂版、改了才動作與清除快取。
    $GLOBALS['can_edit'] = true;
    $GLOBALS['meta'] = [];
    YSCache::$purgedUrls = [];

    // 沒有 nonce（例如快速編輯）不會改動既有 meta。
    $GLOBALS['meta'][10]['_ys_cache_never_cache'] = '1';
    $_POST = [];
    YSCachePostAdmin::saveMetaBox( 10, $GLOBALS['posts'][10] );
    expect_same( '1', $GLOBALS['meta'][10]['_ys_cache_never_cache'] ?? '', 'Missing nonce (e.g. Quick Edit) leaves meta untouched' );

    // 錯誤 nonce 拒絕。
    $_POST = [ 'ys_cache_post_options_nonce' => 'wrong', 'ys_cache_never_cache' => '' ];
    YSCachePostAdmin::saveMetaBox( 10, $GLOBALS['posts'][10] );
    expect_same( '1', $GLOBALS['meta'][10]['_ys_cache_never_cache'] ?? '', 'Invalid nonce leaves meta untouched' );

    // 沒有 manage_options 權限拒絕。
    $GLOBALS['can_manage'] = false;
    $_POST = [ 'ys_cache_post_options_nonce' => 'nonce:ys_cache_post_options_10' ];
    YSCachePostAdmin::saveMetaBox( 10, $GLOBALS['posts'][10] );
    expect_same( '1', $GLOBALS['meta'][10]['_ys_cache_never_cache'] ?? '', 'Non-admin cannot change meta' );

    // 修訂版與自動儲存忽略。
    $GLOBALS['can_manage'] = true;
    $GLOBALS['is_revision'] = true;
    YSCachePostAdmin::saveMetaBox( 10, $GLOBALS['posts'][10] );
    expect_same( '1', $GLOBALS['meta'][10]['_ys_cache_never_cache'] ?? '', 'Revisions are ignored' );
    $GLOBALS['is_revision'] = false;
    $GLOBALS['is_autosave'] = true;
    YSCachePostAdmin::saveMetaBox( 10, $GLOBALS['posts'][10] );
    expect_same( '1', $GLOBALS['meta'][10]['_ys_cache_never_cache'] ?? '', 'Autosaves are ignored' );
    $GLOBALS['is_autosave'] = false;

    // 取消勾選 → 刪除 meta，不清除快取。
    $_POST = [ 'ys_cache_post_options_nonce' => 'nonce:ys_cache_post_options_10' ];
    YSCachePostAdmin::saveMetaBox( 10, $GLOBALS['posts'][10] );
    expect_same( false, isset( $GLOBALS['meta'][10]['_ys_cache_never_cache'] ), 'Unchecking deletes _ys_cache_never_cache meta' );
    expect_same( [], YSCache::$purgedUrls, 'Unchecking does not purge' );

    // 勾選 → 存成 '1' 並清除那一頁。自動清除關著（這裡與以下各項）：直接呼叫 YSCache::purgePage()。
    $_POST = [ 'ys_cache_post_options_nonce' => 'nonce:ys_cache_post_options_10', 'ys_cache_never_cache' => '1' ];
    YSCachePostAdmin::saveMetaBox( 10, $GLOBALS['posts'][10] );
    expect_same( '1', $GLOBALS['meta'][10]['_ys_cache_never_cache'] ?? '', 'Checking saves _ys_cache_never_cache = 1' );
    expect_same( [ 'https://store.example.test/hello-world/' ], YSCache::$purgedUrls, 'Checking purges that post URL' );

    // 已經勾選的狀態再存一次 → 沒改就不重複清除。
    YSCachePostAdmin::saveMetaBox( 10, $GLOBALS['posts'][10] );
    expect_same( [ 'https://store.example.test/hello-world/' ], YSCache::$purgedUrls, 'Saving without changing the checkbox does not purge again' );
    // TranslatePress：各語言的網址一起清除。
    delete_post_meta( 10, '_ys_cache_never_cache' );
    YSCache::$purgedUrls = [];
    $GLOBALS['translations'] = [ 'https://store.example.test/hello-world/' => [ 'https://store.example.test/en/hello-world/' ] ];
    YSCachePostAdmin::saveMetaBox( 10, $GLOBALS['posts'][10] );
    expect_same( [ 'https://store.example.test/hello-world/', 'https://store.example.test/en/hello-world/' ], YSCache::$purgedUrls, 'Checking purges the translated addresses too' );
    unset( $GLOBALS['translations'] );
    YSCache::$purgedUrls = [ 'https://store.example.test/hello-world/' ];

    // 草稿勾選 → 存 meta，但不送不存在的草稿網址去清除。
    $_POST = [ 'ys_cache_post_options_nonce' => 'nonce:ys_cache_post_options_12', 'ys_cache_never_cache' => '1' ];
    YSCachePostAdmin::saveMetaBox( 12, $GLOBALS['posts'][12] );
    expect_same( '1', $GLOBALS['meta'][12]['_ys_cache_never_cache'] ?? '', 'Draft can store never-cache meta' );
    expect_same( 1, count( YSCache::$purgedUrls ), 'Draft check does not call purgePage' );

    // 不經過編輯畫面（YS MCP、命令列、其他外掛直接改欄位，沒有登入的管理員）：一樣立刻清掉那一頁。別的欄位、別的值與沒有公開網址的不清。
    $_POST = [];
    $GLOBALS['can_manage'] = $GLOBALS['can_edit'] = false;
    foreach ( [ [ 11, '1' ], [ 11, 1 ], [ 10, true ] ] as [ $id, $value ] ) {
        unset( $GLOBALS['meta'][ $id ] );
        YSCache::$purgedUrls = [];
        update_post_meta( $id, '_ys_cache_never_cache', $value );
        expect_same( 1, count( YSCache::$purgedUrls ), 'Marking the page elsewhere purges it: ' . var_export( $value, true ) );
    }
    update_post_meta( 11, '_ys_cache_never_cache', '0' );
    YSCache::$purgedUrls = [];
    update_post_meta( 11, '_ys_cache_never_cache', '1' );
    expect_same( [ 'https://store.example.test/landing/' ], YSCache::$purgedUrls, 'A field that already exists counts too' );
    YSCache::$purgedUrls = [];
    update_post_meta( 11, '_ys_cache_never_cache', '0' );
    update_post_meta( 11, '_ys_cache_never_cache', [ '1' ] );
    update_post_meta( 11, '_other_field', '1' );
    $GLOBALS['post'] = $GLOBALS['posts'][10];
    foreach ( [ 12, 13, 15, 999 ] as $id ) {
        unset( $GLOBALS['meta'][ $id ] );
        update_post_meta( $id, '_ys_cache_never_cache', '1' );
    }
    expect_same( [ [], [] ], [ YSCache::$purgedUrls, $GLOBALS['fired'] ?? [] ], 'Other values, other fields, drafts, non-public types, plain addresses and missing posts purge nothing' );

    // 自動清除開著（預設）：與內容變更走同一條路（YSCacheInvalidation）。請求結束時一次清除，一次勾很多頁不會逐頁連外；外層快取清不掉時會重試，
    // 只能整站清除的也清得到。各語言的網址由那條路加上。
    YSCache::$autoPurge = true;
    $GLOBALS['translations'] = [ 'https://store.example.test/hello-world/' => [ 'https://store.example.test/en/hello-world/' ] ];
    foreach ( [ 10, 11, 12, 13, 15, 999 ] as $id ) {
        unset( $GLOBALS['meta'][ $id ] );
        update_post_meta( $id, '_ys_cache_never_cache', '1' );
    }
    update_post_meta( 11, '_ys_cache_never_cache', '0' );
    expect_same( [ [ [ 'ys_cache_purge_urls', 'https://store.example.test/hello-world/' ], [ 'ys_cache_purge_urls', 'https://store.example.test/landing/' ] ], [] ],
        [ $GLOBALS['fired'] ?? [], YSCache::$purgedUrls ], 'With automatic purges on, the marked pages are handed to the purge of this request' );
    YSCache::$autoPurge = false;
    unset( $GLOBALS['translations'] );
    // 自動清除關著，而且只能清除整站：逐頁清除只會得到一個沒有人看到的錯誤，公開的副本會留到到期。改成請求結束時清除整站一次，不論勾了幾頁。
    // 網站自己的副本照樣當場清掉：一個命令勾了很多頁、跑了很久或中途被停掉時，勾過的頁面也不再公開。
    $end = static function (): void {
        $GLOBALS['wp_current_filter'] = [ 'shutdown' ];
        foreach ( array_unique( $GLOBALS['hooks']['actions']['shutdown'] ?? [], SORT_REGULAR ) as $callback ) { $callback(); }
        unset( $GLOBALS['wp_current_filter'], $GLOBALS['hooks']['actions']['shutdown'] );
    };
    YSCache::$wholeSite = true;
    YSCache::$purgedUrls = $GLOBALS['fired'] = [];
    foreach ( [ 10, 11, 12, 999 ] as $id ) {
        unset( $GLOBALS['meta'][ $id ] );
        $GLOBALS['wp_current_filter'] = [ 'wp_ajax_mark_pages', 'added_post_meta' ];
        update_post_meta( $id, '_ys_cache_never_cache', '1' );
    }
    expect_same( [ [ 'https://store.example.test/hello-world/ (own copy)', 'https://store.example.test/landing/ (own copy)' ], [], [] ], [ YSCache::$purgedUrls, YSCache::$purges, $GLOBALS['fired'] ],
        'Pages that cannot be purged one by one wait for the end of the request, except for the copy of the site itself' );
    expect_same( PHP_INT_MAX, $GLOBALS['priority']['shutdown'] ?? null, 'After every other plugin, so that a page marked inside the shutdown action counts too' );
    $end();
    expect_same( [ [ 'all', 'added_post_meta _ys_cache_never_cache 10 in wp_ajax_mark_pages' ] ], YSCache::$purges, 'The site is purged once, with the page that caused it' );
    // 同一個程序裡之後再勾選（命令列）：再清一次。沒有要清的，或文章沒有公開網址時不清。
    unset( $GLOBALS['meta'][12] );
    update_post_meta( 12, '_ys_cache_never_cache', '1' );
    $end();
    expect_same( 1, count( YSCache::$purges ), 'A draft purges nothing' );
    unset( $GLOBALS['meta'][11] );
    $GLOBALS['wp_current_filter'] = [ 'added_post_meta' ];
    update_post_meta( 11, '_ys_cache_never_cache', '1' );
    $end();
    YSCachePostAdmin::purgeMarkedSite();
    expect_same( [ 2, [ 'all', 'added_post_meta _ys_cache_never_cache 11' ] ], [ count( YSCache::$purges ), YSCache::$purges[1] ?? null ], 'Marking another page later purges once more' );
    YSCache::$wholeSite = false;
    // HTML 由 YS CACHE 保存，但 YS CLOUD 的伺服器快取也開著，或問不到它的狀態：逐頁清除只清得到本機，YS CLOUD 與 CDN 的副本還在。同樣改成請求
    // 結束時清除整站一次；已經知道要清除整站時，後面的頁面不再各問一次。其他服務的錯誤（例如 CDN 的金鑰過期）清除整站也沒有用，不清。
    $results = YSCache::$purgeResults;
    $mark = static function ( int ...$ids ): void {
        YSCache::$purgedUrls = YSCache::$purges = [];
        foreach ( $ids as $id ) {
            unset( $GLOBALS['meta'][ $id ] );
            $GLOBALS['wp_current_filter'] = [ 'added_post_meta' ];
            update_post_meta( $id, '_ys_cache_never_cache', '1' );
        }
    };
    YSCache::$purgeResults = [ $results[0], [ 'layer' => 'YS CLOUD', 'status' => 'error', 'message' => 'YS CLOUD uses entire-site purges.', 'http' => 0 ] ];
    $GLOBALS['translations'] = [ 'https://store.example.test/hello-world/' => [ 'https://store.example.test/en/hello-world/' ] ];
    $mark( 10, 11 );
    unset( $GLOBALS['translations'] );
    expect_same( [ [ 'https://store.example.test/hello-world/', 'https://store.example.test/en/hello-world/ (own copy)', 'https://store.example.test/landing/ (own copy)' ], [] ], [ YSCache::$purgedUrls, YSCache::$purges ],
        'YS CLOUD keeps pages as well: the first address tells' );
    $end();
    expect_same( [ [ 'all', 'added_post_meta _ys_cache_never_cache 10' ] ], YSCache::$purges, 'and the site is purged once' );
    $mark( 11 );
    $end();
    expect_same( [ [ 'https://store.example.test/landing/' ], 1 ], [ YSCache::$purgedUrls, count( YSCache::$purges ) ], 'A later request asks again' );
    foreach ( [ 'Another service that fails' => [ 'Cloudflare', 'error', 403 ], 'YS CLOUD that did its part' => [ 'YS CLOUD', 'ok', 200 ] ] as $label => [ $layer, $status, $http ] ) {
        YSCache::$purgeResults = [ $results[0], [ 'layer' => $layer, 'status' => $status, 'message' => 'Answer.', 'http' => $http ] ];
        $mark( 10, 11 );
        $end();
        expect_same( [ 2, [] ], [ count( YSCache::$purgedUrls ), YSCache::$purges ], $label . ' does not cost the whole site its cache' );
    }
    YSCache::$purgeResults = $results;
    // 勾選時讀不到設定：不知道自動清除開著沒有。自己的副本當場清掉，其餘等請求結束時再看；那時還是讀不到，就交給內容變更那條路。
    $landing = 'https://store.example.test/landing/';
    foreach ( [
        'readable at the end, automatic purges off' => [ false, false, [ $landing . ' (own copy)', $landing ], [] ],
        'readable at the end, automatic purges on' => [ true, false, [ $landing . ' (own copy)' ], [ [ 'ys_cache_purge_urls', $landing ] ] ],
        'not readable at all' => [ false, true, [ $landing . ' (own copy)' ], [ [ 'ys_cache_purge_urls', $landing ] ] ],
    ] as $label => [ $auto, $still, $purged, $fired ] ) {
        YSCache::$autoPurge = $auto;
        $GLOBALS['unreadable'] = true;
        $GLOBALS['fired'] = [];
        $mark( 11 );
        expect_same( [ [ $landing . ' (own copy)' ], [] ], [ YSCache::$purgedUrls, $GLOBALS['fired'] ], 'Settings that cannot be read while a page is marked: ' . $label );
        $GLOBALS['unreadable'] = $still;
        $end();
        expect_same( [ $purged, $fired, [] ], [ YSCache::$purgedUrls, $GLOBALS['fired'], YSCache::$purges ], 'At the end of that request: ' . $label );
    }
    $GLOBALS['unreadable'] = YSCache::$autoPurge = false;
    $GLOBALS['fired'] = [];
    $GLOBALS['can_manage'] = $GLOBALS['can_edit'] = true;
    YSCache::$purgedUrls = [ 'https://store.example.test/hello-world/' ];

    // 確認渲染出已勾選的核取方塊。
    ob_start();
    YSCachePostAdmin::renderMetaBox( $GLOBALS['posts'][10] );
    $checkedHtml = (string) ob_get_clean();
    expect_same( true, str_contains( $checkedHtml, "checked='checked'" ), 'Checked post renders checked box' );

    // 三、文章與分類列表列動作。
    $GLOBALS['can_manage'] = false;
    expect_same( [], YSCachePostAdmin::postRowAction( [], $GLOBALS['posts'][10] ), 'Non-admin sees no post row action' );

    $GLOBALS['can_manage'] = true;
    $postActions = YSCachePostAdmin::postRowAction( [], $GLOBALS['posts'][10] );
    expect_same( true, isset( $postActions['ys_cache_purge'] ) && str_contains( $postActions['ys_cache_purge'], 'action=ys_cache_row_purge' )
        && str_contains( $postActions['ys_cache_purge'], 'target=post' ) && str_contains( $postActions['ys_cache_purge'], 'id=10' ), 'Published post gets row purge link' );
    expect_same( [], YSCachePostAdmin::postRowAction( [], $GLOBALS['posts'][12] ), 'Draft gets no row action' );
    expect_same( [], YSCachePostAdmin::postRowAction( [], $GLOBALS['posts'][13] ), 'Non-public CPT gets no row action' );
    expect_same( [], YSCachePostAdmin::postRowAction( [], $GLOBALS['posts'][14] ), 'Attachment gets no row action' );
    expect_same( [], YSCachePostAdmin::postRowAction( [], $GLOBALS['posts'][15] ), 'Query-string permalink gets no row action' );

    YSCachePostAdmin::registerTaxonomyRowActions();
    expect_same( true, isset( $GLOBALS['hooks']['filters']['category_row_actions'], $GLOBALS['hooks']['filters']['product_cat_row_actions'] )
        && ! isset( $GLOBALS['hooks']['filters']['hidden_tax_row_actions'] ), 'Only viewable public taxonomies register row actions' );

    $termActions = YSCachePostAdmin::termRowAction( [], $GLOBALS['terms'][20] );
    expect_same( true, isset( $termActions['ys_cache_purge'] ) && str_contains( $termActions['ys_cache_purge'], 'target=term' )
        && str_contains( $termActions['ys_cache_purge'], 'taxonomy=category' ) && str_contains( $termActions['ys_cache_purge'], 'id=20' ), 'Public term gets row purge link' );
    expect_same( [], YSCachePostAdmin::termRowAction( [], $GLOBALS['terms'][22] ), 'Term with WP_Error link gets no row action' );

    // 四、admin-post.php 處理器：權限、nonce、清除、導回原頁與結果通知。
    function run_row_purge( array $get ): array {
        $_GET = $get;
        try {
            YSCachePostAdmin::handleRowPurge();
        } catch ( DieSignal $die ) {
            return [ 'die', $die->status, $die->getMessage() ];
        } catch ( RedirectSignal $redir ) {
            return [ 'redirect', 302, $redir->location ];
        }
        throw new RuntimeException( 'Expected wp_die or redirect' );
    }

    $GLOBALS['can_manage'] = false;
    expect_same( 403, run_row_purge( [ 'target' => 'post', 'id' => '10', '_wpnonce' => 'nonce:ys_cache_row_purge_post_10' ] )[1], 'Non-admin denied on row purge' );

    $GLOBALS['can_manage'] = true;
    expect_same( 403, run_row_purge( [ 'target' => 'post', 'id' => '10', '_wpnonce' => 'bad' ] )[1], 'Bad post nonce returns 403' );
    expect_same( 403, run_row_purge( [ 'target' => 'term', 'id' => '20', 'taxonomy' => 'category', '_wpnonce' => 'bad' ] )[1], 'Bad term nonce returns 403' );
    expect_same( 400, run_row_purge( [ 'target' => 'unknown', 'id' => '1', '_wpnonce' => 'x' ] )[1], 'Unknown target returns 400' );

    YSCache::$purgedUrls = [];
    $GLOBALS['referer'] = 'https://store.example.test/wp-admin/edit.php?paged=2';
    $res = run_row_purge( [ 'target' => 'post', 'id' => '10', '_wpnonce' => 'nonce:ys_cache_row_purge_post_10' ] );
    expect_same( [ 'redirect', 'https://store.example.test/wp-admin/edit.php?paged=2&ys_cache_purged=1' ], [ $res[0], $res[2] ], 'Post row purge redirects back to original list page' );
    expect_same( [ 'https://store.example.test/hello-world/' ], YSCache::$purgedUrls, 'Post row purge calls YSCache::purgePage()' );

    // 導回後顯示一次各層清除結果並刪除 transient。
    $_GET = [ 'ys_cache_purged' => '1' ];
    ob_start();
    YSCachePostAdmin::renderNotice();
    $notice = (string) ob_get_clean();
    expect_same( true, str_contains( $notice, 'notice-success' ) && str_contains( $notice, '/hello-world/' )
        && str_contains( $notice, 'YS CACHE' ) && str_contains( $notice, 'Cloudflare' ), 'Notice displays purged path and every layer result' );
    ob_start();
    YSCachePostAdmin::renderNotice();
    expect_same( '', (string) ob_get_clean(), 'Notice transient is consumed on first render' );

    // 分類清除（無 referer 時退回 edit-tags.php）。
    YSCache::$purgedUrls = [];
    $GLOBALS['referer'] = false;
    $resTerm = run_row_purge( [ 'target' => 'term', 'id' => '21', 'taxonomy' => 'product_cat', '_wpnonce' => 'nonce:ys_cache_row_purge_term_product_cat_21' ] );
    expect_same( [ 'redirect', 'https://store.example.test/wp-admin/edit-tags.php?taxonomy=product_cat&ys_cache_purged=1' ], [ $resTerm[0], $resTerm[2] ], 'Term row purge falls back to edit-tags.php' );
    expect_same( [ 'https://store.example.test/product_cat/gifts/' ], YSCache::$purgedUrls, 'Term row purge calls YSCache::purgePage() with term link' );

    // 錯誤層級通知樣式。
    YSCache::$purgeResults = [ [ 'layer' => 'YS CLOUD', 'status' => 'error', 'message' => 'YS CLOUD uses entire-site purges.', 'http' => 0 ] ];
    run_row_purge( [ 'target' => 'post', 'id' => '11', '_wpnonce' => 'nonce:ys_cache_row_purge_post_11' ] );
    $_GET = [ 'ys_cache_purged' => '1' ];
    ob_start();
    YSCachePostAdmin::renderNotice();
    $errNotice = (string) ob_get_clean();
    expect_same( true, str_contains( $errNotice, 'notice-error' ) && str_contains( $errNotice, 'YS CLOUD' ), 'Error layer result uses notice-error' );

    echo "Post admin metabox and row action checks passed.\n";
}
