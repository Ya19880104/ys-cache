<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 早期 drop-in 與 WordPress 寫入端共用的頁面儲存區（格式 3）。
 *
 * - 位於網站目錄外，目錄 0700、檔案 0600，並檢查擁有者與硬連結數。
 * - 每個 (主機, 路徑, 變體, 另外快取的參數) 一份 gzip 壓縮的完整 HTML，連同允許重播的安全標頭與完整性雜湊。
 * - 全站世代（.epoch）與「群組」世代標記：群組是去掉結尾 /page/N/ 的路徑，清除分類時連同分頁一起失效。
 * - 搜尋結果（網址有 s=，見 searches()）放在自己的桶，字詞再多也擠不掉一般頁面；不屬於路徑的群組，首頁清除時留著。
 * - 讀取不加鎖（所有寫入都以 rename 原子替換，只有 redirectsHere() 直接改一個位元組）；寫入與清除使用排他鎖，寫入前重新比對渲染前的世代快照。
 * - 頁面失效後只讓一個請求重做，其他人這段時間先看舊頁（whileRebuilding()）。副本檔案的修改時間是最後一次確定有效的時間，舊頁以它為限。
 */
final class YSCacheEarlyStore {
    public const MAX_TTL = 43200;
    /**
     * WooCommerce 迷你購物車片段（購物車是空的訪客）的查詢字串：以網站首頁（或語言首頁）的路徑加上它存成 JSON 項目，
     * 與該路徑的頁面同一個清除群組。
     */
    public const FRAGMENTS_QUERY = 'wc-ajax=get_refreshed_fragments';
    /** 搜尋結果的副本最多放這麼久：新上架的內容最晚這時會出現在搜尋結果裡。 */
    public const SEARCH_TTL = 3600;
    /** 另外快取參數正規化後的長度上限（見 YSCacheEarlyRequest::queryParts()）。 */
    public const MAX_QUERY_LENGTH = 1024;
    private const FORMAT = 4;
    /** 可存的頁面大小上限（壓縮前）。 */
    public const MAX_HTML = 2097152;
    private const MAX_STORED = 1048576;
    private const MAX_METADATA = 16384;
    /**
     * 每個桶（一般頁面最多 256 個，搜尋結果 16 個）放幾份副本、合計多少位元組、幾個清除的標記。預設的儲存區在系統暫存目錄，主機上多半是記憶體：合計約 8,000 份、
     * 1 GB。網站指定了自己的儲存根目錄（YS_CACHE_STORAGE_ROOT，磁碟上的資料夾）時約 65,000 份、8 GB，頁面上萬的商店才放得下。
     */
    private const TEMPORARY_LIMITS = [ 'pages' => 32, 'bytes' => 4194304, 'markers' => 64 ];
    private const OWN_ROOT_LIMITS = [ 'pages' => 256, 'bytes' => 33554432, 'markers' => 256 ];
    private const FIRST_PAGE_GENERATION = '00000000000000000000000000000000';
    /** 失效的頁面最多再給人看幾秒：從最後一次確定有效算起，也只在有人重做時（whileRebuilding()）。 */
    private const OLD_COPY_SECONDS = 15;
    /** 訪客命中時，隔這麼多秒才更新一次副本的修改時間。 */
    private const VALID_AGAIN_SECONDS = 5;
    /** 兩台主機共用資料夾時，時鐘差這麼多秒以內算正常；超過就是系統時鐘調過。 */
    private const CLOCK_SLACK = 60;
    /** 見 tookAll()。 */
    private static string $tookAll = '';
    /**
     * 這個請求正在重做的頁面：握著鎖的記號檔、副本的檔案、頁面的鍵與開始時的世代；refused 表示頁面可以存，只是這次沒寫成。
     *
     * @var array{handle:resource,mark:string,page:string,key:string,path:string,query:string,directory:string,generation:?array,refused:bool}|null
     */
    private static ?array $rebuild = null;

    private const PUBLIC_HEADERS = [
        'content-type'                        => 'Content-Type',
        'content-language'                    => 'Content-Language',
        'content-security-policy'             => 'Content-Security-Policy',
        'content-security-policy-report-only' => 'Content-Security-Policy-Report-Only',
        'cross-origin-embedder-policy'        => 'Cross-Origin-Embedder-Policy',
        'cross-origin-opener-policy'          => 'Cross-Origin-Opener-Policy',
        'cross-origin-resource-policy'        => 'Cross-Origin-Resource-Policy',
        'permissions-policy'                  => 'Permissions-Policy',
        'referrer-policy'                     => 'Referrer-Policy',
        'strict-transport-security'           => 'Strict-Transport-Security',
        'vary'                                => 'Vary',
        'x-content-type-options'              => 'X-Content-Type-Options',
        'x-frame-options'                     => 'X-Frame-Options',
        'x-permitted-cross-domain-policies'   => 'X-Permitted-Cross-Domain-Policies',
        'x-robots-tag'                        => 'X-Robots-Tag',
    ];

    /**
     * 可以送出與寫入的路徑。只接受 WordPress 自己產生的寫法：英文字母一律小寫（WordPress 的 slug 是小寫，大小寫不同的網址是同一頁的別名），
     * 也不接受把英數字或 - . _ ~ 編碼的寫法（/%73hop/ 與 /shop/ 是同一頁）。這些別名若各存一份，外人就能任意製造新的鍵、把其他頁面擠出儲存區；
     * 它們照常交給 WordPress，讀取器也不會拿掉它們的追蹤參數。百分比編碼的十六進位大小寫不在此限（canonicalPath() 統一成小寫）。
     */
    public static function validRequestPath( string $path ): bool {
        return strlen( $path ) <= 2048 && preg_match( '#\A/[A-Za-z0-9._~%/-]*\z#', $path )
            && self::validPathForInvalidation( $path )
            && ! preg_match( '~[A-Z]~', (string) preg_replace( '~%[0-9A-Fa-f]{2}~', '', $path ) )
            && ! self::encodesUnreserved( $path )
            && ! preg_match( '~(?:^|/)(?:wp-admin|wp-json|wp-includes|wp-content|feed|trackback)(?:/|$)|\.php(?:/|$)~i', rawurldecode( $path ) );
    }

    /** 把不必編碼的字元（英數字與 - . _ ~）編碼了：WordPress 與瀏覽器不會這樣寫，是同一個網址的別名寫法。 */
    public static function encodesUnreserved( string $value ): bool {
        return str_contains( $value, '%' ) && preg_match( '~%(?:3[0-9]|4[1-9a-f]|5[0-9af]|6[1-9a-f]|7[0-9ae]|2[de])~i', $value ) === 1;
    }

    /**
     * 標準路徑：百分比編碼的十六進位一律小寫，與 WordPress 產生的固定網址相同。
     *
     * RFC 3986 視 %E6 與 %e6 為同一個網址，WordPress 也回應同一頁而不轉址。WordPress 的 HTTP 函式庫（預載的本機回送）、
     * Google 與通訊軟體常送大寫；統一之後，讀取、寫入與預載都對應同一份快取。其他字元（包括英文字母的大小寫）不變。
     */
    public static function canonicalPath( string $path ): string {
        return str_contains( $path, '%' )
            ? (string) preg_replace_callback( '/%[0-9A-Fa-f]{2}/', static fn ( array $octet ): string => strtolower( $octet[0] ), $path )
            : $path;
    }

