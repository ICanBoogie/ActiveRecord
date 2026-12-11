# CHANGELOG

## v7.0.0

v7.0 makes the attributes of record classes first-class citizens: schemas, indexes, relations, and
foreign keys are declared on the records, and `ConfigBuilder` and `SchemaBuilder` complete them
instead of replacing them. Relations are explicit, `join()` and has-many no longer guess keys, and
foreign key constraints are opt-in. PostgreSQL joins SQLite and MySQL as a supported engine, and
the code now requires PHP 8.4, using property hooks and asymmetric visibility. Records no longer
hold their model: it is resolved with `ActiveRecord::model()`. Many things were tightened along the
way, so please read the backward incompatible changes.

### New Requirements

PHP 8.4+, `icanboogie/config` ^7.0, `icanboogie/prototype` ^7.0

### New features

- Added `UniqueConstraintViolation` (extending `StatementNotValid`), thrown via `StatementNotValid::from()` when a statement violates a unique or primary key constraint on SQLite, MySQL, or PostgreSQL.
- `ConfigBuilder` implements `ICanBoogie\Config\Builder`, so it can be used directly as a configuration builder.
- Custom column types: the columns, except `Serial` and `BelongsTo`, can be extended, e.g.
  `class Uuid extends Character`. A custom column is rendered as the column it extends, and a cached
  configuration restores its class. `Boolean`, `Text`, `Blob`, `Date`, `DateTime`, `Time`, and
  `Timestamp` are no longer `final`.
- Added support for PostgreSQL.
- Added foreign key constraints, opt-in with `BelongsTo::$on_delete` and `OnDelete`, e.g.
  `#[BelongsTo(User::class, on_delete: OnDelete::Cascade)]`. `ConfigBuilder` resolves them into
  `Schema::$foreign_keys`, and `ModelInstaller::install()` creates referenced tables first.
- Added `Connection::transaction()` to run a callback in a transaction, or in a savepoint when a transaction is
  already active, so that a nested failure only rolls back its own work. It rolls back when the commit fails, and
  throws instead of losing the writes silently when PostgreSQL can't commit because of a failed statement, or when
  MySQL already rolled back the transaction, e.g. on deadlock. `Table` uses it to save and delete records.
- Added `Connection::after_commit()` to run a callback once the outermost `transaction()` is committed. The callback
  is dropped on rollback.
- Added `Connection::begin_test_transaction()` and `Connection::rollback_test_transaction()` to isolate tests in a
  transaction, in which the callbacks of `after_commit()` still run.
- Added `Connection::disconnect()` and `ConnectionRegistry::disconnect()` to roll back and close connections, which
  are established again when needed, and reset `Connection::$telemetry`.
- Added `Driver::list_tables()`, `Driver::drop_tables()`, and `Connection::drop_all_tables()` to list tables and drop
  them regardless of foreign key constraints, respecting `Connection::$table_name_prefix`.
- Dumps of a `Connection` don't show its definition, and `var_dump()` and `print_r()` mask the credentials of a
  `ConnectionDefinition`, including passwords embedded in DSNs.
- `ConnectionTelemetry` caps `record_execute_time` at `DEFAULT_MAX_RECORDS` (1000) via `$max_records`, supports
  opting out via `$enabled = false` or `$max_records = 0`, and provides `reset()`.
- Added the `#[Comment]` attribute to comment columns, e.g. `#[Character(32), Comment("Login name")]`. Comments are
  exposed as `Schema::$comments`, rendered by MySQL and PostgreSQL, and ignored by SQLite.
- Added `RelationCollection::columns_to()`, `RelationNotFound`, and `AmbiguousRelation`.
- Added `RelationCollection::resolve()`, which finds a relation on a model or its parents, as the getter
  of a record does, and throws `RelationNotDefined` if there's none.
- Added `Query::records()` and `Query::record()`, typed counterparts of `all()` and `one()`:
  they return a list of records, and the first record or `null`. The `records` and `record`
  properties are their aliases. They throw `LogicException` if `select()` or `mode()` was used.
- Added `Query::count_by_column()`, which returns the number of records for each value of a column.
- Added `Query::update()`, which updates the records matching the conditions with a single
  statement, e.g. `Comment::where([ 'user_id' => 2 ])->update([ 'user_id' => 1 ])`.
- Added `Statement::$affected_rows`, the number of rows affected by a statement.
- Added `Query::for_update()`, which locks the fetched rows with `FOR UPDATE`, and requires a transaction.
  SQLite has no row locks, so nothing is locked there.
