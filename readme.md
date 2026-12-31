MysqliDb -- Simple MySQLi wrapper and object mapper with prepared statements
<hr>

### Table of Contents

**[Initialization](#initialization)**  
**[Objects mapping](#objects-mapping)**  
**[Insert Query](#insert-query)**  
**[Update Query](#update-query)**  
**[Select Query](#select-query)**  
**[Delete Query](#delete-query)**  
**[Insert Data](#insert-data)**  
**[Insert XML](#insert-xml)**  
**[Pagination](#pagination)**  
**[Running raw SQL queries](#running-raw-sql-queries)**  
**[Query Keywords](#query-keywords)**  
**[Where Conditions](#where--having-methods)**  
**[Order Conditions](#ordering-method)**  
**[Group Conditions](#grouping-method)**  
**[Properties Sharing](#properties-sharing)**  
**[Joining Tables](#join-method)**  
**[Subqueries](#subqueries)**  
**[EXISTS / NOT EXISTS condition](#exists--not-exists-condition)**  
**[Has method](#has-method)**  
**[Helper Methods](#helper-methods)**  
**[Transaction Helpers](#transaction-helpers)**  
**[Error Helpers](#error-helpers)**  
**[Table Locking](#table-locking)**  
**[Performance](#performance)**  
**[Requirements](#requirements)**  
**[Running the tests](#running-the-tests)**  

### Requirements
* PHP 8.3 or newer, up to and including PHP 8.6
* The `mysqli` extension

Since PHP 8.1, mysqli reports errors by throwing `mysqli_sql_exception` rather than
returning `false`. This library handles both modes internally and always surfaces
failures as its own `Exception`, so you do not need to call `mysqli_report()` yourself.

The code is free of the features PHP deprecated through 8.6. The suite runs with
`failOnDeprecation="true"`, so a runtime deprecation reached from `MysqliDb.php` or
`dbObject.php` fails the build. Compile-time deprecations are not caught that way, since
they fire while the class is being autoloaded rather than inside a test; `php -l` and a
run under the newest PHP available are still worth doing before a release.

Note that `ping()` no longer calls `mysqli::ping()`, deprecated in PHP 8.4; see the entry
in `CHANGELOG.md`.

### Installation
To utilize this class, first import MysqliDb.php into your project, and require it.

```php
require_once ('MysqliDb.php');
```

### Installation with composer
It is also possible to install library via composer
```
composer require premento/mysqli-database-class
```

### Initialization
Simple initialization with utf8mb4 charset set by default:
```php
$db = new MysqliDb ('host', 'username', 'password', 'databaseName');
```

Advanced initialization:
```php
$db = new MysqliDb (Array (
                'host' => 'host',
                'username' => 'username', 
                'password' => 'password',
                'db'=> 'databaseName',
                'port' => 3306,
                'prefix' => 'my_',
                'charset' => 'utf8mb4'));
```
table prefix, port and database charset params are optional.
If no charset should be set charset, set it to null. A charset the server refuses is
reported as an exception instead of leaving the connection on the server default.

Also it is possible to reuse already connected mysqli object:
```php
$mysqli = new mysqli ('host', 'username', 'password', 'databaseName');
$db = new MysqliDb ($mysqli);
```

If no table prefix were set during object creation its possible to set it later with a separate call:
```php
$db->setPrefix ('my_');
```

If connection to mysql will be dropped Mysqlidb will try to automatically reconnect to the database once. 
To disable this behavoir use
```php
$db->autoReconnect = false;
```

If you need to get already created mysqliDb object from another class or function use
```php
    function init () {
        // db staying private here
        $db = new MysqliDb ('host', 'username', 'password', 'databaseName');
    }
    ...
    function myfunc () {
        // obtain db object created in init  ()
        $db = MysqliDb::getInstance();
        ...
    }
```

### Multiple database connection
If you need to connect to multiple databases use following method:
```php
$db->addConnection('slave', Array (
                'host' => 'host',
                'username' => 'username',
                'password' => 'password',
                'db'=> 'databaseName',
                'port' => 3306,
                'prefix' => 'my_',
                'charset' => 'utf8')
);
```
To select database use connection() method
```php
$users = $db->connection('slave')->get('users');
```

### Objects mapping
dbObject.php is an object mapping library built on top of mysqliDb to provide model representation functionality.
See <a href='dbObject.md'>dbObject manual for more information</a>

### Insert Query
Simple example
```php
$data = Array ("login" => "admin",
               "firstName" => "John",
               "lastName" => 'Doe'
);
$id = $db->insert ('users', $data);
if($id)
    echo 'user was created. Id=' . $id;
```

Insert with functions use
```php
$data = Array (
	'login' => 'admin',
    'active' => true,
	'firstName' => 'John',
	'lastName' => 'Doe',
	'password' => $db->func('SHA1(?)',Array ("secretpassword+salt")),
	// password = SHA1('secretpassword+salt')
	'createdAt' => $db->now(),
	// createdAt = NOW()
	'expires' => $db->now('+1Y')
	// expires = NOW() + interval 1 year
	// Supported intervals [s]econd, [m]inute, [h]hour, [d]day, [M]onth, [Y]ear
);

$id = $db->insert ('users', $data);
if ($id)
    echo 'user was created. Id=' . $id;
else
    echo 'insert failed: ' . $db->getLastError();
```

Insert with on duplicate key update
```php
$data = Array ("login" => "admin",
               "firstName" => "John",
               "lastName" => 'Doe',
               "createdAt" => $db->now(),
               "updatedAt" => $db->now(),
);
$updateColumns = Array ("updatedAt");
$lastInsertId = "id";
$db->onDuplicate($updateColumns, $lastInsertId);
$id = $db->insert ('users', $data);
```

Insert multiple datasets at once
```php
$data = Array(
    Array ("login" => "admin",
        "firstName" => "John",
        "lastName" => 'Doe'
    ),
    Array ("login" => "other",
        "firstName" => "Another",
        "lastName" => 'User',
        "password" => "very_cool_hash"
    )
);
$ids = $db->insertMulti('users', $data);
if(!$ids) {
    echo 'insert failed: ' . $db->getLastError();
} else {
    echo 'new users inserted with following id\'s: ' . implode(', ', $ids);
}
```

If all datasets only have the same keys, it can be simplified
```php
$data = Array(
    Array ("admin", "John", "Doe"),
    Array ("other", "Another", "User")
);
$keys = Array("login", "firstName", "lastName");

$ids = $db->insertMulti('users', $data, $keys);
if(!$ids) {
    echo 'insert failed: ' . $db->getLastError();
} else {
    echo 'new users inserted with following id\'s: ' . implode(', ', $ids);
}
```

#### Bulk insert
`insertMulti()` sends one INSERT per row so that it can return every new id. When you do
not need the ids, `insertBulk()` packs the rows into multi-row statements
(`INSERT ... VALUES (...), (...), ...`), which is many times faster for imports, above all
when the database is on another machine. It takes the same two input shapes and returns
the number of rows inserted, or `false` when a statement failed:

```php
$inserted = $db->insertBulk('users', $data);            // rows as column => value arrays
$inserted = $db->insertBulk('users', $data, $keys);     // rows as plain lists
$inserted = $db->insertBulk('users', $data, null, 1000); // at most 1000 rows per statement (default 500)

if ($inserted === false)
    echo 'insert failed: ' . $db->getLastError();
```

* Every row must have the same columns as the first one.
* Values follow the rules of `insert()`: they are bound, and `$db->now()` / `$db->func()`
  are allowed.
* Query options apply to every statement, e.g. `$db->setQueryOption('IGNORE')->insertBulk(...)`.
* `onDuplicate()` is not supported; use `insert()` or `insertMulti()` for upserts.
* When the rows need more than one statement they run in a transaction (unless one is
  already open), so a failure leaves nothing behind.
* `getLastQuery()` shows the last statement with its `?` placeholders, and `getInsertId()`
  gives the id of that statement's first row.

### Replace Query
<a href='https://dev.mysql.com/doc/refman/5.0/en/replace.html'>Replace()</a> method implements same API as insert();

### Update Query
```php
$data = Array (
	'firstName' => 'Bobby',
	'lastName' => 'Tables',
	'editCount' => $db->inc(2),
	// editCount = editCount + 2;
	'active' => $db->not()
	// active = !active;
);
$db->where ('id', 1);
if ($db->update ('users', $data))
    echo $db->count . ' records were updated';
else
    echo 'update failed: ' . $db->getLastError();
```

`update()` also support limit parameter:
```php
$db->update ('users', $data, 10);
// Gives: UPDATE users SET ... LIMIT 10
```

### Select Query
After any select/get function calls amount or returned rows is stored in $count variable
```php
$users = $db->get('users'); //contains an Array of all users 
$users = $db->get('users', 10); //contains an Array 10 users
```

or select with custom columns set. Functions also could be used

```php
$cols = Array ("id", "name", "email");
$users = $db->get ("users", null, $cols);
if ($db->count > 0)
    foreach ($users as $user) { 
        print_r ($user);
    }
```

or select just one row

```php
$db->where ("id", 1);
$user = $db->getOne ("users");
echo $user['id'];

$stats = $db->getOne ("users", "sum(id), count(*) as cnt");
echo "total ".$stats['cnt']. "users found";
```

or select one column value or function result

```php
$count = $db->getValue ("users", "count(*)");
echo "{$count} users found";
```

select one column value or function result from multiple rows:
```php
$logins = $db->getValue ("users", "login", null);
// select login from users
$logins = $db->getValue ("users", "login", 5);
// select login from users limit 5
foreach ($logins as $login)
    echo $login;
```

### Insert Data
You can also load .CSV or .XML data into a specific table.
To insert .csv data, use the following syntax:
```php
$path_to_file = "/home/john/file.csv";
$db->loadData("users", $path_to_file);
```
This will load a .csv file called **file.csv** in the folder **/home/john/** (john's home directory.)
You can also attach an optional array of options.
Valid options are:

```php
Array(
	"fieldChar" => ';', 	// Char which separates the data
	"lineChar" => '\r\n', 	// Char which separates the lines
	"linesToIgnore" => 1	// Amount of lines to ignore at the beginning of the import
);
```

Attach them using
```php
$options = Array("fieldChar" => ';', "lineChar" => '\r\n', "linesToIgnore" => 1);
$db->loadData("users", "/home/john/file.csv", $options);
// LOAD DATA ...
```

You can specify to **use LOCAL DATA** instead of **DATA**:
```php
$options = Array("fieldChar" => ';', "lineChar" => '\r\n', "linesToIgnore" => 1, "loadDataLocal" => true);
$db->loadData("users", "/home/john/file.csv", $options);
// LOAD DATA LOCAL ...
```

### Insert XML
To load XML data into a table, you can use the method **loadXML**.
The syntax is smillar to the loadData syntax.
```php
$path_to_file = "/home/john/file.xml";
$db->loadXML("users", $path_to_file);
```

You can also add optional parameters.
Valid parameters:
```php
Array(
	"linesToIgnore" => 0,		// Amount of lines / rows to ignore at the beginning of the import
	"rowTag"	=> "<user>"	// The tag which marks the beginning of an entry
)
```

Usage:
```php
$options = Array("linesToIgnore" => 0, "rowTag"	=> "<user>"):
$path_to_file = "/home/john/file.xml";
$db->loadXML("users", $path_to_file, $options);
```

### Pagination
Use paginate() instead of get() to fetch paginated result
```php
$page = 1;
// set page limit to 2 results per page. 20 by default
$db->pageLimit = 2;
$products = $db->arraybuilder()->paginate("products", $page);
echo "showing $page out of " . $db->totalPages;

```
`paginate()` gets the total through `withTotalCount()`, described under
[Where / Having Methods](#where--having-methods).

### Result transformation / map
Instead of getting an pure array of results its possible to get result in an associative array with a needed key. If only 2 fields to fetch will be set in get(),
method will return result in array($k => $v) and array ($k => array ($v, $v)) in rest of the cases.

```php
$user = $db->map ('login')->ObjectBuilder()->getOne ('users', 'login, id');
Array
(
    [user1] => 1
)

$user = $db->map ('login')->ObjectBuilder()->getOne ('users', 'id,login,createdAt');
Array
(
    [user1] => stdClass Object
        (
            [id] => 1
            [login] => user1
            [createdAt] => 2015-10-22 22:27:53
        )

)
```

### Defining a return type
MysqliDb can return result in 3 different formats: Array of Array, Array of Objects and a Json string. To select a return type use ArrayBuilder(), ObjectBuilder() and JsonBuilder() methods. Note that ArrayBuilder() is a default return type
```php
// Array return type
$u= $db->getOne("users");
echo $u['login'];
// Object return type
$u = $db->ObjectBuilder()->getOne("users");
echo $u->login;
// Json return type
$json = $db->JsonBuilder()->getOne("users");
```

### Running raw SQL queries
```php
$users = $db->rawQuery('SELECT * from users where id >= ?', Array (10));
foreach ($users as $user) {
    print_r ($user);
}
```

#### Table prefixes in raw queries
When a table prefix is configured, `rawQuery()` adds it to the table names that follow
`FROM`, `INTO`, `UPDATE`, `JOIN` and `DESCRIBE`. The query is scanned rather than
search/replaced, so the following are left untouched:

* string literals, quoted identifiers, and `--`, `#` and `/* */` comments;
* `ON DUPLICATE KEY UPDATE`, which is not an UPDATE statement;
* schema qualified names such as `otherdb.users`, where the schema is already explicit;
* names that already begin with the prefix, so a query written with the prefix in it is
  not prefixed twice.

Every table of a comma separated list (`FROM users u, orders o`) gets the prefix.

The prefix is a naming convenience, not an access boundary: it is one static value shared
by every `MysqliDb` instance, and schema qualified names bypass it by design. Do not rely
on it to keep tenants apart.

```php
$db->setPrefix ('my_');
$db->rawQuery ("SELECT * FROM users WHERE note = 'update me'");
// SELECT * FROM `my_users` WHERE note = 'update me'

// Already prefixed, left alone:
$db->rawQuery ('SELECT * FROM my_users');
```

With no prefix configured, `rawQuery()` passes the query through unchanged.
To avoid long if checks there are couple helper functions to work with raw query select results:

Get 1 row of results:
```php
$user = $db->rawQueryOne('SELECT * from users where id=?', Array(10));
echo $user['login'];
// Object return type
$user = $db->ObjectBuilder()->rawQueryOne('SELECT * from users where id=?', Array(10));
echo $user->login;
```
Get 1 column value as a string:
```php
$password = $db->rawQueryValue('SELECT password from users where id=? limit 1', Array(10));
echo "Password is {$password}";
NOTE: for a rawQueryValue() to return string instead of an array 'limit 1' should be added to the end of the query.
```
Get 1 column value from multiple rows:
```php
$logins = $db->rawQueryValue('SELECT login from users limit 10');
foreach ($logins as $login)
    echo $login;
```

More advanced examples:
```php
$params = Array(1, 'admin');
$users = $db->rawQuery("SELECT id, firstName, lastName FROM users WHERE id = ? AND login = ?", $params);
print_r($users); // contains Array of returned rows

// will handle any SQL query
$params = Array(10, 1, 10, 11, 2, 10);
$q = "(
    SELECT a FROM t1
        WHERE a = ? AND B = ?
        ORDER BY a LIMIT ?
) UNION (
    SELECT a FROM t2 
        WHERE a = ? AND B = ?
        ORDER BY a LIMIT ?
)";
$results = $db->rawQuery ($q, $params);
print_r ($results); // contains Array of returned rows
```

### Where / Having Methods
`where()`, `orWhere()`, `having()` and `orHaving()` methods allows you to specify where and having conditions of the query. All conditions supported by where() are supported by having() as well.

WARNING: In order to use column to column comparisons only raw where conditions should be used as column name or functions cannot be passed as a bind variable.

Regular == operator with variables:
```php
$db->where ('id', 1);
$db->where ('login', 'admin');
$results = $db->get ('users');
// Gives: SELECT * FROM users WHERE id=1 AND login='admin';

// Or you can also use Chain Loaders for above query
$results = $db->where ('id', 1)
                ->where ('login', 'admin')
                ->get('users');
```

```php
$db->where ('id', 1);
$db->having ('login', 'admin');
$results = $db->get ('users');
// Gives: SELECT * FROM users WHERE id=1 HAVING login='admin';
```


Regular == operator with column to column comparison:
```php
// WRONG
$db->where ('lastLogin', 'createdAt');
// CORRECT
$db->where ('lastLogin = createdAt');
$results = $db->get ('users');
// Gives: SELECT * FROM users WHERE lastLogin = createdAt;
```

```php
$db->where ('id', 50, ">=");
$results = $db->get ('users');
// Gives: SELECT * FROM users WHERE id >= 50;
```

The operator has to be one of `=`, `!=`, `<>`, `<`, `<=`, `>`, `>=`, `<=>`, `LIKE`,
`NOT LIKE`, `REGEXP`, `NOT REGEXP`, `RLIKE`, `SOUNDS LIKE`, `IN`, `NOT IN`, `BETWEEN`,
`NOT BETWEEN`, `EXISTS`, `NOT EXISTS`, `IS`, `IS NOT`, `&`, `|`, `^`, or a comparison
followed by `ANY` / `ALL` / `SOME`. Anything else throws.

BETWEEN / NOT BETWEEN:
```php
$db->where('id', Array (4, 20), 'BETWEEN');

$results = $db->get('users');
// Gives: SELECT * FROM users WHERE id BETWEEN 4 AND 20
```

IN / NOT IN:
```php
$db->where('id', Array(1, 5, 27, -1, 'd'), 'IN');

$results = $db->get('users');
// Gives: SELECT * FROM users WHERE id IN (1, 5, 27, -1, 'd');
```

OR CASE:
```php
$db->where ('firstName', 'John');
$db->orWhere ('firstName', 'Peter');
$results = $db->get ('users');
// Gives: SELECT * FROM users WHERE firstName='John' OR firstName='peter'
```

NULL comparison:
```php
$db->where ("lastName", NULL, 'IS NOT');
$results = $db->get("users");
// Gives: SELECT * FROM users where lastName IS NOT NULL
```

LIKE comparison:
```php
$db->where ("fullName", 'John%', 'like');
$results = $db->get("users");
// Gives: SELECT * FROM users where fullName like 'John%'
```

Also you can use raw where conditions:
```php
$db->where ("id != companyId");
$db->where ("DATE(createdAt) = DATE(lastLogin)");
$results = $db->get("users");
```

Or raw condition with variables:
```php
$db->where ("(id = ? or id = ?)", Array(6,2));
$db->where ("login","mike");
$res = $db->get ("users");
// Gives: SELECT * FROM users WHERE (id = 6 or id = 2) and login='mike';
```

**How an array value is interpreted.** An array is only accepted as a `where()` /
`having()` value in two situations:

| Call | Meaning |
| --- | --- |
| `where ('id', Array (1, 2), 'IN')`, `where ('id', Array (4, 20), 'BETWEEN')` | the list the operator needs |
| `where ('(id = ? or id = ?)', Array (6, 2))` | bind values for placeholders you wrote yourself |

Any other array throws. In particular an array with string keys is refused, and so is a
list passed to a condition that has no `?` in it: both shapes can arrive straight from
request data (`?id[<>]=1`, `?id[]=1`, or a JSON body) and would otherwise change the
query instead of being compared.

The older `Array (operator => value)` spelling, e.g. `where ('id', Array ('>=' => 50))`,
is still available but off by default. Turn it on with

```php
$db->allowOperatorInValue = true;
```

only if every value you pass to `where()` / `having()` is a scalar or an array built by
your own code. With it on, a value taken directly from `$_GET`, `$_POST` or decoded JSON
lets the visitor choose the comparison operator.

**Values are always data.** A value is bound, never interpreted: the string `'DBNULL'`,
which used to mean "no value", is now compared like any other string. Leave the second
argument out for a raw condition (`$db->where ("id != companyId")`). Wrapper code that
forwards optional arguments can pass `MysqliDb::noValue()`.


Find the total number of rows matched. Simple pagination example:
```php
$offset = 10;
$count = 15;
$users = $db->withTotalCount()->get('users', Array ($offset, $count));
echo "Showing {$count} from {$db->totalCount}";
```

The total comes from a second query, `SELECT COUNT(*)` with the same joins and
conditions, rather than from `SQL_CALC_FOUND_ROWS` (deprecated since MySQL 8.0.17). That
lets the page query stop at its `LIMIT`, which is markedly faster on large tables. The
count query is skipped when the page comes back short, because the total is then already
known. On a small result set over a network it costs one extra round trip.

Queries that use `groupBy()`, `having()` or `DISTINCT` still use `SQL_CALC_FOUND_ROWS`,
since a plain `COUNT(*)` would not count their rows correctly, and you can ask for it
yourself with `$db->setQueryOption('SQL_CALC_FOUND_ROWS')`. The page and the count are two
statements, so on a table that is being written to the total can be a row or two out of
step with the page; run them in a transaction if that matters.

### Query Keywords
To add LOW PRIORITY | DELAYED | HIGH PRIORITY | IGNORE and the rest of the mysql keywords to INSERT (), REPLACE (), GET (), UPDATE (), DELETE() method or FOR UPDATE | LOCK IN SHARE MODE into SELECT ():
```php
$db->setQueryOption ('LOW_PRIORITY')->insert ($table, $param);
// GIVES: INSERT LOW_PRIORITY INTO table ...
```
```php
$db->setQueryOption ('FOR UPDATE')->get ('users');
// GIVES: SELECT * FROM USERS FOR UPDATE;
```

Also you can use an array of keywords:
```php
$db->setQueryOption (Array('LOW_PRIORITY', 'IGNORE'))->insert ($table,$param);
// GIVES: INSERT LOW_PRIORITY IGNORE INTO table ...
```

Same way keywords could be used in SELECT queries as well:
```php
$db->setQueryOption ('SQL_NO_CACHE');
$db->get("users");
// GIVES: SELECT SQL_NO_CACHE * FROM USERS;
```

Optionally you can use method chaining to call where multiple times without referencing your object over and over:

```php
$results = $db
	->where('id', 1)
	->where('login', 'admin')
	->get('users');
```

### Delete Query
```php
$db->where('id', 1);
if($db->delete('users')) echo 'successfully deleted';
```

`delete()` returns `true` when the statement ran, whether or not it matched any rows;
use `$db->count` for the number of rows actually removed. If the statement itself fails
(an unknown column, for instance) it throws an `Exception` carrying that error, and the
builder state is reset either way, so a failed delete cannot leak its `where()`
conditions into the next query.

```php
$db->where('id', 1);
try {
    $db->delete('users');
    echo "removed {$db->count} row(s)";
} catch (Exception $e) {
    echo 'delete failed: ' . $e->getMessage();
}
```


### Ordering method
```php
$db->orderBy("id","asc");
$db->orderBy("login","Desc");
$db->orderBy("RAND ()");
$results = $db->get('users');
// Gives: SELECT * FROM users ORDER BY id ASC,login DESC, RAND ();
```

As a string, `orderBy()` and `groupBy()` accept only column names (`id`, `u.login`,
`` `users`.id ``, or a comma separated list of them) and `RAND ()`. Anything else throws.
Wrap an SQL expression in `func()`, which only your own code can produce:

```php
$db->orderBy($db->func("LENGTH(name)"), "desc");
$db->groupBy($db->func("YEAR(createdAt)"));
```

A column name taken from the request is still the visitor's choice of column. Check it
against the list of columns you are willing to sort by before passing it on.

Order by values example:
```php
$db->orderBy('userGroup', 'ASC', array('superuser', 'admin', 'users'));
$db->get('users');
// Gives: SELECT * FROM users ORDER BY FIELD (userGroup, 'superuser', 'admin', 'users') ASC;
```

If you are using setPrefix () functionality and need to use table names in orderBy() method make sure that table names are escaped with ``.

```php
$db->setPrefix ("t_");
$db->orderBy ("users.id","asc");
$results = $db->get ('users');
// WRONG: That will give: SELECT * FROM t_users ORDER BY users.id ASC;

$db->setPrefix ("t_");
$db->orderBy ("`users`.id", "asc");
$results = $db->get ('users');
// CORRECT: That will give: SELECT * FROM t_users ORDER BY t_users.id ASC;
```

### Grouping method
```php
$db->groupBy ("name");
$results = $db->get ('users');
// Gives: SELECT * FROM users GROUP BY name;
```

### JOIN method
Join table products with table users with LEFT JOIN by tenantID
```php
$db->join("users u", "p.tenantID=u.tenantID", "LEFT");
$db->where("u.id", 6);
$products = $db->get ("products p", null, "u.name, p.productName");
print_r ($products);
// Gives: SELECT u.name, p.productName FROM products p LEFT JOIN users u ON p.tenantID=u.tenantID WHERE u.id = 6
```

### Join Conditions
Add AND condition to join statement
```php
$db->join("users u", "p.tenantID=u.tenantID", "LEFT");
$db->joinWhere("users u", "u.tenantID", 5);
$products = $db->get ("products p", null, "u.name, p.productName");
print_r ($products);
// Gives: SELECT  u.name, p.productName FROM products p LEFT JOIN users u ON (p.tenantID=u.tenantID AND u.tenantID = 5)
```
Add OR condition to join statement
```php
$db->join("users u", "p.tenantID=u.tenantID", "LEFT");
$db->joinOrWhere("users u", "u.tenantID", 5);
$products = $db->get ("products p", null, "u.name, p.productName");
print_r ($products);
// Gives: SELECT  u.login, p.productName FROM products p LEFT JOIN users u ON (p.tenantID=u.tenantID OR u.tenantID = 5)
```

### Properties sharing
It is also possible to copy properties

```php
$db->where ("agentId", 10);
$db->where ("active", true);

$customers = $db->copy ();
$res = $customers->get ("customers", Array (10, 10));
// SELECT * FROM customers WHERE agentId = 10 AND active = 1 LIMIT 10, 10

$cnt = $db->getValue ("customers", "count(id)");
echo "total records found: " . $cnt;
// SELECT count(id) FROM customers WHERE agentId = 10 AND active = 1
```

A copy runs on the same database connection as the object it was copied from. It does
not open a second one, so copying is cheap and a copy made inside a transaction sees that
transaction's uncommitted rows. The other side of that: the transaction and any table
locks are shared, so commit or roll back through the object that started the transaction,
and `disconnect()` on either object closes the connection for both.

### Subqueries
Subquery init

Subquery init without an alias to use in inserts/updates/where Eg. (select * from users)
```php
$sq = $db->subQuery();
$sq->get ("users");
```
 
A subquery with an alias specified to use in JOINs . Eg. (select * from users) sq
```php
$sq = $db->subQuery("sq");
$sq->get ("users");
```

Subquery in selects:
```php
$ids = $db->subQuery ();
$ids->where ("qty", 2, ">");
$ids->get ("products", null, "userId");

$db->where ("id", $ids, 'in');
$res = $db->get ("users");
// Gives SELECT * FROM users WHERE id IN (SELECT userId FROM products WHERE qty > 2)
```

Subquery in inserts:
```php
$userIdQ = $db->subQuery ();
$userIdQ->where ("id", 6);
$userIdQ->getOne ("users", "name"),

$data = Array (
    "productName" => "test product",
    "userId" => $userIdQ,
    "lastUpdated" => $db->now()
);
$id = $db->insert ("products", $data);
// Gives INSERT INTO PRODUCTS (productName, userId, lastUpdated) values ("test product", (SELECT name FROM users WHERE id = 6), NOW());
```

Subquery in joins:
```php
$usersQ = $db->subQuery ("u");
$usersQ->where ("active", 1);
$usersQ->get ("users");

$db->join($usersQ, "p.userId=u.id", "LEFT");
$products = $db->get ("products p", null, "u.login, p.productName");
print_r ($products);
// SELECT u.login, p.productName FROM products p LEFT JOIN (SELECT * FROM t_users WHERE active = 1) u on p.userId=u.id;
```

### EXISTS / NOT EXISTS condition
```php
$sub = $db->subQuery();
$sub->where("company", 'testCompany');
$sub->get ("users", null, 'userId');
$db->where (null, $sub, 'exists');
$products = $db->get ("products");
// Gives SELECT * FROM products WHERE EXISTS (SELECT userId FROM users WHERE company='testCompany')
```

### Has method
A convenient function that returns TRUE if exists at least an element that satisfy the where condition specified calling the "where" method before this one.
```php
$db->where("user", $user);
$db->where("password", md5($password));
if($db->has("users")) {
    return "You are logged";
} else {
    return "Wrong user/password";
}
``` 
### Helper methods
Disconnect from the database:
```php
    $db->disconnect();
```

Reconnect in case mysql connection died:
```php
if (!$db->ping())
    $db->connect()
```
`ping()` probes the connection with a `DO 1` round trip, because `mysqli::ping()` is
deprecated as of PHP 8.4. It returns `false` for a connection that is established but no
longer usable, and throws when no connection can be made at all.

Get last executed SQL query:
Please note that this method returns the SQL query only for debugging purposes. Bound values are written into it for readability, so it can contain passwords and other secrets: do not log it in production and do not execute it.
```php
    $db->get('users');
    echo "Last executed query was ". $db->getLastQuery();
```

Check if table exists:
```php
    if ($db->tableExists ('users'))
        echo "hooray";
```

mysqli_real_escape_string() wrapper:
```php
    $escaped = $db->escape ("' and 1=1");
```

### Transaction helpers
Please keep in mind that transactions are working on innoDB tables.
Rollback transaction if insert fails:
```php
$db->startTransaction();
...
if (!$db->insert ('myTable', $insertData)) {
    //Error while saving, cancel new record
    $db->rollback();
} else {
    //OK
    $db->commit();
}
```


### Error helpers
After you executed a query you have options to check if there was an error. You can get the MySQL error string or the error code for the last executed query. 
```php
$db->where('login', 'admin')->update('users', ['firstName' => 'Jack']);

if ($db->getLastErrno() === 0)
    echo 'Update succesfull';
else
    echo 'Update failed. Error: '. $db->getLastError();
```

The recorded error is cleared when the next query starts, so `getLastError()` and
`getLastErrno()` always describe the most recent query and never a stale failure from an
earlier one.

When a statement cannot be prepared the exception carries MySQL's error message but not
the SQL text, since exception messages often end up on screen or in logs. The failed
statement is available from `$db->getLastQuery()`. To have it appended to the message
while developing:

```php
$db->includeQueryInErrors = true;
```

### Security notes
* Values are bound as parameters. Column names (the keys of the array given to `insert()`,
  `update()` and `onDuplicate()`) are quoted as identifiers, so a hostile key cannot change
  the statement. It can still name a real column: pass only the keys you expect rather
  than `$_POST` as a whole.
* SQL expressions inside data are `MysqliDbExpression` objects, created by `func()`,
  `now()`, `inc()`, `dec()` and `not()`. A plain array as a column value throws.
* Table names given to `get()`, `insert()`, `update()`, `delete()` and `join()`, the
  column list of `get()`, the first argument of `where()` / `having()` and join
  conditions are written into the query as they are. Never build them from request data.
* `serialize()` on a `MysqliDb` object leaves out the connection handles and passwords,
  and `var_dump()` / `print_r()` mask the password. An unserialised object needs
  `addConnection()` before it can run a query; `copy()` is unaffected.
* If the connection drops while a transaction or `LOCK TABLES` is open, the library
  throws (code 2006) instead of reconnecting, because the server has already rolled the
  transaction back and the remaining statements would otherwise be committed one by one.

### Performance
Most of the time a query takes is spent waiting for the database, so the features below
are about sending fewer statements.

#### Reading large results row by row
`get()` builds every row into a PHP array before it returns: about 190 MB for 300,000
rows of seven columns. `cursor()` runs the same query and returns a generator instead, so
only the current row exists as a PHP value:

```php
foreach ($db->where ('active', 1)->orderBy ('id', 'asc')->cursor ('users') as $user) {
    // $user is one row; other queries can run here
}

// cursor ($tableName, $numRows = null, $columns = '*', $buffered = true)
foreach ($db->cursor ('logs', null, 'id, message', false) as $row) { ... }
```

`where()`, `orderBy()`, `join()` and the `ObjectBuilder()` / `JsonBuilder()` return types
apply as they do for `get()`. The query runs when `cursor()` is called. `map()` and
`withTotalCount()` are not supported.

| Mode | Memory for the 300,000 rows above | Notes |
| --- | --- | --- |
| `get()` | about 190 MB | everything in a PHP array |
| `cursor()` buffered (default) | about 45 MB | the result is held in the client library's compact buffer; `$db->count` is set; other queries can run inside the loop |
| `cursor()` with `$buffered = false` | about 2 MB | rows are read from the server as the loop asks for them; **no other query can run on this connection until the loop has finished** |

#### Reusing prepared statements
Every query is prepared, executed and closed, which is two round trips to the server.
With a statement cache, a query whose SQL text was seen before skips the prepare:

```php
$db->statementCacheSize = 20;   // 0, the default, turns the cache off

foreach ($ids as $id)
    $row = $db->where ('id', $id)->getOne ('users');   // prepared once, executed many times
```

This roughly halves the time of a query that is repeated with different values (lookups in
a loop, queue workers, imports) and does nothing for queries that each run once, which is
why it is off by default. The cache is per connection, holds the most recently used
`SELECT` / `INSERT` / `UPDATE` / `DELETE` / `REPLACE` statements and closes the rest, so
the setting is also the number of statements left open on the server; 20 to 50 is plenty.
If the connection is lost, cached statements are prepared again on the new connection
(outside a transaction; inside one the library throws, as described under
[Security notes](#security-notes)).

#### Other things worth knowing
* Use `insertBulk()` rather than `insertMulti()` or a loop of `insert()` when you do not
  need the new ids. See [Bulk insert](#bulk-insert).
* `dbObject::with()` loads a `hasMany` relation for a whole result in one query instead of
  one per row. See [dbObject](dbObject.md).
* `withTotalCount()` and `paginate()` no longer use `SQL_CALC_FOUND_ROWS` for plain
  queries.
* `copy()` shares the connection instead of opening a new one.

### Query execution time benchmarking
To track query execution time setTrace() function should be called.
```php
$db->setTrace (true);
// As a second parameter it is possible to define prefix of the path which should be striped from filename
// $db->setTrace (true, $_SERVER['SERVER_ROOT']);
$db->get("users");
$db->get("test");
print_r ($db->trace);
```

```
    [0] => Array
        (
            [0] => SELECT  * FROM t_users ORDER BY `id` ASC
            [1] => 0.0010669231414795
            [2] => MysqliDb->get() >>  file "/avb/work/PHP-MySQLi-Database-Class/tests.php" line #151
        )

    [1] => Array
        (
            [0] => SELECT  * FROM t_test
            [1] => 0.00069189071655273
            [2] => MysqliDb->get() >>  file "/avb/work/PHP-MySQLi-Database-Class/tests.php" line #152
        )

```

### Table Locking
To lock tables, you can use the **lock** method together with **setLockMethod**. 
The following example will lock the table **users** for **write** access.
```php
$db->setLockMethod("WRITE")->lock("users");
```

Calling another **->lock()** will remove the first lock.
You can also use
```php
$db->unlock();
```
to unlock the previous locked tables.
To lock multiple tables, you can use an array.
Example:
```php
$db->setLockMethod("READ")->lock(array("users", "log"));
```
This will lock the tables **users** and **log** for **READ** access only.
Make sure you use **unlock()** afterwards or your tables will remain locked!

`setLockMethod()` accepts only `READ` or `WRITE` (case insensitively) and throws an
`Exception` for anything else.

### Running the tests

The test suite is split in two.

**Unit tests** need no database at all: they drive the query builder through a stub
statement and assert on the SQL and bind parameters it produces.

```bash
composer install
composer test-unit
```

**Integration tests** run against a real MySQL/MariaDB server. They skip themselves
unless `DB_HOST` and `DB_NAME` are set, and they only touch tables prefixed with
`phpunit_`, dropping them afterwards.

```bash
DB_HOST=127.0.0.1 DB_USER=root DB_PASS=secret DB_NAME=testdb composer test-integration
```

`composer test` runs both. The `tests/legacy/` directory holds the original standalone
scripts; they still work when pointed at a database, but new coverage belongs in
`tests/unit/` or `tests/integration/`.

