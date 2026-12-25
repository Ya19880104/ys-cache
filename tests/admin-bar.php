<?php

namespace YangSheep\Cache {
    final class YSCache {
        public static array $calls = [];

        public static function settings(): array {
            return [ 'providers' => [ 'alias_hosts' => [ 'www.example.test' ] ] ];
        }

        public static function purge( string $scope ): array {
            self::$calls[] = [ 'site', $scope ];
            return [];
        }

        public static function purgePage( string $url ): array {
            self::$calls[] = [ 'page', $url ];
            return [];
        }
    }

    /** 測試替身：依參數值另存的參數（$GLOBALS['cache_query']，例如 YS CART 的 product）。 */
    final class YSCacheEarly {
        public static function cacheQueryKeys( array $settings ): array {
            return $GLOBALS['cache_query'] ?? [];
        }
    }
}

namespace {
    use YangSheep\Cache\Admin\YSCacheAdminBar;
    use YangSheep\Cache\YSCache;

    define( 'ABSPATH', __DIR__ );
    define( 'YS_CACHE_FILE', 'ys-cache/ys-cache.php' );
    define( 'YS_CACHE_VERSION', 'test' );

    final class WP_Admin_Bar {
        public array $nodes = [];
        public function add_node( array $node ): void { $this->nodes[ $node['id'] ] = $node; }
    }

    final class WP_Post {}

    final class AjaxResponse extends RuntimeException {
        public function __construct( public int $status ) {}
    }

    function add_action( $hook, $callback ) { $GLOBALS['toolbar_hooks'][ $hook ] = $callback; }
    function is_admin_bar_showing() { return $GLOBALS['bar_visible']; }
    function current_user_can( $capability ) { return $capability === 'manage_options' && $GLOBALS['can_manage']; }
    function __( $text, $domain ) { return $text; }
    function esc_html__( $text, $domain ) { return $text; }
    function wp_enqueue_script( ...$args ) { $GLOBALS['enqueued'] = $args; }
    function wp_localize_script( $handle, $name, $data ) { $GLOBALS['localization'] = $data; }
    function wp_add_inline_style( $handle, $style ) {}
    function plugin_dir_url( $file ) { return 'https://example.test/plugins/ys-cache/'; }
    function admin_url( $path ) { return 'https://example.test/site/wp-admin/' . $path; }
    function wp_create_nonce( $action ) { return 'toolbar-test-nonce'; }
    function home_url( $path ) { return 'https://example.test/site/'; }
    function is_admin() { return $GLOBALS['admin']; }
    function get_current_screen() { return $GLOBALS['screen']; }
    function get_post() { return new WP_Post(); }
    function is_post_publicly_viewable( $post ) { return $GLOBALS['public_post']; }
    function wp_get_canonical_url( $post ) { return 'https://example.test/site/example-post/'; }
    function is_preview() { return false; }
    function is_search() { return false; }
    function is_404() { return ! empty( $GLOBALS['is_404'] ); }
    // 可公開查詢的文章類型與公開分類法（只帶 query_var）。
    function get_post_types( $args, $output ) { return [ 'post' => (object) [ 'query_var' => false ], 'book' => (object) [ 'query_var' => 'book' ], 'product' => (object) [ 'query_var' => 'product' ] ]; }
    function get_taxonomies( $args, $output ) { return [ 'category' => (object) [ 'query_var' => 'category_name' ], 'product_cat' => (object) [ 'query_var' => 'product_cat' ] ]; }
    function is_feed() { return false; }
    function wp_unslash( $text ) { return stripslashes( $text ); }
    function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
    function check_ajax_referer( $action, $field, $stop ) {
        return $action === 'ys_cache_toolbar_purge' && ( $_POST[ $field ] ?? '' ) === 'toolbar-test-nonce';
    }
    function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
    function wp_send_json_success( $value ) { throw new AjaxResponse( 200 ); }
    function wp_send_json_error( $value, $status ) { throw new AjaxResponse( $status ); }

