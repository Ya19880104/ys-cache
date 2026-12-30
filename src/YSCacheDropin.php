<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * wp-content/advanced-cache.php 是誰的。WordPress 只載入一個 advanced-cache.php，別的外掛的檔案在的時候，YS CACHE 的提前快取接不上。
 * 快取外掛停用後常把檔案留下來（資料夾被直接刪除、停用時寫不進 wp-content）：
 * - 認得出是哪個快取外掛的、那個外掛已經不在用，內容和原廠的完全相同：YS CACHE 自動刪除（clearLeftover()）。大多數的外掛再啟用時會自己寫回來。
 * - 同樣是那個外掛的，但內容改過，或是 YS CACHE 沒見過的版本：可能是網站自己還在用的，由網站管理員看過再按下刪除。
 * - 還在用的外掛的：不動。只在這位管理員的請求裡藏起來的（除錯工具）、不在啟用清單而由 mu-plugins 載入的，也算還在用。
 * - 認不得的：由網站管理員看過內容再按下刪除（Admin\YSCacheTakeover），不自動刪。
 */
final class YSCacheDropin {
    /** 剛自動刪除的檔案是哪個外掛留下的（transient）：後台說明一次。 */
    public const REMOVED = 'ys_cache_removed_dropin';
    /** 只看開頭這麼多：各外掛的檔案都很小，特徵也都在開頭。 */
    private const READ_BYTES = 262144;
    /** 給網站管理員看的開頭：行數與字數。 */
    private const SHOWN_LINES = 10;
    private const SHOWN_BYTES = 600;
    /** 剛寫的檔案不自動刪除（秒）：外掛啟用時先寫檔案，之後才進啟用清單（activate_plugin()），那之間看起來像是沒有人在用的。 */
    private const SETTLED = 600;
    /**
     * 原廠的檔案：名稱 => 歷來各公開版內容的 sha256 前 16 碼，填進去的路徑與設定先換掉（isOriginal()）。沒有列的外掛寫出來的內容每次不同，
     * 都由網站管理員決定。
     */
    private const ORIGINALS = [
        'WP Rocket'      => [ '1e2708e26655f5b4', '99f518d6c4f0d380', '26ebd101df2175e8', 'ade1366f78932133', '08c727c5f446c1df', 'e52027cbcc370a15', 'bdeacef96e3dd1c7', '7cc135b0fcf899e4',
            '875db17e59eaf22d', '63ef65694db14865' ],
        'FlyingPress'    => [ '93c10f82adde7abd' ],
        'WP Super Cache' => [ '0269129c0d8f9213', '18ad0b75f8c119f8', '2989c2a8ad1aad44', '9f1b23d84de714fa', 'b6975cd4c25ad022', 'e96bcdbeb441141d', 'ec4a3146ecbfb33a' ],
        'W3 Total Cache' => [ '0a1605dc998f09bf', '0af8f672df01e311', '11aa76a3eac81bfa', '15a0b6ef2ee6a472', '3d54193346e3fa8b', '3dfa703da37b5fd3', '4fbe990155b95814', '84f74352a763f736',
            '9d5ce58f03604c69', 'cd371cd2f88e9f5a', 'd3e6e0877743a81c', 'e354a94b69b415cd', 'e7dd85655aab42c0', 'f5202d073b7d214c', 'f9ab88043ff683fe' ],
        'Cache Enabler'  => [ 'e7fd6ae84c570148', '82c7b5540272b891', '9604dfa4c0dbbff9', 'b0988a85600489a5' ],
        'Hummingbird'    => [ '27ed6aafbcde3134', '3e67a43406618435', '4b863f0d35f6c180', '6e93c6f9fbd28ce4', '8f7cd6c25771b6a3', 'bda01d6226f59cad', 'e145cb64f943bfec' ],
        'SpeedyCache'    => [ '35e16507a12259d1', '3f469cbd8372d242', '5c2cc260c2c6da9b', '6f543bcfc3caa658', '7ad63ee4d8531e8e', '9c228909b6c888f4', 'd605eb3f12e9a7e7', 'd9498a4df1e43884' ],
        'Surge'          => [ '2a9f34f6b14fe49f' ],
    ];
    /** FlyingPress 以 var_export() 寫進檔案的設定，只含文字、數字、true、false、NULL 與陣列。 */
    private const EXPORTED = <<<'REGEX'
~^\$config = array \(\n(?:\x20+(?:(?:-?\d+|'[^'\\]*+(?:\\.[^'\\]*+)*+') => )?(?:\n\x20+array \(|'[^'\\]*+(?:\\.[^'\\]*+)*+'(?: \. "\\0" \. '[^'\\]*+(?:\\.[^'\\]*+)*+')*+,|-?\d[\d.E+-]*,|true,|false,|NULL,|\),)\n)*+\);$~ms
REGEX;
    /** 會寫 advanced-cache.php 的快取外掛：名稱 => [ 外掛資料夾, 檔案裡都要有的字串 ]，依各外掛公開版的原始碼。 */
    private const KNOWN = [
        'WP Rocket'               => [ [ 'wp-rocket' ], [ 'WP_ROCKET_ADVANCED_CACHE' ] ],
        'FlyingPress'             => [ [ 'flying-press' ], [ '// FlyingPress', 'x-flying-press-cache' ] ],
        'WP Super Cache'          => [ [ 'wp-super-cache' ], [ 'WP SUPER CACHE', 'wp-cache-phase1.php' ] ],
        'W3 Total Cache'          => [ [ 'w3-total-cache' ], [ 'W3TC_DIR' ] ],
        'Cache Enabler'           => [ [ 'cache-enabler' ], [ 'drop-in file for Cache Enabler' ] ],
        'Breeze'                  => [ [ 'breeze' ], [ 'BREEZE_ADVANCED_CACHE' ] ],
        'WP-Optimize'             => [ [ 'wp-optimize', 'wp-optimize-premium' ], [ 'WP-Optimize advanced-cache.php' ] ],
        'Hummingbird'             => [ [ 'hummingbird-performance', 'wp-hummingbird' ], [ 'WPHB_ADVANCED_CACHE' ] ],
        'NitroPack'               => [ [ 'nitropack' ], [ 'NITROPACK_ADVANCED_CACHE' ] ],
        'SpeedyCache'             => [ [ 'speedycache', 'speedycache-pro' ], [ 'speedycache_ac_serve_cache' ] ],
        'Surge'                   => [ [ 'surge' ], [ 'namespace Surge', '/surge/include/serve.php' ] ],
        'Super Page Cache'        => [ [ 'wp-cloudflare-page-cache' ], [ 'SWCFPC_ADVANCED_CACHE' ] ],
        'Jetpack Boost'           => [ [ 'jetpack-boost' ], [ 'Boost Cache Plugin' ] ],
        'Powered Cache'           => [ [ 'powered-cache', 'powered-cache-premium' ], [ 'POWERED_CACHE_PAGE_CACHING' ] ],
        'Simple Cache'            => [ [ 'simple-cache' ], [ 'SC_ADVANCED_CACHE' ] ],
        'Hyper Cache'             => [ [ 'hyper-cache' ], [ '$hyper_cache_' ] ],
        'Seraphinite Accelerator' => [ [ 'seraphinite-accelerator', 'seraphinite-accelerator-ext' ], [ '/* seraphinite-accelerator */' ] ],
        'Speed Optimizer'         => [ [ 'sg-cachepress' ], [ 'SiteGround_Optimizer\\File_Cacher\\Cache' ] ],
        'Comet Cache'             => [ [ 'comet-cache', 'comet-cache-pro' ], [ 'COMET_CACHE_AC_FILE_VERSION' ] ],
    ];

    /**
     * status：none（沒有檔案）、empty（空檔案）、ours（YS CACHE 的）、link（符號連結，例如主機商放的）、unreadable（讀不到，或不是檔案）、
     * active（plugin 這個啟用中的外掛的）、leftover（plugin 留下的，那個外掛已經不在用）、unknown（認不得）。
     * 後面幾種另外有大小、修改時間、整個檔案的 sha256 與開頭幾行；original 是 leftover 的內容和原廠的完全相同。$gone 是這個請求剛停用、或接著要停用的外掛檔：啟用清單裡有它、它的程式已經載入，都不算還在用。
     *
     * @return array{status:string,plugin:string,size:int,modified:int,hash:string,lines:string,original:bool}
     */
    public static function inspect( string $gone = '' ): array {
        $file = WP_CONTENT_DIR . '/advanced-cache.php';
        $found = [ 'status' => 'none', 'plugin' => '', 'size' => 0, 'modified' => 0, 'hash' => '', 'lines' => '', 'original' => false ];
        clearstatcache( true, $file );
        if ( is_link( $file ) ) {
            return [ 'status' => 'link' ] + $found;
        }
        if ( ! file_exists( $file ) ) {
            return $found;
        }
        $code = is_file( $file ) ? @file_get_contents( $file, false, null, 0, self::READ_BYTES ) : false;
        if ( ! is_string( $code ) ) {
            return [ 'status' => 'unreadable' ] + $found;
        }
        // 只有空白的不算空：接上讀取器前看的是檔案大小（YSCache::blockingCache()），那種檔案一樣擋著。
        if ( $code === '' ) {
            return [ 'status' => 'empty' ] + $found;
        }
        if ( YSCacheEarly::owned() ) {
            return [ 'status' => 'ours' ] + $found;
        }
        // 雜湊算的是這裡讀到的這一份：看是誰的需要一點時間，那之間檔案可能換成別的。
        $hash = strlen( $code ) < self::READ_BYTES ? hash( 'sha256', $code ) : (string) @hash_file( 'sha256', $file );
        [ $status, $plugin ] = self::owner( $code, $gone );
        return [
            'status'   => $status,
            'plugin'   => $plugin,
            'size'     => (int) @filesize( $file ),
            'modified' => (int) @filemtime( $file ),
            'hash'     => $hash,
            'lines'    => self::opening( $code ),
            // 只讀到前面一段的看不到後面還有什麼。
            'original' => $status === 'leftover' && strlen( $code ) < self::READ_BYTES && self::isOriginal( $code, $plugin ),
        ];
    }

    /** clearLeftover() 會自動刪除它嗎，$found 是 inspect() 的結果。$now：不必等它放一段時間。 */
    public static function clearable( array $found, bool $now = false ): bool {
        return $found['original'] && ( $now || time() - $found['modified'] > self::SETTLED );
    }

    /**
     * 已經不在用的快取外掛留下的、和原廠完全相同的檔案就刪除，並記下是誰留下的。$gone 見 inspect()：檔案是它的時候，是這個請求停用它的，
     * 沒有人正在啟用，剛寫的也不必等。回傳是否刪了。
     */
    public static function clearLeftover( string $gone = '' ): bool {
        if ( is_multisite() ) {
            return false;
        }
        $found = self::inspect( $gone );
        $own = $gone !== '' && $found['original'] && self::writes( $found['plugin'], explode( '/', $gone, 2 )[0], (string) ( get_plugins()[ $gone ]['Name'] ?? '' ) );
        if ( ! self::clearable( $found, $own ) || self::remove( $found['hash'], $gone ) !== 'removed' ) {
            return false;
        }
        set_transient( self::REMOVED, $found['plugin'], DAY_IN_SECONDS );
        return true;
    }

    /**
     * 刪除認不得的，或已經不在用的外掛留下的檔案。$hash 是呼叫的人看到的那一份：之後內容變了就不刪。
     * 回傳 removed（已經不在，或刪不掉而清空）、changed（內容變了）、readonly（沒有權限）、kept（不是能刪的檔案）。
     */
    public static function remove( string $hash, string $gone = '' ): string {
        $found = self::inspect( $gone );
        if ( in_array( $found['status'], [ 'none', 'empty' ], true ) ) {
            return 'removed';
        }
        if ( ! in_array( $found['status'], [ 'leftover', 'unknown' ], true ) ) {
            return 'kept';
        }
        if ( $found['hash'] === '' || ! hash_equals( $found['hash'], $hash ) ) {
            return 'changed';
        }
        $file = WP_CONTENT_DIR . '/advanced-cache.php';
        // 資料夾不能寫入、檔案可以：清空也行，WordPress 載入空檔案沒有作用。
        $removed = @unlink( $file ) || ( is_writable( $file ) && @file_put_contents( $file, '', LOCK_EX ) === 0 );
        clearstatcache( true, $file );
        if ( $removed && function_exists( 'opcache_invalidate' ) ) {
            @opcache_invalidate( $file, true );
        }
        return $removed ? 'removed' : 'readonly';
    }

    /** [ active、leftover 或 unknown, 外掛的名稱 ]。 */
    private static function owner( string $code, string $gone ): array {
        $listed = array_diff( self::listed(), [ $gone ] );
        foreach ( self::KNOWN as $label => [ $folders, $marks ] ) {
            foreach ( $marks as $mark ) {
                if ( ! str_contains( $code, $mark ) ) {
                    continue 2;
                }
            }
            // 先看資料夾：不必為了每個後台頁面讀一次所有外掛的標頭（get_plugins()）。
            foreach ( $folders as $folder ) {
                if ( isset( $listed[ $folder ] ) || ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR . '/' . $folder ) ) ) {
                    return [ 'active', $label ];
                }
            }
            $active = self::activePlugins( $listed, $gone );
            foreach ( $active as $folder => $name ) {
                if ( self::writes( $label, (string) $folder, $name ) ) {
                    return [ 'active', $label ];
                }
            }
            return [ self::loadedBy( $code, $active ) === '' && ! self::loaded( $folders, $gone ) ? 'leftover' : 'active', $label ];
        }
        $name = self::loadedBy( $code, self::activePlugins( $listed, $gone ) );
        return [ $name === '' ? 'unknown' : 'active', $name ];
    }

    /** 這個檔案（$label）就是那個外掛寫的嗎：看資料夾，或外掛標頭的名稱。名稱要以快取外掛的名稱開頭，後面接的不是同一家小外掛的寫法（WP Rocket | …）。 */
    private static function writes( string $label, string $folder, string $name ): bool {
        return in_array( $folder, self::KNOWN[ $label ][0], true ) || preg_match( '~\A' . preg_quote( $label, '~' ) . '(?!\w|\s*\|)~i', $name ) === 1;
    }

    /**
     * 不在外掛清單裡，由載入器載入的（mu-plugins/公司/wp-rocket/wp-rocket.php，或幾個網站共用的資料夾）：這個請求載入過它的主程式。主程式
     * 有外掛標頭；同名資料夾裡的別的檔案不算，留下的 advanced-cache.php 自己也會載入外掛的一部分。$gone 除外。
     */
    private static function loaded( array $folders, string $gone ): bool {
        $own = $gone !== '' ? realpath( WP_PLUGIN_DIR . '/' . $gone ) : false;
        foreach ( get_included_files() as $file ) {
            if ( $file !== $own && in_array( basename( dirname( $file ) ), $folders, true ) && str_contains( (string) @file_get_contents( $file, false, null, 0, 8192 ), 'Plugin Name:' ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * 內容是那個外掛某個公開版寫的，一個字都沒有改嗎。外掛寫檔時填進去的路徑、PHP 版本與設定每個網站不同，換成固定的文字再比；換行字元
     * 不算（FTP 會換掉）。範本更新過、清單裡還沒有的版本不算原廠的，由網站管理員決定。
     */
    private static function isOriginal( string $code, string $plugin ): bool {
        $code = str_replace( "\r\n", "\n", $code );
        // 要載入的程式在另一個還在的資料夾：有人改過路徑，或外掛裝在別的地方，還在用。已經不在的（網站搬過家）不算；快取資料夾常常還留著，不看。
        $paths = [ 'WP Rocket' => "~^(?!\\\$rocket_cache_path).*?'([^'\n\\x00]*[/\\\\]wp-rocket)/~m", 'Cache Enabler' => "~ = '([^'\n\\x00]*)[/\\\\]constants\.php';~" ][ $plugin ] ?? '';
        if ( $paths !== '' ) {
            $own = @realpath( WP_PLUGIN_DIR . '/' . self::KNOWN[ $plugin ][0][0] );
            $elsewhere = static fn ( string $folder ): bool => ! in_array( @realpath( $folder ), [ false, $own ], true );
            if ( preg_match_all( $paths, $code, $found ) === false || array_filter( $found[1], $elsewhere ) !== [] ) {
                return false;
            }
        }
        if ( $plugin === 'WP Rocket' ) {
            $code = preg_replace( [ "~'[^'\n]*[/\\\\](wp-rocket(?:-config)?)/~", "~(phpversion\(\), )'[\d.]+'~" ], [ "'/$1/", "$1''" ], $code );
        } elseif ( $plugin === 'FlyingPress' ) {
            $code = preg_replace( self::EXPORTED, '$config = CONFIG_TO_REPLACE;', $code, 1 );
        } elseif ( $plugin === 'Cache Enabler' ) {
            $code = preg_replace( "~ = '[^'\n]*[/\\\\]cache-enabler[/\\\\]constants\.php';~", " = '/constants.php';", $code, 1 );
        }
        return is_string( $code ) && in_array( substr( hash( 'sha256', $code ), 0, 16 ), self::ORIGINALS[ $plugin ] ?? [], true );
    }

    /** 內容以路徑提到哪一個啟用中外掛的資料夾（前後是斜線或引號）：那個外掛的名稱，沒有時是空字串。 */
    private static function loadedBy( string $code, array $active ): string {
        foreach ( $active as $folder => $name ) {
            if ( ! is_int( $folder ) && preg_match( '~[/\\\\]' . preg_quote( $folder, '~' ) . '[/\\\\\'"]~i', $code ) === 1 ) {
                return $name !== '' ? $name : $folder;
            }
        }
        return '';
    }

    /**
     * 啟用清單：資料夾 => 外掛檔。除錯工具可能只在這位管理員的請求裡把外掛藏起來（option_active_plugins 篩選器），其他人的請求照常載入它們：
     * 資料庫裡存的那一份也算。
     */
    private static function listed(): array {
        $stored = maybe_unserialize( wp_load_alloptions()['active_plugins'] ?? '' );
        $listed = [];
        foreach ( [ ...(array) get_option( 'active_plugins', [] ), ...( is_array( $stored ) ? $stored : [] ),
            ...( is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) : [] ) ] as $file ) {
            if ( is_string( $file ) && $file !== '' ) {
                $listed[ explode( '/', $file, 2 )[0] ] = $file;
            }
        }
        return $listed;
    }

    /**
     * 還在用的外掛（YS CACHE 自己除外）：資料夾 => 外掛標頭的名稱；mu-plugins 的只有名稱。主程式已經載入的也算，不論在不在啟用清單
     * （例如 mu-plugins 裡的一行程式載入一般外掛資料夾裡的外掛），$gone 除外。
     */
    private static function activePlugins( array $listed, string $gone ): array {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $loaded = array_flip( get_included_files() );
        $active = [];
        foreach ( get_plugins() as $file => $headers ) {
            $folder = explode( '/', (string) $file, 2 )[0];
            $name = (string) ( $headers['Name'] ?? '' );
            if ( $folder === 'ys-cache' || $name === 'YS CACHE' ) {
                unset( $listed[ $folder ] );
                continue;
            }
            $path = $file !== $gone && defined( 'WP_PLUGIN_DIR' ) ? realpath( WP_PLUGIN_DIR . '/' . $file ) : false;
            if ( ( $listed[ $folder ] ?? '' ) === $file || ( $path !== false && isset( $loaded[ $path ] ) ) ) {
                $active[ $folder ] = $name;
            }
        }
        // 啟用清單裡有、外掛資料夾裡找不到的：檔案可能正在更換。
        foreach ( array_diff_key( $listed, $active, [ 'ys-cache' => true ] ) as $folder => $file ) {
            $active[ $folder ] = '';
        }
        foreach ( get_mu_plugins() as $headers ) {
            $active[] = (string) ( $headers['Name'] ?? '' );
        }
        return $active;
    }

    /** 給網站管理員看的開頭幾行，不含空行。 */
    private static function opening( string $code ): string {
        $lines = array_filter( array_map( 'rtrim', preg_split( '/\r\n?|\n/', substr( $code, 0, 4096 ) ) ?: [] ), static fn ( string $line ): bool => $line !== '' );
        return wp_check_invalid_utf8( substr( implode( "\n", array_slice( $lines, 0, self::SHOWN_LINES ) ), 0, self::SHOWN_BYTES ), true );
    }
}
