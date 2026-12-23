<?php

namespace Laravel\Surveyor\Parser;

use Closure;
use Illuminate\Support\Arr;
use Laravel\Surveyor\Analysis\Scope;
use Laravel\Surveyor\Resolvers\DocBlockResolver;
use Laravel\Surveyor\Support\Iterables;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\TemplateTagType;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
// use Laravel\Surveyor\Types\Type as RangerType;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PHPStan\PhpDocParser\Ast\PhpDoc\ExtendsTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\MixinTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasImportTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\UsesTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;

class DocBlockParser
{
    protected ?CallLike $node = null;

    protected PhpDocNode $parsed;

    protected Lexer $lexer;

    protected PhpDocParser $phpDocParser;

    protected Scope $scope;

    protected array $cached = [];

    public function __construct(
        protected DocBlockResolver $typeResolver,
    ) {
        $config = new ParserConfig(usedAttributes: []);
        $constExprParser = new ConstExprParser($config);
        $typeParser = new TypeParser($config, $constExprParser);

        $this->lexer = new Lexer($config);
        $this->phpDocParser = new PhpDocParser($config, $typeParser, $constExprParser);
    }

    public function setScope(Scope $scope)
    {
        $this->scope = $scope;
    }

    /**
     * @param  Closure(CallLike, Expr, list<TypeContract>|null=): ?TypeContract|null  $argumentType
     */
    public function parseReturn(string $docBlock, ?CallLike $node = null, ?Closure $argumentType = null): array
    {
        $this->node = $node;
        $this->parse($docBlock);

        $returnTypeValues = $this->parsed->getReturnTagValues();

        $methodTemplates = array_map(fn ($tag) => $tag->name, $this->templateTagValues());
        $templateNames = [...$methodTemplates, ...array_map(fn ($tag) => $tag->name, $this->scope->getTemplateTags())];

        if ($methodTemplates === []) {
            return array_map(
                fn ($value) => $this->withoutUnboundTemplates($this->resolve($value), $templateNames),
                $returnTypeValues,
            );
        }

        $previousTags = $this->scope->getTemplateTags();
        $this->scope->setTemplateTags([...$previousTags, ...$this->omittedArgumentTemplates($methodTemplates, $node)]);
        $given = $argumentType === null ? [] : $this->givenArgumentTemplates($methodTemplates, $node, $argumentType);
        $this->scope->setTemplateTags([...$given, ...$this->scope->getTemplateTags()]);

        try {
            return array_map(
                fn ($value) => $this->withoutUnboundTemplates($this->resolve($value), $templateNames),
                $returnTypeValues,
            );
        } finally {
            $this->scope->setTemplateTags($previousTags);
        }
    }

    /**
     * A method template tied to a parameter the call leaves out takes that
     * parameter's default, which for Laravel's helpers is null.
     *
     * @param  list<string>  $methodTemplates
     * @return list<TemplateTagType>
     */
    protected function omittedArgumentTemplates(array $methodTemplates, ?CallLike $node): array
    {
        if ($node === null || $node->isFirstClassCallable()) {
            return [];
        }

        $args = $node->getArgs();
        $namedArgs = array_filter(array_map(fn ($arg) => $arg->name?->toString(), $args));
        $tags = [];

        foreach (array_values($this->parsed->getParamTagValues()) as $index => $param) {
            $paramName = ltrim($param->parameterName, '$');

            if (isset($args[$index]) && $args[$index]->name === null) {
                continue;
            }

            if (in_array($paramName, $namedArgs, true)) {
                continue;
            }

            foreach ($methodTemplates as $template) {
                if (preg_match('/\b'.preg_quote($template, '/').'\b/', (string) $param->type)) {
                    $tags[$template] = new TemplateTagType($template, Type::null(), null, null, null);
                }
            }
        }

        return array_values($tags);
    }

