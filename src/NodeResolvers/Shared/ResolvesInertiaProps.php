<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\Entities\InertiaProp;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

trait ResolvesInertiaProps
{
    /**
     * What Inertia::defer() and its siblings make, whether called on the facade or on inertia().
     */
    protected function inertiaPropFrom(string $method, Node\Expr\CallLike $node): ?TypeContract
    {
        $class = match ($method) {
            'defer' => 'Inertia\\DeferProp',
            'optional' => 'Inertia\\OptionalProp',
            'lazy' => 'Inertia\\LazyProp',
            'always' => 'Inertia\\AlwaysProp',
            'merge', 'deepMerge' => 'Inertia\\MergeProp',
            'once' => 'Inertia\\OnceProp',
            'scroll' => 'Inertia\\ScrollProp',
            default => null,
        };

        if ($class === null || $node->isFirstClassCallable()) {
            return null;
        }

        $args = $node->getArgs();

        // Every helper takes its value first, either directly or as a callback.
        $value = $args === []
            ? Type::mixed()
            : ($this->resolveClosureReturnType($args[0]->value) ?? $this->from($args[0]->value) ?? Type::mixed());

        $prop = new InertiaProp($class, $value);

        // These are left out of the first page load until asked for.
        return in_array($method, ['defer', 'optional', 'lazy'], true) ? $prop->optional() : $prop;
    }
}
