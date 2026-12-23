<?php

use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Types\Entities\InertiaProp;
use Laravel\Surveyor\Types\Entities\JsonResponse;
use Laravel\Surveyor\Types\UnionType;

/**
 * What each JSON response of a method sends.
 */
function jsonSentBy(string $method, string $body): array
{
    $class = 'Answers'.ucfirst($method).uniqid();
    $path = createPhpFixture("namespace App;

use Illuminate\\Http\\JsonResponse;

class {$class}
{
{$body}
}");

    require_once $path;

    $type = app(Analyzer::class)->analyze($path)->result()->getMethod($method)->returnType();
    $types = $type instanceof UnionType ? $type->types : [$type];

    return array_map(fn (JsonResponse $response) => describeType($response->data), array_values($types));
}

it('counts the responses of a method it hands over to', function () {
    expect(jsonSentBy('show', '
    public function show(?string $title): JsonResponse
    {
        if ($title === null) {
            return response()->json(["found" => false]);
        }

        return $this->described($title);
    }

    protected function described(string $title): JsonResponse
    {
        if ($title === "") {
            return response()->json(["title" => null]);
        }

        return response()->json(["title" => $title]);
    }
    '))->toBe(['{found: bool}', '{title: null}', '{title: string}']);
});

it('says when one of the responses can not be read', function () {
    expect(jsonSentBy('show', '
    public function show(?string $title, $library): JsonResponse
    {
        if ($title === null) {
            return response()->json(["found" => false]);
        }

        return $library->respondWith($title);
    }
    '))->toBe(['{found: bool}', 'mixed']);
});

it('tells no data from null data', function () {
    expect(jsonSentBy('nothing', 'public function nothing() { return response()->json(); }'))->toBe(['array']);
    expect(jsonSentBy('null', 'public function null() { return response()->json(null); }'))->toBe(['object']);
    expect(jsonSentBy('made', 'public function made() { return new JsonResponse; }'))->toBe(['object']);
});

it('keeps named keys named when they are spread', function () {
    expect(returnTypesOf('
        /** @return array<string, bool> */
        protected function abilities(): array { return []; }

        /** @return list<int> */
        protected function numbers(): array { return []; }

        public function named() { return [...$this->abilities(), ...$this->abilities()]; }

        public function numbered() { return [...$this->numbers(), 4]; }

        public function both() { return [...$this->abilities(), 4]; }
    '))->toMatchArray([
        'named' => 'array<string, bool>',
        'numbered' => 'array<int, int>',
        'both' => 'array<int|string, bool|int>',
    ]);
});

it('reads props made with the inertia() helper', function () {
    $path = createPhpFixture('namespace App;

class ShelfProps
{
    public function props() { return ["recent" => inertia()->defer(fn () => 5), "always" => inertia()->always(fn () => 5)]; }
}');

    $props = app(Analyzer::class)->analyze($path)->result()->getMethod('props')->returnType()->value;

    expect($props['recent'])->toBeInstanceOf(InertiaProp::class);
    expect($props['recent']->isOptional())->toBeTrue();
    expect(describeType($props['recent']->data))->toBe('int');
    expect($props['always']->isOptional())->toBeFalse();
});

it('follows a collection changed in place', function () {
    expect(returnTypesOf('
        public function transformed()
        {
            $names = collect([1, 2]);
            $names->transform(fn ($number) => "n");

            return $names->all();
        }

        public function paged()
        {
            $users = User::query()->paginate();
            $users->getCollection()->transform(fn (User $user) => ["name" => "n"]);

            return $users->items();
        }

        public function through()
        {
            $users = User::query()->paginate();
            $users->through(fn (User $user) => ["name" => "n"]);

            return $users->items();
        }

        public function mapped()
        {
            $names = collect([1, 2]);
            $names->map(fn ($number) => "n");

            return $names->all();
        }
    ', 'use App\Models\User;'))->toBe([
        'transformed' => 'array<int, string>',
        'paged' => 'array<int, {name: string}>',
        'through' => 'array<int, {name: string}>',
        'mapped' => 'array<int, int>',
    ]);
});

it('does not promise the type of a key only some branches write', function () {
    expect(returnTypesOf('
        public function settings(array $settings, bool $paused)
        {
            if ($paused) {
                $settings["paused"] = true;
            }

            return $settings;
        }

        public function known(bool $paused)
        {
            $settings = ["name" => "a"];

            if ($paused) {
                $settings["paused"] = true;
            }

            return $settings;
        }
    '))->toMatchArray(['known' => '{name: string, paused?: bool}'])
        ->and(returnTypesOf('
        public function settings(array $settings, bool $paused)
        {
            if ($paused) {
                $settings["paused"] = true;
            }

            return $settings;
        }
    ')['settings'])->toContain('mixed');
});

it('keeps the open member of a documented union', function () {
    expect(returnTypesOf('
        public function details($row)
        {
            return [
                /** @var array{code: int}|array<string, mixed>|null */
                "data" => $row->data,
            ];
        }
    ')['details'])->toContain('code: int')->toContain('array<string, mixed>');
});

it('keeps the null that only one branch can give', function () {
    expect(returnTypesOf('
        public function ternary(string $a, ?string $b, bool $c) { return $c ? $a : $b; }
        public function matched(int $a, ?int $b, bool $c) { return match (true) { $c => $a, default => $b }; }
        public function returned(string $a, ?string $b, bool $c)
        {
            if ($c) {
                return $a;
            }

            return $b;
        }
        public function never(string $a, string $b, bool $c) { return $c ? $a : $b; }
        public function declared(string $a): ?string { return $a; }
    '))->toBe([
        'ternary' => '?string',
        'matched' => '?int',
        'returned' => '?string',
        'never' => 'string',
        'declared' => 'string',
    ]);
});

it('tells a callback about every kind of item it may be called with', function () {
    expect(returnTypesOf('
        public function spread(?string $note, string $name)
        {
            return collect(["a" => ["note" => $note], "b" => ["note" => $name]])
                ->map(fn (array $item) => [...$item, "seen" => $note === $name])
                ->all();
        }
    '))->toBe(['spread' => 'array<string, {note: ?string, seen: bool}>']);
});

it('gives what a callback kept in an array returns when value() calls it', function () {
    expect(returnTypesOf('
        public function kept(?string $note, string $name)
        {
            return collect(["a" => ["note" => fn () => $note], "b" => ["note" => fn () => $name]])
                ->map(fn (array $item) => value($item["note"]))
                ->all();
        }
        public function direct(int $size) { return value(fn () => $size); }
        public function plain(int $size) { return value($size); }
    '))->toBe(['kept' => 'array<string, ?string>', 'direct' => 'int', 'plain' => 'int']);
});
