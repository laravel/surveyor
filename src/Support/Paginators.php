<?php

namespace Laravel\Surveyor\Support;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\NullType;
use Laravel\Surveyor\Types\Type;

class Paginators
{
    /**
     * @phpstan-assert-if-true ClassType $type
     */
    public static function isPaginator(?TypeContract $type): bool
    {
        return $type instanceof ClassType && ! $type->isClassString()
            && (is_a($type->resolved(), Paginator::class, true) || is_a($type->resolved(), CursorPaginator::class, true));
    }

    public static function item(ClassType $paginator): TypeContract
    {
        $generics = array_values($paginator->genericTypes());

        return $generics === [] ? Type::mixed() : end($generics);
    }

    /**
     * What the macro of spatie/laravel-json-api-paginate returns, which it
     * decides from its config while the request runs.
     */
    public static function fromMacro(ClassType $query, string $method): ?ClassType
    {
        if (config('json-api-paginate.method_name') !== $method) {
            return null;
        }

        $class = match (true) {
            (bool) config('json-api-paginate.use_cursor_pagination') => \Illuminate\Pagination\CursorPaginator::class,
            (bool) config('json-api-paginate.use_simple_pagination') => \Illuminate\Pagination\Paginator::class,
            default => LengthAwarePaginator::class,
        };

        $models = array_filter($query->genericTypes(), fn ($type) => $type instanceof ClassType && is_a($type->resolved(), Model::class, true));

        return (new ClassType($class))->setGenericTypes([Type::int(), array_values($models)[0] ?? Type::mixed()]);
    }

    /**
     * The array of a paginator, with what its docblocks leave open filled in.
     */
    public static function described(ClassType $paginator, ArrayType $array): ArrayType
    {
        $described = $array->value;

        if (isset($described['data'])) {
            $described['data'] = Type::arrayShape(Type::int(), self::item($paginator));
        }

        if (isset($described['links'])) {
            $described['links'] = Type::arrayShape(Type::int(), new ArrayType([
                'url' => Type::string()->nullable(),
                'label' => Type::string(),
                // Laravel 11 doesn't send it.
                'page' => Type::int()->nullable()->optional(),
                'active' => Type::bool(),
            ]));
        }

        return new ArrayType($described);
    }

    /**
     * What a resource collection sends next to its data when it holds a paginator.
     */
    public static function resourceInformation(ArrayType $array, bool $withoutNull = false): ArrayType
    {
        $urls = ['first' => 'first_page_url', 'last' => 'last_page_url', 'prev' => 'prev_page_url', 'next' => 'next_page_url'];

        $links = array_map(fn ($key) => $array->value[$key] ?? Type::null(), $urls);

        if ($withoutNull) {
            $links = array_filter($links, fn ($type) => ! $type instanceof NullType);
            $links = array_map(fn ($type) => $type->isNullable() ? $type->nullable(false)->optional() : $type, $links);
            $canBeEmpty = array_filter($links, fn ($type) => ! $type->isOptional()) === [];
        }

        return new ArrayType([
            // Without a single link, PHP sends an empty list in place of the object.
            'links' => $canBeEmpty ?? false ? Type::either(new ArrayType($links), Type::array([])) : new ArrayType($links),
            'meta' => new ArrayType(array_diff_key($array->value, ['data' => true], array_flip($urls))),
        ]);
    }
}
