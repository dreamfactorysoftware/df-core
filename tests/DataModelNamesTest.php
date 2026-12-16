<?php

use DreamFactory\Core\Contracts\DataModelEnricherInterface;
use DreamFactory\Core\Database\Schema\ColumnSchema;
use DreamFactory\Core\Database\Schema\RelationSchema;
use DreamFactory\Core\Database\Schema\TableSchema;
use DreamFactory\Core\Services\BaseRestService;
use Illuminate\Database\Capsule\Manager as Capsule;

/**
 * The condensed data model over a fake two-table service (in-memory SQLite):
 * names in the enriched and semantics models are the ones the API accepts,
 * database comments stand in for missing descriptions, and values that are
 * not text do not cost the caller the model.
 */
class DataModelNamesTest extends \DreamFactory\Core\Testing\TestCase
{
    /** Never stage (migrate + db:seed) here. */
    protected static $staged = true;

    private function service(): BaseRestService
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $db = $capsule->getConnection();
        $db->statement('create table ord (id integer, cust_id integer, status varchar, img blob)');
        $db->statement('create table cust (id integer, nm varchar)');
        $db->insert('insert into ord values (1, 7, ?, ?)', ["sh\xffipped", "\xde\xad\xbe\xef"]);
        $db->insert('insert into cust values (7, ?)', ['Ann']);

        $ord = new TableSchema(['name' => 'ord', 'alias' => 'orders', 'schemaName' => 'shop', 'resourceName' => 'ord']);
        foreach ([
            ['name' => 'id', 'type' => 'id', 'isPrimaryKey' => true],
            ['name' => 'cust_id', 'alias' => 'customerId', 'type' => 'reference', 'refTable' => 'cust', 'refField' => 'id', 'comment' => 'Who placed it'],
            ['name' => 'status', 'type' => 'string', 'comment' => '0 received, 1 paid', 'description' => 'Order state'],
            ['name' => 'img', 'type' => 'binary'],
        ] as $c) {
            $ord->addColumn(new ColumnSchema($c));
        }
        $ord->addRelation(new RelationSchema(['type' => 'belongs_to', 'alias' => 'customer', 'field' => 'cust_id', 'ref_service_id' => 5, 'ref_table' => 'cust', 'ref_field' => 'id']));
        $cust = new TableSchema(['name' => 'cust', 'alias' => 'customers', 'schemaName' => 'shop', 'resourceName' => 'cust']);
        $cust->addColumn(new ColumnSchema(['name' => 'id', 'alias' => 'customerNo', 'type' => 'id', 'isPrimaryKey' => true]));
        $cust->addColumn(new ColumnSchema(['name' => 'nm', 'type' => 'string']));
        $cust->addRelation(new RelationSchema(['type' => 'has_many', 'field' => 'id', 'ref_service_id' => 5, 'ref_table' => 'ord', 'ref_field' => 'cust_id']));

