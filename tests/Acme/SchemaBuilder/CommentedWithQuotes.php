<?php

namespace Test\ICanBoogie\Acme\SchemaBuilder;

use ICanBoogie\ActiveRecord;
use ICanBoogie\ActiveRecord\Schema\Character;
use ICanBoogie\ActiveRecord\Schema\Comment;
use ICanBoogie\ActiveRecord\Schema\Serial;

class CommentedWithQuotes extends ActiveRecord
{
    #[Serial]
    public int $id;

    // Quotes and a backslash must survive the quoting of each engine.
    #[Character, Comment("The user's \"login\" \\ name")]
    public string $login;
}
