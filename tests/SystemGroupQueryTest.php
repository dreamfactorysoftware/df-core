<?php

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Models\BaseModel;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Ordering and grouping of system resource records (BaseModel::selectByRequest),
 * on an in-memory SQLite database.
 */
class SystemGroupQueryTest extends \PHPUnit\Framework\TestCase
{
    private $resolver;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->resolver = $capsule->getDatabaseManager();
        Model::setConnectionResolver($this->resolver);

        $schema = $capsule->getConnection()->getSchemaBuilder();
        $schema->create('group_query', function ($table) {
            $table->increments('id');
            $table->string('name');
            $table->string('type');
        });
        $capsule->getConnection()->table('group_query')->insert([
            ['name' => 'b', 'type' => 'file'],
            ['name' => 'c', 'type' => 'db'],
            ['name' => 'a', 'type' => 'file'],
        ]);
    }

    protected function tearDown(): void
    {
        Model::unsetConnectionResolver();
    }

    private function queries(callable $run): array
    {
        $connection = $this->resolver->connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $run();

        return array_column($connection->getQueryLog(), 'query');
    }

    public function testRecordsAreSortedByKeyByDefault()
    {
        $result = null;
        $queries = $this->queries(function () use (&$result) {
            $result = GroupQueryModel::selectByRequest(['select' => ['id', 'name']]);
        });

        $this->assertSame([1, 2, 3], array_column($result, 'id'));
        $this->assertStringContainsString('order by "id" asc', $queries[0]);
    }

    public function testOrderIsApplied()
    {
        $result = GroupQueryModel::selectByRequest(['select' => ['name'], 'order' => 'name DESC']);

        $this->assertSame(['c', 'b', 'a'], array_column($result, 'name'));
    }

    public function testGroupedRecordsAreSortedOnlyByTheGivenOrder()
    {
        $queries = $this->queries(function () {
            GroupQueryModel::selectByRequest(['select' => ['type'], 'group' => 'type']);
        });
        $this->assertStringContainsString('group by "type"', $queries[0]);
        $this->assertStringNotContainsString('order by', $queries[0]);

        $result = GroupQueryModel::selectByRequest(['select' => ['type'], 'group' => 'type', 'order' => 'type DESC']);
        $this->assertSame([['type' => 'file'], ['type' => 'db']], $result);
    }

    public static function databaseErrors(): array
    {
        return [
            'mysql grouping'      => [['42000', 1055, 'not in GROUP BY clause'], true],
            'postgresql grouping' => [['42803', 7, 'must appear in the GROUP BY clause'], true],
            'sql server grouping' => [['42000', 8120, 'not contained in either an aggregate'], true],
            'mysql other'         => [['42S22', 1054, 'Unknown column'], false],
            'connection'          => [['HY000', 2002, 'Connection refused'], false],
        ];
    }

    #[DataProvider('databaseErrors')]
    public function testGroupingErrorsAreRecognized(array $errorInfo, bool $expected)
    {
        $pdo = new \PDOException($errorInfo[2]);
        $pdo->errorInfo = $errorInfo;
        $ex = new QueryException('mysql', 'select 1', [], $pdo);

        $this->assertSame($expected, GroupQueryModel::grouping($ex));
    }

    public function testGroupingErrorIsAnsweredAsBadRequest()
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage("Invalid group: 'type'");
        GroupQueryErrorModel::selectByRequest(['select' => ['type'], 'group' => 'type']);
    }

    public function testOtherErrorsOfGroupedQueriesAreKept()
    {
        $this->expectException(QueryException::class);
        GroupQueryMissingModel::selectByRequest(['select' => ['type'], 'group' => 'type']);
    }
}

class GroupQueryModel extends BaseModel
{
    protected $table = 'group_query';

    public static function grouping(QueryException $ex)
    {
        return static::isGroupingError($ex);
    }
}

/** A model whose table does not exist, so every query fails. */
class GroupQueryMissingModel extends GroupQueryModel
{
    protected $table = 'group_query_missing';
}

/** Treats every database error of a grouped query as a grouping error. */
class GroupQueryErrorModel extends GroupQueryMissingModel
{
    protected static function isGroupingError(QueryException $ex)
    {
        return true;
    }
}