    /**
     * A method template tied to a parameter takes the type of the argument
     * given for it, or of what it returns when the parameter is a callback.
     *
     * @param  list<string>  $methodTemplates
     * @param  Closure(CallLike, Expr, list<TypeContract>|null=): ?TypeContract  $argumentType
     * @return list<TemplateTagType>
     */
    protected function givenArgumentTemplates(array $methodTemplates, ?CallLike $node, Closure $argumentType): array
    {
        if ($node === null || $node->isFirstClassCallable()) {
            return [];
        }

        $parsed = $this->parsed;
        $templateNames = [...$methodTemplates, ...array_map(fn ($tag) => $tag->name, $this->scope->getTemplateTags())];
        $bound = [];

        foreach (array_values($parsed->getParamTagValues()) as $index => $param) {
            $argument = $this->argumentFor($node, ltrim($param->parameterName, '$'), $index);

            if ($argument === null) {
                continue;
            }

            foreach ($this->alternatives($param->type) as $expected) {
                $positions = $this->templatesNamedBy($expected, $methodTemplates);

                if ($positions === []) {
                    continue;
                }

                $calledWith = $expected instanceof CallableTypeNode
                    ? array_map(fn ($parameter) => $this->withoutUnboundTemplates($this->resolve($parameter->type), $templateNames) ?? Type::mixed(), $expected->parameters)
                    : null;

                $type = $argumentType($node, $argument, $calledWith);

                // Reading an argument can parse other docblocks along the way.
                $this->parsed = $parsed;
                $this->node = $node;

                $types = $expected instanceof GenericTypeNode ? $this->genericsOf($type, $expected) : array_map(fn () => $type, $positions);
                $matched = array_filter(array_map(fn ($position) => $types[$position] ?? null, array_flip($positions)));

                foreach ($matched as $name => $match) {
                    $bound[$name][] = Iterables::widen($match);
                }

                if ($matched !== []) {
                    break;
                }
            }
        }

        return array_values(array_map(
            fn ($name, $types) => new TemplateTagType($name, Type::either(...$types), null, null, null),
            array_keys($bound),
            $bound,
        ));
    }

    protected function argumentFor(CallLike $node, string $name, int $index): ?Expr
    {
        foreach ($node->getArgs() as $position => $arg) {
            if ($arg->unpack) {
                return null;
            }

            if ($arg->name?->toString() === $name || ($arg->name === null && $position === $index)) {
                return $arg->value;
            }
        }

        return null;
    }

    /**
     * @return list<TypeNode>
     */
    protected function alternatives(TypeNode $type): array
    {
        $types = match (true) {
            $type instanceof NullableTypeNode => [$type->type],
            $type instanceof UnionTypeNode => array_merge(...array_map($this->alternatives(...), $type->types)),
            default => [$type],
        };

        // A callback also fits a bare template, but only its own type says that it gets called.
        usort($types, fn ($a, $b) => $b instanceof CallableTypeNode <=> $a instanceof CallableTypeNode);

        return $types;
    }

    /**
     * The templates a type names, by their position in it.
     *
     * @param  list<string>  $templates
     * @return array<int, string>
     */
    protected function templatesNamedBy(TypeNode $type, array $templates): array
    {
        $named = match (true) {
            $type instanceof CallableTypeNode => $this->alternatives($type->returnType),
            $type instanceof GenericTypeNode => $type->genericTypes,
            default => [$type],
        };

        $names = array_map(fn ($candidate) => $candidate instanceof IdentifierTypeNode ? $candidate->name : null, $named);

        return array_unique(array_filter($names, fn ($name) => in_array($name, $templates, true)));
    }

