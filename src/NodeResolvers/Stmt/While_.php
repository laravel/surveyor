<?php

namespace Laravel\Surveyor\NodeResolvers\Stmt;

use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\NodeResolvers\Shared\CapturesConditionalChanges;
use PhpParser\Node;
use PhpParser\NodeAbstract;

class While_ extends AbstractResolver
{
    use CapturesConditionalChanges;

    public function resolve(Node\Stmt\While_ $node)
    {
        $this->from($node->cond);

        // The body may never run.
        $this->startCapturing($node);

        return null;
    }

    public function onExit(NodeAbstract $node)
    {
        $this->capture($node);
    }
}
