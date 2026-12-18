<?php

use DreamFactory\Core\Components\DbRequestCriteria;
use DreamFactory\Core\Database\Schema\ColumnSchema;
use DreamFactory\Core\Enums\DbSimpleTypes;
use DreamFactory\Core\Exceptions\BadRequestException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Filter values on system resources (DbRequestCriteria) are bound as query
 * parameters. Only the recognized no-argument SQL functions, such as NOW() or
 * (NOW()), are used as written. Filter strings here contain no "{", so lookup
 * replacement needs no application container.
 */
class SystemFilterValueTest extends \PHPUnit\Framework\TestCase
{
    private function fields(): array
    {
        $fields = [];
        foreach ([
                     'id'        => DbSimpleTypes::TYPE_ID,
                     'name'      => DbSimpleTypes::TYPE_STRING,
                     'is_active' => DbSimpleTypes::TYPE_BOOLEAN,
                     'born'      => null,
                 ] as $name => $type) {
            $col = new ColumnSchema(['name' => $name, 'type' => $type]);
            $col->quotedName = '`' . $name . '`';
            $fields[$name] = $col;
        }

        return $fields;
    }

    /** @return array{0: string, 1: array} emitted SQL and bound values */
    private function convert(string $filter, array $inParams = []): array
    {
        $native = (new SystemFilterHost())->convert($filter, $inParams, $this->fields());

        return [$native['where'], $native['params']];
    }

    public static function boundFilters(): array
    {
        return [
            'quoted string'       => ["name = 'admin'", '`name` = ?', ['admin']],
            'double quoted'       => ['name="admin"', '`name` = ?', ['admin']],
            'bare string'         => ['name = admin', '`name` = ?', ['admin']],
            'integer'             => ['id > 2', '`id` > ?', [2]],
            'value list'          => ['id in (1, 3)', '`id` IN (?,?)', [1, 3]],
            'string list'         => ['name in ("a","b")', '`name` IN (?,?)', ['a', 'b']],
            'like'                => ["name like 'web%'", '`name` LIKE ?', ['web%']],
            'contains'            => ['name contains port', '`name` LIKE ?', ['%port%']],
            'starts with'         => ['name starts with web', '`name` LIKE ?', ['web%']],
            'ends with'           => ['name ends with ile', '`name` LIKE ?', ['%ile']],
            'not in'              => ['id not in (1,2)', '`id` NOT IN (?,?)', [1, 2]],
            'is null'             => ['name is null', '`name` IS NULL', []],
            'and'                 => ['(id > 1) and (name = x)', '(`id` > ?) AND (`name` = ?)', [1, 'x']],
            'bare or'             => ['id = 1 or id = 5', '(`id` = ?) OR (`id` = ?)', [1, 5]],
            'wrapped bare or'     => ['(id=1 OR id=2)', '((`id` = ?) OR (`id` = ?))', [1, 2]],
            'nested'              => ['((id = 1) or (id = 2)) and (name = x)', '((`id` = ?) OR (`id` = ?)) AND (`name` = ?)', [1, 2, 'x']],
            'not'                 => ['NOT (id = 1)', 'NOT(`id` = ?)', [1]],
            'between'             => ['id between 2 and 4', '(`id` >= ?) AND (`id` <= ?)', [2, 4]],
            'parens in quotes'    => ['name = "Carol (ops)"', '`name` = ?', ['Carol (ops)']],
            'open paren in quote' => ['(name like "%(%") or (id = 1)', '(`name` LIKE ?) OR (`id` = ?)', ['%(%', 1]],
            'number in parens'    => ['id = (2)', '`id` = ?', [2]],
            'list item in parens' => ['id in (1,(2))', '`id` IN (?,?)', [1, 2]],
            'string in parens'    => ["name = ('admin')", '`name` = ?', ['admin']],
            'text in parens'      => ['name = (admin)', '`name` = ?', ['(admin)']],
            'expression'          => ['name = (1 + 1)', '`name` = ?', ['(1 + 1)']],
            'call with argument'  => ['name = (CHAR(65))', '`name` = ?', ['(CHAR(65))']],
            'unlisted function'   => ['born < LOCALTIMESTAMP()', '`born` < ?', ['LOCALTIMESTAMP()']],
            'double parentheses'  => ['born < ((NOW()))', '`born` < ?', ['((NOW()))']],
            'quoted function'     => ["born < 'NOW()'", '`born` < ?', ['NOW()']],
        ];
    }

    #[DataProvider('boundFilters')]
    public function testValuesAreBound(string $filter, string $expectedSql, array $expectedParams)
    {
        $this->assertSame([$expectedSql, $expectedParams], $this->convert($filter));
    }

