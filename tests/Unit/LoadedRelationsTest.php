<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Analyzer\ModelAnalyzer;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type;

beforeEach(function () {
    Schema::create('marinas', function (Blueprint $table) {
        $table->id();
        $table->foreignId('keeper_id');
        $table->string('name');
    });
    Schema::create('keepers', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('phone');
    });
    Schema::create('keeper_marina', function (Blueprint $table) {
        $table->foreignId('marina_id');
        $table->foreignId('keeper_id');
    });

    if (! class_exists('App\Models\MarinaFixture')) {
        require_once createPhpFixture('namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations;

class KeeperFixture extends Model
{
    protected $table = "keepers";

    /** @return Relations\HasMany<MarinaFixture, $this> */
    public function marinas(): Relations\HasMany { return $this->hasMany(MarinaFixture::class, "keeper_id"); }
}');
        require_once createPhpFixture('namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations;

class MarinaFixture extends Model
{
    protected $table = "marinas";

    /** @return Relations\BelongsTo<KeeperFixture, $this> */
    public function headKeeper(): Relations\BelongsTo { return $this->belongsTo(KeeperFixture::class, "keeper_id"); }

    /** @return Relations\BelongsToMany<KeeperFixture, $this> */
    public function helpers(): Relations\BelongsToMany { return $this->belongsToMany(KeeperFixture::class, "keeper_marina", "marina_id", "keeper_id"); }
}');
    }
});

/** What each method's model lacks, and has besides, written like `-name headKeeper(-phone)`. */
function loadedMarinas(string $methods): array
{
    $name = 'Fixture'.bin2hex(random_bytes(6));
    $path = createPhpFixture("namespace App;\n\nuse App\Models\MarinaFixture;\n\nclass {$name}\n{\n{$methods}\n}\n");

    require $path;

    $describe = function (Type $type) use (&$describe): string {
        if ($type instanceof ArrayType) {
            return '['.implode(' ', array_keys($type->value)).']';
        }

        if (! $type instanceof ClassType) {
            return describeType($type);
        }

        if (! str_contains($type->resolved(), 'Fixture')) {
            return $describe(collect($type->genericTypes())->last());
        }

        ['missing' => $missing, 'extra' => $extra] = app(ModelAnalyzer::class)->differences($type);

        return implode(' ', [
            ...array_map(fn ($name) => "-{$name}", array_diff($missing, array_keys($extra))),
            ...array_map(fn ($name, $type) => "{$name}({$describe($type)})", array_keys($extra), $extra),
        ]);
    };

    return array_map(
        fn ($method) => $describe($method->returnType()),
        app(Analyzer::class)->analyze($path)->result()->publicMethods(),
    );
}

it('knows which columns a loaded relation has', function () {
    expect(loadedMarinas(<<<'PHP'
        public function columns() { return MarinaFixture::with('headKeeper:id,name')->get(); }
        public function list() { return MarinaFixture::query()->with(['headKeeper:id,name'])->paginate(); }
        public function closure() { return MarinaFixture::with(['headKeeper' => fn ($query) => $query->select('id', 'name')->orderBy('id')])->first(); }
        public function block() { return MarinaFixture::with(['headKeeper' => function ($query) { $query->orderBy('id'); $query->select(['id']); }])->first(); }
        public function nested() { return MarinaFixture::with('headKeeper.marinas:id,keeper_id')->first(); }
        public function pivot() { return MarinaFixture::with('helpers:id,name')->first(); }
        public function selected() { return MarinaFixture::select('id', 'keeper_id')->with('headKeeper:id,name')->get(); }
        public function model(MarinaFixture $marina)
        {
            $marina->load('headKeeper:id');

            return $marina;
        }
        public function collection()
        {
            $marinas = MarinaFixture::all();
            $marinas->loadMissing('headKeeper:id');

            return $marinas;
        }
        public function hinted() { return MarinaFixture::with('headKeeper:id')->get()->map(fn (MarinaFixture $marina) => $marina); }
    PHP))->toBe([
        'columns' => 'head_keeper(-phone)',
        'list' => 'head_keeper(-phone)',
        'closure' => 'head_keeper(-phone)',
        'block' => 'head_keeper(-name -phone)',
        'nested' => 'head_keeper(marinas(-name))',
        'pivot' => 'helpers(-phone pivot([marina_id keeper_id]))',
        'selected' => '-name head_keeper(-phone)',
        'model' => 'head_keeper(-name -phone)',
        'collection' => 'head_keeper(-name -phone)',
        'hinted' => 'head_keeper(-name -phone)',
    ]);
});

it('follows a relation through a method that only declares the model', function () {
    expect(loadedMarinas(<<<'PHP'
        /** @return \Illuminate\Database\Eloquent\Collection<int, MarinaFixture> */
        protected function some(): \Illuminate\Database\Eloquent\Collection { return MarinaFixture::with('headKeeper:id,name')->get(); }
        protected function one(): ?MarinaFixture { return MarinaFixture::with('headKeeper:id,name')->first(); }
        protected function either(bool $all): MarinaFixture { return $all ? MarinaFixture::firstOrFail() : MarinaFixture::select('id')->firstOrFail(); }
        /** @return \Illuminate\Support\Collection<int, MarinaFixture> */
        protected function parentClass(): \Illuminate\Support\Collection { return MarinaFixture::with('headKeeper:id,name')->get(); }
        public function list() { return $this->some(); }
        public function base() { return $this->parentClass(); }
        public function first() { return $this->one(); }
        public function mixture() { return $this->either(true); }
    PHP))->toMatchArray(['list' => 'head_keeper(-phone)', 'base' => 'head_keeper(-phone)', 'first' => 'head_keeper(-phone)', 'mixture' => 'MarinaFixture|MarinaFixture']);
});

it('knows what counting a relation adds', function () {
    expect(loadedMarinas(<<<'PHP'
        public function count() { return MarinaFixture::withCount('helpers')->get(); }
        public function several() { return MarinaFixture::query()->withCount(['helpers', 'helpers as away' => fn ($query) => $query->where('x', 1)])->get(); }
        public function exists() { return MarinaFixture::query()->withExists('headKeeper')->first(); }
        public function max() { return MarinaFixture::query()->withMax('helpers', 'id')->first(); }
        public function model(MarinaFixture $marina) { return $marina->loadCount('helpers'); }
    PHP))->toBe([
        'count' => 'helpers_count(int)',
        'several' => 'helpers_count(int) away(int)',
        'exists' => 'head_keeper_exists(bool)',
        'max' => 'helpers_max_id(?int|string)',
        'model' => 'helpers_count(int)',
    ]);
});

it('leaves the model as it is when nothing says otherwise', function () {
    expect(loadedMarinas(<<<'PHP'
        public function whole() { return MarinaFixture::with('headKeeper', 'helpers')->get(); }
        public function every() { return MarinaFixture::with('headKeeper:*')->get(); }
        public function unknown() { return MarinaFixture::with('gone:id')->withCount($name)->get(); }
        public function fromCode(string $columns) { return MarinaFixture::with("headKeeper:{$columns}")->get(); }
        public function filtered() { return MarinaFixture::with(['headKeeper' => fn ($query) => $query->where('id', 1)])->get(); }
    PHP))->each->toBe('');
});

it('turns such a model into an array without what it lacks', function () {
    expect(loadedMarinas(<<<'PHP'
        public function array() { return MarinaFixture::select('id')->with('headKeeper:id')->withCount('helpers')->first()->toArray(); }
        public function attributes(MarinaFixture $marina) { return $marina->load('headKeeper:id')->attributesToArray(); }
    PHP))->toBe([
        'array' => '[id helpers helpers_count head_keeper]',
        'attributes' => '[id keeper_id name]',
    ]);
});
