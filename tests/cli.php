<?php
// WP-CLI 指令 wp ys-cache（YSCacheCli）：status、purge、preload。WP_CLI 類別與快取各層都是替身，只記下被呼叫的方式。這裡確認：
// - status：版本、提前快取與儲存區、各背景工作的逾時；預載的欄位照 YSCachePreload::status() 原樣一鍵一行（新增的欄位不必改這裡）；--format=json。
// - status 也帶出 OPcache 與物件快取的概況（YSCacheUpkeep::status()，內容見 tests/upkeep.php），以及最近幾次清除全站的時間與原因
//   （YSCacheClears，內容見 tests/clears.php）。
// - 儲存區用不了（別的使用者、另一個暫存目錄）時說出來，不去讀、不去寫。
// - purge：整站與逐頁，印出各層結果，有層失敗就以錯誤結束；沒有參數時不做任何事。
// - preload：預設跑一輪；--all 排入整批並馬上寫入佇列；--status 只顯示預載；預載關閉或儲存區用不了時以錯誤結束。
//   提前快取開著卻不用、沒在運作（WP_CACHE、drop-in、http 的網站位址）、這一輪沒有開始、佇列沒寫進去時說明原因，不回報成功。
// - status --format=json：以名稱為鍵的清單空的時候也是物件 {}。
// - 指令只在 WP_CLI 時登記。

namespace {
    if ( PHP_SAPI !== 'cli' ) {
        exit;
    }
    define( 'ABSPATH', sys_get_temp_dir() . '/' );
    define( 'YS_CACHE_VERSION', '9.9.9-test' );
    define( 'WP_CACHE', true );

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': ' . var_export( $actual, true ) . ' (expected ' . var_export( $expected, true ) . ')' );
        }
    }

    /** WP-CLI 的替身：error() 與真的一樣結束指令（以例外代替）。 */
    final class WP_CLI {
        public static array $out = [];

        public static function line( string $text ): void {
            self::$out[] = $text;
        }
        public static function success( string $text ): void {
            self::$out[] = 'Success: ' . $text;
        }
        public static function warning( string $text ): void {
            self::$out[] = 'Warning: ' . $text;
        }
        public static function error( string $text ): void {
            self::$out[] = 'Error: ' . $text;
            throw new RuntimeException( 'wp-cli-exit' );
        }
    }
    function __( string $text, string $domain = '' ): string {
        return $text;
    }
    function is_multisite(): bool {
        return $GLOBALS['multisite'] ?? false;
    }
    function wp_json_encode( $value ): string {
        return json_encode( $value );
    }
}

