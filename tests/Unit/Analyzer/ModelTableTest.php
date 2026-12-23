<?php

use App\Models\Note;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Surveyor\Analyzed\ClassLikeResult;
use Laravel\Surveyor\Analyzer\AnalyzedCache;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Analyzer\ModelTable;

uses()->group('integration');

beforeEach(function () {
    Schema::create('notes', fn (Blueprint $table) => $table->id());

    $this->connection = config('database.default');
    $this->directory = sys_get_temp_dir().'/surveyor_'.bin2hex(random_bytes(6));

    AnalyzedCache::clear();
    AnalyzedCache::enableDiskCache($this->directory);
});

afterEach(function () {
    config(['database.default' => $this->connection]);
    Schema::dropIfExists('notes');

    AnalyzedCache::clear();
    AnalyzedCache::disable();
    (new ReflectionProperty(AnalyzedCache::class, 'cacheDirectory'))->setValue(null, null);

    @unlink($this->directory.'/.gitignore');
    @rmdir($this->directory);
});

/** What the next command would see: nothing in memory, everything on disk. */
function noteInNewRun(): ClassLikeResult
{
    AnalyzedCache::clearMemory();

    return app(Analyzer::class)->analyzeClass(Note::class)->result();
}

function takeDatabaseAway(): void
{
    config([
        'database.connections.gone' => ['driver' => 'sqlite', 'database' => '/nowhere/gone.sqlite'],
        'database.default' => 'gone',
    ]);
}

it('sees a column added after the model was cached', function () {
    expect(noteInNewRun()->hasProperty('title'))->toBeFalse();

    Schema::table('notes', fn (Blueprint $table) => $table->string('title')->nullable());

    expect(noteInNewRun()->hasProperty('title'))->toBeTrue();
});

it('says when it could not read a model\'s columns, and reads them once it can', function () {
    takeDatabaseAway();

    expect(noteInNewRun()->hasUnknownColumns())->toBeTrue()
        ->and(array_keys(ModelTable::unreachable()))->toBe(['gone']);

    config(['database.default' => $this->connection]);

    expect(noteInNewRun()->hasUnknownColumns())->toBeFalse()
        ->and(noteInNewRun()->hasProperty('id'))->toBeTrue();
});

it('keeps the columns it knows while the database is away', function () {
    noteInNewRun();
    takeDatabaseAway();

    expect(noteInNewRun()->hasUnknownColumns())->toBeFalse()
        ->and(noteInNewRun()->hasProperty('id'))->toBeTrue();
});

it('treats a table that does not exist yet as unknown', function () {
    Schema::drop('notes');

    expect(noteInNewRun()->hasUnknownColumns())->toBeTrue();
});

it('asks an unreachable database once', function () {
    takeDatabaseAway();
    DB::purge('gone');

    ModelTable::hash(['connection' => null, 'name' => 'notes']);
    config(['database.connections.gone.database' => ':memory:']);
    DB::purge('gone');

    expect(ModelTable::hash(['connection' => null, 'name' => 'notes']))->toBeNull();
});
