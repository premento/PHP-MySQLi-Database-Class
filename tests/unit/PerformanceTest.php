<?php

/**
 * Tests for the changes made to cut round trips to the database: insertBulk(),
 * withTotalCount() without SQL_CALC_FOUND_ROWS, cursor() and copy().
 *
 * The statement cache is covered in PrepareErrorModeTest, which exercises the real
 * _prepareQuery(); the dbObject side is in PerformanceModelTest.
 */
class PerformanceTest extends BuilderTestCase
{
    // --- insertBulk() -----------------------------------------------------------------

    public function testInsertBulkSendsOneStatementForAllRows()
    {
        $this->db->nextAffectedRows = 3;

        $inserted = $this->db->insertBulk('users', array(
            array('login' => 'a', 'age' => 1),
            array('login' => 'b', 'age' => 2),
            array('login' => 'c', 'age' => 3),
        ));

        $this->assertSame(3, $inserted);
        $this->assertSame(3, $this->db->count);
        $this->assertCount(1, $this->db->preparedQueries);
        $this->assertSqlEquals(
            'INSERT INTO users (`login`, `age`) VALUES (?, ?), (?, ?), (?, ?)',
            $this->db->lastPrepared()
        );
        $this->assertSame(array('a', 1, 'b', 2, 'c', 3), $this->db->lastBoundValues());
        $this->assertSame('sisisi', $this->db->lastBoundTypes());
        $this->assertTrue($this->db->lastStatement()->closed);

        // One statement is atomic by itself, so no transaction round trips are spent on it.
        $this->assertNull($this->db->fake->autocommitState);
        $this->assertSame(0, $this->db->fake->commitCount);
    }

    public function testInsertBulkAcceptsPlainListsWithColumnNames()
    {
        $this->db->insertBulk('users', array(array('a', 1), array('b', 2)), array('login', 'age'));

        $this->assertSqlEquals('INSERT INTO users (`login`, `age`) VALUES (?, ?), (?, ?)', $this->db->lastPrepared());
        $this->assertSame(array('a', 1, 'b', 2), $this->db->lastBoundValues());
    }

    public function testInsertBulkSplitsIntoChunksInsideOneTransaction()
    {
        $this->db->nextAffectedRows = 2;
        $rows = array();
        for ($i = 1; $i <= 5; $i++) {
            $rows[] = array('login' => 'u' . $i);
        }

        $inserted = $this->db->insertBulk('users', $rows, null, 2);

        $this->assertCount(3, $this->db->preparedQueries);
        $this->assertSqlEquals('INSERT INTO users (`login`) VALUES (?), (?)', $this->db->preparedQueries[0]);
        $this->assertSqlEquals('INSERT INTO users (`login`) VALUES (?)', $this->db->preparedQueries[2]);
        $this->assertSame(array('u5'), $this->db->lastBoundValues());
        $this->assertSame(6, $inserted, 'the affected rows of every statement are added up');
        $this->assertSame(1, $this->db->fake->commitCount);
        $this->assertSame(0, $this->db->fake->rollbackCount);
    }

    public function testInsertBulkLeavesAnOpenTransactionToItsOwner()
    {
        $this->db->startTransaction();
        $this->db->insertBulk('users', array(array('login' => 'a'), array('login' => 'b')), null, 1);

        $this->assertSame(0, $this->db->fake->commitCount, 'the caller commits its own transaction');
    }

    public function testInsertBulkRespectsThePlaceholderLimit()
    {
        $rows = array_fill(0, 30000, array('a' => 1, 'b' => 2, 'c' => 3));

        $this->db->insertBulk('t', $rows, null, 100000);

        // 65,535 placeholders / 3 columns = 21,845 rows per statement at most.
        $this->assertCount(2, $this->db->preparedQueries);
        $this->assertSame(21845 * 3, substr_count($this->db->preparedQueries[0], '?'));
    }

    public function testInsertBulkRollsBackAndReturnsFalseWhenAStatementFails()
    {
        $this->db->nextExecuteResult = false;

        $result = $this->db->insertBulk('users', array(array('login' => 'a'), array('login' => 'b')), null, 1);

        $this->assertFalse($result);
        $this->assertCount(1, $this->db->preparedQueries, 'it stops at the first failure');
        $this->assertSame(1, $this->db->fake->rollbackCount);
        $this->assertSame(0, $this->db->fake->commitCount);
    }

