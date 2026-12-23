<?php

namespace Laravel\Surveyor\Support;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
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
     * What a resource collection sends next to its data when it holds a paginator.
     */
    public static function resourceInformation(ArrayType $array): ArrayType
    {
        $urls = ['first' => 'first_page_url', 'last' => 'last_page_url', 'prev' => 'prev_page_url', 'next' => 'next_page_url'];

        $links = array_map(fn ($key) => $array->value[$key] ?? Type::null(), $urls);

        return new ArrayType([
            'links' => new ArrayType($links),
            'meta' => new ArrayType(array_diff_key($array->value, ['data' => true], array_flip($urls))),
        ]);
    }
}
