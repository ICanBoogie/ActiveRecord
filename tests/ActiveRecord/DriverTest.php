<?php

namespace Test\ICanBoogie\ActiveRecord;

use ICanBoogie\ActiveRecord\Config\ConnectionDefinition;
use ICanBoogie\ActiveRecord\Connection;
use ICanBoogie\ActiveRecord\Driver\BasicDriver;
use ICanBoogie\ActiveRecord\Driver\MySQLDriver;
use ICanBoogie\ActiveRecord\Driver\PostgreSQLDriver;
use ICanBoogie\ActiveRecord\Driver\SQLiteDriver;
use ICanBoogie\ActiveRecord\Schema;
use ICanBoogie\ActiveRecord\Schema\DateTime;
use ICanBoogie\ActiveRecord\SchemaBuilder;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Test\ICanBoogie\Acme\Driver;
use Throwable;

final class DriverTest extends TestCase
{
    /**
     * @param class-string<Driver> $driver_class
     * @param string $expected
     *
     * @throws Throwable
     */
    #[DataProvider('provide_expected')]
    public function test_create_table_and_indexes(
        string $driver_class,
        string $expected,
    ): void {
        $connection = new class (
            new ConnectionDefinition('', 'sqlite::memory:'),
            $this,
            $expected,
        ) extends Connection {
            public function __construct(
                ConnectionDefinition $definition,
                private readonly TestCase $test,
                private readonly string $expected,
            ) {
                parent::__construct($definition);
            }

            public function exec(string $statement): int
            {
                $this->test->assertEquals($this->expected, $statement);

                return 1;
            }
        };

        $schema = self::menus_schema();

        $table_name = "menus";
        $driver = new $driver_class(fn() => $connection);
        $driver->create_table($table_name, $schema);
    }

    /**
     * @param class-string<BasicDriver> $driver_class
     */
    #[DataProvider('provide_expected')]
    public function test_render_create_table_does_not_execute_anything(
        string $driver_class,
        string $expected,
    ): void {
        $connection = new class (
            new ConnectionDefinition('primary', 'sqlite::memory:'),
        ) extends Connection {
            public function exec(string $statement): never
            {
                throw new LogicException("Nothing should be executed");
            }
        };
        $driver = new $driver_class(fn() => $connection);

        $actual = $driver->render_create_table('menus', self::menus_schema());

        $this->assertSame($expected, $actual);
    }

    public function test_mysql_tables_use_the_collate_of_the_connection(): void
    {
        $connection = new class (
            new ConnectionDefinition('primary', 'sqlite::memory:', charset_and_collate: 'utf8mb4/0900_as_ci'),
        ) extends Connection {
            public string $statement = '';

            public function exec(string $statement): int
            {
                $this->statement = $statement;

                return 1;
            }
        };
        $schema = new SchemaBuilder()
            ->add_serial('id')
            ->build();
        $driver = new MySQLDriver(fn() => $connection);

        $driver->create_table('menus', $schema);

        $actual = $connection->statement;
        $this->assertStringEndsWith(') COLLATE utf8mb4_0900_as_ci;', $actual);
    }

    private static function menus_schema(): Schema
    {
        return new SchemaBuilder()
            ->add_serial('id')
            ->add_character('uuid', size: 36, fixed: true, unique: true)
            ->add_character('country', size: 2, fixed: true)
            ->add_character('week', size: 8, fixed: true)
            ->add_character('product')
            ->add_character('name')
            ->add_timestamp('created_at', default: DateTime::CURRENT_TIMESTAMP)
            ->add_index([ 'country', 'week', 'product' ], unique: true)
            ->add_index('week', name: 'my_week_index')
            ->build();
    }

    /**
     * @return array<array{ class-string<Driver>, string }>
     */
    public static function provide_expected(): array
    {
        return [

            [
                MySQLDriver::class,
                <<<MySQL
                CREATE TABLE menus (
                id INTEGER(4) UNSIGNED NOT NULL AUTO_INCREMENT,
                uuid CHAR(36) NOT NULL UNIQUE,
                country CHAR(2) NOT NULL,
                week CHAR(8) NOT NULL,
                product VARCHAR(255) NOT NULL,
                name VARCHAR(255) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT (CURRENT_TIMESTAMP),

                PRIMARY KEY (id),
                UNIQUE (country, week, product)
                ) COLLATE utf8_general_ci;

                CREATE INDEX my_week_index ON menus (week);
                MySQL,
            ],

            [
                SQLiteDriver::class,
                <<<SQLite
                CREATE TABLE menus (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                uuid CHAR(36) NOT NULL UNIQUE,
                country CHAR(2) NOT NULL,
                week CHAR(8) NOT NULL,
                product VARCHAR(255) NOT NULL,
                name VARCHAR(255) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

                UNIQUE (country, week, product)
                );

                CREATE INDEX my_week_index ON menus (week);
                SQLite,
            ],

            [
                PostgreSQLDriver::class,
                <<<PostgreSQL
                CREATE TABLE menus (
                id SERIAL NOT NULL,
                uuid CHAR(36) NOT NULL UNIQUE,
                country CHAR(2) NOT NULL,
                week CHAR(8) NOT NULL,
                product VARCHAR(255) NOT NULL,
                name VARCHAR(255) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT (CURRENT_TIMESTAMP),

                PRIMARY KEY (id),
                UNIQUE (country, week, product)
                );

                CREATE INDEX my_week_index ON menus (week);
                PostgreSQL,
            ],

        ];
    }
}
