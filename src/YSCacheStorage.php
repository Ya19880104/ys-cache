<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

final class YSCacheStorage {
    private const MAX_BYTES = 1048576;
    private const MAX_FILES_PER_BUCKET = 16;
    /**
     * 網頁請求記下的儲存環境：有效使用者（posix_geteuid()，沒有 posix 擴充時是 null）與儲存根目錄的識別（裝置:inode）。
     * 命令列據此判斷自己是不是網頁使用者（foreignCommandLine()）、看到的是不是同一個暫存目錄（foreignRoot()、missing()）。
     */
    public const WEB_OPTION = 'ys_cache_web_store';
    /**
     * 命令列用不了網頁儲存區（或不能預載）的紀錄，每個原因各存一個選項（名稱是這個前綴加 _原因，不自動載入）：
     * ['time', 'user', 'root', 'web', 'node', 'base']。原因是 user（使用者不同）、root（暫存目錄不同）、location（儲存根目錄不可用）
     * 或 https（命令列沒有 HTTPS，無法預載；以 http:// 呼叫 wp-cron.php 的主機排程也記在這裡，見 noteHttpCron()）。
     * 分開存放，網站有兩種命令列、甚至同時執行時也不會互相覆蓋。web 是記下時網頁使用的儲存根目錄，node 與 base 是命令列的主機名稱與設定的儲存根目錄寫法。設定頁據此提示（commandLineNotes()）；同一個命令列環境
     * 之後又能存取時刪除（noteCommandLine()）。沒有原因後綴的這個名稱是測試版存放全部原因的舊選項，設定頁看到就刪掉。
     */
    public const COMMAND_LINE_MISMATCH_OPTION = 'ys_cache_cli_mismatch';
    private const NOTE_REASONS = [ 'user', 'root', 'location', 'https' ];
    /** 同一個環境、同一個原因的紀錄最多每隔這麼多秒更新一次時間（設定頁的「最近一次」最多晚這麼久）。 */
    private const NOTE_REFRESH = 300;
    /** 測試用：取代 PHP_SAPI。 */
    private static ?string $sapi = null;
    private static bool $webChecked = false;
    private static bool $recordChecked = false;
    private static bool $mismatchChecked = false;

    public static function directory(): string {
        $directory = self::location();
        if ( $directory === '' ) {
            // 命令列連儲存根目錄都用不了（YS_CACHE_STORAGE_ROOT 不存在或對它不可寫、TMPDIR 指到別處），網頁卻記下過可用的儲存區。
            if ( self::commandLine() && self::webRecord() !== [] ) {
                self::noteCommandLine( false, 'location' );
            }
            return '';
        }
        if ( ! self::commandLine() ) {
            self::rememberWeb();
        } elseif ( self::foreignRoot() ) {
            // 命令列看到的暫存目錄不是網頁用的那一個（systemd 的 PrivateTmp、獨立的 WP-CLI 容器、不同的 TMPDIR）：
            // 這裡的儲存區不是網頁在送的那一份，清除它清不到網頁的副本，也不在這裡建立。清除時改為卸下 drop-in。
            // 使用者也不同時記成 user：重開機後網頁還沒記下新的暫存目錄時，暫存目錄看起來不同，真正的問題卻是使用者。
            self::noteCommandLine( false, self::foreignCommandLine() ? 'user' : 'root' );
            return '';
        }
        // 以網頁使用者以外的身分（例如 root、部署帳號）執行的命令列不建立儲存區：建立後擁有者是它，網頁使用者就再也用不了
        // （例如 tmpfs 的 /tmp 重開機清空後，第一個碰到 WordPress 的是 root 的系統排程）。交給下一個網頁請求建立。
        if ( ! is_dir( $directory ) ) {
            if ( self::foreignCommandLine() ) {
                self::noteCommandLine( false, 'user' );
                return '';
            }
            if ( ! @mkdir( $directory, 0700 ) && ! is_dir( $directory ) ) {
                return '';
            }
        }
        clearstatcache( true, $directory );
        $perms = fileperms( $directory );
        $foreignOwner = function_exists( 'posix_geteuid' ) && fileowner( $directory ) !== posix_geteuid();
        if ( is_link( $directory ) || ! is_writable( $directory ) || false === $perms ||
            ( DIRECTORY_SEPARATOR === '/' && ( $perms & 0077 ) !== 0 ) || $foreignOwner ) {
            self::noteCommandLine( false, $foreignOwner ? 'user' : 'location' );
            return '';
        }
        self::noteCommandLine( true );
        return $directory;
    }

