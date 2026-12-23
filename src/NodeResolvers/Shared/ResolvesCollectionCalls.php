<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Laravel\Surveyor\Support\Iterables;
use Laravel\Surveyor\Support\Paginators;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\IntType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;
use ReflectionMethod;

/**
 * Collection methods whose docblocks lean on the type of a callback, or don't
 * say what happens to the keys. Keys decide whether JSON gets a list or an
 * object, so a wrong one is a wrong type.
 */
trait ResolvesCollectionCalls
{
    use LoadsRelations, ResolvesArraySubsets, ResolvesClosureReturnTypes;

    protected function resolveCollectionCall(ClassType $collection, string $method, Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node): ?TypeContract
    {
        if ($node->isFirstClassCallable() || ! Iterables::isCollection($collection) || ! $this->isFrameworkMethod($collection, $method)) {
            return null;
        }

        [$key, $value] = Iterables::parts($collection);
        $args = $node->getArgs();

        if ($contents = $this->knownContents($collection, $method, $args)) {
            return $contents;
        }

        if ($this->loadsRelations($method)) {
            return $this->withLoadedRelations($collection, $method, $node, $collection);
        }

        $first = $args[0]->value ?? null;
        $callback = fn (TypeContract ...$with) => $first === null ? null : $this->resolveClosureReturnType($first, $with);

        return match ($method) {
            'mapInto' => $this->collectionOf($collection, $key, $this->instanceNamedBy($first)),
            'mapWithKeys' => $this->collectionFromParts($collection, $callback($value, $key), $key),
            'transform' => $this->collectionOf($collection, $key, $callback($value, $key) ?? Type::mixed()),
            'map', 'flatMap' => $this->resultWithCallback($collection, $method, $key, $value, fn () => $callback($value, $key)),
            'max', 'min', 'sum', 'avg', 'average' => $this->resultWithCallback($collection, $method, $key, $value, fn () => match (true) {
                $first === null => $value,
                $first instanceof Node\Scalar\String_ => $this->pluckedFrom($value, $first),
                default => $callback($value, $key),
            }),
            'filter' => $this->collectionOf($collection, Iterables::withGaps($key), $args === [] ? Type::withoutNull($value) ?? Type::never() : $value),
            'whereNotNull' => $this->collectionOf($collection, Iterables::withGaps($key), $args === [] ? Type::withoutNull($value) ?? Type::never() : $value),
            'reject', 'where', 'whereIn', 'whereNotIn', 'whereNull', 'whereStrict', 'whereBetween', 'whereInstanceOf',
            'unique', 'uniqueStrict', 'duplicates', 'diff', 'diffUsing', 'diffKeys', 'intersect', 'intersectByKeys',
            'skip', 'skipUntil', 'skipWhile', 'slice', 'forPage', 'nth', 'forget', 'except', 'only',
            'sort', 'sortBy', 'sortByDesc', 'sortDesc', 'reverse', 'shuffle' => $this->rearranged($collection, $method, $key, $value),
            'take', 'takeUntil', 'takeWhile' => $this->collectionOf($collection, $first instanceof Node\Expr\UnaryMinus ? Iterables::withGaps($key) : $key, $value),
            'keyBy' => $this->collectionOf($collection, Iterables::anyKey(), $value),
            'groupBy' => (new ClassType($collection->resolved()))->setGenericTypes([
                Iterables::anyKey(),
                $this->collectionOf($collection, isset($args[1]) ? Iterables::withGaps($key) : Type::int(), $value),
            ]),
            'partition' => Type::array(array_fill(0, 2, $this->collectionOf($collection, Iterables::withGaps($key), $value))),
            'chunk' => $this->supportCollection(Type::int(), $this->collectionOf($collection, isset($args[1]) ? Type::int() : Iterables::withGaps($key), $value)),
            'pluck' => $this->plucked($value, $args),
            'values' => $this->collectionOf($collection, Type::int(), $value),
            'keys' => $this->supportCollection(Type::int(), $key),
            'toBase', 'collect' => $this->supportCollection($key, $value),
            'push', 'add', 'prepend' => count($args) === 1
                ? $this->collectionOf($collection, $key, Type::either($value, Iterables::widen($this->from($first) ?? Type::mixed())))
                : null,
            'concat', 'merge', 'union' => $this->joined($collection, $method, $key, $value, $first),
            'all' => Type::arrayShape($key, $value),
            'toArray' => Type::arrayShape($key, $value),
            'first', 'last' => $this->orDefault($value, $args[1]->value ?? null),
            'firstWhere', 'pop', 'shift' => $args === [] || $method === 'firstWhere' ? $value->nullable() : null,
            'get' => $this->orDefault($value, $args[1]->value ?? null),
            'firstOrFail', 'sole' => $value,
            'count' => Type::int(),
            'tap', 'each', 'loadMorph' => $collection,
            default => null,
        };
    }

