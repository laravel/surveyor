<?php

namespace Laravel\Surveyor\Analyzer;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The columns behind a model. They change without its file changing, so a
 * stored analysis has to remember which ones it saw.
 */
class ModelTable
{
    /** @var array<string, Throwable> */
    protected static array $unreachable = [];

    /** @var array<string, list<array{name: string, type: string, nullable: bool}>> */
    protected static array $columns = [];

    /**
     * @param  class-string<Model>  $model
     * @return array{connection: string|null, name: string}
     */
    public static function of(string $model): array
    {
        $instance = app()->make($model);

        return ['connection' => $instance->getConnectionName(), 'name' => $instance->getTable()];
    }

    /**
     * The table's columns, or null when the database can't be asked.
     *
     * @param  array{connection: string|null, name: string}  $table
     * @return list<array{name: string, type: string, nullable: bool}>|null
     */
    public static function columns(array $table): ?array
    {
        $connection = $table['connection'] ?? DB::getDefaultConnection();

        // Asking a database that isn't there again only waits for it again.
        if (isset(static::$unreachable[$connection])) {
            return null;
        }

        $key = $connection.'.'.$table['name'];

        if (array_key_exists($key, static::$columns)) {
            return static::$columns[$key];
        }

        try {
            return static::$columns[$key] = DB::connection($connection)->getSchemaBuilder()->getColumns($table['name']);
        } catch (Throwable $e) {
            static::$unreachable[$connection] = $e;

            return null;
        }
    }

    /**
     * The best there is to know about the table: its real columns or, without
     * those, the ones its migrations describe.
     *
     * @param  array{connection: string|null, name: string}  $table
     * @return array{columns: list<array{name: string, type: string, nullable: bool}>, complete: bool}
     */
    public static function describe(array $table): array
    {
        $columns = static::columns($table) ?? [];

        return $columns === []
            ? MigrationSchema::table($table) ?? ['columns' => [], 'complete' => false]
            : ['columns' => $columns, 'complete' => true];
    }

    /**
     * A hash of the table's columns, or null when the database can't be asked.
     *
     * @param  array{connection: string|null, name: string}  $table
     */
    public static function hash(array $table): ?string
    {
        $columns = static::columns($table);

        return $columns === null ? null : hash('xxh128', serialize($columns));
    }

    /**
     * Why each connection that couldn't be reached failed.
     *
     * @return array<string, Throwable>
     */
    public static function unreachable(): array
    {
        return static::$unreachable;
    }

    public static function flush(): void
    {
        static::$unreachable = [];
        static::$columns = [];
        MigrationSchema::flush();
    }
}
