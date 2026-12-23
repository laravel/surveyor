<?php

use App\Models\Note;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Analyzer\MigrationSchema;
use Laravel\Surveyor\Analyzer\ModelTable;

beforeEach(function () {
    forgetAnalysis();
    ModelTable::flush();

    $this->directory = sys_get_temp_dir().'/migrations_'.bin2hex(random_bytes(6));
    mkdir($this->directory);
    app('migrator')->path($this->directory);
});

afterEach(function () {
    array_map(unlink(...), glob($this->directory.'/*'));
    rmdir($this->directory);
    forgetAnalysis();
    ModelTable::flush();
});

function migration(string $up, string $members = ''): void
{
    $number = count(glob(test()->directory.'/*'));

    file_put_contents(test()->directory."/2024_01_01_00000{$number}_change.php", <<<PHP
        <?php
        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\DB;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration {
            {$members}
            public function up() { {$up} }
            public function down() { Schema::drop('ships'); }
        };
        PHP);
}

/** The columns, `?` before those that can be null, and `...` when there may be more. */
function migrated(string $table = 'ships', ?string $connection = null): ?string
{
    MigrationSchema::flush();
    $found = MigrationSchema::table(['connection' => $connection, 'name' => $table]);

    return $found === null ? null : implode(' ', [
        ...array_map(fn ($column) => ($column['nullable'] ? '?' : '').$column['name'], $found['columns']),
        ...($found['complete'] ? [] : ['...']),
    ]);
}

const SHIPS = 'Schema::create("ships", function (Blueprint $table) { $table->id(); $table->string("name"); $table->integer("crew")->nullable(); });';

it('agrees with the database about every kind of column', function () {
    $body = <<<'PHP'
        $table->id();
        $table->foreignId('user_id')->nullable()->constrained();
        $table->foreignUuid('owner_id')->index();
        $table->foreignIdFor(\App\Models\User::class, 'editor_id');
        $table->string('name', 100)->default('x')->unique();
        $table->char('code', 4);
        $table->text('body')->nullable();
        $table->longText('long');
        $table->boolean('live')->default(false);
        $table->unsignedSmallInteger('small');
        $table->bigInteger('big')->nullable(false);
        $table->decimal('price', 8, 2);
        $table->float('ratio');
        $table->double('exact')->nullable(true);
        $table->enum('state', ['a', 'b']);
        $table->json('meta')->nullable();
        $table->jsonb('more');
        $table->date('born');
        $table->dateTime('seen', 3)->nullable();
        $table->time('at');
        $table->year('made');
        $table->uuid('key');
        $table->ulid('other');
        $table->ipAddress();
        $table->macAddress();
        $table->binary('blob');
        $table->morphs('thing');
        $table->nullableMorphs('maybe');
        $table->rememberToken();
        $table->timestamps();
        $table->softDeletes();
        $table->index(['name', 'code']);
        PHP;

    migration("Schema::create('ships', function (Blueprint \$table) { {$body} });");
    eval("Illuminate\Support\Facades\Schema::create('ships', function (Illuminate\Database\Schema\Blueprint \$table) { {$body} });");

    $keep = fn (array $columns) => array_map(fn ($column) => [$column['name'], $column['type'], $column['nullable']], $columns);

    expect($keep(MigrationSchema::table(['connection' => null, 'name' => 'ships'])['columns']))
        ->toBe($keep(Schema::getColumns('ships')));

    Schema::drop('ships');
});

it('reads every kind of column when the server is out of reach', function (string $driver) {
    config(['database.connections.away' => ['driver' => $driver, 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => 'x']]);

    migration('Schema::connection("away")->create("ships", function (Blueprint $table) { $table->id(); $table->date("built")->nullable(); $table->year("made"); $table->uuid("key"); $table->geometry("spot"); $table->dateTime("seen"); $table->time("at"); $table->json("meta"); $table->timestamps(); });');

    expect(migrated('ships', 'away'))->toBe('id ?built made key spot seen at meta ?created_at ?updated_at');
})->with(['mysql', 'mariadb', 'pgsql']);

