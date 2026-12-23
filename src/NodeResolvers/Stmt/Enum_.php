<?php

namespace Laravel\Surveyor\NodeResolvers\Stmt;

use Laravel\Surveyor\Analysis\EntityType;
use Laravel\Surveyor\Analyzed\ClassLikeResult;
use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use PhpParser\Node;

class Enum_ extends AbstractResolver
{
    public function resolve(Node\Stmt\Enum_ $node)
    {
        $this->scope->setEntityName($node->namespacedName->name);
        $this->scope->setEntityType(EntityType::ENUM_TYPE);

        $result = new ClassLikeResult(
            name: $this->scope->entityName(),
            namespace: $this->scope->namespace(),
            extends: [],
            implements: array_map(fn ($interface) => $interface->toString(), $node->implements),
            uses: $this->scope->uses(),
            filePath: $this->scope->fullPath(),
            entityType: EntityType::ENUM_TYPE,
        );

        $this->scope->attachResult($result);

        return null;
    }
}
