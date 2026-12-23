<?php

namespace Laravel\Surveyor\Analyzer;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Casts\AsEnumArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Laravel\Surveyor\Analysis\Scope;
use Laravel\Surveyor\Analyzed\ClassLikeResult;
use Laravel\Surveyor\Analyzed\IgnoreMarker;
use Laravel\Surveyor\Analyzed\MethodResult;
use Laravel\Surveyor\Analyzed\PropertyResult;
use Laravel\Surveyor\Debug\Debug;
use Laravel\Surveyor\Reflector\Reflector;
use Laravel\Surveyor\Support\Markers;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

class ModelAnalyzer
{
    public function __construct(
        protected ColumnModelInspector $modelInspector,
        protected Reflector $reflector,
        protected Analyzer $analyzer,
        protected ArrayableResolver $arrayableResolver,
    ) {
        //
    }

    public function mergeIntoResult(string $model, ClassLikeResult $result, Scope $scope)
    {
        $this->reflector->setScope($scope);

        if (! (new ReflectionClass($model))->isInstantiable()) {
            return;
        }

        // Until the table says otherwise, there are columns nobody has seen.
        $result->flagUnknownColumns();

        $table = ModelTable::of($model);
        ['columns' => $columns, 'complete' => $complete] = ModelTable::describe($table);

        // Columns that came from the migrations change when those do, so they are read again each time.
        AnalyzedCache::dependsOnTable($scope->fullPath(), $table, ModelTable::columns($table) === [] ? null : ModelTable::hash($table));

        $this->addRelationCounts($model, $result, $scope);

        $complete = $complete && $columns !== [];
        $result->flagUnknownColumns(! $complete);

        if (! $complete) {
            $this->addCasts($model, array_column($columns, 'name'), $result, $scope);
        }

        $info = $this->modelInspector->inspectWithColumns($model, $columns);

        foreach ($info['attributes'] as $attribute) {
            // An annotation is a deliberate statement about the attribute, so it beats
            // anything we infer from the cast or the column. Its nullability is part of
            // that statement, so the column's nullability is not applied over it.
            $type = $this->annotatedType($result, $attribute['name']);

            if ($type === null) {
                $type = $this->resolveAttributeType($attribute, $model, $result);

                if (isset($attribute['nullable'])) {
                    $type = $type->nullable($attribute['nullable']);
                }
            }

            $result->addProperty(new PropertyResult(
                $attribute['name'],
                $type,
                modelAttribute: true,
                ignore: $this->inheritedMarker($model, $result, $attribute['name']),
                hidden: $attribute['hidden'],
                appended: $attribute['type'] !== null || $attribute['appended'],
            ));
            $scope->state()->properties()->addManually($attribute['name'], $this->valueInPhp($attribute, $type), 0, 0, 0, 0);
        }

        foreach ($info['relations'] as $relation) {
            $isCollection = in_array($relation['type'], [
                'HasMany',
                'HasManyThrough',
                'BelongsToMany',
                'MorphToMany',
                'MorphedByMany',
            ]);

            $related = $relation['type'] === 'MorphTo' ? $this->morphedModels($model, $relation['name']) : new ClassType($relation['related']);

            // A singular relation has nothing to return when the related
            // record is missing, whatever the foreign key says.
            $type = $isCollection ? Type::arrayShape(Type::int(), $related) : $related->nullable();

            $column = $result->property($relation['name']);
            $sharesName = $column !== null && $column->modelAttribute;

            $result->addProperty(new PropertyResult(
                $relation['name'],
                $type,
                modelRelation: true,
                ignore: $this->inheritedMarker($model, $result, $relation['name']),
                column: $sharesName ? $column : null,
            ));

            // Reading the property gives the column, and only JSON prefers the relation.
            if (! $sharesName) {
                $scope->state()->properties()->addManually($relation['name'], $type, 0, 0, 0, 0);
            }

            $relationType = new ClassType('Illuminate\\Database\\Eloquent\\Relations\\'.$relation['type']);
            $relationType->setGenericTypes([
                'TRelatedModel' => $related,
                'TDeclaringModel' => new ClassType($model),
            ]);

            $methodResult = new MethodResult(
                $relation['name'],
            );
            $methodResult->flagAsModelRelation();
            $methodResult->addReturnType($relationType, 0, declared: true);

            $result->addMethod($methodResult);
        }
    }

