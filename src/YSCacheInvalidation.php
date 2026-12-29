<?php

namespace YangSheep\Cache;

use YangSheep\Cache\Database\YSCacheSettingsRepo;

defined( 'ABSPATH' ) || exit;

/**
 * 內容變更時決定清除範圍。
 *
 * - 文章、商品、圖片、變體、價格與縮圖 meta、留言、分類關係：只清受影響的網址（本身與變更前網址、首頁、
 *   彙整與商店頁、所屬公開分類與上層、文章的作者與日期彙整）。圖片另清把它當成精選圖片、商品相簿或分類縮圖的頁面；
 *   訪客打開頁面時才補產生缺少的圖片尺寸，什麼都不清（postMetaChanged()）。
 *   Polylang 之下，首頁與彙整另清內容所屬語言的那一份，以及同一篇文章的其他語言版本。
 * - 選單、小工具、佈景、範本、外觀選項、分類 term 本身、折扣規則、WooCommerce 設定與商品排序等版面共用內容：清除全站。
 * - 被選單、商店頁、首頁、文章頁或子頁面引用的文章，標題、網址（含固定網址裡的日期或作者）或公開狀態改變時也清除全站；只改內容，
 *   或只改日期、作者（固定網址不含它們）仍只清相關網址（另清舊日期或舊作者的彙整）。
 * - 文章或商品（ys_cache_purge_adjacent 可以增減類型）發佈、下架、刪除，日期、排序、文章類型、分類、語言改變，標題、網址、上層、
 *   密碼改變，換了精選圖片，或精選圖片本身改變（換檔案、編輯、刪除，或改替代文字、標題、說明）時，另清變更前後的上一篇／下一篇
 *   （adjacentUrls()）：本身的網址送出之後另送一批，以核心 get_adjacent_post() 依訪客視角計算，最多查 60 次、補 30 個網址，
 *   不會因此改為清除全站。WooCommerce 在背景重新產生缺少的圖片尺寸（generatingSizes()）時不清前後篇；訪客打開頁面時補產生
 *   （resizingOnDemand()）則什麼都不清。
 * - 其他顯示這些內容的頁面（短碼或頁面產生器列出商品的活動頁、相關商品、側欄的近期文章）推算不出來：把變更換成快取標籤（changedTags()），
 *   交給 YSCacheTagIndex 在排程裡查找、分批清除。
 * - 沒有自己頁面的內容（常見問題、合作夥伴、彈出訊息）由後台人員改變時：清首頁，其他頁面同樣以快取標籤查找（embeddedTypeChanged()）。
 * - 請求期間只收集，shutdown 時送出；同時有全站清除時以全站為準，本身的網址超過 300 個也改為全站清除。
 */
final class YSCacheInvalidation {
    /**
     * 改變的種類，決定其他頁面以哪些快取標籤查找（changedTags()）：
     * - LINK：標題、網址、公開與否。顯示它或連到它的頁面。
     * - SHOWN：圖片、摘要、日期、作者、分類等卡片上的內容，或不知道改了什麼。顯示它的頁面。佈景常直接印出摘要欄位，或有摘要時才印
     *   （has_excerpt()），產生頁面時看不出來，所以摘要不算內文。
     * - CONTENT：內文。顯示它內文或由內文截出的摘要的頁面。
     * - PRICE：價格、評價。顯示它價格的頁面，以及依價格決定的清單。
     * - LISTED：可能新出現在清單裡，或換了位置。列出這一類內容的頁面。
     * - STOCK：有貨狀態。按鈕與庫存文字，顯示它價格的頁面；清單不變。
     */
    private const LINK = 1;
    private const SHOWN = 2;
    private const CONTENT = 4;
    private const PRICE = 8;
    private const LISTED = 16;
    private const STOCK = 32;
    /** 文章欄位改變的種類。沒有列出的（修改時間、留言數、開放留言與否）其他頁面不會顯示。 */
    private const POST_CHANGES = [
        'post_title' => self::LINK, 'post_name' => self::LINK, 'post_password' => self::LINK,
        'post_parent' => self::LINK | self::LISTED, 'post_type' => self::LINK | self::LISTED,
        'post_date' => self::SHOWN | self::LISTED, 'post_author' => self::SHOWN, 'menu_order' => self::LISTED,
        'post_content' => self::CONTENT, 'post_excerpt' => self::SHOWN,
    ];
    /**
     * WooCommerce 商品欄位改變的種類；0 是只出現在商品自己的頁面，沒有列出的當成 SHOWN。attributes（每次儲存都是新的物件）與可變商品的
     * price（REST API 每次儲存先設成空字串）沒有改也算在改變裡：也是 0，真的改變時由 _product_attributes 與 _price 的寫入得知（metaChange()）。
     */
    private const PRODUCT_CHANGES = [
        'name' => self::LINK, 'slug' => self::LINK, 'status' => self::LINK, 'parent_id' => self::LINK, 'post_password' => self::LINK,
        'featured' => self::SHOWN | self::LISTED, 'catalog_visibility' => self::SHOWN | self::LISTED, 'date_created' => self::SHOWN | self::LISTED,
        'category_ids' => self::SHOWN | self::LISTED, 'tag_ids' => self::SHOWN | self::LISTED, 'brand_ids' => self::SHOWN | self::LISTED,
        'menu_order' => self::LISTED,
        'description' => self::CONTENT, 'short_description' => self::SHOWN, 'default_attributes' => self::CONTENT,
        'regular_price' => self::PRICE, 'sale_price' => self::PRICE, 'date_on_sale_from' => self::PRICE, 'date_on_sale_to' => self::PRICE,
        'tax_status' => self::PRICE, 'tax_class' => self::PRICE, 'average_rating' => self::PRICE, 'rating_counts' => self::PRICE,
        'review_count' => self::PRICE,
        'manage_stock' => self::STOCK, 'stock_status' => self::STOCK, 'backorders' => self::STOCK,
        'attributes' => 0, 'price' => 0, 'stock_quantity' => 0, 'low_stock_amount' => 0, 'total_sales' => 0, 'date_modified' => 0, 'upsell_ids' => 0, 'cross_sell_ids' => 0,
        'purchase_note' => 0, 'reviews_allowed' => 0, 'sold_individually' => 0, 'weight' => 0, 'length' => 0, 'width' => 0, 'height' => 0,
        'shipping_class_id' => 0, 'virtual' => 0, 'downloadable' => 0, 'downloads' => 0, 'download_limit' => 0, 'download_expiry' => 0,
    ];
    /**
     * 版面共用的文章類型：內容會出現在任何頁面，變更時清除全站。可用 ys_cache_global_post_types 增減。只放後台才會寫入的類型：訪客瀏覽或送出
     * 表單時寫入的（例如 MetForm 的 metform-entry）放進來，就會變成訪客清除全站。這些類型沒有給訪客看的頁面（打開是 404 或轉址），
     * 預載也依這份清單略過它們（YSCachePreload::contentTypes()）；篩選器加入的類型可能有自己的頁面，照常預載。
     */
    public const GLOBAL_POST_TYPES = [
        'custom_css', 'nav_menu_item', 'wp_block', 'wp_global_styles', 'wp_navigation', 'wp_template', 'wp_template_part',
        // 表單（Contact Form 7、WPForms、JetFormBuilder、Kadence、Mailchimp for WP、MetForm、Everest Forms、SureForms、Forminator）：
        // 欄位與設定印在每個放了這張表單的頁面裡。
        'wpcf7_contact_form', 'wpforms', 'jet-form-builder', 'kadence_form', 'mc4wp-form', 'metform-form', 'everest_form', 'sureforms_form',
        'forminator_forms', 'forminator_polls', 'forminator_quizzes',
        // 頁面產生器的頁首、頁尾、浮動按鈕、彈窗與列表範本：Elementor 與它的擴充（Header Footer、ElementsKit、Royal、Happy）、JetThemeCore／JetEngine、
        // Bricks（範本與字體）、Divi、Beaver Builder、Oxygen、Breakdance、Brizy、Avada（版面、共用元素、表單、圖示、彈出區塊與兩種投影片）。
        'elementor_library', 'elementor_component', 'elementor_snippet', 'elementor_font', 'elementor_icons',
        'e-floating-buttons', 'elementor-hf', 'elementskit_template', 'elementskit_content',
        'wpr_templates', 'wpr_mega_menu', 'ha_library', 'jet-theme-core', 'jet-engine', 'jet-popup', 'bricks_template', 'bricks_fonts',
        'et_pb_layout', 'et_template', 'et_header_layout', 'et_body_layout', 'et_footer_layout', 'et_code_snippet', 'et_theme_options',
        'fl-builder-template', 'fl-theme-layout', 'ct_template',
        'breakdance_template', 'breakdance_header', 'breakdance_footer', 'breakdance_block', 'brizy-layout', 'brizy-global-block',
        'fusion_tb_layout', 'fusion_tb_section', 'fusion_element', 'fusion_form', 'fusion_icons', 'awb_off_canvas', 'themefusion_elastic',
        // 佈景的頁首、頁尾與共用區塊：Blocksy（含商品頁籤與尺寸表）、Kadence、GeneratePress、Astra、OceanWP、Flatsome（blocks）。
        'ct_content_block', 'ct_product_tab', 'ct_size_guide', 'kadence_element', 'kadence_header', 'kadence_navigation', 'kadence_lottie', 'kadence_vector', 'gp_elements',
        'astra-advanced-hook', 'oceanwp_library', 'blocks',
        // WoodMart：共用區塊、版面、投影片、側欄、彈窗、浮動區塊，以及印在許多商品上的標籤、頁籤、尺寸表、變體連結、合購、折扣與到貨日。後台人員
        // 登入時它們算可公開瀏覽，訪客打開卻是 404，所以不能靠文章類型的登記判斷。
        'cms_block', 'woodmart_layout', 'woodmart_slide', 'woodmart_sidebar', 'wd_popup', 'wd_floating_block', 'wd_custom_label', 'wd_product_tabs',
        'woodmart_size_guide', 'woodmart_woo_lv', 'woodmart_woo_fbt', 'wd_woo_discounts', 'wd_woo_est_del',
        // 其他範本與規則：JetWooBuilder、JetThemeCore 的頁面範本、AnyWhere Elementor（範本、查詢與顯示條件）、Element Pack（佈景範本、自訂範本與
        // 大型選單）、Tier Pricing Table 套用到許多商品的價格規則、Rank Math 的結構化資料範本（以 SQL 直接讀，快取標籤看不出來）。
        'jet-woo-builder', 'jet-page-template', 'ae_global_templates', 'ae_preset_query', 'ae_preset_rule',
        'bdt-template-builder', 'bdt-custom-template', 'ep_megamenu_content', 'tpt-global-rule', 'rank_math_schema',
        // 彈窗、投影片與表格：Popup Maker、Spectra、MetaSlider、TablePress。
        'popup', 'popup_theme', 'spectra-popup', 'ml-slider', 'ml-slide', 'tablepress_table',
        // 印在每一頁的程式碼與追蹤事件：WPCode、PixelYourSite。
        'wpcode', 'pys_event',
    ];
    /** 沒有自己頁面的類型：變更時清除所屬文章。 */
    private const CHILD_POST_TYPES = [ 'attachment', 'product_variation' ];
    private const PRODUCT_PRICES = [ '_regular_price', '_sale_price', '_price' ];
    private const RENDERED_POST_META = [
        '_thumbnail_id', '_wp_attached_file', '_wp_attachment_image_alt',
        '_wp_attachment_metadata', ...self::PRODUCT_PRICES,
        '_product_image_gallery', '_product_attributes', '_wc_average_rating', '_wc_review_count',
        // 共用版面只寫欄位、不儲存文章的設定：範本與浮動按鈕顯示在哪些頁面（Elementor 的「設為全站」、Happy Addons），MetaSlider 的投影片設定與佈景。
        '_elementor_conditions', '_ha_display_cond', 'ml-slider_settings', 'metaslider_slideshow_theme',
        // PixelYourSite 的事件：內容、開關、觸發條件都是欄位，切換開關與批次操作不儲存文章。
        '_pys_event_data', '_pys_event_state', '_pys_event_triggers', '_pys_event_conditions',
        // Element Pack 的範本顯示在哪裡；Tier Pricing Table 在清單上停用或恢復一條價格規則。
        '_bdthemes_builder_template_conditions', '_tpt_is_suspended',
        // Bricks 只改範本的條件或類型時不儲存文章；Blocksy 的商品色塊由自己的按鈕儲存。
        '_bricks_template_settings', '_bricks_template_type', '_ct-woo-attributes-list', ...self::OWN_PAGE_META,
    ];
    /** 只影響自己那一頁的欄位：頁面範本、由 Bricks 或 WordPress 顯示、Greenshift 在文章存完之後另外送出的 CSS（共用區塊的 CSS 則影響全站）。 */
    private const OWN_PAGE_META = [ '_wp_page_template', '_bricks_editor_mode', '_gspb_post_css' ];
    /** Blocksy 的顯示設定，內容區塊清單上的開關與選單項目的彈出設定也只寫它。訪客瀏覽時 Blocksy 會補寫，所以只算後台人員的變更。 */
    private const BLOCKSY_META = 'blocksy_post_meta_options';
    /**
     * SEO 外掛印在頁首的欄位（文章與分類的 meta）：Rank Math 與 Yoast 的標題、描述、robots、canonical，加上 SEO_META_PREFIXES 的社群預覽。
     * 批次編輯與區塊編輯器的側欄只寫 meta，不經過文章儲存。外掛自己在 WP-Cron、前台渲染或分析時寫入的欄位（內部連結紀錄、自動抓的
     * OG 圖片、分數、焦點關鍵字）不列入，否則一般瀏覽也會清除。Yoast 的分類欄位存在選項裡，由分類編輯（edited_term）清除。
     */
    private const SEO_META = [
        'rank_math_title', 'rank_math_description', 'rank_math_robots', 'rank_math_advanced_robots', 'rank_math_canonical_url',
        '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_canonical',
    ];
    private const SEO_META_PREFIXES = '/^(?:rank_math_(?:facebook|twitter)_|_yoast_wpseo_(?:meta-robots-|opengraph-|twitter-))/';
    private const APPEARANCE_OPTIONS = [
        'blogdescription', 'blogname', 'category_base', 'date_format', 'home',
        'page_for_posts', 'page_on_front', 'permalink_structure', 'posts_per_page',
        'show_on_front', 'sidebars_widgets', 'site_icon', 'siteurl', 'sticky_posts', 'tag_base',
        'time_format', 'timezone_string', 'gmt_offset', 'WPLANG',
        // 表單外掛的共用設定：防垃圾欄位、驗證碼與樣式。開啟 Fluent Forms 的誘捕欄位後，舊頁面沒有那個欄位，送出會被拒絕。
        'wpcf7', 'wpforms_settings', '_fluentform_global_form_settings', '_fluentform_reCaptcha_details', '_fluentform_hCaptcha_details',
        '_fluentform_turnstile_details', 'jet_form_builder_settings__options-tab', 'jet_form_builder_settings__captcha-tab',
        // 區塊佈景主題的網站標誌（網站編輯器只存這個選項）。
        'site_logo',
        // 「設定 › 討論」裡改變已發佈頁面留言區的設定：頭像、誰可以留言、巢狀與分頁、排序、Cookie 勾選框、自動關閉舊文章的留言。
        // 只影響審核、通知與新文章預設值的設定不列入。
        'show_avatars', 'avatar_default', 'avatar_rating', 'comment_registration', 'require_name_email', 'thread_comments',
        'thread_comments_depth', 'page_comments', 'comments_per_page', 'default_comments_page', 'comment_order',
        'show_comments_cookies_opt_in', 'close_comments_for_old_posts', 'close_comments_days_old',
        // Rank Math 的「標題與 Meta」與「一般設定」：標題分隔符號與範本、robots 預設值、移除商品基底改變每一頁的標題、robots 或商品網址。
        // 設定頁、設定精靈與匯入工具都寫這兩個選項，一般瀏覽與 WP-Cron 不寫。網站地圖與即時索引的設定不影響頁面，不列入。
        'rank-math-options-titles', 'rank-math-options-general',
        // Royal Elementor Addons 的頁首、頁尾、範本與彈窗顯示在哪些頁面。
        'wpr_header_conditions', 'wpr_footer_conditions', 'wpr_archive_conditions', 'wpr_single_conditions', 'wpr_product_archive_conditions',
        'wpr_product_single_conditions', 'wpr_popup_conditions',
        // Avada 的整個佈景設定，以及沒有指定版面的頁面用哪些頁首、頁尾與範本。
        'fusion_options', 'fusion_tb_layout_default',
        // 不讓搜尋引擎索引（每一頁的 robots）與隱私權政策頁（頁尾與同意文字裡的連結）。
        'blog_public', 'wp_page_for_privacy_policy',
    ];
    /** 上面討論設定裡的核取方塊：WordPress 讀取時只看真假值（if ( get_option( … ) )），'0'、'' 與 null 在畫面上相同。 */
    private const CHECKBOX_OPTIONS = [
        'show_avatars', 'comment_registration', 'require_name_email', 'thread_comments', 'page_comments',
        'show_comments_cookies_opt_in', 'close_comments_for_old_posts',
    ];
    /**
     * 維護模式、即將推出與全站密碼外掛的設定：Elementor、LightStart、SeedProd、Maintenance（4.30 起與更早的版本）、Under Construction、
     * Minimal Coming Soon、CMP、WP Maintenance、Password Protected、My Private Site、Members。開關改變時，訪客看到的每一頁都換了。
     * 提前快取在 WordPress 載入前送出，不清除就會繼續把一般頁面送給訪客，所以關閉自動清除時也清（YSCacheEarly::observeChanges()）。
     */
    public const CLOSED_SITE_OPTIONS = [
        'elementor_maintenance_mode_mode', 'elementor_maintenance_mode_template_id', 'wpmm_settings', 'seedprod_settings', 'mtnc-options',
        'maintenance_options', 'ucp_options', 'signals_csmm_options', 'niteoCS_status', 'niteoCS_activation', 'wp_maintenance_active',
        'password_protected_status', 'jr_ps_settings', 'members_settings',
    ];
    /**
     * WooCommerce 影響商店頁面的設定：網址結構、稅金（含計稅依據的地址）與價格顯示、缺貨隱藏、商店公告；商品頁的評價、庫存文字、單位、
     * 加入購物車按鈕與預設圖片；商店與分類列表的欄列數、內容、預設排序與縮圖尺寸。從設定頁儲存時有 woocommerce_settings_saved，
     * 以 REST API 或 WP-CLI 只改一個設定時只有這份清單。
     */
    private const WOO_OPTIONS = [
        'woocommerce_permalinks', 'woocommerce_calc_taxes', 'woocommerce_prices_include_tax', 'woocommerce_tax_display_shop',
        'woocommerce_tax_based_on', 'woocommerce_default_country', 'woocommerce_store_postcode', 'woocommerce_store_city', 'woocommerce_price_display_suffix',
        'woocommerce_hide_out_of_stock_items', 'woocommerce_currency', 'woocommerce_currency_pos', 'woocommerce_price_num_decimals',
        'woocommerce_price_decimal_sep', 'woocommerce_price_thousand_sep', 'woocommerce_demo_store', 'woocommerce_demo_store_notice',
        'woocommerce_enable_reviews', 'woocommerce_enable_review_rating', 'woocommerce_review_rating_required',
        'woocommerce_review_rating_verification_label', 'woocommerce_review_rating_verification_required', 'woocommerce_manage_stock',
        'woocommerce_stock_format', 'woocommerce_notify_low_stock_amount', 'woocommerce_weight_unit', 'woocommerce_dimension_unit',
        'woocommerce_enable_ajax_add_to_cart', 'woocommerce_cart_redirect_after_add', 'woocommerce_placeholder_image',
        'woocommerce_catalog_columns', 'woocommerce_catalog_rows', 'woocommerce_shop_page_display', 'woocommerce_category_archive_display',
        'woocommerce_default_catalog_orderby', 'woocommerce_single_image_width', 'woocommerce_thumbnail_image_width', 'woocommerce_thumbnail_cropping',
        'woocommerce_thumbnail_cropping_custom_width', 'woocommerce_thumbnail_cropping_custom_height',
    ];
    /**
     * TranslatePress 會改變輸出的設定。翻譯過程中寫入的計數、紀錄與錯誤選項（trp_machine_translated_characters、
     * trp_machine_translation_settings、trp_db_stored_data 等）不列入，避免一般瀏覽觸發全站清除。
     */
    private const TRANSLATEPRESS_OPTIONS = [
        'trp_settings', 'trp_advanced_settings', 'trp_language_switcher_settings', 'trp_add_ons_settings', 'trp_ald_settings',
    ];
    /**
     * YS CART 的多溫層分區（ys_ec_cart_partition_capability）與多溫層外掛（ys_mt_policy_enabled）的開關：每一頁的購物車分區屬性與
     * 商品的溫層標籤都跟著換。兩個選項只在站方切換時寫入；外掛自己記的進度與世代（ys_mt_projection_revision 等）不列入。
     * 溫層改名、分類換溫層與標籤的顯示方式寫在 YS CART 自己的資料表，沒有事件（ys-cart#34）。外掛那時會換 ys_mt_payload_revision，但每次商品
     * 存檔後的背景重建也會換，不能當成訊號。
     */
    private const YS_CART_OPTIONS = [ 'ys_ec_cart_partition_capability', 'ys_mt_policy_enabled' ];
    /**
     * YS CART 每次改到商品或分類都換掉這個選項（網站地圖與商品清單的世代）。以貨號比對的匯入（3.0.5.1 是所有更新既有商品的匯入）、還原商品的
     * 舊版本與切換精選都不發商品事件，只有它知道。訂單扣回庫存也換它，所以還要看是哪一個請求（ysCartCatalogRequest()）。
     */
    private const YS_CART_CATALOG = 'ys_ec_product_sitemap_generation';
    /**
     * 其他外掛印在每一頁的設定：Google 代碼管理工具（GTM4WP）、WPCode 的頁首與頁尾、CAPTCHA 4WP、Chaty 的聯絡按鈕、Simple Cloudflare
     * Turnstile。只算後台人員的變更（editing()），這些外掛自己寫下的紀錄、統計、提示與測試不印在頁面上。
     */
    private const PLUGIN_OPTIONS = '/\A(?:gtm4wp-options\z|ihaf_insert_(?:header|footer|body)\z|c4wp_admin_options\z|cht_(?!(?:created_on|redirect|is_chatway_added)\z)'
        . '|chaty_(?!(?:views|intro_popup|contact_us_setting|show_signup_modal|update_message|next_signup_date|db_version)\z|(?:show|hide)_(?:review|upgrade)_box)'
        . '|cfturnstile_(?!(?:log|analytics|invalid_secret_notice|soft_tested|do_activation_redirect|uninstall_remove)\z))/';
    /**
     * 佈景與頁面產生器的全站設定：Greenshift、Blocksy、Stackable、WoodMart、Bricks 的顏色、字體、樣式、頁首、版面條件與自訂程式碼。與
     * PLUGIN_OPTIONS 相同，只算後台人員的變更：Bricks 的排程把 Instagram 的權杖換在同一個選項裡，Stackable 由訪客的請求補寫缺少的設定。
     * WoodMart 存檔後，下一個請求才刪掉舊的 CSS 檔、換成新檔名，所以另外看記著檔名的選項（-file-data）；-css-data 等其他選項在前台產生頁面時
     * 也會寫，不列入（本地字體的那一個除外：它是字體檔換了的唯一線索）。Blocksy 的其他設定由它重做 CSS 的動作知道（register()）。
     * 最後一行是 Avada 不經過「重設快取」（fusion_cache_reset_after）就生效的設定：多語網站各語言自己的一份（第一次有人瀏覽時由訪客的請求複製）、
     * 效能精靈關掉的元素、自訂側欄、重新整理 Adobe 字體與作品集的網址。
     */
    private const BUILDER_OPTIONS = '/\A(?:gspb_(?:global_settings|block_js)|greenshift_theme_options'
        . '|blocksy_(?:active_extensions|dynamic_sidebars_storage|preload_fonts_settings|ext_(?!demos_|white_label_)\w+)'
        . '|stackable_(?:global_(?!(?:color_scheme_generated_css|colors_native_compatibility|hide_\w+)\z)\w+|is_apply_body_to_html|dynamic_breakpoints'
        . '|use_v3_16_0_color_scheme_inheritance|disable_block_style_inheritance|block_(?:default|wide)_width|optimize_(?:inline_css|script_load)'
        . '|google_maps_api_key|v2_(?:frontend_compatibility|editor_compatibility(?:_usage)?))'
        . '|whb_[\w-]+|wd_layouts_conditions|xts-(?:woodmart-options|options-presets|local-google-fonts-css-data|(?!admin-custom-)[\w-]+-file-data)'
        . '|bricks_(?:global_(?:settings|classes|variables|elements|queries|pseudo_classes)|theme_styles|color_palette|components|breakpoints'
        . '|element_manager|font_face_rules|adobe_fonts|sidebars)'
        . '|fusion_(?:options_[a-z]{2,3}(?:[_-][\w-]+)?|builder_settings)|sbg_sidebars|avada_(?:adobe_fonts_refresh_time|permalinks))\z/';
    /**
     * 其他外掛以自己的方式存檔（AJAX、REST API、自己的表單）的設定：送到 options.php 的由 settingsPage() 知道，這些不經過那裡。與 PLUGIN_OPTIONS
     * 相同，只算後台人員的變更。只列印在訪客頁面上、而且不會隨瀏覽後台或背景工作一直改寫的選項：ShortPixel 把設定與處理進度存在同一個選項，
     * 所以不列。依序是 Crocoblock 各外掛、AnyWhere Elementor 與 Ele Custom Skin、Element Pack、Premium Addons、Login & Register Customizer、
     * Woo Discount Rules、Tier Pricing Table、商品色塊與會員點數、Site Kit、Rank Math 的追蹤碼與 Matomo、Cookie 橫幅與年齡確認、
     * CPT UI 與 Post Types Order、WP Armour（防垃圾訊息的欄位名稱，舊頁面送出的表單會被擋）、Really Simple Security 與 Smush（延遲載入的
     * 開關在主設定裡）、Read Meter 與 DearFlip。
     */
    private const OTHER_OPTIONS = '/\A(?:jet-(?:elements|tabs|blog|blocks|woo-builder|woo-product-gallery|engine-maps)-settings|jet_elements_cache_generation'
        . '|jet_woo_builder|jet_theme_core_settings|jet_(?:page_template|site)_conditions|jet_engine_(?:modules|glossaries_orders)|jet-engine-performance-tweaks|profile-builder'
        . '|aep_modules|ae_pro_(?:gmap_api|generic_theme)|ecs_(?:active_modules|style_templates_v1)'
        . '|element_pack_(?:active_modules|third_party_widget|elementor_extend|other_settings|api_settings)|ep_(?:custom_(?:css|js)(?:_2)?|excluded_pages)'
        . '|pa_(?:save_settings|saved_features|maps_save_settings|site_custom_cursor)|elementor_use_mini_cart_template'
        . '|xoo-el-(?:gl|sy|av)-options|xoo-easy-login-woocommerce-fields-options|xoo_aff_easy_login_woocommerce_fields'
        . '|woo-discount-config-v2|awdr_(?:advanced_option_config_v2|compatibility)|advanced_woo_discount_rules_load_version'
        . '|tpt_custom_table_columns|tiered_pricing_table\/features\/tier-labels\/labels|tier_pricing_table_quote_(?:global_settings|forms)|_tpt_role_tax_settings|woo_variation_swatches|wlr_settings'
        . '|googlesitekit_(?:active_modules|consent_mode|conversion_tracking|(?:analytics-4|tagmanager|adsense|ads|sign-in-with-google|reader-revenue-manager)_settings)'
        . '|rank_math_google_analytic_options|wp-piwik-(?:tracking|noscript)_code'
        . '|nsc_bar_(?:bannersettings_json(?:_[\w-]+)?|activate_banner|shortcode_link_show_banner_text|cookie_name_nb)'
        . '|age_gate_(?:restrictions|messages|advanced|content|appearance)'
        . '|cptui_(?:post_types|taxonomies)|cpto_options|wpa_(?:field_name|disable_jquery)|rsssl_options|wp-smush-(?:lazy_load|settings)'
        . '|bsf_rt_(?:general|read_time|progress_bar)_settings|_dflip_settings)\z/';
    /**
     * 沒有掛鉤的外掛存放內容的資料表（不含前綴）：Header Footer Code Manager、Insert PHP Code Snippet、JetEngine（自訂內容類型的資料；內容類型、
     * 查詢、詞彙表與動態表格的定義；內容之間的關聯）、YS Chat Widgets、YS CART 的品牌、Avada 的關鍵 CSS（一筆可以用在整類頁面）、
     * WP Loyalty Rules 的活動、獎勵與等級（顧客的點數在別的資料表），以及 WP Table Manager 的表格與圖表。它們直接寫入，只能從 SQL 知道
     *（tableWriting()）。
     */
    private const PLUGIN_TABLES = '/\A(?:hfcm_scripts|xyz_ips_short_code|jet_(?:cct|rel)_\w+|jet_(?:post_types|taxonomies)|ys_chat_widgets_settings|ys_ec_brands'
        . '|awb_critical_css|wlr_(?:earn_campaign|rewards|levels)|wptm_(?:tables|charts|styles|range_styles))\z/';
    /**
     * Rank Math 的轉址規則。只有設定頁存檔有掛鉤（rankMathRedirectSaved()）；清單上的啟用與還原、文章編輯頁的轉址與匯入都直接寫入
     *（tableWriting()），送出清除之前讀出剛生效的規則（rankMathRedirects()）。
     */
    private const RANK_MATH_REDIRECTS = 'rank_math_redirections';
    /** TranslatePress 進階設定「Load legacy SEO Pack」改載的舊版把分類法與文章類型的基底 slug 翻譯存在這裡（baseSlugsSaved()）。 */
    private const TRANSLATEPRESS_BASE_SLUGS = [ 'trp_taxonomy_slug_translation', 'trp_post_type_base_slug_translation' ];
    /** Polylang 的設定：網址的寫法、預設語言、偵測瀏覽器語言、翻譯哪些內容。新增、編輯或刪除語言是分類變更（termChanged()）。 */
    private const POLYLANG_OPTION = 'polylang';
    /** Polylang 的字串翻譯（網站標題、小工具、佈景的文字）：存在每個語言的 term meta。 */
    private const POLYLANG_STRINGS = '_pll_strings_translations';
    /** 庫存與銷量欄位：Woo CRUD 儲存只改這些欄位時（結帳扣庫存、庫存同步）交給庫存 hook，不當成內容變更。 */
    private const WOO_STOCK_PROPS = [ 'stock_quantity', 'stock_status', 'low_stock_amount', 'total_sales' ];
    /** 會改變引用頁面輸出的圖片 meta（檔案、尺寸、替代文字）：引用這張圖片的頁面都要清除。 */
    private const ATTACHMENT_FILE_META = [ '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_image_alt' ];
    /** 一次請求最多逐頁清除的網址數，超過就改為全站清除。 */
    private const MAX_URLS = 300;
    /** 不是後台人員觸發的整站清除（avadaReset()），全站清過之後隔這麼多秒才再清。 */
    private const RESET_SECONDS = 300;
    /** 一張圖片最多逐頁清除的引用文章或分類數，超過就改為全站清除。 */
    private const MAX_REFERENCES = 100;
    /** 預設計算上一篇／下一篇的文章類型（佈景在單篇文章與商品頁顯示）；其他類型以 ys_cache_purge_adjacent 開啟。 */
    private const ADJACENT_POST_TYPES = [ 'post', 'product' ];
    /**
     * 一次請求最多呼叫幾次 get_adjacent_post()（每次一個鄰居查詢；找到的文章另以 get_post() 讀取，同分類查詢每篇參考文章、每個
     * 分類法另有一次詞彙查詢，link-template.php:1889；合計仍有上限）。依 adjacentOrder() 的順序查（不限分類的兩端最先），用完時其餘
     * 的前後文章不清除，也不改為清除全站。
     */
    private const MAX_ADJACENT_LOOKUPS = 60;
    /** 一次請求最多補清幾個前後文章的網址（不含本身已在清除範圍的文章）；滿了就停止查詢，不改為清除全站。 */
    private const MAX_ADJACENT_URLS = 30;
    /** Fluent Forms 的 REST API 裡改變一張表單輸出的路徑：欄位、狀態、設定、自訂 CSS 與對話式版面。 */
    private const FLUENT_FORM_ROUTES = '~^/fluentform/v1/(?:forms/\d+(?:/convert)?|settings/\d+(?:/(?:general|customizer|store-conversational-design|save-preset))?)$~';
    /** Woo Discount Rules 後台 AJAX（wdr_ajax）中會改變規則的方法。 */
    private const DISCOUNT_RULE_METHODS = '/save|status|delete|duplicate|import|bulk/i';
    /**
     * TranslatePress SEO Pack 在 String Translation 的 slug 類型（AJAX 動作名稱的後綴）。後三個是進階設定「Load legacy SEO Pack」
     * 改載的舊版類型：舊版的分類 slug（term-slug）儲存時只改 term meta，不觸發任何 trp_update_*_slug。
     */
    private const SLUG_TRANSLATION_TYPES = [ 'postslug', 'term', 'taxonomy', 'post-type-base', 'other-slug', 'term-slug', 'taxonomy-slug', 'post-type-base-slug' ];

