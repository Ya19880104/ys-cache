// 「DoS 防護」分頁：帶 data-confirm 的表單（立即停用、重設金鑰）送出之前先確認。
(() => {
    const panel = document.getElementById('ys-cache-panel-guard');
    if (!panel) return;
    panel.addEventListener('submit', (event) => {
        const question = event.target.dataset.confirm;
        if (question && !window.confirm(question)) event.preventDefault();
    });
})();
