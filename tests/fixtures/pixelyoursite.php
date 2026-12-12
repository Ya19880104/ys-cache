<?php
// 測試替身：PixelYourSite 的主物件，由 tests/delegated-html.php、tests/early-writer.php、tests/early-lifecycle.php 與
// tests/preload.php 載入。兩個版本都在 wp 優先序 10 以 controllSessionStart() 開 session；舊版（例如免費版 11.2.0.7）沒有
// shouldSkipSession()，不讀 pys_skip_session。early-writer.php 自己定義 PixelYourSite\PYS()，這裡只在還沒有定義時補上。
// preload.php 與 early-lifecycle.php 到測試 PixelYourSite 的段落才載入，在那之前外掛等於沒有啟用。

namespace PixelYourSite;

final class LegacyPYS {
    public function controllSessionStart(): void {}
}

final class CurrentPYS {
    public function controllSessionStart(): void {}

    private function shouldSkipSession(): bool {
        return false;
    }
}

if ( ! function_exists( __NAMESPACE__ . '\PYS' ) ) {
    function PYS(): ?object {
        return $GLOBALS['fixture_pys'] ?? null;
    }
}
