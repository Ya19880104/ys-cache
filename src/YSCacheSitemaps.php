<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 預載的 sitemap 來源，對應 WP Rocket「預載快取」的自動偵測 sitemap。其他預載對象直接列舉網站內容，不必經過 sitemap；
 * 這裡補上 sitemap 裡、但不屬於任何預載對象的網址（例如作者頁與外掛自訂的頁面），排在預載清單最後。
 *
 * - 偵測：robots.txt 的 Sitemap: 行與 WordPress 內建 sitemap（開啟時），再經 ys_cache_preload_sitemaps 篩選器；都沒有時依序試
 *   網站位址底下的 sitemap_index.xml、sitemap.xml、sitemaps.xml、wp-sitemap.xml，用第一個讀得到的。只讀網站本身主機的網址。
 * - 讀取：和預載一樣以本機回送的 HTTP 請求取得，不帶 cookie。sitemap 索引逐層展開；檔名看得出是文章、頁面、商品、分類等其他
 *   預載對象已經列舉的內容時不下載。網址以 YSCachePreload::itemGroup() 分類，只留下判斷不出分組的網址；.kml、.pdf、影音、
 *   壓縮檔等常見的非網頁檔案不列入。
 * - 結果存成暫存資料 12 小時（讀取失敗時 1 小時），只在 WP-Cron 或 WP-CLI 的整批預載時重新讀取；儲存設定時清掉，下一次整批
 *   預載重新讀取。下載的檔案數、大小與時間都有上限，不拖住預載。
 */
final class YSCacheSitemaps {
    public const TRANSIENT = 'ys_cache_preload_sitemaps';
    private const TTL = 43200;
    private const RETRY_TTL = 3600;
    /** 每次最多下載的檔案數（含 robots.txt 與試探的位置）、每個檔案的大小上限、最多檢查的網址數與時間。 */
    private const MAX_FILES = 50;
    private const MAX_BYTES = 10485760;
    private const MAX_LOCS = 20000;
    private const TIMEOUT = 10;
    private const BUDGET_SECONDS = 20.0;
    private const MAX_ERROR_LENGTH = 300;
    /** 沒有其他線索時試探的位置（Yoast、Rank Math；AIOSEO、The SEO Framework、Jetpack；SEOPress；WordPress 內建）。 */
    private const PROBES = [ 'sitemap_index.xml', 'sitemap.xml', 'sitemaps.xml', 'wp-sitemap.xml' ];
    /**
     * sitemap 列出、但不是網頁的常見檔案（例如 Local SEO 外掛的 /locations.kml、文件、圖片、影音、壓縮檔與安裝檔）：寫入端只存
     * HTML，預載它們一定失敗，大檔案還白白下載。WP Rocket 預載同樣拒絕 php、xml、xsl、kml。WordPress 的 slug 不含「.」；.html
     * 結尾的網頁不在此列。這裡沒列到的大檔案由預載請求的回應大小上限保護（YSCachePreload::requestArgs()）。
     */
    private const NOT_PAGE = '~\.(?:xml|xsl|kml|kmz|rss|atom|rdf|txt|json|csv|ics|vcf|pdf|rtf|epub|docx?|xlsx?|pptx?|od[tsp]|zip|gz|tgz|tar|bz2|xz|7z|rar'
        . '|exe|msi|dmg|iso|apk|jpe?g|png|gif|webp|avif|svg|ico|bmp|tiff?|heic|psd|mp[34]|m4[av]|mpe?g|webm|mov|avi|mkv|wmv|flv|ogv|3gp|wav|flac|og[ga]|aac|wma'
        . '|css|js|woff2?|ttf|otf|eot)\z~i';

    /** 這次請求已讀到的結果：整批預載一次執行會計算好幾次清單，只讀一次。 */
    private static ?array $memo = null;

    /**
     * sitemap 裡其他預載對象沒有涵蓋的網址（標準預載項目），最多 $limit 個，略過 $known 裡已經列入的項目與符合 $exclude
     * 規則（排除路徑與「不預載這些頁面」，YSCachePreload::excluded() 的寫法）的項目：排除的網址不占名額。
     *
     * @param array<string,mixed> $known 預載清單裡已有的項目（鍵）。
     * @return string[]
     */
    public static function pages( string $host, int $limit, array $known = [], string $exclude = '' ): array {
        if ( $limit <= 0 || $host === '' ) {
            return [];
        }
        $pages = [];
        foreach ( self::data( $host, $known )['pages'] as $page ) {
            if ( count( $pages ) >= $limit ) {
                break;
            }
            if ( ! isset( $known[ $page ] ) && self::kept( $page, $exclude ) ) {
                $pages[] = $page;
            }
        }
        return $pages;
    }

