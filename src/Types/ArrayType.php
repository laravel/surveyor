<?php

namespace Laravel\Surveyor\Types;

class ArrayType extends AbstractType implements Contracts\Type
{
    /**
     * An empty value means either "contents unknown" (a declared `array`) or
     * "really empty" (a literal `[]`). Only the first should give way to a
     * keyed branch; dropping the second makes keys that a branch leaves out
     * look as if they were always there.
     */
    protected bool $knownEmpty = false;

    protected bool $undescribed = false;

    protected bool $open = false;

    public function __construct(public readonly array $value)
    {
        //
    }

    public function asKnownEmpty(): static
    {
        $copy = clone $this;
        $copy->knownEmpty = true;

        return $copy;
    }

    public function isKnownEmpty(): bool
    {
        return $this->knownEmpty && $this->value === [];
    }

    /**
     * An array declared without its contents, which may turn out to be a list
     * or a keyed array.
     */
    public static function undescribed(): self
    {
        $array = new self([]);
        $array->undescribed = true;

        return $array;
    }

    public function isUndescribed(): bool
    {
        return $this->undescribed;
    }

    /**
     * The same array, known to hold more than the keys listed.
     */
    public function withUnknownKeys(bool $open = true): static
    {
        $copy = clone $this;
        $copy->open = $open;

        return $copy;
    }

    /**
     * As array_merge_recursive() joins the two, which keeps both sides of a nested array.
     */
    public function mergedWith(ArrayType $other): self
    {
        $merged = $this->value;

        foreach ($other->value as $key => $type) {
            $merged[$key] = ($merged[$key] ?? null) instanceof self && $type instanceof self
                ? $merged[$key]->mergedWith($type)
                : $type;
        }

        return (new self($merged))->withUnknownKeys($this->open || $other->hasUnknownKeys());
    }

    /**
     * Whether every key can be missing at once. PHP sends that as [], not {}.
     */
    public function mayBeEmpty(): bool
    {
        if ($this->value === [] || $this->isList()) {
            return false;
        }

        foreach ($this->value as $type) {
            if (! $type->isOptional()) {
                return false;
            }
        }

        return true;
    }

    public function hasUnknownKeys(): bool
    {
        return $this->open;
    }

    public function keys(): array
    {
        return array_keys($this->value);
    }

    public function keyType(): Contracts\Type
    {
        $types = array_keys($this->value);

        if (count($types) === 0) {
            return Type::union(Type::string(), Type::int());
        }

        return Type::union(...array_map(fn ($type) => Type::from($type), $types));
    }

    public function valueType(): Contracts\Type
    {
        $types = array_values($this->value);

        if (count($types) === 0) {
            return Type::mixed();
        }

        return Type::union(...$types);
    }

    public function isMoreSpecificThan(Contracts\Type $type): bool
    {
        if ($type instanceof ArrayShapeType && $this->value !== []) {
            return true;
        }

        // A keyed branch or a literal [] replaces an array of unknown contents, such
        // as a declared `array` return. Nothing replaces a literal [], since it says
        // the keys of the other branches may be missing.
        if ($type instanceof ArrayType && $type->value === []) {
            return ! $type->isKnownEmpty() && ($this->value !== [] || $this->isKnownEmpty());
        }

        return false;
    }

    public function isList(): bool
    {
        return array_is_list($this->value);
    }

    public function id(): string
    {
        return $this->isKnownEmpty() ? 'empty' : json_encode($this->value).($this->open ? '+' : '').($this->mayBeEmpty() ? '?' : '');
    }
}
