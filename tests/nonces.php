<?php
/**
 * php tests/nonces.php
 *
 * 快取頁裡的 nonce：各種快取的壽命都依這次渲染實際產生的 nonce 計算（YSCacheIntegrations::sawNonce()）。以可調整的時鐘照 WordPress 的
 * 規則產生與驗證 nonce，檢查頁面在壽命的最後一刻送出時仍然有效。
 */

namespace YangSheep\Cache {
    function time(): int {
        return $GLOBALS['clock'];
    }
}

namespace {
    use YangSheep\Cache\YSCacheIntegrations as Integrations;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
    define( 'DAY_IN_SECONDS', 86400 );
    const SUBMIT = 'fluentform-submit-form';
    const TOKEN = 'fluentform_generate_token_nonce';

    $GLOBALS['filters'] = [];
    function add_filter( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
        $GLOBALS['filters'][ $hook ][ $priority ][] = [ $callback, $accepted ];
        ksort( $GLOBALS['filters'][ $hook ] );
        return true;
    }
    function remove_filter( string $hook, $callback, int $priority = 10 ): bool {
        foreach ( $GLOBALS['filters'][ $hook ][ $priority ] ?? [] as $index => $entry ) {
            if ( $entry[0] === $callback ) {
                unset( $GLOBALS['filters'][ $hook ][ $priority ][ $index ] );
                return true;
            }
        }
        return false;
    }
    function apply_filters( string $hook, $value, ...$args ) {
        foreach ( $GLOBALS['filters'][ $hook ] ?? [] as $group ) {
            foreach ( $group as [ $callback, $accepted ] ) {
                $value = $callback( ...array_slice( [ $value, ...$args ], 0, $accepted ) );
            }
        }
        return $value;
    }
    // WordPress 的 wp_nonce_tick()、wp_create_nonce() 與 wp_verify_nonce()（訪客、沒有 session 權杖），改用測試的時鐘。
    function wp_nonce_tick( $action = -1 ) {
        return ceil( $GLOBALS['clock'] / ( apply_filters( 'nonce_life', DAY_IN_SECONDS, $action ) / 2 ) );
    }
    function wp_create_nonce( $action = -1 ): string {
        return substr( hash_hmac( 'md5', wp_nonce_tick( $action ) . '|' . $action . '|0|', 'salt' ), -12, 10 );
    }
    function wp_verify_nonce( string $nonce, $action = -1 ) {
        $tick = wp_nonce_tick( $action );
        foreach ( [ 1 => $tick, 2 => $tick - 1 ] as $age => $candidate ) {
            if ( hash_equals( substr( hash_hmac( 'md5', $candidate . '|' . $action . '|0|', 'salt' ), -12, 10 ), $nonce ) ) {
                return $age;
            }
        }
        return false;
    }

