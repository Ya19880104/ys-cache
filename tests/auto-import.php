<?php

namespace YangSheep\Cache\Admin {
    /** 測試替身：來源外掛停用之後還擋著的頁面快取（$GLOBALS['other']），見 tests/takeover.php。 */
    final class YSCacheTakeover
    {
        public static function others(string $source, array $settings): string
        {
            $GLOBALS['asked'] = [$source, $settings['ttl_seconds'] ?? null];
            return $GLOBALS['other'] ?? '';
        }
    }
}

namespace YangSheep\Cache\Migration {
    /** $GLOBALS['locked']：寫不進去的檔案與資料夾。 */
    function is_writable(string $path): bool
    {
        $same = static fn (string $path): string => rtrim(str_replace('//', '/', $path), '/');
        return !in_array($same($path), array_map($same, $GLOBALS['locked'] ?? []), true) && \is_writable($path);
    }
}

namespace YangSheep\Cache {
    final class YSCache
    {
        /** 測試替身：$GLOBALS['unreadable'] 是資料庫讀不到設定，settings() 給的是預設值；'at first' 是 knownSettings() 再讀一次就讀到了。 */
        public static function settings(bool $fresh = false): array
        {
            return empty($GLOBALS['unreadable']) ? $GLOBALS['cache_settings'] : ['enabled' => false];
        }

        public static function knownSettings(bool $fresh = false): ?array
        {
            if (($GLOBALS['unreadable'] ?? false) === 'at first') {
                $GLOBALS['unreadable'] = false;
            }
            return empty($GLOBALS['unreadable']) ? self::settings($fresh) : null;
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

        public const EXCLUSION_BYTES = 48000;

        /** 測試替身：寫錯的正規式，或符合每個 cookie 名稱、User-Agent 的。與真正的 YS CACHE 一起用的檢查在 tests/exclude-guard.php。 */
        public static function regexProblem($value, bool $path): ?array
        {
            if (!str_starts_with((string) $value, 'regex:')) {
                return null;
            }
            $source = substr((string) $value, 6);
            $problem = @preg_match('~' . $source . '~i', '') === false ? 'error' : (!$path && preg_match('~' . $source . '~i', '') ? 'everyone' : '');
            return $problem === '' ? null : ['line' => 1, 'rule' => $value, 'problem' => $problem];
        }

        /** 測試替身：與 YS CACHE 相同，以三個探測路徑檢查。 */
        public static function wholeSiteRule($value, bool $preload = false): ?array
        {
            $pattern = '~^' . (str_starts_with((string) $value, 'regex:') ? '(?:' . substr((string) $value, 6) . ')'
                : str_replace('\\*', '.*', preg_quote((string) $value, '~'))) . '/?$~i';
            foreach (['/', '/ys-cache-probe/', '/a/b/c/'] as $probe) {
                if (!preg_match($pattern, $probe)) {
                    return null;
                }
            }
            return ['line' => 1, 'rule' => $value];
        }
    }

    /** 測試替身：wp-config.php 的 WP_CACHE（記下呼叫；$GLOBALS['wp_config_status'] 是結果）。 */
    final class YSCacheWpConfig
    {
        public static function ensure(array $settings, bool $fromFile = false): string
        {
            $GLOBALS['events'][] = 'wp-config:' . ($fromFile ? 'file' : 'constant');
            return $GLOBALS['wp_config_status'] ?? 'written';
        }

        public static function message(string $status): string
        {
            return $status === 'readonly' ? 'WP_CACHE is off, so the early cache cannot run. wp-config.php is not writable.' : '';
        }
    }

    /** 測試替身：重新讀取排程清單。$GLOBALS['saved_cron'] 是這個請求開始之後別的請求存進去的工作；$GLOBALS['cron_reads'] 是接下來幾次讀不讀得到，沒有列的都讀得到；和真的一樣，漏了一次會自己再讀一次。 */
    final class YSCacheCatchUp
    {
        public static function reloadSchedule(): bool
        {
            $read = static fn (): bool => empty($GLOBALS['cron_reads']) || array_shift($GLOBALS['cron_reads']);
            if (!$read() && !$read()) {
                return false;
            }
            $GLOBALS['cron'] += $GLOBALS['saved_cron'] ?? [];
            return true;
        }
    }