- Added `Connection::is_in_transaction()`, which doesn't count the transaction of `begin_test_transaction()`.
- Added `Query::includes()` to preload belongs-to, has-one and has-many relations, with one query
  per relation, on the records fetched by `all()`, `records()`, `record()`, their properties, and
  iteration, e.g. `Comment::query()->includes('user')`. `Relation::preload()` does it for records
  you already have.
  Relations that can't be preloaded, i.e. the ones through a pivot, throw `RelationNotPreloadable`.
  A dot goes through the related models, e.g. `includes('article.user')`, with one query per relation.
  `Relation::preload()` returns the related records of the owners, and `Relation::loaded()` returns them
  without preloading.
- `Relation::resolve_related_model()` is public.
- A belongs-to getter keeps the record it loaded: reading `$comment->user` again runs no query and returns the same
  object. Assigning another value to the foreign key loads the new record on the next read.
- Added the `{name}_loaded` getter to has-many relations, e.g. `$article->comments_loaded`. It
  returns the preloaded records as a list, or fetches them if the relation wasn't preloaded. The
  has-many getter still returns a `Query`.
- Added has-one relations, declared with `#[HasOne]` or `AssociationBuilder::has_one()`, directly or
  through a pivot, e.g. `#[HasOne(Desk::class, through: DeskAssignment::class)]`. The getter returns
  the related record or `null`. `HasManyRelation` and `HasOneRelation` extend `HasRelation`.
- Added `ConfigBuilder::enable_discovery()` and `disable_discovery()`. When enabled, `build()` uses
  `olvlvl/composer-attribute-collector` to add the records tagged with `SchemaAttribute`.
- Added the `#[Record]` attribute to configure a discovered record: `model_class`, `query_class`,
  `table_name`, `alias`, and `connection`.
- Added `ActiveRecord::model()` to resolve the model of a record class.
- Added `ActiveRecord::find_one()` and `ActiveRecord::find_many()`, typed counterparts of
  `Model::find()` that throw `RecordNotFound` when a record cannot be found. `find_many()` always returns an array.
- Made `Model::find_one()` and `Model::find_many()` public.
- `Boolean` columns accept a default value, e.g. `#[Boolean(default: false)]`, rendered as `TRUE`
  or `FALSE`. `SchemaBuilder::add_boolean()` takes `default` too.
- Added `SchemaBuilder::add_time()` for `Time` columns.
- Added `InvalidSchema`, thrown by `SchemaBuilder` when a schema is not valid. It extends
  `LogicException` and implements `ActiveRecord\Exception`, and its message ends with the record class,
  if any. `SchemaBuilder` takes an optional record class, `new SchemaBuilder(Article::class)`, and
  starts with the columns, the primary key, and the indexes declared by its attributes.
- Added `InvalidAssociation`, thrown by `AssociationBuilder` when an association is not valid. It
  extends `LogicException` and implements `ActiveRecord\Exception`, and its message ends with the record
  class, if any. `AssociationBuilder` takes an optional record class, `new AssociationBuilder(Reader::class)`,
  and starts with the associations declared by its attributes.
- `ModelInstaller::install()` takes an optional `InstallProgress`, notified of each model as already
  installed, installing, installed, failed, or skipped because a model it depends on failed. By
  default, the first failure is thrown. Models are installed after their parent too, not only after
  the tables referenced by their foreign keys.
- Added `Table::render_create_table()` and `ModelInstaller::render_create_tables()`, which return the
  SQL that creates the tables, without executing it.

### Backward Incompatible Changes

- Removed `Connection::begin()`. Use `Connection::transaction()`, or `$connection->pdo->beginTransaction()` to manage
  the transaction yourself.
- `Driver` declares `render_create_table()`. `BasicDriver::render_create_table()` is public instead of
  protected.
- `Model::find_one()` and `find_many()`, and the relations, including their preloading, fetch with
  `Query::$record` and `$records`, so they throw `LogicException` if a custom query class calls
  `select()` or `mode()` on every query.
- The `Query::$count` property is typed `int` instead of `int|array`.
- `Query::count()` counts the rows that the query returns: the groups of `group()`, within the
  limits of `skip()` and `take()`, and the distinct rows of a `SELECT DISTINCT`.
- `take(0)` takes no row instead of being ignored: `all()` and `records()` return nothing, and
  `delete()` doesn't remove every record.
- Iterating over a query stays within the limits of `take()`, which was ignored.
- `Query::delete()` returns the number of deleted rows instead of a `Statement`. `Query::update()`
  returns the number of updated rows.
