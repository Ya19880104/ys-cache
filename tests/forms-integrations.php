<?php

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

use YangSheep\Cache\YSCacheIntegrations;

$includes = rtrim( $argv[1] ?? '', '/\\' ) . '/wp-includes/';
if ( ! is_file( $includes . 'html-api/class-wp-html-tag-processor.php' ) ) {
    fwrite( STDERR, "Usage: php tests/forms-integrations.php <WordPress 6.4+ directory>\n" );
    exit( 1 );
}

define( 'ABSPATH', dirname( $includes ) . '/' );
define( 'DAY_IN_SECONDS', 86400 );
foreach ( [
    'class-wp-token-map.php',
    'utf8.php',
    'html-api/html5-named-character-references.php',
    'html-api/class-wp-html-attribute-token.php',
    'html-api/class-wp-html-span.php',
    'html-api/class-wp-html-doctype-info.php',
    'html-api/class-wp-html-decoder.php',
    'html-api/class-wp-html-tag-processor.php',
] as $file ) {
    if ( is_file( $includes . $file ) ) {
        require_once $includes . $file;
    }
}

require dirname( __DIR__ ) . '/src/YSCacheEarlyRequest.php';
require dirname( __DIR__ ) . '/src/YSCacheIntegrations.php';
require dirname( __DIR__ ) . '/src/YSCachePublicForms.php';
require dirname( __DIR__ ) . '/src/YSCachePreload.php';

function shortcode_exists( string $tag ): bool {
    return in_array( $tag, [ 'wpforms', 'fluentform', 'jet_fb_form' ], true );
}

function remove_filter( ...$args ): bool { return false; }
function remove_action( ...$args ): bool { return false; }

final class WP_Post {
    public function __construct( public string $post_content ) {}
}

final class TestTranslatePress {}

final class TestTranslatePressAutomaticDetection {}

final class TestTranslatePressModuleSettings {
    public static bool $autoDetect = false;

    public static function is_enabled( string $module ): bool {
        return 'auto_detect' === $module && self::$autoDetect;
    }
}

function get_queried_object(): ?WP_Post {
    return $GLOBALS['queried_post'] ?? null;
}

function get_option( string $option, $default = false ) {
    return [ 'trp_settings' => [ 'default-language' => 'en_US', 'publish-languages' => [ 'en_US', 'de_DE' ] ],
        'trp_machine_translation_settings' => $GLOBALS['trp_machine'] ?? $default, 'advanced-ads' => $GLOBALS['advanced_ads'] ?? $default ][ $option ]
        ?? $GLOBALS['closed_site'][ $option ] ?? $default;
}

function sanitize_text_field( string $text ): string {
    return trim( $text );
}

function wp_unslash( string $text ): string {
    return stripslashes( $text );
}

function apply_filters( string $hook, $value, $context = null ) {
    if ( $hook === 'trp_machine_translator_crawlers' && isset( $GLOBALS['trp_crawlers'] ) ) {
        return $GLOBALS['trp_crawlers'];
    }
    if ( $hook === 'cn_is_bot' ) {
        return $GLOBALS['cn_is_bot'] ?? $value;
    }
    return $hook === 'nonce_life' ? ( $GLOBALS['nonce_lifetimes'][ $context ] ?? $value ) : $value;
}

function wp_nonce_tick( $action = -1 ): float {
    return ceil( time() / ( apply_filters( 'nonce_life', DAY_IN_SECONDS, $action ) / 2 ) );
}

function expect_same( $expected, $actual, string $description ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $description . ' returned ' . var_export( $actual, true ) );
    }
}

expect_same( [], YSCacheIntegrations::formPlugins(), 'No form plugins are loaded' );
expect_same( false, YSCacheIntegrations::formContentRequiresBypass( '[wpforms id="10"]' ), 'Inactive shortcode' );
expect_same( true, YSCacheIntegrations::cacheableHtml( '<form class="wpforms-form"></form>' ), 'Inactive form markup' );

define( 'WPFORMS_VERSION', '2.0.5.1' );
define( 'FLUENTFORM_VERSION', '6.2.17' );
define( 'JET_FORM_BUILDER_VERSION', '3.6.8.2' );
define( 'WPCF7_VERSION', '6.2.5' );

expect_same(
    [ 'wpforms' => 'WPForms', 'fluentform' => 'Fluent Forms', 'jetformbuilder' => 'JetFormBuilder', 'contact-form-7' => 'Contact Form 7' ],
    YSCacheIntegrations::formPlugins(),
    'All supported plugins are detected'
);