    private \Closure $invalidate;
    private ?\Closure $invalidatePages;
    private ?\Closure $tagged;
    private ?\Closure $alwaysPurge;
    private ?\Closure $ownAddress;
    private ?array $globalTypes = null;
    /** 立即算出的網址（變更前網址、已刪除文章、分類縮圖）。 */
    private array $urls = [];
    /** 其他外掛回報改變、有自己網址的內容（itemsChanged()）：網址 => true。它們也在 $urls 裡，這裡另外記下要找連到它們的頁面。 */
    private array $items = [];
    /** itemsChanged() 收到的商品編號 => true：其他頁面可能只印著它的購買按鈕，沒有連結。 */
    private array $buttons = [];
    /** 沒有自己頁面的內容：文章類型 => 改變的編號 => true（0 是分組等不屬於某一篇的改變）。 */
    private array $embedded = [];
    /** shutdown 時再計算網址的文章 ID（取得最終的網址與分類）。 */
    private array $posts = [];
    /** 文章 ID => 改變的種類（LINK、SHOWN 等的位元和）。 */
    private array $changes = [];
    /** 改變之前的固定網址與它的各語言網址：文章 ID => 網址 => true。 */
    private array $oldAddresses = [];
    /** 這次請求儲存過的文章或商品 ID => true，以及改了自訂欄位（名稱不以底線開頭）的文章 ID => true（見 changedTags()）。 */
    private array $edited = [];
    private array $customFields = [];
    /** 商品 ID => 這次請求第一次刪除 _price 之前的價格（postMetaDeleting()）。 */
    private array $pricesBefore = [];
    /** 有貨狀態改變的商品 ID => 是不是商品自己的狀態（false 是只有它的變體）。 */
    private array $availability = [];
    /** 關係有變動的 term_taxonomy_id => taxonomy。 */
    private array $terms = [];
    /**
     * 關係有變動的 term_taxonomy_id => [ 文章類型 => 文章 ]：計算分類連結時的全域 $post（見 withPost()）。存文章本身而不是 ID：
     * 同一次請求先移出分類再永久刪除時，shutdown 已經讀不到這篇文章。
     */
    private array $termPosts = [];
    private array $stockProducts = [];
    /** 商品 ID => 包含它的公開組合商品 ID（資料庫查詢結果，同一次請求只查一次）。 */
    private array $groupedParents = [];
    private array $deferredPriceWrites = [];
    /** 文章 ID => 是否被全站引用（資料庫查詢結果，同一次請求只查一次）。 */
    private array $siteWide = [];
    /** 已查過引用頁面的圖片 ID。 */
    private array $attachments = [];
    /** Woo CRUD 儲存前記下的變更欄位：商品或變體 ID => 欄位名稱。 */
    private array $wooChanges = [];
    /**
     * 分類變更前記下的固定網址：文章 ID => 網址（不是公開內容時為 null）。flush 時與目前的固定網址不同才清除，
     * 不算內容變更（是否為內容變更由 termRelationshipChanged() 決定）。
     */
    private array $termPermalinks = [];
    /**
     * 同時記下的各語言網址（TranslatePress）：舊版 SEO Pack 依文章「目前」的分類產生翻譯網址，換分類之後就算不出舊的翻譯網址。
     */
    private array $termTranslations = [];
    /** 這次請求已算過舊語言那一側的文章 ID（languageChanging()）。 */
    private array $languageMoves = [];
    /** 這次請求新增或正在刪除的詞彙 ID：新增時寫入、刪除時刪掉的 order 不是排序改變（見 termMetaChanged()）。 */
    private array $orderSkip = [];
    /** 上一篇／下一篇要重新計算的文章 ID => true（依標記順序）。 */
    private array $adjacent = [];
    /**
     * 變更前在上一篇／下一篇的位置：文章 ID => [ 'post' => 變更前的副本, 'terms' => [ 分類法 => 詞彙 ID ], 'language' => ?string ]；
     * 不符合條件時是 false。每篇文章每次請求只記第一次（見 adjacentCapture()）。
     */
    private array $adjacentBefore = [];
    /** 文章 ID => 這次請求第一次與 publish 有關的狀態轉換前的狀態。不是 publish 時，記下的副本不是請求開始時的已發佈位置。 */
    private array $adjacentStatus = [];
    /** 連結上顯示的內容改了、文章資料列卻看不出來的變更（精選圖片、含分類段的固定網址）：文章 ID => true。 */
    private array $adjacentShown = [];
    /** 文章類型 => 上一篇／下一篇限定同分類時用的分類法（ys_cache_adjacent_taxonomies 篩選後，同一次請求只算一次）。 */
    private array $navTaxonomies = [];
    /** 正在查詢的上一篇／下一篇：[ 參考文章 ID, 分類法或 null, 詞彙 ID ]；其他時候是 null，暫時篩選器據此判斷是否作用。 */
    private ?array $adjacentQuery = null;
    private bool $dirty = false;
    /** 清除全站的原因（YSCacheClears）：第一個要求清除全站的改變。 */
    private ?string $reason = null;
    /** 這次請求寫入過 Rank Math 的轉址規則。 */
    private bool $rankMathWritten = false;
    /** 要寫入外掛資料表（PLUGIN_TABLES）的 SQL 與清除的原因；還不知道有沒有改到東西（tableWritten()）。 */
    private ?string $tableQuery = null;
    private string $tableReason = '';
    private bool $flushed = false;

    /**
     * @param callable      $invalidate      清除全站：( string $reason )，$reason 是 YSCacheClears 記下的原因。
     * @param callable|null $invalidatePages 立即清除這些網址：( array $urls, bool $content )。$urls 為本站的絕對網址；
     *                                       $content 為 false 表示只有庫存變更，true 表示包含內容變更。回傳 false 表示沒有逐頁清除
     *                                       （關閉自動清除，或已改為清除全站），這時不再計算上一篇／下一篇；其他回傳值（含 void）照常計算。
     * @param callable|null $tagged          記下要找的快取標籤：( string[] $tags, string[] $embedded )，$embedded 是其中屬於沒有自己頁面的內容
     *                                       的。只在逐頁清除之後呼叫。回傳 true 表示它們印在大多數頁面上，要清全站。
     * @param callable|null $alwaysPurge     內容變更時永遠一併清除的本站路徑（回傳 string[]，庫存變更不加入）。
     * @param callable|null $ownAddress      其他外掛給的絕對網址換成網站本身的寫法，不是本站的頁面時回傳 null（( string $url ): ?string）。
     */
    public function __construct( callable $invalidate, ?callable $invalidatePages = null, ?callable $tagged = null, ?callable $alwaysPurge = null, ?callable $ownAddress = null ) {
        $this->invalidate = \Closure::fromCallable( $invalidate );
        $this->invalidatePages = $invalidatePages === null ? null : \Closure::fromCallable( $invalidatePages );
        $this->tagged = $tagged === null ? null : \Closure::fromCallable( $tagged );
        $this->alwaysPurge = $alwaysPurge === null ? null : \Closure::fromCallable( $alwaysPurge );
        $this->ownAddress = $ownAddress === null ? null : \Closure::fromCallable( $ownAddress );
    }

