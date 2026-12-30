<?php
/** F5 「永遠清除」的網址：正規化與驗證、設定頁存檔錯誤回報、YSCacheInvalidation::pageUrls() 加入與庫存區分、WP Rocket 匯入。 */

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

use YangSheep\Cache\Admin\YSCacheAdmin;
use YangSheep\Cache\Database\YSCacheSettingsRepo;
use YangSheep\Cache\Migration\YSCacheImportSettings;
use YangSheep\Cache\YSCache;
use YangSheep\Cache\YSCacheInvalidation;

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'YS_CACHE_VERSION', 'test' );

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
        public string $post_date = '2026-01-01 00:00:00',
        public string $post_title = '',
        public string $post_excerpt = '',
        public string $post_content = '',
        public int $menu_order = 0,
        public string $post_password = ''
    ) {}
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
    public function get_id(): int { return $this->id; }
    public function get_changes(): array { return $this->changes; }
}

final class AdminJsonResponse extends RuntimeException {
    public function __construct( public bool $ok, public array $data, public int $status ) {}
}

function __( $text, $domain = '' ) { return $text; }
function _x( $text, $context, $domain = '' ) { return $text; }
function _n( $single, $plural, $number, $domain = '' ) { return $number === 1 ? $single : $plural; }
function wp_get_list_item_separator() { return ', '; }
function sanitize_email( $email ) { return filter_var( $email, FILTER_VALIDATE_EMAIL ) ?: ''; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_check_invalid_utf8( $value ) { return preg_match( '//u', (string) $value ) === 1 ? (string) $value : ''; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
function is_multisite() { return false; }
function current_user_can( $cap ) { return true; }
function check_ajax_referer( $action, $field, $stop = true ) { return true; }
function user_trailingslashit( $url ) { return rtrim( (string) $url, '/\\' ) . '/'; }
function home_url( $path = '/' ) { return rtrim( $GLOBALS['home_url'], '/' ) . $path; }
function get_option( $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
function get_site_option( $name, $default = false ) { return $default; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function do_action( $hook, ...$args ) {}
function add_action( $hook, $callback, $priority = 10, $accepted = 1 ) { $GLOBALS['actions'][ $hook ][ $priority ][] = [ $callback, $accepted ]; }
function add_filter( $hook, $callback, $priority = 10, $accepted = 1 ) {}
function wp_send_json_success( $data ) { throw new AdminJsonResponse( true, (array) $data, 200 ); }
function wp_send_json_error( $data, $status = 400 ) { throw new AdminJsonResponse( false, (array) $data, (int) $status ); }
function get_post( $id ) { return $GLOBALS['posts'][ (int) $id ] ?? null; }
function get_post_meta( $id, $key, $single = false ) { return $single ? '' : []; }
function get_post_type_object( $type ) { return (object) [ 'public' => in_array( $type, [ 'post', 'page', 'product' ], true ) ]; }
function is_post_type_viewable( $type ) { return is_object( $type ) ? ! empty( $type->public ) : in_array( $type, [ 'post', 'page', 'product' ], true ); }
function is_post_status_viewable( $status ) { return $status === 'publish'; }
function is_post_type_hierarchical( $type ) { return $type === 'page'; }
function is_taxonomy_viewable( $taxonomy ) { return in_array( $taxonomy, [ 'category', 'product_cat' ], true ); }
function get_object_taxonomies( $type ) { return $type === 'product' ? [ 'product_cat' ] : [ 'category' ]; }
function get_the_terms( $post, $taxonomy ) { return false; }
function get_term_by( $field, $value, $taxonomy ) { return false; }
function get_permalink( $post ) {
    $post = $post instanceof WP_Post ? $post : ( $GLOBALS['posts'][ (int) $post ] ?? null );
    return $post ? home_url( '/' . $post->post_name . '/' ) : false;
}
function get_post_type_archive_link( $type ) { return $type === 'product' ? home_url( '/shop/' ) : false; }
function get_author_posts_url( $author ) { return home_url( '/author/' . $author . '/' ); }
function get_year_link( $y ) { return home_url( '/' . $y . '/' ); }
function get_month_link( $y, $m ) { return home_url( sprintf( '/%d/%02d/', $y, $m ) ); }
function get_day_link( $y, $m, $d ) { return home_url( sprintf( '/%d/%02d/%02d/', $y, $m, $d ) ); }
function wc_get_page_permalink( $page ) { return home_url( '/' . $page . '/' ); }
function wc_get_page_id( $page ) { return -1; }
function get_term_link( $term ) { return home_url( '/' . $term->taxonomy . '/' . $term->slug . '/' ); }
function get_ancestors( $id, $tax, $type ) { return []; }
function is_wp_error( $thing ) { return false; }
function wp_get_object_terms( $ids, $tax ) { return []; }
function is_customize_preview() { return false; }
function get_current_blog_id() { return 1; }
function doing_action( $name ) { return false; }
function doing_filter( $name ) { return false; }
function maybe_unserialize( $value ) { return $value; }

$wpdb = new class {
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $termmeta = 'wp_termmeta';
    public array $store = [];
    public function get_var( $query ) {
        if ( str_contains( (string) $query, "setting_name = 'settings'" ) ) {
            return $this->store['settings'] ?? null;
        }
        return null;
    }
    public function replace( $table, $row ) {
        $this->store[ $row['setting_name'] ] = $row['setting_value'];
        return 1;
    }
    public function prepare( $query, ...$args ) { return $query; }
    public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }
    public function get_col( $query ) { return []; }
    public function get_results( $query ) { return []; }
    public function query( $query ) { return 0; }
};

// 沒有在等別的頁面快取離開（那種網站見 tests/takeover.php、tests/activation.php）。
eval( 'namespace YangSheep\Cache\Admin; final class YSCacheTakeover { public static function waiting( array $settings ): bool { return false; } }' );
foreach ( [
    'Database/YSCacheSettingsRepo', 'YSCacheAssetOptimization', 'YSCacheEarly', 'YSCacheEarlyRequest', 'YSCacheEarlyStore',
    'YSCacheEnhancePurge', 'YSCachePreload', 'YSCachePreloadRules', 'YSCacheProviders', 'YSCacheSitemaps',
    'YSCacheWpConfig', 'YSCacheUpkeep', 'YSCacheInvalidation', 'YSCache', 'Admin/YSCacheAdmin', 'Migration/YSCacheImportSettings',
] as $file ) {
    require dirname( __DIR__ ) . '/src/' . $file . '.php';
}

function expect_same( $expected, $actual, string $label ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $label . "\nexpected: " . var_export( $expected, true ) . "\nactual:   " . var_export( $actual, true ) );
    }
}

$GLOBALS['home_url'] = 'https://store.example.test';
$GLOBALS['options'] = [ 'home' => 'https://store.example.test', 'active_plugins' => [] ];

// 一、正規化與驗證：本站完整網址轉路徑、保留 UTF-8 與去重、忽略空白行。
$ok = YSCache::alwaysPurgeList( implode( "\r\n", [
    '',
    'https://store.example.test/news/',
    'HTTPS://STORE.EXAMPLE.TEST/promo/',
    'http://store.example.test/about/',
    'https://store.example.test',
    '/news/',
    '/特價商品/',
    '/%E6%B4%BB%E5%8B%95/',
] ) );
expect_same( [ '/news/', '/promo/', '/about/', '/', '/特價商品/', '/%E6%B4%BB%E5%8B%95/' ], $ok['paths'], 'Normalize same-site URLs and deduplicate paths' );
expect_same( [], $ok['errors'], 'Valid paths have no errors' );
expect_same( false, $ok['overflow'], 'Under 50 lines has no overflow' );

// 拒絕外站網址、錯誤連接埠、查詢字串、萬用字元與無效路徑，並回報精確 1-based 行號。
$bad = YSCache::alwaysPurgeList( implode( "\n", [
    '/valid/',
    'https://other.example.test/news/',
    'https://store.example.test:8443/port/',
    '/search/?q=1',
    'https://store.example.test/shop/?orderby=price',
    '/news/*',
    'https://store.example.test/blog/*',
    '/page/#section',
    'relative-path',
    '/a/../b/',
    '//other.example.test/x/',
] ) );
expect_same( [ '/valid/' ], $bad['paths'], 'Keep valid paths separate from errors' );
expect_same( [
    [ 'line' => 2, 'value' => 'https://other.example.test/news/', 'reason' => 'host' ],
    [ 'line' => 3, 'value' => 'https://store.example.test:8443/port/', 'reason' => 'host' ],
    [ 'line' => 4, 'value' => '/search/?q=1', 'reason' => 'query' ],
    [ 'line' => 5, 'value' => 'https://store.example.test/shop/?orderby=price', 'reason' => 'query' ],
    [ 'line' => 6, 'value' => '/news/*', 'reason' => 'wildcard' ],
    [ 'line' => 7, 'value' => 'https://store.example.test/blog/*', 'reason' => 'wildcard' ],
    [ 'line' => 8, 'value' => '/page/#section', 'reason' => 'invalid' ],
    [ 'line' => 9, 'value' => 'relative-path', 'reason' => 'invalid' ],
    [ 'line' => 10, 'value' => '/a/../b/', 'reason' => 'invalid' ],
    [ 'line' => 11, 'value' => '//other.example.test/x/', 'reason' => 'host' ],
], $bad['errors'], 'Report exact line number and reason for every rejected entry' );

// 50 行上限（空白行不計入）：50 行接受，51 行拒絕。
$fifty = implode( "\n", array_map( static fn ( int $i ): string => '/p-' . $i . '/', range( 1, 50 ) ) );
$atLimit = YSCache::alwaysPurgeList( "\n" . $fifty . "\n\n" );
expect_same( 50, count( $atLimit['paths'] ), 'Accept 50 non-empty lines' );
expect_same( false, $atLimit['overflow'], '50 lines is within limit' );
$overLimit = YSCache::alwaysPurgeList( $fifty . "\n/p-51/" );
expect_same( true, $overLimit['overflow'], '51 non-empty lines triggers overflow' );

// 子目錄安裝：只接受該子目錄下的路徑。
$GLOBALS['home_url'] = 'https://store.example.test/site';
$GLOBALS['options']['home'] = 'https://store.example.test/site';
$sub = YSCache::alwaysPurgeList( "https://store.example.test/site/news/\n/site/about/\n/outside/" );
expect_same( [ '/site/news/', '/site/about/' ], $sub['paths'], 'Subdirectory install accepts site paths' );
expect_same( [ [ 'line' => 3, 'value' => '/outside/', 'reason' => 'host' ] ], $sub['errors'], 'Subdirectory install rejects paths outside the site' );

// 切回根目錄站台，測試設定頁存檔（YSCacheAdmin::save()）與 YSCache::save()。
$GLOBALS['home_url'] = 'https://store.example.test';
$GLOBALS['options']['home'] = 'https://store.example.test';
expect_same( false, YSCache::save( [ 'always_purge' => 'https://other.example.test/x/' ] ), 'YSCache::save rejects foreign host' );
expect_same( false, YSCache::save( [ 'always_purge' => '/news/*' ] ), 'YSCache::save rejects wildcard' );
expect_same( false, YSCache::save( [ 'always_purge' => $fifty . "\n/p-51/" ] ), 'YSCache::save rejects >50 lines' );

function admin_save( array $overrides ): AdminJsonResponse {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST['settings'] = addslashes( (string) json_encode( array_replace( YSCacheSettingsRepo::defaults(), $overrides ) ) );
    try {
        YSCacheAdmin::save();
    } catch ( AdminJsonResponse $response ) {
        return $response;
    }
    throw new RuntimeException( 'Expected JSON response from YSCacheAdmin::save()' );
}

$resp = admin_save( [ 'always_purge' => "/ok/\nhttps://other.example.test/bad/" ] );
expect_same( [ false, 400 ], [ $resp->ok, $resp->status ], 'Admin save rejects foreign URL with 400' );
expect_same( true, str_contains( $resp->data['message'] ?? '', 'Line 2' ), 'Admin error reports line 2 for foreign URL' );

$resp = admin_save( [ 'always_purge' => "/ok/\n\n/bad/?x=1" ] );
expect_same( [ false, 400 ], [ $resp->ok, $resp->status ], 'Admin save rejects query string with 400' );
expect_same( true, str_contains( $resp->data['message'] ?? '', 'Line 3' ), 'Admin error reports line 3 for query string' );

$resp = admin_save( [ 'always_purge' => '/wild/*' ] );
expect_same( [ false, 400 ], [ $resp->ok, $resp->status ], 'Admin save rejects wildcard with 400' );
expect_same( true, str_contains( $resp->data['message'] ?? '', 'Line 1' ), 'Admin error reports line 1 for wildcard' );

$resp = admin_save( [ 'always_purge' => $fifty . "\n/p-51/" ] );
expect_same( [ false, 400 ], [ $resp->ok, $resp->status ], 'Admin save rejects >50 lines with 400' );
expect_same( true, str_contains( $resp->data['message'] ?? '', '50' ), 'Admin error mentions 50-line limit' );

$resp = admin_save( [ 'always_purge' => "https://store.example.test/news/\n/promo/" ] );
expect_same( [ true, 200, "/news/\n/promo/" ], [ $resp->ok, $resp->status, $resp->data['always_purge'] ?? '' ], 'Admin save stores and returns normalized paths' );
expect_same( [ '/news/', '/promo/' ], YSCache::alwaysPurgePaths(), 'alwaysPurgePaths reads stored normalized list' );

// 中文路徑：設定照輸入的樣子保留；直接輸入的中文與大小寫不同的百分比編碼是同一頁，只留先寫的那一行；清除時一律用小寫的百分比編碼
// （提前快取的清除鍵、預載與 CDN 清除 API 都是這個寫法）。
$spellings = YSCache::alwaysPurgeList( "/特價商品/\n/%E7%89%B9%E5%83%B9%E5%95%86%E5%93%81/\n/%e7%89%b9%e5%83%b9%e5%95%86%e5%93%81/\n/%E6%B4%BB%E5%8B%95/" );
expect_same( [ [ '/特價商品/', '/%E6%B4%BB%E5%8B%95/' ], [] ], [ $spellings['paths'], $spellings['errors'] ], 'A typed path and its percent-encoded spellings are one entry, kept as first typed' );
$resp = admin_save( [ 'always_purge' => "/特價商品/\n/%E6%B4%BB%E5%8B%95/" ] );
expect_same( [ true, "/特價商品/\n/%E6%B4%BB%E5%8B%95/" ], [ $resp->ok, $resp->data['always_purge'] ?? '' ], 'The settings page shows the paths as typed' );
expect_same( [ '/%e7%89%b9%e5%83%b9%e5%95%86%e5%93%81/', '/%e6%b4%bb%e5%8b%95/' ], YSCache::alwaysPurgePaths(), 'Purging uses the lowercase percent-encoded spelling' );
expect_same( '/%e7%89%b9%e5%83%b9%e5%95%86%e5%93%81/?', YSCache::encodedPath( '/特價商品/?' ), 'Only bytes above ASCII are encoded' );
// 長度以清除時送出的編碼寫法計算：中文每個字編碼後 9 個位元組，227 個字是 2045 位元組，228 個字是 2054 位元組（清除會略過超過
// 2048 位元組的路徑，存檔時就要擋下，不能默默不清）。
$longest = '/' . str_repeat( '長', 227 ) . '/';
$tooLong = '/' . str_repeat( '長', 228 ) . '/';
$lengths = YSCache::alwaysPurgeList( $tooLong . "\n" . $longest );
expect_same( [ [ $longest ], [ [ 'line' => 1, 'value' => $tooLong, 'reason' => 'invalid' ] ] ], [ $lengths['paths'], $lengths['errors'] ],
    'The length counts the encoded spelling that purging sends' );
expect_same( false, YSCache::save( [ 'always_purge' => $tooLong ] ), 'YSCache::save rejects a path that is too long once encoded' );

// 二、YSCacheInvalidation::pageUrls()：內容變更時加入、純庫存變更不加入、超過 MAX_URLS 改清全站。
$GLOBALS['posts'] = [
    10 => new WP_Post( 10, 'page', 'publish', 0, 'about' ),
    20 => new WP_Post( 20, 'product', 'publish', 0, 'mug' ),
];

// 2a. 內容變更加入永遠清除的網址。
$fullPurges = 0;
$pageBatches = [];
$inv = new YSCacheInvalidation(
    static function () use ( &$fullPurges ): void { $fullPurges++; },
    static function ( array $urls, bool $content ) use ( &$pageBatches ): bool { $pageBatches[] = [ $urls, $content ]; return true; },
    null,
    static fn (): array => [ '/news/', '/promo/' ]
);
$inv->postSaved( 10, $GLOBALS['posts'][10], true, new WP_Post( 10, 'page', 'publish', 0, 'about', 0, '2026-01-01 00:00:00', 'Old' ) );
$inv->flush();
expect_same( 0, $fullPurges, 'Regular page update does not purge whole site' );
expect_same( 1, count( $pageBatches ), 'One page purge batch sent' );
expect_same( true, $pageBatches[0][1], 'Batch is marked as content change' );
expect_same( true, in_array( 'https://store.example.test/about/', $pageBatches[0][0], true )
    && in_array( 'https://store.example.test/news/', $pageBatches[0][0], true )
    && in_array( 'https://store.example.test/promo/', $pageBatches[0][0], true ), 'Content change appends always-purge URLs' );

// 2b. 僅庫存變更不加入永遠清除的網址。
$fullPurges = 0;
$pageBatches = [];
$invStock = new YSCacheInvalidation(
    static function () use ( &$fullPurges ): void { $fullPurges++; },
    static function ( array $urls, bool $content ) use ( &$pageBatches ): bool { $pageBatches[] = [ $urls, $content ]; return true; },
    null,
    static fn (): array => [ '/news/', '/promo/' ]
);
$invStock->wooQuantityChanged( new WC_Product( 20 ) );
$invStock->flush();
expect_same( 0, $fullPurges, 'Stock-only change does not purge whole site' );
expect_same( 1, count( $pageBatches ), 'Stock-only change sends one batch' );
expect_same( false, $pageBatches[0][1], 'Stock-only batch has content=false' );
expect_same( [ 'https://store.example.test/mug/' ], $pageBatches[0][0], 'Stock-only change excludes always-purge URLs' );

// 2c. 內容變更網址加上永遠清除超過 MAX_URLS（300）時改清全站。
$manyPosts = [];
for ( $i = 1; $i <= 280; $i++ ) {
    $manyPosts[ 1000 + $i ] = new WP_Post( 1000 + $i, 'page', 'publish', 0, 'page-' . $i );
}
$GLOBALS['posts'] += $manyPosts;
$fullPurges = 0;
$pageBatches = [];
$invOverflow = new YSCacheInvalidation(
    static function ( string $reason = '' ) use ( &$fullPurges, &$why ): void { $fullPurges++; $why = $reason; },
    static function ( array $urls, bool $content ) use ( &$pageBatches ): bool { $pageBatches[] = [ $urls, $content ]; return true; },
    null,
    static fn (): array => array_map( static fn ( int $i ): string => '/always-' . $i . '/', range( 1, 30 ) )
);
for ( $i = 1; $i <= 280; $i++ ) {
    $id = 1000 + $i;
    $invOverflow->postSaved( $id, $GLOBALS['posts'][ $id ], true, new WP_Post( $id, 'page', 'publish', 0, 'page-' . $i, 0, '2026-01-01 00:00:00', 'Old' ) );
}
$invOverflow->flush();
expect_same( [ 1, 'many' ], [ $fullPurges, $why ], 'Content + always-purge URLs exceeding MAX_URLS (300) escalates to full-site purge' );
expect_same( [], $pageBatches, 'No partial batch sent after escalating to full-site purge' );

// 2d. 子目錄安裝且 home_url() 被翻譯外掛加上 /en/ 前綴時，永遠清除路徑不重複加前綴。
$GLOBALS['home_url'] = 'https://store.example.test/en';
$GLOBALS['options']['home'] = 'https://store.example.test/site';
$pageBatches = [];
$invSub = new YSCacheInvalidation(
    static function (): void {},
    static function ( array $urls, bool $content ) use ( &$pageBatches ): bool { $pageBatches[] = $urls; return true; },
    null,
    static fn (): array => [ '/site/news/' ]
);
$invSub->postSaved( 10, $GLOBALS['posts'][10], true, new WP_Post( 10, 'page', 'publish', 0, 'about', 0, '2026-01-01 00:00:00', 'Old' ) );
$invSub->flush();
expect_same( true, in_array( 'https://store.example.test/site/news/', $pageBatches[0], true ), 'Subdirectory always-purge URL avoids double prefix' );

// 2e. 子目錄的名稱是中文：設定的路徑送出時是小寫的百分比編碼，與存成中文的網站位址比對時也不重複加前綴。
$GLOBALS['home_url'] = $GLOBALS['options']['home'] = 'https://store.example.test/部落格';
expect_same( true, YSCache::save( [ 'always_purge' => '/部落格/news/' ] ), 'A path below a Chinese sub-directory can be saved' );
$pageBatches = [];
$invChinese = new YSCacheInvalidation(
    static function (): void {},
    static function ( array $urls, bool $content ) use ( &$pageBatches ): bool { $pageBatches[] = $urls; return true; },
    null,
    [ YSCache::class, 'alwaysPurgePaths' ]
);
$invChinese->postSaved( 10, $GLOBALS['posts'][10], true, new WP_Post( 10, 'page', 'publish', 0, 'about', 0, '2026-01-01 00:00:00', 'Old' ) );
$invChinese->flush();
expect_same( [ 'https://store.example.test/%e9%83%a8%e8%90%bd%e6%a0%bc/news/' ],
    array_values( array_filter( $pageBatches[0], static fn ( string $url ): bool => str_ends_with( $url, '/news/' ) ) ), 'A Chinese sub-directory is not added twice' );

// 三、WP Rocket cache_purge_pages 匯入：只收不含 (.*) 或萬用字元的精確本站路徑，最多 50 行。
$GLOBALS['options']['home'] = 'https://store.example.test';
$imported = YSCacheImportSettings::convert( [
    'purge_cron_interval' => 10,
    'purge_cron_unit' => 'HOUR_IN_SECONDS',
    'cache_purge_pages' => [
        '/news/',
        'https://store.example.test/deals/',
        '/blog/(.*)',
        '/shop/*',
        '/search/?s=1',
        'https://other.example.test/nope/',
        '/existing/',
    ],
], [ 'always_purge' => '/existing/' ] );
expect_same( "/existing/\n/news/\n/deals/", $imported['settings']['always_purge'], 'Import exact cache_purge_pages paths and skip (.*) / wildcards / query / foreign host' );
expect_same( 1, count( $imported['warnings'] ), 'Skipped cache_purge_pages entries emit a warning' );
expect_same( true, str_contains( $imported['warnings'][0], '/blog/(.*)' ), 'Warning lists skipped wildcard rule' );

$sixty = array_map( static fn ( int $i ): string => '/wpr-' . $i . '/', range( 1, 60 ) );
$capped = YSCacheImportSettings::convert( [
    'purge_cron_interval' => 10,
    'purge_cron_unit' => 'HOUR_IN_SECONDS',
    'cache_purge_pages' => $sixty,
], [] );
expect_same( 50, count( explode( "\n", $capped['settings']['always_purge'] ) ), 'Import caps always_purge at 50 lines' );
expect_same( 1, count( $capped['warnings'] ), 'Overflowing cache_purge_pages emits one warning' );
// 上限的說明寫成位元組（中文約 4000 字），與設定頁的說明相同。
expect_same( true, str_contains( $capped['warnings'][0], '12,000 bytes' ), 'The overflow warning names the byte limit' );
// 中文路徑與百分比編碼是同一頁：匯入時不重複加入、不佔 50 行的名額；設定本身會擋下的路徑（編碼後太長）列為略過，不默默丟掉。
$deduped = YSCacheImportSettings::convert( [
    'purge_cron_interval' => 10,
    'purge_cron_unit' => 'HOUR_IN_SECONDS',
    'cache_purge_pages' => [ '/%E7%89%B9%E5%83%B9%E5%95%86%E5%93%81/', '/p49/', $tooLong ],
], [ 'always_purge' => implode( "\n", [ ...array_map( static fn ( int $i ): string => '/p' . $i . '/', range( 1, 48 ) ), '/特價商品/' ] ) ] );
$importedLines = explode( "\n", $deduped['settings']['always_purge'] );
expect_same( [ 50, '/p49/', false ], [ count( $importedLines ), end( $importedLines ), in_array( '/%E7%89%B9%E5%83%B9%E5%95%86%E5%93%81/', $importedLines, true ) ],
    'Import treats a typed path and its percent-encoded spelling as one entry' );
expect_same( [ 1, true ], [ count( $deduped['warnings'] ), str_contains( $deduped['warnings'][0], str_repeat( '長', 10 ) ) ], 'A path the setting would refuse is listed as skipped' );

echo "Always-purge checks passed.\n";
