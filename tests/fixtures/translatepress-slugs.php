<?php
/**
 * TranslatePress SEO Pack 的自動翻譯 slug（節錄）：以原文 slug 開啟的翻譯頁在渲染時連同 slug 一起翻譯，由 trp_translateable_information
 * （優先序 10）存下；之後這個網址在 template_redirect 轉到翻譯後的 slug。路徑含 legacy 的是進階設定「Load legacy SEO Pack」改載的舊版：
 * 節點的寫法不同，也沒有 TRP_IN_Seo_Pack::get_seo_pack_instance() 與 is_redirect_needed()。
 */
final class TRP_Translate_Press {
    public static function get_trp_instance(): self { return new self(); }
    public function get_component( string $name ): ?self { return $name === 'url_converter' ? $this : null; }
    public function cur_page_url(): string { return home_url( $GLOBALS['path'] ); }
}

function sanitize_title( string $title ): string {
    return trim( (string) preg_replace( '~[^a-z0-9]+~', '-', strtolower( $title ) ), '-' );
}

final class FixtureSlugs {
    /** 翻譯服務對各 slug 的回答。 */
    private const ANSWERS = [ 'slug-new' => 'Fresh Slug', 'slug-late' => 'Late Slug', 'slug-kept' => 'Slug Kept', 'slug-unsaved' => 'Never Saved',
        'slug-legacy' => 'Old Pack Slug', 'slug-legacy-term' => 'Old Pack Term', 'slug-legacy-empty' => '!!!', 'slug-legacy-archive' => 'Archive Base' ];

    private static function file(): string { return getenv( 'YS_EARLY_WRITER_ROOT' ) . '/slugs.json'; }

    private static function saved(): array { return is_file( self::file() ) ? json_decode( (string) file_get_contents( self::file() ), true ) : []; }

    /** 這個網址轉到哪裡；slug 還沒翻譯，或翻譯與原文相同時是空字串。 */
    public static function redirect( string $url ): string {
        $slug = basename( (string) parse_url( $url, PHP_URL_PATH ) );
        $translated = self::saved()[ $slug ] ?? $slug;
        return $translated === $slug ? '' : home_url( '/en/' . $translated . '/' );
    }

    /**
     * 翻譯這一頁：內文，加上還沒有翻譯的 slug。X-Fixture-No-Engine：翻譯服務故障，什麼都沒有翻譯。
     * /en/slug-legacy-archive/：舊版在標籤與商品分類彙整頁每次渲染都重新翻譯分類法的基底 slug，不論翻譯過沒有。
     */
    public static function translate(): array {
        $slug = basename( $GLOBALS['path'] );
        $information = [ 'translateable_strings' => [ '原始內容' ], 'nodes' => [ [ 'type' => 'text' ] ] ];
        $translated = [ 'Translated content' ];
        if ( ! isset( self::saved()[ $slug ] ) ) {
            $information['translateable_strings'][] = str_replace( '-', ' ', $slug );
            $information['nodes'][] = match ( true ) {
                $slug === 'slug-legacy-archive' => [ 'type' => 'tax_base_slug', 'tax_original_base_slug' => $slug ],
                $slug === 'slug-legacy-term' => [ 'type' => 'term_slug', 'term_id' => 3 ],
                str_contains( $slug, 'legacy' ) => [ 'type' => 'post_slug', 'post_id' => 7 ],
                default => [ 'type' => 'post', 'post_id' => 7, 'original_slug_name' => $slug, 'skip_automatic_translation' => false ],
            };
            $translated[] = self::ANSWERS[ $slug ];
        }
        return [ $information, isset( $_SERVER['HTTP_X_FIXTURE_NO_ENGINE'] ) ? [] : $translated ];
    }

    /** 存下翻譯後的 slug。/en/slug-unsaved/：原文含 ~、@ 之類的字元時 SEO Pack 存不下來，每次渲染都重新翻譯。 */
    public static function save( array $information, array $translated ): void {
        $slug = basename( $GLOBALS['path'] );
        $title = isset( $information['nodes'][1], $translated[1] ) ? sanitize_title( $translated[1] ) : '';
        if ( $title !== '' && ! in_array( $slug, [ 'slug-unsaved', 'slug-legacy-archive' ], true ) ) {
            file_put_contents( self::file(), json_encode( [ $slug => $title ] + self::saved() ) );
        }
    }
}

if ( ! str_contains( $GLOBALS['path'], 'legacy' ) ) {
    final class TRP_IN_Seo_Pack {
        public object $slug_manager;
        private static ?self $instance = null;
        private function __construct() {
            $this->slug_manager = new class() {
                public function is_redirect_needed( string $url ): bool { return FixtureSlugs::redirect( $url ) !== ''; }
            };
        }
        public static function get_seo_pack_instance(): self { return self::$instance ??= new self(); }
    }
}
