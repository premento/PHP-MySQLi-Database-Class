<?php

/**
 * Mysqli Model wrapper
 *
 * @category  Database Access
 * @package   MysqliDb
 * @author    Alexander V. Butenko <a.butenka@gmail.com>
 * @copyright Copyright (c) 2015-2017
 * @license   http://opensource.org/licenses/gpl-3.0.html GNU Public License
 * @link      http://github.com/premento/PHP-MySQLi-Database-Class
 * @version   5.0.0
 *
 * @method int count ()
 * @method dbObject ArrayBuilder()
 * @method dbObject JsonBuilder()
 * @method dbObject ObjectBuilder()
 * @method mixed byId(string $id, mixed $fields)
 * @method mixed get(mixed $limit, mixed $fields)
 * @method mixed getOne(mixed $fields)
 * @method mixed paginate(int $page, array $fields)
 * @method Generator cursor(mixed $limit = null, mixed $fields = null, bool $buffered = true)
 * @method dbObject query($query, $numRows = null)
 * @method dbObject rawQuery($query, $bindParams = null)
 * @method dbObject join(string $objectName, string $key, string $joinType, string $primaryKey)
 * @method dbObject with(string $objectName)
 * @method dbObject groupBy(string $groupByField)
 * @method dbObject orderBy($orderByField, $orderbyDirection = "DESC", $customFieldsOrRegExp = null)
 * @method dbObject where($whereProp, $whereValue = 'DBNULL', $operator = '=', $cond = 'AND')
 * @method dbObject orWhere($whereProp, $whereValue = 'DBNULL', $operator = '=')
 * @method dbObject having($havingProp, $havingValue = 'DBNULL', $operator = '=', $cond = 'AND')
 * @method dbObject orHaving($havingProp, $havingValue = 'DBNULL', $operator = '=')
 * @method dbObject setQueryOption($options)
 * @method dbObject setTrace($enabled, $stripPrefix = null)
 * @method dbObject withTotalCount()
 * @method dbObject startTransaction()
 * @method dbObject commit()
 * @method dbObject rollback()
 * @method dbObject ping()
 * @method string getLastError()
 * @method string getLastQuery()
 */
class dbObject implements JsonSerializable
{
    /**
     * Working instance of MysqliDb created earlier
     *
     * @var MysqliDb
     */
    private $db;
    /**
     * Models path
     *
     * @var modelPath
     */
    protected static $modelPath;
    /**
     * An array that holds object data
     *
     * @var array
     */
    public $data = array();
    /**
     * Flag to define is object is new or loaded from database
     *
     * @var boolean
     */
    public $isNew = true;
    /**
     * Return type: 'Array' to return results as array, 'Object' as object
     * 'Json' as json string
     *
     * @var string
     */
    public $returnType = 'Object';
    /**
     * An array that holds has* objects which should be loaded togeather with main
     * object togeather with main object
     *
     * @var string
     */
    private $_with = array();
    /**
     * hasMany relations that with() already loaded into $data for this object, so that
     * reading them does not query again.
     *
     * @var string[]
     */
    private $_loaded = array();
    /**
     * Per page limit for pagination
     *
     * @var int
     */
    public static $pageLimit = 20;
    /**
     * Variable that holds total pages count of last paginate() query
     *
     * @var int
     */
    public static $totalPages = 0;
    /**
     * Variable which holds an amount of returned rows during paginate queries
     * @var string
     */
    public static $totalCount = 0;
    /**
     * An array that holds insert/update/select errors
     *
     * @var array
     */
    public $errors = null;
    /**
     * Primary key for an object. 'id' is a default value.
     *
     * @var stating
     */
    protected $primaryKey = 'id';
    /**
     * Table name for an object. Class name will be used by default
     *
     * @var stating
     */
    protected $dbTable;

    /**
     * @var array name of the fields that will be skipped during validation, preparing & saving
     */
    protected $toSkip = array();

    /**
     * Field definitions used for validation and for deciding which properties are
     * persisted. Models override this; see dbObject.md.
     *
     * @var array|null
     */
    protected $dbFields = null;

    /**
     * hasOne / hasMany relation definitions. Overridden by models.
     *
     * @var array
     */
    protected $relations = array();

    /**
     * Column names that must not be readable or writable through the -> operator.
     *
     * They are also left out of toArray(), toJson(), json_encode(), string casts and
     * JsonBuilder() results, so a model cannot leak them by being serialised. Server side
     * code that needs the value (to verify a password, say) reads $model->data['column'].
     *
     * @var array
     */
    protected $hidden = array();