    /**
     * 設定頁顯示的頁數：上次讀到的頁面（status() 的 pages）中，目前的排除路徑與「不預載這些頁面」沒有排除的數量，判斷與
     * pages() 相同。存下的頁面沒有套用規則（規則在使用時才套用），所以儲存設定或匯入規則後不必等重新讀取，數字就對得上。
     *
     * @param string[]            $pages
     * @param array<string,mixed> $settings
     */
    public static function listedCount( array $pages, array $settings ): int {
        $exclude = YSCachePreload::excludeRules( $settings );
        return count( array_filter( $pages, static fn ( $page ): bool => is_string( $page ) && self::kept( $page, $exclude ) ) );
    }

    /** 存下的頁面是否仍會預載：不符合 $exclude 規則（YSCachePreload::excluded() 的寫法），也不是非網頁的檔案。 */
    private static function kept( string $page, string $exclude ): bool {
        $path = YSCachePreload::split( $page )[0];
        return ! preg_match( self::NOT_PAGE, $path ) && ( $exclude === '' || ! YSCachePreload::excluded( $exclude, $path ) );
    }

    /**
     * 上次讀取的結果（設定頁顯示）：時間、讀到的 sitemap、找到的其他網址與第一個錯誤。還沒讀過時回傳 null。
     *
     * @return array{host:string,at:int,sitemaps:string[],pages:string[],error:string}|null
     */
    public static function status(): ?array {
        return self::stored();
    }

    /** 清掉上次的結果，下一次整批預載重新讀取（儲存設定、停用外掛時）。 */
    public static function forget(): void {
        self::$memo = null;
        if ( function_exists( 'delete_transient' ) ) {
            delete_transient( self::TRANSIENT );
        }
    }

    /**
     * sitemap 的內容：索引（sitemapindex）或網址清單（urlset）裡的 <loc>。圖片、影片等擴充標籤（例如 <image:loc>）不是頁面網址，
     * 不列入。sitemap 協定也接受 RSS、Atom 與純文字檔（AIOSEO 會在 robots.txt 列出 sitemap.rss）：RSS、Atom 只列最近更新的
     * 內容，其他預載對象已經列舉，當成讀到、沒有網址；純文字檔每行一個網址。都不是（例如 HTML 的找不到頁面）時回傳 null。
     *
     * @return array{index:bool,locs:string[]}|null
     */
    public static function parse( string $xml ): ?array {
        if ( ! preg_match( '~<(urlset|sitemapindex)[\s>]~i', $xml, $root ) ) {
            // 根元素是 rss、feed 或 rdf:RDF（前面只有 BOM、XML 宣告、樣式表、註解與 DOCTYPE）。
            if ( preg_match( '~\A(?:\xEF\xBB\xBF)?+\s*+(?:(?:<\?.*?\?>|<!--.*?-->|<!DOCTYPE[^>]*+>)\s*+)*+<(?:rss|feed|rdf:RDF)[\s>]~is', $xml ) ) {
                return [ 'index' => false, 'locs' => [] ];
            }
            if ( preg_match( '~\A(?:\xEF\xBB\xBF)?+\s*+https?://~i', $xml ) ) {
                $locs = [];
                // 只以 CR、LF 分行：沒有 u 修飾的 \R 也比對 0x85，會把「包」（E5 8C 85）等中文網址從中間切開。
                foreach ( preg_split( '~\r\n?|\n~', (string) preg_replace( '~\A\xEF\xBB\xBF~', '', $xml ) ) ?: [] as $line ) {
                    $line = trim( $line );
                    if ( preg_match( '~\Ahttps?://\S+\z~i', $line ) ) {
                        $locs[] = $line;
                    }
                }
                return [ 'index' => false, 'locs' => $locs ];
            }
            return null;
        }
        $locs = [];
        if ( preg_match_all( '~<loc>\s*(?:<!\[CDATA\[(.*?)\]\]>|([^<]*))\s*</loc>~is', $xml, $matches, PREG_SET_ORDER ) ) {
            foreach ( $matches as $match ) {
                $loc = isset( $match[2] ) && $match[2] !== '' ? html_entity_decode( $match[2], ENT_QUOTES | ENT_XML1, 'UTF-8' ) : ( $match[1] ?? '' );
                $loc = trim( $loc );
                if ( $loc !== '' ) {
                    $locs[] = $loc;
                }
            }
        }
        return [ 'index' => strtolower( $root[1] ) === 'sitemapindex', 'locs' => $locs ];
    }

