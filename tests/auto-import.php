<?php

namespace YangSheep\Cache {
    final class YSCache
    {
        public static function settings(bool $fresh = false): array
        {
            return $GLOBALS['cache_settings'];
        }

        public static function enable(array $settings, ?string $migrationId = null): bool
        {
            $GLOBALS['events'][] = 'enable-cache';
            if (!$GLOBALS['can_enable']) {
                return false;
            }

            $GLOBALS['cache_settings'] = array_replace($settings, [
                'enabled' => true,
                'rocket_migration_id' => $migrationId,
            ]);
            return true;
        }

        /** 測試替身：另一個頁面快取（$GLOBALS['blocking']）。 */
        public static function blockingCache(?array $settings = null): string
        {
            return $GLOBALS['blocking'] ?? '';
        }

        public static function blockingNotice(string $blocking): string
        {
            return 'Dynamic Caching in SiteGround Speed Optimizer is on (' . $blocking . ').';
        }
    }
}

namespace {
    use YangSheep\Cache\Migration\YSCacheImport;
    use YangSheep\Cache\Migration\YSCacheMigrationState;
    use YangSheep\Cache\Migration\YSCacheImportSettings;

    if (PHP_SAPI !== 'cli') {
        exit;
    }

    define('ABSPATH', sys_get_temp_dir() . '/ys-cache-import-' . bin2hex(random_bytes(8)) . '/');
    define('DB_NAME', 'ys-cache-test');
    define('WP_CONTENT_DIR', ABSPATH);
    define('WP_PLUGIN_DIR', ABSPATH . 'plugins');
    define('WP_ROCKET_CF_API_KEY', 'fixture-secret');
    define('CORE_FILE', 'ys-cache/ys-cache.php');
    define('SOURCE_PLUGIN_FILE', 'wp-rocket-stable/wp-rocket.php');
    define('COMPANION_FILE', 'ys-cache-rocket-import/ys-cache-rocket-import.php');
    define('RECOVERY_EVENT', 'ys_cache_rocket_import_recover');

