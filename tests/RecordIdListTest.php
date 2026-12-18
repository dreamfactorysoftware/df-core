<?php

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\BatchException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Models\BaseModel;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Record id lists (?ids=1,2 and record id lists in the payload) are bound as
 * query parameters: integers for integer primary keys, strings otherwise.
 */
class RecordIdListTest extends \PHPUnit\Framework\TestCase
{
    public static function integerIds(): array
    {
        return [
            'single'               => ['1', [1]],
            'list'                 => ['1,2', [1, 2]],
            'spaces'               => ['1, 2', [1, 2]],
            'padded'               => [' 1 , 4 ', [1, 4]],
            'quoted'               => ["'1','2'", [1, 2]],
            'double quoted'        => ['"4"', [4]],
            'empty values skipped' => ['1,,2,', [1, 2]],
            'order kept'           => ['2,1', [2, 1]],
            'duplicates kept'      => ['1,1', [1, 1]],
            'signs and zeros'      => ['+1,-1,01', [1, -1, 1]],
            'array of ints'        => [[1, 2], [1, 2]],
            'array of strings'     => [['1', ' 2'], [1, 2]],
            'array of floats'      => [[1.0, 2.0], [1, 2]],
            'array with null'      => [[1, null, 2], [1, 2]],
            'leading zeros'        => ['007,000', [7, 0]],
            'largest'              => ['9223372036854775807', [PHP_INT_MAX]],
            'nothing'              => ['', []],
        ];
    }

    #[DataProvider('integerIds')]
    public function testIntegerKey($ids, array $expected)
    {
        $this->assertSame($expected, BaseModel::normalizeIds($ids, true));
    }

    public static function invalidIntegerIds(): array
    {
        return [
            'word'           => ['abc'],
            'word in list'   => ['1,abc'],
            'expression'     => ['1+1'],
            'parentheses'    => ['(1)'],
            'space inside'   => ['1 2'],
            'decimal'        => ['1.5'],
            'decimal zero'   => ['1.0'],
            'array element'  => [['1', 'x']],
            'float element'  => [[1.5]],
            'nested array'   => [[[1]]],
            'boolean'        => [[true]],
            'out of range'   => ['9223372036854775808'],
            'far too large'  => ['99999999999999999999'],
            'sign only'      => ['-'],
        ];
    }

    #[DataProvider('invalidIntegerIds')]
    public function testIntegerKeyRejectsOtherValues($ids)
    {
        $this->expectException(BadRequestException::class);
        BaseModel::normalizeIds($ids, true);
    }

    public static function stringIds(): array
    {
        return [
            'single'        => ['system.app.get.pre_process', ['system.app.get.pre_process']],
            'list'          => ['a.b, c.d', ['a.b', 'c.d']],
            'quoted'        => ["'a.b','c.d'", ['a.b', 'c.d']],
            'double quoted' => ['"a.b"', ['a.b']],
            'quoted spaces' => ["' a '", [' a ']],
            'text kept'     => ["it's (x)", ["it's (x)"]],
            'numbers'       => ['1,2', ['1', '2']],
            'array literal' => [["'a'", ' b'], ["'a'", ' b']],
            'array ints'    => [[1, 2], ['1', '2']],
        ];
    }

    #[DataProvider('stringIds')]
    public function testStringKey($ids, array $expected)
    {
        $this->assertSame($expected, BaseModel::normalizeIds($ids, false));
    }

    public function testSelectByIdsBindsIntegerIds()
    {
        IdListModel::$rows = [['id' => 1], ['id' => 2]];
        $result = IdListModel::selectByIds('1, 2', [], ['select' => ['id']]);

        $this->assertSame(IdListModel::$rows, $result);
        $this->assertSame('id IN (?,?)', IdListModel::$criteria['condition']);
        $this->assertSame([1, 2], IdListModel::$criteria['params']);
    }

    public function testSelectByIdsGroupsAnExistingCondition()
    {
        IdListModel::$rows = [['id' => 4]];
        IdListModel::selectByIds([4], [], ['select' => ['*'], 'condition' => '(`a` = ?) OR (`b` = ?)', 'params' => ['x', 'y']]);

        $this->assertSame('((`a` = ?) OR (`b` = ?)) AND (id IN (?))', IdListModel::$criteria['condition']);
        $this->assertSame(['x', 'y', 4], IdListModel::$criteria['params']);
    }

    public function testSelectByIdsRejectsNonIntegerIds()
    {
        IdListModel::$criteria = null;
        try {
            IdListModel::selectByIds('1,2x', [], ['select' => ['*']]);
            $this->fail('Accepted a non-integer id');
        } catch (BadRequestException $ex) {
            $this->assertNull(IdListModel::$criteria, 'no query should run');
        }
    }

    public function testSelectByIdsWithoutIds()
    {
        $this->expectException(BadRequestException::class);
        IdListModel::selectByIds(' , ', [], ['select' => ['*']]);
    }

    public function testSelectByIdsReportsMissingRecords()
    {
        IdListModel::$rows = [['id' => 1]];
        try {
            IdListModel::selectByIds('1,99', ['continue' => true], ['select' => ['*']]);
            $this->fail('Expected a batch error');
        } catch (BatchException $ex) {
            $response = $ex->getResponses();
            $this->assertSame(['id' => 1], $response[0]);
            $this->assertInstanceOf(NotFoundException::class, $response[1]);
            $this->assertStringContainsString("'99'", $response[1]->getMessage());
        }
    }

    public function testSelectByIdsBindsStringIds()
    {
        NamedIdListModel::$rows = [['name' => 'a.b'], ['name' => 'c.d']];
        NamedIdListModel::selectByIds("'a.b', c.d", [], ['select' => ['*']]);

        $this->assertSame('name IN (?,?)', NamedIdListModel::$criteria['condition']);
        $this->assertSame(['a.b', 'c.d'], NamedIdListModel::$criteria['params']);
    }
}

/** Captures the criteria selectByIds() builds instead of querying a database. */
class IdListModel extends BaseModel
{
    protected $table = 'id_list';

    public static $rows = [];
    public static $criteria;

    public static function selectByRequest(array $criteria = [], array $options = [])
    {
        static::$criteria = $criteria;

        return static::$rows;
    }
}

class NamedIdListModel extends IdListModel
{
    protected $table = 'named_id_list';
    protected $primaryKey = 'name';
    protected $keyType = 'string';
    public $incrementing = false;
}
