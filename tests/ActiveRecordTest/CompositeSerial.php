<?php

namespace Test\ICanBoogie\ActiveRecordTest;

use ICanBoogie\ActiveRecord;

/**
 * Record with a multi-column primary key that includes a serial column.
 */
final class CompositeSerial extends ActiveRecord
{
    public int $tenant_id;

    public int $id;

    public string $name;
}
