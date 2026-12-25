<?php
// 其他外掛改了印在頁面上的設定或資料，沒有經過文章、分類或 WordPress 內建的設定：排序外掛、程式碼片段、追蹤碼、驗證碼、浮動聯絡按鈕、
// JetEngine 的選項頁與自訂內容類型、轉址規則。這裡確認：
// - 有掛鉤的從掛鉤知道；選項、資料表與 PixelYourSite 的設定只算後台人員的變更，前台寫入的紀錄、計數與測試結果不算。
// - 沒有掛鉤的從寫入自己資料表的 SQL 知道；訪客瀏覽頁面時完全不檢查 SQL。
// - 轉址規則只清來源網址，樣式規則才清全站。
// 沒有自己頁面的文章類型見 tests/embedded-types.php。

namespace {
    use YangSheep\Cache\YSCacheInvalidation;

    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    define( 'ABSPATH', __DIR__ );
    set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
        throw new ErrorException( $message, 0, $severity, $file, $line );
    } );

    final class WP_Post {
        public int $post_parent = 0;
        public int $post_author = 1;
        public string $post_name = 'snippet';
        public string $post_title = 'Snippet';
        public string $post_date = '2026-01-01 00:00:00';

        public function __construct( public int $ID, public string $post_type, public string $post_status = 'publish' ) {}
    }

    /** Redirection 外掛的一條規則。 */
    final class Red_Item {
        public function __construct( private string $url, private bool $regex = false, private bool $enabled = true ) {}

        public function get_url(): string {
            return $this->url;
        }

        public function is_regex(): bool {
            return $this->regex;
        }

        public function is_enabled(): bool {
            return $this->enabled;
        }

        /** @return self|false */
        public static function get_by_id( int $id ) {
            return $GLOBALS['redirects'][ $id ] ?? false;
        }
    }

    /** 資料庫：只有 Rank Math 的規則（$GLOBALS['rank_math_rows']），只認得讀出剛生效的規則的那一句。 */
    final class Rules_Database {
        public string $prefix = 'wp7_';
        /** 上一條 SQL 真正改變了幾列。WordPress 先套 query 篩選器，才把它歸零並執行。 */
        public int $rows_affected = 0;
        /** 上一條執行的 SQL；WordPress 套過 query 篩選器後先清空，要執行時才填。 */
        public ?string $last_query = null;

        public function prepare( string $query, ...$values ): string {
            return vsprintf( str_replace( '%s', "'%s'", $query ), $values );
        }

        public function get_col( string $query ): array {
            $GLOBALS['rules_read'] = ( $GLOBALS['rules_read'] ?? 0 ) + 1;
            if ( preg_match( "/\\ASELECT sources FROM `wp7_rank_math_redirections` WHERE status = 'active' AND updated >= '([^']+)' LIMIT (\\d+)\\z/", $query, $match ) !== 1 ) {
                throw new RuntimeException( 'Unexpected query: ' . $query );
            }
            $found = array_filter( $GLOBALS['rank_math_rows'] ?? [], static fn ( array $rule ): bool => $rule[1] === 'active' && $rule[2] >= $match[1] );
            return array_slice( array_column( $found, 0 ), 0, (int) $match[2] );
        }
    }

    function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): void {
        $GLOBALS['hooks'][ $hook ][ $priority ][] = [ $callback, $accepted ];
    }

    function add_action( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): void {
        add_filter( $hook, $callback, $priority, $accepted );
    }

    /** 沒有接收者時丟出例外：測試的掛鉤名稱或參數個數寫錯時不會悄悄通過。 */
    function fire( string $hook, ...$arguments ): void {
        $priorities = $GLOBALS['hooks'][ $hook ] ?? throw new RuntimeException( 'Nothing listens to ' . $hook );
        ksort( $priorities );
        foreach ( $priorities as $callbacks ) {
            foreach ( $callbacks as [ $callback, $accepted ] ) {
                $callback( ...array_slice( $arguments, 0, $accepted ) );
            }
        }
    }

    function apply_filters( string $hook, $value, ...$arguments ) {
        $priorities = $GLOBALS['hooks'][ $hook ] ?? [];
        ksort( $priorities );
        foreach ( $priorities as $callbacks ) {
            foreach ( $callbacks as [ $callback, $accepted ] ) {
                $value = $callback( ...array_slice( [ $value, ...$arguments ], 0, $accepted ) );
            }
        }
        return $value;
    }

    function did_action( string $hook ): int {
        return $hook === 'init' && $GLOBALS['initialized'] ? 1 : 0;
    }

    function current_user_can( string $capability ): bool {
        if ( ! $GLOBALS['initialized'] ) {
            throw new RuntimeException( 'The user is determined before init' );
        }
        return in_array( $capability, $GLOBALS['capabilities'], true );
    }

    /** nonce 的值是「nonce-動作名稱」。與 WordPress 相同，先轉成字串（陣列會有警告）。 */
    function wp_verify_nonce( $nonce, $action ) {
        return (string) $nonce === 'nonce-' . $action ? 1 : false;
    }

    function is_admin(): bool {
        return $GLOBALS['admin'];
    }

    function doing_action( string $hook ): bool {
        return false;
    }

    function doing_filter( string $hook ): bool {
        return false;
    }

    function get_post( int $id ): ?WP_Post {
        return $GLOBALS['posts'][ $id ] ?? null;
    }

    function get_post_type_object( string $type ): ?object {
        return null;
    }

    function is_post_type_viewable( $type ): bool {
        return false;
    }

    function is_post_status_viewable( string $status ): bool {
        return $status === 'publish';
    }

    function home_url( string $path = '/' ): string {
        return $GLOBALS['home'] . $path;
    }

    function wp_parse_url( string $url, int $component = -1 ) {
        return parse_url( $url, $component );
    }

    function wp_doing_cron(): bool {
        return $GLOBALS['cron'];
    }

    function user_trailingslashit( string $path ): string {
        return rtrim( $path, '/' ) . ( $GLOBALS['slashes'] ? '/' : '' );
    }

    function wp_unslash( $value ) {
        return is_string( $value ) ? stripslashes( $value ) : $value;
    }

    function get_option( string $name, $default = false ) {
        return $default;
    }

    function maybe_unserialize( $data ) {
        return is_string( $data ) && preg_match( '/\\A[asbiO]:/', $data ) === 1 ? unserialize( $data ) : $data;
    }

    /** 網站的時間是臺北時間。 */
    function wp_date( string $format, int $time ): string {
        return gmdate( $format, $time + 28800 );
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . "\nexpected: " . json_encode( $expected, JSON_UNESCAPED_SLASHES ) . "\nactual:   " . json_encode( $actual, JSON_UNESCAPED_SLASHES ) );
        }
    }

    require dirname( __DIR__ ) . '/src/YSCacheClears.php';
    require dirname( __DIR__ ) . '/src/YSCacheInvalidation.php';
    require dirname( __DIR__ ) . '/src/YSCacheTags.php';

    /**
     * 一次請求。$who：editor 是後台人員在後台送出表單，visitor 是訪客送出表單（例如加入購物車），browsing 是後台人員瀏覽前台，
     * cli 是命令列（沒有使用者，也沒有請求方法），cron 是主機以 GET 呼叫的 wp-cron.php（WordPress 自己呼叫時是 POST），cli cron 是
     * 主機排程執行的 wp cron event run。
     * 回傳 [ 全站清除幾次, 逐頁清除的網址 ]。
     */
    function changed( callable $changes, string $who = 'editor' ): array {
        $GLOBALS['hooks'] = $_GET = $_POST = $_REQUEST = [];
        $GLOBALS['wp'] = (object) [ 'query_vars' => [] ];
        $GLOBALS['posts'] = [ 5 => new WP_Post( 5, 'pys_event' ), 6 => new WP_Post( 6, 'pys_event', 'draft' ) ];
        $GLOBALS['wpdb'] = new Rules_Database();
        $GLOBALS['rules_read'] = 0;
        $_SERVER['REQUEST_TIME'] = 1798135200; // 臺北時間 2026-12-25 02:00:00。
        $GLOBALS['initialized'] = false;
        $GLOBALS['slashes'] ??= true;
        $GLOBALS['home'] ??= 'https://site.test';
        $GLOBALS['admin'] = $who === 'editor';
        $GLOBALS['cron'] = in_array( $who, [ 'cron', 'cli cron' ], true );
        $GLOBALS['capabilities'] = in_array( $who, [ 'editor', 'browsing' ], true ) ? [ 'edit_posts', 'manage_options', 'manage_pys' ] : [];
        $_SERVER['REQUEST_METHOD'] = in_array( $who, [ 'browsing', 'cron' ], true ) ? 'GET' : 'POST';
        if ( in_array( $who, [ 'cli', 'cli cron' ], true ) ) {
            unset( $_SERVER['REQUEST_METHOD'] );
        }
        $result = [ 0, [] ];
        ( new YSCacheInvalidation( static function ( string $reason = '' ) use ( &$result ): void {
            ++$result[0];
            $GLOBALS['purge_reason'] = $reason;
        }, static function ( array $urls ) use ( &$result ): bool {
            array_push( $result[1], ...$urls );
            return true;
        } ) )->register();
        $GLOBALS['initialized'] = true;
        $changes();
        fire( 'shutdown' );
        return $result;
    }

    $site = [ 1, [] ];
    $nothing = [ 0, [] ];

    // 一、外掛自己的掛鉤：拖曳排序文章與分類、程式碼片段、停用留言的設定、表格。
    foreach ( [
        'PTO/order_update_complete', 'tto/update-order',
        'code_snippets/create_snippet', 'code_snippets/update_snippet', 'code_snippets/activate_snippet', 'code_snippets/activate_snippets',
        'code_snippets/deactivate_snippet', 'code_snippets/trash_snippet', 'code_snippets/delete_snippet',
        'fluent_snippets/snippet_created', 'fluent_snippets/snippet_updated', 'fluent_snippets/snippet_deleted',
        'disable_comments_purge_caches', 'wptb_after_table_save',
    ] as $hook ) {
        expect_same( $site, changed( static fn () => fire( $hook, 3, false ) ), 'Hook: ' . $hook );
    }

    // 二、WPCode 的片段與 PixelYourSite 的事件是印在每一頁的文章類型：啟用的才算。事件的內容與開關只寫欄位。
    foreach ( [ 'wpcode', 'pys_event' ] as $type ) {
        $active = new WP_Post( 9, $type );
        $inactive = new WP_Post( 9, $type, 'draft' );
        foreach ( [
            'saved' => [ $site, static fn () => fire( 'wp_after_insert_post', 9, $active, true, $active ) ],
            'activated' => [ $site, static fn () => fire( 'wp_after_insert_post', 9, $active, true, $inactive ) ],
            'deactivated' => [ $site, static fn () => fire( 'wp_after_insert_post', 9, $inactive, true, $active ) ],
            'deleted' => [ $site, static fn () => fire( 'before_delete_post', 9, $active ) ],
            'saved while inactive' => [ $nothing, static fn () => fire( 'wp_after_insert_post', 9, $inactive, true, $inactive ) ],
        ] as $what => [ $expected, $change ] ) {
            expect_same( $expected, changed( $change ), $type . ' ' . $what );
        }
    }
    foreach ( [ '_pys_event_data', '_pys_event_state', '_pys_event_triggers', '_pys_event_conditions' ] as $key ) {
        expect_same( $site, changed( static fn () => fire( 'updated_post_meta', 1, 5, $key, 'x' ) ), 'A PixelYourSite event: ' . $key );
        expect_same( $nothing, changed( static fn () => fire( 'updated_post_meta', 1, 6, $key, 'x' ) ), 'A PixelYourSite draft: ' . $key );
    }

    // 三、選項：Google 代碼管理工具、WPCode 的頁首與頁尾、CAPTCHA 4WP、Chaty、Simple Cloudflare Turnstile。
    foreach ( [
        'gtm4wp-options', 'ihaf_insert_header', 'ihaf_insert_footer', 'ihaf_insert_body', 'c4wp_admin_options',
        'cht_active', 'cht_social_phone', 'cht_numb_slug_2', 'chaty_updated_on', 'chaty_updated_on_2', 'chaty_trigger_time', 'chaty_default_state',
        'cfturnstile_key', 'cfturnstile_woo_checkout', 'cfturnstile_theme', 'cfturnstile_tested',
    ] as $option ) {
        foreach ( [ 'added_option' => [ $option, 'a' ], 'updated_option' => [ $option, 'a', 'b' ], 'deleted_option' => [ $option ] ] as $hook => $arguments ) {
            expect_same( $site, changed( static fn () => fire( $hook, ...$arguments ) ), $hook . ' ' . $option );
            expect_same( $nothing, changed( static fn () => fire( $hook, ...$arguments ), 'visitor' ), 'A visitor causes ' . $hook . ' ' . $option );
            expect_same( $nothing, changed( static fn () => fire( $hook, ...$arguments ), 'browsing' ), 'Viewing a page causes ' . $hook . ' ' . $option );
        }
        expect_same( $nothing, changed( static fn () => fire( 'updated_option', $option, '1', 1 ) ), 'Saved without a change: ' . $option );
    }
    // 這些外掛自己寫下的紀錄、統計、提示與測試，以及名稱相似的選項。
    foreach ( [
        'cfturnstile_log', 'cfturnstile_analytics', 'cfturnstile_invalid_secret_notice', 'cfturnstile_soft_tested', 'cfturnstile_do_activation_redirect',
        'cfturnstile_uninstall_remove', 'chaty_views', 'chaty_intro_popup', 'chaty_contact_us_setting', 'chaty_show_review_box_after', 'chaty_hide_review_box',
        'chaty_show_upgrade_box_after', 'chaty_hide_upgrade_box', 'chaty_show_signup_modal', 'chaty_update_message', 'chaty_next_signup_date', 'chaty_db_version',
        'cht_created_on', 'cht_redirect', 'cht_is_chatway_added', 'gtm4wp-options-stats', 'my_cht_active', 'ihaf_activated',
    ] as $option ) {
        expect_same( $nothing, changed( static fn () => fire( 'updated_option', $option, 'a', 'b' ) ), 'Not shown on pages: ' . $option );
    }

    // 佈景與頁面產生器的全站設定：顏色、字體、樣式、頁首、版面條件與自訂程式碼印在每一頁，有些改變時還刪掉或換掉頁面引用的 CSS 與字體檔。
    foreach ( [
        'gspb_global_settings', 'greenshift_theme_options', 'gspb_block_js',
        'blocksy_active_extensions', 'blocksy_dynamic_sidebars_storage', 'blocksy_preload_fonts_settings', 'blocksy_ext_adobe_typekit_settings',
        'blocksy_ext_mailchimp_credentials', 'blocksy_ext_product_reviews_settings', 'blocksy_ext_local_google_fonts_settings',
        'stackable_global_colors', 'stackable_global_typography', 'stackable_global_typography_apply_to', 'stackable_global_force_typography',
        'stackable_global_spacing_and_borders', 'stackable_global_buttons_and_icons', 'stackable_global_color_schemes', 'stackable_global_base_color_scheme',
        'stackable_global_background_mode_color_scheme', 'stackable_global_container_mode_color_scheme', 'stackable_global_block_styles',
        'stackable_global_custom_preset_controls', 'stackable_is_apply_body_to_html', 'stackable_use_v3_16_0_color_scheme_inheritance',
        'stackable_disable_block_style_inheritance', 'stackable_dynamic_breakpoints', 'stackable_block_default_width', 'stackable_block_wide_width',
        'stackable_optimize_inline_css', 'stackable_optimize_script_load', 'stackable_google_maps_api_key', 'stackable_v2_frontend_compatibility',
        'stackable_v2_editor_compatibility', 'stackable_v2_editor_compatibility_usage',
        'xts-woodmart-options', 'xts-options-presets', 'xts-theme_settings_default-file-data', 'xts-theme_settings_1766-file-data', 'xts-header_528910-file-data',
        'xts-default_header-file-data', 'xts-local-google-fonts-css-data', 'whb_header_528910', 'whb_default_header', 'whb_main_header', 'whb_saved_headers',
        'wd_layouts_conditions',
        'bricks_global_settings', 'bricks_theme_styles', 'bricks_global_classes', 'bricks_global_variables', 'bricks_color_palette', 'bricks_global_elements',
        'bricks_components', 'bricks_global_queries', 'bricks_global_pseudo_classes', 'bricks_breakpoints', 'bricks_element_manager',
        'bricks_font_face_rules', 'bricks_adobe_fonts', 'bricks_sidebars',
        // Avada：其他語言各存一份設定（第一次有人瀏覽那個語言時，由訪客的請求從主要語言複製），以及不經過它自己的「重設快取」的設定。
        'fusion_options_de', 'fusion_options_zh-hant', 'fusion_options_pt_br', 'fusion_builder_settings', 'sbg_sidebars',
        'avada_adobe_fonts_refresh_time', 'avada_permalinks',
    ] as $option ) {
        foreach ( [ 'added_option' => [ $option, [ 1 ] ], 'updated_option' => [ $option, [ 1 ], [ 2 ] ], 'deleted_option' => [ $option ] ] as $hook => $arguments ) {
            expect_same( $site, changed( static fn () => fire( $hook, ...$arguments ) ), $hook . ' ' . $option );
        }
        // Bricks 每 20 天以 WP-Cron 換 Instagram 的權杖，也寫在它的全站設定裡；佈景更新後的第一個訪客會補寫缺少的設定。
        foreach ( [ 'visitor', 'browsing', 'cron' ] as $who ) {
            expect_same( $nothing, changed( static fn () => fire( 'updated_option', $option, [ 1 ], [ 2 ] ), $who ), $who . ' writes ' . $option );
        }
    }
    // 它們自己記的進度、授權、提示與產生出來的 CSS：訪客瀏覽、排程或打開後台時就會寫，或只有編輯器用得到。
    foreach ( [
        'gspb_edd_licenses', 'gspb_css_save', 'gspb_stylebook_id', 'greenshift_global_classes', '_transient_gspb_request_count_gsbp-99',
        'blocksy_db_versions', 'blocksy_taxonomy_lookup_regeneration_state', 'blocksy_custom_palettes', 'blocksy_ext_demos_current_demo',
        'blocksy_ext_white_label_settings', 'blocksy_active_extensions_old', 'blocksy_companion_activation_redirect',
        'stackable_global_color_scheme_generated_css', 'stackable_global_colors_native_compatibility', 'stackable_global_hide_theme_colors',
        'stackable_v2_frontend_detector_counter', 'stackable_block_styles', 'stackable_current_version_installed', 'stackable_notifications_dismissed',
        'xts-theme_settings_default-css-data', 'xts-theme_settings_default-status', 'xts-theme_settings_default-credentials', 'xts-header_528910-css-data',
        'xts-admin-custom-file-data', 'xts_backups_auto', 'wd_page_css_files_cache_version', 'wd_wishlist_cache_version', 'woodmart-update-time',
        'bricks_indexer_running', 'bricks_license_key', 'bricks_global_classes_trash', 'bricks_global_classes_timestamp', 'bricks_global_classes_locked',
        'fusion_options_500_backup', 'fusion_options_added', 'avada_version', 'fusion_builder_version',
        'bricks_css_files_last_generated', 'bricks_css_files_last_generated_timestamp', 'bricks_panel_width', 'bricks_font_favorites',
    ] as $option ) {
        expect_same( $nothing, changed( static fn () => fire( 'updated_option', $option, [ 1 ], [ 2 ] ) ), 'Not a setting of the pages: ' . $option );
    }
    // 其他外掛以自己的方式存檔（AJAX、REST API、自己的表單）的設定，不經過 options.php：小工具的開關、按鈕與價格的樣式、橫幅、追蹤碼、內容類型。
    foreach ( [
        'jet-elements-settings', 'jet_elements_cache_generation', 'jet-tabs-settings', 'jet-blog-settings', 'jet-blocks-settings', 'jet-woo-builder-settings',
        'jet_woo_builder', 'jet-woo-product-gallery-settings', 'jet_theme_core_settings', 'jet_page_template_conditions', 'jet_site_conditions',
        'jet_engine_modules', 'jet-engine-maps-settings', 'jet-engine-performance-tweaks', 'jet_engine_glossaries_orders', 'profile-builder',
        'aep_modules', 'ae_pro_gmap_api', 'ae_pro_generic_theme', 'ecs_active_modules', 'ecs_style_templates_v1',
        'element_pack_active_modules', 'element_pack_third_party_widget', 'element_pack_elementor_extend', 'element_pack_other_settings',
        'element_pack_api_settings', 'ep_custom_css', 'ep_custom_js', 'ep_custom_css_2', 'ep_custom_js_2', 'ep_excluded_pages',
        'pa_save_settings', 'pa_saved_features', 'pa_maps_save_settings', 'pa_site_custom_cursor', 'elementor_use_mini_cart_template',
        'xoo-el-gl-options', 'xoo-el-sy-options', 'xoo-el-av-options', 'xoo-easy-login-woocommerce-fields-options', 'xoo_aff_easy_login_woocommerce_fields',
        'woo-discount-config-v2', 'awdr_advanced_option_config_v2', 'awdr_compatibility', 'advanced_woo_discount_rules_load_version',
        'tpt_custom_table_columns', 'tiered_pricing_table/features/tier-labels/labels', 'tier_pricing_table_quote_global_settings', 'tier_pricing_table_quote_forms', '_tpt_role_tax_settings',
        'woo_variation_swatches', 'wlr_settings',
        'googlesitekit_active_modules', 'googlesitekit_consent_mode', 'googlesitekit_conversion_tracking', 'googlesitekit_analytics-4_settings',
        'googlesitekit_tagmanager_settings', 'googlesitekit_adsense_settings', 'googlesitekit_ads_settings', 'googlesitekit_sign-in-with-google_settings',
        'googlesitekit_reader-revenue-manager_settings', 'rank_math_google_analytic_options', 'wp-piwik-tracking_code', 'wp-piwik-noscript_code',
        'nsc_bar_bannersettings_json', 'nsc_bar_activate_banner', 'nsc_bar_shortcode_link_show_banner_text', 'nsc_bar_cookie_name_nb',
        'age_gate_restrictions', 'age_gate_messages', 'age_gate_advanced', 'age_gate_content', 'age_gate_appearance',
        'cptui_post_types', 'cptui_taxonomies', 'cpto_options', 'wpa_field_name', 'wpa_disable_jquery', 'rsssl_options', 'wp-smush-lazy_load', 'wp-smush-settings',
        'bsf_rt_general_settings', 'bsf_rt_read_time_settings', 'bsf_rt_progress_bar_settings', '_dflip_settings',
    ] as $option ) {
        foreach ( [ 'added_option' => [ $option, [ 1 ] ], 'updated_option' => [ $option, [ 1 ], [ 2 ] ], 'deleted_option' => [ $option ] ] as $hook => $arguments ) {
            expect_same( $site, changed( static fn () => fire( $hook, ...$arguments ) ), $hook . ' ' . $option );
        }
        foreach ( [ 'visitor', 'browsing', 'cron' ] as $who ) {
            expect_same( $nothing, changed( static fn () => fire( 'updated_option', $option, [ 1 ], [ 2 ] ), $who ), $who . ' writes ' . $option );
        }
    }
    // 同一批外掛自己記的進度、統計、提示與授權，以及只在後台、結帳或排程用到的。
    foreach ( [
        'jet-engine-misc-settings', 'jet_elements_download_button_hashes', 'jet_elements_unique_id', 'jet_woo_builder_wc_fields_7', 'ecs_drb_binding_index',
        'element_pack_license_key', 'element_pack_activation_source', 'pa_mc_layout', 'xoo-el-settings-init', 'xoo_tracking_consent_easy-login-woocommerce',
        'wdr_on_sale_list', 'tpt_plugin_activation_timestamp', 'woo_variation_swatches_do_activate_redirect', 'wlr_new_rewards_section_enabled',
        'googlesitekit_credentials', 'googlesitekit_has_connected_admins', 'googlesitekit_analytics-4_audience_settings', 'googlesitekit_search-console_settings',
        'wp-piwik-last_tracking_code_update', 'nsc_bar_first_activation', 'nsc_bar_intern_notice_review_later', 'age_gate_version', 'age_gate_access', 'wpa_stats',
        // WP Table Manager 把上次同步的時間存在設定裡：開著後台時，每隔同步的間隔就換一次。
        '_wptm_global_config', 'wp-smush-image_sizes', 'spio_settings', 'old_wlr_settings', '_transient_cptui_post_types', 'bsf_rt_saved_msg', 'dflip_showratingdiv', 'wptm_tables_convert', 'ae_pro_template_debug',
    ] as $option ) {
        expect_same( $nothing, changed( static fn () => fire( 'updated_option', $option, [ 1 ], [ 2 ] ) ), 'Not a setting of the pages: ' . $option );
    }
    // Premium Addons 儲存小工具清單時，不管有沒有改變，都刪掉合併的 CSS 與 JS；值沒變時沒有 updated_option。
    $addons = static fn () => expect_same( [ 'premium-banner' => true ], apply_filters( 'pre_update_option_pa_save_settings', [ 'premium-banner' => true ], [ 'premium-banner' => true ], 'pa_save_settings' ), 'The value is not changed' );
    expect_same( $site, changed( $addons ), 'Premium Addons deletes the files it combined' );
    foreach ( [ 'visitor', 'browsing', 'cron' ] as $who ) {
        expect_same( $nothing, changed( $addons, $who ), 'Premium Addons: ' . $who );
    }
    // Blocksy 重做自己的 CSS：啟用擴充、換字體、主選單的彈出設定、重設外觀。佈景更新後，前台的每個請求都重做一次，直到有人進後台。
    $rebuild = static fn () => fire( 'blocksy:dynamic-css:refresh-caches' );
    expect_same( $site, changed( $rebuild ), 'Blocksy rebuilds its CSS' );
    foreach ( [ 'visitor', 'browsing', 'cron' ] as $who ) {
        expect_same( $nothing, changed( $rebuild, $who ), 'Blocksy rebuilds its CSS: ' . $who );
    }
    // Blocksy 內容區塊清單上的開關與選單項目的彈出設定只寫欄位，不儲存文章。訪客瀏覽時 Blocksy 也會補寫同一個欄位：不清除。
    $options = static fn ( string $type, string $status = 'publish' ): callable => static function () use ( $type, $status ): void {
        $GLOBALS['posts'][7] = new WP_Post( 7, $type, $status );
        fire( 'updated_post_meta', 1, 7, 'blocksy_post_meta_options', [ 'is_hook_enabled' => 'no' ] );
    };
    foreach ( [ 'ct_content_block', 'ct_product_tab', 'ct_size_guide', 'nav_menu_item' ] as $type ) {
        expect_same( $site, changed( $options( $type ) ), 'Blocksy settings of ' . $type );
        expect_same( $nothing, changed( $options( $type, 'draft' ) ), 'Blocksy settings of a draft: ' . $type );
        foreach ( [ 'visitor', 'browsing', 'cron' ] as $who ) {
            expect_same( $nothing, changed( $options( $type ), $who ), 'Blocksy settings of ' . $type . ': ' . $who );
        }
    }
    // Bricks 重建 CSS 檔：先全部刪掉，再一個一個產生（後台的按鈕每個檔案一個請求，其餘在 WP-Cron 裡一次做完）。途中產生的頁面沒有還沒做好的樣式。
    foreach ( [ 'wp_ajax_bricks_regenerate_css_file', 'wp_ajax_bricks_regenerate_bricks_css_files' ] as $hook ) {
        expect_same( $site, changed( static fn () => fire( $hook ) ), $hook );
        expect_same( $nothing, changed( static function () use ( $hook ): void {
            $GLOBALS['capabilities'] = [ 'read' ];
            fire( $hook );
        } ), 'A customer sends ' . $hook );
    }
    expect_same( $site, changed( static fn () => fire( 'bricks_regenerate_css_files' ), 'cron' ), 'Bricks rebuilds its CSS files in WP-Cron' );

    // YS CART 每次改到商品都換掉 ys_ec_product_sitemap_generation。以貨號比對的匯入、還原商品的舊版本與切換精選不發商品事件，只有它知道；訂單
    // 扣回庫存也換它，所以只算店家在匯入頁或商品 API 改的。
    $in = static fn ( string $page, string $route, string $hook = 'updated_option' ): callable => static function () use ( $page, $route, $hook ): void {
        $_GET = $page === '' ? [] : [ 'page' => $page ];
        $GLOBALS['wp']->query_vars = $route === '' ? [] : [ 'rest_route' => $route ];
        fire( $hook, 'ys_ec_product_sitemap_generation', ...( $hook === 'updated_option' ? [ '5b0c', '7d1e' ] : [ '7d1e' ] ) );
    };
    foreach ( [
        'an import' => [ 'ys-ec-import-export', '' ],
        'a restored version of a product' => [ '', '/ys-ecommerce-headless/v1/admin/products/31/revisions/7/restore-deep' ],
        'a featured product' => [ '', '/ys-ecommerce-headless/v1/admin/products/31/toggle-featured' ],
    ] as $what => [ $page, $route ] ) {
        expect_same( $site, changed( $in( $page, $route ) ), 'YS CART changes the catalogue: ' . $what );
        expect_same( $site, changed( $in( $page, $route, 'added_option' ) ), 'YS CART changes the catalogue for the first time: ' . $what );
        expect_same( $nothing, changed( $in( $page, $route ), 'visitor' ), 'A visitor sends the same request: ' . $what );
    }
    foreach ( [
        'an order in the admin' => [ 'ys-ec-orders', '' ], 'an order through the API' => [ '', '/ys-ecommerce-headless/v1/admin/orders/5/cancel' ],
        'a checkout' => [ '', '/ys-ecommerce-headless/v1/checkout' ], 'another request' => [ '', '' ],
    ] as $what => [ $page, $route ] ) {
        expect_same( $nothing, changed( $in( $page, $route ) ), 'Stock given back does not clear the site: ' . $what );
    }
    expect_same( $nothing, changed( static function (): void {
        $_GET['page'] = [ 'ys-ec-import-export' ];
        $GLOBALS['wp'] = null;
        fire( 'updated_option', 'ys_ec_product_sitemap_generation', 'a', 'b' );
    } ), 'Requests that make no sense' );

    // 其他外掛與佈景的設定頁送到 wp-admin/options.php：不在清單上的設定，後台人員存檔而且值真的改變時也清除。同一個請求順便寫下的暫存、排程與
    // 紀錄不屬於那一組設定，不算。外掛也能把設定放進 WordPress 自己的設定頁；那幾頁內建的設定與「所有設定」頁照固定的清單。
    $saves = static fn ( $group, string $option, string $hook = 'updated_option', array $request = [] ): callable => static function () use ( $group, $option, $hook, $request ): void {
        $GLOBALS['pagenow'] = $request['page'] ?? 'options.php';
        $GLOBALS['new_allowed_options'] = $request['allowed'] ?? [ 'cookie_bar_group' => [ 'cookie_bar', 'cookie_bar_colors' ], 'media' => [ 'default_picture' ] ];
        $GLOBALS['allowed_options'] = [ 'cookie_bar_group' => [ 'cookie_bar', 'cookie_bar_colors' ], 'media' => [ 'large_size_w', 'default_picture' ], 'options' => [] ];
        $_POST = [ 'action' => $request['action'] ?? 'update', 'option_page' => $group ];
        fire( $hook, $option, ...( $hook === 'deleted_option' ? [] : ( $hook === 'added_option' ? [ [ 1 ] ] : [ [ 1 ], [ 2 ] ] ) ) );
    };
    foreach ( [ 'cookie_bar' => 'cookie_bar_group', 'cookie_bar_colors' => 'cookie_bar_group', 'default_picture' => 'media' ] as $option => $group ) {
        foreach ( [ 'added_option', 'updated_option', 'deleted_option' ] as $hook ) {
            expect_same( $site, changed( $saves( $group, $option, $hook ) ), 'A settings page: ' . $hook . ' ' . $option );
        }
        foreach ( [ 'visitor', 'browsing', 'cron' ] as $who ) {
            expect_same( $nothing, changed( $saves( $group, $option ), $who ), 'A settings page: ' . $who . ' writes ' . $option );
        }
    }
    expect_same( $nothing, changed( static function () use ( $saves ): void {
        $saves( 'cookie_bar_group', 'cookie_bar_seen' )();
        fire( 'updated_option', 'cookie_bar', '1', 1 );
    } ), 'A settings page: nothing of the group changes' );
    foreach ( [
        'a transient' => [ 'cookie_bar_group', '_transient_settings_errors' ], 'the schedule' => [ 'cookie_bar_group', 'cron' ],
        'the log of the plugin' => [ 'cookie_bar_group', 'cookie_bar_log' ], 'an option of another group' => [ 'cookie_bar_group', 'default_picture' ],
        'a setting of WordPress on the same page' => [ 'media', 'large_size_w' ], 'all settings' => [ 'options', 'cookie_bar' ],
        'an unknown group' => [ 'other', 'cookie_bar' ], 'a group that makes no sense' => [ [ 'cookie_bar_group' ], 'cookie_bar' ], 'no group' => [ null, 'cookie_bar' ],
        'another page' => [ 'cookie_bar_group', 'cookie_bar', 'updated_option', [ 'page' => 'admin.php' ] ],
        'another action' => [ 'cookie_bar_group', 'cookie_bar', 'updated_option', [ 'action' => 'reset' ] ],
        'an action that makes no sense' => [ 'cookie_bar_group', 'cookie_bar', 'updated_option', [ 'action' => [ 'update' ] ] ],
        'groups that make no sense' => [ 'cookie_bar_group', 'cookie_bar', 'updated_option', [ 'allowed' => 'cookie_bar_group' ] ],
        'a group without a list' => [ 'cookie_bar_group', 'cookie_bar', 'updated_option', [ 'allowed' => [ 'cookie_bar_group' => 'cookie_bar' ] ] ],
    ] as $what => $case ) {
        expect_same( $nothing, changed( $saves( ...$case ) ), 'A settings page: ' . $what );
    }
    // 固定網址頁（options-permalink.php）送給自己，不寫是哪一組：外掛登記在 permalink 那一組的，例如各種文章類型的網址結構。
    $permalinks = [ 'page' => 'options-permalink.php', 'allowed' => [ 'permalink' => [ 'book_structure', 'no_taxonomy_structure' ], 'media' => [ 'default_picture' ] ] ];
    expect_same( $site, changed( $saves( null, 'book_structure', 'updated_option', $permalinks ) ), 'The permalinks page: the addresses of a post type' );
    expect_same( $site, changed( $saves( 'media', 'no_taxonomy_structure', 'added_option', $permalinks ) ), 'The permalinks page: always its own group' );
    foreach ( [ 'visitor', 'browsing', 'cron' ] as $who ) {
        expect_same( $nothing, changed( $saves( null, 'book_structure', 'updated_option', $permalinks ), $who ), 'The permalinks page: ' . $who );
    }
    foreach ( [
        'the rules' => [ null, 'rewrite_rules', 'updated_option', $permalinks ], 'an option of another group' => [ 'media', 'default_picture', 'updated_option', $permalinks ],
        'another page' => [ null, 'book_structure', 'updated_option', [ 'page' => 'edit.php' ] + $permalinks ],
        'no group' => [ null, 'book_structure', 'updated_option', [ 'allowed' => [] ] + $permalinks ],
    ] as $what => $case ) {
        expect_same( $nothing, changed( $saves( ...$case ) ), 'The permalinks page: ' . $what );
    }
    unset( $GLOBALS['pagenow'], $GLOBALS['allowed_options'], $GLOBALS['new_allowed_options'] );
    expect_same( $nothing, changed( static fn () => fire( 'updated_option', 'cookie_bar', 'a', 'b' ) ), 'A request that is not a page of WordPress' );
    // WordPress 自己的設定：不讓搜尋引擎索引（每一頁的 robots）與隱私權政策頁（頁尾的連結）。
    foreach ( [ 'blog_public', 'wp_page_for_privacy_policy' ] as $option ) {
        expect_same( $site, changed( static fn () => fire( 'updated_option', $option, '1', '0' ) ), 'A setting of WordPress: ' . $option );
    }

    // 四、JetEngine 的選項頁（公司資料、頁首頁尾的文字）：前台表單也能寫入，只算後台人員。
    $page = (object) [ 'slug' => 'company-profile' ];
    expect_same( $site, changed( static fn () => fire( 'jet-engine/options-pages/updated', $page ) ), 'A JetEngine options page' );
    expect_same( $site, changed( static fn () => fire( 'jet-engine/options-pages/updated' ) ), 'A JetEngine options page without its object' );
    expect_same( $nothing, changed( static fn () => fire( 'jet-engine/options-pages/updated', $page ), 'visitor' ), 'A visitor sends a JetEngine form' );

    // 五、沒有掛鉤、直接寫自己資料表的外掛：從 SQL 看。與 wpdb::query() 相同：先套 query 篩選器，再把上一條的結果清空；SQL 有中文時，
    // 執行之前先用同一個方法查欄位的編碼、轉換內容（第二條只在資料表不是 utf8 時才有），然後再清空一次。
    $run = static function ( string $query, int $rows = 1 ) use ( &$run ): void {
        $database = $GLOBALS['wpdb'];
        $filtered = (string) apply_filters( 'query', $query );
        expect_same( $query, str_replace( ' /* tagged */', '', $filtered ), 'The query is not changed' );
        [ $database->last_query, $database->rows_affected ] = [ null, 0 ];
        if ( preg_match( '/[^\x00-\x7f]/', $query ) === 1 ) {
            $run( 'SHOW FULL COLUMNS FROM `wp7_hfcm_scripts`', 0 );
            $run( "SELECT CONVERT( CONVERT( 'x' USING big5 ) USING utf8mb4 ) AS x_0", 0 );
            [ $database->last_query, $database->rows_affected ] = [ null, 0 ];
        }
        [ $database->last_query, $database->rows_affected ] = [ $filtered, $rows ];
    };
    $write = static fn ( string $query, int $rows = 1 ): callable => static fn () => $run( $query, $rows );
    foreach ( [
        "INSERT INTO `wp7_hfcm_scripts` (`name`) VALUES ('x')", "UPDATE `wp7_hfcm_scripts` SET `status` = 'active' WHERE `script_id` = 3",
        'DELETE FROM `wp7_hfcm_scripts` WHERE `script_id` = 3', "\n  insert into wp7_xyz_ips_short_code (title) values ('x')", 'delete from wp7_xyz_ips_short_code where id=3',
        'REPLACE INTO `wp7_ys_chat_widgets_settings` (`a`) VALUES (1)', 'INSERT IGNORE INTO wp7_ys_chat_widgets_settings (a) VALUES (1)',
        "UPDATE `wp7_jet_cct_annual_reports` SET `year` = '2026' WHERE `_ID` = 4", "INSERT INTO `wp7_jet_cct_shareholders` (`name`) VALUES ('x')",
        "UPDATE `wp7_ys_ec_brands` SET `name` = 'Soap House' WHERE `id` = 2",
        "INSERT INTO `wp7_awb_critical_css` (`css_key`) VALUES ('homepage')", 'DELETE FROM wp7_awb_critical_css WHERE id IN (3,4)',
        // JetEngine：內容類型、查詢、詞彙表與動態表格的定義，以及內容之間的關聯。WP Loyalty Rules 的活動、獎勵與等級。WP Table Manager 的表格。
        "UPDATE `wp7_jet_post_types` SET `status` = 'query' WHERE `id` = 4", 'DELETE FROM `wp7_jet_taxonomies` WHERE `id` = 4',
        'INSERT INTO `wp7_jet_rel_default` (`parent_object_id`) VALUES (3)', 'DELETE FROM `wp7_jet_rel_12_meta` WHERE `rel_id` = 12',
        "UPDATE `wp7_wlr_earn_campaign` SET `active` = '1' WHERE `id` = 2", "INSERT INTO `wp7_wlr_rewards` (`name`) VALUES ('x')", 'DELETE FROM `wp7_wlr_levels` WHERE `id` = 2',
        'UPDATE wp7_wptm_tables SET title = 1 WHERE id = 3', 'INSERT INTO wp7_wptm_charts (id_table) VALUES (3)', 'insert into wp7_wptm_range_styles (id_table) values (3)',
    ] as $query ) {
        expect_same( $site, changed( $write( $query ) ), 'Written by an editor: ' . $query );
        expect_same( $nothing, changed( $write( $query ), 'visitor' ), 'Written by a visitor: ' . $query );
    }
    foreach ( [
        'SELECT * FROM `wp7_hfcm_scripts`', "UPDATE `wp7_posts` SET post_title = 'hfcm_scripts'", "INSERT INTO `wp7_postmeta` (`a`) VALUES ('UPDATE wp7_hfcm_scripts SET a = 1')",
        "SELECT 'UPDATE wp7_hfcm_scripts SET a = 1'", "UPDATE `wp8_hfcm_scripts` SET `status` = 'active'", "UPDATE `hfcm_scripts` SET `status` = 'active'",
        'UPDATE `wp7_hfcm_scripts_log` SET a = 1', 'UPDATE `wp7_old_hfcm_scripts` SET a = 1', 'UPDATE `wp7_jet_cct_` SET a = 1', 'SHOW TABLES LIKE "wp7_hfcm_scripts"', '',
        'INSERT INTO `wp7_wlr_earn_campaign_transaction` (`points`) VALUES (5)', 'UPDATE `wp7_wlr_users` SET `points` = 5', 'UPDATE `wp7_wptm_categories` SET lft = 2',
        'UPDATE `wp7_jet_post_types_old` SET a = 1', 'INSERT INTO `wp7_jet_smart_filters_indexer` (`a`) VALUES (1)', "UPDATE `wp7_ys_ec_orders` SET `status` = 'paid'", 'INSERT INTO `wp7_ys_ec_product_brands` (`product_id`) VALUES (31)',
    ] as $query ) {
        expect_same( $nothing, changed( $write( $query ) ), 'Not a change: ' . $query );
    }
    changed( $write( 'UPDATE `wp7_hfcm_scripts` SET a = 1' ) );
    expect_same( 'hfcm_scripts', $GLOBALS['purge_reason'], 'The reason names the table' );
    // 沒有改到任何一列的不算：WPLoyalty 每次打開後台頁都執行這兩條，JetEngine 刪除每一篇文章時都清一次關聯。
    foreach ( [ "UPDATE `wp7_wlr_earn_campaign` SET active=0 WHERE active = 1 AND action_type != 'point_for_purchase'", 'UPDATE `wp7_wlr_rewards` SET active=1 WHERE id IN(3,4)',
        'DELETE FROM `wp7_jet_rel_default` WHERE `parent_object_id` = 31' ] as $query ) {
        expect_same( $nothing, changed( $write( $query, 0 ) ), 'Nothing was changed: ' . $query );
    }
    expect_same( $site, changed( static function () use ( $run ): void {
        $run( 'UPDATE `wp7_hfcm_scripts` SET a = 1', 2 );
        $run( 'SELECT * FROM `wp7_options`', 0 );
    } ), 'A change, then a query that changes nothing' );
    expect_same( $nothing, changed( static function () use ( $run ): void {
        $run( 'UPDATE `wp7_hfcm_scripts` SET a = 1', 0 );
        $run( 'UPDATE `wp7_options` SET option_value = 1' );
    } ), 'The rows of another table do not count' );
    expect_same( $site, changed( static function () use ( $run ): void {
        $run( 'UPDATE `wp7_wlr_rewards` SET active = 1', 0 );
        $run( 'UPDATE `wp7_wlr_levels` SET active = 1' );
    } ), 'The second table was changed' );
    expect_same( 'wlr_levels', $GLOBALS['purge_reason'], 'The reason names the table that was changed' );
    // 內容有中文：WordPress 在執行之前插進來的查詢不是下一條查詢，寫入的結果還沒有出來。
    foreach ( [ "INSERT INTO `wp7_wlr_earn_campaign` (`name`) VALUES ('滿千送百')", "UPDATE wp7_wptm_tables SET title = '尺寸表' WHERE id = 3",
        "INSERT INTO wp7_ys_chat_widgets_settings (a) VALUES ('歡迎') ON DUPLICATE KEY UPDATE a = VALUES(a)" ] as $query ) {
        expect_same( $site, changed( $write( $query ) ), 'Written in Chinese: ' . $query );
        expect_same( $nothing, changed( $write( $query, 0 ) ), 'Written in Chinese, nothing was changed: ' . $query );
        expect_same( $nothing, changed( $write( $query ), 'visitor' ), 'Written in Chinese by a visitor: ' . $query );
    }
    expect_same( $nothing, changed( static function () use ( $run ): void {
        $run( "UPDATE `wp7_wlr_rewards` SET name = '折價券'", 0 );
        $run( 'UPDATE `wp7_options` SET option_value = 1' );
    } ), 'Written in Chinese, nothing was changed; the rows of another table do not count' );
    // 查詢分析工具在 SQL 後面加上註解：實際執行的文字與外掛送出的不同，照樣認得出來。
    expect_same( $nothing, changed( static function () use ( $run ): void {
        add_filter( 'query', static fn ( string $query ): string => $query . ' /* tagged */', PHP_INT_MAX - 1 );
        $run( 'UPDATE `wp7_wlr_rewards` SET active = 1', 0 );
        $run( 'UPDATE `wp7_options` SET option_value = 1' );
    } ), 'A query that another plugin adds a comment to' );
    // 原因是寫入當時的掛鉤，不是確認有沒有改變時的。
    changed( static function () use ( $run ): void {
        $GLOBALS['wp_current_filter'] = [ 'wp_ajax_hfcm-request', 'query' ];
        $run( 'UPDATE `wp7_hfcm_scripts` SET a = 1' );
        $GLOBALS['wp_current_filter'] = [];
    } );
    expect_same( 'query hfcm_scripts in wp_ajax_hfcm-request', $GLOBALS['purge_reason'], 'The reason is where the table was written' );
    // WP Table Manager 的自動同步：後台只要開著一個分頁，每隔同步的間隔就把每張表格重寫一次。
    $sync = static fn ( string $query ): callable => static function () use ( $run, $query ): void {
        $_POST = [ 'id' => '3', 'sync' => '1' ];
        $run( $query );
    };
    expect_same( $nothing, changed( $sync( 'UPDATE wp7_wptm_tables SET datas = 1 WHERE id = 3' ) ), 'A table that is synchronized again' );
    expect_same( $site, changed( $sync( 'UPDATE wp7_hfcm_scripts SET a = 1' ) ), 'Another plugin with a field of the same name' );
    // 訪客瀏覽頁面時不接 query 篩選器：每一頁都有幾十到幾百個查詢。
    changed( static fn () => expect_same( false, isset( $GLOBALS['hooks']['query'] ), 'No query is checked while a page is viewed' ), 'browsing' );
    // init 之前（外掛更新自己的資料表）還不知道是誰：不問，也不清除。
    expect_same( $nothing, changed( static function () use ( $run ): void {
        $GLOBALS['initialized'] = false;
        $run( 'UPDATE `wp7_hfcm_scripts` SET a = 1' );
        $GLOBALS['initialized'] = true;
    } ), 'Written before the user is known' );

    // 六、PixelYourSite 的設定存在自己的資料表，也在其他時候寫入：從它的設定表單判斷，條件與它的處理器相同。
    $save = static fn ( array $request, string $capability = 'manage_pys' ): callable => static function () use ( $request, $capability ): void {
        $GLOBALS['capabilities'] = [ $capability ];
        $_REQUEST = $request;
        fire( 'admin_init' );
    };
    $form = [ 'pys' => [ 'core' => [ 'debug_enabled' => '1' ] ], '_wpnonce' => 'nonce-pys_save_settings' ];
    expect_same( $site, changed( $save( $form ) ), 'PixelYourSite settings are saved' );
    expect_same( 'pixelyoursite', $GLOBALS['purge_reason'], 'The reason says which form it was' );
    foreach ( [
        'without its nonce' => [ $form, 'edit_posts' ],
        'with another nonce' => [ [ '_wpnonce' => 'nonce-pys_enable_gdpr_ajax' ] + $form, 'manage_pys' ],
        'with a nonce that is not text' => [ [ '_wpnonce' => [ 'nonce-pys_save_settings' ] ] + $form, 'manage_pys' ],
        'without a nonce' => [ [ 'pys' => $form['pys'] ], 'manage_pys' ],
        'without settings' => [ [ '_wpnonce' => $form['_wpnonce'] ], 'manage_pys' ],
    ] as $what => [ $request, $capability ] ) {
        expect_same( $nothing, changed( $save( $request, $capability ) ), 'PixelYourSite ' . $what );
    }

    // 七、新的轉址規則（Rank Math 與 Redirection）：來源可能還是公開的內容，快取裡的頁面不清掉，訪客就不會被轉走。
    $rankMath = static fn ( array $sources, string $status = 'active' ): callable => static fn () => fire( 'rank_math/redirection/saved', new stdClass(), [ 'sources' => $sources, 'status' => $status ] );
    foreach ( [
        '/old-page/' => 'https://site.test/old-page/', 'old-page' => 'https://site.test/old-page/', 'https://site.test/shop/old/' => 'https://site.test/shop/old/',
        // 與 WordPress 產生的固定網址相同：十六進位小寫，英文字母的大小寫不變。
        ' /關於/我們 ' => 'https://site.test/%e9%97%9c%e6%96%bc/%e6%88%91%e5%80%91/', '/%E9%97%9C%E6%96%BC/Team' => 'https://site.test/%e9%97%9c%e6%96%bc/Team/',
    ] as $source => $url ) {
        expect_same( [ 0, [ $url ] ], changed( $rankMath( [ [ 'pattern' => $source, 'comparison' => 'exact' ] ] ) ), 'A redirect from ' . $source );
        expect_same( [ 0, [ $url ] ], changed( static fn () => fire( 'redirection_redirect_updated', 7, new Red_Item( $source ) ) ), 'A redirect of the Redirection plugin from ' . $source );
        $GLOBALS['redirects'] = [ 7 => new Red_Item( $source ) ];
        expect_same( [ 0, [ $url ] ], changed( static fn () => fire( 'redirection_redirect_enabled', 7 ) ), 'A redirect of the Redirection plugin is switched on: ' . $source );
    }
    expect_same( [ 0, [ 'https://site.test/' ] ], changed( static fn () => fire( 'redirection_redirect_updated', 7, new Red_Item( '/' ) ) ), 'A redirect from the home page' );
    expect_same( [ 0, [ 'https://site.test/a/', 'https://site.test/b/' ] ], changed( $rankMath( [ [ 'pattern' => 'a', 'comparison' => 'exact' ], [ 'pattern' => 'b' ] ] ) ), 'Two sources' );
    $GLOBALS['slashes'] = false;
    expect_same( [ 0, [ 'https://site.test/old-page' ] ], changed( $rankMath( [ [ 'pattern' => '/old-page/', 'comparison' => 'exact' ] ] ) ), 'A redirect on a site whose addresses have no slash' );
    $GLOBALS['slashes'] = true;
    // WordPress 裝在子目錄：Rank Math 的來源不含子目錄，Redirection 的來源是從網域開始的完整路徑。
    $GLOBALS['home'] = 'https://site.test/blog';
    expect_same( [ 0, [ 'https://site.test/blog/old/' ] ], changed( $rankMath( [ [ 'pattern' => 'old', 'comparison' => 'exact' ] ] ) ), 'A redirect inside a subdirectory' );
    expect_same( [ 0, [ 'https://site.test/blog/old/' ] ], changed( static fn () => fire( 'redirection_redirect_updated', 7, new Red_Item( '/blog/old/' ) ) ), 'A full path inside a subdirectory' );
    expect_same( [ 0, [ 'https://site.test/blog/blogging/' ] ], changed( $rankMath( [ [ 'pattern' => 'blogging' ] ] ) ), 'A source that only begins like the subdirectory' );
    expect_same( [ 0, [ 'https://site.test/blog/' ] ], changed( static fn () => fire( 'redirection_redirect_updated', 7, new Red_Item( '/blog' ) ) ), 'The home page inside a subdirectory' );
    $GLOBALS['home'] = 'https://site.test';
    foreach ( [ 'regex', 'contains', 'start', 'end' ] as $comparison ) {
        expect_same( $site, changed( $rankMath( [ [ 'pattern' => 'old', 'comparison' => $comparison ] ] ) ), 'A redirect by pattern: ' . $comparison );
    }
    expect_same( $site, changed( static fn () => fire( 'redirection_redirect_updated', 7, new Red_Item( '^/old/(.*)', true ) ) ), 'A regular expression of the Redirection plugin' );
    foreach ( [
        'an inactive redirect' => $rankMath( [ [ 'pattern' => 'old', 'comparison' => 'regex' ] ], 'inactive' ),
        'a redirect of the Redirection plugin that is off' => static fn () => fire( 'redirection_redirect_updated', 7, new Red_Item( '^/old', true, false ) ),
        'a query string' => $rankMath( [ [ 'pattern' => '/?p=12', 'comparison' => 'exact' ] ] ),
        'no source' => $rankMath( [] ),
        'an empty source' => $rankMath( [ [ 'pattern' => '', 'comparison' => 'exact' ], [ 'pattern' => [ 'x' ] ], 'x' ] ),
        'no settings' => static fn () => fire( 'rank_math/redirection/saved', new stdClass(), null ),
        'a part of a page' => $rankMath( [ [ 'pattern' => '#top', 'comparison' => 'exact' ] ] ),
        'no rule' => static fn () => fire( 'redirection_redirect_updated', 7, false ),
        'a rule that is gone' => static fn () => fire( 'redirection_redirect_enabled', 8 ),
    ] as $what => $change ) {
        expect_same( $nothing, changed( $change ), 'Nothing is cleared: ' . $what );
    }

    // Rank Math 只有設定頁存檔有掛鉤。清單上的啟用與還原、文章編輯頁的轉址、匯入與排程都直接寫入它的資料表：讀出這次請求之後才生效的規則。
    $rule = static fn ( string $pattern, string $updated = '2026-12-25 02:00:00', string $comparison = 'exact', string $status = 'active' ): array =>
        [ serialize( [ [ 'ignore' => '', 'pattern' => $pattern, 'comparison' => $comparison ] ] ), $status, $updated ];
    $rules = static fn ( array $rows, string $query = "UPDATE wp7_rank_math_redirections SET status = 'active', updated = '2026-12-25 02:00:00' WHERE id IN (2)" ): callable =>
        static function () use ( $rows, $query, $write ): void {
            $GLOBALS['rank_math_rows'] = $rows;
            $write( $query )();
        };
    $before = $rule( 'long-ago', '2026-12-25 01:59:59' );
    $old = [ 0, [ 'https://site.test/old-page/' ] ];
    expect_same( $old, changed( $rules( [ $before, $rule( 'old-page' ) ] ) ), 'A Rank Math redirect is switched on in the list' );
    expect_same( $old, changed( $rules( [ $before, $rule( 'old-page', '2026-12-25 02:00:07' ) ], "INSERT INTO `wp7_rank_math_redirections` (`sources`) VALUES ('x')" ) ), 'A Rank Math redirect from the page editor' );
    // 匯入在背景執行，沒有登入的使用者；中斷時由 WP-Cron 接著做。
    foreach ( [ 'visitor', 'cron' ] as $who ) {
        expect_same( [ 0, [ 'https://site.test/a/', 'https://site.test/%e9%97%9c%e6%96%bc/' ] ], changed( $rules( [ $rule( 'a' ), $before, $rule( '關於' ) ] ), $who ), 'Rank Math redirects imported in the background: ' . $who );
    }
    expect_same( $nothing, changed( $write( 'UPDATE `wp7_hfcm_scripts` SET a = 1' ), 'cron' ), 'Other plugins may write to their tables in every WP-Cron run' );
    foreach ( [ 'regex', 'contains', 'start', 'end' ] as $comparison ) {
        expect_same( $site, changed( $rules( [ $rule( 'old', '2026-12-25 02:00:01', $comparison ) ] ) ), 'A Rank Math redirect by pattern is switched on: ' . $comparison );
    }
    // Rank Math Pro 的排程：ALTERNATE_WP_CRON 在訪客瀏覽的請求裡執行，那裡不看 SQL，從它的動作知道。
    expect_same( $old, changed( static function () use ( $before, $rule ): void {
        $GLOBALS['rank_math_rows'] = [ $before, $rule( 'old-page' ) ];
        fire( 'rank_math/redirections/scheduled_activate', 2 );
    }, 'browsing' ), 'A Rank Math redirect starts at its scheduled time' );
    // 設定頁存檔有掛鉤，也寫入資料表：同一個網址只清一次。
    expect_same( $old, changed( static function () use ( $rules, $rule, $rankMath ): void {
        $rules( [ $rule( 'old-page' ) ] )();
        $rankMath( [ [ 'pattern' => '/old-page/', 'comparison' => 'exact' ] ] )();
    } ), 'A Rank Math redirect saved on the settings page' );
    // 一次匯入很多條：清除全站，比逐一清除快。
    expect_same( 300, count( changed( $rules( array_map( static fn ( int $number ): array => $rule( 'old-' . $number ), range( 1, 300 ) ) ) )[1] ), 'Three hundred Rank Math redirects are cleared one by one' );
    expect_same( $site, changed( $rules( array_map( static fn ( int $number ): array => $rule( 'old-' . $number ), range( 1, 301 ) ) ) ), 'Many Rank Math redirects at once' );
    foreach ( [
        'switched off' => [ $before, $rule( 'old-page', '2026-12-25 02:00:00', 'exact', 'inactive' ) ],
        'moved to the bin' => [ $before, $rule( 'old-page', '2026-12-25 02:00:00', 'exact', 'trashed' ) ],
        'deleted' => [ $before ],
        'whose sources cannot be read' => [ [ 'x', 'active', '2026-12-25 02:00:00' ], [ '', 'active', '2026-12-25 02:00:00' ], [ serialize( 'x' ), 'active', '2026-12-25 02:00:00' ], [ serialize( [ 'x' ] ), 'active', '2026-12-25 02:00:00' ] ],
    ] as $what => $rows ) {
        expect_same( $nothing, changed( $rules( $rows ) ), 'A Rank Math redirect ' . $what );
    }
    // 訪客每次被轉走，Rank Math 都記次數，但不改規則的更新時間。
    $visit = $rules( [ $before ], "UPDATE wp7_rank_math_redirections SET hits = 5, last_accessed = '2026-12-25 02:00:00' WHERE id = 1" );
    expect_same( $nothing, changed( $visit, 'visitor' ), 'Rank Math counts a visit' );
    // 不讀規則：清除全站已經決定，或這次請求沒有寫入它的資料表。
    expect_same( $site, changed( static function () use ( $rules, $rule, $write ): void {
        $rules( [ $rule( 'old-page' ) ] )();
        $write( 'UPDATE `wp7_hfcm_scripts` SET a = 1' )();
    } ), 'A Rank Math redirect in a request that clears the site' );
    expect_same( 0, $GLOBALS['rules_read'], 'The redirects are not read when the site is cleared anyway' );
    changed( $write( "UPDATE `wp7_posts` SET post_title = 'x'" ) );
    changed( $write( "SELECT * FROM wp7_rank_math_redirections WHERE status = 'active'" ) );
    changed( $write( 'UPDATE wp7_rank_math_redirections_cache SET a = 1' ) );
    expect_same( 0, $GLOBALS['rules_read'], 'The redirects are read only after a change' );
    $GLOBALS['rank_math_rows'] = [];

    // 八、WP-CLI 沒有登入的使用者，也算後台人員；主機排程以 wp cron event run 執行的工作不算，與 WP-Cron 相同。
    define( 'WP_CLI', true );
    $script = "UPDATE `wp7_hfcm_scripts` SET `status` = 'inactive'";
    foreach ( [ 'a table' => $write( $script ), 'an option' => static fn () => fire( 'updated_option', 'gtm4wp-options', [], [ 1 ] ),
        'an options page' => static fn () => fire( 'jet-engine/options-pages/updated', $page ),
        'the settings of a page builder' => static fn () => fire( 'updated_option', 'bricks_global_settings', [], [ 1 ] ), 'the CSS of Blocksy' => $rebuild ] as $what => $change ) {
        expect_same( $site, changed( $change, 'cli' ), 'WP-CLI changes ' . $what );
        $commandLine[ $what ] = $change;
    }
    // Rank Math 的規則從哪裡寫入都算：命令列，以及主機排程以 WP-CLI 執行的排程啟用。
    expect_same( $old, changed( $rules( [ $rule( 'old-page' ) ] ), 'cli' ), 'WP-CLI switches a Rank Math redirect on' );
    expect_same( $old, changed( $rules( [ $rule( 'old-page' ) ] ), 'cli cron' ), 'A scheduled job that WP-CLI runs switches a Rank Math redirect on' );
    foreach ( $commandLine as $what => $change ) {
        expect_same( $nothing, changed( $change, 'cli cron' ), 'A scheduled job that WP-CLI runs changes ' . $what );
    }
    expect_same( $site, changed( static fn () => fire( 'bricks_regenerate_css_files' ), 'cli cron' ), 'A scheduled job that WP-CLI runs rebuilds the CSS files of Bricks' );

    echo "Plugin settings checks passed.\n";
}
