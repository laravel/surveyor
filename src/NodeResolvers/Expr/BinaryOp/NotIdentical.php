<?php

namespace Laravel\Surveyor\NodeResolvers\Expr\BinaryOp;

use Laravel\Surveyor\Analysis\Condition;
use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\Result\VariableState;
use Laravel\Surveyor\Types\NullType;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

class NotIdentical extends AbstractResolver
{
    public function resolve(Node\Expr\BinaryOp\NotIdentical $node)
    {
        return Type::bool();
    }

    public function resolveForCondition(Node\Expr\BinaryOp\NotIdentical $node)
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
            return;
        }

        foreach ($other as $o) {
            if ($o instanceof Node\Expr\ConstFetch) {
                $type = $this->fromOutsideOfCondition($o);

                if ($type === null) {
                    return;
                }

                if ($type instanceof VariableState) {
                    $type = $type->type();
                }

                $currentType = $state->getAtLine($variable)?->type() ?? Type::mixed();

                $condition = Condition::from($variable, $currentType)
                    ->whenFalse(fn (Condition $c) => $c->type = $type);

                if ($type instanceof NullType) {
                    $condition->whenTrue(fn (Condition $c) => $c->removeType($type));
                }

                return $condition;
            }
        }
    }
}