    function expect_same( $expected, $actual, string $label ): void {
        if ( $expected !== $actual ) {
            fwrite( STDERR, $label . "\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) . "\n" );
            exit( 1 );
        }
    }

    require dirname( __DIR__ ) . '/src/YSCacheIntegrations.php';

    /** 一次新的請求：清掉記下的 nonce 與篩選器。$lives 是站方縮短的有效期：動作 => 秒數。 */
    function request( int $clock, array $lives = [] ): void {
        $GLOBALS['clock'] = $clock;
        $GLOBALS['filters'] = [];
        $seen = new ReflectionProperty( Integrations::class, 'nonces' );
        if ( PHP_VERSION_ID < 80100 ) {
            $seen->setAccessible( true );
        }
        $seen->setValue( null, [] );
        if ( $lives !== [] ) {
            add_filter( 'nonce_life', static fn ( $life, $action = -1 ) => $lives[ $action ] ?? $life, 10, 2 );
        }
        // 外掛主檔載入時掛上（ys-cache.php）。
        add_filter( 'nonce_life', [ Integrations::class, 'sawNonce' ], PHP_INT_MAX, 2 );
    }

    /** Fluent Forms 6.2.17 印出的表單（節錄）：wp_nonce_field( 'fluentform-submit-form', '_fluentform_3_fluentformnonce' )。 */
    function fluent_form( int $id = 3 ): string {
        return '<form data-form_id="' . $id . '" id="fluentform_' . $id . '" class="frm-fluent-form"><input type="hidden" name="_fluentform_' . $id
            . '_fluentformnonce" value="' . wp_create_nonce( SUBMIT ) . '"><select name="dropdown"><option>A</option></select></form>';
    }

    /** 提前快取的壽命（YSCacheEarly::ttl()）：安全邊際 300 秒。 */
    function early( int $ttl, ?string $html ): int {
        return Integrations::nonceTtl( $ttl, 300, $html );
    }

    $day = 1734652800; // 2024-12-20 00:00 UTC：預設有效期的半週期邊界。

    // 主檔在載入時就掛上觀察者，後台請求不掛。
    $bootstrap = (string) file_get_contents( dirname( __DIR__ ) . '/ys-cache.php' );
    expect_same( 1, preg_match( '~if \( ! is_admin\(\) \) \{[^}]*add_filter\( \'nonce_life\', \[ [^\]]*YSCacheIntegrations::class, \'sawNonce\' \], PHP_INT_MAX, 2 \);~', $bootstrap ), 'Watch nonces from the moment the plugin loads' );

    // 沒有表單、沒有縮短有效期：與先前相同，上限是一半減 300 秒。
    request( $day + 100 );
    wp_create_nonce( 'wp_rest' );
    expect_same( [ 28800, 42900 ], [ early( 28800, '<p>page</p>' ), early( 43200, '<p>page</p>' ) ], 'Keep the normal lifetime for pages with default nonces' );
    expect_same( 42900, early( 43200, null ), 'Keep the same cap when no page was rendered' );
    // 預載估算壽命時沒有頁面可看：這次請求（排程）自己用到的 nonce 不算。
    Integrations::sawNonce( 600, 'cron-task' );
    expect_same( [ 28800, 198 ], [ early( 28800, null ), early( 28800, '' ) ], 'Nonces of the current request count only for the page it rendered' );

    // issue #1：只縮短 Fluent Forms 這個動作的有效期。表單頁跟著縮短，同一個網站沒有表單的頁面不受影響。
    request( $day + 100, [ SUBMIT => 7200 ] );
    $html = fluent_form();
    expect_same( 3498, early( 28800, $html ), 'Cap a form page at the lifetime of its own nonce action: until the half period ends' );
    $GLOBALS['clock'] += 3000;
    request( $GLOBALS['clock'], [ SUBMIT => 7200 ] );
    $html = fluent_form();
    expect_same( 3300, early( 28800, $html ), 'Cap a form page at the lifetime of its own nonce action: half of it minus five minutes' );
    request( $day + 100, [ SUBMIT => 7200 ] );
    wp_create_nonce();
    expect_same( 28800, early( 28800, '<p>page</p>' ), 'Pages without the form keep the full lifetime' );
    request( $day + 100, [ SUBMIT => 600 ] );
    $html = fluent_form();
    expect_same( 198, early( 28800, $html ), 'A nonce with a ten-minute lifetime: until the half period ends' );
    request( $day + 298, [ SUBMIT => 600 ] );
    $html = fluent_form();
    expect_same( 0, early( 28800, $html ), 'Never store a page for the last two seconds of a period' );

    // 其他外掛自己的動作也一樣，不必逐一列出；數字動作（例如文章編號）、沒有動作名稱的照樣記。
    request( $day + 1000, [ 'some-plugin-action' => 3600, 42 => 4000 ] );
    wp_create_nonce( 'some-plugin-action' );
    expect_same( 1500, early( 28800, '' ), 'Cap a page at the lifetime of any nonce created while rendering' );
    request( $day + 1000, [ 42 => 3600 ] );
    wp_create_nonce( 42 );
    expect_same( 1500, early( 28800, '' ), 'Count numeric nonce actions' );

    foreach ( [ 4.5, true, null, [ 'x' ] ] as $odd ) {
        request( $day + 1000 );
        expect_same( 3600, Integrations::sawNonce( 3600, $odd ), 'The filter never changes the lifetime' );
        expect_same( 1500, early( 28800, '' ), 'Count nonce actions that are not text: ' . json_encode( $odd ) );
    }

    // 外掛只在產生 nonce 的前後才縮短有效期，寫入時篩選器已經拿掉。
    request( $day + 1000 );
    $short = static fn (): int => 3600;
    add_filter( 'nonce_life', $short );
    wp_create_nonce( 'short-lived' );
    remove_filter( 'nonce_life', $short );
    wp_create_nonce( 'short-lived' );
    expect_same( 1500, early( 28800, '' ), 'Remember the shortest lifetime seen when the nonce was created' );
    request( $day + 1000 );
    Integrations::sawNonce( 7200, 'short-lived' );
    Integrations::sawNonce( 3600, 'short-lived' );
    expect_same( 1500, early( 28800, '' ), 'Remember the shortest lifetime in any order' );
    // 同一個動作混用不同的有效期：各自的半週期分開算，取最早結束的。800 秒的在 +2400 結束，720 秒的在 +2520 結束。
    foreach ( [ [ 800, 720 ], [ 720, 800 ] ] as $lives ) {
        request( $day + 2390 );
        Integrations::sawNonce( $lives[0], 'mixed' );
        Integrations::sawNonce( $lives[1], 'mixed' );
        expect_same( 8, Integrations::renderedHtmlTtl( 28800 ), 'Use the period that ends first when one action has two lifetimes: ' . json_encode( $lives ) );
    }

    // 有效期無法判斷：不共用。
    foreach ( [ 0, -5, 'soon', INF, NAN, null ] as $life ) {
        request( $day + 100 );
        $odd = static fn () => $life;
        add_filter( 'nonce_life', $odd );
        apply_filters( 'nonce_life', DAY_IN_SECONDS, 'odd' );
        remove_filter( 'nonce_life', $odd );
        expect_same( [ 0, 0 ], [ early( 28800, '' ), Integrations::renderedHtmlTtl( 28800 ) ], 'Do not share a page whose nonce lifetime cannot be determined: ' . var_export( $life, true ) );
    }
    // 極長的有效期不會溢位。
    foreach ( [ PHP_INT_MAX, 1.0e300 ] as $life ) {
        request( $day + 100, [ 'long' => $life ] );
        wp_create_nonce( 'long' );
        expect_same( [ 28800, 28800 ], [ early( 28800, '' ), Integrations::renderedHtmlTtl( 28800 ) ], 'Very long nonce lifetimes do not limit the page' );
    }

    // 網站開啟 Fluent Forms 的 nonce 驗證：只存到這個半週期結束，最後一刻打開的頁面仍有至少一半的有效期，與即時產生的頁面相同。
    foreach ( [ 'fluentform/nonce_verify' => 'The current filter', 'fluentform_nonce_verify' => 'The deprecated filter' ] as $hook => $label ) {
        request( $day + 3600 );
        add_filter( $hook, static fn ( $verify, $id = 0 ) => $id === 3, 10, 2 );
        $html = fluent_form( 3 );
        expect_same( 43200 - 3600 - 2, early( 43200, $html ), $label . ' ends the copy with the current nonce period' );
        expect_same( 28800, early( 28800, $html ), $label . ' keeps a shorter configured lifetime' );
        request( $day + 3600 );
        add_filter( $hook, static fn ( $verify, $id = 0 ) => $id === 3, 10, 2 );
        $html = fluent_form( 4 );
        expect_same( 42900, early( 43200, $html ), $label . ' is asked for the form on the page' );
        expect_same( 43200 - 3600 - 2, early( 43200, $html . fluent_form( 3 ) ), $label . ' is asked for every form on the page' );
    }
    request( $day + 43200 - 600 );
    add_filter( 'fluentform/nonce_verify', static fn (): bool => true );
    $html = fluent_form();
    expect_same( 598, early( 28800, $html ), 'A copy made shortly before the period ends is short' );
    // 判斷時出錯：當成會驗證。
    request( $day + 43200 - 600 );
    add_filter( 'fluentform/nonce_verify', static function () { throw new RuntimeException( 'fixture' ); } );
    $html = fluent_form();
    expect_same( 598, early( 28800, $html ), 'Treat a failing verification filter as verified' );
    // 縮短有效期又開啟驗證（issue #1 的例子：600 秒）：照樣可以快取到半週期結束。
    request( $day + 100, [ SUBMIT => 600 ] );
    add_filter( 'fluentform/nonce_verify', static fn (): bool => true );
    $html = fluent_form();
    expect_same( 198, early( 28800, $html ), 'A verified form with a ten-minute nonce is cached until its period ends' );
    // 「權杖式防垃圾」：要權杖的 nonce 一定會驗證。
    request( $day + 43200 - 600 );
    wp_create_nonce( TOKEN );
    expect_same( 598, early( 28800, '<script>var fluentform_global_vars = {"token_nonce":"x"};</script>' ), 'The nonce for requesting an anti-spam token is always checked' );

    // 渲染途中跨過半週期：頁面裡的是前一個週期的 nonce。需要一半有效期的不共用，其他的仍留 300 秒邊際。
    request( $day + 43200 - 1, [ 'short' => 7200 ] );
    add_filter( 'fluentform/nonce_verify', static fn (): bool => true );
    $html = fluent_form();
    wp_create_nonce( 'short' );
    $GLOBALS['clock'] += 5;
    expect_same( [ 0, 0 ], [ early( 28800, $html ), Integrations::renderedHtmlTtl( 28800 ) ], 'Do not share a verified form rendered across the end of a nonce period' );
    request( $day + 43200 - 1, [ 'short' => 7200 ] );
    wp_create_nonce( 'short' );
    $GLOBALS['clock'] += 5;
    expect_same( 3296, early( 28800, '' ), 'A render that crossed the period leaves less time' );

    // 轉交伺服器、LiteSpeed 與 WordPress 內的快取：其他外掛的 nonce 只存到它的半週期結束。固定清單裡的動作由快取鍵與 externalHtmlTtl() 處理。
    request( $day + 100, [ 'short' => 3600 ] );
    wp_create_nonce( 'wp_rest' );
    wp_create_nonce();
    expect_same( 43200, Integrations::renderedHtmlTtl( 43200 ), 'The fixed actions do not shorten local copies twice' );
    expect_same( 43098, Integrations::externalHtmlTtl( 43200 ), 'The fixed actions limit delegated copies' );
    wp_create_nonce( 'short' );
    expect_same( [ 1698, 1698 ], [ Integrations::renderedHtmlTtl( 43200 ), Integrations::renderedHtmlTtl( 1698 ) ], 'Other nonces end delegated and local copies with their period' );
    expect_same( [ 900, 0 ], [ Integrations::renderedHtmlTtl( 900 ), Integrations::renderedHtmlTtl( 0 ) ], 'Never extend the lifetime' );
    expect_same( 0, early( 0, '' ), 'A lifetime of zero stays zero' );
    // 逐位訪客表單：表單每次都重新產生，它的 nonce 不在存下的外層 HTML 裡。
    request( $day + 100, [ SUBMIT => 600 ] );
    fluent_form();
    expect_same( [ 198, 28800 ], [ Integrations::renderedHtmlTtl( 28800 ), Integrations::renderedHtmlTtl( 28800, true ) ], 'A form that is rendered for each visitor does not limit the stored outer page' );

    // 每一種有效期、每一個產生時刻：在副本壽命的最後一刻打開頁面，nonce 仍有保證的剩餘時間。
    foreach ( [ 600, 900, 3600, 7200, 14400, 43200, 86400, 172800 ] as $life ) {
        foreach ( [ 1, 37, intdiv( $life, 4 ), intdiv( $life, 2 ) - 301, intdiv( $life, 2 ) - 3, intdiv( $life, 2 ), intdiv( $life, 2 ) + 1 ] as $offset ) {
            foreach ( [ false, true ] as $verified ) {
                $start = intdiv( $day, $life ) * $life + max( 1, $offset );
                request( $start, [ SUBMIT => $life ] );
                add_filter( 'fluentform/nonce_verify', static fn (): bool => $verified );
                $html = fluent_form();
                preg_match( '~value="([0-9a-f]{10})"~', $html, $value );
                $ttl = early( 43200, $html );
                // 有效期再短也存到半週期結束（最後兩秒產生的不寫入）；會驗證的表單不多存，其他的可以再長一些。
                $period = min( 42900, max( 0, (int) ceil( $start / ( $life / 2 ) ) * intdiv( $life, 2 ) - $start - 2 ) );
                expect_same( $verified ? $period : max( $period, $ttl ), $ttl, sprintf( 'Store the page until the period ends (lifetime %d, rendered at +%d)', $life, $offset ) );
                // 打開後再填 $wait 秒才送出：開啟驗證的表單是有效期的一半（即時產生的頁面保證的最低值），其他最多 300 秒。
                $wait = $verified ? intdiv( $life, 2 ) : min( 300, intdiv( $life, 2 ) );
                if ( $ttl > 0 ) {
                    $GLOBALS['clock'] = $start + $ttl - 1 + $wait;
                    expect_same( true, wp_verify_nonce( $value[1], SUBMIT ) !== false, sprintf( 'A page opened at the end of its lifetime can still be submitted %d seconds later (lifetime %d, rendered at +%d, %s)', $wait, $life, $offset, $verified ? 'verified' : 'default' ) );
                }
                // 沒有快取時也只保證一半：半週期結束前一刻產生的頁面。
                if ( $verified && $ttl > 0 ) {
                    $GLOBALS['clock'] = $start + $ttl + $life + 10;
                    expect_same( false, wp_verify_nonce( $value[1], SUBMIT ), 'The check itself still rejects expired nonces' );
                }
            }
        }
    }

    echo "Nonce lifetimes passed.\n";
}
