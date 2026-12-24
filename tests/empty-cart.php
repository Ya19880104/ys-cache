<?php
/**
 * php tests/empty-cart.php
 *
 * YS CART 空購物車標記：經過 PHP 的回應依購物車狀態發出、更新或移除標記，讀取器只接受與目前工作階段相符的標記。
 * CLI 不會記錄 Set-Cookie 標頭，所以回應實際送出的 cookie 由同一個檔案在 PHP 內建伺服器裡產生（檔尾），與真實的 YS CART 一起在測試站驗證。
 */

namespace YangSheep\Cache {
    final class YSCache {
        public static array $settings = [ 'early' => true ];

        public static function settings( bool $fresh = false ): array {
            return self::$settings;
        }
    }

    final class YSCacheEarly {
        public static bool $active = true;

        public static function active( array $settings ): bool {
            return self::$active && ! empty( $settings['early'] );
        }
    }
}

namespace YangSheep\Ecommerce\Handlers {
    /** 測試用的 YS CART 購物車：只提供 YS CACHE 會呼叫的唯讀查詢。 */
    final class YSCartHandler {
        public static ?int $count = 0;
        public static int $calls = 0;
        /** 有沒有訪客身分：沒有時讀購物車內容會建立一個。 */
        public static bool $identity = true;
        /** 購物車內容；null 是讀不到（資料庫查詢失敗、資料列毀損），這時 peek_cart_count() 也回 0。 */
        public static ?array $items = [];
        /** 多溫層：legacy_default（沒有開）、active，或 unavailable（開著，附加外掛卻不能用；peek_cart_count() 只數預設溫層）。 */
        public static string $zones = 'legacy_default';
        public static array $snapshot = [ 'cart' => [ 'items' => [] ], 'count' => 0, 'retry' => false ];
        /** 確認是否真的是空的讀了幾次。 */
        public static int $reads = 0;

        public static function get_instance(): self {
            return new self();
        }

        public function peek_cart_count(): int {
            self::$calls++;
            if ( self::$count === null ) {
                throw new \RuntimeException( 'cart storage unavailable' );
            }
            return self::$count;
        }

        public function has_existing_cart_identity(): bool {
            return self::$identity;
        }

        public function try_get_items_raw(): ?array {
            self::$reads++;
            return self::$items;
        }

        public static function partition_policy_state(): array {
            return [ 'state' => self::$zones, 'policy' => null ];
        }

        public function coherent_snapshot(): array {
            self::$reads++;
            return self::$snapshot;
        }
    }
}

namespace {
    use YangSheep\Cache\YSCacheEarly;
    use YangSheep\Cache\YSCacheEarlyRequest as Request;
    use YangSheep\Cache\YSCacheEmptyCart as EmptyCart;
    use YangSheep\Ecommerce\Handlers\YSCartHandler;

