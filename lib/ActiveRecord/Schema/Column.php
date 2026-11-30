<?php

namespace ICanBoogie\ActiveRecord\Schema;

use ReflectionClass;

/**
 * Base for columns.
 *
 * A column instance is a data object, its properties are public. A custom column extends one of the
 * columns, such as {@see Character}, and configures it.
 */
abstract readonly class Column implements SchemaAttribute
{
    /**
     * Restores a column exported with `var_export()`, which is how configs are cached.
     *
     * The constructor is not called, because its parameters are specific to each column class.
     *
     * @param array<string, mixed> $an_array
     */
    final public static function __set_state(array $an_array): static
    {
        $column = new ReflectionClass(static::class)->newInstanceWithoutConstructor();

        foreach ($an_array as $property => $value) {
            $column->$property = $value;
        }

        return $column;
    }

    /**
     * @param bool $null
     *     Whether values can be nullable.
     *     Values are not nullable by default.
     * @param bool $unique
     *     Whether values must be unique.
     *     Values are not unique by default.
     * @param non-empty-string|null $collate
     *     A collation identifier.
     *
     * @see https://dev.mysql.com/doc/refman/8.0/en/adding-collation.html
     */
    public function __construct(
        public bool $null = false,
        public ?string $default = null,
        public bool $unique = false,
        public ?string $collate = null,
    ) {
    }
}
