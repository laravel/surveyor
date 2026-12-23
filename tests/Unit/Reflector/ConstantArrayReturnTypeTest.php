<?php

use App\Support\ConstantArrayCatalog;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Types\Type;

beforeEach(fn () => forgetAnalysis());
afterEach(fn () => forgetAnalysis());

it('keeps the declared return type of a method returning a class constant array', function (string $method) {
    $type = app(Analyzer::class)->analyzeClass(ConstantArrayCatalog::class)->result()->getMethod($method)->returnType();

    expect($type)->toEqual(Type::array(['tags' => Type::arrayShape(Type::int(), Type::string())]));
})->with(['callsOther', 'callsOwn']);
