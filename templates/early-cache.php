<?php

use YangSheep\Cache\YSCacheEarlyOutput;
use YangSheep\Cache\YSCacheEarlyRequest;
use YangSheep\Cache\YSCacheEarlyStore;
use YangSheep\Cache\YSCacheUpkeep;

if ( ! defined( 'ABSPATH' ) ) {
    return null;
}

require_once dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
require_once dirname( __DIR__ ) . '/src/YSCacheEarlyRequest.php';
require_once dirname( __DIR__ ) . '/src/YSCacheEarlyOutput.php';

/**
 * WordPress 載入前執行的整頁快取讀取器（由 wp-content/advanced-cache.php 呼叫）。
 *
 * 任何公開網址只要符合 YSCacheEarlyRequest 的送出規則、且儲存區有對應裝置的有效項目，就直接送出並結束；
 * 否則加上診斷標頭 X-YS-Cache-Early 後交回 WordPress。
 */
return static function ( $config = null ): void {
    // 0.1 版的 drop-in 以 (目錄, 主機, ...) 呼叫；外掛更新後到重新同步前一律交回 WordPress。
    if ( ! is_array( $config ) || ! isset( $config['host'], $config['directory'] ) ) {
        return;
    }
    if ( PHP_SAPI === 'cli' || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
        return;
    }
    // Redis 滿了、拒絕寫入，而 WordPress 的選項正好不在 Redis 裡時，每個請求都在載入外掛之前就結束，網站不會自己好：這時載入清理用的類別，
    // 請求結束時清理（YSCacheUpkeep::refused()）。外掛載入之後由它自己處理。不載入 ys-cache.php：WordPress 這時還沒有它需要的函式。
    if ( function_exists( 'add_action' ) ) {
        add_action( 'redis_object_cache_error', static function ( $failure = null ): void {
            if ( class_exists( YSCacheUpkeep::class, false ) || ! $failure instanceof \Throwable || strpos( $failure->getMessage(), 'OOM ' ) !== 0 ) {
                return;
            }
            require_once dirname( __DIR__ ) . '/src/autoload.php';
            YSCacheUpkeep::register();
            YSCacheUpkeep::refused( $failure );
        } );
    }
    if ( ( defined( 'DOING_CRON' ) && DOING_CRON ) || headers_sent() ) {
        return;
    }
    // 交給 WordPress 渲染、可能寫入共用快取的請求：之後開啟的 PHP session 不送 session.cache_limiter 的禁止快取標頭，
    // 寫入端看到的 Cache-Control、Expires、Pragma 就一定是外掛自己送的（不論與 session_start() 的先後）。
    // 觸發渲染的訪客照樣收到 YS CACHE 自己的 private 標頭。
    $quietSession = static function (): void {
        if ( function_exists( 'session_status' ) && session_status() === PHP_SESSION_NONE && ! headers_sent() ) {
            session_cache_limiter( '' );
        }
    };
    // 記下交給 WordPress 的訪客網址（YS_CACHE_REQUEST_URI）：外掛可能在 plugins_loaded 改寫 REQUEST_URI（例如 TranslatePress SEO Pack
    // 把翻譯後的 slug 換回原文），寫入端、預載簽章與清除群組都以訪客的網址為準，才會與讀取器對應同一份快取。
    $remember = static function (): void {
        if ( ! defined( 'YS_CACHE_REQUEST_URI' ) ) {
            define( 'YS_CACHE_REQUEST_URI', (string) ( $_SERVER['REQUEST_URI'] ?? '' ) );
        }
    };
    if ( array_key_exists( YSCacheEarlyRequest::PRELOAD_HEADER, $_SERVER ) ) {
        $quietSession();
        $remember();
        YSCacheEarlyOutput::open();
        return;
    }
    if ( ( defined( 'WP_ADMIN' ) && WP_ADMIN ) || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ||
        ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ||
        ( defined( 'WP_INSTALLING' ) && WP_INSTALLING ) || ( defined( 'SHORTINIT' ) && SHORTINIT ) ||
        ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) ) {
        return;
    }
    $status = http_response_code();
    if ( ! empty( $_SESSION ) || ( $status !== false && $status !== 200 ) ||
        ( function_exists( 'session_status' ) && session_status() === PHP_SESSION_ACTIVE ) ||
        array_diff( headers_list(), [ 'X-Powered-By: PHP/' . PHP_VERSION ] ) ) {
        return;
    }

    // WooCommerce 迷你購物車片段（cart-fragments.js 在每個分頁的第一頁 POST ?wc-ajax=get_refreshed_fragments）：購物車是空的訪客
    // 拿到的回應人人相同，比照 WP Rocket 由快取送出，而且在 WordPress 載入前（WP Rocket 要等到 init）。未命中時交給 WooCommerce，
    // 寫入端（YSCache::captureFragments()）存下這次的回應。
    $fragments = YSCacheEarlyRequest::fragmentsRequest( $_SERVER, $_COOKIE, $config );
    if ( $fragments !== null ) {
        $remember();
        $entry = is_array( $fragments )
            ? YSCacheEarlyStore::read( (string) ( $config['directory'] ?? '' ), (string) $config['host'], $fragments['path'], $fragments['variant'], $fragments['query'] )
            : null;
        $policy = (string) ( $config['policy_file'] ?? '' );
        if ( $entry === null || $entry['policy'] !== ( $policy !== '' && is_file( $policy ) ? (string) @hash_file( 'sha256', $policy ) : '' ) ) {
            header( 'X-YS-Cache-Early: ' . ( is_string( $fragments ) ? $fragments : 'miss' ) );
            return;
        }
        $body = @gzdecode( $entry['body'] );
        if ( ! is_string( $body ) || $body === '' ) {
            header( 'X-YS-Cache-Early: miss' );
            return;
        }
        foreach ( $entry['headers'] as $header ) {
            header( $header, false );
        }
        // 與 WooCommerce 的 wc-ajax 回應相同，瀏覽器與 CDN 都不存。
        header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private', true );
        header( 'X-Accel-Expires: 0', true );
        header( 'X-Robots-Tag: noindex', true );
        header( 'X-YS-Cache: HIT', true );
        header( 'X-YS-Cache-Engine: early', true );
        if ( ! YSCacheEarlyOutput::compressionLocked() ) {
            header( 'Content-Length: ' . strlen( $body ), true );
        }
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }
    if ( $_POST ) {
        return;
    }

    $request = YSCacheEarlyRequest::evaluate( $_SERVER, $_COOKIE, $config );
    if ( ! is_array( $request ) ) {
        $remember();
        header( 'X-YS-Cache-Early: ' . $request );
        return;
    }
    // 交給 WordPress 渲染（未命中、安全政策改變、無法解壓）：這次渲染可能寫入共用快取時，先拿掉追蹤參數，渲染的就是乾淨網址，
    // 寫入共用快取的頁面不會印出這位訪客的追蹤值（命中時本來就不執行 PHP）。瀏覽器網址列仍保留參數，前端追蹤照常讀取。
    // 拿掉的段落記在 YS_CACHE_STRIPPED_QUERY：轉址時補回，寫入前也確認頁面沒有從其他來源印出這些值。
    // 查詢字串的空段落（/foo/?、?&&）一起拿掉，存進去的頁面不會印出這些多餘的符號。
    // 不會寫入的請求（排除路徑、公開表單路徑、帶寫入端不接受的 cookie、另外快取的參數是編碼過的別名寫法）原樣交給 WordPress。
    // 購物車有商品的 YS CART 訪客（carts）也是：為他們產生的頁面一律不存，所以不整理網址，也不開輸出緩衝。
    $handoff = static function ( string $reason ) use ( $quietSession, $remember, $request, $config ): void {
        if ( ! empty( $request['carts'] ) ) {
            $remember();
            header( 'X-YS-Cache-Early: ' . $reason );
            return;
        }
        $quietSession();
        $stripped = ( ! empty( $request['strip'] ) || ! empty( $request['tidy'] ) ) && empty( $request['alias'] )
            && YSCacheEarlyRequest::strippable( $_SERVER, $_COOKIE, $config, (string) $request['path'] )
            ? YSCacheEarlyRequest::stripQuery( $_SERVER, $_GET, $_REQUEST, (array) ( $request['strip'] ?? [] ) ) : '';
        $remember();
        $restore = $stripped !== '' && ! defined( 'YS_CACHE_STRIPPED_QUERY' );
        if ( $restore ) {
            define( 'YS_CACHE_STRIPPED_QUERY', $stripped );
        }
        header( 'X-YS-Cache-Early: ' . $reason );
        // 比所有外掛更早開啟輸出緩衝：寫入端存下的是其他外掛都處理完、訪客實際收到的頁面。
        if ( YSCacheEarlyRequest::storablePage( $_SERVER, $config, (string) $request['path'] ) ) {
            YSCacheEarlyOutput::open();
            if ( ! empty( $config['share_devices'] ) && function_exists( 'add_filter' ) ) {
                YSCacheEarlyRequest::shareDevice( (string) $request['path'] );
            }
        }
        // 補回轉址追蹤參數的那一層開在它裡面：YSCacheEarlyOutput::open() 要看得到 php.ini 的 output_buffering 開的那一層。
        if ( $restore ) {
            YSCacheEarlyRequest::restoreRedirects( $stripped, (string) $config['host'] );
        }
    };
    $copy = [ (string) ( $config['directory'] ?? '' ), (string) $config['host'], (string) $request['path'], (string) $request['variant'], (string) ( $request['query'] ?? '' ) ];
    $entry = YSCacheEarlyStore::read( ...[ ...$copy, true ] );
    // 剛失效的頁面只讓一個請求重做，其他人先看舊頁（X-YS-Cache: STALE）。渲染不會存下來的請求不佔用重做的資格。
    // empty()：更新外掛的那幾秒，OPcache 裡可能還是舊版的儲存區類別，它的副本沒有 old。
    if ( ! empty( $entry['old'] ) ) {
        $entry = YSCacheEarlyStore::whileRebuilding( ...[ ...$copy, $entry, empty( $request['alias'] ) && ! YSCacheEarlyRequest::dataRequest( $_SERVER ) &&
            YSCacheEarlyRequest::storablePage( $_SERVER, $config, (string) $request['path'] ) && YSCacheEarlyRequest::strippable( $_SERVER, $_COOKIE, $config, (string) $request['path'] ) ] );
    }
    if ( $entry === null ) {
        // 網址只差結尾斜線（/product/soap 而不是 /product/soap/）：WordPress 會載入全部外掛，只為了回一個 301。那一頁就在快取裡、寫入時
        // WordPress 也說會這樣轉的話，在這裡回同樣的 301。路徑與查詢字串照訪客送來的寫法，主機用設定的。
        // is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的儲存區類別。
        if ( $copy[4] === '' && ! YSCacheEarlyRequest::dataRequest( $_SERVER ) && is_callable( [ YSCacheEarlyStore::class, 'otherSlash' ] )
            && ( $other = YSCacheEarlyStore::otherSlash( ...array_slice( $copy, 0, 4 ) ) ) !== null ) {
            $parts = explode( '?', (string) ( $_SERVER['REQUEST_URI'] ?? '' ), 2 );
            header( 'Cache-Control: private, no-cache', true );
            header( 'X-Accel-Expires: 0', true );
            header( 'X-YS-Cache: HIT', true );
            header( 'X-YS-Cache-Engine: early', true );
            header( 'Location: https://' . $config['host'] . ( str_ends_with( $other, '/' ) ? $parts[0] . '/' : rtrim( $parts[0], '/' ) )
                . ( ( $parts[1] ?? '' ) === '' ? '' : '?' . $parts[1] ), true, 301 );
            exit;
        }
        $handoff( 'miss' );
        return;
    }
    // 購物車有商品的 YS CART 訪客（帶著有效的記號）：只送 YS CART 說可以給他們看的副本，件數由頁首的腳本印。其他副本交給 WordPress。
    if ( ! empty( $request['carts'] ) && empty( $entry['carts'] ) ) {
        $handoff( 'cart' );
        return;
    }
    // 依請求的類型協商的頁面（Vary: Accept 或 Content-Type，例如 ActivityPub 的作者頁與文章）：JSON、XML 請求由外掛回它自己的格式，
    // 原樣交給 WordPress。寫入端不存這種請求的回應，所以不整理網址，也不開輸出緩衝。
    if ( ! empty( $entry['negotiated'] ) && YSCacheEarlyRequest::dataRequest( $_SERVER ) ) {
        $remember();
        header( 'X-YS-Cache-Early: header' );
        return;
    }
    // 重播的安全標頭必須來自目前的主機安全政策：每份項目記錄寫入時的政策檔雜湊，政策改變後舊項目交回 WordPress 重新產生，
    // 新渲染的頁面帶著新的標頭與雜湊，立刻可以送出，不必等下次同步設定。
    $policy = (string) ( $config['policy_file'] ?? '' );
    $digest = $policy !== '' && is_file( $policy ) ? (string) @hash_file( 'sha256', $policy ) : '';
    if ( $digest !== $entry['policy'] ) {
        $handoff( 'policy' );
        return;
    }
    // Polylang 依訪客的偏好決定這一頁的語言，副本是預設語言：偏好其他語言的訪客交給 WordPress，由 Polylang 決定。
    if ( ! empty( $entry['language'] ) && ! YSCacheEarlyRequest::prefersLanguage( $_SERVER, $_COOKIE, $entry['language'] ) ) {
        $handoff( 'language' );
        return;
    }

    $body = $entry['body'];
    $gzip = false;
    $locked = YSCacheEarlyOutput::compressionLocked();
    if ( $entry['encoding'] === 'gzip' ) {
        // 主機讓 PHP 自己壓縮頁面（zlib.output_compression 或 output_handler=ob_gzhandler）時也一樣：底下送出 Content-Length 之後，
        // PHP 就關掉自己的壓縮，不會重複壓縮。主機鎖住設定而關不掉時，送出沒有壓縮的內容，由 PHP 壓縮。
        $gzip = ! $locked && YSCacheEarlyRequest::acceptsGzip( (string) ( $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '' ) );
        if ( ! $gzip ) {
            $body = @gzdecode( $body );
            if ( ! is_string( $body ) || $body === '' ) {
                $handoff( 'miss' );
                return;
            }
        }
    }

    $etag = '"' . $entry['etag'] . '"';
    $hasVary = false;
    foreach ( $entry['headers'] as $header ) {
        header( $header, false );
        $hasVary = $hasVary || stripos( $header, 'Vary:' ) === 0;
    }
    if ( ! $hasVary ) {
        header( 'Vary: Accept-Encoding', false );
    }
    // 公開 HTML 只要求每次重新驗證，不送 no-store，瀏覽器的上一頁快取（bfcache）才能運作。
    header( 'Cache-Control: private, no-cache', true );
    header( 'X-Accel-Expires: 0', true );
    header( 'X-YS-Cache: ' . ( empty( $entry['old'] ) ? 'HIT' : 'STALE' ), true );
    header( 'X-YS-Cache-Engine: early', true );
    header( 'ETag: ' . $etag, true );
    header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $entry['created'] ) . ' GMT', true );

    $match = (string) ( $_SERVER['HTTP_IF_NONE_MATCH'] ?? '' );
    $since = (string) ( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '' );
    $notModified = $match !== ''
        ? in_array( $etag, array_map( static fn ( string $tag ): string => preg_replace( '~\AW/~', '', trim( $tag ) ), explode( ',', $match ) ), true ) || trim( $match ) === '*'
        : ( $since !== '' && ( $time = strtotime( $since ) ) !== false && $time >= $entry['created'] );
    if ( $notModified ) {
        http_response_code( 304 );
        exit;
    }
    if ( $gzip ) {
        header( 'Content-Encoding: gzip', true );
    }
    if ( ! $locked ) {
        header( 'Content-Length: ' . strlen( $body ), true );
    }
    if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) === 'GET' ) {
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }
    exit;
};
