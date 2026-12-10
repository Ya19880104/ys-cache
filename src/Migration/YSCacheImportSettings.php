<?php

namespace YangSheep\Cache\Migration;

use YangSheep\Cache\Database\YSCacheSettingsRepo;
use YangSheep\Cache\YSCacheProviders;

defined('ABSPATH') || exit;

final class YSCacheImportSettings
{
    /** 與 YS CACHE 的壽命上限一致：快取頁裡的訪客 nonce 至少有效 12 小時。 */
    private const MAX_LIFETIME_SECONDS = YSCacheSettingsRepo::MAX_TTL_SECONDS;

    public static function convert(array $source, array $current): array
    {
        $warnings = [];
        $unsupported = [];
        $oversized = [];
        $rules = [
            'cache_reject_uri' => 'exclude_paths',
            'cache_reject_cookies' => 'exclude_cookies',
            'cache_reject_ua' => 'exclude_agents',
        ];

        foreach ($rules as $field => $target) {
            $lines = self::lines($current[$target] ?? '');
            $existing = strlen(implode("\n", $lines));
            foreach (self::lines($source[$field] ?? []) as $line) {
                $converted = self::rule($line, $target);
                if ($converted === null) {
                    $unsupported[$field] = true;
                    continue;
                }
                $lines[] = $converted;
            }
            $current[$target] = implode("\n", array_unique($lines));
            // 合併後超過 12000 位元組時整個匯入停下（存檔時 YSCache::lines() 會丟掉尾端的排除規則）。與格式不支援分開回報，
            // 使用者才知道要縮短清單，而不是去找不存在的格式問題。分別記下 YS CACHE 原有的大小，訊息才說得出該縮短哪一邊。
            if (strlen($current[$target]) > 12000) {
                $oversized[$field] = ['bytes' => strlen($current[$target]), 'existing' => $existing];
            }
        }

        // WP Rocket 的「不預載的網址」（preload_excluded_uri）：與排除路徑相同的轉換，另外接受 * 開頭（例如 (.*)/feed/）。轉不了的規則
        // （含查詢字串、錨點或其他正規式語法）與放不進 12000 位元組的規則只略過並分別提醒：少一條只是多預載一個本來就會快取的
        // 公開頁面，不值得擋下整個匯入。兩種原因的處理方式不同（改寫規則，或先縮短清單），訊息要分開。
        $preload = self::lines($current['preload_exclude'] ?? '');
        $unconvertible = 0;
        $overflow = 0;
        foreach (self::lines($source['preload_excluded_uri'] ?? []) as $line) {
            $converted = self::rule($line, 'preload_exclude');
            if ($converted === null) {
                $unconvertible++;
                continue;
            }
            if (in_array($converted, $preload, true)) {
                continue;
            }
            if (strlen(implode("\n", [...$preload, $converted])) > 12000) {
                $overflow++;
                continue;
            }
            $preload[] = $converted;
        }
        $current['preload_exclude'] = implode("\n", $preload);
        if ($unconvertible > 0) {
            $warnings[] = sprintf(
                /* translators: %d is the number of preload exclusion rules that were not imported. */
                _n(
                    '%d preload exclusion could not be converted and was skipped. “Do not preload these pages” matches paths only, with * as the wildcard (query strings and other regular expressions are not supported). If you still need it, rewrite it that way and add it there.',
                    '%d preload exclusions could not be converted and were skipped. “Do not preload these pages” matches paths only, with * as the wildcard (query strings and other regular expressions are not supported). If you still need them, rewrite them that way and add them there.',
                    $unconvertible,
                    'ys-cache'
                ),
                $unconvertible
            );
        }
        if ($overflow > 0) {
            $warnings[] = sprintf(
                /* translators: %d is the number of preload exclusion rules that did not fit within the size limit. */
                _n(
                    '%d preload exclusion did not fit within the 12,000-byte limit of “Do not preload these pages” (about 4,000 Chinese characters) and was not imported. If you still need it, shorten that list first, for example by combining paths with *.',
                    '%d preload exclusions did not fit within the 12,000-byte limit of “Do not preload these pages” (about 4,000 Chinese characters) and were not imported. If you still need them, shorten that list first, for example by combining paths with *.',
                    $overflow,
                    'ys-cache'
                ),
                $overflow
            );
        }

        if (!isset($current['ttl_seconds']) && is_numeric($current['ttl'] ?? null)) {
            $current['ttl_seconds'] = self::lifetime((float) $current['ttl'] * 60);
        }
        unset($current['ttl']);
        $interval = $source['purge_cron_interval'] ?? 10;
        $unit = $source['purge_cron_unit'] ?? 'HOUR_IN_SECONDS';
        $units = ['SECOND_IN_SECONDS' => 1, 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400, 'WEEK_IN_SECONDS' => 604800];
        if (is_numeric($interval) && $interval > 0 && is_string($unit) && isset($units[$unit])) {
            $seconds = (float) $interval * $units[$unit];
            $current['ttl_seconds'] = self::lifetime($seconds);
            if ($seconds > self::MAX_LIFETIME_SECONDS) {
                $warnings[] = __('The imported cache lifetime exceeded 12 hours. YS CACHE applied its 12-hour limit so visitor nonces in cached pages stay valid.', 'ys-cache');
            }
        } else {
            $warnings[] = __('The previous cache had no expiry. The existing YS CACHE lifetime was kept.', 'ys-cache');
        }

        $providers = is_array($current['providers'] ?? null) ? $current['providers'] : [];
        $cdn = is_array($providers['cdn'] ?? null) ? $providers['cdn'] : [];
        if (!empty($source['do_cloudflare'])) {
            self::cloudflare($source, $cdn, $warnings);
        }
        if (!empty($source['cdn'])) {
            self::imageCname($source, $cdn, $warnings);
        }
        $providers['cdn'] = array_values($cdn);
        $current['providers'] = $providers;

        if (!empty($source['cache_query_strings']) || !empty($source['cache_logged_user'])) {
            $warnings[] = __('YS CACHE applies its public-page rules to requests with query parameters and signed-in visitors.', 'ys-cache');
        }

        return ['settings' => $current, 'warnings' => $warnings, 'unsupported' => array_keys($unsupported), 'oversized' => $oversized];
    }

