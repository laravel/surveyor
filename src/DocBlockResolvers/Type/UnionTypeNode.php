<?php

namespace Laravel\Surveyor\DocBlockResolvers\Type;

use Laravel\Surveyor\DocBlockResolvers\AbstractResolver;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use PHPStan\PhpDocParser\Ast;

class UnionTypeNode extends AbstractResolver
{
    public function resolve(Ast\Type\UnionTypeNode $node)
    {
        $types = array_map(fn ($type) => $this->from($type), $node->types);

        // TValue|TFallback is still open when only one of them is known.
        foreach ($types as $type) {
            if ($type instanceof MixedType || ($type instanceof UnionType && $type->isOpen())) {
                return Type::either(...$types);
            }
        }

        // Naming some shapes next to array<string, mixed> says there are others.
        $names = fn (string $class) => array_filter($types, fn ($type) => $type instanceof $class) !== [];

        return $names(ArrayType::class) && $names(ArrayShapeType::class) ? Type::either(...$types) : Type::union(...$types);
    }
}
