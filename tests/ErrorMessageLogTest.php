<?php

use DreamFactory\Core\Utility\ErrorMessage;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The log says which statement failed on which table and why, without the values of the call. Log level "debug" and
 * app.debug keep them.
 */
class ErrorMessageLogTest extends TestCase
{
    const AT = ' (Connection: service.shop, Host: db, Port: 5432, Database: shop, SQL: ';

    private $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->boot('warning');
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    private function boot(string $level, bool $debug = false): void
    {
        $container = new Container();
        Container::setInstance($container);
        $container->instance('config', new Repository(['app' => ['debug' => $debug], 'logging' => ['log_level' => $level]]));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
    }

    public static function messages(): array
    {
        return [
            'select' => [
                'SQLSTATE[42883]: no such operator' . self::AT . 'select count(1) as "aggregate" from "public"."own" where (("mail" = a@b.c)))',
                'SQLSTATE[42883]: no such operator' . self::AT . 'select count(1) as "aggregate" from "public"."own" …)',
            ],
            'select with a function' => [
                'x' . self::AT . "select left('a@b.c', 3), id from `own` limit 5)",
                'x' . self::AT . 'select … from `own` …)',
            ],
            'function as a table' => ['x' . self::AT . 'select * from own_rows(a@b.c))', 'x' . self::AT . 'select …)'],
            'insert' => [
                "SQLSTATE[23000]: 1062 Duplicate entry 'a@b.c' for key 'mail'" . self::AT . 'insert into `own` (`mail`) values (a@b.c))',
                "SQLSTATE[23000]: 1062 Duplicate entry … for key 'mail'" . self::AT . 'insert into `own` …)',
            ],
            'update' => ['x' . self::AT . 'update [dbo].[own] set [mail] = a@b.c where [id] = 1)', 'x' . self::AT . 'update [dbo].[own] …)'],
            'delete' => ['x' . self::AT . 'delete from own where mail = a@b.c)', 'x' . self::AT . 'delete from own …)'],
            'procedure' => ['x' . self::AT . 'CALL pay(a@b.c))', 'x' . self::AT . 'CALL …)'],
            'postgresql detail' => [
                "ERROR:  duplicate key value violates \"own_mail\"\nDETAIL:  Key (mail)=(a@b.c) already exists.",
                "ERROR:  duplicate key value violates \"own_mail\"\nDETAIL:  Key (mail)=(…) already exists.",
            ],
            'postgresql row' => [
                "ERROR:  null value\nDETAIL:  Failing row contains (1, a@b.c, (x))." . self::AT . 'insert into "own" ("id") values (1))',
                "ERROR:  null value\nDETAIL:  Failing row contains …" . self::AT . 'insert into "own" …)',
            ],
            'postgresql type' => ['invalid input syntax for type integer: "a@b.c"', 'invalid input syntax for type integer: …'],
            'sql server' => ['Violation of KEY. The duplicate key value is (a@b.c).', 'Violation of KEY. The duplicate key value is ….'],
            'mysql type' => ["Incorrect date value: 'a@b.c' for column 'born' at row 1", "Incorrect date value: … for column 'born' at row 1"],
            'oracle' => [
                "Error Code    : 1722\nError Message : ORA-01722: invalid number\nPosition      : 5\nStatement     : select * from own where id = :b\nBindings      : [a@b.c]",
                "Error Code    : 1722\nError Message : ORA-01722: invalid number\nPosition      : 5\nStatement     : select * from own where id = :b\nBindings      : …",
            ],
            'no statement' => ['Connection refused', 'Connection refused'],
        ];
    }

    #[DataProvider('messages')]
    public function testTheLogHasNoValues(string $message, string $logged): void
    {
        $this->assertSame($logged, ErrorMessage::forLog($message));
        $this->assertStringNotContainsString('a@b.c', ErrorMessage::forLog($message));
    }

    public function testLevelDebugAndDebugModeKeepThem(): void
    {
        $message = self::messages()['insert'][0];
        $this->boot('debug');
        $this->assertSame($message, ErrorMessage::forLog($message));
        $this->boot('warning', true);
        $this->assertSame($message, ErrorMessage::forLog($message));
    }
}
