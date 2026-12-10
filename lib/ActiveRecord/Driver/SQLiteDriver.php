<?php

namespace ICanBoogie\ActiveRecord\Driver;

use ICanBoogie\ActiveRecord\Schema;
use PDO;

/**
 * Connection driver for SQLite.
 */
final class SQLiteDriver extends BasicDriver
{
    /**
     * @inheritDoc
     */
    public function render_create_table(string $table_name, Schema $schema): string
    {
        return new TableRendererForSQLite($this->connection->table_name_prefix)
            ->render($schema, $table_name);
    }

    /**
     * @inheritdoc
     */
    public function table_exists(string $table_name): bool
    {
        $tables = $this->connection
            ->query('SELECT name FROM sqlite_master WHERE type = "table" AND name = ?', [ $table_name ])
            ->all(PDO::FETCH_COLUMN);

        return count($tables) > 0;
    }

    /**
     * @inheritdoc
     */
    public function list_tables(): array
    {
        /** @var list<string> */
        return $this->connection
            ->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")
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

        $connection = $this->connection;
        $connection->exec('PRAGMA foreign_keys = OFF');

        try {
            foreach ($table_names as $table_name) {
                $connection->exec('DROP TABLE IF EXISTS ' . $this->quote_identifier($table_name));
            }
        } finally {
            $connection->exec('PRAGMA foreign_keys = ON');
        }
    }

    /**
     * @inheritdoc
     */
    public function optimize(): void
    {
        $this->connection->exec('VACUUM');
    }
}
