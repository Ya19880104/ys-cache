<?php

namespace YangSheep\Cache\Admin;

use YangSheep\Cache\Database\YSCacheSettingsRepo;
use YangSheep\Cache\Migration\YSCacheImport;
use YangSheep\Cache\YSCache;
use YangSheep\Cache\YSCacheDropin;
use YangSheep\Cache\YSCacheEarly;
use YangSheep\Cache\YSCacheWpConfig;

defined( 'ABSPATH' ) || exit;

/**
 * 別的快取擋著、YS CACHE 沒有在快取時，讓它接手。
 *
 * 自動做的（maintain()，管理員打開後台頁面時）：
 * - 已經不在用的快取外掛留下的 advanced-cache.php：刪除。
 * - 裝上 YS CACHE 時有別的頁面快取，所以沒有開啟；現在它不在了：開啟快取，不必再停用、啟用一次 YS CACHE。
 *
 * 要網站管理員按下的（儀表板、外掛頁與設定頁的提示）：
 * - 認不得的 advanced-cache.php：顯示大小、時間與開頭幾行，按下才刪除，刪完接著匯入或開啟。
 * - WP Rocket、FlyingPress 還在運作（啟用 YS CACHE 時的自動移轉沒有成功，或之後才啟用它們）：匯入設定並切換，沒有成功時自動還原。
 * - 其他頁面快取還在運作（不能匯入設定）：說明是哪一個；是一般的快取外掛時附上停用它的連結。它不在了，maintain() 就開啟快取。
 */
final class YSCacheTakeover {
    private const REMOVE = 'ys_cache_remove_dropin';
    /** 匯入頁的 AJAX 動作，也是它的 nonce（YSCacheImportAdmin）。 */
    private const IMPORT = 'ys_cache_import_settings';
    private const SCRIPT = 'ys-cache-takeover';
    private const SETTINGS_SCREEN = 'toplevel_page_ys-cache';

    /**
     * 這個畫面要提出的事：file（YSCacheDropin::inspect()）、source（可以匯入的外掛的名稱），或 other（還在運作的另一個頁面快取的說明；
     * plugin 是可以直接停用的外掛檔）。沒有是 null，還沒判斷是 false。
     */
    private static array|null|false $offer = false;
    /** 這個請求開啟了快取。 */
    private static bool $started = false;

