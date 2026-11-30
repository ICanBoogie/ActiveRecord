<?php

namespace ICanBoogie\ActiveRecord\Schema;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
readonly class Timestamp extends Column
{
    public const CURRENT_TIMESTAMP = 'CURRENT_TIMESTAMP';

    public function __construct(
        bool $null = false,
        ?string $default = null,
        bool $unique = false,
    ) {
        parent::__construct(
            null: $null,
            default: $default,
            unique: $unique,
        );
    }
}
