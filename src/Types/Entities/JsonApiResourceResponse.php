<?php

namespace Laravel\Surveyor\Types\Entities;

use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;

class JsonApiResourceResponse extends ClassType
{
    public function __construct(
        public readonly string $resourceClass,
        public readonly ?TypeContract $attributes = null,
        public readonly ?TypeContract $relationships = null,
        public readonly ?TypeContract $links = null,
        public readonly ?TypeContract $meta = null,
        public readonly bool $isCollection = false,
        public readonly ?TypeContract $additional = null,
    ) {
        parent::__construct($resourceClass);
    }

    public function withAdditional(ArrayType $additional): self
    {
        $copy = new self(
            $this->resourceClass,
            $this->attributes,
            $this->relationships,
            $this->links,
            $this->meta,
            $this->isCollection,
            $this->additional instanceof ArrayType ? $this->additional->mergedWith($additional) : $additional,
        );

        return $copy->nullable($this->isNullable())->optional($this->isOptional());
    }

    public function id(): string
    {
        $id = 'jsonapi:'.$this->resourceClass;

        if ($this->attributes) {
            $id .= '::attrs:'.$this->attributes->id();
        }

        if ($this->additional) {
            $id .= '::with:'.$this->additional->id();
        }

        return $this->isCollection ? $id.'[]' : $id;
    }
}