    private static function lifetime(float $seconds): int
    {
        return (int) max(1, min(self::MAX_LIFETIME_SECONDS, $seconds));
    }

    private static function rule(string $line, string $target): ?string
    {
        if ($target === 'exclude_cookies') {
            return preg_match('/^[a-zA-Z0-9_-]+$/D', $line) ? $line : null;
        }

        if ($target === 'preload_exclude') {
            // WP Rocket 比對前先去掉網址的查詢字串，含 ? 或 # 的規則（包括帶查詢字串的完整網址）在它那裡比對不到任何頁面；
            // 只取路徑會變成範圍更大的規則（https://網站/?s=(.*) 變成首頁），所以不轉換、改為提醒。
            if (strpbrk($line, '?#') !== false) {
                return null;
            }
            // WP Rocket 比對前也以 user_trailingslashit() 處理規則：/shop/(.*) 是 /shop/(.*)/，不含 /shop/ 本身。照做之後轉成
            // /shop/*/（YS CACHE 的 /path/* 包括 /path）。
            if (preg_match('~\(\.\*\)|\(\.\+\)|\(\*\)|\.\*~', $line)) {
                $line = user_trailingslashit($line);
            }
        }
        $line = str_replace(['(.*)', '(.+)', '(*)', '.*'], '*', $line);
        if ($target === 'exclude_paths' || $target === 'preload_exclude') {
            if (preg_match('#^https?://#i', $line)) {
                $line = (string) wp_parse_url($line, PHP_URL_PATH);
            }
            $line = rawurldecode($line);
            $start = $target === 'preload_exclude' ? '(?:/(?!/)|\*)' : '/(?!/)';

            return preg_match('#^' . $start . '[^\x00-\x20\x7f\\\\?\#\[\]{}()|^$+<>]*$#uD', $line) ? $line : null;
        }

        $line = trim(str_replace('\\ ', ' ', $line), ' *');
        return preg_match('#^[a-zA-Z0-9 _./-]+$#D', $line) ? $line : null;
    }

