<?php

use Laravel\Surveyor\Analysis\EntityType;
use Laravel\Surveyor\Parser\Outline;

$code = <<<'PHP'
<?php

namespace App\Library;

use App\Models\{Author, Book as Novel};

/** @template TBook */
final readonly class Shelf
{
    public const KIND = Novel::class;

    /** @return list<Novel> */
    public function books(string $sort = 'title'): array
    {
        $label = "{$sort} and ${sort}";

        return array_map(function ($book) { return new class {}; }, []);
    }

    public function owner(): Author { return new Author; }
}
PHP;

it('keeps the imports and the class of a file', function () use ($code) {
    $outline = Outline::of($code);

    expect($outline->className)->toBe('Shelf')
        ->and($outline->entityType)->toBe(EntityType::CLASS_TYPE)
        ->and($outline->imports)->toEndWith('use App\Models\{Author, Book as Novel};');
});

it('has the same hash when only a body changes', function () use ($code) {
    expect(Outline::of(str_replace('return new Author;', '$author = new Author; return $author;', $code))->hash)
        ->toBe(Outline::of($code)->hash);
});

it('has another hash when a declaration changes', function (string $from, string $to) use ($code) {
    expect(Outline::of(str_replace($from, $to, $code))->hash)->not->toBe(Outline::of($code)->hash);
})->with([
    'return type' => ['owner(): Author', 'owner(): ?Author'],
    'docblock' => ['list<Novel>', 'list<Author>'],
    'import' => ['Book as Novel', 'Magazine as Novel'],
    'constant' => ['Novel::class', 'Author::class'],
]);

it('leaves files that are more than one class to the analysis', function (string $code) {
    expect(Outline::of("<?php\n".$code))->toBeNull();
})->with([
    'two classes' => 'class A {} class B {}',
    'an enum' => 'enum Genre { case Poetry; }',
    'a function first' => 'function shelve() {} class A {}',
    'a condition first' => 'if (! defined("X")) { return; } class A {}',
    'no class' => 'return [];',
]);
