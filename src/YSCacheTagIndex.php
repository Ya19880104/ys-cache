<?php

namespace YangSheep\Cache;

use YangSheep\Cache\Database\YSCacheSettingsRepo;

defined( 'ABSPATH' ) || exit;

/**
 * 快取標籤的索引與排程：頁面存進快取之後附加它的標籤（YSCacheTags），內容改變時只記下要找的標籤，由單次排程 ys_cache_tagged_pages
 * 掃一次索引，清除在改變之前開始渲染、而且顯示了它的頁面。讓顧客等的請求只多一次檔案附加；一次清 PAGES_PER_RUN 頁（等著的頁面很多時多一些），
 * 其餘一分鐘後再清。只有沒有自己頁面的內容（常見問題、公告）印在大多數頁面上時改清全站（onMostPages()），文章與商品永遠不會。
 *
 * 沒有顧客在等的變更（能編輯內容的使用者、WP-Cron、WP-CLI）另外當場清一次索引裡已經有的頁面（changed()）：停用 WP-Cron 的網站靠主機
 * 排程，常見每 15 分鐘才跑一次，列出文章的頁面（自訂文章類型的列表頁、首頁以外的區塊）原本要等到那時才清。排程照樣執行，補清變更當下
 * 還在渲染、之後才存好的頁面。
 *
 * 檔案在儲存區的根目錄（YSCacheStorage::directory()，網站目錄外）：
 * - tags.tsv：每行「渲染開始 \t 到期 \t 變體 \t 路徑[?參數] \t 標籤 標籤 …」，依存好的順序。同一個變體與網址只有最後一次渲染算數（見 latest()）；
 *   沒有標籤的行表示那一次渲染的副本已經不在快取裡。
 * - tags.events：每行「時間 \t 標籤 標籤 …」，還沒處理完的變更。
 * - tags.lock：附加與改寫上面兩個檔時的排他鎖。tags-run.lock：同時只有一個排程在跑。
 *
 * 任何一步失敗都照常快取頁面，只是這些頁面要等到期，和沒有標籤時相同。
 */
final class YSCacheTagIndex {
    public const HOOK = 'ys_cache_tagged_pages';
    private const INDEX = '/tags.tsv';
    private const EVENTS = '/tags.events';
    private const LOCK = '/tags.lock';
    private const RUN_LOCK = '/tags-run.lock';
    /** 變更記下這麼多秒之後才查：那時還在渲染、讀到舊資料的頁面已經存好、記進索引。 */
    private const SETTLE = 30;
    private const INTERVAL = 60;
    /**
     * 每次清幾頁：符合再多頁，也不會讓很多頁同時要重新產生。大量匯入之後等著的頁面可能有幾千頁，每分鐘 20 頁要好幾個小時：等著的超過 80 頁時
     * 排程一次清四分之一，最多 MOST_PER_RUN 頁。
     */
    private const PAGES_PER_RUN = 20;
    private const MOST_PER_RUN = 300;
    /** 標籤符合超過這麼多個頁面時是版面共用的（側欄、頁尾的最新文章，選單裡的連結）：不為了它趕著重做整個網站。見 ordered()。 */
    private const LAYOUT_PAGES = 100;
    /** 效期不超過這麼多秒的頁面不記：查到的時候也差不多到期了。 */
    private const SHORT_LIFETIME = 300;
    /**
     * 只記 WordPress 產生的固定網址會有的字元（中文等以百分比編碼）：訪客能用任意寫法要求同一頁，Nginx 與 LiteSpeed 不接受的寫法記了
     * 也清不掉，只會占掉清除佇列的位置。
     */
    private const PAGE = '#\A(?=[^?]{1,1700}(?:\?|\z))(?:/(?!/|\.{1,2}(?:[/?]|\z))(?:[a-z0-9._~-]|%[89a-f][0-9a-f])*+)++(?:\?[\x21-\x7e]++)?\z#i';
    /** 一行的長度上限：標籤過長的頁面不記，避免索引被撐大。 */
    private const MAX_LINE = 32768;
    /** 索引超過 SMALL_INDEX、一半以上是沒用的行，或超過 COMPACT_SIZE 時壓縮，壓縮後最多 KEEP_SIZE。排程沒有在跑、超過 MAX_INDEX 時不再附加。 */
    private const SMALL_INDEX = 1048576;
    private const COMPACT_SIZE = 16777216;
    private const KEEP_SIZE = 8388608;
    private const MAX_INDEX = 33554432;
    /** 變更檔的大小上限。分類與標籤是中文的商品一次變更超過 1 KB，每分鐘匯入八百筆時將近 1 MB；排程沒有在跑時才會一直變大。 */
    private const MAX_EVENTS = 4194304;
    /** 一分鐘內當場掃描的索引總量上限（大約半秒的 CPU），以及算這一分鐘有幾次變更時看變更檔的最後多少位元組。見 affordable()。 */
    private const SCAN_BYTES = 33554432;
    private const EVENTS_TAIL = 262144;
    /** 頁面與內容變更的請求最多等鎖幾秒（平常只持有不到一毫秒，壓縮時較久）；排程自己等久一點。 */
    private const WAIT_SECONDS = 0.1;
    private const JOB_WAIT_SECONDS = 2.0;

