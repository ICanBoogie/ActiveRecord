<?php

namespace ICanBoogie\ActiveRecord\Driver;

use ICanBoogie\ActiveRecord\Schema;
use ICanBoogie\ActiveRecord\Schema\Binary;
use ICanBoogie\ActiveRecord\Schema\Blob;
use ICanBoogie\ActiveRecord\Schema\Column;
use ICanBoogie\ActiveRecord\Schema\DateTime;
use ICanBoogie\ActiveRecord\Schema\Integer;
use ICanBoogie\ActiveRecord\Schema\Serial;
use ICanBoogie\ActiveRecord\Schema\Text;
use InvalidArgumentException;

use function implode;

/**
 * @link https://www.sqlite.org/lang_createtable.html
 */
final class TableRendererForPostgreSQL extends TableRenderer
{
    use RenderCreateIndexForMySQL;
    use RenderTableConstraintsForMySQL;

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
        return match (true) {
            // Before `Integer`, which it extends.
            $column instanceof Serial => match ($column->size) {
                Integer::SIZE_SMALL => "SMALLSERIAL",
                Integer::SIZE_REGULAR => "SERIAL",
                Integer::SIZE_BIG => "BIGSERIAL",
                default => throw new InvalidArgumentException(
                    "Serial size {$column->size} is not supported by PostgreSQL"
                )
            },
            $column instanceof Integer => match ($column->size) {
                Integer::SIZE_SMALL => "SMALLINT",
                Integer::SIZE_REGULAR => "INTEGER",
                Integer::SIZE_BIG => "BIGINT",
                default => throw new InvalidArgumentException(
                    "Integer size {$column->size} is not supported by PostgreSQL"
                )
            },

            // https://www.postgresql.org/docs/current/datatype-bit.html
            $column instanceof Binary => $column->fixed
                ? "BIT($column->size)"
                : "BIT VARYING($column->size)",

            // https://www.postgresql.org/docs/current/datatype-character.html
            $column instanceof Text => "TEXT",
            // https://www.postgresql.org/docs/current/datatype-binary.html
            $column instanceof Blob => "BYTEA",

            // https://www.postgresql.org/docs/current/datatype-datetime.html
            $column instanceof DateTime => "TIMESTAMP",

            default => parent::render_type_name($column)
        };
    }

    private function render_column_constraint(Column $column, bool $unique): string
    {
        $constraint = '';

        // PostgreSQL doesn't have unsigned integers.

        $constraint .= $column->null ? " NULL" : " NOT NULL";
        $constraint .= $column->default !== null ? " DEFAULT " . $this->render_default($column) : '';
        $constraint .= $unique ? " UNIQUE" : '';
        $constraint .= $column->collate ? " COLLATE $column->collate" : '';

        // foreign-key-clause goes here

        return ltrim($constraint);
    }

    protected function render_default(Column $column): string
    {
        $default = parent::render_default($column);

        return $this->is_current_keyword($default) ? "($default)" : $default;
    }

    /**
     * PostgreSQL doesn't comment columns in their definition.
     *
     * @link https://www.postgresql.org/docs/current/sql-comment.html
     */
    protected function render_comments(Schema $schema, string $prefixed_table_name): string
    {
        $statements = [];

        foreach ($schema->comments as $name => $comment) {
            $statements[] = "COMMENT ON COLUMN $prefixed_table_name.$name IS " . $this->quote_string($comment) . ";";
        }

        return implode("\n", $statements);
    }

    /**
     * PostgreSQL index names are schema-global and share the namespace with tables, views, and
     * sequences, so generated names are scoped to the table.
     */
    protected function scope_index_names(): bool
    {
        return true;
    }

    protected function render_table_options(): array
    {
        return [];
    }
}
