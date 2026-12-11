<?php

namespace Test\ICanBoogie\ActiveRecord;

use ICanBoogie\ActiveRecord\Config;
use ICanBoogie\ActiveRecord\ConfigBuilder;
use ICanBoogie\ActiveRecord\Connection;
use ICanBoogie\ActiveRecord\SchemaBuilder;
use ICanBoogie\ActiveRecord\StatementNotValid;
use ICanBoogie\ActiveRecord\UniqueConstraintViolation;
use PHPUnit\Framework\Attributes\Group;
use Test\ICanBoogie\DbTestCase;
use Test\ICanBoogie\Fixtures;

#[Group("db")]
final class UniqueConstraintViolationTest extends DbTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $config = Fixtures::with_main_connection(new ConfigBuilder())->build();
        $this->connection = Fixtures::connection($config->connections[Config::DEFAULT_CONNECTION_ID]);

        $schema = new SchemaBuilder()
            ->add_integer('id', primary: true)
            ->add_character('email', unique: true)
            ->build();

        $this->connection->driver->create_table('users_unique_test', $schema);
        $this->connection->query(
            "INSERT INTO users_unique_test (id, email) VALUES (?, ?)",
            [ 1, 'alice@example.com' ]
        );
    }

    public function test_unique_column_violation_via_statement(): void
    {
        $this->expectException(UniqueConstraintViolation::class);

        $this->connection->query(
            "INSERT INTO users_unique_test (id, email) VALUES (?, ?)",
            [ 2, 'alice@example.com' ]
        );
    }

    public function test_primary_key_violation_via_statement(): void
    {
        $this->expectException(UniqueConstraintViolation::class);

        $this->connection->query(
            "INSERT INTO users_unique_test (id, email) VALUES (?, ?)",
            [ 1, 'bob@example.com' ]
        );
    }

    public function test_unique_violation_via_exec(): void
    {
        $this->expectException(UniqueConstraintViolation::class);

        $this->connection->exec(
            "INSERT INTO users_unique_test (id, email) VALUES (2, 'alice@example.com')"
        );
    }

    public function test_unique_violation_is_also_statement_not_valid(): void
    {
        try {
            $this->connection->query(
                "INSERT INTO users_unique_test (id, email) VALUES (?, ?)",
                [ 2, 'alice@example.com' ]
            );
            $this->fail('Expected UniqueConstraintViolation');
        } catch (StatementNotValid $e) {
            $this->assertInstanceOf(UniqueConstraintViolation::class, $e);
        }
    }

    public function test_not_null_violation_is_not_unique_violation(): void
    {
        try {
            $this->connection->query(
                "INSERT INTO users_unique_test (id, email) VALUES (?, ?)",
                [ 2, null ]
            );
            $this->fail('Expected StatementNotValid');
        } catch (StatementNotValid $e) {
            $this->assertNotInstanceOf(UniqueConstraintViolation::class, $e);
        }
    }

    public function test_missing_table_is_not_unique_violation(): void
    {
        try {
            $this->connection->query("SELECT * FROM missing_table_xyz");
            $this->fail('Expected StatementNotValid');
        } catch (StatementNotValid $e) {
            $this->assertNotInstanceOf(UniqueConstraintViolation::class, $e);
        }
    }
}
