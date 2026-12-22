<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Laravel\Surveyor\Analysis\Condition;
use Laravel\Surveyor\Result\VariableState;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

trait ResolvesAssigns
{
    use ResolvesArrays;

    protected function resolveAssign(Node\Expr\Assign|Node\Expr\AssignRef $node)
    {
        $result = $this->getResult($node);

        if ($this->scope->analyzingConditionPaused()) {
            if ($result instanceof VariableState) {
                // If it's assigned in the condition, it should not be terminated
                $result->markNonTerminable();
            }
        }

        return $result;
    }

    protected function getResult(Node\Expr\Assign|Node\Expr\AssignRef $node)
    {
        // Bug in the parser, assign doc blocks are set in Expression, not Assign
        $pendingDocBlock = $this->scope->getPendingDocBlock();

        if ($pendingDocBlock && $result = $this->docBlockParser->parseVar($pendingDocBlock)) {
            return $this->scope->state()->add($node->var, $result);
        }

        if ($node->var instanceof Node\Expr\ArrayDimFetch) {
            return $this->resolveForDimFetch($node);
        }

        if ($node->var instanceof Node\Expr\Variable && $node->var->name instanceof Node\Expr\Variable) {
            // The ol' double dollar ($$key)
            return;
        }

        if ($node->var instanceof Node\Expr\List_) {
            $expr = $this->from($node->expr);

            $this->destructure($node->var, $expr, $node);

            return $expr;
        }

        $result = $this->from($node->expr);

        if ($result === null) {
            return Type::mixed();
        }

        if ($result instanceof VariableState) {
            $result = $result->type();
        }

        return $this->scope->state()->add($node->var, $result);
    }

    protected function resolveForDimFetch(Node\Expr\Assign|Node\Expr\AssignRef $node)
    {
        $result = $this->from($node->expr);

        $this->writeArrayKey($node->var, $result ?? Type::mixed(), $node);

        return $result;
    }
}
