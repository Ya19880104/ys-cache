<?php
/**
 * Plugin Name: YS CACHE
 * Plugin URI: https://yangsheep.com.tw
 * Description: HTML page cache, layered cache purging, and automatic settings import for WordPress.
 * Version: 0.2.0-beta.9
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * Author: YANGSHEEP DESIGN
 * Author URI: https://yangsheep.com.tw
 * License: GPL-2.0-or-later
 * Text Domain: ys-cache
 * Domain Path: /languages
 * Update URI: https://yangsheep.com.tw/ys-cache
 */

defined( 'ABSPATH' ) || exit;

define( 'YS_CACHE_VERSION', '0.2.0-beta.9' );
define( 'YS_CACHE_FILE', __FILE__ );
define( 'YS_CACHE_DIR', plugin_dir_path( __FILE__ ) );
// 外掛載入時的請求網址：之後有外掛會在 plugins_loaded 改寫 REQUEST_URI（例如 TranslatePress SEO Pack 把翻譯後的 slug
// 換回原文），WordPress 也還沒加上魔術引號。早期讀取器沒有記下訪客網址時（YS_CACHE_REQUEST_URI），快取鍵與「清除此頁」以它為準。
if ( ! defined( 'YS_CACHE_LOADED_REQUEST_URI' ) && isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) && $_SERVER['REQUEST_URI'] !== '' ) {
    define( 'YS_CACHE_LOADED_REQUEST_URI', $_SERVER['REQUEST_URI'] );
}

spl_autoload_register( static function ( string $class ): void {
    $prefix = 'YangSheep\\Cache\\';
    if ( strpos( $class, $prefix ) !== 0 ) {
        return;
    }
    $file = YS_CACHE_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
    if ( is_file( $file ) ) {
        require_once $file;
    }
} );

if ( is_file( YS_CACHE_DIR . 'vendor/autoload.php' ) ) {
    require_once YS_CACHE_DIR . 'vendor/autoload.php';
}

register_activation_hook( __FILE__, static function ( bool $network ): void {
    if ( $network ) {
        wp_die( esc_html__( 'Activate YS CACHE on each site separately.', 'ys-cache' ) );
    }
    \YangSheep\Cache\Database\YSCacheSettingsRepo::install();
    // 一般停用會關閉快取（YSCache::disable()），重新啟用後要在設定頁開啟快取才會加上 WP_CACHE。這裡處理沒有經過停用掛鉤
    // （例如直接刪除外掛資料夾）、設定仍是開啟的情況：需要提前快取時在 wp-config.php 開啟 WP_CACHE。
    \YangSheep\Cache\YSCacheWpConfig::ensure( \YangSheep\Cache\YSCache::settings( true ) );
} );
register_deactivation_hook( __FILE__, static function (): void {
    \YangSheep\Cache\YSCache::disable();
    \YangSheep\Cache\YSCachePreload::cancel();
    \YangSheep\Cache\YSCacheEnhancePurge::cancel();
    \YangSheep\Cache\YSCacheTagIndex::cancel();
    \YangSheep\Cache\YSCachePrune::cancel();
    \YangSheep\Cache\YSCacheCatchUp::deactivate();
    // DoS 防護：刪除防護資料夾與執行期的值、取消排程；保留管理員的設定與金鑰。
    \YangSheep\Cache\YSCacheGuard::deactivate();
    // 只移除 YS CACHE 自己加入 wp-config.php 的那一行；別的外掛的 advanced-cache.php 還在時保留（它可能正依賴 WP_CACHE）。
    \YangSheep\Cache\YSCacheWpConfig::restore();
} );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    // 父指令先登記，子指令 guard 才有地方掛。
    \WP_CLI::add_command( 'ys-cache', \YangSheep\Cache\YSCacheCli::class );
    \WP_CLI::add_command( 'ys-cache guard', \YangSheep\Cache\YSCacheGuardCli::class );
}

\YangSheep\Cache\Migration\YSCacheImport::register( __FILE__ );
if ( is_admin() ) {
    \YangSheep\Cache\Admin\YSCacheImportAdmin::register( __FILE__ );
}

$ysCacheTranslations = static function (): void {
    load_plugin_textdomain( 'ys-cache', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
};
if ( did_action( 'init' ) ) {
    $ysCacheTranslations();
} else {
    add_action( 'init', $ysCacheTranslations );
}

add_action( 'plugins_loaded', static function (): void {
    if ( class_exists( '\YangSheep\PluginHubClient\YSPluginHubClient' ) ) {
        \YangSheep\PluginHubClient\YSPluginHubClient::register( [
            'slug'        => 'ys-cache',
            'version'     => YS_CACHE_VERSION,
            'plugin_file' => YS_CACHE_FILE,
            'name'        => 'YS CACHE',
        ] );
    }
}, 5 );

// 語言在網址時，Polylang 在 plugins_loaded 優先序 1 就決定這次請求的語言，比 YSCache::instance() 早：它問了訪客的偏好就記下來。
add_filter( 'pll_preferred_language', [ \YangSheep\Cache\YSCacheIntegrations::class, 'languageAsked' ], PHP_INT_MAX );
add_action( 'pll_home_requested', [ \YangSheep\Cache\YSCacheIntegrations::class, 'polylangHome' ], 10, 0 );

// 記下這次請求產生的每一個 nonce 與它的有效期，快取的壽命依此計算。在這裡掛上，比任何外掛產生 nonce 都早（可覆寫函式在所有外掛載入後
// 才存在）。
if ( ! is_admin() ) {
    add_filter( 'nonce_life', [ \YangSheep\Cache\YSCacheIntegrations::class, 'sawNonce' ], PHP_INT_MAX, 2 );
}

add_action( 'plugins_loaded', [ \YangSheep\Cache\YSCache::class, 'instance' ], 11 );
