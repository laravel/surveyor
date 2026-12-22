<?php

namespace Laravel\Surveyor\Types\Entities;

use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\Type;

class ResourceResponse extends ClassType
{
    /**
     * @param  bool  $isCollection  Whether data describes each element rather than the complete payload.
     */
    public function __construct(
        public readonly string $resourceClass,
        public readonly TypeContract $data,
        public readonly bool $isCollection = false,
        public readonly ?string $wrap = 'data',
        public readonly ?TypeContract $additional = null,
        ?string $responseClass = null,
        public readonly bool $preserveKeys = false,
    ) {
        parent::__construct($responseClass ?? $resourceClass);
    }

    public function withAdditional(ArrayType $additional): self
    {
        $copy = new self(
            $this->resourceClass,
            $this->data,
            $this->isCollection,
            $this->wrap,
            $this->additional instanceof ArrayType ? $this->additional->mergedWith($additional) : $additional,
            $this->value,
            $this->preserveKeys,
        );

        return $copy->nullable($this->isNullable())->optional($this->isOptional());
    }

    /**
     * The resolved data before response wrapping and additional fields.
     */
    public function payload(): TypeContract
    {
        return $this->isCollection
            ? Type::arrayShape($this->preserveKeys ? Type::union(Type::int(), Type::string()) : Type::int(), $this->data)
            : clone $this->data;
    }

    public function id(): string
    {
        $id = $this->resourceClass.'::'.$this->data->id().($this->additional === null ? '' : '+'.$this->additional->id());

        return $this->isCollection ? $id.'[]' : $id;
    }

    public function isMoreSpecificThan(TypeContract $type): bool
    {
        return $type::class === ClassType::class
            && $this->resolved() === $type->resolved();
    }
}
