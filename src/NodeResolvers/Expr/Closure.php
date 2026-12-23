<?php

namespace Laravel\Surveyor\NodeResolvers\Expr;

use Laravel\Surveyor\Analysis\Scope;
use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\NodeResolvers\Shared\RemembersClosures;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

class Closure extends AbstractResolver
{
    use RemembersClosures;

    public function resolve(Node\Expr\Closure $node)
    {
        $returnType = $this->resolveClosureReturnType($node) ?? Type::mixed();

        $this->rememberClosure($node, $returnType);

        return Type::callable([], $returnType);
    }

    public function scope(): Scope
    {
        return $this->scope->newChildScope();
    }

    public function exitScope(): Scope
    {
        return $this->scope->parent();
    }
}
