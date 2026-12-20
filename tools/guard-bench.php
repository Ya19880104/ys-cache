<?php
/**
 * 量 DoS 防護（觀察模式）對每個請求增加的時間（設計 7.2、7.3 節）。
 *
 * 在暫存的防護資料夾裡，以真的 YSCacheEarlyGuard 連續處理模擬的請求，印出各情境的百分位數（微秒），以及和設計目標的比較：
 * - off：沒有開啟。讀取器只看有沒有 config.json。
 * - quiet：觀察中，還有很多空的工作程序。
 * - near：只剩一個空的工作程序（其他槽位都有人持有）。多問一次 PHP-FPM，並判斷要不要拍快照（60 秒內已經拍過）。
 * - snapshot：同 near，而且每個請求都拍快照。實際上每 60 秒最多一次。
 * admit 是交給 WordPress 之前的部分，其中 guard 是紀錄裡的 gu 欄（不含快照）；flush 是請求結束後寫紀錄與計數的部分，訪客多半已經收到頁面。
 *
 * 命令列沒有 PHP-FPM，狀態是寫死的 8 個工作程序：fpm_get_status() 本身的時間不在裡面。命令列通常也沒有 OPcache，所以載入檔案的時間另外印一行，
 * 不算進每個請求。
 *
 * 用法：
 *   php tools/guard-bench.php                     在系統的暫存目錄量，每個情境 2000 個請求
 *   php tools/guard-bench.php --dir=<資料夾>       改在這個資料夾裡量：要和正式的防護資料夾在同一種磁碟（例如 tmpfs）才有參考價值
 *   php tools/guard-bench.php --requests=<次數>
 * 只在指定的資料夾建立一個自己的子資料夾，結束時刪除；不讀也不寫網站真正的防護資料夾。
 * 結束碼：0 都在目標之內；1 有超過的；2 無法執行。
 */

namespace YangSheep\Cache\Tools;

use YangSheep\Cache\YSCacheEarlyGuard;

if ( PHP_SAPI !== 'cli' ) {
    echo "guard-bench: run this tool with the command-line PHP (php)\n";
    exit( 2 );
}

final class YSCacheGuardBench {
    /** 設計 7.3 節的目標：[ 情境, 項目, 百分位數, 微秒 ]。 */
    private const TARGETS = [
        [ 'quiet', 'guard', 50, 100 ], [ 'quiet', 'guard', 99, 200 ], [ 'near', 'guard', 99, 200 ], [ 'quiet', 'flush', 99, 300 ], [ 'near', 'flush', 99, 300 ],
        [ 'snapshot', 'snapshot', 99, 20000 ],
    ];
    private const WORKERS = 8;

    private string $dir;

    public function __construct( private string $root, private int $requests ) {
        $this->dir = $root . '/store-guard';
    }

    /** @return array<string,array<string,float[]>> 情境 → 項目 → 每個請求的微秒 */
    public function run(): array {
        $results = [];
        $file = $this->dir . '/config.json';
        for ( $index = 0; $index < $this->requests; $index++ ) {
            $clock = hrtime( true );
            @is_file( $file );
            $results['off']['admit'][] = ( hrtime( true ) - $clock ) / 1000;
        }
        $this->writeConfig();
        foreach ( [ 'quiet' => 1, 'near' => self::WORKERS - 2, 'snapshot' => self::WORKERS - 2 ] as $scenario => $busy ) {
            $others = $this->occupy( $busy );
            // 先熱身，不計入：建立子資料夾與各個檔案。
            for ( $index = -50; $index < $this->requests; $index++ ) {
                $this->prepare( $index, $scenario === 'snapshot' );
                $clock = hrtime( true );
                YSCacheEarlyGuard::admit( $this->dir, $index % 3 === 0 ? 'cookie' : 'query', null, [ 'host' => 'store.example.test', 'home_path' => '/' ] );
                $admit = hrtime( true ) - $clock;
                $record = self::state( 'record' )->getValue();
                $clock = hrtime( true );
                YSCacheEarlyGuard::flush();
                $flush = hrtime( true ) - $clock;
                self::state( 'held' )->setValue( null, [] );
                if ( $index >= 0 ) {
                    foreach ( [ 'admit' => $admit / 1000, 'guard' => $record['gu'], 'snapshot' => $record['sx'], 'flush' => $flush / 1000 ] as $item => $time ) {
                        $results[ $scenario ][ $item ][] = $time;
                    }
                }
            }
            array_map( 'fclose', $others );
        }
        return $results;
    }