- `Query::delete()` throws `LogicException` if `where()` was called but filters nothing, as with
  `where([])` or `where([ '!nid' => [] ])`, which removed every record. `update()` does too.
- `Query::delete()` throws `LogicException` if `group()` or `having()` was used. `having()` without
  `group()` was ignored, so every matching record was removed.
- `Query::delete()` throws `LogicException` with an inherited model, unless `$tables` is specified:
  the rows of the parent tables were left behind.
- `Query::delete()` aliases the table, so conditions can use `{alias}`. Conditions that qualify a
  column with the table name must use the alias instead.
- `Query::average()` returns `?float` instead of `int`, and `sum()` returns `int|float` instead of
  `int`. `minimum()` and `maximum()` return `int|float|string|null` instead of `int|string`.
- `Query::average()`, `sum()`, `minimum()`, and `maximum()` throw `LogicException` if `group()`,
  `skip()`, or `take()` was used.
- `Query::$rc` and `Statement::$rc` can be a `float`.
- `Query::join(record:)` resolves the join from the relations between the models instead of guessing
  the key, and throws `RelationNotFound` or `AmbiguousRelation` (both `LogicException`) when no relation, or more than one, links them. `on` can
  be a column or an `ON` expression.
- The message of `RecordNotFound` thrown by `Model::find()`, `find_one()`, and `find_many()` is now
  `No <class> for: <key>[, <key>…]`, whatever the number of keys, instead of
  `No <class> for key <key>` / `No <class> for keys <keys>`.
- Renamed `ModelCollection` as `ModelRegistry`, and `ConnectionCollection` as `ConnectionRegistry`.
- Moved `install()`, `uninstall()`, and `is_installed()` from `ModelCollection` to the new
  `ModelInstaller`, which takes any `ModelIterator`. Replace `$models->install()` with
  `new ModelInstaller($models)->install()`.
- Removed unused `ModelAttribute`.
- Column default values are now rendered as SQL literals: strings are quoted and escaped, numbers
  of numeric columns and the `CURRENT_*` keywords are rendered as is. Defaults that were quoted by
  hand, such as `"'madonna'"`, must be unquoted.
- `Table::save()` no longer takes `$options`, which was unused, and returns `int` instead of
  `int|false`.
- `Table::insert()` throws `LogicException` when both `ignore` and `upsert` are requested.
- Removed `ActiveRecord::$model` and the `$model` parameter of the `ActiveRecord` constructor. Use
  `ActiveRecord::model()` instead, which resolves the model with `StaticModelProvider`. A model
  provider must now be defined before records are used.
- Removed `ActiveRecord::__debugInfo()`, it only existed to hide `$model`.
- Without `select()`, a query now selects only the columns of its record, e.g.
  `SELECT article.*, node.*` instead of `SELECT *`. The columns of joined tables are no longer
  hydrated into records, and no longer overwrite the record's columns of the same name. Use
  `select('*')` to get them, as arrays.
- `Boolean` no longer extends `Integer`, it extends `Column`. It doesn't have `$size` or
  `$unsigned` anymore, and MySQL no longer renders `BOOLEAN UNSIGNED`, which MySQL rejects.
- Removed `Model::new()`. Instantiate the record class instead, e.g. `new Node()`.
- With SQLite, an upsert now uses `ON CONFLICT … DO UPDATE` instead of `INSERT OR REPLACE`. Columns
  that are not provided keep their values instead of being reset, and only primary key conflicts
  trigger the update. This matches MySQL and PostgreSQL.
- Removed `ScopeNotDefine`, a leftover from scopes.
- Removed `StatementInvocationFailed` for it's never used.
- Unnamed indexes on SQLite and PostgreSQL are now scoped with the prefixed table name
  (e.g. `prefix_users_status`), instead of using bare column names that collide across tables.
- When `foreign_key` is omitted, a has-many relation now resolves it from the `BelongsTo` column of
  the related record that references the owner, or one of its ancestors. It used to default to the
  name of the owner's primary key, which silently matched the wrong records when the related record
  had a column of the same name, such as `id`. `ConfigBuilder::build()` throws `InvalidConfig` if no
  `BelongsTo` column references the owner, or if several do: specify `foreign_key` then. It also
  throws if `foreign_key` isn't a column of the related record.
