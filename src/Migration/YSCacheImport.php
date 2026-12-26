<?php

namespace YangSheep\Cache\Migration;

use Throwable;
use WP_Error;
use YangSheep\Cache\YSCache;
use YangSheep\Cache\YSCacheCatchUp;
use YangSheep\Cache\YSCacheCdnDiscovery;
use YangSheep\Cache\YSCacheWpConfig;

defined('ABSPATH') || exit;

final class YSCacheImport
{
    private const COMPANION = 'ys-cache-rocket-import/ys-cache-rocket-import.php';
    /** 能自動移轉的快取外掛：外掛標頭的名稱 => [代號, 設定所在的選項]。 */
    private const SOURCES = [
        'WP Rocket' => ['rocket', 'wp_rocket_settings'],
        'FlyingPress' => ['flyingpress', 'FLYING_PRESS_CONFIG'],
    ];
    public const RECOVERY_EVENT = 'ys_cache_rocket_import_recover';
    private const LEGACY_RESTORE = 'ys_cache_rocket_import_restore';
    private static bool $sourceTouched = false;
    private static string $plugin;

    public static function register(string $file): void
    {
        self::$plugin = plugin_basename($file);
        // The activated_plugin hook runs after WordPress has saved its active plugin list.
        add_action('activated_plugin', static function ($plugin, $network = false): void {
            if ($plugin !== self::$plugin || $network || !self::authorized() || is_multisite() || self::pending()) {
                return;
            }
            self::retireCompanion();
            $source = self::findSourcePlugin();
            if ($source !== '' && is_plugin_active($source)) {
                self::migrate(true);
            }
        }, 30, 2);
        add_action(self::RECOVERY_EVENT, [self::class, 'recoverAutomatically']);
        add_action('admin_init', static function (): void {
            if (is_multisite() || !self::authorized()) {
                return;
            }
            self::recoverAutomatically();
            if (!self::pending()) {
                self::retireCompanion();
            }
        }, 2);
    }

