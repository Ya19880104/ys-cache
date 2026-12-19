<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * DoS 防護的每日統計與診斷包（WordPress 端，設計 4.1、4.2 節，9.6 第 10、11 步）。每小時彙總（YSCacheGuard::hourly()）把 drop-in 寫在防護資料夾的資料
 * 整理進選項 ys_cache_guard_stats（不自動載入，留 30 天）：防護資料夾多半在 tmpfs 上，重開機就沒了。
 *
 * - mergeCounters()：已經結束的小時的計數檔（cnt/<YmdH>-g<索引>.json）併進那一天（網站時區）。
 * - reconcile()：PHP-FPM「碰到上限」（max children reached）的次數每增加一次，記下是在哪兩次讀數之間增加的，並連到時間最近的快照。
 * - scanLogs()：從最近 24 小時的請求紀錄找內部排程來源，以及網站在反向代理後面的跡象。
 * - statusLines()、export()：狀態的文字，以及下載的診斷包（狀態、統計、快照與紀錄的原文）。
 *
 * 選項的值是 JSON 字串（比序列化的陣列小一半），解開後是：
 * - v：1。t：上次彙總的時間（Unix 秒）；h：上次由每小時排程彙總的時間（打開防護分頁時的彙總只更新 t）。
 * - days：[ '年-月-日' => [ n：[ '類別|出口|狀態碼區間|決定' => [ 次數, 耗時總和, CPU 總和, 最長耗時 ] ]（毫秒，最多 64 種，其餘併進
 *   *|*|*|決定）、d 與 gu：耗時與防護耗時的直方圖（格子見 YSCacheEarlyGuard）、g：[ 槽位索引 => 次數 ]（當時處理中的其他請求至少這麼多個，
 *   見 YSCacheEarlyGuard::acquire()）、over：槽位全滿的次數 ] ]。
 * - fpm：[ 上次讀數的時間, 那時的次數, 那個 PHP-FPM 的啟動時間 ]；還沒有讀數時時間是 0。
 * - limits：[ [ 從, 到, 增加的次數, 快照的流水號（0 是附近沒有快照）, 快照當時各類別的數目 ] ]，由舊到新。
 * - proxy：[ 請求數, 不同來源數, 其中屬於 Cloudflare、內部網段或本機的 ]，最近 24 小時，不含 wp-cron.php。
 * - done：已經併過、上次彙總時還在的計數檔（[ 檔名 => 修改時間與內容的 CRC-32 ]）。存好統計之後、刪掉檔案之前中斷時，下一次認得出來。
 */
final class YSCacheGuardStats {
    /** 統計保留的天數。 */
    public const DAYS = 30;
    private const VERSION = 1;
    /** 小時結束後再等這麼久（秒）才併：跨過整點的請求可能還在寫上一個小時的檔案。 */
    private const SETTLE = 120;
    /** 一天最多留這麼多種組合；MAX_DECISIONS 是「決定」的種類數，留給 *|*|*|決定。 */
    private const MAX_COUNTERS = 64;
    private const MAX_DECISIONS = 8;
    private const COUNTER_KEY = '~\A[^|]{1,64}\|[^|]{1,64}\|(?:[0-9]xx|\*)\|[a-z0-9]{1,8}\z~';
    /** 發現次數增加的時間，前後這麼多秒內的快照才算同一件事。 */
    private const NEAR = 300;
    private const MAX_LIMITS = 200;
    /** 請求數不到這麼多時，不判斷是不是在反向代理後面。 */
    private const PROXY_REQUESTS = 100;

