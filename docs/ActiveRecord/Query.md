# Query interface

The query interface provides different ways to retrieve data from the database. Using the query
interface, you can find records using a variety of methods and conditions; specify the order,
fields, grouping, limit, or the tables to join; check the existence of particular records; perform
various calculations.

Queries start from a model, with `$model->query()` or `$model->where()`, or from a record class,
with `Article::query()` or `Article::where()`. Query methods return the query, so they can be
chained. Records are retrieved with the `records` or `record` properties, or by iterating over the
query, and rows with `all`, `one`, `pairs`, or `rc`. Casting a query to a string renders its SQL.

The examples use the records of [Getting started](../GettingStarted.md): two articles, the first
one by alice, online, with a comment by bob; the second one by bob, offline.



## Conditions

The `where()` method specifies the conditions used to filter the records. It represents the `WHERE`
part of the SQL statement. Conditions can either be specified as a string, with or without
arguments, or as an array.



### Conditions specified as a string

Adding a condition to a query can be as simple as `where('is_online = 1')`. Building your own
conditions as string can leave you vulnerable to SQL injection, for instance
`where('user_id = ' . $_GET['user'])` is not safe. Always use placeholders when you can't trust the
source of your inputs:

```php
<?php

namespace App;

$articles = Article::where('is_online = ?', true)->records;
$articles = Article::where('is_online = ? AND user_id = ?', true, 1)->records;
```

`and()` is an alias of `where()`, which reads better when you add conditions:

```php
<?php

namespace App;

$articles = Article::where('is_online = ?', true)->and('user_id = ?', 1)->records;
```



### Conditions specified as an array

Conditions can also be specified as arrays, where _key_ is a column and _value_ its value:

```php
<?php

namespace App;

$articles = Article::where([ 'is_online' => true, 'user_id' => 1 ])->records;
```

An array of values makes a subset condition:

```php
<?php

namespace App;

echo Article::where([ 'nid' => [ 1, 2, 3 ] ]);
// … WHERE (`nid` IN(1,2,3))
```