it('follows the changes made to a table', function (string $up, ?string $columns) {
    migration(SHIPS);
    migration($up);

    expect(migrated())->toBe($columns);
})->with([
    'nothing' => ['', 'id name ?crew'],
    'a column added' => ['Schema::table("ships", fn (Blueprint $t) => $t->string("flag")->nullable()->after("name"));', 'id name ?crew ?flag'],
    'a column changed' => ['Schema::table("ships", function ($table) { $table->string("name")->nullable()->change(); });', 'id ?name ?crew'],
    'a change that leaves out nullable' => ['Schema::table("ships", function ($table) { $table->bigInteger("crew")->change(); });', 'id name crew'],
    'columns dropped' => ['Schema::table("ships", function ($table) { $table->dropColumn(["name", "crew"]); });', 'id'],
    'timestamps dropped' => ['Schema::table("ships", function ($table) { $table->timestamps(); }); Schema::table("ships", function ($table) { $table->dropTimestamps(); });', 'id name ?crew'],
    'a column renamed' => ['Schema::table("ships", function ($table) { $table->renameColumn("crew", "sailors"); });', 'id name ?sailors'],
    'the table dropped' => ['Schema::dropIfExists("ships");', null],
    'the table renamed' => ['Schema::rename("ships", "boats");', null],
    'nullable() after constrained(), which Laravel ignores' => ['Schema::table("ships", function ($table) { $table->foreignId("port_id")->constrained()->nullable(); });', 'id name ?crew port_id'],
    'a value only running it would give' => ['Schema::table("ships", function ($table) { $table->string("flag", self::LENGTH)->default(config("flag")); });', 'id name ?crew flag'],
    'an enum from code' => ['Schema::table("ships", function ($table) { $table->enum("kind", Kind::values()); });', 'id name ?crew kind'],
    'foreign keys off' => ['Schema::withoutForeignKeyConstraints(function () { Schema::table("ships", function ($table) { $table->dropColumn("crew"); }); });', 'id name'],
    'other tables' => ['Schema::create($name, function ($table) { $table->id(); }); DB::table("ships")->update(["name" => "x"]);', 'id name ?crew'],
    'a guard' => ['if (! Schema::hasColumn("ships", "flag")) { Schema::table("ships", function ($table) { $table->string("flag"); }); }', 'id name ?crew flag'],
    'a guard that stops it' => ['if (Schema::hasColumn("ships", "crew")) { return; } Schema::drop("ships");', 'id name ?crew'],
    'a guard inside the change' => ['Schema::table("ships", function ($table) { if (Schema::hasColumn("ships", "crew")) { $table->dropColumn("crew"); } });', 'id name'],
    'a loop over a list' => ['foreach (["ships", "boats"] as $name) { Schema::table($name, function ($table) { $table->string("flag"); }); }', 'id name ?crew flag'],
    'a loop inside the change' => ['Schema::table("ships", function ($table) { foreach (["a", "b"] as $name) { $table->string($name); } });', 'id name ?crew a b'],
    'a group of columns' => ['Schema::table("ships", function ($table) { $table->after("name", function ($table) { $table->string("flag"); }); });', 'id name ?crew flag'],
    'indexes on tables from code' => ['Schema::table($name, function ($table) { $table->dropForeign($x); $table->index("name"); });', 'id name ?crew'],
    'SQL about a constraint' => ['DB::statement("ALTER TABLE ships ADD CONSTRAINT c CHECK (name IN (\'a\', \'b\'))");', 'id name ?crew'],
    'SQL that drops columns' => ['DB::statement("ALTER TABLE ships DROP COLUMN name, DROP COLUMN `crew`, ALGORITHM=INSTANT");', 'id'],
    'SQL that leaves tables alone' => ['DB::statement("CREATE INDEX name_index ON ships (name)");', 'id name ?crew'],
]);

