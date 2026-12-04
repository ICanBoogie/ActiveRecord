<?php

namespace Test\ICanBoogie\ActiveRecord;

use Closure;
use ICanBoogie\ActiveRecord\Model;
use ICanBoogie\ActiveRecord\ModelInstaller;
use ICanBoogie\ActiveRecord\RelationNotDefined;
use ICanBoogie\ActiveRecord\RelationNotPreloadable;
use ICanBoogie\ActiveRecord\StaticModelProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\ICanBoogie\Acme\HasMany\Appointment;
use Test\ICanBoogie\Acme\HasMany\Patient;
use Test\ICanBoogie\Acme\HasMany\Physician;
use Test\ICanBoogie\DbTestCase;
use Test\ICanBoogie\Fixtures;

#[Group("db")]
final class QueryNestedIncludesTest extends DbTestCase
{
    /**
     * @var Model<Physician>
     */
    private Model $physicians;

    protected function setUp(): void
    {
        $models = Fixtures::only_models('physicians', 'appointments', 'patients');

        new ModelInstaller($models)->install();
        StaticModelProvider::set(fn() => $models);

        $this->physicians = $models->model_for_record(Physician::class);

        $alice = Physician::from([ 'name' => "Alice" ])->save();
        $bob = Physician::from([ 'name' => "Bob" ])->save();
        Physician::from([ 'name' => "Carol" ])->save();
        $patient_1 = Patient::from([ 'name' => "Patient 1" ])->save();
        $patient_2 = Patient::from([ 'name' => "Patient 2" ])->save();

        foreach ([ [ $alice, $patient_1 ], [ $alice, $patient_2 ], [ $bob, $patient_1 ] ] as [ $physician, $patient ]) {
            Appointment::from([
                'physician_id' => $physician->ph_id,
                'patient_id' => $patient->pa_id,
                'appointment_date' => '2026-10-31 10:00:00',
            ])->save();
        }
    }

    protected function tearDown(): void
    {
        StaticModelProvider::reset();

        parent::tearDown();
    }

    public function test_a_nested_relation_is_preloaded_with_one_query_per_level(): void
    {
        $names = [];

        $total = $this->count_queries(function () use (&$names) {
            $physicians = $this->physicians->query()->includes('appointments.patient')->records;

            foreach ($physicians as $physician) {
                foreach ($physician->appointments_loaded as $appointment) {
                    $names[$physician->name][] = $appointment->patient->name;
                }
            }
        });

        // physicians, appointments, patients.
        $this->assertSame(3, $total);
        $this->assertSame([ 'Alice' => [ "Patient 1", "Patient 2" ], 'Bob' => [ "Patient 1" ] ], $names);
    }

    public function test_a_nested_relation_without_includes_queries_per_record(): void
    {
        $names = [];

        $total = $this->count_queries(function () use (&$names) {
            foreach ($this->physicians->query()->includes('appointments')->records as $physician) {
                foreach ($physician->appointments_loaded as $appointment) {
                    $names[] = $appointment->patient->name;
                }
            }
        });

        // physicians, appointments, then one query per appointment.
        $this->assertCount(3, $names);
        $this->assertSame(2 + 3, $total);
    }

    public function test_three_levels(): void
    {
        $counts = [];

        $total = $this->count_queries(function () use (&$counts) {
            $physicians = $this->physicians->query()->includes('appointments.patient.appointments')->records;

            foreach ($physicians as $physician) {
                foreach ($physician->appointments_loaded as $appointment) {
                    $counts[] = count($appointment->patient->appointments_loaded);
                }
            }
        });

        $this->assertSame(4, $total);
        $this->assertSame([ 2, 1, 2 ], $counts);
    }

    public function test_paths_with_a_shared_prefix_load_the_prefix_once(): void
    {
        $total = $this->count_queries(function () {
            $this->physicians->query()
                ->includes('appointments.patient', 'appointments.physician')
                ->includes('appointments')
                ->records;
        });

        // physicians, appointments, patients, physicians.
        $this->assertSame(4, $total);
    }

    public function test_an_empty_level_runs_no_query_for_the_next_one(): void
    {
        $total = $this->count_queries(function () {
            $this->physicians->query()
                ->where([ 'name' => "Carol" ])
                ->includes('appointments.patient')
                ->records;
        });

        $this->assertSame(2, $total);
    }

    public function test_the_related_records_of_a_level_are_shared(): void
    {
        $physicians = $this->physicians->query()->includes('appointments.patient')->records;

        [ $alice, $bob ] = $physicians;

        $expected = $alice->appointments_loaded[0]->patient;
        $actual = $bob->appointments_loaded[0]->patient;

        $this->assertSame($expected, $actual);
    }

    public function test_preload_returns_each_related_record_once(): void
    {
        $appointments = $this->physicians->relations->resolve('appointments');
        $patients = $appointments->resolve_related_model()->relations->resolve('patient');
        $physicians = $this->physicians->query()->records;

        $related = $appointments->preload($physicians);
        $actual = $patients->preload($related);

        $this->assertCount(3, $related);
        $this->assertCount(2, $actual);
        $this->assertContainsOnlyInstancesOf(Patient::class, $actual);
    }

    public function test_includes_is_kept_by_clone_without_sharing_the_tree(): void
    {
        $query = $this->physicians->query()->includes('appointments');
        $clone = clone $query;
        $clone->includes('appointments.patient');

        $total = $this->count_queries(fn() => $query->all());

        $this->assertSame(2, $total);
    }

    public function test_an_unknown_nested_relation_is_refused_when_includes_is_called(): void
    {
        $this->expectException(RelationNotDefined::class);

        $this->physicians->query()->includes('appointments.nope');
    }

    public function test_a_relation_is_looked_up_on_the_related_model(): void
    {
        // `patient` is a relation of appointments, not of physicians.
        $this->expectException(RelationNotDefined::class);

        $this->physicians->query()->includes('patient.appointments');
    }

    public function test_a_nested_relation_that_cannot_be_preloaded_is_refused(): void
    {
        $this->expectException(RelationNotPreloadable::class);

        $this->physicians->query()->includes('appointments.patient.physicians');
    }

    public function test_an_empty_segment_is_refused(): void
    {
        $this->expectException(RelationNotDefined::class);

        $this->physicians->query()->includes('appointments..patient');
    }

    public function test_a_refused_path_leaves_the_query_as_it_was(): void
    {
        $query = $this->physicians->query();

        try {
            $query->includes('appointments.nope');
        } catch (RelationNotDefined) {
            // expected
        }

        $total = $this->count_queries(fn() => $query->all());

        $this->assertSame(1, $total);
    }

    /**
     * @param Closure(): mixed $closure
     */
    private function count_queries(Closure $closure): int
    {
        $telemetry = $this->physicians->connection->telemetry;
        $before = $telemetry->execute_count;

        $closure();

        return $telemetry->execute_count - $before;
    }
}
