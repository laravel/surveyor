<?php

namespace Laravel\Surveyor\Analyzer;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;
use Laravel\Surveyor\Analysis\Scope;
use Laravel\Surveyor\Analyzed\ClassLikeResult;
use Laravel\Surveyor\Analyzed\MethodResult;
use Laravel\Surveyor\Debug\Debug;
use Laravel\Surveyor\Parser\DocBlockParser;
use Laravel\Surveyor\Reflector\Reflector;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\CallableType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\Entities\JsonApiResourceResponse;
use Laravel\Surveyor\Types\Entities\ResourceResponse;
use Laravel\Surveyor\Types\Type;
use Laravel\Surveyor\Types\UnionType;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

class ResourceAnalyzer
{
    /** @var array<string, ResourceResponse|JsonApiResourceResponse> */
    protected array $responses = [];

    /** @var array<string, class-string|null> */
    protected array $wrapped = [];

    public function __construct(
        protected Reflector $reflector,
        protected Analyzer $analyzer,
        protected DocBlockParser $docBlockParser,
    ) {
        //
    }

    /**
     * Phase A: Inject model properties into the resource scope so that
     * $this->property references resolve correctly during toArray() analysis.
     *
     * Called on class ENTER (before method bodies are walked).
     */
    public function injectModelProperties(string $resource, ClassLikeResult $result, Scope $scope): void
    {
        $this->reflector->setScope($scope);

        $modelClass = $this->resolveModelClass($resource);

        if (! $modelClass || ! class_exists($modelClass)) {
            return;
        }

        $analyzed = $this->analyzer->analyzeClass($modelClass);
        $modelResult = $analyzed->result();

        if (! $modelResult instanceof ClassLikeResult) {
            return;
        }

        foreach ($modelResult->publicProperties() as $property) {
            $scope->state()->properties()->addManually(
                $property->name,
                $property->type,
                0,
                0,
                0,
                0
            );
        }
    }

    /**
     * Phase B: After resource methods have been walked, extract the resolved data shape
     * and store resource metadata on the ClassLikeResult.
     *
     * Called on class EXIT (after method bodies have been walked).
     */
    public function resolveDataShape(string $resource, ClassLikeResult $result, Scope $scope): void
    {
        $this->reflector->setScope($scope);

        if ($this->isJsonApiResource($resource)) {
            $this->resolveJsonApiDataShape($resource, $result, $scope);

            return;
        }

        $data = $this->extractDataShape($resource, $result);

        if (! $data) {
            return;
        }

        $wrap = $this->resolveWrapKey($resource);
        $additional = $this->resolveWithMethod($result);

        $this->responses[$resource] = new ResourceResponse(
            resourceClass: $resource,
            data: $data,
            isCollection: $this->needsCollectionWrapping($resource),
            wrap: $wrap,
            additional: $additional,
            preserveKeys: $this->preservesKeys($resource),
        );
    }

    /**
     * Build a ResourceResponse for a resource class that has already been analyzed.
     */
    public function buildResourceResponse(string $resourceClass, bool $isCollection = false): ResourceResponse|JsonApiResourceResponse|null
    {
        if (! class_exists($resourceClass)) {
            return null;
        }

        if ($this->isJsonApiResource($resourceClass)) {
            return $this->buildJsonApiResourceResponse($resourceClass, $isCollection);
        }

        if (AnalyzedCache::isInProgress($file = (new ReflectionClass($resourceClass))->getFileName())) {
            AnalyzedCache::noteCycle($file);

            return null;
        }

        $analyzed = $this->analyzer->analyzeClass($resourceClass);
        $result = $analyzed->result();

        if (! $result instanceof ClassLikeResult) {
            return null;
        }

        // Reuse the response cached during Phase B if analysis already produced one.
        $response = $this->responses[$resourceClass] ?? null;

        if ($response === null) {
            $data = $this->extractDataShape($resourceClass, $result);

            if ($data === null) {
                return null;
            }

            $response = new ResourceResponse(
                resourceClass: $resourceClass,
                data: $data,
                isCollection: $this->needsCollectionWrapping($resourceClass),
                wrap: $this->resolveWrapKey($resourceClass),
                additional: $this->resolveWithMethod($result),
                preserveKeys: $this->preservesKeys($resourceClass),
            );
        }

        return $isCollection ? new ResourceResponse(
            resourceClass: $response->resourceClass,
            data: $response->payload(),
            isCollection: true,
            // Laravel asks the collection for its key, not the resource inside it.
            wrap: $this->resolveWrapKey(AnonymousResourceCollection::class),
            additional: $response->additional,
            responseClass: AnonymousResourceCollection::class,
            preserveKeys: $this->preservesKeys($response->resourceClass),
        ) : $response;
    }

