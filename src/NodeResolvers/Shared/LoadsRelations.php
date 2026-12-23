<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Closure;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use Laravel\Surveyor\Analyzer\ModelAnalyzer;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

/**
 * What with(), load(), withCount() and the like put on the models they are
 * asked for. A relation loaded whole is already part of the model's type, so
 * only one loaded with some columns, counts or relations of its own is kept.
 */
trait LoadsRelations
{
    use SelectsColumns;

    /** @var list<string> */
    protected static array $loadingMethods = ['with', 'load', 'loadMissing'];

    /** @var array<string, string> */
    protected static array $aggregateMethods = [
        'withCount' => 'count', 'loadCount' => 'count',
        'withExists' => 'exists', 'loadExists' => 'exists',
        'withSum' => 'sum', 'loadSum' => 'sum',
        'withAvg' => 'avg', 'loadAvg' => 'avg',
        'withMin' => 'min', 'loadMin' => 'min',
        'withMax' => 'max', 'loadMax' => 'max',
    ];

    protected function withLoadedRelations(ClassType $receiver, string $method, Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, TypeContract $result): TypeContract
    {
        if ($node->isFirstClassCallable() || ! $this->loadsRelations($method) || ! $this->holdsModels($receiver->resolved())) {
            return $result;
        }

        $loaded = $this->mapModels($result, fn (ClassType $model) => $this->loadedBy($model, $method, $node->getArgs()));

        // These change the object they are called on, so a variable holding it has them too.
        if ($loaded !== $result && ! $node instanceof Node\Expr\StaticCall && $node->var instanceof Node\Expr\Variable
            && is_string($node->var->name) && $node->var->name !== 'this' && $loaded instanceof ClassType && $loaded->resolved() === $receiver->resolved()) {
            $this->scope->state()->add($node->var, $loaded);
        }

        return $loaded;
    }

    protected function loadsRelations(string $method): bool
    {
        return in_array($method, static::$loadingMethods, true) || isset(static::$aggregateMethods[$method]);
    }

