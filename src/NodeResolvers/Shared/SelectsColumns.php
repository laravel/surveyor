<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\IntersectionType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use PhpParser\Node;

/**
 * A query that asks for some columns gives models without the others.
 */
trait SelectsColumns
{
    use ResolvesArraySubsets, ResolvesJsonResponses;

    /** @var array<string, int> */
    protected static array $columnArguments = [
        'get' => 0, 'first' => 0, 'firstOrFail' => 0, 'sole' => 0, 'all' => 0,
        'find' => 1, 'findOrFail' => 1, 'findMany' => 1,
        'paginate' => 1, 'simplePaginate' => 1, 'cursorPaginate' => 1,
    ];

    protected function withSelectedColumns(ClassType $query, string $method, Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, TypeContract $result): TypeContract
    {
        $isSelect = in_array($method, ['select', 'addSelect'], true);

        if ($node->isFirstClassCallable() || (! $isSelect && ! isset(static::$columnArguments[$method]))) {
            return $result;
        }

        $class = $query->resolved();

        if (! is_a($class, Builder::class, true) && ! is_a($class, Relation::class, true)
            && ! ($node instanceof Node\Expr\StaticCall && is_subclass_of($class, Model::class))) {
            return $result;
        }

        $before = $this->columnsOf($query);

        if ($isSelect) {
            $columns = $this->columnNames($node->getArgs());

            if ($method === 'addSelect') {
                $columns = $before === null || $columns === null ? null : [...$before, ...$columns];
            }

            return $this->selecting($result, $columns);
        }

        $columns = $this->namedArgument($node->getArgs(), 'columns', static::$columnArguments[$method]);

        // Once a query has its own select(), Laravel ignores the columns asked for here.
        return $before !== null || $columns === null
            ? $result
            : $this->selecting($result, $this->columnNames([new Node\Arg($columns)]));
    }

    /**
     * The attributes a list of columns gives, or null when it can't tell or asks for them all.
     *
     * @param  array<Node\Arg>  $args
     * @return list<string>|null
     */
    protected function columnNames(array $args): ?array
    {
        return $this->attributesNamed($this->requestedKeys($args) ?? []);
    }

    /**
     * @param  list<string>  $columns
     * @return list<string>|null
     */
    protected function attributesNamed(array $columns): ?array
    {
        $names = [];

        foreach ($columns as $column) {
            $name = preg_match('/^[\w.]+\s+as\s+(\w+)$/i', $column, $alias) ? $alias[1] : last(explode('.', $column));

            if (! preg_match('/^\w+$/', $name)) {
                return null;
            }

            $names[] = $name;
        }

        return $names === [] ? null : array_values(array_unique($names));
    }

    /**
     * @return list<string>|null
     */
    protected function columnsOf(ClassType $type): ?array
    {
        if (is_subclass_of($type->resolved(), Model::class)) {
            return $type->columns();
        }

        $first = collect($type->genericTypes())->first(fn ($generic) => $generic instanceof ClassType);

        return $first === null ? null : $this->columnsOf($first);
    }

    /**
     * @param  list<string>|null  $columns
     */
    protected function selecting(TypeContract $type, ?array $columns): TypeContract
    {
        return $this->mapModels($type, fn (ClassType $model) => $model->withColumns($columns));
    }

    /**
     * Changes the model a type stands for, whether alone, in a collection or behind a query.
     *
     * @param  Closure(ClassType): ClassType  $change
     */
    protected function mapModels(TypeContract $type, Closure $change): TypeContract
    {
        if ($type instanceof UnionType || $type instanceof IntersectionType) {
            $members = array_map(fn ($member) => $this->mapModels($member, $change), $type->types);

            if ($members === $type->types) {
                return $type;
            }

            return ($type instanceof UnionType ? Type::either(...$members) : new IntersectionType($members))->nullable($type->isNullable());
        }

        if (! $type instanceof ClassType) {
            return $type;
        }

        if (is_subclass_of($type->resolved(), Model::class)) {
            return $change($type);
        }

        $generics = $type->genericTypes();

        // A relation also names the model it belongs to, which the query doesn't return.
        foreach ($generics as $key => $generic) {
            $changed = $this->mapModels($generic, $change);

            if ($changed !== $generic) {
                $generics[$key] = $changed;

                return (clone $type)->setGenericTypes($generics);
            }
        }

        return $type;
    }
}
