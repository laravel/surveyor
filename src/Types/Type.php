<?php

namespace Laravel\Surveyor\Types;

use Illuminate\Support\Enumerable;
use Laravel\Surveyor\Result\VariableState;
use Laravel\Surveyor\Support\Util;
use Laravel\Surveyor\Types\Contracts\CollapsibleType;
use Laravel\Surveyor\Types\Entities\InertiaProp;
use Throwable;

class Type
{
    public static function mixed(): Contracts\Type
    {
        return new MixedType;
    }

    public static function array($value): Contracts\Type
    {
        return new ArrayType(array_map(
            fn ($v) => $v instanceof VariableState ? $v->type() : $v,
            $value,
        ));
    }

    /**
     * A union made only of arrays, as a method with several array returns
     * gives, folded into one array whose keys are optional wherever a branch
     * leaves them out. Anything else comes back untouched.
     */
    public static function collapseArrays(Contracts\Type $type): Contracts\Type
    {
        if (! $type instanceof UnionType) {
            return $type;
        }

        foreach ($type->types as $member) {
            if (! $member instanceof ArrayType) {
                return $type;
            }
        }

        return $type->collapse();
    }

    public static function collapse(Contracts\Type $type): Contracts\Type
    {
        if ($type instanceof CollapsibleType) {
            return $type->collapse();
        }

        return $type;
    }

    public static function is(Contracts\Type $type, string|Contracts\Type ...$classes): bool
    {
        foreach ($classes as $class) {
            if ($class instanceof Contracts\Type) {
                if ($type instanceof $class) {
                    return true;
                }
            } elseif ($type instanceof $class) {
                return true;
            }
        }

        return false;
    }

    public static function string(?string $value = null): Contracts\Type
    {
        try {
            if ($value !== null && Util::isClassOrInterface($value)) {
                return new ClassType($value);
            }
        } catch (Throwable $e) {
            return new StringType($value);
        }

        return new StringType($value);
    }

    public static function stringValue(?Contracts\Type $type): ?string
    {
        if ($type instanceof StringType || $type instanceof ClassType) {
            return $type->value;
        }

        return null;
    }

    public static function isSame(Contracts\Type $type1, Contracts\Type $type2): bool
    {
        return $type1->toString() === $type2->toString();
    }

    public static function int(?int $value = null): Contracts\Type
    {
        return new IntType($value);
    }

    public static function object(): Contracts\Type
    {
        return new ObjectType;
    }

    public static function number(): Contracts\Type
    {
        return new NumberType;
    }

    public static function bool(?bool $bool = null): Contracts\Type
    {
        return new BoolType($bool);
    }

    public static function callable(array $parameters, ?Contracts\Type $returnType = null): Contracts\Type
    {
        return new CallableType($parameters, $returnType);
    }

    public static function arrayShape(Contracts\Type $keyType, Contracts\Type $itemType): Contracts\Type
    {
        return new ArrayShapeType($keyType, $itemType);
    }

    public static function null(): Contracts\Type
    {
        return new NullType;
    }

    public static function never(): Contracts\Type
    {
        return new NeverType;
    }

    public static function float(?float $value = null): Contracts\Type
    {
        return new FloatType($value);
    }

    public static function void(): Contracts\Type
    {
        return new VoidType;
    }

    public static function from(mixed $value): Contracts\Type
    {
        if ($value instanceof Contracts\Type) {
            return $value;
        }

        if ($value === null) {
            return self::null();
        }

        if (is_int($value)) {
            return self::int($value);
        }

        if (is_float($value)) {
            return self::float($value);
        }

        if (is_bool($value)) {
            return self::bool($value);
        }

        if ($value === 'callable') {
            return self::callable([]);
        }

        if (is_array($value)) {
            return $value === [] ? (new ArrayType([]))->asKnownEmpty() : self::array(array_map(self::from(...), $value));
        }

        if (is_object($value)) {
            return new ClassType($value::class);
        }

        if (is_string($value)) {
            $result = match ($value) {
                'array' => ArrayType::undescribed(),
                'true' => self::bool(true),
                'false' => self::bool(false),
                'object', 'iterable' => self::arrayShape(self::mixed(), self::mixed()),
                'void' => self::void(),
                'mixed' => self::mixed(),
                'float' => self::float(),
                'int', 'integer' => self::int(),
                'string' => self::string(),
                'bool' => self::bool(),
                'null' => self::null(),
                default => null,
            };

            if ($result) {
                return $result;
            }

            return self::string($value);
        }

        if (! is_string($value)) {
            return self::mixed();
        }

        return self::string($value);
    }

