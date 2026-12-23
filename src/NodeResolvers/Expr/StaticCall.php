<?php

namespace Laravel\Surveyor\NodeResolvers\Expr;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Response as ResponseFacade;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule as ValidationRule;
use Illuminate\Validation\Rules\Enum as EnumRule;
use Illuminate\Validation\Rules\In as InRule;
use Laravel\Surveyor\Analysis\Condition;
use Laravel\Surveyor\Analyzed\MethodResult;
use Laravel\Surveyor\Analyzer\ModelAnalyzer;
use Laravel\Surveyor\Analyzer\ResourceAnalyzer;
use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\NodeResolvers\Shared\AddsValidationRules;
use Laravel\Surveyor\NodeResolvers\Shared\ResolvesArraySubsets;
use Laravel\Surveyor\NodeResolvers\Shared\ResolvesCollectionCalls;
use Laravel\Surveyor\NodeResolvers\Shared\ResolvesEloquentAttributes;
use Laravel\Surveyor\NodeResolvers\Shared\ResolvesJsonResponses;
use Laravel\Surveyor\NodeResolvers\Shared\ResolvesWrappedResources;
use Laravel\Surveyor\Support\Util;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\CallableType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\MultiType;
use Laravel\Surveyor\Types\Entities\InertiaProp;
use Laravel\Surveyor\Types\Entities\InertiaRender;
use Laravel\Surveyor\Types\Entities\JsonApiResourceResponse;
use Laravel\Surveyor\Types\Entities\ResourceResponse;
use Laravel\Surveyor\Types\Entities\View;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use PhpParser\Node;
use ReflectionMethod;
use Throwable;

class StaticCall extends AbstractResolver
{
    use AddsValidationRules, ResolvesArraySubsets, ResolvesCollectionCalls, ResolvesEloquentAttributes, ResolvesJsonResponses, ResolvesWrappedResources;

    public function resolve(Node\Expr\StaticCall $node)
    {
        $class = $this->from($node->class);
        $method = $node->name instanceof Node\Identifier ? $node->name->name : $this->from($node->name);

        if ($method === 'macro') {
            if (Type::is($class, ClassType::class)) {
                $this->handleMacro($class, $node);
            }
        }

        if ($class instanceof ClassType && $class->value === Validator::class && $method === 'make') {
            $this->addValidationRules($node->args[1]->value);
        }

        // Rule::enum() and Rule::in() only mean something with their arguments.
        if ($class instanceof ClassType && $class->value === ValidationRule::class && in_array($method, ['enum', 'in'], true)) {
            return (new ClassType($method === 'enum' ? EnumRule::class : InRule::class))
                ->setConstructorArguments(array_map(fn ($arg) => $this->from($arg->value), $node->getArgs()));
        }

        if ($class instanceof UnionType) {
            $class = $this->resolveUnion($class);
        }

        if ($class instanceof StringType) {
            return ($class->value === null) ? null : Type::mixed();
        }

        if ($method instanceof MultiType) {
            $returnTypes = [];

            foreach ($method->getTypes() as $type) {
                $methodName = Type::stringValue($type);

                if ($methodName === null) {
                    continue;
                }

                $returnTypes = array_merge(
                    $returnTypes,
                    $this->readingArguments($node, fn () => $this->reflector->methodReturnType($class, $methodName, $node)),
                );
            }

            return Type::union(...$returnTypes);
        }

        if ($class instanceof Condition) {
            $class = $class->type;
        }

        $method = $method instanceof StringType ? $method->value : $method;

        if (! $class instanceof ClassType || ! is_string($method)) {
            return Type::mixed();
        }

        if (is_string($method) && $this->isAttributeFactory($class, $method)) {
            return $this->attributeTypeFrom($node->args);
        }

        if ($class instanceof ClassType && $method === 'only' && $class->resolved() === Arr::class && count($node->getArgs()) === 2) {
            $array = $this->from($node->getArgs()[0]->value);
            $keys = $this->requestedKeys([$node->getArgs()[1]]);

            if ($array instanceof ArrayType && $array->value !== [] && $keys !== null) {
                return $this->subsetOf($array, $keys);
            }
        }

        if ($method === 'json' && $class instanceof ClassType && $class->value === ResponseFacade::class && ! $node->isFirstClassCallable()) {
            return $this->jsonResponseFrom($node->getArgs());
        }

        if ($method === 'toArray' && $shape = $this->wrappedModelArray($node)) {
            return $shape;
        }

        if ($plucked = $this->resolveQueryCall($class, $method, $node)) {
            return $plucked;
        }

        $entityReturnTypes = $this->handleEntities($class, $method, $node);

        if ($class instanceof ClassType && $this->entitiesFullyDescribeReturnType($class, $method, $entityReturnTypes)) {
            $described = Type::union(...$entityReturnTypes);

            return ($described instanceof ResourceResponse || $described instanceof JsonApiResourceResponse) && isset($node->getArgs()[0])
                ? $this->carryAbsence($described, $this->from($node->getArgs()[0]->value))
                : $described;
        }

        $returnTypes = array_merge(
            $entityReturnTypes,
            $this->readingArguments($node, fn () => $this->reflector->methodReturnType($class, $method, $node)),
        );

        return Type::union(...$returnTypes);
    }

