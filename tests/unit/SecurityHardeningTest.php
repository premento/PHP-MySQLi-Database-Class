<?php

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * One regression test per finding of the security audit.
 *
 * Each test feeds the builder the input that used to change the shape of the query and
 * asserts that it is now either bound as data, quoted as an identifier, or refused.
 */
class SecurityHardeningTest extends BuilderTestCase
{
    // --- 1. operator taken from an array value --------------------------------------

    /**
     * ?token[<>]=x arrives in PHP as array('<>' => 'x'). It used to be read as
     * "operator <>, value x", turning an equality check into "anything but x".
     */
    public function testStringKeyedArrayFromTheRequestIsRejected()
    {
        parse_str('token[<>]=x', $query);

        try {
            $this->db->where('owner', 7)->where('token', $query['token']);
            $this->fail('A string keyed array must not be accepted as a where() value');
        } catch (Exception $e) {
            $this->assertStringContainsString('array with string keys', $e->getMessage());
        }

        // The half built query is dropped, so its conditions cannot leak into the next one.
        $built = $this->db->where('id', 1)->startQuery('SELECT * FROM users')->buildOnly();
        $this->assertSqlEquals('SELECT * FROM users WHERE id = ?', $built['sql']);
        $this->assertSame(array(1), $built['values']);
    }

    public function testHavingRejectsAStringKeyedArrayToo()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('having(): an array with string keys');

