<?php

namespace Laravel\Surveyor\DocBlockResolvers\Type;

use Laravel\Surveyor\DocBlockResolvers\AbstractResolver;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use PHPStan\PhpDocParser\Ast;

class ObjectShapeNode extends AbstractResolver
{
    public function resolve(Ast\Type\ObjectShapeNode $node)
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

        return Type::array($items);
    }

    protected function resolveItem(Ast\Type\ObjectShapeItemNode $item)
    {
        // An unquoted key is a name, never a type, even if it reads like one (e.g. `number`).
        $key = $item->keyName instanceof Ast\Type\IdentifierTypeNode ? new StringType($item->keyName->name) : $this->from($item->keyName);
        $value = $this->from($item->valueType);

        if ($item->optional) {
            $value = ($value ?? Type::mixed())->optional();
        }

        return [$key, $value];
    }
}
