<?php

namespace Laravel\Surveyor\DocBlockResolvers\Type;

use Laravel\Surveyor\DocBlockResolvers\AbstractResolver;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use PHPStan\PhpDocParser\Ast;

class ArrayShapeNode extends AbstractResolver
{
    public function resolve(Ast\Type\ArrayShapeNode $node)
    {
        $items = [];

        foreach ($node->items as $item) {
            [$key, $value] = $this->resolveItem($item);

            if ($key === null) {
                $items[] = $value;
            } else {
                $items[$key->value] = $value;
            }
        }

        return $items === [] && $node->sealed ? (new ArrayType([]))->asKnownEmpty() : Type::array($items);
    }

    protected function resolveItem(Ast\Type\ArrayShapeItemNode $item)
    {
        $key = match (true) {
            $item->keyName === null => null,
            // An unquoted key is a name, never a type, even if it reads like one (e.g. `number`).
            $item->keyName instanceof Ast\Type\IdentifierTypeNode => new StringType($item->keyName->name),
            default => $this->from($item->keyName),
        };
        $value = $this->from($item->valueType) ?? Type::mixed();

        if ($item->optional) {
            $value = $value->optional();
        }

        return [$key, $value];
    }
}
