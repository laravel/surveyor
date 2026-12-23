<?php

namespace Laravel\Surveyor\DocBlockResolvers\Type;

use BackedEnum;
use Laravel\Surveyor\DocBlockResolvers\AbstractResolver;
use Laravel\Surveyor\Support\Iterables;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\MultiType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use PHPStan\PhpDocParser\Ast;

class GenericTypeNode extends AbstractResolver
{
    public function resolve(Ast\Type\GenericTypeNode $node)
    {
        $genericTypes = array_map(
            fn ($type) => $this->resolveGeneric($this->from($type)),
            $node->genericTypes,
        );

        switch ($node->type->name) {
            case 'array':
            case 'non-empty-array':
            case 'non-empty-list':
                // array<User> leaves the key open; a non-empty-list has none to name.
                if (count($genericTypes) === 1) {
                    array_unshift($genericTypes, $node->type->name === 'non-empty-list' ? Type::int() : Iterables::anyKey());
                }

                $keyType = array_shift($genericTypes) ?? Type::mixed();

                return Type::arrayShape($keyType, Type::union(...$genericTypes));
            case 'list':
                return Type::arrayShape(Type::int(), Type::union(...$genericTypes));
            case 'class-string':
                return Type::union(...array_map(fn ($t) => $t === null ? null : $this->resolveClassStringType($t), $genericTypes));
            case 'array-key':
                return Type::union(...$genericTypes);
            case 'object':
                return Type::union(...$genericTypes);
            case 'iterable':
                return $this->handleIterableType($node, $genericTypes);
            case 'int':
            case 'positive-int':
            case 'negative-int':
            case 'non-negative-int':
            case 'non-positive-int':
                return Type::int();
            case 'value-of':
                return $this->valueOf($genericTypes[0] ?? null);
            case 'key-of':
                return $this->keyOf($genericTypes[0] ?? null);
            default:
                return $this->handleUnknownType($node);
        }
    }

    protected function valueOf(?TypeContract $type): TypeContract
    {
        if ($type instanceof ClassType && is_subclass_of($type->value, BackedEnum::class)) {
            return Type::union(...array_map(fn (BackedEnum $case) => Type::from($case->value), $type->value::cases()));
        }

        return match (true) {
            $type instanceof ArrayType && $type->value !== [] => Type::union(...array_values($type->value)),
            $type instanceof ArrayShapeType => $type->valueType,
            default => Type::mixed(),
        };
    }

    protected function keyOf(?TypeContract $type): TypeContract
    {
        return match (true) {
            $type instanceof ArrayType && $type->value !== [] => Type::union(...array_map(
                fn (int|string $key) => is_int($key) ? Type::int($key) : new StringType($key),
                array_keys($type->value),
            )),
            $type instanceof ArrayShapeType => $type->keyType,
            default => Type::mixed(),
        };
    }

    protected function resolveGeneric(?TypeContract $type)
    {
        if ($type === null) {
            return Type::mixed();
        }

        if (! $type instanceof StringType) {
            return $type;
        }

        foreach ($this->scope->getTemplateTags() as $templateTag) {
            if ($templateTag->name === $type->value) {
                return $templateTag->bound;
            }
        }

        return $type;
    }

    protected function resolveClassStringType(TypeContract $type)
    {
        if ($type instanceof MultiType) {
            return Type::intersection(...array_map(fn ($t) => $this->resolveClassStringType($t), $type->getTypes()));
        }

        if (! property_exists($type, 'value')) {
            return Type::mixed();
        }

        return new ClassType($this->scope->getUse($type->value));
    }

    protected function handleIterableType(Ast\Type\GenericTypeNode $node, array $genericTypes)
    {
        $tags = [];

        foreach ($node->genericTypes as $index => $tag) {
            if (property_exists($tag, 'name') && $templateTag = $this->scope->getTemplateTag($tag->name)) {
                $tags[] = $templateTag;
            } else {
                $tags[] = $genericTypes[$index];
            }
        }

        return Type::arrayShape($tags[0] ?? Type::mixed(), $tags[1] ?? Type::mixed());
    }

    protected function handleUnknownType(Ast\Type\GenericTypeNode $node)
    {
        if ($node->type instanceof Ast\Type\IdentifierTypeNode) {
            $type = $this->from($node->type);

            if ($type instanceof ClassType) {
                return $type->setGenericTypes(array_map(fn ($t) => $this->from($t), $node->genericTypes));
            }

            if ($type instanceof ArrayShapeType) {
                return $type;
            }
        }

        return Type::mixed();
    }
}