it('drops what it can no longer be sure of', function (string $up, ?string $columns, string $members = '') {
    migration(SHIPS);
    migration($up, $members);

    expect(migrated())->toBe($columns);
})->with([
    'a column with a name from code' => ['Schema::table("ships", function ($table) { $table->string($name); });', 'id name ?crew ...'],
    'a change to a column from code' => ['Schema::table("ships", function ($table) { $table->string($name)->change(); });', '...'],
    'nullable() with a value from code' => ['Schema::table("ships", function ($table) { $table->string("name")->nullable($x)->change(); });', 'id ?crew ...'],
    'a loop' => ['Schema::table("ships", function ($table) { foreach ($names as $name) { $table->string($name); } });', 'id name ?crew ...'],
    'a macro' => ['Schema::table("ships", function ($table) { $table->nestedSet(); });', 'id name ?crew ...'],
    'a helper given the blueprint' => ['Schema::table("ships", function ($table) { audit($table); });', '...'],
    'build()' => ['Schema::table("ships", function ($table) { $table->build(); });', 'id name ?crew ...'],
    'SQL about a constraint and a column' => ['DB::statement("ALTER TABLE ships DROP CONSTRAINT c, ALTER COLUMN name DROP NOT NULL");', 'id ?crew ...'],
    'SQL that may not drop its column' => ['if ($mysql) { DB::statement("ALTER TABLE ships DROP COLUMN name"); }', 'id ?crew ...'],
    'a change in a loop' => ['foreach (["name"] as $column) { Schema::table("ships", function ($table) use ($column) { $table->text($column)->nullable($x)->change(); }); }', 'id ?crew ...'],
    'a condition' => ['if ($old) { Schema::table("ships", function ($table) { $table->integer("crew"); }); }', 'id name ...'],
    'a drop in a condition' => ['if ($old) { Schema::drop("ships"); }', null],
    'an early return' => ['if ($old) { return; } Schema::table("ships", function ($table) { $table->dropColumn("name"); });', 'id ?crew ...'],
    'a table from code' => ['Schema::table($name, function ($table) { $table->dropColumn("name"); });', 'id ?crew ...'],
    'a table from code renamed' => ['Schema::rename($name, "ships");', null],
    'another method' => ['$this->alter();', 'id ?crew ...', 'private function alter() { Schema::table("ships", function ($table) { $table->dropColumn("name"); }); }'],
    'a builder in a variable' => ['$schema = Schema::connection($x); $schema->table("ships", function ($table) { $table->dropColumn("name"); });', 'id ?crew ...'],
    'a connection from code' => ['Schema::table("ships", function ($table) { $table->dropColumn("name"); });', 'id ?crew ...', 'public function getConnection() { return config("x"); }'],
    'a migration that may not run' => ['Schema::table("ships", function ($table) { $table->dropColumn("name"); });', 'id ?crew ...', 'public function shouldRun(): bool { return false; }'],
    'raw SQL' => ['DB::statement("ALTER TABLE `ships` MODIFY name TEXT NULL");', 'id ?crew ...'],
    'raw SQL with a column from code' => ['DB::statement("ALTER TABLE ships MODIFY {$name} TEXT");', null],
    'raw SQL with a table from code' => ['DB::statement("ALTER TABLE {$name} ADD x TEXT");', null],
    'raw SQL from a file' => ['DB::unprepared(file_get_contents("x.sql"));', null],
    'raw SQL that renames' => ['DB::statement("ALTER TABLE ships RENAME TO boats");', null],
    'a file that is not PHP' => ['}}}', null],
]);

