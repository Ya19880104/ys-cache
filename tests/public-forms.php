<?php

// 逐訪客表單（YSCachePublicForms）：存下來的頁面不含表單與它的設定，每位訪客各自由表單外掛渲染一次。
// 掛鉤、短代碼與 HTML 解析用 WordPress 自己的程式；表單外掛是 tests/fixtures/form-plugins.php 的替身。

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

use FluentForm\App\Models\Form;
use FluentForm\App\Models\FormMeta;
use FluentForm\Fixture\Renderer;
use YangSheep\Cache\YSCacheIntegrations;
use YangSheep\Cache\YSCachePublicForms;

$includes = rtrim( $argv[1] ?? '', '/\\' ) . '/wp-includes/';
if ( ! is_file( $includes . 'html-api/class-wp-html-tag-processor.php' ) ) {
    fwrite( STDERR, "Usage: php tests/public-forms.php <WordPress 6.4+ directory> [Fluent Forms version]\n" );
    exit( 1 );
}

$finished = false;
register_shutdown_function( static function () use ( &$finished ): void {
    if ( ! $finished ) {
        echo "\nPublic form checks did not finish.\n";
        exit( 1 );
    }
} );

define( 'ABSPATH', dirname( $includes ) . '/' );
define( 'WPINC', 'wp-includes' );
define( 'DAY_IN_SECONDS', 86400 );
// 已確認的兩個版本與沒確認過的版本各跑一次：常數不能重新定義，其他版本在子程序裡檢查。
define( 'FLUENTFORM_VERSION', $argv[2] ?? '6.2.17' );

foreach ( [ 'plugin.php', 'class-wp-token-map.php', 'utf8.php', 'formatting.php', 'shortcodes.php', 'html-api/html5-named-character-references.php',
    'html-api/class-wp-html-attribute-token.php', 'html-api/class-wp-html-span.php', 'html-api/class-wp-html-text-replacement.php', 'html-api/class-wp-html-doctype-info.php', 'html-api/class-wp-html-decoder.php',
    'html-api/class-wp-html-tag-processor.php' ] as $file ) {
    if ( is_file( $includes . $file ) ) {
        require_once $includes . $file;
    }
}

final class WP_Post {
    public int $ID = 0;
    public string $post_content = '';
    public string $post_type = 'page';
    public string $post_status = 'publish';
    public string $post_password = '';

    public function __construct( array $fields ) {
        foreach ( $fields as $name => $value ) {
            $this->$name = $value;
        }
    }
}

/** 只有 wp_localize_script() 與讀回資料。 */
final class TestScripts {
    private array $data = [];

    public function get_data( string $handle, string $key ) {
        return $this->data[ $handle ][ $key ] ?? false;
    }

    public function localize( string $handle, string $name, array $values ): void {
        $script = 'var ' . $name . ' = ' . wp_json_encode( $values ) . ';';
        $before = $this->data[ $handle ]['data'] ?? '';
        $this->data[ $handle ]['data'] = $before === '' ? $script : $before . "\n" . $script;
    }
}

