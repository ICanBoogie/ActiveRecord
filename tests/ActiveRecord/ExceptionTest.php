<?php

namespace Test\ICanBoogie\ActiveRecord;

use ICanBoogie\ActiveRecord\ConnectionNotDefined;
use ICanBoogie\ActiveRecord\ConnectionNotEstablished;
use ICanBoogie\ActiveRecord\Exception;
use ICanBoogie\ActiveRecord\RecordNotFound;
use ICanBoogie\ActiveRecord\StatementNotValid;
use ICanBoogie\ActiveRecord\UniqueConstraintViolation;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ExceptionTest extends TestCase
{
    /**
     *
     * @param array<mixed> $ctor_args
     */
    #[DataProvider('provide_test_implementing')]
    public function test_implementing(string $classname, array $ctor_args): void
    {
        $r = new ReflectionClass($classname);
        $exception = $r->newInstanceArgs($ctor_args);
        $this->assertInstanceOf(Exception::class, $exception);
    }

    /**
     * @return array<array{ string, array<mixed> }>
     */
    public static function provide_test_implementing(): array
    {
        return [

            [ ConnectionNotDefined::class, [ 'connection-name' ] ],
            [ ConnectionNotEstablished::class, [ 'connection-name', 'message' ] ],

            [ RecordNotFound::class, [ "message", [] ] ],

            [ StatementNotValid::class, [ 'statement' ] ],
            [ UniqueConstraintViolation::class, [ 'statement' ] ],

        ];
    }

    /**
     * @param array{0: string, 1: int, 2: string}|null $error_info
     * @param class-string<StatementNotValid> $expected_class
     */
    #[DataProvider('provide_from_pdo_exception')]
    public function test_from_pdo_exception(?array $error_info, string $expected_class): void
    {
        $pdo_exception = new PDOException();
        $pdo_exception->errorInfo = $error_info;

        $exception = StatementNotValid::from('INSERT INTO t VALUES (?)', $pdo_exception, [ 1 ]);

        $this->assertSame($expected_class, $exception::class);
        $this->assertSame('INSERT INTO t VALUES (?)', $exception->statement);
        $this->assertSame([ 1 ], $exception->args);
        $this->assertSame($pdo_exception, $exception->original);
    }

    /**
     * @return array<string, array{ 0: array{0: string, 1: int, 2: string}|null, 1: class-string<StatementNotValid> }>
     */
    public static function provide_from_pdo_exception(): array
    {
        return [
            'null errorInfo' => [ null, StatementNotValid::class ],
            'postgresql unique_violation' => [ [ '23505', 7, 'duplicate key value' ], UniqueConstraintViolation::class ],
            'postgresql not_null_violation' => [ [ '23502', 7, 'null value in column' ], StatementNotValid::class ],
            'mysql ER_DUP_ENTRY' => [ [ '23000', 1062, "Duplicate entry 'a' for key 'u'" ], UniqueConstraintViolation::class ],
            'mysql ER_DUP_KEY' => [ [ '23000', 1022, "Can't write; duplicate key" ], UniqueConstraintViolation::class ],
            'mysql ER_BAD_NULL_ERROR' => [ [ '23000', 1048, "Column 'email' cannot be null" ], StatementNotValid::class ],
            'sqlite extended unique' => [ [ '23000', 2067, 'UNIQUE constraint failed: t.email' ], UniqueConstraintViolation::class ],
            'sqlite extended primary' => [ [ '23000', 1555, 'PRIMARY KEY constraint failed' ], UniqueConstraintViolation::class ],
            'sqlite generic unique' => [ [ '23000', 19, 'UNIQUE constraint failed: t.email' ], UniqueConstraintViolation::class ],
            'sqlite generic primary' => [ [ '23000', 19, 'PRIMARY KEY constraint failed' ], UniqueConstraintViolation::class ],
            'sqlite generic not null' => [ [ '23000', 19, 'NOT NULL constraint failed: t.email' ], StatementNotValid::class ],
            'sqlite generic foreign key' => [ [ '23000', 19, 'FOREIGN KEY constraint failed' ], StatementNotValid::class ],
            'syntax error' => [ [ '42000', 1064, 'syntax error' ], StatementNotValid::class ],
        ];
    }
}
