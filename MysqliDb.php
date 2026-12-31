<?php

/**
 * MysqliDb Class
 *
 * @category  Database Access
 * @package   MysqliDb
 * @author    Premento <premento@outlook.com>
 * @author    Jeffery Way <jeffrey@jeffrey-way.com>
 * @author    Josh Campbell <jcampbell@ajillion.com>
 * @author    Alexander V. Butenko <a.butenka@gmail.com>
 * @copyright Copyright (c) 2010-2026
 * @license   http://opensource.org/licenses/gpl-3.0.html GNU Public License
 * @link      http://github.com/premento/PHP-MySQLi-Database-Class
 * @version   5.0.0
 */

/**
 * A piece of SQL the application asked for explicitly.
 *
 * MysqliDb::func(), now(), inc(), dec() and not() return one of these. insert(),
 * update(), orderBy() and groupBy() only inline SQL that arrives wrapped in this class.
 * A plain array is never treated as SQL, so data decoded from a request (for example the
 * JSON body {"col": {"[F]": ["..."]}}) cannot turn itself into an expression.
 */
final class MysqliDbExpression
{
    const FUNC = 'F';
    const INCREMENT = 'I';
    const NEGATE = 'N';

    /** @var string One of the class constants. */
    public readonly string $type;

    /** @var string The SQL fragment, the signed amount for INCREMENT, or a column for NEGATE. */
    public readonly string $sql;

    /** @var array Values to bind to the ? placeholders of a FUNC fragment. */
    public readonly array $params;

    public function __construct(string $type, string $sql = '', array $params = array())
    {
        if ($type !== self::FUNC && $type !== self::INCREMENT && $type !== self::NEGATE) {
            throw new InvalidArgumentException('Unknown expression type');
        }

        $this->type = $type;
        $this->sql = $sql;
        $this->params = $params;
    }
}

/**
 * Marks "no value was passed" for where(), having() and joinWhere().
 *
 * This used to be the string 'DBNULL', which meant a visitor could send that string as a
 * value and have the comparison silently dropped from the query. An object cannot arrive
 * through request data.
 */
final class MysqliDbNoValue {}

class MysqliDb
{

    /**
     * Static instance of self
     *
     * @var MysqliDb
     */
    protected static $_instance;

    /**
     * Table prefix
     *
     * @var string
     */
    public static $prefix = '';

    /**
     * MySQLi instances
     *
     * @var mysqli[]
     */
    protected $_mysqli = array();

    /**
     * The SQL query to be prepared and executed
     *
     * @var string
     */
    protected $_query;

    /**
     * The previously executed SQL query
     *
     * @var string
     */
    protected $_lastQuery;

    /**
     * The SQL query options required after SELECT, INSERT, UPDATE or DELETE
     *
     * @var array
     */
    protected $_queryOptions = array();

    /**
     * An array that holds where joins
     *
     * @var array
     */
    protected $_join = array();

    /**
     * An array that holds where conditions
     *
     * @var array
     */
    protected $_where = array();

    /**
     * An array that holds where join ands
     *
     * @var array
     */
    protected $_joinAnd = array();

    /**
     * An array that holds having conditions
     *
     * @var array
     */
    protected $_having = array();

    /**
     * Dynamic type list for order by condition value
     *
     * @var array
     */
    protected $_orderBy = array();

    /**
     * Dynamic type list for group by condition value
     *
     * @var array
     */
    protected $_groupBy = array();

    /**
     * Dynamic type list for temporary locking tables.
     *
     * @var array
     */
    protected $_tableLocks = array();

    /**
     * Variable which holds the current table lock method.
     *
     * @var string
     */
    protected $_tableLockMethod = "READ";

    /**
     * Dynamic array that holds a combination of where condition/table data value types and parameter references
     *
     * @var array
     */
    protected $_bindParams = array(''); // Create the empty 0 index

    /**
     * Variable which holds an amount of returned rows during get/getOne/select queries
     *
     * @var string
     */
    public $count = 0;

    /**
     * Variable which holds an amount of returned rows during get/getOne/select queries with withTotalCount()
     *
     * @var string
     */
    public $totalCount = 0;

    /**
     * Variable which holds last statement error
     *
     * @var string
     */
    protected $_stmtError;

    /**
     * Variable which holds last statement error code
     *
     * @var int
     */
    protected $_stmtErrno;

    /**
     * Is Subquery object
     *
     * @var bool
     */
    protected $isSubQuery = false;

    /**
     * Name of the auto increment column
     *
     * @var int
     */
    protected $_lastInsertId = null;

    /**
     * Column names for update when using onDuplicate method
     *
     * @var array
     */
    protected $_updateColumns = null;

    /**
     * Return type: 'array' to return results as array, 'object' as object
     * 'json' as json string
     *
     * @var string
     */
    public $returnType = 'array';

    /**
     * Should join() results be nested by table
     *
     * @var bool
     */
    protected $_nestJoin = false;

    /**
     * Table name (with prefix, if used)
     *
     * @var string
     */
    private $_tableName = '';

    /**
     * FOR UPDATE flag
     *
     * @var bool
     */
    protected $_forUpdate = false;

    /**
     * LOCK IN SHARE MODE flag
     *
     * @var bool
     */
    protected $_lockInShareMode = false;

    /**
     * Key field for Map()'ed result array
     *
     * @var string
     */
    protected $_mapKey = null;

    /**
     * Variables for query execution tracing
     */
    protected $traceStartQ = 0;
    protected $traceEnabled = false;
    protected $traceStripPrefix = '';
    public $trace = array();

    /**
     * Per page limit for pagination
     *
     * @var int
     */

    public $pageLimit = 20;
    /**
     * Variable that holds total pages count of last paginate() query
     *
     * @var int
     */
    public $totalPages = 0;

    /**
     * @var array connections settings [profile_name=>[same_as_contruct_args]]
     */
    protected $connectionsSettings = array();
    /**
     * @var string the name of a default (main) mysqli connection
     */
    public $defConnectionName = 'default';

    public $autoReconnect = true;
    protected $autoReconnectCount = 0;

    /**
     * @var bool Operations in transaction indicator
     */
    protected $_transaction_in_progress = false;

    /**
     * Whether the shutdown handler used to roll back unfinished transactions
     * has already been registered for this instance.
     *
     * @var bool
     */
    protected $_shutdownHandlerRegistered = false;

    /**
     * The exception from the most recent failed mysqli call, when mysqli is in its
     * PHP 8.1+ exception reporting mode.
     *
     * @var mysqli_sql_exception|null
     */
    protected $_lastMysqliException = null;

    /**
     * Read a string-keyed array passed as a where()/having() value as
     * array(operator => value), e.g. where('id', Array('>=' => 50)).
     *
     * Off by default. Request data can produce the same shape (?id[>]=0 arrives in PHP as
     * array('>' => '0')), so with this on, a value taken straight from $_GET, $_POST or a
     * JSON body lets the visitor choose the comparison operator. Only enable it if every
     * value handed to where()/having() is a scalar or was built by your own code.
     *
     * @var bool
     */
    public $allowOperatorInValue = false;

    /**
     * Append the SQL text to the exception thrown when a statement cannot be prepared.
     *
     * Off by default, because exception messages tend to end up on screen or in logs and
     * the statement gives away table and column names. The failed statement is always
     * available through getLastQuery(). Turn this on in development if you prefer.
     *
     * @var bool
     */
    public $includeQueryInErrors = false;

    /**
     * How many prepared statements to keep open for reuse, per connection. 0 turns the
     * cache off, which is the default.
     *
     * Every query is normally prepared, executed and closed, which costs two round trips
     * to the server. With a cache, a query whose SQL text was seen before skips the
     * prepare. That roughly halves the time of a query that is repeated with different
     * values (a lookup in a loop, a queue worker), and does nothing for queries that are
     * each run once. The statements stay open on the server until they are evicted or
     * the connection closes, so keep the number small (20 to 50 is plenty).
     *
     * @var int
     */
    public $statementCacheSize = 0;

    /**
     * Open statements kept for reuse: [connection name => [SQL text => statement]],
     * least recently used first.
     *
     * @var array
     */
    protected $_statementCache = array();

    /**
     * Set while a statement is prepared that must not come from, or go into, the cache.
     *
     * @var bool
     */
    protected $_bypassStatementCache = false;

    /**
     * Whether the next get() should also work out the total number of matching rows.
     *
     * @var bool
     */
    protected $_withTotalCount = false;

    /**
     * The query text and bind values as they stood right after the WHERE clause was
     * built, kept so get() can derive its COUNT(*) query from them.
     *
     * @var array|null
     */
    protected $_countParts = null;

    /**
     * Whether LOCK TABLES is currently in effect on this object's connection.
     *
     * @var bool
     */
    protected $_tablesLocked = false;

    /**
     * Set by copy() for the duration of its own serialise round trip only.
     *
     * @var bool
     */
    protected $_serializeCredentials = false;