namespace YangSheep\Cache {
    final class YSCache {
        public static function settings(): array {
            return $GLOBALS['settings'];
        }
        public static function knownSettings(): ?array {
            return ( $GLOBALS['unreadable'] ?? false ) ? null : $GLOBALS['settings'];
        }
        public static function purge( string $scope ): array {
            $GLOBALS['calls'][] = [ 'purge', $scope ];
            return $GLOBALS['purge_results'];
        }
        public static function purgePage( string $url ): array {
            $GLOBALS['calls'][] = [ 'purgePage', $url ];
            return $GLOBALS['page_results'][ $url ] ?? [ [ 'layer' => 'YS CACHE', 'status' => 'ok', 'message' => 'This page’s HTML cache was cleared.' ] ];
        }
    }
    final class YSCacheEarly {
        public static function wanted( array $settings ): bool {
            return ! empty( $settings['early'] ) && empty( $settings['edge'] );
        }
        public static function owned(): bool {
            return $GLOBALS['owned'] ?? true;
        }
        public static function active( array $settings ): bool {
            return $GLOBALS['active'] ?? true;
        }
        public static function directory(): string {
            return $GLOBALS['storage'];
        }
    }
    final class YSCacheEarlyStore {
        public static function stats( string $directory ): array {
            return [ 'entries' => 12, 'bytes' => 3456 ];
        }
    }
    final class YSCachePreload {
        public static function status(): array {
            $GLOBALS['calls'][] = [ 'status' ];
            return $GLOBALS['preload_status'];
        }
        public static function run(): bool {
            $GLOBALS['calls'][] = [ 'run' ];
            return $GLOBALS['ran'] ?? true;
        }
        public static function enqueueAll(): void {
            $GLOBALS['calls'][] = [ 'enqueueAll' ];
        }
        public static function persist(): void {
            $GLOBALS['calls'][] = [ 'persist' ];
        }
        public static function readState( string $directory ): array {
            return $GLOBALS['preload_state'] ?? [ 'full' => true, 'last_failure' => null ];
        }
        public static function trackingRendersServerEvents(): bool {
            return $GLOBALS['tracking'] ?? false;
        }
    }
    final class YSCacheCatchUp {
        public static function lateness( ?int $now = null ): array {
            return [ 'hooks' => [ 'ys_cache_preload' => 700 ], 'worst' => 700, 'threshold' => 600, 'late' => true, 'cron_disabled' => true, 'last' => null ];
        }
    }
    final class YSCacheClears {
        public static function recent(): array {
            return $GLOBALS['clears'] ?? [ [ 'reason' => 'manual' ], [ 'reason' => 'many' ] ];
        }
        public static function describe( array $clear ): string {
            return 'because: ' . $clear['reason'];
        }
    }
    final class YSCacheUpkeep {
        public static function status(): array {
            return $GLOBALS['upkeep'] ?? [ 'checked' => 1_800_000_000, 'opcache' => [ 'full' => true, 'used' => 134217728 ], 'object' => [] ];
        }
    }
}

namespace {
    require dirname( __DIR__ ) . '/src/YSCacheCli.php';
    use YangSheep\Cache\YSCacheCli as Cli;

    $GLOBALS['settings'] = [ 'enabled' => true, 'early' => true, 'preload' => true ];
    $GLOBALS['storage'] = '/store/early';
    $GLOBALS['preload_status'] = [
        'pending' => 4, 'last_run' => 1_800_000_000, 'full' => false, 'last_full' => null, 'notes' => [],
        'coverage' => [ 'checked' => 40, 'cached' => 38 ], 'learned' => 17, 'avg_ms' => 220,
    ];
    $GLOBALS['purge_results'] = [ [ 'layer' => 'YS CACHE', 'status' => 'ok', 'message' => 'HTML cache cleared.' ], [ 'layer' => 'CDN', 'status' => 'skipped', 'message' => 'Not set up.' ] ];
    $GLOBALS['page_results'] = [];
    $GLOBALS['calls'] = [];

    $run = static function ( string $method, array $args = [], array $assoc = [] ): array {
        WP_CLI::$out = [];
        $GLOBALS['calls'] = [];
        $failed = false;
        try {
            ( new Cli() )->$method( $args, $assoc );
        } catch ( RuntimeException $exit ) {
            $failed = $exit->getMessage() === 'wp-cli-exit';
            if ( ! $failed ) {
                throw $exit;
            }
        }
        return [ $failed, WP_CLI::$out ];
    };

