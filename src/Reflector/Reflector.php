<?php

namespace Laravel\Surveyor\Reflector;

use Closure;
use DateInterval;
use DatePeriod;
use DateTimeInterface;
use Exception;
use Illuminate\Database\Eloquent\Attributes\Scope as LocalScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Facades\Facade;
use Laravel\Surveyor\Analysis\Condition;
use Laravel\Surveyor\Analysis\Scope;
use Laravel\Surveyor\Analyzed\ClassLikeResult;
use Laravel\Surveyor\Analyzed\MethodResult;
use Laravel\Surveyor\Analyzer\AnalyzedCache;
use Laravel\Surveyor\Analyzer\ResourceAnalyzer;
use Laravel\Surveyor\Concerns\LazilyLoadsDependencies;
use Laravel\Surveyor\Debug\Debug;
use Laravel\Surveyor\Parser\DocBlockParser;
use Laravel\Surveyor\Support\Util;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\CallableType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\Entities\InertiaRender;
use Laravel\Surveyor\Types\Entities\JsonApiResourceResponse;
use Laravel\Surveyor\Types\Entities\JsonResponse as JsonResponseEntity;
use Laravel\Surveyor\Types\Entities\ResourceResponse;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\ObjectType;
use Laravel\Surveyor\Types\TemplateTagType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Stmt\TraitUse;
use ReflectionClass;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;
use WeakMap;

class Reflector
{
    use LazilyLoadsDependencies;

    protected Scope $scope;

    protected array $cachedClasses = [];

    protected array $cachedFunctions = [];

    protected array $cachedMacros = [];

    protected array $resolvingMethods = [];

    /** @var array<string, true> */
    protected array $resolvingAliases = [];

    /**
     * Methods analyzed ahead of the traversal, kept off the class result so the
     * traversal's own answer replaces them rather than merging into them.
     *
     * @var WeakMap<ClassLikeResult, array<string, ?MethodResult>>|null
     */
    protected ?WeakMap $analyzedEarly = null;

    /** @var array{0: Node, 1: Closure}|null */
    protected ?array $argumentReader = null;

    /** @var array<string, list<string>> */
    protected array $cachedTraitUseDocBlocks = [];

    /**
     * Reflectors share one parser, and analyzing another file leaves it on
     * that file's imports, so it is put back on this one's before each use.
     */
    protected function getDocBlockParser(): DocBlockParser
    {
        $this->docBlockParser ??= app(DocBlockParser::class);

        if (isset($this->scope)) {
            $this->docBlockParser->setScope($this->scope);
        }

        return $this->docBlockParser;
    }

    public function setScope(Scope $scope)
    {
        $this->scope = $scope;
        $this->getDocBlockParser()->setScope($scope);
    }

    /**
     * Runs a lookup for a call whose arguments can be read, so that a template
     * bound to one of them can be told. The reader takes an argument and, for a
     * callback, the types it is called with.
     *
     * @template TResult
     *
     * @param  Closure(Expr, list<TypeContract>|null): ?TypeContract  $reader
     * @param  Closure(): TResult  $lookup
     * @return TResult
     */
    public function readingArguments(Node $call, Closure $reader, Closure $lookup): mixed
    {
        $previous = $this->argumentReader;
        $this->argumentReader = [$call, $reader];

        try {
            return $lookup();
        } finally {
            $this->argumentReader = $previous;
        }
    }

    /**
     * @param  list<TypeContract>|null  $calledWith
     */
    public function argumentType(Node $call, Expr $argument, ?array $calledWith = null): ?TypeContract
    {
        // Looking up one call can start on another, whose arguments belong to another scope.
        if ($this->argumentReader === null || $this->argumentReader[0] !== $call) {
            return null;
        }

        $scope = $this->scope;

        try {
            $type = $this->argumentReader[1]($argument, $calledWith);

            return $type instanceof Condition ? $type->type : $type;
        } finally {
            $this->setScope($scope);
        }
    }

    public function functionReturnType(string $name, ?Node $node = null): array
    {
        if (! function_exists($name)) {
            return [Type::mixed()];
        }

        $returnTypes = [];
        $reflection = $this->reflectFunction($name);

        if ($known = $this->tryKnownFunctions($name, $node)) {
            return $known;
        }

        if ($reflection->hasReturnType()) {
            $returnTypes[] = $this->returnType($reflection->getReturnType());
        }

        if ($reflection->getDocComment()) {
            $this->getDocBlockParser()->parseTemplateTags($reflection->getDocComment());

            array_push(
                $returnTypes,
                ...$this->getDocBlockParser()->parseReturn($reflection->getDocComment(), $node, $this->argumentType(...)),
            );
        }

        return $returnTypes;
    }

    protected function reflectFunction(string $name): ReflectionFunction
    {
        return $this->cachedFunctions[$name] ??= new ReflectionFunction($name);
    }

    protected function tryKnownFunctions(string $name, ?CallLike $node = null): ?array
    {
        return match ($name) {
            'array_merge' => $this->handleFunctionArrayMerge($node),
            'compact' => $this->handleFunctionCompact($node),
            'app' => $this->handleFunctionApp($node),
            'get_class_vars' => $this->handleFunctionGetClassVars($node),
            'value' => $this->handleFunctionValue($node),
            default => null,
        };
    }

    /**
     * value() calls a callback it is given, wherever that callback was kept.
     */
    protected function handleFunctionValue(?CallLike $node): ?array
    {
        if ($node === null || $node->isFirstClassCallable() || ! $argument = $node->getArgs()[0] ?? null) {
            return null;
        }

        $given = $this->argumentType($node, $argument->value);
        $kinds = $given instanceof UnionType ? $given->types : [$given];

        if (! collect($kinds)->contains(fn ($kind) => $kind instanceof CallableType)) {
            return null;
        }

        return [Type::either(...array_map(fn ($kind) => $kind instanceof CallableType ? $kind->returnType : $kind, $kinds))];
    }

