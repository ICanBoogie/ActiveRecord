<?php

namespace Test\ICanBoogie\ActiveRecord\Schema;

use Closure;
use ICanBoogie\ActiveRecord\Schema\Integer;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IntegerTest extends TestCase
{
    #[DataProvider('provideInvalid')]
    public function testInvalid(string $message, Closure $new): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains($message);
        $new();
    }

    /**
     * @return array<array{ non-empty-string, Closure }>
     */
    public static function provideInvalid(): array
    {
        return [

            [
                "Size must be one of the allowed ones",
                fn() => new Integer(size: 5) // @phpstan-ignore-line
            ],

            [
                "Size must be one of the allowed ones",
                fn() => new Integer(size: 9) // @phpstan-ignore-line
            ],

        ];
    }
}
