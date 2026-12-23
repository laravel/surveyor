<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Request as RequestFacade;
use Laravel\Surveyor\Analysis\Condition;
use Laravel\Surveyor\Analyzer\ModelAnalyzer;
use Laravel\Surveyor\Concerns\LazilyLoadsDependencies;
use Laravel\Surveyor\Support\Paginators;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\Entities\InertiaProp;
use Laravel\Surveyor\Types\Entities\InertiaRender;
use Laravel\Surveyor\Types\Entities\ResourceResponse;
use Laravel\Surveyor\Types\IntersectionType;
use Laravel\Surveyor\Types\NullType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use PhpParser\Node;

trait ResolvesMethodCalls
{
    use AddsValidationRules, LazilyLoadsDependencies, ResolvesArraySubsets, ResolvesCollectionCalls, ResolvesHigherOrderCalls, ResolvesInertiaProps, ResolvesJsonResponses, ResolvesResourceConditionals;

    protected function resolveMethodCall(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node)
    {
        $var = $this->from($node->var);
        $var = $var instanceof Condition ? $var->type : $var;

        // ->fresh(), ->deepMerge(), ->until() and the rest configure the prop and return it.
        if ($var instanceof InertiaProp) {
            return $var;
        }

        if ($var instanceof UnionType && $prop = collect($var->types)->first(fn ($type) => $type instanceof InertiaProp)) {
            return $prop;
        }

        if ($var instanceof UnionType) {
            // Calling a method on null fails, so only the other members say what comes back.
            $members = array_filter($var->types, fn ($member) => ! $member instanceof NullType);

            return Type::either(...array_map(fn ($member) => $this->resolveMethodCallOn($member, $node), $members));
        }

        return $this->resolveMethodCallOn($var, $node);
    }

    protected function resolveMethodCallOn(?TypeContract $var, Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node): TypeContract
    {
        if ($var instanceof IntersectionType) {
            return $this->fromAnyMember($var, fn (TypeContract $member) => $this->resolveMethodCallOn($member, $node));
        }

        if (! $var instanceof ClassType) {
            return Type::mixed();
        }

        if ($result = $this->throughHigherOrderProxy($var, fn (TypeContract $item) => $this->resolveMethodCallOn($item, $node))) {
            return $result;
        }

        $methodName = $node->name instanceof Node\Identifier
            ? new StringType($node->name->name)
            : $this->from($node->name);
        $methodName = $methodName instanceof Condition ? $methodName->type : $methodName;

        if (! Type::is($methodName, StringType::class) || $methodName->value === null) {
            // Method names that happen to match PHP function names resolve as ClassType
            // due to Util::isClassOrInterface(). Handle resource conditionals here before
            // returning mixed, since methods like when() collide with Laravel's when() helper.
            if (
                $methodName instanceof ClassType
                && $methodName->value !== null
                && in_array($methodName->value, static::$conditionalMethods)
                && $this->isJsonResource($var)
            ) {
                return $this->resolveResourceConditional($var, $methodName->value, $node);
            }

            return Type::mixed();
        }

        switch ($var->value) {
            case Request::class:
            case RequestFacade::class:
                if ($methodName->value === 'validate') {
                    $this->addValidationRules($node->args[0]->value);
                }

                if ($methodName->value === 'user' && $requestUserType = $this->getResolver()->requestUserType()) {
                    return $requestUserType;
                }
                break;
        }

        if (in_array($methodName->value, static::$conditionalMethods) && $this->isJsonResource($var)) {
            return $this->resolveResourceConditional($var, $methodName->value, $node);
        }

        if (is_a($var->resolved(), 'Inertia\\ResponseFactory', true) && $prop = $this->inertiaPropFrom($methodName->value, $node)) {
            return $prop;
        }

        if ($response = $this->resolveJsonResponseCall($var, $methodName->value, $node)) {
            return $response;
        }

        if ($var instanceof InertiaRender && $methodName->value === 'toResponse') {
            return $var->sent();
        }

        if ($var instanceof ResourceResponse && $methodName->value === 'resolve') {
            return $var->payload();
        }

        if ($methodName->value === 'only' && is_subclass_of($var->resolved(), Model::class) && $keys = $this->requestedKeys($node->getArgs())) {
            // Unlike an array, a model answers for its relations and accessors too.
            return Type::array(array_combine($keys, array_map(
                fn ($key) => $this->reflector->propertyType($key, $var, $node) ?? Type::mixed(),
                $keys,
            )));
        }

        if (in_array($methodName->value, ['toArray', 'attributesToArray'], true) && is_subclass_of($var->resolved(), Model::class)
            && $shape = app(ModelAnalyzer::class)->serializedShape($var->resolved(), withRelations: $methodName->value === 'toArray')) {
            ['missing' => $missing, 'extra' => $extra] = app(ModelAnalyzer::class)->differences(
                $methodName->value === 'toArray' ? $var : $var->withoutRelations(),
            );

            return (new ArrayType([...array_diff_key($shape->value, array_flip($missing)), ...$extra]))->withUnknownKeys($shape->hasUnknownKeys());
        }

        // The contract only says mixed, but holding the lock hands back what the callback returns.
        if (in_array($methodName->value, ['block', 'get'], true) && is_a($var->resolved(), Lock::class, true) && ! $node->isFirstClassCallable()
            && $callback = $this->namedArgument($node->getArgs(), 'callback', $methodName->value === 'block' ? 1 : 0)) {
            return $this->resolveClosureReturnType($callback) ?? Type::mixed();
        }

        if (Paginators::isPaginator($var) && $result = $this->resolvePaginatorCall($var, $methodName->value, $node)) {
            $this->rememberInPlaceChange($var, $methodName->value, $result, $node);

            return $result;
        }

        if ($result = $this->resolveCollectionCall($var, $methodName->value, $node) ?? $this->resolveQueryCall($var, $methodName->value, $node)) {
            $this->rememberInPlaceChange($var, $methodName->value, $result, $node);

            return $result;
        }

        $returned = Type::union(
            ...$this->readingArguments($node, fn () => $this->reflector->methodReturnType($var, Paginators::methodBehind($methodName->value), $node)),
        );

        return $this->withLoadedRelations(
            $var,
            $methodName->value,
            $node,
            $this->withSelectedColumns($var, $methodName->value, $node, $this->keepReceiver($var, $returned)),
        );
    }

    /**
     * A fluent method hands back the object it was called on. Reflection only
     * reports which class that is, so a receiver carrying more than a class
     * name, such as a resource response and the shape it produces, would come
     * back as a bare class and lose the shape.
     */
    protected function keepReceiver(ClassType $var, TypeContract $returned): TypeContract
    {
        if ($var::class === ClassType::class || $returned::class !== ClassType::class) {
            return $returned;
        }

        if ($returned->resolved() !== $var->resolved()) {
            return $returned;
        }

        return $returned->isNullable() && ! $var->isNullable()
            ? (clone $var)->nullable()
            : $var;
    }
}
