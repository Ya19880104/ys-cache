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
 *     $ wp ys-cache guard export --file="$HOME/guard.txt"
 */
final class YSCacheGuardCli {
    // 上面與各方法的說明是 wp help 顯示的文字，所以用英文。執行的使用者用不了防護資料夾（不是擁有者，或看到另一個暫存目錄）時，off 與 on 只改
    // 選項，由下一個網頁請求生效；on 看不出 guard.off 在不在，status 與 export 看不到資料夾裡的東西，都要說出來（資料夾裡的檔案由網頁使用者
    // 寫入，不以別的身分去讀）。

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
        if ( $status['problem'] !== '' ) {
            \WP_CLI::warning( __( 'This user cannot see the guard folder of the website. If DoS protection was stopped, turn it on again on the DoS protection tab of the YS CACHE settings.', 'ys-cache' ) );
        }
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
        // 新的檔案只有自己讀得到：裡面有網站的頁面與內部排程來源的位址。
        $mask = umask( 0077 );
        $handle = @fopen( $file === '' ? 'php://output' : $file, 'wb' );
        umask( $mask );
        $whole = $handle !== false;
        $status = YSCacheGuard::status();
        foreach ( $whole ? YSCacheGuardStats::export( $status, time() ) : [] as $part ) {
            $whole = @fwrite( $handle, $part ) === strlen( $part ) && $whole;
        }
        if ( ! $whole ) {
            /* translators: %s: path of a file. */
            \WP_CLI::error( sprintf( __( 'Could not write to %s.', 'ys-cache' ), $file === '' ? 'php://output' : $file ) );
        }
        fclose( $handle );
        if ( $status['problem'] !== '' ) {
            \WP_CLI::warning( __( 'This user cannot read the guard folder of the website, so the diagnostics have only the status and the daily totals. Download them from the YS CACHE settings instead.', 'ys-cache' ) );
        }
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
