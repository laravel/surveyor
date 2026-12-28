<?php

namespace Laravel\Surveyor\NodeResolvers\Expr\BinaryOp;

use Laravel\Surveyor\Analysis\Condition;
use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\Result\VariableState;
use Laravel\Surveyor\Types\NullType;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

class Identical extends AbstractResolver
{
    public function resolve(Node\Expr\BinaryOp\Identical $node)
    {
        return Type::bool();
    }

    public function resolveForCondition(Node\Expr\BinaryOp\Identical $node)
    {
        $left = $node->left;
        $right = $node->right;

        $state = $this->scope->state();
        $leftTracked = $state->canHandle($left);
        $rightTracked = $state->canHandle($right);

        if ($leftTracked && $rightTracked) {
            return;
        }

        $variable = null;
        $other = [];

        if ($leftTracked) {
            $variable = $left;
            $other = [$right];
        } elseif ($rightTracked) {
            $variable = $right;
            $other = [$left];
        } else {
            $other = [$left, $right];
        }

        if ($variable === null) {
            $results = array_map(fn ($o) => $this->fromOutsideOfCondition($o), $other);

            foreach ($results as $index => $result) {
                if ($result instanceof VariableState) {
                    return new Condition($other[$index], $result->type());
                }
            }

            return null;
        }

        $type = $this->fromOutsideOfCondition($other[0]);

        if ($type === null) {
            return null;
        }

        if ($type instanceof VariableState) {
            $type = $type->type();
        }

        $currentType = $state->getAtLine($variable)?->type() ?? Type::mixed();

        $condition = Condition::from($variable, $currentType)
            ->whenTrue(fn (Condition $c) => $c->type = $type);

        if ($type instanceof NullType) {
            $condition->whenFalse(fn (Condition $c) => $c->removeType($type));
        }

        return $condition;
    }
}