    public function register(): void {
        add_action( 'pre_post_update', [ $this, 'postUpdating' ], 10, 2 );
        add_action( 'wp_after_insert_post', [ $this, 'postSaved' ], 10, 4 );
        add_action( 'transition_post_status', [ $this, 'postStatusChanged' ], 10, 3 );
        add_action( 'before_delete_post', [ $this, 'postDeleting' ], 10, 2 );
        add_action( 'delete_attachment', [ $this, 'attachmentDeleting' ], 10, 2 );
        add_action( 'attachment_updated', [ $this, 'attachmentUpdated' ], 10, 3 );
        add_action( 'deleted_post', [ $this, 'postDeleting' ], 10, 2 );

        add_action( 'delete_post_meta', [ $this, 'postMetaDeleting' ], 10, 3 );
        add_action( 'added_post_meta', [ $this, 'postMetaAdded' ], 10, 4 );
        foreach ( [ 'updated_post_meta', 'deleted_post_meta' ] as $hook ) {
            add_action( $hook, [ $this, 'postMetaChanged' ], 10, 4 );
        }
        foreach ( [ 'created_term', 'delete_term' ] as $hook ) {
            add_action( $hook, [ $this, 'termChanged' ], 10, 3 );
        }
        add_action( 'edited_term', [ $this, 'termEdited' ], 10, 3 );
        // 在 WooCommerce（create_term 優先序 5 替新的商品分類與屬性詞彙寫入 order）之前記下新詞彙。
        add_action( 'create_term', [ $this, 'termCreating' ], 1, 1 );
        // 變更之前：固定網址含分類段（%category%、/product/%product_cat%/）時，換分類就換了網址，舊網址的副本也要清除。
        foreach ( [ 'add_term_relationship', 'delete_term_relationships' ] as $hook ) {
            add_action( $hook, [ $this, 'termRelationshipChanging' ], 10, 3 );
        }
        // 刪除分類時 WordPress 逐篇改指派分類，最後 delete_term 會清除全站：先標記，改指派期間不必逐篇計算固定網址。
        add_action( 'pre_delete_term', [ $this, 'termDeleting' ], 10, 2 );
        foreach ( [ 'added_term_relationship', 'deleted_term_relationships' ] as $hook ) {
            add_action( $hook, [ $this, 'termRelationshipChanged' ], 10, 3 );
        }
        foreach ( [ 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ] as $hook ) {
            add_action( $hook, [ $this, 'termMetaChanged' ], 10, 3 );
        }

        add_action( 'wp_insert_comment', [ $this, 'commentSaved' ], 10, 2 );
        add_action( 'edit_comment', [ $this, 'commentEdited' ] );
        add_action( 'transition_comment_status', [ $this, 'commentStatusChanged' ], 10, 3 );
        add_action( 'deleted_comment', [ $this, 'commentSaved' ], 10, 2 );

        foreach ( [ 'added_option', 'deleted_option' ] as $hook ) {
            add_action( $hook, [ $this, 'optionChanged' ] );
        }
        add_action( 'updated_option', [ $this, 'optionUpdated' ], 10, 3 );
        foreach ( self::TRANSLATEPRESS_BASE_SLUGS as $option ) {
            add_action( 'add_option_' . $option, [ $this, 'mark' ], 10, 0 );
            add_action( 'update_option_' . $option, [ $this, 'baseSlugsSaved' ], 10, 3 );
        }
        foreach ( [ 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock', 'woocommerce_updated_product_stock' ] as $hook ) {
            add_action( $hook, [ $this, 'wooQuantityChanged' ] );
        }
        foreach ( [ 'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status' ] as $hook ) {
            add_action( $hook, [ $this, 'wooAvailabilityChanged' ] );
        }
        add_action( 'woocommerce_updated_product_price', [ $this, 'wooParentPricesSynced' ] );
        // Woo CRUD 只改 meta 時（REST API、CSV 匯入）不會呼叫 wp_update_post()，文章 hook 不會觸發。
        add_action( 'woocommerce_before_product_object_save', [ $this, 'wooProductSaving' ] );
        foreach ( [ 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_update_product_variation' ] as $hook ) {
            add_action( $hook, [ $this, 'wooProductSaved' ] );
        }
        add_action( 'ys_ec_product_saved', [ $this, 'ysCartProductSaved' ], 10, 3 );
        foreach ( [
            'switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'wp_update_nav_menu_item',
            'wp_delete_nav_menu', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete',
            'ys_tp_settings_saved', 'trp_save_editor_translations_regular_strings',
            'trp_save_editor_translations_gettext_strings', 'ys_cache_content_changed', 'wpcf7_after_save',
            // Fluent Forms 的表單在自己的資料表：編輯器與設定頁以 AJAX 儲存、刪除表單（其他變更見 fluentFormsRequest()）。
            'fluentform/before_updating_form', 'fluentform/after_save_form_settings', 'fluentform/after_form_delete',
            // TranslatePress SEO Pack 改了 slug 翻譯：翻譯網址換了，舊網址的副本要清掉（Other Slugs 的類型名稱是 other-slug）。
            'trp_update_post_slug', 'trp_update_term_slug', 'trp_update_taxonomy_slug', 'trp_update_post-type-base_slug',
            'trp_update_other-slug_slug',
            'ys_ec_product_deleted', 'ys_ec_product_auto_published',
            'ys_ec_product_auto_unpublished', 'ys_ec_category_saved', 'ys_ec_category_deleted',
            // YS CART 的折扣、優惠券、加購活動與會員等級存檔或刪除：商品卡片的活動標籤與折扣表印在公開頁面上。全域頁籤印在每個商品頁上。
            'ys_ec_active_discounts_cache_invalidate', 'ys_ec_global_tabs_saved',
            'advanced_woo_discount_rules_after_save_rule', 'advanced_woo_discount_rules_after_delete_rule',
            'advanced_woo_discount_rules_after_delete_rules', 'elementor/core/files/clear_cache',
            // Autoptimize 清掉自己合併出來的 CSS 與 JS（儲存設定、工具列、WP-CLI、更新）：存下的頁面引用的正是那些檔案。
            'autoptimize_action_cachepurged',
            // Bricks 在 WP-Cron 裡重建全部 CSS 檔（更新佈景、改了元件之後）。
            'bricks_regenerate_css_files',
            // ConveyThis 後台改了翻譯：它以 WP-Cron 檢查（最多每 5 分鐘通知一次，有人接這個動作才檢查），翻譯頁要重新產生。
            'conveythis_translations_changed',
            // WooCommerce 設定頁儲存、商品拖曳排序（直接改 menu_order，不經文章 hook）。
            'woocommerce_settings_saved', 'woocommerce_after_product_ordering', 'woocommerce_after_single_product_ordering',
            // 商品屬性改名稱、slug 或彙整設定與刪除（直接改 WooCommerce 的資料表與 term_taxonomy）；後台拖曳排序商品分類。新增的屬性
            // 還沒有值與商品，之後指派時由分類關係清除。
            'woocommerce_attribute_updated', 'woocommerce_attribute_deleted', 'woocommerce_after_set_term_order',
            // 稅率存在自己的資料表：REST API（含 wp wc tax）的變更，以及匯入完成（稅率 CSV、WordPress 匯入工具）。後台的稅率表見
            // taxRatesRequest()。不用 woocommerce_tax_rate_added／updated：WooCommerce Tax、TaxJar 等自動計稅外掛在顧客的購物車算稅時
            // 就會新增或更新稅率，每個新地址都會清除全站。
            'woocommerce_rest_insert_tax', 'woocommerce_rest_delete_tax', 'import_end',
            // 拖曳排序文章與分類（Post Types Order、Taxonomy Terms Order）：直接改 menu_order 與 term_order，不經過文章與分類的掛鉤。
            'PTO/order_update_complete', 'tto/update-order',
            // 程式碼片段存在自己的資料表（Code Snippets）或檔案（FluentSnippets，切換開關也是 updated），可能改變任何一頁。
            'code_snippets/create_snippet', 'code_snippets/update_snippet', 'code_snippets/trash_snippet', 'code_snippets/delete_snippet',
            'code_snippets/activate_snippet', 'code_snippets/activate_snippets', 'code_snippets/deactivate_snippet',
            'fluent_snippets/snippet_created', 'fluent_snippets/snippet_updated', 'fluent_snippets/snippet_deleted',
            // Disable Comments 改了設定（通知頁面快取的掛鉤）；WP Table Builder 的表格由短碼印出，看不出放在哪些頁面。
            'disable_comments_purge_caches', 'wptb_after_table_save',
            // Slider Revolution 存檔後看不出投影片放在哪裡，或放在共用的範本裡（知道是哪幾頁時見 sliderPages()）。
            'revslider_purge_all',
        ] as $hook ) {
            add_action( $hook, [ $this, 'mark' ], 10, 0 );
        }
        // Avada 重設自己的快取（打開或儲存它的選項頁、以前台編輯器儲存、更新）也刪掉合併出來的 CSS 與 JS；舊版是後面那個動作。
        foreach ( [ 'fusion_cache_reset_after', 'avada_clear_dynamic_css_cache' ] as $hook ) {
            add_action( $hook, [ $this, 'avadaReset' ], 10, 0 );
        }
        // Avada 的外掛更新後，第一個請求在載入時就重設，比這裡早。
        if ( did_action( 'fusion_cache_reset_after' ) ) {
            $this->mark( 'fusion_cache_reset_after' );
        }
        // 只算後台人員的（markByEditor()）：Blocksy 重做自己的 CSS（啟用擴充、換字體、主選單的彈出設定、重設外觀），佈景更新後前台的每個請求也會重做，
        // 直到有人進後台；Bricks 後台的按鈕刪掉全部 CSS 檔再一個一個產生，途中產生的頁面沒有還沒做好的樣式；JetEngine 的選項頁（公司資料、頁首與
        // 頁尾的文字），前台表單也能寫入。
        foreach ( [
            'blocksy:dynamic-css:refresh-caches', 'wp_ajax_bricks_regenerate_css_file', 'wp_ajax_bricks_regenerate_bricks_css_files',
            'jet-engine/options-pages/updated',
        ] as $hook ) {
            add_action( $hook, [ $this, 'markByEditor' ], 1, 0 );
        }
        // 給其他外掛用：清除指定的頁面，以及它們自己資料表裡、有自己網址的內容改變。整站的改變用上面的 ys_cache_content_changed。
        add_action( 'ys_cache_purge_urls', [ $this, 'urlsGiven' ] );
        add_action( 'ys_cache_item_changed', [ $this, 'itemsChanged' ], 10, 2 );
        add_action( 'revslider_purge_posts', [ $this, 'sliderPages' ] );
        // Premium Addons 儲存小工具清單時一定刪掉合併的 CSS 與 JS。值沒變就沒有 updated_option，這個篩選器每次都有。
        add_filter( 'pre_update_option_pa_save_settings', [ $this, 'assetsDeleted' ] );
        // 轉址規則：Rank Math 與 Redirection。
        add_action( 'rank_math/redirection/saved', [ $this, 'rankMathRedirectSaved' ], 10, 2 );
        // Rank Math Pro 依排程啟用：ALTERNATE_WP_CRON 在瀏覽前台的請求裡執行排程，那裡不接下面的 query 篩選器。
        add_action( 'rank_math/redirections/scheduled_activate', [ $this, 'rankMathScheduled' ], 10, 0 );
        add_action( 'redirection_redirect_updated', [ $this, 'redirectionSaved' ], 10, 2 );
        add_action( 'redirection_redirect_enabled', [ $this, 'redirectionEnabled' ] );
        // 每個查詢都會經過這個篩選器：瀏覽前台的請求不接。主機可能以 GET 呼叫 wp-cron.php。最後才執行：看到的就是要執行的 SQL。
        if ( self::editRequest() || wp_doing_cron() ) {
            add_filter( 'query', [ $this, 'tableWriting' ], PHP_INT_MAX );
        }
        add_filter( 'rest_request_after_callbacks', [ $this, 'fluentFormsRequest' ], 10, 3 );
        // 在 WooCommerce 的處理器之前執行（處理器最後會 wp_die()，shutdown 的清除照常送出）。
        add_action( 'wp_ajax_woocommerce_tax_rates_save_changes', [ $this, 'taxRatesRequest' ], 1, 0 );
        // 狀態工具：後台是前者，REST API 與 WP-CLI（wp wc tool run）是後者。
        foreach ( [ 'woocommerce_system_status_tool_executed', 'woocommerce_rest_insert_system_status_tool' ] as $hook ) {
            add_action( $hook, [ $this, 'statusToolExecuted' ] );
        }
        // Woo Discount Rules 可以只切換規則狀態而不觸發儲存 hook，從後台 AJAX 請求判斷。
        add_action( 'admin_init', [ $this, 'discountRulesRequest' ], 10, 0 );
        // 在 PixelYourSite 的處理器（優先序 11）之前：它存完就轉址。
        add_action( 'admin_init', [ $this, 'pixelYourSiteRequest' ], 10, 0 );
        // ACF 選項頁（優先序 20：ACF 存完值之後）：選項頁常放頁首、頁尾與全站橫幅，不走文章 hook。
        add_action( 'acf/save_post', [ $this, 'acfSaved' ], 20, 1 );
        // SEO Pack 清空 slug 翻譯時刪掉資料後就略過 trp_update_*_slug，String Translation 的刪除鈕也沒有任何掛鉤：
        // 從它的 AJAX 請求判斷（在它的處理器之前執行，處理器最後會 wp_die()，shutdown 的清除照常送出）。
        foreach ( self::SLUG_TRANSLATION_TYPES as $type ) {
            add_action( 'wp_ajax_trp_save_translations_' . $type, [ $this, 'slugTranslationRequest' ], 1, 0 );
            add_action( 'wp_ajax_trp_string_translation_delete_' . $type, [ $this, 'slugTranslationRequest' ], 1, 0 );
        }

        // 等這次請求寫完分類、meta 與設定後才送出。
        add_action( 'shutdown', [ $this, 'flush' ], PHP_INT_MAX );
    }

    /** 要求清除全站。$what 是改了什麼（選項名稱、文章類型與編號……），與正在執行的掛鉤一起記成原因。 */
    public function mark( string $what = '' ): void {
        $this->dirty = true;
        $this->reason ??= class_exists( YSCacheClears::class ) ? YSCacheClears::hook( $what ) : '';
    }

    /** 訪客的請求也會觸發的動作：後台人員觸發的才清除全站。 */
    public function markByEditor(): void {
        if ( self::editing() ) {
            $this->mark();
        }
    }

    /**
     * Avada 重設了自己的快取，存下的頁面引用的 CSS 與 JS 已經刪掉：清除全站。以 AJAX 動作 fusion_reset_all_caches 重設、又不是後台人員叫的，全站在
     * RESET_SECONDS 內清過就不馬上再清，合併成一次，排在滿這段時間的時候：反覆重設時，網站才不會一直沒有快取。
     */
    public function avadaReset(): void {
        if ( ( doing_action( 'wp_ajax_nopriv_fusion_reset_all_caches' ) || doing_action( 'wp_ajax_fusion_reset_all_caches' ) ) && ! self::editing()
            && class_exists( YSCacheClears::class ) && is_callable( [ YSCacheEnhancePurge::class, 'owe' ] ) ) {
            // 時鐘往回調過時，紀錄裡有「未來」的時間：不算。
            $cleared = array_filter( array_column( YSCacheClears::recent(), 'last' ), static fn ( $at ): bool => $at <= time() );
            $wait = max( [ 0, ...$cleared ] ) + self::RESET_SECONDS - time();
            if ( $wait > 0 ) {
                YSCacheEnhancePurge::owe( $wait );
                return;
            }
        }
        $this->mark();
    }

    public function flush(): void {
        $this->tableWritten();
        if ( $this->rankMathWritten && ! $this->globalPending() ) {
            $this->rankMathRedirects();
        }
        if ( $this->flushed || ( ! $this->dirty && ! $this->urls && ! $this->posts && ! $this->terms
            && ! $this->stockProducts && ! $this->deferredPriceWrites ) ) {
            return;
        }
        $this->flushed = true;
        if ( $this->globalPending() ) {
            ( $this->invalidate )( $this->reason ?? 'many' );
            return;
        }
        // 第二個參數告訴回呼這批網址是否包含庫存以外的內容變更（只能整站清除的層需要改清全站）。
        $content = $this->urls || $this->posts || $this->terms || $this->deferredPriceWrites;
        $urls = $this->pageUrls();
        if ( $urls === [] ) {
            return;
        }
        if ( $this->invalidatePages === null || count( $urls ) > self::MAX_URLS ) {
            ( $this->invalidate )( 'many' );
            return;
        }
        // 先送本身的網址。回呼回傳 false 表示沒有逐頁清除（關閉自動清除，或已改為清除全站），前後文章不必再算。
        $start = time();
        if ( ( $this->invalidatePages )( $urls, $content ) === false ) {
            return;
        }
        // 其他顯示這些內容的頁面交給排程查找。出錯時不影響已經送出的清除與前後篇。
        $everywhere = false;
        try {
            $tags = $this->tagged === null ? [] : $this->changedTags();
            $everywhere = $tags !== [] && ( $this->tagged )( $tags, $this->embeddedTags() ) === true;
            // 到這裡才算處理完：頁面清了，連到它的頁面也排入了。同步程式再寫入同樣的庫存時不必再清（ysCartProductSaved()）。
            if ( ! $everywhere && $this->buttons && is_callable( [ YSCacheSettingsRepo::class, 'noteItems' ] ) ) {
                YSCacheSettingsRepo::noteItems( array_filter( array_keys( $this->buttons ), [ $this, 'clearsProduct' ] ), $start );
            }
        } catch ( \Throwable $failure ) {
            // 這些頁面等自己的快取到期。
        }
        if ( $everywhere ) {
            ( $this->invalidate )( 'everywhere ' . implode( ' ', array_keys( $this->embedded ) ) );
            return;
        }
        // 上一篇／下一篇另送一批：不佔本身網址的 MAX_URLS 名額，排在本身的網址之後，也不會因此改為清除全站。
        $neighbours = $this->adjacentUrls( $urls );
        if ( $neighbours !== [] ) {
            ( $this->invalidatePages )( $neighbours, true );
        }
    }

    /**
     * 已確定清除全站：明確要求，或變更的文章多到不必逐篇計算（每篇文章至少有自己的網址，批次編輯、匯入直接清除全站）。
     * 這時也不必再查詢個別引用。
     */
    private function globalPending(): bool {
        return $this->dirty || count( $this->posts ) + count( $this->deferredPriceWrites ) > self::MAX_URLS;
    }

    /** 彙整這次請求要清除的網址（去除重複、保留順序）。 */
    private function pageUrls(): array {
        // 庫存寫入期間的價格變更若沒有 Woo 衍生價格同步訊號，視為實際改價。
        foreach ( array_keys( $this->deferredPriceWrites ) as $productId ) {
            $this->posts[ $productId ] = true;
            $this->noteChange( $productId, self::PRICE );
        }
        $urls = array_keys( $this->urls );
        foreach ( array_keys( $this->posts ) as $postId ) {
            $post = get_post( $postId );
            if ( $post instanceof \WP_Post ) {
                foreach ( self::postUrls( $post ) as $url ) {
                    $urls[] = $url;
                }
            }
        }
        // 換分類前的固定網址與它當時的各語言網址：與現在的不同（固定網址含分類段）才清除；相同時已在上面的網址裡。
        foreach ( $this->termPermalinks as $postId => $before ) {
            if ( is_string( $before ) && get_permalink( (int) $postId ) !== $before ) {
                $addresses = [ $before, ...( $this->termTranslations[ $postId ] ?? [] ) ];
                array_push( $urls, ...$addresses );
                $this->noteChange( (int) $postId, self::LINK );
                $this->oldAddresses[ (int) $postId ] = ( $this->oldAddresses[ (int) $postId ] ?? [] ) + array_fill_keys( $addresses, true );
                // 前後文章連到它的網址也換了（見 adjacentGroups()）。
                $this->adjacentShown[ (int) $postId ] = true;
                $this->adjacent[ (int) $postId ] ??= true;
            }
        }
        foreach ( $this->terms as $termTaxonomyId => $taxonomy ) {
            $term = get_term_by( 'term_taxonomy_id', $termTaxonomyId, $taxonomy );
            if ( ! $term instanceof \WP_Term ) {
                continue;
            }
            // 加入或移出這個分類的文章（每個文章類型一篇）當作全域 $post：與 postUrls() 相同，分類連結才放在那個文章類型底下。
            foreach ( $this->termPosts[ $termTaxonomyId ] ?? [ null ] as $post ) {
                foreach ( self::withPost( $post instanceof \WP_Post ? $post : null, static fn (): array => self::termUrls( $term ) ) as $url ) {
                    $urls[] = $url;
                }
            }
        }
        if ( $this->stockProducts ) {
            foreach ( $this->wooStockUrls() as $url ) {
                $urls[] = $url;
            }
        }
        // 這次有文章、分類或網址的內容變更時，加入「永遠清除」的路徑（純庫存變更不加入）；照舊計入 MAX_URLS 上限。
        $content = (bool) ( $this->urls || $this->posts || $this->terms );
        if ( $content && $urls !== [] ) {
            foreach ( $this->alwaysPurgeUrls() as $url ) {
                $urls[] = $url;
            }
        }
        return self::unique( $urls );
    }

    /** do_action( 'ys_cache_purge_urls', $urls )：只清除這些頁面（一個網址或一組，寫法見 givenUrls()）。 */
    public function urlsGiven( $urls = [] ): void {
        $this->addUrls( $this->givenUrls( $urls ) );
    }

    /**
     * do_action( 'ys_cache_item_changed', $urls, $ids )：外掛存在自己的資料表、有自己網址的內容改變了（一個網址或一組）。清除它的頁面，再找出
     * 連到它的其他頁面（YSCacheTags 記下的連結），與文章改標題時相同。$ids 是商品的編號（一個或一組，可以不給；網址仍要給）：另外找出印著
     * 它的購買按鈕（data-product-id）的頁面，這種按鈕不一定有連結。
     */
    public function itemsChanged( $urls = [], $ids = [] ): void {
        $urls = $this->givenUrls( $urls );
        $this->addUrls( $urls );
        $this->items += array_fill_keys( $urls, true );
        foreach ( is_array( $ids ) ? $ids : [ $ids ] as $id ) {
            if ( is_numeric( $id ) && (int) $id > 0 ) {
                $this->buttons[ (int) $id ] = true;
            }
        }
    }

    /** Slider Revolution 儲存或刪除投影片後，自己找出放了它的文章（一組編號，最多 100 篇），通知快取外掛清除。 */
    public function sliderPages( $ids = [] ): void {
        foreach ( (array) $ids as $id ) {
            $post = is_numeric( $id ) && (int) $id > 0 ? get_post( (int) $id ) : null;
            if ( $post instanceof \WP_Post && $this->publicPost( $post ) ) {
                $this->postChanged( $post, 0 );
            }
        }
    }

    /**
     * 其他外掛給的網址換成本站的絕對網址。收完整網址與路徑（/models/）；查詢字串與片段去掉，同一個路徑的各種參數本來就一起清除。重複的
     * 斜線只留一個（home_url( '/' ) . '/models/' 很常見），少了的結尾斜線照網站的固定網址補上（檔名除外），都與 WordPress 的轉址相同：
     * 主機層與 CDN 以完整網址清除。看不懂的與別的網站的略過，不計入 MAX_URLS。
     *
     * @return string[]
     */
    private function givenUrls( $given ): array {
        $urls = [];
        foreach ( is_array( $given ) ? $given : [ $given ] as $url ) {
            if ( is_string( $url ) && preg_match( '~\A(?|(https?://[^/?#]+)((?:/[^?#]*)?)|()(/(?!/)[^?#]*))~i', trim( $url ), $part ) === 1 ) {
                $path = (string) preg_replace( '~/{2,}~', '/', $part[2] === '' ? '/' : $part[2] );
                if ( preg_match( '~/[^/.]+\z~', $path ) === 1 && isset( $GLOBALS['wp_rewrite'] ) ) {
                    $slashed = user_trailingslashit( $path );
                    $path = is_string( $slashed ) ? $slashed : $path; // 掛在這個篩選器上的外掛可能忘了回傳。
                }
                $urls[] = $part[1] . self::encodedPath( $path );
            }
        }
        $urls = self::siteUrls( $urls );
        return $this->ownAddress === null ? $urls : array_values( array_filter( array_map( $this->ownAddress, $urls ) ) );
    }

    /** 「永遠清除」設定的路徑。 */
    private function alwaysPurgeUrls(): array {
        $paths = $this->alwaysPurge === null ? [] : ( $this->alwaysPurge )();
        return is_array( $paths ) ? self::siteUrls( $paths ) : [];
    }

    /**
     * 把本站路徑換成本站絕對網址（比照 YSCache::siteBase()，避免翻譯外掛改寫 home_url() 造成雙重前綴），完整網址照舊。WordPress 裝在
     * 子目錄時，路徑（都已經過 encodedPath()）帶不帶子目錄都可以。
     */
    private static function siteUrls( array $paths ): array {
        if ( $paths === [] ) {
            return [];
        }
        $request = wp_parse_url( home_url( '/' ) );
        $home = function_exists( 'get_option' ) ? (string) get_option( 'home', '' ) : '';
        $site = $home !== '' ? wp_parse_url( rtrim( $home, '/' ) . '/' ) : $request;
        if ( ! is_array( $site ) || empty( $site['scheme'] ) || empty( $site['host'] ) ) {
            return [];
        }
        if ( is_array( $request ) && isset( $request['scheme'], $request['host'] ) && strcasecmp( $request['host'], $site['host'] ) === 0 ) {
            $site['scheme'] = $request['scheme'];
        }
        $defaultPort = strtolower( (string) $site['scheme'] ) === 'https' ? 443 : 80;
        $authority = $site['scheme'] . '://' . $site['host'];
        if ( isset( $site['port'] ) && (int) $site['port'] !== $defaultPort ) {
            $authority .= ':' . (int) $site['port'];
        }
        $base = self::encodedPath( rtrim( $site['path'] ?? '', '/' ) );
        $urls = [];
        foreach ( $paths as $entry ) {
            if ( ! is_string( $entry ) ) {
                continue;
            }
            $entry = trim( $entry );
            if ( $entry === '' ) {
                continue;
            }
            if ( str_starts_with( $entry, '/' ) ) {
                $urls[] = $authority . ( str_starts_with( $entry . '/', $base . '/' ) ? '' : $base ) . $entry;
            } elseif ( preg_match( '~\Ahttps?://~i', $entry ) ) {
                $urls[] = $entry;
            }
        }
        return $urls;
    }

    private function noteChange( int $id, int $what ): void {
        $this->changes[ $id ] = ( $this->changes[ $id ] ?? 0 ) | $what;
    }

    /** 網址即將改變或消失：記下目前的網址，其他頁面的連結指向的是它。 */
    private function noteAddress( \WP_Post $post ): void {
        if ( $this->tagged !== null && ! $this->globalPending() ) {
            foreach ( self::addresses( [ $post ] ) as $addresses ) {
                $this->oldAddresses[ (int) $post->ID ] = ( $this->oldAddresses[ (int) $post->ID ] ?? [] ) + array_fill_keys( $addresses, true );
            }
        }
    }

    /**
     * 這些內容的網址，加上 TranslatePress 各語言的網址：文章 ID => 網址。
     *
     * @param \WP_Post[] $posts
     * @return array<int,string[]>
     */
    private static function addresses( array $posts ): array {
        $links = [];
        foreach ( $posts as $post ) {
            $link = get_permalink( $post );
            if ( is_string( $link ) && $link !== '' ) {
                $links[ (int) $post->ID ] = $link;
            }
        }
        $translated = class_exists( YSCacheIntegrations::class ) ? YSCacheIntegrations::translatedUrls( array_values( $links ) ) : [];
        return array_map( static fn ( string $link ): array => [ $link, ...( $translated[ $link ] ?? [] ) ], $links );
    }

    /**
     * 這次請求的變更換成快取標籤（YSCacheTags）：其他頁面顯示了哪些內容、連到哪裡、列出哪一類清單時要更新。
     *
     * @return string[]
     */
    private function changedTags(): array {
        // 有貨狀態：換了按鈕與庫存文字。商店設定隱藏缺貨商品時，賣完的商品從顯示它的頁面消失（顧客下單就會發生，不更新其他清單），恢復
        // 有貨時才可能新出現在清單裡；變體缺貨只讓價格區間改變（不含缺貨的變體）。
        // 庫存數量只更新商品自己的頁面：放了整個商品（[product_page]）的其他頁面也印出數量，但每筆訂單都會變，等到期。
        $hidden = get_option( 'woocommerce_hide_out_of_stock_items' ) === 'yes';
        foreach ( $this->availability as $productId => $own ) {
            $what = $own ? self::STOCK : ( $hidden ? self::PRICE : 0 );
            if ( $own && $hidden ) {
                $what = self::SHOWN | ( get_post_meta( $productId, '_stock_status', true ) === 'outofstock' ? 0 : self::LISTED );
            }
            // Polylang for WooCommerce：翻譯的商品共用庫存。
            $translations = class_exists( YSCacheIntegrations::class ) ? YSCacheIntegrations::polylangTranslations( $productId ) : [];
            foreach ( [ $productId, ...$translations ] as $id ) {
                $this->noteChange( $id, $what );
            }
        }
        // 佈景可能把自訂欄位印在卡片上。只算同一次請求也儲存了那篇內容的：瀏覽計數等外掛在訪客瀏覽時寫入的不算。
        foreach ( array_keys( array_intersect_key( $this->customFields, $this->edited ) ) as $id ) {
            $this->noteChange( $id, self::SHOWN );
        }
        foreach ( $this->pricesBefore as $id => $prices ) {
            $post = self::prices( $id ) === $prices ? null : get_post( $id );
            if ( $post instanceof \WP_Post && $this->publicPost( $post ) ) {
                $this->postChanged( $post, self::PRICE );
            }
        }
        $posts = [];
        foreach ( array_keys( array_filter( $this->changes ) ) as $id ) {
            $post = get_post( $id );
            if ( $post instanceof \WP_Post && $this->publicPost( $post ) ) {
                $posts[ $id ] = $post;
            }
        }
        $isProduct = static fn ( int $id ): bool => isset( $posts[ $id ] ) && $posts[ $id ]->post_type === 'product';
        // 只有兩種改變要從連結找：標題、網址或公開與否，以及商品卡片的價格與圖片（WooCommerce 的小工具把 HTML 存進物件快取，產生頁面時
        // 看不出顯示了哪些商品，只有連結與價格看得出來）。
        $addresses = self::addresses( array_filter( $posts, fn ( \WP_Post $post ): bool => (bool) ( $this->changes[ (int) $post->ID ]
            & ( $post->post_type === 'product' ? self::LINK | self::SHOWN | self::PRICE | self::STOCK : self::LINK ) ) ) );
        $tags = [];
        foreach ( array_filter( $this->changes ) as $id => $what ) {
            if ( $what & ( self::LINK | self::SHOWN ) ) {
                array_push( $tags, ...YSCacheTags::shownTags( $id ) );
            }
            if ( $what & self::CONTENT ) {
                array_push( $tags, ...YSCacheTags::shownTags( $id, 'c' ) );
            }
            if ( $what & ( self::PRICE | self::STOCK ) ) {
                array_push( $tags, ...YSCacheTags::shownTags( $id, 'p' ) );
            }
            $old = $what & self::LINK ? array_map( 'strval', array_keys( $this->oldAddresses[ $id ] ?? [] ) ) : [];
            foreach ( [ ...( $addresses[ $id ] ?? [] ), ...$old ] as $url ) {
                array_push( $tags, ...YSCacheTags::linkTags( $url, ! ( $what & self::LINK ) ) );
            }
            if ( $what & self::LISTED && isset( $posts[ $id ] ) ) {
                array_push( $tags, ...YSCacheTags::listTags( $posts[ $id ] ) );
            }
            if ( $what & ( self::PRICE | self::LISTED ) && $isProduct( $id ) ) {
                $tags[] = '$product';
            }
        }
        $items = array_map( 'strval', array_keys( $this->items ) );
        $translated = $items !== [] && class_exists( YSCacheIntegrations::class ) ? YSCacheIntegrations::translatedUrls( $items ) : [];
        foreach ( [ ...$items, ...array_merge( ...array_values( $translated ) ) ] as $url ) {
            array_push( $tags, ...YSCacheTags::linkTags( $url ) );
        }
        foreach ( array_keys( $this->buttons ) as $id ) {
            array_push( $tags, ...YSCacheTags::shownTags( $id, 'p' ) );
        }
        return array_values( array_unique( [ ...$tags, ...$this->embeddedTags() ] ) );
    }

    /** 沒有自己頁面的內容的標籤：類型，以及改變的每一篇。 */
    private function embeddedTags(): array {
        $tags = [];
        foreach ( $this->embedded as $type => $ids ) {
            $tags[] = YSCacheTags::embeddedTag( (string) $type );
            foreach ( array_slice( array_keys( array_diff_key( $ids, [ 0 => true ] ) ), 0, self::MAX_URLS ) as $id ) {
                array_push( $tags, ...YSCacheTags::shownTags( $id ) );
            }
        }
        return $tags;
    }

    private static function unique( array $urls ): array {
        $unique = [];
        foreach ( $urls as $url ) {
            if ( is_string( $url ) && ( $url = trim( $url ) ) !== '' && strlen( $url ) <= 2048 ) {
                $unique[ $url ] = true;
            }
        }
        return array_map( 'strval', array_keys( $unique ) );
    }

    private function addUrls( array $urls ): void {
        foreach ( self::unique( $urls ) as $url ) {
            $this->urls[ $url ] = true;
        }
    }

    /**
     * 一篇公開文章會影響的網址：本身、首頁、彙整（商品另含商店頁）、所屬公開分類與上層；
     * 一般文章另含文章頁、作者與年月日彙整。Polylang 另含文章所屬語言的首頁與彙整，以及其他語言版本（語言切換與 hreflang 連到這篇）。
     */
    private static function postUrls( \WP_Post $post ): array {
        $type = $post->post_type;
        $archive = get_post_type_archive_link( $type );
        $urls = [ get_permalink( $post ), home_url( '/' ), $archive ];
        // 以頁面呈現的彙整（文章列表頁、商店頁）與其他彙整，Polylang 換成各語言的方法不同（YSCacheIntegrations::polylangUrls()）。
        $page = self::archivePageId( $type );
        $archives = $page > 0 || $type === 'post' ? [] : [ $archive ];
        if ( $type === 'product' && function_exists( 'wc_get_page_permalink' ) ) {
            $urls[] = wc_get_page_permalink( 'shop' );
        }
        if ( $type === 'post' ) {
            if ( $page > 0 ) {
                $urls[] = get_permalink( $page );
            }
            if ( (int) $post->post_author > 0 ) {
                $archives[] = get_author_posts_url( (int) $post->post_author );
            }
            if ( preg_match( '~\A([0-9]{4})-([0-9]{2})-([0-9]{2})~', (string) $post->post_date, $date ) && (int) $date[1] >= 1970 ) {
                $archives[] = get_year_link( (int) $date[1] );
                $archives[] = get_month_link( (int) $date[1], (int) $date[2] );
                $archives[] = get_day_link( (int) $date[1], (int) $date[2], (int) $date[3] );
            }
            array_push( $urls, ...$archives );
        }
        return array_merge( $urls, self::withPost( $post, static function () use ( $post, $type ): array {
            $urls = [];
            foreach ( get_object_taxonomies( $type ) as $taxonomy ) {
                if ( ! is_string( $taxonomy ) || ! is_taxonomy_viewable( $taxonomy ) ) {
                    continue;
                }
                $terms = get_the_terms( $post, $taxonomy );
                foreach ( is_array( $terms ) ? $terms : [] as $term ) {
                    if ( $term instanceof \WP_Term ) {
                        array_push( $urls, ...self::termUrls( $term ) );
                    }
                }
            }
            return $urls;
        } ), self::languageUrls( 'post', (int) $post->ID, [ $page ], $archives ), self::translationUrls( (int) $post->ID ) );
    }

    /** 以頁面呈現這個文章類型的彙整的頁面 ID：文章列表頁或 WooCommerce 商店頁；沒有時是 0。 */
    private static function archivePageId( string $type ): int {
        if ( $type === 'product' ) {
            return function_exists( 'wc_get_page_id' ) ? max( 0, (int) wc_get_page_id( 'shop' ) ) : 0;
        }
        return $type === 'post' ? max( 0, (int) get_option( 'page_for_posts' ) ) : 0;
    }

    /** Polylang：內容所屬語言的首頁與彙整（YSCacheIntegrations::polylangUrls()）。 */
    private static function languageUrls( string $kind, int $id, array $pages, array $archives = [] ): array {
        return class_exists( YSCacheIntegrations::class ) ? YSCacheIntegrations::polylangUrls( $kind, $id, $pages, $archives ) : [];
    }

    /** Polylang：同一篇文章其他語言版本的網址（只列已發佈的）。 */
    private static function translationUrls( int $postId ): array {
        $urls = [];
        foreach ( class_exists( YSCacheIntegrations::class ) ? YSCacheIntegrations::polylangTranslations( $postId ) : [] as $id ) {
            $translation = get_post( $id );
            if ( $translation instanceof \WP_Post && $translation->post_status === 'publish' ) {
                $urls[] = get_permalink( $translation );
            }
        }
        return $urls;
    }

    /**
     * 以 $post 當作全域 $post 執行 $callback（分類連結），之後還原。Custom Post Type Permalinks 依全域 $post 的文章類型決定分類連結
     * 放在哪個文章類型底下（沒有時用分類註冊的第一個類型）：寫入端渲染彙整時全域 $post 是那個類型的文章，WP-Cron 發佈排程文章、
     * WP-CLI 與快速編輯清除時卻沒有（或是別篇），多個文章類型共用的分類就會清成另一個類型底下的網址。$post 是 null 時照原樣執行。
     *
     * @param callable(): array $callback
     */
    private static function withPost( ?\WP_Post $post, callable $callback ): array {
        if ( $post === null ) {
            return $callback();
        }
        $had = array_key_exists( 'post', $GLOBALS );
        $previous = $GLOBALS['post'] ?? null;
        $GLOBALS['post'] = $post;
        try {
            return $callback();
        } finally {
            if ( $had ) {
                $GLOBALS['post'] = $previous;
            } else {
                unset( $GLOBALS['post'] );
            }
        }
    }

    /** 分類彙整與所有上層分類（Woo 上層分類頁也會列出子分類的商品與縮圖）。 */
    private static function termUrls( \WP_Term $term ): array {
        $urls = [ get_term_link( $term ) ];
        foreach ( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) as $ancestor ) {
            $urls[] = get_term_link( (int) $ancestor, $term->taxonomy );
        }
        return $urls;
    }

    /**
     * 上一篇／下一篇：佈景以 get_adjacent_post() 在前後文章的頁面上顯示這篇文章的標題、網址與精選圖片（link-template.php:2344-2396）。
     * 變更前與變更後的前後文章（adjacentGroups()）都要清除。回傳 $known（本身已送出的網址）以外的前後文章網址，最多 MAX_ADJACENT_URLS 個；
     * 本身已在清除範圍的文章（$this->posts）不再算。只加入前後文章本身的網址，不展開它們的彙整（不放進 $this->posts，不算進
     * globalPending() 的門檻）。下架、移到回收桶與刪除的文章排在前面：它們的前後文章連到已經不存在的網址。這兩類各自依 adjacentOrder()
     * 的順序查詢（先查不限分類的兩端）。計算一篇的位置，或一個前後文章的網址出錯時，只略過那一篇；查詢出錯時見 adjacentLookups()。
     */
    private function adjacentUrls( array $known ): array {
        if ( ! $this->adjacent || ! function_exists( 'get_adjacent_post' ) || ! function_exists( 'add_filter' ) || ! function_exists( 'remove_filter' ) ) {
            return [];
        }
        $removed = [];
        $rest = [];
        foreach ( array_keys( $this->adjacent ) as $id ) {
            try {
                foreach ( $this->adjacentGroups( (int) $id ) as $group ) {
                    if ( $group['removed'] ) {
                        $removed[] = $group;
                    } else {
                        $rest[] = $group;
                    }
                }
            } catch ( \Throwable $failure ) {
                continue;
            }
        }
        if ( $removed === [] && $rest === [] ) {
            return [];
        }
        try {
            $groups = [ ...$removed, ...$rest ];
            $jobs = [
                ...self::adjacentOrder( array_slice( $groups, 0, count( $removed ), true ) ),
                ...self::adjacentOrder( array_slice( $groups, count( $removed ), null, true ) ),
            ];
            $ids = $this->adjacentLookups( $groups, $jobs, array_fill_keys( array_map( 'intval', array_keys( $this->posts ) ), true ) );
        } catch ( \Throwable $failure ) {
            return [];
        }
        $known = array_fill_keys( $known, true );
        $urls = [];
        foreach ( $ids as $id ) {
            if ( count( $urls ) >= self::MAX_ADJACENT_URLS ) {
                break;
            }
            try {
                $neighbour = get_post( $id );
                if ( ! $neighbour instanceof \WP_Post || $neighbour->post_status !== 'publish' || ! $this->ownAddress( $neighbour ) ) {
                    continue;
                }
                $link = get_permalink( $neighbour );
                $link = is_string( $link ) ? trim( $link ) : '';
                if ( $link === '' || strlen( $link ) > 2048 || isset( $known[ $link ] ) ) {
                    continue;
                }
                $known[ $link ] = true;
                $urls[] = $link;
            } catch ( \Throwable $failure ) {
                continue;
            }
        }
        return $urls;
    }

    /**
     * 一類組（移除的，或其他的）的查詢順序，每一項是 [ 組的索引, 分類法或 null, 詞彙 ID, 是否為上一篇 ]。一條線是同一種查詢：同一個
     * 文章類型與語言，不限分類，或同一個分類法的同一個詞彙。線上的組依參考文章的日期、同一個時間再依 ID 排序（核心 6.9 起的排序，
     * link-template.php:2012）；線的兩端是最早一組的上一篇與最晚一組的下一篇，一條線只有一組時就是它的上一篇與下一篇。
     * - 先查不限分類的線的兩端（多數佈景在文章頁預設顯示的上一篇／下一篇），線依第一次出現的順序。
     * - 再輪流查其餘的不限分類查詢（各組依序）與分類查詢，一次一個。分類查詢先排分類線的兩端（線依第一次出現的順序），再照原來的
     *   順序（各組依序，每組依 adjacentJobs()）排其餘的。
     * 照標記的順序查時，最早與最晚的文章可能排在最後，預算用完就漏掉批次前後的鄰居，而它們只有線的兩端查得到：批次連續時，中間的
     * 查詢只查到批次裡還在的文章，或一再查到同樣的鄰居（移除的文章不算前後篇）。批次分散時，中間的查詢每次都查到批次外、連結改了
     * 的頁面；輪流查，兩種前後篇大約各占一半的 MAX_ADJACENT_URLS 名額：分類線很多時，兩端不會擠掉不限分類的前後篇；分類線少時，
     * 其餘的分類查詢也不會排在所有不限分類查詢之後而排不到（只顯示同分類前後篇的佈景，例如 Storefront、OceanWP 的商品頁）。取捨：
     * 批次分散而且預算用完時，兩種前後篇各有一些頁面要等自己的快取到期才更新。最晚一篇剛發佈或改成現在的日期時，它的下一篇通常是
     * 空的，落空的查詢也算一次。
     *
     * @param array<int,array> $groups 組的索引 => 組（adjacentGroup()）。
     * @return list<array{0:int,1:?string,2:int,3:bool}>
     */
    private static function adjacentOrder( array $groups ): array {
        $lines = [];
        foreach ( $groups as $index => $group ) {
            $post = $group['post'];
            foreach ( self::adjacentJobs( $group ) as [ $taxonomy, $term, $previous ] ) {
                if ( ! $previous ) {
                    continue;
                }
                $key = implode( "\0", [ (string) $post->post_type, (string) $group['language'], (string) $taxonomy, (string) $term ] );
                $line = $lines[ $key ] ?? [ 'taxonomy' => $taxonomy, 'term' => $term, 'first' => $index, 'last' => $index ];
                if ( self::adjacentEarlier( $post, $groups[ $line['first'] ]['post'] ) ) {
                    $line['first'] = $index;
                }
                if ( self::adjacentEarlier( $groups[ $line['last'] ]['post'], $post ) ) {
                    $line['last'] = $index;
                }
                $lines[ $key ] = $line;
            }
        }
        $plainEnds = [];
        $termEnds = [];
        $ends = [];
        foreach ( $lines as $line ) {
            $pair = [ [ $line['first'], $line['taxonomy'], $line['term'], true ], [ $line['last'], $line['taxonomy'], $line['term'], false ] ];
            foreach ( $pair as $job ) {
                $ends[ self::adjacentJobKey( ...$job ) ] = true;
                if ( $line['taxonomy'] === null ) {
                    $plainEnds[] = $job;
                } else {
                    $termEnds[] = $job;
                }
            }
        }
        $plainRest = [];
        $termRest = [];
        foreach ( $groups as $index => $group ) {
            foreach ( self::adjacentJobs( $group ) as [ $taxonomy, $term, $previous ] ) {
                if ( isset( $ends[ self::adjacentJobKey( $index, $taxonomy, $term, $previous ) ] ) ) {
                    continue;
                }
                if ( $taxonomy === null ) {
                    $plainRest[] = [ $index, $taxonomy, $term, $previous ];
                } else {
                    $termRest[] = [ $index, $taxonomy, $term, $previous ];
                }
            }
        }
        $jobs = $plainEnds;
        $termJobs = [ ...$termEnds, ...$termRest ];
        for ( $i = 0, $count = max( count( $plainRest ), count( $termJobs ) ); $i < $count; ++$i ) {
            if ( isset( $plainRest[ $i ] ) ) {
                $jobs[] = $plainRest[ $i ];
            }
            if ( isset( $termJobs[ $i ] ) ) {
                $jobs[] = $termJobs[ $i ];
            }
        }
        return $jobs;
    }

    /** 參考文章 $a 是否排在 $b 之前：先比日期，同一個時間再比 ID（get_adjacent_post() 6.9 起的排序）。 */
    private static function adjacentEarlier( \WP_Post $a, \WP_Post $b ): bool {
        $order = strcmp( (string) $a->post_date, (string) $b->post_date );
        return $order !== 0 ? $order < 0 : (int) $a->ID < (int) $b->ID;
    }

    private static function adjacentJobKey( int $index, ?string $taxonomy, int $term, bool $previous ): string {
        return implode( "\0", [ $index, (string) $taxonomy, $term, $previous ? 'previous' : 'next' ] );
    }

    /**
     * 依序查詢前後文章（$jobs 來自 adjacentOrder()）。查詢期間暫時掛上兩個篩選器（只在 adjacentNeighbour() 查詢時作用），結束時一定移除：
     * - get_{previous|next}_post_where：再 AND 上 p.post_status = 'publish'。登入者另含私密文章（link-template.php:1911-1938），
     *   快取的卻是訪客頁面；只收窄、不放寬。
     * - get_object_terms：把參考文章的詞彙換成這一次查的詞彙。同分類是「至少共有一個詞彙」（1889-1903），逐一詞彙查詢才找得到
     *   只和它共有其中一個詞彙的頁面。
     * 累計到 MAX_ADJACENT_LOOKUPS 次，或找到的新文章（不在 $seen 裡）已有 MAX_ADJACENT_URLS 篇時停止。某一組的查詢出錯時，出錯的那一次
     * 也算一次，那一組其餘的查詢都略過（不算次數），之前找到的前後文章照樣清除。
     *
     * @param array<int,array> $groups 組的索引 => 組（adjacentGroup()）。
     * @param list<array{0:int,1:?string,2:int,3:bool}> $jobs
     * @param array<int,true> $seen 不必再清的文章 ID（本身已在清除範圍）。
     * @return int[] 新的前後文章 ID（依查詢順序，去除重複）。
     */
    private function adjacentLookups( array $groups, array $jobs, array $seen ): array {
        $publishOnly = function ( $where, $inSameTerm = false, $excludedTerms = '', $taxonomy = '', $post = null ) {
            $query = $this->adjacentQuery;
            if ( $query === null || ! $post instanceof \WP_Post || (int) $post->ID !== $query[0] || ! is_string( $where )
                || preg_match( '/\A\s*WHERE\s+(.+)\z/is', $where, $match ) !== 1 ) {
                return $where;
            }
            return 'WHERE ( ' . $match[1] . " ) AND p.post_status = 'publish'";
        };
        $singleTerm = function ( $terms, $objectIds = [], $taxonomies = [], $args = [] ) {
            $query = $this->adjacentQuery;
            if ( $query === null || $query[1] === null || $objectIds !== [ $query[0] ] || $taxonomies !== [ $query[1] ]
                || ! is_array( $args ) || ( $args['fields'] ?? '' ) !== 'ids' ) {
                return $terms;
            }
            return [ $query[2] ];
        };
        $hooks = [
            [ 'get_previous_post_where', $publishOnly, PHP_INT_MAX, 5 ],
            [ 'get_next_post_where', $publishOnly, PHP_INT_MAX, 5 ],
            [ 'get_object_terms', $singleTerm, PHP_INT_MAX, 4 ],
        ];
        foreach ( $hooks as $hook ) {
            add_filter( ...$hook );
        }
        $found = [];
        $lookups = 0;
        $failed = [];
        try {
            foreach ( $jobs as [ $index, $taxonomy, $term, $previous ] ) {
                if ( $lookups >= self::MAX_ADJACENT_LOOKUPS || count( $found ) >= self::MAX_ADJACENT_URLS ) {
                    break;
                }
                if ( isset( $failed[ $index ] ) ) {
                    continue;
                }
                $group = $groups[ $index ];
                ++$lookups;
                try {
                    // 參考文章當作全域 $post（核心以 get_post() 取得，link-template.php:1832），語言固定成這一組的語言。
                    [ $id ] = self::withLanguage( $group['language'], fn (): array => self::withPost( $group['post'], fn (): array => [
                        $this->adjacentNeighbour( $group['post'], $taxonomy, $term, $previous ),
                    ] ) );
                } catch ( \Throwable $failure ) {
                    $failed[ $index ] = true;
                    continue;
                }
                if ( $id > 0 && ! isset( $seen[ $id ] ) ) {
                    $seen[ $id ] = true;
                    $found[] = $id;
                }
            }
        } finally {
            foreach ( $hooks as $hook ) {
                remove_filter( $hook[0], $hook[1], $hook[2] );
            }
            $this->adjacentQuery = null;
        }
        return $found;
    }

    /** 以核心 get_adjacent_post() 查一篇前後文章（全域 $post 已是參考文章）：已發佈、而且不是它自己時回傳 ID，否則是 0。 */
    private function adjacentNeighbour( \WP_Post $post, ?string $taxonomy, int $term, bool $previous ): int {
        $this->adjacentQuery = [ (int) $post->ID, $taxonomy, $term ];
        try {
            $neighbour = get_adjacent_post( $taxonomy !== null, '', $previous, $taxonomy ?? 'category' );
        } finally {
            $this->adjacentQuery = null;
        }
        return $neighbour instanceof \WP_Post && $neighbour->post_status === 'publish' && (int) $neighbour->ID !== (int) $post->ID
            ? (int) $neighbour->ID : 0;
    }

    /**
     * 一篇變更的文章要查的組：
     * - 變更前：請求開始時已發佈、符合條件的位置（adjacentCapture() 記下的副本；這次請求第一次與 publish 有關的轉換，舊狀態不是
     *   publish 時，副本是之後才記的，不算）。變更後：目前已發佈、符合條件的位置。
     * - 只有一邊時（發佈、下架、刪除，或沒有記到變更前的精選圖片變更）：那一邊查不限分類與每個詞彙。只有變更前的是「移除」
     *   （下架、移到回收桶、刪除），adjacentUrls() 先查。
     * - 兩邊都有，類型、日期、排序或語言改了：位置換了，兩邊都全查。網站以 get_{previous|next}_post_excluded_terms 排除詞彙
     *   （1879、1906-1908，不限分類時也套用）而這篇文章的分類關係改了時，它可能剛被排除或剛恢復：也當成位置換了。
     * - 位置沒變：移出的詞彙查變更前；連結顯示的內容（標題、網址、密碼、上層、精選圖片）改了時查變更後的全部（固定網址含作者時，
     *   改作者也換了網址），否則只查加入的詞彙。只改內文時沒有要查的組。
     */
    private function adjacentGroups( int $id ): array {
        $snapshot = $this->adjacentBefore[ $id ] ?? null;
        $before = is_array( $snapshot ) && ( $this->adjacentStatus[ $id ] ?? 'publish' ) === 'publish' ? $snapshot : null;
        $post = get_post( $id );
        $after = $post instanceof \WP_Post && $this->adjacentEligible( $post ) ? $this->adjacentPosition( $post ) : null;
        if ( $before === null || $after === null ) {
            $groups = [];
            if ( $before !== null ) {
                $groups[] = self::adjacentGroup( $before, true, $before['terms'], true );
            }
            if ( $after !== null ) {
                $groups[] = self::adjacentGroup( $after, true, $after['terms'] );
            }
            return $groups;
        }
        $old = $before['post'];
        $new = $after['post'];
        if ( (string) $old->post_type !== (string) $new->post_type || (string) $old->post_date !== (string) $new->post_date
            || (int) ( $old->menu_order ?? 0 ) !== (int) ( $new->menu_order ?? 0 ) || $before['language'] !== $after['language']
            || ( array_key_exists( $id, $this->termPermalinks ) && self::excludesTerms() ) ) {
            return [
                self::adjacentGroup( $before, true, $before['terms'] ),
                self::adjacentGroup( $after, true, $after['terms'] ),
            ];
        }
        $shown = isset( $this->adjacentShown[ $id ] ) || (string) $old->post_title !== (string) $new->post_title
            || (string) $old->post_name !== (string) $new->post_name || (int) $old->post_parent !== (int) $new->post_parent
            || (string) ( $old->post_password ?? '' ) !== (string) ( $new->post_password ?? '' )
            || ( (int) $old->post_author !== (int) $new->post_author && get_permalink( $old ) !== get_permalink( $new ) );
        $groups = [
            self::adjacentGroup( $before, false, self::adjacentTermDiff( $before['terms'], $after['terms'] ) ),
            self::adjacentGroup( $after, $shown, $shown ? $after['terms'] : self::adjacentTermDiff( $after['terms'], $before['terms'] ) ),
        ];
        return array_values( array_filter( $groups, static fn ( array $group ): bool => $group['plain'] || $group['terms'] !== [] ) );
    }

    /**
     * 一組查詢：參考文章（變更前的副本或目前的文章）、它的語言、是否查不限分類的前後篇、要逐一查的詞彙（分類法 => 詞彙 ID），
     * 以及文章是否已經不在上一篇／下一篇裡（removed）。
     */
    private static function adjacentGroup( array $position, bool $plain, array $terms, bool $removed = false ): array {
        return [ 'post' => $position['post'], 'language' => $position['language'], 'plain' => $plain, 'terms' => $terms, 'removed' => $removed ];
    }

    /** 網站是否以篩選器排除上一篇／下一篇的詞彙（佈景直接傳入的排除參數看不到，見規格的已知缺口）。 */
    private static function excludesTerms(): bool {
        return function_exists( 'has_filter' )
            && ( has_filter( 'get_previous_post_excluded_terms' ) || has_filter( 'get_next_post_excluded_terms' ) );
    }

    /** $terms 有、$other 沒有的詞彙（分類法 => 詞彙 ID），沿用 $terms 的順序，去掉空的分類法。 */
    private static function adjacentTermDiff( array $terms, array $other ): array {
        $diff = [];
        foreach ( $terms as $taxonomy => $ids ) {
            $left = array_values( array_diff( $ids, $other[ $taxonomy ] ?? [] ) );
            if ( $left !== [] ) {
                $diff[ $taxonomy ] = $left;
            }
        }
        return $diff;
    }

    /** 一組要做的查詢：[ 分類法或 null, 詞彙 ID, 是否為上一篇 ]。先不限分類，再依分類法（篩選器的順序）與詞彙 ID 由小到大，各查上一篇與下一篇。 */
    private static function adjacentJobs( array $group ): array {
        $jobs = $group['plain'] ? [ [ null, 0, true ], [ null, 0, false ] ] : [];
        foreach ( $group['terms'] as $taxonomy => $ids ) {
            foreach ( $ids as $term ) {
                array_push( $jobs, [ (string) $taxonomy, (int) $term, true ], [ (string) $taxonomy, (int) $term, false ] );
            }
        }
        return $jobs;
    }

    /**
     * 變更寫入之前記下文章在上一篇／下一篇的位置（pre_post_update、before_delete_post、第一次分類或語言變更）。每篇文章每次請求只記
     * 第一次，也就是請求開始時的狀態；記副本（adjacentSnapshot()），之後的寫入不影響它。不符合條件或計算出錯時記 false（只查變更後）。
     * 一律標記：變更前不符合條件的文章（例如從頁面或自訂文章類型改成文章），變更後可能符合，shutdown 時判斷。
     * 已確定清除全站，或已記滿 MAX_URLS 篇時不記（批次編輯、匯入）。只讀取分類快取與語言，不計算固定網址。
     */
    private function adjacentCapture( \WP_Post $post ): void {
        $id = (int) $post->ID;
        if ( $id <= 0 || array_key_exists( $id, $this->adjacentBefore ) || $this->globalPending() || count( $this->adjacentBefore ) >= self::MAX_URLS ) {
            return;
        }
        try {
            $this->adjacentBefore[ $id ] = $this->adjacentEligible( $post ) ? $this->adjacentPosition( self::adjacentSnapshot( $post ) ) : false;
        } catch ( \Throwable $failure ) {
            // 網站的篩選器或語言外掛出錯：不擋下這次儲存，變更前的位置也不再重試；shutdown 時照樣查變更後（那時符合條件才查）。
            $this->adjacentBefore[ $id ] = false;
        }
        $this->adjacent[ $id ] ??= true;
    }

    /**
     * 變更前的副本：比較位置與連結只用到類型、日期、ID、排序、標題、網址、上層與密碼，內文與摘要清空以免批次編輯時佔用記憶體。
     * 必須是副本：傳入的是物件快取裡的文章，清空它會改到這次請求之後讀到的內容。
     */
    private static function adjacentSnapshot( \WP_Post $post ): \WP_Post {
        $snapshot = clone $post;
        foreach ( [ 'post_content', 'post_content_filtered', 'post_excerpt' ] as $field ) {
            if ( isset( $snapshot->$field ) ) {
                $snapshot->$field = '';
            }
        }
        return $snapshot;
    }

    /**
     * 會出現在上一篇／下一篇的文章：已發佈（訪客的條件只有 publish，link-template.php:1938）、有自己網址的公開類型（不是圖片、變體或
     * 版面共用類型），預設只有文章與商品（ADJACENT_POST_TYPES）。可用 ys_cache_purge_adjacent 個別開關（例如佈景在頁面或自訂文章類型
     * 也顯示上一篇／下一篇）。
     */
    private function adjacentEligible( \WP_Post $post ): bool {
        return $post->post_status === 'publish' && $this->ownAddress( $post ) && $this->publicPost( $post )
            && (bool) apply_filters( 'ys_cache_purge_adjacent', in_array( $post->post_type, self::ADJACENT_POST_TYPES, true ), $post );
    }

    /** 文章在上一篇／下一篇的位置：文章本身（類型、日期、ID、排序）、導覽分類法裡的詞彙與語言。 */
    private function adjacentPosition( \WP_Post $post ): array {
        return [ 'post' => $post, 'terms' => $this->adjacentTerms( $post ), 'language' => self::postLanguage( (int) $post->ID ) ];
    }

    /** 文章在導覽分類法裡的詞彙 ID（由小到大）：分類法 => int[]。讀取分類快取（get_the_terms()），沒有快取時才查詢。 */
    private function adjacentTerms( \WP_Post $post ): array {
        $terms = [];
        foreach ( $this->adjacentTaxonomies( (string) $post->post_type ) as $taxonomy ) {
            $ids = [];
            $list = get_the_terms( $post, $taxonomy );
            foreach ( is_array( $list ) ? $list : [] as $term ) {
                if ( $term instanceof \WP_Term && (int) $term->term_id > 0 ) {
                    $ids[] = (int) $term->term_id;
                }
            }
            $ids = array_values( array_unique( $ids ) );
            sort( $ids );
            $terms[ $taxonomy ] = $ids;
        }
        return $terms;
    }

    /**
     * 上一篇／下一篇限定同分類時用的分類法：文章是 category（核心 get_adjacent_post() 的預設），商品是 product_cat，其他類型沒有。
     * ys_cache_adjacent_taxonomies 可以增減（例如 OceanWP 的文章用 post_tag）；只接受註冊給這個類型、而且公開或可公開瀏覽的分類法：
     * termRelationshipChanging() 只在這種分類法變更之前記下位置。
     */
    private function adjacentTaxonomies( string $type ): array {
        if ( ! isset( $this->navTaxonomies[ $type ] ) ) {
            $defaults = match ( $type ) {
                'post' => [ 'category' ],
                'product' => [ 'product_cat' ],
                default => [],
            };
            $list = [];
            foreach ( (array) apply_filters( 'ys_cache_adjacent_taxonomies', $defaults, $type ) as $taxonomy ) {
                $object = is_string( $taxonomy ) && ! in_array( $taxonomy, $list, true ) ? get_taxonomy( $taxonomy ) : false;
                if ( $object && in_array( $type, (array) $object->object_type, true ) && ( ! empty( $object->public ) || is_taxonomy_viewable( $taxonomy ) ) ) {
                    $list[] = $taxonomy;
                }
            }
            $this->navTaxonomies[ $type ] = $list;
        }
        return $this->navTaxonomies[ $type ];
    }

    /** Polylang：文章的語言 slug；沒有 Polylang、沒有語言或查詢出錯時是 null。 */
    private static function postLanguage( int $postId ): ?string {
        if ( ! function_exists( 'pll_get_post_language' ) ) {
            return null;
        }
        try {
            $language = pll_get_post_language( $postId );
        } catch ( \Throwable $failure ) {
            return null;
        }
        return is_string( $language ) && $language !== '' ? $language : null;
    }

    /**
     * Polylang：以 $language 當作目前語言執行 $callback，之後還原。Polylang 的上一篇／下一篇篩選器依請求的目前語言加上語言條件
     * （filters.php:214-215、230-231；篩選器以參照指向 $polylang->curlang，filters.php:50）：後台「顯示所有語言」、REST、WP-Cron 與
     * WP-CLI 可能沒有目前語言，或是別的語言。$language 是 null、沒有 Polylang 或語言物件不存在時照原樣執行；Polylang 丟出的例外照樣
     * 丟出（adjacentLookups() 略過那一組）。
     *
     * @param callable(): array $callback
     */
    private static function withLanguage( ?string $language, callable $callback ): array {
        if ( $language === null || ! function_exists( 'PLL' ) ) {
            return $callback();
        }
        $polylang = PLL();
        $object = is_object( $polylang ) && property_exists( $polylang, 'curlang' ) && isset( $polylang->model ) && is_object( $polylang->model )
            ? $polylang->model->get_language( $language ) : null;
        if ( ! is_object( $object ) ) {
            return $callback();
        }
        $previous = $polylang->curlang;
        $polylang->curlang = $object;
        try {
            return $callback();
        } finally {
            $polylang->curlang = $previous;
        }
    }

    /** 分類縮圖會出現在該分類（含上層）、首頁與商店頁（Polylang 另含分類所屬語言的首頁與商店頁）。 */
    private static function termThumbnailUrls( \WP_Term $term ): array {
        $urls = self::termUrls( $term );
        $urls[] = home_url( '/' );
        if ( function_exists( 'wc_get_page_permalink' ) ) {
            $urls[] = wc_get_page_permalink( 'shop' );
        }
        return array_merge( $urls, self::languageUrls( 'term', (int) $term->term_id, [ self::archivePageId( 'product' ) ] ) );
    }

    /** Avada 的投影片叫 slide，這個名稱很常見：別的佈景或外掛用它做有自己網址的內容時不算。 */
    private function isGlobalType( string $type ): bool {
        $this->globalTypes ??= array_values( array_filter(
            (array) apply_filters( 'ys_cache_global_post_types', self::GLOBAL_POST_TYPES ), 'is_string'
        ) );
        return in_array( $type, $this->globalTypes, true ) || ( $type === 'slide' && ! is_post_type_viewable( $type ) );
    }

    /**
     * 沒有自己的頁面、內容由短碼、區塊或佈景印在其他頁面裡的類型：常見問題、合作夥伴、彈出訊息。版面共用（GLOBAL_POST_TYPES）與附屬的
     * 類型另有規則；折價券只在結帳時使用，不算。WooCommerce 的訂單（含 Subscriptions 等外掛加的類型）也不算：店員整天都在改，狀態又可能由
     * 外掛登記成公開（YITH Custom Order Status），否則每改一張訂單就清一次首頁。
     */
    public static function embeddedType( string $type ): bool {
        $other = [ ...self::GLOBAL_POST_TYPES, ...self::CHILD_POST_TYPES, 'revision', 'shop_coupon' ];
        if ( in_array( $type, $other, true ) || ( function_exists( 'wc_get_order_types' ) && in_array( $type, (array) wc_get_order_types(), true ) ) ) {
            return false;
        }
        $object = get_post_type_object( $type );
        return $object && ! is_post_type_viewable( $object );
    }

    /** 沒有自己頁面的內容改變（儲存、換欄位、換分組、換圖片）。$status 是它改變前或改變後的狀態：兩者都沒有公開時，沒有頁面印著它。 */
    private function embeddedChanged( \WP_Post $post, ?string $status = null, bool $scheduled = false ): void {
        if ( is_post_status_viewable( $status ?? $post->post_status ) ) {
            $this->embeddedTypeChanged( $post->post_type, (int) $post->ID, $scheduled );
        }
    }

    /**
     * 清首頁（最常放這些內容；佈景或外掛可能存著查詢的結果，產生頁面時看不出來），其他頁面以快取標籤查找。只算後台人員的變更與排程發佈：
     * 表單紀錄、訂單的附屬資料也常是這種類型，由訪客的請求寫入。沒有後台介面的類型（oEmbed 的快取等）是程式自己寫的，也不算；有些外掛依
     * 目前使用者的權限決定要不要顯示介面，WP-Cron 沒有使用者，所以排程發佈的不看這一項。
     */
    private function embeddedTypeChanged( string $type, int $id = 0, bool $scheduled = false ): void {
        if ( ! self::embeddedType( $type ) || ( ! $scheduled && ( empty( get_post_type_object( $type )->show_ui ) || ! self::editing() ) ) ) {
            return;
        }
        $this->embedded[ $type ][ $id ] = true;
        $this->addUrls( [ home_url( '/' ), ...self::languageUrls( 'post', $id, [] ) ] );
    }

    /**
     * 這個請求是能編輯內容的人在改東西：WP-CLI，或登入的編輯者在後台、REST API 或送出表單。主機排程以 wp cron event run 執行的工作不算，
     * 與 WP-Cron 相同。init 之前不問權限：提早決定使用者之後，REST 的應用程式密碼就認不得了。
     */
    private static function editing(): bool {
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            return ! wp_doing_cron();
        }
        return self::editRequest() && did_action( 'init' ) && current_user_can( 'edit_posts' );
    }

