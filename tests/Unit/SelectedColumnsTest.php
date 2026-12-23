<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Analyzer\ModelAnalyzer;
use Laravel\Surveyor\Analyzer\ModelTable;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type;

beforeEach(function () {
    Schema::create('jetties', function (Blueprint $table) {
        $table->id();
        $table->foreignId('jetty_id')->nullable();
        $table->string('name');
        $table->string('code');
        $table->string('secret');
    });

    if (! class_exists('App\Models\JettyFixture')) {
        require_once createPhpFixture('namespace App\Models;

class JettyFixture extends \Illuminate\Database\Eloquent\Model
{
    protected $table = "jetties";

    protected $hidden = ["secret"];

    public function parts(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(JettyFixture::class, "jetty_id"); }
}');
    }
});

function jettyModels(string $methods): array
{
    $name = 'Fixture'.bin2hex(random_bytes(6));
    $path = createPhpFixture("namespace App;\n\nuse App\Models\JettyFixture;\n\nclass {$name}\n{\n{$methods}\n}\n");

    require $path;

    $model = function (Type $type) use (&$model): ?ClassType {
        if ($type instanceof ClassType && $type->resolved() === 'App\Models\JettyFixture') {
            return $type;
        }

        return $type instanceof ClassType ? collect($type->genericTypes())->map($model)->filter()->first() : null;
    };

    return array_map(
        fn ($method) => $model($method->returnType()),
        app(Analyzer::class)->analyze($path)->result()->publicMethods(),
    );
}

it('knows which columns a query asked for', function () {
    $models = jettyModels(<<<'PHP'
        public function get() { return JettyFixture::query()->where('id', 1)->get(['id', 'name']); }
        public function select() { return JettyFixture::select('id', 'name')->orderBy('id')->get(); }
        public function qualified() { return JettyFixture::query()->select(['jetties.id', 'code as label'])->first(); }
        public function added() { return JettyFixture::select('id')->addSelect('code')->first(); }
        public function selectWins() { return JettyFixture::select('id')->get(['name']); }
        public function find() { return JettyFixture::find(1, ['id']); }
        public function paginate() { return JettyFixture::query()->paginate(10, ['id']); }
        public function relation(JettyFixture $jetty) { return $jetty->parts()->select('id')->get(); }
        public function mapped() { return JettyFixture::all(['id'])->map(fn ($jetty) => $jetty); }
    PHP);

    expect(array_map(fn ($model) => $model?->columns(), $models))->toBe([
        'get' => ['id', 'name'],
        'select' => ['id', 'name'],
        'qualified' => ['id', 'label'],
        'added' => ['id', 'code'],
        'selectWins' => ['id'],
        'find' => ['id'],
        'paginate' => ['id'],
        'relation' => ['id'],
        'mapped' => ['id'],
    ]);
});

it('keeps the whole model when the columns are not all known', function () {
    $models = jettyModels(<<<'PHP'
        public function plain() { return JettyFixture::query()->get(); }
        public function star() { return JettyFixture::query()->get(['*']); }
        public function qualifiedStar() { return JettyFixture::select('jetties.*', 'code as label')->get(); }
        public function raw() { return JettyFixture::select('id', \DB::raw('count(*) as total'))->get(); }
        public function variable(array $columns) { return JettyFixture::query()->get($columns); }
    PHP);

    expect($models)->each->toBeInstanceOf(ClassType::class)
        ->and(array_filter(array_map(fn ($model) => $model->columns(), $models), fn ($columns) => $columns !== null))->toBe([]);
});

it('remembers an attribute assigned to a model that its table does not have', function () {
    $models = jettyModels(<<<'PHP'
        public function assigned(JettyFixture $jetty)
        {
            $jetty->is_full = $jetty->parts()->exists();
            $jetty->name = 'Quay';

            return $jetty;
        }
    PHP);

    expect(array_map(describeType(...), $models['assigned']->assigned()))->toBe(['is_full' => 'bool']);
});

it('works out what such a model lacks and what it adds', function () {
    // Another model analyzed in between must not lend it its columns.
    app(Analyzer::class)->analyzeClass(User::class);

    $jetty = (new ClassType('App\Models\JettyFixture'))->withColumns(['id', 'label']);
    $differences = app(ModelAnalyzer::class)->differences($jetty);

    expect($differences['missing'])->toBe(['jetty_id', 'name', 'code'])
        ->and(array_map(describeType(...), $differences['extra']))->toBe(['label' => 'mixed']);
});

it('leaves nothing out when the table is unknown', function () {
    Schema::drop('jetties');
    ModelTable::flush();

    $jetty = (new ClassType('App\Models\JettyFixture'))->withColumns(['id'])->withAssigned('is_full', Laravel\Surveyor\Types\Type::bool());

    expect(app(ModelAnalyzer::class)->differences($jetty))
        ->missing->toBe([])
        ->extra->toHaveKeys(['is_full']);
});
