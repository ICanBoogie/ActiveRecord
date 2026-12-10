<?php

namespace ICanBoogie\ActiveRecord;

use ICanBoogie\ActiveRecord\Config\ConnectionDefinition;
use ICanBoogie\ActiveRecord\Driver\MySQLDriver;
use ICanBoogie\ActiveRecord\Driver\PostgreSQLDriver;
use ICanBoogie\ActiveRecord\Driver\SQLiteDriver;
use Closure;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use Pdo\Mysql;
use RuntimeException;
use SensitiveParameterValue;
use Throwable;
use WeakReference;

use function array_filter;
use function array_splice;
use function count;
use function explode;
use function str_starts_with;
use function strtr;

/**
 * A connection to a database.
 */
class Connection
{
    public readonly string $id;

    /**
     * Prefix to prepend to every table name.
     *
     * If set to "dev", all table names will be named like "dev_nodes", "dev_contents", etc.
     * This is a convenient way of creating a namespace for tables in a shared database.
     * By default, the prefix is the empty string, that is there is not prefix.
     */
    public readonly string $table_name_prefix;

    /**
     * Charset for the connection. Also used to specify the charset while creating tables.
     */
    public readonly string $charset;

    /**
     * Used to specify the collate while creating tables.
     */
    public readonly string $collate;

    /**
     * Timezone of the connection.
     */
    public readonly string $timezone;

    /**
     * Driver name for the connection.
     */
    public readonly string $driver_name;
    public readonly Driver $driver;

    /**
     * The PDO instance of the connection, a new one after {@see disconnect()}.
     */
    public PDO $pdo {
        get => $this->established_pdo ??= $this->new_pdo();
    }

    public readonly ConnectionTelemetry $telemetry;

    private ?PDO $established_pdo = null;

    /**
     * The definition, wrapped to keep its password out of `var_export()` and array casts.
     *
     * @var SensitiveParameterValue<ConnectionDefinition>
     */
    private readonly SensitiveParameterValue $definition;

    /**
     * Number of savepoints alive, used to name them.
     */
    private int $savepoint_depth = 0;

    /**
     * Whether the active transaction was begun by {@see begin_test_transaction()}.
     */
    private bool $in_test_transaction = false;

    /**
     * Callbacks waiting for the commit, or `null` when no {@see transaction()} is going to run them.
     *
     * @var list<Closure(): mixed>|null
     */
    private ?array $after_commit_callbacks = null;

    /**
     * Establish a connection to a database.
     *
     * Custom options can be specified using the driver-specific connection options. See
     * {@see Options}.
     *
     * @link http://www.php.net/manual/en/pdo.construct.php
     * @link http://dev.mysql.com/doc/refman/5.5/en/time-zone-support.html
     */
    public function __construct(ConnectionDefinition $definition)
    {
        $this->definition = new SensitiveParameterValue($definition);
        $this->id = $definition->id;

        $this->table_name_prefix = $definition->table_name_prefix
            ? $definition->table_name_prefix . '_'
            : '';

        [ $this->charset, $this->collate ] = extract_charset_and_collate(
            $definition->charset_and_collate
        );

        $this->timezone = $definition->time_zone;
        $this->driver_name = $this->resolve_driver_name($definition->dsn);
        $this->driver = $this->resolve_driver($this->driver_name);
        $this->telemetry = new ConnectionTelemetry($this->id);

        // Connect right away, so that an invalid definition fails here.
        $this->established_pdo = $this->new_pdo();
    }

    /**
     * @throws ConnectionNotEstablished
     */
    private function new_pdo(): PDO
    {
        $definition = $this->definition->getValue();

        try {
            $pdo = new PDO($definition->dsn, $definition->username, $definition->password, $this->make_options());

            $this->after_connection($pdo);

            return $pdo;
        } catch (PDOException $e) {
            throw new ConnectionNotEstablished(
                $this->id,
                "Connection not established: {$e->getMessage()}."
            );
        }
    }

    /**
     * Rolls back the active transaction, if any, and closes the connection. A new one is established when needed.
     *
     * Statements prepared before still use the previous connection, which the server only closes once they are gone.
     *
     * @throws PDOException if the transaction can't be rolled back. The connection is closed nonetheless.
     */
    public function disconnect(): void
    {
        try {
            if ($this->established_pdo?->inTransaction()) {
                $this->established_pdo->rollBack();
            }
        } finally {
            $this->established_pdo = null;
            $this->in_test_transaction = false;
            $this->telemetry->reset();
        }
    }

