<?php
// tools/php80-lint.php：drop-in 端的檔案（WordPress 載入前執行）語法要維持 PHP 8.0，scripts/build.ps1 在打包前執行這個檢查。
// 這裡確認：
// - 現有的 drop-in 端檔案是乾淨的，清單涵蓋清單上的檔案載入的每一個檔案（之後在 drop-in 加入新檔案、忘了加進清單會失敗）。
// - 每一種 PHP 8.1 以後的語法與函式都會被找到，回報檔名、行號與名稱，結束碼不是 0。常數運算式裡 PHP 8.0 不接受的寫法（轉型、->、
//   match、函式呼叫……）在 PHP 8.0 是編譯錯誤，drop-in 的 try … catch 接不住，每個請求都會失敗，所以一律回報。
// - 看起來像新語法、其實 PHP 8.0 就能用的寫法不會被誤報（名為 never 的函式、->enum 屬性、展開參數、傳參考、字串裡的函式名稱、
//   同一個檔案宣告的 polyfill、attribute 的類別名稱……）。
// - 不是命令列的 PHP（php-cgi）不檢查、結束碼 2；scripts/build.ps1 除了結束碼，還要看到這個工具的結論那一行。
// 範例檔寫在下面：行尾的「// expect: 名稱」是那一行該回報的項目，多個以「; 」分隔；沒有標記的行不能有任何回報。

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

function expect_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
    }
}

/** 以另一個 PHP 程序（不經過命令列殼層）執行檢查工具，回傳 [ 結束碼, 輸出 ]。$binary 是執行的 PHP（預設是這個 PHP）。 */
function run_lint( array $arguments, string $binary = PHP_BINARY ): array {
    $process = proc_open( array_merge( [ $binary, dirname( __DIR__ ) . '/tools/php80-lint.php' ], $arguments ),
        [ 1 => [ 'pipe', 'w' ], 2 => [ 'redirect', 1 ] ], $pipes, dirname( __DIR__ ) );
    if ( ! is_resource( $process ) ) {
        throw new RuntimeException( 'Could not start a PHP process.' );
    }
    $output = (string) stream_get_contents( $pipes[1] );
    fclose( $pipes[1] );
    return [ proc_close( $process ), $output ];
}

/** 輸出裡每個檔案的回報：路徑 => [ '行號: 名稱', ... ]（排序過）。 */
function reports( string $output ): array {
    $reports = [];
    foreach ( preg_split( '/\R/', trim( $output ) ) ?: [] as $line ) {
        if ( preg_match( '~\A(.+):([0-9]+): (.+)\z~', $line, $part ) ) {
            $reports[ $part[1] ][] = $part[2] . ': ' . $part[3];
        }
    }
    foreach ( $reports as &$lines ) {
        sort( $lines );
    }
    return $reports;
}

/** 範例檔行尾標記的預期回報：[ '行號: 名稱', ... ]（排序過）。 */
function expected( string $code ): array {
    $expected = [];
    foreach ( explode( "\n", $code ) as $index => $line ) {
        if ( preg_match( '~// expect: (.+)\z~', rtrim( $line ), $mark ) ) {
            foreach ( explode( '; ', $mark[1] ) as $construct ) {
                $expected[] = ( $index + 1 ) . ': ' . $construct;
            }
        }
    }
    sort( $expected );
    return $expected;
}

$root = dirname( __DIR__ );

// 一、現有的 drop-in 端檔案：沒有 PHP 8.1 以後的語法與函式。
[ $code, $output ] = run_lint( [] );
expect_same( 0, $code, "The drop-in files keep PHP 8.0 syntax:\n" . $output );
expect_same( true, str_contains( $output, 'no PHP 8.1+ syntax or functions' ), 'Say the drop-in files are clean' );
$summary = (string) array_slice( preg_split( '/\R/', trim( $output ) ) ?: [], -1 )[0];

// scripts/build.ps1 在打包前執行檢查：結束碼是 0 還不夠（phpdbg 只編譯、不執行腳本，結束碼也是 0），最後一行要是上面這個結論。
$build = (string) file_get_contents( $root . '/scripts/build.ps1' );
expect_same( true, str_contains( $build, "Join-Path \$projectRoot 'tools/php80-lint.php'" ), 'build.ps1 runs the check' );
expect_same( 1, preg_match( "~\\\$lint\\[-1\\] -notmatch '([^']+)'~", $build, $pattern ), 'build.ps1 checks the last line of the check' );
expect_same( 1, preg_match( '~' . $pattern[1] . '~', $summary ), 'The pattern in build.ps1 matches the summary of a clean check: ' . $summary );