    /** 這個請求可能在改東西。瀏覽前台不算：外掛可能在每次瀏覽時寫入計數。 */
    private static function editRequest(): bool {
        return ( defined( 'WP_CLI' ) && WP_CLI ) || is_admin() || ! in_array( $_SERVER['REQUEST_METHOD'] ?? 'GET', [ 'GET', 'HEAD' ], true );
    }

    /** 有自己公開網址的一般類型（不是版面共用、圖片或變體）。 */
    private function ownAddress( \WP_Post $post ): bool {
        return ! in_array( $post->post_type, self::CHILD_POST_TYPES, true ) && ! $this->isGlobalType( $post->post_type );
    }

    private function publicPost( \WP_Post $post, ?string $status = null ): bool {
        if ( $post->post_type === 'revision' ) {
            return false;
        }
        $status ??= $post->post_status;
        if ( $status === 'inherit' ) {
            return $post->post_type === 'attachment';
        }
        if ( ! is_post_status_viewable( $status ) ) {
            return false;
        }
        if ( in_array( $post->post_type, self::CHILD_POST_TYPES, true ) || $this->isGlobalType( $post->post_type ) ) {
            return true;
        }
        $type = get_post_type_object( $post->post_type );
        return $type && is_post_type_viewable( $type );
    }