    function expect( $condition, string $description ): void {
        if ( ! $condition ) {
            throw new RuntimeException( $description );
        }
    }

    function submit( $scope, string $nonce, string $method = 'POST', string $url = '' ): int {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST = compact( 'scope', 'nonce', 'url' );
        try {
            YSCacheAdminBar::purge();
        } catch ( AjaxResponse $response ) {
            return $response->status;
        }
        throw new RuntimeException( 'Expected a JSON response.' );
    }

    require dirname( __DIR__ ) . '/src/Admin/YSCacheAdminBar.php';
    YSCacheAdminBar::register();
    expect( isset( $GLOBALS['toolbar_hooks']['admin_bar_menu'], $GLOBALS['toolbar_hooks']['admin_enqueue_scripts'],
        $GLOBALS['toolbar_hooks']['wp_enqueue_scripts'], $GLOBALS['toolbar_hooks']['wp_ajax_ys_cache_toolbar_purge'] ), 'Frontend, backend, and authenticated Ajax hooks are registered.' );

    $GLOBALS['bar_visible'] = true;
    $GLOBALS['can_manage'] = false;
    $bar = new WP_Admin_Bar();
    YSCacheAdminBar::menu( $bar );
    YSCacheAdminBar::enqueue();
    expect( $bar->nodes === [] && ! isset( $GLOBALS['enqueued'] ), 'Non-admins see no purge links or assets.' );
    expect( submit( 'site', 'toolbar-test-nonce' ) === 403, 'Non-admins cannot purge.' );

    /** 換一個請求：「清除此頁」的網址每個請求只算一次。 */
    function reset_toolbar_page(): void {
        ( new ReflectionProperty( YSCacheAdminBar::class, 'page' ) )->setValue( null, null );
    }

    // 依目前畫面重新產生工具列：回傳「清除此頁」是否出現（與全站清除同在「清除快取」底下）。
    function toolbar_offers_page(): bool {
        reset_toolbar_page();
        $bar = new WP_Admin_Bar();
        YSCacheAdminBar::menu( $bar );
        YSCacheAdminBar::enqueue();
        expect( $bar->nodes['ys-cache-purge-site']['parent'] === 'ys-cache-purge', 'The site purge is always offered.' );
        $page = isset( $bar->nodes['ys-cache-purge-page'] );
        expect( ! $page || $bar->nodes['ys-cache-purge-page']['parent'] === 'ys-cache-purge', 'The page and site actions share a toolbar menu.' );
        // 出現「清除此頁」時一定帶著要清除的網址；不出現時腳本也沒有網址可用（不會改成要求輸入網址）。
        expect( $page === ( $GLOBALS['localization']['page'] !== '' ), 'The page purge is offered exactly when its URL is known.' );
        return $page;
    }

