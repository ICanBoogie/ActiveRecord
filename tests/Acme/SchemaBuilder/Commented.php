<?php

namespace Test\ICanBoogie\Acme\SchemaBuilder;

use ICanBoogie\ActiveRecord;
use ICanBoogie\ActiveRecord\Schema\Character;
use ICanBoogie\ActiveRecord\Schema\Comment;
use ICanBoogie\ActiveRecord\Schema\Serial;
use ICanBoogie\ActiveRecord\Schema\Text;

class Commented extends ActiveRecord
{
    #[Serial, Comment("The identifier")]
    public int $id;

    #[Character, Comment("The title")]
    public string $title;

    #[Text]
    public string $body;
}
