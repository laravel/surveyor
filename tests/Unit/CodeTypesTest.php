<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Surveyor\Analyzer\AnalyzedCache;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Analyzer\ModelAnalyzer;

beforeEach(fn () => AnalyzedCache::clear());

it('types each side of a ternary by what is returned, not by what is tested', function () {
    expect(returnTypesOf('
        public bool $inStock = true;

        public ?string $shelf = null;

        public function shelfWhenInStock() { return $this->inStock ? $this->shelf : null; }

        public function tested(?string $title) { return $title ? $title : 5; }
    '))->toBe([
        'shelfWhenInStock' => '?string',
        'tested' => 'int|string',
    ]);
});

it('gives null when a nullsafe chain is skipped', function () {
    expect(returnTypesOf('
        public function method(?Stringable $title) { return $title?->toString(); }

        public function chain(?Stringable $title) { return $title?->trim()->toString(); }

        public function always(Stringable $title) { return $title->toString(); }
    ', 'use Illuminate\Support\Stringable;'))->toBe([
        'method' => '?string',
        'chain' => '?string',
        'always' => 'string',
    ]);
});

it('calls a method on every member of a union', function () {
    expect(returnTypesOf('
        public function either(Stringable|Fluent $value) { return $value->toArray(); }

        public function notNull(?Stringable $title) { return $title->length(); }
    ', "use Illuminate\Support\Fluent;\nuse Illuminate\Support\Stringable;"))->toMatchArray([
        'notNull' => 'int',
    ]);
});

it('reads optional and quoted keys in a docblock shape', function () {
    expect(returnTypesOf('
        /** @param array{id: int, title?: string} $book */
        public function shape(array $book) { return $book; }

        /** @param object{number: int, string?: string} $book */
        public function object(object $book) { return $book; }
    '))->toBe([
        'shape' => '{id: int, title?: string}',
        'object' => '{number: int, string?: string}',
    ]);
});

it('resolves phpstan type aliases and leaves unknown names open', function () {
    $path = createPhpFixture('namespace App;

/**
 * @phpstan-type BookRow array{id: int, title: string|null}
 */
class AliasedBookFixture
{
    /** @param list<BookRow> $books */
    public function rows(array $books) { return $books; }

    /** @param NoSuchName $value */
    public function unknown($value) { return $value; }
}');
    require_once $path;

    $result = app(Analyzer::class)->analyze($path)->result();

    expect(describeType($result->getMethod('rows')->returnType()))->toBe('array<int, {id: int, title: ?string}>');
    expect(describeType($result->getMethod('unknown')->returnType()))->toBe('mixed');
});

it('reads enum cases and the values they hold', function () {
    expect(returnTypesOf('
        public function instance() { return SortDirection::Ascending; }

        public function name() { return SortDirection::Ascending->name; }
    ', 'use SortDirection;'))->toBe([
        'instance' => 'SortDirection',
        'name' => 'string',
    ]);
})->skip(! enum_exists('SortDirection'), 'SortDirection comes with PHP 8.6.');

it('runs callbacks held in a variable', function () {
    expect(returnTypesOf('
        public function mapped() {
            $label = fn (int $id) => "Book {$id}";
            return collect([1, 2])->map($label);
        }
    '))->toBe([
        'mapped' => 'Collection<int, string>',
    ]);
});

it('tells a relation from the models it loads', function () {
    expect(returnTypesOf('
        public function relation(User $user) { return $user->posts(); }

        public function loaded(User $user) { return $user->posts; }

        public function queried(User $user) { return $user->posts()->where("title", "Dune")->first(); }
    ', 'use App\Models\User;'))->toMatchArray([
        'loaded' => 'Collection<int, Post>',
        'queried' => '?Post',
    ]);
});

it('hands code a date object where JSON gets a string', function () {
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->timestamp('email_verified_at')->nullable();
    });

    expect(returnTypesOf('
        public function date(User $user) { return $user->email_verified_at; }
    ', 'use App\Models\User;'))->toBe(['date' => '?Carbon']);

    expect(describeType(app(ModelAnalyzer::class)->serializedShape(User::class)->value['email_verified_at']))->toBe('?string');
});

it('leaves out a resource key that may hold a MissingValue', function () {
    expect(returnTypesOf('
        public function toRow(bool $hidden, int $price) {
            return ["price" => $hidden ? new MissingValue : $price];
        }
    ', 'use Illuminate\Http\Resources\MissingValue;'))->toBe(['toRow' => '{price?: int} or []']);
});

it('sends null as an empty object', function () {
    $path = createPhpFixture('namespace App;

class NullJsonFixture
{
    public function destroy() { return response()->json(null, 202); }
}');

    $type = app(Analyzer::class)->analyze($path)->result()->getMethod('destroy')->returnType();

    expect($type->status)->toBe(202);
    expect(describeType($type->data))->toBe('array');
});

it('keeps a value unknown when only its fallback is known', function () {
    expect(returnTypesOf('
        public function first(Request $request) { return collect($request->input("names") ?? [])->first(); }
    ', 'use Illuminate\Http\Request;'))->toBe(['first' => 'mixed']);
});

it('says an array may be empty when every key is optional', function () {
    expect(returnTypesOf('
        public function filters(bool $sold, int $price) {
            return [...$sold ? ["sold" => true] : [], ...$price ? ["price" => $price] : []];
        }

        public function some(int $id, int $price) {
            return ["id" => $id, ...$price ? ["price" => $price] : []];
        }
    '))->toBe([
        'filters' => '{sold?: bool, price?: int} or []',
        'some' => '{id: int, price?: int}',
    ]);
});

it('reads the keys and calls behind a tested value', function () {
    expect(returnTypesOf('
        public function label(?Stringable $title) { return $title && $title->isNotEmpty() ? $title->toString() : null; }
    ', 'use Illuminate\Support\Stringable;'))->toBe(['label' => '?string']);
});

it('reads @method tags on a class and its traits', function () {
    $path = createPhpFixture('namespace App;

/**
 * @method static \Illuminate\Support\Stringable tagged(string $name)
 */
trait TaggedFixtureTrait {}

class TaggedFixture
{
    use TaggedFixtureTrait;

    public static function __callStatic($name, $arguments) { return $arguments; }

    public function call() { return static::tagged("Dune")->length(); }
}');
    require_once $path;

    $result = app(Analyzer::class)->analyze($path)->result();

    expect(describeType($result->getMethod('call')->returnType()))->toBe('int');
});

it('leaves relations out of attributesToArray, and lets one share the name of a column', function () {
    Schema::create('shelves', function (Blueprint $table) {
        $table->id();
        $table->string('owner');
    });

    $path = createPhpFixture('namespace App\Models;

class ShelfFixture extends \Illuminate\Database\Eloquent\Model
{
    protected $table = "shelves";

    public function owner(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(User::class); }
}');
    require_once $path;

    expect(returnTypesOf('
        public function attributes(ShelfFixture $shelf) { return $shelf->attributesToArray(); }

        public function all(ShelfFixture $shelf) { return $shelf->toArray(); }
    ', 'use App\Models\ShelfFixture;'))->toBe([
        'attributes' => '{id: int, owner: string}',
        'all' => '{id: int, owner: ?User|string}',
    ]);
});