    /**
     * 依類型轉成清除範圍：版面共用清全站；圖片與變體清所屬的公開文章；其他在 shutdown 計算本身的相關網址。$what 是改變的種類（LINK 等），
     * 0 是其他頁面不會顯示的改變。
     */
    private function postChanged( \WP_Post $post, int $what, int $depth = 0 ): void {
        if ( $this->isGlobalType( $post->post_type ) ) {
            $this->mark( $post->post_type . ' ' . $post->ID );
            return;
        }
        if ( in_array( $post->post_type, self::CHILD_POST_TYPES, true ) ) {
            $parent = $post->post_parent > 0 && $depth < 2 ? get_post( (int) $post->post_parent ) : null;
            if ( $parent instanceof \WP_Post && $parent->post_type !== $post->post_type && $this->publicPost( $parent ) ) {
                // 變體的價格就是所屬商品的價格區間。變體的其他欄位與附加的圖片只出現在顯示內文的頁面；剛上傳的圖片還沒有地方用到。
                $price = $post->post_type === 'product_variation' ? $what & self::PRICE : 0;
                $other = $what & ~( $post->post_type === 'product_variation' ? self::PRICE : self::LISTED );
                $this->postChanged( $parent, $price | ( $other ? self::CONTENT : 0 ), $depth + 1 );
            }
            return;
        }
        $this->posts[ (int) $post->ID ] = true;
        $this->noteChange( (int) $post->ID, $what );
        $this->groupedChanged( $post, $what );
    }

