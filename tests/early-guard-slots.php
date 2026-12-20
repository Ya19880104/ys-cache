<?php
// DoS 防護的槽位在真的多個程序之間的行為（YSCacheEarlyGuard，設計 3.4、7.2 節）。這裡確認：
// - 同時處理中的請求各拿一格，索引由小到大；結束或被強制結束的那一格給下一個請求用。槽位鎖著時，別的程序照樣讀得到持有者摘要：快照列出
//   每個正在跑的請求。POSIX 上外掛執行的外部程式不會繼承鎖。
// - 一群工作程序搶著拿槽位時：同一格同一時間只有一個程序；索引不會比同時處理的請求數多；紀錄一行都不少、也不會交錯，紀錄檔只輪替一次；
//   每小時計數（不上鎖，靠槽位保證只有一個程序寫）一筆都不差；快照只拍一份。
// - 槽位全滿時，大家共用的計數檔不會寫壞。
// 子程序就是這個檔案（--hold、--crowd）。同一個程序接著處理下一個請求時，把防護的狀態清掉，與 PHP-FPM 的工作程序相同。

use YangSheep\Cache\YSCacheEarlyGuard as Guard;

if ( PHP_SAPI !== 'cli' ) {
    exit;
}
if ( ! function_exists( 'proc_open' ) ) {
    echo "Early guard slot checks skipped (proc_open unavailable).\n";
    exit( 0 );
}

function expect_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
    }
}

function guard_property( string $name ): ReflectionProperty {
    return new ReflectionProperty( Guard::class, $name );
}

/** 處理一個請求到 WordPress 載入前為止，回傳拿到的槽位。 */
function begin_request( string $dir, string $uri ): int {
    $_SERVER = [ 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri, 'REMOTE_ADDR' => '198.51.100.7', 'SCRIPT_NAME' => '/index.php', 'REQUEST_TIME_FLOAT' => microtime( true ) ];
    guard_property( 'judged' )->setValue( null, false );
    Guard::admit( $dir, 'query', null, [ 'host' => 'www.example.com', 'home_path' => '/' ] );
    return guard_property( 'record' )->getValue()['slot'];
}

/** 請求結束：寫紀錄，再由 PHP 關閉槽位檔。 */
function end_request(): void {
    Guard::flush();
    guard_property( 'held' )->setValue( null, [] );
}

define( 'YS_TEST_ROOT', $argv[2] ?? str_replace( '\\', '/', sys_get_temp_dir() ) . '/ys-cache-early-guard-slots-' . bin2hex( random_bytes( 6 ) ) );
define( 'ABSPATH', YS_TEST_ROOT . '/public/' );
foreach ( [ 'YSCacheEarlyStore', 'YSCacheEarlyRequest', 'YSCacheEarlyGuard' ] as $class ) {
    require dirname( __DIR__ ) . '/src/' . $class . '.php';
}
$dir = YS_TEST_ROOT . '/store-guard';

if ( ( $argv[1] ?? '' ) === '--hold' ) {
    // 拿到槽位後回報，等父程序的指示：finish 正常結束；spawn 先執行一個還會跑一陣子的外部程式，再結束。
    echo begin_request( $dir, $argv[3] ), "\n";
    if ( trim( (string) fgets( STDIN ) ) === 'spawn' ) {
        $child = proc_open( [ 'sleep', '20' ], [ 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ], $pipes );
        echo proc_get_status( $child )['pid'], "\n";
    }
    end_request();
    // 不等外部程式跑完。
    exit;
}
if ( ( $argv[1] ?? '' ) === '--crowd' ) {
    // 大家都啟動之後一起開始。
    fgets( STDIN );
    $highest = -1;
    for ( $index = 0; $index < (int) $argv[3]; $index++ ) {
        $slot = begin_request( $dir, '/crowd/?x=' . $index );
        $highest = max( $highest, $slot );
        // 以另一個檔案再確認一次：拿到同一格的兩個程序不會同時在這裡。
        $inside = fopen( YS_TEST_ROOT . '/inside-' . $slot, 'c' );
        if ( $slot >= 0 && ! flock( $inside, LOCK_EX | LOCK_NB ) ) {
            echo "shared slot $slot\n";
        }
        usleep( random_int( 0, 2000 ) );
        fclose( $inside );
        end_request();
    }
    echo $highest, "\n";
    exit;
}

