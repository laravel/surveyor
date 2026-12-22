<?php

use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse as HttpJsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Laravel\Surveyor\Analyzer\AnalyzedCache;
use Laravel\Surveyor\Analyzer\Analyzer;
use Laravel\Surveyor\Analyzer\ArrayableResolver;
use Laravel\Surveyor\Types\ArrayShapeType;
use Laravel\Surveyor\Types\ArrayType;
use Laravel\Surveyor\Types\ClassType;
use Laravel\Surveyor\Types\Contracts\Type as TypeContract;
use Laravel\Surveyor\Types\Entities\JsonResponse;
use Laravel\Surveyor\Types\Entities\ResourceResponse;
use Laravel\Surveyor\Types\IntType;
use Laravel\Surveyor\Types\MixedType;
use Laravel\Surveyor\Types\StringType;
use Laravel\Surveyor\Types\UnionType;

beforeEach(fn () => AnalyzedCache::clear());
afterEach(fn () => AnalyzedCache::clear());

function responseTypeOf(string $body, string $returns = '', string $parameters = ''): TypeContract
{
    $fixture = createPhpFixture("
namespace App\\Test;

use App\\Http\\Resources\\UserResource;
use App\\Models\\User;
use Illuminate\\Http\\JsonResponse;

class ResponseSubject
{
    public function target({$parameters}){$returns}
    {
        {$body}
    }
}");

    $result = app(Analyzer::class)->analyze($fixture)->result();

    unlink($fixture);

    return $result->getMethod('target')->returnType();
}

it('keeps what a JSON response holds', function (string $expression) {
    $type = responseTypeOf("return {$expression};", ': JsonResponse');

    expect($type)->toBeInstanceOf(JsonResponse::class);
    expect($type->data)->toBeInstanceOf(ArrayType::class);
    expect($type->data->keys())->toBe(['id']);
})->with([
    "response()->json(['id' => 1])",
    "response()->json(data: ['id' => 1], status: 201)",
    "response()->json(['id' => 1])->setStatusCode(201)->header('X-Foo', 'bar')",
    "new JsonResponse(['id' => 1])",
    "\\Illuminate\\Support\\Facades\\Response::json(['id' => 1])",
]);

it('reads the status of a JSON response', function () {
    expect(responseTypeOf("return response()->json(['id' => 1], 202);")->status)->toBe(202);
    expect(responseTypeOf("return response()->json(['id' => 1])->setStatusCode(201);")->status)->toBe(201);
});

it('keeps both responses when a method returns two', function () {
    $type = responseTypeOf("if (rand(0, 1)) { return response()->json(['error' => 'x'], 400); } return response()->json(['id' => 1]);", ': JsonResponse');

    expect($type)->toBeInstanceOf(UnionType::class);
    expect(array_map(fn ($member) => $member->data->keys(), $type->types))->toBe([['error'], ['id']]);
});

it('tells a resource that builds its response from one that is encoded', function () {
    $built = responseTypeOf('return UserResource::make(new User)->response();');
    $encoded = responseTypeOf('return response()->json(UserResource::make(new User));');

    expect($built->sentByResource)->toBeTrue();
    expect($built->data)->toBeInstanceOf(ResourceResponse::class);
    expect($encoded->sentByResource)->toBeFalse();

    $user = (new User)->forceFill(['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com']);

    expect(array_keys(UserResource::make($user)->toResponse(Request::create('/'))->getData(true)))->toBe([$built->data->wrap, ...$built->data->additional->keys()]);
    expect((new HttpJsonResponse(UserResource::make($user)))->getData(true))->not->toHaveKey('data');
});

it('describes a paginator the way Laravel sends it', function (object $paginator) {
    $type = (new ClassType($paginator::class))->setGenericTypes([new IntType, new ClassType(User::class)]);
    $array = app(ArrayableResolver::class)->resolve($type);

    expect(array_diff(array_keys($paginator->toArray()), $array->keys()))->toBe([]);
    expect($array->value['data'])->toBeInstanceOf(ArrayShapeType::class);
    expect($array->value['data']->valueType->value)->toBe(User::class);

    if (isset($array->value['links'])) {
        expect(array_diff(array_keys($paginator->toArray()['links'][0]), $array->value['links']->valueType->keys()))->toBe([]);
    }
})->with([
    'length aware' => [fn () => new LengthAwarePaginator([1], 1, 5)],
    'simple' => [fn () => new Paginator([1], 5)],
    'cursor' => [fn () => new CursorPaginator([1], 5)],
]);

it('puts the pagination next to the data of a resource collection', function () {
    $type = responseTypeOf('return UserResource::collection(User::query()->paginate(5));');
    $user = (new User)->forceFill(['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com']);
    $sent = UserResource::collection(new LengthAwarePaginator([$user], 1, 5))->toResponse(Request::create('/'))->getData(true);

    expect($type->additional->keys())->toEqualCanonicalizing(array_keys(array_diff_key($sent, ['data' => true])));
    expect(array_diff(array_keys($sent['links']), $type->additional->value['links']->keys()))->toBe([]);
    expect(array_diff(array_keys($sent['meta']), $type->additional->value['meta']->keys()))->toBe([]);
});

it('keeps up with a callback that replaces the items of a page', function () {
    $type = responseTypeOf("return User::query()->paginate(5)->through(fn (\$user) => ['id' => 1])->withQueryString();");
    $array = app(ArrayableResolver::class)->resolve($type);

    expect($array->value['data']->valueType->keys())->toBe(['id']);
});

it('adds what additional() adds', function () {
    expect(responseTypeOf("return UserResource::make(new User)->additional(['meta' => ['total' => 1]]);")->additional->keys())->toBe(['meta']);
});

it('binds a method template to what the callbacks return', function () {
    $match = fn (string $ok, string $err) => responseTypeOf(
        "return \$outcome->match(ok: {$ok}, err: {$err});",
        parameters: '\App\Support\Outcome $outcome',
    );

    expect($match("fn () => ['id' => 1]", 'fn () => throw new \Exception'))->toBeInstanceOf(ArrayType::class);
    expect($match('fn (int $id) => $id', "function () { throw new \Exception('x'); }"))->toBeInstanceOf(IntType::class);
    expect($match('$unknown', '$unknown'))->toBeInstanceOf(MixedType::class);

    $both = $match('fn (int $id) => $id', 'fn (string $message) => $message');

    expect($both)->toBeInstanceOf(UnionType::class);
    expect(array_map(fn ($type) => $type::class, $both->types))->toBe([IntType::class, StringType::class]);
});

it('calls a callback with what its receiver holds', function () {
    $type = responseTypeOf('return \App\Support\Outcome::ofUser()->match(fn ($user) => $user, fn ($message) => $message);');

    expect(array_map(fn ($member) => $member::class, $type->types))->toBe([ClassType::class, StringType::class]);
    expect($type->types[0]->value)->toBe(User::class);
});

it('binds a method template to a class name', function () {
    $type = responseTypeOf('return $outcome->find(User::class);', parameters: '\App\Support\Outcome $outcome');

    expect($type)->toBeInstanceOf(ClassType::class);
    expect($type->value)->toBe(User::class);
    expect($type->isNullable())->toBeTrue();
});