    /** 包含這個商品的組合商品：商品頁與列表上的價格區間都由公開的子商品算出（變體改價時也是，經由上層商品），子商品上架或下架時也會變。 */
    private function groupedChanged( \WP_Post $post, int $what ): void {
        if ( $post->post_type !== 'product' || $this->globalPending() ) {
            return;
        }
        foreach ( $this->groupedParents( (int) $post->ID ) as $parentId ) {
            $this->posts[ $parentId ] = true;
            $this->noteChange( $parentId, $what & ( self::PRICE | self::LISTED ) ? self::PRICE : 0 );
        }
    }

    /** 標題、網址或公開狀態改變：文章被全站引用時改為清除全站。 */
    private function markIfReferenced( \WP_Post $post ): void {
        if ( ! $this->globalPending() && $this->referencedSiteWide( $post ) ) {
            $this->mark( $post->post_type . ' ' . $post->ID );
        }
    }

    /**
     * 文章是否被全站引用：有已發佈的選單項目連到它；它是商店頁、首頁或文章頁；或它是有已發佈子頁面的上層頁面。
     * 選單文字與連結、麵包屑、子頁面網址（含上層 slug）會出現在所有頁面。可用 ys_cache_post_is_global 擴充（例如頁尾固定連結）。
     */
    private function referencedSiteWide( \WP_Post $post ): bool {
        $id = (int) $post->ID;
        $this->siteWide[ $id ] ??= $id > 0
            && ( in_array( $id, self::sitePageIds(), true ) || self::inNavMenu( $id ) || self::hasPublishedChildren( $post ) );
        return (bool) apply_filters( 'ys_cache_post_is_global', $this->siteWide[ $id ], $post );
    }

    /** 首頁、文章頁與 WooCommerce 商店頁的 ID，加上它們在 Polylang 的翻譯（那個語言的每一頁都連到它）。 */
    private static function sitePageIds(): array {
        $ids = [ (int) get_option( 'page_on_front' ), self::archivePageId( 'post' ), self::archivePageId( 'product' ) ];
        $ids = array_values( array_filter( $ids, static fn ( int $id ): bool => $id > 0 ) );
        foreach ( class_exists( YSCacheIntegrations::class ) ? $ids : [] as $id ) {
            array_push( $ids, ...YSCacheIntegrations::polylangTranslations( $id ) );
        }
        return $ids;
    }

