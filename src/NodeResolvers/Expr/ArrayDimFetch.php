<?php

namespace Laravel\Surveyor\NodeResolvers\Expr;

use Laravel\Surveyor\Analysis\Condition;
use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\NodeResolvers\Shared\ResolvesNullsafeChains;
use Laravel\Surveyor\Support\Iterables;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\NullType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use PhpParser\Node;

class ArrayDimFetch extends AbstractResolver
{
    use ResolvesNullsafeChains;

    public function resolve(Node\Expr\ArrayDimFetch $node)
    {
        $var = $this->from($node->var);
        $dim = $node->dim === null ? Type::int() : $this->from($node->dim);

        $var = $var instanceof Condition ? $var->type : $var;
        $dim = $dim instanceof Condition ? $dim->type : $dim;

        return $this->orNullWhenSkipped($node, $this->read($var, $dim ?? Type::mixed()));
    }

    protected function read(?TypeContract $var, TypeContract $dim): TypeContract
    {
        if ($var instanceof UnionType) {
            return Type::either(...array_map(fn ($member) => $member instanceof NullType ? $member : $this->read($member, $dim), $var->types));
        }

        if ($var instanceof ArrayShapeType) {
            return $var->valueType;
        }

        if (Iterables::isCollection($var)) {
            return Iterables::parts($var)[1];
        }

        if (! $var instanceof ArrayType) {
            return Type::mixed();
        }

        $key = property_exists($dim, 'value') ? $dim->value : null;

        if ($key !== null) {
            return isset($var->value[$key]) ? Type::from($var->value[$key]) : Type::mixed();
        }

        // Any of the values, as long as all of them are known.
        return $var->value === [] || $var->hasUnknownKeys() ? Type::mixed() : Iterables::parts($var)[1];
    }

    public function resolveForCondition(Node\Expr\ArrayDimFetch $node)
    {
        return new Condition($node->var, $this->resolve($node));
    }
}