    // status。
    [ $failed, $out ] = $run( 'status' );
    expect_same( false, $failed, 'status succeeds' );
    $lines = [];
    foreach ( $out as $line ) {
        [ $key, $value ] = explode( ': ', $line, 2 );
        $lines[ $key ] = $value;
    }
    expect_same( '9.9.9-test', $lines['version'], 'Version' );
    expect_same( [ 'yes', 'yes', 'yes' ], [ $lines['wp_cache'], $lines['dropin'], $lines['early'] ], 'WP_CACHE, our drop-in and the early cache' );
    expect_same( [ 'yes', '12', '3456' ], [ $lines['storage.available'], $lines['storage.entries'], $lines['storage.bytes'] ], 'Storage entries and size' );
    expect_same( [ '4', '1800000000', 'no', '-' ], [ $lines['preload.pending'], $lines['preload.last_run'], $lines['preload.full'], $lines['preload.last_full'] ], 'Preload fields are printed as they are, empty ones as a dash' );
    expect_same( [ '40', '38', '17', '220', '-' ], [ $lines['preload.coverage.checked'], $lines['preload.coverage.cached'], $lines['preload.learned'], $lines['preload.avg_ms'], $lines['preload.notes'] ], 'Fields the command does not know about still show up' );
    expect_same( [ '700', '600', 'yes', '-' ], [ $lines['jobs.overdue_seconds.ys_cache_preload'], $lines['jobs.threshold'], $lines['jobs.cron_disabled'], $lines['jobs.last_catch_up'] ], 'Job lateness' );
    expect_same( [ '1800000000', 'yes', '134217728', '-' ], [ $lines['upkeep.checked'], $lines['upkeep.opcache.full'], $lines['upkeep.opcache.used'], $lines['upkeep.object'] ], 'OPcache and the object cache' );
    expect_same( [ 'because: manual', 'because: many' ], [ $lines['whole_site_purges.0'] ?? null, $lines['whole_site_purges.1'] ?? null ], 'The latest whole-site purges and their reasons' );
    expect_same( [], array_filter( $out, static fn ( string $line ): bool => strpos( $line, 'Warning' ) === 0 ), 'No warning when the storage is fine' );

    // 讀不到設定：說出來，不照預設值回報「沒有啟用」或「預載沒有開」。只看預載的狀態時不需要設定。
    $GLOBALS['unreadable'] = true;
    foreach ( [ [ 'status', [] ], [ 'status', [ 'format' => 'json' ] ], [ 'preload', [] ], [ 'preload', [ 'all' => true ] ] ] as [ $command, $options ] ) {
        [ $failed, $out ] = $run( $command, [], $options );
        expect_same( [ true, 1, true ], [ $failed, count( $out ), str_contains( $out[0], 'could not be read from the database' ) ], 'The settings cannot be read: ' . $command . ' ' . json_encode( $options ) );
    }
    expect_same( false, $run( 'preload', [], [ 'status' => true ] )[0], 'The settings cannot be read: the preload status is still shown' );
    $GLOBALS['unreadable'] = false;

    // status --format=json。
    [ , $out ] = $run( 'status', [], [ 'format' => 'json' ] );
    expect_same( 1, count( $out ), 'One JSON document' );
    $json = json_decode( $out[0], true );
    expect_same( [ '9.9.9-test', 38, 220 ], [ $json['version'], $json['preload']['coverage']['cached'], $json['preload']['avg_ms'] ], 'JSON carries the same data' );
    expect_same( true, $json['storage']['available'] && $json['jobs']['cron_disabled'], 'JSON keeps real booleans' );
    expect_same( [ true, true, true, true ], [ str_contains( $out[0], '"overdue_seconds":{"ys_cache_preload":700}' ), str_contains( $out[0], '"notes":{}' ),
        str_contains( $out[0], '"opcache":{"full":true,"used":134217728}' ), str_contains( $out[0], '"object":{}' ) ], 'Lists keyed by name are JSON objects, also when empty' );
    foreach ( [ '["because: manual","because: many"]' => null, '[]' => [] ] as $expected => $clears ) {
        $GLOBALS['clears'] = $clears;
        [ , $out ] = $run( 'status', [], [ 'format' => 'json' ] );
        expect_same( true, str_contains( $out[0], '"whole_site_purges":' . $expected ), 'The whole-site purges are a JSON list: ' . $out[0] );
    }
    unset( $GLOBALS['clears'] );

    // 儲存區用不了：說出來，不讀預載。
    $GLOBALS['storage'] = '';
    [ $failed, $out ] = $run( 'status' );
    $text = implode( "\n", $out );
    expect_same( false, $failed, 'status still answers' );
    expect_same( true, strpos( $text, 'storage.available: no' ) !== false && strpos( $text, 'preload.available: no' ) !== false && strpos( $text, 'Warning: This command line cannot use the cache storage' ) !== false, 'The unusable storage is reported' );
    expect_same( [], $GLOBALS['calls'], 'The preload queue is not read' );
    [ $failed ] = $run( 'preload' );
    expect_same( [ true, [] ], [ $failed, $GLOBALS['calls'] ], 'preload refuses when this command line cannot use the storage' );
    [ $failed ] = $run( 'preload', [], [ 'all' => true ] );
    expect_same( [ true, [] ], [ $failed, $GLOBALS['calls'] ], 'preload --all refuses too, and writes nothing' );
    $GLOBALS['storage'] = '/store/early';

