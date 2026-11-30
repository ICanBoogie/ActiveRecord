<?php

namespace Test\ICanBoogie\Acme\Schema;

use Attribute;
use ICanBoogie\ActiveRecord\Schema\Integer;

/**
 * A custom column with a property of its own.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class VintageYear extends Integer
{
    public function __construct(
        public int $earliest = 1900,
    ) {
        parent::__construct(
            size: self::SIZE_SMALL,
            unsigned: true,
        );
    }
}
