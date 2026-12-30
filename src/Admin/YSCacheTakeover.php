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
 * - 已經不在用的快取外掛留下的、和原廠完全相同的 advanced-cache.php：刪除（YSCacheDropin::clearLeftover()）。
 * - 裝上 YS CACHE 時有別的頁面快取，所以沒有開啟；現在它不在了：開啟快取，不必再停用、啟用一次 YS CACHE。
 * 別的快取外掛正在更新（WordPress 先停用它，換好檔案再啟用），或只在這位管理員的請求裡被除錯工具藏起來時，都不算不在了。
 *
 * 要網站管理員按下的（儀表板、外掛頁與設定頁的提示）：
 * - 認不得的，或看不出有沒有人改過的 advanced-cache.php：顯示大小、時間與開頭幾行，按下才刪除，刪完接著匯入或開啟；少了排除規則的
 *   （importsNext()）只刪除，再提出匯入。
 * - WP Rocket、FlyingPress 還在運作（啟用 YS CACHE 時的自動移轉沒有成功，或之後才啟用它們）：匯入設定並切換，沒有成功時自動還原。
 * - 它們停用了，但設定的匯入先前沒有成功：排除規則還沒有接手，先不自己開始（不該快取的頁面會被快取），提出再匯入一次。
 * - 其他頁面快取還在運作（不能匯入設定）：說明是哪一個；是一般的快取外掛時附上停用它的連結。它不在了，maintain() 就開啟快取。
 */
final class YSCacheTakeover {
    private const REMOVE = 'ys_cache_remove_dropin';
    /** 匯入頁的 AJAX 動作，也是它的 nonce（YSCacheImportAdmin）。 */
    private const IMPORT = 'ys_cache_import_settings';
    private const SCRIPT = 'ys-cache-takeover';
    private const SETTINGS_SCREEN = 'toplevel_page_ys-cache';
    /** 正在更新的外掛的外掛檔（updating()）。 */
    private const UPDATING = 'ys_cache_updating_plugin';
    /** 自己開啟了快取，還沒有說明（printDone()）。內容是 yes，或 unimported：先前的快取外掛的設定沒有匯入。 */
    private const STARTED = 'ys_cache_started';

    /**
     * 這個畫面要提出的事：file（YSCacheDropin::inspect()）、source（可以匯入的外掛的名稱；inactive：它已經停用），或 other（還在運作的
     * 另一個頁面快取的說明；blocking 是哪一個，plugin 是可以直接停用的外掛檔，then 是它不在了之後會怎麼樣，starts：那時會自己開始）。
     * 沒有是 null，還沒判斷是 false。
     */
    private static array|null|false $offer = false;

    public static function register(): void {
        // 比 YSCacheWpConfig::maintain()（優先序 20）早：檔案刪掉、快取開啟之後，它才在 wp-config.php 開啟 WP_CACHE、接上讀取器。
        add_action( 'admin_init', [ self::class, 'maintain' ], 10, 0 );
        // 比 Plugin_Upgrader::deactivate_plugin_before_upgrade()（優先序 10）早：那時外掛還是啟用的。
        add_filter( 'upgrader_pre_install', [ self::class, 'updating' ], 9, 2 );
        add_action( 'deactivated_plugin', [ self::class, 'deactivated' ], 10, 1 );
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
        if ( ! $waiting && empty( $settings['enabled'] ) ) {
            return;
        }
        $restore = self::seeHiddenPlugins();
        try {
            $leftover = YSCacheDropin::inspect()['status'] === 'leftover';
            // 先看不用查資料庫、不用讀外掛資料夾的：等待期間每個後台頁面都會來這裡。
            if ( ! $leftover && ( ! $waiting || YSCache::blockingCache() !== '' || YSCacheImport::sourceActive() ) ) {
                return;
            }
            if ( self::updateRunning() || YSCacheImport::pending() ) {
                return;
            }
            if ( $leftover ) {
                YSCacheDropin::clearLeftover();
            }
            if ( $waiting && YSCache::blockingCache() === '' && ! YSCacheImport::sourceActive() ) {
                self::start();
            }
        } finally {
            $restore();
        }
    }