    /**
     * Collection methods whose answer depends only on what the callback gives for one item.
     *
     * @param  Closure(): ?TypeContract  $returned
     */
    protected function resultWithCallback(ClassType $collection, string $method, TypeContract $key, TypeContract $value, Closure $returned): ?TypeContract
    {
        return match ($method) {
            'map' => $this->collectionOf($collection, $key, $returned() ?? Type::mixed()),
            'flatMap' => $this->flattenedCollection($collection, $returned(), $key),
            'max', 'min' => Iterables::widen($returned() ?? Type::mixed())->nullable(),
            'sum' => Type::is($sum = $returned() ?? Type::mixed(), IntType::class) ? Type::int() : Type::union(Type::int(), Type::float()),
            'avg', 'average' => Type::union(Type::int(), Type::float())->nullable(),
            'contains', 'doesntContain', 'every', 'some' => Type::bool(),
            'each' => $collection,
            'first' => $value->nullable(),
            'keyBy' => $this->collectionOf($collection, Iterables::anyKey(), $value),
            'groupBy' => (new ClassType($collection->resolved()))->setGenericTypes([Iterables::anyKey(), $this->collectionOf($collection, Type::int(), $value)]),
            'partition' => Type::array(array_fill(0, 2, $this->collectionOf($collection, Iterables::withGaps($key), $value))),
            'takeUntil', 'takeWhile' => $this->collectionOf($collection, $key, $value),
            'filter', 'reject', 'skipUntil', 'skipWhile', 'sortBy', 'sortByDesc', 'unique' => $this->rearranged($collection, $method, $key, $value),
            default => null,
        };
    }

    /**
     * @param  array<Node\Arg>  $args
     */
    protected function plucked(TypeContract $from, array $args): ClassType
    {
        $key = isset($args[1]) ? $this->pluckedFrom($from, $args[1]->value) : null;

        return $this->supportCollection(match (true) {
            $key === null => Type::int(),
            Type::is($key, StringType::class) && ! $key->isNullable() => Type::string(),
            default => Iterables::anyKey(),
        }, $this->pluckedFrom($from, $args[0]->value ?? null));
    }

    /**
     * A query's own docblock leaves the plucked values as mixed, while the
     * column says what they are.
     */
    protected function resolveQueryCall(ClassType $query, string $method, Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node): ?TypeContract
    {
        if ($method !== 'pluck' || $node->isFirstClassCallable()) {
            return null;
        }

        $class = $query->resolved();
        $model = match (true) {
            is_subclass_of($class, Model::class) => $node instanceof Node\Expr\StaticCall ? $query : null,
            is_a($class, Builder::class, true), is_a($class, Relation::class, true) => array_values($query->genericTypes())[0] ?? null,
            default => null,
        };

        return $model instanceof ClassType && is_subclass_of($model->resolved(), Model::class) ? $this->plucked($model, $node->getArgs()) : null;
    }

    protected function resolvePaginatorCall(ClassType $paginator, string $method, Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node): ?TypeContract
    {
        $args = $node->isFirstClassCallable() ? [] : $node->getArgs();
        $item = Paginators::item($paginator);

        return match ($method) {
            'through' => $args === [] ? null : (new ClassType($paginator->value))->setGenericTypes([
                Type::int(),
                $this->resolveClosureReturnType($args[0]->value, [$item, Type::int()]) ?? Type::mixed(),
            ]),
            'items' => Type::arrayShape(Type::int(), $item),
            // These change where the links point, not what is in the page.
            'withQueryString', 'appends', 'withPath', 'setPath', 'fragment', 'onEachSide' => $paginator,
            default => null,
        };
    }

    /**
     * transform() and through() change the object they are called on, so a
     * variable holding it, or the paginator around it, has new contents too.
     */
    protected function rememberInPlaceChange(ClassType $var, string $method, TypeContract $result, Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node): void
    {
        if (! $result instanceof ClassType || ! ($method === 'transform' ? Iterables::isCollection($var) : $method === 'through' && Paginators::isPaginator($var))) {
            return;
        }

        $holder = $node->var;

        if ($holder instanceof Node\Expr\MethodCall && $holder->name instanceof Node\Identifier && $holder->name->name === 'getCollection') {
            $holder = $holder->var;
            $paginator = $this->from($holder);

            if (! Paginators::isPaginator($paginator)) {
                return;
            }

            $result = (new ClassType($paginator->value))->setGenericTypes([Type::int(), Iterables::parts($result)[1]]);
        }

        if ($holder instanceof Node\Expr\Variable && is_string($holder->name) && $holder->name !== 'this') {
            $this->scope->state()->add($holder, $result);
        }
    }

