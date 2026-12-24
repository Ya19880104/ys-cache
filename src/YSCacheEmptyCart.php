<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * YS CART 空購物車工作階段的標記 cookie。
 *
 * YS CART 只有訪客工作階段 cookie（ys_ec_session），沒有 WooCommerce 那種「購物車有商品」的 cookie，
 * 所以逛過購物車頁、沒有加購的訪客原本一律交給 WordPress 渲染。YS CACHE 在三種經過 WordPress 的回應裡
 * （頁面、REST 回應、轉址）以 YS CART 不會建立新身分的唯讀查詢確認購物車：
 *
 * - 購物車是空的：發出綁定這個工作階段的標記（YSCacheEarlyRequest::emptyCartMarker()），讀取器看到相符的標記就送出快取。
 *   頁面在開始渲染前（send_headers）確認；渲染中才建立的工作階段（例如頁首的購物車圖示）見 maintainCreated()。
 * - 有商品、讀不到購物車（readAsEmpty()）、或換了工作階段：移除標記，讀取器回到交給 WordPress，頁首的購物車數量由 WordPress 照常渲染。
 * - 早期快取未作用，或 YS CART 在執行卻沒有唯讀查詢：移除標記（見 plan()）。
 *
 * 同一位訪客的幾個回應可能重疊（移除最後一件，馬上又加另一件；頁面還在產生時加了商品），標記留錯了，有商品的訪客會看到空的購物車。
 * 所以只有讀取頁面或資料的請求發出標記，會改變購物車的請求（POST、DELETE 等）只移除，YS CART 的購物車路由在執行之前就移除（beforeChange()）；
 * 購物車不是空的時一律移除，不管這次請求有沒有帶標記；頁面送出前再確認一次。回應在路上遺失時（按下加入購物車後馬上離開）來不及移除，由 LIFETIME 限制。
 *
 * 標記不含工作階段本身；偽造標記只會讓偽造者自己看到公開頁面，不會影響其他訪客。
 */
final class YSCacheEmptyCart {
    public const SESSION_COOKIE = 'ys_ec_session';
    private const HANDLER = 'YangSheep\Ecommerce\Handlers\YSCartHandler';
    /** 標記一小時後到期，由 WordPress 重新確認：帶著購物車工作階段的訪客最多每小時多產生一頁，留錯的標記也不會久過一小時。 */
    private const LIFETIME = 3600;
    /** YS CART 購物車的 REST 路由：加入、改數量、移除、立即購買、加購、贈品、優惠券。 */
    private const CART_ROUTES = '~\A/ys-ecommerce-headless/v\d+/cart(?:/|\z)~';
    /** 這次請求最近確認過的工作階段（maintain()）；null 是還沒有確認過。 */
    private static ?string $checked = null;

    public static function register(): void {
        add_action( 'send_headers', [ self::class, 'maintain' ], PHP_INT_MAX, 0 );
        // 主查詢與 template_redirect 做完、樣板還沒輸出，以及區塊佈景已經算好內容、正要印出頁首的時候。
        add_filter( 'template_include', [ self::class, 'recheckTemplate' ], PHP_INT_MAX, 1 );
        add_action( 'wp_head', [ self::class, 'recheck' ], PHP_INT_MIN, 0 );
        // WordPress 在 shutdown 優先序 1 才送出緩衝裡的頁面。
        add_action( 'shutdown', [ self::class, 'maintainCreated' ], PHP_INT_MIN, 0 );
        // REST 請求在 parse_request 就送出回應，不會經過 send_headers；購物車的增減都走 REST。
        add_filter( 'rest_request_before_callbacks', [ self::class, 'beforeChange' ], PHP_INT_MIN, 3 );
        // rest_pre_serve_request 每個 HTTP 請求只套用一次（批次請求在全部子請求之後），嵌入連結的內部請求不會重複查詢購物車。
        add_filter( 'rest_pre_serve_request', [ self::class, 'passThrough' ], PHP_INT_MAX, 1 );
        // 在 template_redirect 改了購物車再轉址的流程（例如還原購物車連結），轉址前再確認一次。
        add_filter( 'wp_redirect', [ self::class, 'passThrough' ], PHP_INT_MAX, 1 );
    }