    protected function handleFunctionArrayMerge(?CallLike $node): ?array
    {
        $args = collect($node->getArgs())
            ->map(fn ($arg) => $this->preferReturnedLiteral(
                $arg->value,
                $this->getNodeResolver()->from($arg->value, $this->scope),
            ))
            ->filter(fn ($arg) => Type::is($arg, ArrayType::class, UnionType::class));

        if ($args->every(fn ($arg) => $arg instanceof ArrayType)) {
            return [
                Type::array($args->flatMap(fn (ArrayType $arg) => $arg->value)->all()),
            ];
        }

        $possibilities = $args->map(function ($arg) {
            if ($arg instanceof UnionType) {
                return collect($arg->getTypes())->filter(fn ($type) => $type instanceof ArrayType)->all();
            }

            return [$arg];
        });

        $firstSet = $possibilities->shift();
        $cartesian = collect($firstSet)->crossJoin(...$possibilities);

        $results = $cartesian->map(fn ($combination) => Type::array(
            collect($combination)->flatMap(fn (ArrayType $arrType) => $arrType->value)->all()
        ));

        return [Type::union(...$results)];
    }

    protected function handleFunctionCompact(?CallLike $node): ?array
    {
        $arr = collect($node->getArgs())->flatMap(function ($arg) {
            if ($arg->value instanceof Node\Scalar\String_) {
                $arg->name = new Node\Identifier($arg->value->value);

                return [
                    $arg->value->value => $this->scope->state()->getAtLine($arg)?->type() ?? Type::mixed(),
                ];
            }

            return null;
        })->filter();

        return [Type::array($arr->all())];
    }

    protected function handleFunctionApp(?CallLike $node): ?array
    {
        if (count($node->getArgs()) === 0) {
            return [new ClassType(Application::class)];
        }

        $firstArg = $node->getArgs()[0];

        if ($firstArg->value instanceof Node\Scalar\String_) {
            $class = app()->getAlias($firstArg->value->value);

            return [Util::isClassOrInterface($class) ? new ClassType($class) : Type::mixed()];
        }

        $abstract = $this->getNodeResolver()->from($firstArg->value, $this->scope);

        // app(Foo::class) makes a Foo, not another class name.
        if ($abstract instanceof ClassType && $abstract->isClassString()) {
            return [new ClassType($abstract->value)];
        }

        return [$abstract];
    }

    protected function handleFunctionGetClassVars(?CallLike $node): ?array
    {
        $result = $this->getNodeResolver()->from(
            $node->getArgs()[0]->value,
            $this->scope,
        );

        if (! $result instanceof ClassType) {
            return null;
        }

        $reflection = $this->reflectClass($result->value);

        $reflectedProperties = $reflection->getProperties(ReflectionProperty::IS_PUBLIC);

        $properties = [];

        foreach ($reflectedProperties as $property) {
            $properties[$property->getName()] = $this->propertyType($property->getName(), $result->value);
        }

        return [Type::array($properties)];
    }

    public function propertyType(string $name, ClassType|string $class, ?Node $node = null): ?TypeContract
    {
        $reflection = $this->reflectClass($class);

        if ($reflection->getName() === DateInterval::class) {
            return match ($name) {
                'd' => Type::int(),
                'days' => Type::int(),
                'f' => Type::float(),
                'h' => Type::int(),
                'i' => Type::int(),
                'invert' => Type::int(),
                'm' => Type::int(),
                's' => Type::int(),
                'y' => Type::int(),
                default => null,
            };
        }

        if ($reflection->getName() === DatePeriod::class) {
            return match ($name) {
                'current' => Type::from(DateTimeInterface::class),
                'end' => Type::from(DateTimeInterface::class),
                'include_end_date' => Type::bool(),
                'include_start_date' => Type::bool(),
                'interval' => Type::from(DateInterval::class),
                'recurrences' => Type::int(),
                'start' => Type::from(DateTimeInterface::class),
                default => null,
            };
        }

        // JsonResource documents its $resource as mixed, while each resource says which class it wraps.
        if ($name === 'resource' && $this->inheritsUntypedResource($reflection)) {
            $documented = $reflection->getDocComment()
                ? $this->withImportsOf($reflection, fn () => $this->getDocBlockParser()->parseProperties($reflection->getDocComment()))
                : [];

            if (isset($documented[$name])) {
                return $documented[$name]['type'];
            }

            $wrapped = app(ResourceAnalyzer::class)->wrappedClass($reflection->getName());

            return $wrapped === null ? Type::mixed() : new ClassType($wrapped);
        }

        if ($reflection->hasProperty($name) && ! $this->goesThroughMagicGet($reflection, $name)) {
            $propertyReflection = $reflection->getProperty($name);

            if (
                $propertyReflection->getDocComment()
                && $result = $this->withImportsOf($propertyReflection->getDeclaringClass(), fn () => $this->getDocBlockParser()->parseVar($propertyReflection->getDocComment()))
            ) {
                return $result;
            }

            if ($propertyReflection->hasType()) {
                return $this->returnType($propertyReflection->getType());
            }

            if ($propertyReflection->isStatic() && $propertyReflection->hasDefaultValue()) {
                return Type::ofValue($propertyReflection->getValue());
            }
        }

        $reflections = [$reflection, ...$reflection->getTraits()];
        $current = $reflection;

        while ($current->getParentClass()) {
            $reflections[] = $current->getParentClass();
            $current = $current->getParentClass();
        }

        foreach ($reflections as $ref) {
            if ($ref->getDocComment()) {
                $result = $this->withImportsOf($ref, fn () => $this->getDocBlockParser()->parseProperties($ref->getDocComment()));

                if (array_key_exists($name, $result)) {
                    return $result[$name]['type'];
                }
            }
        }

        if ($reflection->isSubclassOf(Model::class) && $reflection->hasMethod($name)) {
            return $this->modelPropertyType($reflection, $name);
        }

        // A resource passes what it doesn't have on to the model it wraps.
        if ($this->inheritsUntypedResource($reflection) && ! $reflection->hasProperty($name)) {
            $wrapped = app(ResourceAnalyzer::class)->wrappedClass($reflection->getName());

            if ($wrapped !== null && is_subclass_of($wrapped, Model::class) && $type = $this->propertyType($name, new ClassType($wrapped), $node)) {
                return $type;
            }
        }

        if ($reflection->getName() === 'BackedEnum' && $name === 'value') {
            return Type::union(Type::string(), Type::int());
        }

        if ($this->scope->entityName() !== $reflection->getName()) {
            $analyzed = $this->getAnalyzer()->analyze($reflection->getFileName());
            $scope = $analyzed->analyzed();

            // If we've gotten this far, check the scope and see if we've already figured it out
            return $scope->state()->properties()->get($name);
        }

        // If we've gotten this far, check the scope and see if we've already figured it out
        if ($result = $this->scope->state()->properties()->get($name)) {
            return $result;
        }

        return null;
    }

