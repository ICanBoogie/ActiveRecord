<?php

namespace ICanBoogie\ActiveRecord;

use DateTimeInterface;
use ICanBoogie\ActiveRecord;
use InvalidArgumentException;
use IteratorAggregate;
use LogicException;
use PDO;
use Traversable;

use function array_map;
use function array_merge;
use function array_shift;
use function count;
use function explode;
use function func_get_args;
use function func_num_args;
use function implode;
use function is_array;
use function is_numeric;
use function is_string;
use function preg_match;
use function preg_replace;
use function substr;
use function trigger_error;

use const PHP_INT_MAX;

/**
 * @template-covariant TRecord of ActiveRecord
 *
 * @implements IteratorAggregate<TRecord>
 *
 * The class offers many features to compose model queries. Most query-related
 * methods of the {@see Model} class create a {@see Query} object returned for
 * further specification, such as filters or limits.
 */
class Query implements IteratorAggregate
{
    public const int LIMIT_MAX = PHP_INT_MAX;

    /**
     * Part of the `SELECT` clause.
     */
    private ?string $select = null;

    /**
     * `JOIN` clauses.
     *
     * @var non-empty-string[]
     */
    private array $joins_ = [];

    /**
     * @var non-empty-string[]
     */
    public array $joins {
        get => $this->joins_;
    }

    /**
     * Joints arguments.
     *
     * @var mixed[]
     */
    private array $joins_args_ = [];

    /**
     * @var mixed[]
     */
    public array $joins_args {
        get => $this->joins_args_;
    }

    /**
     * Collected conditions.
     *
     * @var non-empty-string[]
     */
    private array $conditions_ = [];

    /**
     * @var non-empty-string[]
     */
    public array $conditions {
        get => $this->conditions_;
    }

    /**
     * Arguments for the conditions.
     *
     * @var mixed[]
     */
    private array $conditions_args_ = [];

    /**
     * @var mixed[]
     */
    public array $conditions_args {
        get => $this->conditions_args_;
    }

    /**
     * Whether the conditions of {@see where()} filter the records, `null` if it wasn't called.
     */
    private ?bool $filtered = null;

    /**
     * Part of the `HAVING` clause.
     */
    private ?string $having = null;

    /**
     * Arguments to the `HAVING` clause.
     *
     * @var mixed[]
     */
    private array $having_args_ = [];

    /**
     * @var mixed[]
     */
    public array $having_args {
        get => $this->having_args_;
    }

    /**
     * Returns the arguments to the query, which include joins arguments, conditions arguments,
     * and _having_ arguments.
     *
     * @var mixed[]
     */
    public array $args {
        get => array_merge($this->joins_args_, $this->conditions_args_, $this->having_args_);
    }

    /**
     * Part of the `GROUP BY` clause.
     */
    private ?string $group = null;

    /**
     * Part of the `ORDER BY` clause.
     *
     * @var mixed[]
     */
    private array $order = [];

    /**
     * The number of records the skip before fetching.
     */
    private ?int $skip = null;

    /**
     * The maximum number of records to take when fetching.
     */
    private ?int $take = null;

    /**
     * Whether to lock the fetched rows.
     */
    private bool $for_update = false;

    /**
     * Fetch mode.
     *
     * @var mixed[]
     */
    private array $mode = [];

    /**
     * The relations to preload on the fetched records, by name.
     *
     * @var array<string, IncludedRelation>
     */
    private array $includes = [];

    /**
     * @param Model<TRecord> $model The model to query.
     */
    public function __construct(
        public readonly Model $model // @phpstan-ignore generics.variance
    ) {
    }

    /**
     * Quotes an identifier using the model's connection driver.
     */
    private function quote_identifier(string $identifier): string
    {
        return $this->model->connection->quote_identifier($identifier);
    }

    /*
     * Rendering
     */

    /**
     * Convert the query into a string.
     *
     * @return string
     */
    public function __toString(): string
    {
        return $this->resolve_statement(
            $this->render_select() . ' ' .
            $this->render_from() .
            $this->render_main()
        );
    }

    /**
     * Render the `SELECT` clause.
     *
     * Without a {@see select()}, only the columns of the queried record are selected.
     *
     * @return string
     */
    private function render_select(): string
    {
        return 'SELECT ' . ($this->select ?? $this->render_record_select());
    }

    /**
     * Renders the columns of the queried record: its table and its parents' tables, which
     * `{self_and_related}` joins in, but not the tables added with {@see join()}.
     */
    private function render_record_select(): string
    {
        $columns = [];

        for ($table = $this->model; $table; $table = $table->parent) {
            $columns[] = $this->quote_identifier($table->alias) . '.*';
        }

        return implode(', ', $columns);
    }

    /**
     * Render the `FROM` clause.
     *
     * The rendered `FROM` clause might include some JOINS too.
     *
     * @return string
     */
    private function render_from(): string
    {
        return 'FROM {self_and_related}';
    }

    /**
     * Renders the `JOIN` clauses.
     *
     * @return string
     */
    private function render_joins(): string
    {
        return implode(' ', $this->joins_);
    }

