<?php

use Laravel\Surveyor\Analyzer\Analyzer;

function branchedWrites(string $name, string $write, int $branches): string
{
    $body = implode("\n", array_map(fn ($i) => "        if (rand(0, 1)) {\n            ".str_replace('N', (string) $i, $write)."\n        }", range(1, $branches)));
    $path = createPhpFixture("namespace App;\n\nclass {$name}\n{\n    public function build()\n    {\n        \$items = [];\n{$body}\n\n        return \$items;\n    }\n}");

    require_once $path;

    $start = hrtime(true);
    $type = describeType(app(Analyzer::class)->analyze($path)->result()->getMethod('build')->returnType());

    expect((hrtime(true) - $start) / 1e9)->toBeLessThan(5);

    return $type;
}

it('joins the lists a run of branches can build', function () {
    expect(branchedWrites('BranchedListFixture', "\$items[] = ['kN' => N];", 14))->toContain('k1: int')->toContain('k14: int');
});

it('keeps up with a run of optional keys', function () {
    expect(branchedWrites('BranchedKeysFixture', "\$items['kN'] = N;", 14))->toContain('k1?: int')->toContain('k14?: int');
});

it('keeps up with a loop that adds one of many things to a property', function () {
    $branches = implode("\n", array_map(fn ($i) => "            if (\$letter === '{$i}') {\n                \$this->found[] = ['k{$i}' => {$i}];\n\n                continue;\n            }", range(1, 30)));
    $path = createPhpFixture("namespace App;\n\nclass BranchedLoopFixture\n{\n    protected \$found = [];\n\n    public function build(array \$letters)\n    {\n        foreach (\$letters as \$letter) {\n{$branches}\n        }\n\n        return \$this->found;\n    }\n}");
    require_once $path;

    $start = hrtime(true);
    $type = describeType(app(Analyzer::class)->analyze($path)->result()->getMethod('build')->returnType());

    expect($type)->toContain('k1: int')->toContain('k30: int')
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(5);
});

it('joins the shapes of an array that is built in too many ways', function () {
    $branches = implode("\n", array_map(fn ($i) => "            case {$i}:\n                \$this->found['kind']['k{$i}'] = {$i};\n                if (rand(0, 1)) {\n                    \$this->found['kind']['also{$i}'] = 'yes';\n                }\n                break;", range(1, 40)));
    $path = createPhpFixture("namespace App;\n\nclass BranchedShapesFixture\n{\n    protected \$found = [];\n\n    public function build(array \$codes)\n    {\n        foreach (\$codes as \$code) {\n            switch (\$code) {\n{$branches}\n            }\n        }\n\n        \$this->found['done'] = true;\n\n        return \$this->found;\n    }\n}");
    require_once $path;

    $start = hrtime(true);
    $type = describeType(app(Analyzer::class)->analyze($path)->result()->getMethod('build')->returnType());

    expect($type)->toContain('done: bool')->toContain('k1?: int')->toContain('also40?: string')
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(5);
});

it('keeps up with items that are filled in over many steps', function () {
    $steps = implode("\n", array_map(fn ($i) => "            \$found[\$letter][\$place]['k{$i}'] = \$place;", range(1, 40)));
    $path = createPhpFixture("namespace App;\n\nclass FilledItemsFixture\n{\n    public function build(array \$letters, int \$place)\n    {\n        \$found = [];\n\n        foreach (\$letters as \$letter) {\n{$steps}\n        }\n\n        return \$found;\n    }\n}");
    require_once $path;

    $start = hrtime(true);
    $type = describeType(app(Analyzer::class)->analyze($path)->result()->getMethod('build')->returnType());

    expect($type)->toContain('k1')->toContain('k40')
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(5);
});