    /**
     * Columns that are automatically maintained: 'createdAt' and/or 'updatedAt'.
     *
     * @var array
     */
    protected $timestamps = array();

    /**
     * Columns serialised to JSON on save and decoded on load.
     *
     * @var array
     */
    protected $jsonFields = array();

    /**
     * Columns stored pipe delimited on save and exploded on load.
     *
     * @var array
     */
    protected $arrayFields = array();

    /**
     * @param array $data Data to preload on object creation
     *
     * @throws Exception when no MysqliDb instance has been created yet
     */
    public function __construct($data = null)
    {
        $this->db = MysqliDb::getInstance();

        if (!$this->db instanceof MysqliDb) {
            throw new Exception('dbObject requires a MysqliDb instance. Create one before instantiating models.');
        }

        if (empty($this->dbTable))
            $this->dbTable = get_class($this);

        if ($data)
            $this->data = $data;
    }

    /**
     * Magic setter function
     *
     * @return mixed
     */
    public function __set($name, $value)
    {
        if (in_array($name, (array) $this->hidden, true))
            return;

        $this->data[$name] = $value;
    }

    /**
     * Magic getter function
     *
     * @param $name Variable name
     *
     * @return mixed
     */
    public function __get($name)
    {
        if (in_array($name, (array) $this->hidden, true))
            return null;

        if (isset($this->data[$name]) && $this->data[$name] instanceof dbObject)
            return $this->data[$name];

        if (isset($this->relations[$name])) {
            $relationType = strtolower($this->relations[$name][0]);
            $modelName = $this->relations[$name][1];
            switch ($relationType) {
                case 'hasone':
                    $key = isset($this->relations[$name][2]) ? $this->relations[$name][2] : $name;
                    if (!array_key_exists($key, $this->data))
                        return null;
                    $obj = new $modelName;
                    $obj->returnType = $this->returnType;
                    return $this->data[$name] = $obj->byId($this->data[$key]);
                case 'hasmany':
                    // Loaded together with the parent rows by with(): no second query.
                    // with() files the relation under the table prefix plus its name.
                    $loadedKey = MysqliDb::$prefix . $name;
                    if (in_array($loadedKey, $this->_loaded, true))
                        return isset($this->data[$loadedKey]) ? $this->data[$loadedKey] : null;

                    $key = $this->relations[$name][2];
                    if (!array_key_exists($this->primaryKey, $this->data))
                        return null;
                    $obj = new $modelName;
                    $obj->returnType = $this->returnType;
                    return $this->data[$name] = $obj->where($key, $this->data[$this->primaryKey])->get();
                default:
                    break;
            }
        }

        if (isset($this->data[$name]))
            return $this->data[$name];

        if (property_exists($this->db, $name))
            return $this->db->$name;

        return null;
    }

    public function __isset($name)
    {
        if (in_array($name, (array) $this->hidden, true))
            return false;

        if (isset($this->data[$name]))
            return true;

        return property_exists($this->db, $name) && isset($this->db->$name);
    }

    public function __unset($name)
    {
        unset($this->data[$name]);
    }

    /**
     * Helper function to create dbObject with Json return type
     *
     * @return dbObject
     */
    private function JsonBuilder()
    {
        $this->returnType = 'Json';
        return $this;
    }

    /**
     * Helper function to create dbObject with Array return type
     *
     * @return dbObject
     */
    private function ArrayBuilder()
    {
        $this->returnType = 'Array';
        return $this;
    }

    /**
     * Helper function to create dbObject with Object return type.
     * Added for consistency. Works same way as new $objname ()
     *
     * @return dbObject
     */
    private function ObjectBuilder()
    {
        $this->returnType = 'Object';
        return $this;
    }

