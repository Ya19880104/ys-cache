<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Observes which requests keep PHP busy (DoS protection of YS CACHE).
 *
 * ## EXAMPLES
 *
 *     # Show whether requests are being recorded.
 *     $ wp ys-cache guard status
 *
 *     # Stop recording right away.
 *     $ wp ys-cache guard off
 *
 *     # Save the diagnostics to a file.
 *     $ wp ys-cache guard export --file=/tmp/guard.txt
 */
final class YSCacheGuardCli {
    // 上面與各方法的說明是 wp help 顯示的文字，所以用英文。執行的使用者不是防護資料夾的擁有者時，off 與 on 只改選項，由下一個網頁請求
    // 生效；status 與 export 看不到資料夾裡的東西（資料夾裡的檔案由網頁使用者寫入，不以別的身分去讀）。

    /**
     * Shows the status of DoS protection.
     */
    public function status(): void {
        foreach ( YSCacheGuardStats::statusLines( YSCacheGuard::status(), time() ) as $line ) {
            \WP_CLI::line( $line );
        }
    }

    /**
     * Stops DoS protection right away. It stays off until it is turned on again.
     */
    public function off(): void {
        self::available();
        if ( YSCacheGuard::rescueOff( 'cli' ) ) {
            \WP_CLI::success( __( 'DoS protection is stopped.', 'ys-cache' ) );
            return;
        }
        if ( YSCacheGuard::settings()['mode'] !== 'off' ) {
            \WP_CLI::error( __( 'Could not save the DoS protection settings.', 'ys-cache' ) );
        }
        \WP_CLI::success( __( 'Observation mode is off. This user cannot write to the guard folder, so it takes effect with the next page request.', 'ys-cache' ) );
    }

    /**
     * Turns observation mode on, also after it was stopped.
     */
    public function on(): void {
        self::available();
        if ( ! YSCacheGuard::rescueOn() ) {
            \WP_CLI::error( __( 'Could not turn observation mode on again. Delete guard.off from the guard folder, then try again.', 'ys-cache' ) );
        }
        $status = YSCacheGuard::status();
        if ( ! $status['early'] ) {
            \WP_CLI::warning( __( 'Nothing is recorded, because the early cache is not running on this site. See the HTML cache tab in the YS CACHE settings.', 'ys-cache' ) );
        }
        \WP_CLI::success( $status['recording'] ? __( 'Observation mode is on.', 'ys-cache' ) : __( 'Observation mode is on. Recording starts with the next page request.', 'ys-cache' ) );
    }

    /**
     * Prints the diagnostics: status, daily totals, snapshots, and logs.
     *
     * ## OPTIONS
     *
     * [--file=<file>]
     * : Write to this file instead of standard output. Keep it outside the website folder.
     */
    public function export( array $arguments, array $options ): void {
        $file = (string) ( $options['file'] ?? '' );
        $handle = @fopen( $file === '' ? 'php://output' : $file, 'wb' );
        $whole = $handle !== false;
        foreach ( $whole ? YSCacheGuardStats::export( YSCacheGuard::status(), time() ) : [] as $part ) {
            $whole = @fwrite( $handle, $part ) === strlen( $part ) && $whole;
        }
        if ( ! $whole ) {
            /* translators: %s: path of a file. */
            \WP_CLI::error( sprintf( __( 'Could not write to %s.', 'ys-cache' ), $file === '' ? 'php://output' : $file ) );
        }
        fclose( $handle );
        if ( $file !== '' ) {
            /* translators: %s: path of a file. */
            \WP_CLI::success( sprintf( __( 'Diagnostics saved to %s.', 'ys-cache' ), $file ) );
        }
    }

    private static function available(): void {
        if ( YSCacheGuard::disabled() ) {
            \WP_CLI::error( __( 'DoS protection is turned off because YS_CACHE_GUARD is set to false in wp-config.php.', 'ys-cache' ) );
        }
    }
}
