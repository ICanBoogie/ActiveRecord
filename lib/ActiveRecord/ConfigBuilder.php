<?php

namespace ICanBoogie\ActiveRecord;

use Closure;
use ICanBoogie\ActiveRecord;
use ICanBoogie\ActiveRecord\Config\Assert;
use ICanBoogie\ActiveRecord\Config\Association;
use ICanBoogie\ActiveRecord\Config\AssociationBuilder;
use ICanBoogie\ActiveRecord\Config\BelongsToAssociation;
use ICanBoogie\ActiveRecord\Config\ConnectionDefinition;
use ICanBoogie\ActiveRecord\Config\HasManyAssociation;
use ICanBoogie\ActiveRecord\Config\HasOneAssociation;
use ICanBoogie\ActiveRecord\Config\InvalidConfig;
use ICanBoogie\ActiveRecord\Config\ModelDefinition;
use ICanBoogie\ActiveRecord\Config\TableDefinition;
use ICanBoogie\ActiveRecord\Config\TransientAssociation;
use ICanBoogie\ActiveRecord\Config\TransientHasManyAssociation;
use ICanBoogie\ActiveRecord\Config\TransientHasOneAssociation;
use ICanBoogie\ActiveRecord\Config\TransientModelDefinition;
use ICanBoogie\ActiveRecord\Schema\Integer;
use ICanBoogie\Config\Builder;
use olvlvl\ComposerAttributeCollector\Attributes;
use Throwable;

use function array_keys;
use function assert;
use function class_exists;
use function count;
use function get_parent_class;
use function ICanBoogie\trim_suffix;
use function implode;
use function is_a;
use function is_string;
use function is_subclass_of;
use function json_encode;
use function preg_match;
use function strlen;
use function strrpos;
use function substr;

/**
 * @implements Builder<Config>
 */
final class ConfigBuilder implements Builder
{
    public static function get_fragment_filename(): string
    {
        return 'activerecord';
    }

    private const string REGEXP_TIMEZONE = '/^[-+]\d{2}:\d{2}$/';
    public const string ID_SUFFIX = '_id';

    /**
     * @var array<non-empty-string, ConnectionDefinition>
     */
    private array $connections = [];

    /**
     * @var array<class-string<ActiveRecord>, TransientModelDefinition>
     */
    private array $model_definitions = [];

    /**
     * @var array<class-string<ActiveRecord>, TransientAssociation>
     *     Where _key_ is a model identifier.
     */
    private array $association = [];

    private bool $discovery = false;

    /**
     * Enables the discovery of the active records tagged with {@see Schema\SchemaAttribute}, they are
     * added to the configuration when {@see build()} is invoked.
     *
     * Discovery requires `olvlvl/composer-attribute-collector`.
     *
     * Records tagged with {@see Schema\Record} are discovered too, and use its options. Only the attributes
     * declared by a record itself are considered: a record that inherits all its attributes from a parent,
     * and declares none of its own, is not discovered. Use {@see add_record()} to add such records.
     *
     * @return $this
     */
    public function enable_discovery(): self
    {
        $this->discovery = true;

        return $this;
    }

    /**
     * @return $this
     */
    public function disable_discovery(): self
    {
        $this->discovery = false;

        return $this;
    }

    public function build(): Config
    {
        if ($this->discovery) {
            $this->discover_records();
        }

        $this->validate_models();

        $associations = $this->build_associations();
        $this->resolve_foreign_keys();
        $models = $this->build_models($associations);

        return new Config($this->connections, $models);
    }

    /**
     * Adds the active records tagged with a {@see Schema\SchemaAttribute}, on their class or on
     * their properties, that have not been added already.
     */
    private function discover_records(): void
    {
        class_exists(Attributes::class)
        or $this->error("Discovery requires `olvlvl/composer-attribute-collector`");

        $predicate = Attributes::predicateForAttributeInstanceOf(Schema\SchemaAttribute::class);
        $classes = [];

        foreach (Attributes::filterTargetClasses($predicate) as $target) {
            $classes[$target->name] = true;
        }

        foreach (Attributes::filterTargetProperties(
            fn(string $attribute): bool => $predicate($attribute)
        ) as $target) {
            $classes[$target->class] = true;
        }

        $options = [];

        foreach (Attributes::findTargetClasses(Schema\Record::class) as $target) {
            $classes[$target->name] = true;
            $options[$target->name] = $target->attribute;
        }

        foreach (array_keys($classes) as $class) {
            if (!is_subclass_of($class, ActiveRecord::class) || isset($this->model_definitions[$class])) {
                continue;
            }

            $record = $options[$class] ?? null;

            if (!$record instanceof Schema\Record) {
                $this->add_record($class);

                continue;
            }

            $this->add_record(
                $class,
                model_class: $record->model_class,
                query_class: $record->query_class,
                table_name: $record->table_name,
                alias: $record->alias,
                connection: $record->connection,
            );
        }
    }

