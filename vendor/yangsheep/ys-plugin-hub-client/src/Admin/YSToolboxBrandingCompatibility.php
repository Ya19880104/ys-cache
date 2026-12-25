<?php
/**
 * 與 ys-cart-blocksy 1.2.5／1.2.6 內附 Hub client 2.0.8 同名的相容類別。
 *
 * @package YangSheep\PluginHubClient\Admin
 */

namespace YangSheep\PluginHubClient\Admin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * blocksy 內附的 2.0.8 在載入檔守門前做這件事：類別不存在才 require 自己的這支，然後呼叫 register()；
 * 它那一版會在 admin_menu 最後把頂層改成「YS Plugin」。
 *
 * 本版的載入檔先宣告同名類別，blocksy 那一份就不會載入；它呼叫的 register() 轉給 YSToolboxLabelPass，
 * 名稱照「YS 工具箱」。blocksy 先載入時這支不會被用到，由 YSToolboxLabelPass 在它之後改回來。
 */
final class YSToolboxBrandingCompatibility {

    /**
     * blocksy 2.0.8 載入檔呼叫的入口：只註冊名稱校正（重複呼叫不會多註冊）。
     */
    public static function register(): void {
        if ( self::has_label_pass() ) {
            YSToolboxLabelPass::register();
        }
    }

    /**
     * 與 blocksy 2.0.8 同名的公開方法，行為改成名稱校正。
     */
    public static function normalize_label(): void {
        if ( self::has_label_pass() ) {
            YSToolboxLabelPass::apply();
        }
    }

    /**
     * 更新外掛之後的一兩秒，OPcache 可能還在用 2.0.8 的主檔，卻已經載入新的這一支：主檔不知道 YSToolboxLabelPass，
     * 由這裡載入，才不會每個頁面都是找不到類別的致命錯誤。
     */
    private static function has_label_pass(): bool {
        $file = __DIR__ . '/YSToolboxLabelPass.php';
        if ( ! class_exists( YSToolboxLabelPass::class, false ) && file_exists( $file ) ) {
            require_once $file;
        }

        return class_exists( YSToolboxLabelPass::class, false );
    }
}
