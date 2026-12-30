<?php

use DreamFactory\Core\Components\ServiceHealthChecker;
use DreamFactory\Core\Models\Service;

/** A service whose driver is missing ends in an Error of PHP: the check after creating it fails, and the call goes on. */
class ServiceHealthCheckerTest extends \DreamFactory\Core\Testing\TestCase
{
    public function tearDown(): void
    {
        \ServiceManager::clearResolvedInstance('df.service');
        parent::tearDown();
    }

    public function testAnErrorOfPhpIsAFailedCheck(): void
    {
        $type = \ServiceManager::getServiceType('sqlite') ?? $this->markTestSkipped('no database type here');
        \ServiceManager::swap(new class($type) {
            public function __construct(private $type)
            {
            }

            public function getServiceType($name)
            {
                return $this->type;
            }

            public function handleRequest(...$call)
            {
                throw new \Error('Undefined constant "OCI_DEFAULT"');
            }
        });
        $service = new Service();
        $service->name = 'shop';
        $service->type = 'sqlite';

        $this->assertFalse((new ServiceHealthChecker())->check($service));
    }
}