    /**
     * @throws InvalidConfig
     */
    private function error(string $message, ?Throwable $previous = null): never
    {
        throw new InvalidConfig($message, $previous);
    }

    private function validate_models(): void
    {
        foreach ($this->model_definitions as $definition) {
            $this->connections[$definition->connection] ?? $this->error(
                "`$definition->activerecord_class` uses the connection `$definition->connection`, which is not configured"
            );

            $this->resolve_parent_definition($definition);
        }
    }

    /**
     * @return array<class-string<ActiveRecord>, Association>
     */
    private function build_associations(): array
    {
        foreach ($this->model_definitions as $definition) {
            $parent = $this->resolve_parent_definition($definition);

            if (!$parent) {
                continue;
            }

            $parent_schema = $parent->schema;
            $primary = $parent_schema->primary;

            is_string($primary)
            or $this->error(
                "`$definition->activerecord_class` cannot extend `$parent->activerecord_class`,"
                . " its primary key is not a single column, given: " . json_encode($primary)
            );

            $schema = $definition->schema;
            $parent_column = $parent_schema->columns[$primary];

            assert($parent_column instanceof Integer);

            $definition->schema = new Schema(
                columns: [
                    // The child shares the primary key of its parent, its type must be the same.
                    $primary => new Integer(
                        size: $parent_column->size,
                        unsigned: $parent_column->unsigned,
                        unique: true,
                    ),
                ] + $schema->columns,
                primary: $primary,
                indexes: $schema->indexes,
            );
        }

        $associations = [];

        foreach ($this->association as $activerecord_class => $association) {
            $owner = $this->model_definitions[$activerecord_class];

            $belongs_to = [];

            foreach ($owner->schema->belongs_to_iterator() as $name => $column) {
                try {
                    $belongs_to[] = $this->resolve_belongs_to($name, $column);
                } catch (Throwable $e) {
                    $this->error(
                        "Unable to apply `$owner->activerecord_class::belongs_to($column->associate::$name)`",
                        previous: $e
                    );
                }
            }

            $has_many = [];

            foreach ($association->has_many as $item) {
                try {
                    $has_many[] = $this->resolve_has_many($owner, $item);
                } catch (Throwable $e) {
                    $this->error(
                        "Unable to apply `$owner->activerecord_class::has_many($item->associate)`",
                        previous: $e
                    );
                }
            }

            $has_one = [];

            foreach ($association->has_one as $item) {
                try {
                    $has_one[] = $this->resolve_has_one($owner, $item);
                } catch (Throwable $e) {
                    $this->error(
                        "Unable to apply `$owner->activerecord_class::has_one($item->associate)`",
                        previous: $e
                    );
                }
            }

            $associations[$activerecord_class] = new Association(
                belongs_to: $belongs_to,
                has_many: $has_many,
                has_one: $has_one,
            );
        }

        return $associations;
    }

    /**
     * Creates foreign keys from the {@see Schema\BelongsTo} columns that define an action on delete.
     *
     * The columns are aligned on the size and signedness of the referenced primary key, as MySQL
     * requires.
     */
    private function resolve_foreign_keys(): void
    {
        foreach ($this->model_definitions as $definition) {
            $schema = $definition->schema;
            $columns = $schema->columns;
            $foreign_keys = $schema->foreign_keys;

            foreach ($schema->belongs_to_iterator() as $name => $column) {
                if (!$column->on_delete) {
                    continue;
                }

                try {
                    [ $columns[$name], $foreign_keys[] ] = $this->resolve_foreign_key($definition, $name, $column);
                } catch (Throwable $e) {
                    $this->error(
                        "Unable to create foreign key `$definition->activerecord_class::$name`",
                        previous: $e
                    );
                }
            }

            if ($foreign_keys === $schema->foreign_keys) {
                continue;
            }

            $definition->schema = new Schema(
                columns: $columns,
                primary: $schema->primary,
                indexes: $schema->indexes,
                foreign_keys: $foreign_keys,
                comments: $schema->comments,
            );
        }
    }

