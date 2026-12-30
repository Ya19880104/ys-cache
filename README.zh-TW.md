# YS CACHE

[English](README.md) · [羊羊數位官網下載](https://yangsheep.com.tw/wordpress-plugins/ys-cache/)

YS CACHE 是 WordPress 的訪客 HTML 快取外掛，支援單頁與全站清除、多層 CDN 和自動匯入。需 WordPress 6.4 與 PHP 8.0 以上。內附的 YS Hub 整合需 PHP 8.2 以上。

## 安裝及開始使用

1. 從羊羊數位官網下載 YS CACHE ZIP。在 WordPress 開啟「外掛 → 安裝外掛 → 上傳外掛」，選取 ZIP 並啟用。
2. 啟用時會偵測運作中的 WP Rocket 或 FlyingPress，匯入支援的設定、停用它，再開啟 HTML 快取；用 WP-CLI 啟用 YS CACHE 也一樣。FlyingPress 的排除頁面、Cookie 規則、另外快取的查詢參數、預先載入連結、比 YS CACHE 效期短的定期重建間隔、CDN 網域與 Cloudflare 都會轉過來；網站的 Bunny CDN 外掛有這個拉取區的金鑰時，Bunny CDN 網域會變成能清除快取的一層，其他 CDN 網域加入時不改寫網址，確認它送得出網站的檔案後，請在那一層勾選「將公開資源網址改寫至此 CDN 主機名稱」。使用正規表示式的排除規則會照原樣接手；不符合任何頁面、或會排除整個網站的規則不匯入，並列出來。請到「工具 → YS CACHE 自動匯入」查看結果。WP Rocket 或 FlyingPress 仍在運作時（例如之後才啟用它），外掛頁、儀表板與 YS CACHE 設定頁有按鈕可以匯入設定並切換。已停用的快取外掛留下的 `advanced-cache.php`，沒有人改過的會自動刪除；看不出有沒有改過，或認不出是哪個外掛寫的檔案，YS CACHE 會先顯示內容，按下按鈕才刪除。第一次安裝、網站上也沒有其他頁面快取時，啟用後就直接開啟 HTML 快取。舊版使用者可以直接更新 YS CACHE。若先前的獨立匯入工具仍在運作，待復原作業完成後，管理員下次進入後台時會自動停用該工具。
3. 要檢查設定時，在「控制台」下方開啟「快取管理」。第一次安裝或匯入之後，訪客 HTML 快取已經開啟；停用 YS CACHE 再重新啟用時，快取會恢復成停用前的狀態。預設效期為 28,800 秒，最長 12 小時，可用秒、分鐘、小時或天數查看與編輯同一個效期。
4. 在前台的公開頁面，用 WordPress 工具列的「清除快取」清除這一頁或全站。在後台編輯已發布的文章或頁面時也有「清除此頁快取」，清除它的公開頁面；後台其他畫面只提供「清除全站快取」。

## 設定與驗證整合

- **HTML、路徑與表單。** 登入、購物車、結帳與帳戶頁、預覽與私人回應會繞過快取，購物車顧客的渲染也不會寫入快取。在「快取設定 → 排除」填寫 `/en/contact/` 等公開路徑。`/news/* 300` 可縮短符合快取條件的 HTML 效期，WordPress nonce 更新及回應檢查也可能讓它提早到期。外掛會偵測頁面內容、版型編輯器、小工具或頁尾實際輸出的表單。 [路徑及縮短效期](docs/cache-integrations.md#路徑規則與縮短快取效期)
- **表單頁。** 在「公開表單路徑（Beta）」填入聯絡頁及各語系路徑。符合條件的簡單表單頁可使用最多五分鐘的本機 HTML 快取。WPForms Lite、Fluent Forms 與 JetFormBuilder 會為每位訪客重新產生欄位，Contact Form 7 則可重用公開表單內容。 [支援版本及設定](docs/cache-integrations.md#表單和快取效期)
- **提前快取。** 啟用本機 HTML 快取後，所有公開頁面都可在 WordPress 載入前送出。已登入的使用者，以及有 YS CART 購物車、願望清單、幣別選擇或已儲存留言者資料的訪客，會交由 WordPress 處理。YS CART 3.0.7 起，可以開啟設定，讓 YS CART 購物車有商品的訪客也拿到快取頁面。WooCommerce 購物車內有商品的顧客也拿到快取頁面（與 WP Rocket 相同，迷你購物車在頁面載入後更新），可以關閉。`utm_*`、`fbclid`、`gclid` 等追蹤參數不影響命中，並在 WordPress 渲染前拿掉，廣告著陸頁也照常快取。YS CART 的商品、分類與分頁參數，以及自行加入的參數，依參數值各存一份。搜尋結果也可以快取，每份最多一小時，預設關閉。桌機與手機版本分開快取。只有乾淨的渲染結果會寫入快取，預載會在背景補回頁面，每份快取最長 12 小時就會到期，確保訪客 nonce 仍然有效。編輯者清除頁面後預載會立即開始，不必等 WP-Cron；伺服器回應變慢時會放慢，也會補上訪客開過、清單以外的頁面。相關開關位於「快取設定 → HTML 快取」。 [提前快取規則、標頭與驗證](docs/cache-integrations.md#提前快取)
- **PixelYourSite。** 含 PixelYourSite 輸出的頁面和其他頁面一樣整頁快取（與 WP Rocket 相同），提前快取與 WordPress 內的快取都是如此，不需要更改 PixelYourSite 的任何設定。使用提前快取時，它的 Cookie（包含 `PHPSESSID`）不會讓訪客略過快取。 [PixelYourSite 與快取](docs/cache-integrations.md#pixelyoursite-設定)
- **CSS 與 JavaScript。** CSS 壓縮、JS 壓縮及延後執行 JS 可各自啟用，預設關閉。排除規則可填代號或路徑。要延後執行某支腳本，請明確填入它在 WordPress 的註冊代號，並測試會用到它的功能。
- **自動清除。** 儲存商品或文章時，會清除該頁、所屬彙整頁與首頁；WooCommerce 庫存變更只清受影響的頁面。其他顯示這項內容的頁面（例如相關商品或側欄的清單）會在幾分鐘內跟著更新。選單、小工具、佈景主題、折扣規則、ACF 選項頁與頁面產生器範本變更會清除全站；「永遠清除這些頁面」可以加入每次內容變更都要清除的頁面。本機快取立即清除，並由預載重新產生。WordPress Cron 在背景合併相近的變更，先清來源，再依 CDN 層排序清除。暫時失敗會在 24 小時內逐步拉長重試間隔。如果 Cron 延遲，會在恢復執行時做最後一次清除嘗試。CDN 層可跟隨主設定或僅手動清除。[清除的範圍](docs/cache-integrations.md#清除與回填)
- **個別頁面控制與工具。** 可以把單一文章或頁面設為「不要快取這個頁面」、在後台列表清除單一項目、在「工具 → 網站健康狀態」檢查快取，並用 `wp ys-cache` 指令管理。[個別頁面控制與工具](docs/cache-integrations.md#個別頁面控制與工具)
- **伺服器。** YS CACHE 會避免 OPcache 與 Redis 塞滿，清理時間和頁面快取分開。相容主機可啟用 LiteSpeed 或獨立 Nginx Cache（Beta）管理來源 HTML，並在 CDN 前清除。在「整合」也可設定 YS CLOUD。 [獨立 Nginx 設定](docs/nginx-cache.md#繁體中文)
- **CDN。** Cloudflare、Bunny CDN 和 Gcore 可用供應商憑證查找現有資源 ID。選擇傳遞範圍，由來源到外層排列，並填寫要清除的網站別名。純 CNAME 層會將符合條件的靜態資源改寫至既有 CDN 網域。DNS 與 API 清除由供應商設定。 [CDN 連線說明](docs/cache-integrations.md#cdn-和-cname)
- **語系。** 後台依 WordPress 使用者語言顯示。使用 TranslatePress 的網站，請個別測試每個語系網址及其對應圖片。

[整合操作說明](docs/cache-integrations.md#繁體中文) · [授權](LICENSE)