function wp_json_encode( $value, int $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
function __return_false(): bool { return false; }
/** WordPress 為內文的圖片加上 decoding（這裡只需要這一項）。 */
function wp_filter_content_tags( string $content ): string {
    $tags = new WP_HTML_Tag_Processor( $content );
    while ( $tags->next_tag( 'IMG' ) ) {
        $tags->set_attribute( 'decoding', 'async' );
    }
    return $tags->get_updated_html();
}
function wp_scripts(): TestScripts { return $GLOBALS['test_scripts']; }
function wp_localize_script( string $handle, string $name, array $values ): void { wp_scripts()->localize( $handle, $name, $values ); }
function wp_enqueue_scripts(): void { do_action( 'wp_enqueue_scripts' ); }
function get_queried_object(): ?WP_Post { return $GLOBALS['test_page']; }
function get_queried_object_id(): int { return $GLOBALS['test_page']->ID ?? 0; }
function get_the_ID(): int { return $GLOBALS['test_page']->ID ?? 0; }
function is_singular(): bool { return $GLOBALS['test_page'] !== null; }
function in_the_loop(): bool { return $GLOBALS['test_loop']; }
function post_password_required(): bool { return false; }
function get_post( int $id ): ?WP_Post { return $GLOBALS['test_posts'][ $id ] ?? null; }
function get_post_meta( int $id ): array { return []; }
function get_option( string $name, $default = false ) { return $default; }
function _x( string $text ): string { return $text; }
function wp_kses_uri_attributes(): array { return [ 'src', 'href' ]; }
/** WordPress 在附件頁的內文前加上檔案連結。 */
function prepend_attachment( string $content ): string { return '<p class="attachment">檔案</p>' . $content; }
function do_blocks( string $content ): string { return preg_replace( '~<!--\s+/?wp:.*?-->\n?~s', '', $content ); }

require __DIR__ . '/fixtures/form-plugins.php';
require dirname( __DIR__ ) . '/src/YSCacheEarlyRequest.php';
require dirname( __DIR__ ) . '/src/YSCacheIntegrations.php';
require dirname( __DIR__ ) . '/src/YSCachePublicForms.php';

function expect_same( $expected, $actual, string $description ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $description . ' returned ' . substr( var_export( $actual, true ), 0, 3000 ) );
    }
}

/** 一次新的請求：掛鉤、短代碼與腳本資料都從頭登記。 */
function boot( string $content, ?callable $site = null ): void {
    $GLOBALS['wp_filter'] = $GLOBALS['wp_actions'] = $GLOBALS['wp_filters'] = $GLOBALS['wp_current_filter'] = $GLOBALS['shortcode_tags'] = [];
    $GLOBALS['test_scripts'] = new TestScripts();
    $GLOBALS['test_page'] = new WP_Post( [ 'ID' => 12, 'post_content' => $content ] );
    $GLOBALS['test_loop'] = false;
    add_filter( 'the_content', 'do_blocks', 9 );
    add_filter( 'the_content', 'do_shortcode', 11 );
    add_filter( 'the_content', 'wp_filter_content_tags', 12 );
    Renderer::boot();
    add_shortcode( 'wpforms', [ TestWpForms::class, 'shortcode' ] );
    if ( $site ) {
        $site();
    }
}

/** 佈景主題渲染整頁。$around 是內容以外的區塊（側欄、頁尾小工具）；$theme：blocks 是區塊佈景主題，script 是腳本標籤多出的屬性。 */
function page( string $content, ?callable $around = null, array $theme = [] ): string {
    if ( ! did_action( 'wp_enqueue_scripts' ) ) {
        wp_enqueue_scripts();
    }
    $GLOBALS['test_loop'] = true;
    $body = apply_filters( 'the_content', $content );
    $GLOBALS['test_loop'] = false;
    expect_same( false, has_filter( 'all' ), 'Hooks are watched only while the form renders' );
    $aside = $around ? $around() : '';
    if ( ! empty( $theme['blocks'] ) ) {
        $body = str_replace( ']]>', ']]&gt;', convert_smilies( wptexturize( $body ) ) );
    }
    ob_start();
    do_action( 'wp_footer' );
    $footer = ob_get_clean();
    $data = wp_scripts()->get_data( 'fluent-form-submission', 'data' );
    return "<!DOCTYPE html>\n<html lang=\"zh-TW\"><head><title>貸款諮詢</title></head><body><header>網站選單</header><main>" . $body . '</main>' . $aside . $footer
        . ( $data ? '<script' . ( $theme['script'] ?? '' ) . " id=\"fluent-form-submission-js-extra\">\n" . $data . "\n//# sourceURL=fluent-form-submission-js-extra\n</script>\n" : '' )
        . ( str_contains( $body, 'wpforms-form' ) ? "<script type='text/javascript'>\n/* <![CDATA[ */\nvar wpforms_settings = " . wp_json_encode( wpforms()->frontend->get_strings() ) . "\n/* ]]> */\n</script>" : '' )
        . '</body></html>';
}

