<?php

namespace Test\ICanBoogie\ActiveRecord;

use Closure;
use ICanBoogie\ActiveRecord\Model;
use ICanBoogie\ActiveRecord\ModelInstaller;
use ICanBoogie\ActiveRecord\Query;
use ICanBoogie\ActiveRecord\StatementNotValid;
use ICanBoogie\ActiveRecord\StaticModelProvider;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\ICanBoogie\Acme\Brand;
use Test\ICanBoogie\Acme\Car;
use Test\ICanBoogie\DbTestCase;
use Test\ICanBoogie\Fixtures;

#[Group("db")]
final class QueryRecordsTest extends DbTestCase
{
    /**
     * @var Model<Car>
     */
    private Model $cars;

    protected function setUp(): void
    {
        $models = Fixtures::only_models('drivers', 'brands', 'cars');

        new ModelInstaller($models)->install();
        StaticModelProvider::set(fn() => $models);

        $this->cars = $models->model_for_record(Car::class);
        $brand = Brand::from([ 'name' => "Smart" ])->save();

        foreach ([ 1, 2, 3 ] as $i) {
            Car::from([ 'name' => "Car $i", 'driver_id' => 1, 'brand_id' => $brand->brand_id ])->save();
        }
    }

    protected function tearDown(): void
    {
        StaticModelProvider::reset();

        parent::tearDown();
    }

    public function test_records_returns_the_matching_records(): void
    {
        $actual = $this->cars->query()->order('-car_id')->take(2)->records();

        $this->assertCount(2, $actual);
        $this->assertSame([ "Car 3", "Car 2" ], [ $actual[0]->name, $actual[1]->name ]);
    }

    public function test_records_returns_an_empty_list_without_a_match(): void
    {
        $actual = $this->cars->where([ 'name' => "Nope" ])->records();

        $this->assertSame([], $actual);
    }

    public function test_records_preloads_the_relations(): void
    {
        $total = $this->count_queries(function () {
            foreach ($this->cars->query()->includes('brand')->records() as $car) {
                $this->assertSame("Smart", $car->brand->name);
            }
        });

        $this->assertSame(2, $total);
    }

    public function test_records_is_empty_when_none_are_taken(): void
    {
        $actual = $this->cars->query()->includes('brand')->take(0)->records();

        $this->assertSame([], $actual);
    }

    public function test_records_is_empty_when_some_are_skipped_and_none_taken(): void
    {
        $actual = $this->cars->query()->skip(1)->take(0)->records();

        $this->assertSame([], $actual);
    }

    public function test_delete_removes_nothing_when_none_are_taken(): void
    {
        try {
            $this->cars->query()->take(0)->delete();
        } catch (StatementNotValid) {
            // Not every engine supports a limit on `DELETE`. Either way, nothing must be deleted.
        }

        $actual = $this->cars->query()->count;

        $this->assertSame(3, $actual);
    }

    /**
     * @param Closure(Query<Car>): Query<Car> $prepare
     * @param string[] $expected
     */
    #[DataProvider('provide_limits_to_iterate_within')]
    public function test_iteration_stays_within_the_limits(Closure $prepare, array $expected): void
    {
        $query = $prepare($this->cars->query()->order('car_id'));
        $actual = [];

        foreach ($query as $car) {
            $actual[] = $car->name;
        }

        $this->assertSame($expected, $actual);
    }

    /**
     * @return array<string, array{ Closure(Query<Car>): Query<Car>, string[] }>
     */
    public static function provide_limits_to_iterate_within(): array
    {
        return [
            "take()" => [ fn(Query $q) => $q->take(2), [ "Car 1", "Car 2" ] ],
            "take(0)" => [ fn(Query $q) => $q->take(0), [] ],
            "take() of more than a batch" => [
                fn(Query $q) => $q->batch_size(2)->take(3),
                [ "Car 1", "Car 2", "Car 3" ],
            ],
            "take() of a batch" => [ fn(Query $q) => $q->batch_size(2)->take(2), [ "Car 1", "Car 2" ] ],
            "take() across batches" => [ fn(Query $q) => $q->batch_size(1)->take(2), [ "Car 1", "Car 2" ] ],
            "take() of more than there is" => [
                fn(Query $q) => $q->batch_size(2)->take(10),
                [ "Car 1", "Car 2", "Car 3" ],
            ],
            "skip() and take()" => [ fn(Query $q) => $q->batch_size(1)->skip(1)->take(1), [ "Car 2" ] ],
        ];
    }

