<?php

class InvokedBerthPlan
{
    /** @return array{berths: int} */
    public function __invoke(): array
    {
        return ['berths' => 2];
    }
}

it('calls __invoke() on an object used as a function', function () {
    $types = returnTypesOf(<<<'PHP'
        public function given(\InvokedBerthPlan $plan)
        {
            return $plan();
        }

        public function made()
        {
            return (new \InvokedBerthPlan)();
        }

        public function spread(\InvokedBerthPlan $plan)
        {
            return ['name' => 'Harbour', ...$plan()];
        }

        public function closure(\Closure $plan)
        {
            return $plan();
        }
    PHP);

    expect($types['given'])->toBe('{berths: int}')
        ->and($types['made'])->toBe('{berths: int}')
        ->and($types['spread'])->toBe('{name: string, berths: int}')
        ->and($types['closure'])->toBe('mixed');
});
