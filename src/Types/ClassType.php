<?php

namespace Laravel\Surveyor\Types;

use Laravel\Surveyor\Support\Util;

class ClassType extends AbstractType implements Contracts\Type
{
    public readonly string $value;

    protected array $genericTypes = [];

    protected array $constructorArguments = [];

    public function __construct(string $value)
    {
        $this->value = ltrim($value, '\\');
    }

    public function setConstructorArguments(array $constructorArguments): self
    {
        $this->constructorArguments = $constructorArguments;

        return $this;
    }

    protected ?ArrayType $contents = null;

    /**
     * A collection built from an array whose keys are known.
     */
    public function holding(ArrayType $contents): static
    {
        $copy = clone $this;
        $copy->contents = $contents;

        return $copy;
    }

    public function contents(): ?ArrayType
    {
        return $this->contents;
    }

    public function constructorArguments(): array
    {
        return $this->constructorArguments;
    }

    /** @var list<string>|null */
    protected ?array $columns = null;

    /** @var array<string, Contracts\Type> */
    protected array $assigned = [];

    /**
     * A model loaded with only some of its columns.
     *
     * @param  list<string>|null  $columns
     */
    public function withColumns(?array $columns): static
    {
        if ($columns === $this->columns) {
            return $this;
        }

        $copy = clone $this;
        $copy->columns = $columns;

        return $copy;
    }

    /**
     * @return list<string>|null
     */
    public function columns(): ?array
    {
        return $this->columns;
    }

    /**
     * A model given an attribute its table doesn't have.
     */
    public function withAssigned(string $name, Contracts\Type $type): static
    {
        $copy = clone $this;
        $copy->assigned[$name] = $type;

        return $copy;
    }

    /**
     * @return array<string, Contracts\Type>
     */
    public function assigned(): array
    {
        return $this->assigned;
    }

    /**
     * The type as a declaration would name it, without what was loaded or assigned.
     */
    public function asDeclared(): static
    {
        $copy = clone $this;
        $copy->columns = null;
        $copy->assigned = [];
        $copy->genericTypes = array_map(fn ($type) => $type instanceof self ? $type->asDeclared() : $type, $this->genericTypes);

        return $copy;
    }

    /**
     * The same model with only its own attributes.
     */
    public function withoutRelations(): static
    {
        $copy = clone $this;
        $copy->assigned = array_filter($this->assigned, fn (string $name) => ! method_exists($this->resolved(), $name), ARRAY_FILTER_USE_KEY);

        return $copy;
    }

    protected bool $classString = false;

    /**
     * The same class, standing for its name (Foo::class) rather than an instance.
     */
    public function asClassString(): static
    {
        $copy = clone $this;
        $copy->classString = true;

        return $copy;
    }

    public function isClassString(): bool
    {
        return $this->classString;
    }

    public function setGenericTypes(array $genericTypes): self
    {
        $genericTypes = array_map(fn ($type) => $type ?? Type::mixed(), $genericTypes);

        $this->genericTypes = $genericTypes;

        return $this;
    }

    public function resolved(): string
    {
        return Util::resolveClass($this->value);
    }

    public function id(): string
    {
        $id = $this->resolved();

        if (! empty($this->genericTypes)) {
            $genericIds = array_map(
                fn ($type) => $type->id(),
                $this->genericTypes
            );
            $id .= '<'.implode(',', $genericIds).'>';
        }

        if ($this->contents !== null) {
            $id .= $this->contents->id();
        }

        if ($this->columns !== null) {
            $id .= '['.implode(',', $this->columns).']';
        }

        foreach ($this->assigned as $name => $type) {
            $id .= "+{$name}:{$type->id()}";
        }

        return $this->classString ? "class-string<{$id}>" : $id;
    }

    public function genericTypes(): array
    {
        return $this->genericTypes;
    }

    public function isMoreSpecificThan(Contracts\Type $type): bool
    {
        if (! $type instanceof ClassType) {
            return false;
        }

        if ($this->resolved() !== $type->resolved()) {
            return false;
        }

        return ! empty($this->genericTypes) && empty($type->genericTypes());
    }
}
