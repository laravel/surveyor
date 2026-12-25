<?php

namespace Laravel\Surveyor\Analysis;

use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\NullType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use PhpParser\NodeAbstract;

class Condition
{
    protected $falseCallback = null;

    protected $trueCallback = null;

    protected bool $currentState = true;

    public function __construct(
        public readonly NodeAbstract $node,
        public TypeContract $type,
    ) {
        //
    }

    public static function from(NodeAbstract $node, TypeContract $type): self
    {
        return new self($node, $type);
    }

    public function whenFalse(callable $callback): self
    {
        $this->falseCallback = $callback;

        return $this;
    }

    /**
     * @param  callable(self, TypeContract): void  $callback
     */
    public function whenTrue(callable $callback): self
    {
        $this->trueCallback = $callback;

        return $this;
    }

    public function toggle(): self
    {
        $this->currentState = ! $this->currentState;

        return $this;
    }

    public function makeTrue(): self
    {
        $this->currentState = true;

        return $this;
    }

    public function makeFalse(): self
    {
        $this->currentState = false;

        return $this;
    }

    public function hasConditions(): bool
    {
        return $this->trueCallback !== null || $this->falseCallback !== null;
    }

    public function setType(TypeContract $type): self
    {
        $newType = $this->type instanceof UnionType
            ? $this->membersThatAre($type, $this->type)
            : (Type::is($this->type, $type) ? $this->type : $type);

        $this->type = $newType;

        return $this;
    }

    protected function membersThatAre(TypeContract $type, UnionType $union): TypeContract
    {
        $members = array_filter($union->types, fn ($member) => match (true) {
            $type instanceof ClassType => $member instanceof ClassType && is_a($member->resolved(), $type->resolved(), true),
            $type instanceof ArrayType => Type::is($member, ArrayType::class, ArrayShapeType::class),
            default => Type::is($member, $type),
        });

        // A member that could be anything could also be one of these.
        if ($members === [] || Type::is($type, ArrayType::class) && collect($union->types)->contains(fn ($member) => $member instanceof MixedType)) {
            $members[] = $type;
        }

        return Type::either(...array_map(fn ($member) => $member instanceof NullType ? $member : (clone $member)->nullable(false), array_values($members)));
    }

    public function removeType(TypeContract $type): self
    {
        if ($type instanceof NullType) {
            $this->type = Type::withoutNull($this->type) ?? Type::mixed();

            return $this;
        }

        if ($this->type instanceof UnionType) {
            $newType = Type::union(...array_filter(
                $this->type->types,
                fn ($t) => ! Type::is($t, $type),
            ));
        } else {
            $newType = Type::is($this->type, $type) ? Type::mixed() : $this->type;
        }

        $this->type = $newType;

        return $this;
    }

    public function apply(): TypeContract
    {
        if ($this->currentState) {
            $this->applyTrue();
        } else {
            $this->applyFalse();
        }

        return $this->type;
    }

    protected function applyTrue(): void
    {
        if ($this->trueCallback) {
            ($this->trueCallback)($this, $this->type);
        }
    }

    protected function applyFalse(): void
    {
        if ($this->falseCallback) {
            ($this->falseCallback)($this, $this->type);
        }
    }
}
