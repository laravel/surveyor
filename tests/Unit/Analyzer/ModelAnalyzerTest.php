<?php

use App\Models\Annotation;
use App\Models\Note;
use App\Models\Post;
use App\Models\User;
use App\Support\Dimensions;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\ModelInspector;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Surveyor\Analysis\EntityType;
use Laravel\Surveyor\Analyzer\AnalyzedCache;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Analyzer\ModelAnalyzer;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\IntType;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\UnionType;

uses()->group('integration');

beforeEach(function () {
    AnalyzedCache::clear();
});

afterEach(function () {
    AnalyzedCache::clear();
});

describe('ModelAnalyzer relations', function () {
    it('detects notifications relationship from Notifiable trait', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        expect($result->hasMethod('notifications'))->toBeTrue();

        $notificationsMethod = $result->getMethod('notifications');
        expect($notificationsMethod->isModelRelation())->toBeTrue();
    });

    it('detects posts relationship defined directly on User model', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        expect($result->hasMethod('posts'))->toBeTrue();

        $postsMethod = $result->getMethod('posts');
        expect($postsMethod->isModelRelation())->toBeTrue();
    });

    it('detects belongsTo relationship on Post model', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(Post::class)->result();

        expect($result->hasMethod('user'))->toBeTrue();

        $userMethod = $result->getMethod('user');
        expect($userMethod->isModelRelation())->toBeTrue();
    });

    it('adds relation properties to the ClassLikeResult', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        expect($result->hasProperty('posts'))->toBeTrue();

        $postsProperty = $result->getProperty('posts');
        expect($postsProperty->modelRelation)->toBeTrue();
    });

    it('types a singular relation as nullable', function () {
        $result = app(Analyzer::class)->analyzeClass(Post::class)->result();

        expect($result->hasProperty('user'))->toBeTrue();

        // The related record may not exist, so reading the relation can give
        // back null no matter what the foreign key allows.
        expect($result->getProperty('user')->type->isNullable())->toBeTrue();
    });

    it('does not type a collection relation as nullable', function () {
        $result = app(Analyzer::class)->analyzeClass(User::class)->result();

        expect($result->hasProperty('posts'))->toBeTrue();
        expect($result->getProperty('posts')->type->isNullable())->toBeFalse();
    });

    it('correctly identifies collection relations vs singular relations', function () {
        $analyzer = app(Analyzer::class);

        $userResult = $analyzer->analyzeClass(User::class)->result();
        $postResult = $analyzer->analyzeClass(Post::class)->result();

        // posts on User should be a collection (HasMany)
        $postsProperty = $userResult->getProperty('posts');
        expect($postsProperty->modelRelation)->toBeTrue();

        // user on Post should be singular (BelongsTo)
        $userProperty = $postResult->getProperty('user');
        expect($userProperty->modelRelation)->toBeTrue();
    });

    it('preserves generic type info on relation methods', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        $postsMethod = $result->getMethod('posts');
        $returnType = $postsMethod->returnType();

        expect($returnType)->toBeInstanceOf(ClassType::class);

        $genericTypes = $returnType->genericTypes();
        expect($genericTypes)->toHaveKey('TRelatedModel');
        expect($genericTypes['TRelatedModel'])->toBeInstanceOf(ClassType::class);
        expect($genericTypes['TRelatedModel']->value)->toBe(Post::class);
    });
});

describe('ModelAnalyzer attributes', function () {
    it('detects model attributes from database columns when connected', function () {
        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        $attributeNames = $info['attributes']->pluck('name')->toArray();

        if (! in_array('id', $attributeNames)) {
            $this->markTestSkipped('Database tables not set up - skipping attribute tests');
        }

        expect($attributeNames)->toContain('id');
        expect($attributeNames)->toContain('name');
        expect($attributeNames)->toContain('email');
    });

    it('adds database attributes as model attribute properties', function () {
        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        $attributes = $info['attributes']->keyBy('name');

        if (! $attributes->has('id')) {
            $this->markTestSkipped('Database tables not set up - skipping attribute tests');
        }

        expect($attributes->has('id'))->toBeTrue();
        expect($attributes->has('name'))->toBeTrue();
    });
});

