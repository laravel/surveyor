<?php

namespace Laravel\Surveyor\Result;

use InvalidArgumentException;
use Laravel\Surveyor\Debug\Debug;
use Laravel\Surveyor\Support\ArrayWrites;
use Laravel\Surveyor\Support\ShimmedNode;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use PhpParser\NodeAbstract;

class StateTrackerItem
{
    /** @var array<string, VariableState[]> */
    protected array $variables = [];

    /** @var array<string, VariableState[]> */
    protected array $snapshots = [];

    /** @var string[] */
    protected array $activeSnapshots = [];

    /** @var array<string, TypeContract> */
    protected array $narrowed = [];

    protected bool $narrowingEnds = false;

    public function add(string $name, TypeContract $type, NodeAbstract $node, bool $fromDocBlock = false): VariableState
    {
        $variableState = VariableState::fromNode($type, $node, $fromDocBlock);

        if (property_exists($node, 'byRef')) {
            $variableState->byRef($node->byRef);
        }

        $this->updateSnapshotOrVariable($name, $variableState);

        return $variableState;
    }

    public function getActiveSnapshotKey(): ?string
    {
        return $this->activeSnapshots[count($this->activeSnapshots) - 1] ?? null;
    }

    public function variables(): array
    {
        return $this->variables;
    }

    public function addManually(
        string $name,
        TypeContract $type,
        int $line,
        int $tokenPos,
        int $endLine,
        int $endTokenPos,
        ?int $terminatedAt = null
    ): void {
        $this->add($name, $type, new ShimmedNode($line, $tokenPos, $endLine, $endTokenPos, $terminatedAt));
    }

    protected function getAttributes(TypeContract $type, NodeAbstract $node): VariableState
    {
        $state = VariableState::fromNode($type, $node);

        if ($node instanceof ShimmedNode && $node->terminatedAt() !== null) {
            $state->terminate($node->terminatedAt());
        }

        return $state;
    }

    public function narrow(string $name, TypeContract $type, NodeAbstract $node): void
    {
        $currentType = $this->getAtLine($name, $node)?->type();

        if ($currentType !== null && ! $type instanceof UnionType && Type::is($currentType, $type)) {
            return;
        }

        if ($currentType instanceof UnionType && ! $type instanceof UnionType) {
            $newType = array_filter(
                $currentType->types,
                fn ($t) => Type::is($t, get_class($type)),
            )[0] ?? Type::from($type);
        } else {
            $newType = Type::from($type);
        }

        if ($this->narrowingEnds) {
            $this->narrowed[$name] = $newType;

            return;
        }

        $this->add($name, $newType, $node);
    }

    /**
     * What the condition of a ternary or a match arm proves holds for that branch alone.
     */
    public function narrowOnlyWithin(callable $read): mixed
    {
        $before = [$this->narrowed, $this->narrowingEnds];
        $this->narrowingEnds = true;

        try {
            return $read();
        } finally {
            [$this->narrowed, $this->narrowingEnds] = $before;
        }
    }

    public function unset(string $name, NodeAbstract $node): void
    {
        $this->add($name, Type::null(), $node);
    }

    public function unsetArrayKey(string $name, string|array $key, NodeAbstract $node): void
    {
        $this->unsetArrayKeys($name, [is_array($key) ? $key : [$key]], $node);
    }

    /**
     * Every key one unset() statement removes from a variable has to be taken
     * out together, since each would otherwise start from the state before it.
     *
     * @param  list<list<string|int>>  $paths
     */
    public function unsetArrayKeys(string $name, array $paths, NodeAbstract $node): void
    {
        $lastValue = $this->getLastSnapshotValue($name) ?? $this->getAtLine($name, $node);
        $type = $lastValue?->type();

        $without = function (ArrayType $array) use ($paths): ArrayType {
            foreach ($paths as $path) {
                $array = $this->withoutArrayPath($array, $path);
            }

            return $array;
        };

        $newType = match (true) {
            $type instanceof ArrayType => $without($type),
            $type instanceof UnionType => new UnionType(array_map(
                fn ($member) => $member instanceof ArrayType ? $without($member) : $member,
                $type->types,
            )),
            default => null,
        };

        if ($newType !== null) {
            $this->updateSnapshotOrVariable($name, $this->getAttributes($newType, $node));
        }
    }

