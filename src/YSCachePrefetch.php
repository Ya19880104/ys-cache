<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 滑鼠停留時預先抓取連結（對應 WP Rocket 的「預載連結」）。
 *
 * - 支援 Speculation Rules 的瀏覽器（Chrome、Edge 等）：由 WordPress 推測載入處理，YSCache::speculationConfiguration() 改成
 *   prefetch、moderate（滑鼠停留約 0.2 秒、按下或觸碰時抓取）。
 * - 其他支援 <link rel="prefetch"> 的瀏覽器（例如 Firefox），以及沒有推測載入的 WordPress 6.8 以前：頁尾的小腳本在滑鼠停留
 *   0.1 秒、按下滑鼠或手指觸碰連結時加入 <link rel="prefetch">。停留觸發的抓取每秒最多 3 個；開啟省流量模式或 2G 連線時不抓取。
 *   兩種方式都不支援的瀏覽器照常開啟連結。
 * - 兩種方式排除相同的網址：WordPress 內建的排除（wp-admin、wp-*.php、wp-content 底下的檔案）、rel="nofollow" 與 .no-prefetch
 *   的連結、wp_speculation_rules_href_exclude_paths 篩選器，以及這裡以同一個篩選器加上的：帶查詢字串的網址、永不快取的路徑
 *   （前 30 條）、WooCommerce 與 YS CART 的購物車、結帳、帳戶等私人頁、登入頁、feed，和聯盟行銷轉址（/go/、/refer/、/recommend/、
 *   /recommends/）。排除的項目比照 WP Rocket 的預載連結。
 * - 其他外掛或程式碼明確選定的推測載入模式與積極程度優先（見 YSCache::speculationConfiguration()）。
 */
final class YSCachePrefetch {
    /** 滑鼠停留多久才抓取（毫秒），以及每秒最多替幾個停留的連結抓取（與 WP Rocket 相同）。 */
    public const DELAY_MS = 100;
    public const RATE = 3;
    /** 聯盟行銷外掛常用的轉址前綴：抓取會被算成一次點擊。 */
    public const AFFILIATE_PATHS = [ '/refer/*', '/go/*', '/recommend/*', '/recommends/*' ];
    /** 頁面上的推測規則最多列入幾條永不快取的路徑（每個頁面都帶著這份清單）。 */
    private const MAX_EXCLUDE_RULES = 30;

    private const SCRIPT = <<<'JS'
(function (c) {
	var d = document, probe = d.createElement('link'), done = {}, recent = [], rules = [], armed = null, timer = 0, native = null, n = navigator.connection, i;
	if (!probe.relList || !probe.relList.supports || !probe.relList.supports('prefetch') || !window.URL) return;
	if (n && (n.saveData || /2g/.test(n.effectiveType || ''))) return;
	for (i = 0; i < c.exclude.length; i++) {
		try { rules.push(new RegExp(c.exclude[i], 'i')); } catch (e) {}
	}
	function speculates() {
		if (native === null) {
			var s = window.HTMLScriptElement;
			native = !!(s && s.supports && s.supports('speculationrules') && d.querySelector('script[type="speculationrules"]'));
		}
		return native;
	}
	function anchor(e) {
		var t = e.target;
		return t && t.closest ? t.closest('a[href]') : null;
	}
	function target(a) {
		var url, path, decoded, j;
		if (!a || typeof a.href !== 'string' || speculates() || a.hasAttribute('download') || a.closest('.no-prefetch') || /(^|\s)nofollow(\s|$)/i.test(a.getAttribute('rel') || '')) return '';
		try { url = new URL(a.href, location.href); } catch (e) { return ''; }
		path = url.pathname;
		if (url.origin !== location.origin || url.search || path === location.pathname || (path.indexOf(c.home) !== 0 && path + '/' !== c.home)) return '';
		if (/\.[a-z0-9]{1,8}$/i.test(path) && !/\.html?$/i.test(path)) return '';
		try { decoded = decodeURIComponent(path); } catch (e) { decoded = path; }
		for (j = 0; j < rules.length; j++) {
			if (rules[j].test(path) || rules[j].test(decoded)) return '';
		}
		url.hash = '';
		return done[url.href] ? '' : url.href;
	}
	function prefetch(href) {
		if (!href || done[href]) return;
		done[href] = 1;
		var l = d.createElement('link');
		l.rel = 'prefetch';
		l.href = href;
		(d.head || d.documentElement).appendChild(l);
	}
	var o = { capture: true, passive: true };
	d.addEventListener('mouseover', function (e) {
		var a = anchor(e), href;
		if (!a || a === armed) return;
		clearTimeout(timer);
		href = target(a);
		armed = href ? a : null;
		if (href) timer = setTimeout(function () {
			var now = Date.now();
			while (recent.length && now - recent[0] > 1000) recent.shift();
			if (recent.length < c.rate) {
				recent.push(now);
				prefetch(href);
			}
		}, c.delay);
	}, o);
	d.addEventListener('mouseout', function (e) {
		if (armed && !(e.relatedTarget && armed.contains(e.relatedTarget))) {
			clearTimeout(timer);
			armed = null;
		}
	}, o);
	function press(e) {
		prefetch(target(anchor(e)));
	}
	d.addEventListener('mousedown', press, o);
	d.addEventListener('touchstart', press, o);
})
JS;

