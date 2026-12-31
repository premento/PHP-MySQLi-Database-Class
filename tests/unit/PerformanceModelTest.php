<?php

/**
 * Parent / child models for the relation loading tests.
 */
class TestAuthorModel extends dbObject
{
    protected $dbTable = 'authors';
    protected $primaryKey = 'id';
    protected $relations = array(
        'books' => array('hasMany', 'TestBookModel', 'authorId'),
    );
}

class TestBookModel extends dbObject
{
    protected $dbTable = 'books';
    protected $primaryKey = 'id';
    protected $hidden = array('isbn');
}

/**
 * dbObject side of the performance changes: with() on a hasMany relation, and cursor().
 */
class PerformanceModelTest extends ModelTestCase
{
    private function authorsAndBooks()
    {
        return array(
            array(
                array('id' => 1, 'name' => 'Ann'),
                array('id' => 2, 'name' => 'Bob'),
                array('id' => 3, 'name' => 'Cy'),
            ),
            array(
                array('id' => 10, 'authorId' => 1, 'title' => 'One', 'isbn' => 'x1'),
                array('id' => 11, 'authorId' => 3, 'title' => 'Two', 'isbn' => 'x2'),
                array('id' => 12, 'authorId' => 1, 'title' => 'Three', 'isbn' => 'x3'),
            ),
        );
    }

    /**
     * It used to be one query per author. Now the books of every author come from a
     * single IN query.
     */
    public function testWithLoadsAHasManyRelationInOneQuery()
    {
        $this->db->resultRowsQueue = $this->authorsAndBooks();

        $authors = TestAuthorModel::with('books')->get();

        $this->assertCount(2, $this->db->preparedQueries);
        $this->assertSame('SELECT * FROM authors', TestableMysqliDb::normalize($this->db->preparedQueries[0]));
        $this->assertSame(
            'SELECT * FROM books WHERE authorId IN ( ?, ?, ? )',
            TestableMysqliDb::normalize($this->db->preparedQueries[1])
        );
        $this->assertSame(array(1, 2, 3), $this->db->lastBoundValues());

        $this->assertCount(3, $authors);
        $this->assertContainsOnlyInstancesOf(TestAuthorModel::class, $authors);

        // Reading the relation uses what was loaded; it does not query again.
        $books = $authors[0]->books;
        $this->assertCount(2, $books);
        $this->assertContainsOnlyInstancesOf(TestBookModel::class, $books);
        $this->assertSame(array('One', 'Three'), array($books[0]->title, $books[1]->title));
        $this->assertNull($authors[1]->books, 'an author without books gets null, as before');
        $this->assertSame('Two', $authors[2]->books[0]->title);
        $this->assertCount(2, $this->db->preparedQueries, 'no further queries');
    }

    public function testLoadedRelationIsReadWithoutAQueryWhenATablePrefixIsSet()
    {
        MysqliDb::$prefix = 't_';
        $this->db->resultRowsQueue = $this->authorsAndBooks();

        $authors = TestAuthorModel::with('books')->get();

        $this->assertSame('SELECT * FROM t_books WHERE authorId IN ( ?, ?, ? )', TestableMysqliDb::normalize($this->db->preparedQueries[1]));
        $this->assertCount(2, $authors[0]->books);
        $this->assertNull($authors[1]->books);
        $this->assertCount(2, $this->db->preparedQueries);
    }

    public function testArrayBuilderGetsTheChildrenAsRows()
    {
        $this->db->resultRowsQueue = $this->authorsAndBooks();

        $authors = TestAuthorModel::ArrayBuilder()->with('books')->get();

        $this->assertCount(2, $this->db->preparedQueries);
        $this->assertSame('Ann', $authors[0]['name']);
        $this->assertSame(array('One', 'Three'), array_column($authors[0]['books'], 'title'));
        $this->assertNull($authors[1]['books']);
        $this->assertSame(array('Two'), array_column($authors[2]['books'], 'title'));
    }

    public function testJsonBuilderKeepsItsNestedFormAndHidesFields()
    {
        $this->db->resultRowsQueue = $this->authorsAndBooks();

        $authors = json_decode(TestAuthorModel::JsonBuilder()->with('books')->get(), true);

        $this->assertCount(2, $this->db->preparedQueries);
        $this->assertSame(
            array(
                array('id' => 10, 'authorId' => 1, 'title' => 'One'),
                array('id' => 12, 'authorId' => 1, 'title' => 'Three'),
            ),
            json_decode($authors[0]['books'], true),
            'the relation is still a JSON string, and the hidden isbn is left out'
        );
        $this->assertNull($authors[1]['books']);
    }