    /** 印出結果；回傳超過目標的項數。 */
    public function report( array $results ): int {
        printf( "%-9s %-9s %9s %9s %9s %9s   microseconds, %d requests each\n", '', '', 'p50', 'p95', 'p99', 'max', $this->requests );
        foreach ( $results as $scenario => $items ) {
            foreach ( $items as $item => $times ) {
                if ( max( $times ) > 0 ) {
                    printf( "%-9s %-9s %9.1f %9.1f %9.1f %9.1f\n", $scenario, $item, self::percentile( $times, 50 ), self::percentile( $times, 95 ), self::percentile( $times, 99 ), max( $times ) );
                }
            }
        }
        $missed = 0;
        foreach ( self::TARGETS as [ $scenario, $item, $share, $target ] ) {
            $value = self::percentile( $results[ $scenario ][ $item ], $share );
            $missed += $value < $target ? 0 : 1;
            printf( "%s %s p%d: %.1f, target below %d: %s\n", $scenario, $item, $share, $value, $target, $value < $target ? 'ok' : 'TOO SLOW' );
        }
        $bytes = array_sum( array_map( 'filesize', array_filter( glob( $this->dir . '/{.info/*,*/*,*}', GLOB_BRACE ), 'is_file' ) ) );
        printf( "guard folder: %.1f MB\n", $bytes / 1048576 );
        return $missed;
    }

