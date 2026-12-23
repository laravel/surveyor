<?php

use Laravel\Surveyor\Analyzer\Analyzer;

it('reads the properties of another class with the names that class imports', function () {
    $lock = createPhpFixture(<<<'PHP'
        namespace Harbour\Parts;

        enum LockState: string { case Open = 'open'; case Shut = 'shut'; }
        PHP);
    $berth = createPhpFixture(<<<'PHP'
        namespace Harbour\Models;

        use Carbon\CarbonImmutable;
        use Harbour\Parts\LockState;

        /**
         * @property LockState $lock
         * @property CarbonImmutable|null $booked_at
         */
        class ImportingBerth extends \Illuminate\Database\Eloquent\Model
        {
            /** @var LockState */
            public $spare;
        }
        PHP);
    $reader = createPhpFixture(<<<'PHP'
        namespace Harbour\Http;

        class BerthReader
        {
            public function lock(\Harbour\Models\ImportingBerth $berth)
            {
                return $berth->lock;
            }

            public function value(\Harbour\Models\ImportingBerth $berth)
            {
                return $berth->lock->value;
            }

            public function booked(\Harbour\Models\ImportingBerth $berth)
            {
                return $berth->booked_at;
            }

            public function spare(\Harbour\Models\ImportingBerth $berth)
            {
                return $berth->spare;
            }
        }
        PHP);

    array_map(fn ($file) => require_once $file, [$lock, $berth, $reader]);

    $result = app(Analyzer::class)->analyze($reader)->result();
    $type = fn (string $method) => $result->getMethod($method)->returnType();

    expect($type('lock')->value)->toBe('Harbour\Parts\LockState')
        ->and(describeType($type('value')))->toBe('string')
        ->and($type('booked')->value)->toBe('Carbon\CarbonImmutable')
        ->and($type('booked')->isNullable())->toBeTrue()
        ->and($type('spare')->value)->toBe('Harbour\Parts\LockState');
});
