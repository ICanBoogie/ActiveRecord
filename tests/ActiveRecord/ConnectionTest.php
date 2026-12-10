<?php

namespace Test\ICanBoogie\ActiveRecord;

use ICanBoogie\ActiveRecord\Config\ConnectionDefinition;
use ICanBoogie\ActiveRecord\Connection;
use ICanBoogie\ActiveRecord\ConnectionNotEstablished;
use ICanBoogie\ActiveRecord\ConnectionTelemetry;
use LogicException;
use PDO;
use PDOException;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use SensitiveParameterValue;
use Test\ICanBoogie\DbTestCase;
use Test\ICanBoogie\Fixtures;
use Throwable;
use WeakReference;

use function array_map;
use function array_values;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function is_scalar;

#[Group("db")]
final class ConnectionTest extends DbTestCase
{
    private string $id;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->id = 'db' . uniqid();

        $this->connection = Fixtures::connection(
            new ConnectionDefinition(
                id: $this->id,
                dsn: Fixtures::dsn(),
                username: Fixtures::username(),
                password: Fixtures::password(),
                charset_and_collate: 'ascii/bin',
                time_zone: '+02:30',
            )
        );
    }

    public function test_get_id(): void
    {
        $this->assertSame($this->id, $this->connection->id);
    }

    public function test_get_charset(): void
    {
        $this->assertSame('ascii', $this->connection->charset);
    }

    public function test_get_collate(): void
    {
        $this->assertSame('ascii_bin', $this->connection->collate);
    }

    public function test_get_timezone(): void
    {
        $this->assertSame('+02:30', $this->connection->timezone);
    }

    public function test_quote_identifier(): void
    {
        $quote = $this->connection->driver_name === 'pgsql' ? '"identifier"' : '`identifier`';

        $this->assertSame($quote, $this->connection->quote_identifier('identifier'));
    }

    public function test_transaction_commits_and_returns_the_result(): void
    {
        $table = $this->create_transaction_table();

        $result = $this->connection->transaction(function () use ($table) {
            $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (1)");

            $this->assertTrue($this->connection->pdo->inTransaction());

            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertFalse($this->connection->pdo->inTransaction());
        $this->assertSame(1, $this->count_rows($table));
    }

    public function test_transaction_rolls_back_when_the_callback_throws(): void
    {
        $table = $this->create_transaction_table();

        $message = null;

        try {
            $this->connection->transaction(function () use ($table) {
                $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (1)");

                throw new RuntimeException("Oops");
            });
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        $this->assertSame("Oops", $message);

        $this->assertFalse($this->connection->pdo->inTransaction());
        $this->assertSame(0, $this->count_rows($table));
    }

    public function test_nested_transaction_is_released_into_the_outer_transaction(): void
    {
        $table = $this->create_transaction_table();

        $this->connection->pdo->beginTransaction();
        $this->connection->transaction(
            fn() => $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (1)")
        );

        $this->assertTrue($this->connection->pdo->inTransaction(), "the outer transaction is not committed");
        $this->assertSame(1, $this->count_rows($table));

        $this->connection->pdo->rollBack();

        $this->assertSame(0, $this->count_rows($table));
    }

    public function test_nested_transaction_rolls_back_only_its_own_work(): void
    {
        $table = $this->create_transaction_table();

        $this->connection->transaction(function () use ($table) {
            $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (1)");

            try {
                $this->connection->transaction(function () use ($table) {
                    $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (2)");

                    throw new RuntimeException("Oops");
                });
            } catch (RuntimeException) {
                // The outer transaction carries on.
            }

            $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (3)");
        });

        $this->assertSame([ 1, 3 ], $this->ids($table));
    }

    public function test_nested_transactions_use_distinct_savepoints(): void
    {
        $table = $this->create_transaction_table();

        $this->connection->transaction(function () use ($table) {
            $this->connection->transaction(function () use ($table) {
                $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (1)");

                try {
                    $this->connection->transaction(function () use ($table) {
                        $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (2)");

                        throw new RuntimeException("Oops");
                    });
                } catch (RuntimeException) {
                    // expected
                }
            });

            $this->connection->transaction(
                fn() => $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (3)")
            );
        });

        $this->assertSame([ 1, 3 ], $this->ids($table));
    }

    public function test_failing_nested_transaction_rolls_back_everything_when_not_caught(): void
    {
        $table = $this->create_transaction_table();

        try {
            $this->connection->transaction(function () use ($table) {
                $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (1)");

                $this->connection->transaction(function () use ($table) {
                    $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (2)");

                    throw new RuntimeException("Oops");
                });
            });
        } catch (RuntimeException) {
            // expected
        }

        $this->assertFalse($this->connection->pdo->inTransaction());
        $this->assertSame([], $this->ids($table));
    }

    public function test_nested_transaction_keeps_the_exception_when_the_transaction_is_discarded(): void
    {
        $actual = null;

        try {
            $this->connection->transaction(
                fn() => $this->connection->transaction(function () {
                    // Stands for what the engine does on its own, e.g. MySQL on deadlock.
                    $this->connection->pdo->exec('ROLLBACK');

                    throw new RuntimeException("Oops");
                })
            );
        } catch (Throwable $e) {
            $actual = $e->getMessage();
        }

        $this->assertSame("Oops", $actual);
        $this->assertFalse($this->connection->pdo->inTransaction());
    }

    /**
     * @return array<string, array{ bool }>
     */
    public static function provide_nesting(): array
    {
        return [ 'flat' => [ false ], 'nested' => [ true ] ];
    }

    #[DataProvider('provide_nesting')]
    public function test_transaction_does_not_commit_when_mysql_discarded_it(bool $nested): void
    {
        if ($this->connection->driver_name !== 'mysql') {
            $this->markTestSkipped("Only MySQL lets PDO believe that a discarded transaction is active.");
        }

        // Stands for a deadlock: the transaction is rolled back, and the error doesn't tell PDO.
        $procedure = 'deadlock' . uniqid();
        $this->connection->pdo->exec(
            "CREATE PROCEDURE $procedure() BEGIN ROLLBACK; SIGNAL SQLSTATE '40001' SET MESSAGE_TEXT = 'Deadlock'; END"
        );
        $deadlock = fn() => $this->connection->pdo->exec("CALL $procedure()");
        $actual = [];

        try {
            $this->connection->transaction(function () use ($nested, $deadlock, &$actual) {
                $this->connection->after_commit(function () use (&$actual) {
                    $actual[] = 'ran';
                });

                try {
                    $nested ? $this->connection->transaction($deadlock) : $deadlock();
                } catch (PDOException $e) {
                    $actual[] = $e->getCode();
                }
            });
        } catch (PDOException) {
            $actual[] = 'failed';
        } finally {
            $this->connection->pdo->exec("DROP PROCEDURE $procedure");
        }

        $this->assertSame([ '40001', 'failed' ], $actual);
    }

    public function test_after_commit_runs_immediately_without_a_transaction(): void
    {
        $actual = [];

        $this->connection->after_commit(function () use (&$actual) {
            $actual[] = 'ran';
        });

        $this->assertSame([ 'ran' ], $actual);
    }

    public function test_after_commit_waits_for_the_outermost_commit(): void
    {
        $actual = [];
        $log = function (string $entry) use (&$actual): void {
            $actual[] = $entry;
        };

        $this->connection->transaction(function () use ($log) {
            $this->connection->after_commit(fn() => $log('first'));

            $this->connection->transaction(
                fn() => $this->connection->after_commit(
                    fn() => $log($this->connection->pdo->inTransaction() ? 'too early' : 'second')
                )
            );

            $log('end of transaction');
        });

        $this->assertSame([ 'end of transaction', 'first', 'second' ], $actual);
    }

    public function test_after_commit_is_dropped_on_rollback(): void
    {
        $actual = [];

        try {
            $this->connection->transaction(function () use (&$actual) {
                $this->connection->after_commit(function () use (&$actual) {
                    $actual[] = 'ran';
                });

                throw new RuntimeException("Oops");
            });
        } catch (RuntimeException) {
            // expected
        }

        // A later transaction must not run what was left behind.
        $this->connection->transaction(fn() => null);

        $this->assertSame([], $actual);
    }

    public function test_after_commit_is_dropped_with_its_savepoint(): void
    {
        $actual = [];
        $log = function (string $entry) use (&$actual): void {
            $actual[] = $entry;
        };

        $this->connection->transaction(function () use ($log) {
            $this->connection->after_commit(fn() => $log('before'));

            try {
                $this->connection->transaction(function () use ($log) {
                    $this->connection->transaction(
                        fn() => $this->connection->after_commit(fn() => $log('released, then rolled back'))
                    );

                    $this->connection->after_commit(fn() => $log('rolled back'));

                    throw new RuntimeException("Oops");
                });
            } catch (RuntimeException) {
                // The outer transaction carries on.
            }

            $this->connection->after_commit(fn() => $log('after'));
        });

        $this->assertSame([ 'before', 'after' ], $actual);
    }

    public function test_after_commit_rejects_a_transaction_it_cannot_follow(): void
    {
        $this->connection->pdo->beginTransaction();

        $this->expectException(LogicException::class);

        $this->connection->transaction(
            fn() => $this->connection->after_commit(fn() => null)
        );
    }

    public function test_after_commit_callback_that_throws_does_not_undo_the_commit(): void
    {
        $table = $this->create_transaction_table();
        $actual = [];

        try {
            $this->connection->transaction(function () use ($table, &$actual) {
                $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (1)");
                $this->connection->after_commit(fn() => throw new RuntimeException("Oops"));
                $this->connection->after_commit(function () use (&$actual) {
                    $actual[] = 'ran';
                });
            });
        } catch (RuntimeException $e) {
            $actual[] = $e->getMessage();
        }

        $this->assertSame([ 'Oops' ], $actual);
        $this->assertSame([ 1 ], $this->ids($table));
    }

    public function test_after_commit_does_not_run_when_a_failed_statement_prevents_the_commit(): void
    {
        $table = $this->create_transaction_table();
        $actual = [];

        try {
            $this->connection->transaction(function () use ($table, &$actual) {
                $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (1)");
                $this->connection->after_commit(function () use (&$actual) {
                    $actual[] = 'ran';
                });

                try {
                    $this->connection->pdo->exec("INSERT INTO missing_table (id) VALUES (1)");
                } catch (PDOException) {
                    // PostgreSQL aborts the transaction, the other engines carry on.
                }
            });
        } catch (PDOException) {
            $actual[] = 'failed';
        }

        $aborted = $this->connection->driver_name === 'pgsql';

        $this->assertSame($aborted ? [ 'failed' ] : [ 'ran' ], $actual);
        $this->assertSame($aborted ? [] : [ 1 ], $this->ids($table));
    }

    public function test_transaction_rolls_back_when_the_commit_fails(): void
    {
        if ($this->connection->driver_name === 'mysql') {
            $this->markTestSkipped("MySQL has no deferred constraints.");
        }

        $parent = 'tx' . uniqid();
        $child = $parent . '_child';
        $this->connection->pdo->exec("CREATE TABLE $parent (id INTEGER PRIMARY KEY)");
        $this->connection->pdo->exec(
            "CREATE TABLE $child (id INTEGER REFERENCES $parent (id) DEFERRABLE INITIALLY DEFERRED)"
        );
        $actual = [];

        try {
            $this->connection->transaction(function () use ($child, &$actual) {
                $this->connection->pdo->exec("INSERT INTO $child (id) VALUES (1)");
                $this->connection->after_commit(function () use (&$actual) {
                    $actual[] = 'ran';
                });
            });
        } catch (PDOException) {
            $actual[] = 'failed';
        }

        $this->assertSame([ 'failed' ], $actual);
        $this->assertFalse($this->connection->pdo->inTransaction());
        $this->assertSame([], $this->ids($child));
    }

    public function test_after_commit_registered_by_a_callback_runs_right_away(): void
    {
        $actual = [];
        $log = function (string $entry) use (&$actual): void {
            $actual[] = $entry;
        };

        $this->connection->transaction(function () use ($log) {
            $this->connection->after_commit(function () use ($log) {
                $log('first');
                $this->connection->after_commit(fn() => $log('inner'));
            });
            $this->connection->after_commit(fn() => $log('second'));
        });

        $this->assertSame([ 'first', 'inner', 'second' ], $actual);
    }

    public function test_nested_transaction_with_a_failed_statement_leaves_the_outer_transaction_usable(): void
    {
        $table = $this->create_transaction_table();
        $actual = [];

        $this->connection->transaction(function () use ($table, &$actual) {
            $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (1)");

            try {
                $this->connection->transaction(function () use ($table, &$actual) {
                    $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (2)");
                    $this->connection->after_commit(function () use (&$actual) {
                        $actual[] = 'ran';
                    });

                    try {
                        $this->connection->pdo->exec("INSERT INTO missing_table (id) VALUES (1)");
                    } catch (PDOException) {
                        // PostgreSQL aborts the transaction, the other engines carry on.
                    }
                });
            } catch (PDOException) {
                $actual[] = 'failed';
            }

            $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (3)");
        });

        $aborted = $this->connection->driver_name === 'pgsql';

        $this->assertSame($aborted ? [ 'failed' ] : [ 'ran' ], $actual);
        $this->assertSame($aborted ? [ 1, 3 ] : [ 1, 2, 3 ], $this->ids($table));
    }

    public function test_test_transaction_runs_after_commit_callbacks_and_is_rolled_back(): void
    {
        $table = $this->create_transaction_table();
        $actual = [];
        $log = function (string $entry) use (&$actual): void {
            $actual[] = $entry;
        };

        $this->connection->begin_test_transaction();
        $this->connection->after_commit(fn() => $log('without transaction'));
        $this->connection->transaction(function () use ($table, $log) {
            $this->connection->transaction(function () use ($table, $log) {
                $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (1)");
                $this->connection->after_commit(fn() => $log('committed'));
            });

            $log('end of transaction');
        });
        $this->connection->transaction(
            fn() => $this->connection->after_commit(fn() => $log('next transaction'))
        );
        $this->connection->rollback_test_transaction();

        $this->assertSame(
            [ 'without transaction', 'end of transaction', 'committed', 'next transaction' ],
            $actual
        );
        $this->assertFalse($this->connection->pdo->inTransaction());
        $this->assertSame([], $this->ids($table));
    }

    public function test_test_transaction_drops_after_commit_callbacks_of_a_failed_transaction(): void
    {
        $table = $this->create_transaction_table();
        $actual = [];

        $this->connection->begin_test_transaction();

        try {
            $this->connection->transaction(function () use ($table, &$actual) {
                $this->connection->pdo->exec("INSERT INTO $table (id) VALUES (1)");
                $this->connection->after_commit(function () use (&$actual) {
                    $actual[] = 'ran';
                });

                throw new RuntimeException("Oops");
            });
        } catch (RuntimeException) {
            // expected
        }

        $this->connection->transaction(fn() => null);
        $ids = $this->ids($table);
        $this->connection->rollback_test_transaction();

        $this->assertSame([], $actual);
        $this->assertSame([], $ids);
    }

    public function test_after_commit_rejects_a_manual_transaction_after_a_test_transaction(): void
    {
        $this->connection->begin_test_transaction();
        $this->connection->rollback_test_transaction();
        $this->connection->pdo->beginTransaction();

        $this->expectException(LogicException::class);

        $this->connection->after_commit(fn() => null);
    }

    public function test_disconnect_rolls_back_and_connects_again_when_needed(): void
    {
        // Held like a statement would, so that the rollback can't be left to the server.
        $pdo = $this->connection->pdo;
        $pdo->beginTransaction();

        $this->connection->disconnect();
        $actual = $this->connection->pdo;

        $this->assertFalse($pdo->inTransaction());
        $this->assertNotSame($pdo, $actual);
        $this->assertSame(PDO::ERRMODE_EXCEPTION, $actual->getAttribute(PDO::ATTR_ERRMODE));
    }

    public function test_disconnect_ends_the_test_transaction(): void
    {
        $this->connection->begin_test_transaction();
        $this->connection->disconnect();
        $this->connection->pdo->beginTransaction();

        $this->expectException(LogicException::class);

        $this->connection->after_commit(fn() => null);
    }

    public function test_disconnect_inside_a_transaction_prevents_the_commit(): void
    {
        $actual = [];

        try {
            $this->connection->transaction(function () use (&$actual) {
                $this->connection->after_commit(function () use (&$actual) {
                    $actual[] = 'ran';
                });
                $this->connection->disconnect();
            });
        } catch (PDOException) {
            $actual[] = 'failed';
        }

        $this->assertSame([ 'failed' ], $actual);
        $this->assertFalse($this->connection->__debugInfo()['connected']);
    }

    public function test_disconnect_and_reconnect_inside_transaction_does_not_commit_new_pdo(): void
    {
        $actual = [];

        try {
            $this->connection->transaction(function () use (&$actual) {
                $this->connection->after_commit(function () use (&$actual) {
                    $actual[] = 'ran';
                });
                $this->connection->disconnect();
                $this->connection->pdo->beginTransaction();
            });
        } catch (PDOException) {
            $actual[] = 'failed';
        }

        $this->assertSame([ 'failed' ], $actual);
        $this->assertTrue($this->connection->pdo->inTransaction());
        $this->connection->pdo->rollBack();
    }

    public function test_disconnect_and_reconnect_inside_savepoint_does_not_release_on_new_pdo(): void
    {
        $actual = [];

        $this->connection->begin_test_transaction();

        try {
            $this->connection->transaction(function () use (&$actual) {
                $this->connection->after_commit(function () use (&$actual) {
                    $actual[] = 'ran';
                });
                $this->connection->disconnect();
                $this->connection->pdo->beginTransaction();
            });
        } catch (PDOException) {
            $actual[] = 'failed';
        }

        $this->assertSame([ 'failed' ], $actual);
        $this->assertTrue($this->connection->pdo->inTransaction());
        $this->connection->pdo->rollBack();
    }

    public function test_disconnected_connection_does_not_reconnect_on_transaction_checks(): void
    {
        $this->connection->begin_test_transaction();
        $this->connection->disconnect();

        $this->assertFalse($this->connection->is_in_transaction());

        $ran = false;
        $this->connection->after_commit(function () use (&$ran) {
            $ran = true;
        });
        $this->assertTrue($ran);

        $this->connection->rollback_test_transaction();

        $this->assertFalse($this->connection->__debugInfo()['connected']);
    }

    public function test_disconnected_connection_does_not_reconnect_when_transaction_throws(): void
    {
        try {
            $this->connection->transaction(function () {
                $this->connection->disconnect();

                throw new RuntimeException("Oops");
            });
        } catch (RuntimeException) {
            // expected
        }

        $this->assertFalse($this->connection->__debugInfo()['connected']);
    }

    public function test_disconnected_connection_does_not_reconnect_when_savepoint_throws(): void
    {
        $this->connection->begin_test_transaction();

        try {
            $this->connection->transaction(function () {
                $this->connection->disconnect();

                throw new RuntimeException("Oops");
            });
        } catch (RuntimeException) {
            // expected
        }

        $this->assertFalse($this->connection->__debugInfo()['connected']);
    }

    public function test_rollback_failure_does_not_mask_original_exception(): void
    {
        $connection = new Connection(new ConnectionDefinition('failing', 'sqlite::memory:'));
        $failing_pdo = new class ('sqlite::memory:') extends PDO {
            public function beginTransaction(): bool
            {
                return true;
            }

            public function inTransaction(): bool
            {
                return true;
            }

            public function rollBack(): bool
            {
                throw new PDOException("Connection lost during rollback");
            }
        };

        new ReflectionProperty(Connection::class, 'established_pdo')
            ->setValue($connection, $failing_pdo);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Original error");

        $connection->transaction(function () {
            throw new RuntimeException("Original error");
        });
    }

    public function test_reconnect_failure_throws_connection_not_established(): void
    {
        $reflection = new ReflectionClass(Connection::class);
        $connection = $reflection->newInstanceWithoutConstructor();
        $definition = new ConnectionDefinition('bad', 'mysql:dbname=bad_database' . uniqid());

        foreach ([
            'id' => $definition->id,
            'driver_name' => 'mysql',
            'charset' => 'utf8mb4',
            'collate' => 'utf8mb4_unicode_ci',
            'timezone' => '+00:00',
            'table_name_prefix' => '',
            'telemetry' => new ConnectionTelemetry($definition->id),
            'definition' => new SensitiveParameterValue($definition),
        ] as $property => $value) {
            new ReflectionProperty(Connection::class, $property)->setValue($connection, $value);
        }

        foreach ([
            fn() => $connection->prepare('SELECT 1'),
            fn() => $connection->query('SELECT 1'),
            fn() => $connection->exec('SELECT 1'),
        ] as $call) {
            try {
                $call();
                $this->fail("Expected ConnectionNotEstablished");
            } catch (ConnectionNotEstablished $e) {
                $this->assertSame($definition->id, $e->id);
            }
        }
    }

    public function test_dump_does_not_expose_the_password(): void
    {
        // SQLite ignores the credentials, which allows a password that can be searched for.
        $connection = new Connection(new ConnectionDefinition('dumped', 'sqlite::memory:', password: 's3cret'));
        $connection->disconnect();

        $actual = print_r($connection, true);

        $this->assertStringContainsString('[id] => dumped', $actual);
        $this->assertStringNotContainsString('s3cret', $actual);
        $this->assertFalse($connection->__debugInfo()['connected'], "print_r() must not connect");

        // Neither of these calls __debugInfo(). var_export() warns that the driver references the connection back.
        $actual = @var_export($connection, true) . print_r((array) $connection, true);

        $this->assertStringNotContainsString('s3cret', $actual);
    }

    public function test_default_charset_and_collate(): void
    {
        $connection = new Connection(new ConnectionDefinition('defaults', 'sqlite::memory:'));
        $connection->disconnect();

        $this->assertSame('utf8mb4', $connection->charset);
        $this->assertSame('utf8mb4_unicode_ci', $connection->collate);
    }

    public function test_mysql_init_command_uses_single_quotes_and_collate(): void
    {
        $reflection = new ReflectionClass(Connection::class);
        $connection = $reflection->newInstanceWithoutConstructor();

        foreach ([
            'driver_name' => 'mysql',
            'charset' => 'ascii',
            'collate' => 'ascii_bin',
            'timezone' => '+02:30',
        ] as $property => $value) {
            new ReflectionProperty(Connection::class, $property)->setValue($connection, $value);
        }

        $options = new ReflectionMethod(Connection::class, 'make_options')->invoke($connection);

        $this->assertSame(
            [ Mysql::ATTR_INIT_COMMAND => "SET NAMES ascii COLLATE ascii_bin, time_zone = '+02:30'" ],
            $options
        );
    }

    public function test_mysql_session_uses_collate_and_timezone(): void
    {
        if ($this->connection->driver_name !== 'mysql') {
            $this->markTestSkipped("MySQL only.");
        }

        $row = $this->connection->query('SELECT @@collation_connection, @@time_zone')->one(PDO::FETCH_NUM);

        $this->assertSame([ 'ascii_bin', '+02:30' ], $row);
    }

    public function test_disconnect_resets_telemetry(): void
    {
        $this->connection->query('SELECT 1');

        $this->assertGreaterThan(0, $this->connection->telemetry->execute_count);
        $this->assertNotEmpty($this->connection->telemetry->record_execute_time);

        $this->connection->disconnect();

        $this->assertSame(0, $this->connection->telemetry->execute_count);
        $this->assertSame([], $this->connection->telemetry->record_execute_time);
    }

    public function test_connection_is_freed_without_cyclic_gc(): void
    {
        $was_enabled = gc_enabled();
        gc_disable();

        try {
            $connection = new Connection(new ConnectionDefinition('ephemeral', 'sqlite::memory:'));
            $weak = WeakReference::create($connection);
            unset($connection);

            $this->assertNull($weak->get(), "Connection must not be kept alive by a reference cycle.");
        } finally {
            if ($was_enabled) {
                gc_enable();
            }
        }
    }

    public function test_list_tables_and_drop_tables_with_foreign_keys(): void
    {
        $suffix = uniqid();
        $parent = "fk_parent_$suffix";
        $child = "fk_child_$suffix";

        $this->connection->exec("CREATE TABLE $parent (id INT PRIMARY KEY)");
        $this->connection->exec(
            "CREATE TABLE $child (id INT PRIMARY KEY, parent_id INT NOT NULL, FOREIGN KEY (parent_id) REFERENCES $parent (id))"
        );

        try {
            $tables = $this->connection->driver->list_tables();
            $this->assertContains($parent, $tables);
            $this->assertContains($child, $tables);

            // Drop parent before child to verify foreign key constraints do not block dropping.
            $this->connection->driver->drop_tables($parent, $child);
            $this->connection->driver->drop_tables(); // No-op when empty.

            $this->assertFalse($this->connection->table_exists($parent));
            $this->assertFalse($this->connection->table_exists($child));
        } finally {
            $this->connection->driver->drop_tables($child, $parent);
        }
    }

    public function test_drop_all_tables_respects_prefix(): void
    {
        $prefix = 'p' . uniqid() . '_';
        $other = 'other_' . uniqid();

        $prefixed = new Connection(
            new ConnectionDefinition(
                id: 'prefixed_' . uniqid(),
                dsn: Fixtures::dsn(),
                username: Fixtures::username(),
                password: Fixtures::password(),
                table_name_prefix: $prefix,
            )
        );

        $parent = "{$prefix}parent";
        $child = "{$prefix}child";

        $prefixed->exec("CREATE TABLE $parent (id INT PRIMARY KEY)");
        $prefixed->exec(
            "CREATE TABLE $child (id INT PRIMARY KEY, parent_id INT NOT NULL, FOREIGN KEY (parent_id) REFERENCES $parent (id))"
        );
        $prefixed->exec("CREATE TABLE $other (id INT PRIMARY KEY)");

        try {
            $prefixed->drop_all_tables();

            $this->assertFalse($prefixed->table_exists('parent'));
            $this->assertFalse($prefixed->table_exists('child'));
            $this->assertTrue($prefixed->driver->table_exists($other));
        } finally {
            $prefixed->driver->drop_tables($child, $parent, $other);
            $prefixed->disconnect();
        }
    }

    public function test_drop_all_tables_without_prefix(): void
    {
        $connection = new Connection(new ConnectionDefinition('all', 'sqlite::memory:'));
        $connection->exec('CREATE TABLE parent (id INTEGER PRIMARY KEY AUTOINCREMENT)');
        $connection->exec(
            'CREATE TABLE child (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER NOT NULL REFERENCES parent (id))'
        );

        $connection->drop_all_tables();

        $this->assertSame([], $connection->driver->list_tables());
        $connection->disconnect();
    }

    private function create_transaction_table(): string
    {
        $table = 'tx' . uniqid();

        $this->connection->pdo->exec("CREATE TABLE $table (id INTEGER)");

        return $table;
    }

    private function count_rows(string $table): int
    {
        $statement = $this->connection->pdo->query("SELECT COUNT(*) FROM $table");
        assert($statement !== false);

        return (int) $statement->fetchColumn();
    }

    /**
     * @return list<int>
     */
    private function ids(string $table): array
    {
        $statement = $this->connection->pdo->query("SELECT id FROM $table ORDER BY id");
        assert($statement !== false);

        return array_values(array_map(fn(mixed $id) => (int) (is_scalar($id) ? $id : 0), $statement->fetchAll(PDO::FETCH_COLUMN)));
    }
}
