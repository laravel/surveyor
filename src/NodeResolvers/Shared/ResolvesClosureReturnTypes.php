<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Surveyor\Support\Iterables;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\CallableType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use Laravel\Surveyor\Visitors\TypeResolver;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use Throwable;

trait ResolvesClosureReturnTypes
{
    /**
     * What a callback returns when called with the given arguments, or null
     * when the expression isn't a callback that can be read.
     *
     * @param  list<TypeContract>  $arguments
     */
    protected function resolveClosureReturnType(Node\Expr $expr, array $arguments = []): ?TypeContract
    {
        if ($expr instanceof Node\Expr\CallLike && $expr->isFirstClassCallable()) {
            return $this->resolveNamedCallable($expr);
        }

        if ($expr instanceof Node\Expr\Variable) {
            $callback = $this->from($expr);

            return $callback instanceof CallableType ? $callback->returnType : null;
        }

        if (! $expr instanceof Node\Expr\ArrowFunction && ! $expr instanceof Node\Expr\Closure) {
            return null;
        }

        $declared = $expr->returnType ? $this->from($expr->returnType) : null;

        if ($declared !== null && ! $this->leavesContentsOut($declared)) {
            return $declared;
        }

        $scope = $this->scope->newChildScope();

        foreach ($expr->params as $index => $param) {
            $hint = $param->type ? $this->from($param->type) : Type::mixed();
            $given = $param->variadic ? Type::mixed() : $arguments[$index] ?? Type::mixed();

            // A declaration can't name generics, so the argument may know more about the same class.
            $scope->state()->add($param, $hint instanceof MixedType || $this->fitsWithin($given, $hint) ? $given : $hint);
        }

        try {
            if ($expr instanceof Node\Expr\ArrowFunction) {
                $returnTypes = [['type' => $this->resolver->from($expr->expr, $scope) ?? Type::mixed()]];
            } else {
                $visitor = new TypeResolver($this->resolver);
                $visitor->setScope($scope);
                (new NodeTraverser($visitor))->traverse($expr->stmts);
                $returnTypes = $scope->returnTypes() ?: [['type' => $this->alwaysThrows($expr->stmts) ? Type::never() : Type::null()]];
            }
        } finally {
            // Resolving in the child scope leaves the shared reflector pointed at it.
            $this->setScope($this->scope);
        }

        if ($declared !== null) {
            $returnTypes[] = ['type' => $declared, 'declared' => true];
        }

        return Type::collapse(Type::returned($returnTypes));
    }

    /**
     * Whether everything an argument may be says more than the type its parameter declares.
     */
    protected function fitsWithin(TypeContract $given, TypeContract $hint): bool
    {
        return $given instanceof UnionType
            ? collect($given->types)->every(fn ($member) => $this->fitsWithin($member, $hint))
            : $given->isMoreSpecificThan($hint) || ($given instanceof ClassType && $hint instanceof ClassType
                && $given->resolved() === $hint->resolved() && ($given->columns() !== null || $given->assigned() !== []));
    }

    /**
     * @param  callable(): mixed  $lookup
     */
    protected function readingArguments(Node $call, callable $lookup): mixed
    {
        return $this->reflector->readingArguments(
            $call,
            fn (Node\Expr $argument, ?array $calledWith) => $calledWith === null
                ? $this->from($argument)
                : $this->resolveClosureReturnType($argument, $calledWith),
            $lookup(...),
        );
    }

    /**
     * Whether a body can only end by throwing.
     *
     * @param  array<Node\Stmt>  $statements
     */
    protected function alwaysThrows(array $statements): bool
    {
        $last = end($statements);

        if (! $last instanceof Node\Stmt\Expression) {
            return false;
        }

        return $last->expr instanceof Node\Expr\Throw_
            || ($last->expr instanceof Node\Expr\FuncCall && $last->expr->name instanceof Node\Name && $last->expr->name->toString() === 'abort');
    }

    protected function leavesContentsOut(TypeContract $declared): bool
    {
        return $declared instanceof MixedType
            || $declared instanceof ArrayType
            || $declared instanceof ArrayShapeType
            || $declared instanceof UnionType
            || Iterables::isCollection($declared)
            || ($declared instanceof ClassType && (is_a($declared->resolved(), JsonResource::class, true) || $declared->resolved() === JsonResponse::class));
    }

    /**
     * Foo::bar(...) and $foo->bar(...).
     */
    protected function resolveNamedCallable(Node\Expr\CallLike $call): ?TypeContract
    {
        $class = match (true) {
            $call instanceof Node\Expr\StaticCall => $this->from($call->class),
            $call instanceof Node\Expr\MethodCall => $this->from($call->var),
            default => null,
        };

        if (! $class instanceof ClassType || ! $call->name instanceof Node\Identifier) {
            return null;
        }

        try {
            return Type::union(...$this->reflector->methodReturnType($class, $call->name->name));
        } catch (Throwable) {
            return null;
        }
    }
}
