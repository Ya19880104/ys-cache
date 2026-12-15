<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 預載請求的簽章與驗證：WordPress 端的 YSCachePreload 與 drop-in 共用，不依賴 WordPress，語法維持 PHP 8.0（tools/php80-lint.php）。
 *
 * - 簽章：<unix>.<HMAC-SHA256("ys-cache-preload|<unix>|<標準路徑>")>；300 秒內、只限 GET 或 HEAD、路徑要是合格的預載項目（validPath()）。
 * - 金鑰：key() 由 wp-config.php 的 AUTH_KEY、AUTH_SALT 算出，不經過 wp_salt()（salt 篩選器會改變它，drop-in 重現不了）；
 *   legacyKey() 是沒有 salt 篩選器時的 wp_salt( 'auth' )，只在換成新金鑰的過渡期接受。常數不能用時兩把都是空字串（constantsUsable()）。
 * - verdict()：drop-in 對帶預載標頭的請求的判定（valid、forged、unknown）。
 */
final class YSCachePreloadToken {
    /** 預載項目（不含查詢字串）的長度上限。 */
    public const MAX_PATH_LENGTH = 512;
    private const TOKEN_WINDOW = 300;
    /** 要重設預載金鑰時把版本改成 v3，隨外掛版本發佈。 */
    private const KEY_CONTEXT = 'ys-cache-preload-v2';
    /** wp-config-sample.php 的預設字串：wp_salt() 把它當成沒有設定。 */
    private const DEFAULT_PHRASE = 'put your unique phrase here';
    /** wp_salt() 檢查重複時比對的鹽值常數。 */
    private const SALT_CONSTANTS = [ 'AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_KEY', 'SECURE_AUTH_SALT', 'LOGGED_IN_KEY', 'LOGGED_IN_SALT',
        'NONCE_KEY', 'NONCE_SALT', 'SECRET_KEY', 'SECRET_SALT' ];

    /** 預載金鑰；AUTH_KEY、AUTH_SALT 不能用時是空字串。 */
    public static function key(): string {
        return self::constantsUsable() ? hash_hmac( 'sha256', self::KEY_CONTEXT, \AUTH_KEY . \AUTH_SALT ) : '';
    }

    /**
     * 換成 key() 之前的預載金鑰（YSCachePreload 目前仍以 wp_salt( 'auth' ) 簽章）：沒有 salt 篩選器時兩者相同。
     * AUTH_KEY、AUTH_SALT 不能用時是空字串。
     */
    public static function legacyKey(): string {
        return self::constantsUsable() ? \AUTH_KEY . \AUTH_SALT : '';
    }

    /**
     * AUTH_KEY 與 AUTH_SALT 能不能直接當成鹽。規則與 WordPress 7.1.2 的 wp_salt()（pluggable.php）相同：兩個都要有定義、不是空值、
     * 不是預設字串，也不能和另一個鹽值常數（AUTH、SECURE_AUTH、LOGGED_IN、NONCE、SECRET 的 KEY 與 SALT）相同；不符合時 WordPress
     * 改用資料庫裡的鹽，drop-in 算不出來。
     * 與 wp_salt() 不同的地方：值要是字串（數字之類的一律不用）；翻譯過的預設字串（在地化的 wp-config-sample.php）認不出來。
     */
    public static function constantsUsable(): bool {
        $values = [];
        foreach ( self::SALT_CONSTANTS as $name ) {
            $value = defined( $name ) ? constant( $name ) : null;
            if ( is_scalar( $value ) ) {
                $values[] = (string) $value;
            }
        }
        foreach ( [ 'AUTH_KEY', 'AUTH_SALT' ] as $name ) {
            $value = defined( $name ) ? constant( $name ) : null;
            if ( ! is_string( $value ) || ! $value || $value === self::DEFAULT_PHRASE || count( array_keys( $values, $value, true ) ) > 1 ) {
                return false;
            }
        }
        return true;
    }

    /**
     * drop-in 對帶預載標頭的請求的判定（設計 3.3 節）：常數不能用是 unknown（交給寫入端以 wp_salt( 'auth' ) 驗證）；新金鑰或舊金鑰
     * 驗得過是 valid；其他都是 forged。只在請求帶預載標頭時呼叫（沒有標頭時驗不過，也是 forged）。
     */
    public static function verdict( array $server, int $now ): string {
        $key = self::key();
        if ( $key === '' ) {
            return 'unknown';
        }
        return self::verify( $server, $key, $now ) || self::verify( $server, self::legacyKey(), $now ) ? 'valid' : 'forged';
    }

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