    /** 是否有已發佈的選單項目（_menu_item_type 為 post_type）連到這篇文章。 */
    private static function inNavMenu( int $postId ): bool {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return false;
        }
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT i.ID FROM {$wpdb->posts} i
            INNER JOIN {$wpdb->postmeta} t ON t.post_id = i.ID AND t.meta_key = '_menu_item_type' AND t.meta_value = 'post_type'
            INNER JOIN {$wpdb->postmeta} o ON o.post_id = i.ID AND o.meta_key = '_menu_item_object_id' AND o.meta_value = %s
            WHERE i.post_type = 'nav_menu_item' AND i.post_status = 'publish' LIMIT 1",
            (string) $postId
        ) );
    }

    /** 階層式類型（頁面）是否有已發佈的子頁面。 */
    private static function hasPublishedChildren( \WP_Post $post ): bool {
        global $wpdb;
        if ( ! is_post_type_hierarchical( $post->post_type ) || ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return false;
        }
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s AND post_status = 'publish' LIMIT 1",
            (int) $post->ID,
            $post->post_type
        ) );
    }

    /**
     * 更新寫入資料庫前：網址即將改變、改日期或作者，或文章即將下架時，記下變更前的網址與所屬分類；也記下上一篇／下一篇的位置
     * （adjacentCapture()）。
     */
    public function postUpdating( $postId, $data = null ): void {
        $before = get_post( (int) $postId );
        if ( ! $before instanceof \WP_Post || ! is_array( $data ) || ! $this->publicPost( $before ) || ! $this->ownAddress( $before ) ) {
            return;
        }
        $this->adjacentCapture( $before );
        $status = is_string( $data['post_status'] ?? null ) ? $data['post_status'] : $before->post_status;
        $date = is_string( $data['post_date'] ?? null ) ? $data['post_date'] : $before->post_date;
        $author = is_numeric( $data['post_author'] ?? null ) ? (int) $data['post_author'] : (int) $before->post_author;
        // 改文章類型（例如從文章改成自訂文章類型）也換了網址：舊類型的固定網址與彙整要清除。
        $moved = (string) ( $data['post_name'] ?? $before->post_name ) !== (string) $before->post_name
            || (int) ( $data['post_parent'] ?? $before->post_parent ) !== (int) $before->post_parent
            || (string) ( $data['post_type'] ?? $before->post_type ) !== (string) $before->post_type
            || ! $this->publicPost( $before, $status );
        // 改日期或作者：舊的年、月、日彙整或舊作者的彙整不再列出它；固定網址含日期或作者時網址也換了。
        $redated = (string) $date !== (string) $before->post_date;
        $reauthored = $author !== (int) $before->post_author;
        if ( $moved || $redated || $reauthored ) {
            $this->addUrls( self::postUrls( $before ) );
            $this->noteAddress( $before );
        }
        // 被全站引用的文章：選單與麵包屑顯示標題與網址，不顯示日期與作者；改日期或作者只有在網址跟著換時才清除全站。
        if ( $moved || (string) ( $data['post_title'] ?? $before->post_title ) !== (string) $before->post_title
            || ( ( $redated || $reauthored ) && self::linkChanges( $before, $date, $author ) ) ) {
            $this->markIfReferenced( $before );
        }
    }

    /**
     * 固定網址是否含日期或作者（%year%、%author% 等）：以變更前的副本換上新的日期與作者，比較固定網址（核心依物件的 post_date 與
     * post_author 產生，link-template.php:264-274）。
     */
    private static function linkChanges( \WP_Post $post, string $date, int $author ): bool {
        $changed = clone $post;
        $changed->post_date = $date;
        $changed->post_author = $author;
        return get_permalink( $changed ) !== get_permalink( $post );
    }

    public function postSaved( $id, $post = null, $update = false, $before = null ): void {
        if ( ! $post instanceof \WP_Post ) {
            return;
        }
        foreach ( [ $post, $before ] as $version ) {
            if ( $version instanceof \WP_Post ) {
                $this->embeddedChanged( $version );
            }
        }
        $public = $this->publicPost( $post );
        $wasPublic = $before instanceof \WP_Post && $this->publicPost( $before );
        if ( ! $public && ! $wasPublic ) {
            return;
        }
        $moved = $before instanceof \WP_Post && ( (string) $before->post_name !== (string) $post->post_name
            || (int) $before->post_parent !== (int) $post->post_parent || (string) $before->post_type !== (string) $post->post_type );
        $redated = $before instanceof \WP_Post && (string) $before->post_date !== (string) $post->post_date;
        $reauthored = $before instanceof \WP_Post && (int) $before->post_author !== (int) $post->post_author;
        // 後備：沒有經過 pre_post_update 的更新也要清除舊網址（改日期或作者時是舊的日期與作者彙整）。
        if ( $wasPublic && $this->ownAddress( $before ) && ( ! $public || $moved || $redated || $reauthored ) ) {
            $this->addUrls( self::postUrls( $before ) );
            $this->noteAddress( $before );
        }
        // 新文章不會已被引用；更新時標題、網址或公開狀態改變才查詢（例如草稿發佈、排程文章上線）。改日期或作者只有固定網址跟著換時才算。
        if ( $before instanceof \WP_Post && $this->ownAddress( $post )
            && ( $moved || $public !== $wasPublic || (string) $before->post_title !== (string) $post->post_title
                || ( ( $redated || $reauthored ) && get_permalink( $before ) !== get_permalink( $post ) ) ) ) {
            $this->markIfReferenced( $post );
        }
        $what = self::publicChange( $public, $wasPublic, ! $before instanceof \WP_Post );
        if ( $before instanceof \WP_Post ) {
            $this->edited[ (int) $post->ID ] = true;
            foreach ( self::POST_CHANGES as $field => $change ) {
                if ( (string) ( $before->$field ?? '' ) !== (string) ( $post->$field ?? '' ) ) {
                    $what |= $change;
                }
            }
            // 固定網址含日期或作者（%year%、%author%）時，網址跟著換了。
            if ( ( $redated || $reauthored ) && $public && get_permalink( $before ) !== get_permalink( $post ) ) {
                $what |= self::LINK;
            }
        }
        $this->postChanged( $post, $what );
    }

    public function postStatusChanged( $new, $old = '', $post = null ): void {
        if ( ! $post instanceof \WP_Post || $new === $old ) {
            return;
        }
        // 發佈或下架改變了前後文章的連結。記下這次請求第一次轉換前的狀態：不是 publish 時，之前記下的位置不是請求開始時的已發佈位置
        // （新文章、草稿或排程文章發佈；REST 在發佈之後才寫分類），見 adjacentGroups()。
        if ( ( $new === 'publish' || $old === 'publish' ) && $this->ownAddress( $post ) && ! $this->globalPending() ) {
            $this->adjacentStatus[ (int) $post->ID ] ??= (string) $old;
            $this->adjacent[ (int) $post->ID ] ??= true;
        }
        foreach ( [ $new, $old ] as $status ) {
            $this->embeddedChanged( $post, (string) $status, $new === 'publish' && $old === 'future' );
        }
        $public = $this->publicPost( $post, (string) $new );
        $wasPublic = $this->publicPost( $post, (string) $old );
        if ( $public || $wasPublic ) {
            $this->postChanged( $post, self::publicChange( $public, $wasPublic, $old === 'new' ) );
        }
    }

    /** 內容上線或下架時，其他頁面會變的是什麼。剛建立的內容只可能新出現在清單裡，還沒有頁面顯示它或連到它。 */
    private static function publicChange( bool $public, bool $wasPublic, bool $created ): int {
        return $public === $wasPublic ? 0 : ( $created ? self::LISTED : self::LINK | self::LISTED );
    }

    /** 刪除前（分類關係仍在）立即計算；刪除後文章已查不到。 */
    public function postDeleting( $id, $post = null ): void {
        $post = $post instanceof \WP_Post ? $post : get_post( (int) $id );
        if ( $post instanceof \WP_Post ) {
            $this->embeddedChanged( $post );
        }
        if ( ! $post instanceof \WP_Post || ! $this->publicPost( $post ) ) {
            return;
        }
        if ( $this->ownAddress( $post ) ) {
            // before_delete_post 先觸發（分類關係還在）；deleted_post 時已記過，不再覆寫。
            $this->adjacentCapture( $post );
            $this->addUrls( self::postUrls( $post ) );
            $this->noteAddress( $post );
            $this->noteChange( (int) $post->ID, self::LINK );
            $this->groupedChanged( $post, self::PRICE );
            return;
        }
        $this->postChanged( $post, self::CONTENT );
    }

    /** 刪除圖片：核心在 delete_attachment 之後才移除 meta，先查出引用它的頁面，再沿用上層文章的規則。 */
    public function attachmentDeleting( $id, $post = null ): void {
        $post = $post instanceof \WP_Post ? $post : get_post( (int) $id );
        if ( $post instanceof \WP_Post && $post->post_type === 'attachment' ) {
            $this->attachmentReferencesChanged( $post );
        }
        $this->postDeleting( $id, $post );
    }

    /**
     * 編輯圖片的標題、說明或描述（核心更新附件時只觸發 attachment_updated，不經 wp_after_insert_post）：WooCommerce 商品相簿把標題與
     * 說明輸出在圖片屬性裡（燈箱顯示說明），頁面產生器的燈箱也會顯示描述。清除上層文章與引用它的頁面；只改上層文章（附加）時不清除。
     */
    public function attachmentUpdated( $id, $after = null, $before = null ): void {
        if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post || $after->post_type !== 'attachment' ) {
            return;
        }
        foreach ( [ 'post_title', 'post_excerpt', 'post_content' ] as $field ) {
            if ( (string) $after->$field !== (string) $before->$field ) {
                $this->postChanged( $after, self::CONTENT );
                $this->attachmentReferencesChanged( $after );
                return;
            }
        }
    }

    /**
     * 圖片檔案或尺寸改變、圖片被刪除：清除把它當成精選圖片、商品相簿或分類縮圖的頁面（媒體庫圖片不一定有公開的上層文章）。
     * 文章與分類各超過 100 筆時改為清除全站；同一張圖片在一次請求中只查詢一次。找不到引用時不做其他處理。
     */
    private function attachmentReferencesChanged( \WP_Post $attachment ): void {
        global $wpdb;
        $id = (int) $attachment->ID;
        if ( $id <= 0 || isset( $this->attachments[ $id ] ) || $this->globalPending() || ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return;
        }
        $this->attachments[ $id ] = true;
        $limit = self::MAX_REFERENCES + 1;
        // featured：這張圖片是不是該文章的精選圖片（上一篇／下一篇也顯示精選圖片，商品相簿不會）。
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, MAX( meta_key = '_thumbnail_id' ) AS featured FROM {$wpdb->postmeta}
            WHERE ( meta_key = '_thumbnail_id' AND meta_value = %s )
                OR ( meta_key = '_product_image_gallery' AND FIND_IN_SET( %s, meta_value ) )
            GROUP BY post_id LIMIT %d",
            (string) $id,
            (string) $id,
            $limit
        ) );
        $termIds = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT term_id FROM {$wpdb->termmeta} WHERE meta_key = 'thumbnail_id' AND meta_value = %s LIMIT %d",
            (string) $id,
            $limit
        ) );
        $rows = is_array( $rows ) ? $rows : [];
        $termIds = is_array( $termIds ) ? $termIds : [];
        if ( count( $rows ) > self::MAX_REFERENCES || count( $termIds ) > self::MAX_REFERENCES ) {
            $this->mark( 'attachment ' . $id );
            return;
        }
        // 只是補產生缺少的圖片尺寸（generatingSizes()）：只清用到這張圖片的頁面，不查前後文章。
        $resizing = self::generatingSizes();
        foreach ( $rows as $row ) {
            $postId = is_object( $row ) ? (int) ( $row->post_id ?? 0 ) : 0;
            $post = $postId > 0 && $postId !== $id ? get_post( $postId ) : null;
            if ( $post instanceof \WP_Post && ! $resizing ) {
                $this->embeddedChanged( $post );
            }
            if ( ! $post instanceof \WP_Post || ! $this->publicPost( $post ) ) {
                continue;
            }
            $this->postChanged( $post, $resizing ? 0 : self::SHOWN );
            if ( $resizing ) {
                continue;
            }
            // 換檔案、編輯或刪除精選圖片：前後文章顯示的縮圖也換了（與 postMetaChanged() 的 _thumbnail_id 相同）。
            if ( ! empty( $row->featured ) && $this->ownAddress( $post ) && ! $this->globalPending() ) {
                $this->adjacentShown[ $postId ] = true;
                $this->adjacent[ $postId ] ??= true;
            }
        }
        foreach ( $termIds as $termId ) {
            $term = get_term( (int) $termId );
            if ( $term instanceof \WP_Term && is_taxonomy_viewable( $term->taxonomy ) ) {
                $this->addUrls( self::termThumbnailUrls( $term ) );
            }
        }
    }

    /**
     * 正在替圖片補產生缺少的尺寸：不換檔案，舊尺寸的檔案也留著，前後文章快取裡的縮圖照常顯示。
     * - 前台依需求補產生（resizingOnDemand()）：只有同時換了檔案時才會問到這裡（見 postMetaChanged()）。
     * - WooCommerce 的背景重新產生：改商品圖片尺寸、換佈景或在工具頁重新產生縮圖之後，媒體庫的每張圖片各一個 admin-ajax 請求
     *   （wp_ajax_ 與 wp_ajax_nopriv_wp_<網站 ID>_wc_regenerate_images）或 WP-Cron 請求（wp_<網站 ID>_wc_regenerate_images_cron），
     *   只產生缺少的尺寸（class-wc-regenerate-images-request.php:31-34、92-194，wp-async-request.php:57-60，wp-background-process.php:58-61）。
     * 其他重新產生縮圖的工具可能先刪除舊尺寸的檔案，照樣清除前後文章。
     */
    private static function generatingSizes(): bool {
        if ( self::resizingOnDemand() ) {
            return true;
        }
        $regenerate = 'wp_' . get_current_blog_id() . '_wc_regenerate_images';
        return doing_action( 'wp_ajax_' . $regenerate ) || doing_action( 'wp_ajax_nopriv_' . $regenerate ) || doing_action( $regenerate . '_cron' );
    }

    /**
     * 前台依需求補產生圖片尺寸：WooCommerce 的 maybe_resize_image()（wp_get_attachment_image_src 篩選器，class-wc-regenerate-images.php:39、
     * 379-463），以及掛在 image_downsize 篩選器的即時縮圖外掛（wp_get_attachment_image_src() 先在 image_downsize() 套用這個篩選器，
     * media.php:220，之後才套用 wp_get_attachment_image_src，1119）。
     */
    private static function resizingOnDemand(): bool {
        return doing_filter( 'wp_get_attachment_image_src' ) || doing_filter( 'image_downsize' );
    }

    /**
     * 新增的 meta。WooCommerce 第一次儲存缺少某些欄位的商品或變體時會補寫空值（例如 11.3 以前，每個沒有自己圖片的變體第一次因訂單
     * 扣庫存時補寫 _thumbnail_id = 0）：有沒有這一列，頁面都相同，不清除。價格的 0 是免費，不算空值。把圖片拿掉是更新或刪除。
     */
    public function postMetaAdded( $metaId, $postId = 0, $key = '', $value = null ): void {
        $empty = $value === '' || $value === [] || ( is_numeric( $value ) && (float) $value === 0.0 && ! in_array( $key, self::PRODUCT_PRICES, true ) );
        if ( ! $empty || ! ( in_array( $key, self::RENDERED_POST_META, true ) || self::seoMeta( (string) $key ) ) ) {
            $this->postMetaChanged( $metaId, $postId, $key, $value, true );
        }
    }

    /**
     * WooCommerce 同步可變與組合商品的價格時，先刪除全部 _price 再逐筆加回，每次儲存商品或它的變體都做一次：記下原本的，changedTags() 再看
     * 有沒有不同。
     */
    public function postMetaDeleting( $metaIds, $postId = 0, $key = '' ): void {
        $post = $key === '_price' ? get_post( (int) $postId ) : null;
        if ( $post instanceof \WP_Post && $post->post_type === 'product' ) {
            $this->pricesBefore[ (int) $post->ID ] ??= self::prices( (int) $post->ID );
        }
    }

    /** 商品現在的價格；可變與組合商品有好幾個，順序不一定相同。 */
    private static function prices( int $productId ): array {
        $prices = array_map( 'strval', (array) get_post_meta( $productId, '_price' ) );
        sort( $prices, SORT_STRING );
        return $prices;
    }

    /** SEO 外掛印在頁首的欄位（SEO_META）。 */
    private static function seoMeta( string $key ): bool {
        return in_array( $key, self::SEO_META, true ) || preg_match( self::SEO_META_PREFIXES, $key ) === 1;
    }

    /** 這個 meta 改變時，其他頁面會變的是什麼。SEO 欄位與頁面範本只影響自己的頁面。 */
    private static function metaChange( string $key, bool $added ): int {
        if ( in_array( $key, [ ...self::PRODUCT_PRICES, '_wc_average_rating', '_wc_review_count' ], true ) ) {
            return self::PRICE;
        }
        if ( in_array( $key, [ ...self::OWN_PAGE_META, self::BLOCKSY_META ], true ) || self::seoMeta( $key ) ) {
            return 0;
        }
        if ( in_array( $key, self::ATTACHMENT_FILE_META, true ) ) {
            // 第一次寫入檔案與尺寸的是剛上傳的圖片，還沒有地方用到；只是補產生缺少的尺寸時，舊尺寸照常顯示。
            return ( $added && $key !== '_wp_attachment_image_alt' ) || self::generatingSizes() ? 0 : self::CONTENT;
        }
        // 卡片上的屬性是分類法的詞彙，改變時另有分類關係（termChange()）。
        return $key === '_product_attributes' ? self::CONTENT : self::SHOWN;
    }

    public function postMetaChanged( $metaId, $postId = 0, $key = '', $value = null, bool $added = false ): void {
        $postId = (int) $postId;
        $key = is_scalar( $key ) ? (string) $key : '';
        if ( $postId <= 0 ) {
            // 刪除圖片時核心一次移除所有文章的精選圖片（object_id 為 0，$value 為圖片 ID）。delete_attachment 已查出
            // 引用的文章時只清那些文章；否則無法得知是哪些文章，清除全站。
            if ( $key === '_thumbnail_id' && ! empty( $metaId ) && ! ( is_numeric( $value ) && isset( $this->attachments[ (int) $value ] ) ) ) {
                $this->mark( $key . ( is_numeric( $value ) ? ' ' . $value : '' ) );
            }
            return;
        }
        $post = get_post( $postId );
        // 沒有自己頁面的內容常把全部資料放在欄位裡。編輯鎖定與最後編輯者在打開編輯畫面時寫入，不是內容。
        if ( $post instanceof \WP_Post && ! in_array( $key, [ '_edit_lock', '_edit_last' ], true ) ) {
            $this->embeddedChanged( $post );
        }
        if ( ! ( $post instanceof \WP_Post ) || ! $this->publicPost( $post ) ) {
            return;
        }
        if ( in_array( $key, [ '_stock', '_stock_status' ], true ) && in_array( $post->post_type, [ 'product', 'product_variation' ], true ) ) {
            $this->markWooStock( $post, $key === '_stock_status' );
            return;
        }
        if ( isset( $this->stockProducts[ $postId ] ) && doing_action( 'shutdown' ) && in_array( $key, self::PRODUCT_PRICES, true ) ) {
            // A child stock write can make Woo rebuild the parent's derived prices at shutdown.
            $this->deferredPriceWrites[ $postId ] = true;
            return;
        }
        // 訪客打開頁面時補產生缺少的圖片尺寸：不清除任何頁面。正在產生的這一頁用的就是新的尺寸，其他頁面引用的檔案都還在。商品圖都缺一種
        // 尺寸的商店，每個商品第一次被打開，否則就清一次首頁、商店頁與它的分類。Customizer 預覽產生的尺寸只在預覽使用，也一樣。
        // 換檔案（_wp_attached_file）照常清除；改尺寸設定時由設定本身清除全站。
        if ( $key === '_wp_attachment_metadata' && $post->post_type === 'attachment' && self::resizingOnDemand() ) {
            return;
        }
        if ( $key !== '' && $key[0] !== '_' && ! str_starts_with( $key, 'rank_math_' ) ) {
            $this->customFields[ $postId ] = true;
        }
        // JetThemeCore 的頁面範本用哪個頁首、內容與頁尾；_layout 這個名稱很常見，其他類型的不算。
        $rendered = in_array( $key, self::RENDERED_POST_META, true ) || self::seoMeta( $key ) || ( $key === self::BLOCKSY_META && self::editing() )
            || ( $key === '_layout' && $post->post_type === 'jet-page-template' );
        if ( apply_filters( 'ys_cache_rendered_post_meta', $rendered, $key, $post ) ) {
            $this->postChanged( $post, $key === '_price' && isset( $this->pricesBefore[ $postId ] ) ? 0 : self::metaChange( $key, $added ) );
            // 精選圖片也顯示在前後文章的上一篇／下一篇（Blocksy、Storefront 商品、OceanWP 商品）。
            if ( $key === '_thumbnail_id' && $this->ownAddress( $post ) && ! $this->globalPending() ) {
                $this->adjacentShown[ $postId ] = true;
                $this->adjacent[ $postId ] ??= true;
            }
            if ( $post->post_type === 'attachment' && in_array( $key, self::ATTACHMENT_FILE_META, true ) ) {
                $this->attachmentReferencesChanged( $post );
            }
        }
    }

    public function wooQuantityChanged( $product ): void {
        $productId = $product instanceof \WC_Product ? $product->get_id() : $product;
        if ( is_int( $productId ) && $productId > 0 ) {
            $this->markWooStock( get_post( $productId ), false );
        }
    }

    public function wooAvailabilityChanged( $productId ): void {
        if ( is_numeric( $productId ) && (int) $productId > 0 ) {
            $this->markWooStock( get_post( (int) $productId ), true );
        }
    }

    public function wooParentPricesSynced( $productId ): void {
        unset( $this->deferredPriceWrites[ (int) $productId ] );
    }

    /** Woo CRUD 儲存前記下變更的欄位（儲存完成後 get_changes() 已清空）。新商品還沒有 ID，一律視為內容變更。 */
    public function wooProductSaving( $product ): void {
        if ( $product instanceof \WC_Product && $product->get_id() > 0 ) {
            $this->wooChanges[ $product->get_id() ] = array_keys( $product->get_changes() );
        }
    }

    /**
     * Woo CRUD 儲存完成（新增、更新商品或變體）：比照一般商品儲存清除商品的相關網址，變體清所屬商品。
     * wc_update_product_stock() 扣庫存時也會儲存商品：只改庫存與銷量欄位的儲存交給庫存 hook，維持庫存範圍。
     */
    public function wooProductSaved( $productId ): void {
        $productId = (int) $productId;
        $changes = $this->wooChanges[ $productId ] ?? null;
        unset( $this->wooChanges[ $productId ] );
        if ( $productId <= 0 || ( $changes !== null && ! array_diff( $changes, self::WOO_STOCK_PROPS ) ) ) {
            return;
        }
        $post = get_post( $productId );
        if ( $post instanceof \WP_Post && $this->publicPost( $post ) ) {
            $what = $changes === null ? self::SHOWN : 0;
            foreach ( $changes ?? [] as $field ) {
                $what |= self::PRODUCT_CHANGES[ $field ] ?? self::SHOWN;
            }
            $this->edited[ $productId ] = true;
            $this->postChanged( $post, $what );
        }
    }

    private function markWooStock( ?\WP_Post $post, bool $availability ): void {
        if ( ! $this->invalidatePages || ! $post || ! $this->publicPost( $post ) ) {
            return;
        }
        $own = $post->post_type === 'product';
        if ( $post->post_type === 'product_variation' ) {
            $post = $post->post_parent > 0 ? get_post( $post->post_parent ) : null;
        }
        if ( $post && $post->post_type === 'product' && $this->publicPost( $post ) ) {
            $this->stockProducts[ $post->ID ] = $availability || ( $this->stockProducts[ $post->ID ] ?? false );
            if ( $availability ) {
                $this->availability[ $post->ID ] = $own || ( $this->availability[ $post->ID ] ?? false );
            }
            // 組合商品頁列出子商品的庫存與購買欄位；有貨狀態改變時也清組合商品出現的列表（設定「隱藏缺貨商品」時，列表上的價格區間
            // 只算有貨的子商品）。
            foreach ( $this->globalPending() ? [] : $this->groupedParents( (int) $post->ID ) as $parentId ) {
                $this->stockProducts[ $parentId ] = $availability || ( $this->stockProducts[ $parentId ] ?? false );
                if ( $availability ) {
                    $this->availability[ $parentId ] ??= false;
                }
            }
        }
    }

    /**
     * 包含這個商品的公開組合商品（grouped）。子商品沒有指向組合商品的欄位，從組合商品的 _children（序列化的子商品 ID）反查：
     * LIKE 也會比對到陣列索引，解開後確認是子商品。超過 100 個時改為清除全站。
     */
    private function groupedParents( int $productId ): array {
        global $wpdb;
        if ( isset( $this->groupedParents[ $productId ] ) ) {
            return $this->groupedParents[ $productId ];
        }
        $this->groupedParents[ $productId ] = [];
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return [];
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_children' AND meta_value LIKE %s LIMIT %d",
            '%' . $wpdb->esc_like( 'i:' . $productId . ';' ) . '%',
            self::MAX_REFERENCES + 1
        ) );
        $rows = is_array( $rows ) ? $rows : [];
        if ( count( $rows ) > self::MAX_REFERENCES ) {
            $this->mark( 'product ' . $productId );
            return [];
        }
        $parents = [];
        foreach ( $rows as $row ) {
            $parentId = (int) ( $row->post_id ?? 0 );
            $children = maybe_unserialize( $row->meta_value ?? '' );
            if ( ! is_array( $children ) || ! in_array( $productId, $children, true ) ) {
                continue;
            }
            $parent = get_post( $parentId );
            if ( $parent instanceof \WP_Post && $parent->post_type === 'product' && $this->publicPost( $parent ) ) {
                $parents[] = $parentId;
            }
        }
        return $this->groupedParents[ $productId ] = $parents;
    }

    private function wooStockUrls(): array {
        $urls = array_map( 'get_permalink', array_keys( $this->stockProducts ) );
        // Polylang for WooCommerce：翻譯的商品共用庫存，其他語言的商品頁顯示的也是它。
        foreach ( array_keys( $this->stockProducts ) as $productId ) {
            array_push( $urls, ...self::translationUrls( $productId ) );
        }
        $catalogProducts = array_keys( array_filter( $this->stockProducts ) );
        if ( $catalogProducts ) {
            $urls[] = home_url( '/' );
            if ( function_exists( 'wc_get_page_permalink' ) ) {
                $urls[] = wc_get_page_permalink( 'shop' );
            }
            // 跟內容變更一樣清所有可公開瀏覽的商品分類法：分類、標籤、品牌（WooCommerce 9.6 起內建）與公開的商品屬性彙整都會列出
            // 這個商品或依有貨狀態篩掉它（含上層項目）。
            $taxonomies = array_values( array_filter( get_object_taxonomies( 'product' ),
                static fn ( $taxonomy ): bool => is_string( $taxonomy ) && is_taxonomy_viewable( $taxonomy ) ) );
            $terms = wp_get_object_terms( $catalogProducts, $taxonomies );
            foreach ( is_array( $terms ) ? $terms : [] as $term ) {
                if ( $term instanceof \WP_Term ) {
                    array_push( $urls, ...self::termUrls( $term ) );
                }
            }
            foreach ( $catalogProducts as $productId ) {
                array_push( $urls, ...self::languageUrls( 'post', $productId, [ self::archivePageId( 'product' ) ] ) );
            }
        }
        return self::unique( $urls );
    }

    /**
     * YS CART 的商品存檔。結帳扣庫存、取消訂單補回不經過這裡，YS CART 3.0.6 起另外通知（ys_cache_item_changed）；店家的匯入見 YS_CART_CATALOG。
     * - 只有庫存的欄位（其他外掛或自訂程式同步庫存）：清商品頁，以及連到它或印著它的購買按鈕的頁面，不清整站。值沒有變時 YS CART 照樣通知，
     *   而同步程式常常每次都重寫所有商品：上次的改變處理完了就不再清（dealtWith()）。沒有處理過的照樣清：3.0.5.1 的訂單不通知，
     *   3.0.6 的訂單沒有說是哪件商品，同步程式也可能中途被主機中止。有規格的商品例外：規格的庫存改變時，商品自己的時間不會變，也沒有事件。
     * - 其他欄位：清整站，商品卡片、組合與嵌入的按鈕都可能印著它。沒有列出欄位時也一樣：匯入檔改了規格的價格、庫存或啟用，
     *   YS CART 補發一次存檔，只說是哪件商品。
     */
    public function ysCartProductSaved( $productId, $changes = [], $update = false ): void {
        $fields = is_array( $changes ) ? array_diff( array_keys( $changes ), [ 'updated_at' ] ) : [];
        if ( ! $update || $fields === [] || array_diff( $fields, [ 'stock_qty', 'stock_reserved', 'low_stock_threshold' ] ) ) {
            $this->mark( (string) (int) $productId );
            return;
        }
        $changed = $changes['updated_at'] ?? null;
        if ( $this->dirty || count( $this->items ) > self::MAX_URLS || self::dealtWith( $changed ) ) {
            return;
        }
        $urls = self::ysCartProductUrls( (int) $productId );
        if ( $urls === null ) {
            $this->mark( (string) (int) $productId );
        } elseif ( ! self::dealtWith( $changed, (int) $productId ) ) {
            $this->itemsChanged( $urls, $productId );
        }
    }

    /**
     * 這個時間（網站時區，current_time( 'mysql' ) 的寫法）的改變已經處理完了：之後清除過整站，或（有給編號時）處理過這件商品；或它早於任何
     * 一份還有效的副本：最久留 MAX_TTL，多算一小時。看不懂時間或沒有紀錄時不算；同一秒分不出先後，紀錄在未來（系統時鐘往回調過）也不算。
     */
    private static function dealtWith( $changed, int $productId = 0 ): bool {
        $then = is_string( $changed ) ? \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $changed, wp_timezone() ) : false;
        $time = $then === false ? 0 : $then->getTimestamp();
        // 日光節約結束的那一小時，同一個當地時間出現兩次：算後面那一次。前面那一次的改變在時鐘走過之前，每次同步都再清一次，不會漏掉。
        if ( $time > 0 && $then->setTimestamp( $time + 3600 )->format( 'Y-m-d H:i:s' ) === $changed ) {
            $time += 3600;
        }
        if ( $time <= 0 || $time < time() - YSCacheEarlyStore::MAX_TTL - 3600 ) {
            return $time > 0;
        }
        if ( $productId > 0 ) {
            $done = is_callable( [ YSCacheSettingsRepo::class, 'itemTime' ] ) ? YSCacheSettingsRepo::itemTime( $productId ) : 0;
        } else {
            $done = class_exists( YSCacheClears::class ) ? YSCacheClears::recent()[0]['last'] ?? 0 : 0;
        }
        return $done > $time && $done <= time();
    }

    /**
     * 這次清除的網址包含這件商品自己的每一個網址。編號也可能是其他外掛給的（itemsChanged()），它給的網址可以是自己的頁面，或只是兩個網址之中的一個：
     * 那時商品頁沒有清，不能記成處理完了。
     */
    private function clearsProduct( int $id ): bool {
        $own = $this->givenUrls( self::ysCartProductUrls( $id ) );
        return $own !== [] && array_diff( $own, array_keys( $this->items ) ) === [];
    }

    /**
     * YS CART 商品的網址。代稱是中文，或關閉友善連結時，YS CART 連到 /shop/?product=；/shop/<代稱>/ 一樣打得開（搬家前的舊連結），兩種都有副本。
     * 前一種去掉查詢字串就是商店頁：連到商店頁的頁面都會清，等於大半個網站。
     *
     * @return string[]|null 沒有這件商品時是空的。不知道是哪些頁面時是 null：YS CART 的介面不同或出錯，或組合購開著（3.0.6 起，預設關閉；
     *                       組合的頁面與卡片看成員的庫存決定能不能買，頁面上卻看不出含有哪些成員）。
     */
    private static function ysCartProductUrls( int $id ): ?array {
        $model = 'YangSheep\Ecommerce\Models\YSProduct';
        $resolver = 'YangSheep\Ecommerce\Services\Setup\YSPageResolver';
        $routing = 'YangSheep\Ecommerce\Bootstrap\YSShopRoutingBootstrap';
        $combos = 'YangSheep\Ecommerce\Services\Combo\YSComboFeature';
        try {
            if ( is_callable( [ $combos, 'enabled' ] ) && $combos::enabled() ) {
                return null;
            }
            $product = $model::find( $id );
            if ( ! is_object( $product ) ) {
                return [];
            }
            $slug = (string) ( $product->slug ?? '' );
            $urls = [ (string) $resolver::product_preview_url( $slug, $id ) ];
            return $slug === '' ? $urls : [ ...$urls, home_url( '/' . (string) $routing::route_base() . '/' . $slug . '/' ) ];
        } catch ( \Throwable $failure ) {
            return null;
        }
    }

    /** 自己改了分類的外掛補觸發 WordPress 的動作時，常常只給編號：從編號查出是哪個分類法。 */
    private static function givenTaxonomy( $termId, $taxonomy ): string {
        if ( is_string( $taxonomy ) && $taxonomy !== '' ) {
            return $taxonomy;
        }
        $term = get_term( (int) $termId );
        return $term instanceof \WP_Term ? $term->taxonomy : '';
    }

    /** 分類名稱會出現在選單、麵包屑與篩選器，新增、編輯或刪除時清除全站。 */
    public function termChanged( $termId, $taxonomyId = 0, $taxonomy = '' ): void {
        $taxonomy = self::givenTaxonomy( $termId, $taxonomy );
        // woodmart_slider、slide-page：WoodMart 與 Avada 的一組投影片，寬高、箭頭等設定存在詞彙裡，任何頁面都可能放著它。
        if ( $taxonomy !== '' && ( is_taxonomy_viewable( $taxonomy ) || in_array( $taxonomy, [ 'product_visibility', 'woodmart_slider', 'slide-page' ], true ) ) ) {
            $this->mark( $taxonomy . ' ' . (int) $termId );
            return;
        }
        // 沒有自己頁面的內容的分組（常見問題的分類）：名稱印在列出它們的頁面上。
        $object = $taxonomy !== '' ? get_taxonomy( $taxonomy ) : false;
        foreach ( $object ? (array) $object->object_type : [] as $type ) {
            $this->embeddedTypeChanged( (string) $type );
        }
    }

    /**
     * 詞彙改名、改代稱或說明：與新增、刪除相同，另外 WooCommerce 屬性詞彙沒有彙整頁時也清除全站——它的名稱出現在用到它的商品頁
     *（其他資訊、變化選單）與商店、分類頁的屬性篩選。新增的值還沒有商品，刪除時由分類關係清除用到它的商品，所以只有編輯要這樣做。
     */
    public function termEdited( $termId, $taxonomyId = 0, $taxonomy = '' ): void {
        $taxonomy = self::givenTaxonomy( $termId, $taxonomy );
        if ( str_starts_with( $taxonomy, 'pa_' ) ) {
            $this->mark( $taxonomy . ' ' . (int) $termId );
            return;
        }
        $this->termChanged( $termId, $taxonomyId, $taxonomy );
    }

    /** 新增的詞彙：隨後寫入的 order 是初始值，不是排序改變（見 termMetaChanged()）。 */
    public function termCreating( $termId ): void {
        $this->orderSkip[ (int) $termId ] = true;
    }

    /**
     * 文章加入或移出分類之前：記下目前的固定網址。固定網址含分類段時，換分類之後舊網址就不會在 shutdown 算出的網址裡；
     * 沒有分類段時與之後算出的是同一個網址，flush 時丟掉。每篇文章每次請求只記一次。
     * 只看可能出現在網址裡的分類法：公開（public，固定網址可以用不公開查詢的分類段，例如 Custom Post Type Permalinks）
     * 或可公開瀏覽，而且註冊給這個文章類型（使用者或連結的分類 ID 可能與文章相同）。WooCommerce 的 product_visibility
     *（缺貨、補貨時改變）兩者皆否，照舊只當庫存變更處理。只記公開而且有自己網址的內容：清空回收桶、自動刪除回收桶、
     * 大量建立草稿不會因此清除全站。這次請求已確定清除全站時不再計算；超過 MAX_URLS 篇（批次編輯、匯入）時改為清除全站。
     */
    public function termRelationshipChanging( $postId, $taxonomyIds = [], $taxonomy = '' ): void {
        $id = (int) $postId;
        if ( $taxonomy === 'language' ) {
            $this->languageChanging( $id );
        }
        if ( $id <= 0 || array_key_exists( $id, $this->termPermalinks ) || ! is_string( $taxonomy ) || $this->globalPending() ) {
            return;
        }
        $type = get_taxonomy( $taxonomy );
        if ( ! $type || ( empty( $type->public ) && ! is_taxonomy_viewable( $taxonomy ) ) ) {
            return;
        }
        $post = get_post( $id );
        if ( ! ( $post instanceof \WP_Post ) || ! in_array( $post->post_type, (array) $type->object_type, true ) || ! $this->publicPost( $post ) || ! $this->ownAddress( $post ) ) {
            return;
        }
        if ( count( $this->termPermalinks ) >= self::MAX_URLS ) {
            $this->reason ??= 'many';
            $this->mark();
            return;
        }
        // 上一篇／下一篇：分類變更前的位置與詞彙（第一次分類變更時，資料庫還是舊的分類）。
        $this->adjacentCapture( $post );
        $link = get_permalink( $post );
        $this->termPermalinks[ $id ] = is_string( $link ) && $link !== '' ? $link : null;
        if ( $this->termPermalinks[ $id ] !== null && class_exists( YSCacheIntegrations::class ) ) {
            $this->termTranslations[ $id ] = YSCacheIntegrations::translatedUrls( [ $link ] )[ $link ] ?? [];
        }
    }

    /**
     * Polylang 改變文章的語言（language 分類）：wp_set_object_terms() 先加入新語言、再移除舊語言，所以第一次 add_term_relationship 時
     * 資料庫還是舊語言，shutdown 時算出的卻全是新語言的網址。這時先算出舊語言那一側：舊的固定網址、舊語言的首頁、文章列表頁或商店頁、
     * 作者與日期彙整、分類與翻譯。原本沒有語言的內容不算（polylangUrls() 會改成清每種語言）。每篇文章每次請求只算一次；
     * 文章被全站引用（首頁、文章列表頁、選單）時與換網址相同，清除全站。
     */
    private function languageChanging( int $id ): void {
        if ( isset( $this->languageMoves[ $id ] ) || $this->globalPending() || ! function_exists( 'pll_get_post_language' ) ) {
            return;
        }
        $post = get_post( $id );
        if ( ! $post instanceof \WP_Post || ! $this->publicPost( $post ) || ! $this->ownAddress( $post ) ) {
            return;
        }
        $this->languageMoves[ $id ] = true;
        // 上一篇／下一篇：舊語言的位置（第一次 add_term_relationship 時資料庫還是舊語言）。
        $this->adjacentCapture( $post );
        try {
            $language = pll_get_post_language( $id );
        } catch ( \Throwable $failure ) {
            return;
        }
        if ( is_string( $language ) && $language !== '' ) {
            $this->noteAddress( $post );
            $this->addUrls( self::postUrls( $post ) );
            $this->markIfReferenced( $post );
        }
    }

    /**
     * 刪除可公開瀏覽的分類（delete_term 會清除全站）：在 WordPress 逐篇改指派分類之前就標記。每種分類法都記下 ID：
     * wp_delete_term() 接著逐筆刪除它的 term meta，刪掉的 order 不是排序改變（見 termMetaChanged()）。
     */
    public function termDeleting( $term, $taxonomy = '' ): void {
        $this->orderSkip[ (int) $term ] = true;
        if ( is_string( $taxonomy ) && is_taxonomy_viewable( $taxonomy ) ) {
            $this->mark( $taxonomy . ' ' . (int) $term );
        }
    }

    /** 文章加入或移出分類：清除文章本身的相關網址，加上異動的分類彙整。 */
    public function termRelationshipChanged( $postId, $taxonomyIds = [], $taxonomy = '' ): void {
        $post = get_post( (int) $postId );
        $type = is_string( $taxonomy ) ? get_taxonomy( $taxonomy ) : false;
        if ( ! ( $post instanceof \WP_Post ) || ! $type || ! in_array( $post->post_type, (array) $type->object_type, true ) ) {
            return;
        }
        $this->embeddedChanged( $post );
        if ( ! $this->publicPost( $post ) ) {
            return;
        }
        $ids = array_values( array_filter( array_map( 'intval', (array) $taxonomyIds ) ) );
        if ( $taxonomy === 'product_visibility' && function_exists( 'wc_get_product_visibility_term_ids' ) ) {
            $outOfStockId = (int) ( wc_get_product_visibility_term_ids()['outofstock'] ?? 0 );
            if ( $outOfStockId && in_array( $outOfStockId, $ids, true ) ) {
                $this->markWooStock( $post, true );
                if ( ! array_diff( $ids, [ $outOfStockId ] ) ) {
                    return;
                }
            }
        }
        $this->postChanged( $post, self::termChange( $taxonomy, $ids ) );
        if ( is_taxonomy_viewable( $taxonomy ) ) {
            foreach ( $ids as $termTaxonomyId ) {
                $this->terms[ $termTaxonomyId ] = $taxonomy;
                $this->termPosts[ $termTaxonomyId ][ $post->post_type ] = $post;
            }
        }
    }

    /** 內容加入或移出這些詞彙時，其他頁面會變的是什麼。$ids 是 term_taxonomy_id。 */
    private static function termChange( string $taxonomy, array $ids ): int {
        switch ( $taxonomy ) {
            case 'product_shipping_class':
            case 'post_translations':
                return 0;
            case 'product_type':
                // 卡片上的按鈕（加入購物車、選擇規格）與價格。
                return self::PRICE;
            case 'language':
                return self::LINK | self::LISTED;
            case 'product_visibility':
                // 星等（rated-1 到 rated-5）；其他是目錄可見性與精選。
                $terms = function_exists( 'wc_get_product_visibility_term_ids' ) ? wc_get_product_visibility_term_ids() : [];
                $rated = array_filter( $terms, static fn ( $name ): bool => str_starts_with( (string) $name, 'rated-' ), ARRAY_FILTER_USE_KEY );
                return array_diff( $ids, array_map( 'intval', $rated ) ) === [] ? self::PRICE : self::SHOWN | self::LISTED;
        }
        return self::SHOWN | self::LISTED;
    }

    /**
     * 分類縮圖等會顯示的 term meta：清除該分類（含上層）、首頁與商店頁。SEO 外掛的分類欄位只出現在分類頁自己的頁首：只清該分類
     * （含上層）。Polylang 的字串翻譯與 WooCommerce 商品分類、品牌、屬性詞彙的排序出現在每一頁：清除全站。
     */
    public function termMetaChanged( $metaId, $termId = 0, $key = '' ): void {
        $key = is_scalar( $key ) ? (string) $key : '';
        if ( $key === self::POLYLANG_STRINGS ) {
            $this->mark( $key );
            return;
        }
        $term = get_term( (int) $termId );
        if ( ! $term instanceof \WP_Term ) {
            return;
        }
        // WooCommerce 依 order 排列商品分類、品牌與屬性詞彙（分類清單、篩選區塊、商品頁的屬性與變化選單），與拖曳排序
        // （woocommerce_after_set_term_order）一樣清除全站：只用 REST API、批次或 WP-CLI 改 menu_order 時只寫這個 term meta。
        // 屬性常常沒有彙整頁，所以不看分類法是否公開。這次請求新增或刪除的詞彙除外：新增時寫入、刪除時刪掉的 order 不是排序改變，
        // 新增與刪除依分類法是否公開處理（created_term、pre_delete_term 與分類關係）。
        if ( $key === 'order' && ( in_array( $term->taxonomy, [ 'product_cat', 'product_brand' ], true ) || str_starts_with( $term->taxonomy, 'pa_' ) ) ) {
            if ( ! isset( $this->orderSkip[ (int) $termId ] ) ) {
                $this->mark( $term->taxonomy . ' ' . (int) $termId );
            }
            return;
        }
        if ( ! is_taxonomy_viewable( $term->taxonomy ) ) {
            return;
        }
        $seo = self::seoMeta( $key );
        // display_type：WooCommerce 商品分類頁列出商品或子分類（只用 REST 或 WP-CLI 改時只寫 term meta）。product_count_* 是訂單與
        // 庫存重算時寫的。
        if ( apply_filters( 'ys_cache_rendered_term_meta', in_array( $key, [ 'thumbnail_id', 'display_type' ], true ) || $seo, $key, $term ) ) {
            $this->addUrls( $seo ? self::termUrls( $term ) : self::termThumbnailUrls( $term ) );
        }
    }

    public function commentEdited( $id ): void {
        $comment = get_comment( (int) $id );
        if ( $comment instanceof \WP_Comment ) {
            $this->commentSaved( (int) $id, $comment );
        }
    }

    public function commentStatusChanged( $new, $old = '', $comment = null ): void {
        if ( $comment instanceof \WP_Comment && $new !== $old && in_array( 'approved', [ $new, $old ], true ) ) {
            $this->publicCommentChanged( $comment );
        }
    }

    public function commentSaved( $id, $comment = null ): void {
        $comment ??= get_comment( (int) $id ); // 自己寫入留言的外掛補觸發動作時，常常只給編號。
        if ( $comment instanceof \WP_Comment && (string) $comment->comment_approved === '1' ) {
            $this->publicCommentChanged( $comment );
        }
    }

    private function publicCommentChanged( \WP_Comment $comment ): void {
        $post = get_post( (int) $comment->comment_post_ID );
        if ( $post instanceof \WP_Post && $this->publicPost( $post ) ) {
            $this->postChanged( $post, 0 );
        }
    }

    /**
     * 設定頁不改值按儲存時，核心以嚴格比較判斷（null 對 ''、整數對字串），值沒變也會觸發 updated_option。資料庫存的都是字串：
     * 新舊值都是純量（或 null）而且轉成字串相同時不算改變。陣列與物件由核心先比較過序列化的結果，有觸發就是改變了。
     * 討論設定的核取方塊（CHECKBOX_OPTIONS）以真假值比較：從沒儲存過討論設定的網站存著安裝時的 '0'，第一次儲存時沒勾的欄位
     * 以 null 改存成空值，畫面沒有變。
     */
    public function optionUpdated( $option, $old = null, $new = null ): void {
        if ( func_num_args() >= 3 && ( $old === null || is_scalar( $old ) ) && ( $new === null || is_scalar( $new ) ) &&
            ( (string) $old === (string) $new || ( in_array( $option, self::CHECKBOX_OPTIONS, true ) && (bool) $old === (bool) $new ) ) ) {
            return;
        }
        $this->optionChanged( $option );
    }

    public function optionChanged( $option ): void {
        if ( is_string( $option ) && ( preg_match( '/^(?:theme_mods_|widget_|ys_trp_|ys_tp_|ys_ec_page_|woocommerce_(?:cart|checkout|myaccount|shop)_page_id$)/', $option ) ||
            in_array( $option, self::APPEARANCE_OPTIONS, true ) || in_array( $option, self::WOO_OPTIONS, true )
            || in_array( $option, self::TRANSLATEPRESS_OPTIONS, true ) || $option === self::POLYLANG_OPTION || in_array( $option, self::CLOSED_SITE_OPTIONS, true )
            || in_array( $option, self::YS_CART_OPTIONS, true ) || ( $option === self::YS_CART_CATALOG && self::ysCartCatalogRequest() )
            || ( ( preg_match( self::PLUGIN_OPTIONS, $option ) === 1 || preg_match( self::BUILDER_OPTIONS, $option ) === 1
                || preg_match( self::OTHER_OPTIONS, $option ) === 1 || self::settingsPage( $option ) ) && self::editing() ) ) ) {
            $this->mark( $option );
        }
    }

    /**
     * 外掛或佈景的設定頁送到 wp-admin/options.php，改的是用 register_setting() 登記在那一組裡的選項。同一個請求順便寫下的暫存、排程與紀錄
     * 不在那一組，WordPress 自己的設定也不在這份名單（見 APPEARANCE_OPTIONS）。固定網址頁送給自己，不寫是哪一組，永遠是 permalink。
     */
    private static function settingsPage( string $option ): bool {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- 只看是哪一組設定，options.php 寫入之前已經驗證 nonce 與權限。
        $page = $GLOBALS['pagenow'] ?? '';
        $group = $page === 'options-permalink.php' ? 'permalink' : ( $page === 'options.php' && ( $_POST['action'] ?? '' ) === 'update' ? $_POST['option_page'] ?? null : null );
        $options = is_string( $group ) ? $GLOBALS['new_allowed_options'][ $group ] ?? null : null;
        return is_array( $options ) && in_array( $option, $options, true );
        // phpcs:enable
    }

    /** 店家在 YS CART 的匯入頁或商品 API 改商品。 */
    private static function ysCartCatalogRequest(): bool {
        $route = $GLOBALS['wp']->query_vars['rest_route'] ?? null;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只看是哪一個後台頁面，YS CART 自己驗證 nonce。
        return ( ( $_GET['page'] ?? '' ) === 'ys-ec-import-export'
            || ( is_string( $route ) && str_starts_with( $route, '/ys-ecommerce-headless/v1/admin/products/' ) ) ) && self::editing();
    }

    /**
     * 寫入沒有掛鉤的外掛的資料表（PLUGIN_TABLES），只算後台人員的變更：JetEngine 的自訂內容類型也收訪客送出的表單。執行之前還不知道有沒有
     * 改到東西，先記下來（tableWritten()）。WP Table Manager 的自動同步（sync）不算：後台只要開著一個分頁，每隔同步的間隔就把每張表格重寫
     * 一次，不管內容有沒有變。Rank Math 的轉址規則不看是誰：匯入在背景執行，沒有登入的使用者；訪客被轉走時只記次數，不會讓規則生效。
     */
    public function tableWriting( $query ) {
        global $wpdb;
        $this->tableWritten();
        if ( ! $this->dirty && is_string( $query )
            && preg_match( '/\A\s*(?:INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|UPDATE|DELETE\s+FROM)\s+`?(\w+)/i', $query, $match ) === 1
            && str_starts_with( $match[1], $wpdb->prefix ) ) {
            $table = substr( $match[1], strlen( $wpdb->prefix ) );
            if ( $table === self::RANK_MATH_REDIRECTS ) {
                $this->rankMathWritten = true;
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- 只看是不是自動同步，寫入之前由 WP Table Manager 驗證。
            } elseif ( preg_match( self::PLUGIN_TABLES, $table ) === 1 && self::editing() && ! ( str_starts_with( $table, 'wptm_' ) && ( $_POST['sync'] ?? '' ) === '1' ) ) {
                $this->tableQuery = $query;
                $this->tableReason = class_exists( YSCacheClears::class ) ? YSCacheClears::hook( $table ) : '';
            }
        }
        return $query;
    }

    /**
     * 寫入外掛資料表的 SQL 執行過了：真的改到了才清除。WPLoyalty 每次打開後台頁都執行同樣的 UPDATE，JetEngine 刪除每一篇文章時都清一次
     * 關聯，平常一列都沒有改到。WordPress 先套 query 篩選器才把 rows_affected 歸零，所以下一條查詢進來時讀到的是上一條的。外掛直接以
     * $wpdb->query() 寫入中文時，WordPress 在執行之前先插進查欄位編碼的查詢：最後執行的還不是那條 SQL，繼續等。
     */
    private function tableWritten(): void {
        global $wpdb;
        if ( $this->tableQuery === null ) {
            return;
        }
        if ( (int) $wpdb->rows_affected > 0 ) {
            $this->dirty = true;
            $this->reason ??= $this->tableReason;
        } elseif ( $wpdb->last_query !== $this->tableQuery ) {
            return;
        }
        $this->tableQuery = null;
    }

    /** 外掛刪掉了頁面連到的檔案，由後台人員儲存設定觸發。這是篩選器，原樣回傳設定的值。 */
    public function assetsDeleted( $value ) {
        $this->markByEditor();
        return $value;
    }

    /**
     * PixelYourSite 把設定存在自己的資料表，其他時候也寫入：從它的設定表單判斷，條件與它的處理器相同（權限與它自己的 nonce），外站偽造的
     * 請求不會觸發清除。
     */
    public function pixelYourSiteRequest(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 下面以 wp_verify_nonce() 驗證。
        $nonce = isset( $_REQUEST['pys'], $_REQUEST['_wpnonce'] ) && is_string( $_REQUEST['_wpnonce'] ) ? wp_unslash( $_REQUEST['_wpnonce'] ) : '';
        if ( $nonce !== '' && current_user_can( 'manage_pys' ) && wp_verify_nonce( $nonce, 'pys_save_settings' ) ) {
            $this->mark( 'pixelyoursite' );
        }
    }

    /** Rank Math 儲存了一條轉址規則：來源有好幾個，各有比對方式（沒有時是 exact）。 */
    public function rankMathRedirectSaved( $redirection, $settings = null ): void {
        if ( ! is_array( $settings ) || ( $settings['status'] ?? 'active' ) !== 'active' || ! is_array( $settings['sources'] ?? null ) ) {
            return;
        }
        foreach ( $settings['sources'] as $source ) {
            if ( is_array( $source ) && is_string( $source['pattern'] ?? null ) ) {
                $this->redirectAdded( $source['pattern'], in_array( $source['comparison'] ?? '', [ '', 'exact' ], true ) );
            }
        }
    }

    public function rankMathScheduled(): void {
        $this->rankMathWritten = true;
    }

    /** 這次請求讓哪些 Rank Math 的規則生效：啟用中，而且更新時間（網站的時間）在請求開始之後。 */
    private function rankMathRedirects(): void {
        global $wpdb;
        $since = wp_date( 'Y-m-d H:i:s', (int) ( $_SERVER['REQUEST_TIME'] ?? time() ) );
        $rules = $wpdb->get_col( $wpdb->prepare( 'SELECT sources FROM `' . $wpdb->prefix . self::RANK_MATH_REDIRECTS . "` WHERE status = 'active' AND updated >= %s LIMIT %d", $since, self::MAX_URLS + 1 ) );
        if ( count( $rules ) > self::MAX_URLS ) {
            $this->mark( self::RANK_MATH_REDIRECTS );
            return;
        }
        foreach ( $rules as $sources ) {
            $this->rankMathRedirectSaved( null, [ 'sources' => maybe_unserialize( $sources ) ] );
        }
    }

    /** Redirection 新增或修改了一條規則。 */
    public function redirectionSaved( $id, $redirect = null ): void {
        if ( $redirect instanceof \Red_Item && $redirect->is_enabled() ) {
            $this->redirectAdded( (string) $redirect->get_url(), ! $redirect->is_regex() );
        }
    }

    public function redirectionEnabled( $id ): void {
        $this->redirectionSaved( $id, class_exists( '\Red_Item' ) ? \Red_Item::get_by_id( (int) $id ) : null );
    }

    /**
     * 新的轉址規則：來源可能還是公開的內容，存著的頁面不清掉，訪客就一直看到它而不會被轉走。固定的來源清那個網址；以樣式比對的來源算不出
     * 有哪些網址，清除全站。含查詢字串的來源不清：那些網址不送出存著的頁面。
     */
    private function redirectAdded( string $source, bool $exact ): void {
        $source = trim( $source );
        if ( $source === '' ) {
            return;
        }
        if ( ! $exact ) {
            $this->mark();
            return;
        }
        $parts = wp_parse_url( $source );
        if ( ! is_array( $parts ) || ! isset( $parts['path'] ) || isset( $parts['query'] ) ) {
            return;
        }
        $path = trim( self::encodedPath( $parts['path'] ), '/' );
        // WordPress 裝在子目錄時，Redirection 的來源包含子目錄，Rank Math 的不含。
        $base = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
        if ( $base !== '' && str_starts_with( $path . '/', $base . '/' ) ) {
            $path = ltrim( substr( $path, strlen( $base ) ), '/' );
        }
        $this->addUrls( [ home_url( $path === '' ? '/' : user_trailingslashit( '/' . $path ) ) ] );
    }

    /** 與 WordPress 產生的固定網址相同的寫法：非英文字以小寫十六進位編碼。 */
    private static function encodedPath( string $path ): string {
        return (string) preg_replace_callback( '/%[0-9A-Fa-f]{2}|[^\x21-\x7e]+/',
            static fn ( array $part ): string => strtolower( $part[0][0] === '%' ? $part[0] : rawurlencode( $part[0] ) ), $path );
    }

    /**
     * ACF 存檔完成後（acf/save_post 優先序 20）：非數字且非 user_／term_／comment_／block_ 開頭的 post_id（例如 options 或自訂選項頁 ID）
     * 視為全站選項頁變更，清除全站。前台的 acf_form() 也會觸發這個掛鉤，因此要求目前使用者具備 edit_posts 權限，避免訪客或一般會員清掉全站。
     */
    public function acfSaved( $postId = '' ): void {
        if ( ! is_string( $postId ) || ! function_exists( 'current_user_can' ) || ! current_user_can( 'edit_posts' ) ) {
            return;
        }
        $id = trim( $postId );
        if ( $id === '' || is_numeric( $id ) ) {
            return;
        }
        $lower = strtolower( $id );
        foreach ( [ 'user_', 'term_', 'comment_', 'block_' ] as $prefix ) {
            if ( str_starts_with( $lower, $prefix ) ) {
                return;
            }
        }
        $this->mark( $id );
    }

    /**
     * 舊版 SEO Pack 存下基底 slug 的翻譯（/de/product-category/ → /de/produkt-kategorie/），自動翻譯也會：網址換了，清除全站。
     * 自動翻譯在翻譯後的標籤與商品分類彙整頁每次渲染都再存一次，多存一筆以翻譯後的 slug 為原文的資料，讀取時又被它自己的篩選器濾掉：
     * 網站讀到的值（$old 也是這樣讀到的）沒有變就不清除，否則每次有人開這些頁面都會清掉全站。
     */
    public function baseSlugsSaved( $old, $new = null, $option = '' ): void {
        if ( is_string( $option ) && $option !== '' && get_option( $option ) !== $old ) {
            $this->mark();
        }
    }

    /** Fluent Forms 停用表單、改名、存自訂 CSS 時沒有掛鉤，從它的 REST API 請求判斷；權限由它自己檢查，被拒絕的請求不算。 */
    public function fluentFormsRequest( $response, $handler = null, $request = null ) {
        if ( $request instanceof \WP_REST_Request && ! is_wp_error( $response ) && ( ! $response instanceof \WP_HTTP_Response || $response->get_status() < 400 )
            && in_array( $request->get_method(), [ 'POST', 'PUT', 'PATCH', 'DELETE' ], true ) && preg_match( self::FLUENT_FORM_ROUTES, $request->get_route() ) ) {
            $this->mark( $request->get_route() );
        }
        return $response;
    }

    /** Woo Discount Rules 的規則存在自己的資料表；管理員透過 wdr_ajax 儲存、切換、刪除、複製或匯入規則時清除全站。 */
    public function discountRulesRequest(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- 只決定是否清除快取，規則異動由 Woo Discount Rules 自行驗證。
        $action = $_POST['action'] ?? '';
        $method = $_POST['method'] ?? '';
        // phpcs:enable
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) === 'POST' && $action === 'wdr_ajax' && is_string( $method )
            && preg_match( self::DISCOUNT_RULE_METHODS, $method ) && current_user_can( 'manage_woocommerce' ) ) {
            $this->mark( $action . ' ' . $method );
        }
    }

    /**
     * WooCommerce 後台的稅率表以 AJAX 儲存，不經過 woocommerce_settings_saved，只改郵遞區號或城市時也沒有任何掛鉤。與它的處理器相同，
     * 權限與它自己的 nonce（依稅率類別）都通過時清除全站，外站偽造的請求不會觸發清除。
     */
    public function taxRatesRequest(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- 下面以 wp_verify_nonce() 驗證。
        $nonce = isset( $_POST['wc_tax_nonce'] ) && is_string( $_POST['wc_tax_nonce'] ) ? wp_unslash( $_POST['wc_tax_nonce'] ) : '';
        $class = isset( $_POST['current_class'] ) && is_string( $_POST['current_class'] ) ? wp_unslash( $_POST['current_class'] ) : '';
        // phpcs:enable
        if ( $nonce !== '' && wp_verify_nonce( $nonce, 'wc_tax_nonce-class:' . $class ) && current_user_can( 'manage_woocommerce' ) ) {
            $this->mark();
        }
    }

    /** WooCommerce 的狀態工具「Delete WooCommerce tax rates」直接清空稅率表，不觸發任何稅率掛鉤。其他工具不影響頁面內容。 */
    public function statusToolExecuted( $tool ): void {
        if ( is_array( $tool ) && ( $tool['id'] ?? '' ) === 'delete_taxes' && ! empty( $tool['success'] ) ) {
            $this->mark( $tool['id'] );
        }
    }

    /**
     * TranslatePress SEO Pack 儲存或刪除 slug 翻譯的 AJAX 請求：只在權限與 TranslatePress 自己的 nonce 都通過時清除全站，
     * 外站偽造的請求不會觸發清除。動作與 nonce 名稱和 TranslatePress 的處理器相同（String Translation 的
     * string_translation_save_strings_<類型>、string_translation_delete_strings）。文章 slug（postslug）只有 SEO Pack 編輯器的
     * 處理器會儲存，它只接受 postslug_save_translations；String Translation 的 postslug 儲存是空函式，不會改任何東西。
     */
    public function slugTranslationRequest(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- 下面以 wp_verify_nonce() 驗證。
        $action = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? $_POST['action'] : '';
        $nonce = isset( $_POST['security'] ) && is_string( $_POST['security'] ) ? $_POST['security'] : '';
        // phpcs:enable
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || $nonce === ''
            || ! current_user_can( apply_filters( 'trp_translating_capability', 'manage_options' ) ) ) {
            return;
        }
        $nonces = [];
        foreach ( self::SLUG_TRANSLATION_TYPES as $type ) {
            if ( $action === 'trp_save_translations_' . $type ) {
                $nonces[] = $type === 'postslug' ? 'postslug_save_translations' : 'string_translation_save_strings_' . $type;
            } elseif ( $action === 'trp_string_translation_delete_' . $type ) {
                $nonces[] = 'string_translation_delete_strings';
            }
        }
        foreach ( $nonces as $name ) {
            if ( wp_verify_nonce( $nonce, $name ) ) {
                $this->mark();
                return;
            }
        }
    }
}
