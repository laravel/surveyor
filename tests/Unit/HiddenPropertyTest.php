<?php

use Laravel\Surveyor\Analyzer\Analyzer;

it('reads a property the caller cannot see through __get()', function () {
    $path = createPhpFixture(<<<'PHP'
    namespace App;

    /** @property bool $hidden */
    class LockerFixture
    {
        /** @var list<string> */
        protected $hidden = ['code'];

        public function __get(string $name): mixed
        {
            return $this->$name;
        }

        public function inside()
        {
            return $this->hidden;
        }
    }
    PHP);
    require_once $path;

    $reader = createPhpFixture(<<<'PHP'
    namespace App;

    class LockerReaderFixture
    {
        public function outside(LockerFixture $locker)
        {
            return $locker->hidden;
        }
    }
    PHP);
    require_once $reader;

    expect(describeType(app(Analyzer::class)->analyze($reader)->result()->getMethod('outside')->returnType()))->toBe('bool')
        ->and(describeType(app(Analyzer::class)->analyze($path)->result()->getMethod('inside')->returnType()))->not->toBe('bool');
});
