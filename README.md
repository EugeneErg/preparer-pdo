# eugeneerg/preparer-pdo

Runs the queries of [eugeneerg/preparer](https://github.com/EugeneErg/Preparer) on PDO: PostgreSQL and MySQL 8.0, nested transactions, cursors, rows with PHP types.

```bash
composer require eugeneerg/preparer-pdo
```

PHP 8.2+, `pdo_pgsql` or `pdo_mysql`.

```php
use EugeneErg\Preparer\Sql;
use EugeneErg\PreparerPdo\Connection;

$db = new Connection($pdo);   // which database and which version is asked of the connection

$rows  = $db->fetchAll(Sql::select('SELECT id, name FROM users WHERE status = :status'), ['status' => 'active']);
$row   = $db->fetchOne($query);      // the first row, or null
$name  = $db->fetchValue($query);    // its first column
$count = $db->execute($update);      // how many rows are changed
$users = $db->schema()->table('users');   // the table as the database has it
```

Values for `:name` are numbers, texts, dates, enums, and lists for `IN (:ids)`.

The same types come from both databases: integer → `int`, numeric → `string` (no float rounding), boolean → `bool`, date and time → `DateTimeImmutable`, interval → `DateInterval`.

What a database cannot do by one query is done by several, in one transaction: `RETURNING` and `MERGE` in MySQL. What to send is said by the core, [as plans](https://github.com/EugeneErg/Preparer/blob/master/docs/plan.md); this package sends it and holds the transactions. For another driver, write your own runner instead of it.

## Transactions

```php
$db->transaction(function (Connection $db) use ($debit, $log) {
    $db->execute($debit);
    $db->transaction(fn (Connection $db) => $db->execute($log));   // a nested one is a savepoint
}, IsolationLevel::Serializable, attempts: 3);
```

- It is committed when the function returns, and rolled back when it throws; the exception goes on.
- A nested transaction is a savepoint: its failure undoes only its own changes.
- `attempts`: after a deadlock or a serialization failure (SQLSTATE 40001, 40P01) the whole transaction is run again, up to so many times. Of the outermost one only: when the database aborts a transaction, a savepoint in it has nothing to return to.
- A deadlock in MySQL undoes the whole transaction, not the last savepoint. If the exception is caught on the way, the next query of that transaction is an error: otherwise it would be saved alone, without what was before it.
- The isolation level and `readOnly` are of the outermost transaction.
- `begin()`, `commit()`, `rollBack()` do the same by hand.
- MySQL commits an open transaction at any DDL. So DDL inside one is refused; `$db->isTransactional($statement)` tells beforehand, `$db->isAtomic($statement)` — whether after an error nothing of it is left, so it can be run again.
- A [variable of the connection](https://github.com/EugeneErg/Preparer/blob/master/docs/routines.md), `$db->execute($user->set(5))`, lives as long as the connection. Set it before a transaction: undone, PostgreSQL gives its old value back and MySQL does not.

## Many rows

`fetchAll()` holds the whole result in memory. There are two ways not to, and they mean different things:

```php
foreach ($db->cursor($query, batch: 1000) as $row) { … }                 // one snapshot of the database
foreach ($db->chunks($query, by: $users->id, size: 1000) as $row) { … }  // portions by a key
```

| | `cursor()` | `chunks()` |
|---|---|---|
| Sees | the rows as they were at the start | each portion as it is when read: rows changed in between may come or go |
| Connection | busy until the loop is over or left: another query through it is an error | free between portions, no long transaction |
| Takes | any SELECT | a unique NOT NULL column of a described table |
| PostgreSQL | `DECLARE … CURSOR`, `FETCH` in a transaction | `WHERE key > … ORDER BY key LIMIT n` |
| MySQL | an unbuffered result | the same |

## Why a query is slow

```php
echo $db->explain($query);                  // how the database is going to do it, in its own words
echo $db->explain($query, analyze: true);   // run it and say the time; a change is made then
```

## One at a time

```php
$report = new NamedLock('report');

$db->withLock($report, fn (Connection $db) => $db->transaction($work));            // waits as long as it takes
$db->withLock($report, $work, wait: 5);                                            // 5 seconds, then LockNotTaken; 0 — does not wait
```

The lock is given back when the function returns or throws, and by itself when the connection is lost. Transactions go inside: a lock given back before `COMMIT` would let the next one in too early, so `withLock()` inside a transaction is an error.

To keep others from writing into a table: `$db->execute(new LockTable($orders))` in a transaction ([more](https://github.com/EugeneErg/Preparer/blob/master/docs/locks.md)).

## Messages

PostgreSQL only. A worker is woken at once instead of asking a table every second:

```php
foreach ($db->listen('orders.new', wait: 30) as $message) {   // after 30 quiet seconds the loop is over; without wait — never
    take($message->text);
}

$db->execute(new Notify('orders.new', '5'));                  // in another process
```

- It listens from the call on, and stops when the loop is over or left. Several channels: `listen(['a', 'b'])`, `$message->channel`.
- A message no one listens to is lost. Keep what matters in a table, look there first, then wait for messages.
- The connection may run queries inside the loop.

## Rows as objects

```php
$db = new Connection($pdo, mapper: $mapper);          // a RowMapper
$orders = $db->fetchAll($query, class: Order::class);  // list<Order>
```

`RowMapper` is one method, `map(array $row, string $class): object`.

## Errors

What the database refuses is `EugeneErg\Preparer\Exception\QueryException`: the SQL, its parameters and `sqlState()`. Values made with `Sql::secret()` are shown as `'***'`.

## Development

```bash
composer install
PREPARER_PG_DSN="pgsql:host=localhost;dbname=test;user=test;password=test" \
PREPARER_MYSQL_DSN="mysql:host=localhost;dbname=preparer_test;user=test;password=test" \
vendor/bin/phpunit
```
