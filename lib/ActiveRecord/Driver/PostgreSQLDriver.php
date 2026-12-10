<?php

namespace ICanBoogie\ActiveRecord\Driver;

use ICanBoogie\ActiveRecord\Schema;
use PDO;

use function array_map;
use function implode;
use function in_array;

/**
 * Connection driver for PostgreSQL.
 */
final class PostgreSQLDriver extends BasicDriver
{
    /**
     * @inheritDoc
     */
    public function quote_identifier(string $identifier): string
    {
        return "\"$identifier\"";
    }

    /**
     * @inheritDoc
     */
    public function cast_value(mixed $value, ?string $type = null): int|string|null
    {
        if ($value === false) {
            return 'false';
        }

        if ($value === true) {
            return 'true';
        }

        return parent::cast_value($value, $type);
    }

    /**
     * @inheritDoc
     */
    public function render_create_table(string $table_name, Schema $schema): string
    {
        return new TableRendererForPostgreSQL($this->connection->table_name_prefix)
            ->render($schema, $table_name);
    }

    /**
     * @inheritdoc
     */
    public function table_exists(string $table_name): bool
    {
        return in_array($table_name, $this->list_tables(), true);
    }

    /**
     * @inheritdoc
     */
    public function list_tables(): array
    {
        /** @var list<string> */
        return $this->connection
            ->query('SELECT tablename FROM pg_tables WHERE schemaname = current_schema()')
            ->all(PDO::FETCH_COLUMN);
    }

    /**
     * @inheritdoc
     */
    public function drop_tables(string ...$table_names): void
    {
        if (!$table_names) {
            return;
        }

        $quoted = implode(', ', array_map($this->quote_identifier(...), $table_names));
        $this->connection->exec("DROP TABLE IF EXISTS $quoted CASCADE");
    }

    /**
     * @inheritdoc
     */
    public function optimize(): void
    {
        $this->connection->exec('VACUUM ANALYZE');
    }
}
