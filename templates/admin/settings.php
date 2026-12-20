<?php

defined( 'ABSPATH' ) || exit;

$enhance = $providers['enhance'] ?? [];
$opcache = $providers['opcache'] ?? [];
$opcacheReady = \YangSheep\Cache\YSCacheProviders::opcacheAvailable();
$opcacheUnavailable = __( 'This PHP runtime must have OPcache enabled and allow WordPress to reset it.', 'ys-cache' );
$nginxSettings = $providers['nginx'] ?? [];
$nginxReady = ! empty( $nginx['available'] );
$nginxSupportsAll = $nginxReady && ! empty( $nginx['supports_all'] );
$nginxMessage = $nginx['message'] ?? __( 'A verified Nginx purge connection is required.', 'ys-cache' );
$nginxEnableToPurge = __( 'Enable and save the Nginx integration before purging.', 'ys-cache' );
$nginxPurgeReady = $nginxSupportsAll && ! empty( $nginxSettings['enabled'] );
$nginxPurgeReason = $nginxSupportsAll ? $nginxEnableToPurge : $nginxMessage;
$liteSpeedSettings = $providers['litespeed'] ?? [];
$liteSpeedReady = ! empty( $liteSpeed['available'] );
$liteSpeedPurgeReady = $liteSpeedReady && ! empty( $liteSpeedSettings['enabled'] );
$liteSpeedEnableToPurge = __( 'Enable and save the LiteSpeed Cache integration before purging.', 'ys-cache' );
$cloudConnectionNeeded = __( 'Save the YS CLOUD connection with its control panel URL, domain ID, and API token.', 'ys-cache' );
$cloudEnableToPurge = __( 'Enable and save the YS CLOUD integration before purging.', 'ys-cache' );
$cloudPurgeReady = $hasEnhanceConnection && ! empty( $enhance['enabled'] );
$cdnRows = $providers['cdn'] ?? [];
$cdnPurgeReady = (bool) array_filter( $cdnRows, [ \YangSheep\Cache\YSCacheProviders::class, 'cdnPurgeReady' ] );
$cdnPurgeUnavailable = __( 'Save a CDN layer with API purging enabled, a resource ID, and a valid credential configuration.', 'ys-cache' );
$localPurgeReady = \YangSheep\Cache\YSCache::usesLocalHtml( $settings );
$fullPurgeReady = $localPurgeReady || $nginxPurgeReady || $liteSpeedPurgeReady || $cloudPurgeReady || $cdnPurgeReady
    || ( $opcacheReady && ! empty( $opcache['enabled'] ) );