    protected function resolveDataMethod(string $resource): ?ReflectionMethod
    {
        $reflection = new ReflectionClass($resource);

        foreach (['resolve', 'resolveResourceData', 'toAttributes', 'toArray'] as $method) {
            // Older Laravel 12 releases lack resolveResourceData and toAttributes.
            if (! $reflection->hasMethod($method)) {
                continue;
            }

            $reflected = $reflection->getMethod($method);

            if ($reflected->getDeclaringClass()->getName() !== JsonResource::class) {
                return $reflected;
            }

            if ($method === 'toAttributes' && $reflection->hasProperty('attributes')) {
                return null;
            }
        }

        return null;
    }

    protected function extractDataShape(string $resource, ClassLikeResult $result): ?TypeContract
    {
        $method = $this->resolveDataMethod($resource);

        if ($method === null) {
            return null;
        }

        if ($method->getDeclaringClass()->getName() === ResourceCollection::class) {
            $collectedResource = $this->resolveCollectedResource($resource);

            return $collectedResource ? $this->buildResourceResponse($collectedResource)?->payload() : null;
        }

        $returnType = $result->getMethod($method->getName())?->returnType();
        $types = $returnType instanceof UnionType ? $returnType->types : [$returnType];

        return collect($types)->every(fn ($type) => $type !== null && Type::is($type, ArrayType::class, ArrayShapeType::class))
            ? $returnType
            : null;
    }

    /**
     * A resource's method, which one of its parents in the app may define.
     */
    protected function methodOf(string $resource, ClassLikeResult $result, string $name): ?MethodResult
    {
        if ($result->hasMethod($name) || ! method_exists($resource, $name)) {
            return $result->getMethod($name);
        }

        $declaring = (new ReflectionMethod($resource, $name))->getDeclaringClass();

        if ($declaring->getName() === $resource || ! $declaring->isSubclassOf(JsonResource::class) || str_contains($declaring->getFileName() ?: '', '/vendor/')) {
            return null;
        }

        $inherited = $this->analyzer->analyzeClass($declaring->getName())->result();

        return $inherited instanceof ClassLikeResult ? $inherited->getMethod($name) : null;
    }

    protected function resolveModelClass(string $resource): ?string
    {
        return $this->resolveFromMixin($resource, Model::class)
            ?? $this->resolveFromConstructor($resource)
            ?? $this->resolveFromNamingConvention($resource);
    }

    /**
     * The class a resource wraps, which its mixin may say is something other than a model.
     */
    public function wrappedClass(string $resource): ?string
    {
        return $this->wrapped[$resource] ??= $this->resolveFromMixin($resource)
            ?? $this->resolveModelClass($resource);
    }

    protected function resolveFromMixin(string $resource, ?string $subclassOf = null): ?string
    {
        try {
            $reflection = new ReflectionClass($resource);
            $docComment = $reflection->getDocComment();

            if (! $docComment) {
                return null;
            }

            $mixins = $this->docBlockParser->parseMixins($docComment);

            foreach ($mixins as $mixin) {
                if ($mixin instanceof ClassType) {
                    $resolved = $mixin->resolved();

                    if (class_exists($resolved) && ($subclassOf === null || is_subclass_of($resolved, $subclassOf))) {
                        return $resolved;
                    }
                }
            }
        } catch (Throwable $e) {
            // No usable @mixin docblock; fall through to next strategy.
        }

        return null;
    }

