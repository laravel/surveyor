<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

trait ResolvesArraySubsets
{
    /**
     * The keys a call such as only('id', 'name') or only(['id', 'name']) asks for.
     *
     * @param  array<Node\Arg>  $args
     * @return list<string>|null
     */
    protected function requestedKeys(array $args): ?array
    {
        if ($args === [] || collect($args)->contains(fn ($arg) => $arg->unpack)) {
            return null;
        }

        $types = array_map(fn ($arg) => $this->from($arg->value), $args);

        if (count($types) === 1 && $types[0] instanceof ArrayType) {
            $types = array_values($types[0]->value);
        }

        $keys = [];

        foreach ($types as $type) {
            // A key that is also the name of a PHP function comes through as something other than a string.
            $key = $type instanceof TypeContract ? $type->value ?? null : null;

            if (! is_string($key)) {
                return null;
            }

            $keys[] = $key;
        }

        return $keys === [] ? null : $keys;
    }

    /**
     * @param  list<string>  $keys
     */
    protected function subsetOf(ArrayType $array, array $keys): ArrayType
    {
        $subset = [];

        foreach ($keys as $key) {
            $subset[$key] = $array->value[$key] ?? Type::mixed()->optional();
        }

        return new ArrayType($subset);
    }
}
