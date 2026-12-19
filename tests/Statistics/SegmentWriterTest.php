<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';

use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\NodeIdentity;
use DreamFactory\Core\Statistics\SegmentWriter;

class SegmentWriterTest extends StatsTestCase
{
    private function line(int $ts = 1766102400): string
    {
        return LineFormat::encode(['ts' => $ts, 'channel' => 'api', 'svc_name' => 'db']);
    }

    private function nodeDir(): string
    {
        return $this->dir . '/' . NodeIdentity::key();
    }

    public function testSegmentNamesAreFlooredToThePeriodAfterTheNodeOffset()
    {
        $t = gmmktime(10, 7, 30, 12, 19, 2026);
        $this->assertSame('202612191007', SegmentWriter::segmentName($t, 0, 60));
        $this->assertSame('202612191006', SegmentWriter::segmentName($t, 45, 60));
        $this->assertSame('202612191005', SegmentWriter::segmentName($t, 0, 300));
        $this->assertSame('202612191005', SegmentWriter::segmentName($t, 59, 300));
        $this->assertSame('202612191000', SegmentWriter::segmentName(gmmktime(10, 5, 30, 12, 19, 2026), 59, 300));
        $this->assertSame(12, strlen(SegmentWriter::segmentName(time(), NodeIdentity::offset(), 300)));
        $this->assertGreaterThanOrEqual(0, NodeIdentity::offset());
        $this->assertLessThan(60, NodeIdentity::offset());
    }

    public function testAShortWriteIsCutOffAndReportedAsFailed()
    {
        $now = time();
        [, $dir, $file] = SegmentWriter::append($this->line(), $now);
        $size = filesize($dir . '/' . $file);
        SegmentWriter::$hooks = ['write' => fn($fh, string $lines) => fwrite($fh, substr($lines, 0, 10))];
        try {
            [$s] = SegmentWriter::append($this->line(), $now);
        } finally {
            SegmentWriter::$hooks = null;
        }
        $this->assertSame(SegmentWriter::FAILED, $s);
        clearstatcache();
        $this->assertSame($size, filesize($dir . '/' . $file));
        [$s] = SegmentWriter::append($this->line(), $now);
        $this->assertSame(SegmentWriter::APPENDED, $s);
        $this->assertCount(2, array_filter(explode("\n", file_get_contents($dir . '/' . $file))));
    }

    public function testFirstAppendCreatesTheSegmentLaterAppendsDoNot()
    {
        $now = time();
        [$s1, $dir, $file] = SegmentWriter::append($this->line(), $now);
        $this->assertSame(SegmentWriter::CREATED, $s1);
        $this->assertSame($this->nodeDir(), $dir);
        $this->assertMatchesRegularExpression('/^\d{12}\.seg$/', $file);
        [$s2, , $file2] = SegmentWriter::append($this->line(), $now);
        $this->assertSame(SegmentWriter::APPENDED, $s2);
        $this->assertSame($file, $file2);
        $this->assertSame(2 * strlen($this->line()), filesize($dir . '/' . $file));
    }