describe('ModelAnalyzer computed attributes', function () {
    it('extracts type from Attribute<string> PHPDoc', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        $attributes = $info['attributes']->keyBy('name');

        if (! $attributes->has('formatted_name')) {
            $this->markTestSkipped('Model does not have formatted_name computed attribute');
        }

        expect($result->hasProperty('formatted_name'))->toBeTrue();

        $property = $result->getProperty('formatted_name');
        expect($property->type->id())->toBe('string');
    });

    it('extracts union type from Attribute<int|null> PHPDoc', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        $attributes = $info['attributes']->keyBy('name');

        if (! $attributes->has('age_in_months')) {
            $this->markTestSkipped('Model does not have age_in_months computed attribute');
        }

        expect($result->hasProperty('age_in_months'))->toBeTrue();

        $property = $result->getProperty('age_in_months');
        expect($property->type->id())->toBe('int');
        expect($property->type->isNullable())->toBeTrue();
    });

    it('extracts type from getter closure return type hint when no PHPDoc', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        $attributes = $info['attributes']->keyBy('name');

        if (! $attributes->has('without_doc_block')) {
            $this->markTestSkipped('Model does not have without_doc_block computed attribute');
        }

        expect($result->hasProperty('without_doc_block'))->toBeTrue();

        $property = $result->getProperty('without_doc_block');
        // Closure has fn (): string => ... so we should extract string, not Attribute
        expect($property->type->id())->toBe('string');
    });

    it('extracts int type from getter closure return type hint when no PHPDoc', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        $attributes = $info['attributes']->keyBy('name');

        if (! $attributes->has('money_in_cents')) {
            $this->markTestSkipped('Model does not have money_in_cents computed attribute');
        }

        expect($result->hasProperty('money_in_cents'))->toBeTrue();

        $property = $result->getProperty('money_in_cents');
        // Closure has fn (): int => ... so we should extract int
        expect($property->type->id())->toBe('int');
    });

    it('resolves DTO toArray() shape when getter returns an Arrayable DTO', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        $attributes = $info['attributes']->keyBy('name');

        if (! $attributes->has('money')) {
            $this->markTestSkipped('Model does not have money computed attribute');
        }

        expect($result->hasProperty('money'))->toBeTrue();

        $property = $result->getProperty('money');

        // MoneyDTO implements Arrayable, so Surveyor should resolve toArray() shape
        expect($property->type)->toBeInstanceOf(ArrayType::class);
        expect($property->type->keys())->toContain('amount');
        expect($property->type->keys())->toContain('currency');
        expect($property->type->keys())->toContain('currency_amount');
    });

    it('extracts the getter type from Attribute::get()', function () {
        $result = app(Analyzer::class)->analyzeClass(User::class)->result();

        expect($result->hasProperty('attribute_via_static_get'))->toBeTrue();
        expect($result->getProperty('attribute_via_static_get')->type->id())->toBe('string');
    });

    it('extracts the getter type from a new Attribute() constructor call', function () {
        $result = app(Analyzer::class)->analyzeClass(User::class)->result();

        expect($result->hasProperty('attribute_via_constructor'))->toBeTrue();
        expect($result->getProperty('attribute_via_constructor')->type->id())->toBe('string');
    });

    it('resolves an Arrayable DTO through Attribute::get()', function () {
        $result = app(Analyzer::class)->analyzeClass(User::class)->result();

        $property = $result->getProperty('money_via_static_get');

        expect($property->type)->toBeInstanceOf(ArrayType::class);
        expect($property->type->keys())->toContain('amount', 'currency', 'currency_amount');
    });

    it('resolves an Arrayable DTO through a new Attribute() constructor call', function () {
        $result = app(Analyzer::class)->analyzeClass(User::class)->result();

        $property = $result->getProperty('money_via_constructor');

        expect($property->type)->toBeInstanceOf(ArrayType::class);
        expect($property->type->keys())->toContain('amount', 'currency', 'currency_amount');
    });

    it('does not treat the argument to Attribute::set() as a getter', function () {
        $result = app(Analyzer::class)->analyzeClass(User::class)->result();

        // The setter says string, but nothing describes what reading it gives
        // back, so the getter type must not be taken from it.
        if ($result->hasProperty('attribute_with_setter_only')) {
            expect($result->getProperty('attribute_with_setter_only')->type->id())->not->toBe('string');
        }
    });

    it('extracts type from regular closure return type hint when no PHPDoc', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        if (! $info['attributes']->keyBy('name')->has('without_doc_block_closure')) {
            $this->markTestSkipped('Model does not have without_doc_block_closure computed attribute');
        }

        $property = $result->getProperty('without_doc_block_closure');
        expect($property->type->id())->toBe('string');
    });

    it('resolves DTO toArray() shape when getter is a regular closure returning an Arrayable DTO', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        if (! $info['attributes']->keyBy('name')->has('money_closure')) {
            $this->markTestSkipped('Model does not have money_closure computed attribute');
        }

        $property = $result->getProperty('money_closure');
        expect($property->type)->toBeInstanceOf(ArrayType::class);
        expect($property->type->keys())->toContain('amount');
        expect($property->type->keys())->toContain('currency');
        expect($property->type->keys())->toContain('currency_amount');
    });

    it('infers DTO type from untyped arrow function body', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        if (! $info['attributes']->keyBy('name')->has('money')) {
            $this->markTestSkipped('Model does not have money computed attribute');
        }

        $property = $result->getProperty('money');
        expect($property->type)->toBeInstanceOf(ArrayType::class);
        expect($property->type->keys())->toContain('amount');
        expect($property->type->keys())->toContain('currency');
        expect($property->type->keys())->toContain('currency_amount');
    });

    it('infers DTO type from untyped regular closure body', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        if (! $info['attributes']->keyBy('name')->has('money_closure_untyped')) {
            $this->markTestSkipped('Model does not have money_closure_untyped computed attribute');
        }

        $property = $result->getProperty('money_closure_untyped');
        expect($property->type)->toBeInstanceOf(ArrayType::class);
        expect($property->type->keys())->toContain('amount');
        expect($property->type->keys())->toContain('currency');
        expect($property->type->keys())->toContain('currency_amount');
    });

    it('resolves DTO field types within the toArray() shape', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        $attributes = $info['attributes']->keyBy('name');

        if (! $attributes->has('money')) {
            $this->markTestSkipped('Model does not have money computed attribute');
        }

        $property = $result->getProperty('money');
        $arrayType = $property->type;

        expect($arrayType)->toBeInstanceOf(ArrayType::class);

        expect($arrayType->value['amount']->id())->toBe('int');
        expect($arrayType->value['currency']->id())->toBe('string');
        // currency_amount is a concatenation of currency and amount — resolves to string
        expect($arrayType->value['currency_amount']->id())->toBe('string');
    });

    it('resolves jsonSerialize() shape when getter returns a JsonSerializable DTO', function () {
        $analyzer = app(Analyzer::class);
        $result = $analyzer->analyzeClass(User::class)->result();

        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        if (! $info['attributes']->keyBy('name')->has('price')) {
            $this->markTestSkipped('Model does not have price computed attribute');
        }

        $property = $result->getProperty('price');
        expect($property->type)->toBeInstanceOf(ArrayType::class);
        expect($property->type->keys())->toContain('amount');
        expect($property->type->keys())->toContain('currency');
        expect($property->type->keys())->toContain('currency_amount');
        expect($property->type->value['amount']->id())->toBe('int');
        expect($property->type->value['currency']->id())->toBe('string');
        expect($property->type->value['currency_amount']->id())->toBe('string');
    });
});