    /**
     * @param non-empty-string $name
     *
     * @return array{ Schema\BelongsTo, Schema\ForeignKey }
     */
    private function resolve_foreign_key(
        TransientModelDefinition $definition,
        string $name,
        Schema\BelongsTo $column,
    ): array {
        $on_delete = $column->on_delete;
        assert($on_delete !== null);

        $associate = $this->model_definitions[$column->associate]
            ?? $this->error("The associated record `$column->associate` is not defined");

        $associate->connection === $definition->connection
        or $this->error(
            "A foreign key cannot reference a table on another connection,"
            . " `$associate->activerecord_class` uses the connection `$associate->connection`"
        );

        $references = $associate->schema->primary;

        is_string($references)
        or $this->error("The primary key of `$associate->activerecord_class` is not a single column");

        $referenced_column = $associate->schema->columns[$references];

        $referenced_column instanceof Integer
        or $this->error("The primary key of `$associate->activerecord_class` is not an integer");

        ($on_delete !== Schema\OnDelete::SetNull || $column->null)
        or $this->error("The column must be nullable to use `OnDelete::SetNull`");

        return [
            new Schema\BelongsTo(
                associate: $column->associate,
                size: $referenced_column->size,
                unsigned: $referenced_column->unsigned,
                null: $column->null,
                unique: $column->unique,
                as: $column->as,
                on_delete: $on_delete,
            ),
            new Schema\ForeignKey(
                column: $name,
                table: $associate->table_name,
                references: $references,
                on_delete: $on_delete,
            ),
        ];
    }

    private function resolve_parent_definition(TransientModelDefinition $definition): ?TransientModelDefinition
    {
        $parent_class = get_parent_class($definition->activerecord_class);

        if ($parent_class === ActiveRecord::class) {
            return null;
        }

        return $this->model_definitions[$parent_class]
            ?? $this->error(
                "`$definition->activerecord_class` extends `$parent_class`, which is not defined"
            );
    }

    /**
     * Builds model configuration from model transient configurations and association configurations.
     *
     * @param array<class-string<ActiveRecord>, Association> $associations
     *
     * @return array<class-string<ActiveRecord>, ModelDefinition>
     */
    private function build_models(array $associations): array
    {
        $models = [];

        foreach ($this->model_definitions as $activerecord_class => $transient) {
            $models[$activerecord_class] = new ModelDefinition(
                table: new TableDefinition(
                    name: $transient->table_name,
                    schema: $transient->schema,
                    alias: $transient->alias,
                ),
                model_class: $transient->model_class,
                activerecord_class: $transient->activerecord_class,
                query_class: $transient->query_class,
                connection: $transient->connection,
                association: $associations[$activerecord_class] ?? null,
            );
        }

        return $models;
    }

    /**
     * @param non-empty-string $local_key
     */
    private function resolve_belongs_to(string $local_key, Schema\BelongsTo $column): BelongsToAssociation
    {
        $associate = $this->model_definitions[$column->associate]
            ?? $this->error("The associated record `$column->associate` is not defined");

        $associate->schema->has_single_column_primary
        or $this->error(
            "The primary key of `$associate->activerecord_class` is not a single column"
        );

        $foreign_key = $associate->schema->primary;
        assert(is_string($foreign_key));
        $as = $column->as ?? trim_suffix($local_key, self::ID_SUFFIX);

        assert(strlen($as) > 0);

        return new BelongsToAssociation(
            $associate->activerecord_class,
            $local_key,
            $foreign_key,
            $as,
        );
    }

    private function resolve_has_many(
        TransientModelDefinition $owner,
        TransientHasManyAssociation $association
    ): HasManyAssociation {
        [ $related, $foreign_key, $through, $through_key ] = $this->resolve_has($owner, $association);
        $as = $association->as ?? Inflector::pluralize($related->alias);

        assert(strlen($as) > 1);

        return new HasManyAssociation(
            associate: $related->activerecord_class,
            foreign_key: $foreign_key,
            as: $as,
            through: $through?->activerecord_class,
            through_key: $through_key,
        );
    }

