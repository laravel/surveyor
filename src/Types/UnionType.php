<?php

namespace Laravel\Surveyor\Types;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

class UnionType extends AbstractType implements Contracts\CollapsibleType, Contracts\MultiType, Contracts\Type
{
    public function __construct(public readonly array $types = [])
    {
        //
    }

    /**
     * @return Contracts\Type[]
     */
    public function getTypes(): array
    {
        return $this->types;
    }

    /**
     * Whether a branch nobody could read is among the members.
     */
    public function isOpen(): bool
    {
        foreach ($this->types as $type) {
            if ($type instanceof MixedType) {
                return true;
            }
        }

        return false;
    }

    public function collapse(): Contracts\Type
    {
        return $this->fold(Type::either(...));
    }

    /**
     * Collapse members that all describe the same value, as a docblock and the
     * method body it belongs to do, so the more specific one wins at each key.
     */
    public function reconcile(): Contracts\Type
    {
        return $this->fold(Type::union(...));
    }

    protected function fold(Closure $combine): Contracts\Type
    {
        $groups = [];

        foreach ($this->types as $type) {
            $groups[$type::class] ??= [];
            $groups[$type::class][] = $type;
        }

        foreach ($groups as $class => $types) {
            $groups[$class] = $this->collapseType($types, $class, $combine);
        }

        return $combine(...Arr::flatten(array_values($groups)), ...($this->nullable ? [Type::null()] : []));
    }

    protected function collapseType(Collection|array $types, string $class, Closure $combine)
    {
        $types = is_array($types) ? collect($types) : $types;

        return match ($class) {
            ArrayType::class => $this->collapseArrayType($types, $combine),
            default => $combine(...$types->all()),
        };
    }

    protected function collapseArrayType(Collection $types, Closure $combine)
    {
        if ($types->every(fn ($type) => $type->isKnownEmpty())) {
            return $types->first()->nullable($types->contains(fn ($type) => $type->isNullable()));
        }

        $dataKeys = $types->map(fn ($type) => array_keys($type->value));
        $requiredKeys = array_values(array_intersect(...$dataKeys->all()));

        $newData = [];
        $optional = [];
        $nullable = $types->contains(fn ($type) => $type->isNullable());

        foreach ($types as $type) {
            foreach ($type->value as $key => $value) {
                $optional[$key] = ($optional[$key] ?? ! in_array($key, $requiredKeys)) || $value->isOptional();

                $newData[$key] ??= [];
                $newData[$key][] = $value;
            }
        }

        foreach ($newData as $key => $value) {
            $newData[$key] = $combine(...$value)->optional($optional[$key]);
        }

        $merged = (new ArrayType($newData))->nullable($nullable);

        return $types->contains(fn ($type) => $type->hasUnknownKeys()) ? $merged->withUnknownKeys() : $merged;
    }

    public function id(): string
    {
        return json_encode($this->types);
    }
}