    public function removeType(string $name, NodeAbstract $node, TypeContract $type): void
    {
        $currentType = $this->getAtLine($name, $node)?->type();

        if ($currentType instanceof UnionType) {
            $newType = new UnionType(array_filter($currentType->types, fn ($t) => ! Type::isSame($t, $type)));
        } elseif (Type::isSame($currentType, $type)) {
            $newType = Type::mixed();
        } else {
            $newType = $currentType;
        }

        $this->add($name, $newType, $node);
    }

    public function removeArrayKeyType(string $name, string|array $key, TypeContract $type, NodeAbstract $node): void
    {
        //
    }

    /**
     * @param  string|list<string|int|TypeContract|null>  $key
     */
    public function updateArrayKey(string $name, string|array $key, TypeContract $type, NodeAbstract $node): void
    {
        $lastValue = $this->getLastSnapshotValue($name) ?? $this->getAtLine($name, $node);
        $newType = ArrayWrites::set($lastValue?->type(), is_array($key) ? $key : [$key], $type);
        $changed = $this->getAttributes($newType, $node);

        $this->updateSnapshotOrVariable($name, $changed);
    }

    protected function updateSnapshotOrVariable(string $name, VariableState $variableState): void
    {
        $activeSnapshot = $this->getActiveSnapshotKey();

        if ($activeSnapshot) {
            if (Debug::$logLevel >= Debug::TRACE) {
                Debug::log('🆕 Updating snapshot', [
                    'name' => $name,
                    'changes' => $variableState->toArray(),
                    'snapshot' => $activeSnapshot,
                ]);
            }

            $this->snapshots[$activeSnapshot][$name] ??= [];

            foreach ($this->snapshots[$activeSnapshot][$name] as $state) {
                if (VariableState::isSame($state, $variableState)) {
                    return;
                }
            }

            foreach ($this->snapshots[$activeSnapshot] as $varName => $states) {
                if ($varName === $name) {
                    continue;
                }

                foreach ($states as $state) {
                    if ($state->references($name)) {
                        $this->updateSnapshotOrVariable($varName, $variableState);
                    }
                }
            }

            $this->snapshots[$activeSnapshot][$name][] = $variableState;
        } else {
            if (Debug::$logLevel >= Debug::TRACE) {
                Debug::log('🆕 Updating variable', [
                    'name' => $name,
                    'changes' => $variableState,
                ]);
            }

            $this->variables[$name] ??= [];

            foreach ($this->variables[$name] as $state) {
                if (VariableState::isSame($state, $variableState)) {
                    return;
                }
            }

            $this->variables[$name][] = $variableState;
        }
    }

    public function getLastSnapshotValue(string $name): ?VariableState
    {
        $activeSnapshot = $this->getActiveSnapshotKey();

        if (! $activeSnapshot) {
            return null;
        }

        $values = $this->snapshots[$activeSnapshot][$name] ?? [];

        return $values[count($values) - 1] ?? null;
    }

    public function getLastValue(string $name): ?VariableState
    {
        $variables = $this->variables[$name] ?? [];

        return $variables[count($variables) - 1] ?? null;
    }

    public function get(string $name): ?TypeContract
    {
        return $this->getLastValue($name)?->type();
    }

    protected function withoutArrayPath(ArrayType $array, array $keys): ArrayType
    {
        $value = $array->value;
        $key = array_shift($keys);

        $child = $value[$key] ?? null;
        $child = $child instanceof VariableState ? $child->type() : $child;

        if ($keys === []) {
            unset($value[$key]);
        } elseif ($child instanceof ArrayType) {
            $value[$key] = $this->withoutArrayPath($child, $keys);
        }

        return (new ArrayType($value))->withUnknownKeys($array->hasUnknownKeys());
    }

    /**
     * Read an expression while a variable is known to be more than its last
     * assignment says, as in one side of a ternary.
     */
    public function whileNarrowed(string $name, TypeContract $type, callable $read): mixed
    {
        $before = $this->narrowed;
        $this->narrowed[$name] = $type;

        try {
            return $read();
        } finally {
            $this->narrowed = $before;
        }
    }

    public function getAtLine(string $name, NodeAbstract $node): ?VariableState
    {
        if (isset($this->narrowed[$name])) {
            return VariableState::fromNode($this->narrowed[$name], $node);
        }

        return $this->getAtLineFromSnapshot($name, $node)
            ?? $this->getAtLineFromVariables($name, $node);
        // ?? throw new InvalidArgumentException(
        //     'No result found for `' . $name . '` at line ' . $node->getStartLine() . ' and position ' . $node->getStartTokenPos(),
        // );
    }