    public function testToArrayOfALoadedModelDoesNotQueryAgain()
    {
        $this->db->resultRowsQueue = $this->authorsAndBooks();

        $authors = TestAuthorModel::with('books')->get();
        $array = $authors[0]->toArray();

        $this->assertSame(array('One', 'Three'), array_column($array['books'], 'title'));
        $this->assertArrayNotHasKey('isbn', $array['books'][0]);
        $this->assertCount(2, $this->db->preparedQueries);
    }

    public function testPaginateLoadsTheRelationInOneQueryToo()
    {
        $rows = $this->authorsAndBooks();
        // page (3 rows, shorter than the page size, so no COUNT query), then the books
        $this->db->resultRowsQueue = $rows;
        TestAuthorModel::$pageLimit = 20;

        $authors = TestAuthorModel::with('books')->paginate(1);

        $this->assertCount(2, $this->db->preparedQueries);
        $this->assertSame(3, TestAuthorModel::$totalCount);
        $this->assertCount(2, $authors[0]->books);
    }

    public function testLargeResultsAreLoadedInBatchesOfAThousandParents()
    {
        $parents = array();
        for ($i = 1; $i <= 2500; $i++) {
            $parents[] = array('id' => $i, 'name' => 'a' . $i);
        }
        $this->db->resultRowsQueue = array($parents, array(), array(), array());

        TestAuthorModel::ArrayBuilder()->with('books')->get();

        $this->assertCount(4, $this->db->preparedQueries, 'one query for the parents, three for 2,500 ids');
        $this->assertSame(500, substr_count($this->db->preparedQueries[3], '?'));
    }

    /**
     * Without with(), a relation is still loaded on demand, one object at a time.
     */
    public function testRelationsAreStillLazyWithoutWith()
    {
        $rows = $this->authorsAndBooks();
        $this->db->resultRowsQueue = array($rows[0]);

        $authors = TestAuthorModel::get();
        $this->assertCount(1, $this->db->preparedQueries);

        $this->db->resultRowsQueue = array(array($rows[1][0], $rows[1][2]));
        $books = $authors[0]->books;

        $this->assertCount(2, $this->db->preparedQueries);
        $this->assertSame(
            'SELECT * FROM books WHERE authorId = ?',
            TestableMysqliDb::normalize($this->db->preparedQueries[1])
        );
        $this->assertCount(2, $books);
    }

    // --- cursor() ---------------------------------------------------------------------

    public function testModelCursorYieldsModels()
    {
        $this->db->nextResultRows = array(
            array('id' => 10, 'authorId' => 1, 'title' => 'One', 'isbn' => 'x1'),
            array('id' => 11, 'authorId' => 3, 'title' => 'Two', 'isbn' => 'x2'),
        );

        $cursor = TestBookModel::where('authorId', 0, '>')->orderBy('id', 'asc')->cursor(100);

        $this->assertInstanceOf(Generator::class, $cursor);
        $this->assertSame(
            'SELECT * FROM books WHERE authorId > ? ORDER BY id ASC LIMIT 100',
            TestableMysqliDb::normalize($this->db->lastPrepared())
        );

        $titles = array();
        foreach ($cursor as $book) {
            $this->assertInstanceOf(TestBookModel::class, $book);
            $this->assertFalse($book->isNew);
            $titles[] = $book->title;
        }

        $this->assertSame(array('One', 'Two'), $titles);
    }

    public function testModelCursorHonoursTheReturnTypeAndHiddenFields()
    {
        $this->db->nextResultRows = array(array('id' => 10, 'title' => 'One', 'isbn' => 'x1'));

        $this->assertSame(
            array('{"id":10,"title":"One"}'),
            iterator_to_array(TestBookModel::JsonBuilder()->cursor())
        );

        $this->assertSame(
            array(array('id' => 10, 'title' => 'One', 'isbn' => 'x1')),
            iterator_to_array(TestBookModel::ArrayBuilder()->cursor())
        );
    }

    public function testModelCursorRefusesWith()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('cursor() does not support with()');

        TestAuthorModel::with('books')->cursor();
    }
}
