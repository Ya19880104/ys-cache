<?php

use YangSheep\Cache\YSCacheEarlyGuard;
use YangSheep\Cache\YSCacheEarlyOutput;
use YangSheep\Cache\YSCacheEarlyRequest;
use YangSheep\Cache\YSCacheEarlyStore;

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
    // DoS 防護（YSCacheEarlyGuard，設計 3.2 節）：請求交給 WordPress 之前在每個出口呼叫，只記錄，不送標頭、不改變任何行為；命中快取的
    // 請求不呼叫。防護資料夾是快取儲存區旁的「<儲存區名稱>-guard」，裡面沒有 config.json 就是沒有開啟：只花一次 is_file()，不載入防護檔。
    $guard = static function ( string $exit, $detail = null ) use ( $config ): void {
        $early = (string) $config['directory'];
        if ( $early === '' || ( defined( 'YS_CACHE_GUARD' ) && ! YS_CACHE_GUARD ) ) {
            return;
        }
        try {
            $folder = dirname( $early, 2 ) . '/' . basename( dirname( $early ) ) . '-guard';
            if ( @is_file( $folder . '/config.json' ) ) {
                require_once dirname( __DIR__ ) . '/src/YSCacheEarlyGuard.php';
                YSCacheEarlyGuard::admit( $folder, $exit, $detail, $config );
            }
        } catch ( \Throwable $failure ) {
            // 防護的任何錯誤都不影響請求：照原本的流程交給 WordPress。admit() 自己的錯誤記在 guard-error.json。
            unset( $failure );
        }
    };
    // wp-cron.php 先回應（fastcgi_finish_request()）才載入 WordPress：這裡 headers_sent() 已經是真，所以先判斷排程。
    if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
        $guard( 'cron' );
        return;
    }
    if ( headers_sent() ) {
        $guard( 'sent' );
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
        $guard( 'preload' );
        $quietSession();
        $remember();
        YSCacheEarlyOutput::open();
        return;
    }
    if ( ( defined( 'WP_ADMIN' ) && WP_ADMIN ) || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ||
        ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ||
        ( defined( 'WP_INSTALLING' ) && WP_INSTALLING ) || ( defined( 'SHORTINIT' ) && SHORTINIT ) ||
        ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) ) {
        $guard( 'entry' );
        return;
    }
    $status = http_response_code();
    if ( ! empty( $_SESSION ) || ( $status !== false && $status !== 200 ) ||
        ( function_exists( 'session_status' ) && session_status() === PHP_SESSION_ACTIVE ) ||
        array_diff( headers_list(), [ 'X-Powered-By: PHP/' . PHP_VERSION ] ) ) {
        $guard( 'env' );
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
            $reason = is_string( $fragments ) ? $fragments : 'miss';
            $guard( 'fragments', $reason );
            header( 'X-YS-Cache-Early: ' . $reason );
            return;
        }
        $body = @gzdecode( $entry['body'] );
        if ( ! is_string( $body ) || $body === '' ) {
            $guard( 'fragments', 'miss' );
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
        $guard( 'post' );
        return;
    }

    $request = YSCacheEarlyRequest::evaluate( $_SERVER, $_COOKIE, $config );
    if ( ! is_array( $request ) ) {
        $guard( $request );
        $remember();
        header( 'X-YS-Cache-Early: ' . $request );
        return;
    }
    // 交給 WordPress 渲染（未命中、安全政策改變、無法解壓）：這次渲染可能寫入共用快取時，先拿掉追蹤參數，渲染的就是乾淨網址，
    // 寫入共用快取的頁面不會印出這位訪客的追蹤值（命中時本來就不執行 PHP）。瀏覽器網址列仍保留參數，前端追蹤照常讀取。
    // 拿掉的段落記在 YS_CACHE_STRIPPED_QUERY：轉址時補回，寫入前也確認頁面沒有從其他來源印出這些值。
    // 查詢字串的空段落（/foo/?、?&&）一起拿掉，存進去的頁面不會印出這些多餘的符號。
    // 不會寫入的請求（排除路徑、公開表單路徑、帶寫入端不接受的 cookie、另外快取的參數是編碼過的別名寫法）原樣交給 WordPress。
    $handoff = static function ( string $reason ) use ( $guard, $quietSession, $remember, $request, $config ): void {
        $guard( $reason );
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
        }
        // 補回轉址追蹤參數的那一層開在它裡面：YSCacheEarlyOutput::open() 要看得到 php.ini 的 output_buffering 開的那一層。
        if ( $restore ) {
            YSCacheEarlyRequest::restoreRedirects( $stripped, (string) $config['host'] );
        }
    };
    $entry = YSCacheEarlyStore::read( (string) ( $config['directory'] ?? '' ), (string) $config['host'], $request['path'], $request['variant'], (string) ( $request['query'] ?? '' ) );
    if ( $entry === null ) {
        $handoff( 'miss' );
        return;
    }
    // 依請求的類型協商的頁面（Vary: Accept 或 Content-Type，例如 ActivityPub 的作者頁與文章）：JSON、XML 請求由外掛回它自己的格式，
    // 原樣交給 WordPress。寫入端不存這種請求的回應，所以不整理網址，也不開輸出緩衝。
    if ( ! empty( $entry['negotiated'] ) && YSCacheEarlyRequest::dataRequest( $_SERVER ) ) {
        $guard( 'negotiated' );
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
    header( 'X-YS-Cache: HIT', true );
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