    public static function register(): void {
        // 比 YSCacheWpConfig::maintain()（優先序 20）早：檔案刪掉、快取開啟之後，它才在 wp-config.php 開啟 WP_CACHE、接上讀取器。
        add_action( 'admin_init', [ self::class, 'maintain' ], 10, 0 );
        add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ], 10, 0 );
        add_action( 'admin_notices', [ self::class, 'show' ], 10, 0 );
        add_action( 'wp_ajax_' . self::REMOVE, [ self::class, 'ajax' ], 10, 0 );
    }

    public static function maintain(): void {
        if ( wp_doing_ajax() || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! self::allowed() ) {
            return;
        }
        $settings = YSCache::knownSettings();
        if ( $settings === null ) {
            return;
        }
        $waiting = self::waiting( $settings );
        if ( ! $waiting && ( empty( $settings['enabled'] ) || YSCacheDropin::inspect()['status'] !== 'leftover' ) ) {
            return;
        }
        if ( YSCacheImport::pending() ) {
            return;
        }
        YSCacheDropin::clearLeftover();
        if ( $waiting && ! YSCacheImport::sourceActive() && YSCache::blockingCache() === '' ) {
            self::$started = YSCache::enable();
        }
    }

    /** 快取還沒開始過：第一次安裝（沒有存過設定），或停用外掛前是開著的（YSCache::disable() 記下的 resume）。關掉的不算。 */
    private static function waiting( array $settings ): bool {
        return empty( $settings['enabled'] ) && ( ! empty( $settings['resume'] ) || ! YSCacheSettingsRepo::stored() );
    }

    private static function allowed(): bool {
        return ! is_multisite() && current_user_can( 'manage_options' ) && current_user_can( 'activate_plugins' );
    }

    private static function screen(): string {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        return (string) ( $screen->id ?? '' );
    }

    private static function offer(): ?array {
        if ( self::$offer !== false ) {
            return self::$offer;
        }
        self::$offer = null;
        $screen = self::screen();
        if ( ! in_array( $screen, [ 'dashboard', 'plugins', self::SETTINGS_SCREEN ], true ) || ! self::allowed() ) {
            return null;
        }
        $settings = YSCache::knownSettings();
        // 網站管理員關掉的快取：只在設定頁提出，不在每個畫面提醒。
        if ( $settings === null || ( $screen !== self::SETTINGS_SCREEN && empty( $settings['enabled'] ) && ! self::waiting( $settings ) ) || YSCacheImport::pending() ) {
            return null;
        }
        $file = YSCacheDropin::inspect();
        if ( in_array( $file['status'], [ 'unknown', 'leftover' ], true ) && ( ( defined( 'WP_CACHE' ) && WP_CACHE ) || YSCacheEarly::wanted( $settings ) ) ) {
            return self::$offer = [ 'file' => $file ];
        }
        if ( YSCacheImport::sourceActive() ) {
            $source = YSCacheImport::findSourcePlugin();
            return self::$offer = [ 'source' => (string) ( get_plugins()[ $source ]['Name'] ?? $source ) ];
        }
        $blocking = YSCache::blockingCache( $settings );
        // 網站管理員關掉的快取不會自己開始：設定頁顯示一般的說明就好。
        if ( $blocking === '' || ( empty( $settings['enabled'] ) && ! self::waiting( $settings ) ) ) {
            return null;
        }
        if ( $blocking !== 'advanced-cache.php' ) {
            return self::$offer = [ 'other' => YSCache::blockingNotice( $blocking ), 'plugin' => self::replaceable( $blocking ) ];
        }
        return $file['status'] !== 'active' ? null : self::$offer = [
            /* translators: %s: name of the plugin that wrote the file. */
            'other'  => sprintf( __( 'wp-content/advanced-cache.php belongs to %s, which is active. YS CACHE does not serve or store pages while that file is there.', 'ys-cache' ), $file['plugin'] ),
            'plugin' => '',
        ];
    }

    /**
     * 這個快取外掛的外掛檔，可以附上停用連結時。不附的：SiteGround Speed Optimizer 是主機商裝的，關掉它的快取就好；LiteSpeed Cache 可以留著，
     * 由 YS CACHE 使用它的伺服器快取。
     */
    private static function replaceable( string $folder ): string {
        foreach ( in_array( $folder, [ 'sg-cachepress', 'litespeed-cache' ], true ) ? [] : (array) get_option( 'active_plugins', [] ) as $file ) {
            if ( is_string( $file ) && str_starts_with( $file, $folder . '/' ) ) {
                return current_user_can( 'deactivate_plugin', $file ) ? $file : '';
            }
        }
        return '';
    }

    /** 這個畫面已經提出要不要刪除 advanced-cache.php：YSCacheWpConfig::notice() 不必再說一次。 */
    public static function offersFile(): bool {
        return isset( self::offer()['file'] );
    }

    public static function enqueue(): void {
        if ( isset( self::offer()['file'] ) || isset( self::offer()['source'] ) ) {
            wp_enqueue_script( self::SCRIPT, plugins_url( 'assets/js/ys-cache-takeover.js', YS_CACHE_FILE ), [], YS_CACHE_VERSION, true );
        }
    }

    /** 儀表板與外掛頁。設定頁印在版面裡（settingsNotice()）。 */
    public static function show(): void {
        if ( in_array( self::screen(), [ 'dashboard', 'plugins' ], true ) && self::allowed() ) {
            self::printDone( '' );
            self::printOffer( '' );
        }
    }

    /** 設定頁。回傳有沒有提出要做的事：有的時候不必再顯示一般的說明（YSCache::blockingNotice()）。 */
    public static function settingsNotice(): bool {
        if ( ! self::allowed() ) {
            return false;
        }
        self::printDone( ' inline' );
        self::printOffer( ' inline' );
        return self::offer() !== null;
    }

    /** 自動做了什麼：說明一次。 */
    private static function printDone( string $class ): void {
        $done = [];
        $plugin = get_transient( YSCacheDropin::REMOVED );
        if ( is_string( $plugin ) && $plugin !== '' ) {
            delete_transient( YSCacheDropin::REMOVED );
            /* translators: %s: name of the cache plugin that left the file behind. */
            $done[] = sprintf( __( 'YS CACHE deleted wp-content/advanced-cache.php, which %s had left behind.', 'ys-cache' ), $plugin );
        }
        if ( self::$started ) {
            $done[] = __( 'No other page cache is active any more, so YS CACHE turned on its HTML cache.', 'ys-cache' );
        }
        foreach ( $done as $message ) {
            printf( '<div class="notice notice-success%1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ) );
        }
    }

    private static function printOffer( string $class ): void {
        $offer = self::offer();
        if ( $offer === null ) {
            return;
        }
        $file = $offer['file'] ?? null;
        $settings = admin_url( 'admin.php?page=ys-cache' );
        $results = admin_url( 'tools.php?page=ys-cache-import' );
        echo '<div class="notice notice-warning' . esc_attr( $class ) . '">';
        if ( isset( $offer['other'] ) ) {
            $plugin = $offer['plugin'];
            echo '<p>' . esc_html( $offer['other'] ) . '</p><p>' . esc_html( $plugin !== ''
                ? __( 'YS CACHE takes over on its own once the other page cache is off. The settings of the other plugin are not imported.', 'ys-cache' )
                : __( 'YS CACHE takes over on its own once the other page cache is off.', 'ys-cache' ) ) . '</p>';
            if ( $plugin !== '' ) {
                // 與外掛頁的「停用」相同的網址：WordPress 自己檢查權限、停用，再回到外掛頁（maintain() 接著開啟快取）。
                $url = wp_nonce_url( self_admin_url( 'plugins.php?action=deactivate&plugin=' . rawurlencode( $plugin ) ), 'deactivate-plugin_' . $plugin );
                /* translators: %s: name of the active cache plugin, such as WP Super Cache. */
                echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html( sprintf( __( 'Deactivate %s and use YS CACHE', 'ys-cache' ), (string) ( get_plugins()[ $plugin ]['Name'] ?? $plugin ) ) ) . '</a></p>';
            }
            echo '</div>';
            return;
        }
        if ( $file !== null ) {
            echo '<p>' . esc_html( $file['status'] === 'leftover'
                /* translators: %s: name of a cache plugin that is no longer active. */
                ? sprintf( __( '%s is no longer active but left wp-content/advanced-cache.php behind. WordPress loads that file before every page, so YS CACHE cannot serve cached pages while it is there.', 'ys-cache' ), $file['plugin'] )
                : __( 'YS CACHE could not find out which plugin wrote wp-content/advanced-cache.php. WordPress loads that file before every page, so YS CACHE cannot serve cached pages while it is there.', 'ys-cache' ) ) . '</p>';
            echo '<details><summary>' . esc_html( sprintf(
                /* translators: 1: file size, 2: date and time. */
                __( 'Look at the file (%1$s, last changed %2$s)', 'ys-cache' ),
                (string) size_format( $file['size'] ),
                (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $file['modified'] )
            ) ) . '</summary><pre style="overflow:auto">' . esc_html( $file['lines'] ) . '</pre></details>';
        } else {
            echo '<p>' . esc_html( sprintf(
                /* translators: %s: name of the active cache plugin, WP Rocket or FlyingPress. */
                __( '%s is active, so YS CACHE does not serve or store pages. YS CACHE can import its settings, deactivate it and cache the pages instead. If that does not work, YS CACHE turns it back on.', 'ys-cache' ),
                $offer['source']
            ) ) . '</p>';
            $last = YSCacheImport::lastResult();
            if ( in_array( $last['state'] ?? '', [ 'error', 'restored', 'restoring' ], true ) && is_string( $last['message'] ?? null ) && $last['message'] !== '' ) {
                /* translators: %s: why the last import failed. */
                echo '<p>' . esc_html( sprintf( __( 'The last try did not succeed: %s', 'ys-cache' ), $last['message'] ) ) . '</p>';
            }
        }
        $fields = $file !== null
            ? [ 'action' => self::REMOVE, 'hash' => $file['hash'], '_ajax_nonce' => wp_create_nonce( self::REMOVE ) ]
            : [ 'action' => self::IMPORT, 'stage' => 'migrate', '_ajax_nonce' => wp_create_nonce( self::IMPORT ) ];
        $data = [
            'next'          => $file !== null ? $settings : $results,
            'restore-nonce' => wp_create_nonce( self::IMPORT ),
            'busy'          => __( 'Working…', 'ys-cache' ),
            'failed'        => __( 'Could not verify the result. Reload the page and check which plugins are active before you try again.', 'ys-cache' ),
        ] + ( $file !== null ? [ 'confirm' => __( 'Delete wp-content/advanced-cache.php? YS CACHE does not keep a copy.', 'ys-cache' ) ] : [] );
        echo '<form class="ys-cache-takeover" method="post" action="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '"';
        foreach ( $data as $name => $value ) {
            echo ' data-' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
        }
        echo '>';
        foreach ( $fields as $name => $value ) {
            echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
        }
        echo '<p><button type="submit" class="button button-primary">'
            . esc_html( $file !== null ? __( 'Delete the file and use YS CACHE', 'ys-cache' ) : __( 'Import its settings and switch to YS CACHE', 'ys-cache' ) )
            . '</button></p><p data-status role="status" aria-live="polite" hidden></p></form></div>';
    }

    /** 網站管理員按下「刪除檔案」：刪掉他看到的那一份，再匯入 WP Rocket、FlyingPress 的設定，或直接開啟快取。 */
    public static function ajax(): void {
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! check_ajax_referer( self::REMOVE, '_ajax_nonce', false ) ) {
            wp_send_json_error( [ 'message' => __( 'The form has expired. Reload the page and try again.', 'ys-cache' ) ], 403 );
        }
        if ( ! self::allowed() ) {
            wp_send_json_error( [ 'message' => __( 'Your account does not have permission to do this.', 'ys-cache' ) ], 403 );
        }
        if ( YSCacheImport::pending() ) {
            wp_send_json_error( [ 'message' => __( 'YS CACHE is still rolling back an earlier import. Try again in a minute.', 'ys-cache' ) ], 409 );
        }
        $hash = $_POST['hash'] ?? '';
        $result = YSCacheDropin::remove( is_string( $hash ) ? wp_unslash( $hash ) : '' );
        if ( $result !== 'removed' ) {
            $problems = [
                'changed'  => __( 'wp-content/advanced-cache.php has changed since this page was loaded. Reload the page and look at the file again.', 'ys-cache' ),
                'readonly' => __( 'The web server is not allowed to delete wp-content/advanced-cache.php. Delete it in your hosting file manager or over FTP, then reload this page.', 'ys-cache' ),
            ];
            wp_send_json_error( [ 'message' => $problems[ $result ] ?? __( 'YS CACHE did not delete wp-content/advanced-cache.php, because an active plugin uses it or it is a symbolic link.', 'ys-cache' ) ], 409 );
        }
        if ( YSCacheImport::sourceActive() ) {
            $import = YSCacheImport::migrate();
            if ( is_wp_error( $import ) ) {
                wp_send_json_error( [ 'message' => $import->get_error_message(), 'restore' => $import->get_error_code() === 'restore' ], 409 );
            }
            wp_send_json_success( $import + [ 'next' => admin_url( 'tools.php?page=ys-cache-import' ) ] );
        }
        $next = admin_url( 'admin.php?page=ys-cache' );
        $blocking = YSCache::blockingCache();
        if ( $blocking !== '' ) {
            /* translators: %s: which other page cache is active. */
            wp_send_json_success( [ 'message' => sprintf( __( 'The file was deleted. %s', 'ys-cache' ), YSCache::blockingNotice( $blocking ) ), 'next' => $next ] );
        }
        if ( ! YSCache::enable() ) {
            wp_send_json_error( [ 'message' => __( 'The file was deleted, but YS CACHE could not turn on its HTML cache. Open the YS CACHE settings to see what is missing.', 'ys-cache' ) ], 500 );
        }
        YSCacheWpConfig::ensure( YSCache::settings( true ) );
        wp_send_json_success( [ 'message' => __( 'The file was deleted, and YS CACHE turned on its HTML cache.', 'ys-cache' ), 'next' => $next ] );
    }
}