    /** 測試替身：Bunny API 查詢拉取區（$GLOBALS['bunny_zone'] 是 API 回傳的拉取區：id 與網域）。 */
    final class YSCacheCdnDiscovery
    {
        public static function discover(array $layer): array
        {
            $GLOBALS['events'][] = 'bunny-lookup';
            $zone = $GLOBALS['bunny_zone'] ?? null;
            if (!$zone || $layer['token'] !== 'bunny-fixture-key' || (string) $zone['id'] !== $layer['zone_id'] || !in_array($layer['hostname'], $zone['hosts'], true)) {
                return ['status' => 'error'];
            }
            return ['status' => 'ok', 'resource' => ['id' => (string) $zone['id'], 'name' => 'zone', 'hostname' => $layer['hostname']]];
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
    // 另外以 off 這個參數執行一次：WP_CACHE 關閉，advanced-cache.php 不擋路（YSCache::blockingCache()）。
    define('WP_CACHE', ($argv[1] ?? '') !== 'off');
    define('DAY_IN_SECONDS', 86400);
    define('WP_PLUGIN_DIR', ABSPATH . 'plugins');
    define('WP_ROCKET_CF_API_KEY', 'fixture-secret');
    define('CORE_FILE', 'ys-cache/ys-cache.php');
    define('SOURCE_PLUGIN_FILE', 'wp-rocket-stable/wp-rocket.php');
    define('COMPANION_FILE', 'ys-cache-rocket-import/ys-cache-rocket-import.php');
    define('RECOVERY_EVENT', 'ys_cache_rocket_import_recover');
    define('FP_FILE', 'flying-press/flying-press.php');
    // FlyingPress 5.6 的 assets/advanced-cache.php 開頭。
    define('FP_DROPIN', "<?php\n// FlyingPress\n\nif (!headers_sent()) {\n  header('x-flying-press-cache: HIT');\n}\n");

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
    function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
    function wp_get_schedules() { return ['hourly' => ['interval' => 3600], 'weekly' => ['interval' => 604800]]; }
    function wp_json_encode($data) { return json_encode($data); }
    function wp_generate_uuid4() { return 'test-' . bin2hex(random_bytes(16)); }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function current_user_can($capability, ...$plugin) { return $GLOBALS['authorized']; }
    function is_multisite() { return false; }
    function get_plugins() { return $GLOBALS['installed']; }
    function is_plugin_active($file) { return in_array($file, $GLOBALS['active'], true); }
    function get_mu_plugins() { return []; }
    function get_option($name) { return $name === 'active_plugins' ? $GLOBALS['active'] : $GLOBALS['options'][$name] ?? false; }
    function wp_load_alloptions() { return ['active_plugins' => serialize($GLOBALS['active'])]; }
    function maybe_unserialize($value) { return unserialize($value); }
    function set_transient($name, $value, $time) { $GLOBALS['transients'][$name] = $value; return true; }
    function wp_check_invalid_utf8($text, $strip = false) { return $text; }
    function delete_option($name) { unset($GLOBALS['options'][$name]); }
    function plugin_basename($file) { return substr($file, strlen(WP_PLUGIN_DIR) + 1); }
    function add_filter($name, $callback, $priority = 10) { $GLOBALS['filters'][$name] = $callback; }
    function has_filter($name) { return isset($GLOBALS['filters'][$name]); }
    function apply_filters($name, $value) { return isset($GLOBALS['filters'][$name]) ? ($GLOBALS['filters'][$name])($value) : $value; }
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
        if ($file === SOURCE_PLUGIN_FILE && !empty($GLOBALS['keeps_file'])) {
            return;
        }
        if ($file === SOURCE_PLUGIN_FILE) {
            verify(YSCacheImport::pending() && wp_next_scheduled(RECOVERY_EVENT), 'recovery is scheduled before stopping the source plugin');
            $GLOBALS['config_preserved'] = ($GLOBALS['filters']['rocket_set_wp_cache_constant'] ?? '') === '__return_false';
            file_put_contents(ABSPATH . 'advanced-cache.php', '');
        }
        // FlyingPress 停用時（AdvancedCache::remove_advanced_cache）刪掉自己的 drop-in；WP Rocket 的篩選器與它無關。
        if ($file === FP_FILE) {
            verify(YSCacheImport::pending() && wp_next_scheduled(RECOVERY_EVENT), 'recovery is scheduled before stopping FlyingPress');
            $GLOBALS['config_preserved'] = isset($GLOBALS['filters']['rocket_set_wp_cache_constant']);
            @unlink(ABSPATH . 'advanced-cache.php');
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

        public int $deletes = 0;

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
            $this->deletes++;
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
    require dirname(__DIR__) . '/src/YSCacheEarly.php';
    // 原廠檔案的清單加上這裡用的幾份。
    define('ROCKET_DROPIN', '<?php use WP_Rocket\Buffer\Cache; define("WP_ROCKET_ADVANCED_CACHE", true);');
    define('BREEZE_DROPIN', "<?php\ndefine( 'BREEZE_ADVANCED_CACHE', true );\n");
    (require __DIR__ . '/fixtures/dropin-class.php')(['WP Rocket' => ROCKET_DROPIN, 'Breeze' => BREEZE_DROPIN]);
    /** 別的外掛很久以前留下的檔案。 */
    function left_behind(string $code): void
    {
        file_put_contents(ABSPATH . 'advanced-cache.php', $code);
        touch(ABSPATH . 'advanced-cache.php', time() - 3600);
    }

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
        left_behind(ROCKET_DROPIN);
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
    verify(str_contains($result->message, 'could not find out which plugin wrote') && is_file(ABSPATH . 'advanced-cache.php'), 'and the administrator decides about it: ' . $result->message);

    // 更早之前的快取外掛留下的 drop-in：刪掉之後照常切換。那個外掛還在用時不動，並說出是哪一個。
    $breeze = BREEZE_DROPIN;
    fixture();
    left_behind($breeze);
    $result = YSCacheImport::migrate();
    verify(!is_wp_error($result) && $cache_settings['enabled'] && !is_plugin_active(SOURCE_PLUGIN_FILE), 'a drop-in left by an earlier cache plugin does not stop the switch');
    verify(($transients['ys_cache_removed_dropin'] ?? '') === 'Breeze' && !str_contains((string) @file_get_contents(ABSPATH . 'advanced-cache.php'), 'BREEZE'), 'it is deleted, and the screen can say so');
    // 有人改過的不刪，也不停用 WP Rocket：由網站管理員看過再決定。
    fixture();
    $transients = [];
    left_behind($breeze . "include '/srv/own-cache.php';\n");
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'dropin' && !$events && is_plugin_active(SOURCE_PLUGIN_FILE) && !$transients && str_contains((string) file_get_contents(ABSPATH . 'advanced-cache.php'), 'own-cache')
        && $result->message === 'wp-content/advanced-cache.php was left behind by Breeze, so nothing was changed. You can look at the file and delete it in the YS CACHE settings.', 'a drop-in that somebody changed is kept: ' . $result->message);
    fixture();
    $active[] = 'breeze/breeze.php';
    $installed['breeze/breeze.php'] = ['Name' => 'Breeze'];
    file_put_contents(ABSPATH . 'advanced-cache.php', $breeze);
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'dropin' && !$events && file_get_contents(ABSPATH . 'advanced-cache.php') === $breeze && str_contains($result->message, 'belongs to Breeze'),
        'the drop-in of another active cache plugin is named: ' . $result->message);
    // WP Rocket 停用時沒有清掉自己的檔案：開啟 YS CACHE 之前刪掉。
    fixture();
    $transients = [];
    $keeps_file = true;
    // 這個請求開始時 WordPress 已經載入它的主程式：停用之後不再算是使用中。
    mkdir(WP_PLUGIN_DIR . '/wp-rocket-stable');
    file_put_contents(WP_PLUGIN_DIR . '/' . SOURCE_PLUGIN_FILE, '<?php');
    include WP_PLUGIN_DIR . '/' . SOURCE_PLUGIN_FILE;
    $result = YSCacheImport::migrate();
    unlink(WP_PLUGIN_DIR . '/' . SOURCE_PLUGIN_FILE);
    rmdir(WP_PLUGIN_DIR . '/wp-rocket-stable');
    $keeps_file = false;
    verify(!is_wp_error($result) && !is_file(ABSPATH . 'advanced-cache.php') && $transients === ['ys_cache_removed_dropin' => 'WP Rocket'], 'a source plugin that leaves its own file behind');
    // 它的檔案有人改過（WP Rocket 停用時本來會清空，這裡沒有）：YS CACHE 不刪。
    fixture();
    $transients = [];
    $keeps_file = true;
    left_behind(ROCKET_DROPIN . "\ninclude '/srv/own-cache.php';");
    YSCacheImport::migrate();
    $keeps_file = false;
    verify(!$transients && str_contains((string) file_get_contents(ABSPATH . 'advanced-cache.php'), 'own-cache'), 'the changed file of the source plugin is kept');
    // WP Rocket 停用時清不掉自己的檔案（寫不進去，或主機以篩選器關掉），檔案又看不出有沒有人改過：YS CACHE 不刪，切換一定失敗。先說明，
    // 什麼都不動，不要每試一次就停用再還原一次。
    $stuck = 'WP Rocket cannot remove wp-content/advanced-cache.php on this site, and YS CACHE cannot tell whether somebody changed that file, so nothing was changed. Look at the file, delete it in your hosting file manager or over FTP, then try again.';
    foreach (['filter' => false, 'read-only' => true] as $why => $readOnly) {
        fixture();
        $keeps_file = true;
        left_behind(ROCKET_DROPIN . "\ninclude '/srv/own-cache.php';");
        if ($readOnly) {
            chmod(ABSPATH . 'advanced-cache.php', 0444);
            clearstatcache();
            if (is_writable(ABSPATH . 'advanced-cache.php')) {
                chmod(ABSPATH . 'advanced-cache.php', 0644);
                continue;
            }
        } else {
            $filters['rocket_generate_advanced_cache_file'] = static fn () => false;
        }
        $result = YSCacheImport::migrate();
        is_file(ABSPATH . 'advanced-cache.php') && chmod(ABSPATH . 'advanced-cache.php', 0644);
        if (!WP_CACHE) {
            verify(is_array($result) && $cache_settings['enabled'] && !is_plugin_active(SOURCE_PLUGIN_FILE), 'with WP_CACHE off the file is not in the way: ' . $why . ': ' . json_encode([$result, $events]));
            continue;
        }
        verify(is_wp_error($result) && $result->code === 'dropin' && $result->message === $stuck && !$events && !$cron && is_plugin_active(SOURCE_PLUGIN_FILE) && !YSCacheImport::pending()
            && YSCacheImport::lastResult()['state'] === 'error' && YSCacheImport::lastResult()['message'] === $stuck, 'WP Rocket could not remove the changed file, so it stays active: ' . $why . ': ' . json_encode([$result, $events]));
        // 刪掉檔案之後就能切換。
        unlink(ABSPATH . 'advanced-cache.php');
        verify(is_array(YSCacheImport::migrate()) && $cache_settings['enabled'] && !is_plugin_active(SOURCE_PLUGIN_FILE), 'it works once the file is gone: ' . $why);
    }
    // 沒有改過，但檔案與 wp-content 都不能寫：YS CACHE 也刪不掉，同樣先說明。其中一個能寫就刪得掉或清得掉。
    foreach (['both' => [['', 'advanced-cache.php'], !WP_CACHE], 'only the file' => [['advanced-cache.php'], true], 'only the folder' => [[''], true]] as $why => [$paths, $switches]) {
        fixture();
        left_behind(ROCKET_DROPIN);
        $filters['rocket_generate_advanced_cache_file'] = static fn () => false;
        $locked = array_map(static fn (string $path): string => ABSPATH . $path, $paths);
        $result = YSCacheImport::migrate();
        $locked = [];
        verify(is_array($result) === $switches && is_plugin_active(SOURCE_PLUGIN_FILE) !== $switches && ($switches || (!$events && !$cron && $result->code === 'dropin'
            && $result->message === 'The web server is not allowed to delete wp-content/advanced-cache.php. Delete it in your hosting file manager or over FTP, then reload this page.')), 'an original file that nobody can delete: ' . $why . ': ' . json_encode([$result, $events]));
    }
    // 沒有改過的 YS CACHE 自己刪；空檔案不擋路。
    foreach ([[ROCKET_DROPIN, 3600], [ROCKET_DROPIN, 0], ['', 3600]] as [$code, $age]) {
        fixture();
        left_behind($code);
        // 剛寫的也一樣：是這個請求停用 WP Rocket 的，不必等。
        touch(ABSPATH . 'advanced-cache.php', time() - $age);
        $filters['rocket_generate_advanced_cache_file'] = static fn () => false;
        verify(is_array(YSCacheImport::migrate()) && $cache_settings['enabled'] && !is_plugin_active(SOURCE_PLUGIN_FILE), 'a file that YS CACHE deletes is no obstacle');
    }
    $keeps_file = false;