    // purge。
    [ $failed, $out ] = $run( 'purge' );
    expect_same( [ true, [] ], [ $failed, $GLOBALS['calls'] ], 'purge without arguments does nothing' );
    [ $failed, $out ] = $run( 'purge', [], [ 'all' => true ] );
    expect_same( [ false, [ [ 'purge', 'all' ] ] ], [ $failed, $GLOBALS['calls'] ], 'purge --all clears the whole cache' );
    expect_same( [ 'Whole site | YS CACHE | ok | HTML cache cleared.', 'Whole site | CDN | skipped | Not set up.', 'Success: Cache cleared.' ], $out, 'Every layer is printed' );
    [ $failed, $out ] = $run( 'purge', [ 'https://example.test/a/', 'https://example.test/b/' ] );
    expect_same( [ false, [ [ 'purgePage', 'https://example.test/a/' ], [ 'purgePage', 'https://example.test/b/' ] ] ], [ $failed, $GLOBALS['calls'] ], 'Each URL is purged' );
    $GLOBALS['page_results']['https://example.test/b/'] = [ [ 'layer' => 'YS CACHE', 'status' => 'error', 'message' => 'Enter a public page URL.' ] ];
    [ $failed, $out ] = $run( 'purge', [ 'https://example.test/a/', 'https://example.test/b/' ], [ 'all' => true ] );
    expect_same( [ [ 'purge', 'all' ], [ 'purgePage', 'https://example.test/a/' ], [ 'purgePage', 'https://example.test/b/' ] ], $GLOBALS['calls'], '--all and URLs together' );
    expect_same( [ true, 'Error: Some layers could not be cleared.' ], [ $failed, end( $out ) ], 'A failed layer ends with an error' );
    expect_same( true, in_array( 'https://example.test/b/ | YS CACHE | error | Enter a public page URL.', $out, true ), 'The failing layer is shown' );