    /**
     * The type of a value PHP holds, where from() reads the name of a type:
     * a constant that says "int" is a string.
     */
    public static function ofValue(mixed $value): Contracts\Type
    {
        if (is_string($value)) {
            $type = self::string($value);

            return $type instanceof ClassType ? $type->asClassString() : $type;
        }

        if (is_array($value) && $value !== []) {
            return self::array(array_map(self::ofValue(...), $value));
        }

        return self::from($value);
    }

    /**
     * Flatten nested unions into $types, dropping empty members and unwrapping
     * variable states.
     *
     * @param  list<Contracts\Type|VariableState|null>  $args
     * @param  list<Contracts\Type>  $types
     */
    protected static function flattenUnion(array $args, array &$types): void
    {
        foreach ($args as $type) {
            if ($type instanceof UnionType) {
                self::flattenUnion($type->types, $types);

                if ($type->isNullable()) {
                    $types[] = self::null();
                }

                continue;
            }

            if (! $type) {
                continue;
            }

            $types[] = $type instanceof VariableState ? $type->type() : $type;
        }
    }

    /**
     * The types a value may have, one per branch that can produce it.
     *
     * union() reads several descriptions of one value, such as a native return
     * type and a docblock, where the vaguer one adds nothing. Here every branch
     * counts: when one of them is unknown, so is the value.
     */
    public static function either(...$args): Contracts\Type
    {
        $types = [];

        self::flattenUnion($args, $types);

        // A branch that throws produces no value.
        $types = array_values(array_filter($types, fn ($type) => ! $type instanceof NeverType)) ?: $types;
        $known = array_values(array_filter($types, fn ($type) => ! $type instanceof MixedType));

        if ($known === []) {
            return self::mixed();
        }

        if (count($known) === count($types) && array_filter($known, fn ($type) => ! $type instanceof NullType) === []) {
            return self::null();
        }

        $nullable = array_map(fn ($type) => $type->toString(), array_filter($known, fn ($type) => $type->isNullable()));
        // Of two branches that differ only in null, the one that has it counts.
        $known = array_map(fn ($type) => in_array($type->toString(), $nullable, true) ? $type->nullable() : $type, $known);
        $known = self::distinct($known);

        if (count($types) > count(array_filter($types, fn ($type) => ! $type instanceof MixedType))) {
            return $known === [] ? self::mixed() : self::maybeAbsent(new UnionType([...$known, self::mixed()]));
        }

        return count($known) === 1 ? $known[0] : self::maybeAbsent(new UnionType($known));
    }

    /**
     * A prop that is Inertia::optional() in one branch may be missing from the page, whatever the others send.
     */
    protected static function maybeAbsent(UnionType $union): UnionType
    {
        foreach ($union->types as $type) {
            if ($type instanceof InertiaProp && $type->isOptional()) {
                return $union->optional();
            }
        }

        return $union;
    }

    /**
     * Null is carried by marking the other members nullable. The members
     * belong to whoever passed them in, and one of them may be the type
     * recorded for a model's property or a method's return, so they are
     * copied before the flag is set rather than marked in place.
     *
     * @param  list<Contracts\Type>  $types
     * @return list<Contracts\Type>
     */
    protected static function distinct(array $types): array
    {
        $unique = [];
        $hasNull = false;

        foreach ($types as $type) {
            $unique[$type->toString()] ??= $type;
            $hasNull = $hasNull || $type instanceof NullType;
        }

        if ($hasNull) {
            $unique = array_filter($unique, fn ($type) => ! $type instanceof NullType);
            $unique = array_map(fn ($type) => $type->isNullable() ? $type : (clone $type)->nullable(), $unique);
        }

        return array_values($unique);
    }

    public static function withoutNull(Contracts\Type $type): ?Contracts\Type
    {
        if ($type instanceof NullType) {
            return null;
        }

        if ($type instanceof UnionType) {
            $types = array_filter(array_map(self::withoutNull(...), $type->types));

            return $types === [] ? null : self::either(...$types);
        }

        return $type->nullable(false);
    }

