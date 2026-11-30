<?php

namespace Test\ICanBoogie\ActiveRecord;

use Closure;
use ICanBoogie\ActiveRecord\ModelInstaller;
use ICanBoogie\ActiveRecord\Query;
use ICanBoogie\ActiveRecord\StaticModelProvider;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\ICanBoogie\Acme\Node;
use Test\ICanBoogie\DbTestCase;
use Test\ICanBoogie\Fixtures;

#[Group("db")]
final class QueryAggregatesTest extends DbTestCase
{
    /**
     * @var Query<Node>
     */
    private Query $nodes;

    protected function setUp(): void
    {
        $models = Fixtures::only_models('nodes');

        new ModelInstaller($models)->install();
        StaticModelProvider::set(fn() => $models);

        $model = $models->model_for_record(Node::class);

        foreach ([ "a", "b", "c" ] as $title) {
            $model->save([ 'title' => $title ]);
        }

        $connection = $model->connection;
        $table = $connection->quote_identifier($model->name);

        // Added with raw SQL, the nodes have no numeric column to compute.
        foreach ([ 'kind INTEGER', 'weight DOUBLE PRECISION', 'price DECIMAL(10,2)' ] as $column) {
            $connection->exec("ALTER TABLE $table ADD COLUMN $column NULL");
        }

        $connection->exec("UPDATE $table SET kind = 1, weight = 1.5, price = 1.50 WHERE title = 'a'");
        $connection->exec("UPDATE $table SET kind = 1, weight = 2.25, price = 2.00 WHERE title = 'b'");
        $connection->exec("UPDATE $table SET kind = 2, weight = 3.5, price = 3.25 WHERE title = 'c'");

        $this->nodes = $model->query();
    }

    protected function tearDown(): void
    {
        StaticModelProvider::reset();

        parent::tearDown();
    }

    /**
     * @param Closure(Query<Node>): Query<Node> $prepare
     */
    #[DataProvider('provide_count')]
    public function test_count_is_the_number_of_rows_of_the_query(int $expected, Closure $prepare): void
    {
        $actual = $prepare($this->nodes)->count;

        $this->assertSame($expected, $actual);
    }

    /**
     * @return array<string, array{ int, Closure(Query<Node>): Query<Node> }>
     */
    public static function provide_count(): array
    {
        return [
            "all" => [ 3, fn(Query $q) => $q ],
            "ordered" => [ 3, fn(Query $q) => $q->order('title') ],
            "skipped" => [ 2, fn(Query $q) => $q->skip(1) ],
            "all skipped" => [ 0, fn(Query $q) => $q->skip(5) ],
            "taken" => [ 2, fn(Query $q) => $q->take(2) ],
            "none taken" => [ 0, fn(Query $q) => $q->take(0) ],
            "skipped and none taken" => [ 0, fn(Query $q) => $q->skip(1)->take(0) ],
            "ordered, skipped, and taken" => [ 1, fn(Query $q) => $q->order('-title')->skip(2)->take(5) ],
            "every column taken" => [ 2, fn(Query $q) => $q->select('*')->take(2) ],
            "grouped" => [ 2, fn(Query $q) => $q->group('kind') ],
            "grouped with select" => [ 2, fn(Query $q) => $q->select('kind, COUNT(*)')->group('kind') ],
            "grouped with having" => [ 1, fn(Query $q) => $q->group('kind')->having('COUNT(*) > 1') ],
            "grouped with having arguments" => [ 1, fn(Query $q) => $q->group('kind')->having('kind > ?', 1) ],
            "grouped without a match" => [ 0, fn(Query $q) => $q->where('1 = 0')->group('kind') ],
            "grouped, ordered, and taken" => [ 1, fn(Query $q) => $q->group('kind')->order('kind')->take(1) ],
            "distinct" => [ 2, fn(Query $q) => $q->select('DISTINCT kind') ],
        ];
    }

    public function test_count_leaves_the_query_unchanged(): void
    {
        $query = $this->nodes->order('title')->take(2);
        $expected = (string)$query;

        $this->assertSame(2, $query->count);
        $actual = (string)$query;

        $this->assertSame($expected, $actual);
    }

    public function test_average_is_not_truncated(): void
    {
        $actual = $this->nodes->average('kind');

        $this->assertEqualsWithDelta(4 / 3, $actual, 0.001);
    }

    public function test_average_of_a_decimal_column(): void
    {
        $actual = $this->nodes->average('price');

        $this->assertEqualsWithDelta(2.25, $actual, 0.001);
    }

    public function test_sum_of_integers_is_an_integer(): void
    {
        $actual = $this->nodes->sum('kind');

        $this->assertSame(4, $actual);
    }

    public function test_sum_of_floats_is_not_truncated(): void
    {
        $actual = $this->nodes->sum('weight');

        $this->assertSame(7.25, $actual);
    }

    public function test_sum_of_decimals_is_not_truncated(): void
    {
        $actual = $this->nodes->sum('price');

        $this->assertSame(6.75, $actual);
    }

    public function test_minimum_and_maximum_of_floats_are_not_truncated(): void
    {
        $this->assertSame(1.5, $this->nodes->minimum('weight'));
        $this->assertSame(3.5, $this->nodes->maximum('weight'));
    }

    public function test_minimum_and_maximum_of_strings(): void
    {
        $this->assertSame("a", $this->nodes->minimum('title'));
        $this->assertSame("c", $this->nodes->maximum('title'));
    }

    public function test_computations_without_a_matching_record(): void
    {
        $query = $this->nodes->where('1 = 0');

        $this->assertSame(0, $query->sum('kind'));
        $this->assertNull($query->average('kind'));
        $this->assertNull($query->minimum('kind'));
        $this->assertNull($query->maximum('kind'));
    }

    public function test_computations_ignore_the_order(): void
    {
        $query = $this->nodes->order('title');

        $this->assertSame(4, $query->sum('kind'));
        $this->assertSame(2, $query->maximum('kind'));
    }

    /**
     * @param Closure(Query<Node>): mixed $compute
     */
    #[DataProvider('provide_a_grouped_or_limited_computation')]
    public function test_a_grouped_or_limited_computation_is_refused(Closure $compute): void
    {
        $this->expectException(LogicException::class);

        $compute($this->nodes);
    }

    /**
     * @return array<string, array{ Closure(Query<Node>): mixed }>
     */
    public static function provide_a_grouped_or_limited_computation(): array
    {
        return [
            "average() with group()" => [ fn(Query $q) => $q->group('kind')->average('kind') ],
            "sum() with group()" => [ fn(Query $q) => $q->group('kind')->sum('kind') ],
            "sum() with skip()" => [ fn(Query $q) => $q->skip(1)->sum('kind') ],
            "sum() with take()" => [ fn(Query $q) => $q->take(1)->sum('kind') ],
            "minimum() with skip()" => [ fn(Query $q) => $q->skip(1)->minimum('kind') ],
            "maximum() with take()" => [ fn(Query $q) => $q->take(1)->maximum('kind') ],
            "sum() with take(0)" => [ fn(Query $q) => $q->take(0)->sum('kind') ],
        ];
    }

    public function test_a_computation_accepts_limits_that_were_removed(): void
    {
        $query = $this->nodes->take(1)->take(null)->skip(0);

        $actual = $query->sum('kind');

        $this->assertSame(4, $actual);
    }

    public function test_a_float_is_not_truncated_by_rc(): void
    {
        $actual = $this->nodes->select('weight')->order('title')->rc;

        $this->assertSame(1.5, $actual);
    }
}
