<?php

namespace Test\ICanBoogie\ActiveRecord;

use ICanBoogie\ActiveRecord\Config\ConnectionDefinition;
use ICanBoogie\ActiveRecord\Connection;
use ICanBoogie\ActiveRecord\ConnectionTelemetry;
use PHPUnit\Framework\TestCase;

final class ConnectionTelemetryTest extends TestCase
{
    public function test_cap_keeps_most_recent_records(): void
    {
        $telemetry = new ConnectionTelemetry('primary', max_records: 3);

        for ($i = 1; $i <= 5; $i++) {
            $telemetry->record_execute_duration("SELECT $i", static fn() => $i);
        }

        $this->assertSame(5, $telemetry->execute_count);
        $this->assertCount(3, $telemetry->record_execute_time);
        $this->assertSame('SELECT 3', $telemetry->record_execute_time[0]->statement);
        $this->assertSame('SELECT 4', $telemetry->record_execute_time[1]->statement);
        $this->assertSame('SELECT 5', $telemetry->record_execute_time[2]->statement);
    }

    public function test_opt_out_skips_recording_statements(): void
    {
        $telemetry = new ConnectionTelemetry('primary', enabled: false);

        $result = $telemetry->record_execute_duration('SELECT 1', static fn() => 42);

        $this->assertSame(42, $result);
        $this->assertSame(1, $telemetry->execute_count);
        $this->assertSame([], $telemetry->record_execute_time);
    }

    public function test_zero_max_records_skips_recording_statements(): void
    {
        $telemetry = new ConnectionTelemetry('primary', max_records: 0);

        $telemetry->record_execute_duration('SELECT 1', static fn() => null);

        $this->assertSame(1, $telemetry->execute_count);
        $this->assertSame([], $telemetry->record_execute_time);
    }

    public function test_reset_clears_records_and_count(): void
    {
        $telemetry = new ConnectionTelemetry('primary');
        $telemetry->record_execute_duration('SELECT 1', static fn() => null);

        $telemetry->reset();

        $this->assertSame(0, $telemetry->execute_count);
        $this->assertSame([], $telemetry->record_execute_time);
    }

    public function test_statement_skips_recording_when_telemetry_disabled(): void
    {
        $connection = new Connection(new ConnectionDefinition('primary', 'sqlite::memory:'));
        $connection->telemetry->enabled = false;

        $rc = $connection->query('SELECT ? + ?', [ 1, 2 ])->rc;

        $this->assertSame(3, $rc);
        $this->assertSame([], $connection->telemetry->record_execute_time);
        $this->assertGreaterThan(0, $connection->telemetry->execute_count);
    }
}
