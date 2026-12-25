<?php

/**
 * 清除的紀錄只在真的清了之後才寫：整站的在 YSCacheClears，每一頁的是頁面世代。沒清成卻記成清過時，同步庫存的程式之後不會再清
 * （YSCacheInvalidation::dealtWith()），渲染到一半的舊頁面也可能存進去。
 */

declare( strict_types=1 );

namespace YangSheep\Cache {
    /** 提前快取的替身：$works 是 false 時清不掉。 */
    final class YSCacheEarly {
        public static bool $works = true;

        public static function invalidate( ?string $path = null, string $reason = '' ): bool {
            return self::$works;
        }
    }
}

namespace {
    use YangSheep\Cache\Database\YSCacheSettingsRepo as Repo;
    use YangSheep\Cache\YSCacheEarly;

    define( 'ABSPATH', __DIR__ );

    /** 設定資料表在 $rows；$works 是 false 時寫不進去。 */
    final class FixtureDb {
        public string $prefix = 'wp_';
        public array $rows = [];
        public bool $works = true;

        public function replace( string $table, array $row ): int|false {
            if ( ! $this->works ) {
                return false;
            }
            $this->rows[ $row['setting_name'] ] = $row['setting_value'];
            return 1;
        }

        public function prepare( string $query, ...$args ): string {
            return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
        }

        public function query( string $query ): int {
            return 0;
        }

        public function get_results( string $query ): array {
            preg_match_all( "/'([^']+)'/", $query, $names );
            $rows = array_intersect_key( $this->rows, array_flip( $names[1] ) );
            return array_map( static fn ( string $name, string $value ): object => (object) [ 'setting_name' => $name, 'setting_value' => $value ], array_keys( $rows ), $rows );
        }
    }

    function get_current_blog_id(): int {
        return 1;
    }

    function get_option( string $name, $default = false ) {
        return $GLOBALS['options'][ $name ] ?? $default;
    }

    function update_option( string $name, $value, $autoload = null ): bool {
        $GLOBALS['options'][ $name ] = $value;
        return true;
    }

    function wp_doing_cron(): bool {
        return true;
    }

    function wp_generate_uuid4(): string {
        return bin2hex( random_bytes( 16 ) );
    }

    function expect_same( $expected, $actual, string $message ): void {
        if ( $expected !== $actual ) {
            throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
        }
    }

    require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
    require dirname( __DIR__ ) . '/src/YSCacheClears.php';
    require dirname( __DIR__ ) . '/src/Database/YSCacheSettingsRepo.php';

    $GLOBALS['wpdb'] = $db = new FixtureDb();
    $purged = static fn ( string $path ): bool => abs( (int) Repo::pageGenerations( $path )[1] - time() ) < 5;

    // 提前快取清不掉，或世代寫不進資料表：什麼都沒有記。
    foreach ( [ 'The early cache' => [ false, true ], 'The database' => [ true, false ] ] as $what => [ $early, $database ] ) {
        YSCacheEarly::$works = $early;
        $db->works = $database;
        expect_same( [ false, false, [], [] ], [ Repo::invalidate( 'many' ), Repo::invalidatePage( '/shop/1001/', false ), $db->rows, $GLOBALS['options'] ?? [] ], $what . ' cannot be cleared: nothing is noted' );
    }

    YSCacheEarly::$works = $db->works = true;
    expect_same( [ true, [ 'generation' ], [ 'many' ] ], [ Repo::invalidate( 'many' ), array_keys( $db->rows ), array_column( $GLOBALS['options']['ys_cache_clears'], 'reason' ) ], 'The whole site was cleared' );
    expect_same( [ false, true, true, true, true, false, false ], [ $purged( '/shop/linen/' ), Repo::invalidatePage( '/Shop/Linen/', false ), $purged( '/shop/linen/' ), $purged( '/shop/linen' ),
        $purged( '/SHOP/LINEN/page/2/' ), $purged( '/shop/' ), $purged( '/' ) ], 'One page was cleared, in every way its address is written' );
    // 數字結尾的網址和上一層同一組。
    expect_same( [ true, true, true, false ], [ Repo::invalidatePage( '/item/1001/', false ), $purged( '/item/1001/' ), $purged( '/item/' ), $purged( '/' ) ], 'A page whose address ends with a number was cleared' );

    echo "Purge record checks passed.\n";
}