    /**
     * YS CART 執行改購物車的 REST 請求之前，先移除標記，並原樣傳回篩選器的值。之後不管怎麼結束都已經移除：商品加進去之後記憶體用盡（PHP
     * 丟掉緩衝，標頭在 shutdown 之前就送出），或讀不到購物車而把它數成 0。回應送出時也不必再查購物車（maintain()）。
     */
    public static function beforeChange( $response, $handler = null, $request = null ) {
        if ( $request instanceof \WP_REST_Request && ! in_array( $request->get_method(), [ 'GET', 'HEAD' ], true ) &&
            preg_match( self::CART_ROUTES, $request->get_route() ) === 1 && ! headers_sent() && self::session() !== '' && self::scope() === 'default' ) {
            self::send( '' );
        }
        return $response;
    }

    /** 確認標記後原樣傳回篩選器的值（REST 回應或轉址網址）。 */
    public static function passThrough( $value ) {
        self::maintain();
        return $value;
    }

    /** 讀取器可以用標記確認的工作階段 cookie（YS CART 提供唯讀購物車查詢時）。 */
    public static function sessions(): array {
        return class_exists( self::HANDLER ) && method_exists( self::HANDLER, 'get_instance' ) && method_exists( self::HANDLER, 'peek_cart_count' )
            ? [ self::SESSION_COOKIE ] : [];
    }

    /**
     * YS CART 這次請求看到的購物車商品數；YS CART 不在、沒有唯讀查詢、查詢失敗，或不能確定是空的時回傳 null。
     *
     * @param bool $prove 件數是 0 時再確認一次（readAsEmpty()）。開著多溫層的商店每次要多查一百多次資料庫，所以只在要存頁面或發出標記時確認。
     */
    public static function cartCount( bool $prove = true ): ?int {
        if ( self::sessions() === [] ) {
            return null;
        }
        try {
            $handler = ( self::HANDLER )::get_instance();
            if ( ! is_object( $handler ) || ! is_callable( [ $handler, 'peek_cart_count' ] ) ) {
                return null;
            }
            $count = max( 0, (int) $handler->peek_cart_count() );
            return $count === 0 && $prove && ! self::readAsEmpty( $handler ) ? null : $count;
        } catch ( \Throwable $failure ) {
            return null;
        }
    }

    /**
     * YS CART 讀不到購物車時（資料庫查詢失敗、資料列毀損），peek_cart_count() 也回 0；多溫層的附加外掛停用或出錯時，它只數預設溫層。
     * 把這種 0 當成空的，有商品的訪客會拿到標記，看到空的購物車（YS CART 的腳本載入頁面時不會重新讀取購物車）。
     * 所以 0 要再讀一次：多溫層開著時以整台購物車的快照（讀不到時 retry 是 true），其他時候以分得出「空的」和「讀不到」的內容查詢。
     * 沒有訪客身分就是空的，不必再讀（讀取會建立一個新身分）；舊版 YS CART 看不出有沒有身分，或沒有這些查詢時，照舊相信 0。
     */
    private static function readAsEmpty( object $handler ): bool {
        if ( ! is_callable( [ $handler, 'has_existing_cart_identity' ] ) || ! $handler->has_existing_cart_identity() ) {
            return true;
        }
        $zones = is_callable( [ $handler, 'partition_policy_state' ] ) ? $handler::partition_policy_state() : [];
        if ( ( $zones['state'] ?? 'legacy_default' ) !== 'legacy_default' && is_callable( [ $handler, 'coherent_snapshot' ] ) ) {
            $cart = $handler->coherent_snapshot();
            return empty( $cart['retry'] ) && (int) ( $cart['count'] ?? 1 ) === 0;
        }
        return ! is_callable( [ $handler, 'try_get_items_raw' ] ) || $handler->try_get_items_raw() === [];
    }

