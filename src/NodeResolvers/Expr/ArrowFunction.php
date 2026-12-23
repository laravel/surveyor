<?php

namespace Laravel\Surveyor\NodeResolvers\Expr;

use Laravel\Surveyor\Analysis\Scope;
use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\NodeResolvers\Shared\RemembersClosures;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

class ArrowFunction extends AbstractResolver
{
    use RemembersClosures;

    public function resolve(Node\Expr\ArrowFunction $node)
    {
        $this->rememberClosure($node);

        foreach ($node->params as $param) {
            $types = [];

            if ($param->default) {
                $types[] = $this->from($param->default);
            }

            if ($param->type) {
                $types[] = $this->from($param->type);
            }

            if (empty($types)) {
                $types[] = Type::mixed();
            }

            $this->scope->state()->add($param, Type::union(...$types));
        }

        $returnTypes = [$this->from($node->expr)];

        if ($node->returnType) {
            $returnTypes[] = $this->from($node->returnType);
        }

        return Type::callable([], Type::union(...$returnTypes));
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
