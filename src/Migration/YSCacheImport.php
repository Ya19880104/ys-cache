<?php

namespace YangSheep\Cache\Migration;

use Throwable;
use WP_Error;
use YangSheep\Cache\YSCache;

defined('ABSPATH') || exit;

final class YSCacheImport
{
    private const COMPANION = 'ys-cache-rocket-import/ys-cache-rocket-import.php';
    private const RECOVERY_EVENT = 'ys_cache_rocket_import_recover';
    private const LEGACY_RESTORE = 'ys_cache_rocket_import_restore';
    private static bool $sourceTouched = false;
    private static string $plugin;

    public static function register(string $file): void
    {
        self::$plugin = plugin_basename($file);
        // The activated_plugin hook runs after WordPress has saved its active plugin list.
        add_action('activated_plugin', static function (string $plugin, bool $network): void {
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
            if (strcasecmp($headers['Name'] ?? '', 'WP Rocket') === 0) {
                if (is_plugin_active($file)) {
                    return $file;
                }
                $first = $first ?: $file;
            }
        }
        return $first;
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
            if (is_wp_error($result) && $result->get_error_code() === 'lock' && !wp_next_scheduled(self::RECOVERY_EVENT)) {
                wp_schedule_single_event(time() + 60, self::RECOVERY_EVENT);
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
        return current_user_can('manage_options') && current_user_can('activate_plugins');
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

        $active = is_plugin_active($sourcePlugin);
        if ($active && !current_user_can('deactivate_plugin', $sourcePlugin)) {
            return self::permissionError();
        }
        if ($active && !self::canDeactivate()) {
            return new WP_Error('dropin', __('Could not verify which plugin owns advanced-cache.php. Check your site\'s active cache plugin.', 'ys-cache'));
        }

        $source = get_option('wp_rocket_settings');
        if (!is_array($source) || !$source) {
            return new WP_Error('settings', __('No compatible cache settings were found to import.', 'ys-cache'));
        }
        $migration = YSCacheImportSettings::convert($source, YSCache::settings(true));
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

        $record = [
            'plugin' => $sourcePlugin,
            'rocket_active' => $active,
            'core_active' => true,
            'migration_id' => wp_generate_uuid4(),
        ];
        if (!YSCacheMigrationState::write('restore', $record)) {
            return self::stateError();
        }
        if (!wp_next_scheduled(self::RECOVERY_EVENT) && !wp_schedule_single_event(time() + 60, self::RECOVERY_EVENT)) {
            YSCacheMigrationState::delete('restore');
            return new WP_Error('schedule', __('Could not schedule automatic rollback. Plugin states were kept unchanged.', 'ys-cache'));
        }

        if ($active) {
            self::$sourceTouched = true;
            // Preserve the on-disk flag so a fresh request can reactivate the source plugin.
            add_filter('rocket_set_wp_cache_constant', '__return_false', PHP_INT_MAX);
            try {
                deactivate_plugins($sourcePlugin, false, false);
            } catch (Throwable $error) {
                return new WP_Error('restore', __('Deactivation of the previous cache plugin was interrupted. Checking rollback status.', 'ys-cache'));
            } finally {
                remove_filter('rocket_set_wp_cache_constant', '__return_false', PHP_INT_MAX);
            }
            if (is_plugin_active($sourcePlugin)) {
                return new WP_Error('restore', __('Could not verify that the previous cache plugin was deactivated. Checking rollback status.', 'ys-cache'));
            }
            clearstatcache(true, WP_CONTENT_DIR . '/advanced-cache.php');
        }

        try {
            if (YSCache::enable($migration['settings'], $record['migration_id'])) {
                return [
                    'message' => __('Settings imported. YS CACHE HTML caching is enabled.', 'ys-cache'),
                    'warnings' => $migration['warnings'],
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

    private static function clearRecovery(): void
    {
        YSCacheMigrationState::delete('restore');
        wp_clear_scheduled_hook(self::RECOVERY_EVENT);
    }

    private static function reactivate(): array|WP_Error
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $record = YSCacheMigrationState::read('restore');
        $sourcePlugin = $record['plugin'] ?? '';
        $headers = is_string($sourcePlugin) && $sourcePlugin !== '' ? (get_plugins()[$sourcePlugin] ?? []) : [];
        if (strcasecmp($headers['Name'] ?? '', 'WP Rocket') !== 0) {
            return new WP_Error('restore_failed', __('Could not find the previous cache plugin. Check the Plugins screen and try again.', 'ys-cache'));
        }
        $settings = is_plugin_active(self::$plugin) ? YSCache::settings(true) : [];
        $id = $record['migration_id'] ?? null;
        $saved = $settings['rocket_migration_id'] ?? null;
        $legacySuccess = array_key_exists('legacy_enabled', $record) && !$record['legacy_enabled'];
        if (!is_plugin_active($sourcePlugin) && !empty($settings['enabled']) && (($id !== null && $id === $saved) || $legacySuccess)) {
            return ['state' => 'success', 'message' => __('YS CACHE HTML caching is enabled.', 'ys-cache')];
        }

        $restoreSource = !empty($record['rocket_active']) && !is_plugin_active($sourcePlugin);
        if ($restoreSource && !self::canDeactivate()) {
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

    private static function canDeactivate(): bool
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
        return $prefix !== false && (trim($prefix) === '' || (
            strpos($prefix, 'WP_ROCKET_ADVANCED_CACHE') !== false &&
            strpos($prefix, 'WP_Rocket\Buffer\Cache') !== false
        ));
    }
}