    /**
     * Helper function to create a virtual table class
     *
     * @param string tableName Table name
     * @return dbObject
     */
    public static function table($tableName)
    {
        $tableName = preg_replace("/[^-a-z0-9_]+/i", '', $tableName);

        // The name becomes a class name, so it has to be a valid PHP identifier. The
        // filter above still allows a leading digit or hyphen, which would make the
        // generated class definition a parse error.
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $tableName))
            throw new Exception("Invalid table name for a virtual model: " . $tableName);

        if (!class_exists($tableName))
            eval("class $tableName extends dbObject {}");

        // class_exists() is also true for every unrelated class that happens to be
        // loaded (or autoloadable). Only a model may be instantiated from a table name.
        if (!is_subclass_of($tableName, 'dbObject'))
            throw new Exception("Invalid table name for a virtual model: " . $tableName);

        return new $tableName();
    }
    /**
     * @return mixed insert id or false in case of failure
     */
    public function insert()
    {
        if (!empty($this->timestamps) && in_array("createdAt", $this->timestamps))
            $this->createdAt = date("Y-m-d H:i:s");
        $sqlData = $this->prepareData();
        if (!$this->validate($sqlData))
            return false;

        $id = $this->db->insert($this->dbTable, $sqlData);
        if (!empty($this->primaryKey) && empty($this->data[$this->primaryKey]))
            $this->data[$this->primaryKey] = $id;
        $this->isNew = false;
        $this->toSkip = array();
        return $id;
    }

    /**
     * @param array $data Optional update data to apply to the object
     */
    public function update($data = null)
    {
        if (empty($this->dbFields))
            return false;

        if (empty($this->data[$this->primaryKey]))
            return false;

        if ($data) {
            foreach ($data as $k => $v) {
                if (in_array($k, $this->toSkip))
                    continue;

                $this->$k = $v;
            }
        }

        if (!empty($this->timestamps) && in_array("updatedAt", $this->timestamps))
            $this->updatedAt = date("Y-m-d H:i:s");

        $sqlData = $this->prepareData();
        if (!$this->validate($sqlData))
            return false;

        $this->db->where($this->primaryKey, $this->data[$this->primaryKey]);
        $res = $this->db->update($this->dbTable, $sqlData);
        $this->toSkip = array();
        return $res;
    }

    /**
     * Save or Update object
     *
     * @return mixed insert id or false in case of failure
     */
    public function save($data = null)
    {
        if ($this->isNew)
            return $this->insert();
        return $this->update($data);
    }

    /**
     * Delete method. Works only if object primaryKey is defined
     *
     * @return boolean Indicates success. 0 or 1.
     */
    public function delete()
    {
        if (empty($this->data[$this->primaryKey]))
            return false;

        $this->db->where($this->primaryKey, $this->data[$this->primaryKey]);
        $res = $this->db->delete($this->dbTable);
        $this->toSkip = array();
        return $res;
    }

    /**
     * chained method that append a field or fields to skipping
     * @param mixed|array|false $field field name; array of names; empty skipping if false
     * @return $this
     */
    public function skip($field)
    {
        if (is_array($field)) {
            foreach ($field as $f) {
                $this->toSkip[] = $f;
            }
        } else if ($field === false) {
            $this->toSkip = array();
        } else {
            $this->toSkip[] = $field;
        }
        return $this;
    }

    /**
     * Get object by primary key.
     *
     * @access public
     * @param $id Primary Key
     * @param array|string $fields Array or coma separated list of fields to fetch
     *
     * @return dbObject|array
     */
    private function byId($id, $fields = null)
    {
        $this->db->where(MysqliDb::$prefix . $this->dbTable . '.' . $this->primaryKey, $id);
        return $this->getOne($fields);
    }

    /**
     * Convinient function to fetch one object. Mostly will be togeather with where()
     *
     * @access public
     * @param array|string $fields Array or coma separated list of fields to fetch
     *
     * @return dbObject
     */
    protected function getOne($fields = null)
    {
        $this->processHasOneWith();
        $results = $this->db->ArrayBuilder()->getOne($this->dbTable, $fields);
        if ($this->db->count == 0)
            return null;

        $this->processArrays($results);
        $this->data = $results;
        $this->processAllWith($results);
        if ($this->returnType == 'Json')
            return json_encode($this->withoutHidden($results));
        if ($this->returnType == 'Array')
            return $results;

        $item = new static($results);
        $item->isNew = false;

        return $item;
    }

    /**
     * A convenient SELECT COLUMN function to get a single column value from model object
     *
     * @param string $column    The desired column
     * @param int    $limit     Limit of rows to select. Use null for unlimited..1 by default
     *
     * @return mixed Contains the value of a returned column / array of values
     * @throws Exception
     */
    protected function getValue($column, $limit = 1)
    {
        $res = $this->db->ArrayBuilder()->getValue($this->dbTable, $column, $limit);
        if (!$res)
            return null;
        return $res;
    }

    /**
     * A convenient function that returns TRUE if exists at least an element that
     * satisfy the where condition specified calling the "where" method before this one.
     *
     * @return bool
     * @throws Exception
     */
    protected function has()
    {
        return $this->db->has($this->dbTable);
    }

    /**
     * Fetch all objects
     *
     * @access public
     * @param integer|array $limit Array to define SQL limit in format Array ($count, $offset)
     *                             or only $count
     * @param array|string $fields Array or coma separated list of fields to fetch
     *
     * @return array Array of dbObjects
     */
    protected function get($limit = null, $fields = null)
    {
        $objects = array();
        $this->processHasOneWith();
        $results = $this->db->ArrayBuilder()->get($this->dbTable, $limit, $fields);
        if ($this->db->count == 0)
            return null;

        $many = $this->preloadHasMany($results);

        foreach ($results as $k => &$r) {
            $this->processArrays($r);
            $this->data = $r;
            $this->processAllWith($r, false, $many);
            if ($this->returnType == 'Object') {
                $item = new static($r);
                $item->isNew = false;
                $item->_loaded = array_keys($many);
                $objects[$k] = $item;
            }
        }
        // Break the loop's reference so a later write cannot clobber the last row.
        unset($r);

        $this->_with = array();
        if ($this->returnType == 'Object')
            return $objects;

        if ($this->returnType == 'Json')
            return json_encode(array_map(array($this, 'withoutHidden'), $results));

        return $results;
    }

    /**
     * Function to set witch hasOne or hasMany objects should be loaded togeather with a main object
     *
     * @access public
     * @param string $objectName Object Name
     *
     * @return dbObject
     */
    private function with($objectName)
    {
        if (!isset($this->relations[$objectName]))
            throw new Exception("No relation with name " . $objectName . " found");

        $this->_with[MysqliDb::$prefix . $objectName] = $this->relations[$objectName];

        return $this;
    }

    /**
     * Function to join object with another object.
     *
     * @access public
     * @param string $objectName Object Name
     * @param string $key Key for a join from primary object
     * @param string $joinType SQL join type: LEFT, RIGHT,  INNER, OUTER
     * @param string $primaryKey SQL join On Second primaryKey
     *
     * @return dbObject
     */
    private function join($objectName, $key = null, $joinType = 'LEFT', $primaryKey = null)
    {
        $joinObj = new $objectName;
        if (!$key)
            $key = $objectName . "id";

        if (!$primaryKey)
            $primaryKey = MysqliDb::$prefix . $joinObj->dbTable . "." . $joinObj->primaryKey;

        if (!strchr($key, '.'))
            $joinStr = MysqliDb::$prefix . $this->dbTable . ".{$key} = " . $primaryKey;
        else
            $joinStr = MysqliDb::$prefix . "{$key} = " . $primaryKey;

        $this->db->join($joinObj->dbTable, $joinStr, $joinType);
        return $this;
    }

    /**
     * Function to get a total records count
     *
     * @return int
     */
    protected function count()
    {
        $res = $this->db->ArrayBuilder()->getValue($this->dbTable, "count(*)");
        if (!$res)
            return 0;
        return $res;
    }

    /**
     * Pagination wraper to get()
     *
     * @access public
     * @param int $page Page number
     * @param array|string $fields Array or coma separated list of fields to fetch
     * @return array
     */
    private function paginate($page, $fields = null)
    {
        $this->db->pageLimit = self::$pageLimit;
        $objects = array();
        $this->processHasOneWith();
        $res = $this->db->paginate($this->dbTable, $page, $fields);
        self::$totalPages = $this->db->totalPages;
        self::$totalCount = $this->db->totalCount;
        if ($this->db->count == 0) return null;

        $many = $this->preloadHasMany($res);

        foreach ($res as $k => &$r) {
            $this->processArrays($r);
            $this->data = $r;
            $this->processAllWith($r, false, $many);
            if ($this->returnType == 'Object') {
                $item = new static($r);
                $item->isNew = false;
                $item->_loaded = array_keys($many);
                $objects[$k] = $item;
            }
        }
        // Break the loop's reference so a later write cannot clobber the last row.
        unset($r);

        $this->_with = array();
        if ($this->returnType == 'Object')
            return $objects;

        if ($this->returnType == 'Json')
            return json_encode(array_map(array($this, 'withoutHidden'), $res));

        return $res;
    }

    /**
     * Catches calls to undefined methods.
     *
     * Provides magic access to private functions of the class and native public mysqlidb functions
     *
     * @param string $method
     * @param mixed $arg
     *
     * @return mixed
     */
    public function __call($method, $arg)
    {
        if (method_exists($this, $method))
            return call_user_func_array(array($this, $method), $arg);

        $result = call_user_func_array(array($this->db, $method), $arg);

        // MysqliDb returns itself from its chainable builder methods (where, orderBy,
        // ...), and nothing at all from a few others. Keep the model fluent in those
        // cases, but pass real return values through: this method used to discard them,
        // so calls like getLastError() answered with the dbObject instead of the error.
        if ($result === null || $result instanceof MysqliDb)
            return $this;

        return $result;
    }

    /**
     * Catches calls to undefined static methods.
     *
     * Transparently creating dbObject class to provide smooth API like name::get() name::orderBy()->get()
     *
     * @param string $method
     * @param mixed $arg
     *
     * @return mixed
     */
    public static function __callStatic($method, $arg)
    {
        $obj = new static;
        $result = call_user_func_array(array($obj, $method), $arg);
        if (method_exists($obj, $method))
            return $result;
        return $obj;
    }

    /**
     * Converts object data to an associative array.
     *
     * @return array Converted data
     */
    public function toArray()
    {
        $data = (array) $this->data;
        $this->processAllWith($data);
        foreach ($data as &$d) {
            if ($d instanceof dbObject) {
                $d = $d->toArray();
            } else if (is_array($d)) {
                // hasMany: a list of related models
                foreach ($d as $k => $item) {
                    if ($item instanceof dbObject)
                        $d[$k] = $item->toArray();
                }
            }
        }
        // Break the reference the loop leaves behind, otherwise the next write to $d
        // (or a later foreach reusing the name) silently overwrites the last element.
        unset($d);

        return $this->withoutHidden($data);
    }

    /**
     * json_encode() on a model gives the same data as toJson(), so hidden fields are
     * left out here as well instead of the model's public properties being dumped.
     *
     * @return mixed
     */
    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }

    /**
     * Remove the model's hidden fields from a row.
     *
     * @param mixed $row
     *
     * @return mixed
     */
    private function withoutHidden($row)
    {
        if (!is_array($row) || empty($this->hidden))
            return $row;

        foreach ((array) $this->hidden as $field)
            unset($row[$field]);

        return $row;
    }

    /**
     * Converts object data to a JSON string.
     *
     * @return string Converted data
     */
    public function toJson()
    {
        return json_encode($this->toArray());
    }

    /**
     * Converts object data to a JSON string.
     *
     * @return string Converted data
     */
    public function __toString()
    {
        return $this->toJson();
    }

    /**
     * Function queries hasMany relations if needed and also converts hasOne object names
     *
     * @param array $data
     */
    private function processAllWith(&$data, $shouldReset = true, $preloaded = array())
    {
        if (count($this->_with) == 0)
            return;

        foreach ($this->_with as $name => $opts) {
            $relationType = strtolower($opts[0]);
            $modelName = $opts[1];
            if ($relationType == 'hasone') {
                $obj = new $modelName;
                $table = $obj->dbTable;
                $primaryKey = $obj->primaryKey;

                if (!isset($data[$table])) {
                    $data[$name] = $this->$name;
                    continue;
                }
                if (!isset($data[$table][$primaryKey]) || $data[$table][$primaryKey] === null) {
                    $data[$name] = null;
                } else {
                    if ($this->returnType == 'Object') {
                        $item = new $modelName($data[$table]);
                        $item->returnType = $this->returnType;
                        $item->isNew = false;
                        $data[$name] = $item;
                    } else if ($this->returnType == 'Json') {
                        $data[$name] = $obj->withoutHidden($data[$table]);
                    } else {
                        $data[$name] = $data[$table];
                    }
                }
                unset($data[$table]);
            } else if (array_key_exists($name, $preloaded)) {
                // hasMany rows fetched for the whole result in one query, see preloadHasMany()
                $id = is_array($data) && isset($data[$this->primaryKey]) ? $data[$this->primaryKey] : null;
                $data[$name] = ($id !== null && isset($preloaded[$name][$id])) ? $preloaded[$name][$id] : null;
            } else
                $data[$name] = $this->$name;
        }
        if ($shouldReset)
            $this->_with = array();
    }

    /**
     * Load the hasMany relations named in with() for a whole result at once.
     *
     * Reading a hasMany relation row by row costs one query per row (500 rows, 501
     * queries). Here the children of every row are fetched together with
     * "WHERE <foreign key> IN (...)" and handed out by parent id, so a result costs one
     * extra query per relation however many rows it has.
     *
     * @param mixed $rows The rows get() / paginate() fetched.
     *
     * @return array [relation name => [parent id => children]], in the form the current
     *               return type expects.
     */
    private function preloadHasMany($rows)
    {
        $loaded = array();

        if (count($this->_with) == 0 || !is_array($rows))
            return $loaded;

        foreach ($this->_with as $name => $opts) {
            if (strtolower($opts[0]) != 'hasmany' || !isset($opts[2]))
                continue;

            $modelName = $opts[1];
            $key = $opts[2];
            $loaded[$name] = array();

            $ids = array();
            foreach ($rows as $row) {
                if (is_array($row) && isset($row[$this->primaryKey]) && is_scalar($row[$this->primaryKey]))
                    $ids[$row[$this->primaryKey]] = $row[$this->primaryKey];
            }

            // Stay well below the limit of 65,535 placeholders per statement.
            foreach (array_chunk(array_values($ids), 1000) as $chunk) {
                $obj = new $modelName;
                $obj->returnType = $this->returnType == 'Object' ? 'Object' : 'Array';
                $children = $obj->where($key, $chunk, 'IN')->get();

                foreach ((array) $children as $child) {
                    $row = $child instanceof dbObject ? $child->data : $child;
                    if (!is_array($row) || !isset($row[$key]))
                        continue;

                    $loaded[$name][$row[$key]][] = $this->returnType == 'Json' ? $obj->withoutHidden($child) : $child;
                }
            }

            // The Json return type has always nested a relation as a JSON string.
            if ($this->returnType == 'Json') {
                foreach ($loaded[$name] as $id => $children)
                    $loaded[$name][$id] = json_encode($children);
            }
        }

        return $loaded;
    }

    /**
     * Fetch rows one at a time instead of as one array, see MysqliDb::cursor().
     *
     * Yields models, arrays or JSON strings depending on the return type builder in use.
     * where(), orderBy() and join() apply as usual; with() is not supported, because a
     * relation would have to be queried again for every row.
     *
     * @param int|array    $limit    Array to define SQL limit in format Array ($offset, $count)
     *                               or only $count
     * @param array|string $fields   Array or coma separated list of fields to fetch
     * @param bool         $buffered false reads straight from the server and uses the
     *                               least memory, but blocks other queries on the
     *                               connection until the loop is done.
     *
     * @return Generator
     * @throws Exception
     */
    protected function cursor($limit = null, $fields = null, $buffered = true)
    {
        if (count($this->_with) != 0) {
            $this->_with = array();
            throw new Exception("cursor() does not support with(); read the relation inside the loop instead");
        }

        $rows = $this->db->ArrayBuilder()->cursor($this->dbTable, $limit, $fields, $buffered);

        return $this->iterateModels($rows, $this->returnType);
    }

    /**
     * Generator behind cursor().
     *
     * @param Generator $rows
     * @param string    $returnType
     *
     * @return Generator
     */
    private function iterateModels($rows, $returnType)
    {
        foreach ($rows as $row) {
            $this->processArrays($row);

            if ($returnType == 'Object') {
                $item = new static($row);
                $item->isNew = false;
                yield $item;
            } else if ($returnType == 'Json') {
                yield json_encode($this->withoutHidden($row));
            } else {
                yield $row;
            }
        }
    }

    /*
     * Function building hasOne joins for get/getOne method
     */
    private function processHasOneWith()
    {
        if (count($this->_with) == 0)
            return;
        foreach ($this->_with as $name => $opts) {
            $relationType = strtolower($opts[0]);
            $modelName = $opts[1];
            $key = null;
            if (isset($opts[2]))
                $key = $opts[2];
            if ($relationType == 'hasone') {
                $this->db->setQueryOption("MYSQLI_NESTJOIN");
                $this->join($modelName, $key);
            }
        }
    }

    /**
     * @param array $data
     */
    private function processArrays(&$data)
    {
        if (!is_array($data))
            return;

        // Only convert columns that are actually present: a get() restricted to a subset
        // of fields would otherwise raise "undefined array key" for the rest.
        foreach ((array) $this->jsonFields as $key) {
            if (isset($data[$key]) && is_string($data[$key]))
                $data[$key] = json_decode($data[$key]);
        }

        foreach ((array) $this->arrayFields as $key) {
            if (isset($data[$key]) && is_string($data[$key]))
                $data[$key] = explode("|", $data[$key]);
        }
    }

    /**
     * @param array $data
     */
    private function validate($data)
    {
        if (!$this->dbFields)
            return true;

        if (!is_array($this->errors))
            $this->errors = array();

        foreach ($this->dbFields as $key => $desc) {
            if (in_array($key, $this->toSkip))
                continue;

            $type = null;
            $required = false;
            if (isset($data[$key]))
                $value = $data[$key];
            else
                $value = null;

            // SQL the application built itself with func(), now(), inc(), ... or a subquery
            if ($value instanceof MysqliDbExpression || $value instanceof MysqliDb)
                continue;

            // An array or any other object is not something a column can hold. Arrays
            // used to skip validation here and were then read as SQL by MysqliDb.
            if (is_array($value) || is_object($value)) {
                $this->errors[] = array($this->dbTable . "." . $key => "invalid value");
                continue;
            }

            if (isset($desc[0]))
                $type = $desc[0];
            if (isset($desc[1]) && ($desc[1] == 'required'))
                $required = true;

            // strlen(null) is deprecated as of PHP 8.1.
            if ($required && ($value === null || strlen((string) $value) == 0)) {
                $this->errors[] = array($this->dbTable . "." . $key => "is required");
                continue;
            }
            // Falsy values (null, '', 0, '0', false) are not validated further. This
            // matches the original `$value == null` test, without its null deprecation.
            if (!$value)
                continue;

            switch ($type) {
                case "text":
                    $regexp = null;
                    break;
                case "int":
                    $regexp = "/^[0-9]*$/";
                    break;
                case "double":
                    $regexp = "/^[0-9\.]*$/";
                    break;
                case "bool":
                    $regexp = '/^(yes|no|0|1|true|false)$/i';
                    break;
                case "datetime":
                    $regexp = "/^[0-9a-zA-Z -:]*$/";
                    break;
                default:
                    $regexp = $type;
                    break;
            }
            if (!$regexp)
                continue;

            if (!preg_match($regexp, (string) $value)) {
                $this->errors[] = array($this->dbTable . "." . $key => "$type validation failed");
                continue;
            }
        }

        // NB: this used to read `return !count($this->errors) > 0;`, which parses as
        // `(!count(...)) > 0` and only worked by accident.
        return count($this->errors) === 0;
    }

    private function prepareData()
    {
        $this->errors = array();
        $sqlData = array();

        // count(null) is a TypeError in PHP 8, which made insert() fatal on an object
        // that had no properties set yet.
        if (empty($this->data))
            return array();

        if (method_exists($this, "preLoad"))
            $this->preLoad($this->data);

        if (!$this->dbFields)
            return $this->data;

        foreach ($this->data as $key => &$value) {
            if (in_array($key, $this->toSkip))
                continue;

            if ($value instanceof dbObject && $value->isNew == true) {
                $id = $value->save();
                if ($id)
                    $value = $id;
                else
                    $this->errors = array_merge($this->errors, $value->errors);
            }

            if (!in_array($key, array_keys($this->dbFields)))
                continue;

            if (!is_array($value) && !is_object($value)) {
                $sqlData[$key] = $value;
                continue;
            }

            if ($value instanceof MysqliDbExpression || $value instanceof MysqliDb) {
                $sqlData[$key] = $value;
                continue;
            }

            if (in_array($key, (array) $this->jsonFields))
                $sqlData[$key] = json_encode($value);
            else if (in_array($key, (array) $this->arrayFields))
                $sqlData[$key] = implode("|", $value);
            else
                $sqlData[$key] = $value;
        }
        unset($value);

        return $sqlData;
    }

    private static function dbObjectAutoload($classname)
    {
        $filename = static::$modelPath . $classname . ".php";
        if (file_exists($filename))
            include($filename);
    }

    /*
     * Enable models autoload from a specified path
     *
     * Calling autoload() without path will set path to dbObjectPath/models/ directory
     *
     * @param string $path
     */
    public static function autoload($path = null)
    {
        if ($path)
            static::$modelPath = $path . "/";
        else
            static::$modelPath = __DIR__ . "/models/";
        spl_autoload_register("dbObject::dbObjectAutoload");
    }
}