    /**
     * Keeps `var_dump()` and `print_r()` to what describes the connection.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        // Listed one by one: reading `$pdo` would connect, and `$last_insert_id` can throw.
        return [
            'id' => $this->id,
            'driver_name' => $this->driver_name,
            'table_name_prefix' => $this->table_name_prefix,
            'charset' => $this->charset,
            'collate' => $this->collate,
            'timezone' => $this->timezone,
            'connected' => $this->established_pdo !== null,
        ];
    }

    /**
     * Resolve the driver name from the DSN string.
     */
    protected function resolve_driver_name(string $dsn): string
    {
        return explode(':', $dsn, 2)[0];
    }

    /**
     * Resolves a {@see Driver} implementation.
     *
     * @throws DriverNotDefined
     */
    private function resolve_driver(string $driver_name): Driver
    {
        $ref = WeakReference::create($this);
        $connection_provider = static fn(): Connection => $ref->get()
            ?? throw new LogicException("The connection has been garbage collected.");

        return match ($driver_name) {
            'mysql' => new MySQLDriver($connection_provider),
            'pgsql' => new PostgreSQLDriver($connection_provider),
            'sqlite' => new SQLiteDriver($connection_provider),
            default => throw new DriverNotDefined($driver_name), // @phpstan-ignore-line
        };
    }

    /**
     * Called before the connection.
     *
     * May alter the options according to the driver.
     *
     * @return array<int, mixed>
     */
    private function make_options(): array
    {
        if ($this->driver_name != 'mysql') {
            return [];
        }

        $init_command = "SET NAMES $this->charset COLLATE $this->collate, time_zone = '$this->timezone'";

        return [

            Mysql::ATTR_INIT_COMMAND => $init_command,

        ];
    }