    /**
     * The columns that $withCount adds to every query, named the way the query
     * builder names them.
     *
     * @return list<string>
     */
    protected function relationCounts(string $model): array
    {
        $counted = (new ReflectionClass($model))->getDefaultProperties()['withCount'] ?? [];

        return array_map(function (string $relation) {
            $segments = explode(' ', $relation);

            return count($segments) === 3 && Str::lower($segments[1]) === 'as'
                ? $segments[2]
                : Str::snake(preg_replace('/[^[:alnum:][:space:]_]/u', '', "{$relation} count *"));
        }, array_values(array_filter($counted, is_string(...))));
    }

    /**
     * Every record has these, so they are attributes even though no column
     * holds them. What the model says about one itself beats the count.
     *
     * @param  class-string<Model>  $model
     */
    protected function addRelationCounts(string $model, ClassLikeResult $result, Scope $scope): void
    {
        $casts = (new $model)->getCasts();

        foreach ($this->relationCounts($model) as $name) {
            $type = $result->property($name)?->type
                ?? (isset($casts[$name]) ? $this->resolveCast($casts[$name]) : Type::int());

            $result->addProperty(new PropertyResult($name, $type, modelAttribute: true, ignore: $this->inheritedMarker($model, $result, $name)));
            $scope->state()->properties()->addManually($name, $type, 0, 0, 0, 0);
        }
    }

    /**
     * A cast names a column even when the table can't be read, but not whether
     * that column can be null.
     *
     * @param  class-string<Model>  $model
     * @param  list<string>  $known
     */
    protected function addCasts(string $model, array $known, ClassLikeResult $result, Scope $scope): void
    {
        $instance = new $model;
        $visible = $instance->getVisible();

        foreach ($instance->getCasts() as $name => $cast) {
            // Laravel casts the key by itself. Consumers take a known key to mean known columns.
            if ($name === $instance->getKeyName() || in_array($name, $known, true) || $result->property($name)?->modelAttribute) {
                continue;
            }

            $type = $this->annotatedType($result, $name) ?? $this->resolveCast($cast)->nullable();

            $result->addProperty(new PropertyResult(
                $name,
                $type,
                modelAttribute: true,
                ignore: $this->inheritedMarker($model, $result, $name),
                hidden: in_array($name, $instance->getHidden(), true) || ($visible !== [] && ! in_array($name, $visible, true)),
            ));
            $scope->state()->properties()->addManually($name, $this->valueInPhp(['cast' => $cast], $type), 0, 0, 0, 0);
        }
    }

    /**
     * Any model can sit behind a morphTo(), and without a record to look at
     * Laravel names the model itself. Only the docblock knows better.
     */
    protected function morphedModels(string $model, string $relation): TypeContract
    {
        $method = new ReflectionMethod($model, $relation);
        $documented = $this->reflector->documentedReturnType($method);
        $related = $documented instanceof ClassType ? array_values($documented->genericTypes())[0] ?? null : null;
        $models = $related instanceof UnionType ? $related->types : [$related];

        foreach ($models as $type) {
            if (! $type instanceof ClassType || ! is_subclass_of($type->resolved(), Model::class)) {
                return Type::mixed();
            }
        }

        return $related;
    }

    /**
     * Code that reads a date from a model gets an object, and only JSON gets a string.
     */
    protected function valueInPhp(array $attribute, TypeContract $type): TypeContract
    {
        if (! $type instanceof StringType || ! preg_match('/^(immutable_)?date(time)?(:|$)/', (string) ($attribute['cast'] ?? ''), $matches)) {
            return $type;
        }

        $date = $matches[1] === '' ? Date::now()::class : CarbonImmutable::class;

        return (new ClassType($date))->nullable($type->isNullable())->optional($type->isOptional());
    }

    /**
     * The array a model turns into: its visible columns and appended
     * attributes, plus whichever relations happen to be loaded.
     */
    public function serializedShape(string $model, bool $withRelations = true): ?ArrayType
    {
        if ((new ReflectionMethod($model, 'toArray'))->getDeclaringClass()->getName() !== Model::class) {
            return null;
        }

        $result = $this->analyzer->analyzeClass($model)->result();

        if (! $result instanceof ClassLikeResult) {
            return null;
        }

        $shape = [];

        foreach ($result->publicProperties() as $property) {
            if ($property->type === null) {
                continue;
            }

            if ($property->modelRelation && ! $withRelations) {
                $property = $property->column;
            }

            if ($property?->type === null) {
                continue;
            }

            if ($property->modelRelation) {
                $name = $model::$snakeAttributes ? Str::snake($property->name) : $property->name;
                $column = $shape[$name] ?? $property->column?->type;

                // A loaded relation takes the place of a column with the same name.
                $shape[$name] = $column !== null ? Type::either($column, $property->type->required()) : $property->type->optional();
            } elseif ($property->modelAttribute && ! $property->hidden) {
                $shape[$property->name] = $property->appended ? $property->type : $property->type->optional();
            }
        }

        return $shape === [] && ! $result->hasUnknownColumns()
            ? null
            : (new ArrayType($shape))->withUnknownKeys($result->hasUnknownColumns());
    }

