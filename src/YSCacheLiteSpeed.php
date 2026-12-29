<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

final class YSCacheLiteSpeed {
    private const PLUGIN = 'litespeed-cache/litespeed-cache.php';
    private const MIN_VERSION = '7.9.2';
    private const HEADER = 'X-LiteSpeed-Purge: public,';

    public static function status(): array {
        // Only server-provided variables identify the web server.
        $software = (string) ( $_SERVER['SERVER_SOFTWARE'] ?? '' );
        $edition = (string) ( $_SERVER['LSWS_EDITION'] ?? '' );
        if ( strcasecmp( $software, 'LiteSpeed' ) !== 0 && stripos( $software, 'OpenLiteSpeed' ) !== 0 &&
            stripos( $edition, 'OpenLiteSpeed' ) !== 0 ) {
            return [ 'available' => false, 'message' => __( 'LiteSpeed Cache requires a LiteSpeed or OpenLiteSpeed server.', 'ys-cache' ) ];
        }
        if ( ! defined( 'LSCWP_V' ) || ! in_array( self::PLUGIN, (array) get_option( 'active_plugins', [] ), true ) ) {
            return [ 'available' => false, 'message' => __( 'Activate the LiteSpeed Cache plugin on this site.', 'ys-cache' ) ];
        }
        if ( is_multisite() ) {
            return [ 'available' => false, 'message' => __( 'LiteSpeed integration is unavailable on WordPress multisite.', 'ys-cache' ) ];
        }
        if ( ! is_string( LSCWP_V ) || version_compare( LSCWP_V, self::MIN_VERSION, '<' ) ||
            ! is_callable( [ '\LiteSpeed\Core', 'kick_purge_queue' ] ) ||
            ! is_callable( [ '\LiteSpeed\Purge', 'name' ] ) ||
            ! is_callable( [ '\LiteSpeed\Tag', 'get_uri_tag' ] ) ||
            ! is_callable( [ '\LiteSpeed\Root', 'cls' ] ) ||
            ! is_callable( [ '\LiteSpeed\Control', 'set_nocache_hard' ] ) ||
            ! defined( 'LiteSpeed\Purge::DB_QUEUE' ) ||
            ! defined( 'LiteSpeed\Base::O_GUEST' ) || ! defined( 'LiteSpeed\Base::O_CACHE_FORCE_URI' ) ||
            ! defined( 'LiteSpeed\Base::O_CACHE_FORCE_PUB_URI' ) ||
            ! defined( 'LSWCP_TAG_PREFIX' ) || ! is_string( LSWCP_TAG_PREFIX ) || ! preg_match( '/\A[a-zA-Z0-9_-]{1,32}\z/D', LSWCP_TAG_PREFIX ) ||
            false === has_action( 'litespeed_purge', 'LiteSpeed\Purge::add' ) ||
            false === has_action( 'litespeed_purge_url' ) ) {
            return [ 'available' => false, 'message' => __( 'LiteSpeed Cache 7.9.2 or newer with its native purge hooks is required.', 'ys-cache' ) ];
        }

        if ( empty( $_SERVER['X-LSCACHE'] ) || ! defined( 'LITESPEED_ON' ) || ! LITESPEED_ON ||
            ( defined( 'LITESPEED_DISABLE_ALL' ) && LITESPEED_DISABLE_ALL ) ||
            ( defined( 'LSWCP_EMPTYCACHE' ) && LSWCP_EMPTYCACHE ) || defined( 'LITESPEED_CLI' ) ) {
            return [ 'available' => false, 'message' => __( 'The LiteSpeed server cache was not verified on this request.', 'ys-cache' ) ];
        }

        if ( ! self::safeNativeOptions() ) {
            return [ 'available' => false, 'message' => __( 'Disable LiteSpeed Guest Mode and forced cache rules before enabling the integration.', 'ys-cache' ) ];
        }

        return [ 'available' => true, 'message' => __( 'LiteSpeed server cache and native purge support were detected.', 'ys-cache' ) ];
    }