// 清單：設計 7.2 節列出的檔案，以及清單上的檔案載入（require、include）的每一個檔案。載入的路徑要寫成 __DIR__ 或 dirname( __DIR__ )
// 接上字串；其他寫法這裡認不得，測試失敗，要先更新這裡。
[ $code, $output ] = run_lint( [ '--list' ] );
$listed = preg_split( '/\R/', trim( $output ) ) ?: [];
expect_same( 0, $code, 'List the drop-in files' );
foreach ( [ 'templates/early-cache.php', 'src/YSCacheEarlyRequest.php', 'src/YSCacheEarlyStore.php', 'src/YSCacheEarlyOutput.php' ] as $file ) {
    expect_same( true, in_array( $file, $listed, true ), 'Check ' . $file );
}
$loaded = [];
foreach ( $listed as $file ) {
    expect_same( true, is_file( $root . '/' . $file ), 'A listed file exists: ' . $file );
    $tokens = array_values( array_filter( token_get_all( (string) file_get_contents( $root . '/' . $file ) ),
        static fn ( $token ): bool => ! is_array( $token ) || ! in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) );
    foreach ( $tokens as $index => $token ) {
        if ( ! is_array( $token ) || ! in_array( $token[0], [ T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ], true ) ) {
            continue;
        }
        $statement = '';
        for ( $next = $index + 1; isset( $tokens[ $next ] ) && $tokens[ $next ] !== ';'; $next++ ) {
            $statement .= is_array( $tokens[ $next ] ) ? $tokens[ $next ][1] : $tokens[ $next ];
        }
        // 類別載入器：平常由外掛載入；讀取器只在 Redis 拒絕寫入時用它，載入哪些檔案由類別名稱決定。
        if ( $file === 'src/autoload.php' && $statement === '$file' ) {
            continue;
        }
        $matched = preg_match( "~\A(dirname\(__DIR__\)|__DIR__)\.'(/[A-Za-z0-9_/.-]+\.php)'\z~", $statement, $path );
        expect_same( 1, $matched, 'Recognize the path ' . $file . ' loads: ' . $statement );
        $base = $path[1] === '__DIR__' ? dirname( $file ) : dirname( $file, 2 );
        $loaded[] = ltrim( ( $base === '.' ? '' : $base ) . $path[2], '/' );
    }
}
expect_same( true, in_array( 'src/YSCacheEarlyStore.php', $loaded, true ), 'Find the files the drop-in loads' );
expect_same( [], array_values( array_diff( $loaded, $listed ) ), 'Check every file the drop-in loads' );

// 不是命令列的 PHP（與 php 放在同一個資料夾的 php-cgi）：不檢查，結束碼 2。
foreach ( [ 'php-cgi.exe', 'php-cgi' ] as $name ) {
    $cgi = dirname( PHP_BINARY ) . DIRECTORY_SEPARATOR . $name;
    if ( is_file( $cgi ) ) {
        [ $code, $output ] = run_lint( [], $cgi );
        expect_same( 2, $code, "Exit with 2 under php-cgi:\n" . $output );
        expect_same( true, str_contains( $output, 'command-line PHP' ) && ! str_contains( $output, 'no PHP 8.1+' ), 'Say the check needs the command-line PHP' );
        break;
    }
}

