<?php

namespace YangSheep\Cache\Migration;

use YangSheep\Cache\Database\YSCacheSettingsRepo;
use YangSheep\Cache\YSCache;
use YangSheep\Cache\YSCachePreloadRules;
use YangSheep\Cache\YSCacheProviders;

defined('ABSPATH') || exit;

final class YSCacheImportSettings
{
    /** 與 YS CACHE 的壽命上限一致：快取頁裡的訪客 nonce 至少有效 12 小時。 */
    private const MAX_LIFETIME_SECONDS = YSCacheSettingsRepo::MAX_TTL_SECONDS;
    /** 「永遠清除」的網址上限（與 YSCache::MAX_ALWAYS_PURGE 一致）。 */
    private const MAX_ALWAYS_PURGE = 50;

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

        // WP Rocket 的「不預載的網址」（preload_excluded_uri）：與設定頁存檔相同的轉換（YSCachePreloadRules），另外接受 * 開頭
        // （例如 (.*)/feed/）。轉不了的規則（含查詢字串、錨點或其他正規式語法）與放不進 12000 位元組的規則只略過並分別提醒：
        // 少一條只是多預載一個本來就會快取的公開頁面，不值得擋下整個匯入。兩種原因的處理方式不同（改寫規則，或先縮短清單），
        // 訊息要分開。匯入後 WP Rocket 已停用，轉不了的規則列出來（最多五條），使用者才知道要改寫哪幾條。
        $preload = self::lines($current['preload_exclude'] ?? '');
        $unconvertible = [];
        $overflow = 0;
        foreach (self::lines($source['preload_excluded_uri'] ?? []) as $line) {
            $converted = self::rule($line, 'preload_exclude');
            if ($converted === null) {
                $unconvertible[$line] = true;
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
        if ($unconvertible !== []) {
            $skipped = array_map('strval', array_keys($unconvertible));
            $warnings[] = sprintf(
                /* translators: 1: number of preload exclusion rules that were not imported, 2: list of those rules (at most five). */
                _n(
                    '%1$d preload exclusion could not be converted and was skipped: %2$s. “Do not preload these pages” matches paths only, with * as the wildcard (query strings and other regular expressions are not supported). If you still need it, rewrite it that way and add it there.',
                    '%1$d preload exclusions could not be converted and were skipped: %2$s. “Do not preload these pages” matches paths only, with * as the wildcard (query strings and other regular expressions are not supported). If you still need them, rewrite them that way and add them there.',
                    count($skipped),
                    'ys-cache'
                ),
                count($skipped),
                implode(wp_get_list_item_separator(), array_slice($skipped, 0, 5)) . (count($skipped) > 5 ? '…' : '')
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

        // WP Rocket 的「永遠清除的網址」（cache_purge_pages）：只收不含 (.*) 或萬用字元的精確本站路徑，最多 50 行。
        // 含萬用字元、外站、查詢字串或超出上限的只略過並提醒，不阻擋整個匯入。
        // 中文路徑與百分比編碼是同一頁：與設定本身（YSCache::alwaysPurgeList()）相同，以標準寫法去重，不重複佔用 50 行的名額。
        // 匯入的路徑也要通過設定本身的檢查（例如編碼後不超過 2048 位元組），否則儲存時會被默默丟掉。
        $alwaysPurge = self::lines($current['always_purge'] ?? '');
        $alwaysKeys = [];
        foreach ($alwaysPurge as $existing) {
            $alwaysKeys[YSCache::encodedPath($existing)] = true;
        }
        $skippedAlways = [];
        $alwaysOverflow = 0;
        foreach (self::lines($source['cache_purge_pages'] ?? []) as $line) {
            $path = self::alwaysPurgePath($line);
            if ($path === null || YSCache::alwaysPurgeList($path)['paths'] === []) {
                $skippedAlways[$line] = true;
                continue;
            }
            $key = YSCache::encodedPath($path);
            if (isset($alwaysKeys[$key])) {
                continue;
            }
            if (count($alwaysPurge) >= self::MAX_ALWAYS_PURGE || strlen(implode("\n", [...$alwaysPurge, $path])) > 12000) {
                $alwaysOverflow++;
                continue;
            }
            $alwaysPurge[] = $path;
            $alwaysKeys[$key] = true;
        }
        $current['always_purge'] = implode("\n", $alwaysPurge);
        if ($skippedAlways !== []) {
            $skipped = array_map('strval', array_keys($skippedAlways));
            $warnings[] = sprintf(
                /* translators: 1: number of always-purge entries that were skipped, 2: list of those entries (at most five). */
                _n(
                    '%1$d always-purge URL was skipped because “Always purge these pages” accepts exact site paths without wildcards or query strings: %2$s.',
                    '%1$d always-purge URLs were skipped because “Always purge these pages” accepts exact site paths without wildcards or query strings: %2$s.',
                    count($skipped),
                    'ys-cache'
                ),
                count($skipped),
                implode(wp_get_list_item_separator(), array_slice($skipped, 0, 5)) . (count($skipped) > 5 ? '…' : '')
            );
        }
        if ($alwaysOverflow > 0) {
            $warnings[] = sprintf(
                /* translators: %d is the number of always-purge URLs that did not fit within 50 lines or 12,000 bytes. */
                _n(
                    '%d always-purge URL did not fit in “Always purge these pages” (at most 50 lines and 12,000 bytes, about 4,000 Chinese characters) and was not imported.',
                    '%d always-purge URLs did not fit in “Always purge these pages” (at most 50 lines and 12,000 bytes, about 4,000 Chinese characters) and were not imported.',
                    $alwaysOverflow,
                    'ys-cache'
                ),
                $alwaysOverflow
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
            // 與設定頁存檔相同的轉換（YSCachePreloadRules）：/shop/(.*) 依 WP Rocket 的比對方式轉成 /shop/*/，/blog/? 轉成 /blog，
            // 沒有路徑的完整網址是首頁。含查詢字串的規則在 WP Rocket 比對不到任何頁面（它比對前先去掉網址的查詢字串），只取路徑
            // 反而範圍更大（https://網站/?s=(.*) 變成首頁）；其他正規式語法 YS CACHE 比對不到頁面。這兩種不轉換、改為提醒。
            // 含錨點（#）的規則在 WP Rocket 也比對不到（網址不帶錨點），不去掉錨點匯入。
            if (str_contains($line, '#')) {
                return null;
            }
            [$kind, $line] = YSCachePreloadRules::convert($line);
            if ($kind !== 'rule') {
                return null;
            }
        }
        $line = str_replace(['(.*)', '(.+)', '(*)', '.*'], '*', $line);
        if ($target === 'exclude_paths' || $target === 'preload_exclude') {
            if (preg_match('#^https?://#i', $line)) {
                $line = (string) wp_parse_url($line, PHP_URL_PATH);
            }
            $line = rawurldecode($line);
            $start = $target === 'preload_exclude' ? '(?:/(?!/)|\*)' : '/(?!/)';
            if (!preg_match('#^' . $start . '[^\x00-\x20\x7f\\\\?\#\[\]{}()|^$+<>]*$#uD', $line)) {
                return null;
            }
            // 解碼後才出現的 .*（例如 .%2A）照設定頁存檔的方式再轉換：之後在設定頁存檔（每次都再轉換一次），規則不會再變。
            if ($target === 'preload_exclude') {
                [$kind, $line] = YSCachePreloadRules::convert($line);
                return $kind === 'rule' ? $line : null;
            }

            return $line;
        }

        $line = trim(str_replace('\\ ', ' ', $line), ' *');
        return preg_match('#^[a-zA-Z0-9 _./-]+$#D', $line) ? $line : null;
    }

    /**
     * 轉換 WP Rocket 的 cache_purge_pages 單行項目：排除 (.*) 與任何萬用字元、查詢字串、錨點與外站網址，保留精確本站路徑。
     */
    private static function alwaysPurgePath(string $line): ?string
    {
        if (strlen($line) > 2300 || preg_match('/[\x00-\x20\x7f\\\\]/', $line) ||
            str_contains($line, '(.*)') || str_contains($line, '(.+)') || str_contains($line, '(*)') ||
            str_contains($line, '.*') || str_contains($line, '*') ||
            str_contains($line, '?') || str_contains($line, '#')) {
            return null;
        }
        $home = function_exists('get_option') ? get_option('home') : '';
        $site = is_string($home) && $home !== '' ? wp_parse_url(rtrim($home, '/') . '/', -1) : null;
        $siteHost = is_array($site) && isset($site['host']) ? strtolower((string) $site['host']) : '';
        $sitePath = is_array($site) ? rtrim(rawurldecode((string) ($site['path'] ?? '/')), '/') : '';
        $path = $line;
        if (preg_match('#^https?://#i', $line)) {
            $parts = wp_parse_url($line, -1);
            if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
                return null;
            }
            if ($siteHost !== '' && strtolower((string) $parts['host']) !== $siteHost) {
                return null;
            }
            $path = (string) ($parts['path'] ?? '/');
            if ($path === '') {
                $path = '/';
            }
        } elseif (str_starts_with($line, '//') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $line)) {
            return null;
        }
        $decoded = rawurldecode($path);
        if (strlen($path) > 2048 || !str_starts_with($path, '/') || str_contains($path, '//') ||
            preg_match('~%(?:2f|5c|25)|%(?![0-9a-f]{2})~i', $path) ||
            preg_match('~[\x00-\x20\x7f?#\\\\]|(?:^|/)\.{1,2}(?:/|$)~', $decoded) ||
            preg_match('/[\[\]{}()|^$+<>]/', $decoded)) {
            return null;
        }
        if ($sitePath !== '' && $decoded !== $sitePath && !str_starts_with($decoded, $sitePath . '/')) {
            return null;
        }
        return $path;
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