    public function test_iteration_leaves_the_query_unchanged(): void
    {
        $query = $this->cars->query()->batch_size(1)->take(2);

        iterator_to_array($query);
        $actual = $query->records();

        $this->assertCount(2, $actual);
    }

    public function test_record_returns_the_first_matching_record(): void
    {
        $actual = $this->cars->query()->order('-car_id')->record();

        $this->assertSame("Car 3", $actual?->name);
    }

    public function test_record_returns_null_without_a_match(): void
    {
        $actual = $this->cars->where([ 'name' => "Nope" ])->record();

        $this->assertNull($actual);
    }

    public function test_record_leaves_the_query_unchanged(): void
    {
        $query = $this->cars->query();

        $query->record();
        $actual = $query->records();

        $this->assertCount(3, $actual);
    }

    public function test_record_preloads_the_relations(): void
    {
        $total = $this->count_queries(function () {
            $car = $this->cars->query()->includes('brand')->record();

            $this->assertSame("Smart", $car?->brand->name);
        });

        $this->assertSame(2, $total);
    }

    public function test_the_records_property_returns_the_matching_records(): void
    {
        $actual = $this->cars->query()->order('-car_id')->take(2)->records;

        $this->assertCount(2, $actual);
        $this->assertSame([ "Car 3", "Car 2" ], [ $actual[0]->name, $actual[1]->name ]);
    }

    public function test_the_record_property_returns_the_first_matching_record(): void
    {
        $actual = $this->cars->query()->order('-car_id')->record;

        $this->assertSame("Car 3", $actual?->name);
    }

    public function test_the_record_property_is_null_without_a_match(): void
    {
        $actual = $this->cars->where([ 'name' => "Nope" ])->record;

        $this->assertNull($actual);
    }

    public function test_where_with_empty_array_matches_no_records(): void
    {
        $this->assertSame([], $this->cars->where([ 'name' => [] ])->records());
        $this->assertSame([], $this->cars->where([ 'name' => [], 'car_id' => 1 ])->records());
    }

    public function test_where_with_negated_empty_array_matches_all_records(): void
    {
        $this->assertCount(3, $this->cars->where([ '!name' => [] ])->records());

        $actual = $this->cars->where([ '!name' => [], 'name' => "Car 1" ])->records();

        $this->assertCount(1, $actual);
        $this->assertSame("Car 1", $actual[0]->name);
    }

    /**
     * @param Closure(Query<Car>): mixed $fetch
     */
    #[DataProvider('provide_a_query_that_might_not_produce_records')]
    public function test_a_query_that_might_not_produce_records_is_refused(Closure $fetch): void
    {
        $query = $this->cars->query();

        $this->expectException(LogicException::class);

        $fetch($query);
    }

    /**
     * @return array<string, array{ Closure(Query<Car>): mixed }>
     */
    public static function provide_a_query_that_might_not_produce_records(): array
    {
        return [
            "records() with select()" => [ fn(Query $query) => $query->select('car_id')->records() ],
            "records() with mode()" => [ fn(Query $query) => $query->mode(PDO::FETCH_ASSOC)->records() ],
            "record() with select()" => [ fn(Query $query) => $query->select('car_id')->record() ],
            "record() with mode()" => [ fn(Query $query) => $query->mode(PDO::FETCH_ASSOC)->record() ],
            "\$records with select()" => [ fn(Query $query) => $query->select('car_id')->records ],
            "\$record with select()" => [ fn(Query $query) => $query->select('car_id')->record ],
        ];
    }

    /**
     * @param Closure(): mixed $closure
     */
    private function count_queries(Closure $closure): int
    {
        $telemetry = $this->cars->connection->telemetry;
        $before = $telemetry->execute_count;

        $closure();

        return $telemetry->execute_count - $before;
    }
}