    private static function lines($value): array
    {
        if (is_string($value)) {
            $value = preg_split('/\r\n?|\n/', $value);
        }
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map('trim', array_filter($value, 'is_string')), 'strlen'));
    }

    private static function cloudflare(array $source, array &$cdn, array &$warnings): void
    {
        $zone = strtolower(self::text($source['cloudflare_zone_id'] ?? ''));
        $email = sanitize_email(self::text($source['cloudflare_email'] ?? ''));
        $fromConfig = defined('WP_ROCKET_CF_API_KEY') && self::text(WP_ROCKET_CF_API_KEY) !== '';
        $token = $fromConfig ? '' : self::text($source['cloudflare_api_key'] ?? '');

        if (!preg_match('/^[0-9a-f]{32}$/D', $zone) || !$email || (!$fromConfig && $token === '')) {
            $warnings[] = __('The source Cloudflare zone or credentials were incomplete. Configure the integration in YS CACHE to enable purging.', 'ys-cache');
            return;
        }

        foreach ($cdn as $row) {
            if (($row['provider'] ?? '') === 'cloudflare' && ($row['zone_id'] ?? '') === $zone) {
                $warnings[] = __('This Cloudflare zone is already configured. The existing YS CACHE settings were kept.', 'ys-cache');
                return;
            }
        }
        if (count($cdn) >= YSCacheProviders::MAX_CDN_LAYERS) {
            $warnings[] = __('YS CACHE reached its CDN layer limit. The source Cloudflare zone was skipped.', 'ys-cache');
            return;
        }

        $cdn[] = [
            'provider' => 'cloudflare',
            'role' => 'site',
            'enabled' => true,
            'zone_id' => $zone,
            'token' => $token,
            'token_constant' => $fromConfig ? 'WP_ROCKET_CF_API_KEY' : '',
            'hostname' => '',
            'rewrite_images' => false,
            'auth_email' => $email,
        ];
    }

    private static function imageCname(array $source, array &$cdn, array &$warnings): void
    {
        foreach ($cdn as $row) {
            if (!empty($row['rewrite_images'])) {
                $warnings[] = __('An image CDN is already configured in YS CACHE. Its settings were kept.', 'ys-cache');
                return;
            }
        }
        if (count($cdn) >= YSCacheProviders::MAX_CDN_LAYERS) {
            $warnings[] = __('YS CACHE reached its CDN layer limit. The source image CNAME was skipped.', 'ys-cache');
            return;
        }

        if (!empty($source['cdn_reject_files']) || !empty($source['cdn_reject_pages'])) {
            $warnings[] = __('The source CDN had file or page exclusions. Review the rules before enabling the image CDN in YS CACHE.', 'ys-cache');
            return;
        }

        $hosts = (array) ($source['cdn_cnames'] ?? []);
        $zones = (array) ($source['cdn_zone'] ?? []);
        foreach ($hosts as $index => $raw) {
            if (!in_array($zones[$index] ?? 'all', ['images', 'all'], true)) {
                continue;
            }

            $hostname = strtolower(self::text($raw));
            $hostname = preg_replace('#^(https?:)?//#i', '', $hostname);
            $hostname = rtrim($hostname, '/');
            if (!preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $hostname) || strpos($hostname, '.') === false) {
                continue;
            }

            $cdn[] = ['provider' => 'cname', 'role' => 'images', 'enabled' => true, 'hostname' => $hostname, 'rewrite_images' => true];
            return;
        }

        $warnings[] = __('No compatible image CNAME was found in the source CDN settings.', 'ys-cache');
    }

    private static function text($value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
