<?php

namespace Laravel\Surveyor\Analysis;

use Exception;
use Illuminate\Support\Arr;
use Laravel\Surveyor\Analyzed\ClassLikeResult;
use Laravel\Surveyor\Analyzed\MethodResult;
use Laravel\Surveyor\Debug\Debug;
use Laravel\Surveyor\Result\StateTracker;
use Laravel\Surveyor\Support\Util;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type;
use Laravel\Surveyor\Types\TemplateTagType;
use Laravel\Surveyor\Types\Type as SurveyorType;
use PhpParser\Comment\Doc;
use PhpParser\Node;

class Scope
{
    protected ?string $entityName = null;

    protected ?string $methodName = null;

    protected StateTracker $stateTracker;

    protected ClassLikeResult|MethodResult|null $result = null;

    protected array $uses = [];

    protected ?string $namespace = null;

    protected array $traits = [];

    protected array $constants = [];

    protected bool $analyzingCondition = false;

    protected bool $analyzingConditionPaused = false;

    protected array $returnTypes = [];

    protected array $validationRules = [];

    protected string $path;

    protected EntityType $entityType;

    protected array $cases = [];

    protected $pendingDocBlock = null;

    protected array $extends = [];

    protected array $implements = [];

    protected array $parameters = [];

    protected array $macros = [];

    /** @var array<string, array<int, Type>> */
    protected array $closures = [];

    /**
     * @var TemplateTagType[]
     */
    protected array $templateTags = [];

    protected ?ClassType $receiverType = null;

    /** @var list<array{pos: int, line: int}>|null */
    protected ?array $ignoreMarkerComments = null;

    public function __construct(protected ?Scope $parent = null)
    {
        $this->stateTracker = new StateTracker;
    }

    public function addMacro(string $class, string $name, Type $resolution): void
    {
        $scope = $this;

        while ($scope->parent) {
            $scope = $scope->parent;
        }

        $scope->addClassMacro($class, $name, $resolution);
    }

    public function addClassMacro(string $class, string $name, Type $resolution): void
    {
        $this->macros[$class] ??= [];
        $this->macros[$class][$name] = $resolution;
    }

    public function addClosure(Node $closure, Type $returnType): void
    {
        $scope = $this;

        while ($scope->parent) {
            $scope = $scope->parent;
        }

        $scope->closures[$closure->getStartLine().'-'.$closure->getEndLine()][$closure->getStartFilePos()] = $returnType;
    }

    /**
     * What the closure on these lines returns, or null when there is none or
     * more than one, since then nothing tells them apart.
     */
    public function closureReturnType(int $startLine, int $endLine): ?Type
    {
        $found = array_values($this->closures["{$startLine}-{$endLine}"] ?? []);

        return count($found) === 1 ? $found[0] : null;
    }

    public function macros(): array
    {
        return $this->macros;
    }

    public function macro(string $class, string $name): ?Type
    {
        return $this->macros[$class][$name] ?? null;
    }

    public function attachResult(ClassLikeResult|MethodResult $result): void
    {
        $this->result = $result;
    }

    public function result(): ClassLikeResult|MethodResult|null
    {
        return $this->result;
    }

    public function extends(): array
    {
        if (empty($this->extends) && $this->parent) {
            return $this->parent->extends();
        }

        return $this->extends;
    }

    public function implements(): array
    {
        return $this->implements;
    }

    public function traits(): array
    {
        return $this->traits;
    }

    public function addExtend(string $extend): void
    {
        $this->extends[] = $extend;
    }

    public function addImplement(string $implement): void
    {
        $this->implements[] = $implement;
    }

    public function setPath(string $path): void
    {
        $this->path = $path;
    }

    public function entityType(): ?EntityType
    {
        return $this->entityType;
    }

    public function constants(): array
    {
        return $this->constants;
    }

    public function fullPath(): ?string
    {
        if (! isset($this->path)) {
            if ($this->parent) {
                return $this->parent->fullPath();
            }

            return null;
        }

        return $this->path;
    }

    /**
     * @param  list<array{pos: int, line: int}>  $comments
     */
    public function setIgnoreMarkerComments(array $comments): void
    {
        $this->ignoreMarkerComments = $comments;
    }