    /**
     * 記下命令列能不能用網頁的儲存區（只在命令列）。不能時連同這個命令列的環境（使用者、儲存根目錄識別）記在這個原因底下，
     * 環境改變時立即更新，否則最多每 5 分鐘寫一次；能用時只刪掉同一個環境留下的紀錄，同一個站台另有存取不到的命令列時，
     * 它的提示不會被正常的命令列刪掉。例外是 location：同一個命令列（使用者、主機名稱與設定的儲存根目錄寫法都相同）能用了，
     * 代表缺的資料夾已經補上（修正前記下的儲存根目錄識別是空的，與修正後一定不同）；獨立的 WP-CLI 容器（主機名稱不同）或另一個
     * TMPDIR 的命令列仍在失敗時，它的提示不刪。儲存區的檢查每個程序只記一次；https（命令列沒有 HTTPS，無法預載）由預載另外記下。
     * 存取不到時，命令列的清除會讓提前快取暫停幾分鐘，也無法預載；設定頁依原因提示解法。
     */
    public static function noteCommandLine( bool $reachable, string $reason = '' ): void {
        if ( ! self::commandLine() || ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
            return;
        }
        if ( $reason !== 'https' ) {
            if ( self::$mismatchChecked ) {
                return;
            }
            self::$mismatchChecked = true;
        }
        $environment = self::environment();
        $origin = self::origin();
        if ( $reachable ) {
            // 同一個命令列記下的儲存根目錄可能是相對路徑的任何一個候選：資料夾還不存在時記下第一個候選，補上之後卻解析到
            // 另一個（WordPress 放在子目錄的 ../x、標準安裝的 x）。舊版記下的是 YS_CACHE_STORAGE_ROOT 的原始寫法，也要認得。
            $bases = array_values( array_unique( array_merge( [ $origin['base'] ], self::candidates(),
                defined( 'YS_CACHE_STORAGE_ROOT' ) ? [ (string) YS_CACHE_STORAGE_ROOT ] : [] ) ) );
            foreach ( array_diff( self::NOTE_REASONS, [ 'https' ] ) as $cause ) {
                $note = self::readNote( $cause );
                // location 只由同一個命令列（使用者、主機名稱與儲存根目錄都相同）刪除：唯讀掛載同一個資料夾的另一台主機，
                // 儲存根目錄識別與網頁相同，不能因為網頁主機上的命令列正常就刪掉它的提示。
                $same = $cause === 'location'
                    ? $note !== null && $note['user'] === $environment['user'] && $note['node'] === $origin['node'] && in_array( $note['base'], $bases, true )
                    : $note !== null && $note['user'] === $environment['user'] && $note['root'] === $environment['root'];
                if ( $same ) {
                    self::writeNote( $cause, null );
                }
            }
            return;
        }
        if ( in_array( $reason, self::NOTE_REASONS, true ) ) {
            self::recordNote( $reason, $environment, $origin );
        }
    }

    /**
     * 網頁請求觸發的 WP-Cron 沒有 HTTPS、因此不能預載時記下 https 提示：網站位址是 http、網頁由代理提供 https，主機排程卻以
     * http:// 呼叫 wp-cron.php。與命令列共用 https 這個原因：解法相同（改以 https:// 呼叫 wp-cron.php），之後以 HTTPS
     * 預載成功時同樣由 forgetCommandLine() 刪除。只在網頁請求記下，最多每 5 分鐘更新一次時間。
     */
    public static function noteHttpCron(): void {
        if ( self::commandLine() || ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
            return;
        }
        self::recordNote( 'https', self::environment(), self::origin() );
    }

