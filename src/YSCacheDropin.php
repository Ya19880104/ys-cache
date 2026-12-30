<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * wp-content/advanced-cache.php 是誰的。WordPress 只載入一個 advanced-cache.php，別的外掛的檔案在的時候，YS CACHE 的提前快取接不上。
 * 快取外掛停用後常把檔案留下來（資料夾被直接刪除、停用時寫不進 wp-content）：
 * - 認得出是哪個快取外掛的、那個外掛已經不在用：YS CACHE 自動刪除（clearLeftover()）。那個外掛再啟用時會自己寫回來。
 * - 還在用的外掛的：不動。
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
     * 後面幾種另外有大小、修改時間、整個檔案的 sha256 與開頭幾行。
     *
     * @return array{status:string,plugin:string,size:int,modified:int,hash:string,lines:string}
     */
    public static function inspect(): array {
        $file = WP_CONTENT_DIR . '/advanced-cache.php';
        $found = [ 'status' => 'none', 'plugin' => '', 'size' => 0, 'modified' => 0, 'hash' => '', 'lines' => '' ];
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
        if ( trim( $code ) === '' ) {
            return [ 'status' => 'empty' ] + $found;
        }
        if ( YSCacheEarly::owned() ) {
            return [ 'status' => 'ours' ] + $found;
        }
        [ $status, $plugin ] = self::owner( $code );
        return [
            'status'   => $status,
            'plugin'   => $plugin,
            'size'     => (int) @filesize( $file ),
            'modified' => (int) @filemtime( $file ),
            'hash'     => (string) @hash_file( 'sha256', $file ),
            'lines'    => self::opening( $code ),
        ];
    }

    /** 已經不在用的快取外掛留下的檔案就刪除，並記下是誰留下的。回傳是否刪了。 */
    public static function clearLeftover(): bool {
        if ( is_multisite() ) {
            return false;
        }
        $found = self::inspect();
        if ( $found['status'] !== 'leftover' || self::remove( $found['hash'] ) !== 'removed' ) {
            return false;
        }
        set_transient( self::REMOVED, $found['plugin'], DAY_IN_SECONDS );
        return true;
    }

    /**
     * 刪除認不得的，或已經不在用的外掛留下的檔案。$hash 是呼叫的人看到的那一份：之後內容變了就不刪。
     * 回傳 removed（已經不在，或刪不掉而清空）、changed（內容變了）、readonly（沒有權限）、kept（不是能刪的檔案）。
     */
    public static function remove( string $hash ): string {
        $found = self::inspect();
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
    private static function owner( string $code ): array {
        $active = self::activePlugins();
        foreach ( self::KNOWN as $label => [ $folders, $marks ] ) {
            foreach ( $marks as $mark ) {
                if ( ! str_contains( $code, $mark ) ) {
                    continue 2;
                }
            }
            foreach ( $active as $folder => $name ) {
                if ( in_array( (string) $folder, $folders, true ) || stripos( $name, $label ) !== false ) {
                    return [ 'active', $label ];
                }
            }
            foreach ( $folders as $folder ) {
                if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR . '/' . $folder ) ) {
                    return [ 'active', $label ];
                }
            }
            return [ self::loadedBy( $code, $active ) === '' ? 'leftover' : 'active', $label ];
        }
        $name = self::loadedBy( $code, $active );
        return [ $name === '' ? 'unknown' : 'active', $name ];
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

    /** 啟用中的外掛（YS CACHE 自己除外）：資料夾 => 外掛標頭的名稱；mu-plugins 的只有名稱。 */
    private static function activePlugins(): array {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $files = array_merge( (array) get_option( 'active_plugins', [] ), is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) : [] );
        $installed = get_plugins();
        $active = [];
        foreach ( $files as $file ) {
            $folder = is_string( $file ) ? explode( '/', $file, 2 )[0] : '';
            if ( $folder !== '' && $folder !== 'ys-cache' && ( $installed[ $file ]['Name'] ?? '' ) !== 'YS CACHE' ) {
                $active[ $folder ] = (string) ( $installed[ $file ]['Name'] ?? '' );
            }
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
