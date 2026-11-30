<?php

namespace ICanBoogie\ActiveRecord\Schema;

use Attribute;
use LogicException;

/**
 * Represents an auto-incrementing integer.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Serial extends Integer
{
    /**
     * @param self::SIZE_* $size
     *     Number of bytes used to store values, at least two.
     */
    public function __construct(
        int $size = parent::SIZE_REGULAR,
    ) {
        $size > parent::SIZE_TINY
            or throw new LogicException("A serial integer must be at least 2 bytes");

        parent::__construct(
            size: $size,
            unsigned: true,
            unique: true
        );
    }
}