    /**
     * What an argument has in the positions of an expected generic type.
     *
     * @return array<int, TypeContract>
     */
    protected function genericsOf(?TypeContract $argument, GenericTypeNode $expected): array
    {
        $name = $expected->type->name;

        if ($name === 'class-string') {
            return $argument instanceof ClassType && $argument->isClassString() ? [new ClassType($argument->value)] : [];
        }

        if (in_array($name, ['array', 'non-empty-array', 'list', 'non-empty-list', 'iterable'], true)) {
            $parts = Iterables::parts($argument) ?? [];

            return count($expected->genericTypes) === 1 ? array_slice($parts, 1) : $parts;
        }

        if (! $argument instanceof ClassType || $argument->isClassString()) {
            return [];
        }

        $class = $this->resolve($expected->type);

        // A subclass may order its generics differently, but Laravel's own follow their parent's.
        return $class instanceof ClassType && is_a($argument->resolved(), $class->resolved(), true)
            ? array_values($argument->genericTypes())
            : [];
    }

    /**
     * Template names that nothing bound would otherwise read as string literals.
     *
     * @param  list<string>  $templateNames
     */
    protected function withoutUnboundTemplates(?TypeContract $type, array $templateNames): ?TypeContract
    {
        if ($type instanceof StringType && in_array($type->value, $templateNames, true)) {
            return Type::mixed();
        }

        if ($type instanceof UnionType) {
            $members = array_map(fn ($member) => $this->withoutUnboundTemplates($member, $templateNames), $type->types);

            return $type->isOpen() ? Type::either(...$members) : Type::union(...$members);
        }

        if ($type instanceof ClassType && count($type->genericTypes()) > 0) {
            return (clone $type)->setGenericTypes(array_map(
                fn ($generic) => $this->withoutUnboundTemplates($generic, $templateNames),
                $type->genericTypes(),
            ));
        }

        if ($type instanceof ArrayShapeType) {
            return Type::arrayShape(
                $this->withoutUnboundTemplates($type->keyType, $templateNames) ?? Type::mixed(),
                $this->withoutUnboundTemplates($type->valueType, $templateNames) ?? Type::mixed(),
            )->nullable($type->isNullable());
        }

        return $type;
    }

    public function parseVar(string $docBlock) // : ?TypeContract
    {
        $this->parse($docBlock);

        $varTagValues = $this->parsed->getVarTagValues();

        if (count($varTagValues) === 0) {
            return null;
        }

        $result = array_values(
            array_unique(
                array_map(
                    fn ($tag) => $this->resolve($tag),
                    $varTagValues,
                ),
            ),
        );

        if (count($result) === 1) {
            return $result[0];
        }

        return Type::union(...$result);
    }

    public function parseParam(string $docBlock, string $name) // : ?TypeContract
    {
        $this->parse($docBlock);

        $paramTags = $this->parsed->getParamTagValues();

        $this->parseTemplateTags($docBlock);

        $value = Arr::first(
            $paramTags,
            fn ($tag) => ltrim($tag->parameterName, '$') === ltrim($name, '$')
        );

        if ($value) {
            return $this->resolve($value);
        }

        return null;
    }

    public function parseTemplateTags(string $docBlock): array
    {
        $this->parse($docBlock);

        $templateTags = array_map(fn ($tag) => $this->resolve($tag), $this->templateTagValues());

        $this->scope->setTemplateTags($templateTags);

        return $this->templateTagValues();
    }

    public function parseProperties(string $docBlock): array
    {
        $this->parse($docBlock);

        $readWriteTags = $this->parsed->getPropertyTagValues();
        $readTags = $this->parsed->getPropertyReadTagValues();
        $writeTags = $this->parsed->getPropertyWriteTagValues();

        $extractName = fn ($node) => ltrim($node->propertyName, '$');

        $readWriteNames = array_map($extractName, $readWriteTags);
        $readNames = array_map($extractName, $readTags);
        $writeNames = array_map($extractName, $writeTags);

        $result = [];

        foreach (array_merge($readWriteTags, $readTags, $writeTags) as $node) {
            $name = $extractName($node);
            $hasReadWrite = in_array($name, $readWriteNames, true);

            $result[$name] = [
                'type' => $this->resolve($node),
                'readOnly' => ! $hasReadWrite && in_array($name, $readNames, true) && ! in_array($name, $writeNames, true),
                'writeOnly' => ! $hasReadWrite && in_array($name, $writeNames, true) && ! in_array($name, $readNames, true),
            ];
        }

        return $result;
    }