The values of a subset are quoted and written in the statement, they are not passed as arguments.
A [query can be used as a subset](#using-a-query-as-a-subquery) too.

Prefixing a column with an exclamation mark negates the condition:

```php
<?php

namespace App;

echo Article::where([ '!user_id' => 1 ]);
// … WHERE (`user_id` != ?)

echo Article::where([ '!nid' => [ 1, 2 ] ]);
// … WHERE (`nid` NOT IN(1,2))
```



## Ordering

The `order()` method retrieves records in a specific order:

```php
<?php

namespace App;

$articles = Article::query()->order('date')->records;
$articles = Article::query()->order('date DESC, title')->records;
```

A column prefixed with a minus sign is sorted in descending order, `order('-date, title')` is the
same as `order('date DESC, title')`.

On MySQL, records can also be ordered by the values of a column, using `FIELD()`:

<!-- doc-test: mysql -->
```php
<?php

namespace App;

$articles = Article::where([ 'nid' => [ 1, 2 ] ])->order('nid', [ 2, 1 ])->records;
```



## Grouping data

The `group()` method specifies the `GROUP BY` clause, and the `having()` method specifies the
`HAVING` clause, the conditions on the groups. `having()` takes conditions as `where()` does. The
following example counts the articles of the users who wrote at least one:

```php
<?php

namespace App;

$counts = Article::query()
    ->select('user_id, COUNT(nid)')
    ->group('user_id')
    ->having('COUNT(nid) > 0')
    ->pairs; // [ 1 => 1, 2 => 1 ]
```

On SQLite, an argument compared with an expression such as `COUNT(nid)` is compared as text, see
[Database engines](../Engines.md#queries).



## Skipping and taking rows

Use the `skip()` method to specify the number of rows to skip before fetching, and the `take()`
method to specify the number of rows to take:

```php
<?php

namespace App;

$articles = Article::query()->order('-date')->skip(10)->take(10)->records;
```

`take(null)` removes the limit, whereas `take(0)` takes no row: `records` is then empty.
`record`, `one()`, `rc` and `exists` still look at the first match, whatever `take()` says.



## Selecting specific fields

By default, only the fields of the queried record are selected, that is the fields of its table and
of its parents' tables (e.g. `SELECT article.*, node.*`), and records are instances of the
[ActiveRecord][] class defined by the model. The fields of joined tables are not selected, so they
can't overwrite the record's fields of the same name.

The following example finds the articles with a comment containing "Great". The records are
`Article` instances, and since the columns of `comments` aren't selected, `comment.user_id`
doesn't overwrite `Article::$user_id`:

```php
<?php

namespace App;

$articles = Article::query()
    ->join(record: Comment::class)
    ->where('comment.body LIKE ?', '%Great%')
    ->records;

echo $articles[0]->user->username; // alice
```

The `select()` method specifies the fields to select, in which case each row of the result set is
returned as an array, unless a fetch mode is defined. Because the `SELECT` string is used _as is_,
SQL expressions can be used. Use `select('*')` to get the fields of joined tables too.

```php
<?php

namespace App;

$rows = Article::query()->select('nid, title, UPPER(title) AS shout')->all;
// [ [ 'nid' => 1, 'title' => "Hello world", 'shout' => "HELLO WORLD" ], … ]
```



## Joining tables

The `join()` method specifies a `JOIN` clause. A record class, a subquery, or a raw string can be
used to specify the join. The method can be used multiple times to create multiple joins.



### Joining tables using a record class

The table of the model of the record class is joined, using the relations between the models:
the relations of the queried model to the joined model, or the relations of the joined model to
the queried model. The tables are joined `USING` the column when both models name it the same,
otherwise with an `ON` clause. `RelationNotFound` is thrown when no relation links the models, and
`AmbiguousRelation` when more than one does; provide `on` in that case. The following options are available:

- `mode`: The join mode. Default: `INNER`.
- `as`: The alias of the joined table. Default: The alias of the joined model.
- `on`: The column used to join the tables (`USING`), or an `ON` expression. Default: Resolved from the relations.

```php
<?php

namespace App;

echo Article::query()->join(record: Comment::class, mode: 'LEFT', as: 'c');
// … LEFT JOIN `comments` AS `c` USING(`nid`)

echo Article::query()->join(record: Comment::class, on: '`article`.`nid` = `comment`.`nid`');
// … INNER JOIN `comments` AS `comment` ON `article`.`nid` = `comment`.`nid`
```

The model is obtained from the model provider of the queried model.



### Joining tables using a subquery

A query can be joined as a subquery. The following options are available:

- `mode`: The join mode. Default: `INNER`.
- `as`: The alias of the subquery. Default: The alias of the model of the subquery.
- `on`: The column used to join the subquery, which must exist in both. Default: The primary key of
  the model of the subquery. Depending on the columns, the method uses `USING` or `ON`.

The following example orders the articles by their number of comments. The `LEFT` join mode keeps
the articles without comments:

```php
<?php

namespace App;

$comment_counts = Comment::query()
    ->select('nid, COUNT(id) AS comment_count')
    ->group('nid');

$rows = Article::query()
    ->join(query: $comment_counts, on: 'nid', mode: 'LEFT')
    ->select('title, comment_count')
    ->order('comment_count DESC')
    ->all;
```



### Joining tables using a raw string

Finally, a join can be specified using a raw string, which is included _as is_ in the statement.
The `{prefix}` placeholder is replaced with the table name prefix of the connection.

```php
<?php

namespace App;

$articles = Article::query()
    ->join(expression: 'INNER JOIN {prefix}users AS author ON author.id = article.user_id')
    ->where('author.username = ?', "alice")
    ->records;
```



## Retrieving data

The `find_one()` and `find_many()` methods of the [model](Model.md#finding-records) retrieve
records using their primary key. The following methods and properties retrieve the records matching a query.



### Retrieving data by iteration

Queries are traversable, it's the easiest way to retrieve the rows of a result set. The rows are
fetched in batches of 1000, use `batch_size()` to change the size of the batches. The iteration
stays within the limits of `skip()` and `take()`.

```php
<?php

namespace App;

foreach (Article::where([ 'is_online' => true ])->batch_size(100) as $article) {
    echo "$article->title\n";
}
```



### Retrieving records

The `records` property retrieves the matching records as a list, and the `record` property
retrieves the first one, or `null` if there is none. The `records()` and `record()` methods do the
same. Their types follow the record of the query, so that static analyzers know what you get.

```php
<?php

namespace App;

$articles = Article::where([ 'is_online' => true ])->records; // list<Article>
$latest = Article::query()->order('-date')->record;           // ?Article
```

They throw `LogicException` if `select()` or `mode()` was used, since the query might not produce
complete records. Use `all()` or `one()` then.



### Retrieving the complete result set

The `all` property retrieves the complete result set as an array, and the `all()` method does the
same with a specific fetch mode. Use them for rows, the result of `select()` or of a fetch mode;
`records` is preferred to retrieve records.

```php
<?php

namespace App;

$rows = Article::query()->select('nid, title')->all;
$rows = Article::where([ 'is_online' => true ])->order('-date')->all(\PDO::FETCH_ASSOC);
$titles = Article::query()->select('title')->all(\PDO::FETCH_COLUMN);
```



### Retrieving a single row

The `one` property retrieves the first row of the result set, or `false` if there is none, and the
`one()` method does the same with a specific fetch mode. Use them for rows; `record` is preferred
to retrieve a record. The number of rows to retrieve is automatically limited to 1.

```php
<?php

namespace App;

$row = Article::query()->select('nid, title')->order('-date')->one;
$row = Article::query()->order('-date')->one(\PDO::FETCH_ASSOC);
```



### Retrieving key/value pairs

The `pairs` property retrieves key/value pairs when selecting two columns, the first column is the
key and the second its value:

```php
<?php

namespace App;

$titles = Article::query()->select('nid, title')->pairs;
// [ 1 => "Hello world", 2 => "Work in progress" ]
```



### Retrieving the first column of the first row

The `rc` property retrieves the first column of the first row. The number of records to retrieve is
automatically limited to 1.

```php
<?php

namespace App;

$title = Article::query()->select('title')->order('-views')->rc; // Hello world
```



## Preloading relations

`includes()` names the relations to load on the fetched records, with one query per relation
instead of one query per record when the relation is read. It applies to `records` and `record`, to
iteration, once per batch, and to `all` when it fetches records. See
[Preloading relations](Relations.md#preloading-relations) for what can be preloaded.

```php
<?php

namespace App;

$comments = Comment::query()->includes('user')->records;
```



## Locking rows

`for_update()` locks the fetched rows until the transaction ends, with `SELECT … FOR UPDATE`, so
that other transactions can't change them between the read and the write.

```php
<?php

namespace App;

/* @var $connection \ICanBoogie\ActiveRecord\Connection */

$connection->transaction(function () {
    $article = Article::where([ 'nid' => 1 ])->for_update()->record;

    // ...
});
```

The query can only be executed in a transaction, otherwise it throws a `LogicException`. The
transaction of `begin_test_transaction()` doesn't count, so that a test fails when the code under
test forgets its own. SQLite has no row locks: the transaction is required there too, but nothing is
locked, so concurrency can only be tested with MySQL or PostgreSQL.

Lock first, then read. With MySQL's default isolation level, `REPEATABLE READ`, a locking read sees
the latest committed rows, but a plain read sees the snapshot taken by the first plain read of the
transaction. If anything was read before the lock, the following plain reads, including those of
`includes()` and relations, can miss what was committed in the meantime, even by the transaction you
waited for. A nested `transaction()` doesn't take a new snapshot.

Keep the following in mind:

- Joined rows are locked too, including those of the parent tables of the model. PostgreSQL also
  locks the rows that `skip()` passes over.
- The lock is not part of subqueries, and the queries of `includes()` don't lock.
- A query keeps locking once `for_update()` was called, including `exists` and iteration.
  Computations such as `count()` or `sum()` throw a `LogicException`.
- Locks are released when the transaction ends, not when a nested `transaction()` returns. Other
  writers wait for them, and transactions that lock rows in a different order can deadlock.



## Defining the fetch mode

The fetch mode is usually selected by the query interface, but the `mode()` method can specify it.
It accepts the same arguments as
[PDOStatement::setFetchMode](https://www.php.net/manual/en/pdostatement.setfetchmode.php).

```php
<?php

namespace App;

$rows = Article::query()->select('nid, title')->mode(\PDO::FETCH_NUM)->all;
// [ [ 1, "Hello world" ], [ 2, "Work in progress" ] ]
```



## Checking the existence of records

The `exists()` method checks the existence of records using their primary key. With multiple keys,
it returns `true` when all the records exist, `false` when none exist, and an array otherwise.

```php
<?php

namespace App;

var_dump(Article::query()->exists(1));            // true
var_dump(Article::query()->exists(1, 2));         // true
var_dump(Article::query()->exists([ 1, 2, 99 ])); // [ 1 => true, 2 => true, 99 => false ]
```

The `exists` property is `true` if at least one record matches the query:

```php
<?php

namespace App;

var_dump(Article::where([ 'user_id' => 1 ])->exists); // true
```



## Counting

The `count` property is the number of records matching a query:

```php
<?php

namespace App;

echo Article::query()->count;                         // 2
echo Article::where([ 'is_online' => true ])->count;  // 1
echo Article::query()->join(record: Comment::class)->count; // 1
```

It's the number of rows that the query returns: with `group()`, the number of groups, and with
`skip()` or `take()`, no more than what's left within these limits.

```php
<?php

namespace App;

echo Article::query()->group('user_id')->count;   // 2
echo Article::query()->skip(1)->take(10)->count; // 1
```

The `count_by_column()` method returns an array with the number of records for each value of a
column. The records without a value are counted under the empty string.

```php
<?php

namespace App;

$counts = Article::query()->count_by_column('user_id'); // [ 1 => 1, 2 => 1 ]
```

Passing a column to `count()` is deprecated.



## Calculations

The `average()`, `minimum()`, `maximum()` and `sum()` methods compute, for a column, its average
value, its minimum value, its maximum value, and its sum. They take the conditions of the query
into account.

- `average()` returns a `float`.
- `sum()` returns an `int` or a `float`, and `0` if no record has a value.
- `minimum()` and `maximum()` return the value as the database does, e.g. a `string` for a date.
- `average()`, `minimum()` and `maximum()` return `null` if no record has a value.

They compute a single value over all the matching records, so they throw `LogicException` if
`group()`, `skip()` or `take()` was used. To compute a value per group, use it in `select()`.

```php
<?php

namespace App;

echo Article::query()->sum('views');                                // 42
echo Article::query()->maximum('date');                             // 2026-10-11
echo Article::where([ 'is_online' => true ])->average('views');     // 42
```

The total of a `DECIMAL` column is converted to a `float` by `sum()`, which can lose precision, with
amounts of money for instance. For an exact total on MySQL and PostgreSQL, which return it as a
`string`, select it instead. SQLite computes decimals as floating point numbers either way.

<!-- doc-test: skip: the example records of the documentation have no decimal column -->
```php
<?php

namespace App;

$total = Product::query()->select('SUM(price)')->rc; // "1234567890123456.78"
```



## Some useful properties

The following properties might be helpful, especially when you use a query in another query:

- `conditions`: The conditions, as a list of strings.
- `conditions_args`: The arguments to the conditions.
- `joins`: The `JOIN` clauses, as a list of strings.
- `args`: All the arguments of the query: those of the joins, the conditions, and the `HAVING`
  clause.
- `model`: The model of the query.



## Using a query as a subquery

A query can be used as a subset in the conditions of another query. The following example finds
the articles commented by bob:

```php
<?php

namespace App;

$commented_by_bob = Comment::where([ 'user_id' => 2 ])->select('nid');

$articles = Article::where([ 'nid' => $commented_by_bob ])->records;

// Or, as a string, with its arguments.
$articles = Article::where("nid IN ($commented_by_bob)", $commented_by_bob->args)->records;
```



## Updating the records matching a query

The records matching a query can be updated with a single statement using the `update()` method:

```php
<?php

namespace App;

Comment::where([ 'user_id' => 2 ])->update([ 'user_id' => 1 ]);
```

The records aren't loaded: they aren't validated, and `save()` isn't called. Without conditions,
every record is updated. However, so that an array that is empty by mistake doesn't affect every
record, a `LogicException` is thrown when `where()` was called but filters nothing, as with
`where([])` or `where([ '!user_id' => [] ])`. An empty array next to a condition that filters is
accepted.

What an override of `save()` does doesn't happen either. If it maintains a column such as
`updated_at`, give its value to `update()`, e.g.
`->update([ 'user_id' => 1, 'updated_at' => DateTime::now() ])`.

Only the columns of the table of the queried model can be updated. For a model that extends another,
such as `Article`, which extends `Node`, the columns of the parent can't be updated, nor used in the
conditions. Conditions with arguments must use `?`, not named placeholders such as `:user_id`.

A `LogicException` is thrown for a column that isn't in the table, when there's no value, when the
conditions use named placeholders, and when `join()`, `group()`, `having()`, `order()`, `skip()`,
or `take()` was used, `take(0)` included.

`update()` returns the number of affected rows. MySQL only counts the rows whose values changed.
This makes an atomic claim possible: the update affects one row only for the caller that won.

```php
<?php

namespace App;

$count = Comment::where([ 'user_id' => 2 ])->update([ 'user_id' => 1 ]); // 1
```



## Deleting the records matching a query

The records matching a query can be deleted using the `delete()` method:

```php
<?php

namespace App;

$count = Comment::where([ 'user_id' => 2 ])->delete();
```

`delete()` returns the number of deleted rows.

The table is aliased, so a condition that names it must use the alias, or `{alias}`.

Without conditions, every record is deleted. As with `update()`, a `LogicException` is thrown when
`where()` was called but filters nothing.

A `LogicException` is thrown when `group()` or `having()` was used. It's also thrown for an
[inherited model](Relations.md#extending-another-record) when no table is passed to `delete()`,
since the rows of its parent tables would remain. Only MySQL can delete from several tables,
elsewhere delete such records one at a time, with their `delete()` method.

On MySQL, the number of records to delete can be limited with `take()`, and tables can be joined to
decide which records to delete. When tables are joined, the records are only deleted from the table
of the query, unless other tables are passed to `delete()`:

<!-- doc-test: mysql -->
```php
<?php

namespace App;

Comment::query()->order('-id')->take(10)->delete();

Comment::query()
    ->join(record: Article::class)
    ->where('article.user_id = ?', 1)
    ->delete();
```



[ActiveRecord]: ../../lib/ActiveRecord.php
