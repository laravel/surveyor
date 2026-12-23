<?php

use App\Models\User;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Analyzer\ModelAnalyzer;

beforeEach(function () {
    forgetAnalysis();

    config([
        'database.connections.gone' => ['driver' => 'sqlite', 'database' => '/nowhere/gone.sqlite'],
        'database.default' => 'gone',
    ]);

    if (! class_exists('App\Models\DockFixture')) {
        require_once createPhpFixture('namespace App\Models;

        class FerryFixture extends \Illuminate\Database\Eloquent\Model {}

        class DockFixture extends \Illuminate\Database\Eloquent\Model
        {
            public function boats() { return $this->belongsToMany(FerryFixture::class, "boat_dock", "dock_id", "boat_id"); }
            public function busy() { return $this->hasMany(FerryFixture::class)->where("id", static::query()->max("id")); }
            protected function label(): \Illuminate\Database\Eloquent\Casts\Attribute { return \Illuminate\Database\Eloquent\Casts\Attribute::make(get: fn (): string => "x"); }
        }');
    }
});

afterEach(fn () => forgetAnalysis());

it('keeps the relations and accessors', function () {
    $user = app(Analyzer::class)->analyzeClass(User::class)->result();

    expect($user->hasUnknownColumns())->toBeTrue()
        ->and($user->getMethod('posts')->isModelRelation())->toBeTrue()
        ->and(describeType($user->getProperty('posts')->type))->toBe('array<int, Post>')
        ->and(describeType($user->getProperty('formatted_name')->type))->toBe('string');
});

it('reads the casts, which do not say whether a column can be null', function () {
    $user = app(Analyzer::class)->analyzeClass(User::class)->result();

    expect(describeType($user->getProperty('email_verified_at')->type))->toBe('?string')
        ->and($user->getProperty('password')->hidden)->toBeTrue()
        ->and($user->hasProperty('id'))->toBeFalse();
});

it('keeps the accessors when a relation needs the database', function () {
    $dock = app(Analyzer::class)->analyzeClass('App\Models\DockFixture')->result();

    expect(describeType($dock->getProperty('label')->type))->toBe('string');
});

it('names the pivot columns without knowing their types', function () {
    expect(describeType(app(ModelAnalyzer::class)->pivotShape('App\Models\DockFixture', 'boats')))
        ->toBe('{pivot: {dock_id: mixed, boat_id: mixed}}');
});
