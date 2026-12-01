<?php
// TranslatePress SEO Pack 也會翻譯分頁前綴（/de/seite/2/）：這種分頁副本的清除群組是 /de/seite，不在 /de/ 底下，
// 所以清除網址時要另外清掉各網址翻譯後第 2 頁的群組（YSCache::translatedPaginationPaths()）。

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
        return $name === 'trp_settings' ? [ 'publish-languages' => [ 'zh_TW', 'de_DE', 'fr_FR' ] ] : $default;
    }

    function wp_parse_url( $url, $component = -1 ) {
        return parse_url( $url, $component );
    }

    function trailingslashit( $value ) {
        return rtrim( (string) $value, '/\\' ) . '/';
    }

    $GLOBALS['wp_rewrite'] = (object) [ 'pagination_base' => 'page' ];
    require dirname( __DIR__ ) . '/src/YSCacheIntegrations.php';
    require dirname( __DIR__ ) . '/src/YSCache.php';

    $method = new ReflectionMethod( YangSheep\Cache\YSCache::class, 'translatedPaginationPaths' );
    if ( PHP_VERSION_ID < 80100 ) {
        $method->setAccessible( true );
    }
    $paths = $method->invoke( null, [ 'https://store.example.test/', 'https://store.example.test/category/news/', 'https://store.example.test/shop/?product=1' ] );
    expect_same( [ '/de/seite/2/', '/de/category/news/seite/2/' ], $paths,
        'Clear the groups of translated pagination; an untranslated pagination base and query addresses add nothing' );
    $GLOBALS['wp_rewrite'] = null;
    expect_same( [], $method->invoke( null, [ 'https://store.example.test/' ] ), 'Without rewrite rules there is no pagination to translate' );

    echo "Translated purge checks passed.\n";
}