    public static function noCache(): void {
        if ( ! defined( 'LSCWP_V' ) ) {
            return;
        }
        if ( is_callable( [ '\LiteSpeed\Control', 'set_nocache_hard' ] ) ) {
            \LiteSpeed\Control::set_nocache_hard( 'YS CACHE dynamic response' );
        } elseif ( false !== has_action( 'litespeed_control_set_nocache' ) ) {
            do_action( 'litespeed_control_set_nocache', 'YS CACHE dynamic response' );
        }
    }

    private static function safeNativeOptions(): bool {
        try {
            $control = \LiteSpeed\Root::cls( 'Control' );
            if ( ! is_callable( [ $control, 'conf' ] ) ) {
                return false;
            }
            foreach ( [ \LiteSpeed\Base::O_GUEST, \LiteSpeed\Base::O_CACHE_FORCE_URI, \LiteSpeed\Base::O_CACHE_FORCE_PUB_URI ] as $option ) {
                if ( ! in_array( $control->conf( $option ), [ false, 0, '0', '', [] ], true ) ) {
                    return false;
                }
            }
            return true;
        } catch ( \Throwable $error ) {
            return false;
        }
    }

    public static function purge( array $urls = [] ): array {
        $state = self::status();
        if ( ! $state['available'] ) {
            return self::result( 'error', $state['message'] );
        }

        $endpoint = admin_url( 'admin-ajax.php' );
        $site = wp_parse_url( home_url( '/' ) );
        if ( ! self::sameSite( $site, wp_parse_url( $endpoint ) ) ) {
            return self::result( 'error', __( 'LiteSpeed purge requires a same-origin WordPress admin loopback.', 'ys-cache' ) );
        }
        $tags = self::requestedTags( $urls, self::pageSite( $site ) );
        if ( $tags === [] ) {
            return self::result( 'error', __( 'Use a valid same-site page URL to clear LiteSpeed Cache.', 'ys-cache' ) );
        }

        $option = \LiteSpeed\Purge::name( \LiteSpeed\Purge::DB_QUEUE );
        // An existing queue may belong to a different request. Leave it to LiteSpeed.
        if ( self::readQueue( $option ) !== '-1' ) {
            return self::pending();
        }

        $delayPurge = static fn (): bool => true;
        add_filter( 'litespeed_delay_purge', $delayPurge, PHP_INT_MAX );
        try {
            if ( $urls === [] ) {
                do_action( 'litespeed_purge', '*' );
            } else {
                foreach ( array_keys( $tags ) as $url ) {
                    do_action( 'litespeed_purge_url', $url );
                }
            }
        } catch ( \Throwable $error ) {
            return self::pending();
        } finally {
            remove_filter( 'litespeed_delay_purge', $delayPurge, PHP_INT_MAX );
        }

        $queued = self::readQueue( $option );
        if ( ! self::containsPublicTags( $queued, $tags ) ) {
            return self::pending();
        }

        // The vendor treats any HTTP response below 500 as successful. Check that
        // WordPress actually answered the expected, unauthenticated admin-ajax request.
        $requestSeen = false;
        $wordpressResponse = false;
        $http = 0;
        $requestFilter = static function ( $args, $url = '' ) use ( $endpoint, $option, $queued, &$requestSeen ) {
            if ( is_array( $args ) && $url === $endpoint ) {
                $requestSeen = self::readQueue( $option ) === $queued;
                $args['redirection'] = 0;
                $args['timeout'] = 3;
                $args['blocking'] = true;
                $args['limit_response_size'] = 128;
                $args['headers'] = array_merge( (array) ( $args['headers'] ?? [] ), [ 'Cache-Control' => 'no-cache, no-store' ] );
            }
            return $args;
        };
        $responseFilter = static function ( $response, $args = [], $url = '' ) use ( $endpoint, &$wordpressResponse, &$http ) {
            if ( is_array( $response ) && $url === $endpoint ) {
                $http = (int) wp_remote_retrieve_response_code( $response );
                // 沒有 action 的 admin-ajax.php 送出 X-Robots-Tag: noindex 後以 wp_die( '0', 400 ) 結束。WordPress 的 HTTP 函式庫
                // （Requests 的 empty() 判斷）把剛好是「0」的本體丟成空字串，所以空本體要再看 admin-ajax 的標頭。
                $body = wp_remote_retrieve_body( $response );
                $robots = wp_remote_retrieve_header( $response, 'x-robots-tag' );
                $robots = is_array( $robots ) ? implode( ',', $robots ) : (string) $robots;
                $wordpressResponse = $http === 400 && ( $body === '0' || ( $body === '' && stripos( $robots, 'noindex' ) !== false ) );
            }
            return $response;
        };
        add_filter( 'http_request_args', $requestFilter, PHP_INT_MAX, 2 );
        add_filter( 'http_response', $responseFilter, PHP_INT_MAX, 3 );
        try {
            $kicked = \LiteSpeed\Core::kick_purge_queue();
        } catch ( \Throwable $error ) {
            return self::pending( $http );
        } finally {
            remove_filter( 'http_response', $responseFilter, PHP_INT_MAX );
            remove_filter( 'http_request_args', $requestFilter, PHP_INT_MAX );
        }

        if ( ! $kicked || ! $requestSeen || ! $wordpressResponse || self::readQueue( $option ) !== '-1' ) {
            return self::pending( $http );
        }

        $message = __( 'LiteSpeed origin purge dispatch confirmed.', 'ys-cache' );
        $leftOut = count( array_filter( $urls, static fn ( $url ): bool => ! is_string( $url ) || ! isset( $tags[ $url ] ) ) );
        if ( $leftOut > 0 ) {
            /* translators: 1: number of addresses, 2: name of the web server, such as Nginx. */
            $note = sprintf( _n( '%1$d address that %2$s cannot clear was left out.', '%1$d addresses that %2$s cannot clear were left out.', $leftOut, 'ys-cache' ), $leftOut, 'LiteSpeed' );
            /* translators: 1: the provider's purge result, 2: a note about paths that were left out. */
            $message = sprintf( _x( '%1$s %2$s', 'purge result followed by a note', 'ys-cache' ), $message, $note );
        }
        return self::result( 'ok', $message, $http );
    }

