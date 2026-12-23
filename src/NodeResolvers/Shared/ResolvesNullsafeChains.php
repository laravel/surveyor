<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\MixedType;
use PhpParser\Node;

trait ResolvesNullsafeChains
{
    /**
     * PHP skips the rest of $a?->b->c when $a is null, so the whole chain is null.
     */
    protected function orNullWhenSkipped(Node\Expr $node, TypeContract $type): TypeContract
    {
        while ($node instanceof Node\Expr\PropertyFetch || $node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\ArrayDimFetch) {
            $node = $node->var;
        }

        $isNullsafe = $node instanceof Node\Expr\NullsafePropertyFetch || $node instanceof Node\Expr\NullsafeMethodCall;

        return $isNullsafe && ! $type instanceof MixedType ? $type->nullable() : $type;
    }
}
