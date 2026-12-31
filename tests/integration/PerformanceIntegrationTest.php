<?php

class IntegrationAuthor extends dbObject
{
    protected $dbTable = 'phpunit_authors';
    protected $relations = array(
        'books' => array('hasMany', 'IntegrationBook', 'authorId'),
    );
}

class IntegrationBook extends dbObject
{
    protected $dbTable = 'phpunit_books';
    protected $hidden = array('isbn');
}

/**
 * The performance features against a real server: insertBulk(), withTotalCount(),
 * cursor(), copy(), the statement cache and hasMany loading.
 */
class PerformanceIntegrationTest extends IntegrationTestCase
{
    private function statusCounter($name)
    {
        $row = $this->db->rawQueryOne("SHOW SESSION STATUS LIKE '" . $name . "'");

        return (int) $row['Value'];
    }

    private function seedUsers($count)
    {
        $this->createUsersTable();

        $rows = array();
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = array('login' => 'user' . $i, 'customerId' => $i % 5, 'active' => $i % 2);
        }

        return $this->db->insertBulk('users', $rows);
    }

    // --- insertBulk() -----------------------------------------------------------------

    public function testInsertBulkInsertsEveryRowAcrossChunks()
    {
        $this->createUsersTable();

        $rows = array();
        for ($i = 1; $i <= 1200; $i++) {
            $rows[] = array('login' => 'user' . $i, 'customerId' => $i, 'createdAt' => $this->db->now());
        }

        $this->assertSame(1200, $this->db->insertBulk('users', $rows, null, 500));
        $this->assertSame(1200, (int) $this->db->getValue('users', 'count(*)'));
        $this->assertSame(1200, (int) $this->db->where('login', 'user1200')->getValue('users', 'customerId'));
        $this->assertNotNull($this->db->where('login', 'user7')->getValue('users', 'createdAt'));
    }

    public function testInsertBulkFailureLeavesNothingBehind()
    {
        $this->createUsersTable();

        $rows = array();
        for ($i = 1; $i <= 30; $i++) {
            $rows[] = array('login' => 'user' . $i);
        }
        $rows[] = array('login' => 'user1');   // violates the unique key, in the last chunk

        $this->assertFalse($this->db->insertBulk('users', $rows, null, 10));
        $this->assertNotSame('', (string) $this->db->getLastError());
        $this->assertSame(0, (int) $this->db->getValue('users', 'count(*)'), 'the earlier chunks were rolled back');
    }

    public function testInsertBulkWithIgnoreSkipsDuplicates()
    {
        $this->createUsersTable();
        $this->db->insert('users', array('login' => 'user2'));

        $inserted = $this->db->setQueryOption('IGNORE')->insertBulk(
            'users',
            array(array('user1'), array('user2'), array('user3')),
            array('login')
        );

        $this->assertSame(2, $inserted);
        $this->assertSame(3, (int) $this->db->getValue('users', 'count(*)'));
    }

    // --- withTotalCount() / paginate() ------------------------------------------------

    public function testTotalCountMatchesTheUnlimitedQuery()
    {
        $this->seedUsers(25);

        $rows = $this->db->withTotalCount()->orderBy('id', 'asc')->get('users', array(0, 10));
        $this->assertCount(10, $rows);
        $this->assertSame(25, $this->db->totalCount);

        $rows = $this->db->withTotalCount()->where('active', 1)->get('users', array(0, 5));
        $this->assertCount(5, $rows);
        $this->assertSame(13, $this->db->totalCount);

        // last, short page: known without asking
        $rows = $this->db->withTotalCount()->orderBy('id', 'asc')->get('users', array(20, 10));
        $this->assertCount(5, $rows);
        $this->assertSame(25, $this->db->totalCount);

        // a page past the end
        $rows = $this->db->withTotalCount()->get('users', array(100, 10));
        $this->assertCount(0, $rows);
        $this->assertSame(25, $this->db->totalCount);
    }

    public function testTotalCountWithJoinAndBoundJoinCondition()
    {
        $this->seedUsers(10);
        $this->createTable('orders', 'id INT AUTO_INCREMENT PRIMARY KEY, userId INT, status VARCHAR(10)');

        $orders = array();
        for ($i = 1; $i <= 10; $i++) {
            $orders[] = array('userId' => $i, 'status' => 'paid');
            $orders[] = array('userId' => $i, 'status' => $i % 2 ? 'paid' : 'open');
        }
        $this->db->insertBulk('orders', $orders);

        $rows = $this->db->withTotalCount()
            ->join('orders o', 'o.userId = u.id', 'INNER')
            ->joinWhere('orders o', 'o.status', 'paid')
            ->where('u.active', 1)
            ->orderBy('o.id', 'asc')
            ->get('users u', 3, 'u.login, o.status');

        $this->assertCount(3, $rows);
        $this->assertSame(10, $this->db->totalCount, '5 active users, 2 paid orders each');
    }

    public function testGroupedQueryStillReportsTheNumberOfGroups()
    {
        $this->seedUsers(25);

        $rows = $this->db->withTotalCount()->groupBy('customerId')->get('users', 2, 'customerId, COUNT(*) AS n');

        $this->assertCount(2, $rows);
        $this->assertSame(5, $this->db->totalCount);
    }

    public function testPaginateReportsTotalPages()
    {
        $this->seedUsers(25);
        $this->db->pageLimit = 10;

        $rows = $this->db->orderBy('id', 'asc')->paginate('users', 2);

        $this->assertCount(10, $rows);
        $this->assertSame('user11', $rows[0]['login']);
        $this->assertSame(25, $this->db->totalCount);
        $this->assertSame(3, $this->db->totalPages);
    }

    // --- cursor() ---------------------------------------------------------------------

    public function testBufferedCursorAllowsQueriesInsideTheLoop()
    {
        $this->seedUsers(50);

        $seen = 0;
        foreach ($this->db->where('active', 1)->orderBy('id', 'asc')->cursor('users') as $user) {
            if ($seen === 0) {
                $this->assertSame(25, $this->db->count);
            }
            $this->db->where('id', $user['id'])->update('users', array('note' => 'seen'));
            $seen++;
        }

        $this->assertSame(25, $seen);
        $this->assertSame(25, (int) $this->db->where('note', 'seen')->getValue('users', 'count(*)'));
    }

    public function testUnbufferedCursorReadsEveryRowAndFreesTheConnection()
    {
        $this->seedUsers(50);

        $logins = array();
        foreach ($this->db->orderBy('id', 'asc')->cursor('users', null, 'id, login', false) as $user) {
            $logins[] = $user['login'];
        }

        $this->assertCount(50, $logins);
        $this->assertSame('user50', end($logins));

        // Leaving a loop early must not leave the connection stuck on unread rows.
        foreach ($this->db->cursor('users', null, 'id', false) as $user) {
            break;
        }
        unset($user);
        gc_collect_cycles();

        $this->assertSame(50, (int) $this->db->getValue('users', 'count(*)'));
    }

    public function testCursorObjectsAndLimit()
    {
        $this->seedUsers(10);

        $rows = iterator_to_array($this->db->objectBuilder()->orderBy('id', 'desc')->cursor('users', 3, 'login'));

        $this->assertCount(3, $rows);
        $this->assertSame('user10', $rows[0]->login);
    }

    // --- copy() -----------------------------------------------------------------------

    public function testCopyUsesTheSameConnectionAndSeesTheOpenTransaction()
    {
        $this->seedUsers(3);

        $before = $this->statusCounter('Threads_connected');
        $id = $this->db->rawQueryValue('SELECT CONNECTION_ID() LIMIT 1');

        $this->db->startTransaction();
        $this->db->insert('users', array('login' => 'pending'));

        $copy = $this->db->where('login', 'pending')->copy();

        $this->assertSame($id, $copy->rawQueryValue('SELECT CONNECTION_ID() LIMIT 1'));
        $this->assertTrue($copy->where('login', 'pending')->has('users'), 'the uncommitted row is visible to the copy');
        $this->assertSame($before, $this->statusCounter('Threads_connected'), 'no second connection was opened');

        $this->db->rollback();
        $this->assertFalse($this->db->where('login', 'pending')->has('users'));
    }

    public function testCopyRunsTheCopiedQuery()
    {
        $this->seedUsers(10);

        $this->db->where('active', 1);
        $count = $this->db->copy()->getValue('users', 'count(*)');
        $rows = $this->db->get('users', 2);

        $this->assertSame(5, (int) $count);
        $this->assertCount(2, $rows);
    }

    // --- statement cache --------------------------------------------------------------

    public function testStatementCachePreparesARepeatedQueryOnce()
    {
        $this->seedUsers(20);
        $this->db->statementCacheSize = 10;

        $before = $this->statusCounter('Com_stmt_prepare');

        $logins = array();
        for ($i = 1; $i <= 20; $i++) {
            $logins[] = $this->db->where('id', $i)->getValue('users', 'login');
            $this->db->where('id', $i)->update('users', array('score' => $i / 2));
        }

        // 2 for the two distinct statements, 1 for this SHOW STATUS itself
        $this->assertSame(3, $this->statusCounter('Com_stmt_prepare') - $before);
        $this->assertSame('user1', $logins[0]);
        $this->assertSame('user20', $logins[19]);
        $this->assertEquals(10.0, $this->db->where('id', 20)->getValue('users', 'score'));
    }

    public function testStatementCacheSurvivesALostConnection()
    {
        $this->seedUsers(5);
        $this->db->statementCacheSize = 10;

        $this->assertSame('user1', $this->db->where('id', 1)->getValue('users', 'login'));

        // Kill this connection from a second one, as a server restart or a timeout would.
        $id = (int) $this->db->rawQueryValue('SELECT CONNECTION_ID() LIMIT 1');
        $config = self::dbConfig();
        $killer = new mysqli($config['host'], $config['username'], $config['password'], $config['db'], $config['port']);
        $killer->query('KILL ' . $id);
        $killer->close();
        usleep(200000);

        // Same SQL as before, so this comes from the cache and fails to execute first.
        $this->assertSame('user2', $this->db->where('id', 2)->getValue('users', 'login'));
        $this->assertNotSame($id, (int) $this->db->rawQueryValue('SELECT CONNECTION_ID() LIMIT 1'));
    }

    // --- dbObject ---------------------------------------------------------------------

    private function seedAuthors()
    {
        $this->createTable('authors', 'id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20)');
        $this->createTable('books', 'id INT AUTO_INCREMENT PRIMARY KEY, authorId INT, title VARCHAR(20), isbn VARCHAR(20)');

        $this->db->insertBulk('authors', array(array('Ann'), array('Bob'), array('Cy')), array('name'));
        $this->db->insertBulk('books', array(
            array(1, 'One', 'x1'),
            array(3, 'Two', 'x2'),
            array(1, 'Three', 'x3'),
        ), array('authorId', 'title', 'isbn'));

        // The models name their tables in full.
        MysqliDb::$prefix = '';
    }

    public function testWithLoadsHasManyInOneExtraQuery()
    {
        $this->seedAuthors();

        $this->db->setTrace(true);
        $authors = IntegrationAuthor::with('books')->orderBy('id', 'asc')->get();
        $queries = count($this->db->trace);
        $this->db->setTrace(false);

        $this->assertSame(2, $queries);
        $this->assertCount(3, $authors);
        $this->assertSame(array('One', 'Three'), array($authors[0]->books[0]->title, $authors[0]->books[1]->title));
        $this->assertNull($authors[1]->books);
        $this->assertSame('Two', $authors[2]->books[0]->title);

        $json = json_decode(json_encode($authors), true);
        $this->assertSame('One', $json[0]['books'][0]['title']);
        $this->assertArrayNotHasKey('isbn', $json[0]['books'][0]);
    }

    public function testModelCursor()
    {
        $this->seedAuthors();

        $titles = array();
        foreach (IntegrationBook::orderBy('id', 'asc')->cursor() as $book) {
            $this->assertInstanceOf(IntegrationBook::class, $book);
            $titles[] = $book->title;
        }

        $this->assertSame(array('One', 'Two', 'Three'), $titles);
    }
}
