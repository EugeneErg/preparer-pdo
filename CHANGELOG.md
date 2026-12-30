# Changelog

## Unreleased

- eugeneerg/preparer 0.169: arrays and lists of rows inside a row, `['user' => ['id' => $users->id]]`, `$own->list([…])`; `chunks()` and `cursor()` keep them. Enums, dates and a list for `IN (:ids)` are given as values, `$db->fetchAll($query, ['ids' => [1, 2]])`. **Fixed** wrong rows: `(NOT a) IS NULL`, `ORDER BY name IS NULL`, `INTERSECT` and `EXCEPT` in MySQL.
- eugeneerg/preparer 0.162: times of day, `$shops->opens->less('10:00')`, `->plus(1, TimeUnit::Hour)`, `Sql::currentTime()`; who is connected, `Sql::currentUser()`; **changed**, a column of `time` is no more a text, `->toString()` makes it one.
- eugeneerg/preparer 0.144: some forty functions more. Of texts, `->splitPart('@', 2)`, `->split(',')`, `->encode(Encoding::Hex)`; of dates, `->toDateTime('d.m.Y')`, `Sql::makeDate()`, `->dateBin()`; of JSON, `->remove()`, `->keys()`, `Unnest::members()`; of numbers, `->widthBucket()`, `->gcd()`, `Sql::chr()`.
- eugeneerg/preparer 0.139: a merge at the end of a chain, `$rows->merge($stock, $on)->whenMatchedUpdate([…])`, `whenNotMatchedBySourceDelete()`, and its rows, `$merge->select([…])`; **changed**, each `when…()` returns another query.
- eugeneerg/preparer 0.138: what a row was before its change, `$orders->old()->total`; **changed**, the row not inserted is `$products->excluded()->stock`.
- eugeneerg/preparer 0.137: NULLs that are equal in a unique key, `->unique(nullsEqual: true)`.
- eugeneerg/preparer 0.136: the key of an upsert may be of expressions, `->onConflictUpdate([$users->email->lower()], […])`, and in MySQL it is compared, so another person's row is never changed; **changed**, `->onConflictDoNothing(['email'])` takes a list.
- eugeneerg/preparer 0.135: a tree that goes in a circle, `Recursive::of(…, cycle: ['id'])`, and its order, `$tree->depthFirst('name')`.
- eugeneerg/preparer 0.134: more aggregates, `regression()`, `anyValue()`, `count([$a, $b], distinct: true)`.
- eugeneerg/preparer 0.133: a sample of a table, `$orders->sample(10)`; **changed**, a column named `tablesample` is written in quotes.
- eugeneerg/preparer 0.132: whether JSON has another in it, `$o->data->contains(['vip' => true])`.
- eugeneerg/preparer 0.131: a key and an index of JSON may be counted, `$o->data->get($user->lang)`; **changed**, `->` in strings binds tighter than operators.
- eugeneerg/preparer 0.130: one table twice in a string, `{$users} a JOIN {$users} b`.
- eugeneerg/preparer 0.129: several tables by one statement, `$rows->update($orders, […])->update($users, […])`, `$rows->delete($orders, $users)`; `execute()` gives the rows of all of them.
- eugeneerg/preparer 0.128: members of JSON are set, `->merge(['client' => 'x'])`, `SET data.client = 'x'`; **changed**, an array in `merge()` goes inside.
- eugeneerg/preparer 0.127: **changed**, `$rows->insert($t, […])`, `$rows->update($t, […])`, `$rows->delete($t)` with no `set()`; `$insert->select([…])` instead of `returning()`.
- eugeneerg/preparer 0.126: members of described JSON by a dot in strings, `o.data.client`; `||` joins JSON.
- eugeneerg/preparer 0.124: `JSON_TABLE`; fixed, a condition lost in MySQL.
- eugeneerg/preparer 0.123: what JSON holds is described as columns are, `$o->data->client->name`.
- eugeneerg/preparer 0.122: `collate()`, more parts of a date, `LIMIT` by a parameter.
- eugeneerg/preparer 0.119: PHPStan reads the strings of SQL, rule `preparer.sql`.
- eugeneerg/preparer 0.118: a number may be given as text, `->greater('12345678901234567.02')`, and keeps all its digits.
- Fixed: a float bound to a parameter, `['total' => 1234567890123.45]`, was sent with 14 digits.
- eugeneerg/preparer 0.117: **changed**, rows are `Rows` and a query to run is `new SelectQuery([…], $rows)`; `chunks()` takes one.
- eugeneerg/preparer 0.116: **changed**, a list is never inside another query.
- eugeneerg/preparer 0.115: operations on bits.
- eugeneerg/preparer 0.114: `->in(...[])` of an empty list is FALSE, comments `/* … */` in strings.
- eugeneerg/preparer 0.113: time zones and dates as text.
- eugeneerg/preparer 0.112: **changed**, division by zero fails in MySQL too; quotients are exact there.
- eugeneerg/preparer 0.111: mathematics.
- eugeneerg/preparer 0.110: procedures called inside functions, triggers and other procedures.
- eugeneerg/preparer 0.109: procedures, `$db->fetchOne($pay(5, 100))` is the row of what one gives back.
- eugeneerg/preparer 0.108: `update()` and `delete()` of a query's rows. Older versions are no longer published.
- eugeneerg/preparer 0.107: a query to run is a `Selection`, `$q->select([…])`; `cursor()` and `chunks()` take it.

- eugeneerg/preparer 0.106: bytes are kept as they are.
- A text with a NUL byte is refused in PostgreSQL: PDO cut it there and said nothing.
- eugeneerg/preparer 0.103, 0.104 (triggers) and 0.105 (hashes and uuids).

## 0.1.0

- `Connection`, `RowMapper` and all that runs plans on PDO, out of eugeneerg/preparer (`EugeneErg\Preparer\Database` up to 0.101): the same methods, in `EugeneErg\PreparerPdo`. `$db->schema()` gives `EugeneErg\Preparer\Schema\SchemaReader`.