- Renamed `Query::join(with:)` as `Query::join(record:)`.
- Removed `ConfigBuilder::use_attributes()`: the schemas and the associations are always built from
  the attributes of the record classes, and `schema_builder` and `association_builder` complete them.
  A record without attributes needs a `schema_builder`, otherwise `add_record()` throws `InvalidConfig`.
- `SchemaBuilder` no longer lets a column replace another one: defining a column that is already
  defined, whether by an attribute or by a previous call, throws `InvalidSchema`, as does defining
  the primary key or an index twice, or an empty column name. Remove the definitions that duplicate
  the attributes of the record.
- `SchemaBuilder::build()` throws `InvalidSchema` when the schema has no columns, or when the
  primary key or an index uses a column that is not defined.
- Removed `SchemaBuilder::use_record()`, pass the record class to the constructor instead. `Schema::from()`
  still creates a schema from a record class.
- Removed `AssociationBuilder::use_record()`, pass the record class to the constructor instead.
  `AssociationBuilder::has_many()` throws `InvalidAssociation` when the associate or the `through`
  record is not a record class, when `foreign_key` or `as` is empty, or when the same relation is defined
  twice, whether by an attribute or by a previous call.
- A `Serial` column is part of the primary key, with or without `#[Id]`, and
  `SchemaBuilder::add_serial()` no longer takes `primary`. A `Serial` that isn't meant to be a key
  now joins it.
- Removed `Integer::$serial` and the `serial` parameter of `Integer` and
  `SchemaBuilder::add_integer()`, which didn't auto-increment the column. Use `Serial` or
  `add_serial()`. Positional arguments after `unsigned` shift.
- `Column::__set_state()` replaces the ones of the columns, and is `final`: a class that extends a
  column can no longer declare it. The properties that such a class adds must be public.
- Removed `IntoColumn`, which was only available on the 7.0 branch. A custom column extends the
  column that `into_column()` returned, with the same arguments.
- `Index::$columns` is required.
- Reworded the messages of the exceptions of `ConfigBuilder`: class names, columns, and parameters
  are quoted with backticks. `ConfigBuilder::build()` also throws `InvalidConfig` when the record
  of a has-many relation, or its `through` record, is not defined.
- Removed everything related to record caching, for now…
- `ConnectionDefinition::DEFAULT_CHARSET_AND_COLLATE` is now `utf8mb4/unicode_ci` instead of
  `utf8/general_ci`, and `TableRendererForMySQL` defaults to `utf8mb4_unicode_ci`.

### Deprecated Features

- `Model::find()` is deprecated, use `Model::find_one()` or `Model::find_many()`.
- `Query::$prepared` is deprecated.
- Passing a column to `Query::count()` is deprecated, use `Query::count_by_column()`.
- Deprecated features now emit an `E_USER_DEPRECATED` notice, in addition to the `@deprecated` tag.

### Other Changes

- Fixed `Query::where()` with empty array values: `['col' => []]` now renders `1 = 0` (matches no records) and `['!col' => []]` renders `1 = 1` (matches every record) across SQLite, MySQL, and PostgreSQL, instead of invalid `IN()` / `NOT IN()`.
- Date properties use property hooks.
- Remove dependency on icanboogie/common.
- `ActiveRecord::save()` returns the record.
- Fixed `ActiveRecord::delete()` for records with a multi-column primary key.
- Fixed `Table::delete()` for inherited tables to delete child-first in a transaction.
- Fixed `ActiveRecord::save()` not setting the `Serial` column of a multi-column primary key, so
  that saving the record again inserted another row. A record without a value for that column is now
  inserted instead of upserted: a conflict with another unique index throws `StatementNotValid`.
- Fixed `Query::count($column)` leaving its `GROUP BY` clause on the query.
- Fixed `Query::count($column)` not quoting the column in its `GROUP BY` clause, which failed with
  reserved words.
- Fixed `Query::count($column)` reporting 0 records without a value in the column.
- Fixed `Query::count()` returning the count of the first group with `group()`, ignoring `take()`,
  and failing with `skip()`.
- Fixed `Query::count()` and the computations failing on PostgreSQL when the query is ordered.
- Fixed MySQL's `ATTR_INIT_COMMAND` to quote `time_zone` with single quotes instead of double quotes
  (which failed under `ANSI_QUOTES`) and include `COLLATE` in `SET NAMES`.
- Fixed `Query::average()`, `sum()`, `minimum()`, `maximum()`, and `$rc` truncating decimal values.
- Fixed `Query::sum()`, `minimum()`, and `maximum()` failing when no record matches.
- Fixed float values being truncated to integers when saved.
- With SQLite, creating a table whose primary key isn't just its `Serial` column throws an
  `InvalidArgumentException` that says so, instead of the "more than one primary key" error of the
  database.
