<?php

namespace Laravel\Surveyor\NodeResolvers\Stmt;

use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\NodeResolvers\Shared\CapturesConditionalChanges;
use Laravel\Surveyor\NodeResolvers\Shared\ResolvesArrays;
use Laravel\Surveyor\Support\Iterables;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;
use PhpParser\NodeAbstract;

class Foreach_ extends AbstractResolver
{
    use CapturesConditionalChanges, ResolvesArrays;

    public function resolve(Node\Stmt\Foreach_ $node)
    {
        $iterating = $this->from($node->expr);
        [$key, $value] = Iterables::parts($iterating) ?? [Type::mixed(), Type::mixed()];

        if ($node->byRef && $this->scope->state()->canHandle($node->expr)) {
            // The body can change every item through the reference.
            $this->scope->state()->add($node->expr, Type::arrayShape($key, Type::mixed()));
        }

        // The body may never run.
        $this->startCapturing($node);

        if ($node->keyVar) {
            $this->scope->state()->add($node->keyVar, $key);
        }

        if ($node->valueVar instanceof Node\Expr\List_ || $node->valueVar instanceof Node\Expr\Array_) {
            $this->destructure($node->valueVar, $value, $node);
        } else {
            $this->scope->state()->add($node->valueVar, $value);
        }

        return null;
    }

    public function onExit(NodeAbstract $node)
    {
        $this->capture($node);
    }
}
