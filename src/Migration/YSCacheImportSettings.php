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

    /**
     * WP Rocket 的設定轉成 YS CACHE 的設定。
     *
     * 「進階規則」的排除清單每一條都轉得過來：* 萬用字元表示得了的寫成 YS CACHE 的一般寫法，其他（例如 /(news|event)/(.*)）以 regex: 開頭原樣
     * 接手，比對方式與 WP Rocket 相同（exclusion()）。只略過兩種，並列在提醒裡：比對不到任何頁面的（寫錯的正規式、錨點、別的網站），以及會
     * 排除整個網站或每位訪客的。清單合起來太長時（YSCache::EXCLUSION_BYTES）列在 oversized，整個匯入停下。
     */
    public static function convert(array $source, array $current): array
    {
        $warnings = [];
        $skipped = [];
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
                [$converted, $reason] = self::exclusion($line, $target);
                if ($converted === '') {
                    $skipped[$reason][] = $line;
                    continue;
                }
                $lines[] = $converted;
            }
            $current[$target] = implode("\n", array_unique($lines));
            // 合併後超過上限時整個匯入停下（存檔時 YSCache::lines() 會丟掉尾端的排除規則）。分別記下 YS CACHE 原有的大小，訊息才說得出
            // 該縮短哪一邊。
            if (strlen($current[$target]) > YSCache::EXCLUSION_BYTES) {
                $oversized[$field] = ['bytes' => strlen($current[$target]), 'existing' => $existing];
            }
        }
        array_push($warnings, ...self::skippedWarnings($skipped));

        // WP Rocket 的「不預載的網址」（preload_excluded_uri）：與設定頁存檔相同的轉換（YSCachePreloadRules），另外接受 * 開頭
        // （例如 (.*)/feed/）；其他正規式以 regex: 開頭接手。比對不到頁面的規則（含查詢字串、錨點，或寫錯的正規式）與放不下的規則只略過
        // 並分別提醒：少一條只是多預載一個本來就會快取的公開頁面，不值得擋下整個匯入。兩種原因的處理方式不同（改寫規則，或先縮短清單），
        // 訊息要分開。匯入後 WP Rocket 已停用，略過的規則列出來（最多五條），使用者才知道要改寫哪幾條。
        $preload = self::lines($current['preload_exclude'] ?? '');
        $unconvertible = [];
        $slow = [];
        $overflow = 0;
        foreach (self::lines($source['preload_excluded_uri'] ?? []) as $line) {
            [$converted, $reason] = self::exclusion($line, 'preload_exclude');
            if ($converted === '') {
                if ($reason === 'slow') {
                    $slow[] = $line;
                } else {
                    $unconvertible[$line] = true;
                }
                continue;
            }
            if (in_array($converted, $preload, true)) {
                continue;
            }
            if (strlen(implode("\n", [...$preload, $converted])) > YSCache::EXCLUSION_BYTES) {
                $overflow++;
                continue;
            }
            $preload[] = $converted;
        }
        $current['preload_exclude'] = implode("\n", $preload);
        array_push($warnings, ...self::skippedWarnings(['slow' => $slow]));
        if ($unconvertible !== []) {
            $ignored = array_map('strval', array_keys($unconvertible));
            $warnings[] = sprintf(
                /* translators: 1: number of preload exclusion rules that were not imported, 2: list of those rules (at most five). */
                _n(
                    '%1$d preload exclusion was skipped because it matches no page or the whole site: %2$s. “Do not preload these pages” compares paths, without query strings or anchors. If you still need it, add a path rule there.',
                    '%1$d preload exclusions were skipped because they match no page or the whole site: %2$s. “Do not preload these pages” compares paths, without query strings or anchors. If you still need them, add path rules there.',
                    count($ignored),
                    'ys-cache'
                ),
                count($ignored),
                self::listed($ignored)
            );
        }
        if ($overflow > 0) {
            $warnings[] = sprintf(
                /* translators: %d is the number of preload exclusion rules that did not fit within the size limit. */
                _n(
                    '%d preload exclusion did not fit within the 48,000-byte limit of “Do not preload these pages” (about 16,000 Chinese characters) and was not imported. If you still need it, shorten that list first, for example by combining paths with *.',
                    '%d preload exclusions did not fit within the 48,000-byte limit of “Do not preload these pages” (about 16,000 Chinese characters) and were not imported. If you still need them, shorten that list first, for example by combining paths with *.',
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
            $ignored = array_map('strval', array_keys($skippedAlways));
            $warnings[] = sprintf(
                /* translators: 1: number of always-purge entries that were skipped, 2: list of those entries (at most five). */
                _n(
                    '%1$d always-purge URL was skipped because “Always purge these pages” accepts exact site paths without wildcards or query strings: %2$s.',
                    '%1$d always-purge URLs were skipped because “Always purge these pages” accepts exact site paths without wildcards or query strings: %2$s.',
                    count($ignored),
                    'ys-cache'
                ),
                count($ignored),
                self::listed($ignored)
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

        return ['settings' => $current, 'warnings' => $warnings, 'oversized' => $oversized];
    }

    /**
     * FlyingPress 的設定（FLYING_PRESS_CONFIG）轉成 YS CACHE 的設定，回傳格式同 convert()。
     *
     * - 「Exclude Pages from Cache」（cache_bypass_urls）：FlyingPress 以「網址含有這段文字」比對，不分大小寫。轉成 *文字*；網域開頭的
     *   寫法只取路徑，轉成「路徑*」；帶查詢字串的，那個參數不另外快取（見 flyingPressPath()）。
     * - 「Bypass Cache for Cookies」（cache_bypass_cookies）：FlyingPress 以正規式比對 cookie 名稱的任何位置，不分大小寫。^名稱（小寫，可帶
     *   結尾的 .* 或 $）與 YS CACHE 的一般寫法（比對名稱開頭）相同或排除得更多，直接轉；其他以 regex: 開頭原樣接手，比對方式與
     *   FlyingPress 相同。
     * - 排除規則只略過兩種，並列在提醒裡：比對不到任何頁面的（錨點、別的網站、寫錯的正規式），以及會排除整個網站或每位訪客的。
     * - FlyingPress 篩選器上的規則：flying_press_cache_include_cookies 的 cookie（FlyingPress 依它的值分開快取，由它自己的多幣別整合
     *   WCML、Aelia、Curcy、YITH 或網站程式填入）轉成排除 cookie，帶著這些 cookie 的訪客不用快取，不會拿到別的版本。
     *   flying_press_is_cacheable 上 FlyingPress 以外的程式無法轉換，提醒。flying_press_cache_excluded_roles 不必轉：YS CACHE
     *   從不為登入的使用者送出快取。
     * - 另外快取的查詢參數（cache_include_queries）→ cache_query_params；YS CACHE 只收小寫英數字、- 與 _，其他略過並提醒。網址排除規則
     *   裡的參數（例如 ?color=）拿掉並提醒：FlyingPress 不快取帶這個參數的頁面；沒有列在這裡的參數，YS CACHE 本來就不快取。
     * - 預先載入連結（cache_link_prefetch）→ prefetch。
     * - CDN：自訂網域（cdn_type custom）依 cdn_file_types 建一層改寫網址的 CDN。網站上有 Cache Purger for BunnyCDN 的金鑰與拉取區、
     *   而且 Bunny API 確認那個拉取區有這個網域（$verifyBunny）時建 Bunny 層，內容變更時可以清除。否則建 CNAME 層但不改寫網址並提醒：
     *   授權失效的 FlyingPress（例如 5.6.7）不再改寫網址，這個 CDN 可能已經停用好幾週，確認它送得出網站的檔案再勾選改寫。CNAME 層沒有
     *   開關（存檔時 enabled 一律是 false），改不改寫只看 rewrite_urls、rewrite_images。FlyingCDN 不能轉。
     * - Cloudflare（cf_zone_id、cf_api_key、cf_email）→ Cloudflare 層。
     * - 登入者快取、物件快取：YS CACHE 沒有，提醒。手機另存一份（cache_mobile）不必轉：YS CACHE 一律分開手機與電腦的快取。
     * - 「Cache refresh」（5.x 的 cache_refresh、cache_refresh_interval；4.x 的 cache_lifespan）是每隔一段時間清除全部頁面再預載。
     *   間隔比 YS CACHE 現有的效期短時，改用這個間隔當效期，頁面不會比以前舊；沒開或比較長，保留 YS CACHE 的效期。
     *
     * $site 是移轉當下從網站讀到的：
     * - bunny：Cache Purger for BunnyCDN 的金鑰與拉取區 ID（api_key、pull_zone）；verify_bunny：fn(string $key, string $zone, string $host): bool
     * - include_cookies：flying_press_cache_include_cookies 篩選器回傳的 cookie 名稱
     * - cacheable_filter：flying_press_is_cacheable 上有沒有 FlyingPress 以外的程式（FlyingPress 自己的 WooCommerce、Pretty Links 整合一定在）
     * - siteurl：WordPress 的 siteurl（沒給時讀選項），FlyingPress 以它組出比對用的網址
     */
    public static function convertFlyingPress(array $source, array $current, array $site = []): array
    {
        $warnings = [];
        $skipped = [];
        $oversized = [];
        $siteurl = $site['siteurl'] ?? get_option('siteurl');
        $siteurl = is_string($siteurl) ? $siteurl : '';

        $paths = self::lines($current['exclude_paths'] ?? '');
        $existing = strlen(implode("\n", $paths));
        $queries = [];
        foreach (self::lines($source['cache_bypass_urls'] ?? []) as $keyword) {
            [$rules, $reason, $query] = self::flyingPressPath($keyword, $siteurl);
            array_push($paths, ...$rules);
            if ($reason !== '') {
                $skipped[$reason][] = $keyword;
            } elseif ($query !== '') {
                $queries[] = $query;
            }
        }
        $current['exclude_paths'] = implode("\n", array_unique($paths));
        if (strlen($current['exclude_paths']) > YSCache::EXCLUSION_BYTES) {
            $oversized['cache_bypass_urls'] = ['bytes' => strlen($current['exclude_paths']), 'existing' => $existing];
        }

        $cookies = self::lines($current['exclude_cookies'] ?? '');
        $existing = strlen(implode("\n", $cookies));
        foreach (self::lines($source['cache_bypass_cookies'] ?? []) as $pattern) {
            // ^名稱$（整個名稱）換成比對開頭只會排除得更多。YS CACHE 的一般寫法分大小寫，含大寫字母的也用正規式。
            if (preg_match('/^\^([a-z0-9_-]+)(?:\.\*|\(\.\*\))?\$?$/D', $pattern, $name)) {
                $cookies[] = $name[1];
                continue;
            }
            [$rule, $reason] = self::checked('regex:' . $pattern, false);
            if ($rule === '') {
                $skipped[$reason][] = $pattern;
            } else {
                $cookies[] = $rule;
            }
        }
        // FlyingPress 依這些 cookie 的值分開快取（flying_press_cache_include_cookies）：帶著這些 cookie 的訪客改成不用快取。
        $variants = [];
        foreach ((array) ($site['include_cookies'] ?? []) as $name) {
            if (is_string($name) && $name !== '' && strlen($name) <= 256) {
                $cookies[] = preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $name) ? $name : 'regex:^' . preg_quote($name) . '$';
                $variants[] = $name;
            }
        }
        $current['exclude_cookies'] = implode("\n", array_unique($cookies));
        if (strlen($current['exclude_cookies']) > YSCache::EXCLUSION_BYTES) {
            $oversized['cache_bypass_cookies'] = ['bytes' => strlen($current['exclude_cookies']), 'existing' => $existing];
        }
        array_push($warnings, ...self::skippedWarnings($skipped));
        if ($variants !== []) {
            $warnings[] = sprintf(
                /* translators: %s: list of cookie names. */
                __('FlyingPress cached a separate copy for each value of these cookies: %s. YS CACHE does not use the cache for visitors who have them, and visitors without them all get the same cached page.', 'ys-cache'),
                implode(wp_get_list_item_separator(), array_unique($variants))
            );
        }
        if (!empty($site['cacheable_filter'])) {
            $warnings[] = __('Code on this site decided through the flying_press_is_cacheable filter which pages FlyingPress cached. YS CACHE does not read that filter. Add the pages it kept out of the cache to the exclusions.', 'ys-cache');
        }

        $params = self::lines($current['cache_query_params'] ?? '');
        $skippedParams = [];
        foreach (self::lines($source['cache_include_queries'] ?? []) as $param) {
            if (preg_match('/^[a-z0-9_-]{1,64}$/D', $param)) {
                $params[] = $param;
            } else {
                $skippedParams[] = $param;
            }
        }
        // 網址排除規則裡的查詢字串：FlyingPress 不快取含有這段文字的網址，所以會讓網址含有它的參數不另外快取。
        $excludedParams = array_values(array_unique(array_filter($params, static fn (string $param): bool => self::queryExcluded($queries, $param))));
        $params = array_diff($params, $excludedParams);
        $current['cache_query_params'] = implode("\n", array_unique($params));
        if (!empty($current['cache_search']) && self::queryExcluded($queries, 's')) {
            $current['cache_search'] = false;
        }
        if ($excludedParams !== []) {
            $warnings[] = sprintf(
                /* translators: %s: list of query parameter names. */
                __('Pages with these parameters in the address are not cached, because FlyingPress excluded them: %s.', 'ys-cache'),
                self::listed($excludedParams)
            );
        }
        if ($skippedParams !== []) {
            $warnings[] = sprintf(
                /* translators: %s: list of query parameter names. */
                __('Some FlyingPress query parameters were not imported: %s. YS CACHE caches separate copies only for parameter names made of lowercase letters, digits, - and _.', 'ys-cache'),
                self::listed($skippedParams)
            );
        }

        if (array_key_exists('cache_link_prefetch', $source)) {
            $current['prefetch'] = !empty($source['cache_link_prefetch']);
        }
        if (!isset($current['ttl_seconds']) && is_numeric($current['ttl'] ?? null)) {
            $current['ttl_seconds'] = self::lifetime((float) $current['ttl'] * 60);
        }
        unset($current['ttl']);
        // 先把舊的 ttl（分鐘）換成 ttl_seconds，才和 FlyingPress 的間隔比較。
        $refresh = self::flyingPressRefresh($source);
        if ($refresh > 0 && $refresh < (int) ($current['ttl_seconds'] ?? self::MAX_LIFETIME_SECONDS + 1)) {
            $current['ttl_seconds'] = self::lifetime($refresh);
        }

        $providers = is_array($current['providers'] ?? null) ? $current['providers'] : [];
        $cdn = is_array($providers['cdn'] ?? null) ? $providers['cdn'] : [];
        $type = self::text($source['cdn_type'] ?? 'custom');
        if (!empty($source['cdn']) && $type === 'flying_cdn') {
            $warnings[] = __('FlyingCDN cannot be imported. Files are served from the site until you set up a CDN in YS CACHE.', 'ys-cache');
        } elseif (!empty($source['cdn']) && $type === 'custom') {
            $verifyBunny = $site['verify_bunny'] ?? null;
            self::flyingPressCdn($source, (array) ($site['bunny'] ?? []), is_callable($verifyBunny) ? $verifyBunny : null, $cdn, $warnings);
        }
        self::flyingPressCloudflare($source, $cdn, $warnings);
        $providers['cdn'] = array_values($cdn);
        $current['providers'] = $providers;

        if (!empty($source['cache_logged_in'])) {
            $warnings[] = __('FlyingPress cached pages for signed-in users. YS CACHE never caches pages for signed-in users.', 'ys-cache');
        }
        if (!empty($source['object_cache'])) {
            $warnings[] = __('The FlyingPress object cache stopped with FlyingPress. YS CACHE does not include an object cache.', 'ys-cache');
        }
        return ['settings' => $current, 'warnings' => $warnings, 'oversized' => $oversized];
    }

    /**
     * FlyingPress 的一條「Exclude Pages from Cache」轉成 YS CACHE 的規則。
     *
     * FlyingPress 以 stripos() 在 site_url($_SERVER['REQUEST_URI']) 裡找這段文字：比對的是「siteurl/」加上請求路徑、含查詢字串、
     * 仍是百分比編碼的完整網址。YS CACHE 比對解碼後的路徑，所以先解碼，再看這段文字落在哪裡：
     * - 整段都在每個網址都有的開頭（siteurl/，例如網域的一部分、/、WordPress 子資料夾）裡：FlyingPress 不快取整個網站（everything）。
     * - 以 siteurl/ 開頭（可省略 https: 或 https://）：只取後面的路徑，比對路徑開頭。
     * - 前半段是開頭的結尾（例如 test/shop、wp/about）：可能跨過開頭與路徑，也可能整段在路徑裡，兩種都轉（/shop* 與 *test/shop*）。
     * - 別的網站、錨點，以及網址裡不會有的字元（空白、反斜線、< 與 >）：比對不到任何頁面（nothing）。
     * - 查詢字串（含有 ?，或沒有斜線而含有 & 或 =）：路徑不排除，回傳查詢字串的部分，由呼叫端決定哪些參數不另外快取。
     * - 其他：路徑含有這段文字，轉成 *文字*。FlyingPress 把 * 與 (.*) 當成文字，比對不到網址；寫的人要的是萬用字元，照這個意思轉。
     *
     * @return array{0:string[],1:string,2:string} [ 規則, 略過的原因, 查詢字串 ]
     */
    private static function flyingPressPath(string $keyword, string $siteurl): array
    {
        $keyword = (string) preg_replace('/\*{2,}/', '*', str_replace(['(.*)', '(.+)', '(*)', '.*'], '*', rawurldecode($keyword)));
        if ($keyword === '' || strlen($keyword) > 2048 || preg_match('/[\x00-\x20\x7f\\\\#<>]/', $keyword)) {
            return [[], 'nothing', ''];
        }
        if (preg_match('~\?|\A[^/]*[&=]~', $keyword)) {
            // 從第一個參數開始，值不看：/shop/?color=red 是 ?color=，color=red 是 color=。
            preg_match(str_contains($keyword, '?') ? '~\?[^=&]*=?~' : '~&[^=&]*=?|[^&=]*=~', $keyword, $query);
            return [[], '', strtolower($query[0] ?? '')];
        }
        $parts = wp_parse_url($siteurl);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $base = $host . (isset($parts['port']) ? ':' . (int) $parts['port'] : '') . rtrim(strtolower((string) ($parts['path'] ?? '')), '/') . '/';
        $prefix = strtolower((string) ($parts['scheme'] ?? 'https')) . '://' . $base;
        $lower = strtolower($keyword);
        if ($host !== '' && str_contains($prefix, $lower)) {
            return [[], 'everything', ''];
        }
        // https://網域/子資料夾/路徑、//網域/…、網域/…：以每個網址都有的開頭開始，只取後面的路徑。
        $bare = (string) preg_replace('#^(?:https?:)?//#', '', $lower);
        $rules = [];
        if ($host === '') {
            $rules[] = '*' . $keyword . '*';
        } elseif (str_starts_with($bare, $base)) {
            $rules[] = '/' . substr($keyword, strlen($keyword) - strlen($bare) + strlen($base)) . '*';
        } elseif ($bare !== $lower || str_contains($lower, $host) || preg_match('#^[a-z][a-z0-9+.-]*://#', $lower)) {
            return [[], 'nothing', ''];
        } else {
            // 前半段是開頭的結尾（兩個字元以上，只有開頭最後的 / 時就是路徑的開頭）：跨過開頭與路徑。
            for ($length = min(strlen($prefix), strlen($lower)); $length >= 2; $length--) {
                if (str_starts_with($lower, substr($prefix, -$length))) {
                    $rules[] = '/' . substr($keyword, $length) . '*';
                }
            }
            $rules[] = '*' . $keyword . '*';
        }
        $checked = [];
        foreach ($rules as $rule) {
            [$rule] = self::checked((string) preg_replace('/\*{2,}/', '*', $rule), true);
            if ($rule === '') {
                return [[], 'everything', ''];
            }
            $checked[] = $rule;
        }
        return [$checked, '', ''];
    }

    /** 網址帶著 ?參數= 或 &參數= 時，會不會含有這些排除的查詢字串（FlyingPress 以文字比對）。 */
    private static function queryExcluded(array $queries, string $param): bool
    {
        foreach ($queries as $query) {
            if ($query !== '' && (str_contains('?' . $param . '=', $query) || str_contains('&' . $param . '=', $query))) {
                return true;
            }
        }
        return false;
    }

    /**
     * 與設定頁存檔相同的檢查：寫錯的正規式不收（nothing），比對太久的不收（slow），會排除整個網站或每位訪客的也不收（everything）。
     *
     * @return array{0:string,1:string} [ 規則（不收時是空字串）, 原因 ]
     */
    private static function checked(string $rule, bool $path, bool $preload = false): array
    {
        $problem = YSCache::regexProblem($rule, $path);
        if ($problem !== null) {
            return ['', ['everyone' => 'everything', 'slow' => 'slow'][$problem['problem']] ?? 'nothing'];
        }
        return $path && YSCache::wholeSiteRule($rule, $preload) !== null ? ['', 'everything'] : [$rule, ''];
    }

    /** 沒有匯入的排除規則列成提醒（各最多五條）：匯入後原本的快取外掛已停用，使用者才知道是哪幾條。 */
    private static function skippedWarnings(array $skipped): array
    {
        $warnings = [];
        if (!empty($skipped['everything'])) {
            $warnings[] = sprintf(
                /* translators: %s: list of exclusion rules. */
                __('These exclusion rules were not imported because they would keep the whole site, or every visitor, out of the cache: %s.', 'ys-cache'),
                self::listed($skipped['everything'])
            );
        }
        if (!empty($skipped['nothing'])) {
            $warnings[] = sprintf(
                /* translators: %s: list of exclusion rules. */
                __('These exclusion rules were not imported because they match no page on this site or are not valid regular expressions: %s.', 'ys-cache'),
                self::listed($skipped['nothing'])
            );
        }
        if (!empty($skipped['slow'])) {
            $warnings[] = sprintf(
                /* translators: %s: list of exclusion rules. */
                __('These exclusion rules were not imported because comparing them with ordinary addresses takes too long: %s.', 'ys-cache'),
                self::listed($skipped['slow'])
            );
        }
        return $warnings;
    }

    /** 清單最多列五項，更多時以 … 表示。 */
    private static function listed(array $items): string
    {
        $items = array_values(array_unique($items));
        return implode(wp_get_list_item_separator(), array_slice($items, 0, 5)) . (count($items) > 5 ? '…' : '');
    }

    /** FlyingPress 定期清除全部頁面的間隔（秒）；沒開或認不得時是 0。間隔名稱與 FlyingPress 設定頁的選項相同。 */
    private static function flyingPressRefresh(array $source): int
    {
        if (array_key_exists('cache_refresh', $source)) {
            $interval = !empty($source['cache_refresh']) ? ($source['cache_refresh_interval'] ?? '2hours') : null;
        } else {
            $interval = $source['cache_lifespan'] ?? null;
        }
        if (!is_string($interval) || $interval === '' || $interval === 'never') {
            return 0;
        }
        $known = ['2hours' => 7200, '6hours' => 21600, 'twicedaily' => 43200, 'daily' => 86400];
        $seconds = $known[$interval] ?? (wp_get_schedules()[$interval]['interval'] ?? 0);
        return is_numeric($seconds) ? max(0, (int) $seconds) : 0;
    }

    private static function flyingPressCdn(array $source, array $bunny, ?callable $verifyBunny, array &$cdn, array &$warnings): void
    {
        $host = strtolower(self::text($source['cdn_url'] ?? ''));
        $host = rtrim((string) preg_replace('#^(https?:)?//#i', '', $host), '/');
        if (!preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $host) || strpos($host, '.') === false) {
            $warnings[] = __('No compatible CDN hostname was found in the FlyingPress settings.', 'ys-cache');
            return;
        }
        foreach ($cdn as $row) {
            if (!empty($row['rewrite_images']) || !empty($row['rewrite_urls'])) {
                $warnings[] = __('YS CACHE already serves files from a CDN. Its settings were kept.', 'ys-cache');
                return;
            }
            // 再匯入一次（例如重新啟用 FlyingPress 之後）不重複加入同一個網域。
            if (strtolower(trim((string) ($row['hostname'] ?? ''))) === $host) {
                /* translators: %s: CDN hostname. */
                $warnings[] = sprintf(__('%s is already in the YS CACHE CDN settings. Its settings were kept.', 'ys-cache'), $host);
                return;
            }
        }
        if (count($cdn) >= YSCacheProviders::MAX_CDN_LAYERS) {
            $warnings[] = __('YS CACHE reached its CDN layer limit. The FlyingPress CDN was skipped.', 'ys-cache');
            return;
        }
        // FlyingPress 的檔案類型：image 只有圖片；css_js_font 是 CSS、JavaScript 與字型；all 是全部靜態檔。
        $types = self::text($source['cdn_file_types'] ?? 'all');
        [$scope, $images, $urls] = match ($types) {
            'image' => ['static', true, false],
            'css_js_font' => ['code', false, true],
            default => ['static', true, true],
        };
        if ($types === 'css_js_font') {
            $warnings[] = __('FlyingPress also served fonts from the CDN. YS CACHE serves CSS and JavaScript from it, and fonts from the site.', 'ys-cache');
        }
        $layer = ['role' => 'images', 'enabled' => true, 'hostname' => $host, 'scope' => $scope, 'rewrite_images' => $images, 'rewrite_urls' => $urls];
        $key = self::text($bunny['api_key'] ?? '');
        $zone = self::text($bunny['pull_zone'] ?? '');
        if ($key !== '' && preg_match('/^[1-9][0-9]{0,18}$/D', $zone) && $verifyBunny !== null && $verifyBunny($key, $zone, $host) === true) {
            $cdn[] = ['provider' => 'bunny', 'auto_purge' => 'inherit', 'zone_id' => $zone, 'token' => $key] + $layer;
            return;
        }
        // 確認不了的 CDN 先不改寫網址：FlyingPress 可能早就沒有改寫到這個網域（例如授權失效之後）。保留網域與範圍，勾選改寫就能用。
        $cdn[] = ['provider' => 'cname', 'enabled' => false, 'rewrite_images' => false, 'rewrite_urls' => false] + $layer;
        $warnings[] = $key !== ''
            /* translators: %s: CDN hostname. */
            ? sprintf(__('The Bunny CDN credential on this site could not be confirmed for %s, so it was added to the CDN settings without rewriting any addresses. After checking that it serves this site\'s files, tick “Rewrite public asset URLs to this CDN hostname” for that layer, or add it as a Bunny CDN layer so YS CACHE can also purge it.', 'ys-cache'), $host)
            /* translators: %s: CDN hostname. */
            : sprintf(__('YS CACHE could not confirm that %s serves this site\'s files, so it was added to the CDN settings without rewriting any addresses. After checking it, tick “Rewrite public asset URLs to this CDN hostname” for that layer and save.', 'ys-cache'), $host);
        if ($types === 'image') {
            // 設定頁只有「改寫公開資源網址」可以勾，範圍是全部靜態檔，比 FlyingPress 只改圖片還廣。
            $warnings[] = __('FlyingPress served only images from this CDN. Once you tick the box, YS CACHE also serves CSS, JavaScript, fonts and media files from it.', 'ys-cache');
        }
    }

    private static function flyingPressCloudflare(array $source, array &$cdn, array &$warnings): void
    {
        $zone = strtolower(self::text($source['cf_zone_id'] ?? ''));
        $token = self::text($source['cf_api_key'] ?? '');
        $rawEmail = self::text($source['cf_email'] ?? '');
        if ($zone === '' && $token === '') {
            return;
        }
        // 與 FlyingPress（Cloudflare::is_api_token()）相同，看金鑰的格式：cfut_、cfat_ 開頭是 API 權杖，cfk_ 開頭或 37～45 個小寫十六進位字元
        // 是 Global API Key，要搭配帳號 email；其他格式都當成 API 權杖（不用 email）。
        $globalKey = !str_starts_with($token, 'cfut_') && !str_starts_with($token, 'cfat_')
            && (str_starts_with($token, 'cfk_') || preg_match('/^[a-f0-9]{37,45}$/D', $token) === 1);
        $email = $globalKey ? sanitize_email($rawEmail) : '';
        if (!preg_match('/^[0-9a-f]{32}$/D', $zone) || $token === '' || ($globalKey && $email === '')) {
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
            'auth_type' => $globalKey ? 'global_key' : 'token',
            'auth_email' => $email,
            'hostname' => '',
            'rewrite_images' => false,
        ];
        if (!empty($source['cf_page_caching'])) {
            $warnings[] = __('FlyingPress let Cloudflare cache pages. YS CACHE purges Cloudflare after changes but does not turn on page caching there.', 'ys-cache');
        }
    }

    private static function lifetime(float $seconds): int
    {
        return (int) max(1, min(self::MAX_LIFETIME_SECONDS, $seconds));
    }

    /**
     * WP Rocket 的一條排除規則轉成 YS CACHE 的寫法：* 萬用字元表示得了的用一般寫法（rule()），其他正規式以 regex: 開頭原樣接手。
     *
     * WP Rocket 把整個欄位的規則以 | 接起來比對：網址是 #^(規則)$#i，對沒有查詢字串的路徑；cookie 名稱與 User-Agent 是 #規則#，比對
     * 任何位置。YS CACHE 的 regex: 規則相同，另外也比對解碼後的路徑、不分大小寫，結尾的斜線可有可無（所以這裡去掉它）。
     *
     * @return array{0:string,1:string} [ 規則（略過時是空字串）, 略過的原因：nothing 比對不到頁面，everything 會排除整個網站或每位訪客，
     *                                    slow 比對太久 ]
     */
    private static function exclusion(string $line, string $target): array
    {
        $path = $target === 'exclude_paths' || $target === 'preload_exclude';
        $preload = $target === 'preload_exclude';
        // 開頭多出來的 |：WP Rocket 的首頁不受影響，補上開頭的斜線之後卻會變成排除首頁。
        if ($path) {
            $line = ltrim($line, '|');
            if ($line === '') {
                return ['', 'nothing'];
            }
        }
        // 少打開頭斜線的路徑（members/(.*)）：WP Rocket 比對不到，照寫的人的意思補上。
        if ($path && preg_match('~^[^/^(*.\\\\\[#?]~', $line) && !preg_match('~^https?://~i', $line)) {
            $line = '/' . $line;
        }
        $rule = self::rule($line, $target);
        if ($rule === null) {
            // 錨點不會送到伺服器；WP Rocket 只比對路徑，帶查詢字串的規則比對不到頁面。
            if (str_contains($line, '#') || ($path && YSCachePreloadRules::convert($line)[0] === 'query')) {
                return ['', 'nothing'];
            }
            $slashed = $path ? (string) preg_replace('~^\^?https?://[^/]*~i', '', $line) : $line;
            $source = $path ? (string) preg_replace('~(?<!\\\\)/$~D', '', $slashed) : $line;
            if (str_starts_with($source, '//')) {
                return ['', 'nothing'];
            }
            if (!preg_match('~[\\\\\[\]{}()|^$+*?]~', $source)) {
                // 編碼過的 + ( ) [ ]（/c%2B%2B/）是網址的一部分：rule() 解碼後認不得，改用照字面比對的正規式。解碼後有 # ? 反斜線或空白的
                // 網址，YS CACHE 本來就不快取。
                if (!$path || !preg_match('~%[0-9a-f]{2}~i', $source) || preg_match('~[\x00-\x20\x7f?#\\\\]~', rawurldecode($source))) {
                    return ['', 'nothing'];
                }
                $source = preg_quote($source);
            } elseif ($path && (YSCache::regexProblem('regex:' . $source, true)['problem'] ?? '') === 'empty') {
                // 也符合空字串的寫法：結尾的斜線可有可無，去掉它就連首頁都排除。(/en)?/ 留著斜線；/foo/(.*)| 與留著斜線還是符合空字串的
                // /members/||/account/ 指明不含首頁。
                $source = $slashed !== $source && (YSCache::regexProblem('regex:' . $slashed, true)['problem'] ?? '') !== 'empty' ? $slashed : '(?!/?\z)(?:' . $source . ')';
            }
            $rule = 'regex:' . $source;
        }
        return self::checked($rule, $path, $preload);
    }

    /** * 萬用字元表示得了的規則轉成 YS CACHE 的一般寫法，表示不了時回傳 null。 */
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
            if (!preg_match('#^(?:/(?!/)|\*)[^\x00-\x20\x7f\\\\?\#\[\]{}()|^$+<>]*$#uD', $line)) {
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
