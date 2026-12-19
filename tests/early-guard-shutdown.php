<?php
// DoS 防護在請求結束時的順序（YSCacheEarlyGuard::outerShutdown()、flush()，設計 3.6 節）。防護在 WordPress 載入前就註冊 shutdown 函式，
// 比 WordPress 的 shutdown_action_hook() 早；真正寫紀錄的 flush() 要排在最後，才量得到外掛在 shutdown 做的事（PixelYourSite 呼叫外部
// API、WooCommerce 存 session），而且它不論發生什麼事，都不能讓那些工作少做。
// 每一種結束方式都開一個真的 PHP 程序（這個檔案以 --child 執行）：正常結束、exit、沒接住的例外、記憶體用盡、逾時、shutdown 裡 exit、
// 寫紀錄時出錯、快沒有記憶體、被強制結束。槽位的鎖要保留到程序結束，結束後一定釋放。

use YangSheep\Cache\YSCacheEarlyGuard as Guard;

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

function expect_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
    }
}

/** 這個槽位檔現在有沒有人持有。 */
function slot_free( string $file ): bool {
    $handle = fopen( $file, 'c' );
    $free = flock( $handle, LOCK_EX | LOCK_NB );
    fclose( $handle );
    return $free;
}

if ( ( $argv[1] ?? '' ) === '--child' ) {
    [ , , $scenario, $dir, $events ] = $argv;
    define( 'ABSPATH', dirname( $dir ) . '/public/' );
    require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
    require dirname( __DIR__ ) . '/src/YSCacheEarlyRequest.php';
    require dirname( __DIR__ ) . '/src/YSCacheEarlyGuard.php';
    $note = static function ( string $event ) use ( $events ): void {
        file_put_contents( $events, $event . "\n", FILE_APPEND );
    };
    $_SERVER = array_merge( $_SERVER, [ 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/?x=1', 'REMOTE_ADDR' => '198.51.100.7', 'REQUEST_TIME_FLOAT' => microtime( true ) ] );
    // advanced-cache.php（讀取器在命令列不會呼叫防護，這裡直接呼叫）。
    Guard::admit( $dir, 'query', null, [ 'directory' => dirname( $dir ) . '/store/early', 'host' => 'www.example.com', 'home_path' => '/' ] );
    // wp-settings.php 註冊的 shutdown_action_hook()：外掛在這裡存 session、呼叫外部 API。
    register_shutdown_function( static function () use ( $scenario, $dir, $note ): void {
        $note( 'save_data' );
        $note( is_file( $dir . '/log-0.tsv' ) ? 'already logged' : 'not logged yet' );
        $note( slot_free( $dir . '/slots/g0' ) ? 'slot released' : 'slot held' );
        usleep( 300000 );
        if ( $scenario === 'exit in shutdown' ) {
            exit;
        }
        if ( $scenario === 'failing flush' ) {
            ( new ReflectionProperty( Guard::class, 'clock' ) )->setValue( null, static function (): float {
                throw new LogicException( 'the clock broke' );
            } );
        }
        $note( 'shutdown done' );
        if ( $scenario === 'no memory left' ) {
            // 已經取得的區塊用到剩不到 1 MB，上限降到那裡：拿不到新的區塊。
            $GLOBALS['filler'] = [];
            while ( memory_get_usage( true ) - memory_get_usage() >= 1048576 ) {
                $GLOBALS['filler'][] = str_repeat( 'x', 100000 );
            }
            ini_set( 'memory_limit', (string) memory_get_usage( true ) );
        }
    } );
    switch ( $scenario ) {
        case 'exit':
            exit;
        case 'exception':
            throw new RuntimeException( 'not caught' );
        case 'memory exhausted':
            $values = [];
            while ( true ) {
                $values[] = str_repeat( 'x', 1048576 );
            }
        case 'timeout':
            set_time_limit( 1 );
            while ( true ) {
                hash( 'sha256', 'busy' );
            }
        case 'killed':
            $note( 'running' );
            sleep( 60 );
    }
    echo 'page';
    return;
}

$root = str_replace( '\\', '/', sys_get_temp_dir() ) . '/ys-cache-early-guard-shutdown-' . bin2hex( random_bytes( 6 ) );
$dir = $root . '/store-guard';
$events = $root . '/events.txt';
mkdir( $dir, 0700, true );
$body = (string) json_encode( [ 'v' => 1, 'mode' => 'observe', 'workers' => 8, 'secret' => str_repeat( '0f', 32 ) ] );
file_put_contents( $dir . '/config.json', substr( $body, 0, -1 ) . ',"hash":"' . hash( 'sha256', $body ) . '"}' );
chmod( $dir . '/config.json', 0600 );

/** 以另一個程序跑一個情境：[ 結束碼, 標準輸出, 錯誤輸出, 事件 ]。 */
$start = static function ( string $scenario, string $disabled = '' ) use ( $dir, $events ) {
    foreach ( array_merge( [ $events ], glob( $dir . '/*.tsv' ), glob( $dir . '/guard-error.json' ), glob( $dir . '/.info/*' ) ) as $file ) {
        @unlink( $file );
    }
    $process = proc_open( [ PHP_BINARY, '-d', 'memory_limit=64M', '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'disable_functions=' . $disabled, __FILE__, '--child', $scenario, $dir, $events ],
        [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
    if ( ! is_resource( $process ) ) {
        throw new RuntimeException( 'Could not start a PHP process.' );
    }
    return [ $process, $pipes ];
};
$run = static function ( string $scenario, string $disabled = '' ) use ( $start, $events ): array {
    [ $process, $pipes ] = $start( $scenario, $disabled );
    $output = stream_get_contents( $pipes[1] );
    $errors = stream_get_contents( $pipes[2] );
    return [ proc_close( $process ), $output, $errors, file( $events, FILE_IGNORE_NEW_LINES ) ];
};
/** 紀錄的最後一行；沒有時是 null。 */
$logged = static function () use ( $dir ): ?array {
    $lines = is_file( $dir . '/log-0.tsv' ) ? file( $dir . '/log-0.tsv', FILE_IGNORE_NEW_LINES ) : [];
    expect_same( true, count( $lines ) <= 1, 'One request writes one line' );
    return $lines === [] ? null : array_combine( Guard::LOG_COLUMNS, explode( "\t", $lines[0] ) );
};

define( 'ABSPATH', $root . '/public/' );
require dirname( __DIR__ ) . '/src/YSCacheEarlyGuard.php';
try {
    $complete = [ 'save_data', 'not logged yet', 'slot held', 'shutdown done' ];
    // 不論頁面怎麼結束，flush() 都排在外掛的 shutdown 之後，耗時包含那 300 毫秒，槽位到那時候都還在。
    foreach ( [
        'normal'           => [ 0, 'page', '' ],
        'exit'             => [ 0, '', '' ],
        'exception'        => [ 255, '', 'not caught' ],
        'memory exhausted' => [ 255, '', 'Allowed memory size' ],
        'timeout'          => [ 255, '', 'Maximum execution time' ],
    ] as $scenario => [ $code, $output, $error ] ) {
        [ $actualCode, $actualOutput, $actualError, $happened ] = $run( $scenario );
        expect_same( [ $code, $output, $error === '' ? '' : true, $complete ], [ $actualCode, $actualOutput, $error === '' ? $actualError : str_contains( $actualError, $error ), $happened ], 'Finish the page as before: ' . $scenario );
        $row = $logged();
        expect_same( [ 'anon', 'query', '0', 'admit' ], [ $row['c'], $row['r'], $row['g'], $row['k'] ], 'Log the request last: ' . $scenario );
        expect_same( true, (int) $row['d'] >= 300, 'The time includes the work of the plugins at shutdown: ' . $scenario );
        expect_same( 1, preg_match( '~\nend\t\d+\n\z~', (string) file_get_contents( $dir . '/.info/g0' ) ), 'Mark the holder as finished: ' . $scenario );
        expect_same( [ true, false ], [ slot_free( $dir . '/slots/g0' ), is_file( $dir . '/guard-error.json' ) ], 'The slot is free after the process ends: ' . $scenario );
    }
    // 外掛在 shutdown 裡 exit：PHP 不再執行後面的 shutdown 函式，這個請求沒有紀錄，但槽位照樣釋放。
    expect_same( [ 0, 'page', '', [ 'save_data', 'not logged yet', 'slot held' ] ], $run( 'exit in shutdown' ), 'A plugin may exit at shutdown' );
    expect_same( [ null, false, true ], [ $logged(), str_contains( (string) file_get_contents( $dir . '/.info/g0' ), "\nend" ), slot_free( $dir . '/slots/g0' ) ], 'Without flush() the slot is still released' );
    // 寫計數時出錯（紀錄那一行已經寫好）：外掛的工作已經做完，頁面沒有任何錯誤輸出。
    expect_same( [ 0, 'page', '', $complete ], $run( 'failing flush' ), 'A failure while logging does not show' );
    expect_same( [ 'query', 'the clock broke' ], [ $logged()['r'], json_decode( (string) file_get_contents( $dir . '/guard-error.json' ), true )['message'] ], 'Note the failure while logging' );
    // 快沒有記憶體：不寫紀錄，也不會再引發一次記憶體用盡。
    expect_same( [ 0, 'page', '', $complete ], $run( 'no memory left' ), 'Skip the log without memory' );
    expect_same( [ null, false, true ], [ $logged(), is_file( $dir . '/guard-error.json' ), slot_free( $dir . '/slots/g0' ) ], 'No log and no failure without memory' );
    // 主機停用的函式（disable_functions）：照樣記錄，缺的數字是 0，頁面上與 guard-error.json 都沒有錯誤。
    foreach ( [ 'getmypid', 'memory_get_usage', 'ini_get', 'memory_get_peak_usage', 'getrusage', 'disk_free_space', 'getmypid,memory_get_usage,memory_get_peak_usage,ini_get,getrusage,disk_free_space' ] as $disabled ) {
        expect_same( [ 0, 'page', '', $complete ], $run( 'normal', $disabled ), 'Finish the page without ' . $disabled );
        $row = $logged();
        expect_same( [ 'query', false ], [ $row['r'] ?? null, is_file( $dir . '/guard-error.json' ) ], 'Log the request without ' . $disabled );
        expect_same( [ str_contains( $disabled, 'getmypid' ), str_contains( $disabled, 'peak' ) ], [ explode( "\t", (string) file_get_contents( $dir . '/.info/g0' ) )[1] === '0', $row['mb'] === '0' ], 'A missing number is 0 without ' . $disabled );
    }
    // 被強制結束：什麼都沒寫，槽位由作業系統釋放，下一個請求拿到同一格。
    [ $process, $pipes ] = $start( 'killed' );
    for ( $try = 0; $try < 100 && ! is_file( $events ); $try++ ) {
        usleep( 50000 );
    }
    expect_same( [ true, false ], [ is_file( $events ), slot_free( $dir . '/slots/g0' ) ], 'The request runs and holds its slot' );
    proc_terminate( $process, 9 );
    foreach ( $pipes as $pipe ) {
        fclose( $pipe );
    }
    proc_close( $process );
    expect_same( [ true, null ], [ slot_free( $dir . '/slots/g0' ), $logged() ], 'A killed process releases its slot' );
    $run( 'normal' );
    expect_same( [ '0', [ '.', '..', 'g0' ] ], [ $logged()['g'], scandir( $dir . '/slots' ) ], 'The next request uses the same slot' );
} finally {
    foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
        $entry->isDir() ? @rmdir( $entry->getPathname() ) : @unlink( $entry->getPathname() );
    }
    @rmdir( $root );
}
expect_same( false, is_dir( $root ), 'Clean up' );
echo "Early guard shutdown checks passed.\n";
