<?php

namespace YangSheep\Cache\Admin;

use YangSheep\Cache\YSCacheEarlyGuard;
use YangSheep\Cache\YSCacheGuard;
use YangSheep\Cache\YSCacheGuardStats;

defined( 'ABSPATH' ) || exit;

/**
 * 設定頁的「DoS 防護」分頁（設計 4.1、4.3 節，第 1 階段）：提示、觀察模式的開關與工作程序上限 W、立即停用與重新開啟、狀態、下載診斷包、
 * 重設金鑰。分頁在主設定的表單之外，每個動作是自己的表單，送到 admin-post.php：不會連帶儲存主設定，也不會清除快取。
 */
final class YSCacheGuardAdmin {
    private const SAVE = 'ys_cache_guard_save';
    private const OFF = 'ys_cache_guard_off';
    private const EXPORT = 'ys_cache_guard_export';
    /** 動作做完轉回設定頁時，網址的這個參數是結果；WordPress 顯示之後從網址列拿掉（removable_query_args）。 */
    private const RESULT = 'ys-cache-guard';
    /** 99% 的請求的觀察成本超過這麼多微秒（約 1 毫秒）時提示。 */
    private const COST_LIMIT = 1024;

    public static function register(): void {
        add_action( 'admin_post_' . self::SAVE, [ self::class, 'handleSave' ] );
        add_action( 'admin_post_' . self::OFF, [ self::class, 'handleOff' ] );
        add_action( 'admin_post_' . self::EXPORT, [ self::class, 'handleExport' ] );
        add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
        add_filter( 'removable_query_args', static fn ( array $names ): array => array_merge( $names, [ self::RESULT ] ) );
    }

    public static function enqueue( string $hook ): void {
        if ( $hook === 'toplevel_page_ys-cache' ) {
            wp_enqueue_script( 'ys-cache-guard-admin', plugin_dir_url( YS_CACHE_FILE ) . 'assets/js/ys-cache-guard-admin.js', [], YS_CACHE_VERSION, true );
        }
    }

    /** 儲存觀察模式與 W；reset 是 1 時改為重設金鑰。分頁沒有送出的欄位（立即停用之後的開關）維持原值。 */
    public static function handleSave(): void {
        self::authorize( self::SAVE );
        $posted = wp_unslash( $_POST );
        if ( ( $posted['reset'] ?? '' ) === '1' ) {
            self::leave( YSCacheGuard::resetSecret() ? 'reset' : 'failed' );
        }
        self::leave( YSCacheGuard::saveSettings( array_intersect_key( $posted, [ 'mode' => true, 'workers' => true ] ), 'admin' ) ? 'saved' : 'failed' );
    }

    /** 立即停用；on 是 1 時改為重新開啟。 */
    public static function handleOff(): void {
        self::authorize( self::OFF );
        if ( wp_unslash( $_POST['on'] ?? '' ) === '1' ) {
            self::leave( YSCacheGuard::rescueOn() ? 'on' : 'on-failed' );
        }
        if ( YSCacheGuard::rescueOff( 'admin' ) ) {
            self::leave( 'off' );
        }
        self::leave( YSCacheGuard::settings()['mode'] === 'off' ? 'off-failed' : 'failed' );
    }

