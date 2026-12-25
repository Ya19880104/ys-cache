<?php
// 剛失效的頁面只讓一個請求重做，其他人先看舊頁（YSCacheEarlyStore::whileRebuilding()）。
// 前半直接測儲存區；後半以兩個 PHP 內建伺服器執行讀取器（tests/fixtures/early-router.php），一個還在重做時，另一個接其他訪客。

use YangSheep\Cache\YSCacheEarlyStore;

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

function expect_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
    }
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-rebuild-' . bin2hex( random_bytes( 6 ) );
define( 'ABSPATH', $root . '/public/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
$_SERVER['DOCUMENT_ROOT'] = ABSPATH;
mkdir( WP_CONTENT_DIR, 0700, true );
require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';

$directory = $root . '/storage';
$host = 'store.example.test';
$headers = [ 'Content-Type: text/html; charset=UTF-8' ];
$page = static fn ( string $text ): string => '<!doctype html><html><body><h1>' . $text . '</h1></body></html>';
$html = static fn ( ?array $entry ): ?string => $entry === null ? null : gzdecode( $entry['body'] );
$store = static fn ( string $path, string $text, int $ttl = 600, string $query = '' ): bool =>
    YSCacheEarlyStore::write( $directory, $host, $path, (array) YSCacheEarlyStore::snapshot( $directory, $path, $query ), $headers, $page( $text ), $ttl, 'd', '', null, $query );
$old = static fn ( string $path, string $query = '' ): ?array => YSCacheEarlyStore::read( $directory, $host, $path, 'd', $query, true );
$turn = static fn ( string $path, array $entry, bool $able = true, string $query = '' ): ?array =>
    YSCacheEarlyStore::whileRebuilding( $directory, $host, $path, 'd', $query, $entry, $able );
$markers = static fn (): array => array_map( 'strval', glob( $directory . '/*/*.rebuild' ) ?: [] );
$file = static function ( string $path, string $query = '' ) use ( $directory, $host ): string {
    $key = hash( 'sha256', $host . "\n" . $path . "\nd" . ( $query === '' ? '' : "\n?" . $query ) );
    return $directory . '/' . ( str_starts_with( $query, 's=' ) ? 's' . $key[0] : substr( $key, 0, 2 ) ) . '/' . $key . '.page';
};
/** 改寫一份副本的中繼資料（第一行）。 */
$rewrite = static function ( string $file, array $change ): void {
    [ $line, $body ] = explode( "\n", (string) file_get_contents( $file ), 2 );
    file_put_contents( $file, json_encode( array_replace( json_decode( $line, true ), $change ), JSON_UNESCAPED_SLASHES ) . "\n" . $body );
};
/** 另一個請求正在重做：從別的檔案代碼握住同一把鎖。 */
$other = static function ( string $path ) use ( $file ) {
    $mask = umask( 0077 );
    $handle = fopen( preg_replace( '~\.page\z~', '.rebuild', $file( $path ) ), 'c+b' );
    umask( $mask );
    expect_same( true, flock( $handle, LOCK_EX | LOCK_NB ), 'The other request can hold the lock' );
    return $handle;
};

/** 請求結束，回應的狀態碼是 $status。 */
$end = static function ( int $status ): void {
    http_response_code( $status );
    YSCacheEarlyStore::endRebuild();
};
$time = static fn ( string $file ): int => ( clearstatcache() ?? true ) ? (int) filemtime( $file ) : 0;

$servers = [];
try {
    expect_same( true, YSCacheEarlyStore::initialize( $directory ), 'Initialize the store' );

    // 讀取：有效的副本照舊；剛失效的副本只有替訪客讀取時（$visitor）才回傳，並標明是舊的。
    expect_same( true, $store( '/page/', 'First' ), 'Store the page' );
    expect_same( [ $page( 'First' ), false ], [ $html( $old( '/page/' ) ), $old( '/page/' )['old'] ?? null ], 'A valid copy is not old' );
    expect_same( true, YSCacheEarlyStore::invalidatePath( $directory, '/page/' ), 'Clear the page' );
    expect_same( null, YSCacheEarlyStore::read( $directory, $host, '/page/', 'd' ), 'A cleared page is missing unless it is read for a visitor' );
    expect_same( [ $page( 'First' ), true ], [ $html( $old( '/page/' ) ), $old( '/page/' )['old'] ?? null ], 'The old copy is still there and says that it is old' );
    expect_same( false, YSCacheEarlyStore::cached( $directory, $host, '/page/', 'd' ), 'It does not count as cached' );
    expect_same( [ null, null ], [ $old( '/other/' ), YSCacheEarlyStore::read( $directory, $host, '/page/', 'm', '', true ) ], 'No old copy of another page or device' );

    // 沒有人會看到失效超過 15 秒的頁面：檔案的修改時間是最後一次確定有效的時間，之後再被清除幾次、讀取幾次都不會往後延。
    // 負數是未來的時間（系統時鐘往回調過）：說不出多久以前還有效，差太多就當作沒有舊頁。
    $now = time();
    foreach ( [ 13 => true, 17 => false, -13 => true, -17 => false, -3600 => false ] as $seconds => $shown ) {
        touch( $file( '/page/' ), $now - $seconds );
        YSCacheEarlyStore::invalidatePath( $directory, '/page/' );
        YSCacheEarlyStore::invalidateAll( $directory );
        expect_same( [ $shown, $now - $seconds ], [ $old( '/page/' ) !== null, $time( $file( '/page/' ) ) ], 'A copy that was last valid ' . $seconds . ' seconds ago' );
    }
    // 訪客命中時更新這個時間，最多每 5 秒一次；不是替訪客讀取時（預載檢查副本夠不夠新）不更新。
    expect_same( true, $store( '/page/', 'Second' ), 'Store the page again' );
    foreach ( [ 'a visitor soon after the last one' => [ 3, true, false ], 'a visitor later' => [ 7, true, true ], 'preload' => [ 7, false, false ], 'a time that makes no sense' => [ $now - 1, true, true ],
        'the clock was set back' => [ -3600, true, true ], 'clocks that differ a little' => [ -3, true, false ] ] as $label => [ $seconds, $visitor, $renewed ] ) {
        $before = time() - $seconds;
        touch( $file( '/page/' ), $before );
        expect_same( false, YSCacheEarlyStore::read( $directory, $host, '/page/', 'd', '', $visitor )['old'] ?? null, 'The copy is valid: ' . $label );
        expect_same( $renewed, $time( $file( '/page/' ) ) !== $before, 'The time of the copy after ' . $label );
        expect_same( true, ! $renewed || abs( $time( $file( '/page/' ) ) - time() ) <= 2, 'It is the current time' );
    }

    // 不會存下結果的請求：沒有人在重做時照一般的未命中，也不留記號。
    YSCacheEarlyStore::invalidatePath( $directory, '/page/' );
    expect_same( [ null, [] ], [ $turn( '/page/', $old( '/page/' ), false ), $markers() ], 'A request whose result is not stored does not take the turn' );
    // 第一個可以存的請求拿到資格：自己交給 WordPress。寫好之後記號刪掉，大家都拿新的。
    expect_same( [ null, 1 ], [ $turn( '/page/', $old( '/page/' ) ), count( $markers() ) ], 'The first request rebuilds the page' );
    expect_same( [ true, [] ], [ $store( '/page/', 'Third' ), $markers() ], 'Storing the page ends the rebuild' );
    expect_same( [ $page( 'Third' ), false ], [ $html( $old( '/page/' ) ), $old( '/page/' )['old'] ?? null ], 'Then the new page is served' );

    // 別人正在重做：不論自己能不能存，都先看舊頁。
    YSCacheEarlyStore::invalidatePath( $directory, '/page/' );
    $busy = $other( '/page/' );
    foreach ( [ true, false ] as $able ) {
        expect_same( [ $page( 'Third' ), true ], [ $html( $entry = $turn( '/page/', $old( '/page/' ), $able ) ), $entry['old'] ?? null ], 'The others get the old copy' );
    }
    fclose( $busy );
    // 重做的那一個死在半路（鎖由系統放開，記號還在）：下一個請求接手；不能存的請求照一般的未命中。
    expect_same( [ null, null ], [ $turn( '/page/', $old( '/page/' ), false ), $turn( '/page/', $old( '/page/' ) ) ], 'The next request takes over' );
    // 這段時間同一個請求寫了別的項目：這一頁的重做還沒有結束。
    expect_same( [ true, 1 ], [ $store( '/another/', 'Another' ), count( $markers() ) ], 'Storing another page does not end the rebuild' );
    // 重做期間又被清除一次：這次的結果不寫入，由下一個請求接手，其他人還能看舊頁。
    $late = (array) YSCacheEarlyStore::snapshot( $directory, '/page/' );
    YSCacheEarlyStore::invalidatePath( $directory, '/page/' );
    expect_same( false, YSCacheEarlyStore::write( $directory, $host, '/page/', $late, $headers, $page( 'Too late' ), 600, 'd' ), 'A page that was cleared while it was rendered is not stored' );
    $end( 200 );
    expect_same( [ [], true ], [ $markers(), $old( '/page/' ) !== null ], 'The old copy can still be shown' );
    // 沒有呼叫 write() 就知道又被清除了（YSCache::storeEarly() 先比對資料庫的世代）：相同。
    expect_same( null, $turn( '/page/', $old( '/page/' ) ), 'Another request takes over' );
    YSCacheEarlyStore::invalidateAll( $directory );
    $end( 200 );
    expect_same( true, $old( '/page/' ) !== null, 'Also when the whole site was cleared meanwhile' );
    // 頁面可以存，只是剛好寫不進去（儲存區的鎖被占住）：相同。
    expect_same( null, $turn( '/page/', $old( '/page/' ) ), 'Another request takes over again' );
    $locked = fopen( $directory . '/.lock', 'r+b' );
    flock( $locked, LOCK_EX );
    expect_same( false, $store( '/page/', 'Locked out' ), 'The store is locked by another request' );
    fclose( $locked );
    $end( 200 );
    expect_same( true, $old( '/page/' ) !== null, 'A page that could not be written this time' );
    // 伺服器錯誤，或不是頁面本身的答案（安全外掛擋下這位訪客、只有他被轉到別的語言）：相同。
    foreach ( [ 500, 503, 302, 307, 401, 403, 429 ] as $status ) {
        expect_same( null, $turn( '/page/', $old( '/page/' ) ), 'A request takes the turn: ' . $status );
        $end( $status );
        expect_same( [ [], true ], [ $markers(), $old( '/page/' ) !== null ], 'An answer that says nothing about the page: ' . $status );
    }

    // 頁面回答了，但這個答案不能存（文章下架變成 404、永久轉址、只給這位訪客的頁面）：舊頁不對了，不再給任何人看。
    foreach ( [ 404, 410, 301, 308, 200 ] as $status ) {
        touch( $file( '/page/' ) );
        expect_same( null, $turn( '/page/', $old( '/page/' ) ), 'A request takes the turn: ' . $status );
        $end( $status );
        expect_same( [ [], null ], [ $markers(), $old( '/page/' ) ], 'Nobody sees the old copy after the page answered ' . $status . ' and was not stored' );
    }
    // 結束時沒有在重做任何頁面：什麼都不做。
    expect_same( true, $store( '/page/', 'Fourth' ), 'Another request may store the page without the turn' );
    $end( 404 );
    expect_same( $page( 'Fourth' ), $html( $old( '/page/' ) ), 'A request without the turn leaves the copy alone' );

    // 拿到資格之前剛好有人寫好（先讀到舊副本，再鎖）：直接送新的，不必再做一次。
    YSCacheEarlyStore::invalidatePath( $directory, '/page/' );
    $before = $old( '/page/' );
    expect_same( true, $store( '/page/', 'Fifth' ), 'Another request stores the page meanwhile' );
    expect_same( [ [ $page( 'Fifth' ), false ], [] ], [ [ $html( $entry = $turn( '/page/', $before ) ), $entry['old'] ?? null ], $markers() ], 'The new copy is served at once, without a mark' );
    // 讀不到世代時不知道副本什麼時候失效：不給。
    rename( $directory . '/.epoch', $directory . '/.epoch-away' );
    expect_same( null, $old( '/page/' ), 'Without the generation of the site there is no copy' );
    rename( $directory . '/.epoch-away', $directory . '/.epoch' );
    // 過期的頁面與被清除的頁面相同。
    $rewrite( $file( '/page/' ), [ 'created' => time() - 700, 'expires' => time() - 2 ] );
    expect_same( [ null, true ], [ YSCacheEarlyStore::read( $directory, $host, '/page/', 'd' ), $old( '/page/' )['old'] ?? null ], 'An expired page is an old copy too' );
    // 舊副本與有效的副本通過相同的檢查。
    $store( '/broken/', 'Broken' );
    YSCacheEarlyStore::invalidatePath( $directory, '/broken/' );
    file_put_contents( $file( '/broken/' ), 'x', FILE_APPEND );
    expect_same( null, $old( '/broken/' ), 'A damaged old copy is not served' );
    $store( '/moved/', 'Moved' );
    YSCacheEarlyStore::invalidatePath( $directory, '/moved/' );
    $rewrite( $file( '/moved/' ), [ 'path' => '/elsewhere/' ] );
    expect_same( null, $old( '/moved/' ), 'An old copy of another path is not served' );

    // 另外快取的參數與搜尋結果各有各的副本與記號。
    foreach ( [ 'product=soap', 's=soap' ] as $query ) {
        $store( '/', 'Results', 600, $query );
        YSCacheEarlyStore::invalidateAll( $directory );
        expect_same( [ null, 1 ], [ $turn( '/', $old( '/', $query ), true, $query ), count( $markers() ) ], 'The turn for ' . $query );
        expect_same( [ true, [] ], [ $store( '/', 'New results', 600, $query ), $markers() ], 'Storing it ends the rebuild of ' . $query );
    }

    // 定期清理：還能給人看的舊副本留著（同一輪排程可能先清除頁面，接著就清理），之後才刪；正在進行的重做也留著。
    $store( '/page/', 'Sixth' );
    YSCacheEarlyStore::invalidatePath( $directory, '/page/' );
    $turn( '/page/', $old( '/page/' ) );
    foreach ( [ 13 => true, 17 => false ] as $seconds => $left ) {
        touch( $file( '/page/' ), time() - $seconds );
        YSCacheEarlyStore::prune( $directory, 10.0 );
        expect_same( [ $left, 1 ], [ is_file( $file( '/page/' ) ), count( $markers() ) ], 'Pruning a page that was last valid ' . $seconds . ' seconds ago, during a rebuild' );
    }
    // 死在半路留下的記號一小時後刪掉；資料夾裡沒有殘留。
    $end( 500 );
    fclose( $other( '/page/' ) );
    foreach ( [ 3500 => 1, 3700 => 0 ] as $seconds => $left ) {
        touch( $markers()[0], time() - $seconds );
        YSCacheEarlyStore::prune( $directory, 10.0 );
        expect_same( $left, count( $markers() ), 'A mark that was left ' . $seconds . ' seconds ago' );
    }

    // 記號的位置有別的東西（不是檔案）時不保護，與以前相同。
    $store( '/page/', 'Seventh' );
    YSCacheEarlyStore::invalidatePath( $directory, '/page/' );
    $marker = preg_replace( '~\.page\z~', '.rebuild', $file( '/page/' ) );
    mkdir( $marker );
    expect_same( [ null, null ], [ $turn( '/page/', $old( '/page/' ) ), $turn( '/page/', $old( '/page/' ), false ) ], 'No protection without a usable mark' );
    rmdir( $marker );
    if ( DIRECTORY_SEPARATOR === '/' ) {
        // 記號只有網站自己能讀寫；是連結時不使用，也不會在它指向的地方建立檔案。
        $turn( '/page/', $old( '/page/' ) );
        expect_same( 0600, fileperms( $marker ) & 0777, 'The mark is private' );
        $end( 500 );
        symlink( $root . '/elsewhere', $marker );
        expect_same( [ null, false ], [ $turn( '/page/', $old( '/page/' ) ), file_exists( $root . '/elsewhere' ) ], 'A link is not used as a mark' );
        unlink( $marker );
    }

    if ( ! function_exists( 'curl_init' ) || ! function_exists( 'proc_open' ) ) {
        echo "Rebuild store checks passed; the reader checks are skipped (curl or proc_open unavailable).\n";
        exit( 0 );
    }
    // 讀取器。兩個內建伺服器共用一個儲存區：一個還在重做時，另一個接其他訪客。
    $policy = $root . '/policy.php';
    file_put_contents( $policy, "<?php // security policy fixture\n" );
    $digest = (string) hash_file( 'sha256', $policy );
    $free = static function (): string {
        $probe = stream_socket_server( 'tcp://127.0.0.1:0' );
        $address = (string) stream_socket_get_name( $probe, false );
        fclose( $probe );
        return $address;
    };
    // 更新外掛的那一兩秒，OPcache 裡可能還是舊版的儲存區類別：第三個伺服器的類別與舊版相同，不回傳失效的副本，副本也沒有 old。
    $mixed = $root . '/mixed';
    foreach ( [ 'src', 'templates', 'tests/fixtures' ] as $folder ) {
        mkdir( $mixed . '/' . $folder, 0700, true );
        foreach ( glob( dirname( __DIR__ ) . '/' . $folder . '/*.php' ) ?: [] as $source ) {
            copy( $source, $mixed . '/' . $folder . '/' . basename( $source ) );
        }
    }
    $class = str_replace( [ "            'old' => \$old,\n", '$variant, $query ), $visitor );' ], [ '', '$variant, $query ) );' ], (string) file_get_contents( $mixed . '/src/YSCacheEarlyStore.php' ), $found );
    expect_same( [ 2, true ], [ $found, file_put_contents( $mixed . '/src/YSCacheEarlyStore.php', $class ) !== false ], 'Prepare the class of the previous version' );
    [ $slow, $quick, $updating ] = [ $free(), $free(), $free() ];
    foreach ( [ $slow => dirname( __DIR__ ), $quick => dirname( __DIR__ ), $updating => $mixed ] as $address => $plugin ) {
        $servers[] = proc_open( [ PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-S', $address, $plugin . '/tests/fixtures/early-router.php' ],
            [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $root . '/server.log', 'a' ], 2 => [ 'file', $root . '/server.log', 'a' ] ], $pipes, __DIR__,
            array_merge( getenv(), [ 'YS_TEST_ABSPATH' => ABSPATH, 'YS_TEST_DIRECTORY' => $directory, 'YS_TEST_HOST' => $host, 'YS_TEST_POLICY' => $policy,
                'YS_TEST_CACHE_QUERY' => 'product', 'YS_TEST_NEVER_STORE' => '/members/*' ] ) );
        for ( $i = 0, $ready = false; $i < 50 && ! $ready; $i++ ) {
            usleep( 100000 );
            $socket = @stream_socket_client( 'tcp://' . $address, $errno, $error, 0.2 );
            $ready = $socket !== false && fclose( $socket );
        }
        expect_same( true, $ready, 'Start the PHP built-in server' );
    }
    $request = static function ( string $address, string $uri, array $extra = [], bool $head = false ) use ( $host ) {
        $curl = curl_init( 'http://' . $address . $uri );
        curl_setopt_array( $curl, [ CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_NOBODY => $head, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => array_merge(
            [ 'Host: ' . $host, 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/148.0', 'Accept: text/html' ], $extra ) ] );
        return $curl;
    };
    /** @return array{0:int,1:?string,2:?string,3:string} 狀態碼、X-YS-Cache、X-YS-Cache-Early、內容。 */
    $answer = static function ( $curl, string $response ): array {
        [ $head, $body ] = array_pad( explode( "\r\n\r\n", $response, 2 ), 2, '' );
        $header = static fn ( string $name ): ?string => preg_match( '~^' . $name . ': *(.*)$~mi', str_replace( "\r", '', $head ), $found ) ? $found[1] : null;
        return [ (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ), $header( 'X-YS-Cache' ), $header( 'X-YS-Cache-Early' ), $body ];
    };
    $fetch = static function ( string $uri, array $extra = [], bool $head = false ) use ( $request, $answer, $quick ): array {
        $curl = $request( $quick, $uri, $extra, $head );
        return $answer( $curl, (string) curl_exec( $curl ) );
    };
    /**
     * 開始一次渲染，它等到 $meanwhile 執行完才做完；回傳它自己的回應。$meanwhile 裡的訪客要是得等它，就等到 15 秒的上限，最後那一項檢查會失敗：
     * 不看每個請求花了幾秒，電腦忙的時候也準。
     */
    $during = static function ( string $uri, int|string $status, callable $meanwhile, array $extra = [], bool $head = false ) use ( $request, $answer, $slow, $root ): array {
        $curl = $request( $slow, $uri, [ 'X-Test-Render: 15000', 'X-Test-Status: ' . $status, ...$extra ], $head );
        $multi = curl_multi_init();
        curl_multi_add_handle( $multi, $curl );
        $running = 1;
        $started = false;
        for ( $i = 0; $i < 2000 && ! $started; $i++ ) {
            curl_multi_exec( $multi, $running );
            usleep( 5000 );
            clearstatcache();
            // 渲染端的 touch() 還沒關上檔案時，Windows 不讓刪：下一圈再刪。
            $started = file_exists( $root . '/rendering' ) && @unlink( $root . '/rendering' );
        }
        expect_same( true, $started, 'WordPress renders ' . $uri );
        $meanwhile();
        curl_multi_exec( $multi, $running );
        expect_same( 1, $running, 'The slow rendering was still going on' );
        touch( $root . '/finish' );
        while ( $running ) {
            curl_multi_exec( $multi, $running );
            usleep( 5000 );
        }
        expect_same( true, unlink( $root . '/finish' ), 'Ready for the next rendering' );
        $result = $answer( $curl, (string) curl_multi_getcontent( $curl ) );
        curl_multi_remove_handle( $multi, $curl );
        return $result;
    };
    $rendered = '<!doctype html><html><body><h1>Rendered</h1></body></html>';
    $seed = static function ( string $path, string $text, array $more = [], string $query = '' ) use ( $directory, $host, $headers, $page, $digest ): void {
        expect_same( true, YSCacheEarlyStore::write( $directory, $host, $path, (array) YSCacheEarlyStore::snapshot( $directory, $path, $query ), [ ...$headers, ...$more ], $page( $text ), 600, 'd', $digest, null, $query ), 'Seed ' . $path );
        YSCacheEarlyStore::invalidatePath( $directory, $path );
        // 幾秒前清除的：與清除同一秒開始的渲染一律不存（changedSince()），那一次由下一個請求接手。
        foreach ( glob( $directory . '/*/*.generation' ) ?: [] as $file ) {
            touch( $file, time() - 5 );
        }
    };
    touch( $directory . '/.epoch', time() - 5 );
    YSCacheEarlyStore::prune( $directory, 10.0 );
    expect_same( [], $markers(), 'Start without marks' );

    // 首頁剛被清掉，一個請求還在重做：同時來的人都馬上拿到舊頁，沒有人再進 WordPress。
    $seed( '/hot/', 'Old' );
    $etag = '"' . substr( hash( 'sha256', $page( 'Old' ) ), 0, 32 ) . '"';
    $first = $during( '/hot/', 200, static function () use ( $fetch, $page, $etag ): void {
        for ( $i = 0; $i < 10; $i++ ) {
            expect_same( [ 200, 'STALE', null, $page( 'Old' ) ], $fetch( '/hot/' . ( $i % 2 ? '?utm_source=fb' : '' ) ), 'Visitor ' . $i . ' gets the old page' );
        }
        // 渲染不會存下來的訪客（同意聲明的 cookie）也不必各自渲染一次；HEAD 與重新驗證照常。
        expect_same( [ 200, 'STALE', null, $page( 'Old' ) ], $fetch( '/hot/', [ 'Cookie: cookieyes-consent=consent:yes' ] ), 'A visitor whose rendering would not be stored' );
        expect_same( [ 200, 'STALE', null, '' ], $fetch( '/hot/', [], true ), 'A HEAD request' );
        expect_same( [ 304, 'STALE', null, '' ], $fetch( '/hot/', [ 'If-None-Match: ' . $etag ] ), 'A visitor who already has the old page' );
        // 登入的人與購物車有商品的人不看舊頁；手機沒有自己的舊副本，照一般的未命中。
        expect_same( [ 200, null, 'cookie', 'WORDPRESS' ], $fetch( '/hot/', [ 'Cookie: wordpress_logged_in_abc=1' ] ), 'A logged-in user' );
        expect_same( [ 200, null, 'cookie', 'WORDPRESS' ], $fetch( '/hot/', [ 'Cookie: woocommerce_items_in_cart=1; woocommerce_cart_hash=abc' ] ), 'A visitor with products in the cart' );
        expect_same( [ 200, null, 'miss', 'WORDPRESS' ], $fetch( '/hot/', [ 'User-Agent: Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) Mobile/15E148' ] ), 'A phone has no old copy of its own' );
    } );
    expect_same( [ 200, null, 'miss', $rendered ], $first, 'The first visitor gets the page that WordPress rendered' );
    expect_same( [ [ 200, 'HIT', null, $rendered ], [] ], [ $fetch( '/hot/' ), $markers() ], 'Then everybody gets the new page' );

    // 回訪的訪客帶著第三方腳本設的識別碼（評論工具、Brevo）與看過的商品，也能當重做的那一個：其他人看舊頁，做好的頁面存給大家。
    $returning = [ 'Cookie: sbjs_session=x; WR_UNQ_VID=0a1b2c3d-1111-4222-8333-444455556666; WR_ACT_ARR=%5B%22hover_carousel%22%5D; sib_cuid=1b2c3d4e-1111-4222-8333-444455556666; woocommerce_recently_viewed=12%7C13; se-recently-viewed-products=13%2C12' ];
    $seed( '/returning/', 'Old' );
    $first = $during( '/returning/', 200, static function () use ( $fetch, $page, $markers, $returning ): void {
        expect_same( 1, count( $markers() ), 'A returning visitor takes the turn' );
        expect_same( [ 200, 'STALE', null, $page( 'Old' ) ], $fetch( '/returning/', $returning ), 'The other returning visitors get the old page' );
    }, $returning );
    expect_same( [ [ 200, null, 'miss', $rendered ], [ 200, 'HIT', null, $rendered ] ], [ $first, $fetch( '/returning/' ) ], 'Then everybody gets the page a returning visitor made' );

    // 渲染不會存下來的請求不佔用重做的資格：它還在渲染時，下一個可以存的請求照樣自己重做，而不是看舊頁。
    foreach ( [ 'a consent cookie' => [ '/calm/', [ 'Cookie: cookieyes-consent=consent:yes' ], false ], 'HEAD' => [ '/calm/', [], true ], 'a JSON request' => [ '/calm/', [ 'Accept: text/html, application/json' ], false ],
        'an encoded alias' => [ '/shop/?%70roduct=soap', [], false ] ] as $label => [ $uri, $extra, $head ] ) {
        $seed( '/calm/', 'Old' );
        $seed( '/shop/', 'Old product', [], 'product=soap' );
        $during( $uri, 500, static fn () => expect_same( [ [], 'miss' ], [ $markers(), $fetch( str_replace( '%70', 'p', $uri ) )[2] ], 'Not stored, so it does not take the turn: ' . $label ), $extra, $head );
    }

    // 重做失敗：同時來的人看舊頁，下一個人接手。
    $seed( '/failing/', 'Old' );
    $failed = $during( '/failing/', 500, static fn () => expect_same( [ 200, 'STALE', null, $page( 'Old' ) ], $fetch( '/failing/' ), 'The others see the old page while the rendering fails' ) );
    expect_same( [ 500, null, 'miss', 'WORDPRESS' ], [ $failed[0], $failed[1], $failed[2], $fetch( '/failing/' )[3] ], 'After a failure the next visitor takes over' );
    // 送出一部分之後才發生致命錯誤：狀態碼仍是 200，也算失敗。
    $seed( '/fatal/', 'Old' );
    $fatal = $during( '/fatal/', 'fatal', static fn () => expect_same( 'STALE', $fetch( '/fatal/' )[1], 'The others see the old page before the fatal error' ) );
    expect_same( [ 200, true ], [ $fatal[0], str_starts_with( $fatal[3], 'Partial' ) ], 'The visitor whose rendering broke got the first part' );
    $during( '/fatal/', 200, static fn () => expect_same( 'STALE', $fetch( '/fatal/' )[1], 'After a fatal error the next visitor takes over and the others still see the old page' ) );
    expect_same( 'HIT', $fetch( '/fatal/' )[1], 'The second rendering is stored' );
    // 文章已經下架（404）：第一個人看到 404 之後，再也沒有人看到舊頁。
    $seed( '/gone/', 'Old' );
    $during( '/gone/', 404, static fn () => expect_same( 'STALE', $fetch( '/gone/' )[1], 'Before the answer is known, the others see the old page' ) );
    $during( '/gone/', 404, static fn () => expect_same( [ 200, null, 'miss', 'WORDPRESS' ], $fetch( '/gone/' ), 'Afterwards nobody sees the page that is gone' ) );
    // 依請求的類型協商的頁面：JSON 請求照樣交給外掛。
    $seed( '/actor/', 'Old', [ 'Vary: Accept' ] );
    $during( '/actor/', 200, static function () use ( $fetch ): void {
        expect_same( [ 200, null, 'header', 'WORDPRESS' ], $fetch( '/actor/', [ 'Accept: application/activity+json, text/html;q=0.1' ] ), 'A JSON request for a page that negotiates goes to WordPress' );
        expect_same( 'STALE', $fetch( '/actor/' )[1], 'Browsers get the old page' );
    } );
    // 新的讀取器加上舊版的儲存區類別：有效的頁面照常送出，沒有警告；失效的交給 WordPress。
    $seed( '/updating/', 'Old' );
    $curl = $request( $updating, '/updating/' );
    expect_same( [ 200, null, 'miss', 'WORDPRESS' ], $answer( $curl, (string) curl_exec( $curl ) ), 'A cleared page during the update' );
    expect_same( true, YSCacheEarlyStore::write( $directory, $host, '/updated/', (array) YSCacheEarlyStore::snapshot( $directory, '/updated/' ), $headers, $page( 'New' ), 600, 'd', $digest ), 'Store the page' );
    $curl = $request( $updating, '/updated/' );
    expect_same( [ 200, 'HIT', null, $page( 'New' ) ], $answer( $curl, (string) curl_exec( $curl ) ), 'A valid page during the update' );
    // 安全政策改變後，舊頁帶著舊的標頭：不送。
    $seed( '/secure/', 'Old' );
    file_put_contents( $policy, "<?php // changed security policy\n" );
    $during( '/secure/', 200, static fn () => expect_same( [ 200, null, 'policy', 'WORDPRESS' ], $fetch( '/secure/' ), 'An old page from before a policy change is not served' ) );

    echo "Rebuild checks passed.\n";
} finally {
    foreach ( array_filter( $servers, 'is_resource' ) as $server ) {
        $status = proc_get_status( $server );
        if ( ! empty( $status['pid'] ) ) {
            DIRECTORY_SEPARATOR === '\\' ? exec( 'taskkill /F /T /PID ' . (int) $status['pid'] . ' 2>NUL' ) : posix_kill( (int) $status['pid'], 15 );
        }
        proc_terminate( $server );
        proc_close( $server );
    }
    $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
    foreach ( $files as $entry ) {
        $entry->isDir() && ! $entry->isLink() ? @rmdir( $entry->getPathname() ) : @unlink( $entry->getPathname() );
    }
    @rmdir( $root );
}
