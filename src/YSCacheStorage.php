<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

final class YSCacheStorage {
    private const MAX_BYTES = 1048576;
    private const MAX_FILES_PER_BUCKET = 16;
    /** 網頁請求的有效使用者（posix_geteuid()），由網頁請求記下；命令列據此判斷自己是不是網頁使用者（foreignCommandLine()）。 */
    public const WEB_USER_OPTION = 'ys_cache_web_user';
    /** 測試用：取代 PHP_SAPI。 */
    private static ?string $sapi = null;
    private static bool $webUserChecked = false;

    public static function directory(): string {
        $directory = self::location();
        if ( $directory === '' ) {
            return '';
        }
        if ( ! self::commandLine() ) {
            self::rememberWebUser();
        }
        // 以網頁使用者以外的身分（例如 root、部署帳號）執行的命令列不建立儲存區：建立後擁有者是它，網頁使用者就再也用不了
        // （例如 tmpfs 的 /tmp 重開機清空後，第一個碰到 WordPress 的是 root 的系統排程）。交給下一個網頁請求建立。
        if ( ! is_dir( $directory ) && ( self::foreignCommandLine() || ( ! @mkdir( $directory, 0700 ) && ! is_dir( $directory ) ) ) ) {
            return '';
        }
        clearstatcache( true, $directory );
        $perms = fileperms( $directory );
        if ( is_link( $directory ) || ! is_writable( $directory ) || false === $perms ||
            ( DIRECTORY_SEPARATOR === '/' && ( $perms & 0077 ) !== 0 ) ||
            ( function_exists( 'posix_geteuid' ) && fileowner( $directory ) !== posix_geteuid() ) ) {
            return '';
        }
        return $directory;
    }

    /** 儲存區的位置：儲存根目錄存在、可寫，而且位置不在網站目錄裡；不建立、不檢查擁有者。不能用時回傳空字串。 */
    private static function location(): string {
        $base = defined( 'YS_CACHE_STORAGE_ROOT' ) ? YS_CACHE_STORAGE_ROOT : sys_get_temp_dir();
        $root = realpath( $base );
        // WP-CLI 等程序的 DOCUMENT_ROOT 是空字串，realpath('') 會回傳目前的工作目錄：在 / 或儲存根目錄執行時，
        // 儲存區會被誤判成在網站目錄裡（回傳空字串，清除時連 drop-in 一起卸下）。沒有 DOCUMENT_ROOT 時改用 WordPress 目錄。
        $document = (string) ( $_SERVER['DOCUMENT_ROOT'] ?? '' );
        $documents = ( $document !== '' ? realpath( $document ) : false ) ?: realpath( ABSPATH );
        if ( ! $root || ! is_writable( $root ) || ! $documents ) {
            return '';
        }

        $name = 'ys-cache-' . hash_hmac( 'sha256', realpath( ABSPATH ) . '|' . get_current_blog_id(), wp_salt( 'auth' ) );
        $directory = $root . DIRECTORY_SEPARATOR . $name;
        $normal = static fn( string $path ): string => rtrim( strtolower( wp_normalize_path( $path ) ), '/' );
        if ( strpos( $normal( $directory ) . '/', $normal( $documents ) . '/' ) === 0 ||
             strpos( $normal( $directory ) . '/', $normal( WP_CONTENT_DIR ) . '/' ) === 0 ) {
            return '';
        }
        return $directory;
    }

    /**
     * 儲存區根本不存在（例如 tmpfs 的 /tmp 重開機清空後，網頁請求還沒建立它）：沒有任何副本可送出，清除不必做任何事。
     * 命令列不一定會建立儲存區（foreignCommandLine()），這時的清除不算失敗，不必卸下 drop-in。
     * 儲存根目錄這個程序寫不進去、看不到裡面時無從判斷，回傳 false。
     */
    public static function missing(): bool {
        $directory = self::location();
        if ( $directory === '' ) {
            return false;
        }
        clearstatcache( true, $directory );
        return ! file_exists( $directory ) && ! is_link( $directory );
    }

    /**
     * 命令列程序：WP-CLI、系統排程以命令列執行的 wp-cron.php，以及任何以 PHP 命令列載入 WordPress 的腳本（自訂的庫存同步、匯入）。
     * 可能是別的使用者，暫存目錄也可能和網頁不同。
     */
    public static function commandLine(): bool {
        return ( defined( 'WP_CLI' ) && WP_CLI ) || in_array( self::$sapi ?? PHP_SAPI, [ 'cli', 'phpdbg' ], true );
    }