- Fixed a redundant index on primary keys: a column that is the whole primary key no longer gets a
  `UNIQUE` constraint. Existing tables keep theirs. On tables created without it, MySQL may return
  the rows of a query without `ORDER BY` in a different order.
- Fixed MySQL tables always being created with the `utf8_general_ci` collate, they now use the
  collate of the connection.
- Fixed the size of integers on MySQL, every size created an `INT`. `Integer::SIZE_*` now map to
  `TINYINT`, `SMALLINT`, `MEDIUMINT`, `INT`, and `BIGINT`. Existing tables keep their `INT`
  columns: alter those declared with another size, along with the foreign keys referencing them,
  which MySQL requires to have the same type.
- Fixed updating a record spread over multiple tables with PostgreSQL.
- Fixed PostgreSQL tables with unsigned integers, PostgreSQL has no `UNSIGNED`.
- Fixed the primary key of a child table not having the signedness of its parent's primary key. With
  MySQL, `INTEGER UNSIGNED` parents had `INTEGER` children.
- SQLite connections enable foreign keys with `PRAGMA foreign_keys = ON`.
- Saving or updating a record spread over multiple tables happens in a transaction, unless one is
  already active.
- Fixed upserts on MySQL and PostgreSQL for tables where every column is part of the primary key,
  such as join tables. The update clause used to be empty, which is invalid SQL.
- Fixed relations through a pivot not fetching the columns of the parents of the related record. The
  query no longer joins the table of the owner, filters on the column of the pivot, and quotes its
  columns.
- The columns of a pivot are resolved by `ConfigBuilder`, from its `BelongsTo` columns that
  reference the owner and the related record, or one of their ancestors, instead of being searched
  each time the relation is used. A pivot that doesn't reference them, or references them more than
  once, fails the build with `InvalidConfig`, instead of failing at runtime or using the first
  `BelongsTo`. With `through`, `foreign_key` is the column of the pivot that references the owner,
  which makes a pivot that references the same class twice possible, e.g. friendships.
- Use `Pdo\Mysql::ATTR_INIT_COMMAND` instead of `PDO::MYSQL_ATTR_INIT_COMMAND`, which is deprecated
  since PHP 8.5.
- `StaticModelProvider` now caches models per record class, and `set()` invalidates the cache.
- The documentation moved from `README.md` to `docs/`, one page per topic, and was updated for v7.0.
- The license is now BSD-3-Clause, as for the other ICanBoogie packages.
- The code style is checked with PHP-CS-Fixer instead of PHP_CodeSniffer, which broke on property hooks.



## v6.0.0

### New Requirements

- PHP 8.2+

### New features

- Added interface `ModelProvider`. `ModelCollection` implements it. Better use this one than depend on `ModelCollection`.
- Added `SchemaBuilder` to build schema using a fluent API.
- Added `through` option for `has_may` relationship.
- Added a config builder.
- The static methods `ActiveRecord::query()` and `where()` can be used to create a query directly from an ActiveRecord.

### Backward Incompatible Changes

- The `ActiveRecord` class is now abstract and require extension.
- The `Query` class is now defined by the `Model` instead of provided by `ModelDefinition`. The `query_class` directive has been removed.
- Model parents are now resolved using PHP inheritance on ActiveRecord classes. The `extends` directive has been removed.
- Models are now identified by their ActiveRecord, the `id` property has been removed.
- `Table` requires a `Connection` instance in its constructor, the `CONNECTION` attribute is no longer replaced by a `Connection` instance.
- Replaced attributes arrays to initialize tables and models with objects.
- `ConnectionCollection` and `ModelCollection` no longer implement `ArrayAccess`, and are read only. Use the `connection_for_id()` method to obtain a connection. Use the `model_for_record()` method to obtain a model.
- Removed `Model::join()`.
- Removed support for `implements` in `Table`.
- Removed `get_model()`
- Removed the notion of scopes on Model, they are better replaced with Query extensions.
- Removed forwarded query methods on the model. Still `query()` and `where()` remain available.
- The `Model` class no longer implements `ArrayAccess`.
- Metrics are now collected with `ConnectionTelemetry`.

### Deprecated Features

None

### Other Changes

- `ActiveRecord` uses `StaticModelProvider` to obtain its model.
- For models extending other models, the primary key is now inherited during config building instead of resolved during `Table` constructor.
