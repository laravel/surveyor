<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Laravel\Surveyor\Analysis\Condition;
use Laravel\Surveyor\Result\VariableState;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\MultiType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\IntersectionType;
use Laravel\Surveyor\Types\NullType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use PhpParser\Node;
use UnitEnum;

trait ResolvesPropertyFetches
{
    use ResolvesCollectionCalls, ResolvesHigherOrderCalls;

    protected function resolvePropertyFetch(
        Node\Expr\PropertyFetch|Node\Expr\NullsafePropertyFetch|Node\Expr\StaticPropertyFetch $node,
    ) {
        $type = $node instanceof Node\Expr\StaticPropertyFetch ? $this->from($node->class) : $this->from($node->var);

        // SomeEnum::Case->value is known to the letter, while the case alone only has its enum's type.
        if ($node instanceof Node\Expr\PropertyFetch && $case = $this->enumCase($node)) {
            return $case;
        }

        if ($type instanceof Condition) {
            $type = $type->type;
        }

        if ($type instanceof UnionType) {
            // Reading a property of null fails, so only the other members say what it can be.
            $members = array_filter($type->types, fn ($member) => ! $member instanceof NullType);

            return Type::either(...array_map(fn ($member) => $this->propertyOf($member, $node), $members));
        }

        return $this->propertyOf($type, $node);
    }

    protected function propertyOf(
        ?TypeContract $type,
        Node\Expr\PropertyFetch|Node\Expr\NullsafePropertyFetch|Node\Expr\StaticPropertyFetch $node,
    ): TypeContract {
        if ($type instanceof IntersectionType) {
            return $this->fromAnyMember($type, function (TypeContract $member) use ($node) {
                if ($member instanceof ArrayType) {
                    $value = $node->name instanceof Node\Identifier ? $member->value[$node->name->name] ?? null : null;

                    return $value instanceof VariableState ? $value->type() : $value;
                }

                return $this->propertyOf($member, $node);
            });
        }

        if (! $type instanceof ClassType) {
            return Type::mixed();
        }

        if ($node->name instanceof Node\Identifier && $assigned = $type->assigned()[$node->name->name] ?? null) {
            return $assigned;
        }

        if ($result = $this->throughHigherOrderProxy($type, fn (TypeContract $item) => $this->propertyOf($item, $node))) {
            return $result;
        }

        if ($node->name instanceof Node\Identifier && $proxy = $this->higherOrderProxy($type, $node->name->name)) {
            return $proxy;
        }

        if ($node->name instanceof Node\Expr\Variable || $node->name instanceof Node\VarLikeIdentifier) {
            $result = $this->from($node->name);
            $result = $result instanceof Condition ? $result->type : $result;

            if ($result === null || ! Type::is($result, StringType::class) || $result->value === null) {
                return Type::mixed();
            }

            return $this->reflector->propertyType($result->value, $type, $node) ?? Type::mixed();
        }

        if ($node->name instanceof Node\Expr) {
            $nameType = $this->from($node->name);

            if ($nameType instanceof MultiType) {
                return Type::union(...array_map(
                    fn ($t) => $this->propertyTypeForName($t, $type, $node),
                    $nameType->getTypes(),
                ));
            }

            return $nameType === null ? Type::mixed() : $this->propertyTypeForName($nameType, $type, $node);
        }

        return $this->reflector->propertyType($node->name, $type, $node) ?? Type::mixed();
    }

    protected function enumCase(Node\Expr\PropertyFetch $node): ?TypeContract
    {
        if (! $node->var instanceof Node\Expr\ClassConstFetch || ! $node->var->name instanceof Node\Identifier
            || ! $node->name instanceof Node\Identifier || ! in_array($node->name->name, ['name', 'value'], true)) {
            return null;
        }

        $enum = $this->from($node->var);
        $constant = $enum instanceof ClassType && is_subclass_of($enum->value, UnitEnum::class)
            ? $enum->value.'::'.$node->var->name->name
            : null;

        return $constant !== null && defined($constant) ? Type::ofValue(constant($constant)->{$node->name->name}) : null;
    }

    protected function propertyTypeForName(TypeContract $name, ClassType|string $class, Node $node): TypeContract
    {
        $propertyName = Type::stringValue($name);

        if ($propertyName === null) {
            return Type::mixed();
        }

        return $this->reflector->propertyType($propertyName, $class, $node) ?? Type::mixed();
    }
}
