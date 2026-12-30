<?php
/** Compatibility rules for storefront, account, translation, and form plugins. */

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

final class YSCacheIntegrations {

	/** YS CART 記下訪客從哪裡來的回呼（init 20）。 */
	private const YS_CART_SOURCE = [ 'YangSheep\Ecommerce\Analytics\YSOrderAttribution', 'maybe_capture_visit' ];
	public const YS_CART_PAGES = [ 'cart', 'checkout', 'thankyou', 'dashboard', 'login', 'register', 'order_lookup', 'coupon_center' ];
	/** urlForLanguage() 轉換期間掛上的篩選器（自己的閉包，移除時不會拿掉 TranslatePress 或其他外掛掛上的同名篩選器）。 */
	private static ?\Closure $frontEndHomeUrls = null;
	/** 舊版 SEO Pack 翻譯 slug 的物件（legacySlugHooks()：這次請求 TranslatePress 沒有掛上自己的物件時才建立）。 */
	private static ?object $legacySlugs = null;
	/** 這次請求在 wp 階段比對過的 ?v= 值 => 是否就是 WooCommerce 算出的所在地雜湊（geolocationHashAccepted()）。 */
	private static array $geolocationHashes = [];
	/** Polylang 依訪客的偏好決定這一頁的語言（languageAsked()、polylangHome()）。 */
	private static bool $languageAsked = false;
	/** Fluent Forms 的 nonce：表單的隱藏欄位（網站開啟驗證才檢查），以及開啟「權杖式防垃圾」時向伺服器要權杖用的（一定檢查）。 */
	private const FLUENT_FORM_NONCE = 'fluentform-submit-form';
	private const FLUENT_TOKEN_NONCE = 'fluentform_generate_token_nonce';
	/** 這次請求產生過的 nonce：動作 => [ 有效期的一半, 目前半週期結束的時間 ]（sawNonce()）。 */
	private static array $nonces = [];
	/** Meta 進階比對會帶入的個人資料欄位。 */
	/** 真正的個人資料欄位。external_id 是 PixelYourSite 以 cookie 產生的識別碼，瀏覽器端會換成訪客自己的值，不在此列。 */
	private const PERSONAL_MATCHING_KEYS = [ 'em', 'ph', 'fn', 'ln', 'ct', 'st', 'zp', 'db', 'ge', 'country' ];
	private const WC_DYNAMIC_SHORTCODES = [ 'woocommerce_cart', 'woocommerce_checkout', 'woocommerce_my_account', 'woocommerce_order_tracking' ];
	private const WC_DYNAMIC_BLOCKS = [ 'woocommerce/cart', 'woocommerce/checkout', 'woocommerce/order-confirmation-status' ];
	/** TRP_Machine_Translator::is_crawler() 的 User-Agent 規則（篩選器 trp_machine_translator_crawlers 的預設值）。 */
	private const TRP_CRAWLERS = 'rambler|abacho|acoi|accona|aspseek|altavista|estyle|scrubby|lycos|geona|ia_archiver|alexa|sogou|skype|facebook|twitter|pinterest|linkedin|naver|bing|google|yahoo|duckduckgo|yandex|baidu|teoma|xing|java\/1.7.0_45|bot|crawl|slurp|spider|mediapartners|\sask\s|\saol\s';
	private const FORM_PLUGINS = [
		'wpforms' => [
			'version'    => 'WPFORMS_VERSION',
			'label'      => 'WPForms',
			'shortcodes' => 'wpforms',
			'blocks'     => 'wpforms/(?:form-selector|divi-form-selector)',
			'form_class' => 'wpforms-form',
			'field'      => 'wpforms[id]',
		],
		'fluentform' => [
			'version'    => 'FLUENTFORM_VERSION',
			'label'      => 'Fluent Forms',
			'shortcodes' => 'fluentform|fluentform_payments|fluentform_payment_view',
			'blocks'     => 'fluentfom/guten-block',
			'form_class' => 'frm-fluent-form',
			'field'      => '_fluentformnonce',
		],
		'jetformbuilder' => [
			'version'    => 'JET_FORM_BUILDER_VERSION',
			'label'      => 'JetFormBuilder',
			'shortcodes' => 'jet_fb_form',
			'blocks'     => 'jet-forms/form-block',
			'form_class' => 'jet-form-builder',
			'field'      => '_jet_engine_booking_form_id',
		],
		'contact-form-7' => [
			'version'    => 'WPCF7_VERSION',
			'label'      => 'Contact Form 7',
			'shortcodes' => 'contact-form-7|contact-form',
			'blocks'     => 'contact-form-7/contact-form-selector',
			'form_class' => 'wpcf7-form',
			'field'      => '_wpcf7',
		],
	];

	/**
	 * TranslatePress 各已發布語言的對應網址，以原網址為鍵；與原網址相同的不列入。TranslatePress 不在時回傳空陣列。
	 * 「不翻譯某些路徑」之下能在沒有語言前綴的網址看的頁面（plainAddress()），也列入那個網址：「預設語言也使用子目錄」時，前台請求
	 * （結帳扣庫存、訪客留言）與 WP-CLI 裡的固定網址帶著語言前綴，每種語言換出的也都有前綴，清除會漏掉它。
	 *
	 * @return array<string,string[]>
	 */
	public static function translatedUrls( array $urls ): array {
		if ( ! is_callable( [ '\TRP_Translate_Press', 'get_trp_instance' ] ) ) {
			return [];
		}
		$converter = \TRP_Translate_Press::get_trp_instance()->get_component( 'url_converter' );
		if ( ! is_object( $converter ) || ! is_callable( [ $converter, 'get_url_for_language' ] ) ) {
			return [];
		}
		$languages = self::publishedLanguages();
		$translated = [];
		foreach ( $urls as $url ) {
			if ( ! is_string( $url ) ) {
				continue;
			}
			foreach ( $languages as $language ) {
				// 轉換或它觸發的篩選器出錯時只略過這個網址的這個語言，不讓清除或預載整個中斷。
				try {
					$variant = self::urlForLanguage( $converter, $language, $url );
				} catch ( \Throwable $failure ) {
					continue;
				}
				if ( is_string( $variant ) && $variant !== '' && $variant !== $url ) {
					$translated[ $url ][] = $variant;
				}
			}
			try {
				$path = self::plainAddress( $url )['path'] ?? null;
			} catch ( \Throwable $failure ) {
				$path = null;
			}
			if ( $path !== null && preg_match( '~\A[a-z][a-z0-9+.-]*://[^/?#]+~i', $url, $site ) === 1 ) {
				$plain = $site[0] . $path;
				if ( $plain !== $url && ! in_array( $plain, $translated[ $url ] ?? [], true ) ) {
					$translated[ $url ][] = $plain;
				}
			}
		}
		return $translated;
	}

	/**
	 * 啟用了 Weglot 或 ConveyThis：翻譯頁有自己的網址，翻譯過的 slug 存在它們的服務（/product/soap/ 的法文頁可能是
	 * /fr/product/savon/），translatedUrls() 換算不出來。內容變更或隱藏內容時無法逐頁清除這些翻譯頁，改為清除全站；
	 * 只有庫存變更時照舊只清相關頁面，翻譯頁到期後更新。
	 */
	public static function hasUnmappedTranslations(): bool {
		return defined( 'WEGLOT_VERSION' ) || class_exists( '\ConveyThis', false );
	}

	/** TranslatePress 已發布的語言代碼（設定值裡格式正確的）。 */
	public static function publishedLanguages(): array {
		$settings = (array) get_option( 'trp_settings', [] );
		return array_values( array_filter( (array) ( $settings['publish-languages'] ?? [] ),
			static fn ( $language ): bool => is_string( $language ) && preg_match( '/\A[a-zA-Z0-9_-]{1,32}\z/', $language ) === 1 ) );
	}

	/**
	 * 把多語外掛的翻譯網址換回網站預設語言的網址（預載據此判斷內容類型）：TranslatePress 以它的網址轉換器換回（SEO Pack 翻譯的
	 * slug 也會換回原文）；Polylang 去掉語言前綴（各語言的分類彙整與預設語言共用改寫前綴，文章與頁面 url_to_postid() 本來就認得）。
	 * 換不出來、或沒有這些外掛時回傳 null。
	 */
	public static function defaultLanguageUrl( string $url ): ?string {
		if ( is_callable( [ '\TRP_Translate_Press', 'get_trp_instance' ] ) ) {
			$converter = \TRP_Translate_Press::get_trp_instance()->get_component( 'url_converter' );
			$settings = (array) get_option( 'trp_settings', [] );
			$default = is_string( $settings['default-language'] ?? null ) ? $settings['default-language'] : '';
			if ( is_object( $converter ) && is_callable( [ $converter, 'get_url_for_language' ] ) && preg_match( '/\A[a-zA-Z0-9_-]{1,32}\z/', $default ) === 1 ) {
				try {
					$original = self::urlForLanguage( $converter, $default, $url );
				} catch ( \Throwable $failure ) {
					$original = null;
				}
				if ( is_string( $original ) && $original !== '' && $original !== $url ) {
					return $original;
				}
			}
		}
		if ( function_exists( 'pll_languages_list' ) ) {
			$parts = parse_url( $url );
			$path = is_array( $parts ) ? (string) ( $parts['path'] ?? '' ) : '';
			$home = rtrim( (string) parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
			foreach ( (array) pll_languages_list( [ 'fields' => 'slug' ] ) as $slug ) {
				$prefix = $home . '/' . ( is_string( $slug ) ? $slug : '' ) . '/';
				if ( is_string( $slug ) && $slug !== '' && str_starts_with( $path, $prefix ) ) {
					return ( isset( $parts['scheme'], $parts['host'] ) ? $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) : '' )
						. $home . '/' . substr( $path, strlen( $prefix ) );
				}
			}
		}
		return null;
	}

	/**
	 * TranslatePress「預設語言也使用子目錄」（add-subdirectory-to-default-language）時，去掉路徑開頭的預設語言前綴
	 * （/en/hello-world/ 換成 /hello-world/）；沒有這個設定或沒有前綴時原樣回傳。WP-Cron 裡 TranslatePress 不處理語言前綴，
	 * url_to_postid() 與分類前綴都要以沒有前綴的路徑判斷。前台請求與 WP-CLI 裡 home_url() 帶著語言前綴，所以用 homePath()。
	 */
	public static function withoutDefaultLanguagePrefix( string $path ): string {
		$settings = function_exists( 'get_option' ) ? (array) get_option( 'trp_settings', [] ) : [];
		$default = is_string( $settings['default-language'] ?? null ) ? $settings['default-language'] : '';
		$slug = is_array( $settings['url-slugs'] ?? null ) && is_string( $settings['url-slugs'][ $default ] ?? null ) ? trim( $settings['url-slugs'][ $default ], '/' ) : '';
		if ( ( $settings['add-subdirectory-to-default-language'] ?? '' ) !== 'yes' || $slug === '' ) {
			return $path;
		}
		$home = self::homePath();
		$prefix = $home . '/' . $slug;
		if ( strcasecmp( rtrim( $path, '/' ), $prefix ) === 0 ) {
			return $home . '/';
		}
		return stripos( $path, $prefix . '/' ) === 0 ? $home . '/' . substr( $path, strlen( $prefix ) + 1 ) : $path;
	}

	/** 網站位址（home 選項）的路徑，結尾不帶斜線；網站在網域根目錄時是空字串。TranslatePress 會替 home_url() 加上語言前綴。 */
	private static function homePath(): string {
		return rtrim( (string) parse_url( (string) get_option( 'home', '' ), PHP_URL_PATH ), '/' );
	}