    /**
     * parent::toArray() in a resource is the array of the model it wraps.
     */
    protected function wrappedModelArray(Node\Expr\StaticCall $node): ?ArrayType
    {
        $resource = $this->scope->entityName();

        if (! $node->class instanceof Node\Name || $node->class->toString() !== 'parent' || ! is_subclass_of($resource ?? '', JsonResource::class)) {
            return null;
        }

        $declaring = (new ReflectionMethod(get_parent_class($resource), 'toArray'))->getDeclaringClass()->getName();
        $wrapped = $declaring === JsonResource::class ? app(ResourceAnalyzer::class)->wrappedClass($resource) : null;

        return $wrapped !== null && is_subclass_of($wrapped, Model::class)
            ? app(ModelAnalyzer::class)->serializedShape($wrapped)
            : null;
    }

    protected function handleMacro(ClassType $class, Node\Expr\StaticCall $node): void
    {
        $macroName = $this->from($node->args[0]->value);
        $macroResolution = $this->from($node->args[1]->value);

        if (Type::is($macroName, StringType::class) && $macroName->value !== null) {
            $this->scope->addMacro($class->value, $macroName->value, $macroResolution instanceof CallableType ? $macroResolution->returnType : $macroResolution);
        }
    }

    protected function handleEntities(ClassType $class, string $method, Node\Expr\StaticCall $node): array
    {
        return match ($class->value) {
            'Inertia\Inertia' => $this->handleInertiaEntity($method, $node),
            'Illuminate\Support\Facades\View' => $this->handleViewEntity($method, $node),
            default => $this->handleEntitiesFallback($class, $method, $node),
        };
    }

    protected function handleEntitiesFallback(ClassType $class, string $method, Node\Expr\StaticCall $node): array
    {
        if (in_array($method, ['collection', 'make'])) {
            return $this->handlePossibleResourceStaticCall($class, isCollection: $method === 'collection');
        }

        return [];
    }

    protected function entitiesFullyDescribeReturnType(ClassType $class, string $method, array $entityReturnTypes): bool
    {
        if (count($entityReturnTypes) === 0) {
            return false;
        }

        if (
            $class->value === 'Inertia\Inertia'
            && in_array($method, ['defer', 'optional', 'lazy', 'always', 'merge', 'deepMerge', 'once', 'scroll'], true)
        ) {
            return true;
        }

        // Resource ::collection() / ::make() entity types fully describe the return shape;
        // unioning the documented AnonymousResourceCollection only adds noise.
        if (! in_array($method, ['collection', 'make'], true)) {
            return false;
        }

        $resolved = $class->resolved();

        return class_exists($resolved) && is_subclass_of($resolved, JsonResource::class);
    }