    /**
     * @return list<array{pos: int, line: int}>
     */
    public function ignoreMarkerComments(): array
    {
        return $this->ignoreMarkerComments ?? $this->parent?->ignoreMarkerComments() ?? [];
    }

    public function path(): ?string
    {
        if (isset($this->path)) {
            return str_replace($_ENV['HOME'] ?? '', '~', $this->path);
        }

        if ($this->parent) {
            return $this->parent->path();
        }

        return null;
    }

    public function addConstant(string $constant, Type $type): void
    {
        $this->constants[$constant] = $type;
    }

    public function addValidationRule(string $key, array $rules): void
    {
        $this->validationRules[$key] = $rules;
    }

    public function validationRules(): array
    {
        return $this->validationRules;
    }

    public function getConstant(string $constant): ?Type
    {
        if (! array_key_exists($constant, $this->constants)) {
            if ($this->parent) {
                return $this->parent->getConstant($constant);
            }

            if (str_ends_with($constant, '*')) {
                return SurveyorType::mixed();
            }

            return SurveyorType::mixed();
        }

        return $this->constants[$constant] ?? SurveyorType::mixed();
    }

    public function setPendingDocBlock(Doc $docBlock): void
    {
        $this->pendingDocBlock = $docBlock;
    }

    public function getPendingDocBlock(): ?string
    {
        $block = $this->pendingDocBlock;
        $this->pendingDocBlock = null;

        return $block;
    }

    public function addReturnType(Type $returnType, int $lineNumber, bool $declared = false): void
    {
        $this->returnTypes[] = [
            'type' => $returnType,
            'lineNumber' => $lineNumber,
            'declared' => $declared,
        ];
    }

    public function returnTypes(): array
    {
        return $this->returnTypes;
    }

    public function setEntityType(EntityType $entityType): void
    {
        $this->entityType = $entityType;
    }

    public function setEntityName(string $entityName, bool $quietly = false): void
    {
        $this->entityName = $entityName;
        $this->stateTracker->setThis($entityName);

        if (! $quietly) {
            Debug::log('🔬 Scope: '.$entityName, level: Debug::VERBOSE);
        }
    }

    public function setNamespace(string $namespace): void
    {
        $this->namespace = $namespace;
    }

    public function parent(): ?self
    {
        return $this->parent;
    }

    public function newChildScope(): self
    {
        $instance = new self($this);

        if ($this->entityName) {
            $instance->setEntityName($this->entityName, true);
        }

        if ($this->methodName) {
            $instance->setMethodName($this->methodName, true);
        }

        if ($this->namespace) {
            $instance->setNamespace($this->namespace);
        }

        foreach ($this->state()->properties()->variables() as $name => $properties) {
            foreach ($properties as $property) {
                $instance->state()->properties()->addManually(
                    $name,
                    $property->type(),
                    $property->startLine(),
                    $property->startTokenPos(),
                    $property->endLine(),
                    $property->endTokenPos(),
                    $property->terminatedAt(),
                );
            }
        }

        foreach ($this->state()->variables()->variables() as $name => $properties) {
            foreach ($properties as $property) {
                $instance->state()->variables()->addManually(
                    $name,
                    $property->type(),
                    $property->startLine(),
                    $property->startTokenPos(),
                    $property->endLine(),
                    $property->endTokenPos(),
                    $property->terminatedAt(),
                );
            }
        }

        return $instance;
    }

    public function addTrait(string $trait): void
    {
        $this->traits[] = $trait;
    }

    public function addParameter(string $name, Type $type): void
    {
        $this->parameters[$name] = $type;
    }

    public function parameters(): array
    {
        return $this->parameters;
    }

    public function addUse(string $use, ?string $alias = null): void
    {
        $this->uses[$alias ?? $use] = $use;
    }

    public function uses(): array
    {
        return $this->uses;
    }

    /**
     * This scope, with names resolved the way another file resolves them. Template
     * bindings and the receiver stay, as they come from the call being resolved.
     */
    public function withImportsFrom(self $other): static
    {
        $copy = clone $this;
        $copy->uses = $other->uses();
        $copy->namespace = $other->namespace();

        return $copy;
    }

