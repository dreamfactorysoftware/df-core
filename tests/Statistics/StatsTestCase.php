<?php

namespace DreamFactory\Core\Tests\Statistics;

use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\Config;
use DreamFactory\Core\Statistics\Guard;
use DreamFactory\Core\Statistics\InternalHop;
use DreamFactory\Core\Statistics\NodeFiles;
use DreamFactory\Core\Statistics\NodeIdentity;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\RunLock;
use DreamFactory\Core\Statistics\SegmentWriter;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Testing\TestCase;
use DreamFactory\Core\Utility\TraceId;

/**
 * Base for request statistics tests: no database staging, fresh static state and a private buffer directory.
 */
abstract class StatsTestCase extends TestCase
{
    protected string $dir = '';

    public function stage()
    {
        // no migrations or seed data needed
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/df-stats-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
        config(['df.stats.path' => $this->dir]);
        $this->resetStatics();
    }

    public function tearDown(): void
    {
        $this->resetStatics();
        $this->rmrf($this->dir);
        parent::tearDown();
    }

    /** Makes $id the current request's trace id (as sent by the client in the trace header). */
    protected function useTrace(string $id): void
    {
        $this->app->instance('request', \Illuminate\Http\Request::create('/', 'GET', [], [], [],
            ['HTTP_X_DREAMFACTORY_TRACE_ID' => $id]));
        TraceId::reset();
        TraceId::get();
    }

    /** Changes configuration and forgets values the statistics classes have already read. */
    protected function setConfig(array $values): void
    {
        config($values);
        Config::reset();
    }

    protected function resetStatics(): void
    {
        Config::reset();
        Config::resetKeys();
        StatContext::reset();
        Recorder::reset();
        InternalHop::reset();
        NodeIdentity::reset();
        TraceId::reset();
        SegmentWriter::$hooks = null;
        RunLock::reset();
        Sql::reset();
        NodeFiles::reset();
        Backoff::reset();
        Guard::reset();
        \DreamFactory\Core\Statistics\EnvFacts::reset();
    }

    protected function rmrf(string $path): void
    {
        if ($path === '' || !file_exists($path)) {
            return;
        }
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) as $f) {
                if ($f !== '.' && $f !== '..') {
                    $this->rmrf($path . '/' . $f);
                }
            }
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }

    /** Decodes every line of a lines string. */
    protected function decodeAll(string $lines): array
    {
        $out = [];
        foreach (explode("\n", rtrim($lines, "\n")) as $l) {
            if ($l !== '') {
                $out[] = \DreamFactory\Core\Statistics\LineFormat::decode($l);
            }
        }

        return $out;
    }
}