/** 第一位訪客：原生渲染，並取得要存下來的內容（不能存就是 null）。 */
function miss( string $content, ?callable $site = null, ?callable $around = null, array $theme = [] ): array {
    boot( $content, $site );
    YSCachePublicForms::capture();
    $html = page( $content, $around, $theme );
    return [ $html, YSCachePublicForms::pack( $html ) ];
}

/** 下一位訪客：由存下來的內容組成頁面（不能用就是 null，改由 WordPress 渲染）。 */
function hit( string $content, string $record, ?callable $site = null ): ?string {
    boot( $content, $site );
    return YSCachePublicForms::unpack( $record );
}

/** 頁面裡每次渲染都不同的值。 */
function volatile( string $html ): array {
    preg_match_all( '~(?:_fluentformnonce" value="|"nonce":")([0-9a-f]{10})"~', $html, $nonces );
    return $nonces[1];
}

function normalized( string $html ): string {
    return preg_replace( [ '~(_fluentformnonce" value="|"nonce":")[0-9a-f]{10}~', '~_[0-9a-f]{32}~' ], [ '$1NONCE', '_ID' ], $html );
}

function choices( array $options ): array {
    return array_map( static fn ( $value, $label ): array => [ 'label' => $label, 'value' => (string) $value, 'calc_value' => '', 'image' => '' ], array_keys( $options ), $options );
}

function field( string $element, string $name, array $settings = [], array $attributes = [] ): array {
    return [ 'element' => $element, 'attributes' => $attributes + [ 'name' => $name, 'value' => '' ], 'settings' => $settings + [ 'label' => $name, 'conditional_logics' => [] ] ];
}

function form( array $fields, array $row = [] ): void {
    Form::$rows[3] = $row + [ 'title' => '諮詢', 'form_fields' => json_encode( [ 'fields' => $fields, 'submitButton' => [] ], JSON_UNESCAPED_UNICODE ) ];
}

$kind = field( 'input_radio', 'kind', [ 'label' => '諮詢項目', 'advanced_options' => choices( [ 'car' => '汽車', 'house' => '房屋' ] ) ], [ 'value' => 'house' ] );
$area = field( 'select', 'area', [ 'label' => '所在地區', 'advanced_options' => [
    [ 'label' => '本島', 'type' => 'optgroup', 'options' => choices( [ 'north' => '北部', 'south' => '南部' ] ) ], ...choices( [ 'island' => '離島' ] ),
] ], [ 'value' => 'south' ] );
$email = field( 'input_email', 'email' );
$usual = [ $email, $kind, $area, field( 'textarea', 'message' ) ];
$shortcode = "<!-- wp:shortcode -->\n[fluentform id=\"3\"]\n<!-- /wp:shortcode -->";
$content = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">免費諮詢</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>填寫表單後由專人聯絡。</p>\n<!-- /wp:paragraph -->\n\n"
    . $shortcode . "\n\n<!-- wp:paragraph -->\n<p>服務時間：週一至週五。</p>\n<!-- /wp:paragraph -->";
FormMeta::$rows[3] = [ [ 'meta_key' => 'formSettings', 'value' => '{}' ] ];
form( $usual );

// 沒有確認過的版本：整頁維持原生渲染。
if ( isset( $argv[2] ) ) {
    $supported = in_array( FLUENTFORM_VERSION, [ '6.2.17', '7.0.1' ], true );
    boot( $content );
    expect_same( $supported, YSCachePublicForms::available( 'fluentform' ), 'Reviewed version ' . FLUENTFORM_VERSION );
    expect_same( $supported, str_contains( YSCachePublicForms::fingerprint(), 'fluentform/' . FLUENTFORM_VERSION ), 'The cache key names the version' );
    expect_same( ! $supported, miss( $content )[1] === null, 'A page with Fluent Forms ' . FLUENTFORM_VERSION );
    $finished = true;
    echo "Fluent Forms " . FLUENTFORM_VERSION . " passed.\n";
    exit;
}