    /** 記下一個原因的紀錄：環境與上次記下的不同時立即更新，否則最多每 NOTE_REFRESH 秒更新一次時間。 */
    private static function recordNote( string $reason, array $environment, array $origin ): void {
        $web = (string) ( self::webRecord()['root'] ?? '' );
        $note = self::readNote( $reason );
        if ( $note === null || $note['time'] < time() - self::NOTE_REFRESH || $note['user'] !== $environment['user']
            || $note['root'] !== $environment['root'] || $note['web'] !== $web || $note['node'] !== $origin['node'] || $note['base'] !== $origin['base'] ) {
            self::writeNote( $reason, [ 'time' => time() ] + $environment + [ 'web' => $web ] + $origin );
        }
    }

    /** 命令列從哪裡執行：主機名稱與設定的儲存根目錄（YS_CACHE_STORAGE_ROOT 或暫存目錄，相對路徑已解析），用來認出同一個命令列。 */
    private static function origin(): array {
        return [
            'node' => function_exists( 'php_uname' ) ? (string) php_uname( 'n' ) : '',
            'base' => self::storageBase(),
        ];
    }

    /**
     * 刪掉某個原因的命令列紀錄（例如命令列之後能以 HTTPS 預載時刪掉 https）。$olderThan 大於 0 時，只刪掉這麼多秒以上沒有
     * 再記下的紀錄：仍在發生的會每隔 NOTE_REFRESH 秒更新時間。
     */
    public static function forgetCommandLine( string $reason, int $olderThan = 0 ): void {
        if ( ! function_exists( 'get_option' ) || ! in_array( $reason, self::NOTE_REASONS, true ) ) {
            return;
        }
        $note = self::readNote( $reason );
        if ( $note !== null && $note['time'] <= time() - $olderThan ) {
            self::writeNote( $reason, null );
        }
    }

    /**
     * 設定頁要顯示的命令列紀錄（三天內），新的在前：[ 原因 => 紀錄 ]。設定頁在網頁請求中執行：使用者或
     * 儲存根目錄與命令列記下的已經相同（例如重開機後網頁請求還沒記下新的暫存目錄時，命令列就先記下了），代表兩者其實是同一個環境，
     * 不顯示。root 記下之後網頁換了儲存根目錄（例如照提示定義了 YS_CACHE_STORAGE_ROOT）也不顯示：那是換之前的狀況，之後仍然
     * 看到不同暫存目錄的命令列會依新的根目錄重新記下。
     *
     * @return array<string,array{time:int,user:?int,root:string,web:string,node:string,base:string}>
     */
    public static function commandLineNotes(): array {
        if ( ! function_exists( 'get_option' ) ) {
            return [];
        }
        // 測試版把全部原因存在同一個選項：已不再讀取，看到就刪掉。
        if ( get_option( self::COMMAND_LINE_MISMATCH_OPTION, null ) !== null && function_exists( 'delete_option' ) ) {
            delete_option( self::COMMAND_LINE_MISMATCH_OPTION );
        }
        $notes = self::notes();
        $environment = self::environment();
        $shown = array_filter( $notes, static fn ( array $note, string $cause ): bool => $note['time'] > time() - 3 * 86400
            && ! ( $cause === 'root' && $note['root'] !== '' && $note['root'] === $environment['root'] )
            && ! ( $cause === 'root' && $note['web'] !== '' && $environment['root'] !== '' && $note['web'] !== $environment['root'] )
            && ! ( $cause === 'user' && $note['user'] !== null && $note['user'] === $environment['user'] ), ARRAY_FILTER_USE_BOTH );
        uasort( $shown, static fn ( array $a, array $b ): int => $b['time'] <=> $a['time'] );
        return $shown;
    }