    /** 一般 WooCommerce 商店的常見請求：帶 WooCommerce 的 session、廣告參數與像素的 cookie。 */
    private function prepare( int $index, bool $snapshot ): void {
        $_SERVER = [
            'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/product/' . rawurlencode( '手工皂' ) . '-' . $index % 40 . '/?attribute_pa_size=100g&campaign_id=12&x=' . $index, 'SCRIPT_NAME' => '/index.php',
            'HTTP_HOST' => 'store.example.test', 'REMOTE_ADDR' => '203.0.113.' . $index % 250, 'REQUEST_TIME_FLOAT' => microtime( true ), 'HTTP_ACCEPT' => 'text/html,*/*;q=0.8',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Safari Line/14.19.1',
            'HTTP_REFERER' => 'https://store.example.test/shop/', 'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];
        $hash = hash_hmac( 'md5', 't_customer|1' . str_repeat( '9', 9 ) . '|1' . str_repeat( '8', 9 ), 'wrong key' );
        $_COOKIE = [ 'wp_woocommerce_session_fixture' => 't_customer||1999999999||1888888888||' . $hash, 'woocommerce_items_in_cart' => '1', 'pys_session_limit' => 'true', '_fbp' => 'fb.1.1.1', '_ga' => 'GA1.1.1.1' ];
        $_GET = [ 'attribute_pa_size' => '100g', 'campaign_id' => '12', 'x' => (string) $index ];
        $_POST = [];
        self::state( 'judged' )->setValue( null, false );
        if ( $snapshot ) {
            @unlink( $this->dir . '/incident.last' );
        }
    }

    /** 佔住前面幾格槽位，模擬同時在跑的其他請求，並放好它們的摘要。 */
    private function occupy( int $count ): array {
        $handles = [];
        foreach ( [ 'slots', '.info' ] as $folder ) {
            is_dir( $this->dir . '/' . $folder ) || mkdir( $this->dir . '/' . $folder, 0700 );
        }
        for ( $slot = 0; $slot < $count; $slot++ ) {
            $handles[ $slot ] = fopen( $this->dir . '/slots/g' . $slot, 'c' );
            if ( ! flock( $handles[ $slot ], LOCK_EX | LOCK_NB ) ) {
                throw new \RuntimeException( 'The file system does not support file locks.' );
            }
            $holder = [ 't' => (int) floor( microtime( true ) * 1000 ), 'pid' => 100 + $slot, 'c' => 'tele', 'fl' => '-', 'r' => 'entry', 'm' => 'POST', 'pk' => 'rest', 'lp' => '/wp-json/pys/v1/events',
                'src' => 'aaaaaaaa', 'st' => 'pub', 'ua' => 'mobile' ];
            file_put_contents( $this->dir . '/.info/g' . $slot, implode( "\t", array_replace( array_flip( YSCacheEarlyGuard::INFO_COLUMNS ), $holder ) ) . "\n" );
        }
        return $handles;
    }

    private function writeConfig(): void {
        $body = (string) json_encode( [ 'v' => 1, 'mode' => 'observe', 'workers' => self::WORKERS, 'workers_src' => 'manual', 'secret' => str_repeat( '0f', 32 ),
            'woo_cookie' => 'wp_woocommerce_session_fixture', 'woo_handler' => 'WC_Session_Handler', 'paths' => [ [ 'product', 'product/' ], [ 'checkout', 'checkout/' ], [ 'cart', 'cart/' ] ] ], JSON_UNESCAPED_SLASHES );
        file_put_contents( $this->dir . '/config.json', substr( $body, 0, -1 ) . ',"hash":"' . hash( 'sha256', $body ) . '"}' );
        chmod( $this->dir . '/config.json', 0600 );
        if ( YSCacheEarlyGuard::readConfig( $this->dir ) === null ) {
            throw new \RuntimeException( 'The guard does not accept the settings file in ' . $this->dir . '.' );
        }
        self::state( 'fpm' )->setValue( null, static function (): array {
            $process = static fn ( int $index ): array => [ 'pid' => 100 + $index, 'state' => 'Running', 'start time' => 1, 'requests' => 10, 'request duration' => 900000, 'request method' => 'POST',
                'request uri' => '/wp-json/pys/v1/events', 'query string' => '', 'script' => ABSPATH . 'index.php', 'last request cpu' => 0, 'last request memory' => 0 ];
            return [ 'pool' => 'www', 'process manager' => 'ondemand', 'start time' => 1, 'accepted conn' => 9999, 'listen queue' => 0, 'max listen queue' => 3, 'listen queue len' => 511, 'idle processes' => 1,
                'active processes' => self::WORKERS - 1, 'total processes' => self::WORKERS, 'max active processes' => self::WORKERS, 'max children reached' => 2, 'slow requests' => 0,
                'procs' => array_map( $process, range( 0, self::WORKERS - 1 ) ) ];
        } );
    }

    private static function percentile( array $times, int $share ): float {
        sort( $times );
        return (float) $times[ (int) ceil( count( $times ) * $share / 100 ) - 1 ];
    }

    private static function state( string $name ): \ReflectionProperty {
        return new \ReflectionProperty( YSCacheEarlyGuard::class, $name );
    }
}

$options = getopt( '', [ 'dir:', 'requests:' ] );
$base = rtrim( str_replace( '\\', '/', (string) ( $options['dir'] ?? sys_get_temp_dir() ) ), '/' );
$root = $base . '/ys-cache-guard-bench-' . bin2hex( random_bytes( 6 ) );
if ( ! is_dir( $base ) || ! @mkdir( $root . '/store-guard', 0700, true ) ) {
    fwrite( STDERR, "guard-bench: cannot create a folder in $base\n" );
    exit( 2 );
}
define( 'ABSPATH', $root . '/public/' );
$code = 2;
try {
    $clock = hrtime( true );
    foreach ( [ 'YSCacheEarlyStore', 'YSCacheEarlyRequest', 'YSCacheEarlyGuard' ] as $class ) {
        require dirname( __DIR__ ) . '/src/' . $class . '.php';
    }
    printf( "PHP %s, %s, OPcache %s\nloading the files: %.1f ms (once)\n", PHP_VERSION, PHP_OS, filter_var( ini_get( 'opcache.enable_cli' ), FILTER_VALIDATE_BOOLEAN ) ? 'on' : 'off',
        ( hrtime( true ) - $clock ) / 1000000 );
    $bench = new YSCacheGuardBench( $root, max( 100, (int) ( $options['requests'] ?? 2000 ) ) );
    $code = $bench->report( $bench->run() ) === 0 ? 0 : 1;
    $error = $root . '/store-guard/guard-error.json';
    if ( is_file( $error ) ) {
        fwrite( STDERR, 'guard-bench: ' . file_get_contents( $error ) . "\n" );
        $code = 2;
    }
} catch ( \Throwable $failure ) {
    fwrite( STDERR, 'guard-bench: ' . $failure->getMessage() . "\n" );
} finally {
    foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
        $entry->isDir() ? @rmdir( $entry->getPathname() ) : @unlink( $entry->getPathname() );
    }
    @rmdir( $root );
}
exit( $code );