    /** 目前的統計；沒有、讀不懂或版本不同時是空的。$fresh 為 true 時重新讀資料庫（彙總在鎖裡讀、改、寫）。 */
    public static function load( bool $fresh = false ): array {
        if ( $fresh && function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( YSCacheGuard::STATS_OPTION, 'options' );
        }
        $raw = YSCacheEarly::storedOption( YSCacheGuard::STATS_OPTION );
        $value = is_string( $raw ) ? json_decode( $raw, true ) : null;
        $value = is_array( $value ) && ( $value['v'] ?? 0 ) === self::VERSION ? $value : [];
        $days = [];
        foreach ( is_array( $value['days'] ?? null ) ? $value['days'] : [] as $date => $day ) {
            $days[ (string) $date ] = self::day( $day );
        }
        return [
            'v'      => self::VERSION,
            't'      => is_int( $value['t'] ?? null ) ? $value['t'] : 0,
            'h'      => is_int( $value['h'] ?? null ) ? $value['h'] : 0,
            'days'   => $days,
            'fpm'    => self::integers( $value['fpm'] ?? null, 3 ),
            'limits' => array_values( array_filter( is_array( $value['limits'] ?? null ) ? $value['limits'] : [],
                static fn ( $row ): bool => is_array( $row ) && is_string( $row[4] ?? null ) && self::integers( array_slice( $row, 0, 4 ), 4 ) === array_slice( $row, 0, 4 ) ) ),
            'proxy'  => self::integers( $value['proxy'] ?? null, 3 ),
            'done'   => array_filter( is_array( $value['done'] ?? null ) ? $value['done'] : [], 'is_int' ),
        ];
    }