describe('ModelAnalyzer inherited accessors', function () {
    beforeEach(function () {
        Schema::create('notes', function (Blueprint $table) {
            $table->id();
        });
    });

    afterEach(function () {
        Schema::dropIfExists('notes');
    });

    it('extracts the getter type of an accessor written in a trait', function () {
        $result = app(Analyzer::class)->analyzeClass(Note::class)->result();

        expect($result->getProperty('trait_public')->type)->toBeInstanceOf(StringType::class);
    });

    it('resolves a trait accessor\'s class against the trait\'s own imports', function () {
        $result = app(Analyzer::class)->analyzeClass(Note::class)->result();
        $type = $result->getProperty('trait_dimensions')->type;

        expect($type)->toBeInstanceOf(ClassType::class);
        expect($type->resolved())->toBe(Dimensions::class);
    });

    it('extracts the getter type of an accessor written in a parent class', function () {
        $result = app(Analyzer::class)->analyzeClass(Note::class)->result();

        expect($result->getProperty('parent_public')->type)->toBeInstanceOf(StringType::class);
    });
});

describe('ModelInspector integration', function () {
    it('returns all relations from ModelInspector', function () {
        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        $relationNames = $info['relations']->pluck('name')->toArray();

        expect($relationNames)->toContain('notifications');
        expect($relationNames)->toContain('posts');
    });

    it('returns correct relation types', function () {
        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        $relations = $info['relations']->keyBy('name');

        expect($relations->get('posts')['type'])->toBe('HasMany');
        expect($relations->get('notifications')['type'])->toBe('MorphMany');
    });

    it('returns correct related models', function () {
        $inspector = app(ModelInspector::class);
        $info = $inspector->inspect(User::class);

        $relations = $info['relations']->keyBy('name');

        expect($relations->get('posts')['related'])->toBe(Post::class);
    });
});

