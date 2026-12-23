<?php

namespace Laravel\Surveyor\Result;

use Laravel\Surveyor\Support\ShimmedNode;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use PhpParser\Node;
use PhpParser\NodeAbstract;

class StateTracker
{
    protected StateTrackerItem $variableTracker;

    protected StateTrackerItem $propertyTracker;

    public function __construct()
    {
        $this->variableTracker = new StateTrackerItem;
        $this->propertyTracker = new StateTrackerItem;
    }

    public function variables()
    {
        return $this->variableTracker;
    }

    public function properties()
    {
        return $this->propertyTracker;
    }

    public function startSnapshot(NodeAbstract $node): void
    {
        $this->variableTracker->startSnapshot($node);
        $this->propertyTracker->startSnapshot($node);
    }

    public function endSnapshot(NodeAbstract $node): void
    {
        $this->variableTracker->endSnapshot($node);
        $this->propertyTracker->endSnapshot($node);
    }

    public function endSnapshotAndCapture(NodeAbstract $node): void
    {
        $this->variableTracker->endSnapshotAndCapture($node);
        $this->propertyTracker->endSnapshotAndCapture($node);
    }

    public function markSnapShotAsTerminated(NodeAbstract $node): void
    {
        $this->variableTracker->markSnapShotAsTerminated($node);
        $this->propertyTracker->markSnapShotAsTerminated($node);
    }

    public function addDocBlockProperty(string $name, TypeContract $type): VariableState
    {
        return $this->propertyTracker->add($name, $type, ShimmedNode::empty(), true);
    }

    public function add(NodeAbstract $node, TypeContract $type): VariableState
    {
        return $this->route(
            $node,
            fn ($node) => $this->variableTracker->add($node->name, $type, $node),
            fn ($node) => $this->propertyTracker->add($node->name->name, $type, $node)
        ) ?? VariableState::fromNode($type, $node);
    }

    public function addByReference(NodeAbstract $node, TypeContract $type): VariableState
    {
        return $this->route(
            $node,
            fn ($node) => $this->variableTracker->add($node->name, $type, $node),
            fn ($node) => $this->propertyTracker->add($node->name->name, $type, $node)
        );
    }

    public function get(NodeAbstract $node): ?TypeContract
    {
        return $this->route(
            $node,
            fn ($node) => $this->variableTracker->get($node->name),
            fn ($node) => $this->propertyTracker->get($node->name->name)
        );
    }

    public function updateArrayKey(NodeAbstract $node, string|array $key, TypeContract $type, ?NodeAbstract $referenceNode = null): void
    {
        $this->route(
            $node,
            fn ($node) => $this->variableTracker->updateArrayKey($node->name, $key, $type, $referenceNode ?? $node),
            fn ($node) => $this->propertyTracker->updateArrayKey($node->name->name, $key, $type, $referenceNode ?? $node)
        );
    }

    public function unsetArrayKey(NodeAbstract $node, string|array $key, ?NodeAbstract $referenceNode = null): void
    {
        $this->route(
            $node,
            fn ($node) => $this->variableTracker->unsetArrayKey($node->name, $key, $referenceNode ?? $node),
            fn ($node) => $this->propertyTracker->unsetArrayKey($node->name->name, $key, $referenceNode ?? $node)
        );
    }

    /**
     * @param  list<list<string|int>>  $paths
     */
    public function unsetArrayKeys(NodeAbstract $node, array $paths, ?NodeAbstract $referenceNode = null): void
    {
        $this->route(
            $node,
            fn ($node) => $this->variableTracker->unsetArrayKeys($node->name, $paths, $referenceNode ?? $node),
            fn ($node) => $this->propertyTracker->unsetArrayKeys($node->name->name, $paths, $referenceNode ?? $node)
        );
    }

    public function removeArrayKeyType(NodeAbstract $node, string|array $key, TypeContract $type, ?NodeAbstract $referenceNode = null): void
    {
        $this->route(
            $node,
            fn ($node) => $this->variableTracker->removeArrayKeyType($node->name, $key, $type, $referenceNode ?? $node),
            fn ($node) => $this->propertyTracker->removeArrayKeyType($node->name->name, $key, $type, $referenceNode ?? $node)
        );
    }