    /**
     * 彙總一次（YSCacheGuard::hourly() 在鎖裡呼叫），回傳 scanLogs() 找到的內部排程來源。計數檔在統計存好之後才刪：存不了時留著，下次再併；
     * 刪不掉的（Windows 上被開著）清空，之後再寫進同一個檔案時不會連舊的數字一起算。$deadline 見 mergeCounters()，沒有上限的是每小時排程；$last 為 true 是關閉觀察後的最後
     * 一次，還沒結束的這一小時也併。
     *
     * @return array<string,array{0:int,1:int}>
     */
    public static function roll( string $directory, ?array $status, int $now, float $deadline = INF, bool $last = false ): array {
        [ $stats, $files ] = self::mergeCounters( self::load( true ), $directory, $last ? $now + 3600 + self::SETTLE : $now, $deadline );
        $stats = self::reconcile( $stats, $directory, $status, $now );
        [ $cron, $stats['proxy'] ] = self::scanLogs( $directory, $now );
        $stats['t'] = $now;
        $stats['h'] = $deadline === INF ? $now : $stats['h'];
        // 檔案裡壞掉的位元組換成替代字元：只因為一行紀錄就整份存不了的話，統計會一直停在原地。
        $json = (string) json_encode( self::expire( $stats, $now ), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
        if ( update_option( YSCacheGuard::STATS_OPTION, $json, false ) ) {
            foreach ( $files as $file ) {
                if ( ! @unlink( $file ) ) {
                    @file_put_contents( $file, '' );
                }
            }
        }
        return $cron;
    }

    /**
     * 把已經結束的小時的計數檔（檔名是 UTC 的小時，格式見 YSCacheEarlyGuard::bumpCounters()）併進那個小時開始的那一天。讀不懂的檔案沒有
     * 東西可併，一樣算處理過；上次併過、只是還沒刪掉的（done）不再算一次。到了 $deadline（Unix 秒）就停，其餘的留給下一次。
     *
     * @return array{0:array,1:string[]} 新的統計與處理過的檔案
     */
    public static function mergeCounters( array $stats, string $directory, int $now, float $deadline = INF ): array {
        $files = [];
        $names = is_dir( $directory . '/cnt' ) ? ( @scandir( $directory . '/cnt' ) ?: [] ) : [];
        $stats['done'] = array_intersect_key( $stats['done'], array_flip( $names ) );
        foreach ( $names as $name ) {
            if ( preg_match( '~\A([0-9]{4})([0-9]{2})([0-9]{2})([0-9]{2})-(?:g([0-9]{1,3})|over)\.json\z~', $name, $match ) !== 1 ) {
                continue;
            }
            $hour = (int) gmmktime( (int) $match[4], 0, 0, (int) $match[2], (int) $match[3], (int) $match[1] );
            if ( $hour + 3600 + self::SETTLE > $now ) {
                continue;
            }
            if ( microtime( true ) >= $deadline ) {
                break;
            }
            $file = $directory . '/cnt/' . $name;
            $bytes = (string) @file_get_contents( $file );
            $files[] = $file;
            $mark = crc32( @filemtime( $file ) . $bytes );
            if ( ( $stats['done'][ $name ] ?? null ) === $mark ) {
                continue;
            }
            $stats['done'][ $name ] = $mark;
            $date = (string) wp_date( 'Y-m-d', $hour );
            $day = $stats['days'][ $date ] ?? self::day( [] );
            $more = self::day( json_decode( $bytes, true ) );
            $requests = 0;
            foreach ( $more['n'] as $key => $row ) {
                $day['n'][ $key ] = self::add( $day['n'][ $key ] ?? [ 0, 0, 0, 0 ], $row );
                $requests += $row[0];
            }
            foreach ( [ 'd', 'gu' ] as $histogram ) {
                foreach ( $more[ $histogram ] as $bucket => $count ) {
                    $day[ $histogram ][ $bucket ] += $count;
                }
            }
            if ( isset( $match[5] ) ) {
                $slot = (int) $match[5];
                $day['g'][ $slot ] = ( $day['g'][ $slot ] ?? 0 ) + $requests;
                ksort( $day['g'] );
            } else {
                $day['over'] += $requests;
            }
            $day['n'] = self::fold( $day['n'] );
            $stats['days'][ $date ] = $day;
        }
        return [ $stats, $files ];
    }

    /**
     * 對帳：從上次讀數到現在，FPM「碰到上限」的次數在哪兩次讀數之間增加。讀數有這一次的 $status，以及 drop-in 記在 incidents.tsv 的每一行
     * （fm 欄）。增加的時間只知道在兩次讀數之間；連到發現增加的時間前後 5 分鐘內最近的快照，沒有的話只有 FPM 的資料（事後才知道的事件）。
     * 第一次讀數只記下：開始觀察以前的次數不知道是什麼時候的。FPM 重新啟動（啟動時間不早於上次讀數）後次數從 0 算起；啟動時間不同、又早於
     * 上次讀數的是另一個 PHP-FPM（多台主機共用資料庫），它的次數不能和上次的比，也只記下。比上一個讀數小的（兩個程序同時寫，先後顛倒）
     * 不看。沒有 $status 時（排程從命令列跑）不做，留到下一次有讀數時一起對。
     */
    public static function reconcile( array $stats, string $directory, ?array $status, int $now ): array {
        if ( $status === null ) {
            return $stats;
        }
        $number = static fn ( string $key ): int => is_numeric( $status[ $key ] ?? null ) ? (int) $status[ $key ] : 0;
        [ $last, $count, $before ] = $stats['fpm'];
        $start = $number( 'start-time' );
        $stats['fpm'] = [ $now, $number( 'max-children-reached' ), $start ];
        if ( $last === 0 || ( $start !== $before && $start < $last ) ) {
            return $stats;
        }
        $since = $last;
        $restarted = $start !== $before;
        $found = [];
        $read = static function ( int $time, int $value ) use ( &$since, &$count, &$found, &$restarted, $start ): void {
            if ( $restarted && $time >= $start ) {
                $restarted = false;
                $since = $start;
                $count = 0;
            }
            if ( $value > $count ) {
                $found[] = [ $since, $time, $value - $count ];
            }
            if ( $value >= $count ) {
                $since = max( $since, $time );
                $count = $value;
            }
        };
        $snapshots = [];
        foreach ( [ '/incidents.tsv.1', '/incidents.tsv' ] as $name ) {
            foreach ( self::rows( $directory . $name, YSCacheEarlyGuard::INCIDENT_COLUMNS ) as $row ) {
                $time = intdiv( (int) $row['t'], 1000 );
                if ( $row['result'] === 'ok' ) {
                    $snapshots[] = [ $time, (int) $row['n'], substr( $row['top'], 0, 200 ) ];
                }
                if ( $time > $last && $time <= $now && $row['fm'] !== '-' ) {
                    $read( $time, (int) $row['fm'] );
                }
            }
        }
        $read( $now, $stats['fpm'][1] );
        foreach ( $found as [ $from, $to, $times ] ) {
            $nearest = [ self::NEAR + 1, 0, '' ];
            foreach ( $snapshots as [ $time, $snapshot, $classes ] ) {
                if ( abs( $time - $to ) < $nearest[0] ) {
                    $nearest = [ abs( $time - $to ), $snapshot, $classes ];
                }
            }
            $stats['limits'][] = [ $from, $to, $times, $nearest[1], $nearest[2] ];
        }
        return $stats;
    }

    /**
     * 最近 24 小時的請求紀錄（三個檔案，各約 2 MB）：
     * - 內部排程來源（設計 3.8 節）：從本機或內部網段直接呼叫 wp-cron.php、沒有帶任何 cookie 的位址，以及呼叫的次數與最近一次的時間。
     * - 反向代理的跡象（設計 3.3 節）：不同來源裡有多少屬於 Cloudflare、內部網段或本機；wp-cron.php 不算。
     *
     * @return array{0:array<string,array{0:int,1:int}>,1:array{0:int,1:int,2:int}}
     */
    public static function scanLogs( string $directory, int $now ): array {
        $cron = [];
        $sources = [];
        $requests = 0;
        foreach ( [ 'log-2.tsv', 'log-1.tsv', 'log-0.tsv' ] as $name ) {
            foreach ( self::rows( $directory . '/' . $name, YSCacheEarlyGuard::LOG_COLUMNS ) as $row ) {
                $time = intdiv( (int) $row['t'], 1000 );
                if ( $time <= $now - 86400 || $time > $now ) {
                    continue;
                }
                if ( $row['r'] !== 'cron' ) {
                    $requests++;
                    $sources[ $row['src'] ] = in_array( $row['st'], [ 'cf', 'priv', 'lo' ], true );
                } elseif ( $row['ip'] !== '-' && strpbrk( $row['fl'], 'SCLY' ) === false ) {
                    [ $count, $latest ] = $cron[ $row['ip'] ] ?? [ 0, 0 ];
                    $cron[ $row['ip'] ] = [ $count + 1, max( $latest, $time ) ];
                }
            }
        }
        return [ $cron, [ $requests, count( $sources ), count( array_filter( $sources ) ) ] ];
    }

    /** 網站可能在反向代理後面，PHP 看到的不是訪客的位址：超過一半的不同來源屬於 Cloudflare、內部網段或本機。只是建議，不影響任何行為。 */
    public static function behindProxy( array $stats ): bool {
        [ $requests, $sources, $foreign ] = $stats['proxy'];
        return $requests >= self::PROXY_REQUESTS && $foreign * 2 > $sources;
    }

    /**
     * $since（Unix 秒）之後發現的、PHP-FPM 碰到工作程序上限的次數，從什麼時候算起，以及附近有沒有快照。只知道是在兩次讀數之間（見
     * reconcile()），兩次讀數可能隔很久（觀察關閉過、排程沒有執行），所以開始的時間要一起顯示。
     *
     * @return array{0:int,1:int,2:bool}
     */
    public static function limitHits( array $stats, int $since ): array {
        $rows = array_filter( $stats['limits'], static fn ( array $row ): bool => $row[1] > $since );
        return [ array_sum( array_column( $rows, 2 ) ), $rows === [] ? 0 : min( array_column( $rows, 0 ) ), array_sum( array_column( $rows, 3 ) ) > 0 ];
    }

    /**
     * 今天與昨天（網站時區）的請求裡，防護本身的耗時：一半與 99% 的請求不超過多少微秒（見 percentile()）；還沒有資料時都是 0。
     *
     * @return array{0:int,1:int}
     */
    public static function cost( array $stats, int $now ): array {
        $sum = array_fill( 0, YSCacheEarlyGuard::COST_BUCKETS + 1, 0 );
        foreach ( [ $now - 86400, $now ] as $time ) {
            foreach ( $stats['days'][ (string) wp_date( 'Y-m-d', $time ) ]['gu'] ?? [] as $bucket => $count ) {
                $sum[ $bucket ] += $count;
            }
        }
        return [ self::percentile( $sum, 8, 0.5 ), self::percentile( $sum, 8, 0.99 ) ];
    }

    /**
     * 直方圖（第一格是 $first 以下，每格加倍，最後一格是更大的）裡，$share（0 到 1）的資料不超過的數值：那一格的上限。落在最後一格時是
     * PHP_INT_MAX，沒有資料時是 0。
     */
    public static function percentile( array $histogram, int $first, float $share ): int {
        $left = ceil( array_sum( $histogram ) * $share );
        foreach ( $histogram as $bucket => $count ) {
            $left -= $count;
            if ( $count > 0 && $left <= 0 ) {
                return $bucket === count( $histogram ) - 1 ? PHP_INT_MAX : $first << $bucket;
            }
        }
        return 0;
    }

    /**
     * 狀態（YSCacheGuard::status()）寫成一行一項，診斷包與 wp ys-cache guard status 共用。不翻譯：診斷包是給看紀錄的人（或程式）讀的。
     *
     * @return string[]
     */
    public static function statusLines( array $status, int $now ): array {
        $time = static fn ( int $value ): string => $value > 0 ? (string) wp_date( 'Y-m-d H:i:s P', $value ) : 'never';
        $error = static fn ( ?array $value ): string => $value === null ? 'none' : $time( $value['t'] ) . ( $value['class'] === '' ? ' (no details)'
            : preg_replace( '~\s+~', ' ', ' ' . $value['class'] . ': ' . $value['message'] ) . ' (' . $value['file'] . ':' . $value['line'] . ', PHP ' . $value['php'] . ')' );
        $cost = static fn ( int $value ): string => $value === PHP_INT_MAX ? 'over 4096 us' : 'up to ' . $value . ' us';
        $stats = $status['stats'];
        $fpm = $status['fpm'];
        [ $median, $high ] = self::cost( $stats, $now );
        [ $hits, $from ] = self::limitHits( $stats, $now - 86400 );
        return [
            'ys-cache: ' . YS_CACHE_VERSION,
            'php: ' . PHP_VERSION . ' (' . PHP_SAPI . ')',
            'time: ' . $time( $now ),
            'observation: ' . ( $status['stopped'] ? 'stopped (guard.off)' : ( $status['mode'] === 'observe' ? 'on' : 'off' ) ),
            'early cache: ' . ( $status['early'] ? 'running' : 'not running, so nothing is recorded' ),
            'recording: ' . ( $status['recording'] === null ? 'unknown to this user' : ( $status['recording'] ? 'yes' : 'no' ) ),
            'folder: ' . ( $status['directory'] === '' ? 'none' : $status['directory'] ) . ' (' . ( [
                '' => 'ready', 'location' => 'no writable storage outside the website folder', 'link' => 'a symbolic link', 'missing' => 'does not exist', 'file' => 'not a folder',
                'owner' => 'belongs to another user', 'mode' => 'other users have permissions', 'write' => 'not writable',
            ][ $status['problem'] ] ) . ( $status['free'] === null ? '' : ', ' . intdiv( $status['free'], 1048576 ) . ' MB free' ) . ')',
            'config: ' . ( $status['written'] > 0 ? 'rev ' . $status['rev'] . ', written ' . $time( $status['written'] ) : 'none' ),
            'workers: ' . ( $status['workers'] > 0 ? $status['workers'] . ' (' . $status['source'] . ')' : 'unknown' ) . ', entered ' . $status['manual']
                . ', reported by php-fpm ' . $status['reported'] . ', seen at once ' . $status['seen'],
            'php-fpm: ' . ( $fpm === null ? ( $status['unsafe'] ? 'not asked, because PHP ' . PHP_VERSION . ' can crash a worker when it is' : 'no status' ) : $fpm['process-manager'] . ', ' . $fpm['active-processes'] . ' of ' . $fpm['total-processes'] . ' busy, queue ' . $fpm['listen-queue']
                . ' of ' . $fpm['listen-queue-len'] . ', worker limit reached ' . $fpm['max-children-reached'] . ' times since ' . $time( $fpm['start-time'] ) ),
            'worker limit reached in the last 24 hours: ' . ( $hits === 0 ? 'no' : $hits . ' times since ' . $time( $from ) ),
            'cost per request: ' . ( $median === 0 ? 'no data' : 'half ' . $cost( $median ) . ', 99% ' . $cost( $high ) ),
            'behind a proxy: ' . ( self::behindProxy( $stats ) ? 'probably' : 'no sign' ) . ' (' . implode( ', ', $stats['proxy'] ) . ')',
            'internal cron: ' . ( implode( ', ', $status['cron'] ) ?: 'none' ),
            'last rollup: ' . $time( $stats['t'] ) . ', by the hourly job: ' . $time( $stats['h'] ) . ( $status['late'] ? ' (late)' : '' ),
            'guard error: ' . $error( $status['error'] ),
            'reader error: ' . $error( $status['reader'] ),
        ];
    }

    /**
     * 診斷包的內容，一段一段產生（紀錄最多約 10 MB，不整份放進記憶體）：狀態、每日統計與碰到上限的紀錄（每行一份 JSON）、最近的快照（由舊到新，
     * 每行一份 JSON），以及事件、清除與請求紀錄的原文。資料夾不能用時只有狀態與統計。紀錄檔一開始就全部打開：下載途中輪替（改名）時，
     * 讀到的仍是開始時的檔案。
     *
     * @return \Generator<string>
     */
    public static function export( array $status, int $now ): \Generator {
        $directory = $status['problem'] === '' ? $status['directory'] : '';
        $logs = [
            'incidents.tsv' => [ YSCacheEarlyGuard::INCIDENT_COLUMNS, [ 'incidents.tsv.1', 'incidents.tsv' ] ],
            'purges.tsv'    => [ [ 't', 'scope', 'trigger', 'hook', 'user', 'cli' ], [ 'purges.tsv.1', 'purges.tsv' ] ],
            'requests'      => [ YSCacheEarlyGuard::LOG_COLUMNS, [ 'log-2.tsv', 'log-1.tsv', 'log-0.tsv' ] ],
        ];
        foreach ( $logs as $title => [ , $files ] ) {
            $logs[ $title ][1] = array_filter( array_map( static fn ( string $name ) => $directory !== '' && is_file( $directory . '/' . $name ) ? @fopen( $directory . '/' . $name, 'rb' ) : false, $files ) );
        }
        yield "== status ==\n" . implode( "\n", self::statusLines( $status, $now ) ) . "\n";
        yield "\n== days ==\n# date, then n: class|exit|status|decision => [requests, total ms, CPU ms, longest ms]; d: requests by duration (1, 2, 4 ... 65536 ms, longer);"
            . " gu: requests by guard cost (8, 16 ... 4096 us, more); g: requests by slot (at least that many others were running); over: requests without a free slot\n";
        foreach ( $status['stats']['days'] as $date => $day ) {
            yield $date . ' ' . json_encode( $day ) . "\n";
        }
        yield "\n== worker limit ==\n# [from, to, times, snapshot, classes running then]\n";
        foreach ( $status['stats']['limits'] as $row ) {
            yield json_encode( $row ) . "\n";
        }
        $snapshots = [];
        foreach ( $directory !== '' && is_dir( $directory . '/incidents' ) ? ( @scandir( $directory . '/incidents' ) ?: [] ) : [] as $name ) {
            if ( preg_match( '~\Aincident-[0-9]+\.json\z~', $name ) === 1 ) {
                $json = (string) @file_get_contents( $directory . '/incidents/' . $name );
                $snapshots[ (int) ( json_decode( $json, true )['n'] ?? 0 ) ] = $json;
            }
        }
        ksort( $snapshots );
        yield "\n== snapshots ==\n" . implode( "\n", $snapshots ) . "\n";
        foreach ( $logs as $title => [ $columns, $handles ] ) {
            yield "\n== " . $title . " ==\n" . implode( "\t", $columns ) . "\n";
            foreach ( $handles as $handle ) {
                while ( ( $part = (string) fread( $handle, 65536 ) ) !== '' ) {
                    yield $part;
                }
                fclose( $handle );
            }
        }
    }

    /** 診斷包的檔名：ys-cache-guard-<主機名稱>-<年月日時分秒>.txt（網站時區）。 */
    public static function exportName( int $now ): string {
        $host = (string) preg_replace( '~[^a-z0-9.-]+~', '-', strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) );
        return 'ys-cache-guard-' . $host . '-' . wp_date( 'YmdHis', $now ) . '.txt';
    }

