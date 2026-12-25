<?php

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * 最近幾次清除全站：什麼時候、被什麼觸發，列在設定頁與 wp ys-cache status。清除全站之後每一頁都要重做；快取一直不見時，先看這裡是
 * 哪個外掛在改什麼。
 *
 * 原因是 WordPress 掛鉤的名稱，加上選項、文章或分類的編號；我們自己的動作（按鈕、存設定、更新）用固定的代號，describe() 換成文字。
 * 不記是誰，也不記內容。
 */
final class YSCacheClears {
    /** 紀錄。不跟著其他選項一起載入：只有清除全站與看狀態時才讀。 */
    public const OPTION = 'ys_cache_clears';
    private const KEEP = 10;
    /** 同樣的原因在這段時間內又清，算在同一筆：匯入時每個請求都清，不能擠掉之前的紀錄。 */
    private const TOGETHER = 3600;
    /** 一個請求會從幾個地方清除，只算一次；命令列一個程序跑很久，隔這麼久再清就是另一次。 */
    private const SAME = 10;
    private const LENGTH = 120;
    /** 這些掛鉤不是原因：清除多半留到請求結束時才做。 */
    private const NOT_REASONS = [ 'shutdown', 'ys_cache_purged_all' ];
    /** Action Scheduler（WooCommerce 等外掛的排隊工作）執行佇列的掛鉤：說得出是哪個外掛的是包在裡面的那個工作。 */
    private const QUEUES = [ 'action_scheduler_run_queue', 'wp_ajax_as_async_request_queue_runner', 'wp_ajax_nopriv_as_async_request_queue_runner' ];
    /** 這個請求什麼時候記過。以站的編號分開：多站網路可能在同一個請求裡逐站清除。 */
    private static array $recorded = [];
    /** 這個請求停用了外掛的站（forget()）。 */
    private static array $off = [];

    /**
     * 正在執行的掛鉤，加上它改的是什麼（$what：選項名稱、文章類型與編號……）。包在別的掛鉤裡時附上最外層的那個：AJAX 動作、排程的工作
     * 說得出是哪個外掛。要在改變的當下呼叫，請求結束時已經看不出來。
     */
    public static function hook( string $what = '' ): string {
        $hooks = array_values( array_diff( (array) ( $GLOBALS['wp_current_filter'] ?? [] ), self::NOT_REASONS ) );
        $hook = (string) array_pop( $hooks );
        $around = array_values( array_diff( $hooks, self::QUEUES ) )[0] ?? $hooks[0] ?? $hook;
        return trim( $hook . ' ' . $what ) . ( $around !== $hook ? ' in ' . self::rest( $around ) : '' );
    }

    /** REST API 的請求都包在 parse_request 裡：換成命名空間，才看得出是哪個外掛。網址的其他部分可能有權杖，不記。 */
    private static function rest( string $hook ): string {
        $route = $GLOBALS['wp']->query_vars['rest_route'] ?? null;
        $server = $GLOBALS['wp_rest_server'] ?? null;
        if ( $hook !== 'parse_request' || ! is_string( $route ) || ! $server instanceof \WP_REST_Server ) {
            return $hook;
        }
        $found = '';
        foreach ( $server->get_namespaces() as $namespace ) {
            if ( strlen( $namespace ) > strlen( $found ) && str_starts_with( $route . '/', '/' . $namespace . '/' ) ) {
                $found = $namespace;
            }
        }
        return $found === '' ? $hook : 'REST ' . $found;
    }

    /** 清除了全站。$reason 是代號或 hook() 的結果，沒有說明時是正在執行的掛鉤。任何失敗都不影響清除。 */
    public static function record( string $reason = '' ): void {
        $now = time();
        $blog = get_current_blog_id();
        if ( isset( self::$off[ $blog ] ) || ( isset( self::$recorded[ $blog ] ) && $now - self::$recorded[ $blog ] < self::SAME ) ) {
            return;
        }
        self::$recorded[ $blog ] = $now;
        try {
            $reason = $reason === '' ? self::hook() : $reason;
            // 選單名稱是中文的後台頁面，WordPress 給的掛鉤名稱是編碼過的（%e5%95%86…）。
            $decoded = rawurldecode( $reason );
            // 只留名稱會用到的字元：看不懂的位元組與控制字元存不進資料庫，也不能印到終端機上。
            $reason = trim( (string) preg_replace( '~[^\p{L}\p{N}_./:-]+~u', ' ', preg_match( '//u', $decoded ) === 1 ? $decoded : $reason ) );
            $clear = [ 'first' => $now, 'last' => $now, 'count' => 1, 'reason' => mb_substr( $reason, 0, self::LENGTH ), 'source' => self::source() ];
            $clears = self::recent();
            foreach ( $clears as $n => $old ) {
                if ( $old['reason'] === $clear['reason'] && $old['source'] === $clear['source'] && $now >= $old['last'] && $now - $old['last'] <= self::TOGETHER ) {
                    $clear['first'] = $old['first'];
                    $clear['count'] += $old['count'];
                    unset( $clears[ $n ] );
                    break;
                }
            }
            update_option( self::OPTION, array_slice( [ $clear, ...$clears ], 0, self::KEEP ), false );
        } catch ( \Throwable $failure ) {
            return;
        }
    }

