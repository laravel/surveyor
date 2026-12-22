<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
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
    use ResolvesClosureReturnTypes;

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

        $first = $args[0]->value ?? null;
        $callback = fn (TypeContract ...$with) => $first === null ? null : $this->resolveClosureReturnType($first, $with);

        return match ($method) {
            'map' => $this->collectionOf($collection, $key, $callback($value, $key) ?? Type::mixed()),
            'mapInto' => $this->collectionOf($collection, $key, $this->instanceNamedBy($first)),
            'mapWithKeys' => $this->collectionFromParts($collection, $callback($value, $key), $key),
            'flatMap' => $this->flattenedCollection($collection, $callback($value, $key), $key),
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
            'pluck' => $this->supportCollection(isset($args[1]) ? Iterables::anyKey() : Type::int(), $this->pluckedFrom($value, $first)),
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
            'tap', 'each', 'load', 'loadMissing', 'loadCount', 'loadMorph' => $collection,
            default => null,
        };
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
