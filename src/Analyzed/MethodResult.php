<?php

namespace Laravel\Surveyor\Analyzed;

use Laravel\Surveyor\Concerns\HasIgnoreMarker;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\Type;

class MethodResult
{
    use HasIgnoreMarker;

    /** @var array<string, TypeContract> */
    protected array $parameters = [];

    /** @var array<array{type: TypeContract, lineNumber: int, declared: bool}> */
    protected array $returnTypes = [];

    /** @var array<string, array<string, array>> */
    protected array $validationRules = [];

    /** What the method hands to Inertia::share(), however deep in its body. */
    protected ?ArrayType $sharedProps = null;

    protected bool $modelRelation = false;

    public function __construct(
        protected readonly string $name,
    ) {
        //
    }

    public function name(): string
    {
        return $this->name;
    }

    public function parameters(): array
    {
        return $this->parameters;
    }

    public function validationRules(): array
    {
        return $this->validationRules;
    }

    public function sharedProps(): ?ArrayType
    {
        return $this->sharedProps;
    }

    public function addSharedProps(ArrayType $props): void
    {
        $known = $this->sharedProps ?? new ArrayType([]);
        $value = $known->value;

        foreach ($props->value as $key => $type) {
            $value[$key] = isset($value[$key]) ? Type::either($value[$key], $type) : $type;
        }

        $this->sharedProps = (new ArrayType($value))->withUnknownKeys($known->hasUnknownKeys() || $props->hasUnknownKeys());
    }

    public function returnType(): TypeContract
    {
        // The model inspector calls the relation, so it knows more than its body shows.
        foreach ($this->modelRelation ? $this->returnTypes : [] as ['type' => $type]) {
            if ($type instanceof ClassType && isset($type->genericTypes()['TRelatedModel'])) {
                return $type;
            }
        }

        return Type::returned($this->returnTypes);
    }

    public function flagAsModelRelation(): void
    {
        $this->modelRelation = true;
    }

    public function isModelRelation(): bool
    {
        return $this->modelRelation;
    }

    public function addValidationRule(string $key, array $rules): void
    {
        $this->validationRules[$key] = $rules;
    }

    public function addReturnType(TypeContract $type, int $lineNumber, bool $declared = false): void
    {
        $this->returnTypes[] = [
            'type' => $type,
            'lineNumber' => $lineNumber,
            'declared' => $declared,
        ];
    }

    /**
     * @return array<array{type: TypeContract, lineNumber: int, declared: bool}>
     */
    public function returnTypes(): array
    {
        return $this->returnTypes;
    }

    public function addParameter(string $name, TypeContract $type): void
    {
        $this->parameters[$name] = $type;
    }
}