describe('ModelAnalyzer resolveCast', function () {
    $resolve = function (string $cast) {
        $analyzer = app(ModelAnalyzer::class);
        $method = (new ReflectionClass($analyzer))->getMethod('resolveCast');

        return $method->invoke($analyzer, $cast);
    };

    it('offers both a list and a keyed map for JSON decoding casts', function (string $cast) use ($resolve) {
        $result = $resolve($cast);

        expect($result)->toBeInstanceOf(UnionType::class);
        expect($result->types)->toHaveCount(2);

        // A list, keyed by int...
        expect($result->types[0])->toBeInstanceOf(ArrayShapeType::class);
        expect($result->types[0]->keyType)->toBeInstanceOf(IntType::class);
        expect($result->types[0]->valueType)->toBeInstanceOf(MixedType::class);

        // ...or a map, keyed by anything.
        expect($result->types[1])->toBeInstanceOf(ArrayShapeType::class);
        expect($result->types[1]->keyType)->toBeInstanceOf(MixedType::class);
        expect($result->types[1]->valueType)->toBeInstanceOf(MixedType::class);
    })->with([
        'array',
        'encrypted:array',
        'json',
        'json:unicode',
        'encrypted:json',
        'collection',
        'encrypted:collection',
    ]);

    it('resolves object casts to a keyed map only', function (string $cast) use ($resolve) {
        $result = $resolve($cast);

        expect($result)->toBeInstanceOf(ArrayShapeType::class);
        expect($result->keyType)->toBeInstanceOf(MixedType::class);
        expect($result->valueType)->toBeInstanceOf(MixedType::class);
    })->with(['object', 'encrypted:object']);
});

describe('ModelAnalyzer attribute annotations', function () {
    beforeEach(function () {
        Schema::create('annotations', function (Blueprint $table) {
            $table->id();
            $table->json('languages');
            $table->json('scores');
            $table->json('meta')->nullable();
        });
    });

    afterEach(function () {
        Schema::drop('annotations');
    });

    it('keeps an annotated type instead of the one inferred from the cast', function () {
        $result = app(Analyzer::class)->analyzeClass(Annotation::class)->result();

        $languages = $result->getProperty('languages')->type;

        expect($languages)->toBeInstanceOf(ArrayShapeType::class);
        expect($languages->keyType)->toBeInstanceOf(IntType::class);
        expect($languages->valueType)->toBeInstanceOf(StringType::class);

        $scores = $result->getProperty('scores')->type;

        expect($scores)->toBeInstanceOf(ArrayShapeType::class);
        expect($scores->keyType)->toBeInstanceOf(StringType::class);
        expect($scores->valueType)->toBeInstanceOf(IntType::class);
    });

    it('still flags an annotated attribute as a model attribute', function () {
        $result = app(Analyzer::class)->analyzeClass(Annotation::class)->result();

        expect($result->getProperty('languages')->modelAttribute)->toBeTrue();
    });

    it('falls back to the cast when there is no annotation', function () {
        $result = app(Analyzer::class)->analyzeClass(Annotation::class)->result();

        expect($result->getProperty('meta')->type)->toBeInstanceOf(UnionType::class);
    });
});

it('types the casts Laravel names with arguments', function (string $cast, string $keyClass, string $valueId) {
    $resolve = new ReflectionMethod(ModelAnalyzer::class, 'resolveCast');
    $type = $resolve->invoke(app(ModelAnalyzer::class), $cast);

    expect($type)->toBeInstanceOf(ArrayShapeType::class);
    expect($type->keyType)->toBeInstanceOf($keyClass);
    expect($type->valueType->id())->toBe($valueId);
})->with([
    'enum collection' => [AsEnumCollection::of(EntityType::class), IntType::class, EntityType::class],
    'collection' => [AsCollection::class, UnionType::class, 'mixed'],
]);

it('types a decimal and an encrypted cast as the strings they are', function (string $cast) {
    $resolve = new ReflectionMethod(ModelAnalyzer::class, 'resolveCast');

    expect($resolve->invoke(app(ModelAnalyzer::class), $cast))->toBeInstanceOf(StringType::class);
})->with(['decimal:2', 'encrypted']);