    mkdir(ABSPATH . 'wp-admin/includes', 0700, true);
    touch(ABSPATH . 'wp-admin/includes/plugin.php');
    touch(ABSPATH . 'wp-admin/includes/upgrade.php');
    mkdir(WP_PLUGIN_DIR . '/ys-cache', 0700, true);
    register_shutdown_function(static function (): void {
        foreach ([ABSPATH . 'advanced-cache.php', WP_PLUGIN_DIR . '/' . CORE_FILE] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir(WP_PLUGIN_DIR . '/ys-cache');
        rmdir(WP_PLUGIN_DIR);
        unlink(ABSPATH . 'wp-admin/includes/upgrade.php');
        unlink(ABSPATH . 'wp-admin/includes/plugin.php');
        rmdir(ABSPATH . 'wp-admin/includes');
        rmdir(ABSPATH . 'wp-admin');
        rmdir(ABSPATH);
    });

    class WP_Error
    {
        public function __construct(public string $code, public string $message = '') {}
        public function get_error_code(): string { return $this->code; }
        public function get_error_message(): string { return $this->message; }
    }

    function __($text, $domain) { return $text; }
    function _x($text, $context, $domain) { return $text; }
    function _n($single, $plural, $number, $domain) { return $number === 1 ? $single : $plural; }
    function number_format_i18n($number, $decimals = 0) { return number_format($number, $decimals); }
    function wp_get_list_item_separator() { return $GLOBALS['list_separator'] ?? ', '; }
    // WordPress 的 user_trailingslashit()：固定網址結尾有斜線時補上斜線（$GLOBALS['trailing_slashes'] 為 false 時去掉）。
    function user_trailingslashit($url) { return ($GLOBALS['trailing_slashes'] ?? true) ? rtrim($url, '/\\') . '/' : rtrim($url, '/\\'); }
    function sanitize_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) ?: ''; }
    function wp_parse_url($url, $part) { return parse_url($url, $part); }
    function wp_json_encode($data) { return json_encode($data); }
    function wp_generate_uuid4() { return 'test-' . bin2hex(random_bytes(16)); }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function current_user_can($capability, ...$plugin) { return $GLOBALS['authorized']; }
    function is_multisite() { return false; }
    function get_plugins() { return $GLOBALS['installed']; }
    function is_plugin_active($file) { return in_array($file, $GLOBALS['active'], true); }
    function get_option($name) { return $GLOBALS['options'][$name] ?? false; }
    function delete_option($name) { unset($GLOBALS['options'][$name]); }
    function plugin_basename($file) { return substr($file, strlen(WP_PLUGIN_DIR) + 1); }
    function add_filter($name, $callback, $priority) { $GLOBALS['filters'][$name] = $callback; }
    function remove_filter($name, $callback, $priority) { unset($GLOBALS['filters'][$name]); }

    function add_action($name, $callback, $priority = 10, $acceptedArgs = 1): void
    {
        $GLOBALS['actions'][$name][$priority][] = [$callback, $acceptedArgs];
    }

    function do_action($name, ...$args): void
    {
        $callbacks = $GLOBALS['actions'][$name] ?? [];
        ksort($callbacks);
        foreach ($callbacks as $group) {
            foreach ($group as [$callback, $acceptedArgs]) {
                $callback(...array_slice($args, 0, $acceptedArgs));
            }
        }
    }

    function wp_next_scheduled($name) { return $GLOBALS['cron'][$name] ?? false; }
    function wp_clear_scheduled_hook($name) { unset($GLOBALS['cron'][$name]); }

    function wp_schedule_single_event($when, $name): bool
    {
        if (!$GLOBALS['can_schedule']) {
            return false;
        }

        $GLOBALS['cron'][$name] = $when;
        $GLOBALS['events'][] = 'schedule-recovery';
        return true;
    }

    function activate_plugin($file, $redirect = '', $network = false, $silent = false): ?WP_Error
    {
        if (is_plugin_active($file)) {
            return null;
        }
        if ($file === CORE_FILE && !$GLOBALS['can_activate_core']) {
            return new WP_Error('mock_activate');
        }
        $GLOBALS['events'][] = 'activate:' . $file;
        $GLOBALS['active'][] = $file;
        if (!$silent) {
            // WordPress writes the updated list before firing this action.
            do_action('activated_plugin', $file, $network);
        }
        return null;
    }

    function deactivate_plugins($file, $silent, $network): void
    {
        $GLOBALS['events'][] = 'deactivate:' . $file;
        $GLOBALS['active'] = array_values(array_diff($GLOBALS['active'], [$file]));
        if ($file === SOURCE_PLUGIN_FILE) {
            verify(YSCacheImport::pending() && wp_next_scheduled(RECOVERY_EVENT), 'recovery is scheduled before stopping the source plugin');
            $GLOBALS['config_preserved'] = ($GLOBALS['filters']['rocket_set_wp_cache_constant'] ?? '') === '__return_false';
            file_put_contents(ABSPATH . 'advanced-cache.php', '');
        }
    }

    function dbDelta($sql): void
    {
        verify(str_contains($sql, 'wp_ys_cache_migration'), 'migration uses its own database table');
        $GLOBALS['wpdb']->tableExists = true;
    }

    function verify($passed, string $label): void
    {
        if (!$passed) {
            throw new RuntimeException('Failed: ' . $label);
        }
    }

    $wpdb = new class {
        public string $prefix = 'wp_';
        public string $options = 'wp_options';
        public bool $tableExists = false;
        public array $records = [];

        public function prepare($query, $value) { return [$query, $value]; }
        public function esc_like($value) { return addcslashes($value, '_%\\'); }
        public function get_charset_collate() { return ''; }

        public function get_var($statement)
        {
            [$query, $value] = $statement;
            if ($query === 'SHOW TABLES LIKE %s') {
                return $this->tableExists ? 'wp_ys_cache_migration' : null;
            }
            if (str_contains($query, 'GET_LOCK') || str_contains($query, 'RELEASE_LOCK')) {
                return 1;
            }
            verify(str_contains($query, 'FROM wp_ys_cache_migration'), 'migration state read uses its own table');
            return $this->records[$value] ?? null;
        }

        public function replace($table, $record): int
        {
            verify($table === 'wp_ys_cache_migration' && $this->tableExists, 'migration state write uses its own table');
            $this->records[$record['record_name']] = $record['record_value'];
            return 1;
        }

        public function delete($table, $where): int
        {
            verify($table === 'wp_ys_cache_migration', 'migration state delete uses its own table');
            unset($this->records[$where['record_name']]);
            return 1;
        }
    };
    require dirname(__DIR__) . '/src/Database/YSCacheSettingsRepo.php';
    require dirname(__DIR__) . '/src/YSCacheProviders.php';
    require dirname(__DIR__) . '/src/YSCachePreloadRules.php';
    require dirname(__DIR__) . '/src/Migration/YSCacheImportSettings.php';
    require dirname(__DIR__) . '/src/Migration/YSCacheMigrationState.php';
    require dirname(__DIR__) . '/src/Migration/YSCacheImport.php';

    $rocketSettings = [
        'cache_reject_uri' => ['/saved/(.*)', '/%E7%B6%B2%E9%A0%81/', 'https://sample.test/catalog/'],
        'cache_reject_cookies' => ['fixture_login'],
        'cache_reject_ua' => ['(.*)Spider(.*)'],
        'purge_cron_interval' => 10,
        'purge_cron_unit' => 'HOUR_IN_SECONDS',
        'do_cloudflare' => 1,
        'cloudflare_zone_id' => str_repeat('a', 32),
        'cloudflare_email' => 'owner@example.com',
        'cdn' => 1,
        'cdn_cnames' => ['https://images.example.com/'],
        'cdn_zone' => ['images'],
    ];

    function fresh_request(): void
    {
        foreach ([[YSCacheImport::class, 'sourceTouched', false], [YSCacheMigrationState::class, 'exists', []]] as [$class, $name, $initial]) {
            $property = new ReflectionProperty($class, $name);
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue(null, $initial);
        }
    }

    function fixture(bool $coreActive = true): void
    {
        global $wpdb, $rocketSettings, $active, $events, $filters, $cron, $options, $installed, $cache_settings;
        global $authorized, $can_enable, $can_activate_core, $can_schedule, $config_preserved;
        fresh_request();
        $active = $coreActive ? [SOURCE_PLUGIN_FILE, CORE_FILE] : [SOURCE_PLUGIN_FILE];
        $installed = [SOURCE_PLUGIN_FILE => ['Name' => 'WP Rocket']];
        $events = $filters = $cron = [];
        $options = ['wp_rocket_settings' => $rocketSettings];
        $cache_settings = ['enabled' => false];
        $authorized = $can_enable = $can_activate_core = $can_schedule = true;
        $config_preserved = false;
        $wpdb->tableExists = false;
        $wpdb->records = [];
        touch(WP_PLUGIN_DIR . '/' . CORE_FILE);
        file_put_contents(ABSPATH . 'advanced-cache.php', '<?php use WP_Rocket\Buffer\Cache; define("WP_ROCKET_ADVANCED_CACHE", true);');
    }

    $actions = [];
    YSCacheImport::register(WP_PLUGIN_DIR . '/' . CORE_FILE);

    fixture(false);
    activate_plugin('unrelated/example.php');
    verify($events === ['activate:unrelated/example.php'] && is_plugin_active(SOURCE_PLUGIN_FILE), 'unrelated activation leaves the source plugin active');
    $events = [];
    activate_plugin(CORE_FILE);
    verify($events === ['activate:' . CORE_FILE, 'schedule-recovery', 'deactivate:' . SOURCE_PLUGIN_FILE, 'enable-cache'], 'main activation triggers cutover after registration');
    verify(is_plugin_active(CORE_FILE) && !is_plugin_active(SOURCE_PLUGIN_FILE) && $cache_settings['enabled'], 'correct active set on successful cutover');
    verify($config_preserved && !$filters && !$cron && !YSCacheImport::pending(), 'configuration flag and recovery record after success');
    $result = YSCacheImport::lastResult();
    verify($result['state'] === 'success' && $cache_settings['ttl_seconds'] === 36000 && !isset($cache_settings['ttl']) && !$result['warnings'], 'persisted result and second-based lifetime');
    verify($cache_settings['exclude_paths'] === "/saved/*\n/網頁/\n/catalog/", 'path conversion');
    verify($cache_settings['exclude_cookies'] === 'fixture_login', 'cookie conversion');
    verify($cache_settings['exclude_agents'] === 'Spider', 'user agent conversion');
    $cdn = $cache_settings['providers']['cdn'];
    verify($cdn[0]['token_constant'] === 'WP_ROCKET_CF_API_KEY' && $cdn[0]['token'] === '', 'Cloudflare key held in config');
    verify($cdn[1]['rewrite_images'] && $cdn[1]['hostname'] === 'images.example.com', 'image CNAME conversion');
    verify(array_keys($options) === ['wp_rocket_settings'] && !str_contains(json_encode($wpdb->records), WP_ROCKET_CF_API_KEY), 'migration state avoids WP options and credentials');

    fixture(false);
    $cache_settings['exclude_paths'] = '/existing/';
    $active[] = COMPANION_FILE;
    activate_plugin(CORE_FILE);
    verify($events === ['activate:' . CORE_FILE, 'deactivate:' . COMPANION_FILE, 'schedule-recovery', 'deactivate:' . SOURCE_PLUGIN_FILE, 'enable-cache'], 'activation retires the obsolete add-on and switches once');
    verify(str_starts_with($cache_settings['exclude_paths'], "/existing/\n"), 'stored settings merge after main activation');

    fixture(false);
    activate_plugin(CORE_FILE, '', false, true);
    $active[] = COMPANION_FILE;
    do_action('admin_init');
    verify($events === ['activate:' . CORE_FILE, 'deactivate:' . COMPANION_FILE] && is_plugin_active(SOURCE_PLUGIN_FILE), 'silent update retires the add-on and keeps cache configuration untouched');

    fixture();
    $installed = $active = [];
    activate_plugin(CORE_FILE);
    verify($events === ['activate:' . CORE_FILE] && !YSCacheImport::lastResult(), 'no supported source plugin is an idle activation');

    fixture(false);
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'core' && !$events && is_plugin_active(SOURCE_PLUGIN_FILE), 'inactive core stops before deactivation');

    fixture(false);
    $active = [];
    activate_plugin(CORE_FILE);
    verify($events === ['activate:' . CORE_FILE] && !$cache_settings['enabled'], 'an inactive source is not automatically imported');

    fixture();
    file_put_contents(ABSPATH . 'advanced-cache.php', '<?php // managed by a different plugin');
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'dropin' && !$events && is_plugin_active(SOURCE_PLUGIN_FILE), 'foreign drop-in prevents deactivation');

    fixture();
    $options['wp_rocket_settings']['cache_reject_uri'] = ['/anything/(one|two)/'];
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'unsupported' && !$events && is_plugin_active(SOURCE_PLUGIN_FILE), 'unsupported exclusions prevent deactivation');

    // 每一條都能轉換、合併後卻超過 12000 位元組：照樣不匯入（存檔時尾端的排除規則會被丟掉），但訊息說的是長度，不是格式。
    fixture();
    $options['wp_rocket_settings']['cache_reject_uri'] = array_map(static fn (int $n): string => sprintf('/members/private-area-%04d/(.*)', $n), range(1, 450));
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'oversized'
        && str_contains($result->message, 'WP Rocket “Never Cache URL(s)” and YS CACHE “Exclusions → Paths” would come to 13,049 bytes together (0 bytes already in YS CACHE, 13,049 bytes from WP Rocket)')
        && str_contains($result->message, 'YS CACHE path rules use * instead') && !str_contains($result->message, 'cookie rules')
        && !str_contains($result->message, 'cache_reject_uri') && !str_contains($result->message, 'could not be converted') && !$events && is_plugin_active(SOURCE_PLUGIN_FILE),
        'a merged rule list over 12000 bytes is refused with a length message in the names both screens show');
    $converted = YSCacheImportSettings::convert($options['wp_rocket_settings'], []);
    verify($converted['unsupported'] === [] && $converted['oversized'] === ['cache_reject_uri' => ['bytes' => 13049, 'existing' => 0]], 'convertible rules over the limit are reported as oversized, not unsupported');
    // 現有清單已接近上限，WP Rocket 只多一條合法規則：訊息分開兩邊的大小，看得出該縮短的是 YS CACHE 的清單。
    $converted = YSCacheImportSettings::convert(['cache_reject_uri' => ['/members/extra/(.*)']], ['exclude_paths' => '/' . str_repeat('a', 11990)]);
    verify($converted['unsupported'] === [] && $converted['oversized'] === ['cache_reject_uri' => ['bytes' => 12008, 'existing' => 11991]], 'an existing list near the limit is reported as oversized');
    fixture();
    $options['wp_rocket_settings']['cache_reject_uri'] = ['/members/extra/(.*)'];
    $cache_settings['exclude_paths'] = '/' . str_repeat('a', 11990);
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'oversized' && str_contains($result->message, '(11,991 bytes already in YS CACHE, 17 bytes from WP Rocket)'),
        'the message shows that the existing YS CACHE list is the long one');
    // Cookie 清單：兩邊都不接受萬用字元，建議改用較短的前綴，不建議 (.*)。
    fixture();
    $options['wp_rocket_settings']['cache_reject_cookies'] = array_map(static fn (int $n): string => sprintf('wordpress_private_cookie_%04d', $n), range(1, 500));
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'oversized' && str_contains($result->message, 'WP Rocket “Never Cache Cookies” and YS CACHE “Exclusions → Cookie”')
        && str_contains($result->message, 'cookie rules match name prefixes') && !str_contains($result->message, '(.*)'), 'an oversized cookie list gets advice that fits cookie rules');
    // 兩種問題同時出現時兩個都說。
    fixture();
    $options['wp_rocket_settings']['cache_reject_uri'] = array_merge(['/anything/(one|two)/'], array_map(static fn (int $n): string => sprintf('/members/private-area-%04d/(.*)', $n), range(1, 450)));
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'unsupported' && str_contains($result->message, 'could not be converted (Never Cache URL(s))')
        && str_contains($result->message, 'would come to 13,049 bytes together') && !$events && is_plugin_active(SOURCE_PLUGIN_FILE), 'unsupported and oversized rules are both reported');

    fixture();
    $authorized = false;
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'permission' && !$events && is_plugin_active(SOURCE_PLUGIN_FILE), 'capabilities gate mutations');

    fixture();
    $can_schedule = false;
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'schedule' && !$events && !YSCacheImport::pending() && is_plugin_active(SOURCE_PLUGIN_FILE), 'unavailable recovery scheduling prevents deactivation');

    fixture(false);
    $can_enable = false;
    activate_plugin(CORE_FILE);
    verify(YSCacheImport::pending() && wp_next_scheduled(RECOVERY_EVENT) && !is_plugin_active(SOURCE_PLUGIN_FILE) && is_plugin_active(CORE_FILE), 'failed enable schedules recovery of the original active plugin set');
    $authorized = false;
    do_action(RECOVERY_EVENT);
    verify(!is_plugin_active(SOURCE_PLUGIN_FILE), 'source plugin functions unload before automatic recovery');
    fresh_request();
    do_action('admin_init');
    verify(!is_plugin_active(SOURCE_PLUGIN_FILE), 'unauthorized admin request cannot recover');
    do_action(RECOVERY_EVENT);
    verify(is_plugin_active(CORE_FILE) && is_plugin_active(SOURCE_PLUGIN_FILE) && !$cache_settings['enabled'], 'cron restores the source without needing a logged-in user or stopping the main plugin');
    verify(!YSCacheImport::pending() && !$cron && YSCacheImport::lastResult()['state'] === 'restored', 'successful cron recovery clears record and schedule');
    $events = [];
    do_action(RECOVERY_EVENT);
    verify(!$events, 'repeated recovery cannot mutate after clearing the record');

    fixture();
    $can_enable = false;
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'restore' && YSCacheImport::pending(), 'a failed switch leaves a recovery record');
    verify($result->message === 'Could not enable YS CACHE HTML caching. Restoring the previous plugin state.', 'without another page cache the failure keeps the general message');
    fresh_request();
    file_put_contents(ABSPATH . 'advanced-cache.php', '<?php // another owner appeared before recovery');
    do_action(RECOVERY_EVENT);
    verify(YSCacheImport::pending() && !is_plugin_active(SOURCE_PLUGIN_FILE), 'foreign drop-in blocks recovery and keeps record');
    $authorized = false;
    $result = YSCacheImport::restore();
    verify(is_wp_error($result) && $result->code === 'permission', 'manual restore requires authorization');
    $authorized = true;
    file_put_contents(ABSPATH . 'advanced-cache.php', '');
    $result = YSCacheImport::restore();
    verify(is_array($result) && is_plugin_active(SOURCE_PLUGIN_FILE) && !YSCacheImport::pending(), 'authorized manual restore finishes when conflict clears');

    // 另一個頁面快取讓 YS CACHE 無法開啟（例如 SiteGround 主機的動態快取）：訊息指名它，網站管理員知道為什麼還原。
    fixture();
    $can_enable = false;
    $GLOBALS['blocking'] = 'sg-cachepress';
    $result = YSCacheImport::migrate();
    unset($GLOBALS['blocking']);
    verify(is_wp_error($result) && $result->code === 'restore'
        && $result->message === 'Dynamic Caching in SiteGround Speed Optimizer is on (sg-cachepress). Restoring the previous plugin state.', 'a blocked switch names the other page cache');
    fresh_request();
    do_action(RECOVERY_EVENT);
    verify(!YSCacheImport::pending() && is_plugin_active(SOURCE_PLUGIN_FILE), 'the blocked switch is rolled back');

    fixture();
    $can_enable = false;
    YSCacheImport::migrate();
    $record = YSCacheMigrationState::read('restore');
    $cache_settings = ['enabled' => true, 'rocket_migration_id' => $record['migration_id']];
    fresh_request();
    do_action(RECOVERY_EVENT);
    verify(!is_plugin_active(SOURCE_PLUGIN_FILE) && is_plugin_active(CORE_FILE) && !YSCacheImport::pending(), 'recovery recognizes a committed migration');

    $existing = ['providers' => ['opcache' => ['enabled' => true]], 'exclude_paths' => '/existing/'];
    $result = YSCacheImportSettings::convert(['cache_reject_uri' => ['/new/(.*)']], $existing);
    verify($result['settings']['exclude_paths'] === "/existing/\n/new/*" && $result['settings']['providers']['opcache']['enabled'], 'existing exclusions and providers survive');

    $result = YSCacheImportSettings::convert(['purge_cron_interval' => '0.25', 'purge_cron_unit' => 'MINUTE_IN_SECONDS'], []);
    verify($result['settings']['ttl_seconds'] === 15, 'fractional minutes are preserved to the second');
    $result = YSCacheImportSettings::convert(['purge_cron_interval' => '0.001', 'purge_cron_unit' => 'SECOND_IN_SECONDS'], []);
    verify($result['settings']['ttl_seconds'] === 1, 'positive subsecond lifetimes retain a one-second minimum');
    $result = YSCacheImportSettings::convert(['purge_cron_interval' => 8, 'purge_cron_unit' => 'DAY_IN_SECONDS'], []);
    verify($result['settings']['ttl_seconds'] === 43200 && count($result['warnings']) === 1, 'long lifetimes are capped at 12 hours');
    $result = YSCacheImportSettings::convert(['purge_cron_interval' => 0], ['ttl' => 37]);
    verify($result['settings']['ttl_seconds'] === 2220 && !isset($result['settings']['ttl']), 'legacy lifetime survives an indefinite source value');

    // WP Rocket 的「不預載的網址」（preload_excluded_uri）：與排除路徑相同的轉換，另外接受 * 開頭；重複的略過，轉不了的
    // （正規式群組、查詢字串、錨點，包括帶查詢字串的完整網址）與放不進 12000 位元組的只分別提醒，不擋下匯入。
    // WP Rocket 比對前以 user_trailingslashit() 處理規則：/author/(.*) 是 /author/(.*)/，不含 /author/ 本身，轉成 /author/*/。
    // 轉不了的規則列在提醒裡（最多五條，以 WordPress 的清單分隔符號接起來）：匯入後 WP Rocket 已停用，使用者才知道要改寫哪幾條。
    $skipped = static fn (array $rules): string => count($rules) === 1
        ? '1 preload exclusion could not be converted and was skipped: ' . $rules[0] . '. “Do not preload these pages” matches paths only, with * as the wildcard (query strings and other regular expressions are not supported). If you still need it, rewrite it that way and add it there.'
        : count($rules) . ' preload exclusions could not be converted and were skipped: ' . implode(', ', array_slice($rules, 0, 5)) . (count($rules) > 5 ? '…' : '')
            . '. “Do not preload these pages” matches paths only, with * as the wildcard (query strings and other regular expressions are not supported). If you still need them, rewrite them that way and add them there.';
    $overflowed = static fn (int $count): string => $count === 1
        ? '1 preload exclusion did not fit within the 12,000-byte limit of “Do not preload these pages” (about 4,000 Chinese characters) and was not imported. If you still need it, shorten that list first, for example by combining paths with *.'
        : $count . ' preload exclusions did not fit within the 12,000-byte limit of “Do not preload these pages” (about 4,000 Chinese characters) and were not imported. If you still need them, shorten that list first, for example by combining paths with *.';
    $result = YSCacheImportSettings::convert(['preload_excluded_uri' => ['/author/(.*)', '(.*)/feed/', 'https://sample.test/%E6%B4%BB%E5%8B%95/', '/existing/',
        '/tag/(one|two)/', '/search?s=(.*)', '/author/(.*)', '//cdn.example/x/', 'https://sample.test/?s=(.*)', 'https://sample.test/(.*)?add-to-cart=(.*)',
        'https://sample.test/shop/(.*)', '/about/#team']], ['preload_exclude' => '/existing/']);
    verify($result['settings']['preload_exclude'] === "/existing/\n/author/*/\n*/feed/\n/活動/\n/shop/*/"
        && $result['warnings'] === [$skipped(['/tag/(one|two)/', '/search?s=(.*)', '//cdn.example/x/', 'https://sample.test/?s=(.*)', 'https://sample.test/(.*)?add-to-cart=(.*)', '/about/#team'])]
        && $result['unsupported'] === [] && $result['oversized'] === [], 'preload exclusions convert like WP Rocket, skip duplicates and warn about the rest');
    // 與設定頁存檔相同的轉換（YSCachePreloadRules）：WP Rocket 的 /?(.*)、/??(.*) 是「斜線可有可無再接任意字元」，結尾的 /? 去掉，
    // 沒有路徑的完整網址是首頁，^https://… 也是完整網址；? 當量詞的其他寫法（/products?/）與路徑中間的完整網址比對不到頁面，列出來提醒。
    $result = YSCacheImportSettings::convert(['preload_excluded_uri' => ['/shop/?(.*)', '/checkout/??(.*)', '/blog/?', '/news/?$', 'https://sample.test',
        '^https://sample.test/landing/', '/products?/(.*)', '/go/https://partner.example/(.*)']], []);
    verify($result['settings']['preload_exclude'] === "/shop*/\n/checkout*/\n/blog\n/news\n/\n/landing/"
        && $result['warnings'] === [$skipped(['/products?/(.*)', '/go/https://partner.example/(.*)'])],
        'preload exclusions import the same way as a manual save');
    // 解碼後才出現的 .*（.%2A、%2E%2A）照設定頁存檔的方式轉換，之後在設定頁存檔規則不會再變；解碼出的 #（%23）照舊略過，
    // 不會被當成錨點去掉而匯入較短的路徑。
    $result = YSCacheImportSettings::convert(['preload_excluded_uri' => ['/sale.%2A', '/sale%2E%2A/(.*)', '/a%23b']], []);
    verify($result['settings']['preload_exclude'] === "/sale*/\n/sale*/*/" && $result['warnings'] === [$skipped(['/a%23b'])]
        && \YangSheep\Cache\YSCachePreloadRules::convert('/sale*/') === ['rule', '/sale*/'] && \YangSheep\Cache\YSCachePreloadRules::convert('/sale*/*/') === ['rule', '/sale*/*/'],
        'a .* that appears after decoding converts like a manual save and stays the same on the next save');
    // 結尾不帶斜線的固定網址：user_trailingslashit() 不加斜線，規則照舊是 /shop/*。
    $GLOBALS['trailing_slashes'] = false;
    $result = YSCacheImportSettings::convert(['preload_excluded_uri' => ['/shop/(.*)', '(.*)/feed/']], []);
    unset($GLOBALS['trailing_slashes']);
    verify($result['settings']['preload_exclude'] === "/shop/*\n*/feed", 'without trailing slashes the WP Rocket rules keep no trailing slash');
    $result = YSCacheImportSettings::convert(['preload_excluded_uri' => ['/one-more/', '/two-more/']], ['preload_exclude' => '/' . str_repeat('a', 11985)]);
    verify(str_ends_with($result['settings']['preload_exclude'], "\n/one-more/") && strlen($result['settings']['preload_exclude']) <= 12000
        && $result['warnings'] === [$overflowed(1)], 'preload exclusions stop at 12000 bytes with a length message');
    // 兩種原因同時出現時分開提醒：格式要改寫，長度要先縮短清單。
    $result = YSCacheImportSettings::convert(['preload_excluded_uri' => ['/tag/(one|two)/', '/one-more/', '/two-more/', '/three-more/']], ['preload_exclude' => '/' . str_repeat('a', 11985)]);
    verify($result['warnings'] === [$skipped(['/tag/(one|two)/']), $overflowed(2)], 'unconvertible and oversized preload exclusions are reported separately');
    $result = YSCacheImportSettings::convert([], []);
    verify($result['settings']['preload_exclude'] === '' && $result['warnings'] === [], 'no preload exclusions to import');
    fixture(false);
    $options['wp_rocket_settings']['preload_excluded_uri'] = ['/tag/(one|two)/', '/author/(.*)'];
    activate_plugin(CORE_FILE);
    $result = YSCacheImport::lastResult();
    verify($result['state'] === 'success' && $cache_settings['preload_exclude'] === '/author/*/'
        && $result['warnings'] === [$skipped(['/tag/(one|two)/'])], 'an unconvertible preload exclusion only warns');

    // 匯入錯誤訊息：欄位名稱以 WordPress 的清單分隔符號接起來（中文是「、」），句子之間的分隔可翻譯；WP Rocket 範例的
    // User-Agent 規則（中間有 (.*)）說明 YS CACHE 只接受開頭或結尾的 (.*)。
    fixture();
    $GLOBALS['list_separator'] = '、';
    $options['wp_rocket_settings']['cache_reject_uri'] = ['/anything/(one|two)/'];
    $options['wp_rocket_settings']['cache_reject_ua'] = ['(.*)Mobile(.*)Safari(.*)'];
    $result = YSCacheImport::migrate();
    unset($GLOBALS['list_separator']);
    verify(is_wp_error($result) && $result->code === 'unsupported'
        && $result->message === 'Some exclusion rules could not be converted (Never Cache URL(s)、Never Cache User Agent(s)). Use literal values, URL paths, or the (.*) wildcard format and try again. '
            . 'YS CACHE User-Agent rules match one continuous piece of text, so (.*) can only appear at the start or end.' && !$events, 'unsupported fields use the list separator and explain the User-Agent limit');

    // 匯入頁的表單有 name="action" 的隱藏欄位（admin-ajax 的動作名稱），form.action 拿到的是那個欄位：按鈕要送到表單的
    // action 屬性（admin-ajax.php），不能用 form.action，否則每次匯入與還原都送到不存在的網址。
    $importAdmin = (string) file_get_contents(dirname(__DIR__) . '/src/Admin/YSCacheImportAdmin.php');
    $importScript = (string) file_get_contents(dirname(__DIR__) . '/assets/js/ys-cache-import.js');
    verify(str_contains($importAdmin, '<input type="hidden" name="action"') && str_contains($importScript, "form.getAttribute('action')")
        && !preg_match('/\bform\.action\b/', $importScript), 'the import button posts to the form action attribute, not the hidden action field');

    echo "Automatic import regression checks passed.\n";
}