    /** @return array<int,array{first:int,last:int,count:int,reason:string,source:string}> 新的在前面。 */
    public static function recent(): array {
        return array_values( array_filter( (array) get_option( self::OPTION, [] ), static fn ( $clear ): bool => is_array( $clear )
            && is_int( $clear['first'] ?? null ) && is_int( $clear['last'] ?? null ) && is_int( $clear['count'] ?? null )
            && is_string( $clear['reason'] ?? null ) && is_string( $clear['source'] ?? null ) ) );
    }

    /** 一筆紀錄的說明（還沒有跳脫）。 */
    public static function describe( array $clear ): string {
        $reasons = [
            'manual'     => __( 'purge button or command', 'ys-cache' ),
            'settings'   => __( 'YS CACHE settings saved', 'ys-cache' ),
            'activated'  => __( 'the cache was turned on', 'ys-cache' ),
            'updated'    => __( 'YS CACHE updated', 'ys-cache' ),
            'rules'      => __( 'the cache rules or the languages of the site changed', 'ys-cache' ),
            'attached'   => __( 'advanced-cache.php was put back', 'ys-cache' ),
            'many'       => __( 'more than 300 pages changed at once', 'ys-cache' ),
            'everywhere' => __( 'content that most pages show changed', 'ys-cache' ),
            'content'    => __( 'content changed, and this site can only be purged as a whole', 'ys-cache' ),
            'pages'      => __( 'too many pages were purged one by one', 'ys-cache' ),
            'folder'     => __( 'a single page could not be purged in the cache folder', 'ys-cache' ),
            'unreadable' => __( 'content changed while the YS CACHE settings could not be read from the database', 'ys-cache' ),
            'owed'       => __( 'an earlier change that could not be purged everywhere at the time', 'ys-cache' ),
            ''           => __( 'unknown', 'ys-cache' ),
        ];
        $sources = [
            'cron'    => 'WP-Cron',
            'cli'     => __( 'command line', 'ys-cache' ),
            'user'    => __( 'signed-in user', 'ys-cache' ),
            'visitor' => __( 'request without sign-in', 'ys-cache' ),
        ];
        [ $code, $detail ] = explode( ' ', $clear['reason'], 2 ) + [ 1 => '' ];
        $reason = $reasons[ $code ] ?? $clear['reason'];
        if ( isset( $reasons[ $code ] ) && $detail !== '' ) {
            /* translators: 1: what caused the purge, 2: the post types it is about. */
            $reason = sprintf( __( '%1$s: %2$s', 'ys-cache' ), $reason, $detail );
        }
        $text = sprintf(
            /* translators: 1: date and time, 2: what caused the purge (a sentence, or the name of a WordPress hook), 3: who started it. */
            __( '%1$s — %2$s (%3$s)', 'ys-cache' ),
            wp_date( 'Y-m-d H:i', $clear['last'] ),
            $reason,
            $sources[ $clear['source'] ] ?? $clear['source']
        );
        return $clear['count'] < 2 ? $text : sprintf(
            /* translators: 1: the sentence about the latest purge, 2: how many times, 3: date and time of the first one. */
            __( '%1$s, %2$s times since %3$s', 'ys-cache' ),
            $text,
            number_format_i18n( $clear['count'] ),
            wp_date( 'Y-m-d H:i', $clear['first'] )
        );
    }

    /** 停用外掛：刪掉紀錄。同一個請求結束時還可能清除全站，不再寫回去。 */
    public static function forget(): void {
        self::$off[ get_current_blog_id() ] = true;
        unset( self::$recorded[ get_current_blog_id() ] );
        delete_option( self::OPTION );
    }

    /** 啟用外掛：同一個請求裡先停用過的話，重新開始記。 */
    public static function activate(): void {
        unset( self::$off[ get_current_blog_id() ] );
    }

    /** 誰觸發的。WordPress 的 init 之前還沒有決定使用者：提早去問會讓其他外掛提早執行。 */
    private static function source(): string {
        if ( wp_doing_cron() ) {
            return 'cron';
        }
        if ( YSCacheStorage::commandLine() ) {
            return 'cli';
        }
        return did_action( 'init' ) > 0 && is_user_logged_in() ? 'user' : 'visitor';
    }
}
