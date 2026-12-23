<?php

use App\Enums\TideFixture;
use Laravel\Surveyor\Analyzer\Analyzer;

it('reads value-of and key-of in a docblock', function (string $type, string $expected) {
    if (! enum_exists(TideFixture::class)) {
        require createPhpFixture("namespace App\Enums;\n\nenum TideFixture: string\n{\n    case High = 'high';\n    case Low = 'low';\n}");
        require createPhpFixture("namespace App\Enums;\n\nenum WharfFixture\n{\n    case North;\n}");
    }

    $class = 'ValueOf'.md5($type);
    $path = createPhpFixture(<<<PHP
        namespace App;

        use App\Enums\TideFixture;
        use App\Enums\WharfFixture;

        class {$class}
        {
            /** @param array{answer: {$type}} \$row */
            public function answer(array \$row)
            {
                return \$row;
            }
        }
        PHP);

    require_once $path;

    expect(describeType(app(Analyzer::class)->analyze($path)->result()->getMethod('answer')->returnType()))->toBe("{answer: {$expected}}");
})->with([
    'the values of an enum' => ['value-of<TideFixture>', 'string|string'],
    'the values of an array' => ['value-of<array<string, int>>', 'int'],
    'the keys of an array' => ['key-of<array<string, int>>', 'string'],
    'the keys of a shape' => ['key-of<array{port: int, berth: string}>', 'string|string'],
    'an enum without values' => ['value-of<WharfFixture>', 'mixed'],
    'a generic nobody knows' => ['Mystery<int>', 'mixed'],
]);

it('keeps the values themselves', function () {
    $path = createPhpFixture("namespace App;\n\nclass LiteralValuesFixture\n{\n    /** @param key-of<array{port: int, berth: string}> \$key */\n    public function key(\$key)\n    {\n        return \$key;\n    }\n}");
    require_once $path;

    $type = app(Analyzer::class)->analyze($path)->result()->getMethod('key')->returnType();

    expect(array_map(fn ($member) => $member->value, $type->types))->toBe(['port', 'berth']);
});
