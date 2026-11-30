<?php

namespace Test\ICanBoogie\Acme\SchemaBuilder;

use ICanBoogie\ActiveRecord;
use ICanBoogie\ActiveRecord\Schema\Id;
use ICanBoogie\ActiveRecord\Schema\Integer;
use ICanBoogie\ActiveRecord\Schema\Serial;

class Ticket extends ActiveRecord
{
    #[Id, Integer]
    public int $tenant_id;

    #[Serial]
    public int $ticket_id;
}