    /** 沒有別的頁面快取了：開啟快取。設定重新讀一次：別的請求可能剛匯入完或存過，不能用先前讀到的蓋掉。 */
    private static function start(): void {
        $settings = YSCache::knownSettings( true );
        if ( $settings === null || ! self::waiting( $settings ) || self::undecided( $settings ) ) {
            return;
        }
        $unimported = self::rulesMissing( $settings );
        if ( YSCache::enable() ) {
            set_transient( self::STARTED, $unimported ? 'unimported' : 'yes', DAY_IN_SECONDS );
        }
    }

    /** 快取還沒開始過，等著接手（unstarted()）。maintain() 不在多站台上執行，所以多站台的網站不等，和一般關著的快取一樣。 */
    public static function waiting( array $settings ): bool {
        return ! is_multisite() && self::unstarted( $settings );
    }

    /**
     * 第一次安裝（沒有存過設定）、停用外掛前是開著的（YSCache::disable() 記下的 resume），或有別的頁面快取時在設定頁存成開啟
     * （YSCache::save() 記下的 resume）。關掉的不算。resume 是 on，加過排除規則的是 saved；beta.23 或更早寫的是 true（YSCache::activate()）。
     */
    private static function unstarted( array $settings ): bool {
        return empty( $settings['enabled'] ) && ( ! empty( $settings['resume'] ) || ! YSCacheSettingsRepo::stored() );
    }

    /** 啟用 YS CACHE 時要不要開啟快取（YSCache::activate()）。 */
    public static function startsOnActivation( array $settings ): bool {
        return self::unstarted( $settings ) && ! self::undecided( $settings );
    }

    /**
     * 等著接手，但 WP Rocket、FlyingPress 的設定沒有匯入成功（被擋下或已經還原）：少了它的排除規則。自己在設定頁加過排除規則的
     * （resume 是 saved）不算。
     */
    private static function rulesMissing( array $settings ): bool {
        return ( $settings['resume'] ?? false ) !== 'saved' && self::waiting( $settings ) && self::importFailed();
    }

    private static function importFailed(): bool {
        return in_array( YSCacheImport::lastResult()['state'] ?? '', [ 'error', 'restored' ], true );
    }

    /**
     * 頁面也不交給 Nginx、YS CLOUD、LiteSpeed 或 CDN（YSCache::standsAside()）：它們不看快取的開關，少了的排除規則一樣會讓不該存的頁面
     * 存進去。只看存過設定的網站：第一次安裝時還沒有設定這些。每次產生頁面都會問，所以不讀外掛資料夾；來源外掛刪除後由 maintain() 開始。
     * 切換沒有成功、還在等還原時（YSCacheImport::pending()）來源外掛已經停用，也一樣。
     */
    public static function holds( array $settings ): bool {
        return ! empty( $settings['resume'] ) && $settings['resume'] !== 'saved' && self::waiting( $settings ) && ( self::importFailed() || YSCacheImport::pending() );
    }

    /**
     * 少了排除規則，那個外掛還裝著：可以再匯入一次，所以不自己開始，由網站管理員決定。沒有匯入成功的那一個已經刪除、只剩另一個停用中的，
     * 不算：另一個的設定可能很久沒用了。beta.24 或更早的紀錄沒有寫是哪一個（plugin）。
     */
    public static function undecided( array $settings ): bool {
        $source = self::rulesMissing( $settings ) ? YSCacheImport::findSourcePlugin() : '';
        return $source !== '' && ( in_array( YSCacheImport::lastResult()['plugin'] ?? '', [ '', $source ], true ) || is_plugin_active( $source ) );
    }

    /** 網站管理員刪除 advanced-cache.php 之後不直接開始，先提出匯入。來源外掛還在運作的，刪完接著就匯入。 */
    private static function importsNext( array $settings ): bool {
        return ! YSCacheImport::sourceActive() && self::undecided( $settings );
    }

    /**
     * 網站管理員按下「刪除檔案」就開始，但少了先前那個外掛的排除規則：沒有得匯入了，或在設定頁關掉的。快取本來就開著，或自己加過排除規則的
     * （resume 是 saved）不算。
     */
    private static function startsUnimported( array $settings ): bool {
        return empty( $settings['enabled'] ) && ( $settings['resume'] ?? false ) !== 'saved' && self::importFailed();
    }