        return new class(['id' => 5, 'name' => 'shop'], ['cust' => $cust, 'ord' => $ord], $db) extends BaseRestService {
            public array $asked = [];

            public function __construct(array $settings, private array $schemas, private $db)
            {
                parent::__construct($settings);
            }

            public function getTableNames()
            {
                return $this->schemas;
            }

            public function getTableSchema($name)
            {
                return $this->schemas[strtolower($name)] ?? null;
            }

            public function getConnection()
            {
                return $this->db;
            }

            public function getPermissions($resource = null)
            {
                $this->asked[] = $resource;

                return 31;
            }

            public function served(bool $enrich): string
            {
                $response = $this->handleModelResponse(new \DreamFactory\Core\Utility\ServiceRequest(), false, false, $enrich);
                ob_start();
                $response->sendContent();

                return ob_get_clean();
            }
        };
    }

    public function testEnrichedModelUsesApiNamesForTablesColumnsAndRelationships()
    {
        $svc = $this->service();
        $model = $svc->getDataModel();

        $this->assertEqualsCanonicalizing(['orders', 'customers'], array_keys($model['tables']));
        $this->assertSame('ord', $model['tables']['orders']['table'], 'the database table is still reported');
        $this->assertContains('_table/orders', $svc->asked, 'access is checked under the name the API uses');
        $this->assertNotContains('_table/ord', $svc->asked);

        $columns = array_column($model['tables']['orders']['columns'], null, 'name');
        $this->assertSame('cust_id', $columns['customerId']['column']);
        $this->assertSame('customers.customerNo', $columns['customerId']['fk']);

        $rel = $model['relationships']['orders'][0];
        $this->assertSame(
            ['customer', 'customerId', 'customers', 'customerNo', 'related=customer'],
            [$rel['name'], $rel['field'], $rel['ref_table'], $rel['ref_field'], $rel['usage']]
        );
        $this->assertSame('orders', $model['relationships']['customers'][0]['ref_table']);
        $this->assertSame('customerId', $model['relationships']['customers'][0]['ref_field']);
    }

    public function testTablesCanBeLimitedByAliasOrDatabaseName()
    {
        $this->assertSame(['orders'], array_keys($this->service()->getDataModel(false, false, ['orders'])['tables']));
        $this->assertSame(['orders'], array_keys($this->service()->getDataModel(false, false, ['ord'])['tables']));
    }

    public function testPlainModelKeepsDatabaseNames()
    {
        $model = $this->service()->getDataModel(false, false, null, false);
        $this->assertEqualsCanonicalizing(['ord', 'cust'], array_keys($model['tables']));
        $this->assertArrayNotHasKey('table', $model['tables']['ord']);
        $columns = array_column($model['tables']['ord']['columns'], null, 'name');
        $this->assertSame('cust.id', $columns['cust_id']['fk']);
        $this->assertArrayNotHasKey('description', $columns['cust_id']);
        $this->assertSame('related=cust_by_cust_id', $model['relationships']['ord'][0]['usage']);
    }

    public function testSemanticsModelUsesApiNames()
    {
        $seen = new ArrayObject();
        $this->app->bind('test.enricher.names', fn () => new class($seen) implements DataModelEnricherInterface {
            public function __construct(private ArrayObject $seen) {}
            public function enrich(array $model, BaseRestService $service): array
            {
                $this->seen->exchangeArray($model['tables']);

                return $model;
            }
        });
        $this->app->tag(['test.enricher.names'], DataModelEnricherInterface::TAG);
        $this->service()->getDataModelSemantics();
        $this->assertSame('ord', $seen['orders']['table']);
        $this->assertContains(['name' => 'customerId', 'column' => 'cust_id'], $seen['orders']['columns']);
    }

    public function testDatabaseCommentStandsInForAMissingDescription()
    {
        $columns = array_column($this->service()->getDataModel()['tables']['orders']['columns'], null, 'name');
        $this->assertSame('Who placed it', $columns['customerId']['description']);
        $this->assertSame('Order state', $columns['status']['description'], 'a recorded description wins');

        $table = new ReflectionMethod(BaseRestService::class, 'fieldSemantics');
        $this->assertSame(['description' => 'Orders placed'], $table->invoke(null, new TableSchema(['name' => 'ord']), 'Orders placed'));
        $this->assertSame(
            ['description' => 'Recorded'],
            $table->invoke(null, new TableSchema(['name' => 'ord', 'description' => 'Recorded']), 'Orders placed')
        );
    }

    public function testBinaryValuesDoNotEmptyTheModel()
    {
        foreach (['ord' => false, 'orders' => true] as $table => $enrich) {
            $model = json_decode($this->service()->served($enrich), true);
            $this->assertIsArray($model);
            $row = $model['tables'][$table]['sample_data'][0];
            $this->assertSame(['<binary>', '<binary>'], [$row['img'], $row['status']]);
            $this->assertSame(['<binary>'], $model['tables'][$table]['enum_values']['status']);
        }
        $printable = new ReflectionMethod(BaseRestService::class, 'printable');
        $this->assertSame(['a' => '<binary>', 'b' => 'é', 'c' => null, 'd' => 3], $printable->invoke(null, ['a' => fopen('php://memory', 'r'), 'b' => 'é', 'c' => null, 'd' => 3]));
    }

    public function testAnEnricherThatCannotBeBuiltIsLogged()
    {
        $this->app->bind('test.enricher.unbuildable', function () {
            throw new RuntimeException('no such dependency');
        });
        $this->app->tag(['test.enricher.unbuildable'], DataModelEnricherInterface::TAG);
        $logged = [];
        \Event::listen(\Illuminate\Log\Events\MessageLogged::class, function ($e) use (&$logged) {
            $logged[] = [$e->level, $e->context['service'] ?? null, $e->context['error'] ?? null];
        });
        $this->assertArrayHasKey('orders', $this->service()->getDataModel()['tables']);
        $this->assertContains(['warning', 'shop', 'no such dependency'], $logged);
    }
}
