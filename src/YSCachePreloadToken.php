<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 預載請求的簽章與驗證（YSCachePreload 用它），不依賴 WordPress。
 * 簽章：<unix>.<HMAC-SHA256("ys-cache-preload|<unix>|<標準路徑>")>；300 秒內、只限 GET 或 HEAD、路徑要是合格的預載項目（validPath()）。
 */
final class YSCachePreloadToken {
    /** 預載項目（不含查詢字串）的長度上限。 */
    public const MAX_PATH_LENGTH = 512;
    private const TOKEN_WINDOW = 300;

    /**
     * 簽章：<unix>.<HMAC-SHA256("ys-cache-preload|<unix>|<標準路徑>")>。路徑可帶另外快取的參數（/shop/?product=...）。
     * 以標準路徑簽章：WordPress 的 HTTP 函式庫送出前會把 %e6 改成 %E6，伺服器端收到的寫法不同但仍是同一個網址。
     */
    public static function sign( string $path, int $time, string $key ): string {
        return $time . '.' . hash_hmac( 'sha256', 'ys-cache-preload|' . $time . '|' . YSCacheEarlyStore::canonicalPath( $path ), $key );
    }

    /** 驗證預載標頭：300 秒內、GET 或 HEAD、查詢字串只能是正規化的另外快取參數，且簽章對應這次的請求網址。 */
    public static function verify( array $server, string $key, int $now ): bool {
        $token = $server[ YSCacheEarlyRequest::PRELOAD_HEADER ] ?? null;
        $path = YSCacheEarlyStore::canonicalPath( (string) ( $server['REQUEST_URI'] ?? '' ) );
        if ( ! is_string( $token ) || $key === '' || ! preg_match( '~\A([0-9]{1,12})\.([a-f0-9]{64})\z~D', $token, $parts ) ||
            abs( $now - (int) $parts[1] ) > self::TOKEN_WINDOW ||
            ! in_array( $server['REQUEST_METHOD'] ?? '', [ 'GET', 'HEAD' ], true ) || ! self::validPath( $path ) ) {
            return false;
        }
        return hash_equals( self::sign( $path, (int) $parts[1], $key ), $token );
    }

    /**
     * 預載項目：可早期送出的路徑，或「路徑?另外快取的參數」（YSCacheEarlyStore::validCacheQuery() 的正規化寫法）。
     */
    public static function validPath( string $path ): bool {
        [ $base, $query ] = self::split( $path );
        return strlen( $base ) <= self::MAX_PATH_LENGTH && YSCacheEarlyStore::validRequestPath( $base )
            && ( ! str_contains( $path, '?' ) || ( $query !== '' && YSCacheEarlyStore::validCacheQuery( $query ) ) );
    }

    /**
     * 預載項目拆成路徑與另外快取的參數（沒有時為空字串）。
     *
     * @return array{0:string,1:string}
     */
    public static function split( string $item ): array {
        $parts = explode( '?', $item, 2 );
        return [ $parts[0], $parts[1] ?? '' ];
    }
}