    protected function getAtLineFromSnapshot(string $name, NodeAbstract $node): ?VariableState
    {
        foreach (array_reverse($this->snapshots) as $snapshot) {
            if ($result = $this->findAtLine($snapshot[$name] ?? [], $node)) {
                return $result;
            }
        }

        return null;
    }

    protected function getAtLineFromVariables(string $name, NodeAbstract $node): ?VariableState
    {
        return $this->findAtLine($this->variables[$name] ?? [], $node);
    }

    protected function findAtLine(array $variables, NodeAbstract $node): ?VariableState
    {
        $lines = array_filter(
            $variables,
            fn ($variable) => $variable->startLine() <= $node->getStartLine()
                && $variable->startTokenPos() <= $node->getStartTokenPos()
                && $variable->isTerminatedAfter($node->getStartLine()),
        );

        $result = end($lines);

        if ($result === false) {
            return null;
        }

        if ($result->startLine() !== $node->getStartLine()) {
            return $result;
        }

        // Trying to retrieve a value at the same line number as a possible assignment, so return the previous value if it exists
        $newResult = prev($lines);

        if ($newResult) {
            return $newResult;
        }

        // If no previous value exists, return the current value
        return $result;
    }

    protected function getSnapshotKey(NodeAbstract $node): string
    {
        return $node->getStartLine().':'.$node->getStartTokenPos();
    }

    public function startSnapshot(NodeAbstract $node): void
    {
        $key = $this->getSnapshotKey($node);

        if (Debug::$logLevel >= Debug::TRACE) {
            Debug::log('📸 Starting snapshot', [
                'key' => $key,
                'node' => get_class($node),
            ]);
        }

        $this->snapshots[$key] = [];
        $this->activeSnapshots[] = $key;
    }

    public function endSnapshot(NodeAbstract $node): array
    {
        $key = $this->getSnapshotKey($node);

        $changed = $this->snapshots[$key] ?? [];

        if (Debug::$logLevel >= Debug::TRACE) {
            Debug::log('📷 Ending snapshot', [
                'key' => $key,
                'node' => get_class($node),
                'changed' => $changed,
            ]);
        }

        // A return already ended the snapshot of the block it is in, so this must not end the one around it.
        $this->activeSnapshots = array_values(array_diff($this->activeSnapshots, [$key]));
        unset($this->snapshots[$key]);

        return $changed;
    }

    public function markSnapShotAsTerminated(NodeAbstract $node): void
    {
        $activeSnapshot = $this->getActiveSnapshotKey();

        if (! $activeSnapshot || ! array_key_exists($activeSnapshot, $this->snapshots)) {
            return;
        }

        [$line, $tokenPos] = explode(':', $activeSnapshot);

        foreach ($this->snapshots[$activeSnapshot] as $changes) {
            foreach ($changes as $state) {
                $state->terminate($node->getEndLine());
            }
        }

        $this->endSnapshotAndCapture(new ShimmedNode($line, $tokenPos, 0, 0, $node->getStartLine()));
    }

    public function endSnapshotAndCapture(NodeAbstract $node): void
    {
        $changed = [$this->endSnapshot($node)];

        $finalChanged = [];

        foreach ($changed as $changes) {
            foreach ($changes as $name => $changes) {
                $finalChanged[$name] ??= [];
                $finalChanged[$name] = array_merge($finalChanged[$name], $changes);
            }
        }

        foreach ($finalChanged as $name => $changes) {
            $this->addTypes($name, $node, $changes);
        }
    }

    protected function addTypes(string $name, NodeAbstract $node, array $states): void
    {
        try {
            if ($previousValue = $this->getAtLine($name, $node)) {
                array_unshift($states, $previousValue);
            }
        } catch (InvalidArgumentException $e) {
            // No previous type found, probably a variable that was defined within the if statement
        }

        $lastState = $states[count($states) - 1];
        $terminatedAt = $lastState->terminatedAt();

        $newState = $this->add(
            $name,
            ArrayWrites::limitShapes(Type::either(...array_map(fn ($state) => $state->type(), $states))),
            $node,
        );

        if ($terminatedAt) {
            $newState->terminate($terminatedAt);
        }
    }
}
