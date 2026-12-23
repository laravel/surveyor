<?php

namespace Laravel\Surveyor\Support;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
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
     * The paginate method a call stands for. spatie/laravel-json-api-paginate adds
     * one to every query under a name, and with a kind of paginator, set in its config.
     */
    public static function methodBehind(string $method): string
    {
        $config = config('json-api-paginate');

        if (! is_array($config) || $method !== ($config['method_name'] ?? null) || ! Builder::hasGlobalMacro($method)) {
            return $method;
        }

        return match (true) {
            (bool) ($config['use_cursor_pagination'] ?? false) => 'cursorPaginate',
            (bool) ($config['use_simple_pagination'] ?? false) => 'simplePaginate',
            default => 'paginate',
        };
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
        }

        return new ArrayType([
            'links' => new ArrayType($links),
            'meta' => new ArrayType(array_diff_key($array->value, ['data' => true], array_flip($urls))),
        ]);
    }
}
