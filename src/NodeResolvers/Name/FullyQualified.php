<?php

namespace Laravel\Surveyor\NodeResolvers\Name;

use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\Support\Util;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

class FullyQualified extends AbstractResolver
{
    public function resolve(Node\Name\FullyQualified $node)
    {
        return $this->resolveName($node);
    }

    public function resolveForCondition(Node\Name\FullyQualified $node)
    {
        return $this->resolveName($node);
    }

    protected function resolveName(Node\Name\FullyQualified $node)
    {
        $className = Util::resolveValidClass($node->toString(), $this->scope);

        $original = $node->getAttribute('originalName');

        if ($original !== null && ! Util::isClassOrInterface($className) && $node->toString() !== $original) {
            $className = $this->scope->resolveBuggyUse($original);
        }

        return Type::from($className);
    }
}
