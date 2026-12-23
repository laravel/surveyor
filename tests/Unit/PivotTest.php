<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Surveyor\Analyzer\ModelAnalyzer;

beforeEach(function () {
    forgetAnalysis();

    Schema::create('crews', fn (Blueprint $table) => $table->id());
    Schema::create('sailors', fn (Blueprint $table) => $table->id());
    Schema::create('crew_sailor', function (Blueprint $table) {
        $table->foreignId('crew_id');
        $table->foreignId('sailor_id');
        $table->string('rank')->nullable();
        $table->boolean('is_captain');
        $table->string('secret');
        $table->timestamps();
    });

    if (class_exists('App\Models\SailorFixture')) {
        return;
    }

    foreach ([
        'class BerthFixture extends \Illuminate\Database\Eloquent\Relations\Pivot
        {
            protected $table = "crew_sailor";
            protected $hidden = ["secret"];
            protected function casts(): array { return ["is_captain" => "bool"]; }
        }',
        'class SailorFixture extends \Illuminate\Database\Eloquent\Model { protected $table = "sailors"; }',
        'class ShySailorFixture extends SailorFixture { protected $hidden = ["pivot"]; }',
        'class CrewFixture extends \Illuminate\Database\Eloquent\Model
        {
            protected $table = "crews";
            public function plain() { return $this->belongsToMany(SailorFixture::class, "crew_sailor", "crew_id", "sailor_id")->withPivot("rank"); }
            public function custom() { return $this->belongsToMany(SailorFixture::class, "crew_sailor", "crew_id", "sailor_id")->using(BerthFixture::class)->as("berth")->withPivot("is_captain", "secret")->withTimestamps(); }
            public function shy() { return $this->belongsToMany(ShySailorFixture::class, "crew_sailor", "crew_id", "sailor_id"); }
            public function broken() { return $this->belongsToMany(GoneFixture::class); }
            public function captain() { return $this->belongsTo(SailorFixture::class); }
        }',
    ] as $model) {
        require_once createPhpFixture("namespace App\Models;\n\n{$model}");
    }
});

it('says what a many-to-many relation adds to each related model', function (string $relation, ?string $shape) {
    $pivot = app(ModelAnalyzer::class)->pivotShape('App\Models\CrewFixture', $relation);

    expect($pivot === null ? null : describeType($pivot))->toBe($shape);
})->with([
    'its columns' => ['plain', '{pivot: {crew_id: int, sailor_id: int, rank: ?string}}'],
    'a pivot model under another name' => ['custom', '{berth: {crew_id: int, sailor_id: int, is_captain: bool, created_at: ?string, updated_at: ?string}}'],
    'a related model that hides it' => ['shy', null],
    'a relation that cannot be read' => ['broken', null],
    'a relation without a pivot' => ['captain', null],
]);
