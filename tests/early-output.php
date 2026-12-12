<?php

// 最外層的輸出緩衝（YSCacheEarlyOutput）：寫入端什麼時候拿到完整的頁面，什麼時候只知道這次不能寫入。

use YangSheep\Cache\YSCacheEarlyOutput;
use YangSheep\Cache\YSCacheEarlyStore;

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/src/YSCacheEarlyStore.php';
require dirname( __DIR__ ) . '/src/YSCacheEarlyOutput.php';

/**
 * 在只有一層底層緩衝的環境裡執行一次請求，回傳寫入端能不能接手、送給訪客的內容、寫入端收到的內容（每次呼叫一項）。
 * $before 在寫入端接手之前執行（外掛載入與 init），$page 是接手之後的頁面。
 */
function fixture_request( ?callable $before, callable $page, bool $open = true ): array {
    // 每個情境從乾淨的狀態開始（正式環境每個請求只用一次）。
    foreach ( [ 'open' => false, 'level' => null, 'writer' => null ] as $name => $value ) {
        ( new ReflectionProperty( YSCacheEarlyOutput::class, $name ) )->setValue( null, $value );
    }
    $received = [];
    ob_start();
    $base = ob_get_level();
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
    while ( ob_get_level() > $base ) {
        ob_end_flush();
    }
    return [ $captured, (string) ob_get_clean(), $received ];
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
