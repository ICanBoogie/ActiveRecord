<?php

namespace Test\ICanBoogie\ActiveRecord\Schema;

use ICanBoogie\ActiveRecord\Schema\Integer;
use ICanBoogie\ActiveRecord\Schema\Serial;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function get_object_vars;

final class SerialTest extends TestCase
{
    #[DataProvider('provideInstance')]
    public function testInstance(Serial $actual, Integer $expected): void
    {
        $this->assertEquals(
            get_object_vars($expected),
            get_object_vars($actual)
        );
    }

    public function test_size_must_be_at_least_two_bytes(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains("A serial integer must be at least 2 bytes");

        new Serial(size: Serial::SIZE_TINY);
    }

    /**
     * @return array<array{ Serial, Integer }>
     */
    public static function provideInstance(): array
    {
        return [

            [
                new Serial(),
                new Integer(size: Integer::SIZE_REGULAR, unsigned: true, unique: true),
            ],

            [
                new Serial(size: Integer::SIZE_SMALL),
                new Integer(size: Integer::SIZE_SMALL, unsigned: true, unique: true),
            ],

        ];
    }
}
