<?php

namespace Laravel\Surveyor\DocBlockResolvers\Type;

use Illuminate\Support\Arr;
use Laravel\Surveyor\Analysis\Condition;
use Laravel\Surveyor\Concerns\LazilyLoadsDependencies;
use Laravel\Surveyor\DocBlockResolvers\AbstractResolver;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\CallableType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\NullType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use PHPStan\PhpDocParser\Ast;

class ConditionalTypeForParameterNode extends AbstractResolver
{
    use LazilyLoadsDependencies;

    public function resolve(Ast\Type\ConditionalTypeForParameterNode $node)
    {
        $arg = $this->getArgForConditional($node);

        $argType = match (true) {
            $arg !== null => $this->getNodeResolver()->from($arg->value, $this->scope),
            // Without a @param line there's no telling which argument is meant.
            $this->referenceNode !== null && ! $this->isDocumented($node->parameterName) => Type::mixed(),
            default => Type::null(),
        };

        $argType = $argType instanceof Condition ? $argType->type : $argType ?? Type::mixed();
        $targetType = $this->from($node->targetType) ?? Type::mixed();

        [$whenItFits, $otherwise] = $node->negated ? [$node->else, $node->if] : [$node->if, $node->else];

        return match ($this->fits($argType, $targetType)) {
            true => $this->from($whenItFits),
            false => $this->from($otherwise),
            // Most callers of find($id) want the one model, so an unread argument counts as the ordinary case.
            null => $this->from($whenItFits) instanceof MixedType ? Type::mixed() : $this->from($otherwise),
        };
    }

    /**
     * Whether the argument is of the type asked about, or null when it may or may not be.
     */
    protected function fits(TypeContract $argument, TypeContract $target): ?bool
    {
        if ($argument instanceof MixedType || $target instanceof MixedType) {
            return null;
        }

        if ($target instanceof UnionType) {
            $answers = array_map(fn ($member) => $this->fits($argument, $member), $target->types);

            return in_array(true, $answers, true) ? true : (in_array(null, $answers, true) ? null : false);
        }

        if ($argument instanceof UnionType) {
            $answers = array_unique(array_map(fn ($member) => $this->fits($member, $target), $argument->types), SORT_REGULAR);

            return count($answers) === 1 ? reset($answers) : null;
        }

        if ($target instanceof NullType) {
            return $argument instanceof NullType ? true : ($argument->isNullable() ? null : false);
        }

        if ($argument->isNullable()) {
            return $this->fits($argument->nullable(false), $target) === false ? false : null;
        }

        if ($argument instanceof ClassType && $target instanceof ClassType && ! $argument->isClassString() && ! $target->isClassString()) {
            return match (true) {
                is_a($argument->resolved(), $target->resolved(), true) => true,
                is_a($target->resolved(), $argument->resolved(), true) => null,
                // A subclass of one may still implement the other.
                default => interface_exists($argument->resolved()) || interface_exists($target->resolved()) ? null : false,
            };
        }

        if ($argument instanceof ClassType && $argument->isClassString() && $target instanceof StringType) {
            return $target->value === null ? true : $target->value === $argument->value;
        }

        if (($argument instanceof ArrayType || $argument instanceof ArrayShapeType) && ($target instanceof ArrayType || $target instanceof ArrayShapeType)) {
            return match (true) {
                ! $target instanceof ArrayType || ! $target->isKnownEmpty() => true,
                $argument instanceof ArrayType && $argument->isKnownEmpty() => true,
                $argument instanceof ArrayType && $argument->value !== [] => false,
                default => null,
            };
        }

        if ($argument::class !== $target::class) {
            return $argument instanceof CallableType || $target instanceof CallableType ? null : false;
        }

        $wanted = property_exists($target, 'value') ? $target->value : null;
        $given = property_exists($argument, 'value') ? $argument->value : null;

        return $wanted === null || $wanted === $given ? true : ($given === null ? null : false);
    }

    protected function isDocumented(string $parameter): bool
    {
        return Arr::first($this->parsed->getParamTagValues(), fn ($param) => $param->parameterName === $parameter) !== null;
    }

    protected function getArgForConditional(Ast\Type\ConditionalTypeForParameterNode $node): mixed
    {
        if (! $this->referenceNode || $this->referenceNode->isFirstClassCallable()) {
            return null;
        }

        $paramName = ltrim($node->parameterName, '$');

        $arg = Arr::first(
            $this->referenceNode->getArgs(),
            fn ($arg) => $arg->name?->name === $paramName,
        );

        if ($arg) {
            return $arg;
        }

        foreach ($this->parsed->getParamTagValues() as $index => $arg) {
            if ($arg->parameterName === $node->parameterName) {
                return $this->referenceNode->getArgs()[$index] ?? null;
            }
        }

        return null;
    }
}
