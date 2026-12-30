// 後台提示裡的按鈕（YSCacheTakeover）：刪除認不得的 advanced-cache.php，或匯入 WP Rocket、FlyingPress 的設定並切換。
(() => {
    const send = async (endpoint, body) => {
        const response = await fetch(endpoint, { method: 'POST', credentials: 'same-origin', body });
        const data = await response.json();
        if (typeof data?.data?.message !== 'string') {
            throw new Error('Invalid response');
        }
        return data;
    };

    for (const form of document.querySelectorAll('form.ys-cache-takeover')) {
        const button = form.querySelector('[type="submit"]');
        const status = form.querySelector('[data-status]');
        // 表單裡有 name="action" 的欄位，表單物件的 action 屬性會拿到那個欄位。
        const endpoint = form.getAttribute('action');
        const say = (message) => {
            status.hidden = false;
            status.textContent = message;
        };

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (button.disabled || (form.dataset.confirm && !window.confirm(form.dataset.confirm))) {
                return;
            }
            button.disabled = true;
            say(form.dataset.busy);
            try {
                const data = await send(endpoint, new FormData(form));
                say(data.data.message);
                if (data.success) {
                    window.location.assign(data.data.next || form.dataset.next);
                    return;
                }
                // 切換到一半失敗：在新的請求裡還原原本的快取外掛。
                if (data.data.restore === true) {
                    const restore = new FormData();
                    restore.set('action', 'ys_cache_import_settings');
                    restore.set('stage', 'restore');
                    restore.set('_ajax_nonce', form.dataset.restoreNonce);
                    say((await send(endpoint, restore)).data.message);
                }
            } catch (error) {
                say(form.dataset.failed);
            }
            button.disabled = false;
        });
    }
})();