    /**
     * 另外快取參數的正規化查詢字串：空字串，或 name=value 以 & 相連，名稱只含 [a-z0-9_-]、依名稱排序，
     * 值以小寫十六進位百分比編碼（YSCacheEarlyRequest::queryParts() 產生的格式）。
     */
    public static function validCacheQuery( string $query ): bool {
        if ( $query === '' ) {
            return true;
        }
        if ( strlen( $query ) > self::MAX_QUERY_LENGTH || preg_match( '~%(?![0-9a-f]{2})~', $query )
            || ! preg_match( '#\A[a-z0-9_-]{1,64}=[A-Za-z0-9._~%-]*(?:&[a-z0-9_-]{1,64}=[A-Za-z0-9._~%-]*)*\z#', $query ) ) {
            return false;
        }
        $names = array_map( static fn ( string $pair ): string => explode( '=', $pair, 2 )[0], explode( '&', $query ) );
        $sorted = $names;
        sort( $sorted, SORT_STRING );
        return $names === $sorted && count( array_unique( $names ) ) === count( $names );
    }

    /** 正規化的查詢字串有搜尋字詞（s）：WordPress 一律顯示搜尋結果。 */
    public static function searches( string $query ): bool {
        return preg_match( '~(?:\A|&)s=~', $query ) === 1;
    }

    /** 這個路徑可能有快取項目（能被清除）；不合格的路徑從來不會被寫入。 */
    public static function purgeablePath( string $path ): bool {
        return self::validPathForInvalidation( $path );
    }

    private static function validPathForInvalidation( string $path ): bool {
        return str_starts_with( $path, '/' ) && strlen( $path ) <= 2048 && ! str_contains( $path, '//' )
            && ! preg_match( '~%(?:2f|5c|25|(?![a-f0-9]{2}))~i', $path )
            && ! preg_match( '~[\x00-\x20\x7f?#\\\\;]|(?:^|/)\.{1,2}(?:/|$)~', rawurldecode( $path ) );
    }

    public static function initialize( string $directory ): bool {
        $directory = rtrim( $directory, '/\\' );
        if ( self::directory( $directory ) === null ) {
            $parent = realpath( dirname( $directory ) );
            if ( $directory === '' || $parent === false ||
                ! self::samePath( $directory, $parent . DIRECTORY_SEPARATOR . basename( $directory ) ) ||
                ! self::outsideWordPress( $directory ) || ! @mkdir( $directory, 0700 ) ) {
                return false;
            }
        }
        $directory = self::directory( $directory );
        if ( $directory === null ) {
            return false;
        }
        $lockPath = $directory . '/.lock';
        if ( self::stat( $lockPath ) === false ) {
            $lock = @fopen( $lockPath, 'x+b' );
            if ( $lock !== false ) {
                @chmod( $lockPath, 0600 );
                fclose( $lock );
            }
        }
        return self::locked( $directory, LOCK_EX, static function ( string $directory ): bool {
            $marker = $directory . '/.epoch';
            return self::token( $marker ) !== null ||
                ( self::stat( $marker ) === false && self::rotateEpoch( $directory ) );
        } ) === true;
    }

    /** 渲染前擷取世代，讓同時發生的清除不會被稍後寫入的舊 HTML 蓋回去。 */
    public static function snapshot( string $directory, string $path, string $query = '' ): ?array {
        $directory = self::directory( $directory );
        return $directory === null || ! self::validRequestPath( $path ) ? null : self::generations( $directory, $path, $query );
    }

    /**
     * 寫入一份完整 HTML。
     *
     * @param string     $policy    渲染開始時的主機安全政策檔雜湊；讀取時與當下的政策比對，政策改變後舊項目自動失效。
     * @param float|null $startedAt 請求開始時間（REQUEST_TIME_FLOAT）。之後若有清除，WordPress 可能已讀入清除前的設定，不寫入。
     * @param string     $query     另外快取參數的正規化查詢字串（validCacheQuery()）；同一路徑的每組參數值各存一份，世代仍以路徑分組（搜尋結果除外）。
     * @param array      $language  這一頁的語言依訪客的偏好決定時，讀取器送出前要比對的資料（YSCacheIntegrations::languagePreference()）。
     * @param bool       $carts     購物車有商品的 YS CART 訪客也能看這一份（YSCacheIntegrations::ysCartServesShoppers()）。
     */
    public static function write( string $directory, string $host, string $path, array $snapshot, array $headers, string $html, int $ttl, string $variant, string $policy = '', ?float $startedAt = null, string $query = '', array $language = [], bool $carts = false ): bool {
        $record = self::record( $host, $path, $snapshot, $headers, $html, $ttl, $variant, $policy, $query, $language, $carts );
        if ( $record === null ) {
            return false;
        }
        [ $path, $key, $metadata, $body ] = $record;
        $written = self::locked( $directory, LOCK_EX | LOCK_NB, static function ( string $directory ) use ( $path, $query, $snapshot, $key, $metadata, $body, $startedAt ): bool {
            if ( self::generations( $directory, $path, $query ) !== $snapshot ||
                ( $startedAt !== null && self::changedSince( $directory, $path, $query, $startedAt ) ) ) {
                return false;
            }
            $bucket = self::bucket( $directory, $key, $query );
            if ( ! self::createBucket( $bucket ) ) {
                return false;
            }
            $target = $bucket . '/' . $key . '.page';
            $record = $metadata . "\n" . $body;
            return self::makeRoom( $bucket, $target, strlen( $record ) ) && self::replace( $target, $record );
        } ) === true;
        if ( self::$rebuild !== null && self::$rebuild['key'] === $key ) {
            self::$rebuild['refused'] = ! $written;
            if ( $written ) {
                self::releaseRebuild();
            }
        }
        return $written;
    }

    /** 一份副本放在哪個桶：一般頁面依鍵的前兩個字元，搜尋結果是 s 加上第一個字元。 */
    private static function bucket( string $directory, string $key, string $query ): string {
        return $directory . '/' . ( self::searches( $query ) ? 's' . $key[0] : substr( $key, 0, 2 ) );
    }

    /** 桶裡的份數或合計大小放不下 $target 時，從最久沒人看的副本開始刪到放得下為止；它自己的舊版本會被換掉，不算。刪不掉時不寫入。 */
    private static function makeRoom( string $bucket, string $target, int $size ): bool {
        $limits = self::limits();
        $files = [];
        foreach ( glob( $bucket . '/*.page' ) ?: [] as $file ) {
            $info = $file === $target ? false : self::stat( $file );
            if ( $info !== false ) {
                $files[ $file ] = [ $info['mtime'], $info['size'] ];
                $size += $info['size'];
            }
        }
        if ( count( $files ) >= $limits['pages'] || $size > $limits['bytes'] ) {
            uasort( $files, static fn ( array $left, array $right ): int => $left[0] <=> $right[0] );
            $count = count( $files );
            foreach ( $files as $file => [ , $bytes ] ) {
                if ( $count < $limits['pages'] && $size <= $limits['bytes'] ) {
                    break;
                }
                if ( ! self::safeEntry( $file, 0100000 ) || ! @unlink( $file ) ) {
                    return false;
                }
                --$count;
                $size -= $bytes;
            }
        }
        return true;
    }

    /** @return array{pages:int,bytes:int,markers:int} */
    private static function limits(): array {
        return defined( 'YS_CACHE_STORAGE_ROOT' ) ? self::OWN_ROOT_LIMITS : self::TEMPORARY_LIMITS;
    }