it('follows a closure only into a method that is sure to call it', function (string $call, string $columns) {
    if (! class_exists('App\Support\WrapperFixture')) {
        require_once createPhpFixture('namespace App\Support;

        class WrapperFixture
        {
            public static function safe(\Closure $callback, int $timeout = 15): mixed
            {
                $before = self::timeout($timeout);
                try { return $callback(); } finally { self::timeout($before); }
            }
            public static function kept($name, $callback) { $result = $callback(); return $result; }
            public static function conditional($callback) { if (self::timeout(1)) { $callback(); } }
            public static function early($callback) { if (self::timeout(1)) { return; } $callback(); }
            public static function later($callback) { return fn () => $callback(); }
            public static function handed($callback) { return self::kept("x", $callback); }
            public static function twice($callback) { $callback(); $callback(); }
            public static function replaced($callback) { $callback = fn () => null; $callback(); }
            public static function meddles($callback) { \Illuminate\Support\Facades\Schema::drop("ships"); $callback(); }
            public static function timeout($timeout) { return $timeout; }
        }');
    }

    migration(SHIPS);
    migration(str_replace('CHANGE', 'function () { Schema::table("ships", function ($table) { $table->dropColumn("name"); }); }', $call));

    expect(migrated())->toBe($columns);
})->with([
    'in a try' => ['\App\Support\WrapperFixture::safe(CHANGE);', 'id ?crew'],
    'an arrow function' => ['\App\Support\WrapperFixture::safe(fn () => Schema::table("ships", function ($table) { $table->dropColumn("name"); }));', 'id ?crew'],
    'not the first argument' => ['\App\Support\WrapperFixture::kept("x", CHANGE);', 'id ?crew'],
    'a transaction' => ['DB::transaction(CHANGE);', 'id ?crew'],
    'a return in the closure' => ['\App\Support\WrapperFixture::safe(function () { return; }); Schema::table("ships", function ($table) { $table->dropColumn("crew"); });', 'id name'],
    'in a condition' => ['if ($x) { \App\Support\WrapperFixture::safe(CHANGE); }', 'id ?crew ...'],
    'only sometimes called' => ['\App\Support\WrapperFixture::conditional(CHANGE);', 'id ?crew ...'],
    'after an early return' => ['\App\Support\WrapperFixture::early(CHANGE);', 'id ?crew ...'],
    'called later' => ['\App\Support\WrapperFixture::later(CHANGE);', 'id ?crew ...'],
    'handed on' => ['\App\Support\WrapperFixture::handed(CHANGE);', 'id ?crew ...'],
    'called twice' => ['\App\Support\WrapperFixture::twice(CHANGE);', 'id ?crew ...'],
    'replaced' => ['\App\Support\WrapperFixture::replaced(CHANGE);', 'id ?crew ...'],
    'one that changes tables too' => ['\App\Support\WrapperFixture::meddles(CHANGE);', 'id ?crew ...'],
    'a method that is not there' => ['\App\Support\WrapperFixture::gone(CHANGE);', 'id ?crew ...'],
]);

it('follows a table that goes by another name', function () {
    migration(SHIPS);
    migration('Schema::rename("ships", "boats"); Schema::table("boats", function ($table) { $table->dropColumn("crew"); });');

    expect(migrated('boats'))->toBe('id name');
});

it('keeps connections apart', function () {
    config(['database.connections.other' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => 'x']]);

    migration(SHIPS);
    migration('Schema::connection("other")->create("ships", function (Blueprint $table) { $table->boolean("live"); });');
    migration('Schema::create("docks", function (Blueprint $table) { $table->id(); });', 'protected $connection = "other";');

    expect(migrated())->toBe('id name ?crew')
        ->and(migrated('ships', 'other'))->toBe('live')
        ->and(migrated('docks', 'other'))->toBe('id')
        ->and(migrated('docks'))->toBeNull()
        ->and(MigrationSchema::table(['connection' => 'other', 'name' => 'ships'])['columns'][0]['type'])->toBe('tinyint(1)');
});

it('never runs a migration', function () {
    migration('file_put_contents(__DIR__."/ran", ""); '.SHIPS);

    expect(migrated())->toBe('id name ?crew')->and($this->directory.'/ran')->not->toBeFile();
});

it('gives a model its columns when the database can not', function () {
    migration('Schema::create("notes", function (Blueprint $table) { $table->id(); $table->string("title")->nullable(); });');

    $note = app(Analyzer::class)->analyzeClass(Note::class)->result();

    expect($note->hasUnknownColumns())->toBeFalse()
        ->and(describeType($note->getProperty('id')->type))->toBe('int')
        ->and(describeType($note->getProperty('title')->type))->toBe('?string');
});

it('believes the database over the migrations', function () {
    migration('Schema::create("notes", function (Blueprint $table) { $table->id(); $table->string("title"); });');
    Schema::create('notes', fn (Blueprint $table) => $table->id());

    $note = app(Analyzer::class)->analyzeClass(Note::class)->result();

    expect($note->hasProperty('title'))->toBeFalse();

    Schema::drop('notes');
});
