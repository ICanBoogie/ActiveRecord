<?php

namespace ICanBoogie\ActiveRecord\Driver;

use ICanBoogie\ActiveRecord\Schema;
use ICanBoogie\ActiveRecord\Schema\Column;
use ICanBoogie\ActiveRecord\Schema\Integer;
use ICanBoogie\ActiveRecord\Schema\Serial;

use function str_replace;

/**
 * @link https://www.sqlite.org/lang_createtable.html
 */
final class TableRendererForMySQL extends TableRenderer
{
    use RenderCreateIndexForMySQL;
    use RenderTableConstraintsForMySQL;

    /**
     * @param string $table_name_prefix
     *     The prefix defined by the connection, used to name the tables referenced by foreign keys.
     * @param string $collate
     *     The collate of the tables, which also determines their charset.
     */
    public function __construct(
        string $table_name_prefix = '',
        private readonly string $collate = 'utf8mb4_unicode_ci',
    ) {
        parent::__construct($table_name_prefix);
    }

    protected function render_column_defs(Schema $schema): array
    {
        $render = [];

        foreach ($schema->columns as $name => $column) {
            $type = $this->render_type_name($column);
            $constraint = $this->render_column_constraint($column, $this->needs_unique_constraint($schema, $name));

            $render[] = "$name $type $constraint" . $this->render_column_comment($schema, $name);
        }

        return $render;
    }

    /**
     * @param non-empty-string $name
     */
    private function render_column_comment(Schema $schema, string $name): string
    {
        return isset($schema->comments[$name])
            ? " COMMENT " . $this->quote_string($schema->comments[$name])
            : '';
    }

    protected function render_type_name(Column $column): string
    {
        return match (true) {
            // MySQL reads `INTEGER(n)` as a display width, only the name of the type sets its size.
            $column instanceof Integer => match ($column->size) {
                Integer::SIZE_TINY => "TINYINT",
                Integer::SIZE_SMALL => "SMALLINT",
                Integer::SIZE_MEDIUM => "MEDIUMINT",
                Integer::SIZE_REGULAR => "INT",
                Integer::SIZE_BIG => "BIGINT",
            },

            default => parent::render_type_name($column)
        };
    }

    private function render_column_constraint(Column $column, bool $unique): string
    {
        $constraint = '';

        if ($column instanceof Integer) {
            $constraint .= $column->unsigned ? " UNSIGNED" : '';
        }

        $constraint .= $column->null ? " NULL" : " NOT NULL";

        if ($column instanceof Serial) {
            $constraint .= " AUTO_INCREMENT";
        }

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
     * MySQL also treats backslashes as escape characters in string literals.
     */
    protected function quote_string(string $string): string
    {
        return parent::quote_string(str_replace('\\', '\\\\', $string));
    }

    protected function render_table_options(): array
    {
        $options = [];
        $options[] = "COLLATE $this->collate";

        return $options;
    }
}
