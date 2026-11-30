<?php

namespace ICanBoogie\ActiveRecord\Schema;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
readonly class Text extends Column
{
    /**
     * A `TEXT`` with a maximum length of 255 characters.
     */
    public const SIZE_TINY = 'TINY';

    /**
     * A `TEXT`` with a maximum length of 65535 characters.
     */
    public const SIZE_REGULAR = 'REGULAR';

    /**
     * A `TEXT`` with a maximum length of 16777215 characters.
     */
    public const SIZE_MEDIUM = 'MEDIUM';

    /**
     * A `TEXT`` with a maximum length of 4294967295 characters.
     */
    public const SIZE_LONG = 'LONG';

    /**
     * @param self::SIZE_* $size
     */
    public function __construct(
        public readonly string $size = self::SIZE_REGULAR,
        bool $null = false,
        ?string $default = null,
        bool $unique = false,
        ?string $collate = null,
    ) {
        parent::__construct(
            null: $null,
            default: $default,
            unique: $unique,
            collate: $collate,
        );
    }
}
