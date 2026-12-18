<?php

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Models\BaseModel;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * ?fields= takes '*' or column names, and ?related= takes relation names.
 * Records, including related records, show only the attributes their model shows.
 */
class FieldListTest extends \PHPUnit\Framework\TestCase
{
    public static function validFields(): array
    {
        return [
            'all'                    => ['*', ['*']],
            'list'                   => ['id,name', ['id', 'name']],
            'spaces'                 => [' id , name ', ['id', 'name']],
            'blank entries skipped'  => ['id,,name,', ['id', 'name']],
            'array'                  => [['id', 'name'], ['id', 'name']],
            'own table'              => ['field_list.name', ['field_list.name']],
            'own table, any case'    => ['Field_List.name', ['Field_List.name']],
            'underscore and digits'  => ['_x,name_2', ['_x', 'name_2']],
            'upper case'             => ['NAME', ['NAME']],
            'all plus hidden'        => ['*,password', ['*']],
            'hidden left out'        => ['id,name,password,pin', ['id', 'name']],
            'hidden in any case'     => ['name,PASSWORD', ['name']],
            'hidden qualified'       => ['name,field_list.password', ['name']],
            'only hidden'            => ['password', ['id']],
            'only hidden, qualified' => ['field_list.pin', ['id']],
            'empty string'           => ['', ['*']],
            'null'                   => [null, ['*']],
            'empty array'            => [[], ['*']],
        ];
    }

    #[DataProvider('validFields')]
    public function testValidFields($fields, array $expected)
    {
        $this->assertSame($expected, FieldListModel::cleanFields($fields));
    }

    public function testHiddenPrimaryKeyIsSelectable()
    {
        $this->assertSame(['id', 'name'], FieldListKeyModel::cleanFields('id,name,pin'));
        $this->assertSame(['id'], FieldListKeyModel::cleanFields('pin'));
    }

    public static function invalidFields(): array
    {
        return [
            'alias'            => ['id,name as x'],
            'upper case alias' => ['NAME AS x'],
            'qualified alias'  => ['field_list.name as x'],
            'alias no as'      => ['name x'],
            'json path'        => ['config->host'],
            'json path arrow2' => ['config->>host'],
            'expression'       => ['count(*)'],
            'function'         => ['UPPER(name)'],
            'arithmetic'       => ['id+1'],
            'backticks'        => ['`name`'],
            'double quotes'    => ['"name"'],
            'single quotes'    => ["'name'"],
            'brackets'         => ['[name]'],
            'other table'      => ['user.name'],
            'schema qualified' => ['db.field_list.name'],
            'table star'       => ['field_list.*'],
            'leading digit'    => ['1name'],
            'dash'             => ['first-name'],
            'semicolon'        => ['id;name'],
            'non-string entry' => [[['id']]],
            'number entry'     => [[1]],
        ];
    }

    #[DataProvider('invalidFields')]
    public function testInvalidFields($fields)
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Invalid or unparsable field in fields request');

        FieldListModel::cleanFields($fields);
    }

    public function testInvalidFieldIsNamed()
    {
        try {
            FieldListModel::cleanFields('id, name as x');
            $this->fail('Expected a BadRequestException.');
        } catch (BadRequestException $ex) {
            $this->assertSame("Invalid or unparsable field in fields request: 'name as x'", $ex->getMessage());
            $this->assertSame(400, $ex->getStatusCode());
        }
    }

    public static function validRelated(): array
    {
        return [
            'one'                   => ['role_by_role_id', ['role_by_role_id']],
            'list'                  => ['a_by_b,c_by_d', ['a_by_b', 'c_by_d']],
            'spaces'                => [' a_by_b , c_by_d ', ['a_by_b', 'c_by_d']],
            'blank entries skipped' => ['a,,b,', ['a', 'b']],
            'nested'                => ['role_by_role_id.lookup_by_role_id', ['role_by_role_id.lookup_by_role_id']],
            'array'                 => [['a', 'b'], ['a', 'b']],
            'array keys ignored'    => [['x' => 'a'], ['a']],
            'empty string'          => ['', []],
            'null'                  => [null, []],
            'empty array'           => [[], []],
        ];
    }

    #[DataProvider('validRelated')]
    public function testValidRelated($related, array $expected)
    {
        $this->assertSame($expected, FieldListModel::cleanRelated($related));
    }

    public static function invalidRelated(): array
    {
        return [
            'column list'          => ['user_by_created_by_id:id,email'],
            'column list in array' => [['user_by_created_by_id:id,email,name as x']],
            'nested column list'   => ['a.b:id'],
            'alias'                => ['a as b'],
            'space inside'         => [['a b']],
            'empty segment'        => ['a..b'],
            'leading dot'          => ['.a'],
            'trailing dot'         => ['a.'],
            'star'                 => ['*'],
            'non-string entry'     => [[['a']]],
            'number entry'         => [[1]],
            'null entry'           => [[null]],
            'number'               => [5],
            'boolean'              => [true],
        ];
    }

    #[DataProvider('invalidRelated')]
    public function testInvalidRelated($related)
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Unknown relationship');

        FieldListModel::cleanRelated($related);
    }

    public function testRelatedRecordsShowOnlyVisibleAttributes()
    {
        $model = new FieldListModel();
        $model->setRawAttributes(['id' => 1, 'name' => 'parent', 'password' => 'p1', 'pin' => '1']);
        $child = new FieldListChildModel();
        $child->setRawAttributes(['id' => 2, 'label' => 'child', 'password' => 'p2', 'pin' => '2']);
        $grandChild = new FieldListModel();
        $grandChild->setRawAttributes(['id' => 3, 'name' => 'nested', 'password' => 'p3', 'pin' => '3']);
        $child->setRelation('owner', $grandChild);
        $model->setRelation('children', new Collection([$child]));
        $model->setRelation('owner', $grandChild);

        $result = FieldListModel::result(new Collection([$model]));

        $this->assertSame(
            [
                [
                    'id'       => 1,
                    'name'     => 'parent',
                    'children' => [['id' => 2, 'label' => 'child', 'owner' => ['id' => 3, 'name' => 'nested']]],
                    'owner'    => ['id' => 3, 'name' => 'nested'],
                ],
            ],
            $result
        );
    }
}

class FieldListModel extends BaseModel
{
    protected $table = 'field_list';

    protected $hidden = ['password', 'pin'];

    public static function result($response)
    {
        return static::cleanResult($response, ['*']);
    }
}

class FieldListKeyModel extends BaseModel
{
    protected $table = 'field_list_key';

    protected $hidden = ['id', 'pin'];
}

class FieldListChildModel extends BaseModel
{
    protected $table = 'field_list_child';

    protected $hidden = ['pin', 'password'];
}
