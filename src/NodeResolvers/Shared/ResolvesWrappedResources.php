<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Surveyor\Analyzer\ArrayableResolver;
use Laravel\Surveyor\Support\Paginators;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\Entities\JsonApiResourceResponse;
use Laravel\Surveyor\Types\Entities\ResourceResponse;
use Laravel\Surveyor\Types\NullType;

trait ResolvesWrappedResources
{
    protected function omitsNullLinks(ResourceResponse|JsonApiResourceResponse $response): bool
    {
        return is_subclass_of($response->resourceClass, 'TiMacDonald\\JsonApi\\JsonApiResource');
    }

    /**
     * Inside another resource, one around null turns into null and one around a
     * relation that isn't loaded is left out. Anywhere else Laravel resolves it
     * as it stands.
     */
    protected function carryAbsence(TypeContract $response, mixed $wrapped): TypeContract
    {
        if (($response instanceof ResourceResponse || $response instanceof JsonApiResourceResponse) && $response->isCollection && Paginators::isPaginator($wrapped)) {
            $array = app(ArrayableResolver::class)->resolve($wrapped);
            $response = $array instanceof ArrayType ? $response->withAdditional(Paginators::resourceInformation($array, withoutNull: $this->omitsNullLinks($response))) : $response;
        }

        if (! $wrapped instanceof TypeContract || ! is_subclass_of($this->scope->entityName() ?? '', JsonResource::class)) {
            return $response;
        }

        $response = $wrapped->isNullable() || $wrapped instanceof NullType ? $response->nullable() : $response;

        return $wrapped->isOptional() ? $response->optional() : $response;
    }
}