    public static function functionFilters(): array
    {
        return [
            'bare'            => ['born < NOW()', '`born` < NOW()'],
            'parenthesized'   => ['born < (NOW())', '`born` < (NOW())'],
            'wrapped'         => ['(born < NOW())', '(`born` < NOW())'],
            'lowercase'       => ['born <= now()', '`born` <= now()'],
            'other function'  => ['born >= CURRENT_DATE()', '`born` >= CURRENT_DATE()'],
            'in a group'      => ['(id = 1) or (born < (NOW()))', '(`id` = ?) OR (`born` < (NOW()))'],
        ];
    }

    #[DataProvider('functionFilters')]
    public function testRecognizedFunctionsAreUsedAsWritten(string $filter, string $expectedSql)
    {
        $this->assertSame($expectedSql, $this->convert($filter)[0]);
    }

    public static function integerFieldValues(): array
    {
        return [['id = (1+1)'], ['id = 1abc'], ['id in (1,(2+0))'], ['id = (id)']];
    }

    #[DataProvider('integerFieldValues')]
    public function testIntegerFieldsTakeOnlyIntegers(string $filter)
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('must be a valid integer');
        $this->convert($filter);
    }

    public static function booleanValues(): array
    {
        return [
            'true'          => ['is_active = true', [true]],
            'TRUE'          => ['is_active = TRUE', [true]],
            'one'           => ['is_active = 1', [true]],
            'false'         => ['is_active = false', [false]],
            'quoted false'  => ["is_active = 'false'", [false]],
            'zero'          => ['is_active = 0', [false]],
            'other'         => ['is_active = maybe', ['maybe']],
        ];
    }

    #[DataProvider('booleanValues')]
    public function testBooleanValues(string $filter, array $expected)
    {
        $this->assertSame(['`is_active` = ?', $expected], $this->convert($filter));
    }

    public function testParamValues()
    {
        $this->assertSame(['`name` = ?', ['abc']], $this->convert('name = :p', [':p' => 'abc']));
        $this->assertSame(['`id` = ?', [7]], $this->convert('id = :p', [':p' => 7]));
        $this->assertSame(['`name` = ?', ['(abc)']], $this->convert('name = :p', [':p' => '(abc)']));
        $this->assertSame(['`born` > ?', ['NOW()']], $this->convert('born > :p', [':p' => 'NOW()']));
        $this->assertSame(['`born` > (NOW())', []], $this->convert('born > :p', [':p' => '(NOW())']));
        $this->assertSame(['`name` = ?', [null]], $this->convert('name = :p', [':p' => null]));
        $this->assertSame(['`is_active` = ?', [true]], $this->convert('is_active = :p', [':p' => true]));
    }

    public static function listParamValues(): array
    {
        return [
            'list'   => [['a', 'b']],
            'empty'  => [[]],
            'object' => [['x' => 'a']],
        ];
    }

    #[DataProvider('listParamValues')]
    public function testParamValuesAreSingleValues(array $value)
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage("Filter parameter ':p' must be a single value.");
        $this->convert('name = :p', [':p' => $value]);
    }

    public function testNorIsRefused()
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage("Logical operator 'NOR' is not supported");
        $this->convert('(id = 1) NOR (id = 2)');
    }

    public static function unbalancedFilters(): array
    {
        return [
            ['id = 1) OR (id > 0'],
            ['(id = 1)) OR ((id > 0)'],
            ['born < NOW())'],
            ['((born < NOW())'],
            ['born < NOW('],
            ['name = abc('],
            ['(id > 0) and (born < NOW('],
        ];
    }

    #[DataProvider('unbalancedFilters')]
    public function testUnbalancedFiltersAreRefused(string $filter)
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('Unbalanced parentheses');
        $this->convert($filter);
    }

    public function testUnknownFieldIsRefused()
    {
        $this->expectException(BadRequestException::class);
        $this->convert('(id = 1) or (nosuch = 1)');
    }

    public function testSelectionCriteriaKeepOnlyPositionalParams()
    {
        $host = new SystemFilterHost();
        $host->setRequest(['filter' => 'name = :n', 'limit' => 5], ['params' => [':n' => 'admin']], $this->fields());
        $criteria = $host->criteria();

        $this->assertSame('`name` = ?', $criteria['condition']);
        $this->assertSame(['admin'], $criteria['params']);
        $this->assertSame(5, $criteria['limit']);
    }

    public static function hiddenFieldUses(): array
    {
        return [
            'filter'           => [['filter' => "pin like 'a%'"], "filter request: 'pin'"],
            'filter in group'  => [['filter' => "(id > 0) and (PIN = 'x')"], "filter request: 'PIN'"],
            'order'            => [['order' => 'name, pin desc'], "Invalid order: 'pin desc'"],
            'order alias'      => [['sort' => 'pin'], "Invalid order: 'pin'"],
            'order qualified'  => [['order' => 'user.pin asc'], "Invalid order: 'user.pin asc'"],
            'order json path'  => [['order' => 'pin->x'], "Invalid order: 'pin->x'"],
            'order quoted'     => [['order' => '`pin`'], "Invalid order: '`pin`'"],
            'group'            => [['group' => 'name,pin'], "Invalid group: 'pin'"],
        ];
    }

    #[DataProvider('hiddenFieldUses')]
    public function testHiddenFieldsAreNotQueried(array $parameters, string $message)
    {
        $fields = $this->fields();
        $fields['pin'] = new ColumnSchema(['name' => 'pin', 'type' => DbSimpleTypes::TYPE_STRING]);
        $fields['pin']->quotedName = '`pin`';
        $host = new SystemFilterHost();
        $host->setRequest($parameters, [], $fields, ['pin', 'id']);

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage($message);
        $host->criteria();
    }

    public function testVisibleFieldsAndHiddenKeyAreQueried()
    {
        $fields = $this->fields();
        $fields['pin'] = new ColumnSchema(['name' => 'pin', 'type' => DbSimpleTypes::TYPE_STRING]);
        $host = new SystemFilterHost();
        $host->setRequest(
            ['filter' => '(id = 2) and (name = x)', 'order' => 'name, id desc', 'group' => 'name'],
            [],
            $fields,
            ['pin', 'id']
        );
        $criteria = $host->criteria();

        $this->assertSame('(`id` = ?) AND (`name` = ?)', $criteria['condition']);
        $this->assertSame([2, 'x'], $criteria['params']);
        $this->assertSame('name,id DESC', $criteria['order']);
        $this->assertSame('name', $criteria['group']);
    }

    public static function filtersThatAreNotStrings(): array
    {
        return [
            'object'      => [['origin' => 'x']],
            'list'        => [["name = 'x'"]],
            'empty list'  => [[]],
            'number'      => [5],
            'boolean'     => [false],
        ];
    }

    #[DataProvider('filtersThatAreNotStrings')]
    public function testFilterMustBeAString($filter)
    {
        $host = new SystemFilterHost();
        $host->setRequest(['filter' => "name = 'x'"], ['filter' => $filter], $this->fields());

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('The filter must be a string');
        $host->criteria();
    }

    public function testSelectionCriteriaWithoutFilter()
    {
        $host = new SystemFilterHost();
        $host->setRequest(['order' => 'name desc'], ['params' => [':n' => 'admin']], $this->fields());
        $criteria = $host->criteria();

        $this->assertArrayNotHasKey('condition', $criteria);
        $this->assertSame([], $criteria['params']);
        $this->assertSame('name DESC', $criteria['order']);
    }

    public static function validOrderAndGroup(): array
    {
        return [
            'single'             => [['order' => 'name'], 'order', 'name'],
            'direction any case' => [['order' => 'name Desc, id asc'], 'order', 'name DESC,id ASC'],
            'extra spaces'       => [['order' => '  name   desc ,id '], 'order', 'name DESC,id'],
            'own table'          => [['order' => 'user.name desc'], 'order', 'name DESC'],
            'own table any case' => [['order' => 'USER.Name'], 'order', 'name'],
            'column any case'    => [['order' => 'NAME DESC'], 'order', 'name DESC'],
            'sort alias'         => [['sort' => 'name'], 'order', 'name'],
            'order_by alias'     => [['order_by' => 'id desc'], 'order', 'id DESC'],
            'blank terms'        => [['order' => 'name,,id,'], 'order', 'name,id'],
            'group'              => [['group' => 'name, is_active'], 'group', 'name,is_active'],
            'group qualified'    => [['group' => 'user.name'], 'group', 'name'],
            'group_by alias'     => [['group_by' => 'name'], 'group', 'name'],
        ];
    }

    #[DataProvider('validOrderAndGroup')]
    public function testOrderAndGroupUseModelColumns(array $parameters, string $option, string $expected)
    {
        $host = new SystemFilterHost();
        $host->setRequest($parameters, [], $this->fields());

        $this->assertSame($expected, $host->criteria()[$option]);
    }

    public function testOrderAndGroupFromPayload()
    {
        $host = new SystemFilterHost();
        $host->setRequest([], ['order' => 'name desc', 'group' => 'name'], $this->fields());
        $criteria = $host->criteria();

        $this->assertSame('name DESC', $criteria['order']);
        $this->assertSame('name', $criteria['group']);
    }

    public function testBlankOrderAndGroupAreLeftOut()
    {
        $host = new SystemFilterHost();
        $host->setRequest(['order' => ' , ', 'group' => ''], [], $this->fields());
        $criteria = $host->criteria();

        $this->assertArrayNotHasKey('order', $criteria);
        $this->assertArrayNotHasKey('group', $criteria);
    }

    public static function invalidOrderAndGroup(): array
    {
        return [
            'unknown column'       => [['order' => 'nosuch'], "Invalid order: 'nosuch'"],
            'unknown after known'  => [['order' => 'name, nosuch desc'], "Invalid order: 'nosuch desc'"],
            'unknown direction'    => [['order' => 'name sideways'], "Invalid order: 'name sideways'"],
            'two directions'       => [['order' => 'name asc desc'], "Invalid order: 'name asc desc'"],
            'other table'          => [['order' => 'role.name'], "Invalid order: 'role.name'"],
            'nested qualifier'     => [['order' => 'db.user.name'], "Invalid order: 'db.user.name'"],
            'expression'           => [['order' => 'length(name)'], "Invalid order: 'length(name)'"],
            'position'             => [['order' => '1'], "Invalid order: '1'"],
            'subselect'            => [['order' => '(select 1)'], "Invalid order: '(select 1)'"],
            'trailing text'        => [['order' => 'name desc limit 1'], "Invalid order: 'name desc limit 1'"],
            'sort alias unknown'   => [['sort' => 'nosuch'], "Invalid order: 'nosuch'"],
            'group unknown'        => [['group' => 'nosuch'], "Invalid group: 'nosuch'"],
            'group with direction' => [['group' => 'name desc'], "Invalid group: 'name desc'"],
            'group other table'    => [['group_by' => 'role.name'], "Invalid group: 'role.name'"],
        ];
    }

    #[DataProvider('invalidOrderAndGroup')]
    public function testOrderAndGroupOutsideModelColumnsAreRefused(array $parameters, string $message)
    {
        $host = new SystemFilterHost();
        $host->setRequest($parameters, [], $this->fields());

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage($message);
        $host->criteria();
    }

    public static function orderAndGroupThatAreNotStrings(): array
    {
        return [
            'list order'   => ['order', ['name']],
            'object order' => ['order', ['name' => 'desc']],
            'group list'   => ['group', ['name']],
            'boolean'      => ['order', true],
        ];
    }

    #[DataProvider('orderAndGroupThatAreNotStrings')]
    public function testOrderAndGroupMustBeStrings(string $option, $value)
    {
        $host = new SystemFilterHost();
        $host->setRequest([], [$option => $value], $this->fields());

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage("Invalid $option");
        $host->criteria();
    }
}

