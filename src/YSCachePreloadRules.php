<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 「不預載這些頁面」的規則轉換：設定頁存檔（YSCache::preloadRuleList()）與從 WP Rocket 匯入（YSCacheImportSettings）共用，同一條
 * 規則兩邊的結果相同。存下的寫法與排除路徑相同（* 為萬用字元，/path/* 也包括 /path），比對見 YSCachePreload::excluded()。
 * - 錨點（#）不會送到伺服器，去掉。正規式開頭的 ^、結尾的 $ 在這裡多餘，去掉。
 * - 完整網址（https://網站/路徑，前面可以有 ^）只去掉協定與網域。// 開頭（不指定協定）的網址列為語法提醒。
 * - WP Rocket 慣用的 /?(.*)、/??(.*)、/?.*（可有可無的斜線再接任意字元）等於 (.*)：/shop/?(.*) 與 WP Rocket 相同，也包括 /shop
 *   與 /shopping。/?(.+) 的 (.+) 至少要一個字元，WP Rocket 不排除 /shop/ 本身；萬用字元沒辦法表示「至少一個字元」，所以只把
 *   /? 換成 /：/shop/?(.+) 存成 /shop/* 再加上結尾斜線，不含 /shop/，但也不含 WP Rocket 會排除的 /shopping/（多預載幾頁
 *   不影響網站）。
 *   結尾的 /? 去掉：比對本來就接受可有可無的結尾斜線，/blog/?$ 存成 /blog，固定網址結尾沒有斜線時也比對得到。
 * - 含查詢字串的規則略過（query）：開頭就是 ?（例如 ?*、?(.*)，這裡的 ? 不可能是正規式的量詞），? 後面像是參數（name=、&），
 *   或完整網址還帶著 ?。預載只以路徑比對（另外快取的參數也一樣），WP Rocket 比對前同樣先去掉網址的查詢字串，這類規則在兩邊都
 *   比對不到頁面。截成路徑反而範圍更大：/?s=* 會變成首頁，(.*)?add-to-cart=(.*) 會變成全站，?* 補上斜線再存一次會變成 *。
 * - 從 WP Rocket 複製的 (.*) 規則照 WP Rocket 的比對方式，先以 user_trailingslashit() 處理再換成 *：固定網址結尾有斜線時，
 *   /shop/(.*) 成為 /shop/* 再加上結尾斜線，和 WP Rocket 一樣不含 /shop/ 本身（YS CACHE 自己的 /path/* 則包括 /path）。網址沒有
 *   結尾斜線時，比對也像 WP Rocket 補上斜線再比一次（YSCachePreload::excluded()），.html 結尾的網址照樣排除。
 * - regex: 開頭的規則（YSCacheEarlyRequest::regexSource()）原樣存下，不轉換。
 * - 其他正規式語法（\ [ ] { } ( ) | ^ $ + < > ?）照存，但只當成文字比對、不會比對到頁面，存檔時列出來提醒（syntax）。
 *   例外是轉換後 < 不再接空白的規則：下一次存檔會被當成 HTML 標籤刪掉，YSCache::preloadRuleList() 不存，只列在提醒裡。
 */
final class YSCachePreloadRules {
    /**
     * 一條規則轉成存下的寫法。種類：rule（照常存下）、syntax（存下並提醒；會被下一次存檔刪掉的 < 寫法只提醒，見上方說明）、
     * query（略過並提醒）、empty（空白或只有錨點）。
     * 存下的規則每次存檔都會再轉換一次（YSCache::sanitize()），轉換結果再轉換必須不變。一次轉換可能留下下一次才會處理的寫法
     * （((*)) 換成 * 之後剩下 (*)、$ $ 去掉結尾的 $ 後又以 $ 結尾、/?.(.*) 換成 /?* 之後 /? 又接著 *），所以轉換到結果不再
     * 改變為止。
     *
     * @return array{0:string,1:string} [ 種類, 轉換後的規則 ]
     */
    public static function convert( string $line ): array {
        $regex = stripos( ltrim( $line ), 'regex:' ) === 0 ? YSCacheEarlyRequest::regexSource( $line ) : null;
        if ( $regex !== null ) {
            return [ 'rule', 'regex:' . $regex ];
        }
        $result = self::once( $line );
        // 第一次之後每次改變都會縮短規則（結尾斜線最多補一次），一定會停下，次數不超過規則長度（/a.....* 每次少一個點）；上限只是保險。
        for ( $limit = strlen( $line ) + 10; $limit > 0 && ( $result[0] === 'rule' || $result[0] === 'syntax' ); $limit-- ) {
            $next = self::once( $result[1] );
            if ( $next === $result ) {
                break;
            }
            $result = $next;
        }
        return $result;
    }

    /**
     * 轉換一次（convert() 重複到結果不變）。
     *
     * @return array{0:string,1:string} [ 種類, 轉換後的規則 ]
     */
    private static function once( string $line ): array {
        $rule = trim( (string) preg_replace( '~#.*\z~s', '', trim( $line ) ) );
        $rule = (string) preg_replace( '~\A\^~', '', $rule );
        $url = (bool) preg_match( '~\Ahttps?://[^/?#]*~i', $rule, $authority );
        if ( $url ) {
            $rule = substr( $rule, strlen( $authority[0] ) );
            $rule = $rule === '' ? '/' : $rule;
        }
        // 結尾的 $ 在去掉 /? 前後都要去掉（/blog/?$ 與 /a$/? 一次就轉換完成）。
        $rule = trim( (string) preg_replace(
            [ '~\$+\z~', '~/\?\??(?=\(\.\+\))~', '~/\?\??(?=\(\.\*\)|\(\*\)|\.\*|\*)~', '~(?<=.)/\?\??\z~s', '~\A/\?\??\z~', '~\$+\z~' ],
            [ '', '/', '', '', '/', '' ],
            $rule
        ) );
        if ( $rule === '' ) {
            return [ 'empty', '' ];
        }
        if ( $rule[0] === '?' || preg_match( '~\?[^/?#()*=&]+[=&]~', $rule ) || ( $url && str_contains( $rule, '?' ) ) ) {
            return [ 'query', $rule ];
        }
        if ( preg_match( '~\(\.\*\)|\(\.\+\)|\(\*\)|\.\*~', $rule ) ) {
            $rule = user_trailingslashit( $rule );
        }
        $rule = str_replace( [ '(.*)', '(.+)', '(*)', '.*' ], '*', $rule );
        $rule = $rule[0] === '/' || $rule[0] === '*' ? $rule : '/' . $rule;
        return [ preg_match( '~[\\\\\[\]{}()|^$+<>?]|\A//|://~', $rule ) ? 'syntax' : 'rule', $rule ];
    }
}
