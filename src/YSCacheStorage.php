<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

final class YSCacheStorage {
    private const MAX_BYTES = 1048576;
    private const MAX_FILES_PER_BUCKET = 16;

    public static function directory(): string {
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
        // 以 wp-content 擁有者以外的身分（例如 root）執行的命令列不建立儲存區：建立後擁有者是它，網頁使用者就再也用不了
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

    /** WP-CLI，或系統排程以命令列執行 wp-cron.php：可能是別的使用者，暫存目錄也可能和網頁不同。 */
    public static function commandLine(): bool {
        return ( defined( 'WP_CLI' ) && WP_CLI ) || ( PHP_SAPI === 'cli' && defined( 'DOING_CRON' ) && DOING_CRON );
    }

    /** 命令列的有效使用者不是 wp-content 的擁有者（例如 root 或部署帳號）；無法判斷時（沒有 posix 擴充）視為同一個使用者。 */
    private static function foreignCommandLine(): bool {
        if ( ! self::commandLine() || ! function_exists( 'posix_geteuid' ) || ! defined( 'WP_CONTENT_DIR' ) ) {
            return false;
        }
        $owner = @fileowner( WP_CONTENT_DIR );
        return $owner !== false && $owner !== posix_geteuid();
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
