<?php

namespace ICanBoogie\ActiveRecord;

/**
 * Exception thrown when a statement violates a unique or primary key constraint.
 */
class UniqueConstraintViolation extends StatementNotValid
{
}