    /**
     * write() 會不會因為回應本身（內容、標頭、大小或鍵的格式）拒絕：false 表示這份回應永遠不會寫入，寫入端標成 BYPASS。
     * 不看儲存區，所以渲染期間被清除、鎖被占住這種下一次請求就會成功的拒絕仍是 true（維持 MISS）。參數與 write() 相同。
     */
    public static function storable( string $host, string $path, array $snapshot, array $headers, string $html, int $ttl, string $variant, string $policy = '', string $query = '', array $language = [], bool $carts = false ): bool {
        return self::record( $host, $path, $snapshot, $headers, $html, $ttl, $variant, $policy, $query, $language, $carts ) !== null;
    }

    /**
     * 要寫入的項目：標準路徑、鍵、第一行的中繼資料與 gzip 壓縮的內容。回應本身不能存時回傳 null。
     *
     * @return array{0:string,1:string,2:string,3:string}|null
     */
    private static function record( string $host, string $path, array $snapshot, array $headers, string $html, int $ttl, string $variant, string $policy, string $query, array $language, bool $carts = false ): ?array {
        // 迷你購物車片段（FRAGMENTS_QUERY）是 JSON，其他一律是完整 HTML：兩種內容只能存在各自的鍵底下。
        $fragments = $query === self::FRAGMENTS_QUERY;
        if ( ! self::validAuthority( $host ) || ! self::validRequestPath( $path ) || ! self::validVariant( $variant ) ||
            ! self::validCacheQuery( $query ) ||
            $ttl < 1 || ! ( $fragments ? self::validFragments( $html ) : self::validHtml( $html ) ) || ! preg_match( '~\A(?:[a-f0-9]{64})?\z~', $policy ) ) {
            return null;
        }
        $safe = self::safeHeaders( $headers, $fragments );
        if ( $safe === null ) {
            return null;
        }
        // 依請求的類型協商的頁面（negotiatedVary()）：副本不存這個 Vary，改記在中繼資料，讀取器據此把 JSON、XML 請求交給 WordPress。
        // safeHeaders() 已確認每一行都是「名稱: 值」的字串。
        $negotiated = ! $fragments && array_filter( $headers, static fn ( string $line ): bool =>
            preg_match( '~\Avary:(.*)\z~i', $line, $parts ) === 1 && self::negotiatedVary( $parts[1] ) ) !== [];
        $headers = $safe;
        $path = self::canonicalPath( $path );
        $body = gzencode( $html, 6 );
        if ( ! is_string( $body ) || strlen( $body ) > self::MAX_STORED ) {
            return null;
        }
        $host = strtolower( $host );
        $now = time();
        // 沒有參數、語言與訪客無關、沒有協商、不給有商品的訪客看的項目不寫 query、language、negotiated 與 carts 欄位。slash 是另一種結尾斜線的網址會不會轉到這一頁，
        // 寫入時還不知道，留一個位元組給 redirectsHere()。
        $metadata = json_encode( [
            'format' => self::FORMAT,
            'host' => $host,
            'path' => $path,
        ] + ( $query === '' ? [] : [ 'query' => $query ] ) + ( $language === [] ? [] : [ 'language' => $language ] ) +
            ( $negotiated ? [ 'negotiated' => true ] : [] ) + ( $carts ? [ 'carts' => true ] : [] ) + [
            'slash' => 0,
            'variant' => $variant,
            'generation' => $snapshot,
            'created' => $now,
            'expires' => $now + min( $ttl, self::MAX_TTL ),
            'headers' => $headers,
            'encoding' => 'gzip',
            'etag' => substr( hash( 'sha256', $html ), 0, 32 ),
            'body_hash' => hash( 'sha256', $body ),
            'policy' => $policy,
        ], JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $metadata ) || strlen( $metadata ) > self::MAX_METADATA ) {
            return null;
        }
        return [ $path, self::entryKey( $host, $path, $variant, $query ), $metadata, $body ];
    }

    /**
     * 讀取可送出的項目。negotiated：這一頁依請求的類型協商（寫入時的 Vary 列出 Accept 或 Content-Type，見 negotiatedVary()）。
     * $visitor：替訪客讀取。有效的副本記下「現在還有效」；失效不到 OLD_COPY_SECONDS 秒的副本也回傳（old 是 true），只能交給
     * whileRebuilding() 決定要不要送出。
     *
     * @return array{headers:array,body:string,encoding:string,etag:string,created:int,expires:int,policy:string,language:array,negotiated:bool,carts:bool,old:bool}|null
     */
    public static function read( string $directory, string $host, string $path, string $variant, string $query = '', bool $visitor = false ): ?array {
        if ( ! self::validAuthority( $host ) || ! self::validRequestPath( $path ) || ! self::validVariant( $variant ) || ! self::validCacheQuery( $query ) ) {
            return null;
        }
        $directory = self::directory( $directory );
        if ( $directory === null ) {
            return null;
        }
        $host = strtolower( $host );
        $path = self::canonicalPath( $path );
        return self::readEntry( $directory, $host, $path, $variant, $query, self::entryKey( $host, $path, $variant, $query ), $visitor );
    }

    /**
     * 頁面失效（被清除或過期）之後只讓一個請求重做，其他人先看舊頁：一群人同時開剛被清掉的首頁時，若每個人都各自重做一次，PHP 會用完
     * 主機的記憶體。回傳要送給這位訪客的副本：
     * - 別人正在重做：舊副本。read() 只給 OLD_COPY_SECONDS 秒內還有效的，所以沒有人會看到失效更久的頁面；超過之後照一般的未命中。
     * - 讀到舊副本之後剛好有人寫好：新的副本。
     * - null：交給 WordPress。$able（這次渲染可能存下來）的請求同時拿到重做的資格，直到寫好（write()）或請求結束（endRebuild()）。
     * 副本旁邊的 .rebuild 檔上鎖表示有人正在重做；那個請求死在半路時由系統立刻放開，下一個請求接手。沒有人等這把鎖。
     * 沒有舊副本、不能上鎖時不保護，與以前相同。
     *
     * @param array $old read() 回傳的舊副本（old 是 true）。
     */
    public static function whileRebuilding( string $directory, string $host, string $path, string $variant, string $query, array $old, bool $able ): ?array {
        $directory = self::directory( $directory );
        if ( $directory === null ) {
            return null;
        }
        $host = strtolower( $host );
        $path = self::canonicalPath( $path );
        $key = self::entryKey( $host, $path, $variant, $query );
        $file = self::bucket( $directory, $key, $query ) . '/' . $key;
        $mark = $file . '.rebuild';
        if ( self::stat( $mark ) !== false && ! self::safeEntry( $mark, 0100000 ) ) {
            return null;
        }
        $mask = umask( 0077 );
        // 只有能存這一頁的請求建立記號（c+）；其他請求在沒有記號時打不開，就是沒有人在重做。
        // e：渲染期間啟動的外部程式（例如圖片壓縮）不會連同檔案代碼把鎖帶走，在請求結束之後還握著。
        $handle = @fopen( $mark, $able ? 'c+be' : 'r+be' );
        umask( $mask );
        if ( $handle === false ) {
            return null;
        }
        $busy = 0;
        if ( ! @flock( $handle, ( $able ? LOCK_EX : LOCK_SH ) | LOCK_NB, $busy ) ) {
            fclose( $handle );
            return $busy === 1 ? $old : null;
        }
        if ( ! $able ) {
            fclose( $handle );
            return null;
        }
        self::$rebuild = [ 'handle' => $handle, 'mark' => $mark, 'page' => $file . '.page', 'key' => $key, 'path' => $path, 'query' => $query,
            'directory' => $directory, 'generation' => self::generations( $directory, $path, $query ), 'refused' => false ];
        $entry = self::readEntry( $directory, $host, $path, $variant, $query, $key );
        if ( $entry !== null ) {
            self::releaseRebuild();
            return $entry;
        }
        // 寫入在 WordPress 的 shutdown（送出輸出緩衝）才發生：結束時再登記一次，排到它後面。
        register_shutdown_function( static function (): void {
            register_shutdown_function( [ self::class, 'endRebuild' ] );
        } );
        return null;
    }

    /**
     * 請求結束，重做的頁面沒有存下來。頁面回答了、但這個答案不能存（找不到、永久轉址、只給這位訪客的內容）：舊頁不對了，不再給任何人看。
     * 其他情況不知道頁面現在的樣子（伺服器錯誤、安全外掛擋下這位訪客、只有他被轉到別的語言、渲染期間又被清除、剛好寫不進去）：由下一個
     * 請求接手，其他人繼續看舊頁，仍以 OLD_COPY_SECONDS 為限。
     */
    public static function endRebuild(): void {
        if ( self::$rebuild === null ) {
            return;
        }
        [ 'page' => $page, 'path' => $path, 'query' => $query, 'directory' => $directory, 'generation' => $generation, 'refused' => $refused ] = self::$rebuild;
        $error = error_get_last();
        $broken = $error !== null && ( $error['type'] & ( E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR ) ) !== 0;
        if ( ! $refused && ! $broken && in_array( http_response_code(), [ 200, 301, 308, 404, 410 ], true ) &&
            self::generations( $directory, $path, $query ) === $generation ) {
            // 改成很久以前就失效。剛好有別人換成新的副本也無妨：下一次命中會更新回來。
            @touch( $page, 1 );
        }
        self::releaseRebuild();
    }

    /** 放開重做的資格，刪掉記號。 */
    private static function releaseRebuild(): void {
        [ 'handle' => $handle, 'mark' => $mark ] = (array) self::$rebuild;
        self::$rebuild = null;
        @unlink( $mark );
        fclose( $handle );
    }

    /**
     * 統計覆蓋率用：有這個路徑與變體、尚未過期且屬於目前世代的項目（指定 $policy 時安全政策也要相同，讀取器才會送出）。
     * 只讀第一行的中繼資料，不讀也不驗證內容；送出前仍由 read() 完整檢查。
     */
    public static function cached( string $directory, string $host, string $path, string $variant, ?string $policy = null, string $query = '' ): bool {
        return self::current( $directory, $host, $path, $variant, $policy, $query ) !== null;
    }

    /**
     * 剛存下的頁面，WordPress 說只差結尾斜線的那個網址會轉到這裡（YSCacheIntegrations::redirectsOtherSlash()，頁面送出之後才問）：記在副本上。
     * 只把中繼資料裡的 0 改成 1：同時讀取的人看到的不是 0 就是 1，剛好被換掉時改到的是舊檔案。$snapshot 是這一頁渲染前的世代；
     * 之後清除過、或已經換成別次的副本時不記。
     */
    public static function redirectsHere( string $directory, string $host, string $path, string $variant, array $snapshot ): bool {
        $now = time();
        $directory = self::directory( $directory );
        if ( $directory === null || ! self::validRequestPath( $path ) || self::generations( $directory, $path, '' ) !== $snapshot ) {
            return false;
        }
        $key = self::entryKey( strtolower( $host ), self::canonicalPath( $path ), $variant, '' );
        $file = self::bucket( $directory, $key, '' ) . '/' . $key . '.page';
        $handle = self::safeEntry( $file, 0100000 ) ? @fopen( $file, 'r+b' ) : false;
        if ( $handle === false ) {
            return false;
        }
        $line = (string) fgets( $handle, self::MAX_METADATA + 2 );
        $data = json_decode( $line, true, 8 );
        // 字串裡的引號在 JSON 裡一定有反斜線，所以這幾個字只會是欄位本身。
        $field = strpos( $line, '"slash":0,' );
        $noted = $field !== false && ( $data['generation'] ?? null ) === $snapshot &&
            fseek( $handle, $field + strlen( '"slash":' ) ) === 0 && fwrite( $handle, '1' ) === 1;
        fclose( $handle );
        if ( $noted ) {
            // 寫入把修改時間變成檔案系統的時鐘，改回網站的（replace()）。取自比對世代之前：這之後才清除的，不會算成清除之後還有效。
            @touch( $file, $now );
        }
        return $noted;
    }

    /**
     * 沒有存這個網址，但只差結尾斜線的那一頁存著、還有效，而且 WordPress 說會從這個網址轉過去（redirectsHere()）：回傳那一頁的路徑。
     * 語言依訪客的偏好決定的頁面除外：WordPress 可能轉到另一個語言。
     */
    public static function otherSlash( string $directory, string $host, string $path, string $variant ): ?string {
        // 首頁沒有另一種寫法：拿掉斜線就不是路徑了，current() 不會有它。
        $bare = rtrim( $path, '/' );
        $other = $bare === $path ? $path . '/' : $bare;
        $data = self::current( $directory, $host, $other, $variant );
        return ( $data['slash'] ?? 0 ) === 1 && ( $data['language'] ?? [] ) === [] ? $other : null;
    }

    /** 目前有效的項目的中繼資料（見 cached()）；沒有、過期或已被清除時回傳 null。 */
    private static function current( string $directory, string $host, string $path, string $variant, ?string $policy = null, string $query = '' ): ?array {
        if ( ! self::validAuthority( $host ) || ! self::validRequestPath( $path ) || ! self::validVariant( $variant ) || ! self::validCacheQuery( $query ) ) {
            return null;
        }
        $directory = self::directory( $directory );
        if ( $directory === null ) {
            return null;
        }
        $host = strtolower( $host );
        $path = self::canonicalPath( $path );
        $key = self::entryKey( $host, $path, $variant, $query );
        $line = self::readHead( self::bucket( $directory, $key, $query ) . '/' . $key . '.page' );
        $data = $line === null || strlen( $line ) > self::MAX_METADATA ? null : json_decode( $line, true, 8 );
        $now = time();
        return is_array( $data ) && ( $data['format'] ?? null ) === self::FORMAT && ( $data['host'] ?? null ) === $host
            && ( $data['path'] ?? null ) === $path && ( $data['query'] ?? '' ) === $query && ( $data['variant'] ?? null ) === $variant
            && is_int( $data['expires'] ?? null ) && $data['expires'] > $now && $data['expires'] <= $now + self::MAX_TTL
            && is_array( $data['generation'] ?? null ) && $data['generation'] === self::generations( $directory, $path, $query )
            && ( $policy === null || ( $data['policy'] ?? null ) === $policy ) ? $data : null;
    }

    private static function readEntry( string $directory, string $host, string $path, string $variant, string $query, string $key, bool $visitor = false ): ?array {
        $file = self::bucket( $directory, $key, $query ) . '/' . $key . '.page';
        // 最後一次確定有效的時間；不是替訪客讀取時是 0，失效的副本就不會回傳。時間都在讀取內容之前取得：這之後才被清除或換掉的，只會算得
        // 比較舊，不會把失效的內容當成剛剛還有效。
        $now = time();
        $valid = $visitor ? ( self::stat( $file ) ?: [ 'mtime' => 0 ] )['mtime'] : 0;
        $record = self::readFile( $file, self::MAX_METADATA + self::MAX_STORED + 1 );
        $newline = $record === null ? false : strpos( $record, "\n" );
        if ( $newline === false || $newline > self::MAX_METADATA ) {
            return null;
        }
        $data = json_decode( substr( $record, 0, $newline ), true, 8 );
        $generation = self::generations( $directory, $path, $query );
        if ( ! is_array( $data ) || $generation === null || ( $data['format'] ?? null ) !== self::FORMAT ||
            ( $data['host'] ?? null ) !== $host || ( $data['path'] ?? null ) !== $path || ( $data['query'] ?? '' ) !== $query ||
            ( $data['variant'] ?? null ) !== $variant ||
            ! is_int( $data['created'] ?? null ) || ! is_int( $data['expires'] ?? null ) ||
            $data['expires'] > $now + self::MAX_TTL || $data['created'] > $now + 60 || ! is_array( $data['generation'] ?? null ) ||
            ! is_array( $data['headers'] ?? null ) || self::safeHeaders( $data['headers'], $query === self::FRAGMENTS_QUERY ) !== $data['headers'] ||
            ! in_array( $data['encoding'] ?? null, [ 'gzip' ], true ) ||
            ! is_string( $data['etag'] ?? null ) || ! preg_match( '~\A[a-f0-9]{32}\z~', $data['etag'] ) ||
            ! is_string( $data['body_hash'] ?? null ) || ! is_array( $data['language'] ?? [] ) || ! is_bool( $data['negotiated'] ?? false ) || ! is_bool( $data['carts'] ?? false ) ||
            ! is_string( $data['policy'] ?? null ) || ! preg_match( '~\A(?:[a-f0-9]{64})?\z~', $data['policy'] ) ) {
            return null;
        }
        $old = $data['expires'] <= $now || $data['generation'] !== $generation;
        // 時間在未來（系統時鐘往回調過）時，說不出它多久以前還有效：差太多就當作沒有舊頁；還有效的副本一樣更新成現在的時間。
        if ( $old && abs( $now - $valid ) > self::OLD_COPY_SECONDS ) {
            return null;
        }
        $body = substr( $record, $newline + 1 );
        if ( $body === '' || ! hash_equals( $data['body_hash'], hash( 'sha256', $body ) ) ) {
            return null;
        }
        if ( $visitor && ! $old && abs( $now - $valid ) > self::VALID_AGAIN_SECONDS ) {
            @touch( $file, $now );
        }
        return [
            'headers' => $data['headers'],
            'body' => $body,
            'encoding' => $data['encoding'],
            'etag' => $data['etag'],
            'created' => $data['created'],
            'expires' => $data['expires'],
            'policy' => $data['policy'],
            'language' => $data['language'] ?? [],
            'negotiated' => ( $data['negotiated'] ?? false ) === true,
            'carts' => ( $data['carts'] ?? false ) === true,
            'old' => $old,
        ];
    }

    /** 這次請求開始之後，全站或此路徑群組（搜尋結果只看全站）被清除過（標記檔修改時間不早於請求開始的那一秒）。 */
    private static function changedSince( string $directory, string $path, string $query, float $startedAt ): bool {
        $second = (int) floor( $startedAt );
        $key = self::groupKey( $path );
        $markers = [ $directory . '/.epoch', ...( self::searches( $query ) ? [] : [ $directory . '/' . substr( $key, 0, 2 ) . '/' . $key . '.generation' ] ) ];
        foreach ( $markers as $marker ) {
            $info = self::stat( $marker );
            if ( $info !== false && $info['mtime'] >= $second ) {
                // 時間在未來：清除之後系統時鐘往回調過，分不出是這次請求之前還是之後清除的。這一次不寫入；標記改成現在的時間，之後的請求
                // 就能寫入，不必等到時鐘走到那個時間。只差一點的是另一台主機寫的，不改：等我們的時鐘走過它。
                if ( $info['mtime'] > time() + self::CLOCK_SLACK ) {
                    @touch( $marker, time() );
                }
                return true;
            }
        }
        return false;
    }

    public static function invalidateAll( string $directory ): bool {
        return self::locked( $directory, LOCK_EX, [ self::class, 'rotateEpoch' ] ) === true;
    }

    /** 清除路徑所屬的群組（含該路徑的所有分頁與裝置變體，見 purgeGroups()）。 */
    public static function invalidatePath( string $directory, string $path ): bool {
        self::$tookAll = '';
        if ( ! self::validPathForInvalidation( $path ) ) {
            return false;
        }
        foreach ( self::purgeGroups( $path ) as $group ) {
            if ( ! self::invalidateGroup( $directory, hash( 'sha256', $group ) ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * 最近一次 invalidatePath() 不只清了那一頁，而是清掉整個儲存區：'pages' 是逐頁清除的網址多到標記放不下，'folder' 是桶或標記寫不進去。
     * 其他時候是空字串。YSCacheEarly::invalidate() 據此記進清除全站的清單（YSCacheClears）。
     */
    public static function tookAll(): string {
        return self::$tookAll;
    }

    private static function takeAll( string $directory, string $reason ): bool {
        if ( ! self::rotateEpoch( $directory ) ) {
            return false;
        }
        self::$tookAll = $reason;
        return true;
    }

    /**
     * 刪掉一份搜尋結果：它顯示的內容改變了（YSCacheTagIndex）。沒有世代標記擋住還在渲染的那一份，標籤索引等它存好之後會再查一次。
     * 其他頁面只能以 invalidatePath() 清除，回傳 false。
     */
    public static function remove( string $directory, string $host, string $path, string $variant, string $query = '' ): bool {
        $key = self::entryKey( strtolower( $host ), self::canonicalPath( $path ), $variant, $query );
        return self::searches( $query ) && self::locked( $directory, LOCK_EX, static function ( string $directory ) use ( $key, $query ): bool {
            $file = self::bucket( $directory, $key, $query ) . '/' . $key . '.page';
            return self::stat( $file ) === false || ( self::safeEntry( $file, 0100000 ) && @unlink( $file ) );
        } ) === true;
    }

    /**
     * 清除一個路徑時要清的群組。路徑最後一段是數字時（數字 slug 的內容、/2026/09/ 這類日期彙整），groupPath() 連這一段也去掉，
     * 它自己的分頁與留言分頁（/24680/2/、/2026/09/page/2/）卻在以它為名的群組：一併清除。
     *
     * @return string[]
     */
    public static function purgeGroups( string $path ): array {
        $groups = [ self::groupPath( $path ) ];
        $trimmed = rtrim( $path, '/' );
        if ( preg_match( '~/[0-9]+\z~', $trimmed ) ) {
            $groups[] = self::groupPath( $trimmed . '/2' );
        }
        return array_values( array_unique( $groups ) );
    }

    private static function invalidateGroup( string $directory, string $key ): bool {
        return self::locked( $directory, LOCK_EX, static function ( string $directory ) use ( $key ): bool {
            // 上一次全站清除的時間在未來（清除時系統時鐘走快，之後調回來）：先改成現在。之後留下的標記就不會比它早 CLOCK_SLACK 秒以上，下面回收
            // 標記時才不會把全站清除之後的當成之前的。既有的標記這一次還分不出來，所以這一次不看它。
            $cleared = self::stat( $directory . '/.epoch' );
            if ( $cleared !== false && $cleared['mtime'] > time() + self::CLOCK_SLACK ) {
                @touch( $directory . '/.epoch', time() );
                $cleared = false;
            }
            $bucket = $directory . '/' . substr( $key, 0, 2 );
            if ( ! self::createBucket( $bucket ) ) {
                return self::takeAll( $directory, 'folder' );
            }
            $marker = $bucket . '/' . $key . '.generation';
            if ( self::stat( $marker ) === false && count( glob( $bucket . '/*.generation' ) ?: [] ) >= self::limits()['markers'] ) {
                // 桶裡的標記滿了：先回收用不到的。超過最長效期（再加一小時）沒有更新的，在它之前寫入的項目都已過期；比上一次全站清除早
                // CLOCK_SLACK 秒以上的，在它之前寫入的項目世代早就不同。刪掉它不會讓舊副本復活；之後寫入的項目世代
                // 對不上，最多多一次 MISS。寫入中的回應會在 write() 比對世代時被擋下。少了第二種，一次更新上萬個商品的商店每滿一個桶就
                // 再清一次全站。
                $cutoff = max( time() - self::MAX_TTL - 3600, $cleared !== false ? $cleared['mtime'] - self::CLOCK_SLACK : 0 );
                foreach ( glob( $bucket . '/*.generation' ) ?: [] as $old ) {
                    $info = self::stat( $old );
                    if ( $info !== false && $info['mtime'] < $cutoff && self::safeEntry( $old, 0100000 ) ) {
                        @unlink( $old );
                    }
                }
            }
            if ( self::stat( $marker ) === false && count( glob( $bucket . '/*.generation' ) ?: [] ) >= self::limits()['markers'] ) {
                // 仍然是滿的：其餘標記可能還有對應的項目，不能直接遺忘，改為全站換代後再清空。
                if ( ! self::takeAll( $directory, 'pages' ) ) {
                    return false;
                }
                foreach ( glob( $bucket . '/*.generation' ) ?: [] as $old ) {
                    if ( ! self::safeEntry( $old, 0100000 ) || ! @unlink( $old ) ) {
                        return false;
                    }
                }
                return true;
            }
            return self::replace( $marker, bin2hex( random_bytes( 16 ) ) ) || self::takeAll( $directory, 'folder' );
        } ) === true;
    }

    /**
     * 刪除過期或世代失效的項目，以及殘留的暫存檔；在時間預算內盡量完成。看不完時，每次從隨機的桶開始，後面的桶才輪得到。
     * 失效不到 OLD_COPY_SECONDS 秒的留到下一次：有人重做時還要給其他訪客看（whileRebuilding()）。時間在未來的（系統時鐘往回調過）一樣刪除：
     * 留著的話，時鐘走到那個時間、擋住它的標記也已經回收時，它又會變成有效的。
     */
    public static function prune( string $directory, float $budgetSeconds = 5.0 ): int {
        $directory = self::directory( $directory );
        if ( $directory === null ) {
            return 0;
        }
        $deadline = microtime( true ) + max( 0.1, $budgetSeconds );
        $removed = 0;
        $buckets = glob( $directory . '/[0-9a-fs][0-9a-f]', GLOB_ONLYDIR ) ?: [];
        $start = random_int( 0, max( 0, count( $buckets ) - 1 ) );
        foreach ( [ ...array_slice( $buckets, $start ), ...array_slice( $buckets, 0, $start ) ] as $bucket ) {
            if ( ! self::safeEntry( $bucket, 0040000 ) ) {
                continue;
            }
            $pending = $bucket . '/.pending';
            $info = self::stat( $pending );
            if ( $info !== false && $info['mtime'] < time() - 3600 && self::safeEntry( $pending, 0100000 ) && @unlink( $pending ) ) {
                $removed++;
            }
            foreach ( glob( $bucket . '/*.page' ) ?: [] as $file ) {
                if ( microtime( true ) > $deadline ) {
                    return $removed;
                }
                $head = self::readHead( $file );
                $data = $head === null ? null : json_decode( $head, true, 8 );
                $stale = ! is_array( $data ) || ( $data['format'] ?? null ) !== self::FORMAT ||
                    ! is_int( $data['expires'] ?? null ) || $data['expires'] <= time() || $data['expires'] > time() + self::MAX_TTL ||
                    ! is_string( $data['path'] ?? null ) || ! self::validRequestPath( $data['path'] ) ||
                    ! is_string( $data['query'] ?? '' ) || ! self::validCacheQuery( $data['query'] ?? '' ) ||
                    $data['generation'] !== self::generations( $directory, $data['path'], $data['query'] ?? '' );
                if ( $stale && abs( time() - ( self::stat( $file ) ?: [ 'mtime' => 0 ] )['mtime'] ) > self::OLD_COPY_SECONDS && self::safeEntry( $file, 0100000 ) && @unlink( $file ) ) {
                    $removed++;
                }
            }
            // 重做到一半就中斷的請求留下的記號（whileRebuilding()）。
            foreach ( glob( $bucket . '/*.rebuild' ) ?: [] as $marker ) {
                $info = self::stat( $marker );
                if ( $info !== false && $info['mtime'] < time() - 3600 && @unlink( $marker ) ) {
                    $removed++;
                }
            }
        }
        return $removed;
    }

    /** 移除 0.1 版留下的單字元桶、render 標記與 pixel 狀態檔（格式 2 永遠不會再被讀取）。 */
    public static function purgeLegacy( string $directory ): void {
        $directory = self::directory( $directory );
        if ( $directory === null ) {
            return;
        }
        foreach ( [ '/.pixel-key', '/.pixel-warm.json', '/.pixel-warm.lock' ] as $name ) {
            if ( self::safeEntry( $directory . $name, 0100000 ) ) {
                @unlink( $directory . $name );
            }
        }
        foreach ( glob( $directory . '/[0-9a-f]', GLOB_ONLYDIR ) ?: [] as $bucket ) {
            if ( ! self::safeEntry( $bucket, 0040000 ) ) {
                continue;
            }
            foreach ( [ '*.page', '*.generation', '*.render', '.pending' ] as $pattern ) {
                foreach ( glob( $bucket . '/' . $pattern ) ?: [] as $file ) {
                    if ( self::safeEntry( $file, 0100000 ) ) {
                        @unlink( $file );
                    }
                }
            }
            @rmdir( $bucket );
        }
    }

    /** 管理介面用的概況：項目數與佔用位元組（不驗證內容）。 */
    public static function stats( string $directory ): array {
        $directory = self::directory( $directory );
        $entries = 0;
        $bytes = 0;
        if ( $directory !== null ) {
            foreach ( glob( $directory . '/[0-9a-fs][0-9a-f]/*.page' ) ?: [] as $file ) {
                $entries++;
                $bytes += (int) @filesize( $file );
            }
        }
        return [ 'entries' => $entries, 'bytes' => $bytes ];
    }

    /** 首頁幾乎每次改內容都會清除，搜尋網址（/?s=…）的路徑也是首頁：搜尋結果只跟著全站世代，不看路徑的群組。 */
    private static function generations( string $directory, string $path, string $query = '' ): ?array {
        $key = self::groupKey( $path );
        $bucket = $directory . '/' . substr( $key, 0, 2 );
        if ( self::stat( $bucket ) !== false && ! self::safeEntry( $bucket, 0040000 ) ) {
            return null;
        }
        $epoch = self::token( $directory . '/.epoch' );
        $page = self::searches( $query ) ? self::FIRST_PAGE_GENERATION : self::token( $bucket . '/' . $key . '.generation', self::FIRST_PAGE_GENERATION );
        return $epoch === null || $page === null ? null : [ 'epoch' => $epoch, 'page' => $page ];
    }

    private static function token( string $file, ?string $absent = null ): ?string {
        if ( self::stat( $file ) === false ) {
            return $absent;
        }
        $value = self::readFile( $file, 32 );
        return $value !== null && preg_match( '~\A[a-f0-9]{32}\z~', $value ) ? $value : null;
    }

    private static function rotateEpoch( string $directory ): bool {
        return self::replace( $directory . '/.epoch', bin2hex( random_bytes( 16 ) ) );
    }

    /** 路徑不含 ? 與換行，參數接在變體之後也不會與其他項目混淆；沒有參數的鍵與舊版相同。 */
    private static function entryKey( string $host, string $path, string $variant, string $query = '' ): string {
        return hash( 'sha256', $host . "\n" . $path . "\n" . $variant . ( $query === '' ? '' : "\n?" . $query ) );
    }

    /**
     * 群組：解碼、英文字母轉小寫（WordPress 的 slug 一律小寫，大小寫不同的網址仍回應同一頁），
     * 再去掉結尾的 /page/N、/comment-page-N 與文章分頁 /N，讓這些網址與主頁共用同一個世代、一起被清除。
     * 只轉換 ASCII 字母：strtolower 會受 locale 影響，WordPress 載入前後算出的鍵必須一致。
     */
    public static function groupPath( string $path ): string {
        $path = strtr( rtrim( rawurldecode( $path ), '/' ), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
        $path = (string) preg_replace( '~(?:/page/[0-9]+|/comment-page-[0-9]+|/[0-9]+)\z~', '', $path );
        return $path === '' ? '/' : $path;
    }

    private static function groupKey( string $path ): string {
        return hash( 'sha256', self::groupPath( $path ) );
    }

    private static function validAuthority( string $host ): bool {
        return preg_match( '~\A(?:\[[0-9a-f:.]+\]|[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?)(?::([1-9][0-9]{0,4}))?\z~i', $host, $parts )
            && ( ! isset( $parts[1] ) || (int) $parts[1] <= 65535 );
    }

    private static function validVariant( string $variant ): bool {
        return preg_match( '~\A[a-z0-9_-]{1,48}\z~', $variant ) === 1;
    }

    /**
     * 只存完整 HTML 文件。CSP nonce 屬於單次回應，不能共用（responseNonce()）。
     * YS CART 開多溫層的網站，每一頁的迷你購物車都印分區屬性：還沒有購物車的訪客一律是 default 與 0（購物車一建立，世代就從 1 開始），
     * 人人相同，可以共用；其他的值屬於單一訪客。壓縮 HTML 的外掛可能拿掉屬性之間的空白，前一個屬性的引號後面緊接著也算。
     * data-*nonce 屬性允許共用：寫入端只接受無 session 請求，這些都是所有訪客相同的 uid 0 nonce，壽命也低於 12 小時。
     */
    private static function validHtml( string $html ): bool {
        return strlen( $html ) <= self::MAX_HTML &&
            preg_match( '~<!doctype\s+html|<html(?:\s|>)~i', substr( $html, 0, 4096 ) ) === 1 &&
            preg_match( '~</html\s*>~i', substr( $html, -8192 ) ) === 1 &&
            ! self::responseNonce( $html ) &&
            preg_match( '~["\'\s]data-ys-ec-partition-(?:key(?!="default")|generation(?!="0"))\s*=~i', $html ) === 0;
    }

    /**
     * 頁面帶著只屬於這一次回應的 CSP nonce：內嵌的 <script>、<style> 帶 nonce 屬性，或以 <meta> 宣告帶 nonce 的 CSP。
     * 用 nonce 型 CSP 的網站每頁都有內嵌的程式碼與樣式（WordPress 自己就會印出），所以網頁伺服器送出、WordPress 看不到的 CSP 標頭也擋得下。
     * 外部腳本或樣式表上的固定 nonce（例如 Facebook 粉絲專頁的嵌入碼）在沒有 nonce 型 CSP 的網站沒有作用，不算。
     * 回應標頭裡帶 nonce- 的 CSP 由標頭的檢查處理（safeHeaders()、YSCache::headersAllowCache()）。
     */
    public static function responseNonce( string $html ): bool {
        if ( stripos( $html, 'nonce' ) === false ) {
            return false;
        }
        // 屬性值可能含有「>」，也可能少了引號：以引號分段與只看到第一個「>」兩種方式各找一次，任一種看到就算。
        foreach ( [ '~<(script|style|meta)(?=[\s/>])((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>~i', '~<(script|style|meta)(?=[\s/>])([^>]*+)>~i' ] as $pattern ) {
            preg_match_all( $pattern, $html, $tags, PREG_SET_ORDER );
            foreach ( $tags as $tag ) {
                if ( self::nonceTag( strtolower( $tag[1] ), $tag[2] ) ) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function nonceTag( string $tag, string $attributes ): bool {
        if ( $tag === 'meta' ) {
            return preg_match( '~http-equiv\s*=\s*["\']?\s*content-security-policy~i', $attributes ) === 1 && stripos( $attributes, 'nonce-' ) !== false;
        }
        // 只看屬性名稱：引號裡的值（例如 data-note="src=…"）不算。
        $names = (string) preg_replace( '~"[^"]*+"|\'[^\']*+\'~', '""', $attributes );
        return preg_match( '~(?:\A|[\s/])nonce\s*=~i', $names ) === 1 && ( $tag === 'style' || preg_match( '~(?:\A|[\s/])src\s*=~i', $names ) !== 1 );
    }

    /**
     * Vary 只列出 Accept-Encoding、Accept 與 Content-Type：已連線的 Jetpack 在每個前台頁面送出 Vary: accept, content-type
     * （Request::is_frontend()，JSON、XML 請求另有回應）。寫入端只存一般瀏覽器請求的 HTML（YSCacheEarlyRequest::dataRequest() 的請求
     * 不寫入，擷取時 Accept 固定為 HTML），所以同一份副本不會因這些請求標頭而不同；讀取器也不把列出 Accept、Content-Type 的頁面
     * 送給這種請求（negotiatedVary()）。其他值（Cookie、User-Agent、Accept-Language、Origin、*）表示回應依訪客而變，不寫入。
     */
    public static function shareableVary( string $value ): bool {
        $tokens = array_filter( (array) preg_split( '~\s*,\s*~', strtolower( trim( $value ) ) ), static fn ( $token ): bool => $token !== '' );
        return array_diff( $tokens, [ 'accept-encoding', 'accept', 'content-type' ] ) === [];
    }

    /**
     * Vary 列出 Accept 或 Content-Type：同一個網址可能依請求的類型回別的格式（ActivityPub 對 Mastodon 這類 JSON 請求回 JSON，
     * Jetpack 另有 JSON、XML 回應）。提前快取記下這件事，讀取器把 JSON、XML 請求交給 WordPress；不一定依這些標頭分開存放的
     * 其他共用快取層（LiteSpeed、Nginx、CDN）照 beta.5 不接收這種頁面（YSCache::headersAllowCache()）。
     */
    public static function negotiatedVary( string $value ): bool {
        return array_intersect( (array) preg_split( '~\s*,\s*~', strtolower( trim( $value ) ) ), [ 'accept', 'content-type' ] ) !== [];
    }

    /**
     * 空購物車的迷你購物車片段回應：JSON 物件，fragments 是物件，cart_hash 是空的（購物車有商品時帶雜湊），沒有錯誤，
     * 也沒有每次回應不同的 nonce 屬性。
     */
    private static function validFragments( string $json ): bool {
        // TranslatePress 的翻譯標記（#!trpst#…#!trpen#）只在它自己的輸出緩衝裡拿掉：帶著標記的內容是處理前的回應，不能送給訪客。
        if ( $json === '' || strlen( $json ) > self::MAX_HTML || self::responseNonce( $json ) ||
            preg_match( '~data-ys-ec-partition-(?:key|generation)\s*=~i', $json ) === 1 || str_contains( $json, '#!trpst#' ) || str_contains( $json, '#!trpen#' ) ) {
            return false;
        }
        $data = json_decode( $json, true, 16 );
        return is_array( $data ) && is_array( $data['fragments'] ?? null ) && ( $data['cart_hash'] ?? '' ) === '' && ! array_key_exists( 'error', $data );
    }

    /** $json：迷你購物車片段的項目，Content-Type 必須是 application/json（其他項目必須是 text/html）。 */
    private static function safeHeaders( array $headers, bool $json = false ): ?array {
        $safe = [];
        $seen = [];
        foreach ( $headers as $line ) {
            if ( ! is_string( $line ) || ! preg_match( '~\A([a-z0-9-]{1,64}):([^\x00-\x1f\x7f]*)\z~i', $line, $parts ) ) {
                return null;
            }
            $name = strtolower( $parts[1] );
            $value = trim( $parts[2] );
            if ( in_array( $name, [
                'set-cookie', 'set-cookie2', 'clear-site-data', 'location', 'refresh', 'content-disposition',
                'www-authenticate', 'proxy-authenticate', 'authentication-info', 'proxy-authentication-info',
                'x-accel-redirect', 'x-sendfile', 'content-encoding', 'content-length', 'content-range',
            ], true ) || ( $name === 'pragma' && stripos( $value, 'no-cache' ) !== false ) ||
                ( $name === 'vary' && ! self::shareableVary( $value ) ) ||
                ( $name === 'content-type' && ! preg_match( '~\A' . ( $json ? 'application/json' : 'text/html' ) . '(?:\s*;\s*charset\s*=\s*(?:"[a-z0-9._-]+"|[a-z0-9._-]+))?\z~i', $value ) ) ||
                ( str_starts_with( $name, 'content-security-policy' ) && stripos( $value, 'nonce-' ) !== false ) ) {
                return null;
            }
            // 只因 Accept、Content-Type 而變的 Vary（shareableVary()）不存，改記在中繼資料（record() 的 negotiated）：
            // 讀取器命中時送出自己的 Vary: Accept-Encoding。
            if ( ! isset( self::PUBLIC_HEADERS[ $name ] ) || ( $name === 'vary' && strcasecmp( $value, 'Accept-Encoding' ) !== 0 ) ) {
                continue;
            }
            $line = self::PUBLIC_HEADERS[ $name ] . ': ' . $value;
            if ( $value === '' || strlen( $value ) > 8192 ) {
                return null;
            }
            if ( isset( $seen[ $name ] ) && ! in_array( $name, [ 'content-security-policy', 'content-security-policy-report-only', 'permissions-policy' ], true ) ) {
                // 外掛以 header( …, false ) 再送一次同一行：只存一行。同一個標頭有兩個不同的值時不知道瀏覽器用哪一個，不寫入。
                if ( in_array( $line, $safe, true ) ) {
                    continue;
                }
                return null;
            }
            $safe[] = $line;
            $seen[ $name ] = true;
        }
        return isset( $seen['content-type'] ) ? $safe : null;
    }

    private static function locked( string $directory, int $flags, callable $action ): mixed {
        $directory = self::directory( $directory );
        if ( $directory === null || ! self::safeEntry( $directory . '/.lock', 0100000 ) ) {
            return null;
        }
        $handle = @fopen( $directory . '/.lock', 'r+b' );
        if ( $handle === false ) {
            return null;
        }
        try {
            return @flock( $handle, $flags ) ? $action( $directory ) : null;
        } finally {
            fclose( $handle );
        }
    }

    private static function directory( string $directory ): ?string {
        $directory = rtrim( $directory, '/\\' );
        if ( $directory === '' || ! self::safeEntry( $directory, 0040000 ) ) {
            return null;
        }
        $resolved = realpath( $directory );
        return $resolved !== false && self::samePath( $resolved, $directory ) && self::outsideWordPress( $resolved )
            ? $resolved : null;
    }

    private static function samePath( string $left, string $right ): bool {
        return self::normalizePath( $left ) === self::normalizePath( $right );
    }

    private static function normalizePath( string $path ): string {
        $path = rtrim( str_replace( '\\', '/', $path ), '/' );
        return DIRECTORY_SEPARATOR === '/' ? $path : strtolower( $path );
    }

    private static function outsideWordPress( string $directory ): bool {
        $directory = self::normalizePath( $directory ) . '/';
        if ( realpath( ABSPATH ) === false ) {
            return false;
        }
        foreach ( [ ABSPATH, defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '', $_SERVER['DOCUMENT_ROOT'] ?? '' ] as $webRoot ) {
            $root = $webRoot === '' ? false : realpath( $webRoot );
            if ( $root !== false && str_starts_with( $directory, self::normalizePath( $root ) . '/' ) ) {
                return false;
            }
        }
        return true;
    }

    private static function createBucket( string $directory ): bool {
        if ( self::stat( $directory ) === false ) {
            @mkdir( $directory, 0700 );
        }
        return self::safeEntry( $directory, 0040000 );
    }

    private static function stat( string $path ): array|false {
        clearstatcache( true, $path );
        return @lstat( $path );
    }

    private static function safeEntry( string $path, int $type ): bool {
        $stat = self::stat( $path );
        $permissions = $type === 0040000 ? 0700 : 0600;
        return $stat !== false && ( $stat['mode'] & 0170000 ) === $type &&
            ( DIRECTORY_SEPARATOR !== '/' || ( ( $stat['mode'] & 0777 ) === $permissions && ( $type !== 0100000 || $stat['nlink'] === 1 ) ) ) &&
            ( ! function_exists( 'posix_geteuid' ) || $stat['uid'] === posix_geteuid() );
    }

    private static function readFile( string $file, int $limit ): ?string {
        if ( ! self::safeEntry( $file, 0100000 ) ) {
            return null;
        }
        $value = @file_get_contents( $file, false, null, 0, $limit + 1 );
        return is_string( $value ) && strlen( $value ) <= $limit ? $value : null;
    }

    private static function readHead( string $file ): ?string {
        if ( ! self::safeEntry( $file, 0100000 ) ) {
            return null;
        }
        $handle = @fopen( $file, 'rb' );
        if ( $handle === false ) {
            return null;
        }
        $line = fgets( $handle, self::MAX_METADATA + 2 );
        fclose( $handle );
        return is_string( $line ) ? rtrim( $line, "\n" ) : null;
    }

    /**
     * 所有呼叫端都持有同一把排他鎖，因此每個目錄只需一個暫存檔。修改時間是網站自己的時鐘：標記與副本的時間都拿來和 time() 比較，資料夾放在
     * 檔案伺服器上時，它的時鐘可能比網站快（清除之後一直存不進去）或慢（擋不住清除之前就開始渲染的請求）。
     */
    private static function replace( string $target, string $value ): bool {
        $stage = dirname( $target ) . '/.pending';
        if ( ( self::stat( $target ) !== false && ! self::safeEntry( $target, 0100000 ) ) ||
            ( self::stat( $stage ) !== false && ( ! self::safeEntry( $stage, 0100000 ) || ! @unlink( $stage ) ) ) ) {
            return false;
        }
        $handle = @fopen( $stage, 'x+b' );
        if ( $handle === false ) {
            return false;
        }
        $written = @chmod( $stage, 0600 ) && @fwrite( $handle, $value ) === strlen( $value ) && @fflush( $handle );
        fclose( $handle );
        @touch( $stage, time() );
        if ( $written && @rename( $stage, $target ) ) {
            return true;
        }
        @unlink( $stage );
        return false;
    }
}
