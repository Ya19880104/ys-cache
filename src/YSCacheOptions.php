<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/** 手上的 WordPress 選項可能是舊的時，向資料庫重新讀取。 */
final class YSCacheOptions {
    /**
     * 丟掉物件快取裡整批自動載入的選項（alloptions）與這個選項自己的副本，當場重讀。整批裡有每個外掛的選項，也有整個網站的 WP-Cron 排程。
     *
     * 資料庫剛好沒有回應時把原來的放回去，回傳 false。WordPress 分不出「讀不到」和「沒有這個選項」：不放回去的話，這個請求裡不管誰接著排一個
     * 工作，寫的那一刻資料庫又好了，整個網站的排程就只剩那一項。外部物件快取裡是大家共用的一份，丟掉的可能就是舊的，所以不放回去。
     *
     * 不刪「沒有這個選項」的清單（notoptions，見 YSCacheStorage::forgetCachedRecord()），只拿掉讀不到時留下的（forgetFailure()）。
     *
     * @param bool $exists 這個選項一定存在：讀不到就是資料庫沒有回應。
     */
    public static function reload( string $option, bool $exists = false ): bool {
        if ( ! function_exists( 'wp_cache_delete' ) || ! function_exists( 'wp_load_alloptions' ) ) {
            return false;
        }
        $kept = [];
        foreach ( [ 'alloptions', $option ] as $key ) {
            $kept[ $key ] = wp_cache_get( $key, 'options' );
            wp_cache_delete( $key, 'options' );
        }
        if ( wp_load_alloptions() && ( ! $exists || self::found( $option ) ) ) {
            return true;
        }
        if ( ! function_exists( 'wp_using_ext_object_cache' ) || ! wp_using_ext_object_cache() ) {
            foreach ( $kept as $key => $value ) {
                if ( $value !== false && $value !== [] ) {
                    wp_cache_set( $key, $value, 'options' );
                }
            }
        }
        self::forgetFailure();
        return false;
    }

    /** 讀得到這個一定存在的選項。之前讀不到而記成「沒有這個選項」的不算，再查一次；又讀不到時也不留下那一筆。 */
    public static function found( string $option ): bool {
        self::forgetFailure( $option );
        if ( get_option( $option ) !== false ) {
            return true;
        }
        self::forgetFailure( $option );
        return false;
    }

    /**
     * 拿掉 WordPress 讀不到資料庫時留在物件快取裡的（有外部物件快取時，每個請求都看得到）：
     * - 空的整批選項：有這一份，之後讀到的就存不進去（wp_cache_add()），每讀一個選項都要向資料庫讀一次全部。
     * - 記進 notoptions 的這個選項：之後都當成沒有，不再查。
     *
     * 都向共用的那一份重讀才改，手上的可能是舊的：整批選項別的請求可能剛存好；把舊的 notoptions 整份寫回去，別的外掛剛新增的選項就讀不到了。
     */
    private static function forgetFailure( string $option = '' ): void {
        if ( wp_cache_get( 'alloptions', 'options' ) === [] && wp_cache_get( 'alloptions', 'options', true ) === [] ) {
            wp_cache_delete( 'alloptions', 'options' );
        }
        $missing = $option === '' ? [] : wp_cache_get( 'notoptions', 'options', true );
        if ( is_array( $missing ) && isset( $missing[ $option ] ) ) {
            unset( $missing[ $option ] );
            wp_cache_set( 'notoptions', $missing, 'options' );
        }
    }
}
