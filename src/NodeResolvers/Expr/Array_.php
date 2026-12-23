<?php

namespace Laravel\Surveyor\NodeResolvers\Expr;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;
use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\NodeResolvers\Shared\ResolvesIgnoreMarkers;
use Laravel\Surveyor\Support\Iterables;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\IntType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use PhpParser\Node;

class Array_ extends AbstractResolver
{
    use ResolvesIgnoreMarkers;

    public function resolve(Node\Expr\Array_ $node)
    {
        if ($node->items === []) {
            return (new ArrayType([]))->asKnownEmpty();
        }

        if ($this->isListArray($node)) {
            return $this->resolveListArray($node);
        }

        return $this->resolveKeyedArray($node);
    }

    protected function isListArray(Node\Expr\Array_ $node): bool
    {
        foreach ($node->items as $item) {
            if ($item === null) {
                continue;
            }

            if ($this->isResourceMerge($item)) {
                return false;
            }

            if ($item->unpack) {
                $spreadValue = Type::collapseArrays($this->reflector->preferReturnedLiteral($item->value, $this->from($item->value)));

                if ($spreadValue instanceof ArrayType && ! $spreadValue->isList()) {
                    return false;
                }

                continue;
            }

            if ($item->key !== null) {
                return false;
            }
        }

        return true;
    }

    protected function resolveListArray(Node\Expr\Array_ $node)
    {
        $result = [];
        $open = false;
        $named = [];
        $ignored = $this->ignoredArrayItems($node);

        foreach ($node->items as $index => $item) {
            if ($item === null || isset($ignored[$index])) {
                continue;
            }

            if ($item->unpack) {
                $spreadValue = Type::collapseArrays($this->reflector->preferReturnedLiteral($item->value, $this->from($item->value)));

                if ($spreadValue instanceof ArrayType) {
                    foreach ($spreadValue->value as $value) {
                        $result[] = $value;
                    }
                }

                if ($parts = $this->unlistedParts($spreadValue)) {
                    $result[] = $parts[1];
                    $open = true;
                    $named[] = $parts[0] instanceof StringType;
                }

                continue;
            }

            $result[] = $this->resolveItemValue($item);
            $named[] = false;
        }

        // Only numbered keys are renumbered by a spread.
        $key = match (array_unique($named)) {
            [true] => Type::string(),
            [false], [] => Type::int(),
            default => Iterables::anyKey(),
        };

        // Items of unknown number and order leave only what each of them may be.
        return $open ? Type::arrayShape($key, Type::either(...array_map(Iterables::widen(...), $result))) : Type::array($result);
    }

    protected function resolveKeyedArray(Node\Expr\Array_ $node)
    {
        $result = [];
        $ignored = $this->ignoredArrayItems($node);
        $computedKeys = [];
        $open = false;

        foreach ($node->items as $index => $item) {
            if ($item === null || isset($ignored[$index])) {
                continue;
            }

            if ($item->unpack || $this->isResourceMerge($item)) {
                $spreadValue = Type::collapseArrays($this->reflector->preferReturnedLiteral($item->value, $this->from($item->value)));

                if ($spreadValue instanceof ArrayType) {
                    foreach ($spreadValue->value as $key => $value) {
                        $result[$key] = $value;
                    }
                }

                $open = $open || $this->unlistedParts($spreadValue) !== null;

                continue;
            }

            $value = $this->resolveItemValue($item);

            if ($item->key === null) {
                $result[] = $value;

                continue;
            }

            $key = $item->key->value ?? null;
            $keyType = is_scalar($key) ? null : $this->from($item->key);
            $key = is_scalar($key) ? $key : ($keyType->value ?? null);

            if (is_scalar($key)) {
                $result[$key] = $value;
            } else {
                $computedKeys[] = [$keyType, $value];
            }
        }

        if ($computedKeys === []) {
            $array = Type::array($result);

            return $open && $array instanceof ArrayType ? $array->withUnknownKeys() : $array;
        }

        // One key nobody can name means any key may hold any of the values.
        $isInt = fn ($type) => $type instanceof IntType;
        $isString = fn ($type) => $type instanceof StringType;
        $keyTypes = array_column($computedKeys, 0);

        return Type::arrayShape(
            match (true) {
                array_filter(array_keys($result), is_string(...)) === [] && collect($keyTypes)->every($isInt) => Type::int(),
                array_filter(array_keys($result), is_int(...)) === [] && collect($keyTypes)->every($isString) => Type::string(),
                default => Type::union(Type::int(), Type::string()),
            },
            Type::either(...array_values($result), ...array_column($computedKeys, 1), ...($open ? [Type::mixed()] : [])),
        );
    }

    /**
     * What a spread adds beyond the keys it is known to have, or null when it
     * adds nothing else.
     *
     * @return array{0: TypeContract, 1: TypeContract}|null
     */
    protected function unlistedParts(?TypeContract $spread): ?array
    {
        if ($spread instanceof ArrayType) {
            return $spread->hasUnknownKeys() || ($spread->value === [] && ! $spread->isKnownEmpty())
                ? [Iterables::anyKey(), Type::mixed()]
                : null;
        }

        return Iterables::parts($spread) ?? [Iterables::anyKey(), Type::mixed()];
    }

    /**
     * A resource lifts the keys of $this->merge([...]) into the array around it.
     */
    protected function isResourceMerge(Node\ArrayItem $item): bool
    {
        return $item->key === null
            && $item->value instanceof Node\Expr\MethodCall
            && $item->value->var instanceof Node\Expr\Variable
            && $item->value->var->name === 'this'
            && $item->value->name instanceof Node\Identifier
            && in_array($item->value->name->name, ['merge', 'mergeWhen', 'mergeUnless'], true)
            && is_subclass_of($this->scope->entityName() ?? '', JsonResource::class);
    }

    protected function resolveItemValue(Node\ArrayItem $item): TypeContract
    {
        if ($comment = $item->getDocComment()) {
            if ($type = $this->docBlockParser->parseVar($comment->getText())) {
                // The annotation says what the value is, not whether when() leaves the key out.
                return $this->from($item->value)?->isOptional() ? $type->optional() : $type;
            }
        }

        $type = $this->from($item->value);

        return $type instanceof TypeContract ? $this->withoutMissingValue($type) : Type::mixed();
    }

    /**
     * A resource leaves out any key that holds a MissingValue.
     */
    protected function withoutMissingValue(TypeContract $type): TypeContract
    {
        if (! $type instanceof UnionType) {
            return $type;
        }

        $present = array_filter($type->types, fn ($member) => ! $member instanceof ClassType || ! is_a($member->value, MissingValue::class, true));

        return count($present) === count($type->types) ? $type : Type::either(...$present)->optional();
    }
}
