<?php

namespace ICanBoogie\ActiveRecord\Schema;

use Attribute;

/**
 * Represents a boolean value.
 *
 * The default value is stored as `TRUE` or `FALSE`, which all the supported engines understand.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
readonly class Boolean extends Column
{
    public const string TRUE = 'TRUE';
    public const string FALSE = 'FALSE';

    public function __construct(
        bool $null = false,
        ?bool $default = null,
    ) {
        parent::__construct(
            null: $null,
            default: match ($default) {
                null => null,
                true => self::TRUE,
                false => self::FALSE,
            },
        );
    }
}
