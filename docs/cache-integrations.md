# YS CACHE integration guide

[繁體中文](#繁體中文) · [Official downloads](https://yangsheep.com.tw/wordpress-plugins/ys-cache/)

## LiteSpeed Cache (Beta)

In **Cache Management → Integrations → LiteSpeed Cache**, check detection before enabling the integration. It requires a single-site WordPress installation, LiteSpeed or OpenLiteSpeed server caching, LiteSpeed Cache 7.9.2 or later and a reachable same-origin WordPress admin loopback. Turn off LiteSpeed Guest Mode and forced cache rules. Verify server-level bypasses for logins, cart and checkout sessions, forms and translated dynamic routes on the actual host, then confirm them in the integration. LiteSpeed manages origin HTML. YS CACHE can shorten storage to the configured HTML lifetime and current guest nonce window.

Entire-site and single-page clearing dispatch to LiteSpeed first. Content updates use the main automatic clearing switch and each CDN layer’s own follow setting. If YS CACHE cannot confirm origin dispatch, it pauses the CDN purge for that run. Verify origin eviction and subsequent edge refresh on the host, including on translated URLs. [LiteSpeed WordPress cache API](https://docs.litespeedtech.com/lscache/lscwp/api/)

## Nginx Cache (Beta)

Standalone Nginx FastCGI caching requires a host-configured, authenticated loopback listener. Open **Cache Management → Integrations → Nginx Cache (Beta)** and check the connection and native bypass rules before enabling. Nginx owns HTML storage and purges the origin before CDN. Set up the public cache key and loopback purge routes together. [Nginx host configuration](nginx-cache.md)

## OPcache and Redis

These two caches are separate from the page cache. Purging pages, even the entire site, does not clear them, and the cache lifetime does not apply to them. YS CACHE only keeps them from filling up. About once an hour, after a web request has been answered, it checks how full they are. **Cache settings → OPcache and Redis** shows the usage and sets when each one is cleaned: when it is full (the default), every day, every week or never. Automatic cleaning waits for the quiet hours, the three hours from the time you choose (05:00 by default, site time zone), and takes place at most once a day. The only exception is Redis that is about to run out of memory. **Reset OPcache** and **Clear object cache** next to the settings do it at once.

**OPcache** keeps compiled PHP files in a fixed amount of memory. When it is full, PHP compiles the files that do not fit again on every request, usually until something resets it. If it is full again within about two hours of an automatic reset, it is too small for the site and resetting does not help. The settings page and Site Health then name the PHP setting that the host should raise, and with **When it is full** the resets pause for seven days. PHP has a [known defect](https://github.com/php/php-src/issues/14471): requests that start at the very moment of a reset can crash. YS CACHE therefore resets OPcache automatically only while no other request is running in its PHP-FPM pool, and looks again a minute later when there is one. It cannot see this without PHP-FPM, for example on LiteSpeed, so there it never resets OPcache by itself and only tells you when it is full. **Reset OPcache** waits up to three seconds for such a moment, then resets anyway. PHP may stop a request that was already running if it takes more than three minutes longer (`opcache.force_restart_timeout`), so do not use the button during a large import or backup in the browser.

The first requests after a reset are slower. A reset needs the OPcache extension and permission to call `opcache_reset()`, and covers the PHP runtime that serves the site, not other isolated PHP pools. Sites that share one PHP-FPM service also share its OPcache: a reset covers all of them, and YS CACHE only sees the requests of its own pool. WP-CLI has an OPcache of its own, so automatic resets only take place in web requests. [PHP manual](https://www.php.net/manual/en/function.opcache-reset.php)

**Object cache.** YS CACHE detects a persistent object cache by itself and reads how much memory Redis uses through the connection of Redis Object Cache or WP Redis.

- With a memory limit (`maxmemory`) and an `allkeys-*` policy, Redis removes old data by itself. It is then never cleaned for being full.
- With a limit and another policy, 90% of the limit counts as full. Without a limit, the size you set does, 256 MB by default. Such a server can refuse new data or use up the memory of the whole host, so the settings page also suggests what the host should change.
- Redis that is about to run out is cleaned at the next hourly check, without waiting for the quiet hours. This applies at 97% of its limit, unless the policy is `volatile-*`, and at four times the size you set, then at most once every six hours.
- When Redis is full and refuses new data, Redis Object Cache answers every request that is not cached with an error page. The first request that fails cleans Redis as it ends, so that the site works again.
- The usage is that of the whole Redis server. When cleaning leaves more than 80% of it, other sites probably use the same server. With **When it is full**, automatic cleaning then pauses for seven days.
- When PHP sessions may be in Redis too, YS CACHE does not clean it automatically, because visitors would be logged out or lose their cart. The only exception is Redis that refuses new data, because the site does not open then. Sessions are safe when Redis Object Cache only clears the keys of this site (`WP_REDIS_PREFIX` with `WP_REDIS_SELECTIVE_FLUSH`).
- YS CACHE cannot read the usage of other object caches or of a Redis cluster. It cleans them only on the daily or weekly schedule.
- When cleaning fails, for example because the host does not allow it, the settings page and Site Health say so, and YS CACHE tries again at the next check.

Cleaning the object cache also removes the temporary data that plugins store in it, and pages render more slowly until it fills again.

## CDN and CNAME

Configure the delivery hostname with your CDN first. Keep website HTML on the canonical hostname and use an asset CNAME for rewritten resources. For the scopes that include HTML, enable the verified HTML setting only after your CDN bypasses stateful requests before cache lookup.

| Scope | HTML at the canonical host | CNAME assets |
| --- | --- | --- |
| Entire site | Yes | JS, CSS, images, fonts and supported media |
| HTML only | Yes | None |
| JS and CSS | No | JS and CSS |
| Static resources | No | JS, CSS, images, fonts and supported media |
| HTML, JS and CSS | Yes | JS and CSS |

Add each CDN layer from the origin outward and choose whether it follows the main content-update purge setting. **Find resource ID** looks up an existing provider resource. Choose the provider and enter its credential, then enter the delivery hostname or fill in a known resource ID for verification. HTML layers with a blank hostname use the WordPress site hostname. Asset-only layers require the actual CDN delivery hostname, including when the resource ID is known.

| Provider | Resource ID | Credential |
| --- | --- | --- |
| Cloudflare | Zone ID | Set **Cloudflare credential type** to **API Token** and use a token scoped to the zone, with Zone Read for hostname lookup and Cache Purge for clearing. An API token needs no account email. **Global API Key** is the older credential, which settings imported from WP Rocket or FlyingPress may use, and needs the email of the Cloudflare account that owns the key. [List Zones](https://developers.cloudflare.com/api/resources/zones/methods/list/) · [Purge cache](https://developers.cloudflare.com/api/resources/cache/methods/purge/) |
| Bunny CDN | Pull Zone ID | Account API key. Match a hostname already attached to the Pull Zone. [List Pull Zones](https://bunny.net/docs/api-reference/core/pull-zone/list-pull-zones) |
| Gcore | CDN resource ID | Gcore customer API token with IAM/CDN role access to read the resource and clear its cache. Match its primary or secondary delivery hostname. [CDN resources](https://docs.gcore.com/api-reference/cdn/cdn-resources/get-cdn-resources-list) |

Lookup confirms that the credential can read an existing resource. To verify cache clearing, enable API purge, save, then check a targeted purge against that resource. A provider can accept a purge before all of its CDN locations have applied it.

For asset URL rewriting alone, select **CNAME** and fill in the delivery hostname already configured at the provider. Select the static asset scope and turn on rewriting. Configure DNS, TLS and origin delivery at the CDN provider. This layer handles WordPress URL rewriting and has no resource lookup or API purge. Rewriting covers images in `src`, `srcset` and lazy-loading attributes, any `data-` attribute that holds exactly one image address, such as the enlarged picture of a product gallery, and links that open an image. Addresses in structured data, social sharing tags, inline styles and scripts keep the site's own hostname, and so do download links. To use API purge, choose the corresponding supported provider and connect its resource. Test rewritten images, scripts and styles in each published language. Keep CSP and cross-origin settings consistent with your delivery hostname.

Under **CDN Layers → Website alias hostnames**, enter the alternate domains that serve the same public paths, one hostname per line. For an alias with separate CDN resources, configure an HTML-capable row for that hostname at each CDN layer it uses. Check a manual single-page purge on both hostnames after setup. Bunny CDN accepts up to 20 URLs per YS CACHE batch, including one URL for each applicable hostname. When the WordPress site address starts with `http` (HTTPS is provided by a proxy), each hostname counts twice, because YS CACHE clears both the `http` and `https` copy, so a Bunny layer that serves HTML can have at most 10 hostnames, including alias hostnames.

### Bunny CDN API key

1. Sign in to the Bunny dashboard and open **Account → API Key**. Copy the account API key. Ask the primary account owner if the key is unavailable to your account.
2. In WordPress, set the CDN layer provider to **Bunny CDN**, enter a hostname already attached to the Pull Zone, and paste the key into **Bunny account API key**. Use **Find resource ID** to select the matching Pull Zone, then enable API purging and save. [Bunny account API keys](https://bunny.net/docs/account/api-keys)

### Gcore API token

1. Sign in to the Gcore Customer Portal. Open the avatar menu and select **Profile → API tokens → Create token**. Set a name and expiry, grant the CDN permissions needed to read resources and purge cache, and copy the token while it is displayed.
2. In WordPress, select **Gcore**, enter a hostname already attached to the CDN resource, and paste the token into **Gcore API token**. Use **Find resource ID** to find the matching resource, then enable API purging and save. [Gcore API tokens](https://docs.gcore.com/account-settings/api-tokens)
3. Tokens created since 2026 look like `12345_abc…`; older tokens with `$` keep working. Both are accepted.

Gcore rejects a whole purge request when any path contains `|`, a line break, a tab, or a `%` that is not followed by two hexadecimal digits. YS CACHE leaves those paths out, purges the rest, and names the count in the purge result. Gcore accepts two URL purges per resource per minute, with up to 100 URLs each. A `201` reply counts as accepted; when Gcore lists the paths it received, YS CACHE checks the list without regard to order or percent-encoding case.

## Path rules and shorter lifetimes

Open **Cache settings → Exclusions**. Enter one rule per line. Copy the public URL path starting with `/`, including any language prefix and public subdirectory. For `https://example.com/site/en/contact/?source=email#form`, enter `/site/en/contact/`. Omitting the final slash from a literal rule such as `/en/contact` matches both `/en/contact` and `/en/contact/`. A literal ending in `/` matches the slash version. `/members/*` matches the members page and paths under it. Cookie rules match names by prefix, so `private_session_` matches `private_session_123`. User-Agent rules match a substring, so `ExampleBot` matches `ExampleBot/1.0`.

For a rule that `*` cannot express, start the line with `regex:` and write a regular expression without delimiters. For a path, the expression has to match the whole path, so `regex:/[a-z]{2}/promo/.*` covers `/en/promo/` and everything under it, but not `/shop/en/promo/`. Leave the final slash out of the expression: `regex:/(news|event)` matches `/news` and `/news/`, while `regex:/(news|event)/` matches only `/news/`. To leave one page out of a rule, write its final slash as optional: `regex:/shop/(?!sale/?$).+` covers everything under `/shop/` except `/shop/sale/`. On a site whose addresses have no final slash, `regex:/[a-z]{2}/promo(/.*)?` covers a page and everything under it. For a cookie name or a User-Agent, the expression can match any part, so `regex:Mobile.*Safari` covers phones with Safari; add `^` or `$` to tie it to the start or the end. Letter case is ignored. A cookie whose name contains a dot matches as the browser sends it and as PHP shows it, with `_`. When you save the settings, YS CACHE refuses an expression that is not valid and names the line. It also refuses one that matches the whole site or every visitor, one that can match nothing, such as `/news/.*|`, because it would exclude the front page too, and one that takes too long to compare with ordinary addresses. If PHP gives up comparing a rule with an unusually long address, YS CACHE treats the page as excluded. Browsers may still load an excluded page in advance when a visitor points at its link and YS CACHE cannot write the expression as a rule with `*`; the page stays out of the cache. When it can, a few neighboring pages that are cached, such as `/news/` next to `regex:/news/.+`, may not be loaded in advance either. Each exclusion list may have up to 48,000 bytes.

The global HTML lifetime can be set up to 12 hours (43,200 seconds). In the shorter-lifetime field, enter a path rule followed by a space and a positive whole number of seconds. For example, `/news/* 300` caps eligible news pages at 300 seconds. If `/news/latest/ 60` also matches, YS CACHE uses the shortest matching duration or the global lifetime, whichever is lower. HTML eligibility and nonce checks still apply. Any server or CDN copy already stored can keep its own lifetime. Check and purge each cache layer if you need an immediate change. [Why the limit is 12 hours](#lifetime)

To check the result, make two anonymous GET requests to the same URL with no query string. A fresh eligible local page typically returns `X-YS-Cache: MISS` and then `X-YS-Cache: HIT`. With the early cache, a hit served before WordPress also carries `X-YS-Cache-Engine: early`, and a request handed to WordPress carries `X-YS-Cache-Early` with the reason. A form page excluded by the plugin typically returns `X-YS-Cache: BYPASS` when WordPress handles the request. An upstream response can replay an origin header, so check the upstream status separately. An Nginx cache can report `X-FastCGI-Cache: HIT` when configured to send that header.

## Other page caches

YS CACHE does not serve or store pages while another page cache runs, so visitors never get two caches that are cleared at different times. This covers WP Rocket, WP Super Cache, W3 Total Cache, LiteSpeed Cache (unless YS CACHE manages LiteSpeed through its integration), Cache Enabler, WP Fastest Cache, Breeze, FlyingPress, Swift Performance, Comet Cache and another plugin's `advanced-cache.php` while `WP_CACHE` is on. It also covers SiteGround Speed Optimizer while its File-Based Caching is on, or its Dynamic Caching on a SiteGround host. The settings page names the cache in use. YS CACHE settings can still be saved meanwhile. If YS CACHE was activated while another page cache was in use, it turns its cache on by itself the next time an administrator opens an admin page after that cache is gone, with the settings saved by then. Until then the switch in the settings stays on, and the dashboard, the Plugins screen and the YS CACHE settings say which cache is in use. When it is a cache plugin that YS CACHE can replace, they also have a button that deactivates it. Its settings are not imported, so first add the pages it keeps out of the cache to the exclusions in YS CACHE. Save the settings with the switch off if YS CACHE should not start. On multisite networks YS CACHE does not start by itself: turn on the cache in the settings when the other one is gone. A cache that you turned off stays off, and it cannot be turned on while another page cache is in use. If an import from WP Rocket or FlyingPress did not succeed and you deactivate that plugin yourself, YS CACHE does not start by itself, because it could cache the pages that plugin kept out of the cache. It offers the import again, or you can add the exclusions and turn on the cache in the settings. Until then Nginx, YS CLOUD, LiteSpeed and a CDN do not store pages either. The import deactivates only the plugin it imports from, so deactivate any other cache plugin first. If you add exclusions before you deactivate that plugin, YS CACHE starts by itself as usual. An early cache that was already running is detached. With local HTML caching, YS CACHE then also leaves the `Cache-Control` header of pages to the other cache, so that cache can store them. Cart and checkout pages stay private. With a CDN, Nginx or LiteSpeed integration that caches HTML, pages keep a private header, so that shared cache does not store pages YS CACHE has not checked. After the other cache is turned off, a later web request attaches it again, no sooner than five minutes after it was detached, and preload refills the fresh cache. Dynamic Caching works only on SiteGround's servers, and Speed Optimizer leaves the setting on after a site moves to another host, so there it does not stop YS CACHE.

WordPress loads only one `wp-content/advanced-cache.php`, and cache plugins do not always remove theirs when they stop. YS CACHE recognizes the files of WP Rocket, FlyingPress, WP Super Cache, W3 Total Cache, Cache Enabler, Breeze, WP-Optimize, Hummingbird, NitroPack, SpeedyCache, Surge, Super Page Cache, Jetpack Boost, Powered Cache, Simple Cache, Hyper Cache, Seraphinite Accelerator, Speed Optimizer and Comet Cache. YS CACHE deletes the file on its own only when the plugin that wrote it is no longer active and the file is exactly what a published version of WP Rocket, FlyingPress, WP Super Cache, W3 Total Cache, Cache Enabler, Hummingbird, SpeedyCache or Surge writes. It does so when you activate YS CACHE, when it takes over from WP Rocket or FlyingPress, and when an administrator opens an admin page while the YS CACHE cache is on. A notice says whose file it was. A file that is different in any way, because somebody changed it or because it comes from another plugin or version, stays until an administrator deletes it, and so does a file that was written in the last ten minutes. Most of these plugins write the file again when you activate them later; Hyper Cache does so when you save its settings. A file of an active plugin is never deleted. Nothing happens while a plugin is being updated.

For a file that YS CACHE does not delete on its own, the dashboard, the **Plugins** screen and the YS CACHE settings show its size, its date and its first lines, with the button **Delete the file and use YS CACHE**. YS CACHE keeps no copy. Afterwards it imports the settings of WP Rocket or FlyingPress if one of them is active, and turns on its cache. While WP Rocket or FlyingPress is active, the same places offer **Import its settings and switch to YS CACHE**. If the switch does not succeed, YS CACHE turns the other plugin back on and shows the reason. None of this runs on multisite networks.

## Early cache

With local HTML caching on, YS CACHE serves public pages from `wp-content/advanced-cache.php` before WordPress loads. The switch is **Serve cached pages before WordPress loads** in **Cache settings → HTML cache**, on by default. It requires a single-site WordPress installation on HTTPS, `WP_CACHE` enabled in `wp-config.php`, a writable cache directory outside the site root, and an `advanced-cache.php` file that YS CACHE can manage. The settings page shows a notice while the early cache cannot run.

Like WP Rocket, YS CACHE turns on `WP_CACHE` itself when the early cache needs it: when the cache is turned on in the settings, at a first install, right after switching from FlyingPress (which removes the line when it stops), when you activate YS CACHE again after deactivating it with the cache on, and on later admin page loads while it is on, for example after another cache plugin set it to false when it was deactivated. It adds one line right above the line that loads `wp-settings.php`: `if ( ! defined( 'WP_CACHE' ) ) { define( 'WP_CACHE', true ); } // Added by YS CACHE`. Because of the `defined()` check, a definition in a file loaded earlier, such as Bedrock's `config/application.php`, still wins, without a warning. YS CACHE never adds a second definition. It reads `wp-config.php` as PHP code, ignoring comments and strings, and changes nothing when `WP_CACHE` is already defined, except that a single plain `define( 'WP_CACHE', false );`, such as the line WP Rocket writes when it is deactivated, becomes `true` in place. A space keeps the value the same length, so the rest of the file does not move while other requests read it. The line YS CACHE added earlier is removed, so the file keeps one definition. It leaves the file alone when `WP_CACHE` is set with a condition, an expression or more than once, when it cannot find the one line that loads `wp-settings.php`, when the file or its folder is not writable, when rewriting the file would change its owner or group, and while another plugin's `advanced-cache.php` is in `wp-content`. The settings page, the Dashboard and the Plugins screen then explain why, and the settings page shows what to change yourself: the line to add or, when `wp-config.php` already defines `WP_CACHE`, the definition to change instead of adding a second one. After you change the file, reload the settings page: the early cache starts with the next page load, without saving the settings again. On Linux and similar systems the file is replaced in one step, so no request reads a half-written file. Before that, YS CACHE checks that the new content was completely written to storage, and it does not replace the file if someone changed it meanwhile. The file keeps its permission bits and group, but not ACLs, extended attributes or SELinux labels. On Windows, YS CACHE rewrites the file in place, which keeps its permissions (ACL), owner and attributes. Deactivating YS CACHE removes only the line it added. It keeps the line while another plugin's `advanced-cache.php` is in `wp-content`, because that plugin may rely on it. When that line is the only definition and no file is loaded before it, it becomes a plain `define( 'WP_CACHE', true );`. WP Rocket, Breeze and SiteGround Speed Optimizer then change that line later instead of adding a second definition. Developers can turn all of this off, including the removal, with the `ys_cache_manage_wp_config` filter.

The early cache also stays off in two cases. A verified CDN layer that caches HTML on the canonical host keeps control of the HTML response. The official TranslatePress automatic language detection redirects the same URL differently for each visitor. Static CDN layers keep their URL rewriting and purge settings.

The cache directory defaults to the server's temporary directory. Run WP-CLI, server cron jobs and other PHP command-line scripts as the same user as the web server. When a command-line run cannot reach the cache directory, for example as another user, YS CACHE detaches the early cache rather than keep serving pages it could not clear, and the cache inside WordPress serves pages meanwhile. About five minutes after the last such purge, the next web request attaches it again and starts a fresh cache that preload refills. A command line uses or creates the cache directory only when it runs as the web server's user and sees the same temporary directory, both of which YS CACHE learns from web requests. Before the first web request it assumes that the owner of `wp-content` is the web server's user, and without the PHP posix extension it cannot tell users apart. When a command line sees the temporary directory that web requests last used but no cache directory, a purge has nothing to clear and the early cache stays attached. Right after a reboot the temporary directory can look new until the first web request, so such a purge may pause the early cache for a few minutes. If PHP-FPM and the command line use different temporary directories, for example a private `/tmp` or a separate WP-CLI container, purges from the command line detach the early cache as described above, and preload runs only from WordPress Cron started by web requests. Define `YS_CACHE_STORAGE_ROOT` in `wp-config.php` with a directory outside the site root that both can use, so both use the same cache. Prefer an absolute path. A relative path is resolved from the site's document root, then the WordPress directory and its parent, whichever holds a usable folder, never from the current working directory. The settings page shows a warning with the cause and when it was last seen: another user (run the command line as the web server's user; a shared directory does not help, because the cache directory belongs to one user), another temporary directory (define `YS_CACHE_STORAGE_ROOT`), a cache root the command line cannot use, or no HTTPS on a site whose address is http, from WP-CLI or from a server cron job that requests `wp-cron.php` over http:// (have the server cron job request `wp-cron.php` over https:// instead, for example with curl; WP-CLI keeps the http address even with `--url`). Such a run leaves the preload schedule in place for a run over HTTPS. The time is at most five minutes behind. A warning clears when that same command line reaches the cache, or for a missing cache root when the same command line can use it: the same user on the same host with the same storage root setting. A temporary-directory warning is hidden once the web server uses another storage root, such as after you define `YS_CACHE_STORAGE_ROOT`, and the HTTPS warning clears once a request over HTTPS runs preload and neither WP-CLI nor a server cron job requesting `wp-cron.php` over http:// has run into the problem for ten minutes. While such a cron job keeps requesting http://, the warning stays and its time is updated every five minutes. The HTTPS warning is not shown while preload is off. A warning is also hidden when the web server turns out to share the command line's user or temporary directory, for example right after a reboot. Any other warning disappears three days after it was last seen.

### What is served early

Any public `GET` or `HEAD` request on the site's own HTTPS hostname can be served, including the front page, pages, posts, the shop, categories, products and translated URLs. Admin, REST, feed, `wp-content`, `wp-includes` and `.php` paths always go to WordPress. Cart, checkout and account pages and pages excluded under **Exclusions → Paths** are never stored, so they go to WordPress too, and so do searches unless you turn on [**Cache search results too**](#search-results). The site's own hostname comes from the WordPress address (the `home` option or `WP_HOME`). If the address follows the request, for example a `WP_HOME` built from `$_SERVER['HTTP_HOST']` or a plugin that filters `option_home` per domain, each request on another hostname rewrites the early cache settings and clears the cache. Set a fixed `WP_HOME`, or redirect the other hostnames at the server.

Cookies are checked against a deny-list. A request goes to WordPress when it carries a cookie whose name starts with one of these prefixes:

| Group | Cookie name prefixes |
| --- | --- |
| WordPress | `wordpress_logged_in_`, `wordpress_sec_`, `wp-postpass_`, `comment_author_`, `wordpressuser_`, `wordpresspass_`, and the site's actual login cookie names |
| WooCommerce cart | `woocommerce_items_in_cart`, `woocommerce_cart_hash` and `wp_woocommerce_session_`, unless the cart option is on. The first two disappear when the browser closes, but the session cookie lasts about two days, so a shopper who restarts the browser can have items in the cart and only the session cookie |
| YS CART | `ys_ec_session` (unless YS CACHE verified the cart is empty or the site serves cached pages to shoppers, see below), `ys_ec_session_<scope>`, `__Host-ys_ec_coupon_handoff` |
| Wishlists and comparisons | `blc_products_wish_list` and `blc_products_compare_list` (Blocksy), `yith_wcwl_session_`, `tinv_wishlistkey` |
| Currency and language | `woocommerce_current_currency`, `wmc_current_currency`, `woocs_current_currency`, `aelia_cs_selected_currency`, `wcml_client_currency`, `yith_wcmcs_currency`, `trp_language`, `weglot_allow_private` |
| Private store link | `woo-share` (WooCommerce coming soon) |
| Paid content | `wp-jp-premium-content-session` (Jetpack newsletter subscribers who can read past the paywall) |
| Your rules | Each prefix under **Exclusions → Cookie** |

Other cookies do not affect serving. Visitors with analytics cookies such as `_ga`, `_fbp` and `pysTrafficSource`, or with a PHP session cookie such as `PHPSESSID`, receive the cached page. So does a visitor who has just placed an order with YS CART: the key to that order, `ys_ec_tks_<order>`, stays in the browser until it closes, but only the thank-you, checkout and account pages read it, and these are never stored. Storing is stricter, as described below. User-Agent rules under **Exclusions** also send matching requests to WordPress.

After a visitor leaves a comment, WordPress keeps their name and email in `comment_author_` cookies for a year, so every page would go to WordPress for them. While the cache of YS CACHE is in use and no other page cache is active, these cookies last 3 minutes instead, as with WP Rocket: the visitor still sees their comment awaiting moderation and then gets cached pages again. Change the lifetime in seconds with the `ys_cache_comment_cookie_lifetime` filter.

Tracking parameters do not change the page, so YS CACHE ignores them when it looks up a cached page, as WP Rocket does. The built-in list follows WP Rocket's list plus common ad platforms: every parameter starting with `utm_`, `hsa_`, `mtm_`, `pk_`, `sfmc_` or `trk_`, and names such as `fbclid`, `gclid`, `gbraid`, `wbraid`, `gad_source`, `msclkid`, `ttclid`, `twclid`, `li_fat_id`, `yclid`, `igshid`, `srsltid`, `mc_cid` and `_gl`. `openExternalBrowser` and `openInAppBrowser`, which tell the LINE app how to open a link, are on the list too. Add other names, one per line, under **Additional ignored query parameters**. A tracked visit is cached like any other: it receives the copy stored for the URL without those parameters. When there is no copy yet and the render can be stored, the early cache removes them before WordPress loads, so WordPress renders the clean URL and the render is stored for it. Empty segments, such as a bare `?` or a doubled `&`, are removed the same way. Requests that are never stored keep their parameters, so forms that read them still work: excluded paths, public form paths, addresses that end like a file, such as `.zip` or `.pdf`, the WooCommerce and YS CART cart, checkout and account pages, addresses with capital letters, and visitors with a cookie that keeps a render from being stored, such as a cookie consent choice (see [How pages are stored](#how-pages-are-stored)). Pages that turn out to be private only after WordPress loads, such as another page with a cart shortcode or a store whose prices vary by visitor location, still reach WordPress without them. The address bar keeps the parameters, so tracking scripts still read them in the browser. If such a request is redirected to another address on the site, for example by WordPress to add a trailing slash or by a translation plugin to the language of the browser, the parameters are added back to the redirect. Redirects to another host name, such as a language's own domain, stay as they are. A render is still not stored when the page prints a removed parameter that it read some other way, for example through code that saved the original address or reads the request with `filter_input()`. That covers the whole parameter, such as `utm_source=fb`, plain or URL-encoded; a form field or JSON value under the parameter's name; and an identifier anywhere in the page, such as an `fbclid` click ID or a Klaviyo `_kx` token. A campaign value on its own, such as a `utm_campaign` value that is also the page's slug, a domain such as `www.google.com`, or text with spaces does not block the write. While the early cache is off, the cache inside WordPress also gives a tracked visit the copy stored for the clean URL. It does not store the page when a tracked visit comes first, and pages on public form paths always reach WordPress with their parameters. Only add parameters that PHP never needs. Referral, coupon and currency links must reach WordPress.

Most sites have one correct form of each address, with or without the final slash, and WordPress redirects the other form, for example `/product/soap` to `/product/soap/`. Such a redirect normally loads all of WordPress. When the page itself is in the cache, the early cache sends the redirect instead: the same 301, to the same address, with the tracking parameters. Each time YS CACHE has stored a page, it asks WordPress about the other form, so a plugin that changes or cancels the redirect with the `redirect_canonical` filter still decides. It asks as the last step of the request, after the page has been sent, so nothing that such a filter prints or sends reaches the visitor. If the filter redirects by itself or ends the request, WordPress keeps answering the other form. The `wp_redirect` and `wp_redirect_status` filters do not run for a redirect that the early cache sends. Everything else goes to WordPress as before: a page that is not in the cache, an address with other parameters, a page whose language depends on the visitor, and visitors who do not receive cached pages. A redirect rule for the other form alone, such as `/product/soap` to a different page while `/product/soap/` still exists, does not apply while `/product/soap/` is in the cache. Write such a rule for both forms.

Some query parameters choose what the page shows. YS CACHE caches each value of these as its own page, like the cache query strings of WP Rocket. YS CART's `product`, `ys_ec_cat` and `ys_ec_page` are on the list while YS CART is active. Without YS CART, these names belong to other plugins, such as WooCommerce's `?product=` with plain permalinks, and such requests go to WordPress untouched, unless you list the name below; then it is cached like any other listed parameter. YS CART links a product or category with `?product=` or `?ys_ec_cat=` when its friendly links are turned off in YS CART, or when its slug has characters other than lowercase letters, digits, hyphens and underscores, such as Chinese characters. YS CACHE stores such a page only in the shapes YS CART itself links to, and only when the value points to existing content. `product` comes alone, with no other parameter, and with the value of a purchasable product as YS CART writes it in product links and previews. `ys_ec_cat` comes alone or with `ys_ec_page`, with the value of a reachable category as YS CART writes it in category links. Both are accepted on the YS CART shop page (when no shop page is set in YS CART, on the page with the shop shortcode, as YS CART links them), but not on a friendly product or category address, where YS CART uses the address itself. `ys_ec_page` must be the page that YS CART's pagination marks as current, page 1 included. Aliases, such as another letter case, a leading zero, a product number where YS CART links the slug, or `?product=` for a product that has a friendly address, are not stored. Neither is YS CART's rate-limit message, also under parameters you add. WooCommerce's `v` is on the list while WooCommerce's **Default customer location** is **Geolocate (with page caching support)**, as WP Rocket adds it. WooCommerce then redirects store pages without `?v=` to the same address with `?v=` and a short hash of the visitor's location, and renders a page only for the matching hash, so each value is the page for one location. Only the hash that WooCommerce computes for the visitor is stored: WooCommerce removes spaces, tags and percent-encoded characters before comparing, so it also accepts a hash with such characters added, and those addresses go to WordPress without being stored. Search engine crawlers receive these copies but never create one: WooCommerce does not locate a visitor whose browser name contains `bot`, `spider` or `crawl`, and leaves out the script that sends other visitors to their own location. A visitor whose browser already remembers another location, such as one who follows a link shared from another country, goes to WordPress, and WooCommerce redirects to the visitor's own location. WooCommerce's script would leave that visitor on the page, because it redirects only when the visitor's location differs from the remembered one. These stores are cached even when prices include tax for the visitor's location. When code on the site removes WooCommerce's redirect and prices include tax, pages without `?v=` are not stored, because the address does not tell which location the prices are for. Elsewhere in this guide, stores that change prices by the visitor's location do not include them. Preload cannot warm their pages: preload requests have no `?v=`, so WooCommerce redirects each of them, and the settings page lists them as redirects. Visitors fill the cache instead. Add other parameters, one per line, under **Query parameters cached separately**. A name has only lowercase letters, digits, hyphens and underscores, and must match the address exactly. Every value of an added parameter gets its own copy, so add only parameters with a limited set of values. Values are compared the way PHP reads them: `+` and `%20` are the same space, and percent-encoding is not case-sensitive. A spelling that percent-encodes the name, or letters, digits or `- . _ ~` in the value, as in `%63olor=red` or `?product=abc%2Dsoap`, receives the copy of the plain spelling when there is one. When there is no copy, it goes to WordPress unchanged and is not stored, because WordPress prints the requested address into the page, for example in TranslatePress language links. A request with the same parameter twice, with any other query parameter, or with more than 32 tracking parameters, goes to WordPress. Purging a path clears every value of that path.

YS CACHE stores a desktop and a phone copy of each page. It chooses between them with the same test as WordPress `wp_is_mobile()`, which some themes and plugins use to print different markup. `Sec-CH-UA-Mobile: ?1` means phone. Without that hint, a User-Agent containing `Mobile`, `Android`, `Silk/`, `Kindle`, `BlackBerry`, `Opera Mini` or `Opera Mobi` is a phone. When the YS TranslatePress Addons language suggestion is on, each suggested language also gets its own copy.

If your site is responsive and prints the same page for every device, turn on **Use one copy of each page for computers and phones** in **Cache settings → HTML cache**. Each page is then rendered and stored once instead of twice, which helps most on sites with thousands of pages. Phones get the version for computers: while YS CACHE renders a page for the shared copy, `wp_is_mobile()` returns false, also for plugins and themes that ask while they load. Requests that are not cached, such as the cart, checkout, REST and form submissions, still see the visitor's own device. The option is off by default, because some themes and plugins print different markup for phones. Changing it clears the cached pages.

#### Search results

Searches go to WordPress every time by default. When searching is slow on your site, for example in a store with thousands of products, turn on **Cache search results too** in **Cache settings → HTML cache**. The next visitor who searches for the same words then gets the result at once.

- It covers the WordPress search address (`?s=…`), with the product search of WooCommerce (`post_type`) and the search box of the Blocksy theme (`ct_post_type`), and the further pages of the results. A search with any other parameter, such as a filter or a sort order, goes to WordPress, and so does the `/search/words/` form of the address.
- Each set of words has its own copy for at most one hour, or for the cache lifetime when that is shorter.
- Results that show a product or post are cleared when it changes, like the [other pages that show it](#other-pages-that-show-the-content). Other results stay, also when the front page is cleared. New content can take up to an hour to appear in results that are already cached. **Purge entire site** clears all of them.
- Searches have their own space: at most 512 copies or 64 MB, and with a directory of your own (`YS_CACHE_STORAGE_ROOT`) 4,096 copies or 512 MB. Many different searches, for example from a bot, replace each other and never push pages out of the cache.
- Logged-in members, and visitors with a cookie that skips the cache, always search live. Search results are not preloaded and are not handed to a CDN or a server cache.

**Serve cached pages to shoppers with items in the cart** is on by default, as in WP Rocket: shoppers with items in the cart or a WooCommerce session receive cached pages, and WooCommerce cart fragments refresh the mini cart after the page loads. Cart, checkout and account pages are never cached, and pages rendered for these shoppers are never stored. Sites that saved their settings before this default keep their choice. Turn the option off when the theme shows cart-dependent prices, discounts or messages on catalog pages, or puts WooCommerce's own login or registration form on every page, as some account popups do. WooCommerce ties that form's security code to the shopper's session, so on a cached page the first submission by a shopper with a session silently fails and only the second one logs in; WP Rocket behaves the same. With the option off, shoppers with items in the cart or a WooCommerce session go to WordPress. WooCommerce keeps the session for about two days after the cart is emptied or an order is placed.

WooCommerce's cart fragments script asks the server for the mini cart on the first page of each browser tab (`?wc-ajax=get_refreshed_fragments`), which normally runs WordPress and WooCommerce in full. For a visitor with an empty cart the reply is normally the same for everyone, so YS CACHE stores it and serves it before WordPress loads. WP Rocket caches the same reply, but only after WordPress has started. Visitors with items in the cart or a WooCommerce session, a deny-listed cookie or a request from another origin get live fragments from WooCommerce, whatever the cart option says. A shopper who restarts the browser keeps only the session cookie, and the cart may still have items; the live reply shows them and restores WooCommerce's cart cookies. WP Rocket checks only the two cart cookies, so it sends such a shopper an empty mini cart. A reply is stored only when the cart is empty and the reply passes the same checks as a page, run on the fragments' HTML: it sets no cart, session or deny-listed cookie (nor one added with `ys_cache_personal_response_cookies`), prints no new cookie value and none of the visitor's own request values, varies by no request header except encoding and origin, and `ys_cache_allow_html` does not refuse that HTML. The request must carry only what the cart fragments script sends, and the render runs without the visitor's `Referer`. Stores that change prices or currency by the visitor's location, sites where a plugin gives each guest a nonce of their own, and sites that exclude the home page keep live fragments, as their pages do. Stored fragments get the same lifetime as the home page, counted from when they are stored, under the same **Shorter HTML lifetime by path** rule and nonce limit. The home page's fragments are stored per device, and clearing the home page or the whole site clears them. TranslatePress language homes such as `/en/` keep live fragments, because TranslatePress finishes their replies in its own output buffer; with a subdirectory for the default language too, no fragments are cached. With Polylang, fragments on the site's own domain are cached when that address always shows one language: the language is set by the directory or subdomain in the URL and the default language has no prefix or subdomain of its own, or each language has its own domain. When the language is set from the content, or the default language also has a prefix or subdomain, Polylang picks the reply's language from the visitor's cookie or browser, so fragments stay live. They also stay live with Weglot or Linguise, which choose the language of the reply from the page the visitor is on.

The session cookie of YS CART does not say whether the cart has items, so a visitor who opened the cart once used to reach WordPress on every page. YS CACHE now checks the cart with YS CART's read-only lookup when WordPress starts rendering a page, in REST responses and before redirects. While the cart is empty, it sets `ys_cache_empty_cart`, a value derived from that session that does not contain the session itself, and the early cache serves the visitor cached pages. As soon as the cart has items or the session changes, YS CACHE removes the cookie. It also removes the cookie while the early cache is off, or when YS CART runs without its read-only lookup. The visitor then reaches WordPress again, so the header cart count is rendered fresh. The first of those WordPress responses after a session appears sets the cookie. A session created while a page renders, for example by a cart icon in the header, gets it in the same response when the page is rendered for the early cache, which holds the page back until it is complete. On other pages, such as the cart page, it comes with the next page. Only an answer to a page view or another read sets the cookie. An answer to a request that can change the cart, such as removing the last product, never does, because another change may be on its way at the same moment; the next page then renders in WordPress and sets it. The cookie lasts one hour, and then one more page renders in WordPress. So if an answer gets lost, for example because the visitor leaves right after adding a product, the header cart shows the old count for an hour at most. Carts of other YS CART scopes (`ys_ec_session_<scope>`) still go to WordPress. A forged cookie only changes what its sender sees. To send every visitor with a YS CART session to WordPress as before, add `ys_ec_session` under **Exclusions → Cookie**.

**Shoppers with items in the cart (YS CART 3.0.7 or later).** With **Serve cached pages to YS CART shoppers with items in the cart** on, these visitors get cached pages too. The setting is off by default. YS CART prints the number of items in the browser from its own cookie, `ys_ec_cart_mark`, and loads the cart when the visitor opens it. When YS CACHE stores a page, it asks YS CART whether shoppers may get cached pages (the `ys_ec_page_cache_cart_visitors` filter, with one answer for the whole site) and checks that the page contains the script that prints the number. A copy that lacks either one goes to other visitors only, and shoppers reach WordPress as before. So does a shopper whose mark is missing or incomplete. Pages rendered for shoppers are never stored. Do not let another plugin delay, defer or combine the script in the `<head>` that contains `ysEcCartPage`: when it runs later, the number appears late, and when it moves to another file, shoppers no longer get cached pages. Leave the setting off if the theme or another plugin shows cart-dependent prices or messages on other pages.

YS CART notes in PHP where a visitor came from and stores it with the order. YS CART 3.0.6 and later also note it in the browser, so orders keep their source when the visitor entered through a cached page. When a visit fills the cache, YS CACHE removes the campaign parameters before WordPress loads, but still hands them to YS CART. Before 3.0.6, YS CART notes nothing when the early cache answers a visit, as with other caches that answer before WordPress, so an order that came from an ad can be recorded as a direct visit. Analytics scripts in the browser are not affected.

Requests with `Authorization`, `X-WP-Nonce`, an AJAX `X-Requested-With: XMLHttpRequest` header, `Origin`, `Range`, a request body or a language override header go to WordPress. [Translation plugins](#translation-plugins) lists two language headers that get their own copy. Reloads, `Cache-Control: no-cache` and `Pragma` request headers, and conditional requests can be served from the cache.

Proxy headers that describe the request must agree with the site's hostname, HTTPS and port before a render is stored. These are `X-Forwarded-Host`, `X-Host`, `X-Original-Host`, `X-HTTP-Host-Override`, `X-Forwarded-Proto`, `X-Forwarded-Scheme`, `X-Scheme`, `X-Url-Scheme`, `X-Forwarded-Ssl`, `Front-End-Https`, `X-Forwarded-Port`, and the `host` and `proto` parts of `Forwarded`. A request whose headers disagree still receives the cached copy, but its render is never stored. The exception is a forwarded host that is a TranslatePress Multiple Domains language domain: WordPress renders that language, so the request goes to WordPress. A theme or plugin that trusts those headers could otherwise print another host or `http` links into the shared copy.

### How pages are stored

YS CACHE stores a page only from a clean WordPress render or a preload request. The request is a `GET` on the site's HTTPS hostname, from a visitor who is not logged in. Its query string, if any, has only parameters cached separately; the early cache has already removed tracking parameters. It has no deny-listed cookie. A PHP session cookie such as `PHPSESSID`, which PixelYourSite sets on a request that is not cached, such as a search, is accepted as WP Rocket accepts it, but the render is stored only when nothing opens that session while the page renders: the render that fills the cache already asks PixelYourSite not to open it, and if another plugin opens the visitor's session, even read-only, the render is not stored. Its other cookies can only be these, because none of them changes the page:

- Analytics and advertising cookies: `_ga`, `_gid`, `_gat`, `_gcl_`, `_fbp`, `_fbc`, `_clck`, `_clsk`, `_uet`, `_pin_`, `sbjs_`, TikTok's `_ttp`, `_tt_enable_cookie`, `ttcsid` and `ttclid`, LINE Tag's `__lt__`, and PixelYourSite cookies such as `pys_` and `pbid`
- `ys_ec_src_attr`, where YS CART keeps the source of an order until checkout
- WooCommerce's `woocommerce_geo_hash`, which only WooCommerce's geolocation script reads
- The cookies in which translation plugins remember the visitor's language or an earlier redirect: Polylang's `pll_language`, `linguise_lang`, Weglot's `WG_CHOOSE_ORIGINAL`, GTranslate's `gt_auto_switch` and `conveythis-autoredirected`
- Visitor numbers that third-party scripts set in the browser: WiserReview's `WR_UNQ_VID` and `WR_ACT_ARR`, Brevo's `sib_cuid`, WPForms' `_wpfuuid` and Advanced WC Analytics' `awca_ga4_session_id`. Only these exact names count. Brevo's PHP reads `email_id`, `session_id` and `tracking_email`, so a visitor who has one of those does not fill the cache.
- The recently viewed products of WooCommerce (`woocommerce_recently_viewed`, which JetWooBuilder and Blocksy also use) and of Smart Search for WooCommerce (`se-recently-viewed-products`). Only these exact names count. PHP reads these lists and may print them, so YS CACHE hides them from `parse_request` on while a page that may be stored renders: the copy is the page that a new visitor would get. Plugins see the lists again only during `template_redirect` on a single product page, where the plugins named here add the product to the visitor's own list. A plugin that adds the product at another time sees no list and starts a new one. If a plugin read a list of two or more products even earlier and prints the numbers, YS CACHE recognizes them, in the same or the reverse order and in any notation, such as `16,15`, `["16","15"]` or `ids=16%7C15` in an address, and does not store the page. It cannot recognize a single product number, which looks like the other numbers in a page, or a list printed as product cards, where the numbers are far apart. For a plugin that prints either, return `false` from the `ys_cache_allow_html` filter. Pages that are never stored, such as the account page, show the visitor's own list as before. A page that is refused only when it is finished, for example because a plugin sends a private cache header from the template, shows an empty list.
- Names added with the `ys_cache_writer_cookie_prefixes` filter. A deny-listed cookie, such as the session of YS CART, is refused even then: the page shows what that visitor has in the cart

A request whose `Accept` or `Content-Type` header names JSON or XML can receive the cached copy, but its render is never stored. Browsers do not open pages that way, WordPress treats it as a request for data, and some plugins then leave the page unfinished: Weglot, for example, may not translate it. A page that sends `Vary: Accept` or `Vary: Content-Type` answers such requests in another format, for example the author and post pages of the ActivityPub plugin, which give Mastodon JSON. For such a page, these requests go to WordPress instead of receiving the cached copy.

The early cache caches first and excludes second. The response must be a complete `200` HTML page with an empty cart, no WooCommerce notice, and no private or `no-store` cache header from another plugin. Forms, login popups and WordPress guest nonces are cached like any other markup: a guest nonce is the same for every visitor, and each copy expires within half the nonce lifetime. Cookies set while rendering, such as a PHP session or an empty WooCommerce or YS CART session, go only to the visitor who triggered the render; the shared copy never carries a cookie. A render that may be stored runs without the visitor's `Referer`, like a preload render, so forms such as WPForms do not print where that visitor came from. It also runs without `X-Requested-With`, which the in-app browsers of LINE and Facebook on Android send, because iubenda does not block scripts when it sees that header. For such a render, PHP sessions are opened without the fixed no-cache headers of `session.cache_limiter`, so only a private or `no-store` header that a plugin sends itself blocks the write. Other headers that block it include a `Vary` for anything except encoding and the type of request, a content type other than HTML, `Content-Disposition` and a Content Security Policy with a nonce. A connected Jetpack sends `Vary: accept, content-type` on every page, and the ActivityPub plugin sends `Vary: Accept`. The early cache only stores what a browser receives for an ordinary page request, and does not send that copy to requests for JSON or XML, so these pages are stored, and hits send `Vary: Accept-Encoding`. Server caches, LiteSpeed and CDNs do not receive these pages, because they do not always keep a separate copy for each `Accept` header. When a CDN caches the HTML, the early cache is off and the local cache stores them instead; on sites where Nginx, YS CLOUD or LiteSpeed caches the HTML, YS CACHE keeps no HTML of its own, so these pages are not cached there. Headers such as `Server-Timing`, `Link` or a plugin's own `ETag` make no difference, also when they are sent while the page renders, and hits do not repeat them. A header that a plugin sends twice with the same value is stored once, but two different values of one header block the write. A page is not stored when an inline script or style carries a nonce, or when a `<meta>` tag declares a Content Security Policy with a nonce, because that nonce belongs to one response. A fixed `nonce` attribute on an external script, such as the one in the embed code of Facebook's Page plugin, does nothing without such a policy, so it does not block the write. A response that can never be stored is marked `X-YS-Cache: BYPASS`. A response that could not be written only this time, for example because the page was cleared while it rendered, stays `MISS`, and the next visit stores it.

The copy is the page as visitors receive it, after other plugins have finished changing the HTML: consent plugins that block tracking scripts, translation plugins, Autoptimize, and plugins that rewrite image, CDN or https addresses. A theme or plugin that sends the top of the page early, with `flush()` or `ob_flush()`, does not keep the page out of the cache. A page is not stored when `wp_die()` ran while it rendered, when another plugin replaces the output buffer that YS CACHE opens before WordPress loads with its own, or when its HTML is larger than 2 MB. Visitors still receive such pages as usual.

YS CACHE opens that buffer only for addresses it may store. PHP collects a file that code sends in one piece, for example with `readfile()`, in the buffer first, so a large file needs several times its size in memory, and the download fails when the memory limit is too low. Addresses that end like a file, such as `.zip` or `.pdf`, and excluded paths never get the buffer, and they keep their tracking parameters, so YS CACHE needs no buffer to add them back to redirects. If the site sends large files through PHP from an address that looks like a page, add that path under **Exclusions**.

Some plugins leave something out when a crawler opens the page, and some also for IP addresses that the site owner has blocked. With automatic translation on, TranslatePress by default does not translate new text for crawlers (**Block Crawlers**). iubenda does not block tracking scripts for them. Cookie Notice can leave out its notice, and PixelYourSite and Advanced Ads can leave out tracking code or ads. Such a page is not stored, so other visitors never receive it. The next visitor or preload fills the cache, and crawlers receive that copy from then on. Visitors at an IP address that is blocked in PixelYourSite or Advanced Ads receive stored pages like everyone else, with the tracking code or ads in them.

While Password Protected, LightStart, Maintenance, Minimal Coming Soon or WP Maintenance keeps the site closed, some requests still get the normal page: those from an IP address on the plugin's list, and those from search engines if the plugin lets them in. Such a page is not stored, so it does not become visible to everyone. Addresses that the plugin leaves open to all visitors are cached as usual.

A render is not stored when it carries one visitor's state: a cookie for a login, a cart with items, a currency, a language or a wishlist, a name listed in **Cookie exclusions** or added with the `ys_cache_personal_response_cookies` filter, or any new cookie whose value is printed in the page. The page must also not print the visitor's own request values: a cookie value such as `_ga` or `_fbc` filled in by a form smart tag, the visitor's IP address in an attribute or as text, or a value kept in the PHP session, such as a CSRF token. Private, loopback and link-local addresses such as `192.168.1.1` belong to proxies and local networks, not to visitors, so a page that prints one is still stored. Neither does a cookie count that holds only the address of the page itself, which some tracking and login plugins set on every page: that value is the same for every visitor. The address of another page does count, because it tells where that visitor came from. An IPv4 visitor written as `::ffff:198.51.100.23` counts as that IPv4 address. The same page is then stored from a render without those values, such as a preload. A WooCommerce session created during the render also blocks the write when the page contains a `woocommerce-…-nonce` field or a Store API `Cart-Token`, because both belong to that session. YS CART guest tokens, PixelYourSite customer data and JetFormBuilder CSRF tokens block the write too. 404 pages, feeds, previews, password-protected content, and cart, checkout and account pages are never stored, and searches only when [**Cache search results too**](#search-results) is on. Every visitor can read the shared copy, but no visitor's state is written into it.

These checks look for the visitor's own values in the page, so they have limits. They compare values of 12 characters or more, and email addresses of 6 or more. Shorter values, such as a first name kept in a session, and values the page transforms are not detected. Requests that carry another session or unknown cookie never store a page, but they can read existing public copies. A plugin that looks up visitor data by the PHP session cookie without opening a PHP session is not detected; add its pages under **Exclusions**. Adding `PHPSESSID` under **Exclusions → Cookie** works too, but every visitor with that cookie then goes to WordPress. PixelYourSite sets it once a visitor sends a request that is not cached, such as a search, sorting or filtering, adding to the cart or a form, and from then on every page that visitor opens goes to WordPress. Use it only when you cannot tell which pages the plugin personalises. A membership or login plugin that shows a member's state from its own session cookie needs that cookie under **Exclusions → Cookie**. A plugin that personalises pages for anonymous visitors must send `Cache-Control: private` or `no-store`, or have its pages excluded. WooCommerce itself marks every mini cart fragments reply private and `no-store`, so those headers do not keep fragments out of the cache: exclude the home page, or refuse the reply with `ys_cache_allow_html`.

Callbacks of `ys_cache_allow_html` and `ys_cache_personal_response_cookies` run inside an output buffer, while PHP sends the finished page. PHP does not allow a new output buffer at that point, so a callback must not call `ob_start()` or functions that use it, such as `do_shortcode()` or `wp_nav_menu()` when a shortcode or menu plugin does; the visitor would receive an empty page. When a callback throws an exception, the page is delivered as usual and not stored, and the error is written to the PHP error log.

Copies stay outside the web root, compressed with gzip. Each hit checks the copy's integrity hash and replays the compatible security headers of the original response.

The early cache holds about 8,000 copies per site, and at most 1 GB. With a directory of your own (`YS_CACHE_STORAGE_ROOT`), it holds about 65,000 copies and at most 8 GB, because the server's temporary directory is often kept in memory. Each page has one copy for computers and one for phones, unless both share a copy. Every translated address, every separately cached query parameter value and every language that Linguise or GTranslate fetches adds more. When there is no room left, a new copy replaces the oldest ones: pages that are rarely visited are then rendered more often. The early cache also remembers which pages were purged one by one. When more than about 10,000 different addresses are purged within half a day, for example by an import that updates every product, it starts over and all pages are rendered again. A larger import starts it over once for about every 10,000 addresses. With a directory of your own the number is about 50,000. The list under **Automatic purge** then says that too many pages were purged one by one.

### Lifetime

Each copy expires after the cache lifetime or a shorter path lifetime under **Exclusions**, and no copy lasts longer than 12 hours. Cached pages contain WordPress nonces for guests, for example in add-to-cart, AJAX search and REST requests. WordPress accepts a nonce during the half of `nonce_life` in which it was created and during the next half. With the default one-day `nonce_life`, any page younger than 12 hours still carries valid nonces.

YS CACHE caps each copy at half of `nonce_life` minus five minutes, which is 42,900 seconds by default. A site that shortens `nonce_life` gets a shorter cap. The lifetime setting accepts up to 43,200 seconds, and the default is 28,800 seconds. Preload or the next clean visit refills expired copies.

Code can also shorten the lifetime of a single nonce action. YS CACHE notes each nonce that is created while a page renders and shortens the copies of that page only. When a visitor receives a copy, its nonces stay valid for at least five more minutes, or for half of their lifetime if that is shorter. Half of the lifetime is also what WordPress guarantees for a page that is not cached. A page is not stored when the lifetime is not a positive number. The local WordPress cache, delegated server caches, LiteSpeed and CDNs store such a page until the current half of the nonce lifetime ends.

The `nonce_life` filter is code, not a cache setting. Clear the site cache after you add or change it, so that pages stored under the old lifetime are rendered again.

### Preload

With **Preload public pages (desktop and phone)** on, WordPress Cron renders public pages in the background, so visitors rarely meet an empty cache. Preload covers the front page, the WooCommerce and YS CART shop pages, the blog page, and published pages other than cart, checkout, account, private YS CART pages and excluded paths. It also covers non-empty terms of every public taxonomy, YS CART categories, published WooCommerce and YS CART products, and every published post and public custom post type. Layout blocks and templates that themes and page builders register as public types have no page of their own and are left out. YS CART products come from its product sitemap, the same canonical URLs search engines see. Under **Preload these pages**, uncheck the kinds of pages that preload should leave alone, such as posts or tags on a large blog: the front page, the shop page, the posts page, pages, posts, WooCommerce products and product categories (with WooCommerce brands, when the site has them), YS CART products and categories, other categories, tags, other content types and other pages listed in sitemaps. Unchecked pages are still cached when a visitor opens them, but preload does not render them, not even after a purge. With TranslatePress, each address is followed by its translated addresses. When every published language has an address of its own, as with a subdirectory for the default language too, the plain address only redirects to them and is left out. TranslatePress's **Do not translate certain paths** setting changes this: a page it leaves untranslated is listed at its plain address alone, because its address in every language redirects there, and with **Translate Only Certain Paths** a translated page keeps its plain address as well. With Polylang, content in every language is listed, including the front page of each language. Beyond 2,000 URLs, the list keeps the front page, pages, categories and products first, then the newest posts, then tags, and other pages listed in sitemaps come last. YS CART products and categories linked with `?product=` or `?ys_ec_cat=` are preloaded like other pages. Addresses with any other query string cannot be served early, so preload skips them, and the settings page shows how many there are with an example. Adjust the list with the `ys_cache_preload_paths` filter. Preload requests each URL once as a desktop and once as a phone. Both User-Agents end in `YSCachePreload/1`. The requests carry no cookies and a signed `X-YS-Cache-Preload` header, so they always reach WordPress.

The job runs every minute. It sends one request at a time for up to 40 seconds per run, renders at most **Pages per minute** pages per run, and waits **Seconds between requests** before each request after the first, also between the desktop and phone requests of a page, as WP Rocket does. The defaults match WP Rocket: at most 45 pages a minute and 0.5 seconds between requests. Because every page takes two requests (one when computers and phones share a copy) and a run lasts at most 40 seconds, the pause and the server's rendering time set the real pace: with 0.5 seconds a run renders about 40 pages at most even when rendering takes no time, and fewer on a slower server. To preload faster, lower the pause; on a small or busy server, lower the pages or raise the pause. Saving only the preload settings keeps the cached pages and queues a full preload, which renders only stale pages. Pages that are still fresh need no request and do not count. It skips pages whose copy is still fresh: with a 10-hour lifetime, a copy is renewed once it has less than 90 minutes left. A run stops early when two responses take longer than 10 seconds, a request cannot connect, or the server answers with a status such as 403, 429 or 503. Preload also follows the average response time, as WP Rocket does: while pages take more than 2 seconds on average, a run renders at most about two thirds of **Pages per minute** at 5 seconds and one ninth at 10 seconds or more, but at least 5 pages. The 40 seconds stay the same: a run sends one request at a time, so slow pages never keep more than one PHP process busy with rendering. A run also stops when PHP has used 90% of its memory limit. Each page gets up to two attempts per device. A page that fails on both devices is skipped by refresh passes for 6 hours. Clearing the whole cache checks these pages again, after all other pages, so a redirect that covered the whole site does not hold up preload once it ends. The exception is a store whose default customer location is **Geolocate (with page caching support)**, where each address would only redirect again. A plugin update also clears that record, so fixed pages are retried right away. Redirects and missing pages are not errors: they are skipped at once, and the settings page lists the five most recent with the address they redirect to. Saving the settings, turning preload on and site-wide purges queue every URL. After a site-wide purge, preload starts again from the front page, because every page must be rendered again; only pages that were cleared on their own since the last full preload come before it. A targeted purge queues only the cleared URLs, together with the parameter addresses of those paths from the last full pass, such as YS CART `?product=` pages on a cleared shop page. A refresh pass runs every half lifetime, between 5 minutes and 1 hour, so copies are renewed before they expire. **Cache settings → HTML cache** shows the queue, the last run, the last error and the stored copies. After each full pass, it also shows how many of the preload addresses actually have a desktop and a phone copy, because an empty queue does not mean that every address is cached. Pagination and addresses with other query strings are not on the preload list. Date and author archives are on it only when a sitemap lists them.

Pages that visitors open and that are stored in the early cache, but that are not on the list, such as the second page of a category, are remembered. Full preloads render them after the listed pages, so after a site-wide purge they come back without waiting for a visitor. YS CACHE keeps the 1,000 addresses that visitors opened most recently within the last 30 days, forgets an address once it redirects or no longer exists, and never records preload's own requests. Excluded paths, unchecked kinds of pages and pages marked **Do not cache this page** are left out. The settings page shows how many addresses it has learned and the average response time.

**Other pages listed in sitemaps** adds what the site's XML sitemaps list beyond the kinds above, such as author archives or pages that a plugin adds, as WP Rocket's sitemap-based preload does. These pages come last in the list. YS CACHE reads the sitemaps named by `Sitemap:` lines in robots.txt and the WordPress core sitemap. Without either, it uses the first of `sitemap_index.xml`, `sitemap.xml`, `sitemaps.xml` and `wp-sitemap.xml` under the site address that exists. Change the list with the `ys_cache_preload_sitemaps` filter. Child sitemaps of content that preload already lists, such as `post-sitemap.xml` or `wp-sitemap-posts-page-1.xml`, are not downloaded, and only addresses on the site's own host under the site address count. Addresses of common files that are not web pages, such as `/locations.kml` from a local SEO plugin, documents, images, audio, video, archives and installers, are left out. Preload requests keep at most 8 MB of each response, so a large file that a sitemap still lists cannot use up the memory of WP-Cron. RSS, Atom and plain-text sitemaps, which the sitemap protocol also allows, are read without an error: RSS and Atom files list recent content that the kinds above already cover, so they add nothing, and a plain-text sitemap lists one address per line. Only full preloads in WP-Cron or WP-CLI read the sitemaps, at most every 12 hours, or every hour after an error. Saving the settings makes the next full preload read them again. One read downloads at most 50 files of up to 10 MB each, checks at most 20,000 addresses and stops after 20 seconds. The settings page shows when the sitemaps were last read and how many pages they add under the current exclusion rules, or the first sitemap that could not be read. These pages come last and share the 2,000-address limit with everything above, translations included: when the last full preload filled it, the settings page also says how many of them were actually preloaded.

**Do not preload these pages** takes paths that preload leaves alone, one per line, like **Exclude URLs** under WP Rocket's **Preload Cache**. `*` matches any characters and `/path/*` also covers `/path`. Rules copied from WP Rocket are converted when saved, the way WP Rocket reads them: `/path/(.*)` becomes `/path/*/` when permalinks end with a slash, so `/path/` itself is still preloaded, as in WP Rocket, and addresses under it without a trailing slash, such as `/path/page.html`, are left out, as WP Rocket leaves them out. `/path/?(.*)`, where `?` makes the slash optional, becomes `/path*/` and also covers `/path` and `/pathway/`, as in WP Rocket. A trailing `/?` is dropped, so `/blog/?$` becomes `/blog`. Full addresses keep only their path, also after `^`. Rules with a query string, such as `/?s=(.*)`, are removed, because preload matches paths only and such a rule never matches a page. A line that starts with `regex:` is a regular expression for the whole path, as in **Exclusions**. Rules with other syntax, such as a regular expression without `regex:` or an address that starts with `//`, are kept but match no page. A rule whose `<` the next save would strip as an HTML tag, such as `/blog/(.*)<`, is removed instead: stripping it would widen the rule, or remove the rules after it. Saving the settings reports all of them. The import from WP Rocket converts these rules the same way, and other regular expressions become `regex:` rules. It lists the ones that match no page or the whole site, the ones that take too long to compare, and the ones that did not fit within the 48,000-byte limit of the field, each with its own reason. These pages are still cached when a visitor opens them. Paths excluded from the cache are never preloaded anyway.

Early hits end before WordPress can start WP-Cron. When most visits are cached, trigger `wp-cron.php` from a server cron job every minute. When the site address in WordPress is http and a proxy serves the site over HTTPS, the cron job must request `https://…/wp-cron.php`: a request over http:// cannot preload. The server must also reach the site's canonical HTTPS hostname. Preload does not have to wait for WP-Cron, as with FlyingPress. When someone who can edit content clears pages, saves the settings or presses **Preload now**, a signed background request to `admin-ajax.php` starts a run right away, at most every 30 seconds. Visitors and logged-in customers never send it. When a run ends with work left after using its time or page limit, it starts the next one the same way, no sooner than a minute after it began, so **Pages per minute** still holds. It leaves the next run to WP-Cron only when WP-Cron keeps up: it has started preload three times in a row, at most 150 seconds apart. When pages take more than 10 seconds on average, the rest waits for WP-Cron. A server cron job that runs `wp cron event run` counts as WP-Cron, and its runs start the next one the same way; a run started with `wp ys-cache preload` does not. Only one such request waits at a time, which keeps one PHP process busy, and a run that starts while it waits moves its start to a minute after that run. After 120 such runs in a row, the rest waits for WP-Cron. YS CACHE also runs its own late jobs from such a request, at most once a minute. Jobs that a change leaves behind, such as clearing the other pages that show an item or retrying a CDN purge, run when any request reaches WordPress, for example a cleared page that a visitor opens. Recurring jobs, preload included, run while someone is logged in and uses the admin area. A job counts as late after a minute, or after 10 seconds when `DISABLE_WP_CRON` is set, because the server cron job may run only every 15 minutes. It takes the WP-Cron lock, so it never runs at the same time as `wp-cron.php`, and it does not run the WP-Cron jobs of other plugins. A preload run in WP-Cron takes up to 40 seconds: jobs of other plugins that are due at the same time wait for it, and jobs that are scheduled meanwhile, such as an article that an editor schedules, are kept. All of this needs the server to reach its own site, so a server cron job is still the most reliable. Turn it off with `define( 'YS_CACHE_CATCHUP', false );` in `wp-config.php` or with the `ys_cache_catchup_enabled` filter. The `ys_cache_preload_start_wait` filter shortens the minute between runs to 0 to 60 seconds. The queue status on the settings page refreshes every 15 seconds while the tab is visible. The settings page and **Tools → Site Health** warn when the preload or another background job has waited for WP-Cron for more than 10 minutes, or an hour when `DISABLE_WP_CRON` is set, for example when no server cron job calls `wp-cron.php`.

### Prefetch links on hover

With **Prefetch links on hover** on and the early cache running, the browser fetches a page when the pointer rests on its link or the link is pressed, so a cached page is usually complete before the click, as with WP Rocket's **Preload links**. Browsers that support speculation rules, such as Chrome and Edge, use WordPress speculative loading, which YS CACHE switches to `prefetch` with `moderate` eagerness (about 200 ms of hovering). A mode or eagerness that another plugin or custom code chooses, such as `prerender` or `conservative`, is kept. Other browsers that support `<link rel="prefetch">`, such as Firefox, and WordPress before 6.8 get a small script in the footer instead. It prefetches after 100 ms of hovering, at most three links a second, or at once when a link is pressed or touched, and stays off with data saver or on a 2G connection. Safari supports neither and opens links as usual.

Both ways skip links to other sites, links with a query string, `rel="nofollow"` and `.no-prefetch` links, the paths WordPress excludes (`wp-admin`, `wp-*.php`, uploads, plugins and themes) and paths added through the `wp_speculation_rules_href_exclude_paths` filter. YS CACHE adds WooCommerce and YS CART cart, checkout and account pages, the login page, the first 30 paths excluded from the cache, feeds such as `/feed/` and `/category/news/feed/` and affiliate redirects under `/refer/`, `/go/`, `/recommend/` and `/recommends/`. The script also skips links to other files. Logged-in users get neither, and when a site turns speculative loading off, the script stays off too. Stores that change prices or currency by the visitor's location and sites where a plugin gives each guest a nonce of their own are never cached, so they keep the WordPress default and get no script. Stores whose default customer location is **Geolocate (with page caching support)** keep it too: links on their pages have no `?v=`, so every prefetch would first get WooCommerce's redirect, which cannot be cached, and once WooCommerce's script adds `?v=` to the links, they have a query string. Prefetch requests are served from the early cache like normal visits.

### Purges and refills

Saving a product or post clears these pages:

- Its URL and its previous URL, including the URL before a category, date or author change when the permalink contains the category, the date or the author, and the URL and archives of its old post type after a post type change. Code that changes the type with `set_post_type()` skips the save hooks, so none of the pages in this list are cleared: afterwards clear the old and new addresses, the archives and category pages of both post types and the front page, or clear the whole cache. `wp_update_post()` with a new `post_type` goes through the save hooks and clears them.
- The front page and the shop or blog page
- Its public categories and their parent categories
- Its author and date archives, including those of its old author or old date after an author or date change
- The previous and next posts or products, whose previous and next links show it. They are cleared when it is published, unpublished, trashed or deleted, when its date, menu order, post type, category, product category or Polylang language changes, when its title, address, parent, password or featured image changes, and when the file of its featured image is replaced, edited or deleted, but not when only missing sizes of that image are created (see below). YS CACHE finds them the way WordPress does for visitors: published items of the same type in date order, and within each of its categories (posts) or product categories (products), in the language of the content with Polylang. It clears the neighbours from before and after the change, after the item's own pages. Editing only the text, the price, the SEO settings or the inventory clears no neighbours. Only posts and products are included by default. The `ys_cache_purge_adjacent` filter turns this on or off for an item, for example for pages or a custom post type whose template shows previous and next links. The `ys_cache_adjacent_taxonomies` filter sets the taxonomies per post type, for example `post_tag` for a theme such as OceanWP that links the previous and next post with the same tag, or none for a theme that links by date only.
- The TranslatePress versions of these URLs. With Polylang, the front page, the shop or blog page and the archives are those in the language of the content, or in every language when the content has none. The other published translations of the post are cleared too. Moving a post to another Polylang language also clears its pages in the old language.
- The grouped products that contain the product, because a grouped product's page lists the name, price and stock of each product in it, and its price range comes from them

Weglot and ConveyThis keep the translated addresses of a page in their own service, where WordPress cannot look them up. With either plugin, a content change therefore clears the whole site. WooCommerce inventory changes still clear only the pages below, so translated copies show the old stock until they expire.

Other pages that show or link to the content, for example related posts or products and a list of recent posts in a sidebar, are cleared a little later: see [Other pages that show the content](#other-pages-that-show-the-content). That includes previous and next links that already point to the item. A page whose previous or next link should start to point to the item, for example once it is published, is cleared only as described above. Neighbours that a theme or plugin chooses another way show the new link when they expire, for example:

- Storefront skipping hidden products, and out-of-stock products when the store hides them, or wrapping around from the last product to the first
- an order that Post Types Order applies on the front end only
- taxonomies other than categories and product categories, unless the filter adds them
- categories that a theme excludes by passing them to its previous and next link functions. Categories excluded with the `get_previous_post_excluded_terms` and `get_next_post_excluded_terms` filters are followed.
- membership plugins that hide restricted posts from these links depending on who is logged in, such as Ultimate Member
- dates and orders that Polylang copies to the translations of a post: the previous and next posts and the old address of the translations are not cleared
- languages of multilingual plugins other than Polylang and TranslatePress

A request that changes many items at once clears only some of their neighbours. It starts with the neighbours of unpublished, trashed and deleted items, then those of the other changed items. Within each of these groups it clears, in this order:

1. for each post type and language, the item just before the earliest changed item and the item just after the latest one, in date order
2. then, taking turns, the other neighbours in date order and the neighbours within a category or product category. Those within a category start with the item just before the earliest changed item and the item just after the latest one in each category. The others follow the order in which the items were changed

When the changed items are picked here and there, not in a run, the two kinds of neighbours share the limit about equally, so some pages of each kind keep their old links. That includes the product pages of themes that link only to the previous and next item in the same category, such as Storefront and OceanWP. Neighbours left out that link to an item whose title, address or publish status changed are cleared a little later, like the other pages that show it. The rest show the change when their own copies expire. To update such a page at once, open it and use **Purge cache** › **Purge this page** in the toolbar.

Changes that affect only one page clear that page, such as variations, product images, prices, thumbnails (a new featured image also clears the previous and next posts or products listed above), the SEO title, description, robots, canonical and social sharing settings of Rank Math or Yoast SEO, and approved comments. WooCommerce saves through the REST API or CSV import clear the product the same way. Inventory changes clear the product and the grouped products that contain it. When availability changes, they also clear the shop, the product's archives in every public product taxonomy (categories, tags, brands and attributes, with their parent terms) and the front page. Replacing, editing or deleting a media file, or changing its title, caption or description, also clears the products, posts and category archives that use it as a featured image, gallery image or category thumbnail, and for a featured image also the previous and next posts or products of those products and posts. When a page shows an image at a size it does not have yet, WooCommerce and some image plugins create the size at that moment. This clears no pages, because the files that the cached pages use are still there. When WooCommerce regenerates the shop thumbnails in the background, for example after the image sizes change, the pages that use the image are cleared, but not their previous and next posts or products. Changing a category's thumbnail or WooCommerce display type clears the category and its parents, the shop and the front page, and Rank Math's SEO settings of a category clear its archive.

Clearing a URL also clears its `/page/N/` pagination, comment pages, post pages such as `/2/`, both device copies and any letter-case variants of the address. Pages that a plugin adds below an archive address, such as filter pages like `/product-category/soap/filter/red/`, are cached under their own address and are not cleared with the archive, so they can list an unpublished or sold-out product until they expire. List such paths under **Shorter HTML lifetime by path**, or exclude them. Addresses that differ from the real permalink only by letter case are never stored as separate copies. Neither are other spellings that WordPress resolves to the same content: invisible characters, dashes or accented letters in a category or YS CART slug, a category under the wrong parent, a category archive address that also carries a value of another taxonomy that does not exist or sits under the wrong parent (the archive of both existing categories is cached), a post address with a category the post does not have (the permalink itself is cached, even when it carries the default category of a post without one, as Custom Post Type Permalinks generates), an author the post does not have or a date without its leading zero, also for custom post types, a numeric permalink with a leading zero such as `/archives/01`, a category or custom post type slug, post ID or date of zero, which WordPress treats as missing and answers with the front page or a parent archive, such as `/category/anything/0/`, `/archives/000/`, `/0000/` or `/2026/00/`, the static front page opened by its own slug, such as `/home/page/2/` (a language front page that a multilingual plugin links by its slug, such as Polylang's `/en/home-en/`, is its own address and is cached), other addresses that show the front page because WordPress ignored everything but a page number, such as text that a rewrite rule captures into a variable WordPress does not accept (the core `wp-register.php` rule, a post type that is not public) or a plugin route variable of zero such as WooCommerce's `/wc-api/v10/`, also when the WooCommerce shop page is the front page, an author archive for a name that does not exist, which WordPress shows when some posts were saved without an author (guest author pages of plugins such as WP Post Author are cached), a category address that a plugin answers with another kind of content, such as an Elementor landing page, an address that a plugin resolves without any rewrite rule, such as Rank Math's product base removal, unless it is the content's own address, an address under the rewrite rule of a post type that is not public, where WordPress drops the post type and shows another post or page, such as `/custom-css-js/hello-world/` with Simple Custom CSS and JS, `/embed/` after an archive or the blog front page, which shows the normal archive, an attachment under another post, a YS CART product or category written another way, page numbers such as `/page/01/`, `/page/1/` or `/page2/`, `/page/N/` on a single post, comment pages past the last one, comment pages while **Break comments into pages** is off or on anything but a single post or page, comment pages whose `comment-page-N` segment is translated, for example by TranslatePress SEO Pack, because those copies could not be cleared with the post, text after a plugin endpoint such as `/print/anything/`, including endpoints registered without a query variable, text that a rewrite rule left by a deactivated plugin captures under a post, page or archive (a route value WordPress no longer accepts), the earlier term segments of the directory rules WordPress adds for a custom post type permalink with several taxonomies, an archive segment that a rule captures for a taxonomy without a query variable, such as the directory and date rules Custom Post Type Permalinks adds (the term links that Custom Post Type Permalinks generates for a publicly queryable taxonomy registered with another query variable or without one (`query_var` false) are cached: they show the whole post type archive, are cleared with the posts of their term and otherwise follow the HTML lifetime), variants of a dotted permalink such as `/hello-worldxhtml` for `/hello-world.html` (the dotted address itself is cached, including one that a plugin such as Permalink Manager or .html on PAGES generates), a date archive without its leading zero such as `/2026/9/`, and `/type/post-format-aside/` for `/type/aside/`. These checks do not rely on WordPress's canonical redirect, which some plugins, such as Permalink Manager, turn off. Before storing a render, the early cache compares the slug in the address with the slug WordPress stored for the post, page, category, author or YS CART item it found, after decoding both, so Chinese permalinks are cached the same way on every server. A slug saved by an older WordPress version is its own permalink, so it is cached. When a plugin rewrites the request address before WordPress reads it, such as TranslatePress SEO Pack with translated slugs, the copy is stored, preloaded and cleared under the address the visitor requested, and the toolbar's page purge uses that address too. The legacy SEO Pack add-on translates page slugs while WordPress resolves the request instead: those pages are cached at their translated address, such as `/de/beispiel/`, but not at a spelling that mixes original and translated segments. Category archives whose slugs the legacy add-on translated, such as `/de/category/unkategorisiert/`, and the posts page at its translated address are not stored, because purges cannot compute those addresses. An original spelling that TranslatePress does not redirect to the translated address is cached, such as a child category written with its original slugs, `/de/category/news/local/`. Saving in the admin or the block editor clears the translated addresses with their language prefix, and so do WordPress Cron and WP-CLI. With the Multiple Domains add-on, which gives each language its own domain, the early cache serves only the site's own domain. While it is on, WordPress renders the pages on the language domains on every visit, and the same goes for a request that a proxy forwards with a language domain in `X-Forwarded-Host`. With the early cache off, the cache inside WordPress serves the language domains, and saving content and the toolbar's page purge clear their copies too, including translated slugs. Preload covers the site's own domain only, and pages on the language domains are not handed to a CDN or a server cache (Nginx, YS CLOUD or LiteSpeed), because their purges reach only the cache inside WordPress. The `ys_cache_language_hosts` filter adds other domains whose addresses purges accept. It does not make language domains of other plugins cacheable, such as Polylang's domain per language, which stay uncached. While the early cache is off, the cache inside WordPress and the toolbar's page purge use the visitor's address as well; preload and the alias checks belong to the early cache. Translated pagination such as `/de/seite/2/` is cleared with its archive, including by the toolbar's page purge and for addresses on the language domains. The same goes for a site that changes the pagination base in code, for example to `seite`. With automatic purging on, saving, clearing or deleting a slug translation in SEO Pack clears the site, including Other Slugs such as the pagination base and the legacy SEO Pack add-on. Percent-encoded addresses, such as Chinese permalinks, match regardless of the case of their hex digits, so `/%E6%89%8B/` from a search result or messaging app and `/%e6%89%8b/` from a site link share one copy. Local copies are cleared in the same request and preload renders them again. Server and CDN purges are still queued.

Unpublishing a page, making it private, changing its password or deleting it always clears its cached copy in every language, including pages under a pagination base that SEO Pack translated, even when automatic purging is off, because cached pages are sent before WordPress could check the post status. The same applies to YS CART: moving a product to the trash, unpublishing it on schedule or changing it to a status that cannot be bought, and deleting or deactivating a category clear that product's or category's own addresses, in every language, including the old address when the slug changes in the same save. A friendly address is always cleared with its pages, even when YS CART currently links the query form, because old links still reach it. That includes a product with a Chinese slug: YS CART links it with `?product=`, but `/shop/<encoded slug>/` still shows it, for example after a move from WooCommerce. A product without a slug has only its `?product=<ID>` address, and that address is cleared too. YS CART 3 temperature and category paths, such as `/shop/<temperature>/category/<slug>/` (off by default in YS CART), are not stored, because only a YS CART add-on can tell whether a temperature exists. A category's `?ys_ec_cat=` pages clear the shop page. A product's `?product=` address clears the shop page only when it has a cached copy, so saving a draft that was never public leaves other pages alone. Items that were not public before the change, such as a product restored from the trash, a draft in a bulk action or an already inactive category, clear nothing. When no shop page is set in YS CART, such links can sit on any page with the shop shortcode, so the whole early cache is cleared instead.

These changes clear the whole site:

- Menus, widgets, the Customizer, theme changes, plugin activation and updates, and site appearance options, including the site logo and the discussion settings that change comment sections, such as avatars, who may comment, and comment paging, threading and order, the search engine visibility setting, and the choice of the privacy policy page
- Category and tag edits, editing a value of a WooCommerce product attribute, such as renaming it, also when the attribute has no archive pages, renaming or deleting a WooCommerce product attribute, Woo Discount Rules rule changes, WooCommerce tax rate changes, and WooCommerce settings saves such as price format, tax display, out-of-stock visibility and permalinks, also when one setting that changes store pages is changed through the REST API or WP-CLI. Tax rates that an automatic tax plugin such as WooCommerce Tax saves while it calculates a customer's cart clear nothing.
- YS CART products, categories, brands, discounts, coupons, add-on campaigns, member tiers and global product tabs, because many pages print them. Importing products, restoring an earlier version of a product and marking a product as featured do the same. A change of the stock alone clears less, see [Stock of YS CART products](#stock-of-ys-cart-products). Turning the temperature zones of YS CART, or of its Multi-Temperature add-on, on or off clears the site too.
- Changing the permalink structure. The early cache is cleared even when automatic purging is off, because a cached page also decides where the address with the other final slash leads.
- Finishing an import with the WordPress Importer or WooCommerce's tax rate CSV import
- Drag-and-drop sorting of products, and changing the order of product categories, brands or attribute terms, by drag and drop or through the REST API or WP-CLI
- Saving Rank Math's **Titles & Meta** or **General Settings**, such as the title separator, title templates, robots defaults or removing the product base
- Saving, disabling or deleting a Contact Form 7, WPForms, Fluent Forms or JetFormBuilder form, and changing the shared spam protection, CAPTCHA or style settings of these plugins, because every page that shows the form contains its fields. Saving a form of Kadence, Mailchimp for WordPress, MetForm, Everest Forms, SureForms or Forminator does the same.
- Saving content that other pages print: templates, synced patterns and navigation menus of the block editor, and the headers, footers, floating buttons, popups, saved templates, sliders and tables of Elementor, Header Footer Elementor, ElementsKit, Royal Addons, Happy Addons, the Jet plugins, Bricks, Divi, Beaver Builder, Oxygen, Breakdance, Brizy, Avada, Blocksy, Kadence, GeneratePress, Astra, OceanWP, Flatsome, WoodMart, Popup Maker, Spectra, MetaSlider and TablePress, as well as custom code, fonts and icons of Elementor and code snippets and theme options of Divi and the global options and forms of Avada. If another plugin or theme stores such content as a post type, add the post type with the `ys_cache_global_post_types` filter.
- Saving what these plugins print on pages, by a user who can edit posts: the code of WPCode, Code Snippets, FluentSnippets, Header Footer Code Manager and Insert PHP Code Snippet, the settings of GTM4WP, PixelYourSite, Chaty, YS Chat Widgets, CAPTCHA 4WP, Simple Cloudflare Turnstile and Disable Comments, and the tables of WP Table Builder
- Changing the site-wide settings of Greenshift, Blocksy, Stackable, WoodMart or Bricks, by a user who can edit posts: colors, fonts, global styles and classes, headers, layout conditions, extensions and custom code. WoodMart or Bricks rebuilding its CSS files, and switching a Blocksy content block on or off in the list, do the same, because pages link to those files or print that content.
- Changing the settings of these plugins, which save them in their own way, by a user who can edit posts: JetElements, JetTabs, JetBlog, JetBlocks, JetWooBuilder, JetProductGallery, JetThemeCore and JetEngine, Dynific Addons (formerly AnyWhere Elementor Pro), Ele Custom Skin, Element Pack, Premium Addons for Elementor, Login & Register Customizer, Woo Discount Rules, WooCommerce Tiered Price Table, Variation Swatches for WooCommerce, WPLoyalty, Site Kit by Google, the Analytics tracking code of Rank Math, Connect Matomo, Beautiful and responsive cookie consent, Age Gate, Custom Post Type UI, Post Types Order, WP Armour, Really Simple Security, Smush, Read Meter and DearFlip. The templates and price rules of these plugins, the schema templates of Rank Math Pro, the content types, queries and relations of JetEngine, and the tables and charts of WP Table Manager clear the site as well. Tables that WP Table Manager synchronizes by itself do not: it writes them again each time, also when nothing has changed. Pages show the new values when their cached copy expires.
- Saving or deleting a slider of Slider Revolution 7.2.3 or later, when it is in a shared template or the plugin cannot tell where it is shown. Otherwise only the pages that contain it are cleared.
- Sorting content with Post Types Order or terms with Taxonomy Terms Order
- Saving a JetEngine options page or an item of a JetEngine custom content type, by a user who can edit posts
- A redirect in Rank Math or Redirection that matches a pattern, when it is saved or switched on. A redirect from one address clears only the page at that address, so visitors are redirected at once. For Rank Math this includes redirects set in the page editor, switched on in the list, imported, or started by the schedule of Rank Math Pro. After you add a redirect with another plugin, clear the page at its source address yourself.
- Saving an ACF options page, such as the default **Options** page, by a user who can edit posts. Fields saved with a post, user, term, comment or block clear only what that item clears.
- Autoptimize or Avada deleting the CSS and JavaScript files it combined, because cached pages still link to them. Avada does this when its options are saved, but also when its options page is opened, when a page is saved in Avada Live, and after an update
- A title, address, parent or publish-status change of a post, page or product that appears in a menu, has child pages, or is the front, blog or shop page, and a date or author change of such an item whose permalink contains the date or the author
- Polylang settings and string translations, adding, editing or deleting a Polylang language, TranslatePress settings, and translations edited in ConveyThis, which checks for them with WP-Cron and reports them at most every five minutes. Polylang and TranslatePress settings and Polylang languages clear the early cache even when automatic purging is off, because cached pages are sent according to the language settings they were made with.
- Turning a maintenance, coming-soon or private-site mode on or off, or saving its settings, in Elementor, LightStart (WP Maintenance Mode), SeedProd, Maintenance, Under Construction, Minimal Coming Soon, CMP, WP Maintenance, Password Protected, My Private Site or Members. The early cache is cleared even when automatic purging is off, because it would otherwise keep serving the old pages. After you turn on such a mode in another plugin, use **Purge entire site**.

The `ys_cache_post_is_global` filter can mark more posts as site-wide.

**Always purge these pages** under **Automatic purge** takes up to 50 paths or addresses of this site, one per line and without wildcards, like **Always purge URL(s)** in WP Rocket. These pages are cleared with every content change that purges pages automatically, but not when WooCommerce only updates the inventory. Paths can be typed as they appear, for example in Chinese, or percent-encoded; both spellings are the same page. Each path can be up to 2,048 bytes once percent-encoded, about 220 Chinese characters. Saving only this list keeps the cached pages. The import from WP Rocket copies its list.

Activating, deactivating or updating a plugin clears the site. So does saving the settings page of any plugin or theme that uses the WordPress settings form (`wp-admin/options.php`), such as Yoast SEO, when a setting really changes, and the settings that a plugin registers for the **Permalinks** page. Other plugins save their settings in their own way, and apart from the plugins named above, YS CACHE cannot tell when that happens. After you change such a plugin and it alters every page, use **Purge entire site**.

Under **Automatic purge**, the settings page lists the latest purges of the whole site: when, why, and who started them. `wp ys-cache status` shows the same list. The cause is the name of a WordPress hook, followed by the option, post or term that changed. After `in` comes the AJAX action, scheduled job, REST API namespace or other hook that was running around it, for example `updated_option widget_text in wp_ajax_save-widget`. When the cache is emptied again and again, the list shows which plugin does it. The same cause within an hour is counted in one line, and the ten latest lines are kept. The list does not say which user it was or what the content is, and it is deleted when YS CACHE is deactivated.

### Stock of YS CART products

When only the stock of a product changes, YS CACHE clears just the pages that show it:

- **Orders.** From YS CART 3.0.6 on, an order or its cancellation clears the page of the product. If the product sells out or is back in stock, the pages that link to it are cleared too. Earlier versions do not tell YS CACHE, so pages keep the old stock until they expire.
- **Other code, such as a stock sync,** that saves the stock with `YSProduct::update()`. YS CACHE clears the page of the product and the pages that link to it or show its purchase button. A sync may save every product each time: once it has cleared a change, saving the same number again clears nothing.

YS CART links a product as `/shop/?product=` when its slug is Chinese, and links every product that way while **商品友善連結** (friendly product links) is off. For such a product, the pages that link to it are all pages that link to the shop page.

The whole site is cleared instead when one request changes the stock of more than 300 products, or changes any stock while combos are turned on in YS CART, because the page of a combo does not show which products are in it. With YS CLOUD, Weglot or ConveyThis, every change of the stock clears the whole site.

YS CACHE cannot see code that changes the stock of variants or writes to the database itself. Let it call `ys_cache_item_changed` for the products whose stock really changed, not for all products each time (see [Clear pages from another plugin](#clear-pages-from-another-plugin)).

### While a page is rebuilt

When several visitors open a page that has just been cleared or has expired, WordPress renders it once. The first visitor waits for the new page. The others get the previous copy at once, with `X-YS-Cache: STALE`, until the new page is stored. YS CACHE sends the previous copy only if it was still current within the last 15 seconds, so nobody sees a page that has been out of date for longer. If the attempt fails, or a security plugin blocks that visitor, the next visitor takes over. If the page now gives an answer that is not stored, such as a 404 or a permanent redirect, nobody gets the previous copy any more.

Visitors who never get cached pages, such as logged-in users, do not get the previous copy either, and shared caches do not store it. If nobody visited the page in the 15 seconds before it was cleared, there is no copy that is recent enough. WordPress then renders the page for every visitor until the first rendering is stored.

### Other pages that show the content

When WordPress renders a page for the cache, YS CACHE also records which posts and products the page shows, what kind of content its lists show, and which addresses of the site it links to. When content changes, YS CACHE looks it up in these records and clears the other pages it appears on, for example:

- product pages that show it as a related product or an upsell
- pages with a product shortcode, a product or query block, or a list made with a page builder
- pages with a list of recent posts or products in the sidebar or footer
- pages that link to it, when its title, address, password or publish status changed

When someone who can edit content makes the change, in the admin area, the block editor or a tool that uses the REST API such as an MCP server, or when WP-Cron or WP-CLI makes it, for example a scheduled post, the pages already in the records are cleared right away, up to 20 of them. Without this, a site whose WP-Cron runs from a server cron job every 15 minutes would show the old list for up to 15 minutes. Changes made by visitors and customers, such as orders and comments, only add a line to a file, so that nobody waits. Either way, WP-Cron looks the change up again about 30 seconds later, so that it also finds pages that were being rendered at that moment, and clears up to 20 pages a minute, so that a small server does not have to render many pages at once. When more than 80 pages are waiting, for example after an import, it clears a quarter of them each minute, at most 300, so that the last ones do not wait for hours. Pages that only have the item in their menu, sidebar or footer, together with more than 100 other pages, come last, at 20 a minute. When many items change within a minute and the records are large, for example during an import into a big shop, the lookup is left to WP-Cron, so that saving stays fast. To leave all of this to WP-Cron, return false from the `ys_cache_tagged_pages_now` filter. Pages that show or link to the item come first, then the lists it can now appear in. A post, page or product never clears the whole site this way. If the server runs WP-Cron on its own schedule, these numbers apply to each run.

Only pages that the change can alter are cleared. A new price or rating clears the pages that show the price or an **Add to cart** button, and the lists of products on sale or sorted by price or rating. A new stock status clears only the pages that show the price or the button. When WooCommerce hides out of stock items, a product that sells out clears every page that shows it, and a product that is back in stock also clears the lists it can appear in again. New text clears the pages that show the text or an excerpt made from it. A new image, excerpt or short description clears every page that shows the item. These clear no other pages: a new stock quantity, a sale, a comment, an SEO setting, a page template, and saving without changes.

Some content has no page of its own and is printed on other pages, for example FAQs, partner logos, galleries or messages that a theme or plugin keeps in a post type that is not public. When someone who can edit content changes such an item, or a scheduled item goes online, the front page is cleared at once. The other pages that list this type, or that show this item because a shortcode, block or widget names it, are looked up in the records. When the content is on most pages, such as a message in the footer, YS CACHE clears the HTML of the whole site instead, so that visitors do not see the old and the new version side by side for minutes. That happens when more than 20 pages show it and these are more than half of the recorded pages, or more than 100 pages. Types without an edit screen and WooCommerce orders clear nothing, and neither do changes made by visitors, such as form entries.

Some pages show the change only when they expire:

- Lists on more than 100 pages, such as the latest products in the footer of the whole site, do not pick up a new item earlier. Pages that already show a changed item are cleared however many there are.
- Lists sorted by sales, the number of items next to a category, and the stock quantity on pages that contain a whole product page, such as `[product_page]`
- Related products do not pick up a new product earlier, nor one that is back in stock when WooCommerce hides out of stock items. Neither does a list that a theme or plugin reads with its own database query.
- The full text in a Latest Posts block, after the text was edited
- With a persistent object cache, the new image of a product in WooCommerce's Recent Product Reviews widget
- Parts of a page that another plugin stores itself, such as Elementor's element cache: the page is rendered again, but that plugin still prints its stored part
- Copies that a server cache or CDN made under another spelling of an address, such as one with capital letters
- Items and links beyond the first 1,000 of each on a page, and pages that are cached for five minutes or less

If a theme or plugin shows an item in a way that WordPress cannot see, it can record the item while it renders the page:

```php
do_action( 'ys_cache_shows_post', $post_id );
```

The records are in the cache directory and are deleted when the whole site is cleared. Changes made with WP-CLI as a user other than the web server's are not looked up. If the server runs WP-Cron with WP-CLI, run it as the web server's user: as another user, no change is looked up. Nothing is recorded when automatic purging is off or with YS CLOUD, which can only clear the whole site. To turn this off, add `define( 'YS_CACHE_TAGS', false );` to `wp-config.php`.

### Clear pages from another plugin

A plugin or theme that keeps content outside WordPress posts, for example in its own database tables, can tell YS CACHE what changed. When YS CACHE is not active, these actions do nothing, so there is no need to check for it:

```php
// Clear only these pages: one address or a list, as full addresses of this site or as paths.
do_action( 'ys_cache_purge_urls', [ home_url( '/models/' ), '/models/a100/' ] );

// An item with an address of its own changed: clear its page and the other pages that link to it.
do_action( 'ys_cache_item_changed', home_url( '/models/a100/' ) );

// A product can give its number too: this also clears pages that only show its purchase button (data-product-id="40"), without a link.
do_action( 'ys_cache_item_changed', home_url( '/models/a100/' ), 40 );

// Something that appears on every page changed: clear the whole site.
do_action( 'ys_cache_content_changed' );
```

However often the actions run, the pages are cleared at the end of the request, and preload renders them again. Leave out query strings: `/models/?sort=price` is cleared together with `/models/`. A missing trailing slash is added when the site's permalinks end with one. When WordPress is installed in a sub-directory such as `/blog/`, paths may leave out that directory. Addresses of other sites are ignored.

In YS CACHE itself, `/models/page/2/` is cleared together with `/models/`. LiteSpeed, Nginx and CDNs that also store the HTML are cleared in the background, starting about a minute later, and only at the exact addresses. List the numbered pages too when the site uses one of them.

`ys_cache_item_changed` looks for the other pages in the records described in [Other pages that show the content](#other-pages-that-show-the-content), so they are cleared at the same pace. When the address of an item changed, pass the old and the new address. A list that should start to show a new item does not link to it yet: clear that list with `ys_cache_purge_urls`.

The three actions follow **Automatic purge**: while it is off, they clear nothing. More than 300 addresses in one request clear the whole site. So does every one of these actions with YS CLOUD, Weglot or ConveyThis, as with other content changes.

### Response headers

| Header | Meaning |
| --- | --- |
| `X-YS-Cache: HIT` and `X-YS-Cache-Engine: early` | YS CACHE sent the page before WordPress loaded. |
| `X-YS-Cache: STALE` and `X-YS-Cache-Engine: early` | The page has just been cleared or has expired, and WordPress is rendering it for another visitor. YS CACHE sent the previous copy. |
| `Cache-Control: private, no-cache` | The browser revalidates on each visit and shared caches do not store the page. Without `no-store`, back and forward navigation stays instant. |
| `ETag` and `Last-Modified` | A request with a matching `If-None-Match` gets `304 Not Modified` without a body. Some servers remove conditional headers before PHP runs, for example Nginx with a FastCGI cache zone on Enhance hosts. There the hit is a fast `200` with the full page. |
| `X-YS-Cache-Early` | The request went to WordPress. The value gives the reason. |

Early hits also send `X-Accel-Expires: 0`, so an Nginx FastCGI cache does not store them.

| `X-YS-Cache-Early` | Reason |
| --- | --- |
| `cookie` | A deny-listed cookie, such as a login, cart, wishlist or currency cookie, or a WooCommerce location cookie (`woocommerce_geo_hash`) that differs from the `?v=` in the address |
| `cart` | A visitor with items in a YS CART cart, while **Serve cached pages to YS CART shoppers with items in the cart** is on, and a copy that is only for other visitors: YS CART did not allow it for shoppers, or the script that prints the number of items was not in the page |
| `query` | A query parameter that is neither ignored nor cached separately, or the same parameter twice |
| `header` | A header such as `Authorization` or `X-WP-Nonce`, an AJAX request, a request body, an oversized User-Agent, or a translation service's language header for a language that is not enabled |
| `agent` | A User-Agent rule under **Exclusions** |
| `path` | An admin, REST, feed or file path, or an alias of a page that no WordPress version links to: capital letters, encoded letters and digits such as `/%73hop/`, `~`, doubled or leading and trailing hyphens such as `/shop--/`, or a page number with a leading zero such as `/page/01/`. Aliases are never cached. Capital letters count even when the site address or a permalink base itself uses them, such as `/Blog/%postname%/`, so such addresses are not cached. Other spellings, such as punctuation or accented letters in a slug, reach WordPress as a `miss` and are not stored. |
| `method` | A method other than `GET` and `HEAD` |
| `host` | A hostname other than the site's HTTPS hostname |
| `miss` | No valid copy. WordPress renders the page and stores it if it qualifies. |
| `policy` | The cached copy was stored under a different host security policy (`mu-plugins/cpfence.php`). WordPress renders the page with the current headers, and that new copy is served from then on. |
| `language` | The cached copy is in the site's default language, and Polylang may show this visitor another one. WordPress renders the page. |

### Translation plugins

Weglot, ConveyThis, Linguise and GTranslate translate with an online service. TranslatePress and Polylang keep the translations on the site. YS CACHE works with the existing settings of all of them. The other sections also cover the addresses, preload and purges of TranslatePress and Polylang pages.

- **Weglot and ConveyThis** translate the finished page, so pages such as `/fr/about/` are cached translated. When Weglot cannot reach its service, the page is not stored. When the service answers with an error, Weglot sends the page in the original language without any sign of it, so that copy stays untranslated until it expires or is cleared. Visitors who may see Weglot's private languages go to WordPress, and so do requests from Weglot's visual editor. Weglot does not tell the site when you edit a translation in its dashboard: use **Purge entire site** afterwards.
- **Linguise, and GTranslate with translated addresses** (sub-directories or sub-domains), send the translated pages themselves. They fetch the original page from your site with a header that names the language, `Linguise-Original-Language` or `X-GT-Lang`, and the plugin adapts the page to it, for example with a right-to-left layout for Arabic. YS CACHE keeps one copy of the original page for each language enabled in the plugin, so these copies never reach other visitors. A request with another value in the header goes to WordPress and is not stored. The free GTranslate version translates in the browser and needs no extra copies.
- **TranslatePress** can also translate the words in an address, when SEO Pack and automatic translation are on. It does so while the page renders, and from then on it redirects the original address to the translated one. The render in which that happens is therefore not stored. Until the next full preload, preload lists the original address as a redirect; after that it requests the translated one.
- **Polylang** chooses the language of some pages for each visitor: the front page while **Detect browser language** is on, and pages whose address and content name no language, such as a content type that is not translated when the default language also has a code in its addresses. Polylang looks at the visitor's language cookie and, with detection on, at the languages of the browser. The early cache stores such a page only in the default language, and preload requests it in that language whatever the site language is. Visitors to whom Polylang would show the default language receive that copy. For everyone else, WordPress renders the page in their language or redirects them. The cache inside WordPress keeps one copy per language, but leaves out the front page while detection is on. A CDN or a server cache (Nginx, YS CLOUD or LiteSpeed) cannot tell these visitors apart, so it does not get such pages. When another plugin or custom code also chooses the language with the `pll_preferred_language` filter, for example by country, the early cache does not store them either.
- Weglot, ConveyThis, Linguise and GTranslate can redirect a visitor to the language of the browser. The redirect runs in PHP, so it does not run when the page comes from the early cache. If your site needs it, turn off **Serve cached pages before WordPress loads**: the cache inside WordPress serves pages only after the redirect.

### PixelYourSite

YS CACHE caches pages with PixelYourSite output like any other page, as WP Rocket does, and works with PixelYourSite's existing settings. Nothing in PixelYourSite needs to change.

- PixelYourSite cookies, including `PHPSESSID`, are ignored when serving, so visitors keep receiving cached pages.
- The render that fills the cache asks PixelYourSite not to open a PHP session for that one request (the `pys_skip_session` filter). Older versions that do not read the filter, such as 11.2, have the step that opens the session skipped for that request instead. Early hits run no PHP at all, so this matches every cached page view. The cache inside WordPress does the same for every page it can store or serve, also when the HTML goes to a CDN, a server cache or LiteSpeed: a session makes PHP send `no-store`, and no page could be cached. Requests that are never stored keep the session, so PixelYourSite still records the landing page: cart, checkout and account pages, 404 pages, excluded paths, every page when languages are detected from the browser and, with the early cache, the pages of a store whose prices depend on the visitor's location.
- Visitors who already have `PHPSESSID`, which PixelYourSite sets on a request that is not cached, such as a search or adding to the cart, can fill the cache too, because their render does not open the session either.
- When PixelYourSite sends its server events through AJAX, its browser script creates new event IDs for every page view. Visitors who receive the same cached HTML still send their own paired browser and server events.
- When PixelYourSite instead sends server events while WordPress renders a page (a server API such as the Meta Conversions API is on, and its two AJAX options for server events are not both on), the preloader pauses, so it does not record fake visits. Visitor renders still fill the cache. Sites where no pixel has a server API on, or only Google Analytics' Measurement Protocol, which sends order events only, are preloaded as usual, and so are sites with PixelYourSite's **Pixel IDs** master switch off, where pages load only Google Tag Manager.
- As a last safeguard, YS CACHE does not store PixelYourSite output that contains a visitor's data, such as a user ID, personal advanced-matching data or a purchase event. Clean guest renders never contain these.

### Verify the early cache

1. Save the settings or purge the HTML cache. Wait until **Cache settings → HTML cache** shows no pending preload pages.
2. Open a private window with Developer Tools → Network. Visit the front page, a category and a product. For each main document, check for `X-YS-Cache: HIT` and `X-YS-Cache-Engine: early`. A page that preload has not reached shows `X-YS-Cache-Early: miss` on the first visit and hits on the next.
3. Reload the pages. Reloads now hit too, as `200` or `304 Not Modified`, even with **Disable cache** checked in Developer Tools.
4. Open the same pages in a second browser profile, which has none of the first profile's cookies. After preload, its first visit hits. Switch Developer Tools to a phone device and reload to check the phone copy.
5. Add `?utm_source=test` to a URL, and the page still hits. On a page without a copy yet, it shows `X-YS-Cache-Early: miss`, and the next visit to the URL without the parameter hits. Add `?test=1`, and the response shows `X-YS-Cache-Early: query`. Log in, or add a product to the cart with the cart option off, and the response shows `X-YS-Cache-Early: cookie`.
6. With PixelYourSite, compare the event requests of both profiles. Each profile sends its own event IDs.

## Forms and lifetime

With the early cache, pages with WPForms, Fluent Forms, JetFormBuilder or Contact Form 7 forms are cached like other pages. Their guest nonces and WPForms' time-based token stay valid for longer than a cached copy lives. JetFormBuilder forms with **Enable csrf protection** are not stored, because that token belongs to the visitor who loaded the page. If a form depends on server-side session state that the page does not print, such as a CAPTCHA answer kept in a PHP session, add its page to **Exclusions**. Without the early cache, the local page cache still checks the current page’s shortcodes and blocks and the rendered output: WPForms, Fluent Forms, and JetFormBuilder bypass by default because rendered forms can include expiring tokens, session data, dynamic fields, and payment or validation state, and Contact Form 7 normally bypasses too. [WPForms cache and form tokens](https://wpforms.com/docs/how-to-optimize-cache-settings-to-fix-submission-errors/) · [Fluent Forms payments and caching](https://fluentforms.com/why-fluent-forms-payments-break-with-caching-plugins-and-solutions/)

Fluent Forms checks the nonce of a submitted form only when the site returns `true` from the `fluentform/nonce_verify` filter. On such a site, YS CACHE stores a page with a Fluent Forms form until the current half of the nonce lifetime ends. A visitor who opens the cached page has at least half of the lifetime left to submit the form, the same minimum as without caching. Fluent Forms' token-based spam protection uses its own nonce, which follows the same rule. YS CACHE adds no script to the form and never submits a form itself. A tab that stays open for longer than the nonce lifetime gets the form plugin's own error message, as it does without caching.

### Simple public form pages (Beta)

In **Public form paths (Beta)**, enter each public path on its own line, such as `/contact/` and `/en/contact/`. Eligible local HTML expires after five minutes or the shorter page lifetime. Exclude these HTML routes from upstream server and CDN caching. Origin responses use private, no-store headers.

| Form and version | Eligible local HTML | Guest submission verified |
| --- | --- | --- |
| WPForms Lite 2.0.5.1 | A dedicated page containing one native form shortcode. The plugin creates fresh fields, timing token, referrer and script settings. | AJAX confirmation |
| Fluent Forms 6.2.17 and 7.0.1, free edition | One form in an ordinary page, the front page included, placed with the plugin's own shortcode such as `[fluentform id="3"]`. Text, name, email and message fields, and radio and dropdown fields with fixed options. The rest of the page is reused. The plugin creates fresh fields and script settings. | AJAX success, required-field errors and one saved entry, in WebKit and Chromium |
| JetFormBuilder 3.6.8.2 | One public text or message form with a submit button and either no action or one Send Email action. The plugin creates fresh fields and signatures. | Native submission and success redirect |
| Contact Form 7 6.2.x | A dedicated native shortcode page can reuse verified public form markup locally. A second shortcode or dynamic block bypasses the page. | Feedback endpoint on 6.2.5 |

To enable the first three adapters, select the per-visitor rendering switch below the public path list. Existing Contact Form 7 paths keep their original scope until you turn it on. Builder-generated forms and footer widgets use native page rendering, preserving visitor-specific content around the form. Other versions and unsupported fields also use native page rendering. The local form adapter is opt-in and does not publish the HTML to an upstream CDN.

With the early cache, pages with Fluent Forms are already cached as described above, so you usually do not need to list them here. A listed path leaves the early cache: WordPress loads on every visit, takes the page from the local cache and lets the form plugin render the form for that visitor.

A listed page with Fluent Forms is rendered natively, as without caching, when:

- it contains another form, or the form comes from a block, a builder widget, a footer, or a shortcode with more than the `id`;
- the form has other fields, such as a checkbox, an upload or a payment, or uses conditional logic, a prefilled value, or a smart code such as `{get.kind}` in its options or default choice;
- a CAPTCHA or the token-based spam protection is on. The honeypot works;
- custom code runs while the form is rendered, for example on `fluentform/rendering_field_data_select`. Code that runs when a form is sent, such as `fluentform/submission_inserted`, makes no difference.

To check a listed page, open it twice in a private window and read the `X-YS-Cache` header of the main document. `MISS` and then `HIT` means that the page came from the local cache with a new form. `BYPASS` both times means that WordPress rendered the whole page.

Keep forms with payments, CAPTCHA, prefilled or private fields, login requirements, uploads, or custom form hooks on the bypass path. YS CACHE also bypasses the page when it detects another dynamic form or sensitive output. Keep the form’s protection and submission settings in place. Confirm the anonymous page renders and submit a test entry on a test host before using the option on a live site. [Contact Form 7 shortcode setup](https://contactform7.com/faq/)

### Keep one embedded form dynamic

1. Create a separate WordPress page on the same site, such as `/contact-form/`, and insert the form plugin’s standard shortcode there. The form page renders through the plugin and keeps its normal validation and submission logic.
2. Exclude that page in YS CACHE and in every server or CDN layer that caches HTML. Keep any translated form URLs excluded too.
3. Insert a same-origin iframe on the containing page, using its editor or builder’s supported embed feature. The containing page can still be cached if it is otherwise eligible.

```html
<iframe src="/contact-form/" title="Contact form" loading="lazy" height="640"></iframe>
```

Confirm that the site’s framing policy allows same-origin embeds. Check the containing page’s cache status and the form page’s bypass separately, then submit a test entry in the iframe on the test host. Repeat for each published language and verify the validation and confirmation states.

## Background clearing and inventory

Keep WordPress Cron running to process queued changes. Content edits use a 15-second window and inventory uses a 60-second window before becoming eligible. Temporary transport errors, rate limits and server errors retry with backoff for 24 hours. If Cron misses the last scheduled run, the next worker makes one final attempt. Sites that disable visitor-triggered WP-Cron need a working server scheduler. An early HTML hit returns before WordPress can start its scheduler, so a site where most visits are cached also needs one for preload. Local HTML expiry is checked on each cache read. Check the last result and next attempt under **Cache Settings → HTML Cache**. LiteSpeed uses an HTTP request to `wp-cron.php` so the worker can detect the server cache.

WooCommerce inventory updates clear the affected product and its published languages (with Weglot or ConveyThis, the translated copies show the old stock until they expire). A stock availability change also clears the shop, the product's category, tag, brand and attribute archives, and the front page. Grouped products that contain the product are cleared with it. The local HTML copies are cleared in the same request and preload renders them again. Server and CDN purges wait for the background window. Add pages that embed stock-sensitive content with the `ys_cache_stock_purge_urls` filter. Origin integrations that only support site-wide clearing leave automatic inventory purges to existing expiration and manual site-wide clearing.

## Page controls and tools

### Do not cache a page

On the edit screen of a post, page, product or other public content, administrators find a **YS CACHE** box with **Do not cache this page**, like **Never cache this page** in WP Rocket. YS CACHE then never stores that page, neither in the early cache nor inside WordPress, sends it with `Cache-Control: no-store`, tells LiteSpeed and Nginx Cache not to store it either, and leaves it out of preload. Saving with the box checked also clears the copies that already exist, including the TranslatePress addresses of the page. The box is the post meta field `_ys_cache_never_cache`, `1` when checked; setting it with WP-CLI, YS MCP or another plugin clears those copies as well. While **Automatic purge** is off, the CDN and the hosting cache are asked once, without a retry. Where single pages cannot be purged, because YS CLOUD stores the HTML or because Weglot or ConveyThis translates the pages, the whole site is purged instead: once at the end of the request, however many boxes were checked. The same happens while **Automatic purge** is off, no CDN stores the HTML, and the YS CLOUD server cache is on or does not answer. The box also works on the page set as the posts page and on the WooCommerce shop page. Archives and other pages that list the item are cached as usual. Tracking parameters such as `utm_source` are still removed before WordPress loads the page. If code on the server reads them, for example a form that fills hidden fields from the address, add the path under **Exclusions → Paths** instead.

### Purge one item

In the admin lists of posts, pages, products, other public content and the terms of public taxonomies, administrators get **Purge cache** under each published item. It clears that page like **Purge this page** in the toolbar.

### WP-CLI

- `wp ys-cache status` shows the page cache, preload and background job status, and the latest purges of the whole site. Add `--format=json` for scripts; lists keyed by name are JSON objects, also when they are empty.
- `wp ys-cache purge <url>...` clears one or more public pages of the site, given without a query string. `wp ys-cache purge --all` clears the whole cache. Without an address or `--all`, the command reports an error and clears nothing.
- `wp ys-cache preload` runs one preload round now and does not start the next one. `--all` queues every public page instead, and `--status` only shows the queue. When nothing can happen, for example when the early cache is not running, another round is running or preload is paused, the command ends with an error that gives the reason.

Run the commands as the user that runs the website, so that they can use the cache files.

### Site Health

**Tools → Site Health** has two YS CACHE tests. **YS CACHE page cache** reports when the cache or the early cache is off or not running, for example when `WP_CACHE` is off or another plugin has replaced `wp-content/advanced-cache.php`, and when another page cache plugin keeps YS CACHE from serving and storing pages, also while YS CLOUD, Nginx, LiteSpeed or a CDN layer caches the HTML, because YS CACHE then sends none of the headers that let them cache it. Otherwise, when YS CLOUD, Nginx or LiteSpeed caches the HTML, it says so. While a CDN layer caches HTML, TranslatePress automatic language detection is active or the site is part of a multisite network, the early cache cannot run, so the test does not ask to turn it on. **YS CACHE background jobs** reports jobs that have waited too long for WP-Cron, as the settings page does. WordPress also repeats Site Health tests in WP-Cron once a week; these two run only when someone opens the Site Health screen, because WP-Cron may run from the command line, where the early cache cannot be seen.

### Expired copies

While the cache of YS CACHE is in use, a WP-Cron job deletes expired copies from the early cache and from the cache inside WordPress every hour, for at most 2 seconds each, so the storage does not keep growing on a site without preload. Full preloads keep cleaning up as before.

## 繁體中文

### LiteSpeed Cache（Beta）

在「快取管理 → 整合 → LiteSpeed Cache」確認偵測結果後再啟用。需 WordPress 單站、已啟用快取的 LiteSpeed 或 OpenLiteSpeed 伺服器、LiteSpeed Cache 7.9.2 以上，以及可連通的 WordPress 同源後台回環請求。關閉 LiteSpeed 的訪客模式與強制快取規則。在實際主機確認伺服器會略過登入、購物車、結帳、表單及各語系的動態路徑，並在整合頁確認。啟用後由 LiteSpeed 管理來源 HTML，YS CACHE 可依 HTML 設定及訪客 nonce 效期縮短快取時間。

全站和單頁清除先送到 LiteSpeed。更新內容時依主設定自動清除，CDN 各層可選擇是否跟隨。若 YS CACHE 無法確認來源已接手清除，該次會暫停清除 CDN。請在實際主機驗證來源舊快取已移除，再檢查 CDN 與各語系的新回應。 [LiteSpeed WordPress 快取 API](https://docs.litespeedtech.com/lscache/lscwp/api/)

### Nginx Cache（Beta）

獨立 Nginx FastCGI 快取需要主機設定可驗證身分的 loopback listener。在「快取管理 → 整合 → Nginx Cache（Beta）」確認連線與伺服器排除行為後再啟用。Nginx 負責儲存 HTML，YS CACHE 先清除來源並確認結果，再清除 CDN。公開快取鍵和清除路由須一起設定。 [Nginx 主機設定](nginx-cache.md#繁體中文)

### OPcache 與 Redis

這兩種快取和頁面快取分開。清除頁面（包括清除整站）不會動到它們，頁面的快取時間也和它們無關。YS CACHE 只負責不讓它們塞滿：大約每小時一次，在網頁已經送給訪客之後檢查用量。「快取設定 → OPcache 與 Redis」會顯示目前的用量，並設定各自什麼時候清理：滿了才清（預設）、每天、每週或關閉。自動清理會等到離峰時段，也就是你選的時間起三小時內（預設 05:00，依網站時區），一天最多一次；只有 Redis 快要用完記憶體時例外。設定旁邊的「重設 OPcache」與「清除物件快取」按鈕會立刻清除。

**OPcache** 把編譯好的 PHP 檔案放在固定大小的記憶體裡。滿了之後，放不下的檔案每次請求都要重新編譯，通常要等到重設才會改善。自動重設後大約兩小時內又滿了，代表它對這個網站來說太小，重設沒有幫助。這時設定頁與「網站健康狀態」會說明要請主機商調高哪一項 PHP 設定；選「滿了才清」時，自動重設也會暫停七天。PHP 有一個[已知問題](https://github.com/php/php-src/issues/14471)：重設的瞬間，剛好開始執行的其他請求可能會當掉。所以 YS CACHE 只在同一個 PHP-FPM 集區沒有其他請求時才自動重設，有的話一分鐘後再看。沒有使用 PHP-FPM 的主機（例如 LiteSpeed）看不出有沒有其他請求，YS CACHE 不會自動重設，只在滿了的時候提醒你。「重設 OPcache」按鈕最多會等三秒，挑沒有其他請求的時候執行；等不到也會重設。當時已經在執行的請求，如果之後還要跑超過三分鐘，可能會被 PHP 中止（`opcache.force_restart_timeout`），所以用瀏覽器進行大量匯入或備份時不要按。

重設後的頭幾次請求會比較慢。重設需要 PHP 啟用 OPcache 擴充，並允許呼叫 `opcache_reset()`；只影響處理這個網站的 PHP 執行環境，各自隔離的其他 PHP 集區不受影響。多個網站共用同一個 PHP-FPM 服務時，也共用它的 OPcache：重設會影響所有網站，而 YS CACHE 只看得到自己集區的請求。WP-CLI 有自己的 OPcache，所以自動重設只在網頁請求裡進行。 [PHP 手冊](https://www.php.net/manual/en/function.opcache-reset.php)

**物件快取。** YS CACHE 會自動偵測網站使用的持久性物件快取，並透過 Redis Object Cache 或 WP Redis 的連線讀取 Redis 用了多少記憶體。

- 設有記憶體上限（`maxmemory`）、淘汰政策是 `allkeys-*` 時，Redis 會自己移除舊資料，不會因為滿了而清理。
- 有上限但用其他淘汰政策時，用到上限的 90% 就算滿。沒有上限時，以你設定的大小為準，預設 256 MB。這樣的 Redis 可能會拒絕新資料，或用光整台主機的記憶體，所以設定頁也會建議主機商該怎麼改。
- 快要用完時，下一次每小時的檢查就會清理，不等離峰時段。有上限的是用到 97%（淘汰政策是 `volatile-*` 的除外）；沒有上限的是用到你設定大小的四倍，至少間隔六小時。
- Redis 滿了、拒絕新資料時，Redis Object Cache 會讓每個沒有快取的請求都顯示錯誤頁。第一個出錯的請求結束時就會清理 Redis，網站隨即恢復。
- 用量是整台 Redis 的。清理後仍剩下八成以上時，可能有其他網站共用同一台；選「滿了才清」時，自動清理會暫停七天。
- PHP 工作階段可能也放在 Redis 時，YS CACHE 不會自動清理，以免訪客被登出或購物車不見。只有 Redis 拒絕新資料、網站已經打不開時例外。Redis Object Cache 設定成只清除這個網站的鍵（`WP_REDIS_PREFIX` 搭配 `WP_REDIS_SELECTIVE_FLUSH`）時，工作階段不受影響，照常清理。
- 其他物件快取與 Redis 叢集讀不到用量，只能依每天或每週的排程清理。
- 清理失敗時（例如主機不允許清除），設定頁與「網站健康狀態」會說明，YS CACHE 會在下次檢查時再試。

清理物件快取時，外掛存在裡面的暫存資料也會刪掉，頁面會產生得比較慢，直到它重新累積起來。

### CDN 和 CNAME

請先在 CDN 設好傳遞網域。HTML 使用網站主要網域，靜態資源可用獨立 CNAME。若選擇含 HTML 的範圍，請先驗證 CDN 讀取快取前會排除有狀態的請求，再開啟 CDN HTML 設定。

| 範圍 | 主要網域的 HTML | CNAME 資源 |
| --- | --- | --- |
| 全站 | 支援 | JS、CSS、圖片、字型與支援的媒體 |
| 僅 HTML | 支援 | 無 |
| JS／CSS | 無 | JS、CSS |
| 靜態資源 | 無 | JS、CSS、圖片、字型與支援的媒體 |
| HTML／JS／CSS | 支援 | JS、CSS |

由來源到外層依序新增 CDN，並設定各層是否跟隨主設定的內容更新清除。「查詢資源 ID」會配對已存在的資源。選擇供應商及填入憑證後，可輸入傳遞網域查找已存在的資源，或填入已知的 ID 進行驗證。HTML 層的網域留白時，採用 WordPress 主網域。靜態資源層需填寫實際 CDN 傳遞網域，即使已知資源 ID 也需要。

| 供應商 | 資源 ID | 憑證 |
| --- | --- | --- |
| Cloudflare | Zone ID | 「Cloudflare 驗證方式」選 **API Token**，使用限該 Zone 的 Token。用網域查找需 Zone Read，清除需 Cache Purge。API Token 不需要帳號 Email。**Global API Key** 是舊式憑證（從 WP Rocket 或 FlyingPress 匯入的設定也可能用它），需要填擁有該金鑰的 Cloudflare 帳號 Email。 [查詢 Zone](https://developers.cloudflare.com/api/resources/zones/methods/list/) · [清除快取](https://developers.cloudflare.com/api/resources/cache/methods/purge/) |
| Bunny CDN | Pull Zone ID | 使用帳戶 API Key。網域須已綁定至 Pull Zone。 [查詢 Pull Zones](https://bunny.net/docs/api-reference/core/pull-zone/list-pull-zones) |
| Gcore | CDN 資源 ID | 使用具備讀取與清除權限的 IAM／CDN 角色 API Token，可配對資源的主要或次要傳遞網域。 [查詢 CDN 資源](https://docs.gcore.com/api-reference/cdn/cdn-resources/get-cdn-resources-list) |

查找確認憑證可讀取既有資源。要驗證清除權限，請啟用 API 清除並儲存，再測試指定資源的單頁清除。供應商受理後，各 CDN 節點仍需時間套用。

若只需要改寫靜態資源，請選擇「CNAME」、填入已在供應商設定的 CDN 網域，選擇範圍並啟用網址改寫。請在供應商設定 DNS、TLS 和回源。純 CNAME 層只改寫 WordPress 資源網址，略過資源查找及 API 清除。圖片的改寫範圍包括 `src`、`srcset`、延遲載入屬性、內容剛好是一個圖片網址的任何 `data-` 屬性（例如商品圖庫的放大圖），以及直接開啟圖片的連結。結構化資料、社群分享標籤、行內樣式與指令碼裡的網址，以及下載連結，維持網站自己的網域。要清除請選對應的支援供應商並連接資源。儲存後檢查各已發布語系的圖片、JS 和 CSS 網址及其回應，並確認 CSP 與跨網域政策允許該 CDN 網域。

在「CDN 層 → 網站別名網域」填入提供相同公開路徑的別名，一行一個主機名稱。若別名有獨立的 CDN 資源，請在該別名經過的每一層設定可傳遞 HTML 的項目。設定後，用同一頁測試主要與別名網域的手動單頁清除。Bunny CDN 每批最多處理 20 個網址，同一路徑在每個主機名稱各算一個網址。WordPress 網站位址以 `http` 開頭（HTTPS 由代理提供）時，YS CACHE 會同時清除 `http` 與 `https` 兩份副本，每個主機名稱算兩個網址，所以傳遞 HTML 的 Bunny 層最多只能有 10 個主機名稱（含別名網域）。

#### Bunny CDN API Key

1. 登入 Bunny 控制台，開啟 **Account → API Key**，複製帳戶 API Key。若帳號看不到 Key，請由主帳號持有人處理。
2. 回到 WordPress 的「CDN 層」，選擇 **Bunny CDN**，填入已綁定 Pull Zone 的主機名稱及 API Key。按「查詢資源 ID」配對 Pull Zone，再啟用 API 清除並儲存。 [Bunny 帳戶 API Key](https://bunny.net/docs/account/api-keys)

#### Gcore API Token

1. 登入 Gcore Customer Portal，從頭像選單開啟 **Profile → API tokens → Create token**。設定名稱和效期，授予讀取 CDN 資源與清除快取所需權限，並在畫面顯示時複製 Token。
2. 回到 WordPress 的「CDN 層」，選擇 **Gcore**，填入已綁定 CDN 資源的主機名稱及 Token。按「查詢資源 ID」配對資源，再啟用 API 清除並儲存。 [Gcore API Token](https://docs.gcore.com/account-settings/api-tokens)
3. 2026 年起建立的 Token 形如 `12345_abc…`，含 `$` 的舊 Token 仍可使用，兩種都能填。

只要有一個路徑含 `|`、換行、Tab，或 `%` 後面不是兩位十六進位數字，Gcore 就會拒絕整個清除請求。YS CACHE 會略過這些路徑、清除其餘路徑，並在清除結果註明略過幾個。Gcore 每個資源每分鐘接受兩次網址清除，每次最多 100 個網址。回應 `201` 即視為已受理；Gcore 回傳收到的路徑清單時，YS CACHE 會核對清單，不分順序與百分比編碼大小寫。

### 路徑規則與縮短快取效期

開啟「快取設定 → 排除」，每行填寫一條規則。只複製公開網址中從 `/` 開始的路徑，保留語系前綴及公開子目錄。`https://example.com/site/en/contact/?source=email#form` 應填寫為 `/site/en/contact/`。精確規則 `/en/contact` 會比對有無結尾斜線的兩種網址，填成 `/en/contact/` 則會比對有斜線的版本。`/members/*` 會比對會員頁及其子路徑。Cookie 規則依名稱前綴比對，例如 `private_session_` 會比對 `private_session_123`。User-Agent 規則比對其中一段文字，例如 `ExampleBot` 會比對 `ExampleBot/1.0`。

`*` 表示不了的規則，可以在行首加上 `regex:`，後面寫正規表示式，不加分隔符號。用在路徑時必須符合整個路徑：`regex:/[a-z]{2}/promo/.*` 包括 `/en/promo/` 與它底下的頁面，不包括 `/shop/en/promo/`。結尾的斜線不用寫：`regex:/(news|event)` 同時符合 `/news` 與 `/news/`，寫成 `regex:/(news|event)/` 只符合 `/news/`。要讓某一頁例外時，把它結尾的斜線寫成可有可無：`regex:/shop/(?!sale/?$).+` 包括 `/shop/` 底下的全部頁面，`/shop/sale/` 除外。網址結尾沒有斜線的網站，要包括一個頁面與它底下的全部頁面，寫成 `regex:/[a-z]{2}/promo(/.*)?`。用在 Cookie 名稱或 User-Agent 時符合其中一段即可，例如 `regex:Mobile.*Safari` 包括使用 Safari 的手機；要固定在開頭或結尾時加上 `^` 或 `$`。不分大小寫。名稱帶「.」的 Cookie，瀏覽器送出的寫法與 PHP 看到的寫法（換成 `_`）都符合。儲存設定時，不是有效正規表示式的規則會被擋下並指出是第幾行；符合整個網站或每一位訪客的、可以什麼都不比對而連首頁也排除的（例如 `/news/.*|`），以及比對一般網址要花太久的也會擋下。遇到特別長的網址而 PHP 比對不完時，那個頁面當成已排除。YS CACHE 無法改寫成 `*` 規則的正規表示式，訪客滑到連結時瀏覽器仍可能提前載入那個頁面，但不會快取它；可以改寫的，鄰近幾個有快取的頁面（例如 `regex:/news/.+` 旁邊的 `/news/`）也可能不會提前載入。每個排除清單最多 48,000 位元組。

全站 HTML 效期最長可設為 12 小時（43,200 秒）。在縮短效期欄位，每行輸入一個路徑規則、空白及正整數秒數。例如 `/news/* 300` 將符合快取條件的新聞頁限制在 300 秒內。若同時符合 `/news/latest/ 60`，YS CACHE 會從符合的規則及全站效期中取最短值。HTML 適用條件與 nonce 效期仍然生效。伺服器或 CDN 已存入的快取可能有各自的效期。若需立即套用，請逐層檢查並清除。 [為何上限是 12 小時](#效期上限)

使用未登入且不帶查詢字串的訪客請求，連續兩次讀取同一個網址。可快取且尚未建立本機快取的頁面通常會先顯示 `X-YS-Cache: MISS`，接著顯示 `X-YS-Cache: HIT`。使用提前快取時，在 WordPress 載入前送出的命中回應還會帶有 `X-YS-Cache-Engine: early`，交給 WordPress 的請求則會以 `X-YS-Cache-Early` 標示原因。由 WordPress 處理且被排除的表單頁通常顯示 `X-YS-Cache: BYPASS`。上游快取可能一併傳回原來的標頭，請另外檢查上游的狀態。若主機有提供相應標頭，Nginx 命中時可看到 `X-FastCGI-Cache: HIT`。

### 其他頁面快取

其他頁面快取運作時，YS CACHE 不送出也不儲存頁面，訪客不會遇到兩層各自清除的快取。包括 WP Rocket、WP Super Cache、W3 Total Cache、LiteSpeed Cache（YS CACHE 透過整合管理 LiteSpeed 時除外）、Cache Enabler、WP Fastest Cache、Breeze、FlyingPress、Swift Performance、Comet Cache，以及 `WP_CACHE` 開啟時其他外掛留下的 `advanced-cache.php`。SiteGround Speed Optimizer 開啟檔案快取（File-Based Caching）時，或在 SiteGround 主機上開啟動態快取（Dynamic Caching）時也一樣。設定頁會指出是哪一個。這段期間仍可儲存 YS CACHE 的設定。啟用 YS CACHE 時有其他頁面快取在運作的話，等那個快取不在了，管理員下一次打開後台頁面時 YS CACHE 會以當時存好的設定自行開啟。在那之前，設定頁的開關維持開啟，儀表板、外掛頁與 YS CACHE 設定頁會說明是哪個快取在運作；是 YS CACHE 可以取代的快取外掛時也有停用它的按鈕。它的設定不會匯入，請先把它不快取的頁面加到 YS CACHE 的排除規則。不想讓 YS CACHE 開始時，把開關關掉再儲存。多站台網路上 YS CACHE 不會自行開始，其他快取不在了之後請到設定頁開啟。關掉的快取維持關閉，有其他頁面快取在運作時也無法開啟。從 WP Rocket 或 FlyingPress 匯入沒有成功，而您自己停用了那個外掛時，YS CACHE 不會自行開始，因為它不快取的頁面可能會被快取：畫面會再提供匯入，或由您加上排除規則後在設定頁開啟快取。在那之前，Nginx、YS CLOUD、LiteSpeed 與 CDN 也不會存下頁面。匯入只會停用設定來源的那個外掛，還有其他快取外掛在運作時請先停用它。停用那個外掛之前就加過排除規則的話，YS CACHE 照常自行開始。已經在運作的提前快取會卸下。只用本機 HTML 快取時，YS CACHE 也不再改動頁面的 `Cache-Control` 標頭，交給那個快取決定，它才能存下頁面；購物車與結帳頁仍保持私人。有 CDN、Nginx 或 LiteSpeed 整合會快取 HTML 時，頁面仍送出私人標頭，這些共用快取不會存下 YS CACHE 沒有檢查過的頁面。其他快取關閉後，之後的網頁請求會重新接上（最早在卸下 5 分鐘後），由預載補回全新的快取。動態快取只在 SiteGround 的主機上運作，網站搬到其他主機後 Speed Optimizer 仍保留這個設定，這時不影響 YS CACHE。

WordPress 只載入一個 `wp-content/advanced-cache.php`，快取外掛停用時不一定會移除自己的檔案。YS CACHE 認得 WP Rocket、FlyingPress、WP Super Cache、W3 Total Cache、Cache Enabler、Breeze、WP-Optimize、Hummingbird、NitroPack、SpeedyCache、Surge、Super Page Cache、Jetpack Boost、Powered Cache、Simple Cache、Hyper Cache、Seraphinite Accelerator、Speed Optimizer 與 Comet Cache 的檔案。寫這個檔案的外掛已經停用，而且內容和 WP Rocket、FlyingPress、WP Super Cache、W3 Total Cache、Cache Enabler、Hummingbird、SpeedyCache 或 Surge 某個公開版本寫出來的完全相同時，YS CACHE 才會自動刪除它，時機是啟用 YS CACHE、從 WP Rocket 或 FlyingPress 接手，以及快取開著而管理員打開後台頁面時，並以提示說明是哪個外掛留下的。內容有任何不同的檔案，不論是有人改過，還是來自其他外掛或版本，都留給管理員決定；十分鐘內才寫入的檔案也先不刪。之後再啟用那個外掛，它多半會自己寫回來；Hyper Cache 要再儲存一次它的設定。啟用中外掛的檔案一律不刪，外掛正在更新時也不動。

YS CACHE 沒有自動刪除的檔案，儀表板、外掛頁與 YS CACHE 設定頁會顯示它的大小、日期與開頭幾行，並提供「刪除這個檔案並改用 YS CACHE」按鈕。YS CACHE 不保留副本。刪除之後，WP Rocket 或 FlyingPress 在運作時會接著匯入它的設定，再開啟快取。WP Rocket 或 FlyingPress 運作期間，同樣的位置會提供「匯入設定並改用 YS CACHE」。切換沒有成功時，YS CACHE 會重新啟用原本的外掛，並顯示原因。多站台網路不執行以上動作。

### 提前快取

啟用本機 HTML 快取後，YS CACHE 會透過 `wp-content/advanced-cache.php`，在 WordPress 載入前送出公開頁面。開關是「快取設定 → HTML 快取」的「在 WordPress 載入前送出快取頁面」，預設開啟。此功能需要 HTTPS 單站 WordPress、在 `wp-config.php` 啟用 `WP_CACHE`、網站目錄外可寫入的快取目錄，以及可由 YS CACHE 管理的 `advanced-cache.php`。無法運作時，設定頁會顯示提示。

與 WP Rocket 相同，提前快取需要時，YS CACHE 會自行在 `wp-config.php` 開啟 `WP_CACHE`：在設定頁開啟快取時、第一次安裝時、從 FlyingPress 切換過來之後（FlyingPress 停用時會拿掉這一行）、快取開著時停用 YS CACHE 又重新啟用時，以及快取開啟期間之後進入後台時（例如另一個快取外掛停用時把它改成 false）。它在載入 `wp-settings.php` 的那一行正上方加入一行：`if ( ! defined( 'WP_CACHE' ) ) { define( 'WP_CACHE', true ); } // Added by YS CACHE`。因為有 `defined()` 檢查，先載入的檔案（例如 Bedrock 的 `config/application.php`）已經定義時以它為準，也不會出現警告。YS CACHE 不會重複定義：它以 PHP 語法讀取 `wp-config.php`（註解與字串不算），`WP_CACHE` 已經有定義時不做任何修改；唯一的例外是檔案裡只有一個單純的 `define( 'WP_CACHE', false );`（例如 WP Rocket 停用時寫入的那一行），這時就地改成 `true`，並補一個空白讓長度不變，其他請求讀取時檔案後面的內容不會錯開；同時移除 YS CACHE 先前加入的那一行，檔案裡只留一個定義。以條件、運算式或多次定義的方式設定 `WP_CACHE`、找不到唯一一行載入 `wp-settings.php`、檔案或資料夾無法寫入、改寫會改變檔案的擁有者或群組，以及 `wp-content` 裡有其他外掛留下的 `advanced-cache.php` 時，都不會修改檔案；設定頁、控制台與外掛頁會說明原因，設定頁也會說明怎麼自己修改：要加上的那一行，或在 `wp-config.php` 已經定義 `WP_CACHE` 時改那個定義，不要再加第二個。修改檔案後重新載入設定頁，提前快取就會在下一次載入頁面時開始運作，不必再儲存設定。在 Linux 等系統上，檔案以一次替換完成，其他請求不會讀到寫到一半的內容。替換之前會確認新內容已經完整寫進儲存裝置，期間有人改過檔案就不替換。檔案保留原本的權限位元與群組，但 ACL、延伸屬性與 SELinux 標籤不會保留。在 Windows 上則就地改寫，保留檔案的權限（ACL）、擁有者與屬性。停用 YS CACHE 時只移除它加入的那一行；`wp-content` 裡還有其他外掛的 `advanced-cache.php` 時保留這一行，因為那個外掛可能正依賴它。這一行是唯一的定義、前面也沒有載入其他檔案時，改成單純的 `define( 'WP_CACHE', true );`，之後 WP Rocket、Breeze 與 SiteGround Speed Optimizer 會改這一行，不會另外加第二個定義。開發者可以用 `ys_cache_manage_wp_config` 篩選器關閉這整項功能，包括停用時的移除。

另有兩種情況會停用提前快取。已驗證的 CDN 層負責主網域的 HTML 快取時，HTML 回應由該層繼續管理。TranslatePress 官方自動語言偵測會依訪客把同一個網址導向不同語系。靜態 CDN 層會沿用原有的網址改寫與清除設定。

快取目錄預設是伺服器的暫存目錄。WP-CLI、主機排程與其他 PHP 命令列腳本請以網頁伺服器的同一個使用者執行。命令列存取不到快取目錄時（例如以其他使用者執行），YS CACHE 會先卸下提前快取，不繼續送出清不掉的頁面，這段期間由 WordPress 內的快取送出頁面；最近一次這種清除過了大約五分鐘後，下一個網頁請求會自動接回，並重新開始快取，由預載補回。命令列只有以網頁伺服器的使用者執行、而且看到同一個暫存目錄時，才會使用或建立快取目錄；這兩件事 YS CACHE 都從網頁請求得知。還沒有網頁請求時，以 `wp-content` 的擁有者當作網頁伺服器的使用者；PHP 沒有 posix 擴充時則無法分辨使用者。命令列看到的是網頁請求最近使用的暫存目錄、裡面卻沒有快取目錄時，清除沒有東西要清，提前快取照常接著。剛重開機、還沒有網頁請求之前，暫存目錄可能被當成新的，這時的清除可能讓提前快取暫停幾分鐘。PHP-FPM 與命令列使用不同的暫存目錄時（例如私有的 `/tmp` 或獨立的 WP-CLI 容器），命令列的清除會照上面所述卸下提前快取，預載也只會在網頁請求觸發的 WordPress Cron 執行。請在 `wp-config.php` 以 `YS_CACHE_STORAGE_ROOT` 指定兩者都能使用、位於網站目錄外的目錄，兩邊就會使用同一份快取。建議寫絕對路徑。相對路徑依序以網站文件根目錄、WordPress 目錄與它的上一層為基準，取資料夾能用的那一個，不依目前的工作目錄。設定頁會顯示提醒，並註明原因與最近一次發生的時間：使用者不同（請改以網頁伺服器的使用者執行；快取目錄只屬於一個使用者，共用資料夾沒有幫助）、暫存目錄不同（請設定 `YS_CACHE_STORAGE_ROOT`）、命令列用不了快取的根目錄，或網站位址是 http、而 WP-CLI 或以 http:// 呼叫 `wp-cron.php` 的主機排程沒有 HTTPS（請讓主機排程改以 https:// 呼叫 `wp-cron.php`，例如用 curl；WP-CLI 加上 `--url` 仍是 http 位址）。這種執行不會取消預載排程，留給經由 HTTPS 的執行。註明的時間最多晚五分鐘。同一個命令列之後能存取快取時，會清掉它的提醒；命令列用不了快取根目錄的提醒，在同一個命令列（同一個使用者、同一台主機、相同的儲存根目錄設定）能用之後清掉。網頁伺服器改用別的儲存根目錄之後（例如照提示設定了 `YS_CACHE_STORAGE_ROOT`），暫存目錄不同的提醒不再顯示。經由 HTTPS 的請求執行了預載、而且十分鐘內 WP-CLI 與以 http:// 呼叫 `wp-cron.php` 的主機排程都沒有再遇到這個問題時，HTTPS 的提醒會清掉；這種主機排程持續以 http:// 呼叫時，提醒會一直顯示，時間每五分鐘更新一次。關閉預載時也不顯示這則提醒。網頁伺服器其實與命令列是同一個使用者或暫存目錄時（例如剛重開機），提醒同樣不會顯示。其他提醒在最近一次發生的三天後自動消失。

#### 送出範圍

網站本身 HTTPS 主機名稱上的公開 `GET` 或 `HEAD` 請求都可以送出，包括首頁、頁面、文章、商店、分類、商品與各語系網址。後台、REST、Feed、`wp-content`、`wp-includes` 與 `.php` 路徑一律交給 WordPress。購物車、結帳、帳戶頁，以及「排除 → 路徑」中的頁面不會寫入快取，因此也會交給 WordPress；搜尋也是，除非開啟[「搜尋結果也快取」](#搜尋結果)。網站本身的主機名稱取自 WordPress 位址（`home` 選項或 `WP_HOME`）。位址若跟著請求改變（例如以 `$_SERVER['HTTP_HOST']` 組成的 `WP_HOME`，或依網域篩選 `option_home` 的外掛），每個其他主機名稱的請求都會改寫提前快取的設定並清除快取。請把 `WP_HOME` 設成固定值，或在伺服器把其他主機名稱轉址。

Cookie 採排除清單。請求帶有名稱以下列前綴開頭的 Cookie 時，會交給 WordPress：

| 類別 | Cookie 名稱前綴 |
| --- | --- |
| WordPress | `wordpress_logged_in_`、`wordpress_sec_`、`wp-postpass_`、`comment_author_`、`wordpressuser_`、`wordpresspass_`，以及網站實際使用的登入 Cookie 名稱 |
| WooCommerce 購物車 | `woocommerce_items_in_cart`、`woocommerce_cart_hash` 與 `wp_woocommerce_session_`，開啟購物車選項時不排除。前兩個在瀏覽器關閉時消失，工作階段 Cookie 則保留約兩天，所以重開瀏覽器的顧客可能只剩工作階段 Cookie，購物車卻仍有商品 |
| YS CART | `ys_ec_session`（YS CACHE 確認購物車是空的，或網站也送快取頁面給有商品的訪客時除外，見下文）、`ys_ec_session_<scope>`、`__Host-ys_ec_coupon_handoff` |
| 願望清單與商品比較 | `blc_products_wish_list`、`blc_products_compare_list`（Blocksy）、`yith_wcwl_session_`、`tinv_wishlistkey` |
| 幣別與語言 | `woocommerce_current_currency`、`wmc_current_currency`、`woocs_current_currency`、`aelia_cs_selected_currency`、`wcml_client_currency`、`yith_wcmcs_currency`、`trp_language`、`weglot_allow_private` |
| 私人商店連結 | `woo-share`（WooCommerce 即將推出） |
| 付費內容 | `wp-jp-premium-content-session`（看得到付費牆後面內容的 Jetpack 電子報訂閱者） |
| 自訂規則 | 「排除 → Cookie」中的每個前綴 |

其他 Cookie 不影響送出。帶有 `_ga`、`_fbp`、`pysTrafficSource` 等分析 Cookie，或帶有 `PHPSESSID` 等 PHP session Cookie 的訪客，仍會收到快取頁面。剛在 YS CART 下單的訪客也一樣：訂單的鑰匙 `ys_ec_tks_<訂單編號>` 會留到瀏覽器關閉，但只有感謝頁、結帳頁與帳戶頁會讀它，那些頁面都不存。寫入條件較嚴格，詳見下文。「排除」中的 User-Agent 規則也會讓符合的請求交給 WordPress。

訪客留言後，WordPress 會把姓名與電子郵件存在 `comment_author_` Cookie 裡一年，這段期間每個頁面都會交給 WordPress。使用 YS CACHE 的快取、而且沒有其他頁面快取在運作時，這些 Cookie 改為 3 分鐘，與 WP Rocket 相同：訪客仍看得到自己待審核的留言，之後又會收到快取頁面。可用 `ys_cache_comment_cookie_lifetime` 篩選器改成其他秒數。

追蹤參數不會改變頁面內容，YS CACHE 查找快取時會忽略這些參數，與 WP Rocket 相同。內建清單參考 WP Rocket 的清單並補上常見廣告平台：所有以 `utm_`、`hsa_`、`mtm_`、`pk_`、`sfmc_`、`trk_` 開頭的參數，以及 `fbclid`、`gclid`、`gbraid`、`wbraid`、`gad_source`、`msclkid`、`ttclid`、`twclid`、`li_fat_id`、`yclid`、`igshid`、`srsltid`、`mc_cid`、`_gl` 等名稱。告訴 LINE 用哪個瀏覽器打開連結的 `openExternalBrowser` 與 `openInAppBrowser` 也在清單裡。其他名稱可在「額外忽略的查詢參數」每行填寫一個。帶追蹤參數的訪客一樣先快取：直接收到不含參數網址的快取。還沒有快取、而且這次渲染可以寫入時，提前快取會在 WordPress 載入前拿掉這些參數，WordPress 渲染的是乾淨網址，結果就存成乾淨網址的快取。單獨的 `?`、連續的 `&` 這類空段落也一起拿掉。一律不會寫入的請求保留參數，讀取參數的表單照常運作：排除路徑、公開表單路徑、結尾是檔案的網址（例如 `.zip`、`.pdf`）、WooCommerce 與 YS CART 的購物車、結帳與帳戶頁、含英文大寫字母的網址，以及帶有寫入時不接受的 Cookie 的訪客（例如 Cookie 同意選擇，詳見「[寫入條件](#寫入條件)」）。WordPress 載入後才知道不能快取的頁面（例如其他含購物車短代碼的頁面，或依訪客所在地計價的商店），WordPress 收到的網址仍不含這些參數。瀏覽器網址列仍保留參數，前端追蹤程式照常讀得到。這種請求被轉址到站內其他網址時（例如 WordPress 補上結尾斜線，或翻譯外掛轉到瀏覽器的語言），會把參數補回轉址網址。轉到其他主機名稱的轉址（例如某個語言自己的網域）維持原樣。頁面若從其他來源印出被拿掉的參數，這次渲染仍不寫入，例如程式先存下了原始網址，或以 `filter_input()` 讀取請求。比對範圍包括：整段參數（例如 `utm_source=fb`，原樣或 URL 編碼），參數名稱底下的表單欄位或 JSON 值，以及出現在頁面任何地方的識別碼（例如 `fbclid` 點擊 ID 或 Klaviyo 的 `_kx`）。單獨出現的活動值（例如同時是頁面 slug 的 `utm_campaign` 值）、網域（例如 `www.google.com`）或含空白的文字不影響寫入。提前快取關著時，WordPress 內的快取也會把乾淨網址的副本給帶追蹤參數的訪客；他先來時那一頁不會寫入，公開表單路徑上的頁面則一律帶著參數交給 WordPress。只加入 PHP 不需要的參數，推薦、優惠券與幣別連結必須交給 WordPress。

大多數網站的每個網址只有一種正確寫法，結尾有斜線或沒有斜線，另一種寫法由 WordPress 轉址，例如 `/product/soap` 轉到 `/product/soap/`。這種轉址平常也要載入整個 WordPress。那一頁已經在快取裡時，改由提前快取直接送出：同樣是 301、同一個目的網址，並保留追蹤參數。YS CACHE 每次存好頁面，都會問 WordPress 另一種寫法會不會轉到這一頁，所以外掛用 `redirect_canonical` 篩選器改變或取消這個轉址時照樣有效。詢問排在頁面送出之後，是這次請求的最後一步，篩選器印出或送出的內容都不會到訪客那裡；篩選器自己轉址或直接結束請求時，另一種寫法照舊由 WordPress 回答。由提前快取送出的轉址不會執行 `wp_redirect` 與 `wp_redirect_status` 篩選器。其他情況照舊交給 WordPress：那一頁不在快取裡、網址帶有其他參數、語言依訪客偏好決定的頁面，以及不會收到快取頁面的訪客。只替另一種寫法設定的轉址規則（例如 `/product/soap` 轉到別的頁面，而 `/product/soap/` 仍然存在），在 `/product/soap/` 有快取的期間不會生效；這種規則請寫成兩種寫法都適用。

有些查詢參數決定頁面顯示的內容，YS CACHE 會依參數值各存一份，與 WP Rocket 的 cache query strings 相同。YS CART 啟用時，它的 `product`、`ys_ec_cat`、`ys_ec_page` 固定列入；沒有 YS CART 時，這些名稱屬於其他外掛（例如 WooCommerce 一般固定網址的 `?product=`），這種請求原樣交給 WordPress；若在下方自行列入，就和其他列入的參數一樣快取。YS CART 關閉商品或分類的友善連結，或 slug 含有小寫英文字母、數字、連字號與底線以外的字元（例如中文）時，會用 `?product=` 或 `?ys_ec_cat=` 連結。只有 YS CART 自己會連結的網址形狀、而且參數值指向存在的內容時才寫入。`product` 單獨出現、不帶其他參數，值與 YS CART 在商品連結與預覽中替可購買商品產生的寫法相同；`ys_ec_cat` 單獨出現或搭配 `ys_ec_page`，值與 YS CART 在分類連結中替可直達分類產生的寫法相同。這兩個參數只在 YS CART 商店頁接受（YS CART 沒有設定商店頁時，是含商店短代碼的頁面，與 YS CART 的連結相同），友善網址的商品或分類頁不接受（YS CART 在那裡以網址本身為準）。`ys_ec_page` 必須是 YS CART 的分頁標示為目前頁的頁碼，第 1 頁也一樣。大小寫不同、前置 0、YS CART 以 slug 連結的商品卻用數字 ID、已有友善網址的商品用 `?product=` 等別名都不寫入；YS CART 的限流訊息也不寫入，自行加入的參數也一樣。WooCommerce 的「預設顧客位置」是「地理位置（支援頁面快取）」時，`v` 也列入，與 WP Rocket 相同。這時 WooCommerce 會把沒有 `?v=` 的商店頁面轉址到加上 `?v=` 與訪客所在地短雜湊的同一網址，只渲染雜湊相符的網址，所以每個值就是一個所在地的頁面。只有 WooCommerce 替這位訪客算出的雜湊本身會寫入：WooCommerce 比對前會先去掉空白、標籤與百分比編碼字元，所以多了這些字元的雜湊也會接受，這種網址交給 WordPress、不寫入。搜尋引擎的爬蟲會收到這些快取，但不會產生快取：瀏覽器名稱含 `bot`、`spider` 或 `crawl` 的訪客，WooCommerce 不判斷所在地，也不載入把其他訪客轉到自己所在地的腳本。瀏覽器已經記下另一個所在地的訪客（例如點開別國朋友分享的連結）會交給 WordPress，由 WooCommerce 轉到自己的所在地；它的腳本只在所在地與記下的不同時才轉址，不會處理這種訪客。這種商店即使依訪客所在地計稅也照常快取，本文其他地方說的「依訪客所在地計價的商店」不包括它們。網站的程式移除了 WooCommerce 的轉址、價格又含稅時，沒有 `?v=` 的頁面不寫入，因為網址看不出是哪個所在地的價格。預載無法預熱這些頁面：預載請求不帶 `?v=`，WooCommerce 每個都轉址，設定頁會列成轉址頁，快取改由訪客的瀏覽填入。其他參數可在「另外快取的查詢參數」每行填寫一個，名稱只能有小寫英文字母、數字、連字號與底線，而且必須與網址完全相同。加入的參數每個值都會各存一份，只加入值的種類有限的參數。參數值依 PHP 讀取的方式比對：`+` 與 `%20` 都是空白，百分比編碼不分大小寫。把參數名稱編碼，或把參數值裡的英數字、`- . _ ~` 編碼的寫法（例如 `%63olor=red`、`?product=abc%2Dsoap`），已有一般寫法的快取時照常收到那份快取；沒有快取時原樣交給 WordPress、不寫入，因為 WordPress 會把請求的網址印進頁面（例如 TranslatePress 的語言連結）。同一參數出現兩次、帶有其他查詢參數，或帶有超過 32 個追蹤參數的請求，會交給 WordPress。清除某個路徑時，該路徑所有參數值的快取一起清除。

YS CACHE 會為每個頁面分別儲存桌機與手機版本，判斷方式與 WordPress `wp_is_mobile()` 相同，部分佈景主題與外掛會依此輸出不同內容。有 `Sec-CH-UA-Mobile: ?1` 時視為手機。沒有此提示時，User-Agent 含 `Mobile`、`Android`、`Silk/`、`Kindle`、`BlackBerry`、`Opera Mini` 或 `Opera Mobi` 即為手機。開啟 YS TranslatePress Addons 的語言建議時，每個建議語言也會各有一份快取。

網站是響應式設計、每種裝置輸出的頁面都相同時，可以在「快取設定 → HTML 快取」開啟「電腦與手機共用同一份頁面」。每頁就只產生一次、只存一份，頁面有幾千頁的網站最有幫助。手機使用電腦版的那一份：YS CACHE 產生共用的頁面時，`wp_is_mobile()` 會回傳 false，外掛與佈景主題在載入時就判斷也一樣。不快取的請求（例如購物車、結帳、REST 與送出表單）仍依訪客自己的裝置。預設關閉，因為有些佈景主題與外掛會替手機輸出不同的內容。變更這個選項會清除已快取的頁面。

##### 搜尋結果

搜尋預設每次都交給 WordPress。搜尋很慢的網站（例如有幾千件商品的商店）可以在「快取設定 → HTML 快取」開啟「搜尋結果也快取」，下一位搜尋相同字詞的訪客就能馬上看到結果。

- 適用 WordPress 的搜尋網址（`?s=…`），包括 WooCommerce 的商品搜尋（`post_type`）與 Blocksy 佈景主題的搜尋框（`ct_post_type`），以及結果的其他分頁。帶有其他參數的搜尋（例如篩選或排序）交給 WordPress，`/search/字詞/` 這種寫法的網址也是。
- 每組字詞各存一份，最多一小時；快取效期較短時以快取效期為準。
- 結果裡的商品或文章改變時，會和[顯示它的其他頁面](#顯示這些內容的其他頁面)一樣清除。其他搜尋結果保留，清除首頁時也保留。新上架的內容最多一小時後才會出現在已經存好的結果裡。「清除全站快取」會清除全部搜尋結果。
- 搜尋結果另外放：最多 512 份或 64 MB；用 `YS_CACHE_STORAGE_ROOT` 指定自己的目錄時是 4,096 份或 512 MB。大量不同的搜尋（例如機器人）只會互相取代，不會擠掉其他頁面。
- 登入的會員，以及帶有略過快取的 Cookie 的訪客，一律即時搜尋。搜尋結果不預載，也不交給 CDN 或伺服器快取。

「對購物車內有商品的顧客也送出快取頁面」預設開啟，與 WP Rocket 相同：購物車內有商品或帶 WooCommerce 工作階段的顧客也收到快取頁面，頁面載入後由 WooCommerce 購物車片段（cart fragments）更新迷你購物車。購物車、結帳與帳戶頁一律不快取，也不會從這些顧客的渲染寫入快取。在這項預設之前就存過設定的網站保留原本的選擇。若佈景主題會在商品目錄頁顯示隨購物車變動的價格、折扣或訊息，或在每一頁放 WooCommerce 自己的登入或註冊表單（例如部分帳號彈窗），請關閉這個選項。WooCommerce 把這種表單的安全碼綁定顧客的工作階段，所以在快取頁上，帶工作階段的顧客第一次送出不會有反應，第二次才會登入；WP Rocket 也一樣。關閉後，購物車內有商品或帶 WooCommerce 工作階段的顧客都交給 WordPress。清空購物車或下單後，WooCommerce 會保留工作階段約兩天。

WooCommerce 的購物車片段程式會在每個瀏覽器分頁的第一頁向伺服器要迷你購物車（`?wc-ajax=get_refreshed_fragments`），平常每次都要完整執行 WordPress 與 WooCommerce。購物車是空的訪客拿到的回應通常人人相同，所以 YS CACHE 會存下來，在 WordPress 載入前就送出。WP Rocket 也快取同一個回應，但要等 WordPress 啟動之後。購物車內有商品或帶 WooCommerce 工作階段、帶排除清單裡的 Cookie，或請求來自其他網站的訪客，不論購物車選項如何，都由 WooCommerce 即時產生。重開瀏覽器的顧客只剩工作階段 Cookie，購物車卻可能仍有商品：即時的回應會顯示這些商品，並補回 WooCommerce 的購物車 Cookie。WP Rocket 只看兩個購物車 Cookie，會送給這種顧客空的迷你購物車。只有購物車是空的、回應也通過與頁面相同的檢查時才會寫入，檢查的是片段解碼後的 HTML：沒有設定購物車、工作階段或排除清單裡的 Cookie（包括以 `ys_cache_personal_response_cookies` 加入的名稱），沒有印出新發的 Cookie 值或這位訪客自己的請求值，除了編碼與來源（Origin）之外不依請求標頭而變，`ys_cache_allow_html` 也沒有否決這段 HTML。請求只能帶購物車片段程式送出的內容，渲染時也不帶訪客的 `Referer`。依訪客所在地改變價格或幣別的商店、外掛讓每位未登入訪客各有自己 nonce 的網站，以及排除首頁的網站，片段和頁面一樣即時產生。存下的片段壽命與首頁相同（從片段寫入時起算，與首頁的副本各自到期），同樣套用「依路徑縮短 HTML 快取時效」與 nonce 有效期的上限。首頁的片段依裝置分開儲存，清除首頁或全站時一併清除。TranslatePress 的語言首頁（例如 `/en/`）照樣即時產生，因為 TranslatePress 在自己的輸出緩衝裡才完成這些回應；預設語言也加子目錄時，所有片段都不快取。使用 Polylang 時，網站本身網域上的網址固定顯示一種語言，才會快取片段：語言由網址目錄或子網域決定、而且預設語言不加前綴也不放在子網域，或每個語言各自一個網域。語言由內容決定，或預設語言也加前綴、也放在子網域時，Polylang 依訪客的 Cookie 或瀏覽器語言決定回應的語言，片段照樣即時產生。使用 Weglot 或 Linguise 時也一樣，因為它們依訪客所在的頁面決定回應的語言。

YS CART 的工作階段 Cookie 看不出購物車有沒有商品，所以開過一次購物車的訪客原本每一頁都會交給 WordPress。現在 YS CACHE 會在 WordPress 開始渲染頁面時、REST 回應中與轉址前，以 YS CART 的唯讀查詢確認購物車。購物車是空的時，會設定 `ys_cache_empty_cart`。這個值由該工作階段導出，不含工作階段本身。提前快取看到相符的值，就送出快取頁面給這位訪客。購物車一有商品或換了工作階段，YS CACHE 就移除這個 Cookie；提前快取停用期間，或 YS CART 執行時沒有唯讀查詢，也會移除。訪客回到 WordPress，頁首的購物車數量照常即時渲染。工作階段出現後的第一個這類 WordPress 回應會設定 Cookie。頁面渲染中才建立的工作階段（例如頁首的購物車圖示建立的），在替提前快取產生的頁面會隨同一個回應拿到，因為整頁完成後才送出；其他頁面（例如購物車頁）要到下一頁才拿到。只有瀏覽頁面或其他讀取的回應會設定這個 Cookie。可能改變購物車的請求（例如移除最後一件商品）不會設定，因為另一個改變可能正在路上；下一頁由 WordPress 產生時才設定。這個 Cookie 的效期是一小時，到期後會再經過一次 WordPress 渲染。所以就算某個回應遺失了（例如按下加入購物車後馬上離開），頁首購物車最多一小時顯示舊的數量。YS CART 其他購物車範圍（`ys_ec_session_<scope>`）仍交給 WordPress。偽造這個 Cookie 只會改變偽造者自己看到的頁面。若要像以前一樣讓帶有 YS CART 工作階段的訪客一律交給 WordPress，請在「排除 → Cookie」加入 `ys_ec_session`。

**購物車有商品的訪客（YS CART 3.0.7 以上）。** 開啟「對 YS CART 購物車內有商品的訪客也送出快取頁面」後，這些訪客也會收到快取頁面。預設關閉。件數由 YS CART 在瀏覽器裡依它自己的 Cookie `ys_ec_cart_mark` 印出，打開購物車時才載入商品。YS CACHE 存頁面時會問 YS CART 快取頁能不能給他們看（`ys_ec_page_cache_cart_visitors` 篩選器，答案整個網站一樣），也確認頁面上有印件數的那段腳本。兩者缺一的副本只給其他訪客，有商品的訪客照舊交給 WordPress；記號不見或不完整的訪客也一樣。為這些訪客產生的頁面一律不存。請不要讓其他外掛延後或合併 `<head>` 裡含有 `ysEcCartPage` 的那段腳本：延後執行時，件數會晚一點才出現；搬到別的檔案時，這些訪客就不再收到快取頁面。佈景主題或其他外掛會在一般頁面顯示隨購物車變動的價格或訊息時，請保持關閉。

YS CART 以 PHP 記下訪客從哪裡來，並寫進訂單。3.0.6 起也在瀏覽器裡記一份，所以訪客從快取頁進站時，訂單的來源仍然正確。由這次造訪填入快取時，YS CACHE 會在 WordPress 載入前拿掉活動參數，但仍會交給 YS CART。3.0.6 以前的版本，在頁面由提前快取送出時記不到來源，和其他在 WordPress 之前送出頁面的快取一樣，所以從廣告進站的訂單可能記成直接造訪。瀏覽器裡的分析程式不受影響。

帶有 `Authorization`、`X-WP-Nonce`、AJAX 的 `X-Requested-With: XMLHttpRequest`、`Origin`、`Range`、請求本文或語系覆寫標頭的請求會交給 WordPress。「[翻譯外掛](#翻譯外掛)」列出兩個另外各存一份的語言標頭。重新整理、`Cache-Control: no-cache` 與 `Pragma` 請求標頭，以及條件式請求都可以由快取送出。

描述請求的代理標頭必須與網站的主機名稱、HTTPS 與連接埠一致，渲染結果才會寫入快取。這些標頭包括 `X-Forwarded-Host`、`X-Host`、`X-Original-Host`、`X-HTTP-Host-Override`、`X-Forwarded-Proto`、`X-Forwarded-Scheme`、`X-Scheme`、`X-Url-Scheme`、`X-Forwarded-Ssl`、`Front-End-Https`、`X-Forwarded-Port`，以及 `Forwarded` 的 `host` 與 `proto`。標頭不一致的請求仍可收到快取頁面，但這次渲染不會寫入。例外是轉送的主機正好是 TranslatePress Multiple Domains 的語言網域：WordPress 會以該語言產生頁面，所以這種請求交給 WordPress。否則信任這些標頭的佈景主題或外掛，可能把別的主機或 `http` 連結寫進共用快取。

#### 寫入條件

YS CACHE 只用乾淨的 WordPress 渲染結果或預載請求寫入快取。請求須為網站 HTTPS 主機名稱上的 `GET`，訪客未登入，查詢字串只能有另外快取的參數（追蹤參數已由提前快取拿掉），沒有排除清單中的 Cookie。`PHPSESSID` 這類 PHP session Cookie（PixelYourSite 在搜尋這類不會快取的請求設定）和 WP Rocket 一樣接受，但只有渲染期間沒有程式開啟這個 session 時才寫入：寫入用的渲染已請 PixelYourSite 不要開啟，若其他外掛開啟了這位訪客的 session（即使唯讀），這次渲染就不寫入。其他 Cookie 只能是下列幾種，它們不會改變頁面內容：

- 分析與廣告 Cookie：`_ga`、`_gid`、`_gat`、`_gcl_`、`_fbp`、`_fbc`、`_clck`、`_clsk`、`_uet`、`_pin_`、`sbjs_`，TikTok 的 `_ttp`、`_tt_enable_cookie`、`ttcsid`、`ttclid`，LINE Tag 的 `__lt__`，以及 `pys_`、`pbid` 等 PixelYourSite Cookie
- `ys_ec_src_attr`：YS CART 在結帳前用它記住訂單來源
- WooCommerce 的 `woocommerce_geo_hash`：只有 WooCommerce 的地理定位腳本讀取
- 翻譯外掛記住訪客語言或曾經轉址的 Cookie：Polylang 的 `pll_language`、`linguise_lang`、Weglot 的 `WG_CHOOSE_ORIGINAL`、GTranslate 的 `gt_auto_switch` 與 `conveythis-autoredirected`
- 第三方腳本在瀏覽器裡設的訪客編號：WiserReview 的 `WR_UNQ_VID` 與 `WR_ACT_ARR`、Brevo 的 `sib_cuid`、WPForms 的 `_wpfuuid`、Advanced WC Analytics 的 `awca_ga4_session_id`。名稱要完全相同。Brevo 的 PHP 會讀 `email_id`、`session_id` 與 `tracking_email`，帶著這三個的訪客不補快取。
- 最近看過的商品：WooCommerce 的 `woocommerce_recently_viewed`（JetWooBuilder 與 Blocksy 也用它）與 Smart Search for WooCommerce 的 `se-recently-viewed-products`。名稱要完全相同。PHP 會讀這份清單，也可能印在頁面上，所以可能寫入快取的頁面，從 `parse_request` 起外掛就看不到它：存下的頁面和新訪客會看到的相同。只有單一商品頁的 `template_redirect` 期間看得到，上面這些外掛就在那時把這件商品加進訪客自己的清單；在其他時機才加的外掛看不到清單，會重新開始一份。外掛若在更早的時候讀走清單、之後把編號印在頁面上，兩件以上商品的清單認得出來，順序相同或相反、哪一種寫法都算（例如 `16,15`、`["16","15"]`、網址裡的 `ids=16%7C15`），那一頁不寫入。認不出來的有兩種：只有一件時是單獨的商品編號，和頁面上的其他編號沒有分別；印成一張張商品卡片時，編號隔得太遠。外掛會這樣印的話，請以 `ys_cache_allow_html` 篩選器回傳 `false`。一定不會存的頁面（例如我的帳號）照舊顯示他自己的清單。做完才確定不能存的頁面（例如外掛在樣板裡送出不可快取的標頭），清單是空的。
- 透過 `ys_cache_writer_cookie_prefixes` 篩選器加入的名稱。排除清單裡的 Cookie（例如 YS CART 的工作階段）加了也不接受：頁面上有那位訪客購物車的內容

`Accept` 或 `Content-Type` 標頭列出 JSON 或 XML 的請求可以收到快取頁面，但渲染結果一律不寫入：瀏覽器開頁面不會這樣送，WordPress 會當成索取資料的請求，有些外掛因此不會完整處理頁面，例如 Weglot 可能不翻譯。送出 `Vary: Accept` 或 `Vary: Content-Type` 的頁面會對這種請求回別的格式，例如 ActivityPub 外掛的作者頁與文章會給 Mastodon JSON：這種頁面的這類請求交給 WordPress，不送快取頁面。

提前快取採「先快取、再排除」。回應須為完整的 `200` HTML 頁面：購物車為空、沒有 WooCommerce 通知，且其他外掛沒有送出 private 或 `no-store` 快取標頭。表單、登入視窗與 WordPress 訪客 nonce 都和其他內容一樣快取：未登入訪客的 nonce 人人相同，而每份快取在 nonce 有效期的一半內就會到期。渲染時設定的 Cookie（例如 PHP session，或購物車是空的 WooCommerce、YS CART 工作階段）只會給觸發渲染的訪客，共用快取永遠不帶 Cookie。可能寫入快取的渲染和預載一樣不帶訪客的 `Referer`，WPForms 等表單因此不會印出這位訪客從哪裡來。也不帶 `X-Requested-With`：LINE 與 Facebook 在 Android 的內建瀏覽器會送這個標頭，而 iubenda 看到它就不封鎖腳本。這類渲染開啟 PHP session 時不送 `session.cache_limiter` 的固定禁止快取標頭，所以只有外掛自己送出的 private 或 `no-store` 標頭會阻止寫入。其他會阻止寫入的標頭包括：編碼與請求類型以外的 `Vary`、HTML 以外的內容類型、`Content-Disposition`，以及帶 nonce 的 Content Security Policy。已連線的 Jetpack 會在每個頁面送出 `Vary: accept, content-type`，ActivityPub 外掛會送出 `Vary: Accept`；提前快取只存瀏覽器一般請求頁面時拿到的內容，也不把這份快取送給索取 JSON 或 XML 的請求，所以這些頁面照常寫入，命中時送出 `Vary: Accept-Encoding`。伺服器快取、LiteSpeed 與 CDN 不一定依 `Accept` 標頭分開存放，不接收這些頁面。CDN 快取 HTML 時提前快取關閉，改由本機快取存放；由 Nginx、YS CLOUD 或 LiteSpeed 快取 HTML 的網站，YS CACHE 自己不存 HTML，這些頁面不快取。`Server-Timing`、`Link` 或外掛自己的 `ETag` 這類標頭沒有影響，在頁面渲染期間才送出也一樣，命中時也不會重播。外掛把同一個標頭以相同的值送了兩次時只存一次；同一個標頭有兩個不同的值時不寫入。頁面的內嵌腳本或樣式帶 nonce，或以 `<meta>` 宣告帶 nonce 的 Content Security Policy 時不寫入，因為那個 nonce 只屬於這一次回應。外部腳本上固定的 `nonce` 屬性（例如 Facebook 粉絲專頁外掛的嵌入碼）在沒有這種政策時沒有作用，不影響寫入。永遠不能寫入的回應標示為 `X-YS-Cache: BYPASS`；只是這次沒寫進去的回應（例如渲染期間頁面被清除）維持 `MISS`，下一次造訪就會寫入。

存下的是訪客收到的頁面，也就是其他外掛改完 HTML 之後的結果：阻擋追蹤碼的 Cookie 同意外掛、翻譯外掛、Autoptimize，以及改寫圖片、CDN 或 https 網址的外掛。佈景主題或外掛以 `flush()`、`ob_flush()` 提早送出頁面開頭，不影響快取。渲染期間執行過 `wp_die()`、其他外掛把 YS CACHE 在 WordPress 載入前開啟的輸出緩衝換成自己的，或 HTML 超過 2 MB 時不寫入，訪客仍會照常收到頁面。

YS CACHE 只替可能寫入的網址開啟這個緩衝。程式一次送出整個檔案時（例如 `readfile()`），PHP 會先把它全部收進緩衝，大檔案需要好幾倍的記憶體，記憶體上限不夠時下載會失敗。結尾是檔案的網址（例如 `.zip`、`.pdf`）與排除的路徑不會開啟這個緩衝，也保留追蹤參數，不必再開一層緩衝把參數補回轉址網址。網站若在看起來像頁面的網址上以 PHP 送出大檔案，請把該路徑加入「排除」。

有些外掛對爬蟲會少輸出一些內容，有些對站方封鎖的 IP 也是。開啟自動翻譯時，TranslatePress 預設不替爬蟲翻譯新的文字（「封鎖爬蟲」）；iubenda 不替爬蟲封鎖追蹤腳本；Cookie Notice 可能不顯示同意聲明，PixelYourSite 與 Advanced Ads 可能不輸出追蹤程式碼或廣告。這種頁面不寫入，其他訪客不會收到。下一位訪客或預載會填入快取，之後爬蟲也會收到這份快取。使用 PixelYourSite 或 Advanced Ads 封鎖 IP 的訪客和其他人一樣會收到快取頁面，裡面有追蹤程式碼或廣告。

Password Protected、LightStart、Maintenance、Minimal Coming Soon 或 WP Maintenance 讓網站暫不開放時，有些請求仍會拿到一般頁面：來自外掛清單上 IP 的請求，以及外掛允許的搜尋引擎。這種頁面不寫入，所以不會變成每個人都看得到；外掛仍對所有訪客開放的網址照常快取。

渲染帶有某位訪客的狀態時不會寫入：登入、購物車內有商品、幣別、語言或願望清單的 Cookie，「Cookie 排除」列出或透過 `ys_cache_personal_response_cookies` 篩選器加入的名稱，或任何新 Cookie 的值被印在頁面上。頁面也不能印出這位訪客自己的請求值：表單智慧標籤填入的 `_ga`、`_fbc` 等 Cookie 值、印在屬性或內文中的訪客 IP，或 PHP session 裡的值（例如 CSRF 權杖）。`192.168.1.1` 這類私有、迴路與鏈路本地位址屬於代理與內部網路，不是訪客身分，頁面印出這類位址仍會寫入。只存著這一頁自己網址的 Cookie 也不算（有些流量來源與登入外掛在每一頁都會記下）：每位訪客的值都相同。別的頁面的網址仍然算，因為它說明這位訪客從哪裡來。寫成 `::ffff:198.51.100.23` 的 IPv4 訪客位址視同該 IPv4 位址。同一頁會改由沒有這些值的渲染（例如預載）寫入。渲染時建立的 WooCommerce 工作階段，若頁面含 `woocommerce-…-nonce` 欄位或 Store API 的 `Cart-Token` 也不會寫入，因為兩者都屬於該工作階段。YS CART 訪客權杖、PixelYourSite 的顧客資料與 JetFormBuilder 的 CSRF 權杖同樣不會寫入。404、Feed、預覽、密碼保護內容、購物車、結帳和帳戶頁面一律不寫入；搜尋只在開啟[「搜尋結果也快取」](#搜尋結果)時寫入。每位訪客都能讀取共用快取，但任何訪客的狀態都不會寫進去。

這些檢查是在頁面裡尋找訪客自己的值，因此有其限制：只比對 12 個字元以上的值，電子郵件地址則比對 6 個字元以上。較短的值（例如存在 session 裡的名字）或經頁面轉換過的值無法偵測。帶有其他 session 或未知 Cookie 的請求一律不會寫入，但可以讀取既有的公開快取。外掛若不開啟 PHP session、直接以 PHP session Cookie 查詢訪客資料，無法偵測；請把它的頁面加入「排除」。把 `PHPSESSID` 加入「排除 → Cookie」也可以，但所有帶這個 Cookie 的訪客都會交給 WordPress。訪客送出不會快取的請求（搜尋、排序或篩選、加入購物車、表單）後，PixelYourSite 就會設定它，這位訪客之後開的每一頁都交給 WordPress。只在找不出是哪些頁面時才使用。會員或登入外掛若以自己的 session Cookie 顯示會員狀態，須把該 Cookie 加入「排除 → Cookie」。替未登入訪客個人化頁面的外掛，須送出 `Cache-Control: private` 或 `no-store`，或將頁面加入排除。WooCommerce 送出的迷你購物車片段回應本身一律是 private 與 `no-store`，這些標頭無法讓片段不進快取：請排除首頁，或以 `ys_cache_allow_html` 否決這個回應。

`ys_cache_allow_html` 與 `ys_cache_personal_response_cookies` 的回呼在 PHP 送出完成的頁面時執行，也就是在輸出緩衝裡。PHP 不允許在這時再開新的輸出緩衝，所以回呼不可以呼叫 `ob_start()`，也不可以呼叫會用到它的函式，例如 `do_shortcode()` 或 `wp_nav_menu()`（短代碼或選單外掛可能用到），否則訪客會收到空白頁。回呼丟出例外時，頁面照常送出、這次不寫入，錯誤記在 PHP 錯誤紀錄。

快取存放在網站目錄外並以 gzip 壓縮。每次命中都會檢查完整性雜湊，並重播原始回應中相容的安全標頭。

提前快取每個網站約可存放 8,000 份副本，最多 1 GB。用 `YS_CACHE_STORAGE_ROOT` 指定自己的目錄時，約可存放 65,000 份、最多 8 GB，因為伺服器的暫存目錄常常放在記憶體裡。每頁有電腦版與手機版各一份（共用同一份時只有一份），每個翻譯頁網址、每個另外快取的查詢參數值，以及 Linguise 或 GTranslate 抓取的每種語言都會再增加副本。沒有空間時，新的副本會取代最舊的副本，較少造訪的頁面因此會更常重新產生。提前快取也會記住逐頁清除過哪些頁面：半天內清除超過大約 10,000 個不同的網址時（例如匯入時更新了所有商品），會全部重新開始，所有頁面都要再產生。更大的匯入大約每 10,000 個網址重新開始一次。指定自己的目錄時大約是 50,000 個。「自動清除」底下的清單會寫逐頁清除的頁面太多。

#### 效期上限

每份快取依快取效期或「排除」中較短的路徑效期到期，最長不超過 12 小時。快取頁面內含訪客用的 WordPress nonce，例如加入購物車、AJAX 搜尋與 REST 請求。WordPress 會在 nonce 建立時所在的半個 `nonce_life`，以及接下來的半個 `nonce_life` 內接受它。以預設一天的 `nonce_life` 計算，未滿 12 小時的頁面內的 nonce 一定仍然有效。

YS CACHE 將每份快取限制在 `nonce_life` 的一半減五分鐘，預設為 42,900 秒。縮短 `nonce_life` 的網站，上限也會跟著縮短。效期設定最多可填 43,200 秒，預設為 28,800 秒。到期的快取會由預載或下一個乾淨的造訪補回。

程式碼也可以只縮短某一個 nonce 動作的有效期。YS CACHE 會記下頁面產生時用到的每一個 nonce，只縮短該頁的快取效期。訪客拿到快取頁面時，其中的 nonce 至少還有五分鐘有效；有效期很短時，則至少還有一半的有效期，與 WordPress 對沒有快取的頁面保證的相同。有效期不是正數時，該頁不會寫入。WordPress 內的本機快取、交給伺服器的快取、LiteSpeed 與 CDN 則把這種頁面存到該 nonce 目前這半個有效期結束為止。

`nonce_life` 篩選器是程式碼，不是快取設定。新增或修改之後請清除全站快取，讓依舊有效期存下的頁面重新產生。

#### 預載

開啟「預載公開頁面（桌機與手機）」後，WordPress Cron 會在背景產生公開頁面，訪客很少遇到空的快取。預載範圍包括首頁、WooCommerce 與 YS CART 的商店頁、文章列表頁，以及購物車、結帳、帳戶、YS CART 私有頁與排除路徑以外的已發布頁面。也包括所有公開分類法中有內容的分類、YS CART 分類、已發布的 WooCommerce 與 YS CART 商品，以及全部已發布文章與公開的自訂內容類型。佈景與頁面產生器登記成公開類型的版面區塊與範本沒有自己的頁面，不列入。YS CART 商品網址取自它的商品 sitemap，與搜尋引擎看到的標準網址相同。在「預載這些頁面」可以取消不需要預載的頁面種類，例如大型部落格的文章或標籤：首頁、商店頁、文章列表頁、頁面、文章、WooCommerce 商品與商品分類（網站有 WooCommerce 品牌時也包括品牌）、YS CART 商品與分類、其他分類、標籤、其他內容類型，以及網站地圖（sitemap）列出的其他頁面。取消的頁面在訪客開啟時仍會照常快取，只是預載不產生它們，清除之後也不會重新產生。使用 TranslatePress 時，每個網址後面會接著它的各語言網址；每個發布語言都有自己的網址時（例如預設語言也加子目錄），原網址只會轉址到它們，所以不列入。TranslatePress 的「不翻譯特定路徑」設定例外：不翻譯的頁面只列入原網址，因為各語言的網址都會轉址到它；選「只翻譯特定路徑」時，有翻譯的頁面也保留原網址。使用 Polylang 時，所有語言的內容都會列入，包括每種語言的首頁。超過 2,000 個網址時，優先保留首頁、頁面、分類與商品，其次是較新的文章，然後是標籤，網站地圖列出的其他頁面排在最後。YS CART 以 `?product=` 或 `?ys_ec_cat=` 連結的商品與分類，和其他頁面一樣預載。帶有其他查詢字串的網址無法提前送出，預載會略過，設定頁會顯示數量並舉例。可用 `ys_cache_preload_paths` 篩選器調整清單。每個網址各以桌機與手機請求一次，兩者的 User-Agent 都以 `YSCachePreload/1` 結尾。請求不帶 Cookie，並帶有簽章的 `X-YS-Cache-Preload` 標頭，因此一定會交給 WordPress。

背景工作每分鐘執行，一次送出一個請求，每輪最多 40 秒，最多產生「每分鐘頁數」頁，第一個請求之後每個請求之前先等待「請求間隔（秒）」，同一頁的桌機與手機請求之間也一樣，與 WP Rocket 相同。預設與 WP Rocket 相同：每分鐘最多 45 頁、請求間隔 0.5 秒。每頁要兩個請求（電腦與手機共用同一份時只要一個）、每輪最多 40 秒，所以實際速度取決於間隔與伺服器產生頁面的時間：間隔 0.5 秒時，即使產生頁面不花時間，每輪最多也只有約 40 頁，伺服器較慢時更少。想預載得更快，請縮短間隔；主機規格較小或較忙時，請調低頁數或拉長間隔。只儲存預載設定時，已快取的頁面都會保留，並排入一次整批預載，只重新產生過期的頁面。仍然新鮮、不必請求的頁面不算在內。仍然新鮮的頁面會略過；以 10 小時效期為例，剩不到 90 分鐘時才重新產生。有兩個回應超過 10 秒、連線失敗，或伺服器回應 403、429、503 等狀態時，該輪會提早結束。預載也會參考平均回應時間，與 WP Rocket 相同：頁面平均超過 2 秒才回應時，每輪最多產生的頁數會減少，平均 5 秒時約為「每分鐘頁數」的三分之二，10 秒以上約九分之一，但至少 5 頁。每輪的 40 秒不變：一次只送一個請求，頁面再慢，也只有一個 PHP 程序忙著產生頁面。PHP 用掉記憶體上限的 90% 時，該輪也會停下。每個頁面的每種裝置最多嘗試兩次。兩種裝置都失敗的頁面，6 小時內的補件會略過。清除全站時，會在其他頁面之後重新檢查這些頁面，所以整站的轉址結束後，預載不會被這段時間卡住。預設顧客位置是「地理位置（支援頁面快取）」的商店例外，因為每個網址都只會再得到同一個轉址。更新外掛時也會清除這份紀錄，修正後的頁面馬上重新嘗試。轉址與不存在的頁面不算錯誤，會直接略過，設定頁會列出最近 5 筆與轉址目標。儲存設定、開啟預載及全站清除後會排入所有網址。全站清除後每一頁都要重新產生，所以預載從首頁重新開始；只有上次整批預載之後單獨清除的頁面排在它前面。單頁清除只排入被清除的網址，以及上次整批預載中這些路徑的參數網址（例如被清除的商店頁上 YS CART 的 `?product=` 頁面）。另有補件每半個效期執行一次（介於 5 分鐘到 1 小時），頁面到期前就會換新。「快取設定 → HTML 快取」會顯示佇列、上次執行結果、最近一次錯誤與已儲存的快取。每次整批預載完成後，也會顯示預載網址中實際有桌機與手機快取的數量，因為佇列清空不代表每個網址都已快取。分頁與帶有其他查詢字串的網址不在預載清單內；日期與作者彙整只有在網站地圖列出時才會預載。

訪客開啟並寫入提前快取、但不在清單上的頁面，例如分類的第二頁，也會記下來。整批預載會在清單頁面之後產生它們，所以清除全站後不必等訪客再來就會補回。YS CACHE 保留 30 天內訪客最近開啟的 1,000 個網址，網址轉址或不存在時就不再記得，預載自己的請求不會記錄。排除的路徑、取消的頁面種類，以及勾選「不要快取這個頁面」的頁面都不列入。設定頁會顯示記下的網址數量與平均回應時間。

「網站地圖（sitemap）列出的其他頁面」補上網站的 XML 網站地圖裡、上面各種頁面以外的網址，例如作者彙整或外掛加的頁面，對應 WP Rocket 以網站地圖為來源的預載。這些頁面排在清單最後。YS CACHE 讀取 robots.txt 的 `Sitemap:` 行與 WordPress 內建網站地圖列出的網站地圖；兩者都沒有時，依序試網站位址底下的 `sitemap_index.xml`、`sitemap.xml`、`sitemaps.xml`、`wp-sitemap.xml`，用第一個存在的。可用 `ys_cache_preload_sitemaps` 篩選器調整。預載已經列舉的內容的子網站地圖（例如 `post-sitemap.xml`、`wp-sitemap-posts-page-1.xml`）不會下載，也只採用網站本身主機、網站位址底下的網址。常見的非網頁檔案網址（例如在地 SEO 外掛的 `/locations.kml`、文件、圖片、影音、壓縮檔與安裝檔）不列入；預載請求每個回應最多只收 8 MB，網站地圖仍列出的大檔案也不會用盡 WP-Cron 的記憶體。網站地圖協定也接受的 RSS、Atom 與純文字網站地圖照常讀取、不算錯誤：RSS 與 Atom 只列最近更新、上面各種頁面已經涵蓋的內容，所以不補上頁面；純文字網站地圖每行一個網址。只有 WP-Cron 或 WP-CLI 的整批預載會讀取網站地圖，最多每 12 小時一次，出錯後每小時一次；儲存設定後，下一次整批預載會重新讀取。每次最多下載 50 個檔案、每個最大 10 MB，最多檢查 20,000 個網址，超過 20 秒就停止。設定頁會顯示上次讀取的時間，以及依目前的排除規則補上的頁數，或第一個讀不到的網站地圖。這些頁面排在最後，和上面各種頁面（含翻譯網址）共用 2,000 個網址的上限：上次整批預載已經占滿時，設定頁也會說明實際預載了幾個。

「不預載這些頁面」填入預載要略過的路徑，每行一個，對應 WP Rocket「預載快取」的「排除網址」。`*` 代表任意字元，`/path/*` 也包括 `/path`。從 WP Rocket 複製的規則在儲存時依 WP Rocket 的讀法轉換：固定網址以斜線結尾時，`/path/(.*)` 存成 `/path/*/`，所以和 WP Rocket 一樣，`/path/` 本身仍會預載，底下沒有結尾斜線的網址（例如 `/path/page.html`）也和 WP Rocket 一樣不預載。`/path/?(.*)`（`?` 表示斜線可有可無）存成 `/path*/`，和 WP Rocket 一樣也包括 `/path` 與 `/pathway/`。結尾的 `/?` 會去掉，`/blog/?$` 存成 `/blog`。完整網址（前面有 `^` 也一樣）只保留路徑。帶查詢字串的規則（例如 `/?s=(.*)`）會移除，因為預載只比對路徑，這種規則不會符合任何頁面；以 `regex:` 開頭的一行是比對整個路徑的正規表示式，和「排除」相同；含其他語法的規則（沒有 `regex:` 的正規表示式，或以 `//` 開頭的網址）會保留，但不符合任何頁面；其中 `<` 會在下一次儲存時被當成 HTML 標籤刪掉的規則（例如 `/blog/(.*)<`）改為移除：刪掉之後規則的範圍會變大，或連同後面的規則一起刪掉。儲存設定時這些都會提醒。從 WP Rocket 匯入時以同樣的方式轉換這些規則，其他正規表示式轉成 `regex:` 規則；不符合任何頁面或會符合整個網站的、比對要花太久的，以及超過欄位 48,000 位元組上限而沒有匯入的規則，會分開提醒並說明原因。訪客開啟這些頁面時仍會照常快取。排除快取的路徑本來就不會預載。

提前命中會在 WordPress 啟動 WP-Cron 前結束。若多數造訪都命中快取，請用主機排程每分鐘呼叫 `wp-cron.php`。WordPress 的網站位址是 http、由代理以 HTTPS 提供網站時，主機排程必須呼叫 `https://…/wp-cron.php`：經由 http:// 的請求無法預載。伺服器也必須能連線到網站的正式 HTTPS 主機名稱。預載不一定要等 WP-Cron，做法與 FlyingPress 相同。能編輯內容的使用者清除頁面、儲存設定或按「立即預載」時，會送出有簽章的背景請求到 `admin-ajax.php`，馬上開始一輪預載，30 秒內最多一次；訪客與已登入的顧客不會送出。一輪用完時間或頁數上限後還有工作時，會用同樣的方式開始下一輪，但與這一輪開始至少相隔一分鐘，「每分鐘頁數」照樣成立。只有 WP-Cron 跟得上時（連續三次開始預載，每次相隔不超過 150 秒），下一輪才交給 WP-Cron。頁面平均超過 10 秒才回應時，剩下的交給 WP-Cron。主機排程以 `wp cron event run` 執行也算 WP-Cron，它跑的一輪同樣會開始下一輪；手動執行 `wp ys-cache preload` 的一輪不會。同一時間只有一個這種請求在等待，等待時占用一個 PHP 行程；等待期間有別的一輪開始時，改成從那一輪開始算一分鐘；連續 120 輪之後，剩下的交給 WP-Cron。遲到的 YS CACHE 背景工作也會由這種請求補跑，每分鐘最多一次：變更留下的工作（例如清除其他顯示這項內容的頁面、重試 CDN 清除），任何請求進到 WordPress 時就補跑，例如訪客打開剛清除的頁面；定期的工作（包括預載）在有人登入並使用後台時補跑。遲到一分鐘才算遲到；設定了 `DISABLE_WP_CRON` 時是 10 秒，因為主機排程可能 15 分鐘才跑一次。它會取得 WP-Cron 的鎖，不會與 `wp-cron.php` 同時執行，也不會執行其他外掛的 WP-Cron 工作。WP-Cron 裡的一輪預載最多 40 秒：同時到期的其他外掛工作會等它做完，這段時間新排入的工作（例如編輯者排程的文章）都會保留。這些都需要伺服器能連到自己的網站，所以主機排程仍然最可靠。要關閉，請在 `wp-config.php` 加上 `define( 'YS_CACHE_CATCHUP', false );`，或使用 `ys_cache_catchup_enabled` 篩選器；`ys_cache_preload_start_wait` 篩選器可以把兩輪之間的一分鐘縮短成 0 到 60 秒。設定頁的佇列狀態在分頁顯示時每 15 秒更新一次。預載或其他背景工作等待 WP-Cron 超過 10 分鐘（設定了 `DISABLE_WP_CRON` 時為一小時）時，設定頁與「工具 → 網站健康狀態」會顯示警告，例如沒有主機排程呼叫 `wp-cron.php`。

#### 滑鼠停留時預先抓取連結

開啟「滑鼠停留時預先抓取連結」且提前快取運作時，訪客的滑鼠停在連結上或按下連結，瀏覽器就先抓取該頁，點擊時快取頁面通常已經下載完成，對應 WP Rocket 的「預載連結」。支援推測規則的瀏覽器（例如 Chrome、Edge）使用 WordPress 的推測載入，YS CACHE 把它改為 `prefetch`、積極程度 `moderate`（停留約 200 毫秒）；其他外掛或自訂程式碼選定的模式或積極程度（例如 `prerender`、`conservative`）會保留。其他支援 `<link rel="prefetch">` 的瀏覽器（例如 Firefox），以及早於 6.8 的 WordPress，改由頁尾的一小段腳本處理：停留 100 毫秒後抓取，每秒最多 3 個連結，按下或觸碰連結時立即抓取；開啟省流量模式或在 2G 連線時不動作。Safari 兩種都不支援，照常開啟連結。

兩種方式都略過其他網站的連結、帶查詢字串的連結、`rel="nofollow"` 與 `.no-prefetch` 的連結、WordPress 排除的路徑（`wp-admin`、`wp-*.php`、上傳、外掛與佈景主題），以及透過 `wp_speculation_rules_href_exclude_paths` 篩選器加入的路徑。YS CACHE 另外加上 WooCommerce 與 YS CART 的購物車、結帳與帳戶頁、登入頁、排除快取的前 30 條路徑、`/feed/` 與 `/category/news/feed/` 這類 feed，以及 `/refer/`、`/go/`、`/recommend/`、`/recommends/` 底下的聯盟行銷轉址。腳本也略過其他檔案的連結。登入的使用者兩種都不會啟用；網站關閉推測載入時，腳本也不會動作。依訪客所在地改變價格或幣別的商店，以及外掛讓每位未登入訪客各有自己 nonce 的網站，整站都不快取，所以維持 WordPress 的預設，也不印腳本。預設顧客位置是「地理位置（支援頁面快取）」的商店也維持預設：頁面裡的連結沒有 `?v=`，每次預先抓取都會先收到 WooCommerce 無法快取的轉址；WooCommerce 的腳本替連結補上 `?v=` 之後，連結又帶有查詢字串。預先抓取的請求和一般造訪一樣由提前快取送出。

#### 清除與回填

儲存商品或文章時，會清除下列頁面：

- 該頁網址與變更前的舊網址，包括固定網址含分類、日期或作者時，改分類、日期或作者之前的網址，以及改文章類型時舊類型的網址與彙整頁。程式以 `set_post_type()` 改類型不會經過儲存的掛鉤，這份清單裡的頁面都不會清除：事後請清除新舊網址、新舊兩種類型的彙整與分類頁及首頁，或直接清除全站。改用 `wp_update_post()` 指定新的 `post_type` 會經過儲存的掛鉤，自動清除。
- 首頁，以及商店頁或文章列表頁
- 所屬的公開分類及其上層分類
- 作者與日期彙整頁，改作者或日期時也包括舊作者或舊日期的彙整頁
- 前後篇文章或商品，它們的「上一篇／下一篇」顯示這篇內容。以下情況會清除：內容發布、下架、移到回收桶或刪除；日期、排序、文章類型、分類、商品分類或 Polylang 語言改變；標題、網址、上層、密碼或精選圖片改變；以及精選圖片的檔案被替換、編輯或刪除；只補產生這張圖片缺少的尺寸時不算（見下文）。YS CACHE 以 WordPress 對訪客相同的方式找出它們：同一種類型、已發布的內容依日期排序，並在它所屬的每個分類（文章）或商品分類（商品）裡各找前後篇；使用 Polylang 時只找內容所屬的語言。變更前與變更後的前後篇都清除，排在這篇內容本身的頁面之後。只改內文、價格、SEO 設定或庫存時不清前後篇。預設只算文章與商品。`ys_cache_purge_adjacent` 篩選器可以替個別內容開啟或關閉，例如頁面，或範本有上一篇／下一篇的自訂文章類型。`ys_cache_adjacent_taxonomies` 篩選器可以設定各文章類型要找的分類法，例如 OceanWP 這類依相同標籤連結前後篇的佈景主題可以改成 `post_tag`，只依日期連結的佈景主題可以不設分類法。
- 上述網址的 TranslatePress 各語系版本。使用 Polylang 時，首頁、商店頁或文章列表頁與彙整頁是內容所屬語言的那一份；內容沒有語言時，每種語言都清除。這篇內容其他已發布的翻譯也一起清除。把內容改成另一種 Polylang 語言時，舊語言的頁面也一起清除。
- 包含這個商品的組合商品：組合商品頁列出每個子商品的名稱、價格與庫存，價格區間也由它們算出

Weglot 與 ConveyThis 把頁面的翻譯網址存在自己的服務裡，WordPress 查不到。使用這兩個外掛時，內容變更會清除全站。WooCommerce 的庫存變更仍只清除下述頁面，所以翻譯頁會顯示舊庫存，直到快取到期。

其他顯示或連到這篇內容的頁面，例如相關文章或相關商品，以及側欄的最新文章清單，稍後才清除，見[顯示這些內容的其他頁面](#顯示這些內容的其他頁面)。「上一篇／下一篇」已經連到這篇內容的頁面也包括在內。「上一篇／下一篇」現在才應該連到這篇內容的頁面（例如這篇內容剛發布），只依上面的方式清除。佈景主題或外掛用其他方式選出的前後篇，要等快取到期才會出現新的連結，例如：

- Storefront 略過隱藏的商品（商店設定隱藏缺貨商品時也略過缺貨商品），或從最後一個商品繞回第一個
- Post Types Order 只在前台套用的排序
- 分類與商品分類以外的分類法（除非以篩選器加入）
- 佈景主題呼叫上一篇／下一篇連結函式時直接傳入、要排除的分類。以 `get_previous_post_excluded_terms`、`get_next_post_excluded_terms` 篩選器排除的分類會照著計算。
- 依登入者決定是否在這些連結裡隱藏受限文章的會員外掛，例如 Ultimate Member
- Polylang 同步到翻譯版本的日期與排序：翻譯版本的前後篇與舊網址不清除
- Polylang 與 TranslatePress 以外的多語外掛的語言

一次變更大量內容時，只會清除一部分前後篇：先清下架、移到回收桶與刪除的內容的前後篇，再清其他變更的內容的前後篇。兩者各自依下列順序清除：

1. 每種文章類型與語言依日期最外側的兩篇，也就是最早一篇的上一篇與最晚一篇的下一篇
2. 接著輪流清依日期的其他前後篇，以及同一個分類或商品分類裡的前後篇。同分類的先清每個分類裡最早一篇的上一篇與最晚一篇的下一篇，其餘依內容變更的順序

變更的內容是零散挑選、而不是連續的一段時，兩種前後篇大約各占一半的名額，所以各有一些頁面會留下舊連結，包括只連到同分類上一篇／下一篇的佈景主題（例如 Storefront、OceanWP 的商品頁）。沒有清到的前後篇，如果連到的內容改了標題、網址或發布狀態，會和其他顯示它的頁面一樣稍後清除；其他的要等自己的快取到期才會更新。需要立即更新某一頁時，請開啟那一頁，按工具列的「清除快取」›「清除此頁快取」。

只影響單頁的變更只清除該頁，例如商品變體、商品圖片、價格、縮圖（換精選圖片時也清除上方所列的前後篇）、Rank Math 或 Yoast SEO 的 SEO 標題、描述、robots、標準網址與社群分享設定，以及已核准的留言。透過 REST API 或 CSV 匯入儲存的 WooCommerce 商品也一樣只清除該商品。庫存變更會清除該商品與包含它的組合商品。可售狀態改變時，也會清除商店、商品在每一種公開商品分類法的彙整頁（分類、標籤、品牌與商品屬性，含上層項目）及首頁。替換、編輯或刪除媒體檔案，或修改它的標題、說明或描述時，也會清除把它當作精選圖片、商品圖庫或分類縮圖的商品、文章與分類彙整頁；當作精選圖片時，也清除這些商品與文章的前後篇。頁面要顯示圖片還沒有的尺寸時，WooCommerce 與有些圖片外掛會當場補產生。這時不清除任何頁面，因為快取頁面使用的檔案都還在。WooCommerce 在背景重新產生商店縮圖時（例如改圖片尺寸之後），清除使用這張圖片的頁面，不清前後篇。分類的縮圖或 WooCommerce 顯示方式改變時，清除該分類及其上層、商店頁與首頁；分類的 Rank Math SEO 設定改變時，清除該分類彙整。

清除一個網址時，也會一併清除它的 `/page/N/` 分頁、留言分頁、`/2/` 這類文章分頁、兩種裝置版本，以及網址的大小寫變體。外掛在彙整網址底下加的頁面（例如 `/product-category/soap/filter/red/` 這類篩選頁）以自己的網址快取，清除彙整時不會一起清除，到期前可能仍列出已下架或缺貨的商品。請把這類路徑列在「依路徑縮短 HTML 快取時效」，或加以排除。只和正式網址大小寫不同的網址不會另存一份。其他 WordPress 會解析成同一個內容的寫法也不寫入：分類或 YS CART slug 裡看不見的字元、破折號或重音字母，分類寫在錯誤的上層底下，分類彙整網址另外帶的其他分類值不存在或寫在錯誤的上層底下（兩個分類都存在的彙整照常快取），文章網址裡寫了這篇文章沒有的分類（固定網址本身照常快取，包括沒有指派分類的內容以預設分類填入的固定網址，例如 Custom Post Type Permalinks 產生的）、不是這篇文章的作者、日期沒補 0（自訂文章類型也一樣），數字型固定網址帶前置 0（例如 `/archives/01`），分類或自訂文章類型的 slug、文章 ID 或日期是 0（WordPress 當成沒有指定，改顯示首頁或上一層彙整，例如 `/category/任何字/0/`、`/archives/000/`、`/0000/`、`/2026/00/`），以自己的 slug 開啟靜態首頁（例如 `/home/page/2/`；多語外掛以 slug 連結的各語言首頁，例如 Polylang 的 `/en/home-en/`，就是它自己的網址，照常快取），WordPress 只認頁碼、其他部分都忽略而顯示首頁的網址（例如改寫規則把網址取進 WordPress 不接受的變數：核心的 `wp-register.php` 規則、不公開的文章類型；或外掛的路由變數是 0，例如 WooCommerce 的 `/wc-api/v10/`；WooCommerce 商店頁設為首頁時也一樣），不存在的作者名稱的作者彙整（網站上有沒指定作者就儲存的文章時，WordPress 會顯示這些文章；WP Post Author 這類外掛的訪客作者頁照常快取），外掛改以其他內容回應的分類網址（例如 Elementor 到達頁），沒有比對到任何改寫規則、由外掛解析出內容的網址（例如 Rank Math 移除商品前綴）——除非它就是該內容自己的網址，不公開的文章類型的改寫規則底下的網址（WordPress 丟掉文章類型，改顯示另一篇文章或頁面，例如 Simple Custom CSS and JS 的 `/custom-css-js/hello-world/`），彙整或部落格首頁後面加 `/embed/`（顯示的是一般的彙整頁），附件寫在別篇文章底下，YS CART 商品或分類的其他寫法，`/page/01/`、`/page/1/`、`/page2/` 這類頁碼，單篇文章的 `/page/N/`，超過最後一頁的留言分頁，關閉「將留言進行分頁」時或不是單篇文章、頁面的留言分頁，`comment-page-N` 這一段被翻譯的留言分頁（例如 TranslatePress SEO Pack 翻譯的；這種副本清除文章時清不到），外掛端點後面的文字（例如 `/print/任何字/`，包括沒有註冊查詢變數的端點），停用的外掛留下的改寫規則在文章、頁面或彙整底下取出的文字（WordPress 已不接受的路由值），自訂文章類型固定網址帶好幾個分類時 WordPress 替各層目錄產生的規則裡前面的分類段，規則替沒有查詢變數的分類取出的彙整段落（例如 Custom Post Type Permalinks 加的目錄層與日期規則；Custom Post Type Permalinks 替以其他查詢變數註冊或沒有查詢變數（`query_var` 是 false）、前台可查詢的分類產生的分類連結照常快取，這種頁面顯示整個文章類型彙整，跟著該分類項目的文章清除，其他時候依 HTML 效期更新），含句點的固定網址的變體（例如 `/hello-world.html` 的 `/hello-worldxhtml`；含句點的正式網址本身照常快取，包括 Permalink Manager、.html on PAGES 這類外掛產生的），日期沒補 0 的日期彙整（例如 `/2026/9/`），以及 `/type/aside/` 的 `/type/post-format-aside/`。這些判斷不依賴 WordPress 的標準轉址，因為有些外掛（例如 Permalink Manager）會關掉它。寫入前，提前快取會把網址裡的 slug 與 WordPress 找到的文章、頁面、分類、作者或 YS CART 項目存的 slug 都解碼後比對，所以中文固定網址在任何伺服器上都照常快取。舊版 WordPress 存下的 slug 就是它自己的固定網址，照常快取。外掛在 WordPress 讀取前改寫請求網址時（例如 TranslatePress SEO Pack 翻譯 slug），快取的寫入、預載與清除都以訪客請求的網址為準，工具列的「清除此頁快取」也一樣。舊版 SEO Pack 附加元件則是在 WordPress 解析請求時翻譯頁面 slug：這些頁面以翻譯後的網址快取（例如 `/de/beispiel/`），混用原文與翻譯段落的寫法不寫入。舊版附加元件翻譯過 slug 的分類彙整（例如 `/de/category/unkategorisiert/`）與翻譯後網址的文章列表頁不寫入，因為清除時算不出這些網址。TranslatePress 沒有轉到譯名網址的原文寫法照常快取，例如全部寫原文 slug 的子分類 `/de/category/news/local/`。在後台或區塊編輯器儲存時，會連同語言前綴清除翻譯後的網址，WordPress Cron 與 WP-CLI 也一樣。使用替每個語言設定不同網域的 Multiple Domains 附加元件時，提前快取只送出網站本身的網域：開啟提前快取時，語言網域的頁面每次都由 WordPress 產生；代理把語言網域放在 `X-Forwarded-Host` 轉送的請求也一樣。關閉提前快取時，WordPress 內的快取會送出語言網域的頁面，儲存內容與「清除此頁快取」也會清除它們的副本（包括翻譯過的 slug）。預載只涵蓋網站本身的網域；語言網域的頁面也不交給 CDN 或伺服器快取（Nginx、YS CLOUD、LiteSpeed），因為它們的清除只會送到 WordPress 內的快取。`ys_cache_language_hosts` 篩選器可以加入其他網域，清除時同樣接受它們的網址；但它不會讓其他外掛的語言網域變成可以快取，例如 Polylang「每個語言不同網域」的網域仍然不快取。關閉提前快取時，WordPress 內的快取與「清除此頁快取」同樣以訪客網址為準；預載與別名檢查只屬於提前快取。翻譯後的分頁（例如 `/de/seite/2/`）會和它的彙整頁一起清除，「清除此頁快取」與語言網域的網址也一樣。網站以程式把分頁前綴改成別的寫法（例如 `seite`）時也是如此。開啟自動清除時，在 SEO Pack 儲存、清空或刪除 slug 翻譯都會清除全站，包括分頁前綴這類 Other Slugs，以及舊版 SEO Pack 附加元件。百分比編碼的網址（例如中文固定網址）不分十六進位大小寫，搜尋結果或通訊軟體送來的 `/%E6%89%8B/` 與網站連結的 `/%e6%89%8b/` 共用同一份。本機快取在同一個請求中清除，並由預載重新產生。伺服器與 CDN 清除照常排入佇列。

頁面下架、設為私人、更改密碼或刪除時，即使關閉自動清除，也一定會清除它各語言的快取（包括 SEO Pack 翻譯分頁前綴後的分頁），因為快取頁面是在 WordPress 檢查文章狀態之前送出的。YS CART 也一樣：商品移到回收桶、排程下架或改成不可購買的狀態，以及刪除或停用分類，都會清除該商品或分類自己的網址（含各語言）；同一次存檔改了 slug 時，舊網址也一起清除。友善網址一律連同分頁清除（即使 YS CART 目前輸出查詢形式的連結，舊連結仍能進入），slug 含中文的商品也一樣：YS CART 以 `?product=` 連結它，但 `/shop/<編碼的 slug>/` 仍會顯示這個商品（例如從 WooCommerce 搬家後沿用的網址）。沒有 slug 的商品只有 `?product=<商品 ID>` 網址，也會清除。YS CART 3 的「溫層＋分類」路徑（例如 `/shop/<溫層>/category/<slug>/`，YS CART 預設關閉）不寫入，因為只有 YS CART 的附加元件能判斷溫層是否存在；分類的 `?ys_ec_cat=` 頁面會清除商店頁；商品的 `?product=` 網址確實有快取時才清除商店頁，所以儲存從未公開的草稿不會影響其他頁面。變更前就不公開的項目（例如從回收桶還原的商品、批次動作中的草稿、已停用的分類）不清除任何網址。YS CART 沒有設定商店頁時，這種連結可能在任何含商店短代碼的頁面上，改為清除整個提前快取。

下列變更會清除全站：

- 選單、小工具、自訂器、佈景主題變更、外掛啟用與更新，以及網站外觀選項，包括網站標誌，以及「設定 › 討論」裡會改變留言區的設定（例如大頭貼、誰可以留言、留言分頁、巢狀留言與排列順序）、是否讓搜尋引擎索引，以及隱私權政策是哪一頁
- Polylang 的設定與字串翻譯、新增、修改或刪除 Polylang 的語言、TranslatePress 的設定，以及在 ConveyThis 後台改過的翻譯（它以 WP-Cron 檢查，最多每五分鐘通知一次）。Polylang 與 TranslatePress 的設定和 Polylang 的語言，即使關閉自動清除也會清除提前快取，因為快取頁是依產生當時的語言設定送出的。
- 開啟或關閉維護模式、即將推出或全站密碼，或儲存它的設定：Elementor、LightStart（WP Maintenance Mode）、SeedProd、Maintenance、Under Construction、Minimal Coming Soon、CMP、WP Maintenance、Password Protected、My Private Site 與 Members。即使關閉自動清除，提前快取也會清除，否則會繼續送出舊頁面。在其他外掛開啟這類模式之後，請按「清除全站快取」。
- 分類和標籤編輯、編輯 WooCommerce 商品屬性的值（例如改名，屬性沒有彙整頁時也一樣）、重新命名或刪除 WooCommerce 商品屬性、Woo Discount Rules 規則變更、WooCommerce 稅率變更，以及 WooCommerce 設定儲存，例如價格格式、稅金顯示、缺貨商品是否顯示與固定網址；以 REST API 或 WP-CLI 只改其中一個會影響商店頁面的設定時也一樣。自動計稅外掛（例如 WooCommerce Tax）在計算顧客購物車時存下的稅率不清除任何頁面。
- YS CART 的商品、分類、品牌、折扣、優惠券、加購活動、會員等級與全域頁籤，因為很多頁面會印出這些內容。匯入商品、還原商品的舊版本與切換精選時也一樣。只有庫存改變時清除得比較少，見 [YS CART 商品的庫存](#ys-cart-商品的庫存)。開啟或關閉 YS CART 或其多溫層外掛的溫層分區時也會清除。
- 改變固定網址結構。即使關閉自動清除，提前快取也會清除，因為快取頁也決定另一種結尾斜線的網址要轉到哪裡。
- 以 WordPress 匯入工具或 WooCommerce 的稅率 CSV 匯入完成時
- 以拖曳方式排序商品，以及調整商品分類、品牌或屬性詞彙的順序（拖曳，或以 REST API、WP-CLI 修改）
- 儲存 Rank Math 的「標題與 Meta」或「一般設定」，例如標題分隔符號、標題範本、robots 預設值或移除商品基底
- 儲存、停用或刪除 Contact Form 7、WPForms、Fluent Forms 或 JetFormBuilder 的表單，以及修改這些外掛共用的防垃圾、驗證碼或樣式設定，因為放了表單的每一頁都含有它的欄位。儲存 Kadence、Mailchimp for WordPress、MetForm、Everest Forms、SureForms 或 Forminator 的表單也一樣。
- 儲存會印在其他頁面裡的內容：區塊編輯器的範本、同步版面配置與導覽選單，以及下列外掛與佈景的頁首、頁尾、浮動按鈕、彈窗、已存範本、投影片與表格：Elementor、Header Footer Elementor、ElementsKit、Royal Addons、Happy Addons、Jet 系列外掛、Bricks、Divi、Beaver Builder、Oxygen、Breakdance、Brizy、Avada、Blocksy、Kadence、GeneratePress、Astra、OceanWP、Flatsome、WoodMart、Popup Maker、Spectra、MetaSlider 與 TablePress，以及 Elementor 的自訂程式碼、字型與圖示、Divi 的程式碼片段與佈景選項和 Avada 的全域選項與表單。其他外掛或佈景若以文章類型存放這種內容，可以用 `ys_cache_global_post_types` 篩選器加入。
- 能編輯文章的使用者儲存下列外掛印在頁面上的內容：WPCode、Code Snippets、FluentSnippets、Header Footer Code Manager 與 Insert PHP Code Snippet 的程式碼，GTM4WP、PixelYourSite、Chaty、YS Chat Widgets、CAPTCHA 4WP、Simple Cloudflare Turnstile 與 Disable Comments 的設定，以及 WP Table Builder 的表格
- 能編輯文章的使用者改了 Greenshift、Blocksy、Stackable、WoodMart 或 Bricks 的全站設定：顏色、字體、全域樣式與類別、頁首、版面的顯示條件、擴充功能與自訂程式碼。WoodMart 或 Bricks 重建自己的 CSS 檔，以及在清單上開關 Blocksy 的內容區塊，也一樣，因為頁面連到那些檔案或印著那些內容。
- 能編輯文章的使用者改了下列外掛的設定（它們用自己的方式儲存）：JetElements、JetTabs、JetBlog、JetBlocks、JetWooBuilder、JetProductGallery、JetThemeCore 與 JetEngine，Dynific Addons（原名 AnyWhere Elementor Pro）、Ele Custom Skin、Element Pack、Premium Addons for Elementor、Login & Register Customizer、Woo Discount Rules、WooCommerce Tiered Price Table、Variation Swatches for WooCommerce、WPLoyalty、Site Kit by Google、Rank Math 的 Analytics 追蹤碼、Connect Matomo、Beautiful and responsive cookie consent、Age Gate、Custom Post Type UI、Post Types Order、WP Armour、Really Simple Security、Smush、Read Meter 與 DearFlip。這些外掛的範本與價格規則、Rank Math Pro 的結構化資料範本、JetEngine 的內容類型、查詢與關聯，以及 WP Table Manager 的表格與圖表，改變時也清除全站。WP Table Manager 自動同步的表格除外：它每次都重寫，不管內容有沒有變；頁面在快取到期後才顯示新的數值。
- 儲存或刪除 Slider Revolution 7.2.3 以上版本的投影片，而且投影片放在共用的範本裡，或外掛看不出它放在哪裡。其他情況只清除放了它的頁面。
- 以 Post Types Order 排序內容，或以 Taxonomy Terms Order 排序分類項目
- 能編輯文章的使用者儲存 JetEngine 的選項頁，或 JetEngine 自訂內容類型的項目
- 在 Rank Math 或 Redirection 儲存或啟用以規則比對的轉址。只比對一個網址的轉址只清除那個網址的頁面，訪客馬上就會被轉走。Rank Math 的轉址不論在文章編輯頁設定、在清單上啟用、匯入，或由 Rank Math Pro 的排程啟用，都一樣。用其他外掛新增轉址之後，請自己清除來源網址的頁面。
- 能編輯文章的使用者儲存 ACF 選項頁，例如預設的「Options」頁。隨文章、使用者、分類、留言或區塊儲存的欄位，只清除該項目本身會清除的頁面。
- Autoptimize 或 Avada 刪除它合併後的 CSS 與 JavaScript 檔案時，因為快取頁面仍會連到這些檔案。Avada 儲存選項時會刪除，打開選項頁、以 Avada Live 儲存頁面與更新之後也會
- 出現在選單、有子頁面，或身為首頁、文章頁、商店頁的文章、頁面或商品，其標題、網址、上層或發布狀態改變，以及這類內容在固定網址含日期或作者時改了日期或作者

可以用 `ys_cache_post_is_global` 篩選器把更多文章標示為全站引用。

「自動清除」底下的「永遠清除這些頁面」可以填入最多 50 個本站的路徑或網址，一行一個，不支援萬用字元，與 WP Rocket 的「Always purge URL(s)」相同。任何會自動清除頁面的內容變更都會一起清除這些頁面，只有 WooCommerce 的庫存更新不會。路徑可以直接輸入中文，也可以用百分比編碼，兩種寫法都是同一頁；每個路徑編碼後最多 2048 位元組，中文約 220 字。只改這份清單時，已快取的頁面會保留。從 WP Rocket 匯入時會一併帶入它的清單。

啟用、停用或更新外掛會清除全站。外掛或佈景的設定頁若使用 WordPress 的設定表單（`wp-admin/options.php`，例如 Yoast SEO），存檔而且設定真的改變時，也會清除全站；外掛登記在「固定網址」頁的設定也一樣。其他外掛用自己的方式儲存設定；除了上面列出的外掛，YS CACHE 無法得知它們的設定何時改變。改了這種外掛、而且會影響每一頁時，請按「清除全站快取」。

設定頁的「自動清除」底下列出最近幾次清除全站的時間、原因，以及由誰觸發；`wp ys-cache status` 也有同一份清單。原因是 WordPress 掛鉤的名稱，後面是改變的選項、文章或分類；`in` 之後是當時在外層執行的 AJAX 動作、排程工作、REST API 的命名空間或其他掛鉤，例如 `updated_option widget_text in wp_ajax_save-widget`。快取一再被清空時，可以從這裡看出是哪個外掛造成的。一小時內同樣的原因算在同一行，保留最近 10 行。清單不記是哪一位使用者，也不記內容；停用 YS CACHE 時會刪除。

#### YS CART 商品的庫存

只有庫存改變時，YS CACHE 只清除看得到它的頁面：

- **訂單**：YS CART 3.0.6 起，下單或取消訂單會清除商品頁；商品因此賣完或恢復有貨時，連到它的頁面也會清除。更早的版本不會通知 YS CACHE，頁面在到期前一直是舊的庫存。
- **其他程式（例如庫存同步）**用 `YSProduct::update()` 存庫存：清除商品頁，以及連到它或放了它的購買按鈕的頁面。同步程式可以每次都存全部商品：一次改變清除過之後，再存同樣的數字什麼都不清除。

商品的代稱是中文時，YS CART 連到 `/shop/?product=`；關閉「商品友善連結」時，每件商品都這樣連。這種商品的「連到它的頁面」，就是所有連到商店頁的頁面。

下列情況改為清除全站：同一個請求裡有超過 300 件商品的庫存改變，或 YS CART 開著組合購時有任何庫存改變，因為從組合的頁面看不出含有哪些商品。使用 YS CLOUD、Weglot 或 ConveyThis 時，每次庫存改變都清除全站。

改規格庫存、或自己寫入資料庫的程式，YS CACHE 看不到。請它只替庫存真的改變的商品呼叫 `ys_cache_item_changed`，不要每次都替全部商品呼叫（見[從其他外掛清除頁面](#從其他外掛清除頁面)）。

#### 重做頁面期間

剛清除或過期的頁面同時有好幾位訪客時，WordPress 只重做一次。第一位訪客等新頁面；其他人馬上拿到舊頁（`X-YS-Cache: STALE`），直到新頁面存好為止。舊頁在 15 秒內還有效才會送出，所以沒有人會看到過時超過 15 秒的頁面。重做失敗，或那位訪客被安全外掛擋下時，由下一位訪客接手。頁面現在的結果不能存時（例如 404 或永久轉址），就不再有人看到舊頁。

本來就不使用快取頁面的訪客（例如已登入的使用者）也不會拿到舊頁，共用快取也不會儲存它。頁面在清除前的 15 秒內沒有人看過時，沒有夠新的舊頁可以送出：第一次的結果存好之前，每位訪客都由 WordPress 產生頁面。

#### 顯示這些內容的其他頁面

WordPress 替快取產生頁面時，YS CACHE 也會記下這一頁顯示了哪些文章與商品、頁面上的清單列出哪一類內容，以及連到哪些站內網址。內容改變時，YS CACHE 從這些紀錄查出它還出現在哪些頁面並清除，例如：

- 把它列為相關商品或加購商品的商品頁
- 放了商品短代碼、商品或查詢迴圈區塊，或用頁面產生器做出清單的頁面
- 側欄或頁尾有最新文章或最新商品清單的頁面
- 連到它的頁面（標題、網址、密碼或發布狀態改變時）

能編輯內容的使用者做的變更（在後台、區塊編輯器，或 MCP 伺服器這類使用 REST API 的工具），以及 WP-Cron 或 WP-CLI 做的變更（例如排程發佈的文章），會當場清除紀錄裡已經有的頁面，最多 20 頁。不這樣做的話，由主機排程每 15 分鐘執行一次 WP-Cron 的網站，清單最多會晚 15 分鐘更新。訪客與顧客造成的變更（例如下單、留言）只在檔案裡多寫一行，不讓任何人等。不論哪一種，WP-Cron 大約 30 秒後都會再查一次，這樣變更當下還在產生的頁面也找得到；每分鐘最多清除 20 頁，小型主機不必同時重新產生很多頁。等著清除的超過 80 頁時（例如匯入商品之後），每分鐘清除其中四分之一，最多 300 頁，最後幾頁才不會等上好幾個小時。只在選單、側欄或頁尾出現這項內容、而且和另外 100 頁以上相同的頁面排在最後，每分鐘 20 頁。一分鐘內有很多項目改變、紀錄又很大時（例如大型商店匯入商品），改由 WP-Cron 查詢，儲存才不會變慢。要全部交給 WP-Cron，可以讓 `ys_cache_tagged_pages_now` 篩選器回傳 false。先清顯示或連到這篇內容的頁面，再清它現在可能出現的清單。文章、頁面與商品不會因此清除全站。由主機排程執行 WP-Cron 時，上面的頁數是每次執行的頁數。

只清除這項變更會影響的頁面。價格或評價改變時，清除顯示它的價格或「加入購物車」按鈕的頁面，以及特價商品清單和依價格或評價排序的清單。有貨狀態改變時，只清除顯示它的價格或按鈕的頁面。WooCommerce 設定隱藏缺貨商品時，商品賣完會清除所有顯示它的頁面，恢復有貨時另外清除它可能重新出現的清單。內文改變時，清除顯示它的內文或由內文截出的摘要的頁面。圖片、摘要或商品簡短說明改變時，清除所有顯示它的頁面。下列變更不清除其他頁面：庫存數量、賣出商品、留言、SEO 設定、頁面範本，以及沒有修改就儲存。

有些內容沒有自己的頁面，只印在其他頁面裡，例如佈景或外掛以不公開的文章類型存放的常見問題、合作夥伴標誌、圖庫或訊息。能編輯內容的使用者修改這種項目，或排程的項目上線時，會立刻清除首頁，並從紀錄查出其他列出這種類型的頁面，以及由短代碼、區塊或小工具指定顯示這個項目的頁面。這種內容印在大多數頁面上時（例如頁尾的訊息），YS CACHE 改為清除全站的 HTML，訪客才不會有好幾分鐘在不同頁面看到新舊兩種內容。條件是超過 20 個頁面顯示它，而且超過記下的頁面的一半，或超過 100 個頁面。沒有編輯畫面的類型、WooCommerce 的訂單，以及訪客造成的變更（例如表單紀錄），不清除任何頁面。

有些頁面要等快取到期才會更新：

- 出現在超過 100 個頁面的清單（例如全站頁尾的最新商品），不會為了新內容提前更新。已經顯示這篇內容的頁面不論多少都會清除。
- 依銷量排序的清單、分類旁邊的項目數量，以及放了整個商品頁內容（例如 `[product_page]`）的頁面上的庫存數量
- 相關商品不會為了新商品提前更新；WooCommerce 設定隱藏缺貨商品時，恢復有貨的商品也一樣。佈景主題或外掛自己查詢資料庫列出的清單，也不會為了新內容提前更新。
- 「最新文章」區塊顯示的全文，在內文修改之後
- 使用持久性物件快取時，WooCommerce「近期商品評論」小工具裡的新商品圖片
- 其他外掛自己存起來的頁面片段，例如 Elementor 的元件快取：頁面會重新產生，但那個外掛仍輸出它存的片段
- 伺服器快取或 CDN 以另一種網址寫法存下的頁面，例如含大寫字母的網址
- 一頁裡第 1,000 篇以後的內容與第 1,000 個以後的連結，以及快取時間五分鐘以內的頁面

佈景主題或外掛用 WordPress 看不出來的方式顯示某篇內容時，可以在產生頁面時自己記下：

```php
do_action( 'ys_cache_shows_post', $post_id );
```

紀錄放在快取目錄裡，清除全站時一併刪除。用網頁伺服器以外的使用者執行 WP-CLI 所做的變更不會查詢。主機若以 WP-CLI 執行 WP-Cron，請用網頁伺服器的使用者執行：換成其他使用者，所有變更都不會查詢。關閉自動清除，或使用只能清除全站的 YS CLOUD 時，不做紀錄。要關閉這項功能，請在 `wp-config.php` 加上 `define( 'YS_CACHE_TAGS', false );`。

#### 從其他外掛清除頁面

佈景主題或外掛把內容存在 WordPress 文章以外的地方時（例如自己的資料表），可以告訴 YS CACHE 什麼改變了。YS CACHE 沒有啟用時，這些動作什麼都不做，不必先檢查：

```php
// 只清除這些頁面：一個網址或一組，寫成本站的完整網址或路徑。
do_action( 'ys_cache_purge_urls', [ home_url( '/models/' ), '/models/a100/' ] );

// 有自己網址的項目改變了：清除它的頁面，以及其他連到它的頁面。
do_action( 'ys_cache_item_changed', home_url( '/models/a100/' ) );

// 商品可以多給編號：只放了它的購買按鈕（data-product-id="40"）、沒有連結的頁面也會清除。
do_action( 'ys_cache_item_changed', home_url( '/models/a100/' ), 40 );

// 每一頁都有的東西改變了：清除全站。
do_action( 'ys_cache_content_changed' );
```

同一個請求裡不論呼叫幾次，都在請求結束時清除，再由預載重新產生。不必列出查詢字串：`/models/?sort=price` 會和 `/models/` 一起清除。網站的固定網址以斜線結尾時，少寫的結尾斜線會自動補上。WordPress 裝在子目錄（例如 `/blog/`）時，路徑可以不寫子目錄。別的網站的網址會略過。

在 YS CACHE 自己的快取裡，`/models/page/2/` 會和 `/models/` 一起清除。網站另外以 LiteSpeed、Nginx 或 CDN 快取 HTML 時，約一分鐘後開始在背景清除，而且只清除列出的網址，所以分頁也要列出來。

`ys_cache_item_changed` 從上面「顯示這些內容的其他頁面」的紀錄查出其他頁面，清除的速度也相同。項目換了網址時，新舊網址都要給。新增的項目還沒有出現在清單裡，清單也就還沒有連到它，請用 `ys_cache_purge_urls` 清除那份清單。

這三個動作都依照「自動清除」的設定，關閉時什麼都不清除。同一個請求超過 300 個網址時，改為清除全站。使用 YS CLOUD、Weglot 或 ConveyThis 時，和其他內容變更一樣，一律清除全站。

#### 回應標頭

| 標頭 | 意義 |
| --- | --- |
| `X-YS-Cache: HIT` 與 `X-YS-Cache-Engine: early` | 頁面在 WordPress 載入前由 YS CACHE 送出。 |
| `X-YS-Cache: STALE` 與 `X-YS-Cache-Engine: early` | 頁面剛被清除或過期，WordPress 正在為另一位訪客重做。這次送出的是舊頁。 |
| `Cache-Control: private, no-cache` | 瀏覽器每次造訪都會重新驗證，共用快取不會儲存頁面。由於沒有 `no-store`，上一頁與下一頁仍可立即顯示。 |
| `ETag` 與 `Last-Modified` | `If-None-Match` 相符的請求會收到不含內容的 `304 Not Modified`。部分主機會在 PHP 執行前移除條件請求標頭，例如 Enhance 主機上啟用 FastCGI 快取區的 Nginx；這時命中會是快速的 `200`，內容為完整頁面。 |
| `X-YS-Cache-Early` | 請求已交給 WordPress，值為原因。 |

提前命中也會送出 `X-Accel-Expires: 0`，避免 Nginx FastCGI 快取儲存這些回應。

| `X-YS-Cache-Early` | 原因 |
| --- | --- |
| `cookie` | 帶有排除清單中的 Cookie，例如登入、購物車、願望清單或幣別 Cookie；或 WooCommerce 記下的所在地（`woocommerce_geo_hash`）與網址的 `?v=` 不同 |
| `cart` | 開啟「對 YS CART 購物車內有商品的訪客也送出快取頁面」時，購物車有商品的訪客遇到只給其他訪客的副本：YS CART 不允許，或頁面上沒有印件數的那段腳本 |
| `query` | 帶有未忽略、也沒有另外快取的查詢參數，或同一參數出現兩次 |
| `header` | 帶有 `Authorization` 或 `X-WP-Nonce` 等標頭、AJAX 請求、請求本文、過長的 User-Agent，或翻譯服務的語言標頭指定了沒有啟用的語言 |
| `agent` | 符合「排除」中的 User-Agent 規則 |
| `path` | 後台、REST、Feed 或檔案路徑，或任何版本的 WordPress 都不會連結的頁面別名：英文大寫字母、把英數字編碼（例如 `/%73hop/`）、`~`、連續或前後的連字號（例如 `/shop--/`），以及前置 0 的頁碼（例如 `/page/01/`）。別名一律不快取。網站位址或固定網址前綴本身含英文大寫字母時（例如 `/Blog/%postname%/`）也一樣，這種網址不會快取。其他寫法（例如 slug 裡的標點或重音字母）以 `miss` 交給 WordPress，不會寫入。 |
| `method` | `GET`、`HEAD` 以外的方法 |
| `host` | 不是網站的 HTTPS 主機名稱 |
| `miss` | 沒有有效的快取。WordPress 產生頁面，符合條件時寫入快取。 |
| `policy` | 這份快取是在不同的主機安全政策（`mu-plugins/cpfence.php`）下儲存的。WordPress 會以目前的標頭重新產生頁面，之後就送出新的這份。 |
| `language` | 這份快取是網站的預設語言，而 Polylang 可能會給這位訪客另一種語言。由 WordPress 產生頁面。 |

#### 翻譯外掛

Weglot、ConveyThis、Linguise 與 GTranslate 以線上服務翻譯，TranslatePress 與 Polylang 把翻譯存在網站裡。YS CACHE 都沿用它們現有的設定。TranslatePress 與 Polylang 頁面的網址、預載與清除也見其他各段。

- **Weglot 與 ConveyThis** 翻譯的是完成後的頁面，所以 `/fr/about/` 這類頁面會以翻譯後的內容快取。Weglot 連不到它的服務時，該頁不寫入；服務回應錯誤時，Weglot 會直接送出原文頁面，沒有任何標示，這份快取會維持未翻譯，直到到期或清除。能看到 Weglot 私人語言的訪客，以及 Weglot 視覺編輯器的請求，一律交給 WordPress。在 Weglot 後台修改翻譯時，它不會通知網站：改完請按「清除全站快取」。
- **Linguise，以及使用翻譯網址（子目錄或子網域）的 GTranslate** 自己送出翻譯頁。它們以標明語言的標頭（`Linguise-Original-Language` 或 `X-GT-Lang`）向網站抓取原文頁面，外掛會依語言調整頁面，例如阿拉伯文改用由右至左的版面。YS CACHE 依外掛啟用的語言各存一份原文頁面，這些副本不會送給其他訪客。標頭是其他值的請求交給 WordPress，不寫入。免費版 GTranslate 在瀏覽器裡翻譯，不需要另外的副本。
- **TranslatePress** 開啟 SEO Pack 與自動翻譯時，也能翻譯網址裡的文字。它在頁面渲染時翻譯，之後就把原文網址轉址到翻譯後的網址，所以翻譯網址的那一次渲染不寫入。下一次整批預載之前，預載會把原文網址列為轉址頁；之後就改為請求翻譯後的網址。
- **Polylang** 有些頁面的語言因訪客而異：開啟「偵測瀏覽器語言」時的首頁，以及網址與內容都沒有指明語言的頁面，例如預設語言的網址也帶語言代碼時，沒有設為可翻譯的內容類型。Polylang 先看訪客的語言 Cookie，開啟偵測時再看瀏覽器的語言。提前快取只存這種頁面的預設語言版本，不論網站語言是什麼，預載也以預設語言請求：Polylang 也會給預設語言的訪客收到這份快取，其他訪客由 WordPress 以他們的語言產生頁面或轉址。WordPress 內的快取每種語言各存一份，但開啟偵測時不存首頁。CDN 與伺服器快取（Nginx、YS CLOUD、LiteSpeed）分不出這些訪客，所以這種頁面不交給它們。其他外掛或自訂程式碼也以 `pll_preferred_language` 篩選器決定語言時（例如依國家），提前快取也不儲存這種頁面。
- Weglot、ConveyThis、Linguise 與 GTranslate 都能依瀏覽器語言把訪客轉址。轉址以 PHP 執行，頁面由提前快取送出時不會執行。網站需要這種轉址時，請關閉「在 WordPress 載入前送出快取頁面」：WordPress 內的快取在轉址之後才送出頁面。

#### PixelYourSite 設定

YS CACHE 和 WP Rocket 一樣，把含 PixelYourSite 輸出的頁面當成一般頁面快取，沿用 PixelYourSite 現有的設定，不需要更改任何選項。

- 送出快取時忽略 PixelYourSite 的 Cookie（包含 `PHPSESSID`），訪客會持續收到快取頁面。
- 產生快取的那一次渲染，會請 PixelYourSite 不要為這個請求開啟 PHP session（`pys_skip_session` 篩選器）。不讀這個篩選器的舊版（例如 11.2）改為在這次請求略過它開啟 session 的步驟。提前命中完全不執行 PHP，所以這與每一次快取命中的行為相同。WordPress 內的快取對每個能寫入或送出的頁面也這樣做，HTML 交給 CDN、伺服器快取或 LiteSpeed 時也一樣：開了 session，PHP 會送出 `no-store`，任何頁面都快取不了。不會寫入的請求照常開啟 session，PixelYourSite 仍記得到著陸頁：購物車、結帳與帳戶頁、404 頁面、排除路徑、依瀏覽器自動切換語言時的每一頁，以及使用提前快取時，依訪客所在地計價的商店的頁面。
- 已經帶有 `PHPSESSID` 的訪客（PixelYourSite 在搜尋、加入購物車這類不會快取的請求設定）也能產生快取，因為他們的渲染同樣不會開啟 session。
- PixelYourSite 以 AJAX 傳送伺服器事件時，它的瀏覽器指令碼每次瀏覽都會產生新的事件 ID；拿到同一份快取 HTML 的訪客，仍會送出各自配對的瀏覽器與伺服器事件。
- 若 PixelYourSite 設定為在 WordPress 渲染頁面時直接送出伺服器事件（開了 Meta 轉換 API 這類伺服器 API，而伺服器事件的兩個 AJAX 選項沒有都開啟），預載會自動暫停，避免記錄假的造訪；一般訪客的渲染仍會寫入快取。沒有任何像素開伺服器 API，或只開了只送訂單事件的 Google Analytics Measurement Protocol 時，照常預載；PixelYourSite 的「Pixel IDs」總開關關閉、頁面只載入 Google Tag Manager 時也一樣。
- 最後一道保險：PixelYourSite 輸出含有某位訪客的資料（例如使用者 ID、進階比對個資或購買事件）時不寫入。乾淨的訪客渲染不會出現這些資料。

#### 驗證步驟

1. 儲存設定或清除 HTML 快取，等到「快取設定 → HTML 快取」顯示沒有待處理的預載頁面。
2. 開啟無痕視窗與「開發人員工具 → 網路」，依序造訪首頁、分類與商品。逐一選取主文件，確認帶有 `X-YS-Cache: HIT` 與 `X-YS-Cache-Engine: early`。預載尚未處理的頁面第一次會顯示 `X-YS-Cache-Early: miss`，下一次就會命中。
3. 重新整理頁面。重新整理現在也會命中，狀態為 `200` 或 `304 Not Modified`，即使勾選開發人員工具的「停用快取」也一樣。
4. 用第二個瀏覽器設定檔開啟相同頁面，它沒有第一個設定檔的任何 Cookie。預載完成後，第一次造訪就會命中。將開發人員工具切換為手機裝置並重新整理，確認手機版本。
5. 在網址加上 `?utm_source=test` 仍會命中；尚未快取的頁面會顯示 `X-YS-Cache-Early: miss`，之後不帶參數的網址就會命中。加上 `?test=1` 會顯示 `X-YS-Cache-Early: query`。登入，或在購物車選項關閉時把商品加入購物車，會顯示 `X-YS-Cache-Early: cookie`。
6. 使用 PixelYourSite 時，比較兩個設定檔的事件請求，兩者應各自送出不同的事件 ID。

### 表單和快取效期

使用提前快取時，含 WPForms、Fluent Forms、JetFormBuilder 或 Contact Form 7 表單的頁面和其他頁面一樣快取。訪客 nonce 與 WPForms 依時間產生的權杖，有效期都比一份快取的壽命長。開啟「Enable csrf protection」的 JetFormBuilder 表單不會寫入，因為該權杖屬於載入頁面的那位訪客。表單若依賴頁面上沒有印出的伺服器端工作階段狀態（例如答案存在 PHP session 的驗證碼），請把該頁加入「排除」。未使用提前快取時，本機頁面快取仍會檢查當前頁面的短代碼、區塊及實際輸出：WPForms、Fluent Forms 和 JetFormBuilder 預設繞過快取，因為表單可能含會到期的權杖、工作階段資料、動態欄位或付款及驗證狀態；Contact Form 7 預設也會繞過。 [WPForms 快取與表單權杖](https://wpforms.com/docs/how-to-optimize-cache-settings-to-fix-submission-errors/) · [Fluent Forms 付款及快取](https://fluentforms.com/why-fluent-forms-payments-break-with-caching-plugins-and-solutions/)

只有在網站讓 `fluentform/nonce_verify` 篩選器回傳 `true` 時，Fluent Forms 才會檢查送出表單的 nonce。這種網站上，含 Fluent Forms 表單的頁面只存到目前這半個 nonce 有效期結束為止。訪客打開快取頁面後，至少還有一半的有效期可以送出表單，與沒有快取時保證的相同。Fluent Forms 的權杖式防垃圾使用另一個 nonce，規則相同。YS CACHE 不會在表單加入任何程式，也不會自己送出表單。分頁開著超過 nonce 有效期才送出時，會看到表單外掛自己的錯誤訊息，與沒有快取時一樣。

#### 簡單公開表單頁面（Beta）

在「公開表單路徑（Beta）」每行填一個公開路徑，例如 `/contact/` 及 `/en/contact/`。本機頁面快取最多五分鐘，也會遵守較短的頁面效期。請在上層伺服器及 CDN 排除這些 HTML 路徑，來源站會送出 private、no-store 標頭。

| 表單及版本 | 可使用本機快取的範圍 | 已驗證的訪客送出流程 |
| --- | --- | --- |
| WPForms Lite 2.0.5.1 | 頁面內容只有一個原生表單短代碼。每位訪客取得新的欄位、時間權杖、來源網址與腳本設定。 | AJAX 送出及成功確認 |
| Fluent Forms 免費版 6.2.17、7.0.1 | 一般頁面（含首頁）裡的一張表單，以外掛原生短代碼放入，例如 `[fluentform id="3"]`。欄位可用文字、姓名、電子郵件、留言，以及固定選項的單選與下拉。頁面其他部分重複使用，每位訪客取得新的表單及腳本設定。 | 在 WebKit 與 Chromium 驗證 AJAX 成功、必填錯誤，且只保存一筆紀錄 |
| JetFormBuilder 3.6.8.2 | 一張只有文字、留言、送出按鈕的公開表單，可沒有送出動作或只設定一個 Send Email 動作。每位訪客取得新的欄位及簽章。 | 原生送出並轉向成功頁 |
| Contact Form 7 6.2.x | 只有一個原生短代碼的專用表單頁可在本機重用已驗證的公開內容。另含短代碼或動態區塊的頁面會繞過快取。 | 6.2.5 的表單回應端點 |

若要啟用前三項整合，請開啟公開路徑下方的逐位訪客表單開關。既有 Contact Form 7 路徑會保留原來的範圍，直到你開啟這項設定。編輯器動態產生的表單與頁尾小工具會使用原生頁面渲染，保留表單周圍的訪客專屬內容。其他版本或欄位亦會回到原生渲染。此功能需明確填入路徑，產生的 HTML 限來源站使用。

使用提前快取時，含 Fluent Forms 的頁面已經照上面的說明快取，通常不需要填在這裡。填入的路徑會離開提前快取：每次造訪都由 WordPress 載入，頁面取自本機快取，表單則由表單外掛為這位訪客渲染。

填入的 Fluent Forms 頁面遇到下列情況時，整頁由 WordPress 渲染，和沒有快取時相同：

- 頁面還有別的表單；或表單來自區塊、版型工具的元件、頁尾，或短代碼除了 `id` 還有其他屬性。
- 表單有其他欄位（例如核取方塊、檔案上傳、付款）、條件邏輯、預填的值，或在選項、預設選擇裡使用 `{get.kind}` 這類短碼。
- 開啟 CAPTCHA 或權杖式防垃圾。誘捕欄位（honeypot）可以使用。
- 自訂程式在渲染表單時執行，例如掛在 `fluentform/rendering_field_data_select`。送出表單時才執行的程式（例如 `fluentform/submission_inserted`）不影響。

要確認填入的頁面，請用無痕視窗開啟兩次，查看主文件的 `X-YS-Cache` 標頭。先 `MISS` 再 `HIT`，表示頁面取自本機快取，表單是新的。兩次都是 `BYPASS`，表示整頁由 WordPress 渲染。

付款、CAPTCHA、預填或私人欄位、登入限制、檔案上傳及有自訂表單掛鉤的頁面維持排除。YS CACHE 若偵測到其他動態表單或敏感輸出，整頁也會繞過快取。請保留原本的表單防護及送出設定。上線前，請在測試站用訪客身分確認表單正常顯示並送出一筆測試資料。 [Contact Form 7 短代碼說明](https://contactform7.com/faq/)

#### 讓單一內嵌表單維持即時渲染

1. 在同一個 WordPress 網站建立獨立頁面，例如 `/contact-form/`，加入表單外掛原生短代碼。表單頁由外掛正常渲染，保留原本的驗證及送出流程。
2. 在 YS CACHE 及各個會快取 HTML 的伺服器和 CDN 層排除表單頁。各語系的表單網址也要一起排除。
3. 用外層頁面的編輯器或版型工具，加入支援的同源 iframe。外層頁面若符合其他快取條件，仍然可以快取。

```html
<iframe src="/contact-form/" title="聯絡表單" loading="lazy" height="640"></iframe>
```

先確認網站的框架政策允許同源內嵌，分別檢查外層頁面的快取狀態與表單頁的排除結果，再用 iframe 在測試站送出一筆測試資料。各語系都應驗證，並確認欄位檢查及送出後的提示。

### 背景清除與庫存

請保持 WordPress Cron 運作，以處理排入佇列的變更。內容編輯先合併 15 秒，庫存變更先合併 60 秒，再由背景工作處理。連線中斷、限流和伺服器暫時錯誤會在 24 小時內逐步拉長重試間隔。若 Cron 錯過最後排定的時間，下一次執行會補做最後一次嘗試。停用訪客觸發 WP-Cron 的網站需要主機排程。提前命中 HTML 時，請求會在 WordPress 啟動排程前結束，因此多數造訪都命中快取的網站，也需要主機排程來執行預載。本機 HTML 每次讀取都會檢查到期時間。可在「快取設定 → HTML 快取」查看上次結果與下次嘗試時間。LiteSpeed 透過 HTTP 請求 `wp-cron.php`，讓背景工作能偵測伺服器快取。

WooCommerce 庫存更新會清除受影響的商品頁及已發布的語系版本（使用 Weglot 或 ConveyThis 時，翻譯頁會顯示舊庫存，直到快取到期）。可售狀態改變時，也會清除商店、相關分類、標籤、品牌與商品屬性彙整頁，以及首頁。包含該商品的組合商品也一起清除。本機 HTML 快取會在同一個請求中清除，並由預載重新產生；伺服器與 CDN 清除則等背景合併時間後執行。若其他頁面嵌入會顯示庫存的內容，可以用 `ys_cache_stock_purge_urls` 加入清除範圍。若來源整合只支援整站清除，這些庫存變更會依原有快取效期更新，也可手動清除整站。

### 個別頁面控制與工具

#### 不要快取某個頁面

管理員在文章、頁面、商品或其他公開內容的編輯畫面，會看到「YS CACHE」方塊與「不要快取這個頁面」，作用與 WP Rocket 的「Never cache this page」相同。勾選後，YS CACHE 不會儲存這個頁面（提前快取與 WordPress 內的快取都不會），送出時加上 `Cache-Control: no-store`，也會告訴 LiteSpeed 與 Nginx Cache 不要儲存，預載也會略過它。勾選後儲存時，已經存在的快取也會清除，包括這個頁面在 TranslatePress 各語言的網址。這個選項存在文章的自訂欄位 `_ys_cache_never_cache`，勾選時是 `1`；用 WP-CLI、YS MCP 或其他外掛寫入這個欄位，也會一起清除。「自動清除」關著時，CDN 與主機的快取只通知一次，失敗不會重試。無法逐頁清除的網站（由 YS CLOUD 儲存 HTML，或以 Weglot、ConveyThis 翻譯頁面）改為清除全站：在請求結束時清除一次，不論一次勾選了幾頁。「自動清除」關著、沒有 CDN 儲存 HTML，而 YS CLOUD 的伺服器快取開著或沒有回應時也一樣。設為「文章頁面」的頁面與 WooCommerce 商店頁也可以勾選。列出這個項目的彙整頁等其他頁面照常快取。`utm_source` 等追蹤參數仍會在 WordPress 載入前拿掉；如果伺服器上的程式會讀取它們（例如依網址填入隱藏欄位的表單），請改把路徑加到「排除 → 路徑」。

#### 清除單一項目

在文章、頁面、商品、其他公開內容，以及公開分類法的分類列表中，管理員會在每個已發布項目下方看到「清除快取」，作用與工具列的「清除此頁快取」相同。

#### WP-CLI

- `wp ys-cache status` 顯示頁面快取、預載與背景工作的狀態，以及最近幾次清除全站的原因；加上 `--format=json` 方便程式讀取，以名稱為鍵的清單即使是空的也輸出成 JSON 物件。
- `wp ys-cache purge <url>...` 清除本站一個或多個公開頁面，網址不帶查詢字串；`wp ys-cache purge --all` 清除全部快取。沒有網址也沒有 `--all` 時會回報錯誤，什麼都不清除。
- `wp ys-cache preload` 立刻執行一輪預載，不會接著開始下一輪；加上 `--all` 改為排入所有公開頁面，`--status` 只顯示佇列。什麼都做不了時（例如提前快取沒有運作、另一輪正在執行、預載暫停），指令會以錯誤結束並說明原因。

請用執行網站的同一個使用者身分執行這些指令，才能使用快取檔案。

#### 網站健康狀態

「工具 → 網站健康狀態」有兩項 YS CACHE 檢查。「YS CACHE 頁面快取」會在快取或提前快取關閉、沒有運作時提醒，例如 `WP_CACHE` 沒有開啟，或其他外掛換掉了 `wp-content/advanced-cache.php`；另一個頁面快取外掛讓 YS CACHE 不送出也不儲存頁面時也會提醒；由 YS CLOUD、Nginx、LiteSpeed 或 CDN 快取 HTML 時一樣會提醒，因為這時 YS CACHE 不會送出讓它們快取的標頭。沒有這種情況時，由 YS CLOUD、Nginx 或 LiteSpeed 快取 HTML 會說明。CDN 快取 HTML、TranslatePress 自動偵測語言或多站台網路裡的網站，提前快取不會運作，這項檢查不會要求開啟它。「YS CACHE 背景工作」與設定頁相同，會在背景工作等待 WP-Cron 太久時提醒。WordPress 每週也會在 WP-Cron 裡重跑網站健康檢查；這兩項只在有人打開網站健康狀態畫面時才檢查，因為 WP-Cron 可能從命令列執行，那裡看不到提前快取。

#### 過期的快取

使用 YS CACHE 的快取時，WP-Cron 每小時會刪除提前快取與 WordPress 內快取裡過期的檔案，各最多花 2 秒，沒有開預載的網站儲存空間也不會一直增加。整批預載裡原本的清理照舊。
