<?php

namespace Test\ICanBoogie\Acme\SchemaBuilder;

use ICanBoogie\ActiveRecord;
use ICanBoogie\ActiveRecord\Schema\Comment;

/**
 * A record with a comment on a property that is not a column.
 */
class CommentWithoutColumn extends ActiveRecord
{
    #[Comment("Not a column")]
    public int $id;
}
