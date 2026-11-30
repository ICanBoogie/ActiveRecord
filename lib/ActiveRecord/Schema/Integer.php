<?php

namespace ICanBoogie\ActiveRecord\Schema;

use Attribute;
use LogicException;

use function in_array;

/**
 * Represents an integer value:
 *
 * - `TINYINT` is `Integer(size: Integer::SIZE_TINY)` or `Integer(1)`
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
readonly class Integer extends Column
{
    public const int SIZE_TINY = 1;
    public const int SIZE_SMALL = 2;
    public const int SIZE_MEDIUM = 3;
    public const int SIZE_REGULAR = 4;
    public const int SIZE_BIG = 8;

    private const array ALLOWED_SIZES = [
        self::SIZE_TINY,
        self::SIZE_SMALL,
        self::SIZE_MEDIUM,
        self::SIZE_REGULAR,
        self::SIZE_BIG
    ];

    /**
     * @param array{
     *     size: self::SIZE_*,
     *     unsigned: bool,
     *     null: bool,
     *     unique: bool,
     *     default: int|string|null,
     * } $an_array
     */
    public static function __set_state(array $an_array): self
    {
        return new self(
            $an_array['size'],
            $an_array['unsigned'],
            $an_array['null'],
            $an_array['unique'],
            $an_array['default'],
        );
    }

    /**
     * @param self::SIZE_* $size
     *     Number of bytes used to store values.
     * @param bool $unsigned
     *     Whether values are unsigned.
     *     Values are signed by default.
     */
    public function __construct(
        public int $size = self::SIZE_REGULAR,
        public bool $unsigned = false,
        bool $null = false,
        bool $unique = false,
        int|string|null $default = null,
    ) {
        in_array($size, self::ALLOWED_SIZES)
            or throw new LogicException("Size must be one of the allowed ones");

        parent::__construct(
            null: $null,
            default: $default === null ? null : "$default",
            unique: $unique,
        );
    }
}
