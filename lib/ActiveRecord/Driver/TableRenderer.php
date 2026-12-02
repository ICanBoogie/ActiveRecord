<?php

namespace ICanBoogie\ActiveRecord\Driver;

use ICanBoogie\ActiveRecord\Schema;
use ICanBoogie\ActiveRecord\Schema\Binary;
use ICanBoogie\ActiveRecord\Schema\Blob;
use ICanBoogie\ActiveRecord\Schema\Boolean;
use ICanBoogie\ActiveRecord\Schema\Character;
use ICanBoogie\ActiveRecord\Schema\Column;
use ICanBoogie\ActiveRecord\Schema\Date;
use ICanBoogie\ActiveRecord\Schema\DateTime;
use ICanBoogie\ActiveRecord\Schema\Decimal;
use ICanBoogie\ActiveRecord\Schema\Integer;
use ICanBoogie\ActiveRecord\Schema\Text;
use ICanBoogie\ActiveRecord\Schema\Time;
use ICanBoogie\ActiveRecord\Schema\Timestamp;
use RuntimeException;

use function array_filter;
use function implode;
use function in_array;
use function is_numeric;
use function str_replace;

abstract class TableRenderer
{
    /**
     * @param string $table_name_prefix
     *     The prefix defined by the connection, used to name the tables referenced by foreign keys.
     */
    public function __construct(
        protected readonly string $table_name_prefix = '',
    ) {
    }

    public function render(Schema $schema, string $prefixed_table_name): string
    {
        $column_defs = implode(",\n", $this->render_column_defs($schema));
        $table_constraints = implode(",\n", $this->render_table_constraints($schema));
        $sep1 = $table_constraints ? ",\n\n" : "\n";
        $sep2 = $table_constraints ? "\n" : '';
        $table_options = implode(" ", $this->render_table_options());
        $sep3 = $table_options ? " " : "";
        $statements = implode("\n\n", array_filter([
            $this->render_create_index($schema, $prefixed_table_name),
            $this->render_comments($schema, $prefixed_table_name),
        ]));
        $sep4 = $statements ? "\n\n" : '';

        return <<<SQL
        CREATE TABLE $prefixed_table_name (
        $column_defs$sep1$table_constraints$sep2)$sep3$table_options;$sep4$statements
        SQL;
    }

    /**
     * Renders the statements that follow the table creation to comment its columns.
     *
     * The default implementation renders nothing: engines that comment columns in the column definition
     * don't need it, and engines that can't comment columns ignore the comments.
     */
    protected function render_comments(Schema $schema, string $prefixed_table_name): string
    {
        return '';
    }

    /**
     * @return non-empty-string[]
     */
    abstract protected function render_column_defs(Schema $schema): array;

    /**
     * @return non-empty-string[]
     */
    abstract protected function render_table_constraints(Schema $schema): array;

    /**
     * @param Schema $schema
     */
    abstract protected function render_create_index(Schema $schema, string $prefixed_table_name): string;

    /**
     * @return non-empty-string[]
     */
    abstract protected function render_table_options(): array;

    /**
     * Whether a column needs a `UNIQUE` constraint of its own. A column that makes the whole primary
     * key is unique already, the constraint would only add a redundant index.
     *
     * @param non-empty-string $name
     */
    protected function needs_unique_constraint(Schema $schema, string $name): bool
    {
        return $schema->columns[$name]->unique && $schema->primary !== $name;
    }

    /**
     * Renders the `FOREIGN KEY` table constraints.
     *
     * @return non-empty-string[]
     */
    protected function render_foreign_keys(Schema $schema): array
    {
        $constraints = [];

        foreach ($schema->foreign_keys as $foreign_key) {
            $table = $this->table_name_prefix . $foreign_key->table;

            $constraints[] = "FOREIGN KEY ($foreign_key->column)"
                . " REFERENCES $table ($foreign_key->references)"
                . " ON DELETE {$foreign_key->on_delete->value}";
        }

        return $constraints;
    }

    protected function render_type_name(Column $column): string
    {
        return match (true) {
            $column instanceof Boolean => 'BOOLEAN',

            $column instanceof Decimal => $column->approximate
                ? "FLOAT($column->precision)"
                : "DECIMAL($column->precision, $column->scale)",

            $column instanceof Character => $column->fixed
                ? "CHAR($column->size)"
                : "VARCHAR($column->size)",
            $column instanceof Binary => $column->fixed
                ? "BINARY($column->size)"
                : "VARBINARY($column->size)",
            $column instanceof Text => $column->size === Text::SIZE_REGULAR
                ? "TEXT"
                : "{$column->size}TEXT",
            $column instanceof Blob => $column->size === Blob::SIZE_REGULAR
                ? "BLOB"
                : "{$column->size}BLOB",

            $column instanceof DateTime => "DATETIME",
            $column instanceof Timestamp => "TIMESTAMP",
            $column instanceof Date => "DATE",
            $column instanceof Time => "TIME",

            default => throw new RuntimeException("Don't know what to do with " . $column::class)
        };
    }

    /**
     * Renders the default value of a column.
     *
     * `CURRENT_*` keywords, numeric values of numeric columns, and `TRUE`/`FALSE` of boolean
     * columns are rendered as is, any other value is rendered as a string literal.
     */
    protected function render_default(Column $column): string
    {
        $default = $column->default;

        assert($default !== null);

        if ($this->is_current_keyword($default)) {
            return $default;
        }

        if (($column instanceof Integer || $column instanceof Decimal) && is_numeric($default)) {
            return $default;
        }

        if ($column instanceof Boolean) {
            return $default;
        }

        return $this->quote_string($default);
    }

    /**
     * Whether the default value is one of `CURRENT_TIMESTAMP`, `CURRENT_DATE`, or `CURRENT_TIME`.
     */
    protected function is_current_keyword(string $default): bool
    {
        return in_array($default, [ DateTime::CURRENT_TIMESTAMP, Date::CURRENT_DATE, Time::CURRENT_TIME ], true);
    }

    /**
     * Quotes a string as an SQL string literal.
     */
    protected function quote_string(string $string): string
    {
        return "'" . str_replace("'", "''", $string) . "'";
    }
}
