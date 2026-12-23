<?php

use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Analyzer\Surface;

beforeEach(function () {
    forgetAnalysis();

    if (enum_exists('App\Enums\SailFixture')) {
        return;
    }

    require_once createPhpFixture('namespace App\Enums;

enum SailFixture: string
{
    case Jib = "jib";
    case Main = "main";

    public function info(): array { return ["size" => 3, "is_main" => $this === self::Main]; }

    public static function options(): array
    {
        return [
            self::Jib->value => ["label" => "Jib"],
            self::Main->value => ["label" => "Mainsail"],
        ];
    }

    public static function all(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $sail) => [$sail->value => $sail->info()])->all();
    }
}');
});

it('reads what an enum method returns when its declaration only says array', function () {
    expect(returnTypesOf('
        public function info(SailFixture $sail) { return $sail->info(); }
        public function options() { return SailFixture::options(); }
        public function all() { return SailFixture::all(); }
    ', 'use App\Enums\SailFixture;'))->toBe([
        'info' => '{size: int, is_main: bool}',
        'options' => '{jib: {label: string}, main: {label: string}}',
        'all' => 'array<string, {size: int, is_main: bool}>',
    ]);
});

it('knows that cases() lists the enum', function () {
    expect(returnTypesOf('
        public function cases() { return SailFixture::cases(); }
        public function values() { return array_map(fn (SailFixture $sail) => $sail->value, SailFixture::cases()); }
    ', 'use App\Enums\SailFixture;'))->toBe([
        'cases' => 'array<int, SailFixture>',
        'values' => 'array<int, string>',
    ]);
});

it('counts a new case as a change to what other files see', function () {
    $lines = fn (string $cases) => Surface::lines(app(Analyzer::class)->analyze(
        createPhpFixture("namespace App\Enums;\n\nenum MastFixture: string { {$cases} }"),
    )->analyzed());

    $one = $lines('case Fore = "fore";');
    $two = $lines('case Fore = "fore"; case Aft = "aft";');

    expect(array_values(array_diff($two, $one)))->not->toBeEmpty();
});