    /** 這個程序的環境：有效使用者（沒有 posix 擴充時是 null）與儲存根目錄的識別。 */
    private static function environment(): array {
        return [ 'user' => function_exists( 'posix_geteuid' ) ? posix_geteuid() : null, 'root' => self::rootIdentity() ];
    }

    /**
     * 所有原因的紀錄。
     *
     * @return array<string,array{time:int,user:?int,root:string,web:string,node:string,base:string}>
     */
    private static function notes(): array {
        $notes = [];
        foreach ( self::NOTE_REASONS as $cause ) {
            $note = self::readNote( $cause );
            if ( $note !== null ) {
                $notes[ $cause ] = $note;
            }
        }
        return $notes;
    }

    /**
     * 讀取一個原因的紀錄（各自的選項）；格式不符時視為沒有紀錄。
     *
     * @return array{time:int,user:?int,root:string,web:string,node:string,base:string}|null
     */
    private static function readNote( string $cause ): ?array {
        $note = function_exists( 'get_option' ) ? get_option( self::COMMAND_LINE_MISMATCH_OPTION . '_' . $cause, null ) : null;
        if ( ! is_array( $note ) || ! is_int( $note['time'] ?? null ) || $note['time'] <= 0 ) {
            return null;
        }
        return [
            'time' => $note['time'],
            'user' => is_int( $note['user'] ?? null ) ? $note['user'] : null,
            'root' => is_string( $note['root'] ?? null ) ? $note['root'] : '',
            'web'  => is_string( $note['web'] ?? null ) ? $note['web'] : '',
            'node' => is_string( $note['node'] ?? null ) ? $note['node'] : '',
            'base' => is_string( $note['base'] ?? null ) ? $note['base'] : '',
        ];
    }

    /** 寫入或刪除（null）一個原因的紀錄；只動這個原因自己的選項，其他命令列同時寫入別的原因時不會互相覆蓋。 */
    private static function writeNote( string $cause, ?array $note ): void {
        $name = self::COMMAND_LINE_MISMATCH_OPTION . '_' . $cause;
        if ( $note === null ) {
            if ( function_exists( 'delete_option' ) ) {
                delete_option( $name );
            }
            return;
        }
        update_option( $name, $note, false );
    }

    /**
     * 設定的儲存根目錄：YS_CACHE_STORAGE_ROOT，沒有設定時是系統暫存目錄。相對路徑不依每個請求的工作目錄解析（PHP 會切換到
     * 被執行的腳本所在的目錄，wp-admin 與 admin-ajax 的請求就用不到前台的儲存區，後台一存檔便卸下提前快取），改依序以網站的
     * 文件根目錄（DOCUMENT_ROOT，網頁請求才有）、WordPress 目錄（ABSPATH）與它的上一層為基準，取第一個能用的位置：WordPress
     * 放在子目錄、index.php 在上一層的網站，前台照舊解析到同一個位置。命令列沒有 DOCUMENT_ROOT，先找網頁記下的那一個儲存根目錄
     * （裝置:inode 相同），兩邊才會用同一份儲存區。都不能用時回傳第一個候選（命令列的提示記下它）。
     */
    private static function storageBase(): string {
        $candidates = self::candidates();
        if ( count( $candidates ) === 1 ) {
            return $candidates[0];
        }
        $web = self::commandLine() ? (string) ( self::webRecord()['root'] ?? '' ) : '';
        if ( $web !== '' ) {
            foreach ( $candidates as $candidate ) {
                $own = self::identity( $candidate );
                if ( $own !== '' && hash_equals( $web, $own ) ) {
                    return $candidate;
                }
            }
        }
        foreach ( $candidates as $candidate ) {
            if ( self::storeIn( $candidate ) !== '' ) {
                return $candidate;
            }
        }
        return $candidates[0];
    }