    /**
     * Calls that leave the keys of a collection just as knowable as before.
     *
     * @param  array<Node\Arg>  $args
     */
    protected function knownContents(ClassType $collection, string $method, array $args): ?TypeContract
    {
        $contents = $collection->contents();

        if ($contents === null) {
            return null;
        }

        if ($method === 'all' || $method === 'toArray') {
            return $contents;
        }

        if (! in_array($method, ['only', 'except'], true) || null === $keys = $this->requestedKeys($args)) {
            return null;
        }

        $kept = $method === 'only'
            ? $this->subsetOf($contents, $keys)
            : (new ArrayType(array_diff_key($contents->value, array_flip($keys))))->withUnknownKeys($contents->hasUnknownKeys());

        return $this->supportCollection(...Iterables::parts($kept))->holding($kept);
    }

    /**
     * An app's own collection class may override a method to do something else.
     */
    protected function isFrameworkMethod(ClassType $collection, string $method): bool
    {
        if (! method_exists($collection->resolved(), $method)) {
            return false;
        }

        return str_starts_with((new ReflectionMethod($collection->resolved(), $method))->class, 'Illuminate\\');
    }

    protected function collectionOf(ClassType $collection, TypeContract $key, TypeContract $value): ClassType
    {
        $class = $collection->resolved();

        // An Eloquent collection turns into a plain one as soon as it holds something other than models.
        if (is_a($class, EloquentCollection::class, true) && ! ($value instanceof ClassType && is_a($value->resolved(), Model::class, true))) {
            $class = Collection::class;
        }

        return (new ClassType($class))->setGenericTypes([$key, $value]);
    }

    protected function supportCollection(TypeContract $key, TypeContract $value): ClassType
    {
        return (new ClassType(Collection::class))->setGenericTypes([$key, $value]);
    }

    protected function rearranged(ClassType $collection, string $method, TypeContract $key, TypeContract $value): ClassType
    {
        // Eloquent's own versions hand back a fresh list of models.
        $relisted = $method === 'shuffle'
            || (in_array($method, ['unique', 'diff', 'intersect', 'only', 'except'], true) && is_a($collection->resolved(), EloquentCollection::class, true));

        return $this->collectionOf($collection, $relisted ? Type::int() : Iterables::withGaps($key), $value);
    }

    protected function collectionFromParts(ClassType $collection, ?TypeContract $returned, TypeContract $key): ClassType
    {
        [$newKey, $value] = Iterables::parts($returned) ?? [Iterables::anyKey(), Type::mixed()];

        return $this->collectionOf($collection, Iterables::withGaps($newKey), $value);
    }

    protected function flattenedCollection(ClassType $collection, ?TypeContract $returned, TypeContract $key): ClassType
    {
        [$newKey, $value] = Iterables::parts($returned) ?? [Iterables::anyKey(), Type::mixed()];

        return $this->collectionOf($collection, $newKey, $value);
    }

    protected function joined(ClassType $collection, string $method, TypeContract $key, TypeContract $value, ?Node\Expr $with): ClassType
    {
        [$otherKey, $otherValue] = Iterables::parts($with === null ? null : $this->from($with)) ?? [Iterables::anyKey(), Type::mixed()];

        $newKey = match (true) {
            // Appends each value, whatever its key was.
            $method === 'concat' => $key instanceof IntType ? $key : Iterables::anyKey(),
            // Eloquent's own version hands back a fresh list of models.
            $method === 'merge' && is_a($collection->resolved(), EloquentCollection::class, true) => Type::int(),
            $key->id() === $otherKey->id() && ($method === 'merge' || $key instanceof StringType) => $key,
            default => Iterables::anyKey(),
        };

        return $this->collectionOf($collection, $newKey, Type::either($value, $otherValue));
    }

    protected function orDefault(TypeContract $value, ?Node\Expr $default): TypeContract
    {
        if ($default === null) {
            return $value->nullable();
        }

        return Type::either($value, $this->resolveClosureReturnType($default) ?? $this->from($default) ?? Type::mixed());
    }

    protected function instanceNamedBy(?Node\Expr $expr): TypeContract
    {
        $type = $expr === null ? null : $this->from($expr);

        return $type instanceof ClassType && $type->isClassString() ? new ClassType($type->value) : Type::mixed();
    }

    protected function pluckedFrom(TypeContract $value, ?Node\Expr $name): TypeContract
    {
        if (! $name instanceof Node\Scalar\String_ || str_contains($name->value, '.')) {
            return Type::mixed();
        }

        if ($value instanceof ArrayType) {
            return $value->value[$name->value] ?? Type::mixed();
        }

        return $value instanceof ClassType
            ? $this->reflector->propertyType($name->value, $value) ?? Type::mixed()
            : Type::mixed();
    }
}