    /**
     * 這次回應要對標記做的事：回傳要發出的標記值、空字串（移除標記），或 null（不需要送 cookie）。
     *
     * @param array    $cookies 這次請求的 cookie（已去除 WordPress 加上的跳脫）。
     * @param int|null $count   購物車商品數；null 表示查不到，視同有商品。
     * @param bool     $reading 這次請求只讀取，不會改變購物車（reading()）：只有這時才發出標記。
     */
    public static function decide( array $cookies, ?int $count, bool $reading = true ): ?string {
        $session = $cookies[ self::SESSION_COOKIE ] ?? null;
        $marked = array_key_exists( YSCacheEarlyRequest::EMPTY_CART_COOKIE, $cookies );
        if ( ! is_string( $session ) || $session === '' ) {
            return $marked ? '' : null;
        }
        if ( $count !== 0 ) {
            return '';
        }
        $wanted = YSCacheEarlyRequest::emptyCartMarker( $session );
        if ( $marked && $cookies[ YSCacheEarlyRequest::EMPTY_CART_COOKIE ] === $wanted ) {
            return null;
        }
        return $reading ? $wanted : ( $marked ? '' : null );
    }

    /** 只讀取的請求。WordPress 也接受以 _method 參數或 X-HTTP-Method-Override 標頭把 GET 變成別的方法（REST API）。 */
    private static function reading(): bool {
        return in_array( strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ), [ 'GET', 'HEAD' ], true )
            && ! isset( $_GET['_method'] ) && ! isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] );
    }

    /**
     * 這次回應怎麼處理標記：'check' 照常確認購物車；'delete' 移除標記；'keep' 保持原樣。
     *
     * - 早期快取未作用：移除，恢復後一律重新確認（期間購物車可能已經改變）。
     * - YS CART 在執行，但沒有唯讀查詢（舊版或介面不同）：無法確認購物車，移除。
     * - YS CART 這次請求沒有執行（逐頁停用外掛、相容性檢查未通過）：這次請求不會改動購物車，保持原樣，
     *   否則訪客每經過一個沒有 YS CART 的頁面就失去快取。
     *
     * @param bool $active  早期快取作用中。
     * @param bool $running YS CART 這次請求有執行（YS_ECOMMERCE_VERSION 只在通過相容性檢查後才定義）。
     * @param bool $lookup  可以呼叫 YS CART 的唯讀購物車查詢。
     */
    public static function plan( bool $active, bool $running, bool $lookup ): string {
        if ( ! $active ) {
            return 'delete';
        }
        if ( $lookup ) {
            return 'check';
        }
        return $running ? 'delete' : 'keep';
    }

    /**
     * 頁面渲染中才建立的工作階段，send_headers 時還沒有。寫入端留住了整頁，這時標頭還沒送出：標記和 YS CART 的 cookie 在同一個回應送出，
     * 訪客的下一頁就由讀取器送出。沒有留住的頁面標頭已經送出，標記由下一個回應補上。
     *
     * 不走 YS CART 路由而改變購物車的請求（例如別的外掛在 admin-ajax.php 加入商品）可能一次都沒有確認就結束：訪客帶著標記時在這裡確認。
     * WordPress 還沒載入完就出錯的，購物車還沒有人動過。
     */
    public static function maintainCreated(): void {
        if ( self::$checked === null ) {
            if ( ! self::reading() && isset( $_COOKIE[ YSCacheEarlyRequest::EMPTY_CART_COOKIE ] ) && did_action( 'init' ) > 0 ) {
                self::maintain();
            }
            return;
        }
        if ( self::session() !== self::$checked ) {
            self::maintain();
        } else {
            self::recheck();
        }
    }

    /** template_include 篩選器：原樣傳回樣板。 */
    public static function recheckTemplate( $template ) {
        self::recheck();
        return $template;
    }

    /**
     * 這次回應發出了標記、標頭還沒送出：再查一次件數，不是空的就收回。頁面產生的期間，訪客可能在別的分頁加了商品，那個回應的移除會比
     * 這一頁先到。沒有發出標記時不查。
     */
    public static function recheck(): void {
        if ( ! headers_sent() && (string) self::sent() !== '' && self::cartCount( false ) !== 0 ) {
            self::send( '' );
        }
    }

    /** 這次回應的標頭裡最後一次處理標記的結果：標記值，或空字串（移除）；還沒有時是 null。 */
    private static function sent(): ?string {
        $sent = null;
        foreach ( headers_list() as $header ) {
            if ( preg_match( '~\ASet-Cookie:\s*' . preg_quote( YSCacheEarlyRequest::EMPTY_CART_COOKIE, '~' ) . '=([^;]*)~i', $header, $match ) === 1 ) {
                $sent = $match[1] === 'deleted' ? '' : $match[1];
            }
        }
        return $sent;
    }

    /** 這次請求的工作階段：訪客帶來的，或 YS CART 剛建立的（它也寫進 $_COOKIE）；沒有時是空字串。 */
    private static function session(): string {
        $session = $_COOKIE[ self::SESSION_COOKIE ] ?? '';
        return is_string( $session ) ? $session : '';
    }

    /** 依購物車狀態發出、更新或移除標記。只在訪客未登入、且是 YS CART 預設購物車範圍時確認購物車。 */
    public static function maintain(): void {
        if ( headers_sent() || is_user_logged_in() ) {
            return;
        }
        self::$checked = self::session();
        $cookies = wp_unslash( $_COOKIE );
        $cookies = is_array( $cookies ) ? $cookies : [];
        $plan = self::plan( YSCacheEarly::active( YSCache::settings() ), defined( 'YS_ECOMMERCE_VERSION' ), self::sessions() !== [] );
        if ( $plan !== 'check' ) {
            if ( $plan === 'delete' && array_key_exists( YSCacheEarlyRequest::EMPTY_CART_COOKIE, $cookies ) ) {
                self::send( '' );
            }
            return;
        }
        // 活動頁另有自己的購物車（ys_ec_session_<scope>），不動這裡的標記。
        if ( self::scope() !== 'default' ) {
            return;
        }
        $reading = self::reading();
        if ( ! $reading && self::sent() === '' ) {
            return; // 已經移除（beforeChange()），這種請求也不會發出標記。
        }
        // 標記已經相符（發出時確認過），或這次不會發出標記：查件數就夠了，不必再確認 0 是不是真的空的。
        $prove = $reading && self::decide( $cookies, 0, $reading ) !== null;
        $value = self::decide( $cookies, self::$checked !== '' ? self::cartCount( $prove ) : null, $reading );
        if ( $value !== null ) {
            self::send( $value );
        }
    }

    /** 與 YS CART 決定購物車 cookie 名稱相同的範圍：不符合 ^[a-z0-9_]{1,32}$ 的值一律是預設範圍。 */
    private static function scope(): string {
        $scope = apply_filters( 'ys_ec_cart_key_scope', 'default', [ 'piece' => 'get_or_create_session' ] );
        $scope = is_scalar( $scope ) ? (string) $scope : '';
        return preg_match( '/^[a-z0-9_]{1,32}$/', $scope ) ? $scope : 'default';
    }

    /** 發出標記（空字串表示移除）；同一個回應裡和上次相同的不重複送。 */
    private static function send( string $value ): void {
        if ( $value === self::sent() ) {
            return;
        }
        setcookie( YSCacheEarlyRequest::EMPTY_CART_COOKIE, $value, [
            'expires'  => $value === '' ? 1 : time() + self::LIFETIME,
            'path'     => defined( 'COOKIEPATH' ) && is_string( COOKIEPATH ) && COOKIEPATH !== '' ? COOKIEPATH : '/',
            'domain'   => defined( 'COOKIE_DOMAIN' ) && is_string( COOKIE_DOMAIN ) ? COOKIE_DOMAIN : '',
            'secure'   => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ] );
        // 同一個請求稍後再確認時（例如轉址前），以這次送出的值為準，不重複送出相同的 cookie。
        if ( $value === '' ) {
            unset( $_COOKIE[ YSCacheEarlyRequest::EMPTY_CART_COOKIE ] );
        } else {
            $_COOKIE[ YSCacheEarlyRequest::EMPTY_CART_COOKIE ] = $value;
        }
    }
}
