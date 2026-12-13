<?php

// 最外層的輸出緩衝（YSCacheEarlyOutput）：寫入端什麼時候拿到完整的頁面，什麼時候只知道這次不能寫入。

use YangSheep\Cache\YSCacheEarlyOutput;
use YangSheep\Cache\YSCacheEarlyStore;

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/fixtures/output-layers.php';
require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
require dirname( __DIR__ ) . '/src/YSCacheEarlyOutput.php';

/** 最底下那一層：收下送給訪客的內容。名稱與其他緩衝都不同，測試裡的外掛不會關掉它。 */
function fixture_sent( string $html ): string {
    return $html;
}

/**
 * 在讀取器之前已經開著一層緩衝的環境裡執行一次請求：$first 是 php.ini 的 output_buffering（預設 4096；0 是 On），或 wp-config.php 開啟的
 * 緩衝的回呼。回傳寫入端能不能接手、送給訪客的內容、寫入端收到的內容（每次呼叫一項）。$before 在寫入端接手之前執行（外掛載入與
 * init），參數是那一層的層數；$page 是接手之後的頁面。$printed 是讀取器之前就輸出的內容（例如 wp-config.php 開頭的空白）。
 */
function fixture_request( ?callable $before, callable $page, bool $open = true, int|callable $first = 4096, string $printed = '' ): array {
    // 每個情境從乾淨的狀態開始（正式環境每個請求只用一次）。
    foreach ( ( new ReflectionClass( YSCacheEarlyOutput::class ) )->getProperties() as $property ) {
        $property->setValue( null, $property->getDefaultValue() );
    }
    $received = [];
    ob_start( 'fixture_sent' );
    $sent = ob_get_level();
    is_int( $first ) ? ob_start( null, $first ) : ob_start( $first );
    $base = ob_get_level();
    echo $printed;
    if ( $open ) {
        YSCacheEarlyOutput::open();
    }
    if ( $before !== null ) {
        $before( $base );
    }
    $captured = YSCacheEarlyOutput::capture( static function ( ?string $html ) use ( &$received ): void {
        $received[] = $html;
    } );
    $page();
    while ( ob_get_level() > $sent ) {
        ob_end_flush();
    }
    return [ $captured, (string) ob_get_clean(), $received ];
}

/** wp-config.php 開啟的緩衝。 */
function fixture_wpconfig( string $html ): string {
    return strrev( $html );
}

/** 外掛自己的改寫。 */
function fixture_upper( string $html ): string {
    return strtoupper( $html );
}

/** 以 PHP 8.4 以前的方式替匿名函式的緩衝命名，執行一個情境。 */
function fixture_before_php85( callable $scenario ): array {
    $GLOBALS['fixture_old_layer_names'] = true;
    $result = $scenario();
    unset( $GLOBALS['fixture_old_layer_names'] );
    return $result;
}

/** 外掛以迴圈關掉輸出緩衝，直到剩下 $level 層。 */
function fixture_close( int $level ): void {
    while ( ob_get_level() > $level ) {
        ob_end_clean();
    }
}