    $GLOBALS['can_manage'] = true;
    $GLOBALS['admin'] = false;
    $_GET = [ 'utm_source' => 'test' ];
    $_SERVER['REQUEST_URI'] = '/site/example-page/?utm_source=test';
    YSCacheAdminBar::menu( $bar );
    expect( $bar->nodes['ys-cache-purge']['meta']['tabindex'] === 0, 'The menu without a destination is keyboard reachable.' );
    expect( toolbar_offers_page(), 'A public page offers its own purge.' );
    expect( $GLOBALS['localization']['page'] === 'https://example.test/site/example-page/', 'Frontend uses the public URL without tracking parameters.' );
    expect( array_diff( array_keys( $GLOBALS['localization'] ), [ 'endpoint', 'action', 'nonce', 'page', 'pending', 'complete', 'failed', 'close' ] ) === [],
        'The toolbar never asks for a URL, so it carries no prompt text or host lists.' );
    $_GET = [ 'p' => '123' ];
    $_SERVER['REQUEST_URI'] = '/site/?p=123';
    expect( ! toolbar_offers_page(), 'Query-based routes do not silently select the homepage.' );
    // 以查詢參數選出內容的網址：WordPress 不轉址到正式網址時，畫面上是那篇內容，路徑卻是首頁。
    foreach ( [ 'pagename' => 'sample-page', 'author_name' => 'demo', 'name' => 'hello-world', 'year' => '2026', 'book' => 'r19-book',
        'product' => 'soap', 'product_cat' => 'soap', 'category_name' => 'news' ] as $var => $value ) {
        $_GET = [ $var => $value ];
        $_SERVER['REQUEST_URI'] = '/site/?' . $var . '=' . $value;
        expect( ! toolbar_offers_page(), 'A page chosen by ?' . $var . '= offers no page purge.' );
    }
    // 不換內容的參數，以及依參數值另存在路徑群組裡的參數（YS CART 的 ?product=）：清除路徑會清到這一頁。
    $_GET = [ 'orderby' => 'price' ];
    $_SERVER['REQUEST_URI'] = '/site/shop/?orderby=price';
    expect( toolbar_offers_page() && $GLOBALS['localization']['page'] === 'https://example.test/site/shop/', 'Sorting keeps the purge of its path.' );
    $GLOBALS['cache_query'] = [ 'product', 'ys_ec_cat', 'ys_ec_page' ];
    $_GET = [ 'product' => 'soap' ];
    $_SERVER['REQUEST_URI'] = '/site/shop/?product=soap';
    expect( toolbar_offers_page() && $GLOBALS['localization']['page'] === 'https://example.test/site/shop/', 'A parameter cached by value is purged with its path.' );
    unset( $GLOBALS['cache_query'] );
    // 主題沒有呼叫 wp_body_open()：工具列到頁尾才輸出，404 範本在那之前用 query_posts() 換掉了主查詢。選單沿用載入腳本時的結果。
    reset_toolbar_page();
    $_GET = [];
    $_SERVER['REQUEST_URI'] = '/site/no-such-page/';
    $GLOBALS['is_404'] = true;
    YSCacheAdminBar::enqueue();
    $GLOBALS['is_404'] = false;
    $late = new WP_Admin_Bar();
    YSCacheAdminBar::menu( $late );
    expect( $GLOBALS['localization']['page'] === '' && ! isset( $late->nodes['ys-cache-purge-page'] ), 'A toolbar printed after the main query changed matches the script.' );

    $GLOBALS['admin'] = true;
    $GLOBALS['public_post'] = true;
    $GLOBALS['screen'] = (object) [ 'base' => 'post', 'action' => '' ];
    expect( toolbar_offers_page(), 'Editing published content offers its page purge.' );
    expect( $GLOBALS['localization']['page'] === 'https://example.test/site/example-post/', 'The editor uses the published canonical permalink.' );
    $GLOBALS['public_post'] = false;
    expect( ! toolbar_offers_page(), 'Editing a draft or private post offers no page purge.' );
    $GLOBALS['public_post'] = true;
    $GLOBALS['screen'] = (object) [ 'base' => 'post', 'action' => 'add' ];
    expect( ! toolbar_offers_page(), 'A new post has no page to purge.' );
    $GLOBALS['screen'] = (object) [ 'base' => 'dashboard', 'action' => '' ];
    expect( ! toolbar_offers_page(), 'Admin screens without a page offer only the site purge, with no URL prompt.' );

    // 前台腳本：點擊在 window 的捕獲階段處理（工具列在腳本之後才輸出、被重繪，或連結上的其他處理器停止傳遞時都照常運作），
    // 送出伺服器算好的網址，不要求輸入網址；送出後立刻在選單上顯示進度。
    $script = (string) file_get_contents( dirname( __DIR__ ) . '/assets/js/ys-cache-admin-bar.js' );
    expect( preg_match( '/window\.addEventListener\(\s*\'click\',\s*async\s*\(event\)\s*=>\s*\{.*\},\s*true\);\s*\}\)\(\);\s*$/s', $script ) === 1,
        'The toolbar script handles clicks on window in the capture phase.' );
    expect( ! str_contains( $script, 'getElementById' ) && ! str_contains( $script, 'prompt(' ), 'The toolbar script neither looks up the toolbar at load time nor asks for a URL.' );
    expect( str_contains( $script, "url: scope === 'page' ? config.page : ''" ), 'The page purge sends the URL the server computed.' );
    expect( ! str_contains( $script, 'alert(' ), 'The result does not block the page.' );
    foreach ( [ 'pending', 'complete', 'failed', 'close' ] as $text ) {
        expect( ( $GLOBALS['localization'][ $text ] ?? '' ) !== '', 'The script gets the text: ' . $text );
    }

