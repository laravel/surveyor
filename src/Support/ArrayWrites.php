<?php

namespace Laravel\Surveyor\Support;

use Laravel\Surveyor\Result\VariableState;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\IntType;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\NullType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;

/**
 * What an array holds after $array[...] = $value.
 *
 * A path lists the keys written to, outermost first: the key itself when it is
 * known, its type when it isn't, and null for $array[] = $value.
 */
class ArrayWrites
{
    /**
     * How many shapes an array may have while it's being built. Past this they are joined into one.
     */
    protected const MOST_SHAPES = 16;

    /**
     * @param  list<string|int|TypeContract|null>  $path
     */
    public static function set(?TypeContract $target, array $path, TypeContract $value): TypeContract
    {
        if ($path === []) {
            return $value;
        }

        // Writing to a variable that isn't there, or is null, makes a new array.
        if ($target === null || $target instanceof NullType) {
            return self::set((new ArrayType([]))->asKnownEmpty(), $path, $value);
        }

        if ($target instanceof UnionType) {
            return self::limitShapes(Type::either(...array_map(fn ($member) => self::set($member, $path, $value), $target->types)));
        }

        if ($target instanceof ArrayType) {
            return self::intoArray($target, $path, $value);
        }

        if ($target instanceof ArrayShapeType) {
            return self::intoShape($target, $path, $value);
        }

        if ($target instanceof MixedType) {
            return self::intoArray(ArrayType::undescribed(), $path, $value);
        }

        if (Iterables::isCollection($target)) {
            [$key, $item] = Iterables::parts($target);

            return (new ClassType($target->value))->setGenericTypes([
                self::joinedKey($key, $path[0], false),
                self::limitShapes(Type::either($item, Iterables::widen(self::set($item, array_slice($path, 1), $value)))),
            ]);
        }

        return $target->nullable(false);
    }

    /**
     * @param  non-empty-list<string|int|TypeContract|null>  $path
     */
    protected static function intoArray(ArrayType $array, array $path, TypeContract $value): TypeContract
    {
        $key = $path[0];
        $rest = array_slice($path, 1);
        $isVague = $array->value === [] && ! $array->isKnownEmpty();

        if (is_string($key) || is_int($key)) {
            $values = $array->value;
            $child = $values[$key] ?? null;
            $child = $child instanceof VariableState ? $child->type() : $child;

            $values[$key] = self::set($child ?? ($isVague || $array->hasUnknownKeys() ? Type::mixed() : null), $rest, $value);

            return (new ArrayType($values))->withUnknownKeys($isVague || $array->hasUnknownKeys());
        }

        $new = Iterables::widen(self::set(null, $rest, $value));

        if ($array->isKnownEmpty()) {
            return Type::arrayShape(self::writtenKey($key), $new);
        }

        if ($array->hasUnknownKeys() || $isVague || ! $array->isList()) {
            return $array->withUnknownKeys();
        }

        [, $item] = Iterables::parts($array);

        return Type::arrayShape($key === null ? Type::int() : Iterables::anyKey(), self::limitShapes(Type::either($item, $new)));
    }

    /**
     * @param  non-empty-list<string|int|TypeContract|null>  $path
     */
    protected static function intoShape(ArrayShapeType $array, array $path, TypeContract $value): TypeContract
    {
        $key = $path[0];
        $rest = array_slice($path, 1);

        if ($array->valueType instanceof MixedType && (is_string($key) || is_int($key))) {
            return (new ArrayType([$key => self::set($rest === [] ? null : Type::mixed(), $rest, $value)]))->withUnknownKeys();
        }

        $new = $rest === [] ? $value : Type::either(self::set($array->valueType, $rest, $value), self::set(null, $rest, $value));

        return Type::arrayShape(
            self::joinedKey($array->keyType, $key, $rest !== []),
            self::limitShapes(Type::either($array->valueType, Iterables::widen($new))),
        );
    }

    /**
     * Kept apart, the shapes a run of branches can build double in number with every branch.
     */
    public static function limitShapes(TypeContract $type): TypeContract
    {
        if (! $type instanceof UnionType || count($type->types) <= self::MOST_SHAPES) {
            return $type;
        }

        $lists = array_filter($type->types, fn ($member) => $member instanceof ArrayShapeType);
        $keyed = array_filter($type->types, fn ($member) => $member instanceof ArrayType && ! $member->isList());
        $joined = array_diff_key($type->types, $lists, $keyed);

        foreach (collect($lists)->groupBy(fn ($list) => $list->keyType->toString()) as $group) {
            $joined[] = Type::arrayShape($group[0]->keyType, Type::either(...$group->map->valueType))
                ->nullable($group->contains->isNullable());
        }

        if ($keyed !== []) {
            $joined[] = self::joinKeyed(array_values($keyed));
        }

        return Type::either(...$joined);
    }

    /**
     * One shape with every key any of them has, optional where another lacks it.
     *
     * @param  non-empty-list<ArrayType>  $arrays
     */
    protected static function joinKeyed(array $arrays): ArrayType
    {
        $found = [];
        $counts = [];

        foreach ($arrays as $array) {
            foreach ($array->value as $key => $type) {
                $type = $type instanceof VariableState ? $type->type() : $type;
                $found[$key][$type->toString()] = $type;
                $counts[$key] = ($counts[$key] ?? 0) + ($type->isOptional() ? 0 : 1);
            }
        }

        $values = [];

        foreach ($found as $key => $types) {
            $type = self::limitShapes(Type::either(...array_values($types)));
            $values[$key] = $type->optional($counts[$key] < count($arrays));
        }

        return (new ArrayType($values))
            ->withUnknownKeys(array_filter($arrays, fn ($array) => $array->hasUnknownKeys()) !== [])
            ->nullable(array_filter($arrays, fn ($array) => $array->isNullable()) !== []);
    }

    /**
     * The key type of an array that gets one more key.
     */
    protected static function joinedKey(TypeContract $existing, string|int|TypeContract|null $key, bool $changesItem): TypeContract
    {
        $written = self::writtenKey($key);

        return match (true) {
            $existing instanceof IntType && $key === null => $existing,
            // $list[$i]['name'] = $name most often changes an item that is already there.
            $existing instanceof IntType && $changesItem && ($key instanceof IntType || is_int($key)) => $existing,
            $existing instanceof StringType && $written instanceof StringType => Type::string(),
            default => Iterables::anyKey(),
        };
    }

    /**
     * An int key only makes a list when PHP picks it, since any other may leave gaps.
     */
    protected static function writtenKey(string|int|TypeContract|null $key): TypeContract
    {
        return match (true) {
            $key === null => Type::int(),
            is_string($key), $key instanceof StringType => Type::string(),
            default => Iterables::anyKey(),
        };
    }
}
