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
            return [ 'url_converter' => $GLOBALS['converter'] ?? new TestConverter(), 'settings' => $GLOBALS['trp_settings_component'] ?? null ][ $name ] ?? null;
        }
    }

    function get_option( $name, $default = false ) {
        if ( $name === 'home' ) {
            return $GLOBALS['home_option'] ?? $default; // 網站位址（home 選項）：只有 siteBase() 的測試設定，其餘沿用 home_url()。
        }
        if ( $name === 'trp_advanced_settings' ) {
            return $GLOBALS['trp_advanced'] ?? $default;
        }
        return $name === 'trp_settings' ? ( $GLOBALS['trp_extra'] ?? [] ) + [ 'publish-languages' => [ 'zh_TW', 'de_DE', 'fr_FR' ], 'trp-multiple-domains' => $GLOBALS['language_domains'] ?? [] ] : $default;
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

    // 固定網址結尾沒有斜線的網站（/%postname%）：TranslatePress 替各語言的網址一律補上結尾斜線，網站再把它轉址到沒有斜線的網址。
    // 預載要排入、CDN 要清除的是轉址後的網址；各語言的首頁本來就有斜線。
    $slashes = new class {
        public function get_url_for_language( $language, $url, $tag ) {
            [ $address, $query ] = array_pad( explode( '?', $url, 2 ), 2, '' );
            return rtrim( (string) preg_replace( '~^(https://[^/]+(?:/blog)?)~', '$1/en', $address ), '/' ) . '/' . ( $query === '' ? '' : '?' . $query );
        }
    };
    $variants = static fn ( array $urls ): array => array_map( static fn ( string $url ) => YangSheep\Cache\YSCacheIntegrations::urlForLanguage( $slashes, 'en_US', $url ), $urls );
    $GLOBALS['home_option'] = 'https://store.example.test';
    $GLOBALS['wp_rewrite'] = (object) [ 'pagination_base' => 'page', 'use_trailing_slashes' => false ];
    expect_same( [ 'https://store.example.test/en/about', 'https://store.example.test/en/news/a.html', 'https://store.example.test/en/about?product=1' ],
        $variants( [ 'https://store.example.test/about', 'https://store.example.test/news/a.html', 'https://store.example.test/about?product=1' ] ),
        'A site without trailing slashes gets translated addresses without them' );
    expect_same( [ 'https://store.example.test/en/', 'https://store.example.test/en/', 'https://store.example.test/en/feed/' ],
        $variants( [ 'https://store.example.test/', 'https://store.example.test', 'https://store.example.test/feed/' ] ),
        'The home page of a language and an address that already ends with a slash keep it' );
    $GLOBALS['home_option'] = 'https://store.example.test/blog';
    expect_same( [ 'https://store.example.test/blog/en/', 'https://store.example.test/blog/en/about' ],
        $variants( [ 'https://store.example.test/blog', 'https://store.example.test/blog/about' ] ), 'The home page of a site in a subdirectory keeps its slash' );
    $GLOBALS['home_option'] = 'https://store.example.test';
    $GLOBALS['wp_rewrite']->use_trailing_slashes = true;
    expect_same( [ 'https://store.example.test/en/about/' ], $variants( [ 'https://store.example.test/about' ] ), 'A site with trailing slashes keeps the address of TranslatePress' );
    $GLOBALS['wp_rewrite'] = null;
    expect_same( [ 'https://store.example.test/en/about/' ], $variants( [ 'https://store.example.test/about' ] ), 'Without rewrite rules the address stays as TranslatePress returns it' );
    unset( $GLOBALS['home_option'] );

    // TranslatePress 停用後「不翻譯某些路徑」的設定仍留在資料庫，判斷它的函式已經不在：當成沒有這項設定。
    $GLOBALS['trp_advanced'] = [ 'translateable_content' => [ 'option' => 'include', 'paths' => '/about/' ] ];
    expect_same( null, YangSheep\Cache\YSCacheIntegrations::plainAddress( 'https://store.example.test/hello/' ), 'Ignore path rules left behind by a deactivated TranslatePress' );
    unset( $GLOBALS['trp_advanced'] );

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
    require dirname( __DIR__ ) . '/src/YSCachePreloadRules.php';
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
    // 其他外掛給的網址（YSCache::ownAddress()）：啟用的語言網域是本站的頁面，照給的寫法清除（CDN 上的副本在那個網域）；停用的不是。
    $GLOBALS['wpdb'] = new class {
        public string $prefix = 'wp_';
        public function get_var( string $query ): string {
            return '{"auto_detect":false}';
        }
    };
    require dirname( __DIR__ ) . '/src/Database/YSCacheSettingsRepo.php';
    $GLOBALS['language_domains'] = [ 'de_DE' => [ 'enabled' => true, 'domain' => 'https://de.example.test' ], 'fr_FR' => [ 'enabled' => false, 'domain' => 'https://fr.example.test' ] ];
    expect_same( [ 'https://de.example.test/beispiel-seite/', null, 'https://store.example.test/x/' ],
        array_map( [ YangSheep\Cache\YSCache::class, 'ownAddress' ], [ 'https://de.example.test/beispiel-seite/', 'https://fr.example.test/x/', 'https://store.example.test/x/' ] ),
        'An address on an enabled language domain belongs to the site' );
    unset( $GLOBALS['language_domains'], $GLOBALS['wpdb'] );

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

    // 設定頁存檔時規則欄位超過 12000 位元組就不存：中文規則約 4000 字就超過，lines() 會丟掉尾端的規則。
    $oversized = [ YangSheep\Cache\YSCache::class, 'oversizedRules' ];
    expect_same( false, $oversized( [ 'exclude_paths' => str_repeat( '頁', 4000 ), 'assets' => [ 'js_excludes' => str_repeat( 'a', 12000 ) ] ] ),
        'Accept rule lists of up to 12000 bytes' );
    foreach ( [ 'ignore_params', 'cache_query_params', 'ttl_paths', 'public_cf7_paths', 'always_purge' ] as $key ) {
        expect_same( true, $oversized( [ $key => '/' . str_repeat( '頁', 4000 ) ] ), 'Refuse a ' . $key . ' list over 12000 bytes' );
    }
    foreach ( [ 'exclude_paths', 'exclude_cookies', 'exclude_agents', 'preload_exclude' ] as $key ) {
        expect_same( [ false, true ], [ $oversized( [ $key => str_repeat( '頁', 16000 ) ] ), $oversized( [ $key => '/' . str_repeat( '頁', 16000 ) ] ) ], 'Refuse a ' . $key . ' list over 48000 bytes' );
    }
    foreach ( [ 'css_excludes', 'js_excludes', 'js_defer_include' ] as $key ) {
        expect_same( true, $oversized( [ 'assets' => [ $key => str_repeat( 'a', 12001 ) ] ] ), 'Refuse a ' . $key . ' list over 12000 bytes' );
    }
    expect_same( true, $oversized( [ 'ttl_paths' => [ str_repeat( 'b', 6000 ), str_repeat( 'c', 6000 ) ] ] ), 'Count a rule list sent as lines' );
    expect_same( false, $oversized( [ 'exclude_paths' => 123456, 'assets' => 'x' ] ), 'Ignore values that are not rule lists' );

    // 「不預載這些頁面」（preloadRuleList()）：完整網址只去掉協定與網域、錨點去掉；含查詢字串的規則略過（截成路徑會變成更大的
    // 範圍：/?s=* 變成首頁、(.*)?add-to-cart= 變成全站）；WP Rocket 的 (.*) 照 WP Rocket 先補結尾斜線再換成 *（/author/(.*) 不含
    // /author/ 本身）；正規式的 ^、$ 與結尾的 /? 去掉；其他正規式語法照存並列出來提醒。
    if ( ! function_exists( 'user_trailingslashit' ) ) {
        function user_trailingslashit( $url ) {
            return ( $GLOBALS['trailing_slashes'] ?? true ) ? rtrim( (string) $url, '/\\' ) . '/' : rtrim( (string) $url, '/\\' );
        }
    }
    $preloadRules = [ YangSheep\Cache\YSCache::class, 'preloadRuleList' ];
    expect_same( [
        'rules' => [ '/author/*/', '*/feed/', '/shop/*/', '/', '/sample-page/', '/category/*/', '/tag/(one|two)/', '/blog/.+', '/landing', '/about/*', '/file*/' ],
        'query' => [ '/?s=*', '/(.*)?add-to-cart=(.*)', '*?orderby=*', 'https://store.example.test/shop/?orderby=price' ],
        'syntax' => [ '/tag/(one|two)/', '/blog/.+' ],
    ], $preloadRules( implode( "\r\n", [ '/author/(.*)', '(.*)/feed/', 'https://store.example.test/shop/(.*)', 'https://store.example.test', '/sample-page/#top',
        '^/category/(.*)$', '/?s=*', '/(.*)?add-to-cart=(.*)', '*?orderby=*', 'https://store.example.test/shop/?orderby=price', '/tag/(one|two)/', '/blog/.+',
        'landing', '/about/*', '/author/(.*)', '/category/(.*)/?$', '/file.(.*)' ] ) ), 'Convert preload exclusions, skip query rules and list unsupported syntax' );
    // WP Rocket 的 /?(.*)、/??(.*)、/?.*（WooCommerce 的 /checkout/??(.*) 也是）是「斜線可有可無再接任意字元」，等於 (.*)，不是
    // 查詢字串；結尾的 /? 整個去掉（/blog/?$ 存成 /blog，固定網址結尾沒有斜線時也比對得到 /blog）。只有 ? 後面像參數（name=、&）
    // 或完整網址帶著 ? 時才是查詢字串，其他的 ? 照存並提醒。^https://… 與 https://… 相同；// 開頭的網址列入提醒。
    expect_same( [
        'rules' => [ '/shop*/', '/checkout*/', '/blog', '/feed', '/', '/sample-page*/', '/products?/*/', '/landing/', '//cdn.example/x/', '/colou?r/' ],
        'query' => [ 'https://store.example.test/page?x', '/q?a&b' ],
        'syntax' => [ '/products?/*/', '//cdn.example/x/', '/colou?r/' ],
    ], $preloadRules( implode( "\n", [ '/shop/?(.*)', '/checkout/??(.*)', '/blog/?$', '/feed/?', '/?', '/sample-page/?.*', '/products?/(.*)',
        '^https://store.example.test/landing/', '//cdn.example/x/', '/colou?r/', 'https://store.example.test/page?x', '/q?a&b' ] ) ),
        'Read a ? quantifier as a regular expression and a query string only when it has parameters' );
    // 存下的規則再存一次不變（設定頁沒有送出這個欄位時，存檔會再整理一次原本的值）。
    $stored = implode( "\n", $preloadRules( "/author/(.*)\n/file.(.*)\n^/category/(.*)$\n/blog/.+\n/shop/?(.*)\n/blog/?$\n/products?/(.*)\n/?(.*)" )['rules'] );
    expect_same( $stored, implode( "\n", $preloadRules( $stored )['rules'] ), 'Converting stored preload exclusions again changes nothing' );
    // 以 ? 開頭的規則是查詢字串，略過並提醒。舊版補上開頭斜線存成語法提醒 /?*，下一次存檔把 /? 當成「可有可無的斜線」去掉，
    // 變成比對全站的 *：所有頁面都不再預載，也不再提醒。
    expect_same( [ 'rules' => [], 'query' => [ '?*', '?(.*)', '?.*', '??(.*)', '?', '?(.+)', '^?*' ], 'syntax' => [] ],
        $preloadRules( "?*\n?(.*)\n?.*\n??(.*)\n?\n?(.+)\n^?*" ), 'Skip rules that start with a query string' );
    // WP Rocket 的 /shop/?(.+)：(.+) 至少要一個字元，不排除 /shop/ 本身。只把 /? 換成 /，與 /shop/(.+) 相同。
    expect_same( [ '/shop/*/', '/*/' ], $preloadRules( "/shop/?(.+)\n/shop/??(.+)\n/shop/(.+)\n/?(.+)" )['rules'],
        'A WP Rocket /?(.+) rule keeps the page itself' );
    require_once dirname( __DIR__ ) . '/src/YSCachePreload.php';
    $excluded = [ YangSheep\Cache\YSCachePreload::class, 'excluded' ];
    expect_same( [ false, true, true ], [ $excluded( '/shop/*/', '/shop/' ), $excluded( '/shop/*/', '/shop/x/' ), $excluded( '/shop/*/', '/shop/page/2/' ) ],
        'The converted /shop/?(.+) rule skips the shop children but not the shop page' );
    // 每一條存下的規則（包括語法提醒）再轉換一次結果不變：存檔都會把已存的值再轉換一次（YSCache::sanitize()）。
    $samples = [ '/author/(.*)', '(.*)/feed/', 'https://store.example.test/shop/(.*)', 'https://store.example.test', '/sample-page/#top', '^/category/(.*)$',
        '/tag/(one|two)/', '/blog/.+', 'landing', '/about/*', '/category/(.*)/?$', '/file.(.*)', '/shop/?(.*)', '/checkout/??(.*)', '/blog/?$', '/feed/?',
        '/?', '/sample-page/?.*', '/products?/(.*)', '^https://store.example.test/landing/', '//cdn.example/x/', '/colou?r/', '/?(.*)', '/?*', '/shop/?(.+)',
        '/shop/??(.+)', '/?(.+)', '/a$$', '/blog/?$$', '$/?', '/a$/?', '/?$', '*?*', '/*?*', '/shop??(.+)', '/x/?(*)', '/x(.+)/?', '((.*))', '/\\d+/', '/[a-z]+/(.*)$',
        '/?.(.*)', '((*))', '/feed..*', '(.*)$/', '(.*)/?/', '$ $' ];
    foreach ( [ true, false ] as $trailing ) {
        $GLOBALS['trailing_slashes'] = $trailing;
        foreach ( $samples as $sample ) {
            [ $kind, $rule ] = YangSheep\Cache\YSCachePreloadRules::convert( $sample );
            if ( $kind === 'rule' || $kind === 'syntax' ) {
                expect_same( [ $kind, $rule ], YangSheep\Cache\YSCachePreloadRules::convert( $rule ),
                    'Converting the stored rule for ' . $sample . ' again changes nothing' . ( $trailing ? '' : ' without trailing slashes' ) );
            }
        }
    }
    // 一次轉換留下下一次才會處理的寫法時，轉換到不再改變為止：存下的就是最後的結果（舊版第一次存成語法提醒 /?*/，下一次存檔
    // 變成比對全站的 */，所有頁面都不再預載）。
    $GLOBALS['trailing_slashes'] = true;
    expect_same( [ [ 'rule', '*/' ], [ 'rule', '/*/' ], [ 'rule', '/feed*/' ], [ 'rule', '/' ], [ 'rule', '/a*/' ] ],
        array_map( [ YangSheep\Cache\YSCachePreloadRules::class, 'convert' ], [ '/?.(.*)', '((*))', '/feed..*', '$ $', '/a' . str_repeat( '.', 30 ) . '*' ] ),
        'Convert a rule until it no longer changes' );
    $GLOBALS['trailing_slashes'] = false;
    expect_same( [ [ 'rule', '*' ], [ 'rule', '*' ] ], array_map( [ YangSheep\Cache\YSCachePreloadRules::class, 'convert' ], [ '(.*)$/', '(.*)/?/' ] ),
        'Convert a rule until it no longer changes without trailing slashes' );
    // 各種寫法最多四段的所有組合：存下的規則（包括語法提醒）再轉換一次都不變，兩種結尾斜線設定都檢查。
    $pieces = [ '/', '?', '??', '$', '^', '(.*)', '(.+)', '(*)', '.*', '*', '.', '(', ')', '\\', ' ', 'a', '+' ];
    $unstable = [];
    foreach ( [ true, false ] as $trailing ) {
        $GLOBALS['trailing_slashes'] = $trailing;
        $level = [ '' ];
        for ( $length = 1; $length <= 4; $length++ ) {
            $next = [];
            foreach ( $level as $prefix ) {
                foreach ( $pieces as $piece ) {
                    $sample = $next[] = $prefix . $piece;
                    [ $kind, $rule ] = YangSheep\Cache\YSCachePreloadRules::convert( $sample );
                    if ( ( $kind === 'rule' || $kind === 'syntax' ) && YangSheep\Cache\YSCachePreloadRules::convert( $rule ) !== [ $kind, $rule ] ) {
                        $unstable[] = $sample . ( $trailing ? '' : ' without trailing slashes' );
                    }
                }
            }
            $level = $next;
        }
    }
    expect_same( [], array_slice( $unstable, 0, 10 ), 'Every stored rule built from up to four pieces converts to itself again' );
    // 整條存檔流程（lines() 的 wp_strip_all_tags() 加上轉換）再存一次也不變。轉換後 < 不再接空白的規則（補上結尾斜線成為 </，
    // 或 < 成了最後一個字元）不存下，只列在語法提醒裡：否則下一次存檔 *</ 變成 *（整站都不預載），多行時連同後面的規則一起刪掉。
    $GLOBALS['trailing_slashes'] = true;
    expect_same( [ 'rules' => [ '/members/*/', '/other/' ], 'query' => [], 'syntax' => [ '/blog/*</' ] ], $preloadRules( "/members/(.*)\n/blog/(.*)<\n/other/" ),
        'Skip a rule that the next save would cut as a tag, and keep the rules after it' );
    expect_same( [ [ [], [ '*</' ] ], [ [], [ '/<' ] ], [ [], [ '/blog/<' ] ] ],
        array_map( static fn ( string $line ): array => [ $preloadRules( $line )['rules'], $preloadRules( $line )['syntax'] ], [ '(.*)< ', '< ', '/blog/< $' ] ),
        'Do not store rules that the next save would turn into *, / or /blog/' );
    expect_same( [ [ '/a< b/' ], [ '/a< b/' ] ], [ $preloadRules( '/a< b/' )['rules'], $preloadRules( '/a< b/' )['syntax'] ], 'Keep a rule whose < is followed by a space, with a warning' );
    $pieces = [ '/', '?', '$', '(.*)', '.*', '*', '<', '>', '< ', "<\n", "\n", ' ', 'a', '#', '(' ];
    $unstable = [];
    foreach ( [ true, false ] as $trailing ) {
        $GLOBALS['trailing_slashes'] = $trailing;
        $level = [ '' ];
        for ( $length = 1; $length <= 4; $length++ ) {
            $next = [];
            foreach ( $level as $prefix ) {
                foreach ( $pieces as $piece ) {
                    $sample = $next[] = $prefix . $piece;
                    $stored = $preloadRules( $sample )['rules'];
                    if ( $preloadRules( implode( "\n", $stored ) )['rules'] !== $stored ) {
                        $unstable[] = json_encode( $sample ) . ( $trailing ? '' : ' without trailing slashes' );
                    }
                }
            }
            $level = $next;
        }
    }
    expect_same( [], array_slice( $unstable, 0, 10 ), 'Saving the stored preload exclusions again changes nothing' );
    // 結尾不帶斜線的固定網址：user_trailingslashit() 不加斜線，/shop/(.*) 照舊是 /shop/*。
    $GLOBALS['trailing_slashes'] = false;
    expect_same( [ '/shop/*', '*/feed', '/shop*', '/blog' ], $preloadRules( "/shop/(.*)\n(.*)/feed/\n/shop/?(.*)\n/blog/?$" )['rules'],
        'Without trailing slashes WP Rocket rules keep no trailing slash' );
    unset( $GLOBALS['trailing_slashes'] );
    expect_same( [ 'rules' => [], 'query' => [], 'syntax' => [] ], $preloadRules( null ), 'No preload exclusions' );

    // 設定頁的規則欄位不用 maxlength：它以字元計，瀏覽器會把超過的貼上內容默默截掉（純英數時看不出超過，還可能留下半條規則）。
    // 上限以位元組放在 data-max-bytes，由設定頁的 JS 驗證並在欄位旁提示。
    $template = (string) file_get_contents( dirname( __DIR__ ) . '/templates/admin/settings.php' );
    $script = (string) file_get_contents( dirname( __DIR__ ) . '/assets/js/ys-cache-admin.js' );
    expect_same( 0, substr_count( $template, 'maxlength' ), 'Rule fields have no maxlength that silently cuts a long paste' );
    // 比對整個元素：屬性裡的 PHP 結束標記也有 >。
    preg_match_all( '~<textarea\b.*?</textarea>~s', $template, $areas );
    expect_same( 11, count( $areas[0] ), 'Find every textarea on the settings page' );
    $unlimited = array_values( array_filter( $areas[0], static fn ( string $tag ): bool => ! str_contains( $tag, 'data-max-bytes="' ) ) );
    expect_same( 1, count( $unlimited ), 'Every rule field carries its byte limit' );
    // 三個排除欄位在同一個迴圈裡，連同「不預載這些頁面」是 48000，與 YSCache::EXCLUSION_BYTES 相同；其他是 12000。
    $longer = array_values( array_filter( $areas[0], static fn ( string $tag ): bool => str_contains( $tag, 'data-max-bytes="' . YangSheep\Cache\YSCache::EXCLUSION_BYTES . '"' ) ) );
    expect_same( [ 2, true, true, 8 ], [ count( $longer ), str_contains( $longer[0] ?? '', 'name="preload_exclude"' ), str_contains( $longer[1] ?? '', 'name="<?php echo esc_attr( $key ); ?>"' ),
        substr_count( implode( '', $areas[0] ), 'data-max-bytes="' . YangSheep\Cache\YSCache::RULE_BYTES . '"' ) ], 'Exclusion fields accept longer lists than the others' );
    expect_same( true, str_contains( $unlimited[0] ?? '', 'name="alias_hosts"' ), 'Only the alias host list has no byte limit' );
    expect_same( true, str_contains( $script, "querySelectorAll('textarea[data-max-bytes]')" ) && str_contains( $script, 'oversized.reportValidity()' )
        && str_contains( $script, 'setCustomValidity(valid' ), 'The settings page checks the byte limit and reports it next to the field' );
    // 兩個分頁的欄位同時超過時，只切到第一個欄位的分頁：再切到後面的分頁會把第一個欄位藏起來，瀏覽器無法聚焦提示。
    // 後面藏在其他分頁的欄位取消預設處理（Chrome 才不會記錄無法聚焦的錯誤），第一個欄位與看得到的欄位不取消，瀏覽器照常提示。
    $invalidListener = preg_match( "~addEventListener\('invalid', \(event\) => \{(.*?)\}, true\);~s", $script, $listener ) ? $listener[1] : '';
    expect_same( true, (bool) preg_match( "~^\s*if \(invalidHandled\) \{\s*if \(!event\.target\.getClientRects\(\)\.length\) event\.preventDefault\(\);\s*return;\s*\}\s*invalidHandled = true;~", $invalidListener ),
        'An invalid event switches tabs only for the first invalid field and silences later hidden ones' );
    expect_same( 1, substr_count( $invalidListener, 'preventDefault' ), 'The first invalid field keeps the browser report' );
    // 整份設定的上限大於所有規則欄位都填到上限的大小（瀏覽器的 JSON.stringify 不跳脫中文與 /，wp_magic_quotes() 再加反斜線）：
    // 每個欄位都合法時，整份設定不會被當成格式錯誤。
    $admin = (string) file_get_contents( dirname( __DIR__ ) . '/src/Admin/YSCacheAdmin.php' );
    $limit = preg_match( "~postedObject\( 'settings', ([0-9]+) \)~", $admin, $found ) ? (int) $found[1] : 0;
    $fullRules = '';
    while ( strlen( $fullRules ) < 47990 ) {
        $fullRules .= '/商品/"引號"\\反斜線/' . "\n";
    }
    $longRules = substr( $fullRules, 0, 47990 );
    $fullRules = substr( $fullRules, 0, 11990 );
    $posted = addslashes( (string) json_encode( array_fill_keys( [ 'always_purge', 'ignore_params', 'cache_query_params', 'ttl_paths', 'public_cf7_paths' ], $fullRules ) +
        array_fill_keys( [ 'exclude_paths', 'exclude_cookies', 'exclude_agents', 'preload_exclude' ], $longRules ) + [ 'assets' => array_fill_keys( [ 'css_excludes', 'js_excludes', 'js_defer_include' ], $fullRules ) ],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
    expect_same( true, strlen( $posted ) + 50000 < $limit && ( 8 * 12000 + 4 * 48000 ) * 4 < $limit, 'The settings request limit fits every rule field at its byte limit' );

    // 設定頁顯示預載存下的網址：例子截在 300 位元組，可能切在百分比編碼或中文字的位元組中間，去掉殘缺的部分再解碼顯示；
    // 中間有無效的位元組時顯示原本的編碼。結果一定是有效的 UTF-8，整段說明才不會被 esc_html() 換成空白。
    require_once dirname( __DIR__ ) . '/src/Admin/YSCacheAdmin.php';
    $display = [ YangSheep\Cache\Admin\YSCacheAdmin::class, 'displayPath' ];
    $example = '/?portfolio=' . strtolower( rawurlencode( '手工冷製皂禮盒' ) );
    expect_same( '/?portfolio=手工冷製皂禮盒', $display( $example ), 'Show a stored example decoded' );
    foreach ( [ 1, 2, 3, 4, 5, 6 ] as $cut ) {
        expect_same( '/?portfolio=手工冷製皂禮', $display( substr( $example, 0, -$cut ) ), 'Drop the incomplete last character of an example cut ' . $cut . ' bytes short' );
    }
    expect_same( '/?portfolio=手工冷製皂禮', $display( substr( $example, 0, -7 ) ), 'Keep the last complete character of an example cut 7 bytes short' );
    expect_same( '/x/😀', $display( '/x/%F0%9F%98%80' ), 'Keep a complete four-byte character' );
    expect_same( '/x/', $display( '/x/%F0%9F%98' ), 'Drop an incomplete four-byte character' );
    expect_same( '/a%ffb/', $display( '/a%ffb/' ), 'Show the encoded address when an invalid byte sits in the middle' );
    expect_same( '/ab/', $display( "/a\xffb/" ), 'Keep only visible ASCII of a raw address with an invalid byte' );

    // 設定頁的說明句子以可翻譯的分隔接起來（YSCacheAdmin::sentences()，中文翻成不加空白）：不直接印半形空白，中文的句號後面
    // 才不會多一個空格。預載狀態區塊抽到 YSCacheAdmin::preloadStatusHtml() 與自動更新共用，兩處一起檢查。
    expect_same( [ 0, 3, 2 ], [
        preg_match_all( "~echo\s+'\s+'|,\s*'\s+',|\?\s*'\s+'\s*:~", $template ),
        substr_count( $template, 'YangSheep\Cache\Admin\YSCacheAdmin::sentences( ' ),
        substr_count( $admin, 'self::sentences( $paceSentences )' ) + substr_count( $admin, 'echo esc_html( self::sentences( [' ),
    ], 'The settings page joins sentences with the translatable separator' );
    // 中文以 languages/ys-cache-zh_TW.po 的譯文檢查（只讀單行的條目，夠這裡用）。
    preg_match_all( '~^(?:msgctxt "((?:[^"\\\\]|\\\\.)*)"\n)?msgid "((?:[^"\\\\]|\\\\.)+)"\nmsgstr "((?:[^"\\\\]|\\\\.)*)"$~m',
        (string) file_get_contents( dirname( __DIR__ ) . '/languages/ys-cache-zh_TW.po' ), $poEntries, PREG_SET_ORDER );
    foreach ( $poEntries as $poEntry ) {
        $GLOBALS['fixture_po'][ $poEntry[1] . "\x04" . stripcslashes( $poEntry[2] ) ] = stripcslashes( $poEntry[3] );
    }
    if ( ! function_exists( '_x' ) ) {
        function _x( $text, $context, $domain = 'default' ) {
            return ( $GLOBALS['fixture_locale'] ?? '' ) === 'zh_TW' ? ( $GLOBALS['fixture_po'][ $context . "\x04" . $text ] ?? $text ) : $text;
        }
    }
    if ( ! function_exists( '__' ) ) {
        function __( $text, $domain = 'default' ) {
            return _x( $text, '' );
        }
    }
    $GLOBALS['fixture_locale'] = 'zh_TW';
    expect_same( '上次出現：2026-12-12 10:00。這則提醒在最後一次出現三天後消失。', YangSheep\Cache\Admin\YSCacheAdmin::sentences( [ '上次出現：2026-12-12 10:00。', '這則提醒在最後一次出現三天後消失。' ] ),
        'Chinese sentences are joined without a space' );
    unset( $GLOBALS['fixture_locale'] );
    expect_same( 'One. Two. Three.', YangSheep\Cache\Admin\YSCacheAdmin::sentences( [ 'One.', 'Two.', 'Three.' ] ), 'English sentences are joined with a space' );

    // 設定頁的「上次預載錯誤」（YSCacheAdmin::preloadError()）：依預載記下的欄位組出翻譯後的說明，路徑解碼、裝置與原因都翻譯，
    // 原因與冷卻清單相同；PixelYourSite 讓預載暫停時說明原因；舊版只記下英文說明時照原樣顯示。
    expect_same( 0, substr_count( $template . $admin, "preloadStatus['last_error']" ), 'The settings page does not print the English error itself' );
    expect_same( [ 1, 1 ], [
        substr_count( $template, 'YangSheep\Cache\Admin\YSCacheAdmin::preloadStatusHtml( ' ),
        substr_count( $admin, 'self::preloadError( $preloadStatus )' ),
    ], 'The settings page shows the translated error' );
    $preloadError = [ YangSheep\Cache\Admin\YSCacheAdmin::class, 'preloadError' ];
    $refused = [ 'last_error' => '/tag/%e7%a6%ae%e7%9b%92/ (phone): HTTP 200, not cached',
        'last_failure' => [ 'reason' => 'request', 'path' => '/tag/%e7%a6%ae%e7%9b%92/', 'device' => 'm', 'status' => 200, 'error' => '' ] ];
    $offline = [ 'last_error' => '/e1/ (desktop): cURL error 7: Failed to connect',
        'last_failure' => [ 'reason' => 'request', 'path' => '/e1/', 'device' => 'd', 'status' => 0, 'error' => 'cURL error 7: Failed to connect' ] ];
    $busy = [ 'last_error' => '/x/ (desktop): HTTP 503', 'last_failure' => [ 'reason' => 'request', 'path' => '/x/', 'device' => 'd', 'status' => 503, 'error' => '' ] ];
    $silent = [ 'last_error' => '/x/ (phone): request failed', 'last_failure' => [ 'reason' => 'request', 'path' => '/x/', 'device' => 'm', 'status' => 0, 'error' => '' ] ];
    $paused = [ 'last_error' => 'Paused: PixelYourSite sends server events while rendering', 'last_failure' => [ 'reason' => 'pixelyoursite' ] ];
    $legacy = [ 'last_error' => '/x/ (phone): HTTP 200, not cached', 'last_failure' => null ];
    $cases = [ $refused, $offline, $busy, $silent, $paused, $legacy, [ 'last_error' => '', 'last_failure' => null ], [] ];
    expect_same( [
        'Last preload error: /tag/禮盒/ (phone) was rendered but not cached: it is excluded, or the page carries visitor-specific content',
        'Last preload error: /e1/ (desktop) did not respond: cURL error 7: Failed to connect',
        'Last preload error: /x/ (desktop) answered HTTP 503',
        'Last preload error: /x/ (phone) did not respond',
        'Preload is paused: PixelYourSite sends server events while rendering, so preloading would record fake visits. Pages are still cached when visitors open them.',
        'Last preload error: /x/ (phone): HTTP 200, not cached',
        '',
        '',
    ], array_map( $preloadError, $cases ), 'Describe the last preload error in English' );
    $GLOBALS['fixture_locale'] = 'zh_TW';
    $zh = array_map( $preloadError, $cases );
    unset( $GLOBALS['fixture_locale'] );
    expect_same( [
        '上次預載錯誤：/tag/禮盒/（手機）有回應但未寫入快取：被排除，或頁面含有訪客專屬的內容',
        '上次預載錯誤：/e1/（桌機）沒有回應：cURL error 7: Failed to connect',
        '上次預載錯誤：/x/（桌機）回應 HTTP 503',
        '上次預載錯誤：/x/（手機）沒有回應',
        '預載已暫停：PixelYourSite 會在產生頁面時送出伺服器事件，預載會因此記下假的造訪。訪客開啟的頁面仍會照常快取。',
        '上次預載錯誤：/x/ (phone): HTTP 200, not cached',
        '',
        '',
    ], $zh, 'Describe the last preload error in Chinese' );

    // PixelYourSite 讓預載暫停時，完整預載的旗標會留著但不會執行：設定頁只顯示暫停的說明，不說「下次執行開始完整預載」。
    $preloadPaused = [ YangSheep\Cache\Admin\YSCacheAdmin::class, 'preloadPaused' ];
    expect_same( [ true, false, false, false, false, false, false ], array_map( $preloadPaused, [
        $paused, $refused, $legacy, [], [ 'last_failure' => 'pixelyoursite' ], [ 'last_failure' => [ 'reason' => 'request' ] ],
        [ 'last_error' => 'Paused: PixelYourSite sends server events while rendering', 'last_failure' => null ],
    ] ), 'Only a recorded PixelYourSite pause counts as paused' );
    expect_same( 1, substr_count( $admin, 'if ( ! empty( $preloadStatus[\'full\'] ) && ! self::preloadPaused( $preloadStatus ) )' ),
        'Hide the full-preload line while preload is paused' );
    expect_same( 1, substr_count( $template . $admin, "'A full preload of all public pages starts on the next run.'" ), 'The full-preload line is printed in one place' );

    // TranslatePress 在某些請求裡不執行（「只翻譯某些路徑」時，區塊編輯器的 REST 請求與 WP-Cron 都不在指定的路徑裡）：SEO Pack 的 slug
    // 翻譯沒有掛上。轉換期間暫時掛上，否則清除與預載的是 /de/hello-world/，訪客看到的 /de/hallo-welt/ 會留下舊內容。
    if ( ! function_exists( 'add_filter' ) ) {
        function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
            $GLOBALS['filters'][ $hook ][ $priority ][] = $callback;
            $GLOBALS['filter_args'][ $hook ] = $args;
            return true;
        }

        function has_filter( $hook, $callback = false ) {
            foreach ( $GLOBALS['filters'][ $hook ] ?? [] as $priority => $callbacks ) {
                if ( in_array( $callback, $callbacks, true ) ) {
                    return $priority;
                }
            }
            return false;
        }

        function remove_filter( $hook, $callback, $priority = 10 ) {
            $GLOBALS['filters'][ $hook ][ $priority ] = array_filter( $GLOBALS['filters'][ $hook ][ $priority ] ?? [], static fn ( $one ): bool => $one !== $callback );
            return true;
        }
    }
    /** 掛著的回呼數量：[ home_url 的語言前綴, 後台檢查, slug 翻譯 ]。 */
    $hooked = static fn (): array => array_map( static fn ( string $hook ): int => array_sum( array_map( 'count', $GLOBALS['filters'][ $hook ] ?? [] ) ),
        [ 'home_url', 'trp_add_language_to_home_url_check_for_admin', 'trp_get_url_for_language' ] );
    $running = new class {
        public array $during = [];
        public function add_language_to_home_url( $url ) {
            return $url;
        }
        public function get_url_for_language( $language, $url, $tag ) {
            $this->during = ( $GLOBALS['hooked'] )();
            $new = str_replace( '.test/', '.test/de/', $url );
            foreach ( $GLOBALS['filters']['trp_get_url_for_language'] ?? [] as $callbacks ) {
                foreach ( $callbacks as $callback ) {
                    $new = $callback( ...array_slice( [ $new, $url, $language ], 0, $GLOBALS['filter_args']['trp_get_url_for_language'] ) );
                }
            }
            return $new;
        }
    };
    $convert = static fn (): array => [ YangSheep\Cache\YSCacheIntegrations::urlForLanguage( $running, 'de_DE', 'https://store.example.test/hello-world/' ), $running->during, $hooked() ];
    expect_same( [ 'https://store.example.test/de/hello-world/', [ 1, 1, 0 ], [ 0, 0, 0 ] ], $convert(), 'Without SEO Pack only the front-end home URL is hooked during the conversion' );
    // 舊版 SEO Pack 同名的類別沒有 get_seo_pack_instance()；新版以它取得掛 slug 翻譯的物件。
    if ( ! class_exists( 'TRP_IN_Seo_Pack' ) ) {
        final class TRP_IN_Seo_Pack {
            public static ?self $pack = null;
            public ?object $slug_manager = null;
            public static function get_seo_pack_instance(): self {
                return self::$pack ??= new self();
            }
        }
    }
    expect_same( [ 'https://store.example.test/de/hello-world/', [ 1, 1, 0 ], [ 0, 0, 0 ] ], $convert(), 'Skip a SEO Pack without a slug manager' );
    TRP_IN_Seo_Pack::get_seo_pack_instance()->slug_manager = new class {
        public int $calls = 0;
        public function get_slug_translated_url_for_language( $url, $original, $language ) {
            $this->calls++;
            return $original === 'https://store.example.test/hello-world/' && $language === 'de_DE' ? str_replace( '/hello-world/', '/hallo-welt/', $url ) : $url;
        }
    };
    $slugs = TRP_IN_Seo_Pack::get_seo_pack_instance()->slug_manager;
    expect_same( [ 'https://store.example.test/de/hallo-welt/', [ 1, 1, 1 ], [ 0, 0, 0 ] ], $convert(), 'Translate slugs where TranslatePress does not run, and leave no filter behind' );
    // TranslatePress 照常執行的請求：它自己掛上的篩選器只套用一次，轉換後仍然掛著。
    add_filter( 'trp_get_url_for_language', [ $slugs, 'get_slug_translated_url_for_language' ], 10, 3 );
    add_filter( 'home_url', [ $running, 'add_language_to_home_url' ], 1, 4 );
    $slugs->calls = 0;
    expect_same( [ [ 'https://store.example.test/de/hallo-welt/', [ 1, 1, 1 ], [ 1, 0, 1 ] ], 1 ], [ $convert(), $slugs->calls ], 'Leave the filters TranslatePress hooked itself alone' );

    // 舊版 SEO Pack（進階設定 load_legacy_seo_pack）：slug 翻譯掛在固定網址的篩選器上，TranslatePress 不執行的請求裡同樣沒有掛。
    // 轉換期間暫時掛上，優先序與參數數量照它自己的寫法；TranslatePress 已經掛上時不重複掛，也不另外建立物件。
    if ( ! class_exists( 'TRP_IN_SP_Slug_Manager' ) ) {
        final class TRP_IN_SP_Slug_Manager {
            public static array $built = [];
            public function __construct( public $settings ) {
                self::$built[] = $settings;
            }
            public function translate_slug_for_posts( $permalink, $post, $leavename = null ) {
                return str_replace( '/legacy-post/', '/alter-beitrag/', $permalink );
            }
            public function translate_slugs_for_pages( $uri, $page ) {
                return $uri === 'legacy-page' ? 'alte-seite' : $uri;
            }
            public function filter_language_switcher_link( $new, $url, $language ) {
                return str_replace( '/old-term/', '/alter-begriff/', $new );
            }
        }
    }
    $GLOBALS['filters'] = [];
    $GLOBALS['trp_settings_component'] = new class {
        public function get_settings(): array {
            return [ 'default-language' => 'zh_TW' ];
        }
    };
    /** 與 TranslatePress 相同：網址對應到文章時以該語言的固定網址代替，否則只換語言前綴，最後套用 trp_get_url_for_language。 */
    $legacy = new class {
        public array $during = [];
        public function get_url_for_language( $language, $url, $tag ) {
            $apply = static function ( string $hook, ...$args ) {
                $callbacks = $GLOBALS['filters'][ $hook ] ?? [];
                ksort( $callbacks );
                foreach ( $callbacks as $priority => $group ) {
                    foreach ( $group as $callback ) {
                        $args[0] = $callback( ...$args );
                    }
                }
                return $args[0];
            };
            $this->during = array_map( static fn ( string $hook ): array => array_map( 'count', array_filter( $GLOBALS['filters'][ $hook ] ?? [] ) ),
                [ 'post_link' => 'post_link', 'post_type_link' => 'post_type_link', 'get_page_uri' => 'get_page_uri', 'trp_get_url_for_language' => 'trp_get_url_for_language' ] );
            $path = (string) parse_url( $url, PHP_URL_PATH );
            $post = (object) [ 'post_parent' => 0 ];
            $new = match ( $path ) {
                '/legacy-post/' => $apply( 'post_link', 'https://store.example.test/de/legacy-post/', $post, false ),
                '/legacy-work/' => $apply( 'post_type_link', 'https://store.example.test/de/legacy-post/', $post, false ),
                '/legacy-page/' => 'https://store.example.test/de/' . $apply( 'get_page_uri', 'legacy-page', $post ) . '/',
                default => 'https://store.example.test/de' . $path,
            };
            return $apply( 'trp_get_url_for_language', $new, $url, $language );
        }
    };
    $TRP_pack = TRP_IN_Seo_Pack::get_seo_pack_instance()->slug_manager;
    TRP_IN_Seo_Pack::get_seo_pack_instance()->slug_manager = null; // 兩種 SEO Pack 不會同時載入。
    $legacyUrls = static fn (): array => array_map( static fn ( string $path ): string => (string) parse_url( (string) YangSheep\Cache\YSCacheIntegrations::urlForLanguage( $legacy, 'de_DE',
        'https://store.example.test' . $path ), PHP_URL_PATH ), [ '/legacy-post/', '/legacy-work/', '/legacy-page/', '/category/old-term/' ] );
    $left = static fn (): int => array_sum( array_map( static fn ( array $priorities ): int => array_sum( array_map( 'count', $priorities ) ), $GLOBALS['filters'] ) );
    $translatedSlugs = [ '/de/alter-beitrag/', '/de/alter-beitrag/', '/de/alte-seite/', '/de/category/alter-begriff/' ];
    expect_same( [ $translatedSlugs, 0, [ 'post_link' => [ 99 => 1 ], 'post_type_link' => [ 99 => 1 ], 'get_page_uri' => [ 10 => 1 ], 'trp_get_url_for_language' => [ 10 => 1 ] ] ],
        [ $legacyUrls(), $left(), $legacy->during ], 'Translate the slugs of the legacy SEO Pack where TranslatePress does not run, and leave no filter behind' );
    expect_same( [ [ 'default-language' => 'zh_TW' ] ], TRP_IN_SP_Slug_Manager::$built, 'Build one slug manager of the legacy SEO Pack with the settings of TranslatePress' );
    // TranslatePress 照常執行：它掛上的是自己的物件，照舊只套用一次。
    $own = new TRP_IN_SP_Slug_Manager( 'own' );
    add_filter( 'post_link', [ $own, 'translate_slug_for_posts' ], 99, 3 );
    add_filter( 'post_type_link', [ $own, 'translate_slug_for_posts' ], 99, 3 );
    add_filter( 'get_page_uri', [ $own, 'translate_slugs_for_pages' ], 10, 2 );
    add_filter( 'trp_get_url_for_language', [ $own, 'filter_language_switcher_link' ], 10, 3 );
    $GLOBALS['wp_filter'] = [ 'post_link' => (object) [ 'callbacks' => [ 99 => [ 'x' => [ 'function' => [ $own, 'translate_slug_for_posts' ], 'accepted_args' => 3 ] ] ] ] ];
    expect_same( [ $translatedSlugs, 4, [ 'post_link' => [ 99 => 1 ], 'post_type_link' => [ 99 => 1 ], 'get_page_uri' => [ 10 => 1 ], 'trp_get_url_for_language' => [ 10 => 1 ] ], 2 ],
        [ $legacyUrls(), $left(), $legacy->during, count( TRP_IN_SP_Slug_Manager::$built ) ], 'Leave the slug filters the legacy SEO Pack hooked itself alone' );
    unset( $GLOBALS['trp_settings_component'], $GLOBALS['wp_filter'] );
    $GLOBALS['filters'] = [];
    TRP_IN_Seo_Pack::get_seo_pack_instance()->slug_manager = $TRP_pack;

    // 「不翻譯某些路徑」加上「預設語言也使用子目錄」：不翻譯的頁面只有沒有語言前綴的網址能看，各語言的網址都轉址到它。前台請求（結帳扣
    // 庫存、訪客留言）與 WP-CLI 裡 home_url() 與固定網址帶著語言前綴，要另外換出沒有前綴的網址，否則清不到這個頁面。「只翻譯某些路徑」
    // 時有翻譯的頁面也能在這個網址看。照一般規則翻譯的頁面不列入：沒有前綴的網址只會轉址。
    if ( ! function_exists( 'trp_exclude_include_do_not_redirect_on_excluded_pages' ) ) {
        /** 與 TranslatePress 相同：只看預設語言，先從網址開頭拿掉 home_url()，再與每條路徑比對；首頁寫成 {{home}}。 */
        function trp_exclude_include_do_not_redirect_on_excluded_pages( $redirect, $language, $url ) {
            $rule = get_option( 'trp_advanced_settings', [] )['translateable_content'] ?? [];
            if ( ! empty( $GLOBALS['trp_rule_fails'] ) ) {
                throw new RuntimeException( 'path rule failure' );
            }
            if ( empty( $rule['paths'] ) || $language !== 'zh_TW' ) {
                return $redirect;
            }
            $slug = explode( '?', trim( str_replace( trailingslashit( home_url() ), '', trailingslashit( $url ) ), '/' ) )[0];
            $listed = in_array( trim( $slug, '/' ) ?: '{{home}}', array_map( static fn ( string $path ): string => trim( $path, '/' ), explode( "\n", $rule['paths'] ) ), true );
            return $listed === ( $rule['option'] === 'exclude' ) ? false : $redirect;
        }
    }
    $GLOBALS['converter'] = new class {
        /** 網址已有語言前綴時先去掉，再加上該語言的前綴；WordPress 裝在子目錄時，前綴接在子目錄後面。 */
        public function get_url_for_language( $language, $url, $tag ) {
            $site = preg_quote( $GLOBALS['home_option'], '~' );
            return (string) preg_replace( '~^(' . $site . ')(?:/(?:zh|de))?(?=/)~', '$1/' . [ 'zh_TW' => 'zh', 'de_DE' => 'de' ][ $language ], $url );
        }
    };
    $GLOBALS['trp_extra'] = [ 'publish-languages' => [ 'zh_TW', 'de_DE' ], 'default-language' => 'zh_TW', 'add-subdirectory-to-default-language' => 'yes',
        'url-slugs' => [ 'zh_TW' => 'zh', 'de_DE' => 'de' ] ];
    foreach ( [ 'https://store.example.test', 'https://store.example.test:8443', 'https://store.example.test/blog' ] as $site ) {
        $GLOBALS['home_option'] = $site;
        foreach ( [
            // 後台：固定網址沒有前綴，原網址本身就是它。
            [ '', 'exclude', "/about/\n{{home}}", [ '/about/' => [ '/zh/about/', '/de/about/' ], '/' => [ '/zh/', '/de/' ], '/shop/' => [ '/zh/shop/', '/de/shop/' ] ] ],
            // 前台請求與 WP-CLI。
            [ '/zh', 'exclude', "/about/\n{{home}}", [ '/zh/about/' => [ '/de/about/', '/about/' ], '/zh/' => [ '/de/', '/' ], '/zh/shop/' => [ '/de/shop/' ],
                '/zh/about/?product=x' => [ '/de/about/?product=x', '/about/?product=x' ] ] ],
            // 其他語言的前台請求（德文頁面的結帳）。
            [ '/de', 'exclude', "/about/\n{{home}}", [ '/de/about/' => [ '/zh/about/', '/about/' ], '/de/' => [ '/zh/', '/' ], '/de/shop/' => [ '/zh/shop/' ] ] ],
            [ '/zh', 'include', '/shop/', [ '/zh/about/' => [ '/de/about/', '/about/' ], '/zh/shop/' => [ '/de/shop/', '/shop/' ] ] ],
        ] as [ $prefix, $mode, $paths, $expected ] ) {
            $GLOBALS['home_url'] = $site . $prefix;
            $GLOBALS['trp_advanced'] = [ 'translateable_content' => [ 'option' => $mode, 'paths' => $paths ] ];
            $full = [];
            foreach ( $expected as $url => $variants ) {
                $full[ $site . $url ] = array_map( static fn ( string $path ): string => $site . $path, $variants );
            }
            expect_same( $full, YangSheep\Cache\YSCacheIntegrations::translatedUrls( array_keys( $full ) ),
                'Purge the address without a language prefix under the path rules of TranslatePress: ' . $site . $prefix . ', ' . $mode );
        }
    }
    // 判斷規則的函式出錯時照樣清除各語言的網址；沒有路徑規則時不多列網址。
    $GLOBALS['home_option'] = 'https://store.example.test';
    $GLOBALS['home_url'] = 'https://store.example.test/zh';
    $GLOBALS['trp_rule_fails'] = true;
    $german = [ 'https://store.example.test/zh/about/' => [ 'https://store.example.test/de/about/' ] ];
    expect_same( $german, YangSheep\Cache\YSCacheIntegrations::translatedUrls( array_keys( $german ) ), 'A failing path rule keeps the language addresses' );
    unset( $GLOBALS['trp_rule_fails'], $GLOBALS['trp_advanced'] );
    expect_same( $german, YangSheep\Cache\YSCacheIntegrations::translatedUrls( array_keys( $german ) ), 'Without path rules only the language addresses are purged' );
    unset( $GLOBALS['converter'], $GLOBALS['trp_extra'], $GLOBALS['home_option'], $GLOBALS['home_url'] );

    echo "Translated purge checks passed.\n";
}
