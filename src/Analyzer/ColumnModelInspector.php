<?php

namespace Laravel\Surveyor\Analyzer;

use ArrayAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelInspector;
use Illuminate\Support\Collection;
use Laravel\Surveyor\Debug\Debug;
use Throwable;

/**
 * Laravel's own inspector asks the database for the columns, and gives up on
 * the whole model when it can't. This one is told what they are.
 */
class ColumnModelInspector extends ModelInspector
{
    /** @var list<array{name: string, type: string, nullable: bool}> */
    protected array $columns = [];

    /**
     * @param  class-string<Model>  $model
     * @param  list<array{name: string, type: string, nullable: bool}>  $columns
     * @return array<string, mixed>|ArrayAccess<string, mixed>
     */
    public function inspectWithColumns(string $model, array $columns): array|ArrayAccess
    {
        $this->columns = $columns;

        return $this->inspect($model);
    }

    protected function getAttributes($model)
    {
        return (new Collection($this->columns))
            ->map(fn (array $column) => [
                'name' => $column['name'],
                'type' => $column['type'],
                'nullable' => $column['nullable'],
                'hidden' => $this->attributeIsHidden($column['name'], $model),
                'appended' => null,
                'cast' => $this->getCastType($column['name'], $model),
            ])
            ->merge($this->getVirtualAttributes($model, $this->columns));
    }

    protected function getRelations($model)
    {
        try {
            return parent::getRelations($model);
        } catch (Throwable $e) {
            // A relation method that runs a query must not cost the model its attributes.
            Debug::error($e, 'Reading the relations of a model');

            return new Collection;
        }
    }
}
