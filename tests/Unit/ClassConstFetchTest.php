<?php

use App\Models\User;
use Laravel\Surveyor\Analyzer\AnalyzedCache;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Types\ClassType;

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
