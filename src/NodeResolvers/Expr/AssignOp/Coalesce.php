<?php

namespace Laravel\Surveyor\NodeResolvers\Expr\AssignOp;

use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\NodeResolvers\Shared\ResolvesArrays;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

class Coalesce extends AbstractResolver
{
    use ResolvesArrays;

    public function resolve(Node\Expr\AssignOp\Coalesce $node)
    {
        $existing = Type::withoutNull($this->from($node->var) ?? Type::mixed());
        $default = $this->from($node->expr) ?? Type::mixed();

        if ($node->var instanceof Node\Expr\ArrayDimFetch) {
            $result = $this->isWritten($node->var) ? Type::either($existing, $default) : $default;
            $this->writeArrayKey($node->var, $result, $node);

            return $result;
        }

        $result = Type::either($existing, $default);

        if ($this->scope->state()->canHandle($node->var)) {
            $this->scope->state()->add($node->var, $result);
        }

        return $result;
    }
}
