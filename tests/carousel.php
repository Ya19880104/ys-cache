<?php

namespace YangSheep\Cache {
    function headers_list(): array {
        return $GLOBALS['carousel_headers'] ?? [];
    }
}

namespace {
    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }

    use YangSheep\Cache\YSCacheCarousel;

    $includes = rtrim( $argv[1] ?? '', '/\\' ) . '/wp-includes/';
    if ( ! is_file( $includes . 'html-api/class-wp-html-tag-processor.php' ) ) {
        fwrite( STDERR, "Usage: php tests/carousel.php <WordPress 6.4+ directory>\n" );
        exit( 1 );
    }
    define( 'ABSPATH', dirname( $includes ) . '/' );
    define( 'YS_CACHE_FILE', dirname( __DIR__ ) . '/ys-cache.php' );
    define( 'YS_CACHE_VERSION', 'test' );
    foreach ( [
        'class-wp-token-map.php', 'utf8.php',
        'html-api/html5-named-character-references.php', 'html-api/class-wp-html-attribute-token.php',
        'html-api/class-wp-html-span.php', 'html-api/class-wp-html-doctype-info.php',
        'html-api/class-wp-html-decoder.php', 'html-api/class-wp-html-text-replacement.php', 'html-api/class-wp-html-tag-processor.php',
    ] as $file ) {
        if ( is_file( $includes . $file ) ) {
            require_once $includes . $file;
        }
    }
    require dirname( __DIR__ ) . '/src/YSCacheCarousel.php';

    // WordPress 6.9 起 set_attribute() 以 wp_kses_uri_attributes()（kses.php，WordPress 一律載入）判斷網址屬性；這裡只載入
    // HTML API，補上同一份清單（srcset 不在其中）。
    if ( ! function_exists( 'wp_kses_uri_attributes' ) ) {
        function wp_kses_uri_attributes(): array {
            return [ 'action', 'archive', 'background', 'cite', 'classid', 'codebase', 'data', 'formaction', 'href', 'icon', 'longdesc', 'manifest', 'poster', 'profile', 'src', 'usemap', 'xmlns' ];
        }
    }

    // TranslatePress、Polylang 在翻譯頁的 home_url() 帶語言目錄（carousel_language），上傳資料夾的網址不變。
    function home_url( string $path = '' ): string { return 'https://store.example.test' . ( $GLOBALS['carousel_language'] ?? '' ) . $path; }
    function wp_get_upload_dir(): array { return [ 'baseurl' => ( $GLOBALS['carousel_uploads'] ?? 'https://store.example.test' ) . '/uploads' ]; }
    function attachment_url_to_postid( string $url ): int { return $url === wp_get_attachment_url( 1 ) ? 1 : 0; }
    function wp_get_attachment_url( int $id ): string { return wp_get_upload_dir()['baseurl'] . '/2026/11/mobile.jpg'; }
    function get_post_status( int $id ): string { return 'publish'; }
    function get_post_field( string $field, int $id ): string { return ''; }
    function wp_get_post_parent_id( int $id ): int { return 0; }
    function wp_get_attachment_image_srcset( int $id, string $size ): string {
        return $GLOBALS['hero_srcset'];
    }

    function plugins_url( string $file, string $plugin ): ?string {
        if ( ! empty( $GLOBALS['carousel_asset_lost'] ) ) { // 別的外掛的 plugins_url 篩選器忘了回傳。
            return null;
        }
        return ( $GLOBALS['carousel_asset_host'] ?? home_url() ) . '/wp-content/plugins/ys-cache/' . $file;
    }

    function wp_parse_url( string $value ): array|false { return parse_url( $value ); }

    function add_query_arg( string $name, string $value, string $url ): string { return $url . '?' . $name . '=' . $value; }

    function esc_attr( string $value ): string { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }

    function expect( bool $pass, string $description ): void {
        if ( ! $pass ) {
            throw new \RuntimeException( $description );
        }
    }

    function fixture_hero( string $suffix ): string {
        $items = '';
        foreach ( range( 1, 5 ) as $index ) {
            $items .= '<div class="swiper-slide"><div class="ysslidediv"><a href="/de/shop-' . $index . '/" aria-label="Shop banner">' .
                '<img class="ysslidepcimg" alt="Banner" src="https://cdn.example.test/de/desk-' . $index . $suffix . '.jpg" ' .
                'srcset="https://cdn.example.test/de/desk-detail-' . $index . $suffix . '.jpg 1280w" sizes="100vw" width="1920" height="750">' .
                '<img decoding="async" src="/mob-' . $index . $suffix . '.jpg" alt="Banner" class="ysslidembimg" ' .
                'srcset="/mob-detail-' . $index . $suffix . '.jpg 500w" sizes="500px" width="1000" height="1000">' .
                '</a></div></div>' . "\n";
        }
        return '<div class="ysslide-wrapper"><div class="swiper ysslide-swiper"><div class="swiper-wrapper">' .
            $items . '</div><div class="ysslidengdots"><div class="swiper-pagination ysslidedots"></div></div></div></div>';
    }

    $otherCarousel = '<div class="swiper"><div class="swiper-wrapper"><div class="swiper-slide"><img src="/other.jpg"></div></div></div>';
    $otherFallback = '<noscript><img src="https://analytics.example.test/first-party-fallback"></noscript>';
    $quoteInScript = '<script>const custom = "</head>";</script>';
    $body = fixture_hero( '' ) . $otherCarousel . $otherFallback . fixture_hero( '-second' );
    $page = '<!doctype html><html><head>' . $quoteInScript . '</head><body>' . $body . '</body></html>';
    $rendered = YSCacheCarousel::rewriteHtml( $page );
    $hero = '<div class="ysslide-swiper"><img class="ysslidembimg" src="' . wp_get_attachment_url( 1 ) . '"></div>';
    $hero_srcset = home_url() . '/uploads/2026/11/mobile-800x800.jpg 800w, ' . wp_get_attachment_url( 1 ) . ' 1000w';
    $responsive = YSCacheCarousel::completeHeroSources( $hero );
    expect( str_contains( $responsive, '800x800.jpg 800w' ) && str_contains( $responsive, 'sizes="100vw"' ), 'Use registered variants of the original public media file' );
    $carousel_language = '/de';
    expect( YSCacheCarousel::completeHeroSources( $hero ) === $responsive, 'Complete the sources on a page whose language has its own directory' );
    $carousel_language = '';
    // 上傳資料夾不在網站自己的來源（另一個主機、連接埠或協定）：不處理。
    foreach ( [ 'https://media.example.test', 'https://store.example.test:8443', 'http://store.example.test' ] as $carousel_uploads ) {
        $foreign = str_replace( 'https://store.example.test', $carousel_uploads, $hero );
        $hero_srcset = wp_get_attachment_url( 1 ) . ' 1000w';
        expect( YSCacheCarousel::completeHeroSources( $foreign ) === $foreign, 'Leave uploads on another origin alone: ' . $carousel_uploads );
    }
    unset( $carousel_uploads );
    $hero_srcset = 'https://elsewhere.example.test/private.jpg 800w';
    expect( YSCacheCarousel::completeHeroSources( $hero ) === $hero, 'Reject filtered candidates from a different origin' );
    expect( YSCacheCarousel::completeHeroSources( $responsive ) === $responsive, 'Preserve a supplied or translated responsive source' );

    expect( str_contains( $rendered, $quoteInScript ), 'Script text is unmodified' );
    expect( str_contains( $rendered, $otherCarousel ), 'Unrelated product carousel is unmodified' );
    expect( str_contains( $rendered, $otherFallback ), 'Unrelated noscript analytics is unmodified' );
    expect( substr_count( $rendered, 'data-ys-cache-carousel>' ) === 2, 'Both recognized hero instances are marked' );
    expect( substr_count( $rendered, 'id="ys-cache-carousel-js"' ) === 1 &&
        substr_count( $rendered, 'id="ys-cache-carousel-css"' ) === 1, 'External assets are inserted only once' );
    expect( str_contains( $rendered, 'ys-cache-carousel.js?ver=test.2"></script></head>' ), 'Assets are attached to the real head' );
    expect( substr_count( $rendered, 'fetchpriority="high"' ) === 2, 'Only the first slide of each hero gets high priority' );
    expect( substr_count( $rendered, '<noscript><picture ' ) === 8 &&
        substr_count( $rendered, 'hidden data-ys-cache-carousel-deferred' ) === 8, 'Inactive slides preserve a separate noscript fallback' );
    expect( str_contains( $rendered, 'media="(min-width: 1000px)" srcset="https://cdn.example.test/de/desk-detail-1.jpg 1280w"' ) &&
        str_contains( $rendered, 'sizes="500px" width="1000" height="1000" decoding="async"' ) &&
        str_contains( $rendered, 'srcset="/mob-detail-1.jpg 500w" src="/mob-1.jpg"' ), 'First slide preserves responsive metadata and translated CDN URLs' );
    expect( str_contains( $rendered, 'data-ys-cache-carousel-srcset="https://cdn.example.test/de/desk-detail-2.jpg 1280w"' ) &&
        str_contains( $rendered, 'data-ys-cache-carousel-src="/mob-2.jpg"' ), 'Inactive image sources stay inert before navigation' );
    expect( str_contains( $rendered, '<a href="/de/shop-4/" aria-label="Shop banner"><picture ' ), 'Links and accessible names are preserved' );
    expect( YSCacheCarousel::rewriteHtml( $rendered ) === $rendered, 'Already-optimized HTML is unchanged' );

    $markup = '<!doctype html><html><head></head><body>' . fixture_hero( '' ) . '</body></html>';
    $options = "{loop:true,spaceBetween:7,pagination:{el:'.ysslidedots',clickable:true,},breakpoints:{1366:{// desktop\n},0:{slidesPerView:1}}}";
    $native = "<script>document.addEventListener('DOMContentLoaded', function () { new Swiper('.ysslide-swiper', " . $options . "); });</script>";
    $withNative = str_replace( '</body>', $native . '</body>', $markup );
    $integrated = YSCacheCarousel::rewriteHtml( $withNative );
    expect( str_contains( $integrated, 'data-ys-cache-swiper-init' ) && str_contains( $integrated, 'new Swiper(carousel,' . $options . ')' ),
        'Keep the native literal options while waiting for Swiper' );
    foreach ( [
        str_replace( $options, '{on:{slideChange:function(){custom();}}}', $withNative ),
        str_replace( '<script>', '<script nonce="existing">', $withNative ),
        str_replace( '</body>', $native . '</body>', $withNative ),
        str_replace( '</body>', '<div class="ysslide-swiper">custom</div></body>', $withNative ),
        str_replace( $native, '<template>' . $native . '</template>', $withNative ),
    ] as $unknown ) {
        expect( ! str_contains( YSCacheCarousel::rewriteHtml( $unknown ), 'data-ys-cache-swiper-init' ),
            'Custom, ambiguous, nonce-protected and inert initializers stay native' );
    }
    foreach ( [
        str_replace( 'class="ysslidepcimg"', 'class="ysslidepcimg" data-lazy-src="/unknown.jpg"', $markup ),
        str_replace( '</head>', '<meta http-equiv="Content-Security-Policy" content="script-src \'none\'"></head>', $markup ),
        '<!doctype html><html><head></head><body><template>' . fixture_hero( '' ) . '</template></body></html>',
        '<!doctype html><html><head></head><body><!-- ' . fixture_hero( '' ) . ' --></body></html>',
        str_replace( 'class="ysslidengdots"', 'class="slider-controls"', $markup ),
    ] as $unsupported ) {
        expect( YSCacheCarousel::rewriteHtml( $unsupported ) === $unsupported, 'Unverified or inert carousel markup is left alone' );
    }
    $GLOBALS['carousel_headers'] = [ "Content-Security-Policy: script-src 'none'" ];
    expect( YSCacheCarousel::rewriteHtml( $markup ) === $markup, 'Script restrictions prevent optimization' );
    $GLOBALS['carousel_headers'] = [ 'Content-Security-Policy: upgrade-insecure-requests' ];
    expect( str_contains( YSCacheCarousel::rewriteHtml( $markup ), 'data-ys-cache-carousel' ), 'Upgrade-only CSP remains compatible' );
    $GLOBALS['carousel_asset_host'] = 'https://unverified.example.test';
    expect( YSCacheCarousel::rewriteHtml( $markup ) === $markup, 'Helpers must use the same origin' );
    unset( $GLOBALS['carousel_headers'], $GLOBALS['carousel_asset_host'] );
    $GLOBALS['carousel_asset_lost'] = true;
    expect( YSCacheCarousel::rewriteHtml( $markup ) === $markup, 'A page goes on when the address of the helpers is missing' );
    unset( $GLOBALS['carousel_asset_lost'] );

    if ( isset( $argv[2] ) ) {
        $input = file_get_contents( $argv[2] );
        $output = is_string( $input ) ? YSCacheCarousel::rewriteHtml( $input ) : null;
        expect( is_string( $output ) && $output !== $input, 'Browser fixture was not transformed' );
        echo $output;
    } else {
        echo "Carousel responsive image and defer regressions passed.\n";
    }
}