    /**
     * 設定的儲存根目錄可能的位置（storageBase() 依序挑選）：沒有設定時是系統暫存目錄，絕對路徑就是它本身；相對路徑依序以
     * DOCUMENT_ROOT（網頁請求才有）、WordPress 目錄與它的上一層為基準。
     *
     * @return string[]
     */
    private static function candidates(): array {
        if ( ! defined( 'YS_CACHE_STORAGE_ROOT' ) ) {
            return [ (string) sys_get_temp_dir() ];
        }
        $base = (string) YS_CACHE_STORAGE_ROOT;
        if ( $base === '' || str_starts_with( $base, '/' ) || str_starts_with( $base, '\\' ) || preg_match( '~\A[A-Za-z]:[\\\\/]~', $base ) === 1
            || str_contains( $base, '://' ) ) {
            return [ $base ];
        }
        $wordpress = rtrim( ABSPATH, '/\\' );
        $document = rtrim( (string) ( $_SERVER['DOCUMENT_ROOT'] ?? '' ), '/\\' );
        return array_values( array_unique( array_filter( [
            $document !== '' ? $document . '/' . $base : '',
            $wordpress . '/' . $base,
            dirname( $wordpress ) . '/' . $base,
        ] ) ) );
    }

    /**
     * 儲存區的位置：儲存根目錄存在、可寫，而且位置不在網站目錄裡；不建立、不檢查擁有者。不能用時回傳空字串。
     * 沒有副作用（directory() 會建立儲存區並記下網頁的儲存環境）：網頁請求不讀也不寫任何選項，命令列只讀自動載入的
     * ys_cache_web_store。
     */
    public static function location(): string {
        return self::storeIn( self::storageBase() );
    }

    /** 以 $base 為儲存根目錄時的儲存區位置（規則見 location()）；不能用時回傳空字串。 */
    private static function storeIn( string $base ): string {
        $root = realpath( $base );
        // WP-CLI 等程序的 DOCUMENT_ROOT 是空字串，realpath('') 會回傳目前的工作目錄：在 / 或儲存根目錄執行時，
        // 儲存區會被誤判成在網站目錄裡（回傳空字串，清除時連 drop-in 一起卸下）。沒有 DOCUMENT_ROOT 時改用 WordPress 目錄。
        $document = (string) ( $_SERVER['DOCUMENT_ROOT'] ?? '' );
        $documents = ( $document !== '' ? realpath( $document ) : false ) ?: realpath( ABSPATH );
        if ( ! $root || ! is_writable( $root ) || ! $documents ) {
            return '';
        }

        $name = 'ys-cache-' . hash_hmac( 'sha256', realpath( ABSPATH ) . '|' . get_current_blog_id(), wp_salt( 'auth' ) );
        $directory = $root . DIRECTORY_SEPARATOR . $name;
        $normal = static fn( string $path ): string => rtrim( strtolower( wp_normalize_path( $path ) ), '/' );
        if ( strpos( $normal( $directory ) . '/', $normal( $documents ) . '/' ) === 0 ||
             strpos( $normal( $directory ) . '/', $normal( WP_CONTENT_DIR ) . '/' ) === 0 ) {
            return '';
        }
        return $directory;
    }

    /**
     * 儲存區根本不存在（例如 tmpfs 的 /tmp 重開機清空後，網頁請求還沒建立它）：沒有任何副本可送出，清除不必做任何事。
     * 命令列不一定會建立儲存區（foreignCommandLine()），這時的清除不算失敗，不必卸下 drop-in。
     * 無從判斷時回傳 false（清除照舊卸下 drop-in）：儲存根目錄這個程序寫不進去、看不到裡面，或命令列無法確認它看到的暫存目錄
     * 就是網頁用的那一個（私有的 /tmp 裡同一個路徑是另一個目錄，網頁的儲存區明明存在，命令列卻看不到）。
     */
    public static function missing(): bool {
        $directory = self::location();
        if ( $directory === '' || ( self::commandLine() && ! self::sameRoot() ) ) {
            return false;
        }
        clearstatcache( true, $directory );
        return ! file_exists( $directory ) && ! is_link( $directory );
    }

