<?php

use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Types\Entities\InertiaRender;
use Laravel\Surveyor\Types\Entities\JsonResponse;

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

it('reads the body of a helper that only says it returns a response', function () {
    $path = createPhpFixture(<<<'PHP'
    class HelperPageProbe
    {
        public function symfony()
        {
            return $this->page(full: true);
        }

        public function inertia()
        {
            return $this->plain();
        }

        public function json()
        {
            return $this->berths();
        }

        public function other()
        {
            return $this->redirect();
        }

        protected function page(bool $full = false): \Symfony\Component\HttpFoundation\Response
        {
            return \Inertia\Inertia::render('harbours/full', ['full' => $full])->toResponse(request());
        }

        protected function plain(): \Inertia\Response
        {
            return \Inertia\Inertia::render('harbours/plain');
        }

        protected function berths(): \Symfony\Component\HttpFoundation\Response
        {
            return response()->json(['berths' => 2]);
        }

        protected function redirect(): \Symfony\Component\HttpFoundation\Response
        {
            return redirect('/');
        }
    }
    PHP);

    require $path;

    $result = app(Analyzer::class)->analyze($path)->result();
    $sent = function (string $method) use ($result) {
        $type = $result->getMethod($method)->returnType();

        return array_values(array_filter($type->types ?? [$type], fn ($member) => $member instanceof InertiaRender || $member instanceof JsonResponse));
    };

    expect($sent('symfony')[0]->view)->toBe('harbours/full')
        ->and(describeType($sent('symfony')[0]->data))->toBe('{full: bool}')
        ->and($sent('inertia')[0]->view)->toBe('harbours/plain')
        ->and(describeType($sent('json')[0]->data))->toBe('{berths: int}')
        ->and($sent('other'))->toBe([]);
});
