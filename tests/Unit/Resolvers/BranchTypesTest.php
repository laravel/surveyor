<?php

use App\Http\Resources\WrappedPostResource;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Laravel\Surveyor\Analyzer\AnalyzedCache;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\IntType;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;

uses()->group('integration');

beforeEach(fn () => AnalyzedCache::clear());
afterEach(fn () => AnalyzedCache::clear());

function branchReturnType(string $body, string $signature = 'string $input, ?string $maybe'): TypeContract
{
    $fixture = createPhpFixture("
namespace App\\Test;

class BranchSubject
{
    public function target({$signature})
    {
        {$body}
    }

    protected function helper(): array
    {
        return ['id' => 1];
    }
}");

    $result = app(Analyzer::class)->analyze($fixture)->result();

    unlink($fixture);

    return $result->getMethod('target')->returnType();
}

/** @return list<class-string> */
function memberClasses(TypeContract $type): array
{
    return collect($type instanceof UnionType ? $type->types : [$type])->map(fn ($member) => $member::class)->sort()->values()->all();
}

it('stays open when one branch is unknown', function (string $body) {
    expect(memberClasses(branchReturnType($body)))->toBe([MixedType::class, StringType::class]);
})->with([
    'ternary' => "return \$input === 'a' ? 'known' : unknown_function();",
    'match' => "return match (\$input) { 'a' => 'known', default => unknown_function() };",
    'coalesce' => "return unknown_function() ?? 'known';",
    'separate returns' => "if (\$input === 'a') { return 'known'; } return unknown_function();",
]);

it('leaves out a branch that throws', function () {
    $type = branchReturnType("return match (\$input) { 'a' => 1, default => throw new \\Exception };");

    expect($type)->toBeInstanceOf(IntType::class);
});

it('takes null from the right of a coalesce, never the left', function () {
    expect(branchReturnType("return \$maybe ?? 'known';")->isNullable())->toBeFalse();
    expect(branchReturnType('return $maybe ?? null;')->isNullable())->toBeTrue();
});

it('keeps the left of a short ternary', function () {
    $type = branchReturnType('return $input ?: null;');

    expect($type)->toBeInstanceOf(StringType::class);
    expect($type->isNullable())->toBeTrue();
});

it('describes an array by its values when a key is computed', function () {
    $type = branchReturnType("return ['known' => 1, \$input => 2];");

    expect($type)->toBeInstanceOf(ArrayShapeType::class);
    expect($type->keyType)->toBeInstanceOf(StringType::class);
    expect(memberClasses($type->valueType))->each->toBe(IntType::class);
});

it('numbers an unkeyed item in a keyed array', function () {
    expect(branchReturnType("return ['known' => 1, 'loose'];")->keys())->toBe(['known', 0]);
});

it('keeps null when a nullable union joins another', function () {
    $nullable = Type::union(Type::arrayShape(Type::int(), Type::mixed()), Type::arrayShape(Type::string(), Type::mixed()))->nullable();

    expect(collect(Type::either($nullable, Type::int())->types)->every(fn ($type) => $type->isNullable()))->toBeTrue();
});

describe('a resource around a model', function () {
    beforeEach(function () {
        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('title');
            $table->text('body')->nullable();
        });

        $this->shape = app(Analyzer::class)->analyzeClass(WrappedPostResource::class)->result()->getMethod('toArray')->returnType();
    });

    afterEach(fn () => Schema::drop('posts'));

    it('reads $this->resource as the model it wraps', function () {
        expect($this->shape)->toBeInstanceOf(ArrayType::class);
        expect($this->shape->value['heading'])->toBeInstanceOf(StringType::class);
    });

    it('is null around a relation that loads as null', function () {
        foreach (['author', 'user'] as $key) {
            expect($this->shape->value[$key]->isNullable())->toBeTrue();
            expect($this->shape->value[$key]->isOptional())->toBeTrue();
        }
    });

    it('picks the attributes only() names', function () {
        expect($this->shape->value['picked']->keys())->toBe(['id', 'title']);
        expect($this->shape->value['picked']->value['title'])->toBeInstanceOf(StringType::class);
    });

    it('lifts merged keys into the array around them', function () {
        expect($this->shape->keys())->toBe(['heading', 'author', 'user', 'picked', 'id', 'body', 'extra']);
        expect($this->shape->value['id'])->toBeInstanceOf(IntType::class);
        expect($this->shape->value['body']->isOptional())->toBeFalse();
        expect($this->shape->value['extra']->isOptional())->toBeTrue();
    });
});

it('keeps the generics a body gives a type its declaration only names', function () {
    $named = new ClassType(Collection::class);
    $generic = (new ClassType(Collection::class))->setGenericTypes([Type::int(), Type::string()]);

    $type = Type::returned([['type' => $named, 'declared' => true], ['type' => $generic]]);

    expect($type)->toBe($generic);
});