    /**
     * 等著接手時，擋著的是哪一個頁面快取。只在這位管理員的請求裡藏起來的也算（seeHiddenPlugins()）：設定頁與存檔看到的要和 maintain()
     * 一樣，否則開關會顯示成關閉，存檔後就不再等了。
     */
    public static function blocking( array $settings ): string {
        $restore = self::seeHiddenPlugins();
        try {
            return YSCache::blockingCache( $settings );
        } finally {
            $restore();
        }
    }

    /**
     * upgrader_pre_install：在 update.php 更新一個外掛時先靜靜停用它，換好檔案再由另一個請求啟用。那之間它只是暫時不在，最多等五分鐘。
     * 批次與 AJAX 更新（bulk_upgrade() 不帶 type）和 WP-Cron 的背景更新都不停用外掛：不記，才不會蓋掉正在更新的那一個。
     */
    public static function updating( $response, $extra = null ) {
        $plugin = is_array( $extra ) && ( $extra['type'] ?? '' ) === 'plugin' && ! wp_doing_cron() ? ( $extra['plugin'] ?? '' ) : '';
        if ( is_string( $plugin ) && $plugin !== '' && ! is_wp_error( $response ) && is_plugin_active( $plugin ) ) {
            set_transient( self::UPDATING, $plugin, 5 * MINUTE_IN_SECONDS );
        }
        return $response;
    }

    /** deactivated_plugin：網站管理員停用的（更新時的停用不觸發這個 action）。剛更新過也不必等。 */
    public static function deactivated( $plugin ): void {
        if ( get_transient( self::UPDATING ) === $plugin ) {
            delete_transient( self::UPDATING );
        }
    }

    private static function updateRunning(): bool {
        if ( ( $GLOBALS['pagenow'] ?? '' ) === 'update.php' ) {
            return true;
        }
        $plugin = get_transient( self::UPDATING );
        return is_string( $plugin ) && $plugin !== '' && ! is_plugin_active( $plugin );
    }

    /**
     * 匯入會停用來源外掛（$source）：它停用之後還擋著的頁面快取，沒有時是空的。YSCache::blockingCache() 只回傳找到的第一個，常常就是來源
     * 外掛自己，所以請它看沒有來源外掛的清單。advanced-cache.php 不算的只有兩種：來源外掛還在運作，檔案是它的，會跟著它走；沒有人用，
     * YS CACHE 接著會自動刪除（YSCacheDropin::clearable()）。
     */
    public static function others( string $source, array $settings ): string {
        $restore = self::seeHiddenPlugins();
        $rest = array_values( array_diff( array_filter( (array) get_option( 'active_plugins', [] ), 'is_string' ), [ $source ] ) );
        $without = static fn (): array => $rest;
        add_filter( 'pre_option_active_plugins', $without, PHP_INT_MAX );
        try {
            $other = YSCache::blockingCache( $settings );
            if ( $other !== 'advanced-cache.php' ) {
                return $other;
            }
            // 存著的啟用清單裡還有來源外掛，inspect() 看得到：沒有它就沒有主人的檔案，現在是 active 的話就是它的。
            $file = YSCacheDropin::inspect();
            // is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的類別。
            $goes = $file['status'] === 'active' ? YSCacheDropin::inspect( $source )['status'] === 'leftover'
                : is_callable( [ YSCacheDropin::class, 'clearable' ] ) && YSCacheDropin::clearable( $file );
            return $goes ? '' : $other;
        } finally {
            remove_filter( 'pre_option_active_plugins', $without, PHP_INT_MAX );
            $restore();
        }
    }

