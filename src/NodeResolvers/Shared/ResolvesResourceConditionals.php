<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;
use Throwable;

trait ResolvesResourceConditionals
{
    use ResolvesClosureReturnTypes;

    protected static array $conditionalMethods = [
        'when',
        'whenHas',
        'whenNotNull',
        'whenLoaded',
        'whenCounted',
        'whenAggregated',
        'whenPivotLoaded',
        'whenPivotLoadedAs',
        'merge',
        'mergeWhen',
        'mergeUnless',
    ];

    protected function isJsonResource(ClassType $var): bool
    {
        try {
            $className = $this->scope->getUse($var->value) ?? $var->value;

            return class_exists($className) && is_subclass_of($className, JsonResource::class);
        } catch (Throwable $e) {
            return false;
        }
    }

    protected function resolveResourceConditional(ClassType $var, string $method, Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node): TypeContract
    {
        $args = $node->getArgs();

        if ($method === 'merge') {
            return isset($args[0]) ? $this->from($args[0]->value) ?? Type::mixed() : Type::mixed();
        }

        $type = match ($method) {
            'when' => $this->resolveWhen($args),
            'whenHas' => $this->resolveWhenHas($args),
            'whenNotNull' => $this->resolveWhenNotNull($args),
            'whenLoaded' => $this->resolveWhenLoaded($args),
            'whenCounted' => Type::int(),
            'whenAggregated' => Type::mixed(),
            'whenPivotLoaded', 'whenPivotLoadedAs' => $this->resolveWhenPivotLoaded($args),
            'mergeWhen', 'mergeUnless' => $this->resolveMergeWhen($args),
            default => Type::mixed(),
        };

        // Clone before mutating: $type may be a shared instance held by the scope's
        // property store and the model's PropertyResult (see resolveWhenHas / resolveWhenLoaded).
        return (clone $type)->optional();
    }

    /**
     * when($condition, $value, $default = null)
     * The value can be a literal or a closure.
     */
    protected function resolveWhen(array $args): TypeContract
    {
        if (! isset($args[1])) {
            return Type::mixed();
        }

        $valueExpr = $args[1]->value;

        return $this->resolveClosureReturnType($valueExpr) ?? $this->from($valueExpr) ?? Type::mixed();
    }

    /**
     * whenHas($attribute)
     * Returns the model attribute value if present.
     */
    protected function resolveWhenHas(array $args): TypeContract
    {
        if (! isset($args[0])) {
            return Type::mixed();
        }

        $attrName = $this->from($args[0]->value);

        if ($attrName instanceof StringType && $attrName->value !== null) {
            $property = $this->scope->state()->properties()->get($attrName->value);

            if ($property) {
                return $property;
            }
        }

        return Type::mixed();
    }

    /**
     * whenNotNull($value)
     */
    protected function resolveWhenNotNull(array $args): TypeContract
    {
        if (! isset($args[0])) {
            return Type::mixed();
        }

        return $this->from($args[0]->value) ?? Type::mixed();
    }

    /**
     * whenLoaded($relation)
     * Returns the relation value if eager-loaded.
     */
    protected function resolveWhenLoaded(array $args): TypeContract
    {
        if (! isset($args[0])) {
            return Type::mixed();
        }

        $relationName = $this->from($args[0]->value);
        $relation = $relationName instanceof StringType && $relationName->value !== null
            ? $this->scope->state()->properties()->get($relationName->value)
            : null;

        if (! isset($args[1])) {
            return $relation ?? Type::mixed();
        }

        $value = $this->resolveClosureReturnType($args[1]->value) ?? $this->from($args[1]->value) ?? Type::mixed();

        // Laravel hands back null for a relation that loaded as null, without asking for the value.
        return $relation === null || $relation->isNullable() ? Type::either($value, Type::null()) : $value;
    }

    /**
     * whenPivotLoaded($table, $value) / whenPivotLoadedAs($accessor, $table, $value)
     */
    protected function resolveWhenPivotLoaded(array $args): TypeContract
    {
        // The last argument is the value (closure or literal)
        $valueArg = end($args);

        if (! $valueArg) {
            return Type::mixed();
        }

        return $this->resolveClosureReturnType($valueArg->value) ?? $this->from($valueArg->value) ?? Type::mixed();
    }

    /**
     * mergeWhen($condition, $array)
     * Each key in $array becomes optional in the parent.
     */
    protected function resolveMergeWhen(array $args): TypeContract
    {
        if (! isset($args[1])) {
            return Type::mixed();
        }

        $valueExpr = $args[1]->value;

        $resolved = $this->resolveClosureReturnType($valueExpr) ?? $this->from($valueExpr);

        if (! $resolved instanceof ArrayType) {
            return $resolved ?? Type::mixed();
        }

        // Mark each value in the array as optional. Clone first — these may be
        // shared instances from the scope's property store.
        $optionalValues = [];

        foreach ($resolved->value as $key => $value) {
            if ($value instanceof TypeContract) {
                $optionalValues[$key] = (clone $value)->optional();
            } else {
                $optionalValues[$key] = $value;
            }
        }

        return new ArrayType($optionalValues);
    }
}