    public static function register(): void {
        add_action( self::HOOK, [ self::class, 'run' ], 10, 0 );
        // 清除佇列每五分鐘的復原工作；沒有 CDN 的網站沒有這個工作，由每小時的清理（YSCachePrune::HOOK）補排。
        add_action( 'ys_cache_retry_enhance_purge', [ self::class, 'recover' ], 10, 0 );
        add_action( 'ys_cache_prune', [ self::class, 'recover' ], 10, 0 );
    }

    /** 這個網站用不用標籤：YS_CACHE_TAGS 設為 false、關閉自動清除、YS CLOUD（只能清除全站）或沒有頁面快取時不用。 */
    public static function wanted( array $settings ): bool {
        return ( ! defined( 'YS_CACHE_TAGS' ) || YS_CACHE_TAGS ) && ! empty( $settings['auto_purge'] ) && ! YSCache::delegatesToCloud( $settings )
            && ( YSCache::usesLocalHtml( $settings ) || YSCache::usesNginx( $settings ) || YSCache::usesLiteSpeed( $settings ) || YSCache::hasEdgeHtml( $settings ) );
    }

    /**
     * 一份頁面剛交給快取：附加它的標籤。這次渲染沒有在記錄、效期很短或寫入失敗時什麼都不做。
     *
     * @param string $page    訪客的路徑，有另外快取的參數時加上 ?參數。
     * @param string $variant 同一個網址的不同副本（裝置、語言）。開頭是 d 或 m 的在提前快取；其他快取的是 s（HTTPS）或 h（HTTP）。
     * @param int    $expires 這份副本的到期時間。
     */
    public static function remember( string $page, string $variant, int $expires, string $html ): void {
        if ( ! YSCacheTags::recording() || $expires - time() <= self::SHORT_LIFETIME || preg_match( self::PAGE, $page ) !== 1 || preg_match( '/[^\x21-\x7e]/', $variant ) === 1 ) {
            return;
        }
        try {
            $tags = YSCacheTags::tags( $html );
            $directory = $tags === '' ? '' : YSCacheStorage::directory();
            $line = self::line( (float) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? 0 ), $expires, $variant, $page, $tags );
            if ( $directory !== '' && strlen( $line ) <= self::MAX_LINE
                && self::append( $directory, self::INDEX, $line, self::MAX_INDEX ) > self::COMPACT_SIZE ) {
                self::schedule( 0 );
            }
        } catch ( \Throwable $failure ) {
            return;
        }
    }

    /**
     * 內容改變：記下要找的標籤，交給排程。沒有顧客在等的變更（見 now()）另外當場清除顯示了它、索引裡已經有的頁面，最多 PAGES_PER_RUN 頁。
     * 變更留在 tags.events 不動：這一刻還在渲染、之後才存好的頁面，SETTLE 秒後的排程才找得到；當場清掉的頁面，排程問儲存區或頁面世代就
     * 知道清過，不再清一次。
     *
     * 回傳 true 表示 $embedded 印在大多數頁面上，這裡什麼都沒有清：呼叫端要清全站（clear() 會一併清掉記下的變更；清不掉時仍由排程處理）。
     *
     * @param string[] $tags
     * @param string[] $embedded $tags 之中屬於沒有自己頁面的內容的。
     */
    public static function changed( array $tags, array $embedded = [] ): bool {
        $settings = $tags === [] ? [] : YSCache::settings();
        $directory = $tags === [] || ! self::wanted( $settings ) ? '' : YSCacheStorage::directory();
        if ( $directory === '' ) {
            return false;
        }
        $time = microtime( true );
        $recorded = self::append( $directory, self::EVENTS, self::event( $time, implode( ' ', $tags ) ), self::MAX_EVENTS ) > 0;
        self::schedule( self::SETTLE + 1 );
        // 可以留給排程的只有已經記下的變更，而且不是沒有自己頁面的內容：它們要不要清全站，只有這裡會查。
        if ( ! self::now() || ( $recorded && $embedded === [] && ! self::affordable( $directory ) ) ) {
            return false;
        }
        $latest = self::latest( $directory, array_fill_keys( $tags, $time ) );
        if ( self::onMostPages( $latest, $embedded ) ) {
            return true;
        }
        // 排程正在跑時不等它：變更已經記下，由它或下一輪清除。
        self::locked( $directory, self::RUN_LOCK, static function () use ( $directory, $settings, $latest ): void {
            $gone = self::purgePages( self::ordered( $latest )[0], $settings, self::PAGES_PER_RUN )[1];
            if ( $gone !== '' ) {
                self::append( $directory, self::INDEX, $gone, self::MAX_INDEX );
            }
        }, 0.0 );
        return false;
    }

    /**
     * 這次變更沒有訪客或顧客在等，可以當場清除：能編輯內容的使用者（後台，以及區塊編輯器、MCP 等走的 REST）、WP-Cron（排程發佈）、WP-CLI。
     * 顧客的請求（下單改庫存、留言）照舊只附加一行。篩選器 ys_cache_tagged_pages_now 可以關閉（例如索引很大、不想讓編輯者的請求掃描）。
     */
    private static function now(): bool {
        $now = ( defined( 'WP_CLI' ) && WP_CLI ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
            || ( function_exists( 'current_user_can' ) && current_user_can( 'edit_posts' ) );
        return (bool) apply_filters( 'ys_cache_tagged_pages_now', $now );
    }

    /**
     * 大量匯入每存一筆就掃一次很大的索引，會拖慢整個網站：最近一分鐘的變更次數乘上索引大小超過 SCAN_BYTES 時不當場清，變更已經記下，由排程
     * 一次掃完。只看變更檔的最後一段：排程停了很久的網站，變更檔可能很大，裡面舊的變更也不算。排程把一次變更剩下的標籤一行一個寫回去，
     * 時間相同的算同一次。
     */
    private static function affordable( string $directory ): bool {
        [ $index, $events ] = [ $directory . self::INDEX, $directory . self::EVENTS ];
        clearstatcache();
        $tail = is_file( $events ) ? (string) @file_get_contents( $events, false, null, max( 0, (int) filesize( $events ) - self::EVENTS_TAIL ) ) : '';
        $since = microtime( true ) - self::INTERVAL;
        preg_match_all( '~^\d+\.\d{3}(?=\t)~m', $tail, $times );
        $changes = count( array_filter( array_unique( $times[0] ), static fn ( string $time ): bool => (float) $time > $since ) );
        return $changes * ( is_file( $index ) ? (int) filesize( $index ) : 0 ) <= self::SCAN_BYTES;
    }

    /**
     * 這些標籤是不是在大多數頁面上：頁尾的常見問題、每一頁都有的公告。一次 PAGES_PER_RUN 頁要很多輪，期間有的頁面是新的、有的是舊的。
     * 超過一輪，而且超過 LAYOUT_PAGES 個頁面或記下的頁面一半以上才算；裝置、參數與分頁算同一個頁面，副本已經不在的不算。
     */
    private static function onMostPages( array $latest, array $embedded ): bool {
        $pages = [];
        foreach ( $embedded === [] ? [] : $latest as [ , , , $page, $tags, , $length ] ) {
            if ( $length > 0 ) {
                $group = YSCacheEarlyStore::groupPath( explode( '?', $page, 2 )[0] );
                $pages[ $group ] = ( $pages[ $group ] ?? false ) || array_intersect( $tags, $embedded ) !== [];
            }
        }
        $showing = count( array_filter( $pages ) );
        return $showing > self::PAGES_PER_RUN && ( $showing > self::LAYOUT_PAGES || $showing * 2 > count( $pages ) );
    }

    /** 清除全站：索引裡的頁面都不在了，還沒處理的變更也不必再查。清不掉時不影響結果，只會多查一次。 */
    public static function clear(): void {
        // 不建立儲存區，也不記下命令列的環境：只有索引已經存在時才有事情要做。
        $directory = YSCacheStorage::location();
        if ( $directory !== '' && is_file( $directory . self::INDEX ) ) {
            self::locked( $directory, self::LOCK, static function () use ( $directory ): void {
                @unlink( $directory . self::INDEX );
                @unlink( $directory . self::EVENTS );
            } );
        }
    }

    /** 停用外掛：取消排程。讀不到清單就留著（見 YSCacheCatchUp::reloadSchedule()）：外掛停用之後，時間到了什麼都不會做。 */
    public static function cancel(): void {
        if ( YSCacheCatchUp::reloadSchedule() !== false ) {
            wp_clear_scheduled_hook( self::HOOK );
        }
    }

    /**
     * 有變更卻沒有排程時補排。儲存的請求看到的是它開始時的排程清單：那時工作還排著，存完時可能已經做完了；另一個程序也可能把較舊的清單
     * 整份寫回去。
     */
    public static function recover(): void {
        $directory = self::wanted( YSCache::settings() ) ? YSCacheStorage::location() : '';
        if ( $directory !== '' && is_file( $directory . self::EVENTS ) && filesize( $directory . self::EVENTS ) > 0 ) {
            self::schedule( 0 );
        }
    }

    /**
     * 手上的清單是請求開始時的：那時還排著的工作可能已經做完，那時沒有的工作可能已經有人排入。讀不到清單時不寫（變更都還在，由 recover()
     * 補排；更新外掛的那幾秒，舊版的 reloadSchedule() 不回傳值）。
     */
    private static function schedule( int $delay ): void {
        if ( YSCacheCatchUp::reloadSchedule() !== false && ! wp_next_scheduled( self::HOOK ) ) {
            wp_schedule_single_event( time() + $delay, self::HOOK );
        }
    }

    private static function line( float $start, int $expires, string $variant, string $page, string $tags ): string {
        return sprintf( "%.3F\t%d\t%s\t%s\t%s\n", $start, $expires, $variant, $page, $tags );
    }

    private static function event( float $time, string $tags ): string {
        return sprintf( "%.3F\t%s\n", $time, $tags );
    }

    /**
     * 排程的工作（WP-Cron 或 WP-CLI）。這個命令列用不了網頁的儲存區時什麼都不做，變更留到下一次排程。另一個排程還在跑時晚一點再來：
     * 它開始之後才記下的變更才不會沒有人處理。
     */
    public static function run(): void {
        // is_callable()：更新外掛的那幾秒，OPcache 裡可能還是舊版的 YSCache。
        $settings = is_callable( [ YSCache::class, 'knownSettings' ] ) ? YSCache::knownSettings() : YSCache::settings();
        if ( $settings === null ) {
            // 這次讀不到設定：變更都還在，晚一點再來。沒有 CDN 的網站沒有復原的排程（recover()）。
            self::schedule( self::INTERVAL );
            return;
        }
        $directory = self::wanted( $settings ) ? YSCacheStorage::directory() : '';
        if ( $directory !== '' && self::locked( $directory, self::RUN_LOCK, static fn (): bool => self::purge( $directory, $settings ), 0.0 ) !== false ) {
            self::schedule( self::INTERVAL );
        }
    }

    /**
     * 讀出 SETTLE 秒以前的變更，掃一次索引，清除一部分頁面（見 PAGES_PER_RUN），再把還沒完的變更寫回去。中途失敗時變更都還在，已經清掉的
     * 頁面下一次會略過。回傳還有沒有要處理的變更。
     */
    private static function purge( string $directory, array $settings ): bool {
        $settled = microtime( true ) - self::SETTLE;
        [ $changes, $recent ] = self::changes( $directory, $settled );
        clearstatcache( true, $directory . self::INDEX );
        $size = is_file( $directory . self::INDEX ) ? (int) filesize( $directory . self::INDEX ) : 0;
        if ( $changes === [] && $size <= self::COMPACT_SIZE ) {
            return $recent !== '';
        }
        $latest = self::latest( $directory, $changes );
        $useful = array_sum( array_column( $latest, 6 ) );
        [ $pages, $waiting ] = self::ordered( $latest );
        unset( $latest );
        [ $left, $gone ] = self::purgePages( $pages, $settings, max( self::PAGES_PER_RUN, min( self::MOST_PER_RUN, (int) ceil( $waiting / 4 ) ) ) );
        if ( $gone !== '' ) {
            self::append( $directory, self::INDEX, $gone, self::MAX_INDEX );
        }
        $more = self::locked( $directory, self::LOCK, static function () use ( $directory, $settled, $changes, $left ): bool {
            // 掃描期間又附加的變更都比 $settled 晚。
            $lines = self::changes( $directory, $settled )[1];
            foreach ( array_intersect_key( $changes, $left ) as $tag => $time ) {
                $lines .= self::event( $time, (string) $tag );
            }
            return ! self::replace( $directory . self::EVENTS, [ $lines ] ) || $lines !== '';
        }, self::JOB_WAIT_SECONDS ) ?? true;
        if ( $size > self::COMPACT_SIZE || ( $size > self::SMALL_INDEX && $useful * 2 < $size ) ) {
            self::locked( $directory, self::LOCK, static fn () => self::compact( $directory ), self::JOB_WAIT_SECONDS );
        }
        return $more;
    }

    /**
     * 依序清除還在快取裡的頁面，滿了就停（有 CDN 或主機快取時，也不超過清除佇列還放得下的數量）。清除一個路徑會讓它的其他裝置、參數與
     * 分頁一起失效。已經清掉、被擠掉或過期的副本不必再清，也不佔這一次的名額：提前快取直接問儲存區；其他快取問不到，看這個路徑最後一次
     * 清除的時間（頁面世代的開頭）。
     *
     * Nginx、LiteSpeed 與 CDN 只清除收到的網址：分頁的世代跟著主頁換了，它在那裡的副本還在，只有註記才表示清過。這裡換掉世代時也送出
     * 主頁的網址，主頁的世代才一直表示它自己清過。
     *
     * 回傳兩項：
     * - 下一次還要再查的標籤：還沒輪到的頁面的，以及剛清掉的頁面的。剛清掉的一分鐘後再看一次，變更當下開始、渲染超過 SETTLE 秒的頁面才
     *   找得到。
     * - 副本已經不在的註記（與那一行的渲染開始相同、沒有標籤）：附加到索引之後，下一次不必再問同一頁。
     *
     * @param list<array{0:float,1:int,2:string,3:string,4:string[]}> $pages
     * @param int                                                    $limit 這一次最多清幾頁。
     * @return array{0:array<int|string,true>,1:string}
     */
    private static function purgePages( array $pages, array $settings, int $limit ): array {
        $early = YSCacheEarly::activeOnSite( $settings ) || YSCacheEarly::possible( $settings );
        $store = $early ? YSCacheEarly::directory() : '';
        $external = YSCache::usesNginx( $settings ) || YSCache::usesLiteSpeed( $settings ) || YSCache::hasEdgeHtml( $settings );
        $host = YSCacheEarly::storeHost();
        $limit = $pages === [] ? 0 : min( $limit, YSCacheEnhancePurge::room( $settings ) );
        $left = [];
        $gone = '';
        $urls = [];
        foreach ( $pages as [ $start, $expires, $variant, $page, $tags ] ) {
            [ $path, $query ] = explode( '?', $page, 2 ) + [ '', '' ];
            if ( YSCacheEarlyStore::searches( $query ) ) {
                // 搜尋結果只在提前快取，也不跟著首頁清除：刪掉這一份就好，沒有人再搜尋就不會重新產生，不佔名額。
                YSCacheEarlyStore::remove( $store, $host, $path, $variant, $query );
                $gone .= self::line( $start, $expires, $variant, $page, '' );
            } elseif ( $limit > 0 ) {
                $site = ( $variant[0] === 'h' ? 'http://' : 'https://' ) . $host;
                // 提前快取的網站也有不在提前快取裡的副本：純 http 的請求、語言網域，或 drop-in 接不上的時候。
                $current = $early && ( $variant[0] === 'd' || $variant[0] === 'm' ) ? YSCacheEarlyStore::cached( $store, $host, $path, $variant, null, $query )
                    : $start >= (float) YSCacheSettingsRepo::pageGenerations( $path )[1];
                // 分頁與主頁同一個群組；通知預載的是主頁。數字結尾的網址（文章的第 2 頁、日期彙整）屬於上一層（YSCacheEarlyStore::purgeGroups()）。
                $main = (string) preg_replace( '~/(?:page/|comment-page-)\d+(?=/?\z)~', '', $path ) ?: '/';
                $group = (string) preg_replace( '~/\d+(?=/?\z)~', '', $main ) ?: '/';
                if ( $current || ( $external && $group !== $path && ! isset( $urls[ $site . $path ] ) ) ) {
                    --$limit;
                    // 清不掉（資料庫或儲存區寫不進去）時留到下一次。
                    if ( ! $current || YSCacheSettingsRepo::invalidatePage( $main ) ) {
                        $gone .= self::line( $start, $expires, $variant, $page, '' );
                        $urls[ $site . $path ] = true;
                        if ( $external && $current && ! isset( $urls[ $site . $group ] ) ) {
                            $urls[ $site . $group ] = true;
                            --$limit;
                        }
                    }
                } else {
                    $gone .= self::line( $start, $expires, $variant, $page, '' );
                    continue;
                }
            }
            $left += array_fill_keys( $tags, true );
        }
        YSCacheEnhancePurge::onTaggedPages( $settings, array_keys( $urls ) );
        return [ $left, $gone ];
    }

    /**
     * 要更新的頁面，依清除的順序：顯示或連到它的在前，只是列出這一類內容的在後；同一類先清最早產生的。
     *
     * 標籤符合超過 LAYOUT_PAGES 個頁面時是版面共用的：清單（側欄的最新文章）不算；連結與商品（選單、熱門商品）仍然要清，但只因為它們而符合的
     * 頁面排在最後，也不算進等著的頁數，每次照舊清 PAGES_PER_RUN 頁。
     *
     * @return array{0:list<array{0:float,1:int,2:string,3:string,4:string[]}>,1:int} 頁面，以及等著的頁數（裝置、參數與分頁算同一頁）。
     */
    private static function ordered( array $latest ): array {
        $groups = [];
        foreach ( $latest as [ , , , $page, $tags ] ) {
            $group = $tags === [] ? '' : YSCacheEarlyStore::groupPath( explode( '?', $page, 2 )[0] );
            foreach ( $tags as $tag ) {
                $groups[ $tag ][ $group ] = true;
            }
        }
        $layout = array_filter( $groups, static fn ( array $found ): bool => count( $found ) > self::LAYOUT_PAGES );
        $isList = static fn ( string $tag ): bool => $tag[0] === '+' || $tag[0] === '$';
        $order = [ 'direct' => [], 'listed' => [], 'layout' => [] ];
        $waiting = [];
        foreach ( $latest as [ $start, $expires, $variant, $page, $tags ] ) {
            $tags = array_filter( $tags, static fn ( string $tag ): bool => ! isset( $layout[ $tag ] ) || ! $isList( $tag ) );
            if ( $tags === [] ) {
                continue;
            }
            $own = array_filter( $tags, static fn ( string $tag ): bool => ! isset( $layout[ $tag ] ) );
            $kind = $own === [] ? 'layout' : ( array_filter( $own, $isList ) === $own ? 'listed' : 'direct' );
            $order[ $kind ][] = [ $start, $expires, $variant, $page, $tags ];
            if ( $kind !== 'layout' ) {
                $waiting[ YSCacheEarlyStore::groupPath( explode( '?', $page, 2 )[0] ) ] = true;
            }
        }
        foreach ( $order as &$pages ) {
            usort( $pages, static fn ( array $a, array $b ): int => $a[0] <=> $b[0] );
        }
        unset( $pages );
        return [ array_merge( ...array_values( $order ) ), count( $waiting ) ];
    }

    /**
     * 還沒處理完的變更：[ 標籤 => 最晚一次的時間（$settled 以前的）, 較晚的行 ]。
     *
     * @return array{0:array<int|string,float>,1:string}
     */
    private static function changes( string $directory, float $settled ): array {
        $file = $directory . self::EVENTS;
        $lines = explode( "\n", is_file( $file ) && ! is_link( $file ) ? (string) @file_get_contents( $file ) : '' );
        // 最後一個換行之後：空字串，或寫到一半就中斷的行。
        array_pop( $lines );
        $changes = [];
        $recent = '';
        foreach ( $lines as $line ) {
            [ $time, $tags ] = explode( "\t", $line, 2 ) + [ '', '' ];
            if ( (float) $time > $settled ) {
                $recent .= $line . "\n";
                continue;
            }
            foreach ( $tags === '' ? [] : explode( ' ', $tags ) as $tag ) {
                $changes[ $tag ] = max( $changes[ $tag ] ?? 0.0, (float) $time );
            }
        }
        return [ $changes, $recent ];
    }

    /**
     * 每個變體與網址最後一次渲染的行，去掉已經到期的：[ 渲染開始, 到期, 變體, 頁面, 在那之後改變的標籤, 在檔案裡的位置, 長度 ]。
     * 副本已經不在的（沒有標籤的行）長度是 0。
     *
     * 先開始卻後存好的渲染蓋掉了較新的副本：兩次要找的標籤都算，從較早的開始時間算起。註記只對它那一次渲染有效，較新的副本還在。
     *
     * @param array<int|string,float> $changes 標籤 => 改變的時間。
     * @return array<string,array{0:float,1:int,2:string,3:string,4:string[],5:int,6:int}>
     */
    private static function latest( string $directory, array $changes = [] ): array {
        $latest = [];
        $now = time();
        $offset = 0;
        foreach ( self::lines( $directory ) as $line ) {
            $parts = explode( "\t", $line );
            // 寫到一半就中斷的行沒有換行結尾；接在它後面的行欄位數不對。
            if ( count( $parts ) === 5 && str_ends_with( $line, "\n" ) && (int) $parts[1] > $now ) {
                $start = (float) $parts[0];
                $key = $parts[2] . "\t" . $parts[3];
                $tags = rtrim( $parts[4], "\n" );
                $late = $start < ( $latest[ $key ][0] ?? 0.0 );
                if ( ! $late || $tags !== '' ) {
                    $found = $late ? $latest[ $key ][4] : [];
                    foreach ( $changes === [] ? [] : array_intersect_key( array_flip( explode( ' ', $tags ) ), $changes ) as $tag => $position ) {
                        if ( $changes[ $tag ] >= $start ) {
                            $found[] = (string) $tag;
                        }
                    }
                    $latest[ $key ] = [ $start, (int) $parts[1], $parts[2], $parts[3], $found, $offset, $tags === '' ? 0 : strlen( $line ) ];
                }
            }
            $offset += strlen( $line );
        }
        return $latest;
    }

    /** 索引裡的每一行（含換行）。 */
    private static function lines( string $directory ): \Generator {
        $file = $directory . self::INDEX;
        $handle = is_file( $file ) && ! is_link( $file ) ? @fopen( $file, 'rb' ) : false;
        if ( $handle === false ) {
            return;
        }
        try {
            while ( ( $line = fgets( $handle ) ) !== false ) {
                yield $line;
            }
        } finally {
            fclose( $handle );
        }
    }

    /** 壓縮索引（持有鎖時呼叫）：每個變體與網址只留最後一行，去掉已到期與不在快取裡的；超過 KEEP_SIZE 時留最近產生的頁面。 */
    private static function compact( string $directory ): void {
        $latest = self::latest( $directory );
        usort( $latest, static fn ( array $a, array $b ): int => $b[0] <=> $a[0] );
        $size = 0;
        $kept = [];
        // 先留頁面，再留搜尋結果，各從最新的開始：大量不同的搜尋（例如機器人）不能把頁面擠出索引，內容變更時才找得到它們。
        foreach ( [ false, true ] as $searches ) {
            foreach ( $latest as [ , , , $page, , $offset, $length ] ) {
                if ( $length > 0 && YSCacheEarlyStore::searches( explode( '?', $page, 2 )[1] ?? '' ) === $searches ) {
                    $size += $length;
                    if ( $size <= self::KEEP_SIZE ) {
                        $kept[ $offset ] = true;
                    }
                }
            }
        }
        unset( $latest );
        $lines = static function () use ( $directory, $kept ): \Generator {
            $offset = 0;
            foreach ( self::lines( $directory ) as $line ) {
                if ( isset( $kept[ $offset ] ) ) {
                    yield $line;
                }
                $offset += strlen( $line );
            }
        };
        self::replace( $directory . self::INDEX, $lines() );
    }

    /** 換掉一個檔案的內容（持有鎖時呼叫）：先寫到暫存檔再改名，磁碟滿或中途被中止時，舊的內容完整留著。 */
    private static function replace( string $file, iterable $lines ): bool {
        $temporary = $file . '.new';
        $handle = is_link( $temporary ) ? false : @fopen( $temporary, 'wb' );
        if ( $handle === false ) {
            return false;
        }
        @chmod( $temporary, 0600 );
        $written = true;
        foreach ( $lines as $line ) {
            $written = $written && @fwrite( $handle, $line ) === strlen( $line );
        }
        $written = fclose( $handle ) && $written;
        if ( $written && @rename( $temporary, $file ) ) {
            return true;
        }
        @unlink( $temporary );
        return false;
    }

    /**
     * 附加到檔案最後，回傳附加後的大小；檔案已經超過 $limit、打不開或寫不進去（磁碟滿）時回傳 0。
     * 在鎖裡附加，才不會寫進正要被 replace() 換掉的檔案。機器很忙、等不到鎖時照樣附加：那時多半沒有在換檔案，放棄則一定會少一行。
     */
    private static function append( string $directory, string $name, string $line, int $limit ): int {
        $write = static function () use ( $directory, $name, $line, $limit ): int {
            $file = $directory . $name;
            $handle = is_link( $file ) ? false : @fopen( $file, 'a+b' );
            if ( $handle === false ) {
                return 0;
            }
            try {
                $size = (int) ( fstat( $handle )['size'] ?? 0 );
                if ( $size > $limit ) {
                    return 0;
                }
                if ( $size === 0 ) {
                    @chmod( $file, 0600 );
                } elseif ( fseek( $handle, -1, SEEK_END ) === 0 && fgetc( $handle ) !== "\n" ) {
                    // 上一次寫到一半就中斷（磁碟滿、程序被中止）：補上換行，這一行才不會接在它後面。
                    $line = "\n" . $line;
                }
                return @fwrite( $handle, $line ) === strlen( $line ) ? $size + strlen( $line ) : 0;
            } finally {
                fclose( $handle );
            }
        };
        return self::locked( $directory, self::LOCK, $write ) ?? $write();
    }

    /** 在排他鎖裡執行 $action；$wait 秒內拿不到鎖時不執行，回傳 null。 */
    private static function locked( string $directory, string $name, callable $action, float $wait = self::WAIT_SECONDS ): mixed {
        $handle = is_link( $directory . $name ) ? false : @fopen( $directory . $name, 'cb' );
        if ( $handle === false ) {
            return null;
        }
        try {
            $deadline = microtime( true ) + $wait;
            while ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
                if ( microtime( true ) >= $deadline ) {
                    return null;
                }
                usleep( 2000 );
            }
            return $action();
        } finally {
            fclose( $handle );
        }
    }
}
