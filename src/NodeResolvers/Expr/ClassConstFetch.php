<?php

namespace Laravel\Surveyor\NodeResolvers\Expr;

use Laravel\Surveyor\NodeResolvers\AbstractResolver;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\Type;
use PhpParser\Node;

class ClassConstFetch extends AbstractResolver
{
    public function resolve(Node\Expr\ClassConstFetch $node)
    {
        if ($node->name instanceof Node\Identifier && $node->name->name === 'class') {
            $class = $this->from($node->class);

            // Foo::class is the class's name, not an instance of Foo, but callers
            // like app(Foo::class) still need to know which class it names.
            return $class instanceof ClassType ? $class->asClassString() : $class;
        }

        if ($node->class instanceof Node\Name) {
            if (in_array($node->class->name, ['self', 'static'])) {
                $constant = $this->scope->getConstant($node->name->name);
                $class = $this->scope->entityName();

                // Enum cases and inherited constants aren't among the ones seen so far.
                return $constant instanceof MixedType && $class !== null
                    ? $this->reflector->constantType($node->name->name, $class, $node) ?? $constant
                    : $constant;
            }

            if ($node->class->name === 'parent') {
                if (empty($this->scope->extends())) {
                    return Type::mixed();
                }

                return $this->reflector->constantType(
                    $node->name->name,
                    $this->scope->extends()[0],
                    $node,
                );
            }
        }

        if ($node->class instanceof Node\Expr) {
            $class = $this->from($node->class);
            $className = $class instanceof ClassType ? $class->value : null;
        } else {
            $className = $node->class->name;
        }

        if ($className === null || ! $node->name instanceof Node\Identifier) {
            return Type::mixed();
        }

        return $this->reflector->constantType($node->name->name, $this->scope->getUse($className), $node);
    }

    public function resolveForCondition(Node\Expr\ClassConstFetch $node)
    {
        return $this->resolve($node);
    }
}
