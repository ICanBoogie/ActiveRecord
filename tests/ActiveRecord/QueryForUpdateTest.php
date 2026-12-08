<?php

namespace Test\ICanBoogie\ActiveRecord;

use Closure;
use ICanBoogie\ActiveRecord\Config\ConnectionDefinition;
use ICanBoogie\ActiveRecord\Connection;
use ICanBoogie\ActiveRecord\Model;
use ICanBoogie\ActiveRecord\ModelInstaller;
use ICanBoogie\ActiveRecord\Query;
use ICanBoogie\ActiveRecord\StaticModelProvider;
use LogicException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\ICanBoogie\Acme\Subscriber;
use Test\ICanBoogie\DbTestCase;
use Test\ICanBoogie\Fixtures;

#[Group("db")]
final class QueryForUpdateTest extends DbTestCase
{
    /**
     * @var Model<Subscriber>
     */
    private Model $subscribers;
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $models = Fixtures::only_models('subscribers');

        StaticModelProvider::set(fn() => $models);

        new ModelInstaller($models)->install();

        $this->subscribers = $models->model_for_record(Subscriber::class);
        $this->subscribers->save([ 'email' => 'alice@example.com' ]);
        $this->connection = $this->subscribers->connection;
    }

    protected function tearDown(): void
    {
        StaticModelProvider::reset();

        parent::tearDown();
    }

    /**
     * @return array<string, array{ Closure(Query<Subscriber>): mixed }>
     */
    public static function provide_fetch(): array
    {
        return [
            'all' => [ fn(Query $query) => $query->all() ],
            'record' => [ fn(Query $query) => $query->record ],
            'one' => [ fn(Query $query) => $query->one ],
            'rc' => [ fn(Query $query) => $query->rc ],
            'exists' => [ fn(Query $query) => $query->exists() ],
            'iteration' => [ fn(Query $query) => iterator_to_array($query) ],
        ];
    }

    /**
     * @param Closure(Query<Subscriber>): mixed $fetch
     */
    #[DataProvider('provide_fetch')]
    public function test_fetching_requires_a_transaction(Closure $fetch): void
    {
        $query = $this->subscribers->query()->for_update();

        $this->expectException(LogicException::class);

        $fetch($query);
    }

    /**
     * @param Closure(Query<Subscriber>): mixed $fetch
     */
    #[DataProvider('provide_fetch')]
    public function test_fetching_in_a_transaction(Closure $fetch): void
    {
        $query = $this->subscribers->query()->for_update();

        $actual = $this->connection->transaction(fn() => $fetch($query));

        $this->assertNotEmpty($actual);
    }

    public function test_test_transaction_is_not_enough(): void
    {
        $query = $this->subscribers->query()->for_update();
        $this->connection->begin_test_transaction();

        $this->expectException(LogicException::class);

        $query->all();
    }

    public function test_fetching_in_a_transaction_of_a_test_transaction(): void
    {
        $query = $this->subscribers->query()->for_update();
        $this->connection->begin_test_transaction();

        $actual = $this->connection->transaction(fn() => $query->records);

        $this->assertCount(1, $actual);
    }

    /**
     * @return array<string, array{ Closure(Query<Subscriber>): mixed }>
     */
    public static function provide_computation(): array
    {
        return [
            'count' => [ fn(Query $query) => $query->count() ],
            'count_by_column' => [ fn(Query $query) => $query->count_by_column('email') ],
            'average' => [ fn(Query $query) => $query->average('subscriber_id') ],
            'minimum' => [ fn(Query $query) => $query->minimum('subscriber_id') ],
            'maximum' => [ fn(Query $query) => $query->maximum('subscriber_id') ],
            'sum' => [ fn(Query $query) => $query->sum('subscriber_id') ],
        ];
    }

    /**
     * @param Closure(Query<Subscriber>): mixed $compute
     */
    #[DataProvider('provide_computation')]
    public function test_computations_are_not_supported(Closure $compute): void
    {
        $query = $this->subscribers->query()->for_update();

        $this->expectException(LogicException::class);

        $this->connection->transaction(fn() => $compute($query));
    }

    public function test_subquery_does_not_lock(): void
    {
        $subquery = $this->subscribers->query()->select('subscriber_id')->for_update();
        $query = $this->subscribers->where([ 'subscriber_id' => $subquery ]);

        $actual = (string) $query;

        $this->assertStringNotContainsString('FOR UPDATE', $actual);
    }

    public function test_rows_are_locked(): void
    {
        if ($this->connection->driver_name === 'sqlite') {
            $this->markTestSkipped("SQLite has no row locks.");
        }

        $other = Fixtures::connection(
            new ConnectionDefinition(
                id: 'other',
                dsn: Fixtures::dsn(),
                username: Fixtures::username(),
                password: Fixtures::password(),
            )
        );
        $table = $this->connection->quote_identifier($this->subscribers->name);

        $this->connection->transaction(function () use ($other, $table) {
            $this->subscribers->query()->for_update()->all();

            $this->expectException(PDOException::class);

            // `NOWAIT` fails right away instead of waiting for the lock.
            $other->transaction(fn() => $other->pdo->query("SELECT * FROM $table FOR UPDATE NOWAIT"));
        });
    }
}
