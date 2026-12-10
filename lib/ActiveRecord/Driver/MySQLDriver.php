<?php

namespace ICanBoogie\ActiveRecord\Driver;

use ICanBoogie\ActiveRecord\Schema;
use PDO;

use function array_map;
use function implode;
use function in_array;

/**
 * Connection driver for MySQL.
 */
final class MySQLDriver extends BasicDriver
{
    /**
     * @inheritDoc
     */
    public function render_create_table(string $table_name, Schema $schema): string
    {
        return new TableRendererForMySQL($this->connection->table_name_prefix, $this->connection->collate)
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
        return $this->connection->query('SHOW TABLES')->all(PDO::FETCH_COLUMN);
    }

    /**
     * @inheritdoc
     */
    public function drop_tables(string ...$table_names): void
    {
        if (!$table_names) {
            return;
        }

        $connection = $this->connection;
        $quoted = implode(', ', array_map($this->quote_identifier(...), $table_names));
        $connection->exec('SET FOREIGN_KEY_CHECKS = 0');

        try {
            $connection->exec("DROP TABLE IF EXISTS $quoted");
        } finally {
            $connection->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * @inheritdoc
     */
    public function optimize(): void
    {
        $tables = $this->list_tables();

        if ($tables) {
            $this->connection->exec('OPTIMIZE TABLE ' . implode(', ', $tables));
        }
    }
}