    /**
     * PHP hands a property the caller can't see to __get(), so $boat->hidden is
     * the column of that name and not the list Eloquent keeps in $hidden.
     */
    protected function goesThroughMagicGet(ReflectionClass $reflection, string $name): bool
    {
        $property = $reflection->getProperty($name);

        if ($property->isPublic() || ! $reflection->hasMethod('__get')) {
            return false;
        }

        $caller = $this->scope->entityName();

        if ($caller === null) {
            return true;
        }

        $declaring = $property->getDeclaringClass()->getName();

        return $property->isPrivate()
            ? $caller !== $declaring
            : ! is_a($caller, $declaring, true) && ! is_a($declaring, $caller, true);
    }

    /**
     * What $model->posts holds: the result of the accessor or relation, not what the method returns.
     */
    protected function modelPropertyType(ReflectionClass $reflection, string $name): ?TypeContract
    {
        $result = $this->scope->entityName() === $reflection->getName()
            ? $this->scope->result()
            : $this->getAnalyzer()->analyze($reflection->getFileName())->result();
        $property = $result instanceof ClassLikeResult ? $result->property($name) : null;

        if ($property?->modelRelation && $property->type instanceof ArrayShapeType) {
            return (new ClassType(Collection::class))->setGenericTypes([Type::int(), $property->type->valueType]);
        }

        // Reading the property gives the column, and only JSON prefers the relation.
        return $property?->column->type ?? $property?->type;
    }

    protected function inheritsUntypedResource(ReflectionClass $reflection): bool
    {
        return $reflection->isSubclassOf(JsonResource::class)
            && ! $reflection->isSubclassOf(ResourceCollection::class)
            && $reflection->getProperty('resource')->getDeclaringClass()->getName() === JsonResource::class;
    }

    public function constantType(string $constant, ClassType|string $class, ?Node $node = null): ?TypeContract
    {
        try {
            $reflection = $this->reflectClass($class);
        } catch (Throwable $e) {
            Debug::error($e, 'Error reflecting class');

            return null;
        }

        if (! $reflection->hasConstant($constant)) {
            return null;
        }

        $constantValue = $reflection->getConstant($constant);

        return Type::ofValue($constantValue);
    }

