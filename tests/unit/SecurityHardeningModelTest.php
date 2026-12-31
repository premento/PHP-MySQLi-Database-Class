<?php

/**
 * Model with a hidden column and typed fields, for the dbObject side of the audit.
 */
class TestAccountModel extends dbObject
{
    protected $dbTable = 'accounts';
    protected $primaryKey = 'id';
    protected $dbFields = array(
        'login' => array('text', 'required'),
        'age' => array('int'),
        'password' => array('text'),
    );
    protected $hidden = array('password');
    protected $relations = array(
        'owner' => array('hasOne', 'TestAccountModel', 'ownerId'),
    );
}

/**
 * dbObject regression tests for the security audit.
 */
class SecurityHardeningModelTest extends ModelTestCase
{
    // --- 3. array values skipped validation and were read as SQL --------------------

    public function testArrayValueFailsValidationInsteadOfBecomingSql()
    {
        $input = json_decode('{"login":"bob","age":{"[F]":["(SELECT COUNT(*) FROM admins)"]}}', true);

        $account = new TestAccountModel($input);

        $this->assertFalse($account->save());
        $this->assertSame(array(array('accounts.age' => 'invalid value')), $account->errors);
        $this->assertNull($this->db->lastPrepared(), 'nothing may reach the server');
    }

    public function testExpressionObjectsAreStillAllowedInModels()
    {
        $account = new TestAccountModel(array(
            'login' => $this->db->func('LOWER(?)', array('BOB')),
            'age' => 30,
        ));

        $this->assertNotFalse($account->save());
        $this->assertSame(
            'INSERT INTO accounts (`login`, `age`) VALUES (LOWER(?), ?)',
            TestableMysqliDb::normalize($this->db->lastPrepared())
        );
        $this->assertSame(array('BOB', 30), $this->db->lastBoundValues());
    }

    public function testModelWithoutFieldListRefusesArrayValues()
    {
        $loose = new TestLooseModel(array('name' => array('[F]' => array('NOW()'))));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("An array was given as the value of column 'name'");

        $loose->save();
    }

    // --- 7. hidden fields ------------------------------------------------------------

    public function testHiddenFieldsAreLeftOutOfEverySerialisedForm()
    {
        $account = new TestAccountModel(array('id' => 1, 'login' => 'bob', 'password' => 'hash'));

        $this->assertSame(array('id' => 1, 'login' => 'bob'), $account->toArray());
        $this->assertSame('{"id":1,"login":"bob"}', $account->toJson());
        $this->assertSame('{"id":1,"login":"bob"}', (string) $account);
        $this->assertSame('{"id":1,"login":"bob"}', json_encode($account));
        $this->assertSame('[{"id":1,"login":"bob"}]', json_encode(array($account)));

        $this->assertNull($account->password);
        $this->assertFalse(isset($account->password));

        // Server side code can still get at the value on purpose.
        $this->assertSame('hash', $account->data['password']);
    }

    public function testRelatedModelsHideTheirFieldsToo()
    {
        $owner = new TestAccountModel(array('id' => 2, 'login' => 'alice', 'password' => 'hash2'));
        $account = new TestAccountModel(array('id' => 1, 'login' => 'bob', 'password' => 'hash', 'owner' => $owner));

        $this->assertSame(
            array('id' => 1, 'login' => 'bob', 'owner' => array('id' => 2, 'login' => 'alice')),
            $account->toArray()
        );
        $this->assertStringNotContainsString('hash', $account->toJson());
    }

    public function testJsonBuilderResultsLeaveHiddenFieldsOut()
    {
        $this->db->nextResultRows = array(
            array('id' => 1, 'login' => 'bob', 'password' => 'hash'),
            array('id' => 2, 'login' => 'alice', 'password' => 'hash2'),
        );

        $json = TestAccountModel::JsonBuilder()->get();

        $this->assertSame('[{"id":1,"login":"bob"},{"id":2,"login":"alice"}]', $json);
    }

    public function testJsonBuilderGetOneLeavesHiddenFieldsOut()
    {
        $this->db->nextResultRows = array(array('id' => 1, 'login' => 'bob', 'password' => 'hash'));

        $this->assertSame('{"id":1,"login":"bob"}', TestAccountModel::JsonBuilder()->getOne());
    }

    // --- 11. table() ------------------------------------------------------------------

    public function testTableOnlyInstantiatesModels()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid table name for a virtual model: ArrayObject');

        dbObject::table('ArrayObject');
    }

    public function testTableStillBuildsVirtualModels()
    {
        $this->assertInstanceOf(dbObject::class, dbObject::table('audit_virtual_things'));
        $this->assertInstanceOf(TestAccountModel::class, dbObject::table('TestAccountModel'));
    }

    // --- 1 / 2 through the model proxy ------------------------------------------------

    public function testModelWhereRejectsStringKeyedArrays()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('array with string keys');

        TestAccountModel::where('login', array('<>' => 'x'));
    }

    public function testModelRawWhereWithoutValueStillWorks()
    {
        $this->db->nextResultRows = array(array('id' => 1, 'login' => 'bob', 'password' => 'hash'));

        TestAccountModel::where('id != ownerId')->where('login', 'DBNULL')->get();

        $this->assertSame(
            'SELECT * FROM accounts WHERE id != ownerId AND login = ?',
            TestableMysqliDb::normalize($this->db->lastPrepared())
        );
        $this->assertSame(array('DBNULL'), $this->db->lastBoundValues());
    }
}