    // 正規式的排除規則以 regex: 開頭接手，不再擋下切換；比對不到頁面與會排除整個網站的只略過，並列在提醒裡。
    fixture();
    $options['wp_rocket_settings']['cache_reject_uri'] = ['/anything/(one|two)/', '/members/(.*)', '(.*)/wishlist/(.*)', 'vip/(.*)', 'https://sample.test/[a-z]{2}/promo/(.*)', '^/tag/[0-9]+$',
        '/products?/(.*)', '/broken(', '/shop/?orderby=price', '/about/#team', '//cdn.example/x', '/(.*)', '(.*)'];
    $options['wp_rocket_settings']['cache_reject_cookies'] = ['private_session_'];
    $options['wp_rocket_settings']['cache_reject_ua'] = ['(.*)Mobile(.*)Safari(.*)', 'Example\\ Bot(.*)', '(.*)'];
    $result = YSCacheImport::migrate();
    verify(!is_wp_error($result) && $cache_settings['enabled'] && !is_plugin_active(SOURCE_PLUGIN_FILE), 'regular expressions no longer stop the switch');
    verify($cache_settings['exclude_paths'] === "regex:/anything/(one|two)\n/members/*\n*/wishlist/*\n/vip/*\nregex:/[a-z]{2}/promo/(.*)\nregex:^/tag/[0-9]+$\nregex:/products?/(.*)",
        'path rules become wildcards where that is enough and regular expressions otherwise: ' . $cache_settings['exclude_paths']);
    verify($cache_settings['exclude_agents'] === "regex:(.*)Mobile(.*)Safari(.*)\nExample Bot" && $cache_settings['exclude_cookies'] === 'private_session_', 'User-Agent rules keep (.*) in the middle: ' . $cache_settings['exclude_agents']);
    verify(array_slice($result['warnings'], 0, 2) === ['These exclusion rules were not imported because they would keep the whole site, or every visitor, out of the cache: /(.*), (.*).',
        'These exclusion rules were not imported because they match no page on this site or are not valid regular expressions: /broken(, /shop/?orderby=price, /about/#team, //cdn.example/x.'],
        'skipped rules are listed: ' . json_encode($result['warnings']));

    // 每一條都能轉換、合併後卻超過 48000 位元組：照樣不匯入（存檔時尾端的排除規則會被丟掉）。
    fixture();
    $options['wp_rocket_settings']['cache_reject_uri'] = array_map(static fn (int $n): string => sprintf('/members/private-area-%04d/(.*)', $n), range(1, 1700));
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'oversized'
        && $result->message === 'WP Rocket “Never Cache URL(s)” and YS CACHE “Exclusions → Paths” would come to 49,299 bytes together (0 bytes already in YS CACHE, 49,299 bytes from WP Rocket), over the 48,000-byte limit (about 16,000 Chinese characters). Nothing was imported. Shorten the longer list, then try again.'
        && !$events && is_plugin_active(SOURCE_PLUGIN_FILE), 'a merged rule list over 48000 bytes is refused with a length message in the names both screens show: ' . ($result->message ?? ''));
    $converted = YSCacheImportSettings::convert($options['wp_rocket_settings'], []);
    verify($converted['oversized'] === ['cache_reject_uri' => ['bytes' => 49299, 'existing' => 0]], 'rules over the limit are reported');
    // 現有清單已接近上限，WP Rocket 只多一條合法規則：訊息分開兩邊的大小，看得出該縮短的是 YS CACHE 的清單。
    $converted = YSCacheImportSettings::convert(['cache_reject_uri' => ['/members/extra/(.*)']], ['exclude_paths' => '/' . str_repeat('a', 47990)]);
    verify($converted['oversized'] === ['cache_reject_uri' => ['bytes' => 48008, 'existing' => 47991]], 'an existing list near the limit is reported as oversized');
    fixture();
    $options['wp_rocket_settings']['cache_reject_uri'] = ['/members/extra/(.*)'];
    $cache_settings['exclude_paths'] = '/' . str_repeat('a', 47990);
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'oversized' && str_contains($result->message, '(47,991 bytes already in YS CACHE, 17 bytes from WP Rocket)'),
        'the message shows that the existing YS CACHE list is the long one');

