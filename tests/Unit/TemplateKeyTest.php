<?php

use Laravel\Surveyor\Analyzer\Analyzer;

it('names an object key after the template it stands for', function () {
    $path = createPhpFixture(<<<'PHP'
    namespace App;

    /**
     * @template TItem
     * @template TKey of string = 'extra'
     */
    class CrateFixture
    {
        /** @return object{TKey: int, name: TItem} */
        public function open()
        {
            return $this->contents;
        }
    }
    PHP);
    require_once $path;

    $reader = createPhpFixture(<<<'PHP'
    namespace App;

    class CrateReaderFixture
    {
        /** @param CrateFixture<bool> $crate */
        public function plain($crate)
        {
            return $crate->open();
        }

        /** @param CrateFixture<bool, 'label'> $crate */
        public function named($crate)
        {
            return $crate->open();
        }
    }
    PHP);
    require_once $reader;

    $result = app(Analyzer::class)->analyze($reader)->result();

    expect(describeType($result->getMethod('plain')->returnType()))->toBe('{extra: int, name: bool}')
        ->and(describeType($result->getMethod('named')->returnType()))->toBe('{label: int, name: bool}');
});
