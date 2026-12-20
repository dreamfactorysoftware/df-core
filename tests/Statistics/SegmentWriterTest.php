<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';

use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\NodeIdentity;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\SegmentWriter;
use PHPUnit\Framework\Attributes\DataProvider;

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

    public function testAShortWriteIsEndedAndReportedAsFailed()
    {
        $now = time();
        [, $dir, $file] = SegmentWriter::append($this->line(), $now);
        SegmentWriter::$hooks = ['write' => fn($fh, string $lines) => fwrite($fh, substr($lines, 0, 10))];
        try {
            [$s] = SegmentWriter::append($this->line(), $now);
        } finally {
            SegmentWriter::$hooks = null;
            $this->rmrf(SegmentWriter::tempRoot());   // the line was tried there too
        }
        $this->assertSame(SegmentWriter::FAILED, $s);
        [$s] = SegmentWriter::append($this->line(), $now);
        $this->assertSame(SegmentWriter::APPENDED, $s);
        // other writers may share the file, so the partial line is ended rather than cut off: it stays one bad line
        // and never merges with the next request's line
        $lines = array_values(array_filter(explode("\n", file_get_contents($dir . '/' . $file))));
        $this->assertCount(3, $lines);
        $this->assertSame(rtrim($this->line(), "\n"), $lines[0]);
        $this->assertSame(substr($this->line(), 0, 10), $lines[1]);
        $this->assertSame(rtrim($this->line(), "\n"), $lines[2]);
    }

    public function testAShortWriteThatCannotBeEndedIsCutOffSoTheNextLineStaysWhole()
    {
        // no space left: the line end cannot be written either; the partial line must not merge with the next
        // request's line once space is back
        $now = time();
        [, $dir, $file] = SegmentWriter::append($this->line(), $now);
        $size = filesize($dir . '/' . $file);
        SegmentWriter::$hooks = [
            'write' => fn($fh, string $lines) => fwrite($fh, substr($lines, 0, 10)),
            'end'   => fn($fh) => false,
        ];
        try {
            [$s] = SegmentWriter::append($this->line(), $now);
        } finally {
            SegmentWriter::$hooks = null;
            $this->rmrf(SegmentWriter::tempRoot());   // the line was tried there too
        }
        $this->assertSame(SegmentWriter::FAILED, $s);
        clearstatcache();
        $this->assertSame($size, filesize($dir . '/' . $file));
        [$s] = SegmentWriter::append($this->line(), $now);
        $this->assertSame(SegmentWriter::APPENDED, $s);
        $this->assertSame(str_repeat($this->line(), 2), file_get_contents($dir . '/' . $file));
    }

    public function testAShortWriteIsCutOffWhereWritersLockExclusively()
    {
        Recorder::$windows = true;
        $now = time();
        [, $dir, $file] = SegmentWriter::append($this->line(), $now);
        $size = filesize($dir . '/' . $file);
        SegmentWriter::$hooks = ['write' => fn($fh, string $lines) => fwrite($fh, substr($lines, 0, 10))];
        try {
            [$s] = SegmentWriter::append($this->line(), $now);
        } finally {
            SegmentWriter::$hooks = null;
            $this->rmrf(SegmentWriter::tempRoot());   // the line was tried there too
        }
        $this->assertSame(SegmentWriter::FAILED, $s);
        clearstatcache();
        $this->assertSame($size, filesize($dir . '/' . $file));
    }

    public function testWriterNeverWaitsForAFileTheFlusherHolds()
    {
        $now = time();
        [, $dir, $file] = SegmentWriter::append($this->line(), $now);
        // the flusher holds the file exclusively (a second open file description conflicts like another process)
        $fh = fopen($dir . '/' . $file, 'rb');
        $this->assertTrue(flock($fh, LOCK_EX | LOCK_NB));
        try {
            $t = microtime(true);
            [$s, , $file2] = SegmentWriter::append($this->line(), $now);
            $this->assertLessThan(0.05, microtime(true) - $t);
            $this->assertSame(SegmentWriter::CREATED, $s);
            $this->assertSame(substr($file, 0, 12) . '-1.seg', $file2);

            // Windows rules: writers lock exclusively and a busy file sends the line to the next part at once
            Recorder::reset();
            Recorder::$windows = true;
            $t = microtime(true);
            [$s, , $file3] = SegmentWriter::append($this->line(), $now);
            $this->assertLessThan(0.05, microtime(true) - $t);
            $this->assertSame(substr($file, 0, 12) . '-1.seg', $file3);
            $this->assertSame(SegmentWriter::APPENDED, $s);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        $this->assertSame($this->line(), file_get_contents($dir . '/' . $file));
    }

    public function testWriterOpensTheNameAgainWhenTheFileIsBusyOnce()
    {
        $now = time();
        $calls = 0;
        SegmentWriter::$hooks = ['lock' => function ($fh) use (&$calls) {
            return ++$calls === 1 ? 'busy' : true;
        }];
        [$s, , $file] = SegmentWriter::append($this->line(), $now);
        $this->assertSame(2, $calls);
        $this->assertSame(SegmentWriter::CREATED, $s);
        $this->assertStringEndsNotWith('-1.seg', $file);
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

    public function testConcurrentWritersAllAppendToTheNewSegment()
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
        // writers share the file: more than one may see it empty (each then only asks for flush work)
        $this->assertGreaterThanOrEqual(1, $got[SegmentWriter::CREATED] ?? 0, json_encode($got));
        $this->assertSame(8, ($got[SegmentWriter::CREATED] ?? 0) + ($got[SegmentWriter::APPENDED] ?? 0),
            json_encode($got));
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

    public function testTempRootIsPrivateToTheProcessUser()
    {
        $this->rmrf(SegmentWriter::tempRoot());
        $blocker = $this->dir . '/not-a-dir';
        file_put_contents($blocker, 'x');
        $this->setConfig(['df.stats.path' => $blocker . '/stats']);
        try {
            [$s, $dir] = SegmentWriter::append($this->line(), time());
            $this->assertSame(SegmentWriter::CREATED, $s);
            $root = SegmentWriter::tempRoot();
            $this->assertSame($root . '/' . NodeIdentity::key(), $dir);
            $this->assertStringEndsWith('-' . posix_geteuid(), $root);
            clearstatcache();
            $this->assertSame(0700, fileperms($root) & 0777);
        } finally {
            $this->rmrf(SegmentWriter::tempRoot());
        }
    }

    public function testTheTempRootIsMadeWithoutChangingTheProcessUmask()
    {
        // every thread of a threaded server shares the umask: no statistics code may change it, even for a moment
        foreach (glob(dirname(__DIR__, 2) . '/src/Statistics/*.php') as $file) {
            $this->assertDoesNotMatchRegularExpression('/\bumask\s*\(/', (string)file_get_contents($file),
                basename($file));
        }
        $this->rmrf(SegmentWriter::tempRoot());
        $old = umask(0277);
        try {
            $root = SegmentWriter::usableTempRoot();
            $this->assertSame(0277, umask());
            $this->assertSame(SegmentWriter::tempRoot(), $root);
            clearstatcache();
            $this->assertSame(0700, fileperms($root) & 0777);
        } finally {
            umask($old);
            $this->rmrf(SegmentWriter::tempRoot());
        }
    }

    public static function unsafeTempRoots(): array
    {
        return [
            'a link to another directory' => ['link'],
            'open to other users'         => ['open'],
            'owned by another user'       => ['owner'],
        ];
    }

    #[DataProvider('unsafeTempRoots')]
    public function testATempRootPreparedBySomeoneElseIsNotUsed(string $how)
    {
        $root = SegmentWriter::tempRoot();
        $this->rmrf($root);
        $target = $this->dir . '/elsewhere';
        mkdir($target . '/' . NodeIdentity::key(), 0777, true);
        if ($how === 'link') {
            symlink($target, $root);
        } else {
            mkdir($root, 0700);
            if ($how === 'open') {
                chmod($root, 0777);
            } elseif (posix_geteuid() === 0) {
                chown($root, 65534);
            } else {
                $this->markTestSkipped('needs root to give the directory to another user');
            }
        }
        $blocker = $this->dir . '/not-a-dir';
        file_put_contents($blocker, 'x');
        $this->setConfig(['df.stats.path' => $blocker . '/stats']);
        try {
            [$s] = SegmentWriter::append($this->line(), time());
            $this->assertSame(SegmentWriter::FAILED, $s);
            $this->assertSame([], glob($target . '/' . NodeIdentity::key() . '/*'));
            $this->assertNull(SegmentWriter::usableTempRoot());
            $this->assertSame([Recorder::root()], SegmentWriter::roots());
        } finally {
            is_link($root) ? unlink($root) : $this->rmrf($root);
        }
    }

    public function testNoTempRootWhereItsOwnerCannotBeChecked()
    {
        Recorder::$windows = true;
        $this->assertNull(SegmentWriter::usableTempRoot());
        $blocker = $this->dir . '/not-a-dir';
        file_put_contents($blocker, 'x');
        $this->setConfig(['df.stats.path' => $blocker . '/stats']);
        [$s] = SegmentWriter::append($this->line(), time());
        $this->assertSame(SegmentWriter::FAILED, $s);
    }

    public function testDroppedCounterStaysSmall()
    {
        mkdir($this->nodeDir(), 0775, true);
        $f = $this->nodeDir() . '/' . SegmentWriter::DROPPED_FILE;
        // one byte per request up to 1 MB
        $this->assertTrue(SegmentWriter::countDrop($this->nodeDir(), SegmentWriter::DROPPED_EXACT - 10));
        $this->assertTrue(SegmentWriter::countDrop($this->nodeDir(), 20));
        clearstatcache();
        $this->assertSame(SegmentWriter::DROPPED_EXACT, filesize($f));
        // then about one byte per 1024 requests
        mt_srand(7);
        $this->assertTrue(SegmentWriter::countDrop($this->nodeDir(), 102400));
        clearstatcache();
        $extra = filesize($f) - SegmentWriter::DROPPED_EXACT;
        $this->assertGreaterThan(50, $extra);
        $this->assertLessThan(200, $extra);
        $n = SegmentWriter::droppedCount(file_get_contents($f));
        $this->assertSame(SegmentWriter::DROPPED_EXACT + $extra * SegmentWriter::DROPPED_WEIGHT, $n);
        // and never beyond 2 MB
        file_put_contents($f, str_repeat("\1", SegmentWriter::DROPPED_SATURATED - SegmentWriter::DROPPED_EXACT -
            $extra), FILE_APPEND);
        $this->assertTrue(SegmentWriter::countDrop($this->nodeDir(), 100000));
        clearstatcache();
        $this->assertSame(SegmentWriter::DROPPED_SATURATED, filesize($f));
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