// 一般頁面內嵌一張表單：存下來的內容沒有表單，下一位訪客拿到相同的頁面和自己的新表單。
[ $first, $record ] = miss( $content );
expect_same( true, is_string( $record ), 'An ordinary page with one embedded form is stored' );
expect_same( 2, count( volatile( $first ) ), 'The native page has the form nonce and the script nonce' );
foreach ( [ ...volatile( $first ), 'frm-fluent-form', 'type="radio"', '<select', 'fluentFormVars' ] as $private ) {
    expect_same( false, str_contains( $record, $private ), 'The stored page does not contain ' . $private );
}
expect_same( true, str_contains( json_encode( json_decode( explode( "\n", $record, 2 )[1] ), JSON_UNESCAPED_UNICODE ), '填寫表單後由專人聯絡。' ), 'The stored page keeps the text around the form' );
$second = hit( $content, $record );
expect_same( normalized( $first ), normalized( (string) $second ), 'The next visitor receives the same page, options, order and defaults' );
expect_same( [], array_intersect( volatile( $first ), volatile( $second ) ), 'The next visitor has new nonces' );
expect_same( true, str_contains( $second, 'value="house" checked="1"' ) && str_contains( $second, '<option value="south"  selected>' ), 'The default choices are kept' );
expect_same( [], array_intersect( volatile( $second ), volatile( hit( $content, $record ) ) ), 'Every visitor has new nonces' );

// 沒有 HTML5 script 支援的佈景主題會在標籤加上 type。
expect_same( true, is_string( miss( $content, null, null, [ 'script' => ' type="text/javascript"' ] )[1] ), 'A theme that prints the script type' );
expect_same( null, miss( $content, null, null, [ 'script' => ' nonce="r4nd0m"' ] )[1], 'A script tag with a value of this response' );

// 區塊佈景主題在短代碼之後再整理整個樣板的文字：下拉的「- 請選擇 -」變成破折號，快取頁也要一樣。
[ $native, $stored ] = miss( $content, null, null, [ 'blocks' => true ] );
expect_same( true, str_contains( $native, '<option value="">&#8211; 請選擇 &#8211;</option>' ), 'The block theme changes the text of the form' );
expect_same( normalized( $native ), normalized( (string) hit( $content, (string) $stored ) ), 'A block theme page from the cache' );

// 表單以外的內容和其他頁面一樣快取：其他外掛可以改內文。
$banner = static fn () => add_filter( 'the_content', static fn ( string $html ): string => '<p>本週公告</p>' . $html, 20 );
$announced = miss( $content, $banner )[1];
expect_same( true, is_string( $announced ), 'Another plugin adds text around the form' );
expect_same( true, str_contains( (string) hit( $content, $announced, $banner ), '本週公告' ), 'The added text is part of the stored page' );

// 自訂程式掛在渲染期間觸發的掛鉤就維持原生渲染；送出時才觸發的掛鉤、只回傳固定值的函式不影響。
$accepted = [
    'a submission hook' => static fn () => add_action( 'fluentform/submission_inserted', static function (): void {} ),
    'the nonce check of the submission' => static fn () => add_filter( 'fluentform/nonce_verify', static fn (): bool => true ),
    'a constant answer' => static fn () => add_filter( 'fluentform/load_default_public', '__return_false' ),
    'the lifetime of the nonce' => static fn () => add_filter( 'nonce_life', static fn ( int $life ): int => $life * 2 ),
];
foreach ( $accepted as $label => $site ) {
    $stored = miss( $content, $site )[1];
    expect_same( true, is_string( $stored ), 'Custom code on ' . $label );
    expect_same( true, is_string( hit( $content, $stored, $site ) ), 'A hit with custom code on ' . $label );
}
foreach ( [ 'fluentform/rendering_form', 'fluentform/shortcode_defaults', 'fluentform/is_form_renderable', 'fluentform/form_class', 'fluentform/before_form_render', 'fluentform/rendering_field_data_select',
    'fluentform/rendering_field_html_input_radio', 'fluentform/render_item_submit_button', 'fluentform/global_form_vars', 'fluentform/after_form_render' ] as $hook ) {
    $site = static fn () => add_filter( $hook, static fn ( $value = null ) => $value );
    expect_same( null, miss( $content, $site )[1], 'Custom code on ' . $hook );
    expect_same( null, hit( $content, $record, $site ), 'Custom code added later on ' . $hook );
}