        $this->db->having('total', array('<>' => 'x'));
    }

    /**
     * Even with the legacy form switched on, the key is an operator from a fixed list
     * and never free SQL.
     */
    public function testOperatorFromAnArrayKeyIsStillValidated()
    {
        $this->db->allowOperatorInValue = true;
        $this->db->where('id', array('= 0 UNION SELECT login, password FROM admins WHERE 1 =' => 1));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Unsupported comparison operator');

        $this->db->get('products');
    }

    public function testExplicitOperatorArgumentIsValidated()
    {
        $this->db->where('id', 1, 'IS NOT NULL OR 1 =');

        try {
            $this->db->get('users');
            $this->fail('Free text must not be accepted as an operator');
        } catch (Exception $e) {
            $this->assertStringContainsString('Unsupported comparison operator', $e->getMessage());
        }

        $this->assertNull($this->db->lastPrepared(), 'nothing may reach the server');
    }

    public function testJoinWhereOperatorIsValidated()
    {
        $this->db->join('orders o', 'o.userId = u.id', 'LEFT');
        $this->db->joinWhere('orders o', 'o.total', 5, '> 0 OR 1 =');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Unsupported comparison operator');

        $this->db->get('users u');
    }

    public static function allowedOperators()
    {
        return array(
            array('='), array('!='), array('<>'), array('<'), array('<='), array('>'), array('>='),
            array('<=>'), array('like'), array('NOT LIKE'), array('REGEXP'), array('not  regexp'),
            array('IS'), array('IS NOT'), array('&'), array('= ANY'), array('SOUNDS LIKE'),
        );
    }

    #[DataProvider('allowedOperators')]
    public function testDocumentedOperatorsStillWork($operator)
    {
        $built = $this->db->where('col', 'v', $operator)->startQuery('SELECT * FROM t')->buildOnly();

        $this->assertSame(array('v'), $built['values']);
        $this->assertSqlContains('WHERE col', $built['sql']);
    }

    public function testConjunctionIsValidated()
    {
        $this->db->where('a', 1);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('AND or OR');

        $this->db->where('b', 2, '=', 'OR 1=1 OR');
    }

    public function testStringKeyedListIsStillAListForInAndBetween()
    {
        $built = $this->db->where('id', array('a' => 1, 'b' => 2), 'IN')
            ->startQuery('SELECT * FROM users')->buildOnly();

        $this->assertSqlEquals('SELECT * FROM users WHERE id IN ( ?, ? )', $built['sql']);
        $this->assertSame(array(1, 2), $built['values']);
    }

    // --- 2. the 'DBNULL' magic string ---------------------------------------------

    /**
     * ?key=DBNULL used to drop the comparison and leave "WHERE api_key", which MySQL
     * reads as "api_key is truthy".
     */
    public function testDbNullStringIsBoundLikeAnyOtherValue()
    {
        $built = $this->db->where('api_key', 'DBNULL')->startQuery('SELECT * FROM users')->buildOnly();

        $this->assertSqlEquals('SELECT * FROM users WHERE api_key = ?', $built['sql']);
        $this->assertSame(array('DBNULL'), $built['values']);
    }

    public function testDbNullStringCannotWidenADelete()
    {
        $this->db->where('owner_id', 42)->where('slug', 'DBNULL')->delete('posts');

        $this->assertSqlEquals('DELETE FROM posts WHERE owner_id = ? AND slug = ?', $this->db->lastPrepared());
        $this->assertSame(array(42, 'DBNULL'), $this->db->lastBoundValues());
    }

    public function testRawConditionsWithoutAValueStillWork()
    {
        $built = $this->db->where('id != companyId')
            ->orWhere('DATE(createdAt) = DATE(lastLogin)')
            ->having('SUM(total) > 10')
            ->orHaving('COUNT(*) > 2')
            ->startQuery('SELECT * FROM users')->buildOnly();

        $this->assertSqlEquals(
            'SELECT * FROM users WHERE id != companyId OR DATE(createdAt) = DATE(lastLogin) '
            . 'HAVING SUM(total) > 10 OR COUNT(*) > 2',
            $built['sql']
        );
        $this->assertSame(array(), $built['values']);
    }

    public function testNoValueMarkerSurvivesCopy()
    {
        $copy = $this->db->where('id != companyId')->copy();

        $this->assertInstanceOf(MysqliDb::class, $copy);

        // The original still builds the raw condition without trying to bind the marker.
        $built = $this->db->startQuery('SELECT * FROM users')->buildOnly();
        $this->assertSqlEquals('SELECT * FROM users WHERE id != companyId', $built['sql']);
    }

    public function testPublicNoValueMarkerBehavesLikeAnOmittedArgument()
    {
        $built = $this->db->where('a = b', MysqliDb::noValue())->startQuery('SELECT * FROM t')->buildOnly();

        $this->assertSqlEquals('SELECT * FROM t WHERE a = b', $built['sql']);
    }

    // --- array values that would bind to nothing ---------------------------------

    public function testEmptyArrayValueIsRejected()
    {
        $this->db->where('id', array());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('array value needs an IN or BETWEEN operator');

        $this->db->get('users');
    }

    public function testListValueWithoutPlaceholdersIsRejected()
    {
        parse_str('id[]=1&id[]=2', $query);
        $this->db->where('id', $query['id']);

        $this->expectException(Exception::class);

        $this->db->get('users');
    }

    public function testRawConditionWithItsOwnPlaceholdersStillBinds()
    {
        $built = $this->db->where('(id = ? or id = ?)', array(6, 2))
            ->startQuery('SELECT * FROM users')->buildOnly();

        $this->assertSqlEquals('SELECT * FROM users WHERE (id = ? or id = ?)', $built['sql']);
        $this->assertSame(array(6, 2), $built['values']);
    }

    public function testInNeedsAtLeastOneValue()
    {
        $this->db->where('id', array(), 'IN');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('needs at least one value');

        $this->db->get('users');
    }

    public function testBetweenNeedsExactlyTwoValues()
    {
        $this->db->where('id', array(1), 'BETWEEN');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('exactly two values');

        $this->db->get('users');
    }

    // --- 3. [F] / [I] / [N] markers ------------------------------------------------

    public static function magicMarkers()
    {
        return array(
            'function' => array('{"col":{"[F]":["(SELECT password FROM users WHERE id = 1)"]}}'),
            'increment' => array('{"col":{"[I]":"+1000000"}}'),
            'negate' => array('{"col":{"[N]":"is_admin"}}'),
        );
    }

    /**
     * A decoded JSON body can contain array('[F]' => array('<sql>')). That shape used to
     * be inlined into the statement even for a column the application had whitelisted.
     */
    #[DataProvider('magicMarkers')]
    public function testMagicMarkerArraysFromJsonAreNotSql($json)
    {
        $body = json_decode($json, true);

        try {
            $this->db->where('id', 7)->update('users', array('col' => $body['col']));
            $this->fail('An array value must be refused');
        } catch (Exception $e) {
            $this->assertStringContainsString("An array was given as the value of column 'col'", $e->getMessage());
        }

        $this->assertNull($this->db->lastPrepared(), 'nothing may reach the server');
    }

    public function testExpressionHelpersReturnExpressionObjects()
    {
        $this->assertInstanceOf(MysqliDbExpression::class, $this->db->func('SHA1(?)', array('x')));
        $this->assertInstanceOf(MysqliDbExpression::class, $this->db->now('+1Y'));
        $this->assertInstanceOf(MysqliDbExpression::class, $this->db->inc());
        $this->assertInstanceOf(MysqliDbExpression::class, $this->db->dec(2));
        $this->assertInstanceOf(MysqliDbExpression::class, $this->db->not());
    }

    public function testExpressionHelpersStillBuildTheSameSql()
    {
        $this->db->where('id', 1)->update('users', array(
            'password' => $this->db->func('SHA1(?)', array('secret')),
            'expires' => $this->db->now('+1Y'),
            'credit' => $this->db->dec(5),
            'active' => $this->db->not('banned'),
        ));

        $this->assertSqlEquals(
            'UPDATE users SET `password` = SHA1(?), `expires` = NOW() + interval 1 year , '
            . '`credit` = `credit`-5, `active` = !`banned` WHERE id = ?',
            $this->db->lastPrepared()
        );
        $this->assertSame(array('secret', 1), $this->db->lastBoundValues());
    }

    // --- 4. column names -----------------------------------------------------------

    public function testInsertQuotesHostileColumnNames()
    {
        parse_str(rawurlencode('login`,`is_admin`)VALUES(?,1)#') . '=mallory', $post);

        $this->db->insert('users', $post);

        $this->assertSqlEquals(
            'INSERT INTO users (`login``,``is_admin``)VALUES(?,1)#`) VALUES (?)',
            $this->db->lastPrepared()
        );
        $this->assertSame(array('mallory'), $this->db->lastBoundValues());
    }

    public function testUpdateQuotesHostileColumnNames()
    {
        $this->db->where('id', 7)->update('users', array('is_admin` = 1, `login' => 'mallory'));

        $this->assertSqlEquals(
            'UPDATE users SET `is_admin`` = 1, ``login` = ? WHERE id = ?',
            $this->db->lastPrepared()
        );
    }

    public function testOnDuplicateQuotesColumnNames()
    {
        $this->db->onDuplicate(array('n` = 1, `is_admin'), 'id`=1,`x')
            ->insert('users', array('n` = 1, `is_admin' => 1));

        $this->assertSqlContains(
            'ON DUPLICATE KEY UPDATE `id``=1,``x`=LAST_INSERT_ID (`id``=1,``x`), `n`` = 1, ``is_admin` = ?',
            $this->db->lastPrepared()
        );
    }

    public function testQualifiedAndPreQuotedColumnNames()
    {
        $this->db->where('u.id', 1)->update('users u', array('u.login' => 'a', '`age`' => 3));

        $this->assertSqlEquals(
            'UPDATE users u SET `u`.`login` = ?, `age` = ? WHERE u.id = ?',
            $this->db->lastPrepared()
        );
    }

    public function testEmptyColumnNameIsRejected()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid identifier');

        $this->db->insert('users', array('' => 1));
    }

    // --- 5. orderBy() / groupBy() --------------------------------------------------

    public static function hostileSortFields()
    {
        return array(
            'subquery' => array('(CASE WHEN (SELECT ASCII(SUBSTR(password,1,1)) FROM users WHERE id=1)>77 THEN id ELSE login END)'),
            'function call' => array('IF(ASCII(SUBSTR(password,1,1))>77,SLEEP(3),0)'),
            'trailing sql' => array('id; DROP TABLE users'),
            'comment' => array('id -- '),
            'quote' => array("id'"),
            'second word' => array("id\nDESC"),
            'empty' => array(''),
        );
    }

    #[DataProvider('hostileSortFields')]
    public function testOrderByOnlyAcceptsColumnNamesAsStrings($field)
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('orderBy(): only plain column names');

        $this->db->orderBy($field, 'asc');
    }

    #[DataProvider('hostileSortFields')]
    public function testGroupByOnlyAcceptsColumnNamesAsStrings($field)
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('groupBy(): only plain column names');

        $this->db->groupBy($field);
    }

    public function testOrderByNonStringIsRejected()
    {
        $this->expectException(Exception::class);

        $this->db->orderBy(array('id'), 'asc');
    }

    public function testPlainColumnsStillSortAndGroup()
    {
        $built = $this->db->groupBy('customerId, productId')
            ->orderBy('u.login', 'asc')
            ->orderBy('`created at`', 'desc')
            ->orderBy('RAND ()')
            ->startQuery('SELECT * FROM users u')->buildOnly();

        $this->assertSqlEquals(
            'SELECT * FROM users u GROUP BY customerId, productId '
            . 'ORDER BY u.login ASC, `created at` DESC, rand()',
            $built['sql']
        );
    }

    public function testExpressionsGoThroughFunc()
    {
        $built = $this->db->groupBy($this->db->func('YEAR(createdAt)'))
            ->orderBy($this->db->func('LENGTH(name)'), 'desc')
            ->startQuery('SELECT * FROM users')->buildOnly();

        $this->assertSqlEquals(
            'SELECT * FROM users GROUP BY YEAR(createdAt) ORDER BY LENGTH(name) DESC',
            $built['sql']
        );
    }

    public function testOrderByStillPrefixesQuotedTableNames()
    {
        MysqliDb::$prefix = 't_';

        $built = $this->db->orderBy('`users`.id', 'asc')->startQuery('SELECT * FROM t_users')->buildOnly();

        $this->assertSqlContains('ORDER BY `t_users`.id ASC', $built['sql']);
    }

    // --- 6. table names in unprepared statements -----------------------------------

    public function testLoadDataQuotesTheTableName()
    {
        $file = tempnam(sys_get_temp_dir(), 'csv');

        try {
            $this->db->loadData('audit_log -- ', $file);
        } finally {
            unlink($file);
        }

        $sql = $this->db->fake->unpreparedQueries[0];
        $this->assertStringContainsString('INTO TABLE `audit_log -- ` FIELDS TERMINATED BY', $sql);
    }

    public function testLoadXmlQuotesAndPrefixesTheTableName()
    {
        MysqliDb::$prefix = 't_';
        $file = tempnam(sys_get_temp_dir(), 'xml');

        try {
            $this->db->loadXml('users', $file);
        } finally {
            unlink($file);
        }

        $this->assertStringContainsString('INTO TABLE `t_users`', $this->db->fake->unpreparedQueries[0]);
    }

    public function testLockRejectsAnythingButATableName()
    {
        $this->db->setLockMethod('WRITE');

        try {
            $this->db->lock('users WRITE, secrets');
            $this->fail('Extra SQL in a lock() table name must be refused');
        } catch (Exception $e) {
            $this->assertSame('Lock failed: invalid table name', $e->getMessage());
        }

        $this->assertSame(array(), $this->db->fake->unpreparedQueries);
    }

    public function testLockSupportsAliasesAndSchemaNames()
    {
        MysqliDb::$prefix = 't_';
        $this->db->setLockMethod('READ');
        $this->db->lock(array('users AS u', 'otherdb.log'));

        $this->assertSame(
            array('LOCK TABLES `t_users` AS `u` READ, `otherdb`.`log` READ'),
            $this->db->fake->unpreparedQueries
        );
    }

    // --- 8. credentials held by the object ------------------------------------------

    public function testSerializedObjectDoesNotContainThePassword()
    {
        $db = new MysqliDb('localhost', 'appuser', 'S3cretPw!', 'appdb');

        $this->assertStringNotContainsString('S3cretPw!', serialize($db));

        $restored = unserialize(serialize($db));
        $this->assertInstanceOf(MysqliDb::class, $restored);

        $settings = new ReflectionProperty(MysqliDb::class, 'connectionsSettings');
        $this->assertNull($settings->getValue($restored)['default']['password']);
        $this->assertSame('appuser', $settings->getValue($restored)['default']['username']);
    }

    public function testDebugOutputMasksThePassword()
    {
        $db = new MysqliDb('localhost', 'appuser', 'S3cretPw!', 'appdb');

        $this->assertStringNotContainsString('S3cretPw!', print_r($db, true));

        ob_start();
        var_dump($db);
        $this->assertStringNotContainsString('S3cretPw!', ob_get_clean());
    }

    public function testCopyCanStillReconnect()
    {
        $db = new MysqliDb('localhost', 'appuser', 'S3cretPw!', 'appdb');
        $copy = $db->copy();

        $settings = new ReflectionProperty(MysqliDb::class, 'connectionsSettings');
        $this->assertSame('S3cretPw!', $settings->getValue($copy)['default']['password']);
        $this->assertSame('S3cretPw!', $settings->getValue($db)['default']['password']);

        // ...and the flag that allowed it is not left switched on.
        $this->assertStringNotContainsString('S3cretPw!', serialize($db));
        $this->assertStringNotContainsString('S3cretPw!', serialize($copy));
    }

    public function testPasswordParameterIsMarkedSensitive()
    {
        $parameter = (new ReflectionMethod(MysqliDb::class, '__construct'))->getParameters()[2];

        $this->assertSame('password', $parameter->getName());
        $this->assertNotEmpty($parameter->getAttributes(SensitiveParameter::class));
    }

    // --- 12. table prefix ------------------------------------------------------------

    public function testRawQueryPrefixesEveryTableOfACommaList()
    {
        MysqliDb::$prefix = 't_';

        $this->assertSame(
            'SELECT * FROM `t_users` u, `t_orders` o, otherdb.log l WHERE u.id IN (1, 2)',
            $this->db->rawAddPrefix('SELECT * FROM users u, orders o, otherdb.log l WHERE u.id IN (1, 2)')
        );

        $this->assertSame(
            'UPDATE `t_users` SET a = 1, b = 2',
            $this->db->rawAddPrefix('UPDATE users SET a = 1, b = 2')
        );

        $this->assertSame(
            'SELECT a, b FROM `t_users` ORDER BY a, b',
            $this->db->rawAddPrefix('SELECT a, b FROM users ORDER BY a, b')
        );
    }

    // --- 13. getLastQuery() ----------------------------------------------------------

    public function testLastQueryEscapesBoundValues()
    {
        $this->db->where('login', "x' OR '1'='1")->get('users');

        $this->assertStringContainsString("login = 'x\\' OR \\'1\\'=\\'1'", $this->db->getLastQuery());
    }

    // --- 14. default character set ---------------------------------------------------

    public function testDefaultCharsetIsUtf8mb4()
    {
        $db = new MysqliDb('localhost', 'user', 'pass', 'testdb');
        $settings = new ReflectionProperty(MysqliDb::class, 'connectionsSettings');

        $this->assertSame('utf8mb4', $settings->getValue($db)['default']['charset']);
    }
}