// 二、範例檔：每一種 PHP 8.1 以後的語法。
$cases = [
    'clean' => <<<'PHP'
<?php
// PHP 8.0 就能用、看起來像新語法的寫法：一個都不能回報。
namespace Fixture;

use Other\Thing;
use function Other\{helper, array_any};
use Other\{Widget, function array_find_key};
use const Other\LIMIT;

const NEVER = 1;
const ENUM = 'enum';

function never( int $value ): int {
    return $value + NEVER;
}

interface Shape {
    public const SIDES = 0;

    public function area(): float;
}

abstract class Base {
    abstract protected function name(): ?string;
}

final class Clean extends Base implements Shape {
    public const READONLY = 1;
    public const LIST = [ 'a', 'b' ], OTHER = self::READONLY;
    private static $instances = [];
    private ?array $cache = null;
    protected int|false $count = false;
    public $enum;
    public static ?self $last = null;

    public function __construct( private int $size = 1, protected ?string $label = null, public mixed $extra = [ 1, 2 ] ) {}

    public function area(): float {
        return 1.0;
    }

    protected function name(): ?string {
        return $this->label;
    }

    public function readonly(): bool {
        return $this->enum !== null;
    }

    public static function make( string ...$names ): static {
        return new static();
    }

    public function enum(): ?self {
        return null;
    }

    public function never(): int {
        return NEVER;
    }

    public function array_find( callable $callback ): mixed {
        return $callback;
    }

    public static function json_validate( string $json ): bool {
        return $json !== '';
    }

    public function &array_all(): array {
        return self::$instances;
    }
}

function refs( array &$items, Thing &...$things ): int|null {
    $mask = 6 & 3;
    $both = $mask & $mask;
    $mask &= 1;
    $octal = 017 + 0x1F + 0b101 + 1_000;
    return $both + $octal + count( $items );
}

function calls( Clean $clean, array $args, ?Clean $maybe ): array {
    static $cache = [];
    static $limit = PHP_INT_MAX, $names = [ 'a' => LIMIT, 'b' => Clean::READONLY ];
    static $fn;
    $fn ??= static fn ( int $x ): int => $x * 2;
    $closure = static function ( int $x ) use ( $args ): ?int {
        return $x + count( $args );
    };
    $byReference = fn &( array &$list ): array => $list;
    $first = $clean->readonly();
    $second = $clean->enum;
    $third = $clean->enum();
    $spread = helper( ...$args );
    $method = Clean::{'make'}( 'a' );
    $dynamic = Clean::{$args[0]}( ...$args );
    $created = ( new Clean() )->area();
    $plain = new Clean( 2 );
    $bare = new Clean;
    $static = Clean::make();
    $exists = function_exists( 'array_find' ) && function_exists( 'json_validate' ) && str_contains( 'a', 'b' );
    $name = 'array_any';
    $text = "array_all( $name ) and {$clean->enum} str_increment()";
    $other = Other\array_find( $args );
    $relative = namespace\never( 1 );
    $method2 = $clean->array_find( 'strlen' );
    $nullsafe = $maybe?->array_find( 'strlen' );
    $static2 = Clean::json_validate( '{}' );
    $match = match ( $first ) {
        true => 1,
        default => 2,
    };
    $constant = NEVER + \Fixture\NEVER + Clean::READONLY;
    $class = $clean::class;
    $anonymous = new class( 1 ) {
        public function __construct( public int $x ) {}
    };
    try {
        $value = $closure( 1 );
    } catch ( \RuntimeException | \LogicException $error ) {
        $value = null;
    }
    $doc = <<<TEXT
    never readonly enum array_find( {$clean->enum} ) 0o17
    TEXT;
    return [ $value, $anonymous, $text, $doc, $mask ?? null, $fn, $byReference ];
}

#[\Attribute( \Attribute::TARGET_CLASS )]
final class Marker {
    public function __construct( public string $name = 'x', public array $list = [ 1, 2 ] ) {}
}

#[Marker( 'clean', [ Clean::READONLY ] )]
trait Helper {
    public static $shared = 1;

    public function help(): void {}
}

// 成員的 attribute、方法裡的字串插值（{$ 與 ${ 也是括號）之後還有成員。
final class Annotated {
    #[Marker( 'constant' )]
    public const LIMIT = 1, NAME = 'a' . 'b', SIZE = -1 * ( 2 + 3 ) % 4, FLAGS = 1 | 2 & ~4, TEXT = __DIR__ . '/x' . PHP_EOL;
    #[Marker( 'property' )]
    public ?array $items = null;
    public $map = [ 'a' => self::LIMIT, 'b' => Clean::class, 'c' => \PHP_INT_MAX >> 1 ], $flag = ! true || false && null ?? 1;

    #[Marker( 'method' ), \ReturnTypeWillChange]
    public function run( #[Marker( 'parameter' )] int $value = self::LIMIT, string $mode = PHP_OS === 'Linux' ? 'a' : 'b' ): ?int {
        return "{$this->items[0]} ${value}" === '' ? null : $value;
    }

    public const AFTER = <<<'TEXT'
    {$not} interpolated
    TEXT;
    public int $after = 0;
}

// 同一個檔案宣告的 polyfill、從別的命名空間匯入的同名函式、名稱和函式一樣的 attribute 類別：呼叫的都不是 PHP 8.1 以後的全域函式。
function array_find( array $items, callable $callback ): mixed {
    return null;
}

function &array_first( array &$items ): mixed {
    return $items;
}

function polyfills( array $items ): array {
    $class = Clean::class;
    if ( $class !== '' ) {
        $made = new Clean();
    }
    $copy = clone( $made );
    return [ array_find( $items, 'is_int' ), namespace\array_find( $items, 'is_int' ), array_any( $items, 'is_int' ), $copy,
        array_find_key( $items, 'is_int' ), new Widget(), array_first( $items ), new Json_Validate( '{}' ) ];
}

#[\Other\json_validate, array_all( 1 )]
final class Named {}

const CLOSED = 1 ?>
<p>inline</p>
<?php
$reopened = new Clean();
PHP,
    'clean-global' => <<<'PHP'
<?php
// 沒有命名空間：polyfill 宣告在同一個檔案時，array_find() 與 \array_find() 呼叫的都是它。
if ( ! function_exists( 'array_find' ) ) {
    function array_find( array $items, callable $callback ) {
        return null;
    }
}

$found = array_find( [ 1 ], 'is_int' ) ?? \array_find( [ 2 ], 'is_int' ) ?? namespace\array_find( [ 3 ], 'is_int' );
PHP,
    'enum' => <<<'PHP'
<?php
namespace Fixture;

enum Suit // expect: enum (PHP 8.1)
{
    case Hearts;
    case Spades;
}

enum Status: string implements \JsonSerializable // expect: enum (PHP 8.1)
{
    case On = 'on';
    const DEFAULT = self::On;

    public function jsonSerialize(): mixed {
        return $this->value;
    }
}
PHP,
    'readonly-property' => <<<'PHP'
<?php
final class Point {
    public readonly int $x; // expect: readonly property (PHP 8.1)
    readonly public string $label; // expect: readonly property (PHP 8.1)
    public int $y = 0;
}
PHP,
    'readonly-class' => <<<'PHP'
<?php
readonly class Money {} // expect: readonly class (PHP 8.2)
readonly final class Price {} // expect: readonly class (PHP 8.2)
final readonly class Tax {} // expect: readonly class (PHP 8.2)
$value = new readonly class {}; // expect: readonly class (PHP 8.2)
PHP,
    'readonly-promoted' => <<<'PHP'
<?php
final class User {
    public function __construct(
        private readonly int $id, // expect: readonly property (PHP 8.1)
        readonly string $email, // expect: readonly property (PHP 8.1)
        public string $name = '',
    ) {}
}
PHP,
    'never' => <<<'PHP'
<?php
function stop(): never { // expect: never type (PHP 8.1)
    exit;
}

final class Jobs {
    public function fail( string $message ): never { // expect: never type (PHP 8.1)
        throw new \RuntimeException( $message );
    }
}

$abort = static function (): never { exit; }; // expect: never type (PHP 8.1)
$quit = static fn (): never => exit(); // expect: never type (PHP 8.1)
$guard = function () use ( $abort ): never { exit; }; // expect: never type (PHP 8.1)

function &halt(): never { // expect: never type (PHP 8.1)
    exit;
}
PHP,
    'new-in-initializer' => <<<'PHP'
<?php
namespace Fixture;

const SERVICE = new Service(); // expect: new in initializer (PHP 8.1)

function make( Service $service = new Service() ): Service { // expect: new in initializer (PHP 8.1)
    static $cache = new Cache(); // expect: new in initializer (PHP 8.1)
    $local = new Cache();
    return $service;
}

#[Marker( 'x' ), Attr( new Service() )] // expect: new in initializer (PHP 8.1)
final class Holder {}
PHP,
    'first-class-callable' => <<<'PHP'
<?php
$length = strlen(...); // expect: first-class callable syntax (PHP 8.1)
$method = $object->format(...); // expect: first-class callable syntax (PHP 8.1)
$static = Formatter::create(...); // expect: first-class callable syntax (PHP 8.1)
$invoke = $closure(...); // expect: first-class callable syntax (PHP 8.1)
$spread = format( ...$arguments );
PHP,
    'intersection' => <<<'PHP'
<?php
function count_all( \Countable&\Traversable $items ): int { // expect: intersection type (PHP 8.1)
    return 0;
}

function pick(
    Foo &$byReference,
    Foo&Bar &$both, // expect: intersection type (PHP 8.1)
    Foo&Bar ...$rest, // expect: intersection type (PHP 8.1)
): Foo&Bar { // expect: intersection type (PHP 8.1)
    return $both;
}

final class Box {
    private Foo&Bar $item; // expect: intersection type (PHP 8.1)
}
PHP,
    'dnf' => <<<'PHP'
<?php
function load(
    (A&B)|null $value, // expect: DNF type (PHP 8.2)
): (A&B)|C { // expect: DNF type (PHP 8.2)
    return $value;
}

final class Holder {
    public (A&B)|null $item = null; // expect: DNF type (PHP 8.2)
}
PHP,
    'true-type' => <<<'PHP'
<?php
function ok(): true { // expect: true type (PHP 8.2)
    return true;
}

function flag( int|true $value ): void {} // expect: true type (PHP 8.2)
PHP,
    'null-false-type' => <<<'PHP'
<?php
function nothing(): null { // expect: standalone null/false type (PHP 8.2)
    return null;
}

function fail(): false { // expect: standalone null/false type (PHP 8.2)
    return false;
}

function maybe( ?false $value ): void {} // expect: standalone null/false type (PHP 8.2)

function either(): false|null { // expect: standalone null/false type (PHP 8.2)
    return null;
}

final class Holder {
    public null $empty = null; // expect: standalone null/false type (PHP 8.2)
    public int|false $count = false;
}
PHP,
    'typed-constant' => <<<'PHP'
<?php
final class Config {
    public const string NAME = 'ys'; // expect: typed class constant (PHP 8.3)
    const ?int LIMIT = null; // expect: typed class constant (PHP 8.3)
    const int|string KEY = 1, OTHER = 2; // expect: typed class constant (PHP 8.3)
    const PLAIN = 1, SECOND = 2;
    #[Marker]
    const int MARKED = 1; // expect: typed class constant (PHP 8.3)

    public function describe( array $values ): string {
        return "{$values[0]} ${values}";
    }

    const string AFTER = 'x'; // expect: typed class constant (PHP 8.3)
}

interface Settings {
    const array LIST = []; // expect: typed class constant (PHP 8.3)
}

$object = new class( static function (): int { return 1; } ) {
    const int INSIDE = 1; // expect: typed class constant (PHP 8.3)
};
PHP,
    'octal' => <<<'PHP'
<?php
$mode = 0o755; // expect: explicit octal 0o (PHP 8.1)
$mask = 0O17 | 017; // expect: explicit octal 0o (PHP 8.1)
$huge = 0o7777777777777777777777777; // expect: explicit octal 0o (PHP 8.1)
PHP,
    'dynamic-class-constant' => <<<'PHP'
<?php
$value = Config::{$name}; // expect: dynamic class constant fetch (PHP 8.3)
$other = $class::{'LIMIT'}; // expect: dynamic class constant fetch (PHP 8.3)
$call = Config::{'make'}();
const LIMIT = Config::{'LIMIT'}; // expect: dynamic class constant fetch (PHP 8.3)

#[Marker( Config::{'LIMIT'} )] // expect: dynamic class constant fetch (PHP 8.3)
final class Holder {}
PHP,
    'property-hooks' => <<<'PHP'
<?php
final class Person {
    public string $name { // expect: property hooks (PHP 8.4)
        get => 'x';
    }
    public int $age = 0 { // expect: property hooks (PHP 8.4)
        set => max( 0, $value );
    }

    public function __construct(
        public string $email { // expect: property hooks (PHP 8.4)
            set => strtolower( $value );
        },
        public int $plain = 0,
    ) {}

    public function describe(): string {
        return "{$this->name} ${name}";
    }

    public string $after { get => 'y'; } // expect: property hooks (PHP 8.4)
}

interface Named {
    public string $name { get; } // expect: property hooks (PHP 8.4)
}
PHP,
    'asymmetric-visibility' => <<<'PHP'
<?php
final class Account {
    public private(set) int $balance = 0; // expect: asymmetric visibility (PHP 8.4)
    protected(set) string $owner = ''; // expect: asymmetric visibility (PHP 8.4)

    public function __construct(
        public private(set) string $id = '', // expect: asymmetric visibility (PHP 8.4)
    ) {}
}
PHP,
    'final-constant' => <<<'PHP'
<?php
class Base {
    final public const LIMIT = 1; // expect: final class constant (PHP 8.1)
    final const OTHER = 2; // expect: final class constant (PHP 8.1)
    public const PLAIN = 3;
}
PHP,
    'final-property' => <<<'PHP'
<?php
class Holder {
    final public int $count = 0; // expect: final property (PHP 8.4)
    final $legacy; // expect: final property (PHP 8.4)
    public final static $shared = 1; // expect: final property (PHP 8.4)
    public $plain = 1;

    final public function run(): void {}
}
PHP,
    'trait-constant' => <<<'PHP'
<?php
trait Limits {
    public const MAX = 10; // expect: constant in trait (PHP 8.2)

    public function max(): int {
        return self::MAX;
    }
}
PHP,
    'static-initializer' => <<<'PHP'
<?php
function counter( array $items ): int {
    static $start = time(); // expect: non-constant static variable initializer (PHP 8.3)
    static $copy = PHP_EOL, $count = $items; // expect: non-constant static variable initializer (PHP 8.3)
    static $now = Clock::now(); // expect: non-constant static variable initializer (PHP 8.3)
    static $fine = [ 'a' => 1, 'b' => PHP_INT_MAX, 'c' => Clock::ZONE ], $sum = ( 1 + 2 ) * 3;
    static $max = (int) PHP_INT_MAX; // expect: non-constant static variable initializer (PHP 8.3)
    static $family = match ( PHP_OS_FAMILY ) { 'Windows' => 1, default => 2 }; // expect: non-constant static variable initializer (PHP 8.3)
    static $config = include __DIR__ . '/config.php'; // expect: non-constant static variable initializer (PHP 8.3)
    static $host = `hostname`; // expect: non-constant static variable initializer (PHP 8.3)
    static $printed = print 'x'; // expect: non-constant static variable initializer (PHP 8.3)
    static $stringable = PHP_EOL instanceof \Stringable; // expect: non-constant static variable initializer (PHP 8.3)
    static $quiet = @PHP_EOL; // expect: non-constant static variable initializer (PHP 8.3)
    static $double = static fn ( int $x ): int => $x * 2; // expect: non-constant static variable initializer (PHP 8.3)
    static $label = "count: {$items[0]}"; // expect: non-constant static variable initializer (PHP 8.3)
    static $absolute = \strlen( 'x' ); // expect: non-constant static variable initializer (PHP 8.3)
    static $relative = namespace\helper(); // expect: non-constant static variable initializer (PHP 8.3)
    static $qualified = Other\helper(); // expect: non-constant static variable initializer (PHP 8.3)
    static $string = 'strlen'( 'x' ); // expect: non-constant static variable initializer (PHP 8.3)
    static $grouped = ( 'strlen' )( 'x' ); // expect: non-constant static variable initializer (PHP 8.3)
    static $listed = [ 'Clock', 'now' ](); // expect: non-constant static variable initializer (PHP 8.3)
    static $text = <<<TEXT
    plain text
    TEXT;
    return $count;
}

final class Counter {
    public const START = 1;

    public function next(): int {
        static $first = static::START; // expect: non-constant static variable initializer (PHP 8.3)
        static $plain = self::START, $class = self::class, $name = Counter::class;
        return $first + $plain;
    }
}
PHP,
    'new-without-parentheses' => <<<'PHP'
<?php
$name = new Formatter()->format( 'x' ); // expect: new without parentheses (PHP 8.4)
$constant = new Formatter()::DEFAULT; // expect: new without parentheses (PHP 8.4)
$nullsafe = new Formatter( 1 )?->format( 'y' ); // expect: new without parentheses (PHP 8.4)
$index = new Formatter()['x']; // expect: new without parentheses (PHP 8.4)
$invoke = new Formatter()(); // expect: new without parentheses (PHP 8.4)
$variable = new $class()->format( 'x' ); // expect: new without parentheses (PHP 8.4)
$property = new $object->formatter()->format( 'x' ); // expect: new without parentheses (PHP 8.4)
$dimension = new $classes['a']()->format( 'x' ); // expect: new without parentheses (PHP 8.4)
$static = new Formatter::$default()->format( 'x' ); // expect: new without parentheses (PHP 8.4)
$expression = new ( 'Formatter' )()->format( 'x' ); // expect: new without parentheses (PHP 8.4)
$anonymous = new class {}->format(); // expect: new without parentheses (PHP 8.4)
$arguments = new class( 1 ) { public function __construct( public int $x ) {} }->format(); // expect: new without parentheses (PHP 8.4)
$attributed = new #[Marker] class {}->format(); // expect: new without parentheses (PHP 8.4)
$wrapped = ( new Formatter() )->format( 'x' );
$plain = new Formatter( 1 );
$bare = new Formatter;
$dynamic = new $class;
$fetched = new $object->formatter;
$called = new $object->formatter( 1 );
$staticClass = new Formatter::$default( 1 );
$list = [ new Formatter(), new $class(), new class {} ];
PHP,
    'cast-initializer' => <<<'PHP'
<?php
namespace Fixture;

const LEVEL = (int) '1'; // expect: cast in constant expression (PHP 8.5)
const FIRST = 1, SECOND = (string) 2; // expect: cast in constant expression (PHP 8.5)

#[Attr( (bool) 1 )] // expect: cast in constant expression (PHP 8.5)
final class Limits {
    const MAX = (float) '1.5'; // expect: cast in constant expression (PHP 8.5)
    public $count = (int) '1', $list = (array) 'a'; // expect: cast in constant expression (PHP 8.5)
    public static $shared = (int) '2'; // expect: cast in constant expression (PHP 8.5)

    public function run( $flag = (bool) 0 ): int { // expect: cast in constant expression (PHP 8.5)
        return (int) $flag;
    }
}
PHP,
    'property-fetch-initializer' => <<<'PHP'
<?php
const SUIT = Suit::Hearts->value; // expect: property fetch in constant expression (PHP 8.2)

final class Card {
    const NAME = Suit::Hearts?->name; // expect: property fetch in constant expression (PHP 8.2)

    public function label( string $name = Suit::Spades->name ): string { // expect: property fetch in constant expression (PHP 8.2)
        return $name;
    }
}
PHP,
    'attribute-on-constant' => <<<'PHP'
<?php
namespace Fixture;

#[\Deprecated]
const OLD = 1; // expect: attribute on constant (PHP 8.5)

#[Marker]
#[Other( 'x' )]
const OLDER = 2; // expect: attribute on constant (PHP 8.5)

final class Holder {
    #[\Deprecated]
    public const KEPT = 1;
}
PHP,
    'clone-with' => <<<'PHP'
<?php
$copy = clone( $original, [ 'name' => 'x' ] ); // expect: clone with (PHP 8.5)
$named = clone( object: $original ); // expect: clone with (PHP 8.5)
$spread = clone( ...$arguments ); // expect: clone with (PHP 8.5)
$cloner = clone(...); // expect: first-class callable syntax (PHP 8.1)
$plain = clone $original;
$wrapped = clone( $original );
$list = [ clone( $original ), $other ];
PHP,
    'function-imports' => <<<'PHP'
<?php
namespace Fixture;

use function array_find as find; // expect: array_find() (PHP 8.4)
use function \array_any as any, Other\helper; // expect: array_any() (PHP 8.4)

$first = find( $items, 'is_int' ); // expect: array_find() (PHP 8.4)
$some = any( $items, 'is_int' ) || helper( $items ); // expect: array_any() (PHP 8.4)
PHP,
    'function-relative' => <<<'PHP'
<?php
// 沒有命名空間：namespace\array_find() 就是全域的 array_find()。
$first = namespace\array_find( $items, 'is_int' ); // expect: array_find() (PHP 8.4)
PHP,
    'pipe' => <<<'PHP'
<?php
$result = 'text' |> 'strtoupper'; // expect: pipe operator (PHP 8.5)
PHP,
    'void-cast' => <<<'PHP'
<?php
(void) compute(); // expect: (void) cast (PHP 8.5)
$kept = (int) compute();
PHP,
    'closure-initializer' => <<<'PHP'
<?php
namespace Fixture;

function run( \Closure $step = static function (): int { return 1; } ): int { // expect: closure in constant expression (PHP 8.5)
    return $step();
}

const STEP = static function (): int { // expect: closure in constant expression (PHP 8.5)
    return 2;
};

const LENGTH = strlen(...); // expect: first-class callable syntax (PHP 8.1)
const MARKED = #[Marker] static function (): int { return 3; }; // expect: closure in constant expression (PHP 8.5)

#[Attr( static function (): void {} )] // expect: closure in constant expression (PHP 8.5)
final class Holder {}
PHP,
    'final-promoted' => <<<'PHP'
<?php
class Point {
    public function __construct( final public int $x = 0 ) {} // expect: final promoted property (PHP 8.5)
}
PHP,
    'function-forms' => <<<'PHP'
<?php
namespace Fixture;

$a = \array_find( $items, 'is_int' ); // expect: array_find() (PHP 8.4)
$b = ARRAY_IS_LIST( $items ); // expect: array_is_list() (PHP 8.1)
$c = array_any(...); // expect: array_any() (PHP 8.4); first-class callable syntax (PHP 8.1)
$d = Json_Validate( '{}' ) && mb_trim( ' x ' ); // expect: json_validate() (PHP 8.3); mb_trim() (PHP 8.4)
$e = ini_parse_quantity( '1M' ); // expect: ini_parse_quantity() (PHP 8.2)
$f = array_first( $items ) ?? array_last( $items ); // expect: array_first() (PHP 8.5); array_last() (PHP 8.5)
$g = $object->array_find( 1 ) . $object?->array_any( 2 ) . Other\json_validate( '1' ) . 'array_all()';
$h = \array_find_key( $items, 'is_int' ); // expect: array_find_key() (PHP 8.4)

// 這個命名空間的 polyfill：\array_find_key() 呼叫的仍是全域的函式。同名的方法不是 polyfill：mb_trim() 呼叫的仍是全域的函式。
function array_find_key( array $items, callable $callback ): mixed {
    return null;
}

final class Trimmer {
    public function mb_trim( string $text ): string {
        return $text;
    }
}
PHP,
];