// 看不出是哪一張表單、或不只一張：維持原生渲染。
$widget = static fn (): string => '<aside>' . do_shortcode( '[fluentform id="3"]' ) . '</aside>';
$again = static function () use ( $content ): string {
    $GLOBALS['test_loop'] = true;
    apply_filters( 'the_content', $content );
    $GLOBALS['test_loop'] = false;
    return '';
};
foreach ( [
    'two forms' => [ $content . "\n[fluentform id=\"4\"]" ],
    'the same form twice' => [ $content . "\n[fluentform id=\"3\"]" ],
    'another form plugin' => [ $content . "\n[wpforms id=\"5\"]" ],
    'other attributes' => [ str_replace( 'id="3"', 'id="3" theme="ffs_modern"', $content ) ],
    'a form block' => [ str_replace( $shortcode, '<!-- wp:fluentfom/guten-block {"formId":"3"} /-->', $content ) ],
    'a form added by other code' => [ '<p>沒有表單的內容</p>', static fn () => add_filter( 'the_content', static fn ( string $html ): string => $html . '[fluentform id="3"]', 10 ) ],
    'a second form in a widget' => [ $content, null, $widget ],
    'a form only in a widget' => [ '<p>沒有表單的內容</p>', null, $widget ],
    'a form rendered twice and shown once' => [ $content, null, $again ],
    'a second form that is not published' => [ $content . "\n[fluentform id=\"9\"]" ],
    'a form that other code changes' => [ $content, static fn () => add_filter( 'the_content', static fn ( string $html ): string => str_replace( 'ff-btn-submit', 'ff-btn-submit wide', $html ), 20 ) ],
] as $label => $case ) {
    Form::$rows[4] = Form::$rows[3];
    expect_same( null, miss( ...$case )[1], 'A page with ' . $label );
}