    /** 刪掉 30 天以前的（以及時鐘跑到未來時留下的日期），依日期排序；碰到上限的紀錄最多留 200 筆。 */
    private static function expire( array $stats, int $now ): array {
        $oldest = (string) wp_date( 'Y-m-d', $now - ( self::DAYS - 1 ) * 86400 );
        $newest = (string) wp_date( 'Y-m-d', $now );
        $stats['days'] = array_filter( $stats['days'], static fn ( $date ): bool => $date >= $oldest && $date <= $newest, ARRAY_FILTER_USE_KEY );
        ksort( $stats['days'] );
        $stats['limits'] = array_slice( array_filter( $stats['limits'], static fn ( array $row ): bool => $row[1] > $now - self::DAYS * 86400 ), - self::MAX_LIMITS );
        return $stats;
    }

    /** 組合太多時只留總耗時最多的，其餘依決定併進 *|*|*|決定。 */
    private static function fold( array $counters ): array {
        if ( count( $counters ) <= self::MAX_COUNTERS ) {
            return $counters;
        }
        uasort( $counters, static fn ( array $a, array $b ): int => $b[1] <=> $a[1] );
        $kept = array_slice( $counters, 0, self::MAX_COUNTERS - self::MAX_DECISIONS, true );
        foreach ( array_slice( $counters, self::MAX_COUNTERS - self::MAX_DECISIONS, null, true ) as $key => $row ) {
            $rest = '*|*|*' . strrchr( $key, '|' );
            $kept[ $rest ] = self::add( $kept[ $rest ] ?? [ 0, 0, 0, 0 ], $row );
        }
        return $kept;
    }