    protected function resolveFromConstructor(string $resource): ?string
    {
        try {
            $reflection = new ReflectionClass($resource);

            // Check the resource's own constructor, not the parent
            if (! $reflection->getConstructor() || $reflection->getConstructor()->getDeclaringClass()->getName() !== $resource) {
                return null;
            }

            foreach ($reflection->getConstructor()->getParameters() as $param) {
                $type = $param->getType();

                if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
                    $typeName = $type->getName();

                    if (class_exists($typeName) && is_subclass_of($typeName, Model::class)) {
                        return $typeName;
                    }
                }
            }
        } catch (Throwable $e) {
            // No constructor-typed model param; fall through to next strategy.
        }

        return null;
    }

    protected function resolveFromNamingConvention(string $resource): ?string
    {
        $baseName = class_basename($resource);

        // Strip Resource or Collection suffix
        $modelName = preg_replace('/(Resource|Collection)$/', '', $baseName);

        if (! $modelName || $modelName === $baseName) {
            return null;
        }

        // Try common model namespace patterns
        $namespace = str($resource)->beforeLast('\\')->toString();
        $appNamespace = str($namespace)->before('\\Http\\')->toString();

        $candidates = [
            $appNamespace.'\\Models\\'.$modelName,
            $appNamespace.'\\'.$modelName,
        ];

        foreach ($candidates as $candidate) {
            if (class_exists($candidate) && is_subclass_of($candidate, Model::class)) {
                return $candidate;
            }
        }

        return null;
    }

    protected function resolveWrapKey(string $resource): ?string
    {
        try {
            $reflection = new ReflectionClass($resource);

            if ($reflection->hasProperty('wrap')) {
                $property = $reflection->getProperty('wrap');

                if ($property->isStatic()) {
                    return $property->getValue();
                }
            }
        } catch (Throwable $e) {
            Debug::error($e, 'Reading $wrap property on resource');
        }

        return 'data';
    }

    protected function resolveWithMethod(ClassLikeResult $result): ?TypeContract
    {
        if (! $result->hasMethod('with')) {
            return null;
        }

        $returnType = $result->getMethod('with')->returnType();

        if ($returnType instanceof ArrayType) {
            return $returnType;
        }

        return null;
    }

    protected function needsCollectionWrapping(string $resource): bool
    {
        return $this->resolveDataMethod($resource)?->getDeclaringClass()->getName() === ResourceCollection::class;
    }

    /**
     * JsonResource::collection() copies the collected resource's setting onto the anonymous
     * collection, and a named collection reads its own, so both resolve from the given class.
     */
    protected function preservesKeys(string $resource): bool
    {
        $reflection = new ReflectionClass($resource);

        // Named as a string because the attribute only exists from Laravel 13,
        // and matching by name never loads the class.
        if ($reflection->getAttributes('Illuminate\Http\Resources\Attributes\PreserveKeys') !== []) {
            return true;
        }

        return $reflection->hasProperty('preserveKeys')
            && $reflection->getProperty('preserveKeys')->getDefaultValue() === true;
    }

    protected function resolveCollectedResource(string $collectionClass): ?string
    {
        try {
            $reflection = new ReflectionClass($collectionClass);

            // Check $collects property
            if ($reflection->hasProperty('collects')) {
                $property = $reflection->getProperty('collects');
                $value = $property->getDefaultValue();

                if ($value && class_exists($value)) {
                    return $value;
                }
            }

            // Naming convention: UserCollection → UserResource
            $baseName = class_basename($collectionClass);
            $resourceName = preg_replace('/Collection$/', 'Resource', $baseName);

            if ($resourceName !== $baseName) {
                $namespace = str($collectionClass)->beforeLast('\\')->toString();
                $candidate = $namespace.'\\'.$resourceName;

                if (class_exists($candidate) && is_subclass_of($candidate, JsonResource::class)) {
                    return $candidate;
                }
            }
        } catch (Throwable $e) {
            Debug::error($e, 'Resolving collected resource');
        }

        return null;
    }

    // ──────────────────────────────────────────────
    // JSON:API Resource Support
    // ──────────────────────────────────────────────

    protected function isJsonApiResource(string $resource): bool
    {
        return class_exists($resource) && (is_subclass_of($resource, JsonApiResource::class) || self::isPackageJsonApiResource($resource));
    }

    /**
     * Laravel's JSON:API resources grew out of timacdonald/json-api, which many
     * apps still use and which names its methods the same.
     */
    public static function isPackageJsonApiResource(string $resource): bool
    {
        return is_subclass_of($resource, 'TiMacDonald\\JsonApi\\JsonApiResource');
    }

    protected function resolveJsonApiDataShape(string $resource, ClassLikeResult $result, Scope $scope): void
    {
        $this->responses[$resource] = new JsonApiResourceResponse(
            resourceClass: $resource,
            attributes: $this->resolveJsonApiAttributes($resource, $result, $scope),
            relationships: $this->resolveJsonApiRelationships($resource, $result, $scope),
            links: self::isPackageJsonApiResource($resource) ? $this->packageLinks($resource) : $this->resolveJsonApiMethodShape($result, 'toLinks'),
            meta: $this->resolveJsonApiMethodShape($result, 'toMeta'),
            isCollection: false,
            additional: self::isPackageJsonApiResource($resource) ? null : $this->resolveWithMethod($result),
        );
    }

    /**
     * The package takes a list of Link objects and keys each by its own name.
     */
    protected function packageLinks(string $resource): ?TypeContract
    {
        if (str_starts_with((new ReflectionMethod($resource, 'toLinks'))->class, 'TiMacDonald\\')) {
            return null;
        }

        return Type::arrayShape(Type::string(), new ArrayType([
            'href' => Type::string(),
            'meta' => Type::arrayShape(Type::string(), Type::mixed())->optional(),
        ]));
    }

    protected function resolveJsonApiAttributes(string $resource, ClassLikeResult $result, Scope $scope): ?TypeContract
    {
        // 1. Check for $attributes property (list of field names). Walks the inheritance
        // chain so a base resource declaring shared attributes is honored.
        try {
            $reflection = new ReflectionClass($resource);

            if ($reflection->hasProperty('attributes')) {
                $attrValue = $reflection->getProperty('attributes')->getDefaultValue();

                if (is_array($attrValue) && ! empty($attrValue)) {
                    return $this->resolveAttributeListToTypes($attrValue, $scope);
                }
            }
        } catch (Throwable $e) {
            // No usable $attributes property; fall through to toAttributes() method.
        }

        // 2. Check toAttributes() method return type
        if ($method = $this->methodOf($resource, $result, 'toAttributes')) {
            $returnType = Type::collapseArrays($method->returnType());

            if ($returnType instanceof ArrayType) {
                return $returnType;
            }
        }

        return null;
    }

    /**
     * Resolve a list of attribute names (e.g. ['title', 'body']) to typed attributes
     * by looking up each name in the model's properties on the scope.
     */
    protected function resolveAttributeListToTypes(array $attributeNames, Scope $scope): ArrayType
    {
        $typed = [];

        foreach ($attributeNames as $name) {
            $property = $scope->state()->properties()->get($name);
            $typed[$name] = $property ?? Type::mixed();
        }

        return new ArrayType($typed);
    }

    protected function resolveJsonApiRelationships(string $resource, ClassLikeResult $result, Scope $scope): ?TypeContract
    {
        // 1. Check for $relationships property. Walks the inheritance chain so a base
        // resource declaring shared relationships is honored.
        try {
            $reflection = new ReflectionClass($resource);

            if ($reflection->hasProperty('relationships')) {
                $relValue = $reflection->getProperty('relationships')->getDefaultValue();

                if (is_array($relValue) && ! empty($relValue)) {
                    return $this->resolveRelationshipListToTypes($relValue, $scope, optional: self::isPackageJsonApiResource($resource));
                }
            }
        } catch (Throwable $e) {
            // No usable $relationships property; fall through to toRelationships() method.
        }

        // 2. Check toRelationships() method return type
        if ($method = $this->methodOf($resource, $result, 'toRelationships')) {
            $returnType = Type::collapseArrays($method->returnType());

            if ($returnType instanceof ArrayType && self::isPackageJsonApiResource($resource)) {
                return new ArrayType(array_map(
                    // The package leaves out every relationship the request didn't ask to include.
                    fn ($type) => $this->jsonApiRelationshipIdentifier($this->yieldsCollection($type))->optional(),
                    $returnType->value,
                ));
            }

            if ($returnType instanceof ArrayType) {
                // The method's array shape gives us relationship NAMES as keys; the values
                // (e.g. PostApiResource::class) are not the wire shape. Re-wrap into
                // identifier shapes the same way the $relationships property path does.
                return $this->resolveRelationshipListToTypes(array_keys($returnType->value), $scope);
            }
        }

        return null;
    }

    /**
     * Resolve a relationship list to JSON:API identifier shapes.
     * - to-one: { data: { id: string, type: string } | null }
     * - to-many: { data: [{ id: string, type: string }] }
     * Cardinality is detected by looking up the relationship name on the scope's
     * model properties (an ArrayShapeType indicates a to-many relation).
     */
    protected function resolveRelationshipListToTypes(array $relationships, Scope $scope, bool $optional = false): ArrayType
    {
        $typed = [];

        foreach ($relationships as $key => $value) {
            // Could be ['author'] (indexed) or ['author' => UserResource::class] (keyed)
            $name = is_int($key) ? $value : $key;
            $typed[$name] = $this->jsonApiRelationshipIdentifier($this->isToManyRelation($name, $scope))->optional($optional);
        }

        return new ArrayType($typed);
    }

    protected function yieldsCollection(TypeContract $type): bool
    {
        if ($type instanceof CallableType) {
            $type = $type->returnType;
        }

        if ($type instanceof JsonApiResourceResponse) {
            return $type->isCollection;
        }

        return $type instanceof ClassType && is_a($type->resolved(), ResourceCollection::class, true);
    }

    protected function isToManyRelation(string $name, Scope $scope): bool
    {
        return $scope->state()->properties()->get($name) instanceof ArrayShapeType;
    }

    /**
     * JSON:API relationship identifier shape.
     * to-one  → { data: { id, type } | null }
     * to-many → { data: [{ id, type }] }
     */
    protected function jsonApiRelationshipIdentifier(bool $toMany = false): ArrayType
    {
        $identifier = new ArrayType([
            'id' => Type::string(),
            'type' => Type::string(),
        ]);

        if ($toMany) {
            return new ArrayType([
                'data' => Type::arrayShape(Type::int(), $identifier),
            ]);
        }

        $identifier = $identifier->nullable(true);

        return new ArrayType([
            'data' => $identifier,
        ]);
    }

    protected function resolveJsonApiMethodShape(ClassLikeResult $result, string $method): ?TypeContract
    {
        if (! $result->hasMethod($method)) {
            return null;
        }

        $returnType = $result->getMethod($method)->returnType();

        return $returnType instanceof ArrayType ? $returnType : null;
    }

    public function buildJsonApiResourceResponse(string $resourceClass, bool $isCollection = false): ?JsonApiResourceResponse
    {
        if (! class_exists($resourceClass)) {
            return null;
        }

        if (AnalyzedCache::isInProgress($file = (new ReflectionClass($resourceClass))->getFileName())) {
            AnalyzedCache::noteCycle($file);

            return null;
        }

        $analyzed = $this->analyzer->analyzeClass($resourceClass);
        $result = $analyzed->result();

        if (! $result instanceof ClassLikeResult) {
            return null;
        }

        $existing = $this->responses[$resourceClass] ?? null;

        if ($existing instanceof JsonApiResourceResponse) {
            if ($isCollection && ! $existing->isCollection) {
                return new JsonApiResourceResponse(
                    resourceClass: $existing->resourceClass,
                    attributes: $existing->attributes,
                    relationships: $existing->relationships,
                    links: $existing->links,
                    meta: $existing->meta,
                    isCollection: true,
                    additional: $existing->additional,
                );
            }

            return $existing;
        }

        return null;
    }
}
