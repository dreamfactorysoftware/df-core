<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';

use DreamFactory\Core\Statistics\Config;
use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\NodeIdentity;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\SegmentWriter;
use DreamFactory\Core\Statistics\Standby;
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

    /** Write hook: only the first $bytes of each write to the storage arrive; other places take everything. */
    private function cutAfter(int $bytes): \Closure
    {
        return fn($fh, string $data) => str_starts_with(stream_get_meta_data($fh)['uri'], $this->dir . '/') ?
            fwrite($fh, substr($data, 0, $bytes)) : fwrite($fh, $data);
    }

    /** The complete lines of every segment file of this node, on the storage and in memory. */
    private function recorded(): array
    {
        $out = [];
        foreach ([$this->store(), $this->mem()] as $dir) {
            foreach ($this->segments($dir) as $f) {
                foreach (explode("\n", file_get_contents($dir . '/' . $f)) as $l) {
                    if (LineFormat::valid($l)) {
                        $out[] = $l;
                    }
                }
            }
        }
        sort($out);

        return $out;
    }

    public function testAWriteCutOffInTheMiddleOfALineRecordsEveryLineOnce()
    {
        $now = time();
        $a = $this->line($now) . $this->line($now + 1) . $this->line($now + 2);
        $length = strlen($this->line($now));
        // cut off after nothing, inside the first line, at its end, before its end, inside the last line
        foreach ([0, 10, $length - 1, $length, $length + 7, 3 * $length - 1] as $bytes) {
            foreach ([null, fn($fh) => false] as $end) {   // the end of the cut line can be written, or not (disk full)
                $this->rmrf($this->store());
                $this->rmrf($this->shm);
                mkdir($this->shm);
                [, $dir, $file] = SegmentWriter::append($this->line($now - 5), $now);
                $size = filesize($dir . '/' . $file);
                SegmentWriter::$hooks = ['write' => $this->cutAfter($bytes)] + ($end === null ? [] : ['end' => $end]);
                try {
                    [$s, $where, $name] = SegmentWriter::append($a, $now);
                } finally {
                    SegmentWriter::$hooks = null;
                }
                $this->assertSame([SegmentWriter::CREATED, $this->mem()], [$s, $where], "$bytes bytes");
                $this->assertStringEndsWith('-' . Recorder::PART_HOLD . '.seg', $name);
                $this->assertSame(['failed'], array_slice((array)Standby::hold(), 1));
                clearstatcache();
                $done = intdiv($bytes, $length) * $length;
                if ($end === null) {
                    // other writers may share the file, so the partial line is ended rather than cut off: it stays one
                    // bad line and never merges with the next request's line
                    $this->assertSame($size + $bytes + ($bytes > $done ? 2 : 0), filesize($dir . '/' . $file));
                } else {
                    $this->assertSame($size + $done, filesize($dir . '/' . $file));
                }
                Recorder::endHold($this->mem());
                [$s] = SegmentWriter::append($this->line($now + 3), $now);
                $this->assertSame(SegmentWriter::APPENDED, $s);
                $want = array_map(fn($t) => rtrim($this->line($t), "\n"), [$now - 5, $now, $now + 1, $now + 2, $now + 3]);
                $this->assertSame($want, $this->recorded(), "$bytes bytes");
            }
        }
    }

    public function testAWriteCutOffInMemoryContinuesInTheTempDirectory()
    {
        $now = time();
        $length = strlen($this->line($now));
        Recorder::startHold($this->mem(), 'slow', $now);
        SegmentWriter::$hooks = ['write' => fn($fh, string $data) =>
            str_starts_with(stream_get_meta_data($fh)['uri'], $this->shm . '/') ?
                fwrite($fh, substr($data, 0, 18 + $length + 5)) : fwrite($fh, $data)];
        try {
            [$s, $dir, $file] = SegmentWriter::append($this->line($now) . $this->line($now + 1), $now);
        } finally {
            SegmentWriter::$hooks = null;
        }
        $this->assertSame([SegmentWriter::CREATED, SegmentWriter::tempRoot() . '/' . NodeIdentity::key()], [$s, $dir]);
        $this->assertSame($this->line($now + 1), substr(file_get_contents($dir . '/' . $file), 18));
        $this->assertSame([rtrim($this->line($now), "\n")], $this->recorded());
    }

    public function testAShortWriteIsCutOffWhereWritersLockExclusively()
    {
        $this->setConfig(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        Recorder::$windows = true;
        $now = time();
        [, $dir, $file] = SegmentWriter::append($this->line(), $now);
        $size = filesize($dir . '/' . $file);
        SegmentWriter::$hooks = ['write' => $this->cutAfter(10)];
        try {
            [$s, $where] = SegmentWriter::append($this->line(), $now);
        } finally {
            SegmentWriter::$hooks = null;
        }
        // Windows has no file system in memory: the directory under the temp directory has that role
        $this->assertSame([SegmentWriter::CREATED, SegmentWriter::tempRoot() . '/' . NodeIdentity::key()], [$s, $where]);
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
            $this->setConfig(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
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
        $this->assertSame($this->line(), substr(file_get_contents($dir . '/' . $file), 18));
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
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{16}\n/', $raw = file_get_contents($dir . '/' . $file));
        $this->assertSame(str_repeat($this->line(), 2), substr($raw, 18), 'an id line, then the lines');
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
        // writers share a file: more than one may see it empty (each then only asks for flush work)
        $this->assertGreaterThanOrEqual(1, $got[SegmentWriter::CREATED] ?? 0, json_encode($got));
        $this->assertSame(8, ($got[SegmentWriter::CREATED] ?? 0) + ($got[SegmentWriter::APPENDED] ?? 0),
            json_encode($got));
        // one at a time writes to the storage, those that find it busy write to memory; none is lost or bad
        $this->assertCount(8, $this->recorded());
        $this->assertNull(Standby::hold());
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
        $this->assertSame(18 + strlen($this->line()), filesize($dir . '/' . $file2));
    }

    public function testFailedLockIsTolerated()
    {
        SegmentWriter::$hooks = ['lock' => fn($fh) => false];
        [$s, $dir, $file] = SegmentWriter::append($this->line(), time());
        $this->assertSame(SegmentWriter::CREATED, $s);
        $this->assertSame($this->line(), substr(file_get_contents($dir . '/' . $file), 18));
    }

    public function testWithoutAFileSystemInMemoryTheTempDirectoryHasItsRole()
    {
        Recorder::$shm = $this->dir . '/no-such-file-system';
        Config::reset();
        $blocker = $this->dir . '/not-a-dir';
        file_put_contents($blocker, 'x');
        $this->setConfig(['df.stats.path' => $blocker . '/stats']);
        [$s, $dir, $file] = SegmentWriter::append($this->line(), time());
        $this->assertSame(SegmentWriter::CREATED, $s);
        $root = SegmentWriter::tempRoot();
        $this->assertSame($root . '/' . NodeIdentity::key(), $dir);
        $this->assertStringStartsWith(sys_get_temp_dir() . '/df-stat-', $dir);
        $this->assertStringEndsWith('-' . posix_geteuid(), $root);
        $this->assertFileExists($dir . '/' . $file);
        clearstatcache();
        $this->assertSame(0700, fileperms($root) & 0777);
        $this->assertSame('failed', Standby::hold()[1]);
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
    public function testAPrivateDirectoryPreparedBySomeoneElseIsNotUsed(string $how)
    {
        foreach (Recorder::places() as $i => $root) {
            $this->unsafeDirectory($root, $how, $i === 0);
        }
    }

    private function unsafeDirectory(string $root, string $how, bool $memory): void
    {
        $this->rmrf($root);
        $target = $this->dir . '/elsewhere' . ($memory ? '' : '-temp');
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
            if ($memory) {
                // the directory in memory is refused: the one under the temp directory takes its place
                [$s, $dir] = SegmentWriter::append($this->line(), time());
                $this->assertSame([SegmentWriter::CREATED, SegmentWriter::tempRoot() . '/' . NodeIdentity::key()],
                    [$s, $dir]);
                $this->assertSame([], array_diff(scandir($target . '/' . NodeIdentity::key()), ['.', '..']));

                return;   // stays in the way for the second round: nothing can be used then
            }
            [$s] = SegmentWriter::append($this->line(), time());
            $this->assertSame(SegmentWriter::FAILED, $s);
            $this->assertNull(Recorder::memory());
            $this->assertSame([], array_diff(scandir($target . '/' . NodeIdentity::key()), ['.', '..']));
            $this->assertNull(SegmentWriter::usableTempRoot());
            $this->assertSame([Recorder::root()], SegmentWriter::roots());
        } finally {
            if (!$memory) {
                is_link($root) ? unlink($root) : $this->rmrf($root);
            }
        }
    }

    public function testWithWindowsRulesTheDirectoryIsUsedOnlyWhenItsNameCannotBeKnown()
    {
        Recorder::$windows = true;
        $this->setConfig(['app.key' => '']);
        $this->assertSame([null, null], Recorder::places());
        $blocker = $this->dir . '/not-a-dir';
        file_put_contents($blocker, 'x');
        $this->setConfig(['df.stats.path' => $blocker . '/stats']);
        [$s] = SegmentWriter::append($this->line(), time());
        $this->assertSame(SegmentWriter::FAILED, $s);
        $this->setConfig(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        [$s, $dir] = SegmentWriter::append($this->line(), time());
        $this->assertSame([SegmentWriter::CREATED, SegmentWriter::tempRoot() . '/' . NodeIdentity::key()], [$s, $dir]);
    }

    public function testNothingWritableReportsFailure()
    {
        $blocker = $this->dir . '/not-a-dir';
        file_put_contents($blocker, 'x');
        $this->setConfig(['df.stats.path' => $blocker . '/stats']);
        $this->noMemory();
        [$s] = SegmentWriter::append($this->line(), time());
        $this->assertSame(SegmentWriter::FAILED, $s);
        // the storage still works without a private directory
        $this->setConfig(['df.stats.path' => $this->dir]);
        [$s, $dir] = SegmentWriter::append($this->line(), time());
        $this->assertSame([SegmentWriter::CREATED, $this->store()], [$s, $dir]);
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