// 欄位：固定選項的單選與下拉可以；依訪客改變的選項、條件邏輯、付款、上傳、CAPTCHA 等維持原生渲染。
$kindOf = static fn ( array $settings, array $attributes = [] ): array => field( 'input_radio', 'kind', $settings + $kind['settings'], $attributes + $kind['attributes'] );
$areaOf = static fn ( array $settings, array $attributes = [] ): array => field( 'select', 'area', $settings + $area['settings'], $attributes + $area['attributes'] );
foreach ( [ 'radio only' => [ $kind ], 'dropdown only' => [ $area ], 'text only' => [ $email ], 'a choice without a default' => [ $kindOf( [], [ 'value' => '' ] ) ],
    'empty dynamic default' => [ $kindOf( [ 'dynamic_default_value' => '' ] ) ] ] as $label => $fields ) {
    form( $fields );
    $stored = miss( $content )[1];
    expect_same( true, is_string( $stored ), 'A form with ' . $label );
    expect_same( true, is_string( hit( $content, $stored ) ), 'A hit on a form with ' . $label );
}
foreach ( [
    'a checkbox' => [ field( 'input_checkbox', 'terms' ) ],
    'a file' => [ field( 'input_file', 'resume' ) ],
    'another field' => [ field( 'custom_html', 'note' ) ],
    'a prefilled text field' => [ field( 'input_text', 'visitor', [], [ 'value' => 'customer' ] ) ],
    'a prefilled message' => [ field( 'textarea', 'message', [], [ 'value' => 'customer' ] ) ],
    'a dynamic default radio' => [ $kindOf( [ 'dynamic_default_value' => '{get.kind}' ] ) ],
    'a dynamic default dropdown' => [ $areaOf( [ 'dynamic_default_value' => '{cookie.area}' ] ) ],
    'a smart code as the default' => [ $kindOf( [], [ 'value' => '{user.meta.kind}' ] ) ],
    'a smart code in a radio label' => [ $kindOf( [ 'advanced_options' => choices( [ 'me' => '{user.display_name}' ] ) ] ) ],
    'a smart code in a radio value' => [ $kindOf( [ 'advanced_options' => choices( [ '{user.ID}' => '本人' ] ) ] ) ],
    'a smart code in an option group' => [ $areaOf( [ 'advanced_options' => [ [ 'label' => '本島', 'type' => 'optgroup', 'options' => choices( [ 'x' => '{user.city}' ] ) ] ] ] ) ],
    'a smart code in old options' => [ field( 'select', 'area', [], [] ) + [ 'options' => [ '{user.ID}' => '本人' ] ] ],
    'conditional logic' => [ $kindOf( [ 'conditional_logics' => [ 'status' => true ] ] ) ],
] as $label => $fields ) {
    form( [ $email, ...$fields ] );
    expect_same( null, miss( $content )[1], 'A form with ' . $label );
}
form( $usual, [ 'has_payment' => 1 ] );
expect_same( null, miss( $content )[1], 'A payment form' );
form( $usual );
foreach ( [ '<div class="cf-turnstile"></div>', '<div class="ff-el-recaptcha g-recaptcha" data-sitekey="public"></div>', '<input type="hidden" class="fluent-form-token-field" name="__fluent_protection_token_3">',
    '<input type="radio" name="kind" value="x"><script>custom();</script>', '<iframe src="https://example.test/"></iframe>' ] as $extra ) {
    Renderer::$extra = $extra;
    expect_same( null, miss( $content )[1], 'A form with ' . $extra );
    expect_same( null, hit( $content, $record ), 'A stored page whose form now has ' . $extra );
}
Renderer::$extra = '';

// 存下來之後情況改變：不用這份內容，交給 WordPress 渲染。
expect_same( true, is_string( hit( $content, $record ) ), 'The stored page is still usable' );
Renderer::$open = false;
expect_same( null, hit( $content, $record ), 'The form closed' );
Renderer::$open = true;
form( [ $email, $kindOf( [ 'advanced_options' => choices( [ 'car' => '汽車', 'boat' => '船舶' ] ) ] ) ] );
expect_same( null, hit( $content, $record ), 'The options changed' );
form( $usual, [ 'status' => 'unpublished' ] );
expect_same( null, hit( $content, $record ), 'The form was unpublished' );
form( $usual );
FormMeta::$rows[3][0]['value'] = '{"layout":{"labelPlacement":"left"}}';
expect_same( null, hit( $content, $record ), 'The form settings changed' );
FormMeta::$rows[3][0]['value'] = '{}';
expect_same( true, is_string( hit( $content, $record ) ), 'The form settings are back' );
expect_same( null, hit( str_replace( 'id="3"', 'id="4"', $content ), $record ), 'The page embeds another form' );
[ $format, $json ] = explode( "\n", $record, 2 );
$entry = json_decode( $json, true );
expect_same( [ 'hooks', 'id', 'tag' ], array_values( array_intersect( [ 'hooks', 'id', 'tag' ], array_keys( $entry[0] ) ) ), 'The record names the form and the hooks of its rendering' );
$alter = static function ( callable $change ) use ( $format, $entry ): string {
    $change( $entry );
    return $format . "\n" . json_encode( $entry );
};
expect_same( true, is_string( hit( $content, $alter( static function (): void {} ) ) ), 'An unchanged record' );
foreach ( [
    'no list of hooks' => static function ( array &$entry ): void { unset( $entry[0]['hooks'] ); },
    'an empty list of hooks' => static function ( array &$entry ): void { $entry[0]['hooks'] = []; },
    'another digest' => static function ( array &$entry ): void { $entry[1] = str_repeat( '0', 64 ); },
    'no place for the form' => static function ( array &$entry ): void { $entry[2] = str_replace( '<!--ys-cache-private-form-->', '', $entry[2] ); },
    'no place for the settings' => static function ( array &$entry ): void { $entry[2] = str_replace( '/*ys-cache-private-form-config*/', '', $entry[2] ); },
    'no text steps' => static function ( array &$entry ): void { unset( $entry[0]['finish'] ); },
    'an unknown text step' => static function ( array &$entry ): void { $entry[0]['finish'] = [ 'phpinfo' ]; },
] as $label => $change ) {
    expect_same( null, hit( $content, $alter( $change ) ), 'A record with ' . $label );
}
expect_same( null, hit( $content, "ys-public-form/2\n" . $json ), 'A record written by an earlier version' );