    /**
     * robots.txt 裡的 Sitemap: 網址（不分大小寫，每行一個）。
     *
     * @return string[]
     */
    public static function robots( string $text ): array {
        preg_match_all( '~^[ \t]*sitemap[ \t]*:[ \t]*(\S+)~im', $text, $matches );
        return array_values( array_unique( $matches[1] ) );
    }

    /**
     * 子 sitemap 的檔名表示其他預載對象會列舉的內容：WordPress 內建的 wp-sitemap-posts-{類型}-N.xml、wp-sitemap-taxonomies-{分類法}-N.xml，
     * 以及 Yoast、Rank Math、AIOSEO 等的 {類型或分類法}-sitemap{N}.xml。這些不必下載。
     *
     * @param string[] $types      其他預載對象列舉的內容類型。
     * @param string[] $taxonomies 其他預載對象列舉的分類法。
     */
    public static function covered( string $url, array $types, array $taxonomies ): bool {
        $name = strtolower( basename( (string) parse_url( $url, PHP_URL_PATH ) ) );
        if ( preg_match( '~\Awp-sitemap-(posts|taxonomies)-([a-z0-9_-]+?)-[0-9]+\.xml\z~', $name, $parts ) ) {
            return in_array( $parts[2], $parts[1] === 'posts' ? $types : $taxonomies, true );
        }
        if ( preg_match( '~\A([a-z0-9_-]+?)-sitemap[0-9]*\.xml\z~', $name, $parts ) ) {
            return in_array( $parts[1], $types, true ) || in_array( $parts[1], $taxonomies, true );
        }
        return false;
    }

