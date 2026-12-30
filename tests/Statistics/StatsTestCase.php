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
use DreamFactory\Core\Statistics\Standby;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Testing\TestCase;
use DreamFactory\Core\Utility\TraceId;

/**
 * Base for request statistics tests: no database staging, fresh static state, a private buffer directory and a
 * directory that stands for the file system in memory.
 */
abstract class StatsTestCase extends TestCase
{
    protected string $dir = '';
    protected string $shm = '';

    public function stage()
    {
        // no migrations or seed data needed
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/df-stats-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $this->shm = $this->dir . '-shm';
        mkdir($this->dir, 0775, true);
        mkdir($this->shm, 0775, true);
        Recorder::$shm = $this->shm;
        config(['df.stats.path' => $this->dir]);
        $this->resetStatics();
    }

    public function tearDown(): void
    {
        $temp = Recorder::places()[1];
        $this->resetStatics();
        Recorder::$shm = '/dev/shm';
        Recorder::$shmSpace = null;
        $this->rmrf($this->dir);
        $this->rmrf($this->shm);
        $this->rmrf((string)$temp);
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

    /** This node's private directory in memory (created when missing). */
    protected function mem(): string
    {
        return (string)Recorder::memory();
    }

    /** From here on there is no private directory, neither in memory nor under the temp directory. */
    protected function noMemory(): void
    {
        Recorder::$shm = $this->dir . '/no-such-file-system';
        Config::reset();
        $temp = Recorder::places()[1];
        $this->rmrf($temp);
        file_put_contents($temp, 'x');   // a file in its place
    }

    /** This node's directory on the storage. */
    protected function store(): string
    {
        return $this->dir . '/' . NodeIdentity::key();
    }

    /** Segment files (.seg, .ing, .bad, .lost) in a directory, by name. */
    protected function segments(string $dir): array
    {
        return array_values(array_filter(is_dir($dir) ? scandir($dir) : [], fn($f) => preg_match('/^\d{12}/', $f) &&
            !str_ends_with($f, '.try')));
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
        // the disk of the test machine says nothing about these tests
        Recorder::$shmSpace = fn() => [67108864, 67108864];
        Standby::reset();
        Standby::$ephemeral = false;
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
        \DreamFactory\Core\Statistics\Interim::reset();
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
