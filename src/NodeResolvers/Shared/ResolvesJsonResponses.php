<?php

namespace Laravel\Surveyor\NodeResolvers\Shared;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse as HttpJsonResponse;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\Entities\JsonApiResourceResponse;
use Laravel\Surveyor\Types\Entities\JsonResponse;
use Laravel\Surveyor\Types\Entities\ResourceResponse;
use Laravel\Surveyor\Types\IntType;
use Laravel\Surveyor\Types\NullType;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

trait ResolvesJsonResponses
{
    /**
     * @param  array<Node\Arg>  $args
     */
    protected function jsonResponseFrom(array $args, string $class = HttpJsonResponse::class, ?TypeContract $default = null): JsonResponse
    {
        $data = $this->namedArgument($args, 'data', 0);

        $type = $data === null ? ($default ?? Type::null()) : ($this->from($data) ?? Type::mixed());

        return new JsonResponse(
            // Symfony sends null as an empty object.
            $type instanceof NullType ? Type::object() : $type,
            $this->statusFrom($this->namedArgument($args, 'status', 1)),
            class: $class,
        );
    }

    /**
     * Calls on a response or on what makes one, or null for any other call.
     */
    protected function resolveJsonResponseCall(ClassType $var, string $method, Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node): ?TypeContract
    {
        if ($node->isFirstClassCallable()) {
            return null;
        }

        if ($var instanceof ResourceResponse || $var instanceof JsonApiResourceResponse) {
            if ($method === 'response' || $method === 'toResponse') {
                return new JsonResponse($var, sentByResource: true);
            }

            $added = $method === 'additional' ? $this->from($node->getArgs()[0]->value) : null;

            return $added instanceof ArrayType ? $var->withAdditional($added) : null;
        }

        if ($var instanceof JsonResponse) {
            return match ($method) {
                'setStatusCode' => $var->withStatus($this->statusFrom($node->getArgs()[0]->value ?? null)),
                'header', 'withHeaders', 'cookie', 'withCookie', 'withoutCookie', 'withException',
                'setEncodingOptions', 'setCallback', 'withCallback', 'setCache', 'setPrivate', 'setPublic',
                'setEtag', 'setLastModified', 'setMaxAge', 'setSharedMaxAge', 'setExpires', 'setVary' => $var,
                'setData' => $this->jsonResponseFrom($node->getArgs(), $var->value)->withStatus($var->status),
                default => null,
            };
        }

        return $method === 'json' && is_a($var->resolved(), ResponseFactory::class, true)
            ? $this->jsonResponseFrom($node->getArgs(), default: Type::array([]))
            : null;
    }

    protected function statusFrom(?Node\Expr $expr): ?int
    {
        $type = $expr === null ? null : $this->from($expr);

        return $type instanceof IntType ? $type->value : null;
    }

    /**
     * @param  array<Node\Arg>  $args
     */
    protected function namedArgument(array $args, string $name, int $position): ?Node\Expr
    {
        foreach ($args as $index => $arg) {
            if ($arg->unpack) {
                return null;
            }

            if ($arg->name?->name === $name || ($arg->name === null && $index === $position)) {
                return $arg->value;
            }
        }

        return null;
    }
}