// 設計 7.2 節列出的函式：各自寫成一個呼叫。
$functions = [
    'array_is_list' => '8.1', 'enum_exists' => '8.1', 'fsync' => '8.1', 'fdatasync' => '8.1',
    'json_validate' => '8.3', 'mb_str_pad' => '8.3', 'str_increment' => '8.3', 'str_decrement' => '8.3',
    'array_find' => '8.4', 'array_find_key' => '8.4', 'array_any' => '8.4', 'array_all' => '8.4',
    'mb_trim' => '8.4', 'mb_ltrim' => '8.4', 'mb_rtrim' => '8.4', 'mb_ucfirst' => '8.4', 'mb_lcfirst' => '8.4',
];
foreach ( $functions as $function => $version ) {
    $cases[ 'function-' . $function ] = "<?php\nnamespace Fixture;\n\n\$result = $function( \$value ); // expect: $function() (PHP $version)\n";
}

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ys-cache-php80-lint-' . bin2hex( random_bytes( 6 ) );
if ( ! mkdir( $directory, 0700 ) ) {
    throw new RuntimeException( 'Could not create the fixture directory.' );
}
try {
    $paths = [];
    foreach ( $cases as $name => $source ) {
        $paths[ $name ] = $directory . DIRECTORY_SEPARATOR . $name . '.php';
        file_put_contents( $paths[ $name ], $source );
    }

    // 全部一起檢查：有問題時結束碼是 1，每一行是「檔名:行號: 名稱」。
    [ $code, $output ] = run_lint( array_values( $paths ) );
    expect_same( 1, $code, "Exit with 1 when there is PHP 8.1+ syntax:\n" . $output );
    $reports = reports( $output );
    foreach ( $cases as $name => $source ) {
        expect_same( expected( $source ), $reports[ $paths[ $name ] ] ?? [], 'Report exactly the marked lines in ' . $name );
    }
    expect_same( [], array_diff( array_keys( $reports ), $paths ), 'Report only the checked files' );
    expect_same( true, count( $functions ) === 17 && count( $cases ) > 40, 'Check every case' );

    // 乾淨的檔案單獨檢查：結束碼 0，沒有任何回報。
    [ $code, $output ] = run_lint( [ $paths['clean'] ] );
    expect_same( [ 0, [] ], [ $code, reports( $output ) ], "No false positives:\n" . $output );

    // 無法檢查：讀不到的檔案、這個 PHP 版本無法解析的檔案。結束碼 2，打包一樣中止。
    $broken = $directory . DIRECTORY_SEPARATOR . 'broken.php';
    file_put_contents( $broken, "<?php\nfunction (\n" );
    [ $code, $output ] = run_lint( [ $broken ] );
    expect_same( 2, $code, "Exit with 2 when a file cannot be parsed:\n" . $output );
    expect_same( true, str_contains( $output, $broken . ':' ) && str_contains( $output, 'cannot parse' ), 'Say which file cannot be parsed' );
    [ $code, $output ] = run_lint( [ $directory . DIRECTORY_SEPARATOR . 'missing.php' ] );
    expect_same( 2, $code, "Exit with 2 when a file is missing:\n" . $output );
    expect_same( true, str_contains( $output, 'missing.php: cannot read' ), 'Say which file is missing' );
} finally {
    foreach ( glob( $directory . DIRECTORY_SEPARATOR . '*.php' ) ?: [] as $file ) {
        unlink( $file );
    }
    rmdir( $directory );
}

echo 'php80-lint: ' . count( $cases ) . " fixtures, drop-in files clean\n";