    /**
     * 下載診斷包（YSCacheGuardStats::export()）：邊讀邊送，不整份放進記憶體。別的程式已經輸出過內容、標頭送不出去時不下載：沒有這些標頭，
     * 瀏覽器會把檔案當成網頁，紀錄裡有訪客送來的文字。
     */
    public static function handleExport(): void {
        self::authorize( self::EXPORT );
        YSCacheGuard::refresh();
        if ( headers_sent() ) {
            wp_die( esc_html__( 'The download could not start, because another plugin or the theme had already printed something. Run wp ys-cache guard export on the command line instead.', 'ys-cache' ), '', [ 'response' => 500 ] );
        }
        $now = time();
        nocache_headers();
        header( 'Content-Type: text/plain; charset=UTF-8' );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'Content-Disposition: attachment; filename="' . YSCacheGuardStats::exportName( $now ) . '"' );
        while ( ob_get_level() > 0 && @ob_end_clean() ) {
            continue;
        }
        foreach ( YSCacheGuardStats::export( YSCacheGuard::status(), $now ) as $part ) {
            echo $part;
            flush();
        }
        exit;
    }

    private static function authorize( string $action ): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You are not allowed to change these settings.', 'ys-cache' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( $action );
    }

    private static function leave( string $result ): void {
        wp_safe_redirect( admin_url( 'admin.php?page=ys-cache&' . self::RESULT . '=' . $result ) . '#ys-cache-panel-guard' );
        exit;
    }

    /** 分頁的內容：接在主設定的表單後面，由 ys-cache-admin.js 切換顯示。上次彙總太久以前時先彙總一次。 */
    public static function render(): void {
        ?>
        <section class="ys-cache-form" role="tabpanel" data-tab-panel="guard" id="ys-cache-panel-guard" aria-labelledby="ys-cache-tab-guard" hidden>
            <div class="ys-cache-card">
                <h2><?php esc_html_e( 'DoS protection', 'ys-cache' ); ?></h2>
                <p class="description"><?php echo esc_html( YSCacheAdmin::sentences( [
                    __( 'Observation mode records which requests keep PHP busy, so you can see what fills the PHP workers when the site slows down. It never blocks a request.', 'ys-cache' ),
                    __( 'Visitor IP addresses, cookies, and query values are not stored.', 'ys-cache' ),
                ] ) ); ?></p>
                <?php
                if ( YSCacheGuard::disabled() ) {
                    self::notice( 'info', __( 'DoS protection is turned off because YS_CACHE_GUARD is set to false in wp-config.php.', 'ys-cache' ) );
                } else {
                    YSCacheGuard::refresh();
                    self::panel( YSCacheGuard::status() );
                }
                ?>
            </div>
        </section>
        <?php
    }

    private static function panel( array $status ): void {
        $result = $_GET[ self::RESULT ] ?? '';
        $result = array_intersect_key( self::results(), [ is_string( $result ) ? $result : '' => true ] );
        foreach ( array_merge( array_values( $result ), self::alerts( $status, time() ) ) as [ $type, $text ] ) {
            self::notice( $type, $text );
        }
        $unknown = __( 'not known yet', 'ys-cache' );
        self::form( self::SAVE );
        ?>
            <?php if ( ! $status['stopped'] ) : ?><input type="hidden" name="mode" value="off"><?php endif; ?>
            <label class="ys-cache-switch">
                <input name="mode" type="checkbox" role="switch" value="observe" <?php checked( $status['mode'] === 'observe' && ! $status['stopped'] ); ?> <?php disabled( $status['stopped'] ); ?>>
                <span class="ys-cache-switch-track" aria-hidden="true"></span>
                <?php esc_html_e( 'Observation mode', 'ys-cache' ); ?>
            </label>
            <?php if ( $status['stopped'] ) : ?>
                <p class="description"><?php esc_html_e( 'DoS protection is stopped. Nothing is recorded until you turn it on again.', 'ys-cache' ); ?></p>
            <?php endif; ?>
            <div class="ys-cache-guard-workers">
                <label for="ys-cache-guard-workers"><?php esc_html_e( 'PHP worker limit (pm.max_children)', 'ys-cache' ); ?></label>
                <input id="ys-cache-guard-workers" name="workers" type="number" min="<?php echo (int) YSCacheGuard::MIN_WORKERS; ?>" max="<?php echo (int) YSCacheGuard::MAX_WORKERS; ?>" step="1"
                    value="<?php echo esc_attr( $status['manual'] > 0 ? (string) $status['manual'] : '' ); ?>" aria-describedby="ys-cache-guard-workers-help">
                <p class="description" id="ys-cache-guard-workers-help"><?php echo esc_html( sprintf(
                    /* translators: 1: a number of workers, or "not known yet"; 2: a number of requests, or "not known yet". */
                    __( 'Leave it blank to detect the limit. Reported by PHP-FPM: %1$s. Most requests seen at the same time: %2$s.', 'ys-cache' ),
                    $status['reported'] > 0 ? number_format_i18n( $status['reported'] ) : $unknown,
                    $status['seen'] > 0 ? number_format_i18n( $status['seen'] ) : $unknown
                ) ); ?></p>
            </div>
            <div class="ys-cache-form-footer ys-cache-actions">
                <button type="submit" class="button button-primary"><?php esc_html_e( 'Save settings', 'ys-cache' ); ?></button>
                <?php if ( $status['stopped'] ) : ?>
                    <button type="submit" class="button" form="ys-cache-guard-switch"><?php esc_html_e( 'Turn on again', 'ys-cache' ); ?></button>
                <?php elseif ( $status['mode'] === 'observe' ) : ?>
                    <button type="submit" class="button" form="ys-cache-guard-switch"><?php esc_html_e( 'Stop now', 'ys-cache' ); ?></button>
                <?php endif; ?>
            </div>
        </form>
        <?php
        // 按鈕在上面的儲存列（form 屬性），這裡只有隱藏的欄位。
        self::form( self::OFF, 'ys-cache-guard-switch', $status['stopped'] ? '' : __( 'Stop DoS protection now? Recording ends with the next request, and stays off until you turn it on again.', 'ys-cache' ) );
        echo $status['stopped'] ? '<input type="hidden" name="on" value="1"></form>' : '</form>';
        ?>
        <h3><?php esc_html_e( 'Status', 'ys-cache' ); ?></h3>
        <dl class="ys-cache-guard-status">
            <?php foreach ( self::rows( $status, time() ) as [ $label, $value ] ) : ?>
                <div><dt><?php echo esc_html( $label ); ?></dt><dd><?php echo esc_html( $value ); ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <h3><?php esc_html_e( 'Diagnostics', 'ys-cache' ); ?></h3>
        <p class="description"><?php esc_html_e( 'A text file with this status, the daily totals, what was running when PHP was full, and the logs of requests, incidents, and purges. It names pages of this site and its internal cron servers, but contains no visitor IP addresses, cookies, or query values.', 'ys-cache' ); ?></p>
        <?php self::form( self::EXPORT ); ?>
            <button type="submit" class="button"><?php esc_html_e( 'Download diagnostics', 'ys-cache' ); ?></button>
        </form>
        <h3><?php esc_html_e( 'Maintenance', 'ys-cache' ); ?></h3>
        <p class="description"><?php esc_html_e( 'The logs identify visitors only by a code made with the guard key. After a reset, new records can no longer be matched with the old ones.', 'ys-cache' ); ?></p>
        <?php self::form( self::SAVE, '', __( 'Reset the guard key? New records can no longer be matched with the old ones.', 'ys-cache' ) ); ?>
            <input type="hidden" name="reset" value="1">
            <button type="submit" class="button"><?php esc_html_e( 'Reset the guard key', 'ys-cache' ); ?></button>
        </form>
        <?php
    }

    /** 一個動作的表單開頭，含 nonce（不用 wp_nonce_field()：同一頁有好幾個，它的 id 會重複）。$confirm 是送出前的確認。 */
    private static function form( string $action, string $id = '', string $confirm = '' ): void {
        printf(
            '<form method="post" action="%1$s"%2$s%3$s><input type="hidden" name="_wpnonce" value="%4$s">',
            esc_url( admin_url( 'admin-post.php?action=' . $action ) ),
            $id === '' ? '' : ' id="' . esc_attr( $id ) . '"',
            $confirm === '' ? '' : ' data-confirm="' . esc_attr( $confirm ) . '"',
            esc_attr( wp_create_nonce( $action ) )
        );
    }

    /** inline：WordPress 不會把它移到頁首。 */
    private static function notice( string $type, string $text ): void {
        printf( '<div class="notice notice-%1$s inline"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $text ) );
    }

    /** 動作的結果（轉回設定頁時網址的參數）。 */
    private static function results(): array {
        return [
            'saved'      => [ 'success', __( 'DoS protection settings saved.', 'ys-cache' ) ],
            'failed'     => [ 'error', __( 'Could not save the DoS protection settings.', 'ys-cache' ) ],
            'off'        => [ 'success', __( 'DoS protection is stopped.', 'ys-cache' ) ],
            'off-failed' => [ 'error', __( 'Observation mode is off in the settings, but YS CACHE could not write to the guard folder. If requests are still being recorded, delete that folder or set YS_CACHE_GUARD to false in wp-config.php.', 'ys-cache' ) ],
            'on'         => [ 'success', __( 'Observation mode is on again.', 'ys-cache' ) ],
            'on-failed'  => [ 'error', __( 'Could not turn observation mode on again. Delete guard.off from the guard folder, then try again.', 'ys-cache' ) ],
            'reset'      => [ 'success', __( 'The guard key has been reset.', 'ys-cache' ) ],
        ];
    }

    /**
     * 分頁頂端的提示（設計 4.3 節），只在觀察開啟時有。讀取器載入失敗、自動改寫碰到上限的提示在所有後台頁面（YSCacheGuard::notices()）。
     *
     * @return array<int,array{0:string,1:string}> [ 種類（error、warning、info）, 文字 ]
     */
    private static function alerts( array $status, int $now ): array {
        if ( $status['mode'] !== 'observe' || $status['stopped'] ) {
            return [];
        }
        $alerts = [];
        if ( $status['problem'] !== '' ) {
            $alerts[] = [ 'error', YSCacheAdmin::sentences( [ __( 'Nothing is recorded, because the guard folder cannot be used.', 'ys-cache' ), self::problem( $status ) ] ) ];
        } elseif ( ! $status['early'] ) {
            $alerts[] = [ 'warning', __( 'Nothing is recorded, because the early cache is not running on this site. See the HTML cache tab in the YS CACHE settings.', 'ys-cache' ) ];
        } elseif ( ! $status['recording'] ) {
            $alerts[] = [ 'warning', __( 'Nothing is recorded yet. The next page request writes the settings file.', 'ys-cache' ) ];
        }
        if ( $status['error'] !== null ) {
            $alerts[] = [ 'error', YSCacheAdmin::sentences( array_filter( [
                /* translators: %s: date and time. */
                sprintf( __( 'DoS protection ran into an error at %s. The request itself was not affected.', 'ys-cache' ), wp_date( 'Y-m-d H:i:s', $status['error']['t'] ) ),
                YSCacheGuard::errorDetail( $status['error'] ),
            ] ) ) ];
        }
        $limit = $status['fpm'] === null ? 0 : YSCacheEarlyGuard::workersNow( $status['fpm'], 0 );
        if ( $status['workers'] === 0 ) {
            $alerts[] = [ 'warning', __( 'The number of PHP workers is not known yet. Enter pm.max_children from the PHP-FPM settings, or ask your host for it.', 'ys-cache' ) ];
        } elseif ( $status['manual'] > 0 && $status['workers'] > $status['manual'] ) {
            $alerts[] = [ 'warning', sprintf( $status['source'] === 'seen'
                /* translators: 1: requests seen at the same time, 2: the number of workers entered by the administrator. */
                ? __( 'There were %1$d requests running at the same time, more than the %2$d workers you entered, so YS CACHE now uses %1$d. Check pm.max_children with your host.', 'ys-cache' )
                /* translators: 1: workers reported by PHP-FPM, 2: the number of workers entered by the administrator. */
                : __( 'PHP-FPM reports %1$d workers, more than the %2$d you entered, so YS CACHE now uses %1$d. Check pm.max_children with your host.', 'ys-cache' ), $status['workers'], $status['manual'] ) ];
        } elseif ( $limit > 0 && $status['manual'] > $limit ) {
            /* translators: 1: the number of workers entered by the administrator, 2: the limit reported by PHP-FPM. */
            $alerts[] = [ 'warning', sprintf( __( 'You entered %1$d workers, but PHP-FPM reports a limit of %2$d. If that is right, YS CACHE does not notice when every worker is busy. Check pm.max_children with your host.', 'ys-cache' ), $status['manual'], $limit ) ];
        }
        if ( $status['fpm'] === null ) {
            $alerts[] = [ 'info', $status['unsafe']
                /* translators: %s: version number of PHP. */
                ? sprintf( __( 'On PHP %s, asking PHP-FPM for its status can crash a PHP process, so YS CACHE does not ask and only has its own count of running requests. PHP 8.4.28 and 8.5.13 fix this.', 'ys-cache' ), PHP_VERSION )
                : __( 'PHP-FPM does not give its status here, so YS CACHE only has its own count of running requests.', 'ys-cache' ) ];
        }
        [ $hits, $from, $recorded ] = YSCacheGuardStats::limitHits( $status['stats'], $now - 86400 );
        if ( $hits > 0 ) {
            $alerts[] = [ 'warning', YSCacheAdmin::sentences( array_filter( [
                /* translators: 1: number of times, 2: date and time. */
                sprintf( _n( 'PHP-FPM ran out of workers %1$s time since %2$s.', 'PHP-FPM ran out of workers %1$s times since %2$s.', $hits, 'ys-cache' ), number_format_i18n( $hits ), wp_date( 'Y-m-d H:i:s', $from ) ),
                $recorded ? __( 'The diagnostics contain the records from those moments.', 'ys-cache' ) : '',
            ] ) ) ];
        }
        if ( $status['late'] ) {
            $alerts[] = [ 'warning', __( 'The hourly job has not run for more than a day, so daily totals may be missing. Check that WP-Cron runs on this site, as the same system user as the website.', 'ys-cache' ) ];
        }
        if ( YSCacheGuardStats::cost( $status['stats'], $now )[1] > self::COST_LIMIT ) {
            $alerts[] = [ 'warning', __( 'For 1 request in 100, observation takes more than 1 ms. If that is too much for this site, turn it off.', 'ys-cache' ) ];
        }
        if ( $status['free'] !== null && $status['free'] < YSCacheEarlyGuard::FREE_BYTES ) {
            $alerts[] = [ 'warning', sprintf(
                /* translators: %s: a size, such as 64 MB. */
                __( 'Less than %s is free on the disk of the guard folder, so snapshots and logs have stopped.', 'ys-cache' ),
                size_format( YSCacheEarlyGuard::FREE_BYTES )
            ) ];
        }
        if ( YSCacheGuardStats::behindProxy( $status['stats'] ) ) {
            $alerts[] = [ 'info', __( 'Most visitors seem to come from Cloudflare, internal, or local addresses, so the site is probably behind a proxy. Ask your host to pass on the real visitor IP addresses.', 'ys-cache' ) ];
        }
        return $alerts;
    }

    /**
     * 狀態摘要，一列一項。
     *
     * @return array<int,array{0:string,1:string}> [ 名稱, 內容 ]
     */
    private static function rows( array $status, int $now ): array {
        $unknown = __( 'Not known yet', 'ys-cache' );
        $time = static fn ( int $value ): string => (string) wp_date( 'Y-m-d H:i:s', $value );

        $observation = __( 'Off', 'ys-cache' );
        if ( $status['stopped'] ) {
            $observation = __( 'Stopped', 'ys-cache' );
        } elseif ( $status['mode'] === 'observe' ) {
            $observation = $status['recording'] ? __( 'On, recording requests', 'ys-cache' ) : __( 'On, but not recording', 'ys-cache' );
        }

        $folder = $status['problem'] === '' ? $status['directory'] : self::problem( $status );
        if ( $status['free'] !== null ) {
            /* translators: 1: path of a folder, 2: free disk space, such as 12 GB. */
            $folder = sprintf( __( '%1$s (%2$s free)', 'ys-cache' ), $folder, size_format( $status['free'], 1 ) );
        }

        $config = __( 'None', 'ys-cache' );
        if ( $status['written'] > 0 ) {
            /* translators: 1: version number of the settings file, 2: date and time. */
            $config = sprintf( __( 'Version %1$d, written %2$s', 'ys-cache' ), $status['rev'], $time( $status['written'] ) );
        }

        $workers = [
            /* translators: %d: number of PHP workers. */
            'manual' => __( '%d, entered here', 'ys-cache' ),
            /* translators: %d: number of PHP workers. */
            'fpm'    => __( '%d, reported by PHP-FPM', 'ys-cache' ),
            /* translators: %d: number of PHP workers. */
            'seen'   => __( '%d, the most requests seen at the same time', 'ys-cache' ),
        ][ $status['source'] ] ?? $unknown;

        $fpm = __( 'No status available', 'ys-cache' );
        $full = __( 'Unknown. YS CACHE only has its own count of running requests.', 'ys-cache' );
        if ( $status['fpm'] !== null ) {
            /* translators: 1: busy processes, 2: all processes, 3: number of times, 4: date and time. */
            $fpm = sprintf( __( 'Busy processes: %1$d of %2$d. Worker limit reached since %4$s: %3$d.', 'ys-cache' ),
                $status['fpm']['active-processes'], $status['fpm']['total-processes'], $status['fpm']['max-children-reached'], $time( $status['fpm']['start-time'] ) );
            $full = $status['fpm']['listen-queue-len'] > 0 ? __( 'Every worker is busy and requests are waiting', 'ys-cache' )
                : __( 'Every worker is busy (PHP-FPM does not report waiting requests here)', 'ys-cache' );
        }

        [ $median, $high ] = YSCacheGuardStats::cost( $status['stats'], $now );
        $cost = $unknown;
        if ( $median > 0 ) {
            $ms = static fn ( int $value ): string => ( $value === PHP_INT_MAX ? '> ' : '≤ ' ) . number_format_i18n( min( $value, 4096 ) / 1000, 2 );
            /* translators: 1: milliseconds for half of the requests, 2: milliseconds for 99% of the requests, such as ≤ 0.13. */
            $cost = sprintf( __( 'Half of the requests %1$s ms, 99%% of them %2$s ms', 'ys-cache' ), $ms( $median ), $ms( $high ) );
        }

        return [
            [ __( 'Observation', 'ys-cache' ), $observation ],
            [ __( 'Guard folder', 'ys-cache' ), $folder ],
            [ __( 'Settings file', 'ys-cache' ), $config ],
            [ __( 'PHP workers', 'ys-cache' ), sprintf( $workers, $status['workers'] ) ],
            [ 'PHP-FPM', $fpm ],
            [ __( 'PHP counts as full when', 'ys-cache' ), $full ],
            [ __( 'Cost per request', 'ys-cache' ), $cost ],
            [ __( 'Internal cron servers', 'ys-cache' ), implode( ', ', $status['cron'] ) ?: __( 'None', 'ys-cache' ) ],
            [ __( 'Statistics updated', 'ys-cache' ), $status['stats']['t'] > 0 ? $time( $status['stats']['t'] ) : $unknown ],
        ];
    }

    /** 防護資料夾不能用的原因（YSCacheGuard::status() 的 problem）。 */
    private static function problem( array $status ): string {
        $reasons = [
            'location' => __( 'YS CACHE has no writable storage folder outside the website folder. Set YS_CACHE_STORAGE_ROOT in wp-config.php.', 'ys-cache' ),
            /* translators: %s: path of a folder. */
            'missing'  => __( '%s does not exist.', 'ys-cache' ),
            /* translators: %s: path of a folder. */
            'link'     => __( '%s is a symbolic link.', 'ys-cache' ),
            /* translators: %s: path of a folder. */
            'file'     => __( '%s is not a folder.', 'ys-cache' ),
            /* translators: %s: path of a folder. */
            'owner'    => __( '%s belongs to another system user.', 'ys-cache' ),
            /* translators: %s: path of a folder. */
            'mode'     => __( 'Other system users have access to %s. Its permissions must be 0700.', 'ys-cache' ),
            /* translators: %s: path of a folder. */
            'write'    => __( '%s is not writable.', 'ys-cache' ),
        ];
        return sprintf( $reasons[ $status['problem'] ], $status['directory'] );
    }
}
