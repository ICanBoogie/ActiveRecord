<?php

namespace Test\ICanBoogie\ActiveRecord;

use ICanBoogie\ActiveRecord\Config\ConnectionDefinition;
use ICanBoogie\ActiveRecord\Connection;
use ICanBoogie\ActiveRecord\ConnectionNotEstablished;
use ICanBoogie\ActiveRecord\ConnectionRegistry;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Test\ICanBoogie\Fixtures;

use function uniqid;

#[Group("db")]
final class ConnectionRegistryTest extends TestCase
{
    private ConnectionRegistry $connections;

    protected function setUp(): void
    {
        $this->connections = new ConnectionRegistry([
            new ConnectionDefinition(
                id: 'one',
                dsn: Fixtures::dsn(),
                username: Fixtures::username(),
                password: Fixtures::password(),
            ),
            new ConnectionDefinition(id: 'bad', dsn: 'mysql:dbname=bad_database' . uniqid()),
        ]);
    }

    public function test_connection_for_id(): void
    {
        $get = $this->connections->connection_for_id(...);
        $actual = $get('one');

        $this->assertSame('one', $actual->id);
        $this->assertSame($actual, $get('one'));
    }

    public function test_definitions_are_indexed_by_id(): void
    {
        $this->assertEquals([ 'one', 'bad' ], array_keys($this->connections->definitions));
    }

    public function test_should_fail_to_establish_connection(): void
    {
        $this->expectException(ConnectionNotEstablished::class);

        $this->connections->connection_for_id('bad');
    }

    public function test_disconnect_only_disconnects_established_connections(): void
    {
        $pdo = $this->connections->connection_for_id('one')->pdo;
        $pdo->beginTransaction();

        // Connecting "bad" would throw.
        $this->connections->disconnect();

        $this->assertFalse($pdo->inTransaction());
        $this->assertNotSame($pdo, $this->connections->connection_for_id('one')->pdo);
    }

    public function test_disconnect_disconnects_all_connections_even_when_one_throws(): void
    {
        $connections = new ConnectionRegistry([
            new ConnectionDefinition(id: 'one', dsn: 'sqlite::memory:'),
            new ConnectionDefinition(id: 'two', dsn: 'sqlite::memory:'),
            new ConnectionDefinition(id: 'three', dsn: 'sqlite::memory:'),
        ]);

        $one = $connections->connection_for_id('one');
        $two = $connections->connection_for_id('two');
        $three = $connections->connection_for_id('three');

        $failing_pdo = new class ('sqlite::memory:') extends PDO {
            public function inTransaction(): bool
            {
                return true;
            }

            public function rollBack(): bool
            {
                throw new PDOException("Rollback failed");
            }
        };

        new ReflectionProperty(Connection::class, 'established_pdo')
            ->setValue($one, $failing_pdo);

        $caught = null;

        try {
            $connections->disconnect();
        } catch (PDOException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught);
        $this->assertSame("Rollback failed", $caught->getMessage());
        $this->assertFalse($one->__debugInfo()['connected']);
        $this->assertFalse($two->__debugInfo()['connected']);
        $this->assertFalse($three->__debugInfo()['connected']);
    }

    public function test_dump_does_not_expose_the_credentials(): void
    {
        $connections = new ConnectionRegistry([
            new ConnectionDefinition('dumped', 'sqlite::memory:', username: 'us3r', password: 's3cret'),
        ]);

        $actual = print_r($connections, true);

        $this->assertStringContainsString('[dsn] => sqlite::memory:', $actual);
        $this->assertStringNotContainsString('us3r', $actual);
        $this->assertStringNotContainsString('s3cret', $actual);
    }

    public function test_iterator(): void
    {
        $connections = new ConnectionRegistry([
            new ConnectionDefinition(
                id: 'one',
                dsn: Fixtures::dsn(),
                username: Fixtures::username(),
                password: Fixtures::password(),
            ),
            new ConnectionDefinition(
                id: 'two',
                dsn: Fixtures::dsn(),
                username: Fixtures::username(),
                password: Fixtures::password(),
            ),
        ]);

        $actual = [];

        foreach ($connections->connection_iterator() as $id => $defined) {
            $actual[$id] = $defined->instantiated;

            $this->assertEquals($id, $defined->get()->id);
        }

        $this->assertEquals([ 'one' => false, 'two' => false ], $actual);

        $actual = [];

        foreach ($connections->connection_iterator() as $id => $defined) {
            $actual[$id] = $defined->instantiated;
        }

        $this->assertEquals([ 'one' => true, 'two' => true ], $actual);
    }
}