	/**
	 * TranslatePress 進階設定「不翻譯某些路徑」（translateable_content）之下，頁面沒有語言前綴的網址（路徑與查詢字串）：
	 * - 不翻譯的頁面只有這個網址能看，每種語言的網址（包括預設語言的子目錄）都轉址到它。
	 * - 「只翻譯某些路徑」時，有翻譯的頁面也能在這個網址看（預設語言使用子目錄時，反而是子目錄轉址到它）。
	 * 沒有這個設定，或頁面照一般規則處理時回傳 null。是否翻譯由 TranslatePress 自己的函式判斷：它先從網址開頭拿掉 home_url()。
	 *
	 * @return array{path:string,translated:bool}|null
	 */
	public static function plainAddress( string $url ): ?array {
		$rules = get_option( 'trp_advanced_settings', [] )['translateable_content'] ?? [];
		$check = 'trp_exclude_include_do_not_redirect_on_excluded_pages';
		if ( empty( $rules['paths'] ) || ! function_exists( $check ) ) {
			return null;
		}
		$default = get_option( 'trp_settings', [] )['default-language'] ?? '';
		$parts = parse_url( self::defaultLanguageUrl( $url ) ?? $url );
		$path = self::withoutDefaultLanguagePrefix( (string) ( $parts['path'] ?? '/' ) ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		$translated = $check( true, $default, home_url( substr( $path, strlen( self::homePath() ) ) ) ) !== false;
		return ! $translated || ( $rules['option'] ?? '' ) === 'include' ? [ 'path' => $path, 'translated' => $translated ] : null;
	}

	/**
	 * Polylang 之下，內容所屬語言的首頁與彙整。文章與分類的固定網址本來就是自己語言的，其他網址在後台、REST、WP-CLI 與 WP-Cron 裡
	 * 卻是預設語言的寫法（前台請求則是目前的語言），清除時會漏掉內容自己語言的那一份。
	 * $pages 是以頁面呈現的彙整（文章列表頁、商店頁）：清它的翻譯，翻譯可以有自己的 slug，不能只換語言前綴。$archives 是其他彙整
	 * （自訂文章類型、作者與日期）：換成那個語言的前綴。沒有語言的內容（沒有勾選翻譯的文章類型或分類，例如免費版 Polylang 的
	 * WooCommerce 商品）可能出現在每種語言，每種語言都列入。沒有 Polylang 時回傳空陣列；換算出錯時只略過那個語言。
	 *
	 * @param string   $kind     'post' 或 'term'。
	 * @param int[]    $pages
	 * @param array    $archives 網址；沒有彙整的文章類型可能是 false。
	 * @return string[]
	 */
	public static function polylangUrls( string $kind, int $id, array $pages, array $archives = [] ): array {
		$owner = $kind === 'term' ? 'pll_get_term_language' : 'pll_get_post_language';
		if ( ! function_exists( $owner ) || ! function_exists( 'pll_languages_list' ) || ! function_exists( 'PLL' ) ) {
			return [];
		}
		$urls = [];
		try {
			$language = $owner( $id );
			$languages = is_string( $language ) && $language !== '' ? [ $language ] : array_filter( (array) pll_languages_list(), 'is_string' );
		} catch ( \Throwable $failure ) {
			return [];
		}
		foreach ( $languages as $slug ) {
			try {
				$urls[] = pll_home_url( $slug );
				foreach ( $pages as $page ) {
					$translation = get_post( (int) pll_get_post( (int) $page, $slug ) );
					if ( $translation instanceof \WP_Post && $translation->post_status === 'publish' ) {
						$urls[] = get_permalink( $translation );
					}
				}
				$object = PLL()->model->get_language( $slug );
				foreach ( is_object( $object ) ? array_filter( $archives, 'is_string' ) : [] as $url ) {
					$urls[] = PLL()->links_model->switch_language_in_link( $url, $object );
				}
			} catch ( \Throwable $failure ) {
				continue;
			}
		}
		return array_values( array_filter( $urls, 'is_string' ) );
	}

	/**
	 * Polylang：這篇文章或頁面其他語言版本的 ID（不限狀態）。沒有 Polylang 時是空陣列。
	 *
	 * @return int[]
	 */
	public static function polylangTranslations( int $postId ): array {
		if ( ! function_exists( 'pll_get_post_translations' ) ) {
			return [];
		}
		try {
			$translations = array_map( 'intval', array_values( (array) pll_get_post_translations( $postId ) ) );
		} catch ( \Throwable $failure ) {
			return [];
		}
		return array_values( array_filter( $translations, static fn ( int $id ): bool => $id > 0 && $id !== $postId ) );
	}

	/**
	 * 多語外掛的語言網域：TranslatePress Multiple Domains 啟用的網域（小寫主機名稱）。drop-in 只服務網站本身的網域；
	 * 關閉提前快取時這些網域的頁面由 WordPress 內的本機快取送出，清除時以路徑清除它們的本機副本（不送 CDN、不預載）。
	 * 其他把頁面放在別的網域、而且 WordPress 以該網域為 home_url() 的外掛，可以用 ys_cache_language_hosts 篩選器加入，
	 * 清除時同樣接受這些網域的網址。
	 *
	 * @return string[]
	 */
	public static function languageHosts(): array {
		$hosts = self::languageHostsFrom( function_exists( 'get_option' ) ? get_option( 'trp_settings', [] ) : [] );
		if ( function_exists( 'apply_filters' ) ) {
			$hosts = self::hostNames( (array) apply_filters( 'ys_cache_language_hosts', $hosts ) );
		}
		return $hosts;
	}

	/**
	 * TranslatePress 設定（trp_settings）裡 Multiple Domains 啟用的語言網域，不套用篩選器：drop-in 設定只能用穩定的已存資料。
	 *
	 * @return string[]
	 */
	public static function languageHostsFrom( $settings ): array {
		$hosts = [];
		$mappings = is_array( $settings ) && is_array( $settings['trp-multiple-domains'] ?? null ) ? $settings['trp-multiple-domains'] : [];
		foreach ( $mappings as $mapping ) {
			$domain = is_array( $mapping ) && ! empty( $mapping['enabled'] ) && is_string( $mapping['domain'] ?? null ) ? trim( $mapping['domain'] ) : '';
			$host = $domain !== '' ? parse_url( str_contains( $domain, '://' ) ? $domain : 'https://' . $domain, PHP_URL_HOST ) : null;
			if ( is_string( $host ) && $host !== '' ) {
				$hosts[] = $host;
			}
		}
		return self::hostNames( $hosts );
	}

	/** 小寫、去除重複與不合格的主機名稱。 */
	private static function hostNames( array $hosts ): array {
		$hosts = array_map( static fn ( $host ): string => is_string( $host ) ? strtolower( trim( $host ) ) : '', $hosts );
		return array_values( array_unique( array_filter( $hosts, static fn ( string $host ): bool => preg_match( '/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/', $host ) === 1 ) ) );
	}

	/**
	 * 以 TranslatePress 取得網址在某個語言的寫法，結果與前台相同。TranslatePress 在後台（包括後台發出的 REST 請求，例如區塊編輯器
	 * 儲存）不替 home_url() 加語言前綴；舊版 SEO Pack 的相容轉換以 get_permalink() 產生各語言網址，在後台就會少了語言前綴
	 * （/de/hallo/ 變成 /hallo/），清除時清不到。TranslatePress 自己在後台取得語言網址時，也以 trp_add_language_to_home_url_check_for_admin
	 * 暫時關掉這個檢查（只在這次轉換期間，不影響其他程式）。
	 * 另外補上這次請求裡 TranslatePress 沒有掛的篩選器，轉換後只移除自己掛上的：
	 * - WP-Cron 與命令列：前台的 home_url 篩選器（define_frontend_hooks() 直接返回）。
	 * - 「只翻譯某些路徑」時，TranslatePress 在沒有列出的路徑上不執行，包括 REST 請求（區塊編輯器儲存）、WP-Cron 與命令列：
	 *   SEO Pack 換成翻譯後 slug 的篩選器（新版與舊版 SEO Pack 的寫法不同）。少了它只換得出原文的 slug，清除時清不到翻譯頁，
	 *   預載也只排入會轉址的網址。
	 *
	 * @return mixed TranslatePress 回傳的網址。
	 */
	public static function urlForLanguage( object $converter, string $language, string $url ) {
		self::$frontEndHomeUrls ??= static fn (): bool => false;
		$hooks = [];
		if ( function_exists( 'add_filter' ) && function_exists( 'remove_filter' ) ) {
			$hooks[] = [ 'trp_add_language_to_home_url_check_for_admin', self::$frontEndHomeUrls, 99, 1 ];
			$seoPack = [ '\TRP_IN_Seo_Pack', 'get_seo_pack_instance' ];
			foreach ( function_exists( 'has_filter' ) ? [
				[ 'home_url', [ $converter, 'add_language_to_home_url' ], 1, 4 ],
				[ 'trp_get_url_for_language', [ is_callable( $seoPack ) ? ( $seoPack()->slug_manager ?? null ) : null, 'get_slug_translated_url_for_language' ], 10, 3 ],
				...self::legacySlugHooks(),
			] : [] as $hook ) {
				if ( is_callable( $hook[1] ) && has_filter( $hook[0], $hook[1] ) === false ) {
					$hooks[] = $hook;
				}
			}
		}
		foreach ( $hooks as $hook ) {
			add_filter( ...$hook );
		}
		try {
			$variant = $converter->get_url_for_language( $language, $url, '' );
		} finally {
			foreach ( $hooks as $hook ) {
				remove_filter( $hook[0], $hook[1], $hook[2] );
			}
		}
		// 命令列沒有 HTTPS 時 TranslatePress 以 http:// 產生同主機、同連接埠的網址：沿用原網址的 scheme。
		if ( is_string( $variant ) ) {
			$from = parse_url( $url );
			$to = parse_url( $variant );
			if ( is_array( $from ) && is_array( $to ) && isset( $from['scheme'], $from['host'], $to['scheme'], $to['host'] )
				&& strcasecmp( $from['host'], $to['host'] ) === 0 && strcasecmp( $from['scheme'], $to['scheme'] ) !== 0
				&& ( $from['port'] ?? null ) === ( $to['port'] ?? null ) ) {
				$variant = $from['scheme'] . substr( $variant, strlen( $to['scheme'] ) );
			}
		}
		return is_string( $variant ) ? self::withoutAddedSlash( $variant, $url ) : $variant;
	}

	/**
	 * 固定網址結尾沒有斜線的網站（/%postname%）：TranslatePress 替各語言的網址一律補上結尾斜線，網站再把它轉址到沒有斜線的網址。
	 * 預載會只拿到轉址，CDN 清除的也不是訪客看到的網址，所以照原網址拿掉補上的斜線。各語言的首頁與原本就有斜線的網址不動。
	 */
	private static function withoutAddedSlash( string $variant, string $url ): string {
		global $wp_rewrite;
		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( ( $wp_rewrite->use_trailing_slashes ?? true ) || str_ends_with( $path, '/' ) || $path === self::homePath() ) {
			return $variant;
		}
		$address = substr( $variant, 0, strcspn( $variant, '?#' ) );
		return rtrim( $address, '/' ) . substr( $variant, strlen( $address ) );
	}

	/**
	 * 舊版 SEO Pack（進階設定 load_legacy_seo_pack）換成翻譯後 slug 的篩選器，優先序與參數數量照它自己的寫法。它沒有提供取得物件的
	 * 方法：TranslatePress 在這次請求已經掛上時用它掛的物件（才比對得出不必再掛），否則以 TranslatePress 的設定建立一個。
	 *
	 * @return array<int,array{0:string,1:array{0:object,1:string},2:int,3:int}>
	 */
	private static function legacySlugHooks(): array {
		global $wp_filter;
		$class = '\TRP_IN_SP_Slug_Manager';
		if ( ! class_exists( $class, false ) || ! method_exists( $class, 'translate_slug_for_posts' ) ) {
			return [];
		}
		$slugs = null;
		foreach ( is_object( $wp_filter['post_link'] ?? null ) ? ( $wp_filter['post_link']->callbacks[99] ?? [] ) : [] as $hook ) {
			if ( is_array( $hook['function'] ?? null ) && $hook['function'][0] instanceof $class ) {
				$slugs = $hook['function'][0];
			}
		}
		if ( $slugs === null && self::$legacySlugs === null ) {
			$settings = \TRP_Translate_Press::get_trp_instance()->get_component( 'settings' );
			self::$legacySlugs = is_object( $settings ) ? new $class( $settings->get_settings() ) : null;
		}
		$slugs ??= self::$legacySlugs;
		return $slugs === null ? [] : [
			[ 'post_link', [ $slugs, 'translate_slug_for_posts' ], 99, 3 ],
			[ 'post_type_link', [ $slugs, 'translate_slug_for_posts' ], 99, 3 ],
			[ 'get_page_uri', [ $slugs, 'translate_slugs_for_pages' ], 10, 2 ],
			[ 'trp_get_url_for_language', [ $slugs, 'filter_language_switcher_link' ], 10, 3 ],
		];
	}

	/**
	 * 各網址第 2 頁以後所屬、卻不在原網址清除群組裡的群組，以群組路徑表示（…/<分頁前綴>/，清除時只清這個群組本身）：
	 * - TranslatePress SEO Pack 也翻譯分頁前綴（/de/seite/2/）：這種分頁副本的群組是 /de/seite，不在 /de/ 底下。
	 * - 網站把分頁前綴改成 page 以外的寫法（$wp_rewrite->pagination_base，例如 seite）：清除群組只去掉 /page/N，
	 *   /category/x/seite/2/ 的群組是 /category/x/seite。
	 * 分頁前綴是 page 的寫法與原網址同一個群組，不列入；帶查詢字串的網址也不列入。回傳的是群組路徑而不是 /2/ 本身：
	 * YSCacheEarlyStore::purgeGroups() 對數字結尾的路徑會多清一個以它為名的群組，分頁路徑的這種群組不可能有頁面。
	 *
	 * @return string[]
	 */
	public static function paginationGroupPaths( array $urls ): array {
		global $wp_rewrite;
		$base = is_object( $wp_rewrite ) && is_string( $wp_rewrite->pagination_base ?? null ) ? $wp_rewrite->pagination_base : '';
		if ( $base === '' ) {
			return [];
		}
		$pages = [];
		foreach ( $urls as $url ) {
			if ( is_string( $url ) && wp_parse_url( $url, PHP_URL_QUERY ) === null ) {
				$pages[] = trailingslashit( $url ) . $base . '/2/';
			}
		}
		$candidates = strtolower( $base ) === 'page' ? [] : $pages;
		foreach ( self::translatedUrls( $pages ) as $variants ) {
			foreach ( $variants as $variant ) {
				if ( is_string( $variant ) ) {
					$candidates[] = $variant;
				}
			}
		}
		$paths = [];
		foreach ( $candidates as $page ) {
			$path = (string) wp_parse_url( $page, PHP_URL_PATH );
			if ( preg_match( '~\A(/(?:.*/)?)[0-9]+/?\z~', $path, $match ) === 1 && preg_match( '~/page/\z~i', $match[1] ) !== 1 ) {
				$paths[] = $match[1];
			}
		}
		return array_values( array_unique( $paths ) );
	}

	public static function cookiePrefixes(): array {
		return [
			'wordpress_logged_in_', 'wordpress_sec_', 'wp-postpass_', 'comment_author_',
			'wp_woocommerce_session_', 'woocommerce_items_in_cart', 'woocommerce_cart_hash',
			'ys_ec_session', 'ys_ec_tks_', '__Host-ys_ec_coupon_handoff', 'trp_language',
		];
	}

	public static function isPublicCookie( string $name, $value ): bool {
		// YS TranslatePress Addons uses this pair only in JavaScript to remember dismissal.
		return $name === 'ys_tp_ald' && $value === '1'
			&& class_exists( '\YangSheep\TPAddons\Support\YSTPAddonsModules' );
	}

	/**
	 * 這次請求不能共用快取。
	 *
	 * @param bool $cacheFirst 提前快取寫入端（先快取）：頁面上的表單不再讓整頁略過；
	 *                         這次渲染才建立的 WooCommerce 工作階段改在輸出時判斷（購物車是空的就照常共用）。
	 */
	public static function bypass( bool $localContactForm = false, bool $fragments = false, bool $cacheFirst = false ): bool {
		// YS CART localizes this header's value into storefront scripts during an HTML render.
		if ( ! empty( $_SERVER['HTTP_X_YS_GUEST_TOKEN'] )
			|| ! empty( $_SERVER['HTTP_X_WP_NONCE'] ) || ! empty( $_SERVER['HTTP_CART_TOKEN'] ) ) {
			return true;
		}

		// 翻譯服務替某個語言抓原文頁、請求看得到 Weglot 的未公開語言或編輯中的翻譯，或 WordPress 當成 JSON、XML 的請求：外掛依這些標頭
		// 改變頁面。提前快取的讀取器與寫入端已依標頭分開存放或略過（YSCacheEarlyRequest），其他快取層只看網址，不能共用。
		if ( ! $cacheFirst && ( YSCacheEarlyRequest::dataRequest( $_SERVER ) ||
			array_intersect_key( $_SERVER, array_flip( [ ...YSCacheEarlyRequest::TRANSLATION_HEADERS, 'HTTP_WEGLOT_PRIVATE', 'HTTP_WG_EDITOR_SESSION' ] ) ) ) ) {
			return true;
		}

		foreach ( [ 'LOGGED_IN_COOKIE', 'AUTH_COOKIE', 'SECURE_AUTH_COOKIE' ] as $cookie ) {
			if ( defined( $cookie ) && isset( $_COOKIE[ constant( $cookie ) ] ) ) {
				return true;
			}
		}

		if ( function_exists( 'WC' ) ) {
			if ( is_cart() || is_checkout() || is_account_page() || is_wc_endpoint_url() ) {
				return true;
			}
			$session = WC()->session;
			if ( ! $cacheFirst && is_object( $session ) && is_callable( [ $session, 'has_session' ] ) && $session->has_session() ) {
				return true;
			}
		}

		$post = get_queried_object();
		if ( ! $cacheFirst && $post instanceof \WP_Post && self::formContentRequiresBypass( $post->post_content, $localContactForm, $fragments ) ) {
			return true;
		}

		if ( defined( 'YS_ECOMMERCE_VERSION' ) && get_query_var( 'ys_ec_checkout_partition', '' ) !== '' ) {
			return true;
		}

		return $post instanceof \WP_Post && self::privatePost( $post );
	}

	/**
	 * 這篇內容屬於某位訪客：YS CART 的購物車、結帳、會員等頁面（設定的頁面或短代碼），
	 * 或含 WooCommerce 購物車、結帳、帳戶的短代碼與區塊。寫入端不共用，預載也不排入。
	 *
	 * @param object $post WP_Post，或至少有 ID 與 post_content 的物件。
	 */
	public static function privatePost( object $post ): bool {
		$id = (int) ( $post->ID ?? 0 );
		$content = (string) ( $post->post_content ?? '' );
		if ( defined( 'YS_ECOMMERCE_VERSION' ) ) {
			foreach ( self::YS_CART_PAGES as $page ) {
				if ( ( $id > 0 && $id === (int) get_option( 'ys_ec_page_' . $page . '_id', 0 ) ) || has_shortcode( $content, 'ys_ec_' . $page ) ) {
					return true;
				}
			}
		}
		if ( function_exists( 'WC' ) ) {
			foreach ( self::WC_DYNAMIC_SHORTCODES as $shortcode ) {
				if ( has_shortcode( $content, $shortcode ) ) {
					return true;
				}
			}
			foreach ( self::WC_DYNAMIC_BLOCKS as $block ) {
				if ( has_block( $block, $content ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Return the slugs and display names of loaded form plugins. */
	public static function formPlugins(): array {
		$active = [];
		foreach ( self::FORM_PLUGINS as $slug => $plugin ) {
			if ( defined( $plugin['version'] ) ) {
				$active[ $slug ] = $plugin['label'];
			}
		}
		return $active;
	}

	public static function activeModules(): array {
		$modules = self::formPlugins();
		foreach ( [
			'WooCommerce' => function_exists( 'WC' ),
			// 免費版只定義 PYS_FREE_VERSION，與 Pro 版共用 PixelYourSite\PYS()。
			'PixelYourSite' => function_exists( 'PixelYourSite\\PYS' ),
			'YS CART' => defined( 'YS_ECOMMERCE_VERSION' ),
			'Blocksy' => function_exists( 'get_template' ) && get_template() === 'blocksy',
			'TranslatePress' => class_exists( '\TRP_Translate_Press' ),
			'YS TranslatePress Addons' => class_exists( '\YangSheep\TPAddons\Support\YSTPAddonsModules' ),
		] as $module => $active ) {
			if ( $active ) {
				$modules[] = $module;
			}
		}
		return array_values( $modules );
	}

	/** Check a post's own content without running shortcodes or fetching associated records. */
	public static function formContentRequiresBypass( string $content, bool $localContactForm = false, bool $fragments = false ): bool {
		if ( ! str_contains( $content, '[' ) && ! str_contains( $content, '<!--' ) ) {
			return false;
		}

		$seen = false;
		foreach ( self::FORM_PLUGINS as $slug => $plugin ) {
			if ( ! defined( $plugin['version'] ) ) {
				continue;
			}

			$pattern = '~(?<!\[)\[(?:' . $plugin['shortcodes'] . ')(?=[\s/\]])'
				. '|<!--\s+wp:(?:' . $plugin['blocks'] . ')(?=[\s/])~';
			if ( preg_match( $pattern, $content ) === 1 ) {
				if ( ! $localContactForm || $seen ) {
					return true;
				}
				$seen = true;
				if ( $slug === 'contact-form-7' ) {
					if ( ! self::supportsPublicContactForms() ) {
						return true;
					}
				} elseif ( ! $fragments || ! YSCachePublicForms::available( $slug === 'jetformbuilder' ? 'jet_fb_form' : $slug ) ||
					( $slug === 'fluentform' && preg_match( '~(?<!\[)\[fluentform_(?:payments|payment_view)(?=[\s/\]])~', $content ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	private static function hasRenderedDynamicForm( string $html, bool $localContactForm ): bool {
		$form_classes = [];
		$form_fields = [];
		foreach ( self::FORM_PLUGINS as $slug => $plugin ) {
			if ( ! defined( $plugin['version'] ) || ( $localContactForm && $slug === 'contact-form-7' ) ) {
				continue;
			}

			if ( str_contains( $html, $plugin['form_class'] ) ) {
				$form_classes[] = $plugin['form_class'];
			}
			if ( str_contains( $html, $plugin['field'] ) ) {
				$form_fields[ $plugin['field'] ] = true;
			}
		}
		if ( ! $form_classes && ! $form_fields ) {
			return false;
		}

		// Confirm actual markup so mentions in JavaScript, CSS, or text do not disable caching.
		$tags = new \WP_HTML_Tag_Processor( $html );
		$fluent_conversational = defined( 'FLUENTFORM_VERSION' ) && str_contains( $html, 'ff_conv_app' );
		while ( $tags->next_tag() ) {
			$tag = $tags->get_tag();
			if ( 'FORM' === $tag ) {
				foreach ( $form_classes as $form_class ) {
					if ( $tags->has_class( $form_class ) ) {
						return true;
					}
				}
			} elseif ( 'DIV' === $tag && $fluent_conversational && $tags->has_class( 'ff_conv_app' )
				&& $tags->has_class( 'frm-fluent-form' ) ) {
				// Fluent Forms can mount the entire conversational form with JavaScript.
				return true;
			} elseif ( 'INPUT' === $tag && $form_fields && strtolower( (string) $tags->get_attribute( 'type' ) ) === 'hidden' ) {
				$name = $tags->get_attribute( 'name' );
				if ( is_string( $name ) && ( isset( $form_fields[ $name ] ) || (
					isset( $form_fields['_fluentformnonce'] ) && preg_match( '/\A_fluentform_[0-9]+_fluentformnonce\z/', $name ) === 1
				) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	public static function supportsPublicContactForms(): bool {
		if ( ! defined( 'WPCF7_VERSION' ) || ! is_callable( [ '\WPCF7_ContactForm', 'get_instance' ] ) ||
			preg_match( '/\A6\.2(?:\.[0-9]+)?\z/', WPCF7_VERSION ) !== 1 ) {
			return false;
		}
		foreach ( [ '\WPCF7_RECAPTCHA', '\WPCF7_Turnstile' ] as $service ) {
			if ( is_callable( [ $service, 'get_instance' ] ) && $service::get_instance()->is_active() ) {
				return false;
			}
		}

		global $wp_filter;
		$trusted = [
			'wpcf7_form_elements' => [ 'wpcf7_turnstile_prepend_widget' ],
			'wpcf7_form_tag_data_option' => [ 'wpcf7_listo' ],
			'wpcf7_form_hidden_fields' => [ 'wpcf7_recaptcha_add_hidden_fields' ],
			'wpcf7_form_class_attr' => [ 'wpcf7_acceptance_form_class_attr' ],
			'wpcf7_form_enctype' => [ 'wpcf7_file_form_enctype_filter' ],
			'wpcf7_form_tag' => [], 'wpcf7_form_action_url' => [], 'wpcf7_form_additional_atts' => [],
			'wpcf7_form_id_attr' => [], 'wpcf7_form_name_attr' => [], 'wpcf7_form_title_attr' => [],
			'wpcf7_form_autocomplete' => [], 'wpcf7_form_response_output' => [],
			'wpcf7_contact_form_properties' => [], 'wpcf7_contact_form_property_form' => [], 'wpcf7_form_tag_date_option' => [],
		];
		foreach ( $trusted as $hook => $functions ) {
			foreach ( $wp_filter[ $hook ]->callbacks ?? [] as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( ! in_array( $callback['function'], $functions, true ) ) {
						return false;
					}
				}
			}
		}
		return true;
	}

	private static function hasPrivateContactForms( string $html ): bool {
		if ( stripos( $html, 'wpcf7' ) === false ) {
			return false;
		}
		$tags = new \WP_HTML_Tag_Processor( $html );
		$hidden = null;
		$unitTag = '';
		$expected = [ '_wpcf7', '_wpcf7_version', '_wpcf7_locale', '_wpcf7_unit_tag', '_wpcf7_container_post', '_wpcf7_posted_data_hash' ];
		while ( $tags->next_tag( [ 'tag_closers' => 'visit' ] ) ) {
			$tag = $tags->get_tag();
			if ( $tags->has_class( 'wpcf7-subscribers-only' ) ) {
				return true;
			}
			if ( $tag === 'FORM' ) {
				if ( $tags->is_tag_closer() ) {
					if ( $hidden !== null && ! self::verifiedContactForm( $hidden, $expected, $unitTag ) ) {
						return true;
					}
					$hidden = null;
				} elseif ( $hidden !== null ) {
					return true;
				} elseif ( $tags->has_class( 'wpcf7-form' ) ) {
					$action = $tags->get_attribute( 'action' );
					$request = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
					if ( $tags->get_attribute( 'data-status' ) !== 'init' || $tags->get_attribute( 'method' ) !== 'post' ||
						! is_string( $action ) || ! str_starts_with( $action, $request . '#wpcf7-' ) ) {
						return true;
					}
					$hidden = [];
					$unitTag = substr( $action, strlen( $request ) + 1 );
				}
			} elseif ( $tag === 'INPUT' ) {
				$name = $tags->get_attribute( 'name' );
				$type = strtolower( (string) $tags->get_attribute( 'type' ) );
				if ( $hidden === null ) {
					if ( $name === '_wpcf7' ) {
						return true;
					}
				} elseif ( $type === 'hidden' ) {
					$value = $tags->get_attribute( 'value' );
					if ( ! in_array( $name, $expected, true ) || ! is_string( $value ) || isset( $hidden[ $name ] ) ) {
						return true;
					}
					$hidden[ $name ] = $value;
				} elseif ( in_array( $type, [ 'file', 'password' ], true ) ) {
					return true;
				}
			} elseif ( $hidden !== null && ( $tags->has_class( 'cf-turnstile' ) || $tags->has_class( 'wpcf7-turnstile' ) ||
				$tags->get_attribute( 'data-sitekey' ) !== null ) ) {
				return true;
			}
		}
		return $hidden !== null;
	}

	private static function verifiedContactForm( array $hidden, array $expected, string $unitTag ): bool {
		if ( count( $hidden ) !== count( $expected ) || $hidden['_wpcf7_version'] !== WPCF7_VERSION ||
			$hidden['_wpcf7_posted_data_hash'] !== '' || ! preg_match( '/\A[1-9][0-9]{0,10}\z/', $hidden['_wpcf7'] ) ||
			$hidden['_wpcf7_unit_tag'] !== $unitTag || ! preg_match( '/\Awpcf7-f' . $hidden['_wpcf7'] . '(?:-p[0-9]+)?-o[0-9]+\z/', $unitTag ) ) {
			return false;
		}
		$form = \WPCF7_ContactForm::get_instance( (int) $hidden['_wpcf7'] );
		if ( ! $form || $form->is_true( 'subscribers_only' ) || $form->in_demo_mode() ) {
			return false;
		}
		$fields = $form->scan_form_tags();
		foreach ( $fields as $field ) {
			if ( ! in_array( $field->basetype, [ 'text', 'email', 'url', 'tel', 'textarea', 'number', 'range', 'date', 'select', 'checkbox', 'radio', 'acceptance', 'submit' ], true ) ||
				$field->has_option( 'default' ) || $field->has_option( 'data' ) ) {
				return false;
			}
		}
		return $fields !== [];
	}

	/**
	 * 這次渲染因請求者而異，外掛卻沒有標示這一頁不能快取。存下後每位訪客看到的都是這一頁，所以不共用：
	 * - 網站還沒開放，這位請求者卻獲准看到一般頁面（admittedRequester()）。
	 * - 請求者是爬蟲，或來自站方封鎖的 IP，而少了一般訪客看得到的內容：外掛不輸出追蹤程式碼、同意聲明或廣告，不封鎖追蹤腳本，或不翻譯
	 *   新的文字。已經存好的頁面照常送給爬蟲。
	 * 能問外掛的都問外掛自己，與它輸出頁面時的判斷相同。
	 *
	 * @param string $html 送給訪客的完整頁面。
	 */
	public static function requesterSpecific( string $html ): bool {
		if ( self::admittedRequester() || self::untranslatedForCrawler() || self::trackingSuppressed( $html ) ) {
			return true;
		}
		// iubenda 不替爬蟲封鎖追蹤腳本。
		if ( class_exists( 'iubendaParser', false ) && function_exists( 'iubenda' ) && ! empty( \iubenda()->options['cs']['parse'] ) &&
			\iubendaParser::bot_detected() ) {
			return true;
		}
		// Cookie Notice 不對爬蟲顯示同意聲明；新版以 cn_is_bot 篩選器在 WP_CACHE 開啟時照常顯示。
		$notice = function_exists( 'Cookie_Notice' ) ? \Cookie_Notice() : null;
		if ( ! empty( $notice->options['general']['bot_detection'] ) && is_object( $notice->bot_detect ?? null ) &&
			apply_filters( 'cn_is_bot', $notice->bot_detect->is_crawler() ) ) {
			return true;
		}
		// Advanced Ads 可以設定不對爬蟲或某些 IP 顯示廣告（預設都關閉）。
		$ads = get_option( 'advanced-ads' );
		if ( ! empty( $ads['block-bots'] ) && ( is_callable( [ '\AdvancedAds\Utilities\Conditional', 'is_ua_bot' ] )
			? \AdvancedAds\Utilities\Conditional::is_ua_bot()
			: method_exists( '\Advanced_Ads', 'is_bot' ) && \Advanced_Ads::get_instance()->is_bot() ) ) {
			return true;
		}
		// 2.0 剛推出這個設定的版本以沒有前綴的函式取得 IP。
		$address = function_exists( 'advads_get_user_ip_address' ) ? 'advads_get_user_ip_address' : 'get_user_ip_address';
		return isset( $ads['hide-for-ip-address']['enabled'] ) && defined( 'ADVADS_VERSION' ) && function_exists( $address ) &&
			in_array( $address(), array_map( 'trim', explode( "\n", (string) ( $ads['hide-for-ip-address']['ips'] ?? '' ) ) ), true );
	}

	/**
	 * 維護模式、即將推出或全站密碼開著，這位請求者卻因為 IP 在允許清單上，或是獲准的爬蟲，看到一般頁面：存下就等於對所有人開放網站。
	 * 這些外掛對所有人開放的網址，以及模式關著時，照常寫入。
	 */
	private static function admittedRequester(): bool {
		$address = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
		// Password Protected：allow_ip_addresses() 傳回 false 表示這個 IP 不用輸入密碼（含站方以篩選器加入的範圍）。
		$gate = $GLOBALS['Password_Protected'] ?? null;
		if ( is_callable( [ $gate, 'allow_ip_addresses' ] ) && get_option( 'password_protected_status' ) && ! $gate->allow_ip_addresses( true ) ) {
			return true;
		}
		// LightStart（WP Maintenance Mode）：排除清單同時放網址片段與 IP，# 之後是註解，比對方式與 check_exclude() 相同。
		$mode    = is_callable( [ '\WP_Maintenance_Mode', 'get_instance' ] ) ? \WP_Maintenance_Mode::get_instance() : null;
		$general = $mode ? ( (array) $mode->get_plugin_settings() )['general'] ?? [] : [];
		if ( (int) ( $general['status'] ?? 0 ) === 1 ) {
			if ( $mode->check_search_bots() ) {
				return true;
			}
			foreach ( (array) ( $general['exclude'] ?? [] ) as $item ) {
				$item = trim( explode( '#', (string) $item )[0] );
				if ( $item && str_contains( $address, $item ) ) {
					return true;
				}
			}
		}
		// Maintenance（4.30 起）。
		$options = is_callable( [ '\MTNC', 'getInstance' ] ) ? (array) \MTNC::getInstance()->get_options() : [];
		if ( (string) ( $options['status'] ?? '' ) === '1' && ( ( (string) ( $options['excludese'] ?? '' ) === '1' && \MTNC::getInstance()->check_referrer() ) ||
			in_array( $address, array_map( 'trim', explode( "\n", (string) ( $options['ip_whitelist'] ?? '' ) ) ), true ) ) ) {
			return true;
		}
		// Minimal Coming Soon。
		$options = function_exists( 'csmm_get_options' ) && function_exists( 'csmm_check_referrer' ) ? (array) \csmm_get_options() : [];
		if ( (string) ( $options['status'] ?? '' ) === '1' && (string) ( $options['exclude_se'] ?? '' ) === '1' && \csmm_check_referrer() ) {
			return true;
		}
		// WP Maintenance。
		return function_exists( 'wpm_get_ip' ) && get_option( 'wp_maintenance_active' ) && in_array( $address, (array) get_option( 'wp_maintenance_ipaddresses' ), true );
	}

	/**
	 * PixelYourSite 沒有輸出追蹤程式碼（頁面上沒有 pysOptions），而且請求者是它判定的爬蟲、快取預載，或站方封鎖的 IP。
	 * 免費版與 Pro 版共用 PixelYourSite\PYS()。
	 */
	private static function trackingSuppressed( string $html ): bool {
		$plugin = function_exists( 'PixelYourSite\\PYS' ) && stripos( $html, 'pysOptions' ) === false ? \PixelYourSite\PYS() : null;
		if ( ! is_object( $plugin ) ) {
			return false;
		}
		foreach ( [ 'is_user_agent_bot', 'isCachePreload' ] as $method ) {
			if ( is_callable( [ $plugin, $method ] ) && $plugin->$method() ) {
				return true;
			}
		}
		return is_callable( [ $plugin, 'getOption' ] ) && is_callable( [ $plugin, 'get_user_ip' ] ) && $plugin->getOption( 'block_ip_enabled' ) &&
			in_array( $plugin->get_user_ip(), (array) $plugin->getOption( 'blocked_ips' ), true );
	}

	/**
	 * TranslatePress 的自動翻譯在渲染時才翻譯新的文字，而且預設不替爬蟲翻譯（「封鎖爬蟲」）：爬蟲先開到的翻譯頁可能還有原文。
	 * 規則與 TRP_Machine_Translator::is_crawler() 相同。它的設定精靈只存下 machine-translation，沒有存的 block-crawlers 是預設的 yes。
	 */
	private static function untranslatedForCrawler(): bool {
		global $TRP_LANGUAGE;
		if ( ! class_exists( '\TRP_Translate_Press' ) ) {
			return false;
		}
		$machine = get_option( 'trp_machine_translation_settings', [] );
		if ( ! is_array( $machine ) || ( $machine['machine-translation'] ?? '' ) !== 'yes' || ( $machine['block-crawlers'] ?? 'yes' ) !== 'yes' ||
			$TRP_LANGUAGE === ( get_option( 'trp_settings', [] )['default-language'] ?? '' ) ) {
			return false;
		}
		$crawlers = (string) apply_filters( 'trp_machine_translator_crawlers', self::TRP_CRAWLERS );
		return $crawlers !== '' && preg_match( '/' . $crawlers . '/i', sanitize_text_field( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ) ) === 1;
	}

	/**
	 * TranslatePress 在這次渲染自動翻譯了目前網址裡的 slug，之後會把這個網址轉到翻譯後的 slug。$information 與 $translated 是
	 * trp_translateable_information 的參數：要翻譯的節點，以及以相同的鍵列出的翻譯結果（沒有翻譯到的不在裡面）。
	 * SEO Pack 的 slug 節點帶 original_slug_name，是否轉址直接問它：有些 slug 存不下來（含 ~ 或 @），每次渲染都會再翻譯一次。
	 * 進階設定「Load legacy SEO Pack」改載的舊版沒有這個方法可以問，翻譯出文章或分類的 slug 就是已經存下。它的基底 slug 節點
	 * （tax_base_slug、post_type_base_slug）不算：翻譯後的標籤與商品分類彙整頁每次渲染都有，真的改變時由 YSCacheInvalidation 清除全站。
	 */
	public static function addressTranslated( $information, $translated ): bool {
		if ( ! is_array( $information ) || ! is_array( $translated ) ) {
			return false;
		}
		foreach ( (array) ( $information['nodes'] ?? [] ) as $key => $node ) {
			if ( ( ! isset( $node['original_slug_name'] ) && ! in_array( $node['type'] ?? '', [ 'post_slug', 'term_slug' ], true ) ) ||
				sanitize_title( (string) ( $translated[ $key ] ?? '' ) ) === '' ) {
				continue;
			}
			$seoPack = [ '\TRP_IN_Seo_Pack', 'get_seo_pack_instance' ];
			$slugs = is_callable( $seoPack ) ? ( $seoPack()->slug_manager ?? null ) : null;
			return ! is_callable( [ $slugs, 'is_redirect_needed' ] ) ||
				$slugs->is_redirect_needed( \TRP_Translate_Press::get_trp_instance()->get_component( 'url_converter' )->cur_page_url() );
		}
		return false;
	}

	/** A per-URL shared cache cannot distinguish language detection by browser or IP. */
	public static function allowsExternalHtml(): bool {
		return ! self::$languageAsked && ( ! class_exists( '\TRP_Translate_Press' ) || (
			! self::usesTranslatePressAutomaticDetection() && ! self::usesYsAutomaticDetection()
		) );
	}

	/**
	 * pll_preferred_language 篩選器（ys-cache.php 登記）：網址與內容都沒有指明語言（例如沒有勾選翻譯的文章類型），Polylang 問了訪客
	 * 偏好的語言，這一頁以哪種語言顯示因訪客而不同。Polylang 的預設設定（網址帶語言代碼、隱藏預設語言的代碼）不會問。
	 */
	public static function languageAsked( $language ) {
		self::$languageAsked = true;
		return $language;
	}

	/**
	 * pll_home_requested 動作（ys-cache.php 登記）：以預設語言顯示首頁。開著「偵測瀏覽器語言」時，從外面來、偏好其他語言的訪客會被轉走；
	 * 從網站裡點過來的訪客 Polylang 不問偏好就顯示預設語言，這份頁面一樣要標記。每個語言各有網域時，網域就決定了語言，不算。
	 */
	public static function polylangHome(): void {
		$options = PLL()->options;
		if ( ! empty( $options['browser'] ) && (int) $options['force_lang'] !== 3 ) {
			self::$languageAsked = true;
		}
	}

	/**
	 * 這一頁也能給購物車有商品的訪客看：YS CART 3.0.7 起件數由頁首的腳本（ysEcCartPage）照 ys_ec_cart_mark 印，抽屜打開才載入商品。能不能是
	 * YS CART 回答的，整個網站一樣：佈景用的附加外掛太舊、或網站的網址設定不允許時是 false。頁面上沒有那段腳本（被別的外掛拿掉、合併到別的
	 * 檔案）時沒有人更新件數，也不給他們看。
	 */
	public static function ysCartServesShoppers( string $html ): bool {
		try {
			return str_contains( $html, 'ysEcCartPage' ) && apply_filters( 'ys_ec_page_cache_cart_visitors', false ) === true;
		} catch ( \Throwable $failure ) {
			return false;
		}
	}

	/**
	 * Polylang 依訪客的偏好決定這一頁的語言時，提前快取只存預設語言的版本，並記下讀取器判斷所需的資料：只送給 Polylang 也會給預設語言
	 * 的訪客（YSCacheEarlyRequest::prefersLanguage()），其他訪客照常由 WordPress 產生。
	 *
	 * @return array|null 空陣列表示語言與訪客無關。null 表示不能寫入：這次渲染不是預設語言，或另一個外掛也決定偏好的語言（例如依國家），
	 *                    讀取器比對不出來。其他情況：cookie 是 Polylang 記住語言的 cookie 名稱（停用時是空字串），default 是預設語言，
	 *                    browser 是網站的語言代碼與 W3C 標籤（依 Polylang 的順序；沒有開「偵測瀏覽器語言」時是空陣列）。
	 */
	public static function languagePreference(): ?array {
		global $wp_filter;
		if ( ! self::$languageAsked ) {
			return [];
		}
		foreach ( $wp_filter['pll_preferred_language']->callbacks ?? [] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( $callback['function'] !== [ self::class, 'languageAsked' ] ) {
					return null;
				}
			}
		}
		$default = pll_default_language();
		if ( ! is_string( $default ) || pll_current_language() !== $default ) {
			return null;
		}
		return [
			'cookie'  => defined( 'PLL_COOKIE' ) && is_string( PLL_COOKIE ) ? PLL_COOKIE : '',
			'default' => $default,
			'browser' => empty( PLL()->options['browser'] ) ? [] : array_combine( pll_languages_list(), pll_languages_list( [ 'fields' => 'w3c' ] ) ),
		];
	}

	/**
	 * Polylang 替開著語言偵測的首頁定義 DONOTCACHEPAGE（wp 優先序 10），因為一般的快取外掛分不出訪客偏好的語言；首頁的第 2 頁之後不問
	 * 訪客偏好，它也一併定義。提前快取需要比對語言的副本帶著標記（languagePreference()），由讀取器判斷，不需要它。
	 * 在 wp 優先序 0 呼叫，而且只有這次渲染會寫入提前快取時才呼叫。
	 */
	public static function sharePolylangHome(): void {
		$compat = is_callable( [ '\PLL_Integrations', 'instance' ] ) ? ( \PLL_Integrations::instance()->cache_compat ?? null ) : null;
		if ( is_object( $compat ) ) {
			remove_action( 'wp', [ $compat, 'do_not_cache_site_home' ] );
		}
	}

	/**
	 * 只差結尾斜線的那個網址（/product/soap 對 /product/soap/），WordPress 會不會 301 轉到這一頁。會的話，讀取器之後直接回這個轉址，
	 * 不必每次為了它載入 WordPress（YSCacheEarlyStore::otherSlash()）。用 WordPress 自己檢查「轉過去之後還會不會再轉」的問法：
	 * redirect_canonical( 網址, false ) 只回答、不轉址，外掛的 redirect_canonical 篩選器照樣參與（例如 YS CART 的商品頁不讓它轉）。
	 *
	 * 那些篩選器是替真的要轉址的請求寫的：可能送出標頭、改狀態碼、印出文字，甚至自己轉址就結束請求。所以在頁面送出、其他工作都做完
	 * 之後才問（YSCache::askOtherSlash()）：標頭已經送出，印出的文字丟掉，結束請求也沒有事情會少做。
	 *
	 * PHP-FPM 與 LiteSpeed 可以先結束這次回應：訪客不必等這一題，回呼清空緩衝再印出的文字也到不了他的頁面。其他主機把還沒送的送出去；
	 * PHP 自己壓縮頁面（zlib.output_compression）時，壓縮層送出內容之後就關不掉，先清空所有緩衝的回呼會一直試到執行時間用完，所以不問。
	 *
	 * @param string $url   這一頁的網址（標準路徑，沒有查詢字串）。
	 * @param object $query 這一頁的主查詢，樣板開始之前的樣子。
	 */
	public static function redirectsOtherSlash( string $url, object $query ): bool {
		if ( ! function_exists( 'redirect_canonical' ) || has_action( 'template_redirect', 'redirect_canonical' ) === false ) {
			return false;
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} else {
			flush();
		}
		if ( ob_get_level() > 0 ) {
			return false;
		}
		$bare = rtrim( $url, '/' );
		$other = $bare === $url ? $url . '/' : $bare;
		// 有些篩選器不看參數，自己讀這次請求的網址。
		$uri = $_SERVER['REQUEST_URI'] ?? null;
		$_SERVER['REQUEST_URI'] = (string) wp_parse_url( $other, PHP_URL_PATH );
		$globals = [ 'wp_query' => $query, 'wp_the_query' => $query, 'post' => $query->post ?? null, 'wp_current_filter' => $GLOBALS['wp_current_filter'] ?? [] ];
		foreach ( $globals as $name => $value ) {
			$globals[ $name ] = $GLOBALS[ $name ] ?? null;
			$GLOBALS[ $name ] = $value;
		}
		// 外掛以 wp_redirect() 轉址時停在這裡。
		$refuse = static function (): void {
			throw new \RuntimeException( 'Only asking' );
		};
		add_filter( 'wp_redirect', $refuse, PHP_INT_MIN );
		// 這時才送的標頭只會留下「標頭已經送出」的警告。回呼結束請求時，緩衝由 PHP 送出，所以在回呼函式裡丟掉內容。
		set_error_handler( static fn (): bool => true );
		ob_start( static fn (): string => '' );
		try {
			$target = redirect_canonical( $other, false );
		} catch ( \Throwable $failure ) {
			$target = null;
		}
		while ( ob_get_level() > 0 && ob_end_clean() ) {
			continue; // 外掛開的緩衝可能關不掉：留著，不能一直試。
		}
		restore_error_handler();
		remove_filter( 'wp_redirect', $refuse, PHP_INT_MIN );
		foreach ( $globals as $name => $value ) {
			$GLOBALS[ $name ] = $value;
		}
		$_SERVER['REQUEST_URI'] = $uri;
		return is_string( $target ) && YSCacheEarlyStore::canonicalPath( $target ) === $url;
	}

	private static function usesTranslatePressAutomaticDetection(): bool {
		return class_exists( '\TRP_IN_Automatic_Language_Detection' ) || class_exists( '\TRP_Automatic_Language_Detection' );
	}

	private static function usesYsAutomaticDetection(): bool {
		return class_exists( '\YangSheep\TPAddons\Support\YSTPAddonsModules' )
			&& \YangSheep\TPAddons\Support\YSTPAddonsModules::is_enabled( 'auto_detect' );
	}

	/** Return a bounded variation for the URL's language and the Addons language suggestion. */
	public static function languageVariant(): ?string {
		if ( ! class_exists( '\TRP_Translate_Press' ) ) {
			return '';
		}
		if ( self::usesTranslatePressAutomaticDetection() ) {
			return null;
		}

		global $TRP_LANGUAGE;
		$settings = get_option( 'trp_settings', [] );
		$language = $TRP_LANGUAGE ?: ( $settings['default-language'] ?? '' );
		if ( ! is_string( $language ) || ! preg_match( '/\A[a-zA-Z0-9_-]{1,32}\z/', $language ) ) {
			return null;
		}

		if ( ! self::usesYsAutomaticDetection() ) {
			return $language;
		}

		$header = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '';
		if ( ! is_string( $header ) || strlen( $header ) > 1024 ) {
			return null;
		}
		$published = $settings['publish-languages'] ?? [];
		if ( ! is_array( $published ) ) {
			return null;
		}
		$suggested = self::suggestedLanguage( sanitize_text_field( wp_unslash( $header ) ), $published );
		return $suggested === '' || $suggested === $language ? $language : $language . ':' . $suggested;
	}

	/** Match the YS Addons AutoDetect locale selection against configured languages only. */
	private static function suggestedLanguage( string $header, array $published ): string {
		$locales = [];
		$primary = [];
		foreach ( $published as $code ) {
			if ( is_string( $code ) && preg_match( '/\A[a-zA-Z0-9_-]{1,32}\z/', $code ) ) {
				$normalized = strtolower( $code );
				$locales[ $normalized ] ??= $code;
				$primary[ (string) strtok( $normalized, '_' ) ] ??= $code;
			}
		}

		$preferences = [];
		foreach ( explode( ',', $header ) as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			[ $code, $quality ] = array_pad( explode( ';q=', $part, 2 ), 2, '1' );
			$preferences[] = [ str_replace( '-', '_', strtolower( trim( $code ) ) ), (float) $quality ];
		}
		usort( $preferences, static fn ( array $a, array $b ): int => $b[1] <=> $a[1] );
		foreach ( $preferences as [ $code ] ) {
			$matched = $locales[ $code ] ?? $primary[ (string) strtok( $code, '_' ) ] ?? '';
			if ( '' !== $matched ) {
				return $matched;
			}
		}
		return '';
	}

	/** Rotate the guest HTML key before known storefront nonces expire. */
	public static function nonceVariant(): ?string {
		if ( self::hasCustomGuestNonceIdentity() ) {
			return null;
		}

		return implode( ':', array_map( 'wp_nonce_tick', self::nonceActions() ) );
	}

	/**
	 * nonce_life 篩選器（最後執行，主檔載入時掛上）：原值傳回，只記下這個動作的有效期。WordPress 產生 nonce 時一定先問這個篩選器並帶著
	 * 動作名稱，所以不必列出每個外掛的動作，也只影響真的用到它的頁面。外掛可能只在產生 nonce 的前後才縮短有效期，所以在當下記，
	 * 同一個動作取最短的。
	 */
	public static function sawNonce( $life, $action = -1 ) {
		$key = is_scalar( $action ) ? (string) $action : '';
		[ $half, $end ] = self::nonceWindow( $life );
		$seen = self::$nonces[ $key ] ?? [ $half, $end ];
		self::$nonces[ $key ] = [ min( $seen[0], $half ), min( $seen[1], $end ) ];
		return $life;
	}

	/**
	 * 現在產生的 nonce：[ 有效期的一半, 目前半週期結束的時間 ]。WordPress 接受這個與前一個半週期產生的 nonce，所以它在結束的時間再加一半
	 * 才失效，即時產生的頁面至少有一半的有效期可用。有效期不是正數時無法判斷，回傳 [ 0, 0 ]（不共用）。
	 */
	private static function nonceWindow( $life ): array {
		if ( ! is_numeric( $life ) || ! is_finite( (float) $life ) || $life <= 0 ) {
			return [ 0, 0 ];
		}
		$half = $life / 2;
		return [ $half, ceil( time() / $half ) * $half ];
	}

	/**
	 * 提前快取的一份頁面最多能存幾秒，頁面裡的 nonce 才不會因為快取而失效（$seconds 是設定的壽命，只會縮短）：
	 * - 固定清單（nonceActions()）：不超過有效期的一半減 $margin 秒，送出的頁面至少還有 $margin 秒有效。
	 * - $html 是剛渲染的頁面時，也計入這次渲染用到的每一個 nonce（sawNonce()），沒有用到的頁面不受影響。送出的頁面至少還有 $margin 秒，
	 *   或一半的有效期（與 WordPress 即時產生的頁面保證的相同），所以有效期很短的 nonce 也能存到目前的半週期結束。
	 * - Fluent Forms 送出時會驗證的 nonce：一定留一半的有效期，分頁開著一段時間再送出不會因為快取而失敗。
	 */
	public static function nonceTtl( int $seconds, int $margin, ?string $html = null ): int {
		$ttl = $seconds;
		foreach ( self::nonceActions() as $action ) {
			$ttl = min( $ttl, self::nonceWindow( apply_filters( 'nonce_life', DAY_IN_SECONDS, $action ) )[0] - $margin );
		}
		if ( $html !== null ) {
			$now = time();
			foreach ( self::$nonces as $action => [ $half, $end ] ) {
				$checked = $action === self::FLUENT_TOKEN_NONCE || ( $action === self::FLUENT_FORM_NONCE && self::fluentFormsVerify( $html ) );
				$ttl = min( $ttl, max( self::periodTtl( $end, $now ), $checked ? 0 : min( $half, $end + $half - $now ) - $margin ) );
			}
		}
		return (int) max( 0, floor( $ttl ) );
	}

	/** 半週期還剩幾秒：這段時間內送出的頁面，nonce 至少還有一半的有效期。留兩秒給傳送與整數秒的到期時間。 */
	private static function periodTtl( $end, int $now ): float {
		return (float) ( $end - $now - 2 );
	}

	/**
	 * 頁面上的 Fluent Forms 表單送出時會不會驗證 nonce：預設不驗證，網站以 fluentform/nonce_verify（舊名 fluentform_nonce_verify）開啟，
	 * 與 FormValidationService::validateNonce() 問的相同。無法判斷時當成會驗證。
	 */
	private static function fluentFormsVerify( string $html ): bool {
		preg_match_all( '~_fluentform_([0-9]{1,18})_fluentformnonce~', $html, $forms );
		try {
			foreach ( array_unique( $forms[1] ) as $id ) {
				if ( apply_filters( 'fluentform/nonce_verify', apply_filters( 'fluentform_nonce_verify', false, (int) $id ), (int) $id ) ) {
					return true;
				}
			}
		} catch ( \Throwable $failure ) {
			return true;
		}
		return false;
	}

	/** Expire Nginx HTML before the earliest known nonce action enters the next tick. */
	public static function externalHtmlTtl( int $configuredSeconds ): int {
		$ttl = $configuredSeconds;
		foreach ( self::nonceActions() as $action ) {
			$ttl = min( $ttl, self::periodTtl( self::nonceWindow( apply_filters( 'nonce_life', DAY_IN_SECONDS, $action ) )[1], time() ) );
		}
		return (int) max( 0, floor( $ttl ) );
	}

	/**
	 * 轉交伺服器、LiteSpeed、CDN 與 WordPress 內的快取，渲染後再依這次用到的其他 nonce 縮短壽命：只存到它們的半週期結束，與固定清單的
	 * 動作（快取鍵 nonceVariant() 與 externalHtmlTtl()）相同的標準。$rebuilt 是逐位訪客表單的外層 HTML：表單每次都重新產生，它的 nonce
	 * 不在存下的內容裡，不計入。
	 */
	public static function renderedHtmlTtl( int $seconds, bool $rebuilt = false ): int {
		$ttl = $seconds;
		$skipped = $rebuilt ? [ ...self::nonceActions(), self::FLUENT_FORM_NONCE, self::FLUENT_TOKEN_NONCE ] : self::nonceActions();
		foreach ( self::$nonces as $action => [ , $end ] ) {
			if ( ! in_array( $action, $skipped, true ) ) {
				$ttl = min( $ttl, self::periodTtl( $end, time() ) );
			}
		}
		return (int) max( 0, floor( $ttl ) );
	}

	/** 每一頁都可能帶著的 nonce：WordPress 核心、PixelYourSite 與 YS CART。其他外掛的由 sawNonce() 在渲染時記下。 */
	private static function nonceActions(): array {
		// PixelYourSite 把 AJAX 事件 nonce（pysOptions.ajax_event）印在共用 HTML 裡。
		$actions = [ -1, 'wp_rest', 'ajax-event-nonce' ];
		if ( defined( 'YS_ECOMMERCE_VERSION' ) ) {
			$actions[] = 'ys_ec_auth';
			$actions[] = 'ys_ec_cart_nonce';
		}
		return $actions;
	}

	private static function hasCustomGuestNonceIdentity(): bool {
		global $wp_filter;
		foreach ( $wp_filter['nonce_user_logged_out']->callbacks ?? [] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$handler = $callback['function'];
				// Woo's stock callback only scopes Woo nonces when a session exists.
				if ( ! is_array( $handler ) || ! is_object( $handler[0] )
					|| get_class( $handler[0] ) !== 'WC_Session_Handler' || 'maybe_update_nonce_user_logged_out' !== $handler[1] ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * PixelYourSite 的輸出是否帶有某位訪客的資料（會員編號、進階比對個資、購買事件或 late event）。
	 *
	 * 快取和 WP Rocket 一樣照常共用含 PixelYourSite 的頁面，不看它的任何設定；寫入端只用乾淨請求渲染，
	 * 這些欄位對一般訪客永遠是空的。這裡只是最後一道保險：真的出現個資時不寫入。無法解析時視為沒有訪客資料。
	 */
	public static function pixelYourSiteVisitorData( string $html ): bool {
		if ( preg_match( '~\bid\s*=\s*["\']?pys_late_event\b~i', $html ) === 1 ) {
			return true;
		}
		if ( stripos( $html, 'pysOptions' ) === false ||
			! preg_match( '~<script\b[^>]*\bid\s*=\s*(?:"pys-js-extra"|\'pys-js-extra\'|pys-js-extra(?=[\s/>]))[^>]*>(.*?)</script\s*>~is', $html, $extra ) ||
			! preg_match( '~\bvar\s+pysOptions\s*=\s*(\{[^\r\n]*\})\s*;~', $extra[1], $json ) ) {
			return false;
		}
		$options = json_decode( $json[1], true );
		if ( ! is_array( $options ) ) {
			return false;
		}
		if ( array_key_exists( 'user_id', $options ) && ! in_array( $options['user_id'], [ '0', 0, '', null ], true ) ) {
			return true;
		}
		foreach ( $options as $pixel ) {
			if ( is_array( $pixel ) && ( self::hasPersonalMatching( $pixel['advancedMatching'] ?? null ) ||
				self::hasPersonalMatching( $pixel['advanced_matching'] ?? null ) ) ) {
				return true;
			}
		}
		$analytics = $options['tracking_analytics'] ?? [];
		$user = is_array( $analytics ) ? ( $analytics['userData'] ?? [] ) : [];
		if ( is_array( $user )
			? ( self::filled( $user['emails'] ?? null ) || self::filled( $user['phones'] ?? null ) || self::filled( $user['addresses'] ?? null ) )
			: self::filled( $user ) ) {
			return true;
		}
		foreach ( is_array( $options['staticEvents'] ?? null ) ? $options['staticEvents'] : [] as $pixel => $list ) {
			foreach ( [ $pixel, ...( is_array( $list ) ? array_keys( $list ) : [] ) ] as $name ) {
				if ( is_string( $name ) && stripos( $name, 'purchase' ) !== false ) {
					return true;
				}
			}
		}
		return false;
	}

	/** 進階比對資料（任一層）是否帶有非空的個人資料欄位。 */
	private static function hasPersonalMatching( $matching ): bool {
		if ( ! is_array( $matching ) ) {
			return self::filled( $matching );
		}
		foreach ( $matching as $key => $value ) {
			if ( ( in_array( strtolower( (string) $key ), self::PERSONAL_MATCHING_KEYS, true ) && self::filled( $value ) ) ||
				( is_array( $value ) && self::hasPersonalMatching( $value ) ) ) {
				return true;
			}
		}
		return false;
	}

	private static function filled( $value ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::filled( $item ) ) {
					return true;
				}
			}
			return false;
		}
		return $value !== null && $value !== '' && $value !== false;
	}

	/**
	 * 先快取的回應標頭規則（提前快取寫入端）。
	 *
	 * Set-Cookie 一律不存入共用副本：觸發渲染的訪客照常收到，之後的訪客拿到的副本不帶任何 cookie。
	 * 只有代表這次渲染已經個人化的 cookie 才讓回應不寫入：
	 * - 名稱符合 $state 前綴（登入、購物車內容、幣別、語言、願望清單或設定的 cookie 排除），刪除 cookie 的標頭除外。渲染時才建立的 YS CART、
	 *   WooCommerce 工作階段只看 $state 有沒有列出它們自己：購物車是空的就不算，設定排除 ys_ec_ 這種較短的前綴時也一樣；
	 * - cookie 的值（12 個字元以上）出現在 HTML 裡，表示頁面帶著這位訪客的識別碼。
	 *
	 * @param array    $headers 回應標頭（headers_list() 格式）。
	 * @param string   $html    這次渲染的完整 HTML。
	 * @param string[] $state   代表已個人化的 cookie 名稱前綴。
	 * @param array    $server  這次請求的 HTTP_HOST 與 REQUEST_URI（見 ownAddress()）。
	 * @return array|null 可共用的標頭（已移除 Set-Cookie）；不可共用時回傳 null。
	 */
	public static function shareableResponseHeaders( array $headers, string $html, array $state, ?int $now = null, array $server = [] ): ?array {
		$now ??= time();
		$kept = [];
		foreach ( $headers as $header ) {
			if ( ! is_string( $header ) ) {
				return null;
			}
			if ( ! preg_match( '~\ASet-Cookie\s*:(.*)\z~is', $header, $cookie ) ) {
				$kept[] = $header;
				continue;
			}
			$attributes = explode( ';', $cookie[1] );
			$pair = explode( '=', (string) array_shift( $attributes ), 2 );
			$name = trim( $pair[0] );
			if ( count( $pair ) !== 2 || $name === '' ) {
				return null;
			}
			if ( self::deletesCookie( $attributes, $now ) ) {
				continue;
			}
			$session = $name === 'ys_ec_session' ? $name : ( str_starts_with( $name, 'wp_woocommerce_session_' ) ? 'wp_woocommerce_session_' : '' );
			foreach ( $session === '' ? $state : array_intersect( $state, [ $session, $name ] ) as $prefix ) {
				// 名稱帶「.」時，PHP 換成底線的寫法也比對：排除規則兩種都可能寫。
				if ( is_string( $prefix ) && $prefix !== '' && ( str_starts_with( $name, $prefix ) || str_starts_with( strtr( $name, '. [', '___' ), $prefix ) ) ) {
					return null;
				}
			}
			// 與請求 cookie 相同的比對：原樣、HTML 或 JSON 跳脫後出現在頁面上；電子郵件 6 個字元以上，其他 12 個字元以上。
			$value = trim( trim( $pair[1] ), '"' );
			foreach ( self::ownAddress( $value, $server ) ? [] : array_unique( [ $value, rawurldecode( $value ) ] ) as $candidate ) {
				if ( self::printsValue( $html, $candidate ) ) {
					return null;
				}
			}
		}
		return $kept;
	}

	/** Set-Cookie 的屬性表示刪除 cookie：Max-Age 小於等於 0，或沒有 Max-Age 且 Expires 已過。 */
	private static function deletesCookie( array $attributes, int $now ): bool {
		$maxAge = null;
		$expires = null;
		foreach ( $attributes as $attribute ) {
			[ $key, $value ] = array_pad( explode( '=', $attribute, 2 ), 2, '' );
			$key = strtolower( trim( $key ) );
			if ( $key === 'max-age' ) {
				$maxAge = trim( $value );
			} elseif ( $key === 'expires' ) {
				$expires = trim( $value );
			}
		}
		return $maxAge !== null
			? preg_match( '~\A-?[0-9]{1,12}\z~', $maxAge ) === 1 && (int) $maxAge <= 0
			: $expires !== null && ( $time = strtotime( $expires ) ) !== false && $time < $now;
	}

	/**
	 * 先快取的 HTML 規則（提前快取寫入端）：只有頁面帶著某位訪客的資料時才不共用。
	 *
	 * 表單、登入視窗與 WordPress 訪客 nonce 都照常快取：未登入訪客的 nonce 人人相同，
	 * 而提前快取的壽命上限是 nonce 有效期的一半，送出時仍然有效。WPForms 的防垃圾權杖依時間產生，也是共用的。
	 */
	public static function shareableHtml( string $html ): bool {
		return ! self::pixelYourSiteVisitorData( $html ) && preg_match( '/"guestToken"\s*:\s*"[^"]+/i', $html ) !== 1
			// JetFormBuilder「Enable csrf protection」：權杖綁定渲染者的 User-Agent、IP 與表單，別的訪客送出會被判為 csrf_failed。
			&& preg_match( '~<input\b[^>]*\bname\s*=\s*["\']?_jfb_csrf_token\b~i', $html ) !== 1;
	}

	/**
	 * PixelYourSite 的瀏覽器識別碼與造訪資料 cookie：瀏覽器端會換成訪客自己的值，或本來就是頁面網址與來源網域。
	 * WooCommerce 的 woocommerce_geo_hash 是所在地雜湊：寫入的頁面只會印出網址裡 ?v= 的值（例如商店頁排序表單的隱藏欄位、
	 * 語言切換連結），那是這一份快取的鍵，不是訪客身分。
	 */
	private const NON_IDENTITY_REQUEST_COOKIES = [ 'pbid', 'pys_', 'last_pys', 'pysTrafficSource', 'last_pysTrafficSource', 'woocommerce_geo_hash' ];
	/** 外掛判斷訪客 IP 時會讀的標頭（WPForms、Fluent Forms 等）。 */
	private const CLIENT_IP_HEADERS = [
		'REMOTE_ADDR', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP',
		'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED', 'HTTP_X_CLUSTER_CLIENT_IP', 'HTTP_FORWARDED_FOR',
	];

	/**
	 * 頁面印出了這次請求帶來的訪客身分：請求 cookie 的值（例如表單智慧標籤 {cookie._ga}）、訪客 IP（{user_ip}、{ip}），
	 * 或 PHP session 裡的值（例如存在 session 的 CSRF 權杖）。這樣的渲染不能共用；
	 * 同一頁仍會由沒有這些值的渲染（無 cookie 的訪客或預載）寫入快取。
	 *
	 * @param array $server 這次請求的 $_SERVER；預載請求只傳 HTTP_HOST 與 REQUEST_URI（IP 是伺服器自己的）。
	 */
	public static function printsRequestIdentity( string $html, array $cookies, array $server, array $session ): bool {
		foreach ( $cookies as $name => $value ) {
			if ( ! is_string( $value ) || self::startsWithAny( (string) $name, self::NON_IDENTITY_REQUEST_COOKIES ) || self::ownAddress( $value, $server ) ) {
				continue;
			}
			if ( self::printsValue( $html, $value ) || self::printsValue( $html, rawurldecode( $value ) ) ) {
				return true;
			}
		}
		foreach ( self::CLIENT_IP_HEADERS as $key ) {
			foreach ( explode( ',', is_string( $server[ $key ] ?? null ) ? $server[ $key ] : '' ) as $ip ) {
				$ip = trim( $ip );
				$address = self::visitorAddress( $ip );
				if ( $address === null ) {
					continue;
				}
				// 頁面可能印出標頭原本的寫法（::ffff:198.51.100.23），也可能印出整理後的位址（198.51.100.23）。
				foreach ( array_unique( [ $ip, $address ] ) as $form ) {
					if ( self::printsAddress( $html, $form ) ) {
						return true;
					}
				}
			}
		}
		$printed = false;
		array_walk_recursive( $session, static function ( $value ) use ( $html, &$printed ): void {
			if ( ! $printed && is_scalar( $value ) && ! is_bool( $value ) ) {
				$value = (string) $value;
				// 網址與路徑是頁面位址（例如到達頁），不是訪客身分。
				$printed = ! str_contains( $value, '://' ) && ! str_starts_with( $value, '/' ) && self::printsValue( $html, $value );
			}
		} );
		return $printed;
	}

	/**
	 * cookie 的值就是這一頁自己的網址。流量來源與登入外掛把目前的頁面記進 cookie，而每一頁都印著自己的網址（canonical、選單）：每位訪客的
	 * 值都相同，不是訪客身分。別的頁面的網址是這位訪客去過的地方；帶查詢字串、片段、帳號或別的主機的可能帶著訪客的資料，都不算。
	 */
	private static function ownAddress( string $value, array $server ): bool {
		$address = str_contains( $value, '://' ) ? $value : rawurldecode( $value );
		$path = static fn ( string $path ): string => rtrim( rawurldecode( $path ), '/' );
		return is_string( $server['HTTP_HOST'] ?? null ) && is_string( $server['REQUEST_URI'] ?? null )
			&& preg_match( '~\Ahttps?://([^/?#@\s]+)(/[^?#\s]*)?\z~i', $address, $parts ) === 1
			&& strcasecmp( $parts[1], $server['HTTP_HOST'] ) === 0
			&& $path( $parts[2] ?? '' ) === $path( explode( '?', $server['REQUEST_URI'], 2 )[0] );
	}

	/**
	 * 讀取器拿掉了廣告參數（YS_CACHE_STRIPPED_QUERY）時，只讓 YS CART 的來源記錄看到。它在 init 記下訪客從哪裡來，結帳時寫進訂單；看不到參數
	 * 就只剩 Referer，從廣告來的會記成「從 Google 搜尋來」，還會蓋過瀏覽器記下的正確來源（YS CART 3.0.6 取較新的一筆，同一秒取 PHP 的）。
	 * 把它的回呼換成 recordYsCartSource()，優先序不變；其他外掛與頁面內容看不到這些參數。
	 */
	public static function wrapYsCartSource(): void {
		$priority = has_action( 'init', self::YS_CART_SOURCE );
		if ( is_int( $priority ) && remove_action( 'init', self::YS_CART_SOURCE, $priority ) ) {
			add_action( 'init', [ self::class, 'recordYsCartSource' ], $priority, 0 );
		}
	}

	/** 放回廣告參數（與 wp_magic_quotes() 一樣加上反斜線），讓 YS CART 記錄，再收回。頁面自己的參數不變。 */
	public static function recordYsCartSource(): void {
		$get = $_GET;
		parse_str( (string) YS_CACHE_STRIPPED_QUERY, $campaign );
		$_GET += wp_slash( $campaign );
		try {
			call_user_func( self::YS_CART_SOURCE );
		} finally {
			$_GET = $get;
		}
	}

	/**
	 * 讀取器拿掉的追蹤參數仍出現在頁面上：WordPress 看到的是乾淨網址，參數卻從別的來源被印出來（例如 wp-config.php 先存下原始網址，
	 * 或外掛以 filter_input() 讀取原始請求）。這是這位訪客的值，不能共用。比對三種寫法：
	 * - 整段參數（utm_source=fb）：不限長度，原樣、解碼後、URL 編碼、HTML 或 JSON 跳脫都算；
	 * - 綁定參數名稱的值：表單欄位（同一個標籤裡 name="utm_source" 與 value="fb"）或 JSON（"utm_source":"fb"）；
	 * - 單獨出現的值：非活動參數（點擊 ID、Klaviyo、GA linker 等）12 個字元以上的值（與 cookie 值相同的長度規則），網域與含空白的文字除外。
	 *   utm_* 等活動參數的值常是頁面自己的文字（以活動命名的到達頁網址、關鍵字），網域（www.google.com）也常出現在頁面上，單獨出現不算。
	 * 沒有值的參數（utm_source、fbclid=）不帶訪客資料，不比對。重複的段落只比對一次（段落數已由 queryParts() 限制）。
	 */
	public static function printsStrippedQuery( string $html, string $stripped ): bool {
		foreach ( $stripped === '' ? [] : array_unique( explode( '&', $stripped ) ) as $segment ) {
			[ $rawName, $rawValue ] = array_pad( explode( '=', $segment, 2 ), 2, '' );
			$name = urldecode( $rawName );
			$value = urldecode( $rawValue );
			if ( $value === '' ) {
				continue;
			}
			foreach ( array_unique( [ $segment, urldecode( $segment ) ] ) as $form ) {
				foreach ( array_unique( [ $form, htmlspecialchars( $form, ENT_QUOTES, 'UTF-8' ), substr( (string) json_encode( $form ), 1, -1 ) ] ) as $printed ) {
					if ( $printed !== '' && str_contains( $html, $printed ) ) {
						return true;
					}
				}
				// 分享連結、登入轉址等會把網址整段編碼（utm_source%3Dfb），百分比編碼不分大小寫。
				foreach ( array_unique( [ rawurlencode( $form ), urlencode( $form ) ] ) as $encoded ) {
					if ( stripos( $html, $encoded ) !== false ) {
						return true;
					}
				}
			}
			// 綁定名稱的比對要跑正規表示式：頁面上連參數名稱都沒有時不必跑。
			if ( $name !== '' && stripos( $html, $name ) !== false && self::printsNamedValue( $html, $name, $value ) ) {
				return true;
			}
			$campaign = false;
			foreach ( YSCacheEarlyRequest::IGNORED_PARAM_PREFIXES as $prefix ) {
				$campaign = $campaign || str_starts_with( strtolower( $name ), $prefix );
			}
			$text = preg_match( '~\s~', $value ) === 1 || preg_match( '~\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z~i', $value ) === 1;
			if ( ! $campaign && ! $text && ( self::printsValue( $html, $rawValue ) || self::printsValue( $html, $value ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 表單欄位（同一個標籤裡的 name 與 value，順序不拘）或 JSON（"name":"value"）印出這個參數的值。先確認頁面上真的有這個值才組出表達式：
	 * 廣告的點擊編號每位訪客都不同，PHP 的每個行程會保留最近 4,096 個編譯過的表達式（printsAddress() 相同）。
	 */
	private static function printsNamedValue( string $html, string $name, string $value ): bool {
		if ( $name === '' ) {
			return false;
		}
		$quotedName = preg_quote( $name, '~' );
		$end = '(?=["\'\s/>])';
		foreach ( array_unique( [ $value, htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ) ] ) as $form ) {
			if ( stripos( $html, $form ) === false ) {
				continue;
			}
			$quotedValue = preg_quote( $form, '~' );
			$nameAttribute = '\bname\s*=\s*["\']?' . $quotedName . $end;
			$valueAttribute = '\bvalue\s*=\s*["\']?' . $quotedValue . $end;
			if ( preg_match( '~<[a-z][^>]*?' . $nameAttribute . '[^>]*?' . $valueAttribute . '~i', $html ) === 1 ||
				preg_match( '~<[a-z][^>]*?' . $valueAttribute . '[^>]*?' . $nameAttribute . '~i', $html ) === 1 ) {
				return true;
			}
		}
		$printed = substr( (string) json_encode( $value ), 1, -1 );
		return str_contains( $html, '"' . $printed . '"' )
			&& preg_match( '~"' . preg_quote( substr( (string) json_encode( $name ), 1, -1 ), '~' ) . '"\s*:\s*"' . preg_quote( $printed, '~' ) . '"~', $html ) === 1;
	}

	/**
	 * 另外快取的參數值可以寫入共用快取。設定加入的參數比照 WP Rocket，每個值各存一份。
	 * YS CART 的參數只接受 YS CART 自己會產生的網址形狀，而且指向存在的內容，鍵的數量才會與商品、分類和實際頁數成正比，
	 * 外人無法用大量別名或組合把其他頁面擠出快取：
	 * - product：單獨出現（不帶任何其他參數），值與 YSPageResolver::product_url() 或 product_preview_url() 產生的 ?product= 相同（可購買的商品）；
	 * - ys_ec_cat：單獨出現或搭配 ys_ec_page，值與 YSPageResolver::category_url() 產生的 ?ys_ec_cat= 相同（可直達的分類）；
	 *   這兩個參數只接受 YS CART 商店頁，而且不是友善網址的商品或分類頁（YS CART 在那裡以網址裡的 slug 為準）；
	 * - ys_ec_page：頁面上 YS CART 的分頁把這一頁標示為目前頁（包含第 1 頁）。比對完整的分頁標記（含 class），訪客留言無法偽造。
	 * WooCommerce「地理位置（支援頁面快取）」自動列入的 v 只接受 WooCommerce 替這位訪客算出的所在地雜湊本身（geolocationHashAccepted()）。
	 * YS CART 啟用時，帶參數的頁面若是 YS CART 的限流訊息（操作太頻繁）一律不寫入，只有設定參數的頁面也一樣。
	 * 沒有傳入 $html 時只檢查不必看頁面內容的條件：寫入端在渲染前先排除不會寫入的請求，寫入前再以完整頁面檢查一次。
	 */
	public static function queryVariantAllowed( string $query, ?string $html = null ): bool {
		if ( $query === '' ) {
			return true;
		}
		if ( $html !== null && defined( 'YS_ECOMMERCE_VERSION' ) && str_contains( $html, 'ys-ec-alert ys-ec-alert-error"><p>' ) ) {
			return false;
		}
		$values = [];
		foreach ( explode( '&', $query ) as $pair ) {
			[ $name, $value ] = array_pad( explode( '=', $pair, 2 ), 2, '' );
			$values[ $name ] = rawurldecode( $value );
		}
		// WooCommerce「地理位置（支援頁面快取）」的 v 只寫入 WooCommerce 替這位訪客算出的所在地雜湊本身（見 geolocationHashAccepted()）。
		if ( isset( $values['v'] ) && YSCacheEarly::geolocationHashes() && ! self::geolocationHashAccepted( $values['v'], $html !== null ) ) {
			return false;
		}
		$cart = array_intersect_key( $values, array_flip( YSCacheEarlyRequest::YS_CART_QUERY_KEYS ) );
		if ( $cart === [] ) {
			return true;
		}
		// YS CART 沒有載入：沒有列在外掛清單時，這些名稱是管理員自行加入的一般參數；列在清單卻沒載入時無法確認，不寫入。
		if ( ! defined( 'YS_ECOMMERCE_VERSION' ) ) {
			return ! YSCacheEarly::ysCartActive();
		}
		if ( ( isset( $cart['product'] ) || isset( $cart['ys_ec_cat'] ) ) &&
			( ( isset( $cart['product'] ) && count( $values ) > 1 ) || ! self::ysCartShopPage() || self::ysCartPrettyRoute() ) ) {
			return false;
		}
		if ( isset( $cart['product'] ) && ! self::ysCartProduct( $cart['product'] ) ) {
			return false;
		}
		if ( isset( $cart['ys_ec_cat'] ) && ! self::ysCartCategory( $cart['ys_ec_cat'] ) ) {
			return false;
		}
		return ! isset( $cart['ys_ec_page'] ) || ( self::canonicalId( $cart['ys_ec_page'] )
			&& ( $html === null || str_contains( $html, '<span class="ys-ec-page-link ys-ec-page-current">' . $cart['ys_ec_page'] . '</span>' ) ) );
	}

	/**
	 * ?v= 的值就是 WooCommerce 替這位訪客算出的所在地雜湊本身（WC_Cache_Helper::geolocation_ajax_get_location_hash()，
	 * 與它在 template_redirect 比對的是同一個值）。WooCommerce 比對前先以 wc_clean() 清理，加了空白、標籤或百分比編碼的別名
	 * 同樣會渲染，卻各是一個快取鍵；轉址被其他外掛移除時任何值都會渲染。只寫入雜湊本身，每個所在地只有一份。
	 * 在 wp 階段（reviewSharedRender()）算一次，寫入前（輸出緩衝的回呼裡）只沿用結果，不在那裡建立 WC_Customer；
	 * 沒有經過 wp 的請求不寫入。
	 * User-Agent 含 bot、spider、crawl 的請求也不寫入：WooCommerce 一律當成商店所在地，而且不載入 geolocation.js。給一般訪客共用的話，
	 * 別處的訪客不會被轉到自己的所在地，站內連結也不會補上 ?v=（每次點擊都要再轉址一次）。它們照常收到一般訪客寫入的副本。
	 */
	private static function geolocationHashAccepted( string $value, bool $rendered ): bool {
		if ( $rendered || did_action( 'wp' ) === 0 ) {
			return self::$geolocationHashes[ $value ] ?? false;
		}
		try {
			// 與 WooCommerce 相同，比對它清理過的 User-Agent（夾在 HTML 標籤裡的 bot 也算）。
			$hash = is_callable( [ '\WC_Cache_Helper', 'geolocation_ajax_get_location_hash' ] ) && ! preg_match( '~bot|spider|crawl~i', wc_get_user_agent() )
				? \WC_Cache_Helper::geolocation_ajax_get_location_hash() : null;
		} catch ( \Throwable $failure ) {
			$hash = null;
		}
		return self::$geolocationHashes[ $value ] = is_string( $hash ) && $hash !== '' && $hash === $value;
	}

	/** 正整數的十進位寫法（沒有前置 0、正負號或空白）。 */
	private static function canonicalId( string $value ): bool {
		return preg_match( '~\A[1-9][0-9]{0,17}\z~', $value ) === 1;
	}

	/**
	 * 這次請求是 YS CART 的商品與分類連結指向的商店頁：設定了商店頁時只有那一頁；沒有設定時是內容含商店短代碼的頁面。
	 * 與 YSPageResolver::product_url() 與 category_url() 選擇頁面的順序相同。
	 */
	private static function ysCartShopPage(): bool {
		$resolver = 'YangSheep\Ecommerce\Services\Setup\YSPageResolver';
		$id = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
		if ( $id <= 0 || ! is_callable( [ $resolver, 'page_id' ] ) ) {
			return false;
		}
		$shop = (int) $resolver::page_id( 'shop' );
		if ( $shop > 0 ) {
			return $id === $shop;
		}
		return is_callable( [ $resolver, 'shortcode_page_id' ] ) && $id === (int) $resolver::shortcode_page_id( 'shop' );
	}

	/**
	 * YS CART 友善網址的商品或分類頁（/shop/<slug>/、/shop/category/<slug>/）：YS CART 以網址裡的 slug 為準，
	 * 不看 ?product= 與 ?ys_ec_cat=。與 YS CART 相同，以它的查詢變數或它比對的路徑判斷。
	 */
	private static function ysCartPrettyRoute(): bool {
		if ( function_exists( 'get_query_var' ) &&
			( (string) get_query_var( 'ys_ec_product_slug', '' ) !== '' || (string) get_query_var( 'ys_ec_category_slug', '' ) !== '' ) ) {
			return true;
		}
		$routing = 'YangSheep\Ecommerce\Bootstrap\YSShopRoutingBootstrap';
		if ( ! is_callable( [ $routing, 'route_base' ] ) ) {
			return false;
		}
		$path = trim( (string) parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/' );
		return preg_match( '#^' . preg_quote( (string) $routing::route_base(), '#' ) . '/(?:category/)?[a-z0-9][a-z0-9_-]*$#i', $path ) === 1;
	}

	/** 依 YS CART 商品頁的解析順序找出這個值會顯示的可購買商品，而且值是 YS CART 替這個商品產生的寫法。 */
	private static function ysCartProduct( string $value ): bool {
		$model = 'YangSheep\Ecommerce\Models\YSProduct';
		$resolver = 'YangSheep\Ecommerce\Services\Setup\YSPageResolver';
		if ( $value === '' || ! is_callable( [ $model, 'find' ] ) || ! is_callable( [ $model, 'find_by_slug' ] ) || ! is_callable( [ $model, 'is_purchasable' ] )
			|| ! is_callable( [ $resolver, 'product_url' ] ) ) {
			return false;
		}
		if ( ctype_digit( $value ) ) {
			$product = $model::find( (int) $value );
		} else {
			$product = $model::find_by_slug( $value );
			if ( ! is_object( $product ) ) {
				$alternate = sanitize_title( $value );
				$product = $alternate !== '' && $alternate !== $value ? $model::find_by_slug( $alternate ) : null;
			}
		}
		if ( ! is_object( $product ) || ! $model::is_purchasable( $product ) ) {
			return false;
		}
		$slug = (string) ( $product->slug ?? '' );
		$urls = [ (string) $resolver::product_url( $slug ) ];
		if ( is_callable( [ $resolver, 'product_preview_url' ] ) ) {
			$urls[] = (string) $resolver::product_preview_url( $slug, (int) ( $product->id ?? 0 ) );
		}
		return in_array( $value, self::linkedValues( $urls, 'product' ), true );
	}

	/** 可直達（未刪除）的 YS CART 分類，值是 YSPageResolver::category_url() 替它產生的寫法。 */
	private static function ysCartCategory( string $value ): bool {
		global $wpdb;
		$model = 'YangSheep\Ecommerce\Models\YSCategory';
		$resolver = 'YangSheep\Ecommerce\Services\Setup\YSPageResolver';
		if ( $value === '' || ! is_callable( [ $model, 'table' ] ) || ! is_callable( [ $model, 'reachable_sql' ] ) || ! is_callable( [ $resolver, 'category_url' ] ) ) {
			return false;
		}
		$table = (string) $model::table();
		$reachable = (string) $model::reachable_sql();
		if ( ! is_object( $wpdb ) || ! preg_match( '~\A[A-Za-z0-9_]+\z~', $table ) ) {
			return false;
		}
		$slugs = (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT slug FROM {$table} WHERE slug IN (%s, %s) AND {$reachable}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$value,
			sanitize_title( $value )
		) );
		foreach ( $slugs as $slug ) {
			if ( is_string( $slug ) && in_array( $value, self::linkedValues( [ (string) $resolver::category_url( $slug ) ], 'ys_ec_cat' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/** 這些網址裡只帶一個參數、名稱是 $name 的查詢字串值（與 PHP 填入 $_GET 相同的解碼方式）。 */
	private static function linkedValues( array $urls, string $name ): array {
		$values = [];
		foreach ( $urls as $url ) {
			$query = (string) parse_url( (string) $url, PHP_URL_QUERY );
			$pairs = array_values( array_filter( explode( '&', $query ), static fn ( string $pair ): bool => $pair !== '' ) );
			if ( count( $pairs ) !== 1 ) {
				continue;
			}
			[ $key, $raw ] = array_pad( explode( '=', $pairs[0], 2 ), 2, '' );
			if ( urldecode( $key ) === $name ) {
				$values[] = urldecode( $raw );
			}
		}
		return $values;
	}

	/**
	 * 可能屬於訪客本人的位址，回傳整理後的寫法；不是有效位址，或是代理與內部網路的位址時回傳 null。
	 *
	 * 只排除私有網段（10/8、172.16/12、192.168/16、fc00::/7）、迴路、未指定與鏈路本地位址，介紹路由器設定的文章印出
	 * 192.168.1.1 仍照常快取。不使用 PHP 的「保留位址」旗標：它的範圍隨 PHP 版本改變（8.3.16、8.4.3 起把 ::ffff:
	 * 開頭的 IPv4 對應位址也算進去），而且包含 Cloudflare Pseudo IPv4 改寫成的 240.0.0.0/4 訪客位址。
	 */
	private static function visitorAddress( string $ip ): ?string {
		$packed = filter_var( $ip, FILTER_VALIDATE_IP ) === false ? false : @inet_pton( $ip );
		if ( ! is_string( $packed ) ) {
			return null;
		}
		// IPv4 對應的 IPv6 位址（雙協定堆疊的伺服器常見）就是那個 IPv4 訪客。
		if ( strlen( $packed ) === 16 && str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			$packed = substr( $packed, 12 );
		}
		$first = ord( $packed[0] );
		$second = ord( $packed[1] );
		$internal = strlen( $packed ) === 4
			? in_array( $first, [ 0, 10, 127 ], true ) || ( $first === 172 && ( $second & 0xf0 ) === 16 )
				|| ( $first === 192 && $second === 168 ) || ( $first === 169 && $second === 254 )
			: $packed === inet_pton( '::1' ) || $packed === inet_pton( '::' ) || ( $first & 0xfe ) === 0xfc
				|| ( $first === 0xfe && ( $second & 0xc0 ) === 0x80 );
		$address = $internal ? false : inet_ntop( $packed );
		return is_string( $address ) ? $address : null;
	}

	/**
	 * 頁面印出這個 IP（屬性值、JSON 或一般文字皆算）。位址前後不能緊接著同一種位址的字元：
	 * 198.51.100.230 或 1.198.51.100.23 裡的 198.51.100.23 不算，句尾的句點可以。
	 */
	private static function printsAddress( string $html, string $ip ): bool {
		if ( stripos( $html, $ip ) === false ) {
			return false;
		}
		$quoted = preg_quote( $ip, '~' );
		$pattern = str_contains( $ip, ':' )
			? '~(?<![0-9a-f:])' . $quoted . '(?![0-9a-f:])~i'
			: '~(?<![0-9])(?<![0-9]\.)' . $quoted . '(?![0-9])(?!\.[0-9])~';
		return preg_match( $pattern, $html ) === 1;
	}

	/**
	 * 值原樣、HTML 跳脫或 JSON 跳脫後出現在 HTML 裡。少於 12 個字元的值太常見（語言、步驟、旗標），不視為訪客身分；
	 * 電子郵件地址再短也是個人資料，6 個字元以上就比對。
	 */
	private static function printsValue( string $html, string $value ): bool {
		$email = preg_match( '~\A[^@\s]+@[^@\s.]+(?:\.[^@\s.]+)+\z~', $value ) === 1;
		if ( strlen( $value ) < ( $email ? 6 : 12 ) ) {
			return false;
		}
		$json = substr( (string) json_encode( $value ), 1, -1 );
		foreach ( array_unique( [ $value, htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ), $json ] ) as $form ) {
			if ( $form !== '' && str_contains( $html, $form ) ) {
				return true;
			}
		}
		return false;
	}

	private static function startsWithAny( string $name, array $prefixes ): bool {
		foreach ( $prefixes as $prefix ) {
			if ( str_starts_with( $name, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	public static function cacheableHtml( string $html, bool $localContactForm = false ): bool {
		$localContactForm = $localContactForm && self::supportsPublicContactForms();
		if ( self::pixelYourSiteVisitorData( $html )
			|| preg_match( '/"guestToken"\s*:\s*"[^"]+/i', $html ) || self::hasRenderedDynamicForm( $html, $localContactForm ) ||
			( $localContactForm && self::hasPrivateContactForms( $html ) ) ) {
			return false;
		}

		// Modern Blocksy forms use dynamic AJAX. Keep injected third-party form tokens out of shared HTML.
		$account_markup = '/(?:<template\b[^>]*\bid=[\'"]ct-account-modal-template[\'"][^>]*>.*?<\/template>|'
			. '<form\b[^>]*\bid=[\'"](?:loginform|registerform|lostpasswordform)[\'"][^>]*>.*?<\/form>)/is';
		if ( preg_match_all( $account_markup, $html, $matches ) ) {
			foreach ( $matches[0] as $form ) {
				if ( preg_match( '/(?:\bname\s*=\s*[\'"][^\'"\s>]*(?:nonce|token)[^\'"\s>]*[\'"]|\bdata-[\w-]*(?:nonce|token)\s*=)/i', $form ) ) {
					return false;
				}
			}
		}
		return true;
	}
}
