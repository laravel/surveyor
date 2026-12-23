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
        $this->rememberClosure($node);

        foreach ($node->stmts as $stmt) {
            $this->from($stmt);
        }

        $returnTypes = $this->scope->returnTypes();

        if ($node->returnType) {
            $returnTypes[] = ['type' => $this->from($node->returnType), 'declared' => true];
        }

        return Type::callable([], Type::returned($returnTypes));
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