    public static function limitTtl( int $remaining ): bool {
        if ( $remaining < 1 || ! is_callable( [ '\LiteSpeed\Root', 'cls' ] ) ||
            ! is_callable( [ '\LiteSpeed\Control', 'set_custom_ttl' ] ) ) {
            return false;
        }
        $control = \LiteSpeed\Root::cls( 'Control' );
        if ( ! is_callable( [ $control, 'get_ttl' ] ) ) {
            return false;
        }
        $ttl = (int) $control->get_ttl();
        if ( $ttl < 1 ) {
            return false;
        }
        if ( $ttl > $remaining ) {
            \LiteSpeed\Control::set_custom_ttl( $remaining, 'YS CACHE HTML lifetime' );
        }
        return true;
    }

    /**
     * 要清除的標籤：網址 => 標籤，清整站時是整站的前綴。一次清一批：清不了的網址（標籤以逗號分隔，路徑不能有逗號）不在結果裡，不連累同一批
     * 的其他頁面。背景佇列不重試這種錯誤，整批會就此消失。
     */
    private static function requestedTags( array $urls, array $site ): array {
        $prefix = LSWCP_TAG_PREFIX . '_';
        if ( $urls === [] ) {
            return [ $prefix ];
        }

        $base = rtrim( $site['path'] ?? '/', '/' );
        $tags = [];
        foreach ( $urls as $url ) {
            if ( ! is_string( $url ) || strlen( $url ) > 2048 || preg_match( '~[\x00-\x20\x7f]~', $url ) ) {
                continue;
            }
            $parts = wp_parse_url( $url );
            if ( ! self::samePageSite( $site, $parts ) ) {
                continue;
            }
            $path = $parts['path'] ?? '/';
            if ( ( $path !== $base && ! str_starts_with( $path, $base . '/' ) ) ||
                preg_match( '~[\x00-\x20\x7f,;\\\\]|(?:^|/)\.{1,2}(?:/|$)~', rawurldecode( $path ) ) ) {
                continue;
            }
            $tag = \LiteSpeed\Tag::get_uri_tag( $path );
            if ( is_string( $tag ) && $tag !== '' ) {
                $tags[ $url ] = $prefix . $tag;
            }
        }
        return $tags;
    }

