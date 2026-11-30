<?php

namespace Test\ICanBoogie\Acme\Schema;

use Attribute;
use ICanBoogie\ActiveRecord\Schema\Character;

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Uuid extends Character
{
    public function __construct(
        bool $null = false,
        bool $unique = false,
    ) {
        parent::__construct(
            size: 40,
            fixed: true,
            null: $null,
            unique: $unique,
        );
    }
}
