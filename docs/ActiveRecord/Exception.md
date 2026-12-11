# Exceptions

The exceptions defined by the package implement the [Exception][] interface, so they can be
identified easily:

```php
<?php

try {
    // …
} catch (\ICanBoogie\ActiveRecord\Exception $e) {
    // an ActiveRecord exception
} catch (\Exception $e) {
    // some other exception
}
```

| Exception                      | Thrown when                                                                                  |
|--------------------------------|----------------------------------------------------------------------------------------------|
| [AmbiguousRelation][]          | More than one relation links two models, e.g. when joining them. `relations` has them.       |
| [Config\InvalidAssociation][]  | An association is not valid, e.g. a has-many relation is defined twice, or refers to a class that is not a record. |
| [Config\InvalidConfig][]       | The config built with `ConfigBuilder` is not valid, e.g. a relation refers to an undefined record. |
| [ConnectionNotDefined][]       | A connection is requested with an identifier that is not defined.                            |
| [ConnectionNotEstablished][]   | A connection can't be established. The message doesn't include the DSN or the credentials.   |
| [DriverNotDefined][]           | The DSN uses a driver other than `sqlite`, `mysql`, or `pgsql`.                              |
| [Schema\InvalidSchema][]       | A schema is not valid, e.g. a column is defined twice, or the primary key uses an undefined column. |
| [RecordNotFound][]             | `find_one()` or `find_many()` can't find one or more records. `records` has the records that were found.   |
| [RecordNotValid][]             | A record is not valid when it is saved. `errors` has the validation errors.                  |
| [RelationNotDefined][]         | A relation is requested from `Model::$relations` with a name that is not defined.            |
| [RelationNotFound][]           | No relation links two models, e.g. when joining them. `model` and `other` are the models.    |
| [RelationNotPreloadable][]     | A relation that can't be preloaded is included in a query, e.g. a relation through a pivot. `relation` is the relation. |
| [StatementNotValid][]          | A statement can't be prepared or executed. `statement`, `args`, and `original`, the `PDOException`, describe it. |
| [UnableToSetFetchMode][]       | The fetch mode of a statement can't be set.                                                  |
| [UniqueConstraintViolation][]  | Subclass of [StatementNotValid][] thrown when a statement violates a unique or primary key constraint. |

Some errors are reported with SPL exceptions instead, such as the `LogicException` thrown when a
model is requested for a record class that is not defined, or when a record without a primary key
is deleted.



[Exception]:                ../../lib/ActiveRecord/Exception.php
[AmbiguousRelation]:        ../../lib/ActiveRecord/AmbiguousRelation.php
[Config\InvalidAssociation]: ../../lib/ActiveRecord/Config/InvalidAssociation.php
[Config\InvalidConfig]:     ../../lib/ActiveRecord/Config/InvalidConfig.php
[ConnectionNotDefined]:     ../../lib/ActiveRecord/ConnectionNotDefined.php
[ConnectionNotEstablished]: ../../lib/ActiveRecord/ConnectionNotEstablished.php
[DriverNotDefined]:         ../../lib/ActiveRecord/DriverNotDefined.php
[Schema\InvalidSchema]:     ../../lib/ActiveRecord/Schema/InvalidSchema.php
[RecordNotFound]:           ../../lib/ActiveRecord/RecordNotFound.php
[RecordNotValid]:           ../../lib/ActiveRecord/RecordNotValid.php
[RelationNotDefined]:       ../../lib/ActiveRecord/RelationNotDefined.php
[RelationNotFound]:         ../../lib/ActiveRecord/RelationNotFound.php
[RelationNotPreloadable]:   ../../lib/ActiveRecord/RelationNotPreloadable.php
[StatementNotValid]:         ../../lib/ActiveRecord/StatementNotValid.php
[UnableToSetFetchMode]:      ../../lib/ActiveRecord/UnableToSetFetchMode.php
[UniqueConstraintViolation]: ../../lib/ActiveRecord/UniqueConstraintViolation.php
