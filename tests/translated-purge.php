<?php
// TranslatePress SEO Pack 也會翻譯分頁前綴（/de/seite/2/）：這種分頁副本的清除群組是 /de/seite，不在 /de/ 底下，
// 所以清除網址時要另外清掉各網址翻譯後第 2 頁的群組（YSCacheIntegrations::paginationGroupPaths()）。網站自訂的分頁前綴也一樣。

namespace {
    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    define( 'ABSPATH', __DIR__ . '/' );

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
        }
    }

    /** 測試替身：de_DE 是 SEO Pack（加上 /de，翻譯 page 與 slug）；fr_FR 是免費版（只加 /fr）；zh_TW 是預設語言。 */
    final class TestConverter {
        public function get_url_for_language( $language, $url, $tag ) {
            if ( $language === 'de_DE' ) {
                $url = (string) preg_replace( '~^(https://[^/]+)~', '$1/de', $url );
                return str_replace( [ '/page/', '/hello-world/' ], [ '/seite/', '/hallo-welt/' ], $url );
            }
            return $language === 'fr_FR' ? (string) preg_replace( '~^(https://[^/]+)~', '$1/fr', $url ) : $url;
        }
    }

    final class TRP_Translate_Press {
        public static function get_trp_instance(): self {
            return new self();
        }

        public function get_component( $name ) {
            return $name === 'url_converter' ? new TestConverter() : null;
        }
    }

    function get_option( $name, $default = false ) {
        if ( $name === 'home' ) {
            return $GLOBALS['home_option'] ?? $default; // 網站位址（home 選項）：只有 siteBase() 的測試設定，其餘沿用 home_url()。
        }
        return $name === 'trp_settings' ? [ 'publish-languages' => [ 'zh_TW', 'de_DE', 'fr_FR' ], 'trp-multiple-domains' => $GLOBALS['language_domains'] ?? [] ] : $default;
    }

    function wp_parse_url( $url, $component = -1 ) {
        return parse_url( $url, $component );
    }

    function trailingslashit( $value ) {
        return rtrim( (string) $value, '/\\' ) . '/';
    }

    $GLOBALS['wp_rewrite'] = (object) [ 'pagination_base' => 'page' ];
    require dirname( __DIR__ ) . '/src/YSCacheIntegrations.php';

    $paths = YangSheep\Cache\YSCacheIntegrations::paginationGroupPaths( [ 'https://store.example.test/', 'https://store.example.test/category/news/', 'https://store.example.test/shop/?product=1' ] );
    expect_same( [ '/de/seite/', '/de/category/news/seite/' ], $paths,
        'Clear the groups of translated pagination; an untranslated pagination base and query addresses add nothing' );
    // 網站自訂的分頁前綴（pagination_base 改成 seite）：清除群組只去掉 /page/N，原網址與各語言的 …/seite 群組都要清。
    $GLOBALS['wp_rewrite'] = (object) [ 'pagination_base' => 'seite' ];
    expect_same( [ '/category/news/seite/', '/de/category/news/seite/', '/fr/category/news/seite/' ],
        YangSheep\Cache\YSCacheIntegrations::paginationGroupPaths( [ 'https://store.example.test/category/news/' ] ), 'Clear the groups of a custom pagination base' );
    $GLOBALS['wp_rewrite'] = null;
    expect_same( [], YangSheep\Cache\YSCacheIntegrations::paginationGroupPaths( [ 'https://store.example.test/' ] ), 'Without rewrite rules there is no pagination to translate' );

    // 命令列沒有 HTTPS 時 TranslatePress 以 http:// 產生同主機的網址：沿用原網址的 scheme。
    // 別的主機（Multiple Domains 的語言網域）與帶連接埠的網址照 TranslatePress 回傳的寫法。
    $scheme = new class {
        public function get_url_for_language( $language, $url, $tag ) {
            return [ 'de_DE' => 'http://store.example.test/de/hallo/', 'fr_FR' => 'http://fr.example.test/hello/', 'ja' => 'http://store.example.test:8080/ja/hello/' ][ $language ] ?? $url;
        }
    };
    expect_same( [ 'https://store.example.test/de/hallo/', 'http://fr.example.test/hello/', 'http://store.example.test:8080/ja/hello/' ],
        array_map( static fn ( string $language ) => YangSheep\Cache\YSCacheIntegrations::urlForLanguage( $scheme, $language, 'https://store.example.test/hello/' ), [ 'de_DE', 'fr_FR', 'ja' ] ),
        'Keep the scheme of the same host; other hosts and ports stay as TranslatePress returns them' );
    // 網站位址帶連接埠（WP_HOME=https://主機:8443）：同主機、同連接埠的 http:// 網址也沿用原網址的 scheme。
    $port = new class {
        public function get_url_for_language( $language, $url, $tag ) {
            return 'http://store.example.test:8443/de/hallo/';
        }
    };
    expect_same( 'https://store.example.test:8443/de/hallo/', YangSheep\Cache\YSCacheIntegrations::urlForLanguage( $port, 'de_DE', 'https://store.example.test:8443/hello/' ),
        'Keep the scheme of the same host and port' );

    // TranslatePress Multiple Domains：啟用的語言網域（小寫主機名稱），停用或空白的不列入。
    expect_same( [], YangSheep\Cache\YSCacheIntegrations::languageHosts(), 'Without Multiple Domains there are no language hosts' );
    $GLOBALS['language_domains'] = [
        'de_DE' => [ 'enabled' => true, 'domain' => 'https://DE.Example.test' ],
        'fr_FR' => [ 'enabled' => false, 'domain' => 'https://fr.example.test' ],
        'ja'    => [ 'enabled' => true, 'domain' => '' ],
        'it_IT' => [ 'enabled' => '1', 'domain' => 'it.example.test' ],
    ];
    expect_same( [ 'de.example.test', 'it.example.test' ], YangSheep\Cache\YSCacheIntegrations::languageHosts(), 'Enabled language domains of Multiple Domains' );
    unset( $GLOBALS['language_domains'] );

    // 訪客網址：SEO Pack 在 plugins_loaded 把 REQUEST_URI 換回原文 slug。早期讀取器記下的網址優先，
    // 沒有讀取器時用 YS CACHE 載入時記下的網址（快取鍵與「清除此頁」都以訪客的網址為準）。
    require dirname( __DIR__ ) . '/src/YSCache.php';
    $_SERVER['REQUEST_URI'] = '/de/hello-world/';
    expect_same( '/de/hello-world/', YangSheep\Cache\YSCache::visitorUri(), 'Without a recorded address use REQUEST_URI' );
    define( 'YS_CACHE_LOADED_REQUEST_URI', '/de/hallo-welt/?utm_source=news' );
    expect_same( '/de/hallo-welt/?utm_source=news', YangSheep\Cache\YSCache::visitorUri(), 'Without the early reader use the address recorded when YS CACHE loaded' );
    define( 'YS_CACHE_REQUEST_URI', '/de/hallo-welt/' );
    expect_same( '/de/hallo-welt/', YangSheep\Cache\YSCache::visitorUri(), 'The address the early reader recorded wins' );

    // 清除語言網域的網址（$anyPort）：存成 http:// 又帶自訂連接埠時也接受，換成網站本身的網址；網站本身的主機仍嚴格比對協定與連接埠。
    // 有條件地宣告，前面的測試才不會用到這個替身。
    if ( ! function_exists( 'home_url' ) ) {
        function home_url( $path = '' ) {
            return ( $GLOBALS['home_url'] ?? 'https://store.example.test' ) . $path;
        }
    }
    $target = new ReflectionMethod( YangSheep\Cache\YSCache::class, 'pagePurgeTarget' );
    $languages = [ 'de.example.test' ];
    expect_same( [ 'url' => 'https://store.example.test/beispiel-seite/', 'path' => '/beispiel-seite/' ],
        $target->invoke( null, 'http://de.example.test:8080/beispiel-seite/', $languages, true ), 'Accept a language domain saved as http with its own port' );
    expect_same( [ 'url' => 'https://store.example.test/beispiel-seite/', 'path' => '/beispiel-seite/' ],
        $target->invoke( null, 'https://de.example.test:8443/beispiel-seite/', $languages, true ), 'Accept a language domain with its own https port' );
    expect_same( null, $target->invoke( null, 'http://store.example.test:8080/x/', $languages, true ), 'Keep the strict scheme and port check for the site itself' );
    expect_same( null, $target->invoke( null, 'ftp://de.example.test/x/', $languages, true ), 'Only http and https language addresses' );
    expect_same( null, $target->invoke( null, 'http://de.example.test:8080/x/', [], false ), 'A language domain needs the language host list' );

    // 網站的 scheme（siteBase()）：網站位址（home 選項）是 http、網頁由代理以 https 提供時，網站本身主機（不分大小寫）的請求沿用
    // home_url() 的 https。別的主機的請求保留網站本身的 scheme：別名主機的 HTTPS 請求不改網站的 http；Multiple Domains 存成 http://
    // 的語言網域（請求或它觸發的 WP-Cron）裡 home_url() 是語言網域，網站本身仍是 https，清除的也是網站本身的 https 網址。
    $base = new ReflectionMethod( YangSheep\Cache\YSCache::class, 'siteBase' );
    $GLOBALS['home_option'] = 'http://store.example.test';
    $GLOBALS['home_url'] = 'https://STORE.example.test';
    expect_same( [ 'scheme' => 'https', 'host' => 'store.example.test', 'path' => '/' ], $base->invoke( null ), 'Take the https scheme of a request on the site host' );
    $GLOBALS['home_url'] = 'https://alias.example.test';
    expect_same( 'http', $base->invoke( null )['scheme'], 'Keep the site scheme for a request on another host' );
    $GLOBALS['home_option'] = 'https://store.example.test';
    $GLOBALS['home_url'] = 'http://de.example.test';
    expect_same( 'https', $base->invoke( null )['scheme'], 'Keep the https site scheme on a language domain saved as http' );
    expect_same( [ 'url' => 'https://store.example.test/beispiel-seite/', 'path' => '/beispiel-seite/' ],
        $target->invoke( null, 'http://de.example.test/beispiel-seite/', $languages, true ), 'Purge the https site address from a language domain saved as http' );

    // 反方向：網站位址是 http（命令列或 WP-Cron 沒有 HTTPS），背景清除佇列裡是網頁請求（代理提供 https）記下的網址。同一個主機
    // （不分大小寫）、兩邊都沒有指定連接埠時是網站本身的 https 網址；別名主機、任一邊帶連接埠時照舊不接受
    // （連接埠用語言網域那一輪確認：$anyPort 不比對連接埠，只靠這個條件擋下）。
    $GLOBALS['home_option'] = $GLOBALS['home_url'] = 'http://store.example.test';
    expect_same( [ 'url' => 'https://store.example.test/x/', 'path' => '/x/' ], $target->invoke( null, 'https://STORE.example.test/x/' ),
        'Purge the https address of the site host when the site address is http' );
    expect_same( null, $target->invoke( null, 'https://alias.example.test/x/', [ 'alias.example.test' ] ), 'An alias host keeps the strict scheme check' );
    expect_same( null, $target->invoke( null, 'https://store.example.test:8443/x/', $languages, true ), 'An address with a port keeps the strict scheme check' );
    $GLOBALS['home_option'] = $GLOBALS['home_url'] = 'http://store.example.test:8080';
    expect_same( null, $target->invoke( null, 'https://store.example.test/x/', $languages, true ), 'A site address with a port keeps the strict scheme check' );
    unset( $GLOBALS['home_option'], $GLOBALS['home_url'] );

    // 規則欄位（sanitize() 的 lines()）超過 12000 位元組：只留截斷處之前完整的規則行。WordPress 的 wp_check_invalid_utf8() 遇到
    // 無效的 UTF-8 整段回傳空字串（替身照做）：舊版直接截在第 12000 個位元組，切在中文字中間時整個欄位連英文規則都消失。
    // 英文規則 16 + 2 位元組、每條中文規則 31 + 2 位元組（瀏覽器送出 CRLF）：18 + 33 × 363 = 11997，第 12000 個位元組落在
    // 第 364 條中文規則的「商」字中間。單一行就超過上限時截在字元邊界。
    if ( ! function_exists( 'wp_check_invalid_utf8' ) ) {
        function wp_check_invalid_utf8( $text ) {
            return preg_match( '//u', (string) $text ) === 1 ? (string) $text : '';
        }
    }
    if ( ! function_exists( 'wp_strip_all_tags' ) ) {
        function wp_strip_all_tags( $text ) {
            return trim( strip_tags( (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text ) ) );
        }
    }
    $lines = new ReflectionMethod( YangSheep\Cache\YSCache::class, 'lines' );
    $rules = [ '/landing/promo1/', ...array_map( static fn ( int $i ): string => sprintf( '/商品/%03d-中文商品名稱/', $i ), range( 1, 500 ) ) ];
    expect_same( implode( "\r\n", array_slice( $rules, 0, 364 ) ), $lines->invoke( null, implode( "\r\n", $rules ) ),
        'Keep every complete rule line within 12000 bytes instead of emptying the field' );
    expect_same( '/' . str_repeat( '頁', 3999 ), $lines->invoke( null, '/' . str_repeat( '頁', 5000 ) ), 'Cut a single long rule line on a character boundary' );
    // 第二行剛好在第 12000 個位元組結束（下一個位元組是換行）：它是完整的規則行，保留。
    $exact = str_repeat( 'a', 100 ) . "\n/" . str_repeat( 'b', 11898 );
    expect_same( $exact, $lines->invoke( null, $exact . "\n/tail/" ), 'Keep a rule line that ends exactly at the limit' );

    echo "Translated purge checks passed.\n";
}
