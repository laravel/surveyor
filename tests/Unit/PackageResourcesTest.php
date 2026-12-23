<?php

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Analyzer\ResourceAnalyzer;
use Laravel\Surveyor\Types\Entities\JsonApiResourceResponse;

beforeEach(function () {
    forgetAnalysis();

    Schema::create('kites', function (Blueprint $table) {
        $table->id();
        $table->string('maker');
        $table->boolean('flown');
        $table->boolean('mended');
        $table->unsignedTinyInteger('lines');
    });

    if (class_exists('App\Models\KiteFixture')) {
        return;
    }

    $files = [
        // Stands in for timacdonald/json-api, which Surveyor knows by this name.
        'namespace TiMacDonald\JsonApi;
        abstract class JsonApiResource extends \Illuminate\Http\Resources\Json\JsonResource
        {
            public function toAttributes($request) { return []; }
            public function toRelationships($request) { return []; }
            public function toLinks($request) { return []; }
            public function toArray($request) { return (array) new \stdClass; }
            public function with($request) { return ["jsonapi" => new \stdClass]; }
        }',
        'namespace App\Models;
        class KiteFixture extends \Illuminate\Database\Eloquent\Model
        {
            protected $table = "kites";
            protected function casts(): array { return ["mended" => "bool"]; }
            public function maker(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(User::class); }
        }',
        'namespace App\Http\Resources;
        /** @mixin \App\Models\KiteFixture */
        class PlainKiteFixtureResource extends \TiMacDonald\JsonApi\JsonApiResource
        {
            public function toAttributes($request): array { return ["lines" => $this->lines]; }
        }',
        'namespace App\Http\Resources;
        /** @mixin \App\Models\KiteFixture */
        class KiteFixtureResource extends \TiMacDonald\JsonApi\JsonApiResource
        {
            public function toAttributes($request): array { return ["maker" => $this->maker, "lines" => $this->lines]; }
            public function toRelationships($request): array
            {
                if (rand(0, 1)) {
                    return [];
                }

                return [
                    "spare" => fn () => PlainKiteFixtureResource::make($this->resource),
                    "others" => fn () => PlainKiteFixtureResource::collection([]),
                ];
            }
            public function toLinks($request): array { return [new \stdClass]; }
        }',
    ];

    foreach ($files as $file) {
        require_once createPhpFixture($file);
    }
});

it('reads a timacdonald/json-api resource from the methods an app writes', function () {
    app(Analyzer::class)->analyzeClass('App\Http\Resources\KiteFixtureResource');

    $response = app(ResourceAnalyzer::class)->buildResourceResponse('App\Http\Resources\KiteFixtureResource');

    expect($response)->toBeInstanceOf(JsonApiResourceResponse::class)
        ->and(describeType($response->attributes))->toBe('{maker: string, lines: int}')
        ->and(describeType($response->relationships->value['spare']))->toContain('?{id: string, type: string}')
        ->and(describeType($response->relationships->value['others']))->toContain('array<int, {id: string, type: string}>')
        ->and($response->relationships->value['spare']->isOptional())->toBeTrue()
        ->and(describeType($response->links))->toContain('href: string')
        ->and($response->additional)->toBeNull();
});

it('leaves out links that a timacdonald/json-api resource does not add', function () {
    app(Analyzer::class)->analyzeClass('App\Http\Resources\PlainKiteFixtureResource');

    expect(app(ResourceAnalyzer::class)->buildResourceResponse('App\Http\Resources\PlainKiteFixtureResource')->links)->toBeNull();
});

it('gives jsonPaginate the paginator its config names', function (array $config, string $paginator) {
    config(['json-api-paginate' => ['method_name' => 'jsonPaginate', ...$config]]);
    Builder::macro('jsonPaginate', fn () => null);

    expect(returnTypesOf('
        public function page() { return KiteFixture::query()->jsonPaginate(); }
    ', 'use App\Models\KiteFixture;')['page'])->toContain($paginator);
})->with([
    [[], 'LengthAwarePaginator'],
    [['use_simple_pagination' => true], 'Paginator'],
    [['use_cursor_pagination' => true], 'CursorPaginator'],
]);

it('types a boolean column without a cast as the number the database sends', function () {
    expect(returnTypesOf('
        public function flown(KiteFixture $kite) { return $kite->flown; }
        public function mended(KiteFixture $kite) { return $kite->mended; }
    ', 'use App\Models\KiteFixture;'))->toBe(['flown' => 'int', 'mended' => 'bool']);
});

it('reads the column when a relation shares its name', function () {
    expect(returnTypesOf('
        public function maker(KiteFixture $kite) { return $kite->maker; }
    ', 'use App\Models\KiteFixture;'))->toBe(['maker' => 'string']);
});

it('keeps what a class is generic over when a method returns static', function () {
    require_once createPhpFixture('namespace App;
/** @template TItem */
class CrateFixture
{
    public function sorted(): static { return $this; }
    public function maybe(): ?static { return null; }
    /** @return TItem */
    public function first() { return null; }
}');

    expect(returnTypesOf('
        /** @param CrateFixture<int> $crate */
        public function first($crate) { return $crate->sorted()->first(); }
        /** @param CrateFixture<int> $crate */
        public function maybe($crate) { return $crate->maybe()?->first(); }
    ', 'use App\CrateFixture;'))->toBe(['first' => 'int', 'maybe' => '?int']);
});

it('stays in the chain when a class hands itself back for the calls it passes on', function () {
    $path = createPhpFixture('namespace App;

/** @template TItem */
class ReelFixture
{
    /** @return $this */
    public function wind() { return $this; }
    public function length(): int { return 1; }
}

/** @mixin ReelFixture<int> */
class WinchFixture
{
    public function __call($name, $arguments)
    {
        $result = (new ReelFixture)->{$name}(...$arguments);

        if ($result instanceof ReelFixture) {
            return $this;
        }

        return $result;
    }
    public function lock(): string { return ""; }
}

/** @mixin ReelFixture<int> */
class ProxyFixture
{
    public function __call($name, $arguments) { return (new ReelFixture)->{$name}(...$arguments); }
}');
    require_once $path;

    expect(returnTypesOf('
        public function chained(WinchFixture $winch) { return $winch->wind()->lock(); }
        public function answer(WinchFixture $winch) { return $winch->wind()->length(); }
        public function passed(ProxyFixture $proxy) { return $proxy->wind(); }
    ', 'use App\\{ProxyFixture, WinchFixture};'))->toBe([
        'chained' => 'string',
        'answer' => 'int',
        'passed' => 'ReelFixture<int>',
    ]);
});