    /**
     * @param string|array $host Hostname, a mysqli instance, or an associative array
     *                           of connection settings (host, username, password, db,
     *                           port, socket, charset, prefix, isSubQuery)
     * @param string $username
     * @param string $password
     * @param string $db
     * @param int    $port
     * @param string $charset
     * @param string $socket
     */
    public function __construct($host = null, $username = null, #[\SensitiveParameter] $password = null, $db = null, $port = null, $charset = 'utf8mb4', $socket = null)
    {
        $isSubQuery = false;
        $prefix = null;

        // if params were passed as array. Only a known set of keys is accepted so
        // that a caller-supplied array can never clobber unrelated local variables.
        if (is_array($host)) {
            $settings = $host;
            $host = isset($settings['host']) ? $settings['host'] : null;
            $username = isset($settings['username']) ? $settings['username'] : $username;
            $password = isset($settings['password']) ? $settings['password'] : $password;
            $db = isset($settings['db']) ? $settings['db'] : $db;
            $port = isset($settings['port']) ? $settings['port'] : $port;
            $charset = array_key_exists('charset', $settings) ? $settings['charset'] : $charset;
            $socket = isset($settings['socket']) ? $settings['socket'] : $socket;
            $prefix = isset($settings['prefix']) ? $settings['prefix'] : null;
            $isSubQuery = !empty($settings['isSubQuery']);
        }

        $this->addConnection('default', array(
            'host' => $host,
            'username' => $username,
            'password' => $password,
            'db' => $db,
            'port' => $port,
            'socket' => $socket,
            'charset' => $charset
        ));

        if ($isSubQuery) {
            $this->isSubQuery = true;
            return;
        }

        if (isset($prefix)) {
            $this->setPrefix($prefix);
        }

        self::$_instance = $this;
    }

    /**
     * Run a mysqli call, normalising the two possible error conventions.
     *
     * Since PHP 8.1 the default mysqli error mode is MYSQLI_REPORT_ERROR |
     * MYSQLI_REPORT_STRICT, which makes mysqli throw mysqli_sql_exception instead of
     * returning false. Older code (and applications that call mysqli_report(MYSQLI_REPORT_OFF))
     * still rely on the false return. This helper makes both behave the same way so the
     * rest of the class only has to deal with a single convention.
     *
     * @param callable $callback
     *
     * @return mixed The callback result, or false when mysqli signalled an error.
     */
    protected function _muteMysqliError(callable $callback)
    {
        $this->_lastMysqliException = null;

        try {
            return $callback();
        } catch (mysqli_sql_exception $e) {
            $this->_lastMysqliException = $e;
            return false;
        }
    }

    /**
     * Error message for the most recent failed mysqli call.
     *
     * Prefers the connection's own error string and falls back to the message of the
     * caught mysqli_sql_exception, so the failure is always reported with something
     * useful regardless of which error convention is active.
     *
     * @param string $error   Error string read from the mysqli/statement object.
     *
     * @return string
     */
    protected function _describeMysqliError($error)
    {
        if ($error !== null && $error !== '') {
            return $error;
        }

        return $this->_lastMysqliException instanceof mysqli_sql_exception
            ? $this->_lastMysqliException->getMessage()
            : (string) $error;
    }

    /**
     * A method to connect to the database
     *
     * @param null|string $connectionName
     *
     * @throws Exception
     * @return void
     */
    public function connect($connectionName = 'default')
    {
        if (!isset($this->connectionsSettings[$connectionName]))
            throw new Exception('Connection profile not set');

        $pro = $this->connectionsSettings[$connectionName];
        $charset = $pro['charset'];

        if ($this->isSubQuery) {
            return;
        }

        if (empty($pro['host']) && empty($pro['socket'])) {
            throw new Exception('MySQL host or socket is not set');
        }

        // mysqli throws mysqli_sql_exception on PHP 8.1+ by default and returns an object
        // with connect_error set when the host application disabled that reporting mode.
        // Both are translated into this class' own Exception so callers see one behaviour.
        try {
            $mysqli = new mysqli($pro['host'], $pro['username'], $pro['password'], $pro['db'], $pro['port'], $pro['socket']);
        } catch (mysqli_sql_exception $e) {
            throw new Exception('Connect Error ' . $e->getCode() . ': ' . $e->getMessage(), (int) $e->getCode(), $e);
        }

        if ($mysqli->connect_error) {
            throw new Exception('Connect Error ' . $mysqli->connect_errno . ': ' . $mysqli->connect_error, $mysqli->connect_errno);
        }

        if (!empty($charset)) {
            // A connection that silently stays on the server's default character set is
            // a data integrity problem, so a failure here is reported rather than ignored.
            try {
                $charsetOk = $mysqli->set_charset($charset);
            } catch (mysqli_sql_exception $e) {
                $charsetOk = false;
            }

            if (!$charsetOk) {
                $mysqli->close();
                throw new Exception('Could not set the connection character set to ' . $charset);
            }
        }
        // Statements prepared on the previous handle are useless on the new one.
        $this->_forgetStatements($connectionName);
        $this->_mysqli[$connectionName] = $mysqli;
    }

    /**
     * @throws Exception
     */
    public function disconnectAll()
    {
        foreach (array_keys($this->_mysqli) as $k) {
            $this->disconnect($k);
        }
    }

    /**
     * Set the connection name to use in the next query
     *
     * @param string $name
     *
     * @return $this
     * @throws Exception
     */
    public function connection($name)
    {
        if (!isset($this->connectionsSettings[$name]))
            throw new Exception('Connection ' . $name . ' was not added.');

        $this->defConnectionName = $name;
        return $this;
    }

    /**
     * A method to disconnect from the database
     *
     * @params string $connection connection name to disconnect
     *
     * @param string $connection
     *
     * @return void
     */
    public function disconnect($connection = 'default')
    {
        if (!isset($this->_mysqli[$connection]))
            return;

        $this->_forgetStatements($connection);
        $this->_mysqli[$connection]->close();
        unset($this->_mysqli[$connection]);
    }

    /**
     * Create & store at _mysqli new mysqli instance
     *
     * @param string $name
     * @param array  $params
     *
     * @return $this
     */
    public function addConnection($name, array $params)
    {
        $this->connectionsSettings[$name] = array();
        foreach (array('host', 'username', 'password', 'db', 'port', 'socket', 'charset') as $k) {
            $prm = isset($params[$k]) ? $params[$k] : null;

            if ($k == 'host') {
                if (is_object($prm))
                    $this->_mysqli[$name] = $prm;

                if (!is_string($prm))
                    $prm = null;
            }
            $this->connectionsSettings[$name][$k] = $prm;
        }
        return $this;
    }

    /**
     * A method to get mysqli object or create it in case needed
     *
     * @return mysqli
     * @throws Exception
     */
    public function mysqli()
    {
        if (!isset($this->_mysqli[$this->defConnectionName])) {
            $this->connect($this->defConnectionName);
        }
        return $this->_mysqli[$this->defConnectionName];
    }

    /**
     * A method of returning the static instance to allow access to the
     * instantiated object from within another class.
     * Inheriting this class would require reloading connection info.
     *
     * @uses $db = MySqliDb::getInstance();
     *
     * @return MysqliDb Returns the current instance.
     */
    public static function getInstance()
    {
        return self::$_instance;
    }

    /**
     * Reset states after an execution
     *
     * @return MysqliDb Returns the current instance.
     */
    protected function reset()
    {
        if ($this->traceEnabled) {
            $this->trace[] = array($this->_lastQuery, (microtime(true) - $this->traceStartQ), $this->_traceGetCaller());
        }

        $this->_where = array();
        $this->_having = array();
        $this->_join = array();
        $this->_joinAnd = array();
        $this->_orderBy = array();
        $this->_groupBy = array();
        $this->_bindParams = array(''); // Create the empty 0 index
        $this->_query = null;
        $this->_queryOptions = array();
        $this->returnType = 'array';
        $this->_nestJoin = false;
        $this->_forUpdate = false;
        $this->_lockInShareMode = false;
        $this->_tableName = '';
        $this->_lastInsertId = null;
        $this->_updateColumns = null;
        $this->_mapKey = null;
        $this->_withTotalCount = false;
        $this->_countParts = null;
        $this->_bypassStatementCache = false;
        if (!$this->_transaction_in_progress) {
            $this->defConnectionName = 'default';
        }
        $this->autoReconnectCount = 0;
        return $this;
    }

    /**
     * Helper function to create dbObject with JSON return type
     *
     * @return MysqliDb
     */
    public function jsonBuilder()
    {
        $this->returnType = 'json';
        return $this;
    }

    /**
     * Helper function to create dbObject with array return type
     * Added for consistency as that's default output type
     *
     * @return MysqliDb
     */
    public function arrayBuilder()
    {
        $this->returnType = 'array';
        return $this;
    }

    /**
     * Helper function to create dbObject with object return type.
     *
     * @return MysqliDb
     */
    public function objectBuilder()
    {
        $this->returnType = 'object';
        return $this;
    }

    /**
     * Method to set a prefix
     *
     * @param string $prefix Contains a table prefix
     *
     * @return MysqliDb
     */
    public function setPrefix($prefix = '')
    {
        self::$prefix = $prefix;
        return $this;
    }

    /**
     * Pushes a unprepared statement to the mysqli stack.
     * WARNING: Use with caution.
     * This method does not escape strings by default so make sure you'll never use it in production.
     *
     * @author Jonas Barascu
     *
     * @param  [[Type]] $query [[Description]]
     *
     * @return bool|mysqli_result
     * @throws Exception
     */
    private function queryUnprepared($query)
    {
        $mysqli = $this->mysqli();

        // Execute query. _muteMysqliError() normalises the PHP 8.1+ exception mode
        // back into a false return so the reconnect handling below stays reachable.
        $stmt = $this->_muteMysqliError(static function () use ($mysqli, $query) {
            return $mysqli->query($query);
        });

        // Failed?
        if ($stmt !== false)
            return $stmt;

        if ($mysqli->errno === 2006 && $this->autoReconnect === true && $this->autoReconnectCount === 0) {
            if ($this->_transaction_in_progress || $this->_tablesLocked) {
                $this->_connectionLostMidSession();
                throw new Exception(
                    'MySQL server has gone away while a transaction or table lock was open. '
                        . 'The server has rolled the transaction back and released the locks; nothing was committed.',
                    2006
                );
            }

            $this->connect($this->defConnectionName);
            $this->autoReconnectCount++;
            return $this->queryUnprepared($query);
        }

        throw new Exception(
            sprintf('Unprepared Query Failed, ERRNO: %u (%s)', $mysqli->errno, $this->_describeMysqliError($mysqli->error)),
            $mysqli->errno
        );
    }

    /**
     * Tokens that may directly follow FROM/INTO/UPDATE/JOIN/DESCRIBE but are keywords
     * rather than table names, and so must never receive a table prefix.
     *
     * @var string[]
     */
    private static $_noPrefixKeywords = array(
        'DUAL',
        'OUTFILE',
        'DUMPFILE',
        'LOW_PRIORITY',
        'HIGH_PRIORITY',
        'DELAYED',
        'IGNORE',
        'QUICK',
        'LATERAL',
        'ONLY',
        'SELECT',
    );

    /**
     * Add the configured table prefix to the table names of a raw SQL query.
     *
     * The query is scanned rather than blindly search/replaced, so string literals,
     * quoted identifiers and comments are left untouched, and "ON DUPLICATE KEY UPDATE"
     * is not mistaken for an UPDATE statement.
     *
     * Every table of a comma separated list ("FROM a, b") is prefixed.
     *
     * Two things are deliberately left alone:
     *  - schema qualified names ("otherdb.users"), because the schema is explicit; and
     *  - names that already start with the prefix, so a query that was written with the
     *    prefix in it is not prefixed twice.
     *
     * @author Emre Emir <https://github.com/bejutassle>
     *
     * @param string $query User-provided query.
     *
     * @return string The query with table prefixes applied.
     */
    public function rawAddPrefix($query)
    {
        if (self::$prefix === '' || self::$prefix === null) {
            return $query;
        }

        $pattern = '/
              (?P<skip>
                    --[^\r\n]*                          # -- line comment
                  | \#[^\r\n]*                          # # line comment
                  | \/\*.*?\*\/                         # block comment
                  | \'(?:[^\'\\\\]|\\\\.|\'\')*\'       # single quoted string
                  | "(?:[^"\\\\]|\\\\.|"")*"            # double quoted string
                  | `(?:[^`]|``)*`                      # quoted identifier
                  | \bON\s+DUPLICATE\s+KEY\s+UPDATE\b   # not an UPDATE statement
              )
            |
              (?P<kw>\b(?:FROM|INTO|UPDATE|JOIN|DESCRIBE)\b\s+)
              (?P<open>`?)
              (?P<tbl>[A-Za-z0-9_$-]+)
              (?P=open)
              (?P<qual>\s*\.\s*`?[A-Za-z0-9_$-]+`?)?
              (?P<list>
                  (?:\s+(?:AS\s+)?`?[A-Za-z0-9_$]+`?)?
                  (?:
                      \s*,\s*`?[A-Za-z0-9_$-]+`?
                      (?:\s*\.\s*`?[A-Za-z0-9_$-]+`?)?
                      (?:\s+(?:AS\s+)?`?[A-Za-z0-9_$]+`?)?
                  )+
              )?
        /isx';

        // Decides whether one table name gets the prefix, and returns it ready to emit.
        // $original is handed back untouched when the name must be left alone.
        $prefixed = static function ($table, $qualifier, $original) {
            // Schema qualified name: the caller was explicit, leave it as written.
            if ($qualifier !== null && $qualifier !== '') {
                return $original;
            }

            if (in_array(strtoupper($table), self::$_noPrefixKeywords, true)) {
                return $original;
            }

            // Already prefixed, do not prefix twice.
            if (strncmp($table, self::$prefix, strlen(self::$prefix)) === 0) {
                return $original;
            }

            return '`' . self::$prefix . $table . '`';
        };

        $result = preg_replace_callback($pattern, static function ($m) use ($prefixed) {
            // Anything matched by the skip branch is passed through verbatim.
            if (isset($m['skip']) && $m['skip'] !== '') {
                return $m[0];
            }

            $qualifier = isset($m['qual']) ? $m['qual'] : '';
            $list = isset($m['list']) ? $m['list'] : '';
            $first = $m['open'] . $m['tbl'] . $m['open'] . $qualifier;

            // "FROM a, b c, d": the tables after the first one used to be skipped, so
            // they were read without the prefix.
            if ($list !== '') {
                $list = preg_replace_callback(
                    '/(,\s*)((`?)([A-Za-z0-9_$-]+)\3(\s*\.\s*`?[A-Za-z0-9_$-]+`?)?)/',
                    static function ($item) use ($prefixed) {
                        return $item[1] . $prefixed($item[4], isset($item[5]) ? $item[5] : '', $item[2]);
                    },
                    $list
                );
            }

            return $m['kw'] . $prefixed($m['tbl'], $qualifier, $first) . $list;
        }, $query);

        // preg_replace_callback() returns null if the subject could not be processed
        // (for example a backtrack limit hit on a very large query). Running the query
        // as it was written would read the unprefixed tables, so that is refused.
        if ($result === null) {
            throw new Exception('rawAddPrefix(): the query could not be scanned for table names');
        }

        return $result;
    }

    /**
     * Execute raw SQL query.
     *
     * @param string $query      User-provided query to execute.
     * @param array  $bindParams Variables array to bind to the SQL statement.
     *
     * @return array Contains the returned rows from the query.
     * @throws Exception
     */
    public function rawQuery($query, $bindParams = null)
    {
        $this->_clearStatementError();
        $query = $this->rawAddPrefix($query);
        $params = array(''); // Create the empty 0 index
        $this->_query = $query;
        $stmt = $this->_prepareQuery();

        if (is_array($bindParams) === true) {
            foreach ($bindParams as $prop => $val) {
                $params[0] .= $this->_determineType($val);
                array_push($params, $bindParams[$prop]);
            }

            call_user_func_array(array($stmt, 'bind_param'), $this->refValues($params));
        }

        // _executeStatement() re-binds from here if it has to re-prepare a cached statement.
        $this->_bindParams = $params;

        $this->_executeStatement($stmt);
        $this->count = $stmt->affected_rows;
        $this->_lastQuery = $this->replacePlaceHolders($this->_query, $params);
        $res = $this->_dynamicBindResults($stmt);
        $this->reset();

        return $res;
    }

    /**
     * Helper function to execute raw SQL query and return only 1 row of results.
     * Note that function do not add 'limit 1' to the query by itself
     * Same idea as getOne()
     *
     * @param string $query      User-provided query to execute.
     * @param array  $bindParams Variables array to bind to the SQL statement.
     *
     * @return array|null Contains the returned row from the query.
     * @throws Exception
     */
    public function rawQueryOne($query, $bindParams = null)
    {
        $res = $this->rawQuery($query, $bindParams);
        if (is_array($res) && isset($res[0])) {
            return $res[0];
        }

        return null;
    }

    /**
     * Helper function to execute raw SQL query and return only 1 column of results.
     * If 'limit 1' will be found, then string will be returned instead of array
     * Same idea as getValue()
     *
     * @param string $query      User-provided query to execute.
     * @param array  $bindParams Variables array to bind to the SQL statement.
     *
     * @return mixed Contains the returned rows from the query.
     * @throws Exception
     */
    public function rawQueryValue($query, $bindParams = null)
    {
        $res = $this->rawQuery($query, $bindParams);
        if (!$res) {
            return null;
        }

        $limit = preg_match('/limit\s+1;?$/i', $query);
        $key = key($res[0]);
        if (isset($res[0][$key]) && $limit == true) {
            return $res[0][$key];
        }

        $newRes = array();
        for ($i = 0; $i < $this->count; $i++) {
            $newRes[] = $res[$i][$key];
        }
        return $newRes;
    }

    /**
     * A method to perform select query
     *
     * @param string    $query   Contains a user-provided select query.
     * @param int|array $numRows Array to define SQL limit in format Array ($offset, $count)
     *
     * @return array Contains the returned rows from the query.
     * @throws Exception
     */
    public function query($query, $numRows = null)
    {
        $this->_query = $query;
        $stmt = $this->_buildQuery($numRows);
        $this->_executeStatement($stmt);
        $res = $this->_dynamicBindResults($stmt);
        $this->reset();

        return $res;
    }

    /**
     * This method allows you to specify multiple (method chaining optional) options for SQL queries.
     *
     * @uses $MySqliDb->setQueryOption('name');
     *
     * @param string|array $options The options name of the query.
     *
     * @throws Exception
     * @return MysqliDb
     */
    public function setQueryOption($options)
    {
        $allowedOptions = array(
            'ALL',
            'DISTINCT',
            'DISTINCTROW',
            'HIGH_PRIORITY',
            'STRAIGHT_JOIN',
            'SQL_SMALL_RESULT',
            'SQL_BIG_RESULT',
            'SQL_BUFFER_RESULT',
            'SQL_CACHE',
            'SQL_NO_CACHE',
            'SQL_CALC_FOUND_ROWS',
            'LOW_PRIORITY',
            'IGNORE',
            'QUICK',
            'MYSQLI_NESTJOIN',
            'FOR UPDATE',
            'LOCK IN SHARE MODE'
        );

        if (!is_array($options)) {
            $options = array($options);
        }

        foreach ($options as $option) {
            $option = strtoupper($option);
            if (!in_array($option, $allowedOptions)) {
                throw new Exception('Wrong query option: ' . $option);
            }

            if ($option == 'MYSQLI_NESTJOIN') {
                $this->_nestJoin = true;
            } elseif ($option == 'FOR UPDATE') {
                $this->_forUpdate = true;
            } elseif ($option == 'LOCK IN SHARE MODE') {
                $this->_lockInShareMode = true;
            } else {
                $this->_queryOptions[] = $option;
            }
        }

        return $this;
    }

    /**
     * Make the next get() also report, in $totalCount, how many rows match without the
     * LIMIT.
     *
     * The total comes from a separate SELECT COUNT(*) with the same joins and conditions,
     * which is faster than SQL_CALC_FOUND_ROWS (deprecated since MySQL 8.0.17) because the
     * main query can stop at its LIMIT. The count query is skipped altogether when the
     * page comes back short, since the total is then already known. Queries that use
     * GROUP BY, HAVING or DISTINCT still fall back to SQL_CALC_FOUND_ROWS, as a plain
     * COUNT(*) would not count their rows correctly.
     *
     * The two statements run one after the other, so on a busy table the total can be a
     * row or two out of step with the page. Run them in a transaction if that matters.
     *
     * @return MysqliDb
     */
    public function withTotalCount()
    {
        $this->_withTotalCount = true;
        return $this;
    }

    /**
     * A convenient SELECT * function.
     *
     * @param string       $tableName The name of the database table to work with.
     * @param int|array    $numRows   Array to define SQL limit in format Array ($offset, $count)
     *                                or only $count
     * @param string|array $columns   Desired columns
     *
     * @return array|MysqliDb Contains the returned rows from the select query.
     * @throws Exception
     */
    public function get($tableName, $numRows = null, $columns = '*')
    {
        if (empty($columns)) {
            $columns = '*';
        }

        $column = is_array($columns) ? implode(', ', $columns) : $columns;

        if (strpos($tableName, '.') === false) {
            $this->_tableName = self::$prefix . $tableName;
        } else {
            $this->_tableName = $tableName;
        }

        // How the total for withTotalCount() will be obtained: a COUNT(*) query for a
        // plain select, SQL_CALC_FOUND_ROWS where COUNT(*) would give the wrong number,
        // and nothing extra when there is no LIMIT to look past.
        $countQuery = false;
        if ($this->_withTotalCount && !$this->isSubQuery && $numRows !== null) {
            if (
                empty($this->_groupBy) && empty($this->_having)
                && !array_intersect(array('DISTINCT', 'DISTINCTROW', 'SQL_CALC_FOUND_ROWS'), $this->_queryOptions)
            ) {
                $countQuery = true;
            } elseif (!in_array('SQL_CALC_FOUND_ROWS', $this->_queryOptions)) {
                $this->_queryOptions[] = 'SQL_CALC_FOUND_ROWS';
            }
        }

        $head = 'SELECT ' . implode(' ', $this->_queryOptions) . ' ' .
            $column . " FROM " . $this->_tableName;
        $this->_query = $head;
        $stmt = $this->_buildQuery($numRows);

        if ($this->isSubQuery) {
            return $this;
        }

        $executed = $this->_executeStatement($stmt);
        $res = $this->_dynamicBindResults($stmt);

        if ($this->_withTotalCount && $numRows === null) {
            $this->totalCount = $this->count;
        } elseif ($countQuery && $executed) {
            $this->totalCount = $this->_countTotalRows($head, $numRows);
        }

        $this->reset();

        return $res;
    }

    /**
     * Work out the total for withTotalCount() after the page itself has been fetched.
     *
     * @param string    $head    The "SELECT ... FROM table" opening of the page query.
     * @param int|array $numRows The limit the page query ran with.
     *
     * @return int
     * @throws Exception
     */
    protected function _countTotalRows($head, $numRows)
    {
        if (is_array($numRows)) {
            $offset = (int) $numRows[0];
            $limit = (int) $numRows[1];
        } else {
            $offset = 0;
            $limit = (int) $numRows;
        }

        // A page that came back short is the last one: the total is already known.
        if ($this->count < $limit && ($this->count > 0 || $offset === 0)) {
            return $offset + $this->count;
        }

        if (!is_array($this->_countParts)) {
            return $this->count;
        }

        // Same table, joins and conditions as the page query, with the select list
        // swapped for COUNT(*) and no ORDER BY / LIMIT.
        list($query, $params) = $this->_countParts;
        $lastQuery = $this->_lastQuery;
        $traceStart = $this->traceStartQ;

        $this->_query = 'SELECT COUNT(*) FROM ' . $this->_tableName . substr($query, strlen($head));
        $this->_bindParams = $params;

        $stmt = $this->_prepareQuery();
        if (count($this->_bindParams) > 1) {
            call_user_func_array(array($stmt, 'bind_param'), $this->refValues($this->_bindParams));
        }

        $total = 0;
        if ($this->_executeStatement($stmt)) {
            $stmt->bind_result($total);
            $stmt->fetch();
        }
        $this->_closeStatement($stmt);

        // getLastQuery() and the trace keep describing the page query.
        $this->_lastQuery = $lastQuery;
        $this->traceStartQ = $traceStart;

        return (int) $total;
    }

    /**
     * Run a SELECT and hand the rows back one at a time instead of as one array.
     *
     * get() builds every row into a PHP array before returning, which for a few hundred
     * thousand rows means hundreds of megabytes. cursor() returns a generator, so only
     * the row being looked at exists as a PHP value:
     *
     *     foreach ($db->where('active', 1)->cursor('users') as $user) { ... }
     *
     * The query runs when cursor() is called, not on the first iteration, and where(),
     * orderBy(), join() and the return type builders apply as they do for get().
     * map() and withTotalCount() are not supported.
     *
     * @param string       $tableName The name of the database table to work with.
     * @param int|array    $numRows   Array to define SQL limit in format Array ($offset, $count)
     *                                or only $count
     * @param string|array $columns   Desired columns
     * @param bool         $buffered  true (default): the result is downloaded into the
     *                                client library's compact buffer first, so other
     *                                queries can run on this connection inside the loop,
     *                                and $count holds the number of rows. false: rows are
     *                                read from the server as the loop asks for them, which
     *                                uses the least memory, but no other query can run on
     *                                this connection until the loop has finished.
     *
     * @return Generator
     * @throws Exception
     */
    public function cursor($tableName, $numRows = null, $columns = '*', $buffered = true)
    {
        if ($this->isSubQuery) {
            throw new Exception('cursor() cannot be used on a subquery object');
        }

        if (empty($columns)) {
            $columns = '*';
        }

        $column = is_array($columns) ? implode(', ', $columns) : $columns;

        if (strpos($tableName, '.') === false) {
            $this->_tableName = self::$prefix . $tableName;
        } else {
            $this->_tableName = $tableName;
        }

        $this->_withTotalCount = false;
        $this->_query = 'SELECT ' . implode(' ', $this->_queryOptions) . ' ' .
            $column . " FROM " . $this->_tableName;

        // The statement stays open for as long as the caller iterates, so it must not be
        // a shared, cached one.
        $this->_bypassStatementCache = true;
        $stmt = $this->_buildQuery($numRows);

        $executed = $this->_executeStatement($stmt);

        $returnType = $this->returnType;
        $nestJoin = $this->_nestJoin;
        $mainTable = $this->_tableName;

        $this->count = 0;
        $this->totalCount = 0;

        if ($executed && $buffered) {
            $stmt->store_result();
            $this->count = (int) $stmt->num_rows;
        }

        // The builder is free for other queries from here on, including inside the loop.
        $this->reset();

        if (!$executed) {
            $this->_closeStatement($stmt);
            $stmt = null;
        }

        return $this->_iterateStatement($stmt, $returnType, $nestJoin, $mainTable, (bool) $buffered);
    }

    /**
     * Generator behind cursor().
     *
     * @param mysqli_stmt|null $stmt       An executed statement, or null for no rows.
     * @param string           $returnType 'array', 'object' or 'json'
     * @param bool             $nestJoin   Nest joined tables' columns by table name.
     * @param string           $mainTable  Table whose columns stay at the top level.
     * @param bool             $buffered   Whether store_result() was called.
     *
     * @return Generator
     */
    private function _iterateStatement($stmt, $returnType, $nestJoin, $mainTable, $buffered)
    {
        if ($stmt === null) {
            return;
        }

        try {
            $meta = $stmt->result_metadata();
            if (!$meta) {
                return;
            }

            $row = array();
            $parameters = array();
            while ($field = $meta->fetch_field()) {
                if ($nestJoin && $field->table != $mainTable) {
                    $table = substr($field->table, strlen((string) self::$prefix));
                    $row[$table][$field->name] = null;
                    $parameters[] = &$row[$table][$field->name];
                } else {
                    $row[$field->name] = null;
                    $parameters[] = &$row[$field->name];
                }
            }

            call_user_func_array(array($stmt, 'bind_result'), $parameters);

            while ($stmt->fetch()) {
                // $row is a set of references that the next fetch() overwrites, so each
                // row is copied out before it is handed over.
                $result = array();
                foreach ($row as $key => $val) {
                    if (is_array($val)) {
                        foreach ($val as $k => $v) {
                            $result[$key][$k] = $v;
                        }
                    } else {
                        $result[$key] = $val;
                    }
                }

                if ($returnType == 'object') {
                    foreach ($result as $key => $val) {
                        if (is_array($val)) {
                            $result[$key] = (object) $val;
                        }
                    }
                    yield (object) $result;
                } elseif ($returnType == 'json') {
                    yield json_encode($result);
                } else {
                    yield $result;
                }
            }
        } finally {
            // Also reached when the caller leaves the loop early.
            if ($buffered) {
                $this->_muteMysqliError(static function () use ($stmt) {
                    return $stmt->free_result();
                });
            }
            $this->_muteMysqliError(static function () use ($stmt) {
                return $stmt->close();
            });
        }
    }

    /**
     * A convenient SELECT * function to get one record.
     *
     * @param string       $tableName The name of the database table to work with.
     * @param string|array $columns   Desired columns
     *
     * @return array Contains the returned rows from the select query.
     * @throws Exception
     */
    public function getOne($tableName, $columns = '*')
    {
        $res = $this->get($tableName, 1, $columns);

        if ($res instanceof MysqliDb) {
            return $res;
        } elseif (is_array($res) && isset($res[0])) {
            return $res[0];
        } elseif ($res) {
            return $res;
        }

        return null;
    }

    /**
     * A convenient SELECT COLUMN function to get a single column value from one row
     *
     * @param string    $tableName The name of the database table to work with.
     * @param string    $column    The desired column
     * @param int|null  $limit     Limit of rows to select. Use null for unlimited. 1 by default
     *
     * @return mixed    Contains the value of a returned column / array of values
     * @throws Exception
     */
    public function getValue($tableName, $column, $limit = 1)
    {
        $res = $this->ArrayBuilder()->get($tableName, $limit, "{$column} AS retval");

        if (!$res) {
            return null;
        }

        if ($limit == 1) {
            if (isset($res[0]["retval"])) {
                return $res[0]["retval"];
            }
            return null;
        }

        $newRes = array();
        for ($i = 0; $i < $this->count; $i++) {
            $newRes[] = $res[$i]['retval'];
        }
        return $newRes;
    }

    /**
     * Insert method to add new row
     *
     * @param string $tableName  The name of the table.
     * @param array  $insertData Data containing information for inserting into the DB.
     *
     * @return bool Boolean indicating whether the insert query was completed successfully.
     * @throws Exception
     */
    public function insert($tableName, $insertData)
    {
        return $this->_buildInsert($tableName, $insertData, 'INSERT');
    }

    /**
     * Insert method to add several rows at once
     *
     * @param string $tableName       The name of the table.
     * @param array  $multiInsertData Two-dimensional Data-array containing information for inserting into the DB.
     * @param array  $dataKeys        Optional Table Key names, if not set in insertDataSet.
     *
     * @return bool|array Boolean indicating the insertion failed (false), else return id-array ([int])
     * @throws Exception
     */
    public function insertMulti($tableName, array $multiInsertData, ?array $dataKeys = null)
    {
        // only auto-commit our inserts, if no transaction is currently running
        $autoCommit = (isset($this->_transaction_in_progress) ? !$this->_transaction_in_progress : true);
        $ids = array();

        if ($autoCommit) {
            $this->startTransaction();
        }

        try {
            foreach ($multiInsertData as $rowIndex => $insertData) {
                if ($dataKeys !== null) {
                    // apply column-names if given, else assume they're already given in the data
                    if (!is_array($insertData) || count($dataKeys) !== count($insertData)) {
                        // array_combine() raises a ValueError on a length mismatch. Report
                        // which row is at fault instead, and still roll back below.
                        throw new Exception(sprintf(
                            'insertMulti: row %s has %d value(s) but %d column name(s) were given',
                            (string) $rowIndex,
                            is_array($insertData) ? count($insertData) : 0,
                            count($dataKeys)
                        ));
                    }
                    $insertData = array_combine($dataKeys, $insertData);
                }

                $id = $this->insert($tableName, $insertData);
                if (!$id) {
                    if ($autoCommit) {
                        $this->rollback();
                    }
                    return false;
                }
                $ids[] = $id;
            }
        } catch (Exception $e) {
            if ($autoCommit) {
                $this->rollback();
            }
            throw $e;
        }

        if ($autoCommit) {
            $this->commit();
        }

        return $ids;
    }

    /**
     * Insert many rows with as few statements as possible.
     *
     * insertMulti() sends one INSERT per row so that it can return every new id.
     * insertBulk() packs the rows into multi-row statements,
     * INSERT INTO t (a, b) VALUES (?, ?), (?, ?), ..., which is many times faster for
     * imports, especially when the database is on another machine. It returns the
     * number of rows inserted instead of their ids.
     *
     * Every row must have the same columns as the first one. Values follow the rules of
     * insert(): they are bound, and $db->func() / $db->now() expressions are allowed.
     * Query options such as IGNORE apply to every statement. onDuplicate() is not
     * supported here. When the rows need more than one statement they are wrapped in a
     * transaction, unless one is already open, so a failure leaves nothing behind.
     *
     * getLastQuery() shows the last statement with its ? placeholders rather than with
     * the values filled in, and getInsertId() gives the id of that statement's first row.
     *
     * @param string     $tableName The name of the table.
     * @param array      $rows      List of rows: column => value arrays, or plain lists
     *                              when $dataKeys names the columns.
     * @param array|null $dataKeys  Column names, when the rows are plain lists.
     * @param int        $chunkSize Most rows to put in one statement. The limit of 65,535
     *                              placeholders per statement is respected regardless.
     *
     * @return int|bool Number of rows inserted, or false when a statement failed.
     * @throws Exception
     */
    public function insertBulk($tableName, array $rows, ?array $dataKeys = null, $chunkSize = 500)
    {
        if ($this->isSubQuery) {
            return;
        }

        if (!empty($this->_updateColumns)) {
            throw $this->_abortBuild(new Exception('insertBulk() does not support onDuplicate(). Use insert() or insertMulti() for that.'));
        }

        $chunkSize = (int) $chunkSize;
        if ($chunkSize < 1) {
            throw $this->_abortBuild(new Exception('insertBulk(): the chunk size must be at least 1'));
        }

        $this->_clearStatementError();

        if (count($rows) === 0) {
            $this->reset();
            $this->count = 0;
            return 0;
        }

        $first = reset($rows);
        $columns = $dataKeys !== null ? array_values($dataKeys) : (is_array($first) ? array_keys($first) : array());
        $columnCount = count($columns);

        if ($columnCount === 0) {
            throw $this->_abortBuild(new Exception('insertBulk(): no columns given'));
        }

        $options = $this->_queryOptions;
        $perStatement = max(1, min($chunkSize, intdiv(65535, $columnCount)));
        $chunks = array_chunk($rows, $perStatement, true);
        $head = 'INSERT ' . implode(' ', $options) . ' INTO ' . self::$prefix . $tableName
            . ' (' . implode(', ', array_map(array($this, '_quoteIdentifier'), $columns)) . ') VALUES ';

        // One statement is atomic on its own; several need a transaction to be.
        $ownTransaction = count($chunks) > 1 && !$this->_transaction_in_progress;
        if ($ownTransaction) {
            $this->startTransaction();
        }

        $inserted = 0;

        try {
            foreach ($chunks as $chunk) {
                $this->_query = $head;
                $this->_bindParams = array('');

                foreach ($chunk as $rowIndex => $row) {
                    if (!is_array($row) || count($row) !== $columnCount) {
                        throw new Exception(sprintf(
                            'insertBulk: row %s has %d value(s) but %d column(s) are expected',
                            (string) $rowIndex,
                            is_array($row) ? count($row) : 0,
                            $columnCount
                        ));
                    }

                    if ($dataKeys !== null) {
                        $row = array_combine($columns, array_values($row));
                    }

                    $this->_query .= '(';
                    $this->_buildDataPairs($row, $columns, true);
                    $this->_query .= '), ';
                }

                $this->_query = substr($this->_query, 0, -2);
                $this->_lastQuery = $this->_query;

                // Each of these statements is different, so none of them is worth caching.
                $this->_bypassStatementCache = true;
                $stmt = $this->_prepareQuery();
                $this->_bypassStatementCache = false;

                if (count($this->_bindParams) > 1) {
                    call_user_func_array(array($stmt, 'bind_param'), $this->refValues($this->_bindParams));
                }

                $status = $this->_executeStatement($stmt);
                $affected = $stmt->affected_rows;
                $this->_closeStatement($stmt);

                if (!$status) {
                    if ($ownTransaction) {
                        $this->rollback();
                    }
                    $this->reset();
                    $this->count = 0;
                    return false;
                }

                $inserted += max(0, (int) $affected);
            }
        } catch (Exception $e) {
            if ($ownTransaction && $this->_transaction_in_progress) {
                $this->rollback();
            }
            throw $this->_abortBuild($e);
        }

        if ($ownTransaction) {
            $this->commit();
        }

        $this->reset();
        $this->count = $inserted;

        return $inserted;
    }

    /**
     * Replace method to add new row
     *
     * @param string $tableName  The name of the table.
     * @param array  $insertData Data containing information for inserting into the DB.
     *
     * @return bool Boolean indicating whether the insert query was completed successfully.
     * @throws Exception
     */
    public function replace($tableName, $insertData)
    {
        return $this->_buildInsert($tableName, $insertData, 'REPLACE');
    }

    /**
     * A convenient function that returns TRUE if exists at least an element that
     * satisfy the where condition specified calling the "where" method before this one.
     *
     * @param string $tableName The name of the database table to work with.
     *
     * @return bool
     * @throws Exception
     */
    public function has($tableName)
    {
        $this->getOne($tableName, '1');
        return $this->count >= 1;
    }

    /**
     * Update query. Be sure to first call the "where" method.
     *
     * @param string $tableName The name of the database table to work with.
     * @param array  $tableData Array of data to update the desired row.
     * @param int    $numRows   Limit on the number of rows that can be updated.
     *
     * @return bool
     * @throws Exception
     */
    public function update($tableName, $tableData, $numRows = null)
    {
        if ($this->isSubQuery) {
            return;
        }

        $this->_query = "UPDATE " . self::$prefix . $tableName;

        $stmt = $this->_buildQuery($numRows, $tableData);
        $status = $this->_executeStatement($stmt);
        $this->count = $stmt->affected_rows;
        $this->_closeStatement($stmt);
        $this->reset();

        return $status;
    }

    /**
     * Delete query. Call the "where" method first.
     * For better error handling, we can make use of exceptions. 
     * This will allow the caller to handle the error in a more specific way, including providing more specific error messages.
     *
     * @param string    $tableName   The name of the database table to work with.
     * @param int|array $numRows     Array to define SQL limit in format Array ($offset, $count)
     *                               or only $count
     *
     * @return bool Indicates success. 0 or 1.
     * @throws Exception
     */
    public function delete($tableName, $numRows = null)
    {
        if ($this->isSubQuery) {
            throw new Exception('Delete function cannot be used within a subquery context.');
        }

        $table = self::$prefix . $tableName;

        if (count($this->_join)) {
            $this->_query = "DELETE " . preg_replace('/.* (.*)/', '$1', $table) . " FROM " . $table;
        } else {
            $this->_query = "DELETE FROM " . $table;
        }

        $stmt = $this->_buildQuery($numRows);

        // _executeStatement() records the error before it is read, and the builder state
        // is reset on the failure path too so it cannot leak into the next query.
        $status = $this->_executeStatement($stmt);
        $this->count = $stmt->affected_rows;
        $error = $this->_stmtError;
        $errno = $this->_stmtErrno;
        $this->_closeStatement($stmt);
        $this->reset();

        if (!$status) {
            $this->_stmtError = $error;
            $this->_stmtErrno = $errno;
            throw new Exception('Failed to execute delete operation: ' . $error, (int) $errno);
        }

        return true;
    }

    /**
     * This method allows you to specify multiple (method chaining optional) AND WHERE statements for SQL queries.
     *
     * @uses $MySqliDb->where('id', 7)->where('title', 'MyTitle');
     *
     * @param string $whereProp  The name of the database field, or a complete raw condition
     *                           when no value is given. Written into the query as it is.
     * @param mixed  $whereValue The value to compare with. Always bound, never interpreted.
     *                           An array is only accepted for IN / BETWEEN, or as the bind
     *                           values of a raw condition that has its own ? placeholders.
     * @param string $operator   Comparison operator from a fixed list. Default is =
     * @param string $cond       Condition of where statement (OR, AND)
     *
     * @return MysqliDb
     * @throws Exception
     */
    public function where($whereProp, $whereValue = new MysqliDbNoValue(), $operator = '=', $cond = 'AND')
    {
        // Array(operator => value), e.g. where('id', Array('>=' => 50)), is only read as
        // such when $allowOperatorInValue is on: request data can produce that shape too.
        // A numerically indexed array is *not* this form: it carries bind values for a raw
        // condition such as where('(id = ? or id = ?)', Array(6, 2)).
        list($whereValue, $operator) = $this->_operatorFromValue($whereValue, $operator, 'where');
        $cond = $this->_checkConjunction($cond);

        if (count($this->_where) == 0) {
            $cond = '';
        }

        $this->_where[] = array($cond, $whereProp, $operator, $whereValue);
        return $this;
    }

    /**
     * This function store update column's name and column name of the
     * autoincrement column
     *
     * @param array  $updateColumns Variable with values
     * @param string $lastInsertId  Variable value
     *
     * @return MysqliDb
     */
    public function onDuplicate($updateColumns, $lastInsertId = null)
    {
        $this->_lastInsertId = $lastInsertId;
        $this->_updateColumns = $updateColumns;
        return $this;
    }

    /**
     * This method allows you to specify multiple (method chaining optional) OR WHERE statements for SQL queries.
     *
     * @uses $MySqliDb->orWhere('id', 7)->orWhere('title', 'MyTitle');
     *
     * @param string $whereProp  The name of the database field.
     * @param mixed  $whereValue The value of the database field.
     * @param string $operator   Comparison operator. Default is =
     *
     * @return MysqliDb
     */
    public function orWhere($whereProp, $whereValue = new MysqliDbNoValue(), $operator = '=')
    {
        return $this->where($whereProp, $whereValue, $operator, 'OR');
    }

    /**
     * This method allows you to specify multiple (method chaining optional) AND HAVING statements for SQL queries.
     *
     * @uses $MySqliDb->having('SUM(tags) > 10')
     *
     * @param string $havingProp  The name of the database field.
     * @param mixed  $havingValue The value of the database field.
     * @param string $operator    Comparison operator. Default is =
     *
     * @param string $cond
     *
     * @return MysqliDb
     */

    public function having($havingProp, $havingValue = new MysqliDbNoValue(), $operator = '=', $cond = 'AND')
    {
        // Array(operator => value) is only read as such when $allowOperatorInValue is on.
        // A numerically indexed array carries bind values instead and is left alone.
        list($havingValue, $operator) = $this->_operatorFromValue($havingValue, $operator, 'having');
        $cond = $this->_checkConjunction($cond);

        if (count($this->_having) == 0) {
            $cond = '';
        }

        $this->_having[] = array($cond, $havingProp, $operator, $havingValue);
        return $this;
    }

    /**
     * This method allows you to specify multiple (method chaining optional) OR HAVING statements for SQL queries.
     *
     * @uses $MySqliDb->orHaving('SUM(tags) > 10')
     *
     * @param string $havingProp  The name of the database field.
     * @param mixed  $havingValue The value of the database field.
     * @param string $operator    Comparison operator. Default is =
     *
     * @return MysqliDb
     */
    public function orHaving($havingProp, $havingValue = new MysqliDbNoValue(), $operator = '=')
    {
        return $this->having($havingProp, $havingValue, $operator, 'OR');
    }

    /**
     * This method allows you to concatenate joins for the final SQL statement.
     *
     * @uses $MySqliDb->join('table1', 'field1 <> field2', 'LEFT')
     *
     * @param string $joinTable     The name of the table.
     * @param string $joinCondition the condition.
     * @param string $joinType      'LEFT', 'INNER' etc.
     *
     * @throws Exception
     * @return MysqliDb
     */
    public function join($joinTable, $joinCondition, $joinType = '')
    {
        $allowedTypes = array('LEFT', 'RIGHT', 'OUTER', 'INNER', 'LEFT OUTER', 'RIGHT OUTER', 'NATURAL');
        // Cast explicitly: passing null to trim() is deprecated as of PHP 8.1, and callers
        // routinely forward a nullable config value here.
        $joinType = strtoupper(trim((string) $joinType));

        if ($joinType && !in_array($joinType, $allowedTypes)) {
            throw new Exception('Wrong JOIN type: ' . $joinType);
        }

        if (!is_object($joinTable)) {
            $joinTable = self::$prefix . $joinTable;
        }

        $this->_join[] = array($joinType, $joinTable, $joinCondition);

        return $this;
    }


    /**
     * This is a basic method which allows you to import raw .CSV data into a table
     * Please check out http://dev.mysql.com/doc/refman/5.7/en/load-data.html for a valid .csv file.
     *
     * @author Jonas Barascu (Noneatme)
     *
     * @param string $importTable    The database table where the data will be imported into.
     * @param string $importFile     The file to be imported. Please use double backslashes \\ and make sure you
     * @param string $importSettings An Array defining the import settings as described in the README.md
     *
     * @return boolean
     * @throws Exception
     */
    public function loadData($importTable, $importFile, $importSettings = null)
    {
        // We have to check if the file exists
        if (!file_exists($importFile)) {
            // Throw an exception
            throw new Exception("importCSV -> importFile " . $importFile . " does not exists!");
        }

        // Define the default values
        // We will merge it later
        $settings = array("fieldChar" => ';', "lineChar" => PHP_EOL, "linesToIgnore" => 1);

        // Check the import settings
        if (gettype($importSettings) == "array") {
            // Merge the default array with the custom one
            $settings = array_merge($settings, $importSettings);
        }

        // Add the prefix to the import table
        $table = $this->_quoteTableName($importTable);

        // Add 1 more slash to every slash so maria will interpret it as a path
        $importFile = str_replace("\\", "\\\\", $importFile);

        // Switch between LOAD DATA and LOAD DATA LOCAL
        $loadDataLocal = isset($settings["loadDataLocal"]) ? 'LOCAL' : '';

        // The statement below has to run unprepared, so every interpolated value is
        // escaped explicitly. Without this a caller-supplied filename or delimiter can
        // terminate the string literal and inject arbitrary SQL.
        $sqlSyntax = sprintf(
            'LOAD DATA %s INFILE \'%s\' INTO TABLE %s',
            $loadDataLocal,
            $this->escape($importFile),
            $table
        );

        // FIELDS
        $sqlSyntax .= sprintf(' FIELDS TERMINATED BY \'%s\'', $this->escape($settings["fieldChar"]));
        if (isset($settings["fieldEnclosure"])) {
            $sqlSyntax .= sprintf(' ENCLOSED BY \'%s\'', $this->escape($settings["fieldEnclosure"]));
        }

        // LINES
        $sqlSyntax .= sprintf(' LINES TERMINATED BY \'%s\'', $this->escape($settings["lineChar"]));
        if (isset($settings["lineStarting"])) {
            $sqlSyntax .= sprintf(' STARTING BY \'%s\'', $this->escape($settings["lineStarting"]));
        }

        // IGNORE LINES
        $sqlSyntax .= sprintf(' IGNORE %d LINES', (int) $settings["linesToIgnore"]);

        // Execute the query unprepared because LOAD DATA only works with unprepared statements.
        $result = $this->queryUnprepared($sqlSyntax);

        // Are there rows modified?
        // Let the user know if the import failed / succeeded
        return (bool) $result;
    }

    /**
     * This method is useful for importing XML files into a specific table.
     * Check out the LOAD XML syntax for your MySQL server.
     *
     * @author Jonas Barascu
     *
     * @param  string $importTable    The table in which the data will be imported to.
     * @param  string $importFile     The file which contains the .XML data.
     * @param  string $importSettings An Array defining the import settings as described in the README.md
     *
     * @return boolean Returns true if the import succeeded, false if it failed.
     * @throws Exception
     */
    public function loadXml($importTable, $importFile, $importSettings = null)
    {
        // We have to check if the file exists
        if (!file_exists($importFile)) {
            // Does not exists
            throw new Exception("loadXml: Import file does not exists");
        }

        // Create default values
        $settings             = array("linesToIgnore" => 0);

        // Check the import settings
        if (gettype($importSettings) == "array") {
            $settings = array_merge($settings, $importSettings);
        }

        // Add the prefix to the import table
        $table = $this->_quoteTableName($importTable);

        // Add 1 more slash to every slash so maria will interpret it as a path
        $importFile = str_replace("\\", "\\\\", $importFile);

        // Runs unprepared, so interpolated values are escaped explicitly. See loadData().
        $sqlSyntax = sprintf(
            'LOAD XML INFILE \'%s\' INTO TABLE %s',
            $this->escape($importFile),
            $table
        );

        // FIELDS
        if (isset($settings["rowTag"])) {
            $sqlSyntax .= sprintf(' ROWS IDENTIFIED BY \'%s\'', $this->escape($settings["rowTag"]));
        }

        // IGNORE LINES
        $sqlSyntax .= sprintf(' IGNORE %d LINES', (int) $settings["linesToIgnore"]);

        // Exceute the query unprepared because LOAD XML only works with unprepared statements.
        $result = $this->queryUnprepared($sqlSyntax);

        // Are there rows modified?
        // Let the user know if the import failed / succeeded
        return (bool) $result;
    }

    /**
     * This method allows you to specify multiple (method chaining optional) ORDER BY statements for SQL queries.
     *
     * @uses $MySqliDb->orderBy('id', 'desc')->orderBy('name', 'desc', '^[a-z]')->orderBy('name', 'desc');
     *
     * @param string|MysqliDbExpression $orderByField A column name (or comma separated column
     *                                                names), "RAND ()", or $db->func('...') for
     *                                                any other SQL expression.
     * @param string $orderbyDirection
     * @param mixed  $customFieldsOrRegExp Array with fieldset for ORDER BY FIELD() ordering or string with regular expression for ORDER BY REGEXP ordering
     *
     * @return MysqliDb
     * @throws Exception
     */
    public function orderBy($orderByField, $orderbyDirection = "DESC", $customFieldsOrRegExp = null)
    {
        $allowedDirection = array("ASC", "DESC");
        // Cast explicitly: passing null to trim() is deprecated as of PHP 8.1.
        $orderbyDirection = strtoupper(trim((string) $orderbyDirection));
        $orderByField = $this->_sortExpression($orderByField, 'orderBy');

        // Add table prefix to orderByField if needed.
        //FIXME: We are adding prefix only if table is enclosed into `` to distinguish aliases
        // from table names
        $orderByField = preg_replace('/(\`)([`a-zA-Z0-9_]*\.)/', '\1' . self::$prefix . '\2', $orderByField);


        if (empty($orderbyDirection) || !in_array($orderbyDirection, $allowedDirection)) {
            throw new Exception('Wrong order direction: ' . $orderbyDirection);
        }

        if (is_array($customFieldsOrRegExp)) {
            foreach ($customFieldsOrRegExp as $key => $value) {
                $customFieldsOrRegExp[$key] = preg_replace("/[^\x80-\xff-a-z0-9\.\(\),_` ]+/i", '', $value);
            }
            $orderByField = 'FIELD (' . $orderByField . ', "' . implode('","', $customFieldsOrRegExp) . '")';
        } elseif (is_string($customFieldsOrRegExp)) {
            // The expression is inlined into the query, so it has to be escaped. It used
            // to be concatenated verbatim, which let a caller-supplied pattern break out
            // of the string literal.
            $orderByField = $orderByField . " REGEXP '" . $this->escape($customFieldsOrRegExp) . "'";
        } elseif ($customFieldsOrRegExp !== null) {
            throw new Exception('Wrong custom field or Regular Expression: ' . (is_scalar($customFieldsOrRegExp) ? $customFieldsOrRegExp : gettype($customFieldsOrRegExp)));
        }

        $this->_orderBy[$orderByField] = $orderbyDirection;
        return $this;
    }

    /**
     * This method allows you to specify multiple (method chaining optional) GROUP BY statements for SQL queries.
     *
     * @uses $MySqliDb->groupBy('name');
     *
     * @param string|MysqliDbExpression $groupByField A column name (or comma separated column
     *                                                names), or $db->func('...') for any
     *                                                other SQL expression.
     *
     * @return MysqliDb
     */
    public function groupBy($groupByField)
    {
        $this->_groupBy[] = $this->_sortExpression($groupByField, 'groupBy');
        return $this;
    }


    /**
     * This method sets the current table lock method.
     *
     * @author Jonas Barascu
     *
     * @param  string $method The table lock method. Can be READ or WRITE.
     *
     * @throws Exception
     * @return MysqliDb
     */
    public function setLockMethod($method)
    {
        $method = strtoupper(trim((string) $method));

        // NB: this used to read `case "READ" || "WRITE":`, which evaluates to `case true:`
        // and therefore accepted every non-empty string.
        if ($method !== 'READ' && $method !== 'WRITE') {
            throw new Exception("Bad lock type: Can be either READ or WRITE");
        }

        $this->_tableLockMethod = $method;

        return $this;
    }

    /**
     * Locks a table for R/W action.
     *
     * @author Jonas Barascu
     *
     * @param string|array $table The table to be locked. Can be a table or a view.
     *
     * @return bool if succeeded;
     * @throws Exception
     */
    public function lock($table)
    {
        $tables = is_array($table) ? $table : array($table);

        $locks = array();
        foreach ($tables as $value) {
            if (!is_string($value)) {
                continue;
            }

            // "name" or "name [AS] alias". LOCK TABLES cannot be prepared, so the names
            // are validated and quoted rather than concatenated as given.
            if (!preg_match('/^\s*(`[^`\x00]+`|[A-Za-z0-9_$\x80-\xff.]+)(?:\s+(?:AS\s+)?(`[^`\x00]+`|[A-Za-z0-9_$\x80-\xff]+))?\s*$/iD', $value, $m)) {
                throw new Exception("Lock failed: invalid table name");
            }

            $lock = $this->_quoteTableName($m[1]);
            if (isset($m[2]) && $m[2] !== '') {
                $lock .= " AS " . $this->_quoteIdentifier($m[2]);
            }

            // NB: comma placement used to be driven by the array *key*, which produced
            // invalid SQL for any array that was not sequentially indexed from zero.
            $locks[] = $lock . " " . $this->_tableLockMethod;
        }

        if (empty($locks)) {
            throw new Exception("Lock failed: no table name given");
        }

        $this->_query = "LOCK TABLES " . implode(", ", $locks);
        $description = implode(", ", $locks);

        // Execute the query unprepared because LOCK only works with unprepared statements.
        $result = $this->queryUnprepared($this->_query);
        $errno  = $this->mysqli()->errno;

        // Reset the query
        $this->reset();

        if (!$result) {
            throw new Exception("Locking of table " . $description . " failed", $errno);
        }

        $this->_tablesLocked = true;

        // We can't return ourself because if one table gets locked, all other ones get unlocked!
        return true;
    }

    /**
     * Unlocks all tables in a database.
     * Also commits transactions.
     *
     * @author Jonas Barascu
     * @return MysqliDb
     * @throws Exception
     */
    public function unlock()
    {
        // Build the query
        $this->_query = "UNLOCK TABLES";

        // Execute the query unprepared because UNLOCK and LOCK only works with unprepared statements.
        $result = $this->queryUnprepared($this->_query);
        $errno  = $this->mysqli()->errno;

        // Reset the query
        $this->reset();
        $this->_tablesLocked = false;

        if (!$result) {
            throw new Exception("Unlocking of tables failed", $errno);
        }

        return $this;
    }


    /**
     * This methods returns the ID of the last inserted item
     *
     * @return int The last inserted item ID.
     * @throws Exception
     */
    public function getInsertId()
    {
        return $this->mysqli()->insert_id;
    }

    /**
     * Escape harmful characters which might affect a query.
     *
     * @param string $str The string to escape.
     *
     * @return string The escaped string.
     * @throws Exception
     */
    public function escape($str)
    {
        if ($str === null) {
            return null;
        }

        // Cast explicitly: passing a non-string to real_escape_string() is deprecated
        // since PHP 8.1. The previous truthiness check also skipped "0" and 0.
        return $this->mysqli()->real_escape_string((string) $str);
    }

    /**
     * Quote a table or column name so it can safely be inlined into a query.
     *
     * @param string $identifier
     *
     * @return string
     * @throws Exception
     */
    protected function _escapeIdentifier($identifier)
    {
        return $this->_quoteIdentifier($identifier);
    }

    /**
     * Quote a column or table name as a MySQL identifier.
     *
     * Each dot separated part is wrapped in backticks, with any backtick inside it
     * doubled, so the name cannot end its own quoting: `a`.`b`. A part that already
     * arrives wrapped in backticks is not wrapped twice. A name that is not a clean
     * dot separated list is quoted whole, as one (probably nonexistent) identifier.
     *
     * @param mixed $identifier
     *
     * @return string
     * @throws Exception
     */
    protected function _quoteIdentifier($identifier)
    {
        if (!is_string($identifier) && !is_int($identifier)) {
            throw new Exception('Invalid identifier: expected a name, got ' . gettype($identifier));
        }

        $identifier = (string) $identifier;

        if ($identifier === '' || strpos($identifier, "\0") !== false) {
            throw new Exception('Invalid identifier');
        }

        // Split "a.b" / "`a`.`b`" into its parts. Anything that does not parse cleanly
        // as dot separated names is kept whole and quoted as one single identifier.
        $parts = array();
        $offset = 0;
        $length = strlen($identifier);
        $separator = '';

        while (
            $offset < $length
            && preg_match('/\G(?:`((?:[^`]|``)+)`|([^.`]+))(\.|\z)/', $identifier, $m, 0, $offset)
        ) {
            $parts[] = $m[2] !== '' ? $m[2] : str_replace('``', '`', $m[1]);
            $separator = $m[3];
            $offset += strlen($m[0]);
        }

        if ($offset !== $length || $separator === '.') {
            $parts = array($identifier);
        }

        foreach ($parts as $i => $part) {
            $parts[$i] = '`' . str_replace('`', '``', $part) . '`';
        }

        return implode('.', $parts);
    }

    /**
     * Quote a table name, adding the table prefix unless the name is schema qualified
     * (the same rule get() applies).
     *
     * @param mixed $table
     *
     * @return string
     * @throws Exception
     */
    protected function _quoteTableName($table)
    {
        if (is_string($table) && strpos($table, '.') === false && self::$prefix !== null && self::$prefix !== '') {
            $quoted = strlen($table) > 2 && $table[0] === '`' && substr($table, -1) === '`';
            $table = self::$prefix . ($quoted ? substr($table, 1, -1) : $table);
        }

        return $this->_quoteIdentifier($table);
    }

    /**
     * Pattern for one plain column reference: name, table.name or schema.table.name,
     * each part optionally quoted with backticks.
     */
    const IDENTIFIER_PATTERN = '(?:[A-Za-z0-9_$\x80-\xff]+|`[^`\x00]+`)(?:\s*\.\s*(?:[A-Za-z0-9_$\x80-\xff]+|`[^`\x00]+`)){0,2}';

    /**
     * Validate what orderBy() / groupBy() were given.
     *
     * A string has to be a plain column reference (or a comma separated list of them).
     * It used to be "sanitised" by a character filter that let nearly everything through,
     * including whole subqueries, which made a sort or group parameter taken from the
     * request a way to read other tables. Anything richer than a column name now has to
     * be passed as $db->func('...'), which only application code can produce.
     *
     * @param mixed  $field
     * @param string $method Name of the calling method, for the error message.
     *
     * @return string
     * @throws Exception
     */
    protected function _sortExpression($field, $method)
    {
        if ($field instanceof MysqliDbExpression && $field->type === MysqliDbExpression::FUNC) {
            if (!empty($field->params)) {
                throw $this->_abortBuild(new Exception($method . '(): bind parameters are not supported here'));
            }
            return $field->sql;
        }

        if (is_string($field)) {
            $field = trim($field);

            if (preg_match('/^rand\s*\(\s*\)$/i', $field)) {
                return $field;
            }

            if (preg_match('/^' . self::IDENTIFIER_PATTERN . '(?:\s*,\s*' . self::IDENTIFIER_PATTERN . ')*$/D', $field)) {
                return $field;
            }
        }

        throw $this->_abortBuild(new Exception(
            $method . '(): only plain column names are accepted as a string. '
                . 'Wrap an SQL expression in $db->func(), e.g. ' . $method . "(\$db->func('LENGTH(name)'))."
        ));
    }

    /**
     * Probe the connection, to keep it open on long-running scripts.
     *
     * mysqli::ping() is deprecated as of PHP 8.4: the reconnect feature it existed for
     * was dropped in PHP 8.2, which left it as a plain round trip to the server. The
     * cheapest such round trip is used here instead, so the method keeps working on
     * PHP 8.4+ without emitting a deprecation. "DO" evaluates its argument and returns
     * no result set, so there is nothing to free afterwards.
     *
     * A connection that cannot be established still throws, as before; a connection
     * that is established but no longer usable reports false.
     *
     * @return bool True if connection is up
     * @throws Exception
     */
    public function ping()
    {
        $mysqli = $this->mysqli();

        $result = $this->_muteMysqliError(function () use ($mysqli) {
            return $mysqli->query('DO 1');
        });

        return $result !== false;
    }

    /**
     * This method is needed for prepared statements. They require
     * the data type of the field to be bound with "i" s", etc.
     * This function takes the input, determines what type it is,
     * and then updates the param_type.
     *
     * @param mixed $item Input to determine the type.
     *
     * @return string The joined parameter types.
     */
    protected function _determineType($item)
    {
        switch (gettype($item)) {
            case 'NULL':
            case 'string':
                return 's';

            case 'boolean':
            case 'integer':
                return 'i';

            case 'double':
                return 'd';
        }

        // Returning '' here used to desynchronise the type string from the number of
        // bound values, which surfaces much later as an opaque bind_param() error.
        // gettype() never returns 'blob', so there was never a 'b' case to hit.
        throw new Exception('Unsupported bind parameter type: ' . gettype($item));
    }

    /**
     * Helper function to add variables into bind parameters array
     *
     * @param string Variable value
     */
    protected function _bindParam($value)
    {
        $this->_bindParams[0] .= $this->_determineType($value);
        array_push($this->_bindParams, $value);
    }

    /**
     * Helper function to add variables into bind parameters array in bulk
     *
     * @param array $values Variable with values
     */
    protected function _bindParams($values)
    {
        foreach ($values as $value) {
            $this->_bindParam($value);
        }
    }

    /**
     * Helper function to add variables into bind parameters array and will return
     * its SQL part of the query according to operator in ' $operator ?' or
     * ' $operator ($subquery) ' formats
     *
     * @param string $operator
     * @param mixed  $value Variable with values
     *
     * @return string
     */
    protected function _buildPair($operator, $value)
    {
        if (!is_object($value)) {
            $this->_bindParam($value);
            return ' ' . $operator . ' ? ';
        }

        if (!$value instanceof MysqliDb) {
            throw new Exception('Only MysqliDb subquery objects can be used as a value, got ' . get_class($value));
        }

        $subQuery = $value->getSubQuery();
        $this->_bindParams($subQuery['params']);

        return " " . $operator . " (" . $subQuery['query'] . ") " . $subQuery['alias'];
    }

    /**
     * Inline a subquery without its alias, for contexts such as IN (...) and EXISTS (...)
     * where a trailing alias would be a syntax error.
     *
     * @param MysqliDb $value
     *
     * @return string The parenthesised subquery.
     * @throws Exception
     */
    protected function _buildSubQueryExpression($value)
    {
        if (!$value instanceof MysqliDb) {
            throw new Exception('Only MysqliDb subquery objects can be used as a subquery value');
        }

        $subQuery = $value->getSubQuery();
        $this->_bindParams($subQuery['params']);

        return '(' . trim($subQuery['query']) . ')';
    }

    /**
     * Internal function to build and execute INSERT/REPLACE calls
     *
     * @param string $tableName  The name of the table.
     * @param array  $insertData Data containing information for inserting into the DB.
     * @param string $operation  Type of operation (INSERT, REPLACE)
     *
     * @return bool Boolean indicating whether the insert query was completed successfully.
     * @throws Exception
     */
    private function _buildInsert($tableName, $insertData, $operation)
    {
        if ($this->isSubQuery) {
            return;
        }

        $this->_query = $operation . " " . implode(' ', $this->_queryOptions) . " INTO " . self::$prefix . $tableName;
        $stmt = $this->_buildQuery(null, $insertData);
        $status = $this->_executeStatement($stmt);
        $haveOnDuplicate = !empty($this->_updateColumns);

        $affectedRows = $stmt->affected_rows;
        $insertId = $stmt->insert_id;
        $this->_closeStatement($stmt);
        $this->reset();
        $this->count = $affectedRows;

        if ($affectedRows < 1) {
            // in case of onDuplicate() usage, if no rows were inserted
            if ($status && $haveOnDuplicate) {
                return true;
            }
            return false;
        }

        if ($insertId > 0) {
            return $insertId;
        }

        return true;
    }

    /**
     * Abstraction method that will compile the WHERE statement,
     * any passed update data, and the desired rows.
     * It then builds the SQL query.
     *
     * @param int|array $numRows     Array to define SQL limit in format Array ($offset, $count)
     *                               or only $count
     * @param array     $tableData   Should contain an array of data for updating the database.
     *
     * @return mysqli_stmt|bool Returns the $stmt object.
     * @throws Exception
     */
    protected function _buildQuery($numRows = null, $tableData = null)
    {
        $this->_clearStatementError();

        try {
            $this->_buildJoin();
            $this->_buildInsertQuery($tableData);
            $this->_buildCondition('WHERE', $this->_where);
            if ($this->_withTotalCount) {
                $this->_countParts = array($this->_query, $this->_bindParams);
            }
            $this->_buildGroupBy();
            $this->_buildCondition('HAVING', $this->_having);
            $this->_buildOrderBy();
            $this->_buildLimit($numRows);
            $this->_buildOnDuplicate($tableData);
        } catch (Exception $e) {
            // A query that cannot be built is abandoned as a whole. Leaving its
            // conditions in place would attach them to the next query on this object.
            throw $this->_abortBuild($e);
        }

        if ($this->_forUpdate) {
            $this->_query .= ' FOR UPDATE';
        }
        if ($this->_lockInShareMode) {
            $this->_query .= ' LOCK IN SHARE MODE';
        }

        $this->_lastQuery = $this->replacePlaceHolders($this->_query, $this->_bindParams);

        if ($this->isSubQuery) {
            return;
        }

        // Prepare query
        $stmt = $this->_prepareQuery();

        // Bind parameters to statement if any
        if (count($this->_bindParams) > 1) {
            call_user_func_array(array($stmt, 'bind_param'), $this->refValues($this->_bindParams));
        }

        return $stmt;
    }

    /**
     * This helper method takes care of prepared statements' "bind_result method
     * , when the number of variables to pass is unknown.
     *
     * @param mysqli_stmt $stmt Equal to the prepared statement object.
     *                          The parameter is intentionally not type hinted so the
     *                          query builder can be exercised with a stub statement in
     *                          unit tests; mysqli_stmt cannot be instantiated without a
     *                          live connection.
     *
     * @return array|string The results of the SQL fetch.
     * @throws Exception
     */
    protected function _dynamicBindResults($stmt)
    {
        $parameters = array();
        $results = array();
        /**
         * @see http://php.net/manual/en/mysqli-result.fetch-fields.php
         */
        $mysqlLongType = 252;
        $shouldStoreResult = false;

        $meta = $stmt->result_metadata();

        // No result metadata means the query produced no result set: most likely an
        // update/insert/delete. Close the statement before returning, otherwise every
        // write leaks one and long running scripts hit max_prepared_stmt_count.
        // (The original also dereferenced $meta below when sqlstate was falsy.)
        if (!$meta) {
            $this->_closeStatement($stmt);
            return array();
        }

        $row = array();
        while ($field = $meta->fetch_field()) {
            if ($field->type == $mysqlLongType) {
                $shouldStoreResult = true;
            }

            if ($this->_nestJoin && $field->table != $this->_tableName) {
                $field->table = substr($field->table, strlen(self::$prefix));
                $row[$field->table][$field->name] = null;
                $parameters[] = &$row[$field->table][$field->name];
            } else {
                $row[$field->name] = null;
                $parameters[] = &$row[$field->name];
            }
        }

        // avoid out of memory bug in php 5.2 and 5.3. Mysqli allocates lot of memory for long*
        // and blob* types. So to avoid out of memory issues store_result is used
        // https://github.com/joshcam/PHP-MySQLi-Database-Class/pull/119
        if ($shouldStoreResult) {
            $stmt->store_result();
        }

        call_user_func_array(array($stmt, 'bind_result'), $parameters);

        $this->totalCount = 0;
        $this->count = 0;

        while ($stmt->fetch()) {
            if ($this->returnType == 'object') {
                $result = new stdClass();
                foreach ($row as $key => $val) {
                    if (is_array($val)) {
                        $result->$key = new stdClass();
                        foreach ($val as $k => $v) {
                            $result->$key->$k = $v;
                        }
                    } else {
                        $result->$key = $val;
                    }
                }
            } else {
                $result = array();
                foreach ($row as $key => $val) {
                    if (is_array($val)) {
                        foreach ($val as $k => $v) {
                            $result[$key][$k] = $v;
                        }
                    } else {
                        $result[$key] = $val;
                    }
                }
            }
            $this->count++;
            if ($this->_mapKey) {
                // A NULL in the mapped column would be used as an array offset, which PHP
                // deprecated in 8.5. PHP has always folded a null key to the empty string,
                // so the same key is produced explicitly here and the row still lands where
                // it used to. A column that is missing altogether is left alone: that is a
                // caller error, and its undefined-key warning should keep surfacing.
                $mapKey = $row[$this->_mapKey];
                if ($mapKey === null) {
                    $mapKey = '';
                }

                if (count($row) < 3 && $this->returnType == 'object') {
                    $res = new ArrayIterator($result);
                    $res->seek($res->count() - 1);
                    $results[$mapKey] = $res->current();
                } else $results[$mapKey] = count($row) > 2 ? $result : end($result);
            } else {
                array_push($results, $result);
            }
        }

        if ($shouldStoreResult) {
            $stmt->free_result();
        }

        $this->_closeStatement($stmt);

        // stored procedures sometimes can return more then 1 resultset
        if ($this->mysqli()->more_results()) {
            $this->mysqli()->next_result();
        }

        if (in_array('SQL_CALC_FOUND_ROWS', $this->_queryOptions)) {
            $result = $this->mysqli()->query('SELECT FOUND_ROWS()');
            if ($result !== false) {
                $totalCount = $result->fetch_row();
                $this->totalCount = isset($totalCount[0]) ? (int) $totalCount[0] : 0;
                $result->free();
            }
        }

        if ($this->returnType == 'json') {
            return json_encode($results);
        }

        return $results;
    }

    /**
     * Insert/Update query helper
     *
     * @param array $tableData
     * @param array $tableColumns
     * @param bool  $isInsert INSERT operation flag
     *
     * @throws Exception
     */
    public function _buildDataPairs($tableData, $tableColumns, $isInsert)
    {
        foreach ($tableColumns as $column) {
            if (!array_key_exists($column, $tableData)) {
                throw new Exception("No value given for column '" . $column . "'");
            }

            $value = $tableData[$column];

            // Column names come from array keys, which applications routinely fill from
            // request data. They are always emitted as quoted identifiers.
            $quotedColumn = $this->_quoteIdentifier($column);

            if (!$isInsert) {
                $this->_query .= $quotedColumn . " = ";
            }

            // Subquery value
            if ($value instanceof MysqliDb) {
                $this->_query .= $this->_buildPair("", $value) . ", ";
                continue;
            }

            // SQL the developer asked for through func(), now(), inc(), dec() or not()
            if ($value instanceof MysqliDbExpression) {
                switch ($value->type) {
                    case MysqliDbExpression::INCREMENT:
                        $this->_query .= $quotedColumn . $value->sql . ", ";
                        break;
                    case MysqliDbExpression::FUNC:
                        $this->_query .= $value->sql . ", ";
                        if (!empty($value->params)) {
                            $this->_bindParams($value->params);
                        }
                        break;
                    case MysqliDbExpression::NEGATE:
                        $this->_query .= "!" . ($value->sql === '' ? $quotedColumn : $this->_quoteIdentifier($value->sql)) . ", ";
                        break;
                    default:
                        throw new Exception("Wrong operation");
                }
                continue;
            }

            // A plain array is never SQL. It used to be: array('[F]' => ...) and friends
            // were inlined verbatim, and a decoded JSON body can contain exactly that.
            if (is_array($value)) {
                throw new Exception(
                    "An array was given as the value of column '" . $column . "'. Use \$db->func(), "
                        . "\$db->now(), \$db->inc(), \$db->dec() or \$db->not() for SQL expressions."
                );
            }

            // Simple value
            $this->_bindParam($value);
            $this->_query .= '?, ';
        }
        $this->_query = rtrim($this->_query, ', ');
    }

    /**
     * Helper function to add variables into the query statement
     *
     * @param array $tableData Variable with values
     *
     * @throws Exception
     */
    protected function _buildOnDuplicate($tableData)
    {
        if (is_array($this->_updateColumns) && !empty($this->_updateColumns)) {
            $this->_query .= " ON DUPLICATE KEY UPDATE ";
            if ($this->_lastInsertId) {
                $idColumn = $this->_quoteIdentifier($this->_lastInsertId);
                $this->_query .= $idColumn . "=LAST_INSERT_ID (" . $idColumn . "), ";
            }

            foreach ($this->_updateColumns as $key => $val) {
                // skip all params without a value
                if (is_numeric($key)) {
                    $this->_updateColumns[$val] = '';
                    unset($this->_updateColumns[$key]);
                } else {
                    $tableData[$key] = $val;
                }
            }
            $this->_buildDataPairs($tableData, array_keys($this->_updateColumns), false);
        }
    }

    /**
     * Abstraction method that will build an INSERT or UPDATE part of the query
     *
     * @param array $tableData
     *
     * @throws Exception
     */
    protected function _buildInsertQuery($tableData)
    {
        if (!is_array($tableData)) {
            return;
        }

        // NB: this used to be '/^[INSERT|REPLACE]/', a character class rather than an
        // alternation, so it matched any query starting with one of those letters.
        $isInsert = (bool) preg_match('/^\s*(INSERT|REPLACE)\b/i', $this->_query);
        $dataColumns = array_keys($tableData);
        if ($isInsert) {
            if (isset($dataColumns[0]))
                $this->_query .= ' (' . implode(', ', array_map(array($this, '_quoteIdentifier'), $dataColumns)) . ') ';
            $this->_query .= ' VALUES (';
        } else {
            $this->_query .= " SET ";
        }

        $this->_buildDataPairs($tableData, $dataColumns, $isInsert);

        if ($isInsert) {
            $this->_query .= ')';
        }
    }

    /**
     * Abstraction method that will build the part of the WHERE conditions
     *
     * @param string $operator
     * @param array  $conditions
     */
    protected function _buildCondition($operator, &$conditions)
    {
        if (empty($conditions)) {
            return;
        }

        //Prepare the where portion of the query
        $this->_query .= ' ' . $operator;

        foreach ($conditions as $cond) {
            list($concat, $varName, $operator, $val) = $cond;
            $this->_query .= " " . $concat . " " . $varName;
            $this->conditionToSql($operator, $val, $varName);
        }
    }

    /**
     * Abstraction method that will build the GROUP BY part of the WHERE statement
     *
     * @return void
     */
    protected function _buildGroupBy()
    {
        if (empty($this->_groupBy)) {
            return;
        }

        $this->_query .= " GROUP BY ";

        foreach ($this->_groupBy as $key => $value) {
            $this->_query .= $value . ", ";
        }

        $this->_query = rtrim($this->_query, ', ') . " ";
    }

    /**
     * Abstraction method that will build the LIMIT part of the WHERE statement
     *
     * @return void
     */
    protected function _buildOrderBy()
    {
        if (empty($this->_orderBy)) {
            return;
        }

        $this->_query .= " ORDER BY ";
        foreach ($this->_orderBy as $prop => $value) {
            if (strtolower(str_replace(" ", "", $prop)) == 'rand()') {
                $this->_query .= "rand(), ";
            } else {
                $this->_query .= $prop . " " . $value . ", ";
            }
        }

        $this->_query = rtrim($this->_query, ', ') . " ";
    }

    /**
     * Abstraction method that will build the LIMIT part of the WHERE statement
     *
     * @param int|array $numRows     Array to define SQL limit in format Array ($offset, $count)
     *                               or only $count
     *
     * @return void
     */
    protected function _buildLimit($numRows)
    {
        if (!isset($numRows)) {
            return;
        }

        if (is_array($numRows)) {
            $this->_query .= ' LIMIT ' . (int) $numRows[0] . ', ' . (int) $numRows[1];
        } else {
            $this->_query .= ' LIMIT ' . (int) $numRows;
        }
    }

    /**
     * Method attempts to prepare the SQL query
     * and throws an error if there was a problem.
     *
     * @return mysqli_stmt
     * @throws Exception
     */
    protected function _prepareQuery()
    {
        $mysqli = $this->mysqli();
        $query = $this->_query;
        $connection = $this->defConnectionName;

        $cacheable = $this->statementCacheSize > 0
            && !$this->_bypassStatementCache
            && is_string($query)
            && preg_match('/^\s*(?:SELECT|INSERT|UPDATE|DELETE|REPLACE)\b/i', $query);

        if ($cacheable && isset($this->_statementCache[$connection][$query])) {
            // Seen before: reuse the open statement and move it to the "recently used" end.
            $stmt = $this->_statementCache[$connection][$query];
            unset($this->_statementCache[$connection][$query]);
            $this->_statementCache[$connection][$query] = $stmt;

            if ($this->traceEnabled)
                $this->traceStartQ = microtime(true);
            return $stmt;
        }

        // Normalise the PHP 8.1+ exception mode into a false return so the reconnect
        // handling below stays reachable and the failure is reported with the query text.
        $stmt = $this->_muteMysqliError(static function () use ($mysqli, $query) {
            return $mysqli->prepare($query);
        });

        if ($stmt !== false) {
            if ($cacheable) {
                $this->_rememberStatement($connection, $query, $stmt);
            }
            if ($this->traceEnabled)
                $this->traceStartQ = microtime(true);
            return $stmt;
        }

        if ($mysqli->errno === 2006 && $this->autoReconnect === true && $this->autoReconnectCount === 0) {
            if ($this->_transaction_in_progress || $this->_tablesLocked) {
                $this->_connectionLostMidSession();
                $this->reset();
                throw new Exception(
                    'MySQL server has gone away while a transaction or table lock was open. '
                        . 'The server has rolled the transaction back and released the locks; nothing was committed.',
                    2006
                );
            }

            $this->connect($this->defConnectionName);
            $this->autoReconnectCount++;
            return $this->_prepareQuery();
        }

        $error = $this->_describeMysqliError($mysqli->error);
        $errno = $mysqli->errno;
        // Keep the statement available to the developer through getLastQuery() rather
        // than in the exception message, which applications often show or log verbatim.
        $this->_lastQuery = $query;
        $this->reset();

        if ($error === '') {
            $error = 'The query could not be prepared';
        }

        throw new Exception($this->includeQueryInErrors ? sprintf('%s query: %s', $error, $query) : $error, $errno);
    }

    /**
     * Execute a prepared statement, recording its error state.
     *
     * Works both when mysqli reports errors by returning false and when it throws
     * mysqli_sql_exception (the default since PHP 8.1).
     *
     * @param mysqli_stmt $stmt Passed by reference: a cached statement that turns out
     *                          to belong to a dead connection is replaced by a fresh one.
     *
     * @return bool True when the statement executed successfully.
     * @throws Exception
     */
    protected function _executeStatement(&$stmt)
    {
        $status = $this->_muteMysqliError(static function () use ($stmt) {
            return $stmt->execute();
        });

        // A statement taken from the cache never went through prepare(), which is where
        // a dead connection is normally noticed and replaced. Do the same here.
        if (!$status && !empty($this->_statementCache) && $this->_isCachedStatement($stmt)) {
            $errno = (int) $stmt->errno;
            if ($errno === 0 && $this->_lastMysqliException instanceof mysqli_sql_exception) {
                $errno = (int) $this->_lastMysqliException->getCode();
            }

            if ($errno === 2006) {
                $connection = $this->defConnectionName;
                $this->_forgetStatements($connection);

                if ($this->_transaction_in_progress || $this->_tablesLocked) {
                    $this->_connectionLostMidSession();
                    $this->reset();
                    throw new Exception(
                        'MySQL server has gone away while a transaction or table lock was open. '
                            . 'The server has rolled the transaction back and released the locks; nothing was committed.',
                        2006
                    );
                }

                if ($this->autoReconnect === true) {
                    $this->connect($connection);
                    $stmt = $this->_prepareQuery();
                    if (count($this->_bindParams) > 1) {
                        call_user_func_array(array($stmt, 'bind_param'), $this->refValues($this->_bindParams));
                    }

                    $retry = $stmt;
                    $status = $this->_muteMysqliError(static function () use ($retry) {
                        return $retry->execute();
                    });
                }
            }
        }

        $this->_stmtError = $status ? $stmt->error : $this->_describeMysqliError($stmt->error);
        $this->_stmtErrno = $stmt->errno;

        return (bool) $status;
    }

    /**
     * Forget the error recorded for the previously executed statement.
     *
     * Called when a new query starts so getLastError()/getLastErrno() can never report
     * a stale failure from an earlier query.
     *
     * @return void
     */
    protected function _clearStatementError()
    {
        $this->_stmtError = null;
        $this->_stmtErrno = 0;
    }

    /**
     * Release a statement once its results have been read, ignoring any error raised
     * while doing so. A statement held in the statement cache is kept open and only has
     * its result set freed; any other statement is closed.
     *
     * @param mysqli_stmt $stmt
     *
     * @return void
     */
    protected function _closeStatement($stmt)
    {
        if (!is_object($stmt)) {
            return;
        }

        if (!empty($this->_statementCache) && $this->_isCachedStatement($stmt)) {
            $this->_muteMysqliError(static function () use ($stmt) {
                return $stmt->free_result();
            });
            return;
        }

        $this->_muteMysqliError(static function () use ($stmt) {
            return $stmt->close();
        });
    }

    /**
     * Whether a statement is one of those held in the statement cache.
     *
     * @param mixed $stmt
     *
     * @return bool
     */
    protected function _isCachedStatement($stmt)
    {
        foreach ($this->_statementCache as $statements) {
            if (in_array($stmt, $statements, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Put a freshly prepared statement in the cache, closing the least recently used
     * one when the cache is full.
     *
     * @param string      $connection
     * @param string      $query
     * @param mysqli_stmt $stmt
     *
     * @return void
     */
    protected function _rememberStatement($connection, $query, $stmt)
    {
        if (!isset($this->_statementCache[$connection])) {
            $this->_statementCache[$connection] = array();
        }

        while (count($this->_statementCache[$connection]) >= (int) $this->statementCacheSize) {
            $oldest = array_shift($this->_statementCache[$connection]);
            $this->_muteMysqliError(static function () use ($oldest) {
                return $oldest->close();
            });
        }

        $this->_statementCache[$connection][$query] = $stmt;
    }

    /**
     * Close and drop every cached statement of a connection.
     *
     * @param string $connection
     *
     * @return void
     */
    protected function _forgetStatements($connection)
    {
        if (empty($this->_statementCache[$connection])) {
            unset($this->_statementCache[$connection]);
            return;
        }

        foreach ($this->_statementCache[$connection] as $stmt) {
            $this->_muteMysqliError(static function () use ($stmt) {
                return $stmt->close();
            });
        }

        unset($this->_statementCache[$connection]);
    }

    /**
     * Referenced data array is required by mysqli since PHP 5.3+
     *
     * @param array $arr
     *
     * @return array
     */
    protected function refValues(array &$arr)
    {
        // Reference in the function arguments are required for HHVM to work
        // https://github.com/facebook/hhvm/issues/5155
        // The old PHP 5.3 version guard here was dead code on any supported runtime.
        $refs = array();
        foreach ($arr as $key => $value) {
            $refs[$key] = &$arr[$key];
        }

        return $refs;
    }

    /**
     * Function to replace ? with variables from bind variable
     *
     * @param string $str
     * @param array  $vals
     *
     * @return string
     */
    protected function replacePlaceHolders($str, $vals)
    {
        $i = 1;
        $newStr = "";

        if (empty($vals)) {
            return $str;
        }

        // NB: this loop used to be `while ($pos = strpos(...))`, which stopped early when
        // a placeholder sat at offset 0, and it read past the end of $vals when the query
        // contained more question marks than bound values.
        while (($pos = strpos($str, "?")) !== false) {
            if (!array_key_exists($i, $vals)) {
                break;
            }

            $val = $vals[$i++];
            if (is_object($val)) {
                $val = '[object]';
            }
            if ($val === null) {
                $val = 'NULL';
            }
            if (is_bool($val)) {
                $val = (int) $val;
            }
            // The result is for reading, not for running, but a value must still not be
            // able to close its own quotes and make the string look like a different query.
            $val = strtr((string) $val, array("\\" => "\\\\", "'" => "\\'", "\0" => "\\0"));
            $newStr .= substr($str, 0, $pos) . "'" . $val . "'";
            $str = substr($str, $pos + 1);
        }
        $newStr .= $str;
        return $newStr;
    }

    /**
     * Method returns last executed query
     *
     * @return string
     */
    public function getLastQuery()
    {
        return $this->_lastQuery;
    }

    /**
     * Method returns mysql error
     *
     * @return string
     * @throws Exception
     */
    public function getLastError()
    {
        if (!isset($this->_mysqli[$this->defConnectionName])) {
            return "mysqli is null";
        }
        return trim($this->_stmtError . " " . $this->mysqli()->error);
    }

    /**
     * Method returns mysql error code
     *
     * @return int
     */
    public function getLastErrno()
    {
        return $this->_stmtErrno;
    }

    /**
     * Mostly internal method to get query and its params out of subquery object
     * after get() and getAll()
     *
     * @return array
     */
    public function getSubQuery()
    {
        if (!$this->isSubQuery) {
            return null;
        }

        array_shift($this->_bindParams);
        $val = array(
            'query' => $this->_query,
            'params' => $this->_bindParams,
            'alias' => isset($this->connectionsSettings[$this->defConnectionName]) ? $this->connectionsSettings[$this->defConnectionName]['host'] : null
        );
        $this->reset();
        return $val;
    }

    /* Helper functions */

    /**
     * Method returns generated interval function as a string
     *
     * @param string $diff interval in the formats:
     *                     "1", "-1d" or "- 1 day" -- For interval - 1 day
     *                     Supported intervals [s]econd, [m]inute, [h]hour, [d]day, [M]onth, [Y]ear
     *                     Default null;
     * @param string $func Initial date
     *
     * @return string
     * @throws Exception
     */
    public function interval($diff, $func = "NOW()")
    {
        $types = array("s" => "second", "m" => "minute", "h" => "hour", "d" => "day", "M" => "month", "Y" => "year");
        $incr = '+';
        $items = '';
        $type = 'd';

        if ($diff && preg_match('/([+-]?) ?([0-9]+) ?([a-zA-Z]?)/', $diff, $matches)) {
            if (!empty($matches[1])) {
                $incr = $matches[1];
            }

            if (!empty($matches[2])) {
                $items = $matches[2];
            }

            if (!empty($matches[3])) {
                $type = $matches[3];
            }

            if (!in_array($type, array_keys($types))) {
                throw new Exception("invalid interval type in '{$diff}'");
            }

            $func .= " " . $incr . " interval " . $items . " " . $types[$type] . " ";
        }
        return $func;
    }

    /**
     * Method returns generated interval function as an insert/update function
     *
     * @param string $diff interval in the formats:
     *                     "1", "-1d" or "- 1 day" -- For interval - 1 day
     *                     Supported intervals [s]econd, [m]inute, [h]hour, [d]day, [M]onth, [Y]ear
     *                     Default null;
     * @param string $func Initial date
     *
     * @return MysqliDbExpression
     * @throws Exception
     */
    public function now($diff = null, $func = "NOW()")
    {
        return new MysqliDbExpression(MysqliDbExpression::FUNC, $this->interval($diff, $func));
    }

    /**
     * Method generates incremental function call
     *
     * @param int $num increment by int or float. 1 by default
     *
     * @throws Exception
     * @return MysqliDbExpression
     */
    public function inc($num = 1)
    {
        if (!is_numeric($num)) {
            throw new Exception('Argument supplied to inc must be a number');
        }
        return new MysqliDbExpression(MysqliDbExpression::INCREMENT, "+" . $num);
    }

    /**
     * Method generates decremental function call
     *
     * @param int $num increment by int or float. 1 by default
     *
     * @return MysqliDbExpression
     * @throws Exception
     */
    public function dec($num = 1)
    {
        if (!is_numeric($num)) {
            throw new Exception('Argument supplied to dec must be a number');
        }
        return new MysqliDbExpression(MysqliDbExpression::INCREMENT, "-" . $num);
    }

    /**
     * Method generates change boolean function call
     *
     * @param string $col column name. null by default
     *
     * @return MysqliDbExpression
     */
    public function not($col = null)
    {
        return new MysqliDbExpression(MysqliDbExpression::NEGATE, (string) $col);
    }

    /**
     * Method generates user defined function call
     *
     * @param string $expr user function body
     * @param array  $bindParams
     *
     * @return MysqliDbExpression
     */
    public function func($expr, $bindParams = null)
    {
        return new MysqliDbExpression(
            MysqliDbExpression::FUNC,
            (string) $expr,
            is_array($bindParams) ? array_values($bindParams) : array()
        );
    }

    /**
     * Method creates new mysqlidb object for a subquery generation
     *
     * @param string $subQueryAlias
     *
     * @return MysqliDb
     */
    public static function subQuery($subQueryAlias = "")
    {
        return new self(array('host' => $subQueryAlias, 'isSubQuery' => true));
    }

    /**
     * Method returns a copy of the object, with the query that is being built on it.
     *
     * The copy uses the same database connection as the original. It used to open a
     * second connection on its first query, which cost a full connect and login every
     * time and meant that a copy made inside a transaction could not see that
     * transaction's uncommitted rows. Because the connection is shared, so are its
     * transaction and table locks: commit or roll back through the object that started
     * the transaction, and remember that disconnect() on either object closes the
     * connection for both.
     *
     * @return MysqliDb new mysqlidb object
     */
    public function copy()
    {
        // __serialize() leaves the mysqli handles out (they are not serialisable) and,
        // unless told otherwise, the passwords too. A copy has to be able to reconnect,
        // so the passwords are kept for this one in-process round trip.
        $this->_serializeCredentials = true;

        try {
            $copy = unserialize(serialize($this));
        } finally {
            $this->_serializeCredentials = false;
        }

        $copy->_mysqli = $this->_mysqli;
        $copy->_shutdownHandlerRegistered = false;

        return $copy;
    }

    /**
     * Serialised form of the object.
     *
     * Connection handles are never included. Passwords are left out as well, so that an
     * instance which ends up in a session, a cache or a log line does not carry database
     * credentials with it. An unserialised instance therefore needs its connection added
     * again with addConnection() before it can run a query.
     *
     * @return array
     */
    public function __serialize(): array
    {
        $data = get_object_vars($this);
        $data['_mysqli'] = array();
        $data['_statementCache'] = array();
        $data['_lastMysqliException'] = null;

        if (!$this->_serializeCredentials) {
            foreach ($data['connectionsSettings'] as $name => $settings) {
                if (is_array($settings) && array_key_exists('password', $settings)) {
                    $data['connectionsSettings'][$name]['password'] = null;
                }
            }
        }

        $data['_serializeCredentials'] = false;

        return $data;
    }

    /**
     * @param array $data
     *
     * @return void
     */
    public function __unserialize(array $data): void
    {
        foreach ($data as $property => $value) {
            if (is_string($property) && property_exists($this, $property)) {
                $this->$property = $value;
            }
        }
    }

    /**
     * What var_dump() and print_r() show. Passwords are masked so that a debug dump of
     * the object (or of anything holding it) does not print database credentials.
     *
     * @return array
     */
    public function __debugInfo()
    {
        $data = get_object_vars($this);

        foreach ($data['connectionsSettings'] as $name => $settings) {
            if (is_array($settings) && !empty($settings['password'])) {
                $data['connectionsSettings'][$name]['password'] = '***';
            }
        }

        return $data;
    }

    /**
     * Begin a transaction
     *
     * @uses mysqli->autocommit(false)
     * @uses register_shutdown_function(array($this, "_transaction_shutdown_check"))
     * @throws Exception
     */
    public function startTransaction()
    {
        $this->mysqli()->autocommit(false);
        $this->_transaction_in_progress = true;

        // Register once per instance. This used to add a new shutdown handler on every
        // startTransaction() call, so a script running N transactions ended up with N
        // handlers that could never be removed.
        if (!$this->_shutdownHandlerRegistered) {
            $this->_shutdownHandlerRegistered = true;
            register_shutdown_function(array($this, "_transaction_status_check"));
        }
    }

    /**
     * Transaction commit
     *
     * @uses mysqli->commit();
     * @uses mysqli->autocommit(true);
     * @throws Exception
     */
    public function commit()
    {
        $result = $this->mysqli()->commit();
        $this->_transaction_in_progress = false;
        $this->mysqli()->autocommit(true);
        return $result;
    }

    /**
     * Transaction rollback function
     *
     * @uses mysqli->rollback();
     * @uses mysqli->autocommit(true);
     * @throws Exception
     */
    public function rollback()
    {
        $result = $this->mysqli()->rollback();
        $this->_transaction_in_progress = false;
        $this->mysqli()->autocommit(true);
        return $result;
    }

    /**
     * Shutdown handler to rollback uncommited operations in order to keep
     * atomic operations sane.
     *
     * @uses mysqli->rollback();
     * @throws Exception
     */
    public function _transaction_status_check()
    {
        if (!$this->_transaction_in_progress) {
            return;
        }
        $this->rollback();
    }

    /**
     * Query execution time tracking switch
     *
     * @param bool   $enabled     Enable execution time tracking
     * @param string $stripPrefix Prefix to strip from the path in exec log
     *
     * @return MysqliDb
     */
    public function setTrace($enabled, $stripPrefix = '')
    {
        $this->traceEnabled = $enabled;
        $this->traceStripPrefix = $stripPrefix;
        return $this;
    }

    /**
     * Get where and what function was called for query stored in MysqliDB->trace
     *
     * @return string with information
     */
    private function _traceGetCaller()
    {
        $dd = debug_backtrace();
        $caller = next($dd);

        // next() returns false once the array is exhausted, and closure/call_user_func
        // frames have no "file" key at all -- both used to raise warnings here.
        while (is_array($caller) && isset($caller["file"]) && $caller["file"] == __FILE__) {
            $caller = next($dd);
        }

        if (!is_array($caller)) {
            return __CLASS__ . "-> caller unknown ";
        }

        $function = isset($caller["function"]) ? $caller["function"] : 'unknown';
        $file = isset($caller["file"]) ? $caller["file"] : 'unknown';
        $line = isset($caller["line"]) ? $caller["line"] : 0;

        return __CLASS__ . "->" . $function . "() >>  file \"" .
            str_replace($this->traceStripPrefix, '', $file) . "\" line #" . $line . " ";
    }

    /**
     * Method to check if needed table is created
     *
     * @param array $tables Table name or an Array of table names to check
     *
     * @return bool True if table exists
     * @throws Exception
     */
    public function tableExists($tables)
    {
        $tables = !is_array($tables) ? array($tables) : $tables;
        $count = count($tables);
        if ($count == 0) {
            return false;
        }

        foreach ($tables as $i => $value)
            $tables[$i] = self::$prefix . $value;
        $db = isset($this->connectionsSettings[$this->defConnectionName]) ? $this->connectionsSettings[$this->defConnectionName]['db'] : null;
        $this->where('table_schema', $db);
        $this->where('table_name', $tables, 'in');
        $this->get('information_schema.tables', $count);
        return $this->count == $count;
    }

    /**
     * Return result as an associative array with $idField field value used as a record key
     *
     * Array Returns an array($k => $v) if get(.."param1, param2"), array ($k => array ($v, $v)) otherwise
     *
     * @param string $idField field name to use for a mapped element key
     *
     * @return MysqliDb
     */
    public function map($idField)
    {
        $this->_mapKey = $idField;
        return $this;
    }

    /**
     * Pagination wrapper to get()
     *
     * @access public
     *
     * @param string       $table  The name of the database table to work with
     * @param int          $page   Page number
     * @param array|string $fields Array or coma separated list of fields to fetch
     *
     * @return array
     * @throws Exception
     */
    public function paginate($table, $page, $fields = null)
    {
        $pageLimit = (int) $this->pageLimit;
        if ($pageLimit < 1) {
            throw new Exception('pageLimit must be a positive integer, got ' . $this->pageLimit);
        }

        $page = max(1, (int) $page);
        $offset = $pageLimit * ($page - 1);
        $res = $this->withTotalCount()->get($table, array($offset, $pageLimit), $fields);
        $this->totalPages = (int) ceil($this->totalCount / $pageLimit);
        return $res;
    }

    /**
     * This method allows you to specify multiple (method chaining optional) AND WHERE statements for the join table on part of the SQL query.
     *
     * @uses $dbWrapper->joinWhere('user u', 'u.id', 7)->where('user u', 'u.title', 'MyTitle');
     *
     * @param string $whereJoin  The name of the table followed by its prefix.
     * @param string $whereProp  The name of the database field.
     * @param mixed  $whereValue The value of the database field.
     *
     * @param string $operator
     * @param string $cond
     *
     * @return $this
     */
    public function joinWhere($whereJoin, $whereProp, $whereValue = new MysqliDbNoValue(), $operator = '=', $cond = 'AND')
    {
        $cond = $this->_checkConjunction($cond);
        $this->_joinAnd[self::$prefix . $whereJoin][] = array($cond, $whereProp, $operator, $whereValue);
        return $this;
    }

    /**
     * This method allows you to specify multiple (method chaining optional) OR WHERE statements for the join table on part of the SQL query.
     *
     * @uses $dbWrapper->joinWhere('user u', 'u.id', 7)->where('user u', 'u.title', 'MyTitle');
     *
     * @param string $whereJoin  The name of the table followed by its prefix.
     * @param string $whereProp  The name of the database field.
     * @param mixed  $whereValue The value of the database field.
     * @param string $operator
     *
     * @return $this
     */
    public function joinOrWhere($whereJoin, $whereProp, $whereValue = new MysqliDbNoValue(), $operator = '=', $cond = 'AND')
    {
        return $this->joinWhere($whereJoin, $whereProp, $whereValue, $operator, 'OR');
    }

    /**
     * Abstraction method that will build an JOIN part of the query
     */
    protected function _buildJoin()
    {
        if (empty($this->_join))
            return;

        foreach ($this->_join as $data) {
            list($joinType,  $joinTable, $joinCondition) = $data;

            if (is_object($joinTable))
                $joinStr = $this->_buildPair("", $joinTable);
            else
                $joinStr = $joinTable;

            $this->_query .= " " . $joinType . " JOIN " . $joinStr .
                (false !== stripos($joinCondition, 'using') ? " " : " on ")
                . $joinCondition;

            // Add join and query
            if (!empty($this->_joinAnd) && isset($this->_joinAnd[$joinStr])) {
                foreach ($this->_joinAnd[$joinStr] as $join_and_cond) {
                    list($concat, $varName, $operator, $val) = $join_and_cond;
                    $this->_query .= " " . $concat . " " . $varName;
                    $this->conditionToSql($operator, $val, $varName);
                }
            }
        }
    }

    /**
     * Convert a condition and value into the sql string
     *
     * @param  String       $operator The where constraint operator
     * @param  String|array $val      The where constraint value
     */
    private function conditionToSql($operator, $val, $varName = '')
    {
        $operator = $this->_checkOperator($operator);

        switch (strtolower($operator)) {
            case 'not in':
            case 'in':
                if (is_object($val)) {
                    // A subquery goes in directly: wrapping it in a second pair of
                    // parentheses turns it into a scalar subquery, and MySQL then fails
                    // with "Subquery returns more than 1 row" as soon as it matches more
                    // than one row.
                    $this->_query .= ' ' . $operator . ' ' . $this->_buildSubQueryExpression($val) . ' ';
                    break;
                }

                $values = array_values((array) $val);
                if (count($values) === 0)
                    throw new Exception($operator . ' needs at least one value');

                $comparison = ' ' . $operator . ' (';
                foreach ($values as $v) {
                    $comparison .= ' ?,';
                    $this->_bindParam($v);
                }
                $this->_query .= rtrim($comparison, ',') . ' ) ';
                break;
            case 'not between':
            case 'between':
                if (!is_array($val) || count($val) !== 2)
                    throw new Exception($operator . ' needs an array of exactly two values');
                $this->_query .= " $operator ? AND ? ";
                $this->_bindParams(array_values($val));
                break;
            case 'not exists':
            case 'exists':
                // Same reasoning as IN: an alias after the closing parenthesis is a
                // syntax error here.
                $this->_query .= ' ' . $operator . ' ' . $this->_buildSubQueryExpression($val) . ' ';
                break;
            default:
                if ($val instanceof MysqliDbNoValue)
                    // No value was passed at all: $varName is a complete raw condition.
                    break;

                if (is_array($val)) {
                    // Bind values for a raw condition that already carries its own
                    // placeholders, e.g. where('(id = ? or id = ?)', Array(6, 2)).
                    // Without placeholders the values would be bound to nothing and the
                    // condition would collapse to a bare column name, which MySQL reads
                    // as "column is truthy".
                    if (count($val) === 0 || substr_count((string) $varName, '?') === 0)
                        throw new Exception('An array value needs an IN or BETWEEN operator, or a condition that carries its own ? placeholders');
                    $this->_bindParams($val);
                } else if ($val === null)
                    // NB: the leading space was missing here, which produced
                    // "columnIS NOT NULL" for join conditions.
                    $this->_query .= ' ' . $operator . " NULL";
                else
                    $this->_query .= $this->_buildPair($operator, $val);
        }
    }

    /**
     * Comparison operators the condition builders will emit. Anything else is refused:
     * the operator is concatenated into the query, so it must never be free text.
     *
     * @var string[]
     */
    private static $_allowedOperators = array(
        '',
        '=',
        '!=',
        '<>',
        '<',
        '<=',
        '>',
        '>=',
        '<=>',
        'LIKE',
        'NOT LIKE',
        'LIKE BINARY',
        'NOT LIKE BINARY',
        'REGEXP',
        'NOT REGEXP',
        'RLIKE',
        'NOT RLIKE',
        'REGEXP BINARY',
        'NOT REGEXP BINARY',
        'SOUNDS LIKE',
        'IN',
        'NOT IN',
        'BETWEEN',
        'NOT BETWEEN',
        'EXISTS',
        'NOT EXISTS',
        'IS',
        'IS NOT',
        '&',
        '|',
        '^',
    );

    /**
     * Validate a comparison operator against the allow list.
     *
     * @param mixed $operator
     *
     * @return string The operator with its whitespace normalised, in its original case.
     * @throws Exception
     */
    private function _checkOperator($operator)
    {
        if (!is_string($operator)) {
            throw new Exception('The comparison operator must be a string, got ' . gettype($operator));
        }

        $operator = trim(preg_replace('/\s+/', ' ', $operator));
        $upper = strtoupper($operator);

        if (
            in_array($upper, self::$_allowedOperators, true)
            || preg_match('/^(=|!=|<>|<|<=|>|>=) (ANY|ALL|SOME)$/', $upper)
        ) {
            return $operator;
        }

        throw new Exception('Unsupported comparison operator: ' . substr($operator, 0, 32));
    }

    /**
     * Validate the AND / OR keyword that joins two conditions.
     *
     * @param mixed $cond
     *
     * @return string
     * @throws Exception
     */
    private function _checkConjunction($cond)
    {
        $upper = strtoupper(trim((string) $cond));

        if ($upper !== '' && $upper !== 'AND' && $upper !== 'OR') {
            throw $this->_abortBuild(new Exception('Conditions can only be joined with AND or OR'));
        }

        return $upper === '' ? '' : (string) $cond;
    }

    /**
     * Decide what an array passed as a where()/having() value means.
     *
     * A string-keyed array used to be read as array(operator => value). Request data can
     * produce exactly that shape (?token[<>]=x), which let a visitor pick the operator, so
     * the form is now opt-in through $allowOperatorInValue.
     *
     * @param mixed  $value
     * @param mixed  $operator
     * @param string $method Name of the calling method, for the error message.
     *
     * @return array [value, operator]
     * @throws Exception
     */
    private function _operatorFromValue($value, $operator, $method)
    {
        if (!is_array($value) || ($key = key($value)) === null || is_int($key)) {
            return array($value, $operator);
        }

        if ($this->allowOperatorInValue) {
            return array($value[$key], $key);
        }

        $upper = is_string($operator) ? strtoupper(trim(preg_replace('/\s+/', ' ', $operator))) : '';
        if (in_array($upper, array('IN', 'NOT IN', 'BETWEEN', 'NOT BETWEEN'), true)) {
            // A list that merely happens to have string keys.
            return array(array_values($value), $operator);
        }

        throw $this->_abortBuild(new Exception(
            $method . '(): an array with string keys is not accepted as a value. Pass the operator as '
                . "the third argument, e.g. where('id', 50, '>='), or set \$db->allowOperatorInValue = true "
                . 'to restore the array(operator => value) form.'
        ));
    }

    /**
     * The marker where(), having() and joinWhere() use for "no value given".
     *
     * For wrapper code that forwards its own optional arguments to those methods.
     *
     * @return MysqliDbNoValue
     */
    public static function noValue()
    {
        return new MysqliDbNoValue();
    }

    /**
     * Bookkeeping for a connection that died while a transaction or table lock was open.
     *
     * The server has already rolled back and unlocked. Reconnecting and carrying on would
     * run the rest of the "transaction" in autocommit mode, committing half of it, so the
     * caller throws instead and this only clears the stale state.
     *
     * @return void
     */
    protected function _connectionLostMidSession()
    {
        $this->_transaction_in_progress = false;
        $this->_tablesLocked = false;
        $this->_forgetStatements($this->defConnectionName);
        unset($this->_mysqli[$this->defConnectionName]);
    }

    /**
     * Drop the query that was being built and hand the exception back to be thrown.
     *
     * A builder call that fails must not leave its earlier conditions behind, or they
     * would silently attach themselves to the next query run on this object.
     *
     * @param Exception $e
     *
     * @return Exception
     */
    protected function _abortBuild(Exception $e)
    {
        $trace = $this->traceEnabled;
        $this->traceEnabled = false;
        $this->reset();
        $this->traceEnabled = $trace;

        return $e;
    }
}

// END class