    private function after_connection(PDO $pdo): void
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        if ($this->driver_name === 'sqlite') {
            // SQLite doesn't enforce foreign keys unless asked to, for each connection.
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    /**
     * Overrides the method to resolve the statement before it is prepared, then set its fetch
     * mode and connection.
     *
     * @throws StatementNotValid if the statement can't be prepared.
     */
    public function prepare(string $statement): Statement
    {
        $statement = $this->resolve_statement($statement);

        try {
            $statement = $this->pdo->prepare($statement);
        } catch (PDOException $e) {
            throw new StatementNotValid($statement, original: $e);
        }

        return new Statement($statement, $this->telemetry);
    }

    /**
     * Overrides the method to prepare (and resolve) the statement and execute it with
     * the specified arguments and options.
     *
     * @param mixed[] $args
     */
    public function query(string $statement, array $args = []): Statement
    {
        $statement = $this->prepare($statement);

        $this->telemetry->record_execute_duration(
            $statement,
            static fn() => $statement->execute($args) // @phpstan-ignore argument.type
        );

        return $statement;
    }

    /**
     * Executes a statement.
     *
     * The statement is resolved using the {@see resolve_statement()} method before it is
     * executed.
     *
     * The execution of the statement is wrapped in a try/catch block.
     * When a {@see PDOException} is caught, it is wrapped with {@see StatementNotValid}.
     *
     * Using this method increments the `queries_count` stat.
     *
     * @return false|int @FIXME https://github.com/sebastianbergmann/phpunit/issues/4735
     * @throws StatementNotValid if the statement can't be executed.
     */
    public function exec(string $statement): bool|int
    {
        $statement = $this->resolve_statement($statement);

        try {
            return $this->telemetry->record_execute_duration(
                $statement,
                fn() => $this->pdo->exec($statement)
            );
        } catch (PDOException $e) {
            throw new StatementNotValid($statement, original: $e);
        }
    }

    /**
     * The ID of the last inserted row, or the last value from a sequence object,
     * depending on the underlying driver.
     */
    public int $last_insert_id {
        get {
            $id = $this->pdo->lastInsertId();

            if ($id === false) {
                throw new RuntimeException("Unable to retrieve last inserted ID");
            }

            return (int)$id;
        }
    }

    /**
     * Replaces placeholders with their value.
     *
     * The following placeholders are supported:
     *
     * - `{prefix}`: replaced by the {@see $table_name_prefix} property.
     * - `{charset}`: replaced by the {@see $charset} property.
     * - `{collate}`: replaced by the {@see $collate} property.
     */
    public function resolve_statement(string $statement): string
    {
        return strtr($statement, [
            '{prefix}' => $this->table_name_prefix,
            '{charset}' => $this->charset,
            '{collate}' => $this->collate,
        ]);
    }

    /**
     * Begins a transaction that isolates a test, to be ended with {@see rollback_test_transaction()}.
     *
     * For {@see transaction()} and {@see after_commit()}, code under test behaves as if there were no transaction:
     * its outermost {@see transaction()} runs in a savepoint, and the callbacks of {@see after_commit()} run when
     * that savepoint is released. It still can't begin a transaction with {@see $pdo}.
     *
     * Because nothing is ever committed, deferred constraints are not checked.
     *
     * @throws PDOException if a transaction is already active.
     */
    public function begin_test_transaction(): void
    {
        $this->pdo->beginTransaction();
        $this->in_test_transaction = true;
    }

    /**
     * Rolls back the transaction begun by {@see begin_test_transaction()}.
     *
     * @throws PDOException if there's no active transaction.
     */
    public function rollback_test_transaction(): void
    {
        $this->in_test_transaction = false;
        $this->established_pdo?->rollBack();
    }

    /**
     * Runs a callback in a transaction, or in a savepoint when a transaction is already active.
     *
     * The outermost call commits when the callback returns, and rolls back if it throws. A nested call, made while
     * a transaction is active, creates a savepoint: if the callback throws, only the work done since the savepoint
     * is rolled back, and the exception is rethrown. The caller of the outer transaction can catch it and carry on,
     * or let it roll back everything. The outer transaction is committed or rolled back by whoever began it.
     *
     * Note that MySQL commits implicitly when a DDL statement is executed, which also discards the savepoints.
     *
     * An engine can also roll back the whole transaction on its own, such as MySQL on deadlock. Let the exception out
     * of the outermost call and retry from there: what's executed after catching it is not part of the transaction.
     *
     * @template T
     *
     * @param Closure(): T $callback
     *
     * @return T The value returned by the callback.
     *
     * @throws Throwable The exception thrown by the callback.
     * @throws PDOException if the transaction can't be committed, or the savepoint released, in which case it is
     * rolled back.
     */
    public function transaction(Closure $callback): mixed
    {
        if (!$this->pdo->inTransaction()) {
            return $this->run_after_commit_callbacks(fn() => $this->commit_or_rollback($callback));
        }

        // A test transaction is never committed, releasing the savepoint of the code under test stands for it.
        if ($this->in_test_transaction && $this->after_commit_callbacks === null) {
            return $this->run_after_commit_callbacks(fn() => $this->savepoint($callback));
        }

        return $this->savepoint($callback);
    }

    /**
     * Whether a transaction is active, not counting the one begun by {@see begin_test_transaction()}.
     */
    public function is_in_transaction(): bool
    {
        // In a test transaction, only the transaction() of the code under test sets the callbacks.
        return ($this->established_pdo?->inTransaction() ?? false)
            && (!$this->in_test_transaction || $this->after_commit_callbacks !== null);
    }

    /**
     * Runs a callback once the active transaction is committed, or right away when there is no transaction.
     *
     * The callback waits for the outermost {@see transaction()} to commit. It is dropped if that transaction, or the
     * savepoint it was registered in, is rolled back. Callbacks run in the order they were registered, except that a
     * callback registered by another one runs right away, ahead of those still waiting.
     *
     * An exception thrown by a callback comes out of {@see transaction()} although the transaction is committed, and
     * the callbacks that follow don't run.
     *
     * Note that callbacks are not reliable when MySQL commits implicitly because of a DDL statement.
     *
     * @param Closure(): mixed $callback
     *
     * @throws LogicException if the active transaction was not begun by {@see transaction()}, because its commit
     * can't be observed. Test transactions are the exception, see {@see begin_test_transaction()}.
     */
    public function after_commit(Closure $callback): void
    {
        if ($this->after_commit_callbacks !== null) {
            $this->after_commit_callbacks[] = $callback;

            return;
        }

        if ($this->established_pdo?->inTransaction() && !$this->in_test_transaction) {
            throw new LogicException("after_commit() requires the transaction to be begun with transaction()");
        }

        $callback();
    }

    /**
     * Runs a transaction, then the callbacks that were waiting for it to be committed.
     *
     * @template T
     *
     * @param Closure(): T $transaction
     *
     * @return T
     *
     * @throws Throwable
     */
    private function run_after_commit_callbacks(Closure $transaction): mixed
    {
        $this->after_commit_callbacks = [];

        try {
            $result = $transaction();
            $callbacks = $this->after_commit_callbacks ?? [];
        } finally {
            $this->after_commit_callbacks = null;
        }

        foreach ($callbacks as $callback) {
            $callback();
        }

        return $result;
    }

    /**
     * Runs a callback in a new transaction.
     *
     * @template T
     *
     * @param Closure(): T $callback
     *
     * @return T
     *
     * @throws Throwable
     */
    private function commit_or_rollback(Closure $callback): mixed
    {
        $pdo = $this->pdo;
        $pdo->beginTransaction();

        try {
            $result = $callback();

            if ($this->established_pdo !== $pdo) {
                throw new PDOException("The connection was closed during the transaction.");
            }

            // COMMIT silently does nothing on PostgreSQL after a failed statement, and on MySQL after it discarded
            // the transaction, e.g. on deadlock, which PDO only learns from the next statement. Running one makes
            // either of them throw. MySQL gets `DO`, because `exec()` would leave the result of `SELECT` pending.
            match ($this->driver_name) {
                'mysql' => $pdo->exec('DO 1'),
                'pgsql' => $pdo->exec('SELECT 1'),
                default => null,
            };

            $pdo->commit();
        } catch (Throwable $e) {
            // A failed COMMIT leaves the transaction open on SQLite, but not on PostgreSQL.
            if ($this->established_pdo === $pdo && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (PDOException) {
                    // The connection may have dropped; this exception would hide the original one.
                }
            }

            throw $e;
        }

        return $result;
    }

    /**
     * Runs a callback in a savepoint.
     *
     * @template T
     *
     * @param Closure(): T $callback
     *
     * @return T
     *
     * @throws Throwable
     */
    private function savepoint(Closure $callback): mixed
    {
        // The depth makes the name unique among the savepoints that are alive.
        $name = 'sp_' . ++$this->savepoint_depth;
        $after_commit_count = count($this->after_commit_callbacks ?? []);
        $pdo = $this->pdo;

        try {
            $pdo->exec("SAVEPOINT $name");

            try {
                $result = $callback();

                if ($this->established_pdo !== $pdo) {
                    throw new PDOException("The connection was closed during the transaction.");
                }

                // Fails on PostgreSQL after a failed statement, the savepoint must then be rolled back.
                $pdo->exec("RELEASE SAVEPOINT $name");
            } catch (Throwable $e) {
                if ($this->after_commit_callbacks !== null) {
                    array_splice($this->after_commit_callbacks, $after_commit_count);
                }

                if ($this->established_pdo === $pdo) {
                    try {
                        $pdo->exec("ROLLBACK TO SAVEPOINT $name");
                        $pdo->exec("RELEASE SAVEPOINT $name");
                    } catch (PDOException) {
                        // The savepoint is gone with the whole transaction, e.g. on a MySQL deadlock. This exception
                        // would hide the one that says why.
                    }
                }

                throw $e;
            }

            return $result;
        } finally {
            --$this->savepoint_depth;
        }
    }

    /**
     * @see PDO::quote()
     */
    public function quote(string $string, int $type = PDO::PARAM_STR): string
    {
        $quoted = $this->pdo->quote($string, $type);

        if ($quoted === false) {
            throw new InvalidArgumentException("Unsupported quote type: $type");
        }

        return $quoted;
    }

    public function quote_identifier(string $identifier): string
    {
        return $this->driver->quote_identifier($identifier);
    }

    public function cast_value(mixed $value, ?string $type = null): mixed
    {
        return $this->driver->cast_value($value, $type);
    }

    /**
     * @throws Throwable
     */
    public function create_table(string $unprefixed_table_name, Schema $schema): void
    {
        $this->driver->create_table($this->table_name_prefix . $unprefixed_table_name, $schema);
    }

    /**
     * Determines if a table exists in the database.
     */
    public function table_exists(string $unprefixed_name): bool
    {
        return $this->driver->table_exists($this->table_name_prefix . $unprefixed_name);
    }

    /**
     * Drops all tables in the database matching {@see $table_name_prefix}.
     *
     * @throws Throwable
     */
    public function drop_all_tables(): void
    {
        $tables = $this->driver->list_tables();

        if ($this->table_name_prefix !== '') {
            $tables = array_filter(
                $tables,
                fn(string $table): bool => str_starts_with($table, $this->table_name_prefix),
            );
        }

        $this->driver->drop_tables(...$tables);
    }

    public function optimize(): void
    {
        $this->driver->optimize();
    }
}
