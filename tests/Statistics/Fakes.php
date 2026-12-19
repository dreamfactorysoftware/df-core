<?php

namespace DreamFactory\Core\Tests\Statistics\Fake;

use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Services\ServiceManager;
use DreamFactory\Core\Utility\ServiceRequest;
use DreamFactory\Core\Utility\ServiceResponse;

/** Stands in for df-script's request class (matched by class name). */
class ScriptServiceRequest extends ServiceRequest
{
}

/** Stands in for df-api-builder's request class (matched by class name). */
class ApiBuilderServiceRequest extends ServiceRequest
{
}

/** A service whose handler is a closure. */
class FakeService
{
    public function __construct(public int $id, public string $name, public string $type, public $handler = null)
    {
    }

    public function getServiceId()
    {
        return $this->id;
    }

    public function getName()
    {
        return $this->name;
    }

    public function getType()
    {
        return $this->type;
    }

    public function handleRequest($request, $resource = null)
    {
        return $this->handler ? ($this->handler)($request, $resource) : new ServiceResponse(['ok' => true]);
    }
}

/** ServiceManager with in-memory services: the real call paths run, only the lookup is replaced. */
class FakeManager extends ServiceManager
{
    /** @var FakeService[] */
    public array $svcs = [];

    public function add(FakeService $s): FakeService
    {
        return $this->svcs[$s->name] = $s;
    }

    public function getService($name)
    {
        if (!isset($this->svcs[$name])) {
            throw new NotFoundException("Service '$name' not found.");
        }

        return $this->svcs[$name];
    }
}
