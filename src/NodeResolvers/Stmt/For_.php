<?php

namespace Laravel\Surveyor\NodeResolvers\Stmt;

use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\NodeResolvers\Shared\CapturesConditionalChanges;
use PhpParser\Node;
use PhpParser\NodeAbstract;

class For_ extends AbstractResolver
{
    use CapturesConditionalChanges;

    public function resolve(Node\Stmt\For_ $node)
    {
        foreach ($node->init as $init) {
            $this->from($init);
        }

        // The body may never run.
        $this->startCapturing($node);

        return null;
    }

    public function onExit(NodeAbstract $node)
    {
        $this->capture($node);
    }
}