    /**
     * 網站本身主機、網站位址底下的網址（http 改成 https，拿掉錨點），不重複。
     *
     * @return string[]
     */
    public static function local( array $urls, string $host, string $home ): array {
        $local = [];
        foreach ( $urls as $url ) {
            if ( ! is_string( $url ) ) {
                continue;
            }
            $parts = parse_url( trim( $url ) );
            if ( ! is_array( $parts ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true ) ||
                isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
                continue;
            }
            $authority = strtolower( (string) ( $parts['host'] ?? '' ) ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
            $path = (string) ( $parts['path'] ?? '/' );
            if ( $authority === strtolower( $host ) && str_starts_with( $path, $home ) ) {
                $local[ 'https://' . $host . $path . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' ) ] = true;
            }
        }
        return array_map( 'strval', array_keys( $local ) );
    }

    private static function data( string $host, array $known ): array {
        if ( self::$memo !== null && self::$memo['host'] === $host ) {
            return self::$memo;
        }
        $stored = self::stored();
        if ( $stored !== null && $stored['host'] === $host ) {
            return self::$memo = $stored;
        }
        // 不能讀取時（網頁請求）不記住空結果：同一個程序之後的整批預載仍要讀取。
        if ( ! self::mayFetch() ) {
            return [ 'host' => $host, 'at' => 0, 'sitemaps' => [], 'pages' => [], 'error' => '' ];
        }
        $stored = self::refresh( $host, $known );
        set_transient( self::TRANSIENT, $stored, $stored['error'] !== '' ? self::RETRY_TTL : self::TTL );
        return self::$memo = $stored;
    }

    /** 只在背景的整批預載（WP-Cron、WP-CLI）下載 sitemap，網頁請求不等這些請求。 */
    private static function mayFetch(): bool {
        return ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( defined( 'WP_CLI' ) && WP_CLI );
    }

    private static function stored(): ?array {
        $value = function_exists( 'get_transient' ) ? get_transient( self::TRANSIENT ) : false;
        if ( ! is_array( $value ) || ! is_string( $value['host'] ?? null ) || ! is_int( $value['at'] ?? null ) ) {
            return null;
        }
        return [
            'host'     => $value['host'],
            'at'       => $value['at'],
            'sitemaps' => array_values( array_filter( is_array( $value['sitemaps'] ?? null ) ? $value['sitemaps'] : [], 'is_string' ) ),
            'pages'    => array_values( array_filter( is_array( $value['pages'] ?? null ) ? $value['pages'] : [], 'is_string' ) ),
            'error'    => is_string( $value['error'] ?? null ) ? $value['error'] : '',
        ];
    }

    /**
     * 讀取網站的 sitemap，找出其他預載對象沒有涵蓋的網址。$known 是預載清單裡已有的項目，不必再分類。
     *
     * @return array{host:string,at:int,sitemaps:string[],pages:string[],error:string}
     */
    private static function refresh( string $host, array $known ): array {
        $started = microtime( true );
        // 網站位址的路徑讀 home 選項（與 drop-in 的 home_path 相同），不經 home_url 篩選器：ALTERNATE_WP_CRON 讓 WP-Cron 在
        // /de/ 這類語言前綴的前台請求裡執行時，TranslatePress 把 home_url() 換成語言首頁，網站的 sitemap 會被當成網站外的網址丟掉，
        // 改試的 /de/sitemap.xml 等全部 404，「沒有找到」還會存 12 小時，之後在 wp-cron.php 與 WP-CLI 的整批預載也沿用。
        $home = rtrim( (string) parse_url( (string) get_option( 'home', '' ), PHP_URL_PATH ), '/' ) . '/';
        $result = [ 'host' => $host, 'at' => time(), 'sitemaps' => [], 'pages' => [], 'error' => '' ];
        $robots = self::fetch( 'https://' . $host . '/robots.txt' );
        if ( $robots['status'] === 0 ) {
            // 連不到網站本身：預載也一樣做不了，一小時後再試。
            $result['error'] = self::cut( 'robots.txt: ' . $robots['error'] );
            return $result;
        }
        $candidates = $robots['status'] === 200 ? self::robots( $robots['body'] ) : [];
        $core = self::coreIndex();
        if ( $core !== '' ) {
            $candidates[] = $core;
        }
        /**
         * 預載讀取的 sitemap（索引或網址清單的完整網址）。只會讀網站本身主機、網站位址底下的網址。回傳空陣列時改試常見的位置。
         *
         * @param string[] $candidates robots.txt 的 Sitemap: 行與 WordPress 內建 sitemap 的網址。
         * @param string   $host       網站的主機名稱。
         */
        $candidates = apply_filters( 'ys_cache_preload_sitemaps', array_values( array_unique( $candidates ) ), $host );
        $queue = self::local( is_array( $candidates ) ? $candidates : [], $host, $home );
        $probing = $queue === [];
        if ( $probing ) {
            foreach ( self::PROBES as $probe ) {
                $queue[] = 'https://' . $host . $home . $probe;
            }
        }
        $top = array_flip( $queue );
        [ $types, $taxonomies ] = YSCachePreload::listedKinds();
        $config = YSCacheEarly::config( YSCache::settings() );
        $files = 1;
        $locs = 0;
        $seen = [];
        $examined = [];
        $inTime = static fn (): bool => microtime( true ) - $started < self::BUDGET_SECONDS;
        while ( $queue !== [] && $files < self::MAX_FILES && $locs < self::MAX_LOCS && count( $result['pages'] ) < YSCachePreload::MAX_PATHS && $inTime() ) {
            $url = (string) array_shift( $queue );
            if ( isset( $seen[ $url ] ) ) {
                continue;
            }
            $seen[ $url ] = true;
            $files++;
            $response = self::fetch( $url );
            $parsed = $response['status'] === 200 ? self::parse( $response['body'] ) : null;
            if ( $parsed === null ) {
                // 試探的位置不存在是正常的；列在 robots.txt、索引或篩選器裡的 sitemap 讀不到才記下。
                if ( ! $probing && $result['error'] === '' ) {
                    $reason = $response['status'] === 0 ? $response['error'] : ( $response['status'] === 200 ? __( 'not a sitemap', 'ys-cache' ) : 'HTTP ' . $response['status'] );
                    $result['error'] = self::cut( $url . ': ' . $reason );
                }
                continue;
            }
            if ( $probing ) {
                // 用第一個讀得到的位置，其他試探的位置不再下載。
                $probing = false;
                $queue = [];
            }
            if ( isset( $top[ $url ] ) ) {
                $result['sitemaps'][] = $url;
            }
            if ( $parsed['index'] ) {
                foreach ( self::local( $parsed['locs'], $host, $home ) as $child ) {
                    if ( ! isset( $seen[ $child ] ) && ! self::covered( $child, $types, $taxonomies ) ) {
                        $queue[] = $child;
                    }
                }
                continue;
            }
            $locs += count( $parsed['locs'] );
            $secure = array_map( static fn ( string $loc ): string => (string) preg_replace( '~\Ahttp://~i', 'https://', $loc ), $parsed['locs'] );
            foreach ( YSCachePreload::sitePaths( $secure, $host, '', PHP_INT_MAX, $config ) as $item ) {
                // 非網頁的檔案（.kml、.pdf 等）不占名額；排除規則在使用時才套用（pages()、listedCount()）。
                if ( isset( $examined[ $item ] ) || isset( $known[ $item ] ) || ! ( str_starts_with( $item, $home ) || $item === rtrim( $home, '/' ) )
                    || preg_match( self::NOT_PAGE, YSCachePreload::split( $item )[0] ) ) {
                    continue;
                }
                $examined[ $item ] = true;
                if ( YSCachePreload::itemGroup( $item, $host ) === '' ) {
                    $result['pages'][] = $item;
                }
                if ( count( $result['pages'] ) >= YSCachePreload::MAX_PATHS || ! $inTime() ) {
                    break;
                }
            }
        }
        return $result;
    }

    /**
     * 下載一個檔案（不帶 cookie、最多轉址 3 次、10 秒、10 MB）。gzip 壓縮的 sitemap（.xml.gz）先解壓。
     *
     * @return array{status:int,body:string,error:string}
     */
    private static function fetch( string $url ): array {
        $response = wp_safe_remote_get( $url, [
            'timeout'             => self::TIMEOUT,
            'redirection'         => 3,
            'limit_response_size' => self::MAX_BYTES,
            'sslverify'           => (bool) apply_filters( 'https_local_ssl_verify', false ),
            'cookies'             => [],
            'user-agent'          => YSCachePreload::DESKTOP_AGENT,
            'headers'             => [ 'Accept' => 'application/xml,text/xml;q=0.9,text/plain;q=0.8,*/*;q=0.5' ],
        ] );
        if ( is_wp_error( $response ) ) {
            return [ 'status' => 0, 'body' => '', 'error' => (string) $response->get_error_message() ];
        }
        $body = (string) wp_remote_retrieve_body( $response );
        if ( str_starts_with( $body, "\x1f\x8b" ) ) {
            $decoded = @gzdecode( $body, self::MAX_BYTES ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            $body = is_string( $decoded ) ? $decoded : '';
        }
        return [ 'status' => (int) wp_remote_retrieve_response_code( $response ), 'body' => $body, 'error' => '' ];
    }

    /** WordPress 內建 sitemap 開啟時的索引網址；SEO 外掛通常會關掉它，改用自己的 sitemap。 */
    private static function coreIndex(): string {
        if ( ! function_exists( 'wp_sitemaps_get_server' ) ) {
            return '';
        }
        try {
            $server = wp_sitemaps_get_server();
            $index = is_object( $server ) ? ( $server->index ?? null ) : null;
            return is_object( $server ) && is_callable( [ $server, 'sitemaps_enabled' ] ) && $server->sitemaps_enabled() &&
                is_object( $index ) && is_callable( [ $index, 'get_index_url' ] ) ? (string) $index->get_index_url() : '';
        } catch ( \Throwable $failure ) {
            return '';
        }
    }

    /** 截到最多 300 位元組，不切在 UTF-8 字元中間；控制字元換成空白。 */
    private static function cut( string $text ): string {
        $text = trim( (string) preg_replace( '~[\x00-\x1f\x7f]+~', ' ', $text ) );
        if ( strlen( $text ) <= self::MAX_ERROR_LENGTH ) {
            return $text;
        }
        $text = substr( $text, 0, self::MAX_ERROR_LENGTH );
        for ( $drop = 0; $drop < 3 && preg_match( '//u', $text ) !== 1; $drop++ ) {
            $text = substr( $text, 0, -1 );
        }
        return $text;
    }
}
