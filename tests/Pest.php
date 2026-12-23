<?php

declare(strict_types=1);

use Laravel\Surveyor\Analyzer\AnalyzedCache;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Parser\Parser;
use Laravel\Surveyor\SurveyorServiceProvider;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type;
use Laravel\Surveyor\Types\UnionType;
use Orchestra\Testbench\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "uses()" function to bind a different classes or traits.
|
*/

uses(TestCase::class)
    ->beforeEach(function () {
        $this->app->register(SurveyorServiceProvider::class);
    })
    ->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the amount of code duplication.
|
*/

/**
 * Forget what earlier tests analyzed, except the files in vendor/: they are the
 * same for every test and slow to read again. SURVEYOR_COLD_TESTS=1 forgets
 * those too, which shows results that only hold on a warm cache.
 */
function forgetAnalysis(): void
{
    if (getenv('SURVEYOR_COLD_TESTS')) {
        AnalyzedCache::clear();

        return;
    }

    (function () {
        $vendor = dirname(__DIR__).'/vendor/';
        $kept = array_map(
            fn (array $entries) => array_filter($entries, fn ($path) => str_starts_with((string) $path, $vendor), ARRAY_FILTER_USE_KEY),
            ['cached' => static::$cached, 'fileTimes' => static::$fileTimes, 'dependencies' => static::$dependencies],
        );

        static::clear();

        foreach ($kept as $property => $entries) {
            static::$$property = $entries;
        }
    })->bindTo(null, AnalyzedCache::class)();
}

function analyzeFile(string $path)
{
    return app(Analyzer::class)->analyze(
        dirname(__DIR__, 1).'/workbench/'.$path,
    );
}

/**
 * Create a simple PHP file fixture for testing
 */
function createPhpFixture(string $content): string
{
    $tempFile = tempnam(sys_get_temp_dir(), 'test_fixture_');
    file_put_contents($tempFile, "<?php\n\n".$content);

    return $tempFile;
}

/**
 * Create a test class fixture
 */
function createTestClassFixture(string $className, string $content = ''): string
{
    return createPhpFixture("
class {$className}
{
    {$content}
}");
}

/**
 * Get the parser instance for testing
 */
function getParser(): Parser
{
    return app(Parser::class);
}

/**
 * Parse PHP code and return the Scope results
 */
function parseCode(string $code, string $path = '/tmp/test.php'): array
{
    $parser = getParser();

    return $parser->parse("<?php\n\n".$code, $path);
}

/**
 * The type each method of a made-up class returns, written out short:
 * `?` before a type means nullable, `?` after a key means optional, and
 * `...` that there may be more keys.
 *
 * @return array<string, string>
 */
function returnTypesOf(string $methods, string $imports = ''): array
{
    $name = 'Fixture'.bin2hex(random_bytes(6));
    $path = createPhpFixture("namespace App;\n\n{$imports}\n\nclass {$name}\n{\n{$methods}\n}\n");

    require $path;

    $result = app(Analyzer::class)->analyze($path)->result();

    return array_map(fn ($method) => describeType($method->returnType()), $result->publicMethods());
}

function describeType(?Type $type): string
{
    $described = match (true) {
        $type instanceof UnionType => collect($type->types)->map(fn ($member) => describeType($member))->sort()->implode('|'),
        $type instanceof ArrayShapeType => 'array<'.describeType($type->keyType).', '.describeType($type->valueType).'>',
        $type instanceof ArrayType => describeArray($type),
        $type instanceof ClassType => class_basename($type->value).($type->genericTypes() === [] ? '' : '<'.implode(', ', array_map(describeType(...), array_values($type->genericTypes()))).'>'),
        $type === null => 'nothing',
        default => strtolower(str_replace('Type', '', class_basename($type))),
    };

    return ($type?->isNullable() && ! in_array($described, ['null', 'mixed'], true) ? '?' : '').$described;
}

function describeArray(ArrayType $type): string
{
    if ($type->value === [] && ! $type->hasUnknownKeys()) {
        return $type->isKnownEmpty() ? '[]' : 'array';
    }

    $items = [];

    foreach ($type->value as $key => $value) {
        $items[] = $key.($value->isOptional() ? '?' : '').': '.describeType($value);
    }

    return '{'.implode(', ', $type->hasUnknownKeys() ? [...$items, '...'] : $items).'}'.($type->mayBeEmpty() ? ' or []' : '');
}
