<?php
// 測試替身：維護模式、即將推出或全站密碼開著時，仍讓某些 IP 或爬蟲看到一般頁面的外掛，由 tests/forms-integrations.php 載入。
// 放行的判斷與外掛原始碼相同（爬蟲名單只留一個）。WP Maintenance 只有一個函式與兩個選項。

// Password Protected（2.7）：傳回 false 表示這個 IP 不用輸入密碼。
$GLOBALS['Password_Protected'] = new class {
    public function allow_ip_addresses( $bool ) {
        return in_array( $_SERVER['REMOTE_ADDR'] ?? '', explode( "\n", (string) get_option( 'password_protected_allowed_ip_addresses' ) ), true ) ? false : $bool;
    }
};

function fixture_search_engine(): bool {
    return stripos( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 'Googlebot' ) !== false;
}

// LightStart（WP Maintenance Mode 2.4.7 至 2.6.27）。
final class WP_Maintenance_Mode {
    public static function get_instance() { return new self(); }
    public function get_plugin_settings() { return get_option( 'wpmm_settings', [] ); }
    public function check_search_bots() {
        $general = get_option( 'wpmm_settings', [] )['general'] ?? [];
        return ! empty( $general['bypass_bots'] ) && $general['bypass_bots'] === 1 && fixture_search_engine();
    }
}

// Maintenance（4.30 起）：get_options() 只傳回 mtnc-options 的 options 那一層。
final class MTNC {
    public static function getInstance() { return new self(); }
    public function get_options() { return get_option( 'mtnc-options', [] )['options'] ?? []; }
    public function check_referrer() { return fixture_search_engine(); }
}

// Minimal Coming Soon（2.38）。
function csmm_get_options() {
    return array_merge( [ 'status' => '2', 'exclude_se' => '0' ], get_option( 'signals_csmm_options', [] ) );
}
function csmm_check_referrer() { return fixture_search_engine(); }

// WP Maintenance（6.1）。
function wpm_get_ip() { return $_SERVER['REMOTE_ADDR'] ?? ''; }