    public function parseMethods(string $docBlock): array
    {
        $this->parse($docBlock);

        $result = [];

        foreach ($this->parsed->getMethodTagValues() as $value) {
            $result[$value->methodName] = $this->resolve($value->returnType);
        }

        return $result;
    }

    public function parseMixins(string $docBlock): array
    {
        $this->parse($docBlock);

        return array_map(
            fn (MixinTagValueNode $node) => $this->resolve($node->type),
            $this->parsed->getMixinTagValues(),
        );
    }

    /**
     * Parse @use Trait<Type> tags and return their resolved generic types
     * as ClassType objects (with generic types resolved through the current scope).
     */
    public function parseUsesTags(string $docBlock): array
    {
        $this->parse($docBlock);

        return array_map(
            fn (UsesTagValueNode $node) => $this->resolve($node->type),
            $this->parsed->getUsesTagValues(),
        );
    }

    /**
     * Every @template variant (covariant, contravariant, phpstan-/psalm-
     * prefixed) in declaration order, since bindings are matched by position.
     *
     * @return list<TemplateTagValueNode>
     */
    protected function templateTagValues(): array
    {
        return array_values(array_filter(
            array_map(fn ($tag) => $tag->value, $this->parsed->getTags()),
            fn ($value) => $value instanceof TemplateTagValueNode,
        ));
    }

    /**
     * Parse @extends Parent<Type> tags, resolving generic types through the current scope.
     */
    public function parseExtendsTags(string $docBlock): array
    {
        $this->parse($docBlock);

        return array_map(
            fn (ExtendsTagValueNode $node) => $this->resolve($node->type),
            $this->parsed->getExtendsTagValues(),
        );
    }

    /**
     * Return the template parameter names declared in @template tags of a
     * docblock, without updating scope (unlike parseTemplateTags).
     *
     * @return list<string>
     */
    public function getTemplateTagNames(string $docBlock): array
    {
        if (! $docBlock) {
            return [];
        }

        $this->parse($docBlock);

        return array_map(fn ($tag) => $tag->name, $this->templateTagValues());
    }

    /**
     * The type @phpstan-type or @phpstan-import-type gives a name, read in the
     * scope in hand. An import answers with the class to ask and its name there.
     *
     * @return TypeContract|array{0: string, 1: string}|null
     */
    public function parseTypeAlias(string $docBlock, string $name): TypeContract|array|null
    {
        [$parsed, $node] = [$this->parsed ?? null, $this->node];

        try {
            foreach ($this->parse($docBlock)->getTags() as $tag) {
                if ($tag->value instanceof TypeAliasTagValueNode && $tag->value->alias === $name) {
                    return $this->resolve($tag->value->type);
                }

                if ($tag->value instanceof TypeAliasImportTagValueNode && ($tag->value->importedAs ?? $tag->value->importedAlias) === $name) {
                    return [$tag->value->importedFrom->name, $tag->value->importedAlias];
                }
            }

            return null;
        } finally {
            if ($parsed !== null) {
                $this->parsed = $parsed;
            }

            $this->node = $node;
        }
    }

    protected function parse(string $docBlock): PhpDocNode
    {
        if (isset($this->cached[$docBlock])) {
            return $this->parsed = $this->cached[$docBlock];
        }

        $tokens = new TokenIterator($this->lexer->tokenize($docBlock));
        $this->parsed = $this->phpDocParser->parse($tokens);

        $this->cached[$docBlock] = $this->parsed;

        return $this->parsed;
    }

    protected function resolve($value) // : TypeContract|string
    {
        return $this->typeResolver->setParsed($this->parsed)->setReferenceNode($this->node)->from($value, $this->scope);
    }
}
