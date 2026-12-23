<?php

use Laravel\Surveyor\Analyzer\AnalyzedCache;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Parser\DocBlockParser;
use Laravel\Surveyor\Reflector\Reflector;
use Laravel\Surveyor\Types\IntType;
use Laravel\Surveyor\Types\StringType;

beforeEach(function () {
    $this->id = 'Outline'.bin2hex(random_bytes(6));
    $this->directory = realpath(sys_get_temp_dir()).'/'.$this->id;
    mkdir($this->directory);

    $this->write = function (string $class, string $code) {
        $path = "{$this->directory}/{$class}.php";
        file_put_contents($path, "<?php\n\nnamespace {$this->id};\n\n{$code}\n");
        require_once $path;

        return $path;
    };

    $this->library = ($this->write)('Library', 'class Library { public function count(): int { return 1; } }');
    $this->reader = ($this->write)('Reader', 'class Reader { public function total(Library $library) { return $library->count(); } }');

    AnalyzedCache::clear();
    AnalyzedCache::enableDiskCache($this->directory.'/cache');
});

afterEach(function () {
    AnalyzedCache::clear();
    (new ReflectionProperty(AnalyzedCache::class, 'cacheDirectory'))->setValue(null, null);
    AnalyzedCache::disable();
    app('files')->deleteDirectory($this->directory);
});

it('does not analyze a class to learn what a declared method returns', function () {
    $result = app(Analyzer::class)->analyze($this->reader)->result();

    expect($result->getMethod('total')->returnType())->toBeInstanceOf(IntType::class)
        ->and(AnalyzedCache::surfaceHash($this->library))->toBeNull();
});

it('still analyzes a class whose method declares nothing', function () {
    $quiet = ($this->write)('Quiet', 'class Quiet { public function name() { return "quiet"; } }');
    $path = ($this->write)('Asker', 'class Asker { public function name(Quiet $quiet) { return $quiet->name(); } }');

    expect(app(Analyzer::class)->analyze($path)->result()->getMethod('name')->returnType())->toBeInstanceOf(StringType::class)
        ->and(AnalyzedCache::surfaceHash($quiet))->not->toBeNull();
});

it('keeps an entry when only a body it never read changes', function (string $from, string $to, bool $current) {
    app(Analyzer::class)->analyze($this->reader);
    AnalyzedCache::clearMemory();

    file_put_contents($this->library, str_replace($from, $to, file_get_contents($this->library)));
    touch($this->library, time() + 10);

    expect(AnalyzedCache::isCurrent($this->reader))->toBe($current);
})->with([
    'a body' => ['return 1;', 'return 1 + 1;', true],
    'a return type' => ['count(): int', 'count(): ?int', false],
]);

it('resolves names against its own imports after its docblock parser served another class', function () {
    ($this->write)('Tag', 'class Tag {}');
    $path = ($this->write)('Labelled', "use {$this->id}\\Tag as Label; class Labelled { /** @return Label */ public function label() {} }");

    $reflector = app(Reflector::class);
    $reflector->setScope(app(Analyzer::class)->outline($path));
    app(DocBlockParser::class)->setScope(app(Analyzer::class)->outline($this->library));

    $types = $reflector->methodReturnType($this->id.'\\Labelled', 'label');

    expect($types[0]->resolved())->toBe($this->id.'\\Tag');
});
