<?php
/**
 * 測試替身：由 tests/public-forms.php 使用。
 * - Fluent Forms 免費版渲染表單的部分：標記、欄位資料的格式、掛鉤名稱與先後照 6.2.17 和 7.0.1（兩版這部分相同）。
 * - WPForms Lite 只有一個文字欄位的表單，用來確認其他外掛的規則沒有跟著改變。
 * nonce 與元素 id 每次渲染都不同。
 */

namespace FluentForm\App\Models {
    final class Form {
        /** 表單 id => 資料列，form_fields 是 JSON。 */
        public static array $rows = [];
        public string $status = 'published';
        public int $has_payment = 0;
        public ?string $type = 'form';
        public string $title = '';
        public string $form_fields = '';
        public string $updated_at = '2026-12-01 00:00:00';

        public static function find( int $id ): ?self {
            if ( ! isset( self::$rows[ $id ] ) ) {
                return null;
            }
            $form = new self();
            foreach ( self::$rows[ $id ] as $name => $value ) {
                $form->$name = $value;
            }
            return $form;
        }

        public function toArray(): array {
            return get_object_vars( $this );
        }
    }

    final class FormMeta {
        public static array $rows = [];
        private array $result = [];

        public static function where( string $column, int $id ): self {
            $query = new self();
            $query->result = self::$rows[ $id ] ?? [];
            return $query;
        }

        public function orderBy( string $column ): self { return $this; }
        public function get(): self { return $this; }
        public function toArray(): array { return $this->result; }
    }
}

namespace FluentForm\Fixture {
    use FluentForm\App\Models\Form;

    define( 'FLUENTFORM_DIR_PATH', __DIR__ . '/' );

    final class Renderer {
        public static int $instance = 0;
        public static int $rendered = 0;
        /** 渲染後要附加在表單裡的標記（CAPTCHA、權杖等）。 */
        public static string $extra = '';
        public static bool $open = true;

        /** 外掛載入時登記的掛鉤：全部在外掛自己的資料夾裡。 */
        public static function boot(): void {
            self::$instance = 0;
            add_shortcode( 'fluentform', static function ( $atts ): string {
                $atts = shortcode_atts( apply_filters( 'fluentform/shortcode_defaults', [ 'id' => null, 'title' => null, 'css_classes' => '', 'type' => 'classic', 'theme' => '' ], $atts ), $atts );
                return self::render( (int) $atts['id'] );
            } );
            foreach ( [ 'input_text', 'input_email', 'input_name', 'textarea', 'input_radio', 'select', 'input_file', 'input_checkbox', 'custom_html' ] as $element ) {
                add_action( 'fluentform/render_item_' . $element, [ self::class, 'field' ], 10, 2 );
            }
            add_action( 'fluentform/render_item_submit_button', static function (): void {
                echo '<div class="ff-el-group ff-text-left ff_submit_btn_wrapper"><button type="submit" class="ff-btn ff-btn-submit">送出</button></div>';
            } );
            add_filter( 'fluentform/is_form_renderable', static fn ( array $state ): array => self::$open ? $state : [ 'status' => false, 'message' => '報名已截止' ] );
        }

        /** 送出後才會觸發：自訂程式掛在這裡不影響渲染。 */
        public static function submit( int $id ): void {
            do_action( 'fluentform/submission_inserted', 1, [], Form::find( $id ) );
        }

        private static function nonce( string $action ): string {
            apply_filters( 'nonce_life', DAY_IN_SECONDS, $action );
            return substr( hash( 'sha256', $action . '|' . self::$rendered ), 0, 10 );
        }

        private static function render( int $id ): string {
            $form = Form::find( $id );
            if ( ! $form || $form->status !== 'published' ) {
                return '';
            }
            ++self::$rendered;
            $fields = json_decode( $form->form_fields, true );
            apply_filters( 'fluentform/rendering_form', $form );
            $state = apply_filters( 'fluentform/is_form_renderable', [ 'status' => true, 'message' => '' ], $form );
            if ( ! $state['status'] ) {
                return "<div id='ff_form_" . $id . "' class='ff_form_not_render'>" . $state['message'] . '</div>';
            }
            $instance = 'ff_form_instance_' . $id . '_' . ++self::$instance;
            ob_start();
            echo "<div class='fluentform ff-default fluentform_wrapper_" . $id . " ffs_default_wrap'>";
            do_action( 'fluentform/before_form_render', $form );
            echo '<form data-form_id="' . $id . '" id="fluentform_' . $id . '" class="' . apply_filters( 'fluentform/form_class', 'frm-fluent-form fluent_form_' . $id . ' ff-form-loading', $form )
                . '" data-form_instance="' . $instance . '" method="POST" ><fieldset><legend class="ff_screen_reader_title">' . $form->title . '</legend>';
            do_action( 'fluentform/form_element_start', $form );
            echo "<input type='hidden' name='__fluent_form_embded_post_id' value='" . get_the_ID() . "' />"
                . '<input type="hidden" id="_fluentform_' . $id . '_fluentformnonce" name="_fluentform_' . $id . '_fluentformnonce" value="' . self::nonce( 'submit' ) . '" />'
                . '<input type="hidden" name="_wp_http_referer" value="/contact/" />';
            foreach ( $fields['fields'] as $item ) {
                do_action( 'fluentform/render_item_' . $item['element'], $item, $form );
            }
            do_action( 'fluentform/render_item_submit_button', [], $form );
            echo self::$extra . '</fieldset></form><div id="fluentform_' . $id . '_errors" class="ff-errors-in-stack"></div></div>';
            do_action( 'fluentform/after_form_render', $form );
            apply_filters( 'fluentform/load_default_public', true, $form, get_the_ID() );
            $conditions = array_filter( array_column( array_column( $fields['fields'], 'settings' ), 'conditional_logics' ) );
            $vars = [ 'id' => (string) $id, 'settings' => [], 'form_instance' => $instance, 'rules' => [] ] + ( $conditions ? [ 'conditionals' => $conditions ] : [] );
            echo "            <script type=\"text/javascript\">\n                window.fluent_form_" . $instance . ' = '
                . json_encode( apply_filters( 'fluentform/form_vars_for_JS', $vars, $form ) ) . ";\n                            </script>\n";
            $global = apply_filters( 'fluentform/global_form_vars', [ 'ajaxUrl' => 'https://example.test/wp-admin/admin-ajax.php', 'nonce' => self::nonce( 'global' ), 'form_id' => (string) $id ] );
            wp_localize_script( 'fluent-form-submission', 'fluentFormVars', $global );
            add_action( 'wp_footer', [ self::class, 'footer' ] );
            return (string) ob_get_clean();
        }

