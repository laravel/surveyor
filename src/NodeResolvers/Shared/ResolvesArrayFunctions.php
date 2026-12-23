<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Laravel\Surveyor\Support\Iterables;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\IntType;
use Laravel\Surveyor\Types\NullType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use PhpParser\Node;

/**
 * PHP declares these as returning just "array" or "mixed".
 */
trait ResolvesArrayFunctions
{
    use ResolvesClosureReturnTypes;

    protected function resolveArrayFunction(string $name, Node\Expr\FuncCall $node): ?TypeContract
    {
        if ($node->isFirstClassCallable()) {
            return null;
        }

        $args = $node->getArgs();

        // Named and spread arguments can't be matched up by position.
        if ($args === [] || array_filter($args, fn ($arg) => $arg->unpack || $arg->name !== null) !== []) {
            return null;
        }

        return match ($name) {
            'array_map' => count($args) < 2 ? null : $this->mappedArray($args),
            'array_filter' => $this->filteredArray($args),
            'array_values' => $this->listOfValues($this->from($args[0]->value)),
            'array_keys' => $this->listOfKeys($this->from($args[0]->value)),
            'array_merge', 'array_replace' => $this->mergedArrays(array_map(
                fn ($arg) => $this->reflector->preferReturnedLiteral($arg->value, $this->from($arg->value)),
                array_values(array_filter($args, fn ($arg) => ! $this->callsItself($arg->value))),
            )),
            'array_slice', 'array_unique', 'array_diff', 'array_diff_key', 'array_intersect', 'array_intersect_key' => $this->someOf($this->from($args[0]->value)),
            'array_reverse' => $this->reordered($this->from($args[0]->value)),
            'array_fill_keys' => $this->filledArray($args),
            'array_column' => $this->column($args),
            'iterator_to_array' => $this->shapeOf($this->from($args[0]->value)),
            'explode', 'str_split', 'mb_str_split' => Type::arrayShape(Type::int(), Type::string()),
            'max', 'min' => $this->oneOf($args),
            default => null,
        };
    }

    /**
     * What a method gets from calling itself is only more of what it adds anyway.
     */
    protected function callsItself(Node\Expr $expr): bool
    {
        return $expr instanceof Node\Expr\MethodCall
            && $expr->var instanceof Node\Expr\Variable
            && $expr->var->name === 'this'
            && $expr->name instanceof Node\Identifier
            && $expr->name->name === $this->scope->methodName();
    }

    /**
     * @param  list<Node\Arg>  $args
     */
    protected function mappedArray(array $args): ?TypeContract
    {
        $sources = array_map(fn ($arg) => $this->from($arg->value), array_slice($args, 1));
        $parts = array_map(Iterables::parts(...), $sources);
        $items = array_map(fn ($part) => $part[1] ?? Type::mixed(), $parts);
        $source = $sources[0];

        // Each key of a described array gets its own answer from the callback.
        if (count($sources) === 1 && $source instanceof ArrayType && ! $source->isList() && ! $source->hasUnknownKeys()) {
            return new ArrayType(array_map(
                fn ($value) => ($this->calledBack($args[0]->value, [$value]) ?? Type::mixed())->optional($value->isOptional()),
                $source->value,
            ));
        }

        $returned = $this->calledBack($args[0]->value, $items) ?? Type::mixed();

        // Going through several arrays at once numbers the results again.
        return Type::arrayShape(
            count($sources) > 1 ? Type::int() : ($parts[0][0] ?? Iterables::anyKey()),
            Iterables::widen($returned),
        );
    }

    /**
     * @param  list<TypeContract>  $arguments
     */
    protected function calledBack(Node\Expr $callback, array $arguments): ?TypeContract
    {
        return $this->resolveClosureReturnType($callback, $arguments) ?? $this->castFunction($callback);
    }

    protected function castFunction(Node\Expr $callback): ?TypeContract
    {
        $name = match (true) {
            $callback instanceof Node\Scalar\String_ => $callback->value,
            $callback instanceof Node\Expr\FuncCall && $callback->isFirstClassCallable() && $callback->name instanceof Node\Name => $callback->name->toString(),
            default => null,
        };

        if ($name === null || ! function_exists($name)) {
            return null;
        }

        return Type::union(...$this->reflector->functionReturnType($name));
    }

    /**
     * @param  list<Node\Arg>  $args
     */
    protected function filteredArray(array $args): ?TypeContract
    {
        $source = $this->from($args[0]->value);
        // Without a callback, null is among what gets removed.
        $kept = fn (TypeContract $type) => count($args) === 1 ? Type::withoutNull($type) : $type;

        if ($source instanceof ArrayType && $source->value !== [] && ! $source->isList()) {
            return (new ArrayType(array_map(fn ($type) => $kept(Type::from($type))->optional(), $source->value)))
                ->withUnknownKeys($source->hasUnknownKeys());
        }

        $some = $this->someOf($source);
        $parts = Iterables::parts($some);

        return $parts === null ? $some : Type::arrayShape($parts[0], $kept($parts[1]));
    }