    /**
     * 除錯工具（例如 Health Check 的疑難排解模式）只在一位管理員的請求裡把外掛藏起來，其他請求照樣執行它們。判斷有沒有別的頁面快取時
     * 看存著的完整清單。回傳還原的函式。
     */
    private static function seeHiddenPlugins(): callable {
        $seen = array_filter( (array) get_option( 'active_plugins', [] ), 'is_string' );
        $stored = maybe_unserialize( wp_load_alloptions()['active_plugins'] ?? '' );
        $hidden = is_array( $stored ) ? array_diff( array_filter( $stored, 'is_string' ), $seen ) : [];
        if ( $hidden === [] ) {
            return static function (): void {
            };
        }
        $all = static fn (): array => array_merge( $seen, $hidden );
        add_filter( 'pre_option_active_plugins', $all, PHP_INT_MAX );
        return static function () use ( $all ): void {
            remove_filter( 'pre_option_active_plugins', $all, PHP_INT_MAX );
        };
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
        // 正在更新的外掛留著的檔案：等它更新完。
        if ( ( $file['status'] === 'unknown' || ( $file['status'] === 'leftover' && ! self::updateRunning() ) ) && ( ( defined( 'WP_CACHE' ) && WP_CACHE ) || YSCacheEarly::wanted( $settings ) ) ) {
            return self::$offer = [ 'file' => $file ];
        }
        if ( YSCacheImport::sourceActive() ) {
            return self::$offer = [ 'source' => self::sourceName() ];
        }
        // 網站管理員關掉的快取不會自己開始：設定頁顯示一般的說明就好。
        if ( empty( $settings['enabled'] ) && ! self::waiting( $settings ) ) {
            return null;
        }
        $blocking = self::waiting( $settings ) ? self::blocking( $settings ) : YSCache::blockingCache( $settings );
        if ( $blocking === '' ) {
            return self::undecided( $settings ) && ! self::updateRunning() ? self::$offer = [ 'source' => self::sourceName(), 'inactive' => true ] : null;
        }
        if ( $blocking !== 'advanced-cache.php' ) {
            return self::$offer = [ 'other' => YSCache::blockingNotice( $blocking ), 'blocking' => $blocking, 'plugin' => self::replaceable( $blocking ), 'then' => self::next( $blocking, $settings ), 'starts' => ! self::undecided( $settings ) ];
        }
        return $file['status'] !== 'active' ? null : self::$offer = [
            /* translators: %s: name of the plugin that wrote the file. */
            'other'    => sprintf( __( 'wp-content/advanced-cache.php belongs to %s, which is active. YS CACHE does not serve or store pages while that file is there.', 'ys-cache' ), $file['plugin'] ),
            'blocking' => $blocking,
            'plugin'   => '',
            'then'     => self::next( $blocking, $settings ),
            'starts'   => true,
        ];
    }

    private static function sourceName(): string {
        $source = YSCacheImport::findSourcePlugin();
        return (string) ( get_plugins()[ $source ]['Name'] ?? $source );
    }

    /** advanced-cache.php 的主人，與主機商裝的 SiteGround Speed Optimizer：關掉它們的快取就好，不必停用外掛。 */
    private const TURNED_OFF = [ 'advanced-cache.php', 'sg-cachepress' ];

    /** 擋著的頁面快取（YSCache::blockingCache()）不在了之後會怎麼樣。 */
    public static function starts( string $blocking ): string {
        return in_array( $blocking, self::TURNED_OFF, true )
            ? __( 'YS CACHE takes over on its own once the other page cache is off.', 'ys-cache' )
            : __( 'YS CACHE takes over on its own once that plugin is deactivated.', 'ys-cache' );
    }