    /** 儲存根目錄的識別（裝置:inode），取不到時是空字串。 */
    private static function rootIdentity(): string {
        return self::identity( self::storageBase() );
    }

    private static function identity( string $path ): string {
        $root = realpath( $path );
        $stat = $root ? @stat( $root ) : false;
        return is_array( $stat ) ? $stat['dev'] . ':' . $stat['ino'] : '';
    }

    /**
     * 網頁請求記下的儲存環境（WEB_OPTION）。命令列看不到紀錄裡的儲存根目錄時，先向資料庫確認一次（每個程序一次）：物件快取
     * （Redis）裡的可能是舊的，照著它判斷，命令列就用不了網頁的儲存區，下一次清除時還會把 drop-in 卸下。
     */
    private static function webRecord(): array {
        $record = self::cachedRecord();
        if ( ! self::$recordChecked && self::commandLine() && ! self::seesRoot( $record ) ) {
            self::$recordChecked = true;
            self::forgetCachedRecord();
            $record = self::cachedRecord();
        }
        return $record;
    }

    private static function cachedRecord(): array {
        $record = function_exists( 'get_option' ) ? get_option( self::WEB_OPTION, [] ) : [];
        return is_array( $record ) ? $record : [];
    }

    /**
     * 丟掉物件快取裡這筆紀錄的副本：整批自動載入的選項（alloptions），以及兩個請求重疊時 get_option() 另外存下的那一份。
     * 「沒有這個選項」的清單（notoptions）不能刪：其他外掛刪掉的選項也可能留著一份舊值，沒有清單擋著就又被讀到。自動載入的選項
     * 先看整批的，清單是舊的也不影響。
     */
    private static function forgetCachedRecord(): void {
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( 'alloptions', 'options' );
            wp_cache_delete( self::WEB_OPTION, 'options' );
        }
    }

    /** 這個程序看得到紀錄裡的儲存根目錄。不用 rootIdentity()：設定成相對路徑時，storageBase() 就是照紀錄挑其中一個候選。 */
    private static function seesRoot( array $record ): bool {
        $root = (string) ( $record['root'] ?? '' );
        return $root !== '' && in_array( $root, array_map( [ self::class, 'identity' ], self::candidates() ), true );
    }

    /** 這個程序看到的儲存根目錄就是網頁請求記下的那一個；沒有紀錄時無從判斷。 */
    private static function sameRoot(): bool {
        $root = (string) ( self::webRecord()['root'] ?? '' );
        $own = self::rootIdentity();
        return $root !== '' && $own !== '' && hash_equals( $root, $own );
    }

    /** 命令列看到的儲存根目錄與網頁請求記下的不同；沒有紀錄時（例如安裝後還沒有網頁請求）不算不同，與先前的版本相同。 */
    private static function foreignRoot(): bool {
        $root = (string) ( self::webRecord()['root'] ?? '' );
        return $root !== '' && ! self::sameRoot();
    }

    /**
     * 命令列程序：WP-CLI、系統排程以命令列執行的 wp-cron.php，以及任何以 PHP 命令列載入 WordPress 的腳本（自訂的庫存同步、匯入）。
     * 可能是別的使用者，暫存目錄也可能和網頁不同。
     */
    public static function commandLine(): bool {
        return ( defined( 'WP_CLI' ) && WP_CLI ) || in_array( self::$sapi ?? PHP_SAPI, [ 'cli', 'phpdbg' ], true );
    }

    /**
     * 命令列的有效使用者不是網頁使用者（例如 root 或部署帳號）。以網頁請求記下的使用者為準（rememberWeb()）；
     * 還沒有紀錄時（例如安裝後還沒有網頁請求）以 wp-content 的擁有者推斷。無法判斷時（沒有 posix 擴充）視為同一個使用者。
     */
    private static function foreignCommandLine(): bool {
        if ( ! self::commandLine() || ! function_exists( 'posix_geteuid' ) ) {
            return false;
        }
        $user = self::webRecord()['user'] ?? null;
        if ( is_int( $user ) ) {
            return $user !== posix_geteuid();
        }
        $owner = defined( 'WP_CONTENT_DIR' ) ? @fileowner( WP_CONTENT_DIR ) : false;
        return $owner !== false && $owner !== posix_geteuid();
    }

    /** 記下網頁請求的儲存環境：每個程序最多檢查一次，值改變時才寫入（自動載入，命令列讀取時不必多一次查詢）。 */
    private static function rememberWeb(): void {
        if ( self::$webChecked || ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
            return;
        }
        self::$webChecked = true;
        $record = [ 'user' => function_exists( 'posix_geteuid' ) ? posix_geteuid() : null, 'root' => self::rootIdentity() ];
        if ( self::webRecord() !== $record && ! update_option( self::WEB_OPTION, $record, true ) ) {
            // 沒有存成：讀到的可能是物件快取裡的舊副本，資料庫其實沒有這一列，update_option() 以為還在而只做 UPDATE。丟掉副本再寫一次。
            self::forgetCachedRecord();
            update_option( self::WEB_OPTION, $record, true );
        }
    }

    /**
     * 命令列用不了儲存區（directory() 是空字串），網頁卻多半用得了：網頁請求記下過儲存環境，或這個命令列不是網頁的使用者。
     * 停用外掛的期間沒有網頁請求更新紀錄，主機重開機清空 /tmp 或資料夾換過之後，命令列看到的儲存根目錄也會和紀錄不同。
     * 以這種命令列啟用外掛時，快取由下一個網頁請求開始（YSCache::activate()）。
     */
    public static function leftToWeb(): bool {
        return self::commandLine() && ( self::webRecord() !== [] || self::foreignCommandLine() ) && self::directory() === '';
    }

    private static function bucket( string $directory, string $key, bool $create ): string {
        // One hexadecimal digit limits the maximum disk use across this site.
        $bucket = $directory . DIRECTORY_SEPARATOR . $key[0];
        if ( $create && ! is_dir( $bucket ) ) {
            @mkdir( $bucket, 0700 );
        }
        return is_dir( $bucket ) && ! is_link( $bucket ) ? $bucket : '';
    }

    /** 還在壽命之內。修改時間在未來一分鐘以上時（寫入後系統時鐘往回調過），說不出是多久以前寫的，當成過期。 */
    private static function fresh( int $modified, int $ttl ): bool {
        $age = time() - $modified;
        return $age < $ttl && $age >= -60;
    }

    public static function read( string $directory, string $key, int $ttl, ?int &$remaining = null ): ?string {
        $bucket = self::bucket( $directory, $key, false );
        if ( $bucket === '' ) {
            return null;
        }
        $file = $bucket . DIRECTORY_SEPARATOR . $key . '.html';
        clearstatcache( true, $file );
        $modified = is_link( $file ) ? false : @filemtime( $file );
        if ( ! $modified || ! self::fresh( $modified, $ttl ) ) {
            return null;
        }
        $html = @file_get_contents( $file, false, null, 0, self::MAX_BYTES + 1 );
        $remaining = max( 0, $ttl - ( time() - $modified ) );
        return is_string( $html ) && strlen( $html ) <= self::MAX_BYTES && $html !== '' ? $html : null;
    }

    /**
     * 刪除內嵌本機快取裡過期或無效的檔案（YSCachePrune 每小時呼叫），在時間預算內盡量完成。判斷與 read() 完全相同：
     * 修改時間已經超過 $ttl（$shorten 提早失效的頁面，修改時間已在寫入時往前調）、檔案是空的或超過大小上限，read() 都會當成沒有而重新產生，
     * 這些檔案留著沒有用。另外移除一小時以上沒有動的暫存檔（write() 中途失敗的殘留）。只碰儲存區裡單一字元桶底下
     * 「64 位元十六進位 .html」與「.ys- 開頭」的一般檔案，不跟隨 symlink，也不動 .lock、提前快取的 early 資料夾與標籤索引。
     * 與 write() 用同一把桶鎖（拿不到就略過這個桶，下一小時再來），不會刪掉剛寫好的檔。
     */
    public static function prune( string $directory, int $ttl, float $budgetSeconds = 2.0 ): int {
        if ( $directory === '' || is_link( $directory ) || ! is_dir( $directory ) ) {
            return 0;
        }
        $deadline = microtime( true ) + max( 0.1, $budgetSeconds );
        $removed = 0;
        foreach ( glob( $directory . DIRECTORY_SEPARATOR . '[0-9a-f]', GLOB_ONLYDIR ) ?: [] as $bucket ) {
            if ( is_link( $bucket ) ) {
                continue;
            }
            $lock_path = $bucket . DIRECTORY_SEPARATOR . '.lock';
            $lock = is_link( $lock_path ) ? false : @fopen( $lock_path, 'c' );
            if ( ! $lock ) {
                continue;
            }
            try {
                if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
                    continue;
                }
                foreach ( scandir( $bucket ) ?: [] as $name ) {
                    $page = preg_match( '/\A[0-9a-f]{64}\.html\z/', $name ) === 1;
                    if ( ! $page && strncmp( $name, '.ys-', 4 ) !== 0 ) {
                        continue;
                    }
                    if ( microtime( true ) > $deadline ) {
                        return $removed;
                    }
                    $file = $bucket . DIRECTORY_SEPARATOR . $name;
                    clearstatcache( true, $file );
                    if ( is_link( $file ) || ! is_file( $file ) ) {
                        continue;
                    }
                    $modified = @filemtime( $file );
                    $size = @filesize( $file );
                    $stale = $page
                        ? ! $modified || ! self::fresh( $modified, $ttl ) || ! is_int( $size ) || $size === 0 || $size > self::MAX_BYTES
                        : $modified && time() - $modified >= 3600;
                    if ( $stale && @unlink( $file ) ) {
                        $removed++;
                    }
                }
            } finally {
                fclose( $lock );
            }
        }
        return $removed;
    }

    /**
     * 寫入一份頁面。$shorten 是這一頁比設定的壽命少幾秒（頁面裡的 nonce 較早失效）：檔案的修改時間往前調這麼多，read() 就會提早
     * 視為過期，檔案太多時也先被淘汰。修改時間一律由這裡給：資料夾放在檔案伺服器上時，它的時鐘可能和網站不同，快一分鐘以上時 fresh() 會把
     * 剛寫入的頁面當成過期。
     */
    public static function write( string $directory, string $key, string $html, int $shorten = 0 ): void {
        if ( strlen( $html ) > self::MAX_BYTES || $html === '' ) {
            return;
        }
        $bucket = self::bucket( $directory, $key, true );
        if ( $bucket === '' ) {
            return;
        }
        $lock_path = $bucket . DIRECTORY_SEPARATOR . '.lock';
        $lock = is_link( $lock_path ) ? false : @fopen( $lock_path, 'c' );
        if ( ! $lock ) {
            return;
        }
        try {
            if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
                return;
            }
            $target = $bucket . DIRECTORY_SEPARATOR . $key . '.html';
            $files = glob( $bucket . '/*.html' ) ?: [];
            if ( ! in_array( $target, $files, true ) && count( $files ) >= self::MAX_FILES_PER_BUCKET ) {
                usort( $files, static fn( string $a, string $b ): int => (int) @filemtime( $a ) <=> (int) @filemtime( $b ) );
                if ( ! @unlink( $files[0] ) ) {
                    return;
                }
            }
            $temp = @tempnam( $bucket, '.ys-' );
            if ( false === $temp ) {
                return;
            }
            if ( dirname( $temp ) !== $bucket || @file_put_contents( $temp, $html ) !== strlen( $html ) ||
                ( ! @touch( $temp, time() - max( 0, $shorten ) ) && $shorten > 0 ) || ! @rename( $temp, $target ) ) {
                @unlink( $temp );
            }
        } finally {
            fclose( $lock );
        }
    }
}
