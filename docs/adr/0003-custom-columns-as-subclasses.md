# ADR 0003: Custom columns are subclasses of the basic columns

- Status: Accepted
- Date: 2026-11-30
- Supersedes [ADR 0001](0001-custom-columns-with-into-column.md)



## Context

[ADR 0001](0001-custom-columns-with-into-column.md) introduced custom columns: a class that extends
a basic column, such as `Character` or `Integer`, and implements `IntoColumn` to turn into the basic
column that is stored. The table renderers match the exact class of a column, so they can't render
the custom class itself.

A custom column therefore describes its storage twice: with the properties inherited from its
parent (`size`, `unsigned`, `null`, `unique`, …), and with the column that `into_column()` returns.
Nothing keeps the two in agreement, and code reads one or the other. With a `Year` that extends
`Integer` and turns into an unsigned `SMALLINT`:

- A foreign key referencing a `Year` primary key is created as a signed `INT`, because
  `ConfigBuilder` aligns it on the inherited properties. MySQL requires both columns to have the
  same type.
- A cached configuration holds an `Integer` instead of a `Year`, because `Year` inherits the
  `__set_state()` of its parent. The conversion is lost, and the column is created as a signed
  `INT`, without any error.

Other code reads `null` from the declared column too, such as belongs-to relations, and saving a
record.

Converting the columns once, in `SchemaBuilder`, would make all the readers agree. But a conversion
only goes one way: the schema could no longer tell that a column is a `Year`, or give access to
whatever else the custom column holds. **A schema keeps the columns as they are declared.**



## Decision

**A column instance is a data object, without behavior.** It describes storage, and whatever it
holds is there to be read: its properties are public. Protected and private ones have no place in
it. This doesn't concern the constants and static methods of a column class, which affect neither
rendering nor restoring.

**A custom column extends a basic column, and configures it.** The properties of the parent are the
only description of the storage. There is nothing to convert, `IntoColumn` is removed.

```php
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Uuid extends Character
{
    public function __construct(bool $null = false, bool $unique = false)
    {
        parent::__construct(size: 36, fixed: true, null: $null, unique: $unique);
    }
}
```

**The table renderers match columns with `instanceof`.** A custom column is rendered as the column
it extends, including what is specific to an engine. A column that extends `Column` directly is
still rejected.

**Subclasses are matched before their parent.** `Serial` and `BelongsTo` extend `Integer`: where a
renderer treats them differently, as PostgreSQL does for `Serial`, and SQLite for both, they are
matched first. They are the only basic columns that extend another one.

**The basic columns can be extended**, except `Serial` and `BelongsTo`, which stay `final`:
`Boolean`, `Text`, `Blob`, `Date`, `DateTime`, `Time`, and `Timestamp` are no longer `final`.

**A column restores its exact class from a cached configuration.** `Column` gets a single
`__set_state()`, declared `final`, that replaces the ones of the basic columns. It recreates the
class with its properties, without calling the constructor, whose parameters are specific to each
custom column.

A new custom column has nothing to write, but an existing `__set_state()` has to be deleted. Because
the method is `final`, PHP refuses a class that still declares one. Otherwise, depending on the
return types, on whether the class is `final`, and on the version of PHP, the leftover would either
be refused, or silently keep calling the constructor.

**The CHANGELOG lists the backward incompatible changes**: `IntoColumn` is removed, and custom
columns can no longer declare `__set_state()`. `IntoColumn` is not part of a tagged release, but
code that follows the 7.0 branch uses it.



## Consequences

Positive:

- The storage of a column is described in one place. Rendering, foreign keys, relations, and saving
  records read the same properties.
- A custom column is a constructor, there is no interface to implement.
- `Column` stays an abstract class with the same properties, and no type is added.
- The schema and the cached configuration keep the custom columns, so they can be inspected.

Negative:

- An existing custom column has to delete `IntoColumn`, `into_column()`, and `__set_state()`. It
  has to extend the class that `into_column()` returned, and give it the same arguments. One that
  turned into a `Serial` or a `BelongsTo` can't, since they are `final`.
- A custom column can't change how it is restored from a cached configuration.
- A custom column is stored as the column it extends. It can compute the arguments of its parent,
  but it can't be stored as another type, or choose between two.
- The renderers no longer reject a subclass: one meant to be stored differently is rendered as its
  parent, without any error.
- The order of the `instanceof` checks matters. A column of the package that extends another one has
  to be placed before its parent in each renderer that treats them differently. Static analysis
  reports a check that follows the one of its parent, in a `match (true)`.
- Restoring an object without its constructor is unusual. It skips validation, which is acceptable
  because the properties come from an object that was constructed.
- The properties that a custom column adds must be public, without `private(set)`, and their values
  must be ones that `var_export()` can restore. Nothing checks it when the column is declared:
  loading a cached configuration fails with a private property, and accepts a protected one.

Not covered:

- There are no custom serials or belongs-to columns, since `Serial` and `BelongsTo` are `final`.
- The columns that `ConfigBuilder` creates to match a primary key, for a child record or a foreign
  key, are basic columns: they have the storage of a custom primary key, not its class.
- A custom column can't render differently on each engine.



## Why ADR 0001 rejected `instanceof`

- **The order of the checks becomes important.** It does, but only between the columns of the
  package. A custom column needs no check of its own, and can't extend `Serial` or `BelongsTo`, so
  it can't come between them and `Integer`.
- **An unrelated subclass is quietly rendered as its parent.** That is now what extending a column
  means.
- **A subclass can't map to a different type.** This remains true. It is the price of describing the
  storage once: the freedom to differ from the parent is what lets the readers disagree.
- **Each engine repeats the ordering.** It is limited to the two columns that extend `Integer`, and
  the tests of each renderer cover them.



## Alternatives considered

- **Keep ADR 0001, and convert the columns when a table is rendered.** The renderers agree, but
  `ConfigBuilder` and the cache still read the inherited properties.
- **Convert in `SchemaBuilder`.** Every reader sees basic columns, but the custom columns are gone
  from the schema, and can't be recovered.
- **Custom columns extend `Column`, and implement `IntoColumn`.** No parent contradicts the
  conversion, but a custom column keeps its own `null`, `unique`, and `default`, which can disagree
  with the converted column, and every reader of the storage has to convert first.
- **`Column` becomes an interface, with a `StandardColumn` that describes storage, and a
  `CustomColumn` that converts into one.** The storage is described once, a custom column can be
  stored as any type, and static analysis finds the reads of storage that don't convert, but not
  the `instanceof` checks. It breaks the code that extends `Column` or reads its properties, adds
  two types, and requires every reader to convert.