    /**
     * What a function gives back: every return statement is a branch, and the
     * declared type describes them all. The declaration steps in for a branch
     * nobody could read, unless it says as little as `array` does.
     *
     * @param  array<array{type: Contracts\Type|null, declared?: bool}>  $returnTypes
     */
    public static function returned(array $returnTypes): Contracts\Type
    {
        $isDeclared = fn ($entry) => $entry['declared'] ?? false;
        $declared = array_column(array_filter($returnTypes, $isDeclared), 'type');
        $actual = array_column(array_filter($returnTypes, fn ($entry) => ! $isDeclared($entry)), 'type');

        if ($actual === []) {
            return self::union(...$declared);
        }

        $returned = self::either(...$actual);

        if ($declared === []) {
            return $returned;
        }

        $declaration = self::union(...$declared);

        // Naming the same model, the declaration would only bring back what the body left out.
        if (self::declares($declaration, $returned)) {
            return $returned->nullable($returned->isNullable() || $declaration->isNullable());
        }

        $isVague = $declaration instanceof ArrayType && $declaration->value === []
            || $declaration instanceof ArrayShapeType && $declaration->valueType instanceof MixedType
            || $declaration instanceof MixedType
            || $declaration instanceof ObjectType;

        if ($returned instanceof UnionType && $returned->isOpen()) {
            return $isVague
                ? $returned
                : self::either(...array_filter($returned->types, fn ($type) => ! $type instanceof MixedType), ...$declared);
        }

        // Of two types with the same name, union() keeps the first, and only the body's carries generics.
        return self::union(...($returned instanceof UnionType ? $returned->types : [$returned]), ...$declared);
    }

    /**
     * Whether a declaration names what a body returns, apart from the columns and relations its models were loaded with.
     */
    public static function declares(Contracts\Type $declaration, Contracts\Type $returned): bool
    {
        $named = self::asDeclared($returned);

        return $named->id() !== $returned->id() && self::covers($declaration, $named);
    }

    protected static function covers(Contracts\Type $declaration, Contracts\Type $named): bool
    {
        if ($declaration->id() === $named->id()) {
            return true;
        }

        if ($named instanceof UnionType) {
            return collect($named->types)->every(fn ($type) => self::covers($declaration, $type));
        }

        // Any collection may be declared as its parent class, with or without what it holds.
        if (! $declaration instanceof ClassType || ! $named instanceof ClassType
            || ! is_a($named->resolved(), $declaration->resolved(), true) || ! is_a($named->resolved(), Enumerable::class, true)) {
            return false;
        }

        $held = array_values($named->genericTypes());

        return collect(array_values($declaration->genericTypes()))
            ->every(fn ($type, $index) => isset($held[$index]) && self::covers($type, $held[$index]));
    }

    protected static function asDeclared(Contracts\Type $type): Contracts\Type
    {
        return match (true) {
            $type instanceof UnionType => self::either(...array_map(self::asDeclared(...), $type->types)),
            $type instanceof ClassType => $type->asDeclared(),
            default => $type,
        };
    }

    public static function union(...$args): Contracts\Type
    {
        $args = array_values(array_filter($args, fn ($type) => $type !== null));
        $informative = array_values(array_filter($args, fn ($type) => ! $type instanceof MixedType));

        if (count($informative) === 1 && $informative[0] instanceof UnionType && $informative[0]->isOpen()) {
            return $informative[0];
        }

        $types = [];

        self::flattenUnion($args, $types);

        if ($types === []) {
            return self::mixed();
        }

        // With one member there is nothing to de-duplicate or compare, so skip
        // toString(), which is a json_encode() for array and union types.
        if (count($types) === 1) {
            // A key's optional flag rides on its type, mixed included.
            if ($types[0] instanceof MixedType || $types[0] instanceof NullType) {
                return $types[0]->isOptional() ? self::mixed()->optional() : self::mixed();
            }

            return $types[0];
        }

        $unique = self::distinct($types);

        $candidates = array_values(array_filter($unique, fn ($type) => ! $type instanceof MixedType));
        $dominators = [];

        foreach ($candidates as $i => $type) {
            foreach ($candidates as $j => $other) {
                if ($i !== $j && $other->isMoreSpecificThan($type)) {
                    $dominators[$i][] = $j;
                }
            }
        }

        // A type gives way only to a more specific one that is itself kept. Being
        // more specific doesn't always carry over: a declared array<string, mixed>
        // covers a literal [] and a keyed branch covers the declaration, but the
        // keyed branch must not swallow the [], which says its keys may be missing.
        $kept = [];
        $keeps = function (int $i, array $visiting) use (&$keeps, &$kept, $dominators): bool {
            if (isset($kept[$i])) {
                return $kept[$i];
            }

            if (isset($visiting[$i])) {
                return true;
            }

            $visiting[$i] = true;

            foreach ($dominators[$i] ?? [] as $j) {
                if ($keeps($j, $visiting)) {
                    return $kept[$i] = false;
                }
            }

            return $kept[$i] = true;
        };

        $remaining = [];

        foreach ($candidates as $i => $type) {
            if ($keeps($i, [])) {
                $remaining[] = $type;
            }
        }

        return match (count($remaining)) {
            0 => self::mixed(),
            1 => $remaining[0],
            default => self::maybeAbsent(new UnionType($remaining)),
        };
    }

    public static function intersection(...$args): Contracts\Type
    {
        if (count($args) === 1) {
            return $args[0];
        }

        return new IntersectionType($args);
    }
}