    private static function add( array $sum, array $row ): array {
        return [ $sum[0] + $row[0], $sum[1] + $row[1], $sum[2] + $row[2], max( $sum[3], $row[3] ) ];
    }

    /** 一天的統計（計數檔也是同樣的 n、d、gu）：不合格的欄位換成空的。 */
    private static function day( $value ): array {
        $value = is_array( $value ) ? $value : [];
        $counters = array_filter( is_array( $value['n'] ?? null ) ? $value['n'] : [], static fn ( $row, $key ): bool => preg_match( self::COUNTER_KEY, (string) $key ) === 1
            && self::integers( $row, 4 ) === $row, ARRAY_FILTER_USE_BOTH );
        return [
            'n'    => $counters,
            'd'    => self::integers( $value['d'] ?? null, YSCacheEarlyGuard::DURATION_BUCKETS + 1 ),
            'gu'   => self::integers( $value['gu'] ?? null, YSCacheEarlyGuard::COST_BUCKETS + 1 ),
            'g'    => array_filter( is_array( $value['g'] ?? null ) ? $value['g'] : [], static fn ( $count, $slot ): bool => is_int( $slot ) && is_int( $count ), ARRAY_FILTER_USE_BOTH ),
            'over' => is_int( $value['over'] ?? null ) ? $value['over'] : 0,
        ];
    }

    /** $count 個不是負數的整數；不合格時全部是 0。 */
    private static function integers( $value, int $count ): array {
        $valid = is_array( $value ) && array_keys( $value ) === range( 0, $count - 1 )
            && array_filter( $value, static fn ( $number ): bool => is_int( $number ) && $number >= 0 ) === $value;
        return $valid ? $value : array_fill( 0, $count, 0 );
    }

    /** TSV 檔案的每一行，欄位數不對的略過。一次只讀一行，不把整個檔案放進記憶體。 */
    private static function rows( string $file, array $columns ): \Generator {
        $handle = is_file( $file ) ? @fopen( $file, 'rb' ) : false;
        if ( $handle === false ) {
            return;
        }
        try {
            while ( ( $line = fgets( $handle ) ) !== false ) {
                $values = explode( "\t", rtrim( $line, "\n" ) );
                if ( count( $values ) === count( $columns ) ) {
                    yield array_combine( $columns, $values );
                }
            }
        } finally {
            fclose( $handle );
        }
    }
}