    protected function handlePossibleResourceStaticCall(ClassType $class, bool $isCollection): array
    {
        $resolved = $class->resolved();

        if (! class_exists($resolved) || ! is_subclass_of($resolved, JsonResource::class)) {
            return [];
        }

        try {
            $resourceResponse = app(ResourceAnalyzer::class)->buildResourceResponse($resolved, isCollection: $isCollection);

            if ($resourceResponse) {
                return [$resourceResponse];
            }
        } catch (Throwable $e) {
            // Unable to resolve resource
        }

        return [];
    }

    protected function handleInertiaEntity(string $method, Node\Expr\StaticCall $node): array
    {
        if ($method === 'render') {
            $args = array_map(fn ($arg) => $this->from($arg->value), $node->getArgs());

            // A page type is only useful when the component name is known exactly.
            if (! (($args[0] ?? null) instanceof StringType) || $args[0]->value === null) {
                return [];
            }

            return [
                new InertiaRender(
                    $args[0]->value,
                    $args[1] ?? Type::arrayShape(Type::string(), Type::mixed()),
                ),
            ];
        }

        if (in_array($method, ['share', 'shareOnce'], true)) {
            $this->rememberSharedProps($method, $node);

            return [];
        }

        $propClass = match ($method) {
            'defer' => 'Inertia\\DeferProp',
            'optional' => 'Inertia\\OptionalProp',
            'lazy' => 'Inertia\\LazyProp',
            'always' => 'Inertia\\AlwaysProp',
            'merge', 'deepMerge' => 'Inertia\\MergeProp',
            'once' => 'Inertia\\OnceProp',
            'scroll' => 'Inertia\\ScrollProp',
            default => null,
        };

        if ($propClass !== null) {
            $args = $node->getArgs();

            // Every helper takes its value first, either directly or as a callback.
            $value = empty($args)
                ? Type::mixed()
                : ($this->resolveClosureReturnType($args[0]->value) ?? $this->from($args[0]->value) ?? Type::mixed());

            $prop = new InertiaProp($propClass, $value);

            // These are left out of the first page load until asked for.
            return [in_array($method, ['defer', 'optional', 'lazy'], true) ? $prop->optional() : $prop];
        }

        return [];
    }

    protected function rememberSharedProps(string $method, Node\Expr\StaticCall $node): void
    {
        for ($scope = $this->scope; $scope !== null; $scope = $scope->parent()) {
            if ($scope->result() instanceof MethodResult) {
                break;
            }
        }

        if ($scope === null || $node->getArgs() === []) {
            return;
        }

        [$first, $second] = [...$node->getArgs(), null];
        $props = $this->from($first->value);

        if ($props instanceof StringType && $props->value !== null) {
            $value = $second === null ? Type::null() : $this->from($second->value);

            if ($method === 'shareOnce') {
                $value = new InertiaProp('Inertia\\OnceProp', $this->resolveClosureReturnType($second->value) ?? Type::mixed());
            }

            // Inertia reads a dotted name as a path.
            foreach (array_reverse(explode('.', $props->value)) as $key) {
                $value = new ArrayType([$key => $value]);
            }

            $props = $value;
        }

        $scope->result()->addSharedProps($props instanceof ArrayType ? $props : (new ArrayType([]))->withUnknownKeys());
    }

    protected function handleViewEntity(string $method, Node\Expr\StaticCall $node): array
    {
        if ($method !== 'render') {
            return [];
        }

        $args = array_map(fn ($arg) => $this->from($arg->value), $node->getArgs());

        return [
            new View(
                $args[0]->value,
                $args[1] ?? Type::arrayShape(Type::string(), Type::mixed()),
            ),
        ];
    }

    public function resolveForCondition(Node\Expr\StaticCall $node)
    {
        return $this->resolve($node);
    }

    protected function resolveUnion(UnionType $union)
    {
        foreach ($union->types as $type) {
            if ($type instanceof ClassType) {
                return $type;
            }

            if ($type instanceof StringType) {
                if ($type->value === null) {
                    continue;
                }

                if (Util::isClassOrInterface($type->value)) {
                    return new ClassType($type->value);
                }

                $templateTag = $this->scope->getTemplateTag($type->value);

                if ($templateTag) {
                    return $templateTag->bound;
                }
            }
        }

        return null;
    }
}