// 其他表單外掛維持原來的規則：整頁內容只有一張表單才存。
$GLOBALS['test_posts'][5] = new WP_Post( [ 'ID' => 5, 'post_type' => 'wpforms', 'post_content' => '{"fields":{"1":{"type":"text"}}}' ] );
$dedicated = "<!-- wp:shortcode -->\n[wpforms id=\"5\"]\n<!-- /wp:shortcode -->";
foreach ( [ 'a classic theme' => [], 'a block theme' => [ 'blocks' => true ] ] as $label => $theme ) {
    [ $native, $stored ] = miss( $dedicated, null, null, $theme );
    expect_same( true, is_string( $stored ) && str_contains( $native, 'decoding="async"' ), 'A dedicated WPForms page in ' . $label );
    $next = (string) hit( $dedicated, $stored );
    $same = static fn ( string $html ): string => preg_replace( '~(time_token\]" value="|"visitor":)\d+~', '$1N', $html );
    expect_same( $same( $native ), $same( $next ), 'A hit on a dedicated WPForms page in ' . $label );
    expect_same( false, $native === $next, 'The next visitor has a new WPForms token in ' . $label );
}
expect_same( null, miss( '<p>一般內容</p>' . $dedicated )[1], 'WPForms inside an ordinary page' );
expect_same( null, hit( '<p>新增的內容</p>' . $dedicated, $stored ), 'The WPForms page has other content now' );
expect_same( null, miss( $dedicated, $banner )[1], 'A WPForms page with text added by other code' );
expect_same( null, miss( $dedicated, static fn () => add_filter( 'the_content', 'prepend_attachment' ) )[1], 'A WPForms page with text added by WordPress' );
$silent = static fn () => add_filter( 'the_content', static fn ( string $html ): string => $html, 20 );
expect_same( null, miss( $dedicated, $silent )[1], 'Custom code in the content of a WPForms page' );
expect_same( true, is_string( miss( $content, $silent )[1] ), 'Custom code in the content of an ordinary page with Fluent Forms' );

// 內容檢查：啟用逐訪客表單的路徑上，含一張 Fluent Forms 的一般頁面交給渲染後的檢查決定。
expect_same( false, YSCacheIntegrations::formContentRequiresBypass( $content, true, true ), 'One embedded form on a listed path' );
expect_same( true, YSCacheIntegrations::formContentRequiresBypass( $content ), 'Other paths still bypass the local cache' );
expect_same( true, YSCacheIntegrations::formContentRequiresBypass( $content . '[wpforms id="5"]', true, true ), 'Two form plugins on a listed path' );

// 同一個程式不能定義兩個版本號：另外兩個版本各跑一次子程序。
foreach ( [ '7.0.1' => 0, '6.2.17' => 0, '7.0.2' => 0 ] as $version => $code ) {
    $output = [];
    exec( implode( ' ', array_map( 'escapeshellarg', [ PHP_BINARY, __FILE__, $argv[1], $version ] ) ) . ' 2>&1', $output, $result );
    expect_same( [ $code, 'Fluent Forms ' . $version . ' passed.' ], [ $result, end( $output ) ], 'Version ' . $version . ': ' . implode( "\n", $output ) );
}

$finished = true;
echo "Public form checks passed.\n";