        public static function footer(): void {
            echo '<script>window.addEventListener("elementor/popup/show", function () {});</script>';
        }

        public static function field( array $item, Form $form ): void {
            $item = apply_filters( 'fluentform/rendering_field_data_' . $item['element'], $item, $form );
            $name = $item['attributes']['name'];
            $label = '<div class="ff-el-input--label"><label>' . ( $item['settings']['label'] ?? $name ) . '</label></div>';
            $default = (string) ( $item['attributes']['value'] ?? '' );
            $options = $item['settings']['advanced_options'] ?? [];
            if ( $item['element'] === 'input_radio' ) {
                $html = '';
                foreach ( $options as $option ) {
                    $id = $name . '_' . md5( uniqid( (string) mt_rand(), true ) );
                    $html .= "<div class='ff-el-form-check'><label class='ff-el-form-check-label' for='" . $id . "'><input  type=\"radio\" name=\"" . $name . '" class="ff-el-form-check-input ff-el-form-check-radio" value="'
                        . $option['value'] . '" ' . ( $option['value'] === $default ? 'checked="1" ' : '' ) . " id='" . $id . "'> <span>" . $option['label'] . '</span></label></div>';
                }
            } elseif ( $item['element'] === 'select' ) {
                $html = '<select name="' . $name . '" id="ff_' . $form->title . '_' . $name . '" class="ff-el-form-control"><option value="">- 請選擇 -</option>';
                foreach ( $options as $option ) {
                    foreach ( isset( $option['options'] ) ? $option['options'] : [ $option ] as $choice ) {
                        $html .= '<option value="' . $choice['value'] . '"  ' . ( $choice['value'] === $default ? 'selected' : '' ) . '>' . $choice['label'] . '</option>';
                    }
                }
                $html .= '</select>';
            } elseif ( $item['element'] === 'textarea' ) {
                $html = '<textarea name="' . $name . '" class="ff-el-form-control">' . $default . '</textarea>';
            } else {
                $type = [ 'input_email' => 'email', 'input_file' => 'file', 'input_checkbox' => 'checkbox' ][ $item['element'] ] ?? 'text';
                $html = '<input type="' . $type . '" name="' . $name . '"' . ( $default === '' ? '' : ' value="' . $default . '"' ) . ' class="ff-el-form-control">';
            }
            echo apply_filters( 'fluentform/rendering_field_html_' . $item['element'], "<div class='ff-el-group'>" . $label . "<div class='ff-el-input--content'>" . $html . '</div></div>', $item, $form );
        }
    }
}

namespace {
    define( 'WPFORMS_PLUGIN_DIR', __DIR__ . '/' );
    define( 'WPFORMS_VERSION', '2.0.5.1' );

    final class TestWpForms {
        public object $frontend;

        public function __construct() {
            $this->frontend = new class() {
                public function get_strings(): array { return [ 'ajaxurl' => 'https://example.test/wp-admin/admin-ajax.php', 'visitor' => FluentForm\Fixture\Renderer::$rendered ]; }
            };
        }

        public function is_pro(): bool { return false; }

        public static function shortcode( $atts ): string {
            return '<div class="wpforms-container"><form class="wpforms-validate wpforms-form" data-formid="' . (int) $atts['id'] . '" method="post"><input type="text" name="wpforms[fields][1]">'
                . '<input type="hidden" name="wpforms[id]" value="' . (int) $atts['id'] . '"><input type="hidden" name="wpforms[time_token]" value="' . ++FluentForm\Fixture\Renderer::$rendered . '">'
                . '<button type="submit">Send - 送出</button><img src="https://example.test/submit-spin.svg" class="wpforms-submit-spinner" style="display: none;" width="26" height="26" alt="Loading"></form></div>';
        }
    }

    function wpforms(): TestWpForms {
        return new TestWpForms();
    }
}
