<?php

namespace Laravel\Surveyor\Analyzer;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\MariaDbGrammar;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Fluent;
use Laravel\Surveyor\Debug\Debug;
use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use ReflectionMethod;
use RuntimeException;
use Throwable;

/**
 * The tables an app's migrations would leave behind, worked out by reading the
 * migrations and never by running them.
 *
 * A wrong type is worse than a missing one, so whatever can't be followed takes
 * away what is known about the tables it may have touched.
 *
 * @phpstan-type Column array{name: string, type: string, nullable: bool}
 * @phpstan-type Table array{columns: array<string, Column>, complete: bool}
 */
class MigrationSchema
{
    protected static ?self $current = null;

    /** @var array<string, array<string, Table>> */
    protected array $tables = [];

    /** The connection the current migration runs on, or null when only running it would tell. */
    protected ?string $connection = null;

    /** @var array<string, Stmt\ClassMethod> */
    protected array $methods = [];

    /** @var array<string, Expr> */
    protected array $constants = [];

    /** @var array<string, Expr|null> The migration's properties that nothing changes, and what they start as */
    protected array $properties = [];

    /** @var array<string, true> */
    protected array $entered = [];

    /** @var array<string, bool> */
    protected array $wrappers = [];

    /** @var array<string, mixed> What the variables of the loops being followed hold */
    protected array $variables = [];

    protected ConstExprEvaluator $evaluator;

    protected NodeFinder $finder;

    public function __construct()
    {
        $this->finder = new NodeFinder;
        $this->evaluator = new ConstExprEvaluator(function (Expr $expr) {
            if ($expr instanceof Expr\ClassConstFetch
                && $expr->class instanceof Node\Name
                && ! $expr->class->isSpecialClassName()
                && $expr->name instanceof Node\Identifier
                && $expr->name->toLowerString() === 'class') {
                return $expr->class->toString();
            }

            if ($expr instanceof Expr\Variable && is_string($expr->name) && array_key_exists($expr->name, $this->variables)) {
                return $this->variables[$expr->name];
            }

            if ($expr instanceof Expr\ClassConstFetch
                && $expr->class instanceof Node\Name
                && in_array($expr->class->toLowerString(), ['self', 'static'], true)
                && $expr->name instanceof Node\Identifier
                && isset($this->constants[$expr->name->toString()])) {
                return $this->literal($this->constants[$expr->name->toString()]);
            }

            if ($expr instanceof Expr\PropertyFetch
                && $expr->var instanceof Expr\Variable
                && $expr->var->name === 'this'
                && $expr->name instanceof Node\Identifier
                && array_key_exists($expr->name->toString(), $this->properties)) {
                $default = $this->properties[$expr->name->toString()];

                return $default === null ? null : $this->literal($default);
            }

            // Migrations run on the same config this does.
            if ($expr instanceof Expr\FuncCall
                && $expr->name instanceof Node\Name
                && ! $expr->isFirstClassCallable()
                && $expr->name->toLowerString() === 'config'
                && $expr->getArgs() !== []
                && $this->hasLiteralArguments($expr)
                && is_string($key = $this->literal($expr->getArgs()[0]->value))) {
                return config($key, isset($expr->getArgs()[1]) ? $this->literal($expr->getArgs()[1]->value) : null);
            }

            if ($this->isDriverName($expr)) {
                return config("database.connections.{$this->connection}.driver") ?? throw new ConstExprEvaluationException('No such connection');
            }

            if ($expr instanceof Expr\FuncCall
                && $expr->name instanceof Node\Name
                && ! $expr->isFirstClassCallable()
                && in_array($expr->name->toLowerString(), ['sprintf', 'implode', 'in_array', 'strtolower', 'array_keys', 'array_values', 'array_merge'], true)
                && $this->hasLiteralArguments($expr)) {
                return ($expr->name->toLowerString())(...array_map(fn (Node\Arg $argument) => $this->literal($argument->value), $expr->getArgs()));
            }

            throw new ConstExprEvaluationException('Only running this would tell');
        });
    }

    /**
     * What the migrations say about a table, or null when they say nothing.
     *
     * @param  array{connection: string|null, name: string}  $table
     * @return array{columns: list<Column>, complete: bool}|null
     */
    public static function table(array $table): ?array
    {
        if (static::$current === null) {
            static::$current = new self;

            try {
                static::$current->readFiles(static::files());
            } catch (Throwable $e) {
                Debug::error($e, 'Reading the migrations');

                static::$current->tables = [];
            }
        }

        $found = static::$current->tables[$table['connection'] ?? DB::getDefaultConnection()][$table['name']] ?? null;

        return $found === null ? null : ['columns' => array_values($found['columns']), 'complete' => $found['complete']];
    }

    public static function flush(): void
    {
        static::$current = null;
    }

