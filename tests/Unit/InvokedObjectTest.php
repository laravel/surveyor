<?php

use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Types\Entities\InertiaRender;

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

it('still sees the page once it is turned into a response', function () {
    $path = createPhpFixture(<<<'PHP'
    class SentPageProbe
    {
        public function show(\Illuminate\Http\Request $request)
        {
            return \Inertia\Inertia::render('harbours/show', ['name' => 'Quay'])
                ->withViewData(['title' => 'Quay'])
                ->toResponse($request)
                ->setStatusCode(404);
        }
    }
    PHP);

    require $path;

    $result = app(Analyzer::class)->analyze($path)->result();

    $pages = array_filter($result->getMethod('show')->returnType()->types, fn ($type) => $type instanceof InertiaRender);

    expect(array_column($pages, 'view'))->toBe(['harbours/show']);
});
