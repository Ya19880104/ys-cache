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
        // 自動載入的在整批選項裡，其他的單獨存一份。先看大家共用的整批，再查資料庫：反過來的話，別的請求在兩次之間剛存好的會被當成舊的而換掉。
        $all = wp_cache_get( 'alloptions', 'options', true );
        // 共用的那一份被擠掉了，一般的讀取拿到的卻還是手上舊的（手上也沒有時，WordPress 自己會重讀）。
        if ( ! is_array( $all ) && is_array( wp_cache_get( 'alloptions', 'options' ) ) ) {
            $all = self::readAll();
            if ( $all === null ) {
                return false;
            }
            if ( isset( $all[ $option ] ) ) {
                wp_cache_delete( $option, 'options' );
                return true;
            }
        }
        $quiet = $wpdb->suppress_errors();
        $found = $wpdb->query( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option ) );
        $value = $found ? (string) $wpdb->get_var() : null;
        $wpdb->suppress_errors( $quiet );
        if ( $found === false ) {
            return false;
        }
        $loaded = isset( $all[ $option ] );
        if ( $found && ! $loaded ) {
            self::known( $option );
            wp_cache_set( $option, $value, 'options' );
            return true;
        }
        wp_cache_delete( $option, 'options' );
        if ( $loaded && $all[ $option ] !== $value ) {
            // 只換這一項：其他的用這時共用的（同 update_option()），別的請求可能剛存好。
            $all = wp_cache_get( 'alloptions', 'options', true ) ?: $all;
            unset( $all[ $option ] );
            wp_cache_set( 'alloptions', $all + ( $found ? [ $option => $value ] : [] ), 'options' );
        }
        return true;
    }

    /**
     * 外部物件快取滿了，把大家共用的整批自動載入選項擠掉了：向資料庫重讀整批（同 wp_load_alloptions()），讀不到時回傳 null。
     *
     * 不能把手上那一份放回去：那是請求開始時的，別人剛改過的設定會變回舊的。
     */
    private static function readAll(): ?array {
        global $wpdb;
        $autoload = function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : [ 'yes' ];
        $quiet = $wpdb->suppress_errors();
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE autoload IN (" .
            implode( ', ', array_fill( 0, count( $autoload ), '%s' ) ) . ')', $autoload ), ARRAY_A );
        $wpdb->suppress_errors( $quiet );
        // 每個 WordPress 網站都有自動載入的選項：一筆都沒有就是讀不到。查詢沒有送出時，拿到的是上一次查詢的結果。
        if ( ! isset( $rows[0]['option_name'] ) ) {
            return null;
        }
        $all = (array) apply_filters( 'pre_cache_alloptions', array_column( $rows, 'option_value', 'option_name' ) );
        if ( ! wp_cache_add( 'alloptions', $all, 'options' ) ) {
            // 別的請求剛放回去的比較新；有的物件快取則是因為手上有舊的而不放。
            $shared = wp_cache_get( 'alloptions', 'options', true );
            if ( is_array( $shared ) ) {
                return $shared;
            }
            wp_cache_set( 'alloptions', $all, 'options' );
        }
        return $all;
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
        } elseif ( ! is_array( $missing ) && isset( ( (array) wp_cache_get( 'notoptions', 'options' ) )[ $option ] ) ) {
            // 共用的那一份被外部物件快取擠掉了，手上的還記著：丟掉，WordPress 會重新記。
            wp_cache_delete( 'notoptions', 'options' );
        }
    }
}
