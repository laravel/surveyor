<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Types\Type;

beforeEach(function () {
    Schema::create('boats', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('code');
        $table->decimal('length', 5, 2);
        $table->integer('berths')->nullable();
        $table->nullableMorphs('owner');
    });

    if (! class_exists('App\Models\BoatFixture')) {
        require_once createPhpFixture('namespace App\Models;

class BoatFixture extends \Illuminate\Database\Eloquent\Model
{
    protected $table = "boats";

    protected $casts = ["length" => "decimal:2"];

    protected $withCount = ["crewMembers", "crewMembers as hands"];

    public function crewMembers(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(User::class); }

    public function tenders(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(BoatFixture::class); }

    /** @return \Illuminate\Database\Eloquent\Relations\MorphTo<User, $this> */
    public function owner(): \Illuminate\Database\Eloquent\Relations\MorphTo { return $this->morphTo(); }

    public function anything(): \Illuminate\Database\Eloquent\Relations\MorphTo { return $this->morphTo("owner"); }

    public function label(): string { return $this->name; }
}');

        require_once createPhpFixture('namespace App\Models;

/** @mixin BoatFixture */
class BoatFixtureResource extends \Illuminate\Http\Resources\Json\JsonResource
{
    public function crew() { return $this->tenders->map(fn ($boat) => $boat->name); }
}');
    }
});

it('reads plucked values and keys from the columns', function () {
    expect(returnTypesOf('
        public function names() { return BoatFixture::pluck("name")->all(); }

        public function byCode() { return BoatFixture::query()->where("berths", 2)->pluck("length", "code")->all(); }

        public function byId() { return BoatFixture::pluck("name", "id")->all(); }

        public function joined() { return BoatFixture::pluck("owners.name")->all(); }
    ', 'use App\Models\BoatFixture;'))->toBe([
        'names' => 'array<int, string>',
        'byCode' => 'array<string, string>',
        'byId' => 'array<int|string, string>',
        'joined' => 'array<int, mixed>',
    ]);
});

it('reads the largest, smallest and total of a collection', function () {
    expect(returnTypesOf('
        public function most(BoatFixture $boat) { return BoatFixture::get()->max("berths"); }

        public function longest() { return collect([3, 5])->max(); }

        public function berths() { return collect([3, 5])->sum(); }

        public function mean() { return collect([3, 5])->avg(); }
    ', 'use App\Models\BoatFixture;'))->toBe([
        'most' => '?int',
        'longest' => '?int',
        'berths' => 'int',
        'mean' => '?float|?int',
    ]);
});

it('runs a collection method through each item', function () {
    expect(returnTypesOf('
        public function labels() { return BoatFixture::get()->map->label()->all(); }

        public function names() { return BoatFixture::get()->map->name->all(); }

        public function sizes() { return BoatFixture::get()->groupBy("code")->map->count()->all(); }

        public function every() { return BoatFixture::get()->every->exists; }
    ', 'use App\Models\BoatFixture;'))->toBe([
        'labels' => 'array<int, string>',
        'names' => 'array<int, string>',
        'sizes' => 'array<int|string, int>',
        'every' => 'bool',
    ]);
});

it('knows the counts a model always loads and only the morph targets it documents', function () {
    expect(returnTypesOf('
        public function counts(BoatFixture $boat) { return [$boat->crew_members_count, $boat->hands]; }

        public function owner(BoatFixture $boat) { return $boat->owner; }

        public function anything(BoatFixture $boat) { return $boat->anything; }
    ', 'use App\Models\BoatFixture;'))->toBe([
        'counts' => '{0: int, 1: int}',
        'owner' => '?User',
        'anything' => 'mixed',
    ]);
});

it('lets the model say what one of its counts is', function () {
    require_once createPhpFixture('namespace App\Models;

/** @property 0|1 $tenders_count */
class CountedBoatFixture extends \Illuminate\Database\Eloquent\Model
{
    protected $table = "boats";

    protected $casts = ["has_crew" => "boolean"];

    protected $withCount = ["tenders", "tenders as has_crew", "tenders as spares"];

    public function tenders(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(BoatFixture::class); }
}');

    $result = app(Analyzer::class)->analyzeClass('App\Models\CountedBoatFixture')->result();

    expect(describeType($result->getProperty('has_crew')->type))->toBe('bool')
        ->and(describeType($result->getProperty('spares')->type))->toBe('int')
        ->and($result->getProperty('tenders_count')->type->id())->not->toBe(Type::int()->id())
        ->and($result->getProperty('tenders_count')->modelAttribute)->toBeTrue();
});

it('reads a relation of the model a resource wraps', function () {
    $resource = app(Analyzer::class)->analyzeClass('App\Models\BoatFixtureResource')->result();

    expect(describeType($resource->getMethod('crew')->returnType()))->toBe('Collection<int, string>');
});

it('reads a package method called through parent:: when its declaration says little', function () {
    $directory = sys_get_temp_dir().'/vendor/'.uniqid('boats_');
    mkdir($directory, recursive: true);
    $base = $directory.'/VendorBoatFixture.php';
    file_put_contents($base, '<?php namespace Vendor; class VendorBoatFixture {
        /** @return array<string, mixed> */
        public function share(): array { return ["errors" => 3]; }
    }');
    require_once $base;

    $path = createPhpFixture('namespace App;

class ParentCallFixture extends \Vendor\VendorBoatFixture
{
    public function share(): array { return [...parent::share(), "name" => "Dune"]; }

    public function outside(\Vendor\VendorBoatFixture $other) { return $other->share(); }
}');
    require_once $path;

    $result = app(Analyzer::class)->analyze($path)->result();

    expect(describeType($result->getMethod('share')->returnType()))->toBe('{errors: int, name: string}')
        ->and(describeType($result->getMethod('outside')->returnType()))->toBe('array<string, mixed>');
});
