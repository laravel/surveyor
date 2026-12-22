<?php

use Illuminate\Support\Collection;
use Laravel\Surveyor\Analyzer\AnalyzedCache;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Support\Iterables;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\IntType;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\UnionType;

uses()->group('integration');

beforeEach(fn () => AnalyzedCache::clear());
afterEach(fn () => AnalyzedCache::clear());

function collectionCallType(string $expression): TypeContract
{
    $fixture = createPhpFixture("
namespace App\\Test;

class CollectionSubject
{
    public function target()
    {
        return {$expression};
    }

    public static function describe(int \$id): array
    {
        return ['id' => \$id];
    }
}");

    $result = app(Analyzer::class)->analyze($fixture)->result();

    unlink($fixture);

    return $result->getMethod('target')->returnType();
}

it('types what a callback returns', function (string $callback) {
    $type = collectionCallType("collect([1, 2])->map({$callback})->all()");

    expect($type)->toBeInstanceOf(ArrayShapeType::class);
    expect($type->keyType)->toBeInstanceOf(IntType::class);
    expect($type->valueType)->toBeInstanceOf(ArrayType::class);
    expect($type->valueType->value['id'])->toBeInstanceOf(IntType::class);
})->with([
    'arrow function' => "fn (\$id) => ['id' => \$id]",
    'closure' => "function (\$id) { \$row = ['id' => \$id]; return \$row; }",
    'closure declared as array' => "function (\$id): array { return ['id' => \$id]; }",
]);

it('reads every return of a closure', function () {
    [, $value] = Iterables::parts(collectionCallType('collect([1, 2])->map(function ($id) { if ($id > 1) { return "big"; } return $id; })'));

    expect($value)->toBeInstanceOf(UnionType::class);
    expect(collect($value->types)->map(fn ($type) => $type::class)->sort()->values()->all())->toBe([IntType::class, StringType::class]);
});

it('knows which calls keep a list and which leave gaps', function (string $chain, bool $list) {
    // What PHP does with the same call is the answer to check against.
    $actual = eval("return collect([3, 1, 2, 1]){$chain};");
    $actual = $actual instanceof Collection ? $actual->all() : $actual;

    expect(array_is_list($actual))->toBe($list);

    [$key] = Iterables::parts(collectionCallType("collect([3, 1, 2, 1]){$chain}"));

    expect($key instanceof IntType)->toBe($list);
})->with([
    ['->filter(fn ($n) => $n < 3)', false],
    ['->filter(fn ($n) => $n < 3)->values()', true],
    ['->unique()->values()->all()', true],
    ['->reject(fn ($n) => $n === 3)', false],
    ['->sort()', false],
    ['->sortBy(fn ($n) => $n)->values()', true],
    ['->reverse()', false],
    ['->take(2)', true],
    ['->take(-2)', false],
    ['->map(fn ($n) => $n * 2)', true],
    ['->mapWithKeys(fn ($n) => ["k".$n => $n])', false],
    ['->keyBy(fn ($n) => "k".$n)', false],
    ['->push(4)', true],
    ['->concat([5, 6])', true],
    ['->concat(["a" => 5])', true],
    ['->merge(["a" => 5])', false],
    ['->merge([5, 6])', true],
    ['->flatMap(fn ($n) => [$n, $n])', true],
    ['->chunk(2)', true],
]);

it('forgets the single values a list was written with', function () {
    [, $value] = Iterables::parts(collectionCallType("collect(['a', 'b'])"));

    expect($value)->toBeInstanceOf(StringType::class);
    expect($value->value)->toBeNull();
});

it('may find nothing', function (string $chain, bool $nullable) {
    expect(collectionCallType("collect([1, 2]){$chain}")->isNullable())->toBe($nullable);
})->with([
    ['->first()', true],
    ['->first(fn ($n) => $n > 1)', true],
    ['->firstOrFail()', false],
    ['->first(null, 5)', false],
]);

it('keeps known keys through a collection', function () {
    $picked = collectionCallType("collect(['id' => 1, 'name' => 'a', 'secret' => 'b'])->only(['id', 'name'])->all()");
    $dropped = collectionCallType("collect(['id' => 1, 'secret' => 'b'])->except('secret')->all()");

    expect($picked->keys())->toBe(['id', 'name']);
    expect($picked->value['id'])->toBeInstanceOf(IntType::class);
    expect($dropped->keys())->toBe(['id']);
});

it('remembers that a spread nobody could read may add keys', function () {
    $type = collectionCallType("['id' => 1, ...unknown_function()]");

    expect($type->keys())->toBe(['id']);
    expect($type->hasUnknownKeys())->toBeTrue();

    [, $value] = Iterables::parts($type);

    expect($value)->toBeInstanceOf(MixedType::class);
});

it('does not take an empty spread for unknown keys', function () {
    expect(collectionCallType("['id' => 1, ...[]]")->hasUnknownKeys())->toBeFalse();
});
