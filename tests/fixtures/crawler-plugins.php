<?php
// 測試替身：看出請求者是爬蟲時少輸出內容、卻不標示這一頁不能快取的外掛，由 tests/forms-integrations.php、tests/early-writer.php 與
// tests/delegated-html.php 載入。判斷與外掛原始碼相同（名單只留幾個字）：
// - iubenda（3.5.2 至 3.13.8）：爬蟲與帶著 X-Requested-With 的請求不封鎖追蹤腳本。
// - Cookie Notice：爬蟲看不到同意聲明。新版多了 cn_is_bot 篩選器，WP_CACHE 開啟時一律輸出；2.5.5 以前沒有。
// - Advanced Ads（1.x）「不對機器人顯示廣告」：預設關閉。2.x 改由 AdvancedAds\Utilities\Conditional::is_ua_bot() 判斷，由測試自己定義。
//   2.0 起可以對某些 IP 隱藏廣告：2.0.5 以 get_user_ip_address() 取得 IP，之後的版本改名為 advads_get_user_ip_address()，由測試自己定義。

final class iubendaParser {
    public static function bot_detected(): bool {
        return isset( $_SERVER['HTTP_USER_AGENT'] ) && preg_match( '/bot|crawl|slurp|spider|google|yahoo/i', $_SERVER['HTTP_USER_AGENT'] ) === 1;
    }
}

function iubenda(): object {
    return $GLOBALS['fixture_iubenda'] ??= new class {
        public array $options = [ 'cs' => [ 'parse' => true ] ];
    };
}

final class FixtureNoticeBotDetect {
    public function is_crawler(): bool {
        return preg_match( '/[a-z0-9\-_]*(bot|crawl|spider|fetcher|monitoring)/i', (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ) === 1;
    }
}

function Cookie_Notice(): object {
    return $GLOBALS['fixture_notice'] ??= new class {
        public array $options = [ 'general' => [ 'bot_detection' => true ] ];
        public ?object $bot_detect;
        public function __construct() { $this->bot_detect = new FixtureNoticeBotDetect(); }
    };
}

final class Advanced_Ads {
    public static function get_instance(): self { return new self(); }
    // 沒有 User-Agent 的請求也算機器人。
    public function is_bot() {
        return empty( $_SERVER['HTTP_USER_AGENT'] ) ? true : preg_match( '/bot|spider|crawler/i', $_SERVER['HTTP_USER_AGENT'] );
    }
}

function get_user_ip_address() {
    return $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
}
