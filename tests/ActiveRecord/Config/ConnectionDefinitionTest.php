<?php

namespace Test\ICanBoogie\ActiveRecord\Config;

use ICanBoogie\ActiveRecord\Config\ConnectionDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function print_r;

final class ConnectionDefinitionTest extends TestCase
{
    /**
     * @return iterable<string, array{ non-empty-string, non-empty-string, string }>
     */
    public static function provide_dsn_passwords(): iterable
    {
        yield 'pgsql semicolon' => [
            'pgsql:host=localhost;port=5432;dbname=app;user=alice;password=s3cret',
            'pgsql:host=localhost;port=5432;dbname=app;user=alice;password=*****',
            's3cret',
        ];

        yield 'pgsql semicolon middle' => [
            'pgsql:host=localhost;password=s3cret;dbname=app',
            'pgsql:host=localhost;password=*****;dbname=app',
            's3cret',
        ];

        yield 'pgsql space separated' => [
            'pgsql:host=localhost port=5432 dbname=app password=s3cret user=alice',
            'pgsql:host=localhost port=5432 dbname=app password=***** user=alice',
            's3cret',
        ];

        yield 'pgsql single quoted' => [
            "pgsql:host=localhost;password='s3c;ret \\'pw\\'';dbname=app",
            'pgsql:host=localhost;password=*****;dbname=app',
            's3c;ret',
        ];

        yield 'pgsql double quoted' => [
            'pgsql:host=localhost;password="s3c;ret \"pw\"";dbname=app',
            'pgsql:host=localhost;password=*****;dbname=app',
            's3c;ret',
        ];

        yield 'pgsql uppercase' => [
            'pgsql:PASSWORD=s3cret;dbname=app',
            'pgsql:PASSWORD=*****;dbname=app',
            's3cret',
        ];

        yield 'uri credentials' => [
            'pgsql:postgresql://alice:s3cret@localhost:5432/app',
            'pgsql:postgresql://alice:*****@localhost:5432/app',
            's3cret',
        ];

        yield 'sqlite memory' => [
            'sqlite::memory:',
            'sqlite::memory:',
            '',
        ];
    }

    /**
     * @param non-empty-string $dsn
     */
    #[DataProvider('provide_dsn_passwords')]
    public function test_debug_info_masks_dsn_passwords(string $dsn, string $expected_dsn, string $secret): void
    {
        $definition = new ConnectionDefinition(
            id: 'primary',
            dsn: $dsn,
            username: 'us3r',
            password: 'pw_value',
        );

        $debug = $definition->__debugInfo();

        $this->assertSame($expected_dsn, $debug['dsn']);
        $this->assertSame('*****', $debug['username']);
        $this->assertSame('*****', $debug['password']);

        $dumped = print_r($definition, true);

        $this->assertStringNotContainsString('us3r', $dumped);
        $this->assertStringNotContainsString('pw_value', $dumped);

        if ($secret !== '') {
            $this->assertStringNotContainsString($secret, $dumped);
        }
    }
}
