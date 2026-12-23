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

    /** @var array<string, string|null> */
    protected static array $hashes = [];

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
     * A hash of the table's columns, or null when the database can't be asked.
     *
     * @param  array{connection: string|null, name: string}  $table
     */
    public static function hash(array $table): ?string
    {
        $connection = $table['connection'] ?? DB::getDefaultConnection();

        // Asking a database that isn't there again only waits for it again.
        if (isset(static::$unreachable[$connection])) {
            return null;
        }

        $key = $connection.'.'.$table['name'];

        if (array_key_exists($key, static::$hashes)) {
            return static::$hashes[$key];
        }

        try {
            $columns = DB::connection($connection)->getSchemaBuilder()->getColumns($table['name']);
        } catch (Throwable $e) {
            static::$unreachable[$connection] = $e;

            return null;
        }

        return static::$hashes[$key] = hash('xxh128', serialize($columns));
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
        static::$hashes = [];
    }
}