    expect( submit( 'site', 'toolbar-test-nonce', 'GET' ) === 403, 'GET must never purge.' );
    expect( submit( 'site', 'invalid' ) === 403, 'Ajax requires a valid nonce.' );
    expect( submit( 'page', 'toolbar-test-nonce' ) === 400, 'A missing URL never requests a site purge.' );
    expect( submit( 'unexpected', 'toolbar-test-nonce' ) === 400, 'Unknown scopes must fail.' );
    expect( submit( 'page', 'toolbar-test-nonce', 'POST', 'https://example.test/site/example-page/' ) === 200, 'An authorized page purge is accepted.' );
    expect( submit( 'site', 'toolbar-test-nonce' ) === 200, 'An authorized site purge is accepted.' );
    expect( YSCache::$calls === [ [ 'page', 'https://example.test/site/example-page/' ], [ 'site', 'all' ] ], 'Page and site scopes call distinct core methods.' );

    // 外掛改寫了 REQUEST_URI（TranslatePress SEO Pack 把翻譯後的 slug 換回原文）：快取以訪客請求的網址寫入，「清除此頁」也以它為目標。
    $GLOBALS['admin'] = false;
    $_GET = [];
    $_SERVER['REQUEST_URI'] = '/site/de/hello-world/';
    // 沒有早期讀取器時（關閉早期快取、CDN 模式等）以 YS CACHE 載入時記下的網址為準。
    define( 'YS_CACHE_LOADED_REQUEST_URI', '/site/de/geladene-seite/' );
    reset_toolbar_page();
    YSCacheAdminBar::enqueue();
    expect( $GLOBALS['localization']['page'] === 'https://example.test/site/de/geladene-seite/', 'Without the early reader the page purge targets the address recorded when YS CACHE loaded.' );
    define( 'YS_CACHE_REQUEST_URI', '/site/de/hallo-welt/' );
    reset_toolbar_page();
    YSCacheAdminBar::enqueue();
    expect( $GLOBALS['localization']['page'] === 'https://example.test/site/de/hallo-welt/', 'The page purge targets the address the visitor requested.' );