    public static function findSourcePlugin(): string
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $first = '';
        foreach (get_plugins() as $file => $headers) {
            if (self::kind($headers['Name'] ?? '') !== '') {
                if (is_plugin_active($file)) {
                    return $file;
                }
                $first = $first ?: $file;
            }
        }
        return $first;
    }

    /** 網站上有啟用中、能自動移轉的快取外掛（WP Rocket 或 FlyingPress）。 */
    public static function sourceActive(): bool
    {
        $source = self::findSourcePlugin();
        return $source !== '' && is_plugin_active($source);
    }

    public static function migrate(bool $activeSourceOnly = false): array|WP_Error
    {
        if (!self::authorized()) {
            return self::permissionError();
        }
        return self::withLock(static function () use ($activeSourceOnly) {
            if (!YSCacheMigrationState::install() || !self::adoptLegacy()) {
                return self::stateError();
            }
            $result = self::cutover($activeSourceOnly);
            if (self::remember($result, 'success') && !is_wp_error($result)) {
                self::clearRecovery();
            }
            return $result;
        });
    }

    public static function restore(): array|WP_Error
    {
        return self::authorized() ? self::recover() : self::permissionError();
    }

    public static function recoverAutomatically(): void
    {
        // Only a recorded, previously authorized switch can be rolled back.
        if (!self::$sourceTouched && !is_multisite() && self::pending()) {
            $result = self::recover();
            if (is_wp_error($result) && in_array($result->get_error_code(), ['lock', 'unreadable'], true)) {
                self::scheduleRecovery();
            }
        }
    }

    public static function lastResult(): array
    {
        return YSCacheMigrationState::read('result');
    }

    public static function pending(): bool
    {
        return (bool) YSCacheMigrationState::read('restore') || (bool) get_option(self::LEGACY_RESTORE);
    }

    private static function authorized(): bool
    {
        // 命令列（wp plugin activate）本來就能啟用、停用任何外掛：以 WP-CLI 啟用 YS CACHE 時同樣自動移轉。
        return (defined('WP_CLI') && WP_CLI) || (current_user_can('manage_options') && current_user_can('activate_plugins'));
    }

    /** 外掛標頭的名稱是哪一種能移轉的快取外掛（rocket、flyingpress），都不是時為空字串。 */
    private static function kind(string $name): string
    {
        foreach (self::SOURCES as $label => [$kind]) {
            if (strcasecmp($name, $label) === 0) {
                return $kind;
            }
        }
        return '';
    }

    private static function sourceKind(string $plugin): string
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        return self::kind((string) ((get_plugins()[$plugin] ?? [])['Name'] ?? ''));
    }

    /** 篩選器上有沒有不屬於這個命名空間的程式（類別方法、函式或在類別裡建立的匿名函式）。 */
    private static function foreignCallback(string $hook, string $namespace): bool
    {
        $registered = $GLOBALS['wp_filter'][$hook] ?? null;
        $callbacks = is_object($registered) && isset($registered->callbacks) ? $registered->callbacks : (is_array($registered) ? $registered : []);
        foreach ((array) $callbacks as $priority) {
            foreach ((array) $priority as $callback) {
                $function = is_array($callback) ? ($callback['function'] ?? null) : null;
                if ($function === null) {
                    continue;
                }
                if (is_array($function) && isset($function[0])) {
                    $owner = is_object($function[0]) ? get_class($function[0]) : (string) $function[0];
                } elseif ($function instanceof \Closure) {
                    $owner = (new \ReflectionFunction($function))->getClosureScopeClass()?->getName() ?? '';
                } else {
                    $owner = is_object($function) ? get_class($function) : (string) $function;
                }
                if (stripos(ltrim($owner, '\\'), $namespace) !== 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Cache Purger for BunnyCDN 的金鑰與拉取區 ID（FlyingPress 的 CDN 是 Bunny 時用來建立能清除的 Bunny 層）。 */
    private static function bunnyCredentials(): array
    {
        $key = get_option('bunnycdn_api_key');
        $zone = get_option('bunnycdn_pull_zone');
        return [
            'api_key' => is_string($key) ? trim($key) : '',
            'pull_zone' => is_string($zone) || is_int($zone) ? trim((string) $zone) : '',
        ];
    }

    /** 以 Bunny API 確認這把金鑰讀得到這個拉取區、而且拉取區有這個網域（唯讀查詢，YSCacheCdnDiscovery）。 */
    public static function verifyBunny(string $key, string $zone, string $host): bool
    {
        if (!class_exists(YSCacheCdnDiscovery::class)) {
            return false;
        }
        $found = YSCacheCdnDiscovery::discover([
            'provider' => 'bunny',
            'enabled' => true,
            'token' => $key,
            'zone_id' => $zone,
            'hostname' => $host,
            'role' => 'images',
            'scope' => 'static',
            'rewrite_images' => true,
        ]);
        return ($found['status'] ?? '') === 'ok' && (string) ($found['resource']['id'] ?? '') === $zone;
    }

    private static function retireCompanion(): void
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        if (is_plugin_active(self::COMPANION) && current_user_can('deactivate_plugin', self::COMPANION)) {
            deactivate_plugins(self::COMPANION, true, false);
        }
    }

    private static function permissionError(): WP_Error
    {
        return new WP_Error('permission', __('Your account does not have permission to run the import.', 'ys-cache'));
    }

    /** YS CACHE 存著的設定，讀不到時是 null。is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的 YSCache。 */
    private static function cacheSettings(): ?array
    {
        return is_callable([YSCache::class, 'knownSettings']) ? YSCache::knownSettings(true) : YSCache::settings(true);
    }

    private static function unreadableError(): WP_Error
    {
        return new WP_Error('unreadable', __('The YS CACHE settings could not be read from the database. Try again in a moment.', 'ys-cache'));
    }

    private static function stateError(): WP_Error
    {
        return new WP_Error('migration_state', __('Could not save the import status. Check database permissions.', 'ys-cache'));
    }

    private static function adoptLegacy(): bool
    {
        $legacy = get_option(self::LEGACY_RESTORE);
        if (!$legacy) {
            return true;
        }
        if (!YSCacheMigrationState::read('restore') && !YSCacheMigrationState::write('restore', [
            'plugin' => is_array($legacy) ? ($legacy['plugin'] ?? '') : '',
            'rocket_active' => true,
            'legacy_enabled' => !empty($legacy['enabled']),
        ])) {
            return false;
        }
        delete_option(self::LEGACY_RESTORE);
        return true;
    }

    private static function remember(array|WP_Error $result, string $success): bool
    {
        if (is_wp_error($result)) {
            $states = ['source_plugin' => 'idle', 'restore' => 'restoring'];
            return YSCacheMigrationState::write('result', [
                'state' => $states[$result->get_error_code()] ?? 'error',
                'message' => $result->get_error_message(),
                'warnings' => [],
            ]);
        }
        return YSCacheMigrationState::write('result', [
            'state' => $result['state'] ?? $success,
            'message' => $result['message'],
            'warnings' => $result['warnings'] ?? [],
        ]);
    }

    private static function recover(): array|WP_Error
    {
        if (self::$sourceTouched) {
            return new WP_Error('restore', __('Waiting for the next WordPress request to restore the previous plugin.', 'ys-cache'));
        }
        return self::withLock(static function () {
            if (!YSCacheMigrationState::install() || !self::adoptLegacy()) {
                return self::stateError();
            }
            if (!YSCacheMigrationState::read('restore')) {
                $last = self::lastResult();
                if (in_array($last['state'] ?? '', ['restored', 'success'], true)) {
                    return $last;
                }
                return new WP_Error('restore_failed', __('There is no import to roll back.', 'ys-cache'));
            }
            $result = self::reactivate();
            if (self::remember($result, 'restored') && !is_wp_error($result)) {
                self::clearRecovery();
            }
            return $result;
        });
    }

    private static function withLock(callable $action): array|WP_Error
    {
        global $wpdb;
        if (is_multisite()) {
            return new WP_Error('multisite', __('Run the importer on a standalone WordPress site.', 'ys-cache'));
        }
        $lock = 'ys_rocket_' . substr(hash('sha256', DB_NAME . '/' . $wpdb->options), 0, 48);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== '1') {
            return new WP_Error('lock', __('Could not lock the import. Please try again shortly.', 'ys-cache'));
        }
        try {
            return $action();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function cutover(bool $activeSourceOnly): array|WP_Error
    {
        if (self::pending()) {
            return new WP_Error('restore', __('An unfinished import was found. Restoring the previous plugin state.', 'ys-cache'));
        }
        $sourcePlugin = self::findSourcePlugin();
        if ($sourcePlugin === '' || ($activeSourceOnly && !is_plugin_active($sourcePlugin))) {
            return new WP_Error('source_plugin', __('No supported cache plugin is installed.', 'ys-cache'));
        }
        if (!is_plugin_active(self::$plugin)) {
            return new WP_Error('core', __('Could not load YS CACHE. Check the plugin version and installation.', 'ys-cache'));
        }

        $kind = self::sourceKind($sourcePlugin);
        $active = is_plugin_active($sourcePlugin);
        if ($active && !(defined('WP_CLI') && WP_CLI) && !current_user_can('deactivate_plugin', $sourcePlugin)) {
            return self::permissionError();
        }
        if ($active && !self::canDeactivate($kind)) {
            return new WP_Error('dropin', __('Could not verify which plugin owns advanced-cache.php. Check your site\'s active cache plugin.', 'ys-cache'));
        }

        $source = get_option($kind === 'flyingpress' ? self::SOURCES['FlyingPress'][1] : self::SOURCES['WP Rocket'][1]);
        if (!is_array($source) || !$source) {
            return new WP_Error('settings', __('No compatible cache settings were found to import.', 'ys-cache'));
        }
        $current = self::cacheSettings();
        if ($current === null) {
            // 照預設值合併的話，存著的排除規則與 CDN 就不見了。
            return self::unreadableError();
        }
        if ($kind === 'flyingpress') {
            // FlyingPress 還在運作，它的篩選器現在讀得到：flying_press_cache_include_cookies 由它自己的多幣別整合或網站程式填入；
            // flying_press_is_cacheable 一定有 FlyingPress 自己的整合，只看其他程式。
            $migration = YSCacheImportSettings::convertFlyingPress($source, $current, [
                'bunny' => self::bunnyCredentials(),
                'verify_bunny' => [self::class, 'verifyBunny'],
                'include_cookies' => has_filter('flying_press_cache_include_cookies') ? (array) apply_filters('flying_press_cache_include_cookies', []) : [],
                'cacheable_filter' => self::foreignCallback('flying_press_is_cacheable', 'FlyingPress\\'),
            ]);
            if ($migration['unsupported'] || $migration['oversized']) {
                return self::flyingPressRefusal($migration);
            }
        } else {
            $migration = YSCacheImportSettings::convert($source, $current);
        }
        if ($migration['unsupported'] || $migration['oversized']) {
            $names = self::ruleFields();
            $messages = [];
            if ($migration['unsupported']) {
                $messages[] = sprintf(
                    /* translators: %s is a list of WP Rocket field names. */
                    __('Some exclusion rules could not be converted (%s). Use literal values, URL paths, or the (.*) wildcard format and try again.', 'ys-cache'),
                    implode(wp_get_list_item_separator(), array_map(static fn (string $field): string => $names[$field][0] ?? $field, $migration['unsupported']))
                );
                // WP Rocket 的 User-Agent 規則接受 (.*)（它的範例是 (.*)Mobile(.*)Safari(.*)），YS CACHE 以一段連續文字比對：中間的
                // (.*) 無法等價轉換，縮成較短的文字會排除更多訪客，所以不轉換，只說明限制。
                if (in_array('cache_reject_ua', $migration['unsupported'], true)) {
                    $messages[] = __('YS CACHE User-Agent rules match one continuous piece of text, so (.*) can only appear at the start or end.', 'ys-cache');
                }
            }
            if ($migration['oversized']) {
                // 以兩邊介面上的欄位名稱說明，並分開 YS CACHE 原有與 WP Rocket 加入的大小：該縮短的可能是 YS CACHE 自己的清單。
                // 上限與大小都以 number_format_i18n() 顯示，同一句的數字格式一致。
                foreach ($migration['oversized'] as $field => $size) {
                    $messages[] = sprintf(
                        /* translators: 1: WP Rocket field name, 2: YS CACHE field name, 3: merged size in bytes, 4: bytes already in YS CACHE, 5: bytes added from WP Rocket, 6: the limit in bytes, 7: the limit in Chinese characters. */
                        __('WP Rocket “%1$s” and YS CACHE “%2$s” would come to %3$s bytes together (%4$s bytes already in YS CACHE, %5$s bytes from WP Rocket), over the %6$s-byte limit (about %7$s Chinese characters).', 'ys-cache'),
                        $names[$field][0] ?? $field,
                        $names[$field][1] ?? $field,
                        number_format_i18n($size['bytes']),
                        number_format_i18n($size['existing']),
                        number_format_i18n(max(0, $size['bytes'] - $size['existing'])),
                        number_format_i18n(12000),
                        number_format_i18n(4000)
                    );
                }
                $messages[] = __('Nothing was imported. Shorten the longer list, then try again.', 'ys-cache');
                // 兩邊的寫法不同：WP Rocket 的路徑用 (.*)，YS CACHE 的路徑用 *（YS CACHE 把 (.*) 當成文字，規則會比對不到）。
                // WP Rocket 的 Cookie 規則不接受萬用字元，User-Agent 規則接受 (.*)；YS CACHE 的 Cookie 規則比對名稱開頭，User-Agent
                // 規則比對一段文字，只能轉換開頭或結尾的 (.*)。
                if (isset($migration['oversized']['cache_reject_uri'])) {
                    $messages[] = __('In WP Rocket, (.*) combines path rules. YS CACHE path rules use * instead.', 'ys-cache');
                }
                if (isset($migration['oversized']['cache_reject_cookies']) || isset($migration['oversized']['cache_reject_ua'])) {
                    $messages[] = __('YS CACHE cookie rules match name prefixes and User-Agent rules match part of the text, so one shorter rule can replace several.', 'ys-cache');
                }
            }
            return new WP_Error($migration['unsupported'] ? 'unsupported' : 'oversized', self::sentences($messages));
        }

        // rocket_active 是舊的鍵名，意思是「移轉前來源外掛是啟用的」，FlyingPress 也用它（還原時看）。
        $record = [
            'plugin' => $sourcePlugin,
            'source' => $kind,
            'rocket_active' => $active,
            'core_active' => true,
            'migration_id' => wp_generate_uuid4(),
        ];
        if (!YSCacheMigrationState::write('restore', $record)) {
            return self::stateError();
        }
        if (!self::scheduleRecovery()) {
            YSCacheMigrationState::delete('restore');
            return new WP_Error('schedule', __('Could not schedule automatic rollback. Plugin states were kept unchanged.', 'ys-cache'));
        }

        if ($active) {
            self::$sourceTouched = true;
            // Preserve the on-disk flag so a fresh request can reactivate the source plugin.
            // FlyingPress 沒有這個篩選器：它停用時自己移除 advanced-cache.php、wp-config.php 的 WP_CACHE 與 .htaccess 規則。
            if ($kind === 'rocket') {
                add_filter('rocket_set_wp_cache_constant', '__return_false', PHP_INT_MAX);
            }
            try {
                deactivate_plugins($sourcePlugin, false, false);
            } catch (Throwable $error) {
                return new WP_Error('restore', __('Deactivation of the previous cache plugin was interrupted. Checking rollback status.', 'ys-cache'));
            } finally {
                if ($kind === 'rocket') {
                    remove_filter('rocket_set_wp_cache_constant', '__return_false', PHP_INT_MAX);
                }
            }
            if (is_plugin_active($sourcePlugin)) {
                return new WP_Error('restore', __('Could not verify that the previous cache plugin was deactivated. Checking rollback status.', 'ys-cache'));
            }
            clearstatcache(true, WP_CONTENT_DIR . '/advanced-cache.php');
        }

        try {
            if (YSCache::enable($migration['settings'], $record['migration_id'])) {
                $warnings = $migration['warnings'];
                // FlyingPress 剛從 wp-config.php 拿掉 WP_CACHE，這個請求的常數卻還是 true：照檔案內容加上 YS CACHE 自己的那一行，
                // 下一個請求就接上提前快取（不必等有人進後台時的檢查）。
                if ($kind === 'flyingpress' && class_exists(YSCacheWpConfig::class)) {
                    $wpConfig = YSCacheWpConfig::ensure(YSCache::settings(true), true);
                    if (!in_array($wpConfig, ['written', 'on', 'attach', 'present', 'skipped'], true) && YSCacheWpConfig::message($wpConfig) !== '') {
                        $warnings[] = YSCacheWpConfig::message($wpConfig);
                    }
                }
                return [
                    'message' => __('Settings imported. YS CACHE HTML caching is enabled.', 'ys-cache'),
                    'warnings' => $warnings,
                ];
            }
        } catch (Throwable $error) {
            // The recorded recovery runs in a new request.
        }
        // Name the page cache that keeps YS CACHE off, for example SiteGround dynamic caching on a SiteGround host.
        $blocking = YSCache::blockingCache();
        return new WP_Error('restore', $blocking !== ''
            /* translators: %s: why YS CACHE does not cache pages, for example that another page cache plugin is active. */
            ? sprintf(__('%s Restoring the previous plugin state.', 'ys-cache'), YSCache::blockingNotice($blocking))
            : __('Could not enable YS CACHE HTML caching. Restoring the previous plugin state.', 'ys-cache'));
    }

    /**
     * 排除清單在兩邊介面上的名稱（WP Rocket「進階規則」的欄位、YS CACHE「排除」分頁的欄位），訊息不顯示內部鍵名。
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private static function ruleFields(): array
    {
        $exclusions = __('Exclusions', 'ys-cache');
        return [
            'cache_reject_uri' => [__('Never Cache URL(s)', 'ys-cache'), $exclusions . ' → ' . __('Paths', 'ys-cache')],
            'cache_reject_cookies' => [__('Never Cache Cookies', 'ys-cache'), $exclusions . ' → Cookie'],
            'cache_reject_ua' => [__('Never Cache User Agent(s)', 'ys-cache'), $exclusions . ' → User-Agent'],
        ];
    }

    /** FlyingPress 的排除規則轉不了或太長：整個匯入停下，以 FlyingPress 介面上的欄位名稱說明。 */
    private static function flyingPressRefusal(array $migration): WP_Error
    {
        $exclusions = __('Exclusions', 'ys-cache');
        $names = [
            'cache_bypass_urls' => [__('Exclude Pages from Cache', 'ys-cache'), $exclusions . ' → ' . __('Paths', 'ys-cache')],
            'cache_bypass_cookies' => [__('Bypass Cache for Cookies', 'ys-cache'), $exclusions . ' → Cookie'],
            'flying_press_cache_include_cookies' => ['flying_press_cache_include_cookies', $exclusions . ' → Cookie'],
        ];
        $messages = [];
        if ($migration['unsupported']) {
            $messages[] = sprintf(
                /* translators: %s is a list of FlyingPress field names. */
                __('Some FlyingPress exclusion rules could not be converted (%s). Use plain text without query strings, anchors, wildcards or regular expressions, and do not exclude the whole site. Then try again.', 'ys-cache'),
                implode(wp_get_list_item_separator(), array_map(static fn (string $field): string => $names[$field][0] ?? $field, $migration['unsupported']))
            );
        }
        foreach ($migration['oversized'] as $field => $size) {
            $messages[] = sprintf(
                /* translators: 1: FlyingPress field name, 2: YS CACHE field name, 3: merged size in bytes, 4: bytes already in YS CACHE, 5: bytes added from FlyingPress, 6: the limit in bytes, 7: the limit in Chinese characters. */
                __('FlyingPress “%1$s” and YS CACHE “%2$s” would come to %3$s bytes together (%4$s bytes already in YS CACHE, %5$s bytes from FlyingPress), over the %6$s-byte limit (about %7$s Chinese characters).', 'ys-cache'),
                $names[$field][0] ?? $field,
                $names[$field][1] ?? $field,
                number_format_i18n($size['bytes']),
                number_format_i18n($size['existing']),
                number_format_i18n(max(0, $size['bytes'] - $size['existing'])),
                number_format_i18n(12000),
                number_format_i18n(4000)
            );
        }
        if ($migration['oversized']) {
            $messages[] = __('Nothing was imported. Shorten the longer list, then try again.', 'ys-cache');
        }
        return new WP_Error($migration['unsupported'] ? 'unsupported' : 'oversized', self::sentences($messages));
    }

    /** 把幾句話接成一段：句子之間的分隔可翻譯（英文是空白，中文的句號後面不加空白）。 */
    private static function sentences(array $sentences): string
    {
        $text = (string) array_shift($sentences);
        foreach ($sentences as $sentence) {
            /* translators: 1: a sentence, 2: the sentence that follows it. */
            $text = sprintf(_x('%1$s %2$s', 'join two sentences', 'ys-cache'), $text, $sentence);
        }
        return $text;
    }

    /** 一分鐘後復原。切換要好幾秒，這段時間別的請求可能排入了工作：改清單之前都先重新讀取，讀不到就不寫（見 YSCacheCatchUp::reloadSchedule()）。 */
    private static function scheduleRecovery(): bool
    {
        if (!YSCacheCatchUp::reloadSchedule() && !YSCacheCatchUp::reloadSchedule()) {
            return false;
        }
        return wp_next_scheduled(self::RECOVERY_EVENT) || wp_schedule_single_event(time() + 60, self::RECOVERY_EVENT);
    }

    private static function clearRecovery(): void
    {
        YSCacheMigrationState::delete('restore');
        // 讀不到就把排程留著：時間到了沒有要復原的東西，什麼都不會做。
        if (YSCacheCatchUp::reloadSchedule()) {
            wp_clear_scheduled_hook(self::RECOVERY_EVENT);
        }
    }

    private static function reactivate(): array|WP_Error
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $record = YSCacheMigrationState::read('restore');
        $sourcePlugin = $record['plugin'] ?? '';
        $headers = is_string($sourcePlugin) && $sourcePlugin !== '' ? (get_plugins()[$sourcePlugin] ?? []) : [];
        $kind = self::kind((string) ($headers['Name'] ?? ''));
        if ($kind === '') {
            return new WP_Error('restore_failed', __('Could not find the previous cache plugin. Check the Plugins screen and try again.', 'ys-cache'));
        }
        $settings = is_plugin_active(self::$plugin) ? self::cacheSettings() : [];
        if ($settings === null) {
            // 看不出移轉完成了沒有：照預設值（沒有開啟）判斷會把舊的快取外掛重新啟用，兩個同時運作。
            return self::unreadableError();
        }
        $id = $record['migration_id'] ?? null;
        $saved = $settings['rocket_migration_id'] ?? null;
        $legacySuccess = array_key_exists('legacy_enabled', $record) && !$record['legacy_enabled'];
        if (!is_plugin_active($sourcePlugin) && !empty($settings['enabled']) && (($id !== null && $id === $saved) || $legacySuccess)) {
            return ['state' => 'success', 'message' => __('YS CACHE HTML caching is enabled.', 'ys-cache')];
        }

        $restoreSource = !empty($record['rocket_active']) && !is_plugin_active($sourcePlugin);
        if ($restoreSource && !self::canDeactivate($kind)) {
            return new WP_Error('dropin', __('Could not verify which plugin owns advanced-cache.php. Check your site\'s active cache plugin.', 'ys-cache'));
        }
        try {
            if ($restoreSource && (is_wp_error(activate_plugin($sourcePlugin)) || !is_plugin_active($sourcePlugin))) {
                return new WP_Error('restore_failed', __('Could not verify that the previous cache plugin was restored. Check the Plugins screen.', 'ys-cache'));
            }
        } catch (Throwable $error) {
            return new WP_Error('restore_failed', __('Could not restore the previous plugin state. Check the Plugins screen.', 'ys-cache'));
        }

        return ['message' => __('The import did not finish. The previous plugin state has been restored.', 'ys-cache')];
    }

    /** advanced-cache.php 不存在、是空檔案，或確實是來源外掛的（WP Rocket 或 FlyingPress，依 $kind）。 */
    private static function canDeactivate(string $kind = 'rocket'): bool
    {
        $dropIn = WP_CONTENT_DIR . '/advanced-cache.php';
        if (is_link($dropIn)) {
            return false;
        }
        if (!file_exists($dropIn)) {
            return true;
        }
        if (!is_file($dropIn) || !is_readable($dropIn)) {
            return false;
        }

        $prefix = file_get_contents($dropIn, false, null, 0, 8192);
        if ($prefix === false) {
            return false;
        }
        if (trim($prefix) === '') {
            return true;
        }
        if ($kind === 'flyingpress') {
            // FlyingPress 的 drop-in（assets/advanced-cache.php）：開頭的註解，加上它送出的快取標頭。
            return preg_match('~\A<\?php\s*// FlyingPress\s~', $prefix) === 1 && strpos($prefix, 'x-flying-press-cache') !== false;
        }
        return strpos($prefix, 'WP_ROCKET_ADVANCED_CACHE') !== false &&
            strpos($prefix, 'WP_Rocket\Buffer\Cache') !== false;
    }
}
