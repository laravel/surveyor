<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Illuminate\Database\Eloquent\Model;
use Laravel\Surveyor\Analysis\Condition;
use Laravel\Surveyor\Result\VariableState;
use Laravel\Surveyor\Support\Iterables;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\MixedType;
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

        $this->rememberAssignedAttribute($node->var, $result);

        return $this->scope->state()->add($node->var, $result);
    }

    /**
     * Eloquent keeps whatever is assigned to a model, and sends it along with the columns.
     */
    protected function rememberAssignedAttribute(Node\Expr $target, TypeContract $value): void
    {
        if (! $target instanceof Node\Expr\PropertyFetch || ! $target->name instanceof Node\Identifier
            || ! $target->var instanceof Node\Expr\Variable || ! is_string($target->var->name) || $target->var->name === 'this') {
            return;
        }

        $model = $this->from($target->var);
        $name = $target->name->name;

        if (! $model instanceof ClassType || ! is_subclass_of($model->resolved(), Model::class)) {
            return;
        }

        $known = $this->reflector->propertyType($name, $model, $target);

        if ($known === null || $known instanceof MixedType) {
            $this->scope->state()->add($target->var, $model->withAssigned($name, Iterables::widen($value))->nullable(false));
        }
    }

    protected function resolveForDimFetch(Node\Expr\Assign|Node\Expr\AssignRef $node)
    {
        $result = $this->from($node->expr);

        $this->writeArrayKey($node->var, $result ?? Type::mixed(), $node);

        return $result;
    }
}
