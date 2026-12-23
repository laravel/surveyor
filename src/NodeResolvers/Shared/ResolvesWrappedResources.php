<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\NullType;

trait ResolvesWrappedResources
{
    /**
     * Inside another resource, one around null turns into null and one around a
     * relation that isn't loaded is left out. Anywhere else Laravel resolves it
     * as it stands.
     */
    protected function carryAbsence(TypeContract $response, mixed $wrapped): TypeContract
    {
        if (! $wrapped instanceof TypeContract || ! is_subclass_of($this->scope->entityName() ?? '', JsonResource::class)) {
            return $response;
        }

        $response = $wrapped->isNullable() || $wrapped instanceof NullType ? $response->nullable() : $response;

        return $wrapped->isOptional() ? $response->optional() : $response;
    }
}