    /**
     * wp_speculation_rules_href_exclude_paths 篩選器：WordPress 推測載入與頁尾腳本都不抓取的路徑（相對於網站位址，* 為萬用字元）。
     * 只在本機提供 HTML 時加上，這些網址每次都由 WordPress 產生或有副作用：
     * - 帶查詢字串的網址（與 WordPress 在沒有固定網址時加的樣式相同）：排序、篩選與加入購物車的連結大多不快取。
     * - 聯盟行銷轉址：抓取會被算成一次點擊。
     * - feed（YS CACHE 不快取 feed）：與 WP Rocket 的預載連結相同。embed 不加：頁面上的連結幾乎不會指向它，slug 剛好是 embed
     *   的快取頁面反而會被排除。
     * - 永不快取的路徑（設定的前 30 條；每個頁面都帶著這份清單）。regex: 開頭的只有換得成 * 寫法的才加（regexRules()）。
     * - WooCommerce 的購物車、結帳、我的帳戶，YS CART 啟用時的購物車、結帳、會員等頁面，含底下的端點；以及登入頁。
     * 前面的篩選器回傳單一字串時與 WordPress 核心相同（(array) 轉型），當成一條路徑保留。
     */
    public static function excludeUncached( $paths ): array {
        $paths = is_array( $paths ) ? $paths : ( is_string( $paths ) ? [ $paths ] : [] );
        $settings = YSCache::settings();
        if ( ! YSCache::usesLocalHtml( $settings ) ) {
            return $paths;
        }
        $paths[] = '/*\\?(.+)';
        array_push( $paths, ...self::AFFILIATE_PATHS );
        $feed = is_object( $GLOBALS['wp_rewrite'] ?? null ) && is_string( $GLOBALS['wp_rewrite']->feed_base ?? null ) && $GLOBALS['wp_rewrite']->feed_base !== ''
            ? trim( $GLOBALS['wp_rewrite']->feed_base, '/' ) : 'feed';
        array_push( $paths, ...self::rulePatterns( '/' . $feed . '/*' ), ...self::rulePatterns( '/*/' . $feed . '/*' ) );
        // 比對不到任何頁面的規則（含 ? 或 #，見 rulePatterns()）與寫不成這裡的樣式的 regex: 規則不占 30 條的名額。
        $rules = [];
        foreach ( array_map( 'trim', preg_split( '/\r\n?|\n/', (string) ( $settings['exclude_paths'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) ?: [] ) as $rule ) {
            if ( stripos( $rule, 'regex:' ) === 0 ) {
                array_push( $rules, ...self::regexRules( trim( substr( $rule, 6 ) ) ) );
            } elseif ( $rule !== '' && strpbrk( $rule, '?#' ) === false ) {
                $rules[] = $rule;
            }
        }
        foreach ( array_slice( $rules, 0, self::MAX_EXCLUDE_RULES ) as $rule ) {
            array_push( $paths, ...self::rulePatterns( $rule ) );
        }
        $links = [];
        if ( function_exists( 'wc_get_page_id' ) ) {
            // wc_get_page_id() 套用 woocommerce_get_<頁面>_page_id 篩選器：多語外掛回傳這個語言的頁面。
            foreach ( [ 'cart', 'checkout', 'myaccount' ] as $page ) {
                $id = (int) wc_get_page_id( $page );
                $links[] = $id > 0 && function_exists( 'get_permalink' ) ? get_permalink( $id ) : false;
            }
        }
        if ( YSCacheEarly::ysCartActive() ) {
            foreach ( YSCacheIntegrations::YS_CART_PAGES as $page ) {
                $id = (int) get_option( 'ys_ec_page_' . $page . '_id', 0 );
                $links[] = $id > 0 && function_exists( 'get_permalink' ) ? get_permalink( $id ) : false;
            }
        }
        if ( function_exists( 'wp_login_url' ) ) {
            $links[] = wp_login_url();
        }
        $homePath = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' ) . '/';
        foreach ( $links as $link ) {
            $path = is_string( $link ) && wp_parse_url( $link, PHP_URL_QUERY ) === null ? wp_parse_url( $link, PHP_URL_PATH ) : null;
            if ( is_string( $path ) && $path !== $homePath && str_starts_with( $path, $homePath ) ) {
                // 固定網址是小寫編碼；原文或大寫編碼的連結（例如選單裡手打的中文網址）由瀏覽器編成大寫跳脫字元。
                $plain = rtrim( substr( $path, strlen( $homePath ) ), '/' );
                foreach ( array_unique( [ $plain, self::upperEscapes( $plain ) ] ) as $variant ) {
                    $relative = '/' . self::escapePattern( $variant );
                    array_push( $paths, $relative, $relative . '/*' );
                }
            }
        }
        return array_values( array_unique( array_filter( $paths, 'is_string' ) ) );
    }

    /**
     * regex: 規則換成 * 寫法的規則。只換由文字、(a|b) 這種選項（各換成一條）與 .*、.+、[^/]+ 組成的；其他寫法換不成，回傳空清單，
     * 那些頁面照常不快取，只是連結仍可能預先抓取。正規式絕不原樣交給推測規則：一條無效的樣式會讓瀏覽器丟掉整組規則。只剩 * 與 / 的
     * 也不要，那會讓整個網站都不預先抓取。
     *
     * @return string[]
     */
    private static function regexRules( string $source ): array {
        $source = (string) preg_replace( [ '~\A\^~', '~(?<!\\\\)\$\z~', '~/\?\z~' ], '', $source );
        $rules = [ '' ];
        while ( $source !== '' ) {
            if ( preg_match( '~\A(?:\.[*+]|\[\^/\]\+|\((?:\.[*+]|\[\^/\]\+)\))(?![*+?{])~', $source, $token ) ) {
                $choices = [ '*' ];
            } elseif ( preg_match( '~\A\((?:\?:)?([^\\\\()\[\]{}*+?^$|#]+(?:\|[^\\\\()\[\]{}*+?^$|#]+)+)\)(?![*+?{])~', $source, $token ) ) {
                $choices = explode( '|', $token[1] );
            } elseif ( preg_match( '~\A(?:\\\\([^a-z0-9?#*])|([^\\\\()\[\]{}*+?^$|#]))(?![*+?{])~i', $source, $token ) ) {
                $choices = [ $token[1] . ( $token[2] ?? '' ) ];
            } else {
                return [];
            }
            if ( count( $rules ) * count( $choices ) > self::MAX_EXCLUDE_RULES ) {
                return [];
            }
            $longer = [];
            foreach ( $rules as $rule ) {
                foreach ( $choices as $choice ) {
                    $longer[] = $rule . $choice;
                }
            }
            $rules = $longer;
            $source = substr( $source, strlen( $token[0] ) );
        }
        foreach ( $rules as $rule ) {
            if ( ! preg_match( '~\A[/*]~', $rule ) || trim( $rule, '/*' ) === '' ) {
                return [];
            }
        }
        return array_map( static fn ( string $rule ): string => (string) preg_replace( '~\*{2,}~', '*', $rule ), $rules );
    }

    /**
     * 一條排除路徑（YS CACHE 的寫法：* 為萬用字元，/path/* 也包括 /path，結尾斜線可有可無）轉成推測規則的路徑樣式。
     * 樣式語法的特殊字元加上反斜線。YS CACHE 比對路徑不分大小寫，推測規則的樣式分大小寫：另加全部小寫、非 ASCII 字元以
     * 百分比編碼的寫法（WordPress 的 slug 與固定網址都是小寫、小寫編碼），以及大寫跳脫字元的寫法（瀏覽器把原文與大寫編碼的
     * 連結一律編成大寫跳脫字元）。ASCII 大小寫不同或跳脫字元大小寫混用的連結仍可能被抓取。
     * 含 ? 或 # 的規則不加：YS CACHE 只以路徑比對，含這兩個字元的路徑本來就不快取，規則比對不到任何頁面；# 照寫還會變成
     * 樣式的錨點部分。
     *
     * @return string[]
     */
    public static function rulePatterns( string $rule ): array {
        $rule = trim( $rule );
        if ( $rule === '' || strpbrk( $rule, '?#' ) !== false ) {
            return [];
        }
        $forms = [ $rule ];
        if ( str_ends_with( $rule, '/*' ) ) {
            $forms[] = substr( $rule, 0, -2 );
        } elseif ( str_ends_with( $rule, '/' ) ) {
            $forms[] = rtrim( $rule, '/' );
        } elseif ( ! str_ends_with( $rule, '*' ) ) {
            $forms[] = $rule . '/';
        }
        $patterns = [];
        foreach ( $forms as $form ) {
            if ( $form === '' ) {
                continue;
            }
            $encoded = (string) preg_replace_callback( '~[\x80-\xff]~', static fn ( array $byte ): string => sprintf( '%%%02x', ord( $byte[0] ) ), $form );
            $patterns[] = self::escapePattern( $form );
            $patterns[] = self::escapePattern( strtolower( $encoded ) );
            $patterns[] = self::escapePattern( self::upperEscapes( $encoded ) );
            $patterns[] = self::escapePattern( self::upperEscapes( strtolower( $encoded ) ) );
        }
        return array_values( array_unique( $patterns ) );
    }

    /** 百分比跳脫字元改成大寫（不解碼：解碼後的 /、?、# 或殘缺的 UTF-8 會改變路徑的意思）。 */
    private static function upperEscapes( string $path ): string {
        return (string) preg_replace_callback( '~%[0-9a-f]{2}~i', static fn ( array $escape ): string => strtoupper( $escape[0] ), $path );
    }

    /**
     * 路徑樣式（URL Pattern）裡有特殊意義的字元加上反斜線，只保留 * 萬用字元。冒號即使加了反斜線，在群組外仍會被當成協定的
     * 結尾，整個樣式無效（Chrome 會丟掉 WordPress 的整條推測規則）：與 WordPress 的 WP_URL_Pattern_Prefixer 相同，以 {} 包住。
     * 群組後面緊接的 * 是群組的修飾字（{\:}* 是「零個以上的冒號」，/*:* 會變成整個網站都不抓取），所以冒號後的 * 也包成 {*}。
     */
    private static function escapePattern( string $text ): string {
        $escaped = (string) preg_replace_callback( '~[\\\\:(){}+?]~', static fn ( array $char ): string => $char[0] === ':' ? '{\\:}' : '\\' . $char[0], $text );
        return str_replace( '{\\:}*', '{\\:}{*}', $escaped );
    }

    /**
     * wp_footer：在頁尾印出備援腳本。條件與推測載入相同：設定開啟、提前快取運作、訪客未登入、網站使用固定網址，而且 WordPress
     * 6.8 起的推測載入沒有被關閉（wp_get_speculation_rules_configuration() 不是 null）。腳本只在瀏覽器不支援推測規則、或頁面上
     * 沒有推測規則時才動作。
     */
    public static function printFallback(): void {
        if ( is_admin() || is_user_logged_in() || ( function_exists( 'is_feed' ) && is_feed() ) || ( function_exists( 'is_embed' ) && is_embed() ) ||
            ! get_option( 'permalink_structure' ) || ! YSCache::prefetchWanted( YSCache::settings() ) ) {
            return;
        }
        if ( function_exists( 'wp_get_speculation_rules_configuration' ) && wp_get_speculation_rules_configuration() === null ) {
            return;
        }
        $script = self::script( self::config() );
        if ( $script !== '' ) {
            wp_print_inline_script_tag( $script, [ 'id' => 'ys-cache-prefetch' ] );
        }
    }

    /** 腳本與設定；設定無法轉成 JSON 時回傳空字串（不印出）。 */
    public static function script( array $config ): string {
        $json = wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES );
        return is_string( $json ) ? self::SCRIPT . '(' . $json . ');' : '';
    }

    /**
     * 腳本設定：網站位址的路徑、排除樣式（轉成 JavaScript 正規式，比對網址路徑）、停留延遲與每秒上限。排除樣式與 WordPress
     * 推測載入相同：內建的 wp-*.php、wp-admin、上傳、wp-content、外掛與佈景主題目錄，加上 wp_speculation_rules_href_exclude_paths 篩選器。
     *
     * @return array{home:string,exclude:string[],delay:int,rate:int}
     */
    public static function config(): array {
        $home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' ) . '/';
        $site = rtrim( (string) wp_parse_url( site_url( '/' ), PHP_URL_PATH ), '/' ) . '/';
        $patterns = [ $site . 'wp-*.php', $site . 'wp-admin/*' ];
        $uploads = function_exists( 'wp_get_upload_dir' ) ? wp_get_upload_dir() : [];
        foreach ( [
            is_array( $uploads ) ? (string) ( $uploads['baseurl'] ?? '' ) : '',
            function_exists( 'content_url' ) ? content_url() : '',
            function_exists( 'plugins_url' ) ? plugins_url() : '',
            function_exists( 'get_template_directory_uri' ) ? get_template_directory_uri() : '',
            function_exists( 'get_stylesheet_directory_uri' ) ? get_stylesheet_directory_uri() : '',
        ] as $url ) {
            $path = $url !== '' ? wp_parse_url( $url, PHP_URL_PATH ) : null;
            if ( is_string( $path ) && $path !== '' ) {
                $patterns[] = rtrim( $path, '/' ) . '/*';
            }
        }
        foreach ( (array) apply_filters( 'wp_speculation_rules_href_exclude_paths', [], 'prefetch' ) as $pattern ) {
            if ( is_string( $pattern ) && $pattern !== '' ) {
                // 與 WordPress 的 WP_URL_Pattern_Prefixer 相同：已經以網站位址開頭時先拿掉，再接上網站位址。
                $relative = str_starts_with( $pattern, $home ) ? substr( $pattern, strlen( $home ) ) : $pattern;
                $patterns[] = $home . ltrim( $relative, '/' );
            }
        }
        return [
            'home'    => $home,
            'exclude' => array_values( array_unique( array_map( [ self::class, 'regex' ], $patterns ) ) ),
            'delay'   => self::DELAY_MS,
            'rate'    => self::RATE,
        ];
    }

    /**
     * 路徑樣式轉成比對整個路徑的 JavaScript 正規式：* 是任意字元，反斜線後的字元照字面比對（escapePattern() 包住的 {\:} 也是，
     * {*} 與 * 相同）。遇到其他樣式語法（具名群組 :name、正規式群組、{}、+、?）時改成比對到那裡為止的前綴：寧可多排除幾個網址，
     * 也不抓取網站想排除的頁面。
     */
    public static function regex( string $pattern ): string {
        $pattern = str_replace( [ '{\\:}', '{*}' ], [ '\\:', '*' ], $pattern );
        $regex = '';
        $length = strlen( $pattern );
        for ( $index = 0; $index < $length; $index++ ) {
            $char = $pattern[ $index ];
            if ( $char === '\\' && $index + 1 < $length ) {
                $regex .= self::literal( $pattern[ ++$index ] );
            } elseif ( $char === '*' ) {
                $regex .= '.*';
            } elseif ( str_contains( ':(){}+?', $char ) ) {
                return '^' . $regex;
            } else {
                $regex .= self::literal( $char );
            }
        }
        return '^' . $regex . '$';
    }

    private static function literal( string $char ): string {
        return str_contains( '\\^$.|?*+()[]{}/', $char ) ? '\\' . $char : $char;
    }
}
