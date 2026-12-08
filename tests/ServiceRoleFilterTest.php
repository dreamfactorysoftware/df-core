<?php

use DreamFactory\Core\Exceptions\BatchException;
use DreamFactory\Core\Models\Service;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;

/**
 * Regression test for #206. The role filter on the service list must not
 * depend on the shape of the request: any filter, ids=, and the count all see
 * the same services. Real model on sqlite in memory, real session store.
 */
class ServiceRoleFilterTest extends \PHPUnit\Framework\TestCase
{
    private const FIELDS = ['select' => ['id', 'name']];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_sqlite is not available.');
        }

        // Session utility uses the app's global `Session` alias.
        class_exists('Session') || class_alias(\Illuminate\Support\Facades\Session::class, 'Session');

        $container = new Container();
        Container::setInstance($container);
        $container->instance('session', new \Illuminate\Session\Store('test', new \Illuminate\Session\ArraySessionHandler(10)));

        $capsule = new \Illuminate\Database\Capsule\Manager($container);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->bootEloquent();
        $container->instance('db', $capsule->getDatabaseManager());

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);

        $capsule->getDatabaseManager()->connection()->getSchemaBuilder()->create('service', function ($table) {
            $table->increments('id');
            $table->string('name');
            $table->string('type');
            $table->boolean('is_active')->default(true);
        });
        \Illuminate\Support\Facades\DB::table('service')->insert([
            ['id' => 1, 'name' => 'system', 'type' => 'system'],
            ['id' => 2, 'name' => 'db', 'type' => 'mysql'],
            ['id' => 3, 'name' => 'files', 'type' => 'local_file'],
            ['id' => 4, 'name' => 'email', 'type' => 'smtp_email'],
        ]);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
    }

    /** Role with rules on the given service ids (null = the "all services" rule). */
    private function actAsRole(array $serviceIds): void
    {
        session(['role.services' => array_map(fn ($id) => ['service_id' => $id], $serviceIds)]);
    }

    private function names(array $criteria = []): array
    {
        return array_column(Service::selectByRequest($criteria + self::FIELDS), 'name');
    }

    public function testEveryFilterShapeIsNarrowedToTheRole(): void
    {
        $this->actAsRole([2, 3]);

        $this->assertSame(['db', 'files'], $this->names());
        // Shapes the old condition-string checks did not recognise.
        $this->assertSame([], $this->names(['condition' => 'id = 4']));
        $this->assertSame(['db'], $this->names(['condition' => 'name = :n', 'params' => [':n' => 'db']]));
        $this->assertSame(['files'], $this->names(['condition' => 'name = ?', 'params' => ['files']]));
        // A top-level OR must not escape the role filter.
        $this->assertSame(['db'], $this->names(['condition' => "name = 'db' or name = 'email'"]));
    }

    public function testCountMatchesTheRecordsReturned(): void
    {
        $this->actAsRole([2, 3]);

        $this->assertSame(2, Service::countByRequest());
        $this->assertSame(1, Service::countByRequest(['condition' => "name = 'db' or name = 'email'"]));
    }

    public function testIdsOutsideTheRoleAreNotFound(): void
    {
        $this->actAsRole([2, 3]);

        $this->assertSame(['db', 'files'], array_column(Service::selectByIds('2,3', [], self::FIELDS), 'name'));

        $this->expectException(BatchException::class);
        Service::selectByIds('1,2,3,4', [], self::FIELDS);
    }

    public function testRoleWithNoServicesSeesNothing(): void
    {
        $this->actAsRole([]);

        $this->assertSame([], $this->names());
        $this->assertSame(0, Service::countByRequest());
    }

    public function testWildcardRoleAndSystemAdminSeeEverything(): void
    {
        $this->actAsRole([null, 2]);
        $this->assertCount(4, $this->names());
        $this->assertSame(4, Service::countByRequest());

        $this->actAsRole([]);
        session(['user.is_sys_admin' => true, 'has_role' => false]);
        $this->assertCount(4, $this->names());
        $this->assertSame(4, Service::countByRequest());
    }
}