    public function testOnlyOneOfConcurrentWritersSeesTheNewSegment()
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl not available');
        }
        $now = time();
        $results = $this->dir . '/results';
        $pids = [];
        for ($i = 0; $i < 8; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                usleep(20000);
                [$s] = SegmentWriter::append($this->line(), $now);
                file_put_contents($results, $s . "\n", FILE_APPEND | LOCK_EX);
                posix_kill(getmypid(), SIGKILL); // leave without running shutdown handlers of the test runner
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $got = array_count_values(array_filter(explode("\n", (string)file_get_contents($results))));
        $this->assertSame(1, $got[SegmentWriter::CREATED] ?? 0, json_encode($got));
        $this->assertSame(7, $got[SegmentWriter::APPENDED] ?? 0, json_encode($got));
        $file = $this->nodeDir() . '/' . SegmentWriter::segmentName($now, NodeIdentity::offset(), SegmentWriter::period()) . '.seg';
        $this->assertSame(8, substr_count(file_get_contents($file), "\n"));
    }

    public function testSegmentRotatesAtFourMegabytes()
    {
        $now = time();
        [, $dir, $file] = SegmentWriter::append($this->line(), $now);
        $path = $dir . '/' . $file;
        $fh = fopen($path, 'ab');
        ftruncate($fh, SegmentWriter::ROTATE_BYTES);
        fclose($fh);
        clearstatcache();
        [$s, , $next] = SegmentWriter::append($this->line(), $now);
        $this->assertSame(SegmentWriter::CREATED, $s);
        $this->assertSame(substr($file, 0, 12) . '-1.seg', $next);
        [$s, , $again] = SegmentWriter::append($this->line(), $now);
        $this->assertSame(SegmentWriter::APPENDED, $s);
        $this->assertSame($next, $again);
        $this->assertSame(SegmentWriter::ROTATE_BYTES, filesize($path));
    }

    public function testWriterReopensWhenTheFileWasClaimedBetweenOpenAndLock()
    {
        $now = time();
        [, $dir, $file] = SegmentWriter::append($this->line(), $now);
        $claimed = $dir . '/' . substr($file, 0, 12) . '.abc123.ing';
        $calls = 0;
        SegmentWriter::$hooks = ['after_open' => function (string $path) use (&$calls, $claimed) {
            if ($calls++ === 0) {
                // the flusher claims the segment, reads it and removes it
                rename($path, $claimed);
                unlink($claimed);
            }
        }];
        [$s, , $file2] = SegmentWriter::append($this->line(), $now);
        $this->assertSame(2, $calls, 'opened twice');
        $this->assertSame(SegmentWriter::CREATED, $s, 'the new file is a new segment');
        $this->assertSame($file, $file2);
        $this->assertSame(strlen($this->line()), filesize($dir . '/' . $file2));
    }

    public function testFailedLockIsTolerated()
    {
        SegmentWriter::$hooks = ['lock' => fn($fh) => false];
        [$s, $dir, $file] = SegmentWriter::append($this->line(), time());
        $this->assertSame(SegmentWriter::CREATED, $s);
        $this->assertSame($this->line(), file_get_contents($dir . '/' . $file));
    }

    public function testFullMarkerCountsDroppedRequestsInsteadOfWriting()
    {
        mkdir($this->nodeDir(), 0775, true);
        touch($this->nodeDir() . '/' . SegmentWriter::FULL_MARKER);
        [$s] = SegmentWriter::append($this->line(), time());
        [$s2] = SegmentWriter::append($this->line(), time());
        $this->assertSame(SegmentWriter::DROPPED, $s);
        $this->assertSame(SegmentWriter::DROPPED, $s2);
        $this->assertSame(2, filesize($this->nodeDir() . '/' . SegmentWriter::DROPPED_FILE));
        $this->assertSame([], glob($this->nodeDir() . '/*.seg'));
    }

    public function testUnwritableRootFallsBackToTheTempDirectory()
    {
        $blocker = $this->dir . '/not-a-dir';
        file_put_contents($blocker, 'x');
        $this->setConfig(['df.stats.path' => $blocker . '/stats']);
        [$s, $dir, $file] = SegmentWriter::append($this->line(), time());
        try {
            $this->assertSame(SegmentWriter::CREATED, $s);
            $this->assertSame(SegmentWriter::tempRoot() . '/' . NodeIdentity::key(), $dir);
            $this->assertStringStartsWith(sys_get_temp_dir() . '/df-stat-', $dir);
            $this->assertFileExists($dir . '/' . $file);
        } finally {
            $this->rmrf(SegmentWriter::tempRoot());
        }
    }

    public function testNothingWritableReportsFailure()
    {
        $blocker = $this->dir . '/not-a-dir';
        file_put_contents($blocker, 'x');
        $this->setConfig(['df.stats.path' => $blocker . '/stats']);
        $tmp = SegmentWriter::tempRoot();
        $this->rmrf($tmp);
        file_put_contents($tmp, 'x'); // the temp root is a file, so it cannot hold a node directory
        try {
            [$s] = SegmentWriter::append($this->line(), time());
            $this->assertSame(SegmentWriter::FAILED, $s);
        } finally {
            @unlink($tmp);
        }
    }

    public function testNodeKeyDoesNotDependOnTheApplicationKey()
    {
        $k1 = NodeIdentity::key();
        $this->setConfig(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        NodeIdentity::reset();
        $this->assertSame($k1, NodeIdentity::key());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $k1);
        $this->assertNotSame(NodeIdentity::compute('a', 'm', '/x'), NodeIdentity::compute('b', 'm', '/x'));
        $this->assertNotSame(NodeIdentity::compute('a', 'm1', '/x'), NodeIdentity::compute('a', 'm2', '/x'));
        $this->assertNotSame(NodeIdentity::compute('a', 'm', '/x'), NodeIdentity::compute('a', 'm', '/y'));
    }

    public function testNodeFactsAreAvailable()
    {
        $f = NodeIdentity::facts();
        $this->assertSame(PHP_SAPI, $f['sapi']);
        $this->assertSame(PHP_VERSION, $f['php']);
        $this->assertIsString($f['install']);
        $this->assertIsFloat($f['cpus']);
        $this->assertIsInt($f['mem_mb']);
    }
}