    // 在 Node.js 裡執行腳本：結果顯示在自己的通知裡，不擋住操作；成功的過幾秒收起來，失敗的等人關掉。
    $node = getenv( 'NODE_BINARY' ) ?: '';
    foreach ( $node === '' ? explode( PATH_SEPARATOR, (string) getenv( 'PATH' ) ) : [] as $directory ) {
        foreach ( [ 'node', 'node.exe' ] as $name ) {
            if ( $node === '' && $directory !== '' && is_file( $directory . DIRECTORY_SEPARATOR . $name ) ) {
                $node = $directory . DIRECTORY_SEPARATOR . $name;
            }
        }
    }
    if ( $node === '' ) {
        echo "Admin bar checks passed (script behavior skipped: Node.js unavailable).\n";
        exit( 0 );
    }
    $harness = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-admin-bar-' . getmypid() . '.js';
    file_put_contents( $harness, <<<'JS'
'use strict';
const vm = require('vm');
const source = require('fs').readFileSync(process.argv[2], 'utf8');
let failures = 0;
const check = (condition, label) => { if (!condition) { failures++; console.error('FAIL ' + label); } };
class Element {
    constructor(tag) { this.tag = tag; this.children = []; this.parent = null; this.attributes = {}; this.listeners = {}; this.id = ''; this.className = ''; this.over = false; this.own = ''; }
    get textContent() { return this.own + this.children.map((child) => child.textContent).join(''); }
    set textContent(value) { this.children = []; this.own = String(value); }
    set innerHTML(value) { throw new Error('Results are text, not markup'); }
    append(...nodes) { for (const node of nodes) { node.parent = this; this.children.push(node); } }
    contains(node) { for (; node; node = node.parent) { if (node === this) return true; } return false; }
    // 與瀏覽器相同：焦點在被拿掉的元素裡時，回到 body。
    remove() {
        if (!this.parent) return;
        let body = this.parent;
        while (body.parent) body = body.parent;
        this.parent.children = this.parent.children.filter((child) => child !== this);
        this.parent = null;
        if (this.contains(body.document.activeElement)) body.document.activeElement = body;
    }
    setAttribute(name, value) { this.attributes[name] = value; }
    removeAttribute(name) { delete this.attributes[name]; }
    addEventListener(name, listener) { this.listeners[name] = listener; }
    matches(selector) { return selector.includes(':hover') && this.over; }
    closest(selector) {
        for (let node = this; node; node = node.parent) {
            if (selector === node.tag || selector === '#' + node.id) return node;
        }
        return null;
    }
}
async function run(item, answer, options = {}) {
    let timers = [], id = 0, click;
    const spoken = [], sent = [];
    const body = new Element('body'), menu = new Element('li'), top = new Element('div'), li = new Element('li'), a = new Element('a');
    menu.id = 'wp-admin-bar-ys-cache-purge';
    li.id = item;
    a.own = 'Purge';
    body.append(menu); menu.append(top, li); li.append(a);
    const document = { body, activeElement: body, createElement: (tag) => new Element(tag), querySelector: (selector) => (selector === '#wp-admin-bar-ys-cache-purge > .ab-item' ? top : null) };
    body.document = document;
    top.focus = () => { document.activeElement = top; };
    const window = { addEventListener: (name, listener, capture) => { if (name === 'click' && capture === true) click = listener; }, wp: { a11y: { speak: (text, level) => spoken.push([text, level]) } } };
    const context = {
        window, Element, URLSearchParams, document,
        ysCacheToolbar: Object.assign({ endpoint: '/ajax', action: 'purge', nonce: 'n', page: 'https://example.test/a/', pending: 'Purging', complete: 'Done', failed: 'Failed', close: 'Close' }, options.config),
        setTimeout: (callback, wait) => { timers.push({ id: ++id, callback, wait }); return id; },
        clearTimeout: (which) => { timers = timers.filter((timer) => timer.id !== which); },
        fetch: async (url, request) => { sent.push([url, Object.fromEntries(request.body), a.textContent, menu.attributes['aria-busy']]); return answer(); },
    };
    vm.runInNewContext(source, context);
    const press = (target = a) => click({ target, preventDefault() {}, stopPropagation() {} });
    await (options.twice ? Promise.all([press(), press()]) : press());
    const notices = () => body.children.filter((child) => child.id === 'ys-cache-notice');
    const tick = () => { const due = timers; timers = []; due.forEach((timer) => timer.callback()); };
    return { body, menu, top, document, a, spoken, sent, notices, tick, press, timers: () => timers };
}
const answers = (status, payload) => async () => ({ ok: status === 200, json: async () => payload });
const results = (...list) => answers(200, { success: true, data: { results: list } });
(async () => {
    let page = await run('wp-admin-bar-ys-cache-purge-page', results({ layer: 'Page cache', status: 'ok', message: '<b>3</b> pages' }, { layer: 'CDN', status: 'ok' }));
    check(JSON.stringify(page.sent) === JSON.stringify([['/ajax', { action: 'purge', nonce: 'n', scope: 'page', url: 'https://example.test/a/' }, 'Purging', 'true']]), 'progress shows while the request is sent');
    check(page.a.textContent === 'Purge' && !('aria-busy' in page.menu.attributes), 'the menu is back to normal');
    check(page.notices().length === 1, 'one notice');
    let [notice] = page.notices();
    check(notice.children[0].textContent === 'Done\nPage cache — <b>3</b> pages\nCDN', 'the notice lists every layer as text: ' + notice.children[0].textContent);
    check(!/failed/.test(notice.className), 'a success does not look like a failure');
    check(JSON.stringify(page.spoken) === JSON.stringify([['Purging', undefined], ['Done\nPage cache — <b>3</b> pages\nCDN', 'polite']]), 'screen readers hear the progress and the result');
    const [text, button] = notice.children;
    check(button.tag === 'button' && button.type === 'button' && button.attributes['aria-label'] === 'Close', 'the notice has a close button');
    check(page.timers().length === 1 && page.timers()[0].wait >= 5000, 'a success closes itself, not too soon');
    notice.over = true;
    page.tick();
    check(page.notices().length === 1 && page.timers().length === 1, 'the notice stays while someone reads it');
    notice.over = false;
    page.tick();
    check(page.notices().length === 0 && page.timers().length === 0, 'the notice is gone');

    page = await run('wp-admin-bar-ys-cache-purge-site', results({ layer: 'Page cache', status: 'ok' }));
    check(page.sent[0][1].scope === 'site' && page.sent[0][1].url === '', 'the whole site has no address');
    await page.press();
    check(page.notices().length === 1 && page.timers().length === 1, 'the next result replaces the last one');
    page.notices()[0].children[1].listeners.click();
    check(page.notices().length === 0 && page.timers().length === 0, 'the close button closes the notice');
    check(page.document.activeElement === page.body, 'closing it does not move the focus from elsewhere');
    await page.press();
    page.document.activeElement = page.notices()[0].children[1];
    page.notices()[0].children[1].listeners.click();
    check(page.document.activeElement === page.top, 'the keyboard goes back to the toolbar, not to the top of the page');
    page = await run('wp-admin-bar-ys-cache-purge-site', results({ layer: 'Page cache', status: 'ok' }), { twice: true });
    check(page.sent.length === 1 && page.notices().length === 1, 'pressing twice sends one request');
    await page.press();
    check(page.sent.length === 2, 'the next one is sent when the first is done');
    page.notices()[0].children[1].listeners.click();
    await page.press(new Element('a'));
    check(page.sent.length === 2 && page.notices().length === 0, 'other links are left alone');

    for (const [label, answer, expected] of [
        ['a layer that fails', results({ layer: 'Page cache', status: 'ok' }, { layer: 'CDN', status: 'error', message: 'Token refused' }), 'Failed\nPage cache\nCDN — Token refused'],
        ['an answer with a reason', answers(403, { success: false, data: { message: 'Reload the page.' } }), 'Reload the page.'],
        ['an answer without a reason', answers(500, null), 'Failed'],
        ['an answer that is not JSON', async () => ({ ok: true, json: async () => { throw new SyntaxError(); } }), 'Failed'],
        ['no answer', async () => { throw new TypeError(); }, 'Failed'],
    ]) {
        page = await run('wp-admin-bar-ys-cache-purge-site', answer);
        [notice] = page.notices();
        check(notice && notice.children[0].textContent === expected && /failed/.test(notice.className), label + ': ' + notice?.children[0].textContent);
        check(page.timers().length === 0, label + ' stays until it is closed');
        check(page.spoken[1]?.[1] === 'assertive', label + ' is announced at once');
    }
    page = await run('wp-admin-bar-ys-cache-purge-page', results(), { config: { page: '' } });
    check(page.sent.length === 0 && page.notices()[0]?.children[0].textContent === 'Failed', 'a page without an address still answers the click');
    process.exit(failures ? 1 : 0);
})();
JS );
    exec( escapeshellarg( $node ) . ' ' . escapeshellarg( $harness ) . ' ' . escapeshellarg( dirname( __DIR__ ) . '/assets/js/ys-cache-admin-bar.js' ) . ' 2>&1', $output, $exit );
    unlink( $harness );
    expect( $exit === 0, "The toolbar script in a browser:\n" . implode( "\n", $output ) );
    echo "Admin bar checks passed.\n";
}