    /**
     * Render the main body of the query, without the `SELECT` and `FROM` clauses.
     *
     * @param bool $ordered Whether to render the `ORDER` clause.
     */
    private function render_main(bool $ordered = true): string
    {
        $query = '';

        if ($this->joins_) {
            $query = ' ' . $this->render_joins();
        }

        $conditions = $this->conditions_;

        if ($conditions) {
            $query .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $group = $this->group;

        if ($group) {
            $query .= ' GROUP BY ' . $group;

            $having = $this->having;

            if ($having) {
                $query .= ' HAVING ' . $having;
            }
        }

        $order = $this->order;

        if ($ordered && $order) {
            $query .= ' ' . $this->render_order($order);
        }

        $skip = $this->skip;
        $take = $this->take;

        if ($skip || $take !== null) {
            $query .= ' ' . $this->render_skip_and_take($skip, $take);
        }

        return $query;
    }

    /**
     * Render the `ORDER` clause.
     *
     * @param mixed[] $order
     */
    private function render_order(array $order): string
    {
        if (count($order) == 1) {
            $raw = $order[0];
            assert(is_string($raw));
            $rendered = preg_replace(
                '/-([a-zA-Z0-9_]+)/',
                '$1 DESC',
                $raw
            );

            return 'ORDER BY ' . $rendered;
        }

        $connection = $this->model->connection;

        $field = array_shift($order);
        assert(is_string($field));
        $field_values = is_array($order[0]) ? $order[0] : $order;
        // @phpstan-ignore-next-line
        $field_values = array_map(fn($v) => $connection->quote($v), $field_values);

        return "ORDER BY FIELD($field, " . implode(', ', $field_values) . ")";
    }

    /**
     * Render the `LIMIT` and `OFFSET` clauses.
     */
    private function render_skip_and_take(?int $skip, ?int $take): string
    {
        if ($skip && $take !== null) {
            return "LIMIT $take OFFSET $skip";
        } elseif ($skip) {
            return "LIMIT " . self::LIMIT_MAX . " OFFSET $skip";
        } elseif ($take !== null) {
            return "LIMIT $take";
        }

        return '';
    }

    /*
     *
     */

    /**
     * Resolve the placeholders of a statement.
     *
     * Note: Currently, the method forwards the statement to the model's resolve_statement() method.
     */
    private function resolve_statement(string $statement): string
    {
        return $this->model->resolve_statement($statement);
    }

    /**
     * Define the `SELECT` clause.
     *
     * @param non-empty-string $expression The expression of the `SELECT` clause. e.g. 'nid, title'.
     *
     * @return $this
     */
    public function select(string $expression): static
    {
        $this->select = $expression;

        return $this;
    }

    /**
     * Add a `JOIN` clause.
     *
     * @param ?non-empty-string $expression
     *     A raw `JOIN` clause.
     * @param ?Query<ActiveRecord> $query
     *     A {@link execute} instance, it is rendered as a string and used as a subquery of the `JOIN` clause.
     *     The `$options` parameter can be used to customize the output.
     * @param ?class-string<ActiveRecord> $record
     *     An ActiveRecord class, its model is joined. Unless `$on` is provided, the join is established from the
     *     relations of the queried model to the joined model, or the relations of the joined model to the queried
     *     model.
     * @param non-empty-string $mode
     *     Join mode. Default: "INNER"
     * @param ?non-empty-string $as
     *     The alias of the joined subquery or model. Default: The alias of the subquery's model, or of the joined
     *     model.
     * @param ?non-empty-string $on
     *     How the join is created. Default: The primary key of the subquery's model with `$query`, resolved from the
     *     relations between the models with `$record`.
     *
     *     - With `$query`, the name of a column.
     *     - With `$record`, a column name, which renders as `USING(column)` and must exist on both sides (on the
     *       joined model, and on the queried model or a model already joined), or an `ON` expression such as
     *       `"a.school_id = b.school_id"`. A value made of word characters only is taken as a column name, anything
     *       else as an expression.
     *
     * @return $this
     *
     * <pre>
     * <?php
     *
     * # using an ActiveRecord class.
     *
     * $query->join(record: Comment::class);
     *
     * # joining a model on a column, after another join.
     *
     * $query->join(record: PhotoSession::class)->join(record: School::class, on: 'school_id');
     *
     * # using a subquery
     *
     * $subquery = get_model('updates')
     * ->select('updated_at, $subscriber_id, update_hash')
     * ->order('updated_at DESC')
     *
     * $query->join(query: $subquery, on: 'subscriber_id');
     *
     * # using a raw clause
     *
     * $query->join(expression: "INNER JOIN `articles` USING(`nid`)");
     * </pre>
     */
    public function join(
        ?string $expression = null,
        ?Query $query = null,
        ?string $record = null,
        string $mode = 'INNER',
        ?string $as = null,
        ?string $on = null,
    ): static {
        if ($expression) {
            $this->joins_[] = $expression;

            return $this;
        }

        if ($query) {
            $this->join_with_query($query, mode: $mode, as: $as, on: $on);

            return $this;
        }

        if ($record) {
            $model = $this->model->models->model_for_record($record);

            $this->join_with_model($model, mode: $mode, as: $as, on: $on);

            return $this;
        }

        throw new LogicException("One of [ expression, query, record ] needs to be defined");
    }

    /**
     * Join a subquery to the query.
     *
     * @param Query<ActiveRecord> $query
     * @param non-empty-string $mode
     *     Join mode. Default: "INNER".
     * @param ?non-empty-string $as
     *     The alias of the subquery. Default: The query's model alias.
     * @param ?non-empty-string $on
     *     The column on which the joint is created. Default: The query's model primary key.
     */
    private function join_with_query(
        Query $query,
        string $mode = 'INNER',
        ?string $as = null,
        ?string $on = null,
    ): void {
        $as ??= $query->model->alias;
        $on ??= $query->model->primary;

        if ($on) {
            assert(is_string($on));

            $on = $this->render_join_on($on, $as, $query);
        }

        if ($on) {
            $on = ' ' . $on;
        }

        $this->joins_[] = "$mode JOIN($query) " . $this->quote_identifier($as) . "$on";
        $this->joins_args_ = array_merge($this->joins_args_, $query->args);
    }

    /**
     * Join a model to the query.
     *
     * Unless `$on` is provided, the join is established from the relations of the queried model to
     * the joined model, or the relations of the joined model to the queried model.
     *
     * @param Model<*> $model
     * @param non-empty-string $mode
     *     Join mode.
     * @param ?non-empty-string $as
     *     The alias of the model. Default: The model's alias.
     * @param ?non-empty-string $on
     *     The column on which the join is created, or an _ON_ expression. Default: Resolved from
     *     the relations between the models.
     *
     * @throws LogicException if the join cannot be established.
     */
    private function join_with_model(
        Model $model,
        string $mode = 'INNER',
        ?string $as = null,
        ?string $on = null,
    ): void {
        $as ??= $model->alias;

        if ($on === null) {
            $on = $this->resolve_join_on_from_relations($model, $as);
        } elseif (preg_match('/^\w+$/', $on)) {
            $on = 'USING(' . $this->quote_identifier($on) . ')';
        } else {
            $on = "ON $on";
        }

        $this->joins_[] = "$mode JOIN " . $this->quote_identifier($model->name)
            . ' AS ' . $this->quote_identifier($as)
            . ' ' . $on;
    }

    /**
     * Resolve the `USING` or `ON` clause joining a model from the relations between the models.
     *
     * @param Model<*> $model
     * @param non-empty-string $as
     *
     * @throws RelationNotFound if no relation links the models.
     * @throws AmbiguousRelation if more than one relation links the models.
     * @throws LogicException if the columns cannot be resolved.
     */
    private function resolve_join_on_from_relations(Model $model, string $as): string
    {
        $queried = $this->model;
        $queried_class = $queried->activerecord_class;
        $joined_class = $model->activerecord_class;

        [ $queried_column, $joined_column ] = $queried->relations->columns_to($model);

        if (!$model->schema->has_column($joined_column)) {
            throw new LogicException("Column `$joined_column` not found in the table of $joined_class. Specify `on`.");
        }

        if ($queried_column === $joined_column && $queried->schema->has_column($queried_column)) {
            return 'USING(' . $this->quote_identifier($queried_column) . ')';
        }

        // The column might belong to the table of a parent model.
        $target = $queried;

        while ($target instanceof Model && !$target->schema->has_column($queried_column)) {
            $target = $target->parent;
        }

        if (!$target) {
            throw new LogicException(
                "Unable to resolve column `$queried_column` from model $queried_class. Specify `on`."
            );
        }

        return 'ON ' . $this->quote_identifier($target->alias) . '.' . $this->quote_identifier($queried_column)
            . ' = ' . $this->quote_identifier($as) . '.' . $this->quote_identifier($joined_column);
    }

    /**
     * Render the `on` join option.
     *
     * The method tries to determine the best solution between `ON` and `USING`.
     *
     * @param non-empty-string $column
     * @param non-empty-string $as
     * @param Query<ActiveRecord> $query
     */
    private function render_join_on(string $column, string $as, Query $query): string
    {
        if ($query->model->schema->has_column($column) && $this->model->schema->has_column($column)) {
            return 'USING(' . $this->quote_identifier($column) . ')';
        }

        $target = $this->model;

        while ($target instanceof Model) {
            if ($target->schema->has_column($column)) {
                break;
            }

            $target = $target->parent;
        }

        if (!$target) {
            $model_class = $this->model::class;

            throw new InvalidArgumentException("Unable to resolve column `$column` from model $model_class");
        }

        return 'ON ' . $this->quote_identifier($as) . '.' . $this->quote_identifier($column)
            . ' = ' . $this->quote_identifier($target->alias) . '.' . $this->quote_identifier($column);
    }

    /**
     * Parses the conditions for the {@see where()} and {@see having()} methods.
     *
     * {@see DateTimeInterface} conditions are converted to strings.
     *
     * @param mixed ...$conditions_and_args
     *
     * @return array{ non-empty-string|null, mixed[] } An array made of the condition string and its arguments.
     */
    private function deferred_parse_conditions(mixed ...$conditions_and_args): array
    {
        $conditions = array_shift($conditions_and_args);
        $args = $conditions_and_args;

        if (is_array($conditions)) {
            $c = '';
            $conditions_args = [];

            foreach ($conditions as $column => $arg) {
                $negated = str_starts_with((string)$column, '!');

                if ($arg === []) {
                    $c .= ' AND ' . ($negated ? '1 = 1' : '1 = 0');

                    continue;
                }

                if (is_array($arg) || $arg instanceof self) {
                    $joined = '';

                    if (is_array($arg)) {
                        foreach ($arg as $value) {
                            // @phpstan-ignore-next-line argument.type
                            $joined .= ',' . (is_numeric($value) ? $value : $this->model->connection->quote($value));
                        }

                        $joined = substr($joined, 1);
                    } else {
                        $joined = (string)$arg;
                        $conditions_args = array_merge($conditions_args, $arg->args);
                    }

                    $identifier = $this->quote_identifier($negated ? substr((string)$column, 1) : (string)$column);

                    $c .= ' AND ' . $identifier . ($negated ? ' NOT IN(' : ' IN(') . $joined . ')';
                } else {
                    $conditions_args[] = $arg;

                    $identifier = $this->quote_identifier($negated ? substr((string)$column, 1) : (string)$column);

                    $c .= ' AND ' . $identifier . ($negated ? ' != ' : ' = ') . '?';
                }
            }

            $conditions = substr($c, 5);
        } else {
            assert(is_null($conditions) || is_string($conditions));

            $conditions_args = [];

            if ($args) {
                if (is_array($args[0])) {
                    $conditions_args = $args[0];
                } else {
                    #
                    # We dereference values, otherwise the caller would get a corrupted array.
                    #
                    foreach ($args as $key => $value) {
                        $conditions_args[$key] = $value;
                    }
                }
            }
        }

        $cast = $this->model->connection->driver->cast_value(...);
        $conditions_args = array_map($cast, $conditions_args);

        return [ $conditions ? '(' . $conditions . ')' : null, $conditions_args ];
    }

    /**
     * Add conditions to the SQL statement.
     *
     * Conditions can either be specified as string or array.
     *
     * 1. Pure string conditions
     *
     * If you would like to add conditions to your statement, you could specify them in there,
     * like `$model->where('order_count = 2');`. This will find all the entries where the
     * `order_count` field's value is 2.
     *
     * 2. Array conditions
     *
     * Now what if that number could vary, say as an argument from somewhere, or perhaps from the
     * user’s level status somewhere? The find then becomes something like:
     *
     * `$model->where('order_count = ?', 2);`
     *
     * or
     *
     * `$model->where([ 'order_count' => 2 ]);`
     *
     * Or if you want to specify two conditions, you can do it like:
     *
     * `$model->where('order_count = ? AND locked = ?', 2, false);`
     *
     * or
     *
     * `$model->where([ 'order_count' => 2, 'locked' => false ]);`
     *
     * Or if you want to specify subset conditions:
     *
     * `$model->where([ 'order_id' => [ 123, 456, 789 ] ]);`
     *
     * This will return the orders with the `order_id` 123, 456, or 789.
     *
     * 3. Modifiers
     *
     * When using the "identifier" => "value" notation, you can switch the comparison method by
     * prefixing the identifier with a bang "!"
     *
     * `$model->where([ '!order_id' => [ 123, 456, 789 ]]);`
     *
     * This will return the orders with the `order_id` different from 123, 456, and 789.
     *
     * `$model->where([ '!order_count' => 2 ]);`
     *
     * This will return the orders with the `order_count` different from 2.
     *
     * @param mixed ...$conditions_and_args
     *
     * @return $this
     */
    public function where(...$conditions_and_args): static
    {
        [ $conditions, $conditions_args ] = $this->deferred_parse_conditions(...$conditions_and_args);

        // Negated empty arrays (`1 = 1`) match every record.
        $first = $conditions_and_args[0] ?? null;
        $matches_all = is_array($first)
            && array_all($first, fn($value, $column) => $value === [] && str_starts_with((string)$column, '!'));

        $this->filtered = $this->filtered || ($conditions && !$matches_all);

        if ($conditions) {
            $this->conditions_[] = $conditions;

            if ($conditions_args) {
                $this->conditions_args_ = array_merge($this->conditions_args_, $conditions_args);
            }
        }

        return $this;
    }

    /**
     * @throws LogicException if {@see where()} was called, but its conditions filter nothing.
     */
    private function assert_conditions_filter(): void
    {
        // Empty conditions are most likely a mistake, and would affect every record.
        $this->filtered !== false
            or throw new LogicException("The conditions passed to where() filter nothing.");
    }

    /**
     * @return $this
     * @see self::where()
     *
     */
    public function and(mixed ...$conditions_and_args): static
    {
        return $this->where(...$conditions_and_args);
    }

    /**
     * Defines the `ORDER` clause.
     *
     * @param string $order_or_field_name The order for the `ORDER` clause e.g.
     * 'weight, date DESC', or field to order with, in which case `$field_values` is required.
     * @param scalar[]|null $field_values Values of the field specified by `$order_or_field_name`.
     *
     * @return $this
     */
    public function order(string $order_or_field_name, mixed $field_values = null): static
    {
        $this->order = func_get_args();

        return $this;
    }

    /**
     * Defines the `GROUP BY` clause.
     *
     * @returns $this
     */
    public function group(string $group): static
    {
        $this->group = $group;

        return $this;
    }

    /**
     * Defines the `HAVING` clause.
     *
     * @param mixed ...$conditions_and_args
     *
     * @return $this
     */
    public function having(...$conditions_and_args): static
    {
        [ $having, $having_args ] = $this->deferred_parse_conditions(...$conditions_and_args);

        assert($having !== null);

        $this->having = $having;
        $this->having_args_ = $having_args;

        return $this;
    }

    /**
     * The number of records to skip before fetching.
     *
     * @return $this
     */
    public function skip(?int $skip): static
    {
        $this->skip = $skip;

        return $this;
    }

    /**
     * The number of records to take while fetching.
     *
     * @return $this
     */
    public function take(?int $take): static
    {
        $this->take = $take;

        return $this;
    }

    /**
     * Lock the fetched rows until the end of the transaction, with `FOR UPDATE`.
     *
     * The query can then only be executed in a transaction, see {@see Connection::is_in_transaction()}.
     * SQLite has no row locks: the transaction is required there too, but nothing is locked.
     *
     * The lock only applies when this query is executed: it's not part of its string representation,
     * nor of the queries that use it as a subquery, and the queries of {@see includes()} don't lock.
     * Joined rows are locked too, including those of the parent tables of the model.
     *
     * ```php
     * $connection->transaction(function () use ($articles) {
     *     $article = $articles->where([ 'article_id' => 1 ])->for_update()->record;
     * });
     * ```
     *
     * @return $this
     */
    public function for_update(): static
    {
        $this->for_update = true;

        return $this;
    }

    /**
     * Set the fetch mode for the query.
     *
     * @param mixed ...$mode
     *
     * @return $this
     *
     * @see http://www.php.net/manual/en/pdostatement.setfetchmode.php
     */
    public function mode(...$mode): static
    {
        $this->mode = $mode;

        return $this;
    }

    /**
     * Preload relations on the records fetched by {@see all()}, with one query per relation,
     * instead of one query per record when the relation is read.
     *
     * Only {@see all()} preloads, and what relies on it: {@see records()}, {@see record()}, the
     * `$all`, `$records` and `$record` properties, and iterating over the query (once per batch).
     * {@see one()} and the aggregates ignore the relations.
     *
     * ```php
     * foreach ($cars->query()->includes('brand') as $car) {
     *     echo $car->brand->name; // no query
     * }
     * ```
     *
     * A dot continues with a relation of the related model, one query per relation whatever the
     * number of records:
     *
     * ```php
     * foreach ($shares->query()->includes('note.user_game')->records as $share) {
     *     echo $share->note->user_game->name; // no query
     * }
     * ```
     *
     * @param non-empty-string ...$relations Names of relations, as declared on the model or its parents, joined
     *     with dots to go through the related models.
     *
     * @return $this
     *
     * @throws RelationNotDefined if a relation isn't defined on the model of its level.
     * @throws RelationNotPreloadable if a relation can't be preloaded, see {@see Relation::is_preloadable()}.
     */
    public function includes(string ...$relations): static
    {
        foreach ($relations as $path) {
            $this->include_path($path);
        }

        return $this;
    }

    /**
     * Resolves every relation of a path before adding any, so that a mistake leaves the query as it was.
     */
    private function include_path(string $path): void
    {
        $model = $this->model;
        $resolved = [];

        foreach (explode('.', $path) as $name) {
            $name !== '' or throw new RelationNotDefined($path, $model->relations);

            $relation = $model->relations->resolve($name);
            $relation->is_preloadable() or throw new RelationNotPreloadable($relation);

            $resolved[] = [ $name, $relation ];
            $model = $relation->resolve_related_model();
        }

        $siblings = &$this->includes;

        foreach ($resolved as [ $name, $relation ]) {
            $included = $siblings[$name] ??= new IncludedRelation($relation);
            $siblings = &$included->children;
        }
    }

    public function __clone(): void
    {
        foreach ($this->includes as $name => $included) {
            $this->includes[$name] = clone $included;
        }
    }

    /**
     * Prepare the query.
     *
     * We use the connection's prepare() method because the statement has already been resolved
     * during the __toString() method, and we don't want for the statement to be parsed twice.
     *
     * @throws LogicException if {@see for_update()} was used and there's no transaction.
     */
    private function prepare(): Statement
    {
        $connection = $this->model->connection;
        $statement = (string)$this;

        // Added here rather than in __toString(), which also renders subqueries.
        if ($this->for_update) {
            $connection->is_in_transaction()
                or throw new LogicException("for_update() requires a transaction, see Connection::transaction().");

            // SQLite rejects the clause.
            if ($connection->driver_name !== 'sqlite') {
                $statement .= ' FOR UPDATE';
            }
        }

        return $connection->prepare($statement);
    }

    /**
     * @throws LogicException if {@see for_update()} was used.
     */
    private function assert_not_for_update(): void
    {
        // The rows behind a computed value wouldn't be locked.
        !$this->for_update
            or throw new LogicException("Computations don't support for_update().");
    }

    /**
     * Return a prepared query.
     *
     * @deprecated Execute the query with {@see self::all()}, {@see self::one()}, or the other
     *     public methods instead. `#[\Deprecated]` cannot target properties, hence `trigger_error()`.
     */
    public Statement $prepared {
        get {
            trigger_error(
                "Query::\$prepared is deprecated since icanboogie/activerecord 7.0, use all() or one()",
                E_USER_DEPRECATED
            );

            return $this->prepare();
        }
    }

    /**
     * Prepare and executes the query.
     */
    private function execute(): Statement
    {
        $statement = $this->prepare();
        // @phpstan-ignore-next-line
        $statement->execute($this->args);

        return $statement;
    }

    /*
     * FINISHER
     */

    /**
     * Resolves fetch mode.
     *
     * @return array{ 0: int, 1?: mixed, 2?: mixed } Element 0 is a `PDO::FETCH_*` mode, possibly
     *     combined with flags.
     */
    private function resolve_fetch_mode(mixed ...$mode): array
    {
        if ($mode) {
            $args = $mode;
        } elseif ($this->mode) {
            $args = $this->mode;
        } elseif ($this->select ?? null) {
            $args = [ PDO::FETCH_ASSOC ];
        } elseif ($this->model->activerecord_class) {
            $args = [ PDO::FETCH_CLASS, $this->model->activerecord_class ];
        } else {
            $args = [ PDO::FETCH_CLASS, ActiveRecord::class ];
        }

        // @phpstan-ignore-next-line
        return $args;
    }

    /**
     * Execute the query and returns an array of records.
     *
     * The relations of {@see includes()} are preloaded on the records.
     *
     * @param mixed ...$mode Fetch mode.
     *
     * @return array<mixed>
     *
     * @throws LogicException if relations are included and the fetch mode doesn't produce records,
     *     e.g. with {@see select()} or `PDO::FETCH_COLUMN`: there is nothing to attach them to.
     */
    public function all(...$mode): array
    {
        $fetch_mode = $this->resolve_fetch_mode(...$mode);

        if (!$this->includes) {
            return $this->execute()->all(...$fetch_mode);
        }

        // The values of the flags depend on the PHP version, so they can't be masked by position.
        $base_mode = $fetch_mode[0] & ~(PDO::FETCH_PROPS_LATE | PDO::FETCH_CLASSTYPE);

        // `FETCH_UNIQUE` is compared as a whole: in PHP 8.4 it includes the bit of `FETCH_GROUP`,
        // which nests the records and must be refused.
        if ($base_mode !== PDO::FETCH_CLASS && $base_mode !== (PDO::FETCH_CLASS | PDO::FETCH_UNIQUE)) {
            throw new LogicException("Relations can only be included when fetching records.");
        }

        /** @var ActiveRecord[] $owners */
        $owners = $this->execute()->all(...$fetch_mode);

        foreach ($this->includes as $included) {
            $included->preload($owners);
        }

        return $owners;
    }

    /**
     * @var TRecord[]|mixed[]
     *
     * @see self::all()
     */
    public array $all {
        get => $this->all();
    }

    /**
     * Execute the query and return the records matching it.
     *
     * Unlike {@see all()}, which returns whatever the fetch mode produces, the result is typed.
     * The relations of {@see includes()} are preloaded on the records.
     *
     * @return list<TRecord>
     *
     * @throws LogicException if {@see select()} or {@see mode()} was used, since the query might not
     *     produce complete records.
     */
    public function records(): array
    {
        $this->select === null && !$this->mode
            or throw new LogicException("Records can't be fetched with select() or mode(), use all() or one().");

        /** @var list<TRecord> */
        return $this->all();
    }

    /**
     * @var list<TRecord>
     *
     * @see self::records()
     */
    public array $records {
        get => $this->records();
    }

    /**
     * Execute the query and return the first record matching it.
     *
     * The relations of {@see includes()} are preloaded on the record.
     *
     * @return TRecord|null `null` if no record matches the query.
     *
     * @throws LogicException if {@see select()} or {@see mode()} was used, since the query might not
     *     produce complete records.
     */
    public function record(): ?ActiveRecord
    {
        return (clone $this)->take(1)->records()[0] ?? null;
    }

    /**
     * @var TRecord|null
     *
     * @see self::record()
     */
    public ?ActiveRecord $record {
        get => $this->record();
    }

    /**
     * Return the first result of the query and close the cursor.
     *
     * @param mixed ...$mode Fetch node.
     *
     * @return mixed The return value of this function on success depends on the fetch mode. In
     * all cases, FALSE is returned on failure.
     */
    public function one(...$mode): mixed
    {
        $query = (clone $this)->take(1);

        return $query
            ->execute()
            ->mode(...$this->resolve_fetch_mode(...$mode))
            ->one;
    }

    /**
     * @see self::one()
     */
    public mixed $one {
        get => $this->one();
    }

    /**
     * Execute the query and return an array of key/value pairs, where _key_ is the value of
     * the first column and _value_ the value of the second column.
     *
     * @var array<string, string>
     *
     * @see self::pairs()
     */
    public array $pairs {
        // @phpstan-ignore-next-line
        get => $this->all(PDO::FETCH_KEY_PAIR);
    }

    /**
     * Returns the first column of the first row.
     */
    public int|float|string|false|null $rc {
        get => (clone $this)->take(1)->execute()->rc;
    }

    /**
     * Check the existence of records in the model.
     *
     * $model->exists;
     * $model->where('name = "max"')->exists;
     * $model->exists(1);
     * $model->exists(1, 2);
     * $model->exists([ 1, 2 ]);
     *
     * @return bool|array
     */
    public function exists(mixed $key = null) // @phpstan-ignore-line
    {
        if ($key !== null && func_num_args() > 1) {
            $key = func_get_args();
        }

        $query = clone $this;

        #
        # Checking if the query matches any record.
        #

        if ($key === null) {
            return !!$query
                ->select('1')
                ->take(1)
                ->rc;
        }

        #
        # Checking if the query matches the specified record keys.
        #

        $primary = $this->model->primary;
        assert(is_string($primary));

        $rc = $query
            ->select($this->quote_identifier($primary)) // @phpstan-ignore argument.type
            ->and([ $primary => $key ])
            ->skip(null)
            ->take(null)
            ->all(PDO::FETCH_COLUMN);

        if ($rc && is_array($key)) {
            /** @var array<string> $key */
            $exists = array_fill_keys($key, false);

            foreach ($rc as $key) {
                // @phpstan-ignore-next-line
                $exists[$key] = true;
            }

            if (array_any($exists, fn($v) => !$v)) {
                return $exists;
            }

            # all true

            return true;
        }

        return !empty($rc);
    }

    public bool $exists {
        // @phpstan-ignore-next-line
        get => $this->exists();
    }

    /**
     * Compute a value from a column.
     *
     * @param 'AVG'|'MAX'|'MIN'|'SUM' $method
     * @param non-empty-string $column
     *
     * @throws LogicException if {@see group()}, {@see skip()}, {@see take()}, or {@see for_update()}
     *     was used.
     */
    private function compute(string $method, string $column): int|float|string|null
    {
        $this->assert_not_for_update();

        !$this->group && !$this->skip && $this->take === null
            or throw new LogicException("Computations don't support group(), skip(), nor take().");

        // The order doesn't change the result, and PostgreSQL rejects it.
        $query = "SELECT $method(" . $this->quote_identifier($column) . ") AS result "
            . $this->render_from() . $this->render_main(ordered: false);
        $result = ($this->model)($query, $this->args)->rc;

        // Without groups or limits, a computation always has a row.
        assert($result !== false);

        return $result;
    }

    /**
     * Count the rows that the query returns.
     */
    private function count_rows(): int
    {
        $this->assert_not_for_update();

        $distinct = $this->select !== null && preg_match('/^\s*DISTINCT\b/i', $this->select);
        // The order doesn't change the number of rows, and PostgreSQL rejects it.
        $body = $this->render_from() . $this->render_main(ordered: false);

        if ($this->group || $distinct || $this->skip || $this->take !== null) {
            // The rows of a grouped or distinct query depend on its `SELECT`. Otherwise it's
            // replaced, because MySQL rejects a subquery with two columns of the same name.
            $select = $this->group || $distinct ? $this->select ?? '1' : '1';
            $body = "FROM (SELECT $select $body) AS counted";
        }

        return (int)($this->model)("SELECT COUNT(*) AS count $body", $this->args)->rc;
    }

    /**
     * Count the rows that the query returns: the records matching it, or its groups, within the
     * limits of {@see skip()} and {@see take()}.
     *
     * @param non-empty-string|null $column Deprecated, use {@see count_by_column()}.
     *
     * @return ($column is null ? int : array<int|string, int>)
     */
    public function count(?string $column = null): int|array
    {
        if ($column !== null) {
            // `#[\Deprecated]` cannot target parameters, hence `trigger_error()`.
            trigger_error(
                "Passing a column to Query::count() is deprecated since icanboogie/activerecord 7.0,"
                . " use count_by_column()",
                E_USER_DEPRECATED
            );

            return $this->count_by_column($column);
        }

        return $this->count_rows();
    }

    /**
     * The number of rows that the query returns.
     *
     * @see self::count()
     */
    public int $count {
        get => $this->count();
    }

    /**
     * Count the records matching the query, for each value of a column.
     *
     * @param non-empty-string $column
     *
     * @return array<int|string, int> The number of records, by value of the column. The records
     *     without a value are under the empty string.
     */
    public function count_by_column(string $column): array
    {
        $this->assert_not_for_update();

        $identifier = $this->quote_identifier($column);
        // The grouping is only for this computation, the query must remain reusable.
        $grouped = (clone $this)->group($identifier);
        // `COUNT(*)`, because `COUNT($column)` doesn't count the records without a value.
        $query = "SELECT $identifier, COUNT(*) AS count " . $this->render_from() . $grouped->render_main();

        /** @var array<int|string, int> */
        return ($this->model)($query, $this->args)->pairs;
    }

    /**
     * Implement the 'AVG' computation.
     *
     * @param non-empty-string $column
     *
     * @return float|null `null` if no record has a value.
     */
    public function average(string $column): ?float
    {
        $average = $this->compute('AVG', $column);

        if ($average === null) {
            return null;
        }

        // MySQL and PostgreSQL return some averages as numeric strings.
        assert(is_numeric($average));

        return (float)$average;
    }

    /**
     * Implement the 'MIN' computation.
     *
     * @param non-empty-string $column
     *
     * @return int|float|string|null The value as returned by the database, `null` if no record has
     *     a value.
     */
    public function minimum(string $column): int|float|string|null
    {
        return $this->compute('MIN', $column);
    }

    /**
     * Implement the 'MAX' computation.
     *
     * @param non-empty-string $column
     *
     * @return int|float|string|null The value as returned by the database, `null` if no record has
     *     a value.
     */
    public function maximum(string $column): int|float|string|null
    {
        return $this->compute('MAX', $column);
    }

    /**
     * Implement the 'SUM' computation.
     *
     * @param non-empty-string $column
     *
     * @return int|float 0 if no record has a value.
     */
    public function sum(string $column): int|float
    {
        $sum = $this->compute('SUM', $column) ?? 0;

        assert(is_numeric($sum));

        // MySQL and PostgreSQL return some sums as numeric strings, `+ 0` makes them numbers.
        return $sum + 0;
    }

    /**
     * Delete the records matching the conditions and range of the query.
     *
     * @param ?string $tables When using a JOIN, `$tables` is used to specify the tables in which
     * records should be deleted. Default: The alias of queried model, only if at least one join
     * clause has been defined using the {@link join()} method. It is required with an inherited
     * model, whose records have rows in their parents' tables too.
     *
     * @todo-20140901: reflect on join to add the required tables by default, discarding tables
     * joined with the LEFT mode.
     *
     * @return int The number of deleted rows.
     *
     * @throws LogicException if {@see group()} or {@see having()} was used, if {@see where()}
     *     was called but its conditions filter nothing, or if `$tables` isn't specified with an
     *     inherited model.
     * @throws StatementNotValid if the statement fails.
     */
    public function delete(?string $tables = null): int
    {
        $this->assert_conditions_filter();

        // `HAVING` is only rendered with `GROUP BY`, ignoring it could delete every record.
        !$this->group && !$this->having
            or throw new LogicException("Deletions don't support group() nor having().");

        $tables || !$this->model->parent
            or throw new LogicException(
                "Unable to delete, the rows of the parent tables of `{$this->model->name}` would remain."
                . " Delete the records one at a time."
            );

        if (!$tables && $this->joins_) {
            $tables = $this->quote_identifier($this->model->alias);
        }

        $query = ($tables ? "DELETE $tables" : 'DELETE')
            . ' FROM ' . $this->quote_identifier($this->model->name)
            . ' AS ' . $this->quote_identifier($this->model->alias)
            . $this->render_main();

        return $this->model->execute($query, $this->args)->affected_rows;
    }

    /**
     * Update the records matching the conditions of the query, with a single statement.
     *
     * The records aren't loaded: they aren't validated, and {@see ActiveRecord::save()} isn't
     * called, so what an override of it does, such as setting a timestamp, doesn't happen.
     *
     * @param array<non-empty-string, mixed> $values Where _key_ is a column of the table of the
     *     queried model, columns of parent tables can't be updated.
     *
     * @return int The number of updated rows. MySQL only counts the rows whose values changed.
     *
     * @throws LogicException if there's no value, if a column isn't in the table, if the
     *     conditions use named placeholders, if {@see where()} was called but its conditions filter
     *     nothing, or if {@see join()}, {@see group()}, {@see having()}, {@see order()},
     *     {@see skip()}, or {@see take()} was used.
     * @throws StatementNotValid if the statement fails.
     */
    public function update(array $values): int
    {
        $this->assert_conditions_filter();

        // Ignoring one of these clauses could update more records than intended.
        !$this->joins_ && !$this->group && !$this->having && !$this->order && !$this->skip && $this->take === null
            or throw new LogicException("Updates don't support join(), group(), having(), order(), skip(), nor take().");

        // The values are bound with `?`, which can't be mixed with named placeholders.
        array_is_list($this->conditions_args_)
            or throw new LogicException("Updates don't support named placeholders in conditions, use `?`.");

        $values or throw new LogicException("No values to update");

        $assignments = [];

        foreach (array_keys($values) as $column) {
            $this->model->schema->has_column($column)
                or throw new LogicException(
                    "Unable to update, table `{$this->model->name}` doesn't have a column `$column`"
                );

            $assignments[] = $this->quote_identifier($column) . ' = ?';
        }

        $query = 'UPDATE ' . $this->quote_identifier($this->model->name)
            . ' AS ' . $this->quote_identifier($this->model->alias)
            . ' SET ' . implode(', ', $assignments)
            . $this->render_main();

        $args = array_map($this->model->connection->driver->cast_value(...), array_values($values));

        return $this->model->execute($query, [ ...$args, ...$this->conditions_args_ ])->affected_rows;
    }

    #
    # Batches
    #

    public const int DEFAULT_BATCH_SIZE = 1000;

    private int $batch_size = self::DEFAULT_BATCH_SIZE;

    public function batch_size(int $batch_size): static
    {
        $this->batch_size = $batch_size;

        return $this;
    }

    /**
     * Return an iterator for the query, which fetches the rows in batches, within the limits of
     * {@see skip()} and {@see take()}.
     */
    public function getIterator(): Traversable
    {
        $skip = $this->skip;
        $remaining = $this->take;
        $query = clone $this;

        while ($remaining !== 0) {
            $take = $remaining === null ? $this->batch_size : min($this->batch_size, $remaining);
            $all = $query->take($take)->all();

            foreach ($all as $one) {
                // @phpstan-ignore-next-line
                yield $one;
            }

            if (count($all) < $take) {
                return;
            }

            if ($remaining !== null) {
                $remaining -= $take;
            }

            $skip += $take;
            $query->skip($skip);
        }
    }
}