    /**
     * Some of the items under the keys they had, which leaves gaps in a list.
     */
    protected function someOf(?TypeContract $source): ?TypeContract
    {
        if ($source instanceof ArrayType && $source->value !== [] && ! $source->isList()) {
            return (new ArrayType(array_map(fn ($type) => Type::from($type)->optional(), $source->value)))
                ->withUnknownKeys($source->hasUnknownKeys());
        }

        $parts = Iterables::parts($source);

        return $parts === null ? null : Type::arrayShape($parts[0] instanceof IntType ? Iterables::anyKey() : $parts[0], $parts[1]);
    }

    protected function reordered(?TypeContract $source): ?TypeContract
    {
        return $source instanceof ArrayType && ! $source->isList() ? $source : $this->shapeOf($source);
    }

    protected function shapeOf(?TypeContract $source): ?TypeContract
    {
        $parts = Iterables::parts($source);

        return $parts === null ? null : Type::arrayShape(...$parts);
    }

    protected function listOfValues(?TypeContract $source): ?TypeContract
    {
        $parts = Iterables::parts($source);

        return $parts === null ? null : Type::arrayShape(Type::int(), $parts[1]);
    }

    protected function listOfKeys(?TypeContract $source): ?TypeContract
    {
        $parts = Iterables::parts($source);

        return $parts === null ? null : Type::arrayShape(Type::int(), $parts[0]);
    }

    /**
     * @param  list<Node\Arg>  $args
     */
    protected function filledArray(array $args): ?TypeContract
    {
        $keys = Iterables::parts($this->from($args[0]->value));

        if ($keys === null || ! isset($args[1])) {
            return null;
        }

        return Type::arrayShape(
            $keys[1] instanceof StringType ? Type::string() : Iterables::anyKey(),
            Iterables::widen($this->from($args[1]->value) ?? Type::mixed()),
        );
    }

    /**
     * @param  list<Node\Arg>  $args
     */
    protected function column(array $args): ?TypeContract
    {
        $item = Iterables::parts($this->from($args[0]->value))[1] ?? null;
        $name = isset($args[1]) ? $this->from($args[1]->value) : null;

        $value = match (true) {
            $name instanceof NullType => $item,
            $item instanceof ArrayType && $name instanceof StringType && $name->value !== null => $item->value[$name->value] ?? null,
            default => null,
        };

        return Type::arrayShape(isset($args[2]) ? Iterables::anyKey() : Type::int(), $value === null ? Type::mixed() : $value->required());
    }

    /**
     * @param  list<Node\Arg>  $args
     */
    protected function oneOf(array $args): ?TypeContract
    {
        if (count($args) === 1) {
            return Iterables::parts($this->from($args[0]->value))[1] ?? null;
        }

        return Iterables::widen(Type::either(...array_map(fn ($arg) => $this->from($arg->value) ?? Type::mixed(), $args)));
    }

    /**
     * @param  list<TypeContract|null>  $arrays
     */
    protected function mergedArrays(array $arrays): TypeContract
    {
        $choices = array_map(fn ($type) => $type instanceof UnionType ? $type->types : [$type], $arrays);

        // Following every mix of branches is only worth it while there are few.
        if (array_product(array_map(count(...), $choices)) > 16) {
            $choices = array_map(fn ($type) => [$type === null ? null : Type::collapseArrays($type)], $arrays);
        }

        if ($arrays === []) {
            return ArrayType::undescribed();
        }

        $results = array_map($this->mergeOne(...), $this->combinations($choices));

        return Type::either(...$results);
    }

    /**
     * @param  list<TypeContract|null>  $arrays
     */
    protected function mergeOne(array $arrays): TypeContract
    {
        $isDescribed = fn ($type) => $type instanceof ArrayType && ! $type->hasUnknownKeys() && ($type->value !== [] || $type->isKnownEmpty());

        if (array_filter($arrays, fn ($type) => ! $isDescribed($type)) === []) {
            return Type::array(array_merge(...array_map(fn (ArrayType $type) => $type->value, $arrays)));
        }

        $parts = array_map(fn ($type) => $type instanceof ArrayType && $isDescribed($type) && $type->value === [] ? null : (Iterables::parts($type) ?? [Iterables::anyKey(), Type::mixed()]), $arrays);
        $parts = array_values(array_filter($parts));
        $known = array_merge(...array_map(fn ($type) => $type instanceof ArrayType && ! $type->isList() ? $type->value : [], $arrays));

        if ($known !== []) {
            return (new ArrayType($known))->withUnknownKeys();
        }

        $ids = array_unique(array_map(fn ($part) => $part[0]->id(), $parts));

        return Type::arrayShape(
            count($ids) === 1 ? $parts[0][0] : Iterables::anyKey(),
            Type::either(...array_map(fn ($part) => Iterables::widen($part[1]), $parts)),
        );
    }

    /**
     * @param  list<list<mixed>>  $choices
     * @return list<list<mixed>>
     */
    protected function combinations(array $choices): array
    {
        $combinations = [[]];

        foreach ($choices as $options) {
            $next = [];

            foreach ($combinations as $combination) {
                foreach ($options as $option) {
                    $next[] = [...$combination, $option];
                }
            }

            $combinations = $next;
        }

        return $combinations;
    }
}