    private function resolve_has_one(
        TransientModelDefinition $owner,
        TransientHasOneAssociation $association
    ): HasOneAssociation {
        [ $related, $foreign_key, $through, $through_key ] = $this->resolve_has($owner, $association);
        $as = $association->as ?? $related->alias;

        assert(strlen($as) > 0);

        return new HasOneAssociation(
            associate: $related->activerecord_class,
            foreign_key: $foreign_key,
            as: $as,
            through: $through?->activerecord_class,
            through_key: $through_key,
        );
    }

    /**
     * Resolves what a has-many and a has-one association have in common: the related record, the
     * column that references the owner, and, with a pivot, the pivot and its column that references
     * the related record.
     *
     * Without a pivot, the column that references the owner is on the related record. With a pivot,
     * both columns are on the pivot, so the relation doesn't have to look for them when it's used.
     *
     * @return array{
     *     TransientModelDefinition,
     *     non-empty-string,
     *     TransientModelDefinition|null,
     *     non-empty-string|null,
     * }
     */
    private function resolve_has(
        TransientModelDefinition $owner,
        TransientHasManyAssociation|TransientHasOneAssociation $association
    ): array {
        if (!$owner->schema->has_single_column_primary) {
            // @phpstan-ignore-next-line // primary is an array at this point
            $primary_str = implode(", ", $owner->schema->primary);

            $this->error("The primary key of `$owner->activerecord_class` is not a single column: `$primary_str`");
        }

        $related = $this->model_definitions[$association->associate]
            ?? $this->error("The associated record `$association->associate` is not defined");

        if (!$association->through) {
            return [ $related, $this->resolve_has_column($owner, $related, $association->foreign_key), null, null ];
        }

        $through = $this->model_definitions[$association->through]
            ?? $this->error("The `through` record `$association->through` is not defined");

        $related->schema->has_single_column_primary
        or $this->error("The primary key of `$related->activerecord_class` is not a single column");

        $foreign_key = $this->resolve_has_column($owner, $through, $association->foreign_key);
        // The pivot can reference the related record and the owner with the same class, e.g. friends.
        $through_key = $this->resolve_has_foreign_key($related, $through, except: $foreign_key, option: null);

        return [ $related, $foreign_key, $through, $through_key ];
    }

    /**
     * Returns the column of `$record` that references the owner: the one specified, which must
     * exist, or the one resolved from its {@see Schema\BelongsTo} columns.
     *
     * @return non-empty-string
     */
    private function resolve_has_column(
        TransientModelDefinition $owner,
        TransientModelDefinition $record,
        ?string $specified,
    ): string {
        if ($specified === null) {
            return $this->resolve_has_foreign_key($owner, $record);
        }

        $specified !== '' && $record->schema->has_column($specified)
        or $this->error("`$record->activerecord_class` has no column `$specified`");

        return $specified;
    }

    /**
     * Resolves the column of `$related` that references `$owner`, or one of its ancestors, from the
     * {@see Schema\BelongsTo} columns of `$related`. A column that references the owner itself is
     * preferred over one that references an ancestor.
     *
     * @param non-empty-string|null $except
     *     A column that isn't a candidate, because it's already used.
     * @param non-empty-string|null $option
     *     The option that resolves an ambiguity, suggested in the error messages.
     *
     * @return non-empty-string
     */
    private function resolve_has_foreign_key(
        TransientModelDefinition $owner,
        TransientModelDefinition $related,
        ?string $except = null,
        ?string $option = 'foreign_key',
    ): string {
        $exact = [];
        $inherited = [];
        $hint = $option ? ", specify `$option`" : "";

        foreach ($related->schema->belongs_to_iterator() as $name => $column) {
            if ($name === $except) {
                continue;
            }

            if ($column->associate === $owner->activerecord_class) {
                $exact[] = $name;
            } elseif (is_a($owner->activerecord_class, $column->associate, true)) {
                $inherited[] = $name;
            }
        }

        $candidates = $exact ?: $inherited;

        count($candidates) > 0
        or $this->error(
            "`$related->activerecord_class` has no BelongsTo column referencing"
            . " `$owner->activerecord_class`$hint"
        );

        count($candidates) === 1
        or $this->error(
            "`$related->activerecord_class` has several BelongsTo columns referencing"
            . " `$owner->activerecord_class` (" . implode(', ', $candidates) . ")$hint"
        );

        return $candidates[0];
    }