$assetSettings = $settings['assets'] ?? [];
$credentialMissing = __( 'Not configured', 'ys-cache' );
$credentialSaved = __( 'Saved. Leave blank to keep it.', 'ys-cache' );
// 憑證欄位依服務商與 Cloudflare 驗證方式顯示不同名稱（JS 切換時讀取 data-*）。
$credentialLabels = [
    'cloudflare-token' => __( 'Cloudflare API Token', 'ys-cache' ),
    'cloudflare-global-key' => __( 'Cloudflare Global API Key', 'ys-cache' ),
    'bunny' => __( 'Bunny account API key', 'ys-cache' ),
    'gcore' => __( 'Gcore API token', 'ys-cache' ),
];
$ttlUnits = [ 's' => [ 'S', 1 ], 'min' => [ 'MIN', 60 ], 'hr' => [ 'HR', 3600 ], 'day' => [ 'DAY', 86400 ] ];
$ttlUnit = $settings['ttl_unit'] ?? 's';
if ( ! is_string( $ttlUnit ) || ! isset( $ttlUnits[ $ttlUnit ] ) ) {
    $ttlUnit = 's';
}
$ttlFactor = $ttlUnits[ $ttlUnit ][1];
// 頁面內的訪客 nonce 至少有效 12 小時，時效上限與儲存時一致；超過上限的舊設定以上限顯示。
$ttlMaxSeconds = \YangSheep\Cache\Database\YSCacheSettingsRepo::MAX_TTL_SECONDS;
$ttlSeconds = max( 1, min( $ttlMaxSeconds, (int) $settings['ttl_seconds'] ) );
$ttlNumber = static fn ( float $value ): string => rtrim( rtrim( sprintf( '%.16F', $value ), '0' ), '.' );
$ttlValue = $ttlNumber( $ttlSeconds / $ttlFactor );
$ttlMax = $ttlNumber( $ttlMaxSeconds / $ttlFactor );
$earlyActive = ! empty( $earlyActive );
$earlyBlocked = ! empty( $settings['early'] ) && $localPurgeReady && ! $earlyActive;
// 提前快取因為 WP_CACHE 不能運作（或剛在 wp-config.php 開啟）時，以這個原因取代一般的說明。
$wpConfigStatus = isset( $wpConfigStatus ) && is_string( $wpConfigStatus ) ? $wpConfigStatus : null;
$wpConfigPath = isset( $wpConfigPath ) && is_string( $wpConfigPath ) ? $wpConfigPath : null;
$wpConfigMessage = $wpConfigStatus !== null ? \YangSheep\Cache\YSCacheWpConfig::message( $wpConfigStatus ) : '';
// 要自己修改時怎麼改（依檔案內容：已經有定義時改那個定義，不再加一行）。
$wpConfigManual = $wpConfigStatus !== null ? \YangSheep\Cache\YSCacheWpConfig::manual( $wpConfigStatus ) : '';
$preloadStatus = isset( $preloadStatus ) && is_array( $preloadStatus ) ? $preloadStatus : null;
$earlyStats = isset( $earlyStats ) && is_array( $earlyStats ) ? $earlyStats : null;
$ignoreParams = is_string( $settings['ignore_params'] ?? null ) ? $settings['ignore_params'] : '';
$cacheQueryParams = is_string( $settings['cache_query_params'] ?? null ) ? $settings['cache_query_params'] : '';
$sections = [
    'settings' => [ __( 'Cache settings', 'ys-cache' ), 'admin-settings', [
        'html' => __( 'HTML cache', 'ys-cache' ),
        'exclusions' => __( 'Exclusions', 'ys-cache' ),
        'opcache' => 'OPcache',
        'guard' => __( 'DoS protection', 'ys-cache' ),
    ] ],
    'optimization' => [ __( 'Asset optimization', 'ys-cache' ), 'performance', [
        'css' => 'CSS',
        'javascript' => 'JavaScript',
    ] ],
    'integrations' => [ __( 'Integrations', 'ys-cache' ), 'admin-network', [
        'detection' => __( 'Automatic detection', 'ys-cache' ),
        'cdn' => __( 'CDN layers', 'ys-cache' ),
        'ys-cloud' => __( 'YS CLOUD Integration', 'ys-cache' ),
        'nginx' => __( 'Nginx Cache (Beta)', 'ys-cache' ),
        'litespeed' => __( 'LiteSpeed Cache (Beta)', 'ys-cache' ),
    ] ],
    'help' => [ __( 'Help', 'ys-cache' ), 'book-alt', [
        'connections' => __( 'Connection setup', 'ys-cache' ),
        'exclusion-guide' => __( 'Exclusion guide', 'ys-cache' ),
        'import' => __( 'Automatic import', 'ys-cache' ),
    ] ],
];
$renderRow = static function ( array $row, ?int $index = null ) use ( $credentialMissing, $credentialSaved, $credentialLabels ): void {
    $type = $row['provider'] ?? 'cloudflare';
    // Cloudflare 只有 Global API Key 需要帳號 Email；已存的 Email 代表使用 Global API Key。
    $globalKey = $type === 'cloudflare' && ( $row['auth_email'] ?? '' ) !== '';
    $credentialLabel = $credentialLabels[ $type === 'cloudflare' ? ( $globalKey ? 'cloudflare-global-key' : 'cloudflare-token' ) : $type ] ?? $credentialLabels['cloudflare-token'];
    $scope = $row['scope'] ?? ( ( $row['role'] ?? '' ) === 'images' || $type === 'cname' ? 'static' : 'all' );
    $purgePolicy = \YangSheep\Cache\YSCacheProviders::autoPurgePolicy( $row );
    $hasCredential = $index !== null && \YangSheep\Cache\YSCacheProviders::cdnHasCredential( $row );
    $lookupNoteId = $index === null ? '' : 'ys-cache-cdn-lookup-note-' . $index;
    ?>
    <fieldset class="ys-cache-cdn" data-cdn-row data-saved-index="<?php echo esc_attr( $index === null ? '' : (string) $index ); ?>" data-has-credential="<?php echo $hasCredential ? '1' : '0'; ?>">
        <legend><?php esc_html_e( 'CDN layers', 'ys-cache' ); ?></legend>
        <button type="button" class="ys-cache-cdn-remove" data-cdn-remove aria-label="<?php esc_attr_e( 'Remove CDN layer', 'ys-cache' ); ?>" title="<?php esc_attr_e( 'Remove CDN layer', 'ys-cache' ); ?>">
            <span class="dashicons dashicons-trash" aria-hidden="true"></span>
        </button>
        <div class="ys-cache-grid">
            <label><?php esc_html_e( 'Provider', 'ys-cache' ); ?>
                <select data-key="provider">
                    <?php foreach ( [ 'cloudflare' => 'Cloudflare', 'gcore' => 'Gcore', 'bunny' => 'Bunny CDN', 'cname' => 'CNAME' ] as $id => $name ) : ?>
                        <option value="<?php echo esc_attr( $id ); ?>" <?php selected( $id, $type ); ?>><?php echo esc_html( $name ); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label><?php esc_html_e( 'CDN delivery scope', 'ys-cache' ); ?>
                <select data-key="scope">
                    <option value="all" <?php selected( 'all', $scope ); ?>><?php esc_html_e( 'Entire site', 'ys-cache' ); ?></option>
                    <option value="html" <?php selected( 'html', $scope ); ?>><?php esc_html_e( 'HTML only', 'ys-cache' ); ?></option>
                    <option value="code" <?php selected( 'code', $scope ); ?>><?php esc_html_e( 'JavaScript and CSS', 'ys-cache' ); ?></option>
                    <option value="static" <?php selected( 'static', $scope ); ?>><?php esc_html_e( 'Static assets (JavaScript, CSS, images, and more)', 'ys-cache' ); ?></option>
                    <option value="html_code" <?php selected( 'html_code', $scope ); ?>><?php esc_html_e( 'HTML, JavaScript, and CSS', 'ys-cache' ); ?></option>
                </select>
            </label>
            <label><?php esc_html_e( 'Hostname', 'ys-cache' ); ?>
                <input type="text" data-key="hostname" value="<?php echo esc_attr( $row['hostname'] ?? '' ); ?>" placeholder="cdn.example.com">
            </label>
            <label data-api-only><?php esc_html_e( 'Zone / Resource ID', 'ys-cache' ); ?>
                <input type="text" data-key="zone_id" value="<?php echo esc_attr( $row['zone_id'] ?? '' ); ?>">
            </label>
            <label data-api-only data-cloudflare-only><?php esc_html_e( 'Cloudflare credential type', 'ys-cache' ); ?>
                <select data-key="auth_type">
                    <option value="token" <?php selected( ! $globalKey ); ?>><?php esc_html_e( 'API Token (recommended, no email)', 'ys-cache' ); ?></option>
                    <option value="global_key" <?php selected( $globalKey ); ?>><?php esc_html_e( 'Global API Key (needs the account email)', 'ys-cache' ); ?></option>
                </select>
            </label>
            <label data-api-only><span data-credential-label<?php foreach ( $credentialLabels as $kind => $label ) : ?> data-<?php echo esc_attr( $kind ); ?>="<?php echo esc_attr( $label ); ?>"<?php endforeach; ?>><?php echo esc_html( $credentialLabel ); ?></span>
                <input type="password" data-key="token" autocomplete="new-password" placeholder="<?php echo esc_attr( $hasCredential ? $credentialSaved : $credentialMissing ); ?>">
            </label>
            <label data-api-only data-cloudflare-only data-global-key-only <?php echo $globalKey ? '' : 'hidden'; ?>><?php esc_html_e( 'Cloudflare account email', 'ys-cache' ); ?>
                <input type="email" data-key="auth_email" autocomplete="email" value="<?php echo esc_attr( $row['auth_email'] ?? '' ); ?>" <?php echo $globalKey ? 'required' : 'disabled'; ?>>
            </label>
            <label data-api-only><?php esc_html_e( 'Automatic purge policy', 'ys-cache' ); ?>
                <select data-key="auto_purge">
                    <option value="inherit" <?php selected( $purgePolicy, 'inherit' ); ?>><?php esc_html_e( 'Follow site settings', 'ys-cache' ); ?></option>
                    <option value="off" <?php selected( $purgePolicy, 'off' ); ?>><?php esc_html_e( 'Manual only', 'ys-cache' ); ?></option>
                </select>
            </label>
        </div>
        <div class="ys-cache-options">
            <label data-api-only><input type="checkbox" data-key="enabled" <?php checked( ! empty( $row['enabled'] ) ); ?>> <?php esc_html_e( 'Enable API purging', 'ys-cache' ); ?></label>
            <label data-html-only><input type="checkbox" data-key="html_cache_verified" <?php checked( ! empty( $row['html_cache_verified'] ) ); ?>> <?php esc_html_e( 'I verified the CDN bypass rules for stateful requests.', 'ys-cache' ); ?></label>
            <label data-rewrite-option><input type="checkbox" data-key="rewrite_urls" <?php checked( ! empty( $row['rewrite_urls'] ) ); ?>> <?php esc_html_e( 'Rewrite public asset URLs to this CDN hostname', 'ys-cache' ); ?></label>
            <?php if ( ! empty( $row['rewrite_images'] ) ) : ?>
                <label data-rewrite-option><input type="checkbox" data-key="rewrite_images" checked> <?php esc_html_e( 'Keep legacy Media Library image rewriting', 'ys-cache' ); ?></label>
            <?php endif; ?>
            <label data-api-only data-cloudflare-only data-full-zone-only><input type="checkbox" data-key="purge_entire_zone" <?php checked( ! empty( $row['purge_entire_zone'] ) ); ?>> <?php esc_html_e( 'Purge the entire Cloudflare zone', 'ys-cache' ); ?></label>
            <label data-api-only><input type="checkbox" data-key="clear_token"> <?php esc_html_e( 'Remove stored credential', 'ys-cache' ); ?></label>
        </div>
        <div class="description" data-cdn-provider-notes>
            <p data-cdn-provider-note="cloudflare" hidden><?php esc_html_e( 'Look up an existing Cloudflare zone by its hostname, or enter the zone ID to verify it. An API Token needs no account email; give it Zone Read and Cache Purge for that zone. Choose Global API Key only for an older setup, and also enter the Cloudflare account email.', 'ys-cache' ); ?></p>
            <p data-cdn-provider-note="bunny" hidden><?php esc_html_e( 'Look up an existing Bunny CDN Pull Zone by its hostname, or enter the Pull Zone ID to verify it. Use your Bunny account API key.', 'ys-cache' ); ?></p>
            <p data-cdn-provider-note="gcore" hidden><?php esc_html_e( 'Look up an existing Gcore CDN resource by its hostname, or enter the resource ID to verify it. Use your Gcore API token.', 'ys-cache' ); ?></p>
            <p data-cdn-provider-note="cname" hidden><?php esc_html_e( 'CNAME mode rewrites eligible URLs to an existing CDN hostname that already works in DNS. Use a provider layer for API lookup and purging.', 'ys-cache' ); ?></p>
        </div>
        <div class="ys-cache-actions">
            <button type="button" class="button" data-cdn-discover data-api-only data-find="<?php esc_attr_e( 'Find resource ID', 'ys-cache' ); ?>" data-verify="<?php esc_attr_e( 'Verify resource', 'ys-cache' ); ?>" <?php if ( $lookupNoteId !== '' ) : ?>aria-describedby="<?php echo esc_attr( $lookupNoteId ); ?>"<?php endif; ?> disabled><?php esc_html_e( 'Find resource ID', 'ys-cache' ); ?></button>
            <button type="button" class="button" data-cdn-up><?php esc_html_e( 'Move up', 'ys-cache' ); ?></button>
            <button type="button" class="button" data-cdn-down><?php esc_html_e( 'Move down', 'ys-cache' ); ?></button>
        </div>
        <p class="description" <?php if ( $lookupNoteId !== '' ) : ?>id="<?php echo esc_attr( $lookupNoteId ); ?>"<?php endif; ?> data-cdn-lookup-note data-api-only hidden><?php esc_html_e( 'Enter a valid hostname or resource ID and an API credential to look up an existing resource. Asset-only layers also need a hostname.', 'ys-cache' ); ?></p>
        <p class="description" data-cdn-enable-note data-api-only hidden><?php esc_html_e( 'An existing resource ID and API credential are needed to enable purging. Asset-only layers also need a hostname.', 'ys-cache' ); ?></p>
        <p data-cdn-status class="description" aria-live="polite"></p>
    </fieldset>
    <?php
};
?>
<div class="wrap ys-cache-admin" id="ys-cache-admin"
    data-nonce="<?php echo esc_attr( wp_create_nonce( 'ys_cache_admin' ) ); ?>"
    data-error="<?php esc_attr_e( 'The request failed. Try again.', 'ys-cache' ); ?>"
    data-rules-too-long="<?php esc_attr_e( 'A rule list is longer than 12,000 bytes (about 4,000 Chinese characters), so the settings were not saved. Shorten it and save again.', 'ys-cache' ); ?>"
    data-confirm-cdn-removal="<?php esc_attr_e( 'Remove this CDN layer? The change will apply when you save your settings.', 'ys-cache' ); ?>"
    data-credential-missing="<?php echo esc_attr( $credentialMissing ); ?>"
    data-credential-saved="<?php echo esc_attr( $credentialSaved ); ?>"
    data-has-enhance="<?php echo $hasEnhanceConnection ? '1' : '0'; ?>"
    data-enhance-enabled="<?php echo ! empty( $enhance['enabled'] ) ? '1' : '0'; ?>"
    data-nginx-enabled="<?php echo ! empty( $nginxSettings['enabled'] ) ? '1' : '0'; ?>"
    data-nginx-supports-all="<?php echo $nginxSupportsAll ? '1' : '0'; ?>"
    data-litespeed-enabled="<?php echo ! empty( $liteSpeedSettings['enabled'] ) ? '1' : '0'; ?>"
    data-litespeed-available="<?php echo $liteSpeedReady ? '1' : '0'; ?>"
    data-opcache-available="<?php echo $opcacheReady ? '1' : '0'; ?>"
    data-opcache-enabled="<?php echo ! empty( $opcache['enabled'] ) ? '1' : '0'; ?>"
    data-local-enabled="<?php echo $localPurgeReady ? '1' : '0'; ?>"
    data-cdn-purge-ready="<?php echo $cdnPurgeReady ? '1' : '0'; ?>"
    data-max-layers="<?php echo (int) \YangSheep\Cache\YSCacheProviders::MAX_CDN_LAYERS; ?>">
    <header class="ys-cache-header">
        <h1><span class="dashicons dashicons-performance" aria-hidden="true"></span> <?php esc_html_e( 'Cache Management', 'ys-cache' ); ?></h1>
        <p><?php esc_html_e( 'Manage HTML caching, exclusions, and purge integrations for this site.', 'ys-cache' ); ?></p>
    </header>
    <div class="ys-cache-layout">
    <aside class="ys-cache-sidebar" aria-labelledby="ys-cache-purge-heading">
        <h2 id="ys-cache-purge-heading"><?php esc_html_e( 'Purge cache', 'ys-cache' ); ?></h2>
        <div class="ys-cache-purge-actions">
            <?php foreach ( [
                'all' => [ __( 'Purge entire site', 'ys-cache' ), $fullPurgeReady, __( 'Enable and save at least one available cache layer for a whole-site purge.', 'ys-cache' ) ],
                'local' => [ __( 'Purge HTML cache', 'ys-cache' ), $localPurgeReady, __( 'Enable and save local HTML caching to clear it here.', 'ys-cache' ) ],
                'nginx' => [ __( 'Purge Nginx cache', 'ys-cache' ), $nginxPurgeReady, $nginxPurgeReason ],
                'cdn' => [ __( 'Purge CDN', 'ys-cache' ), $cdnPurgeReady, $cdnPurgeUnavailable ],
                'opcache' => [ __( 'Reset OPcache', 'ys-cache' ), $opcacheReady, $opcacheUnavailable ],
            ] as $scope => [ $label, $available, $reason ] ) : ?>
                <div class="ys-cache-purge-item">
                    <button type="button" class="button<?php echo $scope === 'all' ? ' ys-cache-purge-main' : ''; ?>" data-purge="<?php echo esc_attr( $scope ); ?>" <?php disabled( ! $available ); ?>
                        aria-describedby="ys-cache-purge-reason-<?php echo esc_attr( $scope ); ?>"><?php echo esc_html( $label ); ?></button>
                    <p id="ys-cache-purge-reason-<?php echo esc_attr( $scope ); ?>" class="description" data-purge-reason="<?php echo esc_attr( $scope ); ?>" <?php echo $available ? 'hidden' : ''; ?>><?php echo esc_html( $reason ); ?></p>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="ys-cache-status" data-purge-status role="status" aria-live="polite"></div>
        <ul class="ys-cache-results ys-cache-purge-results" aria-live="polite"></ul>
    </aside>
    <div class="ys-cache-main">
    <div class="ys-cache-status" data-settings-status role="status" aria-live="polite"></div>
    <?php if ( '' !== $blocking ) : ?>
        <p class="notice notice-warning" data-blocking="<?php echo esc_attr( $blocking ); ?>"><?php echo esc_html( \YangSheep\Cache\YSCache::blockingNotice( $blocking ) ); ?></p>
    <?php endif; ?>
    <?php if ( ! $storageReady ) : ?>
        <p class="notice notice-error"><?php esc_html_e( 'The HTML cache directory is not writable. Set YS_CACHE_STORAGE_ROOT to a directory outside the site root.', 'ys-cache' ); ?></p>
    <?php endif; ?>

    <div class="ys-cache-primary-tabs" role="group" aria-label="<?php esc_attr_e( 'Settings sections', 'ys-cache' ); ?>">
        <?php foreach ( $sections as $key => [ $label, $icon ] ) : ?>
            <button type="button" data-tab-section="<?php echo esc_attr( $key ); ?>" aria-pressed="<?php echo $key === 'settings' ? 'true' : 'false'; ?>">
                <span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span><?php echo esc_html( $label ); ?>
            </button>
        <?php endforeach; ?>
    </div>
    <?php foreach ( $sections as $key => [ $label, , $tabs ] ) : ?>
        <div class="ys-cache-secondary-tabs" role="tablist" aria-label="<?php echo esc_attr( $label ); ?>" data-tab-group="<?php echo esc_attr( $key ); ?>" <?php echo $key !== 'settings' ? 'hidden' : ''; ?>>
            <?php foreach ( $tabs as $tab => $title ) : ?>
                <button type="button" role="tab" id="ys-cache-tab-<?php echo esc_attr( $tab ); ?>" data-tab="<?php echo esc_attr( $tab ); ?>"
                    aria-selected="<?php echo $tab === 'html' ? 'true' : 'false'; ?>" aria-controls="ys-cache-panel-<?php echo esc_attr( $tab ); ?>" tabindex="<?php echo $tab === 'html' ? '0' : '-1'; ?>"><?php echo esc_html( $title ); ?></button>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>

    <form id="ys-cache-settings" class="ys-cache-form">
        <section class="ys-cache-card" role="tabpanel" data-tab-panel="html" id="ys-cache-panel-html" aria-labelledby="ys-cache-tab-html">
            <h2><?php esc_html_e( 'HTML cache', 'ys-cache' ); ?></h2>
            <?php
            $owner = $delegated ? 'external' : ( ! empty( $nginxSettings['enabled'] ) ? 'nginx' : ( ! empty( $liteSpeedSettings['enabled'] ) ? 'litespeed' : ( ! empty( $settings['enabled'] ) ? 'local' : 'disabled' ) ) );
            $ownership = [
                'external' => __( 'YS CLOUD manages the HTML cache.', 'ys-cache' ),
                'nginx' => __( 'Nginx manages the HTML cache.', 'ys-cache' ),
                'litespeed' => __( 'LiteSpeed Cache manages the HTML cache.', 'ys-cache' ),
                // 另一個頁面快取在運作時，YS CACHE 的本機快取不送出也不寫入頁面：說明由誰快取，不說 YS CACHE 在管理。
                'local' => '' !== $blocking ? \YangSheep\Cache\YSCache::blockingNotice( $blocking ) : __( 'YS CACHE manages the HTML cache.', 'ys-cache' ),
                'disabled' => __( 'HTML caching is disabled.', 'ys-cache' ),
            ];
            ?>
            <p data-cache-owner data-external="<?php echo esc_attr( $ownership['external'] ); ?>" data-nginx="<?php echo esc_attr( $ownership['nginx'] ); ?>" data-litespeed="<?php echo esc_attr( $ownership['litespeed'] ); ?>" data-local="<?php echo esc_attr( $ownership['local'] ); ?>" data-disabled="<?php echo esc_attr( $ownership['disabled'] ); ?>"><?php echo esc_html( $ownership[ $owner ] ); ?></p>
            <label class="ys-cache-switch">
                <input name="enabled" type="checkbox" role="switch" <?php checked( ! empty( $settings['enabled'] ) ); ?>>
                <span class="ys-cache-switch-track" aria-hidden="true"></span>
                <?php esc_html_e( 'Enable guest HTML caching when using YS CACHE', 'ys-cache' ); ?>
            </label>
            <div class="ys-cache-lifetime" role="group" aria-labelledby="ys-cache-lifetime-label">
                <label id="ys-cache-lifetime-label" for="ys-cache-lifetime"><?php esc_html_e( 'Cache lifetime', 'ys-cache' ); ?></label>
                <div class="ys-cache-lifetime-fields">
                    <input id="ys-cache-lifetime" name="ttl_value" type="number" min="0" max="<?php echo esc_attr( $ttlMax ); ?>" step="any"
                        value="<?php echo esc_attr( $ttlValue ); ?>" aria-describedby="ys-cache-lifetime-help" data-max-seconds="<?php echo (int) $ttlMaxSeconds; ?>"
                        data-invalid="<?php esc_attr_e( 'Enter a lifetime of 1 second to 12 hours that converts to whole seconds.', 'ys-cache' ); ?>" required>
                    <select name="ttl_unit" aria-label="<?php esc_attr_e( 'Time unit', 'ys-cache' ); ?>">
                        <?php foreach ( $ttlUnits as $value => [ $label, $seconds ] ) : ?>
                            <option value="<?php echo esc_attr( $value ); ?>" data-seconds="<?php echo (int) $seconds; ?>" <?php selected( $value, $ttlUnit ); ?>><?php echo esc_html( $label ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <p class="description" id="ys-cache-lifetime-help"><?php esc_html_e( 'Choose a lifetime from 1 second through 12 hours. The 12-hour cap keeps guest security tokens (nonces) in cached pages valid, and cached HTML can expire sooner for the same reason.', 'ys-cache' ); ?></p>
            <h3><?php esc_html_e( 'Early cache', 'ys-cache' ); ?></h3>
            <label class="ys-cache-switch">
                <input name="early" type="checkbox" role="switch" aria-describedby="ys-cache-early-help<?php echo $earlyBlocked ? ' ys-cache-early-inactive' : ''; ?>" <?php checked( ! empty( $settings['early'] ) ); ?>>
                <span class="ys-cache-switch-track" aria-hidden="true"></span>
                <?php esc_html_e( 'Serve cached pages before WordPress loads', 'ys-cache' ); ?>
            </label>
            <p class="description" id="ys-cache-early-help"><?php
                printf(
                    /* translators: %s: examples of ignored tracking parameters. */
                    esc_html__( 'Covers all public pages. Logged-in users and visitors with a YS CART cart, wishlist, currency selection, or saved comment details still go to WordPress. WooCommerce shoppers with items in the cart follow the option below. Tracking parameters such as %s are ignored. Desktop and phone versions are cached separately.', 'ys-cache' ),
                    implode( esc_html( wp_get_list_item_separator() ), [ '<code>utm_*</code>', '<code>fbclid</code>', '<code>gclid</code>' ] )
                );
            ?></p>
            <?php if ( $earlyBlocked && $wpConfigMessage !== '' ) : ?>
                <div class="notice <?php echo in_array( $wpConfigStatus, [ 'written', 'attach' ], true ) ? 'notice-success' : 'notice-warning'; ?> inline" id="ys-cache-early-inactive" data-wp-config="<?php echo esc_attr( (string) $wpConfigStatus ); ?>">
                    <p><?php echo esc_html( $wpConfigMessage ); ?></p>
                    <?php if ( $wpConfigManual !== '' ) : ?>
                        <p><?php
                            printf(
                                esc_html( $wpConfigManual ),
                                '<code>' . esc_html( $wpConfigPath !== null ? $wpConfigPath : 'wp-config.php' ) . '</code>'
                            );
                        ?></p>
                        <p><code><?php echo esc_html( \YangSheep\Cache\YSCacheWpConfig::MANUAL_LINE ); ?></code></p>
                        <p><?php esc_html_e( 'After you change the file, reload this page.', 'ys-cache' ); ?></p>
                    <?php endif; ?>
                </div>
            <?php elseif ( $earlyBlocked && '' !== $blocking ) : ?>
                <p class="description" id="ys-cache-early-inactive"><?php echo esc_html( \YangSheep\Cache\YSCache::blockingNotice( $blocking ) ); ?></p>
            <?php elseif ( $earlyBlocked ) : ?>
                <p class="description" id="ys-cache-early-inactive"><?php esc_html_e( 'The early cache is not running. It requires HTTPS, WP_CACHE enabled in wp-config.php, a single-site installation, and an advanced-cache.php file that YS CACHE can manage. It also stays off while a CDN layer caches HTML or TranslatePress automatic language detection is active.', 'ys-cache' ); ?></p>
            <?php endif; ?>
            <label class="ys-cache-switch">
                <input name="serve_cart_visitors" type="checkbox" role="switch" aria-describedby="ys-cache-cart-visitors-help" <?php checked( ! empty( $settings['serve_cart_visitors'] ) ); ?>>
                <span class="ys-cache-switch-track" aria-hidden="true"></span>
                <?php esc_html_e( 'Serve cached pages to shoppers with items in the cart', 'ys-cache' ); ?>
            </label>
            <p class="description" id="ys-cache-cart-visitors-help"><?php esc_html_e( 'On by default, as in WP Rocket. Shoppers with items in the cart or a WooCommerce session get cached pages too. Cart, checkout and account pages are never cached, and pages rendered for these shoppers are never stored. WooCommerce cart fragments refresh the mini cart after the page loads. Turn this off if the theme shows cart-dependent prices or messages on catalog pages, or shows the WooCommerce login or registration form on every page: on cached pages, the first submission of that form by a shopper with a session does nothing.', 'ys-cache' ); ?></p>
            <label class="ys-cache-switch">
                <input name="preload" type="checkbox" role="switch" aria-describedby="ys-cache-preload-help<?php echo $preloadStatus !== null || $earlyStats !== null ? ' ys-cache-preload-status' : ''; ?>" <?php checked( ! empty( $settings['preload'] ) ); ?>>
                <span class="ys-cache-switch-track" aria-hidden="true"></span>
                <?php esc_html_e( 'Preload public pages (desktop and phone)', 'ys-cache' ); ?>
            </label>
            <p class="description" id="ys-cache-preload-help"><?php esc_html_e( 'WordPress Cron renders public pages in the background after purges and before cached copies expire. Cache hits do not start WP-Cron, so run it from a server cron job when most visits are cached.', 'ys-cache' ); ?></p>
            <?php
            // 命令列（WP-CLI、主機排程）用不了快取資料夾或無法預載：每個原因各一則，新的在前。網站本身用不了提前快取時不顯示；
            // https（無法預載，也包含以 http:// 呼叫 wp-cron.php 的主機排程）只和預載有關，關閉預載時不顯示。
            $commandLineNotes = YangSheep\Cache\YSCacheEarly::possible( $settings ) ? YangSheep\Cache\YSCacheStorage::commandLineNotes() : [];
            if ( empty( $settings['preload'] ) ) {
                unset( $commandLineNotes['https'] );
            }
            ?>
            <?php foreach ( $commandLineNotes as $commandLineReason => $commandLineNote ) : ?>
                <div class="notice notice-warning inline" data-command-line-mismatch="<?php echo esc_attr( $commandLineReason ); ?>">
                    <p><?php
                    switch ( $commandLineReason ) {
                        case 'user':
                            $commandLineText = __( 'WP-CLI or a server cron job runs as another user than the web server, so it cannot use the cache folder. Its purges pause the early cache for a few minutes, and it cannot preload. Run it as the web server’s user.', 'ys-cache' );
                            break;
                        case 'root':
                            $commandLineText = __( 'WP-CLI or a server cron job sees another temporary directory than the web server, for example a private /tmp, so it cannot reach the cache folder. Its purges pause the early cache for a few minutes, and it cannot preload. Define YS_CACHE_STORAGE_ROOT in wp-config.php with a folder outside the site that both can use.', 'ys-cache' );
                            break;
                        case 'location':
                            $commandLineText = __( 'WP-CLI or a server cron job cannot use the folder that holds the cache, for example because YS_CACHE_STORAGE_ROOT does not exist or is not writable for it. Its purges pause the early cache for a few minutes, and it cannot preload. Make that folder available to it, or run it as the web server’s user.', 'ys-cache' );
                            break;
                        default:
                            $commandLineText = __( 'WP-CLI, or a server cron job that requests wp-cron.php over http://, cannot preload: the site address in WordPress is http, and only requests that arrive over HTTPS can preload. Have the server cron job request wp-cron.php over https:// instead, for example with curl.', 'ys-cache' );
                    }
                    // 句子之間的分隔可翻譯（中文的句號後面不加空白）。
                    echo esc_html( YangSheep\Cache\Admin\YSCacheAdmin::sentences( [
                        $commandLineText,
                        sprintf(
                            /* translators: %s: date and time. */
                            __( 'Last seen: %s.', 'ys-cache' ),
                            wp_date( 'Y-m-d H:i', $commandLineNote['time'] )
                        ),
                        __( 'This notice disappears three days after it was last seen.', 'ys-cache' ),
                    ] ) );
                    ?></p>
                </div>
            <?php endforeach; ?>
            <?php
            $preloadSpeed = method_exists( YangSheep\Cache\YSCachePreload::class, 'speed' ) ? YangSheep\Cache\YSCachePreload::speed( $settings ) : [ 45, 0.5 ];
            $preloadTargets = method_exists( YangSheep\Cache\YSCachePreload::class, 'targets' ) ? YangSheep\Cache\YSCachePreload::targets() : [];
            $preloadSkip = method_exists( YangSheep\Cache\YSCachePreload::class, 'skipped' ) ? YangSheep\Cache\YSCachePreload::skipped( $settings ) : [];
            ?>
            <div class="ys-cache-preload-options">
                <div class="ys-cache-preload-speed" role="group" aria-labelledby="ys-cache-preload-speed-label" aria-describedby="ys-cache-preload-speed-help">
                    <span id="ys-cache-preload-speed-label" class="ys-cache-preload-heading"><?php esc_html_e( 'Preload speed', 'ys-cache' ); ?></span>
                    <label for="ys-cache-preload-pages"><?php esc_html_e( 'Pages per minute', 'ys-cache' ); ?></label>
                    <input id="ys-cache-preload-pages" name="preload_pages" type="number" min="1" max="<?php echo (int) YangSheep\Cache\YSCachePreload::MAX_RUN_PAGES; ?>" step="1"
                        value="<?php echo esc_attr( (string) $preloadSpeed[0] ); ?>">
                    <label for="ys-cache-preload-delay"><?php esc_html_e( 'Seconds between requests', 'ys-cache' ); ?></label>
                    <input id="ys-cache-preload-delay" name="preload_delay" type="number" min="0" max="<?php echo esc_attr( (string) YangSheep\Cache\YSCachePreload::MAX_DELAY ); ?>" step="0.1"
                        value="<?php echo esc_attr( (string) $preloadSpeed[1] ); ?>">
                </div>
                <p class="description" id="ys-cache-preload-speed-help"><?php esc_html_e( 'The defaults match WP Rocket: at most 45 pages a minute, with 0.5 seconds between requests. Each page is rendered for desktop and for phones, one request at a time, and a run lasts at most 40 seconds, so the pause and the server’s rendering time set the real pace: with 0.5 seconds, a run renders about 40 pages at most. To preload faster, lower the pause. On a small or busy server, lower the pages or raise the pause. Preload also stops for the minute on its own when the server answers slowly or reports that it is busy.', 'ys-cache' ); ?></p>
                <?php if ( $preloadTargets ) : ?>
                    <fieldset class="ys-cache-preload-targets" aria-describedby="ys-cache-preload-targets-help">
                        <legend class="ys-cache-preload-heading"><?php esc_html_e( 'Preload these pages', 'ys-cache' ); ?></legend>
                        <?php foreach ( $preloadTargets as $preloadKey => $preloadLabel ) : ?>
                            <label><input type="checkbox" data-preload-type="<?php echo esc_attr( $preloadKey ); ?>" <?php checked( ! in_array( $preloadKey, $preloadSkip, true ) ); ?>> <?php echo esc_html( $preloadLabel ); ?></label>
                        <?php endforeach; ?>
                    </fieldset>
                    <p class="description" id="ys-cache-preload-targets-help"><?php esc_html_e( 'Unchecked pages are not preloaded, including after a purge. They are still cached when a visitor opens them. A change applies from the next full preload, which saving the settings starts.', 'ys-cache' ); ?></p>
                    <?php
                    // 上次整批預載讀取 sitemap 的結果（YSCacheSitemaps）：取消「sitemap 裡的其他頁面」或還沒讀過時不顯示。
                    $sitemapStatus = isset( $preloadTargets['sitemap'] ) && ! in_array( 'sitemap', $preloadSkip, true ) && class_exists( YangSheep\Cache\YSCacheSitemaps::class )
                        ? YangSheep\Cache\YSCacheSitemaps::status() : null;
                    ?>
                    <?php if ( $sitemapStatus !== null && $sitemapStatus['at'] > 0 ) : ?>
                        <p class="description" data-preload-sitemaps><?php
                            $sitemapSentences = [];
                            if ( $sitemapStatus['sitemaps'] !== [] ) {
                                // 以目前的排除路徑與「不預載這些頁面」計數（排除的頁面不占名額）。這些頁面排在清單最後：上次整批預載時
                                // 其他分組與翻譯網址已占滿 2,000 個的話，另外說明實際排入幾個（YSCachePreload::sitemapShare()）。
                                $sitemapPages = YangSheep\Cache\YSCacheSitemaps::listedCount( $sitemapStatus['pages'], $settings );
                                $sitemapShare = is_array( $preloadStatus['sitemap'] ?? null ) ? min( $sitemapPages, (int) $preloadStatus['sitemap']['included'] ) : null;
                                if ( $sitemapShare === null || $sitemapShare >= $sitemapPages ) {
                                    $sitemapSentences[] = sprintf(
                                        /* translators: 1: date and time, 2: number of pages. */
                                        _n( 'Sitemaps read %1$s: %2$s page is not in the groups above and is preloaded last.', 'Sitemaps read %1$s: %2$s pages are not in the groups above and are preloaded last.', $sitemapPages, 'ys-cache' ),
                                        wp_date( 'Y-m-d H:i', $sitemapStatus['at'] ),
                                        number_format_i18n( $sitemapPages )
                                    );
                                } else {
                                    $sitemapSentences[] = sprintf(
                                        /* translators: 1: date and time, 2: number of pages. */
                                        _n( 'Sitemaps read %1$s: %2$s page is not in the groups above.', 'Sitemaps read %1$s: %2$s pages are not in the groups above.', $sitemapPages, 'ys-cache' ),
                                        wp_date( 'Y-m-d H:i', $sitemapStatus['at'] ),
                                        number_format_i18n( $sitemapPages )
                                    );
                                    $sitemapSentences[] = $sitemapShare > 0 ? sprintf(
                                        /* translators: %s: number of pages. */
                                        _n( 'Preload lists at most 2,000 addresses, translations included, and these pages come last: only %s of them was preloaded in the last full preload.', 'Preload lists at most 2,000 addresses, translations included, and these pages come last: only %s of them were preloaded in the last full preload.', $sitemapShare, 'ys-cache' ),
                                        number_format_i18n( $sitemapShare )
                                    ) : _n( 'Preload lists at most 2,000 addresses, translations included, and the groups above filled them in the last full preload, so this page was not preloaded.', 'Preload lists at most 2,000 addresses, translations included, and the groups above filled them in the last full preload, so these pages were not preloaded.', $sitemapPages, 'ys-cache' );
                                }
                            } elseif ( $sitemapStatus['error'] === '' ) {
                                $sitemapSentences[] = sprintf(
                                    /* translators: %s: date and time. */
                                    __( 'Sitemaps checked %s: none found. The groups above are listed from the site content and do not need one.', 'ys-cache' ),
                                    wp_date( 'Y-m-d H:i', $sitemapStatus['at'] )
                                );
                            }
                            if ( $sitemapStatus['error'] !== '' ) {
                                /* translators: %s: error message, such as an address and an HTTP status. */
                                $sitemapSentences[] = sprintf( __( 'Sitemap error: %s', 'ys-cache' ), $sitemapStatus['error'] );
                            }
                            echo esc_html( YangSheep\Cache\Admin\YSCacheAdmin::sentences( $sitemapSentences ) );
                        ?></p>
                    <?php endif; ?>
                <?php endif; ?>
                <label class="ys-cache-preload-exclude" for="ys-cache-preload-exclude">
                    <span class="ys-cache-preload-heading"><?php esc_html_e( 'Do not preload these pages', 'ys-cache' ); ?></span>
                    <textarea id="ys-cache-preload-exclude" name="preload_exclude" rows="3" data-max-bytes="12000" placeholder="/author/*" aria-describedby="ys-cache-preload-exclude-help"><?php echo esc_textarea( (string) ( $settings['preload_exclude'] ?? '' ) ); ?></textarea>
                </label>
                <p class="description" id="ys-cache-preload-exclude-help"><?php esc_html_e( 'One path per line, such as /author/*. * matches any characters, and /path/* also covers /path itself. Rules copied from WP Rocket are converted when saved: when permalinks end with a slash, /path/(.*) becomes /path/*/, which, as in WP Rocket, leaves /path itself preloaded. Query strings and other regular expressions are not supported. These pages are still cached when a visitor opens them; preload only stops rendering them in advance. Pages excluded from the cache are never preloaded.', 'ys-cache' ); ?></p>
            </div>
            <label class="ys-cache-switch">
                <input name="prefetch" type="checkbox" role="switch" aria-describedby="ys-cache-prefetch-help" <?php checked( ! empty( $settings['prefetch'] ) ); ?>>
                <span class="ys-cache-switch-track" aria-hidden="true"></span>
                <?php esc_html_e( 'Prefetch links on hover', 'ys-cache' ); ?>
            </label>
            <p class="description" id="ys-cache-prefetch-help"><?php esc_html_e( 'While the early cache runs, the browser fetches a page when the pointer rests on its link or the link is pressed, so cached pages open almost instantly on click. Chrome and Edge use WordPress speculative loading; a mode or eagerness that another plugin or custom code sets for it is kept. Other browsers that support <link rel="prefetch">, such as Firefox, and WordPress before 6.8 use a small script instead. Cart, checkout and account pages, the login page, the first 30 path rules under Exclusions, feeds, affiliate redirects such as /go/ and /refer/, and links with a query string are never prefetched. Logged-in users are not affected.', 'ys-cache' ); ?></p>
            <?php if ( $preloadStatus !== null || $earlyStats !== null ) : ?>
                <div id="ys-cache-preload-status" data-preload-status>
                    <?php if ( $preloadStatus !== null ) : ?>
                        <?php
                        $preloadPending = number_format_i18n( max( 0, (int) ( $preloadStatus['pending'] ?? 0 ) ) );
                        $preloadLastRun = (int) ( $preloadStatus['last_run'] ?? 0 );
                        $preloadRendered = max( 0, (int) ( $preloadStatus['last_rendered'] ?? 0 ) );
                        // 上次預載錯誤：路徑解碼、裝置與原因翻譯後的說明（舊版只記下英文說明時照原樣顯示）。
                        $preloadError = YangSheep\Cache\Admin\YSCacheAdmin::preloadError( $preloadStatus );
                        ?>
                        <p class="description"><?php
                            if ( $preloadLastRun > 0 ) {
                                echo esc_html( sprintf(
                                    /* translators: 1: number of pages waiting to preload, 2: date and time, 3: number of pages rendered. */
                                    _n( 'Preload queue: %1$s pending. Last run: %2$s, %3$s page rendered.', 'Preload queue: %1$s pending. Last run: %2$s, %3$s pages rendered.', $preloadRendered, 'ys-cache' ),
                                    $preloadPending,
                                    wp_date( 'Y-m-d H:i:s', $preloadLastRun ),
                                    number_format_i18n( $preloadRendered )
                                ) );
                            } else {
                                /* translators: %s: number of pages waiting to preload. */
                                echo esc_html( sprintf( __( 'Preload queue: %s pending. Preload has not run yet.', 'ys-cache' ), $preloadPending ) );
                            }
                        ?></p>
                        <?php // PixelYourSite 讓預載暫停時，完整預載的旗標會留著但不會執行，只顯示暫停的說明。 ?>
                        <?php if ( ! empty( $preloadStatus['full'] ) && ! YangSheep\Cache\Admin\YSCacheAdmin::preloadPaused( $preloadStatus ) ) : ?>
                            <p class="description"><?php esc_html_e( 'A full preload of all public pages starts on the next run.', 'ys-cache' ); ?></p>
                        <?php endif; ?>
                        <?php if ( $preloadError !== '' ) : ?>
                            <p class="description" data-preload-error><?php echo esc_html( $preloadError ); ?></p>
                        <?php endif; ?>
                        <?php
                        $preloadCoverage = is_array( $preloadStatus['coverage'] ?? null ) ? $preloadStatus['coverage'] : null;
                        $preloadSkipped = max( 0, (int) ( $preloadStatus['skipped'] ?? 0 ) );
                        $preloadNotes = is_array( $preloadStatus['notes'] ?? null ) ? $preloadStatus['notes'] : [];
                        ?>
                        <?php if ( $preloadCoverage !== null && (int) $preloadCoverage['paths'] > 0 ) : ?>
                            <p class="description" data-preload-coverage><?php
                                echo esc_html( sprintf(
                                    /* translators: 1: date and time, 2: number of preload addresses, 3: addresses cached for desktop, 4: addresses cached for phones. */
                                    _n( 'Coverage after the full preload (%1$s): desktop %3$s and phone %4$s of %2$s preload address.', 'Coverage after the full preload (%1$s): desktop %3$s and phone %4$s of %2$s preload addresses.', (int) $preloadCoverage['paths'], 'ys-cache' ),
                                    wp_date( 'Y-m-d H:i', (int) $preloadCoverage['at'] ),
                                    number_format_i18n( (int) $preloadCoverage['paths'] ),
                                    number_format_i18n( (int) $preloadCoverage['desktop'] ),
                                    number_format_i18n( (int) $preloadCoverage['phone'] )
                                ) );
                            ?></p>
                        <?php endif; ?>
                        <?php
                        $preloadQuery = is_array( $preloadStatus['query'] ?? null ) ? $preloadStatus['query'] : null;
                        $preloadQueryCount = $preloadQuery !== null ? max( 0, (int) $preloadQuery['count'] ) : 0;
                        $preloadQueryExample = $preloadQueryCount > 0 && is_string( $preloadQuery['examples'][0] ?? null ) ? $preloadQuery['examples'][0] : '';
                        ?>
                        <?php if ( $preloadQueryCount > 0 && $preloadQueryExample !== '' ) : ?>
                            <p class="description" data-preload-query><?php
                                echo esc_html( sprintf(
                                    /* translators: 1: number of addresses, 2: an example address with a query string. */
                                    _n( '%1$s public address has a query string that is not cached separately, for example %2$s, so WordPress renders it on every visit and preload skips it.', '%1$s public addresses have a query string that is not cached separately, for example %2$s, so WordPress renders them on every visit and preload skips them.', $preloadQueryCount, 'ys-cache' ),
                                    number_format_i18n( $preloadQueryCount ),
                                    // 例子截在 300 位元組，可能切在百分比編碼的中文字中間：解碼後去掉殘缺的位元組，不讓整段說明變成空白。
                                    YangSheep\Cache\Admin\YSCacheAdmin::displayPath( $preloadQueryExample )
                                ) );
                            ?></p>
                        <?php endif; ?>
                        <?php if ( $preloadSkipped > 0 ) : ?>
                            <p class="description" data-preload-skipped><?php
                                echo esc_html( sprintf(
                                    /* translators: %s: number of pages. */
                                    _n( '%s page redirects, no longer exists or cannot be cached. Preload checks it again after 6 hours or when it is purged.', '%s pages redirect, no longer exist or cannot be cached. Preload checks them again after 6 hours or when they are purged.', $preloadSkipped, 'ys-cache' ),
                                    number_format_i18n( $preloadSkipped )
                                ) );
                            ?></p>
                            <?php if ( $preloadNotes ) : ?>
                                <ul class="ys-cache-preload-notes">
                                    <?php foreach ( $preloadNotes as $notePath => $note ) : ?>
                                        <li><code><?php echo esc_html( YangSheep\Cache\Admin\YSCacheAdmin::displayPath( (string) $notePath ) ); ?></code> <?php echo esc_html( is_array( $note ) ? YangSheep\Cache\Admin\YSCacheAdmin::preloadNote( $note ) : '' ); ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php // 預載與其他背景工作（清除其他頁面、Enhance 重試、防護彙總…）任何一項等 WP-Cron 太久都在這裡提醒。 ?>
                        <?php if ( is_array( $jobLateness ?? null ) && ! empty( $jobLateness['late'] ) ) : ?>
                            <div class="notice notice-warning inline" data-preload-overdue data-jobs-overdue>
                                <p><?php
                                    $lateJobs = [];
                                    foreach ( $jobLateness['hooks'] as $lateHook => $lateSeconds ) {
                                        $lateJobs[] = YangSheep\Cache\YSCacheCatchUp::label( (string) $lateHook ) . ' (' . human_time_diff( time() - (int) $lateSeconds, time() ) . ')';
                                    }
                                    echo esc_html( YangSheep\Cache\Admin\YSCacheAdmin::sentences( [
                                        sprintf(
                                            /* translators: %s: list of background jobs, each with how long it has been waiting, such as "Preload (2 hours)". */
                                            __( 'Background jobs have been waiting for WP-Cron: %s.', 'ys-cache' ),
                                            implode( ', ', $lateJobs )
                                        ),
                                        ! empty( $jobLateness['cron_disabled'] )
                                            ? __( 'WP-Cron is disabled on this site (DISABLE_WP_CRON), so a server cron job must request wp-cron.php every minute, for example:', 'ys-cache' )
                                            : __( 'WP-Cron only runs when a visit reaches WordPress, and cached pages never do. Add a server cron job that requests wp-cron.php every minute, for example:', 'ys-cache' ),
                                    ] ) );
                                ?></p>
                                <p><code><?php echo esc_html( '* * * * * curl -fsS -o /dev/null ' . site_url( 'wp-cron.php' ) ); ?></code></p>
                                <p class="description"><?php
                                    echo esc_html( ! empty( $jobLateness['last'] )
                                        /* translators: %s: date and time. */
                                        ? sprintf( __( 'While someone is logged in to the admin area, YS CACHE also runs late jobs itself. Last catch-up: %s.', 'ys-cache' ), wp_date( 'Y-m-d H:i:s', (int) $jobLateness['last'] ) )
                                        : __( 'While someone is logged in to the admin area, YS CACHE also runs late jobs itself. It has not been needed yet.', 'ys-cache' ) );
                                ?></p>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ( $earlyStats !== null ) : ?>
                        <?php $earlyEntries = max( 0, (int) ( $earlyStats['entries'] ?? 0 ) ); ?>
                        <p class="description"><?php
                            echo esc_html( sprintf(
                                /* translators: 1: number of cached page entries, 2: storage size such as 2 MB. */
                                _n( 'Early cache storage: %1$s entry, %2$s.', 'Early cache storage: %1$s entries, %2$s.', $earlyEntries, 'ys-cache' ),
                                number_format_i18n( $earlyEntries ),
                                size_format( max( 0, (int) ( $earlyStats['bytes'] ?? 0 ) ), 1 )
                            ) );
                        ?></p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <div class="ys-cache-grid ys-cache-asset-exclusions">
                <label for="ys-cache-ignore-params"><?php esc_html_e( 'Additional ignored query parameters', 'ys-cache' ); ?>
                    <textarea id="ys-cache-ignore-params" name="ignore_params" rows="3" data-max-bytes="12000" placeholder="example_campaign" aria-describedby="ys-cache-ignore-params-help"><?php echo esc_textarea( $ignoreParams ); ?></textarea>
                </label>
            </div>
            <p class="description" id="ys-cache-ignore-params-help"><?php
                printf(
                    /* translators: %s: examples of built-in ignored tracking parameters. */
                    esc_html__( 'Enter one parameter name per line. Like the built-in tracking parameters, such as %s, they are ignored when looking up a cached page and removed before WordPress renders a page that can be cached, so a cached page never shows one visitor’s value. The address bar keeps them for tracking scripts. Add only parameters that PHP never needs; referral, coupon, and currency links must reach WordPress.', 'ys-cache' ),
                    implode( esc_html( wp_get_list_item_separator() ), array_map(
                        static fn ( string $name ): string => '<code>' . $name . '</code>',
                        [ 'utm_source', 'fbclid', 'gclid', 'gbraid', 'msclkid', 'ttclid', 'srsltid' ]
                    ) )
                );
            ?></p>
            <div class="ys-cache-grid ys-cache-asset-exclusions">
                <label for="ys-cache-cache-query-params"><?php esc_html_e( 'Query parameters cached separately', 'ys-cache' ); ?>
                    <textarea id="ys-cache-cache-query-params" name="cache_query_params" rows="3" data-max-bytes="12000" placeholder="color" aria-describedby="ys-cache-cache-query-params-help"><?php echo esc_textarea( $cacheQueryParams ); ?></textarea>
                </label>
            </div>
            <p class="description" id="ys-cache-cache-query-params-help"><?php
                printf(
                    /* translators: %s: YS CART query parameter names. */
                    esc_html__( 'Enter one parameter name per line (lowercase letters, digits, hyphens and underscores). Each value is cached as its own page, like the cache query strings of WP Rocket. While YS CART is active, its product, category and pagination parameters (%s) are always cached when the value points to existing content. Other query strings still reach WordPress.', 'ys-cache' ),
                    implode( esc_html( wp_get_list_item_separator() ), array_map(
                        static fn ( string $name ): string => '<code>' . $name . '</code>',
                        \YangSheep\Cache\YSCacheEarlyRequest::YS_CART_QUERY_KEYS
                    ) )
                );
            ?></p>
            <h3><?php esc_html_e( 'Automatic purge', 'ys-cache' ); ?></h3>
            <label class="ys-cache-switch">
                <input name="auto_purge" type="checkbox" role="switch" <?php checked( ! empty( $settings['auto_purge'] ) ); ?>>
                <span class="ys-cache-switch-track" aria-hidden="true"></span>
                <?php esc_html_e( 'Purge caches when published content changes', 'ys-cache' ); ?>
            </label>
            <p class="description"><?php esc_html_e( 'Server and CDN clearing runs in the background. CDN layers set to Manual only follow manual purge actions.', 'ys-cache' ); ?></p>
            <div class="ys-cache-grid ys-cache-asset-exclusions">
                <label for="ys-cache-always-purge"><?php esc_html_e( 'Always purge these pages', 'ys-cache' ); ?>
                    <textarea id="ys-cache-always-purge" name="always_purge" rows="4" data-max-bytes="12000" placeholder="/news/" aria-describedby="ys-cache-always-purge-help"><?php echo esc_textarea( (string) ( $settings['always_purge'] ?? '' ) ); ?></textarea>
                </label>
            </div>
            <p class="description" id="ys-cache-always-purge-help"><?php esc_html_e( 'Enter one path on this site per line (or a full URL on this site, which is saved as a path). Wildcards are not supported, and at most 50 lines are allowed. These pages are purged whenever published content changes (inventory-only updates do not purge them).', 'ys-cache' ); ?></p>
            <?php if ( ! empty( $lastAutoPurge['time'] ) ) : ?>
                <?php
                $purgeState = [
                    'ok'      => __( 'Succeeded', 'ys-cache' ),
                    'queued'  => __( 'Queued', 'ys-cache' ),
                    'retry'   => __( 'Waiting to retry', 'ys-cache' ),
                    'error'   => __( 'Failed', 'ys-cache' ),
                    'skipped' => __( 'Skipped', 'ys-cache' ),
                ][ $lastAutoPurge['status'] ?? '' ] ?? '';
                ?>
                <p class="description"><?php
                    echo esc_html( sprintf(
                        /* translators: 1: purge status, 2: date and time. */
                        __( 'Last automatic purge: %1$s (%2$s)', 'ys-cache' ),
                        $purgeState,
                        wp_date( 'Y-m-d H:i:s', (int) $lastAutoPurge['time'] )
                    ) );
                ?></p>
                <?php if ( ! empty( $lastAutoPurge['next_attempt'] ) ) : ?>
                    <p class="description"><?php
                        /* translators: %s: scheduled date and time. */
                        echo esc_html( sprintf( __( 'Next background attempt: %s', 'ys-cache' ), wp_date( 'Y-m-d H:i:s', (int) $lastAutoPurge['next_attempt'] ) ) );
                    ?></p>
                <?php endif; ?>
                <?php if ( ! empty( $lastAutoPurge['layers'] ) ) : ?>
                    <ul class="ys-cache-results">
                        <?php foreach ( $lastAutoPurge['layers'] as $result ) : ?>
                            <li data-status="<?php echo esc_attr( $result['status'] ); ?>"><?php echo esc_html( str_replace( [ 'Enhance Nginx', 'Enhance' ], 'YS CLOUD', $result['layer'] . ' — ' . $result['message'] ) ); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <section class="ys-cache-card" role="tabpanel" data-tab-panel="exclusions" id="ys-cache-panel-exclusions" aria-labelledby="ys-cache-tab-exclusions" hidden>
            <h2><?php esc_html_e( 'Exclusions', 'ys-cache' ); ?></h2>
            <?php if ( $forms ) : ?>
                <p class="description"><?php
                    echo esc_html( sprintf(
                        /* translators: %s: list of active form plugins. */
                        __( 'Detected form plugins (%s). Form pages are excluded by default.', 'ys-cache' ),
                        implode( wp_get_list_item_separator(), $forms )
                    ) );
                ?></p>
            <?php endif; ?>
            <h3><?php esc_html_e( 'Manual exclusions', 'ys-cache' ); ?></h3>
            <p class="description"><?php esc_html_e( 'Enter one rule per line. Path rules support * wildcards. Cookie rules match name prefixes, and User-Agent rules match substrings.', 'ys-cache' ); ?></p>
            <p class="description"><?php
                printf(
                    /* translators: %s: example URL path. */
                    esc_html__( 'For a path rule, copy only the path from the public URL, such as %s. Keep the language prefix and any public subdirectory. Leave out the domain, query string, and fragment.', 'ys-cache' ),
                    '<code>/en/contact/</code>'
                );
            ?></p>
            <div class="ys-cache-grid">
                <?php foreach ( [ 'exclude_paths' => [ __( 'Paths', 'ys-cache' ), '/members/*' ], 'exclude_cookies' => [ 'Cookie', 'private_session_' ], 'exclude_agents' => [ 'User-Agent', 'ExampleBot' ] ] as $key => [ $label, $example ] ) : ?>
                    <label><?php echo esc_html( $label ); ?>
                        <textarea name="<?php echo esc_attr( $key ); ?>" rows="5" data-max-bytes="12000" placeholder="<?php echo esc_attr( $example ); ?>"><?php echo esc_textarea( $settings[ $key ] ); ?></textarea>
                    </label>
                <?php endforeach; ?>
            </div>
            <h3><?php esc_html_e( 'Path lifetime and form caching', 'ys-cache' ); ?></h3>
            <div class="ys-cache-grid">
                <label><?php esc_html_e( 'Shorter HTML lifetime by path', 'ys-cache' ); ?>
                    <textarea name="ttl_paths" rows="4" data-max-bytes="12000" placeholder="/news/* 300" aria-describedby="ys-cache-ttl-paths-help"><?php echo esc_textarea( $settings['ttl_paths'] ); ?></textarea>
                    <span class="description" id="ys-cache-ttl-paths-help"><?php esc_html_e( 'Enter a path and seconds per line. The shortest matching lifetime applies to eligible HTML.', 'ys-cache' ); ?></span>
                </label>
                <label><?php esc_html_e( 'Public form paths (Beta)', 'ys-cache' ); ?>
                    <textarea name="public_cf7_paths" rows="4" data-max-bytes="12000" placeholder="/en/contact/" aria-describedby="ys-cache-cf7-help"><?php echo esc_textarea( $settings['public_cf7_paths'] ); ?></textarea>
                    <span class="description" id="ys-cache-cf7-help"><?php esc_html_e( 'Enter one public path per line, including each translation. Eligible pages use local HTML for up to five minutes.', 'ys-cache' ); ?></span>
                </label>
            </div>
            <label class="ys-cache-switch">
                <input type="checkbox" name="public_form_fragments" <?php checked( ! empty( $settings['public_form_fragments'] ) ); ?>>
                <span><?php esc_html_e( 'Also render supported WPForms Lite, Fluent Forms and JetFormBuilder forms per visitor on these paths', 'ys-cache' ); ?></span>
            </label>
            <p class="description"><?php esc_html_e( 'For a supported simple form, WPForms Lite, Fluent Forms, and JetFormBuilder render fresh fields for every visitor. Contact Form 7 can reuse eligible public markup. Keep private, prefilled, payment, and CAPTCHA forms excluded.', 'ys-cache' ); ?></p>
        </section>
        <section class="ys-cache-card" role="tabpanel" data-tab-panel="opcache" id="ys-cache-panel-opcache" aria-labelledby="ys-cache-tab-opcache" hidden>
            <h2>OPcache</h2>
            <p class="description"><?php esc_html_e( 'OPcache stores compiled PHP on the origin server. Enable this option to reset it before a full-site purge.', 'ys-cache' ); ?></p>
            <label class="ys-cache-switch">
                <input type="checkbox" name="opcache_enabled" role="switch" aria-describedby="ys-cache-opcache-unavailable" <?php checked( ! empty( $opcache['enabled'] ) ); ?> <?php disabled( ! $opcacheReady && empty( $opcache['enabled'] ) ); ?>>
                <span class="ys-cache-switch-track" aria-hidden="true"></span>
                <?php esc_html_e( 'Reset OPcache when purging all layers', 'ys-cache' ); ?>
            </label>
            <p id="ys-cache-opcache-unavailable" class="description" <?php echo $opcacheReady ? 'hidden' : ''; ?>><?php echo esc_html( $opcacheUnavailable ); ?></p>
        </section>
        <section class="ys-cache-card" role="tabpanel" data-tab-panel="css" id="ys-cache-panel-css" aria-labelledby="ys-cache-tab-css" hidden>
            <h2><?php esc_html_e( 'CSS optimization', 'ys-cache' ); ?></h2>
            <label class="ys-cache-switch">
                <input name="css_minify" type="checkbox" role="switch" <?php checked( ! empty( $assetSettings['css_minify'] ) ); ?>>
                <span class="ys-cache-switch-track" aria-hidden="true"></span>
                <?php esc_html_e( 'Minify CSS', 'ys-cache' ); ?>
            </label>
            <p class="description"><?php esc_html_e( 'Reduce the size of eligible local stylesheets.', 'ys-cache' ); ?></p>
            <div class="ys-cache-grid ys-cache-asset-exclusions">
                <label><?php esc_html_e( 'CSS exclusions', 'ys-cache' ); ?>
                    <textarea name="css_excludes" rows="5" data-max-bytes="12000" aria-describedby="ys-cache-css-exclusions-help"><?php echo esc_textarea( $assetSettings['css_excludes'] ?? '' ); ?></textarea>
                </label>
            </div>
            <p class="description" id="ys-cache-css-exclusions-help"><?php esc_html_e( 'Enter one asset handle or path per line. Use * as a wildcard in paths.', 'ys-cache' ); ?></p>
        </section>
        <section class="ys-cache-card" role="tabpanel" data-tab-panel="javascript" id="ys-cache-panel-javascript" aria-labelledby="ys-cache-tab-javascript" hidden>
            <h2><?php esc_html_e( 'JavaScript optimization', 'ys-cache' ); ?></h2>
            <div class="ys-cache-switches">
                <label class="ys-cache-switch">
                    <input name="js_minify" type="checkbox" role="switch" <?php checked( ! empty( $assetSettings['js_minify'] ) ); ?>>
                    <span class="ys-cache-switch-track" aria-hidden="true"></span>
                    <?php esc_html_e( 'Minify JavaScript', 'ys-cache' ); ?>
                </label>
                <label class="ys-cache-switch">
                    <input name="js_defer" type="checkbox" role="switch" <?php checked( ! empty( $assetSettings['js_defer'] ) ); ?>>
                    <span class="ys-cache-switch-track" aria-hidden="true"></span>
                    <?php esc_html_e( 'Defer JavaScript', 'ys-cache' ); ?>
                </label>
            </div>
            <p class="description"><?php esc_html_e( 'Minify reduces eligible local script size. Defer lets compatible scripts run after the browser parses the page.', 'ys-cache' ); ?></p>
            <div class="ys-cache-grid ys-cache-asset-exclusions">
                <label><?php esc_html_e( 'Script handles to defer', 'ys-cache' ); ?>
                    <textarea name="js_defer_include" rows="4" data-max-bytes="12000" aria-describedby="ys-cache-js-defer-help"><?php echo esc_textarea( $assetSettings['js_defer_include'] ?? '' ); ?></textarea>
                </label>
            </div>
            <p class="description" id="ys-cache-js-defer-help"><?php esc_html_e( 'Enter one exact, registered WordPress script handle per line. Defer applies only to listed handles. Exclusions take precedence.', 'ys-cache' ); ?></p>
            <p class="description"><?php esc_html_e( 'Test affected interactions after enabling defer. Keep scripts that rely on inline initialization or strict execution order in the exclusions.', 'ys-cache' ); ?></p>
            <div class="ys-cache-grid ys-cache-asset-exclusions">
                <label><?php esc_html_e( 'JavaScript exclusions', 'ys-cache' ); ?>
                    <textarea name="js_excludes" rows="5" data-max-bytes="12000" aria-describedby="ys-cache-js-exclusions-help"><?php echo esc_textarea( $assetSettings['js_excludes'] ?? '' ); ?></textarea>
                </label>
            </div>
            <p class="description" id="ys-cache-js-exclusions-help"><?php esc_html_e( 'These exclusions apply to both options. Enter one asset handle or path per line. Use * as a wildcard in paths.', 'ys-cache' ); ?></p>
        </section>
        <section class="ys-cache-card" role="tabpanel" data-tab-panel="detection" id="ys-cache-panel-detection" aria-labelledby="ys-cache-tab-detection" hidden>
            <h2><?php esc_html_e( 'Automatic detection', 'ys-cache' ); ?></h2>
            <label class="ys-cache-switch">
                <input name="auto_detect" type="checkbox" role="switch" <?php checked( ! empty( $settings['auto_detect'] ) ); ?>>
                <span class="ys-cache-switch-track" aria-hidden="true"></span>
                <?php esc_html_e( 'Detect compatible server integrations', 'ys-cache' ); ?>
            </label>
            <p class="description"><?php esc_html_e( 'Detect OPcache and server cache integrations already available for this site. Application exclusions remain active.', 'ys-cache' ); ?></p>
            <dl class="ys-cache-detection-types">
                <div><dt><?php esc_html_e( 'Local HTML and OPcache', 'ys-cache' ); ?></dt><dd><?php esc_html_e( 'These layers can be purged without API credentials.', 'ys-cache' ); ?></dd></div>
                <div><dt><?php esc_html_e( 'Server and CDN integrations', 'ys-cache' ); ?></dt><dd><?php esc_html_e( 'A supported server integration or connected provider is needed to purge those caches.', 'ys-cache' ); ?></dd></div>
            </dl>
            <?php if ( $integrations ) : ?>
                <h3><?php esc_html_e( 'Detected application integrations', 'ys-cache' ); ?></h3>
                <ul class="ys-cache-integrations">
                    <?php foreach ( $integrations as $integration ) : ?>
                        <li><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php echo esc_html( $integration ); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
        <section class="ys-cache-card" role="tabpanel" data-tab-panel="cdn" id="ys-cache-panel-cdn" aria-labelledby="ys-cache-tab-cdn" hidden>
            <h2><?php esc_html_e( 'CDN layers', 'ys-cache' ); ?></h2>
            <p class="description"><?php esc_html_e( 'Order layers from origin to edge. Each enabled CDN layer can follow the site’s automatic purge setting or be set to manual only.', 'ys-cache' ); ?></p>
            <p class="description"><?php esc_html_e( 'To deliver HTML through a CDN, route the site’s canonical hostname through the provider in DNS. For static files, enter a dedicated CDN hostname and enable URL rewriting. Signed, private, and logged-in asset URLs keep their original host.', 'ys-cache' ); ?></p>
            <p class="description"><?php esc_html_e( 'Before allowing CDN HTML caching, verify bypass rules for cookies, query strings, authorization, and requests other than GET and HEAD.', 'ys-cache' ); ?></p>
            <div class="ys-cache-grid ys-cache-asset-exclusions">
                <label for="ys-cache-cdn-aliases"><?php esc_html_e( 'Website alias hostnames', 'ys-cache' ); ?>
                    <textarea id="ys-cache-cdn-aliases" name="alias_hosts" rows="3" aria-describedby="ys-cache-cdn-aliases-help" placeholder="www.example.com"><?php echo esc_textarea( implode( "\n", $providers['alias_hosts'] ?? [] ) ); ?></textarea>
                </label>
            </div>
            <p class="description" id="ys-cache-cdn-aliases-help"><?php esc_html_e( 'Enter one hostname per line for alternate domains serving the same pages. Add a separate CDN layer when an alias uses a different CDN zone or resource.', 'ys-cache' ); ?></p>
            <div id="ys-cache-cdn-list"><?php foreach ( $cdnRows as $index => $row ) { $renderRow( $row, $index ); } ?></div>
            <template id="ys-cache-cdn-template"><?php $renderRow( [] ); ?></template>
            <p><button type="button" class="button" data-cdn-add><?php esc_html_e( 'Add CDN layer', 'ys-cache' ); ?></button></p>
        </section>
        <section class="ys-cache-card" role="tabpanel" data-tab-panel="ys-cloud" id="ys-cache-panel-ys-cloud" aria-labelledby="ys-cache-tab-ys-cloud" hidden>
            <h2><?php esc_html_e( 'YS CLOUD Integration', 'ys-cache' ); ?></h2>
            <p class="description"><?php esc_html_e( 'Connect the server cache for your YS CLOUD site using the credentials provided for this site.', 'ys-cache' ); ?></p>
            <div class="ys-cache-options">
                <label><input type="checkbox" name="enhance_enabled" <?php checked( ! empty( $enhance['enabled'] ) ); ?>> <?php esc_html_e( 'Enable YS CLOUD server cache purging', 'ys-cache' ); ?></label>
                <label><input type="checkbox" name="enhance_clear_token"> <?php esc_html_e( 'Remove saved API token', 'ys-cache' ); ?></label>
            </div>
            <div class="ys-cache-grid">
                <label><?php esc_html_e( 'YS CLOUD control panel URL', 'ys-cache' ); ?>
                    <input type="url" name="enhance_url" placeholder="https://panel.example.com" value="<?php echo esc_attr( $enhance['url'] ?? '' ); ?>">
                </label>
                <label><?php esc_html_e( 'Domain ID', 'ys-cache' ); ?>
                    <input type="text" name="enhance_domain_id" value="<?php echo esc_attr( $enhance['domain_id'] ?? '' ); ?>">
                </label>
                <label><?php esc_html_e( 'Organization ID (optional)', 'ys-cache' ); ?>
                    <input type="text" name="enhance_org_id" value="<?php echo esc_attr( $enhance['org_id'] ?? '' ); ?>">
                </label>
                <label><?php esc_html_e( 'YS CLOUD API token', 'ys-cache' ); ?>
                    <input type="password" name="enhance_token" autocomplete="new-password" placeholder="<?php echo esc_attr( $hasEnhanceConnection ? $credentialSaved : $credentialMissing ); ?>">
                </label>
            </div>
            <h3><?php esc_html_e( 'Server HTML cache', 'ys-cache' ); ?></h3>
            <p class="description"><?php esc_html_e( 'YS CLOUD can manage the HTML cache. In this mode, YS CACHE stops using local HTML files and follows the site’s automatic purge setting.', 'ys-cache' ); ?></p>
            <div class="ys-cache-actions">
                <button type="button" class="button" data-enhance="status" aria-describedby="ys-cache-cloud-connection-required" <?php disabled( ! $hasEnhanceConnection ); ?>><?php esc_html_e( 'Check server cache status', 'ys-cache' ); ?></button>
                <button type="button" class="button" data-enhance="preview" aria-describedby="ys-cache-cloud-connection-required" <?php disabled( ! $hasEnhanceConnection ); ?>><?php esc_html_e( 'Preview exclusions for saved settings', 'ys-cache' ); ?></button>
                <button type="button" class="button" data-enhance="sync" aria-describedby="ys-cache-cloud-connection-required" <?php disabled( ! $hasEnhanceConnection ); ?>><?php esc_html_e( 'Sync suggested exclusions', 'ys-cache' ); ?></button>
                <button type="button" class="button" data-purge="enhance" aria-describedby="ys-cache-cloud-connection-required ys-cache-cloud-purge-required" <?php disabled( ! $cloudPurgeReady ); ?>><?php esc_html_e( 'Purge YS CLOUD cache', 'ys-cache' ); ?></button>
            </div>
            <p id="ys-cache-cloud-connection-required" class="description" data-enhance-missing <?php echo $hasEnhanceConnection ? 'hidden' : ''; ?>><?php echo esc_html( $cloudConnectionNeeded ); ?></p>
            <p id="ys-cache-cloud-purge-required" class="description" data-enhance-enable-to-purge <?php echo $hasEnhanceConnection && ! $cloudPurgeReady ? '' : 'hidden'; ?>><?php echo esc_html( $cloudEnableToPurge ); ?></p>
            <p data-enhance-status class="description" aria-live="polite" data-enabled="<?php esc_attr_e( 'The server cache is enabled. Verify bypass rules before using it for HTML.', 'ys-cache' ); ?>" data-disabled="<?php esc_attr_e( 'The server cache is disabled.', 'ys-cache' ); ?>"></p>
            <div class="ys-cache-status" data-tab-purge-status role="status" aria-live="polite"></div>
            <ul class="ys-cache-results" data-tab-purge-results aria-live="polite"></ul>
            <ul data-enhance-paths data-missing="<?php esc_attr_e( 'Ready to sync', 'ys-cache' ); ?>" data-added="<?php esc_attr_e( 'Added', 'ys-cache' ); ?>" aria-live="polite"></ul>
            <div class="ys-cache-options">
                <label><input type="checkbox" name="enhance_delegate_html" <?php checked( $delegated ); ?>> <?php esc_html_e( 'Use YS CLOUD for HTML caching', 'ys-cache' ); ?></label>
                <label><input type="checkbox" name="enhance_rules_verified" <?php checked( ! empty( $enhance['rules_verified'] ) ); ?>> <?php esc_html_e( 'I verified that the server bypasses the cache for stateful requests.', 'ys-cache' ); ?></label>
            </div>
            <p class="description"><?php esc_html_e( 'Sync known storefront and translated paths. Verify the server rules for cookies outside the allowlist, authorization headers, query strings, methods other than GET and HEAD, forms, and request-dependent languages.', 'ys-cache' ); ?></p>
        </section>
        <section class="ys-cache-card" role="tabpanel" data-tab-panel="nginx" id="ys-cache-panel-nginx" aria-labelledby="ys-cache-tab-nginx" hidden>
            <h2><?php esc_html_e( 'Nginx Cache (Beta)', 'ys-cache' ); ?></h2>
            <p class="description"><?php esc_html_e( 'This integration requires a host-configured Nginx cache purge connection. An Nginx server header only identifies the web server.', 'ys-cache' ); ?></p>
            <p><a href="https://github.com/Ya19880104/ys-cache/blob/main/docs/nginx-cache.md"><?php esc_html_e( 'Nginx cache setup for hosting administrators', 'ys-cache' ); ?></a></p>
            <p class="description" id="ys-cache-nginx-status"><?php echo esc_html( $nginxMessage ); ?></p>
            <div class="ys-cache-switches">
                <label class="ys-cache-switch">
                    <input name="nginx_enabled" type="checkbox" role="switch" aria-describedby="ys-cache-nginx-status ys-cache-nginx-rules-help" <?php checked( ! empty( $nginxSettings['enabled'] ) ); ?> <?php disabled( ( ! $nginxSupportsAll || empty( $nginxSettings['rules_verified'] ) ) && empty( $nginxSettings['enabled'] ) ); ?>>
                    <span class="ys-cache-switch-track" aria-hidden="true"></span>
                    <?php esc_html_e( 'Use Nginx Cache for HTML and origin purges', 'ys-cache' ); ?>
                </label>
                <label>
                    <input name="nginx_rules_verified" type="checkbox" aria-describedby="ys-cache-nginx-rules-help" <?php checked( ! empty( $nginxSettings['rules_verified'] ) ); ?> <?php disabled( ! $nginxReady && empty( $nginxSettings['rules_verified'] ) ); ?>>
                    <?php esc_html_e( 'I verified that the server bypasses the cache for stateful requests.', 'ys-cache' ); ?>
                </label>
            </div>
            <p class="description" id="ys-cache-nginx-rules-help"><?php esc_html_e( 'The server can serve native cache hits before WordPress runs. Verify cache bypass for logins, carts and checkout, forms with visitor-specific data, authorization, and other stateful requests. Check that language URLs are isolated and request-dependent languages bypass the native cache.', 'ys-cache' ); ?></p>
            <p class="ys-cache-actions"><button type="button" class="button" data-purge="nginx" aria-describedby="ys-cache-nginx-status<?php echo $nginxSupportsAll ? ' ys-cache-nginx-purge-required' : ''; ?>" <?php disabled( ! $nginxPurgeReady ); ?>><?php esc_html_e( 'Purge Nginx cache', 'ys-cache' ); ?></button></p>
            <?php if ( $nginxSupportsAll ) : ?>
                <p id="ys-cache-nginx-purge-required" class="description" data-purge-reason="nginx" <?php echo $nginxPurgeReady ? 'hidden' : ''; ?>><?php echo esc_html( $nginxEnableToPurge ); ?></p>
            <?php endif; ?>
            <div class="ys-cache-status" data-tab-purge-status role="status" aria-live="polite"></div>
            <ul class="ys-cache-results" data-tab-purge-results aria-live="polite"></ul>
        </section>
        <section class="ys-cache-card" role="tabpanel" data-tab-panel="litespeed" id="ys-cache-panel-litespeed" aria-labelledby="ys-cache-tab-litespeed" hidden>
            <h2><?php esc_html_e( 'LiteSpeed Cache (Beta)', 'ys-cache' ); ?></h2>
            <p class="description"><?php esc_html_e( 'This integration requests cache purges through LiteSpeed Cache on supported servers. Live LiteSpeed server verification is pending.', 'ys-cache' ); ?></p>
            <p class="description"><?php esc_html_e( 'When this integration is enabled, CDN clearing continues after the server receives the origin purge request.', 'ys-cache' ); ?></p>
            <?php if ( ! empty( $liteSpeed['message'] ) ) : ?>
                <p id="ys-cache-litespeed-status" class="description"><?php echo esc_html( $liteSpeed['message'] ); ?></p>
            <?php endif; ?>
            <div class="ys-cache-switches">
                <label class="ys-cache-switch">
                    <input name="litespeed_enabled" type="checkbox" role="switch" aria-describedby="ys-cache-litespeed-status ys-cache-litespeed-rules-help" <?php checked( ! empty( $liteSpeedSettings['enabled'] ) ); ?> <?php disabled( ( ! $liteSpeedReady || empty( $liteSpeedSettings['rules_verified'] ) ) && empty( $liteSpeedSettings['enabled'] ) ); ?>>
                    <span class="ys-cache-switch-track" aria-hidden="true"></span>
                    <?php esc_html_e( 'Use LiteSpeed Cache for HTML and origin purges', 'ys-cache' ); ?>
                </label>
                <label>
                    <input name="litespeed_rules_verified" type="checkbox" aria-describedby="ys-cache-litespeed-rules-help ys-cache-litespeed-prerequisites" <?php checked( ! empty( $liteSpeedSettings['rules_verified'] ) ); ?> <?php disabled( ! $liteSpeedReady && empty( $liteSpeedSettings['rules_verified'] ) ); ?>>
                    <?php esc_html_e( 'I verified that the server bypasses the cache for stateful requests.', 'ys-cache' ); ?>
                </label>
            </div>
            <p class="description" id="ys-cache-litespeed-rules-help"><?php esc_html_e( 'The server can serve native cache hits before WordPress runs. Verify cache bypass for logins, carts and checkout, forms with visitor-specific data, authorization, and other stateful requests. Check that language URLs are isolated and request-dependent languages bypass the native cache.', 'ys-cache' ); ?></p>
            <p class="description" id="ys-cache-litespeed-prerequisites"><?php esc_html_e( 'Disable LiteSpeed Guest Mode and forced cache rules before enabling the integration.', 'ys-cache' ); ?></p>
            <p class="ys-cache-actions"><button type="button" class="button" data-purge="litespeed" aria-describedby="ys-cache-litespeed-status ys-cache-litespeed-purge-required" <?php disabled( ! $liteSpeedPurgeReady ); ?>><?php esc_html_e( 'Purge LiteSpeed Cache', 'ys-cache' ); ?></button></p>
            <?php if ( $liteSpeedReady ) : ?><p id="ys-cache-litespeed-purge-required" class="description" data-purge-reason="litespeed" <?php echo $liteSpeedPurgeReady ? 'hidden' : ''; ?>><?php echo esc_html( $liteSpeedEnableToPurge ); ?></p><?php endif; ?>
            <div class="ys-cache-status" data-tab-purge-status role="status" aria-live="polite"></div>
            <ul class="ys-cache-results" data-tab-purge-results aria-live="polite"></ul>
        </section>
        <section class="ys-cache-card" role="tabpanel" data-tab-panel="connections" id="ys-cache-panel-connections" aria-labelledby="ys-cache-tab-connections" hidden>
            <h2><?php esc_html_e( 'Connection setup', 'ys-cache' ); ?></h2>
            <p><?php esc_html_e( 'Connect an existing CDN resource using its delivery hostname or its ID from the provider dashboard. Use an API credential that can read the resource and purge its cache. Resource lookup checks your connection to a resource and its hostname.', 'ys-cache' ); ?></p>
            <h3>Cloudflare</h3>
            <p><?php esc_html_e( 'Choose API Token and use a user API token scoped to the existing zone. Include Zone Read for hostname lookup and Cache Purge for clearing. An API Token does not use the account email. Enter the zone hostname to look up its ID, or enter the Zone ID to verify it.', 'ys-cache' ); ?></p>
            <p><?php esc_html_e( 'Global API Key is the older Cloudflare credential, also used by settings imported from WP Rocket. It needs the email address of the Cloudflare account that owns the key.', 'ys-cache' ); ?></p>
            <h3>Bunny CDN</h3>
            <p><?php esc_html_e( 'In the bunny.net dashboard, open Account → API Key. Copy the account-level key into the Bunny CDN layer. Enter the Pull Zone hostname to find its ID, or enter the Pull Zone ID directly.', 'ys-cache' ); ?></p>
            <p><a href="https://bunny.net/docs/account/api-keys"><?php esc_html_e( 'Bunny CDN API key instructions', 'ys-cache' ); ?></a></p>
            <h3>Gcore</h3>
            <p><?php esc_html_e( 'In the Gcore Customer Portal, open Profile → API tokens → Create token. Select a role that can read CDN resources and purge their cache. Copy the token from the creation dialog and paste it into the Gcore layer.', 'ys-cache' ); ?></p>
            <p><a href="https://docs.gcore.com/developer-tools/rest-api/authentication"><?php esc_html_e( 'Gcore API token instructions', 'ys-cache' ); ?></a></p>
            <h3>CNAME</h3>
            <p><?php esc_html_e( 'CNAME mode rewrites eligible URLs to an existing CDN hostname that already works in DNS. Use a provider layer for API lookup and purging.', 'ys-cache' ); ?></p>
        </section>
        <section class="ys-cache-card" role="tabpanel" data-tab-panel="exclusion-guide" id="ys-cache-panel-exclusion-guide" aria-labelledby="ys-cache-tab-exclusion-guide" hidden>
            <h2><?php esc_html_e( 'Exclusion guide', 'ys-cache' ); ?></h2>
            <p><?php esc_html_e( 'Enter one rule per line in Cache settings → Exclusions.', 'ys-cache' ); ?></p>
            <h3><?php esc_html_e( 'Paths', 'ys-cache' ); ?></h3>
            <p><?php
                printf(
                    /* translators: %1$s: example public URL. %2$s: its URL path. */
                    esc_html__( 'Copy the path starting with a slash. Include the language prefix and any public subdirectory. Leave out the domain, query string, and fragment. For %1$s, enter %2$s.', 'ys-cache' ),
                    '<code>https://example.com/site/en/contact/?source=email#form</code>',
                    '<code>/site/en/contact/</code>'
                );
            ?></p>
            <ul>
                <li><?php
                    printf(
                        /* translators: %1$s and %2$s: exact path without and with its final slash. */
                        esc_html__( 'The exact rule %1$s matches %1$s and %2$s. A rule entered with the final slash matches the slash version.', 'ys-cache' ),
                        '<code>/en/contact</code>',
                        '<code>/en/contact/</code>'
                    );
                ?></li>
                <li><?php
                    printf(
                        /* translators: %1$s: wildcard path rule. %2$s: base path. %3$s: example nested path. */
                        esc_html__( 'Use %1$s to exclude %2$s and its nested pages, such as %3$s.', 'ys-cache' ),
                        '<code>/members/*</code>',
                        '<code>/members/</code>',
                        '<code>/members/profile/</code>'
                    );
                ?></li>
            </ul>
            <h3>Cookie</h3>
            <p><?php
                printf(
                    /* translators: %1$s: cookie name prefix. %2$s: example cookie name. */
                    esc_html__( 'Enter a cookie name prefix. For example, %1$s matches the cookie named %2$s.', 'ys-cache' ),
                    '<code>private_session_</code>',
                    '<code>private_session_123</code>'
                );
            ?></p>
            <h3>User-Agent</h3>
            <p><?php
                printf(
                    /* translators: %1$s: substring rule. %2$s: example User-Agent value. */
                    esc_html__( 'Enter a part of the User-Agent header. For example, %1$s matches %2$s.', 'ys-cache' ),
                    '<code>ExampleBot</code>',
                    '<code>ExampleBot/1.0</code>'
                );
            ?></p>
            <h3><?php esc_html_e( 'Check a front-end cache hit', 'ys-cache' ); ?></h3>
            <p><?php esc_html_e( 'In a private browser window, open Developer Tools → Network and reload the page twice. Select the main document and check X-YS-Cache in Response Headers. HIT means YS CACHE served HTML. X-FastCGI-Cache describes the server cache separately.', 'ys-cache' ); ?></p>
            <p><?php esc_html_e( 'With the early cache, X-YS-Cache-Engine: early means the page was sent before WordPress loaded. When a request goes to WordPress instead, X-YS-Cache-Early shows the reason, such as cookie, query, or miss.', 'ys-cache' ); ?></p>
            <h3><?php esc_html_e( 'Load a form separately', 'ys-cache' ); ?></h3>
            <p><?php esc_html_e( 'Place the form on a separate page on this site, add its path under Paths, then embed that page in an iframe on the public page. The form loads with its own scripts and visitor state.', 'ys-cache' ); ?></p>
        </section>
        <section class="ys-cache-card" role="tabpanel" data-tab-panel="import" id="ys-cache-panel-import" aria-labelledby="ys-cache-tab-import" hidden>
            <h2><?php esc_html_e( 'Automatic import', 'ys-cache' ); ?></h2>
            <p><?php esc_html_e( 'When you activate YS CACHE, it checks the active cache plugin and imports supported settings before enabling HTML caching.', 'ys-cache' ); ?></p>
            <p><a href="<?php echo esc_url( admin_url( 'tools.php?page=ys-cache-import' ) ); ?>"><?php esc_html_e( 'Import results', 'ys-cache' ); ?></a></p>
            <p><a href="https://yangsheep.com.tw/wordpress-plugins/ys-cache/"><?php esc_html_e( 'YS CACHE installation and downloads', 'ys-cache' ); ?></a></p>
        </section>
        <div class="ys-cache-form-footer"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save settings', 'ys-cache' ); ?></button></div>
    </form>
    <?php \YangSheep\Cache\Admin\YSCacheGuardAdmin::render(); ?>
    </div>
    </div>
</div>