    /**
     * @return array<string, string>
     */
    protected static function files(): array
    {
        $migrator = app('migrator');

        return $migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]);
    }

    /**
     * Where a connection's squashed migrations are, which Laravel loads before running the rest.
     */
    protected static function dumpOf(string $connection): ?string
    {
        foreach (['dump', 'sql'] as $extension) {
            if (is_file($path = database_path("schema/{$connection}-schema.{$extension}"))) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @return array<string, true> The migrations it already holds
     */
    protected function readDump(string $connection, string $path): array
    {
        $sql = (string) file_get_contents($path);

        foreach (SchemaSql::statements($sql) as $statement) {
            if (! preg_match('/^create\s+(?:unlogged\s+)?table\b/i', $statement)) {
                continue;
            }

            if ($table = SchemaSql::create($statement)) {
                $this->tables[$connection][$table['name']] = ['columns' => $table['columns'], 'complete' => $table['complete']];
            }
        }

        // These are rows of the migrations table, as an INSERT or, for Postgres, as tab-separated lines.
        preg_match_all('/(?<=[\'\t])\d{4}_\d{2}_\d{2}_\d+_\w+(?=[\'\t])/', $sql, $names);

        return array_fill_keys($names[0], true);
    }

    /**
     * @param  array<string, string>  $files
     */
    protected function readFiles(array $files): void
    {
        $parser = (new ParserFactory)->createForHostVersion();
        $default = DB::getDefaultConnection();
        $dump = static::dumpOf($default);
        $squashed = $dump === null ? [] : $this->readDump($default, $dump);

        foreach ($files as $file) {
            if (isset($squashed[basename($file, '.php')])) {
                continue;
            }

            try {
                $ast = (new NodeTraverser(new NameResolver))->traverse($parser->parse((string) file_get_contents($file)) ?? []);
            } catch (Throwable $e) {
                Debug::error($e, "Reading the migration {$file}");
                $this->forgetAll(null);

                continue;
            }

            $this->readMigration($ast);
        }
    }

    /**
     * @param  array<Node>  $ast
     */
    protected function readMigration(array $ast): void
    {
        /** @var Stmt\Class_|null $class */
        $class = $this->finder->findFirst($ast, fn (Node $node) => $node instanceof Stmt\Class_ && $node->getMethod('up') !== null);

        if ($class === null) {
            $this->forgetAll(null);

            return;
        }

        $this->entered = [];
        $this->variables = [];
        $this->methods = [];
        $this->constants = [];

        foreach ($class->getConstants() as $constants) {
            foreach ($constants->consts as $constant) {
                $this->constants[$constant->name->toString()] = $constant->value;
            }
        }

        $this->properties = $this->constantProperties($class);

        foreach ($class->getMethods() as $method) {
            $this->methods[$method->name->toLowerString()] = $method;
        }

        $this->connection = $this->connectionOf($class);
        $this->follow($this->methods['up']->stmts ?? [], isset($this->methods['shouldrun']));
    }

    /**
     * @return array<string, Expr|null>
     */
    protected function constantProperties(Stmt\Class_ $class): array
    {
        // Every migration has this one from Laravel's own class.
        $properties = ['connection' => null];

        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $item) {
                if ($item->default !== null || $property->type === null) {
                    $properties[$item->name->toString()] = $item->default;
                }
            }
        }

        $assigned = $this->finder->find($class->stmts, fn (Node $node) => $node instanceof Expr\Assign || $node instanceof Expr\AssignOp || $node instanceof Expr\AssignRef);

        /** @var Expr\Assign|Expr\AssignOp|Expr\AssignRef $assign */
        foreach ($assigned as $assign) {
            foreach ($this->finder->findInstanceOf([$assign->var], Expr\PropertyFetch::class) as $fetch) {
                if ($fetch->name instanceof Node\Identifier) {
                    unset($properties[$fetch->name->toString()]);
                }
            }
        }

        return $properties;
    }

    protected function connectionOf(Stmt\Class_ $class): ?string
    {
        $method = $class->getMethod('getConnection');

        if ($method === null) {
            $connection = new Expr\PropertyFetch(new Expr\Variable('this'), 'connection');
        } elseif (count($method->stmts ?? []) === 1 && $method->stmts[0] instanceof Stmt\Return_ && $method->stmts[0]->expr !== null) {
            $connection = $method->stmts[0]->expr;
        } else {
            return null;
        }

        return $this->isLiteral($connection) ? $this->literal($connection) ?? DB::getDefaultConnection() : null;
    }

    /**
     * @param  array<Stmt>  $statements
     * @param  bool  $doubtful  Whether these statements may not run at all
     * @return bool Whether the statements after these are never reached
     */
    protected function follow(array $statements, bool $doubtful): bool
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Return_ && $statement->expr === null) {
                return true;
            }

            if ($statement instanceof Stmt\Expression && $call = $this->schemaCall($statement->expr)) {
                $this->apply($call, $this->connectionFor($call), $doubtful);

                continue;
            }

            if ($statement instanceof Stmt\Expression && ($sql = $this->rawStatement($statement->expr)) !== null) {
                $this->applySql($this->argument($sql, 0), $this->connection, $doubtful);

                continue;
            }

            if ($this->remembers($statement)) {
                continue;
            }

            if (! $doubtful && $this->followOwnMethod($statement)) {
                continue;
            }

            if ($statement instanceof Stmt\TryCatch && $this->rethrows($statement)) {
                if ($this->follow([...$statement->stmts, ...($statement->finally->stmts ?? [])], $doubtful)) {
                    return true;
                }

                continue;
            }

            if ($closure = $this->wrappedClosure($statement)) {
                // A return in the closure only leaves the closure.
                $this->follow($this->statementsOf($closure), $doubtful);

                continue;
            }

            if (! $doubtful && ($branch = $this->branchTaken($statement)) !== null) {
                if ($this->follow($branch, false)) {
                    return true;
                }

                continue;
            }

            if (! $doubtful && ($items = $this->loopItems($statement)) !== null && ! $this->mayReturn($statement)) {
                foreach ($items as $variables) {
                    $this->with($variables, fn () => $this->follow($statement->stmts, false));
                }

                continue;
            }

            $this->suspect($statement);

            $doubtful = $doubtful || $this->mayReturn($statement);
        }

        return false;
    }

    /**
     * Keeps what a variable is set to, for as long as that is spelled out.
     */
    protected function remembers(Stmt $statement): bool
    {
        $assign = $statement instanceof Stmt\Expression ? $statement->expr : null;

        if (! $assign instanceof Expr\Assign || ! $assign->var instanceof Expr\Variable || ! is_string($assign->var->name) || ! $this->isLiteral($assign->expr)) {
            $this->forgetVariablesSetIn($statement);

            return false;
        }

        $this->variables[$assign->var->name] = $this->literal($assign->expr);

        return true;
    }

    protected function forgetVariablesSetIn(Stmt $statement): void
    {
        $assigns = $this->finder->find([$statement], fn (Node $node) => $node instanceof Expr\Assign || $node instanceof Expr\AssignOp || $node instanceof Expr\AssignRef);

        /** @var Expr\Assign|Expr\AssignOp|Expr\AssignRef $assign */
        foreach ($assigns as $assign) {
            foreach ($this->finder->findInstanceOf([$assign->var], Expr\Variable::class) as $variable) {
                if (is_string($variable->name)) {
                    unset($this->variables[$variable->name]);
                }
            }
        }
    }

    /**
     * Follows $this->addColumns('ships') into the migration's own method.
     */
    protected function followOwnMethod(Stmt $statement): bool
    {
        $call = $statement instanceof Stmt\Expression ? $statement->expr : null;
        $method = $call instanceof Expr\MethodCall || $call instanceof Expr\StaticCall ? $this->ownMethod($call) : null;

        return $method !== null && $this->enter($method, $call, function () use ($method) {
            $this->follow($method->stmts ?? [], false);

            return true;
        });
    }

    protected function ownMethod(Expr\MethodCall|Expr\StaticCall $call): ?Stmt\ClassMethod
    {
        $isOwn = $call instanceof Expr\MethodCall
            ? $call->var instanceof Expr\Variable && $call->var->name === 'this'
            : $call->class instanceof Node\Name && in_array($call->class->toLowerString(), ['self', 'static'], true);

        $name = $this->nameOf($call);
        $method = $this->methods[$name] ?? null;

        if (! $isOwn || $method === null || isset($this->entered[$name]) || $call->isFirstClassCallable()) {
            return null;
        }

        foreach ($method->params as $parameter) {
            if ($parameter->variadic || ! $parameter->var instanceof Expr\Variable || ! is_string($parameter->var->name)) {
                return null;
            }
        }

        foreach ($call->getArgs() as $argument) {
            if ($argument->unpack || $argument->name !== null) {
                return null;
            }
        }

        return $method;
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    protected function enter(Stmt\ClassMethod $method, Expr\MethodCall|Expr\StaticCall $call, Closure $callback): mixed
    {
        $variables = [];

        foreach ($method->params as $index => $parameter) {
            $value = $call->getArgs()[$index]->value ?? $parameter->default;

            if ($value !== null && $parameter->var instanceof Expr\Variable && is_string($parameter->var->name) && $this->isLiteral($value)) {
                $variables[$parameter->var->name] = $this->literal($value);
            }
        }

        $name = $method->name->toLowerString();
        $before = $this->variables;
        $this->variables = $variables;
        $this->entered[$name] = true;

        try {
            return $callback();
        } finally {
            $this->variables = $before;
            unset($this->entered[$name]);
        }
    }

    /**
     * Whether a migration that fails in this try fails as a whole.
     */
    protected function rethrows(Stmt\TryCatch $statement): bool
    {
        foreach ($statement->catches as $catch) {
            $last = $catch->stmts === [] ? null : $catch->stmts[array_key_last($catch->stmts)];

            if ($this->mayReturn($catch) || ! $last instanceof Stmt\Expression || ! $last->expr instanceof Expr\Throw_) {
                return false;
            }
        }

        return true;
    }

    protected function rawStatement(Expr $expr): ?Expr\StaticCall
    {
        return $expr instanceof Expr\StaticCall
            && $this->isFacade($expr->class, 'DB')
            && in_array($this->nameOf($expr), ['statement', 'unprepared'], true) ? $expr : null;
    }

    /**
     * The closure given to a static method that is sure to call it, such as one
     * of the app's own that sets a lock timeout around a change.
     */
    protected function wrappedClosure(Stmt $statement): Expr\Closure|Expr\ArrowFunction|null
    {
        $call = $statement instanceof Stmt\Expression ? $statement->expr : null;

        if (! $call instanceof Expr\StaticCall || ! $call->class instanceof Node\Name || $call->class->isSpecialClassName() || $call->isFirstClassCallable()) {
            return null;
        }

        foreach (array_keys($call->getArgs()) as $index) {
            if ($closure = $this->closure($this->argument($call, $index))) {
                return $this->alwaysCalls($call->class->toString(), $this->nameOf($call), $index) ? $closure : null;
            }
        }

        return null;
    }

    protected function alwaysCalls(string $class, string $method, int $index): bool
    {
        if (in_array($class, ['DB', DB::class], true)) {
            return $method === 'transaction' && $index === 0;
        }

        return $this->wrappers["{$class}::{$method}#{$index}"] ??= $this->readWrapper($class, $method, $index);
    }

    protected function readWrapper(string $class, string $name, int $index): bool
    {
        try {
            $reflection = new ReflectionMethod($class, $name);

            if (! $reflection->isStatic() || ! $reflection->getFileName()) {
                return false;
            }

            $ast = (new NodeTraverser(new NameResolver))->traverse(
                (new ParserFactory)->createForHostVersion()->parse((string) file_get_contents($reflection->getFileName())) ?? [],
            );
        } catch (Throwable) {
            return false;
        }

        /** @var Stmt\ClassMethod|null $method */
        $method = $this->finder->findFirst($ast, fn (Node $node) => $node instanceof Stmt\ClassMethod
            && $node->name->toLowerString() === $name
            && $node->getStartLine() <= $reflection->getEndLine()
            && $node->getEndLine() >= $reflection->getStartLine());

        $parameter = $method->params[$index] ?? null;

        if ($method === null || $parameter === null || $parameter->variadic || ! $parameter->var instanceof Expr\Variable || ! is_string($parameter->var->name)) {
            return false;
        }

        $variable = $parameter->var->name;
        $uses = $this->finder->find($method->stmts ?? [], fn (Node $node) => $node instanceof Expr\Variable && $node->name === $variable);
        $changesTables = $this->finder->findFirst($method->stmts ?? [], fn (Node $node) => $this->schemaCall($node) !== null) !== null;

        return count($uses) === 1 && ! $changesTables && $this->reaches($method->stmts ?? [], $variable);
    }

    /**
     * Whether these statements get to calling the closure in a variable, whatever else happens.
     *
     * @param  array<Stmt>  $statements
     */
    protected function reaches(array $statements, string $variable): bool
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\TryCatch && $this->reaches($statement->stmts, $variable)) {
                return true;
            }

            $expr = $statement instanceof Stmt\Expression || $statement instanceof Stmt\Return_ ? $statement->expr : null;
            $expr = $expr instanceof Expr\Assign ? $expr->expr : $expr;

            if ($expr instanceof Expr\FuncCall && $expr->name instanceof Expr\Variable && $expr->name->name === $variable) {
                return ! $expr->isFirstClassCallable();
            }

            if ($this->mayReturn($statement)) {
                return false;
            }
        }

        return false;
    }

    /**
     * The statements an if runs, when what is known about the tables settles it.
     *
     * @return array<Stmt>|null
     */
    protected function branchTaken(Stmt $statement): ?array
    {
        if (! $statement instanceof Stmt\If_ || $statement->elseifs !== []) {
            return null;
        }

        return match ($this->holds($statement->cond)) {
            true => $statement->stmts,
            false => $statement->else->stmts ?? [],
            null => null,
        };
    }

    /**
     * Whether a Schema::hasTable() or hasColumn() would pass, or null when that can't be told.
     */
    protected function holds(Expr $condition): ?bool
    {
        if ($condition instanceof Expr\BooleanNot) {
            $holds = $this->holds($condition->expr);

            return $holds === null ? null : ! $holds;
        }

        if ($condition instanceof Expr\BinaryOp\BooleanAnd || $condition instanceof Expr\BinaryOp\BooleanOr) {
            $settles = $condition instanceof Expr\BinaryOp\BooleanOr;
            $sides = [$this->holds($condition->left), $this->holds($condition->right)];

            return in_array($settles, $sides, true) ? $settles : (in_array(null, $sides, true) ? null : ! $settles);
        }

        if ($this->isLiteral($condition)) {
            return (bool) $this->literal($condition);
        }

        $call = $this->schemaCall($condition);
        $connection = $call === null ? null : $this->connectionFor($call);

        if ($call === null || $connection === null || ! $this->hasLiteralArguments($call)) {
            return null;
        }

        $arguments = array_map(fn (Node\Arg $argument) => $this->literal($argument->value), $call->getArgs());
        $known = is_string($arguments[0] ?? null) ? $this->tables[$connection][$arguments[0]] ?? null : null;

        if ($known === null) {
            return null;
        }

        if ($this->nameOf($call) === 'hastable') {
            return true;
        }

        if ($this->nameOf($call) !== 'hascolumn' || ! is_string($arguments[1] ?? null)) {
            return null;
        }

        return isset($known['columns'][$arguments[1]]) ? true : ($known['complete'] ? false : null);
    }

    /**
     * DB::getDriverName(), or the same asked of the connection behind Schema or DB.
     */
    protected function isDriverName(Expr $expr): bool
    {
        if ($this->connection === null || ! ($expr instanceof Expr\StaticCall || $expr instanceof Expr\MethodCall) || $this->nameOf($expr) !== 'getdrivername') {
            return false;
        }

        $on = $expr instanceof Expr\MethodCall ? $expr->var : $expr;

        return $on instanceof Expr\StaticCall
            && ($this->isFacade($on->class, 'DB') || $this->isFacade($on->class, 'Schema'))
            && $on->getArgs() === []
            && $this->connection === DB::getDefaultConnection();
    }

    /**
     * What each turn of a loop over a spelled-out list sets.
     *
     * @return list<array<string, mixed>>|null
     *
     * @phpstan-assert-if-true Stmt\Foreach_ $statement
     */
    protected function loopItems(Stmt $statement): ?array
    {
        if (! $statement instanceof Stmt\Foreach_ || $statement->byRef || ! $this->isLiteral($statement->expr)) {
            return null;
        }

        $value = $statement->valueVar instanceof Expr\Variable ? $statement->valueVar->name : null;
        $key = $statement->keyVar instanceof Expr\Variable ? $statement->keyVar->name : null;
        $list = $this->literal($statement->expr);

        if ((! is_string($value) && ! $statement->valueVar instanceof Expr\List_ && ! $statement->valueVar instanceof Expr\Array_) || ($statement->keyVar !== null && ! is_string($key)) || ! is_array($list)) {
            return null;
        }

        $names = $statement->keyVar === null ? [] : [$key];
        $slots = [];

        // foreach ([...] as $name => [$columns, $where])
        if ($statement->valueVar instanceof Expr\List_ || $statement->valueVar instanceof Expr\Array_) {
            foreach ($statement->valueVar->items as $index => $item) {
                if ($item === null || $item->byRef || ! $item->value instanceof Expr\Variable || ! is_string($item->value->name) || ($item->key !== null && ! $this->isLiteral($item->key))) {
                    return null;
                }

                $slots[$item->value->name] = $item->key === null ? $index : $this->literal($item->key);
            }

            foreach ($list as $item) {
                if (! is_array($item) || array_diff($slots, array_keys($item)) !== []) {
                    return null;
                }
            }
        }

        array_push($names, ...($slots === [] ? [$value] : array_keys($slots)));

        $breaks = $this->finder->findFirst($statement->stmts, fn (Node $node) => $node instanceof Stmt\Break_
            || $node instanceof Stmt\Continue_
            || (($node instanceof Expr\Assign || $node instanceof Expr\AssignOp || $node instanceof Expr\AssignRef)
                && $node->var instanceof Expr\Variable
                && in_array($node->var->name, $names, true)));

        if ($breaks !== null) {
            return null;
        }

        return array_map(
            fn ($name, $item) => [...($slots === [] ? [$value => $item] : array_map(fn ($slot) => $item[$slot], $slots)), ...($key === null ? [] : [$key => $name])],
            array_keys($list),
            $list,
        );
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    protected function with(array $variables, Closure $callback): void
    {
        $before = $this->variables;
        $this->variables = [...$before, ...$variables];

        try {
            $callback();
        } finally {
            $this->variables = $before;
        }
    }

    /**
     * A call on the Schema facade, or on the builder Schema::connection() gives.
     */
    protected function schemaCall(Node $node): Expr\StaticCall|Expr\MethodCall|null
    {
        if ($node instanceof Expr\StaticCall) {
            return $this->isFacade($node->class, 'Schema') ? $node : null;
        }

        return $node instanceof Expr\MethodCall && $this->isConnectionCall($node->var) ? $node : null;
    }

    /**
     * @phpstan-assert-if-true Expr\StaticCall $node
     */
    protected function isConnectionCall(Node $node): bool
    {
        return $node instanceof Expr\StaticCall && $this->isFacade($node->class, 'Schema') && $this->nameOf($node) === 'connection';
    }

    protected function isFacade(Node $class, string $name): bool
    {
        return $class instanceof Node\Name && in_array($class->toString(), [$name, 'Illuminate\Support\Facades\\'.$name], true);
    }

    protected function connectionFor(Expr\StaticCall|Expr\MethodCall $call): ?string
    {
        if ($call instanceof Expr\StaticCall) {
            return $this->connection;
        }

        $name = $call->var instanceof Expr\StaticCall ? $this->argument($call->var, 0) : null;

        if ($name === null || ! $this->isLiteral($name)) {
            return null;
        }

        return $this->literal($name) ?? DB::getDefaultConnection();
    }

    /**
     * Something that may or may not touch a table, such as an if or a loop.
     * Every change found in it is one that may not happen.
     */
    protected function suspect(Node $node): void
    {
        (new NodeTraverser(new class(fn (Node $node) => $this->suspectCall($node)) extends NodeVisitorAbstract
        {
            public function __construct(protected Closure $handles)
            {
                //
            }

            public function enterNode(Node $node)
            {
                return ($this->handles)($node) ? NodeVisitor::DONT_TRAVERSE_CHILDREN : null;
            }
        }))->traverse([$node]);
    }

    protected function suspectCall(Node $node): bool
    {
        if ($call = $this->schemaCall($node)) {
            $this->apply($call, $this->connectionFor($call), true);

            return true;
        }

        if (! $node instanceof Expr\MethodCall && ! $node instanceof Expr\StaticCall) {
            return false;
        }

        $name = $this->nameOf($node);

        if (in_array($name, ['statement', 'unprepared', 'affectingstatement', 'exec'], true)) {
            $direct = $node instanceof Expr\StaticCall && $this->isFacade($node->class, 'DB');
            $this->applySql($this->argument($node, 0), $direct ? $this->connection : null, true);

            return true;
        }

        $isOwn = $node instanceof Expr\MethodCall
            ? $node->var instanceof Expr\Variable && $node->var->name === 'this'
            : $node->class instanceof Node\Name && $node->class->isSpecialClassName();

        if ($isOwn && isset($this->methods[$name])) {
            if (! isset($this->entered[$name])) {
                $this->entered[$name] = true;

                foreach ($this->methods[$name]->stmts ?? [] as $statement) {
                    $this->suspect($statement);
                }

                unset($this->entered[$name]);
            }

            return false;
        }

        if ($node instanceof Expr\MethodCall && $name === 'up') {
            $this->forgetAll(null);

            return true;
        }

        // Most likely a schema builder kept in a variable, on a connection nobody named.
        $takesClosure = in_array($name, ['create', 'table'], true) && $this->closure($this->argument($node, 1)) !== null;
        $namesTable = in_array($name, ['drop', 'dropifexists', 'rename', 'dropcolumns'], true)
            && ($table = $this->argument($node, 0)) !== null
            && $this->isLiteral($table)
            && is_string($this->literal($table));

        if ($node instanceof Expr\MethodCall && ($takesClosure || $namesTable)) {
            $this->apply($node, null, true);

            return true;
        }

        return false;
    }

    protected function mayReturn(Node $statement): bool
    {
        $visitor = new class extends NodeVisitorAbstract
        {
            public bool $returns = false;

            public function enterNode(Node $node)
            {
                if ($node instanceof Stmt\Return_) {
                    $this->returns = true;
                }

                return $node instanceof Node\FunctionLike ? NodeVisitor::DONT_TRAVERSE_CHILDREN : null;
            }
        };

        (new NodeTraverser($visitor))->traverse([$statement]);

        return $visitor->returns;
    }

    protected function apply(Expr\StaticCall|Expr\MethodCall $call, ?string $connection, bool $doubtful): void
    {
        $method = $this->nameOf($call);

        if ($method === 'withoutforeignkeyconstraints') {
            $this->follow($this->statementsOf($this->closure($this->argument($call, 0))), $doubtful);

            return;
        }

        if (preg_match('/^(has|get|connection$|default|morphusing|(en|dis)ableforeignkeyconstraints$)/', $method)) {
            return;
        }

        $first = $this->argument($call, 0);
        $table = $first !== null && $this->isLiteral($first) ? $this->literal($first) : null;
        $table = is_string($table) ? $table : null;

        match ($method) {
            'create' => $this->create($call, $connection, $table, $doubtful),
            'table' => $this->change($call, $connection, $table, $doubtful),
            'drop', 'dropifexists' => $table === null ? $this->forgetAll($connection) : $this->forget($connection, $table),
            'rename' => $this->rename($call, $connection, $table, $doubtful),
            'dropcolumns' => $this->dropColumns($call, $connection, $table, $doubtful),
            default => $table === null ? $this->forgetAll($connection) : $this->doubt($connection, $table, $call),
        };
    }

    protected function create(Expr\StaticCall|Expr\MethodCall $call, ?string $connection, ?string $table, bool $doubtful): void
    {
        // A table can't be created twice, so this one is not among those already known.
        if ($table === null) {
            return;
        }

        if ($connection === null) {
            $this->forget(null, $table);

            return;
        }

        if ($doubtful && isset($this->tables[$connection][$table])) {
            $this->doubt($connection, $table, $call);

            return;
        }

        $this->tables[$connection][$table] = ['columns' => [], 'complete' => true];
        $this->replay($call, $connection, $table);
    }

    protected function change(Expr\StaticCall|Expr\MethodCall $call, ?string $connection, ?string $table, bool $doubtful): void
    {
        if ($table === null || $connection === null || $doubtful) {
            $this->doubt($connection, $table, $call);

            return;
        }

        $this->tables[$connection][$table] ??= ['columns' => [], 'complete' => false];
        $this->replay($call, $connection, $table);
    }

    protected function rename(Expr\StaticCall|Expr\MethodCall $call, ?string $connection, ?string $from, bool $doubtful): void
    {
        $argument = $this->argument($call, 1);
        $to = $argument !== null && $this->isLiteral($argument) ? $this->literal($argument) : null;

        if ($from === null || ! is_string($to)) {
            $this->forgetAll($connection);

            return;
        }

        $this->move($connection, $from, $to, $doubtful);
    }

    protected function dropColumns(Expr\StaticCall|Expr\MethodCall $call, ?string $connection, ?string $table, bool $doubtful): void
    {
        if ($table === null || $connection === null || $doubtful || ! $this->hasLiteralArguments($call) || ! isset($this->tables[$connection][$table])) {
            $table === null ? $this->forgetAll($connection) : $this->doubt($connection, $table, $call);

            return;
        }

        [, $columns] = array_map(fn (Node\Arg $argument) => $this->literal($argument->value), $call->getArgs());

        $this->tables[$connection][$table]['columns'] = array_diff_key($this->tables[$connection][$table]['columns'], array_flip((array) $columns));
    }

    protected function move(?string $connection, string $from, string $to, bool $doubtful = false): void
    {
        $moved = $connection === null || $doubtful ? null : $this->tables[$connection][$from] ?? null;

        $this->forget($connection, $from);
        $this->forget($connection, $to);

        if ($moved !== null) {
            $this->tables[$connection][$to] = $moved;
        }
    }

    protected function applySql(?Expr $expr, ?string $connection, bool $doubtful): void
    {
        $sql = $expr === null ? null : $this->sql($expr);

        if ($sql === null) {
            $this->forgetAll($connection);

            return;
        }

        foreach (SchemaSql::statements($sql) as $statement) {
            $this->applySqlStatement($statement, $connection, $doubtful);
        }
    }

    protected function applySqlStatement(string $sql, ?string $connection, bool $doubtful): void
    {
        // Indexes, triggers and the like, and anything that only touches rows.
        if (preg_match('/^(select|with|insert|update|delete|truncate|analyze|vacuum|reindex|comment|grant|revoke|set|lock|begin|commit)\b/i', $sql)
            || preg_match('/^(create|alter|drop)\s+(or\s+replace\s+)?((unique|fulltext|spatial|constraint)\s+)?(index|trigger|function|procedure|extension|view|materialized\s+view|sequence|policy|role|user)\b/i', $sql)) {
            return;
        }

        if ($alter = SchemaSql::alter($sql)) {
            foreach ($alter['clauses'] as $clause) {
                $this->applySqlChange($clause, $connection, $alter['table'], $doubtful);
            }

            return;
        }

        if (preg_match('/^create\s+(?:\w+\s+)*?table\b/i', $sql)) {
            $created = SchemaSql::create($sql);

            if ($created === null) {
                $this->forgetNamed($sql, $connection);
            } elseif ($connection === null || $doubtful || isset($this->tables[$connection][$created['name']])) {
                $this->forget($connection, $created['name']);
            } else {
                $this->tables[$connection][$created['name']] = ['columns' => $created['columns'], 'complete' => $created['complete']];
            }

            return;
        }

        if (preg_match('/\b(alter|create|drop|rename)\s+(?:\w+\s+)*?table\b|^\s*\?|\b(alter|create|drop|rename)\s+\?/i', $sql)) {
            $this->forgetNamed($sql, $connection);
        }
    }

    /**
     * Forgets the tables a statement names, or all of them when it names one only in code.
     */
    protected function forgetNamed(string $sql, ?string $connection): void
    {
        $changes = preg_match_all('/\b(?:alter|create|drop|rename)\s+(?:\w+\s+)*?table\b/i', $sql);
        $found = preg_match_all('/\btable\s+(?:if\s+(?:not\s+)?exists\s+)?(?:only\s+)?((?:[`"\[]?\w+[`"\]]?\.)*[`"\[]?\w+[`"\]]?)(?![\w?])((?:\s*,\s*[\w.`"\[\]]+)*)/i', $sql, $named);

        if ($changes === 0 || $found !== $changes) {
            $this->forgetAll($connection);

            return;
        }

        foreach ($named[1] as $index => $name) {
            foreach (array_filter([$name, ...preg_split('/\s*,\s*/', $named[2][$index]) ?: []]) as $table) {
                $this->forget($connection, SchemaSql::name($table));
            }
        }

        // RENAME TABLE a TO b
        if (preg_match_all('/\bto\s+([\w.`"\[\]]+)/i', $sql, $renamed)) {
            foreach ($renamed[1] as $table) {
                $this->forget($connection, SchemaSql::name($table));
            }
        }
    }

    /**
     * One change of an ALTER TABLE.
     */
    protected function applySqlChange(string $change, ?string $connection, string $table, bool $doubtful): void
    {
        $plain = SchemaSql::withoutQuoted($change);

        if (preg_match('/^((add|drop|validate|alter|rename)\s+(constraint|index|key|unique|primary\s+key|foreign\s+key|check|fulltext|spatial)|(enable|disable|force|no\s+force)\s|set\s*(\s|$)|reset\s*(\s|$)|owner\s+to|(engine|algorithm|lock|auto_increment|comment|row_format)\s*=?|convert\s+to|cluster\s+on|replica\s+identity)/i', $plain)) {
            return;
        }

        if (preg_match('/^rename\s+(?:to|as)\s+(\S+)$/i', $change, $to)) {
            $this->move($connection, $table, SchemaSql::name($to[1]), $doubtful || str_contains($to[1], '?'));

            return;
        }

        $known = $connection === null ? null : $this->tables[$connection][$table] ?? null;

        if ($doubtful || $known === null || null === $columns = $this->changedColumns($known['columns'], $change)) {
            if (str_contains($plain, '?')) {
                $this->forget($connection, $table);
            } else {
                preg_match_all('/\w+/', $change, $words);
                $this->unsettle($connection, $table, $words[0]);
            }

            return;
        }

        $this->tables[$connection][$table]['columns'] = $columns;
    }

    /**
     * @param  array<string, Column>  $columns
     * @return array<string, Column>|null Null when the change can't be followed
     */
    protected function changedColumns(array $columns, string $change): ?array
    {
        if (preg_match('/^drop\s+(?:column\s+)?(?:if\s+exists\s+)?[`"]?(\w+)[`"]?(?:\s+(?:cascade|restrict))?$/i', $change, $parts)) {
            return array_diff_key($columns, [$parts[1] => true]);
        }

        if (preg_match('/^rename\s+(?:column\s+)?[`"]?(\w+)[`"]?\s+to\s+[`"]?(\w+)[`"]?$/i', $change, $parts) && isset($columns[$parts[1]])) {
            $renamed = [...$columns[$parts[1]], 'name' => $parts[2]];

            return [...array_diff_key($columns, [$parts[1] => true]), $parts[2] => $renamed];
        }

        if (preg_match('/^(?:add\s+(?:column\s+)?(?:(if\s+not\s+exists)\s+)?|modify\s+(?:column\s+)?|change\s+(?:column\s+)?[`"]?(\w+)[`"]?\s+)(?!\()(.+)$/is', $change, $parts)) {
            $column = SchemaSql::column($parts[3]);

            if ($column === null || ($parts[1] !== '' && isset($columns[$column['name']]))) {
                return $column === null ? null : $columns;
            }

            return [...array_diff_key($columns, [$parts[2] => true]), $column['name'] => $column];
        }

        if (! preg_match('/^alter\s+(?:column\s+)?[`"]?(\w+)[`"]?\s+(.+)$/is', $change, $parts) || ! isset($columns[$parts[1]])) {
            return null;
        }

        [, $name, $action] = $parts;

        if (preg_match('/^(set|drop)\s+not\s+null$/i', $action, $not)) {
            $columns[$name]['nullable'] = strtolower($not[1]) === 'drop';
        } elseif (preg_match('/^(?:set\s+data\s+)?type\s+([^?]+?)(?:\s+(?:using|collate)\s.*)?$/is', $action, $type)) {
            $columns[$name]['type'] = SchemaSql::type($type[1]);
        } elseif (! preg_match('/^((set|drop)\s+(default|identity|statistics|storage)\b|add\s+generated\b)/i', $action)) {
            return null;
        }

        return $columns;
    }

    /**
     * The SQL with a question mark for every part only running it would fill in.
     */
    protected function sql(Expr $expr): ?string
    {
        if ($expr instanceof Expr\BinaryOp\Concat) {
            return ($this->sql($expr->left) ?? '?').($this->sql($expr->right) ?? '?');
        }

        if ($expr instanceof Node\Scalar\InterpolatedString) {
            return implode('', array_map(
                fn (Node $part) => $part instanceof Node\InterpolatedStringPart ? $part->value : ($part instanceof Expr ? $this->sql($part) : null) ?? '?',
                $expr->parts,
            ));
        }

        if ($this->isLiteral($expr)) {
            return is_string($value = $this->literal($expr)) ? $value : null;
        }

        if (($expr instanceof Expr\MethodCall || $expr instanceof Expr\StaticCall) && $method = $this->ownMethod($expr)) {
            $statement = count($method->stmts ?? []) === 1 ? $method->stmts[0] : null;

            return $statement instanceof Stmt\Return_ && $statement->expr !== null
                ? $this->enter($method, $expr, fn () => $this->sql($statement->expr))
                : null;
        }

        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && $expr->name->toLowerString() === 'sprintf' && ! $expr->isFirstClassCallable()) {
            $arguments = array_map(fn (Node\Arg $argument) => $argument->unpack ? null : $this->sql($argument->value), $expr->getArgs());
            $format = array_shift($arguments);

            // Only plain placeholders are filled in, each by the argument in its place.
            return $format === null || preg_match('/%(?![sd%])/', $format)
                ? null
                : preg_replace_callback('/%([sd%])/', function (array $match) use (&$arguments) {
                    return $match[1] === '%' ? '%' : (array_shift($arguments) ?? '?');
                }, $format);
        }

        return null;
    }

    /**
     * Laravel's own blueprint knows what timestamps() or morphs() add, so the
     * calls are made on a real one that is never built.
     */
    protected function replay(Expr\StaticCall|Expr\MethodCall $call, string $connection, string $table): void
    {
        $closure = $this->closure($this->argument($call, 1));
        $parameter = $closure?->getParams()[0]->var ?? null;

        if (! $parameter instanceof Expr\Variable || ! is_string($parameter->name)) {
            $this->forget($connection, $table);

            return;
        }

        try {
            // Without this the connection has no grammar yet.
            DB::connection($connection)->getSchemaBuilder();
            $blueprint = new Blueprint(DB::connection($connection), $table);
        } catch (Throwable $e) {
            Debug::error($e, "Reading the migrations of the [{$connection}] connection");
            $this->forget($connection, $table);

            return;
        }

        $this->replayStatements($blueprint, $this->statementsOf($closure), $parameter->name, $connection, $table, $this->nameOf($call) === 'create');
    }

    /**
     * @param  array<Stmt>  $statements
     * @return string|null The name the table goes by afterwards
     */
    protected function replayStatements(Blueprint $blueprint, array $statements, string $parameter, string $connection, ?string $table, bool $isNew): ?string
    {
        foreach ($statements as $index => $statement) {
            if ($table === null) {
                return null;
            }

            if ($this->isHarmless($statement, $parameter)) {
                continue;
            }

            if ($this->allHarmless(array_slice($statements, $index), $parameter)) {
                break;
            }

            // Another table changed from inside this one's closure.
            if ($statement instanceof Stmt\Expression && $other = $this->schemaCall($statement->expr)) {
                $this->apply($other, $this->connectionFor($other), false);

                continue;
            }

            $nested = $this->branchTaken($statement) ?? $this->statementsAfterColumn($statement, $parameter);

            if ($nested !== null && ! $this->mayReturn($statement)) {
                $table = $this->replayStatements($blueprint, $nested, $parameter, $connection, $table, $isNew);

                continue;
            }

            if (($items = $this->loopItems($statement)) !== null && ! $this->mayReturn($statement)) {
                foreach ($items as $variables) {
                    $this->with($variables, function () use ($blueprint, $statement, $parameter, $connection, $isNew, &$table) {
                        $table = $this->replayStatements($blueprint, $statement->stmts, $parameter, $connection, $table, $isNew);
                    });
                }

                continue;
            }

            $columns = count($blueprint->getColumns());
            $commands = count($blueprint->getCommands());

            try {
                $this->replayStatement($blueprint, $statement, $parameter);

                $added = array_map(
                    fn (Fluent $column) => $this->column($column, $connection),
                    array_slice($blueprint->getColumns(), $columns),
                );
            } catch (Throwable) {
                $this->suspect($statement);

                // On a new table a helper has only just added what it could change.
                $this->doubt($connection, $table, $statement, $isNew ? null : $parameter);

                if ($this->mayReturn($statement)) {
                    $this->unsettle($connection, $table, null);

                    return $table;
                }

                continue;
            }

            foreach ($added as $column) {
                $this->tables[$connection][$table]['columns'][$column['name']] = $column;
            }

            foreach (array_slice($blueprint->getCommands(), $commands) as $command) {
                $table = $table === null ? null : $this->applyCommand($command, $connection, $table);
            }
        }

        return $table;
    }

    /**
     * What $table->after('name', function ($table) { ... }) adds.
     *
     * @return array<Stmt>|null
     */
    protected function statementsAfterColumn(Stmt $statement, string $parameter): ?array
    {
        $call = $statement instanceof Stmt\Expression ? $statement->expr : null;

        if (! $call instanceof Expr\MethodCall || $this->nameOf($call) !== 'after' || ! $call->var instanceof Expr\Variable || $call->var->name !== $parameter) {
            return null;
        }

        $closure = $this->closure($this->argument($call, 1));
        $inner = $closure?->getParams()[0]->var ?? null;

        return $inner instanceof Expr\Variable && $inner->name === $parameter ? $this->statementsOf($closure) : null;
    }

    /**
     * Whether nothing here changes a column, whichever way its conditions go.
     *
     * @param  array<Stmt>  $statements
     */
    protected function allHarmless(array $statements, string $parameter): bool
    {
        foreach ($statements as $statement) {
            $harmless = $statement instanceof Stmt\If_
                ? collect([$statement, ...$statement->elseifs, $statement->else])->filter()->every(fn (Node $branch) => $this->allHarmless($branch->stmts, $parameter))
                : $this->isHarmless($statement, $parameter) || ($statement instanceof Stmt\Return_ && $statement->expr === null);

            if (! $harmless) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a statement on a blueprint leaves the columns as they are.
     */
    protected function isHarmless(Stmt $statement, string $parameter): bool
    {
        if ($statement instanceof Stmt\Nop) {
            return true;
        }

        $expr = $statement instanceof Stmt\Expression ? $statement->expr : null;

        // $table->engine = 'InnoDB'
        if ($expr instanceof Expr\Assign && $expr->var instanceof Expr\PropertyFetch) {
            return true;
        }

        $method = null;

        while ($expr instanceof Expr\MethodCall) {
            $method = $this->nameOf($expr);
            $expr = $expr->var;
        }

        return $method !== null
            && $expr instanceof Expr\Variable
            && $expr->name === $parameter
            && preg_match('/^(drop)?(index|unique|primary|fulltext|spatialindex|vectorindex|rawindex|foreign)$|^(renameindex|comment|engine|innodb|charset|collation|temporary)$/', $method) === 1;
    }

    protected function replayStatement(Blueprint $blueprint, Stmt $statement, string $parameter): void
    {
        $expr = $statement instanceof Stmt\Expression ? $statement->expr : null;

        $calls = [];

        while ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier) {
            array_unshift($calls, $expr);
            $expr = $expr->var;
        }

        if ($calls === [] || ! $expr instanceof Expr\Variable || $expr->name !== $parameter) {
            throw new RuntimeException('Not a call on the blueprint');
        }

        $method = $calls[0]->name->toString();

        // A macro is the app's code, and build() would run the query.
        if (! method_exists($blueprint, $method) || preg_match('/^(build|tosql|creating|add(?!column$)\w+|(get|set|remove|__)\w+)$/i', $method)) {
            throw new RuntimeException("Not a column: {$method}");
        }

        $target = $blueprint;

        foreach ($calls as $index => $call) {
            $method = $this->nameOf($call);

            if ($index > 0 && ($target === null || $this->isMacro($target, $method))) {
                throw new RuntimeException("Not a column modifier: {$method}");
            }

            $target = $target->{$call->name->toString()}(...$this->arguments($call, $index === 0 || in_array($method, ['nullable', 'change'], true)));
        }
    }

    protected function isMacro(object $target, string $method): bool
    {
        foreach (get_class_methods($target) as $candidate) {
            if (strtolower($candidate) === $method) {
                return false;
            }
        }

        return method_exists($target, 'hasMacro') && $target::hasMacro($method);
    }

    /**
     * @param  bool  $matters  Whether the arguments decide what the column is
     * @return array<int|string, mixed>
     */
    protected function arguments(Expr\MethodCall $call, bool $matters): array
    {
        $arguments = [];

        foreach ($call->getArgs() as $index => $argument) {
            if ($argument->unpack) {
                throw new RuntimeException('Only running this would tell');
            }

            $key = $argument->name?->toString() ?? $index;

            if ($this->isLiteral($argument->value)) {
                $arguments[$key] = $this->literal($argument->value);
            } elseif ($matters && in_array($this->nameOf($call), ['enum', 'set'], true) && in_array($key, [1, 'allowed'], true)) {
                // An enum is a string whatever its values are.
                $arguments[$key] = [];
            } elseif ($matters && $index === 0 || $matters && in_array($this->nameOf($call), ['nullable', 'change', 'addcolumn'], true)) {
                throw new RuntimeException('Only running this would tell');
            } else {
                $arguments[$key] = null;
            }
        }

        return $arguments;
    }

    /**
     * @param  Fluent<string, mixed>  $column
     * @return Column
     */
    protected function column(Fluent $column, string $connection): array
    {
        $grammar = DB::connection($connection)->getSchemaGrammar();
        $name = $column->get('type');

        // For these, MySQL's and MariaDB's grammars ask the server its version, which needs a server.
        $type = $grammar instanceof MySqlGrammar && (in_array($name, ['date', 'year', 'geometry'], true) || ($name === 'uuid' && $grammar instanceof MariaDbGrammar))
            ? ($name === 'geometry' ? $column->get('subtype') ?? $name : $name)
            : (new ReflectionMethod($grammar, 'getType'))->invoke($grammar, $column);
        $isGenerated = array_filter([$column->get('virtualAs'), $column->get('storedAs'), $column->get('virtualAsJson'), $column->get('storedAsJson')]) !== [];

        return [
            'name' => (string) $column->get('name'),
            // Grammars write float(53) and list an enum's values, and databases report neither.
            'type' => (string) preg_replace(['/^float\(\d+\)$/', '/ check \(.*$/s'], ['double', ''], $type),
            'nullable' => (bool) $column->get('nullable') || ($isGenerated && $column->get('nullable') === null),
        ];
    }

    /**
     * @param  Fluent<string, mixed>  $command
     * @return string|null The name the table goes by from here on
     */
    protected function applyCommand(Fluent $command, string $connection, string $table): ?string
    {
        $columns = &$this->tables[$connection][$table]['columns'];

        switch ($command->get('name')) {
            case 'dropColumn':
                foreach ($command->get('columns') as $column) {
                    unset($columns[$column]);
                }

                break;
            case 'renameColumn':
                $renamed = $columns[$command->get('from')] ?? null;
                unset($columns[$command->get('from')], $columns[$command->get('to')]);

                if ($renamed === null) {
                    $this->tables[$connection][$table]['complete'] = false;
                } else {
                    $columns[$command->get('to')] = [...$renamed, 'name' => $command->get('to')];
                }

                break;
            case 'rename':
                $this->move($connection, $table, $command->get('to'));

                return $command->get('to');
            case 'drop':
            case 'dropIfExists':
                $this->forget($connection, $table);

                return null;
        }

        return $table;
    }

    /**
     * Take away what a change that can't be followed may have made untrue.
     *
     * @param  string|null  $blueprint  The variable the change has its blueprint in
     */
    protected function doubt(?string $connection, ?string $table, Node $change, ?string $blueprint = null): void
    {
        if ($change instanceof Expr\StaticCall || $change instanceof Expr\MethodCall) {
            $closure = $this->nameOf($change) === 'table' ? $this->closure($this->argument($change, 1)) : null;
            $parameter = $closure?->getParams()[0]->var->name ?? null;
            $statements = $this->statementsOf($closure);

            if (is_string($parameter) && $this->allHarmless($statements, $parameter)) {
                return;
            }
        }

        $names = array_map(
            fn (Node\Scalar\String_ $string) => $string->value,
            $this->finder->findInstanceOf([$change], Node\Scalar\String_::class),
        );

        // In a loop the name of a column can be in a variable.
        array_walk_recursive($this->variables, function (mixed $value) use (&$names) {
            if (is_string($value)) {
                $names[] = $value;
            }
        });

        foreach ($this->finder->findInstanceOf([$change], Expr\MethodCall::class) as $call) {
            $method = $this->nameOf($call);

            // Only these say which column they change, and only when it is spelled out.
            $isNamed = match (true) {
                $method === 'change' => $this->namesColumn($call),
                in_array($method, ['dropcolumn', 'renamecolumn', 'removecolumn'], true) => $this->hasLiteralArguments($call),
                default => ! preg_match('/^(drop(?!index|unique|primary|foreign|fulltext|spatial)|rename(?!index)|__dynamic)/', $method),
            };

            if (! $isNamed) {
                $names = null;

                break;
            }
        }

        if ($change instanceof Expr\StaticCall && $this->nameOf($change) === 'dropcolumns' && ! $this->hasLiteralArguments($change)) {
            $names = null;
        }

        if ($this->handsOver($change, $blueprint)) {
            $names = null;
        }

        $this->unsettle($connection, $table, $names);
    }

    /**
     * Whether the blueprint goes to code elsewhere, which could do anything to it.
     */
    protected function handsOver(Node $change, ?string $blueprint): bool
    {
        $variables = [$blueprint];

        foreach ($this->finder->find([$change], fn (Node $node) => $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) as $closure) {
            $variables[] = $closure->params[0]->var->name ?? null;
        }

        return $this->finder->findFirst([$change], fn (Node $node) => $node instanceof Node\Arg
            && $node->value instanceof Expr\Variable
            && in_array($node->value->name, array_filter($variables, is_string(...)), true)) !== null;
    }

    protected function namesColumn(Expr\MethodCall $change): bool
    {
        $call = $change;

        while ($call->var instanceof Expr\MethodCall) {
            $call = $call->var;
        }

        $column = $this->argument($call, 0);

        return $column !== null && $this->isLiteral($column);
    }

    protected function hasLiteralArguments(Expr\StaticCall|Expr\MethodCall|Expr\FuncCall $call): bool
    {
        foreach ($call->getArgs() as $argument) {
            if ($argument->unpack || ! $this->isLiteral($argument->value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  string|null  $table  Null when it could be any of them
     * @param  list<string>|null  $columns  Null when it could be any of them
     */
    protected function unsettle(?string $connection, ?string $table, ?array $columns): void
    {
        foreach ($this->tables as $name => $tables) {
            if ($connection !== null && $name !== $connection) {
                continue;
            }

            foreach ($tables as $key => $known) {
                if ($table !== null && $key !== $table) {
                    continue;
                }

                $this->tables[$name][$key] = [
                    'columns' => $columns === null ? [] : array_diff_key($known['columns'], array_flip($columns)),
                    'complete' => false,
                ];
            }
        }
    }

    protected function forget(?string $connection, string $table): void
    {
        foreach (array_keys($this->tables) as $name) {
            if ($connection === null || $name === $connection) {
                unset($this->tables[$name][$table]);
            }
        }
    }

    protected function forgetAll(?string $connection): void
    {
        if ($connection === null) {
            $this->tables = [];
        } else {
            unset($this->tables[$connection]);
        }
    }

    protected function closure(?Expr $expr): Expr\Closure|Expr\ArrowFunction|null
    {
        return $expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction ? $expr : null;
    }

    /**
     * @return array<Stmt>
     */
    protected function statementsOf(Expr\Closure|Expr\ArrowFunction|null $closure): array
    {
        return match (true) {
            $closure === null => [],
            $closure instanceof Expr\ArrowFunction => [new Stmt\Expression($closure->expr)],
            default => $closure->stmts,
        };
    }

    protected function argument(Expr\StaticCall|Expr\MethodCall $call, int $index): ?Expr
    {
        $argument = $call->isFirstClassCallable() ? null : $call->getArgs()[$index] ?? null;

        return $argument === null || $argument->unpack || $argument->name !== null ? null : $argument->value;
    }

    protected function nameOf(Expr\StaticCall|Expr\MethodCall $call): string
    {
        return $call->name instanceof Node\Identifier ? $call->name->toLowerString() : '__dynamic';
    }

    protected function isLiteral(Expr $expr): bool
    {
        try {
            $this->literal($expr);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    protected function literal(Expr $expr): mixed
    {
        return $this->evaluator->evaluateSilently($expr);
    }
}