    public function methodReturnType(ClassType|string $class, string $method, ?Node $node = null): array
    {
        $className = $class instanceof ClassType ? $class->value : $class;
        $reflection = $this->facadeAnswering($className, $method) ?? $this->reflectClass($class);

        $scopeToRestore = null;

        // Looking at another class means resolving names against that class's
        // imports, so the scope in hand is put back before returning.
        if ($this->scope->entityName() !== $reflection->getName()) {
            $previous = $this->scope;
            $scope = $this->scopeOf($reflection);
            $this->setScope($previous);

            if ($scope) {
                $scopeToRestore = $previous;
                $this->setScope($scope);
            }
        }

        if ($class instanceof ClassType && count($class->genericTypes()) > 0) {
            $templateTags = $this->scope->getTemplateTags();

            if (count($templateTags) === 0 && $reflection->getDocComment()) {
                $this->getDocBlockParser()->parseTemplateTags($reflection->getDocComment());
                $templateTags = $this->scope->getTemplateTags();
            }

            if (count($templateTags) > 0) {
                $genericTypes = $class->genericTypes();
                $overriddenTags = array_map(
                    fn ($index, $tag) => isset($genericTypes[$tag->name]) || isset($genericTypes[$index])
                        ? new TemplateTagType($tag->name, $genericTypes[$tag->name] ?? $genericTypes[$index], $tag->default, $tag->lowerBound, $tag->description)
                        : $tag,
                    array_keys($templateTags),
                    $templateTags,
                );

                $scopeToRestore ??= $this->scope;
                $tempScope = clone $this->scope;
                $tempScope->setTemplateTags(array_values($overriddenTags));
                $tempScope->setReceiverType($class);
                $this->setScope($tempScope);

                $this->resolveUseTraitBindings($reflection);
            }
        }

        try {
            if ($reflection->isSubclassOf(Model::class) && $relation = $this->relationCalled($method)) {
                return [$relation];
            }

            if ($method === 'cases' && $reflection->isEnum()) {
                return [Type::arrayShape(Type::int(), new ClassType($reflection->getName()))];
            }

            if ($parentType = $this->genericParentDeclaring($class, $reflection, $method)) {
                return $this->methodReturnType($parentType, $method, $node);
            }

            $returnTypes = [];

            $methodReflection = $reflection->hasMethod($method) ? $reflection->getMethod($method) : null;

            if ($methodReflection !== null) {
                $method = $methodReflection->getName();

                $documented = $this->parseMethodDocBlock($methodReflection, $reflection, $node);
                $native = $methodReflection->getReturnType();
                $receiver = $this->scope->getReceiverType();

                if ($documented === [] && $receiver && $native instanceof ReflectionNamedType && $native->getName() === 'static') {
                    $returnTypes[] = (clone $receiver)->nullable($native->allowsNull());
                } elseif ($native !== null) {
                    $returnTypes[] = $this->returnType($native);
                }

                array_push($returnTypes, ...$documented);
            }

            if ($reflection->getDocComment()) {
                array_push(
                    $returnTypes,
                    ...$this->parseDocBlock($reflection->getDocComment(), $node)
                );
            }

            if ($methodReflection === null && $returnTypes === [] && $tagged = $this->taggedMethod($reflection, $method)) {
                return [$tagged];
            }

            if (count($returnTypes) === 0 && $reflection->isSubclassOf(Model::class)) {
                array_push(
                    $returnTypes,
                    ...$this->methodReturnType(
                        (new ClassType(Builder::class))->setGenericTypes([new ClassType($reflection->getName())]),
                        $method,
                        $node,
                    ),
                );
            }

            if (count($returnTypes) === 0 && $reflection->getDocComment()) {
                $mixins = $this->getDocBlockParser()->parseMixins($reflection->getDocComment());

                foreach ($mixins as $mixin) {
                    if (! $mixin instanceof ClassType) {
                        continue;
                    }

                    try {
                        $mixinReflection = $this->reflectClass($mixin->value);
                    } catch (Throwable $e) {
                        continue;
                    }

                    if ($mixinReflection->hasMethod($method)) {
                        $mixed = $this->methodReturnType($mixin, $method, $node);
                        $returnsSelf = count($mixed) === 1 && $mixed[0]->id() === $mixin->id() && $this->staysInChain($reflection);

                        array_push($returnTypes, ...($returnsSelf ? [$class instanceof ClassType ? clone $class : new ClassType($className)] : $mixed));
                        break;
                    }
                }
            }

            if ($methodReflection === null && $class instanceof ClassType && $forwarded = $this->forwardedToQuery($class, $method, $returnTypes, $node)) {
                return $forwarded;
            }

            if (count($returnTypes) === 0 && $this->inheritsUntypedResource($reflection)) {
                $wrapped = app(ResourceAnalyzer::class)->wrappedClass($reflection->getName());

                if ($wrapped !== null) {
                    array_push($returnTypes, ...$this->methodReturnType(new ClassType($wrapped), $method, $node));
                }
            }

            // Resource class names omit their response data. Preserve the analyzed
            // shape, including when its helper has not been visited yet, without
            // replacing the generic contracts of unrelated methods.
            $methodScope = $this->classScope($this->scope);

            if ($methodScope === null && $methodReflection !== null
                && $methodReflection->getFileName() === $reflection->getFileName()
                && ($this->mayReturnResource($returnTypes) || ($this->containsJsonResponse($returnTypes) && ! Util::isVendorPath($reflection->getFileName() ?: '')))) {
                $methodScope = $this->analyzedClassScope($reflection);
            }

            if ($methodScope?->result()?->name() === $reflection->getName() && $methodReflection !== null) {
                $analyzedMethod = $methodScope->result()->getMethod($method);

                if ($analyzedMethod === null && ($this->containsResourceType(Type::union(...$returnTypes)) || $this->containsJsonResponse($returnTypes))
                    && $methodReflection->getDeclaringClass()->getName() === $reflection->getName()) {
                    $analyzedMethod = $this->analyzeMethodNow($methodReflection, $methodScope);
                }

                $inferred = $analyzedMethod?->returnType();

                if ($inferred !== null && ($this->containsResourceType($inferred) || $this->containsJsonResponse([$inferred]))) {
                    $returnTypes[] = $inferred;
                    $described = Type::union(...$returnTypes);
                    $returnTypes = [$described instanceof UnionType ? $described->reconcile() : $described];
                }
            }

            if ($methodReflection !== null && $this->declaresOnlyAResponse($returnTypes)
                && ($sent = $this->typeFromBody($methodReflection)) && $this->showsWhatIsSent($sent)) {
                return [$sent];
            }

            if ($methodReflection !== null && $this->saysLittle($returnTypes) && $inferred = $this->typeFromBody($methodReflection, calledAsParent: $node instanceof Expr\StaticCall && $node->class instanceof Node\Name && $node->class->toString() === 'parent')) {
                return [$inferred];
            }

            if ($methodReflection !== null && $loaded = $this->loadedModels($methodReflection, $returnTypes)) {
                return [$loaded];
            }

            if (count($returnTypes) > 0) {
                return $returnTypes;
            }

            $macroName = $node ? $this->macroName($node) : null;

            if ($macroName === null || ! $reflection->isInstantiable() || ! $this->hasMacro($className, $macroName)) {
                return [Type::mixed()];
            }

            return $this->cachedMacros[$className][$macroName] ??= $this->resolveMacro($reflection, $macroName);
        } finally {
            if ($scopeToRestore !== null) {
                $this->setScope($scopeToRestore);
            }
        }
    }

    /**
     * What a name stands for when a class declares it with @phpstan-type or imports it.
     */
    public function typeAlias(string $name, Scope $scope): ?TypeContract
    {
        $class = $scope->entityName();
        $key = $class.'::'.$name;

        if (isset($this->resolvingAliases[$key]) || $class === null || ! Util::isClassOrInterface($class)) {
            return null;
        }

        $docBlock = (new ReflectionClass($class))->getDocComment();

        if (! $docBlock || ! str_contains($docBlock, $name)) {
            return null;
        }

        $scopeToRestore = $this->scope ?? null;
        $this->resolvingAliases[$key] = true;

        try {
            $this->setScope($scope);
            $alias = $this->getDocBlockParser()->parseTypeAlias($docBlock, $name);

            if (! is_array($alias)) {
                return $alias;
            }

            [$from, $original] = $alias;
            $from = $scope->getUse($from);

            if (! Util::isClassOrInterface($from) || ! $file = $this->reflectClass($from)->getFileName()) {
                return null;
            }

            $fromScope = $this->getAnalyzer()->outline($file);

            return $fromScope === null ? null : $this->typeAlias($original, $fromScope);
        } finally {
            unset($this->resolvingAliases[$key]);

            if ($scopeToRestore !== null) {
                $this->setScope($scopeToRestore);
            }
        }
    }