    /**
     * What a model loaded with some columns lacks, and what it has that its table doesn't.
     *
     * @return array{missing: list<string>, extra: array<string, TypeContract>}
     */
    public function differences(ClassType $model): array
    {
        $columns = $model->columns();
        $extra = $relations = [];

        foreach ($model->assigned() as $name => $type) {
            if (method_exists($model->resolved(), $name)) {
                $relations[$model->resolved()::$snakeAttributes ? Str::snake($name) : $name] = $type;
            } else {
                $extra[$name] = $type;
            }
        }

        if ($columns === null && $relations === []) {
            return ['missing' => [], 'extra' => $extra];
        }

        try {
            $instance = new ($model->resolved());
            ['columns' => $table, 'complete' => $complete] = ModelTable::describe(ModelTable::of($model->resolved()));
        } catch (Throwable $e) {
            Debug::error($e, 'Reading the columns a query left out');

            return ['missing' => [], 'extra' => $extra];
        }

        // Nothing can be taken out of a type that allows any key.
        if (! $complete || $table === []) {
            return ['missing' => [], 'extra' => $extra];
        }

        $relations = array_diff_key($relations, array_flip($instance->getHidden()));
        $extra = [...$extra, ...$relations];

        // The model's own type has these relations whole.
        if ($columns === null) {
            return ['missing' => array_keys($relations), 'extra' => $extra];
        }

        $names = array_column($table, 'name');
        $sent = $instance->getVisible() === [] ? $names : array_intersect($names, $instance->getVisible());

        return [
            'missing' => array_values(array_unique([...array_diff($sent, $instance->getHidden(), $columns, array_keys($extra)), ...array_keys($relations)])),
            'extra' => [...array_fill_keys(array_diff($columns, $names), Type::mixed()), ...$extra],
        ];
    }

    /**
     * What a many-to-many relation adds to each related model, under the name
     * it goes by: `pivot`, unless the relation renames it.
     *
     * @param  class-string<Model>  $model
     */
    public function pivotShape(string $model, string $relation): ?ArrayType
    {
        try {
            $related = (new $model)->{$relation}();

            if (! $related instanceof BelongsToMany) {
                return null;
            }

            $accessor = $related->getPivotAccessor();
            $visible = $related->getRelated()->getVisible();

            if (in_array($accessor, $related->getRelated()->getHidden(), true) || ($visible !== [] && ! in_array($accessor, $visible, true))) {
                return null;
            }

            $columns = [
                $related->getForeignPivotKeyName(),
                $related->getRelatedPivotKeyName(),
                ...($related instanceof MorphToMany ? [$related->getMorphType()] : []),
                ...$related->getPivotColumns(),
            ];
            $class = $related->getPivotClass();
            $pivot = new $class;
            $schema = ModelTable::describe(['connection' => $related->getParent()->getConnectionName(), 'name' => $related->getTable()])['columns'];
        } catch (Throwable $e) {
            Debug::error($e, 'Reading the pivot of a relation');

            return null;
        }

        $known = in_array($class, [Pivot::class, MorphPivot::class], true) ? [] : $this->serializedShape($class, withRelations: false)->value ?? [];
        $types = array_column($schema, null, 'name');
        $shape = [];

        foreach (array_filter($columns, is_string(...)) as $column) {
            if (in_array($column, $pivot->getHidden(), true)) {
                continue;
            }

            $shape[$column] = $known[$column] ?? (isset($types[$column])
                ? $this->resolveNonCast($types[$column]['type'])->nullable($types[$column]['nullable'])
                : Type::mixed());
        }

        foreach ($pivot->getAppends() as $appended) {
            $shape[$appended] = $known[$appended] ?? Type::mixed();
        }

        return new ArrayType([$accessor => new ArrayType($shape)]);
    }

