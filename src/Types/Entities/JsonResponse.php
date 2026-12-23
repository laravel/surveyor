<?php

namespace Laravel\Surveyor\Types\Entities;

use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;

class JsonResponse extends ClassType
{
    /**
     * @param  bool  $sentByResource  Whether the resource in data builds the response itself, wrap key and all, rather than being encoded as it stands.
     */
    public function __construct(
        public readonly TypeContract $data,
        public readonly ?int $status = null,
        public readonly bool $sentByResource = false,
        string $class = \Illuminate\Http\JsonResponse::class,
    ) {
        parent::__construct($class);
    }

    public function withStatus(?int $status): self
    {
        return new self($this->data, $status, $this->sentByResource, $this->value);
    }

    public function id(): string
    {
        return implode(':', [parent::id(), $this->sentByResource ? 'resource' : 'json', $this->status ?? '', $this->data->id()]);
    }

    public function isMoreSpecificThan(TypeContract $type): bool
    {
        return $type::class === ClassType::class && is_a($this->resolved(), $type->resolved(), true);
    }
}
