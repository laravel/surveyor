<?php

namespace Laravel\Surveyor\NodeResolvers\Expr;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Laravel\Surveyor\Analysis\Condition;
use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\NodeResolvers\Shared\ResolvesArrayFunctions;
use Laravel\Surveyor\NodeResolvers\Shared\ResolvesJsonResponses;
use Laravel\Surveyor\Support\Iterables;
use Laravel\Surveyor\Types;
use Laravel\Surveyor\Types\Entities\InertiaRender;
use Laravel\Surveyor\Types\Entities\JsonResponse;
use Laravel\Surveyor\Types\Entities\View;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

class FuncCall extends AbstractResolver
{
    use ResolvesArrayFunctions, ResolvesJsonResponses;

    public function resolve(Node\Expr\FuncCall $node)
    {
        $returnTypes = [];

        if ($this->scope->state()->canHandle($node->name)) {
            $type = $this->scope->state()->getAtLine($node->name)?->type();

            return $type instanceof Types\CallableType ? $type->returnType : $this->invoke($type, $node);
        }

        if ($node->name instanceof Node\Expr\ArrayDimFetch) {
            return $this->from($node->name);
        }

        if (! $node->name instanceof Node\Name) {
            return $this->invoke($this->from($node->name), $node);
        }

        $name = $node->name->toString();

        if (in_array($name, ['collect', 'response'], true) && $collected = $this->handleEntities($name, $node)) {
            return $collected[0];
        }

        if ($known = $this->resolveArrayFunction($name, $node)) {
            return $known;
        }

        $returnTypes = array_merge(
            $this->readingArguments($node, fn () => $this->reflector->functionReturnType($name, $node)),
            $this->handleEntities($name, $node),
        );

        return Type::union(...$returnTypes);
    }

    protected function invoke(mixed $target, Node\Expr\FuncCall $node): Types\Contracts\Type
    {
        if (! $target instanceof Types\ClassType || $target->isClassString() || $node->isFirstClassCallable() || ! method_exists($target->resolved(), '__invoke')) {
            return Type::mixed();
        }

        return $this->from(new Node\Expr\MethodCall($node->name, '__invoke', $node->args, $node->getAttributes())) ?? Type::mixed();
    }

    protected function handleEntities(string $name, Node\Expr\FuncCall $node): array
    {
        return match ($name) {
            'view' => $this->handleViewEntity($node),
            'inertia' => $this->handleInertiaEntity($node),
            'collect' => $this->handleCollect($node),
            'response' => $this->handleResponse($node),
            default => [],
        };
    }

    protected function handleCollect(Node\Expr\FuncCall $node): array
    {
        if ($node->isFirstClassCallable() || $node->getArgs() === []) {
            return [];
        }

        $items = $this->from($node->getArgs()[0]->value);
        $parts = Iterables::parts($items);

        if ($parts === null) {
            return [];
        }

        $collection = (new Types\ClassType(Collection::class))->setGenericTypes($parts);

        return [$items instanceof Types\ArrayType && ! $items->isList() ? $collection->holding($items) : $collection];
    }

    /**
     * response() sends an array, or anything that turns into one, as JSON.
     */
    protected function handleResponse(Node\Expr\FuncCall $node): array
    {
        if ($node->isFirstClassCallable()) {
            return [];
        }

        if ($node->getArgs() === []) {
            return [new Types\ClassType(ResponseFactory::class)];
        }

        $content = $this->namedArgument($node->getArgs(), 'content', 0);
        $type = $content === null ? null : $this->from($content);

        $isJson = $type instanceof Types\ArrayType
            || $type instanceof Types\ArrayShapeType
            || ($type instanceof Types\ClassType && ! $type->isClassString() && is_a($type->resolved(), Arrayable::class, true));

        return $isJson
            ? [new JsonResponse($type, $this->statusFrom($this->namedArgument($node->getArgs(), 'status', 1)), class: Response::class)]
            : [new Types\ClassType(Response::class)];
    }

    protected function handleViewEntity(Node\Expr\FuncCall $node): array
    {
        $args = array_map(fn ($arg) => $this->from($arg->value), $node->getArgs());

        // Only a view with a name can be told from any other.
        if (! ($args[0] ?? null) instanceof Types\StringType || $args[0]->value === null) {
            return [];
        }

        return [
            new View(
                $args[0]->value,
                $args[1] ?? Type::arrayShape(Type::string(), Type::mixed()),
            ),
        ];
    }

    protected function handleInertiaEntity(Node\Expr\FuncCall $node): array
    {
        $args = array_map(fn ($arg) => $this->from($arg->value), $node->getArgs());

        if (count($args) === 0) {
            return [new Types\ClassType('Inertia\\ResponseFactory')];
        }

        // A page type is only useful when the component name is known exactly.
        if (! (($args[0] ?? null) instanceof Types\StringType) || $args[0]->value === null) {
            return [];
        }

        return [
            new InertiaRender(
                $args[0]->value,
                $args[1] ?? Type::arrayShape(Type::string(), Type::mixed()),
            ),
        ];
    }

    public function resolveForCondition(Node\Expr\FuncCall $node)
    {
        if (! $node->name instanceof Node\Name) {
            return Type::mixed();
        }

        $type = match ($node->name->toString()) {
            'is_array' => new Types\ArrayType([]),
            'is_bool' => new Types\BoolType,
            'is_int' => new Types\IntType,
            'is_integer' => new Types\IntType,
            'is_null' => new Types\NullType,
            'is_numeric' => new Types\NumberType,
            'is_string' => new Types\StringType,
            'is_callable' => new Types\CallableType([]),
            // 'is_double' => Types\DoubleType::class,
            // 'is_float' => Types\FloatType::class,
            // 'is_long' => Types\LongType::class,
            // 'is_object' => Types\ObjectType::class,
            // 'is_resource' => Types\ResourceType::class,
            default => null,
        };

        if ($type === null) {
            return;
        }

        $arg = $node->args[0]->value;

        if ($this->scope->state()->canHandle($arg)) {
            return Condition::from(
                $arg,
                $this->scope->state()->getAtLine($arg)?->type() ?? Type::mixed(),
            )
                ->whenTrue(fn (Condition $c) => $c->setType($type))
                ->whenFalse(fn (Condition $c) => $c->removeType($type))
                ->makeTrue();
        }

        if ($arg instanceof Node\Expr\Assign) {
            return $this->from($arg);
        }

        return null;
    }
}
