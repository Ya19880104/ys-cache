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
 * - 有商品、查詢丟出錯誤、或換了工作階段：移除標記，讀取器回到交給 WordPress，頁首的購物車數量由 WordPress 照常渲染。
 * - 早期快取未作用，或 YS CART 在執行卻沒有唯讀查詢：移除標記（見 plan()）。
 *
 * 標記不含工作階段本身；偽造標記只會讓偽造者自己看到公開頁面，不會影響其他訪客。
 */
final class YSCacheEmptyCart {
    public const SESSION_COOKIE = 'ys_ec_session';
    private const HANDLER = 'YangSheep\Ecommerce\Handlers\YSCartHandler';
    /** 與 YS CART 訪客工作階段的預設壽命相同（7 天）；工作階段先到期時，留下的標記不會再相符。 */
    private const LIFETIME = 604800;
    /** 這次請求最近確認過的工作階段（maintain()）；null 是還沒有確認過。 */
    private static ?string $checked = null;

    public static function register(): void {
        add_action( 'send_headers', [ self::class, 'maintain' ], PHP_INT_MAX, 0 );
        // WordPress 在 shutdown 優先序 1 才送出緩衝裡的頁面。
        add_action( 'shutdown', [ self::class, 'maintainCreated' ], PHP_INT_MIN, 0 );
        // REST 請求在 parse_request 就送出回應，不會經過 send_headers；購物車的增減都走 REST。
        // rest_pre_serve_request 每個 HTTP 請求只套用一次（批次請求在全部子請求之後），嵌入連結的內部請求不會重複查詢購物車。
        add_filter( 'rest_pre_serve_request', [ self::class, 'passThrough' ], PHP_INT_MAX, 1 );
        // 在 template_redirect 改了購物車再轉址的流程（例如還原購物車連結），轉址前再確認一次。
        add_filter( 'wp_redirect', [ self::class, 'passThrough' ], PHP_INT_MAX, 1 );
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

    /** YS CART 這次請求看到的購物車商品數；YS CART 不在、沒有唯讀查詢或查詢失敗時回傳 null。 */
    public static function cartCount(): ?int {
        if ( self::sessions() === [] ) {
            return null;
        }
        try {
            $handler = ( self::HANDLER )::get_instance();
            return is_object( $handler ) && is_callable( [ $handler, 'peek_cart_count' ] ) ? max( 0, (int) $handler->peek_cart_count() ) : null;
        } catch ( \Throwable $failure ) {
            return null;
        }
    }

    /**
     * 這次回應要對標記做的事：回傳要發出的標記值、空字串（移除標記），或 null（不需要送 cookie）。
     *
     * @param array    $cookies 這次請求的 cookie（已去除 WordPress 加上的跳脫）。
     * @param int|null $count   購物車商品數；null 表示查不到，視同有商品。
     */
    public static function decide( array $cookies, ?int $count ): ?string {
        $session = $cookies[ self::SESSION_COOKIE ] ?? null;
        $wanted = is_string( $session ) && $session !== '' && $count === 0 ? YSCacheEarlyRequest::emptyCartMarker( $session ) : '';
        if ( ! array_key_exists( YSCacheEarlyRequest::EMPTY_CART_COOKIE, $cookies ) ) {
            return $wanted === '' ? null : $wanted;
        }
        return $cookies[ YSCacheEarlyRequest::EMPTY_CART_COOKIE ] === $wanted ? null : $wanted;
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
     * 訪客的下一頁就由讀取器送出。沒有留住的頁面標頭已經送出，標記由下一個回應補上。工作階段沒有變時不再查購物車。
     */
    public static function maintainCreated(): void {
        if ( self::$checked !== null && self::session() !== self::$checked ) {
            self::maintain();
        }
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
        $value = self::decide( $cookies, self::$checked !== '' ? self::cartCount() : null );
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

    /** 發出標記（空字串表示移除）。 */
    private static function send( string $value ): void {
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