    /**
     * Attributes and relations are named by the model inspector, not by the
     * file, so a marker put on the accessor or the relation method has to be
     * carried across to the member it produces.
     */
    protected function inheritedMarker(string $model, ClassLikeResult $result, string $name): ?IgnoreMarker
    {
        if ($result->property($name)?->ignoreMarker() !== null) {
            return $result->property($name)->ignoreMarker();
        }

        $methods = [
            $name,
            Str::camel($name),
            'get'.Str::studly($name).'Attribute',
        ];

        foreach ($methods as $method) {
            if ($result->method($method)?->ignoreMarker() !== null) {
                return $result->method($method)->ignoreMarker();
            }
        }

        return $this->reflectedMarker($model, $name, $methods);
    }

    /**
     * The analyzed result only holds what the model's own file declares, so a
     * marker on a member reached through a trait or a parent class is only
     * visible through reflection.
     *
     * @param  list<string>  $methods
     */
    protected function reflectedMarker(string $model, string $name, array $methods): ?IgnoreMarker
    {
        try {
            $reflection = new ReflectionClass($model);
        } catch (Throwable) {
            return null;
        }

        foreach ($methods as $method) {
            if ($reflection->hasMethod($method)
                && $marker = Markers::fromReflection($reflection->getMethod($method))) {
                return $marker;
            }
        }

        return $reflection->hasProperty($name)
            ? Markers::fromReflection($reflection->getProperty($name))
            : null;
    }

    protected function annotatedType(ClassLikeResult $result, string $name): ?TypeContract
    {
        if (! $result->hasProperty($name)) {
            return null;
        }

        $property = $result->getProperty($name);

        // Eloquent's own protected properties ($casts, $fillable, ...) carry doc blocks
        // of their own and must never be mistaken for an attribute annotation.
        if (! $property->fromDocBlock || $property->visibility !== 'public') {
            return null;
        }

        return $property->type;
    }

    protected function resolveAttributeType(array $attribute, string $model, ClassLikeResult $result): TypeContract
    {
        if ($attribute['cast']) {
            if (in_array($attribute['cast'], ['accessor', 'attribute'])) {
                return $this->resolveAccessorType($attribute, $model, $result);
            }

            return $this->resolveCast($attribute['cast']);
        }

        return $this->resolveNonCast($attribute['type']);
    }

    protected function resolveNonCast(string $attributeType): TypeContract
    {
        $typeMapping = [
            [
                ['/^boolean(\\((0|1)\\))?/', 'bool', 'boolean'],
                Type::bool(),
            ],
            [
                [
                    '/^(big)?serial/',
                    '/^(small|big)?int(eger)?( unsigned)?$/',
                    // MySQL and SQLite have no boolean, so without a cast these come back as 0 and 1.
                    '/^tinyint(\\(\\d+\\))?( unsigned)?$/',
                    'real',
                    'money',
                    'double precision',
                    '/^(double|decimal|numeric)(\\(\\d+\\,\\d+\\))?/',
                    'int',
                    'integer',
                    'float',
                    'number',
                ],
                Type::int(),
            ],
            // 'Uint8Array' => ['bytea'],
            [
                [
                    'string',
                    'box',
                    'cidr',
                    'inet',
                    'line',
                    'lseg',
                    'path',
                    'time',
                    'uuid',
                    'year',
                    'point',
                    'circle',
                    'polygon',
                    'interval',
                    'datetime',
                    '/^json(b)?$/',
                    '/^date(time)?$/',
                    '/^macaddr(8)?$/',
                    '/^(long|medium)?text$/',
                    '/^(var)?char(acter)?( varying)??(\\(\\d+\\))?/',
                    '/^time(stamp)?(\\(\\d+\\))?( (with|without) time zone)?/',
                ],
                Type::string(),
            ],
        ];

        foreach ($typeMapping as $data) {
            foreach ($data[0] as $test) {
                if ($test === $attributeType) {
                    return $data[1];
                }

                // @phpstan-ignore-next-line
                if (str_contains($test, '/') && preg_match($test, $attributeType) === 1) {
                    return $data[1];
                }
            }
        }

        return Type::from($attributeType);
    }

