<?php

namespace ICanBoogie\ActiveRecord;

use Throwable;

/**
 * Connection driver interface.
 */
interface Driver
{
    /**
     * Quotes a string, or an array of strings.
     */
    public function quote_string(string $string): string;

    /**
     * Quotes an identifier, or an array of identifiers.
     */
    public function quote_identifier(string $identifier): string;

    /**
     * Casts a value into a database compatible representation.
     *
     * @param string|null $type One of `SchemaColumn::TYPE_*`.
     */
    public function cast_value(mixed $value, ?string $type = null): int|string|null;

    /**
     * Creates a table given a schema.
     *
     * @throws Throwable
     */
    public function create_table(string $table_name, Schema $schema): void;

    /**
     * Renders the statements that {@see create_table()} executes, without executing them.
     *
     * @param string $table_name The name of the table, including the prefix of the connection.
     */
    public function render_create_table(string $table_name, Schema $schema): string;

    /**
     * Checks if a specified table exists in the database.
     *
     * @param string $table_name The name of the table, including the prefix of the connection.
     */
    public function table_exists(string $table_name): bool;

    /**
     * Lists the tables of the database.
     *
     * @return list<string>
     *     The names of the tables, including any prefix.
     */
    public function list_tables(): array;

    /**
     * Drops the specified tables, ignoring foreign key constraints.
     *
     * @param string ...$table_names
     *     The names of the tables, including any prefix.
     *
     * @throws Throwable
     */
    public function drop_tables(string ...$table_names): void;

    /**
     * Optimizes the tables of the database.
     */
    public function optimize(): void;
}