/** A minimal resource using the trait, with a stub request and model. */
class SystemFilterHost
{
    use DbRequestCriteria;

    protected $request;
    protected $payload = [];
    protected $fields = [];
    protected $hidden = [];

    public function convert($filter, array $params, array $fields)
    {
        return $this->convertFilterToNative($filter, $params, [], $fields);
    }

    public function setRequest(array $parameters, array $payload, array $fields, array $hidden = [])
    {
        $this->payload = $payload;
        $this->fields = $fields;
        $this->hidden = $hidden;
        $this->request = new class($parameters, $payload) {
            public function __construct(private array $parameters, private array $payload)
            {
            }

            public function getParameters()
            {
                return $this->parameters;
            }

            public function setParameters(array $parameters)
            {
                $this->parameters = $parameters;
            }

            public function getParameter($key, $default = null)
            {
                return $this->parameters[$key] ?? $default;
            }

            public function getPayloadData($key = null, $default = null)
            {
                return null === $key ? $this->payload : ($this->payload[$key] ?? $default);
            }
        };
    }

    public function criteria()
    {
        return $this->getSelectionCriteria();
    }

    protected function getPayloadData()
    {
        return $this->payload;
    }

    protected function getMaxRecordsReturnedLimit()
    {
        return 1000;
    }

    protected function getModel()
    {
        $fields = $this->fields;
        $hidden = $this->hidden;

        return new class($fields, $hidden) {
            public function __construct(private array $fields, private array $hidden)
            {
            }

            public function getHidden()
            {
                return $this->hidden;
            }

            public function getKeyName()
            {
                return 'id';
            }

            public function getTable()
            {
                return 'user';
            }

            public function getTableSchema()
            {
                $fields = $this->fields;

                return new class($fields) {
                    public function __construct(private array $fields)
                    {
                    }

                    public function getColumns()
                    {
                        return $this->fields;
                    }
                };
            }
        };
    }
}
