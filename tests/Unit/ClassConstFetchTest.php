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
