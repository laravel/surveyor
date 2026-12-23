<?php

use App\Models\User;
use Laravel\Surveyor\Analyzer\AnalyzedCache;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;

uses()->group('integration');

beforeEach(function () {
    AnalyzedCache::clear();
});

afterEach(function () {
    AnalyzedCache::clear();
});

function classConstReturnType(string $body)
{
    $fixture = createPhpFixture('
namespace App;

use App\Models\User;

class ClassConstTest
{
    public function test()
    {
        '.$body.'
    }
}
');

    return app(Analyzer::class)->analyze($fixture)->result()->getMethod('test')->returnType();
}

it('resolves Foo::class to a class-string of Foo', function () {
    $type = classConstReturnType('return User::class;');

    expect($type)->toBeInstanceOf(ClassType::class);
    expect($type->resolved())->toBe(User::class);
    expect($type->isClassString())->toBeTrue();
    expect($type->id())->toBe('class-string<'.User::class.'>');
});

it('still resolves the instance a container call makes from Foo::class', function () {
    $type = classConstReturnType('return app(User::class);');

    expect($type)->toBeInstanceOf(ClassType::class);
    expect($type->resolved())->toBe(User::class);
    expect($type->isClassString())->toBeFalse();
});

it('keeps the declared type of a method that returns another class\'s array constant', function () {
    require_once createPhpFixture('namespace App\Constants;

class ShopFixture
{
    public const TAGS = ["new"];
}');

    require_once createPhpFixture('namespace App\Constants;

class CatalogFixture
{
    /** @return array{tags: array<int, string>} */
    public static function other(): array { return ["tags" => ShopFixture::TAGS]; }
}');

    expect(returnTypesOf('public function tags() { return CatalogFixture::other(); }', 'use App\Constants\CatalogFixture;'))
        ->toBe(['tags' => '{tags: array<int, string>}']);
});

it('reads the value of a constant as data, even when it spells a type or a class', function () {
    require_once createPhpFixture('namespace App\Constants;

interface KindsFixture { public const DEFAULT_KIND = "bool"; }

enum KindFixture: string { case Number = "int"; }

class FieldFixture implements KindsFixture
{
    public const KIND = "int";
    public const KINDS = ["int", "array"];
    public const OWNERS = ["user" => \App\Models\User::class];
    public static $fallback = "string";
}');

    $types = returnTypesOf('public function test()
    {
        return [
            "kind" => FieldFixture::KIND,
            "inherited" => FieldFixture::DEFAULT_KIND,
            "kinds" => FieldFixture::KINDS,
            "owners" => FieldFixture::OWNERS,
            "fallback" => FieldFixture::$fallback,
            "case" => KindFixture::Number->value,
        ];
    }', 'use App\Constants\FieldFixture; use App\Constants\KindFixture;');

    expect($types['test'])->toBe('{kind: string, inherited: string, kinds: {0: string, 1: string}, owners: {user: User}, fallback: string, case: string}')
        ->and(Type::ofValue(['user' => User::class])->value['user']->isClassString())->toBeTrue();
});

it('reads a constant that names a class PHP cannot load as a string', function () {
    $loader = fn (string $class) => $class === 'App\Constants\Unloadable' ? throw new Error('missing parent') : null;
    spl_autoload_register($loader);

    try {
        expect(Type::ofValue('App\Constants\Unloadable'))->toBeInstanceOf(StringType::class);
    } finally {
        spl_autoload_unregister($loader);
    }
});