$checks = [
    'A page rendered in one piece reaches the writer once, after every inner buffer' => [
        fixture_request( null, static function (): void {
            ob_start( static fn ( string $html ): string => strtoupper( $html ) );
            echo 'page';
        } ),
        [ true, 'PAGE', [ 'PAGE' ] ],
    ],
    'Stray output that a plugin discards with ob_clean() is not part of the page' => [
        fixture_request( static function (): void {
            echo "\n";
            ob_clean();
        }, static function (): void {
            echo 'page';
        } ),
        [ true, 'page', [ 'page' ] ],
    ],
    'Emptying the buffer during the page keeps what comes after it' => [
        fixture_request( null, static function (): void {
            echo 'draft';
            ob_clean();
            echo 'page';
        } ),
        [ true, 'page', [ 'page' ] ],
    ],
    'Flushing an empty buffer changes nothing' => [
        fixture_request( static function (): void {
            ob_flush();
        }, static function (): void {
            ob_flush();
            echo 'page';
        } ),
        [ true, 'page', [ 'page' ] ],
    ],
    'Output sent before the writer takes over means the writer cannot see the whole response' => [
        fixture_request( static function (): void {
            echo 'early ';
            ob_flush();
        }, static function (): void {
            echo 'page';
        } ),
        [ false, 'early page', [] ],
    ],
    'A buffer that was flushed and then closed is not opened again' => [
        fixture_request( static function (): void {
            echo 'early ';
            ob_flush();
            ob_end_clean();
        }, static function (): void {
            echo 'page';
        } ),
        [ false, 'early page', [] ],
    ],
    'Sending part of the page tells the writer that the page is not complete' => [
        fixture_request( null, static function (): void {
            echo 'first ';
            ob_flush();
            echo 'second';
        } ),
        [ true, 'first second', [ null ] ],
    ],
    'Discarding the page at the end tells the writer that nothing was sent' => [
        fixture_request( null, static function (): void {
            echo 'page';
            ob_end_clean();
        } ),
        [ true, '', [ null ] ],
    ],
    'A plugin that closes every buffer and opens none: the buffer is opened again' => [
        fixture_request( static function ( int $base ): void {
            while ( ob_get_level() > $base ) {
                ob_end_clean();
            }
        }, static function (): void {
            echo 'page';
        } ),
        [ true, 'page', [ 'page' ] ],
    ],
    'A plugin that closes every buffer and opens its own: the writer is not asked' => [
        fixture_request( static function ( int $base ): void {
            while ( ob_get_level() > $base ) {
                ob_end_clean();
            }
            ob_start( static fn ( string $html ): string => strtoupper( $html ) );
        }, static function (): void {
            echo 'page';
        } ),
        [ false, 'PAGE', [] ],
    ],
    // php.ini 開著 output_buffering 時，外掛的迴圈通常連那一層也關掉。
    'A plugin that closes every buffer, the one of php.ini included, and opens none: the buffer is opened again' => [
        fixture_request( static function ( int $base ): void {
            fixture_close( $base - 1 );
        }, static function (): void {
            echo 'page';
        } ),
        [ true, 'page', [ 'page' ] ],
    ],
    'A plugin that replaces the buffer of php.ini with its own: the writer is not asked' => [
        fixture_request( static function ( int $base ): void {
            fixture_close( $base - 1 );
            ob_start( static fn ( string $html ): string => strtoupper( $html ) );
        }, static function (): void {
            echo 'page';
        } ),
        [ false, 'PAGE', [] ],
    ],
    'A plugin that replaces the buffer of php.ini with a plain one: the writer is not asked' => [
        fixture_request( static function ( int $base ): void {
            fixture_close( $base - 1 );
            ob_start();
        }, static function (): void {
            echo 'page';
            echo strtoupper( (string) ob_get_clean() );
        } ),
        [ false, 'PAGE', [] ],
    ],
    // output_buffering=On 與外掛自己的 ob_start() 看起來一模一樣：分不出是哪一個就不接手。
    'A plugin that replaces an unlimited buffer of php.ini with a plain one: the writer is not asked' => [
        fixture_request( static function ( int $base ): void {
            fixture_close( $base - 1 );
            ob_start();
        }, static function (): void {
            echo 'page';
            echo strtoupper( (string) ob_get_clean() );
        }, true, 0 ),
        [ false, 'PAGE', [] ],
    ],
    'A plugin that closes every buffer, an unlimited one of php.ini included, and opens none: the buffer is opened again' => [
        fixture_request( static function ( int $base ): void {
            fixture_close( $base - 1 );
        }, static function (): void {
            echo 'page';
        }, true, 0 ),
        [ true, 'page', [ 'page' ] ],
    ],
    // 外掛只關掉我們這一層（例如清掉開頭的空白）：底下還是 php.ini 的那一層，照常寫入，否則這種主機上的每一頁都不會快取。
    'A plugin that closes only our buffer while an unlimited one of php.ini stays open: the buffer is opened again' => [
        fixture_request( static function ( int $base ): void {
            fixture_close( $base );
        }, static function (): void {
            echo 'page';
        }, true, 0 ),
        [ true, 'page', [ 'page' ] ],
    ],
    'What an unlimited buffer of php.ini already holds is still sent' => [
        fixture_request( null, static function (): void {
            echo 'page';
        }, true, 0, "\n" ),
        [ true, "\npage", [ 'page' ] ],
    ],
    'An unlimited buffer of php.ini does not matter while ours is still open' => [
        fixture_request( null, static function (): void {
            echo 'page';
        }, true, 0 ),
        [ true, 'page', [ 'page' ] ],
    ],
    // wp-config.php 先開了自己的緩衝：外掛只關掉上面的就重新開啟；外掛連它也關掉、換成自己的就不接手。
    'A plugin that closes only our buffer while a named one of wp-config.php stays open: the buffer is opened again' => [
        fixture_request( static function ( int $base ): void {
            fixture_close( $base );
        }, static function (): void {
            echo 'page';
        }, true, 'fixture_wpconfig' ),
        [ true, 'egap', [ 'page' ] ],
    ],
    'A plugin that replaces a named buffer of wp-config.php with its own: the writer is not asked' => [
        fixture_request( static function ( int $base ): void {
            fixture_close( $base - 1 );
            ob_start( 'fixture_upper' );
        }, static function (): void {
            echo 'page';
        }, true, 'fixture_wpconfig' ),
        [ false, 'PAGE', [] ],
    ],
    'A plugin that closes only our buffer while a closure of wp-config.php stays open: the buffer is opened again' => [
        fixture_request( static function ( int $base ): void {
            fixture_close( $base );
        }, static function (): void {
            echo 'page';
        }, true, static fn ( string $html ): string => strrev( $html ) ),
        [ true, 'egap', [ 'page' ] ],
    ],
    'A plugin that replaces a closure of wp-config.php with its own closure: the writer is not asked' => [
        fixture_request( static function ( int $base ): void {
            fixture_close( $base - 1 );
            ob_start( static fn ( string $html ): string => strtoupper( $html ) );
        }, static function (): void {
            echo 'page';
        }, true, static fn ( string $html ): string => strrev( $html ) ),
        [ false, 'PAGE', [] ],
    ],
    // PHP 8.4 以前每個匿名函式的緩衝都叫 Closure::__invoke，分不出是誰開的：有這種緩衝開著就不接手。
    'Before PHP 8.5, a plugin that replaces a closure of wp-config.php with its own closure: the writer is not asked' => [
        fixture_before_php85( static fn (): array => fixture_request( static function ( int $base ): void {
            fixture_close( $base - 1 );
            ob_start( static fn ( string $html ): string => strtoupper( $html ) );
        }, static function (): void {
            echo 'page';
        }, true, static fn ( string $html ): string => strrev( $html ) ) ),
        [ false, 'PAGE', [] ],
    ],
    'Before PHP 8.5, closures that were all closed do not matter: the buffer is opened again' => [
        fixture_before_php85( static fn (): array => fixture_request( static function ( int $base ): void {
            fixture_close( $base - 1 );
        }, static function (): void {
            echo 'page';
        }, true, static fn ( string $html ): string => strrev( $html ) ) ),
        [ true, 'page', [ 'page' ] ],
    ],
    'Without the reader there is no buffer to write from' => [
        fixture_request( null, static function (): void {
            echo 'page';
        }, false ),
        [ false, 'page', [] ],
    ],
];
foreach ( $checks as $message => [ $actual, $expected ] ) {
    if ( $actual !== $expected ) {
        throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
    }
}

// 可存大小的頁面完整交給寫入端；多一個位元組就直接送出，寫入端只知道不完整。
foreach ( [ [ YSCacheEarlyStore::MAX_HTML, true ], [ YSCacheEarlyStore::MAX_HTML + 1, false ] ] as [ $bytes, $complete ] ) {
    $html = str_repeat( 'x', $bytes );
    [ $captured, $sent, $received ] = fixture_request( null, static function () use ( $html ): void {
        echo $html;
    } );
    if ( [ $captured, $sent === $html, $received === [ $complete ? $html : null ] ] !== [ true, true, true ] ) {
        throw new RuntimeException( "A page of $bytes bytes: " . var_export( [ $captured, strlen( $sent ), array_map( static fn ( $part ) => $part === null ? null : strlen( $part ), $received ) ], true ) );
    }
}

echo "Outermost output buffer checks passed.\n";