    protected function holdsModels(string $class): bool
    {
        foreach ([Model::class, Builder::class, Relation::class, EloquentCollection::class, Paginator::class] as $holder) {
            if (is_a($class, $holder, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<Node\Arg>  $args
     */
    protected function loadedBy(ClassType $model, string $method, array $args): ClassType
    {
        if (isset(static::$aggregateMethods[$method])) {
            return $this->withAggregates($model, static::$aggregateMethods[$method], $args);
        }

        foreach ($this->relationsAskedFor($args) as [$path, $constraint]) {
            [$path, $columns] = [...explode(':', $path, 2), null];

            $model = $this->withRelation($model, explode('.', $path), function (TypeContract $type) use ($columns, $constraint) {
                if ($columns !== null) {
                    $type = $this->selecting($type, $this->attributesNamed(array_map(trim(...), explode(',', $columns))));
                }

                return $constraint === null ? $type : $this->constrained($type, $constraint);
            });
        }

        return $model;
    }

    /**
     * @param  array<Node\Arg>  $args
     * @return list<array{string, Node\Expr\Closure|Node\Expr\ArrowFunction|null}>
     */
    protected function relationsAskedFor(array $args, string $prefix = ''): array
    {
        $closure = $args[1]->value ?? null;

        if (($args[0]->value ?? null) instanceof Node\Scalar\String_ && ($closure instanceof Node\Expr\Closure || $closure instanceof Node\Expr\ArrowFunction)) {
            return [[$args[0]->value->value, $closure]];
        }

        $relations = [];

        foreach ($args as $arg) {
            $items = $arg->value instanceof Node\Expr\Array_ ? $arg->value->items : [new Node\ArrayItem($arg->value)];

            foreach ($items as $item) {
                if ($item->unpack) {
                    continue;
                }

                $value = $item->value;

                if ($item->key === null) {
                    if ($value instanceof Node\Scalar\String_) {
                        $relations[] = [$prefix.$value->value, null];
                    }

                    continue;
                }

                if (! $item->key instanceof Node\Scalar\String_) {
                    continue;
                }

                $name = $prefix.$item->key->value;

                if ($value instanceof Node\Expr\Array_) {
                    array_push($relations, [$name, null], ...$this->relationsAskedFor([new Node\Arg($value)], explode(':', $name)[0].'.'));
                } else {
                    $relations[] = [$name, $value instanceof Node\Expr\Closure || $value instanceof Node\Expr\ArrowFunction ? $value : null];
                }
            }
        }

        return $relations;
    }

    /**
     * @param  list<string>  $path
     * @param  Closure(TypeContract): TypeContract  $change
     */
    protected function withRelation(ClassType $model, array $path, Closure $change): ClassType
    {
        $name = array_shift($path);

        if (! method_exists($model->resolved(), $name)) {
            return $model;
        }

        $type = $model->assigned()[$name] ?? $this->relatedType($model, $name);

        if ($type === null) {
            return $model;
        }

        $changed = $path === []
            ? $change($type)
            : $this->mapModels($type, fn (ClassType $related) => $this->withRelation($related, $path, $change));

        return $changed === $type ? $model : $model->withAssigned($name, $changed);
    }

    protected function relatedType(ClassType $model, string $name): ?TypeContract
    {
        $type = $this->reflector->propertyType($name, $model);

        if ($type === null || $type instanceof MixedType) {
            return null;
        }

        /** @var class-string<Model> $class */
        $class = $model->resolved();
        $pivot = app(ModelAnalyzer::class)->pivotShape($class, $name);

        return $pivot === null ? $type : $this->mapModels($type, function (ClassType $related) use ($pivot) {
            foreach ($pivot->value as $accessor => $shape) {
                $related = $related->withAssigned($accessor, $shape);
            }

            return $related;
        });
    }

    /**
     * What a closure given with a relation asks of its query.
     */
    protected function constrained(TypeContract $type, Node\Expr\Closure|Node\Expr\ArrowFunction $closure): TypeContract
    {
        $query = $closure->params[0]->var ?? null;

        if (! $query instanceof Node\Expr\Variable || ! is_string($query->name)) {
            return $type;
        }

        $statements = $closure instanceof Node\Expr\ArrowFunction ? [new Node\Stmt\Expression($closure->expr)] : $closure->stmts;

        foreach ($statements as $statement) {
            $calls = [];
            $expr = $statement instanceof Node\Stmt\Expression || $statement instanceof Node\Stmt\Return_ ? $statement->expr : null;

            while ($expr instanceof Node\Expr\MethodCall && $expr->name instanceof Node\Identifier && ! $expr->isFirstClassCallable()) {
                array_unshift($calls, $expr);
                $expr = $expr->var;
            }

            if (! $expr instanceof Node\Expr\Variable || $expr->name !== $query->name) {
                continue;
            }

            foreach ($calls as $call) {
                /** @var Node\Identifier $name */
                $name = $call->name;

                $type = match (true) {
                    $name->name === 'select' => $this->selecting($type, $this->columnNames($call->getArgs())),
                    $name->name === 'addSelect' => $this->selecting($type, null),
                    $this->loadsRelations($name->name) => $this->mapModels($type, fn (ClassType $model) => $this->loadedBy($model, $name->name, $call->getArgs())),
                    default => $type,
                };
            }
        }

        return $type;
    }

    /**
     * @param  array<Node\Arg>  $args
     */
    protected function withAggregates(ClassType $model, string $function, array $args): ClassType
    {
        $column = null;

        if (! in_array($function, ['count', 'exists'], true)) {
            $column = $args[1]->value ?? null;

            if (! $column instanceof Node\Scalar\String_) {
                return $model;
            }

            $args = [$args[0]];
            $column = $column->value;
        }

        foreach ($this->relationsAskedFor($args) as [$relation]) {
            $alias = preg_match('/^(\w+)\s+as\s+(\w+)$/i', $relation, $parts) ? $parts[2] : null;
            $relation = $parts[1] ?? $relation;

            if (! method_exists($model->resolved(), $relation)) {
                continue;
            }

            $name = $alias ?? Str::snake((string) preg_replace('/[^[:alnum:][:space:]_]/u', '', trim("{$relation} {$function} {$column}")));
            $known = $this->reflector->propertyType($name, $model);

            $model = $model->withAssigned($name, $known !== null && ! $known instanceof MixedType ? $known->required() : match ($function) {
                'count' => Type::int(),
                'exists' => Type::bool(),
                // Whether a total comes back as a number or a string depends on the database and the column.
                default => Type::union(Type::int(), Type::string())->nullable(),
            });
        }

        return $model;
    }
}
