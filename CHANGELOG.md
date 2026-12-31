# Changelog

## Unreleased

### Security

A security audit found several ways for ordinary request data to change the SQL that is
run. They are closed below. **The first five change behaviour that existing code may rely
on; read them before upgrading.**

* **`where()` / `having()` no longer read `Array (operator => value)` by default.**
  `?token[<>]=x` reaches PHP as `array('<>' => 'x')`, so `where('token', $_GET['token'])`
  let a visitor replace `=` with any operator, or with arbitrary SQL. A string keyed array
  now throws. Use the third argument (`where('id', 50, '>=')`), or set
  `$db->allowOperatorInValue = true` to get the old form back for values you build
  yourself.
* **Comparison operators are checked against a fixed list**, wherever they come from
  (`where()`, `having()`, `joinWhere()`, or an array key with the option above). The
  AND / OR argument is validated as well.
* **`'DBNULL'` is an ordinary string.** It used to mean "no value was passed", so sending
  it as a value removed the comparison and left `WHERE column`. The marker is now an
  internal object. Omit the argument for raw conditions; wrappers that forwarded the old
  default should pass `MysqliDb::noValue()`.
* **A plain array is never SQL.** `func()`, `now()`, `inc()`, `dec()` and `not()` return a
  `MysqliDbExpression` object instead of `array('[F]' => ...)` and friends, and
  `insert()` / `update()` throw for any array value. A decoded JSON body could contain
  those marker arrays. Code that built them by hand must call the helpers.
* **`orderBy()` and `groupBy()` accept only column names as strings** (plus `RAND ()`).
  The old character filter was a mistyped range that removed nothing but `{|}~`, so a
  sort parameter could carry a subquery. Pass expressions as
  `$db->orderBy($db->func('LENGTH(name)'))`. Invalid input throws instead of being
  silently rewritten.
* An array value that would bind to nothing (`where('id', Array())`, or a list given to a
  condition without `?`) throws instead of producing `WHERE id`. `IN` needs at least one
  value and `BETWEEN` exactly two.
* Column names in `insert()`, `update()` and `onDuplicate()` (including its
  `$lastInsertId` argument) are quoted as identifiers with backticks doubled. The SQL for
  `inc()`, `dec()` and `not()` now quotes the column too (`` `n` = `n`+1 ``).
* `loadData()`, `loadXml()` and `lock()` quote their table names. The previous check
  rejected backticks but emitted the name unquoted. `lock()` refuses anything that is not
  `name` or `name [AS] alias`.
* A query that fails while it is being built is dropped as a whole, so its conditions
  cannot attach themselves to the next query on the same object.
* `dbObject` `$hidden` fields are left out of `toArray()`, `toJson()`, `json_encode()`,
  string casts and `JsonBuilder()` results. `dbObject` now implements `JsonSerializable`,
  so `json_encode($model)` returns the row rather than the object's public properties, and
  related models inside `toArray()` are converted to arrays as well.
* `dbObject` validation fails with "invalid value" for an array or foreign object in a
  plain column. Arrays used to skip validation.
* `dbObject::table()` only instantiates `dbObject` subclasses.
* `serialize()` leaves out mysqli handles and passwords; `var_dump()` / `print_r()` mask
  the password; the constructor's `$password` is a `#[SensitiveParameter]`. `copy()` still
  produces a working copy.
* The exception for a statement that cannot be prepared no longer includes the SQL text
  unless `$db->includeQueryInErrors` is set. The statement is available from
  `getLastQuery()`.
* `autoReconnect` no longer reconnects while a transaction or `LOCK TABLES` is open. It
  throws with code 2006, because carrying on would commit the rest of the transaction
  statement by statement on the new connection.
* `rawQuery()` prefixes every table of a comma separated list (`FROM a, b`), and throws
  if the query cannot be scanned instead of running it unprefixed.
* `getLastQuery()` escapes the values it writes into the statement.
* The default connection charset is `utf8mb4` (was `utf8`), and a charset the server
  refuses raises an exception.
* `examples/index.php` stores passwords with `password_hash()`, deletes through a POST
  form, and no longer puts the CSRF token in a URL.

### Performance

Changes that cut the number of statements sent to the server. Measured on MariaDB 10.11
with PHP 8.3; the gains are larger the further away the database is.

* **New `insertBulk($table, $rows, $dataKeys = null, $chunkSize = 500)`** inserts rows with
  multi-row `INSERT` statements and returns the number of rows inserted. 5,000 rows took
  about 665 ms with `insertMulti()` and 50 ms with `insertBulk()` on a local server.
  `insertMulti()` is unchanged and still returns every new id.
* **`dbObject::with()` loads a `hasMany` relation for the whole result in one query**
  (`WHERE key IN (...)`) instead of one query per row, for `get()` and `paginate()` in
  every return type. Reading the relation from the returned objects no longer queries
  again either. 500 parents went from 501 queries to 2.