    public function getUse(string $candidate): string
    {
        if (in_array($candidate, ['static', 'self'])) {
            return $this->entityName ?? $this->parent?->getUse($candidate) ?? $candidate;
        }

        if (str_starts_with($candidate, '\\')) {
            return $candidate;
        }

        if (isset($this->uses[$candidate])) {
            return $this->uses[$candidate];
        }

        if ($this->namespace && Util::isClassOrInterface($this->namespace.'\\'.$candidate)) {
            return $this->namespace.'\\'.$candidate;
        }

        foreach ($this->uses as $alias => $use) {
            if (str_ends_with($alias, '\\'.$candidate)) {
                return $use;
            }
        }

        if ($this->parent) {
            return $this->parent->getUse($candidate);
        }

        if (Util::isClassOrInterface($candidate)) {
            return $candidate;
        }

        return $candidate;
    }

    public function resolveBuggyUse(string $candidate): string
    {
        if ($this->parent) {
            return $this->parent->resolveBuggyUse($candidate);
        }

        $parts = explode('\\', $candidate);
        $base = array_shift($parts);

        foreach ($this->uses as $alias => $use) {
            if ($alias === $base || str_ends_with($alias, '\\'.$base)) {
                return implode('\\', [$use, ...$parts]);
            }
        }

        return $candidate;
    }

    public function setMethodName(string $methodName, bool $quietly = false): void
    {
        $this->methodName = $methodName;

        if (! $quietly) {
            Debug::log("🔬 Scope: {$this->entityName}::{$methodName}", level: Debug::VERBOSE);
        }
    }

    public function namespace(): ?string
    {
        return $this->namespace;
    }

    public function addCase(string $case, ?Type $type): void
    {
        $this->constants[$case] = $type;
    }

    public function entityName(): ?string
    {
        return $this->entityName;
    }

    public function methodName(): ?string
    {
        return $this->methodName;
    }

    public function state()
    {
        return $this->stateTracker;
    }

    public function methodScope(string $methodName): Scope
    {
        throw new Exception('We hit method scope, lets figure out what to do about it');
        // return Arr::first(
        //     $this->children,
        //     fn($child) => $child->methodName() === $methodName,
        // );
    }

    public function startConditionAnalysis($quiet = false): void
    {
        if (! $quiet && Debug::$logLevel >= Debug::TRACE) {
            Debug::log('🟢 Starting condition analysis: '.$this->path());
        }

        $this->analyzingCondition = true;
    }

    public function endConditionAnalysis($quiet = false): void
    {
        if (! $quiet && Debug::$logLevel >= Debug::TRACE) {
            Debug::log('🔴 Ending condition analysis: '.$this->path());
        }

        $this->analyzingCondition = false;
    }

    public function pauseConditionAnalysis(): void
    {
        if ($this->analyzingConditionPaused || ! $this->analyzingCondition) {
            return;
        }

        if (Debug::$logLevel >= Debug::TRACE) {
            Debug::log('🟡 Pausing condition analysis: '.$this->path());
        }

        $this->analyzingConditionPaused = true;
        $this->endConditionAnalysis(true);
    }

    public function resumeConditionAnalysis(): void
    {
        if (! $this->analyzingConditionPaused) {
            return;
        }

        if (Debug::$logLevel >= Debug::TRACE) {
            Debug::log('🟠 Resuming condition analysis: '.$this->path());
        }

        $this->analyzingConditionPaused = false;
        $this->startConditionAnalysis(true);
    }

    public function analyzingConditionPaused(): bool
    {
        return $this->analyzingConditionPaused;
    }

    public function isAnalyzingCondition(): bool
    {
        return $this->analyzingCondition;
    }

    public function setTemplateTags(array $templateTags): void
    {
        $this->templateTags = $templateTags;
    }

    public function getTemplateTags(): array
    {
        if (count($this->templateTags) > 0) {
            return $this->templateTags;
        }

        if ($this->parent) {
            return $this->parent->getTemplateTags();
        }

        return [];
    }

    public function getTemplateTag(string $name): ?TemplateTagType
    {
        return Arr::first(
            $this->templateTags,
            fn ($tag) => $tag->name === $name,
        );
    }

    public function setReceiverType(ClassType $type): void
    {
        $this->receiverType = $type;
    }

    public function getReceiverType(): ?ClassType
    {
        return $this->receiverType;
    }
}
