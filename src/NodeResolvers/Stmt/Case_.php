<?php

namespace Laravel\Surveyor\NodeResolvers\Stmt;

use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\NodeResolvers\Shared\CapturesConditionalChanges;
use PhpParser\Node;
use PhpParser\NodeAbstract;

class Case_ extends AbstractResolver
{
    use CapturesConditionalChanges;

    public function resolve(Node\Stmt\Case_ $node)
    {
        $this->startCapturing($node);

        if ($node->cond !== null) {
            $this->scope->startConditionAnalysis();
            $this->from($node->cond);
            $this->scope->endConditionAnalysis();
        }

        return null;
    }

    public function onExit(NodeAbstract $node)
    {
        $this->capture($node);
    }
}
