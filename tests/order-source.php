<?php
/**
 * YS CART 記錄訂單來源（YSOrderAttribution::maybe_capture_visit()，init 20）時，看得到讀取器拿掉的廣告參數；其他外掛與頁面看不到。
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce\Analytics {
    final class YSOrderAttribution {
        public static array $seen = [];
        public static bool $fails = false;

        public static function maybe_capture_visit(): void {
            self::$seen[] = $_GET;
            if ( self::$fails ) {
                throw new \RuntimeException( 'capture failed' );
            }
        }
    }
}

namespace {
    use YangSheep\Cache\YSCacheIntegrations;
    use YangSheep\Ecommerce\Analytics\YSOrderAttribution;

    define( 'ABSPATH', __DIR__ . '/' );

    // WordPress 的掛鉤：同一個掛鉤執行到一半時，後面的優先序可以拿掉或加上回呼。
    $GLOBALS['hooks'] = [];
    function add_action( string $hook, $callback, int $priority = 10, int $arguments = 1 ): bool {
        $GLOBALS['hooks'][ $hook ][ $priority ][] = $callback;
        ksort( $GLOBALS['hooks'][ $hook ] );
        return true;
    }
    function add_filter( ...$arguments ): bool {
        return add_action( ...$arguments );
    }
    function has_action( string $hook, $callback = false ) {
        foreach ( $GLOBALS['hooks'][ $hook ] ?? [] as $priority => $callbacks ) {
            if ( in_array( $callback, $callbacks, true ) ) {
                return $priority;
            }
        }
        return false;
    }
    function remove_action( string $hook, $callback, int $priority = 10 ): bool {
        $at = array_search( $callback, $GLOBALS['hooks'][ $hook ][ $priority ] ?? [], true );
        if ( $at === false ) {
            return false;
        }
        unset( $GLOBALS['hooks'][ $hook ][ $priority ][ $at ] );
        return true;
    }
    function do_action( string $hook ): void {
        for ( $priority = 0; $priority <= 100; $priority++ ) {
            for ( $at = 0; $at < 9; $at++ ) {
                if ( isset( $GLOBALS['hooks'][ $hook ][ $priority ][ $at ] ) ) {
                    $GLOBALS['hooks'][ $hook ][ $priority ][ $at ]();
                }
            }
        }
    }
    function wp_slash( $value ) {
        return is_array( $value ) ? array_map( 'wp_slash', $value ) : ( is_string( $value ) ? addslashes( $value ) : $value );
    }

    require dirname( __DIR__ ) . '/src/YSCacheIntegrations.php';

    function check( bool $right, string $label ): void {
        if ( ! $right ) {
            fwrite( STDERR, "FAIL: {$label}\n" );
            exit( 1 );
        }
    }

    // 一次造訪：$capture 是 YS CART 掛的優先序（null 表示沒有 YS CART 的記錄）。回傳其他外掛在 init 看到的參數。
    $visit = static function ( ?int $capture, array $get ): array {
        $GLOBALS['hooks'] = [];
        YSOrderAttribution::$seen = [];
        $_GET = $_REQUEST = $get;
        $others = [];
        add_action( 'init', [ YSCacheIntegrations::class, 'wrapYsCartSource' ], 0, 0 );
        if ( $capture !== null ) {
            add_action( 'init', [ YSOrderAttribution::class, 'maybe_capture_visit' ], $capture );
        }
        foreach ( [ 10, 20, 30 ] as $priority ) {
            add_action( 'init', static function () use ( &$others ): void {
                $others[] = $_GET;
            }, $priority );
        }
        do_action( 'init' );
        return $others;
    };
    $page = [ 'product' => 'soap' ];

    define( 'YS_CACHE_STRIPPED_QUERY', "utm_source=o%27hara&utm_medium=cpc&gclid=Test-Click_123&product=other" );
    $campaign = [ 'utm_source' => "o\\'hara", 'utm_medium' => 'cpc', 'gclid' => 'Test-Click_123' ];
    $others = $visit( 20, $page );
    check( count( YSOrderAttribution::$seen ) === 1, 'The visit is recorded once' );
    check( array_intersect_key( YSOrderAttribution::$seen[0], $campaign ) === $campaign, 'YS CART sees the campaign, slashed as WordPress does' );
    check( YSOrderAttribution::$seen[0]['product'] === 'soap', 'Parameters of the page itself keep their value' );
    check( $others === [ $page, $page, $page ], 'Other plugins never see the campaign' );
    check( $_GET === $page && $_REQUEST === $page, 'The page is rendered without the campaign' );
    $visit( 5, $page );
    check( count( YSOrderAttribution::$seen ) === 1 && isset( YSOrderAttribution::$seen[0]['gclid'] ), 'Any priority of the recorder works' );
    check( has_action( 'init', [ YSCacheIntegrations::class, 'recordYsCartSource' ] ) === 5, 'The recorder keeps its priority' );
    check( $visit( null, $page ) === [ $page, $page, $page ] && YSOrderAttribution::$seen === [], 'Without YS CART nothing is recorded' );

    // YS CART 出錯：參數照樣收回。
    YSOrderAttribution::$fails = true;
    try {
        $visit( 20, $page );
        check( false, 'The failure of YS CART is not hidden' );
    } catch ( RuntimeException $failure ) {
        check( $failure->getMessage() === 'capture failed' && $_GET === $page, 'The campaign is taken back when YS CART fails' );
    }

    echo "Order source checks passed.\n";
}