* **`withTotalCount()` and `paginate()` use a separate `SELECT COUNT(*)`** instead of
  `SQL_CALC_FOUND_ROWS`, which is deprecated since MySQL 8.0.17 and stops the page query
  from ending at its `LIMIT`. About twice as fast on a 300,000 row table. The count query
  is skipped when the page comes back short or when there is no `LIMIT`. *Behaviour
  changes:* the generated SQL no longer contains `SQL_CALC_FOUND_ROWS` for plain queries
  (it is still used for `GROUP BY`, `HAVING` and `DISTINCT`, and can be requested with
  `setQueryOption()`); a full page of a small result costs one extra round trip; and the
  page and its total are two statements, so they can differ by concurrent writes unless
  run in a transaction.
* **`copy()` shares the database connection** instead of opening a new one on its first
  query. *Behaviour change:* a copy now takes part in the original's transaction and
  table locks (it used to run outside them and could not see uncommitted rows), and
  `disconnect()` on either object closes the connection for both.
* **New opt-in statement cache, `$db->statementCacheSize`** (default 0 = off). A query
  whose SQL text was seen before reuses its open prepared statement and skips the
  prepare, which about halves the time of a query repeated in a loop. Cached statements
  are re-prepared after a lost connection.
* **New `cursor($table, $numRows, $columns, $buffered = true)`** (and
  `dbObject::cursor()`) returns a generator that yields rows one at a time. 300,000 rows
  peaked at 194 MB with `get()`, 45 MB with a buffered cursor and 2 MB unbuffered.
* `_executeStatement()` takes its statement by reference, so that it can swap in a fresh
  one when a cached statement's connection has died. Subclasses that override it need
  the `&`.

### Correctness

A correctness pass over `MysqliDb` and `dbObject`, plus a real test suite.

### Behaviour changes worth knowing about

These are fixes, but they change what existing code sees. Read them before upgrading.

* **`rawQuery()` prefixing is much more conservative.** It no longer rewrites table names
  inside string literals, quoted identifiers or comments, no longer treats
  `ON DUPLICATE KEY UPDATE` as an `UPDATE` statement, no longer prefixes schema qualified
  names (`otherdb.users`), and no longer double-prefixes a name that already starts with
  the prefix. It also stops stripping newlines, which previously merged `--` comments into
  the following line. With no prefix configured it is now a complete no-op.
* **`delete()` throws on failure and returns `true` on success.** It previously returned
  `affected_rows >= 0` and reported a stale error message. Use `$db->count` for the number
  of rows removed.
* **`getLastError()` / `getLastErrno()` are cleared when a new query starts.** Code that
  read them after an unrelated later query will now see an empty error instead of the old
  one.
* **`orHaving()` signature now matches `having()`**: `orHaving($prop, $value, $operator = '=')`. Calls that relied on the old `null` defaults produced invalid SQL and
  could not have been working.
* **`setLockMethod()` rejects anything other than `READ`/`WRITE`.** It previously accepted
  every non-empty string because of a `case "READ" || "WRITE":` bug.
* **`_determineType()` throws for unsupported types** instead of silently returning an
  empty type, which used to desynchronise the bind type string from the value count.
* **`dbObject::__call()` returns real values.** Forwarded `MysqliDb` methods that produce a
  value (`getLastError()`, `getLastQuery()`, ...) now return it; chainable builder methods
  still return the model.
* **`dbObject::table()` validates its argument** and throws for names that are not valid
  PHP identifiers.
* **`dbObject::with()` throws** for an unknown relation instead of calling `die()`.
* `_dynamicBindResults()` lost its `mysqli_stmt` type hint so the builder can be unit
  tested; it is a `protected` method, and subclasses that override it are unaffected.

### Fixed

* mysqli has thrown `mysqli_sql_exception` by default since PHP 8.1, which bypassed every
  error check in the class: connection errors, the "which query failed" exception in
  `_prepareQuery()`, and the whole `autoReconnect` feature were unreachable. All mysqli
  calls now handle both the exception and the legacy `false` return.
* `delete()` interpolated `$this->_stmtError` into its failure message before assigning it,
  and skipped `reset()` when throwing, leaking the failed query's `WHERE` clause into the
  next query on the same instance.
* `where('id', Array('>=' => 50))` and the other operator-as-key forms bound their value
  but emitted no operator or placeholder. (The form is now opt-in, see Security above.)
* A subquery used with `IN` was wrapped in a second pair of parentheses, making MySQL
  evaluate it as a scalar subquery and fail with "Subquery returns more than 1 row" as soon
  as it matched more than one row. `EXISTS` had the same problem plus a stray trailing
  alias.
* `conditionToSql()` emitted `NULL` comparisons without a leading space, producing
  `columnIS NULL` for `joinWhere()` conditions.
* Prepared statements were never closed on `insert()`, `update()`, `delete()` or non-SELECT
  `rawQuery()` paths, exhausting `max_prepared_stmt_count` on long-running scripts.
* `copy()` serialised the object while it still held mysqli handles and threw
  "Serialization of 'mysqli' is not allowed" on any connected instance.
* `_buildInsertQuery()` used `'/^[INSERT|REPLACE]/'`, a character class rather than an
  alternation, so it matched any query beginning with one of those letters.
* `replacePlaceHolders()` stopped at a placeholder sitting at offset 0 and read past the
  end of the value array when a query held more `?` than bound values.
