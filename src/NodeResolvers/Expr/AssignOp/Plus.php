<?php

namespace Laravel\Surveyor\NodeResolvers\Expr\AssignOp;

use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\Types\ArrayType;
use PhpParser\Node;

class Plus extends AbstractResolver
{
    public function resolve(Node\Expr\AssignOp\Plus $node)
    {
        $left = $this->from($node->var);
        $right = $this->from($node->expr);

        if (! $left instanceof ArrayType || ! $right instanceof ArrayType || ! $this->scope->state()->canHandle($node->var)) {
            return null;
        }

        $isOpen = fn (ArrayType $array) => $array->hasUnknownKeys() || ($array->value === [] && ! $array->isKnownEmpty());
        $result = (new ArrayType($left->value + $right->value))->withUnknownKeys($isOpen($left) || $isOpen($right));

        $this->scope->state()->add($node->var, $result);

        return $result;
    }
}