    /**
     * 同上，但少了排除規則、不會自己開始的網站（undecided()）說明要做什麼。設定頁、存檔之後、提示與網站健康狀態都說這一句。
     * 匯入會停用來源外掛自己，不會停用別的快取：還有別的擋著時（others()），先請網站管理員關掉它。
     */
    public static function next( string $blocking, array $settings ): string {
        if ( ! self::undecided( $settings ) ) {
            return self::starts( $blocking );
        }
        $other = self::others( YSCacheImport::findSourcePlugin(), $settings );
        if ( $other === '' ) {
            /* translators: %1$s: name of the cache plugin whose settings could not be imported, WP Rocket or FlyingPress. */
            $sentence = __( 'YS CACHE will not start on its own, because the settings of %1$s were not imported. Import them, or add the pages that %1$s kept out of the cache to the exclusions in the YS CACHE settings.', 'ys-cache' );
        } elseif ( in_array( $other, self::TURNED_OFF, true ) ) {
            /* translators: %1$s: name of the cache plugin whose settings could not be imported, WP Rocket or FlyingPress. */
            $sentence = __( 'YS CACHE will not start on its own, because the settings of %1$s were not imported. Turn off the other page cache first and then import them, or add the pages that %1$s kept out of the cache to the exclusions in the YS CACHE settings.', 'ys-cache' );
        } else {
            /* translators: 1: name of the cache plugin whose settings could not be imported, WP Rocket or FlyingPress, 2: name of another cache plugin that is active. */
            $sentence = __( 'YS CACHE will not start on its own, because the settings of %1$s were not imported. Deactivate %2$s first and then import them, or add the pages that %1$s kept out of the cache to the exclusions in the YS CACHE settings.', 'ys-cache' );
        }
        $names = array_map( static fn ( string $file ): string => explode( '/', $file )[0], array_keys( get_plugins() ) );
        $named = array_search( $other, $names, true );
        return sprintf( $sentence, self::sourceName(), $named === false ? $other : (string) ( array_values( get_plugins() )[ $named ]['Name'] ?? $other ) );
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
        $started = get_transient( self::STARTED );
        if ( is_string( $started ) && $started !== '' ) {
            delete_transient( self::STARTED );
            // 開始之後又關掉的不必說。
            if ( ! empty( YSCache::knownSettings()['enabled'] ) ) {
                $done[] = YSCacheAdmin::sentences( array_merge(
                    [ __( 'No other page cache is active any more, so YS CACHE turned on its HTML cache.', 'ys-cache' ) ],
                    $started === 'unimported' ? [ self::unimported() ] : []
                ) );
            }
        }
        foreach ( $done as $message ) {
            printf( '<div class="notice notice-success%1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ) );
        }
    }

    private static function unimported(): string {
        return __( 'The settings of the previous cache plugin were never imported, so YS CACHE does not know which pages it kept out of the cache. Add those pages to the exclusions in the YS CACHE settings.', 'ys-cache' );
    }

    private static function printOffer( string $class ): void {
        $offer = self::offer();
        if ( $offer === null ) {
            return;
        }
        $file = $offer['file'] ?? null;
        $known = (array) YSCache::knownSettings();
        $importsNext = $file !== null && self::importsNext( $known );
        $settings = admin_url( 'admin.php?page=ys-cache' );
        $results = admin_url( 'tools.php?page=ys-cache-import' );
        echo '<div class="notice notice-warning' . esc_attr( $class ) . '">';
        if ( isset( $offer['other'] ) ) {
            [ 'blocking' => $blocking, 'plugin' => $plugin ] = $offer;
            $then = [ $offer['then'] ];
            if ( ! in_array( $blocking, [ 'advanced-cache.php', 'sg-cachepress' ], true ) ) {
                $then[] = __( 'The settings of the other plugin are not imported: first add the pages it keeps out of the cache to the exclusions in the YS CACHE settings.', 'ys-cache' );
            }
            if ( $blocking === 'litespeed-cache' ) {
                $then[] = __( 'On a LiteSpeed server you can also keep it: YS CACHE can use its server cache.', 'ys-cache' );
            }
            echo '<p>' . esc_html( $offer['other'] ) . '</p><p>' . esc_html( YSCacheAdmin::sentences( $then ) ) . '</p>';
            if ( $blocking === 'litespeed-cache' && self::screen() !== self::SETTINGS_SCREEN ) {
                echo '<p><a href="' . esc_url( $settings ) . '">' . esc_html__( 'Open the YS CACHE settings', 'ys-cache' ) . '</a></p>';
            }
            if ( $plugin !== '' ) {
                // 與外掛頁的「停用」相同的網址：WordPress 自己檢查權限、停用，再回到外掛頁（maintain() 接著開啟快取）。
                $url = wp_nonce_url( self_admin_url( 'plugins.php?action=deactivate&plugin=' . rawurlencode( $plugin ) ), 'deactivate-plugin_' . $plugin );
                $label = $offer['starts']
                    /* translators: %s: name of the active cache plugin, such as WP Super Cache. */
                    ? __( 'Deactivate %s and use YS CACHE', 'ys-cache' )
                    /* translators: %s: name of the active cache plugin, such as WP Super Cache. */
                    : __( 'Deactivate %s', 'ys-cache' );
                echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html( sprintf( $label, (string) ( get_plugins()[ $plugin ]['Name'] ?? $plugin ) ) ) . '</a></p>';
            }
            echo '</div>';
            return;
        }
        if ( $file !== null ) {
            $why = [ $file['status'] === 'leftover'
                /* translators: %s: name of a cache plugin that is no longer active. */
                ? sprintf( __( '%s is no longer active but left wp-content/advanced-cache.php behind. WordPress loads that file before every page, so YS CACHE cannot serve cached pages while it is there.', 'ys-cache' ), $file['plugin'] )
                : __( 'YS CACHE could not find out which plugin wrote wp-content/advanced-cache.php. WordPress loads that file before every page, so YS CACHE cannot serve cached pages while it is there.', 'ys-cache' ) ];
            if ( $file['status'] === 'leftover' && empty( $file['original'] ) ) {
                /* translators: %s: name of a cache plugin that is no longer active. */
                $why[] = sprintf( __( 'YS CACHE cannot tell whether %s wrote this file or somebody changed it, so it does not delete it on its own. Look at it before you delete it.', 'ys-cache' ), $file['plugin'] );
            }
            if ( $importsNext ) {
                /* translators: %s: name of the cache plugin whose settings could not be imported, WP Rocket or FlyingPress. */
                $why[] = sprintf( __( 'The settings of %s were not imported yet. After you delete the file, YS CACHE offers to import them.', 'ys-cache' ), self::sourceName() );
            } elseif ( ! YSCacheImport::sourceActive() && self::startsUnimported( $known ) ) {
                $why[] = self::unimported();
            }
            echo '<p>' . esc_html( YSCacheAdmin::sentences( $why ) ) . '</p>';
            echo '<details><summary>' . esc_html( sprintf(
                /* translators: 1: file size, 2: date and time. */
                __( 'Look at the file (%1$s, last changed %2$s)', 'ys-cache' ),
                (string) size_format( $file['size'] ),
                (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $file['modified'] )
            ) ) . '</summary><pre style="overflow:auto">' . esc_html( $file['lines'] ) . '</pre></details>';
        } else {
            echo '<p>' . esc_html( sprintf( ! empty( $offer['inactive'] )
                /* translators: %s: name of a cache plugin that was deactivated, WP Rocket or FlyingPress. */
                ? __( '%s is no longer active, but its settings were not imported. YS CACHE has not started, because it could cache pages that must stay out of the cache. Import the settings, or add those pages to the exclusions in the YS CACHE settings and turn on the HTML cache there.', 'ys-cache' )
                /* translators: %s: name of the active cache plugin, WP Rocket or FlyingPress. */
                : __( '%s is active, so YS CACHE does not serve or store pages. YS CACHE can import its settings, deactivate it and cache the pages instead. If that does not work, YS CACHE turns it back on.', 'ys-cache' ),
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
            . esc_html( $importsNext ? __( 'Delete the file', 'ys-cache' )
                : ( $file !== null ? __( 'Delete the file and use YS CACHE', 'ys-cache' ) : __( 'Import its settings and switch to YS CACHE', 'ys-cache' ) ) )
            . '</button></p><p data-status role="status" aria-live="polite" hidden></p></form></div>';
    }

    /** 網站管理員按下「刪除檔案」：刪掉他看到的那一份，再匯入 WP Rocket、FlyingPress 的設定，或直接開啟快取。少了排除規則的先提出匯入。 */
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
        $settings = YSCache::settings();
        $blocking = self::blocking( $settings );
        if ( $blocking !== '' ) {
            /* translators: %s: which other page cache is active. */
            wp_send_json_success( [ 'message' => sprintf( __( 'The file was deleted. %s', 'ys-cache' ), YSCache::blockingNotice( $blocking ) ), 'next' => $next ] );
        }
        if ( self::importsNext( $settings ) ) {
            /* translators: %s: what to do next. */
            wp_send_json_success( [ 'message' => sprintf( __( 'The file was deleted. %s', 'ys-cache' ), self::next( '', $settings ) ), 'next' => $next ] );
        }
        // 說明少了什麼。開啟之後就看不出來了，先看。
        $unimported = self::startsUnimported( $settings );
        if ( ! YSCache::enable() ) {
            wp_send_json_error( [ 'message' => __( 'The file was deleted, but YS CACHE could not turn on its HTML cache. Open the YS CACHE settings to see what is missing.', 'ys-cache' ) ], 500 );
        }
        YSCacheWpConfig::ensure( YSCache::settings( true ) );
        if ( $unimported ) {
            // 接著載入設定頁，這裡的回答只看得到一下：在那裡再說一次。
            set_transient( self::STARTED, 'unimported', DAY_IN_SECONDS );
        }
        wp_send_json_success( [ 'message' => YSCacheAdmin::sentences( array_merge(
            [ __( 'The file was deleted, and YS CACHE turned on its HTML cache.', 'ys-cache' ) ],
            $unimported ? [ self::unimported() ] : []
        ) ), 'next' => $next ] );
    }
}