    // preload。
    [ $failed, $out ] = $run( 'preload' );
    expect_same( [ false, [ [ 'run' ] ] ], [ $failed, $GLOBALS['calls'] ], 'preload runs one round' );
    [ $failed, $out ] = $run( 'preload', [], [ 'all' => true ] );
    expect_same( [ false, [ [ 'enqueueAll' ], [ 'persist' ] ] ], [ $failed, $GLOBALS['calls'] ], 'preload --all queues everything and writes the queue right away' );
    [ $failed, $out ] = $run( 'preload', [], [ 'status' => true ] );
    expect_same( [ false, [ [ 'status' ] ] ], [ $failed, $GLOBALS['calls'] ], 'preload --status only reads' );
    expect_same( true, in_array( 'preload.pending: 4', $out, true ) && ! in_array( 'version: 9.9.9-test', $out, true ), 'Only the preload part is shown' );
    $GLOBALS['settings']['preload'] = false;
    [ $failed ] = $run( 'preload' );
    expect_same( [ true, [] ], [ $failed, $GLOBALS['calls'] ], 'Preload turned off' );
    $GLOBALS['settings'] = [ 'enabled' => true, 'early' => false, 'preload' => true ];
    [ $failed, $out ] = $run( 'preload' );
    expect_same( [ true, [], true ], [ $failed, $GLOBALS['calls'], str_contains( end( $out ), 'Turn it on' ) ], 'Preload without the early cache' );
    // 提前快取開著卻本來就不用（CDN 快取 HTML 等）：不叫使用者再開一次。
    $GLOBALS['settings'] = [ 'enabled' => true, 'early' => true, 'edge' => true, 'preload' => true ];
    [ $failed, $out ] = $run( 'preload' );
    expect_same( [ true, [], false, true ], [ $failed, $GLOBALS['calls'], str_contains( end( $out ), 'Turn it on' ), str_contains( end( $out ), 'CDN layer caches HTML' ) ],
        'The early cache is on but not used: explain why instead of asking to turn it on' );
    // 多站台：提前快取不會運作（drop-in 在多站台直接結束），說明條件，不要怪 advanced-cache.php。
    $GLOBALS['settings'] = [ 'enabled' => true, 'early' => true, 'preload' => true ];
    $GLOBALS['multisite'] = true;
    $GLOBALS['owned'] = false;
    [ $failed, $out ] = $run( 'preload' );
    expect_same( [ true, [], true, false ], [ $failed, $GLOBALS['calls'], str_contains( end( $out ), 'a single-site installation' ), str_contains( end( $out ), 'advanced-cache.php is not' ) ],
        'Multisite: the early cache does not run there' );
    $GLOBALS['multisite'] = false;
    // 提前快取沒在運作：說明原因，什麼都不做（run() 會直接結束、persist() 寫不進去）。
    $GLOBALS['active'] = false;
    $GLOBALS['owned'] = false;
    foreach ( [ [], [ 'all' => true ] ] as $options ) {
        [ $failed, $out ] = $run( 'preload', [], $options );
        expect_same( [ true, [] ], [ $failed, $GLOBALS['calls'] ], 'Nothing happens while the early cache is not running' . ( $options ? ' (--all)' : '' ) );
    }
    // WP_CACHE 在這個測試一開始就定義了：原因是 drop-in。
    expect_same( true, str_contains( end( $out ), 'advanced-cache.php is not the YS CACHE file' ), 'The drop-in is named as the reason' );
    $GLOBALS['owned'] = true;
    [ , $out ] = $run( 'preload' );
    expect_same( true, str_contains( end( $out ), 'may not use HTTPS' ), 'HTTPS or the storage folder is named as the reason' );
    $GLOBALS['active'] = true;
    // 這一輪沒有開始：另一輪正在跑，或因 PixelYourSite 暫停。
    $GLOBALS['ran'] = false;
    [ $failed, $out ] = $run( 'preload' );
    expect_same( [ true, [ [ 'run' ] ], true ], [ $failed, $GLOBALS['calls'], str_contains( end( $out ), 'Another preload round is running' ) ], 'A round that did not start is an error' );
    $GLOBALS['tracking'] = true;
    [ $failed, $out ] = $run( 'preload' );
    expect_same( [ true, true ], [ $failed, str_contains( end( $out ), 'Preload is paused: PixelYourSite' ) ], 'A paused preload is explained' );
    // PixelYourSite 的伺服器事件已經關掉，佇列檔還留著上次的暫停紀錄（下一輪跑完才清掉）：另一輪正在跑時照實說。
    $GLOBALS['tracking'] = false;
    $GLOBALS['preload_state'] = [ 'full' => false, 'last_failure' => [ 'reason' => 'pixelyoursite' ] ];
    [ $failed, $out ] = $run( 'preload' );
    expect_same( [ true, true, false ], [ $failed, str_contains( end( $out ), 'Another preload round is running' ), str_contains( end( $out ), 'paused' ) ],
        'An old pause record does not hide another running round' );
    $GLOBALS['ran'] = true;
    // --all 的佇列沒寫進儲存區。
    [ $failed, $out ] = $run( 'preload', [], [ 'all' => true ] );
    expect_same( [ true, [ [ 'enqueueAll' ], [ 'persist' ] ], true ], [ $failed, $GLOBALS['calls'], str_contains( end( $out ), 'could not be saved' ) ], 'An unsaved queue is an error' );
    unset( $GLOBALS['preload_state'] );

    // 登記。
    $main = (string) file_get_contents( dirname( __DIR__ ) . '/ys-cache.php' );
    expect_same( 1, preg_match( "/if \( defined\( 'WP_CLI' \) && WP_CLI \) \{\s*\\\\WP_CLI::add_command\( 'ys-cache', [^\n]*YSCacheCli::class \);\s*\}/", $main ), 'Registered only with WP_CLI' );

    echo "WP-CLI tests passed.\n";
}