* `_traceGetCaller()` dereferenced `false` once the backtrace was exhausted and assumed
  every frame has a `file` key.
* `paginate()` divided by `pageLimit` without checking it, and accepted page numbers below 1.
* `insertMulti()` let `array_combine()` raise an uncaught `ValueError` on a column/value
  count mismatch, leaving the transaction open. It now reports the offending row and rolls
  back.
* `startTransaction()` registered a new shutdown handler on every call.
* `_buildDataPairs()` read missing columns blindly, producing an "undefined array key"
  warning instead of a usable error.
* `lock()` derived comma placement from the array key, producing invalid SQL for any array
  not sequentially indexed from zero.
* `escape()` used a truthiness test, returning `"0"` unescaped, and passed non-strings to
  `real_escape_string()` (deprecated since PHP 8.1).
* `SELECT FOUND_ROWS()` result sets were never freed.
* `dbObject::prepareData()` called `count()` on a null `$data`, a `TypeError` in PHP 8, so
  inserting a model with no properties set was a fatal error.
* `dbObject::validate()` returned `!count($errors) > 0`, which only worked by accident of
  operator precedence, and called `strlen(null)` (deprecated since PHP 8.1).
* `dbObject::processArrays()` decoded json/array columns without checking they were
  present, warning whenever a query selected a subset of fields.
* `dbObject::toArray()` and the `get()`/`paginate()` loops left dangling references behind.
* Model properties (`$dbFields`, `$relations`, `$hidden`, `$timestamps`, `$jsonFields`,
  `$arrayFields`) are now declared on the base class, so `isset`/`empty` checks no longer
  route through `__get()`.
* `dbObject` now throws a clear exception when no `MysqliDb` instance exists yet, instead
  of failing later on a null.

### Security

* `orderBy()` inlined a caller-supplied `REGEXP` pattern without escaping it.
* `loadData()` and `loadXml()` interpolated the filename and every delimiter setting into
  an unprepared statement without escaping.
* The constructor expanded a settings array with variable variables, letting an arbitrary
  key overwrite unrelated local state. It now reads a fixed set of keys.
* `_buildPair()` called `getSubQuery()` on any object handed to it; it now requires a
  `MysqliDb` instance and reports a clear error otherwise.
* The demo app moved to `examples/index.php` and now escapes all output, uses a CSRF
  token, and dispatches only to an allowlist of actions.

### Added

* PHPUnit suite: `tests/unit` (163 tests, no database required) and `tests/integration`
  (29 tests, skipped unless `DB_HOST`/`DB_NAME` are set).
* `composer test`, `composer test-unit`, `composer test-integration`.
* `tests/unit/Php86CompatibilityTest.php`, covering the constructs PHP deprecated between
  8.4 and 8.6. The suite runs with `failOnDeprecation="true"`, so a reintroduced
  deprecation fails the build.
* The unit stubs can now serve a result set (`FakeStatement::$resultRows` and
  `FakeResultMetadata`), so the row-mapping code is reachable without a database.

### PHP 8.6 compatibility

* **`ping()` no longer calls `mysqli::ping()`**, which PHP deprecated in 8.4 after the
  reconnect feature it existed for was dropped in 8.2. It now probes the connection with
  a `DO 1` round trip. The signature and return value are unchanged: a connection that
  cannot be established still throws, and one that is established but unusable returns
  `false`. Code that counts queries against the server will see this extra statement.
* **`map()` no longer uses a NULL column value as an array offset**, deprecated in PHP
  8.5. PHP has always folded a null key to `''`, so such a row still lands under the empty
  string key; only the deprecation notice is gone. A mapped column that is missing from
  the result set still warns, as before.
* `join()` and `orderBy()` cast their optional string argument before `trim()`, so passing
  `null` no longer triggers the PHP 8.1 null-to-internal-argument deprecation. This
  matches what `setLockMethod()` already did.
* `tests/legacy/dataimport/test.import.php` no longer references `E_STRICT`, deprecated in
  PHP 8.4 and already covered by `E_ALL`.
* The unit tests dropped their `ReflectionMethod::setAccessible()` /
  `ReflectionProperty::setAccessible()` calls, deprecated in PHP 8.5. They have had no
  effect since PHP 8.1, which is well below this package's floor.

Verified against PHP 8.5.4: the full suite runs with no deprecations and no failures.
PHP 8.6 was not available to run here, so the 8.6-specific items above were checked
against the `UPGRADING` file on the php-src `PHP-8.6` branch rather than executed.

### Changed

* Composer autoloading switched from `files` to `classmap`, so the classes load on demand
  rather than on every request. `ext-mysqli` is now a declared requirement.
* Removed the unused `_buildJoinOld()`, the dead PHP 5.3 check in `refValues()`, the
  unreachable `blob` case in `_determineType()`, and several unreachable `return`
  statements after `throw`.
* `_buildCondition()` now delegates to `conditionToSql()`; the two were near-identical
  copies that had already drifted apart.
* The original standalone test scripts moved to `tests/legacy/` and had their hardcoded
  paths fixed. They are excluded from Composer dist archives along with `examples/`.
