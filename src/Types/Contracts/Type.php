<?php

namespace Laravel\Surveyor\Types\Contracts;

interface Type
{
    public function isOptional(): bool;

    public function isNullable(): bool;

    public function required(bool $required = true): static;

    public function optional(bool $optional = true): static;

    public function nullable(bool $nullable = true): static;

    public function isMoreSpecificThan(Type $type): bool;

    public function id(): string;

    public function toString(): string;
}