    fixture();
    $authorized = false;
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'permission' && !$events && is_plugin_active(SOURCE_PLUGIN_FILE), 'capabilities gate mutations');

    fixture();
    $can_schedule = false;
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'schedule' && !$events && !YSCacheImport::pending() && is_plugin_active(SOURCE_PLUGIN_FILE), 'unavailable recovery scheduling prevents deactivation');

    // 排入復原之前也先重新讀取清單：別的請求排入的工作不能被蓋掉。只有一次讀不到就再讀一次；都讀不到就不切換。
    fixture();
    $can_enable = false;
    $saved_cron = ['publish_future_post' => 123];
    $cron_reads = [false, true];
    YSCacheImport::migrate();
    verify(isset($cron['publish_future_post'], $cron[RECOVERY_EVENT]), 'scheduling the recovery keeps the jobs that other requests scheduled meanwhile');
    $saved_cron = [];
    fixture();
    $cron_reads = [false, false];
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'schedule' && !$events && !$cron && !YSCacheImport::pending() && is_plugin_active(SOURCE_PLUGIN_FILE), 'a schedule that cannot be read prevents the switch');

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

    // 切換要停用舊外掛、存設定、改寫檔案，要好幾秒：這段時間別的請求排入的工作（例如預約發布的文章）不能被蓋掉。
    fixture(false);
    $saved_cron = ['publish_future_post' => 123];
    activate_plugin(CORE_FILE);
    verify($cron === $saved_cron && !YSCacheImport::pending(), 'clearing the recovery event keeps the jobs that other requests scheduled meanwhile');
    $saved_cron = [];

    // 讀不到排程清單就不寫：那一次復原排程留著，時間到了沒有要復原的東西，什麼都不改。
    fixture(false);
    $cron_reads = [true, false, false];
    activate_plugin(CORE_FILE);
    verify(wp_next_scheduled(RECOVERY_EVENT) && !YSCacheImport::pending(), 'the recovery event stays when the schedule cannot be read');
    $events = [];
    fresh_request();
    do_action(RECOVERY_EVENT);
    verify(!$events && is_plugin_active(CORE_FILE) && !is_plugin_active(SOURCE_PLUGIN_FILE) && $cache_settings['enabled'], 'a recovery event without a record changes nothing');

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

    // 切換到一半才出現的頁面快取（例如同時有人開啟 SiteGround 主機的動態快取）：還原，訊息指名它。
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

    // WP Rocket 停用之後還有別的快取擋著：切換不會成功。直接說明是哪一個，不必停用 WP Rocket 再還原，也沒有東西要還原。
    foreach (['WP Rocket is active' => [SOURCE_PLUGIN_FILE, CORE_FILE], 'WP Rocket is inactive' => [CORE_FILE]] as $label => $plugins) {
        fixture();
        $active = $plugins;
        $GLOBALS['other'] = 'sg-cachepress';
        $result = YSCacheImport::migrate();
        unset($GLOBALS['other']);
        verify(is_wp_error($result) && $result->code === 'blocked' && $result->message === 'Dynamic Caching in SiteGround Speed Optimizer is on (sg-cachepress).', 'an import that cannot switch says which page cache is in the way: ' . $label);
        verify($asked === [SOURCE_PLUGIN_FILE, 36000], 'the question is asked with the imported settings: ' . $label);
        verify(!$events && !$cron && $active === $plugins && !YSCacheImport::pending() && YSCacheImport::lastResult()['state'] === 'error' && str_contains(YSCacheImport::lastResult()['message'], 'sg-cachepress'),
            'nothing was changed, so nothing is rolled back and the reason stays: ' . $label);
        // 它走了之後，同一個匯入就能完成。WP Rocket 留下的 advanced-cache.php 不擋路。
        $result = YSCacheImport::migrate();
        verify(is_array($result) && $cache_settings['enabled'] && !is_plugin_active(SOURCE_PLUGIN_FILE) && (string) @file_get_contents(ABSPATH . 'advanced-cache.php') === '', 'the same import works once the other page cache is gone: ' . $label);
    }
    // 檔案能不能留給 WP Rocket 自己刪，前面已經看過（canDeactivate()）。WP Rocket 停用了，認不得的檔案就擋著。
    fixture();
    $GLOBALS['other'] = 'advanced-cache.php';
    verify(is_array(YSCacheImport::migrate()) && $cache_settings['enabled'], 'the file of the active WP Rocket is not in the way');
    fixture();
    $active = [CORE_FILE];
    verify(YSCacheImport::migrate()->code === 'blocked' && !$events, 'a file that was written a moment ago is');
    left_behind(BREEZE_DROPIN . '// own');
    verify(YSCacheImport::migrate()->code === 'blocked' && !$events && is_file(ABSPATH . 'advanced-cache.php'), 'a file that somebody changed is');
    $filters['rocket_generate_advanced_cache_file'] = static fn () => false;
    verify(YSCacheImport::migrate()->code === 'blocked' && !$events, 'WP Rocket is not active, so it has nothing to remove');
    unset($GLOBALS['other']);

    fixture();
    $can_enable = false;
    YSCacheImport::migrate();
    $record = YSCacheMigrationState::read('restore');
    $cache_settings = ['enabled' => true, 'rocket_migration_id' => $record['migration_id']];
    fresh_request();
    do_action(RECOVERY_EVENT);
    verify(!is_plugin_active(SOURCE_PLUGIN_FILE) && is_plugin_active(CORE_FILE) && !YSCacheImport::pending(), 'recovery recognizes a committed migration');

    // 讀不到 YS CACHE 的設定：看不出移轉完成了沒有。這時還原，兩個快取外掛就同時開著。一分鐘後再看。
    foreach (['a committed migration' => true, 'a failed switch' => false] as $label => $committed) {
        fixture();
        $can_enable = false;
        YSCacheImport::migrate();
        $record = YSCacheMigrationState::read('restore');
        $cache_settings = ['enabled' => $committed, 'rocket_migration_id' => $record['migration_id']];
        fresh_request();
        $cron = [];
        $GLOBALS['unreadable'] = true;
        do_action(RECOVERY_EVENT);
        $GLOBALS['unreadable'] = false;
        verify(!is_plugin_active(SOURCE_PLUGIN_FILE) && YSCacheImport::pending() && (int) wp_next_scheduled(RECOVERY_EVENT) > 0
            && str_contains(YSCacheImport::lastResult()['message'], 'could not be read'), 'settings that cannot be read postpone the recovery: ' . $label);
        fresh_request();
        do_action(RECOVERY_EVENT);
        verify(is_plugin_active(SOURCE_PLUGIN_FILE) === !$committed && !YSCacheImport::pending(), 'the recovery finishes once they can be read: ' . $label);
    }

    $existing = ['providers' => ['enhance' => ['enabled' => true]], 'exclude_paths' => '/existing/'];
    $result = YSCacheImportSettings::convert(['cache_reject_uri' => ['/new/(.*)']], $existing);
    verify($result['settings']['exclude_paths'] === "/existing/\n/new/*" && $result['settings']['providers']['enhance']['enabled'], 'existing exclusions and providers survive');

    $result = YSCacheImportSettings::convert(['purge_cron_interval' => '0.25', 'purge_cron_unit' => 'MINUTE_IN_SECONDS'], []);
    verify($result['settings']['ttl_seconds'] === 15, 'fractional minutes are preserved to the second');
    $result = YSCacheImportSettings::convert(['purge_cron_interval' => '0.001', 'purge_cron_unit' => 'SECOND_IN_SECONDS'], []);
    verify($result['settings']['ttl_seconds'] === 1, 'positive subsecond lifetimes retain a one-second minimum');
    $result = YSCacheImportSettings::convert(['purge_cron_interval' => 8, 'purge_cron_unit' => 'DAY_IN_SECONDS'], []);
    verify($result['settings']['ttl_seconds'] === 43200 && count($result['warnings']) === 1, 'long lifetimes are capped at 12 hours');
    $result = YSCacheImportSettings::convert(['purge_cron_interval' => 0], ['ttl' => 37]);
    verify($result['settings']['ttl_seconds'] === 2220 && !isset($result['settings']['ttl']), 'legacy lifetime survives an indefinite source value');

    // WP Rocket 的「不預載的網址」（preload_excluded_uri）：與排除路徑相同的轉換，另外接受 * 開頭；重複的略過，轉不了的
    // （查詢字串、錨點，包括帶查詢字串的完整網址）與放不進 48000 位元組的只分別提醒，不擋下匯入；正規式以 regex: 開頭接手。
    // WP Rocket 比對前以 user_trailingslashit() 處理規則：/author/(.*) 是 /author/(.*)/，不含 /author/ 本身，轉成 /author/*/。
    // 轉不了的規則列在提醒裡（最多五條，以 WordPress 的清單分隔符號接起來）：匯入後 WP Rocket 已停用，使用者才知道要改寫哪幾條。
    $skipped = static fn (array $rules): string => count($rules) === 1
        ? '1 preload exclusion was skipped because it matches no page or the whole site: ' . $rules[0] . '. “Do not preload these pages” compares paths, without query strings or anchors. If you still need it, add a path rule there.'
        : count($rules) . ' preload exclusions were skipped because they match no page or the whole site: ' . implode(', ', array_slice($rules, 0, 5)) . (count($rules) > 5 ? '…' : '')
            . '. “Do not preload these pages” compares paths, without query strings or anchors. If you still need them, add path rules there.';
    $overflowed = static fn (int $count): string => $count === 1
        ? '1 preload exclusion did not fit within the 48,000-byte limit of “Do not preload these pages” (about 16,000 Chinese characters) and was not imported. If you still need it, shorten that list first, for example by combining paths with *.'
        : $count . ' preload exclusions did not fit within the 48,000-byte limit of “Do not preload these pages” (about 16,000 Chinese characters) and were not imported. If you still need them, shorten that list first, for example by combining paths with *.';
    $result = YSCacheImportSettings::convert(['preload_excluded_uri' => ['/author/(.*)', '(.*)/feed/', 'https://sample.test/%E6%B4%BB%E5%8B%95/', '/existing/',
        '/tag/(one|two)/', '/search?s=(.*)', '/author/(.*)', '//cdn.example/x/', 'https://sample.test/?s=(.*)', 'https://sample.test/(.*)?add-to-cart=(.*)',
        'https://sample.test/shop/(.*)', '/about/#team']], ['preload_exclude' => '/existing/']);
    verify($result['settings']['preload_exclude'] === "/existing/\n/author/*/\n*/feed/\n/活動/\nregex:/tag/(one|two)\n/shop/*/"
        && $result['warnings'] === [$skipped(['/search?s=(.*)', '//cdn.example/x/', 'https://sample.test/?s=(.*)', 'https://sample.test/(.*)?add-to-cart=(.*)', '/about/#team'])]
        && $result['oversized'] === [], 'preload exclusions convert like WP Rocket, skip duplicates and warn about the rest');
    // 與設定頁存檔相同的轉換（YSCachePreloadRules）：WP Rocket 的 /?(.*)、/??(.*) 是「斜線可有可無再接任意字元」，結尾的 /? 去掉，
    // 沒有路徑的完整網址是首頁，^https://… 也是完整網址；? 當量詞的其他寫法（/products?/）與路徑中間的完整網址以正規式接手。
    $result = YSCacheImportSettings::convert(['preload_excluded_uri' => ['/shop/?(.*)', '/checkout/??(.*)', '/blog/?', '/news/?$', 'https://sample.test',
        '^https://sample.test/landing/', '/products?/(.*)', '/go/https://partner.example/(.*)']], []);
    verify($result['settings']['preload_exclude'] === "/shop*/\n/checkout*/\n/blog\n/news\n/\n/landing/\nregex:/products?/(.*)\nregex:/go/https://partner.example/(.*)"
        && $result['warnings'] === [],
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
    $result = YSCacheImportSettings::convert(['preload_excluded_uri' => ['/one-more/', '/two-more/']], ['preload_exclude' => '/' . str_repeat('a', 47985)]);
    verify(str_ends_with($result['settings']['preload_exclude'], "\n/one-more/") && strlen($result['settings']['preload_exclude']) <= 48000
        && $result['warnings'] === [$overflowed(1)], 'preload exclusions stop at 48000 bytes with a length message');
    // 兩種原因同時出現時分開提醒：格式要改寫，長度要先縮短清單。
    $result = YSCacheImportSettings::convert(['preload_excluded_uri' => ['/tag/?q=(.*)', '/one-more/', '/two-more/', '/three-more/']], ['preload_exclude' => '/' . str_repeat('a', 47985)]);
    verify($result['warnings'] === [$skipped(['/tag/?q=(.*)']), $overflowed(2)], 'unconvertible and oversized preload exclusions are reported separately');
    $result = YSCacheImportSettings::convert([], []);
    verify($result['settings']['preload_exclude'] === '' && $result['warnings'] === [], 'no preload exclusions to import');
    fixture(false);
    $options['wp_rocket_settings']['preload_excluded_uri'] = ['/tag/?q=(.*)', '/author/(.*)'];
    activate_plugin(CORE_FILE);
    $result = YSCacheImport::lastResult();
    verify($result['state'] === 'success' && $cache_settings['preload_exclude'] === '/author/*/'
        && $result['warnings'] === [$skipped(['/tag/?q=(.*)'])], 'an unconvertible preload exclusion only warns');

    // 提醒裡的清單以 WordPress 的清單分隔符號接起來（中文是「、」），最多五條。
    $GLOBALS['list_separator'] = '、';
    $result = YSCacheImportSettings::convert(['cache_reject_uri' => ['/a(', '/b(', '/c(', '/d(', '/e(', '/f(']], []);
    unset($GLOBALS['list_separator']);
    verify($result['warnings'] === ['These exclusion rules were not imported because they match no page on this site or are not valid regular expressions: /a(、/b(、/c(、/d(、/e(….', ...array_slice($result['warnings'], 1)],
        'skipped rules use the list separator and stop at five: ' . json_encode($result['warnings'], JSON_UNESCAPED_UNICODE));

    // 匯入頁的表單有 name="action" 的隱藏欄位（admin-ajax 的動作名稱），form.action 拿到的是那個欄位：按鈕要送到表單的
    // action 屬性（admin-ajax.php），不能用 form.action，否則每次匯入與還原都送到不存在的網址。
    $importAdmin = (string) file_get_contents(dirname(__DIR__) . '/src/Admin/YSCacheImportAdmin.php');
    $importScript = (string) file_get_contents(dirname(__DIR__) . '/assets/js/ys-cache-import.js');
    verify(str_contains($importAdmin, '<input type="hidden" name="action"') && str_contains($importScript, "form.getAttribute('action')")
        && !preg_match('/\bform\.action\b/', $importScript), 'the import button posts to the form action attribute, not the hidden action field');

    // ---------- FlyingPress：啟用 YS CACHE 時自動移轉 ----------
    $fpSettings = [
        'cache_bypass_urls' => ['/members/', 'https://sample.test/landing/', 'checkout', '/%E7%B6%B2%E9%A0%81/', 'sample.test/promo/'],
        'cache_bypass_cookies' => ['^wp_woocommerce_session_', 'fixture_cookie.*', '^exact_cookie$'],
        'cache_include_queries' => ['color', 'Size'],
        'cache_link_prefetch' => false,
        'cache_logged_in' => false,
        'cache_mobile' => true,
        'cdn' => true,
        'cdn_type' => 'custom',
        'cdn_url' => 'https://cdn.sample.test/',
        'cdn_file_types' => 'image',
        'cache_refresh' => true,
        'cache_refresh_interval' => '6hours',
        'license_status' => 'active',
    ];

    function fp_fixture(bool $coreActive = true): void
    {
        global $active, $installed, $options, $fpSettings, $bunny_zone, $wp_config_status;
        fixture($coreActive);
        $active = $coreActive ? [FP_FILE, CORE_FILE] : [FP_FILE];
        $installed = [FP_FILE => ['Name' => 'FlyingPress']];
        $options = ['FLYING_PRESS_CONFIG' => $fpSettings, 'siteurl' => 'https://sample.test'];
        $bunny_zone = null;
        $wp_config_status = 'written';
        file_put_contents(ABSPATH . 'advanced-cache.php', FP_DROPIN);
    }

    $queryWarning = 'Some FlyingPress query parameters were not imported: Size. YS CACHE caches separate copies only for parameter names made of lowercase letters, digits, - and _.';

    fp_fixture(false);
    verify(YSCacheImport::sourceActive(), 'an active FlyingPress counts as a source to switch from');
    activate_plugin(CORE_FILE);
    verify($events === ['activate:' . CORE_FILE, 'schedule-recovery', 'deactivate:' . FP_FILE, 'enable-cache', 'wp-config:file'],
        'activating YS CACHE switches from FlyingPress, then writes WP_CACHE from the file');
    verify(is_plugin_active(CORE_FILE) && !is_plugin_active(FP_FILE) && $cache_settings['enabled'] && !$config_preserved,
        'FlyingPress is off, YS CACHE is on, and the WP Rocket filter is not used');
    $result = YSCacheImport::lastResult();
    verify($result['state'] === 'success' && !YSCacheImport::pending() && !$cron, 'the FlyingPress switch is recorded as a success and the rollback is cleared');
    verify($cache_settings['exclude_paths'] === "*/members/*\n/landing/*\n*checkout*\n*/網頁/*\n/promo/*", 'FlyingPress page exclusions become path rules');
    verify($cache_settings['exclude_cookies'] === "wp_woocommerce_session_\nregex:fixture_cookie.*\nexact_cookie", 'anchored FlyingPress cookie rules become name prefixes, the others keep matching anywhere in the name');
    verify($cache_settings['cache_query_params'] === 'color' && $cache_settings['prefetch'] === false, 'query parameters and link prefetch carry over');
    $cdn = $cache_settings['providers']['cdn'];
    // 改不改寫只看 rewrite_urls、rewrite_images（CNAME 層沒有開關）：兩個都關，網域與範圍留著。
    $routes = new ReflectionMethod(YangSheep\Cache\YSCacheProviders::class, 'routingHosts');
    verify(count($cdn) === 1 && $cdn[0]['provider'] === 'cname' && $cdn[0]['hostname'] === 'cdn.sample.test' && !$cdn[0]['rewrite_images']
        && !$cdn[0]['rewrite_urls'] && $cdn[0]['scope'] === 'static' && $routes->invoke(null, ['cdn' => $cdn]) === [],
        'an image CDN without a Bunny credential becomes a CNAME layer that rewrites nothing until someone checks it');
    verify($result['warnings'] === [$queryWarning, 'YS CACHE could not confirm that cdn.sample.test serves this site\'s files, so it was added to the CDN settings without rewriting any addresses. After checking it, tick “Rewrite public asset URLs to this CDN hostname” for that layer and save.',
        'FlyingPress served only images from this CDN. Once you tick the box, YS CACHE also serves CSS, JavaScript, fonts and media files from it.'], 'warnings explain what differs');
    // 再匯入一次：同一個網域已經在設定裡（不改寫的 CNAME 層），不重複加入。
    $again = YSCacheImportSettings::convertFlyingPress($fpSettings, $cache_settings);
    verify(count($again['settings']['providers']['cdn']) === 1 && in_array('cdn.sample.test is already in the YS CACHE CDN settings. Its settings were kept.', $again['warnings'], true),
        'importing again does not add the same CDN hostname twice');
    verify($cache_settings['ttl_seconds'] === 21600, 'a FlyingPress refresh every 6 hours becomes a 6-hour lifetime');

    // Cache Purger for BunnyCDN 的金鑰讀得到拉取區、拉取區有這個網域：建立能清除的 Bunny 層；金鑰不寫進移轉紀錄。
    fp_fixture(false);
    $options['FLYING_PRESS_CONFIG']['cdn_url'] = 'sample.b-cdn.net';
    $options['FLYING_PRESS_CONFIG']['cdn_file_types'] = 'all';
    $options['bunnycdn_api_key'] = 'bunny-fixture-key';
    $options['bunnycdn_pull_zone'] = '1000001';
    $bunny_zone = ['id' => 1000001, 'hosts' => ['sample.b-cdn.net']];
    activate_plugin(CORE_FILE);
    $cdn = $cache_settings['providers']['cdn'];
    verify(in_array('bunny-lookup', $events, true) && count($cdn) === 1 && $cdn[0]['provider'] === 'bunny' && $cdn[0]['enabled']
        && $cdn[0]['zone_id'] === '1000001' && $cdn[0]['token'] === 'bunny-fixture-key' && $cdn[0]['hostname'] === 'sample.b-cdn.net'
        && $cdn[0]['rewrite_urls'] && $cdn[0]['rewrite_images'] && $cdn[0]['scope'] === 'static' && $cdn[0]['auto_purge'] === 'inherit',
        'a confirmed Bunny pull zone becomes a purgeable Bunny layer for every file type');
    verify(($routes->invoke(null, ['cdn' => $cdn])['image']['host'] ?? '') === 'sample.b-cdn.net', 'a confirmed Bunny layer rewrites file addresses right away');
    verify(!str_contains(json_encode(YSCacheImport::lastResult()) . json_encode($wpdb->records), 'bunny-fixture-key'), 'the Bunny key stays out of the migration records');
    verify(YSCacheImport::lastResult()['warnings'] === [$queryWarning], 'a confirmed Bunny layer needs no CDN warning');

    // 金鑰在、拉取區卻沒有這個網域：照樣改寫網址（CNAME 層），提醒還不能清除。
    fp_fixture(false);
    $options['FLYING_PRESS_CONFIG']['cdn_url'] = 'https://other.b-cdn.net';
    $options['FLYING_PRESS_CONFIG']['cdn_file_types'] = 'css_js_font';
    $options['bunnycdn_api_key'] = 'bunny-fixture-key';
    $options['bunnycdn_pull_zone'] = '1000001';
    $bunny_zone = ['id' => 1000001, 'hosts' => ['sample.b-cdn.net']];
    activate_plugin(CORE_FILE);
    $cdn = $cache_settings['providers']['cdn'];
    verify($cdn[0]['provider'] === 'cname' && $cdn[0]['scope'] === 'code' && !$cdn[0]['rewrite_urls'] && !$cdn[0]['rewrite_images'] && !isset($cdn[0]['token'])
        && $routes->invoke(null, ['cdn' => $cdn]) === [], 'CSS, JavaScript and fonts become a code layer that rewrites nothing, without the unconfirmed key');
    verify(array_slice(YSCacheImport::lastResult()['warnings'], 1) === [
        'FlyingPress also served fonts from the CDN. YS CACHE serves CSS and JavaScript from it, and fonts from the site.',
        'The Bunny CDN credential on this site could not be confirmed for other.b-cdn.net, so it was added to the CDN settings without rewriting any addresses. After checking that it serves this site\'s files, tick “Rewrite public asset URLs to this CDN hostname” for that layer, or add it as a Bunny CDN layer so YS CACHE can also purge it.',
    ], 'an unconfirmed Bunny key and the font difference are both explained');

    // Cache refresh：FlyingPress 每隔一段時間清除全部頁面。間隔比 YS CACHE 的效期短才換過來，頁面不會比以前舊；沒開、比較長或沒有這個設定就保留。
    $refreshCases = [
        [['cache_refresh' => true, 'cache_refresh_interval' => '2hours'], ['ttl_seconds' => 28800], 7200],
        [['cache_refresh' => true], ['ttl_seconds' => 28800], 7200],
        [['cache_refresh' => true, 'cache_refresh_interval' => 'twicedaily'], ['ttl_seconds' => 28800], 28800],
        [['cache_refresh' => true, 'cache_refresh_interval' => 'daily'], ['ttl_seconds' => 43200], 43200],
        [['cache_refresh' => true, 'cache_refresh_interval' => '6hours'], [], 21600],
        [['cache_refresh' => false, 'cache_refresh_interval' => '2hours'], ['ttl_seconds' => 28800], 28800],
        [['cache_refresh' => false, 'cache_lifespan' => '2hours'], ['ttl_seconds' => 28800], 28800],
        [['cache_lifespan' => 'hourly'], ['ttl_seconds' => 28800], 3600],
        [['cache_lifespan' => 'never'], ['ttl_seconds' => 28800], 28800],
        [['cache_refresh' => true, 'cache_refresh_interval' => 'unknown'], ['ttl_seconds' => 28800], 28800],
        [[], ['ttl_seconds' => 28800], 28800],
        // 舊設定只有 ttl（分鐘）時，先換成秒再比較：37 分鐘比 2 小時短，保留。
        [['cache_refresh' => true, 'cache_refresh_interval' => '2hours'], ['ttl' => 37], 2220],
    ];
    foreach ($refreshCases as [$source, $current, $expected]) {
        $converted = YSCacheImportSettings::convertFlyingPress($source, $current);
        verify(($converted['settings']['ttl_seconds'] ?? null) === $expected && $converted['warnings'] === [],
            'FlyingPress cache refresh ' . json_encode($source) . ' gives a lifetime of ' . $expected);
    }

    // FlyingCDN 不能轉；Cloudflare：cfut_ 開頭是 API 權杖（不用 email），37～45 個十六進位字元是 Global API Key（要 email）。
    $converted = YSCacheImportSettings::convertFlyingPress(['cdn' => true, 'cdn_type' => 'flying_cdn', 'cf_zone_id' => str_repeat('b', 32), 'cf_api_key' => 'cfut_fixture', 'cf_email' => 'owner@example.com', 'cf_page_caching' => true], []);
    $cdn = $converted['settings']['providers']['cdn'];
    verify(count($cdn) === 1 && $cdn[0]['provider'] === 'cloudflare' && $cdn[0]['auth_type'] === 'token' && $cdn[0]['auth_email'] === '' && $cdn[0]['token'] === 'cfut_fixture'
        && $converted['warnings'] === ['FlyingCDN cannot be imported. Files are served from the site until you set up a CDN in YS CACHE.',
            'FlyingPress let Cloudflare cache pages. YS CACHE purges Cloudflare after changes but does not turn on page caching there.'],
        'an API token imports without the email; FlyingCDN and Cloudflare page caching are explained');
    $converted = YSCacheImportSettings::convertFlyingPress(['cf_zone_id' => str_repeat('c', 32), 'cf_api_key' => str_repeat('a', 37), 'cf_email' => 'owner@example.com'], []);
    $cdn = $converted['settings']['providers']['cdn'];
    verify($cdn[0]['auth_type'] === 'global_key' && $cdn[0]['auth_email'] === 'owner@example.com', 'a Global API Key imports with the account email');
    $converted = YSCacheImportSettings::convertFlyingPress(['cf_zone_id' => str_repeat('c', 32), 'cf_api_key' => str_repeat('a', 37)], []);
    verify($converted['settings']['providers']['cdn'] === [] && $converted['warnings'] === ['The source Cloudflare zone or credentials were incomplete. Configure the integration in YS CACHE to enable purging.'],
        'a Global API Key without the email is not imported');
    $converted = YSCacheImportSettings::convertFlyingPress(['cache_logged_in' => true, 'object_cache' => true], ['ttl' => 37]);
    verify($converted['warnings'] === ['FlyingPress cached pages for signed-in users. YS CACHE never caches pages for signed-in users.',
        'The FlyingPress object cache stopped with FlyingPress. YS CACHE does not include an object cache.']
        && $converted['settings']['ttl_seconds'] === 2220 && !isset($converted['settings']['ttl']), 'signed-in caching and the object cache are explained; the lifetime stays');
    $converted = YSCacheImportSettings::convertFlyingPress(['cdn' => true, 'cdn_type' => 'custom', 'cdn_url' => 'https://cdn.sample.test'],
        ['providers' => ['cdn' => [['provider' => 'cname', 'hostname' => 'img.sample.test', 'rewrite_images' => true]]]]);
    verify(count($converted['settings']['providers']['cdn']) === 1 && $converted['warnings'] === ['YS CACHE already serves files from a CDN. Its settings were kept.'],
        'an existing YS CACHE CDN is kept');

    // 網址排除規則：FlyingPress 比對含網域的完整網址，網域就含有的文字等於不快取整個網站；別的網站、錨點比對不到頁面。都只略過並列出來。
    $GLOBALS['options'] = ['siteurl' => 'https://sample.test'];
    $everything = static fn (string $rule): string => 'These exclusion rules were not imported because they would keep the whole site, or every visitor, out of the cache: ' . $rule . '.';
    $nothing = static fn (string $rule): string => 'These exclusion rules were not imported because they match no page on this site or are not valid regular expressions: ' . $rule . '.';
    foreach (['/', 'sample', 'a', 'https://sample.test/', '*', '/*', 'http://sample.test/(.*)'] as $rule) {
        $converted = YSCacheImportSettings::convertFlyingPress(['cache_bypass_urls' => [$rule]], []);
        verify($converted['settings']['exclude_paths'] === '' && $converted['warnings'] === [$everything($rule)], 'a FlyingPress exclusion for the whole site is skipped: ' . $rule);
    }
    foreach (['https://other.example/x', 'other.example/sample.test/x', '//cdn.example/x', 'ftp://files/x', '/about/#team', 'a b', 'back\\slash'] as $rule) {
        $converted = YSCacheImportSettings::convertFlyingPress(['cache_bypass_urls' => [$rule]], []);
        verify($converted['settings']['exclude_paths'] === '' && $converted['warnings'] === [$nothing($rule)], 'a FlyingPress exclusion that matches no page is skipped: ' . $rule . ' ' . json_encode($converted['warnings']));
    }
    foreach (['/Shop/' => '*/Shop/*', 'HTTPS://SAMPLE.TEST/Landing/' => '/Landing/*', '//sample.test/sale/' => '/sale/*', 'faq' => '*faq*', 'mailto:x' => '*mailto:x*',
        // FlyingPress 把 * 與 (.*) 當成文字；寫的人要的是萬用字元。其他符號在一般寫法裡是文字，與 FlyingPress 相同。
        '/shop/*' => '*/shop/*', '/shop/(.*)/sale/' => '*/shop/*/sale/*', '(a|b)' => '*(a|b)*', '/a=b/' => '*/a=b/*',
        // 可能跨過網域與路徑，也可能整段在路徑裡：兩種都排除。
        'test/shop/' => "/shop/*\n*test/shop/*", 'le.test/x' => "/x*\n*le.test/x*"] as $rule => $expected) {
        $converted = YSCacheImportSettings::convertFlyingPress(['cache_bypass_urls' => [$rule]], []);
        verify($converted['settings']['exclude_paths'] === $expected && $converted['warnings'] === [], 'FlyingPress page exclusion ' . $rule . ': ' . $converted['settings']['exclude_paths']);
    }
    // 查詢字串：帶這個參數的頁面不另外快取，路徑不排除；沒有列在另外快取的參數裡的，YS CACHE 本來就不快取，不必提醒。
    foreach ([['?color=', "size", ['color']], ['/shop/?color=red', "size", ['color']], ['color=red', "size", ['color']], ['%3Fcolor', "size", ['color']], ['&size=', "color", ['size']],
        ['?', '', ['color', 'size']], ['?ref=', "color\nsize", []], ['utm=1', "color\nsize", []]] as [$rule, $kept, $dropped]) {
        $converted = YSCacheImportSettings::convertFlyingPress(['cache_bypass_urls' => [$rule], 'cache_include_queries' => ['color', 'size']], []);
        verify($converted['settings']['exclude_paths'] === '' && $converted['settings']['cache_query_params'] === $kept
            && $converted['warnings'] === ($dropped === [] ? [] : ['Pages with these parameters in the address are not cached, because FlyingPress excluded them: ' . implode(', ', $dropped) . '.']),
            'FlyingPress query exclusion ' . $rule . ': ' . json_encode([$converted['settings']['cache_query_params'], $converted['warnings']]));
    }
    $converted = YSCacheImportSettings::convertFlyingPress(['cache_bypass_urls' => ['?s=']], ['cache_search' => true]);
    verify($converted['settings']['cache_search'] === false && YSCacheImportSettings::convertFlyingPress(['cache_bypass_urls' => ['?ref=']], ['cache_search' => true])['settings']['cache_search'] === true,
        'excluding ?s= keeps search results out of the cache');

    // cookie 規則：FlyingPress 以正規式比對名稱的任何位置，不分大小寫。
    $converted = YSCacheImportSettings::convertFlyingPress(['cache_bypass_cookies' => ['(wp|wc)_session', '^member$', '^vip(.*)', '^Member', '_member$', 'tier[0-9]+']], []);
    verify($converted['settings']['exclude_cookies'] === "regex:(wp|wc)_session\nmember\nvip\nregex:^Member\nregex:_member$\nregex:tier[0-9]+" && $converted['warnings'] === [],
        'FlyingPress cookie rules match the same names as before: ' . $converted['settings']['exclude_cookies']);
    $converted = YSCacheImportSettings::convertFlyingPress(['cache_bypass_cookies' => ['^', '.*', 'tier(', 'member']], []);
    verify($converted['settings']['exclude_cookies'] === 'regex:member' && $converted['warnings'] === [$everything('^, .*'), $nothing('tier(')], 'cookie rules for every visitor and broken ones are skipped');

    // WordPress 在子資料夾（siteurl https://sample.test/wp）：FlyingPress 比對 https://sample.test/wp/ 加上請求路徑。
    $sub = ['siteurl' => 'https://sample.test/wp'];
    foreach (['/wp/', 'wp/', 'sample.test/wp'] as $rule) {
        $converted = YSCacheImportSettings::convertFlyingPress(['cache_bypass_urls' => [$rule]], [], $sub);
        verify($converted['settings']['exclude_paths'] === '' && $converted['warnings'] === [$everything($rule)], 'an exclusion for the whole subfolder install is skipped: ' . $rule);
    }
    foreach (['/wp/about/' => "/about/*\n*/wp/about/*", 'wp/about' => "/about*\n*wp/about*", 'test/wp/x' => "/x*\n*test/wp/x*"] as $rule => $expected) {
        $converted = YSCacheImportSettings::convertFlyingPress(['cache_bypass_urls' => [$rule]], [], $sub);
        verify($converted['settings']['exclude_paths'] === $expected, 'page exclusion under a subfolder install: ' . $rule . ' ' . $converted['settings']['exclude_paths']);
    }
    $converted = YSCacheImportSettings::convertFlyingPress(['cache_bypass_urls' => ['sample.test/wp/about', 'https://sample.test/wp/shop/', '/about/']], [], $sub);
    verify($converted['settings']['exclude_paths'] === "/about*\n/shop/*\n*/about/*", 'a subfolder install keeps only the path after siteurl');
    $converted = YSCacheImportSettings::convertFlyingPress(['cache_bypass_urls' => ['/about/', 'faq']], [], ['siteurl' => '']);
    verify($converted['settings']['exclude_paths'] === "*/about/*\n*faq*", 'without a site address the text is looked for in the path');

    // 網站程式掛在 FlyingPress 篩選器上：依值分開快取的 cookie 改成排除；flying_press_is_cacheable 只能提醒。
    $converted = YSCacheImportSettings::convertFlyingPress([], [], ['include_cookies' => ['wmc_current_currency', 'lang.code', '']]);
    verify($converted['settings']['exclude_cookies'] === "wmc_current_currency\nregex:^lang\\.code$", 'an unusual cookie name is matched exactly: ' . $converted['settings']['exclude_cookies']);
    $converted = YSCacheImportSettings::convertFlyingPress([], [], ['include_cookies' => ['wmc_current_currency'], 'cacheable_filter' => true]);
    verify($converted['settings']['exclude_cookies'] === 'wmc_current_currency' && $converted['warnings'] === [
        'FlyingPress cached a separate copy for each value of these cookies: wmc_current_currency. YS CACHE does not use the cache for visitors who have them, and visitors without them all get the same cached page.',
        'Code on this site decided through the flying_press_is_cacheable filter which pages FlyingPress cached. YS CACHE does not read that filter. Add the pages it kept out of the cache to the exclusions.',
    ], 'cookies FlyingPress cached per value become exclusions; the cacheable filter is explained');
    fp_fixture();
    $options['FLYING_PRESS_CONFIG']['cache_bypass_urls'] = array_map(static fn (int $n): string => sprintf('/members/private-area-%04d/', $n), range(1, 1700));
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'oversized'
        && str_contains($result->message, 'FlyingPress “Exclude Pages from Cache” and YS CACHE “Exclusions → Paths” would come to 50,999 bytes together (0 bytes already in YS CACHE, 50,999 bytes from FlyingPress)')
        && str_contains($result->message, 'Nothing was imported.') && !$events && is_plugin_active(FP_FILE), 'an oversized FlyingPress list stops the switch with a length message');

    // FlyingPress 5.6 自己一定掛 flying_press_is_cacheable（WooCommerce、Pretty Links 整合），這些不提醒。
    $ownCallbacks = [
        'FlyingPress\\Integrations\\WooCommerce::is_cacheable' => ['function' => ['FlyingPress\\Integrations\\WooCommerce', 'is_cacheable'], 'accepted_args' => 1],
        'FlyingPress\\Integrations\\Plugins\\Marketing\\PrettyLinks::is_cacheable' => ['function' => ['\\FlyingPress\\Integrations\\Plugins\\Marketing\\PrettyLinks', 'is_cacheable'], 'accepted_args' => 1],
    ];
    fp_fixture(false);
    $GLOBALS['wp_filter']['flying_press_is_cacheable'] = (object) ['callbacks' => [10 => $ownCallbacks]];
    activate_plugin(CORE_FILE);
    verify(!is_plugin_active(FP_FILE) && !in_array('Code on this site decided through the flying_press_is_cacheable filter which pages FlyingPress cached. YS CACHE does not read that filter. Add the pages it kept out of the cache to the exclusions.', YSCacheImport::lastResult()['warnings'], true),
        'FlyingPress\'s own flying_press_is_cacheable callbacks give no warning');

    fp_fixture(false);
    $filters['flying_press_cache_include_cookies'] = static fn (array $cookies): array => [...$cookies, 'wmc_current_currency'];
    $GLOBALS['wp_filter']['flying_press_is_cacheable'] = (object) ['callbacks' => [10 => $ownCallbacks, 20 => ['site' => ['function' => static fn (bool $cacheable): bool => $cacheable, 'accepted_args' => 1]]]];
    activate_plugin(CORE_FILE);
    verify(!is_plugin_active(FP_FILE) && str_ends_with($cache_settings['exclude_cookies'], "\nwmc_current_currency")
        && in_array('Code on this site decided through the flying_press_is_cacheable filter which pages FlyingPress cached. YS CACHE does not read that filter. Add the pages it kept out of the cache to the exclusions.', YSCacheImport::lastResult()['warnings'], true)
        && count(YSCacheImport::lastResult()['warnings']) === 5, 'the switch reads FlyingPress filters and flags callbacks from other code');
    unset($filters['flying_press_cache_include_cookies'], $GLOBALS['wp_filter']['flying_press_is_cacheable']);

    // drop-in 要是 FlyingPress 的，或已經不在用的外掛留下的（這裡是 WP Rocket）；認不得的時候不停用 FlyingPress。
    fp_fixture();
    left_behind(ROCKET_DROPIN);
    $result = YSCacheImport::migrate();
    verify(!is_wp_error($result) && !is_plugin_active(FP_FILE) && !is_file(ABSPATH . 'advanced-cache.php'), 'a drop-in left by WP Rocket does not keep FlyingPress on');
    fp_fixture();
    file_put_contents(ABSPATH . 'advanced-cache.php', "<?php\n// FlyingPress\n// edited by hand");
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'dropin' && is_plugin_active(FP_FILE), 'a drop-in that only mentions FlyingPress does not count');

    // wp-config.php 寫不進去：照樣切換，提醒為什麼提前快取還不能運作。
    fp_fixture(false);
    $wp_config_status = 'readonly';
    activate_plugin(CORE_FILE);
    verify($cache_settings['enabled'] && end(YSCacheImport::lastResult()['warnings']) === 'WP_CACHE is off, so the early cache cannot run. wp-config.php is not writable.',
        'a read-only wp-config.php is explained after the switch');

    // YS CACHE 開不起來：60 秒後的排程（或下一次進後台）重新啟用 FlyingPress。
    fp_fixture();
    $can_enable = false;
    $result = YSCacheImport::migrate();
    verify(is_wp_error($result) && $result->code === 'restore' && YSCacheImport::pending() && !is_plugin_active(FP_FILE) && !in_array('wp-config:file', $events, true),
        'a failed switch from FlyingPress leaves a rollback record and does not touch wp-config.php');
    fresh_request();
    do_action(RECOVERY_EVENT);
    verify(is_plugin_active(FP_FILE) && !YSCacheImport::pending() && YSCacheImport::lastResult()['state'] === 'restored' && !$cache_settings['enabled'],
        'the rollback turns FlyingPress back on');

    // 讀不到 YS CACHE 存著的設定（資料庫忙）：不開始匯入。照預設值合併的話，存著的排除規則與 CDN 就不見了。
    foreach (['fixture' => SOURCE_PLUGIN_FILE, 'fp_fixture' => FP_FILE] as $prepare => $source) {
        $prepare();
        $cache_settings['exclude_paths'] = '/existing/';
        $GLOBALS['unreadable'] = true;
        $result = YSCacheImport::migrate();
        $GLOBALS['unreadable'] = false;
        verify(is_wp_error($result) && $result->code === 'unreadable' && str_contains($result->message, 'could not be read') && !$events && !YSCacheImport::pending()
            && is_plugin_active($source) && $cache_settings === ['enabled' => false, 'exclude_paths' => '/existing/'], 'settings that cannot be read stop the import before anything changes: ' . $source);
        $result = YSCacheImport::migrate();
        verify(!is_wp_error($result) && str_starts_with($cache_settings['exclude_paths'], "/existing/\n"), 'trying again keeps the stored rules: ' . $source);
        $prepare();
        $cache_settings['exclude_paths'] = '/existing/';
        $GLOBALS['unreadable'] = 'at first';
        $result = YSCacheImport::migrate();
        verify(!is_wp_error($result) && str_starts_with($cache_settings['exclude_paths'], "/existing/\n"), 'settings that can be read the second time keep the stored rules: ' . $source);
    }

    // WP Rocket 與 FlyingPress 都裝著（外掛清單照名稱排，FlyingPress 在前）：沒有成功的那一次記下是哪一個，它停用之後再匯入的也是它，不是
    // 很久沒用的另一個。啟用中的永遠優先；beta.24 或更早的紀錄沒有寫是哪一個，照清單的第一個。
    foreach (['fixture' => SOURCE_PLUGIN_FILE, 'fp_fixture' => FP_FILE] as $prepare => $source) {
        $prepare();
        $installed = [FP_FILE => ['Name' => 'FlyingPress'], SOURCE_PLUGIN_FILE => ['Name' => 'WP Rocket']];
        $settings = $options;
        $options = [];
        verify(is_wp_error(YSCacheImport::migrate()) && YSCacheImport::lastResult()['state'] === 'error' && YSCacheImport::lastResult()['plugin'] === $installed[$source]['Name'], 'the failed import says which plugin it was about: ' . $source);
        $options = $settings;
        verify(YSCacheImport::findSourcePlugin() === $source, 'the active one');
        $active = [CORE_FILE];
        verify(YSCacheImport::findSourcePlugin() === $source, 'the one whose import failed, although it is inactive now: ' . $source);
        $active = [CORE_FILE, FP_FILE];
        verify(YSCacheImport::findSourcePlugin() === FP_FILE, 'an active one comes first');
        $active = [CORE_FILE];
        // 以 FTP 改了資料夾的名稱（停用外掛常用的做法）：還是同一個外掛。
        $renamed = 'off-' . $source;
        $installed = [FP_FILE => ['Name' => 'FlyingPress'], SOURCE_PLUGIN_FILE => ['Name' => 'WP Rocket'], $renamed => $installed[$source]];
        unset($installed[$source]);
        verify(YSCacheImport::findSourcePlugin() === $renamed, 'its folder was renamed: ' . $source);
        $installed = [FP_FILE => ['Name' => 'FlyingPress'], SOURCE_PLUGIN_FILE => ['Name' => 'WP Rocket']];
        $old = YSCacheImport::lastResult();
        unset($old['plugin']);
        YSCacheMigrationState::write('result', $old);
        verify(YSCacheImport::findSourcePlugin() === FP_FILE, 'a record of beta.24');
        YSCacheMigrationState::write('result', ['plugin' => 'Gone'] + $old);
        verify(YSCacheImport::findSourcePlugin() === FP_FILE, 'a plugin that is gone');
        YSCacheMigrationState::delete('result');
    }

    // 停用來源外掛之後才失敗的：還原時也記得是它。它的檔案不見了就不寫是哪一個，照樣等網站管理員決定。
    foreach (['WP Rocket' => true, '' => false] as $name => $there) {
        fixture();
        $installed = [FP_FILE => ['Name' => 'FlyingPress'], SOURCE_PLUGIN_FILE => ['Name' => 'WP Rocket']];
        $can_enable = false;
        $result = YSCacheImport::migrate();
        verify(is_wp_error($result) && $result->code === 'restore' && !is_plugin_active(SOURCE_PLUGIN_FILE) && YSCacheImport::lastResult()['state'] === 'restoring' && YSCacheImport::lastResult()['plugin'] === 'WP Rocket', 'the switch failed halfway');
        fresh_request();
        if (!$there) {
            unset($installed[SOURCE_PLUGIN_FILE]);
        }
        YSCacheImport::recoverAutomatically();
        verify(YSCacheImport::lastResult()['plugin'] === $name, 'recovery keeps the name: ' . json_encode(YSCacheImport::lastResult()));
    }

    // YS CACHE 用過之後才停用（YSCache::disable()）：先前沒有成功的匯入不再算數。還在還原的、成功的與別的紀錄都留著。
    fixture();
    YSCacheMigrationState::install();
    foreach (['error' => true, 'restored' => true, 'restoring' => false, 'success' => false, 'idle' => false] as $state => $forgotten) {
        $record = ['state' => $state, 'message' => 'x', 'warnings' => []];
        YSCacheMigrationState::write('result', $record);
        YSCacheMigrationState::write('other', ['kept' => true]);
        YSCacheImport::forgetFailure();
        verify(YSCacheImport::lastResult() === ($forgotten ? [] : $record) && YSCacheMigrationState::read('other') === ['kept' => true], 'only an import that did not succeed is forgotten: ' . $state);
        YSCacheMigrationState::delete('result');
        YSCacheMigrationState::delete('other');
    }
    $deletes = $wpdb->deletes;
    YSCacheImport::forgetFailure();
    verify($wpdb->deletes === $deletes, 'nothing to forget, nothing deleted (the table may not exist)');

    // 第一次安裝與重新啟用（YSCache::activate()，見 tests/activation.php）：沒有啟用中的 WP Rocket 或 FlyingPress 時才直接開啟快取；有的話交給自動移轉。
    // 停用中的 FlyingPress 不算（不會自動移轉，也不擋開啟）。
    fp_fixture();
    $active = [CORE_FILE];
    verify(!YSCacheImport::sourceActive(), 'an inactive FlyingPress does not count as a source to switch from');
    fixture();
    $installed = $active = [];
    verify(!YSCacheImport::sourceActive(), 'no cache plugin to switch from');
    $main = (string) file_get_contents(dirname(__DIR__) . '/ys-cache.php');
    verify(preg_match('~register_activation_hook\( __FILE__, static function \( \$network = false \): void \{[^}]*\}\s*[^}]*\\\\YangSheep\\\\Cache\\\\YSCache::activate\(\);\s*\} \);~', $main) === 1,
        'the activation hook calls YSCache::activate() (tests/activation.php)');

    // 以 WP-CLI 啟用（沒有登入的使用者）：命令列本來就能停用外掛，照樣自動移轉。放在最後：WP_CLI 常數定義後無法取消。
    fp_fixture(false);
    $authorized = false;
    define('WP_CLI', true);
    activate_plugin(CORE_FILE);
    verify(!is_plugin_active(FP_FILE) && $cache_settings['enabled'] && YSCacheImport::lastResult()['state'] === 'success', 'activating with WP-CLI also switches from FlyingPress');

    verify(!WP_CACHE || shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' off') === "Automatic import regression checks passed.\n", 'the same with WP_CACHE off');
    echo "Automatic import regression checks passed.\n";
}
