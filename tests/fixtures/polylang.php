<?php
/**
 * Polylang 3.9.2 的替身，只有決定這次請求的語言與快取相容的部分。中文是預設語言，英文頁的網址帶 /en/。使用它的測試以路徑（$path）決定情況：
 * - 預設：網址沒有語言、內容也沒有（沒有勾選翻譯的文章類型，例如免費版 Polylang 的 WooCommerce 商品），依訪客的 cookie 或瀏覽器語言決定。
 * - content：語言由內容決定（force_lang = 0），到 wp 優先序 5 才知道這個內容沒有語言。
 * - english：網址寫著語言，不問訪客。
 * - home：隱藏預設語言代碼時的首頁；網址還帶著分頁（/page/2/）時不是「開啟首頁」，直接顯示預設語言。
 * - undetected：沒有開「偵測瀏覽器語言」。
 * - located：另一個外掛也決定偏好的語言（例如依國家）。
 * - domains：每種語言各有網域（force_lang = 3）的首頁，網域決定語言；Polylang Pro 可以同時開著語言偵測。
 * - renamed：網站自己命名語言 cookie（PLL_COOKIE）。
 *
 * Polylang 在 plugins_loaded 1 就決定語言，早於 YSCache::instance()（plugins_loaded 11）：這裡呼叫的是 ys-cache.php 載入時登記的回呼。
 */

define( 'PLL_COOKIE', str_contains( $GLOBALS['path'], 'renamed' ) ? 'site_language' : 'pll_language' );

final class FixturePolylang {
    public array $options;
    public string $language = '';
    private array $listeners;

    public function __construct( private string $path ) {
        $this->options = [ 'force_lang' => $this->is( 'content' ) ? 0 : ( $this->is( 'domains' ) ? 3 : 1 ), 'hide_default' => $this->is( 'home' ), 'browser' => ! $this->is( 'undetected' ) ];
        preg_match_all( '~\badd_(?:filter|action)\(\s*\'(pll_\w+)\',\s*\[\s*\\\\YangSheep\\\\Cache\\\\(\w+)::class,\s*\'(\w+)\'\s*\]~',
            (string) file_get_contents( dirname( __DIR__, 2 ) . '/ys-cache.php' ), $found, PREG_SET_ORDER );
        foreach ( $found as [ , $hook, $class, $method ] ) {
            $this->listeners[ $hook ][] = [ 'YangSheep\\Cache\\' . $class, $method ];
        }
        if ( $this->is( 'located' ) ) {
            $this->listeners['pll_preferred_language'][] = static fn ( $language ) => $language;
        }
        $GLOBALS['wp_filter']['pll_preferred_language'] = (object) [ 'callbacks' => [ 10 => array_map(
            static fn ( $callback ): array => [ 'function' => $callback, 'accepted_args' => 1 ], $this->listeners['pll_preferred_language'] ?? [] ) ] ];
    }

    private function is( string $case ): bool {
        return str_contains( $this->path, $case );
    }

    private function call( string $hook, $value = '' ) {
        foreach ( $this->listeners[ $hook ] ?? [] as $callback ) {
            $value = $callback( $value );
        }
        return $value;
    }

    /** PLL_Choose_Lang：依網址（plugins_loaded 1）或內容（wp 優先序 5）決定這次請求的語言。 */
    public function choose(): void {
        if ( $this->is( 'english' ) ) {
            $this->language = 'en';
            return;
        }
        if ( $this->is( 'home/page/' ) ) {
            $this->language = 'zh';
            return;
        }
        if ( $this->is( 'domains' ) ) {
            $this->language = 'zh';
            $this->call( 'pll_home_requested' );
            return;
        }
        if ( $this->options['hide_default'] && ( isset( $_SERVER['HTTP_REFERER'] ) || ! $this->options['browser'] ) ) {
            // 從網站裡連到首頁，或沒有開語言偵測：直接顯示預設語言，不問訪客的偏好。
            $this->language = 'zh';
        } else {
            $language = $_COOKIE[ PLL_COOKIE ] ?? ( $this->options['browser'] ? strtok( (string) ( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '' ), '-,;' ) : false );
            $language = $this->call( 'pll_preferred_language', $language );
            $this->language = in_array( $language, [ 'zh', 'en' ], true ) ? $language : 'zh';
        }
        if ( $this->is( 'home' ) ) {
            if ( $this->language !== 'zh' ) {
                header( 'Location: /en/', true, 302 );
                exit;
            }
            $this->call( 'pll_home_requested' );
        }
    }

    /** wp 動作：以內容決定語言（優先序 5），替有語言偵測的首頁關掉快取（優先序 10）。 */
    public function wp(): void {
        if ( $this->options['force_lang'] === 0 ) {
            $this->choose();
        }
        $compat = [ PLL_Integrations::instance()->cache_compat, 'do_not_cache_site_home' ];
        if ( $this->options['browser'] && $this->options['hide_default'] && ! in_array( [ 'wp', $compat, 10 ], $GLOBALS['fixture_removed_actions'] ?? [], true ) ) {
            define( 'DONOTCACHEPAGE', true );
            header( 'X-Fixture-Home-Not-Cached: yes' );
        }
    }
}

final class PLL_Integrations {
    public object $cache_compat;

    public static function instance(): self {
        static $instance;
        return $instance ??= new self();
    }

    private function __construct() {
        $this->cache_compat = new class {
            public function do_not_cache_site_home(): void {}
        };
    }
}

function PLL(): FixturePolylang {
    static $polylang;
    return $polylang ??= new FixturePolylang( $GLOBALS['path'] );
}

function pll_default_language( string $field = 'slug' ): string {
    return 'zh';
}

function pll_current_language( string $field = 'slug' ): string|false {
    return PLL()->language === '' ? false : PLL()->language;
}

function pll_languages_list( array $args = [] ): array {
    return ( $args['fields'] ?? 'slug' ) === 'w3c' ? [ 'zh-TW', 'en-US' ] : [ 'zh', 'en' ];
}

if ( PLL()->options['force_lang'] !== 0 ) {
    PLL()->choose();
}
