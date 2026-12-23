<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

/**
 * A closure in a file without a class, such as a routes file, can only be
 * found again by where it sits.
 */
trait RemembersClosures
{
    use ResolvesClosureReturnTypes;

    protected function rememberClosure(Node\Expr\Closure|Node\Expr\ArrowFunction $node, ?TypeContract $returnType = null): void
    {
        if ($this->scope->entityName() !== null) {
            return;
        }

        $this->scope->addClosure($node, $returnType ?? $this->resolveClosureReturnType($node) ?? Type::mixed());
    }
}
