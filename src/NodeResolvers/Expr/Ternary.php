<?php

namespace Laravel\Surveyor\NodeResolvers\Expr;

use Laravel\Surveyor\Analysis\Condition;
use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\Result\VariableState;
use Laravel\Surveyor\Types\BoolType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use PhpParser\Node;

class Ternary extends AbstractResolver
{
    public function resolve(Node\Expr\Ternary $node)
    {
        if ($node->if === null) {
            return Type::either($this->truthy($this->from($node->cond)), $this->from($node->else) ?? Type::mixed());
        }

        $this->scope->startConditionAnalysis();
        $result = $this->from($node->cond);
        $this->scope->endConditionAnalysis();

        if (! $result instanceof Condition) {
            return Type::either($this->from($node->if) ?? Type::mixed(), $this->from($node->else) ?? Type::mixed());
        }

        if (! $result->hasConditions()) {
            // Probably checking a variable for truthiness
            $result->whenTrue(fn ($_, TypeContract $type) => $type->nullable(false));
        }

        // Narrow independent copies so neither branch changes the original type.
        $ifCondition = clone $result;
        $ifCondition->type = clone $result->type;

        $elseCondition = clone $result;
        $elseCondition->type = clone $result->type;

        // These are the narrowed types of the value the condition tests, not
        // the types of the branches. Record them so each branch resolves
        // against what the condition proved, then take the branches' own types.
        $if = $ifCondition->apply();
        $else = $elseCondition->toggle()->apply();

        if ($this->scope->state()->canHandle($node->if)) {
            $this->scope->state()->add($node->if, $if);
        }

        $ifType = $this->from($node->if);

        if ($this->scope->state()->canHandle($node->else)) {
            $this->scope->state()->add($node->else, $else);
        }

        $elseType = $this->from($node->else);

        return Type::either($ifType ?? Type::mixed(), $elseType ?? Type::mixed());
    }

    protected function truthy(mixed $type): ?TypeContract
    {
        $type = Type::withoutNull(match (true) {
            $type instanceof VariableState => $type->type(),
            $type instanceof TypeContract => $type,
            default => Type::mixed(),
        });

        if ($type instanceof BoolType) {
            return $type->value === false ? null : Type::bool(true);
        }

        if ($type instanceof UnionType) {
            $types = array_filter(array_map($this->truthy(...), $type->types));

            return $types === [] ? null : Type::either(...$types);
        }

        return $type;
    }

    public function resolveForCondition(Node\Expr\Ternary $node)
    {
        return $this->resolve($node);
    }
}
