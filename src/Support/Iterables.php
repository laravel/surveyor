<?php

namespace Laravel\Surveyor\Support;

use Illuminate\Support\Enumerable;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;

class Iterables
{
    /**
     * The key and value types of an array or collection. An int key stands for
     * a list, whose keys run from zero.
     *
     * @return array{0: TypeContract, 1: TypeContract}|null
     */
    public static function parts(?TypeContract $type): ?array
    {
        if ($type instanceof ArrayShapeType) {
            return [$type->keyType instanceof MixedType ? self::anyKey() : $type->keyType, $type->valueType];
        }

        if ($type instanceof ArrayType) {
            return match (true) {
                $type->isKnownEmpty() => [Type::int(), Type::never()],
                $type->value === [] => [self::anyKey(), Type::mixed()],
                $type->hasUnknownKeys() => [self::anyKey(), Type::mixed()],
                default => [
                    self::keysOf($type),
                    Type::either(...array_map(fn ($value) => self::widen($value->required()), array_values($type->value))),
                ],
            };
        }

        if ($type instanceof UnionType) {
            if (array_filter($type->types, fn ($member) => $member instanceof MixedType) !== []) {
                return null;
            }

            // An empty array has no keys or values to add to what the others hold.
            $filled = array_filter($type->types, fn ($member) => ! $member instanceof ArrayType || ! $member->isKnownEmpty()) ?: $type->types;
            $parts = array_map(self::parts(...), array_values($filled));

            return in_array(null, $parts, true) || $parts === []
                ? null
                : [self::joinedKeys(array_column($parts, 0)), Type::either(...array_column($parts, 1))];
        }

        if (! self::isCollection($type)) {
            return null;
        }

        $generics = array_values($type->genericTypes());

        return match (count($generics)) {
            0 => [self::anyKey(), Type::mixed()],
            1 => [Type::int(), $generics[0]],
            default => [$generics[0] instanceof MixedType ? self::anyKey() : $generics[0], $generics[1]],
        };
    }

    /**
     * @param  non-empty-list<TypeContract>  $keys
     */
    protected static function joinedKeys(array $keys): TypeContract
    {
        $ids = array_unique(array_map(fn ($key) => $key->id(), $keys));

        return count($ids) === 1 ? $keys[0] : self::anyKey();
    }

    /**
     * @phpstan-assert-if-true ClassType $type
     */
    public static function isCollection(?TypeContract $type): bool
    {
        return $type instanceof ClassType && ! $type->isClassString() && is_a($type->resolved(), Enumerable::class, true);
    }

    public static function anyKey(): TypeContract
    {
        return Type::union(Type::int(), Type::string());
    }

    /**
     * The key type once some items may be gone or moved: a list turns into an
     * array with gaps, which reaches JSON as an object.
     */
    public static function withGaps(TypeContract $key): TypeContract
    {
        return Type::is($key, Type::string()::class) ? $key : self::anyKey();
    }

    /**
     * An item of a list isn't known to be the one literal it was written with.
     */
    public static function widen(TypeContract $type): TypeContract
    {
        $wide = match (true) {
            $type instanceof UnionType => Type::either(...array_map(self::widen(...), $type->types)),
            $type::class === Type::int()::class => Type::int(),
            $type::class === Type::float()::class => Type::float(),
            $type::class === Type::string()::class => Type::string(),
            $type::class === Type::bool()::class => Type::bool(),
            default => null,
        };

        return $wide === null ? $type : $wide->nullable($type->isNullable() || $wide->isNullable());
    }

    protected static function keysOf(ArrayType $type): TypeContract
    {
        if ($type->isList()) {
            return Type::int();
        }

        $strings = array_filter(array_keys($type->value), is_string(...));

        return count($strings) === count($type->value) ? Type::string() : self::anyKey();
    }
}
