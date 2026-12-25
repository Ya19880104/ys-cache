(() => {
    if (typeof ysCacheToolbar === 'undefined') return;

    const config = ysCacheToolbar;
    const actions = {
        'wp-admin-bar-ys-cache-purge-page': 'page',
        'wp-admin-bar-ys-cache-purge-site': 'site',
    };
    let busy = false;
    let notice = null;
    let timer = 0;

    const close = () => {
        clearTimeout(timer);
        const focused = notice?.contains(document.activeElement);
        notice?.remove();
        notice = null;
        // 以鍵盤關掉的人回到工具列，不必從頁面最上面重新開始。
        if (focused) document.querySelector('#wp-admin-bar-ys-cache-purge > .ab-item')?.focus();
    };

    // 結果顯示在工具列下方，不擋住操作。成功的過幾秒自己收起來，正在看（游標或焦點在上面）時先留著；失敗的等人關掉。
    const show = ([message, failed]) => {
        close();
        notice = document.createElement('div');
        notice.id = 'ys-cache-notice';
        notice.className = failed ? 'ys-cache-failed' : '';
        const text = document.createElement('div');
        text.textContent = message;
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = '×';
        button.setAttribute('aria-label', config.close);
        button.addEventListener('click', close);
        notice.append(text, button);
        document.body.append(notice);
        window.wp?.a11y?.speak?.(message, failed ? 'assertive' : 'polite');
        const expire = () => {
            timer = setTimeout(() => (notice.matches(':hover, :focus-within') ? expire() : close()), 8000);
        };
        if (!failed) expire();
    };

    /** [ 訊息, 是否失敗 ] */
    const summary = (payload, response) => {
        if (!response.ok || !payload?.success) return [payload?.data?.message || config.failed, true];
        const results = payload.data.results || [];
        const failed = results.some((result) => result.status === 'error');
        const detail = results.map((result) => [result.layer, result.message].filter(Boolean).join(' — '));
        return [[failed ? config.failed : config.complete, ...detail].join('\n'), failed];
    };

    // 在 window 的捕獲階段處理點擊，不綁在載入時找到的工具列上：主題沒有呼叫 wp_body_open() 時，WordPress 在頁尾腳本
    // 之後才輸出工具列；其他腳本也可能重繪工具列，或在 href="#" 的連結上停止事件傳遞（例如平滑捲動）。
    window.addEventListener('click', async (event) => {
        const anchor = event.target instanceof Element ? event.target.closest('a') : null;
        const scope = actions[anchor?.closest('li')?.id];
        if (!scope) return;
        event.preventDefault();
        event.stopPropagation();
        // 「清除此頁」只在伺服器算得出這一頁的公開網址時出現（前台頁面、後台編輯已發布的內容），點了直接清除那個網址。
        if (busy) return;
        if (scope === 'page' && !config.page) {
            // 選單與腳本拿到的網址不一致時（不應發生）至少給回應，不要點了沒反應。
            show([config.failed, true]);
            return;
        }

        busy = true;
        const toolbar = anchor.closest('#wp-admin-bar-ys-cache-purge');
        const label = anchor.textContent;
        // 清除可能要等伺服器與 CDN 回應好幾秒：先在選單上顯示進度，看得出已經開始。
        anchor.textContent = config.pending;
        toolbar?.setAttribute('aria-busy', 'true');
        window.wp?.a11y?.speak?.(config.pending);
        let result = [config.failed, true];
        try {
            const response = await fetch(config.endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                body: new URLSearchParams({ action: config.action, nonce: config.nonce, scope, url: scope === 'page' ? config.page : '' }),
            });
            result = summary(await response.json(), response);
        } catch {
            // 沒有回應，或回應不是 JSON：照失敗處理。
        } finally {
            busy = false;
            anchor.textContent = label;
            toolbar?.removeAttribute('aria-busy');
        }
        show(result);
    }, true);
})();
