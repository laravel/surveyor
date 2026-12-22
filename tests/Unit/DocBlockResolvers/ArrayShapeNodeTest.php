<?php

use Laravel\Surveyor\Analysis\Scope;
use Laravel\Surveyor\Parser\DocBlockParser;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\IntType;
use Laravel\Surveyor\Types\StringType;

beforeEach(function () {
    $this->parser = app(DocBlockParser::class);
    $this->parser->setScope(new Scope);
});

it('keeps unquoted array shape keys named like pseudo-types', function (string $key) {
    [$type] = $this->parser->parseReturn("/** @return array{id: int, {$key}: string} */");

    expect($type)->toEqual(new ArrayType([
        'id' => new IntType,
        $key => new StringType,
    ]));
})->with(['number', 'list', 'scalar', 'numeric', 'boolean', 'never', 'array-key', 'non-empty-string']);

it('keeps quoted and integer array shape keys', function () {
    [$type] = $this->parser->parseReturn("/** @return array{'number': string, 0: int} */");

    expect($type)->toEqual(new ArrayType([
        'number' => new StringType,
        0 => new IntType,
    ]));
});