    /**
     * What an @method tag says, on the class itself, its parents or their traits.
     */
    protected function taggedMethod(ReflectionClass $reflection, string $method): ?TypeContract
    {
        $pattern = '/@method\s[^\n]*\b'.preg_quote($method, '/').'\s*\(/';

        for ($class = $reflection; $class; $class = $class->getParentClass()) {
            foreach ([$class, ...array_values($class->getTraits())] as $source) {
                $docBlock = $source->getDocComment();

                if ($docBlock && preg_match($pattern, $docBlock)) {
                    return $this->getDocBlockParser()->parseMethods($docBlock)[$method] ?? null;
                }
            }
        }

        return null;
    }

    /**
     * The relation $model->posts() gives, as opposed to the models of $model->posts.
     */
    protected function relationCalled(string $method): ?TypeContract
    {
        $result = $this->scope->result();
        $relation = $result instanceof ClassLikeResult ? $result->method($method) : null;

        return $relation?->isModelRelation() ? $relation->returnType() : null;
    }

    /**
     * What a relation or an Eloquent builder answers to a call it passes on to
     * the query underneath: itself, whenever the query would answer with itself.
     *
     * @param  list<TypeContract>  $returnTypes
     * @return list<TypeContract>|null
     */
    protected function forwardedToQuery(ClassType $class, string $method, array $returnTypes, ?Node $node): ?array
    {
        $isRelation = is_a($class->value, Relation::class, true);

        if (! $isRelation && ! is_a($class->value, Builder::class, true)) {
            return null;
        }

        $model = array_values($class->genericTypes())[0] ?? null;

        if ($isRelation && $model instanceof ClassType) {
            $returnTypes = $this->methodReturnType((new ClassType(Builder::class))->setGenericTypes([$model]), $method, $node);
        } elseif ($returnTypes === [] && $model instanceof ClassType && $this->isLocalScope($model, $method)) {
            return [$class];
        }

        $returned = $returnTypes === [] ? null : Type::union(...$returnTypes);

        return match (true) {
            $returned === null, $returned instanceof MixedType => null,
            $returned instanceof ClassType && (is_a($returned->resolved(), Builder::class, true) || is_a($returned->resolved(), QueryBuilder::class, true)) => [$class],
            default => $returnTypes,
        };
    }

    /**
     * Whether a class that passes unknown calls on hands itself back when the
     * object behind it returns itself, as a decorated query does.
     */
    protected function staysInChain(ReflectionClass $class): bool
    {
        if (! $class->hasMethod('__call')) {
            return false;
        }

        $forward = $class->getMethod('__call');
        $lines = $forward->getFileName() ? file($forward->getFileName()) : false;

        if ($lines === false) {
            return false;
        }

        $body = implode('', array_slice($lines, $forward->getStartLine() - 1, $forward->getEndLine() - $forward->getStartLine() + 1));

        return preg_match('/\breturn \$this;|->forwardDecoratedCallTo\(/', $body) === 1;
    }

    protected function isLocalScope(ClassType $model, string $method): bool
    {
        if (! is_a($model->value, Model::class, true)) {
            return false;
        }

        $reflection = $this->reflectClass($model);

        return $reflection->hasMethod('scope'.ucfirst($method))
            || ($reflection->hasMethod($method) && $reflection->getMethod($method)->getAttributes(LocalScope::class) !== []);
    }

    /**
     * `: Response` is true of any page, JSON or redirect, so it never says which one a helper sends.
     *
     * @param  list<TypeContract>  $returnTypes
     */
    protected function declaresOnlyAResponse(array $returnTypes): bool
    {
        $declared = $returnTypes === [] ? null : Type::union(...$returnTypes);

        return $declared !== null && ! $this->showsWhatIsSent($declared) && collect($declared instanceof UnionType ? $declared->types : [$declared])
            ->contains(fn (TypeContract $type) => $type instanceof ClassType
                && (is_a($type->resolved(), SymfonyResponse::class, true) || is_a($type->resolved(), 'Inertia\\Response', true)));
    }

    protected function showsWhatIsSent(TypeContract $type): bool
    {
        return match (true) {
            $type instanceof UnionType => collect($type->types)->contains(fn (TypeContract $member) => $this->showsWhatIsSent($member)),
            default => $type instanceof InertiaRender
                || $type instanceof JsonResponseEntity
                || $type instanceof ResourceResponse
                || $type instanceof JsonApiResourceResponse,
        };
    }

    /**
     * @param  list<TypeContract>  $returnTypes
     */
    protected function saysLittle(array $returnTypes): bool
    {
        $type = $returnTypes === [] ? Type::mixed() : Type::union(...$returnTypes);

        return $type instanceof MixedType
            || ($type instanceof ArrayType && $type->value === [] && ! $type->isKnownEmpty())
            || ($type instanceof ArrayShapeType && $type->valueType instanceof MixedType);
    }

    /**
     * What a method's body returns, for one whose declaration doesn't say.
     * Packages are left out: their bodies are written for every app, so they
     * rarely say more than the declaration does. A class that calls parent::
     * builds on that very body, so there it counts.
     */
    protected function typeFromBody(ReflectionMethod $method, bool $calledAsParent = false): ?TypeContract
    {
        $path = $method->getFileName();

        // A method that calls itself has no answer of its own to build on yet.
        if ($method->getName() === $this->scope->methodName() && $method->class === $this->scope->entityName()) {
            return null;
        }

        if ($method->isAbstract() || ! $path || (Util::isVendorPath($path) && ! $calledAsParent)) {
            return null;
        }

        $type = $this->analyzedMethod($method)?->returnType();

        return $type === null || $this->saysLittle([$type]) ? null : $type;
    }

