<?php

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

use YangSheep\Cache\YSCacheClears;
use YangSheep\Cache\YSCacheInvalidation;

define( 'ABSPATH', __DIR__ );
// WordPress 把 PHP 的預設時區設成 UTC；網站的時區在 wp_timezone()。
date_default_timezone_set( 'UTC' );
/** 外掛看到的時間：$GLOBALS['clock'] 秒之後。 */
eval( 'namespace YangSheep\\Cache; function time(): int { return \\time() + ( $GLOBALS["clock"] ?? 0 ); }' );
/** 等一下再清一次整站（tests/enhance-purge-automation.php 驗證）：記下要等幾秒。 */
eval( 'namespace YangSheep\\Cache; final class YSCacheEnhancePurge { public static function owe( int $wait = 60 ): void { $GLOBALS["owed"][] = $wait; } }' );

// 警告與通知也算失敗（例如把陣列轉成字串）；以 @ 抑制的除外。
set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
    if ( ! ( error_reporting() & $severity ) ) {
        return false;
    }
    throw new ErrorException( $message, 0, $severity, $file, $line );
} );

final class WP_Post {
    public function __construct(
        public int $ID,
        public string $post_type,
        public string $post_status,
        public int $post_parent = 0,
        public string $post_name = '',
        public int $post_author = 0,
        public string $post_date = '0000-00-00 00:00:00',
        public string $post_title = '',
        public string $post_excerpt = '',
        public string $post_content = '',
        public int $menu_order = 0,
        public string $post_password = ''
    ) {}
}

/** REST API 的請求與回應：只有 YS CACHE 讀取的部分。 */
class WP_HTTP_Response {
    public function __construct( public $data = null, private int $status = 200 ) {}

    public function get_status(): int {
        return $this->status;
    }
}

final class WP_REST_Response extends WP_HTTP_Response {}

final class WP_REST_Request {
    public function __construct( private string $method, private string $route ) {}

    public function get_method(): string {
        return $this->method;
    }

    public function get_route(): string {
        return $this->route;
    }
}

final class WP_Error {}

function is_wp_error( $thing ): bool {
    return $thing instanceof WP_Error;
}

final class WP_Comment {
    public function __construct( public int $comment_post_ID, public string $comment_approved ) {}
}

final class WP_Term {
    public string $slug;
    public int $term_taxonomy_id;

    public function __construct( public string $taxonomy, public int $term_id = 0 ) {
        $this->slug = 'term-' . $term_id;
        $this->term_taxonomy_id = $term_id;
    }
}

final class WC_Product {
    public function __construct( private int $id, private array $changes = [] ) {}

    public function get_id(): int {
        return $this->id;
    }

    /** 儲存前尚未寫入的欄位變更（woocommerce_before_product_object_save 時仍可取得）。 */
    public function get_changes(): array {
        return $this->changes;
    }
}

/** $wpdb 替身：把 prepare() 的參數代入查詢、記錄每次查詢，依查詢種類回傳 $GLOBALS['db'] 的資料；沒有 LIMIT 的查詢直接失敗。 */
final class FixtureDb {
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $termmeta = 'wp_termmeta';
    public string $prefix = 'wp_';

    /** 設定資料表（YSCacheSettingsRepo）：每一頁最近一次清除的時間，以及商品的改變處理到什麼時候。 */
    public function replace( string $table, array $row ): int {
        $GLOBALS['settings_rows'][ $row['setting_name'] ] = $row['setting_value'];
        return 1;
    }

    public function query( string $query ): int {
        if ( preg_match( "/^REPLACE INTO wp_ys_cache_settings \(setting_name, setting_value\) VALUES ((?:(?:, )?\('page:[0-9a-f]{59}', '\d{10}:'\))+)$/", $query, $match ) ) {
            $GLOBALS['settings_writes'] = ( $GLOBALS['settings_writes'] ?? 0 ) + 1;
            preg_match_all( "/\('([^']+)', '([^']+)'\)/", $match[1], $rows );
            $GLOBALS['settings_rows'] = array_combine( $rows[1], $rows[2] ) + $GLOBALS['settings_rows'];
            return count( $rows[1] );
        }
        if ( ! str_starts_with( $query, 'DELETE FROM wp_ys_cache_settings WHERE setting_name LIKE ' ) ) {
            throw new RuntimeException( 'Unexpected query: ' . $query );
        }
        return 0;
    }

    public function prepare( string $query, ...$args ): string {
        $args = is_array( $args[0] ?? null ) ? $args[0] : $args;
        return preg_replace_callback( '/%[sd]/', static function ( array $placeholder ) use ( &$args ): string {
            $value = array_shift( $args );
            return $placeholder[0] === '%d' ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
        }, (string) preg_replace( '/\s+/', ' ', trim( $query ) ) );
    }

    public function esc_like( string $text ): string {
        return addcslashes( $text, '_%\\' );
    }

    /**
     * 組合商品的 _children 反查：db['grouped'] 是組合商品 ID => 子商品 ID，序列化後比對 LIKE 的片段（也會比對到陣列索引）。
     * 圖片的引用：db['thumbnails'] 與 db['galleries'] 是圖片 ID => 文章 ID；featured 是該文章是否以它為精選圖片（MySQL 的布林值是 1／0）。
     */
    public function get_results( string $query ): array {
        $GLOBALS['queries'][] = $query;
        if ( preg_match( "/^SELECT post_id, MAX\( meta_key = '_thumbnail_id' \) AS featured FROM wp_postmeta WHERE \( meta_key = '_thumbnail_id' AND meta_value = '(\d+)' \) OR \( meta_key = '_product_image_gallery' AND FIND_IN_SET\( '(\d+)', meta_value \) \) GROUP BY post_id LIMIT (\d+)$/", $query, $match ) && $match[1] === $match[2] ) {
            $featured = $GLOBALS['db']['thumbnails'][ (int) $match[1] ] ?? [];
            $rows = [];
            foreach ( array_values( array_unique( array_merge( $featured, $GLOBALS['db']['galleries'][ (int) $match[1] ] ?? [] ) ) ) as $postId ) {
                $rows[] = (object) [ 'post_id' => (string) $postId, 'featured' => in_array( $postId, $featured, true ) ? '1' : '0' ];
            }
            return array_slice( $rows, 0, (int) $match[3] );
        }
        if ( ! preg_match( "/^SELECT post_id, meta_value FROM wp_postmeta WHERE meta_key = '_children' AND meta_value LIKE '%(i:\d+;)%' LIMIT (\d+)$/", $query, $match ) ) {
            throw new RuntimeException( 'Unexpected query: ' . $query );
        }
        $rows = [];
        foreach ( $GLOBALS['db']['grouped'] ?? [] as $parent => $children ) {
            $value = serialize( $children );
            if ( str_contains( $value, $match[1] ) ) {
                $rows[] = (object) [ 'post_id' => (string) $parent, 'meta_value' => $value ];
            }
        }
        return array_slice( $rows, 0, (int) $match[2] );
    }

    public function get_var( string $query ): ?string {
        if ( preg_match( "/^SELECT setting_value FROM wp_ys_cache_settings WHERE setting_name = '(page:[0-9a-f]{59})'$/", $query, $match ) ) {
            return $GLOBALS['settings_rows'][ $match[1] ] ?? null;
        }
        return $this->rows( $query )[0] ?? null;
    }

    public function get_col( string $query ): array {
        return $this->rows( $query );
    }

    private function rows( string $query ): array {
        $GLOBALS['queries'][] = $query;
        $db = $GLOBALS['db'];
        if ( ! preg_match( '/ LIMIT (\d+)$/', $query, $limit ) ) {
            throw new RuntimeException( 'Unbounded query: ' . $query );
        }
        if ( preg_match( "/^SELECT i\.ID FROM wp_posts i INNER JOIN wp_postmeta t ON t\.post_id = i\.ID AND t\.meta_key = '_menu_item_type' AND t\.meta_value = 'post_type' INNER JOIN wp_postmeta o ON o\.post_id = i\.ID AND o\.meta_key = '_menu_item_object_id' AND o\.meta_value = '(\d+)' WHERE i\.post_type = 'nav_menu_item' AND i\.post_status = 'publish' LIMIT 1$/", $query, $match ) ) {
            $rows = in_array( (int) $match[1], $db['menu'] ?? [], true ) ? [ 900 ] : [];
        } elseif ( preg_match( "/^SELECT ID FROM wp_posts WHERE post_parent = (\d+) AND post_type = 'page' AND post_status = 'publish' LIMIT 1$/", $query, $match ) ) {
            $rows = $db['children'][ (int) $match[1] ] ?? [];
        } elseif ( preg_match( "/^SELECT DISTINCT term_id FROM wp_termmeta WHERE meta_key = 'thumbnail_id' AND meta_value = '(\d+)' LIMIT \d+$/", $query, $match ) ) {
            $rows = $db['term_thumbnails'][ (int) $match[1] ] ?? [];
        } else {
            throw new RuntimeException( 'Unexpected query: ' . $query );
        }
        return array_map( 'strval', array_slice( $rows, 0, (int) $limit[1] ) );
    }
}

function did_action( string $hook ): int {
    return $GLOBALS['did_actions'][ $hook ] ?? 0;
}

function add_action( string $name, callable $callback, int $priority = 10, int $accepted = 1 ): void {
    $GLOBALS['actions'][ $name ][ $priority ][] = [ $callback, $accepted ];
}

function fire( string $name, ...$args ): void {
    $actions = $GLOBALS['actions'][ $name ] ?? [];
    ksort( $actions );
    $GLOBALS['action_stack'][] = $GLOBALS['wp_current_filter'][] = $name;
    try {
        foreach ( $actions as $callbacks ) {
            foreach ( $callbacks as [ $callback, $accepted ] ) {
                $callback( ...array_slice( $args, 0, $accepted ) );
            }
        }
    } finally {
        array_pop( $GLOBALS['action_stack'] );
        array_pop( $GLOBALS['wp_current_filter'] );
    }
}

function maybe_unserialize( $value ) {
    return is_string( $value ) && ( $data = @unserialize( $value ) ) !== false ? $data : $value;
}

function is_admin(): bool {
    return true;
}

function doing_action( string $name ): bool {
    return in_array( $name, $GLOBALS['action_stack'], true );
}

/** 正在執行的篩選器（plugin.php 的 doing_filter() 與 doing_action() 看同一個堆疊）：測試以 fire() 觸發篩選器。 */
function doing_filter( string $name ): bool {
    return in_array( $name, $GLOBALS['action_stack'], true );
}

/** 網站 ID（WooCommerce 背景工作的掛鉤名稱帶著它）：$GLOBALS['blog_id']，預設 1。 */
function get_current_blog_id(): int {
    return $GLOBALS['blog_id'] ?? 1;
}

/** Customizer 預覽：$GLOBALS['customize_preview']，預設不是。 */
function is_customize_preview(): bool {
    return ! empty( $GLOBALS['customize_preview'] );
}

function get_post( int $id ): ?WP_Post {
    return $GLOBALS['posts'][ $id ] ?? null;
}

/** 商品的 meta：$GLOBALS['post_meta'][ ID ][ 名稱 ] 是每一列的值。 */
function get_post_meta( int $id, string $key, bool $single = false ) {
    $values = $GLOBALS['post_meta'][ $id ][ $key ] ?? [];
    return $single ? $values[0] ?? '' : $values;
}

function get_post_type_object( string $type ): object {
    return (object) [ 'public' => in_array( $type, [ 'page', 'post', 'product', 'novel', 'tome', ...( $GLOBALS['viewable_types'] ?? [] ) ], true ) ];
}

/** @param object|string $type */
function is_post_type_viewable( $type ): bool {
    return ( is_string( $type ) ? get_post_type_object( $type ) : $type )->public;
}

/** viewable_statuses：測試另外開放的公開狀態（外掛註冊的自訂狀態）。 */
function is_post_status_viewable( string $status ): bool {
    return $status === 'publish' || in_array( $status, $GLOBALS['viewable_statuses'] ?? [], true );
}

function is_post_type_hierarchical( string $type ): bool {
    return $type === 'page';
}

function get_comment( int $id ): ?WP_Comment {
    return $GLOBALS['comments'][ $id ] ?? null;
}

/** series：公開但不公開查詢的分類法（固定網址仍可以用它的分類段）。 */
function get_taxonomy( string $taxonomy ): object {
    return (object) [ 'public' => $taxonomy === 'series', 'object_type' => match ( $taxonomy ) {
        'category' => [ 'page', 'post' ],
        'post_tag', 'series' => [ 'post' ],
        'product_visibility', 'product_cat', 'product_tag', 'product_brand', 'pa_color', 'product_shipping_class', 'product_type' => [ 'product' ],
        'shelf' => [ 'novel', 'tome' ],
        // Polylang 的語言：不公開、不能瀏覽，註冊給要翻譯的文章類型。
        'language', 'post_translations' => [ 'post', 'page', 'product' ],
        default => [ 'user' ],
    } ];
}

/**
 * department：可公開瀏覽、只註冊給使用者的分類法（使用者 ID 可能與文章 ID 相同）。shelf：novel 與 tome 共用的分類法。
 * extra_viewable：測試另外開放的分類法（品牌、商品屬性）；hidden_taxonomies：測試關掉的分類法。
 */
function is_taxonomy_viewable( string $taxonomy ): bool {
    return in_array( $taxonomy, [ 'category', 'post_tag', 'product_cat', 'product_tag', 'department', 'shelf', ...( $GLOBALS['extra_viewable'] ?? [] ) ], true )
        && ! in_array( $taxonomy, $GLOBALS['hidden_taxonomies'] ?? [], true );
}

/** extra_product_taxonomies：測試另外註冊給商品的分類法（品牌、商品屬性、運送類別）。 */
function get_object_taxonomies( string $type ): array {
    return match ( $type ) {
        'post' => [ 'category', 'post_tag' ],
        'product' => [ 'product_cat', 'product_tag', 'product_visibility', ...( $GLOBALS['extra_product_taxonomies'] ?? [] ) ],
        'novel', 'tome' => [ 'shelf' ],
        default => [],
    };
}

function get_the_terms( WP_Post $post, string $taxonomy ): array|false {
    $terms = [];
    foreach ( $GLOBALS['object_terms'][ $post->ID ] ?? [] as $id ) {
        if ( $GLOBALS['terms'][ $id ]->taxonomy === $taxonomy ) {
            $terms[] = $GLOBALS['terms'][ $id ];
        }
    }
    return $terms ?: false;
}

function get_term( int $id ): ?WP_Term {
    return $GLOBALS['terms'][ $id ] ?? null;
}

function get_term_by( string $field, int $value, string $taxonomy ): WP_Term|false {
    $term = $field === 'term_taxonomy_id' ? ( $GLOBALS['terms'][ $value ] ?? null ) : null;
    return $term && $term->taxonomy === $taxonomy ? $term : false;
}

function wc_get_product_visibility_term_ids(): array {
    return [ 'outofstock' => 101, 'featured' => 102, 'rated-4' => 104, 'rated-5' => 105 ];
}

function wc_get_page_permalink( string $page ): string {
    return home_url( '/' . $page . '/' );
}

function wc_get_page_id( string $page ): int {
    return (int) ( $GLOBALS['options'][ 'woocommerce_' . $page . '_page_id' ] ?? -1 );
}

function get_permalink( int|WP_Post $post ): string|false {
    $GLOBALS['permalink_calls'] = ( $GLOBALS['permalink_calls'] ?? 0 ) + 1;
    $post = $post instanceof WP_Post ? $post : ( $GLOBALS['posts'][ $post ] ?? null );
    if ( ! $post ) {
        return false;
    }
    // permalink_fails：算固定網址時會丟出例外的文章 ID（網站的固定網址篩選器出錯）。
    if ( ( $GLOBALS['permalink_fails'] ?? 0 ) === $post->ID ) {
        throw new RuntimeException( 'Permalink failure' );
    }
    // 不能公開瀏覽的狀態（包括回收桶）是 ?p=（wp_force_plain_post_permalink()，link-template.php:103-142）。
    if ( in_array( $post->post_status, [ 'draft', 'pending', 'auto-draft', 'future', 'trash' ], true ) ) {
        return home_url( '/?p=' . $post->ID );
    }
    $language = language_prefix( $GLOBALS['pll_posts'][ $post->ID ] ?? '' );
    // category_permalinks：文章的固定網址含第一個分類（%category%）。date_permalinks：含年與月（%year%/%monthnum%），取自物件的 post_date。
    // author_permalinks：含作者（%author%），取自物件的 post_author（link-template.php:264-268）。
    $category = empty( $GLOBALS['category_permalinks'] ) ? '' : ( $GLOBALS['object_terms'][ $post->ID ][0] ?? 0 ) . '/';
    $date = empty( $GLOBALS['date_permalinks'] ) ? '' : str_replace( '-', '/', substr( $post->post_date, 0, 7 ) ) . '/';
    $author = empty( $GLOBALS['author_permalinks'] ) ? '' : 'by-' . $post->post_author . '/';
    return match ( $post->post_type ) {
        'page' => home_url( $language . '/' . $post->post_name . '/' ),
        'post' => home_url( $language . '/blog/' . $date . $author . $category . $post->post_name . '/' ),
        'product' => home_url( $language . '/product/' . $post->post_name . '/' ),
        'novel', 'tome' => home_url( $language . '/' . $post->post_type . 's/' . $post->post_name . '/' ),
        default => home_url( '/?p=' . $post->ID ),
    };
}

/** 網址的語言前綴（Polylang 的測試）：英文是 /en；中文是預設語言，網站設定它也使用前綴時才是 /zh。 */
function language_prefix( string $language ): string {
    return [ 'en' => '/en', 'zh' => $GLOBALS['pll_default_prefix'] ?? '' ][ $language ] ?? '';
}

function get_post_type_archive_link( string $type ): string|false {
    return match ( $type ) {
        'product' => home_url( '/shop/' ),
        'post' => home_url( '/blog/' ),
        'novel' => $GLOBALS['novel_archive'] ?? false,
        default => false,
    };
}

function wp_timezone(): DateTimeZone {
    return new DateTimeZone( $GLOBALS['timezone'] ?? 'Asia/Taipei' );
}

function get_option( string $name, $default = false ) {
    return $GLOBALS['options'][ $name ] ?? $default;
}

function get_author_posts_url( int $author ): string {
    return home_url( '/author/' . $author . '/' );
}

function get_year_link( int $year ): string {
    return home_url( '/' . $year . '/' );
}

function get_month_link( int $year, int $month ): string {
    return home_url( sprintf( '/%d/%02d/', $year, $month ) );
}

function get_day_link( int $year, int $month, int $day ): string {
    return home_url( sprintf( '/%d/%02d/%02d/', $year, $month, $day ) );
}

function home_url( string $path ): string {
    return 'https://store.example.test' . ( $GLOBALS['home_base'] ?? '' ) . $path;
}

/** 與 WordPress 相同：看 $wp_rewrite->use_trailing_slashes，物件還不存在時會出現警告（這裡的錯誤處理器會讓測試失敗）。 */
$GLOBALS['wp_rewrite'] = (object) [ 'use_trailing_slashes' => true ];
function user_trailingslashit( string $url ): ?string {
    if ( ! empty( $GLOBALS['slash_lost'] ) ) {
        return null; // 別的外掛掛在這個篩選器上，忘了回傳。
    }
    $url = rtrim( $url, '/\\' );
    return $GLOBALS['wp_rewrite']->use_trailing_slashes ? $url . '/' : $url;
}

function wp_parse_url( string $url, int $component = -1 ) {
    return parse_url( $url, $component );
}

function wp_generate_uuid4(): string {
    return bin2hex( random_bytes( 16 ) );
}

/** catalog_term_ids：商品所屬的分類項目（預設是分類 9 與標籤 12）。沒有分類法時跟 WordPress 一樣直接回傳空陣列、不查詢。 */
function wp_get_object_terms( array $ids, array $taxonomies ): array {
    if ( ! $ids || ! $taxonomies ) {
        return [];
    }
    $GLOBALS['catalog_term_queries'][] = $ids;
    return array_filter( $GLOBALS['terms'], static fn ( WP_Term $term ): bool => in_array( $term->taxonomy, $taxonomies, true ) && in_array( $term->term_id, $GLOBALS['catalog_term_ids'] ?? [ 9, 12 ], true ) );
}

function get_ancestors( int $termId, string $taxonomy, string $type ): array {
    return match ( $termId ) {
        9 => [ 11 ],
        13 => [ 14 ],
        5 => [ 4 ],
        default => [],
    };
}

function get_term_link( int|WP_Term $term, string $taxonomy = '' ): string {
    $term = $term instanceof WP_Term ? $term : $GLOBALS['terms'][ $term ];
    if ( $term->taxonomy === 'shelf' ) {
        // Custom Post Type Permalinks（term_link 篩選器）：全域 $post 的文章類型是分類註冊的類型之一時放在它底下，否則用第一個類型。
        $types = get_taxonomy( 'shelf' )->object_type;
        $global = $GLOBALS['post'] ?? null;
        $type = $global instanceof WP_Post && in_array( $global->post_type, $types, true ) ? $global->post_type : $types[0];
        return home_url( '/' . $type . 's/shelf/' . $term->term_id . '/' );
    }
    return home_url( '/' . $term->taxonomy . '/' . $term->term_id . '/' );
}

/** 暫時掛上的篩選器（YS CACHE 計算前後文章時）：依優先序執行，接著才是測試指定的 filter_overrides。 */
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): bool {
    $GLOBALS['filters'][ $hook ][ $priority ][] = [ $callback, $accepted ];
    return true;
}

function remove_filter( string $hook, callable $callback, int $priority = 10 ): bool {
    foreach ( $GLOBALS['filters'][ $hook ][ $priority ] ?? [] as $index => [ $registered ] ) {
        if ( $registered === $callback ) {
            unset( $GLOBALS['filters'][ $hook ][ $priority ][ $index ] );
            if ( $GLOBALS['filters'][ $hook ][ $priority ] === [] ) {
                unset( $GLOBALS['filters'][ $hook ][ $priority ] );
            }
            if ( $GLOBALS['filters'][ $hook ] === [] ) {
                unset( $GLOBALS['filters'][ $hook ] );
            }
            return true;
        }
    }
    return false;
}

/** 是否有篩選器（plugin.php:287-294）：暫時掛上的或測試指定的 filter_overrides。 */
function has_filter( string $hook ): bool {
    return ! empty( $GLOBALS['filters'][ $hook ] ) || isset( $GLOBALS['filter_overrides'][ $hook ] );
}

function apply_filters( string $hook, $value, ...$args ) {
    $filters = $GLOBALS['filters'][ $hook ] ?? [];
    ksort( $filters );
    foreach ( $filters as $callbacks ) {
        foreach ( $callbacks as [ $callback, $accepted ] ) {
            $value = $callback( ...array_slice( [ $value, ...$args ], 0, $accepted ) );
        }
    }
    return isset( $GLOBALS['filter_overrides'][ $hook ] ) ? $GLOBALS['filter_overrides'][ $hook ]( $value, ...$args ) : $value;
}

/**
 * get_adjacent_post() 替身（link-template.php:1829-2042 的行為）：參考文章是全域 $post（1832）；候選是 adjacent_pool 列出、目前在 posts
 * 裡的文章（預設沒有）。同分類時以 get_object_terms 篩選器取得參考文章的詞彙（核心在 wp_get_object_terms() 裡套用，taxonomy.php:2378），
 * 文章類型不屬於分類法時回傳 ''（1886-1888）。狀態條件依 logged_in（1911-1938）；pll_adjacent 時模擬 Polylang 依目前語言加的條件
 * （filters.php:230-231）。WHERE 經過 get_{previous|next}_post_where 篩選器之後，以最後的 AND p.post_status = 'publish' 判斷是否只取
 * 已發佈、以 pll_tr 條件判斷語言；依（日期、ID）比較（6.9 起的排序，2012）。排除的詞彙經過 get_{previous|next}_post_excluded_terms
 * （1879）：同分類時從參考文章的詞彙移除（1895-1899），候選有任一排除的詞彙就不算（1906-1908，不限分類時也套用）。每次呼叫記在
 * adjacent_calls：[ 參考文章 ID, 'previous'|'next', 分類法或 null, 篩選後的詞彙 ID ]。adjacent_fails 是會丟出例外的參考文章 ID；
 * adjacent_attempts 記下每次呼叫的參考文章 ID，包括丟出例外的。
 */
function get_adjacent_post( bool $in_same_term = false, $excluded_terms = '', bool $previous = true, string $taxonomy = 'category' ) {
    $post = $GLOBALS['post'] ?? null;
    if ( ! $post instanceof WP_Post ) {
        return null;
    }
    $GLOBALS['adjacent_attempts'][] = $post->ID;
    if ( ( $GLOBALS['adjacent_fails'] ?? 0 ) === $post->ID ) {
        throw new RuntimeException( 'Adjacent post lookup failure' );
    }
    $adjacent = $previous ? 'previous' : 'next';
    $excluded = array_map( 'intval', (array) ( apply_filters( "get_{$adjacent}_post_excluded_terms", $excluded_terms ) ?: [] ) );
    $terms = [];
    if ( $in_same_term ) {
        if ( ! in_array( $post->post_type, get_taxonomy( $taxonomy )->object_type, true ) ) {
            $GLOBALS['adjacent_calls'][] = [ $post->ID, $adjacent, $taxonomy, [] ];
            return '';
        }
        $own = array_values( array_filter( $GLOBALS['object_terms'][ $post->ID ] ?? [],
            static fn ( int $id ): bool => ( $GLOBALS['terms'][ $id ] ?? null )?->taxonomy === $taxonomy ) );
        $terms = array_map( 'intval', (array) apply_filters( 'get_object_terms', $own, [ $post->ID ], [ $taxonomy ], [ 'fields' => 'ids' ] ) );
        $terms = array_values( array_diff( $terms, $excluded ) );
    }
    $GLOBALS['adjacent_calls'][] = [ $post->ID, $adjacent, $in_same_term ? $taxonomy : null, $terms ];
    if ( $in_same_term && ! $terms ) {
        return '';
    }
    $operator = $previous ? '<' : '>';
    $where = "WHERE (p.post_date $operator '{$post->post_date}' OR (p.post_date = '{$post->post_date}' AND p.ID $operator {$post->ID})) AND p.post_type = '{$post->post_type}'";
    $where .= empty( $GLOBALS['logged_in'] ) ? " AND p.post_status = 'publish'" : " AND ( p.post_status = 'publish' OR p.post_status = 'private' )";
    $language = ! empty( $GLOBALS['pll_adjacent'] ) && function_exists( 'PLL' ) ? ( PLL()->curlang ?? null ) : null;
    if ( is_object( $language ) ) {
        $where .= " AND pll_tr.term_taxonomy_id = '" . $language->slug . "'";
    }
    $where = (string) apply_filters( "get_{$adjacent}_post_where", $where, $in_same_term, $excluded_terms, $taxonomy, $post );
    $statuses = preg_match( '/ AND p\.post_status = \'publish\'\z/', $where ) === 1 || ! str_contains( $where, "p.post_status = 'private'" )
        ? [ 'publish' ] : [ 'publish', 'private' ];
    $slug = preg_match( '/pll_tr\.term_taxonomy_id = \'(\w+)\'/', $where, $match ) === 1 ? $match[1] : null;
    $best = null;
    foreach ( $GLOBALS['adjacent_pool'] ?? [] as $id ) {
        $candidate = $GLOBALS['posts'][ $id ] ?? null;
        if ( ! $candidate instanceof WP_Post || $candidate->post_type !== $post->post_type || ! in_array( $candidate->post_status, $statuses, true )
            || ( $in_same_term && ! array_intersect( $terms, $GLOBALS['object_terms'][ $id ] ?? [] ) )
            || array_intersect( $excluded, $GLOBALS['object_terms'][ $id ] ?? [] )
            || ( $slug !== null && ( $GLOBALS['pll_posts'][ $id ] ?? null ) !== $slug ) ) {
            continue;
        }
        $order = [ $candidate->post_date, $candidate->ID ] <=> [ $post->post_date, $post->ID ];
        $closer = $best === null || ( $previous
            ? [ $candidate->post_date, $candidate->ID ] > [ $best->post_date, $best->ID ]
            : [ $candidate->post_date, $candidate->ID ] < [ $best->post_date, $best->ID ] );
        if ( ( $previous ? $order < 0 : $order > 0 ) && $closer ) {
            $best = $candidate;
        }
    }
    return $best ?? '';
}

function current_user_can( string $capability ): bool {
    return ( $capability === 'manage_woocommerce' && $GLOBALS['can_manage'] ) || ( $capability === 'manage_options' && ! empty( $GLOBALS['can_translate'] ) )
        || ( $capability === 'edit_posts' && ! empty( $GLOBALS['can_edit'] ) );
}

function wp_unslash( $value ) {
    return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
}

/** 測試替身：nonce 的值是「nonce-動作名稱」。 */
function wp_verify_nonce( $nonce, $action ) {
    return is_string( $nonce ) && $nonce === 'nonce-' . $action ? 1 : false;
}

function assert_count( int $expected, string $context ): void {
    if ( $expected !== $GLOBALS['purges'] ) {
        throw new RuntimeException( $context . ': expected ' . $expected . ' site-wide purge, got ' . $GLOBALS['purges'] );
    }
}

function request( bool $scoped = true ): void {
    $GLOBALS['actions'] = $GLOBALS['action_stack'] = $GLOBALS['wp_current_filter'] = [];
    unset( $GLOBALS['filters']['rest_request_after_callbacks'] );
    $GLOBALS['purges'] = 0;
    $GLOBALS['purge_reason'] = null;
    $GLOBALS['scoped_purges'] = $GLOBALS['scoped_content'] = $GLOBALS['catalog_term_queries'] = $GLOBALS['queries'] = [];
    $GLOBALS['filter_overrides'] = [];
    $GLOBALS['adjacent_calls'] = $GLOBALS['adjacent_attempts'] = $GLOBALS['tagged'] = [];
    $GLOBALS['logged_in'] = false;
    $GLOBALS['can_manage'] = false;
    $GLOBALS['can_translate'] = false;
    $GLOBALS['can_edit'] = false;
    unset( $GLOBALS['scoped_result'], $GLOBALS['tagged_result'] );
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    // 逐頁清除的回呼：回傳 scoped_result（預設 null，等於舊版沒有回傳值的回呼；false 表示沒有逐頁清除）。
    // 快取標籤的回呼：記下標籤，鍵是當時已經送出幾批網址；tags_fail 時丟出例外，tagged_result 是 true 時大多數頁面都印著它。
    $GLOBALS['invalidation'] = new YSCacheInvalidation( static function ( string $reason = '' ): void {
        ++$GLOBALS['purges'];
        $GLOBALS['purge_reason'] = $reason;
    }, $scoped ? static function ( array $urls, bool $content ): ?bool {
        $GLOBALS['scoped_purges'][] = $urls;
        $GLOBALS['scoped_content'][] = $content;
        $GLOBALS['clock'] = ( $GLOBALS['clock'] ?? 0 ) + ( $GLOBALS['slow_purge'] ?? 0 );
        return $GLOBALS['scoped_result'] ?? null;
    } : null, static function ( array $tags ): ?bool {
        $GLOBALS['tagged'][ count( $GLOBALS['scoped_purges'] ) ] = $tags;
        if ( ! empty( $GLOBALS['tags_fail'] ) ) {
            throw new RuntimeException( 'Tag failure' );
        }
        return $GLOBALS['tagged_result'] ?? null;
    }, $GLOBALS['always_purge'] ?? null, $GLOBALS['own_address'] ?? null );
    $GLOBALS['invalidation']->register();
}

function expect_global( string $hook, ...$args ): void {
    request();
    fire( $hook, ...$args );
    assert_count( 0, $hook . ' before shutdown' );
    fire( 'shutdown' );
    assert_count( 1, $hook . ' after shutdown' );
    assert_scoped( [], $hook );
    if ( $GLOBALS['tagged'] !== [] ) {
        throw new RuntimeException( $hook . ': no cache tags when the whole site is purged' );
    }
}

/** 清除全站的原因（YSCacheClears 記下的）。 */
function assert_why( string $expected ): void {
    if ( $expected !== $GLOBALS['purge_reason'] ) {
        throw new RuntimeException( 'Expected the reason "' . $expected . '", got ' . var_export( $GLOBALS['purge_reason'], true ) );
    }
}

function assert_scoped( array $expected, string $label ): void {
    if ( $expected !== $GLOBALS['scoped_purges'] ) {
        throw new RuntimeException( $label . ': unexpected targeted URLs ' . json_encode( $GLOBALS['scoped_purges'], JSON_UNESCAPED_SLASHES ) );
    }
}

function assert_content( array $expected, string $label ): void {
    if ( $expected !== $GLOBALS['scoped_content'] ) {
        throw new RuntimeException( $label . ': unexpected content flag ' . json_encode( $GLOBALS['scoped_content'] ) );
    }
}

function expect_scoped( array $urls, string $hook, ...$args ): void {
    request();
    fire( $hook, ...$args );
    assert_scoped( [], $hook . ' before shutdown' );
    fire( 'shutdown' );
    assert_count( 0, $hook . ' never purges the whole site' );
    assert_scoped( [ $urls ], $hook . ' after shutdown' );
    assert_content( [ true ], $hook . ' is a content change' );
}

/** 只有庫存變更：回呼的第二個參數為 false，只能整站清除的層可以略過。 */
function expect_stock_scoped( array $urls, string $hook, ...$args ): void {
    request();
    fire( $hook, ...$args );
    fire( 'shutdown' );
    assert_count( 0, $hook . ' never purges the whole site' );
    assert_scoped( [ $urls ], $hook . ' after shutdown' );
    assert_content( [ false ], $hook . ' is a stock-only change' );
}

function expect_nothing( string $hook, ...$args ): void {
    request();
    fire( $hook, ...$args );
    fire( 'shutdown' );
    assert_count( 0, $hook . ' does not purge the site' );
    assert_scoped( [], $hook . ' does not purge pages' );
}

/** 上一篇／下一篇的查詢次數（get_adjacent_post() 替身的紀錄）。 */
function assert_lookups( int $expected, string $label ): void {
    if ( count( $GLOBALS['adjacent_calls'] ?? [] ) !== $expected ) {
        throw new RuntimeException( $label . ': expected ' . $expected . ' adjacent lookups, got ' . json_encode( $GLOBALS['adjacent_calls'] ?? [] ) );
    }
}

/** 計算前後文章之後：暫時掛上的篩選器都已移除，也沒有留下全域 $post。 */
/** 暫時掛上的篩選器（register() 一直掛著的不算）。 */
function temporary_filters(): array {
    return array_diff_key( $GLOBALS['filters'] ?? [], [ 'rest_request_after_callbacks' => true, 'query' => true, 'pre_update_option_pa_save_settings' => true ] );
}

function assert_clean( string $label ): void {
    if ( temporary_filters() !== [] || array_key_exists( 'post', $GLOBALS ) ) {
        throw new RuntimeException( $label . ': leaves filters or a global post behind' );
    }
}

function urls( string ...$paths ): array {
    return array_map( 'home_url', $paths );
}

require dirname( __DIR__ ) . '/src/YSCacheClears.php';
require dirname( __DIR__ ) . '/src/YSCacheInvalidation.php';
require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
require dirname( __DIR__ ) . '/src/Database/YSCacheSettingsRepo.php';
require dirname( __DIR__ ) . '/src/YSCacheTags.php';

$page = new WP_Post( 10, 'page', 'publish', 0, 'about' );
$draft = new WP_Post( 10, 'page', 'draft', 0, 'about' );
$renamed = new WP_Post( 10, 'page', 'publish', 0, 'about-us' );
$scheduled = new WP_Post( 11, 'post', 'publish', 0, 'hello', 3, '2026-11-25 10:00:00' );
$news = new WP_Post( 12, 'post', 'publish', 0, 'news', 3, '2026-11-20 08:00:00' );
$revision = new WP_Post( 15, 'revision', 'inherit' );
$private = new WP_Post( 16, 'post', 'private' );
$order = new WP_Post( 17, 'shop_order', 'publish' );
$media = new WP_Post( 18, 'attachment', 'inherit' );
$template = new WP_Post( 19, 'wp_template', 'publish' );
$productImage = new WP_Post( 20, 'attachment', 'inherit', 21 );
$product = new WP_Post( 21, 'product', 'publish', 0, 'linen-shirt' );
$variation = new WP_Post( 22, 'product_variation', 'publish', 21 );
$privateVariation = new WP_Post( 23, 'product_variation', 'private', 21 );
$productDraft = new WP_Post( 24, 'product', 'draft', 0, 'coming-soon' );
$header = new WP_Post( 25, 'elementor_library', 'publish', 0, 'header' );
$layout = new WP_Post( 26, 'my_layout', 'publish', 0, 'promo' );
$blog = new WP_Post( 30, 'page', 'publish', 0, 'blog' );
$menuItem = new WP_Post( 40, 'nav_menu_item', 'publish' );
$retitled = new WP_Post( 10, 'page', 'publish', 0, 'about', post_title: 'About us' );
$trashedPage = new WP_Post( 10, 'page', 'trash', 0, 'about__trashed' );
$fixturePosts = [ 10 => $page, 11 => $scheduled, 12 => $news, 16 => $private, 17 => $order, 18 => $media, 20 => $productImage, 21 => $product,
    22 => $variation, 23 => $privateVariation, 24 => $productDraft, 25 => $header, 26 => $layout, 30 => $blog, 40 => $menuItem ];
$GLOBALS['posts'] = $fixturePosts;
$fixtureOptions = [ 'page_for_posts' => 30 ];
$GLOBALS['options'] = $fixtureOptions;
// 選單項目（menu）、子頁面（children）與圖片引用（thumbnails、galleries、term_thumbnails）；預設都沒有。
$GLOBALS['db'] = [];
$GLOBALS['wpdb'] = new FixtureDb();
$productUrl = home_url( '/product/linen-shirt/' );
$GLOBALS['comments'] = [
    1 => new WP_Comment( 10, '1' ),
    2 => new WP_Comment( 10, '0' ),
    3 => new WP_Comment( 16, '1' ),
    4 => new WP_Comment( 20, '1' ),
];
$GLOBALS['terms'] = [
    2  => new WP_Term( 'category', 2 ),
    4  => new WP_Term( 'category', 4 ),
    5  => new WP_Term( 'category', 5 ),
    6  => new WP_Term( 'post_tag', 6 ),
    9  => new WP_Term( 'product_cat', 9 ),
    11 => new WP_Term( 'product_cat', 11 ),
    12 => new WP_Term( 'product_tag', 12 ),
];
$GLOBALS['object_terms'] = [ 12 => [ 5, 6 ], 21 => [ 9, 12 ] ];
$availabilityUrls = [
    $productUrl, home_url( '/' ), home_url( '/shop/' ),
    home_url( '/product_cat/9/' ), home_url( '/product_cat/11/' ), home_url( '/product_tag/12/' ),
];
$productUrls = $availabilityUrls;
$pageUrls = urls( '/about/', '/' );
$newsUrls = urls( '/blog/news/', '/', '/blog/', '/author/3/', '/2026/', '/2026/11/', '/2026/11/20/', '/category/5/', '/category/4/', '/post_tag/6/' );
// 把 news 移到回收桶：pre_post_update 時網址已改成 news__trashed（記下它與所屬分類），原本的網址由 wp_after_insert_post 的變更前文章補上，
// 回收桶的固定網址是 ?p=。
$trashedNewsUrls = [ home_url( '/blog/news__trashed/' ), ...array_slice( $newsUrls, 1 ), home_url( '/blog/news/' ), home_url( '/?p=12' ) ];

// 版面共用內容、分類 term、外觀設定、外掛與折扣規則：清除全站。
expect_global( 'wp_after_insert_post', $template->ID, $template, true, $template );
expect_global( 'wp_after_insert_post', $header->ID, $header, true, $header );
expect_global( 'deleted_post', $menuItem->ID, $menuItem );
expect_global( 'edited_term', 1, 2, 'category' );
expect_global( 'created_term', 7, 7, 'product_cat' );
// 原因：掛鉤，加上改的是哪個選項、哪一篇、哪個分類。
foreach ( [
    'wp_after_insert_post wp_template 19' => [ $template->ID, $template, true, $template ],
    'deleted_post nav_menu_item 40' => [ $menuItem->ID, $menuItem ],
    'added_post_meta elementor_library 25' => [ 1, 25, '_elementor_conditions', [ 'include/general' ] ],
    'deleted_post_meta _thumbnail_id 20' => [ [ 81, 82 ], 0, '_thumbnail_id', 20 ],
    'created_term product_cat 7' => [ 7, 7, 'product_cat' ],
    'edited_term category 1' => [ 1, 2, 'category' ],
    'edited_term pa_color 71' => [ 71, 71, 'pa_color' ],
    'pre_delete_term category 2' => [ 2, 'category' ],
    'updated_term_meta product_cat 9' => [ 3, 9, 'order' ],
    'added_term_meta _pll_strings_translations' => [ 3, 9, '_pll_strings_translations' ],
    'updated_option show_on_front' => [ 'show_on_front', 'posts', 'page' ],
    'deleted_option theme_mods_blocksy' => [ 'theme_mods_blocksy' ],
    'update_option_trp_taxonomy_slug_translation' => [ [ 'before' ], false, 'trp_taxonomy_slug_translation' ],
    'ys_ec_product_saved 21' => [ 21, [ 'price' => 34 ], true ],
    // 匯入檔改了規格的價格、庫存或啟用：YS CART 補發一次商品存檔，沒有列出欄位。
    'ys_ec_product_saved 22' => [ 22, [], true ],
    'ys_ec_product_saved 23' => [ 23, [ 'updated_at' => '2026-12-24 11:45:14' ], true ],
    'ys_ec_product_saved 24' => [ 24, [ 'stock_qty' => 2 ], false ],
    'woocommerce_system_status_tool_executed delete_taxes' => [ [ 'id' => 'delete_taxes', 'success' => true ] ],
    'wp_update_nav_menu_item' => [ 1, 2, [] ],
] as $why => $arguments ) {
    expect_global( strtok( $why, ' ' ), ...$arguments );
    assert_why( $why );
}
expect_global( 'delete_term', 12, 12, 'product_tag' );
expect_global( 'added_option', 'widget_block', [] );
expect_global( 'updated_option', 'show_on_front', 'posts', 'page' );
// 網站標誌（區塊佈景主題的網站編輯器只存 site_logo）與「設定 › 討論」裡改變留言區的設定：每一頁的頁首或留言區都換了，清除全站。
foreach ( [
    'site_logo', 'show_avatars', 'avatar_default', 'avatar_rating', 'comment_registration', 'require_name_email', 'thread_comments',
    'thread_comments_depth', 'page_comments', 'comments_per_page', 'default_comments_page', 'comment_order', 'show_comments_cookies_opt_in',
    'close_comments_for_old_posts', 'close_comments_days_old',
] as $option ) {
    expect_global( 'updated_option', $option, '0', '1' );
}
expect_global( 'added_option', 'site_logo', 136 );
expect_global( 'deleted_option', 'site_logo' );
// 只影響審核、通知與新文章預設值的討論設定不改變已發佈的頁面。
foreach ( [
    'comment_moderation', 'comment_max_links', 'moderation_keys', 'disallowed_keys', 'comments_notify', 'moderation_notify',
    'default_comment_status', 'default_ping_status', 'comment_previously_approved',
] as $option ) {
    expect_nothing( 'updated_option', $option, '0', '1' );
}
// 設定頁不改值按儲存：核心以嚴格比較判斷（null 對 ''、整數對字串），值沒變也觸發 updated_option。資料庫存的都是字串：
// 兩邊都是純量（或 null）而且轉成字串相同時不算改變。陣列照舊由核心比較，有觸發就清除。
foreach ( [ [ '5', 5 ], [ '', null ], [ null, '' ], [ '1', true ], [ '', false ] ] as [ $old, $new ] ) {
    expect_nothing( 'updated_option', 'comments_per_page', $old, $new );
    expect_nothing( 'updated_option', 'posts_per_page', $old, $new );
}
expect_global( 'updated_option', 'comments_per_page', '5', 10 );
// 「設定 › 討論」的核取方塊：WordPress 只看真假值。從沒儲存過討論設定的網站存著安裝時的 '0'，第一次儲存時沒勾的欄位
// 以 null 存成空值，留言區沒有變，不清除；真正勾選或取消照常清除全站。文字選項照舊以字串比較（標語 '0' 與空白不同）。
foreach ( [ 'show_avatars', 'comment_registration', 'require_name_email', 'thread_comments', 'page_comments', 'show_comments_cookies_opt_in', 'close_comments_for_old_posts' ] as $option ) {
    foreach ( [ [ '0', null ], [ '0', '' ], [ null, '0' ], [ '1', true ] ] as [ $old, $new ] ) {
        expect_nothing( 'updated_option', $option, $old, $new );
    }
    foreach ( [ [ '1', null ], [ '', '1' ], [ '0', '1' ] ] as [ $old, $new ] ) {
        expect_global( 'updated_option', $option, $old, $new );
    }
}
foreach ( [ [ '0', '' ], [ '0', null ] ] as [ $old, $new ] ) {
    expect_global( 'updated_option', 'blogdescription', $old, $new );
    expect_global( 'updated_option', 'comments_per_page', $old, $new );
}
expect_global( 'updated_option', 'show_on_front', [ 'page' ], 'page' );
expect_global( 'updated_option', 'show_on_front', 'page', [ 'page' ] );
expect_global( 'updated_option', 'site_logo' );
// Rank Math 的「標題與 Meta」與「一般設定」（標題分隔符號與範本、robots 預設值、移除商品基底）：每一頁的標題、robots 或商品網址
// 都換了，清除全站。設定精靈與匯入工具第一次寫入時也一樣。網站地圖的設定不影響頁面。
$rankMathOld = [ 'title_separator' => '-', 'wc_remove_product_base' => 'off' ];
$rankMathNew = [ 'title_separator' => '|', 'wc_remove_product_base' => 'on' ];
foreach ( [ 'rank-math-options-titles', 'rank-math-options-general' ] as $option ) {
    expect_global( 'updated_option', $option, $rankMathOld, $rankMathNew );
    expect_global( 'added_option', $option, $rankMathNew );
}
expect_nothing( 'updated_option', 'rank-math-options-sitemap', $rankMathOld, $rankMathNew );
// 表單的欄位與設定印在每個放了這張表單的頁面裡；頁首、頁尾、浮動按鈕、彈窗、共用區塊、投影片與表格也一樣。它們是文章，有些不公開、有些有自己的
// 網址，都清除全站。計數之類的 meta 隨瀏覽或送出寫入，不清除；訪客送出的內容（MetForm 的 metform-entry）是另一種文章。
foreach ( [
    'wpcf7_contact_form', 'wpforms', 'jet-form-builder', 'kadence_form', 'mc4wp-form', 'metform-form', 'everest_form', 'sureforms_form',
    'forminator_forms', 'forminator_polls', 'forminator_quizzes',
    'elementor_library', 'e-floating-buttons', 'elementor_component', 'elementor-hf', 'elementskit_template', 'elementskit_content', 'wpr_templates',
    'wpr_mega_menu', 'ha_library', 'jet-theme-core', 'jet-engine', 'jet-popup', 'bricks_template', 'et_pb_layout', 'et_template', 'et_header_layout',
    'et_body_layout', 'et_footer_layout', 'fl-builder-template', 'fl-theme-layout', 'ct_content_block', 'gp_elements', 'kadence_element', 'kadence_header',
    'kadence_navigation', 'kadence_lottie', 'kadence_vector', 'astra-advanced-hook', 'oceanwp_library', 'blocks', 'cms_block',
    'popup', 'popup_theme', 'spectra-popup', 'ml-slider', 'ml-slide', 'tablepress_table',
    'fusion_tb_layout', 'fusion_tb_section', 'fusion_element', 'fusion_form', 'fusion_icons', 'awb_off_canvas', 'slide', 'themefusion_elastic',
    'ct_product_tab', 'ct_size_guide', 'bricks_fonts', 'woodmart_layout', 'woodmart_slide', 'woodmart_sidebar', 'wd_popup', 'wd_floating_block',
    'wd_custom_label', 'wd_product_tabs', 'woodmart_size_guide', 'woodmart_woo_lv', 'woodmart_woo_fbt', 'wd_woo_discounts', 'wd_woo_est_del',
    'jet-woo-builder', 'jet-page-template', 'ae_global_templates', 'ae_preset_query', 'ae_preset_rule', 'bdt-template-builder', 'bdt-custom-template',
    'ep_megamenu_content', 'tpt-global-rule', 'rank_math_schema',
] as $type ) {
    $form = new WP_Post( 27, $type, 'publish', 0, 'contact' );
    $draftForm = new WP_Post( 27, $type, 'draft', 0, 'contact' );
    $GLOBALS['posts'][27] = $form;
    expect_global( 'wp_after_insert_post', 27, $form, true, $form );
    expect_global( 'wp_after_insert_post', 27, $draftForm, true, $form );
    expect_nothing( 'wp_after_insert_post', 27, $draftForm, true, $draftForm );
    expect_nothing( 'updated_post_meta', 1, 27, 'wpforms_entries_count', 12 );
}
// slide 是 Avada 的投影片，也是很常見的名稱：別的佈景或外掛用它做有自己網址的內容時，和一般文章一樣。
$GLOBALS['viewable_types'] = [ 'slide' ];
$GLOBALS['posts'][27] = new WP_Post( 27, 'slide', 'publish', 0, 'opening' );
fire( 'wp_after_insert_post', 27, $GLOBALS['posts'][27], true, $GLOBALS['posts'][27] );
fire( 'shutdown' );
assert_count( 0, 'a slide with an address of its own' );
assert_scoped( [ [ 'https://store.example.test/?p=27', 'https://store.example.test/' ] ], 'a slide with an address of its own' );
$GLOBALS['viewable_types'] = [];
$GLOBALS['posts'][27] = new WP_Post( 27, 'metform-entry', 'publish', 0, 'entry-27' );
expect_nothing( 'wp_after_insert_post', 27, $GLOBALS['posts'][27], false, null );
expect_nothing( 'wp_after_insert_post', 27, $GLOBALS['posts'][27], true, $GLOBALS['posts'][27] );
// 只寫 meta、不儲存文章的設定：範本與浮動按鈕顯示在哪裡（Elementor 的「設為全站」、Happy Addons），MetaSlider 的投影片設定與佈景。
// 訪客點浮動按鈕時寫入的計數不清除。
foreach ( [
    [ 'e-floating-buttons', '_elementor_conditions' ], [ 'elementor_library', '_elementor_conditions' ], [ 'ha_library', '_ha_display_cond' ],
    [ 'ml-slider', 'ml-slider_settings' ], [ 'ml-slider', 'metaslider_slideshow_theme' ],
    // Bricks 只改範本的條件或類型，Greenshift 在共用區塊存完之後才另外送出它的 CSS。
    [ 'bricks_template', '_bricks_template_settings' ], [ 'bricks_template', '_bricks_template_type' ], [ 'wp_block', '_gspb_post_css' ],
    // Element Pack 的範本顯示在哪裡、JetThemeCore 的頁面範本用哪個頁首與頁尾、Tier Pricing Table 在清單上停用一條價格規則。
    [ 'bdt-template-builder', '_bdthemes_builder_template_conditions' ], [ 'jet-page-template', '_layout' ], [ 'tpt-global-rule', '_tpt_is_suspended' ],
] as [ $type, $key ] ) {
    $GLOBALS['posts'][27] = new WP_Post( 27, $type, 'publish', 0, 'call-us' );
    expect_global( 'added_post_meta', 1, 27, $key, [ 'include/general' ] );
    expect_global( 'updated_post_meta', 1, 27, $key, [ 'include/singular' ] );
    expect_global( 'deleted_post_meta', [ 1 ], 27, $key, [ 'include/general' ] );
    expect_nothing( 'updated_post_meta', 1, 27, '_elementor_click_tracking', [ 'clicks' => 3 ] );
    $GLOBALS['posts'][27]->post_status = 'draft';
    expect_nothing( 'updated_post_meta', 1, 27, $key, [ 'include/general' ] );
}
// Royal Elementor Addons 的範本顯示在哪裡存在選項。
foreach ( [ 'header', 'footer', 'archive', 'single', 'product_archive', 'product_single', 'popup' ] as $place ) {
    expect_global( 'added_option', 'wpr_' . $place . '_conditions', '{"user-header-1":["global"]}' );
    expect_global( 'updated_option', 'wpr_' . $place . '_conditions', '{"user-header-1":["global"]}', '[]' );
}
// _layout 是很常見的名稱：其他內容的不算。
$GLOBALS['posts'][27] = new WP_Post( 27, 'elementor_library', 'publish', 0, 'call-us' );
expect_nothing( 'updated_post_meta', 1, 27, '_layout', 'wide' );
unset( $GLOBALS['posts'][27] );
// Avada：整個佈景的設定，以及全站共用的版面用哪些頁首、頁尾與範本。前台產生 CSS 檔時記下的進度不清除。
foreach ( [ 'fusion_options', 'fusion_tb_layout_default' ] as $option ) {
    expect_global( 'updated_option', $option, [ 'primary_color' => '#111' ], [ 'primary_color' => '#222' ] );
}
foreach ( [ 'fusion_dynamic_css_posts', 'fusion_dynamic_css_ids', 'fusion_dynamic_css_time', 'fusion_options-transients', 'fusion_supported_plugins_active' ] as $option ) {
    expect_nothing( 'updated_option', $option, [], [ 27 => true ] );
}
// Fluent Forms 的表單在自己的資料表：編輯器與舊的設定頁以 AJAX 儲存，各有掛鉤；停用、改名、自訂 CSS 與對話式版面走它的 REST API。
foreach ( [ 'fluentform/before_updating_form', 'fluentform/after_save_form_settings', 'fluentform/after_form_delete' ] as $hook ) {
    expect_global( $hook, 3, [] );
}
$formRequest = static function ( string $method, string $route, $response = null ): void {
    request();
    $answer = $response ?? new WP_REST_Response( [ 'message' => 'ok' ] );
    $request = new WP_REST_Request( $method, $route );
    $result = apply_filters( 'rest_request_after_callbacks', $answer, [], $request );
    if ( $result !== $answer ) {
        throw new RuntimeException( 'The response of ' . $method . ' ' . $route . ' was changed' );
    }
    fire( 'shutdown' );
};
foreach ( [ [ 'POST', 'forms/3' ], [ 'PUT', 'forms/3' ], [ 'PATCH', 'forms/3' ], [ 'DELETE', 'forms/3' ], [ 'POST', 'forms/3/convert' ], [ 'POST', 'settings/3' ], [ 'DELETE', 'settings/3' ],
    [ 'POST', 'settings/3/general' ], [ 'POST', 'settings/3/customizer' ], [ 'POST', 'settings/3/store-conversational-design' ],
    [ 'POST', 'settings/3/save-preset' ] ] as [ $method, $route ] ) {
    $formRequest( $method, '/fluentform/v1/' . $route );
    assert_count( 1, 'Clear the site after ' . $method . ' ' . $route );
    assert_why( '/fluentform/v1/' . $route );
    assert_scoped( [], 'Clear the site after ' . $method . ' ' . $route );
}
foreach ( [ [ 'GET', '/fluentform/v1/forms/3' ], [ 'HEAD', '/fluentform/v1/forms/3' ], [ 'GET', '/fluentform/v1/settings/3/general' ], [ 'POST', '/fluentform/v1/forms' ],
    [ 'POST', '/fluentform/v1/forms/3/duplicate' ], [ 'POST', '/fluentform/v1/forms/3/clearHistory' ], [ 'POST', '/fluentform/v1/settings/3/entry-columns' ],
    [ 'POST', '/fluentform/v1/form-submit' ], [ 'POST', '/fluentform/v1/submissions/8/status' ], [ 'DELETE', '/fluentform/v1/submissions/8' ],
    [ 'POST', '/wp/v2/forms/3' ] ] as [ $method, $route ] ) {
    $formRequest( $method, $route );
    assert_count( 0, 'Keep the site after ' . $method . ' ' . $route );
}
foreach ( [ new WP_Error(), new WP_REST_Response( [], 400 ), new WP_REST_Response( [ 'message' => 'no' ], 422 ), new WP_REST_Response( [], 403 ) ] as $refused ) {
    $formRequest( 'POST', '/fluentform/v1/forms/3', $refused );
    assert_count( 0, 'Keep the site after a refused form change' );
}
// 表單外掛的共用設定：防垃圾欄位、驗證碼與樣式。開啟 Fluent Forms 的誘捕欄位後，舊頁面沒有那個欄位，送出會被拒絕。
foreach ( [ '_fluentform_global_form_settings', '_fluentform_reCaptcha_details', '_fluentform_hCaptcha_details', '_fluentform_turnstile_details',
    'wpforms_settings', 'jet_form_builder_settings__options-tab', 'jet_form_builder_settings__captcha-tab', 'wpcf7' ] as $option ) {
    expect_global( 'updated_option', $option, [ 'misc' => [ 'honeypotStatus' => 'no' ] ], [ 'misc' => [ 'honeypotStatus' => 'yes' ] ] );
}
// 日期與時間的顯示方式、時區、網站語言。
foreach ( [ 'date_format', 'time_format', 'timezone_string', 'gmt_offset', 'WPLANG' ] as $option ) {
    expect_global( 'updated_option', $option, '', 'changed' );
}
foreach ( [ '_fluentform_reCaptcha_keys_status', '_fluentform_email_report_summary', 'wpforms_version', 'wpforms_process_forms_locator_status' ] as $option ) {
    expect_nothing( 'updated_option', $option, 'a', 'b' );
}
// TranslatePress SEO Pack 改了 slug 翻譯：翻譯網址換了，舊網址的副本要清掉。掛鉤名稱是 trp_update_{類型}_slug，
// Other Slugs 的類型是 other-slug（分頁前綴、附件與自訂文章類型前綴都屬於它）。
foreach ( [ 'trp_update_post_slug', 'trp_update_term_slug', 'trp_update_taxonomy_slug', 'trp_update_post-type-base_slug', 'trp_update_other-slug_slug' ] as $slugHook ) {
    expect_global( $slugHook, 'de_DE' );
}
// 舊版 SEO Pack 的基底 slug（分類法、文章類型）：手動儲存由下面的 AJAX 請求判斷。自動翻譯在翻譯後的標籤與商品分類彙整頁每次渲染都觸發
// trp_before_based_slug_save，並存下一筆讀取時又被它自己濾掉的資料：網站讀到的翻譯真的改變才清除。
expect_nothing( 'trp_before_based_slug_save', 'trp_taxonomy_slug_translation', 'taxonomy-slug', [ 'tag' => [] ], [ 'de_DE' => [] ], [] );
foreach ( [ 'trp_taxonomy_slug_translation', 'trp_post_type_base_slug_translation' ] as $option ) {
    $baseSlugs = static fn ( string ...$slugs ): array => array_map( static fn ( string $slug ): array => [ 'translationsArray' => [ 'de_DE' => [ 'translated' => $slug, 'status' => 1 ] ] ], $slugs );
    $GLOBALS['options'][ $option ] = $baseSlugs( tag: 'schlagwort', category: 'kategorie' );
    expect_nothing( 'update_option_' . $option, $baseSlugs( tag: 'schlagwort', category: 'kategorie' ), $baseSlugs( tag: 'schlagwort', category: 'kategorie', schlagwort: 'schlagwort-2' ), $option );
    expect_global( 'update_option_' . $option, $baseSlugs( tag: 'schlagwort' ), $GLOBALS['options'][ $option ], $option );
    expect_global( 'update_option_' . $option, $baseSlugs( tag: 'tags', category: 'kategorie' ), $GLOBALS['options'][ $option ], $option );
    expect_global( 'add_option_' . $option, $option, $GLOBALS['options'][ $option ] );
    // 少給選項的名稱，或名稱不是文字：不知道改了哪一個，不清除全站。
    foreach ( [ [], [ [] ], [ [], null ], [ [], '' ], [ [], [ $option ] ], [ [], new stdClass() ] ] as $given ) {
        expect_nothing( 'update_option_' . $option, $GLOBALS['options'][ $option ], ...$given );
    }
    unset( $GLOBALS['options'][ $option ] );
}
// 清空 slug 翻譯時 SEO Pack 刪掉資料後就略過 trp_update_*_slug，刪除鈕也沒有掛鉤：從它的 AJAX 請求判斷，
// 只在權限與 TranslatePress 自己的 nonce 都通過時清除。
$slugRequest = static function ( string $action, string $nonce, bool $translator = true, string $method = 'POST' ): void {
    request();
    $_SERVER['REQUEST_METHOD'] = $method;
    $_POST = [ 'action' => $action, 'security' => $nonce ];
    $GLOBALS['can_translate'] = $translator;
    fire( 'wp_ajax_' . $action );
    fire( 'shutdown' );
};
// 後三個是 TranslatePress「Load legacy SEO Pack」改載的舊版類型（舊版分類 slug 儲存時只改 term meta）。
foreach ( [ 'term', 'taxonomy', 'post-type-base', 'other-slug', 'term-slug', 'taxonomy-slug', 'post-type-base-slug' ] as $type ) {
    $slugRequest( 'trp_save_translations_' . $type, 'nonce-string_translation_save_strings_' . $type );
    assert_count( 1, 'Saving or clearing a ' . $type . ' slug translation in String Translation' );
}
foreach ( [ 'postslug', 'term', 'taxonomy', 'post-type-base', 'other-slug' ] as $type ) {
    $slugRequest( 'trp_string_translation_delete_' . $type, 'nonce-string_translation_delete_strings' );
    assert_count( 1, 'Deleting a ' . $type . ' slug translation' );
}
// 文章 slug 只有 SEO Pack 編輯器的處理器會儲存（postslug_save_translations）；String Translation 的 postslug 儲存什麼都不改。
$slugRequest( 'trp_save_translations_postslug', 'nonce-postslug_save_translations' );
assert_count( 1, 'Saving a post slug translation from the post editor' );
$slugRequest( 'trp_save_translations_postslug', 'nonce-string_translation_save_strings_postslug' );
assert_count( 0, 'A String Translation nonce saves no post slug, so nothing is cleared' );
foreach ( [
    [ 'trp_save_translations_other-slug', 'nonce-string_translation_save_strings_term', true, 'POST' ],
    [ 'trp_save_translations_other-slug', 'nonce-string_translation_delete_strings', true, 'POST' ],
    [ 'trp_string_translation_delete_term', 'nonce-string_translation_save_strings_term', true, 'POST' ],
    [ 'trp_save_translations_term', 'nonce-postslug_save_translations', true, 'POST' ],
    [ 'trp_save_translations_other-slug', 'forged', true, 'POST' ],
    [ 'trp_save_translations_other-slug', '', true, 'POST' ],
    [ 'trp_save_translations_other-slug', 'nonce-string_translation_save_strings_other-slug', false, 'POST' ],
    [ 'trp_save_translations_other-slug', 'nonce-string_translation_save_strings_other-slug', true, 'GET' ],
] as [ $action, $nonce, $translator, $method ] ) {
    $slugRequest( $action, $nonce, $translator, $method );
    assert_count( 0, 'Ignore a slug translation request without the matching nonce, capability or method ' . json_encode( [ $action, $nonce, $translator, $method ] ) );
}
// TranslatePress 的翻譯權限可以用篩選器改成別的能力；使用者沒有那個能力時不清除。
request();
$GLOBALS['filter_overrides']['trp_translating_capability'] = static fn (): string => 'edit_translations';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [ 'action' => 'trp_save_translations_term', 'security' => 'nonce-string_translation_save_strings_term' ];
$GLOBALS['can_translate'] = true;
fire( 'wp_ajax_trp_save_translations_term' );
fire( 'shutdown' );
assert_count( 0, 'Honor a filtered translating capability' );
expect_global( 'deleted_option', 'theme_mods_blocksy' );
expect_global( 'wp_update_nav_menu_item', 1, 2, [] );
expect_global( 'wp_delete_nav_menu', 1 );
expect_global( 'ys_ec_product_saved', 1, [ 'price' => 34, 'stock_qty' => 2 ], true );
expect_global( 'ys_ec_product_deleted', 1, 'trash' );
expect_global( 'ys_ec_category_saved', 1, [], true );
// 折扣、優惠券、加購活動與會員等級存檔：商品卡片的活動標籤與折扣表印在公開頁面上。
expect_global( 'ys_ec_active_discounts_cache_invalidate' );
// 全域頁籤（運送說明之類）印在每個商品頁上。
expect_global( 'ys_ec_global_tabs_saved' );
expect_global( 'ys_cache_content_changed' );
expect_global( 'advanced_woo_discount_rules_after_save_rule', 3, [] );
expect_global( 'advanced_woo_discount_rules_after_delete_rule', 3 );
expect_global( 'advanced_woo_discount_rules_after_delete_rules' );
expect_global( 'elementor/core/files/clear_cache' );
// Avada 重設自己的快取時刪掉合併出來的 CSS 與 JS，存下的頁面引用的正是那些檔案。打開它的選項頁、以前台編輯器儲存都會重設（舊版是後面那個動作）。
expect_global( 'fusion_cache_reset_after' );
expect_global( 'avada_clear_dynamic_css_cache' );
// Avada 的外掛更新後，第一個請求在載入時就重設，比 YS CACHE 掛上掛鉤早。
$GLOBALS['did_actions'] = [ 'fusion_cache_reset_after' => 1 ];
request();
$GLOBALS['did_actions'] = [];
fire( 'shutdown' );
assert_count( 1, 'Avada deleted the files before YS CACHE was listening' );
assert_why( 'fusion_cache_reset_after' );
// 以 AJAX 動作 fusion_reset_all_caches 重設：後台人員叫的照常當場清除；其他人叫的，全站五分鐘內清過就只排一次清除，
// 排在滿五分鐘的時候，反覆重設也不會讓網站一直沒有快取。沒有清過就當場清：檔案真的被刪掉了。
$reset = static function ( string $action, bool $editor, ?int $clearedAgo ): array {
    request();
    $GLOBALS['can_edit'] = $editor;
    $GLOBALS['did_actions'] = [ 'init' => 1 ];
    $GLOBALS['owed'] = [];
    $GLOBALS['options'][ YSCacheClears::OPTION ] = $clearedAgo === null ? [] : [
        [ 'first' => time() - 90000, 'last' => time() - $clearedAgo, 'count' => 3, 'reason' => 'owed', 'source' => 'cron' ],
        [ 'first' => time() - 99000, 'last' => time() - 98000, 'count' => 1, 'reason' => 'manual', 'source' => 'user' ],
    ];
    add_action( $action, static fn () => fire( 'fusion_cache_reset_after' ), 10, 0 );
    fire( $action );
    fire( 'shutdown' );
    $GLOBALS['did_actions'] = [];
    unset( $GLOBALS['options'][ YSCacheClears::OPTION ] );
    return [ $GLOBALS['purges'], $GLOBALS['owed'] ];
};
foreach ( [ 'wp_ajax_nopriv_fusion_reset_all_caches', 'wp_ajax_fusion_reset_all_caches' ] as $action ) {
    foreach ( [ 'never cleared' => [ null, 1, null ], 'cleared a second ago' => [ 1, 0, 299 ], 'cleared four minutes ago' => [ 240, 0, 60 ], 'cleared five minutes ago' => [ 300, 1, null ],
        'a clock that went back' => [ -4000, 1, null ] ] as $when => [ $ago, $clears, $wait ] ) {
        [ $purges, $owed ] = $reset( $action, false, $ago );
        // 測試途中跨到下一秒時差一秒。
        if ( $purges !== $clears || count( $owed ) !== ( $wait === null ? 0 : 1 ) || ( $wait !== null && abs( $owed[0] - $wait ) > 2 ) ) {
            throw new RuntimeException( 'A visitor resets the caches of Avada (' . $action . '), the site was ' . $when . ': ' . $purges . ' clears, owed ' . json_encode( $owed ) );
        }
    }
}
// 時鐘往回調之後又清過一次：紀錄裡同時有「未來」的一筆，照最近真的那一次算。
request();
$GLOBALS['did_actions'] = [ 'init' => 1 ];
$GLOBALS['can_edit'] = false;
$GLOBALS['owed'] = [];
$GLOBALS['options'][ YSCacheClears::OPTION ] = [];
foreach ( [ -1, 4000 ] as $offset ) {
    $GLOBALS['options'][ YSCacheClears::OPTION ][] = [ 'first' => time() + $offset, 'last' => time() + $offset, 'count' => 1, 'reason' => 'manual', 'source' => 'user' ];
}
add_action( 'wp_ajax_nopriv_fusion_reset_all_caches', static fn () => fire( 'fusion_cache_reset_after' ), 10, 0 );
fire( 'wp_ajax_nopriv_fusion_reset_all_caches' );
fire( 'shutdown' );
$GLOBALS['did_actions'] = [];
unset( $GLOBALS['options'][ YSCacheClears::OPTION ] );
if ( $GLOBALS['purges'] !== 0 || count( $GLOBALS['owed'] ) !== 1 || abs( $GLOBALS['owed'][0] - 299 ) > 2 ) {
    throw new RuntimeException( 'The clock went back and the site was cleared since: ' . $GLOBALS['purges'] . ' clears, owed ' . json_encode( $GLOBALS['owed'] ) );
}
if ( $reset( 'wp_ajax_fusion_reset_all_caches', true, 1 ) !== [ 1, [] ] ) {
    throw new RuntimeException( 'Somebody who edits the site resets the caches of Avada: cleared at once' );
}
// 訪客的請求也可能真的要重設：佈景更新之後第一個打開頁面的人。那不是開放的動作，照常清除。
request();
$GLOBALS['options'][ YSCacheClears::OPTION ] = [ [ 'first' => time(), 'last' => time(), 'count' => 1, 'reason' => 'owed', 'source' => 'cron' ] ];
fire( 'fusion_cache_reset_after' );
fire( 'shutdown' );
unset( $GLOBALS['options'][ YSCacheClears::OPTION ] );
assert_count( 1, 'Avada resets its caches on the first visit after an update' );
// Autoptimize 清掉自己合併出來的 CSS 與 JS 之後，在 shutdown 優先序 11 通知頁面快取：存下的頁面引用的正是那些檔案。
request();
add_action( 'shutdown', static fn () => fire( 'autoptimize_action_cachepurged' ), 11, 0 );
fire( 'shutdown' );
assert_count( 1, 'Autoptimize deleted the files that cached pages refer to' );
assert_scoped( [], 'Autoptimize deleted the files that cached pages refer to' );
// 在 ConveyThis 後台改了翻譯：它以 WP-Cron 發現後通知頁面快取（最多每 5 分鐘一次），翻譯頁要重新產生。
expect_global( 'conveythis_translations_changed', [ 'domain' => '7', 'languages' => [ 'fr' => '12' ] ] );
// 刪除圖片時核心以 object_id 0 一次移除所有使用它的精選圖片。
expect_global( 'deleted_post_meta', [ 81, 82 ], 0, '_thumbnail_id', 20 );
expect_nothing( 'deleted_post_meta', [ 83 ], 0, '_product_image_gallery', 20 );

// WooCommerce 設定頁儲存、商品拖曳排序與影響所有商店頁面的選項：清除全站。
expect_global( 'woocommerce_settings_saved' );
// 稅率存在自己的資料表：REST API（含 wp wc tax）新增、修改、刪除，與匯入稅率 CSV。
expect_global( 'woocommerce_rest_insert_tax', (object) [ 'tax_rate_id' => 3 ], [], true );
expect_global( 'woocommerce_rest_insert_tax', (object) [ 'tax_rate_id' => 3 ], [], false );
expect_global( 'woocommerce_rest_delete_tax', (object) [ 'tax_rate_id' => 3 ], [], [] );
expect_global( 'import_end' );
// WooCommerce Tax、TaxJar 等自動計稅外掛在顧客的購物車算稅時新增或更新稅率：不清除任何頁面。
expect_nothing( 'woocommerce_tax_rate_added', 3, [ 'tax_rate' => '5.0000' ] );
expect_nothing( 'woocommerce_tax_rate_updated', 3, [ 'tax_rate' => '5.0000' ] );
// WooCommerce 狀態工具「Delete WooCommerce tax rates」直接清空稅率表，不觸發任何稅率掛鉤：後台與 REST API（含 wp wc tool run）各有自己的掛鉤。
foreach ( [ 'woocommerce_system_status_tool_executed', 'woocommerce_rest_insert_system_status_tool' ] as $hook ) {
    expect_global( $hook, [ 'id' => 'delete_taxes', 'name' => 'Delete WooCommerce tax rates', 'success' => true, 'message' => '' ] );
    expect_nothing( $hook, [ 'id' => 'delete_taxes', 'name' => 'Delete WooCommerce tax rates', 'success' => false, 'message' => '' ] );
    expect_nothing( $hook, [ 'id' => 'clear_transients', 'name' => 'WooCommerce transients', 'success' => true, 'message' => '' ] );
}
// 後台的稅率表以 AJAX 儲存（只改郵遞區號或城市時沒有任何掛鉤）：只在權限與 WooCommerce 自己的 nonce（依稅率類別）都通過時清除。
$taxRequest = static function ( array $post, bool $manager = true ): void {
    request();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = [ 'action' => 'woocommerce_tax_rates_save_changes', 'changes' => [ 3 => [ 'postcode' => [ '10001' ] ] ] ] + $post;
    $GLOBALS['can_manage'] = $manager;
    fire( 'wp_ajax_woocommerce_tax_rates_save_changes' );
    assert_count( 0, 'Tax rate table before shutdown' );
    fire( 'shutdown' );
};
foreach ( [
    'standard rates' => [ 'wc_tax_nonce' => 'nonce-wc_tax_nonce-class:', 'current_class' => '' ],
    'standard rates without a class' => [ 'wc_tax_nonce' => 'nonce-wc_tax_nonce-class:' ],
    'a tax class' => [ 'wc_tax_nonce' => 'nonce-wc_tax_nonce-class:reduced-rate', 'current_class' => 'reduced-rate' ],
] as $label => $post ) {
    $taxRequest( $post );
    assert_count( 1, 'Saving the tax rate table of ' . $label );
}
foreach ( [
    'another class' => [ [ 'wc_tax_nonce' => 'nonce-wc_tax_nonce-class:', 'current_class' => 'reduced-rate' ], true ],
    'a forged nonce' => [ [ 'wc_tax_nonce' => 'forged', 'current_class' => '' ], true ],
    'no nonce' => [ [ 'current_class' => '' ], true ],
    'a nonce list' => [ [ 'wc_tax_nonce' => [ 'nonce-wc_tax_nonce-class:' ], 'current_class' => '' ], true ],
    'a user who cannot manage the store' => [ [ 'wc_tax_nonce' => 'nonce-wc_tax_nonce-class:', 'current_class' => '' ], false ],
] as $label => [ $post, $manager ] ) {
    $taxRequest( $post, $manager );
    assert_count( 0, 'Ignore a tax rate request with ' . $label );
}
expect_global( 'woocommerce_after_product_ordering', $product->ID, [ $product->ID => 2 ] );
expect_global( 'woocommerce_after_single_product_ordering', $product->ID, 2 );
// 商品屬性改名稱、改 slug、關閉彙整或刪除（WooCommerce 直接改自己的資料表與 term_taxonomy，不觸發分類掛鉤）：商品頁的屬性表、
// 篩選區塊與屬性彙整的連結都換了。新增的屬性還沒有值與商品，之後指派時由分類關係清除。
expect_global( 'woocommerce_attribute_updated', 1, [ 'attribute_label' => 'Colour', 'attribute_name' => 'colour' ], 'colour' );
expect_global( 'woocommerce_attribute_deleted', 1, 'colour', 'pa_colour' );
expect_nothing( 'woocommerce_attribute_added', 1, [ 'attribute_label' => 'Colour', 'attribute_name' => 'colour' ] );
// 後台拖曳排序商品分類（每個分類各寫一次 order，並觸發 woocommerce_after_set_term_order）：分類清單出現在任何頁面上。
expect_global( 'woocommerce_after_set_term_order', new WP_Term( 'product_cat', 9 ), 2, 'product_cat' );
// 只用 REST API、批次或 WP-CLI 改商品分類的排序（menu_order）時只寫 order 這個 term meta，沒有上面的掛鉤：一樣清除全站。
// 品牌的 REST 控制器沿用商品分類的；WooCommerce 11 起屬性詞彙也寫 order（商品頁的屬性、變化選單與篩選區塊依它排列）。
// 屬性常常沒有彙整頁，商品分類沒有彙整頁時區塊與小工具也照樣列出分類，所以不看分類法是否公開。其他分類法的 order 不是排序。
$GLOBALS['terms'][70] = new WP_Term( 'product_brand', 70 );
$GLOBALS['terms'][71] = new WP_Term( 'pa_color', 71 );
foreach ( [ 9, 70, 71 ] as $termId ) {
    expect_global( 'updated_term_meta', 3, $termId, 'order' );
    expect_global( 'added_term_meta', 3, $termId, 'order' );
    expect_global( 'deleted_term_meta', [ 3 ], $termId, 'order' );
}
$GLOBALS['hidden_taxonomies'] = [ 'product_cat' ];
expect_global( 'updated_term_meta', 3, 9, 'order' );
unset( $GLOBALS['hidden_taxonomies'] );
expect_nothing( 'updated_term_meta', 3, 2, 'order' );
expect_nothing( 'updated_term_meta', 3, 12, 'order' );
expect_nothing( 'updated_term_meta', 3, 71, 'order_pa_color' );
// 新增與刪除詞彙時寫入或刪掉的 order 不是排序改變：WooCommerce 在 create_term（優先序 5）替新的商品分類與屬性詞彙寫 order 0，
// wp_delete_term() 逐筆刪掉 term meta。沒有彙整頁的屬性（例如香味）新增或刪除值時不清除全站：新的值還沒有商品，使用中的值
// 由分類關係清除用到它的商品。可公開瀏覽的分類照舊由 created_term 與 pre_delete_term 清除全站。同一次請求改了其他詞彙的排序照常清除。
$termLifecycle = static function ( array $steps ): void {
    request();
    foreach ( $steps as [ $hook, $args ] ) {
        fire( $hook, ...$args );
    }
    fire( 'shutdown' );
};
foreach ( [ 70, 71 ] as $termId ) {
    $termLifecycle( [ [ 'create_term', [ $termId, $termId, $GLOBALS['terms'][ $termId ]->taxonomy, [] ] ], [ 'added_term_meta', [ 3, $termId, 'order' ] ] ] );
    assert_count( 0, 'Creating term ' . $termId . ' writes its first order' );
    assert_scoped( [], 'Creating term ' . $termId );
    $termLifecycle( [ [ 'create_term', [ $termId, $termId, $GLOBALS['terms'][ $termId ]->taxonomy, [] ] ], [ 'updated_term_meta', [ 3, $termId, 'order' ] ] ] );
    assert_count( 0, 'A new term ' . $termId . ' saved with a menu order' );
    $termLifecycle( [ [ 'pre_delete_term', [ $termId, $GLOBALS['terms'][ $termId ]->taxonomy ] ], [ 'deleted_term_meta', [ [ 3 ], $termId, 'order' ] ] ] );
    assert_count( 0, 'Deleting term ' . $termId . ' removes its order' );
    assert_scoped( [], 'Deleting term ' . $termId );
}
// WooCommerce 在 create_term 的優先序 5 寫入 order：要在它之前記下新詞彙。
request();
add_action( 'create_term', static function ( $termId ): void {
    fire( 'added_term_meta', 3, $termId, 'order' );
}, 5, 1 );
fire( 'create_term', 71, 71, 'pa_color', [] );
fire( 'shutdown' );
assert_count( 0, 'WooCommerce writes the first order inside create_term' );
$termLifecycle( [ [ 'create_term', [ 71, 71, 'pa_color', [] ] ], [ 'added_term_meta', [ 3, 71, 'order' ] ], [ 'updated_term_meta', [ 4, 70, 'order' ] ] ] );
assert_count( 1, 'Reordering another term in the request that created one' );
$termLifecycle( [ [ 'pre_delete_term', [ 71, 'pa_color' ] ], [ 'deleted_term_meta', [ [ 3 ], 71, 'order' ] ], [ 'updated_term_meta', [ 4, 9, 'order' ] ] ] );
assert_count( 1, 'Reordering another term in the request that deleted one' );
$termLifecycle( [ [ 'create_term', [ 9, 9, 'product_cat', [] ] ], [ 'added_term_meta', [ 3, 9, 'order' ] ], [ 'created_term', [ 9, 9, 'product_cat' ] ] ] );
assert_count( 1, 'Creating a public product category' );
$termLifecycle( [ [ 'pre_delete_term', [ 9, 'product_cat' ] ], [ 'deleted_term_meta', [ [ 3 ], 9, 'order' ] ] ] );
assert_count( 1, 'Deleting a public product category' );
// 改名、改代稱或說明（wp_update_term）：沒有彙整頁的屬性值也出現在用到它的商品頁（其他資訊、變化選單）與商店、分類頁的屬性篩選，
// 與可公開瀏覽的分類一樣清除全站。新增與刪除照上面的規則；其他不能瀏覽的分類法（運送類別）改名不清除。
expect_global( 'edited_term', 71, 71, 'pa_color' );
expect_nothing( 'created_term', 71, 71, 'pa_color' );
expect_nothing( 'delete_term', 71, 71, 'pa_color' );
expect_nothing( 'edited_term', 16, 16, 'product_shipping_class' );
// 自己改了分類的外掛補觸發動作時只給編號：分類法從編號查；查不到的不清除。
$GLOBALS['terms'][71] = new WP_Term( 'pa_color', 71 );
foreach ( [ [ 9 ], [ 9, 9 ], [ 9, 9, null ], [ '9', 9, '' ], [ 9, 9, [ 'product_cat' ] ] ] as $given ) {
    expect_global( 'edited_term', ...$given );
    expect_global( 'created_term', ...$given );
}
expect_global( 'edited_term', 71 );
expect_nothing( 'created_term', 71 );
expect_nothing( 'edited_term', 404 );
unset( $GLOBALS['terms'][71] );
// WoodMart 的投影片（一組投影片是一個沒有彙整頁的詞彙）：改它的設定就刪掉它的 CSS 檔，任何頁面都可能放著它。
expect_global( 'edited_term', 40, 40, 'woodmart_slider' );
expect_global( 'delete_term', 40, 40, 'woodmart_slider' );
// Avada 的一組投影片也一樣：寬高、箭頭與自動播放存在這個詞彙。
expect_global( 'edited_term', 40, 40, 'slide-page' );
expect_global( 'delete_term', 40, 40, 'slide-page' );
unset( $GLOBALS['terms'][70], $GLOBALS['terms'][71] );
expect_nothing( 'updated_term_meta', 3, 9, 'product_count_product_cat' );
// 只用 REST 或 WP-CLI 改商品分類的顯示方式（只寫 term meta）：分類頁改成列出商品或子分類，與分類縮圖相同範圍。
expect_scoped( urls( '/product_cat/9/', '/product_cat/11/', '/', '/shop/' ), 'updated_term_meta', 3, 9, 'display_type' );
foreach ( [
    'woocommerce_permalinks', 'woocommerce_calc_taxes', 'woocommerce_tax_display_shop', 'woocommerce_hide_out_of_stock_items',
    'woocommerce_price_num_decimals', 'woocommerce_price_decimal_sep', 'woocommerce_price_thousand_sep', 'woocommerce_currency_pos',
    'woocommerce_demo_store', 'woocommerce_currency', 'woocommerce_demo_store_notice', 'woocommerce_prices_include_tax',
    // 以 REST API 或 WP-CLI 只改一個設定時沒有 woocommerce_settings_saved：計稅依據的地址與價格後綴。
    'woocommerce_tax_based_on', 'woocommerce_default_country', 'woocommerce_store_postcode', 'woocommerce_store_city',
    'woocommerce_price_display_suffix',
    // 商品頁：評價、庫存文字、單位、加入購物車按鈕與預設圖片。
    'woocommerce_enable_reviews', 'woocommerce_enable_review_rating', 'woocommerce_review_rating_required',
    'woocommerce_review_rating_verification_label', 'woocommerce_review_rating_verification_required', 'woocommerce_manage_stock',
    'woocommerce_stock_format', 'woocommerce_notify_low_stock_amount', 'woocommerce_weight_unit', 'woocommerce_dimension_unit',
    'woocommerce_enable_ajax_add_to_cart', 'woocommerce_cart_redirect_after_add', 'woocommerce_placeholder_image',
    // 商店與分類列表的欄列數、內容、預設排序與縮圖尺寸。
    'woocommerce_catalog_columns', 'woocommerce_catalog_rows', 'woocommerce_shop_page_display', 'woocommerce_category_archive_display',
    'woocommerce_default_catalog_orderby', 'woocommerce_single_image_width', 'woocommerce_thumbnail_image_width',
    'woocommerce_thumbnail_cropping', 'woocommerce_thumbnail_cropping_custom_width', 'woocommerce_thumbnail_cropping_custom_height',
] as $option ) {
    expect_global( 'updated_option', $option, 'old', 'new' );
}
// WooCommerce 平常運作時寫入的選項與只影響結帳的設定不清除任何頁面。
foreach ( [
    'woocommerce_maybe_regenerate_images_hash', 'woocommerce_queue_flush_rewrite_rules', 'woocommerce_meta_box_errors', 'woocommerce_enable_coupons',
    'woocommerce_tax_display_cart', 'woocommerce_admin_notices',
] as $option ) {
    expect_nothing( 'updated_option', $option, 1, 2 );
}

// TranslatePress 翻譯時寫入的計數、紀錄與錯誤不清除任何頁面；改變輸出的設定與 YS 外掛設定清除全站。
foreach ( [
    'trp_machine_translated_characters', 'trp_machine_translation_counter', 'trp_machine_translation_settings',
    'trp_db_stored_data', 'trp_db_errors',
] as $option ) {
    expect_nothing( 'updated_option', $option, 1, 2 );
}
foreach ( [
    'trp_settings', 'trp_advanced_settings', 'trp_language_switcher_settings', 'trp_add_ons_settings', 'trp_ald_settings',
    'ys_trp_settings', 'ys_tp_settings',
] as $option ) {
    expect_global( 'updated_option', $option, [], [] );
}

// YS CART 的多溫層分區與多溫層外掛的開關：每一頁的購物車分區與商品標籤都換了，清除全站。外掛自己記的進度與世代不清除任何頁面。
foreach ( [ 'ys_ec_cart_partition_capability', 'ys_mt_policy_enabled' ] as $option ) {
    expect_global( 'updated_option', $option, '0', '1' );
    expect_global( 'added_option', $option, '1' );
    expect_nothing( 'updated_option', $option, '1', 1 );
}
foreach ( [ 'ys_mt_projection_revision', 'ys_mt_rebuild_cursor', 'ys_mt_discovery_cursor', 'ys_mt_payload_revision', 'ys_ec_mt_projection_progress_v1' ] as $option ) {
    expect_nothing( 'updated_option', $option, '1', '2' );
}

// Polylang 的設定（網址結構、是否隱藏預設語言、偵測瀏覽器語言、翻譯哪些內容）與字串翻譯（網站標題、小工具與佈景的文字，存在語言的 term meta）
// 改變每一頁，清除全站。
expect_global( 'updated_option', 'polylang', [], [] );
foreach ( [ 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ] as $hook ) {
    expect_global( $hook, 3, 9, '_pll_strings_translations' );
}

// 維護模式、即將推出與全站密碼外掛的開關清除全站；訪客寫入的訂閱名單與通知紀錄不清除任何頁面。
foreach ( [
    'elementor_maintenance_mode_mode', 'elementor_maintenance_mode_template_id', 'wpmm_settings', 'seedprod_settings', 'mtnc-options', 'maintenance_options',
    'ucp_options', 'signals_csmm_options', 'niteoCS_status', 'niteoCS_activation', 'wp_maintenance_active', 'password_protected_status', 'jr_ps_settings',
    'members_settings',
] as $option ) {
    expect_global( 'updated_option', $option, 'old', 'new' );
}
foreach ( [ 'niteoCS_subscribers_list', 'ucp_notices', 'elementor_maintenance_mode_exclude_mode' ] as $option ) {
    expect_nothing( 'updated_option', $option, 1, 2 );
}

// Woo Discount Rules 後台 AJAX：只有管理商店的使用者以 POST 改變規則時才清除全站。
foreach ( [ 'save_rule', 'manage_status', 'delete_rule', 'duplicate_rule', 'import_rules', 'bulk_action' ] as $method ) {
    request();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = [ 'action' => 'wdr_ajax', 'method' => $method ];
    $GLOBALS['can_manage'] = true;
    fire( 'admin_init' );
    fire( 'shutdown' );
    assert_count( 1, 'Woo Discount Rules change via ' . $method );
    assert_why( 'admin_init wdr_ajax ' . $method );
}
foreach ( [
    [ 'POST', 'wdr_ajax', 'get_products', true ],
    [ 'POST', 'wdr_ajax', 'save_rule', false ],
    [ 'GET', 'wdr_ajax', 'save_rule', true ],
    [ 'POST', 'other_ajax', 'save_rule', true ],
] as [ $method, $action, $operation, $manager ] ) {
    request();
    $_SERVER['REQUEST_METHOD'] = $method;
    $_POST = [ 'action' => $action, 'method' => $operation ];
    $GLOBALS['can_manage'] = $manager;
    fire( 'admin_init' );
    fire( 'shutdown' );
    assert_count( 0, 'Ignore read-only or unauthorized Woo Discount Rules request ' . json_encode( [ $method, $action, $operation, $manager ] ) );
}

// 篩選器可以把其他版面範本類型加入全站清除。
request();
$GLOBALS['filter_overrides']['ys_cache_global_post_types'] = static fn ( array $types ): array => [ ...$types, 'my_layout' ];
fire( 'wp_after_insert_post', $layout->ID, $layout, true, $layout );
fire( 'shutdown' );
assert_count( 1, 'Filtered layout post type purges the whole site' );

// 一般內容只清受影響的網址。
expect_scoped( $pageUrls, 'wp_after_insert_post', $page->ID, $page, true, $page );
expect_scoped( $pageUrls, 'wp_after_insert_post', $draft->ID, $draft, true, $page );
expect_scoped( urls( '/blog/hello/', '/', '/blog/', '/author/3/', '/2026/', '/2026/11/', '/2026/11/25/' ), 'transition_post_status', 'publish', 'future', $scheduled );
expect_scoped( $pageUrls, 'transition_post_status', 'trash', 'publish', $page );
expect_scoped( $pageUrls, 'deleted_post', $page->ID, $page );
expect_scoped( $newsUrls, 'before_delete_post', $news->ID, $news );
// Slider Revolution 儲存或刪除投影片後，自己找出放了它的頁面通知快取外掛；看不出放在哪裡、放在共用的範本裡或超過 100 頁時通知整站。
expect_global( 'revslider_purge_all' );
request();
fire( 'revslider_purge_posts', [ $page->ID, (string) $news->ID, 999, 'x', [], $draft->ID ] );
fire( 'shutdown' );
assert_count( 0, 'a slider on two pages does not purge the site' );
assert_scoped( [ array_values( array_unique( [ ...$pageUrls, ...$newsUrls ] ) ) ], 'the pages with the slider' );
expect_scoped( $pageUrls, 'revslider_purge_posts', $page->ID );
$GLOBALS['posts'][1] ??= new WP_Post( 1, 'page', 'publish', 0, 'other' );
$GLOBALS['posts'][28] = new WP_Post( 28, 'page', 'draft', 0, 'not-yet' );
foreach ( [ [], null, 'x', [ 0 ], [ 999 ], [ [ $page->ID ] ], [ 28 ] ] as $given ) {
    expect_nothing( 'revslider_purge_posts', $given );
}
expect_nothing( 'revslider_purge_posts' );
unset( $GLOBALS['posts'][28] );
expect_scoped( $newsUrls, 'wp_after_insert_post', $news->ID, $news, true, $news );
expect_scoped( $productUrls, 'wp_after_insert_post', $product->ID, $product, true, $product );
expect_scoped( $productUrls, 'wp_after_insert_post', $variation->ID, $variation, true, $variation );
expect_scoped( $productUrls, 'wp_after_insert_post', $productImage->ID, $productImage, true, $productImage );
expect_scoped( $productUrls, 'delete_attachment', $productImage->ID, $productImage );
expect_scoped( $productUrls, 'updated_post_meta', 1, $productImage->ID, '_wp_attachment_image_alt' );
expect_scoped( $productUrls, 'updated_post_meta', 1, $product->ID, '_price' );
expect_scoped( $productUrls, 'updated_post_meta', 1, $variation->ID, '_regular_price' );
expect_scoped( $productUrls, 'updated_post_meta', 1, $product->ID, '_thumbnail_id' );
// WooCommerce 第一次儲存缺少這些欄位的商品或變體時補寫空值（例如每個沒有自己圖片的變體第一次因訂單扣庫存時補寫 _thumbnail_id = 0）：
// 有沒有這一列，頁面都相同，不清除。價格的 0 是免費，照常清除；把圖片拿掉是更新或刪除，也照常清除。
foreach ( [ [ '_thumbnail_id', 0 ], [ '_thumbnail_id', '0' ], [ '_thumbnail_id', '' ], [ '_product_image_gallery', '' ], [ '_wc_average_rating', '0' ], [ '_wc_average_rating', '0.00' ],
    [ '_wc_review_count', 0 ], [ '_sale_price', '' ], [ '_wp_attachment_image_alt', '' ], [ '_wp_attachment_metadata', [] ] ] as [ $metaKey, $metaValue ] ) {
    expect_nothing( 'added_post_meta', 1, $variation->ID, $metaKey, $metaValue );
    expect_nothing( 'added_post_meta', 1, $product->ID, $metaKey, $metaValue );
}
foreach ( [ [ 'added_post_meta', '_thumbnail_id', 21 ], [ 'added_post_meta', '_thumbnail_id', '21' ], [ 'added_post_meta', '_product_image_gallery', '21,22' ], [ 'added_post_meta', '_wc_average_rating', '4.50' ],
    [ 'added_post_meta', '_price', '0' ], [ 'added_post_meta', '_regular_price', 0 ], [ 'added_post_meta', '_sale_price', '0' ], [ 'updated_post_meta', '_thumbnail_id', 0 ],
    [ 'updated_post_meta', '_product_image_gallery', '' ], [ 'updated_post_meta', '_sale_price', '' ] ] as [ $metaHook, $metaKey, $metaValue ] ) {
    expect_scoped( $productUrls, $metaHook, 1, $variation->ID, $metaKey, $metaValue );
}
// 空值不清除只限上面這些欄位：站方以篩選器宣告會顯示在頁面上的欄位，有沒有這一列可能就不同。
foreach ( [ 'added_post_meta', 'updated_post_meta' ] as $metaHook ) {
    request();
    $GLOBALS['filter_overrides']['ys_cache_rendered_post_meta'] = static fn ( bool $rendered, string $key ): bool => $rendered || $key === '_hide_badge';
    fire( $metaHook, 1, $product->ID, '_hide_badge', '' );
    fire( 'shutdown' );
    assert_scoped( [ $productUrls ], 'An empty field that the site shows on its pages: ' . $metaHook );
}
// SEO 外掛（Rank Math、Yoast）印在頁首的標題、描述、robots、canonical 與社群預覽：批次編輯與區塊編輯器的側欄只寫 meta，不經過文章儲存。
foreach ( [
    [ 'rank_math_title', 'x' ], [ 'rank_math_description', 'x' ], [ 'rank_math_robots', [ 'noindex' ] ], [ 'rank_math_advanced_robots', [ 'max-snippet' => '-1' ] ],
    [ 'rank_math_canonical_url', 'https://e.test/' ], [ 'rank_math_facebook_title', 'x' ], [ 'rank_math_twitter_description', 'x' ],
    [ '_yoast_wpseo_title', 'x' ], [ '_yoast_wpseo_metadesc', 'x' ], [ '_yoast_wpseo_canonical', 'x' ], [ '_yoast_wpseo_meta-robots-noindex', '1' ],
    [ '_yoast_wpseo_opengraph-title', 'x' ], [ '_yoast_wpseo_twitter-description', 'x' ],
] as [ $metaKey, $metaValue ] ) {
    expect_scoped( $newsUrls, 'updated_post_meta', 1, $news->ID, $metaKey, $metaValue );
    expect_scoped( $productUrls, 'updated_post_meta', 1, $product->ID, $metaKey, $metaValue );
    expect_scoped( $newsUrls, 'added_post_meta', 1, $news->ID, $metaKey, $metaValue );
    expect_scoped( $newsUrls, 'deleted_post_meta', [ 5 ], $news->ID, $metaKey );
}
// 外掛自己在 WP-Cron、前台渲染或分析時寫入的欄位不清除：內部連結紀錄、自動抓的 OG 圖片、分數與焦點關鍵字。
foreach ( [
    'rank_math_og_content_image', 'rank_math_internal_links_processed', 'rank_math_seo_score', 'rank_math_focus_keyword',
    '_yoast_wpseo_focuskw', '_yoast_wpseo_linkdex', '_yoast_wpseo_content_score', 'yoast-structured-data-blocks-images-cache',
] as $metaKey ) {
    expect_nothing( 'updated_post_meta', 1, $news->ID, $metaKey, 'x' );
}
// 新增空值（有沒有這一列，頁面都相同）與草稿不清除。
foreach ( [ [ 'rank_math_title', '' ], [ 'rank_math_robots', [] ], [ '_yoast_wpseo_meta-robots-noindex', '0' ] ] as [ $metaKey, $metaValue ] ) {
    expect_nothing( 'added_post_meta', 1, $news->ID, $metaKey, $metaValue );
}
expect_nothing( 'updated_post_meta', 1, $productDraft->ID, 'rank_math_title', 'x' );
// 分類的 SEO 欄位（Rank Math 存在 term meta）：只清那個分類與上層分類。
expect_scoped( urls( '/product_cat/9/', '/product_cat/11/' ), 'updated_term_meta', 3, 9, 'rank_math_title' );
expect_scoped( urls( '/product_cat/9/', '/product_cat/11/' ), 'deleted_term_meta', [ 3 ], 9, '_yoast_wpseo_opengraph-image' );
expect_nothing( 'updated_term_meta', 3, 9, 'rank_math_focus_keyword' );
// 沒有前台彙整的分類法（這裡是運送類別）：縮圖、顯示方式與 SEO 欄位都不清除。
$GLOBALS['terms'][16] = new WP_Term( 'product_shipping_class', 16 );
foreach ( [ 'thumbnail_id', 'display_type', 'rank_math_title' ] as $metaKey ) {
    expect_nothing( 'updated_term_meta', 3, 16, $metaKey );
}
unset( $GLOBALS['terms'][16] );
expect_scoped( $productUrls, 'wp_insert_comment', 4, $GLOBALS['comments'][4] );
expect_scoped( $pageUrls, 'deleted_post_meta', [ 2 ], $page->ID, '_thumbnail_id' );
expect_scoped( [ ...$pageUrls, home_url( '/category/2/' ) ], 'added_term_relationship', $page->ID, 2, 'category' );
expect_scoped( [ ...$pageUrls, home_url( '/category/2/' ) ], 'deleted_term_relationships', $page->ID, [ 2 ], 'category' );
expect_scoped( $newsUrls, 'added_term_relationship', $news->ID, 6, 'post_tag' );
expect_scoped( [ ...$newsUrls, home_url( '/category/2/' ) ], 'deleted_term_relationships', $news->ID, [ 2 ], 'category' );
// 換分類之前先記下固定網址：固定網址含分類段時（%category%、/product/%product_cat%/），換分類之後舊網址就不在 shutdown 算出的網址裡。
request();
$oldNewsUrl = get_permalink( $news );
fire( 'delete_term_relationships', $news->ID, [ 2 ], 'category' );
fire( 'add_term_relationship', $news->ID, 6, 'category' );
$newsSlug = $news->post_name;
$news->post_name = 'moved-' . $newsSlug;
fire( 'deleted_term_relationships', $news->ID, [ 2 ], 'category' );
fire( 'added_term_relationship', $news->ID, 6, 'category' );
fire( 'shutdown' );
$news->post_name = $newsSlug;
if ( ! in_array( $oldNewsUrl, $GLOBALS['scoped_purges'][0] ?? [], true ) || ! in_array( home_url( '/blog/moved-' . $newsSlug . '/' ), $GLOBALS['scoped_purges'][0] ?? [], true ) ) {
    throw new RuntimeException( 'A category change clears the permalink before and after the change: ' . json_encode( $GLOBALS['scoped_purges'], JSON_UNESCAPED_SLASHES ) );
}
expect_scoped( urls( '/product_cat/9/', '/product_cat/11/', '/', '/shop/' ), 'updated_term_meta', 3, 9, 'thumbnail_id' );
expect_scoped( $pageUrls, 'wp_insert_comment', 1, $GLOBALS['comments'][1] );
// 自己寫入留言的外掛補觸發動作時只給編號：留言從編號查。還沒核准的與查不到的不清除。
expect_scoped( $pageUrls, 'wp_insert_comment', 1 );
expect_scoped( $pageUrls, 'wp_insert_comment', 1, null );
expect_nothing( 'wp_insert_comment', 2 );
expect_nothing( 'wp_insert_comment', 404 );
// 欄位名稱不是文字時不出錯，也不清除。
foreach ( [ new stdClass(), [ '_thumbnail_id' ], null ] as $given ) {
    expect_nothing( 'updated_post_meta', 1, $page->ID, $given );
    expect_nothing( 'updated_post_meta', 1, 0, $given );
    expect_nothing( 'updated_term_meta', 3, 9, $given );
}
expect_scoped( $pageUrls, 'edit_comment', 1 );
expect_scoped( $pageUrls, 'transition_comment_status', 'unapproved', 'approved', $GLOBALS['comments'][1] );
expect_scoped( $pageUrls, 'deleted_comment', 1, $GLOBALS['comments'][1] );
// 精選商品（product_visibility 非缺貨）只清該商品的相關網址；缺貨標記沿用庫存範圍。
expect_scoped( $productUrls, 'added_term_relationship', $product->ID, 102, 'product_visibility' );
expect_scoped( $availabilityUrls, 'deleted_term_relationships', $product->ID, [ 101, 102 ], 'product_visibility' );
// Custom Post Type Permalinks：novel 與 tome 共用的分類（shelf）的連結依全域 $post 的文章類型放在它底下，寫入端存下的 tome 分類頁
// 是 /tomes/shelf/…。WP-Cron 發佈、WP-CLI（沒有全域 $post）與快速編輯（全域 $post 是別篇）時，以變更的文章計算分類連結，之後還原。
$tome = new WP_Post( 60, 'tome', 'publish', 0, 'tome-one' );
$novel = new WP_Post( 63, 'novel', 'publish', 0, 'novel-one' );
$GLOBALS['posts'] += [ 60 => $tome, 63 => $novel ];
$GLOBALS['terms'] += [ 61 => new WP_Term( 'shelf', 61 ), 62 => new WP_Term( 'shelf', 62 ) ];
$GLOBALS['object_terms'] += [ 60 => [ 61 ], 63 => [] ];
$tomeUrls = urls( '/tomes/tome-one/', '/', '/tomes/shelf/61/' );
$GLOBALS['post'] = $page;
expect_scoped( [ ...$tomeUrls, home_url( '/tomes/shelf/62/' ) ], 'deleted_term_relationships', $tome->ID, [ 62 ], 'shelf' );
if ( ( $GLOBALS['post'] ?? null ) !== $page ) {
    throw new RuntimeException( 'Purging restores the global post of a quick edit' );
}
unset( $GLOBALS['post'] );
expect_scoped( $tomeUrls, 'wp_after_insert_post', $tome->ID, $tome, true, $tome );
if ( array_key_exists( 'post', $GLOBALS ) ) {
    throw new RuntimeException( 'Purging leaves no global post behind in WP-Cron or WP-CLI' );
}
request();
fire( 'deleted_term_relationships', $novel->ID, [ 62 ], 'shelf' );
fire( 'deleted_term_relationships', $tome->ID, [ 62 ], 'shelf' );
fire( 'shutdown' );
if ( array_diff( urls( '/novels/shelf/62/', '/tomes/shelf/62/' ), $GLOBALS['scoped_purges'][0] ?? [] ) !== [] ) {
    throw new RuntimeException( 'A shared term removed from two post types is purged under both: ' . json_encode( $GLOBALS['scoped_purges'], JSON_UNESCAPED_SLASHES ) );
}
// 永久刪除（wp_delete_post() 先移除分類關係，再刪掉文章）：shutdown 時已經讀不到這篇文章，分類連結仍以它的文章類型計算。
request();
fire( 'before_delete_post', $tome->ID, $tome );
fire( 'deleted_term_relationships', $tome->ID, [ 62 ], 'shelf' );
unset( $GLOBALS['posts'][60] );
fire( 'deleted_post', $tome->ID, $tome );
fire( 'shutdown' );
if ( ! in_array( home_url( '/tomes/shelf/62/' ), $GLOBALS['scoped_purges'][0] ?? [], true ) ) {
    throw new RuntimeException( 'A deleted post purges its term under its own post type: ' . json_encode( $GLOBALS['scoped_purges'], JSON_UNESCAPED_SLASHES ) );
}
unset( $GLOBALS['posts'][60], $GLOBALS['posts'][63], $GLOBALS['terms'][61], $GLOBALS['terms'][62], $GLOBALS['object_terms'][60], $GLOBALS['object_terms'][63] );
// 沒有公開上層文章、也沒有被引用的圖片不清任何頁面。
expect_nothing( 'deleted_post', $media->ID, $media );
expect_nothing( 'updated_post_meta', 1, $media->ID, '_wp_attachment_metadata' );
expect_nothing( 'delete_attachment', $media->ID, $media );
expect_nothing( 'updated_post_meta', 1, $privateVariation->ID, '_price' );

// 媒體庫圖片被當成精選圖片、商品相簿或分類縮圖：檔案或尺寸改變時清除引用它的公開頁面（草稿商品略過）。
$GLOBALS['db'] = [
    'thumbnails' => [ $media->ID => [ $news->ID ] ],
    'galleries' => [ $media->ID => [ $product->ID, $productDraft->ID ] ],
    'term_thumbnails' => [ $media->ID => [ 9 ] ],
];
$imageUrls = array_values( array_unique( [ ...urls( '/product_cat/9/', '/product_cat/11/', '/', '/shop/' ), ...$newsUrls, ...$productUrls ] ) );
expect_scoped( $imageUrls, 'updated_post_meta', 1, $media->ID, '_wp_attachment_metadata', [] );
expect_scoped( $imageUrls, 'updated_post_meta', 1, $media->ID, '_wp_attached_file', '2026/11/shirt.jpg' );

// 刪除時在 delete_attachment 查詢（核心之後才移除 meta）；核心接著一次移除精選圖片 meta 時不再清除全站。
request();
fire( 'delete_attachment', $media->ID, $media );
fire( 'deleted_post_meta', [ 91 ], 0, '_thumbnail_id', $media->ID );
fire( 'deleted_post_meta', [ 92 ], $media->ID, '_wp_attachment_metadata', [] );
fire( 'deleted_post', $media->ID, $media );
fire( 'shutdown' );
assert_count( 0, 'deleting a referenced library image' );
assert_scoped( [ $imageUrls ], 'deleting a library image purges the pages that reference it' );
// 文章與分類引用各查一次，加上引用它的商品反查組合商品一次。
if ( count( $GLOBALS['queries'] ) !== 3 ) {
    throw new RuntimeException( 'Image references should be looked up once per request, got ' . json_encode( $GLOBALS['queries'] ) );
}

// 編輯圖片的標題、說明或描述（核心更新附件時只觸發 attachment_updated，不經 wp_after_insert_post）：WooCommerce 商品相簿把標題與
// 說明輸出在圖片屬性裡（燈箱顯示說明），頁面產生器的燈箱也會顯示描述。清除引用它的頁面。
foreach ( [ 'post_title', 'post_excerpt', 'post_content' ] as $field ) {
    $edited = clone $media;
    $edited->$field = 'Linen shirt, front';
    expect_scoped( $imageUrls, 'attachment_updated', $media->ID, $edited, $media );
}
// 沒有改變，或只改了上層文章（附加到別篇文章）：不清除，也不查詢。
$reattached = clone $media;
$reattached->post_parent = $news->ID;
foreach ( [ 'unchanged' => clone $media, 'reattached' => $reattached ] as $case => $after ) {
    expect_nothing( 'attachment_updated', $media->ID, $after, $media );
    if ( $GLOBALS['queries'] !== [] ) {
        throw new RuntimeException( 'An image edit without a visible change (' . $case . ') should not look up references: ' . json_encode( $GLOBALS['queries'] ) );
    }
}
// 同一次請求先改標題再改說明：引用只查一次（文章與分類引用各一次，加上引用它的商品反查組合商品一次）。
request();
$titled = clone $media;
$titled->post_title = 'Linen shirt';
$captioned = clone $titled;
$captioned->post_excerpt = 'Front view';
fire( 'attachment_updated', $media->ID, $titled, $media );
fire( 'attachment_updated', $media->ID, $captioned, $titled );
fire( 'shutdown' );
assert_count( 0, 'two edits of one image' );
assert_scoped( [ $imageUrls ], 'two edits of one image purge the pages that reference it' );
if ( count( $GLOBALS['queries'] ) !== 3 ) {
    throw new RuntimeException( 'Two edits of one image should look up its references once, got ' . json_encode( $GLOBALS['queries'] ) );
}
// 上層是公開商品、沒有其他引用：清除上層商品。
$GLOBALS['db'] = [];
$captionedProductImage = clone $productImage;
$captionedProductImage->post_excerpt = 'Detail';
expect_scoped( $productUrls, 'attachment_updated', $productImage->ID, $captionedProductImage, $productImage );
// 引用超過 100 筆：改為清除全站。
$GLOBALS['db'] = [ 'galleries' => [ $media->ID => range( 3000, 3100 ) ] ];
expect_global( 'attachment_updated', $media->ID, $titled, $media );
assert_why( 'attachment_updated attachment 18' );
// 不是圖片：其他類型由 wp_after_insert_post 處理。
$GLOBALS['db'] = [];
expect_nothing( 'attachment_updated', $page->ID, $retitled, $page );
$GLOBALS['db'] = [
    'thumbnails' => [ $media->ID => [ $news->ID ] ],
    'galleries' => [ $media->ID => [ $product->ID, $productDraft->ID ] ],
    'term_thumbnails' => [ $media->ID => [ 9 ] ],
];

// 分類縮圖引用超過 100 筆：改為清除全站。
$GLOBALS['db'] = [ 'term_thumbnails' => [ $media->ID => range( 3000, 3100 ) ] ];
expect_global( 'delete_attachment', $media->ID, $media );

// 剛好 100 篇文章引用仍逐頁清除；101 篇改為清除全站。
foreach ( [ 100 => [ 0, 1 ], 101 => [ 1, 0 ] ] as $count => [ $global, $scopedCalls ] ) {
    request();
    $GLOBALS['db'] = [ 'galleries' => [ $media->ID => range( 3000, 2999 + $count ) ] ];
    for ( $i = 0; $i < $count; $i++ ) {
        $GLOBALS['posts'][ 3000 + $i ] = new WP_Post( 3000 + $i, 'product', 'publish', 0, 'gallery-' . $i );
    }
    fire( 'updated_post_meta', 1, $media->ID, '_wp_attachment_metadata', [] );
    fire( 'shutdown' );
    assert_count( $global, $count . ' products use the image' );
    // 每個商品各一個網址，加上首頁與商店頁。
    if ( count( $GLOBALS['scoped_purges'] ) !== $scopedCalls || ( $scopedCalls && count( $GLOBALS['scoped_purges'][0] ) !== $count + 2 ) ) {
        throw new RuntimeException( $count . ' products use the image: unexpected scoped purge ' . count( $GLOBALS['scoped_purges'] ) );
    }
}
$GLOBALS['posts'] = $fixturePosts;
$GLOBALS['db'] = [];

// 網址變更：在寫入前記下舊網址，舊網址與新網址都清除。
request();
fire( 'pre_post_update', $page->ID, [ 'post_name' => 'about-us', 'post_parent' => 0, 'post_status' => 'publish' ] );
$GLOBALS['posts'][10] = $renamed;
fire( 'transition_post_status', 'publish', 'publish', $renamed );
fire( 'wp_after_insert_post', $renamed->ID, $renamed, true, $page );
fire( 'shutdown' );
assert_count( 0, 'slug change' );
assert_scoped( [ urls( '/about/', '/', '/about-us/' ) ], 'slug change purges the previous and the new address' );
// 沒有被全站引用：選單與子頁面各查詢一次，pre_post_update 與儲存後共用結果。
if ( count( $GLOBALS['queries'] ) !== 2 ) {
    throw new RuntimeException( 'slug change: expected one menu and one child page lookup, got ' . json_encode( $GLOBALS['queries'] ) );
}
$GLOBALS['posts'] = $fixturePosts;

// 改文章類型（文章改成 tome）：固定網址換了，舊類型的網址與彙整在寫入前記下並清除；沒有經過 pre_post_update 的儲存由儲存後的
// 比較補上。
$retyped = new WP_Post( 12, 'tome', 'publish', 0, 'news', 3, '2026-11-20 08:00:00' );
foreach ( [ 'pre_post_update', 'wp_after_insert_post' ] as $hook ) {
    request();
    if ( $hook === 'pre_post_update' ) {
        fire( 'pre_post_update', $news->ID, [ 'post_type' => 'tome', 'post_name' => 'news', 'post_parent' => 0, 'post_status' => 'publish' ] );
    }
    $GLOBALS['posts'][12] = $retyped;
    if ( $hook === 'wp_after_insert_post' ) {
        fire( 'wp_after_insert_post', $retyped->ID, $retyped, true, $news );
    }
    fire( 'shutdown' );
    if ( array_diff( $newsUrls, $GLOBALS['scoped_purges'][0] ?? [] ) !== [] ) {
        throw new RuntimeException( 'Changing the post type purges the addresses of the old type (' . $hook . '): ' . json_encode( $GLOBALS['scoped_purges'], JSON_UNESCAPED_SLASHES ) );
    }
    $GLOBALS['posts'] = $fixturePosts;
}

// 移到回收桶（wp_trash_post() 經 wp_update_post()）：核心先把網址改成 news__trashed、清除文章快取（post.php:4902-4904、8613-8626），
// 才觸發 pre_post_update（4993），那時讀到的是仍已發佈、網址已改的文章；原本的網址由 wp_after_insert_post 帶的變更前文章（4644）補上。
// 所屬分類在寫入前就記下（這裡模擬之後分類被移除）；回收桶的固定網址是 ?p=。
request();
$suffixedNews = clone $news;
$suffixedNews->post_name = 'news__trashed';
$GLOBALS['posts'][12] = $suffixedNews;
fire( 'pre_post_update', $news->ID, [ 'post_name' => 'news__trashed', 'post_parent' => 0, 'post_status' => 'trash' ] );
$GLOBALS['object_terms'][12] = [];
$trashedNews = clone $suffixedNews;
$trashedNews->post_status = 'trash';
$GLOBALS['posts'][12] = $trashedNews;
fire( 'transition_post_status', 'trash', 'publish', $trashedNews );
fire( 'wp_after_insert_post', $news->ID, $trashedNews, true, $news );
fire( 'shutdown' );
assert_count( 0, 'trashing a post' );
assert_scoped( [ $trashedNewsUrls ], 'trashing captures the published address and categories' );
$GLOBALS['posts'] = $fixturePosts;
$GLOBALS['object_terms'] = [ 12 => [ 5, 6 ], 21 => [ 9, 12 ] ];

// 改日期：舊的年、月、日彙整不再列出它（固定網址含日期時網址也換了）。寫入前記下舊網址與彙整；沒有經過 pre_post_update 的儲存由
// 儲存後的比較補上。被選單引用的文章只在固定網址跟著換時才清除全站：選單與麵包屑顯示標題與網址，不顯示日期。
$redated = new WP_Post( 12, 'post', 'publish', 0, 'news', 3, '2026-09-05 09:00:00' );
$redating = [ 'post_name' => 'news', 'post_parent' => 0, 'post_status' => 'publish', 'post_date' => '2026-09-05 09:00:00' ];
$GLOBALS['db'] = [ 'menu' => [ 12 ] ];
// D1 只有 pre_post_update。
request();
fire( 'pre_post_update', $news->ID, $redating );
$GLOBALS['posts'][12] = $redated;
fire( 'shutdown' );
assert_count( 0, 're-dating a post in a menu' );
assert_scoped( [ $newsUrls ], 're-dating captures the old address and date archives before the update' );
if ( $GLOBALS['queries'] !== [] ) {
    throw new RuntimeException( 'Re-dating without a date in the permalink should not look up site-wide references: ' . json_encode( $GLOBALS['queries'] ) );
}
$GLOBALS['posts'] = $fixturePosts;
// D2 只有 wp_after_insert_post。
request();
$GLOBALS['posts'][12] = $redated;
fire( 'wp_after_insert_post', $redated->ID, $redated, true, $news );
fire( 'shutdown' );
assert_count( 0, 're-dating a post in a menu without pre_post_update' );
assert_scoped( [ [ ...$newsUrls, ...urls( '/2026/09/', '/2026/09/05/' ) ] ], 're-dating without pre_post_update' );
if ( $GLOBALS['queries'] !== [] ) {
    throw new RuntimeException( 'Re-dating after the save should not look up site-wide references: ' . json_encode( $GLOBALS['queries'] ) );
}
$GLOBALS['posts'] = $fixturePosts;
// D3、D4 固定網址含年月（date_permalinks）：網址換了，選單裡的連結也換了，清除全站（兩條路徑各自判斷）。
$GLOBALS['date_permalinks'] = true;
request();
fire( 'pre_post_update', $news->ID, $redating );
$GLOBALS['posts'][12] = $redated;
fire( 'shutdown' );
assert_count( 1, 're-dating a post in a menu when the permalink has the date' );
$GLOBALS['posts'] = $fixturePosts;
request();
$GLOBALS['posts'][12] = $redated;
fire( 'wp_after_insert_post', $redated->ID, $redated, true, $news );
fire( 'shutdown' );
assert_count( 1, 're-dating a post in a menu after the save when the permalink has the date' );
unset( $GLOBALS['date_permalinks'] );
$GLOBALS['posts'] = $fixturePosts;

// 改作者：舊作者的彙整不再列出它（固定網址含作者時網址也換了）。與改日期相同：寫入前記下舊網址與彙整，沒有經過 pre_post_update 的儲存
// 由儲存後的比較補上；被選單引用的文章只在固定網址跟著換時才清除全站（選單與麵包屑不顯示作者）。
$reauthored = new WP_Post( 12, 'post', 'publish', 0, 'news', 4, '2026-11-20 08:00:00' );
$reauthoring = [ 'post_name' => 'news', 'post_parent' => 0, 'post_status' => 'publish', 'post_author' => 4 ];
// U1 只有 pre_post_update。
request();
fire( 'pre_post_update', $news->ID, $reauthoring );
$GLOBALS['posts'][12] = $reauthored;
fire( 'shutdown' );
assert_count( 0, 'changing the author of a post in a menu' );
assert_scoped( [ $newsUrls ], 'changing the author captures the old address and author archive before the update' );
if ( $GLOBALS['queries'] !== [] ) {
    throw new RuntimeException( 'Changing the author without the author in the permalink should not look up site-wide references: ' . json_encode( $GLOBALS['queries'] ) );
}
$GLOBALS['posts'] = $fixturePosts;
// U2 只有 wp_after_insert_post。
request();
$GLOBALS['posts'][12] = $reauthored;
fire( 'wp_after_insert_post', $reauthored->ID, $reauthored, true, $news );
fire( 'shutdown' );
assert_count( 0, 'changing the author of a post in a menu without pre_post_update' );
assert_scoped( [ [ ...$newsUrls, home_url( '/author/4/' ) ] ], 'changing the author without pre_post_update' );
if ( $GLOBALS['queries'] !== [] ) {
    throw new RuntimeException( 'Changing the author after the save should not look up site-wide references: ' . json_encode( $GLOBALS['queries'] ) );
}
$GLOBALS['posts'] = $fixturePosts;
// U3、U4 固定網址含作者（author_permalinks）：網址換了，選單裡的連結也換了，清除全站（兩條路徑各自判斷）。
$GLOBALS['author_permalinks'] = true;
request();
fire( 'pre_post_update', $news->ID, $reauthoring );
$GLOBALS['posts'][12] = $reauthored;
fire( 'shutdown' );
assert_count( 1, 'changing the author of a post in a menu when the permalink has the author' );
$GLOBALS['posts'] = $fixturePosts;
request();
$GLOBALS['posts'][12] = $reauthored;
fire( 'wp_after_insert_post', $reauthored->ID, $reauthored, true, $news );
fire( 'shutdown' );
assert_count( 1, 'changing the author of a post in a menu after the save when the permalink has the author' );
unset( $GLOBALS['author_permalinks'] );
$GLOBALS['posts'] = $fixturePosts;
$GLOBALS['db'] = [];

request();
fire( 'pre_post_update', $page->ID, [ 'post_name' => 'about', 'post_parent' => 0, 'post_status' => 'publish' ] );
fire( 'pre_post_update', $revision->ID, [ 'post_name' => 'x', 'post_status' => 'inherit' ] );
fire( 'shutdown' );
assert_count( 0, 'unchanged address' );
assert_scoped( [], 'an update that keeps the address waits for the save hooks' );

// 選單連到的頁面改標題、網址、下架或移到回收桶：選單文字與連結出現在所有頁面，清除全站（只查一次選單）。
$unchanged = [ 'post_title' => '', 'post_name' => 'about', 'post_parent' => 0, 'post_status' => 'publish' ];
foreach ( [
    'title' => [ [ 'post_title' => 'About us' ], $retitled ],
    'slug' => [ [ 'post_name' => 'about-us' ], $renamed ],
    'unpublish' => [ [ 'post_status' => 'draft' ], $draft ],
    'trash' => [ [ 'post_status' => 'trash', 'post_name' => 'about__trashed' ], $trashedPage ],
] as $change => [ $data, $after ] ) {
    request();
    $GLOBALS['db']['menu'] = [ $page->ID ];
    fire( 'pre_post_update', $page->ID, $data + $unchanged );
    $GLOBALS['posts'][ $page->ID ] = $after;
    fire( 'transition_post_status', $after->post_status, 'publish', $after );
    fire( 'wp_after_insert_post', $after->ID, $after, true, $page );
    fire( 'shutdown' );
    assert_count( 1, 'menu page ' . $change );
    assert_why( 'pre_post_update page 10' );
    assert_scoped( [], 'menu page ' . $change . ' purges the whole site' );
    if ( count( $GLOBALS['queries'] ) !== 1 ) {
        throw new RuntimeException( 'menu page ' . $change . ': expected one bounded menu lookup, got ' . json_encode( $GLOBALS['queries'] ) );
    }
    $GLOBALS['posts'] = $fixturePosts;
    $GLOBALS['db'] = [];
}

// 同一個選單頁面只改內容或 meta：維持逐頁清除，也不查詢引用。
request();
$GLOBALS['db']['menu'] = [ $page->ID ];
fire( 'pre_post_update', $page->ID, [ 'post_content' => 'Updated copy' ] + $unchanged );
fire( 'wp_after_insert_post', $page->ID, $page, true, $page );
fire( 'updated_post_meta', 1, $page->ID, '_thumbnail_id', 5 );
fire( 'shutdown' );
assert_count( 0, 'content edit of a menu page' );
assert_scoped( [ $pageUrls ], 'content edit of a menu page stays scoped' );
if ( $GLOBALS['queries'] !== [] ) {
    throw new RuntimeException( 'A content edit should not look up site-wide references: ' . json_encode( $GLOBALS['queries'] ) );
}
$GLOBALS['db'] = [];

// 首頁、文章頁與 WooCommerce 商店頁改標題：不查詢資料庫即可判斷，清除全站。
foreach ( [ 'page_on_front', 'page_for_posts', 'woocommerce_shop_page_id' ] as $option ) {
    request();
    $GLOBALS['options'][ $option ] = $page->ID;
    fire( 'pre_post_update', $page->ID, [ 'post_title' => 'About us' ] + $unchanged );
    fire( 'shutdown' );
    assert_count( 1, $option . ' renamed' );
    if ( $GLOBALS['queries'] !== [] ) {
        throw new RuntimeException( $option . ' should be recognised without a database query.' );
    }
    $GLOBALS['options'] = $fixtureOptions;
}

// 有已發佈子頁面的上層頁面改網址：子頁面網址含上層 slug，清除全站。
request();
$GLOBALS['db']['children'][ $page->ID ] = [ 50 ];
fire( 'pre_post_update', $page->ID, [ 'post_name' => 'about-us' ] + $unchanged );
fire( 'shutdown' );
assert_count( 1, 'parent page with published children renamed' );
$GLOBALS['db'] = [];

// 選單連到的草稿發佈：發佈前不是公開文章，在儲存後比較公開狀態。
request();
$GLOBALS['db']['menu'] = [ $page->ID ];
$GLOBALS['posts'][ $page->ID ] = $draft;
fire( 'pre_post_update', $page->ID, $unchanged );
$GLOBALS['posts'][ $page->ID ] = $page;
fire( 'transition_post_status', 'publish', 'draft', $page );
fire( 'wp_after_insert_post', $page->ID, $page, true, $draft );
fire( 'shutdown' );
assert_count( 1, 'publishing a draft that a menu links to' );
$GLOBALS['posts'] = $fixturePosts;

// 新建立的文章（沒有變更前的文章）不可能已被引用，不查詢。
request();
$GLOBALS['db']['menu'] = [ $page->ID ];
fire( 'wp_after_insert_post', $page->ID, $page, false, null );
fire( 'shutdown' );
assert_count( 0, 'inserting a new post' );
assert_scoped( [ $pageUrls ], 'a new post stays scoped' );
if ( $GLOBALS['queries'] !== [] ) {
    throw new RuntimeException( 'A new post should not look up site-wide references.' );
}
$GLOBALS['db'] = [];

// 非階層類型（商品）改標題且沒有被引用：只查選單，維持逐頁清除。
request();
$retitledProduct = new WP_Post( $product->ID, 'product', 'publish', 0, 'linen-shirt', post_title: 'Linen shirt' );
fire( 'pre_post_update', $product->ID, [ 'post_title' => 'Linen shirt', 'post_name' => 'linen-shirt', 'post_parent' => 0, 'post_status' => 'publish' ] );
$GLOBALS['posts'][ $product->ID ] = $retitledProduct;
fire( 'wp_after_insert_post', $product->ID, $retitledProduct, true, $product );
fire( 'shutdown' );
assert_count( 0, 'product title change without site-wide references' );
assert_scoped( [ $productUrls ], 'product title change stays scoped' );
// 選單查一次，加上反查包含它的組合商品一次。
if ( count( $GLOBALS['queries'] ) !== 2 ) {
    throw new RuntimeException( 'A product title change should look up menu items and grouped products once each, got ' . json_encode( $GLOBALS['queries'] ) );
}
$GLOBALS['posts'] = $fixturePosts;

// ys_cache_post_is_global 可以把其他文章列為全站引用，也可以排除。
request();
$GLOBALS['filter_overrides']['ys_cache_post_is_global'] = static fn ( bool $global, WP_Post $post ): bool => $global || $post->ID === 21;
fire( 'pre_post_update', $product->ID, [ 'post_title' => 'Linen shirt', 'post_name' => 'linen-shirt', 'post_parent' => 0, 'post_status' => 'publish' ] );
fire( 'shutdown' );
assert_count( 1, 'ys_cache_post_is_global marks a product as site-wide' );

request();
$GLOBALS['db']['menu'] = [ $page->ID ];
$GLOBALS['filter_overrides']['ys_cache_post_is_global'] = static fn (): bool => false;
fire( 'pre_post_update', $page->ID, [ 'post_title' => 'About us' ] + $unchanged );
$GLOBALS['posts'][ $page->ID ] = $retitled;
fire( 'wp_after_insert_post', $retitled->ID, $retitled, true, $page );
fire( 'shutdown' );
assert_count( 0, 'ys_cache_post_is_global keeps a menu page scoped' );
assert_scoped( [ $pageUrls ], 'filtered menu page title change' );
$GLOBALS['posts'] = $fixturePosts;
$GLOBALS['db'] = [];

// 超過 300 個網址時改為全站清除；剛好 300 個仍逐頁清除。
foreach ( [ 299 => [ 0, 1 ], 300 => [ 1, 0 ] ] as $count => [ $global, $scopedCalls ] ) {
    request();
    for ( $i = 0; $i < $count; $i++ ) {
        $bulk = new WP_Post( 1000 + $i, 'page', 'publish', 0, 'bulk-' . $i );
        $GLOBALS['posts'][ $bulk->ID ] = $bulk;
        fire( 'wp_after_insert_post', $bulk->ID, $bulk, true, $bulk );
    }
    fire( 'shutdown' );
    assert_count( $global, $count . ' changed pages' );
    if ( count( $GLOBALS['scoped_purges'] ) !== $scopedCalls || ( $scopedCalls && count( $GLOBALS['scoped_purges'][0] ) !== $count + 1 ) ) {
        throw new RuntimeException( $count . ' changed pages: unexpected scoped purge ' . count( $GLOBALS['scoped_purges'] ) );
    }
}
$GLOBALS['posts'] = $fixturePosts;

// 大量變更（超過 300 篇）直接清除全站，不逐篇計算網址。
request();
for ( $i = 0; $i < 301; $i++ ) {
    $bulk = new WP_Post( 2000 + $i, 'product', 'publish', 0, 'bulk-' . $i );
    $GLOBALS['posts'][ $bulk->ID ] = $bulk;
    fire( 'transition_post_status', 'publish', 'draft', $bulk );
}
$GLOBALS['permalink_calls'] = 0;
fire( 'shutdown' );
assert_count( 1, 'bulk publish of 301 products' );
assert_why( 'many' );
if ( $GLOBALS['permalink_calls'] !== 0 ) {
    throw new RuntimeException( 'A bulk change should not compute every permalink at shutdown.' );
}
$GLOBALS['posts'] = $fixturePosts;

// 同一次請求裡有全站清除時，以全站為準。
request();
fire( 'wp_after_insert_post', $page->ID, $page, true, $page );
fire( 'updated_post_meta', 1, $product->ID, '_price' );
fire( 'updated_option', 'sidebars_widgets', [], [] );
fire( 'shutdown' );
assert_count( 1, 'global wins over page purges' );
assert_why( 'updated_option sidebars_widgets' );
assert_scoped( [], 'no page purge when the whole site is purged' );

// 沒有逐頁清除的回呼時，一般內容改為全站清除；只有庫存變更時維持不清除。
request( false );
fire( 'wp_after_insert_post', $page->ID, $page, true, $page );
fire( 'shutdown' );
assert_count( 1, 'scoped change without a page callback' );
request( false );
fire( 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
fire( 'shutdown' );
assert_count( 0, 'stock change without a page callback' );

// 庫存。
expect_stock_scoped( [ $productUrl ], 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
if ( $GLOBALS['catalog_term_queries'] ) {
    throw new RuntimeException( 'A stock amount change should not query catalog membership.' );
}
expect_stock_scoped( [ $productUrl ], 'woocommerce_variation_set_stock', new WC_Product( $variation->ID ) );
expect_stock_scoped( [ $productUrl ], 'woocommerce_updated_product_stock', $product->ID );
expect_stock_scoped( [ $productUrl ], 'updated_post_meta', 3, $variation->ID, '_stock' );
expect_stock_scoped( $availabilityUrls, 'woocommerce_product_set_stock_status', $product->ID, 'outofstock', new WC_Product( $product->ID ) );
expect_stock_scoped( $availabilityUrls, 'woocommerce_variation_set_stock_status', $variation->ID, 'instock', new WC_Product( $variation->ID ) );
expect_stock_scoped( $availabilityUrls, 'updated_post_meta', 3, $product->ID, '_stock_status' );
expect_stock_scoped( $availabilityUrls, 'added_term_relationship', $product->ID, 101, 'product_visibility' );
expect_stock_scoped( $availabilityUrls, 'deleted_term_relationships', $product->ID, [ 101 ], 'product_visibility' );
// WordPress 先觸發變更前的 add_term_relationship／delete_term_relationships，再觸發變更後的掛鉤：缺貨與補貨仍只是庫存變更
// （只能整站清除的 YS CLOUD 才不會每次缺貨或補貨就清全站）。
foreach ( [ [ 'add_term_relationship', 'added_term_relationship', 101 ], [ 'delete_term_relationships', 'deleted_term_relationships', [ 101 ] ] ] as [ $before, $after, $ids ] ) {
    request();
    fire( $before, $product->ID, $ids, 'product_visibility' );
    fire( $after, $product->ID, $ids, 'product_visibility' );
    fire( 'shutdown' );
    assert_count( 0, $before . ' then ' . $after . ' never purges the whole site' );
    assert_scoped( [ $availabilityUrls ], $before . ' then ' . $after . ' after shutdown' );
    assert_content( [ false ], $before . ' then ' . $after . ' is a stock-only change' );
}

// 有貨狀態改變：品牌（WooCommerce 9.6 起內建）與公開的商品屬性彙整也列出這個商品（含上層品牌），跟內容變更清的彙整一樣；
// 運送類別沒有前台彙整，不清。
$GLOBALS['terms'] += [
    13 => new WP_Term( 'product_brand', 13 ), 14 => new WP_Term( 'product_brand', 14 ),
    15 => new WP_Term( 'pa_color', 15 ), 16 => new WP_Term( 'product_shipping_class', 16 ),
];
$GLOBALS['extra_viewable'] = [ 'product_brand', 'pa_color' ];
$GLOBALS['extra_product_taxonomies'] = [ 'product_brand', 'pa_color', 'product_shipping_class' ];
$GLOBALS['catalog_term_ids'] = [ 9, 12, 13, 15, 16 ];
$GLOBALS['object_terms'][21] = [ 9, 12, 13, 15, 16 ];
$brandUrls = [ ...$availabilityUrls, ...urls( '/product_brand/13/', '/product_brand/14/', '/pa_color/15/' ) ];
expect_scoped( $brandUrls, 'wp_after_insert_post', $product->ID, $product, true, $product );
expect_stock_scoped( $brandUrls, 'woocommerce_product_set_stock_status', $product->ID, 'outofstock', new WC_Product( $product->ID ) );
expect_stock_scoped( $brandUrls, 'woocommerce_variation_set_stock_status', $variation->ID, 'instock', new WC_Product( $variation->ID ) );
expect_stock_scoped( $brandUrls, 'updated_post_meta', 3, $product->ID, '_stock_status' );
expect_stock_scoped( $brandUrls, 'added_term_relationship', $product->ID, 101, 'product_visibility' );
expect_stock_scoped( $brandUrls, 'deleted_term_relationships', $product->ID, [ 101 ], 'product_visibility' );
// 只改數量：仍只清商品頁，不查商品所屬的分類。
expect_stock_scoped( [ $productUrl ], 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
if ( $GLOBALS['catalog_term_queries'] ) {
    throw new RuntimeException( 'A stock amount change should not query brands or attributes.' );
}
// 同一次請求裡多次改變有貨狀態：分類只查一次。
request();
fire( 'woocommerce_product_set_stock_status', $product->ID, 'outofstock', new WC_Product( $product->ID ) );
fire( 'updated_post_meta', 3, $product->ID, '_stock_status' );
fire( 'woocommerce_variation_set_stock_status', $variation->ID, 'outofstock', new WC_Product( $variation->ID ) );
fire( 'shutdown' );
assert_scoped( [ $brandUrls ], 'repeated availability changes in one request' );
if ( $GLOBALS['catalog_term_queries'] !== [ [ $product->ID ] ] ) {
    throw new RuntimeException( 'Repeated availability changes should look up the catalog once: ' . json_encode( $GLOBALS['catalog_term_queries'] ) );
}
// 商品分類與標籤都不公開的商店：只清商品頁、首頁與商店頁。
$GLOBALS['hidden_taxonomies'] = [ 'product_cat', 'product_tag', 'product_brand', 'pa_color' ];
expect_stock_scoped( urls( '/product/linen-shirt/', '/', '/shop/' ), 'woocommerce_product_set_stock_status', $product->ID, 'outofstock', new WC_Product( $product->ID ) );
$GLOBALS['object_terms'][21] = [ 9, 12 ];
unset( $GLOBALS['extra_viewable'], $GLOBALS['extra_product_taxonomies'], $GLOBALS['catalog_term_ids'], $GLOBALS['hidden_taxonomies'],
    $GLOBALS['terms'][13], $GLOBALS['terms'][14], $GLOBALS['terms'][15], $GLOBALS['terms'][16] );

// 組合商品（grouped）頁列出子商品的名稱、價格、庫存與購買欄位，列表上的價格區間也由子商品算出；子商品沒有指向組合商品的欄位，
// 從組合商品的 _children 反查。50（公開）包含 21 與 30；51（草稿）包含 21；商品 1 只出現在 50 的陣列索引（i:1;），不是子商品。
// 頁面 10 也有 _children（別的外掛用了同名的 meta），52 的值壞了（不是陣列）：兩者都不是組合商品。
$GLOBALS['posts'] += [
    50 => new WP_Post( 50, 'product', 'publish', 0, 'gift-set' ),
    51 => new WP_Post( 51, 'product', 'draft', 0, 'draft-set' ),
    52 => new WP_Post( 52, 'product', 'publish', 0, 'broken-set' ),
    1 => new WP_Post( 1, 'product', 'publish', 0, 'one' ),
];
$GLOBALS['db']['grouped'] = [ 50 => [ 21, 30 ], 51 => [ 21 ], 10 => [ 21 ], 52 => 'i:21;' ];
$setUrl = home_url( '/product/gift-set/' );
// 內容變更（價格、名稱、變體價格）：組合商品比照一般商品清除（商品頁與它出現的列表）。
expect_scoped( [ ...$productUrls, $setUrl ], 'updated_post_meta', 1, $product->ID, '_price' );
expect_scoped( [ ...$productUrls, $setUrl ], 'wp_after_insert_post', $product->ID, $product, true, $product );
expect_scoped( [ ...$productUrls, $setUrl ], 'updated_post_meta', 1, $variation->ID, '_price' );
// 直接永久刪除已發佈的子商品（REST API 強制刪除、WP-CLI --force）：組合商品頁還列著它。
expect_scoped( [ ...$productUrls, $setUrl ], 'before_delete_post', $product->ID, $product );
// 只改數量：組合商品頁的庫存欄位，維持只有庫存的變更。
expect_stock_scoped( [ $productUrl, $setUrl ], 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
expect_stock_scoped( [ $productUrl, $setUrl ], 'woocommerce_variation_set_stock', new WC_Product( $variation->ID ) );
// 有貨狀態改變：組合商品也清它出現的列表（「隱藏缺貨商品」時列表上的價格區間只算有貨的子商品）。
expect_stock_scoped( [ $productUrl, $setUrl, ...array_slice( $availabilityUrls, 1 ) ], 'woocommerce_product_set_stock_status', $product->ID, 'outofstock', new WC_Product( $product->ID ) );
if ( $GLOBALS['catalog_term_queries'] !== [ [ $product->ID, 50 ] ] ) {
    throw new RuntimeException( 'A child availability change should purge the grouped product listings too: ' . json_encode( $GLOBALS['catalog_term_queries'] ) );
}
// 同一次請求先改有貨狀態、再只改數量：組合商品出現的列表仍要清。
request();
fire( 'woocommerce_product_set_stock_status', $product->ID, 'outofstock', new WC_Product( $product->ID ) );
fire( 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
fire( 'shutdown' );
if ( $GLOBALS['catalog_term_queries'] !== [ [ $product->ID, 50 ] ] ) {
    throw new RuntimeException( 'A later quantity change keeps the grouped product listings: ' . json_encode( $GLOBALS['catalog_term_queries'] ) );
}
// 陣列索引不是子商品。
expect_stock_scoped( urls( '/product/one/' ), 'woocommerce_product_set_stock', new WC_Product( 1 ) );
// 同一個商品在一次請求裡只反查一次。
request();
fire( 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
fire( 'woocommerce_product_set_stock_status', $product->ID, 'outofstock', new WC_Product( $product->ID ) );
fire( 'updated_post_meta', 1, $product->ID, '_price' );
fire( 'wp_after_insert_post', $product->ID, $product, true, $product );
fire( 'shutdown' );
if ( count( $GLOBALS['queries'] ) !== 1 ) {
    throw new RuntimeException( 'Grouped products should be looked up once per product and request, got ' . json_encode( $GLOBALS['queries'] ) );
}
// 已確定清除全站時不再反查。
request();
fire( 'switch_theme' );
fire( 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
fire( 'updated_post_meta', 1, $product->ID, '_price' );
fire( 'shutdown' );
assert_count( 1, 'grouped lookups after a site-wide purge' );
if ( $GLOBALS['queries'] !== [] ) {
    throw new RuntimeException( 'No grouped product lookup once the whole site is purged: ' . json_encode( $GLOBALS['queries'] ) );
}
// 一個商品被超過 100 個組合商品包含：改為清除全站；剛好 100 個仍逐頁清除。
foreach ( [ 100 => [ 0, 1 ], 101 => [ 1, 0 ] ] as $count => [ $global, $scopedCalls ] ) {
    request();
    $GLOBALS['db']['grouped'] = [];
    for ( $i = 0; $i < $count; $i++ ) {
        $GLOBALS['posts'][ 4000 + $i ] = new WP_Post( 4000 + $i, 'product', 'publish', 0, 'set-' . $i );
        $GLOBALS['db']['grouped'][ 4000 + $i ] = [ 21 ];
    }
    fire( 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
    fire( 'shutdown' );
    assert_count( $global, $count . ' grouped products contain the product' );
    if ( $global ) {
        assert_why( 'woocommerce_product_set_stock product 21' );
    }
    if ( count( $GLOBALS['scoped_purges'] ) !== $scopedCalls || ( $scopedCalls && count( $GLOBALS['scoped_purges'][0] ) !== $count + 1 ) ) {
        throw new RuntimeException( $count . ' grouped products contain the product: unexpected scoped purge ' . json_encode( $GLOBALS['scoped_purges'] ) );
    }
}
$GLOBALS['posts'] = $fixturePosts;
$GLOBALS['db'] = [];

// 只註冊給使用者的分類法：使用者 ID 與文章相同時不記下、也不清除那篇文章。
request();
$GLOBALS['permalink_calls'] = 0;
fire( 'add_term_relationship', $page->ID, 50, 'department' );
fire( 'added_term_relationship', $page->ID, 50, 'department' );
fire( 'shutdown' );
assert_count( 0, 'a user taxonomy does not purge the site' );
assert_scoped( [], 'a user taxonomy does not purge the post with the same ID' );
if ( $GLOBALS['permalink_calls'] !== 0 ) {
    throw new RuntimeException( 'A user taxonomy should not compute the permalink of the post with the same ID.' );
}

// 刪除分類：pre_delete_term 先標記全站清除，WordPress 逐篇改指派分類時不再計算固定網址。
request();
$GLOBALS['permalink_calls'] = 0;
fire( 'pre_delete_term', 2, 'category' );
fire( 'delete_term_relationships', $news->ID, [ 2 ], 'category' );
fire( 'add_term_relationship', $news->ID, 6, 'category' );
fire( 'deleted_term_relationships', $news->ID, [ 2 ], 'category' );
fire( 'added_term_relationship', $news->ID, 6, 'category' );
fire( 'delete_term', 2, 2, 'category' );
fire( 'shutdown' );
assert_count( 1, 'deleting a category' );
assert_scoped( [], 'deleting a category purges the whole site only' );
if ( $GLOBALS['permalink_calls'] !== 0 ) {
    throw new RuntimeException( 'Deleting a category should not compute the permalink of every post in it: ' . $GLOBALS['permalink_calls'] );
}

// 公開但不公開查詢的分類法（Custom Post Type Permalinks 等以它組固定網址）：換分類前的固定網址照樣記下並清除。
request();
$oldNewsUrl = get_permalink( $news );
fire( 'delete_term_relationships', $news->ID, [ 70 ], 'series' );
$news->post_name = 'series-' . $newsSlug;
fire( 'deleted_term_relationships', $news->ID, [ 70 ], 'series' );
fire( 'shutdown' );
$news->post_name = $newsSlug;
if ( ! in_array( $oldNewsUrl, $GLOBALS['scoped_purges'][0] ?? [], true ) ) {
    throw new RuntimeException( 'A taxonomy that is public but not publicly queryable still clears the permalink before the change: ' . json_encode( $GLOBALS['scoped_purges'], JSON_UNESCAPED_SLASHES ) );
}

// 不公開的內容（回收桶、草稿）的分類變更不記、也不算進 300 篇：清空回收桶、自動刪除回收桶不會清除全站。
request();
$GLOBALS['permalink_calls'] = 0;
for ( $i = 0; $i < 320; $i++ ) {
    $trashed = new WP_Post( 4000 + $i, 'post', 'trash', 0, 'trashed-' . $i );
    $GLOBALS['posts'][ $trashed->ID ] = $trashed;
    fire( 'delete_term_relationships', $trashed->ID, [ 2 ], 'category' );
}
fire( 'shutdown' );
assert_count( 0, 'category changes on 320 trashed posts' );
if ( $GLOBALS['permalink_calls'] !== 0 ) {
    throw new RuntimeException( 'Trashed posts should not compute permalinks: ' . $GLOBALS['permalink_calls'] );
}
$GLOBALS['posts'] = $fixturePosts;

// 超過 300 篇換分類（批次編輯、匯入）：改為清除全站，最多計算 300 個固定網址。
request();
$GLOBALS['permalink_calls'] = 0;
for ( $i = 0; $i < 320; $i++ ) {
    $bulk = new WP_Post( 3000 + $i, 'post', 'publish', 0, 'moved-' . $i );
    $GLOBALS['posts'][ $bulk->ID ] = $bulk;
    fire( 'add_term_relationship', $bulk->ID, 6, 'category' );
}
fire( 'shutdown' );
assert_count( 1, 'category changes on 320 posts' );
assert_why( 'many' );
if ( $GLOBALS['permalink_calls'] > 300 ) {
    throw new RuntimeException( 'Category changes on many posts should stop computing permalinks: ' . $GLOBALS['permalink_calls'] );
}
$GLOBALS['posts'] = $fixturePosts;

request();
fire( 'woocommerce_variation_set_stock', new WC_Product( $variation->ID ) );
add_action( 'shutdown', static function () use ( $product ): void {
    foreach ( [ '_price', '_sale_price', '_regular_price' ] as $metaKey ) {
        fire( 'deleted_post_meta', [ 1 ], $product->ID, $metaKey );
    }
    fire( 'added_post_meta', 2, $product->ID, '_price' );
    fire( 'woocommerce_updated_product_price', $product->ID );
}, 10, 0 );
fire( 'shutdown' );
assert_count( 0, 'deferred Woo parent price rebuild after variation stock write' );
assert_scoped( [ [ $productUrl ] ], 'derived parent price changes remain scoped' );
assert_content( [ false ], 'derived parent prices are part of the stock change' );

request();
fire( 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
fire( 'updated_post_meta', 2, $product->ID, '_price' );
fire( 'shutdown' );
assert_count( 0, 'explicit price edit on a product with a stock change' );
assert_scoped( [ $productUrls ], 'explicit price edit purges the product, its catalog pages and the stock page' );

request();
fire( 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
add_action( 'shutdown', static function () use ( $product ): void {
    fire( 'updated_post_meta', 2, $product->ID, '_price' );
}, 10, 0 );
fire( 'shutdown' );
assert_count( 0, 'shutdown price edit without a Woo sync signal' );
assert_scoped( [ $productUrls ], 'an unsynchronized shutdown price edit is treated as a real price change' );
assert_content( [ true ], 'an unsynchronized price edit is a content change' );

request();
fire( 'woocommerce_updated_product_stock', $product->ID );
fire( 'woocommerce_variation_set_stock', new WC_Product( $variation->ID ) );
fire( 'updated_post_meta', 3, $product->ID, '_stock_status' );
fire( 'deleted_term_relationships', $product->ID, [ 101 ], 'product_visibility' );
fire( 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
fire( 'shutdown' );
fire( 'shutdown' );
assert_count( 0, 'combined stock signals' );
assert_scoped( [ $availabilityUrls ], 'combined stock changes and duplicate shutdown' );
assert_content( [ false ], 'combined stock changes stay stock-only' );
if ( $GLOBALS['catalog_term_queries'] !== [ [ $product->ID ] ] ) {
    throw new RuntimeException( 'Catalog membership should be loaded once for stock status changes.' );
}

request();
fire( 'wp_after_insert_post', $page->ID, $page, true, $page );
fire( 'updated_post_meta', 1, $page->ID, '_thumbnail_id' );
fire( 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
fire( 'shutdown' );
fire( 'shutdown' );
assert_count( 0, 'content and stock changes together' );
assert_scoped( [ [ ...$pageUrls, $productUrl ] ], 'content edits and stock changes are purged together once' );
assert_content( [ true ], 'content edits mark a mixed batch as content' );

request();
fire( 'wp_after_insert_post', $page->ID, $page, true, $page );
fire( 'updated_post_meta', 1, $page->ID, '_thumbnail_id' );
fire( 'deleted_option', 'widget_block' );
fire( 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
fire( 'shutdown' );
fire( 'shutdown' );
assert_count( 1, 'duplicate mutations and shutdown' );
assert_scoped( [], 'a site-wide change subsumes simultaneous stock changes' );

// Woo CRUD 只改 meta（REST API、CSV 匯入）不經 wp_update_post()：比照一般商品儲存清除，變體清所屬商品。
request();
fire( 'woocommerce_before_product_object_save', new WC_Product( $product->ID, [ 'sku' => 'LS-01', 'weight' => '0.3' ] ) );
fire( 'woocommerce_update_product', $product->ID, new WC_Product( $product->ID ) );
fire( 'shutdown' );
assert_count( 0, 'meta-only product save' );
assert_scoped( [ $productUrls ], 'meta-only product save purges the product like a normal save' );
assert_content( [ true ], 'meta-only product save is a content change' );

request();
fire( 'woocommerce_before_product_object_save', new WC_Product( $variation->ID, [ 'weight' => '0.3', 'stock_quantity' => 3 ] ) );
fire( 'woocommerce_update_product_variation', $variation->ID, new WC_Product( $variation->ID ) );
fire( 'shutdown' );
assert_count( 0, 'meta-only variation save' );
assert_scoped( [ $productUrls ], 'meta-only variation save purges its product' );
assert_content( [ true ], 'a variation save with content fields is a content change' );

expect_scoped( $productUrls, 'woocommerce_new_product', $product->ID, new WC_Product( $product->ID ) );

// wc_update_product_stock() 扣庫存後也會儲存商品（沒有欄位變更）：維持只清商品頁的庫存範圍。
request();
fire( 'woocommerce_before_product_object_save', new WC_Product( $product->ID ) );
fire( 'woocommerce_update_product', $product->ID, new WC_Product( $product->ID ) );
fire( 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
fire( 'shutdown' );
assert_count( 0, 'checkout stock reduction' );
assert_scoped( [ [ $productUrl ] ], 'checkout stock reduction purges only the product' );
assert_content( [ false ], 'checkout stock reduction stays stock-only' );

// REST API 或庫存同步只改數量與狀態，Woo 在 shutdown 同步可變商品的庫存狀態並儲存：維持庫存範圍。
request();
fire( 'woocommerce_before_product_object_save', new WC_Product( $variation->ID, [ 'stock_quantity' => 0, 'stock_status' => 'outofstock' ] ) );
fire( 'updated_post_meta', 5, $variation->ID, '_stock', '0' );
fire( 'updated_post_meta', 6, $variation->ID, '_stock_status', 'outofstock' );
fire( 'woocommerce_variation_set_stock', new WC_Product( $variation->ID ) );
fire( 'woocommerce_variation_set_stock_status', $variation->ID, 'outofstock', new WC_Product( $variation->ID ) );
fire( 'woocommerce_update_product_variation', $variation->ID, new WC_Product( $variation->ID ) );
add_action( 'shutdown', static function () use ( $product ): void {
    fire( 'woocommerce_before_product_object_save', new WC_Product( $product->ID, [ 'stock_status' => 'outofstock' ] ) );
    fire( 'woocommerce_update_product', $product->ID, new WC_Product( $product->ID ) );
}, 10, 0 );
fire( 'shutdown' );
assert_count( 0, 'stock sync through CRUD saves' );
assert_scoped( [ $availabilityUrls ], 'stock sync through CRUD saves keeps the availability scope' );
assert_content( [ false ], 'stock sync through CRUD saves stays stock-only' );

request();
fire( 'clean_post_cache', $page->ID, $page );
fire( 'wp_after_insert_post', $draft->ID, $draft, true, $draft );
fire( 'wp_after_insert_post', $revision->ID, $revision, false, null );
fire( 'wp_after_insert_post', $private->ID, $private, false, null );
fire( 'wp_after_insert_post', $order->ID, $order, true, $order );
fire( 'wp_after_insert_post', $media->ID, $media, true, $media );
fire( 'transition_post_status', 'publish', 'publish', $page );
fire( 'transition_post_status', 'draft', 'auto-draft', $productDraft );
fire( 'before_delete_post', $private->ID, $private );
fire( 'updated_post_meta', 1, $page->ID, 'product_view_count' );
fire( 'updated_post_meta', 1, $productDraft->ID, '_price' );
fire( 'wp_insert_comment', 2, $GLOBALS['comments'][2] );
fire( 'wp_insert_comment', 3, $GLOBALS['comments'][3] );
fire( 'edit_comment', 2 );
fire( 'added_term_relationship', $page->ID, 2, 'user_group' );
fire( 'added_term_relationship', $productDraft->ID, 9, 'product_cat' );
fire( 'updated_term_meta', 3, 9, 'product_count_product_cat' );
fire( 'updated_option', 'cron' );
fire( 'ys_ec_cart_updated', 9 );
fire( 'woocommerce_updated_product_stock', $productDraft->ID );
fire( 'woocommerce_product_set_stock', new WC_Product( $productDraft->ID ) );
fire( 'woocommerce_variation_set_stock', new WC_Product( $privateVariation->ID ) );
fire( 'woocommerce_product_set_stock_status', 0, 'outofstock', new WC_Product( 0 ) );
fire( 'updated_post_meta', 3, $productDraft->ID, '_stock_status' );
fire( 'woocommerce_before_product_object_save', new WC_Product( $productDraft->ID, [ 'sku' => 'CS-01' ] ) );
fire( 'woocommerce_update_product', $productDraft->ID, new WC_Product( $productDraft->ID ) );
fire( 'woocommerce_before_product_object_save', new WC_Product( $privateVariation->ID, [ 'weight' => '1' ] ) );
fire( 'woocommerce_update_product_variation', $privateVariation->ID, new WC_Product( $privateVariation->ID ) );
fire( 'woocommerce_new_product', $productDraft->ID, new WC_Product( $productDraft->ID ) );
fire( 'updated_option', 'trp_machine_translated_characters', 10, 20 );
fire( 'updated_option', 'trp_db_stored_data', [], [ 'count' => 1 ] );
fire( 'shutdown' );
assert_count( 0, 'unpublished, administrative, view and cart writes' );
assert_scoped( [], 'unpublished stock' );

// 上一篇／下一篇（選項 A）。替身 get_adjacent_post() 只從 adjacent_pool 找候選；前面的測試沒有設定，等於沒有鄰居。
// 前後文章的網址在本身的網址之後另送一批（第二次呼叫逐頁清除的回呼）。
$GLOBALS['options'] = $fixtureOptions;
$GLOBALS['db'] = [];
unset( $GLOBALS['post'] );
$adjacentPosts = [
    501 => new WP_Post( 501, 'post', 'publish', 0, 'alpha', 3, '2026-09-01 09:00:00' ),
    502 => new WP_Post( 502, 'post', 'publish', 0, 'bravo', 3, '2026-09-10 09:00:00' ),
    503 => new WP_Post( 503, 'post', 'publish', 0, 'charlie', 3, '2026-10-05 09:00:00' ),
    504 => new WP_Post( 504, 'post', 'publish', 0, 'delta', 3, '2026-11-22 09:00:00' ),
    505 => new WP_Post( 505, 'post', 'private', 0, 'secret', 3, '2026-11-21 09:00:00' ),
    506 => new WP_Post( 506, 'post', 'publish', 0, 'echo', 3, '2026-11-28 09:00:00' ),
    507 => new WP_Post( 507, 'post', 'publish', 0, 'hotel', 3, '2026-11-10 09:00:00' ),
    508 => new WP_Post( 508, 'post', 'publish', 0, 'india', 3, '2026-11-21 12:00:00' ),
];
$soaps = [];
foreach ( [ 601 => 'a', 602 => 'b', 603 => 'c', 604 => 'd', 605 => 'e' ] as $id => $letter ) {
    $soaps[ $id ] = new WP_Post( $id, 'product', 'publish', 0, 'soap-' . $letter, 0, sprintf( '2026-08-%02d 10:00:00', $id - 600 ) );
}
$adjacentTerms = [ 501 => [ 2, 6 ], 502 => [ 5 ], 503 => [ 2 ], 504 => [ 2, 6 ], 505 => [ 5 ], 506 => [ 5 ], 507 => [ 4 ], 508 => [ 4 ],
    601 => [ 9 ], 602 => [ 11 ], 603 => [ 9 ], 604 => [ 11 ], 605 => [ 9 ] ];
$adjacentReset = static function () use ( $fixturePosts, $adjacentPosts, $soaps, $adjacentTerms ): void {
    $GLOBALS['posts'] = $fixturePosts + $adjacentPosts + $soaps;
    $GLOBALS['object_terms'] = [ 12 => [ 5, 6 ], 21 => [ 9, 12 ] ] + $adjacentTerms;
    $GLOBALS['adjacent_pool'] = [ 501, 502, 503, 507, 12, 505, 508, 504, 506, 601, 602, 603, 604, 605 ];
};
$newsTitled = new WP_Post( 12, 'post', 'publish', 0, 'news', 3, '2026-11-20 08:00:00', 'News!' );
$newsData = [ 'post_title' => '', 'post_name' => 'news', 'post_parent' => 0, 'post_status' => 'publish', 'post_type' => 'post', 'post_date' => '2026-11-20 08:00:00' ];
$soapTitled = new WP_Post( 603, 'product', 'publish', 0, 'soap-c', 0, '2026-08-03 10:00:00', 'Soap C' );
$soapUrls = urls( '/product/soap-c/', '/', '/shop/', '/product_cat/9/', '/product_cat/11/' );
// news（11-20，分類 5）的前後篇：不限分類是 hotel 與 india（私密的 secret 不算），分類 5 是 bravo 與 echo。
$newsNeighbours = urls( '/blog/hotel/', '/blog/india/', '/blog/bravo/', '/blog/echo/' );
$retitle = static function ( WP_Post $before, WP_Post $after ): void {
    fire( 'pre_post_update', $before->ID, [ 'post_title' => $after->post_title, 'post_name' => $before->post_name, 'post_parent' => $before->post_parent,
        'post_status' => 'publish', 'post_type' => $before->post_type, 'post_date' => $before->post_date ] );
    $GLOBALS['posts'][ $after->ID ] = $after;
    fire( 'wp_after_insert_post', $after->ID, $after, true, $before );
};
// 依核心的順序把 news 移到回收桶（見前面的回收桶測試）：先改網址，再觸發 pre_post_update，最後 wp_after_insert_post 帶著變更前的文章。
// wp_trash_post() 不移除分類關係（post.php:4084-4156）。回傳 pre_post_update 時讀到的文章（物件快取裡的那一份）。
$trashNews = static function (): WP_Post {
    $before = $GLOBALS['posts'][12];
    $suffixed = clone $before;
    $suffixed->post_name = 'news__trashed';
    $GLOBALS['posts'][12] = $suffixed;
    fire( 'pre_post_update', 12, [ 'post_name' => 'news__trashed', 'post_parent' => 0, 'post_status' => 'trash' ] );
    $trashed = clone $suffixed;
    $trashed->post_status = 'trash';
    $GLOBALS['posts'][12] = $trashed;
    fire( 'transition_post_status', 'trash', 'publish', $trashed );
    fire( 'wp_after_insert_post', 12, $trashed, true, $before );
    return $suffixed;
};
// 同一組步驟跑兩次：沒有候選時的網址（基準），以及有候選時另送的前後篇（第二批）。
$scenario = static function ( callable $steps, array $neighbours, string $label ) use ( $adjacentReset ): void {
    $adjacentReset();
    unset( $GLOBALS['adjacent_pool'] );
    request();
    $steps();
    fire( 'shutdown' );
    $baseline = $GLOBALS['scoped_purges'];
    $adjacentReset();
    request();
    $steps();
    fire( 'shutdown' );
    assert_count( 0, $label );
    assert_scoped( [ ...$baseline, $neighbours ], $label );
    assert_content( [ true, true ], $label );
    assert_clean( $label );
};
$save = static function ( WP_Post $before, WP_Post $after, array $data ): void {
    fire( 'pre_post_update', $before->ID, $data + [ 'post_title' => $before->post_title, 'post_name' => $before->post_name, 'post_parent' => $before->post_parent,
        'post_status' => 'publish', 'post_type' => $before->post_type, 'post_date' => $before->post_date ] );
    $GLOBALS['posts'][ $after->ID ] = $after;
};
// 一串連續的文章（沒有分類，每篇只查不限分類的 2 次）：$prefix-編號，日期依編號排在 1 月（比其他候選都早）。
$chain = static function ( string $prefix, int $first, int $count ): array {
    $posts = [];
    for ( $i = 0; $i < $count; $i++ ) {
        $id = $first + $i;
        $posts[ $id ] = new WP_Post( $id, 'post', 'publish', 0, $prefix . '-' . $id, 0, sprintf( '2026-01-%02d %02d:%02d:00', 1 + intdiv( $i, 60 ), 8 + intdiv( $i % 60, 10 ), $i % 10 ) );
    }
    return $posts;
};

// A1 改標題（登入者存檔）：依訪客視角（私密文章不算）清不限分類與同分類的前後篇，另送一批；暫時的篩選器都移除。
$adjacentReset();
request();
$GLOBALS['logged_in'] = true;
$retitle( $news, $newsTitled );
fire( 'shutdown' );
assert_count( 0, 'title change of a post' );
assert_scoped( [ $newsUrls, $newsNeighbours ], 'a title change clears the published neighbours, plain and in its category, as visitors see them' );
assert_content( [ true, true ], 'neighbours are a content change' );
if ( $GLOBALS['adjacent_calls'] !== [ [ 12, 'previous', null, [] ], [ 12, 'next', null, [] ], [ 12, 'previous', 'category', [ 5 ] ], [ 12, 'next', 'category', [ 5 ] ] ] ) {
    throw new RuntimeException( 'title change: unexpected lookups ' . json_encode( $GLOBALS['adjacent_calls'] ) );
}
assert_clean( 'title change' );

// A2 只改內文：前後篇的連結沒變，不查詢。
$adjacentReset();
request();
fire( 'pre_post_update', $news->ID, [ 'post_content' => 'Updated copy' ] + $newsData );
fire( 'wp_after_insert_post', $news->ID, $news, true, $news );
fire( 'shutdown' );
assert_scoped( [ $newsUrls ], 'a content edit clears no neighbours' );
assert_lookups( 0, 'a content edit looks up no neighbours' );

// A3 移到回收桶：變更前的前後篇（以變更前記下的分類查）。
$adjacentReset();
request();
$trashNews();
fire( 'shutdown' );
assert_scoped( [ $trashedNewsUrls, $newsNeighbours ], 'trashing clears the neighbours of the published position' );
assert_lookups( 4, 'trashing' );

// A4 排程文章上線（WP-Cron，沒有 pre_post_update）：變更後的前後篇。
$adjacentReset();
$foxtrot = new WP_Post( 509, 'post', 'publish', 0, 'foxtrot', 3, '2026-11-24 09:00:00' );
$GLOBALS['posts'][509] = $foxtrot;
$GLOBALS['object_terms'][509] = [ 2 ];
$foxtrotUrls = urls( '/blog/foxtrot/', '/', '/blog/', '/author/3/', '/2026/', '/2026/11/', '/2026/11/24/', '/category/2/' );
request();
fire( 'transition_post_status', 'publish', 'future', $foxtrot );
fire( 'shutdown' );
assert_scoped( [ $foxtrotUrls, urls( '/blog/delta/', '/blog/echo/' ) ], 'a scheduled post going live clears its new neighbours' );
assert_lookups( 4, 'scheduled publish' );
assert_clean( 'scheduled publish' );

// A5 改日期（完整流程）：新舊位置的前後篇都清，加上舊日期的彙整。新位置（09-05）與舊位置（11-20）在同一條線上：先查不限分類的
// 兩端，也就是新位置的上一篇 alpha、舊位置的下一篇 india；再輪流查其餘的不限分類查詢（舊位置的上一篇 hotel、新位置的下一篇 bravo）
// 與分類 5 的兩端（新位置之前沒有，舊位置之後是 echo）；分類 5 其餘的查詢只查到 bravo。
$adjacentReset();
request();
fire( 'pre_post_update', $news->ID, [ 'post_date' => '2026-09-05 09:00:00' ] + $newsData );
$GLOBALS['posts'][12] = $redated;
fire( 'transition_post_status', 'publish', 'publish', $redated );
fire( 'wp_after_insert_post', $redated->ID, $redated, true, $news );
fire( 'shutdown' );
assert_scoped( [ [ ...$newsUrls, ...urls( '/2026/09/', '/2026/09/05/' ) ], urls( '/blog/alpha/', '/blog/india/', '/blog/hotel/', '/blog/bravo/', '/blog/echo/' ) ],
    're-dating clears the old and new neighbours and the old date archives' );
assert_lookups( 8, 're-dating' );

// A6 只換分類（5 → 2）：只查移出與加入的分類，不查不限分類的前後篇。
$adjacentReset();
request();
fire( 'add_term_relationship', $news->ID, 2, 'category' );
$GLOBALS['object_terms'][12] = [ 2, 6 ];
fire( 'added_term_relationship', $news->ID, 2, 'category' );
fire( 'delete_term_relationships', $news->ID, [ 5 ], 'category' );
fire( 'deleted_term_relationships', $news->ID, [ 5 ], 'category' );
fire( 'shutdown' );
assert_scoped( [ urls( '/blog/news/', '/', '/blog/', '/author/3/', '/2026/', '/2026/11/', '/2026/11/20/', '/category/2/', '/post_tag/6/', '/category/5/', '/category/4/' ),
    urls( '/blog/bravo/', '/blog/echo/', '/blog/charlie/', '/blog/delta/' ) ], 'moving to another category clears the neighbours in the old and the new category only' );
if ( $GLOBALS['adjacent_calls'] !== [ [ 12, 'previous', 'category', [ 5 ] ], [ 12, 'next', 'category', [ 5 ] ], [ 12, 'previous', 'category', [ 2 ] ], [ 12, 'next', 'category', [ 2 ] ] ] ) {
    throw new RuntimeException( 'category change: unexpected lookups ' . json_encode( $GLOBALS['adjacent_calls'] ) );
}

// A7 換精選圖片（只寫 meta）：前後篇顯示它的縮圖。
$adjacentReset();
request();
fire( 'updated_post_meta', 1, $news->ID, '_thumbnail_id', 77 );
fire( 'shutdown' );
assert_scoped( [ $newsUrls, $newsNeighbours ], 'a new featured image clears the neighbours that show it' );
// 編輯畫面儲存時一起換精選圖片（wp_insert_post() 在 pre_post_update 之後寫 _thumbnail_id，post.php:5135-5153）：位置沒變，仍要清。
$adjacentReset();
request();
fire( 'pre_post_update', $news->ID, $newsData );
fire( 'updated_post_meta', 1, $news->ID, '_thumbnail_id', 77 );
fire( 'wp_after_insert_post', $news->ID, $news, true, $news );
fire( 'shutdown' );
assert_scoped( [ $newsUrls, $newsNeighbours ], 'a featured image saved with the post clears the neighbours' );

// A8 永久刪除：before_delete_post 時記下位置，deleted_post 不再覆寫。
$adjacentReset();
request();
fire( 'before_delete_post', $news->ID, $news );
// wp_delete_post() 在兩個掛鉤之間移除分類關係（post.php:3887、3892、3996）。
$GLOBALS['object_terms'][12] = [];
unset( $GLOBALS['posts'][12] );
fire( 'deleted_post', $news->ID, $news );
fire( 'shutdown' );
assert_scoped( [ $newsUrls, $newsNeighbours ], 'deleting a published post clears its neighbours' );
assert_lookups( 4, 'deleting' );

// A9 商品改名稱：不限分類與同商品分類的前後商品；只有庫存的變更不查。
$adjacentReset();
request();
$retitle( $soaps[603], $soapTitled );
fire( 'shutdown' );
assert_scoped( [ $soapUrls, urls( '/product/soap-b/', '/product/soap-d/', '/product/soap-a/', '/product/soap-e/' ) ],
    'a product title change clears its neighbours, plain and in its product category' );
$adjacentReset();
request();
fire( 'woocommerce_product_set_stock_status', 603, 'outofstock', new WC_Product( 603 ) );
fire( 'updated_post_meta', 3, 603, '_stock_status' );
fire( 'shutdown' );
assert_lookups( 0, 'a stock change looks up no neighbours' );
assert_content( [ false ], 'a stock change stays stock-only' );

// A10 預設只有文章與商品：頁面與自訂文章類型（tome）不查；ys_cache_purge_adjacent 可以開啟。
$pagesFixture = [
    511 => new WP_Post( 511, 'page', 'publish', 0, 'alpha-page', 0, '2026-07-01 09:00:00' ),
    512 => new WP_Post( 512, 'page', 'publish', 0, 'beta-page', 0, '2026-07-02 09:00:00' ),
    513 => new WP_Post( 513, 'page', 'publish', 0, 'gamma-page', 0, '2026-07-03 09:00:00' ),
    521 => new WP_Post( 521, 'tome', 'publish', 0, 'tome-a', 0, '2026-07-01 09:00:00' ),
    522 => new WP_Post( 522, 'tome', 'publish', 0, 'tome-b', 0, '2026-07-02 09:00:00' ),
    523 => new WP_Post( 523, 'tome', 'publish', 0, 'tome-c', 0, '2026-07-03 09:00:00' ),
];
foreach ( [ false, true ] as $enabled ) {
    $adjacentReset();
    $GLOBALS['posts'] += $pagesFixture;
    $GLOBALS['adjacent_pool'] = array_keys( $pagesFixture );
    request();
    if ( $enabled ) {
        $GLOBALS['filter_overrides']['ys_cache_purge_adjacent'] = static fn ( bool $purge, WP_Post $post ): bool => $purge || in_array( $post->post_type, [ 'page', 'tome' ], true );
    }
    $retitle( $pagesFixture[512], new WP_Post( 512, 'page', 'publish', 0, 'beta-page', 0, '2026-07-02 09:00:00', 'Beta' ) );
    $retitle( $pagesFixture[522], new WP_Post( 522, 'tome', 'publish', 0, 'tome-b', 0, '2026-07-02 09:00:00', 'Tome B' ) );
    fire( 'shutdown' );
    $base = urls( '/beta-page/', '/', '/tomes/tome-b/' );
    assert_scoped( $enabled ? [ $base, urls( '/alpha-page/', '/gamma-page/', '/tomes/tome-a/', '/tomes/tome-c/' ) ] : [ $base ],
        $enabled ? 'ys_cache_purge_adjacent turns neighbours on for pages and other types' : 'pages and other types have no neighbours by default' );
    assert_lookups( $enabled ? 4 : 0, 'page and tome neighbours' );
}

// A11 ys_cache_adjacent_taxonomies：改用標籤；沒有註冊給這個類型、不公開或不是字串的分類法丟掉，重複的只算一次。
$adjacentReset();
// 文章被錯誤地指派了商品分類（wp_set_object_terms() 不檢查文章類型）：沒有註冊給文章的分類法照樣丟掉。
$GLOBALS['object_terms'][12] = [ 5, 6, 9 ];
request();
$GLOBALS['filter_overrides']['ys_cache_adjacent_taxonomies'] = static fn ( array $taxonomies, string $type ): array
    => $type === 'post' ? [ 'post_tag', 'post_tag', 'product_cat', 'language', 42 ] : $taxonomies;
$retitle( $news, $newsTitled );
fire( 'shutdown' );
assert_scoped( [ $newsUrls, urls( '/blog/hotel/', '/blog/india/', '/blog/alpha/', '/blog/delta/' ) ], 'ys_cache_adjacent_taxonomies replaces categories with tags' );
assert_lookups( 4, 'tag neighbours' );

// A13 REST 發佈草稿：分類在發佈之後才寫入，那時記下的不是請求開始時的已發佈位置，只查變更後。
$adjacentReset();
$foxtrotDraft = new WP_Post( 509, 'post', 'draft', 0, 'foxtrot', 3, '2026-11-24 09:00:00' );
$GLOBALS['posts'][509] = $foxtrotDraft;
$GLOBALS['object_terms'][509] = [];
request();
fire( 'pre_post_update', 509, [ 'post_status' => 'publish', 'post_name' => 'foxtrot', 'post_parent' => 0, 'post_date' => '2026-11-24 09:00:00' ] );
$GLOBALS['posts'][509] = $foxtrot;
fire( 'transition_post_status', 'publish', 'draft', $foxtrot );
// REST 在 wp_update_post() 之後才寫分類（class-wp-rest-posts-controller.php:980、1018）：這時文章已經是 publish。
fire( 'add_term_relationship', 509, 2, 'category' );
$GLOBALS['object_terms'][509] = [ 2 ];
fire( 'added_term_relationship', 509, 2, 'category' );
fire( 'wp_after_insert_post', 509, $foxtrot, true, $foxtrotDraft );
fire( 'shutdown' );
assert_scoped( [ $foxtrotUrls, urls( '/blog/delta/', '/blog/echo/' ) ], 'a draft published through REST clears every new neighbour' );

// A14 查詢上限：連續 31 篇改標題（每篇 2 次），查到 60 次就停。先查兩端（最早一篇的上一篇、最晚一篇的下一篇），批次外的 c-3001 與
// c-3033 都清；中間彼此是前後篇的本身已經清除，不必再清。
$adjacentReset();
$run = $chain( 'c', 3001, 33 );
$GLOBALS['posts'] += $run;
$GLOBALS['adjacent_pool'] = array_keys( $run );
request();
foreach ( range( 3002, 3032 ) as $id ) {
    $retitle( $run[ $id ], new WP_Post( $id, 'post', 'publish', 0, 'c-' . $id, 0, $run[ $id ]->post_date, 'Retitled' ) );
}
fire( 'shutdown' );
assert_count( 0, 'retitling 31 posts' );
assert_lookups( 60, 'retitling 31 posts stops at 60 adjacent lookups' );
if ( count( $GLOBALS['scoped_purges'] ) !== 2 || count( $GLOBALS['scoped_purges'][0] ) !== 36 || $GLOBALS['scoped_purges'][1] !== urls( '/blog/c-3001/', '/blog/c-3033/' )
    || array_slice( $GLOBALS['adjacent_calls'], 0, 2 ) !== [ [ 3002, 'previous', null, [] ], [ 3032, 'next', null, [] ] ] ) {
    throw new RuntimeException( '31 retitles: unexpected targeted URLs ' . json_encode( [ $GLOBALS['scoped_purges'], array_slice( $GLOBALS['adjacent_calls'], 0, 2 ) ], JSON_UNESCAPED_SLASHES ) );
}

// A15 本身的網址名額：剛好 300 個時照樣逐頁清除，前後篇另送一批；301 個時改為清除全站，不查詢。
foreach ( [ 295 => [ 0, 4 ], 296 => [ 1, 0 ] ] as $count => [ $whole, $lookups ] ) {
    $adjacentReset();
    request();
    for ( $i = 0; $i < $count; $i++ ) {
        $bulk = new WP_Post( 1000 + $i, 'page', 'publish', 0, 'bulk-' . $i );
        $GLOBALS['posts'][ $bulk->ID ] = $bulk;
        fire( 'wp_after_insert_post', $bulk->ID, $bulk, true, $bulk );
    }
    $retitle( $soaps[603], $soapTitled );
    fire( 'shutdown' );
    assert_count( $whole, $count . ' pages and a product title change' );
    $got = $GLOBALS['scoped_purges'];
    if ( $whole === 0 ? ( count( $got ) !== 2 || count( $got[0] ) !== 300 || $got[1] !== urls( '/product/soap-b/', '/product/soap-d/', '/product/soap-a/', '/product/soap-e/' ) ) : $got !== [] ) {
        throw new RuntimeException( $count . ' pages: unexpected targeted URLs ' . json_encode( array_map( 'count', $got ) ) );
    }
    assert_lookups( $lookups, $count . ' pages: adjacent lookups' );
}

// A16 已確定清除全站：不記位置、也不查詢。
$adjacentReset();
request();
fire( 'switch_theme' );
$retitle( $news, $newsTitled );
fire( 'shutdown' );
assert_count( 1, 'a theme switch with a title change' );
assert_lookups( 0, 'no adjacent lookups once the whole site is purged' );

// A17 沒有逐頁清除的回呼：只能清除全站，不查詢。
$adjacentReset();
request( false );
$retitle( $news, $newsTitled );
fire( 'shutdown' );
assert_count( 1, 'without page purges' );
assert_lookups( 0, 'no adjacent lookups when only the whole site can be purged' );

// A18 查詢出錯：只略過那一篇，其他照常；快速編輯的全域 $post 還原，暫時的篩選器都移除。
$adjacentReset();
request();
$GLOBALS['post'] = $page;
$GLOBALS['adjacent_fails'] = 12;
$retitle( $news, $newsTitled );
$retitle( $soaps[603], $soapTitled );
fire( 'shutdown' );
unset( $GLOBALS['adjacent_fails'] );
assert_count( 0, 'a failing adjacent lookup' );
assert_scoped( [ [ ...$newsUrls, ...urls( '/product/soap-c/', '/shop/', '/product_cat/9/', '/product_cat/11/' ) ],
    urls( '/product/soap-b/', '/product/soap-d/', '/product/soap-a/', '/product/soap-e/' ) ], 'a failing lookup skips only that post' );
if ( ( $GLOBALS['post'] ?? null ) !== $page || temporary_filters() !== [] ) {
    throw new RuntimeException( 'A failing lookup restores the global post and removes the temporary filters' );
}
// news 第一次查詢就出錯：它其餘的查詢都略過，不再重試。
if ( $GLOBALS['adjacent_attempts'] !== [ 12, 603, 603, 603, 603 ] ) {
    throw new RuntimeException( 'A failing post is not looked up again: ' . json_encode( $GLOBALS['adjacent_attempts'] ) );
}
unset( $GLOBALS['post'] );
// 計算位置時出錯（網站的篩選器對 news 一律丟出例外）：記下變更前與 shutdown 時都只略過 news，商品照常。
$adjacentReset();
request();
$GLOBALS['filter_overrides']['ys_cache_purge_adjacent'] = static function ( bool $purge, WP_Post $post ): bool {
    if ( $post->ID === 12 ) {
        throw new RuntimeException( 'Filter failure' );
    }
    return $purge;
};
$retitle( $news, $newsTitled );
$retitle( $soaps[603], $soapTitled );
fire( 'shutdown' );
assert_count( 0, 'a failing eligibility filter' );
assert_scoped( [ [ ...$newsUrls, ...urls( '/product/soap-c/', '/shop/', '/product_cat/9/', '/product_cat/11/' ) ],
    urls( '/product/soap-b/', '/product/soap-d/', '/product/soap-a/', '/product/soap-e/' ) ], 'a failing eligibility filter skips only that post' );
assert_clean( 'a failing eligibility filter' );

// A21 固定網址含分類（%category%）：換分類也換了網址，前後篇連到它的網址跟著換，變更後的前後篇全部要清。
$adjacentReset();
$GLOBALS['category_permalinks'] = true;
request();
fire( 'add_term_relationship', $news->ID, 2, 'category' );
$GLOBALS['object_terms'][12] = [ 2, 6 ];
fire( 'added_term_relationship', $news->ID, 2, 'category' );
fire( 'delete_term_relationships', $news->ID, [ 5 ], 'category' );
fire( 'deleted_term_relationships', $news->ID, [ 5 ], 'category' );
fire( 'shutdown' );
unset( $GLOBALS['category_permalinks'] );
// 不限分類的線排在分類的線之前（adjacentOrder()）：先 hotel 與 india，再移出的分類 5 與加入的分類 2。
assert_scoped( [ urls( '/blog/2/news/', '/', '/blog/', '/author/3/', '/2026/', '/2026/11/', '/2026/11/20/', '/category/2/', '/post_tag/6/', '/blog/5/news/', '/category/5/', '/category/4/' ),
    urls( '/blog/4/hotel/', '/blog/4/india/', '/blog/5/bravo/', '/blog/5/echo/', '/blog/2/charlie/', '/blog/2/delta/' ) ],
    'a category change that changes the permalink clears every new neighbour' );
assert_lookups( 6, 'category permalink change' );

// A22 精選圖片換檔案（只改圖片的 meta）：以它為精選圖片的文章，前後篇也清；只放在商品相簿的不查前後篇。
$adjacentReset();
$GLOBALS['db'] = [ 'thumbnails' => [ 18 => [ 12 ] ], 'galleries' => [ 18 => [ 603 ] ] ];
request();
fire( 'updated_post_meta', 1, $media->ID, '_wp_attached_file', '2026/12/new.jpg' );
fire( 'shutdown' );
assert_count( 0, 'replacing a featured image file' );
assert_scoped( [ [ ...$newsUrls, ...urls( '/product/soap-c/', '/shop/', '/product_cat/9/', '/product_cat/11/' ) ], $newsNeighbours ],
    'a replaced featured image file clears the neighbours that show it' );
assert_lookups( 4, 'replacing a featured image file' );

// A23 刪除精選圖片：delete_attachment 先查出引用的文章；核心接著一次移除所有文章的 _thumbnail_id（object_id 是 0，meta.php:399-409）。
$adjacentReset();
$GLOBALS['db'] = [ 'thumbnails' => [ 18 => [ 12 ] ] ];
request();
fire( 'delete_attachment', $media->ID, $media );
fire( 'deleted_post_meta', [ 91 ], 0, '_thumbnail_id', $media->ID );
unset( $GLOBALS['posts'][18] );
fire( 'deleted_post', $media->ID, $media );
fire( 'shutdown' );
assert_count( 0, 'deleting a featured image' );
assert_scoped( [ $newsUrls, $newsNeighbours ], 'deleting a featured image clears the neighbours that showed it' );
$GLOBALS['db'] = [];

// A24 網址名額：改 20 篇的標題（q-4002、q-4004，之後每三篇一篇），新的前後篇滿 30 篇就停止查詢，只補 30 個網址。先查兩端
// （q-4001 與最後一篇之後的 q-4059），再依序查其餘的：q-4004 只多出 q-4005（q-4003 已經算過），之後每篇 2 個，第 31 次查詢時剛好 30 篇。
$spread = $chain( 'q', 4001, 60 );
$spreadIds = [ 4002, 4004, ...range( 4007, 4058, 3 ) ];
$spreadSequence = urls( '/blog/q-4001/', '/blog/q-4003/', '/blog/q-4005/' );
foreach ( range( 4007, 4058, 3 ) as $id ) {
    array_push( $spreadSequence, home_url( '/blog/q-' . ( $id - 1 ) . '/' ), home_url( '/blog/q-' . ( $id + 1 ) . '/' ) );
}
$retitleSpread = static function () use ( $spread, $spreadIds, $retitle ): void {
    foreach ( $spreadIds as $id ) {
        $retitle( $spread[ $id ], new WP_Post( $id, 'post', 'publish', 0, 'q-' . $id, 0, $spread[ $id ]->post_date, 'Retitled' ) );
    }
};
$adjacentReset();
$GLOBALS['posts'] += $spread;
$GLOBALS['adjacent_pool'] = array_keys( $spread );
request();
$retitleSpread();
fire( 'shutdown' );
assert_count( 0, 'retitling 20 spread posts' );
if ( count( $GLOBALS['scoped_purges'] ) !== 2 || $GLOBALS['scoped_purges'][1] !== [ $spreadSequence[0], home_url( '/blog/q-4059/' ), ...array_slice( $spreadSequence, 1, 28 ) ] ) {
    throw new RuntimeException( '20 spread retitles: unexpected neighbours ' . json_encode( $GLOBALS['scoped_purges'][1] ?? null, JSON_UNESCAPED_SLASHES ) );
}
assert_lookups( 31, 'neighbour lookups stop once 30 new neighbours are found' );

// A25 先查移除的文章：同一次請求先改 20 篇標題、最後把 news 移到回收桶，news 的前後篇（連到已經不存在的網址）排在最前面。
// 移除的文章與其他文章各自先查兩端：news 自己有兩條線（不限分類與分類 5，共 4 次）；改標題的 20 篇接著查 q-4001 與 q-4059，再依序查其餘的。
$adjacentReset();
$GLOBALS['posts'] += $spread;
$GLOBALS['adjacent_pool'] = [ ...$GLOBALS['adjacent_pool'], ...array_keys( $spread ) ];
request();
$retitleSpread();
$trashNews();
fire( 'shutdown' );
if ( count( $GLOBALS['scoped_purges'] ) !== 2
    || $GLOBALS['scoped_purges'][1] !== [ ...$newsNeighbours, $spreadSequence[0], home_url( '/blog/q-4059/' ), ...array_slice( $spreadSequence, 1, 24 ) ] ) {
    throw new RuntimeException( 'removed first: unexpected neighbours ' . json_encode( $GLOBALS['scoped_purges'][1] ?? null, JSON_UNESCAPED_SLASHES ) );
}
assert_lookups( 31, 'removed first' );

// A26 逐頁清除的回呼回傳 false（關閉自動清除，或已改為清除全站）：不查前後篇。
$adjacentReset();
request();
$GLOBALS['scoped_result'] = false;
$retitle( $news, $newsTitled );
fire( 'shutdown' );
assert_count( 0, 'a page callback that did not purge page by page' );
assert_scoped( [ $newsUrls ], 'no neighbours after a page callback that did not purge page by page' );
assert_lookups( 0, 'no lookups after a page callback that did not purge page by page' );

// A27 網站以篩選器排除分類 7 的文章（get_{previous|next}_post_excluded_terms，不限分類時也套用）：news 移進分類 7，
// 不限分類的前後篇從此略過它，兩邊都全查。
$adjacentReset();
$GLOBALS['terms'][7] = new WP_Term( 'category', 7 );
request();
$GLOBALS['filter_overrides']['get_previous_post_excluded_terms'] = $GLOBALS['filter_overrides']['get_next_post_excluded_terms'] = static fn ( $terms ): array => [ 7 ];
fire( 'add_term_relationship', $news->ID, 7, 'category' );
$GLOBALS['object_terms'][12] = [ 7, 6 ];
fire( 'added_term_relationship', $news->ID, 7, 'category' );
fire( 'delete_term_relationships', $news->ID, [ 5 ], 'category' );
fire( 'deleted_term_relationships', $news->ID, [ 5 ], 'category' );
fire( 'shutdown' );
unset( $GLOBALS['terms'][7] );
assert_scoped( [ urls( '/blog/news/', '/', '/blog/', '/author/3/', '/2026/', '/2026/11/', '/2026/11/20/', '/category/7/', '/post_tag/6/', '/category/5/', '/category/4/' ),
    $newsNeighbours ], 'moving into an excluded category clears the plain neighbours too' );
assert_lookups( 8, 'excluded terms' );
// 分類關係沒變（只改標題）時照舊只查變更後。
$adjacentReset();
request();
$GLOBALS['filter_overrides']['get_previous_post_excluded_terms'] = $GLOBALS['filter_overrides']['get_next_post_excluded_terms'] = static fn ( $terms ): array => [ 7 ];
$retitle( $news, $newsTitled );
fire( 'shutdown' );
assert_scoped( [ $newsUrls, $newsNeighbours ], 'a title change with excluded terms' );
assert_lookups( 4, 'a title change with excluded terms looks up the new position only' );

// A28 記下變更前位置時出錯：不擋下儲存，照樣查變更後。變更前的副本清空內文與摘要，傳入的文章（物件快取）不受影響。
$adjacentReset();
request();
$failures = 1;
$GLOBALS['filter_overrides']['ys_cache_purge_adjacent'] = static function ( bool $purge ) use ( &$failures ): bool {
    if ( $failures-- > 0 ) {
        throw new RuntimeException( 'Filter failure' );
    }
    return $purge;
};
$retitle( $news, $newsTitled );
fire( 'shutdown' );
assert_count( 0, 'a failing capture' );
assert_scoped( [ $newsUrls, $newsNeighbours ], 'a failing capture keeps the save and still clears the new neighbours' );
assert_lookups( 4, 'a failing capture' );
$adjacentReset();
$withBody = new WP_Post( 12, 'post', 'publish', 0, 'news', 3, '2026-11-20 08:00:00', '', 'Summary', 'Body' );
$GLOBALS['posts'][12] = $withBody;
request();
$bodies = [];
$GLOBALS['filter_overrides']['get_previous_post_where'] = static function ( string $where, ...$args ) use ( &$bodies ): string {
    $bodies[] = [ $args[3]->post_content, $args[3]->post_excerpt ];
    return $where;
};
$cachedNews = $trashNews();
fire( 'shutdown' );
if ( $bodies !== [ [ '', '' ], [ '', '' ] ] || $cachedNews->post_content !== 'Body' || $cachedNews->post_excerpt !== 'Summary' ) {
    throw new RuntimeException( 'The snapshot drops the content of a copy only: ' . json_encode( [ $bodies, $cachedNews->post_content, $cachedNews->post_excerpt ] ) );
}

// A29 改日期並同時換分類（5 → 2），同一次儲存：變更前用舊分類 5，變更後用新分類 2。先查不限分類的兩端：新位置之前（alpha）與舊位置
// 之後（india）；再輪流查不限分類的其餘兩次（hotel，新位置之後的 bravo）與各分類線的兩端（5 只有變更前：bravo、echo；2 只有變更後：
// alpha、charlie）。
$scenario( static function () use ( $news, $save ): void {
    $moved = new WP_Post( 12, 'post', 'publish', 0, 'news', 3, '2026-09-05 09:00:00' );
    $save( $news, $moved, [ 'post_date' => '2026-09-05 09:00:00' ] );
    fire( 'add_term_relationship', 12, 2, 'category' );
    $GLOBALS['object_terms'][12] = [ 2, 6 ];
    fire( 'added_term_relationship', 12, 2, 'category' );
    fire( 'delete_term_relationships', 12, [ 5 ], 'category' );
    fire( 'deleted_term_relationships', 12, [ 5 ], 'category' );
    fire( 'wp_after_insert_post', 12, $moved, true, $news );
}, urls( '/blog/alpha/', '/blog/india/', '/blog/hotel/', '/blog/bravo/', '/blog/echo/', '/blog/charlie/' ), 'date and category in one save' );

// A30 只改 slug、A31 只改上層、A32 加上密碼（標題變成「Protected: …」）：連結顯示的內容換了，查變更後的全部。
foreach ( [
    'slug change' => new WP_Post( 12, 'post', 'publish', 0, 'news-2', 3, '2026-11-20 08:00:00' ),
    'parent change' => new WP_Post( 12, 'post', 'publish', 7, 'news', 3, '2026-11-20 08:00:00' ),
    'password change' => new WP_Post( 12, 'post', 'publish', 0, 'news', 3, '2026-11-20 08:00:00', '', '', '', 0, 'secret' ),
] as $label => $changed ) {
    $scenario( static function () use ( $news, $save, $changed ): void {
        $save( $news, $changed, [ 'post_name' => $changed->post_name, 'post_parent' => $changed->post_parent, 'post_password' => $changed->post_password ] );
        fire( 'wp_after_insert_post', 12, $changed, true, $news );
    }, $newsNeighbours, $label );
}

// A33 改文章類型（post → tome）：舊類型的前後篇（不限分類與分類 5）。tome 預設不算時只有變更前；網站開啟 tome 時兩邊都算，
// 類型換了就是位置換了（tome 沒有候選）。
foreach ( [ false, true ] as $enabled ) {
    $scenario( static function () use ( $news, $save, $enabled ): void {
        if ( $enabled ) {
            $GLOBALS['filter_overrides']['ys_cache_purge_adjacent'] = static fn ( bool $purge, WP_Post $post ): bool => $purge || $post->post_type === 'tome';
        }
        $tome = new WP_Post( 12, 'tome', 'publish', 0, 'news', 3, '2026-11-20 08:00:00' );
        $save( $news, $tome, [ 'post_type' => 'tome' ] );
        fire( 'wp_after_insert_post', 12, $tome, true, $news );
    }, $newsNeighbours, $enabled ? 'post type change to an enabled type' : 'post type change' );
}

// A34 只改 menu_order（排序外掛）：位置換了，兩邊都查。
$scenario( static function () use ( $news, $save ): void {
    $ordered = new WP_Post( 12, 'post', 'publish', 0, 'news', 3, '2026-11-20 08:00:00', '', '', '', 3 );
    $save( $news, $ordered, [ 'menu_order' => 3 ] );
    fire( 'wp_after_insert_post', 12, $ordered, true, $news );
}, $newsNeighbours, 'menu_order change' );

// A35 同一次請求先下架、再以新日期重新發佈：以第一次轉換（publish → draft）為準，舊位置的前後篇照樣要清（順序同 A5）。
$scenario( static function () use ( $news, $save, $redated ): void {
    $draft = new WP_Post( 12, 'post', 'draft', 0, 'news', 3, '2026-11-20 08:00:00' );
    $save( $news, $draft, [ 'post_status' => 'draft' ] );
    fire( 'transition_post_status', 'draft', 'publish', $draft );
    fire( 'pre_post_update', 12, [ 'post_status' => 'publish', 'post_date' => '2026-09-05 09:00:00', 'post_name' => 'news', 'post_parent' => 0 ] );
    $GLOBALS['posts'][12] = $redated;
    fire( 'transition_post_status', 'publish', 'draft', $redated );
    fire( 'wp_after_insert_post', 12, $redated, true, $draft );
}, urls( '/blog/alpha/', '/blog/india/', '/blog/hotel/', '/blog/bravo/', '/blog/echo/' ), 'unpublish and republish in one request' );

// A36 只改價格或 SEO 欄位：連結沒變，不查詢（只有 _thumbnail_id 會標記前後篇）。
$adjacentReset();
request();
fire( 'updated_post_meta', 1, 603, '_price', '120' );
fire( 'updated_post_meta', 2, 12, 'rank_math_title', 'News' );
fire( 'shutdown' );
assert_scoped( [ urls( '/product/soap-c/', '/', '/shop/', '/product_cat/9/', '/product_cat/11/', '/blog/news/', '/blog/', '/author/3/', '/2026/', '/2026/11/', '/2026/11/20/',
    '/category/5/', '/category/4/', '/post_tag/6/' ) ], 'price and SEO edits clear no neighbours' );
assert_lookups( 0, 'price and SEO edits' );

// A37 外掛註冊的公開狀態（showcase）：訪客的上一篇／下一篇只有 publish（link-template.php:1938），不記位置也不查詢。
$adjacentReset();
$GLOBALS['viewable_statuses'] = [ 'showcase' ];
$showcase = new WP_Post( 12, 'post', 'showcase', 0, 'news', 3, '2026-11-20 08:00:00' );
$GLOBALS['posts'][12] = $showcase;
request();
fire( 'pre_post_update', 12, [ 'post_title' => 'News!', 'post_status' => 'showcase' ] + $newsData );
$GLOBALS['posts'][12] = new WP_Post( 12, 'post', 'showcase', 0, 'news', 3, '2026-11-20 08:00:00', 'News!' );
fire( 'wp_after_insert_post', 12, $GLOBALS['posts'][12], true, $showcase );
fire( 'shutdown' );
unset( $GLOBALS['viewable_statuses'] );
assert_scoped( [ $newsUrls ], 'a post in a custom public status is not a neighbour' );
assert_lookups( 0, 'a post in a custom public status' );

// A38 暫時的篩選器只作用在 YS CACHE 自己的查詢：查詢期間別的程式碼以別篇文章、別的物件呼叫同樣的篩選器，結果不變。
$adjacentReset();
request();
$probe = [];
$GLOBALS['filter_overrides']['get_previous_post_where'] = static function ( string $where, $inSameTerm = false ) use ( &$probe, $adjacentPosts ): string {
    if ( $inSameTerm && $probe === [] ) {
        $probe[] = apply_filters( 'get_object_terms', [ 9 ], [ 603 ], [ 'category' ], [ 'fields' => 'ids' ] );
        $probe[] = apply_filters( 'get_next_post_where', 'WHERE probe', false, '', '', $adjacentPosts[501] );
    }
    return $where;
};
$retitle( $news, $newsTitled );
fire( 'shutdown' );
if ( $probe !== [ [ 9 ], 'WHERE probe' ] ) {
    throw new RuntimeException( 'The temporary filters leak into other calls: ' . json_encode( $probe ) );
}
assert_clean( 'probe' );

// A39 從不算的類型改成文章（tome → post，wp_update_post() 指定新的 post_type）：狀態沒變，核心照樣觸發 publish → publish 的
// transition_post_status（post.php:5176），postStatusChanged() 不處理相同狀態。變更前不符合條件，仍要標記，shutdown 時查變更後的
// 前後篇（它們的上一篇／下一篇現在連到它）。
$scenario( static function () use ( $news, $save ): void {
    $tome = new WP_Post( 12, 'tome', 'publish', 0, 'news', 3, '2026-11-20 08:00:00' );
    $GLOBALS['posts'][12] = $tome;
    $save( $tome, $news, [ 'post_type' => 'post' ] );
    fire( 'transition_post_status', 'publish', 'publish', $news );
    fire( 'wp_after_insert_post', 12, $news, true, $tome );
}, $newsNeighbours, 'post type change from a type without neighbours' );

// A40 只是補產生缺少的圖片尺寸（不換檔案，舊尺寸的檔案也還在）。
// - 訪客打開頁面時補產生：WooCommerce 在 wp_get_attachment_image_src 篩選器裡的 maybe_resize_image() 寫入 _wp_attachment_metadata
//   （class-wc-regenerate-images.php:39、379-463），掛在 image_downsize 篩選器的即時縮圖外掛也一樣（media.php:220，在
//   wp_get_attachment_image_src 篩選器之前）。什麼都不清，也不查引用：正在產生的這一頁用的就是新的尺寸，其他頁面引用的檔案都還在。
//   商品圖都缺一種尺寸的商店，否則每個商品第一次被打開，就清一次首頁、商店頁與它的分類。
// - WooCommerce 的背景重新產生：改圖片尺寸或換佈景之後，每張圖片一個 admin-ajax（登入或未登入）或 WP-Cron 請求，掛鉤名稱帶著網站 ID
//   （wp-async-request.php:57-60、wp-background-process.php:58-61）。照舊清除用到這張圖片的頁面，不查前後篇。
// 同樣的寫入不在這些掛鉤裡（例如後台編輯圖片）時照樣清除前後篇（A22）。
foreach ( [ 'resizing for a visitor' => 'wp_get_attachment_image_src', 'resizing in image_downsize' => 'image_downsize',
    'regenerating in the background' => 'wp_ajax_wp_1_wc_regenerate_images', 'regenerating through a request without login' => 'wp_ajax_nopriv_wp_1_wc_regenerate_images',
    'regenerating from WP-Cron' => 'wp_1_wc_regenerate_images_cron', 'regenerating on site 7' => 'wp_ajax_wp_7_wc_regenerate_images',
    'editing the image' => null ] as $label => $hook ) {
    $resizing = $hook !== null;
    $visitor = in_array( $hook, [ 'wp_get_attachment_image_src', 'image_downsize' ], true );
    $adjacentReset();
    $GLOBALS['db'] = [ 'thumbnails' => [ 18 => [ 12 ] ], 'galleries' => [ 18 => [ 603 ] ] ];
    $GLOBALS['blog_id'] = $hook === 'wp_ajax_wp_7_wc_regenerate_images' ? 7 : 1;
    request();
    $resize = static function () use ( $media ): void {
        fire( 'updated_post_meta', 1, $media->ID, '_wp_attachment_metadata', [ 'width' => 600, 'height' => 600 ] );
    };
    if ( $resizing ) {
        add_action( $hook, $resize, 10, 0 );
        fire( $hook, false, $media->ID, 'woocommerce_thumbnail', false );
    } else {
        $resize();
    }
    fire( 'shutdown' );
    $GLOBALS['db'] = [];
    unset( $GLOBALS['blog_id'] );
    assert_count( 0, $label );
    assert_scoped( $visitor ? [] : [ [ ...$newsUrls, ...urls( '/product/soap-c/', '/shop/', '/product_cat/9/', '/product_cat/11/' ) ], ...( $resizing ? [] : [ $newsNeighbours ] ) ],
        $label . ( $visitor ? ' clears nothing' : ' clears the pages that show the image' . ( $resizing ? ', not their neighbours' : ' and their neighbours' ) ) );
    assert_lookups( $resizing ? 0 : 4, $label );
    if ( $visitor && $GLOBALS['queries'] !== [] ) {
        throw new RuntimeException( $label . ' looks up no references: ' . json_encode( $GLOBALS['queries'] ) );
    }
}

// A59 Customizer 預覽裡 WooCommerce 補產生圖片尺寸：改產生只在預覽使用的 <尺寸>_preview，寫進 _wp_attachment_metadata
// （class-wc-regenerate-images.php:406-457），正式頁面用不到。與 A40 相同，什麼都不清，也不查引用；真正改尺寸要等發佈，
// customize_save_after 清除全站。補產生尺寸時換了檔案（_wp_attached_file，例如核心順便轉換圖片格式，image.php:294-349）是正式的改變，
// 不在篩選器裡的寫入照樣清除前後篇。
$imagePages = [ ...$newsUrls, ...urls( '/product/soap-c/', '/shop/', '/product_cat/9/', '/product_cat/11/' ) ];
foreach ( [
    'a preview size of a library image' => [ 'wp_get_attachment_image_src', $media, '_wp_attachment_metadata', [] ],
    'a preview size of a product image' => [ 'wp_get_attachment_image_src', $productImage, '_wp_attachment_metadata', [] ],
    'a size from image_downsize' => [ 'image_downsize', $media, '_wp_attachment_metadata', [] ],
    'a new file while resizing' => [ 'wp_get_attachment_image_src', $media, '_wp_attached_file', [ $imagePages ] ],
    'editing the image' => [ null, $media, '_wp_attachment_metadata', [ $imagePages, $newsNeighbours ] ],
] as $label => [ $hook, $image, $key, $expected ] ) {
    $adjacentReset();
    $GLOBALS['db'] = [ 'thumbnails' => [ 18 => [ 12 ] ], 'galleries' => [ 18 => [ 603 ] ] ];
    $GLOBALS['customize_preview'] = true;
    request();
    $write = static function () use ( $image, $key ): void {
        fire( 'updated_post_meta', 1, $image->ID, $key, $key === '_wp_attached_file' ? '2026/11/soap.webp' : [ 'width' => 600, 'height' => 600 ] );
    };
    if ( $hook !== null ) {
        add_action( $hook, $write, 10, 0 );
        fire( $hook, false, $image->ID, 'woocommerce_thumbnail', false );
    } else {
        $write();
    }
    fire( 'shutdown' );
    $GLOBALS['db'] = [];
    unset( $GLOBALS['customize_preview'] );
    assert_count( 0, $label . ' in the Customizer preview' );
    assert_scoped( $expected, $label . ' in the Customizer preview' );
    assert_lookups( $hook === null ? 4 : 0, $label . ' in the Customizer preview' );
    if ( $expected === [] && $GLOBALS['queries'] !== [] ) {
        throw new RuntimeException( $label . ' in the Customizer preview looks up no references: ' . json_encode( $GLOBALS['queries'] ) );
    }
}

// A41 固定網址含作者（%author%）時改作者：網址換了，前後篇連到它的網址也換了，查變更後的全部。固定網址沒有作者時不查（上一篇／下一篇
// 不顯示作者），只清新舊作者的彙整。
$byOther = new WP_Post( 12, 'post', 'publish', 0, 'news', 4, '2026-11-20 08:00:00' );
$GLOBALS['author_permalinks'] = true;
$scenario( static function () use ( $news, $save, $byOther ): void {
    $save( $news, $byOther, [ 'post_author' => 4 ] );
    fire( 'wp_after_insert_post', 12, $byOther, true, $news );
}, urls( '/blog/by-3/hotel/', '/blog/by-3/india/', '/blog/by-3/bravo/', '/blog/by-3/echo/' ), 'author change with the author in the permalink' );
unset( $GLOBALS['author_permalinks'] );
$adjacentReset();
request();
$save( $news, $byOther, [ 'post_author' => 4 ] );
fire( 'wp_after_insert_post', 12, $byOther, true, $news );
fire( 'shutdown' );
assert_scoped( [ [ ...$newsUrls, home_url( '/author/4/' ) ] ], 'an author change clears the old and the new author archive' );
assert_lookups( 0, 'an author change without the author in the permalink looks up no neighbours' );

// A42 前後篇的網址超過 2048 個字元：略過（與本身網址的上限相同）。
$adjacentReset();
$GLOBALS['posts'][507] = new WP_Post( 507, 'post', 'publish', 0, str_repeat( 'h', 2100 ), 3, '2026-11-10 09:00:00' );
request();
$retitle( $news, $newsTitled );
fire( 'shutdown' );
assert_scoped( [ $newsUrls, urls( '/blog/india/', '/blog/bravo/', '/blog/echo/' ) ], 'a neighbour address over 2048 characters is skipped' );

// A43 前後篇的網址已在第一批（同一次請求裡 soap-b 的庫存也改了）：不再送一次。
$adjacentReset();
request();
fire( 'woocommerce_product_set_stock', new WC_Product( 602 ) );
$retitle( $soaps[603], $soapTitled );
fire( 'shutdown' );
if ( count( $GLOBALS['scoped_purges'] ) !== 2 || ! in_array( home_url( '/product/soap-b/' ), $GLOBALS['scoped_purges'][0], true )
    || $GLOBALS['scoped_purges'][1] !== urls( '/product/soap-d/', '/product/soap-a/', '/product/soap-e/' ) ) {
    throw new RuntimeException( 'A neighbour already in the first batch is sent again: ' . json_encode( $GLOBALS['scoped_purges'], JSON_UNESCAPED_SLASHES ) );
}

// A44 一篇前後篇算固定網址時出錯：只略過那一篇，其他照常，例外不會跑出 shutdown。
$adjacentReset();
request();
$GLOBALS['permalink_fails'] = 507;
$retitle( $news, $newsTitled );
fire( 'shutdown' );
unset( $GLOBALS['permalink_fails'] );
assert_scoped( [ $newsUrls, urls( '/blog/india/', '/blog/bravo/', '/blog/echo/' ) ], 'a failing neighbour permalink skips only that neighbour' );

// A45 查詢上限：改 29 篇連續文章與 news 的標題，共 62 次。不限分類的線從 k-5002 到 news：先查兩端（k-5001、india），再輪流查其餘的
// 不限分類查詢與 news 自己的分類 5 的兩端（bravo、echo），之後依序查其餘的；第 60 次是 k-5030 的上一篇，k-5030 的下一篇與 news 的
// 上一篇不查。
$adjacentReset();
$kRun = $chain( 'k', 5001, 31 );
$GLOBALS['posts'] += $kRun;
$GLOBALS['adjacent_pool'] = [ ...$GLOBALS['adjacent_pool'], ...array_keys( $kRun ) ];
request();
foreach ( range( 5002, 5030 ) as $id ) {
    $retitle( $kRun[ $id ], new WP_Post( $id, 'post', 'publish', 0, 'k-' . $id, 0, $kRun[ $id ]->post_date, 'Retitled' ) );
}
$retitle( $news, $newsTitled );
fire( 'shutdown' );
assert_lookups( 60, 'the lookup budget cuts the remaining lookups' );
if ( array_slice( $GLOBALS['adjacent_calls'], 0, 6 ) !== [ [ 5002, 'previous', null, [] ], [ 12, 'next', null, [] ], [ 5002, 'next', null, [] ], [ 12, 'previous', 'category', [ 5 ] ],
        [ 5003, 'previous', null, [] ], [ 12, 'next', 'category', [ 5 ] ] ]
    || array_slice( $GLOBALS['adjacent_calls'], -2 ) !== [ [ 5029, 'next', null, [] ], [ 5030, 'previous', null, [] ] ]
    || ( $GLOBALS['scoped_purges'][1] ?? null ) !== urls( '/blog/k-5001/', '/blog/india/', '/blog/bravo/', '/blog/echo/' ) ) {
    throw new RuntimeException( 'The lookup budget cuts the remaining lookups: ' . json_encode( [ array_slice( $GLOBALS['adjacent_calls'], 0, 6 ), array_slice( $GLOBALS['adjacent_calls'], -4 ), $GLOBALS['scoped_purges'][1] ?? null ], JSON_UNESCAPED_SLASHES ) );
}

// A46 訪客條件包住整個 WHERE（加括號）：別的篩選器在 WHERE 裡加的 OR 也受 publish 限制。
$adjacentReset();
request();
$GLOBALS['logged_in'] = true;
$wheres = [];
$GLOBALS['filter_overrides']['get_previous_post_where'] = static function ( string $where ) use ( &$wheres ): string {
    $wheres[] = $where;
    return $where;
};
$retitle( $news, $newsTitled );
fire( 'shutdown' );
$expectedWhere = "WHERE ( (p.post_date < '2026-11-20 08:00:00' OR (p.post_date = '2026-11-20 08:00:00' AND p.ID < 12)) AND p.post_type = 'post'"
    . " AND ( p.post_status = 'publish' OR p.post_status = 'private' ) ) AND p.post_status = 'publish'";
if ( ( $wheres[0] ?? null ) !== $expectedWhere ) {
    throw new RuntimeException( 'The visitor condition wraps the whole WHERE: ' . json_encode( $wheres[0] ?? null ) );
}

// A47 別的篩選器讓 WHERE 以換行結尾：照樣包住（規則式的 s 修飾字）。
$adjacentReset();
request();
$GLOBALS['logged_in'] = true;
$multiline = static fn ( string $where ): string => $where . "\n";
add_filter( 'get_next_post_where', $multiline, 10, 1 );
$retitle( $news, $newsTitled );
fire( 'shutdown' );
remove_filter( 'get_next_post_where', $multiline, 10 );
assert_scoped( [ $newsUrls, $newsNeighbours ], 'a WHERE that spans lines is still limited to published posts' );

// A48 訪客條件排在所有篩選器之後（PHP_INT_MAX）：優先序 20 的篩選器把狀態放寬也蓋不過。
$adjacentReset();
request();
$widen = static fn ( string $where ): string => str_replace( " AND p.post_status = 'publish'", " AND ( p.post_status = 'publish' OR p.post_status = 'private' )", $where );
add_filter( 'get_next_post_where', $widen, 20, 1 );
$retitle( $news, $newsTitled );
fire( 'shutdown' );
remove_filter( 'get_next_post_where', $widen, 20 );
assert_scoped( [ $newsUrls, $newsNeighbours ], 'a later filter cannot widen the visitor condition' );

// A49 逐一詞彙的替換排在所有篩選器之後：優先序 20 的 get_object_terms 篩選器（例如只留主要分類）蓋不過。
$adjacentReset();
$GLOBALS['object_terms'][12] = [ 2, 5, 6 ];
request();
$primary = static fn ( $terms, $ids = [], $taxonomies = [] ) => $taxonomies === [ 'category' ] ? [ 5 ] : $terms;
add_filter( 'get_object_terms', $primary, 20, 3 );
$retitle( $news, $newsTitled );
fire( 'shutdown' );
remove_filter( 'get_object_terms', $primary, 20 );
// 不限分類的 2 次，接著每個分類各 2 次。
$perTerm = static fn ( array $terms ): array => array_merge( [ [ 12, 'previous', null, [] ], [ 12, 'next', null, [] ] ],
    ...array_map( static fn ( int $term ): array => [ [ 12, 'previous', 'category', [ $term ] ], [ 12, 'next', 'category', [ $term ] ] ], $terms ) );
if ( $GLOBALS['adjacent_calls'] !== $perTerm( [ 2, 5 ] ) ) {
    throw new RuntimeException( 'A later get_object_terms filter changes the term of a lookup: ' . json_encode( $GLOBALS['adjacent_calls'] ) );
}

// A50 查詢期間別的程式碼以同一篇文章、別的分類法或別的 fields 呼叫 get_object_terms：結果不變。
$adjacentReset();
request();
$termProbe = [];
$GLOBALS['filter_overrides']['get_previous_post_where'] = static function ( string $where, $inSameTerm = false ) use ( &$termProbe ): string {
    if ( $inSameTerm && $termProbe === [] ) {
        $termProbe[] = apply_filters( 'get_object_terms', [ 6 ], [ 12 ], [ 'post_tag' ], [ 'fields' => 'ids' ] );
        $termProbe[] = apply_filters( 'get_object_terms', [ 'all' ], [ 12 ], [ 'category' ], [ 'fields' => 'all' ] );
    }
    return $where;
};
$retitle( $news, $newsTitled );
fire( 'shutdown' );
if ( $termProbe !== [ [ 6 ], [ 'all' ] ] ) {
    throw new RuntimeException( 'The single-term filter leaks into other calls for the same post: ' . json_encode( $termProbe ) );
}

// A51 詞彙依 ID 由小到大查（get_the_terms() 的順序不一定）。
$adjacentReset();
$GLOBALS['object_terms'][12] = [ 5, 2, 6 ];
request();
$retitle( $news, $newsTitled );
fire( 'shutdown' );
if ( $GLOBALS['adjacent_calls'] !== $perTerm( [ 2, 5 ] ) ) {
    throw new RuntimeException( 'Terms are looked up in ID order: ' . json_encode( $GLOBALS['adjacent_calls'] ) );
}

// A52 分類法依篩選器的順序查（這裡標籤在前）。
$adjacentReset();
request();
$GLOBALS['filter_overrides']['ys_cache_adjacent_taxonomies'] = static fn ( array $taxonomies, string $type ): array => $type === 'post' ? [ 'post_tag', 'category' ] : $taxonomies;
$retitle( $news, $newsTitled );
fire( 'shutdown' );
if ( $GLOBALS['adjacent_calls'] !== [ [ 12, 'previous', null, [] ], [ 12, 'next', null, [] ], [ 12, 'previous', 'post_tag', [ 6 ] ], [ 12, 'next', 'post_tag', [ 6 ] ],
    [ 12, 'previous', 'category', [ 5 ] ], [ 12, 'next', 'category', [ 5 ] ] ] ) {
    throw new RuntimeException( 'Taxonomies are looked up in the order of the filter: ' . json_encode( $GLOBALS['adjacent_calls'] ) );
}

// A53 篩選器加入不公開、也不能瀏覽的分類法（這裡是 Polylang 的 language）：丟掉，即使文章有它的詞彙。
$adjacentReset();
$GLOBALS['terms'][77] = new WP_Term( 'language', 77 );
$GLOBALS['object_terms'][12] = [ 5, 6, 77 ];
request();
$GLOBALS['filter_overrides']['ys_cache_adjacent_taxonomies'] = static fn ( array $taxonomies, string $type ): array => $type === 'post' ? [ 'category', 'language' ] : $taxonomies;
$retitle( $news, $newsTitled );
fire( 'shutdown' );
unset( $GLOBALS['terms'][77] );
assert_lookups( 4, 'a taxonomy that is neither public nor viewable is dropped' );

// A54 只有其中一個排除詞彙的篩選器時也算（兩個都看，A27）。
foreach ( [ 'get_previous_post_excluded_terms', 'get_next_post_excluded_terms' ] as $only ) {
    $adjacentReset();
    $GLOBALS['terms'][7] = new WP_Term( 'category', 7 );
    request();
    $GLOBALS['filter_overrides'][ $only ] = static fn ( $terms ): array => [ 7 ];
    fire( 'add_term_relationship', $news->ID, 7, 'category' );
    $GLOBALS['object_terms'][12] = [ 7, 6 ];
    fire( 'added_term_relationship', $news->ID, 7, 'category' );
    fire( 'delete_term_relationships', $news->ID, [ 5 ], 'category' );
    fire( 'deleted_term_relationships', $news->ID, [ 5 ], 'category' );
    fire( 'shutdown' );
    unset( $GLOBALS['terms'][7] );
    assert_lookups( 8, 'excluded terms through ' . $only . ' only' );
}

// A55 同一次請求裡改內文、又替換精選圖片的檔案：已記下變更前的位置時，精選圖片仍算顯示的內容改了。
$adjacentReset();
$GLOBALS['db'] = [ 'thumbnails' => [ 18 => [ 12 ] ] ];
request();
fire( 'pre_post_update', $news->ID, [ 'post_content' => 'Updated copy' ] + $newsData );
fire( 'wp_after_insert_post', $news->ID, $news, true, $news );
fire( 'updated_post_meta', 1, $media->ID, '_wp_attached_file', '2026/12/new.jpg' );
fire( 'shutdown' );
$GLOBALS['db'] = [];
if ( count( $GLOBALS['scoped_purges'] ) !== 2 || $GLOBALS['scoped_purges'][1] !== $newsNeighbours ) {
    throw new RuntimeException( 'A featured image file change after a captured position: ' . json_encode( $GLOBALS['scoped_purges'], JSON_UNESCAPED_SLASHES ) );
}

// A56 查不到前後篇（0）不算進 30 篇：第一篇沒有上一篇（兩端的第一次查詢），仍補滿 30 個網址，依序是最後一篇之後的 z-7059、z-7002……
$adjacentReset();
$zRun = $chain( 'z', 7001, 60 );
$GLOBALS['posts'] += $zRun;
$GLOBALS['adjacent_pool'] = array_keys( $zRun );
request();
foreach ( range( 7001, 7058, 3 ) as $id ) {
    $retitle( $zRun[ $id ], new WP_Post( $id, 'post', 'publish', 0, 'z-' . $id, 0, $zRun[ $id ]->post_date, 'Retitled' ) );
}
fire( 'shutdown' );
if ( count( $GLOBALS['scoped_purges'] ) !== 2 || count( $GLOBALS['scoped_purges'][1] ) !== 30
    || array_slice( $GLOBALS['scoped_purges'][1], 0, 2 ) !== urls( '/blog/z-7059/', '/blog/z-7002/' ) ) {
    throw new RuntimeException( 'A missing neighbour takes a slot: ' . json_encode( array_map( 'count', $GLOBALS['scoped_purges'] ) ) );
}
assert_lookups( 31, 'a missing neighbour does not count toward the 30 neighbours' );

// A66 一次移到回收桶 22 篇（DEV 的 S15）：t-8002～t-8025 之間留下 t-8005 與 t-8023，每篇查不限分類與分類 5 各 2 次，共 88 次。
// 不論標記的順序，先查兩端：最早一篇的上一篇 t-8001、最晚一篇的下一篇 t-8026；其餘照標記的順序，找到夾在中間的兩篇。
$trashRun = $chain( 't', 8001, 26 );
$trashIds = array_values( array_diff( range( 8002, 8025 ), [ 8005, 8023 ] ) );
$trashPost = static function ( int $id ): void {
    $before = $GLOBALS['posts'][ $id ];
    $suffixed = clone $before;
    $suffixed->post_name .= '__trashed';
    $GLOBALS['posts'][ $id ] = $suffixed;
    fire( 'pre_post_update', $id, [ 'post_name' => $suffixed->post_name, 'post_parent' => 0, 'post_status' => 'trash' ] );
    $trashed = clone $suffixed;
    $trashed->post_status = 'trash';
    $GLOBALS['posts'][ $id ] = $trashed;
    fire( 'transition_post_status', 'trash', 'publish', $trashed );
    fire( 'wp_after_insert_post', $id, $trashed, true, $before );
};
foreach ( [
    'ascending' => [ $trashIds, urls( '/blog/t-8001/', '/blog/t-8026/', '/blog/t-8005/', '/blog/t-8023/' ) ],
    'descending' => [ array_reverse( $trashIds ), urls( '/blog/t-8001/', '/blog/t-8026/', '/blog/t-8023/', '/blog/t-8005/' ) ],
] as $order => [ $ids, $expected ] ) {
    $adjacentReset();
    $GLOBALS['posts'] += $trashRun;
    $GLOBALS['object_terms'] += array_fill_keys( array_keys( $trashRun ), [ 5 ] );
    $GLOBALS['adjacent_pool'] = array_keys( $trashRun );
    request();
    foreach ( $ids as $id ) {
        $trashPost( $id );
    }
    fire( 'shutdown' );
    assert_count( 0, 'trashing 22 posts in ' . $order . ' order' );
    assert_lookups( 60, 'trashing 22 posts in ' . $order . ' order stops at 60 adjacent lookups' );
    if ( count( $GLOBALS['scoped_purges'] ) !== 2 || $GLOBALS['scoped_purges'][1] !== $expected ) {
        throw new RuntimeException( 'Trashing 22 posts in ' . $order . ' order: unexpected neighbours ' . json_encode( $GLOBALS['scoped_purges'][1] ?? null, JSON_UNESCAPED_SLASHES ) );
    }
}

// A60 商品批次改名稱（DEV 的 S16、S17）：w-9001～w-9040 單數在商品分類 31、雙數在 32，改 w-9002～w-9035 共 34 個（每個 4 次）。
// 每條線各查兩端：不限分類的 w-9001 與 w-9036；分類 32 最早的 w-9002 之前沒有同分類的商品，最晚的 w-9034 之後是 w-9036；
// 分類 31 最晚的 w-9035 之後是 w-9037（只有同分類查得到）。其餘都落在批次裡。
$adjacentReset();
$GLOBALS['terms'][31] = new WP_Term( 'product_cat', 31 );
$GLOBALS['terms'][32] = new WP_Term( 'product_cat', 32 );
$wares = [];
for ( $i = 0; $i < 40; $i++ ) {
    $id = 9001 + $i;
    $wares[ $id ] = new WP_Post( $id, 'product', 'publish', 0, 'w-' . $id, 0, sprintf( '2026-03-01 %02d:%02d:00', 8 + intdiv( $i, 10 ), $i % 10 ) );
    $GLOBALS['object_terms'][ $id ] = [ $id % 2 === 1 ? 31 : 32 ];
}
$GLOBALS['posts'] += $wares;
$GLOBALS['adjacent_pool'] = array_keys( $wares );
request();
foreach ( range( 9002, 9035 ) as $id ) {
    $retitle( $wares[ $id ], new WP_Post( $id, 'product', 'publish', 0, 'w-' . $id, 0, $wares[ $id ]->post_date, 'Ware ' . $id ) );
}
fire( 'shutdown' );
unset( $GLOBALS['terms'][31], $GLOBALS['terms'][32] );
assert_count( 0, 'retitling 34 products' );
assert_lookups( 60, 'retitling 34 products stops at 60 adjacent lookups' );
if ( count( $GLOBALS['scoped_purges'] ) !== 2 || $GLOBALS['scoped_purges'][1] !== urls( '/product/w-9001/', '/product/w-9036/', '/product/w-9037/' ) ) {
    throw new RuntimeException( 'Retitling 34 products: unexpected neighbours ' . json_encode( $GLOBALS['scoped_purges'][1] ?? null, JSON_UNESCAPED_SLASHES ) );
}

// A61 兩端的順序：不限分類的線（依文章類型與語言分開）都排在分類的線之前；一條線只有一篇時就是它的上一篇與下一篇。
$adjacentReset();
request();
$retitle( $news, $newsTitled );
$retitle( $soaps[603], $soapTitled );
fire( 'shutdown' );
if ( $GLOBALS['adjacent_calls'] !== [ [ 12, 'previous', null, [] ], [ 12, 'next', null, [] ], [ 603, 'previous', null, [] ], [ 603, 'next', null, [] ],
    [ 12, 'previous', 'category', [ 5 ] ], [ 12, 'next', 'category', [ 5 ] ], [ 603, 'previous', 'product_cat', [ 9 ] ], [ 603, 'next', 'product_cat', [ 9 ] ] ] ) {
    throw new RuntimeException( 'Plain lines come before term lines: ' . json_encode( $GLOBALS['adjacent_calls'] ) );
}
assert_scoped( [ [ ...$newsUrls, ...urls( '/product/soap-c/', '/shop/', '/product_cat/9/', '/product_cat/11/' ) ],
    urls( '/blog/hotel/', '/blog/india/', '/product/soap-b/', '/product/soap-d/', '/blog/bravo/', '/blog/echo/', '/product/soap-a/', '/product/soap-e/' ) ],
    'a post and a product: plain neighbours first' );

// A62 兩端依日期排序，同一個時間再依 ID（核心 6.9 起的排序）。s-9101～s-9133 都是同一個時間：由大到小改 s-9102～s-9132，兩端仍是
// s-9101 與 s-9133。v-9201～v-9233 的 ID 越大日期越早：改 v-9202～v-9232，最早的是 v-9232（上一篇 v-9233），最晚的是 v-9202（下一篇 v-9201）。
$sameTime = [];
$reversed = [];
for ( $i = 0; $i < 33; $i++ ) {
    $sameTime[ 9101 + $i ] = new WP_Post( 9101 + $i, 'post', 'publish', 0, 's-' . ( 9101 + $i ), 0, '2026-02-01 09:00:00' );
    $reversed[ 9201 + $i ] = new WP_Post( 9201 + $i, 'post', 'publish', 0, 'v-' . ( 9201 + $i ), 0, sprintf( '2026-02-02 %02d:%02d:00', intdiv( 720 - $i, 60 ), ( 720 - $i ) % 60 ) );
}
foreach ( [
    'the same time' => [ $sameTime, range( 9132, 9102 ), urls( '/blog/s-9101/', '/blog/s-9133/' ) ],
    'IDs against dates' => [ $reversed, range( 9202, 9232 ), urls( '/blog/v-9233/', '/blog/v-9201/' ) ],
] as $label => [ $line, $ids, $expected ] ) {
    $adjacentReset();
    $GLOBALS['posts'] += $line;
    $GLOBALS['adjacent_pool'] = array_keys( $line );
    request();
    foreach ( $ids as $id ) {
        $retitle( $line[ $id ], new WP_Post( $id, 'post', 'publish', 0, $line[ $id ]->post_name, 0, $line[ $id ]->post_date, 'Retitled' ) );
    }
    fire( 'shutdown' );
    assert_lookups( 60, 'ends by ' . $label );
    if ( count( $GLOBALS['scoped_purges'] ) !== 2 || $GLOBALS['scoped_purges'][1] !== $expected ) {
        throw new RuntimeException( 'Ends by ' . $label . ': unexpected neighbours ' . json_encode( $GLOBALS['scoped_purges'][1] ?? null, JSON_UNESCAPED_SLASHES ) );
    }
}

// A63 線依文章類型分開：同一次請求改 31 篇連續文章與一個頁面（頁面以 ys_cache_purge_adjacent 開啟），頁面自己一條線；文章那條線的
// 兩端照樣是 c-3001 與 c-3033，頁面的是 alpha-page 與 gamma-page。
$adjacentReset();
$GLOBALS['posts'] += $run + $pagesFixture;
$GLOBALS['adjacent_pool'] = [ ...array_keys( $run ), ...array_keys( $pagesFixture ) ];
request();
$GLOBALS['filter_overrides']['ys_cache_purge_adjacent'] = static fn ( bool $purge, WP_Post $post ): bool => $purge || $post->post_type === 'page';
foreach ( range( 3002, 3032 ) as $id ) {
    $retitle( $run[ $id ], new WP_Post( $id, 'post', 'publish', 0, 'c-' . $id, 0, $run[ $id ]->post_date, 'Retitled' ) );
}
$retitle( $pagesFixture[512], new WP_Post( 512, 'page', 'publish', 0, 'beta-page', 0, '2026-07-02 09:00:00', 'Beta' ) );
fire( 'shutdown' );
assert_lookups( 60, 'posts and a page' );
if ( count( $GLOBALS['scoped_purges'] ) !== 2 || $GLOBALS['scoped_purges'][1] !== urls( '/blog/c-3001/', '/blog/c-3033/', '/alpha-page/', '/gamma-page/' ) ) {
    throw new RuntimeException( 'Posts and a page: unexpected neighbours ' . json_encode( $GLOBALS['scoped_purges'][1] ?? null, JSON_UNESCAPED_SLASHES ) );
}

// A64 出錯的查詢也算一次：改 30 篇連續文章（k-5002～k-5031）與 news 的標題，news 一查就出錯。兩端是 k-5001 與 news 的下一篇（出錯，
// news 其餘的查詢都略過）；其餘依序查到第 60 次是 k-5031 的上一篇，k-5031 的下一篇（k-5032）不查。
$adjacentReset();
$kRun = $chain( 'k', 5001, 32 );
$GLOBALS['posts'] += $kRun;
$GLOBALS['adjacent_pool'] = [ ...$GLOBALS['adjacent_pool'], ...array_keys( $kRun ) ];
request();
$GLOBALS['adjacent_fails'] = 12;
foreach ( range( 5002, 5031 ) as $id ) {
    $retitle( $kRun[ $id ], new WP_Post( $id, 'post', 'publish', 0, 'k-' . $id, 0, $kRun[ $id ]->post_date, 'Retitled' ) );
}
$retitle( $news, $newsTitled );
fire( 'shutdown' );
unset( $GLOBALS['adjacent_fails'] );
assert_lookups( 59, 'a failing lookup counts toward the 60 lookups' );
if ( count( $GLOBALS['adjacent_attempts'] ) !== 60 || array_slice( $GLOBALS['adjacent_attempts'], 0, 2 ) !== [ 5002, 12 ]
    || ( $GLOBALS['scoped_purges'][1] ?? null ) !== urls( '/blog/k-5001/' ) ) {
    throw new RuntimeException( 'A failing lookup counts toward the 60 lookups: ' . json_encode( [ count( $GLOBALS['adjacent_attempts'] ), array_slice( $GLOBALS['adjacent_attempts'], 0, 2 ), $GLOBALS['scoped_purges'][1] ?? null ], JSON_UNESCAPED_SLASHES ) );
}

// A67 查詢的順序：依序改 news、delta、charlie、bravo 的標題。先查不限分類那條線的兩端（最早的 bravo 的上一篇、最晚的 delta 的
// 下一篇）；再輪流查其餘的不限分類查詢（依組的順序）與分類查詢：先是分類線的兩端（分類 5 從 bravo 到 news，分類 2 從 charlie 到
// delta），再依組的順序查其餘的（依線的順序會先查完分類 5 才查分類 2）。
$adjacentReset();
request();
$retitle( $news, $newsTitled );
foreach ( [ 504 => 'delta', 503 => 'charlie', 502 => 'bravo' ] as $id => $name ) {
    $retitle( $adjacentPosts[ $id ], new WP_Post( $id, 'post', 'publish', 0, $name, 3, $adjacentPosts[ $id ]->post_date, ucfirst( $name ) . '!' ) );
}
fire( 'shutdown' );
if ( $GLOBALS['adjacent_calls'] !== [
    [ 502, 'previous', null, [] ], [ 504, 'next', null, [] ],
    [ 12, 'previous', null, [] ], [ 502, 'previous', 'category', [ 5 ] ], [ 12, 'next', null, [] ], [ 12, 'next', 'category', [ 5 ] ],
    [ 504, 'previous', null, [] ], [ 503, 'previous', 'category', [ 2 ] ], [ 503, 'previous', null, [] ], [ 504, 'next', 'category', [ 2 ] ],
    [ 503, 'next', null, [] ], [ 12, 'previous', 'category', [ 5 ] ], [ 502, 'next', null, [] ], [ 504, 'previous', 'category', [ 2 ] ],
    [ 503, 'next', 'category', [ 2 ] ], [ 502, 'next', 'category', [ 5 ] ],
] || ( $GLOBALS['scoped_purges'][1] ?? null ) !== urls( '/blog/alpha/', '/blog/echo/', '/blog/hotel/', '/blog/india/' ) ) {
    throw new RuntimeException( 'Lookup order: ' . json_encode( [ $GLOBALS['adjacent_calls'], $GLOBALS['scoped_purges'][1] ?? null ], JSON_UNESCAPED_SLASHES ) );
}

// A68 分散的批次：一次移到回收桶 15 篇（m-9717 起每三篇一篇，依列表由新到舊），每篇在自己的分類 400～414，那個分類另外只有前面
// 一篇（m-9701～m-9715）與後面一篇（m-9761～m-9775）。分類線的兩端（30 次）與其餘的不限分類查詢輪流查：30 個網址裡，不限分類的
// 前後篇有 16 個（兩端 m-9716、m-9760，最晚 7 篇 m-9759～m-9741 其餘的 13 個前後篇，以及 m-9738 的上一篇 m-9737），不會被分類線的
// 兩端擠掉；分類的有 14 個。
$adjacentReset();
$mRun = $chain( 'm', 9701, 75 );
$GLOBALS['posts'] += $mRun;
$GLOBALS['adjacent_pool'] = array_keys( $mRun );
foreach ( range( 0, 14 ) as $k ) {
    $GLOBALS['terms'][ 400 + $k ] = new WP_Term( 'category', 400 + $k );
    foreach ( [ 9701 + $k, 9717 + 3 * $k, 9761 + $k ] as $id ) {
        $GLOBALS['object_terms'][ $id ] = [ 400 + $k ];
    }
}
request();
foreach ( range( 14, 0 ) as $k ) {
    $trashPost( 9717 + 3 * $k );
}
fire( 'shutdown' );
foreach ( range( 0, 14 ) as $k ) {
    unset( $GLOBALS['terms'][ 400 + $k ] );
}
assert_count( 0, 'trashing 15 spread posts in 15 categories' );
assert_lookups( 30, 'trashing 15 spread posts in 15 categories stops at 30 neighbours' );
$spreadTrash = array_map( static fn ( int $id ): string => home_url( '/blog/m-' . $id . '/' ), [
    9716, 9760, 9758, 9715, 9755, 9775, 9757, 9714, 9752, 9774, 9754, 9713, 9749, 9773, 9751,
    9712, 9746, 9772, 9748, 9711, 9743, 9771, 9745, 9710, 9740, 9770, 9742, 9709, 9737, 9769,
] );
if ( count( $GLOBALS['scoped_purges'] ) !== 2 || $GLOBALS['scoped_purges'][1] !== $spreadTrash ) {
    throw new RuntimeException( 'Trashing 15 spread posts in 15 categories: unexpected neighbours ' . json_encode( $GLOBALS['scoped_purges'][1] ?? null, JSON_UNESCAPED_SLASHES ) );
}

// A69 一組的查詢中途出錯（網站的 get_previous_post_where 篩選器只在同分類查詢時丟出例外）：那一組先前找到的前後篇照樣清除，其餘的
// 查詢略過（分類 5 的上一篇出錯，下一篇不查）。
$adjacentReset();
request();
$GLOBALS['filter_overrides']['get_previous_post_where'] = static function ( string $where, $inSameTerm = false ): string {
    if ( $inSameTerm ) {
        throw new RuntimeException( 'Term lookup failure' );
    }
    return $where;
};
$retitle( $news, $newsTitled );
fire( 'shutdown' );
if ( ( $GLOBALS['scoped_purges'][1] ?? null ) !== urls( '/blog/hotel/', '/blog/india/' ) || $GLOBALS['adjacent_attempts'] !== [ 12, 12, 12 ] ) {
    throw new RuntimeException( 'A group that fails halfway keeps what it found: ' . json_encode( [ $GLOBALS['scoped_purges'][1] ?? null, $GLOBALS['adjacent_attempts'] ], JSON_UNESCAPED_SLASHES ) );
}

// A70 文章與商品同一批、一篇在兩個分類：依序改 news、soap-d、echo（這裡在分類 2 與 5）、soap-b 的名稱。不限分類的兩端依類型各一組
// （文章 news 到 echo，商品 soap-b 到 soap-d）；其餘的不限分類查詢依組的順序（文章與商品穿插），與分類線的兩端輪流查。echo 是分類 2
// 的兩端，卻是分類 5 的最晚一組：它在分類 5 的上一篇不是兩端，排在最後依組的順序查。
$adjacentReset();
$GLOBALS['object_terms'][506] = [ 2, 5 ];
request();
$retitle( $news, $newsTitled );
$retitle( $soaps[604], new WP_Post( 604, 'product', 'publish', 0, 'soap-d', 0, '2026-08-04 10:00:00', 'Soap D' ) );
$retitle( $adjacentPosts[506], new WP_Post( 506, 'post', 'publish', 0, 'echo', 3, '2026-11-28 09:00:00', 'Echo!' ) );
$retitle( $soaps[602], new WP_Post( 602, 'product', 'publish', 0, 'soap-b', 0, '2026-08-02 10:00:00', 'Soap B' ) );
fire( 'shutdown' );
if ( $GLOBALS['adjacent_calls'] !== [
    [ 12, 'previous', null, [] ], [ 506, 'next', null, [] ], [ 602, 'previous', null, [] ], [ 604, 'next', null, [] ],
    [ 12, 'next', null, [] ], [ 12, 'previous', 'category', [ 5 ] ], [ 604, 'previous', null, [] ], [ 506, 'next', 'category', [ 5 ] ],
    [ 506, 'previous', null, [] ], [ 602, 'previous', 'product_cat', [ 11 ] ], [ 602, 'next', null, [] ], [ 604, 'next', 'product_cat', [ 11 ] ],
    [ 506, 'previous', 'category', [ 2 ] ], [ 506, 'next', 'category', [ 2 ] ],
    [ 12, 'next', 'category', [ 5 ] ], [ 604, 'previous', 'product_cat', [ 11 ] ], [ 506, 'previous', 'category', [ 5 ] ], [ 602, 'next', 'product_cat', [ 11 ] ],
] || ( $GLOBALS['scoped_purges'][1] ?? null ) !== urls( '/blog/hotel/', '/product/soap-a/', '/product/soap-e/', '/blog/india/', '/blog/bravo/', '/product/soap-c/', '/blog/delta/' ) ) {
    throw new RuntimeException( 'Posts and products, a post in two categories: ' . json_encode( [ $GLOBALS['adjacent_calls'], $GLOBALS['scoped_purges'][1] ?? null ], JSON_UNESCAPED_SLASHES ) );
}

// A72 移除的有兩篇（bravo 與 echo，都在分類 5），同一次請求又改了 20 篇其他文章的標題：移除那一類其餘的查詢（bravo 的下一篇
// charlie、echo 的上一篇 delta，以及兩篇在分類 5 裡夾著的 news）全部排在其他文章之前。其他文章接著先查兩端（q-4001、q-4059），
// 再依序查到 30 個網址為止，共 35 次。
$adjacentReset();
$GLOBALS['posts'] += $spread;
$GLOBALS['adjacent_pool'] = [ ...$GLOBALS['adjacent_pool'], ...array_keys( $spread ) ];
request();
$retitleSpread();
$trashPost( 502 );
$trashPost( 506 );
fire( 'shutdown' );
if ( count( $GLOBALS['scoped_purges'] ) !== 2
    || $GLOBALS['scoped_purges'][1] !== [ ...urls( '/blog/alpha/', '/blog/charlie/', '/blog/delta/', '/blog/news/' ), $spreadSequence[0], home_url( '/blog/q-4059/' ), ...array_slice( $spreadSequence, 1, 24 ) ] ) {
    throw new RuntimeException( 'Removed items keep their remaining lookups first: ' . json_encode( $GLOBALS['scoped_purges'][1] ?? null, JSON_UNESCAPED_SLASHES ) );
}
assert_lookups( 35, 'removed items keep their remaining lookups first' );

// A73 一組其餘的分類查詢依 adjacentJobs() 的順序：news 在分類 2、5 與標籤 6（篩選器加入 post_tag，而且排在 category 前面，與字母
// 順序相反），在三條線上都不是兩端。它的六次查詢依分類法（篩選器的順序）、詞彙 ID 由小到大、先上一篇再下一篇。
$adjacentReset();
$GLOBALS['object_terms'][12] = [ 2, 5, 6 ];
request();
$GLOBALS['filter_overrides']['ys_cache_adjacent_taxonomies'] = static fn ( array $taxonomies, string $type ): array => $type === 'post' ? [ 'post_tag', 'category' ] : $taxonomies;
foreach ( [ 501 => 'alpha', 502 => 'bravo', 503 => 'charlie' ] as $id => $name ) {
    $retitle( $adjacentPosts[ $id ], new WP_Post( $id, 'post', 'publish', 0, $name, 3, $adjacentPosts[ $id ]->post_date, ucfirst( $name ) . '!' ) );
}
$retitle( $news, $newsTitled );
foreach ( [ 504 => 'delta', 506 => 'echo' ] as $id => $name ) {
    $retitle( $adjacentPosts[ $id ], new WP_Post( $id, 'post', 'publish', 0, $name, 3, $adjacentPosts[ $id ]->post_date, ucfirst( $name ) . '!' ) );
}
fire( 'shutdown' );
$newsTermCalls = array_values( array_filter( $GLOBALS['adjacent_calls'], static fn ( array $call ): bool => $call[0] === 12 && $call[2] !== null ) );
if ( $newsTermCalls !== [ [ 12, 'previous', 'post_tag', [ 6 ] ], [ 12, 'next', 'post_tag', [ 6 ] ], [ 12, 'previous', 'category', [ 2 ] ], [ 12, 'next', 'category', [ 2 ] ],
    [ 12, 'previous', 'category', [ 5 ] ], [ 12, 'next', 'category', [ 5 ] ] ] ) {
    throw new RuntimeException( 'Remaining term lookups of a group follow adjacentJobs(): ' . json_encode( [ $newsTermCalls, $GLOBALS['adjacent_calls'] ] ) );
}

// A74 從單一分類零散挑選：x-9501～x-9620 單數在商品分類 31、雙數在 32，改分類 31 的 20 個（x-9503 起每六個一個）。80 次查詢都查到
// 不同的頁面，30 個網址就用完。不限分類的前後篇都在分類 32，只顯示同分類前後篇的佈景（Storefront、OceanWP）要靠分類查詢：先查
// 兩端（x-9502、x-9618），再一次一個輪流，不限分類的共 16 個、同分類的 14 個（先是分類線的兩端 x-9501 與 x-9619，再依組的順序）。
$adjacentReset();
$GLOBALS['terms'][31] = new WP_Term( 'product_cat', 31 );
$GLOBALS['terms'][32] = new WP_Term( 'product_cat', 32 );
$picks = [];
for ( $i = 0; $i < 120; $i++ ) {
    $id = 9501 + $i;
    $picks[ $id ] = new WP_Post( $id, 'product', 'publish', 0, 'x-' . $id, 0, sprintf( '2026-03-02 %02d:%02d:00', 8 + intdiv( $i, 10 ), $i % 10 ) );
    $GLOBALS['object_terms'][ $id ] = [ $id % 2 === 1 ? 31 : 32 ];
}
$GLOBALS['posts'] += $picks;
$GLOBALS['adjacent_pool'] = array_keys( $picks );
request();
foreach ( range( 9503, 9617, 6 ) as $id ) {
    $retitle( $picks[ $id ], new WP_Post( $id, 'product', 'publish', 0, 'x-' . $id, 0, $picks[ $id ]->post_date, 'Pick ' . $id ) );
}
fire( 'shutdown' );
unset( $GLOBALS['terms'][31], $GLOBALS['terms'][32] );
assert_count( 0, 'retitling 20 products picked from one category' );
assert_lookups( 30, 'retitling 20 products picked from one category stops at 30 neighbours' );
$pickNeighbours = array_map( static fn ( int $id ): string => home_url( '/product/x-' . $id . '/' ), [
    9502, 9618, 9504, 9501, 9508, 9619, 9510, 9505, 9514, 9507, 9516, 9511, 9520, 9513, 9522,
    9517, 9526, 9519, 9528, 9523, 9532, 9525, 9534, 9529, 9538, 9531, 9540, 9535, 9544, 9537,
] );
if ( count( $GLOBALS['scoped_purges'] ) !== 2 || $GLOBALS['scoped_purges'][1] !== $pickNeighbours ) {
    throw new RuntimeException( 'Retitling 20 products picked from one category: unexpected neighbours ' . json_encode( $GLOBALS['scoped_purges'][1] ?? null, JSON_UNESCAPED_SLASHES ) );
}

// A 段結束：還原 fixture。
$GLOBALS['posts'] = $fixturePosts;
$GLOBALS['object_terms'] = [ 12 => [ 5, 6 ], 21 => [ 9, 12 ] ];
unset( $GLOBALS['adjacent_pool'], $GLOBALS['logged_in'] );

// Polylang：固定網址與分類網址本來就是內容自己語言的，首頁、文章列表頁、商店頁、作者、日期與自訂文章類型的彙整在後台、REST、WP-CLI 與
// WP-Cron 裡卻都是預設語言的寫法，要另外清除內容所屬語言的那一份。以頁面呈現的彙整清它的翻譯（可以有自己的 slug），不是只換前綴。
// 同一篇文章的其他語言版本在語言切換與 hreflang 連到它，也一起清除。替身在這裡才宣告，前面的測試等於沒有 Polylang。
if ( ! function_exists( 'pll_get_post_language' ) ) {
    function pll_languages_list( array $args = [] ): array {
        return [ 'zh', 'en' ];
    }

    function pll_get_post_language( int $id, string $field = 'slug' ) {
        if ( ! empty( $GLOBALS['pll_language_fails'] ) ) {
            throw new RuntimeException( 'Polylang language lookup failure' );
        }
        return $GLOBALS['pll_posts'][ $id ] ?? false;
    }

    function pll_get_term_language( int $id, string $field = 'slug' ) {
        return $GLOBALS['pll_terms'][ $id ] ?? false;
    }

    function pll_get_post_translations( int $id ): array {
        foreach ( $GLOBALS['pll_groups'] as $group ) {
            if ( in_array( $id, $group, true ) ) {
                return $group;
            }
        }
        return isset( $GLOBALS['pll_posts'][ $id ] ) ? [ $GLOBALS['pll_posts'][ $id ] => $id ] : [];
    }

    /** 沒有翻譯，或頁面本身沒有語言時是 0。 */
    function pll_get_post( int $id, string $language = '' ): int {
        return pll_get_post_translations( $id )[ $language ] ?? 0;
    }

    /** 靜態首頁：英文首頁是 /en/home-en/。 */
    function pll_home_url( string $language = '' ): string {
        return home_url( language_prefix( $language ) . ( $language === 'en' ? '/home-en/' : '/' ) );
    }

    function PLL(): object {
        if ( ! empty( $GLOBALS['pll_fails'] ) ) {
            throw new RuntimeException( 'Polylang failure' );
        }
        // 跟 Polylang 一樣是同一個物件（$GLOBALS['polylang']）：curlang 是目前語言。
        return $GLOBALS['polylang'] ??= new class {
            public $curlang = null;
            public object $model;
            public object $links_model;

            public function __construct() {
                $this->model = new class {
                    public function get_language( $slug ) {
                        if ( $slug === ( $GLOBALS['pll_broken_language'] ?? '' ) ) {
                            throw new RuntimeException( 'Polylang language failure' );
                        }
                        return in_array( $slug, [ 'zh', 'en' ], true ) ? (object) [ 'slug' => $slug ] : false;
                    }
                };
                $this->links_model = new class {
                    /** 先去掉網址裡的語言前綴，再加上指定語言的。 */
                    public function switch_language_in_link( $url, object $language ): string {
                        $GLOBALS['pll_links'][] = $url;
                        return (string) preg_replace( '~\A(https://[^/]+)(?:/(?:zh|en)(?=/))?~', '$1' . language_prefix( $language->slug ), (string) $url );
                    }
                };
            }
        };
    }

    function get_post_status( int $id ): string|false {
        return isset( $GLOBALS['posts'][ $id ] ) ? $GLOBALS['posts'][ $id ]->post_status : false;
    }
}
require_once dirname( __DIR__ ) . '/src/YSCacheIntegrations.php';

$english = new WP_Post( 112, 'post', 'publish', 0, 'news-en', 3, '2026-11-20 08:00:00' );
$englishProduct = new WP_Post( 121, 'product', 'publish', 0, 'linen-shirt-en' );
$novel = new WP_Post( 151, 'novel', 'publish', 0, 'story-en' );
$GLOBALS['posts'] = $fixturePosts + [
    31 => new WP_Post( 31, 'page', 'publish', 0, 'shop' ),
    112 => $english, 121 => $englishProduct, 151 => $novel,
    130 => new WP_Post( 130, 'page', 'publish', 0, 'blog-en' ),
    131 => new WP_Post( 131, 'page', 'publish', 0, 'shop-en' ),
];
$GLOBALS['options'] = [ 'page_for_posts' => 30, 'woocommerce_shop_page_id' => 31 ];
$GLOBALS['pll_groups'] = [ [ 'zh' => 12, 'en' => 112 ], [ 'zh' => 30, 'en' => 130 ], [ 'zh' => 31, 'en' => 131 ] ];
$GLOBALS['pll_posts'] = [ 12 => 'zh', 112 => 'en', 30 => 'zh', 130 => 'en', 31 => 'zh', 131 => 'en', 151 => 'en' ];
$GLOBALS['pll_terms'] = [];
$GLOBALS['object_terms'] = [ 12 => [ 5, 6 ], 21 => [ 9, 12 ], 121 => [ 9, 12 ] ];
$siteArchives = urls( '/', '/blog/', '/author/3/', '/2026/', '/2026/11/', '/2026/11/20/' );
$englishArchives = urls( '/en/home-en/', '/en/blog-en/', '/en/author/3/', '/en/2026/', '/en/2026/11/', '/en/2026/11/20/' );
expect_scoped( [ ...urls( '/en/blog/news-en/' ), ...$siteArchives, ...$englishArchives, ...urls( '/blog/news/' ) ], 'wp_after_insert_post', $english->ID, $english, true, $english );
expect_scoped( [ ...$newsUrls, ...urls( '/en/blog/news-en/' ) ], 'wp_after_insert_post', $news->ID, $news, true, $news );
// 刪除一篇翻譯：其他語言版本的語言切換還連著它。
expect_scoped( [ ...urls( '/en/blog/news-en/' ), ...$siteArchives, ...$englishArchives, ...urls( '/blog/news/' ) ], 'before_delete_post', $english->ID, $english );
// 還沒公開的翻譯沒有頁面可清；文章列表頁沒有翻譯時不列入。
$GLOBALS['posts'][112] = new WP_Post( 112, 'post', 'draft', 0, 'news-en', 3, '2026-11-20 08:00:00' );
expect_scoped( $newsUrls, 'wp_after_insert_post', $news->ID, $news, true, $news );
$GLOBALS['posts'][112] = $english;
$GLOBALS['posts'][130] = new WP_Post( 130, 'page', 'draft', 0, 'blog-en' );
expect_scoped( [ ...urls( '/en/blog/news-en/' ), ...$siteArchives, ...urls( '/en/home-en/', '/en/author/3/', '/en/2026/', '/en/2026/11/', '/en/2026/11/20/', '/blog/news/' ) ],
    'wp_after_insert_post', $english->ID, $english, true, $english );
$GLOBALS['posts'][130] = new WP_Post( 130, 'page', 'publish', 0, 'blog-en' );
$GLOBALS['pll_groups'][1] = [ 'zh' => 30 ];
expect_scoped( [ ...urls( '/en/blog/news-en/' ), ...$siteArchives, ...urls( '/en/home-en/', '/en/author/3/', '/en/2026/', '/en/2026/11/', '/en/2026/11/20/', '/blog/news/' ) ],
    'wp_after_insert_post', $english->ID, $english, true, $english );
$GLOBALS['pll_groups'][1] = [ 'zh' => 30, 'en' => 130 ];
// 預設語言也使用前綴：沒有前綴的首頁與彙整只會轉址，帶前綴的才是訪客看到的。
$GLOBALS['pll_default_prefix'] = '/zh';
expect_scoped( urls( '/zh/blog/news/', '/', '/blog/', '/zh/blog/', '/author/3/', '/2026/', '/2026/11/', '/2026/11/20/', '/category/5/', '/category/4/', '/post_tag/6/',
    '/zh/', '/zh/author/3/', '/zh/2026/', '/zh/2026/11/', '/zh/2026/11/20/', '/en/blog/news-en/' ), 'wp_after_insert_post', $news->ID, $news, true, $news );
unset( $GLOBALS['pll_default_prefix'] );
// 自訂文章類型的彙整；沒有彙整的類型（網址是 false）不交給 Polylang 換算。
$GLOBALS['pll_links'] = [];
expect_scoped( urls( '/en/novels/story-en/', '/', '/en/home-en/' ), 'wp_after_insert_post', $novel->ID, $novel, true, $novel );
if ( $GLOBALS['pll_links'] !== [] ) {
    throw new RuntimeException( 'A type without an archive gives Polylang nothing to convert: ' . json_encode( $GLOBALS['pll_links'] ) );
}
$GLOBALS['novel_archive'] = home_url( '/novels/' );
expect_scoped( urls( '/en/novels/story-en/', '/', '/novels/', '/en/home-en/', '/en/novels/' ), 'wp_after_insert_post', $novel->ID, $novel, true, $novel );
unset( $GLOBALS['novel_archive'] );
// 沒有勾選翻譯的內容（免費版 Polylang 的 WooCommerce 商品）沒有語言，每種語言的首頁與商店頁都可能列出它。
expect_scoped( [ ...$productUrls, ...urls( '/en/home-en/', '/en/shop-en/' ) ], 'wp_after_insert_post', $product->ID, $product, true, $product );
expect_stock_scoped( [ ...$availabilityUrls, ...urls( '/en/home-en/', '/en/shop-en/' ) ], 'woocommerce_product_set_stock_status', $product->ID, 'outofstock', new WC_Product( $product->ID ) );
expect_stock_scoped( [ $productUrl ], 'woocommerce_product_set_stock', new WC_Product( $product->ID ) );
// 翻譯的商品（Polylang for WooCommerce）：庫存相同，其他語言的商品頁也顯示它；缺貨時另清它的語言的首頁與商店頁。
$GLOBALS['pll_posts'] += [ 21 => 'zh', 121 => 'en' ];
$GLOBALS['pll_groups'][] = [ 'zh' => 21, 'en' => 121 ];
expect_stock_scoped( urls( '/en/product/linen-shirt-en/', '/product/linen-shirt/' ), 'woocommerce_product_set_stock', new WC_Product( $englishProduct->ID ) );
expect_stock_scoped( urls( '/en/product/linen-shirt-en/', '/product/linen-shirt/', '/', '/shop/', '/product_cat/9/', '/product_cat/11/', '/product_tag/12/', '/en/home-en/', '/en/shop-en/' ),
    'woocommerce_product_set_stock_status', $englishProduct->ID, 'outofstock', new WC_Product( $englishProduct->ID ) );
// 分類縮圖：分類所屬語言的首頁與商店頁；沒有語言的分類是每種語言。
$GLOBALS['pll_terms'] = [ 9 => 'en' ];
expect_scoped( urls( '/product_cat/9/', '/product_cat/11/', '/', '/shop/', '/en/home-en/', '/en/shop-en/' ), 'updated_term_meta', 3, 9, 'thumbnail_id' );
$GLOBALS['pll_terms'] = [ 9 => 'zh' ];
expect_scoped( urls( '/product_cat/9/', '/product_cat/11/', '/', '/shop/' ), 'updated_term_meta', 3, 9, 'thumbnail_id' );
$GLOBALS['pll_terms'] = [];
expect_scoped( urls( '/product_cat/9/', '/product_cat/11/', '/', '/shop/', '/en/home-en/', '/en/shop-en/' ), 'updated_term_meta', 3, 9, 'thumbnail_id' );
// 文章列表頁、商店頁與首頁的翻譯跟它們一樣被那個語言的每一頁連到：改標題、網址或公開狀態時清除全站。
foreach ( [ 130 => 'blog-en', 131 => 'shop-en' ] as $id => $slug ) {
    expect_global( 'wp_after_insert_post', $id, new WP_Post( $id, 'page', 'publish', 0, $slug, post_title: 'New title' ), true, $GLOBALS['posts'][ $id ] );
}
// Polylang 出錯時照樣清除其他網址。
$GLOBALS['pll_fails'] = true;
request();
fire( 'wp_after_insert_post', $english->ID, $english, true, $english );
fire( 'shutdown' );
assert_count( 0, 'a failing Polylang does not purge the site' );
if ( array_diff( [ ...urls( '/en/blog/news-en/' ), ...$siteArchives ], $GLOBALS['scoped_purges'][0] ?? [] ) !== [] ) {
    throw new RuntimeException( 'A failing Polylang keeps the other addresses: ' . json_encode( $GLOBALS['scoped_purges'], JSON_UNESCAPED_SLASHES ) );
}
unset( $GLOBALS['pll_fails'] );
// 只有一種語言出錯（例如剛刪除）：其他語言照樣清除。商品沒有語言，每種語言都要清。
$GLOBALS['posts'] += [ 160 => new WP_Post( 160, 'product', 'publish', 0, 'soap' ) ];
$GLOBALS['pll_broken_language'] = 'zh';
expect_stock_scoped( urls( '/product/soap/', '/', '/shop/', '/product_cat/9/', '/product_cat/11/', '/product_tag/12/', '/en/home-en/', '/en/shop-en/' ),
    'woocommerce_product_set_stock_status', 160, 'outofstock', new WC_Product( 160 ) );
unset( $GLOBALS['pll_broken_language'] );
// 翻譯不含這篇文章自己；沒有翻譯時是空陣列。
if ( [ [ 112 ], [ 12 ], [] ] !== array_map( [ YangSheep\Cache\YSCacheIntegrations::class, 'polylangTranslations' ], [ 12, 112, 151 ] ) ) {
    throw new RuntimeException( 'List the translations of a post without the post itself' );
}

// 改文章的語言：Polylang 以 wp_set_object_terms() 先加入新語言、再移除舊語言，shutdown 時算出的已經全是新語言的網址。
// 舊語言那一側（舊網址、舊語言的首頁、文章列表頁、作者與日期彙整）要在第一次 add_term_relationship、資料庫還是舊語言時算出。
$moving = new WP_Post( 41, 'post', 'publish', 0, 'moving', 3, '2026-11-20 08:00:00' );
$GLOBALS['posts'][41] = $moving;
$GLOBALS['object_terms'][41] = [];
$moveLanguage = static function ( int $id, ?string $from, string $to, array $before = [] ): void {
    request();
    foreach ( $before as [ $hook, $object, $terms, $taxonomy ] ) {
        fire( $hook, $object, $terms, $taxonomy );
    }
    if ( $from === null ) {
        unset( $GLOBALS['pll_posts'][ $id ] );
    } else {
        $GLOBALS['pll_posts'][ $id ] = $from;
    }
    fire( 'add_term_relationship', $id, 201, 'language' );
    $GLOBALS['pll_posts'][ $id ] = $to;
    fire( 'added_term_relationship', $id, 201, 'language' );
    fire( 'delete_term_relationships', $id, [ 200 ], 'language' );
    fire( 'deleted_term_relationships', $id, [ 200 ], 'language' );
    fire( 'shutdown' );
};
$expectSet = static function ( array $expected, string $label ): void {
    assert_count( 0, $label . ' never purges the whole site' );
    $got = $GLOBALS['scoped_purges'][0] ?? [];
    sort( $got );
    sort( $expected );
    if ( count( $GLOBALS['scoped_purges'] ) !== 1 || $got !== array_values( array_unique( $expected ) ) ) {
        throw new RuntimeException( $label . ': unexpected targeted URLs ' . json_encode( $GLOBALS['scoped_purges'], JSON_UNESCAPED_SLASHES ) );
    }
};
$englishSide = urls( '/en/blog/moving/', '/', '/blog/', '/author/3/', '/2026/', '/2026/11/', '/2026/11/20/',
    '/en/home-en/', '/en/blog-en/', '/en/author/3/', '/en/2026/', '/en/2026/11/', '/en/2026/11/20/' );
// 預設語言也使用前綴：舊語言的首頁與彙整是 /zh/ 底下的那一份。
$GLOBALS['pll_default_prefix'] = '/zh';
$chineseSide = urls( '/zh/blog/moving/', '/', '/blog/', '/zh/blog/', '/author/3/', '/2026/', '/2026/11/', '/2026/11/20/',
    '/zh/', '/zh/author/3/', '/zh/2026/', '/zh/2026/11/', '/zh/2026/11/20/' );
$moveLanguage( 41, 'zh', 'en' );
$expectSet( [ ...$chineseSide, ...$englishSide, ...urls( '/zh/blog/' ) ], 'a post moved from Chinese to English' );
// 同一次請求先換分類再換語言（固定網址的防重不能擋掉語言）：舊語言那一側照樣算。
$moveLanguage( 41, 'zh', 'en', [ [ 'add_term_relationship', 41, 5, 'category' ], [ 'added_term_relationship', 41, 5, 'category' ] ] );
$expectSet( [ ...$chineseSide, ...$englishSide, ...urls( '/zh/blog/', '/category/5/', '/category/4/' ) ], 'a category and a language change in one request' );
unset( $GLOBALS['pll_default_prefix'] );
$GLOBALS['object_terms'][41] = [];
// 預設語言不帶前綴：舊的固定網址 /blog/moving/ 也要清。
$moveLanguage( 41, 'zh', 'en' );
$expectSet( [ ...urls( '/blog/moving/' ), ...$englishSide ], 'a post moved out of an unprefixed default language' );
// 同一篇文章在一次請求裡觸發多次語言掛鉤：舊語言那一側只算一次。
request();
$GLOBALS['pll_posts'][41] = 'zh';
fire( 'add_term_relationship', 41, 201, 'language' );
$calls = $GLOBALS['permalink_calls'];
fire( 'add_term_relationship', 41, 201, 'language' );
if ( $GLOBALS['permalink_calls'] !== $calls ) {
    throw new RuntimeException( 'The old language side of a post is computed once per request' );
}
// 原本沒有語言：不改成清每種語言，只清新語言那一側。
$moveLanguage( 41, null, 'en' );
$expectSet( $englishSide, 'a post that had no language' );
// Polylang 查不到舊語言時（例如出錯）不中斷儲存，新語言那一側照常清除。
request();
$GLOBALS['pll_posts'][41] = 'zh';
$GLOBALS['pll_language_fails'] = true;
fire( 'add_term_relationship', 41, 201, 'language' );
unset( $GLOBALS['pll_language_fails'] );
$GLOBALS['pll_posts'][41] = 'en';
fire( 'added_term_relationship', 41, 201, 'language' );
fire( 'shutdown' );
$expectSet( $englishSide, 'a failing Polylang language lookup' );
// 草稿、變體與圖片沒有自己的公開網址可清。
$GLOBALS['posts'][42] = new WP_Post( 42, 'post', 'draft', 0, 'unpublished', 3, '2026-11-20 08:00:00' );
foreach ( [ 42, 22, 18 ] as $id ) {
    $moveLanguage( $id, 'zh', 'en' );
    assert_count( 0, 'a language change of post ' . $id );
    assert_scoped( [], 'a language change of post ' . $id );
}
// 全站頁面（這裡是文章列表頁）換了語言：每一頁的連結都可能改變，清除全站。
$moveLanguage( 30, 'zh', 'en' );
assert_count( 1, 'a language change of the blog page' );
// 已確定清除全站時，不再計算舊語言那一側。
request();
fire( 'switch_theme' );
$GLOBALS['pll_posts'][41] = 'zh';
$GLOBALS['permalink_calls'] = 0;
fire( 'add_term_relationship', 41, 201, 'language' );
$GLOBALS['pll_posts'][41] = 'en';
fire( 'added_term_relationship', 41, 201, 'language' );
fire( 'shutdown' );
assert_count( 1, 'a language change after a site-wide change' );
if ( $GLOBALS['permalink_calls'] !== 0 ) {
    throw new RuntimeException( 'The old language side is not computed once the whole site is purged' );
}
$GLOBALS['pll_posts'][30] = 'zh';
unset( $GLOBALS['pll_posts'][41], $GLOBALS['pll_posts'][42], $GLOBALS['pll_posts'][22], $GLOBALS['pll_posts'][18] );

// A19 Polylang：上一篇／下一篇只找內容所屬的語言（Polylang 依目前語言加條件）。後台選了中文時改英文的文章，照樣找英文的前後篇，
// 查完還原目前語言。
$tales = [];
foreach ( [ 801 => 'zh-1', 802 => 'en-1', 803 => 'zh-2', 804 => 'en-2', 805 => 'zh-3', 806 => 'en-3' ] as $id => $name ) {
    $tales[ $id ] = new WP_Post( $id, 'novel', 'publish', 0, 'tale-' . $name, 0, sprintf( '2026-06-%02d 10:00:00', $id - 800 ) );
    $GLOBALS['pll_posts'][ $id ] = substr( $name, 0, 2 );
}
$GLOBALS['posts'] += $tales;
$GLOBALS['adjacent_pool'] = array_keys( $tales );
$GLOBALS['pll_adjacent'] = true;
PLL()->curlang = PLL()->model->get_language( 'zh' );
request();
// novel 不在預設的類型裡（ADJACENT_POST_TYPES）：網站以 ys_cache_purge_adjacent 開啟。
$GLOBALS['filter_overrides']['ys_cache_purge_adjacent'] = static fn ( bool $purge, WP_Post $post ): bool => $purge || $post->post_type === 'novel';
fire( 'pre_post_update', 804, [ 'post_title' => 'Tale', 'post_name' => 'tale-en-2', 'post_parent' => 0, 'post_status' => 'publish', 'post_type' => 'novel', 'post_date' => '2026-06-04 10:00:00' ] );
$GLOBALS['posts'][804] = new WP_Post( 804, 'novel', 'publish', 0, 'tale-en-2', 0, '2026-06-04 10:00:00', 'Tale' );
fire( 'wp_after_insert_post', 804, $GLOBALS['posts'][804], true, $tales[804] );
fire( 'shutdown' );
assert_scoped( [ urls( '/en/novels/tale-en-2/', '/', '/en/home-en/' ), urls( '/en/novels/tale-en-1/', '/en/novels/tale-en-3/' ) ],
    'Polylang: neighbours in the language of the post, not the current admin language' );
if ( ( PLL()->curlang->slug ?? null ) !== 'zh' ) {
    throw new RuntimeException( 'The current Polylang language is restored' );
}
PLL()->curlang = null;

// A20 改語言（41：中文改英文）：舊語言與新語言各自的前後篇；新語言或舊語言查詢出錯時只略過那一組（同一篇的另一組照查）。替身依目前
// 語言加條件（自己開啟，不靠 A19）。
$GLOBALS['pll_adjacent'] = true;
$GLOBALS['posts'] += [
    711 => new WP_Post( 711, 'post', 'publish', 0, 'zh-before', 3, '2026-11-19 10:00:00' ),
    712 => new WP_Post( 712, 'post', 'publish', 0, 'en-before', 3, '2026-11-18 10:00:00' ),
    713 => new WP_Post( 713, 'post', 'publish', 0, 'zh-after', 3, '2026-11-21 10:00:00' ),
    714 => new WP_Post( 714, 'post', 'publish', 0, 'en-after', 3, '2026-11-22 10:00:00' ),
];
$GLOBALS['pll_posts'] += [ 711 => 'zh', 712 => 'en', 713 => 'zh', 714 => 'en' ];
$GLOBALS['object_terms'][41] = [];
foreach ( [
    'both languages' => [ null, urls( '/blog/zh-before/', '/blog/zh-after/', '/en/blog/en-before/', '/en/blog/en-after/' ) ],
    'a failing new language' => [ 'en', urls( '/blog/zh-before/', '/blog/zh-after/' ) ],
    'a failing old language' => [ 'zh', urls( '/en/blog/en-before/', '/en/blog/en-after/' ) ],
] as $label => [ $broken, $neighbours ] ) {
    if ( $broken === null ) {
        unset( $GLOBALS['pll_broken_language'] );
    } else {
        $GLOBALS['pll_broken_language'] = $broken;
    }
    // 先算同樣條件下、沒有鄰居時的網址（Polylang 出錯也會少掉新語言的彙整），再比對多出來的前後篇。
    unset( $GLOBALS['adjacent_pool'] );
    $moveLanguage( 41, 'zh', 'en' );
    $baseline = $GLOBALS['scoped_purges'];
    $GLOBALS['adjacent_pool'] = [ 711, 712, 41, 713, 714 ];
    $moveLanguage( 41, 'zh', 'en' );
    if ( $GLOBALS['scoped_purges'] !== [ ...$baseline, $neighbours ] ) {
        throw new RuntimeException( 'Language change, ' . $label . ': ' . json_encode( $GLOBALS['scoped_purges'], JSON_UNESCAPED_SLASHES ) );
    }
}
unset( $GLOBALS['pll_broken_language'], $GLOBALS['adjacent_pool'], $GLOBALS['pll_adjacent'], $GLOBALS['pll_posts'][41] );

// A57 Polylang：查詢出錯時也還原目前語言（withLanguage() 的 finally）。
$GLOBALS['pll_adjacent'] = true;
$GLOBALS['adjacent_pool'] = array_keys( $tales );
PLL()->curlang = PLL()->model->get_language( 'zh' );
request();
$GLOBALS['filter_overrides']['ys_cache_purge_adjacent'] = static fn ( bool $purge, WP_Post $post ): bool => $purge || $post->post_type === 'novel';
$GLOBALS['adjacent_fails'] = 804;
$taleBefore = $GLOBALS['posts'][804];
fire( 'pre_post_update', 804, [ 'post_title' => 'Tale 2', 'post_name' => 'tale-en-2', 'post_parent' => 0, 'post_status' => 'publish', 'post_type' => 'novel', 'post_date' => '2026-06-04 10:00:00' ] );
$GLOBALS['posts'][804] = new WP_Post( 804, 'novel', 'publish', 0, 'tale-en-2', 0, '2026-06-04 10:00:00', 'Tale 2' );
fire( 'wp_after_insert_post', 804, $GLOBALS['posts'][804], true, $taleBefore );
fire( 'shutdown' );
unset( $GLOBALS['adjacent_fails'] );
assert_lookups( 0, 'a failing lookup in a pinned language' );
if ( ( PLL()->curlang->slug ?? null ) !== 'zh' ) {
    throw new RuntimeException( 'A failing lookup still restores the current Polylang language' );
}

// A58 Polylang 查語言出錯：當成沒有語言（不固定語言照樣查），不略過這篇。
PLL()->curlang = null;
request();
$GLOBALS['filter_overrides']['ys_cache_purge_adjacent'] = static fn ( bool $purge, WP_Post $post ): bool => $purge || $post->post_type === 'novel';
$GLOBALS['pll_language_fails'] = true;
$taleBefore = $GLOBALS['posts'][804];
fire( 'pre_post_update', 804, [ 'post_title' => 'Tale 3', 'post_name' => 'tale-en-2', 'post_parent' => 0, 'post_status' => 'publish', 'post_type' => 'novel', 'post_date' => '2026-06-04 10:00:00' ] );
$GLOBALS['posts'][804] = new WP_Post( 804, 'novel', 'publish', 0, 'tale-en-2', 0, '2026-06-04 10:00:00', 'Tale 3' );
fire( 'wp_after_insert_post', 804, $GLOBALS['posts'][804], true, $taleBefore );
fire( 'shutdown' );
unset( $GLOBALS['pll_language_fails'] );
assert_lookups( 2, 'a failing language lookup still looks up the neighbours without a language' );
unset( $GLOBALS['pll_adjacent'], $GLOBALS['adjacent_pool'] );

// A65 線依語言分開：同一次請求改 31 本連續的英文小說（l-9302～l-9332）與一本較晚的中文小說（9340）。中文那本自己一條線（前後是 9341
// 與 9342）；英文那條線的兩端照樣是 l-9301 與 l-9333。
$GLOBALS['pll_adjacent'] = true;
PLL()->curlang = null;
$novels = [];
for ( $i = 0; $i < 33; $i++ ) {
    $novels[ 9301 + $i ] = new WP_Post( 9301 + $i, 'novel', 'publish', 0, 'l-' . ( 9301 + $i ), 0, sprintf( '2026-05-01 %02d:%02d:00', 8 + intdiv( $i, 10 ), $i % 10 ) );
    $GLOBALS['pll_posts'][ 9301 + $i ] = 'en';
}
foreach ( [ 9340 => '2026-05-02 10:00:00', 9341 => '2026-04-30 10:00:00', 9342 => '2026-05-03 10:00:00' ] as $id => $date ) {
    $novels[ $id ] = new WP_Post( $id, 'novel', 'publish', 0, 'zh-' . $id, 0, $date );
    $GLOBALS['pll_posts'][ $id ] = 'zh';
}
$GLOBALS['posts'] += $novels;
$GLOBALS['adjacent_pool'] = array_keys( $novels );
request();
$GLOBALS['filter_overrides']['ys_cache_purge_adjacent'] = static fn ( bool $purge, WP_Post $post ): bool => $purge || $post->post_type === 'novel';
foreach ( [ ...range( 9302, 9332 ), 9340 ] as $id ) {
    $retitle( $novels[ $id ], new WP_Post( $id, 'novel', 'publish', 0, $novels[ $id ]->post_name, 0, $novels[ $id ]->post_date, 'Retitled' ) );
}
fire( 'shutdown' );
assert_lookups( 60, 'English and Chinese novels' );
if ( ( $GLOBALS['scoped_purges'][1] ?? null ) !== urls( '/en/novels/l-9301/', '/en/novels/l-9333/', '/novels/zh-9341/', '/novels/zh-9342/' ) ) {
    throw new RuntimeException( 'English and Chinese novels: unexpected neighbours ' . json_encode( $GLOBALS['scoped_purges'][1] ?? null, JSON_UNESCAPED_SLASHES ) );
}
unset( $GLOBALS['pll_adjacent'], $GLOBALS['adjacent_pool'] );

// A71 其餘的不限分類查詢依組的順序，不依語言：依序改英文 n-9402、中文 n-9412、英文 n-9403、中文 n-9413 的標題。每種語言先查兩端，
// 其餘的照標記的順序（英文與中文穿插），查到的都是同一批裡的文章。
$GLOBALS['pll_adjacent'] = true;
PLL()->curlang = null;
$mixed = [];
foreach ( [ 'en' => 9401, 'zh' => 9411 ] as $language => $first ) {
    for ( $i = 0; $i < 4; $i++ ) {
        $mixed[ $first + $i ] = new WP_Post( $first + $i, 'novel', 'publish', 0, 'n-' . ( $first + $i ), 0, sprintf( '2026-05-10 %02d:00:00', 9 + $i ) );
        $GLOBALS['pll_posts'][ $first + $i ] = $language;
    }
}
$GLOBALS['posts'] += $mixed;
$GLOBALS['adjacent_pool'] = array_keys( $mixed );
request();
$GLOBALS['filter_overrides']['ys_cache_purge_adjacent'] = static fn ( bool $purge, WP_Post $post ): bool => $purge || $post->post_type === 'novel';
foreach ( [ 9402, 9412, 9403, 9413 ] as $id ) {
    $retitle( $mixed[ $id ], new WP_Post( $id, 'novel', 'publish', 0, $mixed[ $id ]->post_name, 0, $mixed[ $id ]->post_date, 'Retitled' ) );
}
fire( 'shutdown' );
if ( $GLOBALS['adjacent_calls'] !== [
    [ 9402, 'previous', null, [] ], [ 9403, 'next', null, [] ], [ 9412, 'previous', null, [] ], [ 9413, 'next', null, [] ],
    [ 9402, 'next', null, [] ], [ 9412, 'next', null, [] ], [ 9403, 'previous', null, [] ], [ 9413, 'previous', null, [] ],
] || ( $GLOBALS['scoped_purges'][1] ?? null ) !== urls( '/en/novels/n-9401/', '/en/novels/n-9404/', '/novels/n-9411/', '/novels/n-9414/' ) ) {
    throw new RuntimeException( 'The remaining lookups by group, not by language: ' . json_encode( [ $GLOBALS['adjacent_calls'], $GLOBALS['scoped_purges'][1] ?? null ], JSON_UNESCAPED_SLASHES ) );
}
unset( $GLOBALS['pll_adjacent'], $GLOBALS['adjacent_pool'] );

// T 快取標籤：一次請求的變更換成其他頁面要找的標籤（YSCacheTags；標籤的寫法見 tests/tags.php）。整理成好讀的寫法比對：
// - shows 12：每一種顯示這篇內容的頁面；content 12：顯示它內文或摘要的；price 12：顯示它價格的。
// - links /blog/news：連到這個網址的頁面；cards /product/x：連結之後有價格的。
// - lists 12：列出它那一類內容的清單；values：依價格或評價決定的商品清單。
$assertTags = static function ( array $expected, string $label ): void {
    // 產生標籤時出錯會被略過（頁面等到期）：再算一次，讓錯誤丟出來。
    $tags = ( new ReflectionMethod( YSCacheInvalidation::class, 'changedTags' ) )->invoke( $GLOBALS['invalidation'] );
    if ( $GLOBALS['tagged'] !== ( $tags === [] ? [] : [ 1 => $tags ] ) ) {
        throw new RuntimeException( $label . ': the tags follow the first batch of URLs, got ' . json_encode( $GLOBALS['tagged'] ) );
    }
    $rest = $tags;
    $found = [];
    $take = static function ( string $name, array $needed ) use ( $tags, &$rest, &$found ): bool {
        if ( $needed === [] || array_diff( $needed, $tags ) !== [] ) {
            return false;
        }
        $rest = array_diff( $rest, $needed );
        $found[] = $name;
        return true;
    };
    $tagged = YangSheep\Cache\YSCacheTags::class;
    $changed = array_keys( ( new ReflectionProperty( YSCacheInvalidation::class, 'changes' ) )->getValue( $GLOBALS['invalidation'] ) );
    $items = array_map( 'intval', (array) preg_replace( '/\Aprice /', '', (array) preg_grep( '~\Aprice \d+\z~', $expected ) ) );
    foreach ( array_unique( [ ...$changed, ...$items ] ) as $id ) {
        if ( ! $take( 'shows ' . $id, $tagged::shownTags( $id ) ) ) {
            $take( 'content ' . $id, $tagged::shownTags( $id, 'c' ) );
            $take( 'price ' . $id, $tagged::shownTags( $id, 'p' ) );
        }
        if ( isset( $GLOBALS['posts'][ $id ] ) ) {
            $take( 'lists ' . $id, $tagged::listTags( $GLOBALS['posts'][ $id ] ) );
        }
    }
    foreach ( array_unique( (array) preg_replace( '/\A\w+ /', '', (array) preg_grep( '~\A(?:links|cards) ~', $expected ) ) ) as $path ) {
        $take( 'links ' . $path, $tagged::linkTags( home_url( $path ) ) ) || $take( 'cards ' . $path, $tagged::linkTags( home_url( $path ), true ) );
    }
    $take( 'values', [ '$product' ] );
    sort( $found );
    sort( $expected );
    if ( $found !== $expected || $rest !== [] ) {
        throw new RuntimeException( $label . ': expected ' . json_encode( $expected, JSON_UNESCAPED_SLASHES ) . ', got ' . json_encode( $found, JSON_UNESCAPED_SLASHES )
            . ' and ' . json_encode( array_values( $rest ), JSON_UNESCAPED_SLASHES ) );
    }
};
$tagSite = static function () use ( $fixturePosts ): void {
    $GLOBALS['posts'] = $fixturePosts;
    $GLOBALS['object_terms'] = [ 12 => [ 5, 6 ], 21 => [ 9, 12 ] ];
    $GLOBALS['options'] = [ 'home' => 'https://store.example.test', 'page_for_posts' => 30 ];
    $GLOBALS['db'] = $GLOBALS['pll_posts'] = $GLOBALS['pll_groups'] = $GLOBALS['pll_terms'] = $GLOBALS['post_meta'] = [];
    $GLOBALS['settings_rows'] = [];
    unset( $GLOBALS['category_permalinks'], $GLOBALS['date_permalinks'], $GLOBALS['author_permalinks'] );
};
/** 一次請求：$prepare 改網站的設定（request() 之前），$steps 觸發掛鉤。 */
$tagCase = static function ( string $label, array $expected, callable $steps, ?callable $prepare = null ) use ( $tagSite, $assertTags ): void {
    $tagSite();
    $prepare === null || $prepare();
    request();
    $steps();
    fire( 'shutdown' );
    assert_count( 0, $label );
    $assertTags( $expected, $label );
};
/** 依核心的順序更新一篇文章。$announced 為 false 時沒有 pre_post_update（外掛自己觸發 wp_after_insert_post）。 */
$edit = static function ( int $id, array $fields, bool $announced = true ): void {
    $before = $GLOBALS['posts'][ $id ];
    $after = clone $before;
    foreach ( $fields as $field => $value ) {
        $after->$field = $value;
    }
    if ( $announced ) {
        fire( 'pre_post_update', $id, get_object_vars( $after ) );
    }
    $GLOBALS['posts'][ $id ] = $after;
    if ( $after->post_status !== $before->post_status ) {
        fire( 'transition_post_status', $after->post_status, $before->post_status, $after );
    }
    fire( 'wp_after_insert_post', $id, $after, true, $before );
};
$with = static fn ( string $name, $value = true ): callable => static function () use ( $name, $value ): void {
    $GLOBALS[ $name ] = $value;
};

// T1 文章與頁面的欄位。只改留言、修改時間或沒有改變的儲存：其他頁面不變。
foreach ( [ true, false ] as $announced ) {
    $how = $announced ? '' : ' without pre_post_update';
    $tagCase( 'title' . $how, [ 'shows 12', 'links /blog/news' ], static fn () => $edit( 12, [ 'post_title' => 'News!' ], $announced ) );
    $tagCase( 'slug' . $how, [ 'shows 12', 'links /blog/news', 'links /blog/fresh-news' ], static fn () => $edit( 12, [ 'post_name' => 'fresh-news' ], $announced ) );
    $tagCase( 'password' . $how, [ 'shows 12', 'links /blog/news' ], static fn () => $edit( 12, [ 'post_password' => 'x' ], $announced ) );
    $tagCase( 'content' . $how, [ 'content 12' ], static fn () => $edit( 12, [ 'post_content' => 'More' ], $announced ) );
    // 摘要是卡片上的文字，佈景常直接印出（Kadence、OceanWP）或只在有摘要時才印（has_excerpt()，Astra）：記錄的那一端看不出來。
    $tagCase( 'excerpt' . $how, [ 'shows 12' ], static fn () => $edit( 12, [ 'post_excerpt' => 'More' ], $announced ) );
    $tagCase( 'author' . $how, [ 'shows 12' ], static fn () => $edit( 12, [ 'post_author' => 4 ], $announced ) );
    $tagCase( 'date' . $how, [ 'shows 12', 'lists 12' ], static fn () => $edit( 12, [ 'post_date' => '2026-09-01 08:00:00' ], $announced ) );
    $tagCase( 'no change' . $how, [], static fn () => $edit( 12, [], $announced ) );
    $tagCase( 'menu order' . $how, [ 'lists 10' ], static fn () => $edit( 10, [ 'menu_order' => 3 ], $announced ) );
    $tagCase( 'parent page' . $how, [ 'shows 10', 'links /about', 'lists 10' ], static fn () => $edit( 10, [ 'post_parent' => 30 ], $announced ) );
    $tagCase( 'post type' . $how, [ 'shows 12', 'links /blog/news', 'links /tomes/news', 'lists 12' ], static fn () => $edit( 12, [ 'post_type' => 'tome' ], $announced ) );
    $tagCase( 'title and content' . $how, [ 'shows 12', 'links /blog/news' ], static fn () => $edit( 12, [ 'post_title' => 'News!', 'post_content' => 'More' ], $announced ) );
    // 固定網址含日期或作者時，連到它的頁面也要更新（舊網址與新網址）。
    $tagCase( 'date in the address' . $how, [ 'shows 12', 'lists 12', 'links /blog/2026/11/news', 'links /blog/2026/09/news' ],
        static fn () => $edit( 12, [ 'post_date' => '2026-09-01 08:00:00' ], $announced ), $with( 'date_permalinks' ) );
    $tagCase( 'author in the address' . $how, [ 'shows 12', 'links /blog/by-3/news', 'links /blog/by-4/news' ],
        static fn () => $edit( 12, [ 'post_author' => 4 ], $announced ), $with( 'author_permalinks' ) );
    // 下架：連到它的頁面要拿掉連結；清單上的它由「顯示」找到，不必找沒有它的清單。
    $tagCase( 'unpublish' . $how, [ 'shows 12', 'links /blog/news' ], static fn () => $edit( 12, [ 'post_status' => 'draft' ], $announced ) );
}
$unpublished = static function ( string $status ) use ( $news ): callable {
    return static function () use ( $news, $status ): void {
        $GLOBALS['posts'][12] = clone $news;
        $GLOBALS['posts'][12]->post_status = $status;
    };
};
$tagCase( 'publish a draft', [ 'shows 12', 'links /blog/news', 'lists 12' ], static fn () => $edit( 12, [ 'post_status' => 'publish' ] ), $unpublished( 'draft' ) );
$tagCase( 'a scheduled post goes online', [ 'shows 12', 'links /blog/news', 'lists 12' ], static function () use ( $news ): void {
    $GLOBALS['posts'][12] = $news;
    fire( 'transition_post_status', 'publish', 'future', $news );
}, $unpublished( 'future' ) );
// 剛建立的文章還沒有頁面顯示它或連到它：只有清單會多出它。
$tagCase( 'a new post', [ 'lists 12' ], static function () use ( $news ): void {
    fire( 'transition_post_status', 'publish', 'new', $news );
    fire( 'wp_after_insert_post', 12, $news, false, null );
} );
$tagCase( 'move to trash', [ 'shows 12', 'links /blog/news', 'links /blog/news__trashed' ], static fn () => $trashNews() );
$tagCase( 'delete for good', [ 'shows 12', 'links /blog/news' ], static function () use ( $news ): void {
    fire( 'before_delete_post', 12, $news );
    fire( 'deleted_term_relationships', 12, [ 5 ], 'category' );
    unset( $GLOBALS['posts'][12] );
    fire( 'deleted_post', 12, $news );
} );
$tagCase( 'a comment', [], static fn () => fire( 'wp_insert_comment', 1, $GLOBALS['comments'][1] ) );
$tagCase( 'two posts', [ 'shows 12', 'links /blog/news', 'content 10' ], static function () use ( $edit ): void {
    $edit( 12, [ 'post_title' => 'News!' ] );
    $edit( 10, [ 'post_content' => 'More' ] );
} );

// T2 文章的 meta。SEO 欄位與頁面範本只影響自己的頁面；自訂欄位只有在同一次請求也儲存了那篇內容時才算（瀏覽計數由訪客的瀏覽寫入）。
$tagCase( 'featured image', [ 'shows 12' ], static fn () => fire( 'updated_post_meta', 1, 12, '_thumbnail_id', 18 ) );
$tagCase( 'SEO title', [], static fn () => fire( 'updated_post_meta', 1, 12, 'rank_math_title', 'x' ) );
$tagCase( 'page template', [], static fn () => fire( 'updated_post_meta', 1, 10, '_wp_page_template', 'wide.php' ) );
// Greenshift 在文章存完之後另外送出這一頁的 CSS；Bricks 換這一頁由誰顯示；Blocksy 的商品色塊也印在商品卡片上。
$tagCase( 'the CSS of a Greenshift page', [], static fn () => fire( 'updated_post_meta', 1, 10, '_gspb_post_css', '.a{color:red}' ) );
$tagCase( 'a page switched to Bricks', [], static fn () => fire( 'updated_post_meta', 1, 10, '_bricks_editor_mode', 'bricks' ) );
// Blocksy 把一頁的顯示設定放在同一個欄位：後台人員只改它時清那一頁；訪客瀏覽時 Blocksy 也會補寫，不清除。
foreach ( [ 'an editor' => true, 'a visitor' => false ] as $who => $editor ) {
    $tagCase( 'the Blocksy settings of a page, written by ' . $who, [], static function () use ( $editor ): void {
        $GLOBALS['can_edit'] = $editor;
        $GLOBALS['did_actions'] = [ 'init' => 1 ];
        fire( 'updated_post_meta', 1, 10, 'blocksy_post_meta_options', [ 'has_hero_section' => 'disabled' ] );
    } );
    $GLOBALS['did_actions'] = [];
    if ( in_array( get_permalink( 10 ), array_merge( ...$GLOBALS['scoped_purges'] ), true ) !== $editor ) {
        throw new RuntimeException( 'The Blocksy settings of a page, written by ' . $who . ': ' . json_encode( $GLOBALS['scoped_purges'] ) );
    }
}
$tagCase( 'the swatches of a product', [ 'shows 12' ], static fn () => fire( 'updated_post_meta', 1, 12, '_ct-woo-attributes-list', '[]' ) );
$tagCase( 'a field the site shows', [ 'shows 12' ], static function (): void {
    $GLOBALS['filter_overrides']['ys_cache_rendered_post_meta'] = static fn ( bool $rendered, string $key ): bool => $rendered || $key === '_badge';
    fire( 'updated_post_meta', 1, 12, '_badge', 'x' );
} );
foreach ( [ 'subtitle' => [ 'shows 12' ], '_internal' => [], 'rank_math_seo_score' => [] ] as $field => $expected ) {
    $tagCase( 'save a post with ' . $field, $expected, static function () use ( $edit, $field ): void {
        fire( 'updated_post_meta', 1, 12, $field, 'x' );
        $edit( 12, [] );
    } );
}
$tagCase( 'a view counter while another post is saved', [ 'content 10' ], static function () use ( $edit ): void {
    fire( 'updated_post_meta', 1, 12, 'views', '9' );
    $edit( 10, [ 'post_content' => 'More' ] );
} );
$tagCase( 'a custom field of a product saved through WooCommerce', [ 'shows 21', 'cards /product/linen-shirt' ], static function (): void {
    fire( 'woocommerce_before_product_object_save', new WC_Product( 21, [ 'weight' => '1' ] ) );
    fire( 'updated_post_meta', 1, 21, 'badge', 'x' );
    fire( 'woocommerce_update_product', 21, new WC_Product( 21 ) );
} );

// T3 分類、語言與其他關係。
$GLOBALS['terms'] += [ 17 => new WP_Term( 'product_cat', 17 ), 101 => new WP_Term( 'product_visibility', 101 ), 102 => new WP_Term( 'product_visibility', 102 ),
    104 => new WP_Term( 'product_visibility', 104 ), 105 => new WP_Term( 'product_visibility', 105 ) ];
$relate = static function ( int $id, array $add, array $remove, string $taxonomy ): void {
    foreach ( $add as $term ) {
        fire( 'add_term_relationship', $id, $term, $taxonomy );
        $GLOBALS['object_terms'][ $id ][] = $term;
        fire( 'added_term_relationship', $id, $term, $taxonomy );
    }
    if ( $remove !== [] ) {
        fire( 'delete_term_relationships', $id, $remove, $taxonomy );
        $GLOBALS['object_terms'][ $id ] = array_values( array_diff( $GLOBALS['object_terms'][ $id ], $remove ) );
        fire( 'deleted_term_relationships', $id, $remove, $taxonomy );
    }
};
$tagCase( 'a category', [ 'shows 12', 'lists 12' ], static fn () => $relate( 12, [ 2 ], [], 'category' ) );
$tagCase( 'a category in the address', [ 'shows 12', 'lists 12', 'links /blog/5/news', 'links /blog/6/news' ], static fn () => $relate( 12, [ 2 ], [ 5 ], 'category' ),
    $with( 'category_permalinks' ) );
$tagCase( 'a product category', [ 'shows 21', 'cards /product/linen-shirt', 'lists 21', 'values' ], static fn () => $relate( 21, [ 11 ], [], 'product_cat' ) );
$tagCase( 'a featured product', [ 'shows 21', 'cards /product/linen-shirt', 'lists 21', 'values' ], static fn () => $relate( 21, [ 102 ], [], 'product_visibility' ) );
$tagCase( 'a new star rating', [ 'price 21', 'cards /product/linen-shirt', 'values' ], static fn () => $relate( 21, [ 105 ], [ 104 ], 'product_visibility' ) );
$tagCase( 'in stock and no longer featured', [ 'shows 21', 'cards /product/linen-shirt', 'lists 21', 'values' ], static fn () => $relate( 21, [], [ 101, 102 ], 'product_visibility' ) );
$tagCase( 'a shipping class', [], static fn () => fire( 'added_term_relationship', 21, 16, 'product_shipping_class' ) );
$tagCase( 'a product type', [ 'price 21', 'cards /product/linen-shirt', 'values' ], static fn () => fire( 'added_term_relationship', 21, 18, 'product_type' ) );
$tagCase( 'a group of translations', [], static fn () => fire( 'added_term_relationship', 12, 19, 'post_translations' ) );
$tagCase( 'a language', [ 'shows 41', 'links /blog/moving', 'links /en/blog/moving', 'lists 41' ], static function () use ( $moving ): void {
    $GLOBALS['posts'][41] = $moving;
    $GLOBALS['object_terms'][41] = [];
    $GLOBALS['pll_posts'][41] = 'zh';
    fire( 'add_term_relationship', 41, 201, 'language' );
    $GLOBALS['pll_posts'][41] = 'en';
    fire( 'added_term_relationship', 41, 201, 'language' );
    fire( 'deleted_term_relationships', 41, [ 200 ], 'language' );
} );

// T4 商品：價格只影響顯示價格的頁面與依價格決定的清單；卡片的連結之後有價格，圖片或價格改變時也從連結找。
$card = [ 'price 21', 'cards /product/linen-shirt', 'values' ];
foreach ( [ '_price', '_regular_price', '_sale_price', '_wc_average_rating', '_wc_review_count' ] as $field ) {
    $tagCase( $field, $card, static fn () => fire( 'updated_post_meta', 1, 21, $field, '5' ) );
    $tagCase( $field . ' of a variation', $card, static fn () => fire( 'updated_post_meta', 1, 22, $field, '5' ) );
}
foreach ( [ '_thumbnail_id', '_product_image_gallery' ] as $field ) {
    $tagCase( $field . ' of a product', [ 'shows 21', 'cards /product/linen-shirt' ], static fn () => fire( 'updated_post_meta', 1, 21, $field, '18' ) );
    $tagCase( $field . ' of a variation', [ 'content 21' ], static fn () => fire( 'updated_post_meta', 1, 22, $field, '18' ) );
}
$crud = static function ( int $id, ?array $changes ): callable {
    return static function () use ( $id, $changes ): void {
        if ( $changes !== null ) {
            fire( 'woocommerce_before_product_object_save', new WC_Product( $id, array_fill_keys( $changes, 'x' ) ) );
        }
        fire( $id === 22 ? 'woocommerce_update_product_variation' : 'woocommerce_update_product', $id, new WC_Product( $id ) );
    };
};
$listed = [ 'shows 21', 'cards /product/linen-shirt', 'lists 21', 'values' ];
// 有貨狀態換了卡片上的按鈕，清單的內容與順序不變。
$button = [ 'price 21', 'cards /product/linen-shirt' ];
foreach ( [
    [ [ 'name', 'slug', 'status', 'parent_id', 'post_password' ], [ 'shows 21', 'links /product/linen-shirt' ] ],
    [ [ 'image_id', 'gallery_image_ids', 'short_description', 'a field of another plugin' ], [ 'shows 21', 'cards /product/linen-shirt' ] ],
    [ [ 'featured', 'catalog_visibility', 'date_created', 'category_ids', 'tag_ids', 'brand_ids' ], $listed ],
    [ [ 'menu_order' ], [ 'lists 21', 'values' ] ],
    [ [ 'description', 'default_attributes' ], [ 'content 21' ] ],
    [ [ 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to', 'tax_status', 'tax_class', 'average_rating', 'rating_counts', 'review_count' ], $card ],
    [ [ 'manage_stock', 'stock_status', 'backorders' ], $button ],
    // price 與 attributes 每次儲存可變商品都算改變（REST API 先把價格設成空字串；屬性是物件）：真的改變時有 _price 與 _product_attributes 的寫入。
    [ [ 'price', 'attributes', 'low_stock_amount', 'total_sales', 'date_modified', 'upsell_ids', 'cross_sell_ids', 'purchase_note', 'reviews_allowed', 'sold_individually',
        'weight', 'length', 'width', 'height', 'shipping_class_id', 'virtual', 'downloadable', 'downloads', 'download_limit', 'download_expiry' ], [] ],
] as [ $fields, $expected ] ) {
    foreach ( $fields as $field ) {
        // 與重量、庫存數量一起改：只有庫存欄位的儲存另外處理（T5）。
        $tagCase( 'WooCommerce saves ' . $field, $expected, $crud( 21, [ $field, 'weight', 'stock_quantity' ] ) );
    }
}
$tagCase( 'WooCommerce saves unknown changes', [ 'shows 21', 'cards /product/linen-shirt' ], $crud( 21, null ) );
$tagCase( 'WooCommerce saves a price and a description', [ ...$card, 'content 21' ], $crud( 21, [ 'sale_price', 'description' ] ) );
$tagCase( 'WooCommerce saves a variation price', $card, $crud( 22, [ 'regular_price' ] ) );
$tagCase( 'WooCommerce saves a variation description', [ 'content 21' ], $crud( 22, [ 'description' ] ) );
$tagCase( 'WooCommerce saves a variation weight', [], $crud( 22, [ 'weight' ] ) );
$tagCase( 'WooCommerce saves the backorders of a variation', [ 'content 21' ], $crud( 22, [ 'backorders' ] ) );
$tagCase( 'the attributes of a product', [ 'content 21' ], static fn () => fire( 'updated_post_meta', 1, 21, '_product_attributes', [ 'size' => [] ] ) );
$tagCase( 'a product without attributes', [], static fn () => fire( 'added_post_meta', 1, 21, '_product_attributes', [] ) );
// 可變與組合商品的價格由子商品算出：WooCommerce 每次儲存都先刪除全部 _price 再逐筆加回，和這次請求開始時不同才算改價。
$prices = static function ( int $id, string ...$prices ): void {
    if ( get_post_meta( $id, '_price' ) !== [] ) {
        fire( 'delete_post_meta', [ '7', '8' ], $id, '_price', '' );
        $GLOBALS['post_meta'][ $id ]['_price'] = [];
        fire( 'deleted_post_meta', [ '7', '8' ], $id, '_price', '' );
    }
    foreach ( $prices as $price ) {
        $GLOBALS['post_meta'][ $id ]['_price'][] = $price;
        fire( 'added_post_meta', 9, $id, '_price', $price );
    }
    fire( 'woocommerce_updated_product_price', $id );
};
$range = static function (): void {
    $GLOBALS['post_meta'][21]['_price'] = [ '200', '90' ];
};
$tagCase( 'the same prices again', [], static fn () => $prices( 21, '90', '200' ), $range );
$tagCase( 'another range of prices', $card, static fn () => $prices( 21, '90', '180' ), $range );
$tagCase( 'the first price', $card, static fn () => $prices( 21, '90' ) );
$tagCase( 'the last price is gone', $card, static fn () => $prices( 21 ), $range );
$tagCase( 'another range and back', [], static function () use ( $prices ): void {
    $prices( 21, '90', '180' );
    $prices( 21, '90', '200' );
}, $range );
$tagCase( 'another range of a product that is not public', [], static fn () => $prices( 21, '90', '180' ), static function () use ( $range, $product ): void {
    $range();
    $GLOBALS['posts'][21] = clone $product;
    $GLOBALS['posts'][21]->post_status = 'draft';
} );
$tagCase( 'a variation without a price', $card, static function (): void {
    fire( 'delete_post_meta', [ '5' ], 22, '_price', '' );
    fire( 'deleted_post_meta', [ '5' ], 22, '_price', '' );
} );
foreach ( [ 'the same prices' => [ '200', [] ], 'another range' => [ '180', $card ] ] as $what => [ $highest, $expected ] ) {
    $tagCase( $what . ' written at shutdown after a stock write', $expected, static function () use ( $prices, $highest ): void {
        fire( 'woocommerce_variation_set_stock', new WC_Product( 22 ) );
        add_action( 'shutdown', static fn () => $prices( 21, '90', $highest ), 10, 0 );
    }, $range );
}
$tagCase( 'a variation is added', [ 'content 21' ], static fn () => fire( 'transition_post_status', 'publish', 'new', $variation ) );
$tagCase( 'publish a product', [ 'shows 24', 'links /product/coming-soon', 'lists 24', 'values' ], static fn () => $edit( 24, [ 'post_status' => 'publish' ] ) );
// 組合商品的價格區間由子商品算出。
$grouped = static function (): void {
    $GLOBALS['posts'][50] = new WP_Post( 50, 'product', 'publish', 0, 'gift-set' );
    $GLOBALS['object_terms'][50] = [ 17 ];
    $GLOBALS['db']['grouped'] = [ 50 => [ 21 ] ];
};
$set = [ 'price 50', 'cards /product/gift-set' ];
$tagCase( 'a price inside a grouped product', [ ...$card, ...$set ], static fn () => fire( 'updated_post_meta', 1, 21, '_price', '5' ), $grouped );
$tagCase( 'another range inside a grouped product', [ ...$card, ...$set ], static fn () => $prices( 21, '90', '180' ), static function () use ( $grouped, $range ): void {
    $grouped();
    $range();
} );
$tagCase( 'a name inside a grouped product', [ 'shows 21', 'links /product/linen-shirt' ], static fn () => $edit( 21, [ 'post_title' => 'Shirt' ] ), $grouped );
$tagCase( 'unpublish a product of a grouped product', [ 'shows 21', 'links /product/linen-shirt', 'values', ...$set ], static fn () => $edit( 21, [ 'post_status' => 'draft' ] ), $grouped );
$tagCase( 'publish a product of a grouped product', [ 'shows 24', 'links /product/coming-soon', 'lists 24', 'values', ...$set ], static fn () => $edit( 24, [ 'post_status' => 'publish' ] ),
    static function () use ( $grouped ): void {
        $grouped();
        $GLOBALS['db']['grouped'] = [ 50 => [ 21, 24 ] ];
    } );
$tagCase( 'delete a product of a grouped product', [ 'shows 21', 'links /product/linen-shirt', ...$set, 'values' ], static fn () => fire( 'before_delete_post', 21, $product ), $grouped );

// T5 庫存：數量只在商品自己的頁面；有貨狀態換了卡片上的按鈕。隱藏缺貨商品的商店，賣完的商品從顯示它的頁面消失（顧客下單就會發生，不必更新
// 沒有它的清單），恢復有貨時才再出現在清單裡；變體缺貨只改價格區間。
$hidden = static function (): void {
    $GLOBALS['options']['woocommerce_hide_out_of_stock_items'] = 'yes';
};
$status = static fn ( int $id, string $to = 'outofstock' ): callable => static function () use ( $id, $to ): void {
    $GLOBALS['post_meta'][ $id ]['_stock_status'] = [ $to ];
    fire( $id === 22 ? 'woocommerce_variation_set_stock_status' : 'woocommerce_product_set_stock_status', $id, $to, new WC_Product( $id ) );
};
$tagCase( 'a stock quantity', [], static fn () => fire( 'woocommerce_product_set_stock', new WC_Product( 21 ) ) );
$tagCase( 'out of stock', $button, $status( 21 ) );
$tagCase( 'out of stock in a shop that hides it', [ 'shows 21', 'cards /product/linen-shirt' ], $status( 21 ), $hidden );
foreach ( [ 'instock', 'onbackorder' ] as $to ) {
    $tagCase( 'now ' . $to, $button, $status( 21, $to ) );
    $tagCase( 'now ' . $to . ' in a shop that hides products out of stock', $listed, $status( 21, $to ), $hidden );
}
$tagCase( 'a variation out of stock', [], $status( 22 ) );
$tagCase( 'a variation out of stock in a shop that hides it', $card, $status( 22 ), $hidden );
$tagCase( 'a variation and then the product', $button, static function () use ( $status ): void {
    $status( 22 )();
    $status( 21 )();
    $status( 22 )();
} );
$tagCase( 'out of stock inside a grouped product', $button, $status( 21 ), $grouped );
$tagCase( 'out of stock inside a grouped product in a shop that hides it', [ 'shows 21', 'cards /product/linen-shirt', 'values', ...$set ], $status( 21 ),
    static function () use ( $grouped, $hidden ): void {
        $grouped();
        $hidden();
    } );
$tagCase( 'a grouped product and a product inside it, in a shop that hides them', [ 'shows 21', 'cards /product/linen-shirt', 'shows 50', 'cards /product/gift-set' ],
    static function () use ( $status ): void {
        $status( 50 )();
        $status( 21 )();
    }, static function () use ( $grouped, $hidden ): void {
        $grouped();
        $hidden();
    } );
$tagCase( 'a translated product shares the stock', [ ...$button, 'price 121', 'cards /en/product/linen-shirt-en' ], $status( 21 ), static function () use ( $englishProduct ): void {
    $GLOBALS['posts'][121] = $englishProduct;
    $GLOBALS['pll_posts'] = [ 21 => 'zh', 121 => 'en' ];
    $GLOBALS['pll_groups'] = [ [ 'zh' => 21, 'en' => 121 ] ];
} );
// 庫存寫入之後在 shutdown 改的價格，沒有 WooCommerce 的同步訊號：當成改價。
$tagCase( 'a price written at shutdown', $card, static function (): void {
    fire( 'woocommerce_product_set_stock', new WC_Product( 21 ) );
    add_action( 'shutdown', static fn () => fire( 'updated_post_meta', 2, 21, '_price' ), 10, 0 );
} );

// T6 圖片：換檔案或替代文字時，用到它的頁面都要更新；剛上傳的與補產生缺少的尺寸不算。
$used = static function (): void {
    $GLOBALS['db'] = [ 'thumbnails' => [ 18 => [ 12 ] ], 'galleries' => [ 18 => [ 21 ] ] ];
};
$usedTags = [ 'shows 12', 'shows 21', 'cards /product/linen-shirt' ];
foreach ( [ '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_image_alt' ] as $field ) {
    $tagCase( $field . ' of an image in use', $usedTags, static fn () => fire( 'updated_post_meta', 1, 18, $field, 'x' ), $used );
    $tagCase( $field . ' of an attached image', [ 'content 21' ], static fn () => fire( 'updated_post_meta', 1, 20, $field, 'x' ) );
}
$tagCase( 'the image of a variation', [ 'content 21' ], static fn () => fire( 'updated_post_meta', 1, 20, '_wp_attached_file', 'x' ), static function () use ( $productImage ): void {
    $GLOBALS['posts'][20] = clone $productImage;
    $GLOBALS['posts'][20]->post_parent = 22;
} );
$tagCase( 'delete an image in use', $usedTags, static fn () => fire( 'delete_attachment', 18, $media ), $used );
$tagCase( 'delete an attached image', [ 'content 21' ], static fn () => fire( 'delete_attachment', 20, $productImage ) );
$tagCase( 'the caption of an image in use', $usedTags, static function () use ( $media ): void {
    $after = clone $media;
    $after->post_excerpt = 'Caption';
    fire( 'attachment_updated', 18, $after, $media );
}, $used );
$tagCase( 'a new upload', [], static function () use ( $productImage ): void {
    fire( 'added_post_meta', 1, 20, '_wp_attached_file', '2026/12/new.jpg' );
    fire( 'transition_post_status', 'inherit', 'new', $productImage );
    fire( 'wp_after_insert_post', 20, $productImage, false, null );
    fire( 'added_post_meta', 2, 20, '_wp_attachment_metadata', [ 'width' => 1 ] );
} );
$tagCase( 'the first alternative text of an attached image', [ 'content 21' ], static fn () => fire( 'added_post_meta', 1, 20, '_wp_attachment_image_alt', 'Soap' ) );
$tagCase( 'a missing size made for a visitor', [], static function (): void {
    $GLOBALS['action_stack'][] = 'wp_get_attachment_image_src';
    fire( 'updated_post_meta', 1, 18, '_wp_attachment_metadata', [] );
    fire( 'updated_post_meta', 1, 20, '_wp_attachment_metadata', [] );
    array_pop( $GLOBALS['action_stack'] );
}, $used );

// T7 送出的時機：沒有逐頁清除（回呼回傳 false）或改為清除全站時不送標籤；標籤出錯時前後篇照樣清除。
$tagSite();
request();
$GLOBALS['scoped_result'] = false;
$edit( 12, [ 'post_title' => 'News!' ] );
fire( 'shutdown' );
if ( $GLOBALS['tagged'] !== [] ) {
    throw new RuntimeException( 'No cache tags when nothing was purged page by page' );
}
foreach ( [ 'switch_theme', 'updated_option' ] as $hook ) {
    $tagSite();
    request();
    $edit( 12, [ 'post_title' => 'News!' ] );
    fire( $hook, 'blogname', 'a', 'b' );
    fire( 'shutdown' );
    assert_count( 1, 'a title and ' . $hook );
    if ( $GLOBALS['tagged'] !== [] ) {
        throw new RuntimeException( 'No cache tags when the whole site is purged by ' . $hook );
    }
}
$adjacentReset();
$GLOBALS['options'] = [ 'home' => 'https://store.example.test', 'page_for_posts' => 30 ];
request();
$GLOBALS['tags_fail'] = true;
$edit( 12, [ 'post_title' => 'News!' ] );
fire( 'shutdown' );
unset( $GLOBALS['tags_fail'], $GLOBALS['adjacent_pool'] );
if ( array_keys( $GLOBALS['tagged'] ) !== [ 1 ] || ( $GLOBALS['scoped_purges'][1] ?? null ) !== $newsNeighbours ) {
    throw new RuntimeException( 'Failing cache tags keep the neighbours: ' . json_encode( $GLOBALS['scoped_purges'], JSON_UNESCAPED_SLASHES ) );
}

// P1 其他外掛清除指定的頁面（ys_cache_purge_urls）：只清這些網址，不找其他頁面、不清全站。查詢字串與片段去掉（同一個路徑的各種參數一起清），
// 以 / 開頭的路徑換成本站網址，直接寫中文與大寫的百分比編碼都換成 WordPress 的寫法，重複的只留一個。
$tagSite();
$purge = static function ( array $expected, string $label, ...$args ): void {
    request();
    fire( 'ys_cache_purge_urls', ...$args );
    assert_scoped( [], $label . ' before shutdown' );
    fire( 'shutdown' );
    assert_count( 0, $label );
    assert_scoped( $expected === [] ? [] : [ $expected ], $label );
    if ( $GLOBALS['tagged'] !== [] ) {
        throw new RuntimeException( $label . ': only the given pages' );
    }
};
$purge( urls( '/models/', '/models/a100/' ), 'two addresses', urls( '/models/', '/models/a100/' ) );
$purge( urls( '/models/' ), 'one address', home_url( '/models/' ) );
$purge( urls( '/' ), 'the site address without a path', [ home_url( '' ), home_url( '' ) . '?page=2' ] );
$purge( urls( '/models/', '/' ), 'paths', [ ' /models/ ', "/\n" ] );
$purge( urls( '/models/', '/models/a100/' ), 'query strings and fragments', [ home_url( '/models/?page=2' ), '/models/#top', '/models/a100/?a=/b/#c' ] );
$purge( urls( '/%e5%9e%8b%e8%99%9f/', '/%e5%9e%8b%e8%99%9f/a100/' ), 'Chinese paths', [ '/型號/', home_url( '/%E5%9E%8B%E8%99%9F/' ), home_url( '/型號/a100/' ) ] );
$purge( [], 'nothing to clear', [ '', ' ', '?x=1', '#top', 'models/', 'mailto:a@example.test', 12, null, [ '/models/' ], '//store.example.test/models/' ] );
// 網域後面多一個斜線（home_url( '/' ) . '/models/'）是同一頁，不是首頁；路徑中間重複的斜線也只留一個，與 WordPress 的轉址相同。
$purge( urls( '/models/', '/models/a100/' ), 'double slashes', [ home_url( '/' ) . '/models/', '/models//a100//' ] );
// 少了結尾斜線：照網站的固定網址補上（主機層與 CDN 以完整網址清除，沒有斜線的網址只是轉址），檔名除外。固定網址沒有斜線的網站照給的寫法。
$purge( urls( '/models/', '/models/a100/', '/models/list.html', '/models/v1.2/' ), 'missing trailing slashes',
    [ '/models', home_url( '/models/a100' ), '/models/list.html', '/models/v1.2/' ] );
$GLOBALS['wp_rewrite']->use_trailing_slashes = false;
$purge( urls( '/models', '/models/a100/' ), 'permalinks without a trailing slash', [ '/models', '/models/a100/' ] );
$GLOBALS['wp_rewrite']->use_trailing_slashes = true;
// 別的外掛掛在 user_trailingslashit 上卻忘了回傳：照給的寫法清除，不出錯。
$GLOBALS['slash_lost'] = true;
$purge( urls( '/models', '/models/a100/' ), 'no answer about the trailing slash', [ '/models', '/models/a100/' ] );
$GLOBALS['slash_lost'] = false;
// WordPress 還沒有建立固定網址物件時（外掛一載入就清除）：照給的寫法，不出現警告。
$rewrite = $GLOBALS['wp_rewrite'];
unset( $GLOBALS['wp_rewrite'] );
$purge( urls( '/models' ), 'before WordPress has its permalink object', '/models' );
$GLOBALS['wp_rewrite'] = $rewrite;
$purge( [], 'no address', null );
$purge( [], 'an empty list', [] );
request();
fire( 'ys_cache_purge_urls', '/models/' );
fire( 'ys_cache_purge_urls', [ '/files/' ] );
fire( 'shutdown' );
assert_scoped( [ urls( '/models/', '/files/' ) ], 'Several calls in one request are cleared together' );
assert_content( [ true ], 'Given pages are a content change' );
request();
fire( 'ys_cache_purge_urls', array_map( static fn ( int $i ): string => '/models/' . $i . '-x/', range( 1, 301 ) ) );
fire( 'shutdown' );
assert_count( 1, 'More than 300 addresses clear the whole site' );
assert_why( 'many' );
// 不是本站的網址（YSCache::ownAddress()）不算：不計入 300 個，單獨給時也不帶出「永遠清除」的頁面。
$GLOBALS['own_address'] = static fn ( string $url ): ?string => preg_match( '~\Ahttps://(?:store|alias)\.example\.test(/.*)~', $url, $part ) === 1 ? home_url( $part[1] ) : null;
$GLOBALS['always_purge'] = static fn (): array => [ '/always/' ];
$purge( urls( '/models/', '/always/' ), 'addresses of other sites are not counted',
    [ '/models/', ...array_map( static fn ( int $i ): string => 'https://other.example.test/' . $i . '/', range( 1, 301 ) ) ] );
$purge( [], 'only an address of another site', 'https://other.example.test/models/' );
$purge( urls( '/models/', '/always/' ), 'an alias of this site is written as the site itself', [ 'https://alias.example.test/models/', '/models/' ] );
unset( $GLOBALS['own_address'], $GLOBALS['always_purge'] );
// WordPress 裝在子目錄：完整網址與帶子目錄的路徑照舊，其他路徑從網站的根目錄算起。
$GLOBALS['home_base'] = '/blog';
$GLOBALS['options']['home'] = 'https://store.example.test/blog';
$purge( urls( '/models/', '/models/a100/', '/files/', '/', '/blogger/' ), 'WordPress in a sub-directory',
    [ home_url( '/models/' ), '/models/a100/', '/blog/files/', '/', '/blogger/' ] );
// 子目錄的名稱是中文（網站位址存成中文或大寫的百分比編碼）：帶子目錄的路徑也不會再加一次。
foreach ( [ '/部落格', '/%E9%83%A8%E8%90%BD%E6%A0%BC' ] as $directory ) {
    $GLOBALS['options']['home'] = 'https://store.example.test' . $directory;
    $GLOBALS['home_base'] = '/%e9%83%a8%e8%90%bd%e6%a0%bc';
    $purge( urls( '/models/', '/files/', '/news/' ), 'a sub-directory with a Chinese name: ' . $directory,
        [ $GLOBALS['options']['home'] . '/models/', '/部落格/files/', '/news/' ] );
}
unset( $GLOBALS['home_base'] );
$GLOBALS['options']['home'] = 'https://store.example.test';

// P2 有自己網址、但不是 WordPress 文章的內容改變（ys_cache_item_changed）：清它自己的頁面，再找出連到它的頁面。
$tagCase( 'an item with its own address', [ 'links /models/a100' ], static fn () => fire( 'ys_cache_item_changed', home_url( '/models/a100/' ) ) );
assert_scoped( [ urls( '/models/a100/' ) ], 'The item itself is cleared at once' );
$tagCase( 'items as paths', [ 'links /models/a100', 'links /%e5%9e%8b%e8%99%9f/b200' ], static fn () => fire( 'ys_cache_item_changed', [ '/models/a100/?color=red', '/型號/b200/' ] ) );
assert_scoped( [ urls( '/models/a100/', '/%e5%9e%8b%e8%99%9f/b200/' ) ], 'The items are cleared at once' );
$tagCase( 'an item and a list page', [ 'links /models/a100' ], static function (): void {
    fire( 'ys_cache_purge_urls', [ '/models/' ] );
    fire( 'ys_cache_item_changed', '/models/a100/' );
} );
assert_scoped( [ urls( '/models/', '/models/a100/' ) ], 'The list page is cleared with the item' );
$tagCase( 'an item together with a post', [ 'shows 12', 'links /blog/news', 'links /models/a100' ], static function () use ( $edit ): void {
    $edit( 12, [ 'post_title' => 'News!' ] );
    fire( 'ys_cache_item_changed', '/models/a100/' );
} );
expect_nothing( 'ys_cache_item_changed', [ null, 7, '' ] );
// 商品的編號（可以不給）：只印著購買按鈕、沒有連結的頁面也找得到。
$tagCase( 'an item with its number', [ 'price 40', 'links /models/a100' ], static fn () => fire( 'ys_cache_item_changed', '/models/a100/', 40 ) );
$tagCase( 'items with their numbers', [ 'price 40', 'price 41', 'links /models/a100', 'links /models/a200' ],
    static fn () => fire( 'ys_cache_item_changed', [ '/models/a100/', '/models/a200/' ], [ 40, '41', 0, -3, 'x', null, [ 5 ] ] ) );

// YS CART 的商品只有庫存改變（其他外掛同步庫存）：清商品頁，以及連到它或印著它的購買按鈕的頁面，不清整站。
// 代稱是中文，或關閉友善連結時，YS CART 連到 /shop/?product=；舊連結 /shop/<代稱>/ 一樣打得開，兩種都清。
// 問不到網址（YS CART 換了介面）：不知道是哪幾頁，清整站。
expect_global( 'ys_ec_product_saved', 31, [ 'stock_qty' => 4 ], true );
assert_why( 'ys_ec_product_saved 31' );
if ( ! class_exists( 'YangSheep\\Ecommerce\\Models\\YSProduct' ) ) {
    final class FixtureYsStockProduct {
        public static int $lookups = 0;

        public static function find( int $id ): ?object {
            self::$lookups++;
            if ( $id === 34 ) {
                throw new RuntimeException( 'YS CART failed' );
            }
            $slug = [ 31 => 'linen-shirt', 32 => '%e8%a5%af%e8%a1%ab', 33 => '' ][ $id ] ?? ( $id >= 1000 ? 'item-' . $id : null );
            return $slug === null ? null : (object) [ 'id' => $id, 'slug' => $slug, 'status' => 'publish' ];
        }
    }
    final class FixtureYsStockResolver {
        public static function product_preview_url( string $slug, int $id ): string {
            return home_url( preg_match( '~\A[a-z0-9][a-z0-9_-]*\z~', $slug ) === 1 ? '/shop/' . $slug . '/' : '/shop/?product=' . $id );
        }
    }
    final class FixtureYsStockRouting {
        public static function route_base(): string {
            return 'shop';
        }
    }
    class_alias( FixtureYsStockProduct::class, 'YangSheep\\Ecommerce\\Models\\YSProduct' );
    class_alias( FixtureYsStockResolver::class, 'YangSheep\\Ecommerce\\Services\\Setup\\YSPageResolver' );
    class_alias( FixtureYsStockRouting::class, 'YangSheep\\Ecommerce\\Bootstrap\\YSShopRoutingBootstrap' );
}
$tagCase( 'a restocked YS CART product', [ 'price 31', 'links /shop/linen-shirt' ], static fn () => fire( 'ys_ec_product_saved', 31, [ 'stock_qty' => 4 ], true ) );
assert_scoped( [ urls( '/shop/linen-shirt/' ) ], 'The product page is cleared at once' );
assert_content( [ true ], 'Stock of YS CART counts as a content change, like its own notices' );
$tagCase( 'a restocked product with a Chinese address', [ 'price 32', 'links /shop', 'links /shop/%e8%a5%af%e8%a1%ab' ], static fn () => fire( 'ys_ec_product_saved', 32, [ 'stock_qty' => 4 ], true ) );
assert_scoped( [ urls( '/shop/', '/shop/%e8%a5%af%e8%a1%ab/' ) ], 'Both addresses of the product are cleared' );
$tagCase( 'a restocked product without a slug', [ 'price 33', 'links /shop' ], static fn () => fire( 'ys_ec_product_saved', 33, [ 'stock_qty' => 4 ], true ) );
expect_nothing( 'ys_ec_product_saved', 99, [ 'stock_qty' => 4 ], true );
// 值沒有變時 YS CART 照樣通知，updated_at 是上次改變的時間（網站時區）。同步程式常常每次都重寫所有商品：上次改變早於任何一份副本（最久 12 小時，
// 多算一小時給日光節約）時不清。其他的照樣清：3.0.5.1 的訂單不通知，上一次同步也可能被主機中止，那次的頁面還沒有清過。
$ago = static fn ( int $seconds ): string => ( new DateTimeImmutable( '@' . ( time() - $seconds ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
$stock = [ 'stock_reserved' => 5, 'low_stock_threshold' => 4 ];
foreach ( [ 13 * 3600 + 60, 86400, 400 * 86400 ] as $seconds ) {
    expect_nothing( 'ys_ec_product_saved', 31, [ 'updated_at' => $ago( $seconds ) ] + $stock, true );
}
foreach ( [ $ago( 0 ), $ago( 300 ), $ago( 13 * 3600 - 60 ), $ago( -300 ), '', null, 1700000000, [ '2020-01-01 00:00:00' ], '2020', '0000-00-00 00:00:00' ] as $at ) {
    $tagCase( 'reserved stock, last changed at ' . json_encode( $at ), [ 'price 31', 'links /shop/linen-shirt' ], static fn () => fire( 'ys_ec_product_saved', 31, [ 'updated_at' => $at ] + $stock, true ) );
}
// 處理完的改變不再清：每十分鐘重寫一次庫存的同步程式，同一次改變不會清好幾次。處理完是整站清除過（最近幾次清除的紀錄），或商品的頁面清了、
// 連到它的頁面也排入了（真的 noteItems()、itemTime()，在設定資料表）。
$handled = static function ( ?int $site, array $items = [] ): void {
    $clear = static fn ( int $ago ): array => [ 'first' => time() - 90000, 'last' => time() - $ago, 'count' => 3, 'reason' => 'many ' . $ago, 'source' => 'cron' ];
    $GLOBALS['options']['ys_cache_clears'] = $site === null ? [] : [ $clear( $site ), $clear( 40000 ) ];
    $GLOBALS['settings_rows'] = [];
    foreach ( $items as $id => $ago ) {
        YangSheep\Cache\Database\YSCacheSettingsRepo::noteItems( [ $id ], time() - $ago );
    }
};
$noted = static fn ( int $id = 31 ): int => YangSheep\Cache\Database\YSCacheSettingsRepo::itemTime( $id );
$sync = static fn ( int $id, int $seconds ): array => [ 'ys_ec_product_saved', $id, [ 'updated_at' => $ago( $seconds ) ] + $stock, true ];
$shirt = [ 'price 31', 'links /shop/linen-shirt' ];
FixtureYsStockProduct::$lookups = 0;
$handled( 100 );
expect_nothing( ...$sync( 31, 300 ) );
if ( FixtureYsStockProduct::$lookups !== 0 ) {
    throw new RuntimeException( 'No product is looked up when the whole site was cleared after the change' );
}
$handled( null, [ 31 => 100, 32 => 200 ] );
expect_nothing( ...$sync( 31, 300 ) );
expect_nothing( ...$sync( 32, 300 ) );
foreach ( [
    'stock that changed after the site was cleared'      => [ 50, static fn () => $handled( 100 ) ],
    'stock that changed after its last change was dealt with' => [ 50, static fn () => $handled( null, [ 31 => 100 ] ) ],
    'only another product was dealt with'                => [ 300, static fn () => $handled( null, [ 32 => 100, 3 => 100, 311 => 100 ] ) ],
    'the site was cleared in the future'                 => [ 300, static fn () => $handled( -500 ) ],
    'the product was dealt with in the future'           => [ 300, static fn () => $handled( null, [ 31 => -500 ] ) ],
    // 商品頁也會因為別的原因清除（清除此頁；代稱是數字時和商店頁同一組），那時連到它的頁面沒有清。
    'only its page was purged since'                     => [ 300, static function () use ( $handled ): void {
        $handled( null );
        foreach ( [ '/shop/linen-shirt/', '/shop/', '/' ] as $path ) {
            YangSheep\Cache\Database\YSCacheSettingsRepo::invalidatePage( $path, false );
        }
    } ],
] as $label => [ $seconds, $prepare ] ) {
    $tagCase( $label, $shirt, static fn () => fire( ...$sync( 31, $seconds ) ), $prepare );
}
// 看不懂改變的時間；和處理在同一秒，分不出先後。
foreach ( [ static fn () => $handled( 100 ), static fn () => $handled( null, [ 31 => 100 ] ) ] as $prepare ) {
    foreach ( [ '', null, '2020', '0000-00-00 00:00:00' ] as $at ) {
        $tagCase( 'dealt with, but the time of the change cannot be read: ' . json_encode( $at ), $shirt,
            static fn () => fire( 'ys_ec_product_saved', 31, [ 'updated_at' => $at ] + $stock, true ), $prepare );
    }
}
$local = static fn ( int $at ): string => ( new DateTimeImmutable( '@' . $at ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
$tagCase( 'cleared in the second of the change', $shirt, static fn () => fire( 'ys_ec_product_saved', 31, [ 'updated_at' => $local( $GLOBALS['options']['ys_cache_clears'][0]['last'] ) ] + $stock, true ),
    static fn () => $handled( 300 ) );
$tagCase( 'dealt with in the second of the change', $shirt, static fn () => fire( 'ys_ec_product_saved', 31, [ 'updated_at' => $local( $noted() ) ] + $stock, true ),
    static fn () => $handled( null, [ 31 => 300 ] ) );
// 清除之後記下：處理到清除開始的那一刻。清除期間又改變的（3.0.5.1 的訂單不通知），下一次同步還要清。
$GLOBALS['slow_purge'] = 20;
$tagCase( 'a slow purge', $shirt, static fn () => fire( ...$sync( 31, 5 ) ) );
unset( $GLOBALS['slow_purge'], $GLOBALS['clock'] );
if ( abs( $noted() - time() ) > 5 || $noted( 32 ) !== 0 ) {
    throw new RuntimeException( 'The product is dealt with up to the start of the purge: ' . ( $noted() - time() ) );
}
expect_nothing( ...$sync( 31, 5 ) );
$tagCase( 'another plugin gives the number', $shirt, static fn () => fire( 'ys_cache_item_changed', '/shop/linen-shirt/', 31 ) );
if ( abs( $noted() - time() ) > 5 ) {
    throw new RuntimeException( 'A change that another plugin reports with the number of the product is dealt with too' );
}
// 對方給的網址不是商品自己的頁面、只是兩個網址之中的一個，或沒有這件商品：商品頁沒有清，不能記。
foreach ( [ [ '/models/a100/', 31 ], [ '/shop/', 32 ], [ '/models/a100/', 99 ] ] as [ $url, $id ] ) {
    $tagSite();
    request();
    fire( 'ys_cache_item_changed', $url, $id );
    fire( 'shutdown' );
    if ( $noted( $id ) !== 0 ) {
        throw new RuntimeException( 'The page of the product was not cleared: ' . $url . ' ' . $id );
    }
}
$tagSite();
request();
fire( 'ys_cache_item_changed', [ '/shop/', '/shop/襯衫/' ], 32 );
fire( 'shutdown' );
if ( abs( $noted( 32 ) - time() ) > 5 ) {
    throw new RuntimeException( 'Every address of the product was given' );
}
// 一次同步很多件：每一件都記，時間是清除開始的那一刻，不是請求開始的時候。
$tagSite();
request();
$_SERVER['REQUEST_TIME'] = time() - 600;
fire( ...$sync( 31, 5 ) );
fire( ...$sync( 32, 5 ) );
fire( 'shutdown' );
if ( abs( $noted( 31 ) - time() ) > 5 || abs( $noted( 32 ) - time() ) > 5 ) {
    throw new RuntimeException( 'Every product of the sync is dealt with up to the start of the purge' );
}
// 沒有做完的不記：查標籤時出錯、沒有逐頁清除（關閉自動清除）、改為清除整站，或只要求清除那一頁。
foreach ( [
    'the tags fail'               => [ $shirt, 0, static function () use ( $sync ): void { $GLOBALS['tags_fail'] = true; fire( ...$sync( 31, 5 ) ); } ],
    'no page was cleared'         => [ [], 0, static function () use ( $sync ): void { $GLOBALS['scoped_result'] = false; fire( ...$sync( 31, 5 ) ); } ],
    'the whole site instead'      => [ $shirt, 1, static function () use ( $sync ): void { $GLOBALS['tagged_result'] = true; fire( ...$sync( 31, 5 ) ); } ],
    'only the page was asked for' => [ [], 0, static function (): void { fire( 'ys_cache_purge_urls', '/shop/linen-shirt/' ); } ],
] as $label => [ $tags, $whole, $steps ] ) {
    $tagSite();
    request();
    $steps();
    fire( 'shutdown' );
    unset( $GLOBALS['tags_fail'] );
    assert_count( $whole, $label );
    $tags === [] || $assertTags( $tags, $label );
    if ( $noted() !== 0 || ( $tags === [] && $GLOBALS['tagged'] !== [] ) ) {
        throw new RuntimeException( 'Not noted as dealt with: ' . $label );
    }
}
// 一次記很多件：分批寫入。
$tagSite();
$GLOBALS['settings_writes'] = 0;
YangSheep\Cache\Database\YSCacheSettingsRepo::noteItems( range( 1, 700 ), 1700000000 );
YangSheep\Cache\Database\YSCacheSettingsRepo::noteItems( [], 1700000000 );
if ( [ $noted( 1 ), $noted( 300 ), $noted( 301 ), $noted( 700 ), $noted( 701 ), $GLOBALS['settings_writes'] ] !== [ 1700000000, 1700000000, 1700000000, 1700000000, 0, 3 ] ) {
    throw new RuntimeException( 'Every product is noted, 300 at a time' );
}
// 日光節約結束的那一小時，同一個當地時間出現兩次：算後面那一次，剛發生的改變不會被當成一小時前就處理過。
$GLOBALS['timezone'] = 'America/New_York';
$twice = 1793514600; // 2026-11-01 01:30:00 -0500，一小時前也是 01:30:00
$GLOBALS['clock'] = $twice + 5 - time();
if ( $local( $twice ) !== '2026-11-01 01:30:00' || $local( $twice - 3600 ) !== '2026-11-01 01:30:00' ) {
    throw new RuntimeException( 'The hour that happens twice: ' . $local( $twice ) );
}
foreach ( [ 600 => false, 3 => true ] as $before => $done ) {
    // 在第二次的 01:30 之前 10 分鐘處理過一次（還沒有這次改變），或之後 2 秒處理過。
    $prepare = static fn () => YangSheep\Cache\Database\YSCacheSettingsRepo::noteItems( [ 31 ], $twice + 5 - $before );
    $steps = static fn () => fire( 'ys_ec_product_saved', 31, [ 'updated_at' => '2026-11-01 01:30:00' ] + $stock, true );
    if ( ! $done ) {
        $tagCase( 'changed in the hour that happens twice', $shirt, $steps, $prepare );
        continue;
    }
    $tagSite();
    $prepare();
    expect_nothing( 'ys_ec_product_saved', 31, [ 'updated_at' => '2026-11-01 01:30:00' ] + $stock, true );
}
$tagCase( 'changed in the hour that happens twice, after the site was cleared', $shirt,
    static fn () => fire( 'ys_ec_product_saved', 31, [ 'updated_at' => '2026-11-01 01:30:00' ] + $stock, true ),
    static function () use ( $twice ): void {
        $GLOBALS['options']['ys_cache_clears'] = [ [ 'first' => $twice - 600, 'last' => $twice - 600, 'count' => 1, 'reason' => 'many', 'source' => 'cron' ] ];
    } );
unset( $GLOBALS['timezone'], $GLOBALS['clock'] );
$tagSite();
// 庫存以外的任何欄位都清整站：卡片、組合與嵌入的按鈕都可能印著它。
foreach ( [ 'title', 'slug', 'status', 'price', 'sale_price', 'sale_price_from', 'sale_price_to', 'image_url', 'backorder_mode', 'preorder_limit', 'category_ids', 'no_tier_discount' ] as $field ) {
    expect_global( 'ys_ec_product_saved', 31, [ 'stock_qty' => 4, $field => '1', 'updated_at' => '2026-12-01 08:00:00' ], true );
}
// 沒有列出欄位（匯入檔改了規格）：查得到商品也清整站，卡片與組合都可能印著規格的價格。
expect_global( 'ys_ec_product_saved', 31, [], true );
expect_global( 'ys_ec_product_saved', 31, [ 'updated_at' => '2026-12-24 11:45:14' ], true );
expect_global( 'ys_ec_product_saved', 31, [ 'stock_qty' => 4 ], false );
// YS CART 自己出錯：匯入照常做完，清整站。
expect_global( 'ys_ec_product_saved', 34, [ 'stock_qty' => 4 ], true );
// 組合購（3.0.6）打開時清整站：組合的頁面與卡片看成員的庫存，頁面上卻看不出含有哪些成員。關著時照舊。
if ( ! class_exists( 'YangSheep\\Ecommerce\\Services\\Combo\\YSComboFeature' ) ) {
    final class FixtureYsComboFeature {
        public static function enabled(): bool {
            return $GLOBALS['ys_combos'] ?? throw new RuntimeException( 'YS CART failed' );
        }
    }
    class_alias( FixtureYsComboFeature::class, 'YangSheep\\Ecommerce\\Services\\Combo\\YSComboFeature' );
}
$GLOBALS['ys_combos'] = true;
expect_global( 'ys_ec_product_saved', 31, [ 'stock_qty' => 4 ], true );
$tagCase( 'another plugin gives the number while combos are on', $shirt, static fn () => fire( 'ys_cache_item_changed', '/shop/linen-shirt/', 31 ) );
if ( $noted() !== 0 ) {
    throw new RuntimeException( 'The pages of the combos were not cleared' );
}
$handled( null, [ 31 => 100 ] );
expect_global( ...$sync( 31, 300 ) );
$handled( 100 );
expect_nothing( ...$sync( 31, 300 ) );
$handled( null );
$GLOBALS['ys_combos'] = null;
expect_global( 'ys_ec_product_saved', 31, [ 'stock_qty' => 4 ], true );
$GLOBALS['ys_combos'] = false;
$tagCase( 'a restocked product while combos are off', [ 'price 31', 'links /shop/linen-shirt' ], static fn () => fire( 'ys_ec_product_saved', 31, [ 'stock_qty' => 4 ], true ) );
// 大量匯入：超過 300 件改為清整站，之後的商品不再查。
request();
FixtureYsStockProduct::$lookups = 0;
foreach ( range( 1000, 1999 ) as $id ) {
    fire( 'ys_ec_product_saved', $id, [ 'stock_qty' => 4 ], true );
}
fire( 'shutdown' );
assert_count( 1, 'Stock of a thousand products clears the whole site once' );
assert_scoped( [], 'Stock of a thousand products clears the whole site once' );
if ( FixtureYsStockProduct::$lookups !== 301 ) {
    throw new RuntimeException( 'A large stock import looks up 301 products, not ' . FixtureYsStockProduct::$lookups );
}
request();
fire( 'ys_ec_product_saved', 31, [ 'price' => 34 ], true );
FixtureYsStockProduct::$lookups = 0;
fire( 'ys_ec_product_saved', 31, [ 'stock_qty' => 4 ], true );
fire( 'shutdown' );
assert_count( 1, 'A price and a stock change clear the whole site' );
if ( FixtureYsStockProduct::$lookups !== 0 ) {
    throw new RuntimeException( 'No product is looked up when the whole site is cleared anyway' );
}

// T8 TranslatePress：各語言的網址也算連到它的頁面。替身在最後才宣告，前面的測試等於沒有 TranslatePress。
if ( ! class_exists( 'TRP_Translate_Press' ) ) {
    final class TRP_Translate_Press {
        public static function get_trp_instance(): self {
            return new self();
        }

        public function get_component( string $name ): ?object {
            return $name !== 'url_converter' ? null : new class {
                public function get_url_for_language( string $language, string $url ): string {
                    return $language === 'de_DE' ? str_replace( [ '.test/', '/news', '/linen-shirt' ], [ '.test/de/', '/neues', '/leinenhemd' ], $url ) : $url;
                }
            };
        }
    }
}
$german = static function (): void {
    $GLOBALS['options']['trp_settings'] = [ 'publish-languages' => [ 'zh_TW', 'de_DE' ] ];
};
$tagCase( 'a title on a translated site', [ 'shows 12', 'links /blog/news', 'links /de/blog/neues' ], static fn () => $edit( 12, [ 'post_title' => 'News!' ] ), $german );
$tagCase( 'a slug on a translated site', [ 'shows 12', 'links /blog/news', 'links /de/blog/neues', 'links /blog/fresh', 'links /de/blog/fresh' ],
    static fn () => $edit( 12, [ 'post_name' => 'fresh' ] ), $german );
$tagCase( 'a price on a translated site', [ ...$card, 'cards /de/product/leinenhemd' ], static fn () => fire( 'updated_post_meta', 1, 21, '_price', '5' ), $german );
$tagCase( 'an item on a translated site', [ 'links /models/linen-shirt', 'links /de/models/leinenhemd' ], static fn () => fire( 'ys_cache_item_changed', '/models/linen-shirt/' ), $german );
$tagCase( 'a category in the address on a translated site', [ 'shows 12', 'lists 12', 'links /blog/5/news', 'links /de/blog/5/neues', 'links /blog/6/news', 'links /de/blog/6/neues' ],
    static fn () => $relate( 12, [ 2 ], [ 5 ], 'category' ), static function () use ( $german ): void {
        $german();
        $GLOBALS['category_permalinks'] = true;
    } );

echo "Content invalidation checks passed.\n";
