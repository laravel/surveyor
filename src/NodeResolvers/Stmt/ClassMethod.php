<?php

namespace Laravel\Surveyor\NodeResolvers\Stmt;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationRuleParser;
use Laravel\Surveyor\Analysis\EntityType;
use Laravel\Surveyor\Analysis\Scope;
use Laravel\Surveyor\Analyzed\ClassLikeResult;
use Laravel\Surveyor\Analyzed\MethodResult;
use Laravel\Surveyor\Analyzed\PropertyResult;
use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\NodeResolvers\Shared\ResolvesIgnoreMarkers;
use Laravel\Surveyor\Support\ValidationRules;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\Entities\JsonResponse as JsonResponseType;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use PhpParser\Node;

class ClassMethod extends AbstractResolver
{
    use ResolvesIgnoreMarkers;

    public function resolve(Node\Stmt\ClassMethod $node)
    {
        $this->scope->setMethodName($node->name);
        $this->scope->setEntityType(EntityType::METHOD_TYPE);

        $result = new MethodResult(
            name: $this->scope->methodName(),
        );

        if ($marker = $this->ignoreMarker($node)) {
            $result->flagAsIgnored($marker);
        }

        $this->scope->attachResult($result);

        if ($node->returnType && $returnTypes = $this->from($node->returnType)) {
            $this->scope->addReturnType($returnTypes, $node->getStartLine(), declared: true);
        }

        if ($node->name == '__construct') {
            $owner = $this->scope->parent()->result();

            foreach ($node->params as $param) {
                // An anonymous class inside a method has no result of its own.
                if (! $owner instanceof ClassLikeResult || ! $param->isPromoted()) {
                    continue;
                }

                $owner->addProperty(
                    new PropertyResult(
                        name: $param->var->name,
                        type: $param->type === null ? null : $this->from($param->type),
                        visibility: match (true) {
                            $param->isProtected() => 'protected',
                            $param->isPrivate() => 'private',
                            default => 'public',
                        },
                        ignore: $this->ignoreMarker($param),
                    ),
                );
            }
        }

        return null;
    }

    public function scope(): Scope
    {
        return $this->scope->newChildScope();
    }

    public function exitScope(): Scope
    {
        foreach ($this->scope->parameters() as $parameter) {
            $this->scope->result()->addParameter($parameter->name, $parameter->type);
        }

        $isFormRequestRules = in_array(FormRequest::class, $this->scope->parent()->extends()) && $this->scope->methodName() === 'rules';

        foreach ($this->scope->returnTypes() as $returnType) {
            if (! $returnType['declared']) {
                $returnType['type'] = $this->orUnknownJson($returnType['type']);
            }

            $this->scope->result()->addReturnType($returnType['type'], $returnType['lineNumber'], $returnType['declared']);

            if ($isFormRequestRules && Type::is($returnType['type'], ArrayType::class)) {
                foreach ($returnType['type']->value as $key => $value) {
                    if ($value instanceof StringType) {
                        $this->scope->result()->addValidationRule(
                            $key,
                            array_map(
                                fn ($subRule) => ValidationRuleParser::parse($subRule),
                                explode('|', $value->value),
                            ),
                        );
                    } elseif ($value instanceof ArrayType) {
                        $this->scope->result()->addValidationRule(
                            $key,
                            array_values(array_filter(array_map($this->parseSubRule(...), $value->value))),
                        );
                    }
                }
            }
        }

        if (($parentResult = $this->scope->parent()?->result()) instanceof ClassLikeResult
            && ($scopeResult = $this->scope->result()) instanceof MethodResult) {
            $parentResult->addMethod($scopeResult);
        }

        return $this->scope->parent();
    }

    /**
     * A response whose data can't be read still has data. Kept as a bare class
     * it would give way to the other returns, as if they were all there is.
     */
    protected function orUnknownJson(TypeContract $type): TypeContract
    {
        if ($type instanceof UnionType) {
            return Type::either(...array_map($this->orUnknownJson(...), $type->types));
        }

        $isBare = fn (TypeContract $type) => $type::class === ClassType::class && $type->resolved() === JsonResponse::class;
        $declared = array_column(array_filter($this->scope->returnTypes(), fn ($returnType) => $returnType['declared']), 'type');

        return $isBare($type) || ($type instanceof MixedType && count($declared) === 1 && $isBare($declared[0]))
            ? new JsonResponseType(Type::mixed())
            : $type;
    }

    protected function parseSubRule(TypeContract $subRule)
    {
        return ValidationRules::parse($subRule);
    }
}
