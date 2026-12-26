<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/** 手上的 WordPress 選項可能是舊的時，向資料庫重新讀取。 */
final class YSCacheOptions {
    /**
     * 向資料庫重讀一個選項，換掉物件快取裡的。讀到了才換；資料庫沒有回應時什麼都不動，回傳 false。
     *
     * 不能先丟掉、再讓 WordPress 自己重讀。它分不出「讀不到」和「沒有這個選項」：重讀時沒有回應，寫的那一刻資料庫又好了，整個網站的 WP-Cron
     * 排程就只剩剛排的那一項。後台、REST 與 WP-Cron 的請求連不上資料庫時會送出錯誤頁，錯誤頁也要讀選項：手上沒有就又查、又送錯誤頁，直到
     * 資料庫恢復都佔著一個 PHP 行程。
     */
    public static function reload( string $option ): bool {
        global $wpdb;
        $quiet = $wpdb->suppress_errors();
        $found = $wpdb->query( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option ) );
        $value = $found ? (string) $wpdb->get_var() : null;
        $wpdb->suppress_errors( $quiet );
        if ( $found === false ) {
            return false;
        }
        // 自動載入的在整批選項裡，改之前先拿大家共用的那一份（同 update_option()）；其他的單獨存一份。
        $all = wp_cache_get( 'alloptions', 'options', true );
        $loaded = is_array( $all ) && isset( $all[ $option ] );
        if ( $found && ! $loaded ) {
            self::known( $option );
            wp_cache_set( $option, $value, 'options' );
            return true;
        }
        wp_cache_delete( $option, 'options' );
        if ( $loaded && $all[ $option ] !== $value ) {
            unset( $all[ $option ] );
            wp_cache_set( 'alloptions', $all + ( $found ? [ $option => $value ] : [] ), 'options' );
        }
        return true;
    }

    /** 讀得到這個一定存在的選項。之前讀不到而記成「沒有這個選項」的不算，再查一次；又讀不到時也不留下那一筆。 */
    public static function found( string $option ): bool {
        self::known( $option );
        if ( get_option( $option ) !== false ) {
            return true;
        }
        self::known( $option );
        return false;
    }

    /**
     * 從「沒有這個選項」的清單（notoptions）拿掉這一項：WordPress 讀不到資料庫時也會記進去，之後不再查。
     *
     * 不刪整份清單（見 YSCacheStorage::rereadRecord()）。先拿大家共用的那一份再改：把手上舊的整份寫回去，別的外掛剛新增的選項就讀不到了。
     */
    private static function known( string $option ): void {
        $missing = wp_cache_get( 'notoptions', 'options', true );
        if ( is_array( $missing ) && isset( $missing[ $option ] ) ) {
            unset( $missing[ $option ] );
            wp_cache_set( 'notoptions', $missing, 'options' );
        }
    }
}
