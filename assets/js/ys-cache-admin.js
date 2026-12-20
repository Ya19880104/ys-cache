(() => {
    const admin = document.getElementById('ys-cache-admin');
    if (!admin) return;

    const form = document.getElementById('ys-cache-settings');
    const list = document.getElementById('ys-cache-cdn-list');
    const template = document.getElementById('ys-cache-cdn-template');
    const status = admin.querySelector('[data-settings-status]');
    const purgeStatus = admin.querySelector('[data-purge-status]');
    const results = admin.querySelector('.ys-cache-purge-results');
    const enhanceStatus = admin.querySelector('[data-enhance-status]');
    const enhancePaths = admin.querySelector('[data-enhance-paths]');
    const addCdn = admin.querySelector('[data-cdn-add]');
    const sections = Array.from(admin.querySelectorAll('[data-tab-section]'));
    const tabGroups = Array.from(admin.querySelectorAll('[data-tab-group]'));
    const panels = Array.from(admin.querySelectorAll('[data-tab-panel]'));
    const tabs = Array.from(admin.querySelectorAll('[role="tab"]'));
    const lastTab = new Map();
    const savedCdnCredentials = new WeakMap();
    const hostnamePattern = /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/i;
    const tokenPattern = /^[!-~]{1,2048}$/;
    const lifetime = form.elements.namedItem('ttl_value');
    const lifetimeUnit = form.elements.namedItem('ttl_unit');
    const lifetimeFactors = Object.fromEntries(Array.from(lifetimeUnit.options, (option) => [option.value, Number(option.dataset.seconds)]));
    // 與 YSCacheSettingsRepo::MAX_TTL_SECONDS 相同，確保快取頁面內的訪客 nonce 仍然有效。
    const maxLifetime = Number(lifetime.dataset.maxSeconds) || 43200;
    let previousUnit = lifetimeUnit.value;

    const read = (field) => field.type === 'checkbox' ? field.checked : field.value;
    const field = (name) => read(form.elements.namedItem(name));
    const rowData = (row) => Object.fromEntries(
        Array.from(row.querySelectorAll('[data-key]:not(:disabled)'), (input) => [input.dataset.key, read(input)])
    );
    const rowInput = (row, key) => row.querySelector(`[data-key="${key}"]`);
    const credentialIdentity = ({ provider, zone_id = '', hostname = '', auth_email = '' }) => JSON.stringify([
        provider, zone_id.trim().toLowerCase(), hostname.trim().toLowerCase(), provider === 'cloudflare' ? auth_email.trim() : '',
    ]);
    const setActionAvailable = (button, available) => {
        button.dataset.unavailable = available ? '0' : '1';
        button.disabled = !available || button.dataset.busy === '1';
    };
    const setPurgeAvailable = (scope, available) => {
        admin.querySelectorAll(`[data-purge="${scope}"]`).forEach((button) => setActionAvailable(button, available));
        admin.querySelectorAll(`[data-purge-reason="${scope}"]`).forEach((reason) => { reason.hidden = available; });
    };
    const refreshServerActions = () => {
        const hasCloud = admin.dataset.hasEnhance === '1';
        const cloudEnabled = admin.dataset.enhanceEnabled === '1';
        const cloudPurgeReady = hasCloud && cloudEnabled;
        const nginxPurgeReady = admin.dataset.nginxSupportsAll === '1' && admin.dataset.nginxEnabled === '1';
        const liteSpeedPurgeReady = admin.dataset.litespeedAvailable === '1' && admin.dataset.litespeedEnabled === '1';
        const localPurgeReady = admin.dataset.localEnabled === '1';
        const cdnPurgeReady = admin.dataset.cdnPurgeReady === '1';
        const opcacheReady = admin.dataset.opcacheAvailable === '1';
        const enhanceToggle = form.elements.enhance_enabled;
        const cloudDelegate = form.elements.enhance_delegate_html;
        const enhanceDraftToken = form.elements.enhance_token.value.trim();
        const hasDraftToken = enhanceDraftToken === '' ? hasCloud : tokenPattern.test(enhanceDraftToken);
        const hasDraftCloud = !field('enhance_clear_token') && hasDraftToken
            && /^https:\/\/[^/]+(?:\/api)?\/?$/i.test(field('enhance_url').trim())
            && /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(field('enhance_domain_id').trim());
        const canEnableCloud = !field('enhance_clear_token') && (hasCloud || hasDraftCloud);
        enhanceToggle.disabled = !enhanceToggle.checked && !canEnableCloud;
        cloudDelegate.disabled = !cloudDelegate.checked && !(canEnableCloud && field('enhance_rules_verified'));
        admin.querySelectorAll('[data-enhance]').forEach((button) => setActionAvailable(button, hasCloud));
        admin.querySelector('[data-enhance-missing]').hidden = hasCloud;
        admin.querySelector('[data-enhance-enable-to-purge]').hidden = !hasCloud || cloudEnabled;
        setPurgeAvailable('enhance', cloudPurgeReady);
        setPurgeAvailable('nginx', nginxPurgeReady);
        setPurgeAvailable('litespeed', liteSpeedPurgeReady);
        setPurgeAvailable('local', localPurgeReady);
        setPurgeAvailable('cdn', cdnPurgeReady);
        setPurgeAvailable('all', localPurgeReady || cloudPurgeReady || nginxPurgeReady || liteSpeedPurgeReady
            || cdnPurgeReady || (opcacheReady && admin.dataset.opcacheEnabled === '1'));
        const opcacheToggle = form.elements.opcache_enabled;
        opcacheToggle.disabled = !opcacheToggle.checked && !opcacheReady;
        for (const [scope, availability] of [['nginx', 'nginxSupportsAll'], ['litespeed', 'litespeedAvailable']]) {
            const available = admin.dataset[availability] === '1';
            const enabled = form.elements[`${scope}_enabled`];
            const verified = form.elements[`${scope}_rules_verified`];
            enabled.disabled = !enabled.checked && !(available && verified.checked);
            verified.disabled = !available && !verified.checked;
        }
    };
    const enhanceConnection = () => ({
        enabled: field('enhance_enabled'),
        delegate_html: field('enhance_delegate_html'),
        rules_verified: field('enhance_rules_verified'),
        url: field('enhance_url'),
        domain_id: field('enhance_domain_id'),
        org_id: field('enhance_org_id'),
        token: field('enhance_token'),
        clear_token: field('enhance_clear_token'),
    });

    const lifetimeSeconds = (unit = lifetimeUnit.value) => {
        const duration = lifetime.valueAsNumber * lifetimeFactors[unit];
        const seconds = Math.round(duration);
        return seconds >= 1 && seconds <= maxLifetime && Math.abs(duration - seconds) < 1e-8 ? seconds : null;
    };

    const validateLifetime = () => {
        const seconds = lifetimeSeconds();
        lifetime.setCustomValidity(lifetime.value && seconds === null ? lifetime.dataset.invalid : '');
        return seconds;
    };

    lifetime.addEventListener('input', validateLifetime);

    // 規則欄位的上限是 12000 位元組（YSCache::oversizedRules()）。不用 maxlength：它以字元計，瀏覽器會把超過的貼上內容默默截在
    // 12000 字（純英數時看不出超過，尾端規則直接消失，還可能留下半條規則），中文規則則約 4000 字就超過位元組上限。
    // 改依位元組驗證：超過時欄位無效，存檔時瀏覽器在欄位旁提示（與期限欄位相同），伺服器也會拒絕存檔。
    const encoder = new TextEncoder();
    const ruleFields = Array.from(form.querySelectorAll('textarea[data-max-bytes]'));
    const validateRules = (textarea) => {
        const valid = encoder.encode(textarea.value).length <= Number(textarea.dataset.maxBytes);
        textarea.setCustomValidity(valid ? '' : admin.dataset.rulesTooLong || admin.dataset.error);
        return valid;
    };
    for (const textarea of ruleFields) textarea.addEventListener('input', () => validateRules(textarea));

    lifetimeUnit.addEventListener('change', () => {
        const seconds = lifetimeSeconds(previousUnit);
        const units = lifetimeFactors[lifetimeUnit.value];
        previousUnit = lifetimeUnit.value;
        lifetime.max = String(maxLifetime / units);
        if (seconds !== null) lifetime.value = String(seconds / units);
        validateLifetime();
    });

    const selectTab = (key, remember = true) => {
        const selected = tabs.find((tab) => tab.dataset.tab === key);
        if (!selected) return;
        const section = selected.closest('[data-tab-group]').dataset.tabGroup;
        lastTab.set(section, key);
        sections.forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.tabSection === section)));
        tabGroups.forEach((group) => { group.hidden = group.dataset.tabGroup !== section; });
        tabs.forEach((tab) => {
            tab.setAttribute('aria-selected', String(tab === selected));
            tab.tabIndex = tab === selected ? 0 : -1;
        });
        panels.forEach((panel) => { panel.hidden = panel.dataset.tabPanel !== key; });
        // 「DoS 防護」在主表單之外，有自己的表單與儲存按鈕。
        form.hidden = key === 'guard';
        form.querySelector('.ys-cache-form-footer').hidden = section === 'help';
        if (remember) window.history.replaceState(window.history.state, '', `#ys-cache-panel-${key}`);
    };

    const refreshCdnRows = () => {
        const rows = Array.from(list.querySelectorAll('[data-cdn-row]'));
        rows.forEach((row, index) => {
            const type = rowInput(row, 'provider').value;
            row.querySelectorAll('[data-api-only]').forEach((item) => {
                item.hidden = type === 'cname';
                item.querySelectorAll('input, select').forEach((input) => { input.disabled = item.hidden; });
            });
            const scope = rowInput(row, 'scope');
            Array.from(scope.options).forEach((option) => {
                option.disabled = type === 'cname' && !['code', 'static'].includes(option.value);
            });
            if (scope.selectedOptions[0]?.disabled) scope.value = 'static';
            // Cloudflare API Token 不需要帳號 Email；只有 Global API Key 才顯示並要求 Email。
            const globalKey = type === 'cloudflare' && rowInput(row, 'auth_type').value === 'global_key';
            row.querySelectorAll('[data-cloudflare-only]').forEach((item) => {
                item.hidden = type !== 'cloudflare' || (item.hasAttribute('data-full-zone-only') && scope.value !== 'all')
                    || (item.hasAttribute('data-global-key-only') && !globalKey);
                item.querySelectorAll('input, select').forEach((input) => { input.disabled = item.hidden; });
            });
            const credentialLabel = row.querySelector('[data-credential-label]');
            const credentialName = credentialLabel.dataset[type === 'cloudflare' ? (globalKey ? 'cloudflareGlobalKey' : 'cloudflareToken') : type];
            if (credentialName) credentialLabel.textContent = credentialName;
            rowInput(row, 'auth_email').required = globalKey;
            row.querySelectorAll('[data-rewrite-option]').forEach((item) => {
                item.hidden = scope.value === 'html';
                item.querySelector('input').disabled = item.hidden;
            });
            const htmlRules = row.querySelector('[data-html-only]');
            htmlRules.hidden = !['all', 'html', 'html_code'].includes(scope.value);
            htmlRules.querySelector('input').disabled = htmlRules.hidden;
            const fields = rowData(row);
            const hostname = fields.hostname.trim();
            const id = (fields.zone_id || '').trim();
            const token = (fields.token || '').trim();
            const email = rowInput(row, 'auth_email');
            const hostnameValid = hostname.length <= 253 && hostnamePattern.test(hostname);
            const idValid = (type === 'cloudflare' ? /^[a-f0-9]{32}$/i : /^[1-9][0-9]{0,18}$/).test(id);
            // 已存的 API Token 列剛改成 Global API Key、還沒填 Email 時，識別與已存的相同，但已存的 Token 不能當 Global API Key 用
            // （填了 Email 後伺服器也會丟掉它）：顯示「尚未設定」。
            const savedCredential = savedCdnCredentials.get(row) === credentialIdentity(fields)
                && !(globalKey && (fields.auth_email || '').trim() === '');
            const hasCredential = !fields.clear_token && (token === '' ? savedCredential : tokenPattern.test(token))
                && (email.disabled || email.validity.valid);
            const hostRequired = ['code', 'static'].includes(scope.value);
            const hostReady = hostnameValid || (!hostRequired && hostname === '');
            const apiProvider = type !== 'cname';
            const canLookup = apiProvider && hostReady && (id ? idValid : hostnameValid) && hasCredential;
            const canEnable = apiProvider && hostReady && idValid && hasCredential;
            const enable = rowInput(row, 'enabled');
            const discover = row.querySelector('[data-cdn-discover]');
            enable.disabled = !apiProvider || (!canEnable && !enable.checked);
            rowInput(row, 'token').placeholder = savedCredential ? admin.dataset.credentialSaved : admin.dataset.credentialMissing;
            discover.textContent = discover.dataset[id ? 'verify' : 'find'];
            setActionAvailable(discover, canLookup);
            row.querySelector('[data-cdn-lookup-note]').hidden = !apiProvider || canLookup;
            row.querySelector('[data-cdn-enable-note]').hidden = !apiProvider || canEnable;
            row.querySelectorAll('[data-cdn-provider-note]').forEach((note) => { note.hidden = note.dataset.cdnProviderNote !== type; });
            row.querySelector('[data-cdn-up]').disabled = index === 0;
            row.querySelector('[data-cdn-down]').disabled = index === rows.length - 1;
        });
        addCdn.disabled = rows.length >= Number(admin.dataset.maxLayers);
    };

    const showResults = (layers, output = results) => {
        output.replaceChildren();
        for (const layer of layers) {
            const item = document.createElement('li');
            item.dataset.status = layer.status;
            item.textContent = [layer.layer, layer.message].filter(Boolean).join(' — ');
            output.append(item);
        }
    };

    const request = async (action, fields) => {
        let response;
        let payload;
        try {
            response = await fetch(ajaxurl, {
                method: 'POST',
                credentials: 'same-origin',
                body: new URLSearchParams({ action, nonce: admin.dataset.nonce, ...fields }),
            });
            payload = await response.json();
        } catch {
            throw new Error(admin.dataset.error);
        }
        if (!response.ok || !payload?.success) {
            throw new Error(payload?.data?.message || admin.dataset.error);
        }
        return payload.data;
    };

    const run = async (button, work, feedback = status) => {
        button.dataset.busy = '1';
        button.disabled = true;
        feedback.textContent = '';
        feedback.classList.remove('ys-cache-error');
        try {
            await work();
        } catch (error) {
            feedback.textContent = error.message || admin.dataset.error;
            feedback.classList.add('ys-cache-error');
        } finally {
            button.dataset.busy = '0';
            button.disabled = button.dataset.unavailable === '1';
        }
    };

    const checkEnhance = async (operation) => {
        const fields = { operation };
        if (operation === 'status') fields.connection = JSON.stringify(enhanceConnection());
        const data = await request('ys_cache_enhance', fields);
        enhanceStatus.textContent = operation === 'status' && typeof data.enabled === 'boolean'
            ? enhanceStatus.dataset[data.enabled ? 'enabled' : 'disabled'] : data.message;
        enhanceStatus.classList.toggle('ys-cache-error', data.status === 'error');
        enhancePaths.replaceChildren();
        for (const [paths, label] of [[data.missing, enhancePaths.dataset.missing], [data.added, enhancePaths.dataset.added]]) {
            for (const path of paths || []) {
                const item = document.createElement('li');
                item.textContent = `${label} — ${path}`;
                enhancePaths.append(item);
            }
        }
    };

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        const seconds = validateLifetime();
        if (seconds === null) {
            selectTab('html');
            lifetime.reportValidity();
            return;
        }
        // 輸入時已經標成無效的欄位，瀏覽器不會送出表單；這裡處理沒有觸發 input 的情況（例如瀏覽器重新整理後還原的內容）。
        // 提示顯示在欄位旁，而不是畫面外的頁首狀態列。
        const [oversized] = ruleFields.filter((textarea) => !validateRules(textarea));
        if (oversized) {
            const panel = oversized.closest('[data-tab-panel]');
            if (panel) selectTab(panel.dataset.tabPanel);
            oversized.reportValidity();
            return;
        }
        run(event.submitter || form.querySelector('[type="submit"]'), async () => {
            const cdn = Array.from(list.querySelectorAll('[data-cdn-row]'), rowData);
            const settings = {
                enabled: field('enabled'),
                ttl_seconds: seconds,
                ttl_unit: lifetimeUnit.value,
                auto_purge: field('auto_purge'),
                always_purge: field('always_purge'),
                auto_detect: field('auto_detect'),
                exclude_paths: field('exclude_paths'),
                early: field('early'),
                serve_cart_visitors: field('serve_cart_visitors'),
                preload: field('preload'),
                // 空白時送出空字串，伺服器改用預設值（YSCachePreload::speed()）。
                preload_pages: field('preload_pages'),
                preload_delay: field('preload_delay'),
                preload_types: Object.fromEntries(Array.from(form.querySelectorAll('[data-preload-type]'), (input) => [input.dataset.preloadType, input.checked])),
                preload_exclude: field('preload_exclude'),
                prefetch: field('prefetch'),
                ignore_params: field('ignore_params'),
                cache_query_params: field('cache_query_params'),
                exclude_cookies: field('exclude_cookies'),
                exclude_agents: field('exclude_agents'),
                ttl_paths: field('ttl_paths'),
                public_cf7_paths: field('public_cf7_paths'),
                public_form_fragments: field('public_form_fragments'),
                assets: {
                    css_minify: field('css_minify'),
                    js_minify: field('js_minify'),
                    js_defer: field('js_defer'),
                    js_defer_include: field('js_defer_include'),
                    css_excludes: field('css_excludes'),
                    js_excludes: field('js_excludes'),
                },
                providers: {
                    enhance: enhanceConnection(),
                    opcache: { enabled: field('opcache_enabled') },
                    litespeed: {
                        enabled: field('litespeed_enabled'),
                        rules_verified: field('litespeed_rules_verified'),
                    },
                    nginx: {
                        enabled: field('nginx_enabled'),
                        rules_verified: field('nginx_rules_verified'),
                    },
                    alias_hosts: field('alias_hosts'),
                    cdn,
                },
            };
            const data = await request('ys_cache_save', { settings: JSON.stringify(settings) });
            status.textContent = data.message;
            const owner = admin.querySelector('[data-cache-owner]');
            const ownership = data.delegated ? 'external' : data.nginx_enabled ? 'nginx' : data.litespeed_enabled ? 'litespeed' : data.local_enabled ? 'local' : 'disabled';
            owner.textContent = owner.dataset[ownership];
            admin.dataset.hasEnhance = data.has_enhance_connection ? '1' : '0';
            admin.dataset.enhanceEnabled = data.enhance_enabled ? '1' : '0';
            admin.dataset.nginxEnabled = data.nginx_enabled ? '1' : '0';
            admin.dataset.litespeedEnabled = data.litespeed_enabled ? '1' : '0';
            admin.dataset.localEnabled = data.local_enabled ? '1' : '0';
            admin.dataset.opcacheEnabled = (data.opcache_enabled ?? settings.providers.opcache.enabled) ? '1' : '0';
            if (data.results?.length) showResults(data.results);
            const savedCdn = data.cdn || [];
            admin.dataset.cdnPurgeReady = savedCdn.some((row) => row.purge_ready) ? '1' : '0';
            if (Array.isArray(data.alias_hosts)) form.elements.alias_hosts.value = data.alias_hosts.join('\n');
            // 「不預載這些頁面」改顯示存下的規則：完整網址只留路徑、WP Rocket 的 (.*) 轉成 *、含查詢字串的規則已拿掉。
            if (typeof data.preload_exclude === 'string') form.elements.preload_exclude.value = data.preload_exclude;
            // 「永遠清除」改顯示正規化後的本站路徑。
            if (typeof data.always_purge === 'string') form.elements.always_purge.value = data.always_purge;
            list.querySelectorAll('[data-cdn-row]').forEach((row) => {
                const identity = credentialIdentity(rowData(row));
                const index = savedCdn.findIndex((saved) => credentialIdentity(saved) === identity);
                const saved = savedCdn[index];
                row.dataset.savedIndex = index === -1 ? '' : index;
                savedCdnCredentials.delete(row);
                if (saved?.has_credential) savedCdnCredentials.set(row, identity);
                rowInput(row, 'html_cache_verified').checked = Boolean(saved?.html_cache_verified);
                rowInput(row, 'enabled').checked = Boolean(saved?.enabled);
                if (saved) rowInput(row, 'auto_purge').value = saved.auto_purge === 'off' ? 'off' : 'inherit';
                rowInput(row, 'token').value = '';
                rowInput(row, 'clear_token').checked = false;
            });
            form.elements.enhance_token.value = '';
            form.elements.enhance_token.placeholder = data.has_enhance_connection ? admin.dataset.credentialSaved : admin.dataset.credentialMissing;
            form.elements.enhance_clear_token.checked = false;
            refreshServerActions();
            refreshCdnRows();
            startPreloadPolling();
        });
    });

    form.addEventListener('input', (event) => {
        const input = event.target;
        if (['hostname', 'zone_id', 'auth_type', 'auth_email', 'token'].includes(input.dataset.key)) {
            input.closest('[data-cdn-row]').querySelector('[data-cdn-status]').textContent = '';
            refreshCdnRows();
        }
        if (['enhance_url', 'enhance_domain_id', 'enhance_org_id', 'enhance_token'].includes(input.name)) refreshServerActions();
    });

    form.addEventListener('change', (event) => {
        const input = event.target;
        if (input.dataset.key === 'provider') {
            const row = input.closest('[data-cdn-row]');
            for (const key of ['token', 'zone_id', 'auth_email']) rowInput(row, key).value = '';
            rowInput(row, 'auth_type').value = 'token';
            rowInput(row, 'enabled').checked = false;
            rowInput(row, 'clear_token').checked = false;
            row.querySelector('[data-cdn-status]').textContent = '';
        }
        if (['provider', 'scope', 'hostname'].includes(input.dataset.key)) {
            rowInput(input.closest('[data-cdn-row]'), 'html_cache_verified').checked = false;
        }
        if (input.matches('[data-key]')) refreshCdnRows();
        if (input.name === 'enhance_delegate_html' && input.checked) form.elements.enhance_enabled.checked = true;
        if (input.name === 'enhance_enabled' && !input.checked) form.elements.enhance_delegate_html.checked = false;
        if (['enhance_url', 'enhance_domain_id', 'enhance_org_id'].includes(input.name)) {
            form.elements.enhance_rules_verified.checked = false;
            enhanceStatus.textContent = '';
            enhancePaths.replaceChildren();
        }
        if (/^(enhance_|nginx_|litespeed_|opcache_)/.test(input.name)) refreshServerActions();
    });

    // 一次驗證會對每個無效欄位各觸發一次 invalid（依頁面順序）。只切到第一個欄位的分頁：瀏覽器聚焦並提示的是第一個欄位，
    // 若再切到後面欄位的分頁，第一個欄位就被隱藏、無法聚焦（與存檔時的位元組檢查一致，也是第一個欄位）。
    // 後面的欄位留在原本的分頁。藏起來、看不到的欄位取消預設處理：瀏覽器一次只提示一個欄位，不取消的話 Chrome 會在
    // console 記錄「An invalid form control … is not focusable」。看得到的欄位不取消，第一個欄位萬一無法聚焦時，瀏覽器改提示它。
    let invalidHandled = false;
    form.addEventListener('invalid', (event) => {
        if (invalidHandled) {
            if (!event.target.getClientRects().length) event.preventDefault();
            return;
        }
        invalidHandled = true;
        setTimeout(() => { invalidHandled = false; });
        const panel = event.target.closest('[data-tab-panel]');
        if (panel?.hidden) selectTab(panel.dataset.tabPanel);
    }, true);

    admin.addEventListener('keydown', (event) => {
        const tab = event.target.closest('[role="tab"]');
        if (!tab || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        const groupTabs = Array.from(tab.closest('[data-tab-group]').querySelectorAll('[role="tab"]'));
        const position = groupTabs.indexOf(tab);
        const offset = event.key === 'ArrowLeft' ? -1 : 1;
        const target = event.key === 'Home' ? groupTabs[0] : event.key === 'End' ? groupTabs.at(-1)
            : groupTabs[(position + offset + groupTabs.length) % groupTabs.length];
        event.preventDefault();
        selectTab(target.dataset.tab);
        target.focus();
    });

    admin.addEventListener('click', (event) => {
        const button = event.target.closest('button');
        if (!button || button.disabled) return;
        if (button.dataset.tabSection) {
            const section = button.dataset.tabSection;
            const group = tabGroups.find((item) => item.dataset.tabGroup === section);
            selectTab(lastTab.get(section) || group.querySelector('[role="tab"]').dataset.tab);
        } else if (button.dataset.tab) {
            selectTab(button.dataset.tab);
        } else if (button.hasAttribute('data-cdn-add')) {
            const row = template.content.cloneNode(true);
            const focus = row.querySelector('select');
            list.append(row);
            refreshCdnRows();
            focus.focus();
        } else if (button.hasAttribute('data-cdn-remove')) {
            if (!window.confirm(admin.dataset.confirmCdnRemoval)) return;
            button.closest('[data-cdn-row]').remove();
            refreshCdnRows();
            addCdn.focus();
        } else if (button.hasAttribute('data-cdn-up') || button.hasAttribute('data-cdn-down')) {
            const row = button.closest('[data-cdn-row]');
            const target = button.hasAttribute('data-cdn-up') ? row.previousElementSibling : row.nextElementSibling;
            if (!target) return;
            if (button.hasAttribute('data-cdn-up')) target.before(row);
            else target.after(row);
            refreshCdnRows();
            (button.disabled ? row.querySelector('select') : button).focus();
        } else if (button.hasAttribute('data-cdn-discover')) {
            const row = button.closest('[data-cdn-row]');
            const rowStatus = row.querySelector('[data-cdn-status]');
            const submitted = JSON.stringify(rowData(row));
            run(button, async () => {
                let data;
                try {
                    data = await request('ys_cache_cdn_discover', { row: submitted, index: row.dataset.savedIndex });
                } catch (error) {
                    if (row.isConnected && submitted === JSON.stringify(rowData(row))) throw error;
                    return;
                }
                if (!row.isConnected || submitted !== JSON.stringify(rowData(row))) return;
                rowInput(row, 'zone_id').value = data.resource.id;
                rowStatus.textContent = [data.message, data.resource.name].filter(Boolean).join(' — ');
                refreshCdnRows();
            }, rowStatus);
        } else if (button.dataset.enhance) {
            run(button, () => checkEnhance(button.dataset.enhance), enhanceStatus);
        } else if (button.dataset.purge) {
            const panel = button.closest('[data-tab-panel]');
            const output = panel?.querySelector('[data-tab-purge-results]') || results;
            const feedback = panel?.querySelector('[data-tab-purge-status]') || purgeStatus;
            run(button, async () => {
                output.replaceChildren();
                const data = await request('ys_cache_purge', { scope: button.dataset.purge });
                showResults(data.results, output);
                startPreloadPolling();
            }, feedback);
        }
    });
    // 預載狀態自動更新：至少間隔 15 秒，只在分頁可見時更新；佇列清空且沒有待展開的整批預載時停止。
    const PRELOAD_POLL_MS = 15000;
    let preloadTimer = null;
    let preloadPolling = false;
    let preloadInFlight = false;
    let preloadWaitingVisible = false;
    let preloadLastPollAt = Date.now();
    let preloadFailures = 0;

    const preloadStatusBox = () => document.getElementById('ys-cache-preload-status');

    const stopPreloadPolling = () => {
        preloadPolling = false;
        preloadWaitingVisible = false;
        if (preloadTimer !== null) {
            clearTimeout(preloadTimer);
            preloadTimer = null;
        }
    };

    const schedulePreloadPoll = (delay = PRELOAD_POLL_MS) => {
        if (!preloadPolling || preloadInFlight) return;
        if (preloadTimer !== null) clearTimeout(preloadTimer);
        preloadTimer = setTimeout(pollPreloadStatus, Math.max(PRELOAD_POLL_MS, delay));
    };

    const pollPreloadStatus = async () => {
        preloadTimer = null;
        if (!preloadPolling || preloadInFlight) return;
        if (document.visibilityState !== 'visible') {
            preloadWaitingVisible = true;
            return;
        }
        const current = preloadStatusBox();
        if (!current) {
            stopPreloadPolling();
            return;
        }
        preloadInFlight = true;
        preloadLastPollAt = Date.now();
        try {
            const data = await request('ys_cache_preload_status', {});
            preloadFailures = 0;
            const target = preloadStatusBox();
            if (target && typeof data.html === 'string') {
                if (data.html.trim() === '') {
                    target.remove();
                    stopPreloadPolling();
                    return;
                }
                const holder = document.createElement('template');
                holder.innerHTML = data.html.trim();
                const replacement = holder.content.firstElementChild;
                if (replacement) target.replaceWith(replacement);
            }
            if (!data.active || !preloadStatusBox()) {
                stopPreloadPolling();
            }
        } catch {
            if (++preloadFailures >= 3) stopPreloadPolling();
        } finally {
            preloadInFlight = false;
            if (preloadPolling) schedulePreloadPoll(PRELOAD_POLL_MS);
        }
    };

    const startPreloadPolling = () => {
        if (preloadPolling || !preloadStatusBox()) return;
        preloadPolling = true;
        preloadFailures = 0;
        preloadWaitingVisible = false;
        preloadLastPollAt = Date.now();
        schedulePreloadPoll(PRELOAD_POLL_MS);
    };

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState !== 'visible' || !preloadPolling || !preloadWaitingVisible || preloadInFlight) return;
        preloadWaitingVisible = false;
        const remaining = PRELOAD_POLL_MS - (Date.now() - preloadLastPollAt);
        if (remaining <= 0) {
            pollPreloadStatus();
        } else {
            if (preloadTimer !== null) clearTimeout(preloadTimer);
            preloadTimer = setTimeout(pollPreloadStatus, remaining);
        }
    });

    const activeTab = window.location.hash.replace(/^#ys-cache-panel-/, '');
    selectTab(activeTab === 'enhance' ? 'ys-cloud' : activeTab || 'html', false);
    validateLifetime();
    list.querySelectorAll('[data-cdn-row][data-has-credential="1"]').forEach((row) => {
        savedCdnCredentials.set(row, credentialIdentity(rowData(row)));
    });
    refreshServerActions();
    refreshCdnRows();
    if (preloadStatusBox()?.dataset.preloadActive === '1') {
        startPreloadPolling();
    }
    if (admin.dataset.hasEnhance === '1') {
        const check = admin.querySelector('[data-enhance="status"]');
        run(check, () => checkEnhance('status'), enhanceStatus);
    }
})();
