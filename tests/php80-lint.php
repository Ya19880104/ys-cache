<?php
// tools/php80-lint.php：drop-in 端的檔案（WordPress 載入前執行）語法要維持 PHP 8.0，scripts/build.ps1 在打包前執行這個檢查。
// 這裡確認：
// - 現有的 drop-in 端檔案是乾淨的，清單涵蓋 templates/early-cache.php 載入的每一個檔案（之後在 drop-in 加入新檔案、忘了加進清單會失敗）。
// - 每一種 PHP 8.1 以後的語法與函式都會被找到，回報檔名、行號與名稱，結束碼不是 0。
// - 看起來像新語法、其實 PHP 8.0 就能用的寫法不會被誤報（名為 never 的函式、->enum 屬性、展開參數、傳參考、字串裡的函式名稱……）。
// 範例檔寫在下面：行尾的「// expect: 名稱」是那一行該回報的項目，多個以「; 」分隔；沒有標記的行不能有任何回報。

if ( PHP_SAPI !== 'cli' ) {
    exit;
}

function expect_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . ': ' . var_export( $actual, true ) );
    }
}

/** 以另一個 PHP 程序（不經過命令列殼層）執行檢查工具，回傳 [ 結束碼, 輸出 ]。 */
function run_lint( array $arguments ): array {
    $process = proc_open( array_merge( [ PHP_BINARY, dirname( __DIR__ ) . '/tools/php80-lint.php' ], $arguments ),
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

// 清單：設計 7.2 節列出的檔案，以及 templates/early-cache.php 載入的每一個 src 檔案。
[ $code, $output ] = run_lint( [ '--list' ] );
$listed = preg_split( '/\R/', trim( $output ) ) ?: [];
expect_same( 0, $code, 'List the drop-in files' );
foreach ( [ 'templates/early-cache.php', 'src/YSCacheEarlyRequest.php', 'src/YSCacheEarlyStore.php', 'src/YSCacheEarlyOutput.php', 'src/YSCachePreloadToken.php' ] as $file ) {
    expect_same( true, in_array( $file, $listed, true ), 'Check ' . $file );
}
foreach ( $listed as $file ) {
    expect_same( true, is_file( $root . '/' . $file ), 'A listed file exists: ' . $file );
}
preg_match_all( "~require_once\s+dirname\(\s*__DIR__\s*\)\s*\.\s*'/(src/[A-Za-z0-9_/]+\.php)'~", (string) file_get_contents( $root . '/templates/early-cache.php' ), $required );
expect_same( true, count( $required[1] ) >= 3, 'Find the files the drop-in loads' );
expect_same( [], array_values( array_diff( $required[1], $listed ) ), 'Check every file the drop-in loads' );

// 二、範例檔：每一種 PHP 8.1 以後的語法。
$cases = [
    'clean' => <<<'PHP'
<?php
// PHP 8.0 就能用、看起來像新語法的寫法：一個都不能回報。
namespace Fixture;

use Other\Thing;
use function Other\helper;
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

#[Attr( new Service() )] // expect: new in initializer (PHP 8.1)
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
}

interface Settings {
    const array LIST = []; // expect: typed class constant (PHP 8.3)
}
PHP,
    'octal' => <<<'PHP'
<?php
$mode = 0o755; // expect: explicit octal 0o (PHP 8.1)
$mask = 0O17 | 017; // expect: explicit octal 0o (PHP 8.1)
PHP,
    'dynamic-class-constant' => <<<'PHP'
<?php
$value = Config::{$name}; // expect: dynamic class constant fetch (PHP 8.3)
$other = $class::{'LIMIT'}; // expect: dynamic class constant fetch (PHP 8.3)
$call = Config::{'make'}();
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
    return $count;
}
PHP,
    'new-without-parentheses' => <<<'PHP'
<?php
$name = new Formatter()->format( 'x' ); // expect: new without parentheses (PHP 8.4)
$constant = new Formatter()::DEFAULT; // expect: new without parentheses (PHP 8.4)
$nullsafe = new Formatter( 1 )?->format( 'y' ); // expect: new without parentheses (PHP 8.4)
$wrapped = ( new Formatter() )->format( 'x' );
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
$g = $object->array_find( 1 ) . Other\json_validate( '1' ) . 'array_all()';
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
