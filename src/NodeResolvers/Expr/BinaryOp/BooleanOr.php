<?php

namespace Laravel\Surveyor\NodeResolvers\Expr\BinaryOp;

use Laravel\Surveyor\Analysis\Condition;
use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

class BooleanOr extends AbstractResolver
{
    public function resolve(Node\Expr\BinaryOp\BooleanOr $node)
    {
        return Type::bool();
    }

    public function resolveForCondition(Node\Expr\BinaryOp\BooleanOr $node)
    {
        $left = $this->from($node->left);
        $right = $this->from($node->right);

        // Either side may be the one that holds, so only two tests of the same value say something about it.
        if ($left instanceof Condition && $right instanceof Condition && $this->isSameValue($left->node, $right->node)) {
            $this->scope->state()->narrow($left->node, Type::either($left->apply(), $right->apply()), $node);
        }
    }

    protected function isSameValue(Node $left, Node $right): bool
    {
        return match (true) {
            $left instanceof Node\Expr\Variable && $right instanceof Node\Expr\Variable => is_string($left->name) && $left->name === $right->name,
            $left instanceof Node\Expr\PropertyFetch && $right instanceof Node\Expr\PropertyFetch => $left->name instanceof Node\Identifier
                && $right->name instanceof Node\Identifier
                && $left->name->name === $right->name->name
                && $this->isSameValue($left->var, $right->var),
            default => false,
        };
    }
}