    public function removeType(NodeAbstract $node, TypeContract $type): void
    {
        $this->route(
            $node,
            fn ($node) => $this->variableTracker->removeType($node->name, $node, $type),
            fn ($node) => $this->propertyTracker->removeType($node->name->name, $node, $type)
        );
    }

    public function getAtLine(NodeAbstract $node): ?VariableState
    {
        return $this->route(
            $node,
            fn ($node) => $this->variableTracker->getAtLine($node->name, $node),
            fn ($node) => $this->propertyTracker->getAtLine($node->name->name, $node)
        );
    }

    public function narrowOnlyWithin(callable $read): mixed
    {
        return $this->variableTracker->narrowOnlyWithin(fn () => $this->propertyTracker->narrowOnlyWithin($read));
    }

    public function whileNarrowed(NodeAbstract $node, TypeContract $type, callable $read): mixed
    {
        return match (true) {
            $node instanceof Node\Expr\Variable && is_string($node->name) => $this->variableTracker->whileNarrowed($node->name, $type, $read),
            $node instanceof Node\Expr\PropertyFetch && $node->name instanceof Node\Identifier
                && $node->var instanceof Node\Expr\Variable && $node->var->name === 'this' => $this->propertyTracker->whileNarrowed($node->name->name, $type, $read),
            default => $read(),
        };
    }

    public function narrow(NodeAbstract $node, TypeContract $type, ?NodeAbstract $referenceNode = null): void
    {
        $this->route(
            $node,
            fn ($node) => $this->variableTracker->narrow($node->name, $type, $referenceNode ?? $node),
            fn ($node) => $this->propertyTracker->narrow($node->name->name, $type, $referenceNode ?? $node)
        );
    }

    public function unset(NodeAbstract $node, ?NodeAbstract $referenceNode = null): void
    {
        $this->route(
            $node,
            fn ($node) => $this->variableTracker->unset($node->name, $referenceNode ?? $node),
            fn ($node) => $this->propertyTracker->unset($node->name->name, $referenceNode ?? $node)
        );
    }

    public function canHandle(NodeAbstract $node): bool
    {
        if ($node instanceof Node\Expr\FuncCall) {
            return $node->name instanceof Node\Expr\Variable || $node->name instanceof Node\Expr\PropertyFetch;
        }

        return $node instanceof Node\Expr\Variable ||
            $node instanceof Node\StaticVar ||
            $node instanceof Node\Arg ||
            $node instanceof Node\Param ||
            $node instanceof Node\Expr\PropertyFetch ||
            $node instanceof Node\PropertyItem ||
            $node instanceof Node\Expr\StaticPropertyFetch;
    }

    /**
     * @param  callable(Node\Expr\Variable|Node\Param|Node\StaticVar|Node\Arg): mixed  $onVariable
     * @param  callable(Node\Expr\PropertyFetch): mixed  $onProperty
     */
    protected function route(NodeAbstract $node, callable $onVariable, callable $onProperty): mixed
    {
        // Nothing says which variable $$name or property $this->{$name} is.
        if (($node instanceof Node\Expr\Variable && ! is_string($node->name))
            || ($node instanceof Node\Expr\PropertyFetch && $node->name instanceof Node\Expr)) {
            return null;
        }

        switch (true) {
            case $node instanceof Node\Expr\Variable:
            case $node instanceof Node\Arg:
                return $onVariable($node);
            case $node instanceof Node\StaticVar:
                return $onVariable($node->var);
            case $node instanceof Node\Param:
                return $onVariable($node->var);
            case $node instanceof Node\Expr\PropertyFetch:
            case $node instanceof Node\PropertyItem:
            case $node instanceof Node\Expr\StaticPropertyFetch:
                return $onProperty($node);
            case $node instanceof Node\Expr\FuncCall:
                if ($node->name instanceof Node\Expr\Variable) {
                    return $onVariable($node->name);
                }

                if ($node->name instanceof Node\Expr\PropertyFetch) {
                    return $onProperty($node->name);
                }
            default:
                return null;
        }
    }

    public function setThis(string $className): void
    {
        $this->variables()->add('this', new ClassType($className), new class extends NodeAbstract
        {
            public function getType(): string
            {
                return 'NodeAbstract';
            }

            public function getSubNodeNames(): array
            {
                return [];
            }
        });
    }
}
