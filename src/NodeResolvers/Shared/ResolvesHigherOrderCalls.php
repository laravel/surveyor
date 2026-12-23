<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Closure;
use Illuminate\Support\HigherOrderCollectionProxy;
use Laravel\Surveyor\Support\Iterables;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\IntersectionType;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;

/**
 * $books->map->title: the collection method runs with whatever each item gives.
 */
trait ResolvesHigherOrderCalls
{
    protected static array $higherOrderMethods = [
        'average', 'avg', 'contains', 'doesntContain', 'each', 'every', 'filter', 'first', 'flatMap', 'groupBy', 'keyBy', 'map', 'max', 'min',
        'partition', 'reject', 'skipUntil', 'skipWhile', 'some', 'sortBy', 'sortByDesc', 'sum', 'takeUntil', 'takeWhile', 'unique',
    ];

    protected function higherOrderProxy(ClassType $collection, string $method): ?ClassType
    {
        if (! Iterables::isCollection($collection) || ! in_array($method, static::$higherOrderMethods, true)) {
            return null;
        }

        return (new ClassType(HigherOrderCollectionProxy::class))->setGenericTypes([$collection, Type::string($method)]);
    }

    /**
     * @param  Closure(TypeContract): TypeContract  $read  what one item answers with
     */
    protected function throughHigherOrderProxy(ClassType $proxy, Closure $read): ?TypeContract
    {
        [$collection, $method] = array_values($proxy->genericTypes()) + [null, null];

        if ($proxy->value !== HigherOrderCollectionProxy::class || ! $collection instanceof ClassType || ! $method instanceof StringType) {
            return null;
        }

        [$key, $value] = Iterables::parts($collection);

        return $this->resultWithCallback($collection, $method->value, $key, $value, fn () => $read($value));
    }

    /**
     * A value of type A&B has what A has and what B has.
     *
     * @param  callable(TypeContract): ?TypeContract  $read
     */
    protected function fromAnyMember(IntersectionType $type, callable $read): TypeContract
    {
        foreach ($type->types as $member) {
            $result = $read($member);

            if ($result !== null && ! $result instanceof MixedType) {
                return $result;
            }
        }

        return Type::mixed();
    }
}