    /**
     * A declaration names the models a method returns, but can't say that only
     * some of their columns or relations were loaded. The body can.
     *
     * @param  list<TypeContract>  $returnTypes
     */
    protected function loadedModels(ReflectionMethod $method, array $returnTypes): ?TypeContract
    {
        $declared = $returnTypes === [] ? null : Type::union(...$returnTypes);

        if ($declared === null || ! $this->namesModel($declared)) {
            return null;
        }

        $returned = $this->typeFromBody($method);

        return $returned !== null && $returned->id() !== $declared->id() && Type::declares($declared, $returned)
            ? $returned->nullable($returned->isNullable() || $declared->isNullable())
            : null;
    }

    protected function namesModel(TypeContract $type): bool
    {
        return $type instanceof ClassType
            ? is_subclass_of($type->resolved(), Model::class) || collect($type->genericTypes())->contains(fn ($generic) => $generic instanceof TypeContract && $this->namesModel($generic))
            : $type instanceof UnionType && collect($type->types)->contains($this->namesModel(...));
    }

    /**
     * Whether a body could return a resource without breaking its declaration.
     *
     * @param  list<TypeContract>  $returnTypes
     */
    protected function mayReturnResource(array $returnTypes): bool
    {
        $type = $returnTypes === [] ? Type::mixed() : Type::union(...$returnTypes);

        foreach ($type instanceof UnionType ? $type->types : [$type] as $member) {
            if ($member instanceof MixedType || $member instanceof ObjectType || $member instanceof ArrayType || $member instanceof ArrayShapeType) {
                return true;
            }

            if ($member instanceof ClassType
                && (is_a($member->resolved(), JsonResource::class, true) || is_a(JsonResource::class, $member->resolved(), true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The scope a class's names resolve against, and for a model its relations.
     */
    protected function scopeOf(ReflectionClass $class): ?Scope
    {
        $file = $class->getFileName() ?: '';

        if ($class->isSubclassOf(Model::class)) {
            $scope = $this->getAnalyzer()->analyze($file)->analyzed();

            // One still being analyzed has nothing to show yet, not even its imports.
            if ($scope?->entityName() !== null) {
                return $scope;
            }
        }

        return $this->getAnalyzer()->outline($file);
    }

    /**
     * A docblock names classes as its own file imports them, not as the file that reads it does.
     *
     * @template TResult
     *
     * @param  ReflectionClass<object>  $class
     * @param  Closure(): TResult  $read
     * @return TResult
     */
    protected function withImportsOf(ReflectionClass $class, Closure $read): mixed
    {
        $file = $class->getFileName();

        if (! $file || ! isset($this->scope) || $this->scope->fullPath() === $file) {
            return $read();
        }

        $scope = $this->scope;

        try {
            $declaring = $this->getAnalyzer()->outline($file);
            $this->setScope($declaring ?? $scope);

            return $read();
        } finally {
            $this->setScope($scope);
        }
    }

    protected function analyzedClassScope(ReflectionClass $class): ?Scope
    {
        $scope = $this->scope;

        try {
            return $this->classScope($this->getAnalyzer()->analyze($class->getFileName() ?: '')->analyzed());
        } finally {
            $this->setScope($scope);
        }
    }

    protected function containsJsonResponse(array $types): bool
    {
        foreach ($types as $type) {
            if ($type instanceof UnionType ? $this->containsJsonResponse($type->types) : $type instanceof ClassType && $type->resolved() === JsonResponse::class) {
                return true;
            }
        }

        return false;
    }

    protected function containsResourceType(TypeContract $type): bool
    {
        if ($type instanceof ClassType && is_a($type->resolved(), JsonResource::class, true)) {
            return true;
        }

        $types = match (true) {
            $type instanceof UnionType => $type->types,
            $type instanceof ArrayType => $type->value,
            $type instanceof ArrayShapeType => [$type->valueType],
            default => [],
        };

        foreach ($types as $inner) {
            if ($inner instanceof TypeContract && $this->containsResourceType($inner)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Trade a type that names no keys for the array literal the call behind it
     * returns, where there is one to find.
     *
     * A return type of `array` says nothing about what is inside, and neither
     * does `array<string, mixed>`, while the body often spells the keys out.
     * Going by the declaration alone, spreading such a call into another array
     * or merging it with one contributes nothing.
     */
    public function preferReturnedLiteral(Node $expr, mixed $resolved): mixed
    {
        if ($resolved instanceof ArrayType && $resolved->value !== []) {
            return $resolved;
        }

        return $this->returnedArrayLiteral($expr) ?? $resolved;
    }

    /**
     * Only asked of a call a class makes on itself, which keeps it to the
     * class's own methods and the traits it uses.
     */
    protected function returnedArrayLiteral(Node $call): ?ArrayType
    {
        if (! $this->isCalledOnThis($call) || ! $call->name instanceof Node\Identifier) {
            return null;
        }

        // A method that calls itself has no answer of its own to build on yet.
        if ($call->name->name === $this->scope->methodName()) {
            return null;
        }

        try {
            $reflection = $this->reflectClass($this->scope->entityName() ?? '');
        } catch (Throwable $e) {
            return null;
        }

        if (! $reflection->hasMethod($call->name->name)) {
            return null;
        }

        return $this->arrayLiteral($this->analyzedMethod($reflection->getMethod($call->name->name)));
    }

    protected function arrayLiteral(?MethodResult $method): ?ArrayType
    {
        $returned = $method ? Type::collapseArrays($method->returnType()) : null;

        return $returned instanceof ArrayType && $returned->value !== [] ? $returned : null;
    }

    /**
     * @phpstan-assert-if-true Expr\MethodCall $node
     */
    protected function isCalledOnThis(Node $node): bool
    {
        return $node instanceof Expr\MethodCall
            && $node->var instanceof Expr\Variable
            && $node->var->name === 'this';
    }

    /**
     * What analysis made of a method, read from the file it is written in,
     * which for a method that comes from a trait or a parent class is that
     * trait's or parent's own file.
     */
    public function analyzedMethod(ReflectionMethod $method): ?MethodResult
    {
        $path = $method->getFileName();

        if (! $path) {
            return null;
        }

        // The file being analyzed has no finished result to ask yet. Methods
        // above the one in hand have been through; one further down has not.
        if (AnalyzedCache::isInProgress($path)) {
            $classScope = $this->classScope($this->scope);
            $result = $classScope?->result();

            if (! $result instanceof ClassLikeResult || $result->filePath() !== $path) {
                return null;
            }

            return $result->getMethod($method->getName())
                ?? $this->analyzeMethodNow($method, $classScope);
        }

        $scope = $this->scope;

        try {
            $result = $this->getAnalyzer()->analyze($path)->result();
        } finally {
            $this->setScope($scope);
        }

        return $result instanceof ClassLikeResult ? $result->getMethod($method->getName()) : null;
    }

    /**
     * Analyze one method of the class in progress ahead of the traversal, for a
     * caller that needs it before the file reaches it.
     */
    protected function analyzeMethodNow(ReflectionMethod $method, Scope $classScope): ?MethodResult
    {
        $result = $classScope->result();

        if (! $result instanceof ClassLikeResult) {
            return null;
        }

        $name = $method->getName();
        $early = ($this->analyzedEarly ??= new WeakMap)[$result] ?? [];

        if (array_key_exists($name, $early)) {
            return $early[$name];
        }

        $key = $result->name().'::'.$name;

        // Two methods that need each other would otherwise analyze each other
        // without end. A method already on the result is one marked to be left
        // out, which has no answer to give.
        if (isset($this->resolvingMethods[$key]) || $result->method($name) !== null) {
            return null;
        }

        $this->resolvingMethods[$key] = true;
        $currentScope = $this->scope;

        try {
            $analyzed = $this->getParser()->parseMethod($method, $classScope);
            $this->analyzedEarly[$result] = [...$this->analyzedEarly[$result] ?? [], $name => $analyzed];

            return $analyzed;
        } finally {
            $result->forgetMethod($name);
            unset($this->resolvingMethods[$key]);
            $this->setScope($currentScope);
        }
    }

    protected function classScope(?Scope $scope): ?Scope
    {
        while ($scope !== null && ! $scope->result() instanceof ClassLikeResult) {
            $scope = $scope->parent();
        }

        return $scope;
    }

    /**
     * A generic class whose method lives on a generic parent has to hand its
     * bound templates up through its @extends tag, or the parent's templates
     * (e.g. TValue) reach the caller unbound.
     */
    protected function genericParentDeclaring(ClassType|string $class, ReflectionClass $reflection, string $method): ?ClassType
    {
        if (! $class instanceof ClassType || count($class->genericTypes()) === 0 || ! $reflection->hasMethod($method)) {
            return null;
        }

        $declaring = $reflection->getMethod($method)->getDeclaringClass();
        $parent = $reflection->getParentClass();

        if (! $parent || $declaring->getName() === $reflection->getName() || ! $reflection->isSubclassOf($declaring->getName())) {
            return null;
        }

        foreach ($this->getDocBlockParser()->parseExtendsTags($reflection->getDocComment() ?: '') as $extends) {
            if ($extends instanceof ClassType && ltrim($extends->value, '\\') === $parent->getName() && count($extends->genericTypes()) > 0) {
                return $extends;
            }
        }

        return null;
    }

    /**
     * Resolve @use Trait<Type> bindings and inject the trait's template param
     * mappings into the current scope, so that methods defined in a trait that
     * reference the trait's own template params (e.g. TValue) resolve to the
     * concrete types passed via @use.
     */
    protected function resolveUseTraitBindings(ReflectionClass $reflection): void
    {
        $fileName = $reflection->getFileName();

        if (! $fileName || ! file_exists($fileName)) {
            return;
        }

        $useBindings = $this->parseTraitUseBindings($reflection, $fileName);

        if (empty($useBindings)) {
            return;
        }

        $additionalTags = [];

        foreach ($useBindings as $traitName => $boundTypes) {
            try {
                $traitReflection = $this->reflectClass($traitName);
            } catch (Throwable $e) {
                continue;
            }

            $traitParamNames = $this->getDocBlockParser()->getTemplateTagNames(
                $traitReflection->getDocComment() ?: ''
            );

            foreach ($traitParamNames as $index => $paramName) {
                $boundType = $boundTypes[$index] ?? null;

                if ($boundType !== null && ! $this->scope->getTemplateTag($paramName)) {
                    $additionalTags[] = new TemplateTagType($paramName, $boundType, null, null, null);
                }
            }
        }

        if (! empty($additionalTags)) {
            $this->scope->setTemplateTags([...$this->scope->getTemplateTags(), ...$additionalTags]);
        }
    }

    /**
     * Parse the PHP source file of a class to extract @use Trait<Type> bindings
     * declared on trait use statements.
     *
     * Returns an array keyed by fully-qualified trait name, with values being
     * arrays of resolved Surveyor Type objects corresponding to the bound generic
     * type arguments.
     *
     * @return array<string, list<TypeContract>>
     */
    protected function parseTraitUseBindings(ReflectionClass $reflection, string $fileName): array
    {
        $bindings = [];

        foreach ($this->traitUseDocBlocks($fileName) as $docBlock) {
            foreach ($this->getDocBlockParser()->parseUsesTags($docBlock) as $useType) {
                if (! $useType instanceof ClassType || count($useType->genericTypes()) === 0) {
                    continue;
                }

                $bindings[$useType->value] = $useType->genericTypes();
            }
        }

        return $bindings;
    }

    /**
     * The `@use` doc blocks on a file's trait use statements.
     *
     * Parsing the file to find them is the slowest part of resolving a generic
     * method call, and a file's doc blocks cannot change during a run, so they
     * are cached. Resolving the tags is not cached, because that depends on the
     * scope in use at the time.
     *
     * @return list<string>
     */
    protected function traitUseDocBlocks(string $fileName): array
    {
        if (isset($this->cachedTraitUseDocBlocks[$fileName])) {
            return $this->cachedTraitUseDocBlocks[$fileName];
        }

        return $this->cachedTraitUseDocBlocks[$fileName] = $this->findTraitUseDocBlocks($fileName);
    }

    /**
     * @return list<string>
     */
    protected function findTraitUseDocBlocks(string $fileName): array
    {
        try {
            $nodes = $this->getParser()->parseFile($fileName);
        } catch (Throwable $e) {
            return [];
        }

        $docBlocks = [];

        /** @var TraitUse[] $traitUseNodes */
        $traitUseNodes = $this->getParser()->nodeFinder()->findInstanceOf($nodes, TraitUse::class);

        foreach ($traitUseNodes as $traitUseNode) {
            $docComment = $traitUseNode->getDocComment();

            if (! $docComment) {
                continue;
            }

            $text = $docComment->getText();

            if (str_contains($text, '@use')) {
                $docBlocks[] = $text;
            }
        }

        return $docBlocks;
    }

    protected function resolveMacro(ReflectionClass $reflection, string $macroName): array
    {
        $analyzed = $this->getAnalyzer()->analyze($reflection->getFileName());

        $reflectionProperty = $reflection->getProperty('macros');
        $macros = $reflectionProperty->getValue($reflection);

        $funcReflection = new ReflectionFunction($macros[$macroName]);
        $analyzed = $this->getAnalyzer()->analyze($funcReflection->getFilename());

        if ($macroResolution = $analyzed->analyzed()->macro($reflection->getName(), $macroName)) {
            return [$macroResolution];
        }

        return [Type::mixed()];
    }

    public function returnType(ReflectionNamedType|ReflectionUnionType|ReflectionIntersectionType $returnType): ?TypeContract
    {
        if ($returnType instanceof ReflectionNamedType) {
            if (in_array($returnType->getName(), ['static', 'self'])) {
                return Type::from($this->scope->entityName());
            }

            return Type::from($returnType->getName())->nullable($returnType->allowsNull());
        }

        if ($returnType instanceof ReflectionUnionType) {
            return Type::union(
                ...array_map(
                    fn ($t) => $this->returnType($t),
                    $returnType->getTypes(),
                ),
            );
        }

        if ($returnType instanceof ReflectionIntersectionType) {
            return Type::intersection(
                ...array_map(
                    fn ($t) => $this->returnType($t)?->nullable($t->allowsNull()),
                    $returnType->getTypes(),
                ),
            );
        }

        return null;
    }

    public function paramType(Node\Param $node, string $className, string $methodName): ?TypeContract
    {
        try {
            $methodReflection = $this->reflectClass($className)->getMethod($methodName);
        } catch (Throwable $e) {
            Debug::error($e, 'Reflecting a parameter');

            return null;
        }

        if ($docBlock = $methodReflection->getDocComment()) {
            $result = $this->getDocBlockParser()->parseParam($docBlock, $node->var->name);

            if ($result) {
                return $result;
            }
        }

        return null;
    }

    public function documentedReturnType(ReflectionMethod $method): ?TypeContract
    {
        $types = $this->parseMethodDocBlock($method, $method->getDeclaringClass());

        return $types === [] ? null : Type::union(...$types);
    }

    /**
     * A method a class gets from a trait reports the trait's file, and the names in
     * its docblock refer to that file's imports, not the class's.
     *
     * @return list<TypeContract>
     */
    protected function parseMethodDocBlock(ReflectionMethod $method, ReflectionClass $class, ?Node $node = null): array
    {
        $docBlock = $method->getDocComment() ?: '';
        $file = $method->getFileName();

        if ($docBlock === '' || $file === false || $file === $class->getFileName()) {
            return $this->parseDocBlock($docBlock, $node);
        }

        // Analyzing another file can move the reflector onto that file's scope.
        $previous = $this->scope;
        $declaring = $this->getAnalyzer()->outline($file);
        $this->setScope($previous);

        if ($declaring === null) {
            return $this->parseDocBlock($docBlock, $node);
        }

        $this->setScope($previous->withImportsFrom($declaring));

        try {
            return $this->parseDocBlock($docBlock, $node);
        } finally {
            $this->setScope($previous);
        }
    }

    protected function parseDocBlock(string $docBlock, ?Node $node = null): array
    {
        if (! $docBlock) {
            return [];
        }

        return $this->getDocBlockParser()->parseReturn($docBlock, $node, $this->argumentType(...));
    }

    /**
     * A facade answers a static call itself when it has the method, and only
     * hands the call to the object behind it when it does not. Looking the
     * class up swaps a facade for that object, so a method the facade has of
     * its own has to be found before the swap. A method the caller can't reach
     * (protected or private) still goes to the object behind it.
     */
    protected function facadeAnswering(string $className, string $method): ?ReflectionClass
    {
        $className = Util::resolveValidClass($className, $this->scope);

        if (! is_subclass_of($className, Facade::class)) {
            return null;
        }

        $reflection = new ReflectionClass($className);
        $candidate = $reflection->hasMethod($method) ? $reflection->getMethod($method) : null;

        return $candidate?->isStatic() && $candidate->isPublic() ? $reflection : null;
    }

    public function reflectClass(ClassType|string $class): ReflectionClass
    {
        $className = $class instanceof ClassType ? $class->value : $class;

        return $this->cachedClasses[$className] ??= $this->resolveReflectedClass($className);
    }

    protected function resolveReflectedClass(string $className): ReflectionClass
    {
        $className = Util::resolveValidClass($className, $this->scope);
        $className = Util::resolveClass($className);

        if (! Util::isClassOrInterface($className)) {
            throw new Exception('Class does not exist: '.$className);
        }

        return new ReflectionClass($className);
    }

    protected function hasMacro(string $className, string $macroName): bool
    {
        try {
            return method_exists($className, 'hasMacro') && $className::hasMacro($macroName);
        } catch (Throwable $e) {
            return false;
        }
    }

    protected function macroName(Node $node): ?string
    {
        $name = match (true) {
            $node instanceof Expr\MethodCall,
            $node instanceof Expr\NullsafeMethodCall,
            $node instanceof Expr\StaticCall => $node->name,
            default => null,
        };

        return $name instanceof Node\Identifier ? $name->name : null;
    }
}
