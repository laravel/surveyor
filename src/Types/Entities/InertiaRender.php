<?php

namespace Laravel\Surveyor\Types\Entities;

use Illuminate\Http\Response;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;

class InertiaRender extends ClassType implements TypeContract
{
    public function __construct(
        public readonly string $view,
        public readonly TypeContract $data,
        string $class = 'Inertia\Response',
    ) {
        parent::__construct($class);
    }

    public function sent(): self
    {
        return new self($this->view, $this->data, Response::class);
    }

    public function id(): string
    {
        return $this->view.'::'.$this->data->id();
    }
}
