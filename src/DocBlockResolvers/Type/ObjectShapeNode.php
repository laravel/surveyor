<?php

namespace Laravel\Surveyor\DocBlockResolvers\Type;

use Illuminate\Support\Arr;
use Laravel\Surveyor\DocBlockResolvers\AbstractResolver;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\TemplateTagType;
use Laravel\Surveyor\Types\Type;
use PHPStan\PhpDocParser\Ast;

class ObjectShapeNode extends AbstractResolver
{
    public function resolve(Ast\Type\ObjectShapeNode $node)
    {
        $items = [];
        $open = false;

        foreach ($node->items as $item) {
            if ($template = $this->templateKey($item)) {
                $name = $this->keyFrom($template);

                if ($name === null) {
                    $open = true;
                } else {
                    $items[$name] = $this->from($item->valueType) ?? Type::mixed();
                }

                continue;
            }

            [$key, $value] = $this->resolveItem($item);

            if ($key === null) {
                $items[] = $value;
            } else {
                $items[$key->value] = $value;
            }
        }

        return $open ? (new ArrayType($items))->withUnknownKeys() : Type::array($items);
    }

    /**
     * object{TAccessor: TPivotModel} has the key that TAccessor stands for.
     */
    protected function templateKey(Ast\Type\ObjectShapeItemNode $item): ?TemplateTagType
    {
        return $item->keyName instanceof Ast\Type\IdentifierTypeNode
            ? Arr::first($this->scope->getTemplateTags(), fn ($tag) => $tag->name === $item->keyName->name)
            : null;
    }

    protected function keyFrom(TemplateTagType $template): ?string
    {
        foreach ([$template->bound, $template->default] as $type) {
            if ($type instanceof StringType && $type->value !== null) {
                return $type->value;
            }
        }

        return null;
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
