<?php

namespace ICanBoogie\ActiveRecord;

use PDOException;
use RuntimeException;

use function array_pad;
use function is_string;
use function json_encode;
use function sprintf;
use function str_starts_with;

/**
 * Exception thrown in an attempt to execute a statement that is not valid.
 */
class StatementNotValid extends RuntimeException implements Exception
{
    /**
     * Creates a {@see UniqueConstraintViolation} when `$original` represents a unique or primary key
     * constraint violation, or a {@see StatementNotValid} otherwise.
     *
     * @param array<mixed> $args
     */
    public static function from(string $statement, PDOException $original, array $args = []): self
    {
        if (self::is_unique_constraint_violation($original)) {
            return new UniqueConstraintViolation($statement, $args, $original);
        }

        return new self($statement, $args, $original);
    }

    private static function is_unique_constraint_violation(PDOException $e): bool
    {
        $error_info = $e->errorInfo;

        if (!$error_info) {
            return false;
        }

        $sqlstate = $error_info[0] ?? null;
        $driver_code = $error_info[1] ?? null;
        $message = $error_info[2] ?? '';

        // PostgreSQL: 23505 (unique_violation)
        if ($sqlstate === '23505') {
            return true;
        }

        if ($sqlstate !== '23000') {
            return false;
        }

        // MySQL: 1062 (ER_DUP_ENTRY), 1022 (ER_DUP_KEY)
        if ($driver_code === 1062 || $driver_code === 1022) {
            return true;
        }

        // SQLite: 2067 (SQLITE_CONSTRAINT_UNIQUE), 1555 (SQLITE_CONSTRAINT_PRIMARYKEY),
        // or 19 (SQLITE_CONSTRAINT) with a unique/primary key failure message.
        if ($driver_code === 2067 || $driver_code === 1555) {
            return true;
        }

        return is_string($message) && (
            str_starts_with($message, 'UNIQUE constraint failed:')
            || str_starts_with($message, 'PRIMARY KEY constraint failed')
        );
    }

    /**
     * @param array<mixed> $args
     */
    public function __construct(
        public readonly string $statement,
        public readonly array $args = [],
        public readonly ?PDOException $original = null
    ) {
        parent::__construct($this->format_message($statement, $args, $original));
    }

    /**
     * @param array<mixed> $args
     */
    private function format_message(string $statement, array $args, ?PDOException $original = null): string
    {
        $message = '';

        if ($original) {
            /** @var string[] $er */
            $er = array_pad($original->errorInfo ?? [], 3, '');

            $message = sprintf('%s(%s) %s — ', $er[0], $er[1], $er[2]);
        }

        $message .= "`$statement`";

        if (count($args)) {
            $message .= " " . json_encode($args);
        }

        return $message;
    }
}
