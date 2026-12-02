<?php

namespace Test\ICanBoogie\ActiveRecord;

use ICanBoogie\ActiveRecord\ConfigBuilder;
use ICanBoogie\ActiveRecord\ConnectionRegistry;
use ICanBoogie\ActiveRecord\Model;
use ICanBoogie\ActiveRecord\ModelInstaller;
use ICanBoogie\ActiveRecord\ModelRegistry;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Test\ICanBoogie\Acme\SchemaBuilder\Commented;
use Test\ICanBoogie\Acme\SchemaBuilder\CommentedWithQuotes;
use Test\ICanBoogie\DbTestCase;
use Test\ICanBoogie\Fixtures;

/**
 * Checks that the engines accept the DDL that renders column comments, and keep them.
 */
#[Group("db")]
final class ColumnCommentTest extends DbTestCase
{
    /**
     * @var Model<Commented>
     */
    private Model $commented;

    /**
     * @var Model<CommentedWithQuotes>
     */
    private Model $quoted;

    protected function setUp(): void
    {
        $config = Fixtures::with_main_connection(new ConfigBuilder())
            ->add_record(Commented::class)
            ->add_record(CommentedWithQuotes::class)
            ->build();

        $models = new ModelRegistry(new ConnectionRegistry($config->connections), $config->models);
        new ModelInstaller($models)->install();

        $this->commented = $models->model_for_record(Commented::class);
        $this->quoted = $models->model_for_record(CommentedWithQuotes::class);
    }

    public function test_comments_are_stored_by_the_engine(): void
    {
        if ($this->commented->connection->driver_name === 'sqlite') {
            $this->markTestSkipped("SQLite doesn't store column comments.");
        }

        $actual = $this->column_comments($this->commented);

        $this->assertSame([ 'id' => "The identifier", 'title' => "The title", 'body' => null ], $actual);
    }

    public function test_quotes_and_backslashes_survive(): void
    {
        if ($this->quoted->connection->driver_name === 'sqlite') {
            $this->markTestSkipped("SQLite doesn't store column comments.");
        }

        $actual = $this->column_comments($this->quoted)['login'];

        $this->assertSame("The user's \"login\" \\ name", $actual);
    }

    public function test_sqlite_ignores_comments(): void
    {
        if ($this->commented->connection->driver_name !== 'sqlite') {
            $this->markTestSkipped("Specific to SQLite.");
        }

        $id = $this->commented->save([ 'title' => "one", 'body' => "two" ]);

        $this->assertSame(1, $id);
    }

    /**
     * @param Model<*> $model
     *
     * @return array<string, string|null> Where _key_ is a column and _value_ its comment, in column order.
     */
    private function column_comments(Model $model): array
    {
        $connection = $model->connection;
        $name = $model->name;

        $statement = match ($connection->driver_name) {
            'mysql' => $connection->pdo->prepare(
                "SELECT column_name, NULLIF(column_comment, '') FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position"
            ),
            'pgsql' => $connection->pdo->prepare(
                "SELECT a.attname, d.description FROM pg_attribute a
                LEFT JOIN pg_description d ON d.objoid = a.attrelid AND d.objsubid = a.attnum
                WHERE a.attrelid = ?::regclass AND a.attnum > 0 AND NOT a.attisdropped ORDER BY a.attnum"
            ),
            default => throw new LogicException("Column comments can't be read with {$connection->driver_name}"),
        };

        $statement->execute([ $name ]);

        /** @var array<string, string|null> */
        return $statement->fetchAll(PDO::FETCH_KEY_PAIR);
    }
}