/** 防護資料夾從頭開始。 */
$prepare = static function ( int $workers ) use ( $dir ): void {
    foreach ( is_dir( $dir ) ? new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) : [] as $entry ) {
        $entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
    }
    is_dir( $dir ) || mkdir( $dir, 0700, true );
    $body = (string) json_encode( [ 'v' => 1, 'mode' => 'observe', 'workers' => $workers, 'secret' => str_repeat( '0f', 32 ) ] );
    file_put_contents( $dir . '/config.json', substr( $body, 0, -1 ) . ',"hash":"' . hash( 'sha256', $body ) . '"}' );
    chmod( $dir . '/config.json', 0600 );
};
$running = [];
/** 執行這個檔案的另一個程序：[ 程序, 管線 ]。 */
$start = static function ( string ...$arguments ) use ( &$running ): array {
    $process = proc_open( [ PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', __FILE__, $arguments[0], YS_TEST_ROOT, $arguments[1] ], [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], [ 'pipe', 'w' ] ], $pipes );
    if ( ! is_resource( $process ) ) {
        throw new RuntimeException( 'Could not start a PHP process.' );
    }
    $running[] = $process;
    return [ $process, $pipes ];
};
/** 給程序一個指示（空字串是不必），等它結束，回傳其餘的輸出。 */
$finish = static function ( array $child, string $command = '' ): string {
    [ $process, $pipes ] = $child;
    if ( $command !== '' ) {
        fwrite( $pipes[0], $command . "\n" );
    }
    fclose( $pipes[0] );
    $output = stream_get_contents( $pipes[1] );
    expect_same( [ '', 0 ], [ stream_get_contents( $pipes[2] ), proc_close( $process ) ], 'The process ends without an error' );
    return (string) $output;
};
/** 一群工作程序各處理 $requests 個請求，回傳每個程序的輸出。 */
$crowd = static function ( int $processes, int $requests ) use ( $start, $finish ): array {
    $children = [];
    for ( $index = 0; $index < $processes; $index++ ) {
        $children[] = $start( '--crowd', (string) $requests );
    }
    foreach ( $children as [ , $pipes ] ) {
        fwrite( $pipes[0], "start\n" );
    }
    return array_map( static fn ( array $child ): string => trim( $finish( $child ) ), $children );
};
/** 紀錄檔的每一行，欄位數都要對。 */
$rows = static function ( string ...$names ) use ( $dir ): array {
    $rows = [];
    foreach ( $names as $name ) {
        foreach ( file( $dir . '/' . $name, FILE_IGNORE_NEW_LINES ) as $line ) {
            $values = explode( "\t", $line );
            expect_same( count( Guard::LOG_COLUMNS ), count( $values ), 'A whole line in ' . $name . ': ' . $line );
            $rows[] = array_combine( Guard::LOG_COLUMNS, $values );
        }
    }
    return $rows;
};
/** 計數檔裡各種決定的次數。 */
$counted = static function ( string $pattern ) use ( $dir ): int {
    $sum = 0;
    foreach ( glob( $dir . '/cnt/' . $pattern ) as $file ) {
        $data = json_decode( (string) file_get_contents( $file ), true );
        $count = array_sum( array_column( $data['n'], 0 ) );
        expect_same( [ $count, $count ], [ array_sum( $data['d'] ), array_sum( $data['gu'] ) ], 'The histograms match the counts: ' . basename( $file ) );
        $sum += $count;
    }
    return $sum;
};

mkdir( YS_TEST_ROOT, 0700 );
try {
    // 同時處理中的請求各拿一格。W 是 4：第三個開始接近滿，拍一份快照。
    $prepare( 4 );
    $holders = [];
    foreach ( [ '/one/', '/two/', '/three/', '/four/' ] as $index => $uri ) {
        $holders[ $index ] = $start( '--hold', $uri );
        expect_same( $index . "\n", fgets( $holders[ $index ][1][1] ), 'The next free slot for ' . $uri );
    }
    $snapshot = json_decode( (string) file_get_contents( $dir . '/incidents/incident-1.json' ), true );
    expect_same( [ [ 'slots' ], 2, [ [ 0, '/one/' ], [ 1, '/two/' ], [ 2, '/three/' ] ] ], [ $snapshot['why'], $snapshot['g'],
        array_map( static fn ( array $holder ): array => [ $holder['slot'], $holder['lp'] ], $snapshot['running'] ) ], 'The snapshot shows what the other processes are running, while they hold their slots' );
    expect_same( [ 1, 1, 1 ], array_map( static fn ( array $holder ): int => (int) ( $holder['pid'] > 0 && $holder['ms'] < 60000 ), $snapshot['running'] ), 'with their process and time' );
    // 中間的結束或被強制結束：下一個請求拿空出來的那一格。
    $finish( $holders[1], 'finish' );
    $holders[1] = $start( '--hold', '/five/' );
    expect_same( "1\n", fgets( $holders[1][1][1] ), 'A finished request frees its slot' );
    proc_terminate( $holders[2][0], 9 );
    array_map( 'fclose', $holders[2][1] );
    proc_close( $holders[2][0] );
    $holders[2] = $start( '--hold', '/six/' );
    expect_same( "2\n", fgets( $holders[2][1][1] ), 'A killed request frees its slot' );
    foreach ( [ 3, 2, 1, 0 ] as $index ) {
        $finish( $holders[ $index ], 'finish' );
    }
    expect_same( [ [ '1', '/two/' ], [ '3', '/four/' ], [ '2', '/six/' ], [ '1', '/five/' ], [ '0', '/one/' ] ], array_map( static fn ( array $row ): array => [ $row['g'], $row['lp'] ], $rows( 'log-0.tsv' ) ),
        'Everyone but the killed request is logged' );
    // 外掛執行的外部程式還在跑，請求已經結束：槽位是空的。Windows 的程序不繼承檔案鎖。
    if ( DIRECTORY_SEPARATOR === '/' ) {
        $holder = $start( '--hold', '/spawn/' );
        fgets( $holder[1][1] );
        $spawned = (int) $finish( $holder, 'spawn' );
        $next = $start( '--hold', '/after/' );
        $slot = fgets( $next[1][1] );
        $alive = file_exists( '/proc/' . $spawned );
        $finish( $next, 'finish' );
        shell_exec( 'kill ' . $spawned );
        expect_same( [ true, "0\n" ], [ $alive, $slot ], 'A program started by the request does not keep its slot' );
    }

    // 搶槽位：8 個工作程序、各 40 個請求，W 是 8（12 格，不會全滿）。紀錄檔已經超過 2 MB：第一個寫完的請求輪替，其他程序同時也在寫。
    $prepare( 8 );
    $old = implode( "\t", array_fill( 0, count( Guard::LOG_COLUMNS ), str_repeat( '-', 80 ) ) ) . "\n";
    $before = intdiv( 2097152, strlen( $old ) ) + 1;
    file_put_contents( $dir . '/log-0.tsv', str_repeat( $old, $before ) );
    $highest = $crowd( 8, 40 );
    expect_same( [ true, true ], [ $highest === array_filter( $highest, 'is_numeric' ), max( $highest ) <= 7 ], "One process in each slot, and no more slots than requests:\n" . implode( "\n", $highest ) );
    expect_same( [ $before + 320, false ], [ count( $rows( 'log-1.tsv', 'log-0.tsv' ) ), is_file( $dir . '/log-2.tsv' ) ], 'Every request is logged once, and the log is rotated once' );
    expect_same( [ 320, 0 ], [ $counted( '*-g*.json' ), $counted( '*-over.json' ) ], 'Every request is counted once' );
    $marks = array_map( static fn ( string $file ): int => preg_match( '~\A(?:[^\t\n]*\t){10}[^\t\n]*\nend\t\d+\n\z~', (string) file_get_contents( $file ) ), glob( $dir . '/.info/g*' ) );
    expect_same( array_fill( 0, count( glob( $dir . '/slots/g*' ) ), 1 ), $marks, 'Every holder is marked as finished' );
    $results = array_count_values( array_column( array_map( static fn ( string $line ): array => explode( "\t", $line ), file( $dir . '/incidents.tsv', FILE_IGNORE_NEW_LINES ) ), 3 ) );
    expect_same( [ 1, 1, false ], [ $results['ok'] ?? 0, count( glob( $dir . '/incidents/incident-*.json' ) ), is_file( $dir . '/guard-error.json' ) ], 'One snapshot, and no failure' );

    // 槽位全滿（這個程序佔住全部 6 格）：每個請求都記下「全滿」，共用的計數檔完整；搶不到鎖時才少算。
    $prepare( 2 );
    mkdir( $dir . '/slots' );
    $full = [];
    for ( $index = 0; $index < 6; $index++ ) {
        $full[ $index ] = fopen( $dir . '/slots/g' . $index, 'c' );
        expect_same( true, flock( $full[ $index ], LOCK_EX | LOCK_NB ), 'The test holds slot ' . $index );
    }
    expect_same( array_fill( 0, 6, '-1' ), $crowd( 6, 20 ), 'No slot is left' );
    expect_same( [ 120 ], array_values( array_count_values( array_column( $rows( 'log-0.tsv' ), 'k' ) ) ), 'Every request is logged' );
    expect_same( [ 'gover', 0, true ], [ $rows( 'log-0.tsv' )[0]['k'], $counted( '*-g*.json' ), $counted( '*-over.json' ) >= 100 && $counted( '*-over.json' ) <= 120 ], 'and counted in the shared file' );
    array_map( 'fclose', $full );
} finally {
    foreach ( $running as $process ) {
        if ( is_resource( $process ) ) {
            proc_terminate( $process, 9 );
            proc_close( $process );
        }
    }
    foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( YS_TEST_ROOT, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
        $entry->isDir() ? @rmdir( $entry->getPathname() ) : @unlink( $entry->getPathname() );
    }
    @rmdir( YS_TEST_ROOT );
}
expect_same( false, is_dir( YS_TEST_ROOT ), 'Clean up' );
echo "Early guard slot checks passed.\n";