    /**
     * 命令列的有效使用者不是網頁使用者（例如 root 或部署帳號）。以網頁請求記下的使用者為準（rememberWebUser()）；
     * 還沒有紀錄時（例如安裝後還沒有網頁請求）以 wp-content 的擁有者推斷。無法判斷時（沒有 posix 擴充）視為同一個使用者。
     */
    private static function foreignCommandLine(): bool {
        if ( ! self::commandLine() || ! function_exists( 'posix_geteuid' ) ) {
            return false;
        }
        $web = function_exists( 'get_option' ) ? get_option( self::WEB_USER_OPTION, '' ) : '';
        if ( is_numeric( $web ) ) {
            return (int) $web !== posix_geteuid();
        }
        $owner = defined( 'WP_CONTENT_DIR' ) ? @fileowner( WP_CONTENT_DIR ) : false;
        return $owner !== false && $owner !== posix_geteuid();
    }

    /** 記下網頁請求的有效使用者：每個程序最多檢查一次，值改變時才寫入（自動載入，命令列讀取時不必多一次查詢）。 */
    private static function rememberWebUser(): void {
        if ( self::$webUserChecked || ! function_exists( 'posix_geteuid' ) || ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
            return;
        }
        self::$webUserChecked = true;
        $user = posix_geteuid();
        $saved = get_option( self::WEB_USER_OPTION, '' );
        if ( ! is_numeric( $saved ) || (int) $saved !== $user ) {
            update_option( self::WEB_USER_OPTION, $user, true );
        }
    }

    private static function bucket( string $directory, string $key, bool $create ): string {
        // One hexadecimal digit limits the maximum disk use across this site.
        $bucket = $directory . DIRECTORY_SEPARATOR . $key[0];
        if ( $create && ! is_dir( $bucket ) ) {
            @mkdir( $bucket, 0700 );
        }
        return is_dir( $bucket ) && ! is_link( $bucket ) ? $bucket : '';
    }

    public static function read( string $directory, string $key, int $ttl, ?int &$remaining = null ): ?string {
        $bucket = self::bucket( $directory, $key, false );
        if ( $bucket === '' ) {
            return null;
        }
        $file = $bucket . DIRECTORY_SEPARATOR . $key . '.html';
        clearstatcache( true, $file );
        $modified = is_link( $file ) ? false : @filemtime( $file );
        if ( ! $modified || time() - $modified >= $ttl ) {
            return null;
        }
        $html = @file_get_contents( $file, false, null, 0, self::MAX_BYTES + 1 );
        $remaining = max( 0, $ttl - ( time() - $modified ) );
        return is_string( $html ) && strlen( $html ) <= self::MAX_BYTES && $html !== '' ? $html : null;
    }

    public static function write( string $directory, string $key, string $html ): void {
        if ( strlen( $html ) > self::MAX_BYTES || $html === '' ) {
            return;
        }
        $bucket = self::bucket( $directory, $key, true );
        if ( $bucket === '' ) {
            return;
        }
        $lock_path = $bucket . DIRECTORY_SEPARATOR . '.lock';
        $lock = is_link( $lock_path ) ? false : @fopen( $lock_path, 'c' );
        if ( ! $lock ) {
            return;
        }
        try {
            if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
                return;
            }
            $target = $bucket . DIRECTORY_SEPARATOR . $key . '.html';
            $files = glob( $bucket . '/*.html' ) ?: [];
            if ( ! in_array( $target, $files, true ) && count( $files ) >= self::MAX_FILES_PER_BUCKET ) {
                usort( $files, static fn( string $a, string $b ): int => (int) @filemtime( $a ) <=> (int) @filemtime( $b ) );
                if ( ! @unlink( $files[0] ) ) {
                    return;
                }
            }
            $temp = @tempnam( $bucket, '.ys-' );
            if ( false === $temp ) {
                return;
            }
            if ( dirname( $temp ) !== $bucket || @file_put_contents( $temp, $html ) !== strlen( $html ) ||
                ! @rename( $temp, $target ) ) {
                @unlink( $temp );
            }
        } finally {
            fclose( $lock );
        }
    }
}
