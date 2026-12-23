<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Laravel\Surveyor\Result\VariableState;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\IntType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

trait ResolvesArrays
{
    protected function resolveArrayVarAndKeys(
        Node\Expr\ArrayDimFetch $node,
    ) {
        $keys = [];
        $var = $node;

        while ($var instanceof Node\Expr\ArrayDimFetch) {
            if ($var->dim === null) {
                break;
            }

            $result = $this->fromOutsideOfCondition($var->dim);

            if (! property_exists($result, 'value')) {
                break;
            }

            $keys[] = $result->value;
            $var = $var->var;
        }

        $keys = array_reverse($keys);

        return [$var, $keys];
    }

    /**
     * The variable written to and the path of the write, for ArrayWrites.
     *
     * @return array{0: Node\Expr, 1: list<string|int|TypeContract|null>}
     */
    protected function resolveArrayWrite(Node\Expr\ArrayDimFetch $node): array
    {
        $path = [];
        $var = $node;

        while ($var instanceof Node\Expr\ArrayDimFetch) {
            $key = $var->dim === null ? null : ($this->fromOutsideOfCondition($var->dim) ?? Type::mixed());

            array_unshift($path, match (true) {
                $key instanceof StringType, $key instanceof IntType => $key->value ?? $key,
                // A string that names a class or a function reads as one.
                $key instanceof ClassType && $var->dim instanceof Node\Scalar\String_ => $var->dim->value,
                default => $key,
            });

            $var = $var->var;
        }

        return [$var, $path];
    }

    /**
     * Whether an earlier write may have left something at the key.
     */
    protected function isWritten(Node\Expr\ArrayDimFetch $target): bool
    {
        $array = $this->from($target->var);

        if (! $array instanceof ArrayType) {
            return $array !== null;
        }

        $key = $target->dim === null ? null : $this->from($target->dim);
        $name = $key instanceof StringType || $key instanceof IntType ? $key->value : null;

        return ! $array->isKnownEmpty() && ($name === null || $array->hasUnknownKeys() || $array->value === [] || isset($array->value[$name]));
    }

    protected function writeArrayKey(Node\Expr\ArrayDimFetch $target, TypeContract $value, Node $node): void
    {
        [$var, $path] = $this->resolveArrayWrite($target);

        // Properties are tracked by name alone, so only those of the class being read count.
        if ($var instanceof Node\Expr\PropertyFetch && ! ($var->var instanceof Node\Expr\Variable && $var->var->name === 'this')) {
            return;
        }

        if ($this->scope->state()->canHandle($var)) {
            $this->scope->state()->updateArrayKey($var, $path, $value instanceof VariableState ? $value->type() : $value, $node);
        }
    }

    /**
     * [$id, 'name' => $name] = $value, in an assignment or a foreach.
     */
    protected function destructure(Node\Expr\List_|Node\Expr\Array_ $pattern, ?TypeContract $value, Node $node): void
    {
        foreach ($pattern->items as $index => $item) {
            if ($item === null) {
                continue;
            }

            $key = $item->key === null ? Type::int($index) : ($this->from($item->key) ?? Type::mixed());
            $part = $this->itemAt($value, $key);

            match (true) {
                $item->value instanceof Node\Expr\List_, $item->value instanceof Node\Expr\Array_ => $this->destructure($item->value, $part, $node),
                $item->value instanceof Node\Expr\ArrayDimFetch => $this->writeArrayKey($item->value, $part, $node),
                $this->scope->state()->canHandle($item->value) => $this->scope->state()->add($item->value, $part),
                default => null,
            };
        }
    }

    protected function itemAt(?TypeContract $array, TypeContract $key): TypeContract
    {
        if ($array instanceof ArrayType) {
            $name = $key instanceof StringType || $key instanceof IntType ? $key->value : null;
            $item = $name === null ? null : ($array->value[$name] ?? null);

            return $item instanceof VariableState ? $item->type() : ($item ?? Type::mixed());
        }

        return $array instanceof ArrayShapeType ? $array->valueType : Type::mixed();
    }
}
