<?php

use PHPUnit\Framework\TestCase;

/**
 * MysqliDb wired to a stub connection but using the *real* _prepareQuery(), so the
 * mysqli error-mode handling in that method is actually exercised.
 */
class RealPrepareMysqliDb extends MysqliDb
{
    /** @var FakeMysqli */
    public $fake;

    /** @var int How many times connect() was called. */
    public $connectCalls = 0;

    public function __construct()
    {
        parent::__construct('localhost', 'user', 'pass', 'testdb');
        $this->fake = new FakeMysqli();
        $this->_mysqli['default'] = $this->fake;
    }

    public function mysqli()
    {
        return $this->fake;
    }

    public function connect($connectionName = 'default')
    {
        $this->connectCalls++;
        // Pretend the reconnect succeeded and the server is healthy again.
        $this->fake->prepareThrows = null;
        $this->fake->prepareReturnsFalse = false;
        $this->fake->errno = 0;
    }

    public function buildPrepared($sql)
    {
        $this->_query = $sql;

        return $this->_prepareQuery();
    }

    /** Execute a statement the way the query methods do. */
    public function run(&$stmt)
    {
        return $this->_executeStatement($stmt);
    }

    /** Release a statement the way the query methods do once its rows are read. */
    public function release($stmt)
    {
        $this->_closeStatement($stmt);
    }
}

/**
 * Since PHP 8.1 mysqli throws mysqli_sql_exception instead of returning false. Before
 * this was handled, _prepareQuery()'s own error reporting and the whole autoReconnect
 * feature were unreachable on any modern PHP.
 */
class PrepareErrorModeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        MysqliDb::$prefix = '';
    }

    public function testPrepareFailureIsReportedWithTheQueryText()
    {
        $db = new RealPrepareMysqliDb();
        $db->includeQueryInErrors = true;
        $db->fake->prepareThrows = 'You have an error in your SQL syntax';
        $db->fake->errno = 1064;

        try {
            $db->buildPrepared('SELECT * FROM bogus(');
            $this->fail('Expected _prepareQuery() to throw');
        } catch (mysqli_sql_exception $e) {
            $this->fail('mysqli_sql_exception leaked out of the library');
        } catch (Exception $e) {
            $this->assertStringContainsString('You have an error in your SQL syntax', $e->getMessage());
            $this->assertStringContainsString('SELECT * FROM bogus(', $e->getMessage());
            $this->assertSame(1064, $e->getCode());
        }
    }

    /**
     * Exception messages get shown and logged, so the statement text is not part of them
     * unless asked for. It stays available through getLastQuery().
     */
    public function testPrepareFailureDoesNotExposeTheQueryByDefault()
    {
        $db = new RealPrepareMysqliDb();
        $db->fake->prepareThrows = 'You have an error in your SQL syntax';
        $db->fake->errno = 1064;

        try {
            $db->buildPrepared('SELECT secret_column FROM secret_table WHERE (');
            $this->fail('Expected _prepareQuery() to throw');
        } catch (Exception $e) {
            $this->assertSame('You have an error in your SQL syntax', $e->getMessage());
            $this->assertStringNotContainsString('secret_table', $e->getMessage());
        }

        $this->assertSame('SELECT secret_column FROM secret_table WHERE (', $db->getLastQuery());
    }

    /**
     * A reconnect in the middle of a transaction would run the remaining statements in
     * autocommit mode on the new connection and commit half of the work.
     */
    public function testServerGoneAwayInsideATransactionDoesNotReconnect()
    {
        $db = new RealPrepareMysqliDb();
        $db->startTransaction();

        $db->fake->prepareThrows = 'MySQL server has gone away';
        $db->fake->errno = 2006;

        try {
            $db->buildPrepared('UPDATE accounts SET balance = balance - 10 WHERE id = 1');
            $this->fail('Expected the lost connection to be reported');
        } catch (Exception $e) {
            $this->assertSame(2006, $e->getCode());
            $this->assertStringContainsString('nothing was committed', $e->getMessage());
        }

        $this->assertSame(0, $db->connectCalls, 'no silent reconnect inside a transaction');

        $flag = new ReflectionProperty(MysqliDb::class, '_transaction_in_progress');
        $this->assertFalse($flag->getValue($db), 'the dead transaction is not left marked as open');
    }

    public function testServerGoneAwayWhileTablesAreLockedDoesNotReconnect()
    {
        $db = new RealPrepareMysqliDb();
        $db->lock('users');

        $db->fake->prepareThrows = 'MySQL server has gone away';
        $db->fake->errno = 2006;

        try {
            $db->buildPrepared('UPDATE users SET a = 1');
            $this->fail('Expected the lost connection to be reported');
        } catch (Exception $e) {
            $this->assertSame(2006, $e->getCode());
        }

        $this->assertSame(0, $db->connectCalls);
    }

    public function testReconnectStillHappensAfterUnlock()
    {
        $db = new RealPrepareMysqliDb();
        $db->lock('users');
        $db->unlock();

        $db->fake->prepareThrows = 'MySQL server has gone away';
        $db->fake->errno = 2006;

        $this->assertInstanceOf(FakeStatement::class, $db->buildPrepared('SELECT 1'));
        $this->assertSame(1, $db->connectCalls);
    }

    public function testPrepareFailureIsAlsoHandledWhenMysqliReturnsFalse()
    {
        $db = new RealPrepareMysqliDb();
        $db->fake->prepareReturnsFalse = true;
        $db->fake->error = 'legacy failure';
        $db->fake->errno = 1064;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('legacy failure');

        $db->buildPrepared('SELECT 1');
    }

    /**
     * "MySQL server has gone away" (2006) must trigger exactly one reconnect attempt.
     */
    public function testServerGoneAwayTriggersOneReconnect()
    {
        $db = new RealPrepareMysqliDb();
        $db->fake->prepareThrows = 'MySQL server has gone away';
        $db->fake->errno = 2006;

        $stmt = $db->buildPrepared('SELECT 1');

        $this->assertSame(1, $db->connectCalls, 'exactly one reconnect attempt');
        $this->assertInstanceOf(FakeStatement::class, $stmt, 'the retry returns a usable statement');
    }

    public function testReconnectIsNotAttemptedWhenDisabled()
    {
        $db = new RealPrepareMysqliDb();
        $db->autoReconnect = false;
        $db->fake->prepareThrows = 'MySQL server has gone away';
        $db->fake->errno = 2006;

        try {
            $db->buildPrepared('SELECT 1');
            $this->fail('Expected _prepareQuery() to throw');
        } catch (Exception $e) {
            $this->assertSame(0, $db->connectCalls);
        }
    }

    public function testSuccessfulPrepareReturnsTheStatement()
    {
        $db = new RealPrepareMysqliDb();

        $stmt = $db->buildPrepared('SELECT 1');

        $this->assertInstanceOf(FakeStatement::class, $stmt);
        $this->assertSame(array('SELECT 1'), $db->fake->preparedQueries);
    }

    // --- statement cache -----------------------------------------------------------------

    public function testStatementsAreNotReusedByDefault()
    {
        $db = new RealPrepareMysqliDb();

        $first = $db->buildPrepared('SELECT * FROM users WHERE id = ?');
        $db->release($first);
        $second = $db->buildPrepared('SELECT * FROM users WHERE id = ?');

        $this->assertNotSame($first, $second);
        $this->assertTrue($first->closed);
        $this->assertCount(2, $db->fake->preparedQueries);
    }

    public function testCacheReusesAStatementForTheSameSql()
    {
        $db = new RealPrepareMysqliDb();
        $db->statementCacheSize = 10;

        $first = $db->buildPrepared('SELECT * FROM users WHERE id = ?');
        $db->release($first);

        $this->assertFalse($first->closed, 'a cached statement stays open');
        $this->assertSame(1, $first->freeCount, 'but its result set is freed');

        $second = $db->buildPrepared('SELECT * FROM users WHERE id = ?');
        $other = $db->buildPrepared('SELECT * FROM users WHERE login = ?');

        $this->assertSame($first, $second);
        $this->assertNotSame($first, $other);
        $this->assertCount(2, $db->fake->preparedQueries, 'the repeated query was prepared once');
    }

    public function testCacheEvictsTheLeastRecentlyUsedStatement()
    {
        $db = new RealPrepareMysqliDb();
        $db->statementCacheSize = 2;

        $a = $db->buildPrepared('SELECT 1');
        $b = $db->buildPrepared('SELECT 2');
        $db->buildPrepared('SELECT 1');          // a is now the most recently used
        $c = $db->buildPrepared('SELECT 3');     // evicts b

        $this->assertFalse($a->closed);
        $this->assertTrue($b->closed);
        $this->assertFalse($c->closed);
        $this->assertSame($a, $db->buildPrepared('SELECT 1'));
    }

    public function testOnlyDataStatementsAreCached()
    {
        $db = new RealPrepareMysqliDb();
        $db->statementCacheSize = 10;

        $first = $db->buildPrepared('SHOW TABLES');
        $db->release($first);

        $this->assertTrue($first->closed);
        $this->assertNotSame($first, $db->buildPrepared('SHOW TABLES'));
    }

    public function testDisconnectClosesCachedStatements()
    {
        $db = new RealPrepareMysqliDb();
        $db->statementCacheSize = 10;

        $stmt = $db->buildPrepared('SELECT 1');
        $db->disconnect();

        $this->assertTrue($stmt->closed);
    }

    public function testCopyDoesNotCarryOpenStatements()
    {
        $db = new RealPrepareMysqliDb();
        $db->statementCacheSize = 10;
        $db->buildPrepared('SELECT 1');

        $copy = $db->copy();

        $cache = new ReflectionProperty(MysqliDb::class, '_statementCache');
        $this->assertSame(array(), $cache->getValue($copy));
        $this->assertNotSame(array(), $cache->getValue($db));
    }

    /**
     * A cached statement skips prepare(), which is where a dead connection is normally
     * noticed. The reconnect therefore has to happen when it fails to execute.
     */
    public function testCachedStatementOnADeadConnectionIsPreparedAgain()
    {
        $db = new RealPrepareMysqliDb();
        $db->statementCacheSize = 10;

        $stmt = $db->buildPrepared('SELECT 1');
        $dead = $stmt;
        $dead->throwOnExecute = 'MySQL server has gone away';
        $dead->throwErrno = 2006;

        $this->assertTrue($db->run($stmt));

        $this->assertSame(1, $db->connectCalls);
        $this->assertNotSame($dead, $stmt, 'the caller now holds the fresh statement');
        $this->assertSame(1, $stmt->executeCount);
        $this->assertTrue($dead->closed);
        $this->assertSame($stmt, $db->buildPrepared('SELECT 1'), 'and the fresh one is what the cache holds');
    }

    public function testCachedStatementOnADeadConnectionInsideATransactionThrows()
    {
        $db = new RealPrepareMysqliDb();
        $db->statementCacheSize = 10;
        $db->startTransaction();

        $stmt = $db->buildPrepared('UPDATE accounts SET balance = balance - 10 WHERE id = 1');
        $stmt->throwOnExecute = 'MySQL server has gone away';
        $stmt->throwErrno = 2006;

        try {
            $db->run($stmt);
            $this->fail('Expected the lost connection to be reported');
        } catch (Exception $e) {
            $this->assertSame(2006, $e->getCode());
        }

        $this->assertSame(0, $db->connectCalls);
    }

    public function testOtherExecuteErrorsDoNotTriggerAReconnect()
    {
        $db = new RealPrepareMysqliDb();
        $db->statementCacheSize = 10;

        $stmt = $db->buildPrepared('INSERT INTO users (login) VALUES (?)');
        $stmt->throwOnExecute = 'Duplicate entry';
        $stmt->throwErrno = 1062;

        $this->assertFalse($db->run($stmt));
        $this->assertSame(0, $db->connectCalls);
        $this->assertSame($stmt, $db->buildPrepared('INSERT INTO users (login) VALUES (?)'), 'the statement is still usable');
    }

    /**
     * An unprepared statement (LOCK, LOAD DATA) goes through queryUnprepared(), which
     * has the same two error conventions to deal with.
     */
    public function testUnpreparedQueryFailureIsTranslated()
    {
        $db = new RealPrepareMysqliDb();
        $db->fake->queryResult = false;
        $db->fake->errno = 1142;
        $db->fake->error = 'access denied';

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Unprepared Query Failed');

        $db->setLockMethod('READ');
        $db->lock('users');
    }
}
