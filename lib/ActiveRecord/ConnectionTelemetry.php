<?php

namespace ICanBoogie\ActiveRecord;

use Closure;
use ICanBoogie\ActiveRecord\ConnectionTelemetry\ExecuteRecord;

use function array_splice;
use function count;
use function microtime;

final class ConnectionTelemetry
{
    public const int DEFAULT_MAX_RECORDS = 1000;

    /**
     * @var ExecuteRecord[]
     */
    public array $record_execute_time = [];

    /**
     * The number of database queries and executions, used for statistics purpose.
     */
    public int $execute_count = 0;

    public bool $is_recording {
        get => $this->enabled && $this->max_records > 0;
    }

    public function __construct(
        public readonly string $connection_id,
        public int $max_records = self::DEFAULT_MAX_RECORDS,
        public bool $enabled = true,
    ) {
    }

    public function inc_execute_count(): void
    {
        $this->execute_count++;
    }

    public function reset(): void
    {
        $this->record_execute_time = [];
        $this->execute_count = 0;
    }

    /**
     * @template T
     *
     * @param Closure(): T $closure
     *
     * @return T
     */
    public function record_execute_duration(
        string $statement,
        Closure $closure
    ): mixed {
        if (!$this->is_recording) {
            try {
                return $closure();
            } finally {
                $this->inc_execute_count();
            }
        }

        $start = microtime(true);

        try {
            return $closure();
        } finally {
            $this->inc_execute_count();
            $this->append_record(new ExecuteRecord(
                $start,
                microtime(true) - $start,
                $statement,
            ));
        }
    }

    private function append_record(ExecuteRecord $record): void
    {
        $this->record_execute_time[] = $record;

        $overflow = count($this->record_execute_time) - $this->max_records;

        if ($overflow > 0) {
            array_splice($this->record_execute_time, 0, $overflow);
        }
    }
}