    protected function resolveCast(string $cast): TypeContract
    {
        $result = match ($cast) {
            // These all decode JSON, which yields either a list or a keyed map. Picking one
            // is a guess that types half of all usage wrongly, so both are offered and the
            // consumer narrows. An annotation on the model beats this entirely.
            'array', 'encrypted:array',
            'json', 'json:unicode', 'encrypted:json',
            'collection', 'encrypted:collection' => Type::union(
                Type::arrayShape(Type::int(), Type::mixed()),
                Type::arrayShape(Type::mixed(), Type::mixed()),
            ),
            // Decoded without associative mode, so always an object.
            'object', 'encrypted:object' => Type::arrayShape(Type::mixed(), Type::mixed()),
            'timestamp', 'int', 'integer', 'float' => Type::int(),
            'attribute' => Type::mixed(),
            'encrypted' => Type::string(),
            'hashed', 'date', 'datetime', 'immutable_date', 'immutable_datetime',  'string' => Type::string(),
            'bool', 'boolean' => Type::bool(),
            default => null,
        };

        if ($result) {
            return $result;
        }

        if (str_starts_with($cast, 'decimal:')) {
            return Type::string();
        }

        if ($items = $this->resolveCollectionCast($cast)) {
            return $items;
        }

        if (class_exists($cast)) {
            return Type::from($this->resolveClassCast($cast));
        }

        return $this->resolveNonCast($cast);
    }

    /**
     * Laravel's own casts that hold a set of items, which AsEnumCollection::of()
     * and its like name after a colon.
     */
    protected function resolveCollectionCast(string $cast): ?TypeContract
    {
        [$class, $arguments] = [...explode(':', $cast, 2), ''];

        if (in_array($class, [AsEnumCollection::class, AsEnumArrayObject::class], true)) {
            return Type::arrayShape(Type::int(), enum_exists($arguments) ? new ClassType($arguments) : Type::mixed());
        }

        if (! in_array($class, [AsCollection::class, AsArrayObject::class, AsEncryptedCollection::class, AsEncryptedArrayObject::class], true)) {
            return null;
        }

        // AsCollection::of() puts the item's class after the collection's.
        $item = explode(',', $arguments)[1] ?? '';

        return Type::arrayShape(
            Type::union(Type::int(), Type::string()),
            class_exists($item) ? new ClassType($item) : Type::mixed(),
        );
    }

    protected function resolveClassCast(string $cast): TypeContract
    {
        $analyzed = $this->analyzer->analyzeClass($cast)->result();

        if ($analyzed === null) {
            return Type::string($cast);
        }

        if ($analyzed->implements(CastsAttributes::class) && $analyzed->hasMethod('get')) {
            return $analyzed->getMethod('get')->returnType();
        }

        if ($analyzed->implements(Arrayable::class) && $analyzed->hasMethod('toArray')) {
            return $analyzed->getMethod('toArray')->returnType();
        }

        return Type::string($cast);
    }

    protected function resolveAccessorType(array $attribute, string $model, ClassLikeResult $result): TypeContract
    {
        $accessor = $attribute['name'];

        $possibleMethods = [
            'get'.str($accessor)->studly().'Attribute',
            str($accessor)->camel()->toString(),
        ];

        $reflection = $this->reflector->reflectClass($model);

        foreach ($possibleMethods as $method) {
            if (! $reflection->hasMethod($method)) {
                continue;
            }

            // First try analyzed return types — these capture generic types set during AST analysis
            // (e.g. Attribute::make(get: fn(): string => ...) → Attribute<string>). An accessor the
            // model inherits from a trait or a parent class was analyzed in that file, not this one.
            $analyzedMethod = $result->getMethod($method)
                ?? $this->reflector->analyzedMethod($reflection->getMethod($method));

            if ($analyzedMethod !== null) {
                foreach ($analyzedMethod->returnTypes() as $analyzedReturnType) {
                    if ($extractedType = $this->extractAttributeGenericType($analyzedReturnType['type'])) {
                        return $this->arrayableResolver->resolve($extractedType) ?? $extractedType;
                    }
                }
            }

            // Fall back to reflector (PHPDoc @return Attribute<T> generics)
            $returnTypes = $this->reflector->methodReturnType($model, $method);

            if (! $returnTypes) {
                continue;
            }

            foreach ($returnTypes as $returnType) {
                $extractedType = $this->extractAttributeGenericType($returnType);

                if ($extractedType) {
                    return $this->arrayableResolver->resolve($extractedType) ?? $extractedType;
                }
            }

            return Type::union(...$returnTypes);
        }

        return Type::mixed();
    }

    protected function extractAttributeGenericType(TypeContract $type): ?TypeContract
    {
        if (! $type instanceof ClassType) {
            return null;
        }

        if ($type->resolved() !== Attribute::class) {
            return null;
        }

        $genericTypes = $type->genericTypes();

        if (empty($genericTypes)) {
            return null;
        }

        $getterType = reset($genericTypes);

        return $getterType ?: null;
    }
}