    if ( ! in_array( PHP_SAPI, [ 'cli', 'cli-server' ], true ) ) {
        exit;
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
        }
    }

    function add_action( string $hook, $callback, int $priority = 10, int $accepted = 1 ): void {
        $GLOBALS['hooks'][] = [ 'action', $hook, $callback, $priority ];
    }

    function add_filter( string $hook, $callback, int $priority = 10, int $accepted = 1 ): void {
        $GLOBALS['hooks'][] = [ 'filter', $hook, $callback, $priority ];
    }

    function apply_filters( string $hook, $value, ...$args ) {
        if ( $hook === 'ys_ec_cart_key_scope' ) {
            $GLOBALS['scope_context'] = $args[0] ?? null;
            return $GLOBALS['scope'] ?? $value;
        }
        return $value;
    }

    function is_user_logged_in(): bool {
        return $GLOBALS['logged_in'] ?? false;
    }

    function did_action( string $hook ): int {
        return $hook === 'init' && ! isset( $_GET['early'] ) ? 1 : 0;
    }

    function wp_unslash( $value ) {
        return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
    }

    /** WordPress 的 REST 請求：方法已經算進 _method 參數與 X-HTTP-Method-Override 標頭。 */
    final class WP_REST_Request {
        public function __construct( private string $method, private string $route ) {}
        public function get_method(): string { return $this->method; }
        public function get_route(): string { return $this->route; }
    }

    define( 'ABSPATH', sys_get_temp_dir() . '/ys-cache-empty-cart-test/' );
    require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
    require dirname( __DIR__ ) . '/src/YSCacheEarlyRequest.php';
    require dirname( __DIR__ ) . '/src/YSCacheEmptyCart.php';

    // 內建伺服器：一次 WordPress 回應。購物車的狀態由查詢字串指定，later 是頁面產生到一半之後的件數（另一個分頁加了商品）。
    if ( PHP_SAPI === 'cli-server' ) {
        ob_start();
        YSCartHandler::$count = (int) ( $_GET['count'] ?? 0 );
        YSCartHandler::$items = isset( $_GET['unreadable'] ) ? null : [];
        $GLOBALS['scope'] = $_GET['scope'] ?? null;
        if ( isset( $_GET['route'] ) ) {
            // 一次 REST 請求的經過：執行之前、YS CART 執行（count 是執行之後的件數）、送出回應。
            $method = $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ?? $_SERVER['REQUEST_METHOD'];
            if ( isset( $_GET['sent'] ) ) {
                ob_end_flush();
                echo 'The page began. ';
                flush();
            }
            expect_same( 'as before', EmptyCart::beforeChange( 'as before', [], new WP_REST_Request( $method, $_GET['route'] ) ), 'Filters keep their value' );
            if ( isset( $_GET['exhausted'] ) ) {
                // 商品加進去之後記憶體用盡：PHP 丟掉所有緩衝，標頭在 shutdown 之前就送出。
                ini_set( 'display_errors', '0' );
                ini_set( 'memory_limit', '8M' );
                str_repeat( 'x', 64 * 1024 * 1024 );
            }
            EmptyCart::passThrough( null );
        } elseif ( ( $_GET['kind'] ?? '' ) === 'rest' ) {
            EmptyCart::passThrough( null );
        } elseif ( ( $_GET['kind'] ?? '' ) === 'ended' ) {
            // 沒有走到頁面、REST 回應或轉址就結束：PHP 出錯，或自己印出回應的程式（admin-ajax.php）。只剩 shutdown。
            EmptyCart::maintainCreated();
        } else {
            // 一頁的經過：send_headers、載入樣板、wp_head、shutdown。寫入端沒有留住的頁面，標頭在第一次輸出時就送出（flush 指定在哪一步之後）。
            $_GET['later'] ??= YSCartHandler::$count;
            foreach ( [ 'send_headers' => 'maintain', 'template_include' => 'recheckTemplate', 'wp_head' => 'recheck', 'shutdown' => 'maintainCreated' ] as $step => $callback ) {
                $step === 'template_include' ? print( EmptyCart::$callback( 'page.php' ) === 'page.php' ? '' : 'The template got lost. ' ) : EmptyCart::$callback();
                if ( $step === ( $_GET['when'] ?? 'send_headers' ) ) {
                    YSCartHandler::$count = (int) $_GET['later'];
                }
                if ( $step === 'send_headers' && isset( $_GET['redirect'] ) ) {
                    EmptyCart::passThrough( '/elsewhere/' );
                }
                if ( $step === ( $_GET['flush'] ?? '' ) ) {
                    echo ' ';
                    ob_end_flush();
                    flush();
                }
            }
        }
        echo YSCartHandler::$calls . ' ' . YSCartHandler::$reads;
        return;
    }

    $session = '0123456789abcdef0123456789abcdef';
    $marker = Request::emptyCartMarker( $session );
    $cookie = Request::EMPTY_CART_COOKIE;

    // 決策：空的購物車發出標記；有商品或查不到時移除；沒有變化時不送 cookie。
    expect_same( $marker, EmptyCart::decide( [ 'ys_ec_session' => $session ], 0 ), 'Mark a cart verified empty' );
    expect_same( null, EmptyCart::decide( [ 'ys_ec_session' => $session, $cookie => $marker ], 0 ), 'Keep a current marker without sending a cookie' );
    expect_same( '', EmptyCart::decide( [ 'ys_ec_session' => $session, $cookie => $marker ], 2 ), 'Remove the marker once the cart has items' );
    expect_same( '', EmptyCart::decide( [ 'ys_ec_session' => $session, $cookie => $marker ], null ), 'Remove the marker when the cart cannot be read' );
    expect_same( '', EmptyCart::decide( [ 'ys_ec_session' => $session ], 3 ), 'Remove the marker of a cart with items even if the request carried none: another answer may be bringing one' );
    expect_same( '', EmptyCart::decide( [ 'ys_ec_session' => $session ], null ), 'The same for a cart that cannot be read' );
    expect_same( $marker, EmptyCart::decide( [ 'ys_ec_session' => $session, $cookie => Request::emptyCartMarker( 'earlier-session' ) ], 0 ), 'Replace a marker from an earlier session' );
    expect_same( '', EmptyCart::decide( [ 'ys_ec_session' => $session, $cookie => Request::emptyCartMarker( 'earlier-session' ) ], 1 ), 'Remove a marker from an earlier session when the cart has items' );
    expect_same( '', EmptyCart::decide( [ $cookie => $marker ], null ), 'Remove a marker left without a session' );
    expect_same( null, EmptyCart::decide( [ '_ga' => 'GA1.1.1.1' ], null ), 'Send nothing to visitors without a cart session' );
    expect_same( '', EmptyCart::decide( [ 'ys_ec_session' => $session, $cookie => [ 'x' ] ], 1 ), 'Remove a malformed marker' );
    expect_same( $marker, EmptyCart::decide( [ 'ys_ec_session' => $session, $cookie => [ 'x' ] ], 0 ), 'Replace a malformed marker for an empty cart' );
    expect_same( null, EmptyCart::decide( [ 'ys_ec_session' => [ $session ] ], 0 ), 'An array session cookie is not a session' );
    expect_same( null, EmptyCart::decide( [ 'ys_ec_session' => '' ], 0 ), 'An empty session cookie is not a session' );
    expect_same( [ null, null ], [ EmptyCart::decide( [ 'ys_ec_session' => [ $session ] ], 2 ), EmptyCart::decide( [ '_ga' => 'GA1.1.1.1' ], 2, false ) ], 'Without a session there is no marker to remove' );
    // 會改變購物車的請求（加入、移除、清空、結帳）：同時可能有另一個改變正在路上，所以不發出標記，只留下仍然相符的。
    expect_same( [ null, null, '', '' ], [ EmptyCart::decide( [ 'ys_ec_session' => $session ], 0, false ), EmptyCart::decide( [ 'ys_ec_session' => $session, $cookie => $marker ], 0, false ),
        EmptyCart::decide( [ 'ys_ec_session' => $session, $cookie => Request::emptyCartMarker( 'earlier-session' ) ], 0, false ), EmptyCart::decide( [ 'ys_ec_session' => $session ], 1, false ) ],
        'An answer to a request that may change the cart never issues the marker' );

    // YS CART 讀不到購物車時，peek_cart_count() 也回 0：0 要再確認一次，不能確定就當成查不到，否則有商品的訪客七天都看到空的購物車。
    $retry = [ 'cart' => null, 'count' => 0, 'retry' => true ];
    foreach ( [
        'an empty cart'                                  => [ 0, [], 'legacy_default', null, 0, 1 ],
        'items, counted once'                            => [ 2, [ 'a' => [] ], 'legacy_default', null, 2, 0 ],
        'a cart that cannot be read'                     => [ 0, null, 'legacy_default', null, null, 1 ],
        'items that were not counted'                    => [ 0, [ 'a' => [] ], 'legacy_default', null, null, 1 ],
        'temperature zones, all empty'                   => [ 0, [], 'active', null, 0, 1 ],
        'temperature zones that cannot be read'          => [ 0, [], 'active', $retry, null, 1 ],
        'temperature zones with items not counted'       => [ 0, [], 'active', [ 'cart' => [], 'count' => 1, 'retry' => false ], null, 1 ],
        'temperature zones while their add-on is off'    => [ 0, [], 'unavailable', $retry, null, 1 ],
    ] as $label => [ $count, $items, $zones, $snapshot, $expected, $reads ] ) {
        $empty = YSCartHandler::$snapshot;
        YSCartHandler::$count = $count;
        YSCartHandler::$items = $items;
        YSCartHandler::$zones = $zones;
        YSCartHandler::$snapshot = $snapshot ?? $empty;
        YSCartHandler::$reads = 0;
        expect_same( [ $expected, $reads ], [ EmptyCart::cartCount(), YSCartHandler::$reads ], 'The number of items: ' . $label );
        [ YSCartHandler::$count, YSCartHandler::$items, YSCartHandler::$zones, YSCartHandler::$snapshot ] = [ 0, [], 'legacy_default', $empty ];
    }
    YSCartHandler::$identity = false;
    YSCartHandler::$reads = 0;
    expect_same( [ 0, 0 ], [ EmptyCart::cartCount(), YSCartHandler::$reads ], 'Without a cart identity nothing is read: reading would create one' );
    // 看不出訪客有沒有身分的版本：不讀，照舊相信 0。
    $older = new class {
        public function try_get_items_raw(): ?array { throw new RuntimeException( 'Reading the cart creates an identity' ); }
    };
    expect_same( true, ( new ReflectionMethod( EmptyCart::class, 'readAsEmpty' ) )->invoke( null, $older ), 'A version that cannot tell whether there is an identity is not read' );
    YSCartHandler::$identity = true;
    YSCartHandler::$calls = 0;

    // 不查購物車時的處理：早期快取未作用或 YS CART 執行中卻沒有唯讀查詢就移除；這次請求沒有執行 YS CART 就保持原樣。
    expect_same( 'check', EmptyCart::plan( true, true, true ), 'Check the cart while YS CART runs with its read-only lookup' );
    expect_same( 'check', EmptyCart::plan( true, false, true ), 'Check the cart whenever the read-only lookup is available' );
    expect_same( 'delete', EmptyCart::plan( true, true, false ), 'Remove the marker when YS CART runs without the read-only lookup' );
    expect_same( 'keep', EmptyCart::plan( true, false, false ), 'Keep the marker on requests where YS CART did not run' );
    expect_same( [ 'delete', 'delete' ], [ EmptyCart::plan( false, true, true ), EmptyCart::plan( false, false, false ) ], 'Remove the marker while the early cache is off' );

    // 讀取器只接受 PHP 端為目前工作階段發出的標記。
    $config = [ 'host' => 'store.example.test', 'empty_cart_sessions' => EmptyCart::sessions() ];
    expect_same( [ 'ys_ec_session' ], $config['empty_cart_sessions'], 'Verify YS CART sessions while YS CART offers a read-only cart lookup' );
    $server = [ 'REQUEST_METHOD' => 'GET', 'HTTPS' => 'on', 'HTTP_HOST' => 'store.example.test', 'REQUEST_URI' => '/shop/',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)', 'HTTP_ACCEPT' => 'text/html' ];
    $issued = EmptyCart::decide( [ 'ys_ec_session' => $session ], 0 );
    expect_same( true, is_array( Request::evaluate( $server, [ 'ys_ec_session' => $session, $cookie => $issued ], $config ) ), 'The reader serves the session the PHP side marked' );
    expect_same( 'cookie', Request::evaluate( $server, [ 'ys_ec_session' => 'fedcba9876543210fedcba9876543210', $cookie => $issued ], $config ), 'The marker does not carry over to a new session' );

    // maintain()：依 YS CART 的唯讀查詢更新本次請求的 $_COOKIE（實際送出的 Set-Cookie 由 setcookie() 處理）。
    EmptyCart::register();
    $priorities = array_column( $GLOBALS['hooks'], 3, 1 );
    $hooks = array_map( static fn ( array $hook ): string => $hook[0] . ':' . $hook[1], $GLOBALS['hooks'] );
    expect_same( [ 'action:send_headers', 'filter:template_include', 'action:wp_head', 'action:shutdown', 'filter:rest_request_before_callbacks', 'filter:rest_pre_serve_request', 'filter:wp_redirect' ], $hooks,
        'Check the cart on page responses, before and after REST requests, and before redirects' );
    expect_same( [ PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MIN, PHP_INT_MIN, PHP_INT_MIN ], [ $priorities['send_headers'], $priorities['template_include'], $priorities['wp_head'], $priorities['shutdown'], $priorities['rest_request_before_callbacks'] ],
        'Check after other code changed the cart, and before the page or its first part is sent' );

    // 沒有經過 send_headers 的請求（後台、admin-ajax.php）結束時不查購物車。
    $_COOKIE = [ 'ys_ec_session' => $session ];
    EmptyCart::maintainCreated();
    expect_same( [ 0, false ], [ YSCartHandler::$calls, isset( $_COOKIE[ $cookie ] ) ], 'Requests that are not pages cost no cart lookup' );
    expect_same( 'response', EmptyCart::passThrough( 'response' ), 'Filters keep their value' );

    $_COOKIE = [ 'ys_ec_session' => $session ];
    YSCartHandler::$count = 0;
    EmptyCart::maintain();
    expect_same( $marker, $_COOKIE[ $cookie ] ?? null, 'Issue the marker for an empty cart' );
    expect_same( [ 'piece' => 'get_or_create_session' ], $GLOBALS['scope_context'], 'Resolve the cart scope with the same context YS CART uses' );
    YSCartHandler::$count = 2;
    EmptyCart::maintain();
    expect_same( false, isset( $_COOKIE[ $cookie ] ), 'Drop the marker once the cart has items' );
    YSCartHandler::$count = null;
    $_COOKIE[ $cookie ] = $marker;
    EmptyCart::maintain();
    expect_same( false, isset( $_COOKIE[ $cookie ] ), 'Drop the marker when the cart cannot be read' );

    // WordPress 替 $_COOKIE 加上跳脫：以原始值計算，與讀取器在 WordPress 載入前看到的值相同。
    $quoted = "ab'cd0123456789";
    $_COOKIE = [ 'ys_ec_session' => addslashes( $quoted ) ];
    YSCartHandler::$count = 0;
    EmptyCart::maintain();
    expect_same( Request::emptyCartMarker( $quoted ), $_COOKIE[ $cookie ] ?? null, 'Derive the marker from the unslashed session value' );

    // 不處理的情況：登入、活動頁的購物車範圍、早期快取未作用、沒有工作階段時也不查購物車。
    foreach ( [
        'logged in' => static function (): void { $GLOBALS['logged_in'] = true; },
        'campaign scope' => static function (): void { $GLOBALS['scope'] = 'landing_42'; },
        'early cache off' => static function (): void { YSCacheEarly::$active = false; },
    ] as $label => $arrange ) {
        $_COOKIE = [ 'ys_ec_session' => $session ];
        $arrange();
        EmptyCart::maintain();
        expect_same( false, isset( $_COOKIE[ $cookie ] ), 'Leave the marker alone: ' . $label );
        $GLOBALS['logged_in'] = false;
        $GLOBALS['scope'] = null;
        YSCacheEarly::$active = true;
    }
    $_COOKIE = [ '_ga' => 'GA1.1.1.1' ];
    YSCartHandler::$calls = 0;
    EmptyCart::maintain();
    expect_same( [ 0, false ], [ YSCartHandler::$calls, isset( $_COOKIE[ $cookie ] ) ], 'Visitors without a cart session cost no cart lookup' );
    $_COOKIE = [ $cookie => $marker ];
    EmptyCart::maintain();
    expect_same( false, isset( $_COOKIE[ $cookie ] ), 'Remove a marker whose session expired' );

    // 早期快取未作用時不確認購物車，並移除先前發出的標記：恢復後一律重新確認，不沿用期間可能過期的標記。
    YSCacheEarly::$active = false;
    $_COOKIE = [ 'ys_ec_session' => $session, $cookie => $marker ];
    YSCartHandler::$calls = 0;
    EmptyCart::maintain();
    expect_same( [ 0, false ], [ YSCartHandler::$calls, isset( $_COOKIE[ $cookie ] ) ], 'Remove the marker without a cart lookup while the early cache is off' );
    YSCacheEarly::$active = true;

    // 範圍與 YS CART 的 cookie 名稱判斷相同：不合格式的值是預設範圍，合格的活動範圍不動預設購物車的標記。
    foreach ( [ '', 'Landing-42', str_repeat( 'a', 33 ), [ 'landing_42' ] ] as $invalid ) {
        $GLOBALS['scope'] = $invalid;
        $_COOKIE = [ 'ys_ec_session' => $session ];
        EmptyCart::maintain();
        expect_same( $marker, $_COOKIE[ $cookie ] ?? null, 'Treat an invalid scope as the default cart: ' . json_encode( $invalid ) );
    }
    $GLOBALS['scope'] = 'landing_42';
    YSCartHandler::$count = 3;
    $_COOKIE = [ 'ys_ec_session' => $session, $cookie => $marker ];
    EmptyCart::maintain();
    expect_same( $marker, $_COOKIE[ $cookie ] ?? null, 'A campaign cart scope leaves the default cart marker alone' );
    $GLOBALS['scope'] = null;

    // 頁面渲染中才建立的工作階段（例如頁首的購物車圖示）：頁面送出之前補上標記。工作階段沒有變時不再查購物車。
    $other = 'fedcba9876543210fedcba9876543210';
    foreach ( [
        'made while the page renders' => [ [ '_ga' => 'GA1.1.1.1' ], $session, 0, $marker, 1 ],
        'made together with its first item' => [ [], $session, 2, null, 1 ],
        'replaced while the page renders' => [ [ 'ys_ec_session' => $other, $cookie => Request::emptyCartMarker( $other ) ], $session, 0, $marker, 2 ],
        'replaced by a cart with items' => [ [ 'ys_ec_session' => $other, $cookie => Request::emptyCartMarker( $other ) ], $session, 1, null, 2 ],
        'not made' => [ [ '_ga' => 'GA1.1.1.1' ], null, 0, null, 0 ],
        'already checked' => [ [ 'ys_ec_session' => $session ], null, 0, $marker, 1 ],
        'already checked, with a marker' => [ [ 'ys_ec_session' => $session, $cookie => $marker ], null, 0, $marker, 1 ],
        'already checked, with items' => [ [ 'ys_ec_session' => $session ], null, 3, null, 1 ],
        'an array' => [ [ 'ys_ec_session' => [ $session ] ], null, 0, null, 0 ],
    ] as $label => [ $before, $made, $count, $expected, $lookups ] ) {
        $_COOKIE = $before;
        YSCartHandler::$count = isset( $before[ $cookie ] ) ? 0 : $count;
        YSCartHandler::$calls = 0;
        EmptyCart::maintain();
        if ( $made !== null ) {
            $_COOKIE['ys_ec_session'] = $made;
        }
        YSCartHandler::$count = $count;
        EmptyCart::maintainCreated();
        expect_same( [ $expected, $lookups ], [ $_COOKIE[ $cookie ] ?? null, YSCartHandler::$calls ], 'A session ' . $label );
    }

    // 回應實際送出的 cookie：M 是發出標記，D 是移除；後面是查了幾次件數、確認了幾次是不是真的空的（多溫層的商店每次確認要多查很多次資料庫）。
    if ( function_exists( 'curl_init' ) && function_exists( 'proc_open' ) ) {
        $probe = stream_socket_server( 'tcp://127.0.0.1:0' );
        $address = stream_socket_get_name( $probe, false );
        fclose( $probe );
        $log = sys_get_temp_dir() . '/ys-cache-empty-cart-' . bin2hex( random_bytes( 6 ) ) . '.log';
        $server = proc_open( [ PHP_BINARY, '-S', $address, __FILE__ ], [ [ 'pipe', 'r' ], [ 'file', $log, 'a' ], [ 'file', $log, 'a' ] ], $pipes );
        try {
            for ( $ready = false, $i = 0; $i < 50 && ! $ready; $i++ ) {
                usleep( 100000 );
                $socket = @stream_socket_client( 'tcp://' . $address, $errno, $error, 0.2 );
                $ready = $socket !== false && fclose( $socket );
            }
            expect_same( true, $ready, 'Start the PHP built-in server' );
            $answer = static function ( string $method, string $query, array $cookies, array $headers = [] ) use ( $address, $cookie, $marker ): array {
                $curl = curl_init( 'http://' . $address . '/?' . $query );
                $pairs = array_map( static fn ( string $name, string $value ): string => $name . '=' . $value, array_keys( $cookies ), $cookies );
                curl_setopt_array( $curl, [ CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_NOBODY => $method === 'HEAD',
                    CURLOPT_HTTPHEADER => [ ...( $pairs === [] ? [] : [ 'Cookie: ' . implode( '; ', $pairs ) ] ), ...$headers ] ] );
                [ $head, $body ] = explode( "\r\n\r\n", (string) curl_exec( $curl ), 2 ) + [ '', '' ];
                preg_match_all( '~^Set-Cookie: ' . $cookie . '=([^;]*);(.*)$~im', $head, $sent, PREG_SET_ORDER );
                $sent = array_map( static function ( array $line ) use ( $marker ): string {
                    // 標記一小時後就要重新確認：萬一留下了不該留的，也不會久過一小時。
                    return $line[1] === $marker && str_contains( $line[2], 'Max-Age=3600;' ) ? 'M' : ( str_contains( $line[2], 'Max-Age=0;' ) ? 'D' : trim( $line[0] ) );
                }, $sent );
                return [ implode( '', $sent ), $body ];
            };
            $own = [ 'ys_ec_session' => $session ];
            $marked = $own + [ $cookie => $marker ];
            $older = $own + [ $cookie => Request::emptyCartMarker( 'earlier-session' ) ];
            foreach ( [
                'A page for an empty cart' => [ [ 'GET', 'count=0', $own ], [ 'M', '4 1' ] ],
                'A page whose first part is sent before the head' => [ [ 'GET', 'count=0&flush=template_include', $own ], [ 'M', ' 2 1' ] ],
                'A HEAD request' => [ [ 'HEAD', 'count=0', $own ], [ 'M', '' ] ],
                'The next page of the same visitor' => [ [ 'GET', 'count=0', $marked ], [ '', '1 0' ] ],
                'A page for a cart with items' => [ [ 'GET', 'count=2', $own ], [ 'D', '1 0' ] ],
                'A page for a cart that cannot be read' => [ [ 'GET', 'count=0&unreadable=1', $own ], [ 'D', '1 1' ] ],
                'An item added before the template' => [ [ 'GET', 'count=0&later=1&flush=template_include', $own ], [ 'MD', ' 2 1' ] ],
                'An item added before the head' => [ [ 'GET', 'count=0&later=1&when=template_include&flush=wp_head', $own ], [ 'MD', ' 3 1' ] ],
                'An item added while the page is made and held back' => [ [ 'GET', 'count=0&later=1&when=wp_head', $own ], [ 'MD', '4 1' ] ],
                'An item added after the headers were sent' => [ [ 'GET', 'count=0&later=1&when=wp_head&flush=wp_head', $own ], [ 'M', ' 3 1' ] ],
                'An item added while the page of a marked visitor is made' => [ [ 'GET', 'count=0&later=1', $marked ], [ '', '1 0' ] ],
                'A redirect after the cart got an item' => [ [ 'GET', 'count=0&later=1&redirect=1', $own ], [ 'MD', '2 1' ] ],
                'A redirect for a cart with items' => [ [ 'GET', 'count=1&redirect=1', $own ], [ 'D', '2 0' ] ],
                'Reading the cart through REST' => [ [ 'GET', 'kind=rest&count=0', $own ], [ 'M', '1 1' ] ],
                'Removing the last item' => [ [ 'DELETE', 'kind=rest&count=0', $own ], [ '', '1 0' ] ],
                'Removing the last item through GET' => [ [ 'GET', 'kind=rest&count=0&_method=DELETE', $own ], [ '', '1 0' ] ],
                'Removing the last item through an overridden GET' => [ [ 'GET', 'kind=rest&count=0', $own, [ 'X-HTTP-Method-Override: DELETE' ] ], [ '', '1 0' ] ],
                'Adding an item without a marker in the request' => [ [ 'POST', 'kind=rest&count=1', $own ], [ 'D', '1 0' ] ],
                'Adding an item' => [ [ 'POST', 'kind=rest&count=1', $marked ], [ 'D', '1 0' ] ],
                'A page view reported by a script' => [ [ 'POST', 'kind=rest&count=0', $marked ], [ '', '1 0' ] ],
                'A page view reported with an older marker' => [ [ 'POST', 'kind=rest&count=0', $older ], [ 'D', '1 0' ] ],
                'Adding an item that ends in an error' => [ [ 'POST', 'kind=ended&count=1', $marked ], [ 'D', '1 0' ] ],
                // 改購物車的 REST 請求在執行之前就移除標記，之後不管怎麼結束都有效，也不必再查購物車。
                'Adding an item through YS CART' => [ [ 'POST', 'route=/ys-ecommerce-headless/v1/cart/items&count=1', $marked ], [ 'D', '0 0' ] ],
                'The same without a marker in the request' => [ [ 'POST', 'route=/ys-ecommerce-headless/v1/cart/items&count=1', $own ], [ 'D', '0 0' ] ],
                'Adding an item through an overridden GET' => [ [ 'GET', 'route=/ys-ecommerce-headless/v1/cart/items&count=1', $marked, [ 'X-HTTP-Method-Override: POST' ] ], [ 'D', '0 0' ] ],
                'Adding an item that uses up the memory' => [ [ 'POST', 'route=/ys-ecommerce-headless/v1/cart/items&count=1&exhausted=1', $marked ], [ 'D', '' ] ],
                'Adding an item to a cart that cannot be read afterwards' => [ [ 'POST', 'route=/ys-ecommerce-headless/v1/cart/buy-now&count=0', $marked ], [ 'D', '0 0' ] ],
                'Adding an item to the cart of a campaign page' => [ [ 'POST', 'route=/ys-ecommerce-headless/v1/cart/items&count=1&scope=landing_42', $marked ], [ '', '0 0' ] ],
                'Adding an item from within a page that is already on its way' => [ [ 'POST', 'route=/ys-ecommerce-headless/v1/cart/items&count=1&sent=1', $marked ], [ '', 'The page began. 0 0' ] ],
                'Reading the cart' => [ [ 'GET', 'route=/ys-ecommerce-headless/v1/cart&count=0', $own ], [ 'M', '1 1' ] ],
                'Another request to YS CART' => [ [ 'POST', 'route=/ys-ecommerce-headless/v1/account/coupons/claim&count=0', $marked ], [ '', '1 0' ] ],
                'Another plugin with a cart of its own' => [ [ 'POST', 'route=/wc/store/v1/cart/add-item&count=0', $marked ], [ '', '1 0' ] ],
                'A first item, before there is a session' => [ [ 'POST', 'route=/ys-ecommerce-headless/v1/cart/items&count=0', [] ], [ '', '0 0' ] ],
                'A form handled by admin-ajax.php' => [ [ 'POST', 'kind=ended&count=0', $marked ], [ '', '1 0' ] ],
                'The same without a marker' => [ [ 'POST', 'kind=ended&count=1', $own ], [ '', '0 0' ] ],
                'Reading through admin-ajax.php' => [ [ 'GET', 'kind=ended&count=1', $marked ], [ '', '0 0' ] ],
                'An error before WordPress was loaded' => [ [ 'POST', 'kind=ended&count=1&early=1', $marked ], [ '', '0 0' ] ],
                'A visitor without a session' => [ [ 'GET', 'count=0', [ '_ga' => 'GA1.1.1.1' ] ], [ '', '0 0' ] ],
                'A marker without its session' => [ [ 'POST', 'kind=rest&count=0', [ $cookie => $marker ] ], [ 'D', '0 0' ] ],
            ] as $label => [ $request, $expected ] ) {
                expect_same( $expected, $answer( ...$request ), $label );
            }
        } finally {
            proc_terminate( $server );
            proc_close( $server );
            @unlink( $log );
        }
    }

    echo "Empty cart marker checks passed.\n";
}