    /**
     * 頁面網址比對用的網站本身位址：home 選項（get_option()，不經 home_url 篩選器）。語言網域的請求或它觸發的 WP-Cron 裡
     * home_url() 是語言網域（TranslatePress Multiple Domains），網站本身的頁面網址不能因此被當成外站。admin-ajax 迴路的
     * 同源檢查仍用這次請求的位址（迴路送到這次請求的主機）。
     */
    private static function pageSite( $request ) {
        $home = function_exists( 'get_option' ) ? (string) get_option( 'home', '' ) : '';
        $stored = $home !== '' ? wp_parse_url( rtrim( $home, '/' ) . '/' ) : null;
        return is_array( $stored ) && isset( $stored['host'], $stored['scheme'] ) ? $stored : $request;
    }

    /**
     * 頁面網址屬於網站本身：主機相同，而且協定與連接埠與網站位址相同，或是預設連接埠的 http／https
     * （網站位址是 http、由代理提供 https 時，網頁記下 https 網址、命令列記下 http 網址；LiteSpeed 的標籤只由路徑算出）。
     */
    private static function samePageSite( $site, $target ): bool {
        if ( self::sameSite( $site, $target ) ) {
            return true;
        }
        if ( ! is_array( $site ) || ! is_array( $target ) || ! isset( $site['host'], $target['host'], $target['scheme'] ) ||
            isset( $target['user'] ) || isset( $target['pass'] ) || isset( $target['query'] ) || isset( $target['fragment'] ) ||
            0 !== strcasecmp( $target['host'], $site['host'] ) ) {
            return false;
        }
        $scheme = strtolower( $target['scheme'] );
        return ( $scheme === 'https' && ( $target['port'] ?? 443 ) === 443 ) || ( $scheme === 'http' && ( $target['port'] ?? 80 ) === 80 );
    }

    private static function sameSite( $site, $target ): bool {
        if ( ! is_array( $site ) || ! is_array( $target ) || ! isset( $site['host'], $site['scheme'], $target['host'], $target['scheme'] ) ||
            isset( $target['user'] ) || isset( $target['pass'] ) ||
            isset( $target['query'] ) || isset( $target['fragment'] ) ||
            ! in_array( $site['scheme'], [ 'http', 'https' ], true ) || $target['scheme'] !== $site['scheme'] ||
            0 !== strcasecmp( $target['host'], $site['host'] ) ) {
            return false;
        }
        $default = $site['scheme'] === 'https' ? 443 : 80;
        return ( $target['port'] ?? $default ) === ( $site['port'] ?? $default );
    }

    private static function readQueue( string $option ): ?string {
        global $wpdb;
        // A different HTTP request clears the queue. WordPress's object cache in
        // the caller may still have the value it wrote before the loopback.
        $value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
        return is_string( $value ) ? $value : null;
    }

    private static function containsPublicTags( ?string $queue, array $tags ): bool {
        if ( $queue === null || ! str_starts_with( $queue, self::HEADER ) ) {
            return false;
        }
        $section = explode( ';', substr( $queue, strlen( self::HEADER ) ), 2 )[0];
        $queuedTags = explode( ',', $section );
        return ! in_array( 'stale', $queuedTags, true ) && array_diff( $tags, $queuedTags ) === [];
    }

    private static function pending( int $http = 0 ): array {
        return self::result( 'error', __( 'LiteSpeed did not confirm origin purge dispatch.', 'ys-cache' ), $http, true );
    }

    private static function result( string $status, string $message, int $http = 0, bool $retryable = false ): array {
        return [ 'layer' => 'LiteSpeed Cache', 'status' => $status, 'message' => $message, 'http' => $http, 'retryable' => $retryable ];
    }
}
