<?php

use Laravel\Surveyor\Analysis\Condition;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node\Expr\Variable;

it('preserves a non-union type when removing a different type', function () {
    $originalType = Type::string();

    $condition = Condition::from(new Variable('value'), $originalType)
        ->removeType(Type::int());

    expect($condition->type)->toBe($originalType);
});

it('removes nullability from a nullable non-union type when removing null', function () {
    $nullable = Type::string()->nullable();

    $condition = Condition::from(new Variable('value'), $nullable)
        ->removeType(Type::null());

    expect($condition->type->isNullable())->toBeFalse()
        ->and($nullable->isNullable())->toBeTrue();
});