    public function testInsertBulkRejectsARowWithDifferentColumns()
    {
        try {
            $this->db->insertBulk('users', array(
                array('login' => 'a', 'age' => 1),
                array('login' => 'b'),
            ));
            $this->fail('A row with a missing column must be refused');
        } catch (Exception $e) {
            $this->assertStringContainsString('row 1 has 1 value(s) but 2 column(s) are expected', $e->getMessage());
        }

        $this->assertSame(array(), $this->db->preparedQueries);

        // The abandoned build leaves nothing behind for the next query.
        $built = $this->db->where('id', 1)->startQuery('SELECT * FROM users')->buildOnly();
        $this->assertSqlEquals('SELECT * FROM users WHERE id = ?', $built['sql']);
    }

    public function testInsertBulkRejectsARowWithOtherColumnNames()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("No value given for column 'age'");

        $this->db->insertBulk('users', array(
            array('login' => 'a', 'age' => 1),
            array('login' => 'b', 'is_admin' => 1),
        ));
    }

    public function testInsertBulkKeepsTheValueRulesOfInsert()
    {
        $this->db->insertBulk('users', array(
            array('login' => 'a', 'createdAt' => $this->db->now()),
            array('login' => 'b', 'createdAt' => $this->db->func('DATE(?)', array('2026-01-01'))),
        ));

        $this->assertSqlEquals(
            'INSERT INTO users (`login`, `createdAt`) VALUES (?, NOW()), (?, DATE(?))',
            $this->db->lastPrepared()
        );
        $this->assertSame(array('a', 'b', '2026-01-01'), $this->db->lastBoundValues());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("An array was given as the value of column 'login'");

        $this->db->insertBulk('users', array(array('login' => array('[F]' => array('NOW()')))));
    }

    public function testInsertBulkQuotesColumnNamesAndAppliesOptionsAndPrefix()
    {
        MysqliDb::$prefix = 't_';

        $this->db->setQueryOption('IGNORE')->insertBulk('users', array(array('a`) VALUES (1)#' => 1)));

        $this->assertSqlEquals('INSERT IGNORE INTO t_users (`a``) VALUES (1)#`) VALUES (?)', $this->db->lastPrepared());
    }

    public function testInsertBulkWithNoRowsDoesNothing()
    {
        $this->assertSame(0, $this->db->insertBulk('users', array()));
        $this->assertSame(array(), $this->db->preparedQueries);
    }

    public function testInsertBulkRefusesOnDuplicate()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('insertBulk() does not support onDuplicate()');

        $this->db->onDuplicate(array('age'))->insertBulk('users', array(array('login' => 'a', 'age' => 1)));
    }

    public function testInsertBulkShowsPlaceholdersInLastQuery()
    {
        $this->db->insertBulk('users', array(array('login' => 'secret-value')));

        $this->assertStringNotContainsString('secret-value', $this->db->getLastQuery());
        $this->assertStringContainsString('VALUES (?)', $this->db->getLastQuery());
    }

    // --- withTotalCount() / paginate() ------------------------------------------------

    public function testTotalCountComesFromASeparateCountQuery()
    {
        $this->db->resultRowsQueue = array(
            array(array('id' => 1), array('id' => 2)),
            array(array('COUNT(*)' => 57)),
        );

        $rows = $this->db->withTotalCount()->where('active', 1)->orderBy('id', 'asc')->get('users', array(0, 2));

        $this->assertCount(2, $rows);
        $this->assertSame(2, $this->db->count);
        $this->assertSame(57, $this->db->totalCount);

        $this->assertCount(2, $this->db->preparedQueries);
        $this->assertSqlEquals(
            'SELECT * FROM users WHERE active = ? ORDER BY id ASC LIMIT 0, 2',
            $this->db->preparedQueries[0]
        );
        $this->assertSqlEquals('SELECT COUNT(*) FROM users WHERE active = ?', $this->db->preparedQueries[1]);
        $this->assertSame(array(1), $this->db->lastBoundValues());
        $this->assertTrue($this->db->lastStatement()->closed);

        $this->assertStringContainsString('ORDER BY id ASC', $this->db->getLastQuery(), 'getLastQuery() still describes the page');
    }

    public function testCountQueryKeepsJoinsAndTheirBindValuesInOrder()
    {
        $this->db->resultRowsQueue = array(
            array(array('id' => 1)),
            array(array('COUNT(*)' => 9)),
        );

        $this->db->withTotalCount()
            ->join('orders o', 'o.userId = u.id', 'LEFT')
            ->joinWhere('orders o', 'o.status', 'paid')
            ->where('u.active', 1)
            ->get('users u', 1, 'u.id');

        $this->assertSqlEquals(
            'SELECT COUNT(*) FROM users u LEFT JOIN orders o on o.userId = u.id AND o.status = ? WHERE u.active = ?',
            $this->db->preparedQueries[1]
        );
        $this->assertSame(array('paid', 1), $this->db->lastBoundValues());
        $this->assertSame(9, $this->db->totalCount);
    }

    public function testShortPageNeedsNoCountQuery()
    {
        $this->db->resultRowsQueue = array(array(array('id' => 41), array('id' => 42)));

        $this->db->withTotalCount()->get('users', array(40, 20));

        $this->assertCount(1, $this->db->preparedQueries, 'the page came back short, so the total is known');
        $this->assertSame(42, $this->db->totalCount);
    }

    public function testEmptyFirstPageNeedsNoCountQuery()
    {
        $this->db->resultRowsQueue = array(array());

        $this->db->withTotalCount()->get('users', 20);

        $this->assertCount(1, $this->db->preparedQueries);
        $this->assertSame(0, $this->db->totalCount);
    }

    public function testNoLimitNeedsNoCountQuery()
    {
        $this->db->resultRowsQueue = array(array(array('id' => 1), array('id' => 2), array('id' => 3)));

        $this->db->withTotalCount()->get('users');

        $this->assertCount(1, $this->db->preparedQueries);
        $this->assertSqlEquals('SELECT * FROM users', $this->db->preparedQueries[0]);
        $this->assertSame(3, $this->db->totalCount);
    }

    public static function queriesCountCannotDescribe()
    {
        return array(
            'group by' => array(static function ($db) {
                $db->groupBy('customerId');
            }),
            'having' => array(static function ($db) {
                $db->having('COUNT(*) > 1');
            }),
            'distinct' => array(static function ($db) {
                $db->setQueryOption('DISTINCT');
            }),
        );
    }

    #[PHPUnit\Framework\Attributes\DataProvider('queriesCountCannotDescribe')]
    public function testGroupedQueriesFallBackToSqlCalcFoundRows($setUp)
    {
        $setUp($this->db);
        $this->db->withTotalCount()->get('users', 10);

        $this->assertCount(1, $this->db->preparedQueries);
        $this->assertSqlContains('SQL_CALC_FOUND_ROWS', $this->db->preparedQueries[0]);
    }

    public function testPaginateWorksOutTotalPagesFromTheCountQuery()
    {
        $this->db->resultRowsQueue = array(
            array(array('id' => 3), array('id' => 4)),
            array(array('COUNT(*)' => 5)),
        );
        $this->db->pageLimit = 2;

        $rows = $this->db->where('active', 1)->paginate('users', 2);

        $this->assertCount(2, $rows);
        $this->assertSame(5, $this->db->totalCount);
        $this->assertSame(3, $this->db->totalPages);
        $this->assertSqlEquals('SELECT * FROM users WHERE active = ? LIMIT 2, 2', $this->db->preparedQueries[0]);
        $this->assertSqlEquals('SELECT COUNT(*) FROM users WHERE active = ?', $this->db->preparedQueries[1]);
    }

    public function testWithTotalCountDoesNotLeakIntoTheNextQuery()
    {
        $this->db->withTotalCount()->get('users', 10);
        $this->db->preparedQueries = array();
        $this->db->resultRowsQueue = array(array(array('id' => 1)));

        $this->db->get('users', 1);

        $this->assertCount(1, $this->db->preparedQueries);
    }

    // --- cursor() ---------------------------------------------------------------------

    public function testCursorYieldsRowsOneAtATime()
    {
        $this->db->nextResultRows = array(
            array('id' => 1, 'login' => 'a'),
            array('id' => 2, 'login' => 'b'),
        );

        $cursor = $this->db->where('active', 1)->cursor('users', 10, 'id, login');

        $this->assertInstanceOf(Generator::class, $cursor);
        $this->assertSqlEquals('SELECT id, login FROM users WHERE active = ? LIMIT 10', $this->db->lastPrepared());
        $this->assertSame(2, $this->db->count, 'a buffered cursor knows its row count up front');

        $stmt = $this->db->lastStatement();
        $this->assertSame(1, $stmt->executeCount, 'the query runs when cursor() is called, not on first use');
        $this->assertFalse($stmt->closed);

        $this->assertSame(
            array(array('id' => 1, 'login' => 'a'), array('id' => 2, 'login' => 'b')),
            iterator_to_array($cursor)
        );
        $this->assertTrue($stmt->closed, 'the statement is closed when the loop is done');
    }

    public function testBuilderIsFreeForOtherQueriesInsideTheLoop()
    {
        $this->db->nextResultRows = array(array('id' => 1), array('id' => 2));

        $seen = array();
        foreach ($this->db->where('active', 1)->orderBy('id', 'asc')->cursor('users') as $row) {
            $this->db->where('userId', $row['id'])->update('logins', array('seen' => 1));
            $seen[] = TestableMysqliDb::normalize($this->db->lastPrepared());
        }

        $this->assertSame(
            array('UPDATE logins SET `seen` = ? WHERE userId = ?', 'UPDATE logins SET `seen` = ? WHERE userId = ?'),
            $seen
        );
    }

    public function testLeavingTheLoopEarlyClosesTheStatement()
    {
        $this->db->nextResultRows = array(array('id' => 1), array('id' => 2), array('id' => 3));

        $cursor = $this->db->cursor('users');
        $stmt = $this->db->lastStatement();

        foreach ($cursor as $row) {
            break;
        }
        unset($cursor);

        $this->assertTrue($stmt->closed);
    }

    public function testCursorHonoursTheReturnType()
    {
        $this->db->nextResultRows = array(array('id' => 1, 'login' => 'a'));

        $objects = iterator_to_array($this->db->objectBuilder()->cursor('users'));
        $this->assertInstanceOf(stdClass::class, $objects[0]);
        $this->assertSame('a', $objects[0]->login);

        $json = iterator_to_array($this->db->jsonBuilder()->cursor('users'));
        $this->assertSame(array('{"id":1,"login":"a"}'), $json);
    }

    public function testUnbufferedCursorDoesNotStoreTheResult()
    {
        $this->db->nextResultRows = array(array('id' => 1));

        $cursor = $this->db->cursor('users', null, '*', false);
        $stmt = $this->db->lastStatement();

        $this->assertFalse($stmt->stored);
        $this->assertSame(0, $this->db->count);
        $this->assertCount(1, iterator_to_array($cursor));
        $this->assertSame(0, $stmt->freeCount);
    }

    public function testCursorOverAFailedQueryYieldsNothing()
    {
        $this->db->nextExecuteThrows = 'Lock wait timeout exceeded';

        $cursor = $this->db->cursor('users');

        $this->assertSame(array(), iterator_to_array($cursor));
        $this->assertSame('Lock wait timeout exceeded', $this->db->getLastError());
        $this->assertTrue($this->db->lastStatement()->closed);
    }

    public function testCursorIsRefusedOnASubquery()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('cursor() cannot be used on a subquery object');

        MysqliDb::subQuery()->cursor('users');
    }

    // --- copy() -----------------------------------------------------------------------

    public function testCopyCarriesTheQueryBeingBuilt()
    {
        $copy = $this->db->where('active', 1)->copy();

        $built = $copy->startQuery('SELECT * FROM users')->buildOnly();
        $this->assertSqlEquals('SELECT * FROM users WHERE active = ?', $built['sql']);

        // ...and the original still has it too.
        $built = $this->db->startQuery('SELECT COUNT(*) FROM users')->buildOnly();
        $this->assertSqlEquals('SELECT COUNT(*) FROM users WHERE active = ?', $built['sql']);
    }

    public function testCopySharesTheConnection()
    {
        $db = new MysqliDb('localhost', 'user', 'pass', 'testdb');
        $handles = new ReflectionProperty(MysqliDb::class, '_mysqli');
        $handles->setValue($db, array('default' => new FakeMysqli()));

        $copy = $db->copy();

        $this->assertSame($db->mysqli(), $copy->mysqli());
    }
}
