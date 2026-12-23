<?php

namespace Laravel\Surveyor\NodeResolvers\Expr;

use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\NodeResolvers\Shared\ResolvesMethodCalls;
use Laravel\Surveyor\NodeResolvers\Shared\ResolvesNullsafeChains;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

class MethodCall extends AbstractResolver
{
    use ResolvesMethodCalls, ResolvesNullsafeChains;

    public function resolve(Node\Expr\MethodCall $node)
    {
        return $this->orNullWhenSkipped($node, $this->resolveMethodCall($node) ?? Type::mixed());
    }

    public function resolveForCondition(Node\Expr\MethodCall $node)
    {
        return $this->resolve($node);
    }
}
