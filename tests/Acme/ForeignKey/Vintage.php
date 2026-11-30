<?php

namespace Test\ICanBoogie\Acme\ForeignKey;

use ICanBoogie\ActiveRecord;
use ICanBoogie\ActiveRecord\Schema\Id;
use Test\ICanBoogie\Acme\Schema\VintageYear;

class Vintage extends ActiveRecord
{
    #[Id, VintageYear]
    public int $vintage_id;
}
