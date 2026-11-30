<?php

namespace ICanBoogie\ActiveRecord\Driver;

use ICanBoogie\ActiveRecord\Schema;
use ICanBoogie\ActiveRecord\Schema\BelongsTo;
use ICanBoogie\ActiveRecord\Schema\Column;
use ICanBoogie\ActiveRecord\Schema\Integer;
use ICanBoogie\ActiveRecord\Schema\Serial;

use function array_push;
use function implode;
use function is_array;

/**
 * @link https://www.sqlite.org/lang_createtable.html
 */
final class TableRendererForSQLite extends TableRenderer
{
    use RenderCreateIndexForMySQL;

    protected function render_column_defs(Schema $schema): array
    {
        $render = [];

        foreach ($schema->columns as $name => $column) {
            $type = $this->render_type_name($column);
            $constraint = $this->render_column_constraint($column, $this->needs_unique_constraint($schema, $name));

            $render[] = "$name $type $constraint";
        }

        return $render;
    }

    protected function render_type_name(Column $column): string
    {
        return match ($column::class) {
            Serial::class, BelongsTo::class => "INTEGER", // SQLite doesn't like sizes on SERIAL
            Integer::class => "INTEGER($column->size)",

            default => parent::render_type_name($column)
        };
    }

    private function render_column_constraint(Column $column, bool $unique): string
    {
        $constraint = '';

        //
        // AUTOINCREMENT can only be used with PRIMARY KEY,
        // but there can be only one PRIMARY KEY,
        // careful with table-constraint.
        //
        if ($column instanceof Serial) {
            $constraint .= " PRIMARY KEY AUTOINCREMENT";
        }

        $constraint .= $column->null ? " NULL" : " NOT NULL";
        $constraint .= $column->default !== null ? " DEFAULT " . $this->render_default($column) : '';
        $constraint .= $unique ? " UNIQUE" : '';
        $constraint .= $column->collate ? " COLLATE $column->collate" : '';

        // foreign-key-clause goes here

        return ltrim($constraint);
    }

    protected function render_table_constraints(Schema $schema): array
    {
        $constraints = [];

        //
        // PRIMARY KEY
        //
        $primary = $schema->primary;

        if (is_array($primary)) {
            $primary = implode(', ', $primary);
            $constraints[] = "PRIMARY KEY ($primary)";
        } elseif (is_string($primary) && !$schema->columns[$primary] instanceof Serial) {
            $constraints[] = "PRIMARY KEY ($primary)";
        }

        //
        // UNIQUE
        //
        foreach ($schema->indexes as $index) {
            if (!$index->unique || $index->name) {
                continue;
            }

            $indexed_columns = is_array($index->columns)
                ? implode(', ', $index->columns)
                : $index->columns;
            $constraints[] = "UNIQUE ($indexed_columns)";
        }

        //
        // FOREIGN KEY
        //
        array_push($constraints, ...$this->render_foreign_keys($schema));

        return $constraints;
    }

    protected function render_table_options(): array
    {
        return [];
    }
}