foreach ( [
    '[wpforms id="10"]',
    '<!-- wp:wpforms/form-selector {"formId":"10"} /-->',
    '[fluentform id="7"]',
    '<!-- wp:fluentfom/guten-block {"formId":"7"} /-->',
    '[fluentform_payment_view]',
    '[jet_fb_form form_id="4" /]',
    '<!-- wp:jet-forms/form-block {"form_id":4} /-->',
    '[contact-form id="8"]',
    '[contact-form-7 id="8"]',
    '<!-- wp:contact-form-7/contact-form-selector {"id":8} /-->',
] as $content ) {
    $GLOBALS['queried_post'] = new WP_Post( $content );
    expect_same( true, YSCacheIntegrations::bypass(), 'Direct form embed ' . $content );
}

foreach ( [
    'A page with no form.',
    '[[wpforms id="10"]]',
    '[wpforms_related id="10"]',
    '<!-- wp:contact-form-7/contact-form-selector-demo /-->',
] as $content ) {
    $GLOBALS['queried_post'] = new WP_Post( $content );
    expect_same( false, YSCacheIntegrations::bypass(), 'Ordinary content ' . $content );
}

// 翻譯服務替某個語言抓原文頁（Linguise、GTranslate），或請求看得到 Weglot 的未公開語言：WordPress 依標頭改變整頁。只看網址的快取層
// （WordPress 內的本機快取、CDN、Nginx）不共用；提前快取的讀取器已依標頭分開存放或略過，照常寫入。WordPress 當成 JSON 或 XML 的請求也一樣。
$GLOBALS['queried_post'] = new WP_Post( 'A page with no form.' );
$shared = static fn (): array => [ YSCacheIntegrations::bypass(), YSCacheIntegrations::bypass( false, false, true ) ];
foreach ( [ [ 'HTTP_LINGUISE_ORIGINAL_LANGUAGE', 'fr' ], [ 'HTTP_X_GT_LANG', '' ], [ 'HTTP_WEGLOT_PRIVATE', '1' ], [ 'HTTP_WG_EDITOR_SESSION', 'abc' ],
    [ 'HTTP_ACCEPT', 'text/html, application/json' ], [ 'HTTP_ACCEPT', 'text/html, application/rss+xml' ], [ 'CONTENT_TYPE', 'application/json' ] ] as [ $header, $value ] ) {
    $_SERVER[ $header ] = $value;
    expect_same( [ true, false ], $shared(), 'A render that depends on ' . $header . ': ' . $value );
    unset( $_SERVER[ $header ] );
}
foreach ( [ 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8', '*/*' ] as $accept ) {
    $_SERVER['HTTP_ACCEPT'] = $accept;
    expect_same( [ false, false ], $shared(), 'An ordinary visitor with Accept: ' . $accept );
    unset( $_SERVER['HTTP_ACCEPT'] );
}
expect_same( [ false, false ], $shared(), 'An ordinary visitor of the same page' );

foreach ( [
    '<footer><form class="wpforms-validate wpforms-form" /></footer>',
    '<form class="custom"><input type="hidden" name="wpforms[id]" value="10"></form>',
    '<form class="frm-fluent-form fluent_form_7"></form>',
    '<form><input TYPE=HIDDEN name=_fluentform_7_fluentformnonce></form>',
    '<div class="frm-fluent-form ff_conv_app ff_conv_app_frame"></div>',
    '<form class="jet-form-builder layout-column submit-type-ajax"></form>',
    '<form><input type="hidden" name="_jet_engine_booking_form_id" value="4"></form>',
    '<FORM CLASS=\'wpcf7-form init\'></FORM>',
    '<form><input name="_wpcf7" type="hidden" value="8"></form>',
] as $html ) {
    expect_same( false, YSCacheIntegrations::cacheableHtml( $html ), 'Rendered form ' . $html );
}

foreach ( [
    '<form class="search-form"><input type="search" name="s"></form>',
    '<form class="wpforms-form-styled"><input type="text" name="_wpcf7"></form>',
    '<div class="frm-fluent-form">Plain container</div>',
    '<p>CSS class wpforms-form</p><style>.wpcf7-form{display:none}</style>',
    '<!-- <form class="jet-form-builder"></form> -->',
    '<script>const example = \'<form class="wpcf7-form"><input name="_wpcf7" type="hidden"></form>\';</script>',
] as $html ) {
    expect_same( true, YSCacheIntegrations::cacheableHtml( $html ), 'Public markup ' . $html );
}

final class WPCF7_ContactForm {
    public static string $option = '';
    public static string $type = 'text';
    public static bool $membersOnly = false;

    public static function get_instance( int $id ): ?self { return $id === 8 ? new self() : null; }
    public function is_true( string $name ): bool { return $name === 'subscribers_only' && self::$membersOnly; }
    public function in_demo_mode(): bool { return false; }
    public function scan_form_tags(): array {
        return [ new class( self::$type ) {
            public function __construct( public string $basetype ) {}
            public function has_option( string $name ): bool { return $name === WPCF7_ContactForm::$option; }
        } ];
    }
}

$_SERVER['REQUEST_URI'] = '/en/contact/';
$unitTag = 'wpcf7-f8-p12-o1';
$publicForm = '<form class="wpcf7-form init" method="post" action="/en/contact/#' . $unitTag . '" data-status="init">';
foreach ( [ '_wpcf7' => '8', '_wpcf7_version' => WPCF7_VERSION, '_wpcf7_locale' => 'en_US', '_wpcf7_unit_tag' => $unitTag,
    '_wpcf7_container_post' => '12', '_wpcf7_posted_data_hash' => '' ] as $name => $value ) {
    $publicForm .= '<input type="hidden" name="' . $name . '" value="' . $value . '">';
}
$publicForm .= '<input type="text" name="visitor-name"></form>';
foreach ( [
    'wpcf7_form_elements' => 'wpcf7_turnstile_prepend_widget',
    'wpcf7_form_tag_data_option' => 'wpcf7_listo',
    'wpcf7_form_hidden_fields' => 'wpcf7_recaptcha_add_hidden_fields',
    'wpcf7_form_class_attr' => 'wpcf7_acceptance_form_class_attr',
    'wpcf7_form_enctype' => 'wpcf7_file_form_enctype_filter',
] as $hook => $nativeCallback ) {
    $wp_filter[ $hook ] = (object) [ 'callbacks' => [ [ [ 'function' => $nativeCallback ] ] ] ];
}
expect_same( false, YSCacheIntegrations::cacheableHtml( $publicForm ), 'Public CF7 is opt-in' );
expect_same( true, YSCacheIntegrations::cacheableHtml( $publicForm, true ), 'Plain public CF7 with verified hidden fields' );
expect_same( false, YSCacheIntegrations::formContentRequiresBypass( '[contact-form-7 id="8"]', true ), 'Opt-in defers CF7 inspection until rendering' );
expect_same( true, YSCacheIntegrations::formContentRequiresBypass( '[contact-form-7 id="8"][jet_fb_form form_id="4"]', true ), 'Opt-in protects mixed plugin shortcodes' );
expect_same( true, YSCacheIntegrations::formContentRequiresBypass( '[fluentform_payment_view]', true ), 'Payment views stay private' );
expect_same( true, YSCacheIntegrations::formContentRequiresBypass( '[jet_fb_form form_id="4"]', true ), 'Existing CF7 opt-in does not enable other vendors' );
expect_same( false, YSCacheIntegrations::formContentRequiresBypass( '[jet_fb_form form_id="4"]', true, true ), 'Reviewed shortcode is inspected after rendering' );
$simpleMarkup = new ReflectionMethod( \YangSheep\Cache\YSCachePublicForms::class, 'simpleMarkup' );
foreach ( [
    '[contact-form-7 id="f02a" title="Contact"]' => true,
    '<!-- wp:shortcode -->[contact-form-7 id="8"]<!-- /wp:shortcode -->' => true,
    '[contact-form-7 id="8"][dynamic_message]' => false,
    '[contact-form-7 id="8"]<!-- wp:example/private /-->' => false,
    '<aside>[contact-form-7 id="8"]</aside>' => false,
] as $source => $eligible ) {
    expect_same( $eligible, \YangSheep\Cache\YSCachePublicForms::dedicatedContactContent( $source ), $source );
}
foreach ( [ "ys-public-form/1\n[]", "ys-public-form/99\n[]", "ys-public-form/2\n", 'ordinary text', '<html>wpcf7-form</html>',
    "ys-public-cf7/1\n<html>wpcf7-form</html>", "ys-public-cf7/1\n<html>" . $publicForm ] as $record ) {
    expect_same( null, \YangSheep\Cache\YSCachePublicForms::unpack( $record ), 'Reject malformed or unrecognized public form record' );
}
if ( PHP_VERSION_ID < 80100 ) {
    $simpleMarkup->setAccessible( true );
}
$wpForm = '<form method="post" class="wpforms-form" data-formid="5">%s</form>';
foreach ( [
    '<input type="text" name="email">' => true,
    '<textarea name="message"></textarea>' => true,
    '<textarea name="message">Private default</textarea>' => false,
    '<input type="text" value="customer">' => false,
    '<input type="hidden" name="custom_session">' => false,
    '<input type="file">' => false,
    '<input type="radio" name="kind" value="a">' => false,
    '<select name="area"><option value="a">A</option></select>' => false,
    '<div class="cf-turnstile"></div>' => false,
    '<script>customScript();</script>' => false,
] as $field => $expected ) {
    expect_same( $expected, $simpleMarkup->invoke( null, sprintf( $wpForm, $field ), 'wpforms', 5 ), $field );
}
ob_start();
\YangSheep\Cache\YSCachePublicForms::observeEnqueueStart();
echo '<meta name="test-visitor" content="native">';
\YangSheep\Cache\YSCachePublicForms::observeEnqueueEnd();
$nativeOutput = ob_get_clean();
expect_same( '<meta name="test-visitor" content="native">', $nativeOutput, 'Native enqueue output is preserved' );
expect_same( null, \YangSheep\Cache\YSCachePublicForms::pack( '<html>public</html>' ), 'Direct enqueue output prevents local storage' );
foreach ( [
    str_replace( 'data-status="init"', 'data-status="sent"', $publicForm ),
    str_replace( 'value=""', 'value="post-data"', $publicForm ),
    str_replace( '/en/contact/#', '/other/#', $publicForm ),
    str_replace( '</form>', '<input type="hidden" name="_wpnonce" value="nonce"></form>', $publicForm ),
    str_replace( '</form>', '<input type="hidden" name="_wpcf7_recaptcha_response" value=""></form>', $publicForm ),
    str_replace( '</form>', '<div class="cf-turnstile" data-sitekey="public"></div></form>', $publicForm ),
    substr( $publicForm, 0, -7 ),
    $publicForm . '<form class="wpforms-form"></form>',
    $publicForm . '<form class="frm-fluent-form"></form>',
    $publicForm . '<form class="jet-form-builder"></form>',
    '<p class="wpcf7-subscribers-only">Login required</p>',
] as $unsafeForm ) {
    expect_same( false, YSCacheIntegrations::cacheableHtml( $unsafeForm, true ), 'A private, incomplete or mixed form remains excluded' );
}
WPCF7_ContactForm::$option = 'default';
expect_same( false, YSCacheIntegrations::cacheableHtml( $publicForm, true ), 'Contextual default values bypass' );
WPCF7_ContactForm::$option = '';
WPCF7_ContactForm::$type = 'file';
expect_same( false, YSCacheIntegrations::cacheableHtml( $publicForm, true ), 'Unapproved field types bypass' );
WPCF7_ContactForm::$type = 'text';
WPCF7_ContactForm::$membersOnly = true;
expect_same( false, YSCacheIntegrations::cacheableHtml( $publicForm, true ), 'Members-only forms bypass' );
WPCF7_ContactForm::$membersOnly = false;
final class WPCF7_RECAPTCHA {
    public static bool $enabled = false;
    public static function get_instance(): self { return new self(); }
    public function is_active(): bool { return self::$enabled; }
}
WPCF7_RECAPTCHA::$enabled = true;
expect_same( false, YSCacheIntegrations::supportsPublicContactForms(), 'Enabling CAPTCHA also prevents existing cached pages from being read' );
WPCF7_RECAPTCHA::$enabled = false;
$wp_filter['wpcf7_form_elements'] = (object) [ 'callbacks' => [ [ [ 'function' => static fn ( $html ) => $html ] ] ] ];
expect_same( false, YSCacheIntegrations::cacheableHtml( $publicForm, true ), 'Unknown form output hooks bypass' );
unset( $wp_filter['wpcf7_form_elements'], $_SERVER['REQUEST_URI'] );

expect_same( true, YSCacheIntegrations::allowsExternalHtml(), 'No TranslatePress installation' );
class_alias( TestTranslatePress::class, 'TRP_Translate_Press' );
class_alias( TestTranslatePressModuleSettings::class, 'YangSheep\TPAddons\Support\YSTPAddonsModules' );
expect_same( true, YSCacheIntegrations::allowsExternalHtml(), 'Languages selected by URL' );
expect_same( 'en_US', YSCacheIntegrations::languageVariant(), 'Base language variant' );

// 外掛看出請求者是爬蟲（或站方封鎖的 IP）時少輸出內容，卻不標示這一頁不能快取：輸出時才知道少了什麼，由 requesterSpecific() 以整頁
// 判斷能不能寫入。bypass() 不看，爬蟲照常拿到已經存好的頁面。
$googlebot = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
$chrome = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/148.0.0.0 Safari/537.36';
$preloads = [ 'a desktop preload' => YangSheep\Cache\YSCachePreload::DESKTOP_AGENT, 'a phone preload' => YangSheep\Cache\YSCachePreload::PHONE_AGENT ];
$reduced = static function ( string $agent, string $html = '<p>Public page</p>', array $server = [] ): bool {
    $before = $_SERVER;
    $_SERVER = array_replace( $_SERVER, [ 'HTTP_USER_AGENT' => $agent ], $server );
    try {
        return YSCacheIntegrations::requesterSpecific( $html );
    } finally {
        $_SERVER = $before;
    }
};
expect_same( false, $reduced( $googlebot ), 'A crawler render of a site without these plugins' );

// TranslatePress 自動翻譯在渲染時才翻譯新的文字，預設不替爬蟲翻譯：爬蟲觸發的翻譯頁可能還有原文。User-Agent 的規則（含篩選器）與
// TRP_Machine_Translator::is_crawler() 相同，所以把外掛、網站與預載自己的 User-Agent 都比對一次。
$GLOBALS['queried_post'] = new WP_Post( 'A page with no form.' );
$agents = static function ( string $agent, string $language, ?array $machine ) use ( $reduced, $shared ): array {
    $GLOBALS['TRP_LANGUAGE'] = $language;
    $GLOBALS['trp_machine'] = $machine;
    $_SERVER['HTTP_USER_AGENT'] = $agent;
    $result = [ $reduced( $agent ), $shared() ];
    unset( $_SERVER['HTTP_USER_AGENT'], $GLOBALS['TRP_LANGUAGE'], $GLOBALS['trp_machine'] );
    return $result;
};
$automatic = [ 'machine-translation' => 'yes', 'block-crawlers' => 'yes' ];
foreach ( [ $googlebot, 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 [Pinterest/iOS]',
    'Baiduspider', 'Mozilla/5.0 (Linux; Android 15) AppleWebKit/537.36 Mobile Safari/537.36 YJApp-ANDROID jp.co.yahoo.android.yjtop/3.200.0' ] as $agent ) {
    expect_same( [ true, [ false, false ] ], $agents( $agent, 'de_DE', $automatic ), 'A translated page opened first by ' . $agent );
}
// 設定精靈只存下 machine-translation。沒有存的設定由 TranslatePress 以預設值補上，不替爬蟲翻譯是預設。
expect_same( [ true, [ false, false ] ], $agents( $googlebot, 'de_DE', [ 'machine-translation' => 'yes' ] ), 'A translated page opened first by a crawler, with settings saved by the setup wizard' );
foreach ( [
    'the default language' => [ $googlebot, 'en_US', $automatic ],
    'automatic translation turned off' => [ $googlebot, 'de_DE', [ 'machine-translation' => 'no', 'block-crawlers' => 'yes' ] ],
    'crawlers allowed to trigger translations' => [ $googlebot, 'de_DE', [ 'machine-translation' => 'yes', 'block-crawlers' => 'no' ] ],
    'no automatic translation settings' => [ $googlebot, 'de_DE', null ],
    'an ordinary visitor' => [ $chrome, 'de_DE', $automatic ],
    'a desktop preload' => [ $preloads['a desktop preload'], 'de_DE', $automatic ],
    'a phone preload' => [ $preloads['a phone preload'], 'de_DE', $automatic ],
] as $label => $case ) {
    expect_same( [ false, [ false, false ] ], $agents( ...$case ), 'Share the render with ' . $label );
}
$GLOBALS['trp_crawlers'] = 'examplebot';
expect_same( [ true, false ], [ $agents( 'ExampleBot/1.0', 'de_DE', $automatic )[0], $agents( 'Baiduspider', 'de_DE', $automatic )[0] ], 'Follow the site\'s own list of crawlers' );
$GLOBALS['trp_crawlers'] = '';
expect_same( false, $agents( $googlebot, 'de_DE', $automatic )[0], 'An empty list names no crawler' );
unset( $GLOBALS['trp_crawlers'] );

// iubenda、Cookie Notice 與 Advanced Ads：依各自的設定與名單，只看自己會少輸出內容的請求。
require __DIR__ . '/fixtures/crawler-plugins.php';
$only = static function ( string $plugin ): void {
    iubenda()->options['cs']['parse'] = $plugin === 'iubenda';
    Cookie_Notice()->options['general']['bot_detection'] = $plugin === 'notice';
    $GLOBALS['advanced_ads'] = $plugin === 'ads' ? [ 'block-bots' => '1' ] : [ 'block-bots' => '' ];
};
foreach ( [ 'iubenda' => 'iubenda leaves tracking scripts unblocked', 'notice' => 'Cookie Notice leaves its banner out', 'ads' => 'Advanced Ads leaves its ads out' ] as $plugin => $label ) {
    $only( $plugin );
    expect_same( true, $reduced( $googlebot ), $label . ' for a crawler' );
    foreach ( [ 'a visitor' => $chrome ] + $preloads as $who => $agent ) {
        expect_same( false, $reduced( $agent ), $label . ' for crawlers only, not for ' . $who );
    }
}
$only( '' );
expect_same( false, $reduced( $googlebot ), 'A crawler render with those options turned off' );
// 新版 Cookie Notice 在 WP_CACHE 開啟時以 cn_is_bot 篩選器一律輸出同意聲明。
$only( 'notice' );
$GLOBALS['cn_is_bot'] = false;
expect_same( false, $reduced( $googlebot ), 'A Cookie Notice that shows its banner to crawlers as well' );
unset( $GLOBALS['cn_is_bot'] );
Cookie_Notice()->bot_detect = null;
expect_same( false, $reduced( $googlebot ), 'A Cookie Notice without crawler detection' );
// Advanced Ads 2.x 由自己的類別判斷；站方也能對某些 IP 隱藏廣告。
$only( 'ads' );
final class FixtureAdsConditional {
    public static bool $bot = false;
    public static function is_ua_bot(): bool { return self::$bot; }
}
class_alias( FixtureAdsConditional::class, 'AdvancedAds\Utilities\Conditional' );
expect_same( false, $reduced( $googlebot ), 'Advanced Ads 2 decides by itself who is a crawler' );
FixtureAdsConditional::$bot = true;
expect_same( true, $reduced( $chrome ), 'A visitor that Advanced Ads 2 takes for a crawler' );
$only( '' );
expect_same( false, $reduced( $chrome ), 'Advanced Ads 2 shows its ads to crawlers by default' );
$office = [ 'HTTP_CF_CONNECTING_IP' => '203.0.113.20' ];
$GLOBALS['advanced_ads'] = [ 'hide-for-ip-address' => [ 'enabled' => '1', 'ips' => '203.0.113.20' ] ];
expect_same( false, $reduced( $chrome, '<p>Public page</p>', $office ), 'An address list left behind by a deactivated Advanced Ads' );
define( 'ADVADS_VERSION', '2.0.5' );
foreach ( [ 'Advanced Ads 2.0.5', 'A newer Advanced Ads' ] as $version ) {
    if ( $version !== 'Advanced Ads 2.0.5' ) {
        // 另一個外掛可能也有沒有前綴的同名函式，新版只看自己的。
        function advads_get_user_ip_address() {
            return $_SERVER['HTTP_X_REAL_IP'] ?? '';
        }
        $office = [ 'HTTP_X_REAL_IP' => '203.0.113.20', 'HTTP_CF_CONNECTING_IP' => '192.0.2.9' ];
    }
    foreach ( [ 'hides its ads from this address' => [ true, [ 'enabled' => '1', 'ips' => "203.0.113.20\r\n198.51.100.1" ] ], 'hides its ads from other addresses' => [ false, [ 'enabled' => '1', 'ips' => '198.51.100.1' ] ],
        'has a list of addresses that is turned off' => [ false, [ 'ips' => '203.0.113.20' ] ], 'has no list of addresses' => [ false, [ 'enabled' => '1' ] ] ] as $label => [ $expected, $list ] ) {
        $GLOBALS['advanced_ads'] = [ 'hide-for-ip-address' => $list ];
        expect_same( $expected, $reduced( $chrome, '<p>Public page</p>', $office ), $version . ' ' . $label );
    }
}
unset( $GLOBALS['advanced_ads'] );

// PixelYourSite：判定為爬蟲、快取預載或封鎖的 IP 時可能不輸出追蹤程式碼，免費版（只定義 PYS_FREE_VERSION）與 Pro 版相同。頁面上有
// pysOptions 就沒有少。
require __DIR__ . '/fixtures/pixelyoursite.php';
expect_same( false, $reduced( $googlebot ), 'PixelYourSite without its main object' );
$pixels = static function ( bool $bot, bool $preload = false, ?array $options = null ): void {
    $GLOBALS['fixture_pys'] = new class( $bot, $preload, $options ) {
        public function __construct( private bool $bot, private bool $preload, private ?array $options ) {}
        public function is_user_agent_bot(): bool { return $this->bot; }
        public function isCachePreload(): bool { return $this->preload; }
        public function getOption( string $name ) { return $this->options[ $name ] ?? null; }
        public function get_user_ip(): string { return '203.0.113.20'; }
    };
};
$tracked = '<script>var pysOptions = {};</script>';
foreach ( [
    'a crawler' => [ true, true ], 'a cache preload' => [ true, false, true ],
    'a blocked address' => [ true, false, false, [ 'block_ip_enabled' => true, 'blocked_ips' => [ '198.51.100.1', '203.0.113.20' ] ] ],
    'a visitor' => [ false, false ], 'a visitor whose address is not blocked' => [ false, false, false, [ 'block_ip_enabled' => true, 'blocked_ips' => [ '198.51.100.1' ] ] ],
    'an address on a list that is turned off' => [ false, false, false, [ 'block_ip_enabled' => false, 'blocked_ips' => [ '203.0.113.20' ] ] ],
    'a list that was never saved' => [ false, false, false, [ 'block_ip_enabled' => true ] ],
] as $who => $case ) {
    $pixels( ...array_slice( $case, 1 ) );
    expect_same( [ $case[0], false ], [ $reduced( $chrome ), $reduced( $chrome, $tracked ) ], 'A page without tracking code, and one with it, for ' . $who );
}
$GLOBALS['fixture_pys'] = new PixelYourSite\LegacyPYS();
expect_same( false, $reduced( $googlebot ), 'A PixelYourSite without crawler detection' );
unset( $GLOBALS['fixture_pys'] );

// 維護模式、即將推出或全站密碼開著時，只有允許的 IP 或爬蟲看得到一般頁面，外掛也沒有標示這一頁不能快取：存下就等於對所有人開放。模式
// 關著，或這個網址本來就對所有人開放時照常寫入。
$office = [ 'REMOTE_ADDR' => '203.0.113.20' ];
$GLOBALS['closed_site'] = [ 'wp_maintenance_active' => '1', 'wp_maintenance_ipaddresses' => [ '203.0.113.20' ] ];
expect_same( false, $reduced( $chrome, '<p>Public page</p>', $office ), 'Settings left behind by a maintenance plugin that is not active' );
require __DIR__ . '/fixtures/closed-site-plugins.php';
$lightstart = static fn ( array $general ): array => [ 'wpmm_settings' => [ 'general' => $general + [ 'status' => 1, 'bypass_bots' => 0, 'exclude' => '' ] ] ];
$maintenance = static fn ( array $options ): array => [ 'mtnc-options' => [ 'options' => $options + [ 'status' => '1', 'excludese' => '0', 'ip_whitelist' => '' ] ] ];
foreach ( [
    'no closed site' => [ false, [], $googlebot ],
    'Password Protected, an allowed address' => [ true, [ 'password_protected_status' => '1', 'password_protected_allowed_ip_addresses' => "198.51.100.1\n203.0.113.20" ], $chrome ],
    'Password Protected, another address' => [ false, [ 'password_protected_status' => '1', 'password_protected_allowed_ip_addresses' => '198.51.100.1' ], $chrome ],
    'Password Protected turned off' => [ false, [ 'password_protected_status' => '', 'password_protected_allowed_ip_addresses' => '203.0.113.20' ], $chrome ],
    'LightStart, an allowed address' => [ true, $lightstart( [ 'exclude' => [ '/about', '203.0.113.20 # office' ] ] ), $chrome ],
    'LightStart, part of an allowed address' => [ true, $lightstart( [ 'exclude' => [ '203.0.113.' ] ] ), $chrome ],
    'LightStart, another address' => [ false, $lightstart( [ 'exclude' => [ '/about', '198.51.100.1', '# 203.0.113.20', '' ] ] ), $chrome ],
    'LightStart without a list' => [ false, $lightstart( [] ), $chrome ],
    'LightStart turned off' => [ false, $lightstart( [ 'status' => 0, 'bypass_bots' => 1, 'exclude' => [ '203.0.113.20' ] ] ), $googlebot ],
    'LightStart, a search engine that is let in' => [ true, $lightstart( [ 'bypass_bots' => 1 ] ), $googlebot ],
    'LightStart, a visitor while search engines are let in' => [ false, $lightstart( [ 'bypass_bots' => 1 ] ), $chrome ],
    'LightStart without settings' => [ false, [ 'wpmm_settings' => '' ], $googlebot ],
    'Maintenance, an allowed address' => [ true, $maintenance( [ 'ip_whitelist' => "198.51.100.1\r\n203.0.113.20\r\n" ] ), $chrome ],
    'Maintenance, another address' => [ false, $maintenance( [ 'ip_whitelist' => '198.51.100.1' ] ), $chrome ],
    'Maintenance, a search engine that is let in' => [ true, $maintenance( [ 'excludese' => '1' ] ), $googlebot ],
    'Maintenance, a visitor while search engines are let in' => [ false, $maintenance( [ 'excludese' => '1' ] ), $chrome ],
    'Maintenance, a search engine that is not let in' => [ false, $maintenance( [] ), $googlebot ],
    'Maintenance turned off' => [ false, $maintenance( [ 'status' => '0', 'excludese' => '1', 'ip_whitelist' => '203.0.113.20' ] ), $googlebot ],
    'Minimal Coming Soon, a search engine that is let in' => [ true, [ 'signals_csmm_options' => [ 'status' => '1', 'exclude_se' => '1' ] ], $googlebot ],
    'Minimal Coming Soon, a visitor while search engines are let in' => [ false, [ 'signals_csmm_options' => [ 'status' => '1', 'exclude_se' => '1' ] ], $chrome ],
    'Minimal Coming Soon, a search engine that is not let in' => [ false, [ 'signals_csmm_options' => [ 'status' => '1', 'exclude_se' => '2' ] ], $googlebot ],
    'Minimal Coming Soon turned off' => [ false, [ 'signals_csmm_options' => [ 'status' => '2', 'exclude_se' => '1' ] ], $googlebot ],
    'WP Maintenance, an allowed address' => [ true, [ 'wp_maintenance_active' => '1', 'wp_maintenance_ipaddresses' => [ '198.51.100.1', '203.0.113.20' ] ], $chrome ],
    'WP Maintenance, another address' => [ false, [ 'wp_maintenance_active' => '1', 'wp_maintenance_ipaddresses' => [ '198.51.100.1', '' ] ], $chrome ],
    'WP Maintenance turned off' => [ false, [ 'wp_maintenance_active' => '0', 'wp_maintenance_ipaddresses' => [ '203.0.113.20' ] ], $chrome ],
    'WP Maintenance without a list' => [ false, [ 'wp_maintenance_active' => '1' ], $chrome ],
] as $label => [ $expected, $options, $agent ] ) {
    $GLOBALS['closed_site'] = $options;
    expect_same( $expected, $reduced( $agent, '<p>Public page</p>', $office ), $label );
}
unset( $GLOBALS['closed_site'] );

TestTranslatePressModuleSettings::$autoDetect = true;
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'de-DE,en-US;q=0.8';
expect_same( false, YSCacheIntegrations::allowsExternalHtml(), 'YS automatic language suggestion' );
expect_same( 'en_US:de_DE', YSCacheIntegrations::languageVariant(), 'YS HTML cache varies by suggestion' );

TestTranslatePressModuleSettings::$autoDetect = false;
class_alias( TestTranslatePressAutomaticDetection::class, 'TRP_IN_Automatic_Language_Detection' );
expect_same( false, YSCacheIntegrations::allowsExternalHtml(), 'TranslatePress paid automatic language detection' );
expect_same( null, YSCacheIntegrations::languageVariant(), 'IP-based suggestions cannot share the local HTML key' );

$GLOBALS['nonce_lifetimes'] = [ -1 => PHP_INT_MAX, 'wp_rest' => PHP_INT_MAX, 'ajax-event-nonce' => PHP_INT_MAX ];
expect_same( 90, YSCacheIntegrations::externalHtmlTtl( 90 ), 'The requested expiry is never increased' );
expect_same( 0, YSCacheIntegrations::externalHtmlTtl( -1 ), 'An invalid configured expiry stays private' );

$GLOBALS['nonce_lifetimes']['wp_rest'] = 4;
expect_same( 0, YSCacheIntegrations::externalHtmlTtl( 90 ), 'An expiring REST nonce prevents caching' );
$GLOBALS['nonce_lifetimes']['wp_rest'] = 24;
$ttl = YSCacheIntegrations::externalHtmlTtl( 90 );
expect_same( true, $ttl >= 0 && $ttl <= 9, 'The REST nonce filter caps FastCGI TTL' );

define( 'YS_ECOMMERCE_VERSION', '3.0.1' );
$GLOBALS['nonce_lifetimes']['ys_ec_cart_nonce'] = 4;
expect_same( 0, YSCacheIntegrations::externalHtmlTtl( 90 ), 'The YS CART nonce filter caps FastCGI TTL' );
expect_same( 5, count( explode( ':', YSCacheIntegrations::nonceVariant() ) ), 'Local and delegated cache track the same nonce actions, including the PixelYourSite AJAX event nonce' );
$GLOBALS['nonce_lifetimes']['ys_ec_cart_nonce'] = PHP_INT_MAX;
$GLOBALS['nonce_lifetimes']['ys_ec_auth'] = PHP_INT_MAX;
$GLOBALS['nonce_lifetimes']['ajax-event-nonce'] = 4;
expect_same( 0, YSCacheIntegrations::externalHtmlTtl( 90 ), 'The PixelYourSite AJAX event nonce filter caps shared HTML TTL' );

echo "Form, language, and nonce integrations passed.\n";