    /**
     * Adds a connection definition.
     *
     * @param non-empty-string $id
     * @param non-empty-string $dsn
     * @param non-empty-string|null $username
     * @param non-empty-string|null $password
     * @param non-empty-string|null $table_name_prefix
     * @param non-empty-string $charset_and_collate
     * @param non-empty-string $time_zone
     *
     * @return $this
     */
    public function add_connection(
        string $id,
        string $dsn,
        string|null $username = null,
        string|null $password = null,
        string|null $table_name_prefix = null,
        string $charset_and_collate = ConnectionDefinition::DEFAULT_CHARSET_AND_COLLATE,
        string $time_zone = ConnectionDefinition::DEFAULT_TIMEZONE,
    ): self {
        $this->assert_time_zone($time_zone);

        $this->connections[$id] = new ConnectionDefinition(
            id: $id,
            dsn: $dsn,
            username: $username,
            password: $password,
            table_name_prefix: $table_name_prefix,
            charset_and_collate: $charset_and_collate,
            time_zone: $time_zone
        );

        return $this;
    }

    private function assert_time_zone(string $time_zone): void
    {
        $pattern = self::REGEXP_TIMEZONE;

        if (!preg_match($pattern, $time_zone)) {
            $this->error("The time zone `$time_zone` does not match the pattern `$pattern`");
        }
    }

    /**
     * Adds a record definition.
     *
     * @param class-string<ActiveRecord> $record_class
     * @param class-string<Model<*>> $model_class
     * @param class-string<Query<*>> $query_class
     * @param non-empty-string|null $table_name
     * @param non-empty-string|null $alias
     * @param (Closure(SchemaBuilder): SchemaBuilder)|null $schema_builder
     * @param (Closure(AssociationBuilder): AssociationBuilder)|null $association_builder
     * @param non-empty-string $connection
     */
    public function add_record(
        string $record_class,
        string $model_class = Model::class,
        string $query_class = Query::class,
        ?string $table_name = null,
        ?string $alias = null,
        ?Closure $schema_builder = null,
        ?Closure $association_builder = null,
        string $connection = Config::DEFAULT_CONNECTION_ID,
    ): self {
        try {
            Assert::extends_activerecord($record_class);
        } catch (Throwable $e) {
            $this->error($e->getMessage(), $e);
        }

        [ $inner_schema_builder, $inner_association_builder ] = $this->create_builders($record_class);

        // schema

        if ($schema_builder) {
            $schema_builder($inner_schema_builder);
        } elseif ($inner_schema_builder->is_empty()) {
            $this->error("The schema of `$record_class` is empty");
        }

        // association

        $schema = $inner_schema_builder->build();

        if ($association_builder) {
            $association_builder($inner_association_builder);
        }

        $this->association[$record_class] = $inner_association_builder->build();

        // transient model

        $table_name ??= self::resolve_table_name($record_class);

        $this->model_definitions[$record_class] = new TransientModelDefinition(
            schema: $schema,
            model_class: $model_class,
            activerecord_class: $record_class,
            query_class: $query_class,
            table_name: $table_name,
            alias: $alias ?? Inflector::singularize($table_name), // @phpstan-ignore-line
            connection: $connection,
        );

        return $this;
    }

    /**
     * @param class-string<ActiveRecord> $activerecord_class
     *
     * @return non-empty-string
     */
    private static function resolve_table_name(string $activerecord_class): string
    {
        $pos = strrpos($activerecord_class, '\\');
        $base = substr($activerecord_class, $pos + 1);

        return Inflector::pluralize(Inflector::underscore($base)); // @phpstan-ignore-line
    }

    /**
     * Creates a schema builder and an association builder.
     *
     * If attributes are enabled, they are configured using the attributes on the ActiveRecord.
     *
     * @param class-string<ActiveRecord> $activerecord_class
     *
     * @return array{ SchemaBuilder, AssociationBuilder }
     */
    private function create_builders(string $activerecord_class): array
    {
        $schema_builder = new SchemaBuilder($activerecord_class);
        $association_builder = new AssociationBuilder($activerecord_class);

        return [ $schema_builder, $association_builder ];
    }
}
