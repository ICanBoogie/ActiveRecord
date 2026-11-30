<?php

namespace ICanBoogie\ActiveRecord\Schema;

use Attribute;
use ICanBoogie\ActiveRecord;
use ICanBoogie\ActiveRecord\ConfigBuilder;

/**
 * Marks a relationship with another model, with the property as reference.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class BelongsTo extends Integer
{
    /**
     * @param class-string<ActiveRecord> $associate
     *     The associate ActiveRecord class.
     * @param bool $unsigned
     *     Whether values are unsigned. You don't need to set this one, the {@see ConfigBuilder}
     *     aligns it on the referenced primary key when a foreign key is created.
     * @param non-empty-string|null $as
     *     The name of prototype getter for the association, by default, it is built according to the column name e.g.
     *    `article_id` would result in an `article` getter.
     * @param OnDelete|null $on_delete
     *     If defined, a foreign key constraint is created with the table, with that action on delete.
     *     The size and signedness of the column are then aligned on the referenced primary key.
     */
    public function __construct(
        public string $associate,
        int $size = Integer::SIZE_REGULAR,
        bool $unsigned = false,
        bool $null = false,
        bool $unique = false,
        public ?string $as = null,
        public ?OnDelete $on_delete = null,
    ) {
        parent::__construct(
            size: $size,
            unsigned: $unsigned,
            null: $null,
            unique: $unique,
        );
    }
}
